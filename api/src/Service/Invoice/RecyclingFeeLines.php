<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Currency\ExchangeRateApplier;
use MyInvoice\Service\Stock\StockUnitConverter;
use PDO;

/**
 * Řádky recyklačního příspěvku na vydané faktuře (zákon č. 542/2020 Sb., § 73 a § 99).
 *
 * Skladová karta nese poplatky podle typu z číselníku (`stock_item_fees`). Typ označený
 * jako recyklační příspěvek (`stock_fee_types.is_recycling_fee`) se na fakturu propíše
 * samostatným řádkem pod řádek zboží: množství = množství zboží v základní jednotce karty,
 * cena = sazba z karty (u sazby za kg × hmotnost karty), přepočtená kurzem dokladu.
 *
 * Řádek příspěvku je běžný řádek dokladu. Účtuje se a do DPH vstupuje jako ostatní
 * řádky (výkazy sumují řádky), jen nese `fee_type_id`, vazbu na řádek zboží
 * (`parent_item_id`) a snímek sazby (`fee_*`) pro tisk podle metodiky MŽP.
 *
 * Sazba DPH řádku příspěvku je sazba řádku zboží: příspěvek je součástí úplaty za zboží
 * a podle § 36 odst. 3 ZDPH vstupuje do jeho základu daně. Sazba u typu poplatku se
 * použije, jen když řádek zboží sazbu nemá.
 *
 * Režimy:
 *  - editor řádky příspěvků spravuje sám (načte šablony {@see templates()}, drží množství
 *    v souladu a pošle `recycling_fees_auto: false`), server je jen uloží;
 *  - API bez příznaku (výchozí) dostane chybějící řádky doplněné, množství navázaných
 *    řádků srovnané a řádky odebraného zboží odebrané ({@see complete()}).
 * Firma bez recyklačního typu poplatku nepozná žádnou změnu: {@see complete()} skončí
 * na prvním dotazu a payload vrátí beze změny.
 */
final class RecyclingFeeLines
{
    /** Sloupce řádku příspěvku kromě vazby na řádek zboží. */
    public const FEE_COLUMNS = ['fee_type_id', 'fee_rate_basis', 'fee_weight_kg', 'fee_rate', 'fee_rate_currency', 'fee_exchange_rate'];

    private ?bool $supported = null;

    public function __construct(
        private readonly Connection $db,
        private readonly ExchangeRateApplier $rates,
        private readonly StockUnitConverter $units,
    ) {}

    public function supported(): bool
    {
        return $this->supported ??= $this->db->hasColumn('invoice_items', 'fee_type_id')
            && $this->db->hasColumn('stock_fee_types', 'is_recycling_fee');
    }

