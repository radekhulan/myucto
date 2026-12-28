<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Service\Accounting\FiscalPeriodKey;
use MyInvoice\Service\Bank\AccountNumberNormalizer;
use MyInvoice\Service\Accounting\Reports\AverageEmployeesCalculator;
use MyInvoice\Service\Accounting\Reports\NetTurnoverProjection;
use MyInvoice\Service\Accounting\Reports\EntityCategoryPeriodPolicy;
use MyInvoice\Service\Report\EpoEnvelope;
use MyInvoice\Service\Report\EpoSupplierBlockBuilder;
use MyInvoice\Service\Tax\TaxConstants;

/**
 * Generátor EPO XML formuláře DPPDP9 (daň z příjmů PO) — Epic DP (issue #18).
 *
 * Struktura dle `api/xsd/dppdp9_epo2.xsd` (bez namespace):
 *   Pisemnost(nazevSW,verzeSW) > DPPDP9(verzePis) > VetaD + VetaP + VetaO
 *
 * - VetaD: povinné atributy (fixní dokument="DP9", k_uladis="DPP", typ_dapdpp,
 *   dapdpp_forma, typ_popldpp, typ_zo, c_ufo_cil, zdobd_od/do ve formátu dd.mm.rrrr).
 * - VetaP: identifikace poplatníka (PO: zkrobchjm, rod_c=IČO, dic bez CZ, adresa).
 * - VetaO: řádky II. oddílu jako atributy `kc_ii{starý}_{aktuální}` (int Kč,
 *   totalDigits 14), sazba `kc_ii270_280` (celé %).
 *
 * Řádky mapuje z výstupu {@see DppoReturnCalculator}. Aditivní, upstream-safe.
 */
final class DppoXmlBuilder
{
    /** Verze formuláře (verzePis) — ověřit proti aktuálnímu EPO vzoru DPPDP9. */
    private const VERZE_PIS = '09.01';

    /**
     * Mapa čísla řádku → atribut VetaO (druhé číslo v kc_ii{X}_{Y} = aktuální řádek).
     * Public — sdíleno s {@see DppoEpoXmlParser} (Featura A: rekonciliace proti podanému
     * přiznání), aby reverse-mapa atribut→řádek nebyla duplikovaná a nerozjela se s exportem.
     */
    public const LINE_ATTR = [
        10 => 'kc_ii10_10',
        // Ř. 20, 30, 61, 100-140 a 161 nesou jen ruční položky zařazené na konkrétní
        // řádek (DppoReturnCalculator::INCREASE_ITEM_LINES/DECREASE_ITEM_LINES), typicky
        // převzaté z podaného přiznání. Bez nich by se v podání slily do ř. 62/162.
        20 => 'kc_ii30_20',
        30 => 'kc_ii40_30',
        40 => 'kc_ii50_40',
        50 => 'kc_ii60_50',
        61 => 'kc_ii71_61',
        62 => 'kc_ii72_62',
        65 => 'kc_ii_65',
        70 => 'kc_ii80_70',
        100 => 'kc_ii110_100',
        101 => 'kc_ii111_101',
        109 => 'kc_ii_109',
        110 => 'kc_ii120_110',
        111 => 'kc_ii_111',
        112 => 'kc_ii_112',
        120 => 'kc_ii130_120',
        130 => 'kc_ii140_130',
        140 => 'kc_ii150_140',
        150 => 'kc_ii170_150',
        160 => 'kc_ii180_160',
        161 => 'kc_ii181_161',
        162 => 'kc_ii182_162',
        165 => 'kc_ii_165',
        170 => 'kc_ii190_170',
        200 => 'kc_ii200_200',
        // Část základu daně připadající společníkům v.o.s. a komplementářům k.s. ({@see PartnershipTaxShare}).
        201 => 'kc_ii201_201',
        // Zahraniční příjmy a samostatný základ daně ({@see DppoForeignIncome}).
        210 => 'kc_ii250_210',
        230 => 'kc_ii210_230',
        // § 34 odst. 4 — odečty na podporu VaV (§ 34a–34e) a odborného vzdělávání
        // (§ 34f–34h). Atributy byly v XSD připravené, ale nemapované, takže odpočet
        // nešlo do přiznání vůbec dostat — a parser ho z podaného přiznání tiše odkládal
        // do `extra` bez diffu, takže se rozdíl v rekonciliaci ani neukázal.
        242 => 'kc_ii_242',
        243 => 'kc_ii_243',
        250 => 'kc_ii230_250',
        251 => 'kc_ii231_251',
        260 => 'kc_ii240_260',
        270 => 'kc_ii260_270',
        290 => 'kc_ii280_290',
        300 => 'kc_ii290_300',
        310 => 'kc_ii300_310',
        320 => 'kc_ii310_320',
        331 => 'kc_ii_331',
        333 => 'kc_ii_333',
        334 => 'kc_ii_334',
        335 => 'kc_ii_335',
        340 => 'kc_ii_340',
        360 => 'kc_ii_360',
    ];

    /** Varování k chybějící oprávněné osobě ({@see EpoSupplierBlockBuilder::corporateSignerMissing()}). */
    public const SIGNER_MISSING_WARNING = 'Chybí oprávněná osoba poplatníka (jméno, příjmení a vztah k právnické osobě, '
        . 'např. jednatel) — EPO podání právnické osoby bez ní odmítne. Doplňte ji v Nastavení → Daně a účetnictví, '
        . 'část Oprávněná osoba (jednatel / podpisující), nebo zaevidujte zástupce.';

    /** Řádky, které se vypíší vždy (i s 0); ostatní jen když ≠ 0. */
    private const ALWAYS = [10, 200, 250, 270, 290, 310, 340, 360];

    /**
     * Řádky výpočtu daně, které se při daňové ztrátě na ř. 220 nevyplňují vůbec (ani nulou).
     * EPO je kontroluje kriticky („Ř. 250/270/280/290/310 nesmí být vyplněn, je-li na ř. 220
     * daňová ztráta."); ř. 251, 260 a 300 se odvozují z ř. 250/290, takže při ztrátě také
     * nemají co nést. Sazba ř. 280 (`kc_ii270_280`) se při ztrátě rovněž vynechává.
     */
    private const LOSS_EMPTY = [250, 251, 260, 270, 290, 300, 310, 320];

    /**
     * Čísla řádků přílohy účetní závěrky podle sekce — sdílí je DPFO u FO s účetnictvím,
     * proto žijí v {@see StatementAppendixBuilder::appendixRowNumbers()}.
     *
     * @return array{assets: array<string,list<int>>, liabilities: array<string,list<int>>, income_statement: array<string,list<int>>}
     */
    public static function appendixRowNumbers(): array
    {
        return StatementAppendixBuilder::appendixRowNumbers();
    }

    /**
     * Strom absorpce zaokrouhlení přílohy ({@see StatementAppendixBuilder::appendixRowTree()}).
     *
     * @return array{assets: array<string,list<string>>, liabilities: array<string,list<string>>, income_statement: array<string,list<string>>}
     */
    public static function appendixRowTree(): array
    {
        return StatementAppendixBuilder::appendixRowTree();
    }


