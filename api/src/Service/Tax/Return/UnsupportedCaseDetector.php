<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Infrastructure\Database\Connection;

/**
 * Detekce situací, které aplikace u přiznání k dani z příjmů vědomě NEUMÍ
 * (private/DANE-PLAN.md § D) nebo umí jen zčásti — položka P-1 téhož plánu.
 *
 * Proč to existuje: přiznání se dosud stavělo s natvrdo zapsaným typem poplatníka
 * („ostatní", `typ_popldpp='1'`), typem přiznání („za zdaňovací období",
 * `typ_dapdpp='A'`) a účetní vyhláškou 500/2002 Sb. Poplatník v likvidaci,
 * investiční fond, veřejně prospěšný poplatník nebo FO vedoucí podvojné účetnictví
 * tedy dostal zdánlivě platné přiznání, které o něm tvrdil nepravdu — a nikdo se to
 * nedozvěděl. Zásada projektu zní: aplikace nikdy nesmí vydat podání, o kterém ví,
 * že je neúplné, a mlčet u toho. Vydat ho s upozorněním smí.
 *
 * Nálezy mají závažnost `warning`: finalizace i export pokračují a účetní
 * dostane popis chybějících podkladů nebo nepodporované situace.
 *
 * Vědomý příznak na firmě s výchozí hodnotou „ne" (migrace 1782) NENÍ tichý
 * předpoklad: kde jde podezření poznat z dat (NACE finančního sektoru, právní
 * povaha veřejně prospěšného poplatníka, zahraniční sídlo, tvar účetního období),
 * vzniká nález i tehdy, když je příznak vypnutý.
 *
 * Volatelné zvenčí (ne `private` helper uvnitř akce): kromě předfinalizační
 * kontroly ho používá {@see TaxReturnService} při stavbě XML.
 */
final class UnsupportedCaseDetector
{
    /** Detektor ji dnes nevrací: nepodporovaný případ finalizaci ani export nezastaví. */
    public const SEVERITY_BLOCKER = 'blocker';
    public const SEVERITY_WARNING = 'warning';

    private const RETURN_TYPE_ACTION = 'Ověřte, o který případ jde, a v úpravách přiznání vyberte Typ přiznání (položka 04).';

    /**
     * CZ-NACE (bez teček), u kterých se účetní závěrka sestavuje podle vyhlášky
     * 501/2002 Sb. (banky a jiné finanční instituce), 502/2002 Sb. (pojišťovny)
     * nebo 503/2002 Sb. (zdravotní pojišťovny) a poplatník má vlastní typ
     * v číselníku `typ_popldpp`. Záměrně tu NEJSOU 6420 (holdingy), 6491/6492
     * (leasing a nebankovní úvěry) ani 6619 (zprostředkovatelé) — ty účtují podle
     * vyhlášky 500/2002 Sb. jako každý jiný podnikatel a jsou mezi zákazníky běžné,
     * takže by z brány udělaly falešně pozitivní šum.
     */
    private const FINANCIAL_SECTOR_NACE = ['6411', '6419', '6430', '6499', '651', '652', '653', '6612', '6630'];

    /** CZ-NACE činností organizací sdružujících osoby — typický veřejně prospěšný poplatník (§ 17a). */
    private const PUBLIC_BENEFIT_NACE = ['94'];

    /** CZ-NACE výroby elektřiny — indicie fotovoltaické elektrárny odpisované podle § 30b. */
    private const PHOTOVOLTAIC_NACE = ['3511'];

    public function __construct(private readonly Connection $db) {}

    /**
     * Nálezy pro firmu načtenou z databáze.
     *
     * @param array<string,mixed> $podklady výstup {@see TaxReturnService} `compute()['podklady']`
     * @param array<string,mixed> $result   výstup kalkulátoru
     * @param array<string,mixed> $inputs   ruční vstupy přiznání
     * @return list<array{key:string,severity:string,message:string,action:string}>
     */
    public function detect(int $supplierId, string $type, array $podklady = [], array $result = [], array $inputs = []): array
    {
        if ($type === 'po' && isset($podklady['period']['starts_on'])) {
            $podklady['accounting_decree'] = (new AccountingDecreeService($this->db))->forDate($supplierId, (string) $podklady['period']['starts_on']);
        }
        return self::detectForSupplier($this->loadSupplier($supplierId), $type, $podklady, $result, $inputs);
    }

