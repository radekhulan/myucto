<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mobile;

use MyInvoice\Service\Integration\InvoiceWebhookEvents;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\ClientRepository;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\Accounting\Cash\CashSettlementService;
use MyInvoice\Service\Accounting\DocumentAutoPoster;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Demo\AppDemoAccess;
use MyInvoice\Service\Eet\EetCommandException;
use MyInvoice\Service\Eet\EetPaymentCommand;
use MyInvoice\Service\Eet\EetPolicyInput;
use MyInvoice\Service\Eet\EetRecordingPolicy;
use MyInvoice\Service\Eet\EetSettingsService;
use MyInvoice\Service\Eet\EetValues;
use MyInvoice\Service\Eet\IdempotencyConflictException;
use MyInvoice\Service\Eet\PaymentEventService;
use MyInvoice\Service\Invoice\InvoiceCalculator;
use MyInvoice\Service\Invoice\InvoiceDefaults;
use MyInvoice\Service\Invoice\InvoiceIssuer;
use MyInvoice\Service\Invoice\InvoiceIssueTaxGate;
use MyInvoice\Service\Invoice\InvoiceItemKind;
use MyInvoice\Service\Invoice\InvoicePublicLinkFeature;
use MyInvoice\Service\Invoice\NewInvoiceVatClassification;
use MyInvoice\Service\Invoice\ReceiptLinkService;
use MyInvoice\Service\Invoice\SnapshotBuilder;
use MyInvoice\Service\Invoice\UnitPricePrecision;
use MyInvoice\Service\Invoice\VarsymbolGenerator;
use MyInvoice\Service\Oss\OssItemPlanner;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Service\Stats\StatsRecomputer;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockIssueService;
use MyInvoice\Service\Validation\InvoiceAmountPolicy;
use MyInvoice\Service\Validation\InvoiceValidation;
use MyInvoice\Service\Pos\PosDeviceProfile;
use PDO;
use Psr\Clock\ClockInterface;

/**
 * Rychlá účtenka (`POST /api/mobile/receipts`): prodej bez předchozí faktury.
 *
 * V JEDNÉ transakci vznikne vystavený doklad s položkami (bez odběratele
 * zjednodušený doklad nebo potvrzený prodej spotřebiteli), jeho okamžitá
 * úhrada a případná tržba EET. Nic z toho nepočítá ani nečísluje samo:
 *
 *  - sazby a OSS položek: {@see OssItemPlanner::planIssuedItems()} (jako ostatní kanály),
 *  - klasifikace DPH: {@see NewInvoiceVatClassification} (jako editor),
 *  - DPH a součty z řádků: {@see InvoiceCalculator} (režim cen s DPH i bez),
 *  - daňové brány vystavení (§ 29, § 30, § 108): {@see InvoiceIssueTaxGate},
 *  - číslo z řady dokladů (vlastní řada zjednodušených dokladů, je-li nastavená):
 *    {@see VarsymbolGenerator},
 *  - hotovost s pokladnou: příjmový pokladní doklad k faktuře přes
 *    {@see CashSettlementService::syncInvoice()}; úhradu i tržbu zakládá zaúčtování
 *    PPD ({@see \MyInvoice\Service\Eet\EetCashDocumentRecorder}), takže je jedna
 *    tržba a jedna úhrada se sdílenou platební identitou,
 *  - ostatní kanály (karta na terminálu, poukaz / kredit, hotovost bez pokladny):
 *    {@see EetPaymentCommand::acceptWithinTransaction()}.
 *
 * Zápis vystavení (číslo, snapshoty, stav) je tentýž krok jako ve
 * {@see \MyInvoice\Action\Invoice\IssueInvoiceAction} a v generátoru opakovaných
 * faktur; tady běží uvnitř transakce účtenky, takže rollback vrátí číslo do řady.
 *
 * Odeslání EET, zaúčtování faktury (auto-post), statistiky a PDF jdou až po commitu;
 * jejich chyba výsledek účtenky nemění. Opakování se stejným Idempotency-Key vrátí
 * původní účtenku, jiné tělo se stejným klíčem skončí 409.
 */
final class QuickReceiptService
{
    public const QR_CHANNEL = 'qr_in_person';
    public const CHANNELS = ['cash', 'card_terminal', 'stored_value', self::QR_CHANNEL];

    private const MAX_ITEMS = 200;

    public function __construct(
        private readonly Connection $db,
        private readonly InvoiceRepository $invoices,
        private readonly ClientRepository $clients,
        private readonly InvoiceDefaults $defaults,
        private readonly InvoiceCalculator $calculator,
        private readonly NewInvoiceVatClassification $vatClassification,
        private readonly OssItemPlanner $planner,
        private readonly InvoiceIssueTaxGate $taxGate,
        private readonly VarsymbolGenerator $varsymbol,
        private readonly SnapshotBuilder $snapshots,
        private readonly StockIssueService $stockIssue,
        private readonly PosStockWarehouses $stockWarehouses,
        private readonly PosOfflineAuthorization $offline,
        private readonly CashSettlementService $cashSettlement,
        private readonly EetPaymentCommand $payments,
        private readonly EetSettingsService $eetSettings,
        private readonly EetRecordingPolicy $eetPolicy,
        private readonly ReceiptLinkService $receiptLinks,
        private readonly InvoicePublicLinkFeature $publicLinks,
        private readonly InvoicePdfRenderer $pdf,
        private readonly DocumentAutoPoster $autoPoster,
        private readonly DocumentLockService $documentLocks,
        private readonly StatsRecomputer $stats,
        private readonly ActivityLogger $logger,
        private readonly ClockInterface $clock,
        private readonly AppDemoAccess $appDemo,
    ) {}

