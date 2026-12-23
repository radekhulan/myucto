<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\Approval;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Repository\DimensionRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionDefaults;
use PDO;

/**
 * Které hodnoty dimenzí musí přijatý doklad schválit a za jakou částku.
 *
 * Dimenze položky se skládají stejně jako při zaúčtování
 * ({@see \MyInvoice\Service\Accounting\Dimension\DimensionStamper}, kontrola
 * {@see \MyInvoice\Service\PurchaseInvoice\Review\RequiredDimensionReviewCheck}):
 * položka (hodnota nebo rozpad) > produkt (> kategorie) > hlavička dokladu (hodnota
 * nebo rozpad) > zakázka > dodavatel. Hodnoty pravidel podle účtu se nepoužijí —
 * vznikají až v zaúčtování, které schválení předchází.
 *
 * Částka hodnoty = součet základů položek (bez DPH) s touto hodnotou, u rozpadu
 * jejich podíl; doklad bez položek nese celý základ v hlavičce. Přepočet na Kč
 * kurzem dokladu (Kč = 1). Doklad v cizí měně bez kurzu nejde ocenit — limit se
 * u něj neuplatní (schvaluje se vždy), ať ho neprokázaná částka nepustí bez schválení.
 *
 * Neschvaluje se: hodnota bez schvalovatele (odpovědné osoby), daňový doklad k přijaté platbě (záloha už prošla schválením
 * jako zálohová faktura) a hodnota s nulovým nebo záporným základem (dobropis
 * náklad nezvyšuje).
 */
final class PurchaseApprovalRequirements
{
    private const SKIPPED_KINDS = ['tax_document'];

    public function __construct(private readonly Connection $db) {}

