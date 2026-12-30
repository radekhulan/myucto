<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\Accounting\FxSettlementPosting;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Service\PurchaseInvoice\AdvanceCoveredPaidStatus;
use MyInvoice\Service\Stats\StatsRecomputer;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use PDO;

/**
 * Zápočet dobropisu proti opravované faktuře (issue #140, migrace 1988).
 *
 * Dobropis navázaný na fakturu sníží její „Zbývá uhradit" o svou plnou výši. Odběratel
 * (resp. my dodavateli) pak platí jen rozdíl a úhradu jde spárovat s bankou.
 *
 *   - vydaná strana: platba na faktuře se zdrojem `credit_note` (paid_total, párování banky
 *     i upomínky pracují se zbytkem), dobropis přejde na `paid`;
 *   - přijatá strana: řádek zápočtu čte {@see PurchaseSettledExpr}, dobropis přejde na
 *     `paid` a faktura také, když ji zápočet s dřívějšími úhradami pokryje celou.
 *
 * Zápočet se dělá jen v PLNÉ výši dobropisu a jen tehdy, když ho zbytek faktury pokryje.
 * Dobropis k už zaplacené faktuře se vrací penězi, nebo se v podvojném účetnictví podle
 * dohody o zápočtu započte proti JINÉ otevřené faktuře téhož partnera (cílová faktura,
 * `credit_note_offsets.invoice_id`) k datu účinnosti dohody (`offset_on`). Vazba dobropisu
 * na opravovanou fakturu zůstává beze změny, mění se jen to, co dobropis vyrovná. V PÚ
 * se ani tak nic neúčtuje: dobropis i cílová faktura visí na saldokontu téhož partnera
 * (311/321), takže stačí je spárovat; saldokonto i kontrola uzávěrky vedou skupinu přes
 * cíl zápočtu. Daňová evidence takový zápočet odmítá: tam jde o nepeněžní úhradu jiné
 * faktury, kterou peněžní deník zatím neumí.
 *
 * Peněžní deník zápočet nezná: dobropis jen snižuje tutéž pohledávku, žádné peníze ani
 * jiná pohledávka se nevyrovnávají. Příjem/výdaj vzniká až úhradou zbytku. DPH se
 * nemění, dobropis je v evidenci DPH sám za sebe. V podvojném účetnictví tato vazba
 * eviduje úhradu a její rozsah. Účetní zápisy nesou vlastní předpisy faktury a dobropisu.
 */
final class CreditNoteOffsetService
{
    public const TOLERANCE = 0.05;

    public function __construct(
        private readonly Connection $db,
        private readonly InvoicePaymentService $payments,
        private readonly PurchaseInvoiceRepository $purchases,
        private readonly InvoicePdfRenderer $pdf,
        private readonly StatsRecomputer $stats,
        private readonly DocumentLockService $locks,
        private readonly FxSettlementPosting $settlementPosting,
    ) {}