    /**
     * @param array<string,mixed> $input
     * @param bool $mayRecordEet má uživatel právo přijmout platbu s evidencí (`eet.accept_payment`)?
     * @return array<string,mixed>
     * @throws QuickReceiptException|EetCommandException|IdempotencyConflictException
     */
    public function create(int $supplierId, int $userId, string $idempotencyKey, array $input, bool $mayRecordEet, ?string $ip = null, ?string $userAgent = null, ?QuickReceiptException $documentBlock = null, ?\DateTimeImmutable $verifiedSaleAt = null, ?PosReceiptPricing $posPricing = null, ?PosStockWarehouse $posWarehouse = null): array
    {
        $key = PaymentEventService::validateKey($idempotencyKey);
        $in = $this->normalize($supplierId, $input);
        if ($posPricing !== null) {
            $in = $posPricing->apply($in);
        }
        if ($verifiedSaleAt !== null) {
            $in['verified_sale_date'] = EetValues::local($verifiedSaleAt)->format('Y-m-d');
        }
        $offlineToken = $in['offline_cash_token'] ?? null;
        unset($in['offline_cash_token']);
        $hash = PaymentEventService::requestHash('mobile.receipts', $in);

        $existing = $this->findByKey($supplierId, $key);
        if ($existing !== null) {
            return $this->replay($supplierId, $userId, $existing, $hash, $in['public_link']);
        }

        if (!isset($in['resume_receipt_id'])) {
            $this->assertNoVirtualSets($supplierId, $in['items']);
        }

        $now = EetValues::local($this->clock->now());
        $settings = $this->eetSettings->get($supplierId);
        $paidAt = EetValues::clientTime($in['received_at'] ?? null, $now, 'received_at', allowLate: true);
        if (!$mayRecordEet && ($in['channel'] === self::QR_CHANNEL || $this->eetPolicy->activeAt($settings, $now)
            || $this->eetPolicy->activeAt($settings, $paidAt))) {
            throw new QuickReceiptException('forbidden',
                'Firma eviduje tržby (EET) a k přijetí platby s evidencí chybí oprávnění „Přijímat platby s EET".', 403);
        }
        if (!empty($in['deferred_cash']) && $paidAt->format('Y-m-d') > $now->format('Y-m-d')) {
            throw QuickReceiptException::validation('Datum hotovostního prodeje nesmí být v budoucnosti.', 'received_at');
        }
        $device = $this->device($supplierId, $in['device_id'], $settings);
        $posWarehouse ??= $this->stockWarehouses->select($supplierId, $userId, $device,
            $in['stock_warehouse_token'] ?? null, !empty($in['deferred_cash']), $paidAt);
        $registerId = $in['channel'] === 'cash' ? ($in['cash_register_id'] ?? $device['cash_register_id'] ?? null) : null;
        if ($registerId !== null) {
            $this->assertRegister($supplierId, $registerId);
        }
        $client = $this->client($supplierId, $in['client_id']);
        $currencyId = $this->czkCurrencyId($supplierId);
        if ($currencyId === null) {
            throw $in['channel'] === self::QR_CHANNEL
                ? EetCommandException::qrBankAccountMissing()
                : QuickReceiptException::validation('Firma nemá měnu Kč.', 'currency');
        }

        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            throw new \LogicException('Rychlá účtenka řídí vlastní transakci.');
        }
        try {
            $created = TransactionFailure::retrying($pdo, function () use ($pdo, $supplierId, $userId, $key, $hash, $in, $now, $device, $registerId, $client, $currencyId, $documentBlock, $posWarehouse, $paidAt, $verifiedSaleAt, $offlineToken): array {
                // Číslo z řady se přiděluje v této transakci; pod REPEATABLE READ by zámek
                // počítadla po souběžném vystavení skončil chybou 1020 (NumberSeriesGapGuard).
                $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                $pdo->beginTransaction();
                try {
                    if ($userId > 0 && $userId === $this->appDemo->accountId()
                        && ($in['channel'] === self::QR_CHANNEL || !$this->appDemo->lockReceiptEnvironment($pdo, $supplierId))) {
                        throw new QuickReceiptException('app_demo_read_only', 'Ukázkový účet může vystavit pouze testovací rychlou účtenku.', 403);
                    }
                    $parent = isset($in['resume_receipt_id']) ? $this->lockOriginalReceipt($supplierId, $in['resume_receipt_id']) : null;
                    $recovery = $parent !== null ? $this->pendingRecovery($supplierId, $parent) : null;
                    if ($device !== null) {
                        $locked = $this->device($supplierId, $device['id'], [], lock: true);
                        $acceptedAt = $verifiedSaleAt;
                        if ($locked['pos_profile'] === PosDeviceProfile::Kitchen->value && $locked['pos_profile_changed_at'] !== null
                            && !empty($in['deferred_cash']) && $offlineToken !== null && $registerId !== null
                            && $this->offline->permits($offlineToken, $supplierId, $userId, $locked['id'], $registerId, $paidAt,
                                new \DateTimeImmutable($locked['pos_profile_changed_at'], new \DateTimeZone('UTC')))) {
                            $acceptedAt = $paidAt;
                        }
                        if (($recovery['payment_event_id'] ?? null) === null || (int) $recovery['device_id'] !== $locked['id']) {
                            self::assertSaleProfile($locked, $acceptedAt);
                        }
                    }
                    $in['stock_warehouse'] = $parent === null ? $posWarehouse : new PosStockWarehouse(
                        $parent['stock_warehouse_id'] === null ? null : (int) $parent['stock_warehouse_id'],
                        (bool) $parent['stock_warehouse_context_invalid'],
                    );
                    if ($recovery !== null && (isset($in['staff_cash_tip']) || $recovery['staff_cash_tip'] !== null)) {
                        if ((isset($in['staff_cash_tip']) && $in['staff_cash_tip'] !== $recovery['staff_cash_tip'])
                            || ($in['received_amount'] !== null && $in['received_amount'] !== $recovery['received_amount'])) {
                            throw new QuickReceiptException('receipt_cash_changed', 'Při doplnění dokladu zachovejte původní přijatou hotovost a spropitné obsluze.', 409);
                        }
                        $in['received_amount'] = $recovery['received_amount'];
                        unset($in['staff_cash_tip']);
                    }
                    $receiptId = $this->insertAttempt($supplierId, $userId, $key, $hash, $in, $device['id'] ?? null);
                    $canRecover = ($in['payment_received'] ?? false) && !isset($in['payment_parts'])
                        && ($parent === null || ($parent['channel'] === self::QR_CHANNEL && $recovery === null));
                    if ($canRecover) {
                        $pdo->exec('SAVEPOINT quick_receipt_document');
                    }
                    try {
                        if ($documentBlock !== null) {
                            throw $documentBlock;
                        }
                        $created = $parent === null
                            ? $this->createInTransaction($supplierId, $userId, $receiptId, $in, $now, $device, $registerId, $client, $currencyId)
                            : $this->resumeInTransaction($supplierId, $userId, $receiptId, $parent, $in, $now, $device, $registerId, $client, $currencyId, $recovery);
                    } catch (QuickReceiptException|StockException $e) {
                        $issue = self::recoverableDocumentIssue($e);
                        if (!$canRecover || $issue === null) {
                            throw $e;
                        }
                        $pdo->exec('ROLLBACK TO SAVEPOINT quick_receipt_document');
                        $originalInvoice = $parent !== null ? $this->resumableQrInvoice($supplierId, $parent, $in) : null;
                        $created = $this->recordWithoutDocument($supplierId, $userId, $receiptId, $in, $device['id'] ?? null, $issue,
                            $originalInvoice !== null ? (int) $originalInvoice['id'] : null);
                    }
                    $pdo->commit();
                    return $created;
                } catch (\Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $e;
                }
            });
        } catch (\PDOException $e) {
            // Souběžný požadavek se stejným klíčem doběhl dřív.
            if (!PaymentEventService::isDuplicateKey($e) || ($raced = $this->findByKey($supplierId, $key)) === null) {
                throw $e;
            }
            return $this->replay($supplierId, $userId, $raced, $hash, $in['public_link']);
        }

        $invoiceId = $created['invoice_id'];
        if ($invoiceId === null) {
            $this->logger->log('mobile.quick_receipt_document_pending', $userId > 0 ? $userId : null, 'quick_receipt', $created['id'], [
                'channel' => $in['channel'],
                'amount' => $created['amount'],
                'document_issue' => $created['document_issue'],
            ], $ip, $userAgent, $supplierId);
            return $this->present($supplierId, $userId, $this->findById($supplierId, $created['id']) ?? [], false, false);
        }
        $this->pdf->invalidate($invoiceId, ($created['new_invoice'] ?? true) ? 'invalidate_issue' : 'invalidate_payment_change');
        if ($created['new_invoice'] ?? true) {
            $this->logger->log('invoice.issued', $userId > 0 ? $userId : null, 'invoice', $invoiceId, [
                'varsymbol' => $created['varsymbol'],
                'auto_reason' => 'quick_receipt',
            ], $ip, $userAgent, $supplierId);
        }
        $this->logger->log('mobile.quick_receipt_created', $userId > 0 ? $userId : null, 'invoice', $invoiceId, [
            'quick_receipt_id' => $created['id'],
            'channel' => $in['channel'],
            'amount' => $created['amount'],
            'cash_document_id' => $created['cash_document_id'],
        ], $ip, $userAgent, $supplierId);
        // Zaúčtování faktury a statistiky jako po vystavení z editoru; jejich chyba
        // vystavenou a zaplacenou účtenku nezmění.
        if ($created['new_invoice'] ?? true) {
            $this->autoPoster->maybeAutoPost($supplierId, 'invoice', $invoiceId, $userId > 0 ? $userId : null, $ip, $userAgent);
        }
        try {
            $this->stats->recomputeAfterCommit($invoiceId);
        } catch (\Throwable $e) {
            error_log('Přepočet statistik po rychlé účtence #' . $invoiceId . ' selhal: ' . $e->getMessage());
        }