    /**
     * Táž pravidla nad už načteným řádkem `supplier` — používá ji volající, který
     * řádek stejně drží (a testy, které DB nepotřebují).
     *
     * @param array<string,mixed> $supplier
     * @param array<string,mixed> $podklady
     * @param array<string,mixed> $result
     * @param array<string,mixed> $inputs
     * @return list<array{key:string,severity:string,message:string,action:string}>
     */
    public static function detectForSupplier(array $supplier, string $type, array $podklady = [], array $result = [], array $inputs = []): array
    {
        $findings = [];
        $nace = preg_replace('/\D/', '', (string) ($supplier['cz_nace_code'] ?? '')) ?? '';

        self::checkEntityStatus($supplier, $type, $podklady, $findings);
        self::checkForeignSeat($supplier, $type, $findings);

        if ($type === 'po') {
            // Rámec podvojného účetnictví zná jen 500 a 504. Ručně nastavená vyhláška
            // 501–503 (banky, pojišťovny) v něm vyjádřit nejde, proto má přednost.
            $manualDecree = trim((string) ($supplier['tax_accounting_decree'] ?? ''));
            $manualOutsideFramework = in_array($manualDecree, ['501', '502', '503'], true);
            if (isset($podklady['accounting_decree'])
                && !($manualOutsideFramework && $podklady['accounting_decree'] === TaxpayerTypeCodebook::SUPPORTED_DECREE)) {
                $supplier['tax_accounting_decree'] = $podklady['accounting_decree'];
            }
            $native504 = ($podklady['accounting_decree'] ?? null) === '504' && is_array($podklady['nonprofit_calculation'] ?? null);
            if ($native504) {
                // Předběžný koncept bez přílohy ztrát není co ověřit; do finálního přiznání se taková karta nedostane.
                if (!isset($podklady['nonprofit_calculation']['data']['loss_appendix']['unavailable'])) {
                    \MyInvoice\Service\Tax\Nonprofit\NonprofitDppoStoredProof::assertCalculation($result, $podklady['nonprofit_calculation']);
                }
                self::checkNonprofitTaxpayerType($supplier, $findings);
            } else {
                self::checkTaxpayerType($supplier, $nace, $findings);
                self::checkAccountingDecree($supplier, $findings);
                self::checkPublicBenefit($supplier, $nace, $findings);
            }
            self::checkInvestmentIncentive($supplier, $findings);
            self::checkAtadCfc($supplier, $findings);
            self::checkPeriodShape($podklady, $findings);
            self::checkPhotovoltaic($nace, $findings);
            self::checkPartnership($supplier, $inputs, $findings);
        } else {
            self::checkCooperatingPerson($supplier, $findings);
            self::checkForeignIncomeCredit($supplier, $result, $inputs, $findings);
            self::checkManualUnsupportedCases($podklady, $findings);
        }

        return $findings;
    }

    /**
     * Varování k zahraničnímu sídlu při typu poplatníka „ostatní" — SSOT sdílená
     * s {@see DppoXmlBuilder}, který ji vydává na úrovni XML (tam je jediné místo,
     * kde se `typ_popldpp` skutečně zapisuje), zatímco detektor ji vydává na úrovni
     * brány pro obě přiznání. Text tedy existuje jednou, ne dvakrát.
     */
    public static function foreignSeatWarning(
        string $countryIso2,
        string $taxpayerTypeCode = TaxpayerTypeCodebook::DEFAULT_CODE,
        bool $corporate = true,
    ): ?string {
        $seat = strtoupper(trim($countryIso2));
        if ($seat === '' || $seat === 'CZ' || $taxpayerTypeCode !== TaxpayerTypeCodebook::DEFAULT_CODE) {
            return null;
        }

        // Kód typu poplatníka existuje jen u DPPO — DPFDP7 atribut `typ_popldpp` vůbec
        // nemá, takže větu o „kódu 1" fyzická osoba dostat nesmí; mátla by ji odkazem
        // na pole, které v jejím přiznání není.
        $typeSentence = $corporate
            ? ', ale přiznání se staví pro typ poplatníka „ostatní" (kód 1). Daňový nerezident '
                . 'má kód 2 a jiný rozsah zdanění (§ 17 odst. 4 ZDP)'
            : ', ale přiznání se staví pro daňového rezidenta ČR. Nerezident má jiný rozsah '
                . 'zdanění i jiný nárok na slevy a odpočty (§ 2 odst. 3 a § 36 ZDP)';

        return 'Sídlo (bydliště) poplatníka je mimo ČR (' . $seat . ')' . $typeSentence
            . ' — ověřte, zda je poplatník daňovým rezidentem ČR'
            . ($corporate ? ' (rozhoduje místo vedení podle § 17 odst. 3 ZDP)' : '') . '.';
    }

    /** @param list<array{key:string,severity:string,message:string,action:string}> $findings */
    private static function checkTaxpayerType(array $supplier, string $nace, array &$findings): void
    {
        $code = TaxpayerTypeCodebook::normalize($supplier['epo_taxpayer_code'] ?? null);
        $financialSector = self::naceMatches($nace, self::FINANCIAL_SECTOR_NACE);

        if ($code !== null && !TaxpayerTypeCodebook::isValidTaxpayerType($code)) {
            $findings[] = [
                'key' => 'taxpayer_type_invalid',
                'severity' => self::SEVERITY_WARNING,
                'message' => 'Typ poplatníka „' . $code . '" není v číselníku atributu typ_popldpp '
                    . '(přípustné hodnoty 0-9). EPO takové podání odmítne kritickou kontrolou.',
                'action' => 'Opravte typ poplatníka v nastavení firmy (Nastavení → Daně a účetnictví → Přiznání k dani z příjmů - povaha poplatníka).',
            ];

            return;
        }

        if ($code !== null && $code !== TaxpayerTypeCodebook::DEFAULT_CODE) {
            $findings[] = [
                'key' => 'taxpayer_type_unsupported',
                'severity' => self::SEVERITY_WARNING,
                'message' => 'Poplatník je vedený jako typ ' . $code . ' — '
                    . TaxpayerTypeCodebook::taxpayerTypeLabel($code) . '. Aplikace sestavuje přiznání '
                    . 'pouze pro typ 1 (ostatní): pro ostatní typy neplní povinné atributy formuláře '
                    . '(např. zakl_if u typu 4, samostatnou sazbu daně u typu 7, snížení základu podle '
                    . '§ 20 odst. 7 u typu 3) ani odpovídající účetní výkazy.',
                'action' => 'Přiznání sestavte v portálu EPO ručně, nebo typ poplatníka opravte, '
                    . 'pokud je v nastavení firmy zadaný chybně.',
            ];

            return;
        }

        if ($code === null && $financialSector) {
            $findings[] = [
                'key' => 'taxpayer_type_undeclared',
                'severity' => self::SEVERITY_WARNING,
                'message' => 'Hlavní činnost firmy (CZ-NACE ' . $nace . ') spadá do finančního sektoru, '
                    . 'kde poplatníkem bývá banka, investiční fond, investiční nebo penzijní společnost '
                    . 'anebo pojišťovna. Ty mají v přiznání vlastní typ poplatníka (kódy 4, 5, 6, 7) '
                    . 'a účtují podle vyhlášky 501/502/503, kdežto přiznání se staví natvrdo jako '
                    . 'typ 1 podle vyhlášky 500/2002 Sb. Typ poplatníka zatím nikdo nepotvrdil.',
                'action' => 'Určete typ poplatníka a účetní vyhlášku v nastavení firmy. '
                    . 'Jde-li o běžnou obchodní korporaci, zvolte typ 1 (ostatní) — zůstane jen výzva k ověření vyhlášky.',
            ];

            return;
        }

        if ($code === TaxpayerTypeCodebook::DEFAULT_CODE && $financialSector) {
            $findings[] = [
                'key' => 'financial_sector_nace',
                'severity' => self::SEVERITY_WARNING,
                'message' => 'Hlavní činnost firmy (CZ-NACE ' . $nace . ') je z finančního sektoru, '
                    . 'ale typ poplatníka je potvrzený jako 1 (ostatní) a účetní závěrka se sestavuje '
                    . 'podle vyhlášky 500/2002 Sb.',
                'action' => 'Ověřte, že se na poplatníka nevztahuje vyhláška 501/502/503 Sb. '
                    . 'ani vlastní typ poplatníka podle § 17b nebo § 20a ZDP.',
            ];
        }
    }

