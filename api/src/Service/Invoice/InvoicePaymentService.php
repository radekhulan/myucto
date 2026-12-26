<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

use MyInvoice\Service\Integration\InvoiceWebhookEvents;
use MyInvoice\Service\Migration\MoneyS3\IssuedPaymentRecorder;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\ClientBankAccountRepository;
use MyInvoice\Service\Accounting\GoPay\GoPayPendingService;
use MyInvoice\Service\Eet\PaymentEventReconciliation;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Service\Stats\StatsRecomputer;
use MyInvoice\Service\Validation\InvoiceAmountPolicy;
use PDO;

/**
 * Evidence plateb k vydaným fakturám a proformám (#89).
 *
 * Zdroj pravdy je tabulka `invoice_payments`; `invoices.paid_total` je udržovaná
 * suma (přepočítává se zde po každé změně). Zbývá-k-úhradě = amount_to_pay - paid_total
 * (formule amount_to_pay se neměnila — je to statické „K úhradě" dokladu na PDF).
 *
 * Lifecycle status (`invoices.status`) se NErozšiřuje — platební stav je odvozená
 * dimenze (paymentStatus()): unpaid / partially_paid / paid / overpaid. Služba ale
 * přepíná lifecycle paid ↔ issued/sent podle toho, zda platby pokryjí částku:
 *   - suma plateb >= amount_to_pay - TOLERANCE → status 'paid', paid_at = poslední platba
 *   - smazání platby pod tuto hranici → revert na 'sent'/'issued' (jako unmark-paid)
 *
 * Transakce: respektuje otevřenou transakci volajícího (StatementMatcher), jinak
 * vlastní. Side-effecty (PDF invalidace, stats) běží až po DB zápisu.
 */
final class InvoicePaymentService
{
    /** Stejná tolerance jako StatementMatcher::EXACT_MATCH_TOLERANCE (DPH zaokrouhlení). */
    public const TOLERANCE = 0.05;

    /** Typy dokladů, na které lze evidovat platbu. */
    private const PAYABLE_TYPES = ['invoice', 'proforma'];
    private const PAYABLE_STATUSES = ['issued', 'sent', 'reminded', 'paid'];

    /**
     * Zdroje plateb, které smí párování banky dodatečně navázat na bankovní pohyb
     * (rekonciliace zaplacené faktury). Jen evidenční záznam peněz, které reálně přišly
     * bankou, nebo bankovní platba, která ztratila vazbu po smazání výpisu.
     *
     * Ne: `cash` (vyrovnala pokladna), `settlement` (zápočet proti účtu, vlastní zápis
     * na 311), `credit_note` (zápočet dobropisu, saldo snížil dobropis sám) ani platba
     * vzájemného zápočtu ({@see \MyInvoice\Service\Accounting\OffsetService}, zdroj
     * `manual`, poznáme ji podle offset_agreement_items). Bankovní zápis by pohledávku
     * 311 odúčtoval podruhé.
     */
    public const BANK_RECONCILABLE_SOURCES = ['legacy', 'manual', 'mark_paid', 'bank'];

    /**
     * SQL podmínka „platbu lze navázat na bankovní pohyb". Jediné místo pravidla pro
     * návrhy párování, sloučenou úhradu i {@see reconcileToBankTransaction()}.
     */
    public static function bankReconcilableSql(string $alias): string
    {
        return "{$alias}.bank_transaction_id IS NULL AND " . self::bankSettleableSql($alias);
    }

    /**
     * SQL podmínka „platbu smí vyrovnat bankovní pohyb" bez ohledu na to, zda už na
     * nějaký navázaná je (zdroj z {@see BANK_RECONCILABLE_SOURCES}, ne vzájemný zápočet).
     */
    public static function bankSettleableSql(string $alias): string
    {
        $sources = "'" . implode("','", self::BANK_RECONCILABLE_SOURCES) . "'";
        return "({$alias}.source IN ({$sources})"
            . " AND NOT EXISTS (SELECT 1 FROM offset_agreement_items oai_rec WHERE oai_rec.invoice_payment_id = {$alias}.id))";
    }

    public function __construct(
        private readonly Connection $db,
        private readonly InvoicePdfRenderer $pdf,
        private readonly StatsRecomputer $stats,
        private readonly ClientBankAccountRepository $clientBankAccounts,
        private readonly FinalFromProformaCreator $finalCreator,
        private readonly PaymentTaxDocumentCreator $taxDocCreator,
        private readonly GoPayPendingService $goPayPending,
        private readonly PaymentEventReconciliation $eetReconciliation,
        // DocumentAutoPoster se bere až při použití: přes BankPostingService závisí na téhle službě.
        private readonly \Psr\Container\ContainerInterface $container,
    ) {}

    /**
     * Odvozený platební stav dokladu. NULL pro draft/cancelled (nedává smysl).
     * Pracuje nad poli `status`, `amount_to_pay`, `paid_total` (najdi přes repo/SQL).
     */
    public static function paymentStatus(array $invoice): ?string
    {
        $status = (string) ($invoice['status'] ?? '');
        if (in_array($status, ['draft', 'cancelled'], true)) {
            return null;
        }
        $due  = (float) ($invoice['amount_to_pay'] ?? 0);
        $paid = (float) ($invoice['paid_total'] ?? 0);

        if ($paid > $due + self::TOLERANCE && $due > 0) {
            return 'overpaid';
        }
        if ($status === 'paid' || ($paid > 0 && $paid >= $due - self::TOLERANCE)) {
            return 'paid';
        }
        return $paid > 0 ? 'partially_paid' : 'unpaid';
    }

