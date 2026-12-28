<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

/**
 * Výpočet přiznání DPPO (II.–V. oddíl DPPDP9) — Epic DP (issue #18).
 *
 * ČISTÁ, testovatelná třída bez DB: vstup = podkladová data (VH, nedaňové náklady,
 * rozdíl odpisů, ZC vyřazeného majetku) + ruční vstupy poplatníka + roční konstanty,
 * výstup = struktura řádků formuláře (číslo řádku → hodnota + zdroj/popis) pro FE
 * náhled i XML builder. Podklady dodává {@see DppoReturnDataProvider}.
 *
 * Každý řádek je v celých korunách a součtové řádky se sčítají ze zaokrouhlených
 * řádků, jak je kontroluje EPO ({@see TaxFormAmount}).
 *
 * Pipeline (§23–§35 ZDP, formulář DPPDP9):
 *   ř.10  VH před zdaněním (Σ 6xx − Σ 5xx mimo 59x)
 *   ř.40  výdaje neuznávané za náklady §25 (nedaňové účty + neuznatelná ZC vyřazení
 *         + účetní ZC vyřazení převyšující daňovou + nabývací cena prodaných podílů nad
 *         příjmy z prodeje §24/2/w + add-back PHM při paušálu na dopravu §24/2/zt)
 *   ř.50  účetní odpisy převyšující daňové (zvýšení základu)
 *   ř.62  ostatní částky zvyšující základ §23 (ruční mimo paušál dopravy)
 *   ř.65/165 kurzové rozdíly v režimu vylučování (§23i, období od 1. 1. 2024)
 *   ř.112 částky podle §23/3 písm. c) — rozpuštění nedaňových rezerv a OP
 *   ř.150 daňové odpisy převyšující účetní (snížení základu)
 *   ř.160 daňové výdaje převyšující účetní náklady §24 (daňová ZC vyřazení převyšující účetní)
 *   ř.162 ostatní částky snižující základ §23 (ruční, včetně paušálu na dopravu §24/2/zt)
 *   ř.170 souhrn částek snižujících výsledek hospodaření (ř. 100–165)
 *   ř.200 základ daně (mezisoučet; může být záporný = daňová ztráta)
 *   ř.210 zahraniční příjmy s metodou vynětí; ř.220 = 200 − 201 − 210
 *   ř.230 odečet ztráty minulých let §34
 *   ř.250 základ snížený o ztrátu
 *   ř.260 odečet darů §20/8 (cap % ze základu)
 *   ř.270 základ zaokrouhlený dolů na celé tisíce Kč
 *   ř.290 daň = základ × sazba §21
 *   ř.300 slevy na dani §35 (zaměstnanci se ZP)
 *   ř.310 daň po slevách
 *   ř.320 zápočet daně zaplacené v zahraničí (§38f); ř.330 = 310 − 320
 *   ř.331–335 samostatný základ daně a daň z něj (§20b, §21/4)
 *   ř.340 celková daňová povinnost (330 + 335)
 *   ř.360 poslední známá daň pro zálohy §38a (ř. 330)
 *   V.    zálohy na další období §38a (prahy 30/150 tis.)
 */
final class DppoReturnCalculator
{
    /** Za textem následuje požadované snížení a limit. */
    public const REDUCTION_EXCEEDED = 'Snížení podle § 20 odst. 7 překračuje zákonný limit po všech odpočtech podle § 34. Požadované snížení / limit v Kč: ';

    /**
     * Explicitní druh ruční položky § 23 — paušální výdaj na dopravu (§ 24/2/zt).
     *
     * Zavedeno proto, že se paušál dosud poznával jen podle TEXTU položky. Heuristika
     * je nespolehlivá v obou směrech a nezařazená položka se tiše vykázala na obecném
     * ř. 62 místo ř. 40 — přiznání tím nemá špatný základ daně, ale špatně
     * vyplněné řádky, čehož si nikdo nevšimne. Paušál sám patří na ř. 162; položka
     * s řádkem 112 (převzaté podání) na něm zůstane.
     */
    public const KIND_FLAT_RATE_TRAVEL = 'flat_rate_travel';

    /** Daň, která se podle § 38b ZDP neplatí (v Kč). */
    private const MINIMUM_TAX = 200;

    /** Řádky, na které lze ruční zvyšující položku zařadit (`line`); bez něj ř. 62. */
    public const INCREASE_ITEM_LINES = [20, 30, 40, 61, 62, 65];

    /** Řádky, na které lze ruční snižující položku zařadit (`line`); bez něj ř. 162. */
    public const DECREASE_ITEM_LINES = [100, 101, 109, 110, 111, 112, 120, 130, 140, 160, 161, 162, 165];

    /** Řádky kurzových rozdílů v režimu vylučování (§ 23i ZDP), jen pro období od 1. 1. 2024. */
    private const FX_EXCLUSION_LINES = [65, 165];
    private const FX_EXCLUSION_FROM = '2024-01-01';

    /** Řádky, jejichž částku pokyny k tiskopisu chtějí rozvést na zvláštní příloze (VetaR). */
    public const ITEM_LINES_WITH_APPENDIX = [20, 30, 109, 110, 111, 112, 140, 160, 162];

    /** Text zvláštní přílohy k ř. 112 za rozpuštění rezerv a OP; i s částkou se vejde do 72 znaků t_prilohy. */
    public const PROVISION_RELEASE_TEXT = 'Rozpuštění nedaňových rezerv a OP (§ 23/3/c/3)';

    /** Text zvláštní přílohy k ř. 30 za přičtené nevyužité snížení: i s částkou „ (999 999 999 999 Kč)“ se vejde do 72 znaků t_prilohy. */
    public const UNUSED_REDUCTION_TEXT = 'Nevyužité snížení základu z min. let (§ 20/7)';

    /**
     * Texty zvláštní přílohy k ř. 109 a 110 neziskového přiznání podle právního základu osvobození v posouzení J6.
     * Sestavení věty připojí „ (částka Kč)“ (až 21 znaků) a t_prilohy připouští 72 znaků: texty mají nejvýš 50 znaků.
     */
    public const EXEMPT_APPENDIX_TEXTS = [
        'zdp_19b_2b_1_3' => 'Bezúplatné příjmy osvobozené (§ 19b/2/b/1-3)',
        'zdp_19_1a_2' => 'Členské příspěvky osvobozené (§ 19/1/a/2)',
        'zdp_19_1r' => 'Výnosy nadační jistiny osvobozené (§ 19/1/r)',
        'zdp_19_1y' => 'Úroky z veřejné sbírky osvobozené (§ 19/1/y)',
    ];

    /** Text přílohy k ř. 109 a 110 u ručně doloženého posouzení, jehož právní základ je volný text. */
    public const EXEMPT_DOCUMENTED_TEXTS = [
        109 => 'Příjmy osvobozené podle § 19b (doložené posouzení)',
        110 => 'Příjmy osvobozené podle § 19 (doložené posouzení)',
    ];

    /** Varování u finálního přiznání z doby, kdy záporné vyloučené příjmy a neuznané náklady zůstávaly na svém řádku (uložené XML se nepřepočítává). */
    public const NEGATIVE_LINE_STORED = 'Finální přiznání má na řádku 40, 100, 101, 109, 110 nebo 120 zápornou částku, kterou pokyny k DPPO nepřipouštějí. Pokud ho teprve budete podávat, vraťte ho do rozpracovaného stavu a znovu finalizujte, aplikace částku převede na řádek 62, z řádku 40 na řádek 162. Pokud už je podané, základ daně se přesunem může lišit jen o zaokrouhlení na koruny. Vyjde-li daň i ztráta stejně, povinnost podat dodatečné přiznání kvůli němu nevzniká, opravit ho ale můžete: ve lhůtě pro podání opravným přiznáním, po ní dodatečným, kterým se mění jen údaje (§ 141 odst. 4 daňového řádu). Vyjdou-li jinak, posuďte dodatečné přiznání podle § 141 odst. 1 a 2.';

    private const LINE62_SOURCE = 'ruční vstupy (mimo paušál dopravy)';

    /** Upozornění u finálního přiznání, jehož uložené XML přílohu k ř. 30 za přičtené nevyužité snížení nemá. */
    public const UNUSED_REDUCTION_APPENDIX_MISSING = 'XML finálního přiznání neobsahuje zvláštní přílohu k ř. 30 za přičtené nevyužité snížení'
        . ' základu (§ 20 odst. 7). Pokud jste přiznání ještě nepodali, vraťte ho do rozpracovaného stavu a znovu finalizujte.';

    /** Popisky řádků, které nesou jen ruční položky s explicitním řádkem. */
    private const ITEM_LINE_LABELS = [
        20 => 'Částky neoprávněně zkracující příjmy a nepeněžní příjmy (§23/3/a/1)',
        30 => 'Částky zvyšující výsledek hospodaření podle §23/3/a (mimo ř. 20 a 40)',
        61 => 'Úprava výsledku hospodaření při vstupu do likvidace (zvýšení)',
        100 => 'Příjmy, které nejsou předmětem daně (§18/2)',
        101 => 'Příjmy veřejně prospěšného poplatníka, které nejsou předmětem daně (§18a/1)',
        109 => 'Příjmy osvobozené od daně (§19b)',
        110 => 'Příjmy osvobozené od daně (§19)',
        111 => 'Částky snižující výsledek hospodaření podle §23/3/b',
        120 => 'Příjmy zdaňované zvláštní sazbou daně vybírané srážkou (§36)',
        130 => 'Příjmy zdaňované v samostatném základu daně (§21/4)',
        140 => 'Částky nezahrnované do základu daně (§23/4)',
        161 => 'Úprava výsledku hospodaření při vstupu do likvidace (snížení)',
        65 => 'Kurzové ztráty v režimu vylučování kurzových rozdílů (§23i)',
        165 => 'Kurzové zisky v režimu vylučování kurzových rozdílů (§23i)',
    ];

