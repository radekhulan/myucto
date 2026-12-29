<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Document;

use DomainException;
use MyInvoice\Service\Payroll\PayrollTaxpayerDeclarationPdf;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;

final class PayrollTaxpayerDeclarationPdfTest extends TestCase
{
    #[DataProvider('patterns')]
    public function testOfficialPagesWithPersonalDataAndExplicitClaims(int $year, int $pattern, int $markCount): void
    {
        $person = self::person();
        $person['claims'] = [
            'basic' => true,
            'disability' => $year === 2026 ? 'first_second' : 'third',
            'ztp_p' => true,
            'student' => $year === 2027,
            'children' => [['id' => 1, 'order' => 1], ['id' => 2, 'order' => 0]],
        ];
        $renderer = new PayrollTaxpayerDeclarationPdf();
        $parser = new Parser();
        $bytes = $renderer->render($person, $year, 8, 12);
        self::assertStringStartsWith('%PDF-', $bytes);
        self::assertSame($pattern, PayrollTaxpayerDeclarationPdf::patternForYear($year));

        $pages = $parser->parseContent($bytes)->getPages();
        self::assertCount(2, $pages);
        $firstPage = $pages[0]->getText();
        foreach ([
            "vzor č. {$pattern}",
            "08–12/{$year}",
            'Řehořová-Švihovská',
            'Lívia Beáta',
            '04.04.1991',
            'Příliš žluťoučký kůň s.r.o.',
            'Účetní 15, 123 46 Přerov',
            'Nábřeží leteckých oprav',
            '46/3, Bystřice pod Hostýnem',
            '123 45',
            'Průkaz totožnosti ID ŽŮ-31',
            'Slovensko',
            'TIN-EXAMPLE-121',
            'Šárka',
            'Označená',
            'Bedřich',
        ] as $value) {
            self::assertStringContainsString($value, $firstPage);
        }
        self::assertMatchesRegularExpression('/Šárka[^\n]*\b1\.\s+X\s+X/u', $firstPage);
        self::assertMatchesRegularExpression('/Bedřich[^\n]*CHILD-DEMO-2\s+N(?:\n|\s*\z)/u', $firstPage);
        self::assertStringNotContainsString('Nezvolená', $firstPage);
        self::assertStringNotContainsString('Interně uložený podpis', $firstPage);

        if ($pattern === 28) {
            self::assertStringContainsString('Výstavná ulica 55, 995 11 Bratislava', $firstPage);
            self::assertStringContainsString('01.05.2007', $firstPage);
            self::assertStringContainsString('Slevu na studenta', $firstPage);
        } else {
            self::assertStringNotContainsString('Výstavná ulica', $firstPage);
            self::assertStringNotContainsString('01.05.2007', $firstPage);
            self::assertStringNotContainsString('Slevu na studenta', $firstPage);
        }

        $identityOnly = $parser->parseContent($renderer->render(self::person(), $year, 1, 12))->getPages();
        $identityText = $identityOnly[0]->getText();
        self::assertStringContainsString((string) $year, $identityText);
        self::assertStringNotContainsString('Šárka', $identityText);
        self::assertStringNotContainsString('Bedřich', $identityText);
        self::assertSame(0, preg_match_all('/^X$/m', $identityText));
        self::assertSame($markCount, preg_match_all('/^X$/m', $firstPage));
        self::assertSame($identityOnly[1]->getText(), $pages[1]->getText());
        self::assertStringContainsString('Podpisová část', $pages[1]->getText());
        self::assertStringNotContainsString('Interně uložený podpis', $pages[1]->getText());
        self::assertStringNotContainsString('2090', $pages[1]->getText());

        $font = array_values($pages[0]->getFonts())[0];
        $glyphMap = $font->get('DescendantFonts')->getContent()[0]->get('CIDToGIDMap')->getContent();
        foreach (['Ř', 'ť', 'Č', '–'] as $character) {
            $glyph = substr($glyphMap, mb_ord($character, 'UTF-8') * 2, 2);
            self::assertSame(2, strlen($glyph));
            self::assertNotSame("\0\0", $glyph, "Ve vloženém písmu chybí znak {$character}.");
        }
    }

    public static function patterns(): iterable
    {
        yield '2026' => [2026, 27, 3];
        yield '2027' => [2027, 28, 4];
    }