    /**
     * Platby faktury pro detail (vč. čísla/stavu daňového dokladu k platbě
     * a odkazu na bankovní výpis).
     *
     * @return list<array<string,mixed>>
     */
    public function listFor(int $invoiceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT p.*, (' . TakenOverPayment::isTaxDeclaredByOriginSql('p') . ') AS tax_declared_by_origin,
                    td.varsymbol AS tax_document_varsymbol, td.status AS tax_document_status,
                    bt.statement_id AS bank_statement_id, bt.counterparty_name AS bank_counterparty_name,
                    (SELECT cd.doc_number FROM cash_documents cd
                      WHERE cd.supplier_id = p.supplier_id AND cd.invoice_payment_id = p.id AND cd.status <> \'reversed\'
                      LIMIT 1) AS cash_document_number
               FROM invoice_payments p
          LEFT JOIN invoices td ON td.id = p.tax_document_invoice_id
          LEFT JOIN bank_transactions bt ON bt.id = p.bank_transaction_id
              WHERE p.invoice_id = ?
              ORDER BY p.paid_on, p.id'
        );
        $stmt->execute([$invoiceId]);
        return array_map([self::class, 'castPayment'], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * Bankovní operace přímo spárované s fakturou, nezávisle na účetní evidenci
     * invoice_payments. Typicky jde o historické faktury importované jako uhrazené
     * z iDokladu: bankovní matcher zná přesnou vazbu, ale zpětně nevytváří platbu.
     *
     * bank_transactions/bank_statements nemají supplier_id (tenancy se odvozuje z účtu
     * výpisu), takže kotvíme přes fakturu: JOIN na invoices.supplier_id drží dotaz
     * v tenantu i kdyby budoucí writer matched_invoice_id zapomněl scope ohlídat.
     *
     * @return list<array<string,mixed>>
     */
    public function listRelatedBankTransactions(int $invoiceId, int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT bt.id, bt.statement_id, bs.source AS statement_source,
                    bt.posted_at, bt.amount, bt.currency,
                    bt.variable_symbol, bt.constant_symbol, bt.specific_symbol,
                    bt.counterparty_account, bt.counterparty_bank, bt.counterparty_name,
                    bt.description, bt.bank_ref, bt.match_status
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id
               JOIN invoices i ON i.id = bt.matched_invoice_id AND i.supplier_id = ?
              WHERE bt.matched_invoice_id = ?
              ORDER BY bt.posted_at, bt.id'
        );
        $stmt->execute([$supplierId, $invoiceId]);

        return array_map(static function (array $row): array {
            $row['id'] = (int) $row['id'];
            $row['statement_id'] = (int) $row['statement_id'];
            $row['amount'] = (float) $row['amount'];
            return $row;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** @return array<string,mixed>|null */
    public function findPayment(int $paymentId): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT p.*, (' . TakenOverPayment::isTaxDeclaredByOriginSql('p') . ') AS tax_declared_by_origin
              FROM invoice_payments p WHERE p.id = ?');
        $stmt->execute([$paymentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::castPayment($row);
    }

    /**
     * Proč vydaný doklad platbu nepřijímá (hláška s cestou v UI), null = druh dokladu platby
     * přijímá (faktura, zálohová faktura). Stav dokladu a doklad k vyplacení posuzuje
     * {@see recordPayment()} zvlášť.
     *
     * Kladný opravný doklad (vrubopis, `credit_note` s kladnou částkou) je sice pohledávka,
     * ale platby se k němu záměrně neevidují: párování podle VS hledá jen faktury a zálohové
     * faktury, ruční označení úhrady ho odmítá ({@see markRefunded()}) a evidence plateb
     * dobropisů nese jen zápočty. Platba evidovaná jedinou cestou by se s ostatními rozešla
     * (stav, upomínky, saldo 311), proto se odmítne s vysvětlením.
     *
     * @param array<string,mixed> $invoice řádek dokladu (invoice_type, amount_to_pay, varsymbol)
     */
    public static function notPayableReason(array $invoice): ?string
    {
        $type = (string) ($invoice['invoice_type'] ?? '');
        if (in_array($type, self::PAYABLE_TYPES, true)) {
            return null;
        }
        $label = trim((string) ($invoice['varsymbol'] ?? ''));
        $label = $label !== '' ? $label : '#' . (int) ($invoice['id'] ?? 0);
        return match ($type) {
            'tax_document' => 'Doklad ' . $label . ' je daňový doklad k přijaté platbě a platbu nepřijímá: platba patří na zálohovou '
                . 'fakturu, ke které doklad vznikl. Spárujte pohyb se zálohovou fakturou.',
            'credit_note' => 'Doklad ' . $label . ' je opravný daňový doklad. Platby se evidují jen u faktur a zálohových faktur, '
                . 'kladný opravný doklad (vrubopis) proto spárovat nejde. Pohyb zaúčtujte bez párování (u pohybu Zaúčtovat…, '
                . 'protiúčet 311 a partner dokladu), nebo doplatek vyfakturujte běžnou fakturou a pohyb spárujte s ní.',
            default => 'Doklad ' . $label . ' platby nepřijímá, evidují se jen u faktur a zálohových faktur. Spárujte pohyb s fakturou, '
                . 'ke které doklad patří, nebo ho zaúčtujte bez párování (u pohybu Zaúčtovat…).',
        };
    }

    /**
     * Zaeviduje platbu (v měně faktury) a přepočítá paid_total + lifecycle status.
     *
     * Bankovní platba (`source = 'bank'`) se řídí jediným pravidlem pro všechny cesty
     * párování (automatické, ruční, sloučené, návrhy, iDoklad): na plně uhrazenou
     * fakturu ji nelze zaevidovat ({@see InvoiceAlreadySettledException}) a vyšší
     * částka se ořízne na zbývající dluh. Zbývající dluh se počítá pod zámkem faktury
     * ze součtu plateb, ne z uloženého stavu — faktura s platbou, která ztratila
     * vazbu na pohyb, může mít stav `issued` a přesto být zaplacená.
     *
     * `proforma_document_mode` přebije režim firmy ({@see ProformaPaymentDocuments::modes()})
     * pro doklad, který po úhradě zálohy vznikne. Volí ho jen serverový kód, který doklad
     * výslovně slibuje (zálohy z bankovních plateb vystavují vždy daňový doklad k platbě).
     *
     * @param array{variable_symbol?: ?string, bank_reference?: ?string, note?: ?string,
     *              source?: string, bank_transaction_id?: ?int, created_by?: ?int,
     *              proforma_document_mode?: ?string} $opts
     * @return array{payment_id: int, amount: float, became_paid: bool, remaining: float,
     *               final_draft_id: int|null, tax_document_id: int|null}
     * @throws InvoiceAlreadySettledException bankovní platba na plně uhrazenou fakturu
     * @throws \RuntimeException při validační chybě (zpráva pro UI)
     */
    public function recordPayment(int $invoiceId, float $amount, string $paidOn, array $opts = []): array
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $paidOn, $dm)
            || !checkdate((int) $dm[2], (int) $dm[3], (int) $dm[1])) {
            throw new \RuntimeException('Neplatné datum platby.');
        }
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new \RuntimeException('Částka platby musí být větší než 0.');
        }
        // DECIMAL(12,2) — bez kontroly by overflow shodil INSERT na PDOException (500).
        if ($amount > 9999999999.99) {
            throw new \RuntimeException('Částka platby je mimo rozsah.');
        }

        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'SELECT i.id, i.supplier_id, i.client_id, i.invoice_type, i.status, i.amount_to_pay, i.paid_total,
                    i.parent_invoice_id, i.varsymbol, cur.code AS currency
               FROM invoices i
               JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.id = ?'
        );
        $stmt->execute([$invoiceId]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($invoice === false) {
            throw new \RuntimeException('Faktura nenalezena.');
        }
        $notPayable = self::notPayableReason($invoice);
        if ($notPayable !== null) {
            throw new InvoiceNotPayableException($notPayable);
        }
        if (!in_array((string) $invoice['status'], self::PAYABLE_STATUSES, true)) {
            throw new \RuntimeException('Platby lze evidovat jen u vystaveného dokladu.');
        }
        // Přijatá platba by fakturu k vyplacení „uhradila" (paid_total >= záporný dluh).
        // Faktura se zálohou (přeplatek zálohy) zůstává, jak byla.
        if (RefundDocument::isRefundDocument($invoice) && (int) ($invoice['parent_invoice_id'] ?? 0) <= 0) {
            throw new \RuntimeException('Faktura k vyplacení nepřijímá platby. Vrácení peněz označte jako vyplacené.');
        }

        // Vlastní transakci odvolanou MariaDB (deadlock 1213, konflikt snapshotu 1020) jde
        // zopakovat celou, v transakci volajícího ji retrying() neopakuje.
        [$paymentId, $amount, $transition, $documents] = TransactionFailure::retrying(
            $pdo,
            fn (): array => $this->insertPaymentLocked($pdo, $invoiceId, $invoice, $amount, $paidOn, $opts),
        );

        if (GoPayPendingService::sessionFromReference($opts['bank_reference'] ?? null) !== null) {
            // Úhrada kartou přes GoPay se účtuje dnem platby (MD GoPay / D 311).
            // Úhrada je v tu chvíli už uložená; chyba účtování ji nesmí shodit —
            // zůstane vidět v GoPay jako čekající pohyb s chybou k doúčtování.
            // Odvolaná transakce (deadlock při souběžných úhradách) by pohyb nezaložila vůbec,
            // takže by v GoPay nebyl vidět ani s chybou; založení je idempotentní, proto se opakuje.
            try {
                TransactionFailure::retrying($pdo, fn (): ?int => $this->goPayPending->recordForPayment(
                    $paymentId,
                    isset($opts['created_by']) && (int) $opts['created_by'] > 0 ? (int) $opts['created_by'] : null,
                ));
            } catch (\Throwable $e) {
                error_log('GoPay čekající pohyb k úhradě #' . $paymentId . ' nevznikl: ' . $e->getMessage());
            }
        }

        $this->afterTransition($invoiceId, $transition);

        // Daňový doklad k úhradě splátky kalendáře rovnou platí, nečeká na vystavení, které
        // jinak spouští automatické zaúčtování. Chybu auto-post jen zaloguje.
        if (!empty($documents['tax_document_id'])) {
            $calendar = $pdo->prepare('SELECT calendar_id FROM invoices WHERE id = ?');
            $calendar->execute([(int) $documents['tax_document_id']]);
            if (!empty($calendar->fetchColumn())) {
                $this->container->get(\MyInvoice\Service\Accounting\DocumentAutoPoster::class)->maybeAutoPost(
                    (int) $invoice['supplier_id'],
                    'invoice',
                    (int) $documents['tax_document_id'],
                    isset($opts['created_by']) && (int) $opts['created_by'] > 0 ? (int) $opts['created_by'] : null,
                );
            }
        }

        return [
            'payment_id'  => $paymentId,
            'amount'      => $amount,
            'became_paid' => $transition['became_paid'],
            'remaining'   => $transition['remaining'],
            'final_draft_id' => $documents['final_draft_id'],
            'tax_document_id' => $documents['tax_document_id'],
        ];
    }

