<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Fixtures\Pohoda;

/**
 * Syntetický XML export agendy z POHODY (výstup nástroje `tools/pohoda-export`) pro testy
 * převodu. Fiktivní firma, fiktivní partneři, žádná reálná data.
 *
 * Agenda roku 2026: počáteční stavy (221 100 000 proti 411), vydaná faktura 1 000 + 21 %,
 * přijatá faktura 500 + 21 %, úhrada obou bankou. Deník zapisuje strany tak, jak je
 * zapisuje POHODA: `act:credit` = MD, `act:debit` = Dal.
 */
final class SyntheticPohodaExport
{
    public const ICO = '12345678';
    public const YEAR = 2026;
    public const NAME = 'Syntetická účetní s.r.o.';
    public const CUSTOMER_ICO = '87654321';
    public const VENDOR_ICO = '11223344';
    /** Vlastní účet firmy: platné číslo (modulo 11), které jiná firma v testovací DB nedrží. */
    public const BANK_ACCOUNT = '2604000000';
    public const BANK_CODE = '0800';

    private const NS = 'xmlns:rsp="http://www.stormware.cz/schema/version_2/response.xsd" xmlns:lst="http://www.stormware.cz/schema/version_2/list.xsd" '
        . 'xmlns:typ="http://www.stormware.cz/schema/version_2/type.xsd" xmlns:act="http://www.stormware.cz/schema/version_2/accountancy.xsd" '
        . 'xmlns:inv="http://www.stormware.cz/schema/version_2/invoice.xsd" xmlns:bnk="http://www.stormware.cz/schema/version_2/bank.xsd" '
        . 'xmlns:vat="http://www.stormware.cz/schema/version_2/classificationVAT.xsd" xmlns:bka="http://www.stormware.cz/schema/version_2/bankAccount.xsd" '
        . 'xmlns:adb="http://www.stormware.cz/schema/version_2/addressbook.xsd" xmlns:lAdb="http://www.stormware.cz/schema/version_2/list_addBook.xsd" '
        . 'xmlns:acu="http://www.stormware.cz/schema/version_2/accountingunit.xsd" xmlns:int="http://www.stormware.cz/schema/version_2/intDoc.xsd" xmlns:vch="http://www.stormware.cz/schema/version_2/voucher.xsd" '
        . 'xmlns:lCon="http://www.stormware.cz/schema/version_2/list_contract.xsd" xmlns:con="http://www.stormware.cz/schema/version_2/contract.xsd" '
        . 'xmlns:lAcv="http://www.stormware.cz/schema/version_2/list_activity.xsd" xmlns:acv="http://www.stormware.cz/schema/version_2/activity.xsd"';

    /** Karta majetku v tabulkách POHODY (`90_majetek.xml`) a její odpisy v deníku. */
    public const ASSET_NUMBER = '25IM0001';

    /** Karty s pohyby majetku (`$withAssetMovements`): s technickým zhodnocením a s pohybem neznámého druhu. */
    public const IMPROVED_ASSET = '23IM0002';
    public const UNKNOWN_MOVEMENT_ASSET = '24IM0003';

    /** Doklad v režimu OSS (`$withOss`): 1 000 Kč + SK 23 %, odběratel bez DIČ na Slovensku. */
    public const OSS_DOCUMENT = '26FV0002';
    public const OSS_COUNTRY = 'SK';
    public const OSS_RATE = 23.0;

    /**
     * Tvar sazby na položce OSS dokladu (`$ossRateForm`). `value`: procento v exportním
     * atributu `rateVAT/@value`. `percent`: tvar, jakým POHODA píše sazbu, která se do
     * české úrovně nevejde - `historyHigh` bez atributu a skutečné procento v `percentVAT`,
     * k tomu částky položky i v EUR (issue #75). `history`: totéž bez `percentVAT` - sazba
     * řádku s daní se z exportu určit nedá. Stát `MOSS`, typ plnění a zemi odběratele
     * určuje {@see OssVariant}.
     */
    public const OSS_RATE_VALUE = 'value';
    public const OSS_RATE_PERCENT = 'percent';
    public const OSS_RATE_HISTORY = 'history';

    /** Konečná faktura s odpočtem nedaňové zálohy (`$withAdvanceDeduction`). */
    public const ADVANCE_DOCUMENT = '26FV0003';

    /** Přijatá faktura, kterou POHODA zlikviduje až v pozdějším exportu. */
    public const LATER_PAID_DOCUMENT = '26PF0003';
    public const LATER_PAID_VS = '2026009';
    public const LATER_PAID_BANK = 'BAN0010004';
    public const LATER_OPEN = 'open';
    public const LATER_SETTLED = 'settled';

    /** Účet protistrany (dodavatele i odběratele) - ověřený placeholder, projde mod 11. */
    public const PARTNER_ACCOUNT = '1000000005';
    public const PARTNER_BANK = '0100';
    /** Jiný účet protistrany (mod 11), na přijaté faktuře neuvedený. */
    public const OTHER_ACCOUNT = '2000000050';

    /**
     * Rok po roce agendy (`$unbooked`): agenda vede i doklady následujícího roku.
     */
    public const NEXT_YEAR = self::YEAR + 1;
    /** Vydaná faktura, kterou uhradí nezaúčtovaný příjem v následujícím roce (shoda VS + částka). */
    public const UNBOOKED_ISSUED = '26FV0004';
    public const UNBOOKED_ISSUED_VS = '260004';
    /** Dvě přijaté faktury se stejnou částkou i účtem dodavatele - platba bez VS je nejednoznačná. */
    public const AMBIGUOUS_PURCHASES = ['26PF0005', '26PF0006'];
    /** Přijatá faktura, kterou jednoznačně určí účet dodavatele, částka a datum. */
    public const ACCOUNT_PURCHASE = '26PF0007';
    /** Přijatá faktura, kterou určí párovací symbol pohybu (číslo dokladu). */
    public const PARSYM_PURCHASE = '26PF0008';
    /** Přijatá faktura, jejíž VS i částku má platba kartou - karta se automaticky nepáruje. */
    public const CARD_PURCHASE = '26PF0009';
    public const CARD_VS = '2026019';
    /**
     * Vydaná faktura s datem v následujícím roce, zaúčtovaná i uhrazená v POHODĚ. Úhrada nese
     * id bankovního dokladu a opis čísla jiného pohybu - rozhodovat musí id.
     */
    public const NEXT_YEAR_ISSUED = '26FV0005';

    /**
     * Zapíše export do `$root` (kořen jako rozbalený ZIP) a vrátí složku agendy.
     *
     * `$withAssets`: navíc majetek z datového souboru POHODY - stroj za 120 000 Kč
     * zařazený 15. 1. 2025, odpisová skupina 1, účetně 24 měsíců po 5 000 Kč od ledna
     * 2025; počáteční stavy 022/082 a odpisy leden až březen 2026 v deníku.
     *
     * `$withOss`: navíc doklad v režimu OSS tak, jak ho vede POHODA - členění `UN` mimo
     * přiznání, sazba státu spotřeby (SK 23 %), odběratel bez IČ a DIČ se slovenskou
     * adresou, měna EUR. V deníku 311/604 a 311/343.090.
     *
     * `$withAdvanceDeduction`: navíc konečná faktura 1 000 + 21 % s odpočtem nedaňové
     * zálohy 1 210 Kč (k úhradě 0). Deník ji má tak, jak ji zaúčtovala POHODA u reálné
     * agendy: odpočet zálohy KLADNĚ 311/602 1 210, takže 311 z dokladu drží 2 420 Kč
     * a rozdíl dokladů proti deníku je už v POHODĚ.
     *
     * `$laterPayment`: navíc přijatá faktura 26PF0003 na 726 Kč a odchozí platba s jejím VS.
     * `open` = stav před likvidací: faktura neuhrazená, platba v bance bez zaúčtování
     * (předkontace „Nevím"), v deníku tedy chybí. `settled` = účetní platbu mezitím zaúčtovala
     * jako úhradu faktury: faktura zlikvidovaná tímto pohybem, v deníku 321/221. Minulá
     * faktura 25FV0099 je v tomtéž exportu doplacená bez pohybu v bance.
     *
     * `$withAssetMovements`: k majetku z `$withAssets` navíc dvě karty s pohyby (`IMpohyb`)
     * na společném účtu 022002/082002 (počáteční stav je součet karet):
     * - {@see self::IMPROVED_ASSET}: linka zařazená 10. 1. 2023 za 180 000 Kč, technické
     *   zhodnocení 84 000 Kč 15. 6. 2024 (`IM.Kc` 264 000), skupina 2 rovnoměrně
     *   (2023 11 %, od 2024 sazba pro zvýšenou cenu 20 %), samostatný účetní plán 3 000 Kč
     *   měsíčně do června 2024 a pak 5 000 Kč do prosince 2027, odpisy leden až březen 2026 v deníku;
     * - {@see self::UNKNOWN_MOVEMENT_ASSET}: vozík za 50 000 Kč s pohybem druhu 16, který převod nezná.
     */
    public static function write(string $root, bool $withAssets = false, bool $withOss = false, bool $withAdvanceDeduction = false, ?string $laterPayment = null, bool $unbooked = false, string $ossRateForm = self::OSS_RATE_VALUE, ?OssVariant $oss = null, bool $withAssetMovements = false): string
    {
        $withAssets = $withAssets || $withAssetMovements;
        $dir = rtrim($root, '/\\') . '/' . self::ICO . '_' . self::YEAR;
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        self::file($root . '/00_ucetni_jednotky.xml', '<acu:listAccountingUnit version="1.1"><acu:itemAccountingUnit><acu:unitType>doubleEntry</acu:unitType>'
            . '<acu:year>' . self::YEAR . '</acu:year><acu:unitIdentity><typ:address><typ:company>' . self::NAME . '</typ:company><typ:ico>' . self::ICO . '</typ:ico></typ:address></acu:unitIdentity>'
            . '<acu:dataFile>StwPh_' . self::ICO . '_' . self::YEAR . '.mdb</acu:dataFile></acu:itemAccountingUnit></acu:listAccountingUnit>');
        foreach (self::files($withAssets, $withOss, $withAdvanceDeduction, $laterPayment, $unbooked, $ossRateForm, $oss, $withAssetMovements) as $name => $body) {
            self::file($dir . '/' . $name, $body);
        }
        if ($withAssets) {
            $months = '';
            for ($i = 0; $i < 24; $i++) {
                $months .= sprintf('<IModpisM><ID>%d</ID><RefAg>1</RefAg><Mesic>%04d-%02d-01</Mesic><KcOdpis>5000</KcOdpis></IModpisM>', 100 + $i, 2025 + intdiv($i, 12), $i % 12 + 1);
            }
            file_put_contents($dir . '/90_majetek.xml', '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
                . '<mdbExport version="1" ico="' . self::ICO . '" year="' . self::YEAR . '" source="POHODA" state="ok">'
                . '<IM><ID>1</ID><Cislo>' . self::ASSET_NUMBER . '</Cislo><SText>Testovací stroj</SText><RelTpIM>1</RelTpIM><RelSkOdp>1</RelSkOdp><RelTpOdp>1</RelTpOdp>'
                . '<Datum>2025-01-15</Datum><DatZar>2025-01-15</DatZar><Kc>120000</Kc><KcDanova>120000</KcDanova><KcOdeps>48000</KcOdeps><KcZust>48000</KcZust><KcZustUcetni>120000</KcZustUcetni></IM>'
                . '<IModpis><ID>1</ID><RefAg>1</RefAg><Rok>2025</Rok><RelUzavreno>1</RelUzavreno><KcOdpis>24000</KcOdpis></IModpis>'
                . '<IModpis><ID>2</ID><RefAg>1</RefAg><Rok>2026</Rok><KcOdpis>48000</KcOdpis></IModpis>'
                . '<IModpis><ID>3</ID><RefAg>1</RefAg><Rok>2027</Rok><KcOdpis>48000</KcOdpis></IModpis>'
                . $months
                . ($withAssetMovements ? self::assetMovementCards() : '')
                // Drobný majetek: vrtačka z přijaté faktury (zdroj dohledaný nástrojem) a vyřazené židle bez dokladu.
                . '<IMmist><ID>1</ID><SText>Dílna</SText></IMmist>'
                . '<DM><ID>1</ID><Cislo>DM0001</Cislo><SText>Vrtačka</SText><RelTpDM>1</RelTpDM><RelAgID>2</RelAgID><RefPol>77</RefPol><Datum>2026-01-12</Datum>'
                . '<Pocet>1</Pocet><Kc>500</Kc><KcJedn>500</KcJedn><RefIMmist>1</RefIMmist>'
                . '<SrcAgenda>FA</SrcAgenda><SrcCislo>26PF0001</SrcCislo><SrcDatum>2026-01-12</SrcDatum><SrcText>Materiál</SrcText><SrcKc>500</SrcKc></DM>'
                . '<DM><ID>2</ID><Cislo>DM0002</Cislo><SText>Židle</SText><Datum>2025-06-01</Datum><Pocet>2</Pocet><Kc>3000</Kc><KcJedn>1500</KcJedn>'
                . '<DatLikv>2026-02-01</DatLikv></DM>'
                // Bez odkazu na doklad: obě karty se naváží podle data a ceny za kus na položku 2 ks faktury 26PF0002.
                . '<DM><ID>3</ID><Cislo>DM0003</Cislo><SText>Monitor</SText><Datum>2026-02-05</Datum><Pocet>1</Pocet><Kc>600</Kc><KcJedn>600</KcJedn></DM>'
                . '<DM><ID>4</ID><Cislo>DM0004</Cislo><SText>Monitor</SText><Datum>2026-02-05</Datum><Pocet>1</Pocet><Kc>600</Kc><KcJedn>600</KcJedn></DM>'
                . '</mdbExport>');
        }
        return $dir;
    }

    /**
     * Agenda vedená v POHODĚ jako daňová evidence: přehled jednotek s typem `singleEntry`,
     * účetní deník, osnova a předkontace jsou prázdné odpovědi se stavem `ok` (tak na jejich
     * export odpoví agenda bez podvojného účetnictví). Doklady a banka jsou z {@see write()}:
     * vydaná faktura 26FV0001 a přijatá 26PF0001 uhrazené bankou, neuhrazená faktura minulého
     * roku 25FV0099, poplatek BAN0010003 bez dokladu a počáteční stav účtu 100 000 Kč.
     */
    public static function writeTaxEvidence(string $root): string
    {
        $dir = self::write($root);
        $units = rtrim($root, '/\\') . '/00_ucetni_jednotky.xml';
        file_put_contents($units, str_replace('<acu:unitType>doubleEntry</acu:unitType>', '<acu:unitType>singleEntry</acu:unitType>', (string) file_get_contents($units)));
        self::file($dir . '/01_ucetni_denik.xml', '<lst:listAccountancy version="2.0" dateTimeStamp="2026-02-01T10:00:00" state="ok"></lst:listAccountancy>');
        self::file($dir . '/02_uctova_osnova.xml', '<lst:listAccount version="1.1" state="ok"></lst:listAccount>');
        self::file($dir . '/03_predkontace_pu.xml', '<lst:listAccounting version="1.1" state="ok"></lst:listAccounting>');
        return $dir;
    }

    /**
     * Sklad z datového souboru POHODY (`92_sklad.xml`) do složky agendy `$dir`. Hlavní sklad
     * `HL`, materiálový `MAT` a konsignační `KON`; kabel `K-001` je v obou prvních skladech
     * (v hlavním 120,5 m za 1 210,37 Kč, v materiálovém 30 m za 303,33 Kč) a v hlavním
     * patří do větve členění Elektro / Kabely. Šroub `M-001` nese druh materiál a pohyb nemá,
     * jeho hodnota je stav × průměrná cena (1 000 × 0,3333). Dál služba, výrobek s kusovníkem,
     * karta se záporným a s nulovým stavem a textová položka. Ceník B2B je s DPH (36,30 =
     * 30,00 + 21 %), ceník EUR v eurech. Export proběhl 30. 6., poslední pohyb 1. 3.
     */
    public static function withStock(string $dir): void
    {
        $card = static fn (int $id, string $code, string $name, int $warehouse, int $type, string $qty, string $avg, string $extra = ''): string =>
            "<SKz><ID>{$id}</ID><IDS>{$code}</IDS><Nazev>{$name}</Nazev><RefSklad>{$warehouse}</RefSklad><RelSkTyp>{$type}</RelSkTyp>"
            . "<StavZ>{$qty}</StavZ><VNakup>{$avg}</VNakup><RelDPHp>2</RelDPHp><RelSKzVC>0</RelSKzVC>{$extra}</SKz>";
        file_put_contents($dir . '/92_sklad.xml', '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<mdbExport version="1" group="sklad" source="POHODA" state="ok" created="2026-06-30T10:00:00">'
            . '<sSklad><ID>1</ID><IDS>HL</IDS><SText>Hlavní sklad</SText></sSklad>'
            . '<sSklad><ID>2</ID><IDS>MAT</IDS><SText>Materiálový sklad</SText></sSklad>'
            . '<sSklad><ID>3</ID><IDS>KON</IDS><SText>Konsignační sklad Test</SText></sSklad>'
            . '<SkSt><ID>10</ID><RefSklad>1</RefSklad></SkSt>'
            . '<SkSt><ID>11</ID><RefSklad>1</RefSklad><Vetev1>Elektro</Vetev1><Vetev2>Kabely</Vetev2></SkSt>'
            . '<SkSt><ID>20</ID><RefSklad>2</RefSklad></SkSt>'
            . '<SkCeny><ID>1</ID><IDS>Prodej</IDS><RelTpCeny>0</RelTpCeny><SDph>0</SDph></SkCeny>'
            . '<SkCeny><ID>2</ID><IDS>B2B</IDS><SText>Velkoobchod</SText><RelTpCeny>1</RelTpCeny><SDph>1</SDph></SkCeny>'
            . '<SkCeny><ID>3</ID><IDS>EUR</IDS><RelTpCeny>2</RelTpCeny><SDph>0</SDph><RefCM>9</RefCM><Sleva>0</Sleva></SkCeny>'
            . '<sCMeny><ID>9</ID><Kod>EUR</Kod><IDS>€</IDS></sCMeny>'
            . $card(101, 'K-001', 'Kabel', 1, 1, '120.5', '10.0444', '<RefStruct>11</RefStruct><MJ>m</MJ><MJ2>cívka</MJ2><MJ2Koef>100</MJ2Koef>'
                . '<EAN>4006381333931</EAN><ProdejKc>25</ProdejKc><MinLim>10</MinLim><Hmotnost>0.05</Hmotnost><NakupC>9.5</NakupC><RefAD>2</RefAD>')
            . $card(102, 'K-001', 'Kabel', 2, 1, '30', '10.111', '<RefStruct>20</RefStruct><MJ>m</MJ>')
            . $card(103, 'M-001', 'Šroub', 2, 1, '1000', '0.3333', '<RefStruct>20</RefStruct><RelSkDruh>3</RelSkDruh><MJ>ks</MJ>')
            . $card(104, 'SL-01', 'Montáž', 1, 3, '5', '0', '<MJ>hod</MJ>')
            . $card(105, 'V-01', 'Výrobek', 1, 5, '2', '500', '<MJ>ks</MJ>')
            . $card(106, 'N-01', 'Záporná karta', 1, 1, '-3', '10', '<MJ>ks</MJ>')
            . $card(107, 'Z-01', 'Nulová karta', 1, 1, '0', '10', '<MJ>ks</MJ>')
            . $card(108, 'KON-01', 'Cizí zboží', 3, 1, '7', '10', '<MJ>ks</MJ>')
            . $card(109, 'T-01', 'Text', 1, 2, '0', '0', '')
            . '<SKzCn><ID>1</ID><RefAg>101</RefAg><RefSkCeny>1</RefSkCeny><ProdejC>25</ProdejC></SKzCn>'
            . '<SKzCn><ID>2</ID><RefAg>101</RefAg><RefSkCeny>2</RefSkCeny><ProdejC>36.3</ProdejC></SKzCn>'
            . '<SKzCn><ID>3</ID><RefAg>101</RefAg><RefSkCeny>3</RefSkCeny><ProdejC>1.2</ProdejC></SKzCn>'
            . '<SKzCn><ID>4</ID><RefAg>102</RefAg><RefSkCeny>2</RefSkCeny><ProdejC>99</ProdejC></SKzCn>'
            . '<SKzCn><ID>5</ID><RefAg>103</RefAg><RefSkCeny>2</RefSkCeny><ProdejC>0</ProdejC></SKzCn>'
            . '<SKzPol><ID>1</ID><RefAg>105</RefAg><RefSKz>101</RefSKz><Mnozstvi>2</Mnozstvi></SKzPol>'
            . '<SKzPol><ID>2</ID><RefAg>105</RefAg><RefSKz>103</RefSKz><Mnozstvi>8</Mnozstvi></SKzPol>'
            . '<SKzStav><RefSKz>101</RefSKz><Datum>2026-03-01</Datum><KcOceneni>1210.37</KcOceneni><Pohybu>4</Pohybu></SKzStav>'
            . '<SKzStav><RefSKz>102</RefSKz><Datum>2026-02-10</Datum><KcOceneni>303.33</KcOceneni><Pohybu>2</Pohybu></SKzStav>'
            . '<SKzStav><RefSKz>105</RefSKz><Datum>2026-01-20</Datum><KcOceneni>1000</KcOceneni><Pohybu>1</Pohybu></SKzStav>'
            . '</mdbExport>');
    }

