<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Accounting\FiscalCalendar;
use MyInvoice\Service\Tax\Return\{DppoLossAppendix,DppoReturnCalculator,DppoXmlBuilder,TaxLossPeriodProof,TaxReturnException};
use MyInvoice\Service\Tax\TaxConstants;
use MyInvoice\Service\Validation\XmlSchemaValidator;
use PHPUnit\Framework\TestCase;

final class DppoLossAppendixTest extends TestCase
{
    private function loss(): array
    {
        $proof=TaxLossPeriodProof::native(1,'po',2024,['starts_on'=>'2024-01-01','ends_on'=>'2024-12-31'],500000,44);
        return ['id'=>7,'origin_year'=>2024,'origin_starts_on'=>$proof['starts_on'],'origin_ends_on'=>$proof['ends_on'],'period_proof_kind'=>$proof['kind'],'period_proof_hash'=>$proof['proof_hash'],'amount'=>'500000.00','source_return_id'=>44,'applied_before_period'=>'100000.00'];
    }

    public function testFrozenCardMapsExactColumnsAndPassesOfficialXsd(): void
    {
        $period=['starts_on'=>'2025-01-01','ends_on'=>'2025-12-31'];$card=DppoLossAppendix::build(1,'po',2025,$period,[$this->loss()],200000,0,5);
        $calc=(new DppoReturnCalculator())->compute(['vh'=>1000000,'period'=>$period],['loss_carryforward'=>200000],TaxConstants::forYear(2025));
        $xml=(new DppoXmlBuilder())->build($this->supplier(),2025,$calc,['zdobd_od'=>'01.01.2025','zdobd_do'=>'31.12.2025'],['loss_appendix'=>$card])['xml'];
        $dom=new \DOMDocument();self::assertTrue($dom->loadXML($xml));$v=$dom->getElementsByTagName('VetaV')->item(0);$i=$dom->getElementsByTagName('VetaI')->item(0);self::assertInstanceOf(\DOMElement::class,$v);self::assertInstanceOf(\DOMElement::class,$i);
        self::assertSame('01.01.2024',$v->getAttribute('pr1e_sl_1_od'));self::assertSame('31.12.2024',$v->getAttribute('pr1e_sl_1_do'));self::assertSame('500000',$v->getAttribute('pr1e_sl_2'));self::assertSame('100000',$v->getAttribute('pr1e_sl_3'));self::assertSame('200000',$v->getAttribute('pr1e_sl_4'));self::assertSame('200000',$v->getAttribute('pr1e_sl_5'));self::assertSame('200000',$i->getAttribute('pr1e_sl_4_celk'));self::assertSame('200000',$i->getAttribute('kc_dppc65_d85'));
        $validation=(new XmlSchemaValidator())->validate($xml,'dppdp9');self::assertSame('passed',$validation['status'],implode(' | ',$validation['errors']));
    }

    public function testXmlListsOnlyRowsWithAppliedColumn4(): void
    {
        $period=['starts_on'=>'2025-01-01','ends_on'=>'2025-12-31'];
        // Ztrátové období: nic se neuplatňuje, karta nese starou ztrátu i ztrátu roku (ř. 220).
        $loss=DppoLossAppendix::build(1,'po',2025,$period,[$this->loss()],0,150000,5);
        self::assertCount(2,$loss['rows']);
        self::assertSame(['rows'=>[],'totals'=>null],DppoLossAppendix::xmlProjection($loss));
        $calc=(new DppoReturnCalculator())->compute(['vh'=>-150000,'period'=>$period],[],TaxConstants::forYear(2025));
        $xml=(new DppoXmlBuilder())->build($this->supplier(),2025,$calc,['zdobd_od'=>'01.01.2025','zdobd_do'=>'31.12.2025'],['loss_appendix'=>$loss])['xml'];
        self::assertStringNotContainsString('<VetaV',$xml);self::assertStringNotContainsString('<VetaI',$xml);
        // Částečné uplatnění: vypíše se jen řádek s vyplněným sl. 4, součet sl. 5 jen z něj.
        $card=DppoLossAppendix::build(1,'po',2025,$period,[$this->loss()],200000,0,5);
        $card['rows'][]=['loss_id'=>null,'starts_on'=>'2025-01-01','ends_on'=>'2025-12-31','amount_cents'=>'1000000','applied_before_cents'=>'0','applied_cents'=>'0','remaining_cents'=>'1000000'];
        $projection=DppoLossAppendix::xmlProjection($card);
        self::assertCount(1,$projection['rows']);self::assertSame('200000',$projection['rows'][0]['pr1e_sl_4']);
        self::assertSame(['pr1e_sl_4_celk'=>'200000','kc_dppc65_d85'=>'200000'],$projection['totals']);
    }

