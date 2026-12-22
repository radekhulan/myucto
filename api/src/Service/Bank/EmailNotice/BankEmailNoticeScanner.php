<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\EmailNotice;

use MyInvoice\Repository\PurchaseManagedIntakeRepository;
use MyInvoice\Repository\BankEmailNoticeRepository;
use MyInvoice\Security\CrossSupplierAuthorization;
use MyInvoice\Service\Bank\StatementMatcher;
use MyInvoice\Service\Mail\Imap\ImapAuthSettings;
use MyInvoice\Service\Payroll\Payment\PayrollPaymentSettlementRecognizer;
use MyInvoice\Service\Bank\EmailNotice\Parser\BankEmailNoticeProvider;
use MyInvoice\Service\Bank\EmailNotice\Parser\BankEmailNoticeParserRepository;

final class BankEmailNoticeScanner
{
    public function __construct(
        private readonly BankEmailNoticeRepository $repo,
        private readonly BankEmailNoticeParserRepository $parsers,
        private readonly ImapMailboxClientInterface $imap,
        private readonly StatementMatcher $matcher,
        private readonly EmailAuthenticationVerifier $authVerifier = new EmailAuthenticationVerifier(),
        /**
         * Rozpoznání zaplacených mzdových odvodů. Nepovinné: skener musí běžet
         * i na instalaci bez mzdového modulu a v jednotkových testech parserů.
         */
        private readonly ?PayrollPaymentSettlementRecognizer $payrollSettlements = null,
        /**
         * Načítání PDF faktur z příloh (opt-in `ingest_pdf_invoices` per IMAP účet).
         * Nepovinné ze stejného důvodu jako mzdy: parserové jednotkové testy skener
         * sestavují bez celé importní vrstvy.
         */
        private readonly ?EmailPdfInvoiceIngestor $pdfInvoices = null,
        /**
         * Načítání PDF bankovních výpisů z příloh (opt-in `ingest_pdf_statements`).
         * Nepovinné ze stejného důvodu jako faktury.
         */
        private readonly ?EmailPdfStatementIngestor $pdfStatements = null,
        /**
         * Rozdělování schránky mezi firmy (`distribute_to_suppliers`). Bez něj skener
         * zpracuje jen firmu schránky, i když má účet rozdělování zapnuté.
         */
        private readonly ?CrossSupplierAuthorization $crossSupplier = null,
        private readonly ?PurchaseManagedIntakeRepository $intake = null,
    ) {}

    /**
     * @return array<string,mixed>
     */
    public function scanSupplier(int $supplierId, ?int $limitOverride = null): array
    {
        $accounts = array_values(array_filter(
            $this->repo->imapAccounts($supplierId, true),
            static fn (array $account): bool => !empty($account['enabled']),
        ));
        if ($accounts === []) {
            return ['supplier_id' => $supplierId, 'skipped' => 'disabled', 'accounts' => []];
        }

        $summary = [
            'supplier_id' => $supplierId,
            'fetched' => 0,
            'processed' => 0,
            'matched' => 0,
            'known_skipped' => 0,
            'old_skipped' => 0,
            'oversized_skipped' => 0,
            'oversized_new' => 0,
            'security_rejected' => 0,
            'errors' => 0,
            'postprocess_errors' => 0,
            'attachments_considered' => 0,
            'attachments_imported' => 0,
            'attachments_skipped' => 0,
            'accounts' => [],
        ];

        $touched = [$supplierId => true];
        foreach ($accounts as $settings) {
            $scope = $this->distributionScope($supplierId, $settings, $distributionError);
            $accountSummary = $this->scanAccount($supplierId, $settings, $limitOverride, $scope);
            if ($distributionError !== null) {
                $accountSummary['distribution_error'] = $distributionError;
            }
            foreach ($scope?->bankSupplierIds ?? [] as $id) {
                $touched[$id] = true;
            }
            $summary['accounts'][] = $accountSummary;
            foreach ([
                'fetched', 'processed', 'matched', 'known_skipped', 'old_skipped', 'oversized_skipped', 'oversized_new', 'security_rejected',
                'errors', 'postprocess_errors',
                'attachments_considered', 'attachments_imported', 'attachments_skipped',
            ] as $key) {
                $summary[$key] += (int) ($accountSummary[$key] ?? 0);
            }
        }

        // Odvod na ZP/SP/daň má vlastní variabilní symbol, takže čerstvé avízo
        // často jednoznačně říká „tenhle mzdový závazek je zaplacený". Hlídač
        // termínů to má vědět hned, ne až z výpisu na konci měsíce.
        if ($summary['processed'] > 0) {
            foreach (array_keys($touched) as $touchedId) {
                try {
                    $recognized = $this->payrollSettlements?->recognizeForSupplier($touchedId);
                    if ($touchedId === $supplierId) {
                        $summary['payroll_settlements'] = $recognized;
                    }
                } catch (\Throwable $exception) {
                    // Rozpoznani je nadstavba — nesmi shodit sken posty.
                    $summary['postprocess_errors']++;
                    $summary['payroll_settlement_error'] = $exception->getMessage();
                }
            }
        }

        return $summary;
    }