    /**
     * @param array<string,mixed> $data   podklady z DppoReturnDataProvider
     * @param array<string,mixed> $inputs ruční vstupy (income_tax_returns.inputs)
     * @param array<string,mixed> $c      roční konstanty (TaxConstantsRepository::forYear)
     * @return array{
     *   lines: list<array{line:int,code:string,label:string,value:float,source:string}>,
     *   tax: float, advances_paid: float, balance_due: float,
     *   next_advances: array{regime:string,count:int,amount:float,total:float,note:string},
     *   summary: array<string,float>,
     *   depreciation_by_group: array{tangible:array<int,float>,intangible:float,intangible_from_2021:float,solar_30b:float,unclassified:float},
     *   related_party_country_flag: 'N'|'T'|'Z'|'A',
     *   related_party_appendix: list<array{name:string,country_iso2:string,ic:?string,issued_total:float,received_total:float}>,
     *   bank_account: array{account_number:?string,bank_code:?string,bank_name:?string,iban:?string}|null,
     *   manual_increase_items_line62: list<array{text:string,amount:float}>,
     *   line160_appendix: list<array{group:string,amount:float}>,
     *   table_a?: list<array{name:string,amount:float}>,
     *   foreign_tax_credit?: array<string,mixed>,
     *   foreign_appendix?: list<array{line:int,label:string}>,
     *   warnings: list<string>
     * }
     */
    public function compute(array $data, array $inputs, array $c): array
    {
        $nonprofit = ($data['accounting_decree'] ?? '500') === '504' ? \MyInvoice\Service\Tax\Nonprofit\NonprofitDppoComputation::validate($data, $inputs) : null;
        if ($nonprofit === null) AccountingDecreeService::assertSupportedDecree((string) ($data['accounting_decree'] ?? '500'));

        $warnings = [];

        // ── Podklady ────────────────────────────────────────────────────────
        $vh = round((float) ($data['vh'] ?? 0), 2);                          // ř.10
        $nonDeductible = round((float) ($data['non_deductible_costs'] ?? 0), 2);
        $disposalResidual = round((float) ($data['disposal_nondeductible_residual'] ?? 0), 2);
        $disposalIncrease = max(0.0, round((float) ($data['disposal_tax_increase'] ?? 0), 2));
        $disposalDecrease = max(0.0, round((float) ($data['disposal_tax_decrease'] ?? 0), 2));
        $depTax = round((float) ($data['depreciation']['tax'] ?? 0), 2);
        $depAcc = round((float) ($data['depreciation']['accounting'] ?? 0), 2);

        // ── Ruční vstupy ────────────────────────────────────────────────────
        // Paušál na dopravu (§24/2/zt): vrácené PHM jsou nedaňový náklad (§25/1/x) → ř. 40,
        // paušál sám podle pokynů ř. 162. Součet pro ř. 200 se tím nemění.
        $manualIncrease = $this->sumItems($inputs['manual_increase_items'] ?? []);
        $manualDecrease = $this->sumItems($inputs['manual_decrease_items'] ?? []);
        $flatRateTravelAddback = min($manualIncrease, $this->sumFlatRateTravelItems($inputs['manual_increase_items'] ?? []));
        // Ruční položky, které SKUTEČNĚ skončí na ř. 62 (viz $line62Reported níže) —
        // tj. bez těch, co paušál dopravy přesouvá na ř. 40 (VetaE). Zdroj pro
        // VetaXmlBuilder::buildVetaR („Zvláštní příloha ř. 62 II. odd.", chyba EPO) —
        // jeden řádek volného textu na položku, ne souhrn, proto se filtruje tady a ne
        // až v builderu (jediné místo, které zná pravidlo paušálu dopravy).
        $line62Items = $this->line62Items($inputs['manual_increase_items'] ?? []);
        $lossCarry = max(0.0, TaxFormAmount::kc((float) ($inputs['loss_carryforward'] ?? 0)));
        // § 34 odst. 3: obecně prospěšná společnost (mimo vysoké školy a poskytovatele
        // zdravotních služeb) daňovou ztrátu neodečítá ani nepřenáší.
        $lossExcluded = LossDeductionEligibility::excluded(isset($data['legal_form']) ? (string) $data['legal_form'] : null, $inputs);
        if ($lossExcluded && $lossCarry > 0.0) {
            $warnings[] = 'Obecně prospěšná společnost nemůže odečíst daňovou ztrátu (§ 34 odst. 3 ZDP); zadaný odečet '
                . number_format($lossCarry, 0, ',', ' ') . ' Kč se neuplatní. Výjimka platí jen pro o.p.s., která je vysokou školou '
                . 'nebo poskytovatelem zdravotních služeb; tu označte u odečtu ztráty.';
        }
        if ($lossExcluded) {
            $lossCarry = 0.0;
        }
        [$donations, $donationWarnings] = $this->resolveDonations($inputs, (float) ($c['donation_min_po'] ?? 2000));
        $donations = TaxFormAmount::kc($donations);
        $warnings = array_merge($warnings, $donationWarnings);
        // Osobní společnost ({@see PartnershipTaxShare}); u neziskové organizace se neuplatní.
        $partnership = $nonprofit === null && is_string($data['partnership'] ?? null) ? (string) $data['partnership'] : null;
        // Celková hodnota darů jde do tabulky G; komanditní společnost z ní smí odečíst jen část
        // připadající na komanditisty (§ 20 odst. 10 ZDP, tabulka J ř. 5 sl. 3).
        $donationsTotal = $donations;
        if ($partnership === PartnershipTaxShare::KS && $donations > 0.0) {
            $limitedShare = 1.0 - PartnershipTaxShare::partnersShare($partnership, $inputs)['share'];
            $donations = TaxFormAmount::kc($donations * $limitedShare);
            $warnings[] = 'Komanditní společnost odečítá dary jen v části připadající na komanditisty (§ 20 odst. 10 ZDP): '
                . number_format($donations, 0, ',', ' ') . ' Kč z ' . number_format($donationsTotal, 0, ',', ' ') . ' Kč.';
        }
        $disabledAvg = max(0.0, (float) ($inputs['disabled_employees_avg'] ?? 0));
        $disabledSevereAvg = max(0.0, (float) ($inputs['disabled_employees_severe_avg'] ?? 0));
        // § 35 odst. 4 ZDP — sleva za zastavenou exekuci (ř. 3 tabulky H, `kc_dpp_f3`).
        // Odvodit z účetnictví nelze: nárok vzniká usnesením exekutora o zastavení exekuce,
        // ne účetním dokladem. Proto ruční vstup.
        $stoppedExecutionCredit = max(0.0, TaxFormAmount::kc((float) ($inputs['stopped_execution_credit'] ?? 0)));
        $advancesPaid = max(0.0, TaxFormAmount::kc((float) ($inputs['tax_paid_advances'] ?? 0)));

        // ── Konstanty ───────────────────────────────────────────────────────
        $rate = (float) ($c['corporate_tax_rate'] ?? 0.21);
        $donationCapPct = self::donationCapPct($c, (string) ($data['period']['ends_on'] ?? ''));
        $creditPerDisabled = (float) ($c['disabled_employee_credit'] ?? 18000);
        $creditPerSevere = (float) ($c['disabled_employee_credit_severe'] ?? 60000);
        $roundBase = (int) ($c['rounding_base_po'] ?? 1000);
        $advLow = (float) ($c['advance_threshold_low'] ?? 30000);
        $advHigh = (float) ($c['advance_threshold_high'] ?? 150000);

        // ── Úpravy základu (§23) ────────────────────────────────────────────
        // Můstek ZC vyřazeného majetku podle pokynů k tiskopisu 25 5404 (vzor pro 2024):
        //   - „K ř. 160 … např. při prodeji hmotného a nehmotného majetku rozdíl, o který
        //     daňová zůstatková cena (§ 29 zákona) převyšuje účetní zůstatkovou cenu" →
        //     daňová ZC vyšší = ř. 160 (se zvláštní přílohou podle účtových skupin nákladů);
        //   - „K ř. 40 … souhrn rozdílů, o které náklady uplatněné v účetnictví převyšují
        //     … daňové výdaje podle § 24 a 25 zákona, s výjimkou rozdílu, o který účetní
        //     odpisy převyšují daňové" → účetní ZC vyšší = ř. 40 (a tím i tabulka A).
        // Ř. 50/150 jsou jen odpisy, ř. 62/162 jen „případy neuvedené na ř. 20 až 61"
        // (resp. 109 až 161) — pro ZC tedy ne. Základ daně to nemění, jen řádky.
        $line40 = self::accountingAdjustments($data)[40];

        // Položky s explicitním řádkem (`line`, typicky převzaté z podaného přiznání) se
        // vykážou na svém řádku místo obecného ř. 62/162; součty ř. 70/170/200 se nemění.
        $increaseByLine = $this->itemsByLine($inputs['manual_increase_items'] ?? [], self::INCREASE_ITEM_LINES, 62);
        $decreaseByLine = $this->itemsByLine($inputs['manual_decrease_items'] ?? [], self::DECREASE_ITEM_LINES, 162);
        $periodStart = (string) ($data['period']['starts_on'] ?? '');
        if ($periodStart !== '' && $periodStart < self::FX_EXCLUSION_FROM
            && (isset($increaseByLine[65]) || isset($decreaseByLine[165]))) {
            $warnings[] = 'Ř. 65 a 165 (vylučování kurzových rozdílů, § 23i ZDP) lze vyplnit až za období započatá '
                . 'od 1. 1. 2024. EPO přiznání s nimi odmítne; přesuňte položky na jiný řádek nebo je odeberte.';
        }
        // Každý řádek formuláře v celých korunách, zaokrouhlený JEDNOU z haléřové hodnoty
        // ({@see TaxFormAmount}); součtové řádky se skládají až z těchto zaokrouhlených
        // řádků. Tiskopis: ř. 70 = 20 + 30 + 40 + 50 + 61 + 62 + 65, ř. 170 = 100 + 101 + 109
        // + 110 + 111 + 112 + 120 + 130 + 140 + 150 + 160 + 161 + 162 + 165, ř. 200 = 10 + 70
        // − 170. Součet v haléřích zaokrouhlený až na konci se od součtu uvedených řádků
        // liší až o korunu a EPO ho odmítne („Hodnota ř.200 se nerovná správné
        // (ř.10+70-170)"). Rozpad paušálu na dopravu tak může posunout základ nejvýš
        // o zaokrouhlení jednotlivých řádků — základ daně JE součtem uvedených řádků.
        $line10 = TaxFormAmount::kc($vh);
        $increaseLines = array_map(TaxFormAmount::kc(...), $increaseByLine);
        $stockRecoveryItems = $data['stock_recovery_items'] ?? [];
        $decreaseLines = array_map(TaxFormAmount::kc(...), $decreaseByLine);
        if ($stockRecoveryItems !== []) {
            $decreaseLines[140] = TaxFormAmount::kc(($decreaseByLine[140] ?? 0.0) + $this->sumItems($stockRecoveryItems));
        }
        $line40Reported = TaxFormAmount::kc($line40 + $flatRateTravelAddback + ($increaseByLine[40] ?? 0.0));
        // ř.50: účetní > daňové → +, ř.150: daňové > účetní → − (táž funkce i pro projekci)
        [50 => $line50, 150 => $line150] = self::depreciationLines($depAcc, $depTax);
        $line62Reported = TaxFormAmount::kc($manualIncrease - $flatRateTravelAddback - array_sum($increaseByLine));
        $line160Reported = TaxFormAmount::kc($disposalDecrease + ($decreaseByLine[160] ?? 0.0));
        $line162Reported = TaxFormAmount::kc($manualDecrease - array_sum($decreaseByLine));
        // Rozpuštění účetních rezerv a OP, jejichž tvorba nebyla daňovým nákladem (§ 23 odst. 3
        // písm. c) bod 3), jde na ř. 112; ř. 40 ho obsahuje v plné výši tvorby ({@see accountingAdjustments()}).
        $provisionRelease = self::accountingAdjustments($data)[112];
        $line112Reported = TaxFormAmount::kc(($decreaseByLine[112] ?? 0.0) + $provisionRelease);
        if ($nonprofit !== null) {
            $n=array_map(static fn(int $cents):float=>TaxFormAmount::kc($cents/100), $nonprofit['line_cents']);
            $line10=$n[10];$line40Reported=$n[40];$line50=$n[50];$line62Reported=$n[62];$line150=$n[150];$line160Reported=$n[160];$line162Reported=$n[162];$line112Reported=$n[112];
            $increaseLines=[20=>$n[20],30=>$n[30],61=>0.0];$decreaseLines=array_intersect_key($n,array_flip([100,101,109,110,111,112,120,130,140,160,161]));
        }
        // Zahraniční příjmy a samostatný základ jen u společnosti: neziskové přiznání má řádky
        // z posouzení a v.o.s. daní příjmy u společníků.
        $foreign = DppoForeignIncome::inputs($inputs);
        if ($foreign !== [] && ($nonprofit !== null || ($data['partnership'] ?? null) === PartnershipTaxShare::VOS)) {
            $warnings[] = $nonprofit !== null
                ? 'Zahraniční příjmy a samostatný základ daně aplikace u neziskového přiznání nevykazuje; doplňte je v EPO.'
                : 'Zahraniční příjmy a samostatný základ daně se u v.o.s. nevykazují, patří do přiznání společníků.';
            $foreign = [];
        }
        $separate = DppoForeignIncome::separate($foreign);
        $line130 = $decreaseLines[130] ?? 0.0;
        $separateIncome = (float) array_sum(array_column($foreign['separate_base_items'] ?? [], 'amount'));
        if ($line130 > 0 && $separate === null) {
            $warnings[] = 'Částka na ř. 130 snižuje obecný základ daně, ale samostatný základ daně je prázdný. '
                . 'Doplňte příjmy v části Zahraniční příjmy a samostatný základ daně, jinak v přiznání chybí daň na ř. 331 až 335.';
        } elseif ($separate !== null && abs($line130 - $separateIncome) >= 1.0) {
            $warnings[] = 'Příjmy v samostatném základu daně (' . number_format($separateIncome, 0, ',', ' ') . ' Kč) se liší od ř. 130 ('
                . number_format($line130, 0, ',', ' ') . ' Kč). Jsou-li příjmy ve výsledku hospodaření, zadejte je i jako snižující položku na ř. 130, '
                . 'jinak se zdaní dvakrát.';
        }
        $line70Reported = $line40Reported + $line50 + $line62Reported
            + array_sum(array_diff_key($increaseLines, [40 => true, 62 => true]));
        $line170Reported = $line150 + $line160Reported + $line162Reported + $line112Reported
            + array_sum(array_diff_key($decreaseLines, [112 => true, 160 => true]));

        // ř.200 základ daně před odečty (může být záporný).
        $base = $line10 + $line70Reported - $line170Reported;
        $line200 = $base;

        // ř.201 a ř.220: osobní společnost ({@see PartnershipTaxShare}): v.o.s. rozděluje celý
        // základ daně (i ztrátu) mezi společníky (§ 18b odst. 1, § 7 odst. 4, § 20 odst. 5 ZDP),
        // k.s. jen část připadající komplementářům (§ 20 odst. 4, § 34 odst. 2). Odečty § 34,
        // dary a daň se počítají až ze zbytku na ř. 220.
        $line201 = $partnership !== null ? PartnershipTaxShare::line201($partnership, $line200, $inputs) : 0.0;
        $line210 = DppoForeignIncome::exempt($foreign);
        $base = $line200 - $line201 - $line210;
        if ($partnership === PartnershipTaxShare::VOS) {
            $warnings[] = 'Veřejná obchodní společnost: základ daně ' . number_format($line200, 0, ',', ' ')
                . ' Kč se celý rozděluje mezi společníky podle podílu na zisku (§ 7 odst. 4 a § 20 odst. 5 ZDP) '
                . 'a daň z příjmů právnických osob ze zisku společnosti nevzniká (§ 18b odst. 1 ZDP). '
                . 'Přiznání k DPPO v.o.s. podávat nemusí (§ 38mb písm. c) ZDP); podíly uveďte v přiznáních společníků.';
        } elseif ($partnership === PartnershipTaxShare::KS) {
            $share = PartnershipTaxShare::partnersShare($partnership, $inputs);
            $warnings[] = 'Komanditní společnost: základ daně se snižuje o část připadající komplementářům '
                . '(' . $this->pct($share['share']) . ' = ' . number_format($line201, 0, ',', ' ') . ' Kč, ř. 201, § 20 odst. 4 ZDP)'
                . ($share['explicit'] ? '.' : ' podle zákonného dělení zisku na polovinu (§ 126 odst. 1 ZOK). '
                    . 'Stanoví-li společenská smlouva jiný podíl komplementářů na zisku, zadejte ho u přiznání.');
        }

        // Položky, které o dopravě mluví, ale za paušál označené nejsou. Systém je zařadit
        // neumí; tiše je vykázat na obecném ř. 62/162 by znamenalo špatně vyplněné přiznání,
        // o kterém se uživatel nedozví.
        $ambiguous = array_merge(
            $this->ambiguousTravelTexts($inputs['manual_increase_items'] ?? []),
            $this->ambiguousTravelTexts($inputs['manual_decrease_items'] ?? []),
        );
        if ($ambiguous !== []) {
            $warnings[] = 'Ruční položky zmiňují dopravu, ale nejsou označené jako paušál '
                . '(§24/2/zt): „' . implode('", „', array_slice($ambiguous, 0, 5)) . '"'
                . (count($ambiguous) > 5 ? ' a další' : '')
                . '. Zvyšující položka se vykáže na obecném ř. 62. Jde-li o PHM vrácené při paušálu, '
                . 'označte ji, ať skončí na ř. 40.';
        }

        if ($base < 0) {
            $warnings[] = 'Základ daně je záporný (daňová ztráta ' . number_format(-$base, 0, ',', ' ')
                . ' Kč) — odečet ztráty §34 se neuplatní a vzniká ztráta k převodu do dalších let.';
        }

        // ř.230 odečet ztráty §34 — max do výše kladného základu
        $lossApplied = $base > 0 ? min($lossCarry, $base) : 0.0;
        if ($lossCarry > 0 && $lossApplied < $lossCarry) {
            $warnings[] = 'Ztráta minulých let se uplatnila jen do výše základu daně; zbytek '
                . number_format($lossCarry - $lossApplied, 0, ',', ' ') . ' Kč zůstává k převodu.';
        }
        $baseAfterLoss = $base - $lossApplied; // ř.250

        // ř.242 odečet na podporu výzkumu a vývoje (§ 34 odst. 4 a § 34a–34e) a ř.243
        // odečet na podporu odborného vzdělávání (§ 34 odst. 4 a § 34f–34h).
        //
        // Výši odpočtu systém spočítat NEMŮŽE — plyne z projektu výzkumu a vývoje, resp.
        // z evidence odborného vzdělávání, které v účetnictví nejsou. Zadává ji poplatník
        // a systém hlídá jen to, co ověřit lze: pořadí a strop podle základu daně.
        // Do doplnění nešla částka zadat vůbec, takže poplatník s VaV projektem platil daň
        // navíc a systém mu odpočet neuměl ani nabídnout.
        //
        // Pořadí je dané anotací XSD u `kc_ii_243`: odborné vzdělávání se odečítá až od
        // základu sníženého mimo jiné o VaV, ne od původního.
        $rndClaimed = max(0.0, TaxFormAmount::kc((float) ($inputs['rnd_deduction'] ?? 0)));
        $rndApplied = min($rndClaimed, max(0.0, $baseAfterLoss));
        if ($rndClaimed > $rndApplied) {
            $warnings[] = 'Odečet na podporu výzkumu a vývoje (ř. 242) se uplatnil jen do výše základu; '
                . 'zbývá ' . number_format($rndClaimed - $rndApplied, 0, ',', ' ') . ' Kč.';
        }
        $baseAfterRnd = $baseAfterLoss - $rndApplied;

        $eduClaimed = max(0.0, TaxFormAmount::kc((float) ($inputs['education_deduction'] ?? 0)));
        $eduApplied = min($eduClaimed, max(0.0, $baseAfterRnd));
        if ($eduClaimed > $eduApplied) {
            $warnings[] = 'Odečet na podporu odborného vzdělávání (ř. 243) se uplatnil jen do výše základu '
                . 'sníženého o ztrátu a o odečet na výzkum a vývoj; zbytek '
                . number_format($eduClaimed - $eduApplied, 0, ',', ' ') . ' Kč se neodečte.';
        }
        $deductions = DppoDeductionAppendix::inputs($inputs);
        if (($rndClaimed > 0 && empty($deductions['rnd_periods'])) || ($eduClaimed > 0 && empty($deductions['education_periods']))) {
            $warnings[] = 'U ř. 242 a 243 doplňte tabulku F podle evidence odpočtů. '
                . 'U nároků z období započatých před rokem 2026 lze zbytek uplatnit v následujících 3 obdobích, '
                . 'u nových nároků z období započatých od roku 2026 v následujících 5 obdobích.';
        }
        $baseAfterDeductions = $baseAfterRnd - $eduApplied;
        $reduction=0;
        if ($nonprofit !== null) {
            $limit=\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoReduction::limit((int)max(0,$baseAfterDeductions),$nonprofit['reduction_band'],$c);
            $reduction=$nonprofit['reduction_claim_kc'];
            if ($reduction>$limit) throw new TaxReturnException('nonprofit_dppo_reduction_exceeded',self::REDUCTION_EXCEEDED.number_format($reduction,0,',',' ').' / '.number_format($limit,0,',',' '),422);
            $nonprofit['reduction_limit_kc']=$limit;
        }


        // ř.260 odečet darů §20/8 — cap % ze základu sníženého podle § 34, tedy nejen
        // o ztrátu, ale i o odečty na VaV a odborné vzdělávání. Dokud odečty § 34 odst. 4
        // neexistovaly, byl `baseAfterLoss` totéž; s nimi už ne.
        $donationCap = $this->donationCap($donationCapPct, $baseAfterDeductions);
        $donationApplied = min($donations, $donationCap);
        if ($donations > $donationApplied) {
            $warnings[] = 'Dary přesahují limit §20/8 (' . (int) round($donationCapPct * 100)
                . ' % základu = ' . number_format($donationCap, 0, ',', ' ') . ' Kč); nadlimit se neodečte.';
        }
        if ($donationApplied > 0) {
            $warnings[] = 'Dary (§20/8) se odečítají od základu daně. Ověřte, že NEJSOU zároveň '
                . 'uplatněny jako daňový náklad — mají být zaúčtovány na nedaňový účet 543 (jinak by se zvýhodnily dvakrát).';
        }

        // ř.270 základ zaokrouhlený dolů na celé tisíce
        $roundedBase = $this->floorTo(max(0.0, $baseAfterDeductions - $donationApplied - $reduction), $roundBase);

        // ř.290 daň
        $taxGross = TaxFormAmount::kc($roundedBase * $rate);

        // ř.300 slevy §35 = úhrn ř. 4 tabulky H (ř.1 zaměstnanci se ZP + ř.2 TZP + ř.3
        // zastavené exekuce §35/4), omezený výší daně na ř. 290.
        $disabledCredit = TaxFormAmount::kc($disabledAvg * $creditPerDisabled);
        $severeDisabledCredit = TaxFormAmount::kc($disabledSevereAvg * $creditPerSevere);
        $creditsEntitlement = $disabledCredit + $severeDisabledCredit + $stoppedExecutionCredit;
        $credits = min($creditsEntitlement, $taxGross);
        if ($creditsEntitlement > $credits) {
            $warnings[] = 'Sleva §35 byla omezena výší daně na ř. 290; neuplatněný nárok činí '
                . number_format($creditsEntitlement - $credits, 0, ',', ' ') . ' Kč.';
        }

        // ř.310 / ř.340 daň po slevách (nezáporná)
        $taxAfterCredits = max(0.0, $taxGross - $credits);
        // ř.320 zápočet zahraniční daně, ř.330 daň z obecného základu, ř.331–335 samostatný základ.
        ['credit' => $foreignCredit, 'table' => $foreignTable] = DppoForeignIncome::credit($foreign, $base, $taxAfterCredits);
        $generalTax = $taxAfterCredits - $foreignCredit;
        $totalTax = $generalTax + ($separate['total'] ?? 0.0);
        if ($foreignTable !== null && $foreignTable['unused'] > 0) {
            $warnings[] = 'Z daně zaplacené v zahraničí se nezapočetlo ' . number_format($foreignTable['unused'], 0, ',', ' ')
                . ' Kč. Za podmínek § 24 odst. 2 písm. ch) ZDP ji lze uplatnit jako náklad v následujícím období.';
        }
        if ($base < 0 && (isset($foreign['foreign_tax_full']) || isset($foreign['foreign_tax_states']))) {
            $warnings[] = 'Při daňové ztrátě se zahraniční daň nezapočítává (ř. 320 se nevyplňuje). Za podmínek § 24 odst. 2 '
                . 'písm. ch) ZDP ji lze uplatnit jako náklad v následujícím období.';
        }
        if ($foreign !== []) {
            $warnings[] = 'Zahraniční příjmy a daň doložte seznamem potvrzení zahraničních správců daně (§ 38f odst. 10 ZDP) '
                . 'a ověřte metodu zamezení dvojího zdanění podle smlouvy s daným státem.';
        }
        if ($nonprofit !== null) {
            $rateDecimal=rtrim(rtrim(number_format($rate,8,'.',''),'0'),'.');$rateDenominator=10**strlen(explode('.',$rateDecimal)[1]??'');$rateNumerator=(int)str_replace('.','',$rateDecimal);
            $nonprofit['saving']=\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoLegalRules::saving((int)max(0,$baseAfterDeductions-$donationApplied),$reduction,(int)$creditsEntitlement,$rateNumerator,$rateDenominator,$roundBase);
            if ($nonprofit['saving']['tax_with_reduction_kc']!==(int)$totalTax) throw new TaxReturnException('nonprofit_dppo_saving_reconciliation_failed','Skutečná daňová úspora nesouhlasí s daní po stejných slevách a zaokrouhlení.',422);
        }


        // FEATURE 1 — projekce závěrkových operací (§DP): pokud podklady nesou nezaúčtované
        // uzávěrkové kroky, dopočti PROJEKTOVANOU daň z projektovaného VH. Posted čísla zůstávají
        // beze změny (kalkulace výše) — projekce je jen náhled „jak to dopadne po uzávěrce“.
        $projection = null;
        $proj = $data['closing_projection'] ?? null;
        if (is_array($proj) && ($proj['is_projection'] ?? false) === true) {
            $vhProjected = round((float) ($proj['vh_projected'] ?? $vh), 2);
            // Projektovaný základ = posted základ posunutý o rozdíl VH a o změnu rozdílu odpisů
            // ř. 50/150 po přičtení nezaúčtovaných odpisů roku (stejná funkce jako u zaúčtovaných);
            // ostatní úpravy §23 se nemění. ř. 10 je i v projekci v celých korunách.
            $pendingDep = (array) ($proj['depreciation'] ?? []);
            $projectedDep = self::depreciationLines(
                round($depAcc + (float) ($pendingDep['accounting'] ?? 0), 2),
                round($depTax + (float) ($pendingDep['tax'] ?? 0), 2),
            );
            $projectedIncreases = $line70Reported + ($projectedDep[50] - $line50);
            $projectedDecreases = $line170Reported + ($projectedDep[150] - $line150);
            $projectedBase = TaxFormAmount::kc($vhProjected) + $projectedIncreases - $projectedDecreases;
            if ($partnership !== null) {
                $projectedBase -= PartnershipTaxShare::line201($partnership, $projectedBase, $inputs);
            }
            $projectedBase220 = $projectedBase - $line210;
            $projectedTax = $this->taxFromBase($projectedBase220, $lossCarry, $donations, $donationCapPct, $rate, $roundBase, $creditsEntitlement, $rndClaimed, $eduClaimed);
            $projectedTax = $projectedTax - DppoForeignIncome::credit($foreign, $projectedBase220, $projectedTax)['credit'] + ($separate['total'] ?? 0.0);
            $projection = [
                'vh_posted' => round($vh, 2),
                'vh_projected' => $vhProjected,
                'projected_increases' => $projectedIncreases,
                'projected_decreases' => $projectedDecreases,
                'projected_base' => $projectedBase,
                'projected_tax' => $projectedTax,
                'is_projection' => true,
                'items' => array_values((array) ($proj['items'] ?? [])),
            ];
        }

        // Doplatek/přeplatek (V. oddíl ř. 4). Daň do 200 Kč se neplatí (§ 38b ZDP), zaplacené zálohy
        // se vracejí celé. Neziskové přiznání doplatek porovnává s uloženým důkazem, proto jen upozornění.
        $taxNotPaid = $totalTax > 0 && $totalTax <= self::MINIMUM_TAX;
        $balanceDue = ($taxNotPaid && $nonprofit === null ? 0.0 : $totalTax) - $advancesPaid;
        if ($taxNotPaid) {
            $warnings[] = 'Daň nepřesahuje ' . self::MINIMUM_TAX . ' Kč, proto se neplatí (§ 38b ZDP). V přiznání na ř. 340 zůstává uvedená.';
        }

        // V. oddíl — zálohy §38a dle poslední známé daňové povinnosti (ř.330, bez daně
        // ze samostatného základu). Splatnosti
        // = 15. den N-tého měsíce ZÁLOHOVÉHO období (období FOLLOWING po tomto), u
        // hospodářského roku posunuté. Kotví se na ZAČÁTEK zálohového období = den PO konci
        // tohoto období (ends_on + 1). U kalendářního i řádného hospodářského roku vyjde
        // stejně jako z počátku období, ale u ZKRÁCENÉHO období (přechod na řádný rok) to
        // správně navazuje na následující řádné období, ne na zkrácený start — jinak by
        // termíny byly posunuté (např. první rok 15. 3.–31. 12. → zálohy chybně od března).
        $startMonth = 1;
        $advanceAnchorKnown = false;
        $periodEnd = (string) ($data['period']['ends_on'] ?? '');
        if ($periodEnd !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $periodEnd) === 1) {
            $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $periodEnd);
            if ($end !== false) {
                $startMonth = (int) $end->modify('+1 day')->format('n');
                $advanceAnchorKnown = true;
            }
        }
        // § 38a odst. 6 ZDP: u zdaňovacího období kratšího či delšího než 12 měsíců se poslední
        // známá daňová povinnost pro zálohy přepočte na 12 měsíců (vydělí počtem měsíců, násobí
        // 12). Týká se zkráceného prvního roku, přechodu na hospodářský rok i prodlouženého
        // prvního období (10. 11. 2026 – 31. 12. 2027 = 14 měsíců).
        $periodMonths = self::periodMonths((string) ($data['period']['starts_on'] ?? ''), $periodEnd);
        $advanceBase = $generalTax;
        if ($periodMonths !== null && $periodMonths !== 12) {
            $advanceBase = round($generalTax / $periodMonths * 12, 2);
        }
        $nextAdvances = $this->advances($advanceBase, $advLow, $advHigh, $startMonth, $c);
        if ($periodMonths !== null && $periodMonths !== 12) {
            $nextAdvances['period_months'] = $periodMonths;
            $nextAdvances['last_known_tax_12m'] = $advanceBase;
            $nextAdvances['note'] .= ' Poslední známá daňová povinnost ' . number_format($generalTax, 0, ',', ' ')
                . ' Kč za ' . $periodMonths . ' měsíců přepočtena na 12 měsíců: '
                . number_format($advanceBase, 0, ',', ' ') . ' Kč (§ 38a odst. 6 ZDP).';
        }
        if (!$advanceAnchorKnown && $nextAdvances['regime'] !== 'none') {
            $warnings[] = 'Splatnosti záloh §38a předpokládají kalendářní rok (15. 3./6./9./12., resp. '
                . '15. 6. a 15. 12.) — účetní období nebylo předáno. U hospodářského roku termíny ověřte.';
        }
        $filingDeadline = trim((string) ($inputs['filing_deadline'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $filingDeadline) === 1) {
            $nextAdvances['filing_deadline'] = $filingDeadline;
            if ($periodEnd !== '' && $filingDeadline <= $periodEnd) {
                $warnings[] = 'Zadaná lhůta pro podání přiznání není po konci období, za které se přiznání podává. '
                    . 'Opravte ji v poli Lhůta pro podání přiznání, řídí se podle ní splatnost doplatku a zálohy dalšího období.';
            }
        }

        // Mezisoučet zvýšení HV se nikdy nevyplňoval, přestože XSD atribut má
        // (kc_ii80_70) a základ se z něj počítá. Zkušební EPO to 30. 8. 2026 vytklo
        // dvakrát: „Řádek 70 II. oddílu není naplněn" a „Hodnota ř.200 se nerovná
        // správné (ř.10+70-170)". Číslo bylo správné, chyběl součtový řádek, na
        // kterém stojí křížová kontrola příjemce. Počítá se výše s ostatními řádky.
        $itemLine = fn (int $n, array $byLine): array => $this->line($n, (string) $n, self::ITEM_LINE_LABELS[$n], $byLine[$n] ?? 0.0, 'ruční vstup s řádkem přiznání');

        $lines = [
            $this->line(10, '10', 'Výsledek hospodaření před zdaněním', $line10, 'deník: Σ 6xx − Σ 5xx (mimo 59x)'),
            $itemLine(20, $increaseLines),
            $itemLine(30, $increaseLines),
            $this->line(40, '40', 'Výdaje neuznávané za náklady (§25)', $line40Reported, 'nedaňové účty + účetní ZC vyřazení převyšující daňovou'
                . ((float) ($data['securities_cost_excess'] ?? 0) > 0 ? ' + nabývací cena prodaných podílů nad příjmy z prodeje (§24/2/w)' : '')
                . ($flatRateTravelAddback > 0 ? ' + add-back PHM při paušálu na dopravu (§24/2/zt)' : '')),
            $this->line(50, '50', 'Účetní odpisy převyšující daňové', $line50, 'rozdíl odpisů (zvýšení)'),
            $itemLine(61, $increaseLines),
            $this->line(62, '62', 'Ostatní částky zvyšující základ (§23)', $line62Reported, $nonprofit === null ? self::LINE62_SOURCE : self::nonprofitLine62Source($nonprofit)),
            $itemLine(65, $increaseLines),
            $this->line(70, '70', 'Souhrn částek zvyšujících výsledek hospodaření', $line70Reported, 'mezisoučet ř. 20–65'),
            $itemLine(100, $decreaseLines),
            $itemLine(101, $decreaseLines),
            $itemLine(109, $decreaseLines),
            $itemLine(110, $decreaseLines),
            $itemLine(111, $decreaseLines),
            $this->line(112, '112', 'Částky snižující výsledek hospodaření podle §23/3 písm. c)', $line112Reported, 'rozpuštění nedaňových rezerv a OP + ruční položky s ř. 112'),
            $itemLine(120, $decreaseLines),
            $itemLine(130, $decreaseLines),
            $itemLine(140, $decreaseLines),
            $this->line(150, '150', 'Daňové odpisy převyšující účetní', $line150, 'rozdíl odpisů (snížení)'),
            $this->line(160, '160', 'Daňové výdaje převyšující účetní náklady (§24)', $line160Reported, 'daňová ZC vyřazeného majetku převyšující účetní'),
            $itemLine(161, $decreaseLines),
            $this->line(162, '162', 'Ostatní částky snižující základ (§23)', $line162Reported, ($nonprofit['bridge']['line_cents'][162] ?? 0) > 0 ? 'daňové posouzení neziskovky' : 'ruční vstupy (včetně paušálu na dopravu §24/2/zt)'),
            $itemLine(165, $decreaseLines),
            $this->line(170, '170', 'Souhrn částek snižujících výsledek hospodaření', $line170Reported, 'mezisoučet ř. 100–165'),
            $this->line(200, '200', 'Základ daně', $line200, 'mezisoučet'),
            $this->line(230, '230', 'Odečet daňové ztráty minulých let (§34)', $lossApplied, 'ruční vstup'),
            $this->line(242, '242', 'Odečet na podporu výzkumu a vývoje (§34/4, §34a–34e)', $rndApplied, 'ruční vstup (projekt VaV)'),
            $this->line(243, '243', 'Odečet na podporu odborného vzdělávání (§34/4, §34f–34h)', $eduApplied, 'ruční vstup'),
            $this->line(250, '250', 'Základ daně snížený o ztrátu a odečty §34', max(0.0, $baseAfterDeductions), 'mezisoučet'),
            $this->line(260, '260', 'Odečet darů (§20/8)', $donationApplied, 'ruční vstup, cap ' . (int) round($donationCapPct * 100) . ' %'),
            $this->line(270, '270', 'Základ daně zaokrouhlený (dolů na tis. Kč)', (float) $roundedBase, 'zaokrouhlení'),
            $this->line(290, '290', 'Daň (' . $this->pct($rate) . ' §21)', $taxGross, 'základ × sazba'),
            $this->line(300, '300', 'Slevy na dani (§35 — zaměstnanci se ZP, zastavené exekuce)', $credits, 'ruční vstup'),
            $this->line(310, '310', 'Daň po slevách', $taxAfterCredits, 'mezisoučet'),
            ...($foreignTable !== null ? [
                $this->line(320, '320', 'Zápočet daně zaplacené v zahraničí (§38f)', $foreignCredit, 'tabulka I, nejvýše ř. 310'),
            ] : []),
            ...($separate !== null ? [
                $this->line(331, '331', 'Samostatný základ daně (§20b), zaokrouhlený na tis. Kč', $separate['base'], 'ruční vstup'),
                $this->line(333, '333', 'Daň ze samostatného základu (' . DppoForeignIncome::SEPARATE_RATE_PCT . ' % §21/4)', $separate['tax'], 'ř. 331 × sazba'),
                $this->line(334, '334', 'Zápočet zahraniční daně na daň ze samostatného základu', $separate['credit'], 'ruční vstup, nejvýše ř. 333'),
                $this->line(335, '335', 'Daň ze samostatného základu po zápočtu', $separate['total'], 'ř. 333 − ř. 334'),
            ] : []),
            $this->line(340, '340', 'Celková daňová povinnost', $totalTax, $separate !== null ? 'ř. 330 + ř. 335' : 'výsledná daň'),
            $this->line(360, '360', 'Poslední známá daň pro stanovení záloh (§38a)', $generalTax, $separate !== null ? 'ř. 340 − ř. 335' : 'ř. 340'),
        ];
        if ($nonprofit !== null) {
            $at=array_search(250,array_column($lines,'line'),true)+1;
            array_splice($lines,$at,0,[$this->line(251,'251','Snížení základu veřejně prospěšného poplatníka (§20/7)',(float)$reduction,'výslovná doložená volba po odečtech§34')]);
        }
        // Ř. 201, 210 a 220 jen s věcnou náplní; jinak je ř. 220 totožný s ř. 200.
        $between = [];
        if ($partnership !== null) {
            $between[] = $this->line(201, '201', $partnership === PartnershipTaxShare::VOS
                ? 'Část základu daně připadající společníkům v.o.s. (§ 7 odst. 4, § 20 odst. 5)'
                : 'Část základu daně připadající komplementářům (§ 20 odst. 4)', $line201, 'podíl společníků na zisku');
        }
        if ($line210 !== 0.0) {
            $between[] = $this->line(210, '210', 'Zahraniční příjmy s metodou vynětí', $line210, 'ruční vstup');
        }
        if ($between !== []) {
            $between[] = $line210 !== 0.0
                ? $this->line(220, '220', 'Základ daně před odečty', $base, 'ř. 200 − ř. 201 − ř. 210')
                : $this->line(220, '220', 'Základ daně po úpravě o část společníků', $base, 'ř. 200 − ř. 201');
            $at = array_search(200, array_column($lines, 'line'), true) + 1;
            array_splice($lines, $at, 0, $between);
        }
        // Řádky ručních položek s explicitním řádkem jen, když na nich něco je - přiznání
        // bez takových položek má výpis řádků beze změny.
        $lines = array_values(array_filter($lines, fn (array $l): bool
            => !isset(self::ITEM_LINE_LABELS[$l['line']]) || $l['value'] !== 0.0));

        $tableA = $nonprofit !== null
            ? DppoNonDeductibleTable::nonprofit($line40Reported)
            : DppoNonDeductibleTable::build($data, $flatRateTravelAddback, $this->line40Items($inputs['manual_increase_items'] ?? []), $line40Reported);

        return [
            'lines' => $lines,
            ...$nonprofit !== null ? ['nonprofit'=>$nonprofit] : [],
            'tax' => $totalTax,
            'advances_paid' => $advancesPaid,
            'balance_due' => $balanceDue,
            'next_advances' => $nextAdvances,
            ...($deductions === [] ? [] : ['deductions' => $deductions]),
            'projection' => $projection,
            // Průchozí podklady z DppoReturnDataProvider pro DppoXmlBuilder (VetaF/VetaD/VetaNP) —
            // kalkulátor je nepočítá, jen je nese dál, aby builder nemusel dostávat $data zvlášť.
            'depreciation_by_group' => (array) ($data['depreciation_by_group'] ?? ['tangible' => [], 'intangible' => 0.0, 'intangible_from_2021' => 0.0, 'solar_30b' => 0.0, 'unclassified' => 0.0]),
            'related_party_country_flag' => (string) ($data['related_party_country_flag'] ?? 'N'),
            'related_party_appendix' => (array) ($data['related_party_appendix'] ?? []),
            'legal_provisions' => (array) ($data['legal_provisions'] ?? LegalProvisionLedgerService::empty()),
            'bank_account' => $data['bank_account'] ?? null,
            'manual_increase_items_line62' => $nonprofit !== null ? self::nonprofitLine62Items($nonprofit['bridge']['line62_items'] ?? [], $line62Reported) : $line62Items,
            'manual_items_line_appendix' => $nonprofit !== null ? self::nonprofitAppendix($nonprofit) : [
                ...$this->lineAppendixItems($inputs),
                ...$stockRecoveryItems,
                ...($provisionRelease > 0.0 ? [['line' => 112, 'text' => self::PROVISION_RELEASE_TEXT, 'amount' => $provisionRelease]] : []),
            ],
            ...($tableA === null || $tableA === [] ? [] : ['table_a' => $tableA]),
            ...($foreignTable === null ? [] : ['foreign_tax_credit' => $foreignTable]),
            ...($foreign === [] ? [] : ['foreign_appendix' => DppoForeignIncome::appendix($foreign)]),
            // Rozpad podle účtových skupin se páruje s haléřovou částkou skupin; je to jen
            // textová příloha, číselně ji EPO proti ř. 160 nekontroluje.
            'line160_appendix' => $this->line160Appendix(
                $data['disposal_decrease_groups'] ?? null,
                $nonprofit !== null ? $line160Reported : $disposalDecrease,
            ),
            'summary' => [
                'rate' => $rate,
                'vh' => $line10,
                'base' => $line200,
                'partnership' => $partnership,
                'partners_base' => $line201,
                'base_after_partners' => $base,
                'rounded_base' => (float) $roundedBase,
                'tax_gross' => $taxGross,
                'credits' => $credits,
                'credits_entitlement' => $creditsEntitlement,
                'disabled_employee_credit_amount' => $disabledCredit,
                'disabled_employee_severe_credit_amount' => $severeDisabledCredit,
                'disabled_employees_avg' => $disabledAvg,
                'disabled_employees_severe_avg' => $disabledSevereAvg,
                'stopped_execution_credit_amount' => $stoppedExecutionCredit,
                'total_tax' => $totalTax,
                'general_tax' => $generalTax,
                ...($separate !== null ? ['separate_rate_pct' => DppoForeignIncome::SEPARATE_RATE_PCT, 'separate_tax' => $separate['total']] : []),
                'balance_due' => $balanceDue,
                'loss_applied' => $lossApplied,
                'loss_deduction_excluded' => $lossExcluded,
                'rnd_applied' => $rndApplied,
                'education_applied' => $eduApplied,
                'donation_applied' => $donationApplied,
                // Celková hodnota darů splňujících minimum § 20 odst. 8 (tabulka G přílohy č. 1).
                'donations_total' => $donationsTotal,
                ...($partnership === PartnershipTaxShare::KS ? ['limited_partner_donations' => $donations] : []),
            ],
            'warnings' => $warnings,
        ];
    }

    /**
     * Ř. 50 a ř. 150 z účetních a daňových odpisů roku, v celých korunách. Jediné místo
     * rozdílu odpisů — zaúčtované odpisy i projekce s nezaúčtovanými jdou touto funkcí.
     *
     * @return array{50:float,150:float}
     */
    public static function depreciationLines(float $accounting, float $tax): array
    {
        return [
            50 => TaxFormAmount::kc(max(0.0, round($accounting - $tax, 2))),
            150 => TaxFormAmount::kc(max(0.0, round($tax - $accounting, 2))),
        ];
    }

    /**
     * Část ř. 40, ř. 112 a ř. 160, kterou přiznání bere z účetnictví a karet majetku (nedaňové účty,
     * můstek ZC vyřazeného majetku, převis nabývací ceny prodaných podílů nad příjmy z prodeje
     * podle § 24/2/w), bez ručních vstupů. Převzetí podaného přiznání
     * ({@see \MyInvoice\Service\Migration\Shared\FiledDppoInputs}) z ř. 40, ř. 112 a ř. 160 přebírá
     * jen zbytek nad ni, jinak by se tatáž částka v základu objevila dvakrát.
     *
     * Ř. 112 nese rozpuštění účetních rezerv a OP nad jejich tvorbou v období (§ 23 odst. 3
     * písm. c) bod 3), které je v ř. 40 obsažené jako přičtení zpět.
     *
     * @param array<string,mixed> $data podklady z DppoReturnDataProvider
     * @return array{40:float,112:float,160:float}
     */
    public static function accountingAdjustments(array $data): array
    {
        return [
            40 => round(
                round((float) ($data['non_deductible_costs'] ?? 0), 2)
                + round((float) ($data['disposal_nondeductible_residual'] ?? 0), 2)
                + max(0.0, round((float) ($data['disposal_tax_increase'] ?? 0), 2))
                + max(0.0, round((float) ($data['securities_cost_excess'] ?? 0), 2)),
                2
            ),
            112 => max(0.0, round((float) ($data['non_deductible_provision_release'] ?? 0), 2)),
            160 => max(0.0, round((float) ($data['disposal_tax_decrease'] ?? 0), 2)),
        ];
    }

    /**
     * Zálohy na daň §38a dle poslední známé daňové povinnosti:
     *  ≤ 30 000 → žádné; 30 000–150 000 → 2 pololetní po 40 %;
     *  > 150 000 → 4 čtvrtletní po 25 %. Záloha zaokrouhlena nahoru na celé stokoruny.
     *
     * @return array{regime:string,count:int,amount:float,total:float,note:string}
     */
    /**
     * Počet měsíců zdaňovacího období pro přepočet záloh (§ 38a odst. 6 ZDP): kalendářní
     * měsíce od měsíce začátku do měsíce konce včetně. Null, když hranice období chybí.
     */
    public static function periodMonths(string $startsOn, string $endsOn): ?int
    {
        if (preg_match('/^(\d{4})-(\d{2})-\d{2}$/', $startsOn, $a) !== 1
            || preg_match('/^(\d{4})-(\d{2})-\d{2}$/', $endsOn, $b) !== 1) {
            return null;
        }
        $months = ((int) $b[1] - (int) $a[1]) * 12 + (int) $b[2] - (int) $a[2] + 1;
        return $months >= 1 ? $months : null;
    }

    private function advances(float $lastTax, float $low, float $high, int $startMonth, array $c): array
    {
        if ($lastTax <= $low) {
            return ['regime' => 'none', 'count' => 0, 'amount' => 0.0, 'total' => 0.0,
                'note' => 'Poslední známá daňová povinnost ≤ ' . number_format($low, 0, ',', ' ') . ' Kč — zálohy se neplatí.'];
        }
        if ($lastTax <= $high) {
            $amount = $this->ceilTo($lastTax * (float) ($c['advance_semiannual_rate'] ?? 0.40), (int) ($c['advance_rounding_step'] ?? 100));
            $due = $this->advanceDueDates($startMonth, (array) ($c['advance_semiannual_months'] ?? [6, 12]));
            return ['regime' => 'semiannual', 'count' => 2, 'amount' => $amount, 'total' => $amount * 2,
                'note' => '2 pololetní zálohy po 40 % (splatné ' . $due . ').'];
        }
        $amount = $this->ceilTo($lastTax * (float) ($c['advance_quarterly_rate'] ?? 0.25), (int) ($c['advance_rounding_step'] ?? 100));
        $due = $this->advanceDueDates($startMonth, (array) ($c['advance_quarterly_months'] ?? [3, 6, 9, 12]));
        return ['regime' => 'quarterly', 'count' => 4, 'amount' => $amount, 'total' => $amount * 4,
            'note' => '4 čtvrtletní zálohy po 25 % (splatné ' . $due . ').'];
    }

    /**
     * Splatnosti záloh §38a = 15. den N-tého měsíce zdaňovacího období. Pro kalendářní
     * rok (startMonth=1) vrací klasické 15. 6. / 15. 12.; pro hospodářský rok posune.
     *
     * @param list<int> $monthsOfPeriod pořadová čísla měsíců období (6=půlrok, 12=konec)
     */
    private function advanceDueDates(int $startMonth, array $monthsOfPeriod): string
    {
        $labels = [];
        foreach ($monthsOfPeriod as $k) {
            $month = (($startMonth - 1 + ($k - 1)) % 12) + 1;
            $labels[] = '15. ' . $month . '.';
        }
        return implode(', ', array_slice($labels, 0, -1))
            . (count($labels) > 1 ? ' a ' : '') . end($labels);
    }

    /**
     * Dary §20/8: PO smí odečíst jen dary, jejichž HODNOTA jednoho daru je alespoň 2 000 Kč.
     * Preferuje se položkový vstup (donation_items: text + amount) — položky pod 2 000 Kč se
     * vyloučí s upozorněním. Bez položek (jen agregát `donations`) minimum nelze spolehlivě
     * ověřit → jen varování k ověření.
     *
     * @param array<string,mixed> $inputs
     * @return array{0:float,1:list<string>}
     */
    private function resolveDonations(array $inputs, float $minDonation): array
    {
        $items = $inputs['donation_items'] ?? null;
        if (is_array($items) && $items !== []) {
            $eligible = 0.0;
            $excludedCount = 0;
            $excludedSum = 0.0;
            foreach ($items as $item) {
                $amount = is_array($item) ? (float) ($item['amount'] ?? 0) : (is_numeric($item) ? (float) $item : 0.0);
                if ($amount <= 0) {
                    continue;
                }
                if ($amount >= $minDonation) {
                    $eligible += $amount;
                } else {
                    $excludedCount++;
                    $excludedSum += $amount;
                }
            }
            $warn = [];
            if ($excludedCount > 0) {
                $warn[] = 'Z darů bylo vyloučeno ' . $excludedCount . ' pod hranicí 2 000 Kč ('
                    . number_format($excludedSum, 0, ',', ' ') . ' Kč) — §20 odst. 8 ZDP odečet daru '
                    . 'nižšího než 2 000 Kč neumožňuje.';
            }
            return [round(max(0.0, $eligible), 2), $warn];
        }

        $agg = max(0.0, round((float) ($inputs['donations'] ?? 0), 2));
        $warn = [];
        if ($agg > 0) {
            $warn[] = 'Dary jsou zadány souhrnnou částkou — ověřte, že žádný jednotlivý dar nebyl pod '
                . '2 000 Kč (§20 odst. 8 ZDP odečet takového daru neumožňuje).';
        }
        return [$agg, $warn];
    }

    /** @param mixed $items @return float */
    private function sumItems(mixed $items): float
    {
        return ManualItemsSum::sum($items);
    }

    /**
     * Součet ručních položek (§23), jejichž text odpovídá paušálnímu výdaji na dopravu
     * §24/2/zt (a jeho protějšku — add-backu PHM, viz kompletní mechanismus v {@see compute()}).
     * Ruční položky nemají typovaný kód, jen volný text — proto detekce dle klíčových slov.
     *
     * @param mixed $items
     */
    private function sumFlatRateTravelItems(mixed $items): float
    {
        if (!is_array($items)) {
            return 0.0;
        }
        $sum = 0.0;
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $amount = (float) ($item['amount'] ?? 0);
            if ($amount <= 0) {
                continue;
            }
            if ($this->isFlatRateTravelItem($item)) {
                $sum += $amount;
            }
        }
        return round(max(0.0, $sum), 2);
    }

    /**
     * Ruční položky §23, které skutečně skončí na ř. 62 (mimo paušál dopravy — ten
     * jde na ř. 40, viz $flatRateTravelAddback v compute()). Vrací jen `{text, amount}`
     * pár na položku (DppoXmlBuilder::buildVetaR z nich staví VetaR — jeden řádek
     * volného textu na položku, XSD max. 72 znaků).
     *
     * @param mixed $items
     * @return list<array{text:string,amount:float}>
     */
    private function line62Items(mixed $items): array
    {
        if (!is_array($items)) {
            return [];
        }
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item) || $this->isFlatRateTravelItem($item)
                || $this->explicitLine($item, self::INCREASE_ITEM_LINES, 62) !== null) {
                continue;
            }
            $amount = round((float) ($item['amount'] ?? 0), 2);
            $text = trim((string) ($item['text'] ?? ''));
            if ($amount <= 0.0 && $text === '') {
                continue;
            }
            $out[] = ['text' => $text, 'amount' => $amount];
        }
        return $out;
    }

    /**
     * Ruční položky zařazené na ř. 40 (mimo PHM při paušálu na dopravu) pro tabulku A.
     *
     * @return list<array{text:string,amount:float}>
     */
    private function line40Items(mixed $items): array
    {
        $out = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (is_array($item) && $this->explicitLine($item, self::INCREASE_ITEM_LINES, 62) === 40) {
                $out[] = ['text' => (string) ($item['text'] ?? ''), 'amount' => round((float) ($item['amount'] ?? 0), 2)];
            }
        }
        return $out;
    }

    /**
     * Explicitní řádek ruční položky, pokud je povolený a liší se od obecného řádku.
     * PHM vrácené při paušálu na dopravu patří vždy na ř. 40; u paušálu samotného (ř. 162)
     * se výslovný řádek respektuje, převzaté podání ho může mít na ř. 112.
     *
     * @param array<string,mixed> $item
     * @param list<int> $allowed
     */
    private function explicitLine(array $item, array $allowed, int $default): ?int
    {
        $line = $item['line'] ?? null;
        if (!is_numeric($line) || ($default === 62 && $this->isFlatRateTravelItem($item))) {
            return null;
        }
        $line = (int) $line;
        return in_array($line, $allowed, true) && $line !== $default ? $line : null;
    }

    /**
     * Součty ručních položek s explicitním řádkem (mimo obecný ř. 62/162).
     *
     * @param list<int> $allowed
     * @return array<int,float>
     */
    private function itemsByLine(mixed $items, array $allowed, int $default): array
    {
        if (!is_array($items)) {
            return [];
        }
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $line = $this->explicitLine($item, $allowed, $default);
            if ($line !== null) {
                $out[$line] = round(($out[$line] ?? 0.0) + (float) ($item['amount'] ?? 0), 2);
            }
        }
        return $out;
    }

    /**
     * Příloha k ř. 62 z daňového posouzení. Řádek se zaokrouhlí jednou z přesného součtu; má-li některá částka haléře,
     * ukáže příloha přesné částky, aby byl součet zřejmý. Samotná storna zúčtování fondu si nechávají dosavadní podobu.
     *
     * @return list<array{line:int,text:string,amount:float,exact_cents?:int}>
     */
    private static function nonprofitLine62Items(array $items, float $reported): array
    {
        $out = self::nonprofitItems($items, 62);
        if (array_diff(array_column($items, 'text'), \MyInvoice\Service\Tax\Nonprofit\NonprofitDppoClassificationBridge::REVERSAL_TEXTS) === []) return $out;
        if ($reported === 0.0) return [];
        $cents = array_column($items, 'amount_cents');
        if (array_filter($cents, static fn (int $amount): bool => $amount % 100 !== 0) === []) return $out;
        return array_map(static fn (array $item, int $amount): array => $item + ['exact_cents' => $amount], $out, $cents);
    }

    /** Původ ř. 62 u neziskovky: částky převedené z daňového posouzení, průkazné ruční úpravy, nebo obojí. */
    private static function nonprofitLine62Source(array $nonprofit): string
    {
        $assessment = $nonprofit['bridge']['line_cents'][62] ?? 0;
        $manual = $nonprofit['line_cents'][62] - $assessment;
        if ($manual === 0) return $assessment === 0 ? self::LINE62_SOURCE : 'daňové posouzení neziskovky';
        return $assessment === 0 ? 'ruční vstupy' : 'daňové posouzení neziskovky + ruční vstupy';
    }

    /**
     * Varování k uloženému finálnímu přiznání, které se už nepřepočítává (detail i stažené XML).
     *
     * @param array<string,mixed> $podklady uložené podklady finálního přiznání
     * @return list<string>
     */
    public static function storedReturnWarnings(array $podklady, string $xml): array
    {
        return [
            ...(self::missesUnusedReductionAppendix($podklady, $xml) ? [self::UNUSED_REDUCTION_APPENDIX_MISSING] : []),
            ...(\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoClassificationBridge::reportsNegativeLine((array) ($podklady['nonprofit_calculation']['data']['nonprofit'] ?? [])) ? [self::NEGATIVE_LINE_STORED] : []),
        ];
    }

    /**
     * Chybí v uloženém XML finálního přiznání zvláštní příloha k ř. 30 za přičtené nevyužité snížení? Přiznání
     * finalizované dřív, než ji aplikace sestavovala, ji nemá a uložené XML se nepřepočítává (uzavřený důkaz).
     *
     * @param array<string,mixed> $podklady uložené podklady finálního přiznání
     */
    public static function missesUnusedReductionAppendix(array $podklady, string $xml): bool
    {
        $addback = $podklady['nonprofit']['unused_reduction_addback_kc'] ?? 0;
        if (!is_int($addback) || $addback <= 0 || $xml === '') return false;
        $dom = \MyInvoice\Service\Xml\SafeXmlLoader::tryLoad($xml);
        if ($dom === null) return false;
        foreach ($dom->getElementsByTagName('VetaR') as $row) {
            if ($row->getAttribute('c_radku') === '30' && str_starts_with($row->getAttribute('t_prilohy'), self::UNUSED_REDUCTION_TEXT)) return false;
        }
        return true;
    }

    /**
     * Zvláštní příloha neziskového přiznání: položky ř. 30 a 140 z mostu (dary přes fond), ř. 162 (záporný úhrn ř. 40) a přičtené nevyužité snížení
     * základu z dřívějších let na ř. 30 (§ 20 odst. 7 ZDP), které pokyny k DPPO chtějí na řádku 30 rozvést stejně.
     * Přičtení je v Kč a jde do průběžného součtu ř. 30 spolu s položkami mostu, takže součet přílohy odpovídá řádku.
     * Rozpis osvobozených příjmů na ř. 109 a 110 doplní {@see nonprofitExemptAppendix()}.
     *
     * @param array<string,mixed> $nonprofit
     * @return list<array{line:int,text:string,amount:float}>
     */
    private static function nonprofitAppendix(array $nonprofit): array
    {
        $items = is_array($nonprofit['bridge']['appendix_items'] ?? null) ? $nonprofit['bridge']['appendix_items'] : [];
        array_push($items, ...self::nonprofitExemptAppendix($nonprofit));
        $addback = $nonprofit['unused_reduction_addback_kc'] ?? 0;
        if (is_int($addback) && $addback > 0) $items[] = ['line' => 30, 'text' => self::UNUSED_REDUCTION_TEXT, 'amount_cents' => $addback * 100];
        // Položky téhož řádku jdou v příloze za sebou (řazení je stabilní, pořadí mostu zůstane).
        usort($items, static fn (mixed $a, mixed $b): int => (int) (is_array($a) ? ($a['line'] ?? 0) : 0) <=> (int) (is_array($b) ? ($b['line'] ?? 0) : 0));
        return self::nonprofitItems($items);
    }

    /**
     * Zvláštní příloha k ř. 109 a 110 neziskového přiznání: pokyny k DPPO chtějí věcnou náplň osvobozených příjmů
     * (§ 19b a § 19 ZDP) rozvést na zvláštní příloze. Rozpis se skládá z uložených řádků mostu (`source_lines`)
     * a jejich posouzení J6 podle právního základu osvobození, bez zásahu do mostu: ten je součástí otisku
     * uložených důkazů 504 a jeho změna by finalizovaná přiznání ukázala jako změněná. Nesedí-li součet skupin
     * na částku řádku (storno zúčtování z dřívějšího roku přesunuté na ř. 62), jde do přílohy jedna položka řádku.
     *
     * @param array<string,mixed> $nonprofit
     * @return list<array{line:int,text:string,amount_cents:int}>
     */
    private static function nonprofitExemptAppendix(array $nonprofit): array
    {
        $sourceLines = $nonprofit['bridge']['source_lines'] ?? null;
        $rows = $nonprofit['assessment']['result']['rows'] ?? null;
        if (!is_array($sourceLines) || !is_array($rows)) return [];
        $byId = [];
        foreach ($rows as $row) {
            if (is_array($row) && is_string($row['id'] ?? null)) $byId[$row['id']] = $row;
        }
        $groups = [];
        foreach ($sourceLines as $source) {
            $line = is_array($source) ? ($source['line'] ?? null) : null;
            if (!in_array($line, [109, 110], true) || !is_int($source['amount_cents'] ?? null)) continue;
            $basis = $byId[$source['source_id'] ?? '']['classification']['legal_basis'] ?? null;
            $text = (is_string($basis) ? (self::EXEMPT_APPENDIX_TEXTS[$basis] ?? null) : null) ?? self::EXEMPT_DOCUMENTED_TEXTS[$line];
            $groups[$line][$text] = ($groups[$line][$text] ?? 0) + $source['amount_cents'];
        }
        $out = [];
        foreach ([109, 110] as $line) {
            $total = $nonprofit['line_cents'][$line] ?? ($nonprofit['bridge']['line_cents'][$line] ?? null);
            if (!is_int($total) || $total <= 0) continue;
            $items = [];
            foreach ($groups[$line] ?? [] as $text => $cents) {
                if ($cents > 0) $items[] = ['line' => $line, 'text' => (string) $text, 'amount_cents' => $cents];
            }
            $out = [...$out, ...(array_sum(array_column($items, 'amount_cents')) === $total
                ? $items : [['line' => $line, 'text' => self::ITEM_LINE_LABELS[$line], 'amount_cents' => $total]])];
        }
        return $out;
    }

    /**
     * Položky zvláštní přílohy z mostu neziskového přiznání (ruční položky nezisková cesta nepřipouští): haléře na Kč.
     *
     * @param mixed $items list<array{line:int,text:string,amount_cents:int}>
     * @param ?int $targetLine řádek přiznání všech položek (ř. 62 u storen z různých řádků), jinak řádek položky
     * @return list<array{line:int,text:string,amount:float}>
     */
    private static function nonprofitItems(mixed $items, ?int $targetLine = null): array
    {
        // Zaokrouhlení na Kč z průběžného součtu cílového řádku přiznání: položky jednoho řádku dají dohromady stejnou
        // částku jako řádek (ten se zaokrouhlí ze součtu haléřů). Průkazné úpravy na tyto řádky nejdou (jen ř. 40, 50, 150).
        $out = [];
        $sum = [];
        $reported = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (!is_array($item) || !is_int($item['amount_cents'] ?? null) || $item['amount_cents'] <= 0) continue;
            $target = $targetLine ?? (int) ($item['line'] ?? 0);
            $sum[$target] = ($sum[$target] ?? 0) + $item['amount_cents'];
            $amount = TaxFormAmount::kc($sum[$target] / 100) - ($reported[$target] ?? 0.0);
            $reported[$target] = ($reported[$target] ?? 0.0) + $amount;
            $out[] = ['line' => (int) ($item['line'] ?? 0), 'text' => (string) ($item['text'] ?? ''), 'amount' => $amount];
        }
        return $out;
    }

    /**
     * Ruční položky na řádcích, které pokyny chtějí rozvést na zvláštní příloze
     * ({@see ITEM_LINES_WITH_APPENDIX}), pro VetaR: řádek, text a částka.
     *
     * @param array<string,mixed> $inputs
     * @return list<array{line:int,text:string,amount:float}>
     */
    private function lineAppendixItems(array $inputs): array
    {
        $out = [];
        $groups = [
            [$inputs['manual_increase_items'] ?? [], self::INCREASE_ITEM_LINES, 62],
            [$inputs['manual_decrease_items'] ?? [], self::DECREASE_ITEM_LINES, 162],
        ];
        foreach ($groups as [$items, $allowed, $default]) {
            if (!is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $line = $this->explicitLine($item, $allowed, $default) ?? $default;
                $amount = round((float) ($item['amount'] ?? 0), 2);
                if (in_array($line, self::ITEM_LINES_WITH_APPENDIX, true) && $amount > 0.0) {
                    $out[] = ['line' => $line, 'text' => trim((string) ($item['text'] ?? '')), 'amount' => $amount];
                }
            }
        }
        return $out;
    }

    /**
     * Zvláštní příloha k ř. 160: „rozdělení této souhrnné částky podle účtových skupin
     * účtové třídy - náklady" (pokyny k DPPO). Skupiny dodává {@see DppoReturnDataProvider}
     * z nákladového účtu vyřazení; bez nich (volající předává jen souhrn) jde celá
     * částka do skupiny 54 (zůstatková cena prodaného a vyřazeného majetku).
     *
     * @return list<array{group:string,amount:float}>
     */
    private function line160Appendix(mixed $groups, float $total): array
    {
        if ($total <= 0.0) {
            return [];
        }
        $out = [];
        if (is_array($groups)) {
            ksort($groups);
            foreach ($groups as $group => $amount) {
                $amount = round((float) $amount, 2);
                if ($amount > 0.0) {
                    $out[] = ['group' => (string) $group, 'amount' => $amount];
                }
            }
        }
        if ($out === [] || abs(array_sum(array_column($out, 'amount')) - $total) >= 0.01) {
            return [['group' => '54', 'amount' => $total]];
        }
        return $out;
    }

    /**
     * Je položka paušálním výdajem na dopravu (§ 24/2/zt)?
     *
     * PŘEDNOST má explicitní `kind`. Rozpoznávání podle TEXTU zůstává jen jako fallback
     * pro položky zadané dřív (a přes API bez `kind`) — je nespolehlivé v obou směrech:
     * „paušál na dopravu vozidla" projde, ale „krácený výdaj na automobil dle zt" ne,
     * a naopak text s oběma slovy může být něco úplně jiného. Chybné zařazení nemění
     * základ daně, ale vykáže částku na jiném řádku přiznání, než na kterém být má.
     *
     * @param array<string,mixed> $item
     */
    private function isFlatRateTravelItem(array $item): bool
    {
        if (($item['kind'] ?? null) === self::KIND_FLAT_RATE_TRAVEL) {
            return true;
        }
        // Explicitně jiný druh položky heuristiku VYPÍNÁ — jinak by text „paušál na
        // dopravu" přebil vědomé zařazení účetní.
        if (!empty($item['kind'])) {
            return false;
        }

        return $this->matchesFlatRateTravelText((string) ($item['text'] ?? ''));
    }

    /** Klíčová slova „paušál" + „doprav" (diakritiku nezávisle) — pokrývá oba směry §24/2/zt. */
    private function matchesFlatRateTravelText(string $text): bool
    {
        return self::looksLikeFlatRateTravel($text);
    }

    /**
     * Text mluví o paušálním výdaji na dopravu (§ 24/2/zt). Sdílí ho převzetí podaného
     * přiznání, které podle textu zvláštní přílohy k ř. 112 nebo 162 pozná, zda jde o paušál.
     */
    public static function looksLikeFlatRateTravel(string $text): bool
    {
        $folded = strtr(mb_strtolower($text, 'UTF-8'), [
            'á' => 'a', 'č' => 'c', 'ď' => 'd', 'é' => 'e', 'ě' => 'e', 'í' => 'i', 'ň' => 'n',
            'ó' => 'o', 'ř' => 'r', 'š' => 's', 'ť' => 't', 'ú' => 'u', 'ů' => 'u', 'ý' => 'y', 'ž' => 'z',
        ]);
        return str_contains($folded, 'pausal') && str_contains($folded, 'doprav');
    }

    /**
     * Položky, které o dopravě mluví, ale za paušál označené nejsou. Systém je zařadit
     * neumí — a mlčet by znamenalo tiše je vykázat na obecném ř. 62.
     *
     * @param mixed $items
     * @return list<string>
     */
    private function ambiguousTravelTexts(mixed $items): array
    {
        if (!is_array($items)) {
            return [];
        }
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item) || $this->isFlatRateTravelItem($item)) {
                continue;
            }
            $text = (string) ($item['text'] ?? '');
            $folded = $this->foldCzechDiacritics(mb_strtolower($text, 'UTF-8'));
            if ($text !== '' && (str_contains($folded, 'doprav') || str_contains($folded, 'vozidl')
                || str_contains($folded, 'automobil') || str_contains($folded, 'phm'))) {
                $out[] = $text;
            }
        }

        return $out;
    }

    private function foldCzechDiacritics(string $s): string
    {
        static $map = [
            'á' => 'a', 'č' => 'c', 'ď' => 'd', 'é' => 'e', 'ě' => 'e', 'í' => 'i', 'ň' => 'n',
            'ó' => 'o', 'ř' => 'r', 'š' => 's', 'ť' => 't', 'ú' => 'u', 'ů' => 'u', 'ý' => 'y', 'ž' => 'z',
        ];
        return strtr($s, $map);
    }

    /**
     * Daň ze základu daně (ř.200) shodným řetězcem jako posted větev: odečet ztráty §34 →
     * odečty §34/4 (VaV, odborné vzdělávání) → odečet darů §20/8 (cap % ze základu
     * sníženého podle §34) → zaokrouhlení na tis. → sazba §21 → slevy §35.
     * Používá se pro PROJEKTOVANOU daň (Feature 1) z projektovaného základu.
     *
     * Řetězec MUSÍ zůstat shodný s hlavní větví — jinak by se projekce a skutečný výpočet
     * rozešly přesně u poplatníka, který odečty §34/4 uplatňuje.
     */
    private function taxFromBase(
        float $base,
        float $lossCarry,
        float $donations,
        float $donationCapPct,
        float $rate,
        int $roundBase,
        float $creditsEntitlement,
        float $rndDeduction = 0.0,
        float $educationDeduction = 0.0,
    ): float {
        $lossApplied = $base > 0 ? min($lossCarry, $base) : 0.0;
        $baseAfterLoss = $base - $lossApplied;
        $rndApplied = min(max(0.0, $rndDeduction), max(0.0, $baseAfterLoss));
        $baseAfterRnd = $baseAfterLoss - $rndApplied;
        $eduApplied = min(max(0.0, $educationDeduction), max(0.0, $baseAfterRnd));
        $baseAfterDeductions = $baseAfterRnd - $eduApplied;
        $donationCap = $this->donationCap($donationCapPct, $baseAfterDeductions);
        $donationApplied = min($donations, $donationCap);
        $roundedBase = $this->floorTo(max(0.0, $baseAfterDeductions - $donationApplied), $roundBase);
        $taxGross = TaxFormAmount::kc($roundedBase * $rate);
        $credits = min($creditsEntitlement, $taxGross);
        return max(0.0, $taxGross - $credits);
    }

    /**
     * Strop odečtu darů v procentech základu sníženého podle § 34 (§ 20 odst. 8 ZDP): 10 %,
     * za zdaňovací období skončená od 1. 3. 2020 do 28. 2. 2022 (§ 20 odst. 8 věta za středníkem)
     * a od 1. 3. 2022 do 28. 2. 2027 (§ 1 odst. 2 zák. č. 128/2022 Sb.) 30 %. Rozhoduje KONEC
     * období. Roční konstanty jsou vedené podle roku začátku (účetní rok hospodářského roku),
     * takže by hospodářskému roku 9/2026–8/2027 přiřadily 30 % místo 10 %. Konstanta platí jen
     * tam, kde konec období neznáme.
     *
     * @param array<string,mixed> $c
     */
    public static function donationCapPct(array $c, string $endsOn): float
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $endsOn) !== 1) {
            return (float) ($c['donation_cap_po_pct'] ?? 0.30);
        }
        return $endsOn >= '2020-03-01' && $endsOn <= '2027-02-28' ? 0.30 : 0.10;
    }

    /**
     * Strop odečtu darů (ř. 260) v celých korunách. Zákon dovoluje odečíst „nejvýše"
     * dané procento ze ř. 250, proto se strop zaokrouhluje DOLŮ — matematické
     * zaokrouhlení by u zlomku nad půl koruny dovolilo odečíst víc, než zákon připouští.
     */
    private function donationCap(float $pct, float $baseAfterDeductions): float
    {
        return max(0.0, floor(round($pct * max(0.0, $baseAfterDeductions), 2)));
    }

    private function floorTo(float $value, int $step): int
    {
        if ($step <= 0) {
            return (int) floor($value);
        }
        return (int) (floor($value / $step) * $step);
    }

    private function ceilTo(float $value, int $step): float
    {
        if ($step <= 0) {
            return round($value, 2);
        }
        return TaxFormAmount::ceilTo($value, $step);
    }

    private function pct(float $rate): string
    {
        return rtrim(rtrim(number_format($rate * 100, 2, ',', ''), '0'), ',') . ' %';
    }

    /** @return array{line:int,code:string,label:string,value:float,source:string} */
    private function line(int $line, string $code, string $label, float $value, string $source): array
    {
        return ['line' => $line, 'code' => $code, 'label' => $label, 'value' => round($value, 2), 'source' => $source];
    }
}