        $out = $this->present($supplierId, $userId, $this->findById($supplierId, $created['id']) ?? [], false, $in['public_link']);
        // Uplatnění poukazu nad zůstatek prodaných poukazů: účtenka vznikla, jen se upozorní.
        if ($created['warnings'] !== []) {
            $out['warnings'] = $created['warnings'];
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $in
     * @param array{id:int, cash_register_id:?int}|null $device
     * @param array<string,mixed>|null $client
     * @return array{id:int, invoice_id:int, varsymbol:string, amount:string, cash_document_id:?int, warnings:list<array<string,mixed>>}
     */
    private function createInTransaction(
        int $supplierId,
        int $userId,
        int $receiptId,
        array $in,
        \DateTimeImmutable $now,
        ?array $device,
        ?int $registerId,
        ?array $client,
        int $currencyId,
        ?array $original = null,
    ): array {
        $pdo = $this->db->pdo();

        $today = $now->format('Y-m-d');
        $saleDate = $in['verified_sale_date'] ?? $today;
        if (!empty($in['consumer_sale']) && $original !== null) {
            $paymentDate = $pdo->prepare('SELECT paid_on FROM payment_events WHERE supplier_id = ? AND id = ?');
            $paymentDate->execute([$supplierId, $original['payment_event_id']]);
            $saleDate = $paymentDate->fetchColumn();
            if (!$saleDate) {
                throw new QuickReceiptException('receipt_payment_changed', 'Původní datum úhrady se nepodařilo ověřit.', 409);
            }
        } elseif (!empty($in['deferred_cash']) || (!empty($in['consumer_sale']) && isset($in['received_at']) && !isset($in['verified_sale_date']))) {
            $saleDate = EetValues::clientTime($in['received_at'], $now, 'received_at', allowLate: true)->format('Y-m-d');
        }
        if (!empty($in['consumer_sale']) && $saleDate > $today) {
            throw QuickReceiptException::validation('Datum prodeje nesmí být v budoucnosti.', 'received_at');
        }
        if ($saleDate !== $today) {
            $lock = $this->documentLocks->forDate($supplierId, $saleDate);
            if ($lock->inClosedPeriod || $lock->inClosingPeriod || $lock->dateLocked) {
                throw new QuickReceiptException('period_closed', 'Datum prodeje spadá do uzavřeného, uzavíraného nebo zamčeného období.', 409);
            }
        }
        [$invoiceId, $invoice, $clientId, $walkIn] = $this->prepareDraft(
            $supplierId, $userId, $in, $today, $saleDate, $registerId, $client, $currencyId,
        );

        $issueDate = new \DateTimeImmutable($today);
        [$varsymbol, $usedSeriesId] = $this->varsymbol->nextForInvoice(
            $supplierId,
            ['client_id' => $clientId] + $invoice,
            $issueDate,
        );
        $snapshots = $this->snapshots->build(
            $clientId,
            $currencyId,
            $supplierId,
            isset($invoice['branding_profile_id']) ? (int) $invoice['branding_profile_id'] : null,
            InvoiceIssueTaxGate::vatStatusDate($invoice),
        );
        $issue = $pdo->prepare(
            'UPDATE invoices SET varsymbol = ?, client_snapshot = ?, supplier_snapshot = ?, bank_snapshot = ?, status = "issued"
              WHERE id = ? AND supplier_id = ? AND status = "draft"'
        );
        $issue->execute([
            $varsymbol,
            json_encode($snapshots['client'], JSON_UNESCAPED_UNICODE),
            json_encode($snapshots['supplier'], JSON_UNESCAPED_UNICODE),
            $snapshots['bank'] !== null ? json_encode($snapshots['bank'], JSON_UNESCAPED_UNICODE) : null,
            $invoiceId,
            $supplierId,
        ]);
        $this->varsymbol->recordSeries($invoiceId, $invoice, $usedSeriesId);
        if ($issue->rowCount() === 0) {
            throw new \RuntimeException('Doklad účtenky byl mezitím změněn.');
        }
        InvoiceIssuer::record($pdo, $invoiceId, $userId > 0 ? $userId : null);
        InvoiceWebhookEvents::publish($pdo, $invoiceId, InvoiceWebhookEvents::ISSUED);
        if ($this->stockIssue->isStockEnabled($supplierId)) {
            $this->stockIssue->issueForInvoice($supplierId, array_merge($invoice, ['varsymbol' => $varsymbol]), $userId > 0 ? $userId : null);
        }
        if (!$walkIn) {
            $this->clients->markAsCustomer($clientId, $supplierId);
        }

        $amount = EetValues::amount((string) $invoice['amount_to_pay']);
        $this->assertPaymentAmount($in, $amount);
        $payment = $this->settleIssuedReceipt($supplierId, $userId, $receiptId, $invoiceId, $in, $amount, $device, $registerId,
            $original !== null ? (int) $original['payment_event_id'] : null);
        $invoiceOwnerId = $original !== null ? (int) $original['id'] : $receiptId;
        $pdo->prepare('UPDATE quick_receipts SET invoice_id = ?, sale_content_hash = ? WHERE id = ? AND supplier_id = ?')
            ->execute([$invoiceId, self::saleContentHash($in), $invoiceOwnerId, $supplierId]);
        $this->storeSettlement($supplierId, $receiptId, $payment);
        if ($original !== null) {
            $pdo->prepare('UPDATE quick_receipts SET document_issue_code = NULL, document_issue_message = NULL, cash_document_id = ? WHERE id = ? AND supplier_id = ?')
                ->execute([$payment['cash_document_id'], $invoiceOwnerId, $supplierId]);
        }

        return ['id' => $receiptId, 'invoice_id' => $invoiceId, 'varsymbol' => $varsymbol, 'amount' => $amount,
            'cash_document_id' => $payment['cash_document_id'], 'warnings' => $payment['warnings']];
    }

    /** @return array{int, array, int, bool} */
    private function prepareDraft(
        int $supplierId,
        int $userId,
        array $in,
        string $today,
        string $saleDate,
        ?int $registerId,
        ?array $client,
        int $currencyId,
    ): array {
        $walkIn = $client === null;
        $clientId = $walkIn ? $this->clients->findOrCreateWalkInCustomer($supplierId, $currencyId) : (int) $client['id'];

        $warehouse = $in['stock_warehouse'] ?? new PosStockWarehouse(null);
        $stocked = $warehouse->id !== null || $warehouse->invalidContext
            ? $this->stockWarehouses->stockedItems($supplierId, array_column($in['items'], 'stock_item_id'))
            : [];
        if ($stocked !== []) {
            $this->stockWarehouses->requireSellable($supplierId, $warehouse);
        }
        $lines = [];
        foreach ($in['items'] as $item) {
            $lines[] = [
                'description' => $item['description'],
                'quantity' => $item['quantity'],
                'unit' => $item['unit'],
                'unit_price_without_vat' => $item['unit_price'],
                'vat_rate' => $item['vat_rate'],
                'stock_item_id' => $item['stock_item_id'],
                ...($warehouse->id !== null && isset($stocked[$item['stock_item_id'] ?? 0]) ? ['warehouse_id' => $warehouse->id] : []),
                ...(array_key_exists('list_unit_price', $item) ? ['list_unit_price' => $item['list_unit_price']] : []),
            ];
        }
        try {
            $items = $this->planner->planIssuedItems($supplierId, $clientId, $saleDate, false, $lines);
        } catch (\RuntimeException $e) {
            // Odmítnutý řádek je chyba vstupu; chyba databáze (i odvolaná transakce) letí dál.
            if ($e instanceof \PDOException) {
                throw $e;
            }
            throw QuickReceiptException::validation($e->getMessage(), 'items');
        }

        $method = EetPaymentCommand::DEFAULT_METHOD_BY_CHANNEL[$in['channel']];
        $body = [
            'client_id' => $clientId,
            'invoice_type' => 'invoice',
            'issue_date' => $today,
            'tax_date' => $saleDate,
            'due_date' => $today,
            'currency_id' => $currencyId,
            'prices_include_vat' => $in['prices_include_vat'],
            'reverse_charge' => false,
            'payment_method' => $method,
            'is_simplified' => ($walkIn && empty($in['consumer_sale'])) || !empty($client['simplified_only']),
            // Účtenka je zaplacená hned, upomínky nemají smysl.
            'auto_send_reminders' => 0,
            'items' => $items,
            ...(isset($in['price_level_id']) ? ['price_level_id' => $in['price_level_id']] : []),
        ];
        try {
            $body = $this->defaults->resolve($body, forNewInvoice: true);
        } catch (\InvalidArgumentException $e) {
            throw QuickReceiptException::validation($e->getMessage());
        }
        $errors = InvoiceValidation::invoice(
            $body,
            $this->invoices->vatRateMap(),
            $this->invoices->vatRateCountryMap(),
            $this->planner->domesticCountry($supplierId),
            false,
            null,
        );
        if ($errors !== []) {
            throw new QuickReceiptException('validation_failed', 'Validace selhala', 422, ['fields' => $errors]);
        }
        $this->vatClassification->apply($body, $supplierId);

        try {
            $invoiceId = $this->invoices->createDraft($body, $userId, consumerSale: !empty($in['consumer_sale']));
            $this->invoices->replaceItems($invoiceId, (array) $body['items']);
        } catch (\InvalidArgumentException $e) {
            throw QuickReceiptException::validation($e->getMessage(), 'items');
        }
        if ($registerId !== null) {
            $this->invoices->setCashRegisterId($invoiceId, $supplierId, $registerId);
        }
        $this->calculator->recompute($invoiceId);
        $invoice = $this->invoices->find($invoiceId) ?? throw new \LogicException('Doklad účtenky nevznikl.');

        $this->assertIssuable($invoice, $walkIn);
        if ($this->stockIssue->isStockEnabled($supplierId)) {
            $this->stockIssue->assertAvailableForInvoice($supplierId, $invoice);
        }

        return [$invoiceId, $invoice, $clientId, $walkIn];
    }

    public function previewTerminalAmount(int $supplierId, int $userId, array $input, bool $mayRecordEet, ?PosStockWarehouse $warehouse = null): int
    {
        return $this->previewAmount($supplierId, $userId, $input, $mayRecordEet, requireTerminal: true, warehouse: $warehouse);
    }

    public function previewPricedAmount(int $supplierId, int $userId, array $input, bool $mayRecordEet, ?PosStockWarehouse $warehouse = null): int
    {
        return $this->previewAmount($supplierId, $userId, $input, $mayRecordEet, requireTerminal: false, warehouse: $warehouse);
    }

    public function captureStockWarehouse(int $supplierId, int $userId, ?int $deviceId, ?string $token = null): PosStockWarehouse
    {
        $device = $this->device($supplierId, $deviceId, $this->eetSettings->get($supplierId));
        return $this->stockWarehouses->select($supplierId, $userId, $device, $token, false, $this->clock->now());
    }

    private function previewAmount(int $supplierId, int $userId, array $input, bool $mayRecordEet, bool $requireTerminal, ?PosStockWarehouse $warehouse): int
    {
        if ($userId > 0 && $userId === $this->appDemo->accountId()) {
            throw new QuickReceiptException('app_demo_read_only', 'Ukázkový účet nemůže schvalovat cenu ani zahájit platbu na terminálu.', 403);
        }
        $in = $this->normalize($supplierId, $input);
        if ($requireTerminal && ($in['channel'] !== 'card_terminal' || $in['device_id'] === null)) {
            throw QuickReceiptException::validation('K platbě na terminálu vyberte pokladní zařízení.', 'device_id');
        }
        if (!$requireTerminal && !in_array($in['channel'], ['cash', 'card_terminal'], true)) {
            throw QuickReceiptException::validation('Zvolte hotovost nebo externí terminál.', 'channel');
        }
        $settings = $this->eetSettings->get($supplierId);
        $now = EetValues::local($this->clock->now());
        if (!$mayRecordEet && $this->eetPolicy->activeAt($settings, $now)) {
            throw new QuickReceiptException('forbidden', 'K platbě chybí oprávnění přijímat platby s EET.', 403);
        }
        $device = $this->device($supplierId, $in['device_id'], $settings);
        self::assertSaleProfile($device);
        $in['stock_warehouse'] = $warehouse ?? $this->stockWarehouses->select(
            $supplierId, $userId, $device, $in['stock_warehouse_token'] ?? null, false, $now,
        );
        $registerId = $in['channel'] === 'cash' ? ($in['cash_register_id'] ?? $device['cash_register_id'] ?? null) : null;
        if ($registerId !== null) {
            $this->assertRegister($supplierId, $registerId);
        }
        $today = $now->format('Y-m-d');
        $lock = $this->documentLocks->forDate($supplierId, $today);
        if ($lock->inClosedPeriod || $lock->inClosingPeriod || $lock->dateLocked) {
            throw new QuickReceiptException('period_closed', 'Doklad spadá do uzavřeného účetního období.', 409);
        }
        $currencyId = $this->czkCurrencyId($supplierId)
            ?? throw QuickReceiptException::validation('Firma nemá měnu Kč.', 'currency');
        $client = $this->client($supplierId, $in['client_id']);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            [, $invoice] = $this->prepareDraft($supplierId, $userId, $in, $today, $today, $registerId, $client, $currencyId);
            return EetValues::toCents(EetValues::amount((string) $invoice['amount_to_pay']));
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    /**
     * @param array<string,mixed> $in
     * @param array{id:int, cash_register_id:?int}|null $device
     * @return array{event_id:?int,cash_document_id:?int,warnings:list<array<string,mixed>>}
     */
    private function settleIssuedReceipt(int $supplierId, int $userId, int $receiptId, int $invoiceId, array $in, string $amount,
        ?array $device, ?int $registerId, ?int $recordedPaymentId = null): array
    {
        $cashDocumentId = null;
        $eventId = null;
        $warnings = [];
        if ($in['channel'] === self::QR_CHANNEL) {
            $eventId = $this->payments->createReceiptIntentWithinTransaction($supplierId, $userId, $invoiceId, $device['id'] ?? null, $in['contact_context'], $in['note']);
        } elseif ($registerId !== null) {
            $split = $in['payment_parts'] ?? null;
            if ($split !== null) {
                $card = $this->payments->acceptWithinTransaction($supplierId, $userId,
                    PaymentEventService::internalKey('quick-receipt-card', $receiptId), [
                        'amount' => $split['card_terminal'],
                        'currency' => 'CZK',
                        'channel' => 'card_terminal',
                        'contact_context' => $in['contact_context'],
                        'device_id' => $device['id'] ?? null,
                        'invoice_id' => $invoiceId,
                        'note' => $in['note'],
                        'received_at' => $in['received_at'],
                    ]);
                $warnings = $card['warnings'];
            }
            $settlement = $this->cashSettlement->syncInvoice($supplierId, $invoiceId, $userId > 0 ? $userId : null, $device['id'] ?? null,
                $in['received_at'] ?? null, $recordedPaymentId, $in['contact_context']);
            if ($settlement['status'] !== CashSettlementService::CREATED) {
                throw new QuickReceiptException('cash_settlement_failed',
                    'Hotovost se nepodařilo přijmout do pokladny (' . (string) ($settlement['reason'] ?? 'neznámý důvod') . ').',
                    422, ['reason' => $settlement['reason'] ?? null]);
            }
            $cashDocumentId = (int) $settlement['cash_document_id'];
            $eventId = $recordedPaymentId ?? $this->eventForCashDocument($supplierId, $cashDocumentId);
            if ($split !== null) {
                if ($eventId === null) {
                    throw new \LogicException('Chybí platební událost hotovostní části.');
                }
                $this->db->pdo()->prepare(
                    "INSERT INTO pos_receipt_tenders (supplier_id, receipt_id, channel, amount, payment_event_id)
                         VALUES (?, ?, 'cash', ?, ?), (?, ?, 'card_terminal', ?, ?)"
                )->execute([$supplierId, $receiptId, $split['cash'], $eventId,
                    $supplierId, $receiptId, $split['card_terminal'], $card['event_id']]);
            }
        } elseif ($recordedPaymentId !== null) {
            $this->payments->attachReceiptPaymentWithinTransaction($supplierId, $userId, $invoiceId, $recordedPaymentId, $amount);
            $eventId = $recordedPaymentId;
        } else {
            $accepted = $this->payments->acceptWithinTransaction($supplierId, $userId,
                PaymentEventService::internalKey('quick-receipt', $receiptId), [
                    'amount' => $amount,
                    'currency' => 'CZK',
                    'channel' => $in['channel'],
                    'contact_context' => $in['contact_context'],
                    'device_id' => $device['id'] ?? null,
                    'invoice_id' => $invoiceId,
                    'note' => $in['note'],
                    'received_at' => $in['received_at'] ?? null,
                ]);
            $eventId = $accepted['event_id'];
            $warnings = $accepted['warnings'];
        }

        return ['event_id' => $eventId, 'cash_document_id' => $cashDocumentId, 'warnings' => $warnings];
    }

    /** @param array<string,mixed> $in */
    private function insertAttempt(int $supplierId, int $userId, string $key, string $hash, array $in, ?int $deviceId): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO quick_receipts
             (supplier_id, idempotency_key, request_hash, device_id, channel, received_amount, staff_cash_tip, note, created_by, parent_receipt_id,
              stock_warehouse_id, stock_warehouse_context_invalid)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$supplierId, $key, $hash, $deviceId, $in['channel'], $in['received_amount'], $in['staff_cash_tip'] ?? null, $in['note'],
            $userId > 0 ? $userId : null, $in['resume_receipt_id'] ?? null,
            $in['stock_warehouse']->id, (int) $in['stock_warehouse']->invalidContext]);