    /**
     * Typy dimenzí firmy se zapnutým schvalováním (jen aktivní, jen se zapnutou
     * sekcí Dimenze). Prázdné pole = schvalování je vypnuté.
     *
     * @return array<int,array{id:int, name:string, threshold:float}>
     */
    public function approvalTypes(int $supplierId): array
    {
        $dimRepo = new DimensionRepository($this->db);
        if (!$dimRepo->enabled($supplierId)) {
            return [];
        }
        [$vis, $params] = $dimRepo->visibleSql($supplierId, 't');
        $stmt = $this->db->pdo()->prepare(
            "SELECT t.id, t.name, t.approval_threshold FROM dimension_types t
              WHERE {$vis} AND t.is_active = 1 AND t.requires_approval = 1"
        );
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['id']] = [
                'id' => (int) $r['id'],
                'name' => (string) $r['name'],
                'threshold' => $r['approval_threshold'] !== null ? (float) $r['approval_threshold'] : 0.0,
            ];
        }
        return $out;
    }

    /**
     * @return list<array{type_id:int, type_name:string, value_id:int, value_code:string, value_name:string,
     *                    approver_user_id:int, approver_name:?string, approver_email:?string, amount_czk:float}>
     */
    public function forInvoice(int $supplierId, int $invoiceId): array
    {
        $types = $this->approvalTypes($supplierId);
        if ($types === []) return [];

        $facts = $this->invoiceFacts($supplierId, $invoiceId, array_keys($types));
        return $facts === null ? [] : $this->legacyRequirements($types, $facts);
    }

    /**
     * Efektivní dimenze se počítají jen jednou pro nové i stávající schvalování.
     * Bez zadaných typů vrací i podklady pro nezávislé otisky dokladu a jeho částí.
     *
     * @param ?list<int> $legacyTypes
     * @return ?array{invoice:array<string,mixed>,items:array,amounts:array,values:array,scopes:array,rate:float,rate_known:bool}
     */
    public function invoiceFacts(int $supplierId, int $invoiceId, ?array $legacyTypes = null): ?array
    {
        $material = $legacyTypes === null;
        $pdo = $this->db->pdo();
        $materialColumns = $material
            ? ', pi.currency_id, pi.issue_date, pi.tax_date, pi.due_date, pi.total_vat, pi.total_with_vat,
                 pi.amount_to_pay, pi.rounding, pi.advance_paid_amount, pi.vendor_snapshot, pi.vendor_invoice_number,
                 pi.payment_account_number, pi.payment_bank_code, pi.payment_iban, pi.payment_bic,
                 pi.payment_variable_symbol, pi.payment_constant_symbol, pi.payment_method,
                 pi.reverse_charge, pi.prices_include_vat, pi.pdf_path, pi.pdf_uploaded_at,
                 pi.created_by, pi.parent_purchase_invoice_id'
            : '';
        $stmt = $pdo->prepare(
            'SELECT pi.id, pi.vendor_id, pi.project_id, pi.document_kind, pi.exchange_rate, pi.total_without_vat,
                    cur.code AS currency' . $materialColumns . '
               FROM purchase_invoices pi
               JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pi.id = ? AND pi.supplier_id = ?'
        );
        $stmt->execute([$invoiceId, $supplierId]);
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($inv === false || (!$material && in_array((string) $inv['document_kind'], self::SKIPPED_KINDS, true))) {
            return null;
        }

        $rate = 1.0;
        $rateKnown = true;
        if ((string) $inv['currency'] !== 'CZK') {
            $r = $inv['exchange_rate'] !== null ? (float) $inv['exchange_rate'] : 0.0;
            if ($r > 0) {
                $rate = $r;
            } else {
                $rateKnown = false;
            }
        }

        $lineColumns = $material
            ? ', pii.description, pii.quantity, pii.unit, pii.unit_price_without_vat, pii.vat_rate_snapshot,
                 pii.total_vat, pii.total_with_vat, pii.vat_classification_code'
            : '';
        $items = $pdo->prepare(
            'SELECT pii.stock_item_id, pii.total_without_vat' . $lineColumns . '
               FROM purchase_invoice_items pii
               JOIN purchase_invoices pi ON pi.id = pii.purchase_invoice_id AND pi.supplier_id = ?
              WHERE pii.purchase_invoice_id = ?
              ORDER BY pii.order_index, pii.id'
        );
        $items->execute([$supplierId, $invoiceId]);
        $items = $items->fetchAll(PDO::FETCH_ASSOC);

        $assignments = new DimensionAssignmentRepository($this->db);
        $own = $assignments->documentDimensions($supplierId, 'purchase_invoice', $invoiceId);
        $splits = $assignments->documentSplits($supplierId, 'purchase_invoice', $invoiceId);
        $defaults = new DimensionDefaults($this->db);
        $party = $defaults->resolve(
            $supplierId,
            $inv['vendor_id'] !== null ? (int) $inv['vendor_id'] : null,
            $inv['project_id'] !== null ? (int) $inv['project_id'] : null,
        )['header'];
        $header = DimensionDefaults::layer([
            ['header' => $own['header'], 'splits' => $splits[0] ?? []],
            ['header' => $party, 'splits' => []],
        ]);
        $products = $defaults->forProducts($supplierId, array_map(static fn (array $r): int => (int) ($r['stock_item_id'] ?? 0), $items));

        /** @var array<int,array<int,float>> $amounts typ => hodnota => základ v měně dokladu */
        $amounts = [];
        $scopes = [];
        $add = static function (int $typeId, array $shares, float $base, ?string $line) use (&$amounts, &$scopes): void {
            foreach ($shares as $valueId => $share) {
                $amounts[$typeId][(int) $valueId] = ($amounts[$typeId][(int) $valueId] ?? 0.0) + $base * (float) $share;
                if ($line !== null) $scopes[(int) $valueId][] = [$line, (float) $share];
            }
        };
        $typeIds = $legacyTypes ?? self::resolvedTypes($own, $splits, $header, $products);
        $lineHashes = $material ? array_map(self::fingerprint(...), $items) : [];
        foreach ($typeIds as $typeId) {
            if ($items === []) {
                $shares = self::shares($typeId, $header['header'], $header['splits']);
                if ($shares !== null) {
                    $add(
                        $typeId, $shares, (float) $inv['total_without_vat'],
                        $material ? self::fingerprint([$inv['total_without_vat'], $inv['total_vat'], $inv['total_with_vat']]) : null,
                    );
                }
                continue;
            }
            foreach ($items as $i => $row) {
                $itemNo = $i + 1;
                $product = $products[(int) ($row['stock_item_id'] ?? 0)]['header'] ?? [];
                $shares = self::shares($typeId, $own['items'][$itemNo] ?? [], $splits[$itemNo] ?? [])
                    ?? (isset($product[$typeId]) ? [(int) $product[$typeId] => 1.0] : null)
                    ?? self::shares($typeId, $header['header'], $header['splits']);
                if ($shares !== null) {
                    $add($typeId, $shares, (float) $row['total_without_vat'], $lineHashes[$i] ?? null);
                }
            }
        }
        $valueIds = [];
        foreach ($amounts as $byValue) {
            array_push($valueIds, ...array_keys($byValue));
        }
        $values = $this->dimensionFacts($supplierId, $valueIds);

        return [
            'invoice' => $inv, 'items' => $items, 'amounts' => $amounts, 'values' => $values,
            'scopes' => $scopes, 'rate' => $rate, 'rate_known' => $rateKnown,
        ];
    }

    public function legacyRequirements(array $types, array $facts): array
    {
        if (in_array((string) $facts['invoice']['document_kind'], self::SKIPPED_KINDS, true)) return [];

        $out = [];
        foreach ($facts['amounts'] as $typeId => $byValue) {
            if (!isset($types[$typeId])) continue;
            $threshold = $types[$typeId]['threshold'];
            foreach ($byValue as $valueId => $base) {
                $value = $facts['values'][$valueId] ?? null;
                // Schvaluje se jen hodnota, která má schvalovatele; bez něj doklad projde bez schválení.
                if ($value === null || $value['type_id'] !== $typeId || $value['approver_user_id'] === null) {
                    continue;
                }
                $czk = round($base * $facts['rate'], 2);
                if ($czk <= 0.0) {
                    continue;
                }
                if ($facts['rate_known'] && $threshold > 0 && $czk < $threshold) {
                    continue;
                }
                $out[] = [
                    'type_id' => $typeId,
                    'type_name' => $types[$typeId]['name'],
                    'value_id' => $valueId,
                    'value_code' => $value['code'],
                    'value_name' => $value['name'],
                    'approver_user_id' => $value['approver_user_id'],
                    'approver_name' => $value['approver_name'],
                    'approver_email' => $value['approver_email'],
                    'amount_czk' => $czk,
                ];
            }
        }
        usort($out, static fn (array $a, array $b): int => [$a['type_id'], $a['value_code']] <=> [$b['type_id'], $b['value_code']]);
        return $out;
    }

    /** @return list<int> */
    private static function resolvedTypes(array $own, array $splits, array $header, array $products): array
    {
        $types = $header['header'] + $header['splits'];
        foreach ($own['items'] as $values) $types += $values;
        foreach ($splits as $values) $types += $values;
        foreach ($products as $product) $types += $product['header'];
        $ids = array_keys($types);
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    public static function fingerprint(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * Hodnota nebo rozpad typu na jedné vrstvě; null = vrstva typ nenese.
     *
     * @param array<int,int> $dims typ => hodnota
     * @param array<int,array<int,float>> $splits typ => hodnota => podíl
     * @return array<int,float>|null hodnota => podíl
     */
    private static function shares(int $typeId, array $dims, array $splits): ?array
    {
        if (isset($dims[$typeId])) {
            return [(int) $dims[$typeId] => 1.0];
        }
        if (!empty($splits[$typeId])) {
            return $splits[$typeId];
        }
        return null;
    }

    /**
     * Hodnoty se schvalovatelem. Neaktivní uživatel schvalovat nemůže — hodnota se
     * pak tváří jako bez schvalovatele, ať doklad neuvízne u někoho, kdo se už
     * nepřihlásí.
     *
     * @param list<int> $ids
     * @return array<int,array{type_id:int, code:string, name:string, active:bool, approver_user_id:?int, approver_name:?string, approver_email:?string}>
     */
    public function dimensionFacts(int $supplierId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        [$vis, $params] = (new DimensionRepository($this->db))->visibleSql($supplierId, 'v');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT v.id, v.type_id, v.code, v.name, (v.is_active = 1 AND t.is_active = 1) AS active,
                    u.id AS user_id, u.name AS user_name, u.email AS user_email
               FROM dimension_values v
               JOIN dimension_types t ON t.id = v.type_id
          LEFT JOIN users u ON u.id = v.responsible_user_id AND u.is_active = 1
              WHERE v.id IN ({$marks}) AND {$vis}"
        );
        $stmt->execute([...$ids, ...$params]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['id']] = [
                'type_id' => (int) $r['type_id'],
                'code' => (string) $r['code'],
                'name' => (string) $r['name'],
                'active' => (bool) $r['active'],
                'approver_user_id' => $r['user_id'] !== null ? (int) $r['user_id'] : null,
                'approver_name' => $r['user_id'] !== null ? (string) ($r['user_name'] ?: $r['user_email']) : null,
                'approver_email' => $r['user_id'] !== null ? (string) $r['user_email'] : null,
            ];
        }
        return $out;
    }
}
