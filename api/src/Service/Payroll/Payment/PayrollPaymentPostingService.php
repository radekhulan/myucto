<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Payment;

use MyInvoice\Repository\AccountingModeRepository;
use MyInvoice\Repository\BankPostingSuggestionRepository;
use MyInvoice\Repository\Payroll\PayrollPaymentPostingRepository;
use MyInvoice\Service\Accounting\Bank\BankAnalyticAssigner;
use MyInvoice\Service\Accounting\Bank\BankAnalyticResolver;
use MyInvoice\Service\Accounting\Pair\JournalPairer;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Payroll\PayrollAccountingDefaults;
use MyInvoice\Service\Payroll\Posting\PayrollPostingProportion;

/**
 * Účetní protizápis spárované mzdové platby (Ú-16).
 *
 * ── Proč to není prosté „spárováno = zaúčtuj 336/221" ───────────────────────
 * `private/Mzdy/04-UCETNI-MUSTEK.md` říká výslovně: „peněžní účty se v předpisu
 * mzdy nepoužijí; úhradu účtuje banka nebo pokladní doklad." A je to tak
 * správně — pohyb je JEDEN a zaúčtovat ho smí právě jeden modul:
 *
 *   * POKLADNA účtuje vždycky. Pokladní doklad se bez zaúčtování ani nestane
 *     platebním důkazem ({@see PayrollPaymentReconciliationService::assertEvidence()}
 *     vyžaduje `status='posted'`), takže mzdová strana by ho zaúčtovala PODRUHÉ.
 *   * BANKA účtuje někdy. Odvod na předčíslí 0710 chytne
 *     {@see \MyInvoice\Service\Accounting\Bank\Detect\TaxRemittanceDetector} a
 *     zaúčtuje ho 336/221 sám — dokonce na tutéž analytiku, kterou mzdový můstek
 *     kreditoval. Stejně tak vlastní pravidlo firmy v režimu `auto`. Přitom
 *     `match_status` zůstává `unmatched`, takže pohyb dál vyhovuje mzdovému
 *     párování a NIC by tomu druhému zápisu nezabránilo.
 *
 * Mzdy proto NEJSOU druhým účtovacím kanálem. Doplňují jedinou skutečnou díru:
 * nespárovaný bankovní pohyb, na který nesedlo žádné pravidlo ani detektor —
 * ten dnes v deníku nekončí vůbec a zůstatek 331/336/342/379 kvůli němu tiše
 * zůstává otevřený, přestože se závazek reálně zaplatil. Existující zápis mzdy převezmou jako `posted_elsewhere`, pokud na něm
 * odpovídají účty, směr i částka úhrady.
 *
 * ── Idempotence ─────────────────────────────────────────────────────────────
 * Nevymýšlí se znovu. Protizápis jde do deníku pod
 * `source_type='payroll_payment'` a `source_id = payroll_payment_matches.id`,
 * takže ho drží `uq_je_supplier_source` z migrace 1007 — jedno spárování, jeden
 * zápis. Před zápisem se navíc čte
 * {@see \MyInvoice\Repository\JournalEntryRepository::findBySourceForUpdate()},
 * aby opakované volání (replay idempotentního požadavku, opakované párování)
 * vrátilo existující zápis místo pádu na unikátní index.
 *
 * ── Storno ──────────────────────────────────────────────────────────────────
 * Nepoužívá se `PostingService::reverse()`. Storno platby je na mzdové straně
 * VLASTNÍ řádek `payroll_payment_matches` se `event_kind='reversed'` a záporným
 * `amount_minor`, takže dostane vlastní zápis s obrácenými stranami a vlastní
 * `source_id`. Obě strany tak zůstávají v deníku vidět a `reversed_by` se nikde
 * nepřepisuje.
 *
 * ── Zámky ───────────────────────────────────────────────────────────────────
 * Žádný vlastní. Roční mzdový zámek už ověřil
 * {@see \MyInvoice\Repository\Payroll\PayrollPaymentMatchRepository::insert()}
 * ({@see \MyInvoice\Service\Payroll\PayrollYearCloseGuard::assertOpenForLiability()}),
 * stav účetního období a `locked_until` hlídá {@see PostingService::postDocument()}.
 * Zamčené období se NEOBCHÁZÍ a zároveň NESMÍ shodit párování platby: účetní
 * musí mít možnost platbu zaevidovat i tehdy, když se do knih zrovna nedostane.
 * `PostingException` se proto zachytí a uloží jako `skipped` s vlastním kódem —
 * díra je pojmenovaná a dohledatelná, ne tichá.
 */