        return (int) $pdo->lastInsertId();
    }

    /** @return array<string,mixed> */
    private function lockOriginalReceipt(int $supplierId, int $receiptId): array
    {
        $q = $this->db->pdo()->prepare('SELECT * FROM quick_receipts WHERE id = ? AND supplier_id = ? AND parent_receipt_id IS NULL FOR UPDATE');
        $q->execute([$receiptId, $supplierId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new QuickReceiptException('receipt_not_found', 'Původní rychlá účtenka nebyla nalezena.', 404);
        }

        return $row;
    }

    /** @param array<string,mixed> $original @return array<string,mixed>|null */
    private function pendingRecovery(int $supplierId, array $original): ?array
    {
        if ($original['document_issue_code'] !== null) {
            return $original;
        }
        if ($original['channel'] !== self::QR_CHANNEL) {
            return null;
        }
        $q = $this->db->pdo()->prepare('SELECT * FROM quick_receipts
            WHERE supplier_id = ? AND parent_receipt_id = ? AND document_issue_code IS NOT NULL LIMIT 1 FOR UPDATE');
        $q->execute([$supplierId, (int) $original['id']]);

        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * @param array<string,mixed> $original
     * @param array<string,mixed> $in
     * @param array{id:int,cash_register_id:?int}|null $device
     * @param array<string,mixed>|null $client
     * @return array<string,mixed>
     */
    private function resumeInTransaction(int $supplierId, int $userId, int $receiptId, array $original, array $in,
        \DateTimeImmutable $now, ?array $device, ?int $registerId, ?array $client, int $currencyId, ?array $recovery): array
    {
        if ($recovery !== null && ($recovery['channel'] !== $in['channel'] || $recovery['payment_event_id'] === null)) {
            throw new QuickReceiptException('receipt_payment_changed', 'Při doplnění dokladu zachovejte původní způsob úhrady.', 409);
        }
        if ($original['document_issue_code'] !== null) {
            self::assertSaleContent($original, $in, false);
            if ($original['channel'] === 'card_terminal') {
                $attempt = $this->db->pdo()->prepare(
                    "SELECT captured_at FROM pos_terminal_attempts
                     WHERE supplier_id = ? AND receipt_id = ? AND status = 'completed' LIMIT 1"
                );
                $attempt->execute([$supplierId, (int) $original['id']]);
                $captured = $attempt->fetchColumn();
                if (is_string($captured)) {
                    $in['verified_sale_date'] = EetValues::local(new \DateTimeImmutable($captured, new \DateTimeZone('UTC')))->format('Y-m-d');
                }
            }
            return $this->createInTransaction($supplierId, $userId, $receiptId, $in, $now, $device, $registerId, $client, $currencyId, $original);
        }
        $invoice = $this->resumableQrInvoice($supplierId, $original, $in);
        $invoiceDate = (string) $invoice['issue_date'];
        if ($invoiceDate !== $now->format('Y-m-d')) {
            $lock = $this->documentLocks->forDate($supplierId, $invoiceDate);
            if ($lock->inClosedPeriod || $lock->inClosingPeriod || $lock->dateLocked) {
                throw new QuickReceiptException('period_closed', 'Původní doklad spadá do zamčeného účetního období.', 409);
            }
        }
        $invoiceId = (int) $invoice['id'];
        $amount = EetValues::amount((string) $invoice['amount_to_pay']);
        $this->assertPaymentAmount($in, $amount);
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE invoices SET payment_method = ?, cash_register_id = ? WHERE id = ? AND supplier_id = ?')
            ->execute([EetPaymentCommand::DEFAULT_METHOD_BY_CHANNEL[$in['channel']], $registerId, $invoiceId, $supplierId]);
        $payment = $this->settleIssuedReceipt($supplierId, $userId, $receiptId, $invoiceId, $in, $amount, $device, $registerId,
            $recovery !== null ? (int) $recovery['payment_event_id'] : null);
        $this->storeSettlement($supplierId, $receiptId, $payment);
        if ($recovery !== null) {
            $pdo->prepare('UPDATE quick_receipts SET document_issue_code = NULL, document_issue_message = NULL, cash_document_id = ? WHERE id = ? AND supplier_id = ?')
                ->execute([$payment['cash_document_id'], (int) $recovery['id'], $supplierId]);
        }

        return ['id' => $receiptId, 'invoice_id' => $invoiceId, 'varsymbol' => (string) $invoice['varsymbol'], 'amount' => $amount,
            'cash_document_id' => $payment['cash_document_id'], 'warnings' => $payment['warnings'], 'new_invoice' => false];
    }

    /** @param array<string,mixed> $original @param array<string,mixed> $in @return array<string,mixed> */
    private function resumableQrInvoice(int $supplierId, array $original, array $in): array
    {
        if ($original['channel'] !== self::QR_CHANNEL || $original['invoice_id'] === null) {
            throw new QuickReceiptException('receipt_already_paid', 'Tato účtenka už má zpracovanou platbu.', 409);
        }

        self::assertSaleContent($original, $in, true);
        $pdo = $this->db->pdo();
        $invoiceId = (int) $original['invoice_id'];
        $lock = $pdo->prepare('SELECT id FROM invoices WHERE id = ? AND supplier_id = ? FOR UPDATE');
        $lock->execute([$invoiceId, $supplierId]);
        $invoice = $lock->fetchColumn() !== false ? $this->invoices->find($invoiceId) : null;
        if ($invoice === null || !in_array($invoice['status'], ['issued', 'sent'], true)
            || EetValues::toCents(EetValues::amount((string) $invoice['paid_total'])) !== 0) {
            throw new QuickReceiptException('receipt_already_paid', 'Doklad už není otevřený pro novou úhradu.', 409);
        }
        $active = $pdo->prepare(
            "SELECT payment_order_status FROM payment_events
              WHERE supplier_id = ? AND invoice_id = ? AND origin = 'payment_intent'
                AND payment_order_status IN ('initiated', 'operator_confirmed', 'settled') LIMIT 1"
        );
        $active->execute([$supplierId, $invoiceId]);
        if ($active->fetchColumn() !== false) {
            throw new QuickReceiptException('receipt_qr_active', 'Původní QR záměr musí být před změnou úhrady zrušený a nepotvrzený.', 409);
        }
        return $invoice;
    }

    /** @param array<string,mixed> $original @param array<string,mixed> $in */
    private static function assertSaleContent(array $original, array $in, bool $includeClient): void
    {
        if (!hash_equals((string) $original['sale_content_hash'], self::saleContentHash($in, $includeClient))) {
            throw new QuickReceiptException('receipt_content_changed', 'Položky vystaveného nebo již zaplaceného prodeje nelze při jeho dokončení změnit.', 409);
        }
    }

    /** @param array{event_id:?int,cash_document_id:?int} $payment */
    private function storeSettlement(int $supplierId, int $receiptId, array $payment): void
    {
        $this->db->pdo()->prepare('UPDATE quick_receipts SET payment_event_id = ?, cash_document_id = ? WHERE id = ? AND supplier_id = ?')
            ->execute([$payment['event_id'], $payment['cash_document_id'], $receiptId, $supplierId]);
    }

    /** @param array<string,mixed> $in */
    private static function saleContentHash(array $in, bool $includeClient = true): string
    {
        $content = ['items' => $in['items'], 'prices_include_vat' => $in['prices_include_vat']];
        if ($includeClient) {
            $content['client_id'] = $in['client_id'];
            if (!empty($in['consumer_sale'])) {
                $content['consumer_sale'] = true;
            }
        }
        if (!empty($in['deferred_cash'])) {
            $content['deferred_cash'] = [
                'received_at' => $in['received_at'],
                'device_id' => $in['device_id'],
                'cash_register_id' => $in['cash_register_id'],
            ];
        }

        return PaymentEventService::requestHash('mobile.receipts.sale', $content);
    }

    /** @param array<string,mixed> $in */
    private function assertPaymentAmount(array $in, string $amount): void
    {
        $expected = EetValues::toCents($amount);
        if (isset($in['confirmed_amount']) && EetValues::toCents($in['confirmed_amount']) !== $expected) {
            throw new QuickReceiptException('receipt_amount_mismatch', 'Přijatá platba se liší od vypočtené částky dokladu.', 422);
        }
        $cashDue = $in['payment_parts']['cash'] ?? $amount;
        if ($in['received_amount'] !== null && EetValues::toCents($in['received_amount']) < EetValues::toCents($cashDue)) {
            throw QuickReceiptException::validation('Přijatá hotovost je nižší než částka k úhradě (' . $cashDue . ').', 'received_amount', ['amount' => $cashDue]);
        }
    }

    private static function recoverableDocumentIssue(QuickReceiptException|StockException $error): ?QuickReceiptException
    {
        if ($error instanceof StockException) {
            return new QuickReceiptException('stock.error.' . $error->errorCode, $error->getMessage(), $error->httpStatus);
        }
        return in_array($error->errorCode, [
            'client_required', 'period_closed', 'cash_settlement_failed', 'not_vat_payer_at_date',
            'simplified_document_not_allowed', 'receipt_amount_mismatch',
            'pos_stock_warehouse_context', 'pos_stock_warehouse_unavailable',
        ], true) ? $error : null;
    }

    /** @param array<string,mixed> $in @return array<string,mixed> */
    private function recordWithoutDocument(int $supplierId, int $userId, int $receiptId, array $in,
        ?int $deviceId, QuickReceiptException $error, ?int $existingInvoiceId): array
    {
        $payment = $this->payments->acceptReceiptWithoutDocumentWithinTransaction($supplierId, $userId,
            PaymentEventService::internalKey('quick-receipt-recovery', $receiptId), [
                'amount' => $in['confirmed_amount'],
                'currency' => 'CZK',
                'channel' => $in['channel'],
                'contact_context' => $in['contact_context'],
                'device_id' => $deviceId,
                'note' => $in['note'],
                'received_at' => $in['received_at'],
            ], $in['items'], $in['prices_include_vat'], $existingInvoiceId);
        $this->db->pdo()->prepare(
            'UPDATE quick_receipts SET payment_event_id = ?, document_issue_code = ?, document_issue_message = ?, sale_content_hash = ?
              WHERE id = ? AND supplier_id = ?'
        )->execute([$payment['event_id'], $error->errorCode, mb_substr($error->getMessage(), 0, 500),
            self::saleContentHash($in, false), $receiptId, $supplierId]);

        return ['id' => $receiptId, 'invoice_id' => null, 'amount' => $in['confirmed_amount'], 'document_issue' => $error->errorCode];
    }

    /**
     * Daňové brány vystavení — stejné jako u vystavení z editoru.
     *
     * @param array<string,mixed> $invoice
     */
    private function assertIssuable(array $invoice, bool $walkIn): void
    {
        if (!InvoiceItemKind::hasAmountLine((array) $invoice['items'])) {
            throw QuickReceiptException::validation('Účtenka musí obsahovat alespoň jednu položku.', 'items');
        }
        if (!InvoiceAmountPolicy::hasPositiveAmountToPay($invoice)) {
            throw QuickReceiptException::validation('Částka účtenky musí být kladná.', 'items');
        }
        foreach (['reverseChargeRejection', 'simplifiedOnlyClientRejection', 'walkInRejection', 'simplifiedRejection', 'vatPayerRejection'] as $gate) {
            $rejected = $this->taxGate->{$gate}($invoice);
            if ($rejected === null) {
                continue;
            }
            if ($walkIn && $rejected['code'] === 'simplified_document_not_allowed') {
                throw new QuickReceiptException('client_required',
                    $rejected['message'] . ' Vyberte odběratele, vystaví se běžný daňový doklad.', 422, ['field' => 'client_id']);
            }
            throw new QuickReceiptException($rejected['code'], $rejected['message'], $rejected['status']);
        }
    }

    /**
     * Platební událost z příjmového pokladního dokladu rychlé účtenky.
     */
    private function eventForCashDocument(int $supplierId, int $cashDocumentId): ?int
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.payment_event_id
               FROM payment_event_allocations a
               JOIN payment_events e ON e.id = a.payment_event_id AND e.supplier_id = a.supplier_id AND e.kind = 'payment'
              WHERE a.supplier_id = ? AND a.cash_document_id = ?
              ORDER BY a.id LIMIT 1"
        );
        $stmt->execute([$supplierId, $cashDocumentId]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function replay(int $supplierId, int $userId, array $row, string $hash, bool $publicLink): array
    {
        if (!hash_equals((string) $row['request_hash'], $hash)) {
            throw new IdempotencyConflictException();
        }
        if ($row['invoice_id'] === null && $row['parent_receipt_id'] === null && $row['document_issue_code'] === null) {
            throw new QuickReceiptException('receipt_incomplete', 'Účtenka se stejným klíčem se ještě zpracovává.', 409);
        }
        return $this->present($supplierId, $userId, $row, true, $publicLink);
    }

    /** @param array<string,mixed> $row @param array<string,mixed>|null $original */
    private function receiptStaffCashTip(int $supplierId, array $row, ?array $original): ?string
    {
        if ($row['staff_cash_tip'] !== null) {
            return EetValues::amount((string) $row['staff_cash_tip']);
        }
        if ($row['channel'] !== 'cash' || $row['parent_receipt_id'] === null || $row['payment_event_id'] === null) {
            return null;
        }
        if (($original['payment_event_id'] ?? null) === $row['payment_event_id'] && ($original['staff_cash_tip'] ?? null) !== null) {
            return EetValues::amount((string) $original['staff_cash_tip']);
        }
        if (($original['channel'] ?? null) !== self::QR_CHANNEL) {
            return null;
        }
        $query = $this->db->pdo()->prepare('SELECT staff_cash_tip FROM quick_receipts
            WHERE supplier_id = ? AND parent_receipt_id = ? AND payment_event_id = ? AND staff_cash_tip IS NOT NULL LIMIT 1');
        $query->execute([$supplierId, $row['parent_receipt_id'], $row['payment_event_id']]);
        $tip = $query->fetchColumn();

        return $tip !== false ? EetValues::amount((string) $tip) : null;
    }

    /**
     * Odpověď: doklad, úhrada, pokladní doklad a oddělené stavy peněz, dokladu a EET.
     *
     * @param array<string,mixed> $row řádek quick_receipts
     * @return array<string,mixed>
     */
    private function present(int $supplierId, int $userId, array $row, bool $replayed, bool $publicLink): array
    {
        $original = $row['parent_receipt_id'] !== null ? $this->findById($supplierId, (int) $row['parent_receipt_id']) : $row;
        $invoiceId = (int) ($original['invoice_id'] ?? 0);
        $invoice = $invoiceId > 0 ? ($this->invoices->find($invoiceId) ?? []) : [];
        $total = EetValues::amount((string) ($invoice['total_with_vat'] ?? '0'));
        $received = $row['received_amount'] !== null ? EetValues::amount((string) $row['received_amount']) : null;

        $event = null;
        if ($row['payment_event_id'] !== null) {
            $publicId = $this->db->pdo()->prepare('SELECT public_id FROM payment_events WHERE id = ? AND supplier_id = ?');
            $publicId->execute([(int) $row['payment_event_id'], $supplierId]);
            $pid = $publicId->fetchColumn();
            if ($pid !== false) {
                $event = $this->payments->detail($supplierId, (string) $pid);
            }
        }
        $cashDocument = null;
        if ($row['cash_document_id'] !== null) {
            $doc = $this->db->pdo()->prepare('SELECT id, doc_number, register_id, status FROM cash_documents WHERE id = ? AND supplier_id = ?');
            $doc->execute([(int) $row['cash_document_id'], $supplierId]);
            $d = $doc->fetch(PDO::FETCH_ASSOC);
            if ($d !== false) {
                $cashDocument = ['id' => (int) $d['id'], 'doc_number' => $d['doc_number'], 'register_id' => (int) $d['register_id'], 'status' => (string) $d['status']];
            }
        }
        $eet = $event['eet'] ?? null;
        $decision = $event['eet_decision']['decision'] ?? 'inactive';

        $link = null;
        if ($invoiceId > 0 && $publicLink && $this->publicLinks->isEnabled() && ReceiptLinkService::ineligibility($invoice) === null) {
            try {
                $link = $this->receiptLinks->create($supplierId, $invoiceId, $userId > 0 ? $userId : null);
            } catch (\Throwable $e) {
                // Účtenka je vystavená a zaplacená; odkaz jde vytvořit i dodatečně.
                error_log('Veřejný odkaz rychlé účtenky #' . $invoiceId . ' se nepodařilo vytvořit: ' . $e->getMessage());
            }
        }

        $pending = $row['document_issue_code'] ?? $original['document_issue_code'] ?? null;
        $pendingMessage = $row['document_issue_message'] ?? $original['document_issue_message'] ?? null;
        $paymentAmount = $pending === null && $invoiceId > 0 ? EetValues::amount((string) ($invoice['amount_to_pay'] ?? '0')) : (string) ($event['amount'] ?? '0.00');
        $parts = [];
        if ($row['cash_document_id'] !== null) {
            $stmt = $this->db->pdo()->prepare(
                'SELECT t.channel, t.amount, COALESCE(r.status, e.eet_decision) AS eet_status
                   FROM pos_receipt_tenders t
                   JOIN payment_events e ON e.id = t.payment_event_id AND e.supplier_id = t.supplier_id
                   LEFT JOIN eet_records r ON r.payment_event_id = e.id AND r.supplier_id = e.supplier_id AND r.kind = "sale"
                  WHERE t.supplier_id = ? AND t.receipt_id = ? ORDER BY t.channel'
            );
            $stmt->execute([$supplierId, (int) $row['id']]);
            $parts = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        $cashDue = $parts === [] ? $paymentAmount : (string) $parts[0]['amount'];
        $staffCashTip = $this->receiptStaffCashTip($supplierId, $row, $original);
        $intent = $row['channel'] === self::QR_CHANNEL && $row['payment_event_id'] !== null
            ? $this->payments->receiptIntent($supplierId, (int) $row['payment_event_id']) : null;
        return [
            'receipt_id' => (int) ($original['id'] ?? $row['id']),
            'idempotent_replay' => $replayed,
            'invoice' => $invoiceId > 0 && $pending === null ? [
                'id' => $invoiceId,
                'number' => $invoice['varsymbol'] ?? null,
                'is_simplified' => !empty($invoice['is_simplified']),
                'is_consumer_sale' => !empty($invoice['is_consumer_sale']),
                'issue_date' => $invoice['issue_date'] ?? null,
                'status' => $invoice['status'] ?? null,
                'currency' => $invoice['currency'] ?? 'CZK',
                'total_without_vat' => EetValues::amount((string) ($invoice['total_without_vat'] ?? '0')),
                'total_vat' => EetValues::amount((string) ($invoice['total_vat'] ?? '0')),
                'total_with_vat' => $total,
                'vat_breakdown' => $invoice['vat_breakdown'] ?? [],
                'pdf_url' => '/api/invoices/' . $invoiceId . '/pdf',
            ] : null,
            'payment' => [
                'channel' => (string) $row['channel'],
                'payment_method' => $invoice['payment_method'] ?? null,
                'amount' => $paymentAmount,
                'received_amount' => $received,
                'change_amount' => $received !== null
                    ? EetValues::fromCents(max(0, EetValues::toCents($received) - EetValues::toCents($cashDue))) : null,
                'event' => $intent === null ? $event : null,
            ] + ($parts !== [] ? ['parts' => $parts] : []) + ($intent !== null ? ['intent' => $intent] : [])
                + ($staffCashTip !== null ? ['staff_cash_tip' => $staffCashTip] : []),
            'cash_document' => $cashDocument,
            'states' => [
                'money' => $event['payment_order_status'] ?? 'settled',
                'document' => $pending !== null ? 'action_required' : ($invoice['status'] ?? null),
                'eet' => $eet['status'] ?? $decision,
            ],
            'eet' => [
                'decision' => $decision,
                'record' => $eet,
            ],
            'public_receipt_url' => $link['url'] ?? null,
            'public_receipt_expires_at' => $link['expires_at'] ?? null,
        ] + ($pending !== null ? ['document_issue' => ['code' => $pending, 'message' => (string) $pendingMessage]] : []);
    }

    /**
     * Validace a normalizace těla. Otisk idempotence se počítá z výsledku.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function normalize(int $supplierId, array $input): array
    {
        $channel = $input['channel'] ?? null;
        if (!is_string($channel) || !in_array($channel, self::CHANNELS, true)) {
            throw QuickReceiptException::validation('Uveďte způsob platby: hotově (cash), kartou na terminálu (card_terminal), poukazem (stored_value), nebo QR platbou na místě (qr_in_person).',
                'channel', ['allowed' => self::CHANNELS]);
        }
        $context = $input['contact_context'] ?? 'in_person';
        if (!is_string($context) || !in_array($context, EetPolicyInput::CONTACT_CONTEXTS, true)) {
            throw QuickReceiptException::validation('Neplatná hodnota pole contact_context.', 'contact_context', ['allowed' => EetPolicyInput::CONTACT_CONTEXTS]);
        }
        $currency = strtoupper(trim((string) ($input['currency'] ?? 'CZK')));
        if ($currency !== 'CZK') {
            // Hotovost jde do korunové pokladny a QR / EET účtenky jsou v Kč; cizoměnový
            // prodej se vystavuje fakturou v editoru.
            throw new QuickReceiptException('currency_unsupported', 'Rychlá účtenka se vystavuje jen v Kč.', 422, ['field' => 'currency']);
        }
        $rawItems = $input['items'] ?? null;
        $consumerSale = array_key_exists('consumer_sale', $input) ? $input['consumer_sale'] : false;
        if (!is_bool($consumerSale)) {
            throw QuickReceiptException::validation('Volba prodeje spotřebiteli musí být true nebo false.', 'consumer_sale');
        }
        if ($consumerSale && (isset($input['client_id']) || $context !== 'in_person'
            || !in_array($channel, ['cash', 'card_terminal'], true) || isset($input['payment_parts'])
            || !empty($input['deferred_cash']) || $this->planner->domesticCountry($supplierId) !== 'CZ')) {
            throw QuickReceiptException::validation('Doklad o zakoupení je určen pro tuzemský prodej spotřebiteli bez odběratele, placený na místě hotově nebo kartou.', 'consumer_sale');
        }
        if (!is_array($rawItems) || $rawItems === [] || count($rawItems) > self::MAX_ITEMS || !array_is_list($rawItems)) {
            throw QuickReceiptException::validation('Účtenka musí mít 1 až ' . self::MAX_ITEMS . ' položek.', 'items');
        }
        $items = [];
        $gross = null;
        foreach ($rawItems as $i => $raw) {
            if (!is_array($raw)) {
                throw QuickReceiptException::validation('Položka č. ' . ($i + 1) . ' není objekt.', 'items.' . $i);
            }
            $stockItemId = self::positiveInt($raw['stock_item_id'] ?? null, 'items.' . $i . '.stock_item_id');
            $description = is_string($raw['description'] ?? null) ? trim($raw['description']) : '';
            $unit = is_string($raw['unit'] ?? null) ? mb_substr(trim($raw['unit']), 0, 20) : '';
            $quantity = self::decimal($raw['quantity'] ?? 1, 'items.' . $i . '.quantity', 3);
            if ((float) $quantity <= 0 || (float) $quantity > 1000000) {
                throw QuickReceiptException::validation('Množství položky č. ' . ($i + 1) . ' musí být kladné.', 'items.' . $i . '.quantity');
            }
            $price = self::decimal($raw['unit_price'] ?? null, 'items.' . $i . '.unit_price', UnitPricePrecision::DECIMALS);
            if ((float) $price < 0 || (float) $price >= 100000000) {
                throw QuickReceiptException::validation('Cena položky č. ' . ($i + 1) . ' musí být nezáporná.', 'items.' . $i . '.unit_price');
            }
            $rate = self::decimal($raw['vat_rate'] ?? 0, 'items.' . $i . '.vat_rate', 2);
            $includesVat = filter_var($raw['prices_include_vat'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($includesVat === null) {
                throw QuickReceiptException::validation('Neplatná hodnota prices_include_vat.', 'items.' . $i . '.prices_include_vat');
            }
            // Režim cen je vlastnost dokladu, ne řádku: DPH se počítá shora nebo zdola pro celý doklad.
            if ($gross !== null && $gross !== $includesVat) {
                throw QuickReceiptException::validation('Všechny položky účtenky musí mít ceny buď s DPH, nebo bez DPH.', 'items.' . $i . '.prices_include_vat');
            }
            $gross = $includesVat;
            if ($stockItemId !== null) {
                $stock = $this->stockItem($supplierId, $stockItemId);
                $description = $description !== '' ? $description : (string) $stock['name'];
                $unit = $unit !== '' ? $unit : (string) ($stock['default_sale_unit'] ?? $stock['unit'] ?? '');
            }
            if ($description === '') {
                throw QuickReceiptException::validation('Položka č. ' . ($i + 1) . ' musí mít popis nebo skladovou kartu.', 'items.' . $i . '.description');
            }
            if ($consumerSale && in_array(mb_strtolower(trim($description)), ['volná položka', 'open-price item'], true)) {
                throw QuickReceiptException::validation('Na dokladu o zakoupení uveďte název výrobku nebo služby.', 'items.' . $i . '.description');
            }
            $items[] = [
                'stock_item_id' => $stockItemId,
                'description' => mb_substr($description, 0, 500),
                'quantity' => $quantity,
                'unit' => $unit,
                'unit_price' => $price,
                'vat_rate' => (float) $rate,
            ];
        }
        $received = $input['received_amount'] ?? null;
        $received = $received === null || $received === '' ? null : EetValues::amount($received, 'received_amount');
        if ($received !== null && $channel !== 'cash') {
            throw QuickReceiptException::validation('Přijatou částku lze zadat jen u hotovosti.', 'received_amount');
        }
        $deviceId = self::positiveInt($input['device_id'] ?? null, 'device_id');
        $cashRegisterId = self::positiveInt($input['cash_register_id'] ?? null, 'cash_register_id');
        $deferredCash = $input['deferred_cash'] ?? false;
        if (!is_bool($deferredCash) || ($deferredCash && ($channel !== 'cash' || $context !== 'in_person'
            || ($input['payment_received'] ?? false) !== true || $deviceId === null || $cashRegisterId === null))) {
            throw QuickReceiptException::validation('Při odesílání offline prodeje musí jít o přijatou hotovost na zvoleném pokladním zařízení.', 'deferred_cash');
        }
        $note = is_string($input['note'] ?? null) ? trim($input['note']) : '';
        $resumeId = self::positiveInt($input['resume_receipt_id'] ?? null, 'resume_receipt_id');
        $paid = $input['payment_received'] ?? false;
        if (!is_bool($paid) || ($paid && $channel === self::QR_CHANNEL)) {
            throw QuickReceiptException::validation('Uveďte potvrzení skutečně přijaté platby pouze u okamžité úhrady.', 'payment_received');
        }
        $staffCashTip = $input['staff_cash_tip'] ?? null;
        $staffCashTip = $staffCashTip === null ? null
            : EetValues::amount(is_float($staffCashTip) ? (string) $staffCashTip : $staffCashTip, 'staff_cash_tip');
        if ($staffCashTip !== null && $staffCashTip !== '0.00') {
            $tipCents = EetValues::toCents($staffCashTip);
            if ($tipCents < 0 || $tipCents > EetValues::MAX_ABS_CENTS || $channel !== 'cash' || !$paid || $received === null) {
                throw QuickReceiptException::validation('Zadejte platné hotovostní spropitné přímo obsluze a potvrďte přijatou hotovost bez spropitného.', 'staff_cash_tip');
            }
        }
        $parts = $input['payment_parts'] ?? null;
        $split = null;
        if ($parts !== null) {
            if ($channel !== 'cash' || !$paid || $cashRegisterId === null || $resumeId !== null || $deferredCash
                || !is_array($parts) || count($parts) !== 2 || !array_key_exists('cash', $parts) || !array_key_exists('card_terminal', $parts)) {
                throw QuickReceiptException::validation('Dělená úhrada vyžaduje hotovost, kartu, pokladnu a potvrzení obou plateb.', 'payment_parts');
            }
            $split = [
                'cash' => EetValues::amount($parts['cash'], 'payment_parts.cash'),
                'card_terminal' => EetValues::amount($parts['card_terminal'], 'payment_parts.card_terminal'),
            ];
            if (EetValues::toCents($split['cash']) <= 0 || EetValues::toCents($split['card_terminal']) <= 0) {
                throw QuickReceiptException::validation('Obě části dělené úhrady musí být kladné.', 'payment_parts');
            }
        }
        $payment = [];
        if ($paid) {
            $confirmed = EetValues::amount($input['confirmed_amount'] ?? null, 'confirmed_amount');
            $receivedAt = $input['received_at'] ?? null;
            $cashDue = $split['cash'] ?? $confirmed;
            if (EetValues::toCents($confirmed) <= 0 || EetValues::toCents($confirmed) > EetValues::MAX_ABS_CENTS
                || ($split !== null && EetValues::toCents($confirmed) !== EetValues::toCents($split['cash']) + EetValues::toCents($split['card_terminal']))
                || ($received !== null && EetValues::toCents($received) < EetValues::toCents($cashDue))) {
                throw QuickReceiptException::validation('Potvrzená částka musí odpovídat skutečně přijaté úhradě.', 'confirmed_amount');
            }
            if (!is_string($receivedAt) || $receivedAt === '') {
                throw QuickReceiptException::validation('Uveďte původní čas přijetí platby.', 'received_at');
            }
            $payment = ['payment_received' => true, 'confirmed_amount' => $confirmed, 'received_at' => $receivedAt];
        }

        $warehouseToken = $input['stock_warehouse_token'] ?? null;
        if ($warehouseToken !== null && (!is_string($warehouseToken) || strlen($warehouseToken) > 512)) {
            throw QuickReceiptException::validation('Ověření skladu pokladního zařízení nemá platný formát.', 'stock_warehouse_token');
        }
        $offlineToken = $input['offline_cash_token'] ?? null;
        if ($offlineToken !== null && (!$deferredCash || !is_string($offlineToken) || strlen($offlineToken) > 512)) {
            throw QuickReceiptException::validation('Ověření offline hotovosti nemá platný formát.', 'offline_cash_token');
        }
        return [
            'channel' => $channel,
            'contact_context' => $context,
            'currency' => $currency,
            'device_id' => $deviceId,
            'cash_register_id' => $cashRegisterId,
            'client_id' => self::positiveInt($input['client_id'] ?? null, 'client_id'),
            ...($consumerSale ? ['consumer_sale' => true] : []),
            'prices_include_vat' => (bool) $gross,
            'items' => $items,
            'received_amount' => $received,
            'note' => $note === '' ? null : mb_substr($note, 0, 255),
            'public_link' => filter_var($input['public_link'] ?? true, FILTER_VALIDATE_BOOLEAN),
        ] + $payment + ($split !== null ? ['payment_parts' => $split] : []) + ($deferredCash ? ['deferred_cash' => true] : []) + ($resumeId !== null ? ['resume_receipt_id' => $resumeId] : [])
            + ($staffCashTip !== null && $staffCashTip !== '0.00' ? ['staff_cash_tip' => $staffCashTip] : [])
            + ($warehouseToken !== null ? ['stock_warehouse_token' => $warehouseToken] : [])
            + ($offlineToken !== null ? ['offline_cash_token' => $offlineToken] : []);
    }

    /**
     * Zařízení EET: zadané (musí patřit firmě), jinak výchozí aktivní zařízení firmy bez pověření.
     *
     * @param array<string,mixed> $settings
     * @return array{id:int,cash_register_id:?int,stock_warehouse_id:?int,pos_profile:string,pos_profile_changed_at:?string}|null
     */
    private function device(int $supplierId, ?int $deviceId, array $settings, bool $lock = false): ?array
    {
        $explicit = $deviceId !== null;
        $deviceId ??= (int) ($settings['default_device_id'] ?? 0) ?: null;
        if ($deviceId === null) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare('SELECT id, cash_register_id, stock_warehouse_id, active, delegation, pos_profile, pos_profile_changed_at
            FROM eet_devices WHERE id = ? AND supplier_id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$deviceId, $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        // Výchozí zařízení v pověření se nepoužije: tržba v pověření jen výslovnou volbou.
        if ($row === false || (!$explicit && ((int) $row['active'] !== 1 || (string) $row['delegation'] !== 'none'))) {
            if ($explicit) {
                throw new QuickReceiptException('device_not_found', 'Pokladní zařízení nenalezeno.', 404, ['field' => 'device_id']);
            }
            return null;
        }
        if ((int) $row['active'] !== 1) {
            throw QuickReceiptException::validation('Pokladní zařízení není aktivní.', 'device_id');
        }
        return [
            'id' => (int) $row['id'],
            'cash_register_id' => $row['cash_register_id'] !== null ? (int) $row['cash_register_id'] : null,
            'stock_warehouse_id' => $row['stock_warehouse_id'] !== null ? (int) $row['stock_warehouse_id'] : null,
            'pos_profile' => $row['pos_profile'],
            'pos_profile_changed_at' => $row['pos_profile_changed_at'],
        ];
    }

    private static function assertSaleProfile(?array $device, ?\DateTimeImmutable $acceptedAt = null): void
    {
        if (($device['pos_profile'] ?? null) !== PosDeviceProfile::Kitchen->value) {
            return;
        }
        $changed = $device['pos_profile_changed_at'];
        if ($acceptedAt !== null && $changed !== null
            && $acceptedAt < new \DateTimeImmutable($changed, new \DateTimeZone('UTC'))) {
            return;
        }
        throw new QuickReceiptException('pos_kitchen_only', 'Kuchyňské zařízení nepřijímá platby. Vyberte prodejní pokladnu.', 409);
    }

    private function assertRegister(int $supplierId, int $registerId): void
    {
        $stmt = $this->db->pdo()->prepare('SELECT is_active FROM cash_registers WHERE id = ? AND supplier_id = ?');
        $stmt->execute([$registerId, $supplierId]);
        $active = $stmt->fetchColumn();
        if ($active === false) {
            throw new QuickReceiptException('cash_register_not_found', 'Pokladna nenalezena.', 404, ['field' => 'cash_register_id']);
        }
        if ((int) $active !== 1) {
            throw QuickReceiptException::validation('Pokladna není aktivní.', 'cash_register_id');
        }
    }

    /** @return array<string,mixed>|null */
    private function client(int $supplierId, ?int $clientId): ?array
    {
        if ($clientId === null) {
            return null;
        }
        $client = $this->clients->find($clientId);
        if ($client === null || (int) $client['supplier_id'] !== $supplierId) {
            throw new QuickReceiptException('client_not_found', 'Odběratel nenalezen.', 404, ['field' => 'client_id']);
        }
        return $client;
    }

    public function hasQrBankAccount(int $supplierId): bool
    {
        $currencyId = $this->czkCurrencyId($supplierId);
        return $currencyId !== null && $this->payments->canBuildReceiptQr($currencyId);
    }

    private function czkCurrencyId(int $supplierId): ?int
    {
        $stmt = $this->db->pdo()->prepare("SELECT id FROM currencies WHERE supplier_id = ? AND code = 'CZK' ORDER BY is_default DESC, id LIMIT 1");
        $stmt->execute([$supplierId]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    private function assertNoVirtualSets(int $supplierId, array $items): void
    {
        $ids = array_values(array_unique(array_filter(array_column($items, 'stock_item_id'))));
        if ($ids === []) {
            return;
        }
        $markers = implode(', ', array_fill(0, count($ids), '?'));
        $query = $this->db->pdo()->prepare("SELECT stock_item_id FROM product_sets WHERE supplier_id = ? AND stock_item_id IN ($markers) LIMIT 1");
        $query->execute([$supplierId, ...$ids]);
        if ($query->fetchColumn() !== false) {
            throw new QuickReceiptException('receipt_virtual_set_requires_assembly',
                'V pokladně prodejte zkompletovaný skladový výrobek místo virtuální sady.', 422, ['field' => 'items']);
        }
    }

    /** @return array<string,mixed> */
    private function stockItem(int $supplierId, int $id): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT name, unit, default_sale_unit FROM stock_items WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$supplierId, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw QuickReceiptException::validation('Skladová karta nenalezena.', 'stock_item_id');
        }
        return $row;
    }

    /** @return array<string,mixed>|null */
    private function findByKey(int $supplierId, string $key): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM quick_receipts WHERE supplier_id = ? AND idempotency_key = ?');
        $stmt->execute([$supplierId, $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    private function findById(int $supplierId, int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM quick_receipts WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$supplierId, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private static function positiveInt(mixed $value, string $field): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value <= 0) {
            throw QuickReceiptException::validation('Neplatné pole ' . $field . '.', $field);
        }
        return $value;
    }

    private static function decimal(mixed $value, string $field, int $scale): string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || preg_match('/^-?\d{1,12}(\.\d{1,' . $scale . '})?$/D', trim($value)) !== 1) {
            throw QuickReceiptException::validation('Pole ' . $field . ' musí být číslo s nejvýše ' . $scale . ' desetinnými místy.', $field);
        }
        return trim($value);
    }
}