    /**
     * Rámec 504 zapisuje typ 1 nebo 3 podle právního profilu, jiný typ z nastavení firmy se do přiznání nedostane.
     *
     * @param list<array{key:string,severity:string,message:string,action:string}> $findings
     */
    private static function checkNonprofitTaxpayerType(array $supplier, array &$findings): void
    {
        $code = TaxpayerTypeCodebook::normalize($supplier['epo_taxpayer_code'] ?? null);
        if ($code === null || in_array($code, ['1', '3'], true)) {
            return;
        }
        $findings[] = [
            'key' => 'taxpayer_type_unsupported',
            'severity' => self::SEVERITY_WARNING,
            'message' => 'Poplatník je vedený jako typ ' . $code . ' — '
                . TaxpayerTypeCodebook::taxpayerTypeLabel($code) . '. V účetním rámci 504 aplikace sestavuje přiznání '
                . 'jen pro typ 1 (ostatní) nebo 3 (veřejně prospěšný poplatník) podle právního profilu a základ daně '
                . 'počítá jako u daňového rezidenta.'
                . ($code === '2' ? ' Daňový nerezident má jiný rozsah zdanění (§ 17 odst. 4 ZDP).' : ''),
            'action' => 'Přiznání sestavte v portálu EPO ručně, nebo typ poplatníka opravte v nastavení firmy '
                . '(Nastavení → Daně a účetnictví → Přiznání k dani z příjmů - povaha poplatníka).',
        ];
    }

    /** @param list<array{key:string,severity:string,message:string,action:string}> $findings */
    private static function checkAccountingDecree(array $supplier, array &$findings): void
    {
        $decree = trim((string) ($supplier['tax_accounting_decree'] ?? TaxpayerTypeCodebook::SUPPORTED_DECREE));
        if ($decree === '' || $decree === TaxpayerTypeCodebook::SUPPORTED_DECREE) {
            return;
        }
        $findings[] = [
            'key' => 'accounting_decree_unsupported',
            'severity' => self::SEVERITY_WARNING,
            'message' => 'Účetní závěrka se podle nastavení firmy sestavuje podle vyhlášky '
                . TaxpayerTypeCodebook::accountingDecreeLabel($decree) . '. Aplikace umí rozvahu '
                . 'a výkaz zisku a ztráty jen podle vyhlášky 500/2002 Sb. a v podvojném účetnictví s účetním rámcem 504 '
                . 'i podle vyhlášky 504/2002 Sb. Do tohoto přiznání zapisuje uv_vyhl=500 — příloha účetní závěrky '
                . 'by tvrdila nepravdu.',
            'action' => 'Přiznání i přílohu účetní závěrky sestavte v portálu EPO ručně. Je-li vyhláška zadaná omylem '
                . 'nebo zůstala uložená z doby před přechodem na podvojné účetnictví, opravte ji v nastavení firmy '
                . '(Nastavení → Daně a účetnictví → Účetní vyhláška závěrky).',
        ];
    }