final class PayrollPaymentPostingService
{
    /**
     * Druhy závazků, které mzdový můstek NEÚČTUJE, takže není co odúčtovat.
     *
     * Benefity placené třetí straně vznikají vlastním dokladem (přijatá
     * faktura, interní doklad) a v deníku už závazek mají odtud. Shodný seznam
     * drží informativní kategorie `unposted_liabilities` v
     * {@see \MyInvoice\Service\Payroll\Posting\PayrollPostingReconciliationService}.
     *
     * Zákonné pojištění odpovědnosti zaměstnavatele tu není: pojistitel žádný
     * doklad nevystavuje, předpis proto zakládá mzdový modul sám
     * ({@see PayrollAccidentInsurancePosting}) a úhrada se účtuje proti účtu
     * toho předpisu. Závazek bez předpisu (starší, daňová evidence) se ale
     * dál neúčtuje — viz {@see self::accidentInsuranceAccount()}.
     *
     * @var list<string>
     */
    private const UNPOSTED_LIABILITY_KINDS = [
        'benefit',
        'other',
    ];

    /**
     * Druh závazku → klíč předkontace, na které závazek visí.
     *
     * `net_wage` tu ZÁMĚRNĚ není: závazkový účet čisté mzdy plyne z typu
     * pracovního vztahu (331 zaměstnanec, 366 společník i člen orgánu) a jeden
     * člověk může mít vztahy obojího druhu najednou. Řeší ho
     * {@see self::netWageAmounts()}.
     *
     * @var array<string,string>
     */
    private const LIABILITY_ACCOUNT_KEYS = [
        'advance_tax' => 'income_tax_credit',
        'withholding_tax' => 'withholding_tax_credit',
        'deduction' => 'other_deductions_credit',
        'enforcement' => 'enforcement_deductions_credit',
        // Insolvenční srážka sdílí účet s exekuční — je to totéž zadržení
        // z výplaty na cizí pohledávku, jen podle jiného zákona. Rozlišuje je
        // `liability_kind` a reconciliace je počítá v jedné kategorii.
        'insolvency' => 'enforcement_deductions_credit',
        'risky_savings' => 'risky_savings_credit',
    ];

    public function __construct(
        private readonly PayrollPaymentPostingRepository $repository,
        private readonly PayrollInsurancePaymentAccounts $insurancePayments,
        private readonly PostingService $posting,
        private readonly AccountingModeRepository $accountingModes,
        private readonly ?BankAnalyticResolver $bankAnalytics = null,
        private readonly ?BankPostingSuggestionRepository $bankSuggestions = null,
        private readonly ?PayrollAccidentInsurancePosting $accidentInsurance = null,
    ) {}

    public function lockNetWageRun(int $supplierId, string $referenceKind, int $referenceId): void
    {
        $this->repository->lockNetWageRun($supplierId, $referenceKind, $referenceId);
    }

    /**
     * Závazkové účty, které má výplata čisté mzdy vyrovnat, a částky na nich.
     *
     * Prázdné pole znamená, že účet před zaúčtováním mzdy nejde určit.
     *
     * @return array<string,int>
     */
    public function netWageSplit(int $supplierId, int $liabilityId, int $amountMinor): array
    {
        $liability = $this->repository->liability($supplierId, $liabilityId);
        if ($liability === null || $liability['liability_kind'] !== 'net_wage') {
            return [];
        }

        return array_filter(
            $this->netWageAmounts($supplierId, $liability, ['id' => 0], $amountMinor) ?? [],
        );
    }

