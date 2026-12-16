<?php

declare(strict_types=1);

namespace MyInvoice\Service\Eshop\Pricing;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\StockItemPriceRepository;
use MyInvoice\Service\Eshop\EshopException;
use MyInvoice\Service\Invoice\UnitPricePrecision;

final class PriceWriteService
{
    public function __construct(
        private readonly Connection $db,
        private readonly StockItemPriceRepository $prices,
        private readonly PriceCalculationService $calculation,
    ) {}

    public function save(int $supplierId, int $itemId, array $rows, bool $replace = false, bool $mergeExisting = false): array
    {
        $prepared = $this->normalizeRows($rows, $mergeExisting ? $this->storedByCurrency($supplierId, $itemId) : []);
        return $this->write($supplierId, $itemId, function () use ($supplierId, $itemId, $prepared, $replace): void {
            $this->savePrepared($supplierId, $itemId, $prepared, $replace);
        })['prices'];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array{prices:list<array<string,mixed>>,row_version:int}
     */
    public function saveVersioned(
        int $supplierId,
        int $itemId,
        int $expectedVersion,
        array $rows,
        bool $replace = false,
        bool $mergeExisting = false,
    ): array {
        if ($expectedVersion <= 0) {
            throw new EshopException('version_required', 'Pro uložení je nutná verze karty.', 400);
        }
        $prepared = $this->normalizeRows($rows, $mergeExisting ? $this->storedByCurrency($supplierId, $itemId) : []);
        return $this->write(
            $supplierId,
            $itemId,
            function () use ($supplierId, $itemId, $prepared, $replace): void {
                $this->savePrepared($supplierId, $itemId, $prepared, $replace);
            },
            $expectedVersion,
        );
    }

    /** @return array<string,array<string,mixed>> */
    private function storedByCurrency(int $supplierId, int $itemId): array
    {
        $stored = [];
        foreach ($this->prices->listForItem($supplierId, $itemId) as $row) {
            $stored[(string) $row['currency_code']] = $row;
        }
        return $stored;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param array<string,array<string,mixed>> $existingByCurrency uložené řádky karty; vynechaný klíč
     *        u měny, která už na kartě je, převezme uloženou hodnotu (prázdné pole = čistý zápis)
     * @return array<string,array<string,mixed>>
     */
    public function normalizeRows(array $rows, array $existingByCurrency = []): array
    {
        $prepared = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new \InvalidArgumentException('Neplatný cenový řádek.');
            }
            $currency = strtoupper(trim((string) ($row['currency_code'] ?? '')));
            if (!preg_match('/^[A-Z]{3}$/D', $currency) || isset($prepared[$currency])) {
                throw new \InvalidArgumentException('Neplatná nebo duplicitní měna.');
            }
            if (isset($existingByCurrency[$currency])) {
                $stored = $existingByCurrency[$currency];
                if (array_key_exists('price_mode', $row) && (string) $row['price_mode'] !== (string) $stored['price_mode']) {
                    // Změna režimu nepřebírá parametry starého režimu.
                    unset($stored['markup_pct'], $stored['fixed_price']);
                }
                $row += array_intersect_key($stored, array_flip(
                    ['price_mode', 'markup_pct', 'fixed_price', 'rounding', 'is_manual_override', 'use_pricing_rules'],
                ));
            }
            $mode = (string) ($row['price_mode'] ?? 'markup');
            $rounding = (string) ($row['rounding'] ?? 'none');
            $useRules = (bool) ($row['use_pricing_rules'] ?? false);
            if (!in_array($mode, ['fixed', 'markup', 'target_margin'], true)
                || !in_array($rounding, ['none', '0.01', '0.10', '0.50', '1', '9_ending'], true)) {
                throw new \InvalidArgumentException('Neplatné cenové pravidlo.');
            }
            $markup = $this->decimal($row['markup_pct'] ?? null, 4, 3);
            if (!UnitPricePrecision::isWithinPrecision($row['fixed_price'] ?? null)) {
                throw new \InvalidArgumentException('Pevná cena smí mít nejvýše šest desetinných míst.');
            }
            $fixed = $this->decimal($row['fixed_price'] ?? null, 10, UnitPricePrecision::DECIMALS);
            if (!$useRules && $mode === 'fixed' && $fixed === null) {
                throw new \InvalidArgumentException('Pevná cena musí být zadaná.');
            }
            if (($fixed !== null && bccomp($fixed, '0', UnitPricePrecision::DECIMALS) < 0)
                || ($markup !== null && bccomp($markup, '-100', 4) < 0)) {
                throw new \InvalidArgumentException('Cena ani přirážka nesmí vytvářet zápornou cenu.');
            }
            if ($mode === 'target_margin'
                && ($markup !== null && (bccomp($markup, '0', 4) < 0 || bccomp($markup, '100', 4) >= 0))) {
                throw new \InvalidArgumentException('Cílová marže musí být od 0 včetně do 100 procent bez 100.');
            }
            $prepared[$currency] = [
                'price_mode' => $mode,
                'markup_pct' => in_array($mode, ['markup', 'target_margin'], true) ? ($markup ?? '0.0000') : $markup,
                'fixed_price' => $fixed,
                'rounding' => $rounding,
                'is_manual_override' => (bool) ($row['is_manual_override'] ?? false),
                'use_pricing_rules' => $useRules,
            ];
        }
        return $prepared;
    }

