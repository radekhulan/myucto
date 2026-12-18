<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

/**
 * Účetní výkazy jako věty přílohy přiznání k dani z příjmů: VetaUA (rozvaha-aktiva),
 * VetaUB (výkaz zisku a ztráty v druhovém členění) a VetaUD (rozvaha-pasiva), hodnoty
 * v celých tisících Kč, čísla řádků (`c_radku`) z číselníku MF ČR pro vyhlášku 500/2002 Sb.
 *
 * Sdílí je DPPDP9 ({@see DppoXmlBuilder}) a DPFDP7 u fyzické osoby, která vede
 * účetnictví ({@see DpfoXmlBuilder}). Atributy vět jsou v obou schématech stejné
 * (`api/xsd/dppdp9_epo2.xsd`, `api/xsd/dpfdp7_epo2.xsd`: VetaUA c_radku, kc_brutto,
 * kc_korekce, kc_netto, kc_netto_min; VetaUB a VetaUD c_radku, kc_sled, kc_min) a EPO
 * kontroluje stejné součtové vazby, proto jedna implementace, ne dvě.
 *
 * Třída nic nečte z databáze: vstupem jsou výstupy
 * {@see \MyInvoice\Service\Accounting\Reports\FinancialStatementService::balanceSheet()}
 * a `::incomeStatement()`.
 */
final class StatementAppendixBuilder
{
    /**
     * Příloha účetní závěrky — kořen rozvahy-aktiv (FinancialStatementService::balanceSheet,
     * section AKTIVA) → `c_radku` EPO tiskopisu. Číselně ověřeno proti dvěma reálně podaným
     * přiznáním (private/APPENDIX-XML-MAPPING-SPEC.md §1.1) i proti oficiálnímu číselníku
     * MF ČR (daňový portál, idpr_pub/hlib/uv_info, tabulka 23810 „Rozvaha", platnost=2026 —
     * stejný zdroj, na který odkazuje dokumentace atributu c_radku v dppdp9_epo2.xsd).
     *
     * Souhrnné řádky A./B./C./D. jsou v AKTIVA_DETAIL_C_RADKU jako podřádky kořene, takže se
     * na AKTIVA CELKEM absorbují stejně jako každá nižší úroveň. Řádek A. (Pohledávky za
     * upsaný základní kapitál, ř. 2, účet 353) v příloze dřív chyběl úplně.
     */
    private const AKTIVA_C_RADKU = [
        ['AKTIVA', 1],
    ];

    /**
     * Úroveň 2 rozvahy-aktiv pod souhrnnými řádky B./C./D. — dřív záměrně chyběla
     * (komentář „Hlubší úrovně (level ≥ 2) NEJSOU ověřené"), zkušební EPO 31. 8. 2026 ji
     * vytklo jako křížovou kontrolu součtu („Hodnota řádku B. rozvahy-aktiv není rovna
     * součtu řádků aktiv B.I.+B.II.+B.III." a obdobně pro C./D.). Čísla řádků ze stejného
     * číselníku (tabulka 23810, platnost=2026) jako AKTIVA_C_RADKU výše — NE z pořadí v
     * `statement_rows` (to má mezery oproti oficiálnímu číselníku, např. C.II.1. má
     * v oficiálním číselníku 9 podpoložek, my mapujeme jen 3 — proto NELZE čísla řádků
     * odvodit aritmeticky z naší position, jen vyhledat v číselníku pro každý řádek zvlášť).
     * Klíč = row_code rodiče (musí být v AKTIVA_C_RADKU); hodnota = děti v pořadí, v jakém
     * je číselník vypisuje.
     */
    private const AKTIVA_DETAIL_C_RADKU = [
        'AKTIVA' => [['A.', 2], ['B.', 3], ['C.', 37], ['D.', 74]],
        'B.' => [['B.I.', 4], ['B.II.', 14], ['B.III.', 27]],
        'C.' => [['C.I.', 38], ['C.II.', 46], ['C.III.', 68], ['C.IV.', 71]],
        'D.' => [['D.1.', 75], ['D.2.', 76], ['D.3.', 77]],
        // Úroveň 3 pod C.II. — {@see \MyInvoice\Service\Accounting\Reports\FinancialStatementService::$smallExtraRows}
        // je vrací i pro scope='small' jako výslovnou výjimku z „jen do úrovně 2" (§3a
        // odst. 2 písm. b) vyhl. 500/2002 Sb.), takže data pro malou ÚJ existují stejně
        // jako pro plný rozsah. Bez nich zkušební EPO 31. 8. 2026 vytklo „Hodnota řádku
        // C.II. rozvahy-aktiv není rovna součtu řádků aktiv C.II.1 + C.II.2. + C.II.3."
        // — C.II.3. v `statement_rows` nemáme (viz PASIVA_C_C_RADKU komentář k obdobné
        // mezeře u pasiv), posílá se tedy jen C.II.1.+C.II.2., což na součet stačí (chybí
        // třetí složka přispívá nulou, ne chybou).
        'C.II.' => [['C.II.1.', 47], ['C.II.2.', 57]],
        // Úroveň 4 a 5 pohledávek (plný rozsah; malá ÚJ je ve výkazu nemá, takže se ani
        // nevypíší). Čísla z tabulky 23810, platnost=2026; číselník mezi C.II.2.4.6. (67)
        // a C.III. (68) nic nevynechává, C.II.3. (78–81) aplikace nevede.
        'C.II.1.' => [
            ['C.II.1.1.', 48], ['C.II.1.2.', 49], ['C.II.1.3.', 50], ['C.II.1.4.', 51], ['C.II.1.5.', 52],
        ],
        'C.II.1.5.' => [['C.II.1.5.1.', 53], ['C.II.1.5.2.', 54], ['C.II.1.5.3.', 55], ['C.II.1.5.4.', 56]],
        'C.II.2.' => [['C.II.2.1.', 58], ['C.II.2.2.', 59], ['C.II.2.3.', 60], ['C.II.2.4.', 61]],
        'C.II.2.4.' => [
            ['C.II.2.4.1.', 62], ['C.II.2.4.2.', 63], ['C.II.2.4.3.', 64],
            ['C.II.2.4.4.', 65], ['C.II.2.4.5.', 66], ['C.II.2.4.6.', 67],
        ],
        // Dodatek 2026-08-31 (pokračování, úroveň 3 zbytku rozvahy-aktiv) — jakmile
        // předchozí doplnění poslalo B./C. skupiny jako hodnoty, zkušební EPO u `large`
        // začalo navíc vytýkat i JEJICH vlastní součty: „Hodnota řádku B.I./B.II./B.III./
        // C.I./C.III./C.IV. rozvahy-aktiv není rovna součtu…". `buildAktivaDetailElements`
        // je čistě rekurzivní podle téhle mapy (rowCode → děti), takže stačí doplnit klíče
        // — žádná změna kódu. Čísla řádků ověřena stejným zdrojem (tabulka 23810 „Rozvaha —
        // A K T I V A", platnost stabilní napříč roky — anchor hodnoty B./C./D./B.I./B.II./
        // B.III./C.I./C.II./C.III./C.IV./D.1.-D.3./C.II.1./C.II.2. výše se shodují přesně).
        'B.I.'   => [['B.I.1.', 5], ['B.I.2.', 6], ['B.I.3.', 9], ['B.I.4.', 10], ['B.I.5.', 11]],
        'B.II.'  => [['B.II.1.', 15], ['B.II.2.', 18], ['B.II.3.', 19], ['B.II.4.', 20], ['B.II.5.', 24]],
        'B.III.' => [
            ['B.III.1.', 28], ['B.III.2.', 29], ['B.III.3.', 30], ['B.III.4.', 31],
            ['B.III.5.', 32], ['B.III.6.', 33], ['B.III.7.', 34],
        ],
        'C.I.'   => [['C.I.1.', 39], ['C.I.2.', 40], ['C.I.3.', 41], ['C.I.4.', 44], ['C.I.5.', 45]],
        'C.III.' => [['C.III.1.', 69], ['C.III.2.', 70]],
        'C.IV.'  => [['C.IV.1.', 72], ['C.IV.2.', 73]],
        // Úroveň 4 — pod řádky výše, které jsou samy podřádkem se svými vlastními
        // podřádky (B.I.2./B.I.5./B.II.1./B.II.4./B.II.5./B.III.7./C.I.3.). Data pro ně v
        // `statement_rows` existují (viz migrace 1012), takže jde stále o skupinu (a) —
        // bez nich by se stejná past jen posunula o úroveň hlouběji, jakmile výše uvedené
        // řádky začnou nést nenulovou hodnotu.
        'B.I.2.'   => [['B.I.2.1.', 7], ['B.I.2.2.', 8]],
        'B.I.5.'   => [['B.I.5.1.', 12], ['B.I.5.2.', 13]],
        'B.II.1.'  => [['B.II.1.1.', 16], ['B.II.1.2.', 17]],
        'B.II.4.'  => [['B.II.4.1.', 21], ['B.II.4.2.', 22], ['B.II.4.3.', 23]],
        'B.II.5.'  => [['B.II.5.1.', 25], ['B.II.5.2.', 26]],
        'B.III.7.' => [['B.III.7.1.', 35], ['B.III.7.2.', 36]],
        'C.I.3.'   => [['C.I.3.1.', 42], ['C.I.3.2.', 43]],
    ];