    /**
     * Zápočty, kterých se doklad účastní (jako dobropis i jako faktura), a u dobropisu
     * bez zápočtu důvod, proč ho (ne)lze započíst s opravovanou fakturou. V podvojném
     * účetnictví navíc otevřené faktury téhož partnera, proti kterým jde dobropis
     * započíst podle dohody o zápočtu (`targets`, `can_choose_target`).
     *
     * @return array{offsets: list<array<string,mixed>>, can_offset: bool, reason: ?string,
     *               can_choose_target: bool, targets: list<array<string,mixed>>,
     *               amount: ?float, default_offset_on: ?string, default_target_id: ?int}
     */
    public function forDocument(int $supplierId, string $docType, int $docId): array
    {
        $docType = self::docType($docType);
        $table = $docType === 'invoice' ? 'invoices' : 'purchase_invoices';
        $number = $docType === 'invoice' ? 'varsymbol' : 'vendor_invoice_number';
        $stmt = $this->db->pdo()->prepare(
            "SELECT o.id, o.doc_type, o.invoice_id, o.credit_note_id, o.amount, o.offset_on,
                    inv.{$number} AS invoice_number, cn.{$number} AS credit_note_number
               FROM credit_note_offsets o
               LEFT JOIN {$table} inv ON inv.id = o.invoice_id AND inv.supplier_id = o.supplier_id
               LEFT JOIN {$table} cn  ON cn.id = o.credit_note_id AND cn.supplier_id = o.supplier_id
              WHERE o.supplier_id = ? AND o.doc_type = ? AND (o.invoice_id = ? OR o.credit_note_id = ?)
              ORDER BY o.offset_on, o.id"
        );
        $stmt->execute([$supplierId, $docType, $docId, $docId]);
        $offsets = array_map(static fn (array $r): array => [
            'id'                 => (int) $r['id'],
            'doc_type'           => (string) $r['doc_type'],
            'invoice_id'         => (int) $r['invoice_id'],
            'credit_note_id'     => (int) $r['credit_note_id'],
            'amount'             => (float) $r['amount'],
            'offset_on'          => (string) $r['offset_on'],
            'invoice_number'     => $r['invoice_number'] !== null ? (string) $r['invoice_number'] : null,
            'credit_note_number' => $r['credit_note_number'] !== null ? (string) $r['credit_note_number'] : null,
        ], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);

        $reason = null;
        $isOffsetCreditNote = false;
        foreach ($offsets as $o) {
            if ($o['credit_note_id'] === $docId) {
                $isOffsetCreditNote = true;
            }
        }
        $targets = [];
        $head = null;
        if (!$isOffsetCreditNote) {
            $pdo = $this->db->pdo();
            $candidate = $docType === 'invoice'
                ? $this->invoiceCandidate($pdo, $supplierId, $docId, false)
                : $this->purchaseCandidate($pdo, $supplierId, $docId, false);
            $reason = $candidate['reason'];
            $head = $this->creditNoteHead($pdo, $supplierId, $docType, $docId, false);
            if ($head['reason'] === null && !$this->isTaxEvidence($supplierId)) {
                $targets = $this->targetCandidates($pdo, $supplierId, $docType, $head);
            }
        }

        return [
            'offsets'           => $offsets,
            'can_offset'        => !$isOffsetCreditNote && $reason === null,
            'reason'            => $isOffsetCreditNote ? 'already_offset' : $reason,
            'can_choose_target' => $targets !== [],
            'targets'           => $targets,
            'amount'            => $head !== null && $head['reason'] === null ? $head['amount'] : null,
            'default_offset_on' => $head !== null && $head['reason'] === null ? $head['issue_date'] : null,
            'default_target_id' => $head !== null && $head['reason'] === null && $head['parent_id'] > 0 ? $head['parent_id'] : null,
        ];
    }

    /**
     * Automatický zápočet při vystavení dobropisu. V daňové evidenci vždy; v podvojném
     * účetnictví dobropis i faktura visí na saldokontu 311 každý sám za sebe, takže jen
     * po zapnutí `supplier.credit_note_auto_offset` (výchozí vypnuto, migrace 2410).
     * Ruční „Započíst s fakturou" ({@see applyForInvoice()}) jde ve všech režimech.
     *
     * @return array{offset_id: ?int, reason: ?string}
     */
    public function autoApplyForInvoice(int $supplierId, int $creditNoteId, ?int $userId): array
    {
        if (!$this->isTaxEvidence($supplierId) && !$this->autoOffsetEnabled($supplierId)) {
            return ['offset_id' => null, 'reason' => 'auto_offset_tax_evidence_only'];
        }
        return $this->applyForInvoice($supplierId, $creditNoteId, $userId);
    }

    /**
     * Automatický zápočet při přijetí dobropisu, jen v daňové evidenci
     * (viz {@see autoApplyForInvoice()}).
     *
     * @return array{offset_id: ?int, reason: ?string}
     */
    public function autoApplyForPurchase(int $supplierId, int $creditNoteId, ?int $userId): array
    {
        if (!$this->isTaxEvidence($supplierId)) {
            return ['offset_id' => null, 'reason' => 'auto_offset_tax_evidence_only'];
        }
        return $this->applyForPurchase($supplierId, $creditNoteId, $userId);
    }

