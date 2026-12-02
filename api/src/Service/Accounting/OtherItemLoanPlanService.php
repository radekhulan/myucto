<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\Document\DocumentStorage;
use PDO;

final class OtherItemLoanPlanService
{
    private const MAX_ROWS = 2500;
    private const MAX_AMOUNT_CENTS = 99_999_999_999_999;
    private const COMPONENTS = ['principal', 'interest', 'fee'];
    private const QUALITIES = ['documented', 'estimate', 'unknown'];

    public function __construct(
        private readonly Connection $db,
        private readonly OtherItemService $items,
        private readonly DocumentStorage $storage,
    ) {}

    public function import(int $supplierId, array $input, ?int $userId): array
    {
        $sourceId = $input['source_document_id'] ?? null;
        $preview = array_key_exists('preview', $input) ? $input['preview'] : true;
        $rows = $input['rows'] ?? null;
        if (!is_int($sourceId) || $sourceId < 1) {
            throw new OtherItemException('loan_plan_source_required', 'Vyberte zdrojový dokument.', 422, 'source_document_id');
        }
        if (!is_bool($preview)) {
            throw new OtherItemException('loan_plan_preview_invalid', 'Volba náhledu musí být boolean.', 422, 'preview');
        }
        $useSourceCsv = !array_key_exists('rows', $input);
        $pdo = $this->db->pdo();

        return TransactionFailure::retrying($pdo, function () use ($pdo, $supplierId, $sourceId, $useSourceCsv, $rows, $userId, $preview): array {
            $ownTransaction = !$pdo->inTransaction();
            if ($ownTransaction) $pdo->beginTransaction();
            try {
                if (!$preview) $this->lockSupplier($pdo, $supplierId);
                $source = $this->sourceDocument($pdo, $supplierId, $sourceId, !$preview);
                $sourceRows = $useSourceCsv ? $this->readSourceCsv($supplierId, $source) : $rows;
                if (!is_array($sourceRows) || !array_is_list($sourceRows) || $sourceRows === [] || count($sourceRows) > self::MAX_ROWS) {
                    throw new OtherItemException('loan_plan_rows_invalid', 'Zadejte 1 až 2500 složek splátek.', 422, 'rows');
                }
                $normalized = [];
                foreach ($sourceRows as $index => $row) {
                    $normalized[] = self::normalizeRow($index + 1, $row);
                }
                $report = $this->prepareImport($pdo, $supplierId, $normalized, $preview);
                if (!$preview) {
                    if ($report['conflicts'] !== []) {
                        throw new OtherItemException('loan_plan_import_conflict',
                            'Rozpis obsahuje položky, které nelze bezpečně sloučit. Zkontrolujte náhled importu.', 409,
                            'rows', ['conflicts' => $report['conflicts']]);
                    }
                    $report['plans'] = $this->savePlans($pdo, $supplierId, $sourceId, $report['plans'], $userId);
                }
                if ($ownTransaction) $pdo->commit();
                return self::publicReport($report);
            } catch (\Throwable $error) {
                if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
        });
    }

    public function get(int $supplierId, int $itemId): array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare("SELECT loan_plan_reference FROM other_items
            WHERE supplier_id = ? AND id = ? AND deleted_at IS NULL AND loan_plan_reference IS NOT NULL");
        $stmt->execute([$supplierId, $itemId]);
        $reference = $stmt->fetchColumn();
        if ($reference === false) {
            throw new OtherItemException('not_found', 'Úvěrový plán nebyl nalezen.', 404);
        }
        $stmt = $pdo->prepare("SELECT r.due_on, r.component, r.amount, r.quality,
                d.id AS source_document_id, d.title AS source_title
            FROM other_item_loan_plan_rows r
            LEFT JOIN documents d ON d.id = r.source_document_id
                AND d.supplier_id = r.supplier_id AND d.scope = 'company' AND d.deleted_at IS NULL
            WHERE r.supplier_id = ? AND r.other_item_id = ?
            ORDER BY r.due_on, r.component");
        $stmt->execute([$supplierId, $itemId]);
        $rows = array_map(static fn (array $row): array => [
            'due_on' => $row['due_on'],
            'component' => $row['component'],
            'amount' => $row['amount'] === null ? null : (float) $row['amount'],
            'quality' => $row['quality'],
            'source_document_id' => $row['source_document_id'] === null ? null : (int) $row['source_document_id'],
            'source_title' => $row['source_title'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));

        return ['item_id' => $itemId, 'loan_reference' => (string) $reference, 'rows' => $rows];
    }

    private function lockSupplier(PDO $pdo, int $supplierId): void
    {
        $stmt = $pdo->prepare('SELECT id FROM supplier WHERE id = ? FOR UPDATE');
        $stmt->execute([$supplierId]);
        if ($stmt->fetchColumn() === false) {
            throw new OtherItemException('not_found', 'Firma nebyla nalezena.', 404);
        }
    }

    private function sourceDocument(PDO $pdo, int $supplierId, int $sourceId, bool $lock): array
    {
        $stmt = $pdo->prepare("SELECT original_name, mime_type, size_bytes, filename, sha256 FROM documents
            WHERE supplier_id = ? AND id = ? AND scope = 'company' AND deleted_at IS NULL"
            . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, $sourceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new OtherItemException('loan_plan_source_not_found', 'Zdrojový dokument nebyl nalezen.', 404, 'source_document_id');
        }
        return $row;
    }

    private function readSourceCsv(int $supplierId, array $source): array
    {
        $isCsv = strtolower(pathinfo($source['original_name'], PATHINFO_EXTENSION)) === 'csv'
            || strtolower(trim(explode(';', $source['mime_type'], 2)[0])) === 'text/csv';
        if (!$isCsv || (int) $source['size_bytes'] > OtherItemLoanPlanCsv::MAX_BYTES) {
            throw new OtherItemException('loan_plan_csv_format', 'Vyberte soubor CSV do 2 MB.', 422, 'source_document_id');
        }
        $path = $this->storage->pathFor($supplierId, $source['sha256'], basename($source['filename']));
        $content = @file_get_contents($path, false, null, 0, OtherItemLoanPlanCsv::MAX_BYTES + 1);
        if ($content === false) {
            throw new OtherItemException('loan_plan_source_not_found', 'Soubor zdrojového dokumentu nebyl nalezen.', 404, 'source_document_id');
        }
        return OtherItemLoanPlanCsv::parse($content);
    }

    private function prepareImport(PDO $pdo, int $supplierId, array $rows, bool $preview): array
    {
        $result = ['preview' => $preview, 'created_plans' => 0, 'inserted_rows' => 0, 'duplicate_rows' => 0,
            'unknown_rows' => 0, 'estimate_rows' => 0, 'conflicts' => [], 'plans' => []];
        $byReference = [];
        foreach ($rows as $row) {
            $byReference['ref:' . $row['loan_reference']][] = $row;
        }
        ksort($byReference, SORT_STRING);

        $stmtItem = $pdo->prepare("SELECT id, side, kind, currency, status FROM other_items
            WHERE supplier_id = ? AND loan_plan_reference = ? AND deleted_at IS NULL"
            . ($preview ? '' : ' FOR UPDATE'));
        $stmtRows = $pdo->prepare("SELECT due_on, component, amount, quality
            FROM other_item_loan_plan_rows WHERE other_item_id = ? AND supplier_id = ?");
        foreach ($byReference as $incoming) {
            $reference = $incoming[0]['loan_reference'];
            $stmtItem->execute([$supplierId, $reference]);
            $existingItem = $stmtItem->fetch(PDO::FETCH_ASSOC);
            $plan = ['id' => null, 'loan_reference' => $reference, 'known_amount' => null, 'row_count' => 0, 'new_rows' => []];
            $indexed = [];
            if ($existingItem !== false) {
                $plan['id'] = (int) $existingItem['id'];
                $stmtRows->execute([$plan['id'], $supplierId]);
                foreach ($stmtRows->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $row['cents'] = $row['amount'] === null ? null : (int) round((float) $row['amount'] * 100);
                    $indexed[self::rowKey($row)] = $row;
                }
            }

            foreach ($incoming as $row) {
                $key = self::rowKey($row);
                if (isset($indexed[$key])) {
                    if ($row['cents'] === $indexed[$key]['cents'] && $row['quality'] === $indexed[$key]['quality']) {
                        ++$result['duplicate_rows'];
                    } else {
                        $result['conflicts'][] = self::conflict($reference, 'different_row', $row);
                    }
                    continue;
                }
                $indexed[$key] = $row;
                $plan['new_rows'][] = $row;
            }

            $plan += self::summarizePlan($indexed);
            $plan['row_count'] = count($indexed);
            $plan['known_amount'] = $plan['known_cents'] > 0 ? $plan['known_cents'] / 100 : null;
            if ($plan['new_rows'] !== []) {
                $result['inserted_rows'] += count($plan['new_rows']);
                $result['unknown_rows'] += count(array_filter($plan['new_rows'], static fn (array $row): bool => $row['quality'] === 'unknown'));
                $result['estimate_rows'] += count(array_filter($plan['new_rows'], static fn (array $row): bool => $row['quality'] === 'estimate'));
                if ($existingItem === false) {
                    ++$result['created_plans'];
                } elseif ($existingItem['status'] !== 'draft' || $existingItem['side'] !== 'payable'
                    || $existingItem['kind'] !== 'loan' || $existingItem['currency'] !== 'EUR') {
                    $result['conflicts'][] = self::conflict($reference, 'plan_not_draft');
                }
                if ($plan['known_amount'] === null) {
                    $result['conflicts'][] = self::conflict($reference, 'no_positive_amount');
                } elseif ($plan['known_cents'] > self::MAX_AMOUNT_CENTS) {
                    $result['conflicts'][] = self::conflict($reference, 'plan_amount_overflow');
                }
            }
            $result['plans'][] = $plan;
        }
        return $result;
    }

    private static function summarizePlan(array $indexed): array
    {
        $principal = 0;
        $total = 0;
        $dates = [];
        foreach ($indexed as $row) {
            $dates[] = $row['due_on'];
            if ($row['cents'] === null) continue;
            $total += $row['cents'];
            if ($row['component'] === 'principal') $principal += $row['cents'];
        }
        return ['known_cents' => $principal > 0 ? $principal : $total, 'first_due' => min($dates)];
    }

    private function savePlans(PDO $pdo, int $supplierId, int $sourceId, array $plans, ?int $userId): array
    {
        $setReference = $pdo->prepare("UPDATE other_items SET loan_plan_reference = ?
            WHERE supplier_id = ? AND id = ? AND status = 'draft' AND loan_plan_reference IS NULL AND deleted_at IS NULL");
        $updateSummary = $pdo->prepare("UPDATE other_items
            SET amount = ?, issued_on = ?, accounting_on = ?, due_on = ?, updated_by = ?, row_version = row_version + 1
            WHERE supplier_id = ? AND id = ? AND loan_plan_reference = ? AND status = 'draft' AND deleted_at IS NULL");
        $insertRow = $pdo->prepare("INSERT INTO other_item_loan_plan_rows
            (supplier_id, other_item_id, loan_reference, due_on, component, amount, quality, source_document_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($plans as &$plan) {
            if ($plan['new_rows'] === []) continue;
            $amount = self::decimal($plan['known_cents']);
            if ($plan['id'] === null) {
                $item = $this->items->create($supplierId, [
                    'side' => 'payable',
                    'kind' => 'loan',
                    'title' => 'Úvěrový plán ' . $plan['loan_reference'],
                    'currency' => 'EUR',
                    'amount' => $amount,
                    'issued_on' => $plan['first_due'],
                    'accounting_on' => $plan['first_due'],
                    'due_on' => $plan['first_due'],
                ], $userId);
                $plan['id'] = (int) $item['id'];
                $setReference->execute([$plan['loan_reference'], $supplierId, $plan['id']]);
                if ($setReference->rowCount() !== 1) throw new \RuntimeException('Nepodařilo se označit koncept jako plán.');
            } else {
                $updateSummary->execute([$amount, $plan['first_due'], $plan['first_due'], $plan['first_due'],
                    $userId, $supplierId, $plan['id'], $plan['loan_reference']]);
            }
            foreach ($plan['new_rows'] as $row) {
                $insertRow->execute([$supplierId, $plan['id'], $plan['loan_reference'], $row['due_on'], $row['component'],
                    $row['cents'] === null ? null : self::decimal($row['cents']), $row['quality'], $sourceId]);
            }
        }
        unset($plan);
        return $plans;
    }

    private static function publicReport(array $report): array
    {
        $report['plans'] = array_map(static fn (array $plan): array => array_intersect_key(
            $plan, array_fill_keys(['id', 'loan_reference', 'known_amount', 'row_count'], true)), $report['plans']);
        return $report;
    }

    private static function normalizeRow(int $number, mixed $raw): array
    {
        if (!is_array($raw)) self::invalidRow($number);
        $reference = is_string($raw['loan_reference'] ?? null) ? strtoupper(trim($raw['loan_reference'])) : '';
        $date = $raw['due_on'] ?? null;
        $component = $raw['component'] ?? null;
        $quality = $raw['quality'] ?? null;
        if (!preg_match('/\A[A-Z0-9][A-Z0-9 .\/_:+-]{0,119}\z/', $reference) || !self::validDate($date)
            || !in_array($component, self::COMPONENTS, true) || !in_array($quality, self::QUALITIES, true)
            || !array_key_exists('amount', $raw)) self::invalidRow($number);
        $amount = $raw['amount'];
        if ($quality === 'unknown') {
            if ($amount !== null) self::invalidRow($number);
            $cents = null;
        } else {
            if ((!is_int($amount) && !is_float($amount)) || !is_finite((float) $amount)
                || $amount < 0 || $amount > self::MAX_AMOUNT_CENTS / 100
                || round((float) $amount, 2) !== (float) $amount) self::invalidRow($number);
            $cents = (int) round($amount * 100);
        }
        return ['loan_reference' => $reference, 'due_on' => $date, 'component' => $component, 'cents' => $cents, 'quality' => $quality];
    }

    private static function validDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})\z/', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private static function invalidRow(int $number): never
    {
        throw new OtherItemException('loan_plan_row_invalid',
            'Řádek úvěrového plánu nemá platný identifikátor, datum, složku, stav nebo částku na centy.',
            422, 'rows', ['row' => $number]);
    }

    private static function rowKey(array $row): string
    {
        return $row['due_on'] . ':' . $row['component'];
    }

    private static function conflict(string $reference, string $reason, ?array $row = null): array
    {
        return ['loan_reference' => $reference, 'due_on' => $row['due_on'] ?? null,
            'component' => $row['component'] ?? null, 'reason' => $reason];
    }

    private static function decimal(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