    /**
     * Zaúčtuje pohyb spárované platby a výsledek si poznamená na spárování.
     *
     * Volá se UVNITŘ transakce párování, hned po založení řádku
     * `payroll_payment_matches` — protizápis a spárování musí vzniknout
     * společně, jinak by pád jednoho nechal druhé viset.
     *
     * @param array{
     *   id:int,
     *   liability_id:int,
     *   event_kind:string,
     *   source_match_id:?int,
     *   amount_minor:int,
     *   evidence_amount_minor:int,
     *   bank_statement_id:?int,
     *   bank_transaction_id:?int,
     *   cash_document_id:?int,
     *   actual_payment_date:string
     * } $match uložený řádek spárování
     * @return array{status:string,journal_entry_id:?int,reason:?string}
     */
    public function postForMatch(
        int $supplierId,
        array $match,
        ?int $userId,
    ): array {
        $outcome = $this->resolve($supplierId, $match, $userId);
        $this->repository->markPosting(
            $supplierId,
            $match['id'],
            $outcome['status'],
            $outcome['journal_entry_id'],
            $outcome['reason'],
        );
        if ($match['bank_transaction_id'] !== null && in_array($outcome['status'], ['posted', 'posted_elsewhere'], true)) {
            $this->bankSuggestions?->supersedePendingForTx(
                $supplierId,
                $match['bank_transaction_id'],
                'payroll_payment',
            );
        }

        return $outcome;
    }