    /**
     * Zápis platby a přepočet faktury v jedné transakci (vlastní, nebo volajícího).
     *
     * Faktura se zamyká jako PRVNÍ krok: INSERT platby bere přes cizí klíč sdílený zámek
     * řádku faktury a přepočet paid_total pak výlučný. Dvě souběžné úhrady téže faktury,
     * které by obě nejdřív vložily platbu, by na sebe čekaly a skončily deadlockem.
     * Se zámkem předem druhá úhrada čeká ve frontě a nic přitom nedrží.
     *
     * @param array<string,mixed> $invoice
     * @param array<string,mixed> $opts
     * @return array{0: int, 1: float, 2: array{became_paid: bool, became_unpaid: bool, remaining: float, paid_total: float}, 3: array{final_draft_id: int|null, tax_document_id: int|null}}
     */
    private function insertPaymentLocked(PDO $pdo, int $invoiceId, array $invoice, float $amount, string $paidOn, array $opts): array
    {
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $locked = $pdo->prepare('SELECT status, other_item_id, amount_to_pay, paid_total FROM invoices WHERE id = ? FOR UPDATE');
            $locked->execute([$invoiceId]);
            $current = $locked->fetch(PDO::FETCH_ASSOC);
            if ($current === false || !in_array((string) $current['status'], self::PAYABLE_STATUSES, true)) {
                throw new \RuntimeException('Platby lze evidovat jen u vystaveného dokladu.');
            }
            // Úhrada faktury kryté ostatní pohledávkou patří pohledávce (migrace 2246); faktura
            // ji jen zrcadlí ({@see InvoiceOtherItemPayments}). Jiná platba by ji přeplatila.
            if ($current['other_item_id'] !== null) {
                throw new \RuntimeException('Faktura je navázaná na ostatní pohledávku. Úhradu spárujte s pohledávkou, faktura ji převezme.');
            }
            if (($opts['source'] ?? '') === 'mark_paid'
                && ($current['status'] === 'paid' || round((float) $current['amount_to_pay'] - (float) $current['paid_total'], 2) !== $amount)
            ) {
                throw new \RuntimeException('Mezitím se změnila zbývající částka k úhradě. Obnovte seznam faktur.');
            }
            if (($opts['source'] ?? '') === 'bank') {
                $amount = $this->settleableBankAmount($pdo, $invoiceId, $amount);
            }
            $ins = $pdo->prepare(
                'INSERT INTO invoice_payments
                   (supplier_id, invoice_id, paid_on, amount, currency,
                    variable_symbol, bank_reference, note, source, bank_transaction_id, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                (int) $invoice['supplier_id'],
                $invoiceId,
                $paidOn,
                $amount,
                (string) $invoice['currency'],
                self::trimOrNull($opts['variable_symbol'] ?? null, 20),
                self::trimOrNull($opts['bank_reference'] ?? null, 120),
                self::trimOrNull($opts['note'] ?? null, 255),
                in_array($opts['source'] ?? '', ['manual', 'mark_paid', 'bank', 'cash', 'settlement', 'credit_note'], true) ? $opts['source'] : 'manual',
                isset($opts['bank_transaction_id']) && (int) $opts['bank_transaction_id'] > 0
                    ? (int) $opts['bank_transaction_id'] : null,
                isset($opts['created_by']) && (int) $opts['created_by'] > 0 ? (int) $opts['created_by'] : null,
            ]);
            $paymentId = (int) $pdo->lastInsertId();

            if (($opts['source'] ?? '') === 'bank' && !empty($opts['bank_transaction_id'])) {
                $this->clientBankAccounts->captureForInvoiceTransaction(
                    $invoiceId,
                    (int) $opts['bank_transaction_id'],
                );
                // Banka nikdy nezakládá tržbu EET. Potvrzený QR příkaz téže faktury tahle
                // úhrada jen vypořádá, takže zůstane jedna úhrada i jeden záznam EET.
                $this->eetReconciliation->attachBankPayment(
                    (int) $invoice['supplier_id'],
                    $invoiceId,
                    $paymentId,
                    (int) $opts['bank_transaction_id'],
                    $amount,
                );
            }

            $transition = $this->recomputeLocked($pdo, $invoiceId);
            $documents = ProformaPaymentDocuments::afterPayment(
                $this->finalCreator,
                $this->taxDocCreator,
                $invoiceId,
                (string) $invoice['invoice_type'],
                $transition['became_paid'],
                $paymentId,
                isset($opts['created_by']) ? (int) $opts['created_by'] : 0,
                $paidOn,
                $pdo,
                self::proformaDocumentMode($opts),
            );

            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [$paymentId, $amount, $transition, $documents];
    }