    /**
     * Firmy, mezi které tenhle účet rozděluje. Oprávnění se čtou při každém skenu:
     * odebraný přístup k firmě zastaví rozdělování do ní hned, ne až po úpravě účtu.
     *
     * @param array<string,mixed> $settings
     */
    private function distributionScope(int $supplierId, array $settings, ?string &$error): ?EmailDistributionScope
    {
        $error = null;
        if (empty($settings['distribute_to_suppliers']) || $this->crossSupplier === null) {
            return null;
        }
        $userId = (int) ($settings['distribute_user_id'] ?? 0);
        $bank = $this->crossSupplier->suppliersAllowingForUser($userId, ['bank.import']);
        $inbox = $this->crossSupplier->suppliersAllowingForUser($userId, ['documents.inbox']);
        if ($bank === [] && $inbox === []) {
            $error = 'Uživatel, který rozdělování do firem zapnul, už není aktivní nebo nemá přístup k žádné firmě. Schránka zpracovala jen vlastní firmu.';
            return null;
        }
        return new EmailDistributionScope($supplierId, $bank, $inbox);
    }

    /**
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    private function scanAccount(int $supplierId, array $settings, ?int $limitOverride, ?EmailDistributionScope $scope = null): array
    {
        if (!empty($settings['ingest_pdf_invoices']) && $this->intake?->enabled($supplierId)) {
            $settings['managed_invoice_intake'] = true;
        }
        $accountId = (int) ($settings['id'] ?? 0);
        $accountName = (string) ($settings['name'] ?? ('IMAP #' . $accountId));
        $requiredSettings = ($settings['auth_mode'] ?? null) === ImapAuthSettings::MICROSOFT
            ? ['host', 'username', 'oauth_client_secret_enc']
            : ['host', 'username', 'password'];
        foreach ($requiredSettings as $required) {
            if (trim((string) ($settings[$required] ?? '')) === '') {
                $msg = "IMAP není nakonfigurován: chybí {$required}.";
                $this->repo->updateScanStatus($supplierId, $accountId, 'error', $msg);
                return [
                    'supplier_id' => $supplierId,
                    'imap_account_id' => $accountId,
                    'imap_account_name' => $accountName,
                    'error' => $msg,
                    'fetched' => 0,
                    'processed' => 0,
                    'matched' => 0,
                    'known_skipped' => 0,
                    'old_skipped' => 0,
                    'oversized_skipped' => 0,
            'oversized_new' => 0,
                    'security_rejected' => 0,
                    'errors' => 1,
                    'postprocess_errors' => 0,
                    'attachments_considered' => 0,
                    'attachments_imported' => 0,
                    'attachments_skipped' => 0,
                    'details' => [],
                ];
            }
        }

        $limit = $limitOverride !== null
            ? max(1, min(500, $limitOverride))
            : max(1, (int) ($settings['max_messages_per_run'] ?? 50));

        $summary = [
            'supplier_id' => $supplierId,
            'imap_account_id' => $accountId,
            'imap_account_name' => $accountName,
            'fetched' => 0,
            'processed' => 0,
            'matched' => 0,
            'known_skipped' => 0,
            'old_skipped' => 0,
            'oversized_skipped' => 0,
            'oversized_new' => 0,
            'security_rejected' => 0,
            'errors' => 0,
            'postprocess_errors' => 0,
            'attachments_considered' => 0,
            'attachments_imported' => 0,
            'attachments_skipped' => 0,
            'details' => [],
        ];

        try {
            foreach ($this->imap->latest($settings, $limit) as $message) {
                if ($message instanceof ImapMessageReadFailure) {
                    $skipped = $message->tooLarge ? $this->rememberOversized($supplierId, $settings, $message) : null;
                    if ($skipped !== null) {
                        $summary[match ($skipped) {
                            'skipped_old' => 'old_skipped',
                            'too_large_new' => 'oversized_new',
                            default => 'oversized_skipped',
                        }]++;
                        $summary['details'][] = ['status' => $skipped, 'uid' => $message->uid];
                        continue;
                    }
                    $summary['errors']++;
                    $summary['error'] ??= $message->reason;
                    $summary['details'][] = ['status' => 'read_failed', 'uid' => $message->uid, 'reason' => $message->reason];
                    continue;
                }
                $summary['fetched']++;
                $result = $this->processMessage($supplierId, $settings, $message, $scope);
                unset($message);
                $summary['details'][] = $result;
                $attachments = (array) ($result['attachments'] ?? []);
                $summary['attachments_considered'] += (int) ($attachments['considered'] ?? 0);
                $summary['attachments_imported'] += (int) ($attachments['imported'] ?? 0);
                $summary['attachments_skipped'] += (int) ($attachments['skipped'] ?? 0)
                    + (int) ($attachments['rejected'] ?? 0)
                    + (int) ($attachments['failed'] ?? 0);

                $status = (string) ($result['status'] ?? '');
                if ($status === 'processed_success') {
                    $summary['processed']++;
                    if (!empty($result['matched'])) {
                        $summary['matched']++;
                    }
                } elseif ($status === 'attachment_imported') {
                    // Zpráva nebyla avízo, ale nesla fakturu. Není to chyba skenu —
                    // počítá se jen do příloh, ne do zpracovaných avíz.
                } elseif ($status === 'notices_disabled') {
                    // Účet má vypnutá avíza (`ingest_notices`), tělo zprávy se
                    // nerozebíralo. Taky to není chyba skenu — přílohy se zpracovaly.
                } elseif ($status === 'skipped_known') {
                    $summary['known_skipped']++;
                } elseif ($status === 'skipped_old') {
                    $summary['old_skipped']++;
                } elseif ($status === 'security_rejected') {
                    $summary['security_rejected']++;
                } else {
                    $summary['errors']++;
                }
                if (!empty($result['postprocess_error'])) {
                    $summary['postprocess_errors']++;
                }
            }
            $scanError = $summary['error'] ?? null;
            $this->repo->updateScanStatus($supplierId, $accountId, $scanError === null ? 'ok' : 'error', $scanError);
        } catch (\Throwable $e) {
            $summary['errors']++;
            $summary['error'] = $e->getMessage();
            $this->repo->updateScanStatus($supplierId, $accountId, 'error', $e->getMessage());
        }

        return $summary;
    }

    /**
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    private function processMessage(int $supplierId, array $settings, BankEmailNoticeMessage $message, ?EmailDistributionScope $scope = null): array
    {
        $imapAccountId = (int) ($settings['id'] ?? 0);
        $messageId = $message->messageId;
        $hash = $message->fallbackHash();
        $base = [
            'supplier_id' => $supplierId,
            'imap_account_id' => $imapAccountId,
            'imap_uid' => $message->uid,
            'message_id' => $messageId,
            'fallback_hash' => $hash,
            'message_date' => $message->dateInAppTimezone()?->format('Y-m-d H:i:s'),
            'sender' => $message->sender,
            'subject' => $message->subject,
        ];

        $processFrom = trim((string) ($settings['process_from_date'] ?? ''));
        if ($processFrom !== '' && $message->date instanceof \DateTimeImmutable) {
            $min = new \DateTimeImmutable($processFrom . ' 00:00:00');
            if ($message->date < $min) {
                return ['status' => 'skipped_old', 'message_id' => $messageId, 'uid' => $message->uid];
            }
        }

        $known = $this->repo->knownMessage($supplierId, $imapAccountId, $messageId, $hash);
        if ($known !== null) {
            return [
                'status' => 'skipped_known',
                'message_id' => $messageId,
                'uid' => $message->uid,
                'imap_account_id' => $imapAccountId,
                'known_id' => (int) $known['id'],
            ];
        }
        if (empty($settings['distribute_to_suppliers'])) {
            $base['preview_text'] = BankEmailTextPreview::fromBody($message->previewText ?? $message->text, $message->previewHtml ?? '');
        }

        // Možnost A: ověření autenticity z hlavičky Authentication-Results (DKIM/DMARC).
        // FAIL-CLOSED: kontrola je u nových účtů zapnutá defaultně (`require_email_auth`
        // = 1). Chybějící hlavička, chybějící přesný pin authserv-id nebo neúspěšný
        // verdikt znamená odmítnutí. Vypnout kontrolu jde jen vědomě u konkrétního
        // účtu, když přijímací server hlavičku nepřidává.
        if (!empty($settings['require_email_auth'])) {
            $auth = $this->authVerifier->verify(
                $message->authResults,
                $this->authVerifier->domainFromSender($message->sender),
                isset($settings['email_auth_serv_id']) ? (string) $settings['email_auth_serv_id'] : null,
            );
            if (!$auth['pass']) {
                $this->repo->recordMessage($base + [
                    'status' => 'security_rejected',
                    'error_message' => 'E-mail neprošel ověřením autenticity (DKIM/DMARC): ' . $auth['detail'],
                ]);
                $this->safePostProcess($settings, $message, 'failure');
                return [
                    'status' => 'security_rejected',
                    'message_id' => $messageId,
                    'imap_account_id' => $imapAccountId,
                    'reason' => $auth['detail'],
                ];
            }
        }

        // PDF přílohy se posuzují NEZÁVISLE na tom, jestli je zpráva čitelné avízo:
        // faktura od dodavatele avízo není a parser ji odmítne. Běží ale až ZA
        // ověřením autenticity — zamítnutá zpráva nesmí do fronty dokladů dostat nic.
        // Bankovní výpis se posuzuje PRVNÍ: nese jméno a adresu naší firmy, takže by ho
        // rozpoznávač dokladů mohl poslat do fronty přijatých faktur. Zápis do logu
        // příloh (unikátní na firmu + SHA) zároveň ingestoru faktur řekne, že je hotovo.
        $empty = ['enabled' => false, 'considered' => 0, 'imported' => 0, 'skipped' => 0, 'rejected' => 0, 'failed' => 0, 'details' => []];
        $statements = $this->pdfStatements?->ingestFromMessage($supplierId, $settings, $message, $scope) ?? $empty;
        $attachments = $this->pdfInvoices?->ingestFromMessage($supplierId, $settings, $message, $scope) ?? $empty;
        foreach (['considered', 'imported', 'skipped', 'rejected', 'failed'] as $key) {
            $attachments[$key] = (int) $attachments[$key] + (int) $statements[$key];
        }
        $attachments['enabled'] = !empty($attachments['enabled']) || !empty($statements['enabled']);
        $attachments['statements'] = $statements;
        $attachments['details'] = array_merge($statements['details'], $attachments['details']);
        $attachmentSummary = ['attachments' => $attachments];

        // Avizo z TELA zpravy lze vypnout samostatne (`ingest_notices`, migrace 1857).
        // Kdo od banky dostava jen PDF vypisy, nechce aviza zaroven - dublovala by
        // pohyby, ktere stejne prijdou vypisem. Guard stoji az ZA zpracovanim priloh,
        // takze kombinace "jen vypisy, zadna aviza" funguje; vypnout cely ucet by
        // znamenalo prijit i o ty vypisy. Chybejici klic = zapnuto (stav pred migraci).
        if (!(bool) ($settings['ingest_notices'] ?? true)) {
            return $attachmentSummary + ['status' => 'notices_disabled', 'message_id' => $messageId];
        }

        try {
            $resolved = $this->parseAndResolveMapping($supplierId, $imapAccountId, $message);
            $provider = $resolved['provider'];
            $notice = $resolved['notice'];
            $mapping = $resolved['mapping'];
            // Avízo k účtu jiné firmy: firma schránky ho nemapuje, rozdělování najde
            // firmu, které číslo účtu patří. Pohyb vzniká v ní a páruje se s jejími doklady.
            $targetSupplierId = $supplierId;
            if ($mapping === null && $scope !== null) {
                $mapping = $this->repo->mappingForRecipientAccountInSuppliers(
                    $scope->otherBankSupplierIds(),
                    $notice->recipientAccount,
                );
                if ($mapping !== null) {
                    $targetSupplierId = (int) $mapping['supplier_id'];
                    $base['target_supplier_id'] = $targetSupplierId;
                }
            }
            if ($mapping === null) {
                $this->repo->recordMessage($base + [
                    'provider_id' => $provider->id,
                    'provider_code' => $provider->code,
                    'status' => 'match_failed',
                    'parsed_payload' => $notice->toArray(),
                    'error_message' => 'Cílový účet avíza (' . ($notice->recipientAccount !== '' ? $notice->recipientAccount : 'neuveden')
                        . ') není namapovaný na žádný bankovní účet dodavatele.',
                ]);
                $this->safePostProcess($settings, $message, 'failure');
                return $attachmentSummary + ['status' => 'match_failed', 'message_id' => $messageId, 'reason' => 'account_mapping_missing'];
            }

            try {
                $tx = $this->repo->createTransactionFromNotice(
                    $targetSupplierId,
                    $notice,
                    'imap-' . $imapAccountId . ':' . ($messageId ?: $hash),
                    (float) ($mapping['amount_tolerance'] ?? 0.05),
                    $this->matcher,
                    isset($mapping['currency_code']) ? (string) $mapping['currency_code'] : null,
                );
            } catch (ForeignCurrencyNoticeException $e) {
                // Avízo přečtené správně, jen bez částky v měně účtu (#390). Není to chyba
                // parseru, a proto ani položka v „Akcích pro tebe": pohyb doplní výpis.
                $this->repo->recordMessage($base + [
                    'provider_id' => $provider->id,
                    'provider_code' => $provider->code,
                    'status' => 'match_failed',
                    'parsed_payload' => $notice->toArray(),
                    'error_message' => $e->getMessage(),
                ]);
                $this->safePostProcess($settings, $message, 'failure');
                return $attachmentSummary + ['status' => 'match_failed', 'message_id' => $messageId, 'reason' => 'foreign_currency_without_account_amount'];
            }
            $match = $tx['match_result'];
            $matchedInvoiceId = isset($match['invoice_id']) ? (int) $match['invoice_id'] : null;
            // Spárování je úspěšné i u ODCHOZÍ platby na přijatou fakturu — matcher v tom
            // případě vrací `purchase_invoice_id` (ne `invoice_id`) se status auto_exact/
            // auto_partial. Dřív se bral jen `invoice_id`, takže úhrada přijaté faktury
            // padala na „match_failed" (a IMAP post-process ji řešil jako selhání).
            $matchedPurchaseInvoiceId = isset($match['purchase_invoice_id']) ? (int) $match['purchase_invoice_id'] : null;
            $matchStatus = (string) ($match['status'] ?? 'unmatched');
            $isMatched = $matchStatus !== 'unmatched'
                && ($matchedInvoiceId !== null || $matchedPurchaseInvoiceId !== null);
            $status = $isMatched ? 'processed_success' : 'match_failed';
            $postError = null;
            if ($status === 'processed_success') {
                $postError = $this->safePostProcess($settings, $message, 'success', true);
                if ($postError !== null) {
                    $status = 'postprocess_failed';
                }
            } else {
                $postError = $this->safePostProcess($settings, $message, 'failure', true);
            }
            $recordId = $this->repo->recordMessage($base + [
                'provider_id' => $provider->id,
                'provider_code' => $provider->code,
                'status' => $status,
                'parsed_payload' => $notice->toArray() + ['match_result' => $match],
                'bank_statement_id' => $tx['statement_id'],
                'bank_transaction_id' => $tx['transaction_id'],
                'matched_invoice_id' => $matchedInvoiceId,
                'error_message' => $postError,
            ]);

            return $attachmentSummary + [
                'status' => $status,
                'id' => $recordId,
                'message_id' => $messageId,
                'imap_account_id' => $imapAccountId,
                'transaction_id' => $tx['transaction_id'],
                'matched' => $isMatched,
                'match_status' => $match['status'] ?? null,
                'postprocess_error' => $postError,
            ];
        } catch (\Throwable $e) {
            // E-mail s fakturou v příloze NENÍ avízo — parser na něm selže vždy.
            // Když z něj ale vznikl doklad ve frontě, je to úspěch, ne chyba:
            // jinak by IMAP post-process poslal fakturu do složky chyb.
            $imported = (int) ($attachments['imported'] ?? 0) > 0;
            $status = $imported ? 'attachment_imported' : 'parse_failed';
            $this->repo->recordMessage($base + [
                'status' => $status,
                'error_message' => $imported
                    ? 'Zpráva není bankovní avízo (' . $e->getMessage() . '), ale nesla PDF doklad — založeno podání v Příchozích dokladech.'
                    : $e->getMessage(),
            ]);
            $postError = $this->safePostProcess($settings, $message, $imported ? 'success' : 'failure');
            return $attachmentSummary + [
                'status' => $status,
                'message_id' => $messageId,
                'imap_account_id' => $imapAccountId,
                'error' => $imported ? null : $e->getMessage(),
                'postprocess_error' => $postError,
            ];
        }
    }

    /**
     * Příliš velkou zprávu si skener zapamatuje (bez těla) a nehlásí ji jako chybu
     * skenu: uživatel ji vidí v seznamu přeskočených zpráv u stavu schránky
     * a zpracuje ručně. Schránka zůstává v pořádku.
     *
     * Vrací `too_large_new` pro nově zapamatovanou zprávu, `too_large_known` pro už
     * zapamatovanou, `skipped_old` pro zprávu starší než `process_from_date` a `null`,
     * když ji nejde bezpečně poznat (bez UIDVALIDITY i Message-ID) a je to chyba skenu.
     *
     * @param array<string,mixed> $settings
     */
    private function rememberOversized(int $supplierId, array $settings, ImapMessageReadFailure $failure): ?string
    {
        $processFrom = trim((string) ($settings['process_from_date'] ?? ''));
        if ($processFrom !== '' && $failure->date !== null
            && $failure->date < new \DateTimeImmutable($processFrom . ' 00:00:00')) {
            return 'skipped_old';
        }
        $accountId = (int) ($settings['id'] ?? 0);
        // Samotné UID bez UIDVALIDITY by po přestavbě schránky ukázalo na jinou zprávu.
        if ($accountId <= 0 || ($failure->uidValidity === null && $failure->messageId === null)) {
            return null;
        }
        $known = $this->repo->rememberOversizedMessage([
            'supplier_id' => $supplierId,
            'imap_account_id' => $accountId,
            'imap_uid' => $failure->uid,
            'imap_uidvalidity' => $failure->uidValidity,
            'message_size' => $failure->size,
            'message_id' => $failure->messageId,
            'message_date' => $failure->date?->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s'),
            'sender' => $failure->sender,
            'subject' => $failure->subject,
            'error_message' => $failure->reason,
        ]);
        return $known ? 'too_large_known' : 'too_large_new';
    }