    /** @param list<array{key:string,severity:string,message:string,action:string}> $findings */
    private static function checkEntityStatus(array $supplier, string $type, array $podklady, array &$findings): void
    {
        $status = trim((string) ($supplier['tax_entity_status'] ?? 'normal'));
        if ($status === '' || $status === 'normal') {
            return;
        }
        $date = trim((string) ($supplier['tax_entity_status_date'] ?? ''));
        $endsOn = (string) ($podklady['period']['ends_on'] ?? '');
        if ($type === 'fo' && $endsOn === '' && isset($podklady['year'])) {
            $endsOn = sprintf('%04d-12-31', (int) $podklady['year']);
        }
        $statusDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        $periodEnd = \DateTimeImmutable::createFromFormat('!Y-m-d', $endsOn);
        if ($statusDate !== false && $statusDate->format('Y-m-d') === $date
            && $periodEnd !== false && $periodEnd->format('Y-m-d') === $endsOn
            && $statusDate > $periodEnd) {
            return;
        }
        if ($type === 'fo') {
            $findings[] = self::soleTraderStatusFinding($status, $date);

            return;
        }
        $types = TaxpayerTypeCodebook::STATUS_RETURN_TYPES[$status] ?? [];
        $current = (string) ($podklady['return_type']['code'] ?? DppoReturnType::REGULAR);
        if ($status === 'liquidation' && in_array($current, [DppoReturnType::LIQUIDATION_ENTRY, DppoReturnType::LIQUIDATION], true)) {
            return;
        }
        $typeList = [];
        foreach ($types as $t) {
            $typeList[] = $t . ' (' . TaxpayerTypeCodebook::returnTypeLabel($t) . ')';
        }
        $findings[] = [
            'key' => 'entity_status_unsupported',
            'severity' => self::SEVERITY_WARNING,
            'message' => 'Poplatník je vedený ve stavu „' . TaxpayerTypeCodebook::entityStatusLabel($status) . '"'
                . ($date !== '' ? ' od ' . $date : ' (rozhodný den není vyplněn)') . '. Takový stav mění '
                . 'typ přiznání i zdaňovací období: úřad očekává '
                . ($typeList === [] ? 'jiný typ přiznání' : 'typ přiznání ' . implode(' nebo ', $typeList))
                . ', kdežto do přiznání jde typ ' . $current . ' za celé účetní období.',
            'action' => $status === 'liquidation'
                ? 'Období, ve kterém firma do likvidace vstoupila, rozdělte v Účetnictví → Účetní období akcí Vstup do likvidace. '
                    . 'Přiznání za část před vstupem a za zbytek roku pak aplikace sestaví s typem B a C.'
                : 'Přiznání za toto období podejte v portálu EPO ručně se správným typem přiznání. '
                    . 'Po skončení stavu vraťte v nastavení firmy stav „běžný".',
        ];
    }

    /**
     * Stav poplatníka u fyzické osoby. Typy přiznání z číselníku DPPO v DPFO neexistují;
     * zvláštní přiznání se rozlišuje na ř. 04 „Kód rozlišení typu DAP" (pokyny k DPFO 2025).
     *
     * @return array{key:string,severity:string,message:string,action:string}
     */
    private static function soleTraderStatusFinding(string $status, string $date): array
    {
        $message = 'Poplatník je vedený ve stavu „' . TaxpayerTypeCodebook::entityStatusLabel($status) . '"'
            . ($date !== '' ? ' od ' . $date : ' (rozhodný den není vyplněn)') . '. ';
        if ($status === 'insolvency') {
            return [
                'key' => 'entity_status_unsupported',
                'severity' => self::SEVERITY_WARNING,
                'message' => $message . 'Do 30 dnů od účinnosti rozhodnutí o úpadku se podává přiznání za část roku, '
                    . 'která do té doby uplynula (§ 244 odst. 1 daňového řádu, ř. 04 kód A), a po předložení konečné '
                    . 'zprávy další (kód B). Přiznání za rok před úpadkem, které ještě nebylo podané a jeho lhůta '
                    . 'neuplynula, má kód G; při vyplněném rozhodném dni se u něj toto upozornění neukáže. Ostatní lhůty pro '
                    . 'podání zůstávají v průběhu insolvence zachované (§ 244 odst. 2). Aplikace kód nevyplní a přiznání sestaví vždy za celý '
                    . 'kalendářní rok.',
                'action' => 'Za část roku elektronický formulář podat nejde, způsob podání '
                    . 'i přiznání za zbytek roku úpadku ověřte u finančního úřadu. '
                    . 'Kód G doplňte v portálu EPO u přiznání za rok před úpadkem. Po skončení insolvence vraťte '
                    . 'v nastavení firmy stav „běžný".',
            ];
        }

        return [
            'key' => 'entity_status_unsupported',
            'severity' => self::SEVERITY_WARNING,
            'message' => $message . 'Povinnosti při likvidaci a přeměně upravuje daňový řád pro právnické osoby '
                . '(§ 240a až § 240c) a pokyny k přiznání fyzické osoby pro ně kód nemají. Aplikace sestaví běžné přiznání '
                . 'za celý kalendářní rok.',
            'action' => 'Je-li stav zadaný omylem, vraťte v nastavení firmy stav „běžný". Jde-li o soudem nařízenou '
                . 'likvidaci pozůstalosti, podává přiznání likvidační správce (§ 239c daňového řádu, ř. 04 kód O).',
        ];
    }

    /** @param list<array{key:string,severity:string,message:string,action:string}> $findings */
    private static function checkForeignSeat(array $supplier, string $type, array &$findings): void
    {
        $code = TaxpayerTypeCodebook::normalize($supplier['epo_taxpayer_code'] ?? null)
            ?? TaxpayerTypeCodebook::DEFAULT_CODE;
        $warning = self::foreignSeatWarning((string) ($supplier['country_iso2'] ?? 'CZ'), $code, $type === 'po');
        if ($warning === null) {
            return;
        }
        $findings[] = [
            'key' => 'foreign_seat',
            'severity' => self::SEVERITY_WARNING,
            'message' => $warning,
            'action' => $type === 'po'
                ? 'Je-li poplatník nerezident, přiznání sestavte ručně — typ poplatníka 2 aplikace nepodporuje.'
                : 'Je-li poplatník nerezident, ověřte rozsah zdanění i nárok na slevy ručně před podáním.',
        ];
    }