    /** @return array{status:string,journal_entry_id:?int,reason:?string} */
    private function resolve(
        int $supplierId,
        array $match,
        ?int $userId,
    ): array {
        $paymentDate = $match['actual_payment_date'];
        $year = (int) substr($paymentDate, 0, 4);
        if ($this->accountingModes->forYear($supplierId, $year) !== 'double_entry') {
            return self::outcome('not_applicable');
        }

        $cashDocumentId = $match['cash_document_id'];
        $evidence = null;
        if ($cashDocumentId !== null) {
            $externalEntryId = $this->repository->cashEntryId($supplierId, $cashDocumentId);
            if ($externalEntryId === null) {
                return self::outcome('skipped', null, 'cash_document_not_posted');
            }
        } else {
            $statementId = $match['bank_statement_id'];
            $transactionId = $match['bank_transaction_id'];
            if ($statementId === null || $transactionId === null) {
                return self::outcome('skipped', null, 'evidence_incomplete');
            }
            $evidence = $this->repository->bankEvidence($supplierId, $statementId, $transactionId);
            if ($evidence === null) {
                return self::outcome('skipped', null, 'evidence_incomplete');
            }
            $externalEntryId = $evidence['bank_entry_id'];
            // Avízo převezme a zaúčtuje až odpovídající položka oficiálního výpisu.
            if ($externalEntryId === null && $evidence['evidence_source'] !== 'statement') {
                return self::outcome('skipped', null, 'email_notice_provisional');
            }
        }

        $liability = $this->repository->liability(
            $supplierId,
            $match['liability_id'],
        );
        if ($liability === null) {
            return self::outcome('skipped', null, 'liability_not_found');
        }
        if (in_array(
            $liability['liability_kind'],
            self::UNPOSTED_LIABILITY_KINDS,
            true,
        )) {
            return $externalEntryId === null
                ? self::outcome('skipped', null, 'liability_posted_elsewhere')
                : self::outcome('posted_elsewhere', $externalEntryId);
        }

        $accountAmounts = null;
        $amountMinor = abs($match['amount_minor']);
        if ($amountMinor === 0) {
            return self::outcome('skipped', null, 'zero_amount');
        }
        if ($liability['liability_kind'] === 'net_wage') {
            $accountAmounts = $this->netWageAmounts($supplierId, $liability, $match, $amountMinor);
            if ($accountAmounts === null) {
                if ($externalEntryId !== null) {
                    throw new \InvalidArgumentException('Nelze ověřit účet čisté mzdy. Nejdříve zaúčtujte mzdový předpis a zkontrolujte účty pohybu v deníku.');
                }
                return self::outcome('skipped', null, 'ambiguous_net_wage_account');
            }
            $liabilityAccount = null;
        } elseif (in_array($liability['liability_kind'], ['social_insurance', 'health_insurance'], true)) {
            $accountAmounts = $this->insurancePayments->amounts($supplierId, $liability, $match);
            if ($accountAmounts === null) {
                if ($externalEntryId !== null) {
                    throw new \InvalidArgumentException('Nelze ověřit účty pojistného. Nejdříve zaúčtujte mzdový předpis a zkontrolujte účty pohybu v deníku.');
                }
                return self::outcome('skipped', null, 'ambiguous_insurance_account');
            }
            $liabilityAccount = null;
        } elseif ($liability['liability_kind'] === 'statutory_insurance') {
            $liabilityAccount = $this->accidentInsuranceAccount($supplierId, $liability);
            if ($liabilityAccount === null) {
                return $externalEntryId === null
                ? self::outcome('skipped', null, 'liability_posted_elsewhere')
                : self::outcome('posted_elsewhere', $externalEntryId);
            }
        } else {
            $snapshot = $this->repository->revisionSnapshot(
                $supplierId,
                $liability['revision_id'],
            );
            if ($snapshot === null) {
                return self::outcome('skipped', null, 'revision_snapshot_missing');
            }
            $accounts = self::frozenAccounts($snapshot);
            if ($accounts === null) {
                return self::outcome('skipped', null, 'revision_snapshot_missing');
            }

            $liabilityAccount = self::institutionAccount($accounts, $liability['liability_kind']);
        }
        if ($liabilityAccount === null && $accountAmounts === null) {
            return self::outcome('skipped', null, 'unknown_liability_account');
        }

        // Znaménko peněz: odchozí závazek peníze UBÍRÁ, příchozí vratka je
        // přidává; storno nese zápornou částku, takže obojí obrací samo.
        $moneySigned = ($liability['direction'] === 'incoming' ? 1 : -1)
            * $match['amount_minor'];
        $amount = bcdiv((string) $amountMinor, '100', 2);
        $moneySide = $moneySigned > 0 ? 'debit' : 'credit';
        $liabilitySide = $moneySigned > 0 ? 'credit' : 'debit';

        $expected = array_filter($accountAmounts ?? [$liabilityAccount => $amountMinor]);
        if ($externalEntryId !== null) {
            if ($liability['liability_kind'] === 'net_wage') {
                $expected = $this->netWageCoveredByEntry(
                    $supplierId, $externalEntryId, $liability, $match, $amountMinor, $moneySigned > 0, $cashDocumentId !== null,
                ) ?? $expected;
            }
            $this->assertExternalPosting(
                $supplierId, $externalEntryId, $expected, $match['evidence_amount_minor'], $moneySigned > 0, $cashDocumentId !== null,
            );
            return self::outcome('posted_elsewhere', $externalEntryId);
        }

        $lines = [];
        foreach ($expected as $account => $minor) {
            $lines[] = [
                'account_code' => (string) $account,
                'side' => $minor > 0 ? $liabilitySide : $moneySide,
                ...($minor < 0 ? ['pair_role' => JournalPairer::ROLE_ROUNDING] : []),
                'amount' => bcdiv((string) abs($minor), '100', 2),
            ];
        }
        $lines[] = [
            'account_code' => BankAnalyticAssigner::BANK_SYNTHETIC,
            'side' => $moneySide,
            'amount' => $amount,
        ];
        // Analytika vlastního bankovního účtu (221.xxx) — týž překlad, jaký
        // dělá bankovní modul, ať úhrada nesedí na jiném účtu než zbytek pohybů
        // z téhož výpisu. Bez resolveru zůstane syntetika 221, kterou má
        // v osnově každá firma.
        $lines = $this->bankAnalytics?->apply(
            $supplierId,
            [
                'recipient_account' => $evidence['recipient_account'],
                'recipient_bank' => $evidence['recipient_bank'],
            ],
            $lines,
        ) ?? $lines;

        try {
            $entryId = $this->posting->postDocument(
                $supplierId,
                'payroll_payment',
                $match['id'],
                $lines,
                [
                    'entry_date' => $paymentDate,
                    'document_no' => 'MZP-' . $match['id'],
                    'description' => 'Úhrada mzdového závazku '
                        . $liability['liability_kind'],
                    'posted' => true,
                    'posted_by' => $userId,
                    'user_id' => $userId,
                ],
            );
        } catch (PostingException $exception) {
            // Zamčené období, chybějící období, uzamčené datum, neznámý účet.
            // Párování platby kvůli tomu spadnout NESMÍ — účetní musí platbu
            // zaevidovat i tehdy, když se do knih zrovna nedostane. Důvod se
            // uloží, takže díra je pojmenovaná, ne tichá.
            return self::outcome(
                'skipped',
                null,
                substr($exception->getMessage(), 0, 64),
            );
        }

        return self::outcome('posted', $entryId);
    }