    public function setSettledStatus(int $invoiceId, int $supplierId, ?string $paidOn, ?string $reason): void
    {
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            if ($paidOn === null) {
                $change = $pdo->prepare(
                    "UPDATE invoices SET status = IF(sent_at IS NOT NULL, 'sent', 'issued'), paid_at = NULL
                      WHERE supplier_id = ? AND id = ? AND status = 'paid'"
                );
                $change->execute([$supplierId, $invoiceId]);
                $event = InvoiceWebhookEvents::PAYMENT_REVERSED;
            } else {
                $change = $pdo->prepare(
                    "UPDATE invoices SET status = 'paid', paid_at = ?
                      WHERE supplier_id = ? AND id = ? AND status IN ('issued', 'sent', 'reminded')"
                );
                $change->execute([$paidOn, $supplierId, $invoiceId]);
                $event = InvoiceWebhookEvents::PAID;
            }
            if ($change->rowCount() === 1 && $reason !== null) {
                InvoiceWebhookEvents::publish($pdo, $invoiceId, $event, $reason);
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Stav uhrazenosti po opravě vystaveného dokladu, která fakturu vynulovala, nebo z nulové
     * udělala kladnou či zápornou. Na nulové není co platit (uhrazená ke dni vystavení),
     * jinak se znovu otevře. Doklady s platbou řídí {@see recomputeLocked()}.
     *
     * @param array<string,mixed> $before doklad před opravou
     * @param array<string,mixed> $after  týž doklad po uložení a přepočtu
     */
    public function syncZeroInvoice(array $before, array $after): void
    {
        $isZero = InvoiceAmountPolicy::isZeroInvoice($after);
        if ($isZero === InvoiceAmountPolicy::isZeroInvoice($before)
            || abs((float) ($after['paid_total'] ?? 0)) >= 0.005
            || (!$isZero && InvoiceAmountPolicy::shouldAutoMarkPaidOnIssue($after))) {
            return;
        }
        $this->setSettledStatus((int) $after['id'], (int) $after['supplier_id'], $isZero ? (string) $after['issue_date'] : null, null);
    }

    /** @deprecated Použij {@see markRefunded()}; zůstává kvůli volajícím z doby jen dobropisů. */
    public function markCreditNoteRefunded(int $invoiceId, int $supplierId, string $paidOn): bool
    {
        return $this->markRefunded($invoiceId, $supplierId, $paidOn);
    }

    /**
     * Vrácení peněz k dokladu k vyplacení ({@see RefundDocument}): dobropis, nebo faktura
     * se zápornou částkou k úhradě. Vratka se neeviduje v invoice_payments, jen stavem.
     * Dobropis s nulovou částkou projde jako dosud.
     */
    public function markRefunded(int $invoiceId, int $supplierId, string $paidOn): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $paidOn, $dm)
            || !checkdate((int) $dm[2], (int) $dm[3], (int) $dm[1])) {
            throw new \RuntimeException('Neplatné datum vrácení peněz.');
        }

        $pdo = $this->db->pdo();
        $update = $pdo->prepare(
            "UPDATE invoices
                SET status = 'paid', paid_at = COALESCE(paid_at, ?)
              WHERE id = ? AND supplier_id = ?
                AND ((invoice_type = 'credit_note' AND amount_to_pay <= 0)
                     OR (invoice_type = 'invoice' AND amount_to_pay < 0))
                AND status IN ('issued', 'sent', 'reminded', 'paid')"
        );
        $update->execute([$paidOn, $invoiceId, $supplierId]);
        if ($update->rowCount() === 0) {
            $check = $pdo->prepare(
                'SELECT invoice_type, status, amount_to_pay, paid_at
                   FROM invoices WHERE id = ? AND supplier_id = ?'
            );
            $check->execute([$invoiceId, $supplierId]);
            $invoice = $check->fetch(PDO::FETCH_ASSOC);
            if ($invoice === false) {
                throw new \RuntimeException('Dobropis nenalezen.');
            }
            if ((string) $invoice['invoice_type'] === 'invoice') {
                if (!RefundDocument::isRefundDocument($invoice)) {
                    throw new \RuntimeException('Faktura nemá částku k vrácení.');
                }
            } elseif ((string) $invoice['invoice_type'] !== 'credit_note') {
                throw new \RuntimeException('Doklad není dobropis.');
            }
            if ((float) $invoice['amount_to_pay'] > 0) {
                throw new \RuntimeException('Dobropis má neplatnou kladnou částku k úhradě.');
            }
            if ((string) $invoice['status'] === 'paid' && $invoice['paid_at'] !== null) {
                return false;
            }
            throw new \RuntimeException('Vrácení peněz lze evidovat jen u vystaveného dobropisu.');
        }