    /**
     * Úroveň 2 rozvahy-pasiv — stejný důvod a stejný zdroj čísel (tabulka 24810
     * „Rozvaha-pasiva", platnost=2026) jako AKTIVA_DETAIL_C_RADKU výše. U `P.A.V.`
     * (Výsledek hospodaření běžného účetního období) je klíčové, že zaokrouhlovací
     * rozdíl součtu A.I.–A.VI. se do něj NIKDY nesmí absorbovat (viz buildVetaUD) — jeho
     * hodnota musí zůstat přesně stejná jako `VH` z výkazu zisku a ztráty (buildVetaUB),
     * na kterou navazuje samostatná křížová kontrola EPO („Hodnota řádku 'Výsledek
     * hospodaření za účetní období' … se nerovná …").
     */
    private const PASIVA_A_C_RADKU = [
        ['P.A.I.', 3], ['P.A.II.', 7], ['P.A.III.', 15], ['P.A.IV.', 18], ['P.A.V.', 22], ['P.A.VI.', 23],
    ];

    /** Úroveň 2 pod P.C. (Závazky) — tabulka 24810, platnost=2026. */
    private const PASIVA_C_C_RADKU = [
        ['P.C.I.', 31], ['P.C.II.', 46],
    ];

    /** Úroveň 2 pod P.D. (Časové rozlišení pasiv) — tabulka 24810, platnost=2026. */
    private const PASIVA_D_C_RADKU = [
        ['P.D.1.', 65], ['P.D.2.', 66],
    ];

    /**
     * Úroveň 2 pod P.B. (Rezervy) — tabulka 24810, platnost=2026. `P.B.1.` (Rezerva na
     * důchody a podobné závazky, ř. 26) doplnila do `statement_rows` migrace 1664. Žádná
     * mapa účtů na něj zatím neukazuje, takže vychází nulový a `buildPasivaDetailElements`
     * ho stejně vynechá — v mapě je proto, aby se dostal do XML ve chvíli, kdy firma
     * začne rezervu na důchody účtovat, a nemuselo se na to znovu přijít přes výtku EPO.
     */
    private const PASIVA_B_C_RADKU = [
        ['P.B.1.', 26], ['P.B.2.', 27], ['P.B.3.', 28], ['P.B.4.', 29],
    ];

    /**
     * Dodatek 2026-08-31 (pokračování, úroveň 3 zbytku rozvahy-pasiv) — stejný nález a
     * stejný zdroj čísel jako u AKTIVA_DETAIL_C_RADKU výše: jakmile PASIVA_A_C_RADKU/
     * PASIVA_C_C_RADKU/PASIVA_B_C_RADKU začaly posílat A.I.–A.VI./C.I./C.II./B. jako
     * hodnoty, zkušební EPO u `large` navíc vytklo JEJICH vlastní součty („Hodnota řádku
     * A.I./A.II./A.III./A.IV./B./C.I./C.II. rozvahy-pasiv není rovna součtu…"). Klíč =
     * row_code rodiče; `buildPasivaDetailElements` do téhle mapy rekurzivně nahlíží pro
     * KAŽDÝ řádek, který sama vypíše (stejný princip jako AKTIVA_DETAIL_C_RADKU), takže
     * pokrývá i úroveň 4 (A.II.2./C.II.8.) jedním mechanismem beze změny volajícího kódu.
     * `A.IV.2.` (ř. 21, „Jiný výsledek hospodaření minulých let") tu BÝVALO uvedené jako
     * chybějící ve `statement_rows`; řádek doplnila migrace 1780 (účet 426) a od té chvíle
     * musí být i tady — jinak by A.IV. posílalo jen A.IV.1. a jeho vlastní součet by se
     * o zůstatek 426 rozešel. Číslo řádku 21 je ověřené proti číselníku MF ČR (tabulka
     * 24810, platnost=2026): číselník mezi 19 (A.IV.1.) a 22 (A.V.) číslo 20 NEPOUŽÍVÁ,
     * takže je NELZE odvodit aritmeticky z pořadí.
     *
     * `C.I.4./C.I.5./C.I.7.`/`C.I.9.1.–9.3.`/`C.II.7.`/`P.B.1.` doplnila do `statement_rows`
     * migrace 1664 — do téhle mapy se ale nedostaly a jejich zůstatek (478, 472, 362, 474,
     * 479) se tak v součtu C.I./C.II. objevil, aniž by ho měl kdo vysvětlit. Doplněno spolu
     * s A.IV.2., čísla ze stejného číselníku: C.I.4.=37, C.I.5.=38, C.I.7.=40,
     * C.I.9.1.=43, C.I.9.2.=44, C.I.9.3.=45, C.II.7.=55, B.1.=26 (viz PASIVA_B_C_RADKU).
     * Nové checky to nezavádí: rodiče C.I./C.II./B. se posílaly už předtím, EPO jejich
     * součet kontrolovalo — jen mu chyběly složky.
     *
     * Podřádky `C.II.1.` a `C.II.2.` rozvahy-AKTIV (C.II.1.1.–1.5.4., C.II.2.1.–2.4.6.) se
     * dřív záměrně neposílaly, aby nevznikla nová křížová kontrola EPO bez zkušebního
     * podání. Výkaz je ale počítá a přiznání podaná jinými programy je nesou (např.
     * C.II.2.4.3. Stát - daňové pohledávky), takže bez nich se příloha rozcházela s výkazem;
     * součty drží stejná absorpce jako všude jinde. Úplnost hlídá DppoAppendixRowCoverageTest.
     */
    private const PASIVA_DETAIL_C_RADKU = [
        'P.A.I.'    => [['P.A.I.1.', 4], ['P.A.I.2.', 5], ['P.A.I.3.', 6]],
        'P.A.II.'   => [['P.A.II.1.', 8], ['P.A.II.2.', 9]],
        'P.A.II.2.' => [['P.A.II.2.1.', 10], ['P.A.II.2.2.', 11], ['P.A.II.2.3.', 12], ['P.A.II.2.4.', 13], ['P.A.II.2.5.', 14]],
        'P.A.III.'  => [['P.A.III.1.', 16], ['P.A.III.2.', 17]],
        'P.A.IV.'   => [['P.A.IV.1.', 19], ['P.A.IV.2.', 21]],
        'P.C.I.'    => [
            ['P.C.I.1.', 32], ['P.C.I.2.', 35], ['P.C.I.3.', 36], ['P.C.I.4.', 37],
            ['P.C.I.5.', 38], ['P.C.I.6.', 39], ['P.C.I.7.', 40], ['P.C.I.8.', 41],
            ['P.C.I.9.', 42],
        ],
        'P.C.I.9.'  => [['P.C.I.9.1.', 43], ['P.C.I.9.2.', 44], ['P.C.I.9.3.', 45]],
        'P.C.II.'   => [
            ['P.C.II.1.', 47], ['P.C.II.2.', 50], ['P.C.II.3.', 51], ['P.C.II.4.', 52],
            ['P.C.II.5.', 53], ['P.C.II.6.', 54], ['P.C.II.7.', 55], ['P.C.II.8.', 56],
        ],
        'P.C.II.8.' => [
            ['P.C.II.8.1.', 57], ['P.C.II.8.2.', 58], ['P.C.II.8.3.', 59], ['P.C.II.8.4.', 60],
            ['P.C.II.8.5.', 61], ['P.C.II.8.6.', 62], ['P.C.II.8.7.', 63],
        ],
    ];