    public function supplierHasRecyclingFees(int $supplierId): bool
    {
        if (!$this->supported()) {
            return false;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT EXISTS (SELECT 1 FROM stock_fee_types WHERE supplier_id = ? AND is_recycling_fee = 1 AND archived = 0)'
        );
        $stmt->execute([$supplierId]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Šablony řádků příspěvku pro karty, v měně dokladu a za jednotku základní jednotky karty.
     *
     * @param list<int> $stockItemIds
     * @param array{currency?:?string, exchange_rate?:float|int|string|null, rate_date?:?string, language?:?string} $ctx
     * @return array{
     *   templates: array<int, list<array<string,mixed>>>,
     *   exchange_rate: ?float,
     *   warnings: list<array{code:string, stock_item_id:int, fee_type_id:int}>
     * }
     */
    public function templates(int $supplierId, array $stockItemIds, array $ctx): array
    {
        $out = ['templates' => [], 'exchange_rate' => null, 'warnings' => []];
        $ids = array_values(array_unique(array_filter(array_map('intval', $stockItemIds), static fn (int $id): bool => $id > 0)));
        if ($ids === [] || !$this->supported()) {
            return $out;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            'SELECT f.stock_item_id, f.fee_type_id, f.amount, f.currency_code, f.vat_included,
                    t.code, t.name, t.vat_rate_id, t.rate_basis, t.collective_category,
                    si.unit, si.weight_g
               FROM stock_item_fees f
               JOIN stock_fee_types t ON t.id = f.fee_type_id AND t.supplier_id = f.supplier_id
               JOIN stock_items si    ON si.id = f.stock_item_id AND si.supplier_id = f.supplier_id
              WHERE f.supplier_id = ? AND f.stock_item_id IN (' . $in . ')
                AND t.is_recycling_fee = 1 AND t.archived = 0
              ORDER BY f.stock_item_id, f.id'
        );
        $stmt->execute(array_merge([$supplierId], $ids));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($rows === []) {
            return $out;
        }

        $currency = strtoupper(trim((string) ($ctx['currency'] ?? ''))) ?: 'CZK';
        $language = (string) ($ctx['language'] ?? 'cs') === 'en' ? 'en' : 'cs';
        $rateDate = (string) ($ctx['rate_date'] ?? '') ?: date('Y-m-d');
        $docRate = null;
        if ($currency !== 'CZK') {
            $given = $ctx['exchange_rate'] ?? null;
            $docRate = is_numeric($given) && (float) $given > 0
                ? (float) $given
                : $this->rateToCzk($supplierId, $currency, $rateDate);
            $out['exchange_rate'] = $docRate;
        }

        foreach ($rows as $r) {
            $itemId = (int) $r['stock_item_id'];
            $typeId = (int) $r['fee_type_id'];
            $basis = (string) $r['rate_basis'] === 'kg' ? 'kg' : 'piece';
            $weightKg = $r['weight_g'] !== null && (int) $r['weight_g'] > 0 ? round((int) $r['weight_g'] / 1000, 4) : null;
            if ($basis === 'kg' && $weightKg === null) {
                $out['warnings'][] = ['code' => 'recycling_fee_weight_missing', 'stock_item_id' => $itemId, 'fee_type_id' => $typeId];
                continue;
            }
            $rate = (float) $r['amount'];
            $feeCurrency = strtoupper(trim((string) $r['currency_code'])) ?: 'CZK';
            $perUnit = $basis === 'kg' ? $rate * (float) $weightKg : $rate;

            // Přepočet sazby do měny dokladu přes korunu. Kurz na řádku je ten, který
            // metodika MŽP žádá vytisknout: CZK za 1 jednotku cizí měny.
            $factor = 1.0;
            $printedRate = null;
            if ($feeCurrency !== $currency) {
                $feeToCzk = $feeCurrency === 'CZK' ? 1.0 : $this->rateToCzk($supplierId, $feeCurrency, $rateDate);
                $docToCzk = $currency === 'CZK' ? 1.0 : $docRate;
                if ($feeToCzk === null || $docToCzk === null || $docToCzk <= 0) {
                    $out['warnings'][] = ['code' => 'recycling_fee_rate_missing', 'stock_item_id' => $itemId, 'fee_type_id' => $typeId];
                    continue;
                }
                $factor = $feeToCzk / $docToCzk;
                $printedRate = $currency === 'CZK' ? $feeToCzk : ($feeCurrency === 'CZK' ? $docToCzk : $factor);
            }

            $out['templates'][$itemId][] = [
                'fee_type_id'         => $typeId,
                'fee_type_code'       => (string) $r['code'],
                'fee_type_name'       => (string) $r['name'],
                'collective_category' => $r['collective_category'] !== null ? (string) $r['collective_category'] : null,
                'fee_vat_rate_id'     => $r['vat_rate_id'] !== null ? (int) $r['vat_rate_id'] : null,
                'fee_rate_basis'      => $basis,
                'fee_weight_kg'       => $weightKg,
                'fee_rate'            => round($rate, 4),
                'fee_rate_currency'   => $feeCurrency,
                'fee_exchange_rate'   => $printedRate !== null ? round($printedRate, 8) : null,
                'amount_includes_vat' => (bool) $r['vat_included'],
                'unit_amount'         => round($perUnit * $factor, 4),
                'unit'                => (string) $r['unit'],
                'description'         => self::description((string) $r['name'], $language),
            ];
        }
        return $out;
    }

    /**
     * Doplní a srovná řádky příspěvků v payloadu položek (režim API, viz třída).
     *
     * @param array<int|string,mixed> $items
     * @param array{currency?:?string, exchange_rate?:mixed, rate_date?:?string, language?:?string,
     *              prices_include_vat?:bool, reverse_charge?:bool} $ctx
     * @return array{items: list<mixed>, warnings: list<array<string,mixed>>, changed: bool}
     */
    public function complete(int $supplierId, array $items, array $ctx): array
    {
        $items = array_values($items);
        $unchanged = ['items' => $items, 'warnings' => [], 'changed' => false];
        $parents = [];
        foreach ($items as $i => $item) {
            if (is_array($item) && self::isGoodsLine($item)) {
                $parents[$i] = (int) $item['stock_item_id'];
            }
        }
        $hasFeeRows = array_filter($items, static fn (mixed $item): bool => is_array($item) && (int) ($item['fee_type_id'] ?? 0) > 0) !== [];
        if (($parents === [] && !$hasFeeRows) || !$this->supplierHasRecyclingFees($supplierId)) {
            return $unchanged;
        }

        $tpl = $this->templates($supplierId, array_values($parents), $ctx);
        $links = self::parentIndexes($items);
        $vatPct = $this->vatPercents(array_map(static fn (mixed $item): int => is_array($item) ? (int) ($item['vat_rate_id'] ?? 0) : 0, $items));
        $ratios = $parents === [] ? [] : $this->units->ratios($supplierId, array_map(
            static fn (int $i): array => ['stock_item_id' => $parents[$i], 'unit' => $items[$i]['unit'] ?? null],
            array_combine(array_keys($parents), array_keys($parents)),
        ));

        $childrenOf = [];
        foreach ($links as $child => $parent) {
            $childrenOf[$parent][] = $child;
        }
        $append = !empty($ctx['append']);
        $changed = false;
        /** @var list<array{item:array<string,mixed>|mixed, src:?int, parent:?int}> $out */
        $out = [];
        $appended = [];
        foreach ($items as $i => $item) {
            if (is_array($item) && (int) ($item['fee_type_id'] ?? 0) > 0) {
                $linked = self::hasParentLink($item);
                if ($linked && !isset($links[$i])) {
                    $changed = true;   // řádek odebraného zboží
                    continue;
                }
                if (isset($links[$i]) && isset($parents[$links[$i]])) {
                    $qty = self::feeQuantity($items[$links[$i]], $ratios[$links[$i]] ?? null);
                    if (abs((float) ($item['quantity'] ?? 0) - $qty) > 0.0000001) {
                        $item['quantity'] = $qty;
                        $changed = true;
                    }
                }
                $out[] = ['item' => $item, 'src' => $i, 'parent' => $links[$i] ?? null];
                continue;
            }
            $out[] = ['item' => $item, 'src' => $i, 'parent' => null];
            if (!isset($parents[$i])) {
                continue;
            }
            $present = [];
            foreach ($childrenOf[$i] ?? [] as $child) {
                $present[(int) ($items[$child]['fee_type_id'] ?? 0)] = true;
            }
            foreach ($tpl['templates'][$parents[$i]] ?? [] as $template) {
                if (isset($present[$template['fee_type_id']])) {
                    continue;
                }
                $row = [
                    'item'   => self::newLine($item, $template, self::feeQuantity($item, $ratios[$i] ?? null), $vatPct, $ctx),
                    'src'    => null,
                    'parent' => $i,
                ];
                if ($append) {
                    $appended[] = $row;
                } else {
                    $out[] = $row;
                }
                $changed = true;
            }
        }
        if (!$changed) {
            return ['items' => $items, 'warnings' => $tpl['warnings'], 'changed' => false];
        }
        if ($append) {
            // Řádky dokladu zůstávají na svých pozicích (dimenze položek se váží na pořadí),
            // nové řádky příspěvků jdou na konec.
            $maxOrder = -1;
            foreach ($out as $pos => $row) {
                $maxOrder = max($maxOrder, is_array($row['item']) ? (int) ($row['item']['order_index'] ?? $pos) : $pos);
            }
            $result = array_map(static fn (array $row): mixed => $row['item'], $out);
            foreach ($result as $pos => $item) {
                if (is_array($item) && isset($out[$pos]['parent']) && $out[$pos]['parent'] !== null) {
                    $result[$pos]['parent_index'] = array_search($out[$pos]['parent'], array_column($out, 'src'), true);
                    unset($result[$pos]['parent_item_id']);
                }
            }
            foreach ($appended as $row) {
                $item = $row['item'];
                $item['order_index'] = ++$maxOrder;
                $item['parent_index'] = array_search($row['parent'], array_column($out, 'src'), true);
                $result[] = $item;
            }
            return ['items' => $result, 'warnings' => $tpl['warnings'], 'changed' => true];
        }

        $newIndex = [];
        foreach ($out as $pos => $row) {
            if ($row['src'] !== null) {
                $newIndex[$row['src']] = $pos;
            }
        }
        $result = [];
        foreach ($out as $pos => $row) {
            $item = $row['item'];
            if (is_array($item)) {
                $item['order_index'] = $pos;
                if ($row['parent'] !== null) {
                    $item['parent_index'] = $newIndex[$row['parent']];
                    unset($item['parent_item_id']);
                }
            }
            $result[] = $item;
        }
        return ['items' => $result, 'warnings' => $tpl['warnings'], 'changed' => true];
    }

    /**
     * {@see complete()} nad tělem požadavku na doklad (POST/PUT faktury). Editor posílá
     * `recycling_fees_auto: false` a řádky spravuje sám; bez položek v těle se nic nemění.
     *
     * @param array<string,mixed> $body tělo s vyřešeným `currency_id` (InvoiceDefaults)
     * @return array{0: array<string,mixed>, 1: list<string>} tělo, kódy upozornění
     */
    public function completeBody(int $supplierId, array $body, ?string $currencyCode): array
    {
        $auto = !array_key_exists('recycling_fees_auto', $body)
            || filter_var($body['recycling_fees_auto'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;
        unset($body['recycling_fees_auto']);
        if (!$auto || !isset($body['items']) || !is_array($body['items'])) {
            return [$body, []];
        }
        $result = $this->complete($supplierId, $body['items'], [
            'currency'           => $currencyCode,
            'exchange_rate'      => $body['exchange_rate'] ?? null,
            'rate_date'          => \MyInvoice\Support\ExchangeRateDate::forInvoice($body),
            'language'           => (string) ($body['language'] ?? 'cs'),
            'prices_include_vat' => !empty($body['prices_include_vat']),
            'reverse_charge'     => !empty($body['reverse_charge']),
        ]);
        if ($result['changed']) {
            $body['items'] = $result['items'];
        }
        return [$body, array_values(array_unique(array_column($result['warnings'], 'code')))];
    }

    /**
     * Index řádku zboží pro každý řádek příspěvku v payloadu. Vazba se předává indexem
     * v poli položek (`parent_index`, editor i {@see complete()}), nebo id uloženého řádku
     * (`parent_item_id`, round-trip z GET). Ukazovat smí jen na jiný řádek s cenou, který
     * sám příspěvkem není.
     *
     * @param array<int|string,mixed> $items
     * @return array<int,int> index řádku příspěvku => index řádku zboží
     */
    public static function parentIndexes(array $items): array
    {
        $items = array_values($items);
        $byId = [];
        foreach ($items as $i => $item) {
            if (is_array($item) && (int) ($item['id'] ?? 0) > 0) {
                $byId[(int) $item['id']] = $i;
            }
        }
        $isTarget = static fn (int $i): bool => isset($items[$i]) && is_array($items[$i])
            && (int) ($items[$i]['fee_type_id'] ?? 0) <= 0
            && !InvoiceItemKind::isText($items[$i])
            && ($items[$i]['item_kind'] ?? 'standard') !== 'discount';
        $links = [];
        foreach ($items as $i => $item) {
            if (!is_array($item) || (int) ($item['fee_type_id'] ?? 0) <= 0) {
                continue;
            }
            $index = $item['parent_index'] ?? null;
            if (is_int($index) || (is_string($index) && ctype_digit($index))) {
                if ((int) $index !== $i && $isTarget((int) $index)) {
                    $links[$i] = (int) $index;
                }
                continue;
            }
            $parentId = (int) ($item['parent_item_id'] ?? 0);
            if ($parentId > 0 && isset($byId[$parentId]) && $byId[$parentId] !== $i && $isTarget($byId[$parentId])) {
                $links[$i] = $byId[$parentId];
            }
        }
        return $links;
    }

    /**
     * Hodnoty sloupců {@see FEE_COLUMNS} z řádku payloadu nebo uloženého řádku.
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>|null null = řádek příspěvkem není
     */
    public static function feeColumns(array $item): ?array
    {
        $typeId = (int) ($item['fee_type_id'] ?? 0);
        if ($typeId <= 0) {
            return null;
        }
        $num = static fn (mixed $v, int $dp): ?float => is_numeric($v) ? round((float) $v, $dp) : null;
        $currency = strtoupper(trim((string) ($item['fee_rate_currency'] ?? '')));
        return [
            'fee_type_id'       => $typeId,
            'fee_rate_basis'    => ($item['fee_rate_basis'] ?? null) === 'kg' ? 'kg' : (($item['fee_rate_basis'] ?? null) === 'piece' ? 'piece' : null),
            'fee_weight_kg'     => $num($item['fee_weight_kg'] ?? null, 4),
            'fee_rate'          => $num($item['fee_rate'] ?? null, 4),
            'fee_rate_currency' => preg_match('/^[A-Z]{3}$/D', $currency) === 1 ? $currency : null,
            'fee_exchange_rate' => ($r = $num($item['fee_exchange_rate'] ?? null, 8)) !== null && $r > 0 ? $r : null,
        ];
    }

    /**
     * Přenese řádky příspěvků z jednoho dokladu na druhý (dobropis, kopie, konečná faktura
     * ze zálohy). Volá se po vložení zkopírovaných řádků; `$newIds` mapuje id zdrojového
     * řádku na id nového řádku.
     *
     * @param list<array<string,mixed>> $sourceItems řádky zdrojového dokladu (s `id`)
     * @param array<int,int> $newIds
     */
    public static function carry(Connection $db, array $sourceItems, array $newIds): void
    {
        if ($newIds === [] || !$db->hasColumn('invoice_items', 'fee_type_id')) {
            return;
        }
        $pdo = $db->pdo();
        $stmt = null;
        foreach ($sourceItems as $item) {
            $cols = self::feeColumns($item);
            $newId = $newIds[(int) ($item['id'] ?? 0)] ?? null;
            if ($cols === null || $newId === null) {
                continue;
            }
            $stmt ??= $pdo->prepare(
                'UPDATE invoice_items SET fee_type_id = ?, fee_rate_basis = ?, fee_weight_kg = ?, fee_rate = ?,
                        fee_rate_currency = ?, fee_exchange_rate = ?, parent_item_id = ?
                  WHERE id = ?'
            );
            $stmt->execute([...array_values($cols), $newIds[(int) ($item['parent_item_id'] ?? 0)] ?? null, $newId]);
        }
    }

    /**
     * Cena řádku příspěvku za jednotku v základu cen dokladu. V režimu „ceny s DPH" nese
     * cena řádku brutto (stejně jako cena ze skladu v editoru); přenesená daňová
     * povinnost zůstává bez DPH.
     *
     * @param array{unit_amount:float|int, amount_includes_vat:bool} $template
     */
    public static function rowUnitPrice(array $template, float $vatPercent, bool $pricesIncludeVat, bool $reverseCharge): float
    {
        $amount = (float) $template['unit_amount'];
        $includes = (bool) $template['amount_includes_vat'];
        $gross = $pricesIncludeVat && !$reverseCharge;
        if ($gross) {
            return round($includes ? $amount : $amount * (100 + $vatPercent) / 100, 4);
        }
        return round($includes ? $amount * 100 / (100 + $vatPercent) : $amount, 4);
    }

    public static function description(string $typeName, string $language): string
    {
        $label = $language === 'en' ? 'Recycling fee' : 'Recyklační příspěvek';
        $name = trim($typeName);
        if ($name === '') {
            return $label;
        }
        // Název typu, který označení už nese („Recyklační příspěvek – elektro"), se neopakuje.
        if ($language !== 'en' && (mb_stripos($name, 'recyklační příspěvek') === 0 || mb_stripos($name, 'příspěvek na recyklaci') === 0)) {
            return $name;
        }
        return $label . ': ' . $name;
    }

    /** @param array<string,mixed> $item */
    private static function isGoodsLine(array $item): bool
    {
        return (int) ($item['stock_item_id'] ?? 0) > 0
            && (int) ($item['fee_type_id'] ?? 0) <= 0
            && !InvoiceItemKind::isText($item)
            && ($item['item_kind'] ?? 'standard') !== 'discount';
    }

    /** @param array<string,mixed> $item */
    private static function hasParentLink(array $item): bool
    {
        $index = $item['parent_index'] ?? null;
        return (is_int($index) || (is_string($index) && ctype_digit($index))) || (int) ($item['parent_item_id'] ?? 0) > 0;
    }

    /**
     * Množství řádku příspěvku = množství zboží v základní jednotce karty, se znaménkem
     * (dobropis vrací i příspěvek).
     *
     * @param array<string,mixed> $parent
     * @param array{numerator:int, denominator:int}|null $ratio
     */
    private static function feeQuantity(array $parent, ?array $ratio): float
    {
        $qty = (string) ($parent['quantity'] ?? '1');
        if (!is_numeric($qty)) {
            $qty = '1';
        }
        return (float) StockUnitConverter::applyRatio($qty, (int) ($ratio['numerator'] ?? 1), (int) ($ratio['denominator'] ?? 1));
    }

    /**
     * @param array<string,mixed> $parent
     * @param array<string,mixed> $template
     * @param array<int,float> $vatPct
     * @param array<string,mixed> $ctx
     * @return array<string,mixed>
     */
    private static function newLine(array $parent, array $template, float $quantity, array $vatPct, array $ctx): array
    {
        $vatRateId = (int) ($parent['vat_rate_id'] ?? 0) ?: (int) ($template['fee_vat_rate_id'] ?? 0);
        $line = [
            'description'            => $template['description'],
            'quantity'               => $quantity,
            'unit'                   => $template['unit'] !== '' ? $template['unit'] : (string) ($parent['unit'] ?? 'ks'),
            'unit_price_without_vat' => self::rowUnitPrice(
                $template,
                $vatPct[$vatRateId] ?? 0.0,
                !empty($ctx['prices_include_vat']),
                !empty($ctx['reverse_charge']),
            ),
            'vat_rate_id'            => $vatRateId,
            'item_kind'              => 'standard',
        ];
        foreach (self::FEE_COLUMNS as $col) {
            $line[$col] = $template[$col];
        }
        // Daňové zařazení řádku zboží platí i pro příspěvek (součást úplaty za zboží).
        foreach ($parent as $key => $value) {
            if ($key === 'vat_classification_code' || $key === 'warehouse_id' || str_starts_with((string) $key, 'oss_')
                || $key === 'accrual_from' || $key === 'accrual_to') {
                $line[$key] = $value;
            }
        }
        unset($line['warehouse_id']);
        return $line;
    }

    /**
     * @param list<int> $ids
     * @return array<int,float>
     */
    private function vatPercents(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, rate_percent FROM vat_rates WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        $stmt->execute($ids);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[(int) $r['id']] = (float) $r['rate_percent'];
        }
        return $out;
    }

    private function rateToCzk(int $supplierId, string $currency, string $date): ?float
    {
        $resolved = $this->rates->resolveFor($supplierId, $currency, $date);
        return $resolved !== null && (float) $resolved['rate'] > 0 ? (float) $resolved['rate'] : null;
    }
}