    /** @param list<array{key:string,severity:string,message:string,action:string}> $findings */
    private static function checkPublicBenefit(array $supplier, string $nace, array &$findings): void
    {
        if (!empty($supplier['tax_public_benefit'])) {
            $findings[] = [
                'key' => 'public_benefit',
                'severity' => self::SEVERITY_WARNING,
                'message' => 'Firma je vedená jako veřejně prospěšný poplatník (§ 17a ZDP). '
                    . 'Přiznání takového poplatníka stojí na dělení příjmů z hlavní a doplňkové '
                    . 'činnosti a na snížení základu daně podle § 20 odst. 7 (ř. 251). Obojí aplikace umí '
                    . 'v podvojném účetnictví s účetním rámcem 504. V rámci 500 ani v daňové evidenci to nevede '
                    . 'a přiznání sestaví jako pro běžnou firmu.',
                'action' => 'Přiznání za toto období sestavte v portálu EPO ručně (typ poplatníka 3). Vztahuje-li se '
                    . 'na vás vyhláška č. 504/2002 Sb. (§ 2, účetní jednotky, jejichž hlavním předmětem činnosti '
                    . 'není podnikání), nastavte v podvojném účetnictví účetní rámec 504. Platí od začátku účetního období '
                    . 'a firma se zaúčtovanými doklady k němu přejde převodem rámce.',
            ];

            return;
        }
        if (self::naceMatches($nace, self::PUBLIC_BENEFIT_NACE)) {
            $findings[] = [
                'key' => 'public_benefit_suspected',
                'severity' => self::SEVERITY_WARNING,
                'message' => 'Hlavní činnost firmy (CZ-NACE ' . $nace . ') je z okruhu organizací '
                    . 'sdružujících osoby, kde bývá poplatník veřejně prospěšný podle § 17a ZDP. '
                    . 'Přiznání se staví jako pro běžnou obchodní korporaci.',
                'action' => 'Ověřte postavení poplatníka; jde-li o veřejně prospěšného poplatníka, '
                    . 'zapněte příznak v nastavení firmy.',
            ];
        }
    }

    /** @param list<array{key:string,severity:string,message:string,action:string}> $findings */
    private static function checkInvestmentIncentive(array $supplier, array &$findings): void
    {
        if (empty($supplier['tax_investment_incentive'])) {
            return;
        }
        $findings[] = [
            'key' => 'investment_incentive',
            'severity' => self::SEVERITY_WARNING,
            'message' => 'Firma je vedená jako nositel příslibu investiční pobídky (§ 35a/§ 35b ZDP). '
                . 'Sleva na dani se u ní počítá ze zvláštního výpočtu a její podmínky se sledují roky '
                . 'zpětně mimo účetnictví; aplikace pobídku neeviduje a do přiznání ji nepromítá. '
                . 'Typ poplatníka (0, 8 nebo 9) zapíše jen podle nastavení firmy; dokud ho nezadáte, '
                . 'pošle typ 1. V účetním rámci 504 ho určuje právní profil.',
            'action' => 'Přiznání sestavte v portálu EPO ručně včetně tabulky H přílohy II. oddílu.',
        ];
    }

    /** @param list<array{key:string,severity:string,message:string,action:string}> $findings */
    private static function checkAtadCfc(array $supplier, array &$findings): void
    {
        if (empty($supplier['tax_atad_cfc'])) {
            return;
        }
        $findings[] = [
            'key' => 'atad_cfc',
            'severity' => self::SEVERITY_WARNING,
            'message' => 'Firma je vedená jako dotčená pravidly ATAD/CFC. Omezení uznatelnosti '
                . 'nadměrných výpůjčních výdajů (§ 23e-23h ZDP) ani zahrnutí příjmů ovládané '
                . 'zahraniční společnosti (§ 38fa ZDP) aplikace nepočítá — základ daně by byl podhodnocený.',
            'action' => 'Úpravy základu daně podle § 23e-23h a § 38fa doplňte ručně a přiznání '
                . 'sestavte v portálu EPO.',
        ];
    }