    /**
     * Příloha — mapa `row_code` (FinancialStatementService::incomeStatement) → `c_radku`
     * EPO tiskopisu VZZ (druhové členění, plný rozsah), tabulka 25810, platnost=2026
     * (stejný číselník jako AKTIVA_C_RADKU výše). Obsahuje KAŽDÝ řádek číselníku, 56 řádků
     * v jeho pořadí. `I.n` (interní row_code, viz
     * {@see \MyInvoice\Service\Accounting\Reports\FinancialStatementService::DISPLAY_CODE_ALIAS})
     * je v tiskopisu znovu jen „I." (ř.42), druhý výskyt písmene I. ve VZZ.
     *
     * Zkušební EPO 31. 8. 2026 vytklo chybějící řádky II./B./C./III./IV./G./V./H./I.n/J.
     * jako křížové kontroly „Provozní/Finanční výsledek hospodaření neodpovídá výpočtu"
     * — bez nich formule (I.+II.-A.-B.-C.-D.-E.+III.-F. a IV.-G.+V.-H.+VI.-I.n-J.+VII.-K.)
     * neměla co sečíst. Doplněno; zaokrouhlovací absorpce součtu do PVH/FVH viz
     * buildVetaUB/absorbRoundingDiff.
     *
     * Dílčí rozpady A.1., E.1.2., E.2., E.3., III.1.–III.3., F.1., F.2., F.4. a převod
     * podílu M. tu dřív záměrně chyběly s odůvodněním, že jsou v referenčních letech nulové.
     * Firma s prodaným zbožím (504), prodejem majetku (641/541) nebo jinými provozními výnosy
     * (648) je ale nulové nemá a její příloha se rozcházela s výkazem v aplikaci; bez M. navíc
     * ř. 55 převod podílu vůbec neodečítal. Rozpad IV./V./VI./J. na ovládanou nebo ovládající
     * osobu (.1) a ostatní (.2) doplnila do `statement_rows` migrace 1824; do té doby se VI.
     * psalo do ř. 39 i 41 a J. jen do ř. 43.
     *
     * Úplnost proti `statement_rows` i proti opisu číselníku hlídá DppoAppendixRowCoverageTest.
     */
    private const VZZ_C_RADKU = [
        ['I.', 1], ['II.', 2], ['A.', 3], ['A.1.', 4], ['A.2.', 5], ['A.3.', 6],
        ['B.', 7], ['C.', 8],
        ['D.', 9], ['D.1.', 10], ['D.2.', 11], ['D.2.1.', 12], ['D.2.2.', 13],
        ['E.', 14], ['E.1.', 15], ['E.1.1.', 16], ['E.1.2.', 17], ['E.2.', 18], ['E.3.', 19],
        ['III.', 20], ['III.1.', 21], ['III.2.', 22], ['III.3.', 23],
        ['F.', 24], ['F.1.', 25], ['F.2.', 26], ['F.3.', 27], ['F.4.', 28], ['F.5.', 29],
        ['PVH', 30],
        ['IV.', 31], ['IV.1.', 32], ['IV.2.', 33], ['G.', 34],
        ['V.', 35], ['V.1.', 36], ['V.2.', 37], ['H.', 38],
        ['VI.', 39], ['VI.1.', 40], ['VI.2.', 41],
        ['I.n', 42], ['J.', 43], ['J.1.', 44], ['J.2.', 45],
        ['VII.', 46], ['K.', 47],
        ['FVH', 48], ['VHPZ', 49],
        ['L.', 50], ['L.1.', 51], ['L.2.', 52],
        ['VHPO', 53], ['M.', 54], ['VH', 55], ['OBRAT', 56],
    ];

    /**
     * Řádky vzorce, který EPO doslova cituje v chybové hlášce (viz VZZ_C_RADKU výše):
     * klíč = row_code mezisoučtu, hodnota = [row_code složky => znaménko ve vzorci].
     * Používá se jen k zaokrouhlovací absorpci (buildVetaUB) — PVH/FVH samy o sobě se
     * NIKDY neupravují (z nich se navíc dopočítává VHPZ = PVH+FVH), rozdíl mezi jejich
     * nezávisle zaokrouhlenou hodnotou a součtem složek se absorbuje do největší složky.
     */
    private const VZZ_FORMULA_PARTS = [
        'PVH' => ['I.' => 1, 'II.' => 1, 'A.' => -1, 'B.' => -1, 'C.' => -1, 'D.' => -1, 'E.' => -1, 'III.' => 1, 'F.' => -1],
        'FVH' => ['IV.' => 1, 'G.' => -1, 'V.' => 1, 'H.' => -1, 'VI.' => 1, 'I.n' => -1, 'J.' => -1, 'VII.' => 1, 'K.' => -1],
    ];

    /**
     * Souhrnné řádky rozvahy-pasiv, které staví přímo buildVetaUD (tabulka 24810,
     * platnost=2026). Řádek 24 „B.+C. Cizí zdroje" v `statement_rows` není, dopočítává se.
     */
    private const PASIVA_TOP_C_RADKU = ['PASIVA' => 1, 'P.A.' => 2, 'P.B.' => 25, 'P.C.' => 30, 'P.D.' => 64];

