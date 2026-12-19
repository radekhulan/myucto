<?php

declare(strict_types=1);

namespace MyInvoice\Service\Supplier;

/**
 * Zápis v obchodním rejstříku v jazyce dokladu (#486).
 *
 * Anglický doklad tiskne `commercial_register_en`, je-li vyplněné; jinak, stejně jako
 * český doklad, české znění z `commercial_register`. Šablony PDF i veřejné náhledy čtou
 * dál jen `commercial_register`, proto se anglické znění dosadí do něj. ISDOC tuto
 * záměnu nedělá a nese vždy české znění.
 */
final class SupplierCommercialRegister
{
    /**
     * @param array<string,mixed> $supplier
     * @return array<string,mixed>
     */
    public static function forLanguage(array $supplier, ?string $language): array
    {
        if ($language !== 'en') {
            return $supplier;
        }
        $english = trim((string) ($supplier['commercial_register_en'] ?? ''));
        if ($english !== '') {
            $supplier['commercial_register'] = $english;
        }
        return $supplier;
    }
}