    /**
     * @param array<string,mixed> $podklady
     * @param list<array{key:string,severity:string,message:string,action:string}> $findings
     */
    private static function checkPeriodShape(array $podklady, array &$findings): void
    {
        $period = is_array($podklady['period'] ?? null) ? $podklady['period'] : null;
        $type = self::returnType($podklady, $period);
        self::checkReturnType($type, $period, $findings);
        $shape = TaxPeriodShape::classify(
            $period['starts_on'] ?? null,
            $period['ends_on'] ?? null,
        );
        if ($shape === TaxPeriodShape::CALENDAR) {
            return;
        }
        $typZo = TaxPeriodShape::typZoFor($period['starts_on'] ?? null, $period['ends_on'] ?? null, $type['code']);
        $typeDecided = $type['source'] === 'input' || $type['code'] !== DppoReturnType::REGULAR;
        if ($shape === TaxPeriodShape::MISSING) {
            $findings[] = [
                'key' => 'tax_period_missing',
                'severity' => self::SEVERITY_WARNING,
                'message' => 'Účetní období roku není v aplikaci založené, takže se do přiznání '
                    . 'dosadí kalendářní rok a typ zdaňovacího období „A" (§ 21a písm. a) ZDP).',
                'action' => 'Založte účetní období roku, ať zdaňovací období v přiznání odpovídá skutečnosti.',
            ];

            return;
        }
        if ($shape === TaxPeriodShape::SHORT_CALENDAR) {
            // Vybraný typ přiznání případ rozhodl; u neověřeného vzniku se ptá checkReturnType().
            if ($typeDecided || $type['needs_choice']) {
                return;
            }
            $findings[] = [
                'key' => 'tax_period_short_calendar',
                'severity' => self::SEVERITY_WARNING,
                'message' => 'Účetní období ' . $period['starts_on'] . ' - ' . $period['ends_on']
                    . ' končí 31. 12., ale nezačíná 1. 1. Do přiznání jde typ přiznání „A" (za zdaňovací období). '
                    . 'Pokyny k tiskopisu ale zpravidla chtějí jiný typ přiznání: „L" za období předcházející změně '
                    . 'zdaňovacího období, například při návratu z hospodářského roku na kalendářní (§ 21a, § 38ma ZDP), '
                    . '„M" za období od vzniku poplatníka.',
                'action' => self::RETURN_TYPE_ACTION,
            ];

            return;
        }
        if ($shape === TaxPeriodShape::FISCAL) {
            $findings[] = [
                'key' => 'tax_period_fiscal_year',
                'severity' => self::SEVERITY_WARNING,
                'message' => 'Poplatník má hospodářský rok (' . $period['starts_on'] . ' - '
                    . $period['ends_on'] . '), do přiznání jde typ zdaňovacího období „B" '
                    . '(§ 21a písm. b) ZDP). Sazba daně a roční konstanty přiznání se berou z roku, '
                    . 've kterém zdaňovací období začalo (§ 21 odst. 7 ZDP), zálohy navazují na konec '
                    . 'období. Lhůtu pro podání aplikace počítá od konce období: tři měsíce, elektronicky čtyři, '
                    . 's daňovým poradcem nebo povinným auditem šest (§ 136 odst. 1 a 2 daňového řádu).',
                'action' => 'Ověřte zálohy. Platí-li pro vás jiná lhůta, vyplňte pole Lhůta pro podání přiznání.',
            ];

            return;
        }

        if ($shape === TaxPeriodShape::LONG && $type['first_period']
            && self::isProlongedFirstPeriod((string) $period['starts_on'], (string) $period['ends_on'])) {
            // Prodloužené první období (§ 3 odst. 2 ZoÚ) je zdaňovacím obdobím podle § 21a
            // písm. d) ZDP s typem zdaňovacího období „D".
            $findings[] = [
                'key' => 'tax_period_prolonged_first',
                'severity' => self::SEVERITY_WARNING,
                'message' => 'První účetní období ' . $period['starts_on'] . ' - ' . $period['ends_on']
                    . ' je delší než dvanáct měsíců (prodloužené první období podle § 3 odst. 2 zákona '
                    . 'o účetnictví). Je jedním zdaňovacím obdobím podle § 21a písm. d) ZDP: přiznání se '
                    . 'podává jedno za celé období s typem zdaňovacího období „D" a typem přiznání „' . $type['code'] . '". Zálohy na další období '
                    . 'se počítají z daně přepočtené na dvanáct měsíců (§ 38a odst. 6 ZDP).',
                'action' => 'Zkontrolujte data zdaňovacího období a pole Typ přiznání v úpravách přiznání: „M", vznikla-li firma '
                    . 'na začátku tohoto období, „L" při změně zdaňovacího období.',
            ];

            return;
        }

        if ($typeDecided) {
            return;
        }
        $findings[] = [
            'key' => 'tax_period_atypical',
            'severity' => self::SEVERITY_WARNING,
            'message' => 'Účetní období ' . $period['starts_on'] . ' - ' . $period['ends_on']
                . ' neodpovídá kalendářnímu ani hospodářskému roku'
                . ($shape === TaxPeriodShape::LONG ? ' a je delší než dvanáct měsíců' : '')
                . '. Do přiznání by šel typ zdaňovacího období „' . $typZo . '" a typ přiznání „A", '
                . 'jenže takové období úřad označuje vlastním typem přiznání (např. L při změně '
                . 'zdaňovacího období, M za období od vzniku poplatníka) — přiznání by o zdaňovacím '
                . 'období tvrdilo nepravdu.',
            'action' => self::RETURN_TYPE_ACTION,
        ];
    }

    /**
     * Typ přiznání z podkladů ({@see DppoReturnType::resolve()}). Podklady bez něj (dřívější výpočty) mají typ A.
     *
     * @return array{code:string,source:string,first_period:bool,founded_on:?string,needs_choice:bool}
     */
    private static function returnType(array $podklady, ?array $period): array
    {
        $first = ($period['is_first'] ?? false) === true;

        return (array) ($podklady['return_type'] ?? [])
            + ['code' => DppoReturnType::REGULAR, 'source' => 'default', 'first_period' => $first, 'founded_on' => null, 'needs_choice' => $first];
    }