    /**
     * Čísla řádků přílohy účetní závěrky podle sekce: row_code => seznam c_radku, pod
     * kterými se řádek do přílohy píše. Veřejné kvůli kontrole úplnosti: každý řádek
     * `statement_rows` musí mít v příloze právě jedno číslo z číselníku MF ČR, jinak se
     * jeho zůstatek do přiznání nedostane, přestože ho aplikace ve výkazu ukazuje.
     *
     * @return array{assets: array<string,list<int>>, liabilities: array<string,list<int>>, income_statement: array<string,list<int>>}
     */
    public static function appendixRowNumbers(): array
    {
        $assets = [];
        foreach (self::AKTIVA_C_RADKU as [$rowCode, $cRadku]) {
            $assets[$rowCode][] = $cRadku;
        }
        foreach (self::AKTIVA_DETAIL_C_RADKU as $children) {
            foreach ($children as [$rowCode, $cRadku]) {
                $assets[$rowCode][] = $cRadku;
            }
        }

        $liabilities = [];
        foreach (self::PASIVA_TOP_C_RADKU as $rowCode => $cRadku) {
            $liabilities[$rowCode][] = $cRadku;
        }
        $pasivaGroups = [self::PASIVA_A_C_RADKU, self::PASIVA_B_C_RADKU, self::PASIVA_C_C_RADKU, self::PASIVA_D_C_RADKU];
        foreach ([...$pasivaGroups, ...array_values(self::PASIVA_DETAIL_C_RADKU)] as $children) {
            foreach ($children as [$rowCode, $cRadku]) {
                $liabilities[$rowCode][] = $cRadku;
            }
        }

        $income = [];
        foreach (self::VZZ_C_RADKU as [$rowCode, $cRadku]) {
            $income[$rowCode][] = $cRadku;
        }

        return ['assets' => $assets, 'liabilities' => $liabilities, 'income_statement' => $income];
    }

    /**
     * Strom, podle kterého se absorbuje zaokrouhlovací rozdíl mezi rodičem a jeho
     * podřádky (rodič => podřádky). Musí odpovídat `parent_row_code` ve `statement_rows`,
     * jinak by součet podřádků v příloze neseděl na rodiče a EPO by to vytklo.
     *
     * @return array{assets: array<string,list<string>>, liabilities: array<string,list<string>>, income_statement: array<string,list<string>>}
     */
    public static function appendixRowTree(): array
    {
        $codes = static fn (array $children): array => array_map(static fn (array $c): string => $c[0], $children);

        $assets = [];
        foreach (self::AKTIVA_DETAIL_C_RADKU as $parent => $children) {
            $assets[$parent] = $codes($children);
        }

        $liabilities = [
            'PASIVA' => ['P.A.', 'P.B.', 'P.C.', 'P.D.'],
            'P.A.' => $codes(self::PASIVA_A_C_RADKU),
            'P.B.' => $codes(self::PASIVA_B_C_RADKU),
            'P.C.' => $codes(self::PASIVA_C_C_RADKU),
            'P.D.' => $codes(self::PASIVA_D_C_RADKU),
        ];
        foreach (self::PASIVA_DETAIL_C_RADKU as $parent => $children) {
            $liabilities[$parent] = $codes($children);
        }

        return ['assets' => $assets, 'liabilities' => $liabilities];
    }

    /**
     * Věty přílohy v pořadí, v jakém je chtějí obě schémata. VZZ se počítá JEDNOU
     * (computeVzzThousands) a sdílí se s VetaUD: 'VH' musí sedět bit přesně na 'P.A.V.'
     * rozvahy (křížová kontrola EPO), a jediný způsob, jak to garantovat i po dopočtu
     * VHPZ/VHPO, je nechat P.A.V. PŘEVZÍT stejnou (už zaokrouhlenou) hodnotu, ne počítat
     * obě strany nezávisle — dvě nezávislá zaokrouhlení stejného reálného čísla se od
     * sebe uměla lišit o tisícikorunu.
     *
     * @param array<string,mixed> $balanceSheet    výstup FinancialStatementService::balanceSheet()
     * @param array<string,mixed> $incomeStatement výstup FinancialStatementService::incomeStatement()
     * @return array{assets: list<\DOMElement>, income_statement: list<\DOMElement>, liabilities: list<\DOMElement>}
     */
    public function build(\DOMDocument $dom, array $balanceSheet, array $incomeStatement): array
    {
        $vzz = $this->computeVzzThousands($incomeStatement);

        return [
            'assets' => $this->buildVetaUA($dom, $balanceSheet),
            'income_statement' => $this->buildVetaUB($dom, $vzz['sled'], $vzz['min']),
            'liabilities' => $this->buildVetaUD($dom, $balanceSheet, $vzz['sled']['VH'] ?? null, $vzz['min']['VH'] ?? null),
        ];
    }

    /**
     * Rozsah rozvahy pro VetaD (`uv_rozsah_rozv`) podle toho, co se SKUTEČNĚ vygenerovalo,
     * ne podle velikosti ÚJ: P = plný, Z = zkrácený pro malou ÚJ, M = zkrácený pro mikro ÚJ.
     * Povinný audit nebo ruční volba účetní posunou rozsah na plný i u malé firmy — proto
     * se čte `scope`, ne `category` (viz EntityCategoryService::evaluate). Bez `scope`
     * (volající předal jen kategorii) se rozsah odvodí z ní.
     *
     * @param array<string,mixed> $category výstup EntityCategoryService::evaluate()
     */
    public static function balanceSheetScopeCode(array $category): string
    {
        return match ((string) ($category['scope'] ?? $category['category'] ?? '')) {
            'micro' => 'M',
            'small' => 'Z',
            default => 'P',
        };
    }

    /**
     * `Prilohy/PredepsanaPriloha` — skutečně přiložené soubory (base64) v pořadí položek.
     * Položka bez obsahu se přeskočí a `cislo` je průběžné bez mezer. Bez souborů null:
     * prázdná příloha v podání je horší než žádná. Struktura je v DPPDP9 i DPFDP7 stejná,
     * liší se jen povolené kódy (`kod`), které volí volající.
     *
     * @param list<array{0:string,1:mixed}> $items [kód přílohy, {content, filename, label}|null]
     */
    public static function prescribedAttachments(\DOMDocument $dom, array $items): ?\DOMElement
    {
        $prilohy = null;
        $cislo = 1;
        foreach ($items as [$kod, $attachment]) {
            if (!is_array($attachment) || !isset($attachment['content']) || $attachment['content'] === '') {
                continue;
            }
            $prilohy ??= $dom->createElement('Prilohy');
            $el = $dom->createElement('PredepsanaPriloha', base64_encode((string) $attachment['content']));
            $el->setAttribute('cislo', (string) $cislo++);
            $nazev = mb_substr((string) ($attachment['label'] ?? ''), 0, 255);
            if ($nazev !== '') {
                $el->setAttribute('nazev', $nazev);
            }
            $jmSouboru = mb_substr((string) ($attachment['filename'] ?? ''), 0, 255);
            if ($jmSouboru !== '') {
                $el->setAttribute('jm_souboru', $jmSouboru);
            }
            $el->setAttribute('kodovani', 'base64');
            $el->setAttribute('kod', $kod);
            $prilohy->appendChild($el);
        }
        return $prilohy;
    }

    /** Zaokrouhlení Kč (haléře) na celé tisíce Kč — EPO konvence VetaUA/UB/UD (spec §1). */
    public static function toThousands(float $czk): int
    {
        return (int) round($czk / 1000);
    }

