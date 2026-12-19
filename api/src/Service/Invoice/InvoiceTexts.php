<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

use DateTimeImmutable;
use MyInvoice\Infrastructure\Database\Connection;

/**
 * Volitelné interní texty vydané faktury.
 *
 * - `invoice_description` (#522): krátký popis faktury do 255 znaků. V seznamu faktur
 *   se ukazuje pod odběratelem místo zakázky a hledá se podle něj. Na PDF, e-mail
 *   ani do ISDOC nejde. Šablona pravidelné fakturace ho nese s placeholdery období
 *   ({@see DescriptionPlaceholders}), do faktury jde vyhodnocený text.
 *
 * Prázdný text je vždy null, takže doklad bez popisu vypadá jako dosud.
 */
final class InvoiceTexts
{
    public const DESCRIPTION_MAX = 255;

    /** @throws \InvalidArgumentException */
    public static function description(mixed $value): ?string
    {
        $text = self::text($value, 'Popis faktury');
        if ($text === null) {
            return null;
        }
        // Krátký popisek pro seznam: konce řádků by v buňce seznamu nebyly vidět.
        $text = trim((string) preg_replace('/\s*[\r\n]+\s*/u', ' ', $text));
        if (mb_strlen($text) > self::DESCRIPTION_MAX) {
            throw new \InvalidArgumentException('Popis faktury může mít nejvýše ' . self::DESCRIPTION_MAX . ' znaků.');
        }
        return $text === '' ? null : $text;
    }

    /**
     * Popis faktury ze šablony pravidelné fakturace: placeholdery období vůči stejnému
     * referenčnímu datu jako popisy položek. Delší výsledek (název měsíce, celé datum)
     * se zkrátí na šířku sloupce, šablona sama zůstává beze změny.
     */
    public static function descriptionFromTemplate(mixed $template, DateTimeImmutable $ref, string $lang): ?string
    {
        if (!is_string($template) || trim($template) === '') {
            return null;
        }
        $text = trim(DescriptionPlaceholders::apply(trim($template), $ref, $lang));
        if ($text === '') {
            return null;
        }
        return mb_substr($text, 0, self::DESCRIPTION_MAX);
    }

    /**
     * Popis ve šabloně: délka i neznámé tokeny (překlep jako {MMM}) se odmítnou už při
     * uložení, ať se neobjeví v popisu každé vygenerované faktury.
     *
     * @return list<string> chybové hlášky (prázdné = v pořádku)
     */
    public static function templateDescriptionErrors(mixed $value): array
    {
        try {
            $text = self::description($value);
        } catch (\InvalidArgumentException $e) {
            return [$e->getMessage()];
        }
        if ($text === null) {
            return [];
        }
        $unknown = DescriptionPlaceholders::unknownTokens($text);
        return $unknown === []
            ? []
            : ['Popis faktury obsahuje neznámý zástupný znak ' . implode(', ', $unknown) . '.'];
    }

    /**
     * Přenese popis na doklad vzniklý z jiného dokladu (konečná faktura ze zálohy,
     * dobropis, daňový doklad k platbě). Doklad bez popisu nic nezapisuje.
     *
     * @param array<string,mixed> $source
     */
    public static function carryDescription(Connection $db, int $targetId, array $source): void
    {
        $text = $source['invoice_description'] ?? null;
        if (!is_string($text) || trim($text) === '' || !$db->hasColumn('invoices', 'invoice_description')) {
            return;
        }
        $db->pdo()->prepare('UPDATE invoices SET invoice_description = ? WHERE id = ?')->execute([$text, $targetId]);
    }

    /** @throws \InvalidArgumentException */
    private static function text(mixed $value, string $label): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new \InvalidArgumentException($label . ' musí být text.');
        }
        $text = trim((string) $value);
        if ($text !== '' && !mb_check_encoding($text, 'UTF-8')) {
            throw new \InvalidArgumentException($label . ' musí být text v UTF-8.');
        }
        return $text === '' ? null : $text;
    }
}