    /**
     * @param array{code:string,source:string,first_period:bool,founded_on:?string,needs_choice:bool} $type
     * @param list<array{key:string,severity:string,message:string,action:string}> $findings
     */
    private static function checkReturnType(array $type, ?array $period, array &$findings): void
    {
        $startsOn = substr((string) ($period['starts_on'] ?? ''), 0, 10);
        if ($type['needs_choice']) {
            $findings[] = [
                'key' => 'return_type_undecided',
                'severity' => self::SEVERITY_WARNING,
                'message' => 'Účetní období od ' . $startsOn . ' je v aplikaci první a den vzniku firmy není známý. Za období '
                    . 'počínající dnem vzniku poplatníka se podává typ přiznání „M" bez ohledu na jeho délku (pokyny k položce 04). '
                    . 'Do přiznání zatím jde typ „A" (za zdaňovací období).',
                'action' => 'V úpravách přiznání vyberte Typ přiznání: „M", vznikla-li firma ' . $startsOn . ', „A", existovala-li '
                    . 'dřív a jen vedla účetnictví jinde. Den vzniku ověříte v ARES.',
            ];
        }
        if ($type['first_period'] && $type['source'] === 'default' && $type['founded_on'] !== null && $type['founded_on'] > $startsOn) {
            $findings[] = [
                'key' => 'return_type_before_foundation',
                'severity' => self::SEVERITY_WARNING,
                'message' => 'První účetní období začíná ' . $startsOn . ', ale firma vznikla podle ARES až ' . $type['founded_on']
                    . '. Přiznání za období od vzniku poplatníka má typ „M" a začíná dnem vzniku. Do přiznání zatím jde typ „A".',
                'action' => 'Opravte začátek prvního účetního období (Účetnictví → Účetní období) na den vzniku. Účtuje-li firma od '
                    . 'rozhodného dne přeměny, vyberte Typ přiznání v úpravách přiznání sami.',
            ];
        }
    }