    /**
     * Korekce vedená jen na rodiči (opravné položky 091, 092, 096 a účty mimo šablonu, které
     * nejde přiřadit jedné položce) se rozpočítá na jeho podřádky poměrem brutta. Bez toho by
     * netto podřádků nesedělo na netto rodiče a absorpce zaokrouhlení by celou korekci dala
     * do jediného podřádku (záporné netto staveb apod.). Oprávky se mapují přímo na své
     * položky (migrace 1826), sem padá jen zbytek. Počítá se v Kč před převodem na tisíce
     * a shora dolů, takže rozpočtená část doteče až k listům. Sloupec minulého období se
     * rozpočítá stejně, když výkaz nese `prev_gross`/`prev_correction`.
     *
     * @param array<string,array<string,mixed>> $byCode
     * @return array<string,array<string,mixed>>
     */
    private function allocateParentCorrections(array $byCode): array
    {
        foreach (self::AKTIVA_DETAIL_C_RADKU as $parentCode => $children) {
            if (!isset($byCode[$parentCode])) {
                continue;
            }
            $childCodes = [];
            foreach ($children as [$code, ]) {
                if (isset($byCode[$code])) {
                    $childCodes[] = $code;
                }
            }
            if ($childCodes === []) {
                continue;
            }
            foreach ([['gross', 'correction', 'net'], ['prev_gross', 'prev_correction', 'prev_net']] as [$g, $c, $n]) {
                if (!isset($byCode[$parentCode][$c])) {
                    continue;
                }
                $residual = (float) $byCode[$parentCode][$c];
                $base = 0.0;
                $last = null;
                foreach ($childCodes as $code) {
                    if (!isset($byCode[$code][$c], $byCode[$code][$g])) {
                        continue 2;
                    }
                    $residual -= (float) $byCode[$code][$c];
                    if ((float) $byCode[$code][$g] > 0.0) {
                        $base += (float) $byCode[$code][$g];
                        $last = $code;
                    }
                }
                $residual = round($residual, 2);
                if (abs($residual) < 0.005 || $last === null) {
                    continue;
                }
                $left = $residual;
                foreach ($childCodes as $code) {
                    $childGross = (float) $byCode[$code][$g];
                    if ($childGross <= 0.0) {
                        continue;
                    }
                    $share = $code === $last ? $left : round($residual * $childGross / $base, 2);
                    $left = round($left - $share, 2);
                    $byCode[$code][$c] = round((float) $byCode[$code][$c] + $share, 2);
                    $byCode[$code][$n] = round((float) $byCode[$code][$g] - (float) $byCode[$code][$c], 2);
                }
            }
        }
        return $byCode;
    }

    /**
     * VetaUA — rozvaha AKTIVA (spec §1). Řádek se vypíše, jen když netto ≠ 0 NEBO
     * netto minulého období ≠ 0; hodnoty v celých tisících Kč.
     *
     * @param array<string,mixed> $balanceSheet výstup FinancialStatementService::balanceSheet()
     * @return list<\DOMElement>
     */
    private function buildVetaUA(\DOMDocument $dom, array $balanceSheet): array
    {
        $byCode = [];
        foreach ((array) ($balanceSheet['assets'] ?? []) as $row) {
            $byCode[(string) $row['row_code']] = $row;
        }
        $byCode = $this->allocateParentCorrections($byCode);

        $elements = [];
        foreach (self::AKTIVA_C_RADKU as [$rowCode, $cRadku]) {
            $row = $byCode[$rowCode] ?? null;
            $netto = $nettoMin = null;
            if ($row !== null) {
                $netto = self::toThousands((float) $row['net']);
                $nettoMin = self::toThousands((float) $row['prev_net']);
                if ($netto !== 0 || $nettoMin !== 0) {
                    $elements[] = $this->vetaUaElement(
                        $dom,
                        $cRadku,
                        self::toThousands((float) $row['gross']),
                        self::toThousands((float) $row['correction']),
                        $netto,
                        $nettoMin,
                    );
                }
            }
            // Bez kořene (volající předal jen část rozvahy) se A./B./C./D. vypíší bez
            // absorpce, jako se psaly dřív, když byly samy souhrnnými řádky.
            foreach ($this->buildAktivaDetailElements($dom, $byCode, $rowCode, $netto, $nettoMin) as $detailEl) {
                $elements[] = $detailEl;
            }
        }
        return $elements;
    }

    /**
     * Podřádky rozvahy-aktiv (AKTIVA_DETAIL_C_RADKU) pod jedním rodičem —
     * zaokrouhlovací past (viz absorbRoundingDiff) se řeší stejně jako u VetaUD: rodič
     * (`$parentNetto`/`$parentNettoMin`, už zaokrouhlený, případně sám absorbovaný o
     * úroveň výš) se NEMĚNÍ, rozdíl jde do dítěte s největší abs. hodnotou. Brutto se
     * upraví o STEJNÝ rozdíl jako netto (korekce beze změny), aby uvnitř upraveného
     * řádku dál platilo netto = brutto − korekce. Rodič `null` (ve výkazu chybí) =
     * podřádky bez absorpce.
     *
     * @param array<string,array<string,mixed>> $byCode
     * @return list<\DOMElement>
     */
    private function buildAktivaDetailElements(\DOMDocument $dom, array $byCode, string $parentRowCode, ?int $parentNetto, ?int $parentNettoMin): array
    {
        $children = self::AKTIVA_DETAIL_C_RADKU[$parentRowCode] ?? [];
        if ($children === []) {
            return [];
        }

        $gross = [];
        $correction = [];
        $netto = [];
        $nettoMin = [];
        foreach ($children as [$rowCode, ]) {
            $row = $byCode[$rowCode] ?? null;
            if ($row === null) {
                continue;
            }
            $n = self::toThousands((float) $row['net']);
            $nMin = self::toThousands((float) $row['prev_net']);
            if ($n === 0 && $nMin === 0) {
                continue;
            }
            $gross[$rowCode] = self::toThousands((float) $row['gross']);
            $correction[$rowCode] = self::toThousands((float) $row['correction']);
            $netto[$rowCode] = $n;
            $nettoMin[$rowCode] = $nMin;
        }
        if ($netto === []) {
            return [];
        }

        $originalNetto = $netto;
        if ($parentNetto !== null) {
            $netto = $this->absorbRoundingDiff($parentNetto, $netto);
        }
        if ($parentNettoMin !== null) {
            $nettoMin = $this->absorbRoundingDiff($parentNettoMin, $nettoMin);
        }
        foreach ($netto as $rowCode => $n) {
            $gross[$rowCode] += $n - $originalNetto[$rowCode];
        }

        $elements = [];
        foreach ($children as [$rowCode, $cRadku]) {
            if (!isset($netto[$rowCode])) {
                continue;
            }
            $elements[] = $this->vetaUaElement($dom, $cRadku, $gross[$rowCode], $correction[$rowCode], $netto[$rowCode], $nettoMin[$rowCode]);
            // Úroveň 3 (jen C.II. — viz AKTIVA_DETAIL_C_RADKU komentář): cíl je hodnota
            // TOHOTO řádku PO absorpci na úrovni 2, ne jeho nezávisle zaokrouhlená hodnota
            // — jinak by se součet C.II.1.+C.II.2. mohl rozejít i s absorbovaným C.II.
            foreach ($this->buildAktivaDetailElements($dom, $byCode, $rowCode, $netto[$rowCode], $nettoMin[$rowCode]) as $nestedEl) {
                $elements[] = $nestedEl;
            }
        }
        return $elements;
    }

    private function vetaUaElement(\DOMDocument $dom, int $cRadku, int $gross, int $correction, int $netto, int $nettoMin): \DOMElement
    {
        $el = $dom->createElement('VetaUA');
        $el->setAttribute('c_radku', (string) $cRadku);
        $el->setAttribute('kc_brutto', (string) $gross);
        $el->setAttribute('kc_korekce', (string) $correction);
        $el->setAttribute('kc_netto', (string) $netto);
        $el->setAttribute('kc_netto_min', (string) $nettoMin);
        return $el;
    }