    /**
     * Započte vystavený dobropis proti faktuře. Vrací ID zápočtu, nebo null s důvodem,
     * když zápočet nejde (nevadí — dobropis pak zůstává k vrácení penězi).
     *
     * `$targetInvoiceId` = cílová faktura podle dohody o zápočtu (výchozí opravovaná),
     * `$offsetOn` = datum účinnosti dohody (výchozí datum vystavení dobropisu). Zadaná
     * hodnota se kontroluje proti uzavřenému období ({@see customReason()}).
     *
     * @return array{offset_id: ?int, reason: ?string}
     */
    public function applyForInvoice(int $supplierId, int $creditNoteId, ?int $userId, ?int $targetInvoiceId = null, ?string $offsetOn = null): array
    {
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $c = $this->invoiceCandidate($pdo, $supplierId, $creditNoteId, true, $targetInvoiceId, $offsetOn);
            if ($c['reason'] !== null) {
                if ($own) {
                    $pdo->rollBack();
                }
                return ['offset_id' => null, 'reason' => $c['reason']];
            }
            $payment = $this->payments->recordPayment($c['invoice_id'], $c['amount'], $c['offset_on'], [
                'source'     => 'credit_note',
                'note'       => 'Zápočet dobropisu ' . $c['credit_note_number'],
                'created_by' => $userId,
            ]);
            $pdo->prepare(
                "UPDATE invoices SET status = 'paid', paid_at = ?
                  WHERE id = ? AND supplier_id = ? AND invoice_type = 'credit_note'"
            )->execute([$c['offset_on'], $creditNoteId, $supplierId]);
            $offsetId = $this->insertOffset($pdo, $supplierId, 'invoice', $c, $payment['payment_id'], $userId);
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        if ($own) {
            $this->afterInvoiceChange([$c['invoice_id'], $creditNoteId]);
        }
        return ['offset_id' => $offsetId, 'reason' => null];
    }