    /**
     * Ostatní pohledávka a závazek mimo DPH, neuhrazené. S `$settled` navíc:
     *   - závazek uhrazený bankou ve dvou splátkách,
     *   - předpis odvodu na účtu 336, který vlastní mzdový modul,
     *   - evidenční závazky bez zaúčtování (předkontace „bez"): podíl na zisku na 364
     *     částečně uhrazený bankou, záloha na daň z příjmů uhrazená bankou a doplatek
     *     daně na stejném účtu 341.
     */
    public static function withOtherItems(string $dir, bool $settled = false): void
    {
        $append = static function (string $file, string $needle, string $xml): void {
            $source = (string) file_get_contents($file);
            $needle = (string) iconv('UTF-8', 'Windows-1250', $needle);
            $xml = (string) iconv('UTF-8', 'Windows-1250', $xml);
            if (substr_count($source, $needle) !== 1) {
                throw new \RuntimeException('Nečekaný formát syntetického exportu.');
            }
            file_put_contents($file, str_replace($needle, $xml . $needle, $source));
        };
        $append($dir . '/02_uctova_osnova.xml', '</lst:listAccount>',
            '<lst:itemAccount id="315000" code="315000" name="Ostatní pohledávky"/>'
            . '<lst:itemAccount id="325000" code="325000" name="Ostatní závazky"/>'
            . ($settled ? '<lst:itemAccount id="336000" code="336000" name="Zúčtování s institucemi SZ a ZP"/>'
                . '<lst:itemAccount id="341000" code="341000" name="Daň z příjmů"/>'
                . '<lst:itemAccount id="364000" code="364000" name="Závazky ke společníkům při rozdělování zisku"/>'
                . '<lst:itemAccount id="428000" code="428000" name="Nerozdělený zisk minulých let"/>'
                . '<lst:itemAccount id="513000" code="513000" name="Náklady na reprezentaci"/>'
                . '<lst:itemAccount id="524000" code="524000" name="Zákonné sociální pojištění"/>' : ''));
        if ($settled) {
            $append($dir . '/03_predkontace_pu.xml', '</lst:listAccounting>',
                '<lst:itemAccounting id="2" code="BEZ364000" accounting="Podíl na zisku společníka" debit="364000" agenda="commitment"/>'
                . '<lst:itemAccounting id="3" code="BEZ341000" accounting="DPPO" debit="341000" agenda="commitment"/>');
        }
        $append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Ostatní pohledávky', '26OP0001', 'Nájem', 1200, '315000', '602000', '2026-02-01')
            . self::entry('Ostatní závazky', '26OZ0001', 'Nájem', 800, '518000', '325000', '2026-02-02')
            . ($settled ? self::entry('Ostatní závazky', '26OZ0002', 'Reprezentace', 300, '513000', '325000', '2026-02-03')
                . self::entry('Ostatní závazky', '26OZM0001', 'Sociální pojištění', 500, '524000', '336000', '2026-02-04')
                . self::entry('Interní doklady', '26IN0001', 'Podíl na zisku', 900, '428000', '364000', '2026-02-05')
                . self::entry('Banka', 'BAN0010020', 'Úhrada 26OZ0002', 100, '325000', '221001', '2026-02-10')
                . self::entry('Banka', 'BAN0010021', 'Úhrada 26OZ0002', 200, '325000', '221001', '2026-02-12')
                . self::entry('Banka', 'BAN0010022', 'Úhrada podílu', 400, '364000', '221001', '2026-02-20')
                . self::entry('Banka', 'BAN0010023', 'Záloha daně', 1000, '341000', '221001', '2026-03-10') : ''));
        $document = static function (string $number, string $vat, float $amount, string $date, float $remaining, string $liquidations = '', string $text = 'Nájem', string $rule = '', string $due = '2026-03-01'): string {
            return '<lst:invoice version="2.0"><inv:invoiceHeader>'
                . '<inv:number><typ:numberRequested>' . $number . '</typ:numberRequested></inv:number>'
                . '<inv:date>' . $date . '</inv:date><inv:dateAccounting>' . $date . '</inv:dateAccounting>'
                . '<inv:dateDue>' . $due . '</inv:dateDue><inv:text>' . $text . '</inv:text>'
                . ($rule !== '' ? '<inv:accounting><typ:ids>' . $rule . '</typ:ids></inv:accounting>' : '')
                . '<inv:classificationVAT><typ:ids>' . $vat . '</typ:ids></inv:classificationVAT>'
                . '<inv:partnerIdentity><typ:address><typ:company>Pronajímatel Test s.r.o.</typ:company></typ:address></inv:partnerIdentity>'
                . '<inv:liquidation><typ:amountHome>' . $remaining . '</typ:amountHome></inv:liquidation>'
                . '</inv:invoiceHeader><inv:invoiceSummary><inv:homeCurrency>'
                . '<typ:priceNone>' . $amount . '</typ:priceNone><typ:priceLow>0</typ:priceLow>'
                . '<typ:priceLowVAT>0</typ:priceLowVAT><typ:priceHigh>0</typ:priceHigh>'
                . '<typ:priceHighVAT>0</typ:priceHighVAT></inv:homeCurrency></inv:invoiceSummary>'
                . $liquidations . '</lst:invoice>';
        };
        $liquidation = static fn (string $bank, string $date, float $amount): string =>
            '<typ:liquidation><typ:id>' . abs(crc32($bank . 'liq')) . '</typ:id><typ:date>' . $date . '</typ:date><typ:sourceAgenda>bank</typ:sourceAgenda>'
            . '<typ:sourceDocument><typ:id>' . abs(crc32($bank)) . '</typ:id><typ:number>' . $bank . '</typ:number></typ:sourceDocument>'
            . '<typ:amount>' . $amount . '</typ:amount></typ:liquidation>';
        self::file($dir . '/18_faktury_receivable.xml', '<lst:listInvoice version="2.0" state="ok">'
            . $document('26OP0001', 'UN', 1200, '2026-02-01', 1200) . '</lst:listInvoice>');
        self::file($dir . '/26_faktury_commitment.xml', '<lst:listInvoice version="2.0" state="ok">'
            . $document('26OZ0001', 'PN', 800, '2026-02-02', 800)
            . ($settled ? $document('26OZ0002', 'PN', 300, '2026-02-03', 0, '<inv:liquidations>'
                    . $liquidation('BAN0010020', '2026-02-10', 100) . $liquidation('BAN0010021', '2026-02-12', 200) . '</inv:liquidations>')
                . $document('26OZM0001', 'PN', 500, '2026-02-04', 500)
                . $document('26OZB0001', 'PN', 900, '2026-02-05', 500, '<inv:liquidations>'
                    . $liquidation('BAN0010022', '2026-02-20', 400) . '</inv:liquidations>', 'Podíl na zisku', 'BEZ364000')
                . $document('26OZD0001', 'PN', 1000, '2026-02-06', 0, '<inv:liquidations>'
                    . $liquidation('BAN0010023', '2026-03-10', 1000) . '</inv:liquidations>', 'Daň z příjmů (záloha) 1/4', 'BEZ341000', '2026-03-16')
                . $document('26OZD0002', 'PN', 2000, '2026-02-06', 2000, '', 'Odvod daně z příjmů - doplatek', 'BEZ341000', '2026-04-01') : '')
            . '</lst:listInvoice>');
        if ($settled) {
            $append($dir . '/29_banka.xml', '</lst:listBank>',
                self::bank('BAN0010020', 'expense', '2026-02-10', 100, '', 'Pronajímatel Test s.r.o.')
                . self::bank('BAN0010021', 'expense', '2026-02-12', 200, '', 'Pronajímatel Test s.r.o.')
                . self::bank('BAN0010022', 'expense', '2026-02-20', 400, '', 'Pronajímatel Test s.r.o.')
                . self::bank('BAN0010023', 'expense', '2026-03-10', 1000, '', 'Finanční úřad'));
        }
    }

    /** Mzda zaměstnance bez vlastního zápisu, předpis nese interní doklad mezd ({@see withPayrollItems()}). */
    public const PAYROLL_WAGE = '26MZ0001';
    /** Pojistné bez členění DPH (MDB export) s vlastním zápisem 524/336 ({@see withPayrollItems()}). */
    public const PAYROLL_INSURANCE = '26OM0001';
    /** Daň ze mzdy za prosinec minulého roku, předpis je v počátečním stavu ({@see withPayrollItems()}). */
    public const PAYROLL_OPENING_TAX = '25MZ0012';

    /**
     * Doplní agendu z {@see withOtherItems()} (`$settled = true`) o mzdové závazky, které
     * firma v MyÚčtu nepočítá:
     *   - mzda zaměstnance na 331 (předkontace „bez"), předpis je interní doklad mezd 521/331,
     *   - pojistné bez členění DPH s vlastním zápisem 524/336, uhrazené bankou,
     *   - daň ze mzdy na 342 z minulého roku bez zápisu v roce agendy (počáteční stav).
     */
    public static function withPayrollItems(string $dir): void
    {
        $item = static fn (string $number, string $date, string $text, float $amount, string $rule, string $vat, string $liquidations = ''): string =>
            '<lst:invoice version="2.0"><inv:invoiceHeader>'
            . '<inv:number><typ:numberRequested>' . $number . '</typ:numberRequested></inv:number>'
            . '<inv:date>' . $date . '</inv:date><inv:dateAccounting>' . $date . '</inv:dateAccounting><inv:dateDue>2026-02-20</inv:dateDue>'
            . '<inv:text>' . $text . '</inv:text>' . ($rule !== '' ? '<inv:accounting><typ:ids>' . $rule . '</typ:ids></inv:accounting>' : '')
            . ($vat !== '' ? '<inv:classificationVAT><typ:ids>' . $vat . '</typ:ids></inv:classificationVAT>' : '')
            . '<inv:partnerIdentity><typ:address><typ:company>Zaměstnanci Test</typ:company></typ:address></inv:partnerIdentity>'
            . '<inv:liquidation><typ:amountHome>' . ($liquidations === '' ? $amount : 0) . '</typ:amountHome></inv:liquidation>'
            . '</inv:invoiceHeader><inv:invoiceSummary><inv:homeCurrency>'
            . '<typ:priceNone>' . $amount . '</typ:priceNone><typ:priceLow>0</typ:priceLow>'
            . '<typ:priceLowVAT>0</typ:priceLowVAT><typ:priceHigh>0</typ:priceHigh>'
            . '<typ:priceHighVAT>0</typ:priceHighVAT></inv:homeCurrency></inv:invoiceSummary>' . $liquidations . '</lst:invoice>';
        self::append($dir . '/02_uctova_osnova.xml', '</lst:listAccount>',
            '<lst:itemAccount id="331000" code="331000" name="Zaměstnanci"/>'
            . '<lst:itemAccount id="342000" code="342000" name="Ostatní přímé daně"/>'
            . '<lst:itemAccount id="521000" code="521000" name="Mzdové náklady"/>');
        self::append($dir . '/03_predkontace_pu.xml', '</lst:listAccounting>',
            '<lst:itemAccounting id="4" code="BEZ331000" accounting="Mzdy" debit="331000" agenda="commitment"/>'
            . '<lst:itemAccounting id="5" code="BEZ342000" accounting="Daň ze mzdy" debit="342000" agenda="commitment"/>');
        self::append($dir . '/26_faktury_commitment.xml', '</lst:listInvoice>',
            $item(self::PAYROLL_WAGE, '2026-02-08', 'Mzda zaměstnance 1/2026', 20000, 'BEZ331000', 'PN')
            . $item(self::PAYROLL_INSURANCE, '2026-02-08', 'Sociální pojištění 1/2026', 6000, '', '',
                '<inv:liquidations><typ:liquidation><typ:id>' . abs(crc32('BAN0010030liq')) . '</typ:id><typ:date>2026-02-18</typ:date>'
                . '<typ:sourceAgenda>bank</typ:sourceAgenda><typ:sourceDocument><typ:id>' . abs(crc32('BAN0010030')) . '</typ:id>'
                . '<typ:number>BAN0010030</typ:number></typ:sourceDocument><typ:amount>6000</typ:amount></typ:liquidation></inv:liquidations>')
            . $item(self::PAYROLL_OPENING_TAX, '2025-12-31', 'Daň ze mzdy 12/2025', 1500, 'BEZ342000', 'PN'));
        self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Interní doklady', '26IN0010', 'Mzdy 1/2026', 20000, '521000', '331000', '2026-01-31')
            . self::entry('Interní doklady', '26IN0011', 'Záloha daně ze mzdy 1/2026', 3000, '331000', '342000', '2026-01-31')
            . self::entry('Ostatní závazky', self::PAYROLL_INSURANCE, 'Sociální pojištění 1/2026', 6000, '524000', '336000', '2026-02-08')
            . self::entry('Banka', 'BAN0010030', 'Úhrada pojistného', 6000, '336000', '221001', '2026-02-18'));
        self::append($dir . '/29_banka.xml', '</lst:listBank>',
            self::bank('BAN0010030', 'expense', '2026-02-18', 6000, '', 'Správa sociálního zabezpečení Test'));
    }

    /** Daň ze mzdy s vlastním zápisem 331/342, variabilním symbolem a účtem finančního úřadu ({@see withPayrollTaxLiability()}). */
    public const PAYROLL_TAX = '26OZF0001';
    public const PAYROLL_TAX_VS = '7720001234';

    /**
     * Doplní agendu z {@see withPayrollItems()} o neuhrazenou daň ze mzdy jako ostatní závazek
     * s vlastním zápisem 331/342, variabilním symbolem a účtem protistrany
     * ({@see PARTNER_ACCOUNT}/{@see PARTNER_BANK}). Úhradu dostane až v MyÚčtu. `$symPar` =
     * párovací symbol dokladu (dataPack PAMICY ho do POHODY předává).
     */
    public static function withPayrollTaxLiability(string $dir, string $symPar = ''): void
    {
        self::append($dir . '/26_faktury_commitment.xml', '</lst:listInvoice>',
            '<lst:invoice version="2.0"><inv:invoiceHeader>'
            . '<inv:number><typ:numberRequested>' . self::PAYROLL_TAX . '</typ:numberRequested></inv:number>'
            . '<inv:symVar>' . self::PAYROLL_TAX_VS . '</inv:symVar>'
            . ($symPar !== '' ? '<inv:symPar>' . $symPar . '</inv:symPar>' : '')
            . '<inv:date>2026-03-05</inv:date><inv:dateAccounting>2026-03-05</inv:dateAccounting><inv:dateDue>2026-03-20</inv:dateDue>'
            . '<inv:text>Daň ze mzdy 2/2026</inv:text><inv:classificationVAT><typ:ids>PN</typ:ids></inv:classificationVAT>'
            . '<inv:partnerIdentity><typ:address><typ:company>Finanční úřad Test</typ:company></typ:address></inv:partnerIdentity>'
            . '<inv:paymentAccount><typ:accountNo>' . self::PARTNER_ACCOUNT . '</typ:accountNo><typ:bankCode>' . self::PARTNER_BANK . '</typ:bankCode></inv:paymentAccount>'
            . '<inv:liquidation><typ:amountHome>2500</typ:amountHome></inv:liquidation>'
            . '</inv:invoiceHeader><inv:invoiceSummary><inv:homeCurrency>'
            . '<typ:priceNone>2500</typ:priceNone><typ:priceLow>0</typ:priceLow>'
            . '<typ:priceLowVAT>0</typ:priceLowVAT><typ:priceHigh>0</typ:priceHigh>'
            . '<typ:priceHighVAT>0</typ:priceHighVAT></inv:homeCurrency></inv:invoiceSummary></lst:invoice>');
        self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Ostatní závazky', self::PAYROLL_TAX, 'Daň ze mzdy 2/2026', 2500, '331000', '342000', '2026-03-05'));
    }

    /** Tatáž mzda zaměstnance v POHODĚ podruhé, jiným číslem ({@see withDuplicatePayrollWage()}). */
    public const PAYROLL_WAGE_DUPLICATE = '26MZ0002';

    /**
     * Doplní agendu z {@see withPayrollItems()} o druhý závazek téže mzdy (jiné číslo, stejný
     * zaměstnanec, částka i měsíc, předkontace „bez"). Předpis v interním dokladu mezd je jen
     * jeden, druhý závazek ho nemá.
     */
    public static function withDuplicatePayrollWage(string $dir): void
    {
        self::append($dir . '/26_faktury_commitment.xml', '</lst:listInvoice>',
            '<lst:invoice version="2.0"><inv:invoiceHeader>'
            . '<inv:number><typ:numberRequested>' . self::PAYROLL_WAGE_DUPLICATE . '</typ:numberRequested></inv:number>'
            . '<inv:date>2026-02-08</inv:date><inv:dateAccounting>2026-02-08</inv:dateAccounting><inv:dateDue>2026-02-20</inv:dateDue>'
            . '<inv:text>Mzda zaměstnance 1/2026</inv:text><inv:accounting><typ:ids>BEZ331000</typ:ids></inv:accounting>'
            . '<inv:classificationVAT><typ:ids>PN</typ:ids></inv:classificationVAT>'
            . '<inv:partnerIdentity><typ:address><typ:company>Zaměstnanci Test</typ:company></typ:address></inv:partnerIdentity>'
            . '<inv:liquidation><typ:amountHome>20000</typ:amountHome></inv:liquidation>'
            . '</inv:invoiceHeader><inv:invoiceSummary><inv:homeCurrency>'
            . '<typ:priceNone>20000</typ:priceNone><typ:priceLow>0</typ:priceLow>'
            . '<typ:priceLowVAT>0</typ:priceLowVAT><typ:priceHigh>0</typ:priceHigh>'
            . '<typ:priceHighVAT>0</typ:priceHighVAT></inv:homeCurrency></inv:invoiceSummary></lst:invoice>');
    }

    /** Mzda za prosinec minulého roku vyplacená v lednu ({@see withDecemberWagePaidInJanuary()}). */
    public const PAYROLL_DECEMBER_WAGE = '26MZ0099';

    /**
     * Doplní agendu z {@see withPayrollItems()} o mzdu za prosinec minulého roku s datem výplaty
     * 10. 1. (předkontace „bez"). Předpis je v počátečním stavu, lednový předpis mezd (31. 1.)
     * patří lednové mzdě.
     */
    public static function withDecemberWagePaidInJanuary(string $dir): void
    {
        self::append($dir . '/26_faktury_commitment.xml', '</lst:listInvoice>',
            '<lst:invoice version="2.0"><inv:invoiceHeader>'
            . '<inv:number><typ:numberRequested>' . self::PAYROLL_DECEMBER_WAGE . '</typ:numberRequested></inv:number>'
            . '<inv:date>2026-01-10</inv:date><inv:dateAccounting>2026-01-10</inv:dateAccounting><inv:dateDue>2026-01-15</inv:dateDue>'
            . '<inv:text>Mzda zaměstnance 12/2025</inv:text><inv:accounting><typ:ids>BEZ331000</typ:ids></inv:accounting>'
            . '<inv:classificationVAT><typ:ids>PN</typ:ids></inv:classificationVAT>'
            . '<inv:partnerIdentity><typ:address><typ:company>Zaměstnanci Test</typ:company></typ:address></inv:partnerIdentity>'
            . '<inv:liquidation><typ:amountHome>20000</typ:amountHome></inv:liquidation>'
            . '</inv:invoiceHeader><inv:invoiceSummary><inv:homeCurrency>'
            . '<typ:priceNone>20000</typ:priceNone><typ:priceLow>0</typ:priceLow>'
            . '<typ:priceLowVAT>0</typ:priceLowVAT><typ:priceHigh>0</typ:priceHigh>'
            . '<typ:priceHighVAT>0</typ:priceHighVAT></inv:homeCurrency></inv:invoiceSummary></lst:invoice>');
    }

    /** Mzda druhého zaměstnance se stejnou částkou a nižším číslem dokladu ({@see withSecondEmployeeWage()}). */
    public const PAYROLL_SECOND_WAGE = '26MZ0000';

    /**
     * Doplní agendu z {@see withPayrollItems()} o mzdu druhého zaměstnance (jiný partner,
     * stejná částka 20 000 Kč a datum) a lednový předpis mezd v interním dokladu pro ni.
     */
    public static function withSecondEmployeeWage(string $dir): void
    {
        self::append($dir . '/26_faktury_commitment.xml', '</lst:listInvoice>',
            '<lst:invoice version="2.0"><inv:invoiceHeader>'
            . '<inv:number><typ:numberRequested>' . self::PAYROLL_SECOND_WAGE . '</typ:numberRequested></inv:number>'
            . '<inv:date>2026-02-08</inv:date><inv:dateAccounting>2026-02-08</inv:dateAccounting><inv:dateDue>2026-02-20</inv:dateDue>'
            . '<inv:text>Mzda zaměstnance 1/2026</inv:text><inv:accounting><typ:ids>BEZ331000</typ:ids></inv:accounting>'
            . '<inv:classificationVAT><typ:ids>PN</typ:ids></inv:classificationVAT>'
            . '<inv:partnerIdentity><typ:address><typ:company>Zaměstnanec Druhý Test</typ:company></typ:address></inv:partnerIdentity>'
            . '<inv:liquidation><typ:amountHome>20000</typ:amountHome></inv:liquidation>'
            . '</inv:invoiceHeader><inv:invoiceSummary><inv:homeCurrency>'
            . '<typ:priceNone>20000</typ:priceNone><typ:priceLow>0</typ:priceLow>'
            . '<typ:priceLowVAT>0</typ:priceLowVAT><typ:priceHigh>0</typ:priceHigh>'
            . '<typ:priceHighVAT>0</typ:priceHighVAT></inv:homeCurrency></inv:invoiceSummary></lst:invoice>');
        self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Interní doklady', '26IN0012', 'Mzdy 1/2026 druhý zaměstnanec', 20000, '521000', '331000', '2026-01-31'));
    }

    /**
     * Interní doklad na začátku února se srážkou na Má dáti 331 (331/342), bez předpisu mezd
     * na Dal 331 ({@see withPayrollItems()}). Měsíc lednové mzdy s datem 8. 2. nemění.
     */
    public static function withEarlyFebruaryDeduction(string $dir): void
    {
        self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Interní doklady', '26IN0014', 'Srážka ze mzdy', 1000, '331000', '342000', '2026-02-03'));
    }

    /** Ostatní závazek uhrazený v minulém roce ({@see withOtherItemSettlements()}). */
    public const OTHER_ITEM_PAID_EARLIER = '26OZP0001';
    /** Ostatní závazek uhrazený pokladnou ({@see withOtherItemSettlements()}). */
    public const OTHER_ITEM_PAID_BY_CASH = '26OZC0001';

    /**
     * Doplní agendu z {@see withOtherItems()} (`$settled = true`) o závazek, který POHODA vede
     * jako uhrazený bez pohybu v roce agendy, a o závazek uhrazený výdejovým pokladním dokladem.
     */
    public static function withOtherItemSettlements(string $dir): void
    {
        $item = static fn (string $number, float $amount, string $rule, string $liquidations): string =>
            '<lst:invoice version="2.0"><inv:invoiceHeader>'
            . '<inv:number><typ:numberRequested>' . $number . '</typ:numberRequested></inv:number>'
            . '<inv:date>2026-02-07</inv:date><inv:dateAccounting>2026-02-07</inv:dateAccounting><inv:dateDue>2026-03-01</inv:dateDue>'
            . '<inv:text>Pojistné</inv:text>' . ($rule !== '' ? '<inv:accounting><typ:ids>' . $rule . '</typ:ids></inv:accounting>' : '')
            . '<inv:classificationVAT><typ:ids>PN</typ:ids></inv:classificationVAT>'
            . '<inv:partnerIdentity><typ:address><typ:company>Pojišťovna Test a.s.</typ:company></typ:address></inv:partnerIdentity>'
            . '<inv:liquidation><typ:amountHome>0</typ:amountHome></inv:liquidation>'
            . '</inv:invoiceHeader><inv:invoiceSummary><inv:homeCurrency>'
            . '<typ:priceNone>' . $amount . '</typ:priceNone><typ:priceLow>0</typ:priceLow>'
            . '<typ:priceLowVAT>0</typ:priceLowVAT><typ:priceHigh>0</typ:priceHigh>'
            . '<typ:priceHighVAT>0</typ:priceHighVAT></inv:homeCurrency></inv:invoiceSummary>' . $liquidations . '</lst:invoice>';
        self::append($dir . '/26_faktury_commitment.xml', '</lst:listInvoice>',
            $item(self::OTHER_ITEM_PAID_EARLIER, 700, 'BEZ364000', '')
            . $item(self::OTHER_ITEM_PAID_BY_CASH, 250, '', '<inv:liquidations><typ:liquidation><typ:id>' . abs(crc32('26VP0001liq')) . '</typ:id>'
                . '<typ:date>2026-02-15</typ:date><typ:sourceAgenda>voucher</typ:sourceAgenda>'
                . '<typ:sourceDocument><typ:number>26VP0001</typ:number></typ:sourceDocument><typ:amount>250</typ:amount></typ:liquidation></inv:liquidations>'));
        self::append($dir . '/02_uctova_osnova.xml', '</lst:listAccount>', '<lst:itemAccount id="211000" code="211000" name="Pokladna"/>');
        self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Ostatní závazky', self::OTHER_ITEM_PAID_BY_CASH, 'Pojistné', 250, '518000', '325000', '2026-02-07')
            . self::entry('Pokladna', '26VP0001', 'Úhrada pojistného', 250, '325000', '211000', '2026-02-15'));
        self::file($dir . '/28_pokladna.xml', '<lst:listVoucher version="2.0" state="ok"><lst:voucher version="2.0"><vch:voucherHeader>'
            . '<vch:voucherType>expense</vch:voucherType><vch:cashAccount><typ:ids>HP</typ:ids></vch:cashAccount>'
            . '<vch:number><typ:numberRequested>26VP0001</typ:numberRequested></vch:number>'
            . '<vch:date>2026-02-15</vch:date><vch:datePayment>2026-02-15</vch:datePayment><vch:text>Úhrada pojistného</vch:text>'
            . '<vch:classificationVAT><typ:ids>PN</typ:ids></vch:classificationVAT>'
            . '</vch:voucherHeader><vch:voucherSummary><vch:homeCurrency><typ:priceNone>250</typ:priceNone>'
            . '<typ:priceLow>0</typ:priceLow><typ:priceLowVAT>0</typ:priceLowVAT><typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT>0</typ:priceHighVAT>'
            . '</vch:homeCurrency></vch:voucherSummary></lst:voucher></lst:listVoucher>');
    }

    /** Přeplatek odběratele s protiúčtem a symbolem na 315.999 ({@see withOverpayments()}). */
    public const OVERPAYMENT_BANK = 'BAN0020001';

    /**
     * Pohyby zaúčtované přímo na analytiky přeplatků 315.999 a 325.999, bez dokladu v agendě
     * ostatních pohledávek a závazků:
     *   - 315.999: přeplatek 1 500 s protiúčtem a symbolem; platba a vrácení 700 téhož protiúčtu;
     *     přeplatek 100 zaúčtovaný vedle úhrady faktury na 311 (`BAN0010001`),
     *   - 325.999: naše chybná platba 900 jen s názvem a symbolem; příjem 400 a vrácení 100
     *     téhož názvu; pokladní příjem 350.
     */
    public static function withOverpayments(string $dir): void
    {
        self::overpaymentAccounts($dir);
        self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Banka', self::OVERPAYMENT_BANK, 'Přeplatek', 1500, '221001', '315999', '2026-03-02')
            . self::entry('Banka', 'BAN0020002', 'Chybná platba', 700, '221001', '315999', '2026-03-05')
            . self::entry('Banka', 'BAN0020003', 'Vrácení chybné platby', 700, '315999', '221001', '2026-03-09')
            . self::entry('Banka', 'BAN0010001', 'Přeplatek k faktuře', 100, '221001', '315999', '2026-01-15')
            . self::entry('Banka', 'BAN0020004', 'Chybná platba dodavateli', 900, '325999', '221001', '2026-03-12')
            . self::entry('Banka', 'BAN0020005', 'Příjem bez dokladu', 400, '221001', '325999', '2026-03-15')
            . self::entry('Banka', 'BAN0020006', 'Částečné vrácení', 100, '325999', '221001', '2026-03-20')
            . self::entry('Pokladna', '26PP0001', 'Přeplatek v hotovosti', 350, '211000', '325999', '2026-03-22'));
        self::append($dir . '/29_banka.xml', '</lst:listBank>',
            self::bank(self::OVERPAYMENT_BANK, 'receipt', '2026-03-02', 1500, '2026101', 'Odběratel Přeplatek s.r.o.', self::PARTNER_ACCOUNT)
            . self::bank('BAN0020002', 'receipt', '2026-03-05', 700, '', 'Omyl Test s.r.o.', self::OTHER_ACCOUNT)
            . self::bank('BAN0020003', 'expense', '2026-03-09', 700, '', 'Omyl Test s.r.o.', self::OTHER_ACCOUNT)
            . self::bank('BAN0020004', 'expense', '2026-03-12', 900, '2026102', 'Dodavatel Přeplatek s.r.o.')
            . self::bank('BAN0020005', 'receipt', '2026-03-15', 400, '', 'Vratka Test s.r.o.')
            . self::bank('BAN0020006', 'expense', '2026-03-20', 100, '', 'Vratka Test s.r.o.'));
        $bank = (string) file_get_contents($dir . '/29_banka.xml');
        file_put_contents($dir . '/29_banka.xml', preg_replace('~(<bnk:number>BAN0010001</bnk:number>.*?<typ:priceNone>)1210~s', '${1}1310', $bank, 1));
        self::file($dir . '/28_pokladna.xml', '<lst:listVoucher version="2.0" state="ok"><lst:voucher version="2.0"><vch:voucherHeader>'
            . '<vch:voucherType>receipt</vch:voucherType><vch:cashAccount><typ:ids>HP</typ:ids></vch:cashAccount>'
            . '<vch:number><typ:numberRequested>26PP0001</typ:numberRequested></vch:number>'
            . '<vch:date>2026-03-22</vch:date><vch:datePayment>2026-03-22</vch:datePayment><vch:text>Přeplatek v hotovosti</vch:text>'
            . '<vch:classificationVAT><typ:ids>UN</typ:ids></vch:classificationVAT>'
            . '<vch:partnerIdentity><typ:address><typ:company>Hotovost Test s.r.o.</typ:company></typ:address></vch:partnerIdentity>'
            . '</vch:voucherHeader><vch:voucherSummary><vch:homeCurrency><typ:priceNone>350</typ:priceNone>'
            . '<typ:priceLow>0</typ:priceLow><typ:priceLowVAT>0</typ:priceLowVAT><typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT>0</typ:priceHighVAT>'
            . '</vch:homeCurrency></vch:voucherSummary></lst:voucher></lst:listVoucher>');
    }

    /** Pozdější vrácení přeplatku {@see OVERPAYMENT_BANK} (doplní se do novějšího exportu). */
    public static function withOverpaymentRefund(string $dir): void
    {
        self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Banka', 'BAN0020009', 'Vrácení přeplatku', 1500, '315999', '221001', '2026-06-01'));
        self::append($dir . '/29_banka.xml', '</lst:listBank>',
            self::bank('BAN0020009', 'expense', '2026-06-01', 1500, '', 'Odběratel Přeplatek s.r.o.', self::PARTNER_ACCOUNT));
    }

    /** Příjem 250 na 315.999 bez partnera, symbolu i protiúčtu. */
    public static function withUnclearOverpayment(string $dir): void
    {
        self::overpaymentAccounts($dir);
        self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Banka', 'BAN0020007', 'Neznámá platba', 250, '221001', '315999', '2026-03-25'));
        self::append($dir . '/29_banka.xml', '</lst:listBank>',
            self::bank('BAN0020007', 'receipt', '2026-03-25', 250, '', ''));
    }

    /**
     * Vrácení přeplatku z počátečního stavu: 1 000 na straně Dal 315.999 přinesl počáteční
     * stav, v roce je jen pohyb, který ho vrací. Účet má nulový zůstatek.
     */
    public static function withOpeningOverpaymentRefund(string $dir): void
    {
        self::overpaymentAccounts($dir);
        self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', 1000, '701000', '315999', '2026-01-01')
            . self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', 1000, '411000', '701000', '2026-01-01')
            . self::entry('Banka', 'BAN0020008', 'Vrácení přeplatku z minulého roku', 1000, '315999', '221001', '2026-02-20'));
        self::append($dir . '/29_banka.xml', '</lst:listBank>',
            self::bank('BAN0020008', 'expense', '2026-02-20', 1000, '', 'Starý Přeplatek s.r.o.', self::PARTNER_ACCOUNT));
    }

    private static function overpaymentAccounts(string $dir): void
    {
        self::append($dir . '/02_uctova_osnova.xml', '</lst:listAccount>',
            '<lst:itemAccount id="211000" code="211000" name="Pokladna"/>'
            . '<lst:itemAccount id="315999" code="315999" name="Přeplatky odběratelů"/>'
            . '<lst:itemAccount id="325999" code="325999" name="Přeplatky dodavatelům"/>');
    }

    /**
     * Nezaúčtovaný pohyb v prosinci se stejným číslem jako zaúčtovaná úhrada z února: číselná
     * řada banky se opakuje, agenda vede oba. Vyžaduje {@see withOtherItems()} (`$settled = true`).
     */
    public static function withRepeatedBankNumber(string $dir): void
    {
        $bank = self::bank('BAN0010020', 'expense', '2026-12-20', 77, '', 'Dodavatel Test s.r.o.');
        self::append($dir . '/29_banka.xml', '</lst:listBank>',
            str_replace('<bnk:id>' . abs(crc32('BAN0010020')) . '</bnk:id>', '<bnk:id>999001</bnk:id>', $bank));
    }

    /**
     * Agenda z {@see write()} v osnově pro neziskové organizace: vlastní zdroje na 901
     * místo 411, jako má POHODA pro nevýdělečné organizace.
     */
    public static function withNonprofitChart(string $dir): void
    {
        foreach (['/02_uctova_osnova.xml', '/01_ucetni_denik.xml'] as $file) {
            $source = (string) file_get_contents($dir . $file);
            file_put_contents($dir . $file, str_replace(['411000', '701000', '568000'], ['901000', '961000', '549000'], $source));
        }
        $chart = (string) file_get_contents($dir . '/02_uctova_osnova.xml');
        if (!str_contains($chart, '901000')) {
            self::append($dir . '/02_uctova_osnova.xml', '</lst:listAccount>', '<lst:itemAccount id="901000" code="901000" name="Vlastní jmění"/>');
        }
    }

    /** Přijatá faktura částečně uhrazená v minulém roce ({@see withPurchasePaidEarlier()}). */
    public const PURCHASE_PAID_EARLIER = '25PF0099';

    /**
     * Přijatá faktura minulého roku z 1 000 Kč, z toho 600 Kč uhrazeno v minulém roce, zůstává 400 Kč.
     * Pohyb minulého roku v agendě není a v deníku roku agendy zápis nemá.
     */
    public static function withPurchasePaidEarlier(string $dir): void
    {
        self::append($dir . '/20_faktury_receivedInvoice.xml', '</lst:listInvoice>',
            '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>receivedInvoice</inv:invoiceType>'
            . '<inv:number><typ:numberRequested>' . self::PURCHASE_PAID_EARLIER . '</typ:numberRequested></inv:number>'
            . '<inv:symVar>2599</inv:symVar><inv:originalDocument>RE-2025-99</inv:originalDocument><inv:date>2025-11-15</inv:date><inv:dateTax>2025-11-15</inv:dateTax>'
            . '<inv:dateAccounting>2025-11-15</inv:dateAccounting><inv:dateDue>2025-12-01</inv:dateDue>'
            . '<inv:classificationVAT><typ:ids>PN</typ:ids></inv:classificationVAT><inv:text>Leasing</inv:text>'
            . '<inv:partnerIdentity><typ:address><typ:company>Leasing Test a.s.</typ:company></typ:address></inv:partnerIdentity>'
            . '<inv:liquidation><typ:amountHome>400</typ:amountHome></inv:liquidation></inv:invoiceHeader>'
            . '<inv:invoiceSummary><inv:homeCurrency><typ:priceNone>1000</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT>0</typ:priceLowVAT>'
            . '<typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT>0</typ:priceHighVAT></inv:homeCurrency></inv:invoiceSummary>'
            . '<inv:liquidations><typ:liquidation><typ:id>' . abs(crc32('25PF0099liq')) . '</typ:id><typ:date>2025-12-10</typ:date><typ:sourceAgenda>bank</typ:sourceAgenda>'
            . '<typ:sourceDocument><typ:number>BAN9990001</typ:number></typ:sourceDocument><typ:amount>600</typ:amount></typ:liquidation></inv:liquidations></lst:invoice>');
    }

    /** Přijatá faktura se zaokrouhlením v sazbě mimo přiznání ({@see withRoundingItemOutsideReturn()}). */
    public const PURCHASE_ROUNDING_PN = '26PF0097';

    /**
     * Přijatá faktura 26PF0097 v členění `PD`: služba 1 000 + 210 Kč a položka
     * „Zaokrouhlení (21 %)" 0,83 + 0,17 Kč s členěním `PN`, celkem 1 211 Kč. Rekapitulace
     * POHODY vede zaokrouhlení v základní sazbě, do přiznání ho ale nezahrne.
     */
    public static function withRoundingItemOutsideReturn(string $dir): void
    {
        $item = static fn (string $text, float $base, float $vat, string $class): string =>
            '<inv:invoiceItem><inv:text>' . $text . '</inv:text><inv:quantity>1</inv:quantity><inv:rateVAT>high</inv:rateVAT>'
            . '<inv:homeCurrency><typ:unitPrice>' . $base . '</typ:unitPrice><typ:price>' . $base . '</typ:price><typ:priceVAT>' . $vat . '</typ:priceVAT><typ:priceSum>' . ($base + $vat) . '</typ:priceSum></inv:homeCurrency>'
            . ($class !== '' ? '<inv:classificationVAT><typ:ids>' . $class . '</typ:ids></inv:classificationVAT>' : '') . '</inv:invoiceItem>';
        self::append($dir . '/20_faktury_receivedInvoice.xml', '</lst:listInvoice>',
            '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>receivedInvoice</inv:invoiceType>'
            . '<inv:number><typ:numberRequested>' . self::PURCHASE_ROUNDING_PN . '</typ:numberRequested></inv:number>'
            . '<inv:symVar>2697</inv:symVar><inv:originalDocument>RE-2026-97</inv:originalDocument><inv:date>2026-02-17</inv:date><inv:dateTax>2026-02-17</inv:dateTax>'
            . '<inv:dateAccounting>2026-02-17</inv:dateAccounting><inv:dateDue>2026-03-03</inv:dateDue>'
            . '<inv:classificationVAT><typ:ids>PD</typ:ids></inv:classificationVAT><inv:text>Telefon</inv:text>'
            . self::partner('inv', 'Dodavatel Test s.r.o.', self::VENDOR_ICO, 'CZ' . self::VENDOR_ICO)
            . '<inv:liquidation><typ:amountHome>1211</typ:amountHome></inv:liquidation></inv:invoiceHeader>'
            . '<inv:invoiceDetail>' . $item('Telefon', 1000, 210, '') . $item('Zaokrouhlení (21 %)', 0.83, 0.17, 'PN') . '</inv:invoiceDetail>'
            . '<inv:invoiceSummary><inv:homeCurrency><typ:priceNone>0</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT rate="12">0</typ:priceLowVAT>'
            . '<typ:priceLowSum>0</typ:priceLowSum><typ:priceHigh>1000.83</typ:priceHigh><typ:priceHighVAT rate="21">210.17</typ:priceHighVAT><typ:priceHighSum>1211</typ:priceHighSum>'
            . '<typ:round><typ:priceRound>0</typ:priceRound></typ:round></inv:homeCurrency></inv:invoiceSummary></lst:invoice>');
        self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Přijaté faktury', self::PURCHASE_ROUNDING_PN, 'Telefon', 1000.83, '518000', '321001', '2026-02-17')
            . self::entry('Přijaté faktury', self::PURCHASE_ROUNDING_PN, 'DPH', 210.17, '343011', '321001', '2026-02-17'));
    }

    /** Přijatá faktura v EUR uhrazená podle POHODY zápočtem ({@see withForeignPurchasePaidOutside()}). */
    public const PURCHASE_EUR_PAID_OUTSIDE = '26PF0098';

    /**
     * Přijatá faktura 26PF0098 na 200 EUR (kurz 25, 5 000 Kč), kterou POHODA vede jako
     * uhrazenou (zůstatek 0 Kč) zápočtem interním dokladem bez pohybu v bance. Úhrada POHODY je
     * v Kč a částku v měně dokladu nenese.
     */
    public static function withForeignPurchasePaidOutside(string $dir): void
    {
        self::append($dir . '/20_faktury_receivedInvoice.xml', '</lst:listInvoice>',
            '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>receivedInvoice</inv:invoiceType>'
            . '<inv:number><typ:numberRequested>' . self::PURCHASE_EUR_PAID_OUTSIDE . '</typ:numberRequested></inv:number>'
            . '<inv:symVar>2698</inv:symVar><inv:originalDocument>RE-2026-98</inv:originalDocument><inv:date>2026-02-10</inv:date><inv:dateTax>2026-02-10</inv:dateTax>'
            . '<inv:dateAccounting>2026-02-10</inv:dateAccounting><inv:dateDue>2026-02-24</inv:dateDue>'
            . '<inv:classificationVAT><typ:ids>PN</typ:ids></inv:classificationVAT><inv:text>Pronájem stánku</inv:text>'
            . '<inv:partnerIdentity><typ:address><typ:company>Messe Test GmbH</typ:company><typ:city>Berlin</typ:city>'
            . '<typ:country><typ:ids>DE</typ:ids></typ:country></typ:address></inv:partnerIdentity>'
            . '<inv:liquidation><typ:amountHome>0</typ:amountHome><typ:date>2026-02-20</typ:date></inv:liquidation></inv:invoiceHeader>'
            . '<inv:invoiceSummary><inv:homeCurrency><typ:priceNone>5000</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT>0</typ:priceLowVAT>'
            . '<typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT>0</typ:priceHighVAT></inv:homeCurrency>'
            . '<inv:foreignCurrency><typ:currency><typ:ids>EUR</typ:ids></typ:currency><typ:rate>25</typ:rate><typ:priceSum>200</typ:priceSum></inv:foreignCurrency></inv:invoiceSummary>'
            . '<inv:liquidations><typ:liquidation><typ:id>' . abs(crc32('26PF0098liq')) . '</typ:id><typ:date>2026-02-20</typ:date><typ:sourceAgenda>internalDocuments</typ:sourceAgenda>'
            . '<typ:sourceDocument><typ:number>26ID9998</typ:number></typ:sourceDocument><typ:amount>5000</typ:amount></typ:liquidation></inv:liquidations></lst:invoice>');
    }

    /** Vydaná faktura minulého roku uhrazená zčásti v minulém roce ({@see withIssuedPaidEarlier()}). */
    public const ISSUED_PAID_EARLIER = '25FV0098';

    /**
     * Vydaná faktura 25FV0098 na 1 000 Kč mimo DPH z listopadu minulého roku, kterou POHODA
     * přenesla do agendy: 600 Kč uhrazeno 10. 12. minulého roku bankou minulé agendy, zbývá
     * 400 Kč. Počáteční stav 311 nese její zbytek 400 a neuhrazenou 25FV0099 (500).
     */
    public static function withIssuedPaidEarlier(string $dir): void
    {
        self::append($dir . '/12_faktury_issuedInvoice.xml', '</lst:listInvoice>',
            '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>issuedInvoice</inv:invoiceType>'
            . '<inv:number><typ:numberRequested>' . self::ISSUED_PAID_EARLIER . '</typ:numberRequested></inv:number>'
            . '<inv:symVar>250098</inv:symVar><inv:date>2025-11-10</inv:date><inv:dateTax>2025-11-10</inv:dateTax>'
            . '<inv:dateAccounting>2025-11-10</inv:dateAccounting><inv:dateDue>2025-11-24</inv:dateDue>'
            . '<inv:classificationVAT><typ:ids>UN</typ:ids></inv:classificationVAT><inv:text>Služby z minulého roku</inv:text>'
            . self::partner('inv', 'Odběratel Test s.r.o.', self::CUSTOMER_ICO, 'CZ' . self::CUSTOMER_ICO)
            . '<inv:liquidation><typ:amountHome>400</typ:amountHome><typ:date>2025-12-10</typ:date></inv:liquidation></inv:invoiceHeader>'
            . '<inv:invoiceSummary><inv:homeCurrency><typ:priceNone>1000</typ:priceNone><typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT rate="21">0</typ:priceHighVAT>'
            . '<typ:round><typ:priceRound>0</typ:priceRound></typ:round></inv:homeCurrency></inv:invoiceSummary>'
            . '<inv:liquidations><typ:liquidation><typ:id>' . abs(crc32('25FV0098liq')) . '</typ:id><typ:date>2025-12-10</typ:date><typ:sourceAgenda>bank</typ:sourceAgenda>'
            . '<typ:sourceDocument><typ:number>BAN9990002</typ:number></typ:sourceDocument><typ:amount>600</typ:amount></typ:liquidation></inv:liquidations></lst:invoice>');
        self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', 900, '311001', '701000', '2026-01-01')
            . self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', 900, '701000', '411000', '2026-01-01'));
    }

    /** Přijatá faktura vyrovnaná zápočtem bez pohybu peněz ({@see withPurchaseSettledByOffset()}). */
    public const PURCHASE_SETTLED_BY_OFFSET = '26PF0050';

    /**
     * Přijatá faktura 300 Kč mimo DPH, kterou POHODA vede jako uhrazenou interním dokladem
     * zápočtu (`internalDocuments`), tedy bez bankovního i pokladního dokladu.
     */
    public static function withPurchaseSettledByOffset(string $dir): void
    {
        self::append($dir . '/20_faktury_receivedInvoice.xml', '</lst:listInvoice>',
            '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>receivedInvoice</inv:invoiceType>'
            . '<inv:number><typ:numberRequested>' . self::PURCHASE_SETTLED_BY_OFFSET . '</typ:numberRequested></inv:number>'
            . '<inv:symVar>2026050</inv:symVar><inv:originalDocument>RE-2026-50</inv:originalDocument><inv:date>2026-02-01</inv:date><inv:dateTax>2026-02-01</inv:dateTax>'
            . '<inv:dateAccounting>2026-02-01</inv:dateAccounting><inv:dateDue>2026-02-15</inv:dateDue>'
            . '<inv:classificationVAT><typ:ids>PN</typ:ids></inv:classificationVAT><inv:text>Nájem</inv:text>'
            . self::partner('inv', 'Dodavatel Test s.r.o.', self::VENDOR_ICO, 'CZ' . self::VENDOR_ICO)
            . '<inv:liquidation><typ:amountHome>0</typ:amountHome><typ:date>2026-02-10</typ:date></inv:liquidation></inv:invoiceHeader>'
            . '<inv:invoiceSummary><inv:homeCurrency><typ:priceNone>300</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT>0</typ:priceLowVAT>'
            . '<typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT>0</typ:priceHighVAT></inv:homeCurrency></inv:invoiceSummary>'
            . '<inv:liquidations><typ:liquidation><typ:id>' . abs(crc32('26PF0050liq')) . '</typ:id><typ:date>2026-02-10</typ:date><typ:sourceAgenda>internalDocuments</typ:sourceAgenda>'
            . '<typ:sourceDocument><typ:number>ZAP0001</typ:number></typ:sourceDocument><typ:amount>300</typ:amount></typ:liquidation></inv:liquidations></lst:invoice>');
    }

    /** Přijatá faktura uhrazená pokladnou ({@see withPurchasePaidByCash()}). */
    public const PURCHASE_PAID_BY_CASH = '26PF0060';
    public const CASH_PAYMENT = '26VP0060';
    public const CASH_RECEIPT = '26PP0061';

    /**
     * Přijatá faktura 400 Kč mimo DPH uhrazená výdajovým pokladním dokladem 26VP0060
     * a samostatný pokladní příjem 26PP0061 za 300 Kč bez faktury. Pokladna `HP` není
     * v číselníku a v deníku agendy nemá žádný zápis.
     */
    public static function withPurchasePaidByCash(string $dir): void
    {
        self::append($dir . '/20_faktury_receivedInvoice.xml', '</lst:listInvoice>',
            '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>receivedInvoice</inv:invoiceType>'
            . '<inv:number><typ:numberRequested>' . self::PURCHASE_PAID_BY_CASH . '</typ:numberRequested></inv:number>'
            . '<inv:symVar>2026060</inv:symVar><inv:originalDocument>RE-2026-60</inv:originalDocument><inv:date>2026-02-12</inv:date><inv:dateTax>2026-02-12</inv:dateTax>'
            . '<inv:dateAccounting>2026-02-12</inv:dateAccounting><inv:dateDue>2026-02-26</inv:dateDue>'
            . '<inv:classificationVAT><typ:ids>PN</typ:ids></inv:classificationVAT><inv:text>Kancelářské potřeby</inv:text>'
            . self::partner('inv', 'Dodavatel Test s.r.o.', self::VENDOR_ICO, 'CZ' . self::VENDOR_ICO)
            . '<inv:liquidation><typ:amountHome>0</typ:amountHome><typ:date>2026-02-15</typ:date></inv:liquidation></inv:invoiceHeader>'
            . '<inv:invoiceSummary><inv:homeCurrency><typ:priceNone>400</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT>0</typ:priceLowVAT>'
            . '<typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT>0</typ:priceHighVAT></inv:homeCurrency></inv:invoiceSummary>'
            . '<inv:liquidations><typ:liquidation><typ:id>' . abs(crc32('26PF0060liq')) . '</typ:id><typ:date>2026-02-15</typ:date><typ:sourceAgenda>voucher</typ:sourceAgenda>'
            . '<typ:sourceDocument><typ:number>' . self::CASH_PAYMENT . '</typ:number></typ:sourceDocument><typ:amount>400</typ:amount></typ:liquidation></inv:liquidations></lst:invoice>');
        $voucher = static fn (string $type, string $number, string $date, float $amount, string $text): string =>
            '<lst:voucher version="2.0"><vch:voucherHeader>'
            . '<vch:voucherType>' . $type . '</vch:voucherType><vch:cashAccount><typ:ids>HP</typ:ids></vch:cashAccount>'
            . '<vch:number><typ:numberRequested>' . $number . '</typ:numberRequested></vch:number>'
            . '<vch:date>' . $date . '</vch:date><vch:datePayment>' . $date . '</vch:datePayment><vch:text>' . $text . '</vch:text>'
            . '<vch:classificationVAT><typ:ids>PN</typ:ids></vch:classificationVAT>'
            . '</vch:voucherHeader><vch:voucherSummary><vch:homeCurrency><typ:priceNone>' . $amount . '</typ:priceNone>'
            . '<typ:priceLow>0</typ:priceLow><typ:priceLowVAT>0</typ:priceLowVAT><typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT>0</typ:priceHighVAT>'
            . '</vch:homeCurrency></vch:voucherSummary></lst:voucher>';
        $vouchers = $voucher('expense', self::CASH_PAYMENT, '2026-02-15', 400, 'Úhrada kancelářských potřeb')
            . $voucher('receipt', self::CASH_RECEIPT, '2026-02-20', 300, 'Tržba v hotovosti');
        $file = $dir . '/28_pokladna.xml';
        if (is_file($file)) {
            self::append($file, '</lst:listVoucher>', $vouchers);
        } else {
            self::file($file, '<lst:listVoucher version="2.0" state="ok">' . $vouchers . '</lst:listVoucher>');
        }
    }

    public const PURCHASE_CREDIT_BY_CASH = '26DP0067';

    /**
     * Přijatý dobropis 1 000 Kč mimo DPH, který dodavatel vyplatil příjmovými pokladními doklady
     * 26PP0067 a dalšími. Součet částek nad 1 000 Kč = vratka vyšší než dobropis.
     */
    public static function withPurchaseCreditPaidByCash(string $dir, float ...$amounts): void
    {
        $liquidations = $vouchers = '';
        foreach (array_values($amounts) as $i => $amount) {
            $number = sprintf('26PP%04d', 67 + $i);
            $liquidations .= '<typ:liquidation><typ:id>' . abs(crc32(self::PURCHASE_CREDIT_BY_CASH . $number)) . '</typ:id><typ:date>2026-02-18</typ:date>'
                . '<typ:sourceAgenda>voucher</typ:sourceAgenda><typ:sourceDocument><typ:number>' . $number . '</typ:number></typ:sourceDocument><typ:amount>-' . $amount . '</typ:amount></typ:liquidation>';
            $vouchers .= '<lst:voucher version="2.0"><vch:voucherHeader><vch:voucherType>receipt</vch:voucherType><vch:cashAccount><typ:ids>HP</typ:ids></vch:cashAccount>'
                . '<vch:number><typ:numberRequested>' . $number . '</typ:numberRequested></vch:number><vch:date>2026-02-18</vch:date><vch:datePayment>2026-02-18</vch:datePayment>'
                . '<vch:text>Vratka od dodavatele</vch:text><vch:classificationVAT><typ:ids>PN</typ:ids></vch:classificationVAT></vch:voucherHeader>'
                . '<vch:voucherSummary><vch:homeCurrency><typ:priceNone>' . $amount . '</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT>0</typ:priceLowVAT>'
                . '<typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT>0</typ:priceHighVAT></vch:homeCurrency></vch:voucherSummary></lst:voucher>';
        }
        self::file($dir . '/21_faktury_receivedCreditNotice.xml', '<lst:listInvoice version="2.0" state="ok">'
            . '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>receivedCreditNotice</inv:invoiceType>'
            . '<inv:number><typ:numberRequested>' . self::PURCHASE_CREDIT_BY_CASH . '</typ:numberRequested></inv:number>'
            . '<inv:symVar>2026067</inv:symVar><inv:originalDocument>DB-2026-67</inv:originalDocument><inv:date>2026-02-14</inv:date><inv:dateTax>2026-02-14</inv:dateTax>'
            . '<inv:dateAccounting>2026-02-14</inv:dateAccounting><inv:dateDue>2026-02-28</inv:dateDue>'
            . '<inv:classificationVAT><typ:ids>PN</typ:ids></inv:classificationVAT><inv:text>Vrácené zboží</inv:text>'
            . self::partner('inv', 'Dodavatel Test s.r.o.', self::VENDOR_ICO, 'CZ' . self::VENDOR_ICO)
            . '<inv:liquidation><typ:amountHome>0</typ:amountHome><typ:date>2026-02-18</typ:date></inv:liquidation></inv:invoiceHeader>'
            . '<inv:invoiceSummary><inv:homeCurrency><typ:priceNone>-1000</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT>0</typ:priceLowVAT>'
            . '<typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT>0</typ:priceHighVAT></inv:homeCurrency></inv:invoiceSummary>'
            . '<inv:liquidations>' . $liquidations . '</inv:liquidations></lst:invoice></lst:listInvoice>');
        $file = $dir . '/28_pokladna.xml';
        if (is_file($file)) {
            self::append($file, '</lst:listVoucher>', $vouchers);
        } else {
            self::file($file, '<lst:listVoucher version="2.0" state="ok">' . $vouchers . '</lst:listVoucher>');
        }
    }

    public const ISSUED_PAID_BY_CASH = '26FV0070';
    public const CASH_ISSUED_PAYMENT = '26PP0070';

    /**
     * Vydaná faktura 1 210 Kč (1 000 + DPH 21 %) uhrazená 5. 3. příjmovým pokladním dokladem
     * 26PP0070 v pokladně `HP` ({@see withPurchasePaidByCash()} založí pokladní soubor).
     * `$paid` nad 1 210 = odběratel zaplatil víc (přeplatek).
     */
    public static function withIssuedPaidByCash(string $dir, float $paid = 1210.0): void
    {
        $invoice = str_replace(
            ['<typ:sourceAgenda>bank</typ:sourceAgenda>', '<typ:amount>1210</typ:amount>'],
            ['<typ:date>2026-03-05</typ:date><typ:sourceAgenda>voucher</typ:sourceAgenda>', '<typ:amount>' . $paid . '</typ:amount>'],
            self::invoice('issuedInvoice', self::ISSUED_PAID_BY_CASH, '2026070', '2026-03-02', 1000, 210, '', self::CASH_ISSUED_PAYMENT),
        );
        self::append($dir . '/12_faktury_issuedInvoice.xml', '</lst:listInvoice>', $invoice);
        $voucher = '<lst:voucher version="2.0"><vch:voucherHeader>'
            . '<vch:voucherType>receipt</vch:voucherType><vch:cashAccount><typ:ids>HP</typ:ids></vch:cashAccount>'
            . '<vch:number><typ:numberRequested>' . self::CASH_ISSUED_PAYMENT . '</typ:numberRequested></vch:number>'
            . '<vch:date>2026-03-05</vch:date><vch:datePayment>2026-03-05</vch:datePayment><vch:text>Úhrada faktury ' . self::ISSUED_PAID_BY_CASH . '</vch:text>'
            . '<vch:classificationVAT><typ:ids>UN</typ:ids></vch:classificationVAT>'
            . '</vch:voucherHeader><vch:voucherSummary><vch:homeCurrency><typ:priceNone>' . $paid . '</typ:priceNone>'
            . '<typ:priceLow>0</typ:priceLow><typ:priceLowVAT>0</typ:priceLowVAT><typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT>0</typ:priceHighVAT>'
            . '</vch:homeCurrency></vch:voucherSummary></lst:voucher>';
        $file = $dir . '/28_pokladna.xml';
        if (is_file($file)) {
            self::append($file, '</lst:listVoucher>', $voucher);
        } else {
            self::file($file, '<lst:listVoucher version="2.0" state="ok">' . $voucher . '</lst:listVoucher>');
        }
    }

    public const PURCHASE_PARTLY_BY_CASH = '26PF0065';

    /**
     * Přijatá faktura 1 000 Kč mimo DPH uhrazená dvěma výdajovými pokladními doklady: 26VP0065
     * na 600 Kč (v exportu je) a 26VP0066 na 400 Kč, který v exportu chybí.
     */
    public static function withPurchasePartlyPaidByCash(string $dir): void
    {
        $liq = static fn (string $voucher, float $amount): string => '<typ:liquidation><typ:id>' . abs(crc32('26PF0065' . $voucher)) . '</typ:id><typ:date>2026-02-16</typ:date>'
            . '<typ:sourceAgenda>voucher</typ:sourceAgenda><typ:sourceDocument><typ:number>' . $voucher . '</typ:number></typ:sourceDocument><typ:amount>' . $amount . '</typ:amount></typ:liquidation>';
        self::append($dir . '/20_faktury_receivedInvoice.xml', '</lst:listInvoice>',
            '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>receivedInvoice</inv:invoiceType>'
            . '<inv:number><typ:numberRequested>' . self::PURCHASE_PARTLY_BY_CASH . '</typ:numberRequested></inv:number>'
            . '<inv:symVar>2026065</inv:symVar><inv:originalDocument>RE-2026-65</inv:originalDocument><inv:date>2026-02-13</inv:date><inv:dateTax>2026-02-13</inv:dateTax>'
            . '<inv:dateAccounting>2026-02-13</inv:dateAccounting><inv:dateDue>2026-02-27</inv:dateDue>'
            . '<inv:classificationVAT><typ:ids>PN</typ:ids></inv:classificationVAT><inv:text>Materiál</inv:text>'
            . self::partner('inv', 'Dodavatel Test s.r.o.', self::VENDOR_ICO, 'CZ' . self::VENDOR_ICO)
            . '<inv:liquidation><typ:amountHome>0</typ:amountHome><typ:date>2026-02-16</typ:date></inv:liquidation></inv:invoiceHeader>'
            . '<inv:invoiceSummary><inv:homeCurrency><typ:priceNone>1000</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT>0</typ:priceLowVAT>'
            . '<typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT>0</typ:priceHighVAT></inv:homeCurrency></inv:invoiceSummary>'
            . '<inv:liquidations>' . $liq('26VP0065', 600) . $liq('26VP0066', 400) . '</inv:liquidations></lst:invoice>');
        $voucher = '<lst:voucher version="2.0"><vch:voucherHeader>'
            . '<vch:voucherType>expense</vch:voucherType><vch:cashAccount><typ:ids>HP</typ:ids></vch:cashAccount>'
            . '<vch:number><typ:numberRequested>26VP0065</typ:numberRequested></vch:number>'
            . '<vch:date>2026-02-16</vch:date><vch:datePayment>2026-02-16</vch:datePayment><vch:text>Úhrada materiálu</vch:text>'
            . '<vch:classificationVAT><typ:ids>PN</typ:ids></vch:classificationVAT>'
            . '</vch:voucherHeader><vch:voucherSummary><vch:homeCurrency><typ:priceNone>600</typ:priceNone>'
            . '<typ:priceLow>0</typ:priceLow><typ:priceLowVAT>0</typ:priceLowVAT><typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT>0</typ:priceHighVAT>'
            . '</vch:homeCurrency></vch:voucherSummary></lst:voucher>';
        $file = $dir . '/28_pokladna.xml';
        if (is_file($file)) {
            self::append($file, '</lst:listVoucher>', $voucher);
        } else {
            self::file($file, '<lst:listVoucher version="2.0" state="ok">' . $voucher . '</lst:listVoucher>');
        }
    }

    /**
     * `$count` přijatých faktur po 100 Kč mimo DPH (26PF1001 …), každá uhrazená pokladním
     * dokladem, který v exportu není: úhrad z pokladny nenalezených víc než zpráv v protokolu kroku.
     */
    public static function withManyMissingCashPayments(string $dir, int $count): void
    {
        $xml = '';
        for ($n = 1; $n <= $count; $n++) {
            $number = sprintf('26PF%04d', 1000 + $n);
            $xml .= '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>receivedInvoice</inv:invoiceType>'
                . '<inv:number><typ:numberRequested>' . $number . '</typ:numberRequested></inv:number>'
                . '<inv:symVar>' . (2026000 + $n) . '</inv:symVar><inv:originalDocument>RE-' . $number . '</inv:originalDocument><inv:date>2026-04-01</inv:date><inv:dateTax>2026-04-01</inv:dateTax>'
                . '<inv:dateAccounting>2026-04-01</inv:dateAccounting><inv:dateDue>2026-04-15</inv:dateDue>'
                . '<inv:classificationVAT><typ:ids>PN</typ:ids></inv:classificationVAT><inv:text>Drobný nákup</inv:text>'
                . self::partner('inv', 'Dodavatel Test s.r.o.', self::VENDOR_ICO, 'CZ' . self::VENDOR_ICO)
                . '<inv:liquidation><typ:amountHome>0</typ:amountHome><typ:date>2026-04-02</typ:date></inv:liquidation></inv:invoiceHeader>'
                . '<inv:invoiceSummary><inv:homeCurrency><typ:priceNone>100</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT>0</typ:priceLowVAT>'
                . '<typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT>0</typ:priceHighVAT></inv:homeCurrency></inv:invoiceSummary>'
                . '<inv:liquidations><typ:liquidation><typ:id>' . abs(crc32($number . 'liq')) . '</typ:id><typ:date>2026-04-02</typ:date><typ:sourceAgenda>voucher</typ:sourceAgenda>'
                . '<typ:sourceDocument><typ:number>' . sprintf('26VP%04d', 1000 + $n) . '</typ:number></typ:sourceDocument><typ:amount>100</typ:amount></typ:liquidation></inv:liquidations></lst:invoice>';
        }
        self::append($dir . '/20_faktury_receivedInvoice.xml', '</lst:listInvoice>', $xml);
    }

    public const CASH_VAT_SALE = '26PP0080';

    /** Tržba v hotovosti s DPH 21 % (1 000 + 210 Kč) 10. 3. v pokladně `HP`, bez faktury. */
    public static function withVatCashSale(string $dir): void
    {
        $voucher = '<lst:voucher version="2.0"><vch:voucherHeader>'
            . '<vch:voucherType>receipt</vch:voucherType><vch:cashAccount><typ:ids>HP</typ:ids></vch:cashAccount>'
            . '<vch:number><typ:numberRequested>' . self::CASH_VAT_SALE . '</typ:numberRequested></vch:number>'
            . '<vch:date>2026-03-10</vch:date><vch:datePayment>2026-03-10</vch:datePayment><vch:dateTax>2026-03-10</vch:dateTax><vch:text>Tržba v hotovosti s DPH</vch:text>'
            . '<vch:classificationVAT><typ:ids>UD</typ:ids></vch:classificationVAT>'
            . '</vch:voucherHeader><vch:voucherSummary><vch:homeCurrency><typ:priceNone>0</typ:priceNone>'
            . '<typ:priceLow>0</typ:priceLow><typ:priceLowVAT>0</typ:priceLowVAT><typ:priceHigh>1000</typ:priceHigh><typ:priceHighVAT rate="21">210</typ:priceHighVAT>'
            . '</vch:homeCurrency></vch:voucherSummary></lst:voucher>';
        $file = $dir . '/28_pokladna.xml';
        if (is_file($file)) {
            self::append($file, '</lst:listVoucher>', $voucher);
        } else {
            self::file($file, '<lst:listVoucher version="2.0" state="ok">' . $voucher . '</lst:listVoucher>');
        }
    }

    /** Doklady, jejichž skupinu párovacího symbolu má POHODA vyrovnanou ({@see withClosedPairingGroups()}). */
    public const PAIRED_ISSUED = '26FV0090';
    public const PAIRED_PURCHASE = '26PF0090';

    /**
     * Vydaná a přijatá faktura z 1 210 Kč, které POHODA vede jako neuhrazené, ale v deníku je
     * vyrovnává interní doklad se stejným párovacím symbolem.
     */
    public static function withClosedPairingGroups(string $dir): void
    {
        $paired = static fn (string $symbol, string $entry): string => str_replace(
            '</act:accountingItem>',
            '<act:pairing><act:symbol>' . $symbol . '</act:symbol></act:pairing></act:accountingItem>',
            $entry,
        );
        self::append($dir . '/12_faktury_issuedInvoice.xml', '</lst:listInvoice>',
            self::invoice('issuedInvoice', self::PAIRED_ISSUED, '260090', '2026-04-01', 1000, 210));
        self::append($dir . '/20_faktury_receivedInvoice.xml', '</lst:listInvoice>',
            self::invoice('receivedInvoice', self::PAIRED_PURCHASE, '260091', '2026-04-01', 1000, 210));
        self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            $paired('260090', self::entry('Vydané faktury', self::PAIRED_ISSUED, 'Služby', 1210, '311001', '602000', '2026-04-01'))
            . $paired('260090', self::entry('Interní doklady', '26IN0090', 'Vyrovnání faktury', 1210, '518000', '311001', '2026-04-20'))
            . $paired('260091', self::entry('Přijaté faktury', self::PAIRED_PURCHASE, 'Materiál', 1210, '518000', '321001', '2026-04-01'))
            . $paired('260091', self::entry('Interní doklady', '26IN0091', 'Vyrovnání faktury', 1210, '321001', '602000', '2026-04-21')));
    }

    /** Zápis deníku se střediskem VYUKA, 500 Kč na 518000 / 321001. */
    public const CENTRE_DOCUMENT = '26IN0099';

    public static function withCostCentre(string $dir): void
    {
        self::withCentreEntry($dir, self::CENTRE_DOCUMENT, 'VYUKA', 'Výuka hry na nástroj', 'Učebny', 500, '518000', '321001');
    }

    /**
     * Uzávěrka roku zaúčtovaná interním dokladem: převod nákladů a výnosů na 710 a výsledku
     * na 702. Agenda je „Interní doklady", uzávěrku pozná jen podle účtů.
     */
    public static function withYearEndClosingInternalDocument(string $dir): void
    {
        self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Interní doklady', 'ZAV0001', 'Převod nákladů -> 710', 700, '710000', '518000', '2026-12-31')
            . self::entry('Interní doklady', 'ZAV0001', 'Převod výnosů -> 710', 1000, '602000', '710000', '2026-12-31')
            . self::entry('Interní doklady', 'ZAV0001', 'Převod VH -> 702', 300, '710000', '702000', '2026-12-31'));
    }

    /** Interní doklad deníku se střediskem na obou řádcích. */
    public static function withCentreEntry(string $dir, string $number, string $centre, string $centreName, string $text, float $amount, string $debit, string $credit): void
    {
        self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>', str_replace(
            '</act:accountingItem>',
            '<act:centre><typ:ids>' . $centre . '</typ:ids><typ:name>' . $centreName . '</typ:name></act:centre></act:accountingItem>',
            self::entry('Interní doklady', $number, $text, $amount, $debit, $credit, '2026-03-05'),
        ));
    }

    /** Zakázka s vlastním partnerem (odběratel, adresář č. 1) na vydané faktuře 26FV0001. */
    public const CONTRACT_PARTNER = 'Z-PARTNER';
    /** Zakázka bez partnera na přijaté faktuře 26PF0001 a na poplatku banky BAN0010003. */
    public const CONTRACT_OWN = 'Z-NAKUP';
    /** Zakázka, kterou žádný doklad nepoužívá. */
    public const CONTRACT_UNUSED = 'Z-VOLNA';

    /**
     * Agenda Zakázky (`35_zakazky.xml`) a zakázka na dokladech a v deníku (`typ:contract`):
     * {@see CONTRACT_PARTNER} na hlavičce vydané faktury a jejích řádcích deníku (její jediná
     * položka nese {@see CONTRACT_OWN}),
     * {@see CONTRACT_OWN} na jediné položce přijaté faktury (export ji jinak vede jen
     * rekapitulací), jejích řádcích deníku a na řádku poplatku
     * banky, {@see CONTRACT_UNUSED} jen v číselníku.
     */
    public static function withContracts(string $dir): void
    {
        $contract = static fn (int $id, string $number, string $text, string $partner): string =>
            '<lCon:contract version="2.0"><con:contractDesc><con:id>' . $id . '</con:id><con:number><typ:numberRequested>' . $number . '</typ:numberRequested></con:number>'
            . '<con:text>' . $text . '</con:text>'
            . ($partner !== '' ? '<con:partnerIdentity><typ:id>' . $partner . '</typ:id><typ:address><typ:company>Odběratel Test s.r.o.</typ:company></typ:address></con:partnerIdentity>' : '')
            . '</con:contractDesc></lCon:contract>';
        self::file($dir . '/35_zakazky.xml', '<lCon:listContract version="2.0" state="ok">'
            . $contract(1, self::CONTRACT_PARTNER, 'Stavba haly', '1')
            . $contract(2, self::CONTRACT_OWN, 'Vlastní vývoj', '')
            . $contract(3, self::CONTRACT_UNUSED, 'Nevyužitá zakázka', '')
            . '</lCon:listContract>');
        $tag = static fn (string $code): string => '<typ:ids>' . $code . '</typ:ids>';
        $journal = (string) file_get_contents($dir . '/01_ucetni_denik.xml');
        foreach (['26FV0001' => self::CONTRACT_PARTNER, '26PF0001' => self::CONTRACT_OWN, 'BAN0010003' => self::CONTRACT_OWN] as $number => $code) {
            $journal = str_replace(
                '<act:number><typ:numberRequested>' . $number . '</typ:numberRequested></act:number>',
                '<act:number><typ:numberRequested>' . $number . '</typ:numberRequested></act:number><act:contract>' . $tag($code) . '</act:contract>',
                $journal,
            );
        }
        file_put_contents($dir . '/01_ucetni_denik.xml', $journal);
        $issued = (string) file_get_contents($dir . '/12_faktury_issuedInvoice.xml');
        file_put_contents($dir . '/12_faktury_issuedInvoice.xml', preg_replace(
            '~(<typ:numberRequested>26FV0001</typ:numberRequested>.*?)</inv:invoiceHeader>~s',
            '$1<inv:contract>' . $tag(self::CONTRACT_PARTNER) . '</inv:contract></inv:invoiceHeader>',
            $issued, 1,
        ));
        $issued = (string) file_get_contents($dir . '/12_faktury_issuedInvoice.xml');
        file_put_contents($dir . '/12_faktury_issuedInvoice.xml', preg_replace(
            '~(<typ:numberRequested>26FV0001</typ:numberRequested>.*?)</inv:invoiceItem>~s',
            '$1<inv:contract>' . $tag(self::CONTRACT_OWN) . '</inv:contract></inv:invoiceItem>',
            $issued, 1,
        ));
        $received = (string) file_get_contents($dir . '/20_faktury_receivedInvoice.xml');
        file_put_contents($dir . '/20_faktury_receivedInvoice.xml', preg_replace(
            '~(<typ:numberRequested>26PF0001</typ:numberRequested>.*?</inv:invoiceHeader>)~s',
            '$1<inv:invoiceDetail><inv:invoiceItem><inv:text>Materiál</inv:text><inv:quantity>1.0</inv:quantity><inv:rateVAT value="21">high</inv:rateVAT>'
            . '<inv:homeCurrency><typ:unitPrice>500</typ:unitPrice><typ:price>500</typ:price><typ:priceVAT>105</typ:priceVAT><typ:priceSum>605</typ:priceSum></inv:homeCurrency>'
            . '<inv:contract>' . $tag(self::CONTRACT_OWN) . '</inv:contract></inv:invoiceItem></inv:invoiceDetail>',
            $received, 1,
        ));
    }

    /** Činnost hlavičky vydané faktury 26FV0001 a jejích řádků deníku. */
    public const ACTIVITY_SALES = 'PRODEJ';
    /** Činnost položky vydané faktury, hlavičky přijaté faktury 26PF0001, jejích řádků a poplatku banky BAN0010003. */
    public const ACTIVITY_SERVICE = 'SERVIS';
    /** Činnost, kterou žádný doklad nepoužívá. */
    public const ACTIVITY_UNUSED = 'REZIE';

    /**
     * Agenda Činnosti (`34_cinnosti.xml`) a činnost na dokladech a v deníku (`typ:activity`):
     * {@see ACTIVITY_SALES} na hlavičce vydané faktury a jejích řádcích deníku (její jediná
     * položka nese {@see ACTIVITY_SERVICE}), {@see ACTIVITY_SERVICE} na hlavičce přijaté faktury,
     * jejích řádcích deníku a na řádku poplatku banky, {@see ACTIVITY_UNUSED} jen v číselníku.
     * Jde kombinovat se zakázkami ({@see withContracts()}).
     */
    public static function withActivities(string $dir): void
    {
        $activity = static fn (int $id, string $code, string $name): string =>
            '<lAcv:activity version="2.0"><acv:activityHeader><acv:id>' . $id . '</acv:id><acv:code>' . $code . '</acv:code>'
            . '<acv:name>' . $name . '</acv:name></acv:activityHeader></lAcv:activity>';
        self::file($dir . '/34_cinnosti.xml', '<lAcv:listActivity version="2.0" state="ok">'
            . $activity(1, self::ACTIVITY_SALES, 'Prodej služeb')
            . $activity(2, self::ACTIVITY_SERVICE, 'Servis a údržba')
            . $activity(3, self::ACTIVITY_UNUSED, 'Správní režie')
            . '</lAcv:listActivity>');
        $tag = static fn (string $code): string => '<typ:ids>' . $code . '</typ:ids>';
        $journal = (string) file_get_contents($dir . '/01_ucetni_denik.xml');
        foreach (['26FV0001' => self::ACTIVITY_SALES, '26PF0001' => self::ACTIVITY_SERVICE, 'BAN0010003' => self::ACTIVITY_SERVICE] as $number => $code) {
            $journal = str_replace(
                '<act:number><typ:numberRequested>' . $number . '</typ:numberRequested></act:number>',
                '<act:number><typ:numberRequested>' . $number . '</typ:numberRequested></act:number><act:activity>' . $tag($code) . '</act:activity>',
                $journal,
            );
        }
        file_put_contents($dir . '/01_ucetni_denik.xml', $journal);
        $issued = (string) file_get_contents($dir . '/12_faktury_issuedInvoice.xml');
        $issued = (string) preg_replace(
            '~(<typ:numberRequested>26FV0001</typ:numberRequested>.*?)</inv:invoiceHeader>~s',
            '$1<inv:activity>' . $tag(self::ACTIVITY_SALES) . '</inv:activity></inv:invoiceHeader>',
            $issued, 1,
        );
        file_put_contents($dir . '/12_faktury_issuedInvoice.xml', preg_replace(
            '~(<typ:numberRequested>26FV0001</typ:numberRequested>.*?)</inv:invoiceItem>~s',
            '$1<inv:activity>' . $tag(self::ACTIVITY_SERVICE) . '</inv:activity></inv:invoiceItem>',
            $issued, 1,
        ));
        $received = (string) file_get_contents($dir . '/20_faktury_receivedInvoice.xml');
        file_put_contents($dir . '/20_faktury_receivedInvoice.xml', preg_replace(
            '~(<typ:numberRequested>26PF0001</typ:numberRequested>.*?)</inv:invoiceHeader>~s',
            '$1<inv:activity>' . $tag(self::ACTIVITY_SERVICE) . '</inv:activity></inv:invoiceHeader>',
            $received, 1,
        ));
    }

    /** Přeplatek odběratele bez dokladu: zápis 221/311 v deníku, ke kterému saldokonto nemá položku. */
    public const OVERPAYMENT_DOCUMENT = '26IN0098';

    public static function withOverpaymentWithoutDocument(string $dir, float $amount): void
    {
        self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Interní doklady', self::OVERPAYMENT_DOCUMENT, 'Přeplatek', $amount, '221001', '311001', '2026-03-06'));
    }

    /** Interní doklady s partnerem a druhem ({@see withInternalDocumentKinds()}). */
    public const INT_KNOWN_PARTNER = '26IN0201';
    public const INT_TWO_PARTNERS = '26IN0202';
    public const INT_UNKNOWN_PARTNER = '26IN0203';
    public const INT_FX = '26IN0204';
    public const INT_ACCRUAL = '26IN0205';
    public const INT_OFFSET = '26IN0206';
    public const INT_PAYROLL = '26IN0207';
    public const INT_OWN_PARTNER = '26IN0208';
    public const INT_UNKNOWN_NAME = 'Neznámý Partner Test s.r.o.';

    public static function withInternalDocumentKinds(string $dir): void
    {
        $entry = static function (string $number, string $text, float $amount, string $md, string $d, string $company = '', string $ico = ''): string {
            $address = $company === '' && $ico === '' ? '' : '<act:address>'
                . ($company !== '' ? '<typ:company>' . $company . '</typ:company>' : '')
                . ($ico !== '' ? '<typ:ico>' . $ico . '</typ:ico>' : '')
                . '</act:address>';
            return str_replace('</act:accountingItem>', $address . '</act:accountingItem>', self::entry('Interní doklady', $number, $text, $amount, $md, $d, '2026-03-10'));
        };
        self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            $entry(self::INT_KNOWN_PARTNER, 'Přeúčtování nákladů', 300, '518000', '321001', 'Dodavatel Test', self::VENDOR_ICO)
            . $entry(self::INT_KNOWN_PARTNER, 'Přeúčtování nákladů', 200, '518000', '321001')
            . $entry(self::INT_KNOWN_PARTNER, 'Přeúčtování nákladů', 100, '518000', '321001', 'Dodavatel Test', self::VENDOR_ICO)
            . $entry(self::INT_TWO_PARTNERS, 'Přeúčtování mezi partnery', 400, '311001', '321001', 'Dodavatel Test', self::VENDOR_ICO)
            . $entry(self::INT_TWO_PARTNERS, 'Přeúčtování mezi partnery', 100, '311001', '321001', 'Odběratel Test', self::CUSTOMER_ICO)
            . $entry(self::INT_UNKNOWN_PARTNER, 'Vratka', 150, '518000', '321001', self::INT_UNKNOWN_NAME)
            . $entry(self::INT_FX, 'Kurzový rozdíl', 12, '563000', '321001')
            . $entry(self::INT_ACCRUAL, 'Dohad energií', 800, '518000', '389000')
            . $entry(self::INT_OFFSET, 'Zápočet pohledávek', 250, '321001', '311001')
            . $entry(self::INT_PAYROLL, 'Mzdy 2026/03', 900, '521000', '389000')
            . $entry(self::INT_OWN_PARTNER, 'Vlastní doklad', 50, '518000', '321001', self::NAME, self::ICO));
    }

    /** Zápočet {@see OFFSET_DOCUMENT} s textem, který zápočet neprozradí: pozná se jen z úhrad dokladů. */
    public static function withOffsetTextHidden(string $agendaDir): void
    {
        $file = $agendaDir . '/01_ucetni_denik.xml';
        $from = array_map(static fn (string $text): string => (string) iconv('UTF-8', 'Windows-1250', $text), ['Zápočet faktury', 'Zápočet dobropisu']);
        file_put_contents($file, str_replace($from, 'Vyrovnani', (string) file_get_contents($file)));
    }

    /** Oprava odpočtu § 74b a její pozdější vrácení ({@see withDebtorDeductionCorrection()}). */
    public const S74B_REDUCTION = '26DD0074';
    public const S74B_RESTORATION = '26DD0075';

    /**
     * Agenda z {@see write()} s opravou odpočtu dlužníka podle § 74b: POHODA ji vede interním
     * dokladem s členěním `PNedpohl` (ř. 34, 40, 41) a číslem opravovaného dokladu v textu.
     * V květnu odpočet vrací kladnou daní, v červnu po úhradě znovu uplatňuje zápornou.
     *
     * @param array{0:float,1:float} $amounts základ a daň opravy
     */
    public static function withDebtorDeductionCorrection(string $dir, string $target, array $amounts): void
    {
        self::append($dir . '/06_cleneni_dph.xml', '</lst:listClassificationVAT>',
            '<lst:classificationVAT version="2.0"><vat:classificationVATHeader><vat:code>PNedpohl</vat:code>'
            . '<vat:name>Oprava základu daně u nedobytné pohledávky - dlužník</vat:name>'
            . '<vat:lineInVATReturn>34, 40, 41</vat:lineInVATReturn><vat:sectionInVATLedgerStatement>B.2.</vat:sectionInVATLedgerStatement>'
            . '</vat:classificationVATHeader></lst:classificationVAT>');
        $doc = static fn (string $number, string $date, float $sign, string $text): string =>
            '<lst:intDoc version="2.0"><int:intDocHeader><int:number><typ:numberRequested>' . $number . '</typ:numberRequested></int:number>'
            . '<int:date>' . $date . '</int:date><int:dateTax>' . $date . '</int:dateTax><int:dateAccounting>' . $date . '</int:dateAccounting>'
            . '<int:dateKHDPH>2026-01-10</int:dateKHDPH><int:classificationVAT><typ:ids>PNedpohl</typ:ids></int:classificationVAT>'
            . '<int:text>' . $text . ' ' . $target . ', datum splatnosti 01.02.2026</int:text></int:intDocHeader>'
            . '<int:intDocSummary><int:homeCurrency><typ:priceNone>0</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT>0</typ:priceLowVAT>'
            . '<typ:priceHigh>' . ($sign * $amounts[0]) . '</typ:priceHigh><typ:priceHighVAT rate="21">' . ($sign * $amounts[1]) . '</typ:priceHighVAT>'
            . '</int:homeCurrency></int:intDocSummary></lst:intDoc>';
        self::file($dir . '/27_interni_doklady.xml', '<lst:listIntDoc version="2.0" state="ok">'
            . $doc(self::S74B_REDUCTION, '2026-05-14', 1.0, 'Vrácení uplatněného odpočtu DPH u neuhrazeného závazku do 6 měsíců od splatnosti, ev. č. původně vystaveného dokladu')
            . $doc(self::S74B_RESTORATION, '2026-06-20', -1.0, 'Uplatnění odpočtu DPH z úhrady závazku po 6 měsících od splatnosti, ev. č. původního vystaveného dokladu')
            . '</lst:listIntDoc>');
    }

    /** Číslo pokladního dokladu bez roku v řadě - POHODA ho čísluje znovu v každé agendě. */
    public const CASH_REPEATED_NUMBER = 'PP0001';

    /**
     * Pokladní příjem v hotovosti (pokladna `HP`, účet 211000) se zápisem v deníku agendy.
     * Opakovaným voláním nad agendami různých let vznikne doklad se stejným číslem v obou.
     */
    public static function withCashReceipt(string $agendaDir, string $number, string $date, float $amount): void
    {
        $chart = $agendaDir . '/02_uctova_osnova.xml';
        if (!str_contains((string) file_get_contents($chart), 'code="211000"')) {
            self::append($chart, '</lst:listAccount>', '<lst:itemAccount id="211000" code="211000" name="Pokladna"/>');
        }
        self::append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Pokladna', $number, 'Tržba v hotovosti', $amount, '211000', '602000', $date));
        $voucher = '<lst:voucher version="2.0"><vch:voucherHeader>'
            . '<vch:voucherType>receipt</vch:voucherType><vch:cashAccount><typ:ids>HP</typ:ids></vch:cashAccount>'
            . '<vch:number><typ:numberRequested>' . $number . '</typ:numberRequested></vch:number>'
            . '<vch:date>' . $date . '</vch:date><vch:datePayment>' . $date . '</vch:datePayment><vch:text>Tržba v hotovosti</vch:text>'
            . '<vch:classificationVAT><typ:ids>UN</typ:ids></vch:classificationVAT>'
            . '</vch:voucherHeader><vch:voucherSummary><vch:homeCurrency><typ:priceNone>' . $amount . '</typ:priceNone>'
            . '<typ:priceLow>0</typ:priceLow><typ:priceLowVAT>0</typ:priceLowVAT><typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT>0</typ:priceHighVAT>'
            . '</vch:homeCurrency></vch:voucherSummary></lst:voucher>';
        $vouchers = $agendaDir . '/28_pokladna.xml';
        if (is_file($vouchers)) {
            self::append($vouchers, '</lst:listVoucher>', $voucher);
        } else {
            self::file($vouchers, '<lst:listVoucher version="2.0" state="ok">' . $voucher . '</lst:listVoucher>');
        }
    }

    /** Číslo vydané faktury bez roku v řadě ({@see withIssuedInvoice()}). */
    public const ISSUED_REPEATED_NUMBER = 'FV0001';

    /** Vydaná faktura se základní sazbou DPH a jejím předpisem v deníku agendy. */
    public static function withIssuedInvoice(string $agendaDir, string $number, string $vs, string $date, float $base): void
    {
        $vat = round($base * 0.21, 2);
        self::append($agendaDir . '/12_faktury_issuedInvoice.xml', '</lst:listInvoice>', self::invoice('issuedInvoice', $number, $vs, $date, $base, $vat));
        self::append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Vydané faktury', $number, 'Služby', $base, '311001', '602000', $date)
            . self::entry('Vydané faktury', $number, 'DPH', $vat, '311001', '343021', $date));
    }

    /** Číslo ostatního závazku bez roku v řadě ({@see withOtherCommitment()}). */
    public const OTHER_ITEM_REPEATED_NUMBER = 'OZ0007';

    /** Neuhrazený ostatní závazek (pojistné, 518000/325000) se zápisem v deníku agendy. */
    public static function withOtherCommitment(string $agendaDir, string $number, string $date, float $amount): void
    {
        $item = '<lst:invoice version="2.0"><inv:invoiceHeader>'
            . '<inv:number><typ:numberRequested>' . $number . '</typ:numberRequested></inv:number>'
            . '<inv:date>' . $date . '</inv:date><inv:dateAccounting>' . $date . '</inv:dateAccounting><inv:dateDue>' . $date . '</inv:dateDue>'
            . '<inv:text>Pojistné</inv:text><inv:classificationVAT><typ:ids>PN</typ:ids></inv:classificationVAT>'
            . '<inv:partnerIdentity><typ:address><typ:company>Pojišťovna Test a.s.</typ:company></typ:address></inv:partnerIdentity>'
            . '<inv:liquidation><typ:amountHome>' . $amount . '</typ:amountHome></inv:liquidation>'
            . '</inv:invoiceHeader><inv:invoiceSummary><inv:homeCurrency>'
            . '<typ:priceNone>' . $amount . '</typ:priceNone><typ:priceLow>0</typ:priceLow>'
            . '<typ:priceLowVAT>0</typ:priceLowVAT><typ:priceHigh>0</typ:priceHigh>'
            . '<typ:priceHighVAT>0</typ:priceHighVAT></inv:homeCurrency></inv:invoiceSummary></lst:invoice>';
        $items = $agendaDir . '/26_faktury_commitment.xml';
        if (is_file($items)) {
            self::append($items, '</lst:listInvoice>', $item);
        } else {
            self::file($items, '<lst:listInvoice version="2.0" state="ok">' . $item . '</lst:listInvoice>');
        }
        self::append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Ostatní závazky', $number, 'Pojistné', $amount, '518000', '325000', $date));
    }

    /**
     * Agenda následujícího roku po agendě `write(..., unbooked: true)`: POHODA do ní převzala
     * doklady, které vedla už agenda minulého roku (vydaná faktura s úhradou a nezaúčtovaný
     * příjem), a přibyl nezaúčtovaný pohyb se stejným číslem jako zaúčtovaný poplatek minulého
     * roku (číselná řada banky se po letech opakuje).
     */
    public static function writeNextYear(string $root): string
    {
        $year = self::NEXT_YEAR;
        $dir = rtrim($root, '/\\') . '/' . self::ICO . '_' . $year;
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        self::file($root . '/00_ucetni_jednotky.xml', '<acu:listAccountingUnit version="1.1"><acu:itemAccountingUnit><acu:unitType>doubleEntry</acu:unitType>'
            . '<acu:year>' . $year . '</acu:year><acu:unitIdentity><typ:address><typ:company>' . self::NAME . '</typ:company><typ:ico>' . self::ICO . '</typ:ico></typ:address></acu:unitIdentity>'
            . '<acu:dataFile>StwPh_' . self::ICO . '_' . $year . '.mdb</acu:dataFile></acu:itemAccountingUnit></acu:listAccountingUnit>');
        $all = self::files(unbooked: true);
        $journal = self::entry('Vydané faktury', self::NEXT_YEAR_ISSUED, 'Služby', 1000, '311001', '602000', $year . '-01-10')
            . self::entry('Vydané faktury', self::NEXT_YEAR_ISSUED, 'DPH', 210, '311001', '343021', $year . '-01-10')
            . self::entry('Banka', 'BAN0010016', 'Úhrada ' . self::NEXT_YEAR_ISSUED, 1210, '221001', '311001', $year . '-01-20');
        $files = [
            '01_ucetni_denik.xml' => '<lst:listAccountancy version="2.0" dateTimeStamp="' . $year . '-03-01T10:00:00" state="ok"><lst:accountancy version="2.0">' . $journal . '</lst:accountancy></lst:listAccountancy>',
            '12_faktury_issuedInvoice.xml' => '<lst:listInvoice version="2.0" state="ok">'
                . self::invoice('issuedInvoice', self::NEXT_YEAR_ISSUED, '260005', $year . '-01-10', 1000, 210, '', 'BAN0010016', 'BAN0010003') . '</lst:listInvoice>',
            '29_banka.xml' => '<lst:listBank version="2.0" state="ok">'
                . self::bank('BAN0010011', 'receipt', $year . '-01-15', 1815, self::UNBOOKED_ISSUED_VS, 'Odběratel Test s.r.o.', self::PARTNER_ACCOUNT)
                . self::bank('BAN0010016', 'receipt', $year . '-01-20', 1210, '260005', 'Odběratel Test s.r.o.', self::PARTNER_ACCOUNT)
                . self::bank('BAN0010003', 'expense', $year . '-02-01', 80, '', 'Testovací banka', self::OTHER_ACCOUNT) . '</lst:listBank>',
        ];
        foreach (['02_uctova_osnova.xml', '03_predkontace_pu.xml', '06_cleneni_dph.xml', '30_adresar.xml', '31_bankovni_ucty.xml'] as $name) {
            $files[$name] = $all[$name];
        }
        foreach ($files as $name => $body) {
            self::file($dir . '/' . $name, $body);
        }
        return $dir;
    }

    /**
     * Agenda z {@see write()} s kráceným odpočtem (§ 76): členění `PK` (ř. 40, 41) a přijatá
     * faktura 26PF0001 zařazená do něj místo `PD`.
     */
    public static function withReducedDeduction(string $agendaDir): void
    {
        $class = '<lst:classificationVAT version="2.0"><vat:classificationVATHeader><vat:code>PK</vat:code><vat:name>Tuzemsky odpocet kraceny</vat:name>'
            . '<vat:lineInVATReturn>40, 41</vat:lineInVATReturn><vat:sectionInVATLedgerStatement>B.2., B.3.</vat:sectionInVATLedgerStatement></vat:classificationVATHeader></lst:classificationVAT>';
        $classes = $agendaDir . '/06_cleneni_dph.xml';
        file_put_contents($classes, str_replace('</lst:listClassificationVAT>', $class . '</lst:listClassificationVAT>', (string) file_get_contents($classes)));
        $received = $agendaDir . '/20_faktury_receivedInvoice.xml';
        file_put_contents($received, str_replace('<typ:ids>PD</typ:ids>', '<typ:ids>PK</typ:ids>', (string) file_get_contents($received)));
    }

    /**
     * Agenda z {@see write()} s pořízením majetku: členění `PDM` (ř. 40, 41, 47) a přijatá
     * faktura 26PF0001 zařazená do něj místo `PD`.
     */
    public static function withFixedAssetPurchase(string $agendaDir): void
    {
        $class = '<lst:classificationVAT version="2.0"><vat:classificationVATHeader><vat:code>PDM</vat:code><vat:name>Tuzemsky odpocet porizeni majetku</vat:name>'
            . '<vat:lineInVATReturn>40, 41, 47</vat:lineInVATReturn><vat:sectionInVATLedgerStatement>B.2., B.3.</vat:sectionInVATLedgerStatement></vat:classificationVATHeader></lst:classificationVAT>';
        $classes = $agendaDir . '/06_cleneni_dph.xml';
        file_put_contents($classes, str_replace('</lst:listClassificationVAT>', $class . '</lst:listClassificationVAT>', (string) file_get_contents($classes)));
        $received = $agendaDir . '/20_faktury_receivedInvoice.xml';
        file_put_contents($received, str_replace('<typ:ids>PD</typ:ids>', '<typ:ids>PDM</typ:ids>', (string) file_get_contents($received)));
    }

    /** Číslo vydané faktury v tuzemském přenesení daňové povinnosti ({@see withDomesticReverseSale()}). */
    public const REVERSE_SALE = '26FV0009';

    /**
     * Agenda z {@see write()} s vydanou fakturou 26FV0009 na 1 000 Kč bez daně v členění
     * `UDpdp` (ř. 25, tuzemské přenesení daňové povinnosti) a jejím zápisem v deníku.
     */
    public static function withDomesticReverseSale(string $agendaDir): void
    {
        $append = static function (string $file, string $closing, string $xml): void {
            $content = (string) file_get_contents($file);
            file_put_contents($file, str_replace($closing, (string) iconv('UTF-8', 'Windows-1250', $xml) . $closing, $content));
        };
        $append($agendaDir . '/06_cleneni_dph.xml', '</lst:listClassificationVAT>',
            '<lst:classificationVAT version="2.0"><vat:classificationVATHeader><vat:code>UDpdp</vat:code><vat:name>Přenesení daňové povinnosti</vat:name>'
            . '<vat:lineInVATReturn>25</vat:lineInVATReturn><vat:sectionInVATLedgerStatement>A.1.</vat:sectionInVATLedgerStatement></vat:classificationVATHeader></lst:classificationVAT>');
        $append($agendaDir . '/12_faktury_issuedInvoice.xml', '</lst:listInvoice>',
            str_replace('<typ:ids>UD</typ:ids>', '<typ:ids>UDpdp</typ:ids>', self::invoice('issuedInvoice', self::REVERSE_SALE, '260009', '2026-01-18', 1000, 0)));
        $append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Vydané faktury', self::REVERSE_SALE, 'Stavební práce', 1000, '311001', '602000', '2026-01-18'));
    }

    /** Vydané faktury v členění na ř. 26 ({@see withOtherSupplyLine26()}). */
    public const LINE26_DOMESTIC = '26FV0011';
    public const LINE26_FOREIGN = '26FV0012';

    /**
     * Agenda z {@see write()} s členěním `UDnulova` (ř. 26) a dvěma vydanými fakturami na 1 000 Kč
     * bez daně: 26FV0011 tuzemskému odběrateli (dodání knih § 71i) a 26FV0012 odběrateli z USA
     * (služba s místem plnění mimo tuzemsko).
     */
    public static function withOtherSupplyLine26(string $agendaDir): void
    {
        $append = static function (string $file, string $closing, string $xml): void {
            $content = (string) file_get_contents($file);
            file_put_contents($file, str_replace($closing, (string) iconv('UTF-8', 'Windows-1250', $xml) . $closing, $content));
        };
        $append($agendaDir . '/06_cleneni_dph.xml', '</lst:listClassificationVAT>',
            '<lst:classificationVAT version="2.0"><vat:classificationVATHeader><vat:code>UDnulova</vat:code><vat:name>Plnění s nárokem na odpočet ř. 26</vat:name>'
            . '<vat:lineInVATReturn>26</vat:lineInVATReturn><vat:sectionInVATLedgerStatement>Nezahrnovat</vat:sectionInVATLedgerStatement></vat:classificationVATHeader></lst:classificationVAT>');
        $foreignPartner = '<inv:partnerIdentity><typ:address><typ:company>Overseas Test Inc.</typ:company><typ:city>Boston</typ:city><typ:street>Test Street 1</typ:street>'
            . '<typ:zip>02101</typ:zip><typ:country><typ:ids>US</typ:ids></typ:country></typ:address></inv:partnerIdentity>';
        $domestic = str_replace('<typ:ids>UD</typ:ids>', '<typ:ids>UDnulova</typ:ids>', self::invoice('issuedInvoice', self::LINE26_DOMESTIC, '260011', '2026-01-19', 1000, 0));
        $foreign = (string) preg_replace('~<inv:partnerIdentity>.*?</inv:partnerIdentity>~s', $foreignPartner,
            str_replace('<typ:ids>UD</typ:ids>', '<typ:ids>UDnulova</typ:ids>', self::invoice('issuedInvoice', self::LINE26_FOREIGN, '260012', '2026-01-20', 1000, 0)));
        $append($agendaDir . '/12_faktury_issuedInvoice.xml', '</lst:listInvoice>', $domestic . $foreign);
        $append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Vydané faktury', self::LINE26_DOMESTIC, 'Knihy', 1000, '311001', '602000', '2026-01-19')
            . self::entry('Vydané faktury', self::LINE26_FOREIGN, 'Služby', 1000, '311001', '602000', '2026-01-20'));
    }

    /** Přijatá faktura za službu z EU se samovyměřením ({@see withSelfAssessedForeignPurchase()}). */
    public const SELF_ASSESSED_PURCHASE = '26PF0010';
    public const SELF_ASSESSMENT_DOCUMENT = '26DD0001';

    /**
     * Agenda z {@see write()} s přijatou fakturou 26PF0010 od německého dodavatele za službu
     * (100 EUR, v Kč kurzem faktury 25,30 = 2 530 Kč, členění `PDslRegEU` ř. 43, 44) a interním
     * dokladem 26DD0001 s vyměřením daně (`DDslRegEU` ř. 5, 6) ze základu 2 500 Kč - kurz ke
     * dni plnění 25,00. Rozdíl 30 Kč je jen kurzový, daň z něj nevzniká.
     */
    public static function withSelfAssessedForeignPurchase(string $agendaDir): void
    {
        $append = static function (string $file, string $closing, string $xml): void {
            $content = (string) file_get_contents($file);
            file_put_contents($file, str_replace($closing, (string) iconv('UTF-8', 'Windows-1250', $xml) . $closing, $content));
        };
        $append($agendaDir . '/20_faktury_receivedInvoice.xml', '</lst:listInvoice>',
            '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>receivedInvoice</inv:invoiceType><inv:number><typ:numberRequested>' . self::SELF_ASSESSED_PURCHASE . '</typ:numberRequested></inv:number>'
            . '<inv:symVar>2026010</inv:symVar><inv:originalDocument>RE-2026-10</inv:originalDocument><inv:date>2026-02-15</inv:date><inv:dateTax>2026-02-15</inv:dateTax>'
            . '<inv:dateAccounting>2026-02-15</inv:dateAccounting><inv:dateDue>2026-03-01</inv:dateDue>'
            . '<inv:classificationVAT><typ:ids>PDslRegEU</typ:ids></inv:classificationVAT><inv:text>Licence software</inv:text>'
            . '<inv:partnerIdentity><typ:address><typ:company>Lieferant Test GmbH</typ:company><typ:city>Berlin</typ:city><typ:street>Teststraße 1</typ:street>'
            . '<typ:zip>10115</typ:zip><typ:country><typ:ids>DE</typ:ids></typ:country><typ:dic>DE999999999</typ:dic></typ:address></inv:partnerIdentity>'
            . '<inv:liquidation><typ:amountHome>2530</typ:amountHome></inv:liquidation></inv:invoiceHeader>'
            . '<inv:invoiceSummary><inv:homeCurrency><typ:priceNone>2530</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT rate="12">0</typ:priceLowVAT>'
            . '<typ:priceLowSum>0</typ:priceLowSum><typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT rate="21">0</typ:priceHighVAT><typ:priceHighSum>0</typ:priceHighSum>'
            . '<typ:round><typ:priceRound>0</typ:priceRound></typ:round></inv:homeCurrency>'
            . '<inv:foreignCurrency><typ:currency><typ:ids>EUR</typ:ids></typ:currency><typ:rate>25.3</typ:rate><typ:priceSum>100</typ:priceSum></inv:foreignCurrency></inv:invoiceSummary></lst:invoice>');
        self::file($agendaDir . '/27_interni_doklady.xml', '<lst:listIntDoc version="2.0" state="ok"><lst:intDoc version="2.0"><int:intDocHeader>'
            . '<int:number><typ:numberRequested>' . self::SELF_ASSESSMENT_DOCUMENT . '</typ:numberRequested></int:number>'
            . '<int:date>2026-02-15</int:date><int:dateTax>2026-02-15</int:dateTax><int:dateAccounting>2026-02-15</int:dateAccounting>'
            . '<int:classificationVAT><typ:ids>DDslRegEU</typ:ids></int:classificationVAT><int:text>Vyměření DPH - služba z EU</int:text></int:intDocHeader>'
            . '<int:intDocDetail><int:intDocItem><int:text>Licence software</int:text><int:rateVAT value="21">high</int:rateVAT>'
            . '<int:homeCurrency><typ:price>2500</typ:price><typ:priceVAT>525</typ:priceVAT></int:homeCurrency></int:intDocItem></int:intDocDetail>'
            . '<int:linkedDocuments><typ:link><typ:sourceAgenda>receivedInvoice</typ:sourceAgenda><typ:sourceDocument><typ:number>' . self::SELF_ASSESSED_PURCHASE . '</typ:number></typ:sourceDocument></typ:link></int:linkedDocuments>'
            . '</lst:intDoc></lst:listIntDoc>');
        $append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Přijaté faktury', self::SELF_ASSESSED_PURCHASE, 'Licence software', 2530, '518000', '321001', '2026-02-15')
            . self::entry('Interní doklady', self::SELF_ASSESSMENT_DOCUMENT, 'DPH samovyměření', 525, '343011', '343021', '2026-02-15'));
    }

    /** Záznam adresáře zahraničního dodavatele bez DIČ a státu ({@see withForeignVendorWithoutVatIdInAddressbook()}). */
    public const FOREIGN_ADDRESSBOOK_ID = '9001';

    /**
     * {@see withSelfAssessedForeignPurchase()}, ale dodavatel je v adresáři POHODY bez DIČ
     * a bez státu a faktura na něj odkazuje (`typ:id`). DIČ nese jen doklad, stát ani on.
     */
    public static function withForeignVendorWithoutVatIdInAddressbook(string $agendaDir): void
    {
        self::withSelfAssessedForeignPurchase($agendaDir);
        $invoices = $agendaDir . '/20_faktury_receivedInvoice.xml';
        $content = (string) file_get_contents($invoices);
        $content = str_replace('<inv:partnerIdentity><typ:address><typ:company>Lieferant Test GmbH</typ:company>',
            '<inv:partnerIdentity><typ:id>' . self::FOREIGN_ADDRESSBOOK_ID . '</typ:id><typ:address><typ:company>Lieferant Test GmbH</typ:company>', $content);
        file_put_contents($invoices, str_replace('<typ:country><typ:ids>DE</typ:ids></typ:country><typ:dic>DE999999999</typ:dic>', '<typ:dic>DE999999999</typ:dic>', $content));
        self::append($agendaDir . '/30_adresar.xml', '</lAdb:listAddressBook>',
            '<lAdb:addressbook version="2.0"><adb:addressbookHeader><adb:id>' . self::FOREIGN_ADDRESSBOOK_ID . '</adb:id><adb:identity><typ:address>'
            . '<typ:company>Lieferant Test GmbH</typ:company><typ:city>Berlin</typ:city></typ:address></adb:identity></adb:addressbookHeader></lAdb:addressbook>');
    }

    /** Dodavatel přejmenovaný po transformaci na dvou kartách adresáře ({@see withRenamedVendor()}). */
    public const RENAMED_ICO = '55667788';
    public const RENAMED_OLD_NAME = 'Alfa Test Logistik s.r.o.';
    public const RENAMED_NEW_NAME = 'Beta Test Solution a.s.';
    public const RENAMED_OTHER_NAME = 'Gama Test s.r.o.';
    public const RENAMED_OLD_CARD = '501';
    public const RENAMED_NEW_CARD = '502';
    public const RENAMED_BY_CARD = '26PF0071';
    public const RENAMED_BY_NAME = '26PF0072';
    public const RENAMED_FOREIGN_CARD = '26PF0073';
    public const RENAMED_AMBIGUOUS = '26PF0074';

    /**
     * Agenda z {@see write()}, jejíž adresář vede tentýž subjekt (stejné IČO) na dvou kartách:
     * starší 501 s původním názvem a novější 502 s názvem po přejmenování. Přijaté faktury
     * s IČO subjektu:
     *  - 26PF0071 s vazbou na kartu 502 a novým názvem,
     *  - 26PF0072 bez vazby na adresář s novým názvem,
     *  - 26PF0073 s vazbou na kartu jiného dodavatele (jiné IČO) a novým názvem, patří ke kartě vazby,
     *  - 26PF0074 bez vazby s názvem, který nemá žádná karta.
     */
    public static function withRenamedVendor(string $agendaDir): void
    {
        $cards = '';
        foreach ([[self::RENAMED_OLD_CARD, self::RENAMED_OLD_NAME], [self::RENAMED_NEW_CARD, self::RENAMED_NEW_NAME]] as [$id, $name]) {
            $cards .= '<lAdb:addressbook version="2.0"><adb:addressbookHeader><adb:id>' . $id . '</adb:id><adb:identity><typ:address><typ:company>' . $name . '</typ:company>'
                . '<typ:city>Brno</typ:city><typ:street>Testovací 1</typ:street><typ:zip>60200</typ:zip><typ:ico>' . self::RENAMED_ICO . '</typ:ico><typ:dic>CZ' . self::RENAMED_ICO . '</typ:dic></typ:address></adb:identity>'
                . '</adb:addressbookHeader></lAdb:addressbook>';
        }
        self::append($agendaDir . '/30_adresar.xml', '</lAdb:listAddressBook>', $cards);
        $vendor = self::partner('inv', 'Dodavatel Test s.r.o.', self::VENDOR_ICO, 'CZ' . self::VENDOR_ICO);
        $invoices = '';
        $journal = '';
        foreach ([[self::RENAMED_BY_CARD, self::RENAMED_NEW_CARD, self::RENAMED_NEW_NAME, '2026-01-14'], [self::RENAMED_BY_NAME, '', self::RENAMED_NEW_NAME, '2026-03-16'],
            [self::RENAMED_FOREIGN_CARD, '2', self::RENAMED_NEW_NAME, '2026-03-20'], [self::RENAMED_AMBIGUOUS, '', self::RENAMED_OTHER_NAME, '2026-04-02']] as $n => [$number, $card, $name, $date]) {
            $partner = self::partner('inv', $name, self::RENAMED_ICO, 'CZ' . self::RENAMED_ICO);
            if ($card !== '') {
                $partner = str_replace('<inv:partnerIdentity>', '<inv:partnerIdentity><typ:id>' . $card . '</typ:id>', $partner);
            }
            $invoices .= str_replace($vendor, $partner, self::invoice('receivedInvoice', $number, '202607' . $n, $date, 1000, 210));
            $journal .= self::entry('Přijaté faktury', $number, 'Služby', 1000, '518000', '321001', $date)
                . self::entry('Přijaté faktury', $number, 'DPH', 210, '343011', '321001', $date);
        }
        self::append($agendaDir . '/20_faktury_receivedInvoice.xml', '</lst:listInvoice>', $invoices);
        self::append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>', $journal);
    }

    /** Faktury se samovyměřením jen na interních dokladech ({@see withSelfAssessmentByInternalDocuments()}). */
    public const PAIR_SERVICE = '26PF0030';
    public const PAIR_MIXED = '26PF0031';
    public const PAIR_NO_DEDUCTION = '26PF0032';

    /**
     * Agenda z {@see write()} s fakturami, které samy členění samovyměření nemají. Výstup
     * i odpočet vede POHODA dvojicí interních dokladů navázaných na fakturu:
     *
     *  - 26PF0030: služba z EU 2 530 Kč v členění `PN`, vyměření 26DD0002 (`DDslRegEU`
     *    ř. 5, 6) a odpočet 26DD0003 (`PDslRegEU` ř. 43, 44) ze základu 2 500 Kč;
     *  - 26PF0031: tuzemská smíšená faktura v členění `PD` - zboží v přenesení daňové
     *    povinnosti 10 000 Kč bez daně (řádek `PN`) a služba 1 000 + 210 Kč, vyměření
     *    26DD0004 (`DDpdp` ř. 10, 11) a odpočet 26DD0005 (`PDpdp` ř. 43, 44);
     *  - 26PF0032: služba z EU 1 000 Kč v `PN` jen s vyměřením 26DD0006, bez odpočtu.
     */
    public static function withSelfAssessmentByInternalDocuments(string $agendaDir): void
    {
        self::append($agendaDir . '/06_cleneni_dph.xml', '</lst:listClassificationVAT>',
            '<lst:classificationVAT version="2.0"><vat:classificationVATHeader><vat:code>DDpdp</vat:code><vat:name>Přenesení daňové povinnosti, odběratel</vat:name>'
            . '<vat:lineInVATReturn>10, 11</vat:lineInVATReturn><vat:sectionInVATLedgerStatement>B.1.</vat:sectionInVATLedgerStatement></vat:classificationVATHeader></lst:classificationVAT>'
            . '<lst:classificationVAT version="2.0"><vat:classificationVATHeader><vat:code>PDpdp</vat:code><vat:name>Přenesení daňové povinnosti, odpočet</vat:name>'
            . '<vat:lineInVATReturn>43, 44</vat:lineInVATReturn><vat:sectionInVATLedgerStatement>Nezahrnovat</vat:sectionInVATLedgerStatement></vat:classificationVATHeader></lst:classificationVAT>');
        $foreign = '<inv:partnerIdentity><typ:address><typ:company>Lieferant Test GmbH</typ:company><typ:city>Berlin</typ:city><typ:street>Teststraße 1</typ:street>'
            . '<typ:zip>10115</typ:zip><typ:country><typ:ids>DE</typ:ids></typ:country><typ:dic>DE999999999</typ:dic></typ:address></inv:partnerIdentity>';
        $invoice = static fn (string $number, string $class, string $partner, float $none, float $high, float $vat, string $items = ''): string =>
            '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>receivedInvoice</inv:invoiceType><inv:number><typ:numberRequested>' . $number . '</typ:numberRequested></inv:number>'
            . '<inv:symVar>' . substr($number, -4) . '</inv:symVar><inv:originalDocument>D-' . $number . '</inv:originalDocument><inv:date>2026-02-16</inv:date><inv:dateTax>2026-02-16</inv:dateTax>'
            . '<inv:dateAccounting>2026-02-16</inv:dateAccounting><inv:dateDue>2026-03-02</inv:dateDue>'
            . '<inv:classificationVAT><typ:ids>' . $class . '</typ:ids></inv:classificationVAT><inv:text>Nákup ' . $number . '</inv:text>' . $partner
            . '<inv:liquidation><typ:amountHome>' . ($none + $high + $vat) . '</typ:amountHome></inv:liquidation></inv:invoiceHeader>' . $items
            . '<inv:invoiceSummary><inv:homeCurrency><typ:priceNone>' . $none . '</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT rate="12">0</typ:priceLowVAT>'
            . '<typ:priceLowSum>0</typ:priceLowSum><typ:priceHigh>' . $high . '</typ:priceHigh><typ:priceHighVAT rate="21">' . $vat . '</typ:priceHighVAT><typ:priceHighSum>' . ($high + $vat) . '</typ:priceHighSum>'
            . '<typ:round><typ:priceRound>0</typ:priceRound></typ:round></inv:homeCurrency></inv:invoiceSummary></lst:invoice>';
        $item = static fn (string $text, float $base, float $vat, string $rate, string $class): string =>
            '<inv:invoiceItem><inv:text>' . $text . '</inv:text><inv:quantity>1</inv:quantity><inv:rateVAT>' . $rate . '</inv:rateVAT>'
            . '<inv:homeCurrency><typ:unitPrice>' . $base . '</typ:unitPrice><typ:price>' . $base . '</typ:price><typ:priceVAT>' . $vat . '</typ:priceVAT><typ:priceSum>' . ($base + $vat) . '</typ:priceSum></inv:homeCurrency>'
            . ($class !== '' ? '<inv:classificationVAT><typ:ids>' . $class . '</typ:ids></inv:classificationVAT>' : '') . '</inv:invoiceItem>';
        self::append($agendaDir . '/20_faktury_receivedInvoice.xml', '</lst:listInvoice>',
            $invoice(self::PAIR_SERVICE, 'PN', $foreign, 2530, 0, 0)
            . $invoice(self::PAIR_MIXED, 'PD', self::partner('inv', 'Dodavatel Test s.r.o.', self::VENDOR_ICO, 'CZ' . self::VENDOR_ICO), 10000, 1000, 210,
                '<inv:invoiceDetail>' . $item('Zboží v přenesení daňové povinnosti', 10000, 0, 'none', 'PN') . $item('Doprava', 1000, 210, 'high', '') . '</inv:invoiceDetail>')
            . $invoice(self::PAIR_NO_DEDUCTION, 'PN', $foreign, 1000, 0, 0));
        $internal = static fn (string $number, string $class, string $invoice, float $base, float $vat): string =>
            '<lst:intDoc version="2.0"><int:intDocHeader><int:number><typ:numberRequested>' . $number . '</typ:numberRequested></int:number>'
            . '<int:date>2026-02-16</int:date><int:dateTax>2026-02-16</int:dateTax><int:dateAccounting>2026-02-16</int:dateAccounting>'
            . '<int:classificationVAT><typ:ids>' . $class . '</typ:ids></int:classificationVAT><int:text>DPH k ' . $invoice . '</int:text></int:intDocHeader>'
            . '<int:intDocDetail><int:intDocItem><int:text>DPH k ' . $invoice . '</int:text><int:rateVAT value="21">high</int:rateVAT>'
            . '<int:homeCurrency><typ:price>' . $base . '</typ:price><typ:priceVAT>' . $vat . '</typ:priceVAT></int:homeCurrency></int:intDocItem></int:intDocDetail>'
            . '<int:linkedDocuments><typ:link><typ:sourceAgenda>receivedInvoice</typ:sourceAgenda><typ:sourceDocument><typ:number>' . $invoice . '</typ:number></typ:sourceDocument></typ:link></int:linkedDocuments></lst:intDoc>';
        self::file($agendaDir . '/27_interni_doklady.xml', '<lst:listIntDoc version="2.0" state="ok">'
            . $internal('26DD0002', 'DDslRegEU', self::PAIR_SERVICE, 2500, 525) . $internal('26DD0003', 'PDslRegEU', self::PAIR_SERVICE, 2500, 525)
            . $internal('26DD0004', 'DDpdp', self::PAIR_MIXED, 10000, 2100) . $internal('26DD0005', 'PDpdp', self::PAIR_MIXED, 10000, 2100)
            . $internal('26DD0006', 'DDslRegEU', self::PAIR_NO_DEDUCTION, 1000, 210) . '</lst:listIntDoc>');
        self::append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Přijaté faktury', self::PAIR_SERVICE, 'Služba z EU', 2530, '518000', '321001', '2026-02-16')
            . self::entry('Přijaté faktury', self::PAIR_MIXED, 'Zboží a doprava', 11000, '518000', '321001', '2026-02-16')
            . self::entry('Přijaté faktury', self::PAIR_MIXED, 'DPH', 210, '343011', '321001', '2026-02-16')
            . self::entry('Přijaté faktury', self::PAIR_NO_DEDUCTION, 'Služba z EU', 1000, '518000', '321001', '2026-02-16')
            . self::entry('Interní doklady', '26DD0002', 'DPH samovyměření', 525, '343011', '343021', '2026-02-16')
            . self::entry('Interní doklady', '26DD0004', 'DPH samovyměření', 2100, '343011', '343021', '2026-02-16')
            . self::entry('Interní doklady', '26DD0006', 'DPH samovyměření', 210, '518000', '343021', '2026-02-16'));
    }

    /** Doklady v EUR ({@see withForeignCurrencyDocuments()}), kurz faktur 25,12 Kč/EUR. */
    public const FOREIGN_ISSUED = '26FV0020';
    public const FOREIGN_ISSUED_VS = '260020';
    public const FOREIGN_MISMATCH = '26FV0021';
    public const FOREIGN_PURCHASE = '26PF0020';
    public const FOREIGN_PURCHASE_BANK = 'BAN0010021';
    public const FOREIGN_RECEIPT = 'BAN0010020';
    public const FOREIGN_RATE = 25.12;
    public const FOREIGN_ADVANCE = '26ZL0301';
    public const FOREIGN_ADVANCE_FINAL = '26FV0301';
    public const FOREIGN_ADVANCE_DDKP = '26DD0301';

    public static function withForeignIssuedAdvancePair(
        string $dir,
        float $drawCzk = 2420.0,
        bool $matchingProforma = false,
        bool $withDdkp = false,
        ?float $drawForeign = null,
    ): void {
        $header = static function (string $ns, string $tag, string $number, string $vs, string $date, string $type, string $extra): string {
            return "<{$ns}:{$tag}Header>{$type}<{$ns}:number><typ:numberRequested>{$number}</typ:numberRequested></{$ns}:number>"
                . "<{$ns}:symVar>{$vs}</{$ns}:symVar><{$ns}:date>{$date}</{$ns}:date><{$ns}:dateTax>{$date}</{$ns}:dateTax>"
                . "<{$ns}:dateAccounting>{$date}</{$ns}:dateAccounting><{$ns}:dateDue>{$date}</{$ns}:dateDue>"
                . "<{$ns}:classificationVAT><typ:ids>UD</typ:ids></{$ns}:classificationVAT><{$ns}:text>Služby</{$ns}:text>"
                . self::partner($ns, 'Odběratel Test s.r.o.', self::CUSTOMER_ICO, 'CZ' . self::CUSTOMER_ICO)
                . $extra . "</{$ns}:{$tag}Header>";
        };
        $amount = static function (string $ns, string $type, float $base, float $vat): string {
            $total = round($base + $vat, 2);
            return "<{$ns}:{$type}Currency><typ:unitPrice>{$base}</typ:unitPrice><typ:price>{$base}</typ:price>"
                . "<typ:priceVAT>{$vat}</typ:priceVAT><typ:priceSum>{$total}</typ:priceSum></{$ns}:{$type}Currency>";
        };
        $item = static fn (string $ns, string $tag, string $text, float $base, float $vat, float $fxBase, float $fxVat): string =>
            "<{$ns}:{$tag}Item><{$ns}:text>{$text}</{$ns}:text><{$ns}:quantity>1</{$ns}:quantity><{$ns}:rateVAT value=\"21\">high</{$ns}:rateVAT>"
            . $amount($ns, 'home', $base, $vat) . $amount($ns, 'foreign', $fxBase, $fxVat) . "</{$ns}:{$tag}Item>";
        $summary = static function (string $ns, string $tag, float $base, float $vat, float $rate, float $total): string {
            $home = str_replace('invoiceSummary', $tag . 'Summary', self::summary($ns, $base, $vat));
            $foreign = "<{$ns}:foreignCurrency><typ:currency><typ:ids>EUR</typ:ids></typ:currency><typ:rate>{$rate}</typ:rate>"
                . "<typ:amount>1</typ:amount><typ:priceSum>{$total}</typ:priceSum></{$ns}:foreignCurrency>";
            return str_replace("</{$ns}:{$tag}Summary>", $foreign . "</{$ns}:{$tag}Summary>", $home);
        };

        $advanceNumber = self::FOREIGN_ADVANCE;
        $advance = '<lst:invoice version="2.0">'
            . $header('inv', 'invoice', $advanceNumber, '260301', '2026-02-10', '<inv:invoiceType>issuedProformaInvoice</inv:invoiceType>',
                '<inv:accounting><typ:accountingType>withoutAccounting</typ:accountingType></inv:accounting>'
                . '<inv:liquidation><typ:amountHome>2420</typ:amountHome></inv:liquidation>')
            . '<inv:invoiceDetail>' . $item('inv', 'invoice', 'Záloha', 2000, 420, $matchingProforma ? 80 : 81, $matchingProforma ? 16.8 : 15.8)
            . '</inv:invoiceDetail>' . $summary('inv', 'invoice', 2000, 420, 25, 96.80) . '</lst:invoice>';
        self::file($dir . '/16_faktury_issuedProformaInvoice.xml', '<lst:listInvoice version="2.0" state="ok">' . $advance . '</lst:listInvoice>');

        $finalNumber = self::FOREIGN_ADVANCE_FINAL;
        $rate = $withDdkp ? 25 : 26;
        $base = 200 * $rate;
        $vat = 42 * $rate;
        $remaining = $base + $vat - $drawCzk;
        $advanceReference = "<typ:sourceDocument><typ:number>{$advanceNumber}</typ:number></typ:sourceDocument>";
        $deduction = '<inv:invoiceAdvancePaymentItem><inv:quantity>1</inv:quantity>'
            . ($withDdkp
                ? '<inv:rateVAT value="21">high</inv:rateVAT>' . $amount('inv', 'home', -2000, -420) . $amount('inv', 'foreign', -80, -16.80)
                : '<inv:rateVAT value="0">none</inv:rateVAT>' . $amount('inv', 'home', -$drawCzk, 0)
                    . ($drawForeign === null ? '' : $amount('inv', 'foreign', -$drawForeign, 0)))
            . str_replace('typ:sourceDocument', 'inv:sourceDocument', $advanceReference) . '</inv:invoiceAdvancePaymentItem>';
        $final = '<lst:invoice version="2.0">'
            . $header('inv', 'invoice', $finalNumber, '260302', '2026-02-27', '<inv:invoiceType>issuedInvoice</inv:invoiceType>',
                "<inv:liquidation><typ:amountHome>{$remaining}</typ:amountHome></inv:liquidation>")
            . '<inv:invoiceDetail>' . $item('inv', 'invoice', 'Služby', $base, $vat, 200, 42) . $deduction . '</inv:invoiceDetail>'
            . $summary('inv', 'invoice', $base, $vat, $rate, 242) . '</lst:invoice>';
        self::append($dir . '/12_faktury_issuedInvoice.xml', '</lst:listInvoice>', $final);
        self::append($dir . '/02_uctova_osnova.xml', '</lst:listAccount>', '<lst:itemAccount id="324000" code="324000" name="Přijaté zálohy"/>');
        self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Vydané faktury', $finalNumber, 'Služby', $base, '311001', '602000', '2026-02-27')
            . self::entry('Vydané faktury', $finalNumber, 'DPH', $vat - ($withDdkp ? 420 : 0), '311001', '343021', '2026-02-27')
            . self::entry('Vydané faktury', $finalNumber, 'Vyúčtování zálohy', $withDdkp ? 2000 : $drawCzk, '324000', '311001', '2026-02-27'));

        if ($withDdkp) {
            $number = self::FOREIGN_ADVANCE_DDKP;
            $tax = '<lst:intDoc version="2.0">'
                . $header('int', 'intDoc', $number, '260303', '2026-02-25', '', '')
                . '<int:intDocDetail>' . $item('int', 'intDoc', 'Přijatá záloha', 2000, 420, 80, 16.80) . '</int:intDocDetail>'
                . $summary('int', 'intDoc', 2000, 420, 25, 96.80)
                . '<int:linkedDocuments><typ:link><typ:sourceAgenda>issuedAdvanceInvoice</typ:sourceAgenda>' . $advanceReference . '</typ:link></int:linkedDocuments>'
                . '</lst:intDoc>';
            self::file($dir . '/27_interni_doklady.xml', '<lst:listIntDoc version="2.0" state="ok">' . $tax . '</lst:listIntDoc>');
            self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>',
                self::entry('Interní doklady', $number, 'DPH z přijaté zálohy', 420, '324000', '343021', '2026-02-25'));
        }
    }

    /**
     * Agenda z {@see write()} s doklady v EUR tak, jak je vede POHODA: částky položek v EUR
     * (`foreignCurrency`) i v Kč (`homeCurrency`), rekapitulace v Kč, v deníku Kč.
     *
     *  - 26FV0020: 2 položky, 100 + 21 EUR a 40 + 8,40 EUR, v Kč 2 512 + 527,52 a 1 004,80 + 211,01
     *    (přesně kurzem 25,12), celkem 169,40 EUR = 4 255,33 Kč, neuhrazená;
     *  - 26FV0021: 329 + 69,09 EUR, základ 8 264,45 a daň 1 735,55 Kč ze zdroje.
     *    Zdrojový součet je 10 000 Kč, přepočet kurzem 10 000,02 Kč (hranice KH A.4/A.5).
     *  - 26PF0020: přijatá 200 + 42 EUR = 5 024 + 1 055,04 Kč, uhrazená bankou 6 079,04 Kč.
     */
    public static function withForeignCurrencyDocuments(string $agendaDir): void
    {
        $item = static fn (string $text, float $qty, float $base, float $vat, float $foreignBase, float $foreignVat): string =>
            '<inv:invoiceItem><inv:text>' . $text . '</inv:text><inv:quantity>' . $qty . '</inv:quantity><inv:rateVAT value="21">high</inv:rateVAT>'
            . '<inv:homeCurrency><typ:unitPrice>' . round($base / $qty, 2) . '</typ:unitPrice><typ:price>' . $base . '</typ:price><typ:priceVAT>' . $vat . '</typ:priceVAT><typ:priceSum>' . round($base + $vat, 2) . '</typ:priceSum></inv:homeCurrency>'
            . '<inv:foreignCurrency><typ:unitPrice>' . round($foreignBase / $qty, 2) . '</typ:unitPrice><typ:price>' . $foreignBase . '</typ:price><typ:priceVAT>' . $foreignVat . '</typ:priceVAT><typ:priceSum>' . round($foreignBase + $foreignVat, 2) . '</typ:priceSum></inv:foreignCurrency></inv:invoiceItem>';
        $document = static fn (string $type, string $number, string $vs, string $date, string $items, float $base, float $vat, float $foreignTotal, string $liquidation, string $extra = ''): string =>
            '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>' . $type . '</inv:invoiceType><inv:number><typ:numberRequested>' . $number . '</typ:numberRequested></inv:number>'
            . '<inv:symVar>' . $vs . '</inv:symVar>' . ($type === 'receivedInvoice' ? '<inv:originalDocument>D-' . $number . '</inv:originalDocument>' : '')
            . '<inv:date>' . $date . '</inv:date><inv:dateTax>' . $date . '</inv:dateTax><inv:dateAccounting>' . $date . '</inv:dateAccounting><inv:dateDue>' . $date . '</inv:dateDue>'
            . '<inv:classificationVAT><typ:ids>' . ($type === 'issuedInvoice' ? 'UD' : 'PD') . '</typ:ids></inv:classificationVAT><inv:text>Služby v EUR</inv:text>'
            . ($type === 'issuedInvoice' ? self::partner('inv', 'Odběratel Test s.r.o.', self::CUSTOMER_ICO, 'CZ' . self::CUSTOMER_ICO) : self::partner('inv', 'Dodavatel Test s.r.o.', self::VENDOR_ICO, 'CZ' . self::VENDOR_ICO))
            . '<inv:paymentType><typ:paymentType>draft</typ:paymentType></inv:paymentType>' . $liquidation . '</inv:invoiceHeader>'
            . '<inv:invoiceDetail>' . $items . '</inv:invoiceDetail>'
            . '<inv:invoiceSummary><inv:homeCurrency><typ:priceNone>0</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT rate="12">0</typ:priceLowVAT>'
            . '<typ:priceLowSum>0</typ:priceLowSum><typ:priceHigh>' . $base . '</typ:priceHigh><typ:priceHighVAT rate="21">' . $vat . '</typ:priceHighVAT>'
            . '<typ:priceHighSum>' . round($base + $vat, 2) . '</typ:priceHighSum><typ:round><typ:priceRound>0</typ:priceRound></typ:round></inv:homeCurrency>'
            . '<inv:foreignCurrency><typ:currency><typ:ids>EUR</typ:ids></typ:currency><typ:rate>' . self::FOREIGN_RATE . '</typ:rate><typ:amount>1</typ:amount>'
            . '<typ:priceSum>' . $foreignTotal . '</typ:priceSum></inv:foreignCurrency></inv:invoiceSummary>' . $extra . '</lst:invoice>';

        self::append($agendaDir . '/12_faktury_issuedInvoice.xml', '</lst:listInvoice>',
            $document('issuedInvoice', self::FOREIGN_ISSUED, self::FOREIGN_ISSUED_VS, '2026-02-20',
                $item('Konzultace', 2.0, 2512.0, 527.52, 100.0, 21.0) . $item('Licence', 1.0, 1004.8, 211.01, 40.0, 8.4),
                3516.8, 738.53, 169.4, '<inv:liquidation><typ:amountHome>4255.33</typ:amountHome></inv:liquidation>')
            . $document('issuedInvoice', self::FOREIGN_MISMATCH, '260021', '2026-02-21',
                $item('Podpora', 1.0, 8264.45, 1735.55, 329.0, 69.09), 8264.45, 1735.55, 398.09, '<inv:liquidation><typ:amountHome>10000.00</typ:amountHome></inv:liquidation>'));
        self::append($agendaDir . '/20_faktury_receivedInvoice.xml', '</lst:listInvoice>',
            $document('receivedInvoice', self::FOREIGN_PURCHASE, '2026020', '2026-02-22',
                $item('Vývoj', 1.0, 5024.0, 1055.04, 200.0, 42.0), 5024.0, 1055.04, 242.0,
                '<inv:liquidation><typ:amountHome>0</typ:amountHome><typ:date>2026-02-25</typ:date></inv:liquidation>',
                '<inv:liquidations><typ:liquidation><typ:id>' . abs(crc32(self::FOREIGN_PURCHASE)) . '</typ:id><typ:date>2026-02-25</typ:date><typ:sourceAgenda>bank</typ:sourceAgenda>'
                    . '<typ:sourceDocument><typ:id>' . abs(crc32(self::FOREIGN_PURCHASE_BANK)) . '</typ:id><typ:number>' . self::FOREIGN_PURCHASE_BANK . '</typ:number></typ:sourceDocument>'
                    . '<typ:amount>6079.04</typ:amount></typ:liquidation></inv:liquidations>'));
        self::append($agendaDir . '/29_banka.xml', '</lst:listBank>',
            self::bank(self::FOREIGN_PURCHASE_BANK, 'expense', '2026-02-25', 6079.04, '2026020', 'Dodavatel Test s.r.o.', self::PARTNER_ACCOUNT));
        self::append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Vydané faktury', self::FOREIGN_ISSUED, 'Služby v EUR', 3516.8, '311001', '602000', '2026-02-20')
            . self::entry('Vydané faktury', self::FOREIGN_ISSUED, 'DPH', 738.53, '311001', '343021', '2026-02-20')
            . self::entry('Vydané faktury', self::FOREIGN_MISMATCH, 'Služby v EUR', 8264.45, '311001', '602000', '2026-02-21')
            . self::entry('Vydané faktury', self::FOREIGN_MISMATCH, 'DPH', 1735.55, '311001', '343021', '2026-02-21')
            . self::entry('Přijaté faktury', self::FOREIGN_PURCHASE, 'Vývoj', 5024, '518000', '321001', '2026-02-22')
            . self::entry('Přijaté faktury', self::FOREIGN_PURCHASE, 'DPH', 1055.04, '343011', '321001', '2026-02-22')
            . self::entry('Banka', self::FOREIGN_PURCHASE_BANK, 'Úhrada ' . self::FOREIGN_PURCHASE, 6079.04, '321001', '221001', '2026-02-25'));
    }

    /**
     * Příjem 4 255,33 Kč s VS faktury 26FV0020 bez zaúčtování v POHODĚ (předkontace „Nevím")
     * - převod ho spáruje s fakturou v EUR podle VS a částky v Kč.
     */
    public static function withForeignCurrencyReceipt(string $agendaDir): void
    {
        self::append($agendaDir . '/29_banka.xml', '</lst:listBank>',
            self::bank(self::FOREIGN_RECEIPT, 'receipt', '2026-03-10', 4255.33, self::FOREIGN_ISSUED_VS, 'Odběratel Test s.r.o.', self::PARTNER_ACCOUNT));
    }

    /** Odpočet uplatněný před datem plnění ({@see withEarlyClaims()}). */
    public const EARLY_CLAIM_PREVIOUS = '25PF0900';
    public const EARLY_CLAIM_CURRENT = '26PF0050';

    /**
     * Přijaté faktury 1 000 + 210 Kč, u kterých se v POHODĚ liší datum odpočtu („Datum
     * odp./doruč.", `dateTax`) od DUZP z dokladu dodavatele („Datum KH DPH", `dateKHDPH`):
     *  - 25PF0900: doklad minulého období, vystaven 10. 12. 2025 s DUZP 10. 12. 2025,
     *    odpočet uplatněn až 1. 1. 2026 - za období odpočtu je v přiznání agendy;
     *  - 26PF0050: vystaven 20. 1. 2026 a odpočet uplatněn 20. 1. 2026, DUZP až 1. 3. 2026.
     *    Odpočet před DUZP MyÚčto nepřipustí.
     */
    public static function withEarlyClaims(string $agendaDir): void
    {
        self::append($agendaDir . '/20_faktury_receivedInvoice.xml', '</lst:listInvoice>',
            self::receivedWithDates(self::EARLY_CLAIM_PREVIOUS, '2025-12-10', '2026-01-01', '2025-12-10', 1000, 210)
            . self::receivedWithDates(self::EARLY_CLAIM_CURRENT, '2026-01-20', '2026-01-20', '2026-03-01', 1000, 210));
        self::append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Přijaté faktury', self::EARLY_CLAIM_CURRENT, 'Služby', 1000, '518000', '321001', '2026-01-20')
            . self::entry('Přijaté faktury', self::EARLY_CLAIM_CURRENT, 'DPH', 210, '343011', '321001', '2026-01-20'));
    }

    /** Doklady s různým DUZP a datem odpočtu ({@see withSplitVatDates()}). */
    public const SPLIT_DOMESTIC = '26PF0061';
    public const SPLIT_FOREIGN_SAME_MONTH = '26PF0062';
    public const SPLIT_FOREIGN_OTHER_MONTH = '26PF0063';
    public const SPLIT_JANUARY = '26PF0064';

    /**
     * Přijaté faktury, u kterých POHODA vede DUZP z dokladu dodavatele (`dateKHDPH`) před
     * datem odpočtu (`dateTax`):
     *  - 26PF0061: tuzemská faktura 10 000 + 2 100 Kč (KH B.2), DUZP 27. 2. 2026, odpočet
     *    1. 3. 2026 - odpočet v březnu, v KH DPPD 27. 2.;
     *  - 26PF0062: služba z EU 2 500 Kč se samovyměřením (interní doklad 26DD0062 bez data
     *    KH DPH, DUZP nese jen faktura), DUZP 5. 3., přiznáno 20. 3. 2026 - stejný měsíc;
     *  - 26PF0063: služba z EU 2 000 Kč se samovyměřením (26DD0063), DUZP 26. 2., přiznáno
     *    2. 3. 2026 - samovyměření je v POHODĚ v březnu;
     *  - 26PF0064: tuzemská faktura 1 000 + 210 Kč, DUZP 12. 1., odpočet 15. 1. 2026.
     */
    public static function withSplitVatDates(string $agendaDir): void
    {
        $foreign = static function (string $number, string $deduction, string $duzp, float $base): string {
            $none = '<inv:invoiceSummary><inv:homeCurrency><typ:priceNone>' . $base . '</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT rate="12">0</typ:priceLowVAT>'
                . '<typ:priceLowSum>0</typ:priceLowSum><typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT rate="21">0</typ:priceHighVAT>'
                . '<typ:priceHighSum>0</typ:priceHighSum><typ:round><typ:priceRound>0</typ:priceRound></typ:round></inv:homeCurrency></inv:invoiceSummary>';
            $xml = str_replace(
                [self::summary('inv', $base, 0), '<typ:ids>PD</typ:ids>'],
                [$none, '<typ:ids>PDslRegEU</typ:ids>'],
                self::receivedWithDates($number, $deduction, $deduction, $duzp, $base, 0),
            );
            return (string) preg_replace('~<inv:partnerIdentity>.*?</inv:partnerIdentity>~s',
                '<inv:partnerIdentity><typ:address><typ:company>Lieferant Test GmbH</typ:company><typ:city>Berlin</typ:city><typ:street>Teststraße 1</typ:street>'
                . '<typ:zip>10115</typ:zip><typ:country><typ:ids>DE</typ:ids></typ:country><typ:dic>DE999999999</typ:dic></typ:address></inv:partnerIdentity>', $xml);
        };
        $selfAssessment = static fn (string $number, string $invoice, string $deduction, ?string $duzp, float $base): string =>
            '<lst:intDoc version="2.0"><int:intDocHeader><int:number><typ:numberRequested>' . $number . '</typ:numberRequested></int:number>'
            . '<int:date>' . $deduction . '</int:date><int:dateTax>' . $deduction . '</int:dateTax><int:dateAccounting>' . $deduction . '</int:dateAccounting>'
            . ($duzp !== null ? '<int:dateKHDPH>' . $duzp . '</int:dateKHDPH>' : '')
            . '<int:classificationVAT><typ:ids>DDslRegEU</typ:ids></int:classificationVAT><int:text>Vyměření DPH k ' . $invoice . '</int:text></int:intDocHeader>'
            . '<int:intDocDetail><int:intDocItem><int:text>Služba z EU</int:text><int:rateVAT value="21">high</int:rateVAT>'
            . '<int:homeCurrency><typ:price>' . $base . '</typ:price><typ:priceVAT>' . round($base * 0.21, 2) . '</typ:priceVAT></int:homeCurrency></int:intDocItem></int:intDocDetail>'
            . '<int:linkedDocuments><typ:link><typ:sourceAgenda>receivedInvoice</typ:sourceAgenda><typ:sourceDocument><typ:number>' . $invoice . '</typ:number></typ:sourceDocument></typ:link></int:linkedDocuments>'
            . '</lst:intDoc>';
        self::append($agendaDir . '/20_faktury_receivedInvoice.xml', '</lst:listInvoice>',
            self::receivedWithDates(self::SPLIT_DOMESTIC, '2026-03-01', '2026-03-01', '2026-02-27', 10000, 2100)
            . $foreign(self::SPLIT_FOREIGN_SAME_MONTH, '2026-03-20', '2026-03-05', 2500)
            . $foreign(self::SPLIT_FOREIGN_OTHER_MONTH, '2026-03-02', '2026-02-26', 2000)
            . self::receivedWithDates(self::SPLIT_JANUARY, '2026-01-15', '2026-01-15', '2026-01-12', 1000, 210));
        $internal = $agendaDir . '/27_interni_doklady.xml';
        $documents = $selfAssessment('26DD0062', self::SPLIT_FOREIGN_SAME_MONTH, '2026-03-20', null, 2500)
            . $selfAssessment('26DD0063', self::SPLIT_FOREIGN_OTHER_MONTH, '2026-03-02', '2026-02-26', 2000);
        is_file($internal)
            ? self::append($internal, '</lst:listIntDoc>', $documents)
            : self::file($internal, '<lst:listIntDoc version="2.0" state="ok">' . $documents . '</lst:listIntDoc>');
        self::append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Přijaté faktury', self::SPLIT_DOMESTIC, 'Služby', 10000, '518000', '321001', '2026-03-01')
            . self::entry('Přijaté faktury', self::SPLIT_DOMESTIC, 'DPH', 2100, '343011', '321001', '2026-03-01')
            . self::entry('Přijaté faktury', self::SPLIT_FOREIGN_SAME_MONTH, 'Služba z EU', 2500, '518000', '321001', '2026-03-20')
            . self::entry('Interní doklady', '26DD0062', 'DPH samovyměření', 525, '343011', '343021', '2026-03-20')
            . self::entry('Přijaté faktury', self::SPLIT_FOREIGN_OTHER_MONTH, 'Služba z EU', 2000, '518000', '321001', '2026-03-02')
            . self::entry('Interní doklady', '26DD0063', 'DPH samovyměření', 420, '343011', '343021', '2026-03-02')
            . self::entry('Přijaté faktury', self::SPLIT_JANUARY, 'Služby', 1000, '518000', '321001', '2026-01-15')
            . self::entry('Přijaté faktury', self::SPLIT_JANUARY, 'DPH', 210, '343011', '321001', '2026-01-15'));
    }

    /** Přijatá faktura od tuzemského dodavatele s datem vystavení, datem odpočtu (`dateTax`) a DUZP (`dateKHDPH`). */
    private static function receivedWithDates(string $number, string $date, string $deduction, string $duzp, float $base, float $vat): string
    {
        return str_replace(
            ['<inv:dateTax>' . $date . '</inv:dateTax>', '<inv:dateKHDPH>' . $date . '</inv:dateKHDPH>'],
            ['<inv:dateTax>' . $deduction . '</inv:dateTax>', '<inv:dateKHDPH>' . $duzp . '</inv:dateKHDPH>'],
            self::invoice('receivedInvoice', $number, substr($number, -4), $date, $base, $vat),
        );
    }

    /** Doklady s předkontací „Nevím" ({@see withNotYetPosted()}). */
    public const NOT_POSTED_PURCHASE = '26PF0090';
    public const NOT_POSTED_ISSUED = '26FV0090';

    /**
     * Přijatá faktura 26PF0090 a vydaná 26FV0090 s předkontací „Nevím" (zaúčtuje se později):
     * v deníku POHODY zápis nemají, převod je proto nesmí označit jako zaúčtované.
     */
    public static function withNotYetPosted(string $agendaDir): void
    {
        $later = static fn (string $xml): string => str_replace('<inv:text>Služby</inv:text>',
            '<inv:text>Služby</inv:text><inv:accounting><typ:ids>Nevím</typ:ids></inv:accounting>', $xml);
        self::append($agendaDir . '/20_faktury_receivedInvoice.xml', '</lst:listInvoice>',
            $later(self::invoice('receivedInvoice', self::NOT_POSTED_PURCHASE, '2026090', '2026-02-15', 1000, 210)));
        self::append($agendaDir . '/12_faktury_issuedInvoice.xml', '</lst:listInvoice>',
            $later(self::invoice('issuedInvoice', self::NOT_POSTED_ISSUED, '2026091', '2026-02-16', 1000, 210)));
    }

    /** Úhrada přes platební bránu ({@see withPaymentGateway()}). */
    public const GATEWAY_INVOICE = '26FV0040';
    public const GATEWAY_BANK = 'BAN0010040';

    /**
     * Faktura 26FV0040 (1 000 + 210 Kč) uhrazená přes platební bránu tak, jak ji vede POHODA:
     * dva bankovní doklady se stejným číslem BAN0010040 a datem - nejdřív poplatek brány
     * 20 Kč, pak příjem 1 210 Kč, kterým je faktura zlikvidovaná. V deníku mají oba doklady
     * zápis pod týmž číslem.
     */
    public static function withPaymentGateway(string $agendaDir): void
    {
        $doc = static fn (string $id, string $type, float $amount, string $vs): string =>
            str_replace('<bnk:id>' . abs(crc32(self::GATEWAY_BANK)) . '</bnk:id>', '<bnk:id>' . abs(crc32($id)) . '</bnk:id>',
                self::bank(self::GATEWAY_BANK, $type, '2026-03-05', $amount, $vs, 'Platební brána Test'));
        self::append($agendaDir . '/12_faktury_issuedInvoice.xml', '</lst:listInvoice>',
            self::invoice('issuedInvoice', self::GATEWAY_INVOICE, '260040', '2026-03-01', 1000, 210, '', 'GW-PAY', self::GATEWAY_BANK));
        self::append($agendaDir . '/29_banka.xml', '</lst:listBank>',
            $doc('GW-FEE', 'expense', 20, '') . $doc('GW-PAY', 'receipt', 1210, '260040'));
        self::append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Vydané faktury', self::GATEWAY_INVOICE, 'Služby', 1000, '311001', '602000', '2026-03-01')
            . self::entry('Vydané faktury', self::GATEWAY_INVOICE, 'DPH', 210, '311001', '343021', '2026-03-01')
            . self::entry('Banka', self::GATEWAY_BANK, 'Poplatek brány', 20, '568000', '221001', '2026-03-05')
            . self::entry('Banka', self::GATEWAY_BANK, 'Úhrada ' . self::GATEWAY_INVOICE, 1210, '221001', '311001', '2026-03-05'));
    }

    /** Výpis pod jedním číslem dokladu ({@see withSharedBankNumber()}). */
    public const SHARED_BANK = 'BAN0010050';
    public const SHARED_BANK_UNBOOKED = -150.0;

    /**
     * Výpis, který POHODA vede pod jediným číslem dokladu: tři pohyby BAN0010050 téhož dne.
     * Příjem 500 Kč (221/261) a poplatek 20 Kč (568/221) mají řádek v deníku, výdaj 150 Kč
     * má předkontaci „Nevím" a řádek nemá.
     */
    public static function withSharedBankNumber(string $agendaDir): void
    {
        $doc = static fn (string $id, string $type, float $amount): string =>
            str_replace('<bnk:id>' . abs(crc32(self::SHARED_BANK)) . '</bnk:id>', '<bnk:id>' . abs(crc32($id)) . '</bnk:id>',
                self::bank(self::SHARED_BANK, $type, '2026-04-10', $amount, '', 'Banka Test'));
        self::append($agendaDir . '/02_uctova_osnova.xml', '</lst:listAccount>', '<lst:itemAccount id="261000" code="261000" name="Peníze na cestě"/>');
        self::append($agendaDir . '/29_banka.xml', '</lst:listBank>',
            $doc('SB-IN', 'receipt', 500) . $doc('SB-FEE', 'expense', 20) . $doc('SB-OPEN', 'expense', abs(self::SHARED_BANK_UNBOOKED)));
        self::append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Banka', self::SHARED_BANK, 'Převod z jiného účtu', 500, '221001', '261000', '2026-04-10')
            . self::entry('Banka', self::SHARED_BANK, 'Poplatek', 20, '568000', '221001', '2026-04-10'));
    }

    /** Účet v EUR ({@see withEurBankAccount()}): zkratka v POHODĚ, číslo (modulo 11), analytika. */
    public const EUR_ACCOUNT = 'BANE';
    public const EUR_ACCOUNT_NUMBER = '2605000002';
    public const EUR_ANALYTIC = '221002';
    /** Korunová faktura uhrazená z účtu v EUR: 10 000 + 2 100 Kč = 500 EUR kurzem 24,20. */
    public const EUR_INVOICE = '26FV0009';
    public const EUR_INVOICE_VS = '2026009';
    public const EUR_RECEIPT = 'BANE0001';
    public const EUR_FEE = 'BANE0002';
    public const EUR_FX_DIFFERENCE = 'BANE0003';

    /**
     * Bankovní účet v EUR tak, jak ho vede POHODA: číselník účtů měnu nenese (XML), každý
     * doklad účtu nese částku v měně (`bnk:foreignCurrency`) i v Kč. Počáteční stav
     * 1 000 EUR kurzem 24,245 (24 245 Kč, otevírací zápis 221002), úhrada faktury
     * {@see EUR_INVOICE} 500 EUR kurzem 24,20 (12 100 Kč), poplatek 2 EUR kurzem 24,25
     * (48,50 Kč) a uzávěrka kurzových rozdílů 150 Kč bez částky v měně (221002/663000).
     * Stav účtu na konci je 1 498 EUR.
     */
    public static function withEurBankAccount(string $agendaDir): void
    {
        $doc = static fn (string $number, string $type, string $date, float $home, float $foreign, float $rate, string $statement, string $text, string $vs = '', bool $opening = false): string =>
            '<lst:bank version="2.0"><bnk:bankHeader>' . ($opening ? '' : '<bnk:id>' . abs(crc32($number)) . '</bnk:id>')
            . '<bnk:bankType>' . $type . '</bnk:bankType><bnk:account><typ:ids>' . self::EUR_ACCOUNT . '</typ:ids></bnk:account>'
            . ($opening ? '' : '<bnk:number>' . $number . '</bnk:number><bnk:statementNumber><bnk:statementNumber>' . $statement . '</bnk:statementNumber></bnk:statementNumber>')
            . '<bnk:symVar>' . $vs . '</bnk:symVar><bnk:dateStatement>' . $date . '</bnk:dateStatement><bnk:datePayment>' . $date . '</bnk:datePayment>'
            . ($opening ? '<bnk:accounting><typ:ids>Bez</typ:ids><typ:accountingType>withoutAccounting</typ:accountingType></bnk:accounting>' : '')
            . '<bnk:text>' . $text . '</bnk:text><bnk:partnerIdentity><typ:address><typ:company>Odběratel Test s.r.o.</typ:company></typ:address></bnk:partnerIdentity></bnk:bankHeader>'
            . '<bnk:bankSummary><bnk:homeCurrency><typ:priceNone>' . $home . '</typ:priceNone><typ:priceLowSum>0</typ:priceLowSum><typ:priceHighSum>0</typ:priceHighSum>'
            . '<typ:round><typ:priceRound>0</typ:priceRound></typ:round></bnk:homeCurrency>'
            . '<bnk:foreignCurrency><typ:currency><typ:ids>EUR</typ:ids></typ:currency><typ:rate>' . $rate . '</typ:rate><typ:amount>1</typ:amount>'
            . '<typ:priceSum>' . $foreign . '</typ:priceSum></bnk:foreignCurrency></bnk:bankSummary></lst:bank>';
        self::append($agendaDir . '/02_uctova_osnova.xml', '</lst:listAccount>',
            '<lst:itemAccount id="' . self::EUR_ANALYTIC . '" code="' . self::EUR_ANALYTIC . '" name="Bankovní účet EUR"/>'
            . '<lst:itemAccount id="663000" code="663000" name="Kurzové zisky"/>');
        self::append($agendaDir . '/31_bankovni_ucty.xml', '</lst:listBankAccount>',
            '<lst:bankAccount version="2.0"><bka:bankAccountHeader><bka:ids>' . self::EUR_ACCOUNT . '</bka:ids>'
            . '<bka:numberAccount>' . self::EUR_ACCOUNT_NUMBER . '</bka:numberAccount><bka:codeBank>' . self::BANK_CODE . '</bka:codeBank><bka:nameBank>Testovací banka</bka:nameBank>'
            . '<bka:analyticAccount><typ:ids>' . self::EUR_ANALYTIC . '</typ:ids></bka:analyticAccount></bka:bankAccountHeader></lst:bankAccount>');
        self::append($agendaDir . '/12_faktury_issuedInvoice.xml', '</lst:listInvoice>',
            self::invoice('issuedInvoice', self::EUR_INVOICE, self::EUR_INVOICE_VS, '2026-02-01', 10000, 2100, '', self::EUR_RECEIPT));
        self::append($agendaDir . '/29_banka.xml', '</lst:listBank>',
            $doc('', 'receipt', '2026-01-01', 24245, 1000, 24.245, '', 'Počáteční stav bankovního účtu ' . self::EUR_ACCOUNT, '', true)
            . $doc(self::EUR_RECEIPT, 'receipt', '2026-02-10', 12100, 500, 24.20, '001', 'Úhrada ' . self::EUR_INVOICE, self::EUR_INVOICE_VS)
            . $doc(self::EUR_FEE, 'expense', '2026-02-27', 48.50, 2, 24.25, '001', 'Poplatek')
            . $doc(self::EUR_FX_DIFFERENCE, 'receipt', '2026-03-31', 150, 0, 24.515, '002', 'Uzávěrka kurzových rozdílů - kurzový zisk'));
        self::append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', 24245, self::EUR_ANALYTIC, '701000', '2026-01-01')
            . self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', 24245, '701000', '411000', '2026-01-01')
            . self::entry('Vydané faktury', self::EUR_INVOICE, 'Služby', 10000, '311001', '602000', '2026-02-01')
            . self::entry('Vydané faktury', self::EUR_INVOICE, 'DPH', 2100, '311001', '343021', '2026-02-01')
            . self::entry('Banka', self::EUR_RECEIPT, 'Úhrada ' . self::EUR_INVOICE, 12100, self::EUR_ANALYTIC, '311001', '2026-02-10')
            . self::entry('Banka', self::EUR_FEE, 'Poplatek', 48.50, '568000', self::EUR_ANALYTIC, '2026-02-27')
            . self::entry('Banka', self::EUR_FX_DIFFERENCE, 'Kurzový zisk', 150, self::EUR_ANALYTIC, '663000', '2026-03-31'));
    }

    /** Číslo bankovního dokladu použité znovu o rok později ({@see withBankNumberNextYear()}). */
    public const NEXT_YEAR_BANK = 'BAN0010070';

    /**
     * Číselná řada banky se v POHODĚ každý rok začíná znovu: příjem 400 Kč z března má
     * v deníku řádek, výdaj 250 Kč se stejným číslem o rok později (agenda vede i doklady
     * po konci roku) má předkontaci „Nevím" a řádek nemá.
     */
    public static function withBankNumberNextYear(string $agendaDir): void
    {
        $doc = static fn (string $id, string $type, string $date, float $amount): string =>
            str_replace('<bnk:id>' . abs(crc32(self::NEXT_YEAR_BANK)) . '</bnk:id>', '<bnk:id>' . abs(crc32($id)) . '</bnk:id>',
                self::bank(self::NEXT_YEAR_BANK, $type, $date, $amount, '', 'Banka Test'));
        self::append($agendaDir . '/29_banka.xml', '</lst:listBank>',
            $doc('NY-OLD', 'receipt', '2026-03-03', 400) . $doc('NY-NEW', 'expense', self::NEXT_YEAR . '-03-02', 250));
        self::append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Banka', self::NEXT_YEAR_BANK, 'Příjem', 400, '221001', '602000', '2026-03-03'));
    }

    /** Výdaj zaúčtovaný předkontací pro příjem ({@see withOppositeDirectionPayment()}). */
    public const OPPOSITE_BANK = 'BAN0010060';

    /**
     * Výdaj 300 Kč, který účetní v POHODĚ zaúčtovala předkontací pro příjem: MD 221 / D 335.
     * Účet 221 se v deníku pohne opačně než peníze, banka proti deníku nesedí o 600 Kč.
     */
    public static function withOppositeDirectionPayment(string $agendaDir): void
    {
        self::append($agendaDir . '/02_uctova_osnova.xml', '</lst:listAccount>', '<lst:itemAccount id="335000" code="335000" name="Pohledávky za zaměstnanci"/>');
        self::append($agendaDir . '/29_banka.xml', '</lst:listBank>', self::bank(self::OPPOSITE_BANK, 'expense', '2026-04-20', 300, '', 'Zaměstnanec Test'));
        self::append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Banka', self::OPPOSITE_BANK, 'Záloha na cestovné', 300, '221001', '335000', '2026-04-20'));
    }

    /** Totéž bez částek v cizí měně - doklady, jak by je převod převzal v Kč. */
    public static function withoutForeignAmounts(string $agendaDir): void
    {
        foreach (['12_faktury_issuedInvoice.xml', '20_faktury_receivedInvoice.xml'] as $name) {
            $file = $agendaDir . '/' . $name;
            file_put_contents($file, (string) preg_replace('~<inv:foreignCurrency>.*?</inv:foreignCurrency>~s', '', (string) file_get_contents($file)));
        }
    }

    /** Doklady pro vazby záloh, zápočtů a kurzových rozdílů ({@see withAdvancesAndSettlements()}). */
    public const LINK_ADVANCE = '26ZP0001';
    public const LINK_ADVANCE_FALLBACK = '26ZP0002';
    public const LINK_ADVANCE_PAIRED = '26ZP0003';
    public const LINK_ADVANCE_SPLIT = '26ZP0004';
    public const REFUND_ADVANCE = '26ZP0005';
    public const FIFO_ADVANCES = ['26ZP0006', '26ZP0007'];
    public const LINK_FINAL = '26PF0101';
    public const LINK_FINAL_MULTI = '26PF0102';
    public const LINK_FINAL_SPLIT = ['26PF0103', '26PF0104'];
    public const FIFO_FINAL = '26PF0105';
    public const FX_PURCHASE = '26PF0106';
    public const FX_ISSUED = '26FV0101';
    public const OFFSET_INVOICE = '26FV0102';
    public const OFFSET_CREDIT_NOTE = '26DV0001';
    public const OFFSET_DOCUMENT = 'ZAP0001';
    public const TAX_DOCUMENT_LINKED = '26ZD0001';
    public const TAX_DOCUMENT_BY_TEXT = '26ZD0002';
    public const TAX_DOCUMENT_WRONG_AMOUNT = '26ZD0003';
    public const REFUND_VENDOR = 'Vratka Test s.r.o.';
    public const REFUND_ADVANCE_BY_VS = '26ZP0008';
    public const REFUND_VENDOR_BY_VS = 'Vratka VS Test s.r.o.';
    public const FIFO_VENDOR = 'Pronajímatel Test s.r.o.';

    /**
     * Agenda z {@see write()} s čerpáním záloh, zápočty interním dokladem a kurzovými rozdíly
     * v zápisu úhrady (zdroje vazeb {@see \MyInvoice\Service\Migration\Pohoda\DocumentLinker}):
     *
     *  - zálohy 26ZP0001 až 26ZP0004 (neuhrazené, Dodavatel Test): 26PF0101 odečítá položkou
     *    odpočtu jedinou zálohu 26ZP0001 (vazba na dokladu), 26PF0102 dvě zálohy 26ZP0002
     *    a 26ZP0003, záloha 26ZP0004 se čerpá postupně fakturami 26PF0103 a 26PF0104 (400 + 400);
     *  - DDKP (interní doklady v členění PD): 26ZD0001 s vazbou na 26ZP0001, 26ZD0002 jen
     *    s textem „…(zálohová faktura č. 26ZP0002)" (stejný partner i částka jako záloha),
     *    26ZD0003 s textem o 26ZP0003, ale jinou částkou;
     *  - záloha 26ZP0005 (1 000, Vratka Test, doklad dodavatele = VS 2026105) zaplacená na 314
     *    a příchozí platba 300 s jejím VS zaúčtovaná na 314 bez vazby (vrácení zálohy);
     *    záloha 26ZP0008 (400, Vratka VS Test) totéž, jen doklad dodavatele `ZF-2026-8` nese
     *    jiné číslo než VS 2026108, se kterým přišlo vrácení celé zálohy;
     *  - zálohy 26ZP0006 a 26ZP0007 (po 500, Pronajímatel Test) zaplacené na 314 a faktura
     *    26PF0105, která je odečítá obyčejnou položkou „Odečet zálohy" 700 (kredit 314);
     *  - 26PF0106 (1 210) uhrazená pohybem 1 200, kurzový zisk 10 v zápisu úhrady (321/663);
     *    26FV0101 (1 210) uhrazená příjmem 1 200, kurzová ztráta 10 v zápisu úhrady (563/311);
     *  - 26FV0102 (1 210) a dobropis 26DV0001 (-1 210) vyrovnané interním dokladem ZAP0001.
     */
    public static function withAdvancesAndSettlements(string $agendaDir): void
    {
        $vendor = self::partner('inv', 'Dodavatel Test s.r.o.', self::VENDOR_ICO, 'CZ' . self::VENDOR_ICO);
        $customer = self::partner('inv', 'Odběratel Test s.r.o.', self::CUSTOMER_ICO, 'CZ' . self::CUSTOMER_ICO);
        $named = static fn (string $ns, string $name): string =>
            '<' . $ns . ':partnerIdentity><typ:address><typ:company>' . $name . '</typ:company><typ:city>Brno</typ:city></typ:address></' . $ns . ':partnerIdentity>';
        $liquidation = static fn (string $agenda, string $source, string $date, float $amount): string =>
            '<typ:liquidation><typ:id>' . abs(crc32($source . $date . $amount . $agenda)) . '</typ:id><typ:date>' . $date . '</typ:date><typ:sourceAgenda>' . $agenda . '</typ:sourceAgenda>'
            . '<typ:sourceDocument>' . ($agenda === 'bank' ? '<typ:id>' . abs(crc32($source)) . '</typ:id>' : '') . '<typ:number>' . $source . '</typ:number></typ:sourceDocument>'
            . '<typ:amount>' . $amount . '</typ:amount></typ:liquidation>';
        $header = static fn (string $type, string $number, string $vs, string $date, string $class, string $text, string $partner, float $remaining, ?string $paidOn = null, ?string $original = null): string =>
            '<inv:invoiceHeader><inv:invoiceType>' . $type . '</inv:invoiceType><inv:number><typ:numberRequested>' . $number . '</typ:numberRequested></inv:number>'
            . '<inv:symVar>' . $vs . '</inv:symVar>' . (str_starts_with($type, 'received') ? '<inv:originalDocument>' . ($original ?? 'D-' . $number) . '</inv:originalDocument>' : '')
            . '<inv:date>' . $date . '</inv:date><inv:dateTax>' . $date . '</inv:dateTax><inv:dateAccounting>' . $date . '</inv:dateAccounting>'
            . '<inv:dateDue>' . date('Y-m-d', (int) strtotime($date . ' +14 days')) . '</inv:dateDue>'
            . '<inv:classificationVAT><typ:ids>' . $class . '</typ:ids></inv:classificationVAT><inv:text>' . $text . '</inv:text>' . $partner
            . '<inv:paymentType><typ:paymentType>draft</typ:paymentType></inv:paymentType>'
            . '<inv:liquidation><typ:amountHome>' . $remaining . '</typ:amountHome>' . ($paidOn !== null ? '<typ:date>' . $paidOn . '</typ:date>' : '') . '</inv:liquidation></inv:invoiceHeader>';
        $item = static fn (string $text, float $base, float $vat): string =>
            '<inv:invoiceItem><inv:text>' . $text . '</inv:text><inv:quantity>1.0</inv:quantity><inv:rateVAT value="' . ($vat !== 0.0 ? '21' : '0') . '">' . ($vat !== 0.0 ? 'high' : 'none') . '</inv:rateVAT>'
            . '<inv:homeCurrency><typ:unitPrice>' . $base . '</typ:unitPrice><typ:price>' . $base . '</typ:price><typ:priceVAT>' . $vat . '</typ:priceVAT><typ:priceSum>' . ($base + $vat) . '</typ:priceSum></inv:homeCurrency></inv:invoiceItem>';
        $deduction = static fn (string $advance, float $amount): string =>
            '<inv:invoiceAdvancePaymentItem><inv:text>Odpočet zálohy</inv:text><inv:quantity>1.0</inv:quantity><inv:rateVAT value="0">none</inv:rateVAT>'
            . '<inv:homeCurrency><typ:unitPrice>' . -$amount . '</typ:unitPrice><typ:price>' . -$amount . '</typ:price><typ:priceVAT>0</typ:priceVAT><typ:priceSum>' . -$amount . '</typ:priceSum></inv:homeCurrency>'
            . '<inv:sourceDocument><typ:number>' . $advance . '</typ:number></inv:sourceDocument></inv:invoiceAdvancePaymentItem>';
        $summary = static fn (float $none, float $base, float $vat): string =>
            '<inv:invoiceSummary><inv:homeCurrency><typ:priceNone>' . $none . '</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT rate="12">0</typ:priceLowVAT>'
            . '<typ:priceLowSum>0</typ:priceLowSum><typ:priceHigh>' . $base . '</typ:priceHigh><typ:priceHighVAT rate="21">' . $vat . '</typ:priceHighVAT>'
            . '<typ:priceHighSum>' . ($base + $vat) . '</typ:priceHighSum><typ:round><typ:priceRound>0</typ:priceRound></typ:round></inv:homeCurrency></inv:invoiceSummary>';
        $advance = static fn (string $number, string $vs, string $date, float $amount, string $partner, string $liquidations = '', ?string $original = null): string =>
            '<lst:invoice version="2.0">' . $header('receivedAdvanceInvoice', $number, $vs, $date, 'PN', 'Záloha ' . $number, $partner, $liquidations === '' ? $amount : 0, $liquidations === '' ? null : $date, $original)
            . $summary($amount, 0, 0) . ($liquidations !== '' ? '<inv:liquidations>' . $liquidations . '</inv:liquidations>' : '') . '</lst:invoice>';

        self::append($agendaDir . '/02_uctova_osnova.xml', '</lst:listAccount>',
            '<lst:itemAccount id="314001" code="314001" name="Poskytnuté zálohy"/>'
            . '<lst:itemAccount id="395000" code="395000" name="Vnitřní zúčtování"/>'
            . '<lst:itemAccount id="563000" code="563000" name="Kurzové ztráty"/>'
            . '<lst:itemAccount id="663000" code="663000" name="Kurzové zisky"/>');

        self::file($agendaDir . '/23_faktury_receivedAdvanceInvoice.xml', '<lst:listInvoice version="2.0" state="ok">'
            . $advance(self::LINK_ADVANCE, '2026101', '2026-01-05', 1210, $vendor)
            . $advance(self::LINK_ADVANCE_FALLBACK, '2026102', '2026-01-05', 1210, $vendor)
            . $advance(self::LINK_ADVANCE_PAIRED, '2026103', '2026-01-05', 500, $vendor)
            . $advance(self::LINK_ADVANCE_SPLIT, '2026104', '2026-01-05', 800, $vendor)
            . $advance(self::REFUND_ADVANCE, '2026105', '2026-01-08', 1000, $named('inv', self::REFUND_VENDOR), $liquidation('bank', 'BAN0010105', '2026-01-10', 1000), '2026105')
            . $advance(self::REFUND_ADVANCE_BY_VS, '2026108', '2026-01-08', 400, $named('inv', self::REFUND_VENDOR_BY_VS), $liquidation('bank', 'BAN0010112', '2026-01-10', 400), 'ZF-2026-8')
            . $advance(self::FIFO_ADVANCES[0], '2026106', '2026-01-08', 500, $named('inv', self::FIFO_VENDOR), $liquidation('bank', 'BAN0010106', '2026-01-10', 500))
            . $advance(self::FIFO_ADVANCES[1], '2026107', '2026-01-18', 500, $named('inv', self::FIFO_VENDOR), $liquidation('bank', 'BAN0010107', '2026-01-20', 500))
            . '</lst:listInvoice>');

        self::append($agendaDir . '/20_faktury_receivedInvoice.xml', '</lst:listInvoice>',
            '<lst:invoice version="2.0">' . $header('receivedInvoice', self::LINK_FINAL, '2026111', '2026-02-02', 'PD', 'Vyúčtování', $vendor, 1210)
                . '<inv:invoiceDetail>' . $item('Služby', 2000, 420) . $deduction(self::LINK_ADVANCE, 1210) . '</inv:invoiceDetail>' . $summary(0, 2000, 420) . '</lst:invoice>'
            . '<lst:invoice version="2.0">' . $header('receivedInvoice', self::LINK_FINAL_MULTI, '2026112', '2026-02-03', 'PD', 'Vyúčtování energií', $vendor, 1920)
                . '<inv:invoiceDetail>' . $item('Energie', 3000, 630) . $deduction(self::LINK_ADVANCE_FALLBACK, 1210) . $deduction(self::LINK_ADVANCE_PAIRED, 500) . '</inv:invoiceDetail>'
                . $summary(0, 3000, 630) . '</lst:invoice>'
            . '<lst:invoice version="2.0">' . $header('receivedInvoice', self::LINK_FINAL_SPLIT[0], '2026113', '2026-02-04', 'PD', 'Nájem únor', $vendor, 810)
                . '<inv:invoiceDetail>' . $item('Nájem', 1000, 210) . $deduction(self::LINK_ADVANCE_SPLIT, 400) . '</inv:invoiceDetail>' . $summary(0, 1000, 210) . '</lst:invoice>'
            . '<lst:invoice version="2.0">' . $header('receivedInvoice', self::LINK_FINAL_SPLIT[1], '2026114', '2026-03-04', 'PD', 'Nájem březen', $vendor, 810)
                . '<inv:invoiceDetail>' . $item('Nájem', 1000, 210) . $deduction(self::LINK_ADVANCE_SPLIT, 400) . '</inv:invoiceDetail>' . $summary(0, 1000, 210) . '</lst:invoice>'
            . '<lst:invoice version="2.0">' . $header('receivedInvoice', self::FIFO_FINAL, '2026115', '2026-02-10', 'PD', 'Nájem', $named('inv', self::FIFO_VENDOR), 1720)
                . '<inv:invoiceDetail>' . $item('Nájem', 2000, 420) . $item('Odečet zálohy', -700, 0) . '</inv:invoiceDetail>' . $summary(-700, 2000, 420) . '</lst:invoice>'
            . '<lst:invoice version="2.0">' . $header('receivedInvoice', self::FX_PURCHASE, '2026116', '2026-02-12', 'PD', 'Licence', $vendor, 0, '2026-02-20')
                . $summary(0, 1000, 210) . '<inv:liquidations>' . $liquidation('bank', 'BAN0010110', '2026-02-20', 1200) . '</inv:liquidations></lst:invoice>');

        self::append($agendaDir . '/12_faktury_issuedInvoice.xml', '</lst:listInvoice>',
            '<lst:invoice version="2.0">' . $header('issuedInvoice', self::FX_ISSUED, '260101', '2026-02-12', 'UD', 'Služby', $customer, 0, '2026-02-21')
                . $summary(0, 1000, 210) . '<inv:liquidations>' . $liquidation('bank', 'BAN0010111', '2026-02-21', 1200) . '</inv:liquidations></lst:invoice>'
            . '<lst:invoice version="2.0">' . $header('issuedInvoice', self::OFFSET_INVOICE, '260102', '2026-02-14', 'UD', 'Služby', $customer, 0, '2026-02-25')
                . $summary(0, 1000, 210) . '<inv:liquidations>' . $liquidation('internalDocuments', self::OFFSET_DOCUMENT, '2026-02-25', 1210) . '</inv:liquidations></lst:invoice>');
        $credit = $agendaDir . '/13_faktury_issuedCreditNotice.xml';
        $creditNote = '<lst:invoice version="2.0">' . $header('issuedCreditNotice', self::OFFSET_CREDIT_NOTE, '260201', '2026-02-20', 'UD', 'Dobropis', $customer, 0, '2026-02-25')
            . $summary(0, -1000, -210) . '<inv:liquidations>' . $liquidation('internalDocuments', self::OFFSET_DOCUMENT, '2026-02-25', -1210) . '</inv:liquidations></lst:invoice>';
        is_file($credit)
            ? self::append($credit, '</lst:listInvoice>', $creditNote)
            : self::file($credit, '<lst:listInvoice version="2.0" state="ok">' . $creditNote . '</lst:listInvoice>');

        $taxDocument = static fn (string $number, string $text, string $links): string =>
            '<lst:intDoc version="2.0"><int:intDocHeader><int:number><typ:numberRequested>' . $number . '</typ:numberRequested></int:number>'
            . '<int:date>2026-01-15</int:date><int:dateTax>2026-01-15</int:dateTax><int:dateAccounting>2026-01-15</int:dateAccounting>'
            . '<int:classificationVAT><typ:ids>PD</typ:ids></int:classificationVAT><int:text>' . $text . '</int:text>'
            . self::partner('int', 'Dodavatel Test s.r.o.', self::VENDOR_ICO, 'CZ' . self::VENDOR_ICO) . '</int:intDocHeader>'
            . '<int:intDocDetail><int:intDocItem><int:text>' . $text . '</int:text><int:quantity>1.0</int:quantity><int:rateVAT value="21">high</int:rateVAT>'
            . '<int:homeCurrency><typ:unitPrice>1000</typ:unitPrice><typ:price>1000</typ:price><typ:priceVAT>210</typ:priceVAT><typ:priceSum>1210</typ:priceSum></int:homeCurrency></int:intDocItem></int:intDocDetail>'
            . str_replace(['int:invoiceSummary'], ['int:intDocSummary'], self::summary('int', 1000, 210))
            . ($links !== '' ? '<int:linkedDocuments><typ:link><typ:sourceAgenda>receivedAdvanceInvoice</typ:sourceAgenda><typ:sourceDocument><typ:number>' . $links . '</typ:number></typ:sourceDocument></typ:link></int:linkedDocuments>' : '')
            . '</lst:intDoc>';
        $internal = $agendaDir . '/27_interni_doklady.xml';
        $taxDocuments = $taxDocument(self::TAX_DOCUMENT_LINKED, 'Daňový doklad k přijaté platbě', self::LINK_ADVANCE)
            . $taxDocument(self::TAX_DOCUMENT_BY_TEXT, 'Daňový doklad k přijaté platbě (zálohová faktura č. ' . self::LINK_ADVANCE_FALLBACK . ')', '')
            . $taxDocument(self::TAX_DOCUMENT_WRONG_AMOUNT, 'Daňový doklad k uhrazené zálohové faktuře č. ' . self::LINK_ADVANCE_PAIRED, '');
        is_file($internal)
            ? self::append($internal, '</lst:listIntDoc>', $taxDocuments)
            : self::file($internal, '<lst:listIntDoc version="2.0" state="ok">' . $taxDocuments . '</lst:listIntDoc>');

        self::append($agendaDir . '/29_banka.xml', '</lst:listBank>',
            self::bank('BAN0010105', 'expense', '2026-01-10', 1000, '2026105', self::REFUND_VENDOR)
            . self::bank('BAN0010106', 'expense', '2026-01-10', 500, '2026106', self::FIFO_VENDOR)
            . self::bank('BAN0010107', 'expense', '2026-01-20', 500, '2026107', self::FIFO_VENDOR)
            . self::bank('BAN0010108', 'receipt', '2026-03-15', 300, '2026105', self::REFUND_VENDOR)
            . self::bank('BAN0010112', 'expense', '2026-01-10', 400, '2026108', self::REFUND_VENDOR_BY_VS)
            . self::bank('BAN0010113', 'receipt', '2026-03-16', 400, '2026108', self::REFUND_VENDOR_BY_VS)
            . self::bank('BAN0010110', 'expense', '2026-02-20', 1200, '2026116', 'Dodavatel Test s.r.o.')
            . self::bank('BAN0010111', 'receipt', '2026-02-21', 1200, '260101', 'Odběratel Test s.r.o.'));

        self::append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Přijaté faktury', self::LINK_FINAL, 'Služby', 2000, '518000', '321001', '2026-02-02')
            . self::entry('Přijaté faktury', self::LINK_FINAL, 'DPH', 420, '343011', '321001', '2026-02-02')
            . self::entry('Přijaté faktury', self::LINK_FINAL, 'Odpočet zálohy', 1210, '321001', '314001', '2026-02-02')
            . self::entry('Přijaté faktury', self::LINK_FINAL_MULTI, 'Energie', 3000, '518000', '321001', '2026-02-03')
            . self::entry('Přijaté faktury', self::LINK_FINAL_MULTI, 'DPH', 630, '343011', '321001', '2026-02-03')
            . self::entry('Přijaté faktury', self::LINK_FINAL_MULTI, 'Odpočet záloh', 1710, '321001', '314001', '2026-02-03')
            . self::entry('Přijaté faktury', self::LINK_FINAL_SPLIT[0], 'Nájem', 1000, '518000', '321001', '2026-02-04')
            . self::entry('Přijaté faktury', self::LINK_FINAL_SPLIT[0], 'DPH', 210, '343011', '321001', '2026-02-04')
            . self::entry('Přijaté faktury', self::LINK_FINAL_SPLIT[0], 'Odpočet zálohy', 400, '321001', '314001', '2026-02-04')
            . self::entry('Přijaté faktury', self::LINK_FINAL_SPLIT[1], 'Nájem', 1000, '518000', '321001', '2026-03-04')
            . self::entry('Přijaté faktury', self::LINK_FINAL_SPLIT[1], 'DPH', 210, '343011', '321001', '2026-03-04')
            . self::entry('Přijaté faktury', self::LINK_FINAL_SPLIT[1], 'Odpočet zálohy', 400, '321001', '314001', '2026-03-04')
            . self::entry('Přijaté faktury', self::FIFO_FINAL, 'Nájem', 2000, '518000', '321001', '2026-02-10')
            . self::entry('Přijaté faktury', self::FIFO_FINAL, 'DPH', 420, '343011', '321001', '2026-02-10')
            . self::entry('Přijaté faktury', self::FIFO_FINAL, 'Odečet zálohy', 700, '321001', '314001', '2026-02-10')
            . self::entry('Přijaté faktury', self::FX_PURCHASE, 'Licence', 1000, '518000', '321001', '2026-02-12')
            . self::entry('Přijaté faktury', self::FX_PURCHASE, 'DPH', 210, '343011', '321001', '2026-02-12')
            . self::entry('Vydané faktury', self::FX_ISSUED, 'Služby', 1000, '311001', '602000', '2026-02-12')
            . self::entry('Vydané faktury', self::FX_ISSUED, 'DPH', 210, '311001', '343021', '2026-02-12')
            . self::entry('Vydané faktury', self::OFFSET_INVOICE, 'Služby', 1000, '311001', '602000', '2026-02-14')
            . self::entry('Vydané faktury', self::OFFSET_INVOICE, 'DPH', 210, '311001', '343021', '2026-02-14')
            . self::entry('Vydané faktury', self::OFFSET_CREDIT_NOTE, 'Dobropis', -1000, '311001', '602000', '2026-02-20')
            . self::entry('Vydané faktury', self::OFFSET_CREDIT_NOTE, 'DPH', -210, '311001', '343021', '2026-02-20')
            . self::entry('Interní doklady', self::OFFSET_DOCUMENT, 'Zápočet faktury', 1210, '395000', '311001', '2026-02-25')
            . self::entry('Interní doklady', self::OFFSET_DOCUMENT, 'Zápočet dobropisu', 1210, '311001', '395000', '2026-02-25')
            . self::entry('Interní doklady', self::TAX_DOCUMENT_LINKED, 'DPH zálohy', 210, '343011', '314001', '2026-01-15')
            . self::entry('Interní doklady', self::TAX_DOCUMENT_BY_TEXT, 'DPH zálohy', 210, '343011', '314001', '2026-01-15')
            . self::entry('Interní doklady', self::TAX_DOCUMENT_WRONG_AMOUNT, 'DPH zálohy', 210, '343011', '314001', '2026-01-15')
            . self::entry('Banka', 'BAN0010105', 'Záloha', 1000, '314001', '221001', '2026-01-10')
            . self::entry('Banka', 'BAN0010106', 'Záloha', 500, '314001', '221001', '2026-01-10')
            . self::entry('Banka', 'BAN0010107', 'Záloha', 500, '314001', '221001', '2026-01-20')
            . self::entry('Banka', 'BAN0010108', 'Vrácení zálohy', 300, '221001', '314001', '2026-03-15')
            . self::entry('Banka', 'BAN0010112', 'Záloha', 400, '314001', '221001', '2026-01-10')
            . self::entry('Banka', 'BAN0010113', 'Vrácení zálohy', 400, '221001', '314001', '2026-03-16')
            . self::entry('Banka', 'BAN0010110', 'Úhrada ' . self::FX_PURCHASE, 1200, '321001', '221001', '2026-02-20')
            . self::entry('Banka', 'BAN0010110', 'Kurzový rozdíl', 10, '321001', '663000', '2026-02-20')
            . self::entry('Banka', 'BAN0010111', 'Úhrada ' . self::FX_ISSUED, 1200, '221001', '311001', '2026-02-21')
            . self::entry('Banka', 'BAN0010111', 'Kurzový rozdíl', 10, '563000', '311001', '2026-02-21'));
    }

    /** Poskytnuté zálohy minulého roku ({@see withPreviousYearAdvances()}), předpis bez DPH 1 000 + 500. */
    public const PREVIOUS_ADVANCES = ['25ZP0001', '25ZP0002'];
    public const PREVIOUS_ADVANCES_BASE = 1500.0;

    /**
     * Agenda z {@see write()} se dvěma poskytnutými zálohami minulého roku, které POHODA
     * převedla do agendy (uhrazené v prosinci 2025, bez DDKP v exportu): 25ZP0001 1 000 + 210
     * a 25ZP0002 500 + 105 (Dodavatel Test). Počáteční stav 314 je `$opening314` (proti 701,
     * otevírací zápis zůstává vyrovnaný přes 411).
     */
    public static function withPreviousYearAdvances(string $agendaDir, float $opening314): void
    {
        $advance = static fn (string $number, string $vs, string $date, float $base, float $vat): string =>
            '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>receivedAdvanceInvoice</inv:invoiceType><inv:number><typ:numberRequested>' . $number . '</typ:numberRequested></inv:number>'
            . '<inv:symVar>' . $vs . '</inv:symVar><inv:originalDocument>' . $vs . '</inv:originalDocument><inv:date>' . $date . '</inv:date><inv:dateTax>' . $date . '</inv:dateTax>'
            . '<inv:dateAccounting>' . $date . '</inv:dateAccounting><inv:dateDue>' . $date . '</inv:dateDue>'
            . '<inv:classificationVAT><typ:ids>PN</typ:ids></inv:classificationVAT><inv:text>Záloha ' . $number . '</inv:text>'
            . self::partner('inv', 'Dodavatel Test s.r.o.', self::VENDOR_ICO, 'CZ' . self::VENDOR_ICO)
            . '<inv:paymentType><typ:paymentType>draft</typ:paymentType></inv:paymentType>'
            . '<inv:liquidation><typ:amountHome>0</typ:amountHome><typ:date>' . date('Y-m-d', (int) strtotime($date . ' +5 days')) . '</typ:date></inv:liquidation></inv:invoiceHeader>'
            . self::summary('inv', $base, $vat) . '</lst:invoice>';
        self::append($agendaDir . '/02_uctova_osnova.xml', '</lst:listAccount>', '<lst:itemAccount id="314001" code="314001" name="Poskytnuté zálohy"/>');
        self::file($agendaDir . '/23_faktury_receivedAdvanceInvoice.xml', '<lst:listInvoice version="2.0" state="ok">'
            . $advance(self::PREVIOUS_ADVANCES[0], '2025901', '2025-11-10', 1000, 210)
            . $advance(self::PREVIOUS_ADVANCES[1], '2025902', '2025-12-01', 500, 105)
            . '</lst:listInvoice>');
        self::append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', $opening314, '314001', '701000', '2026-01-01')
            . self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', $opening314, '701000', '411000', '2026-01-01'));
    }

    /** Vydané zálohové listy z {@see withIssuedProformas()}. */
    public const PROFORMA_PREVIOUS = '125ZL0001';
    public const PROFORMA_DRAWN_UNPAID = '126ZL0001';
    public const PROFORMA_FINAL = '26FV0201';
    public const PROFORMA_HALER = '126ZL0002';
    public const PROFORMA_UNDERPAID = '126ZL0003';

    /**
     * Vydané zálohové listy bez zaúčtování (předkontace „Bez“), jak je POHODA přenáší:
     *  - 125ZL0001 (1 210, z minulého roku, neuhrazený): v počátečních stavech 311 není;
     *  - 126ZL0001 (605, neuhrazený), který konečná faktura 26FV0201 (500 + 105 DPH) odečetla
     *    položkou odpočtu ještě před platbou: zápis 324/311 nechá na 324 debet 605;
     *  - 126ZL0002 (1 000,01) zaplacený kulatou částkou, v POHODĚ nedoplatek 0,01;
     *  - 126ZL0003 (1 000,10) zaplacený 1 000, nedoplatek 0,10 je nad tolerancí.
     */
    public static function withIssuedProformas(string $agendaDir): void
    {
        $customer = self::partner('inv', 'Odběratel Test s.r.o.', self::CUSTOMER_ICO, 'CZ' . self::CUSTOMER_ICO);
        $proforma = static fn (string $number, string $date, float $amount, ?float $remaining = null): string =>
            '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>issuedProformaInvoice</inv:invoiceType><inv:number><typ:numberRequested>' . $number . '</typ:numberRequested></inv:number>'
            . '<inv:symVar>' . preg_replace('/\D/', '', $number) . '</inv:symVar><inv:date>' . $date . '</inv:date><inv:dateAccounting>' . $date . '</inv:dateAccounting>'
            . '<inv:dateDue>' . date('Y-m-d', (int) strtotime($date . ' +14 days')) . '</inv:dateDue>'
            . '<inv:accounting><typ:ids>Bez</typ:ids><typ:accountingType>withoutAccounting</typ:accountingType></inv:accounting>'
            . '<inv:text>Záloha ' . $number . '</inv:text>' . $customer
            . '<inv:paymentType><typ:paymentType>draft</typ:paymentType></inv:paymentType>'
            . '<inv:liquidation><typ:amountHome>' . ($remaining ?? $amount) . '</typ:amountHome>'
            . ($remaining !== null ? '<typ:date>' . date('Y-m-d', (int) strtotime($date . ' +3 days')) . '</typ:date>' : '') . '</inv:liquidation></inv:invoiceHeader>'
            . '<inv:invoiceSummary><inv:homeCurrency><typ:priceNone>' . $amount . '</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT rate="12">0</typ:priceLowVAT>'
            . '<typ:priceLowSum>0</typ:priceLowSum><typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT rate="21">0</typ:priceHighVAT><typ:priceHighSum>0</typ:priceHighSum>'
            . '<typ:round><typ:priceRound>0</typ:priceRound></typ:round></inv:homeCurrency></inv:invoiceSummary></lst:invoice>';
        self::file($agendaDir . '/16_faktury_issuedProformaInvoice.xml', '<lst:listInvoice version="2.0" state="ok">'
            . $proforma(self::PROFORMA_PREVIOUS, '2025-11-10', 1210)
            . $proforma(self::PROFORMA_DRAWN_UNPAID, '2026-02-01', 605)
            . $proforma(self::PROFORMA_HALER, '2026-03-02', 1000.01, 0.01)
            . $proforma(self::PROFORMA_UNDERPAID, '2026-03-02', 1000.10, 0.10)
            . '</lst:listInvoice>');
        self::append($agendaDir . '/02_uctova_osnova.xml', '</lst:listAccount>', '<lst:itemAccount id="324000" code="324000" name="Přijaté zálohy"/>');
        $final = '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>issuedInvoice</inv:invoiceType><inv:number><typ:numberRequested>' . self::PROFORMA_FINAL . '</typ:numberRequested></inv:number>'
            . '<inv:symVar>260201</inv:symVar><inv:date>2026-02-10</inv:date><inv:dateTax>2026-02-10</inv:dateTax><inv:dateAccounting>2026-02-10</inv:dateAccounting><inv:dateDue>2026-02-24</inv:dateDue>'
            . '<inv:classificationVAT><typ:ids>UD</typ:ids></inv:classificationVAT><inv:text>Vyúčtování</inv:text>' . $customer
            . '<inv:paymentType><typ:paymentType>draft</typ:paymentType></inv:paymentType><inv:liquidation><typ:amountHome>0</typ:amountHome></inv:liquidation></inv:invoiceHeader>'
            . '<inv:invoiceDetail><inv:invoiceItem><inv:text>Služby</inv:text><inv:quantity>1.0</inv:quantity><inv:rateVAT value="21">high</inv:rateVAT>'
            . '<inv:homeCurrency><typ:unitPrice>500</typ:unitPrice><typ:price>500</typ:price><typ:priceVAT>105</typ:priceVAT><typ:priceSum>605</typ:priceSum></inv:homeCurrency></inv:invoiceItem>'
            . '<inv:invoiceAdvancePaymentItem><inv:text>Odpočet zálohy</inv:text><inv:quantity>1.0</inv:quantity><inv:rateVAT value="0">none</inv:rateVAT>'
            . '<inv:homeCurrency><typ:unitPrice>-605</typ:unitPrice><typ:price>-605</typ:price><typ:priceVAT>0</typ:priceVAT><typ:priceSum>-605</typ:priceSum></inv:homeCurrency>'
            . '<inv:sourceDocument><typ:number>' . self::PROFORMA_DRAWN_UNPAID . '</typ:number></inv:sourceDocument></inv:invoiceAdvancePaymentItem></inv:invoiceDetail>'
            . self::summary('inv', 500, 105) . '</lst:invoice>';
        self::append($agendaDir . '/12_faktury_issuedInvoice.xml', '</lst:listInvoice>', $final);
        self::append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Vydané faktury', self::PROFORMA_FINAL, 'Služby', 500, '311001', '602000', '2026-02-10')
            . self::entry('Vydané faktury', self::PROFORMA_FINAL, 'DPH', 105, '311001', '343021', '2026-02-10')
            . self::entry('Vydané faktury', self::PROFORMA_FINAL, 'Vyúčtování přijaté zálohy', 605, '324000', '311001', '2026-02-10'));
    }

    /** Pohyby bez zápisu v deníku z {@see withBookedBankHistory()}, které návrh dostanou nebo nedostanou. */
    public const PROPOSAL_BY_ACCOUNT = 'BAN0020001';
    public const PROPOSAL_BY_NAME = 'BAN0020002';
    public const PROPOSAL_AT_THRESHOLD = 'BAN0020003';
    public const NO_PROPOSAL_INCONSISTENT = 'BAN0020004';
    public const NO_PROPOSAL_TOO_FEW = 'BAN0020005';
    public const NO_PROPOSAL_SALDO = 'BAN0020006';
    public const NO_PROPOSAL_OTHER_DIRECTION = 'BAN0020007';
    public const PROPOSAL_ACCOUNT = '3000000020';

    /**
     * Zaúčtované pohyby bez dokladu a k nim pohyb bez zápisu (předkontace „Nevím"): shoda podle
     * účtu, podle jména u platby bez účtu, přesně 9 z 10 shod, 3 ze 4 shod, jen dvě shody,
     * úhrady přes saldokonto a platba opačným směrem.
     */
    public static function withBookedBankHistory(string $dir): void
    {
        $bank = '';
        $journal = '';
        $number = 100;
        $booked = static function (int $times, string $md, string $d, string $partner, string $account, string $type = 'expense') use (&$bank, &$journal, &$number): void {
            for ($i = 0; $i < $times; $i++) {
                $doc = 'BAN0020' . ++$number;
                $date = sprintf('2026-%02d-%02d', 2 + $i % 9, 5 + $number % 20);
                $bank .= self::bank($doc, $type, $date, 100.0 + $i, '', $partner, $account);
                $journal .= self::entry('Banka', $doc, 'Platba', 100.0 + $i, $md, $d, $date);
            }
        };
        $booked(3, '518000', '221001', 'Nájem Test s.r.o.', self::PROPOSAL_ACCOUNT);
        $booked(3, '568000', '221001', 'Poštovné Test', '');
        $booked(9, '518000', '221001', 'Hranice Test s.r.o.', '7000000010');
        $booked(1, '568000', '221001', 'Hranice Test s.r.o.', '7000000010');
        $booked(3, '518000', '221001', 'Rozpor Test s.r.o.', '4000000009');
        $booked(1, '568000', '221001', 'Rozpor Test s.r.o.', '4000000009');
        $booked(2, '518000', '221001', 'Málo Test s.r.o.', '5000000011');
        $booked(3, '321001', '221001', 'Saldo Test s.r.o.', '6000000040');

        $bank .= self::bank(self::PROPOSAL_BY_ACCOUNT, 'expense', '2026-11-02', 1500, '', 'Nájem Test s.r.o.', self::PROPOSAL_ACCOUNT)
            . self::bank(self::PROPOSAL_BY_NAME, 'expense', '2026-11-03', 90, '', 'Poštovné Test')
            . self::bank(self::PROPOSAL_AT_THRESHOLD, 'expense', '2026-11-04', 110, '', 'Hranice Test s.r.o.', '7000000010')
            . self::bank(self::NO_PROPOSAL_INCONSISTENT, 'expense', '2026-11-05', 120, '', 'Rozpor Test s.r.o.', '4000000009')
            . self::bank(self::NO_PROPOSAL_TOO_FEW, 'expense', '2026-11-06', 130, '', 'Málo Test s.r.o.', '5000000011')
            . self::bank(self::NO_PROPOSAL_SALDO, 'expense', '2026-11-07', 140, '', 'Saldo Test s.r.o.', '6000000040')
            . self::bank(self::NO_PROPOSAL_OTHER_DIRECTION, 'receipt', '2026-11-08', 150, '', 'Nájem Test s.r.o.', self::PROPOSAL_ACCOUNT);
        self::append($dir . '/29_banka.xml', '</lst:listBank>', $bank);
        self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>', $journal);
    }

    /** Ostatní závazek v přiznání DPH přečíslovaný po zaúčtování ({@see withRenumberedCommitments()}). */
    public const RENUMBERED_VAT_COMMITMENT = '26OZR0033';
    /** Ostatní závazek mimo přiznání přečíslovaný po zaúčtování ({@see withRenumberedCommitments()}). */
    public const RENUMBERED_COMMITMENT = '26OZR0040';
    /** Přečíslovaný ostatní závazek s DPH zaúčtovaný dva dny po vystavení ({@see withRenumberedCommitments()}). */
    public const RENUMBERED_BOOKED_LATER = '26OZR0050';

    /**
     * Doplní agendu z {@see withOtherItems()} o ostatní závazky, které POHODA zaúčtovala pod
     * číslem z doby před prodloužením číselné řady (deník `26OZR033`, doklad `26OZR0033`):
     *   - nákup s DPH (členění PD) 800 + 168 Kč, zápis 518/325 a 343/325,
     *   - nájem mimo přiznání (PN) 500 Kč, zápis 518/325,
     *   - nářadí s DPH 1 000 + 210 Kč vystavené 10. 3., zaúčtované (a v deníku) 12. 3.
     */
    public static function withRenumberedCommitments(string $dir): void
    {
        $doc = static fn (string $number, string $date, string $vat, float $none, float $base, float $tax, string $text, ?string $accounting = null): string =>
            '<lst:invoice version="2.0"><inv:invoiceHeader>'
            . '<inv:number><typ:numberRequested>' . $number . '</typ:numberRequested></inv:number>'
            . '<inv:date>' . $date . '</inv:date><inv:dateTax>' . $date . '</inv:dateTax><inv:dateAccounting>' . ($accounting ?? $date) . '</inv:dateAccounting>'
            . '<inv:dateDue>2026-04-01</inv:dateDue><inv:text>' . $text . '</inv:text>'
            . '<inv:classificationVAT><typ:ids>' . $vat . '</typ:ids></inv:classificationVAT>'
            . self::partner('inv', 'Dodavatel Test s.r.o.', self::VENDOR_ICO, 'CZ' . self::VENDOR_ICO)
            . '<inv:liquidation><typ:amountHome>' . ($none + $base + $tax) . '</typ:amountHome></inv:liquidation>'
            . '</inv:invoiceHeader><inv:invoiceSummary><inv:homeCurrency>'
            . '<typ:priceNone>' . $none . '</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT rate="12">0</typ:priceLowVAT>'
            . '<typ:priceHigh>' . $base . '</typ:priceHigh><typ:priceHighVAT rate="21">' . $tax . '</typ:priceHighVAT>'
            . '<typ:priceHighSum>' . ($base + $tax) . '</typ:priceHighSum></inv:homeCurrency></inv:invoiceSummary></lst:invoice>';
        self::append($dir . '/26_faktury_commitment.xml', '</lst:listInvoice>',
            $doc(self::RENUMBERED_VAT_COMMITMENT, '2026-03-05', 'PD', 0, 800, 168, 'Stavební materiál')
            . $doc(self::RENUMBERED_COMMITMENT, '2026-03-06', 'PN', 500, 0, 0, 'Nájem garáže')
            . $doc(self::RENUMBERED_BOOKED_LATER, '2026-03-10', 'PD', 0, 1000, 210, 'Nářadí', '2026-03-12'));
        self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Ostatní závazky', '26OZR033', 'Stavební materiál', 800, '518000', '325000', '2026-03-05')
            . self::entry('Ostatní závazky', '26OZR033', 'DPH', 168, '343011', '325000', '2026-03-05')
            . self::entry('Ostatní závazky', '26OZR040', 'Nájem garáže', 500, '518000', '325000', '2026-03-06')
            . self::entry('Ostatní závazky', '26OZR050', 'Nářadí', 1000, '518000', '325000', '2026-03-12')
            . self::entry('Ostatní závazky', '26OZR050', 'DPH', 210, '343011', '325000', '2026-03-12'));
    }

    /** Ostatní závazek s členěním do přiznání, ale bez daně ({@see withZeroVatClassifiedCommitment()}). */
    public const ZERO_VAT_CLASSIFIED_COMMITMENT = '26OZK0001';

    /**
     * Ostatní závazek 700 Kč s členěním PD (tuzemský odpočet) bez daně a bez zápisu v deníku
     * (předkontace „bez"): převod ho podle členění bere jako přijatou fakturu.
     */
    public static function withZeroVatClassifiedCommitment(string $dir): void
    {
        self::append($dir . '/26_faktury_commitment.xml', '</lst:listInvoice>',
            '<lst:invoice version="2.0"><inv:invoiceHeader>'
            . '<inv:number><typ:numberRequested>' . self::ZERO_VAT_CLASSIFIED_COMMITMENT . '</typ:numberRequested></inv:number>'
            . '<inv:date>2026-03-15</inv:date><inv:dateTax>2026-03-15</inv:dateTax><inv:dateAccounting>2026-03-15</inv:dateAccounting>'
            . '<inv:dateDue>2026-04-15</inv:dateDue><inv:text>Pronájem vozidla</inv:text>'
            . '<inv:classificationVAT><typ:ids>PD</typ:ids></inv:classificationVAT>'
            . '<inv:partnerIdentity><typ:address><typ:company>Pronajímatel Test s.r.o.</typ:company></typ:address></inv:partnerIdentity>'
            . '<inv:liquidation><typ:amountHome>700</typ:amountHome></inv:liquidation>'
            . '</inv:invoiceHeader><inv:invoiceSummary><inv:homeCurrency>'
            . '<typ:priceNone>700</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT>0</typ:priceLowVAT>'
            . '<typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT>0</typ:priceHighVAT></inv:homeCurrency></inv:invoiceSummary></lst:invoice>');
    }

    /**
     * Počáteční stavy k {@see withPayrollItems()} a {@see withPurchasePaidEarlier()}: daň ze mzdy
     * {@see PAYROLL_OPENING_TAX} 1 500 Kč na 342 a zbytek faktury {@see PURCHASE_PAID_EARLIER}
     * 400 Kč na 321.
     */
    public static function withPayrollOpeningBalances(string $dir): void
    {
        self::append($dir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', 1500, '701000', '342000', '2026-01-01')
            . self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', 400, '701000', '321001', '2026-01-01')
            . self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', 1900, '411000', '701000', '2026-01-01'));
    }

    /** Vydaná faktura za službu do EU v členění „nezapočítat do koeficientu" ({@see withEuServiceOutsideCoefficient()}). */
    public const EU_SERVICE_OUTSIDE_COEFFICIENT = '26FV0301';
    public const EU_CUSTOMER_VAT_ID = 'SK2020000001';

    /**
     * Standardní členění POHODY `UKSregEU` „Poskytnutí služeb do jiného členského státu EU -
     * nezapočítat do koeficientu" (ř. 21, 51) a vydaná faktura 26FV0301 na 2 000 Kč bez daně
     * slovenskému plátci se zápisem 311/602 v deníku.
     */
    public static function withEuServiceOutsideCoefficient(string $agendaDir): void
    {
        self::append($agendaDir . '/06_cleneni_dph.xml', '</lst:listClassificationVAT>',
            '<lst:classificationVAT version="2.0"><vat:classificationVATHeader><vat:code>UKSregEU</vat:code>'
            . '<vat:name>Poskytnutí služeb do jiného členského státu EU - nezapočítat do koeficientu</vat:name>'
            . '<vat:lineInVATReturn>21, 51</vat:lineInVATReturn><vat:sectionInVATLedgerStatement>Nezahrnovat</vat:sectionInVATLedgerStatement></vat:classificationVATHeader></lst:classificationVAT>');
        $partner = '<inv:partnerIdentity><typ:address><typ:company>Slovenské služby Test s.r.o.</typ:company><typ:city>Bratislava</typ:city><typ:street>Testovacia 2</typ:street>'
            . '<typ:zip>81102</typ:zip><typ:country><typ:ids>SK</typ:ids></typ:country><typ:dic>' . self::EU_CUSTOMER_VAT_ID . '</typ:dic></typ:address></inv:partnerIdentity>';
        $invoice = (string) preg_replace('~<inv:partnerIdentity>.*?</inv:partnerIdentity>~s', $partner,
            str_replace('<typ:ids>UD</typ:ids>', '<typ:ids>UKSregEU</typ:ids>', self::invoice('issuedInvoice', self::EU_SERVICE_OUTSIDE_COEFFICIENT, '260301', '2026-02-12', 2000, 0)));
        self::append($agendaDir . '/12_faktury_issuedInvoice.xml', '</lst:listInvoice>', $invoice);
        self::append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Vydané faktury', self::EU_SERVICE_OUTSIDE_COEFFICIENT, 'Konzultace', 2000, '311001', '602000', '2026-02-12'));
    }

    /** Nulové doklady bez zápisu v deníku ({@see withZeroDocuments()}). */
    public const ZERO_PURCHASE = '26PF0300';
    public const ZERO_COMMITMENT = '26OZ0300';

    /**
     * Opravený „omyl", jak ho nechá POHODA: přijatá faktura 26PF0300 s nulovou částkou
     * (členění PD, bez položek) a ostatní závazek 26OZ0300 „Mzdy 2026/03" na 0 Kč, oba bez
     * zápisu v deníku.
     */
    public static function withZeroDocuments(string $agendaDir): void
    {
        self::append($agendaDir . '/20_faktury_receivedInvoice.xml', '</lst:listInvoice>',
            str_replace('<inv:text>Služby</inv:text>', '<inv:text>-omyl zálohová faktura</inv:text>',
                self::invoice('receivedInvoice', self::ZERO_PURCHASE, '2026300', '2026-03-05', 0, 0)));
        $item = '<lst:invoice version="2.0"><inv:invoiceHeader>'
            . '<inv:number><typ:numberRequested>' . self::ZERO_COMMITMENT . '</typ:numberRequested></inv:number>'
            . '<inv:date>2026-03-31</inv:date><inv:dateAccounting>2026-03-31</inv:dateAccounting><inv:dateDue>2026-04-15</inv:dateDue>'
            . '<inv:text>Mzdy 2026/03</inv:text><inv:classificationVAT><typ:ids>PN</typ:ids></inv:classificationVAT>'
            . '<inv:liquidation><typ:amountHome>0</typ:amountHome></inv:liquidation>'
            . '</inv:invoiceHeader><inv:invoiceSummary><inv:homeCurrency>'
            . '<typ:priceNone>0</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT>0</typ:priceLowVAT>'
            . '<typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT>0</typ:priceHighVAT></inv:homeCurrency></inv:invoiceSummary></lst:invoice>';
        $items = $agendaDir . '/26_faktury_commitment.xml';
        if (is_file($items)) {
            self::append($items, '</lst:listInvoice>', $item);
        } else {
            self::file($items, '<lst:listInvoice version="2.0" state="ok">' . $item . '</lst:listInvoice>');
        }
    }

    /** Počáteční stav pokladny bez protistrany ({@see withIncompleteOpening()}). */
    public const INCOMPLETE_OPENING = 5000.0;

    /**
     * Neúplné počáteční stavy: pokladna 211000 má počáteční stav 5 000 Kč proti 701, vlastní
     * kapitál ani závazek k němu ve zdroji není, 701 zůstane se zůstatkem na straně Dal.
     */
    public static function withIncompleteOpening(string $agendaDir): void
    {
        self::append($agendaDir . '/02_uctova_osnova.xml', '</lst:listAccount>', '<lst:itemAccount id="211000" code="211000" name="Pokladna"/>');
        self::append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', self::INCOMPLETE_OPENING, '211000', '701000', '2026-01-01'));
    }

    /** Výdaj z banky bez zápisu v deníku ({@see withBankMovementWithoutEntry()}). */
    public const BANK_WITHOUT_ENTRY = 'BAN0010099';

    /** Výdaj 300 Kč s předkontací „Nevím": ve výpisu je, v deníku na 221001 chybí. */
    public static function withBankMovementWithoutEntry(string $agendaDir): void
    {
        self::append($agendaDir . '/29_banka.xml', '</lst:listBank>', self::bank(self::BANK_WITHOUT_ENTRY, 'expense', '2026-01-25', 300, '', 'Neznámý příjemce'));
    }

    /**
     * Uzávěrka bankovní analytiky na konečný účet rozvažný ke dni posledního výpisu: příjem
     * 100 Kč na BAN 31. 1. (zápis 221001/602000) a zápis „ZAV" 702000/221001 na 5 000 Kč
     * téhož dne. POHODA uzávěrku vede jako běžný doklad agendy, převod ji pozná podle účtu 702
     * a nepřevezme.
     */
    public static function withYearEndClosingOfBankAnalytic(string $agendaDir): void
    {
        self::append($agendaDir . '/29_banka.xml', '</lst:listBank>', self::bank('BAN0010098', 'receipt', '2026-01-31', 100, '', 'Odběratel Test s.r.o.'));
        self::append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Banka', 'BAN0010098', 'Příjem', 100, '221001', '602000', '2026-01-31')
            . self::entry('Agenda POHODA č. 68', 'ZAV', 'Převod 221001 -> 702000', 5000, '702000', '221001', '2026-01-31'));
    }

    public const SHARED_ANALYTIC_ACCOUNT = 'BAN2';

    /**
     * Druhý korunový bankovní účet BAN2 se stejnou analytikou 221001 jako BAN a příjem
     * 500 Kč na něm (zápis 221001/602000).
     */
    public static function withSharedAnalyticAccount(string $agendaDir): void
    {
        self::append($agendaDir . '/31_bankovni_ucty.xml', '</lst:listBankAccount>',
            '<lst:bankAccount version="2.0"><bka:bankAccountHeader><bka:ids>' . self::SHARED_ANALYTIC_ACCOUNT . '</bka:ids>'
            . '<bka:numberAccount>2606000004</bka:numberAccount><bka:codeBank>' . self::BANK_CODE . '</bka:codeBank><bka:nameBank>Testovací banka</bka:nameBank>'
            . '<bka:analyticAccount><typ:ids>221001</typ:ids></bka:analyticAccount></bka:bankAccountHeader></lst:bankAccount>');
        self::append($agendaDir . '/29_banka.xml', '</lst:listBank>',
            str_replace('<typ:ids>BAN</typ:ids>', '<typ:ids>' . self::SHARED_ANALYTIC_ACCOUNT . '</typ:ids>', self::bank('BAN0020099', 'receipt', '2026-02-02', 500, '', 'Odběratel Test s.r.o.')));
        self::append($agendaDir . '/01_ucetni_denik.xml', '</lst:accountancy>',
            self::entry('Banka', 'BAN0020099', 'Příjem', 500, '221001', '602000', '2026-02-02'));
    }

    /**
     * Účet v EUR z {@see withEurBankAccount()} bez dokladu počátečního stavu v měně: počáteční
     * stav analytiky je jen 242,45 Kč (10 EUR kurzem 24,245 k 31. 12.) a v lednu z účtu odejde
     * 100 EUR (2 420 Kč, výpis 000). Výpis skončí záporně.
     */
    public static function withEurAccountOpeningFromLedger(string $agendaDir): void
    {
        self::withEurBankAccount($agendaDir);
        $bank = $agendaDir . '/29_banka.xml';
        $content = (string) file_get_contents($bank);
        $content = (string) preg_replace('~<lst:bank version="2\.0"><bnk:bankHeader><bnk:bankType>receipt</bnk:bankType><bnk:account><typ:ids>' . self::EUR_ACCOUNT
            . '</typ:ids></bnk:account><bnk:symVar></bnk:symVar><bnk:dateStatement>2026-01-01</bnk:dateStatement>.*?</lst:bank>~s', '', $content, 1, $removed);
        if ($removed !== 1) {
            throw new \LogicException('Doklad počátečního stavu účtu v EUR v exportu chybí.');
        }
        file_put_contents($bank, $content);
        $journal = $agendaDir . '/01_ucetni_denik.xml';
        file_put_contents($journal, str_replace('<typ:priceSum>24245</typ:priceSum>', '<typ:priceSum>242.45</typ:priceSum>', (string) file_get_contents($journal)));
        self::append($bank, '</lst:listBank>',
            '<lst:bank version="2.0"><bnk:bankHeader><bnk:id>' . abs(crc32('BANE0000')) . '</bnk:id><bnk:bankType>expense</bnk:bankType><bnk:account><typ:ids>' . self::EUR_ACCOUNT . '</typ:ids></bnk:account>'
            . '<bnk:number>BANE0000</bnk:number><bnk:statementNumber><bnk:statementNumber>000</bnk:statementNumber></bnk:statementNumber>'
            . '<bnk:symVar></bnk:symVar><bnk:dateStatement>2026-01-20</bnk:dateStatement><bnk:datePayment>2026-01-20</bnk:datePayment>'
            . '<bnk:text>Platba dodavateli</bnk:text><bnk:partnerIdentity><typ:address><typ:company>Dodavatel Test s.r.o.</typ:company></typ:address></bnk:partnerIdentity></bnk:bankHeader>'
            . '<bnk:bankSummary><bnk:homeCurrency><typ:priceNone>2420</typ:priceNone><typ:priceLowSum>0</typ:priceLowSum><typ:priceHighSum>0</typ:priceHighSum>'
            . '<typ:round><typ:priceRound>0</typ:priceRound></typ:round></bnk:homeCurrency>'
            . '<bnk:foreignCurrency><typ:currency><typ:ids>EUR</typ:ids></typ:currency><typ:rate>24.2</typ:rate><typ:amount>1</typ:amount>'
            . '<typ:priceSum>100</typ:priceSum></bnk:foreignCurrency></bnk:bankSummary></lst:bank>');
        self::append($journal, '</lst:accountancy>', self::entry('Banka', 'BANE0000', 'Platba dodavateli', 2420, '518000', self::EUR_ANALYTIC, '2026-01-20'));
    }

    private static function append(string $file, string $closing, string $xml): void
    {
        $content = (string) file_get_contents($file);
        file_put_contents($file, str_replace($closing, (string) iconv('UTF-8', 'Windows-1250', $xml) . $closing, $content));
    }

    /** ZIP exportu tak, jak ho zabalí nástroj (kořen s přehledem jednotek a složka agendy). */
    public static function writeZip(string $zipPath, string $workDir): void
    {
        self::write($workDir);
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFile($workDir . '/00_ucetni_jednotky.xml', '00_ucetni_jednotky.xml');
        foreach (glob($workDir . '/' . self::ICO . '_' . self::YEAR . '/*.xml') ?: [] as $file) {
            $zip->addFile($file, self::ICO . '_' . self::YEAR . '/' . basename($file));
        }
        $zip->addFromString('souhrn.txt', 'Export z POHODY');
        $zip->close();
    }

    /** Tabulky `90_majetek.xml` pro karty `$withAssetMovements` ({@see write()}). */
    private static function assetMovementCards(): string
    {
        $xml = '<IM><ID>2</ID><Cislo>' . self::IMPROVED_ASSET . '</Cislo><SText>Testovací linka</SText><RelTpIM>1</RelTpIM><RelSkOdp>2</RelSkOdp><RelTpOdp>1</RelTpOdp>'
            . '<Datum>2023-01-05</Datum><DatZar>2023-01-10</DatZar><Kc>264000</Kc><KcDanova>264000</KcDanova><KcOdeps>52800</KcOdeps><KcZust>85800</KcZust><KcZustUcetni>60000</KcZustUcetni></IM>'
            . '<IM><ID>3</ID><Cislo>' . self::UNKNOWN_MOVEMENT_ASSET . '</Cislo><SText>Testovací vozík</SText><RelTpIM>1</RelTpIM><RelSkOdp>1</RelSkOdp><RelTpOdp>1</RelTpOdp>'
            . '<Datum>2024-02-01</Datum><DatZar>2024-02-01</DatZar><Kc>50000</Kc><KcDanova>50000</KcDanova><KcOdeps>20000</KcOdeps><KcZust>0</KcZust><KcZustUcetni>50000</KcZustUcetni></IM>';
        $id = 200;
        foreach ([[2, 2023, 19800, 1], [2, 2024, 52800, 1], [2, 2025, 52800, 1], [2, 2026, 52800, 0], [2, 2027, 52800, 0], [2, 2028, 33000, 0],
            [3, 2024, 10000, 1], [3, 2025, 20000, 1], [3, 2026, 20000, 0]] as [$card, $year, $amount, $closed]) {
            $xml .= sprintf('<IModpis><ID>%d</ID><RefAg>%d</RefAg><Rok>%d</Rok><RelUzavreno>%d</RelUzavreno><KcOdpis>%d</KcOdpis></IModpis>', ++$id, $card, $year, $closed, $amount);
        }
        // Samostatný účetní plán linky: od zařazení 3 000 Kč, po zhodnocení zbývající cena do konce plánu.
        for ($i = 0; $i < 60; $i++) {
            $xml .= sprintf('<IMuodpis><ID>%d</ID><RefAg>2</RefAg><Mesic>%04d-%02d-01</Mesic><KcOdpis>%d</KcOdpis></IMuodpis>', 300 + $i, 2023 + intdiv($i, 12), $i % 12 + 1, $i < 18 ? 3000 : 5000);
        }
        for ($i = 0; $i < 25; $i++) {
            $xml .= sprintf('<IModpisM><ID>%d</ID><RefAg>3</RefAg><Mesic>%04d-%02d-01</Mesic><KcOdpis>2000</KcOdpis></IModpisM>', 400 + $i, 2024 + intdiv($i + 1, 12), ($i + 1) % 12 + 1);
        }
        foreach ([[2, 1, '2023-01-05', 180000, ''], [2, 2, '2023-01-10', 180000, ''], [2, 3, '2024-06-15', 84000, 'Přístavba linky'], [2, 7, '2025-12-31', 52800, ''],
            [2, 8, '2025-12-31', 60000, ''], [3, 2, '2024-02-01', 50000, ''], [3, 16, '2025-05-01', 5000, '']] as [$card, $kind, $date, $amount, $note]) {
            $xml .= sprintf('<IMpohyb><ID>%d</ID><RefAg>%d</RefAg><RelTpPoh>%d</RelTpPoh><Datum>%s</Datum><Kc>%d</Kc>%s</IMpohyb>', ++$id, $card, $kind, $date, $amount, $note === '' ? '' : '<Pozn>' . $note . '</Pozn>');
        }
        return $xml;
    }

    /** @return array<string,string> soubor => obsah listu */
    private static function files(bool $withAssets = false, bool $withOss = false, bool $withAdvanceDeduction = false, ?string $laterPayment = null, bool $unbooked = false, string $ossRateForm = self::OSS_RATE_VALUE, ?OssVariant $oss = null, bool $withAssetMovements = false): array
    {
        $oss ??= new OssVariant();
        $journal = self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', 100000, '221001', '701000', '2026-01-01')
            . self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', 100000, '701000', '411000', '2026-01-01')
            . self::entry('Vydané faktury', '26FV0001', 'Služby', 1000, '311001', '602000', '2026-01-10')
            . self::entry('Vydané faktury', '26FV0001', 'DPH', 210, '311001', '343021', '2026-01-10')
            . self::entry('Přijaté faktury', '26PF0001', 'Materiál', 500, '518000', '321001', '2026-01-12')
            . self::entry('Přijaté faktury', '26PF0001', 'DPH', 105, '343011', '321001', '2026-01-12')
            . self::entry('Banka', 'BAN0010001', 'Úhrada 26FV0001', 1210, '221001', '311001', '2026-01-15')
            . self::entry('Banka', 'BAN0010002', 'Úhrada 26PF0001', 605, '321001', '221001', '2026-01-20')
            . self::entry('Banka', 'BAN0010003', 'Poplatek za vedení účtu', 50, '568000', '221001', '2026-01-31');
        if ($withAssets) {
            $journal .= self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', 120000, '022001', '701000', '2026-01-01')
                . self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', 60000, '701000', '082001', '2026-01-01')
                . self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', 60000, '701000', '411000', '2026-01-01');
            foreach (['2026-01-31', '2026-02-28', '2026-03-31'] as $date) {
                $journal .= self::entry('Dlouhodobý majetek', self::ASSET_NUMBER, 'Odpis - Testovací stroj', 5000, '551000', '082001', $date);
            }
            $journal .= self::entry('Přijaté faktury', '26PF0002', 'Nářadí', 1200, '518000', '321001', '2026-02-05')
                . self::entry('Přijaté faktury', '26PF0002', 'DPH', 252, '343011', '321001', '2026-02-05');
        }
        if ($withAssetMovements) {
            // Linka 264 000 + vozík 50 000 na jednom účtu, oprávky ke konci 2025 144 000 + 46 000.
            $journal .= self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', 314000, '022002', '701000', '2026-01-01')
                . self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', 190000, '701000', '082002', '2026-01-01')
                . self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', 124000, '701000', '411000', '2026-01-01');
            foreach (['2026-01-31', '2026-02-28', '2026-03-31'] as $date) {
                $journal .= self::entry('Dlouhodobý majetek', self::IMPROVED_ASSET, 'Odpis - Testovací linka', 5000, '551000', '082002', $date);
            }
        }
        // Doklad minulého období nemá zápis v deníku agendy, jeho zůstatek nese počáteční stav.
        if ($withOss && $oss->date < self::YEAR . '-01-01') {
            $journal .= self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', 1230, '311001', '701000', self::YEAR . '-01-01')
                . self::entry('Počáteční stavy účtů', 'ZAV', 'Počáteční stav účtu', 1230, '701000', '411000', self::YEAR . '-01-01');
        } elseif ($withOss) {
            $journal .= self::entry('Vydané faktury', '26FV0002', 'Zboží na dálku SK', 1000, '311001', '604000', '2026-02-10')
                . self::entry('Vydané faktury', '26FV0002', 'DPH OSS', 230, '311001', '343090', '2026-02-10');
        }
        $settled = $laterPayment === self::LATER_SETTLED;
        if ($laterPayment !== null) {
            $journal .= self::entry('Přijaté faktury', self::LATER_PAID_DOCUMENT, 'Servis', 600, '518000', '321001', '2026-01-25')
                . self::entry('Přijaté faktury', self::LATER_PAID_DOCUMENT, 'DPH', 126, '343011', '321001', '2026-01-25');
            if ($settled) {
                $journal .= self::entry('Banka', self::LATER_PAID_BANK, 'Úhrada ' . self::LATER_PAID_DOCUMENT, 726, '321001', '221001', '2026-01-28');
            }
        }
        if ($unbooked) {
            $next = self::NEXT_YEAR;
            $journal .= self::entry('Vydané faktury', self::UNBOOKED_ISSUED, 'Služby', 1500, '311001', '602000', '2026-11-20')
                . self::entry('Vydané faktury', self::UNBOOKED_ISSUED, 'DPH', 315, '311001', '343021', '2026-11-20');
            foreach ([[self::AMBIGUOUS_PURCHASES[0], 300, '2026-03-01'], [self::AMBIGUOUS_PURCHASES[1], 300, '2026-03-02'],
                [self::ACCOUNT_PURCHASE, 200, '2026-04-01'], [self::PARSYM_PURCHASE, 400, '2026-05-01'], [self::CARD_PURCHASE, 100, '2026-05-20']] as [$number, $base, $date]) {
                $journal .= self::entry('Přijaté faktury', $number, 'Služby', $base, '518000', '321001', $date)
                    . self::entry('Přijaté faktury', $number, 'DPH', $base * 0.21, '343011', '321001', $date);
            }
            // Doklady následujícího roku, které agenda vede a POHODA je i zaúčtovala.
            $journal .= self::entry('Vydané faktury', self::NEXT_YEAR_ISSUED, 'Služby', 1000, '311001', '602000', $next . '-01-10')
                . self::entry('Vydané faktury', self::NEXT_YEAR_ISSUED, 'DPH', 210, '311001', '343021', $next . '-01-10')
                . self::entry('Banka', 'BAN0010016', 'Úhrada ' . self::NEXT_YEAR_ISSUED, 1210, '221001', '311001', $next . '-01-20');
        }
        if ($withAdvanceDeduction) {
            $journal .= self::entry('Vydané faktury', self::ADVANCE_DOCUMENT, 'Služby', 1000, '311001', '602000', '2026-03-02')
                . self::entry('Vydané faktury', self::ADVANCE_DOCUMENT, 'DPH', 210, '311001', '343021', '2026-03-02')
                . self::entry('Vydané faktury', self::ADVANCE_DOCUMENT, 'Tržby z prodeje služeb', 1210, '311001', '602000', '2026-03-02');
        }

        $accounts = '';
        if ($withOss) {
            foreach (['604000' => 'Tržby za zboží', '343090' => 'DPH OSS'] as $code => $name) {
                $accounts .= '<lst:itemAccount id="' . $code . '" code="' . $code . '" name="' . $name . '"/>';
            }
        }
        if ($withAssets) {
            foreach (['022001' => 'Stroje', '042000' => 'Pořízení majetku', '082001' => 'Oprávky ke strojům', '551000' => 'Odpisy'] as $code => $name) {
                $accounts .= '<lst:itemAccount id="' . $code . '" code="' . $code . '" name="' . $name . '"/>';
            }
        }
        if ($withAssetMovements) {
            foreach (['022002' => 'Výrobní linky', '082002' => 'Oprávky k výrobním linkám'] as $code => $name) {
                $accounts .= '<lst:itemAccount id="' . $code . '" code="' . $code . '" name="' . $name . '"/>';
            }
        }
        foreach (['221001' => 'Bankovní účet', '311001' => 'Odběratelé', '321001' => 'Dodavatelé', '343011' => 'DPH vstup', '343021' => 'DPH výstup',
            '411000' => 'Základní kapitál', '518000' => 'Ostatní služby', '568000' => 'Ostatní finanční náklady', '602000' => 'Tržby z prodeje služeb',
            '701000' => 'Počáteční účet rozvažný'] as $code => $name) {
            $accounts .= '<lst:itemAccount id="' . $code . '" code="' . $code . '" name="' . $name . '"/>';
        }

        $classes = '';
        foreach ([['UD', 'Tuzemské plnění', '1, 2', 'A.4., A.5.'], ['UDA5', 'Tuzemské plnění pod limit', '1, 2', 'A.5.'], ['PD', 'Tuzemské plnění', '40, 41', 'B.2., B.3.'],
            ['UN', 'Nezahrnovat do přiznání DPH', '---', 'Nezahrnovat'], ['PN', 'Nezahrnovat do přiznání DPH', '---', 'Nezahrnovat'],
            ['PDslRegEU', 'Služba z EU', '43, 44', 'Nezahrnovat'], ['DDslRegEU', 'Přijetí služby z EU', '5, 6', 'A.2.']] as [$code, $name, $lines, $section]) {
            $classes .= '<lst:classificationVAT version="2.0"><vat:classificationVATHeader><vat:code>' . $code . '</vat:code><vat:name>' . $name . '</vat:name>'
                . '<vat:lineInVATReturn>' . $lines . '</vat:lineInVATReturn><vat:sectionInVATLedgerStatement>' . $section . '</vat:sectionInVATLedgerStatement></vat:classificationVATHeader></lst:classificationVAT>';
        }

        $issued = '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>issuedInvoice</inv:invoiceType><inv:number><typ:numberRequested>26FV0001</typ:numberRequested></inv:number>'
            . '<inv:symVar>260001</inv:symVar><inv:date>2026-01-10</inv:date><inv:dateTax>2026-01-10</inv:dateTax><inv:dateAccounting>2026-01-10</inv:dateAccounting><inv:dateDue>2026-01-24</inv:dateDue>'
            . '<inv:classificationVAT><typ:ids>UD</typ:ids></inv:classificationVAT><inv:text>Fakturujeme Vám služby</inv:text>'
            . self::partner('inv', 'Odběratel Test s.r.o.', self::CUSTOMER_ICO, 'CZ' . self::CUSTOMER_ICO)
            . '<inv:paymentType><typ:paymentType>draft</typ:paymentType></inv:paymentType><inv:liquidation><typ:date>2026-01-15</typ:date></inv:liquidation></inv:invoiceHeader>'
            . '<inv:invoiceDetail><inv:invoiceItem><inv:text>Služby</inv:text><inv:quantity>2.0</inv:quantity><inv:rateVAT value="21">high</inv:rateVAT>'
            . '<inv:homeCurrency><typ:unitPrice>500</typ:unitPrice><typ:price>1000</typ:price><typ:priceVAT>210</typ:priceVAT><typ:priceSum>1210</typ:priceSum></inv:homeCurrency></inv:invoiceItem></inv:invoiceDetail>'
            . self::summary('inv', 1000, 210)
            . '<inv:liquidations><typ:liquidation><typ:id>1</typ:id><typ:date>2026-01-15</typ:date><typ:sourceAgenda>bank</typ:sourceAgenda><typ:sourceDocument><typ:number>BAN0010001</typ:number></typ:sourceDocument><typ:amount>1210</typ:amount></typ:liquidation></inv:liquidations></lst:invoice>';

        // Neuhrazená faktura z minulého roku, kterou POHODA přenesla do agendy: v deníku roku
        // zápis nemá, zůstatek je v počátečních stavech.
        $issued .= '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>issuedInvoice</inv:invoiceType><inv:number><typ:numberRequested>25FV0099</typ:numberRequested></inv:number>'
            . '<inv:symVar>250099</inv:symVar><inv:date>2025-12-20</inv:date><inv:dateTax>2025-12-20</inv:dateTax><inv:dateAccounting>2025-12-20</inv:dateAccounting><inv:dateDue>2026-01-03</inv:dateDue>'
            . '<inv:classificationVAT><typ:ids>UN</typ:ids></inv:classificationVAT><inv:text>Služby z minulého roku</inv:text>'
            . self::partner('inv', 'Odběratel Test s.r.o.', self::CUSTOMER_ICO, 'CZ' . self::CUSTOMER_ICO)
            . ($settled
                ? '<inv:liquidation><typ:amountHome>0</typ:amountHome><typ:date>2026-01-05</typ:date></inv:liquidation></inv:invoiceHeader>'
                : '<inv:liquidation><typ:amountHome>500</typ:amountHome></inv:liquidation></inv:invoiceHeader>')
            . '<inv:invoiceSummary><inv:homeCurrency><typ:priceNone>500</typ:priceNone><typ:priceHigh>0</typ:priceHigh><typ:priceHighVAT rate="21">0</typ:priceHighVAT>'
            . '<typ:round><typ:priceRound>0</typ:priceRound></typ:round></inv:homeCurrency></inv:invoiceSummary></lst:invoice>';

        // Prodej zboží na dálku koncovému zákazníkovi na Slovensko: vlastní členění mimo
        // české přiznání, sazba státu spotřeby, odběratel bez IČ a DIČ, doklad v EUR.
        // Přesně takhle se OSS v POHODĚ vede.
        if ($withOss) {
            $percent = $ossRateForm !== self::OSS_RATE_VALUE;
            $issued .= '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>issuedInvoice</inv:invoiceType><inv:number><typ:numberRequested>' . self::OSS_DOCUMENT . '</typ:numberRequested></inv:number>'
                . '<inv:symVar>260002</inv:symVar><inv:date>' . $oss->date . '</inv:date><inv:dateTax>' . $oss->date . '</inv:dateTax><inv:dateAccounting>' . $oss->date . '</inv:dateAccounting>'
                . '<inv:dateDue>' . date('Y-m-d', strtotime($oss->date . ' +14 days')) . '</inv:dateDue>'
                . '<inv:classificationVAT><typ:ids>UN</typ:ids></inv:classificationVAT><inv:text>Prodej zboží na dálku - SK</inv:text>'
                . ($oss->moss !== null ? '<inv:MOSS><typ:ids>' . $oss->moss . '</typ:ids></inv:MOSS><inv:evidentiaryResourcesMOSS><typ:ids>G</typ:ids></inv:evidentiaryResourcesMOSS>' : '')
                . '<inv:partnerIdentity><typ:address><typ:name>Jana</typ:name><typ:surname>Testovacia</typ:surname><typ:city>Bratislava</typ:city>'
                . '<typ:street>Testovacia 1</typ:street><typ:zip>81101</typ:zip>'
                . ($oss->partnerCountry !== null ? '<typ:country><typ:ids>' . $oss->partnerCountry . '</typ:ids></typ:country>' : '')
                . '</typ:address></inv:partnerIdentity>'
                . '<inv:liquidation><typ:amountHome>1230</typ:amountHome></inv:liquidation></inv:invoiceHeader>'
                . '<inv:invoiceDetail><inv:invoiceItem><inv:text>Zboží</inv:text><inv:quantity>1.0</inv:quantity><inv:unit>ks</inv:unit>'
                . ($oss->supplyType !== '' ? '<inv:typeServiceMOSS><typ:ids>' . $oss->supplyType . '</typ:ids></inv:typeServiceMOSS>' : '')
                . ($percent
                    ? '<inv:rateVAT>historyHigh</inv:rateVAT>' . ($ossRateForm === self::OSS_RATE_PERCENT ? '<inv:percentVAT>' . self::OSS_RATE . '</inv:percentVAT>' : '')
                    : '<inv:rateVAT value="23">high</inv:rateVAT>')
                . '<inv:homeCurrency><typ:unitPrice>1000</typ:unitPrice><typ:price>1000</typ:price><typ:priceVAT>230</typ:priceVAT><typ:priceSum>1230</typ:priceSum></inv:homeCurrency>'
                . ($percent ? '<inv:foreignCurrency><typ:unitPrice>40</typ:unitPrice><typ:price>40</typ:price><typ:priceVAT>9.20</typ:priceVAT><typ:priceSum>49.20</typ:priceSum></inv:foreignCurrency>' : '')
                . '</inv:invoiceItem></inv:invoiceDetail>'
                . '<inv:invoiceSummary><inv:homeCurrency><typ:priceNone>0</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT rate="12">0</typ:priceLowVAT>'
                . '<typ:priceLowSum>0</typ:priceLowSum><typ:priceHigh>1000</typ:priceHigh><typ:priceHighVAT rate="23">230</typ:priceHighVAT>'
                . '<typ:priceHighSum>1230</typ:priceHighSum><typ:round><typ:priceRound>0</typ:priceRound></typ:round></inv:homeCurrency>'
                . '<inv:foreignCurrency><typ:currency><typ:ids>EUR</typ:ids></typ:currency><typ:rate>25</typ:rate><typ:priceSum>49.20</typ:priceSum></inv:foreignCurrency></inv:invoiceSummary></lst:invoice>';
        }

        if ($withAdvanceDeduction) {
            $issued .= '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>issuedInvoice</inv:invoiceType><inv:number><typ:numberRequested>' . self::ADVANCE_DOCUMENT . '</typ:numberRequested></inv:number>'
                . '<inv:symVar>260003</inv:symVar><inv:date>2026-03-02</inv:date><inv:dateTax>2026-03-02</inv:dateTax><inv:dateAccounting>2026-03-02</inv:dateAccounting><inv:dateDue>2026-03-16</inv:dateDue>'
                . '<inv:classificationVAT><typ:ids>UD</typ:ids></inv:classificationVAT><inv:text>Vyúčtování služeb po záloze</inv:text>'
                . self::partner('inv', 'Odběratel Test s.r.o.', self::CUSTOMER_ICO, 'CZ' . self::CUSTOMER_ICO)
                . '<inv:paymentType><typ:paymentType>draft</typ:paymentType></inv:paymentType><inv:liquidation><typ:amountHome>0</typ:amountHome><typ:date>2026-03-02</typ:date></inv:liquidation></inv:invoiceHeader>'
                . '<inv:invoiceDetail><inv:invoiceItem><inv:text>Služby</inv:text><inv:quantity>1.0</inv:quantity><inv:rateVAT value="21">high</inv:rateVAT>'
                . '<inv:homeCurrency><typ:unitPrice>1000</typ:unitPrice><typ:price>1000</typ:price><typ:priceVAT>210</typ:priceVAT><typ:priceSum>1210</typ:priceSum></inv:homeCurrency></inv:invoiceItem>'
                . '<inv:invoiceAdvancePaymentItem><inv:text>Uhrazená záloha</inv:text><inv:quantity>1.0</inv:quantity><inv:rateVAT value="0">none</inv:rateVAT>'
                . '<inv:homeCurrency><typ:unitPrice>-1210</typ:unitPrice><typ:price>-1210</typ:price><typ:priceVAT>0</typ:priceVAT><typ:priceSum>-1210</typ:priceSum></inv:homeCurrency>'
                . '<inv:sourceDocument><typ:number>26ZF0001</typ:number></inv:sourceDocument></inv:invoiceAdvancePaymentItem></inv:invoiceDetail>'
                . self::summary('inv', 1000, 210) . '</lst:invoice>';
        }

        $received = '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>receivedInvoice</inv:invoiceType><inv:number><typ:numberRequested>26PF0001</typ:numberRequested></inv:number>'
            . '<inv:symVar>2026007</inv:symVar><inv:originalDocument>D-2026-7</inv:originalDocument><inv:date>2026-01-12</inv:date><inv:dateTax>2026-01-12</inv:dateTax>'
            . '<inv:dateAccounting>2026-01-12</inv:dateAccounting><inv:dateDue>2026-01-26</inv:dateDue><inv:dateKHDPH>2026-01-12</inv:dateKHDPH>'
            . '<inv:classificationVAT><typ:ids>PD</typ:ids></inv:classificationVAT><inv:text>Materiál</inv:text>'
            . self::partner('inv', 'Dodavatel Test s.r.o.', self::VENDOR_ICO, 'CZ' . self::VENDOR_ICO)
            . '<inv:paymentType><typ:paymentType>draft</typ:paymentType></inv:paymentType><inv:paymentAccount><typ:accountNo>1000000005</typ:accountNo><typ:bankCode>0100</typ:bankCode></inv:paymentAccount>'
            . '<inv:liquidation><typ:date>2026-01-20</typ:date></inv:liquidation></inv:invoiceHeader>'
            . self::summary('inv', 500, 105)
            . '<inv:liquidations><typ:liquidation><typ:id>2</typ:id><typ:date>2026-01-20</typ:date><typ:sourceAgenda>bank</typ:sourceAgenda><typ:sourceDocument><typ:number>BAN0010002</typ:number></typ:sourceDocument><typ:amount>605</typ:amount></typ:liquidation></inv:liquidations></lst:invoice>';
        if ($withAssets) {
            // Neuhrazená faktura za 2 monitory - na její položku se naváží karty drobného majetku DM0003 a DM0004.
            $received .= '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>receivedInvoice</inv:invoiceType><inv:number><typ:numberRequested>26PF0002</typ:numberRequested></inv:number>'
                . '<inv:symVar>2026008</inv:symVar><inv:originalDocument>D-2026-8</inv:originalDocument><inv:date>2026-02-05</inv:date><inv:dateTax>2026-02-05</inv:dateTax>'
                . '<inv:dateAccounting>2026-02-05</inv:dateAccounting><inv:dateDue>2026-02-19</inv:dateDue><inv:dateKHDPH>2026-02-05</inv:dateKHDPH>'
                . '<inv:classificationVAT><typ:ids>PD</typ:ids></inv:classificationVAT><inv:text>Nářadí</inv:text>'
                . self::partner('inv', 'Dodavatel Test s.r.o.', self::VENDOR_ICO, 'CZ' . self::VENDOR_ICO)
                . '<inv:liquidation><typ:amountHome>1452</typ:amountHome></inv:liquidation></inv:invoiceHeader>'
                . '<inv:invoiceDetail><inv:invoiceItem><inv:text>Monitor</inv:text><inv:quantity>2.0</inv:quantity><inv:rateVAT value="21">high</inv:rateVAT>'
                . '<inv:homeCurrency><typ:unitPrice>600</typ:unitPrice><typ:price>1200</typ:price><typ:priceVAT>252</typ:priceVAT><typ:priceSum>1452</typ:priceSum></inv:homeCurrency></inv:invoiceItem></inv:invoiceDetail>'
                . self::summary('inv', 1200, 252) . '</lst:invoice>';
        }

        if ($unbooked) {
            $issued .= self::invoice('issuedInvoice', self::UNBOOKED_ISSUED, self::UNBOOKED_ISSUED_VS, '2026-11-20', 1500, 315)
                . self::invoice('issuedInvoice', self::NEXT_YEAR_ISSUED, '260005', self::NEXT_YEAR . '-01-10', 1000, 210, '', 'BAN0010016', 'BAN0010003');
            $received .= self::invoice('receivedInvoice', self::AMBIGUOUS_PURCHASES[0], '2026015', '2026-03-01', 300, 63, self::PARTNER_ACCOUNT)
                . self::invoice('receivedInvoice', self::AMBIGUOUS_PURCHASES[1], '2026016', '2026-03-02', 300, 63, self::PARTNER_ACCOUNT)
                . self::invoice('receivedInvoice', self::ACCOUNT_PURCHASE, '2026017', '2026-04-01', 200, 42, self::PARTNER_ACCOUNT)
                . self::invoice('receivedInvoice', self::PARSYM_PURCHASE, '2026018', '2026-05-01', 400, 84)
                . self::invoice('receivedInvoice', self::CARD_PURCHASE, self::CARD_VS, '2026-05-20', 100, 21);
        }
        if ($laterPayment !== null) {
            $received .= '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>receivedInvoice</inv:invoiceType><inv:number><typ:numberRequested>' . self::LATER_PAID_DOCUMENT . '</typ:numberRequested></inv:number>'
                . '<inv:symVar>' . self::LATER_PAID_VS . '</inv:symVar><inv:originalDocument>D-2026-9</inv:originalDocument><inv:date>2026-01-25</inv:date><inv:dateTax>2026-01-25</inv:dateTax>'
                . '<inv:dateAccounting>2026-01-25</inv:dateAccounting><inv:dateDue>2026-02-08</inv:dateDue><inv:dateKHDPH>2026-01-25</inv:dateKHDPH>'
                . '<inv:classificationVAT><typ:ids>PD</typ:ids></inv:classificationVAT><inv:text>Servis</inv:text>'
                . self::partner('inv', 'Dodavatel Test s.r.o.', self::VENDOR_ICO, 'CZ' . self::VENDOR_ICO)
                . '<inv:paymentType><typ:paymentType>draft</typ:paymentType></inv:paymentType>'
                . ($settled
                    ? '<inv:liquidation><typ:amountHome>0</typ:amountHome><typ:date>2026-01-28</typ:date></inv:liquidation></inv:invoiceHeader>'
                    : '<inv:liquidation><typ:amountHome>726</typ:amountHome></inv:liquidation></inv:invoiceHeader>')
                . self::summary('inv', 600, 126)
                . ($settled
                    ? '<inv:liquidations><typ:liquidation><typ:id>3</typ:id><typ:date>2026-01-28</typ:date><typ:sourceAgenda>bank</typ:sourceAgenda><typ:sourceDocument><typ:number>'
                        . self::LATER_PAID_BANK . '</typ:number></typ:sourceDocument><typ:amount>726</typ:amount></typ:liquidation></inv:liquidations>'
                    : '')
                . '</lst:invoice>';
        }

        // POHODA zakládá na začátku roku doklad počátečního stavu účtu: bez čísla, bez výpisu
        // a bez zaúčtování. Není to pohyb, stav už nese deník.
        $bank = '<lst:bank version="2.0"><bnk:bankHeader><bnk:bankType>receipt</bnk:bankType><bnk:account><typ:ids>BAN</typ:ids></bnk:account>'
            . '<bnk:dateStatement>2026-01-01</bnk:dateStatement><bnk:datePayment>2026-01-01</bnk:datePayment>'
            . '<bnk:accounting><typ:ids>Bez</typ:ids><typ:accountingType>withoutAccounting</typ:accountingType></bnk:accounting>'
            . '<bnk:text>Počáteční stav bankovního účtu BAN</bnk:text></bnk:bankHeader>'
            . '<bnk:bankSummary><bnk:homeCurrency><typ:priceNone>100000</typ:priceNone><typ:priceLowSum>0</typ:priceLowSum><typ:priceHighSum>0</typ:priceHighSum>'
            . '<typ:round><typ:priceRound>0</typ:priceRound></typ:round></bnk:homeCurrency></bnk:bankSummary></lst:bank>'
            . self::bank('BAN0010001', 'receipt', '2026-01-15', 1210, '260001', 'Odběratel Test s.r.o.')
            . self::bank('BAN0010002', 'expense', '2026-01-20', 605, '2026007', 'Dodavatel Test s.r.o.')
            // Poplatek bez dokladu: v Pohodě zaúčtovaný, fakturu nemá.
            . self::bank('BAN0010003', 'expense', '2026-01-31', 50, '', 'Testovací banka');
        if ($laterPayment !== null) {
            $bank .= self::bank(self::LATER_PAID_BANK, 'expense', '2026-01-28', 726, self::LATER_PAID_VS, 'Dodavatel Test s.r.o.', self::PARTNER_ACCOUNT);
        }
        if ($unbooked) {
            // Pohyby bez zaúčtování (předkontace „Nevím"): úhrada vydané faktury v následujícím
            // roce podle VS, platba bez VS dvou stejných faktur, platba podle účtu dodavatele,
            // platba s párovacím symbolem a platba kartou bez účtu protistrany.
            $bank .= self::bank('BAN0010011', 'receipt', self::NEXT_YEAR . '-01-15', 1815, self::UNBOOKED_ISSUED_VS, 'Odběratel Test s.r.o.', self::PARTNER_ACCOUNT)
                . self::bank('BAN0010012', 'expense', '2026-03-10', 363, '', 'Dodavatel Test s.r.o.', self::PARTNER_ACCOUNT)
                . self::bank('BAN0010013', 'expense', '2026-04-10', 242, '', 'Dodavatel Test s.r.o.', self::PARTNER_ACCOUNT)
                . self::bank('BAN0010014', 'expense', '2026-05-05', 484, '', 'Dodavatel Test s.r.o.', self::OTHER_ACCOUNT, self::PARSYM_PURCHASE)
                . self::bank('BAN0010015', 'expense', '2026-06-01', 121, self::CARD_VS, 'Obchod kartou')
                . self::bank('BAN0010016', 'receipt', self::NEXT_YEAR . '-01-20', 1210, '260005', 'Odběratel Test s.r.o.', self::PARTNER_ACCOUNT);
        }

        $addressbook = '';
        foreach ([[1, 'Odběratel Test s.r.o.', self::CUSTOMER_ICO], [2, 'Dodavatel Test s.r.o.', self::VENDOR_ICO]] as [$id, $name, $ico]) {
            $addressbook .= '<lAdb:addressbook version="2.0"><adb:addressbookHeader><adb:id>' . $id . '</adb:id><adb:identity><typ:address><typ:company>' . $name . '</typ:company>'
                . '<typ:city>Brno</typ:city><typ:street>Testovací 1</typ:street><typ:zip>60200</typ:zip><typ:ico>' . $ico . '</typ:ico><typ:dic>CZ' . $ico . '</typ:dic></typ:address></adb:identity>'
                . '<adb:email>test@example.invalid</adb:email></adb:addressbookHeader></lAdb:addressbook>';
        }

        return [
            '01_ucetni_denik.xml' => '<lst:listAccountancy version="2.0" dateTimeStamp="2026-02-01T10:00:00" state="ok"><lst:accountancy version="2.0">' . $journal . '</lst:accountancy></lst:listAccountancy>',
            '02_uctova_osnova.xml' => '<lst:listAccount version="1.1" state="ok">' . $accounts . '</lst:listAccount>',
            '03_predkontace_pu.xml' => '<lst:listAccounting version="1.1" state="ok"><lst:itemAccounting id="1" code="1Fv" accounting="Tržby za služby" debit="311001" credit="602000" agenda="issuedInvoice"/></lst:listAccounting>',
            '06_cleneni_dph.xml' => '<lst:listClassificationVAT version="2.0" state="ok">' . $classes . '</lst:listClassificationVAT>',
            '12_faktury_issuedInvoice.xml' => '<lst:listInvoice version="2.0" state="ok">' . $issued . '</lst:listInvoice>',
            '20_faktury_receivedInvoice.xml' => '<lst:listInvoice version="2.0" state="ok">' . $received . '</lst:listInvoice>',
            '29_banka.xml' => '<lst:listBank version="2.0" state="ok">' . $bank . '</lst:listBank>',
            '30_adresar.xml' => '<lAdb:listAddressBook version="2.0" state="ok">' . $addressbook . '</lAdb:listAddressBook>',
            '31_bankovni_ucty.xml' => '<lst:listBankAccount version="2.0" state="ok"><lst:bankAccount version="2.0"><bka:bankAccountHeader><bka:ids>BAN</bka:ids>'
                . '<bka:numberAccount>' . self::BANK_ACCOUNT . '</bka:numberAccount><bka:codeBank>' . self::BANK_CODE . '</bka:codeBank><bka:nameBank>Testovací banka</bka:nameBank>'
                . '<bka:analyticAccount><typ:ids>221001</typ:ids></bka:analyticAccount></bka:bankAccountHeader></lst:bankAccount></lst:listBankAccount>',
        ];
    }

    private static function entry(string $source, string $number, string $text, float $amount, string $md, string $d, string $date): string
    {
        return '<act:accountingItem><act:source>' . $source . '</act:source><act:number><typ:numberRequested>' . $number . '</typ:numberRequested></act:number>'
            . '<act:text>' . $text . '</act:text><act:homeCurrency><typ:priceSum>' . $amount . '</typ:priceSum></act:homeCurrency>'
            . '<act:accounting><act:credit>' . $md . '</act:credit><act:debit>' . $d . '</act:debit></act:accounting><act:date>' . $date . '</act:date><act:dateTax>' . $date . '</act:dateTax></act:accountingItem>';
    }

    private static function partner(string $ns, string $name, string $ico, string $dic): string
    {
        return '<' . $ns . ':partnerIdentity><typ:address><typ:company>' . $name . '</typ:company><typ:city>Brno</typ:city><typ:street>Testovací 1</typ:street>'
            . '<typ:zip>60200</typ:zip><typ:ico>' . $ico . '</typ:ico><typ:dic>' . $dic . '</typ:dic></typ:address></' . $ns . ':partnerIdentity>';
    }

    private static function summary(string $ns, float $base, float $vat): string
    {
        return '<' . $ns . ':invoiceSummary><' . $ns . ':homeCurrency><typ:priceNone>0</typ:priceNone><typ:priceLow>0</typ:priceLow><typ:priceLowVAT rate="12">0</typ:priceLowVAT>'
            . '<typ:priceLowSum>0</typ:priceLowSum><typ:priceHigh>' . $base . '</typ:priceHigh><typ:priceHighVAT rate="21">' . $vat . '</typ:priceHighVAT>'
            . '<typ:priceHighSum>' . ($base + $vat) . '</typ:priceHighSum><typ:round><typ:priceRound>0</typ:priceRound></typ:round></' . $ns . ':homeCurrency></' . $ns . ':invoiceSummary>';
    }

    /**
     * Faktura bez úhrady, nebo zlikvidovaná bankovním dokladem `$paidBy` (úhrada nese jeho id;
     * `$paidByNumber` = opis čísla v úhradě, který se může lišit).
     */
    private static function invoice(string $type, string $number, string $vs, string $date, float $base, float $vat, string $account = '', string $paidBy = '', ?string $paidByNumber = null): string
    {
        $issued = $type === 'issuedInvoice';
        $due = date('Y-m-d', (int) strtotime($date . ' +14 days'));
        $total = $base + $vat;
        return '<lst:invoice version="2.0"><inv:invoiceHeader><inv:invoiceType>' . $type . '</inv:invoiceType><inv:number><typ:numberRequested>' . $number . '</typ:numberRequested></inv:number>'
            . '<inv:symVar>' . $vs . '</inv:symVar>' . ($issued ? '' : '<inv:originalDocument>D-' . $number . '</inv:originalDocument>')
            . '<inv:date>' . $date . '</inv:date><inv:dateTax>' . $date . '</inv:dateTax><inv:dateAccounting>' . $date . '</inv:dateAccounting><inv:dateDue>' . $due . '</inv:dateDue>'
            . ($issued ? '' : '<inv:dateKHDPH>' . $date . '</inv:dateKHDPH>')
            . '<inv:classificationVAT><typ:ids>' . ($issued ? 'UD' : 'PD') . '</typ:ids></inv:classificationVAT><inv:text>Služby</inv:text>'
            . ($issued ? self::partner('inv', 'Odběratel Test s.r.o.', self::CUSTOMER_ICO, 'CZ' . self::CUSTOMER_ICO) : self::partner('inv', 'Dodavatel Test s.r.o.', self::VENDOR_ICO, 'CZ' . self::VENDOR_ICO))
            . '<inv:paymentType><typ:paymentType>draft</typ:paymentType></inv:paymentType>'
            . ($account !== '' ? '<inv:paymentAccount><typ:accountNo>' . $account . '</typ:accountNo><typ:bankCode>' . self::PARTNER_BANK . '</typ:bankCode></inv:paymentAccount>' : '')
            . ($paidBy !== '' ? '<inv:liquidation><typ:amountHome>0</typ:amountHome></inv:liquidation>' : '<inv:liquidation><typ:amountHome>' . $total . '</typ:amountHome></inv:liquidation>')
            . '</inv:invoiceHeader>' . self::summary('inv', $base, $vat)
            . ($paidBy !== '' ? '<inv:liquidations><typ:liquidation><typ:id>' . abs(crc32($number)) . '</typ:id><typ:sourceAgenda>bank</typ:sourceAgenda><typ:sourceDocument>'
                . '<typ:id>' . abs(crc32($paidBy)) . '</typ:id><typ:number>' . ($paidByNumber ?? $paidBy) . '</typ:number></typ:sourceDocument><typ:amount>' . $total . '</typ:amount></typ:liquidation></inv:liquidations>' : '')
            . '</lst:invoice>';
    }

    /** `$account` prázdný = platba kartou (POHODA ji vede bez účtu protistrany). */
    private static function bank(string $number, string $type, string $date, float $amount, string $vs, string $partner, string $account = '', string $symPar = ''): string
    {
        return '<lst:bank version="2.0"><bnk:bankHeader><bnk:id>' . abs(crc32($number)) . '</bnk:id><bnk:bankType>' . $type . '</bnk:bankType><bnk:account><typ:ids>BAN</typ:ids></bnk:account>'
            . '<bnk:number>' . $number . '</bnk:number><bnk:statementNumber><bnk:statementNumber>001</bnk:statementNumber></bnk:statementNumber>'
            . '<bnk:symVar>' . $vs . '</bnk:symVar>' . ($symPar !== '' ? '<bnk:symPar>' . $symPar . '</bnk:symPar>' : '')
            . '<bnk:dateStatement>2026-01-31</bnk:dateStatement><bnk:datePayment>' . $date . '</bnk:datePayment>'
            . '<bnk:text>Platba</bnk:text><bnk:partnerIdentity><typ:address><typ:company>' . $partner . '</typ:company></typ:address></bnk:partnerIdentity>'
            . ($account !== '' ? '<bnk:paymentAccount><typ:accountNo>' . $account . '</typ:accountNo><typ:bankCode>' . self::PARTNER_BANK . '</typ:bankCode></bnk:paymentAccount>' : '')
            . '</bnk:bankHeader>'
            . '<bnk:bankSummary><bnk:homeCurrency><typ:priceNone>' . $amount . '</typ:priceNone><typ:priceLowSum>0</typ:priceLowSum><typ:priceHighSum>0</typ:priceHighSum>'
            . '<typ:round><typ:priceRound>0</typ:priceRound></typ:round></bnk:homeCurrency></bnk:bankSummary></lst:bank>';
    }

    /** Odpověď POHODY v kódování Windows-1250, jak ji export zapisuje. */
    private static function file(string $path, string $list): void
    {
        $xml = '<?xml version="1.0" encoding="Windows-1250"?>' . "\n"
            . '<rsp:responsePack version="2.0" id="001" state="ok" programVersion="SYNTETICKY 1.0" ico="' . self::ICO . '" ' . self::NS . '>'
            . '<rsp:responsePackItem version="2.0" id="001-1" state="ok">' . $list . '</rsp:responsePackItem></rsp:responsePack>';
        file_put_contents($path, (string) iconv('UTF-8', 'Windows-1250', $xml));
    }
}