    /**
     * Tvar prodlouženého prvního období: končí posledním dnem měsíce a trvá nejvýš
     * patnáct měsíců (vznik v posledních třech měsících roku + celý následující rok,
     * {@see \MyInvoice\Service\Accounting\FirstAccountingPeriodBounds}).
     */
    private static function isProlongedFirstPeriod(string $startsOn, string $endsOn): bool
    {
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($startsOn, 0, 10));
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($endsOn, 0, 10));
        if ($start === false || $end === false || $end->format('Y-m-d') !== $end->format('Y-m-t')) {
            return false;
        }
        $earliest = $end->modify('+1 day')
            ->modify('-' . (12 + \MyInvoice\Service\Accounting\FirstAccountingPeriodBounds::PROLONG_LAST_MONTHS) . ' months');
        return $start >= $earliest;
    }

    /**
     * Osobní společnost ({@see PartnershipTaxShare}). V.o.s. přiznání k DPPO podávat nemusí
     * (§ 38mb písm. c) ZDP) a výpočet vrací nulovou daň se základem rozděleným společníkům.
     * U k.s. bez zadaného podílu komplementářů se počítá se zákonnou polovinou; nález
     * vede k zadání podílu podle společenské smlouvy.
     *
     * @param array<string,mixed> $supplier
     * @param array<string,mixed> $inputs
     * @param list<array{key:string,severity:string,message:string,action:string}> $findings
     */
    private static function checkPartnership(array $supplier, array $inputs, array &$findings): void
    {
        $form = PartnershipTaxShare::forLegalForm(isset($supplier['legal_form']) ? (string) $supplier['legal_form'] : null);
        if ($form === PartnershipTaxShare::VOS) {
            $findings[] = [
                'key' => 'partnership_vos_no_return',
                'severity' => self::SEVERITY_WARNING,
                'message' => 'Veřejná obchodní společnost přiznání k dani z příjmů právnických osob podávat nemusí '
                    . '(§ 38mb písm. c) ZDP). Daň ze zisku jí nevzniká, základ daně (ř. 200) se celý rozděluje mezi '
                    . 'společníky podle podílu na zisku (§ 18b odst. 1, § 7 odst. 4 a § 20 odst. 5 ZDP).',
                'action' => 'Přiznání nepodávejte. Podíly na základu daně z ř. 201 uveďte v přiznáních společníků; '
                    . 'krok uzávěrky Daň z příjmů přeskočte.',
            ];
        } elseif ($form === PartnershipTaxShare::KS && !PartnershipTaxShare::partnersShare($form, $inputs)['explicit']) {
            $findings[] = [
                'key' => 'partnership_ks_share_default',
                'severity' => self::SEVERITY_WARNING,
                'message' => 'Komanditní společnost: část základu daně připadající komplementářům (ř. 201, § 20 odst. 4 ZDP) '
                    . 'se počítá ze zákonného dělení zisku na polovinu (§ 126 odst. 1 ZOK), protože podíl komplementářů '
                    . 'na zisku není zadaný.',
                'action' => 'Zadejte u přiznání podíl komplementářů na zisku podle společenské smlouvy (pole „Podíl '
                    . 'komplementářů na zisku"), nebo ponechte zákonnou polovinu.',
            ];
        }
    }

    /** @param list<array{key:string,severity:string,message:string,action:string}> $findings */
    private static function checkPhotovoltaic(string $nace, array &$findings): void
    {
        if (!self::naceMatches($nace, self::PHOTOVOLTAIC_NACE)) {
            return;
        }
        $findings[] = [
            'key' => 'photovoltaic_30b',
            'severity' => self::SEVERITY_WARNING,
            'message' => 'Hlavní činnost firmy (CZ-NACE ' . $nace . ') je výroba elektřiny. '
                . 'Zařízení fotovoltaických elektráren se odpisuje podle § 30b ZDP. Na ř. 9 tabulky B přílohy č. 1 '
                . 'II. oddílu se dostanou jen odpisy majetku, který má na kartě příznak fotovoltaiky podle § 30b. '
                . 'Na ř. 12 (účetní odpisy podle § 24 odst. 2 písm. v) ZDP) aplikace dává jen nehmotný majetek '
                . 'pořízený od roku 2021, hmotný majetek v tomto režimu nerozlišuje.',
            'action' => 'Zkontrolujte příznak fotovoltaiky na kartách majetku. Účetní odpisy hmotného majetku '
                . 'podle § 24 odst. 2 písm. v) doplňte na ř. 12 v portálu EPO.',
        ];
    }

    /** @param list<array{key:string,severity:string,message:string,action:string}> $findings */
    private static function checkCooperatingPerson(array $supplier, array &$findings): void
    {
        if (empty($supplier['tax_cooperating_person'])) {
            return;
        }
        $findings[] = [
            'key' => 'cooperating_person_13',
            'severity' => self::SEVERITY_WARNING,
            'message' => 'Poplatník rozděluje příjmy a výdaje na spolupracující osobu (§ 13 ZDP). '
                . 'Vazbu mezi poplatníky aplikace nevede: dílčí základ § 7 se počítá z celého '
                . 'peněžního deníku, podíl převedený na spolupracující osobu se z něj neodečte '
                . 'a přiznání by vykázalo vyšší základ daně, než jaký poplatníkovi náleží.',
            'action' => 'Rozdělení podle § 13 promítněte ručně a přiznání dokončete v portálu EPO.',
        ];
    }

    /**
     * @param array<string,mixed> $result
     * @param array<string,mixed> $inputs
     * @param list<array{key:string,severity:string,message:string,action:string}> $findings
     */
    private static function checkForeignIncomeCredit(array $supplier, array $result, array $inputs, array &$findings): void
    {
        if (!empty($supplier['tax_foreign_income_credit'])) {
            $findings[] = [
                'key' => 'foreign_income_credit_38f',
                'severity' => self::SEVERITY_WARNING,
                'message' => 'Poplatník má zahraniční příjmy se zápočtem daně zaplacené v zahraničí '
                    . '(§ 38f ZDP). Zápočet se vyčísluje v Příloze č. 3 přiznání po jednotlivých '
                    . 'státech a aplikace evidenci příjmů a daní po státech nevede — Příloha č. 3 '
                    . 'se nesestaví a zápočet by v přiznání chyběl.',
                'action' => 'Přílohu č. 3 vyplňte v portálu EPO ručně.',
            ];

            return;
        }
        $separateBase = (float) ($inputs['s16a_separate_base'] ?? $result['s16a_separate_base'] ?? 0);
        if ($separateBase > 0.0) {
            $findings[] = [
                'key' => 'foreign_income_suspected',
                'severity' => self::SEVERITY_WARNING,
                'message' => 'Přiznání obsahuje samostatný základ daně podle § 16a ZDP (zahraniční '
                    . 'podíly na zisku), ale příznak zahraničních příjmů se zápočtem daně (§ 38f) '
                    . 'je vypnutý. Příloha č. 3 se proto nesestaví.',
                'action' => 'Byla-li ze zahraničních příjmů sražena daň v zahraničí, zapněte příznak '
                    . 'v nastavení firmy a Přílohu č. 3 vyplňte v portálu EPO.',
            ];
        }
    }

    /**
     * Ruční seznam nepodporovaných situací z roční uzávěrky daňové evidence
     * (`tax_evidence_annual_closings.unsupported_cases`) — vyplňuje ho účetní.
     * Slévá se sem, aby měla obsluha jeden seznam nálezů, ne dva.
     *
     * @param array<string,mixed> $podklady
     * @param list<array{key:string,severity:string,message:string,action:string}> $findings
     */
    private static function checkManualUnsupportedCases(array $podklady, array &$findings): void
    {
        $closing = is_array($podklady['closing'] ?? null) ? $podklady['closing'] : null;
        $cases = $closing !== null ? (array) ($closing['unsupported_cases'] ?? []) : [];
        if ($cases === []) {
            return;
        }
        $labels = [];
        foreach ($cases as $case) {
            $label = is_array($case) ? (string) ($case['label'] ?? $case['note'] ?? '') : (string) $case;
            $label = trim($label);
            if ($label !== '') {
                $labels[] = $label;
            }
        }
        $findings[] = [
            'key' => 'manual_unsupported_cases',
            'severity' => self::SEVERITY_WARNING,
            'message' => 'Roční uzávěrka daňové evidence obsahuje situace označené účetní jako '
                . 'vyžadující ruční zpracování'
                . ($labels === [] ? '.' : ': ' . implode('; ', $labels) . '.'),
            'action' => 'Situace vyřešte a odškrtněte v roční uzávěrce daňové evidence, '
                . 'nebo přiznání dokončete v portálu EPO ručně.',
        ];
    }

    /** @param list<string> $prefixes */
    private static function naceMatches(string $nace, array $prefixes): bool
    {
        if ($nace === '') {
            return false;
        }
        foreach ($prefixes as $prefix) {
            if (str_starts_with($nace, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string,mixed> */
    private function loadSupplier(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT s.id, s.taxpayer_type, s.cz_nace_code,
                    COALESCE(c.iso2, 'CZ') AS country_iso2,
                    s.epo_taxpayer_code, s.tax_entity_status, s.tax_entity_status_date,
                    s.tax_accounting_decree, s.tax_investment_incentive, s.tax_atad_cfc,
                    s.tax_public_benefit, s.tax_cooperating_person, s.tax_foreign_income_credit,
                    s.legal_form
               FROM supplier s
          LEFT JOIN countries c ON c.id = s.country_id
              WHERE s.id = ?"
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? [] : $row;
    }
}