    /**
     * Kontace dokladu, který z otevřené mzdy vyrovnává jen některé její účty.
     *
     * Pokladní doklad má jediný protiúčet, takže mzda rozdělená na 331 a 366 se
     * vyplácí dvěma doklady. Každý platí, dokud na svém účtu nevyrovná víc,
     * než kolik tam mzdě zbývá.
     *
     * @param array<string,mixed> $liability
     * @param array<string,mixed> $match
     * @return array<string,int>|null
     */
    private function netWageCoveredByEntry(
        int $supplierId,
        int $entryId,
        array $liability,
        array $match,
        int $amount,
        bool $incoming,
        bool $cash,
    ): ?array {
        $open = $this->netWageOpen($supplierId, $liability, $match, $amount);
        [$money, $counterpart] = $this->entrySides($supplierId, $entryId, $incoming, $cash);
        if ($open === null || $money !== $amount || array_sum($counterpart) !== $amount) {
            return null;
        }
        foreach ($counterpart as $account => $minor) {
            if ($minor <= 0 || $minor > ($open[$account] ?? 0)) {
                return null;
            }
        }

        return $counterpart;
    }

    /** @return array{0:int,1:array<string,int>} peníze a protiúčty zápisu */
    private function entrySides(int $supplierId, int $entryId, bool $incoming, bool $cash): array
    {
        $counterpart = [];
        $money = 0;
        $moneyAccount = $cash ? '211' : BankAnalyticAssigner::BANK_SYNTHETIC;
        foreach ($this->repository->postedEntryBalances($supplierId, $entryId) as $account => $minor) {
            $signed = $incoming ? $minor : -$minor;
            if (substr((string) $account, 0, 3) === $moneyAccount) {
                $money += $signed;
            } else {
                $counterpart[$account] = -$signed;
            }
        }

        return [$money, $counterpart];
    }

    /** @param array<string,int> $expected */
    private function assertExternalPosting(
        int $supplierId,
        int $entryId,
        array $expected,
        int $evidenceAmount,
        bool $incoming,
        bool $cash,
    ): void {
        [$money, $counterpart] = $this->entrySides($supplierId, $entryId, $incoming, $cash);
        ksort($expected);
        ksort($counterpart);
        if ($money === array_sum($expected) && $counterpart === $expected) {
            return;
        }
        if (count($expected) === 1 && count($counterpart) === 1
            && array_key_first($expected) === array_key_first($counterpart)
            && $money === $evidenceAmount && $money > array_sum($expected) && $money === array_sum($counterpart)
        ) {
            return;
        }

        throw new \InvalidArgumentException(sprintf(
            'Účetní zápis pohybu č. %d nevyrovnává mzdový závazek na účtu %s v požadované částce a směru. Opravte účtování pohybu v bance nebo pokladně a spárování zopakujte.',
            $entryId, implode(', ', array_keys($expected)),
        ));
    }

    /**
     * Účet závazku zákonného pojištění odpovědnosti — ten, na kterém stojí
     * předpis PRÁVĚ TOHOTO řádku závazku. Bez předpisu `null`: závazek, který
     * v deníku není, se úhradou odúčtovat nesmí, jinak by 379 zůstala
     * debetní.
     *
     * @param array<string,mixed> $liability
     */
    private function accidentInsuranceAccount(int $supplierId, array $liability): ?string
    {
        $id = $liability['id'] ?? null;
        $direction = $liability['direction'] ?? null;
        if ($this->accidentInsurance === null
            || !is_int($id)
            || !in_array($direction, ['outgoing', 'incoming'], true)
        ) {
            return null;
        }

        return $this->accidentInsurance->liabilityAccount($supplierId, $id, $direction);
    }

