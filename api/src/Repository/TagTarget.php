<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

/**
 * Vazební tabulka s FK na konkrétní druh záznamu. Druh záznamu je zároveň kategorie
 * štítku (`entity_tag_categories.category`): štítek se nabízí jen u záznamů svých kategorií.
 */
enum TagTarget: string
{
    case RecurringTemplate = 'recurring_template_tags';
    case Invoice = 'invoice_tags';
    case Client = 'client_tags';
    case SalesQuote = 'sales_quote_tags';
    case Project = 'project_tags';

    public function entityTable(): string
    {
        return match ($this) {
            self::RecurringTemplate => 'recurring_invoice_templates',
            self::Invoice => 'invoices',
            self::Client => 'clients',
            self::SalesQuote => 'sales_quotes',
            self::Project => 'projects',
        };
    }

    /** Hodnota `entity_tag_categories.category` a klíč kategorie ve veřejném API. */
    public function category(): string
    {
        return match ($this) {
            self::RecurringTemplate => 'recurring',
            self::Invoice => 'invoices',
            self::Client => 'clients',
            self::SalesQuote => 'sales_quotes',
            self::Project => 'projects',
        };
    }

    public static function fromCategory(string $category): ?self
    {
        foreach (self::cases() as $case) {
            if ($case->category() === $category) return $case;
        }
        return null;
    }

    /** @return list<string> */
    public static function categories(): array
    {
        return array_map(static fn (self $case) => $case->category(), self::cases());
    }

    /**
     * Zamkne vlastníka štítků ve firmě. Zakázka firmu nenese, patří jí přes klienta.
     * Parametry: supplier_id, id.
     */
    public function ownerLockSql(): string
    {
        return match ($this) {
            self::Project => 'SELECT p.id FROM projects p JOIN clients c ON c.id = p.client_id
                              WHERE c.supplier_id = ? AND p.id = ? FOR UPDATE',
            default => "SELECT id FROM {$this->entityTable()} WHERE supplier_id = ? AND id = ? FOR UPDATE",
        };
    }
}