    /**
     * VetaUB — výkaz zisku a ztráty (spec §3). Řádek se vypíše, jen když sledované ≠ 0
     * NEBO minulé ≠ 0; hodnoty v celých tisících Kč.
     *
     * @param array<string,mixed> $incomeStatement výstup FinancialStatementService::incomeStatement()
     * @return list<\DOMElement>
     */
    private function buildVetaUB(\DOMDocument $dom, array $sled, array $min): array
    {
        $elements = [];
        foreach (self::VZZ_C_RADKU as [$rowCode, $cRadku]) {
            $s = $sled[$rowCode] ?? null;
            $m = $min[$rowCode] ?? null;
            if ($s === null || $m === null || ($s === 0 && $m === 0)) {
                continue;
            }
            $el = $dom->createElement('VetaUB');
            $el->setAttribute('c_radku', (string) $cRadku);
            $el->setAttribute('kc_min', (string) $m);
            $el->setAttribute('kc_sled', (string) $s);
            $elements[] = $el;
        }
        return $elements;
    }

    /**
     * Tisíce po zaokrouhlovací absorpci pro VZZ — společné jádro pro buildVetaUB i pro
     * P.A.V. z buildVetaUD (viz volání v build()). Řetězec dopočtů PVH→VHPZ→VHPO→VH drží
     * VZZ vnitřně konzistentní (každý mezisoučtový vzorec, který EPO cituje, sedí přesně
     * — „Výsledek hospodaření za účetní období neodpovídá výpočtu (Výsledek hospodaření
     * po zdanění − M.)" zjištěno křížovým ověřením proti zkušebnímu EPO 31. 8. 2026, když
     * `VH` zůstávalo nezávisle zaokrouhlené). Křížová kontrola vůči `P.A.V.` v rozvaze
     * (VetaUD) tím NENÍ ohrožena, protože P.A.V. tuhle (dopočítanou) hodnotu `VH` prostě
     * PŘEVEZME místo vlastního nezávislého zaokrouhlení — obě věty tak vždy nesou stejné
     * číslo, ať dopočet dopadne jakkoli.
     *
     * @param array<string,mixed> $incomeStatement výstup FinancialStatementService::incomeStatement()
     * @return array{sled: array<string,int>, min: array<string,int>}
     */
    private function computeVzzThousands(array $incomeStatement): array
    {
        $byCode = [];
        foreach ((array) ($incomeStatement['rows'] ?? []) as $row) {
            $byCode[(string) $row['row_code']] = $row;
        }

        // Tisíce PŘED absorpcí.
        $sled = [];
        $min = [];
        foreach (self::VZZ_C_RADKU as [$rowCode, ]) {
            $row = $byCode[$rowCode] ?? null;
            if ($row === null) {
                continue;
            }
            $sled[$rowCode] = self::toThousands((float) $row['amount']);
            $min[$rowCode] = self::toThousands((float) $row['prev_amount']);
        }

        // Zaokrouhlovací past (stejný princip jako VetaUD/absorbRoundingDiff): PVH a FVH
        // zůstávají nezávisle zaokrouhlené beze změny — do NICH se rozdíl neabsorbuje,
        // protože z nich se níže dopočítává VHPZ. Rozdíl mezi PVH/FVH a součtem jejich
        // vlastních složek (VZZ_FORMULA_PARTS) se naopak absorbuje do největší složky.
        foreach (self::VZZ_FORMULA_PARTS as $totalCode => $signs) {
            if (!isset($sled[$totalCode])) {
                continue;
            }
            $parts = array_intersect_key($sled, $signs);
            if ($parts !== []) {
                $sled = array_replace($sled, $this->absorbRoundingDiff($sled[$totalCode], $parts, $signs));
            }
            $partsMin = array_intersect_key($min, $signs);
            if ($partsMin !== [] && isset($min[$totalCode])) {
                $min = array_replace($min, $this->absorbRoundingDiff($min[$totalCode], $partsMin, $signs));
            }
        }

        // Podřádky výsledovky (A.1.–A.3., D.2.1./D.2.2. …) se zaokrouhlují každý zvlášť a do
        // rodiče se nedorovnávají: § 4 odst. 3 vyhl. 500/2002 Sb. připouští oba způsoby
        // a přílohy podané účetními je nesou nezávisle zaokrouhlené. Absorbuje se jen tam,
        // kde EPO součet kontroluje (PVH/FVH výše, řetězec VHPZ/VHPO/VH níže).
        //
        // Výjimkou je rozpad finančních položek na ovládanou osobu a ostatní (IV./V./VI./J.,
        // migrace 1824): .1 a .2 tvoří rodiče beze zbytku a rodič se dorovnává do FVH.
        // Podřádky proto jdou s rodičem, jinak by VI. = 51 stálo vedle VI.2. = 50 (dřív se
        // hodnota rodiče psala rovnou do „ostatních" ř. 41). Rozdíl jde do největšího podřádku.
        $splitRows = [
            'IV.' => ['IV.1.', 'IV.2.'],
            'V.' => ['V.1.', 'V.2.'],
            'VI.' => ['VI.1.', 'VI.2.'],
            'J.' => ['J.1.', 'J.2.'],
        ];
        foreach ($splitRows as $parentCode => $childCodes) {
            $wanted = array_flip($childCodes);
            if (isset($sled[$parentCode])) {
                $parts = array_intersect_key($sled, $wanted);
                if ($parts !== []) {
                    $sled = array_replace($sled, $this->absorbRoundingDiff($sled[$parentCode], $parts));
                }
            }
            if (isset($min[$parentCode])) {
                $partsMin = array_intersect_key($min, $wanted);
                if ($partsMin !== []) {
                    $min = array_replace($min, $this->absorbRoundingDiff($min[$parentCode], $partsMin));
                }
            }
        }

        // VHPZ = PVH + FVH musí sedět přesně (chyba EPO „Výsledek hospodaření před
        // zdaněním neodpovídá výpočtu") — místo nezávislého zaokrouhlení skutečné hodnoty
        // VHPZ se proto DOPOČÍTÁ z už zaokrouhlených (a případně absorbovaných) PVH/FVH.
        if (isset($sled['PVH'], $sled['FVH'])) {
            $sled['VHPZ'] = $sled['PVH'] + $sled['FVH'];
        }
        if (isset($min['PVH'], $min['FVH'])) {
            $min['VHPZ'] = $min['PVH'] + $min['FVH'];
        }
        // VHPO = VHPZ − L. a VH = VHPO − M. musí sedět přesně stejně (chyby EPO „Výsledek
        // hospodaření po zdanění/za účetní období neodpovídá výpočtu"), obě zjištěné
        // křížovým ověřením proti zkušebnímu EPO 31. 8. 2026 poté, co předchozí oprava
        // nechala vždy jen NÁSLEDUJÍCÍ řádek řetězce nezávisle zaokrouhlený. M. (převod
        // podílu společníkům, ř. 54) dřív ve VZZ_C_RADKU chyběl, takže se sem nedostal a
        // ř. 55 převod podílu vůbec neodečítal; chybí-li ve výkazu, přispívá nulou.
        if (isset($sled['VHPZ'], $sled['L.'])) {
            $sled['VHPO'] = $sled['VHPZ'] - $sled['L.'];
        }
        if (isset($min['VHPZ'], $min['L.'])) {
            $min['VHPO'] = $min['VHPZ'] - $min['L.'];
        }
        if (isset($sled['VHPO'])) {
            $sled['VH'] = $sled['VHPO'] - ($sled['M.'] ?? 0);
        }
        if (isset($min['VHPO'])) {
            $min['VH'] = $min['VHPO'] - ($min['M.'] ?? 0);
        }

        return ['sled' => $sled, 'min' => $min];
    }

