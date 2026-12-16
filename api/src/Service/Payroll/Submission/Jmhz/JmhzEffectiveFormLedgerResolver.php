<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\Jmhz;

use MyInvoice\Repository\Payroll\PayrollSubmissionManualAcceptanceRepository;
use MyInvoice\Repository\Payroll\PayrollSubmissionRepository;

/** Načte immutable XML + podepsané protokoly a předá je čistému resolveru. */
final readonly class JmhzEffectiveFormLedgerResolver
{
    public function __construct(
        private PayrollSubmissionRepository $repository,
        private JmhzFrozenPayloadReader $frozen,
        private JmhzEffectiveFormStateResolver $resolver = new JmhzEffectiveFormStateResolver(),
        /**
         * Ruční potvrzení „přijato beze změny" doplní výsledek podání, ke
         * kterému žádný ověřený verdikt ČSSZ nedorazil
         * ({@see self::withManualAcceptance()}).
         */
        private ?PayrollSubmissionManualAcceptanceRepository $manualAcceptances = null,
    ) {}

    /** @param list<string> $currentEmploymentExternalIdentifiers */
    public function resolve(
        int $supplierId,
        string $environment,
        int $regularSubmissionId,
        array $currentEmploymentExternalIdentifiers,
    ): JmhzEffectiveFormSet {
        $rows = $this->repository->jmhzChainForRoot(
            $supplierId,
            $environment,
            $regularSubmissionId,
        );
        if ($rows === [] || $rows[0]['id'] !== $regularSubmissionId
            || $rows[0]['submission_kind'] !== 'regular'
        ) {
            throw new JmhzXmlException(
                'jmhz_effective_state_root_invalid',
                'Řádné podání nebylo nalezeno ve stejné firmě a prostředí.',
            );
        }
        $chain = [];
        foreach ($rows as $row) {
            self::assertNotReadyCorrection($row);
            $description = $this->frozen->describe(
                $supplierId,
                $environment,
                $row['id'],
            );
            $evidence = $this->repository->listJmhzReceiptEvidenceForSubmission(
                $supplierId,
                $environment,
                $row['id'],
            );
            $chain[] = $this->withManualAcceptance(
                $supplierId,
                $environment,
                $this->submissionEvidence($row['id'], $description, $evidence),
            );
        }

        return $this->resolver->resolve($chain, $currentEmploymentExternalIdentifiers);
    }

    public function assertNoReadyCorrection(int $supplierId, string $environment, int $regularSubmissionId): void
    {
        foreach ($this->repository->jmhzChainForRoot($supplierId, $environment, $regularSubmissionId) as $row) {
            self::assertNotReadyCorrection($row);
        }
    }

    /** @param array{id:int,status:string,submission_kind:string} $row */
    private static function assertNotReadyCorrection(array $row): void
    {
        if ($row['submission_kind'] !== 'regular' && $row['status'] === 'ready') {
            throw new JmhzXmlException(
                'jmhz_effective_state_correction_pending',
                "Navazující podání č. {$row['id']} je připravené k odeslání. Nejdřív vyřešte toto podání.",
                context: ['pending_submission_id' => $row['id']],
            );
        }
    }

    /**
     * Jedno podání dostane od ČSSZ DVA protokoly a každý mluví o jiné vrstvě.
     *
     * Obálka GovTalk („Podání bylo přijato") je výsledek PŘÍJMU na DIS: prošla
     * kontrola vstupu a věta se předala ke zpracování. Hlásí `result="OK"`
     * i u formuláře, který cJMHZ vzápětí odmítne. Teprve protokol o zpracování
     * říká, co se doopravdy zaevidovalo — a jen zúžit, nikdy rozšířit.
     *
     * Ověřeno na hlášení za 08/2026: zapečetěná obálka „přijato" + formulář OK,
     * protokol o zpracování „částečně přijato" + týž formulář odmítnutý chybou
     * 40244. Dokud se to bralo jako rozpor, spadl celý efektivní stav a opravné
     * hlášení nešlo sestavit. Nejde o rozpor, ale o dvě různé otázky.
     *
     * Rozšíření zpátky na „přijato" se proto ignoruje; opačné pořadí protokolů
     * dá tentýž výsledek, takže na pořadí doručení nezáleží. Skutečný rozpor
     * (dvě různá odmítnutí téhož) tady vzniknout nemůže — každé podání
     * zpracovává cJMHZ jednou a další verdikt patří až návaznému podání.
     */
    private static function narrower(?string $current, ?string $candidate): ?string
    {
        $rank = [
            'accepted' => 0,
            'partially_accepted' => 1,
            'rejected' => 2,
        ];
        if ($candidate === null || !isset($rank[$candidate])) {
            return $current;
        }
        if ($current === null || !isset($rank[$current])) {
            return $candidate;
        }

        return $rank[$candidate] > $rank[$current] ? $candidate : $current;
    }

    /**
     * Podání, které účetní ručně potvrdila jako přijaté BEZE ZMĚNY a ke kterému
     * nedorazil žádný ověřený verdikt ČSSZ, platí jako přijaté celé.
     *
     * Bez toho by ruční přijetí nemělo stejné následky jako ověřené: opravné
     * ani stornovací hlášení by k němu nešlo sestavit. Ověřený verdikt má
     * vždy přednost (i pozdější). Varianta „ČSSZ podání upravila" se tu
     * záměrně nepoužije — upravená data u ČSSZ neodpovídají zmrazenému XML,
     * takže z něj stav formulářů odvodit nejde.
     *
     * @param array<string,mixed> $evidence
     * @return array<string,mixed>
     */
    private function withManualAcceptance(int $supplierId, string $environment, array $evidence): array
    {
        if ($this->manualAcceptances === null || $evidence['remote_status'] !== null) {
            return $evidence;
        }
        $manual = $this->manualAcceptances->latest(
            $supplierId,
            $environment,
            (int) $evidence['submission_id'],
        );
        if ($manual === null || $manual['variant'] !== 'unchanged') {
            return $evidence;
        }
        $forms = $evidence['forms'];
        if ($forms === [] && $evidence['submission_type'] !== 'S') {
            $forms = $this->frozen->describe(
                $supplierId,
                $environment,
                (int) $evidence['submission_id'],
            )['forms'];
        }
        foreach ($forms as &$form) {
            $form['remote_status'] = 'accepted';
        }
        unset($form);

        return [
            ...$evidence,
            'trusted' => true,
            'remote_status' => 'accepted',
            'forms' => array_values($forms),
        ];
    }

    /**
     * @param array{submission_type:string,forms:list<array<string,mixed>>} $description
     * @param list<array<string,mixed>> $evidence
     * @return array<string,mixed>
     */
    private function submissionEvidence(int $submissionId, array $description, array $evidence): array
    {
        if ($evidence === []) {
            return [
                'submission_id' => $submissionId,
                'submission_type' => $description['submission_type'],
                'trusted' => false,
                'remote_status' => null,
                'forms' => [],
            ];
        }
        /** @var array<string,array<string,mixed>> $formsByGuid */
        $formsByGuid = [];
        foreach ($description['forms'] as $form) {
            $formsByGuid[(string) $form['form_guid']] = $form + ['remote_status' => null];
        }
        $trusted = true;
        $terminalStatus = null;
        $outcomes = [];
        foreach ($evidence as $row) {
            $receiptStatus = $row['remote_status'] ?? null;
            if (($row['protocol_code'] ?? null) !== 'CSSZ_JMHZ') {
                // Převzetí VREP je legitimní součást transportního ledgeru,
                // ale neurčuje výsledek JMHZ. Jiný kód smí být ignorován jen
                // dokud netvrdí konečný stav podání.
                if (in_array($receiptStatus, ['accepted', 'partially_accepted', 'rejected'], true)) {
                    $trusted = false;
                }
                continue;
            }
            if (($row['verification_status'] ?? null) !== 'trusted') {
                $trusted = false;
                continue;
            }
            if (in_array($receiptStatus, ['accepted', 'partially_accepted', 'rejected'], true)) {
                $terminalStatus = self::narrower($terminalStatus, $receiptStatus);
            }
            $guid = $row['form_guid'] ?? null;
            if (!is_string($guid)) {
                continue;
            }
            $guid = strtoupper($guid);
            if (!isset($formsByGuid[$guid])) {
                throw new JmhzXmlException(
                    'jmhz_effective_state_protocol_conflict',
                    'Podepsaný protokol odkazuje na formulář mimo zmrazené podání.',
                );
            }
            $status = $row['form_remote_status'] ?? null;
            $outcomes[$guid] = self::narrower($outcomes[$guid] ?? null, $status);
            foreach ([
                'external_person_reference' => 'person_external_identifier',
                'external_employment_reference' => 'employment_external_identifier',
            ] as $source => $target) {
                $protocolValue = $row[$source] ?? null;
                $frozenValue = $formsByGuid[$guid][$target] ?? null;
                if (is_string($protocolValue) && is_string($frozenValue)
                    && !hash_equals($frozenValue, $protocolValue)
                ) {
                    throw new JmhzXmlException(
                        'jmhz_effective_state_protocol_conflict',
                        'Identita formuláře v protokolu neodpovídá zmrazenému XML.',
                    );
                }
                if ($frozenValue === null && is_string($protocolValue)) {
                    $formsByGuid[$guid][$target] = $protocolValue;
                }
            }
        }
        foreach ($formsByGuid as $guid => &$form) {
            $status = $outcomes[$guid] ?? null;
            if ($status === null && $terminalStatus === 'accepted') {
                $status = 'accepted';
            } elseif ($status === null && $terminalStatus === 'rejected') {
                $status = 'rejected';
            }
            $form['remote_status'] = $status;
        }
        unset($form);

        return [
            'submission_id' => $submissionId,
            'submission_type' => $description['submission_type'],
            'trusted' => $trusted,
            'remote_status' => $terminalStatus,
            'forms' => array_values($formsByGuid),
        ];
    }
}
