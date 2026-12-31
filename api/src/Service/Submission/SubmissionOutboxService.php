<?php

declare(strict_types=1);

namespace MyInvoice\Service\Submission;

use MyInvoice\Service\Tax\Return\TaxReturnBusy;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\Submission\SubmissionOutboxAttemptRepository;
use MyInvoice\Repository\Submission\SubmissionOutboxRepository;
use MyInvoice\Support\PeriodFilter;
use MyInvoice\Repository\Submission\SubmissionRecipientRepository;
use MyInvoice\Service\Epo\Isds\TaxSubmissionDispatchProjection;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceSubmissionService;
use MyInvoice\Service\Payroll\Submission\PayrollDispatchGate;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionDispatchProjection;
use MyInvoice\Service\Submission\Channel\AcceptanceState;
use MyInvoice\Service\Submission\Channel\AcceptanceEvidence;
use MyInvoice\Service\Submission\Channel\ChannelContext;
use MyInvoice\Service\Submission\Channel\ChannelStatus;
use MyInvoice\Service\Submission\Channel\DispatchState;
use MyInvoice\Service\Submission\Channel\Isds\DirectIsdsInboxTransport;
use MyInvoice\Service\Submission\Channel\OutboundSubmission;
use MyInvoice\Service\Submission\Channel\SubmissionChannel;
use MyInvoice\Service\Submission\Channel\SubmissionChannelException;
use MyInvoice\Service\Tax\Return\IncomeTaxSubmissionGate;
use Psr\Log\LoggerInterface;

/**
 * Orchestrace odchozí cesty: zařadit → potvrdit člověkem → odeslat →
 * sledovat stav.
 *
 * ── Tři věci, kvůli kterým tahle třída existuje ──────────────────────────────
 *
 * 1) **„Doručeno" se nikdy nestane „zpracováno".** Kanál sice vrací
 *    {@see ChannelStatus} se dvěma osami, ale tady se ještě navíc ověřuje, že
 *    ten kanál na tvrzení o vyřízení VŮBEC MÁ ({@see applyStatus()}). Kanál
 *    s `DeliveryOnly` může vrátit cokoliv — do databáze se to nedostane.
 *    Třetí pojistkou je DB: `acceptance_evidence_kind` nemá pro doručenku
 *    hodnotu, takže ji nejde zapsat ani ručním UPDATE.
 *
 * 2) **Odesílá jen člověk.** {@see confirmAndSend()} vyžaduje `$userId` a
 *    přechod `ready → sending` je jediná brána ven. Automatika (cron, import,
 *    AI) smí volat {@see enqueue()}, a tím to končí.
 *
 * 3) **Timeout uprostřed odeslání se dá dořešit.** Do zprávy se před
 *    odesláním razítkuje `correlation_reference`, takže se dá dohledáním
 *    v odeslaných zprávách zjistit, co se doopravdy stalo
 *    ({@see resolveUncertain()}).
 */