    /**
     * VetaUD — rozvaha PASIVA (spec §2). Vlastní jmenný prostor `c_radku` od 1 (nenavazuje
     * na AKTIVA). Řádek `c_radku=24` „B.+C. Cizí zdroje" v našem `statement_rows` neexistuje
     * jako samostatný uzel (spec §2.1, §7.e) — musí se dopočítat P.B.+P.C. za běhu.
     *
     * @param array<string,mixed> $balanceSheet výstup FinancialStatementService::balanceSheet()
     * @param ?int $vhSled `VH` (VetaUB, kc_sled) po zaokrouhlovací absorpci VZZ — je-li
     *   k dispozici, PŘEVEZME ho `P.A.V.` místo nezávislého zaokrouhlení vlastní hodnoty
     *   (viz computeVzzThousands docblock a build()).
     * @param ?int $vhMin totéž pro `kc_min` (minulé období)
     * @return list<\DOMElement>
     */
    private function buildVetaUD(\DOMDocument $dom, array $balanceSheet, ?int $vhSled = null, ?int $vhMin = null): array
    {
        $byCode = [];
        foreach ((array) ($balanceSheet['liabilities'] ?? []) as $row) {
            $byCode[(string) $row['row_code']] = $row;
        }

        // Součtová kontrola příjemce: PASIVA CELKEM = A. + (B.+C.) + D. Každý řádek se
        // ale zaokrouhluje na tisíce zvlášť, takže součet zaokrouhlených částí se od
        // zaokrouhleného celku umí lišit o tisícikorunu — a EPO to vytkne (chyba 2408
        // „Hodnota řádku PASIVA CELKEM rozvahy není rovna součtu řádků pasiv
        // A.+(B.+C.)+D."). Nejde o chybu účetnictví, jen o rozjetí při zaokrouhlení,
        // proto se rozdíl absorbuje do největší složky, ne do celku: celek musí sedět
        // na rozvahu a na stranu aktiv.
        $parts = [
            2 => [(float) ($byCode['P.A.']['amount'] ?? 0.0), (float) ($byCode['P.A.']['prev_amount'] ?? 0.0)],
            24 => [
                (float) ($byCode['P.B.']['amount'] ?? 0.0) + (float) ($byCode['P.C.']['amount'] ?? 0.0),
                (float) ($byCode['P.B.']['prev_amount'] ?? 0.0) + (float) ($byCode['P.C.']['prev_amount'] ?? 0.0),
            ],
            64 => [(float) ($byCode['P.D.']['amount'] ?? 0.0), (float) ($byCode['P.D.']['prev_amount'] ?? 0.0)],
        ];
        $partsT = [];
        foreach ($parts as $cRadku => [$sled, $min]) {
            $partsT[$cRadku] = [self::toThousands($sled), self::toThousands($min)];
        }
        if (isset($byCode['PASIVA'])) {
            foreach ([0, 1] as $column) {
                $totalT = self::toThousands((float) $byCode['PASIVA'][$column === 0 ? 'amount' : 'prev_amount']);
                $sum = 0;
                foreach ($partsT as $values) {
                    $sum += $values[$column];
                }
                $diff = $totalT - $sum;
                if ($diff === 0) {
                    continue;
                }
                $largest = null;
                foreach ($partsT as $cRadku => $values) {
                    if ($largest === null || abs($values[$column]) > abs($partsT[$largest][$column])) {
                        $largest = $cRadku;
                    }
                }
                $partsT[$largest][$column] += $diff;
            }
        }

        // „B." (Rezervy, řádek 25) samostatně — bez ní zkušební EPO u kontroly „B.+C. =
        // B. + C." předpokládá B.=0, což při nenulových rezervách rozjede součet, i když
        // je řádek 24 sám o sobě spočítaný správně (obsahuje P.B.+P.C. dohromady). „C."
        // (řádek 30) zůstává STABILNÍ — na něm navazuje i skupina C.I.+C.II. níže — rozdíl
        // proto absorbuje jen „B.".
        $bSled = $bMin = null;
        if (isset($byCode['P.B.'])) {
            $cSledForB = self::toThousands((float) ($byCode['P.C.']['amount'] ?? 0.0));
            $cMinForB = self::toThousands((float) ($byCode['P.C.']['prev_amount'] ?? 0.0));
            $bSledParts = $this->absorbRoundingDiff(
                $partsT[24][0],
                ['B.' => self::toThousands((float) $byCode['P.B.']['amount']), 'C.' => $cSledForB],
                [],
                ['C.'],
            );
            $bMinParts = $this->absorbRoundingDiff(
                $partsT[24][1],
                ['B.' => self::toThousands((float) $byCode['P.B.']['prev_amount']), 'C.' => $cMinForB],
                [],
                ['C.'],
            );
            $bSled = $bSledParts['B.'];
            $bMin = $bMinParts['B.'];
        }

        $top = self::PASIVA_TOP_C_RADKU;
        $rows = [];
        if (isset($byCode['PASIVA'])) {
            $rows[] = [$top['PASIVA'], self::toThousands((float) $byCode['PASIVA']['amount']), self::toThousands((float) $byCode['PASIVA']['prev_amount'])];
        }
        if (isset($byCode['P.A.'])) {
            $rows[] = [$top['P.A.'], $partsT[2][0], $partsT[2][1]];
        }
        if (isset($byCode['P.B.']) || isset($byCode['P.C.'])) {
            $rows[] = [24, $partsT[24][0], $partsT[24][1]];
        }
        if ($bSled !== null) {
            $rows[] = [$top['P.B.'], $bSled, $bMin];
        }
        if (isset($byCode['P.C.'])) {
            $rows[] = [$top['P.C.'], self::toThousands((float) $byCode['P.C.']['amount']), self::toThousands((float) $byCode['P.C.']['prev_amount'])];
        }
        if (isset($byCode['P.D.'])) {
            $rows[] = [$top['P.D.'], $partsT[64][0], $partsT[64][1]];
        }

        $elements = [];
        foreach ($rows as [$cRadku, $sledT, $minT]) {
            if ($sledT === 0 && $minT === 0) {
                continue;
            }
            $elements[] = $this->vetaUdElement($dom, $cRadku, $sledT, $minT);
        }

        // Úroveň 2 (spec doplněk 2026-08-31): A.I.–A.VI. musí sedět na finální
        // reportovanou hodnotu „A." (tj. $partsT[2], po případné absorpci na úrovni
        // PASIVA CELKEM výše) — 'P.A.V.' je z absorpce VYLOUČENO, viz PASIVA_A_C_RADKU.
        // C.I.+C.II. sedí přímo na „C." (řádek 30 výše, ten se top-level absorpcí nikdy
        // nemění). D.1.+D.2. sedí na finální „D." ($partsT[64]).
        if (isset($byCode['P.A.'])) {
            // P.A.V. přebírá 'VH' z VZZ, je-li k dispozici (viz docblock computeVzzThousands
            // — proč se to řeší převzetím hodnoty, ne dvěma nezávislými zaokrouhleními).
            $overrides = ($vhSled !== null && $vhMin !== null) ? ['P.A.V.' => [$vhSled, $vhMin]] : [];
            foreach ($this->buildPasivaDetailElements($dom, $byCode, self::PASIVA_A_C_RADKU, $partsT[2][0], $partsT[2][1], ['P.A.V.'], $overrides) as $el) {
                $elements[] = $el;
            }
        }
        if (isset($byCode['P.C.'])) {
            $cSled = self::toThousands((float) $byCode['P.C.']['amount']);
            $cMin = self::toThousands((float) $byCode['P.C.']['prev_amount']);
            foreach ($this->buildPasivaDetailElements($dom, $byCode, self::PASIVA_C_C_RADKU, $cSled, $cMin) as $el) {
                $elements[] = $el;
            }
        }
        if (isset($byCode['P.D.'])) {
            foreach ($this->buildPasivaDetailElements($dom, $byCode, self::PASIVA_D_C_RADKU, $partsT[64][0], $partsT[64][1]) as $el) {
                $elements[] = $el;
            }
        }
        // „B." (Rezervy) samostatně — cíl je $bSled/$bMin, TÍŽ hodnota, do které se výše
        // (řádek 25) absorbuje případný rozdíl vůči „B.+C.", ne nezávisle zaokrouhlené P.B.
        if ($bSled !== null) {
            foreach ($this->buildPasivaDetailElements($dom, $byCode, self::PASIVA_B_C_RADKU, $bSled, $bMin) as $el) {
                $elements[] = $el;
            }
        }

        return $elements;
    }

