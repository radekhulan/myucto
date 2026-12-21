<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Tax\Return\DppoEpoXmlParser;
use MyInvoice\Service\Tax\Return\DppoReturnCalculator;
use MyInvoice\Service\Tax\Return\DppoXmlBuilder;
use MyInvoice\Service\Tax\TaxConstants;
use MyInvoice\Service\Validation\XmlSchemaValidator;
use PHPUnit\Framework\TestCase;

/** Dodatečné přiznání (IV. oddíl, důvody), daň do 200 Kč (§ 38b) a kurzové řádky 65/165. */
final class DppoAmendmentXmlTest extends TestCase
{
    public function testAmendedReturnFillsSectionIvAndLeavesSectionVEmpty(): void
    {
        $r = $this->calc(['vh' => 100_000, 'bank_account' => ['account_number' => '1000000005', 'bank_code' => '0100']], ['tax_paid_advances' => 50_000]);
        self::assertLessThan(0, $r['balance_due']);
        $meta = ['dapdpp_forma' => 'D', 'd_zjist' => '2026-08-01', 'kc_dppiv1' => 21_000, 'kc_dppiv2' => 0, 'kc_dppiv3' => 21_000,
            'kc_dppiv4' => 0, 'kc_dppiv5' => 40_000, 'kc_dppiv6' => -40_000,
            'duvod' => "Oprava chybně zaúčtované přijaté faktury za služby, která patřila do následujícího období.\nDruhý důvod."];
        $dom = $this->xml($r, $meta);
        $d = $dom->getElementsByTagName('VetaD')->item(0);
        self::assertSame(['0', '40000', '-40000'], array_map($d->getAttribute(...), ['kc_dppiv4', 'kc_dppiv5', 'kc_dppiv6']));
        self::assertFalse($d->hasAttribute('kc_v_1'));
        self::assertFalse($d->hasAttribute('kc_v_4'));
        self::assertSame(0, $dom->getElementsByTagName('VetaNP')->length, 'O přeplatek se u dodatečného přiznání nežádá.');

        $rows = [];
        foreach ($dom->getElementsByTagName('VetaR') as $row) {
            self::assertSame('D', $row->getAttribute('kod_sekce'));
            self::assertLessThanOrEqual(72, mb_strlen($row->getAttribute('t_prilohy')));
            $rows[] = $row->getAttribute('t_prilohy');
        }
        self::assertSame('Oprava chybně zaúčtované přijaté faktury za služby, která patřila do následujícího období. Druhý důvod.', implode(' ', $rows));
        self::assertSame((string) count($rows), $d->getAttribute('zvl_pr'));
        self::assertSame(-40_000.0, (new DppoEpoXmlParser())->parse((string) $dom->saveXML())['amendment']['kc_dppiv6']);

        $regular = $this->xml($r, ['duvod' => 'Nepatří do řádného přiznání']);
        self::assertSame('50000', $regular->getElementsByTagName('VetaD')->item(0)->getAttribute('kc_v_1'));
        self::assertSame(1, $regular->getElementsByTagName('VetaNP')->length);
        self::assertSame(0, $regular->getElementsByTagName('VetaR')->length);
    }

    /** Základ 1 000 Kč, sleva 10 Kč: daň 200 Kč se neplatí, ř. 340 ji uvádí a zálohy se vracejí celé. */
    public function testTaxUpTo200IsNotPaid(): void
    {
        $r = $this->calc(['vh' => 1_000], ['stopped_execution_credit' => 10, 'tax_paid_advances' => 5_000]);
        self::assertSame(200.0, $r['tax']);
        self::assertSame(-5_000.0, $r['balance_due']);
        self::assertSame('5000', $this->xml($r)->getElementsByTagName('VetaD')->item(0)->getAttribute('kc_v_4'));
        self::assertSame(201.0, $this->calc(['vh' => 1_000], ['stopped_execution_credit' => 9])['balance_due']);
    }

    public function testExchangeRateLinesAreSummedAndLimitedByPeriod(): void
    {
        $inputs = [
            'manual_increase_items' => [['text' => 'Nerealizovaná kurzová ztráta', 'amount' => 3_000, 'line' => 65]],
            'manual_decrease_items' => [['text' => 'Nerealizovaný kurzový zisk', 'amount' => 1_000, 'line' => 165]],
        ];
        $r = $this->calc(['vh' => 100_000], $inputs);
        $l = array_column($r['lines'], 'value', 'line');
        self::assertSame([65 => 3_000.0, 70 => 3_000.0, 165 => 1_000.0, 170 => 1_000.0, 200 => 102_000.0], array_intersect_key($l, array_flip([65, 70, 165, 170, 200])));
        self::assertSame('3000', $this->xml($r)->getElementsByTagName('VetaO')->item(0)->getAttribute('kc_ii_65'));
        self::assertStringNotContainsString('Ř. 65', implode("\n", $r['warnings']));

        $old = $this->calc(['vh' => 100_000, 'period' => ['starts_on' => '2023-07-01', 'ends_on' => '2024-06-30']], $inputs);
        self::assertStringContainsString('Ř. 65 a 165', implode("\n", $old['warnings']));
    }

    /** Ruční část ř. 160 má v příloze vlastní text, účtová skupina patří jen ZC z karet majetku. */
    public function testManualPartOfLine160HasOwnAppendixText(): void
    {
        $r = $this->calc(['vh' => 100_000, 'disposal_tax_decrease' => 4_000, 'disposal_decrease_groups' => ['54' => 4_000]],
            ['manual_decrease_items' => [['text' => 'Daňový výdaj nad účetní', 'amount' => 600, 'line' => 160]]]);
        self::assertSame([['group' => '54', 'amount' => 4_000.0]], $r['line160_appendix']);
        $texts = array_map(static fn (\DOMElement $e): string => $e->getAttribute('t_prilohy'), iterator_to_array($this->xml($r)->getElementsByTagName('VetaR')));
        self::assertSame(['Daňový výdaj nad účetní (600 Kč)', 'Úč. skupina 54: daňová ZC vyřaz. majetku nad účetní (4 000 Kč)'], $texts);
    }

    private function calc(array $data, array $inputs = []): array
    {
        return (new DppoReturnCalculator())->compute($data + ['period' => ['starts_on' => '2025-01-01', 'ends_on' => '2025-12-31']], $inputs, TaxConstants::forYear(2025));
    }

    private function xml(array $result, array $meta = []): \DOMDocument
    {
        $built = (new DppoXmlBuilder())->build(['company_name' => 'Syntetická s.r.o.', 'ic' => '12345678', 'dic' => 'CZ12345678', 'financial_office_code' => '451', 'city' => 'Praha', 'zip' => '11000'],
            2025, $result, $meta + ['zdobd_od' => '01.01.2025', 'zdobd_do' => '31.12.2025']);
        $validation = (new XmlSchemaValidator())->validate($built['xml'], 'dppdp9');
        self::assertSame('passed', $validation['status'], implode("\n", $validation['errors']));
        $dom = new \DOMDocument();
        $dom->loadXML($built['xml']);
        return $dom;
    }
}