    /**
     * @param array<string,mixed> $supplier row ze supplier (loadSupplier v service)
     * @param array<string,mixed> $calc     výstup DppoReturnCalculator::compute
     * @param array<string,mixed> $meta     verzeSW, typ_dapdpp, dapdpp_forma, typ_zo, typ_popldpp,
     *   volitelně `poc_zam` (viz {@see buildVetaS} — přebije hodnotu ze $appendix['settings']),
     *   volitelně `representation` (výstup {@see TaxRepresentationService::at()}, jinak 'N' bez zástupce),
     *   volitelně `puz_to_registry` (bool, viz {@see buildVetaUZ} — přebíjí výchozí ANO u žádosti
     *   o předání Přílohy účetní závěrky do sbírky listin, `pr11_puz`)
     * @param array<string,mixed> $appendix Příloha účetní závěrky (Epic DP — VetaUA/UB/UD/UZ,
     *   volitelné): {balance_sheet: array (FinancialStatementService::balanceSheet výstup),
     *   income_statement: array (…::incomeStatement výstup), category: array
     *   (EntityCategoryService::evaluate výstup), settings: array
     *   (AccountingSupplierSettingsRepository::get výstup), statement_notes_attachment?:
     *   array{content:string,filename:string,label:string}, cash_flow_attachment?: stejný
     *   tvar, equity_changes_attachment?: stejný tvar — SKUTEČNĚ přiložené soubory (viz
     *   buildPrilohy()/PREDEPSANA_PRILOHA_KODY), ne strukturovaná data; každý nezávisle
     *   volitelný, i s appendixem, když daná příloha není kompletní/povinná}. Prázdné
     *   (default) = appendix se nevygeneruje (zpětná kompatibilita se stávajícími
     *   voláními/testy).
     * @return array{xml:string,warnings:list<string>}
     */
    public function build(array $supplier, int $year, array $calc, array $meta = [], array $appendix = []): array
    {
        $native504 = ($meta['accounting_decree'] ?? $supplier['tax_accounting_decree'] ?? '500') === '504';
        if ($native504) {
            if (!is_array($meta['nonprofit_calculation'] ?? null)) throw new TaxReturnException('nonprofit_dppo_stored_proof_invalid', 'Nativní XML504 vyžaduje úplný důkaz výpočtu.',422);
            \MyInvoice\Service\Tax\Nonprofit\NonprofitDppoStoredProof::assertCalculation($calc,$meta['nonprofit_calculation']);
            (new \MyInvoice\Service\Tax\Nonprofit\NonprofitDppoStatementRows())->build($appendix['balance_sheet']??[],$appendix['income_statement']??[]);
        } else AccountingDecreeService::assertSupportedDecree((string) ($meta['accounting_decree'] ?? $supplier['tax_accounting_decree'] ?? '500'));

        foreach (['balance_sheet', 'income_statement'] as $key) {
            $statement = $appendix[$key] ?? [];
            if (($statement['accounting_framework'] ?? '') === 'cz_504'
                || str_starts_with((string) ($statement['version_code'] ?? ''), 'vyhl504-')) {
                if (!$native504) AccountingDecreeService::assertSupportedDecree('504');
            }
        }
        $warnings = [];
        $year = FiscalPeriodKey::year($year);
        $zdobdOd = (string) ($meta['zdobd_od'] ?? sprintf('01.01.%04d', $year));
        $zdobdDo = (string) ($meta['zdobd_do'] ?? sprintf('31.12.%04d', $year));
        $startsIso = self::periodDate($zdobdOd);
        $endsIso = self::periodDate($zdobdDo);
        $code = EpoFormPeriods::dppoFormCode($startsIso, (string) ($meta['typ_dapdpp'] ?? 'A'), $endsIso);
        if ($native504 && isset($meta['epo_form_code'])) {
            $code = $meta['epo_form_code'];
        }
        if ($code === null) {
            $warnings[] = EpoFormPeriods::dppoUnsupportedWarning($startsIso);
            $code = 'dppdp9';
        }
        $form = strtoupper($code);
        if (!isset(DppoEpoForm::ROOT_DOCUMENTS[$form])) {
            throw new TaxReturnException('wrong_form', 'Nepodporovaný formulář DPPO.', 422);
        }
        $version = $code === 'dppd10' ? '01.01.01' : self::VERZE_PIS;
        [$dom, $root] = EpoEnvelope::create(
            $form,
            (string) ($meta['verze_pis'] ?? $version),
            isset($meta['verze_sw']) ? (string) $meta['verze_sw'] : null,
        );

        // ── VetaD — hlavička (povinné atributy) ─────────────────────────────
        $vetaD = $dom->createElement('VetaD');
        $vetaD->setAttribute('k_uladis', 'DPP');   // fixní
        $vetaD->setAttribute('dokument', DppoEpoForm::ROOT_DOCUMENTS[$form]);
        $vetaD->setAttribute('typ_dapdpp', (string) ($meta['typ_dapdpp'] ?? 'A'));   // A = za zdaňovací období
        $vetaD->setAttribute('dapdpp_forma', (string) ($meta['dapdpp_forma'] ?? 'B')); // B = řádné
        // Typ poplatníka (§ 17) z nastavení firmy; číselník a jeho význam drží
        // {@see TaxpayerTypeCodebook} (kritická kontrola EPO: hodnota 0-9). Hodnotu mimo
        // číselník do podání nepustíme — spadne zpět na „1" (ostatní) s varováním, protože
        // prázdný povinný atribut by podání shodil na XSD. Na kódy, které aplikace neumí
        // sestavit, upozorní {@see UnsupportedCaseDetector}; XML se s nimi přesto vydá.
        $typPoplatnika = (string) ($meta['typ_popldpp'] ?? TaxpayerTypeCodebook::DEFAULT_CODE);
        if (!TaxpayerTypeCodebook::isValidTaxpayerType($typPoplatnika)) {
            $warnings[] = 'Typ poplatníka „' . $typPoplatnika . '" není v číselníku atributu '
                . 'typ_popldpp (0-9) — do přiznání se dosadil kód 1 (ostatní). Opravte typ '
                . 'poplatníka v nastavení firmy.';
            $typPoplatnika = TaxpayerTypeCodebook::DEFAULT_CODE;
        }
        $vetaD->setAttribute('typ_popldpp', $typPoplatnika);
        // Sídlo mimo ČR — nerezident má vlastní kód 2 a přiznání se mu počítá jinak, takže
        // tiše tvrdit „ostatní poplatník" by bylo nepravdivé. Nepřepisujeme to automaticky:
        // sídlo v cizině samo o sobě nerezidenta nedělá (rozhoduje místo vedení podle
        // § 17 odst. 3). Text věty je SSOT v detektoru, ať neexistuje dvakrát.
        $seatWarning = UnsupportedCaseDetector::foreignSeatWarning(
            (string) ($supplier['country_iso2'] ?? 'CZ'),
            $typPoplatnika,
        );
        if ($seatWarning !== null) {
            $warnings[] = $seatWarning;
        }
        // typ_zo dle §21a: A = kalendářní rok, B = hospodářský rok, D = období > 12 měsíců.
        // Velké písmeno dle reálně podaného přiznání (EPO konvence) — malé „a" bylo chybně.
        $vetaD->setAttribute('typ_zo', (string) ($meta['typ_zo'] ?? 'A'));
        $ufo = (string) ($supplier['financial_office_code'] ?: '451');
        $vetaD->setAttribute('c_ufo_cil', $ufo);
        // Datumy zdaňovacího období — reálné hranice účetního období (hospodářský rok),
        // fallback na kalendářní rok když období není předáno. Fallback NESMÍ být tichý:
        // u poplatníka s hospodářským rokem by 1.1.–31.12. + typ_zo 'a' bylo věcně chybné
        // přiznání (§21a). Když období chybí, doplň warning, ať to účetní vidí a ověří.
        if (!isset($meta['zdobd_od']) || (string) $meta['zdobd_od'] === '') {
            $warnings[] = 'Účetní období nebylo předáno — do přiznání se dosadil kalendářní rok '
                . sprintf('01.01.%04d–31.12.%04d', $year, $year) . ' (typ_zo „A"). Má-li poplatník '
                . 'hospodářský rok nebo zkrácené období, zdaňovací období v přiznání ověřte a opravte.';
        }
        // Formát dd.mm.rrrr s vedoucími nulami (EPO konvence dle reálně podaného přiznání;
        // XSD dateInMultiFormat sice toleruje i „1.3.2024", ale zaběhlá podoba je zero-padded).
        $vetaD->setAttribute('zdobd_od', $zdobdOd);
        $vetaD->setAttribute('zdobd_do', $zdobdDo);
        $nace = EpoSupplierBlockBuilder::normalizeOkec((string) ($supplier['cz_nace_code'] ?? ''));
        if ($nace !== null) {
            $vetaD->setAttribute('c_nace', $nace);
        }
        $naceWarning = EpoSupplierBlockBuilder::okecWarning((string) ($supplier['cz_nace_code'] ?? ''));
        if ($naceWarning !== null) {
            $warnings[] = $naceWarning;
        }

        // Dodatečné/opravné přiznání (dapdpp_forma = O/D/E). U dodatečného (D/E)
        // datum zjištění důvodů (§141 DŘ, XSD kritická kontrola) + IV. oddíl rozdíl
        // daně a ztráty (kc_dppiv4 až 6): kc_dppiv1 = nově zjištěná daň (ř.340), kc_dppiv2 = poslední známá,
        // kc_dppiv3 = rozdíl. Vše celé Kč. Řádné (B) tyto atributy nemá.
        $forma = (string) ($meta['dapdpp_forma'] ?? 'B');
        if (in_array($forma, ['D', 'E'], true)) {
            $dZjist = $this->formatDate($meta['d_zjist'] ?? null);
            if ($dZjist !== '') {
                $vetaD->setAttribute('d_zjist', $dZjist);
            } else {
                $warnings[] = 'Dodatečné přiznání: chybí datum zjištění důvodů (d_zjist) — EPO ho vyžaduje.';
            }
            foreach (['kc_dppiv1', 'kc_dppiv2', 'kc_dppiv3', 'kc_dppiv4', 'kc_dppiv5', 'kc_dppiv6'] as $ivAttr) {
                if (array_key_exists($ivAttr, $meta)) {
                    $vetaD->setAttribute($ivAttr, (string) (int) round((float) $meta[$ivAttr]));
                }
            }
        }
        // V. oddíl se u dodatečného přiznání nevyplňuje (tiskopis), rozdíl nese IV. oddíl.
        // kc_v_1 (zaplacené zálohy) se u nuly vypouští (EPO konvence reálně podaných přiznání).
        $amending = in_array($forma, ['D', 'E'], true);
        if (!$amending) {
            $advancesPaidV1 = max(0, (int) round((float) ($calc['advances_paid'] ?? 0)));
            if ($advancesPaidV1 > 0) {
                $vetaD->setAttribute('kc_v_1', (string) $advancesPaidV1);
            }
            $vetaD->setAttribute('kc_v_4', (string) (-(int) round((float) ($calc['balance_due'] ?? 0))));
        }

        $hasAppendix = !empty($appendix['balance_sheet']) && !empty($appendix['income_statement']);
        $nonprofit = ($meta['accounting_decree'] ?? '') === '504';
        if ($nonprofit) {
            $vetaD->setAttribute('uc_zav', 'A');
            $vetaD->setAttribute('audit', !empty($appendix['settings']['statutory_audit']) ? 'A' : 'N');
            foreach (['uv_vyhl'=>'504','uv_rozsah_rozv'=>'P','uv_rozsah_vzz'=>'P','uv_rozsah'=>'P','uv_mena'=>'CZK','uz_dle_mus'=>'N','uz_rad'=>'T'] as $attribute=>$value) $vetaD->setAttribute($attribute, $value);
            $vetaD->setAttribute('d_uv', $this->formatDate($appendix['balance_sheet']['period']['ends_on']));
            // Kategorie ÚJ i u neziskové organizace: zkušební EPO 8. 12. 2026 bez ní nativní 504
            // odmítlo („Kategorie účetní jednotky musí být vyplněna"). Rozsah výkazů zůstává plný.
            $katUj = self::entityCategoryCode((array) ($appendix['category'] ?? []));
            if ($katUj !== null) {
                $vetaD->setAttribute('kat_uj', $katUj);
            }
        } elseif ($hasAppendix) {
            $this->applyAppendixMetaToVetaD(
                $vetaD,
                (array) ($appendix['category'] ?? []),
                (array) ($appendix['settings'] ?? []),
                (array) $appendix['balance_sheet'],
            );
        }

        // zvl_pr — počet zvláštních příloh (VetaR, viz buildVetaR). Musí odpovídat počtu
        // SKUTEČNĚ vygenerovaných vět, jinak zkušební EPO hlásí nesoulad — proto se plní
        // až po sestavení $vetaRList níže, ne odhadem.
        $vetaRList = $this->buildVetaR($dom, $calc, $amending ? (string) ($meta['duvod'] ?? '') : '');
        $vetaD->setAttribute('zvl_pr', (string) count($vetaRList));

        // spoj_zahr — § 23 odst. 7 ZDP, transakce se spojenou osobou (tuzemskou/zahraniční)
        // z faktur označených clients.related_party (viz DppoReturnDataProvider). 'N', když
        // se v období žádné takové transakce nevyskytly.
        $relatedPartyFlag = (string) ($calc['related_party_country_flag'] ?? 'N');
        if (in_array($relatedPartyFlag, ['N', 'T', 'Z', 'A'], true)) {
            $vetaD->setAttribute('spoj_zahr', $relatedPartyFlag);
        }

        // dan_por — zpracoval a podává přiznání daňový poradce na plnou moc (§29/2 DŘ)?
        // Čte se z evidence zastoupení (TaxRepresentationService) k datu $meta['representation_date']
        // (viz TaxReturnService — finalizované přiznání nese stav K TEHDEJŠÍMU DATU, ne
        // dnešní). Bez evidence (nezastoupená firma) je to konstantně 'N' jako dřív.
        $representation = (array) ($meta['representation'] ?? ['represented' => false]);
        $vetaD->setAttribute('dan_por', EpoSupplierBlockBuilder::representationFlag($representation));

        // ── VetaE/VetaF/VetaG — přílohy č. 1 II. oddílu (tabulky a), B a C) — musí být
        // hotové dřív než se p_pr_2od zapíše na VetaD (počet příloh II. oddílu = kolik
        // z VetaE/F/G se skutečně vygenerovalo).
        //
        // POZN. k p_pr_2od: úřední popis struktury říká u tohohle pole jen „vyplňuje se
        // automaticky" a algoritmus EPO zveřejněný není. Dva nezávisle dohledané EPO
        // výstupy DPPDP s několika vyplněnými tabulkami přílohy č. 1 mají v hlavičce
        // hodnotu 1 (tedy počet PŘÍLOH, ne dílčích tabulek). Sémantiku tady ale NEMĚNÍME
        // na základě dvou vzorků — počítá se dál počet vygenerovaných tabulek, jak to
        // builder dělal od začátku; VetaG se do počítadla jen přidává. Rozhodnout to má
        // zkušební podání přes EPO (test=1), ne odhad.
        $vetaE = $this->buildVetaE($dom, $calc);
        $vetaF = $this->buildVetaF($dom, $calc, $warnings);
        $vetaG = $this->buildVetaG(
            $dom,
            $calc,
            $warnings,
            (string) ($meta['zdobd_od'] ?? sprintf('01.01.%04d', $year)),
            $zdobdDo,
        );
        $lossAppendix=$this->buildLossAppendix($dom,$calc,$appendix['loss_appendix']??null);
        $vetaJ = DppoDeductionAppendix::table($dom, $calc, $code, $startsIso, $endsIso);
        [$vetaN, $vetaZList] = $this->buildForeignTaxCredit($dom, $calc);
        $ksAppendix = $code === 'dppd10' && ($calc['summary']['partnership'] ?? null) === PartnershipTaxShare::KS;
        $vetaD->setAttribute('p_pr_2od', (string) (($ksAppendix ? 1 : 0) + ($vetaE !== null ? 1 : 0) + ($vetaF !== null ? 1 : 0) + ($vetaG !== null ? 1 : 0) + ($lossAppendix!==[]?1:0) + ($vetaJ !== null ? 1 : 0) + ($vetaN !== null ? 1 : 0)));

        // sam_pr — počet samostatných příloh. VetaA (přehled transakcí se spojenými osobami)
        // NENÍ ani „příloha II. oddílu" (p_pr_2od výše — to jsou tabulky a)-j) VetaE/F/G/…,
        // XSD sekvence je řadí PŘED VetaS), ani „zvláštní příloha" (zvl_pr — VetaR, volný
        // text). Ověřeno na zkušebním EPO 31. 8. 2026 (private/DANE-PLAN.md §11): reálné
        // odpovědi VetaA výslovně jmenují „List č. N sam. přílohy k pol. 12" — VetaA PATŘÍ do
        // sam_pr (samostatné přílohy, položka 12 I. oddílu), stejně jako samostatné přílohy
        // k tabulce I (VetaZ). VetaT/B/C/H builder nestaví. Musí se plnit počtem SKUTEČNĚ vygenerovaných vět, ne odhadem —
        // proto až po sestavení $vetaAList níže.
        $vetaAList = $this->buildVetaA($dom, $calc, $warnings);
        $vetaD->setAttribute('sam_pr', (string) (count($vetaAList) + count($vetaZList)));

        $root->appendChild($vetaD);

        // Stejná kontrola kódu FÚ a pracoviště jako u DPFO ({@see TaxOfficeCatalog::epoFilingProblem}).
        $officeWarning = \MyInvoice\Service\Tax\TaxOfficeCatalog::epoFilingWarning(
            (string) ($supplier['financial_office_code'] ?? ''),
            (string) ($supplier['workplace_code'] ?? ''),
        );
        if ($officeWarning !== null) {
            $warnings[] = $officeWarning;
        }
        if (empty($supplier['dic'])) {
            $warnings[] = 'Chybí DIČ poplatníka.';
        }
        if (EpoSupplierBlockBuilder::corporateSignerMissing($supplier, $representation)) {
            $warnings[] = self::SIGNER_MISSING_WARNING;
        }
        if (empty($supplier['ic'])) {
            $warnings[] = 'Chybí IČO poplatníka.';
        }

        // ── VetaP — poplatník (DPPDP9 tvar: rod_c=IČO, zkrobchjm, bez typ_ds/c_ufo) ─
        $root->appendChild($this->buildVetaP($dom, $supplier, $representation));

        // ── VetaO — řádky II. oddílu ────────────────────────────────────────
        $root->appendChild($this->buildVetaO($dom, $calc, $year, $zdobdDo));

        // ── VetaU — řádky tabulky A podle účtových skupin ({@see DppoNonDeductibleTable});
        // XSD sekvence je chce mezi VetaO a VetaE.
        if ($vetaE !== null) {
            foreach (array_slice((array) ($calc['table_a'] ?? []), 0, DppoNonDeductibleTable::MAX_ROWS) as $row) {
                $vetaU = $dom->createElement('VetaU');
                $vetaU->setAttribute('naz_uc_skup', mb_substr((string) $row['name'], 0, 60));
                $vetaU->setAttribute('kc_1a', (string) (int) round((float) $row['amount']));
                $root->appendChild($vetaU);
                if ((float) $row['amount'] < 0) {
                    $warnings[] = 'Tabulka A (rozpis ř. 40) má u řádku „' . $row['name'] . '" zápornou částku. '
                        . 'Ověřte storna a dobropisy na nedaňových účtech této skupiny.';
                }
            }
        }

        // ── VetaE — tabulka a) (rozpad ř. 40), viz buildVetaE; XSD sekvence ji chce
        // hned za VetaO/VetaU, před VetaF.
        if ($vetaE !== null) {
            $root->appendChild($vetaE);
        }

        // ── VetaF — tabulka B (odpisy), viz buildVetaF; XSD sekvence ji chce hned
        // za VetaE, před VetaM.
        if ($vetaF !== null) {
            $root->appendChild($vetaF);
        }

        // ── VetaG — tabulka C (zákonné OP a rezervy), viz buildVetaG; XSD sekvence ji
        // chce hned za VetaF (dppdp9_epo2.xsd:1492), před VetaV/VetaM.
        if ($vetaG !== null) {
            $root->appendChild($vetaG);
        }

        foreach($lossAppendix as$element)$root->appendChild($element);
        if ($vetaJ !== null) $root->appendChild($vetaJ);

        // ── VetaL — příloha č. 1 II. oddílu, tabulka G: celková hodnota bezúplatných plnění
        // podle § 20 odst. 8 (dary alespoň 2 000 Kč), i nad strop odečtu. Ř. 260 je podle pokynů
        // „skutečně uplatněná částka … z tabulky G"; bez tabulky stojí ř. 260 bez podkladu.
        // XSD sekvence: za VetaV/VetaI, před VetaM.
        $donationsTotal = max(0, (int) round((float) ($calc['summary']['donations_total'] ?? 0)));
        $donationsG = $ksAppendix ? (int) $calc['summary']['limited_partner_donations'] : $donationsTotal;
        if ($donationsG > 0) {
            $vetaL = $dom->createElement('VetaL');
            $vetaL->setAttribute('pr1g_1', (string) $donationsG);
            $root->appendChild($vetaL);
        }

        // ── VetaM — příloha č. 1 II. oddílu, tabulka H (rozčlenění slev na dani, ř. 300).
        // Mapování řádků tabulky H (XSD anotace `dppdp9_epo2.xsd` u atributů + Pokyny
        // k tiskopisu 25 5404 MFin 5404 vzor 36, oddíl „K tabulce H"):
        //   ř. 1 = kc_dpp_f1     — sleva §35/1/a (zaměstnanci se zdravotním postižením),
        //   ř. 2 = kc_dpp_f2     — sleva §35/1/b (těžší zdravotní postižení),
        //   ř. 3 = kc_dpp_f3     — sleva §35/4 za ZASTAVENOU EXEKUCI (výše odpovídá náhradě
        //                          přiznané exekutorem v usnesení o zastavení exekuce),
        //   ř. 4 = kc_dpp_f4     — úhrn §35 (ř. 1 + 2 + 3),
        //   ř. 5 = kc_dpp_h1_35ab — sleva §35a/§35b (investiční pobídky; needevidujeme).
        // Prefix `_f` je historický relikt, věta patří k tabulce H — potvrzuje to XSD
        // vazba u `pr1j_sl_3_r7` („musí se rovnat částce na ř. 4 tabulky H") i anotace
        // ř. 300 II. oddílu (kc_ii290_300: „specifikace se provede v tabulce H").
        $creditsEntitlement = max(0, (int) round((float) ($calc['summary']['credits_entitlement'] ?? 0)));
        if ($creditsEntitlement > 0) {
            $vetaM = $dom->createElement('VetaM');
            $vetaM->setAttribute('kc_dpp_f1', (string) max(0, (int) round((float) ($calc['summary']['disabled_employee_credit_amount'] ?? 0))));
            $vetaM->setAttribute('kc_dpp_f2', (string) max(0, (int) round((float) ($calc['summary']['disabled_employee_severe_credit_amount'] ?? 0))));
            $stoppedExecution = max(0, (int) round((float) ($calc['summary']['stopped_execution_credit_amount'] ?? 0)));
            if ($stoppedExecution > 0) {
                $vetaM->setAttribute('kc_dpp_f3', (string) $stoppedExecution);
            }
            $vetaM->setAttribute('kc_dpp_f4', (string) $creditsEntitlement);
            $root->appendChild($vetaM);
        }

        // ── VetaN — tabulka I (zápočet daně zaplacené v zahraničí), XSD: za VetaM, před VetaQ.
        if ($vetaN !== null) {
            $root->appendChild($vetaN);
        }

        if ($ksAppendix) {
            $root->appendChild($this->partnershipAppendix($dom, $calc, $startsIso, $endsIso, $warnings));
        }
        // ── VetaS — poc_zam/kc_dpp_i1/cisobr_mena (chyby EPO 1704+1703, viz buildVetaS).
        $root->appendChild($this->buildVetaS($dom, $meta, $appendix, $warnings));

        // ── VetaR — zvláštní (textová) příloha k ř. 62 II. oddílu, viz buildVetaR výše
        // (zvl_pr už spočítáno na VetaD). XSD sekvence ji chce hned za VetaS, před VetaW
        // (nestavíme) a VetaUA.
        foreach ($vetaRList as $vetaR) {
            $root->appendChild($vetaR);
        }

        // ── VetaZ — samostatné přílohy k tabulce I po státech; XSD: za VetaR, před VetaUA.
        foreach ($vetaZList as $vetaZ) {
            $root->appendChild($vetaZ);
        }

        // ── Příloha účetní závěrky (Epic DP) — VetaUA (aktiva) + VetaUB (VZZ) +
        // VetaUD (pasiva) + VetaUZ (sbírka listin). XSD sekvence vyžaduje přesně toto
        // pořadí bloků (ověřeno na reálném podání: …VetaUA*, VetaUB*, VetaUD*, VetaUZ).
        // VetaA (přehled transakcí se spojenými osobami) patří v sekvenci schématu AŽ ZA
        // celý blok VetaUA–VetaUU (dppdp9_epo2.xsd:4083, hned před VetaB/VetaC, které
        // nestavíme) — tedy před VetaUZ, ne za ni. Je NEZÁVISLÁ na appendixu (staví se,
        // i když se příloha účetní závěrky vůbec negeneruje) — $vetaAList je už sestavený
        // výš (sam_pr na VetaD ho potřeboval dřív), sem se jen vkládá na svou sekvenční pozici.
        if ($nonprofit) {
            (new \MyInvoice\Service\Tax\Nonprofit\NonprofitDppoStatementRows())->append($dom, $root, (new \MyInvoice\Service\Tax\Nonprofit\NonprofitDppoStatementRows())->build($appendix['balance_sheet'], $appendix['income_statement']));
            foreach ($vetaAList as $vetaA) $root->appendChild($vetaA);
        } elseif ($hasAppendix) {
            // VetaUA/UB/UD sestavuje sdílená třída (stejné věty nese DPFO u FO s účetnictvím).
            $statementRows = (new StatementAppendixBuilder())->build(
                $dom,
                (array) $appendix['balance_sheet'],
                (array) $appendix['income_statement'],
            );
            foreach ([...$statementRows['assets'], ...$statementRows['income_statement'], ...$statementRows['liabilities']] as $el) {
                $root->appendChild($el);
            }
            foreach ($vetaAList as $vetaA) {
                $root->appendChild($vetaA);
            }
            $root->appendChild($this->buildVetaUZ(
                $dom,
                (array) ($appendix['settings'] ?? []),
                $supplier,
                $meta,
                $appendix,
                $warnings,
            ));
        } else {
            foreach ($vetaAList as $vetaA) {
                $root->appendChild($vetaA);
            }
        }

        // ── VetaNP — žádost o vrácení přeplatku (§155 DŘ) — poslední věta před Přílohy,
        // staví se jen když z přiznání vyjde přeplatek (viz buildVetaNP).
        $vetaNP = $amending ? null : $this->buildVetaNP($dom, $calc, $warnings);
        if ($vetaNP !== null) {
            $root->appendChild($vetaNP);
        }

        // ── Prilohy/PredepsanaPriloha — SKUTEČNĚ přiložené soubory (dppdp9.xsd:6180),
        // poslední element sekvence. Viz buildPrilohy(): dokládá přílohy účetní závěrky
        // (§39 vyhl. 500/2002 pro Přílohu; §18/2 ZoÚ pro peněžní toky/vlastní kapitál) jako
        // dokumenty, což VetaUA/UB/UD/UZ výše NEDĚLAJÍ (jsou to strukturovaná data, ne
        // dokument). NEŘEŠÍ ale EPO chybu 2602 „Není vložena příloha účetní závěrky" —
        // ověřeno proti zkušebnímu EPO 31. 8. 2026, výtka je se souborem i bez něj identická
        // (DANE-PLAN.md dodatek 13, §13.3) — příčina zůstává neznámá (viz tam),
        // přiložení souborů je i tak samostatně správné.
        foreach (DppoDeductionAppendix::controllers($dom, $calc, $code, $endsIso, $warnings) as $controller) {
            $root->appendChild($controller);
        }
        $prilohy = $this->buildPrilohy($dom, $appendix);
        if ($prilohy !== null) {
            $root->appendChild($prilohy);
        }

        return ['xml' => $dom->saveXML() ?: '', 'warnings' => $warnings, 'epo_form_code' => $code];
    }