    /**
     * Započte přijatý dobropis proti přijaté faktuře (cílová faktura a datum jako
     * {@see applyForInvoice()}).
     *
     * @return array{offset_id: ?int, reason: ?string}
     */
    public function applyForPurchase(int $supplierId, int $creditNoteId, ?int $userId, ?int $targetInvoiceId = null, ?string $offsetOn = null): array
    {
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $c = $this->purchaseCandidate($pdo, $supplierId, $creditNoteId, true, $targetInvoiceId, $offsetOn);
            if ($c['reason'] !== null) {
                if ($own) {
                    $pdo->rollBack();
                }
                return ['offset_id' => null, 'reason' => $c['reason']];
            }
            $offsetId = $this->insertOffset($pdo, $supplierId, 'purchase_invoice', $c, null, $userId);
            $this->purchases->setStatus($creditNoteId, 'paid', $supplierId, $c['offset_on']);
            if ($this->purchaseRemaining($pdo, $c['invoice_id']) <= self::TOLERANCE) {
                $this->purchases->setStatus($c['invoice_id'], 'paid', $supplierId, $c['offset_on']);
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

        return ['offset_id' => $offsetId, 'reason' => null];
    }

    /**
     * Zruší zápočty, kterých se doklad účastní (jako dobropis i jako faktura). Faktura se
     * vrací na nezaplacenou, jen když bez zápočtu přestane být krytá; dobropis na vystavený.
     *
     * @return int počet zrušených zápočtů
     */
    public function revertForDocument(int $supplierId, string $docType, int $docId): int
    {
        $docType = self::docType($docType);
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        $touched = [];
        try {
            $stmt = $pdo->prepare(
                'SELECT id, invoice_id, credit_note_id, invoice_payment_id
                   FROM credit_note_offsets
                  WHERE supplier_id = ? AND doc_type = ? AND (invoice_id = ? OR credit_note_id = ?)
                  FOR UPDATE'
            );
            $stmt->execute([$supplierId, $docType, $docId, $docId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as $row) {
                $invoiceId = (int) $row['invoice_id'];
                $creditNoteId = (int) $row['credit_note_id'];
                $touched[] = $invoiceId;
                $touched[] = $creditNoteId;
                if ($docType === 'invoice') {
                    if ($row['invoice_payment_id'] !== null) {
                        // Smazání platby vrátí dobropis do vystaveného stavu a zápočet
                        // odstraní kaskádou (InvoicePaymentService::releaseCreditNotes).
                        $this->payments->deletePayment((int) $row['invoice_payment_id'], skipBankGuard: true);
                    } else {
                        $pdo->prepare('DELETE FROM credit_note_offsets WHERE id = ?')->execute([(int) $row['id']]);
                    }
                    continue;
                }
                $pdo->prepare('DELETE FROM credit_note_offsets WHERE id = ?')->execute([(int) $row['id']]);
                $this->reopenPurchase($pdo, $supplierId, $creditNoteId);
                if ($this->purchaseRemaining($pdo, $invoiceId) > self::TOLERANCE) {
                    $this->reopenPurchase($pdo, $supplierId, $invoiceId);
                }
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

        if ($own && $docType === 'invoice' && $touched !== []) {
            $this->afterInvoiceChange(array_values(array_unique($touched)));
        }
        return count($rows);
    }

    /**
     * Zápočty dokladu, jejichž datum leží v uzavřeném nebo zamčeném období. Zrušení
     * takového zápočtu by změnilo saldokonto uzavřeného období.
     */
    public function revertBlockedByPeriod(int $supplierId, string $docType, int $docId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT DISTINCT offset_on FROM credit_note_offsets
              WHERE supplier_id = ? AND doc_type = ? AND (invoice_id = ? OR credit_note_id = ?)'
        );
        $stmt->execute([$supplierId, self::docType($docType), $docId, $docId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $date) {
            if ($this->periodLocked($supplierId, (string) $date)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Dobropis sám za sebe: je to dobropis (podle druhu dokladu, ne znaménka), je otevřený,
     * nese zápornou částku k úhradě a ještě není započtený.
     *
     * @return array{reason: ?string, amount: float, issue_date: string, parent_id: int, partner_id: int,
     *               currency_id: int, exchange_rate: mixed, number: string}
     */
    private function creditNoteHead(PDO $pdo, int $supplierId, string $docType, int $creditNoteId, bool $lock): array
    {
        $none = static fn (string $reason): array => [
            'reason' => $reason, 'amount' => 0.0, 'issue_date' => '', 'parent_id' => 0, 'partner_id' => 0,
            'currency_id' => 0, 'exchange_rate' => null, 'number' => '',
        ];
        if ($docType === 'invoice') {
            $stmt = $pdo->prepare(
                'SELECT invoice_type AS kind, status, amount_to_pay, parent_invoice_id AS parent_id, client_id AS partner_id,
                        currency_id, exchange_rate, issue_date, varsymbol AS number
                   FROM invoices WHERE id = ? AND supplier_id = ?' . ($lock ? ' FOR UPDATE' : '')
            );
            $openStates = ['issued', 'sent', 'reminded'];
        } else {
            $stmt = $pdo->prepare(
                'SELECT document_kind AS kind, status, amount_to_pay, parent_purchase_invoice_id AS parent_id, vendor_id AS partner_id,
                        currency_id, exchange_rate, issue_date, vendor_invoice_number AS number
                   FROM purchase_invoices WHERE id = ? AND supplier_id = ?' . ($lock ? ' FOR UPDATE' : '')
            );
            $openStates = ['received', 'booked'];
        }
        $stmt->execute([$creditNoteId, $supplierId]);
        $cn = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($cn === false || (string) $cn['kind'] !== 'credit_note') {
            return $none('not_credit_note');
        }
        if (!in_array((string) $cn['status'], $openStates, true)) {
            return $none('credit_note_not_open');
        }
        $amount = round(-(float) $cn['amount_to_pay'], 2);
        if ($amount <= 0) {
            return $none('credit_note_not_negative');
        }
        if ($this->hasOffset($pdo, $docType, $creditNoteId)) {
            return $none('already_offset');
        }
        // Dobropis s vlastní evidovanou úhradou (vratka bankou/pokladnou) už je vyřízený penězi.
        if ($docType === 'purchase_invoice' && abs($this->purchaseSettledRaw($pdo, $creditNoteId)) > self::TOLERANCE) {
            return $none('credit_note_not_open');
        }
        return [
            'reason'        => null,
            'amount'        => $amount,
            'issue_date'    => (string) $cn['issue_date'],
            'parent_id'     => (int) ($cn['parent_id'] ?? 0),
            'partner_id'    => (int) ($cn['partner_id'] ?? 0),
            'currency_id'   => (int) $cn['currency_id'],
            'exchange_rate' => $cn['exchange_rate'],
            'number'        => (string) ($cn['number'] ?? ''),
        ];
    }

    /**
     * @return array{reason: ?string, invoice_id: int, amount: float, offset_on: string, credit_note_number: string}
     */
    private function invoiceCandidate(PDO $pdo, int $supplierId, int $creditNoteId, bool $lock, ?int $targetId = null, ?string $offsetOn = null): array
    {
        return $this->candidate($pdo, $supplierId, 'invoice', $creditNoteId, $lock, $targetId, $offsetOn);
    }

    /**
     * @return array{reason: ?string, invoice_id: int, amount: float, offset_on: string, credit_note_number: string}
     */
    private function purchaseCandidate(PDO $pdo, int $supplierId, int $creditNoteId, bool $lock, ?int $targetId = null, ?string $offsetOn = null): array
    {
        return $this->candidate($pdo, $supplierId, 'purchase_invoice', $creditNoteId, $lock, $targetId, $offsetOn);
    }

    /**
     * Kontroly zápočtu dobropisu proti cílové faktuře, symetricky pro obě strany.
     *
     * Bez zadaného cíle a data platí dosavadní zápočet s opravovanou fakturou k datu
     * vystavení dobropisu (důvody `parent_*`). Zadaný cíl jiný než opravovaná faktura
     * (důvody `target_*`) musí patřit stejné firmě i partnerovi, mít stejnou měnu (a v PÚ
     * kurz) i saldokontní účet a jeho zbytek musí dobropis pokrýt celý. Zadané datum
     * nesmí předcházet žádnému z dokladů ani ležet v uzavřeném období.
     *
     * @return array{reason: ?string, invoice_id: int, amount: float, offset_on: string, credit_note_number: string}
     */
    private function candidate(PDO $pdo, int $supplierId, string $docType, int $creditNoteId, bool $lock, ?int $targetId, ?string $offsetOn): array
    {
        $none = static fn (string $reason): array => [
            'reason' => $reason, 'invoice_id' => 0, 'amount' => 0.0, 'offset_on' => '', 'credit_note_number' => '',
        ];
        $cn = $this->creditNoteHead($pdo, $supplierId, $docType, $creditNoteId, $lock);
        $explicit = ($targetId !== null && $targetId > 0) || ($offsetOn !== null && $offsetOn !== '');
        $targetId = $targetId !== null && $targetId > 0 ? $targetId : $cn['parent_id'];
        if ($cn['reason'] === 'not_credit_note') {
            return $none('not_credit_note');
        }
        if ($targetId <= 0) {
            return $none('no_parent');
        }
        if ($cn['reason'] !== null) {
            return $none($cn['reason']);
        }
        $isParent = $targetId === $cn['parent_id'];
        $who = $isParent ? 'parent' : 'target';
        $offsetOn = $offsetOn !== null && $offsetOn !== '' ? $offsetOn : $cn['issue_date'];
        if ($explicit) {
            $reason = $this->customReason($supplierId, $isParent, $offsetOn, $cn['issue_date']);
            if ($reason !== null) {
                return $none($reason);
            }
        }
        if ($targetId === $creditNoteId) {
            return $none('target_not_invoice');
        }

        if ($docType === 'invoice') {
            $stmt = $pdo->prepare(
                'SELECT invoice_type AS kind, status, client_id AS partner_id, currency_id, exchange_rate, issue_date,
                        amount_to_pay - paid_total AS remaining
                   FROM invoices WHERE id = ? AND supplier_id = ?' . ($lock ? ' FOR UPDATE' : '')
            );
            $kinds = ['invoice'];
            $openStates = ['issued', 'sent', 'reminded'];
        } else {
            $stmt = $pdo->prepare(
                'SELECT document_kind AS kind, status, vendor_id AS partner_id, currency_id, exchange_rate, issue_date
                   FROM purchase_invoices WHERE id = ? AND supplier_id = ?' . ($lock ? ' FOR UPDATE' : '')
            );
            $kinds = ['invoice', 'receipt'];
            $openStates = ['received', 'booked'];
        }
        $stmt->execute([$targetId, $supplierId]);
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($inv === false || !in_array((string) $inv['kind'], $kinds, true)) {
            return $none($who . '_not_invoice');
        }
        if (!in_array((string) $inv['status'], $openStates, true)) {
            return $none($who . '_not_open');
        }
        if (!$isParent && (int) $inv['partner_id'] !== $cn['partner_id']) {
            return $none('target_partner_mismatch');
        }
        if ((int) $inv['currency_id'] !== $cn['currency_id']) {
            return $none('currency_mismatch');
        }
        if ($this->exchangeRateMismatch($pdo, $supplierId, $cn['currency_id'], $cn['exchange_rate'], $inv['exchange_rate'])) {
            return $none('exchange_rate_mismatch');
        }
        if ($explicit && $offsetOn < (string) $inv['issue_date']) {
            return $none('offset_before_documents');
        }
        $remaining = $docType === 'invoice'
            ? round((float) $inv['remaining'], 2)
            : $this->purchaseRemaining($pdo, $targetId);
        if ($remaining < $cn['amount'] - self::TOLERANCE) {
            return $none($who . '_remaining_too_low');
        }
        if (!$isParent && $this->saldoAccountMismatch($supplierId, $docType, $creditNoteId, $targetId)) {
            return $none('saldo_account_mismatch');
        }

        return [
            'reason'             => null,
            'credit_note_id'     => $creditNoteId,
            'invoice_id'         => $targetId,
            'amount'             => $cn['amount'],
            'offset_on'          => $offsetOn,
            'credit_note_number' => $cn['number'],
        ];
    }

    /**
     * Kontroly zadaného cíle nebo data zápočtu. Daňová evidence zná jen zápočet
     * s opravovanou fakturou k datu dobropisu: jiný cíl je tam nepeněžní úhrada jiné
     * faktury a jiné datum by posunulo příjem či výdaj v peněžním deníku.
     */
    private function customReason(int $supplierId, bool $isParent, string $offsetOn, string $creditNoteIssueDate): ?string
    {
        if (!IsoDate::isValid($offsetOn)) {
            return 'invalid_offset_on';
        }
        if ((!$isParent || $offsetOn !== $creditNoteIssueDate) && $this->isTaxEvidence($supplierId)) {
            return 'custom_offset_tax_evidence';
        }
        if ($offsetOn < $creditNoteIssueDate) {
            return 'offset_before_documents';
        }
        if ($this->periodLocked($supplierId, $offsetOn)) {
            return 'period_closed';
        }
        return null;
    }

    private function periodLocked(int $supplierId, string $date): bool
    {
        // Stav období se mohl v témže procesu změnit (uzávěrka), zámek se čte znovu.
        $this->locks->reset();
        $lock = $this->locks->forDate($supplierId, $date);
        return $lock->inClosedPeriod || $lock->dateLocked;
    }

    /**
     * Dobropis a cílová faktura zaúčtované na různé saldokontní účty (321001 proti 321002,
     * ale i syntetika 321 proti analytice 321001) se bez účetního zápisu nevyrovnají: každý
     * účet by zůstal otevřený. Nezaúčtovaný doklad účet ještě nemá a kontrolu nezastaví;
     * pozná se podle zaúčtovaného předpisu, ne podle shody s výchozím účtem (doklad
     * zaúčtovaný přímo na syntetiku by se jinak tvářil jako nezaúčtovaný).
     */
    private function saldoAccountMismatch(int $supplierId, string $docType, int $creditNoteId, int $targetId): bool
    {
        if ($this->isTaxEvidence($supplierId)) {
            return false;
        }
        $fallback = $docType === 'invoice' ? '311' : '321';
        try {
            $posted = [];
            $accounts = $this->settlementPosting->saldoAccountsOrFallback($supplierId, $docType, [$creditNoteId, $targetId], $fallback, $posted);
        } catch (PostingException) {
            return true;
        }
        if (!isset($posted[$creditNoteId], $posted[$targetId])) {
            return false;
        }
        return ($accounts[$creditNoteId] ?? $fallback) !== ($accounts[$targetId] ?? $fallback);
    }

    /**
     * Otevřené faktury partnera dobropisu ve stejné měně (a v PÚ kurzu), jejichž zbytek
     * dobropis pokryje. Výběr cíle zápočtu v UI; zápočet je přesto znovu ověří.
     *
     * @param array{amount: float, parent_id: int, partner_id: int, currency_id: int, exchange_rate: mixed} $head
     * @return list<array{id:int, number:string, issue_date:string, due_date:?string, remaining:float, is_parent:bool}>
     */
    private function targetCandidates(PDO $pdo, int $supplierId, string $docType, array $head): array
    {
        $rateFilter = '';
        $params = [$supplierId, $head['partner_id'], $head['currency_id']];
        $stmt = $pdo->prepare('SELECT code FROM currencies WHERE id = ?');
        $stmt->execute([$head['currency_id']]);
        if (strtoupper((string) $stmt->fetchColumn()) !== 'CZK') {
            $rateFilter = ' AND ABS(COALESCE(d.exchange_rate, 0) - ?) <= 0.0000005';
            $params[] = (float) $head['exchange_rate'];
        }
        if ($docType === 'invoice') {
            $sql = "SELECT d.id, d.varsymbol AS number, d.issue_date, d.due_date, d.amount_to_pay - d.paid_total AS remaining
                      FROM invoices d
                     WHERE d.supplier_id = ? AND d.client_id = ? AND d.currency_id = ?
                       AND d.invoice_type = 'invoice' AND d.status IN ('issued', 'sent', 'reminded'){$rateFilter}
                    HAVING remaining >= ?
                     ORDER BY d.issue_date DESC, d.id DESC
                     LIMIT 50";
        } else {
            $sql = "SELECT d.id, COALESCE(NULLIF(d.vendor_invoice_number, ''), d.varsymbol) AS number, d.issue_date, d.due_date,
                           " . PurchaseSettledExpr::remaining('d') . " AS remaining
                      FROM purchase_invoices d
                     WHERE d.supplier_id = ? AND d.vendor_id = ? AND d.currency_id = ?
                       AND d.document_kind IN ('invoice', 'receipt') AND d.status IN ('received', 'booked'){$rateFilter}
                    HAVING remaining >= ?
                     ORDER BY d.issue_date DESC, d.id DESC
                     LIMIT 50";
        }
        $params[] = $head['amount'] - self::TOLERANCE;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return array_map(static fn (array $r): array => [
            'id'         => (int) $r['id'],
            'number'     => (string) ($r['number'] ?? ''),
            'issue_date' => (string) $r['issue_date'],
            'due_date'   => $r['due_date'] !== null ? (string) $r['due_date'] : null,
            'remaining'  => round((float) $r['remaining'], 2),
            'is_parent'  => (int) $r['id'] === $head['parent_id'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    private function hasOffset(PDO $pdo, string $docType, int $creditNoteId): bool
    {
        $stmt = $pdo->prepare('SELECT 1 FROM credit_note_offsets WHERE doc_type = ? AND credit_note_id = ?');
        $stmt->execute([$docType, $creditNoteId]);
        return $stmt->fetchColumn() !== false;
    }

    /** @param array{credit_note_id:int, invoice_id:int, amount:float, offset_on:string} $c */
    private function insertOffset(PDO $pdo, int $supplierId, string $docType, array $c, ?int $paymentId, ?int $userId): int
    {
        $pdo->prepare(
            'INSERT INTO credit_note_offsets
               (supplier_id, doc_type, invoice_id, credit_note_id, amount, offset_on, invoice_payment_id, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $supplierId,
            $docType,
            $c['invoice_id'],
            $c['credit_note_id'],
            $c['amount'],
            $c['offset_on'],
            $paymentId,
            $userId !== null && $userId > 0 ? $userId : null,
        ]);
        return (int) $pdo->lastInsertId();
    }

    private function purchaseRemaining(PDO $pdo, int $purchaseInvoiceId): float
    {
        $stmt = $pdo->prepare('SELECT ' . PurchaseSettledExpr::remaining('pi') . ' FROM purchase_invoices pi WHERE pi.id = ?');
        $stmt->execute([$purchaseInvoiceId]);
        return round((float) $stmt->fetchColumn(), 2);
    }

    private function purchaseSettledRaw(PDO $pdo, int $purchaseInvoiceId): float
    {
        $stmt = $pdo->prepare('SELECT ' . PurchaseSettledExpr::settled('pi') . ' FROM purchase_invoices pi WHERE pi.id = ?');
        $stmt->execute([$purchaseInvoiceId]);
        return round((float) $stmt->fetchColumn(), 2);
    }

    private function reopenPurchase(PDO $pdo, int $supplierId, int $id): void
    {
        $pdo->prepare(
            "UPDATE purchase_invoices
                SET status = IF(booked_at IS NOT NULL, 'booked', 'received'), paid_at = NULL
              WHERE id = ? AND supplier_id = ? AND status = 'paid'"
        )->execute([$id, $supplierId]);
        (new AdvanceCoveredPaidStatus($this->db))->expirePaidDecision($supplierId, $id);
    }

    /** @param list<int> $invoiceIds */
    private function afterInvoiceChange(array $invoiceIds): void
    {
        foreach ($invoiceIds as $id) {
            $this->pdf->invalidate($id, 'invalidate_payment_change');
            $this->stats->recomputeForInvoiceId($id);
        }
    }

    /**
     * Cizoměnový dobropis s jiným kurzem než faktura se v podvojném účetnictví nezapočítává.
     *
     * Zápočet nemá vlastní účetní zápis, jen vyrovná doklady v saldokontu. Faktura i dobropis
     * jsou na 311/321 v kurzu svého dne (§ 24 odst. 6 ZoÚ), takže po zápočtu a úhradě zbytku
     * zůstane na saldokontu kurzový zbytek a kontrola uzávěrky (zaplacené doklady
     * s otevřeným saldem) ho hlásí. Vyrovnat by ho musel kurzový rozdíl 563/663 ke dni
     * zápočtu (§ 60 vyhl. 500/2002 Sb., ČÚS 006). Vlastní zápis zápočtu tu ale není a nový
     * druh zápisu by měnil podvojné účetnictví, které má zůstat beze změny. Takový dobropis
     * se proto v PÚ vrací penězi nebo vyrovná zápočtem proti účtu, který kurzový rozdíl
     * zaúčtuje. V daňové evidenci saldokonto není a kurz nehraje roli.
     */
    private function exchangeRateMismatch(PDO $pdo, int $supplierId, int $currencyId, mixed $creditNoteRate, mixed $invoiceRate): bool
    {
        if ($this->isTaxEvidence($supplierId)) {
            return false;
        }
        $stmt = $pdo->prepare('SELECT code FROM currencies WHERE id = ?');
        $stmt->execute([$currencyId]);
        if (strtoupper((string) $stmt->fetchColumn()) === 'CZK') {
            return false;
        }
        return abs((float) $creditNoteRate - (float) $invoiceRate) > 0.0000005;
    }

    private function autoOffsetEnabled(int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT credit_note_auto_offset FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        return (int) $stmt->fetchColumn() === 1;
    }

    private function isTaxEvidence(int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT accounting_mode FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        return $stmt->fetchColumn() === 'tax_evidence';
    }

    private static function docType(string $docType): string
    {
        return $docType === 'purchase_invoice' ? 'purchase_invoice' : 'invoice';
    }
}
