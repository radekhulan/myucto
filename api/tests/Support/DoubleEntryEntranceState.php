<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support;

use PDO;

/**
 * Stav firmy po vstupu do podvojného účetnictví
 * ({@see \MyInvoice\Service\Supplier\SupplierInitializer::enterDoubleEntry()}): automatické
 * účtování faktur, preset a řádky Automatiky účtování, forma zápisu a osnova. Všechny cesty
 * přechodu (zřízení firmy, přepnutí v Nastavení, aktivační průvodce) musí skončit stejně.
 */
final class DoubleEntryEntranceState
{
    /** @return array<string,mixed> */
    public static function of(PDO $pdo, int $supplierId): array
    {
        $supplier = $pdo->prepare('SELECT accounting_mode, auto_post_invoices, auto_post_purchases FROM supplier WHERE id = ?');
        $supplier->execute([$supplierId]);
        $row = (array) $supplier->fetch(PDO::FETCH_ASSOC);

        $level = $pdo->prepare('SELECT automation_level FROM accounting_supplier_settings WHERE supplier_id = ?');
        $level->execute([$supplierId]);

        $policy = $pdo->prepare('SELECT operation_type, level FROM auto_posting_policy WHERE supplier_id = ? ORDER BY operation_type');
        $policy->execute([$supplierId]);

        $forms = $pdo->prepare('SELECT entry_form FROM accounting_entry_form_history WHERE supplier_id = ? ORDER BY valid_from, id');
        $forms->execute([$supplierId]);

        $chart = $pdo->prepare('SELECT COUNT(*) FROM chart_of_accounts WHERE supplier_id = ?');
        $chart->execute([$supplierId]);

        return [
            'accounting_mode' => (string) ($row['accounting_mode'] ?? ''),
            'auto_post_invoices' => (int) ($row['auto_post_invoices'] ?? 0),
            'auto_post_purchases' => (int) ($row['auto_post_purchases'] ?? 0),
            'automation_level' => $level->fetchColumn() ?: null,
            'policy' => $policy->fetchAll(PDO::FETCH_KEY_PAIR),
            'entry_forms' => array_map('strval', $forms->fetchAll(PDO::FETCH_COLUMN)),
            'chart_seeded' => (int) $chart->fetchColumn() > 0,
        ];
    }
}