    private static function periodDate(string $date): string
    {
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/D', $date, $m) !== 1 || !checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            throw new TaxReturnException('invalid_period', 'Neplatné datum období přiznání DPPO.', 422);
        }
        return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    }

    private function partnershipAppendix(\DOMDocument $dom, array $calc, string $start, string $end, array &$warnings): \DOMElement
    {
        $summary = $calc['summary'];
        $inputs = $calc['deductions'] ?? [];
        $node = $dom->createElement('VetaQ');
        $write = static function (int $row, int $general, int $limited) use ($node): void {
            $node->setAttribute("pr1j_sl_2_r{$row}", (string) $general);
            $node->setAttribute("pr1j_sl_3_r{$row}", (string) $limited);
            $node->setAttribute("pr1j_sl_4_r{$row}", (string) ($general + $limited));
        };
        $write(1, (int) $summary['partners_base'], (int) $summary['base_after_partners']);
        if ($summary['donations_total'] > 0) {
            $limited = (int) $summary['limited_partner_donations'];
            $write(5, (int) $summary['donations_total'] - $limited, $limited);
        }
        foreach ([3 => 'education', 4 => 'rnd', 7 => 'credits'] as $row => $key) {
            $limited = $row === 7 ? (int) $summary['credits_entitlement'] : 0;
            foreach ($inputs[$key . '_periods'] ?? [] as $period) {
                if ($period['starts_on'] === $start && $period['ends_on'] === $end) {
                    $limited = (int) $period['entitlement'];
                }
            }
            $general = $inputs['partner_' . $key] ?? null;
            if ($general === null && $limited > 0) {
                $node->setAttribute("pr1j_sl_3_r{$row}", (string) $limited);
                $warnings[] = "V příloze č. 4 k.s. doplňte podíl komplementářů na ř. $row, včetně případné nuly.";
            } elseif ($general !== null && ($general > 0 || $limited > 0)) {
                $write($row, $general, $limited);
            }
        }
        $warnings[] = 'U k.s. ověřte rozdělení nároků v příloze č. 4. Při zahraničních příjmech doplňte v EPO ř. 2 a 9 a související údaje.';
        return $node;
    }

    /**
     * Mapa appendix klíč → `kod` `PredepsanaPriloha` (dppdp9.xsd:6234, výčet
     * `PP_ZVKAP|PP_UZMUS|PP_PTOK|PP_OPISPUV`). Pořadí v poli = pořadí v dokumentu = pořadí
     * číslování `cislo` (viz buildPrilohy()).
     *
     * Skutečný zadavatelem ručně vyplněný vzor v EPO (ověřený fakt, DANE-PLAN.md)
     * ukázal, že „Příloha v účetní závěrce" patří do PŘEDEPSANÉ přílohy s kódem
     * `PP_OPISPUV` — každý kód odpovídá jednomu řádku v tabulce příloh EPO — NE do obecné
     * přílohy, jak dřív stavěl `ObecnaPriloha` bez kódu. `PP_UZMUS` (účetní závěrka dle
     * mezinárodních účetních standardů) se záměrně NESTAVÍ — IFRS aplikace nepodporuje
     * (private/DANE-PLAN.md, kategorie C) a předstírat sestavenou IFRS závěrku
     * by bylo nepravdivé.
     */
    private const PREDEPSANA_PRILOHA_KODY = [
        'statement_notes_attachment' => 'PP_OPISPUV',
        'cash_flow_attachment'       => 'PP_PTOK',
        'equity_changes_attachment'  => 'PP_ZVKAP',
    ];

    /**
     * `Prilohy/PredepsanaPriloha` — skutečně přiložené soubory (base64), NE strukturovaná
     * data. Zdroj obsahu je `$appendix[...]` dle {@see PREDEPSANA_PRILOHA_KODY} — každý klíč
     * volitelný, sestavuje a kontroluje (kompletnost, limit velikosti — SOUČTOVĚ napříč
     * všemi přílohami) volající {@see \MyInvoice\Service\Tax\Return\TaxReturnService},
     * builder tu žádnou z těch kontrol neopakuje, jen mechanicky sestaví věty v pevném
     * pořadí PREDEPSANA_PRILOHA_KODY. Chybí-li všechny klíče, `Prilohy` se vůbec nepostaví —
     * prázdná/poloprázdná příloha v ostrém podání je horší než žádná.
     *
     * `cislo` (pořadové číslo přílohy) musí být v rámci podání unikátní (XSD) a je
     * PRŮBĚŽNÉ napříč přítomnými přílohami (1, 2, 3, …) bez ohledu na to, které z nich
     * se pro dané období skutečně vygenerovaly — přeskočená příloha (např. „Příloha v
     * účetní závěrce" nekompletní, ale peněžní toky ano) nenechává v číslování mezeru,
     * jen posune číslo těch, co následují.
     *
     * @param array<string,mixed> $appendix volitelně nese klíče z PREDEPSANA_PRILOHA_KODY,
     *   každý {content:string (syrový binární obsah PDF, NE base64), filename:string, label:string}
     */
    private function buildPrilohy(\DOMDocument $dom, array $appendix): ?\DOMElement
    {
        $items = [];
        foreach (self::PREDEPSANA_PRILOHA_KODY as $key => $kod) {
            $items[] = [$kod, $appendix[$key] ?? null];
        }
        return StatementAppendixBuilder::prescribedAttachments($dom, $items);
    }

    /**
     * Rozšíří VetaD o metadata účetní závěrky (spec §5) — jen když appendix skutečně
     * generujeme (aditivní, zpětně kompatibilní).
     *
     * @param array<string,mixed> $category    výstup EntityCategoryService::evaluate()
     * @param array<string,mixed> $settings    výstup AccountingSupplierSettingsRepository::get()
     * @param array<string,mixed> $balanceSheet výstup FinancialStatementService::balanceSheet()
     */
    private function applyAppendixMetaToVetaD(\DOMElement $vetaD, array $category, array $settings, array $balanceSheet): void
    {
        $vetaD->setAttribute('uc_zav', 'A'); // příloha (účetní závěrka) se generuje — vždy „ano"
        $vetaD->setAttribute('audit', !empty($settings['statutory_audit']) ? 'A' : 'N');
        // Účetní vyhláška, dle níž je závěrka sestavena — pro podnikatele 500/2002 Sb.
        // EPO ji vyžaduje vyplněnou, je-li žádost o předání závěrky do sbírky listin
        // (VetaUZ). Bez ní hlásí „Číslo vyhlášky musí být vyplněno" (2736) a „na zvolenou
        // účetní vyhlášku se nevztahuje možnost žádat o předání do sbírky listin" (2798).
        $vetaD->setAttribute('uv_vyhl', '500');

        // Kategorie účetní jednotky podle § 1b zákona o účetnictví. Dřív se plnila jen
        // u mikro ÚJ s odůvodněním, že kódy pro ostatní velikosti nejsou ověřené —
        // jenže schéma je má vypsané přímo v dokumentaci atributu (M/L/S/V) a zkušební
        // EPO bez nich hlásí „Kategorie účetní jednotky musí být vyplněna". Malá,
        // střední a velká ÚJ tedy podávaly přiznání s prázdnou kategorií.
        $katUj = self::entityCategoryCode($category);
        if ($katUj !== null) {
            $vetaD->setAttribute('kat_uj', $katUj);
        }
        // Rozsah rozvahy podle toho, co se SKUTEČNĚ vygenerovalo (scope), ne podle velikosti ÚJ.
        $vetaD->setAttribute('uv_rozsah_rozv', StatementAppendixBuilder::balanceSheetScopeCode($category));
        // uv_rozsah_vzz='P' (plný rozsah) konstantně — appendix generuje VZZ vždy v plném
        // rozsahu bez ohledu na kategorii ÚJ (spec §6.c/§7.c, ověřeno na obou vzorcích).
        $vetaD->setAttribute('uv_rozsah_vzz', 'P');
        // uv_rozsah — souhrnný rozsah účetních výkazů; oba reálně podaná referenční přiznání
        // (ověřeno lokálně mimo repo) ho nesou vždy 'P' vedle rozdílného
        // uv_rozsah_rozv/uv_rozsah_vzz — není to alternativa k nim, EPO chce oba páry
        // vyplněné zároveň.
        $vetaD->setAttribute('uv_rozsah', 'P');

        $dUv = $this->formatDate($balanceSheet['period']['ends_on'] ?? null);
        if ($dUv !== '') {
            $vetaD->setAttribute('d_uv', $dUv);
        }
        $vetaD->setAttribute('uv_mena', 'CZK'); // multi-currency účetnictví zatím nemáme
        $vetaD->setAttribute('uz_dle_mus', 'N'); // IFRS nepodporujeme
        $vetaD->setAttribute('uz_rad', 'T'); // T = řádná závěrka (mimořádná/mezitímní mimo MVP)
        // sam_pr (počet samostatných příloh) se plní JEDNOU, v build() podle $vetaAList —
        // viz komentář tam. Dřív se přepisovalo natvrdo na '0' TADY, což by při appendixu +
        // VetaA přepsalo správný počet zpátky na nulu; proto se tu už nenastavuje vůbec.
    }


    /**
     * VetaUZ — žádost o předání účetní závěrky do sbírky listin veřejného rejstříku
     * (spec §4). Ne totéž jako „co je součástí přiznání" — rozvaha se předává vždy,
     * VZZ jen u ÚJ s povinným auditem (přesné pravidlo pro small/medium bez auditu
     * k ověření, spec §7.g).
     *
     * `pr11_puz` (má se „Příloha účetní závěrky" zahrnout do ŽÁDOSTI o předání do sbírky
     * listin) — rozhodnutí zadavatele 31. 8. 2026: VÝCHOZÍ je ANO (dřívější rozhodnutí
     * v dodatku 13 DANE-PLAN.md — natvrdo 'N' — se tímhle OBRACÍ; reálné podání
     * zadavatele nese `pr11_puz="A"`). Jde o SAMOSTATNOU žádost, aby FÚ tenhle dokument
     * JEŠTĚ NAVÍC přeposlal do sbírky listin veřejného rejstříku MÍSTO toho, aby ho
     * poplatník podal zvlášť u rejstříkového soudu — proto zůstává PŘEBIJITELNÁ (ruční
     * vstup přiznání `puz_to_registry`, viz `TaxReturnService::buildXml()`/`sanitizeInputs()`
     * a FE `IncomeTaxReport.vue`), ne natvrdo zapnutá.
     *
     * Žádost se ale píše 'A' JEN když appendix skutečně nese soubor, kterého se týká
     * (`statement_notes_attachment`, `Prilohy/PredepsanaPriloha` kod=`PP_OPISPUV`) — chtít
     * přeposlat do sbírky listin dokument, který podání vůbec nepřikládá, by bylo věcně
     * nesmyslné a přesně to dřívější experiment (dodatek 13 §13.4, `pr11_puz='A'` bez
     * odpovídajícího počtu příloh) vytklo jako EPO výtku „není přiložen odpovídající počet
     * příloh". Chce-li uživatel žádost, ale příloha není kompletní/přiložená, žádost se
     * NEODEŠLE (bezpečnější než poslat neplatnou) a appendix o tom varuje.
     *
     * `pr11_ppt`/`pr11_pzvk` (přehled peněžních toků / změn vlastního kapitálu) NEJSOU
     * uživatelská volba — kopírují, co appendix SKUTEČNĚ přikládá (`cash_flow_attachment`/
     * `equity_changes_attachment`, řízené `StatementSupplementPolicy::requiredForCategory()`
     * podle §18/2 ZoÚ), stejným principem jako `pr11_puz` výše: žádost musí sedět na
     * přiložený obsah, ne být natvrdo 'N' bez ohledu na to, co appka posílá (dodatek 14).
     *
     * `pr11_uzmus` (IFRS závěrka) zůstává natvrdo 'N' — appka IFRS nepodporuje
     * (`private/DANE-PLAN.md`, kategorie C) a nemá obsah, který by šlo nabídnout.
     *
     * @param array<string,mixed> $settings výstup AccountingSupplierSettingsRepository::get()
     * @param array<string,mixed> $supplier
     * @param array<string,mixed> $meta     smí nést `puz_to_registry` (bool) — ruční přebití
     *   výchozí ANO; chybí-li klíč, bere se výchozí ANO
     * @param array<string,mixed> $appendix smí nést `statement_notes_attachment`/
     *   `cash_flow_attachment`/`equity_changes_attachment` (viz {@see build()})
     * @param list<string>        $warnings
     */
    private function buildVetaUZ(\DOMDocument $dom, array $settings, array $supplier, array $meta, array $appendix, array &$warnings): \DOMElement
    {
        $vetaUZ = $dom->createElement('VetaUZ');
        $vetaUZ->setAttribute('pr11_rozv', 'A');
        $vetaUZ->setAttribute('pr11_vzz', !empty($settings['statutory_audit']) ? 'A' : 'N');

        $hasNotesFile = (string) ($appendix['statement_notes_attachment']['content'] ?? '') !== '';
        $wantsPuz = array_key_exists('puz_to_registry', $meta) ? (bool) $meta['puz_to_registry'] : true;
        if ($wantsPuz && $hasNotesFile) {
            $vetaUZ->setAttribute('pr11_puz', 'A');
        } else {
            $vetaUZ->setAttribute('pr11_puz', 'N');
            if ($wantsPuz && !$hasNotesFile) {
                $warnings[] = 'Byla požadována žádost o předání Přílohy účetní závěrky do sbírky '
                    . 'listin (pr11_puz), ale příloha se k přiznání nepřipojila (nekompletní/nesestavená '
                    . '— viz warning výše) — žádost se do přiznání NEDOSTALA, aby nenesla dokument, který '
                    . 'nemá k čemu odkazovat. Doplňte přílohu a přiznání vygenerujte znovu.';
            }
        }

        $vetaUZ->setAttribute('pr11_ppt', (string) ($appendix['cash_flow_attachment']['content'] ?? '') !== '' ? 'A' : 'N');
        $vetaUZ->setAttribute('pr11_pzvk', (string) ($appendix['equity_changes_attachment']['content'] ?? '') !== '' ? 'A' : 'N');
        $vetaUZ->setAttribute('pr11_uzmus', 'N');
        $email = trim((string) ($supplier['email'] ?? ''));
        if ($email !== '') {
            $vetaUZ->setAttribute('pr11_email', $email);
        }
        return $vetaUZ;
    }

    /**
     * VetaS — příloha K II. oddílu: `poc_zam` (chyba EPO 1704), `kc_dpp_i1` +
     * `cisobr_mena` (chyba EPO 1703). Zjištěno na reálném podání 30. 8. 2026 — builder
     * VetaS dřív vůbec nestavěl.
     *
     * @param array<string,mixed> $meta     smí nést explicitní `poc_zam` (přednost před
     *   settings — volající zná přesné číslo pro dané podání)
     * @param array<string,mixed> $appendix `employees` ({@see \MyInvoice\Service\Accounting\Reports\AverageEmployeesService::forPeriod()}
     *   za účetní období přiznání), bez něj `settings` (AccountingSupplierSettingsRepository::get,
     *   nese `avg_employees`), a `income_statement` (FinancialStatementService::incomeStatement)
     * @param list<string>        $warnings
     */
    private function buildVetaS(\DOMDocument $dom, array $meta, array $appendix, array &$warnings): \DOMElement
    {
        $vetaS = $dom->createElement('VetaS');

        // poc_zam: XSD dokumentace k atributu žádá vyplnění VŽDY, i hodnotou 0 — proto se
        // atribut nikdy nevynechává (na rozdíl od zbytku VetaO/VetaM). Pokyny (tabulka K ř. 2)
        // chtějí údaj z přílohy účetní závěrky zaokrouhlený na celé číslo. Zdroj je společný
        // s kategorizací a přílohou (AverageEmployeesService): údaj období, výchozí údaj firmy,
        // jinak nepotvrzený návrh ze mzdové evidence s varováním. Zadává se v Uzávěrka →
        // Nastavení uzávěrky a výkazů, pole „Průměrný přepočtený počet zaměstnanců".
        $missing = 'Průměrný přepočtený počet zaměstnanců nebyl nalezen — do přiznání '
            . 'se dosadila hodnota 0 (chyba EPO 1704 vyžaduje vyplnění vždy, i nulou). '
            . 'Účetní má hodnotu doplnit v Uzávěrka → Nastavení uzávěrky a výkazů, pole '
            . '„Průměrný přepočtený počet zaměstnanců", a přiznání vygenerovat znovu.';
        if (array_key_exists('poc_zam', $meta)) {
            $pocZam = (int) round((float) $meta['poc_zam']);
        } elseif (is_array($appendix['employees'] ?? null)) {
            $employees = $appendix['employees'];
            if (($employees['value'] ?? null) !== null) {
                $pocZam = AverageEmployeesCalculator::roundForReturn($employees['value']);
                if (is_string($employees['warning'] ?? null) && $employees['warning'] !== '') {
                    $warnings[] = $employees['warning'];
                }
            } else {
                $pocZam = 0;
                $warnings[] = $missing;
            }
        } else {
            $avgEmployees = $appendix['settings']['avg_employees'] ?? null;
            if ($avgEmployees !== null) {
                $pocZam = AverageEmployeesCalculator::roundForReturn($avgEmployees);
            } else {
                $pocZam = 0;
                $warnings[] = $missing;
            }
        }
        $vetaS->setAttribute('poc_zam', (string) max(0, $pocZam));

        // cisobr_mena se plní VŽDY, jakmile VetaS existuje: zkušební EPO 30. 8. 2026
        // vrátilo KRITICKOU chybu „Měna čistého obratu v tabulce K musí být vyplněna"
        // u věty, která nesla jen poc_zam. Měna tedy nevisí na obratu, ale na existenci
        // tabulky K. Multi-currency účetnictví zatím nemáme (shodně s VetaD/uv_mena).
        $vetaS->setAttribute('cisobr_mena', 'CZK');

        if (($meta['accounting_decree'] ?? '') === '504') {
            if (!is_int($meta['net_turnover_annual_kc'] ?? null) || abs($meta['net_turnover_annual_kc']) > 99999999999999) throw new TaxReturnException('nonprofit_dppo_turnover_required', 'Čistý obrat 504 musí pocházet z nativního výpočtu podle § 1d odst. 5 ZoÚ.', 422);
            $vetaS->setAttribute('kc_dpp_i1', (string) $meta['net_turnover_annual_kc']);
            return $vetaS;
        }
        // kc_dpp_i1: jen když je k dispozici VZZ (příloha účetní závěrky).
        $incomeStatement = (array) ($appendix['income_statement'] ?? []);
        if ($incomeStatement !== []) {
            $turnover = NetTurnoverProjection::fromStatementDecimal($incomeStatement);
            if ($turnover['finding'] === null) {
                $period = $incomeStatement['period'] ?? null;
                if (!is_array($period) || !is_string($period['starts_on'] ?? null) || !is_string($period['ends_on'] ?? null)) {
                    $turnover['finding'] = 'net_turnover_period_invalid';
                } else {
                    try {
                        $turnover['amount'] = EntityCategoryPeriodPolicy::annualTurnoverWhole($turnover['amount'], $period['starts_on'], $period['ends_on']);
                    } catch (\InvalidArgumentException) {
                        $turnover['finding'] = 'net_turnover_period_invalid';
                    }
                    if ($turnover['finding'] === null && array_key_exists('as_of', $incomeStatement) && $incomeStatement['as_of'] !== $period['ends_on']) {
                        $turnover['finding'] = 'net_turnover_period_incomplete';
                    }
                    if ($turnover['finding'] === null && (bccomp($turnover['amount'], '99999999999999', 0) > 0 || bccomp($turnover['amount'], '-99999999999999', 0) < 0)) {
                        $turnover['finding'] = 'net_turnover_xml_range';
                    }
                }
            }
            if ($turnover['finding'] === null) {
                $vetaS->setAttribute('kc_dpp_i1', $turnover['amount']);
            } else {
                $warnings[] = 'Roční úhrn čistého obratu (kc_dpp_i1) nebyl vyplněn: '
                    . match ($turnover['finding']) {
                        'net_turnover_conflict' => 'souhrnné údaje čistého obratu ve výsledovce si odporují.',
                        'net_turnover_invalid' => 'souhrnný údaj čistého obratu ve výsledovce není platná částka.',
                        'net_turnover_period_invalid' => 've výsledovce chybí platný začátek nebo konec účetního období pro roční přepočet.',
                        'net_turnover_period_incomplete' => 'výsledovka není sestavena ke konci účetního období.',
                        'net_turnover_xml_range' => 'roční úhrn čistého obratu přesahuje rozsah 14 číslic formuláře.',
                        default => 've výsledovce chybí doložený souhrnný údaj čistého obratu.',
                    }
                    . ' Ověřte výkaz a přiznání vygenerujte znovu; povinné pole EPO 1703 zůstalo prázdné.';
            }
        } else {
            $warnings[] = 'Roční úhrn čistého obratu (kc_dpp_i1) nebyl vyplněn — příloha účetní '
                . 'závěrky (výkaz zisku a ztráty) nebyla k dispozici; EPO to vytkne jako chybu '
                . '1703 „Roční úhrn čistého obratu není naplněn". Ověřte uzavřené účetní období '
                . 'a přiznání vygenerujte znovu.';
        }

        return $vetaS;
    }

    /**
     * VetaE — příloha č. 1 II. oddílu, tabulka a) (§23/3 písm. b) — rozpad výdajů
     * neuznávaných za náklady). Jediný atribut `kc_dpp_a12` musí být shodný s ř. 40
     * II. oddílu (XSD dokumentace, `dppdp9_epo2.xsd`: „Výsledná částka na řádku 13
     * tabulky musí být shodná s částkou na ř. 40 II. oddílu."), jinak zkušební EPO
     * hlásí „Hodnota ř. 40 II. oddílu se nerovná hodnotě celkem přílohy A." Staví se
     * jen když je na ř. 40 nenulová částka (stejné pravidlo jako u `kc_ii50_40` ve
     * VetaO, viz buildVetaO) — žádná prázdná věta naslepo.
     *
     * @param array<string,mixed> $calc výstup DppoReturnCalculator::compute (nese lines)
     */
    private function buildVetaE(\DOMDocument $dom, array $calc): ?\DOMElement
    {
        $line40 = null;
        foreach (($calc['lines'] ?? []) as $line) {
            if ((int) ($line['line'] ?? 0) === 40) {
                $line40 = (int) round((float) $line['value']);
                break;
            }
        }
        if ($line40 === null || $line40 === 0) {
            return null;
        }

        $vetaE = $dom->createElement('VetaE');
        $vetaE->setAttribute('kc_dpp_a12', (string) $line40);

        return $vetaE;
    }

    /**
     * VetaR — zvláštní (textová) příloha k ř. 62 a ř. 160 II. oddílu (§23), jeden řádek na
     * ruční položku z `manual_increase_items_line62` (viz DppoReturnCalculator::compute
     * — už vyfiltrované o paušál dopravy, který jde na ř. 40/VetaE). Bez ní zkušební
     * EPO hlásí „Zvláštní příloha ř. 62 II. odd. není vyplněna." Počet vrácených vět
     * se promítá do VetaD.zvl_pr (viz build()) — žádné položky = žádná VetaR a
     * zvl_pr zůstává 0, ne odhad.
     *
     * @param array<string,mixed> $calc výstup DppoReturnCalculator::compute
     * @return list<\DOMElement>
     */
    private function buildVetaR(\DOMDocument $dom, array $calc, string $amendReason = ''): array
    {
        $items = (array) ($calc['manual_increase_items_line62'] ?? []);
        $elements = [];
        $poradi = 1;
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $text = trim((string) ($item['text'] ?? ''));
            $amount = (float) ($item['amount'] ?? 0);
            if ($text === '' && $amount === 0.0) {
                continue;
            }
            $shown = is_int($item['exact_cents'] ?? null)
                ? number_format($item['exact_cents'] / 100, 2, ',', ' ') . ' Kč'
                : number_format($amount, 0, ',', ' ') . ' Kč';
            $label = $text !== '' ? $text . ' (' . $shown . ')' : $shown;

            $vetaR = $dom->createElement('VetaR');
            $vetaR->setAttribute('c_radku', '62');
            $vetaR->setAttribute('t_prilohy', mb_substr($label, 0, 72)); // XSD maxLength 72
            $vetaR->setAttribute('kod_sekce', '2'); // 2 = II. oddíl (XSD dokumentace)
            $vetaR->setAttribute('poradi', (string) $poradi);
            $elements[] = $vetaR;
            $poradi++;
        }

        // Ruční položky zařazené na řádek, jehož částku pokyny chtějí rozvést na zvláštní
        // příloze (ř. 20, 30, 109-112, 140): jeden řádek přílohy na položku.
        foreach ((array) ($calc['manual_items_line_appendix'] ?? []) as $item) {
            if (!is_array($item) || (float) ($item['amount'] ?? 0) <= 0.0) {
                continue;
            }
            $text = trim((string) ($item['text'] ?? ''));
            $amount = number_format((float) $item['amount'], 0, ',', ' ') . ' Kč';
            $vetaR = $dom->createElement('VetaR');
            $vetaR->setAttribute('c_radku', (string) (int) $item['line']);
            $vetaR->setAttribute('t_prilohy', mb_substr($text !== '' ? $text . ' (' . $amount . ')' : $amount, 0, 72));
            $vetaR->setAttribute('kod_sekce', '2');
            $vetaR->setAttribute('poradi', (string) $poradi);
            $elements[] = $vetaR;
            $poradi++;
        }

        // Ř. 160 (daňová ZC vyřazeného majetku převyšující účetní): pokyny i anotace XSD
        // u kc_ii180_160 chtějí „na zvláštní příloze rozdělení této souhrnné částky podle
        // účtových skupin účtové třídy - náklady" — jeden řádek na skupinu.
        foreach ((array) ($calc['line160_appendix'] ?? []) as $item) {
            if (!is_array($item) || (float) ($item['amount'] ?? 0) <= 0.0) {
                continue;
            }
            $label = 'Úč. skupina ' . (string) ($item['group'] ?? '') . ': daňová ZC vyřaz. majetku nad účetní ('
                . number_format((float) $item['amount'], 0, ',', ' ') . ' Kč)';
            $vetaR = $dom->createElement('VetaR');
            $vetaR->setAttribute('c_radku', '160');
            $vetaR->setAttribute('t_prilohy', mb_substr($label, 0, 72));
            $vetaR->setAttribute('kod_sekce', '2');
            $vetaR->setAttribute('poradi', (string) $poradi);
            $elements[] = $vetaR;
            $poradi++;
        }

        // Ř. 210 a 331: rozčlenění po státech a příjmech ({@see DppoForeignIncome::appendix()}).
        foreach ((array) ($calc['foreign_appendix'] ?? []) as $item) {
            $vetaR = $dom->createElement('VetaR');
            $vetaR->setAttribute('c_radku', (string) (int) $item['line']);
            $vetaR->setAttribute('t_prilohy', mb_substr((string) $item['label'], 0, 72));
            $vetaR->setAttribute('kod_sekce', '2');
            $vetaR->setAttribute('poradi', (string) $poradi);
            $elements[] = $vetaR;
            $poradi++;
        }

        // Důvody dodatečného přiznání (§ 141 odst. 5 DŘ), sekce D.
        foreach (self::textRows($amendReason) as $row) {
            $vetaR = $dom->createElement('VetaR');
            $vetaR->setAttribute('t_prilohy', $row);
            $vetaR->setAttribute('kod_sekce', 'D');
            $vetaR->setAttribute('poradi', (string) $poradi);
            $elements[] = $vetaR;
            $poradi++;
        }

        return $elements;
    }

    /**
     * Volný text rozdělený po slovech do řádků přílohy (XSD: nejvýš 72 znaků na řádek).
     *
     * @return list<string>
     */
    private static function textRows(string $text): array
    {
        $rows = [];
        foreach (preg_split('/\R/u', trim($text)) ?: [] as $paragraph) {
            $row = '';
            foreach (preg_split('/\s+/u', trim($paragraph), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                foreach (mb_str_split($word, 72) as $part) {
                    if ($row !== '' && mb_strlen($row) + 1 + mb_strlen($part) > 72) {
                        $rows[] = $row;
                        $row = '';
                    }
                    $row = $row === '' ? $part : $row . ' ' . $part;
                }
            }
            if ($row !== '') {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /**
     * Tabulka I přílohy č. 1 II. oddílu (VetaN) a její samostatné přílohy po státech (VetaZ).
     *
     * @param array<string,mixed> $calc výstup DppoReturnCalculator::compute (nese foreign_tax_credit)
     * @return array{0:?\DOMElement,1:list<\DOMElement>}
     */
    private function buildForeignTaxCredit(\DOMDocument $dom, array $calc): array
    {
        $table = $calc['foreign_tax_credit'] ?? null;
        if (!is_array($table)) {
            return [null, []];
        }
        $states = [];
        foreach ($table['states'] as $state) {
            $vetaZ = $dom->createElement('VetaZ');
            $vetaZ->setAttribute('zvl_pr_i_k_stat', $state['country']);
            foreach ([1 => 'tax_310', 2 => 'base_220', 3 => 'tax', 4 => 'income', 5 => 'expenses', 6 => 'net', 7 => 'credit'] as $row => $key) {
                if ($state[$key] !== null) {
                    $vetaZ->setAttribute('zvl_pr_i_r' . $row, (string) $state[$key]);
                }
            }
            $states[] = $vetaZ;
        }
        $vetaN = $dom->createElement('VetaN');
        if ($states !== []) {
            $vetaN->setAttribute('poc_zvl_pr_i', (string) count($states));
        }
        foreach (['pr1i_1' => 'full', 'pr1i_2' => 'simple', 'pr1i_3' => 'simple_credit', 'pr1i_4' => 'total', 'kc_dppd17_g17' => 'unused'] as $attr => $key) {
            if ($table[$key] !== 0 || $attr === 'pr1i_4') {
                $vetaN->setAttribute($attr, (string) $table[$key]);
            }
        }
        return [$vetaN, $states];
    }

    /**
     * Atribut VetaF → řádek tabulky B (příloha č. 1 II. oddílu). Ř. 1–7 jsou odpisové
     * skupiny 1–6 (ř. 2 je doplňkový řádek bez vlastního atributu ve výpočtu), ř. 9
     * fotovoltaika § 30b, ř. 10 nehmotný majetek § 32a, ř. 11 úhrn ř. 1–10, ř. 12 účetní
     * odpisy podle § 24/2/v (mimo úhrn).
     */
    public const TABLE_B_ROWS = [
        'kc_dppb1' => 1, 'kc_dppb2' => 3, 'kc_dppb3' => 4, 'kc_dppb4' => 5, 'kc_dppb5' => 6, 'kc_dpp_b_6odsk' => 7, 'kc_dpp_b6' => 8,
        'kc_dpp_b_ohm_30_6' => 9, 'kc_dpp_b_onm' => 10, 'kc_dppb6_b8' => 11, 'kc_dpp_b10' => 12,
    ];

    /** Popisky řádků tabulky B pro porovnání s podaným přiznáním (klíč = atribut VetaF). */
    public const TABLE_B_LABELS = [
        'kc_dppb1' => 'Daňové odpisy – 1. odpisová skupina',
        'kc_dppb2' => 'Daňové odpisy – 2. odpisová skupina',
        'kc_dppb3' => 'Daňové odpisy – 3. odpisová skupina',
        'kc_dppb4' => 'Daňové odpisy – 4. odpisová skupina',
        'kc_dppb5' => 'Daňové odpisy – 5. odpisová skupina',
        'kc_dpp_b_6odsk' => 'Daňové odpisy – 6. odpisová skupina',
        'kc_dpp_b6' => 'Odpisy podle § 30 odst. 4 ve znění do 31. 12. 2007',
        'kc_dpp_b_ohm_30_6' => 'Daňové odpisy fotovoltaiky (§ 30b)',
        'kc_dpp_b_onm' => 'Odpisy nehmotného majetku (§ 32a)',
        'kc_dppb6_b8' => 'Úhrn daňových odpisů (ř. 1–10)',
        'kc_dpp_b10' => 'Účetní odpisy majetku podle § 24 odst. 2 písm. v)',
    ];

    /**
     * Hodnoty tabulky B (atribut VetaF → celé koruny, jen nenulové) z rozpadu daňových odpisů
     * ({@see DppoReturnDataProvider::tableBRow()}): odpisové skupiny 1–6 (včetně mimořádných
     * odpisů § 30a), ř. 9 fotovoltaika § 30b (kc_dpp_b_ohm_30_6), ř. 10 nehmotný majetek
     * § 32a (kc_dpp_b_onm), ř. 11 úhrn ř. 1–10 (kc_dppb6_b8) a ř. 12 účetní odpisy
     * nehmotného majetku pořízeného od roku 2021 (§ 24/2/v, kc_dpp_b10), do ř. 11 nepatří.
     * Sdílí ji XML přiznání i porovnání s podaným přiznáním.
     *
     * kc_dppb6_b8 = ř.11 celkem: zkušební EPO bez něj vytýká „Hodnota ř. 11 Př.1/B
     * II. oddílu není naplněna" i když jsou dílčí řádky 1–10 vyplněné správně. Je to součet
     * UVEDENÝCH řádků v celých korunách (viz TaxFormAmount), ne zaokrouhlený haléřový součet.
     *
     * @param array<string,mixed> $byGroup
     * @return array<string,int>
     */
    public static function tableBValues(array $byGroup): array
    {
        $tangible = (array) ($byGroup['tangible'] ?? []);
        $groupAttr = [1 => 'kc_dppb1', 2 => 'kc_dppb2', 3 => 'kc_dppb3', 4 => 'kc_dppb4', 5 => 'kc_dppb5', 6 => 'kc_dpp_b_6odsk'];
        $values = [];
        foreach ($groupAttr as $group => $attr) {
            $values[$attr] = (int) round((float) ($tangible[$group] ?? 0.0));
        }
        $values['kc_dpp_b_ohm_30_6'] = (int) round((float) ($byGroup['solar_30b'] ?? 0.0));
        $values['kc_dpp_b_onm'] = (int) round((float) ($byGroup['intangible'] ?? 0.0));
        $values['kc_dppb6_b8'] = array_sum($values);
        $values['kc_dpp_b10'] = (int) round((float) ($byGroup['intangible_from_2021'] ?? 0.0));

        return array_filter($values, static fn (int $v): bool => $v !== 0);
    }

    /**
     * VetaF — příloha č. 1 II. oddílu, tabulka B (odpisy hmotného a nehmotného majetku),
     * hodnoty z {@see tableBValues()}. Odpisy hmotného majetku bez odpisové skupiny se
     * promítnout nedají; varování řekne, co doplnit na kartě majetku.
     *
     * @param array<string,mixed> $calc výstup DppoReturnCalculator::compute (nese depreciation_by_group)
     * @param list<string>        $warnings
     */
    private function buildVetaF(\DOMDocument $dom, array $calc, array &$warnings): ?\DOMElement
    {
        $byGroup = (array) ($calc['depreciation_by_group'] ?? []);
        $unclassified = round((float) ($byGroup['unclassified'] ?? 0.0), 2);
        if ($unclassified !== 0.0) {
            $warnings[] = 'Daňové odpisy hmotného majetku ' . number_format($unclassified, 0, ',', ' ')
                . ' Kč nemají na kartě majetku vyplněnou odpisovou skupinu — do přílohy č. 1 II. oddílu '
                . '(tabulka B, VetaF) se nepromítly. Doplňte odpisovou skupinu na kartě majetku; '
                . 'u fotovoltaiky odpisované podle § 30b ji označte na kartě (ř. 9 tabulky B).';
        }

        $values = self::tableBValues($byGroup);
        if ($values === []) {
            return null;
        }
        $vetaF = $dom->createElement('VetaF');
        foreach ($values as $attr => $value) {
            $vetaF->setAttribute($attr, (string) $value);
        }
        return $vetaF;
    }

    /**
     * VetaG — příloha č. 1 II. oddílu, tabulka C: „Odpis pohledávek zahrnovaný do výdajů
     * (nákladů) k dosažení, zajištění a udržení příjmů a zákonné rezervy a zákonné opravné
     * položky vytvářené podle zákona č. 593/1992 Sb., o rezervách" (dále ZoR).
     *
     * MAPOVÁNÍ ATRIBUT → ŘÁDEK TABULKY C. V XSD (`dppdp9_epo2.xsd:1492`) nejsou u VetaG
     * ŽÁDNÉ anotace, takže mapování se dohledávalo z úředního popisu struktury DPPDP9
     * (ADIS EPO, verze 05.01.01 z 21. 10. 2025, sekce „Příloha č.1C II. oddílu",
     * https://adisspr.mfcr.cz/dpr/adis/idpr_pub/epo2_info/popis_struktury_detail.faces?zkratka=DPPDP9)
     * a z Pokynů k tiskopisu 25 5404/1 MFin 5404/1 vzor č. 36, oddíl „K tabulce C.".
     * Zapsané tady, aby to nikdo nemusel zkoumat znovu:
     *
     *   dílčí tabulka a) — vyplňují VŠICHNI poplatníci
     *     ř. 1, 2  neobsazeno (v XSD nemají protějšek)
     *     ř. 3   kc_dpp_c3    OP k pohledávkám za dlužníky v insolvenčním řízení podle §8 — TVORBA v období
     *     ř. 4   kc_dpp_c4    stav zákonných OP podle §8 ke konci období
     *     ř. 5   kc_dpp_c5    stav nepromlčených pohledávek splatných po 31. 12. 1994, k nimž lze tvořit OP podle §8a
     *     ř. 6   kc_dpp_c6    OP k nepromlčeným pohledávkám podle §8a — TVORBA v období
     *     ř. 7   kc_dpp_c7    stav zákonných OP podle §8a ke konci období
     *     ř. 8   kc_op8b      OP k pohledávkám z titulu ručení za celní dluh podle §8b — TVORBA v období
     *     ř. 9   kc_sop8b     stav zákonných OP podle §8b ke konci období
     *     ř. 10  kc_op8c      OP k nepromlčeným pohledávkám podle §8c — TVORBA v období
     *     ř. 11  kc_sop8c     stav zákonných OP podle §8c ke konci období
     *     ř. 12  kc_dpp_c8    úhrn hodnot pohledávek uplatněných jako výdaj podle §24/2/y ZDP
     *   dílčí tabulka b) — jen BANKY (§5)
     *     ř. 13  kc_dpp_c9  · ř. 14 kc_dpp_c10 · ř. 15 kc_dpp_c11 (§5/2/a)
     *     ř. 16  kc_dpp_c12 · ř. 17 kc_dpp_c13 · ř. 18 kc_dpp_c14 (§5/2/b)
     *   dílčí tabulka c) — jen SPOŘITELNÍ A ÚVĚRNÍ DRUŽSTVA a ostatní finanční instituce (§5a)
     *     ř. 19  kc_dpp_c_5a1 · ř. 20 kc_dpp_c_5a2 · ř. 21 kc_dpp_c_5a3 · ř. 22 kc_dpp_c_5a4
     *   dílčí tabulka d) — jen POJIŠŤOVNY (§6)
     *     ř. 23  kc_dpp_c16 · ř. 24 kc_dpp_c17
     *   dílčí tabulka e) — rezerva na opravy hmotného majetku (§7), vyplňují VŠICHNI
     *     ř. 25  kc_dpp_c18   rezerva §7 vytvořená v období
     *     ř. 26  kc_dpp_c19   stav rezerv §7 ke konci období
     *   dílčí tabulka f) — ostatní zákonné rezervy
     *     ř. 27  kc_dpp_c20   rezerva na pěstební činnost §9 — tvorba
     *     ř. 28  kc_dpp_c21   stav rezervy §9 ke konci období
     *     ř. 29  kc_dpp_c22   ostatní rezervy §10 — tvorba
     *   dílčí tabulka g) — rezerva na elektroodpad ze solárních panelů (§11a–11c)
     *     ř. 30  kc_dpp_c30   tvorba · ř. 31 kc_dpp_c31 stav
     *
     * PASTI:
     *   - `kc_dpp_c8` NENÍ řádek 8 (je to ř. 12) a `kc_dpp_c15` v XSD neexistuje —
     *     číslo v názvu atributu se od ř. 8 rozchází s číslem řádku, protože §8b/§8c
     *     dostaly vlastní názvy (`kc_op8b`…).
     *   - Řádky TVORBY (3, 6, 8, 10, 14, 17, 21, 25, 27, 29) NESMÍ být záporné: Pokyny
     *     „Částky vytvořených opravných položek … se týkají pouze jejich tvorby, která se
     *     účtuje na vrub příslušného účtu účtové třídy Náklady. Proto nemohou tyto částky
     *     nabývat záporných hodnot." XSD zápor připouští, kontrola je na nás.
     *   - Řádky 13–22 a 25, 26, 29 se vyplňují JEN v přiznání za zdaňovací období vymezené
     *     v § 3 odst. 1 ZoR (nejméně 12 měsíců, nebo kratší začínající rozhodným dnem fúze).
     *     Za část zdaňovacího období se nevyplňují — proto guard na `typ_zo`/délku období.
     *
     * CO SYSTÉM VYPLNIT NEUMÍ (a proto to nechává PRÁZDNÉ a varuje, místo odhadu):
     *   - tabulky b), c), d) (banky, družstva, pojišťovny) — mimo záběr aplikace,
     *   - ř. 5 (stav pohledávek, k nimž LZE tvořit §8a) — „lze" je právní posouzení
     *     (promlčení, spřízněnost, titul), ne stav účtu,
     *   - řádky §9/§10/§11a–11c — aplikace zná jedinou kontaci zákonné rezervy
     *     (`reserve.repairs.*` = 552/451, ZoR §7), ostatní by musely přijít ručním
     *     zápisem na 451 a systém je od §7 nerozliší.
     *
     * @param array<string,mixed> $calc     výstup DppoReturnCalculator::compute (nese legal_provisions)
     * @param list<string>        $warnings
     * @param string              $zdobdOd  začátek zdaňovacího období (dd.mm.rrrr) — guard §3/1 ZoR
     * @param string              $zdobdDo  konec zdaňovacího období (dd.mm.rrrr)
     */
    private function buildVetaG(\DOMDocument $dom, array $calc, array &$warnings, string $zdobdOd = '', string $zdobdDo = ''): ?\DOMElement
    {
        $p = (array) ($calc['legal_provisions'] ?? []);
        if (($p['has_activity'] ?? false) !== true) {
            return null;
        }

        $vetaG = $dom->createElement('VetaG');
        $any = false;
        $set = static function (string $attr, float $value) use ($vetaG, &$any): void {
            $rounded = max(0, (int) round($value));
            if ($rounded === 0) {
                return;
            }
            $vetaG->setAttribute($attr, (string) $rounded);
            $any = true;
        };

        // ── tabulka a) — zákonné OP k pohledávkám podle paragrafu ────────────
        $bySection = (array) ($p['allowance_by_section'] ?? []);
        $createdAttr = ['8' => 'kc_dpp_c3', '8a' => 'kc_dpp_c6', '8b' => 'kc_op8b', '8c' => 'kc_op8c'];
        $balanceAttr = ['8' => 'kc_dpp_c4', '8a' => 'kc_dpp_c7', '8b' => 'kc_sop8b', '8c' => 'kc_sop8c'];

        if (($p['allowance_split_reliable'] ?? false) === true) {
            foreach ($balanceAttr as $section => $attr) {
                $set($attr, (float) ($bySection[$section] ?? 0.0));
            }
        } elseif ((float) ($p['allowance_balance'] ?? 0.0) > 0.0 || (float) ($p['legal_allowance_created'] ?? 0.0) > 0.0) {
            $unassigned = (float) ($p['allowance_unassigned'] ?? 0.0);
            $warnings[] = $unassigned > 0.0
                ? 'Zákonné opravné položky k pohledávkám za ' . number_format($unassigned, 0, ',', ' ') . ' Kč nemají '
                    . 'určený paragraf zákona o rezervách; do tabulky C přílohy č. 1 II. oddílu (VetaG) se rozpad konečného stavu '
                    . 'nedostal. Doplňte §8 / §8a / §8b / §8c u položek v uzávěrkovém kroku „Opravné položky".'
                : 'Zůstatek opravných položek k pohledávkám (účet 391) je '
                    . number_format((float) ($p['allowance_balance'] ?? 0), 0, ',', ' ') . ' Kč, ale evidence uzávěrkového '
                    . 'kroku „Opravné položky" vysvětluje jen ' . number_format((float) ($p['allowance_declared_total'] ?? 0), 0, ',', ' ') . ' Kč — '
                    . 'rozpad konečného stavu podle paragrafů do tabulky C přílohy č. 1 II. oddílu (VetaG) se nevygeneroval. '
                    . 'Projděte opravné položky v uzávěrce, nebo tabulku C vyplňte ručně.';
        }

        if (($p['allowance_created_split_reliable'] ?? false) === true) {
            foreach ($createdAttr as $section => $attr) {
                $set($attr, (float) (($p['allowance_created_by_section'] ?? $bySection)[$section] ?? 0.0));
            }
        } elseif ((float) ($p['legal_allowance_created'] ?? 0.0) > 0.0) {
            $warnings[] = 'Zákonné opravné položky k pohledávkám se v období tvořily '
                . number_format((float) $p['legal_allowance_created'], 0, ',', ' ') . ' Kč, ale jejich úplný rozpad podle paragrafu chybí v '
                . 'evidenci uzávěrkového kroku „Opravné položky"; '
                . 'řádky TVORBY tabulky C (ř. 3/6/8/10) zůstaly nevyplněné. Doplňte je v přiznání ručně.';
        }

        // ř. 12 — odpis pohledávek uplatněný podle § 24 odst. 2 písm. y) ZDP (účet 546
        // bez analytiky označené jako daňově neuznatelná).
        $set('kc_dpp_c8', (float) ($p['receivable_writeoff_deductible'] ?? 0.0));

        // ── tabulka e) — zákonná rezerva na opravy hmotného majetku (ZoR §7) ──
        // Ř. 25 a 26 se podle Pokynů vyplňují JEN v přiznání za zdaňovací období vymezené
        // v § 3 odst. 1 ZoR (nejméně 12 kalendářních měsíců). Za část zdaňovacího období
        // (§ 38ma ZDP, § 240a a násl. DŘ) tam částka nepatří — proto guard, ne tichý zápis.
        $reserveBalance = (float) ($p['legal_reserve_balance'] ?? 0.0);
        $reserveCreated = (float) ($p['legal_reserve_created'] ?? 0.0);
        if ($reserveBalance > 0.0 || $reserveCreated > 0.0) {
            if (self::isZorTaxPeriod($zdobdOd, $zdobdDo)) {
                $set('kc_dpp_c18', $reserveCreated);
                $set('kc_dpp_c19', $reserveBalance);
                $warnings[] = 'Zákonné rezervy (účet 451) se do tabulky C přílohy č. 1 II. oddílu vykázaly jako rezerva '
                    . 'na opravy hmotného majetku podle § 7 zákona o rezervách (ř. 25/26) — jinou zákonnou rezervu systém '
                    . 'neúčtuje. Jde-li o rezervu podle § 9, § 10 nebo § 11a–11c, přesuňte částku na ř. 27–31 ručně.';
            } else {
                $warnings[] = 'Zdaňovací období je kratší než 12 měsíců, takže ř. 25 a 26 tabulky C přílohy č. 1 '
                    . 'II. oddílu (rezerva na opravy hmotného majetku, § 7 zákona o rezervách) se podle pokynů '
                    . 'nevyplňují — zůstatek účtu 451 (' . number_format($reserveBalance, 0, ',', ' ') . ' Kč) '
                    . 'se do přiznání nepromítl. Ověřte, zda období splňuje § 3 odst. 1 zákona o rezervách.';
            }
        }

        return $any ? $vetaG : null;
    }

    /**
     * Je zdaňovací období „vymezené v § 3 odst. 1 zákona o rezervách", tj. trvá nejméně
     * 12 kalendářních měsíců? Rozhoduje o tom, zda se smí vyplnit ř. 25/26 tabulky C
     * (viz {@see buildVetaG}). Nerozpoznatelný formát datumu se bere jako plné období —
     * builder už na chybějící období varuje jinde a druhé varování by jen zašumělo.
     */
    private static function isZorTaxPeriod(string $zdobdOd, string $zdobdDo): bool
    {
        $from = \DateTimeImmutable::createFromFormat('!d.m.Y', $zdobdOd);
        $to = \DateTimeImmutable::createFromFormat('!d.m.Y', $zdobdDo);
        if ($from === false || $to === false || $to <= $from) {
            return true;
        }
        // Kalendářní rok 01.01.–31.12. JE 12 kalendářních měsíců, přestože `diff` vrací
        // 11 měsíců a 30 dnů — proto se porovnává proti poslednímu dni dvanáctého měsíce,
        // ne přes počet celých měsíců.
        return $to >= $from->modify('+12 months')->modify('-1 day');
    }

    /**
     * VetaA — přehled transakcí se spojenými osobami (§ 23 odst. 7 ZDP, převodní ceny),
     * dppdp9_epo2.xsd:4083, `maxOccurs="unbounded"` — jedna věta na spojenou osobu, žádný
     * atribut v XSD není `use="required"`, ale dokumentace `naz_spojos`/`stat_spojos` nese
     * vlastní kritickou kontrolu ("musí být vyplněn"/"musí být vyplněna") a zákaz duplicitní
     * dvojice (naz_spojos, stat_spojos) — v praxi tedy oba atributy vyplňujeme VŽDY, ne
     * podmíněně. Podklad: {@see DppoReturnDataProvider::relatedPartyAppendix()} (přes
     * DppoReturnCalculator::compute, klíč `related_party_appendix`) — objem transakcí PO
     * PROTISTRANĚ ze stejné množiny dokladů jako `spoj_zahr` (VetaD), aby si příznak a
     * příloha nikdy neodporovaly.
     *
     * Aplikace transakci NEKATEGORIZUJE podle vzoru přílohy (služby/licence/úroky/nájem/
     * úvěry/dlouhodobý majetek/zásoby/pohledávky-závazky/podíly na zisku — 30+ specifických
     * atributů) — na fakturách ani na přijatých dokladech není žádný takový druhový příznak.
     * Jediné pole, které bez odhadu sedí, je katalogové „ostatní transakce" (ost_trans_sl1 =
     * výnos, ost_trans_sl2 = náklad, v tis. Kč jako zbytek VetaA). Bezúplatná plnění (A/N),
     * záruky (A/N), cash-pooling (A/N) a stavy pohledávek/závazků appka neeviduje vůbec —
     * zůstávají v XML prázdné (nikdy '' ani 'N' naslepo, viz DANE-PLAN.md zásada
     * „raději prázdný atribut a varování než odhadnutá hodnota"), varování níže to shrnuje.
     *
     * Dvojice (naz_spojos, stat_spojos) se dedupuje SEM — dva klientské záznamy stejné
     * protistrany (stejný název i stát, např. duplicitně založený kontakt) by jinak porušily
     * XSD kritickou kontrolu proti duplicitám; částky se v tom případě sečtou.
     *
     * @param array<string,mixed> $calc     výstup DppoReturnCalculator::compute (nese related_party_appendix)
     * @param list<string>        $warnings
     * @return list<\DOMElement>
     */
    private function buildVetaA(\DOMDocument $dom, array $calc, array &$warnings): array
    {
        $rows = (array) ($calc['related_party_appendix'] ?? []);
        if ($rows === []) {
            return [];
        }

        $merged = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            $country = strtoupper(trim((string) ($row['country_iso2'] ?? '')));
            if ($name === '' || $country === '') {
                continue;
            }
            $key = mb_strtolower($name) . '|' . $country;
            if (!isset($merged[$key])) {
                $merged[$key] = ['name' => $name, 'country' => $country, 'ic' => '', 'issued' => 0.0, 'received' => 0.0];
            }
            $merged[$key]['issued'] += (float) ($row['issued_total'] ?? 0);
            $merged[$key]['received'] += (float) ($row['received_total'] ?? 0);
            $ic = trim((string) ($row['ic'] ?? ''));
            if ($merged[$key]['ic'] === '' && $ic !== '') {
                $merged[$key]['ic'] = $ic;
            }
        }

        $elements = [];
        foreach ($merged as $partner) {
            $sl1 = $this->toThousands($partner['issued']);
            $sl2 = $this->toThousands($partner['received']);
            if ($sl1 === 0 && $sl2 === 0) {
                continue;
            }
            $vetaA = $dom->createElement('VetaA');
            $vetaA->setAttribute('naz_spojos', mb_substr($partner['name'], 0, 255)); // XSD maxLength 255
            $vetaA->setAttribute('stat_spojos', $partner['country']);
            if ($partner['ic'] !== '') {
                $vetaA->setAttribute('ic_spojos', mb_substr($partner['ic'], 0, 20)); // XSD maxLength 20
            }
            if ($sl1 !== 0) {
                $vetaA->setAttribute('ost_trans_sl1', (string) $sl1);
            }
            if ($sl2 !== 0) {
                $vetaA->setAttribute('ost_trans_sl2', (string) $sl2);
            }
            $elements[] = $vetaA;
        }

        if ($elements !== []) {
            $warnings[] = 'Přehled transakcí se spojenými osobami (VetaA, ' . count($elements) . 'x) nese jen '
                . 'souhrn objemu transakcí za protistranu, rozdělený na výnos/náklad do pole „ostatní '
                . 'transakce" (ost_trans_sl1/sl2) — účetnictví nerozlišuje jednotlivé druhy podle vzoru '
                . 'přílohy (služby, licence, úroky, nájem, úvěry, dlouhodobý majetek, zásoby, '
                . 'pohledávky/závazky, podíly na zisku). Bezúplatná plnění, záruky, cash-pooling a stavy '
                . 'pohledávek/závazků appka neeviduje — tyto atributy zůstávají prázdné. Ověřte a doplňte '
                . 'ručně, je-li to pro danou spojenou osobu relevantní.';
        }

        return $elements;
    }

    /**
     * VetaNP — žádost o vrácení přeplatku (§155 daňového řádu). Staví se JEN když z
     * přiznání vyjde přeplatek (kc_v_4 = -balance_due > 0, viz VetaD výše) — bez ní si
     * poplatník o vrácení přeplatku vůbec nežádá, přeplatek jen zůstane na osobním
     * daňovém účtu. Bankovní spojení bere ze STEJNÉHO zdroje jako platební příkazy
     * ({@see \MyInvoice\Repository\PaymentOrderRepository::payerAccounts} — tabulka
     * `currencies`, výchozí CZK účet), přes {@see DppoReturnDataProvider::bankAccount}.
     * Zahraniční účet (zp_vrac='Z') systém nepodporuje — poplatník ho v appce nevede.
     *
     * @param array<string,mixed> $calc
     * @param list<string>        $warnings
     */
    private function buildVetaNP(\DOMDocument $dom, array $calc, array &$warnings): ?\DOMElement
    {
        $overpayment = (int) round(-(float) ($calc['balance_due'] ?? 0.0));
        if ($overpayment <= 0) {
            return null;
        }

        $account = $calc['bank_account'] ?? null;
        if (!is_array($account) || empty($account['account_number'])) {
            $warnings[] = 'Vznikl přeplatek ' . number_format($overpayment, 0, ',', ' ') . ' Kč, ale v Nastavení '
                . 'firmy chybí výchozí CZK bankovní účet — žádost o jeho vrácení (VetaNP) se do přiznání '
                . 'nedostala. Bez ní si poplatník o vrácení přeplatku nežádá; doplňte účet a přiznání '
                . 'vygenerujte znovu.';
            return null;
        }

        $accountNumber = (string) $account['account_number'];
        $prefix = AccountNumberNormalizer::czechAccountPrefix($accountNumber);
        $base = AccountNumberNormalizer::czechAccountBase($accountNumber);
        $bankCode = AccountNumberNormalizer::canonicalBankCode(
            isset($account['bank_code']) ? (string) $account['bank_code'] : null,
            isset($account['iban']) ? (string) $account['iban'] : null,
        );
        if ($base === null || $bankCode === null) {
            $warnings[] = 'Vznikl přeplatek ' . number_format($overpayment, 0, ',', ' ') . ' Kč, ale výchozí '
                . 'bankovní účet v Nastavení firmy nejde rozebrat na číslo účtu a kód banky — žádost o jeho '
                . 'vrácení (VetaNP) se do přiznání nedostala. Ověřte formát účtu v Nastavení firmy.';
            return null;
        }

        $vetaNP = $dom->createElement('VetaNP');
        $vetaNP->setAttribute('zp_vrac', 'U'); // U = na účet v ČR (zahraniční Z appka nevede)
        if ($prefix !== null) {
            $vetaNP->setAttribute('zvp_pbu', $prefix);
        }
        $vetaNP->setAttribute('zvp_c_komds', $base);
        $vetaNP->setAttribute('zvp_k_bank', $bankCode);
        $bankName = trim((string) ($account['bank_name'] ?? ''));
        if ($bankName !== '') {
            $vetaNP->setAttribute('zvp_naz_bank', mb_substr($bankName, 0, 30)); // XSD maxLength 30
        }
        $vetaNP->setAttribute('kc_preplatek', (string) $overpayment);

        return $vetaNP;
    }

    /** Zaokrouhlení Kč na celé tisíce Kč, stejně jako příloha účetní závěrky. */
    private function toThousands(float $czk): int
    {
        return StatementAppendixBuilder::toThousands($czk);
    }

    /**
     * @param array<string,mixed> $supplier
     * @param array<string,mixed> $representation výstup {@see TaxRepresentationService::at()}
     */
    private function buildVetaP(\DOMDocument $dom, array $supplier, array $representation = ['represented' => false]): \DOMElement
    {
        $vetaP = $dom->createElement('VetaP');

        // Územní pracoviště FÚ. Sdílený EpoSupplierBlockBuilder::fillVetaP() ho plní,
        // tahle vlastní kopie věty P na něj zapomněla — DPH přiznání ho tedy posílá,
        // přiznání k dani z příjmů ne, a zkušební EPO 30. 8. 2026 to vytklo („Číslo
        // územního pracoviště není vyplněno"). Hodnota v databázi přitom byla.
        if (!empty($supplier['workplace_code'])) {
            $vetaP->setAttribute('c_pracufo', (string) $supplier['workplace_code']);
        }
        $dic = EpoSupplierBlockBuilder::normalizeDic($supplier['dic'] ?? null);
        if ($dic !== '') {
            $vetaP->setAttribute('dic', $dic);
        }
        $ic = (string) ($supplier['ic'] ?? '');
        if ($ic !== '') {
            $vetaP->setAttribute('rod_c', $ic); // DPPDP9: IČO se plní do rod_c
        }
        $vetaP->setAttribute('zkrobchjm', (string) ($supplier['company_name'] ?? ''));

        [$ulice, $cpop, $corient] = $this->parseStreet($supplier);
        if ($ulice !== '') {
            $vetaP->setAttribute('ulice', $ulice);
        }
        if ($cpop !== '') {
            $vetaP->setAttribute('c_pop', $cpop);
        }
        if ($corient !== '') {
            $vetaP->setAttribute('c_orient', $corient);
        }
        $vetaP->setAttribute('naz_obce', (string) ($supplier['city'] ?? ''));
        $vetaP->setAttribute('psc', preg_replace('/\s/', '', (string) ($supplier['zip'] ?? '')) ?? '');
        $iso2 = (string) ($supplier['country_iso2'] ?? 'CZ');
        // Stát se vyplňuje JEN u zahraniční právnické osoby — u tuzemské ho zkušební
        // EPO 30. 8. 2026 vytklo jako propustnou chybu 300 („Kód státu vyplňují pouze
        // zahraniční právnické osoby"). Tuzemskému poplatníkovi tedy oba atributy
        // vynecháváme; prázdné se neposílají vůbec, ne jako prázdný řetězec.
        $foreign = $iso2 !== '' && strtoupper($iso2) !== 'CZ';
        if ($foreign) {
            $vetaP->setAttribute('k_stat', $iso2);
        }
        // `stat` = NÁZEV státu z číselníku Země, NE ISO2 kód — to je přesně chyba #201,
        // opravená v EpoSupplierBlockBuilder, ale v téhle větvi přežila: zahraniční
        // subjekt sem dostal 'SK' místo 'SLOVENSKO' a i tuzemský 'Česká republika'
        // místo číselníkového 'ČESKÁ REPUBLIKA'. Číselník je jediný zdroj pravdy;
        // neznámou zemi raději vynecháme (atribut je optional) než poslat neplatnou hodnotu.
        $statName = EpoSupplierBlockBuilder::countryName($iso2);
        if ($foreign && $statName !== null) {
            $vetaP->setAttribute('stat', $statName);
        }

        if (!empty($supplier['phone'])) {
            $vetaP->setAttribute('c_telef', EpoSupplierBlockBuilder::normalizePhone((string) $supplier['phone']));
        }
        // Oprávněná osoba (jednatel) nebo zástupce — pravidlo opr_*/zast_* je
        // sdílené s DPH, KH a SH ({@see EpoSupplierBlockBuilder::fillSignerAttributes()}).
        EpoSupplierBlockBuilder::fillSignerAttributes($vetaP, $supplier, $representation);

        return $vetaP;
    }

    /**
     * @param array<string,mixed> $calc
     * @param string              $zdobdDo konec zdaňovacího období (dd.mm.rrrr) pro d_hospvysl
     */
    private function buildVetaO(\DOMDocument $dom, array $calc, int $year, string $zdobdDo = ''): \DOMElement
    {
        $vetaO = $dom->createElement('VetaO');

        $values = [];
        foreach (($calc['lines'] ?? []) as $line) {
            $values[(int) $line['line']] = (float) $line['value'];
        }

        $line220 = array_key_exists(220, $values) || array_key_exists(200, $values)
            ? (int) round(self::line220($values))
            : null;
        $taxLoss = $line220 !== null && $line220 < 0;

        foreach (self::LINE_ATTR as $lineNo => $attr) {
            if (!array_key_exists($lineNo, $values)) {
                continue;
            }
            if ($taxLoss && in_array($lineNo, self::LOSS_EMPTY, true)) {
                continue;
            }
            $val = (int) round($values[$lineNo]);
            if (in_array($lineNo, [250, 270, 290, 310, 340, 360], true)) {
                $val = max(0, $val);
            }
            if ($val === 0 && !in_array($lineNo, self::ALWAYS, true)) {
                continue;
            }
            // Ř. 340 se při daňové ztrátě vyplní jen s věcnou náplní ř. 331 až 335 (dokumentace
            // XSD k `kc_ii_340`), pak i nulou; bez ní a bez ř. 330 hlásí zkušební EPO „Hodnota
            // ř.340 se nerovná dle vzorce (ř.330+335)". Ř. 360 je při ztrátě nula.
            if ($taxLoss && $lineNo === 340 && $val === 0 && !array_key_exists(331, $values)) {
                continue;
            }
            $vetaO->setAttribute($attr, (string) $val);
        }

        // ř.220 = ř.200 − ř.201 − ř.210; výpočet ho vypisuje jen s náplní ř. 201 nebo 210.
        if ($line220 !== null) {
            $vetaO->setAttribute('kc_ii_220', (string) $line220);
        }
        if (!$taxLoss) {
            $vetaO->setAttribute('kc_ii270_280', (string) (int) round(self::effectiveRate($calc, $year) * 100));
        }

        if (array_key_exists(331, $values)) {
            $vetaO->setAttribute('kc_ii_332', (string) ($calc['summary']['separate_rate_pct'] ?? DppoForeignIncome::SEPARATE_RATE_PCT));
        }

        $line330 = self::controlTaxLine330($values);
        if ($line330 !== null) {
            $vetaO->setAttribute('kc_ii320_330', (string) $line330);
        }
        // d_hospvysl — datum, ke kterému se vztahuje výsledek hospodaření (konec ZO).
        if ($zdobdDo !== '') {
            $vetaO->setAttribute('d_hospvysl', $zdobdDo);
        }

        return $vetaO;
    }

    /** @param array<string,mixed> $calc */
    private static function effectiveRate(array $calc, int $year): float
    {
        $rate = (float) ($calc['summary']['rate'] ?? 0);
        if ($rate <= 0) {
            // Chybějící/nulová sazba ve $calc znamená volajícího, který přeskočil
            // DppoReturnCalculator — dosaď sazbu § 21 ZDP platnou pro dané zdaňovací
            // období z roční sady, ne natvrdo dnešní hodnotu. Začátek období tu není známý, rok je proto označení;
            // výpočet přiznání sazbu dodá vždy, a to podle prvního dne období.
            $rate = self::corporateTaxRateFor($year);
        }

        return $rate;
    }

    /**
     * Kód kategorie účetní jednotky (`kat_uj`, § 1b ZoÚ) podle dokumentace atributu v XSD:
     * M mikro, L malá, S střední, V velká; bez vyhodnocené kategorie null.
     *
     * @param array<string,mixed> $category výstup EntityCategoryService::evaluate()
     */
    private static function entityCategoryCode(array $category): ?string
    {
        return match ((string) ($category['category'] ?? '')) {
            'micro' => 'M',
            'small' => 'L',
            'medium' => 'S',
            'large' => 'V',
            default => null,
        };
    }

    /**
     * Ř. 330 (`kc_ii320_330`) — daň z obecného základu po zápočtu zahraniční daně (ř. 310 − 320),
     * jen když na ř. 220 není ztráta. Sdílí ho porovnání s podaným přiznáním
     * ({@see DppoReconciliationDiffBuilder}), aby obě strany počítaly stejně.
     *
     * @param array<int,float> $values číslo řádku → hodnota výpočtu
     */
    public static function controlTaxLine330(array $values): ?int
    {
        if (!array_key_exists(310, $values) || self::line220($values) < 0) {
            return null;
        }
        return max(0, (int) round($values[310] - ($values[320] ?? 0.0)));
    }

    /**
     * Ř. 220 = ř. 200 − ř. 201 − ř. 210; výpočet ho vypisuje jen, když se od ř. 200 liší.
     *
     * @param array<int,float> $values číslo řádku → hodnota výpočtu
     */
    public static function line220(array $values): float
    {
        return (float) ($values[220] ?? ($values[200] ?? 0.0) - ($values[201] ?? 0.0) - ($values[210] ?? 0.0));
    }

    /**
     * § 21 ZDP sazba DPPO pro dané zdaňovací období — nouzový fallback, kdyby $calc
     * nenesla dopočtenou sazbu (běžně dodá {@see DppoReturnCalculator}). Builder nemá DB
     * závislost, čte proto přímo {@see TaxConstants} (bez admin override z `tax_constants`);
     * rok mimo pokrytou sadu spadne na nejbližší dřívější známý rok, ať fallback nikdy
     * neshodí generování podání výjimkou.
     */
    private static function corporateTaxRateFor(int $year): float
    {
        $years = TaxConstants::availableYears();
        if (!in_array($year, $years, true)) {
            $below = array_filter($years, static fn (int $y): bool => $y < $year);
            $year = $below !== [] ? max($below) : min($years);
        }

        return (float) (TaxConstants::forYear($year)['corporate_tax_rate'] ?? 0.21);
    }

    private function buildLossAppendix(\DOMDocument $dom,array $calc,mixed $card):array
    {
        if($card===null)return[];if(!is_array($card))throw new TaxReturnException('loss_appendix_proof_invalid','Příloha E nemá platný zmrazený podklad.',409);
        $base=(float)($calc['summary']['base_after_partners']??$calc['summary']['base']??0);DppoLossAppendix::verify($card,(float)($calc['summary']['loss_applied']??0),$base<0&&($calc['summary']['loss_deduction_excluded']??false)!==true?round(-$base,2):0.0);if(($card['rows']??[])===[])return[];$elements=[];
        $projection=DppoLossAppendix::xmlProjection($card);if($projection['rows']===[])return[];foreach($projection['rows']as$row){$v=$dom->createElement('VetaV');foreach($row as$name=>$value)$v->setAttribute($name,$value);$elements[]=$v;}
        $total=$dom->createElement('VetaI');foreach($projection['totals']as$name=>$value)$total->setAttribute($name,$value);$elements[]=$total;return$elements;
    }

    /** ISO YYYY-MM-DD → dd.mm.rrrr (EPO dateInMultiFormat, shodně se zdobd_od/do); '' když neplatné. */
    private function formatDate(mixed $v): string
    {
        $s = trim((string) $v);
        if ($s === '') {
            return '';
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($s, 0, 10));
        return $d === false ? '' : $d->format('d.m.Y');
    }

    /**
     * Rozparsuje ulici na [ulice, č.p., č.o.]. Komentář tu dřív tvrdil „Odpovídá logice
     * EpoSupplierBlockBuilder" — což byla shoda náhodou, ne kontrakt; teď tam metoda
     * skutečně DELEGUJE ({@see EpoSupplierBlockBuilder::parseStreet}).
     *
     * @param array<string,mixed> $supplier
     * @return array{0:string,1:string,2:string}
     */
    private function parseStreet(array $supplier): array
    {
        return EpoSupplierBlockBuilder::parseStreet($supplier);
    }
}