final readonly class SubmissionOutboxService
{
    private const ARTIFACT_KINDS = [
        'payroll_submission', 'tax_submission', 'document', 'payroll_xmlzam',
        'payroll_enforcement_notice',
    ];
    private const ENVIRONMENTS = ['production', 'test'];

    /**
     * Odmítnutí mazání větou, ne kódem. Klíče musí odpovídat
     * {@see SubmissionOutboxDeletionPolicy::REASONS} — API vrací kód, tohle je
     * záchranná hláška pro případ, že se někdo pokusí mazat mimo UI.
     */
    private const DELETE_REFUSALS = [
        'state' => 'Smazat jde jen zrušená odchozí zpráva. Tuhle nejdřív zrušte.',
        'sent' => 'Zpráva z aplikace odešla — je to doklad o podání a smazat ho nelze.',
        'receipt' => 'Ke zprávě je navázaná doručenka nebo příchozí zpráva z datové schránky, takže se nemaže.',
        'decided' => 'O podání už úřad rozhodl, takže se záznam nemaže.',
        'attempt' => 'V historii pokusů je zaznamenaný pokus o odeslání. Auditní stopa se nemaže.',
        'gateway' => 'Zpráva se předávala odesílací bránou datové schránky a záznam o tom se nemaže.',
        'linked' => 'Na zprávu navazuje další záznam (výzva k odstranění vad nebo navazující podání).',
    ];

    public function __construct(
        private SubmissionOutboxRepository $outbox,
        private SubmissionOutboxAttemptRepository $attempts,
        private SubmissionRecipientRepository $recipients,
        private SubmissionChannelRegistry $channels,
        private SubmissionArtifactResolver $artifacts,
        private SubmissionArtifactValidator $validator,
        private LoggerInterface $logger,
        private ?PayrollSubmissionDispatchProjection $payrollProjection,
        private ?TaxSubmissionDispatchProjection $taxProjection = null,
    ) {}

    /**
     * Zařadí podání do fronty. Smí to i automat — odeslání tím nevzniká.
     *
     * Idempotentní přes `$idempotencyKey`: opakované zařazení téhož artefaktu
     * pro téhož příjemce vrátí existující řádek.
     *
     * @param ?int $generation pořadí pokusu u artefaktu, který se smí po zrušení
     *                         nebo neúspěšném odeslání zařadit znovu (daňový snapshot)
     *
     * @return array{row:array<string,mixed>,created:bool}
     */
    public function enqueue(
        int $supplierId,
        string $environment,
        string $channel,
        string $agendaCode,
        string $artifactKind,
        int $artifactId,
        ?int $recipientId,
        ?string $subject,
        ?int $userId,
        ?int $generation = null,
    ): array {
        $this->assertEnvironment($environment);
        $this->channels->get($channel); // validace kódu kanálu

        if (!in_array($artifactKind, self::ARTIFACT_KINDS, true)) {
            throw new SubmissionChannelException('invalid_artifact_kind', 'Neznámý druh artefaktu.', 400);
        }
        $agendaCode = strtoupper(trim($agendaCode));
        if (preg_match('/^[A-Z][A-Z0-9_]{1,47}$/', $agendaCode) !== 1) {
            throw new SubmissionChannelException('invalid_agenda_code', 'Neplatný kód agendy.', 400);
        }

        $artifact = $this->artifacts->resolve($supplierId, $artifactKind, $artifactId);
        if ($artifact === null) {
            throw new SubmissionChannelException(
                'artifact_not_found',
                'Podklad k odeslání se nepodařilo najít. Vygenerujte ho znovu.',
                404,
            );
        }
        $this->validator->assertTransportAuthority(
            $artifactKind,
            $artifact,
            $environment,
            $agendaCode,
        );

        $recipientBoxId = null;
        if ($recipientId !== null) {
            $recipient = $this->recipients->findVisible($supplierId, $recipientId);
            if ($recipient === null) {
                throw new SubmissionChannelException('recipient_not_found', 'Příjemce v číselníku není.', 404);
            }
            $recipientBoxId = $recipient['isds_box_id'] !== null ? (string) $recipient['isds_box_id'] : null;
            if ($channel === 'isds' && $recipientBoxId === null) {
                throw new SubmissionChannelException(
                    'recipient_box_missing',
                    'Vybraný příjemce nemá v číselníku ID datové schránky. Doplňte ho před odesláním.',
                    409,
                );
            }
        } elseif ($channel === 'isds') {
            throw new SubmissionChannelException(
                'recipient_required',
                'Pro odeslání datovou schránkou vyberte příjemce z číselníku.',
                400,
            );
        }

        $sha = hash('sha256', $artifact['bytes']);
        $idempotencyKey = implode('|', [
            'submission-outbox.v1',
            $supplierId,
            $environment,
            $channel,
            $agendaCode,
            $artifactKind,
            $artifactId,
            $sha,
            $recipientId ?? 0,
        ]);
        // Volající, který smí tentýž artefakt po zrušení nebo neúspěchu zařadit
        // znovu, předá pořadí pokusu. Jinak by idempotence vrátila uzavřenou zprávu.
        if ($generation !== null && $generation > 0) {
            $idempotencyKey .= '|g' . $generation;
        }

        return $this->outbox->enqueue([
            'supplier_id' => $supplierId,
            'environment' => $environment,
            'channel' => $channel,
            'agenda_code' => $agendaCode,
            'recipient_id' => $recipientId,
            'recipient_box_id' => $recipientBoxId,
            'subject' => mb_substr(
                ($subject !== null && trim($subject) !== '') ? trim($subject) : $agendaCode . ' — ' . $artifact['filename'],
                0,
                255,
            ),
            'artifact_kind' => $artifactKind,
            'artifact_id' => $artifactId,
            'artifact_filename' => mb_substr($artifact['filename'], 0, 255),
            'artifact_sha256' => $sha,
            'correlation_reference' => $this->correlationReference($agendaCode),
            'created_by' => $userId,
        ], $idempotencyKey);
    }

    /**
     * Potvrzení člověkem + odeslání. Jediná cesta ven.
     *
     * Idempotence: druhé (souběžné i pozdější) potvrzení narazí na to, že
     * podání už není `ready`, a vrátí aktuální stav místo druhého odeslání.
     *
     * @return array{row:array<string,mixed>,dispatched:bool}
     */
    public function confirmAndSend(int $supplierId, int $id, int $userId, ChannelContext $context): array
    {
        $row = $this->outbox->find($supplierId, $id);
        if ($row === null) {
            throw new SubmissionChannelException('submission_not_found', 'Podání ve frontě není.', 404);
        }

        // ── Brána idempotence ──
        // `claimForSending` má v UPDATE podmínku `dispatch_state = 'ready'`,
        // takže uspěje právě jednou. Druhý požadavek dostane null a odejde
        // s aktuálním stavem — bez druhého podání u úřadu.
        $incomeTax = IncomeTaxSubmissionGate::coversMessage($row);
        try {
            if ($incomeTax && in_array((string) $row['dispatch_state'], [DispatchState::Ready->value, DispatchState::Failed->value], true)) {
                $this->assertNotBusy($supplierId, $row);
            }
            $claimed = $this->outbox->claimForSending($supplierId, $id, $userId, $context->verifiedBoxId, refuseAfterGateway: $incomeTax || PayrollDispatchGate::coversVrepIsdsOutbox($row));
        } catch (\PDOException $e) {
            throw ($incomeTax ? self::busy($e) : null) ?? $e;
        }
        if ($claimed === null) {
            $current = $this->outbox->find($supplierId, $id);
            if ($current === null) {
                throw new SubmissionChannelException('submission_not_found', 'Podání ve frontě není.', 404);
            }
            if (self::resendBlocked($current)) {
                $message = PayrollDispatchGate::coversVrepIsdsOutbox($current)
                    ? 'Uzavřenou zprávu nelze odeslat znovu. Mzdové podání znovu zařaďte do fronty.'
                    : 'Zpráva neprošla odesílací branou a znovu ji poslat nejde. Zařaďte přiznání k odeslání znovu v archivu podání.';
                throw new SubmissionChannelException('isds_gateway_message_closed', $message, 409);
            }
            return ['row' => $current, 'dispatched' => false];
        }

        try {
            $artifact = $this->artifacts->resolve($supplierId, (string) $claimed['artifact_kind'], (int) $claimed['artifact_id']);
            if ($artifact === null) {
                return [
                    'row' => $this->outbox->markFailed(
                        $supplierId,
                        $id,
                        'artifact_missing',
                        'Podklad k odeslání už v aplikaci není. Vygenerujte ho znovu a zařaďte podání do fronty znovu.',
                        (int) $claimed['row_version'],
                    ),
                    'dispatched' => false,
                ];
            }
            $this->validator->assertTransportAuthority(
                (string) $claimed['artifact_kind'],
                $artifact,
                (string) $claimed['environment'],
                (string) $claimed['agenda_code'],
            );
        } catch (SubmissionChannelException $exception) {
            return [
                'row' => $this->outbox->markFailed(
                    $supplierId,
                    $id,
                    $exception->errorCode,
                    $exception->getMessage(),
                    (int) $claimed['row_version'],
                ),
                'dispatched' => false,
            ];
        }

        // Otisk chrání před odesláním něčeho jiného, než co uživatel schválil.
        $currentSha = hash('sha256', $artifact['bytes']);
        if (!hash_equals((string) $claimed['artifact_sha256'], $currentSha)) {
            return [
                'row' => $this->outbox->markFailed(
                    $supplierId,
                    $id,
                    'artifact_changed',
                    'Podklad se od zařazení do fronty změnil. Zkontrolujte ho a zařaďte podání znovu.',
                    (int) $claimed['row_version'],
                ),
                'dispatched' => false,
            ];
        }

        $channel = $this->channels->get((string) $claimed['channel']);

        // ─── Dvě brány, které musí projít, než zpráva opustí aplikaci ───
        // Obě existují proto, že datová schránka nekontroluje NIC: obsah
        // nevaliduje a o schránce příjemce nám sama nic neřekne. Chyba by se
        // ozvala až po dnech výzvou k odstranění vad podle § 74 DŘ, nebo vůbec.
        try {
            $gate = $this->runPreSendGates($supplierId, $id, $claimed, $channel, $artifact, $context);
        } catch (SubmissionChannelException $e) {
            // Brány cestou zapisují svůj výsledek, takže verze z claimu už je
            // zastaralá — bez čerstvého načtení by zápis selhání spadl na
            // optimistickém zámku a podání zůstalo viset v `sending`.
            $current = $this->outbox->find($supplierId, $id) ?? $claimed;
            return [
                'row' => $this->outbox->markFailed(
                    $supplierId,
                    $id,
                    $e->errorCode,
                    $e->getMessage(),
                    (int) $current['row_version'],
                ),
                'dispatched' => false,
            ];
        }
        $claimed = $gate;

        // Ověření schránky příjemce je síťové volání, podklad se mohl mezitím změnit.
        try {
            $this->artifacts->assertStillDispatchable($supplierId, (string) $claimed['artifact_kind'], (int) $claimed['artifact_id'], ownMessageId: $id);
        } catch (SubmissionChannelException $e) {
            return [
                'row' => $this->outbox->markFailed($supplierId, $id, $e->errorCode, $e->getMessage(), (int) $claimed['row_version']),
                'dispatched' => false,
            ];
        }

        $attemptNo = $this->attempts->nextAttemptNo($supplierId, $id);
        // Pokus se zakládá PŘED voláním kanálu — jinak by přerušené volání
        // nezanechalo v ledgeru žádnou stopu.
        $attempt = $this->attempts->open(
            $supplierId,
            $id,
            (string) $claimed['channel'],
            $attemptNo,
            $currentSha,
            (string) $claimed['correlation_reference'],
            $userId,
        );

        $submission = new OutboundSubmission(
            outboxId: $id,
            supplierId: $supplierId,
            environment: (string) $claimed['environment'],
            agendaCode: (string) $claimed['agenda_code'],
            subject: (string) $claimed['subject'],
            recipientBoxId: $claimed['recipient_box_id'] !== null ? (string) $claimed['recipient_box_id'] : null,
            artifactFilename: (string) $claimed['artifact_filename'],
            artifactMimeType: $artifact['mime'],
            artifactBytes: $artifact['bytes'],
            artifactSha256: $currentSha,
            correlationReference: (string) $claimed['correlation_reference'],
            companions: $artifact['companions'] ?? [],
        );

        $result = $channel->send($submission, $context);
        $attemptVersion = (int) $attempt['row_version'];
        $outboxVersion = (int) $claimed['row_version'];

        return match ($result->state) {
            DispatchState::Sent => (function () use ($supplierId, $id, $attempt, $attemptVersion, $outboxVersion, $result): array {
                $this->attempts->markSent($supplierId, (int) $attempt['id'], (string) $result->externalMessageId, $attemptVersion);
                try {
                    $row = $this->outbox->markSent(
                        $supplierId,
                        $id,
                        (string) $result->externalMessageId,
                        $outboxVersion,
                    );
                } catch (\DomainException $e) {
                    // Souběžné dohledání mohlo totéž číslo zapsat dřív. Zpráva odešla, chyba by tvrdila opak.
                    $row = $this->outbox->find($supplierId, $id);
                    if ($row === null || !IncomeTaxSubmissionGate::coversMessage($row) || (string) $row['external_message_id'] !== (string) $result->externalMessageId) {
                        throw $e;
                    }
                }
                $this->projectPayrollSubmission(
                    $supplierId,
                    $row,
                    (string) $result->externalMessageId,
                );
                return [
                    'row' => $row,
                    'dispatched' => true,
                ];
            })(),
            DispatchState::SendUncertain => (function () use ($supplierId, $id, $attempt, $attemptVersion, $outboxVersion, $result): array {
                $this->attempts->markUncertain(
                    $supplierId,
                    (int) $attempt['id'],
                    (string) $result->errorCode,
                    (string) $result->errorMessage,
                    $attemptVersion,
                );
                return [
                    'row' => $this->outbox->markUncertain(
                        $supplierId,
                        $id,
                        (string) $result->errorCode,
                        (string) $result->errorMessage,
                        $outboxVersion,
                    ),
                    'dispatched' => false,
                ];
            })(),
            default => (function () use ($supplierId, $id, $attempt, $attemptVersion, $outboxVersion, $result): array {
                $this->attempts->markFailed(
                    $supplierId,
                    (int) $attempt['id'],
                    (string) $result->errorCode,
                    (string) $result->errorMessage,
                    $attemptVersion,
                );
                return [
                    'row' => $this->outbox->markFailed(
                        $supplierId,
                        $id,
                        (string) $result->errorCode,
                        (string) $result->errorMessage,
                        $outboxVersion,
                    ),
                    'dispatched' => false,
                ];
            })(),
        };
    }

    /**
     * Potvrzení JEDNOU relací pro VÍC podání najednou.
     *
     * ── Proč tohle vůbec je ──────────────────────────────────────────────────
     * Relaci Mobilního klíče vyzvedne {@see \MyInvoice\Service\Submission\Channel\Isds\MobileKeyIsdsAuthenticator::continue()}
     * jen JEDNOU — druhé volání narazí na spotřebovaný flow token. Účetní má
     * ale každý měsíc až osm podání (ČSSZ + sedm zdravotních pojišťoven);
     * potvrzovat v mobilu zvlášť pro každé by bylo nepoužitelné. Tahle metoda
     * proto v JEDNÉ už vyzvednuté relaci pošle víc podání za sebou — cookie tím
     * neopouští jeden PHP požadavek o nic víc, než u jednotlivého odeslání.
     *
     * ── Jedno selže, ostatní pokračují ──────────────────────────────────────
     * Odesílá se po jednom přes {@see confirmAndSend()} a výsledek (i chyba)
     * se sbírá per položka. Kdyby jedna vyjímka zastavila celou smyčku, zbylá
     * podání by zůstala nevyřízená, aniž by o tom účetní věděla proč zrovna ta.
     *
     * @param list<int> $ids
     * @return list<array{id:int,dispatched:bool,row:?array<string,mixed>,error_code:?string,error_message:?string}>
     */
    public function confirmAndSendBatch(int $supplierId, array $ids, int $userId, ChannelContext $context): array
    {
        $results = [];
        foreach ($ids as $id) {
            try {
                $outcome = $this->confirmAndSend($supplierId, $id, $userId, $context);
                $results[] = [
                    'id' => $id,
                    'dispatched' => $outcome['dispatched'],
                    'row' => $outcome['row'],
                    'error_code' => null,
                    'error_message' => null,
                ];
            } catch (SubmissionChannelException $e) {
                $results[] = [
                    'id' => $id,
                    'dispatched' => false,
                    'row' => null,
                    'error_code' => $e->errorCode,
                    'error_message' => $e->getMessage(),
                ];
            } catch (\DomainException $e) {
                $results[] = [
                    'id' => $id,
                    'dispatched' => false,
                    'row' => null,
                    'error_code' => 'submission_conflict',
                    'error_message' => $e->getMessage(),
                ];
            } catch (\Throwable $e) {
                // Neočekávaná chyba JEDNÉ zprávy nesmí zastavit zbytek dávky:
                // ostatní pojišťovny dostanou svou zprávu a tahle se ukáže
                // u svého řádku. Stav nejisté dopravy si řeší confirmAndSend.
                $this->logger->error('Batch dispatch item failed', [
                    'supplier_id' => $supplierId,
                    'outbox_id' => $id,
                    'error' => $e->getMessage(),
                ]);
                $results[] = [
                    'id' => $id,
                    'dispatched' => false,
                    'row' => null,
                    'error_code' => 'dispatch_failed',
                    'error_message' => 'Zprávu se nepodařilo odeslat. Ostatní zprávy dávky to neovlivnilo.',
                ];
            }
        }

        return $results;
    }

    /**
     * Zaznamená odeslání, které člověk provedl ve své vlastní datové schránce.
     *
     * ── Proč to tu vůbec je ─────────────────────────────────────────────────
     * Strojový transport nasazený není, takže {@see confirmAndSend()} u datovky
     * skončí srozumitelnou překážkou a zpráva odejde ručně. Kdyby aplikace
     * neměla jak si to zapsat, zůstalo by odeslané podání navždy
     * v „připraveno" — a to je horší lež než nic: uživatel by si myslel,
     * že podat ještě musí, nebo by podal podruhé.
     *
     * ── Co se tady liší od strojového odeslání ──────────────────────────────
     * 1. `dispatch_mode` se přepne na `manual`, čímž odpadá brána ověření
     *    schránky v ISDS. Nemá se čím naplnit a není potřeba: adresáta vybírá
     *    člověk ve své datové schránce, která neexistující schránku odmítne
     *    na místě.
     * 2. XSD kontrola PROBĚHNE, ale nemá právo veta. Zpráva už odešla; odmítnout
     *    zápis by neznamenalo, že se to nestalo. Výsledek `failed` se uloží
     *    a uživatel se o vadě dozví teď, ne až z výzvy podle § 74 DŘ.
     * 3. `sent_at` se bere z předané hodnoty, ne z hodin serveru — podání se
     *    stalo dřív, než jsme se o něm dozvěděli.
     *
     * Idempotence: opakované volání s TÝMŽ ID zprávy vrátí aktuální stav
     * a `recorded: false`. Jiné ID se odmítne — ID zprávy je jednorázové
     * přiřazení a hlídá ho i DB trigger.
     *
     * @return array{row:array<string,mixed>,recorded:bool,validation:array{status:string,checked:bool,errors:list<string>}}
     */
    public function markSentManually(
        int $supplierId,
        int $id,
        int $userId,
        string $externalMessageId,
        ?\DateTimeImmutable $sentAt = null,
        bool $fromReceipt = false,
    ): array {
        $externalMessageId = trim($externalMessageId);
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/', $externalMessageId) !== 1) {
            throw new SubmissionChannelException(
                'invalid_message_id',
                'ID datové zprávy nemá platný tvar. Najdete ho v detailu odeslané zprávy '
                . 've své datové schránce jako „ID zprávy".',
                400,
            );
        }

        $row = $this->outbox->findForDispatch($supplierId, $id);
        if ($row === null) {
            throw new SubmissionChannelException('submission_not_found', 'Podání ve frontě není.', 404);
        }
        if ((string) $row['channel'] !== 'isds') {
            throw new SubmissionChannelException(
                'manual_dispatch_not_applicable',
                'Ručně odeslat jde jen podání datovou schránkou.',
                409,
            );
        }

        $state = (string) $row['dispatch_state'];
        $tax = IncomeTaxSubmissionGate::coversMessage($row);
        $payroll = PayrollDispatchGate::coversVrepIsdsOutbox($row);
        if ($tax) {
            foreach ($this->outbox->isdsMessageOwners($supplierId, (string) $row['environment'], $externalMessageId) as $owner) {
                if ((int) $owner['id'] !== $id) {
                    throw new SubmissionChannelException('submission_already_sent', 'Toto číslo zprávy už patří jinému podání. Ověřte ho v datové schránce.', 409);
                }
            }
            $known = $this->outbox->knownMessageId($supplierId, $id);
            if ($known !== null && $known !== $externalMessageId) {
                throw new SubmissionChannelException('submission_already_sent', 'Přiznání už má doložené jiné číslo zprávy.', 409);
            }
        }
        if (!$fromReceipt && $sentAt === null && (!$tax || $known === null)) {
            $sentAt = new \DateTimeImmutable('now');
        }

        // Už odeslané: buď je to tentýž zápis podruhé (a pak se nic neděje),
        // nebo někdo tvrdí jiné ID zprávy — a to by přepsalo jediný důkaz,
        // že zpráva u příjemce je.
        if (in_array($state, [DispatchState::Sent->value, DispatchState::Delivered->value], true)) {
            if ((string) $row['external_message_id'] === $externalMessageId) {
                if ($tax && $sentAt !== null && $row['sent_at'] !== null) {
                    $this->taxProjection?->project($supplierId, $row, $externalMessageId);
                }
                return ['row' => $row, 'recorded' => false, 'validation' => $this->validationSnapshot($row)];
            }
            throw new SubmissionChannelException(
                'submission_already_sent',
                'Podání už má přiřazené ID zprávy ' . (string) $row['external_message_id']
                . '. Jiné ID k němu zapsat nejde — zkontrolujte, jestli nejde o jiné podání.',
                409,
            );
        }
        if (in_array($state, [DispatchState::Failed->value, DispatchState::Cancelled->value], true) && ($tax || $payroll)) {
            return $this->recordLateEvidence($supplierId, $row, $userId, $externalMessageId, $sentAt);
        }
        if (in_array($state, [DispatchState::Failed->value, DispatchState::Cancelled->value], true)) {
            throw new SubmissionChannelException(
                'submission_closed',
                'Tohle podání je uzavřené (' . $state . '). Zařaďte ho do fronty znovu a odešlete jako nové.',
                409,
            );
        }

        // Podklad se čte PŘED zabráním řádku: kdyby čtení selhalo až po něm, zpráva by uvázla v `sending`
        // bez ID, dohledání by ji označilo za neodeslanou a navedlo k druhému podání.
        $artifact = $row['artifact_validation_status'] === null
            ? $this->artifacts->resolveForRecord($supplierId, (string) $row['artifact_kind'], (int) $row['artifact_id'])
            : null;

        if ($state === DispatchState::Ready->value) {
            // `dispatch_mode` smí trigger změnit jen dokud je řádek `ready`,
            // takže přepnutí a zabrání musí být jeden UPDATE.
            $claimed = $this->outbox->claimForManualSending($supplierId, $id, $userId);
            if ($claimed === null) {
                $current = $this->outbox->find($supplierId, $id);
                if ($current === null) {
                    throw new SubmissionChannelException('submission_not_found', 'Podání ve frontě není.', 404);
                }
                return ['row' => $current, 'recorded' => false, 'validation' => $this->validationSnapshot($current)];
            }
            $row = $claimed;
        }

        $validation = $this->runValidationWithoutVeto($supplierId, $id, $row, $artifact);
        $row = $validation['row'];
        if (($tax && $sentAt === null) || self::sentStateRefused($row)) {
            return ['validation' => array_intersect_key($validation, ['status' => 1, 'checked' => 1, 'errors' => 1])]
                + $this->recordLateEvidence($supplierId, $row, $userId, $externalMessageId, $sentAt);
        }

        $updated = $this->outbox->markSentManually(
            $supplierId,
            $id,
            $externalMessageId,
            $sentAt,
            (int) $row['row_version'],
        );
        $this->projectPayrollSubmission(
            $supplierId,
            $updated,
            $externalMessageId,
        );

        return [
            'row' => $updated,
            'recorded' => true,
            'validation' => [
                'status' => $validation['status'],
                'checked' => $validation['checked'],
                'errors' => $validation['errors'],
            ],
        ];
    }

    /**
     * Číslo zprávy k přiznání, které fronta vede jako neodeslané nebo zrušené. Rada „odešlete jako nové“ by vedla
     * k dvojímu podání.
     *
     * Řádek fronty zůstává uzavřený: databáze nedovolí vést jako odeslanou zprávu, u které aplikace neověřila
     * schránku příjemce nebo podklad. Zprávu, která kvůli tomu uvázla při odesílání, uzavře až po zápisu důkazu.
     * Důkazem je číslo v historii pokusů, čte ho {@see IncomeTaxSubmissionGate}, a archiv se označí jako podaný.
     *
     * @param array<string,mixed> $row
     * @return array{row:array<string,mixed>,recorded:bool,validation:array{status:string,checked:bool,errors:list<string>}}
     */
    private function recordLateEvidence(int $supplierId, array $row, ?int $userId, string $messageId, ?\DateTimeImmutable $sentAt): array
    {
        $id = (int) $row['id'];
        $payroll = PayrollDispatchGate::coversVrepIsdsOutbox($row);
        $known = $this->outbox->knownMessageId($supplierId, $id);
        if ($known === null) {
            try {
                $this->attempts->recordProven($supplierId, $id, (string) $row['channel'], (string) $row['artifact_sha256'], (string) $row['correlation_reference'], $messageId, $userId);
            } catch (\PDOException $e) {
                // Tentýž důkaz právě zapsal někdo jiný (stejné pořadí pokusu).
                $known = (int) ($e->errorInfo[1] ?? 0) === 1062 ? $this->outbox->knownMessageId($supplierId, $id) : null;
                if ($known === null) {
                    throw self::busy($e) ?? $e;
                }
            }
        }
        if ($known !== null && $known !== $messageId) {
            throw new SubmissionChannelException(
                'submission_already_sent',
                $payroll ? 'Mzdové podání už má doložené jiné ID zprávy.'
                    : 'Přiznání už má doložené jiné ID zprávy. Zkontrolujte, jestli nejde o jiné podání.',
                409,
            );
        }
        if (in_array((string) $row['dispatch_state'], [DispatchState::Sending->value, DispatchState::SendUncertain->value], true)) {
            $row = $this->outbox->markFailed($supplierId, $id, 'sent_outside_queue',
                $sentAt === null ? 'Odeslání je doložené číslem zprávy. Doplňte skutečný čas odeslání z datové schránky.'
                    : ($payroll ? 'Zpráva odešla mimo frontu. Mzdové podání znovu neposílejte.'
                        : 'Zpráva odešla mimo frontu. Přiznání znovu neposílejte.'), (int) $row['row_version']);
        }
        if ($payroll) {
            $this->projectPayrollSubmission($supplierId, $row, $messageId);
        } elseif ($sentAt !== null) {
            $local = $sentAt->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
            $this->taxProjection?->project($supplierId, ['sent_at' => $local] + $row, $messageId);
        }

        return ['row' => $row, 'recorded' => $known === null, 'validation' => $this->validationSnapshot($row)];
    }

    /**
     * Připojí doručenku k podání jako důkaz o dni podání (§ 73 odst. 1 DŘ).
     *
     * ⚠️ Osy vyřízení se nedotýká a dotknout se jí nemůže: pro doručenku
     * neexistuje hodnota v `acceptance_evidence_kind` a DB trigger zápis, který
     * by při připojení doručenky hnul vyřízením, odmítne.
     *
     * @param 'correlation_reference'|'external_message_id'|'manual' $matchedBy
     * @return array{row:array<string,mixed>,attached:bool}
     */
    public function attachReceipt(
        int $supplierId,
        int $id,
        int $documentId,
        ?int $inboxMessageId,
        string $matchedBy,
    ): array {
        $row = $this->outbox->find($supplierId, $id);
        if ($row === null) {
            throw new SubmissionChannelException('submission_not_found', 'Podání ve frontě není.', 404);
        }

        $existing = $row['receipt_document_id'] !== null ? (int) $row['receipt_document_id'] : null;
        if ($existing !== null) {
            // Tatáž doručenka podruhé = nic. Jiná doručenka = odmítnutí; první
            // důkaz se nepřepisuje.
            if ($existing === $documentId) {
                return ['row' => $row, 'attached' => false];
            }
            throw new SubmissionChannelException(
                'receipt_already_attached',
                'K tomuhle podání už je připojená jiná doručenka. Nahraná doručenka zůstala '
                . 'v nezařazených — zkontrolujte, ke kterému podání patří.',
                409,
            );
        }

        $attached = $this->outbox->attachReceipt(
            $supplierId,
            $id,
            $documentId,
            $inboxMessageId,
            $matchedBy,
            (int) $row['row_version'],
        );
        $this->payrollProjection?->projectDelivery($supplierId, $attached);
        $this->taxProjection?->projectDelivery($supplierId, $attached);

        return ['row' => $attached, 'attached' => true];
    }

    /**
     * Dokončí zápis přiznání, které odešlo, ale do fronty se to nezapsalo. Číslo zprávy už aplikace zná, takže
     * přístup do datové schránky není potřeba.
     *
     * @return array<string,mixed>|null null = není co dokončit
     */
    public function adoptKnownMessage(int $supplierId, int $id): ?array
    {
        $row = $this->outbox->findForDispatch($supplierId, $id);
        if ($row === null) {
            return null;
        }
        $payroll = PayrollDispatchGate::coversVrepIsdsOutbox($row);
        $closedPayroll = $payroll && in_array($row['dispatch_state'], ['failed', 'cancelled'], true);
        if ((!$payroll && !IncomeTaxSubmissionGate::coversMessage($row))
            || (!$closedPayroll && !in_array($row['dispatch_state'], ['send_uncertain', 'sending'], true))
        ) {
            return null;
        }
        $messageId = $this->outbox->knownMessageId($supplierId, $id);
        if ($messageId === null) {
            return null;
        }
        if ($closedPayroll || self::sentStateRefused($row)) {
            return $this->proveStuckMessage($supplierId, $row, $messageId);
        }
        $sentAt = $this->outbox->knownDispatchTime($supplierId, $id);
        $updated = $sentAt !== null
            ? $this->outbox->markSentManually($supplierId, $id, $messageId, $sentAt, (int) $row['row_version'])
            : $this->outbox->markSent($supplierId, $id, $messageId, (int) $row['row_version']);
        $this->projectPayrollSubmission($supplierId, $updated, $messageId);

        return $updated;
    }

    /**
     * Dořeší podání, u kterého se odeslání přerušilo.
     *
     * Odpovědi jsou tři a všechny tři jsou legitimní:
     *   - zpráva se v odeslaných našla → podání JE odeslané, adoptujeme dmID,
     *   - zpráva tam není → nic neodešlo, podání jde bezpečně opakovat,
     *   - schránka neodpověděla → nevědomost trvá a NIC se nemění.
     * Ta třetí je důvod, proč se to nedá vyřešit jedním retry v kódu odeslání.
     *
     * @return array<string,mixed>
     */
    public function resolveUncertain(int $supplierId, int $id, ChannelContext $context): array
    {
        $row = $this->outbox->findForDispatch($supplierId, $id);
        if ($row === null) {
            throw new SubmissionChannelException('submission_not_found', 'Podání ve frontě není.', 404);
        }
        // `sending` je tu schválně vedle `send_uncertain`. Když proces zemře
        // (fatální chyba, restart poolu, výpadek) mezi voláním kanálu a zápisem
        // výsledku, zůstane řádek viset v `sending` — a to je přesně tentýž
        // druh nevědomosti: nevíme, jestli zpráva odešla. Bez tohohle by takové
        // podání nešlo dořešit vůbec.
        $recoverable = [DispatchState::SendUncertain->value, DispatchState::Sending->value];
        if (!in_array((string) $row['dispatch_state'], $recoverable, true)) {
            return $row;
        }

        $senderBox = $row['isds_sender_box_id'] ?? null;
        if ($context->environment !== (string) $row['environment'] || $context->supplierId !== $supplierId
            || ($senderBox !== null && $context->verifiedBoxId !== $senderBox)
            || ($senderBox === null && $context->verifiedBoxId !== null)) {
            if ($senderBox === null && (string) $row['dispatch_mode'] === 'gateway'
                && (IncomeTaxSubmissionGate::coversMessage($row) || PayrollDispatchGate::coversVrepIsdsOutbox($row))) {
                // Brána neřekne, ze které schránky uživatel odesílal, takže uložený přístup nejde ověřit.
                throw new SubmissionChannelException(
                    'isds_access_box_mismatch',
                    'Zprávu odeslanou bránou jde dohledat jen systémovým certifikátem firmy. Bez něj zkontrolujte odeslané zprávy v datové schránce a výsledek potvrďte v archivu podání.',
                    409,
                );
            }
            throw new SubmissionChannelException(
                'isds_access_box_mismatch',
                'Pro dohledání použijte přístup ke schránce, ze které se podání odesílalo.',
                409,
            );
        }

        $channel = $this->channels->get((string) $row['channel']);
        $probeStarted = time();
        $probe = $channel->probe((string) $row['correlation_reference'], $context);

        if (!$probe->resolved) {
            $this->logger->warning('Submission dispatch probe inconclusive', [
                'supplier_id' => $supplierId,
                'outbox_id' => $id,
                'reason' => $probe->reason,
            ]);
            return $row;
        }

        if ($probe->externalMessageId !== null) {
            if (self::sentStateRefused($row)) {
                return $this->proveStuckMessage($supplierId, $row, $probe->externalMessageId);
            }
            $updated = $this->outbox->markSent(
                $supplierId,
                $id,
                $probe->externalMessageId,
                (int) $row['row_version'],
            );
            $this->projectPayrollSubmission(
                $supplierId,
                $updated,
                $probe->externalMessageId,
            );

            return $updated;
        }

        // Přiznání, které se právě odesílá nebo v datové schránce čeká na schválení, mezi odeslanými být
        // nemusí, a přesto ještě může odejít. U brány navíc nevíme, ze které schránky uživatel odesílal,
        // takže nenalezení nic nedokazuje a uzavřít ji smí jen uživatel {@see resolveAsNotSent()}.
        if ((IncomeTaxSubmissionGate::coversMessage($row) || PayrollDispatchGate::coversVrepIsdsOutbox($row))
            && ((string) $row['dispatch_mode'] !== 'channel'
                || !DirectIsdsInboxTransport::probeCoversAttempt($row['confirmed_at'], $probeStarted)
                || $this->outbox->mayStillBeSent($supplierId, $id))) {
            return ['lookup' => 'not_found'] + $row;
        }

        return $this->outbox->markFailed(
            $supplierId,
            $id,
            'not_sent',
            'Zpráva se v odeslaných nenašla — podání neodešlo. Zařaďte ho do fronty znovu.',
            (int) $row['row_version'],
        );
    }

    /**
     * Ruční uzavření nejisté zprávy s přiznáním k dani z příjmů: uživatel ověřil v odeslaných zprávách datové
     * schránky, že tam není. Protějšek {@see \MyInvoice\Service\Epo\EpoDirectSubmissionService::resolveAsNotSubmitted()}.
     *
     * {@see resolveUncertain()} potřebuje přístup ke stejné schránce. Kdo odesílal branou nebo Mobilním klíčem,
     * uložený ho mít nemusí a nejistá zpráva by mu natrvalo zastavila i ostatní přiznání za stejný rok.
     * Co jde uzavřít, určuje {@see SubmissionOutboxRepository::NOT_SENT_RESOLVABLE_SQL}.
     *
     * @return array<string,mixed>
     */
    public function resolveAsNotSent(int $supplierId, int $submissionId, int $id, string $note, int $expectedVersion): array
    {
        $note = mb_trim($note);
        if ($note === '') {
            throw new SubmissionChannelException('resolution_note_required', 'Popište, jak jste ověřili, že zpráva neodešla.', 400);
        }
        $row = $this->outbox->find($supplierId, $id);
        if ($row === null || (string) $row['artifact_kind'] !== 'tax_submission' || (int) $row['artifact_id'] !== $submissionId) {
            throw new SubmissionChannelException('submission_not_found', 'Zpráva k tomuto podání ve frontě není. Obnovte stránku.', 404);
        }
        $resolved = IncomeTaxSubmissionGate::coversMessage($row)
            ? $this->outbox->resolveAsNotSent($supplierId, $id, 'Ručně ověřeno, že zpráva neodešla: ' . $note, $expectedVersion)
            : null;

        return $resolved ?? throw new SubmissionChannelException(
            'isds_dispatch_not_resolvable',
            'Zprávu nejde označit jako neodeslanou. Buď ještě může odejít, nebo je její odeslání doložené, nebo se mezitím změnila. Obnovte stránku.',
            409,
        );
    }

    /** @return array<string,mixed> */
    public function resolvePayrollAsNotSent(int $supplierId, string $environment, int $id, string $note, int $version): array
    {
        $note = mb_trim($note);
        if ($note === '' || mb_strlen($note) > 400 || $version <= 0) {
            throw new SubmissionChannelException('resolution_note_required', 'Popište do 400 znaků, jak jste ověřili, že zpráva neodešla.', 400);
        }
        $row = $this->outbox->find($supplierId, $id);
        if ($row === null || $row['environment'] !== $environment || !PayrollDispatchGate::coversVrepIsdsOutbox($row)) {
            throw new SubmissionChannelException('submission_not_found', 'Mzdová zpráva ve frontě neexistuje.', 404);
        }

        return $this->outbox->resolveAsNotSent(
            $supplierId, $id, 'Ručně ověřeno, že zpráva neodešla: ' . $note, $version, payroll: true,
        ) ?? throw new SubmissionChannelException(
            'isds_dispatch_not_resolvable',
            'Zprávu zatím nelze uzavřít. Buď ještě může odejít, nebo už je její odeslání doložené, nebo se mezitím změnila.',
            409,
        );
    }

    /**
     * Promítne stav zjištěný od kanálu do databáze.
     *
     * ── Tady se hlídá to nejdůležitější ──
     * Kanál, který umí doložit jen doručení, nesmí posunout osu vyřízení.
     * Kdyby budoucí adaptér (po výměně ISDS knihovny) začal vracet
     * `AcceptanceState::Accepted`, zahodí se to tady — a hlasitě, do logu,
     * protože je to chyba adaptéru, ne provozní stav.
     *
     * @return array<string,mixed>
     */
    public function applyStatus(int $supplierId, int $id, ChannelStatus $status): array
    {
        $row = $this->outbox->find($supplierId, $id);
        if ($row === null) {
            throw new SubmissionChannelException('submission_not_found', 'Podání ve frontě není.', 404);
        }

        $channel = $this->channels->get((string) $row['channel']);
        $version = (int) $row['row_version'];

        // 1) osa dopravy
        if ($status->dispatch === DispatchState::Delivered
            && $status->deliveredAt !== null
            && (string) $row['dispatch_state'] !== DispatchState::Delivered->value
            && !$this->deliveredBeforeRecordedDispatch($row, $status->deliveredAt)
        ) {
            $row = $this->outbox->markDelivered($supplierId, $id, self::notBeforeDispatch($row, $status->deliveredAt), $version);
            $version = (int) $row['row_version'];
            // Vlastní zápis až po doručení: povinnost se mění v jiné tabulce
            // a osu vyřízení tahle cesta nehýbe.
            $this->payrollProjection?->projectDelivery($supplierId, $row);
            $this->taxProjection?->projectDelivery($supplierId, $row);
        }

        // 2) osa vyřízení — jen když na to kanál má
        if ($status->acceptance === AcceptanceState::Unknown || $status->evidence === null) {
            return $row;
        }
        if (!$channel->evidenceStrength()->canProveAcceptance()) {
            $this->logger->error('Channel without processing evidence claimed acceptance — ignored', [
                'supplier_id' => $supplierId,
                'outbox_id' => $id,
                'channel' => (string) $row['channel'],
                'claimed_acceptance' => $status->acceptance->value,
            ]);
            return $row;
        }
        if ((string) $row['acceptance_state'] !== AcceptanceState::Unknown->value) {
            return $row; // rozhodnutí úřadu je jednorázové
        }

        return $this->outbox->recordAcceptance(
            $supplierId,
            $id,
            $status->acceptance->value,
            $status->evidence->value,
            $status->note,
            $version,
        );
    }

    /**
     * Promítne výsledek samostatného, kryptograficky ověřeného protokolu.
     * Doručenka sem nikdy nejde; schopnost číst protokol musí být doložená
     * pro přesnou dvojici kanál + agenda.
     *
     * @return array<string,mixed>
     */
    public function applyVerifiedProtocolOutcome(
        int $supplierId,
        int $id,
        string $remoteStatus,
        ?string $note = null,
    ): array {
        $row = $this->outbox->find($supplierId, $id);
        if ($row === null) {
            throw new SubmissionChannelException(
                'submission_not_found',
                'Podání ve frontě není.',
                404,
            );
        }
        if (AgendaReceiptCapability::forChannel(
            (string) $row['channel'],
            (string) $row['agenda_code'],
        ) !== AgendaReceiptCapability::ProcessingProtocol) {
            throw new SubmissionChannelException(
                'processing_protocol_undocumented',
                'Tahle agenda nemá doložený strojově čitelný protokol.',
                409,
            );
        }
        if ((string) $row['acceptance_state'] !== AcceptanceState::Unknown->value) {
            return $row;
        }
        $acceptance = match ($remoteStatus) {
            'accepted' => AcceptanceState::Accepted,
            'rejected', 'correction_required' => AcceptanceState::Rejected,
            default => null,
        };
        if ($acceptance === null) {
            return $row;
        }

        return $this->outbox->recordAcceptance(
            $supplierId,
            $id,
            $acceptance->value,
            AcceptanceEvidence::AgencyProtocolMessage->value,
            $note,
            (int) $row['row_version'],
        );
    }

    /** @param array<string,mixed> $row */
    private function projectPayrollSubmission(
        int $supplierId,
        array $row,
        string $externalMessageId,
    ): void {
        $this->payrollProjection?->project(
            $supplierId,
            (string) $row['artifact_kind'],
            (int) $row['artifact_id'],
            $externalMessageId,
        );
        $this->taxProjection?->project($supplierId, $row, $externalMessageId);
    }

    /**
     * Výpis fronty. Zrušené zprávy se navíc doplní o dvě věci, které z holého
     * řádku nejdou poznat a bez kterých obrazovka mlčí o tom podstatném:
     *
     *   `deletable` / `delete_blocked_reason`
     *     — jestli se zrušená zpráva smí smazat, a když ne, tak proč. Počítá se
     *       tady, aby UI tlačítko vůbec nenabídlo, místo aby ho nabídlo a pak
     *       odmítlo.
     *
     *   `source_obligation`
     *     — stav PODKLADU, ze kterého zpráva vznikla. „Zrušit" tady ruší
     *       odchozí zprávu, ne povinnost: podání dál platí a čeká na odeslání.
     *       Bez téhle věty si uživatel myslí, že zrušením podání smazal, a pak
     *       nechápe, proč mu ho mzdová fronta pořád nabízí.
     *
     * @return list<array<string,mixed>>
     */
    public function listForSupplier(int $supplierId, string $environment, int $limit = 100): array
    {
        $this->assertEnvironment($environment);

        return $this->annotate(
            $supplierId,
            $this->outbox->listForSupplier($supplierId, $environment, $limit),
        );
    }

    /**
     * Totéž stránkovaně a s filtrem období — fronta roste každý měsíc a nic se
     * z ní nemaže, takže bez stránkování starší zprávy z přehledu tiše mizely.
     *
     * @return array{items:list<array<string,mixed>>,total:int,years:list<int>}
     */
    public function listPageForSupplier(
        int $supplierId,
        string $environment,
        int $limit = SubmissionOutboxRepository::LIST_DEFAULT_LIMIT,
        int $offset = 0,
        ?PeriodFilter $period = null,
    ): array {
        $this->assertEnvironment($environment);
        $page = $this->outbox->listPageForSupplier(
            $supplierId,
            $environment,
            $limit,
            $offset,
            $period,
        );
        $page['items'] = $this->annotate($supplierId, $page['items']);

        return $page;
    }

    /**
     * Doplní řádkům to, co se nedá spočítat v SQL: jestli jde zprávu smazat,
     * proč ne a jak na tom je podklad, ze kterého vznikla.
     *
     * Je to jedno místo pro obě cesty do seznamu ZÁMĚRNĚ. Když si stránkovaná
     * varianta obohacení okopírovala, znamenalo by to, že „Smazat" nabízí na
     * jedné obrazovce jinak než na druhé.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function annotate(int $supplierId, array $rows): array
    {
        $returns = $held = $payroll = [];
        foreach ($rows as $row) {
            $dualPayroll = PayrollDispatchGate::coversVrepIsdsOutbox($row);
            if (!$dualPayroll && !IncomeTaxSubmissionGate::coversMessage($row)) {
                continue;
            }
            if ($dualPayroll && in_array($row['dispatch_state'], ['sending', 'send_uncertain'], true)) {
                $payroll[] = (int) $row['id'];
            }
            if ($row['external_message_id'] === null && (string) $row['dispatch_state'] !== DispatchState::Ready->value) {
                $returns[] = (int) $row['id'];
            }
            if ((string) $row['dispatch_state'] === DispatchState::Sending->value && (string) $row['dispatch_mode'] === 'gateway') {
                $held[] = (int) $row['id'];
            }
        }
        $proven = $this->outbox->knownMessageIds($supplierId, $returns);
        $missingTimes = $this->outbox->missingSubmissionTimes($supplierId, array_column(array_filter($rows,
            static fn (array $row): bool => isset($proven[(int) $row['id']])
                && $row['environment'] === 'production' && IncomeTaxSubmissionGate::coversMessage($row)
        ), 'artifact_id'));
        $live = $this->outbox->liveGatewayMessages($supplierId, $held);
        $resolvable = $this->outbox->unresolvedPayrollMessages($supplierId, $payroll);
        foreach ($rows as $index => $row) {
            if (isset($resolvable[(int) $row['id']])) {
                $rows[$index]['payroll_can_verify_not_sent'] = true;
            }
            $evidence = $proven[(int) $row['id']] ?? null;
            if ($evidence !== null) {
                // Doložené odeslání, které se do fronty nezapsalo: ukaž číslo a další odeslání nenabízej.
                $rows[$index]['external_message_id'] = $evidence;
                if (IncomeTaxSubmissionGate::coversMessage($row)) {
                    $rows[$index]['sent_at_required'] = isset($missingTimes[(int) $row['artifact_id']]);
                }
            }
            if ($evidence !== null || self::resendBlocked($row)) {
                $rows[$index]['resend_blocked'] = true;
            }
            // Vypršelý koncept je nejistý hned, stejně jako v archivu podání.
            if (in_array((int) $row['id'], $held, true) && !isset($live[(int) $row['id']])) {
                $rows[$index]['dispatch_state'] = DispatchState::SendUncertain->value;
            }
            if ((string) $row['dispatch_state'] !== SubmissionOutboxDeletionPolicy::DELETABLE_STATE->value) {
                continue;
            }
            $reason = $this->deletionBlockingReason($supplierId, $row);
            $rows[$index]['deletable'] = $reason === null;
            $rows[$index]['delete_blocked_reason'] = $reason;
            $rows[$index]['source_obligation'] = $this->outbox->sourceObligation(
                $supplierId,
                (string) $row['environment'],
                (string) $row['artifact_kind'],
                (int) $row['artifact_id'],
            );
        }

        return $rows;
    }

    /**
     * Proč nejde zrušenou zprávu smazat — nebo null, když jde.
     *
     * @param array<string,mixed> $row
     */
    public function deletionBlockingReason(int $supplierId, array $row): ?string
    {
        return SubmissionOutboxDeletionPolicy::blockingReason(
            $row,
            $this->attempts->deletionEvidence($supplierId, (int) $row['id']),
            $this->outbox->linkedRecordCounts($supplierId, (int) $row['id']),
        );
    }

    /**
     * Trvale smaže zrušenou odchozí zprávu, která nikdy neopustila aplikaci.
     *
     * ── Co se maže a co ne ──────────────────────────────────────────────────
     * Maže se JEDEN pokus dopravit podklad k úřadu, ne podání. Povinnost tím
     * nezmizí ani se nesplní — naopak se vrátí mezi nesplněné přesně tak, jako
     * po zrušení. Mzdová fronta ji zase nabídne k zařazení, protože si zařazení
     * čte právě z tohohle řádku.
     *
     * Rozhoduje {@see SubmissionOutboxDeletionPolicy} nad kompletní stopou
     * (ID zprávy, doručenka, protokol, příchozí zprávy, ledger pokusů, relace
     * odesílací brány, navazující záznamy). Doklad o skutečně podaném podání
     * se nemaže nikdy.
     *
     * @return array<string,mixed> snímek řádku, který zmizel — volající ho
     *                             potřebuje do auditní stopy
     */
    public function delete(int $supplierId, int $id): array
    {
        $row = $this->outbox->find($supplierId, $id);
        if ($row === null) {
            throw new SubmissionChannelException('submission_not_found', 'Podání ve frontě není.', 404);
        }

        $reason = $this->deletionBlockingReason($supplierId, $row);
        if ($reason !== null) {
            throw new SubmissionChannelException(
                'submission_not_deletable',
                self::DELETE_REFUSALS[$reason],
                409,
            );
        }

        if (!$this->outbox->deleteCancelled($supplierId, $id)) {
            // Mezi rozhodnutím a mazáním se řádek změnil (souběžné odeslání).
            // Poslední pojistka je v samotném DELETE, takže se sem nedostane
            // nic odeslaného — jen se to musí říct nahlas.
            throw new SubmissionChannelException(
                'submission_conflict',
                'Zpráva se mezitím změnila, takže se nesmazala. Načtěte seznam znovu.',
                409,
            );
        }

        return $row;
    }

    /**
     * Soubor, který se tímhle podáním odesílá — přesně ten a žádný jiný.
     *
     * U ručního odeslání datovou schránkou si ho člověk musí sám přiložit do
     * zprávy. Nechat ho hledat v dokumentech znamená riziko, že přiloží jiný
     * (starší běh, jiný měsíc) a spisová značka pak tvrdí něco o souboru,
     * o kterém nic neví. Čte se stejnou cestou jako při odeslání.
     *
     * Vrací i uloženou kontrolní sumu: volající ověří, že se artefakt od
     * zařazení do fronty nezměnil, a nenabídne ke stažení něco jiného, než
     * co je zmrazené v podání.
     *
     * @return array{filename:string,mime:string,bytes:string,sha256:string,claimed_sha256:string}
     */
    public function artifactFor(int $supplierId, int $id, bool $companion = false): array
    {
        $row = $this->outbox->find($supplierId, $id);
        if ($row === null) {
            throw new SubmissionChannelException('submission_not_found', 'Podání ve frontě není.', 404);
        }
        if ($row['dispatch_state'] === DispatchState::Ready->value
            && $row['artifact_kind'] === 'payroll_submission'
            && $row['agenda_code'] === HealthInsuranceSubmissionService::AGENDA_BULK_NOTIFICATION
        ) {
            $this->artifacts->assertStillDispatchable($supplierId, 'payroll_submission', (int) $row['artifact_id'], ownMessageId: $id);
        }
        $artifact = $this->artifacts->resolveForRecord(
            $supplierId,
            (string) $row['artifact_kind'],
            (int) $row['artifact_id'],
        );
        if ($artifact === null) {
            throw new SubmissionChannelException(
                'artifact_missing',
                'Soubor podání se nepodařilo načíst. Vygenerujte podklad znovu.',
                409,
            );
        }
        if ($companion) {
            $file = $artifact['companions'][0] ?? throw new SubmissionChannelException(
                'artifact_missing',
                'Tato zpráva má jen jednu přílohu.',
                404,
            );
            $sha = hash('sha256', $file['bytes']);

            // Druhá příloha je zmrazená u podání a její otisk ověřilo už čtení.
            return $file + ['sha256' => $sha, 'claimed_sha256' => $sha];
        }

        return [
            'filename' => (string) $row['artifact_filename'],
            'mime' => $artifact['mime'],
            'bytes' => $artifact['bytes'],
            'sha256' => hash('sha256', $artifact['bytes']),
            'claimed_sha256' => (string) $row['artifact_sha256'],
        ];
    }

    /** @return list<array<string,mixed>> */
    public function attemptsFor(int $supplierId, int $id): array
    {
        return $this->attempts->listForOutbox($supplierId, $id);
    }

    /** @return array<string,mixed> */
    public function cancel(int $supplierId, int $id): array
    {
        $row = $this->outbox->find($supplierId, $id);
        if ($row === null) {
            throw new SubmissionChannelException('submission_not_found', 'Podání ve frontě není.', 404);
        }
        if ((string) $row['dispatch_state'] !== DispatchState::Ready->value) {
            throw new SubmissionChannelException(
                'submission_not_cancellable',
                'Zrušit jde jen podání, které ještě nebylo odesláno.',
                409,
            );
        }
        return $this->outbox->cancel($supplierId, $id, (int) $row['row_version']);
    }

    // ───────────────────────── interní ─────────────────────────

    /**
     * Kontroly, které musí projít PŘED odesláním. Vrací aktualizovaný řádek.
     *
     * 1) **Lokální validace proti XSD.** ISDS obsah příloh nevaliduje vůbec —
     *    nedostaneme podací číslo, ani seznam chyb. Špatný formát je vada
     *    podání a přijde na něj výzva podle § 74 DŘ, typicky za několik dnů,
     *    kdy už může být po lhůtě. Tahle kontrola je jediná náhrada za chybějící
     *    validaci na druhé straně. Když pro agendu schéma nemáme, stav je
     *    `skipped` — a to je poctivější, než tvrdit `passed`.
     *
     * 2) **Ověření schránky příjemce v ISDS.** Náš číselník smí zestárnout
     *    (seznam schránek Finanční správy je z roku 2023), ISDS ne. Ověření
     *    odchytí zrušenou nebo znepřístupněnou schránku dřív, než do ní pošleme
     *    přiznání „do prázdna".
     *
     * @param array<string,mixed> $row
     * @param array{filename:string,mime:string,bytes:string} $artifact
     * @return array<string,mixed>
     * @throws SubmissionChannelException když některá brána neprojde
     */
    private function runPreSendGates(
        int $supplierId,
        int $id,
        array $row,
        SubmissionChannel $channel,
        array $artifact,
        ChannelContext $context,
    ): array {
        $validation = $this->validator->validateArtifact((string) $row['agenda_code'], $artifact);
        $row = $this->outbox->recordValidation(
            $supplierId,
            $id,
            $validation['status'],
            (int) $row['row_version'],
        );
        if ($validation['status'] === 'failed') {
            throw new SubmissionChannelException(
                'artifact_invalid',
                'Podklad neprošel kontrolou proti XSD schématu, takže by ho úřad vrátil jako vadné podání: '
                . implode(' ', array_slice($validation['errors'], 0, 3)),
                422,
            );
        }

        $verification = $channel->verifyRecipient(
            $row['recipient_box_id'] !== null ? (string) $row['recipient_box_id'] : null,
            $context,
        );
        if ($verification === null) {
            return $row; // kanál příjemce neadresuje (EPO)
        }
        if (!$verification['usable']) {
            throw new SubmissionChannelException(
                'recipient_box_unusable',
                'Datová schránka příjemce není použitelná (' . ($verification['reason'] ?? 'bez uvedení důvodu')
                . '). Ověřte ID schránky v číselníku — podání do zrušené schránky je nepodané.',
                409,
            );
        }

        return $this->outbox->recordRecipientVerified($supplierId, $id, (int) $row['row_version']);
    }

    /**
     * Souběh zámků nad přiznáním zjisti dřív, než se řádek zabere: ze `sending` už zpět do `ready` nejde
     * a přechodná kolize by zprávu natrvalo uzavřela. Skutečné odmítnutí podkladu nechává až na kontrole
     * po zabrání, která ho k podání zapíše.
     *
     * @param array<string,mixed> $row
     */
    private function assertNotBusy(int $supplierId, array $row): void
    {
        try {
            $this->artifacts->resolve($supplierId, (string) $row['artifact_kind'], (int) $row['artifact_id']);
            $this->artifacts->assertStillDispatchable($supplierId, (string) $row['artifact_kind'], (int) $row['artifact_id'], ownMessageId: (int) $row['id']);
        } catch (SubmissionChannelException $e) {
            if ($e->errorCode === TaxReturnBusy::CODE) {
                throw $e;
            }
        }
    }

    /**
     * Uvázlé přiznání, které databáze nedovolí vést jako odeslané: schránka příjemce není ověřená nebo podklad neprošel
     * kontrolou (CHECK `chk_submission_outbox_box_verification_gate` a `chk_submission_outbox_validation_gate`).
     *
     * @param array<string,mixed> $row
     */
    private static function sentStateRefused(array $row): bool
    {
        $mode = (string) $row['dispatch_mode'];

        return (IncomeTaxSubmissionGate::coversMessage($row) || PayrollDispatchGate::coversVrepIsdsOutbox($row))
            && $mode !== 'manual'
            && (string) $row['dispatch_state'] === DispatchState::Sending->value
            && (!in_array($row['artifact_validation_status'], [null, 'passed', 'skipped'], true)
                || ($mode !== 'gateway' && $row['recipient_box_verified_at'] === null));
    }

    /**
     * Výsledek dohledání: zpráva odešla. Volající ho dostane i tam, kde řádek fronty zůstává uzavřený.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function proveStuckMessage(int $supplierId, array $row, string $messageId): array
    {
        $userId = $row['confirmed_by'] !== null ? (int) $row['confirmed_by'] : null;

        return ['lookup' => 'found', 'external_message_id' => $messageId]
            + $this->recordLateEvidence($supplierId, $row, $userId, $messageId, new \DateTimeImmutable('now'))['row'];
    }

    /** Přiznání, které neprošlo odesílací branou, jde podat jen novým zařazením {@see SubmissionOutboxRepository::claimForSending()}. */
    private static function resendBlocked(array $row): bool
    {
        return (IncomeTaxSubmissionGate::coversMessage($row) || PayrollDispatchGate::coversVrepIsdsOutbox($row))
            && (string) $row['dispatch_state'] === DispatchState::Failed->value
            && ((string) $row['dispatch_mode'] === 'gateway'
                || (($row['last_error_code'] ?? null) === 'verified_not_sent' && PayrollDispatchGate::coversVrepIsdsOutbox($row)));
    }

    /**
     * Odeslání přiznání dohledané až později nese čas dohledání, ne odeslání, a ten jde zapsat jen jednou. Doručení
     * před ním databáze nepřijme (CHECK `chk_submission_outbox_timeline`). Doručenka se připojí i tak a skutečný čas nese ona.
     *
     * @param array<string,mixed> $row
     */
    private function deliveredBeforeRecordedDispatch(array $row, \DateTimeImmutable $deliveredAt): bool
    {
        return IncomeTaxSubmissionGate::coversMessage($row) && $row['sent_at'] !== null
            && $deliveredAt->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s') < (string) $row['sent_at'];
    }

    /**
     * Čas odeslání zapisujeme až po odpovědi ISDS, takže dodání bývá o vteřiny dřívější. Databáze takové pořadí
     * nepřijme (CHECK `chk_submission_outbox_timeline`) a doručenka by nešla načíst. Přesný čas nese sama doručenka.
     *
     * @param array<string,mixed> $row
     */
    private static function notBeforeDispatch(array $row, \DateTimeImmutable $deliveredAt): \DateTimeImmutable
    {
        if ($row['sent_at'] === null) {
            return $deliveredAt;
        }
        $sentAt = new \DateTimeImmutable((string) $row['sent_at'], new \DateTimeZone(date_default_timezone_get()));

        return $deliveredAt < $sentAt ? $sentAt : $deliveredAt;
    }

    /** Souběh zámků u zprávy s přiznáním k dani z příjmů, u ostatních agend null. */
    public function busyFor(int $supplierId, int $id, \Throwable $failure): ?SubmissionChannelException
    {
        $busy = self::busy($failure);
        $row = $busy !== null ? $this->outbox->find($supplierId, $id) : null;

        return $row !== null && IncomeTaxSubmissionGate::coversMessage($row) ? $busy : null;
    }

    private static function busy(\Throwable $failure): ?SubmissionChannelException
    {
        return TransactionFailure::lockConflict($failure)
            ? new SubmissionChannelException(TaxReturnBusy::CODE, TaxReturnBusy::MESSAGE, 409, $failure)
            : null;
    }

    /**
     * XSD kontrola u podání, které už odešlo mimo aplikaci.
     *
     * Kontrola proběhne vždy, ale nic nezastaví — zpráva je pryč. Když už
     * výsledek zapsaný je (u podání, které prošlo bránami strojového odeslání),
     * nepřepisuje se; jinak by se `passed` z okamžiku odeslání ztratilo.
     *
     * `checked = false` znamená, že se zkontrolovat NEDALO (podklad už
     * v aplikaci není). To je jiná informace než `skipped` (schéma pro agendu
     * nemáme) a UI ji musí umět rozlišit — jinak se „nezkontrolováno" tváří
     * jako „zkontrolováno a v pořádku".
     *
     * @param array<string,mixed> $row
     * @param array{filename:string,mime:string,bytes:string}|null $artifact
     * @return array{row:array<string,mixed>,status:string,checked:bool,errors:list<string>}
     */
    private function runValidationWithoutVeto(int $supplierId, int $id, array $row, ?array $artifact): array
    {
        if ($row['artifact_validation_status'] !== null) {
            return [
                'row' => $row,
                'status' => (string) $row['artifact_validation_status'],
                'checked' => true,
                'errors' => [],
            ];
        }

        if ($artifact === null) {
            $this->logger->warning('Manually dispatched submission has no artifact to validate', [
                'supplier_id' => $supplierId,
                'outbox_id' => $id,
            ]);

            return [
                'row' => $this->outbox->recordValidation($supplierId, $id, 'skipped', (int) $row['row_version']),
                'status' => 'skipped',
                'checked' => false,
                'errors' => [],
            ];
        }

        $validation = $this->validator->validateArtifact((string) $row['agenda_code'], $artifact);

        return [
            'row' => $this->outbox->recordValidation($supplierId, $id, $validation['status'], (int) $row['row_version']),
            'status' => $validation['status'],
            'checked' => true,
            'errors' => array_slice($validation['errors'], 0, 5),
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array{status:string,checked:bool,errors:list<string>}
     */
    private function validationSnapshot(array $row): array
    {
        return [
            'status' => $row['artifact_validation_status'] !== null
                ? (string) $row['artifact_validation_status']
                : 'skipped',
            'checked' => $row['artifact_validation_status'] !== null,
            'errors' => [],
        ];
    }

    /**
     * Spisová značka, kterou kanál razítkuje do odchozí zprávy.
     *
     * Jde do `dmSenderIdent`, a ten má tvrdý limit 50 znaků. Tenhle tvar má
     * nejvýš 12 + 1 + 8 + 1 + 12 = 34 znaků, takže se do něj vejde i u nejdelších
     * kódů agend. Musí být jedinečná a čitelná i pro člověka, který ji uvidí
     * v datové schránce — po přerušeném odeslání se podle ní dohledává, jestli
     * zpráva odešla, a jiná cesta neexistuje (ISDS nemá idempotency token).
     */
    private function correlationReference(string $agendaCode): string
    {
        $reference = substr($agendaCode, 0, 12) . '-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(6)));
        if (strlen($reference) > 50) {
            throw new \LogicException('Spisová značka podání přesáhla limit 50 znaků pole dmSenderIdent.');
        }
        return $reference;
    }

    private function assertEnvironment(string $environment): void
    {
        if (!in_array($environment, self::ENVIRONMENTS, true)) {
            throw new SubmissionChannelException('invalid_environment', 'Neznámé prostředí.', 400);
        }
    }
}
