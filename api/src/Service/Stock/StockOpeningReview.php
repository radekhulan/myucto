<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\ActivityLogger;
use PDO;

final class StockOpeningReview
{
    public function __construct(
        private readonly Connection $db,
        private readonly StockTransitionPreview $preview,
        private readonly ActivityLogger $audit,
    ) {}

    public function read(int $sid, string $date, ?array $input = null, ?int $actor = null): array
    {
        if (!IsoDate::isValid($date)) {
            throw new StockException('invalid_date', 'Zadejte datum v účetním období.');
        }
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $write = $input !== null;
            $stmt = $pdo->prepare('SELECT id, starts_on, ends_on, status, approved_at FROM accounting_periods
                WHERE supplier_id = ? AND starts_on <= ? ORDER BY starts_on' . ($write ? ' FOR UPDATE' : ''));
            $stmt->execute([$sid, $date]);
            $periods = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $period = array_find($periods, static fn (array $p) => $p['ends_on'] >= $date);
            if (!$period || !StockAccountingMethod::isA($pdo, $sid, $period['starts_on'], $write)) {
                throw new StockException('stock_opening_period', 'Vyberte den založeného období se způsobem A.', 409);
            }
            $start = $period['starts_on'];
            if (!StockAccountingFeatures::enabled($pdo, $sid, 'settlements')) {
                throw new StockException('stock_opening_disabled', 'Povolte závěrkové postupy způsobu A.', 403);
            }
            $stmt = $pdo->prepare('SELECT stock_fifo_accounting_from FROM supplier WHERE id = ?');
            $stmt->execute([$sid]);
            $company = $stmt->fetch(PDO::FETCH_ASSOC);
            $current = $this->preview->inspect($sid, $start, 'A', $periods, $company);
            $history = $this->history($sid, $start);
            $version = $history[0]['version'] ?? 0;
            $canSave = $current['provisional'] && $period['status'] === 'open' && $period['approved_at'] === null;
            if ($write) {
                if (!$canSave || !$actor || ($input['supplier_id'] ?? null) !== $sid || ($input['version'] ?? null) !== $version
                    || ($input['hash'] ?? null) !== $current['hash']) {
                    throw new StockException('stock_opening_changed', 'Období nebo podklady se změnily. Obnovte kontrolu počátku.', 409);
                }
                $note = is_string($input['note'] ?? null) ? trim($input['note']) : '';
                if ($note === '' || mb_strlen($note) > 500) {
                    throw new StockException('stock_opening_note', 'Uveďte důvod a podklad verze do 500 znaků.');
                }
                $pdo->prepare('INSERT INTO stock_opening_reviews (supplier_id, starts_on, version, snapshot_json, review_note, created_by)
                    VALUES (?, ?, ?, ?, ?, ?)')->execute([$sid, $start, $version + 1, json_encode($current, JSON_THROW_ON_ERROR), $note, $actor]);
                $this->audit->log('stock.opening_reviewed', $actor, 'stock_opening_review', (int) $pdo->lastInsertId(),
                    ['starts_on' => $start, 'version' => $version + 1, 'hash' => $current['hash']], supplierId: $sid);
                $history = $this->history($sid, $start);
            }
            $pdo->commit();
            return ['current' => $current, 'history' => $history, 'can_save' => $canSave];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private function history(int $sid, string $date): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT version, snapshot_json, created_at, created_by, review_note
            FROM stock_opening_reviews WHERE supplier_id = ? AND starts_on = ? ORDER BY version DESC');
        $stmt->execute([$sid, $date]);
        $result = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $row['snapshot'] = json_decode($row['snapshot_json'], true, flags: JSON_THROW_ON_ERROR);
            unset($row['snapshot_json']);
            $result[] = $row;
        }
        return $result;
    }
}
