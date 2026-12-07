<?php

declare(strict_types=1);

namespace MyInvoice\Service\Submission;

use MyInvoice\Repository\Submission\SubmissionChannelCredentialRepository;
use MyInvoice\Repository\Submission\SubmissionInboxListQuery;
use MyInvoice\Repository\Submission\SubmissionInboxRepository;
use MyInvoice\Repository\Submission\SubmissionRecipientRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Document\DocumentIngestService;
use MyInvoice\Service\Document\DocumentStorage;
use MyInvoice\Service\Submission\Channel\ChannelContext;
use MyInvoice\Service\Submission\Channel\ChannelStatus;
use MyInvoice\Service\Submission\Channel\InboxMessageHeader;
use MyInvoice\Service\Submission\Channel\SubmissionChannelException;
use MyInvoice\Service\Submission\Channel\SubmissionInboxChannel;
use MyInvoice\Support\PeriodFilter;
use Psr\Log\LoggerInterface;

/**
 * Příchozí cesta: vyzvednout seznam → stáhnout → uložit do DMS → zařadit.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * ⚠️ VYZVEDNUTÍ SEZNAMU JE PRÁVNÍ ÚKON, NE ČTENÍ ⚠️
 * ═══════════════════════════════════════════════════════════════════════════
 * `GetListOfReceivedMessages` je přihlášení do datové schránky, a tím
 * **doručení všech dodaných zpráv podle § 17 odst. 3 zák. 300/2008 Sb.**
 * Od té chvíle běží zákonné lhůty — u výzvy k odstranění vad, u odvolání,
 * u všeho.
 *
 * Aplikace proto schránku automaticky NEVYBÍRÁ. Každé vyzvednutí musí spustit
 * přihlášený člověk samostatnou akcí v UI; jeho ID se zapíše do auditní stopy
 * ještě před síťovým voláním. Bez konkrétního uživatele se {@see poll()}
 * k síti nedostane.
 *
 * ── Prázdno není totéž co porucha ────────────────────────────────────────────
 * Druhá nebezpečná chyba téhle vrstvy by byla tichá: dotaz na schránku selže,
 * kód to spolkne a vrátí prázdný seznam, uživatel vidí „žádné nové zprávy"
 * a nikdo nezjistí, že výzvy ležely měsíc nevyzvednuté.
 *
 * Bráníme se tomu na třech místech:
 *   1. {@see \MyInvoice\Service\Submission\Channel\SubmissionInboxChannel::listNew()}
 *      selhání HÁZÍ, prázdný seznam vrací jen při úspěchu,
 *   2. {@see poll()} zapisuje výsledek do `submission_inbox_polls` a rozlišuje
 *      `last_attempt_at` od `last_ok_at`,
 *   3. návratová hodnota nese `failed` zvlášť od `fetched`, takže cron může
 *      skončit nenulovým exit kódem.
 *
 * Selhání JEDNÉ zprávy naopak celý běh nepoloží — ostatní zprávy se stáhnou
 * a chyba se zapíše. Jinak by jedna rozbitá příloha zablokovala schránku.
 */
