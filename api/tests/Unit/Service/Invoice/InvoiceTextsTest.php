<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Invoice;

use MyInvoice\Service\Invoice\InvoiceTexts;
use PHPUnit\Framework\TestCase;

/** Popis faktury (#522): normalizace, placeholdery ze šablony a kontrola šablony. */
final class InvoiceTextsTest extends TestCase
{
    public function testDescriptionIsTrimmedSingleLineAndEmptyIsNull(): void
    {
        self::assertSame('Hosting leden', InvoiceTexts::description("  Hosting\r\n  leden  "));
        self::assertNull(InvoiceTexts::description('   '));
        self::assertNull(InvoiceTexts::description(null));
        self::assertSame(str_repeat('ž', 255), InvoiceTexts::description(str_repeat('ž', 255)));
    }

    public function testTooLongOrNonTextDescriptionIsRejected(): void
    {
        foreach ([str_repeat('x', 256), ['pole'], true] as $value) {
            try {
                InvoiceTexts::description($value);
                self::fail('Hodnota měla být odmítnuta: ' . json_encode($value));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTemplateDescriptionResolvesPeriodPlaceholders(): void
    {
        $ref = new \DateTimeImmutable('2026-01-31');

        self::assertSame('Správa webové aplikace 2026/Q1', InvoiceTexts::descriptionFromTemplate('Správa webové aplikace {YYYY}/Q{Q}', $ref, 'cs'));
        self::assertSame('Hosting leden 2026', InvoiceTexts::descriptionFromTemplate('Hosting {MMMM} {YYYY}', $ref, 'cs'));
        self::assertSame('Hosting January 2026', InvoiceTexts::descriptionFromTemplate('Hosting {MMMM} {YYYY}', $ref, 'en'));
        self::assertSame('Podpora 1. 1. 2026 – 31. 1. 2026', InvoiceTexts::descriptionFromTemplate('Podpora {BOM} – {EOM}', $ref, 'cs'));
        self::assertNull(InvoiceTexts::descriptionFromTemplate(null, $ref, 'cs'));
        self::assertNull(InvoiceTexts::descriptionFromTemplate('  ', $ref, 'cs'));
    }

    public function testResolvedTemplateDescriptionIsCutToColumnWidth(): void
    {
        $template = str_repeat('a', 240) . ' {DATE} {DATE}';

        $text = InvoiceTexts::descriptionFromTemplate($template, new \DateTimeImmutable('2026-12-31'), 'cs');

        self::assertSame(InvoiceTexts::DESCRIPTION_MAX, mb_strlen((string) $text));
    }

    public function testInternalNoteKeepsLinesAndLimitsLength(): void
    {
        self::assertSame("Řádek 1\nŘádek 2", InvoiceTexts::internalNote("  Řádek 1\nŘádek 2  "));
        self::assertNull(InvoiceTexts::internalNote(''));
        self::assertSame(str_repeat('ž', 5000), InvoiceTexts::internalNote(str_repeat('ž', 5000)));
        $this->expectException(\InvalidArgumentException::class);
        InvoiceTexts::internalNote(str_repeat('x', 5001));
    }

    public function testWithoutInternalDropsOnlyInternalTexts(): void
    {
        self::assertSame(
            ['id' => 7, 'note_below_items' => 'Pro zákazníka'],
            InvoiceTexts::withoutInternal(['id' => 7, 'note_below_items' => 'Pro zákazníka', 'invoice_description' => 'Popis', 'internal_note' => 'Tajné']),
        );
    }

    public function testTemplateRejectsUnknownPlaceholderAndLength(): void
    {
        self::assertSame([], InvoiceTexts::templateDescriptionErrors('Hosting {MMMM} {YYYY}'));
        self::assertSame([], InvoiceTexts::templateDescriptionErrors(null));
        self::assertNotSame([], InvoiceTexts::templateDescriptionErrors('Hosting {MMM} {YYYY}'));
        self::assertNotSame([], InvoiceTexts::templateDescriptionErrors(str_repeat('x', 256)));
    }
}