    /**
     * Úroveň 2 rozvahy-pasiv pod jedním souhrnným řádkem (A./B./C./D.) — stejná
     * zaokrouhlovací absorpce jako buildAktivaDetailElements, jen bez brutto/korekce
     * (VetaUD schéma je nemá). `$exclude` chrání řádky s vlastní křížovou vazbou (viz
     * PASIVA_A_C_RADKU) před tím, aby do nich absorpce zasáhla. `$overrides` (row_code =>
     * [sled, min]) nahradí nezávisle zaokrouhlenou hodnotu řádku, který ji MUSÍ převzít
     * odjinud (jen `P.A.V.` ← `VH`, viz build()) — řádek pak dál neúčastní na absorpci
     * jinak (musí být zároveň v `$exclude`), jen v ní figuruje jako pevný bod součtu.
     *
     * Dodatek 2026-08-31 (pokračování): PO absorpci se metoda REKURZIVNĚ zavolá sama pro
     * každý vypsaný řádek, který je zároveň klíčem v PASIVA_DETAIL_C_RADKU (úroveň 3/4,
     * viz komentář u konstanty) — stejný princip jako buildAktivaDetailElements, jen bez
     * brutto/korekce. Cíl vnořeného volání je hodnota TOHOTO řádku PO absorpci na úrovni
     * výš, ne jeho nezávisle zaokrouhlená hodnota (jinak by se součet dětí mohl rozejít i
     * s absorbovaným rodičem). `$exclude`/`$overrides` se do rekurze nepředávají — týkají
     * se výhradně `P.A.V.`, což je vždy list (žádné vlastní podřádky v PASIVA_DETAIL_C_RADKU).
     *
     * @param array<string,array<string,mixed>> $byCode
     * @param list<array{0:string,1:int}>       $children
     * @param list<string>                      $exclude
     * @param array<string,array{0:int,1:int}>  $overrides
     * @return list<\DOMElement>
     */
    private function buildPasivaDetailElements(\DOMDocument $dom, array $byCode, array $children, int $targetSled, int $targetMin, array $exclude = [], array $overrides = []): array
    {
        $sled = [];
        $min = [];
        foreach ($children as [$rowCode, ]) {
            $row = $byCode[$rowCode] ?? null;
            if ($row === null) {
                continue;
            }
            if (isset($overrides[$rowCode])) {
                [$s, $m] = $overrides[$rowCode];
            } else {
                $s = self::toThousands((float) $row['amount']);
                $m = self::toThousands((float) $row['prev_amount']);
            }
            if ($s === 0 && $m === 0) {
                continue;
            }
            $sled[$rowCode] = $s;
            $min[$rowCode] = $m;
        }
        if ($sled === []) {
            return [];
        }

        $sled = $this->absorbRoundingDiff($targetSled, $sled, [], $exclude);
        $min = $this->absorbRoundingDiff($targetMin, $min, [], $exclude);

        $elements = [];
        foreach ($children as [$rowCode, $cRadku]) {
            if (!isset($sled[$rowCode])) {
                continue;
            }
            $elements[] = $this->vetaUdElement($dom, $cRadku, $sled[$rowCode], $min[$rowCode]);
            $nested = self::PASIVA_DETAIL_C_RADKU[$rowCode] ?? [];
            if ($nested !== []) {
                foreach ($this->buildPasivaDetailElements($dom, $byCode, $nested, $sled[$rowCode], $min[$rowCode]) as $nestedEl) {
                    $elements[] = $nestedEl;
                }
            }
        }
        return $elements;
    }

    private function vetaUdElement(\DOMDocument $dom, int $cRadku, int $sled, int $min): \DOMElement
    {
        $el = $dom->createElement('VetaUD');
        $el->setAttribute('kc_sled', (string) $sled);
        $el->setAttribute('c_radku', (string) $cRadku);
        $el->setAttribute('kc_min', (string) $min);
        return $el;
    }

    /**
     * Zaokrouhlovací past mezisoučtů (spec §2.1 u VetaUD, teď konzistentně i pro nově
     * doplněné úrovně VetaUA/VetaUB — „jádro úkolu" 2026-08-31): každá hodnota jde do XML
     * zaokrouhlená na tisíce ZVLÁŠŤ (viz toThousands), takže součet zaokrouhlených dětí se
     * umí od zaokrouhleného rodiče lišit o tisícikorunu — EPO to vytkne jako „hodnota
     * řádku X se nerovná součtu". Rodič (`$target`) se NIKDY neupravuje — může na něj
     * navazovat další křížová kontrola o úroveň výš (P.A. → PASIVA CELKEM) nebo úplně
     * jinde (P.A.V. → VH z VetaUB). Rozdíl se přičte k té složce z `$parts`, která smí
     * být upravena (mimo `$exclude`) a má největší absolutní hodnotu.
     *
     * @param int                $target  zaokrouhlený rodič (tisíce Kč)
     * @param array<string,int>  $parts   row_code => zaokrouhlená hodnota (tisíce Kč)
     * @param array<string,int>  $signs   row_code => +1/-1 dle vzorce; chybějící klíč = +1
     *                                    (prostý součet, jako u rozvahy)
     * @param list<string>       $exclude row_code, které absorpci nesmí přijmout
     * @return array<string,int> $parts s absorbovaným rozdílem
     */
    private function absorbRoundingDiff(int $target, array $parts, array $signs = [], array $exclude = []): array
    {
        if ($parts === []) {
            return $parts;
        }
        $sum = 0;
        foreach ($parts as $code => $value) {
            $sum += $value * ($signs[$code] ?? 1);
        }
        $diff = $target - $sum;
        if ($diff === 0) {
            return $parts;
        }
        $candidates = $exclude === [] ? $parts : array_diff_key($parts, array_flip($exclude));
        if ($candidates === []) {
            $candidates = $parts;
        }
        $largest = array_key_first($candidates);
        foreach ($candidates as $code => $value) {
            if (abs($value) > abs($candidates[$largest])) {
                $largest = $code;
            }
        }
        $parts[$largest] += $diff * ($signs[$largest] ?? 1);
        return $parts;
    }
}
