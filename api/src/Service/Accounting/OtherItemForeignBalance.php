<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Service\Accounting\Closing\ClosingException;
use MyInvoice\Service\Accounting\Closing\ClosingSourceId;
use MyInvoice\Service\Accounting\Closing\FxCaseTuple;
use PDO;

final class OtherItemForeignBalance
{
    private const PAYMENT_LINE_PREFIX = 'Úhrada ostatní položky #';

    public function __construct(private readonly Connection $db) {}

    /** @return array{amount:float,amount_czk:float} */
    public function beforePayment(int $supplierId, array $item, string $date): array
    {
        $origin = $this->origin($supplierId, $item, $date, $this->db->pdo()->inTransaction())
            ?? throw self::unproven((int) $item['id']);
        $balance = $this->balance($supplierId, $item, $origin, $date, null, $this->db->pdo()->inTransaction());
        return ['amount' => $balance['amount_cents'] / 100.0, 'amount_czk' => $balance['carrying_cents'] / 100.0];
    }

    public function assertNotBackdated(int $supplierId, int $itemId, string $date): void
    {
        $stmt = $this->db->pdo()->prepare("SELECT 1
            FROM other_item_allocations a
            WHERE a.supplier_id = ? AND a.other_item_id = ? AND a.fx_entry_id IS NOT NULL AND a.payment_on > ?
            UNION ALL
            SELECT 1 FROM other_item_fx_revaluations f
            JOIN journal_entries e ON e.supplier_id = f.supplier_id AND e.id = f.journal_entry_id
            WHERE f.supplier_id = ? AND f.other_item_id = ? AND e.posted_at IS NOT NULL
              AND e.reversed_by IS NULL AND e.entry_date >= ?
            LIMIT 1");
        $stmt->execute([$supplierId, $itemId, $date, $supplierId, $itemId, $date]);
        if ($stmt->fetchColumn() !== false) {
            throw new OtherItemException('foreign_item_future_history',
                'Pro toto datum už existuje pozdější úhrada nebo zaúčtované přecenění položky.', 409);
        }
    }

    public function assertCanRevalue(int $supplierId, array $period, array $itemIds = []): void
    {
        $date = (string) $period['ends_on'];
        $pdo = $this->db->pdo();
        $previous = $pdo->prepare("SELECT f.other_item_id
            FROM other_item_fx_revaluations f
            JOIN journal_entries e ON e.supplier_id = f.supplier_id AND e.id = f.journal_entry_id
            WHERE f.supplier_id = ? AND e.source_type = 'fx_revaluation' AND e.source_id = ?
              AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL");
        $previous->execute([$supplierId, ClosingSourceId::fxBank((int) $period['id'])]);
        $itemIds = array_values(array_unique([...$itemIds, ...$previous->fetchAll(PDO::FETCH_COLUMN)]));
        if ($itemIds === []) return;
        $in = implode(',', array_fill(0, count($itemIds), '?'));
        $later = $pdo->prepare("SELECT 1 FROM other_item_allocations a
            WHERE a.supplier_id = ? AND a.other_item_id IN ({$in}) AND a.fx_entry_id IS NOT NULL AND a.payment_on > ?
            UNION ALL
            SELECT 1 FROM other_item_fx_revaluations f
            JOIN journal_entries e ON e.supplier_id = f.supplier_id AND e.id = f.journal_entry_id
            WHERE f.supplier_id = ? AND f.other_item_id IN ({$in}) AND e.posted_at IS NOT NULL
              AND e.reversed_by IS NULL AND e.entry_date > ?
            UNION ALL
            SELECT 1 FROM other_items oi
            JOIN journal_entries e ON e.supplier_id = oi.supplier_id AND e.id = oi.journal_entry_id
            JOIN journal_entries r ON r.supplier_id = e.supplier_id AND r.id = e.reversed_by
            WHERE oi.supplier_id = ? AND oi.id IN ({$in}) AND r.entry_date > ?
            UNION ALL
            SELECT 1 FROM journal_settlement_allocations a
            WHERE a.supplier_id = ? AND a.doc_type = 'other_item' AND a.kind = 'origin' AND a.doc_id IN ({$in}) AND a.released_on > ?
            LIMIT 1");
        $params = [$supplierId, ...$itemIds, $date];
        $later->execute([...$params, ...$params, ...$params, ...$params]);
        if ($later->fetchColumn() !== false) {
            throw new ClosingException('foreign_item_future_history',
                'U přeceňované EUR položky je doložena pozdější úhrada, pozdější přecenění nebo zrušení předpisu.', 409);
        }
    }

    /** @return list<array<string,mixed>> */
    public function closingPositions(int $supplierId, array $period, bool $currentRead): array
    {
        $date = (string) $period['ends_on'];
        $exclude = ClosingSourceId::fxBank((int) $period['id']);
        $items = $this->yearEndItems($supplierId, $date, $currentRead);
        $positions = [];
        foreach ($items as $item) {
            try {
                $origin = $this->origin($supplierId, $item, $date, $currentRead);
                if ($origin === null || self::usesAccountValuation($origin['account_code'])) continue;
                $position = $this->balance($supplierId, $item, $origin, $date, $exclude, $currentRead);
            } catch (OtherItemException $e) {
                throw new ClosingException($e->errorCode, $e->getMessage(), $e->httpStatus);
            }
            if ($position['amount_cents'] === 0 && $position['carrying_cents'] === 0) continue;
            unset($position['payment_entry_ids'], $position['payment_line_ids'], $position['valuation_line_ids']);
            $positions[] = $position + [
                'doc_id' => (int) $item['id'], 'document_no' => $item['document_no'],
                'account_id' => (int) $origin['account_id'], 'account_code' => $origin['account_code'],
                'side' => $item['side'], 'currency_code' => 'EUR', 'source' => $origin,
            ];
        }
        $ids = array_merge([], ...array_map(static fn (array $row): array => $row['source']['line_ids'], $positions));
        $assignments = new DimensionAssignmentRepository($this->db);
        $dims = $assignments->lineDimensions($supplierId, $ids, $currentRead);
        $splits = $assignments->lineSplits($supplierId, $ids, $currentRead);
        foreach ($positions as &$position) {
            $tuples = [];
            foreach ($position['source']['lines'] as $line) {
                $lineId = (int) $line['id'];
                $tuple = FxCaseTuple::fromRow($line, $dims[$lineId] ?? [], $splits[$lineId] ?? []);
                $tuples[FxCaseTuple::hash($tuple)] = $tuple;
            }
            if (count($tuples) !== 1) {
                throw new ClosingException('foreign_item_fx_dimensions_unproven',
                    'EUR položka #' . $position['doc_id'] . ' má předpis rozdělený mezi různé dimenze. Přecenění potřebuje jednotnou doloženou alokaci.', 409);
            }
            $position['source_tuple'] = reset($tuples);
            unset($position['source']);
        }
        unset($position);
        return $positions;
    }

    public function caseOrigins504(int $supplierId, array $period, array $rows, array $existing, bool $currentRead): array
    {
        if ($rows === []) return $existing;
        $date = (string) $period['ends_on'];
        $exclude = ClosingSourceId::fxBank((int) $period['id']);
        $present = [];
        $payments = [];
        foreach ($rows as $line) {
            $id = (int) $line['id'];
            $present[$id] = true;
            if ($line['currency_code'] === 'EUR' && $line['amount_foreign'] !== null) $payments[$id] = true;
        }
        foreach ($this->yearEndItems($supplierId, $date, $currentRead) as $item) {
            try {
                $origin = $this->origin($supplierId, $item, $date, $currentRead);
                if ($origin === null || self::usesAccountValuation($origin['account_code'])) continue;
                $position = $this->balance($supplierId, $item, $origin, $date, $exclude, $currentRead);
                $lineIds = [...$origin['line_ids'], ...$position['valuation_line_ids']];
                // Řádky zápisu úhrady patří položce na obou stranách jejího účtu (zápočet nese kurzový
                // rozdíl i na opačné straně); zápis, který hradí víc položek, jen řádky této položky.
                foreach ($position['payment_line_ids'] as $lineId) {
                    if (isset($payments[$lineId])) $lineIds[] = $lineId;
                }
                $id = (int) $item['id'];
                $case = [['kind' => 'document', 'doc_type' => 'other_item', 'doc_id' => $id]];
                foreach ($lineIds as $lineId) {
                    if (!isset($present[$lineId])) continue;
                    if (($existing[$lineId] ?? []) !== [] && $existing[$lineId] !== $case) throw self::unproven($id);
                    $existing[$lineId] = $case;
                }
            } catch (OtherItemException $e) {
                throw new ClosingException($e->errorCode, $e->getMessage(), $e->httpStatus);
            }
        }
        return $existing;
    }

    /** @return list<array<string,mixed>> */
    private function yearEndItems(int $supplierId, string $date, bool $currentRead): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT oi.id, oi.side, oi.amount, oi.amount_czk, oi.settled_outside_amount,
            oi.currency, oi.status, oi.journal_entry_id, oi.accounting_on, oi.issued_on, oi.document_no
            FROM other_items oi
            WHERE oi.supplier_id = ? AND oi.currency = 'EUR' AND oi.loan_plan_reference IS NULL
              AND oi.deleted_at IS NULL AND oi.status IN ('confirmed','posted','reversed','cancelled')
              AND COALESCE(oi.accounting_on, oi.issued_on) <= ?
              AND (oi.journal_entry_id IS NOT NULL OR EXISTS (SELECT 1 FROM journal_settlement_allocations oa
                       WHERE oa.supplier_id = oi.supplier_id AND oa.doc_type = 'other_item' AND oa.doc_id = oi.id AND oa.kind = 'origin'))
            ORDER BY oi.id" . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, $date]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Return the exact principal line of the native item or the full line adopted from the journal.
     * @return array<string,mixed>|null
     */
    private function origin(int $supplierId, array $item, string $date, bool $currentRead): ?array
    {
        $id = (int) $item['id'];
        $side = $item['side'] === 'receivable' ? 'debit' : 'credit';
        $lock = $currentRead ? ' FOR UPDATE' : '';
        $pdo = $this->db->pdo();
        $columns = "SELECT l.id, l.entry_id, l.line_no, l.account_id, l.currency_code, l.amount_foreign, l.amount,
                           l.is_red_storno, l.cost_center, l.project_id, c.account_code,
                           e.entry_date, e.posted_at, e.reversed_by, rev.entry_date AS reversed_entry_date";
        $joins = "JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
                  JOIN chart_of_accounts c ON c.id = l.account_id AND c.supplier_id = l.supplier_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by AND rev.supplier_id = e.supplier_id";
        $native = !empty($item['journal_entry_id']);
        if ($native) {
            $stmt = $pdo->prepare($columns . "
                FROM journal_entry_lines l {$joins}
                WHERE l.supplier_id = ? AND l.entry_id = ? AND l.side = ?
                    AND e.source_type = 'other_item' AND e.source_id = ? AND l.currency_code = 'EUR'
                ORDER BY l.line_no, l.id" . $lock);
            $stmt->execute([$supplierId, (int) $item['journal_entry_id'], $side, $id]);
        } else {
            $stmt = $pdo->prepare($columns . ", a.amount AS origin_allocated_czk, a.released_on
                FROM journal_settlement_allocations a JOIN journal_entry_lines l ON l.supplier_id = a.supplier_id
                  AND l.entry_id = a.entry_id AND l.line_no = a.line_no AND l.account_id = a.account_id AND l.side = a.side
                {$joins}
                WHERE a.supplier_id = ? AND a.doc_type = 'other_item' AND a.doc_id = ? AND a.kind = 'origin' AND a.side = ?
                  AND e.entry_date <= ? AND (a.released_on IS NULL OR a.released_on > ?)
                ORDER BY a.id LIMIT 2" . $lock);
            $stmt->execute([$supplierId, $id, $side, $date, $date]);
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === [] && (empty($item['journal_entry_id']) || ($item['accounting_on'] ?? $item['issued_on'] ?? '') > $date)) {
            return null;
        }
        if ($rows === [] || (!$native && count($rows) !== 1)) throw self::unproven($id);
        $origin = $rows[0];
        if ($origin['entry_date'] > $date || ($origin['reversed_entry_date'] !== null && $origin['reversed_entry_date'] <= $date)) {
            return null;
        }
        $home = $foreign = 0;
        foreach ($rows as $row) {
            if ($row['currency_code'] !== 'EUR' || $row['amount_foreign'] === null || $row['account_id'] !== $origin['account_id']
                || (int) $row['is_red_storno'] !== 0) throw self::unproven($id);
            $home += JournalLineAmount::cents($row['amount']);
            $foreign += JournalLineAmount::cents($row['amount_foreign']);
        }
        if ($item['currency'] !== 'EUR' || $origin['posted_at'] === null
            || ($origin['reversed_by'] !== null && $origin['reversed_entry_date'] === null) || $item['amount_czk'] === null
            || $foreign !== JournalLineAmount::cents($item['amount'])
            || $home !== JournalLineAmount::cents($item['amount_czk'])
            || (isset($origin['origin_allocated_czk']) && JournalLineAmount::cents($origin['origin_allocated_czk']) !== $home)) {
            throw self::unproven($id);
        }
        return $origin + ['book_cents' => $home, 'foreign_cents' => $foreign,
            'line_ids' => array_map('intval', array_column($rows, 'id')), 'lines' => $rows];
    }

    /** @return array{amount_cents:int,carrying_cents:int,payment_entry_ids:list<int>,payment_line_ids:list<int>,valuation_line_ids:list<int>} */
    private function balance(int $supplierId, array $item, array $origin, string $date, ?int $excludedSourceId, bool $lock): array
    {
        $id = (int) $item['id'];
        if (JournalLineAmount::cents($item['settled_outside_amount'] ?? 0) !== 0) throw self::unproven($id);
        $amount = $origin['foreign_cents'];
        $carrying = $origin['book_cents'];
        $paymentEntries = $paymentLines = $valuationLines = [];
        $paymentSide = $item['side'] === 'receivable' ? 'credit' : 'debit';
        foreach ($this->effectivePayments($supplierId, $id, (int) $origin['account_id'], $paymentSide, $date, $lock) as $payment) {
            $nominal = JournalLineAmount::cents($payment['amount']);
            if ($payment['principal_czk'] === null || $payment['journal_entry_id'] === null || $payment['posted_at'] === null
                || !self::provenSource($payment) || $payment['entry_date'] !== $payment['payment_on']
                || ($payment['reversed_by'] !== null && ($payment['reversed_entry_date'] === null || $payment['reversed_entry_date'] <= $date))) {
                throw self::unproven($id);
            }
            $booked = JournalLineAmount::cents($payment['principal_czk']);
            if ($booked !== JournalLineAmount::cents($payment['ledger_czk']) || $nominal !== JournalLineAmount::cents($payment['ledger_foreign'])) {
                throw self::unproven($id);
            }
            $amount -= $nominal;
            $carrying -= $booked;
            if ($nominal > 0) $paymentEntries[] = (int) $payment['journal_entry_id'];
            if ($nominal > 0) array_push($paymentLines, ...array_map('intval', explode(',', (string) $payment['ledger_line_ids'])));
        }
        foreach ($this->effectiveValuations($supplierId, $id, $date, $excludedSourceId, $lock) as $valuation) {
            $delta = JournalLineAmount::cents($valuation['delta_czk']);
            $ledger = JournalLineAmount::signedCents($valuation);
            if ($valuation['side'] === $paymentSide) $ledger = -$ledger;
            if ($valuation['currency_code'] !== 'EUR' || $valuation['amount_foreign'] === null
                || JournalLineAmount::cents($valuation['amount_foreign']) !== 0 || (int) $valuation['account_id'] !== (int) $origin['account_id']
                || $ledger !== $delta) {
                throw self::unproven($id);
            }
            $carrying += $delta;
            $valuationLines[] = (int) $valuation['line_id'];
        }
        if ($amount < 0 || $carrying < 0 || ($amount === 0 && $carrying !== 0)) throw self::unproven($id);
        return ['amount_cents' => $amount, 'carrying_cents' => $carrying,
            'payment_entry_ids' => $paymentEntries, 'payment_line_ids' => $paymentLines, 'valuation_line_ids' => $valuationLines];
    }

    /**
     * Úhrady položky účinné k datu. Účetní hodnota úhrady se dokládá saldem řádků s eurovou
     * stopou na účtu položky v zápisu úhrady: strana úhrady mínus opačná strana. Zápis banky
     * nese jen stranu úhrady, zápočet ({@see OtherItemOffsetService}) může nést i kurzový
     * rozdíl na opačné straně (eurová stopa s nulovou cizí částkou). U bankovního zápisu,
     * který hradí víc položek, se počítají jen řádky označené touto položkou ({@see ownPaymentLineSql}).
     */
    private function effectivePayments(int $supplierId, int $id, int $accountId, string $side, string $date, bool $lock): array
    {
        $lines = "FROM journal_entry_lines l WHERE l.supplier_id = e.supplier_id AND l.entry_id = e.id
                AND l.account_id = ? AND l.currency_code = 'EUR' AND " . self::ownPaymentLineSql('l', 'a.other_item_id');
        $stmt = $this->db->pdo()->prepare("SELECT a.amount, a.principal_czk, a.bank_transaction_id, a.cash_document_id,
            a.journal_allocation_id, ja.entry_id AS settlement_entry_id, a.payment_on,
            e.id AS journal_entry_id, e.entry_date, e.source_type, e.source_id, e.posted_at, e.reversed_by, r.entry_date AS reversed_entry_date,
            COALESCE((SELECT SUM(CASE WHEN l.side = ? THEN l.signed_amount ELSE -l.signed_amount END) {$lines}), 0) AS ledger_czk,
            COALESCE((SELECT SUM(CASE WHEN l.side = ? THEN l.signed_amount_foreign ELSE -l.signed_amount_foreign END) {$lines}), 0) AS ledger_foreign,
            (SELECT GROUP_CONCAT(l.id ORDER BY l.id) {$lines}) AS ledger_line_ids
            FROM other_item_allocations a
            LEFT JOIN journal_entries e ON e.supplier_id = a.supplier_id AND e.id = a.fx_entry_id
            LEFT JOIN journal_entries r ON r.supplier_id = e.supplier_id AND r.id = e.reversed_by
            LEFT JOIN journal_settlement_allocations ja ON ja.supplier_id = a.supplier_id AND ja.id = a.journal_allocation_id
            WHERE a.supplier_id = ? AND a.other_item_id = ? AND a.payment_on <= ?
              AND (a.reversed_on IS NULL OR a.reversed_on > ?) ORDER BY a.id" . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$side, $accountId, $side, $accountId, $accountId, $supplierId, $id, $date, $date]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Doložený zdroj eurové úhrady: bankovní pohyb zaúčtovaný vlastním zápisem, nebo zápočet,
     * jehož rozpad řádku na položku leží v tomtéž ručním zápisu (interní doklad zápočtu
     * nebo přiřazený zápis s eurovou stopou).
     *
     * @param array<string,mixed> $payment
     */
    private static function provenSource(array $payment): bool
    {
        if ($payment['bank_transaction_id'] !== null) {
            return $payment['source_type'] === 'bank' && $payment['journal_allocation_id'] === null
                && (int) $payment['source_id'] === (int) $payment['bank_transaction_id'];
        }
        return $payment['journal_allocation_id'] !== null && $payment['cash_document_id'] === null
            && $payment['source_type'] === 'manual'
            && (int) $payment['settlement_entry_id'] === (int) $payment['journal_entry_id'];
    }

    /** Text řádku eurové úhrady, kterým bankovní zápis dokládá úhradu právě této položky. */
    public static function paymentLineText(int $id): string
    {
        return self::PAYMENT_LINE_PREFIX . $id;
    }

    /**
     * Řádek bankovního zápisu patří úhradě položky `$itemIdSql`: nese její text, nebo nenese
     * text úhrady jiné položky (zápis z doby, kdy pohyb hradil vždy jen jednu položku).
     */
    public static function ownPaymentLineSql(string $alias, string $itemIdSql): string
    {
        return "({$alias}.line_text IS NULL OR {$alias}.line_text NOT LIKE '" . self::PAYMENT_LINE_PREFIX . "%'"
            . " OR {$alias}.line_text = CONCAT('" . self::PAYMENT_LINE_PREFIX . "', {$itemIdSql}))";
    }

    private function effectiveValuations(int $supplierId, int $id, string $date, ?int $excludedSourceId, bool $lock): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT f.delta_czk, l.id AS line_id, l.account_id, l.amount, l.side, l.currency_code, l.amount_foreign, l.is_red_storno
            FROM other_item_fx_revaluations f
            JOIN journal_entries e ON e.id = f.journal_entry_id AND e.supplier_id = f.supplier_id
            JOIN journal_entry_lines l ON l.supplier_id = f.supplier_id AND l.entry_id = e.id AND l.id = f.journal_line_id
            LEFT JOIN journal_entries r ON r.supplier_id = e.supplier_id AND r.id = e.reversed_by
            WHERE f.supplier_id = ? AND f.other_item_id = ? AND e.source_type = 'fx_revaluation' AND e.posted_at IS NOT NULL
              AND e.entry_date <= ? AND (e.reversed_by IS NULL OR r.entry_date > ?)"
              . ($excludedSourceId === null ? '' : ' AND e.source_id <> ?') . ' ORDER BY e.entry_date, f.journal_line_id'
              . ($lock ? ' FOR UPDATE' : ''));
        $params = [$supplierId, $id, $date, $date];
        if ($excludedSourceId !== null) $params[] = $excludedSourceId;
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function usesAccountValuation(string $accountCode): bool
    {
        return ForeignCurrencyAccountPolicy::isLedgerRevalued($accountCode)
            || str_starts_with($accountCode, '314') || str_starts_with($accountCode, '324')
            || in_array(substr($accountCode, 0, 2), ['21', '22', '26'], true);
    }

    public static function valuationLineText(int $id): string
    {
        return 'Přecenění ostatní položky #' . $id;
    }

    public function register504(int $supplierId, int $entryId, array $materialization): void
    {
        $item = $this->db->pdo()->prepare("SELECT side FROM other_items WHERE supplier_id = ? AND id = ? AND currency = 'EUR'");
        $witnesses = [];
        foreach ($materialization as $lineNo => $proof) {
            if (($proof['origin']['doc_type'] ?? null) !== 'other_item') continue;
            $id = (int) $proof['origin']['doc_id'];
            $item->execute([$supplierId, $id]);
            $side = match ($item->fetchColumn()) {
                'receivable' => 'debit',
                'payable' => 'credit',
                default => throw self::unproven($id),
            };
            $ledgerSide = $proof['line']['side'];
            $delta = JournalLineAmount::cents($proof['line']['amount']);
            $witnesses[] = ['doc_id' => $id, 'line_no' => $lineNo, 'account_id' => $proof['other_item_account_id'],
                'amount_cents' => $proof['other_item_basis_cents'], 'ledger_side' => $ledgerSide,
                'delta_cents' => $ledgerSide === $side ? $delta : -$delta];
        }
        $this->registerRevaluation($supplierId, $entryId, $witnesses);
    }

    public function registerRevaluation(int $supplierId, int $entryId, array $witnesses): void
    {
        if ($witnesses === []) return;
        $pdo = $this->db->pdo();
        if (!$pdo->inTransaction()) throw new \LogicException('Registrace přecenění musí proběhnout ve stejné transakci.');
        $stmt = $pdo->prepare("SELECT l.id, l.line_no, l.side, l.account_id, l.amount, l.amount_foreign, l.currency_code, l.line_text, l.is_red_storno
            FROM journal_entry_lines l
            JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
            WHERE l.supplier_id = ? AND l.entry_id = ? AND e.source_type = 'fx_revaluation' AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
            ORDER BY l.line_no, l.id FOR UPDATE");
        $stmt->execute([$supplierId, $entryId]);
        $journalLines = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $store = $pdo->prepare("INSERT INTO other_item_fx_revaluations
            (supplier_id, other_item_id, journal_entry_id, journal_line_id, basis_foreign, delta_czk)
            VALUES (?, ?, ?, ?, ?, ?)");
        foreach ($witnesses as $proof) {
            $found = array_values(array_filter($journalLines, static fn (array $row): bool =>
                ($proof['line_no'] ?? null) === null
                    ? $row['line_text'] === self::valuationLineText($proof['doc_id'])
                    : (int) $row['line_no'] === $proof['line_no']));
            if (count($found) !== 1) throw self::unproven($proof['doc_id']);
            $line = $found[0];
            if ((int) $line['account_id'] !== $proof['account_id'] || $line['currency_code'] !== 'EUR'
                || $line['amount_foreign'] === null || JournalLineAmount::cents($line['amount_foreign']) !== 0
                || (int) $line['is_red_storno'] !== 0 || $line['side'] !== $proof['ledger_side']
                || JournalLineAmount::cents($line['amount']) !== abs($proof['delta_cents'])) throw self::unproven($proof['doc_id']);
            $store->execute([$supplierId, $proof['doc_id'], $entryId, (int) $line['id'],
                bcdiv((string) $proof['amount_cents'], '100', 2), bcdiv((string) $proof['delta_cents'], '100', 2)]);
        }
    }

    private static function unproven(int $id): OtherItemException
    {
        return new OtherItemException('foreign_item_balance_unproven',
            'U EUR položky #' . $id . ' nelze doložit korunovou účetní hodnotu a zůstatek v EUR z předpisu a úhrad.', 409);
    }
}