        $this->pdf->invalidate($invoiceId, 'invalidate_mark_paid');
        if (!$pdo->inTransaction()) {
            $this->stats->recomputeAfterCommit($invoiceId);
        }
        return true;
    }

    /**
     * Rekonciliace: naváže JIŽ EXISTUJÍCÍ platbu zaplacené faktury na bankovní
     * transakci (sloučená úhrada zaplacených faktur). Použití: faktura už byla
     * označená jako zaplacená (ručně/legacy/import) bez vazby na konkrétní platbu
     * z výpisu, a uživatel teď páruje příchozí bankovní transakci k téhle faktuře.
     *
     * NEMĚNÍ paid_total ani stav faktury (jen doplní bank_transaction_id k existující
     * platbě) — proto žádné dvojí zdanění/přeplacení. Vyžaduje PRÁVĚ JEDNU dosud
     * nenavázanou platbu, kterou lze navázat ({@see bankReconcilableSql()}: zápočet ani
     * pokladna bankou podruhé neodúčtují 311); 0 = faktura už je spárovaná
     * s jinou transakcí, >1 = nejednoznačné (rekonciliaci proveď ručně). Tím je
     * zaručeno, že nikdy neporušíme UNIQUE(bank_transaction_id, invoice_id). Doklad převzatý
     * z Money S3, jehož úhradu nese jen výplň bez dokladu úhrady, dostane bankovní platbu
     * místo výplně ({@see replaceMoneyS3Filler()}).
     *
     * Musí běžet uvnitř transakce volajícího (faktura by měla být zamčená FOR UPDATE).
     *
     * @param array{variable_symbol?: ?string, bank_reference?: ?string} $opts
     * @return array{payment_id: int, amount: float}
     */
    public function reconcileToBankTransaction(int $invoiceId, int $txId, array $opts = []): array
    {
        $pdo = $this->db->pdo();
        $sel = $pdo->prepare(
            'SELECT p.id, p.amount FROM invoice_payments p
              WHERE p.invoice_id = ? AND ' . self::bankReconcilableSql('p') . '
           ORDER BY p.id'
        );
        $sel->execute([$invoiceId]);
        $rows = $sel->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (count($rows) === 0 && ($replaced = $this->replaceMoneyS3Filler($pdo, $invoiceId, $txId, $opts)) !== null) {
            return $replaced;
        }
        if (count($rows) === 0) {
            throw new \RuntimeException(
                'Faktura nemá nenavázanou platbu k rekonciliaci (je už spárovaná s jinou transakcí, nebo uhrazená zápočtem či pokladnou).'
            );
        }
        if (count($rows) > 1) {
            throw new \RuntimeException(
                'Faktura má více nenavázaných plateb — rekonciliaci proveď ručně v detailu faktury.'
            );
        }
        $paymentId = (int) $rows[0]['id'];
        $pdo->prepare(
            'UPDATE invoice_payments
                SET bank_transaction_id = ?,
                    variable_symbol = COALESCE(variable_symbol, ?),
                    bank_reference  = COALESCE(bank_reference, ?)
              WHERE id = ? AND bank_transaction_id IS NULL'
        )->execute([
            $txId,
            self::trimOrNull($opts['variable_symbol'] ?? null, 20),
            self::trimOrNull($opts['bank_reference'] ?? null, 120),
            $paymentId,
        ]);
        $this->clientBankAccounts->captureForInvoiceTransaction($invoiceId, $txId);

        return ['payment_id' => $paymentId, 'amount' => round((float) $rows[0]['amount'], 2)];
    }

    /**
     * Bankovní pohyb za úhradu, kterou převod z Money S3 nesl jen výplní bez dokladu úhrady
     * ({@see TakenOverPayment::isMoneyS3Filler()}): pohyb se zaeviduje jako bankovní platba
     * převzatá z Money (poznámka převodu s odkazem na výplň, vazba výplně na DDKP) a výplň se
     * o její částku zmenší (nebo zruší). Uhrazená částka i stav dokladu se nemění.
     * Částka je menší z výplně a pohybu (pohyb v jiné měně než doklad se bere celou výplní).
     *
     * @param array{variable_symbol?: ?string, bank_reference?: ?string} $opts
     * @return array{payment_id: int, amount: float}|null null = doklad výplň nemá
     */
    private function replaceMoneyS3Filler(PDO $pdo, int $invoiceId, int $txId, array $opts): ?array
    {
        $filler = $pdo->prepare('SELECT p.id, p.supplier_id, p.amount, p.currency, p.note, p.tax_document_invoice_id FROM invoice_payments p
              WHERE p.invoice_id = ? AND ' . TakenOverPayment::moneyS3FillerSql('p') . ' ORDER BY p.id LIMIT 1 FOR UPDATE');
        $filler->execute([$invoiceId]);
        $f = $filler->fetch(PDO::FETCH_ASSOC);
        if ($f === false) {
            return null;
        }
        $tx = $pdo->prepare('SELECT t.amount, t.currency, t.bank_ref, DATE(t.posted_at) AS posted_on FROM bank_transactions t WHERE t.id = ?');
        $tx->execute([$txId]);
        $t = $tx->fetch(PDO::FETCH_ASSOC);
        if ($t === false) {
            return null;
        }
        $fillerAmount = round((float) $f['amount'], 2);
        $amount = strtoupper((string) ($t['currency'] ?? '')) === strtoupper((string) $f['currency'])
            ? round(min($fillerAmount, abs((float) $t['amount'])), 2)
            : $fillerAmount;
        $whole = $fillerAmount - $amount < 0.01;
        // Platba nese touž úhradu z Money jako výplň: poznámku převodu (zůstává převzatou
        // platbou Money, predikát zdanění ji pozná) s odkazem na nahrazenou výplň a u celé
        // náhrady i vazbu výplně na DDKP. Bez toho by k úplatě zdaněné DDKP z Money šel
        // vystavit druhý DDKP.
        $paymentNo = trim((string) ($t['bank_ref'] ?? '')) !== '' ? trim((string) $t['bank_ref']) : '#' . $txId;
        $note = mb_substr(IssuedPaymentRecorder::note('bank', $paymentNo) . ' – nahrazuje: ' . (string) $f['note'], 0, 255);
        if ($whole && $f['tax_document_invoice_id'] !== null) {
            // Vazba na DDKP je jedinečná: výplň ji uvolní dřív, než ji převezme platba.
            $pdo->prepare('UPDATE invoice_payments SET tax_document_invoice_id = NULL WHERE id = ?')->execute([(int) $f['id']]);
        }
        $pdo->prepare('INSERT INTO invoice_payments (supplier_id, invoice_id, paid_on, amount, currency, variable_symbol, bank_reference, note, source, bank_transaction_id, tax_document_invoice_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, "bank", ?, ?)')
            ->execute([(int) $f['supplier_id'], $invoiceId, (string) $t['posted_on'], number_format($amount, 2, '.', ''), (string) $f['currency'],
                self::trimOrNull($opts['variable_symbol'] ?? null, 20), self::trimOrNull($opts['bank_reference'] ?? null, 120), $note, $txId,
                $whole ? $f['tax_document_invoice_id'] : null]);
        $paymentId = (int) $pdo->lastInsertId();
        if ($whole) {
            $pdo->prepare('DELETE FROM invoice_payments WHERE id = ?')->execute([(int) $f['id']]);
        } else {
            $pdo->prepare('UPDATE invoice_payments SET amount = ? WHERE id = ?')->execute([number_format($fillerAmount - $amount, 2, '.', ''), (int) $f['id']]);
        }
        $this->clientBankAccounts->captureForInvoiceTransaction($invoiceId, $txId);
        return ['payment_id' => $paymentId, 'amount' => $amount];
    }

    /**
     * Smaže platbu a přepočítá paid_total + status (může revertovat 'paid').
     *
     * Guardy (vynechatelné přes $skipBankGuard pro bank-unmatch flow, který maže
     * platbu navázané transakce záměrně):
     *   - platba s bankovní vazbou → mazat přes „Zrušit spárování" v detailu výpisu
     *   - platba s vystaveným daňovým dokladem → nejdřív smazat/stornovat doklad
     *   - platba ze zaúčtovaného pokladního dokladu → storno dokladu v Pokladně
     *     (to smaže i platbu; doklad ji před smazáním odpojí)
     *   - GoPay úhrada potvrzená vyúčtováním → nejdřív smazat vyúčtování; zápis
     *     čekající GoPay úhrady se maže s ní ({@see GoPayPendingService::releaseForPayment()})
     *
     * @return array{became_unpaid: bool, remaining: float}
     */
    public function deletePayment(int $paymentId, bool $skipBankGuard = false, bool $allowMoneyS3Filler = false): array
    {
        $payment = $this->findPayment($paymentId);
        if ($payment === null) {
            throw new \RuntimeException('Platba nenalezena.');
        }
        if (!$skipBankGuard && $payment['bank_transaction_id'] !== null) {
            throw new \RuntimeException(
                'Platba je navázaná na bankovní transakci. Zruš spárování v detailu výpisu.'
            );
        }
        if ($payment['source'] === InvoiceOtherItemPayments::SOURCE) {
            throw new \RuntimeException(
                'Platba je úhradou navázané ostatní pohledávky. Odpojte úhradu v detailu pohledávky, nebo fakturu od pohledávky odpojte.'
            );
        }
        if (TakenOverPayment::isProtected($payment) && !($allowMoneyS3Filler && TakenOverPayment::isMoneyS3Filler($payment))) {
            throw new TakenOverPaymentException(TakenOverPayment::protectedMessage($payment));
        }
        if ($payment['tax_document_invoice_id'] !== null) {
            $pdo = $this->db->pdo();
            $td = $pdo->prepare("SELECT status FROM invoices WHERE id = ?");
            $td->execute([(int) $payment['tax_document_invoice_id']]);
            $tdStatus = $td->fetchColumn();
            if ($tdStatus !== false && $tdStatus !== 'cancelled') {
                throw new \RuntimeException(
                    'K platbě je vystavený daňový doklad. Nejdřív ho smaž (koncept) nebo stornuj.'
                );
            }
        }

        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            // Pojistka EET až pod zámkem faktury: souběžný platební příkaz zakládá tržbu
            // se zámkem téže faktury, takže kontrola před transakcí by ji nemusela vidět.
            $pdo->prepare('SELECT id FROM invoices WHERE id = ? FOR UPDATE')->execute([(int) $payment['invoice_id']]);
            $this->assertNoCashDocument('p.id = ?', [$paymentId]);
            $this->assertNoEetRecord('a.invoice_payment_id = ?', [$paymentId]);
            $this->goPayPending->releaseForPayment($paymentId);
            $this->eetReconciliation->releaseInvoicePayment((int) $payment['supplier_id'], $paymentId);
            self::releaseCreditNotes($pdo, 'p.id = ?', [$paymentId]);
            $pdo->prepare('DELETE FROM invoice_payments WHERE id = ?')->execute([$paymentId]);
            $transition = $this->recomputeLocked($pdo, (int) $payment['invoice_id']);
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->afterTransition((int) $payment['invoice_id'], $transition);

        return [
            'became_unpaid' => $transition['became_unpaid'],
            'remaining'     => $transition['remaining'],
        ];
    }

    /**
     * Smaže VŠECHNY platby faktury (unmark-paid flow). Guardy (bankovní vazby,
     * daňové doklady) ověřuje volající. Vrací počet smazaných plateb.
     *
     * Zůstává zrcadlo úhrad ostatní pohledávky (peníze patří pohledávce, ne faktuře)
     * a platba převzatá bez protějšku v MyÚčtu ({@see TakenOverPayment::isProtected()}).
     */
    public function deleteAllForInvoice(int $invoiceId, bool $allowMoneyS3Filler = false): int
    {
        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $pdo->prepare('SELECT id FROM invoices WHERE id = ? FOR UPDATE')->execute([$invoiceId]);
            $deletable = 'p.source <> ? AND NOT ' . TakenOverPayment::isProtectedSql('p', $allowMoneyS3Filler);
            $this->assertNoCashDocument("p.invoice_id = ? AND {$deletable}", [$invoiceId, InvoiceOtherItemPayments::SOURCE]);
            $this->assertNoEetRecord('a.invoice_payment_id IN (SELECT p.id FROM invoice_payments p WHERE p.invoice_id = ?)', [$invoiceId]);
            $this->goPayPending->releaseForInvoice($invoiceId);
            $payments = $pdo->prepare("SELECT p.id, p.supplier_id FROM invoice_payments p WHERE p.invoice_id = ? AND {$deletable}");
            $payments->execute([$invoiceId, InvoiceOtherItemPayments::SOURCE]);
            foreach ($payments->fetchAll(PDO::FETCH_ASSOC) ?: [] as $p) {
                $this->eetReconciliation->releaseInvoicePayment((int) $p['supplier_id'], (int) $p['id']);
            }
            self::releaseCreditNotes($pdo, 'p.invoice_id = ?', [$invoiceId]);
            $del = $pdo->prepare("DELETE p FROM invoice_payments p WHERE p.invoice_id = ? AND {$deletable}");
            $del->execute([$invoiceId, InvoiceOtherItemPayments::SOURCE]);
            $count = $del->rowCount();
            $transition = $this->recomputeLocked($pdo, $invoiceId);
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->afterTransition($invoiceId, $transition);
        return $count;
    }

    /**
     * Odpojí/smaže platby navázané na bankovní transakci (unmatch flow). No-op pokud
     * žádná neexistuje (legacy match z dob před evidencí plateb). U sloučené úhrady
     * (jedna platba → více faktur, migrace 0119) je plateb víc.
     *
     * Dva režimy podle původu platby:
     *   - `source = 'bank'` → platbu vytvořilo párování této transakce → SMAZAT
     *     (přepočte paid_total, může revertovat 'paid');
     *   - jiný source (legacy/manual/mark_paid) → platba existovala už PŘED párováním
     *     (rekonciliace zaplacené faktury, viz reconcileToBankTransaction) → jen ODPOJIT
     *     (vynulovat bank_transaction_id), platbu i paid_total ponechat. Jinak by unmatch
     *     smazal reálnou předchozí úhradu a fakturu nesprávně vrátil na nezaplacenou.
     *
     * @return bool true pokud aspoň jedna platba existovala
     */
    public function deleteForBankTransaction(int $bankTransactionId): bool
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'SELECT id, source FROM invoice_payments WHERE bank_transaction_id = ? ORDER BY id'
        );
        $stmt->execute([$bankTransactionId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (!$rows) {
            return false;
        }
        foreach ($rows as $r) {
            if ((string) $r['source'] === 'bank') {
                $this->deletePayment((int) $r['id'], skipBankGuard: true);
            } else {
                // Rekonciliovaná dříve existující platba → jen odpojit (paid_total beze změny).
                $pdo->prepare('UPDATE invoice_payments SET bank_transaction_id = NULL WHERE id = ?')
                    ->execute([(int) $r['id']]);
            }
        }
        return true;
    }

    /**
     * Přepočítá paid_total a stav faktury z evidovaných plateb. Pro cesty, které
     * stav faktury měnily mimo evidenci plateb (zrušení párování z doby před
     * evidencí), ať o stavu rozhoduje totéž pravidlo jako po každé platbě.
     *
     * Volající s vlastním obnovením PDF/statistik po commitu vypne refreshOutputs.
     *
     * @return array{became_paid: bool, became_unpaid: bool, remaining: float, paid_total: float}
     */
    public function recompute(int $invoiceId, bool $refreshOutputs = true): array
    {
        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $transition = $this->recomputeLocked($pdo, $invoiceId);
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        if ($refreshOutputs) {
            $this->afterTransition($invoiceId, $transition);
        }
        return $transition;
    }

    /**
     * Částka bankovní platby, kterou lze na fakturu zaevidovat. Volat UVNITŘ transakce.
     *
     * Zamkne fakturu a zbývající dluh spočítá ze součtu plateb. Plně uhrazená faktura
     * → výjimka; vyšší částka → oříznutí na zbývající dluh (drobný přeplatek do
     * tolerance párování i přeplatek z ručního párování zůstává mimo saldo faktury
     * a bankovní zápis ho vyrovná zaokrouhlením, nebo skončí v návrhu ke kontrole).
     */
    private function settleableBankAmount(PDO $pdo, int $invoiceId, float $amount): float
    {
        $lock = $pdo->prepare('SELECT amount_to_pay FROM invoices WHERE id = ? FOR UPDATE');
        $lock->execute([$invoiceId]);
        $due = (float) $lock->fetchColumn();

        $paid = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM invoice_payments WHERE invoice_id = ?');
        $paid->execute([$invoiceId]);
        $remaining = round($due - (float) $paid->fetchColumn(), 2);

        // Odběratel zaplatil původní částku i přes zápočet dobropisu (typicky platba
        // odešla dřív, než dobropis dostal). Zápočet tím padá: platba se zaeviduje celá
        // a dobropis se vrací do stavu k vrácení penězi. Bez toho by se platba ořízla na
        // zbytek po zápočtu a bankovní zápis skončil v allocation_mismatch.
        if ($amount > $remaining + self::TOLERANCE) {
            $offsets = $pdo->prepare(
                "SELECT COALESCE(SUM(amount), 0) FROM invoice_payments WHERE invoice_id = ? AND source = 'credit_note'"
            );
            $offsets->execute([$invoiceId]);
            $offsetTotal = round((float) $offsets->fetchColumn(), 2);
            if ($offsetTotal > 0 && $amount >= $remaining + $offsetTotal - self::TOLERANCE) {
                self::releaseCreditNotes($pdo, "p.invoice_id = ? AND p.source = 'credit_note'", [$invoiceId]);
                $pdo->prepare("DELETE FROM invoice_payments WHERE invoice_id = ? AND source = 'credit_note'")
                    ->execute([$invoiceId]);
                $remaining = round($remaining + $offsetTotal, 2);
            }
        }

        if ($remaining <= self::TOLERANCE) {
            throw new InvoiceAlreadySettledException($invoiceId, $remaining);
        }
        return min($amount, $remaining);
    }

    /**
     * Přepočet paid_total + lifecycle transition. Volat UVNITŘ transakce.
     *
     * @return array{became_paid: bool, became_unpaid: bool, remaining: float, paid_total: float}
     */
    public static function recomputeLocked(PDO $pdo, int $invoiceId): array
    {
        $pdo->prepare(
            'UPDATE invoices i
                SET i.paid_total = (SELECT COALESCE(SUM(p.amount), 0)
                                      FROM invoice_payments p WHERE p.invoice_id = i.id)
              WHERE i.id = ?'
        )->execute([$invoiceId]);

        $stmt = $pdo->prepare(
            'SELECT status, amount_to_pay, paid_total, sent_at, invoice_type, parent_invoice_id FROM invoices WHERE id = ?'
        );
        $stmt->execute([$invoiceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new \RuntimeException('Faktura nenalezena.');
        }

        $due       = (float) $row['amount_to_pay'];
        $paidTotal = (float) $row['paid_total'];
        $remaining = round($due - $paidTotal, 2);
        // Doklad k vyplacení (přeplatek vyúčtování, dobropis) přijatou platbou uhrazený být nemůže:
        // přijaté peníze dluh vůči odběrateli jen zvětší ({@see RefundDocument}).
        $covered   = $paidTotal > 0 && $paidTotal >= $due - self::TOLERANCE && !RefundDocument::isRefundDocument($row);

        $becamePaid = false;
        $becameUnpaid = false;

        if ($covered && in_array((string) $row['status'], ['issued', 'sent', 'reminded'], true)) {
            // paid_at = datum poslední evidované platby (ne dnešek) — DUZP/cash-flow přesnost.
            $pdo->prepare(
                'UPDATE invoices
                    SET status = "paid",
                        paid_at = (SELECT MAX(p.paid_on) FROM invoice_payments p WHERE p.invoice_id = invoices.id)
                  WHERE id = ?'
            )->execute([$invoiceId]);
            $becamePaid = true;
            if ($due > 0) {
                InvoiceWebhookEvents::publish($pdo, $invoiceId, InvoiceWebhookEvents::PAID, InvoiceWebhookEvents::PAYMENT);
            }
        } elseif (!$covered && (string) $row['status'] === 'paid' && $due > 0) {
            // Revert jen u dokladů s reálnou částkou k úhradě — finální doklady kryté
            // zálohou (amount_to_pay <= 0, auto-paid při vystavení) se nerevertují.
            $pdo->prepare(
                "UPDATE invoices
                    SET status  = IF(sent_at IS NOT NULL, 'sent', 'issued'),
                        paid_at = NULL
                  WHERE id = ? AND status = 'paid'"
            )->execute([$invoiceId]);
            $becameUnpaid = true;
            InvoiceWebhookEvents::publish($pdo, $invoiceId, InvoiceWebhookEvents::PAYMENT_REVERSED, InvoiceWebhookEvents::PAYMENT);
        }
        CalendarInstalmentService::syncCalendarStatus($pdo, $invoiceId);

        return [
            'became_paid'   => $becamePaid,
            'became_unpaid' => $becameUnpaid,
            'remaining'     => $remaining,
            'paid_total'    => $paidTotal,
        ];
    }

    /**
     * Side-effecty po commitu: PDF cache (UHRAZENO stamp / QR) + dashboard stats.
     *
     * Ve vlastní transakci je platba v tu chvíli už uložená, takže chyba úklidu cache
     * nesmí změnit výsledek: volající by ji ohlásil jako odmítnutou platbu a klient API
     * by ji poslal znovu (duplicitní úhrada). V transakci volajícího se nic nepolyká.
     */
    private function afterTransition(int $invoiceId, array $transition): void
    {
        $committed = !$this->db->pdo()->inTransaction();
        try {
            if ($transition['became_paid']) {
                $this->pdf->invalidate($invoiceId, 'invalidate_mark_paid');
            } elseif ($transition['became_unpaid']) {
                $this->pdf->invalidate($invoiceId, 'invalidate_unmark_paid');
            } else {
                // I bez status flipu se mění obsah PDF — řádek „Uhrazeno / Zbývá uhradit"
                // a QR na zbývající částku. Cached PDF by jinak chtělo starou částku.
                $this->pdf->invalidate($invoiceId, 'invalidate_payment_change');
            }
        } catch (\Throwable $e) {
            if (!$committed) {
                throw $e;
            }
            error_log('Invalidace PDF faktury #' . $invoiceId . ' po změně plateb selhala: ' . $e->getMessage());
        }
        // Pohledávkové agregace (po splatnosti, aging) pracují s amount_to_pay - paid_total,
        // takže přepočet je vhodný i bez změny lifecycle statusu. StatsRecomputer si ale
        // otevírá VLASTNÍ transakci — uvnitř transakce volajícího (StatementMatcher,
        // bank unmatch) by spadl na „already an active transaction". Vnořené volání
        // recompute přeskočí (shodné s dosavadním chováním bankovního párování;
        // cache se dopočte při nejbližší přímé akci / cronu).
        if ($committed) {
            $this->stats->recomputeAfterCommit($invoiceId);
        }
    }

    /**
     * Platbu ze zaúčtovaného pokladního dokladu ruší jen storno (nebo smazání) dokladu
     * v Pokladně. Smazáním samotné platby by doklad zůstal v pokladně i pokladní knize
     * a odkazoval na neexistující platbu. Pokladní doklad ji před smazáním odpojí.
     *
     * @param list<int|string> $params
     */
    private function assertNoCashDocument(string $paymentWhere, array $params): void
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT cd.doc_number
               FROM invoice_payments p
               JOIN cash_documents cd ON cd.supplier_id = p.supplier_id AND cd.invoice_payment_id = p.id
              WHERE {$paymentWhere} AND cd.status <> 'reversed'
              LIMIT 1"
        );
        $stmt->execute($params);
        $docNumber = $stmt->fetchColumn();
        if ($docNumber !== false) {
            throw new \RuntimeException(
                'Platba je z pokladního dokladu ' . $docNumber . '. Zrušte ji stornem dokladu v Pokladně, storno smaže i platbu.'
            );
        }
    }

    /**
     * Úhrada, kterou platební příkaz EET zachytil jako evidovanou tržbu, se fyzicky
     * nemaže: evidence je neměnná a smazáním by zmizela vazba tržby na doklad.
     * Vrácení peněz nebo neprovedenou platbu řeší oprava EET (záporná tržba).
     * Alokace s bankovním pohybem je jen důkaz o připsání, ne zachycení tržby,
     * takže zrušení bankovního spárování neblokuje.
     *
     * Tržba, kterou opravy EET už celou vynulovaly (storno pokladního dokladu, oprava
     * duplicity), úhradu nedrží: evidence sedí s penězi i bez ní.
     *
     * @param list<int> $params
     */
    private function assertNoEetRecord(string $allocationWhere, array $params): void
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT r.sequence_number
               FROM payment_event_allocations a
               JOIN eet_records r ON r.payment_event_id = a.payment_event_id AND r.supplier_id = a.supplier_id
                                 AND r.kind = 'sale'
              WHERE {$allocationWhere} AND a.bank_transaction_id IS NULL
                AND r.total_amount + COALESCE((SELECT SUM(c.total_amount) FROM eet_records c
                                                WHERE c.supplier_id = r.supplier_id AND c.corrects_record_id = r.id
                                                  AND c.kind = 'correction'), 0) > 0
              LIMIT 1"
        );
        $stmt->execute($params);
        $sequence = $stmt->fetchColumn();
        if ($sequence !== false) {
            throw new \MyInvoice\Service\Eet\EetHistoryExistsException(
                'Úhrada má evidenci EET (tržba ' . $sequence . '). Nelze ji smazat, použijte opravu EET.'
            );
        }
    }

    /**
     * Mazaná platba ze zápočtu dobropisu ({@see CreditNoteOffsetService}) vrací dobropis
     * do vystaveného stavu; řádek zápočtu po ní zmizí kaskádou (migrace 1988). Platí pro
     * každou cestu mazání, ať se zápočet ruší z dobropisu, z faktury nebo „Zrušit úhradu".
     *
     * @param list<int> $params
     */
    private static function releaseCreditNotes(PDO $pdo, string $paymentWhere, array $params): void
    {
        $pdo->prepare(
            "UPDATE invoices cn
               JOIN credit_note_offsets o ON o.credit_note_id = cn.id AND o.doc_type = 'invoice'
                                         AND o.supplier_id = cn.supplier_id
               JOIN invoice_payments p ON p.id = o.invoice_payment_id AND p.supplier_id = cn.supplier_id
                SET cn.status = IF(cn.sent_at IS NOT NULL, 'sent', 'issued'), cn.paid_at = NULL
              WHERE {$paymentWhere} AND cn.status = 'paid'"
        )->execute($params);
    }

    /** @return array<string,mixed> */
    private static function castPayment(array $row): array
    {
        $row['id']          = (int) $row['id'];
        $row['supplier_id'] = (int) $row['supplier_id'];
        $row['invoice_id']  = (int) $row['invoice_id'];
        $row['amount']      = (float) $row['amount'];
        $row['bank_transaction_id']     = $row['bank_transaction_id'] !== null ? (int) $row['bank_transaction_id'] : null;
        $row['tax_document_invoice_id'] = $row['tax_document_invoice_id'] !== null ? (int) $row['tax_document_invoice_id'] : null;
        $row['created_by']  = $row['created_by'] !== null ? (int) $row['created_by'] : null;
        if (array_key_exists('bank_statement_id', $row)) {
            $row['bank_statement_id'] = $row['bank_statement_id'] !== null ? (int) $row['bank_statement_id'] : null;
        }
        $row['taken_over'] = TakenOverPayment::isTakenOver($row);
        $row['taken_over_locked'] = TakenOverPayment::isProtected($row);
        $row['prior_year'] = TakenOverPayment::isPriorYear($row);
        // Doložení zdanění potřebuje data (DDKP, podané období): počítá ho SQL výběru platby.
        $row['tax_declared_by_origin'] = (bool) ($row['tax_declared_by_origin'] ?? false);
        $row['money_s3_filler'] = TakenOverPayment::isMoneyS3Filler($row);
        return $row;
    }

    /** @param array<string,mixed> $opts */
    private static function proformaDocumentMode(array $opts): ?string
    {
        $mode = $opts['proforma_document_mode'] ?? null;
        return is_string($mode) && in_array($mode, ProformaPaymentDocuments::modes(), true) ? $mode : null;
    }

    private static function trimOrNull(mixed $value, int $maxLen): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        return mb_substr($value, 0, $maxLen);
    }
}