    /**
     * Zmrazená sada předkontací revize (`employer.accounting_accounts`).
     *
     * Bere se ZMRAZENÁ, ne dnešní: úhrada musí odúčtovat týž účet, který mzdový
     * můstek u té revize kreditoval. S dnešním nastavením by firma, která si
     * mezitím kontaci změnila, odúčtovala jiný účet a obě salda by se rozešla.
     *
     * @param array<string,mixed> $snapshot
     * @return array<string,string>|null
     */
    private static function frozenAccounts(array $snapshot): ?array
    {
        $employer = $snapshot['employer'] ?? null;
        $accounts = is_array($employer) ? ($employer['accounting_accounts'] ?? null) : null;
        if (!is_array($accounts) || array_is_list($accounts)) {
            return null;
        }
        $result = [];
        foreach ($accounts as $key => $code) {
            if (is_string($key) && is_string($code) && $code !== '') {
                $result[$key] = $code;
            }
        }

        return $result === [] ? null : $result;
    }

    /**
     * Závazkový účet institucionálního odvodu.
     *
     * Snapshot, který nový klíč nenese, se chová stejně jako při zaúčtování
     * mzdy: degraduje na účet, na kterém závazek u té revize skutečně skončil
     * ({@see PayrollAccountingDefaults::SNAPSHOT_GATED_ACCOUNTS}). Kdyby se
     * použil nový, úhrada by odúčtovala účet, na kterém nikdy nic nebylo.
     *
     * @param array<string,string> $accounts
     */
    private static function institutionAccount(
        array $accounts,
        string $liabilityKind,
    ): ?string {
        $key = self::LIABILITY_ACCOUNT_KEYS[$liabilityKind] ?? null;
        if ($key === null) {
            return null;
        }
        if (!PayrollAccountingDefaults::snapshotAllowsSplit($accounts, $key)) {
            // Doslovná historická hodnota má přednost: rizikové spoření
            // sourozence nemá a účtovalo se na konstantu, ne na firemní účet
            // srážek. Zrcadlo PayrollPostingLineBuilder::riskySavingsAccount().
            $preSplit = PayrollAccountingDefaults::preSplitCode($key);
            if ($preSplit !== null) {
                return $preSplit;
            }
            $key = match ($key) {
                'withholding_tax_credit' => 'income_tax_credit',
                'enforcement_deductions_credit' => 'other_deductions_credit',
                default => $key,
            };
        }
        $code = $accounts[$key] ?? PayrollAccountingDefaults::defaultCode($key);

        return is_string($code) && $code !== '' ? $code : null;
    }

    /**
     * @param array<string,mixed> $liability
     * @param array<string,mixed> $match
     * @return array<string,int>|null
     */
    private function netWageAmounts(int $supplierId, array $liability, array $match, int $amount): ?array
    {
        $open = $this->netWageOpen($supplierId, $liability, $match, $amount);
        if ($open === null || array_sum($open) < $amount) {
            return null;
        }

        return PayrollPostingProportion::split($amount, $open);
    }