final readonly class SubmissionInboxService
{
    public function __construct(
        private SubmissionInboxRepository $inbox,
        private SubmissionRecipientRepository $recipients,
        private SubmissionChannelCredentialRepository $credentials,
        private SubmissionOutboxService $outboxService,
        private SubmissionChannelRegistry $channels,
        private InboxMessageClassifier $classifier,
        private DocumentIngestService $documents,
        private SubmissionInboxStorageSettingsService $storageSettings,
        private DeliveryResolutionService $delivery,
        private DocumentStorage $storage,
        private ActivityLogger $activity,
        private LoggerInterface $logger,
        private ?SubmissionInboxMessageProcessor $messageProcessor = null,
        private ?SubmissionInboxCategoryService $categories = null,
    ) {}

    /**
     * Znovu zařadit a zpracovat zprávu, která už je stažená.
     *
     * ── Proč to musí jít ručně ──────────────────────────────────────────────
     * Automat běží JEN ve chvíli stahování ({@see ingest()}). Zpráva vyzvednutá
     * dřív, než aplikace uměla její tvar rozpoznat, tak zůstane navždy
     * nezpracovaná — a druhý pokus by znamenal znovu vybrat schránku, což je
     * podle § 17 odst. 3 zák. 300/2008 Sb. právní úkon, ne obnovení stránky.
     * Opakované zpracování proto sahá výhradně na ULOŽENÝ originál a k síti
     * nejde vůbec.
     *
     * Zařazení se přepočítá, ale evidenční vazba na podání se nikdy nepřepisuje
     * — {@see reclassify()} to hlídá stejně a z dobrého důvodu: jednou navázaná
     * zpráva tvrdí něco o konkrétním podání.
     *
     * @return array{
     *   message_id:int,classification:string,matched_outbox_id:?int,
     *   linked:bool,status:string,code:?string,submission_id:?int,
     *   receipt_id:?int,remote_status:?string
     * }
     */
    public function reprocess(
        int $supplierId,
        string $environment,
        int $messageId,
        ?int $actorUserId,
    ): array {
        $message = $this->inbox->findById($supplierId, $messageId);
        if ($message === null || (string) $message['environment'] !== $environment) {
            throw new SubmissionChannelException(
                'isds_inbox_message_not_found',
                'Zpráva nebyla nalezena.',
                404,
            );
        }
        if (($message['matched_payroll_submission_id'] ?? null) !== null) {
            return self::alreadyLinkedJmhz($messageId, (int) $message['matched_payroll_submission_id']);
        }
        if ((string) $message['local_content_state'] !== 'available'
            || $message['document_id'] === null
        ) {
            throw new SubmissionChannelException(
                'isds_inbox_local_content_missing',
                'Zprávu nelze zpracovat znovu: její místní kopie už není'
                    . ' k dispozici.',
                409,
            );
        }
        $container = $this->inbox->messageContainer($supplierId, $messageId);
        if ($container === null) {
            throw new SubmissionChannelException(
                'isds_inbox_local_content_missing',
                'Uložený originál zprávy se nepodařilo dohledat.',
                409,
            );
        }
        $path = $this->storage->pathFor(
            $supplierId,
            $container['sha256'],
            $container['filename'],
        );
        $bytes = is_file($path) ? @file_get_contents($path) : false;
        if ($bytes === false || $bytes === '') {
            throw new SubmissionChannelException(
                'isds_inbox_local_content_missing',
                'Uložený originál zprávy se nepodařilo přečíst.',
                409,
            );
        }

        $header = new InboxMessageHeader(
            (string) $message['external_message_id'],
            $message['sender_box_id'] === null ? null : (string) $message['sender_box_id'],
            $message['sender_name'] === null ? null : (string) $message['sender_name'],
            $message['subject'] === null ? null : (string) $message['subject'],
            $message['sender_ident'] === null ? null : (string) $message['sender_ident'],
            self::dateTimeOrNull($message['delivered_at'] ?? null),
            self::dateTimeOrNull($message['accepted_at'] ?? null),
        );

        $verdict = $this->classifier->classify(
            $supplierId,
            $environment,
            $header,
            $this->recipientBoxKinds($supplierId),
        );
        $existingLink = $message['matched_outbox_id'] === null
            ? null
            : (int) $message['matched_outbox_id'];
        $linked = false;
        if ($existingLink === null && $verdict['matched_outbox_id'] !== null
            && ($message['matched_payroll_submission_id'] ?? null) === null
        ) {
            $linked = $this->inbox->reclassify(
                $supplierId,
                $messageId,
                $verdict['classification'],
                (int) $verdict['matched_outbox_id'],
                (int) $message['lifecycle_row_version'],
            );
            if (!$linked) {
                $current = $this->inbox->findById($supplierId, $messageId);
                if (($current['matched_payroll_submission_id'] ?? null) !== null) {
                    return self::alreadyLinkedJmhz($messageId, (int) $current['matched_payroll_submission_id']);
                }
                throw new SubmissionChannelException(
                    'isds_inbox_message_changed',
                    'Zpráva se mezitím změnila. Obnovte seznam a ověřte její aktuální přiřazení.',
                    409,
                );
            }
        } else {
            // Existující vazba má přednost: přepsat ji automatem by znamenalo
            // tiše přehodit výsledek na jiné podání.
            $verdict['matched_outbox_id'] = $existingLink;
        }

        $processed = [
            'status' => 'not_applicable',
            'code' => null,
            'submission_id' => null,
            'receipt_id' => null,
            'remote_status' => null,
        ];
        if ($this->messageProcessor !== null) {
            try {
                $processed = $this->messageProcessor->process(
                    $supplierId,
                    $environment,
                    $messageId,
                    $header,
                    $verdict,
                    $bytes,
                    $actorUserId,
                );
                $linked = $linked || ($processed['code'] === 'inbox_payroll_vrep_linked'
                    && ($message['matched_payroll_submission_id'] ?? null) === null);
            } catch (\Throwable $exception) {
                // Selhání automatu je stav zprávy, ne pád obrazovky. Stejně to
                // dělá i cesta při stahování ({@see ingest()}): zpráva zůstane
                // k ručnímu posouzení a důvod se zaloguje. Pustit výjimku ven
                // by uživateli místo věty ukázalo stack trace.
                $this->logger->error('Submission inbox message reprocess failed', [
                    'supplier_id' => $supplierId,
                    'message_id' => $messageId,
                    'error' => $exception->getMessage(),
                ]);
                $processed = [
                    'status' => 'manual_review',
                    'code' => 'inbox_message_processing_failed',
                    'submission_id' => null,
                    'receipt_id' => null,
                    'remote_status' => null,
                ];
            }
        }

        $this->activity->log(
            'submission_inbox_message_reprocessed',
            $actorUserId,
            'submission_inbox_message',
            $messageId,
            [
                'status' => $processed['status'],
                'code' => $processed['code'],
                'submission_id' => $processed['submission_id'],
                'receipt_id' => $processed['receipt_id'],
                'remote_status' => $processed['remote_status'],
                'linked' => $linked,
            ],
            null,
            null,
            $supplierId,
        );

        return [
            'message_id' => $messageId,
            'classification' => $verdict['classification'],
            'matched_outbox_id' => $verdict['matched_outbox_id'],
            'linked' => $linked,
            ...$processed,
        ];
    }

    /** @return array{message_id:int,classification:string,matched_outbox_id:null,linked:false,status:string,code:string,submission_id:int,receipt_id:null,remote_status:null} */
    private static function alreadyLinkedJmhz(int $messageId, int $submissionId): array
    {
        return [
            'message_id' => $messageId,
            'classification' => InboxMessageClassifier::CSSZ_PROTOCOL,
            'matched_outbox_id' => null,
            'linked' => false,
            'status' => 'processed',
            'code' => 'inbox_payroll_vrep_linked',
            'submission_id' => $submissionId,
            'receipt_id' => null,
            'remote_status' => null,
        ];
    }

    private static function dateTimeOrNull(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Přepočítá rozhodný den doručení u zpráv, kde se závěr může změnit pouhým
     * během času (běžící lhůta fikce). Volá to cron po vybrání schránky.
     *
     * @return array{checked:int,changed:int,delivered_by_fiction:int}
     */
    public function refreshDelivery(int $supplierId, string $environment, ?int $actorUserId = null): array
    {
        return $this->delivery->refresh($supplierId, $environment, $actorUserId);
    }

    /**
     * Vyzvedne a zpracuje nové zprávy jedné firmy.
     *
     * @throws SubmissionChannelException když vyzvednutí nespustil konkrétní
     *         přihlášený uživatel — viz § 17 odst. 3 v hlavičce třídy
     * @return array{fetched:int,stored:int,skipped:int,failed:int,unclassified:int,error:?string}
     */
    public function poll(
        ChannelContext $context,
        string $channelCode,
        int $limit = 50,
        ?int $actorUserId = null,
    ): array
    {
        $this->assertInteractivePollingAllowed(
            $context->supplierId,
            $channelCode,
            $context->environment,
            $actorUserId,
        );
        return $this->pollUsing(
            $context,
            $channelCode,
            $this->channels->inbox($channelCode),
            $limit,
            $actorUserId,
        );
    }

    /**
     * Ruční vyzvednutí přes právě ověřenou jednorázovou relaci.
     *
     * Přístupové údaje se neukládají do repository; kanál i context platí jen
     * pro toto synchronní volání vyvolané konkrétním uživatelem.
     *
     * @return array{fetched:int,stored:int,skipped:int,failed:int,unclassified:int,error:?string}
     */
    public function pollWithChannel(
        ChannelContext $context,
        string $channelCode,
        SubmissionInboxChannel $channel,
        int $limit = 50,
        ?int $actorUserId = null,
    ): array {
        $this->assertActorPresent($actorUserId);
        return $this->pollUsing($context, $channelCode, $channel, $limit, $actorUserId);
    }

    /**
     * @return array{fetched:int,stored:int,skipped:int,failed:int,unclassified:int,error:?string}
     */
    private function pollUsing(
        ChannelContext $context,
        string $channelCode,
        SubmissionInboxChannel $channel,
        int $limit,
        ?int $actorUserId,
    ): array {
        $supplierId = $context->supplierId;
        $environment = $context->environment;
        $result = ['fetched' => 0, 'stored' => 0, 'skipped' => 0, 'failed' => 0, 'unclassified' => 0, 'error' => null];

        // Auditní stopa se zapisuje PŘED voláním, ne po něm: doručení nastane
        // okamžikem přihlášení, i když se pak spojení přeruší. Záznam až po
        // úspěchu by právě ty sporné případy zamlčel.
        $this->activity->log(
            'databox_inbox_list_fetched',
            $actorUserId,
            'databox',
            $supplierId,
            ['environment' => $environment, 'legal_basis' => '§ 17 odst. 3 zák. 300/2008 Sb.'],
            null,
            null,
            $supplierId,
        );

        try {
            $listing = $channel->listNew($context);
        } catch (SubmissionChannelException $e) {
            // Selhání dotazu se NIKDY netváří jako prázdná schránka.
            $this->inbox->recordPollFailure($supplierId, $channelCode, $environment, $e->errorCode, $e->getMessage());
            $this->logger->error('Submission inbox poll failed', [
                'supplier_id' => $supplierId,
                'channel' => $channelCode,
                'error_code' => $e->errorCode,
            ]);
            $result['failed'] = 1;
            $result['error'] = $e->errorCode;
            return $result;
        }

        $result['fetched'] = $listing->count();

        $boxKinds = $this->recipientBoxKinds($supplierId);
        $processed = 0;

        foreach ($listing->messages as $header) {
            if ($processed >= $limit) {
                break;
            }
            $processed++;

            if ($this->inbox->exists($supplierId, $channelCode, $environment, $header->externalMessageId)) {
                $result['skipped']++;
                continue;
            }

            try {
                $stored = $this->ingest(
                    $context,
                    $channelCode,
                    $channel,
                    $header,
                    $boxKinds,
                    $actorUserId,
                );
                $result['stored']++;
                if ($stored['classification'] === InboxMessageClassifier::UNCLASSIFIED) {
                    $result['unclassified']++;
                }
            } catch (\Throwable $e) {
                // Jedna rozbitá zpráva nesmí zablokovat zbytek schránky.
                $result['failed']++;
                $this->logger->error('Submission inbox message ingest failed', [
                    'supplier_id' => $supplierId,
                    'channel' => $channelCode,
                    'message_id' => $header->externalMessageId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($result['failed'] > 0) {
            $result['error'] = 'isds_inbox_message_ingest_failed';
            $this->inbox->recordPollFailure(
                $supplierId,
                $channelCode,
                $environment,
                $result['error'],
                'Některé zprávy se nepodařilo stáhnout nebo uložit (' . $result['failed'] . ' z ' . $result['fetched'] . ').',
            );
        } else {
            // Úspěch se zapisuje i při nula zprávách — právě tenhle záznam odlišuje
            // „schránka je prázdná" od „na schránku se nedovoláme".
            $this->inbox->recordPollSuccess($supplierId, $channelCode, $environment, $listing->count());
        }

        return $result;
    }

    /** @return list<array<string,mixed>> */
    public function listRecent(
        int $supplierId,
        string $environment,
        ?string $classification = null,
        int $limit = 100,
        string $visibility = 'active',
    ): array
    {
        return $this->inbox->listRecent(
            $supplierId,
            $environment,
            $classification,
            $limit,
            $visibility,
        );
    }

    /**
     * Stránka příchozích zpráv od nejnověji doručené.
     *
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public function listRecentPage(
        int $supplierId,
        string $environment,
        ?string $classification = null,
        int $limit = SubmissionInboxRepository::LIST_DEFAULT_LIMIT,
        int $offset = 0,
        string $visibility = 'active',
        ?PeriodFilter $period = null,
    ): array {
        return $this->inbox->listRecentPage(
            $supplierId,
            $environment,
            $classification,
            $limit,
            $offset,
            $visibility,
            $period,
        );
    }

    /** Umí databáze kategorie, filtry a hledání v seznamu (migrace 1982)? */
    public function supportsBrowse(): bool
    {
        return $this->categories !== null
            && $this->categories->isAvailable()
            && $this->inbox->supportsCategories();
    }

    /**
     * Seznam s kategoriemi, filtry a hledáním. Zprávy bez kategorie se před
     * výpisem dorovnají ({@see SubmissionInboxCategoryService::ensureCategorized()}),
     * takže počty u kategorií nikdy nevynechají nezařazené zprávy.
     *
     * @return array<string,mixed>
     */
    public function browse(int $supplierId, string $environment, SubmissionInboxListQuery $query): array
    {
        if ($this->categories === null || !$this->supportsBrowse()) {
            throw new \DomainException('Kategorie příchozích zpráv nejsou k dispozici (chybí migrace 1982).');
        }
        $this->categories->ensureCategorized($supplierId);

        return [
            ...$this->inbox->browse($supplierId, $environment, $query),
            'categories' => $this->categories->listCategories($supplierId),
        ];
    }

    public function markAllRead(int $supplierId, string $environment, SubmissionInboxListQuery $query, ?int $userId): int
    {
        return $this->inbox->markAllRead($supplierId, $environment, $query, $userId);
    }

    public function markRead(int $supplierId, int $messageId, bool $read, ?int $userId): bool
    {
        return $this->inbox->markRead($supplierId, $messageId, $read, $userId);
    }

    /** @return array<string,mixed>|null */
    public function pollState(int $supplierId, string $channelCode, string $environment): ?array
    {
        return $this->inbox->pollState($supplierId, $channelCode, $environment);
    }

    /** @return array<string,mixed>|null */
    public function findById(int $supplierId, int $messageId): ?array
    {
        return $this->inbox->findById($supplierId, $messageId);
    }

    /** Ruční zařazení zprávy, kterou automat nepoznal. */
    public function reclassify(
        int $supplierId,
        int $messageId,
        string $classification,
        ?int $outboxId,
        int $expectedVersion,
    ): bool
    {
        $allowed = [
            InboxMessageClassifier::DELIVERY_RECEIPT,
            InboxMessageClassifier::CSSZ_PROTOCOL,
            InboxMessageClassifier::HEALTH_INSURER_RESPONSE,
            InboxMessageClassifier::TAX_OFFICE_RESPONSE,
            InboxMessageClassifier::UNCLASSIFIED,
        ];
        if (!in_array($classification, $allowed, true)) {
            throw new SubmissionChannelException('invalid_classification', 'Neznámé zařazení zprávy.', 400);
        }
        if ($classification === InboxMessageClassifier::UNCLASSIFIED && $outboxId !== null) {
            throw new SubmissionChannelException(
                'unclassified_cannot_link',
                'Nezařazená zpráva nemůže být navázaná na podání.',
                400,
            );
        }
        $current = $this->inbox->findById($supplierId, $messageId);
        if ($current === null) {
            return false;
        }
        if (($current['matched_payroll_submission_id'] ?? null) !== null
            && ($classification !== InboxMessageClassifier::CSSZ_PROTOCOL || $outboxId !== null)
        ) {
            throw new SubmissionChannelException(
                'isds_inbox_business_link_immutable',
                'Zpráva už je navázaná na mzdové podání a tuto evidenční vazbu nelze ručním zařazením změnit.',
                409,
            );
        }
        if ($current['matched_outbox_id'] !== null
            && (int) $current['matched_outbox_id'] !== $outboxId
        ) {
            throw new SubmissionChannelException(
                'isds_inbox_business_link_immutable',
                'Zpráva už je navázaná na podání a tuto evidenční vazbu nelze ručním zařazením odpojit ani změnit.',
                409,
            );
        }
        if ((int) $current['lifecycle_row_version'] !== $expectedVersion
            || $current['hidden_at'] !== null
            || (string) $current['local_content_state'] !== 'available'
        ) {
            throw new SubmissionChannelException(
                'isds_inbox_privacy_conflict',
                'Zprávu mezitím změnil jiný uživatel. Načtěte seznam znovu.',
                409,
            );
        }
        $updated = $this->inbox->reclassify(
            $supplierId,
            $messageId,
            $classification,
            $outboxId,
            $expectedVersion,
        );
        if (!$updated) {
            $fresh = $this->inbox->findById($supplierId, $messageId);
            if ($fresh !== null && $fresh['matched_outbox_id'] !== null) {
                throw new SubmissionChannelException(
                    'isds_inbox_business_link_immutable',
                    'Zprávu mezitím navázalo podání; evidenční vazbu nelze odpojit ani změnit.',
                    409,
                );
            }
            throw new SubmissionChannelException(
                'isds_inbox_privacy_conflict',
                'Zprávu mezitím změnil jiný uživatel. Načtěte seznam znovu.',
                409,
            );
        }

        return true;
    }

    // ───────────────────────── interní ─────────────────────────

    /**
     * Brána § 17 odst. 3. Bez konkrétního uživatele, který právě stiskl akci
     * v UI, se na schránku nesahá. Trvalý souhlas ani cron tuto podmínku
     * nenahrazují.
     */
    private function assertInteractivePollingAllowed(
        int $supplierId,
        string $channelCode,
        string $environment,
        ?int $actorUserId,
    ): void
    {
        $this->assertActorPresent($actorUserId);
        $credential = $this->credentials->findPublic($supplierId, $channelCode, $environment);
        if ($credential === null) {
            throw new SubmissionChannelException(
                'credentials_missing',
                'Přístup k datové schránce není nastavený. Doplňte systémový certifikát v Firma → Datová schránka.',
                409,
            );
        }
    }

    private function assertActorPresent(?int $actorUserId): void
    {
        if ($actorUserId === null || $actorUserId <= 0) {
            throw new SubmissionChannelException(
                'interactive_action_required',
                'Datovou schránku lze vyzvednout jen výslovnou akcí přihlášeného uživatele.',
                409,
            );
        }
    }

    /**
     * @param array<string,string> $boxKinds
     * @return array{classification:string,matched_outbox_id:?int}
     */
    private function ingest(
        ChannelContext $context,
        string $channelCode,
        SubmissionInboxChannel $channel,
        InboxMessageHeader $header,
        array $boxKinds,
        ?int $actorUserId,
    ): array {
        $bytes = $channel->download($header->externalMessageId, $context);
        $folderId = $this->storageSettings->resolveFolder(
            $context->supplierId,
            $context->environment,
            $header,
            $actorUserId,
        );

        $verdict = $this->classifier->classify($context->supplierId, $context->environment, $header, $boxKinds);

        // Záznam zprávy se zakládá PŘED uložením do Dokumentů. Dřív vznikal až
        // po něm, takže fatal během ingestu (vyčerpaná paměť, timeout; není to
        // \Throwable) zprávu nezaznamenal a každé další stažení ji zkoušelo a
        // padalo znovu. Teď po fatalu zpráva zůstane založená bez dokumentu
        // a schránka jde dál; obyčejná výjimka záznam zruší, aby se zkusila znovu.
        $message = $this->inbox->claim([
            'supplier_id' => $context->supplierId,
            'environment' => $context->environment,
            'channel' => $channelCode,
            'external_message_id' => $header->externalMessageId,
            'sender_box_id' => $header->senderBoxId,
            'sender_name' => $header->senderName,
            'subject' => $header->subject,
            'sender_ident' => $header->senderIdent,
            'classification' => $verdict['classification'],
            'matched_outbox_id' => $verdict['matched_outbox_id'],
            'document_id' => null,
            'delivered_at' => $header->deliveredAt?->format('Y-m-d H:i:s'),
            'accepted_at' => $header->acceptedAt?->format('Y-m-d H:i:s'),
            'raw_sha256' => hash('sha256', $bytes),
            'downloaded_via_isds' => true,
        ]);
        if ($message === null) {
            // Zprávu mezitím založilo souběžné stažení a zpracuje ji samo.
            return $verdict;
        }

        try {
            $ingested = $this->documents->ingestZfoBytes(
                $bytes,
                $context->supplierId,
                $folderId,
                'datova-zprava-' . $header->externalMessageId . '.zfo',
                $actorUserId,
            );
        } catch (\Throwable $e) {
            $this->inbox->releaseClaim($context->supplierId, (int) $message['id']);
            throw $e;
        }
        $message = $this->inbox->attachDocument(
            $context->supplierId,
            (int) $message['id'],
            $ingested['container_id'] > 0 ? $ingested['container_id'] : null,
        ) ?? $message;

        // Rozhodný den doručení se určuje hned při uložení. Kdyby se počítal až
        // při čtení, měnil by se podle toho, kdy se kdo podívá — a od něj běží
        // lhůty, takže musí být uložený a dohledatelný.
        $this->resolveDelivery($message);
        $this->categorize($context->supplierId);

        $this->applyDeliveryReceipt($context, $verdict, $header);

        if ($this->messageProcessor !== null) {
            try {
                $processed = $this->messageProcessor->process(
                    $context->supplierId,
                    $context->environment,
                    (int) $message['id'],
                    $header,
                    $verdict,
                    $bytes,
                    $actorUserId,
                );
                if ($processed['status'] !== 'not_applicable') {
                    $this->activity->log(
                        'submission_inbox_message_processed',
                        $actorUserId,
                        'submission_inbox_message',
                        (int) $message['id'],
                        [
                            'status' => $processed['status'],
                            'code' => $processed['code'],
                            'submission_id' => $processed['submission_id'],
                            'receipt_id' => $processed['receipt_id'],
                            'remote_status' => $processed['remote_status'],
                        ],
                        null,
                        null,
                        $context->supplierId,
                    );
                }
            } catch (\Throwable $e) {
                $this->logger->error('Submission inbox message automation failed', [
                    'supplier_id' => $context->supplierId,
                    'message_id' => $header->externalMessageId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $verdict;
    }

    /**
     * Doručenka posune podání na „doručeno" — a NIC VÍC.
     *
     * Tohle je to místo, kde by se záměna „doručeno = přijato" vloudila
     * nejsnáz: přišla doručenka, podání je tedy hotové, ne? Není. Osy
     * vyřízení se tu nedotýkáme vůbec; kdyby se o to někdo pokusil, odmítne
     * to i DB trigger (`delivery must not change acceptance state in the same write`).
     */
    /** @param array{classification:string,matched_outbox_id:?int} $verdict */
    private function applyDeliveryReceipt(ChannelContext $context, array $verdict, InboxMessageHeader $header): void
    {
        if ($verdict['classification'] !== InboxMessageClassifier::DELIVERY_RECEIPT) {
            return;
        }
        $outboxId = $verdict['matched_outbox_id'];
        if ($outboxId === null) {
            return;
        }
        $deliveredAt = $header->deliveredAt ?? $header->acceptedAt;
        if ($deliveredAt === null) {
            return;
        }

        try {
            $this->outboxService->applyStatus(
                $context->supplierId,
                $outboxId,
                ChannelStatus::deliveredOnly(
                    $deliveredAt,
                    'Doručenka z datové schránky. O vyřízení úřadem nevypovídá.',
                ),
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Delivery receipt could not be applied to submission', [
                'supplier_id' => $context->supplierId,
                'outbox_id' => $outboxId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Selhání výpočtu doručení nesmí položit stažení zprávy — zpráva uložená
     * bez závěru zůstane v `unknown` a přepočet ji zase najde. Opačné pořadí
     * priorit (radši zprávu nestáhnout) by znamenalo, že chyba ve výpočtu
     * zablokuje celou schránku.
     *
     * @param array<string,mixed> $message
     */
    private function resolveDelivery(array $message): void
    {
        try {
            $this->delivery->resolveMessage($message);
        } catch (\Throwable $e) {
            $this->logger->warning('Delivery resolution failed for inbox message', [
                'supplier_id' => $message['supplier_id'] ?? null,
                'message_id' => $message['id'] ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Zařazení do kategorie hned po uložení. Selhání nesmí položit stažení:
     * zpráva bez kategorie se dorovná při dalším načtení seznamu.
     */
    private function categorize(int $supplierId): void
    {
        if ($this->categories === null) {
            return;
        }
        try {
            $this->categories->ensureCategorized($supplierId);
        } catch (\Throwable $e) {
            $this->logger->warning('Inbox message categorization failed', [
                'supplier_id' => $supplierId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** @return array<string,string> boxId → kind */
    private function recipientBoxKinds(int $supplierId): array
    {
        $map = [];
        foreach ($this->recipients->listVisible($supplierId) as $recipient) {
            $box = $recipient['isds_box_id'];
            if (is_string($box) && $box !== '') {
                $map[strtolower($box)] = (string) $recipient['kind'];
            }
        }
        return $map;
    }
}