    public function testUsesBirthNumberForResidentAndSkipsForeignFields(): void
    {
        $person = self::person();
        $person['nonresident'] = false;
        $person['birth_number'] = 'RC-SAMPLE';
        $person['claims']['children'] = [['id' => 2, 'order' => 0]];
        $bytes = (new PayrollTaxpayerDeclarationPdf())->render($person, 2027, 5, 5);
        $text = (new Parser())->parseContent($bytes)->getPages()[0]->getText();

        self::assertStringContainsString('05/2027', $text);
        self::assertStringContainsString('RC-SAMPLE', $text);
        foreach (['04.04.1991', 'Výstavná ulica', 'Slovensko', 'TIN-EXAMPLE-121', 'ID ŽŮ-31', 'Bedřich'] as $value) {
            self::assertStringNotContainsString($value, $text);
        }
    }

    #[DataProvider('patterns')]
    public function testLateDeclarationMarksClaimsAndMonths(int $year, int $pattern, int $markCount): void
    {
        $person = self::person();
        $person['claims'] = [
            'basic' => true,
            'disability' => 'third',
            'ztp_p' => true,
            'student' => $year === 2027,
            'children' => [['id' => 1, 'order' => 1], ['id' => 2, 'order' => 0]],
        ];
        $renderer = new PayrollTaxpayerDeclarationPdf();
        $text = (new Parser())->parseContent($renderer->render($person, $year, 9, 12, true))->getPages()[0]->getText();

        // Prohlášení, základní sleva a nadpis dětí; měsíce jen u ostatních slev a u uplatněného dítěte.
        self::assertSame(3, preg_match_all('/^XD$/m', $text));
        self::assertSame($markCount - 1, preg_match_all('/^XD 9–12$/m', $text));
        self::assertSame(0, preg_match_all('/^X$/m', $text));
        self::assertMatchesRegularExpression('/Šárka[^\n]*\b1\.\s+X\s+X\s+9–12/u', $text);
        self::assertMatchesRegularExpression('/Bedřich[^\n]*CHILD-DEMO-2\s+N(?:\n|\s*\z)/u', $text);

        $identity = (new Parser())->parseContent($renderer->render(self::person(), $year, 9, 9, true))->getPages()[0]->getText();
        self::assertSame(1, preg_match_all('/^XD\s*$/m', $identity));
    }

    public function testUnknownYearIsRejected(): void
    {
        $this->expectException(DomainException::class);

        PayrollTaxpayerDeclarationPdf::patternForYear(2028);
    }

    public function testMoreThanFiveChildRowsAreRejected(): void
    {
        $person = self::person();
        $person['claims']['children'] = array_fill(0, 6, ['id' => 1, 'order' => 3]);

        $this->expectException(DomainException::class);
        (new PayrollTaxpayerDeclarationPdf())->render($person, 2027, 1, 12);
    }

    private static function person(): array
    {
        return [
            'first_name' => 'Lívia Beáta',
            'last_name' => 'Řehořová-Švihovská',
            'birth_date' => '1991-04-04',
            'citizenship_country_code' => 'SK',
            'address' => 'Nábřeží leteckých oprav velmi dlouhé jméno ulice pro potřeby kontrolního testu 46/3, Bystřice pod Hostýnem',
            'postal_code' => '123 45',
            'employer_name' => 'Příliš žluťoučký kůň s.r.o.',
            'employer_address' => 'Účetní 15, 123 46 Přerov',
            'nonresident' => true,
            'tax_country' => 'Slovensko',
            'tax_id' => 'TIN-EXAMPLE-121',
            'document_number' => 'ID ŽŮ-31',
            'document_type' => 'Průkaz totožnosti',
            'document_country' => 'Slovensko',
            'foreign_address' => 'Výstavná ulica 55, 995 11 Bratislava',
            'signature' => 'Interně uložený podpis',
            'signed_at' => '2090-10-09',
            'children' => [
                [
                    'id' => 1,
                    'first_name' => 'Šárka',
                    'last_name' => 'Označená',
                    'birth_date' => '2007-05-01',
                    'ztp_p' => true,
                    'adult_eligible' => true,
                ],
                [
                    'id' => 2,
                    'first_name' => 'Bedřich',
                    'last_name' => 'Čtvrteční',
                    'birth_number' => 'CHILD-DEMO-2',
                    'ztp_p' => true,
                    'adult_eligible' => true,
                ],
                ['id' => 3, 'first_name' => 'Jana', 'last_name' => 'Nezvolená'],
            ],
        ];
    }
}
