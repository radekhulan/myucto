<?php

declare(strict_types=1);

namespace MyInvoice\Service\Import;

use MyInvoice\Service\Invoice\InvoiceItemKind;
use MyInvoice\Infrastructure\Database\Connection;

/**
 * Doplnění výstupu AI vytěžení, kterému chybí údaj, bez kterého by doklad nešel založit.
 *
 * Doklad se raději vytěží částečně s upozorněním, než aby se odmítl celý: koncept vždy
 * kontroluje účetní, kdežto odmítnutý soubor musí zadat ručně celý. Doplňuje se jen to,
 * co jde odvodit z dokladu (cena z řádkové částky, měna firmy, položka z celkové částky),
 * a každé doplnění vrací upozornění, které se ukáže u konceptu.
 *
 * Datum vystavení doplňuje {@see AiPdfExtractor::withIssueDateFallback()}.
 */
final class AiExtractedDocumentCompletion
{
    public function __construct(private readonly Connection $db) {}

    /**
     * @param array<string,mixed> $data výstup AI (po ořezu délek)
     * @return array{data:array<string,mixed>, warnings:list<string>}
     */
    public function complete(int $supplierId, array $data): array
    {
        $warnings = [];
        // Výstup bez jediné částky (jen IČO, prázdná stránka, výpis omylem poslaný jako doklad)
        // není částečně vytěžený doklad, ale slabé vytěžení: nechá se odmítnout, aby se zkusil
        // silnější model a nevznikl prázdný koncept.
        if (!self::hasAmount($data)) {
            return ['data' => $data, 'warnings' => []];
        }

        $currency = strtoupper(trim((string) ($data['currency'] ?? '')));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            $data['currency'] = $this->defaultCurrency($supplierId);
            $warnings[] = sprintf('Na dokladu jsme nenašli měnu, nastavili jsme %s. Zkontrolujte měnu podle originálu.', $data['currency']);
        }

        $items = isset($data['items']) && is_array($data['items']) ? array_values(array_filter($data['items'], 'is_array')) : [];
        foreach ($items as $i => $item) {
            if (self::isUnpricedText($item)) {
                $items[$i] = InvoiceItemKind::normalize(['item_kind' => InvoiceItemKind::TEXT, 'description' => $item['description']]);
            }
        }
        if (!InvoiceItemKind::hasAmountLine($items)) {
            $rate = self::mainVatRate($data);
            $base = self::number($data['total_without_vat'] ?? null);
            $gross = self::number($data['total_with_vat'] ?? null);
            if ($base === null && $gross !== null) {
                $base = round($gross * 100 / (100 + $rate), 2);
            }
            $items[] = [
                'description' => 'Doklad bez rozpoznaných položek',
                'quantity' => 1,
                'unit_price_without_vat' => $base ?? 0,
                'vat_rate' => $rate,
            ];
            $warnings[] = 'AI nepřečetla položky dokladu, založili jsme jednu položku s celkovou částkou. Doplňte položky a sazbu DPH podle originálu.';
        }

        foreach ($items as $i => $item) {
            if (InvoiceItemKind::isText($item)) continue;
            $n = $i + 1;
            if (trim((string) ($item['description'] ?? '')) === '') {
                $item['description'] = 'Položka ' . $n;
                $warnings[] = "Položka {$n} nemá na dokladu čitelný popis, doplňte ho podle originálu.";
            }
            $quantity = self::number($item['quantity'] ?? null);
            if ($quantity === null) {
                $item['quantity'] = $quantity = 1.0;
            }
            if (self::number($item['unit_price_without_vat'] ?? null) === null) {
                $lineTotal = self::number($item['line_total_without_vat'] ?? null);
                if ($lineTotal !== null && $quantity != 0.0) {
                    $item['unit_price_without_vat'] = round($lineTotal / $quantity, 6);
                } else {
                    $item['unit_price_without_vat'] = 0;
                    $warnings[] = "Položka {$n} nemá na dokladu čitelnou cenu, nastavili jsme 0. Doplňte cenu podle originálu.";
                }
            }
            $items[$i] = $item;
        }
        $data['items'] = $items;

        return ['data' => $data, 'warnings' => $warnings];
    }

    /** AI z dokladu přečetla aspoň jednu částku: cenu nebo řádkovou částku položky, nebo celkovou částku. */
    public static function hasAmount(array $data): bool
    {
        foreach (['total_without_vat', 'total_with_vat'] as $key) {
            if (self::number($data[$key] ?? null) !== null) return true;
        }
        foreach ((array) ($data['items'] ?? []) as $item) {
            if (!is_array($item) || self::isUnpricedText($item)) continue;
            if (self::number($item['unit_price_without_vat'] ?? null) !== null || self::number($item['line_total_without_vat'] ?? null) !== null) {
                return true;
            }
        }
        return false;
    }

    private static function isUnpricedText(array $item): bool
    {
        if (!is_string($item['description'] ?? null) || trim($item['description']) === '') return false;
        foreach (['quantity', 'duration_minutes', 'unit_price_without_vat', 'line_total_without_vat', 'line_total_with_vat'] as $field) {
            if ((self::number($item[$field] ?? null) ?? 0.0) !== 0.0) return false;
        }
        return true;
    }

    private function defaultCurrency(int $supplierId): string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT code FROM currencies WHERE supplier_id = ? AND is_active = 1 ORDER BY is_default DESC, id ASC LIMIT 1'
        );
        $stmt->execute([$supplierId]);
        $code = $stmt->fetchColumn();
        return is_string($code) && $code !== '' ? strtoupper($code) : 'CZK';
    }

    /** Sazba s největším základem z rekapitulace DPH, jinak 0. */
    private static function mainVatRate(array $data): float
    {
        $best = null;
        foreach ((array) ($data['vat_recap'] ?? []) as $row) {
            if (!is_array($row)) continue;
            $base = self::number($row['base'] ?? $row['base_amount'] ?? null) ?? 0.0;
            $rate = self::number($row['rate'] ?? $row['vat_rate'] ?? null);
            if ($rate !== null && ($best === null || $base > $best[0])) {
                $best = [$base, $rate];
            }
        }
        return $best[1] ?? 0.0;
    }

    private static function number(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) return (float) $value;
        if (is_string($value) && is_numeric(trim($value))) return (float) trim($value);
        return null;
    }
}