    /** @return array<string,array{0:array{0:string,1:string},1:int,2:array{0:string,1:string}}> období vzniku, jeho označení, období přiznání */
    public static function nonCalendarPeriods(): array
    {
        return [
            'hospodářský rok 7 až 6' => [['2024-07-01', '2025-06-30'], 2024, ['2025-07-01', '2026-06-30']],
            'hospodářský rok 10 až 9' => [['2024-10-01', '2025-09-30'], 2024, ['2025-10-01', '2026-09-30']],
            'zkrácené první období před hospodářským rokem' => [['2025-03-01', '2025-06-30'], 2024, ['2025-07-01', '2026-06-30']],
            'prodloužené první období' => [['2023-11-10', '2024-12-31'], 2024, ['2025-01-01', '2025-12-31']],
        ];
    }

    /** Sloupec 1 tabulky E nese skutečné hranice období vzniku, sloupec 5 = 500 000 − 100 000 − 200 000. */
    #[\PHPUnit\Framework\Attributes\DataProvider('nonCalendarPeriods')]
    public function testNonCalendarPeriodsAreProvenAndPassOfficialXsd(array $origin, int $label, array $current): void
    {
        $period = ['starts_on' => $current[0], 'ends_on' => $current[1]];
        $proof = TaxLossPeriodProof::native(1, 'po', $label, ['starts_on' => $origin[0], 'ends_on' => $origin[1]], 500000, 44);
        $loss = ['origin_year' => $label, 'origin_starts_on' => $origin[0], 'origin_ends_on' => $origin[1], 'period_proof_hash' => $proof['proof_hash']] + $this->loss();
        $card = DppoLossAppendix::build(1, 'po', 2025, $period, [$loss], 200000, 0, 5);
        DppoLossAppendix::verify($card, 200000, 0);
        $calc = (new DppoReturnCalculator())->compute(['vh' => 1000000, 'period' => $period], ['loss_carryforward' => 200000], TaxConstants::forYear(2025));
        $day = static fn (string $date): string => implode('.', array_reverse(explode('-', $date)));
        $xml = (new DppoXmlBuilder())->build($this->supplier(), 2025, $calc, ['zdobd_od' => $day($current[0]), 'zdobd_do' => $day($current[1])], ['loss_appendix' => $card])['xml'];
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML($xml));
        $row = $dom->getElementsByTagName('VetaV')->item(0);
        self::assertInstanceOf(\DOMElement::class, $row);
        self::assertSame([$day($origin[0]), $day($origin[1]), '500000', '100000', '200000', '200000'],
            array_map($row->getAttribute(...), ['pr1e_sl_1_od', 'pr1e_sl_1_do', 'pr1e_sl_2', 'pr1e_sl_3', 'pr1e_sl_4', 'pr1e_sl_5']));
        $validation = (new XmlSchemaValidator())->validate($xml, 'dppdp9');
        self::assertSame('passed', $validation['status'], implode(' | ', $validation['errors']));
    }

    /** Část před vstupem do likvidace končí uprostřed měsíce; bez účetních období, ze kterých to plyne, zůstává odmítnutá. */
    public function testPartBeforeLiquidationEndsInTheMiddleOfMonth(): void
    {
        $origin = ['starts_on' => '2025-01-01', 'ends_on' => '2025-04-14'];
        $period = ['starts_on' => '2025-04-15', 'ends_on' => '2025-12-31'];
        $calendar = FiscalCalendar::fromPeriods([['fiscal_year' => 2025] + $origin, ['fiscal_year' => 20252] + $period], static fn (): int => 1);
        $proof = TaxLossPeriodProof::native(1, 'po', 2025, $origin, 500000, 44, true);
        $loss = ['origin_year' => 2025, 'origin_starts_on' => $origin['starts_on'], 'origin_ends_on' => $origin['ends_on'], 'period_proof_hash' => $proof['proof_hash']] + $this->loss();
        $card = DppoLossAppendix::build(1, 'po', 20252, $period, [$loss], 200000, 0, 5, 0, 0.0, $calendar);
        DppoLossAppendix::verify($card, 200000, 0);
        self::assertSame(['2025-01-01', '2025-04-14', '20000000'], [$card['rows'][0]['starts_on'], $card['rows'][0]['ends_on'], $card['rows'][0]['applied_cents']]);

        $this->expectException(TaxReturnException::class);
        TaxLossPeriodProof::native(1, 'po', 2025, $origin, 500000, 44);
    }

    /** Hranice, které zdaňovacím obdobím být nemohou, zůstávají odmítnuté. */
    public function testPeriodThatCannotBeTaxPeriodIsRefused(): void
    {
        foreach ([['2025-01-01', '2025-12-30'], ['2026-07-01', '2027-06-30'], ['2025-01-01', '2027-06-30']] as [$from, $to]) {
            try {
                DppoLossAppendix::build(1, 'po', 2025, ['starts_on' => $from, 'ends_on' => $to], [$this->loss()], 200000, 0, 5);
                self::fail("{$from} až {$to}");
            } catch (TaxReturnException $e) {
                self::assertSame('loss_allocation_period_unsupported', $e->errorCode);
            }
        }
    }

    /** Nekrytý odečet se pozná i v období, pro které přílohu sestavit nejde. */
    public function testUncoveredDeductionIsReportedBeforeUnsupportedPeriod(): void
    {
        try {
            DppoLossAppendix::build(1, 'po', 2025, ['starts_on' => '2025-01-01', 'ends_on' => '2025-12-30'], [$this->loss()], 900000, 0, 5);
            self::fail('Nekrytý odečet musí skončit chybou.');
        } catch (TaxReturnException $e) {
            self::assertSame('loss_allocation_insufficient', $e->errorCode);
        }
    }

    public function testUnavailableCardIsNeverAcceptedAsProof(): void
    {
        $this->expectException(TaxReturnException::class);
        DppoLossAppendix::verify(DppoLossAppendix::unavailable(['starts_on' => '2025-01-01', 'ends_on' => '2025-12-31']), 0.0, 0.0);
    }

    public function testRehashedRowCannotForgeMissingNativePeriodProof(): void
    {
        $loss=$this->loss();$loss['period_proof_kind']='opening';$this->expectException(TaxReturnException::class);DppoLossAppendix::build(1,'po',2025,['starts_on'=>'2025-01-01','ends_on'=>'2025-12-31'],[$loss],200000,0,5);
    }

    public function testRehashedCardRejectsDuplicateLossAndImpossibleAmounts(): void
    {
        $card=DppoLossAppendix::build(1,'po',2025,['starts_on'=>'2025-01-01','ends_on'=>'2025-12-31'],[$this->loss()],200000,0,5);
        $card['rows'][]=$card['rows'][0];$card['rows'][1]['applied_cents']='0';$card['rows'][1]['remaining_cents']='40000000';$card['remaining_cents']='60000000';unset($card['proof_hash']);
        $card['proof_hash']=\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules::hash($card);
        $this->expectException(TaxReturnException::class);DppoLossAppendix::verify($card,200000,0);
    }

    public function testRehashedCardCannotReplaceProvenInterval(): void
    {
        $card=DppoLossAppendix::build(1,'po',2025,['starts_on'=>'2025-01-01','ends_on'=>'2025-12-31'],[$this->loss()],200000,0,5);
        $card['rows'][0]['ends_on']='2024-12-30';unset($card['proof_hash']);$card['proof_hash']=\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules::hash($card);
        $this->expectException(TaxReturnException::class);DppoLossAppendix::verify($card,200000,0);
    }

    public function testRehashedCardCannotChangeRowsFrozenInXml(): void
    {
        $period=['starts_on'=>'2025-01-01','ends_on'=>'2025-12-31'];$card=DppoLossAppendix::build(1,'po',2025,$period,[$this->loss()],200000,0,5);
        $calc=(new DppoReturnCalculator())->compute(['vh'=>1000000,'period'=>$period],['loss_carryforward'=>200000],TaxConstants::forYear(2025));$xml=(new DppoXmlBuilder())->build($this->supplier(),2025,$calc,['zdobd_od'=>'01.01.2025','zdobd_do'=>'31.12.2025'],['loss_appendix'=>$card])['xml'];
        $card['rows'][0]['starts_on']='2023-01-01';$card['rows'][0]['ends_on']='2023-12-31';$card['rows'][0]['amount_cents']='60000000';$card['rows'][0]['remaining_cents']='30000000';$card['remaining_cents']='30000000';unset($card['proof_hash']);$card['proof_hash']=\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules::hash($card);
        DppoLossAppendix::verify($card,200000,0);$dom=new \DOMDocument();self::assertTrue($dom->loadXML($xml));$this->expectException(TaxReturnException::class);DppoLossAppendix::assertXml($card,new \DOMXPath($dom));
    }

    private function supplier():array
    {
        return['id'=>1,'company_name'=>'Synthetic Loss s.r.o.','street'=>'Testovací 1','city'=>'Vzorov','zip'=>'100 00','country_iso2'=>'CZ','ic'=>'12345678','dic'=>'CZ12345678','taxpayer_type'=>'po','financial_office_code'=>'451','cz_nace_code'=>'94990'];
    }
}