    /**
     * @param array<string,mixed> $settings
     */
    private function safePostProcess(array $settings, BankEmailNoticeMessage $message, string $kind, bool $noticeImported = false): ?string
    {
        return $this->imap->postProcess($settings, $message, $kind, $noticeImported);
    }

    /**
     * @return array{provider:BankEmailNoticeProvider,notice:ParsedBankEmailNotice,mapping:array<string,mixed>|null}
     */
    private function parseAndResolveMapping(int $supplierId, int $imapAccountId, BankEmailNoticeMessage $message): array
    {
        $imapFilter = $imapAccountId > 0 ? $imapAccountId : null;
        $fallback = null;
        $lastError = null;

        foreach ($this->preferredProviderRefs($supplierId, $imapAccountId) as $providerRef) {
            try {
                $parsed = $this->parsers->parse($message, $providerRef, $supplierId);
            } catch (\Throwable $e) {
                $lastError = $e;
                continue;
            }

            $provider = $parsed['provider'];
            $notice = $parsed['parsed'];
            $mapping = $this->repo->mappingForRecipientAccount(
                $supplierId,
                $notice->recipientAccount,
                $imapFilter,
                $provider->providerRef,
            );
            $resolved = ['provider' => $provider, 'notice' => $notice, 'mapping' => $mapping];
            if ($mapping !== null) {
                return $resolved;
            }
            $fallback ??= $resolved;
        }

        try {
            $parsed = $this->parsers->parse($message, null, $supplierId);
            $provider = $parsed['provider'];
            $notice = $parsed['parsed'];
            return [
                'provider' => $provider,
                'notice' => $notice,
                'mapping' => $this->repo->mappingForRecipientAccount(
                    $supplierId,
                    $notice->recipientAccount,
                    $imapFilter,
                    $provider->providerRef,
                ),
            ];
        } catch (\Throwable $e) {
            if ($fallback !== null) {
                return $fallback;
            }
            throw $lastError ?? $e;
        }
    }

    /**
     * @return list<string>
     */
    private function preferredProviderRefs(int $supplierId, int $imapAccountId): array
    {
        $refs = [];
        foreach ($this->repo->accountMappings($supplierId) as $mapping) {
            if (empty($mapping['enabled']) || empty($mapping['provider_ref'])) {
                continue;
            }
            if ($imapAccountId > 0 && $mapping['imap_account_id'] !== null && (int) $mapping['imap_account_id'] !== $imapAccountId) {
                continue;
            }
            $refs[(string) $mapping['provider_ref']] = true;
        }
        return array_keys($refs);
    }
}