    /** @param array<string,array<string,mixed>> $prepared */
    private function savePrepared(int $supplierId, int $itemId, array $prepared, bool $replace): void
    {
        if ($replace) {
            foreach ($this->prices->listForItem($supplierId, $itemId) as $existing) {
                if (!isset($prepared[$existing['currency_code']])) {
                    $this->prices->delete($supplierId, $itemId, $existing['currency_code']);
                    if ($existing['currency_code'] === 'CZK') {
                        $this->clearBasePrice($supplierId, $itemId);
                    }
                }
            }
        }
        foreach ($prepared as $currency => $row) {
            $this->prices->upsert($supplierId, $itemId, $currency, $row);
        }
    }

    public function delete(int $supplierId, int $itemId, string $currency): array
    {
        $currency = strtoupper(trim($currency));
        if (!preg_match('/^[A-Z]{3}$/D', $currency)) {
            throw new \InvalidArgumentException('Neplatná měna.');
        }
        return $this->write($supplierId, $itemId, function () use ($supplierId, $itemId, $currency): void {
            $this->prices->delete($supplierId, $itemId, $currency);
            if ($currency === 'CZK') {
                $this->clearBasePrice($supplierId, $itemId);
            }
        })['prices'];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param list<string> $deleteCurrencies
     * @return array{prices:list<array<string,mixed>>,row_version:int}
     */
    public function patchVersioned(
        int $supplierId,
        int $itemId,
        int $expectedVersion,
        array $rows,
        array $deleteCurrencies,
        PricingSnapshot $snapshot,
        array $recomputeCurrencies,
    ): array {
        if ($expectedVersion <= 0) {
            throw new EshopException('version_required', 'Pro uložení je nutná verze karty.', 400);
        }
        $selected = [];
        foreach ($recomputeCurrencies as $currency) {
            if (!is_string($currency) || !preg_match('/^[A-Z]{3}$/D', strtoupper(trim($currency)))) {
                throw new \InvalidArgumentException('Neplatná měna přepočtu.');
            }
            $selected[strtoupper(trim($currency))] = true;
        }
        if ($selected === []) {
            throw new \InvalidArgumentException('Vyberte alespoň jednu měnu přepočtu.');
        }
        $prepared = $this->normalizeRows($rows);
        $deletes = [];
        foreach ($deleteCurrencies as $currency) {
            if (!is_string($currency) || !preg_match('/^[A-Z]{3}$/D', strtoupper(trim($currency)))) {
                throw new \InvalidArgumentException('Neplatná měna ke smazání.');
            }
            $currency = strtoupper(trim($currency));
            if (isset($deletes[$currency]) || isset($prepared[$currency])) {
                throw new \InvalidArgumentException('Duplicitní cenová operace.');
            }
            $deletes[$currency] = true;
        }
        return $this->write(
            $supplierId,
            $itemId,
            function () use ($supplierId, $itemId, $prepared, $deletes): void {
                foreach (array_keys($deletes) as $currency) {
                    $this->prices->delete($supplierId, $itemId, $currency);
                    if ($currency === 'CZK') {
                        $this->clearBasePrice($supplierId, $itemId);
                    }
                }
                $this->savePrepared($supplierId, $itemId, $prepared, false);
            },
            $expectedVersion,
            $snapshot,
            array_keys($selected),
        );
    }

    private function clearBasePrice(int $supplierId, int $itemId): void
    {
        $this->db->pdo()->prepare('UPDATE stock_items SET sale_price_without_vat = NULL, sale_price_with_vat = NULL WHERE supplier_id = ? AND id = ?')
            ->execute([$supplierId, $itemId]);
    }

    /** @return array{prices:list<array<string,mixed>>,row_version:int} */
    private function write(
        int $supplierId,
        int $itemId,
        callable $operation,
        ?int $expectedVersion = null,
        ?PricingSnapshot $snapshot = null,
        ?array $recomputeCurrencies = null,
    ): array
    {
        $pdo = $this->db->pdo();
        $owns = !$pdo->inTransaction();
        if ($owns) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
        }
        try {
            $lock = $pdo->prepare('SELECT row_version FROM stock_items WHERE supplier_id = ? AND id = ? FOR UPDATE');
            $lock->execute([$supplierId, $itemId]);
            $currentVersion = $lock->fetchColumn();
            if ($currentVersion === false) {
                throw new \InvalidArgumentException('Karta zboží nenalezena.');
            }
            if ($expectedVersion !== null && (int) $currentVersion !== $expectedVersion) {
                throw new EshopException(
                    'version_conflict',
                    'Kartu mezitím změnil jiný uživatel. Načtěte aktuální data.',
                    409,
                );
            }
            $operation();
            $pdo->prepare('UPDATE stock_items SET row_version = row_version + 1 WHERE supplier_id = ? AND id = ?')
                ->execute([$supplierId, $itemId]);
            $prices = $this->calculation->recompute(
                $supplierId,
                $itemId,
                snapshot: $snapshot,
                onlyCurrencies: $recomputeCurrencies,
            );
            $version = $pdo->prepare('SELECT row_version FROM stock_items WHERE supplier_id = ? AND id = ?');
            $version->execute([$supplierId, $itemId]);
            $rowVersion = (int) $version->fetchColumn();
            if ($owns) {
                $pdo->commit();
            }
            return ['prices' => $prices, 'row_version' => $rowVersion];
        } catch (\Throwable $e) {
            if ($owns && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function decimal(mixed $value, int $integerDigits, int $scale): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new \InvalidArgumentException('Neplatná číselná hodnota ceny.');
        }
        $value = str_replace(',', '.', trim((string) $value));
        if (!preg_match('/^-?\d+(?:\.\d+)?$/D', $value)) {
            throw new \InvalidArgumentException('Neplatná číselná hodnota ceny.');
        }
        $half = '0.' . str_repeat('0', $scale) . '5';
        $normalized = str_starts_with($value, '-') ? bcsub($value, $half, $scale) : bcadd($value, $half, $scale);
        if (strlen(ltrim(explode('.', $normalized)[0], '-0')) > $integerDigits) {
            throw new \InvalidArgumentException('Cena překračuje povolený rozsah.');
        }
        return $normalized;
    }
}