    /**
     * Zůstatky čisté mzdy po účtech, které zbývá vyrovnat.
     *
     * @param array<string,mixed> $liability
     * @param array<string,mixed> $match
     * @return array<string,int>|null
     */
    private function netWageOpen(int $supplierId, array $liability, array $match, int $amount): ?array
    {
        $employeeId = $liability['employee_id'];
        $runId = $liability['run_id'];
        if ($employeeId === null) {
            return null;
        }

        $sourceMatchId = $match['source_match_id'] ?? null;
        $batch = $this->repository->wagePostingBatch($supplierId, $runId);
        $balances = $this->repository->wageMovementBalances(
            $supplierId, $runId, $employeeId, $match['id'], $sourceMatchId,
        );
        if ($sourceMatchId !== null) {
            if ($liability['direction'] === 'incoming') {
                $balances = array_map(static fn (int $minor): int => -$minor, $balances);
            }
        } elseif ($batch !== null) {
            $snapshot = $this->repository->revisionSnapshot($supplierId, $batch['revision_id']);
            if ($snapshot === null) {
                return null;
            }
            $employments = [];
            $nonCashInputs = [];
            foreach ($snapshot['people'] ?? [] as $person) {
                if (($person['employee']['id'] ?? null) !== $employeeId) {
                    continue;
                }
                foreach ($person['employments'] ?? [] as $employment) {
                    $employmentId = $employment['employment']['id'];
                    $employments[] = $employmentId;
                    foreach ($employment['inputs'] ?? [] as $input) {
                        if (($input['component']['value_kind'] ?? null) === 'non_monetary') {
                            $nonCashInputs["gross:employment:{$employmentId}:input:{$input['id']}"] = true;
                        }
                    }
                }
                break;
            }
            $allocations = $this->repository->wagePostingAllocations($supplierId, $batch['id'], $employeeId, $employments);
            foreach ($allocations as $allocation) {
                $key = $allocation['allocation_key'];
                if (str_starts_with($key, 'employee:')) {
                    $isWage = str_contains($key, ':settlement:') || str_ends_with($key, ':employee-receivable:credit');
                } else {
                    $inputKey = preg_replace('/(?::non-deductible|:taxable)?:credit$/D', '', $key);
                    $isWage = str_ends_with($key, ':credit') && !isset($nonCashInputs[$inputKey]);
                }
                if ($isWage) {
                    $code = $allocation['account_code'];
                    $balances[$code] = ($balances[$code] ?? 0) + (int) $allocation['signed_minor'];
                }
            }
            if ($liability['direction'] === 'outgoing') {
                $balances = array_map(static fn (int $minor): int => -$minor, $balances);
            }
        } else {
            if ($liability['direction'] !== 'outgoing') {
                return null;
            }
            $snapshot = $this->repository->revisionSnapshot($supplierId, $liability['revision_id']);
            $accounts = $snapshot === null ? null : self::frozenAccounts($snapshot);
            $account = $accounts === null ? null : self::netWageAccountBeforePosting(
                $snapshot, $accounts, $employeeId,
            );

            return $account === null ? null : [$account => $amount];
        }

        $open = array_filter($balances, static fn (int $balance): bool => $balance > 0);
        ksort($open, SORT_STRING);

        return $open;
    }

    /**
     * @param array<string,mixed> $snapshot
     * @param array<string,string> $accounts
     */
    private static function netWageAccountBeforePosting(
        array $snapshot,
        array $accounts,
        int $employeeId,
    ): ?string {
        $people = $snapshot['people'] ?? null;
        if (!is_array($people)) {
            return null;
        }
        $codes = [];
        foreach ($people as $person) {
            if (!is_array($person)) {
                continue;
            }
            $employee = $person['employee'] ?? null;
            if (!is_array($employee)
                || (int) ($employee['id'] ?? 0) !== $employeeId
            ) {
                continue;
            }
            $employments = $person['employments'] ?? null;
            if (!is_array($employments)) {
                return null;
            }
            foreach ($employments as $employment) {
                $identity = is_array($employment)
                    ? ($employment['employment'] ?? null)
                    : null;
                $relationType = is_array($identity)
                    ? ($identity['relation_type'] ?? null)
                    : null;
                if (!is_string($relationType)) {
                    return null;
                }
                try {
                    // Tentýž závazkový účet, na který předpis vztah zaúčtoval
                    // (jednatel bez podílu 331 jen se zmrazenou předkontací).
                    $code = PayrollAccountingDefaults::relationGrossCredit(
                        $relationType,
                        $accounts,
                        $accounts,
                        $identity,
                    );
                } catch (\InvalidArgumentException) {
                    return null;
                }
                if (!is_string($code) || $code === '') {
                    return null;
                }
                $codes[$code] = true;
                foreach ($employment['inputs'] ?? [] as $input) {
                    if (($input['component']['value_kind'] ?? null) === 'non_monetary') {
                        continue;
                    }
                    $credit = $input['component']['accounting_credit_code'] ?? null;
                    if (is_string($credit) && $credit !== '') {
                        $codes[$credit] = true;
                    }
                }
            }
        }

        return count($codes) === 1 ? (string) array_key_first($codes) : null;
    }

    /** @return array{status:string,journal_entry_id:?int,reason:?string} */
    private static function outcome(
        string $status,
        ?int $journalEntryId = null,
        ?string $reason = null,
    ): array {
        return [
            'status' => $status,
            'journal_entry_id' => $journalEntryId,
            'reason' => $reason,
        ];
    }
}
