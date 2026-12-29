<?php

declare(strict_types=1);

namespace MyInvoice\Service\Report;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Tax\BadDebt\Section46Service;
use MyInvoice\Service\Tax\BadDebt\Section74bService;
use MyInvoice\Service\Tax\Vat\Section43Service;
use MyInvoice\Service\Accounting\Dimension\DimensionFilter;
use MyInvoice\Service\Vat\CounterpartyDic;

/**
 * Builder XML pro Kontrolní hlášení (DPHKH1) — EPO portál MFČR.
 *
 * Struktura EPO DPHKH1 03.01.17.
 *
 * Periodicita (§ 101e zákona 235/2004 Sb.):
 *   - **PO** (právnická osoba) — VŽDY měsíčně (odst. 1).
 *   - **FO** (fyzická osoba/OSVČ) — ve lhůtě přiznání k DPH; pro kvartální plátce
 *     lze podávat kvartálně (odst. 2).
 *
 * Sekce KH:
 *   - **A.1** Plnění v režimu přenesené daňové povinnosti (dodavatel)
 *   - **A.2** Přijatá plnění od osoby neusazené v tuzemsku, kde daň přiznává příjemce
 *     (pořízení zboží § 25, služba § 24/§ 9/1, zboží s instalací). Patří sem
 *     i dodavatel bez EU DIČ (3. země, neplátce z EU) — jen s prázdnou identifikací,
 *     viz komentář u emisního bloku VetaA2.
 *   - **A.3** Plnění uskutečněná § 92a/b (dodání investičního zlata)
 *   - **A.4** Tuzemská plnění s DIČ odběratele nad 10 000 Kč a vybrané opravy
 *   - **A.5** Ostatní uskutečněná tuzemská zdanitelná plnění (sumace)
 *   - **B.1** Plnění v režimu přenesené daňové povinnosti (odběratel)
 *   - **B.2** Tuzemská přijatá plnění s DPH nad 10 000 Kč
 *   - **B.3** Tuzemská přijatá plnění s DPH **do** 10 000 Kč (sumace)
 *
 * ⚠️ Vygenerované XML je POUZE POMŮCKA. Před odesláním vždy ověřit s účetní.
 */
final class KontrolniHlaseniBuilder
{
    public function __construct(
        private readonly Connection $db,
        private readonly VatLedgerService $ledger,
        // Limit A.4/A.5 a B.2/B.3 (10 000 Kč) + práh základní/snížená sazba — per
        // rok období z číselníku daňových konstant (admin override), ne natvrdo.
        private readonly TaxConstantsRepository $taxConstants,
        // § 74b ZDPH — evidované korekce odpočtu dlužníka (B.2, zdph_44 P, od 2027 S).
        private readonly Section74bService $section74b,
        // § 46 ZDPH — evidované věřitelské opravy u nedobytné pohledávky (A.4, zdph_44 P/S).
        private readonly Section46Service $section46,
        // Archiv podání — základna následného KH (první podání za období je vždy řádné).
        private readonly TaxSubmissionRepository $submissions,
        // Společná pravidla pro volbu typu podání — tatáž brána, jakou používá přiznání.
        private readonly SubmissionVariantGuard $variantGuard,
        // § 43 ZDPH — opravné doklady k výši daně (A.4/A.5, B.2/B.3), týž zdroj jako DPHDP3.
        private readonly Section43Service $section43,
    ) {}

    /**
     * Mapa UI variant → EPO `khdph_forma`. B=řádné, O=řádné/opravné (§101f/1, PŘED lhůtou),
     * N=následné (§101f/2, PO lhůtě), E=následné/opravné. Na rozdíl od DPHDP3 se následné
     * KH NEpodává jako rozdíl, ale ZNOVU — úplné se všemi údaji za období (XSD anotace) —
     * proto je N/E jen jiný atribut nad plným hlášením, bez diffu.
     */
    private const VARIANT_FORMA = [
        'radne'             => 'B',
        'opravne'           => 'O',
        'nasledne'          => 'N',
        'nasledne_opravne'  => 'E',
        // Rychlá odpověď na výzvu (§ 101g) — viz VARIANT_VYZVA_ODP.
        'vyzva_nulove'      => 'B',
        'vyzva_potvrzeni'   => 'N',
    ];

    /**
     * RYCHLÁ ODPOVĚĎ NA VÝZVU správce daně (XSD atribut `vyzva_odp`):
     *   B = nemám povinnost podat KH za období (nulové KH) — je to PRVNÍ podání za období,
     *       proto khdph_forma = B (řádné),
     *   P = potvrzuji správnost naposledy podaného KH (nemění se žádná data) — reaguje na
     *       už podané hlášení, proto khdph_forma = N (následné).
     *
     * XSD: „V případě použití této volby nesmějí být vyplněny řádky v oddílech A, B i C" —
     * odpověď proto neprochází sběrem sekcí vůbec ({@see buildQuickReply()}), a č.j. výzvy
     * je pro zpracování nezbytné.
     *
     * Bez téhle větve zbývala účetní jediná cesta: poslat prázdné řádné KH bez `vyzva_odp`,
     * což se za odpověď na výzvu nepovažuje (§ 101h odst. 1 písm. b — pokuta 30 000 Kč).
     */
    private const VARIANT_VYZVA_ODP = [
        'vyzva_nulove'    => 'B',
        'vyzva_potvrzeni' => 'P',
    ];

    /**
     * Kódy států pro VetaA2.k_stat — tabulka „Daňová identifikační čísla členských států
     * EU“ z dphkh1.xsd. Řecko má DPH kód EL (ne ISO GR), XI je Severní Irsko.
     *
     * GB v seznamu ZÁMĚRNĚ není, přestože ho tabulka v XSD pořád nese: po Brexitu už
     * britské DIČ není DIČ registrace k DPH v členském státě. Dodavatel z GB tak skoří
     * na prázdnou identifikaci, což je pro plnění ze 3. země správně.
     */
    private const KH_MEMBER_STATE_CODES = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES', 'FI', 'FR', 'HR', 'HU',
        'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK', 'XI',
    ];

    /**
     * @param string $variant 'radne'|'opravne'|'nasledne'|'nasledne_opravne' (C7').
     * @param ?string $dZjist  datum zjištění důvodů (Y-m-d) — pro N/E (§101f/2).
     * @param ?string $cJedVyzvy č.j. výzvy správce daně — jen když N/E reaguje na výzvu.
     * @return array{xml: string, summary: array<string,mixed>, warnings: list<string>, missing_rates: list<array<string,mixed>>}
     */
    public function build(
        int $supplierId,
        int $year,
        int $month,
        string $period = 'monthly',
        string $variant = 'radne',
        ?string $dZjist = null,
        ?string $cJedVyzvy = null,
    ): array {
        $forma = self::VARIANT_FORMA[$variant] ?? null;
        if ($forma === null) {
            throw new PostingException('kh_variant_invalid', "Neznámý typ kontrolního hlášení: {$variant}.", 422);
        }
        $vyzvaOdp   = self::VARIANT_VYZVA_ODP[$variant] ?? null;
        $isFollowUp = $forma === 'N' || $forma === 'E'; // následné — d_zjist / č.j. výzvy
        $cJedVyzvy  = ($isFollowUp || $vyzvaOdp !== null) ? $this->normalizeVyzva($cJedVyzvy) : null;
        $dZjist     = $isFollowUp && $vyzvaOdp === null ? $this->requireValidDate($dZjist) : null;

        [$start, $end, $quarter, $endMonth] = self::periodBounds($year, $month, $period);

        // § 101e odst. 1: právnická osoba podává KH VŽDY měsíčně. UI kvartální přepínač
        // pro PO nezobrazí, ale API se volalo i přímo — a KH s `ctvrt` od PO EPO odmítne.
        // Tvrdá brzda místo dosavadního varování.
        $supplierForPeriod = $this->loadSupplier($supplierId, $end);
        if ($period === 'quarterly' && (string) ($supplierForPeriod['taxpayer_type'] ?? '') === 'po') {
            throw new PostingException(
                'kh_quarterly_not_allowed',
                'Právnická osoba podává kontrolní hlášení vždy měsíčně (§ 101e odst. 1) — '
                    . 'kvartální kontrolní hlášení nelze sestavit.',
                422,
            );
        }

        // Datum zjištění nelze zjistit dřív, než období skončilo, ani v budoucnu.
        if ($dZjist !== null) {
            if ($dZjist < $end) {
                throw new PostingException(
                    'kh_d_zjist_before_period',
                    sprintf(
                        'Datum zjištění důvodů (%s) předchází konci opravovaného období (%s).',
                        $dZjist,
                        $end,
                    ),
                    422,
                );
            }
            // Viz DphPriznaniBuilder: u období, které ještě neskončilo, by kontrola
            // porovnávala dvě budoucí data a jen překážela.
            $today = date('Y-m-d');
            if ($end <= $today && $dZjist > $today) {
                throw new PostingException('kh_d_zjist_future', 'Datum zjištění důvodů nemůže být v budoucnosti.', 422);
            }
        }

        // ── Rychlá odpověď na výzvu (§ 101g) — bez oddílů A/B/C, jen záhlaví + plátce ──
        if ($vyzvaOdp !== null) {
            if ($cJedVyzvy === null) {
                throw new PostingException(
                    'kh_vyzva_ref_required',
                    'Rychlá odpověď na výzvu vyžaduje č.j. výzvy správce daně (ve tvaru '
                        . '99999999/99/9999-99999-999999).',
                    422,
                );
            }
            return $this->buildQuickReply(
                $supplierId, $year, $month, $period, $variant, $forma, $vyzvaOdp,
                $cJedVyzvy, $quarter, $endMonth, $end,
            );
        }

        // Následné KH navazuje na už podané hlášení — první podání za období je VŽDY řádné,
        // i po termínu (XSD anotace khdph_forma). Následné bez základny by správce daně
        // neměl s čím spárovat. Stejná brána, jakou má dodatečné přiznání k DPH.
        // Platí i pro OPRAVNÉ hlášení: to nahrazuje dříve podané řádné, takže bez základny
        // nemá co nahradit. Dřív se ptalo jen následné a opravné za období, kde se nikdy nic
        // nepodalo, prošlo bez hlesu.
        $this->variantGuard->requirePriorSubmission(
            $forma,
            $supplierId,
            'dphkh1',
            $year,
            $period === 'quarterly' ? null : $month,
            $period === 'quarterly' ? $quarter : null,
            ['B', 'O'],
            'kh_no_prior_submission',
            'Za dané období není evidováno podané řádné kontrolní hlášení. První podání '
                . 'za období je vždy ŘÁDNÉ, i když je po termínu (§ 101e). Pokud jste řádné '
                . 'KH podali, označte jeho snapshot v Archivu podání jako podaný.',
        );

        // Rozhodný stav plátcovství = POSLEDNÍ DEN období výkazu, ne dnešek (EPIC VH-04)
        // — firma odregistrovaná dnes musí projít validací KH za období, kdy plátcem byla.
        // Zrušení registrace UPROSTŘED období: KH za poslední období plátcovství se pořád
        // podává → warning „není plátce" jen když nebyla plátcem ani jediný den období.
        $supplier = $supplierForPeriod;
        $payerDuring = !empty($supplier['is_vat_payer'])
            || \MyInvoice\Service\Vat\VatStatusService::payerDuring($this->db->pdo(), $supplierId, $start, $end);
        $warnings = $this->validateSupplier($supplier, $period, $payerDuring);
        if ($isFollowUp && $dZjist === null && $cJedVyzvy === null) {
            // XSD anotace d_zjist: u následného KH MUSÍ být vyplněno buď datum zjištění, nebo
            // č.j. výzvy. Dřív to bylo jen varování — jenže download endpoint varování vůbec
            // nevrací (streamuje XML), takže při stažení bez náhledu nebyla žádná zpětná
            // vazba a ven šlo vadné podání. Tvrdá chyba, stejně jako u dodatečného DPH.
            throw new PostingException(
                'kh_d_zjist_required',
                'Následné kontrolní hlášení vyžaduje datum zjištění důvodů, nebo č.j. výzvy '
                    . 'správce daně (§ 101f odst. 2).',
                422,
            );
        }

        // Všechny sekce z jedné projekce kanonických řádků (VatLedgerService), už ve tvaru,
        // v jakém odcházejí do XML. Tentýž výsledek čte soupis dokladů oddílu.
        ['a1' => $a1, 'a2' => $a2, 'a4' => $a4, 'a5' => $a5, 'b1' => $b1, 'b2' => $b2, 'b3' => $b3,
         'missing_rates' => $missingRates]
            = $this->finalSections($supplierId, $year, $month, $period, $start, $end, $warnings);

        [$dom, $dphkh] = EpoEnvelope::create('DPHKH1', '03.01');

        // VetaD — identifikační údaje (mesic pro měsíční, ctvrt pro kvartální)
        $vetaD = $dom->createElement('VetaD');
        $vetaD->setAttribute('dokument', 'KH1');
        $vetaD->setAttribute('k_uladis', 'DPH');
        if ($period === 'quarterly' && $quarter !== null) {
            $vetaD->setAttribute('ctvrt', (string) $quarter);
        } else {
            $vetaD->setAttribute('mesic', (string) $month);
        }
        $vetaD->setAttribute('rok', (string) $year);
        $vetaD->setAttribute('d_poddp', date('d.m.Y')); // datum podání (dnes)
        $vetaD->setAttribute('khdph_forma', $forma); // B=řádné, O=řádné/opravné, N=následné, E=následné/opravné
        if ($dZjist !== null) {
            // § 101f/2: den zjištění nesprávných/neúplných údajů (DD.MM.YYYY).
            $vetaD->setAttribute('d_zjist', (new \DateTimeImmutable($dZjist))->format('d.m.Y'));
        }
        if ($cJedVyzvy !== null) {
            $vetaD->setAttribute('c_jed_vyzvy', $cJedVyzvy);
        }
        $dphkh->appendChild($vetaD);

        // VetaP — identifikace plátce (sdíleno s DPHDP3 přes EpoSupplierBlockBuilder)
        $vetaP = $dom->createElement('VetaP');
        EpoSupplierBlockBuilder::fillVetaP($vetaP, $supplier);
        $dphkh->appendChild($vetaP);

        // VetaA1 — Přenesená daňová povinnost (dodavatel).
        // XSD vyžaduje: dic_odb, c_evid_dd, duzp (NE "dppd"), zakl_dane1, kod_pred_pl.
        // kod_pred_pl '5' = obecný tuzemský reverse charge (defaultní hodnota, MFČR
        // číselník Kód předmětů plnění; ideálně by mělo přicházet z vat_classification_code).
        $rowNum = 0;
        foreach ($a1 as $r) {
            $cleanDic = self::cleanDic($r['counterparty_dic'] ?? '');
            $rowNum++;
            $v = $dom->createElement('VetaA1');
            $v->setAttribute('c_radku', (string) $rowNum);
            $v->setAttribute('c_evid_dd', (string) $r['vendor_invoice_number']);
            $v->setAttribute('dic_odb', $cleanDic);
            $v->setAttribute('duzp', $this->formatDate($r['tax_date']));
            $v->setAttribute('zakl_dane1', $this->formatAmount($r['base']));
            $v->setAttribute('kod_pred_pl', $this->resolveKodPredPl($r['kod_pred_pl'] ?? null, $warnings));
            $dphkh->appendChild($v);
        }

        // VetaA2 — přijatá plnění s místem plnění v tuzemsku, u kterých daň přiznává příjemce
        // (§ 108): pořízení zboží z JČS § 25, přijetí služby § 24 / § 9 odst. 1, zboží
        // s instalací. Per XSD: k_stat (kód člen. státu), vatid_dod (VAT ID bez prefixu
        // země), c_evid_dd, dppd (required), zakl_dane1/dan1 (21%), zakl_dane2/dan2 (12%).
        // Plnění je z definice samovyměřené (vendor fakturuje bez DPH, my si daň přiznáme
        // sami) — `dan1`/`dan2` = base × sazba/100, ne pii.total_vat (které je 0 pro RC).
        //
        // Dodavatel BEZ EU DIČ (3. země, neplátce z EU) sem PATŘÍ, jen s prázdnou
        // identifikací. Metodická informace GFŘ k vyplnění KH i dokumentace `vatid_dod`
        // v dphkh1.xsd shodně říkají, že u dodavatele bez VAT ID (včetně „identifikace
        // zahraniční osoby povinné k dani“) pole „Identifikace dodavatele“ ZŮSTÁVÁ PRÁZDNÉ;
        // obě položky jsou v XSD `use="optional"` s `minLength="0"`. EPO na takový řádek
        // vypíše chyby č. 58 (kód státu) a č. 60 (VAT ID), ty jsou ale PROPUSTNÉ a podání
        // nebrání. Vyřazování těchto řádků rozbíjelo křížovou kontrolu `celk_zd_a2` proti
        // ř. 5/6/12/13 přiznání (tolerance ±1000 Kč) — viz issue #53.
        //
        // Daňový dopad = 0: DPHDP3 se řídí `dphdp3_line`, ne `kh_section`, takže
        // samovyměření i zrcadlový odpočet jsou naplněné nezávisle na téhle sekci.
        // Identifikaci doplňuje {@see resolveA2Identification()} / {@see a2Identification()}.
        $rowNum = 0;
        $celkA2 = 0.0;
        foreach ($a2 as $r) {
            $rowNum++;
            $v = $dom->createElement('VetaA2');
            $v->setAttribute('c_radku', (string) $rowNum);
            // Prázdné řetězce jsou záměr, ne chybějící data — viz komentář výše.
            $v->setAttribute('k_stat', (string) ($r['k_stat'] ?? ''));
            $v->setAttribute('vatid_dod', (string) ($r['vatid_dod'] ?? ''));
            $celkA2 += (float) $r['base21'] + (float) $r['base12'];
            $v->setAttribute('c_evid_dd', (string) $r['vendor_invoice_number']);
            $v->setAttribute('dppd', $this->formatDate($r['tax_date']));
            $v->setAttribute('zakl_dane1', $this->formatAmount($r['base21']));
            $v->setAttribute('dan1',       $this->formatAmount($r['vat21']));
            $v->setAttribute('zakl_dane2', $this->formatAmount($r['base12']));
            $v->setAttribute('dan2',       $this->formatAmount($r['vat12']));
            $dphkh->appendChild($v);
        }

        // VetaA4 — tuzemská plnění nad 10 000 Kč (vystavené). Bez `dic_odb` řádek neexistuje
        // (stejná past jako A.2) — směrování do A.4 proto vyžaduje DIČ už v buildSections()
        // a tenhle guard je pojistka. Aby vyřazený řádek nemohl zůstat v rekapitulaci,
        // sčítá se obrat23/obrat5 z REÁLNĚ emitovaných vět, ne z kandidátů.
        $rowNum = 0;
        $obrat23 = 0.0; $obrat5 = 0.0;
        foreach ($a4 as $r) {
            $cleanDic = self::cleanDic($r['counterparty_dic'] ?? '');
            if ($cleanDic === '') continue;
            $obrat23 += (float) $r['base21']; $obrat5 += (float) $r['base12'];
            $rowNum++;
            $taxDate = $this->formatDate($r['tax_date']);
            $v = $dom->createElement('VetaA4');
            $v->setAttribute('c_radku', (string) $rowNum);
            $v->setAttribute('dic_odb', $cleanDic);
            $v->setAttribute('c_evid_dd', (string) $r['varsymbol']);
            $v->setAttribute('dppd', $taxDate);
            $v->setAttribute('zakl_dane1', $this->formatAmount($r['base21']));
            $v->setAttribute('dan1', $this->formatAmount($r['vat21']));
            $v->setAttribute('zakl_dane2', $this->formatAmount($r['base12']));
            $v->setAttribute('dan2', $this->formatAmount($r['vat12']));
            $v->setAttribute('kod_rezim_pl', (string) ($r['kh_regime_code'] ?? '0'));
            $v->setAttribute('zdph_44', (string) ($r['kh_bad_debt'] ?? 'N'));
            $dphkh->appendChild($v);
        }

        // VetaA5 — ostatní uskutečněná tuzemská zdanitelná plnění (sumace, 1 řádek)
        if ($a5['count'] > 0) {
            $v = $dom->createElement('VetaA5');
            $v->setAttribute('zakl_dane1', $this->formatAmount($a5['base21']));
            $v->setAttribute('dan1', $this->formatAmount($a5['vat21']));
            $v->setAttribute('zakl_dane2', $this->formatAmount($a5['base12']));
            $v->setAttribute('dan2', $this->formatAmount($a5['vat12']));
            $dphkh->appendChild($v);
        }

        // VetaB1 — Přenesená daňová povinnost (odběratel)
        $rowNum = 0;
        foreach ($b1 as $r) {
            $cleanDic = self::cleanDic($r['counterparty_dic'] ?? '');
            $rowNum++;
            $v = $dom->createElement('VetaB1');
            $v->setAttribute('c_radku', (string) $rowNum);
            $v->setAttribute('c_evid_dd', (string) $r['vendor_invoice_number']);
            $v->setAttribute('dic_dod', $cleanDic);
            // XSD VetaB1 zná atribut 'duzp' (NE 'dppd' jako A.2/B.2) — odběratel v režimu
            // přenesení přiznává daň ke DUZP. Zároveň B.1 vykazuje SAMOVYMĚŘENOU daň
            // (dan1/dan2), ne jen základ — příjemce si daň sám přiznává (a odečítá).
            $v->setAttribute('duzp', $this->formatDate($r['tax_date']));
            $v->setAttribute('zakl_dane1', $this->formatAmount($r['base21']));
            $v->setAttribute('dan1', $this->formatAmount($r['vat21']));
            $v->setAttribute('zakl_dane2', $this->formatAmount($r['base12']));
            $v->setAttribute('dan2', $this->formatAmount($r['vat12']));
            $v->setAttribute('kod_pred_pl', $this->resolveKodPredPl($r['kod_pred_pl'] ?? null, $warnings));
            $dphkh->appendChild($v);
        }

        // VetaB2 — přijatá tuzemská nad 10 000 Kč.
        // XSD vyžaduje: pomer (A/N — poměrný odpočet podle §75) a zdph_44
        // (N = běžné, P = oprava nedobytné pohledávky podle §74b, A = §44 do 31.3.2019; od KH
        // za období 2027 navíc L = § 74a a S = závazek po splatnosti § 74b odst. 3 a 4).
        // Default: oba 'N' (běžný odpočet, žádná oprava). Bez `dic_dod` řádek neexistuje —
        // pln23/pln5 se proto (jako u A.4) sčítá z reálně emitovaných vět.
        $rowNum = 0;
        $pln23 = 0.0; $pln5 = 0.0;
        foreach ($b2 as $r) {
            $cleanDic = self::cleanDic($r['counterparty_dic'] ?? '');
            if ($cleanDic === '') continue;
            $pln23 += (float) $r['base21']; $pln5 += (float) $r['base12'];
            $rowNum++;
            $v = $dom->createElement('VetaB2');
            $v->setAttribute('c_radku', (string) $rowNum);
            $v->setAttribute('dic_dod', $cleanDic);
            $v->setAttribute('c_evid_dd', (string) $r['vendor_invoice_number']);
            $v->setAttribute('dppd', $this->formatDate($r['tax_date']));
            $v->setAttribute('zakl_dane1', $this->formatAmount($r['base21']));
            $v->setAttribute('dan1', $this->formatAmount($r['vat21']));
            $v->setAttribute('zakl_dane2', $this->formatAmount($r['base12']));
            $v->setAttribute('dan2', $this->formatAmount($r['vat12']));
            // Obranná pojistka (AI extrakce, task #7): přijatý dobropis vedený pod ČÍSLEM
            // OPRAVOVANÉ faktury místo pod vlastním evidenčním číslem opravného dokladu.
            // Poznáme to podle shody vendor_invoice_number s číslem navázaného rodiče. Řádek
            // z KH NEODstraňujeme ani XML neměníme — jen upozorníme na možný špatný c_evid_dd.
            if (($r['document_kind'] ?? null) === 'credit_note'
                && ($r['parent_vendor_invoice_number'] ?? null) !== null
                && (string) $r['vendor_invoice_number'] === (string) $r['parent_vendor_invoice_number']) {
                $warnings[] = 'Dobropis ' . (string) $r['vendor_invoice_number'] . ' je v KH veden pod číslem '
                    . 'opravované faktury — ověřte evidenční číslo dokladu (Opravný daňový doklad).';
            }
            // pomer = A když byl uplatněn poměrný odpočet §75 (částky jsou už zkrácené ve VatLedgerService).
            $v->setAttribute('pomer', !empty($r['is_pomer']) ? 'A' : 'N');
            $v->setAttribute('zdph_44', (string) ($r['kh_bad_debt'] ?? 'N'));
            $dphkh->appendChild($v);
        }

        // VetaB3 — přijatá tuzemská do 10 000 Kč (sumace)
        if ($b3['count'] > 0) {
            $v = $dom->createElement('VetaB3');
            $v->setAttribute('zakl_dane1', $this->formatAmount($b3['base21']));
            $v->setAttribute('dan1', $this->formatAmount($b3['vat21']));
            $v->setAttribute('zakl_dane2', $this->formatAmount($b3['base12']));
            $v->setAttribute('dan2', $this->formatAmount($b3['vat12']));
            $dphkh->appendChild($v);
        }

        // VetaC — rekapitulace plnění za období (obrat = uskutečněná, pln = přijatá).
        // Sumace všech sekcí: A4+A5 (sales), B2+B3 (purchases), A1 (RC sales),
        // B1 (RC purchases), A2 (samovyměření od plátce z JČS → celk_zd_a2).
        //
        // Pravidlo: rekapitulace smí obsahovat JEN to, co reálně odešlo jako věta. Sekce
        // s povinným identifikátorem (A.1/B.1 dic, A.4/B.2 dic_odb/dic_dod, A.2 k_stat +
        // vatid_dod) proto sčítají v emisních blocích výše; sumační A.5/B.3 nemají co
        // vyřadit a přičítají se tady.
        $obrat23 += (float) ($a5['base21'] ?? 0); $obrat5 += (float) ($a5['base12'] ?? 0);
        $pln23 += (float) ($b3['base21'] ?? 0); $pln5 += (float) ($b3['base12'] ?? 0);
        $plnRezPren = 0.0; foreach ($a1 as $r) { $plnRezPren += (float) $r['base']; }
        $rezPren23 = 0.0; $rezPren5 = 0.0;
        foreach ($b1 as $r) {
            $rezPren23 += (float) $r['base21'];
            $rezPren5 += (float) $r['base12'];
        }
        $vetaC = $dom->createElement('VetaC');
        $vetaC->setAttribute('obrat23',      $this->formatAmount($obrat23));
        $vetaC->setAttribute('obrat5',       $this->formatAmount($obrat5));
        $vetaC->setAttribute('pln23',        $this->formatAmount($pln23));
        $vetaC->setAttribute('pln5',         $this->formatAmount($pln5));
        $vetaC->setAttribute('pln_rez_pren', $this->formatAmount($plnRezPren));
        $vetaC->setAttribute('rez_pren23',   $this->formatAmount($rezPren23));
        $vetaC->setAttribute('rez_pren5',    $this->formatAmount($rezPren5));
        // celk_zd_a2 = celkový základ sekce A.2. Sčítá se z REÁLNĚ EMITOVANÝCH vět
        // VetaA2 (viz emisní blok výše), ne z kandidátů — plnění, které se do A.2
        // nevejde (dodavatel bez EU registrace k DPH), nesmí zůstat v rekapitulaci.
        // Za období, kde je jen samovyměření ze 3. země, tedy vyjde 0.
        $vetaC->setAttribute('celk_zd_a2',   $this->formatAmount($celkA2));
        $dphkh->appendChild($vetaC);

        // Termín podání = 25. dne měsíce následujícího po konci období.
        // U kvartálního podání je rozhodující konec kvartálu ($endMonth), NE předaný
        // $month (jinak build(..., 4, 'quarterly') = Q2 vrátí termín 25.05. místo 25.07.).
        $deadlineMonth = $endMonth + 1;
        $deadlineYear = $year;
        if ($deadlineMonth > 12) { $deadlineMonth -= 12; $deadlineYear++; }
        // § 33/4 DŘ: termín padající na víkend/svátek se posouvá na další pracovní den.
        $deadline = CzechWorkingDays::deadline($deadlineYear, $deadlineMonth);
        $regularDeadline = $deadline;

        // Následné KH má vlastní lhůtu: 5 pracovních dnů ode dne zjištění (§ 101f odst. 2).
        // Termín řádného hlášení je u něj bezpředmětný — UI ho ukazovalo jako „po termínu,
        // −N dní", což je u následného vždycky a nic to neříká.
        if ($isFollowUp && $dZjist !== null) {
            $deadline = self::addWorkingDays($dZjist, 5);
        } elseif ($isFollowUp && $cJedVyzvy !== null) {
            $warnings[] = 'Následné kontrolní hlášení na výzvu se podává do 17 dnů od dodání výzvy '
                . 'do datové schránky (nebo do 5 pracovních dnů při jiném způsobu oznámení) — '
                . 'termín podle data dodání výzvy si ohlídejte sami, aplikace ho nezná.';
        }

        // § 101f: opravné (O) jen PŘED lhůtou pro řádné, následné (N/E) až PO ní. Volba
        // proti lhůtě je tichá chyba — EPO takové podání může přijmout, ale správce daně
        // k opravnému po lhůtě nepřihlíží a původní chybné KH zůstane v platnosti.
        // Varování, ne blok: lhůtu lze individuálně prodloužit a tvrdá brzda těsně před
        // termínem by byla horší než falešný poplach. Text i pravidlo drží společná brána,
        // aby se KH a přiznání k DPH nerozcházely.
        array_push($warnings, ...SubmissionVariantGuard::deadlineWarnings(
            $forma,
            $regularDeadline,
            'OPRAVNÉ kontrolní hlášení',
            'NÁSLEDNÉ kontrolní hlášení',
            '§ 101f odst. 1',
        ));
        array_push($warnings, ...$this->variantGuard->alreadyFiledWarnings(
            $forma,
            $supplierId,
            'dphkh1',
            $year,
            $period === 'quarterly' ? null : $month,
            $period === 'quarterly' ? $quarter : null,
            'OPRAVNÉ kontrolní hlášení',
            'NÁSLEDNÉ kontrolní hlášení',
        ));

        return [
            'xml'      => $dom->saveXML() ?: '',
            'summary'  => [
                'period'              => $period === 'quarterly' && $quarter !== null
                    ? sprintf('%04d-Q%d', $year, $quarter)
                    : sprintf('%04d-%02d', $year, $month),
                'a1_count'            => count($a1),
                'a2_count'            => count($a2),
                'a4_count'            => count($a4),
                'a5_count_aggregated' => $a5['count'],
                'b1_count'            => count($b1),
                'b2_count'            => count($b2),
                'correction_counts'   => ['A.4' => self::correctionCounts($a4), 'B.2' => self::correctionCounts($b2)],
                'b3_count_aggregated' => $b3['count'],
                'submission_deadline' => $deadline,
                // Podání v řádné lhůtě už evidované → karta termínu nehlásí prodlení.
                // Následné má vlastní lhůtu od zjištění, tam odpočet zůstává.
                'filed_at'            => $isFollowUp ? null : $this->variantGuard->filedAt(
                    $supplierId, 'dphkh1', $year,
                    $period === 'quarterly' ? null : $month,
                    $period === 'quarterly' ? $quarter : null,
                    ['B', 'O'],
                ),
                // C7' — typ podání (řádné/opravné/následné).
                'variant'             => $variant,
                'khdph_forma'         => $forma,
                'is_follow_up'        => $isFollowUp,
                'd_zjist'             => $dZjist,
                'c_jed_vyzvy'         => $cJedVyzvy,
            ],
            'warnings' => $warnings,
            'missing_rates' => $missingRates,
        ];
    }

    /**
     * Přidá evidované korekce §74b (dlužník) do sekce B.2 jako řádky opravy (zdph_44 podle
     * {@see section74bCorrectionCode()}: S od 2027, dříve P) — bez ohledu na částku (i pod
     * 10 000 Kč nejde do B.3).
     * Základ i daň nesou znaménko dle pohybu (snížení záporně, obnova kladně), shodně
     * s DPHDP3 ř. 40/41. Doklad bez platného DIČ dodavatele nelze v KH uvést → warning.
     *
     * @param list<array<string,mixed>> $b2 by-ref
     * @param list<string> $warnings by-ref
     */
    private function appendSection74bCorrections(array &$b2, int $supplierId, int $year, int $month, string $period, array &$warnings, array &$excluded): void
    {
        $s74b = $this->section74b->periodCorrectionLines($supplierId, $year, $month, $period);
        foreach ($s74b['invoices'] as $row) {
            if (CounterpartyDic::khDic($row['vendor_dic'] ?? '') === '') {
                $warnings[] = 'Oprava §74b u dokladu ' . (($row['vendor_invoice_number'] ?? '') ?: 'bez čísla')
                    . ' nelze uvést v KH B.2: chybí platné české DIČ dodavatele. Doplňte ho na kartě partnera a převezměte na doklad.';
                $excluded[] = [
                    'excluded_section' => 'B.2', 'excluded_reason' => 'missing_dic',
                    'source' => 'purchase', 'invoice_id' => (int) $row['purchase_invoice_id'],
                    'kh_bad_debt' => self::section74bCorrectionCode($year),
                ] + $row;
                continue;
            }
            $b2[] = [
                'vendor_invoice_number'        => $row['vendor_invoice_number'],
                'tax_date'                     => $row['tax_date'],
                'counterparty_dic'             => CounterpartyDic::khDic($row['vendor_dic']),
                'base21' => $row['base21'], 'vat21' => $row['vat21'],
                'base12' => $row['base12'], 'vat12' => $row['vat12'],
                'is_pomer'                     => false,
                'document_kind'                => null,
                'parent_vendor_invoice_number' => null,
                'kh_bad_debt'                  => self::section74bCorrectionCode($year),
                'kh_attribute_conflict'        => false,
                's74b_purchase_invoice_id'     => (int) $row['purchase_invoice_id'],
            ];
        }
    }

    /**
     * Přidá evidované věřitelské opravy § 46 do sekce A.4 jako řádky opravy nedobytné
     * pohledávky (zdph_44 podle {@see section46CorrectionCode()}: u drobné pohledávky od 2027 S,
     * jinak P) — bez ohledu na částku (i pod 10 000 Kč nejde do A.5).
     * Základ i daň nesou znaménko dle pohybu (oprava záporně, obnova kladně), shodně
     * s DPHDP3 ř. 1/2. Doklad bez platného DIČ odběratele nelze v KH uvést → warning.
     *
     * @param list<array<string,mixed>> $a4 by-ref
     * @param list<string> $warnings by-ref
     */
    private function appendSection46Corrections(array &$a4, int $supplierId, int $year, int $month, string $period, array &$warnings, array &$excluded): void
    {
        $s46 = $this->section46->periodCorrectionLines($supplierId, $year, $month, $period);
        foreach ($s46['invoices'] as $row) {
            if (CounterpartyDic::khDic($row['client_dic'] ?? '') === '') {
                $warnings[] = 'Oprava §46 u dokladu ' . (($row['varsymbol'] ?? '') ?: 'bez čísla')
                    . ' nelze uvést v KH A.4: chybí platné české DIČ odběratele. Doplňte ho na kartě partnera a převezměte na doklad.';
                $excluded[] = [
                    'excluded_section' => 'A.4', 'excluded_reason' => 'missing_dic', 'source' => 'sale',
                    'kh_bad_debt' => self::section46CorrectionCode($year, $row['legal_ground'] ?? null),
                ] + $row;
                continue;
            }
            // Číslo opravného daňového dokladu a datum jeho doručení dlužníkovi, ne údaje
            // původní faktury ({@see Section46Service::khDocument()}, citace pokynů GFŘ tam).
            $doc = Section46Service::khDocument($row);
            if (trim((string) ($row['corrective_doc_number'] ?? '')) === '' && ($row['movement'] ?? '') === 'correction') {
                $warnings[] = 'Oprava §46 u dokladu ' . (($row['varsymbol'] ?? '') ?: 'bez čísla')
                    . ' nemá zaevidované číslo opravného daňového dokladu: KH A.4 nese číslo původní faktury. '
                    . 'Doplňte číslo opravného dokladu v evidenci oprav § 46.';
            }
            $a4[] = [
                'varsymbol'             => $doc['number'],
                'tax_date'              => $doc['date'],
                'counterparty_dic'      => CounterpartyDic::khDic($row['client_dic']),
                'base21' => $row['base21'], 'vat21' => $row['vat21'],
                'base12' => $row['base12'], 'vat12' => $row['vat12'],
                'kh_regime_code'        => '0',
                'kh_bad_debt'           => self::section46CorrectionCode($year, $row['legal_ground'] ?? null),
                'kh_attribute_conflict' => false,
                's46_invoice_id'        => (int) $row['invoice_id'],
            ];
        }
    }

    /**
     * Zapracuje opravy podle § 43 do oddílů KH za období PŮVODNÍHO plnění (do téhož období
     * je zařazuje přiznání, takže následné KH sedí s dodatečným přiznáním). Řádky a částky
     * bere z {@see Section43Service::periodCorrections()}, týž zdroj jako DPHDP3 a Kniha DPH.
     * Oprava, která na řádek přiznání nepatří (bez nároku, přenesení daně), do KH nejde.
     *
     * Pokyny GFŘ (KH Časté dotazy, oddíl IX, oprava výše daně podle § 43): v následném KH
     * se plnění uvede tak, „jak mělo být uvedeno správně", s evidenčním číslem opravného
     * daňového dokladu a datem původního plnění. Původní řádek se proto nahradí opraveným
     * (původní částky + oprava) a oddíl se určí stejným pravidlem jako u každého dokladu
     * ({@see reportedIndividually()}) z OPRAVENÉ celkové částky. Opravný doklad § 42 je naproti
     * tomu samostatné plnění a posuzuje se jeho vlastní částka ({@see buildSections()}).
     *
     * Když původní doklad v KH období není (vyřazený řádek, jiné období odpočtu), jde oprava
     * samostatným řádkem s rozdílem a s upozorněním.
     *
     * @param list<array<string,mixed>> $a4 by-ref
     * @param array<string,mixed> $a5 by-ref
     * @param list<array<string,mixed>> $b2 by-ref
     * @param array<string,mixed> $b3 by-ref
     * @param list<string> $warnings by-ref
     */
    private function appendSection43Corrections(array &$a4, array &$a5, array &$b2, array &$b3, int $supplierId, int $year, int $month, string $period, array &$warnings): void
    {
        $rows = $this->section43->periodCorrections($supplierId, $year, $month, $period);
        if ($rows === []) {
            return;
        }
        $itemThreshold = $this->taxConstants->khItemThreshold($year);

        foreach ($rows as $c) {
            if ($c['dphdp3_line'] === null) {
                continue;
            }
            $isSale = $c['source_type'] === 'invoice';
            $isBasic = $c['rate_kind'] === 'basic';
            $amounts = [
                'base21' => $isBasic ? $c['base'] : 0.0, 'vat21' => $isBasic ? $c['vat'] : 0.0,
                'base12' => $isBasic ? 0.0 : $c['base'], 'vat12' => $isBasic ? 0.0 : $c['vat'],
            ];
            if (self::isNilKhAmount($amounts['base21'], $amounts['vat21'], $amounts['base12'], $amounts['vat12'])) {
                continue;
            }
            $label = $c['source_doc_number'] !== '' ? $c['source_doc_number'] : '#' . $c['source_id'];
            $docNumber = (string) ($c['corrective_doc_number'] ?? '');
            if ($docNumber === '') {
                $docNumber = $c['source_doc_number'];
                $warnings[] = 'Oprava §43 k dokladu ' . $label
                    . ' nemá číslo opravného dokladu, v KH je uvedena pod číslem původního dokladu.';
            }
            $source = $isSale ? 'sale' : 'purchase';
            $numberKey = $isSale ? 'varsymbol' : 'vendor_invoice_number';

            $original = $isSale ? self::takeOriginalRow($a4, $a5, $source, $c['source_id'])
                                : self::takeOriginalRow($b2, $b3, $source, $c['source_id']);
            if ($original !== null) {
                $row = $original;
                foreach ($amounts as $k => $v) {
                    $row[$k] = (float) ($row[$k] ?? 0.0) + $v;
                }
                // Bez čísla opravného dokladu zůstává číslo, pod kterým plnění v KH je
                // (původní, nebo opravného dokladu dřívější opravy téhož plnění).
                if ((string) ($c['corrective_doc_number'] ?? '') !== '') {
                    $row[$numberKey] = $docNumber;
                }
                // Celková částka opraveného plnění — oprava nekrácená poměrem, stejně jako
                // celková částka dokladu, ze které se limit posuzuje u každého dokladu.
                $row['kh_total_czk'] = (float) ($original['kh_total_czk'] ?? 0.0) + $c['base_delta'] + $c['vat_delta'];
                $row['s43_ids'] = array_merge($original['s43_ids'] ?? [], [$c['id']]);
            } else {
                $warnings[] = 'Původní doklad ' . $label . ' opravy §43 v KH za toto období není, '
                    . 'oprava je uvedena samostatným řádkem s rozdílem.';
                $row = [$numberKey => $docNumber, 'tax_date' => $c['source_tax_date'],
                        'counterparty_dic' => CounterpartyDic::khDic($c['counterparty_dic'])]
                    + $amounts
                    + ($isSale
                        ? ['kh_regime_code' => '0', 'kh_bad_debt' => 'N', 'kh_attribute_conflict' => false]
                        : ['is_pomer' => $c['is_pomer'], 'parent_vendor_invoice_number' => null,
                           'kh_bad_debt' => 'N', 'kh_attribute_conflict' => false])
                    + ['source' => $source, 'document_kind' => null, 'invoice_id' => $c['source_id'],
                       'counterparty_name' => '', 'internal_number' => null, 's43_id' => $c['id'],
                       'kh_total_czk' => $c['base_delta'] + $c['vat_delta']];
            }

            $individually = self::reportedIndividually(
                (float) $row['kh_total_czk'],
                self::cleanDic($row['counterparty_dic'] ?? ''),
                $row['kh_bad_debt'] ?? null,
                $itemThreshold,
                $isSale,
            );
            if ($isSale) {
                self::placeRow($a4, $a5, $row, $individually);
            } else {
                self::placeRow($b2, $b3, $row, $individually);
            }
        }
    }

    /**
     * Vyjme z oddílu KH řádek PŮVODNÍHO dokladu (jednotlivě vykázaný i ze souhrnné věty,
     * kde zároveň odečte jeho částky). Řádky jiných oprav (§ 46, § 74b, samostatná § 43)
     * a pokladní doklady za původní doklad nepovažuje.
     *
     * @param list<array<string,mixed>> $list by-ref
     * @param array<string,mixed> $summary by-ref
     * @return array<string,mixed>|null
     */
    private static function takeOriginalRow(array &$list, array &$summary, string $source, int $invoiceId): ?array
    {
        $isOriginal = static fn (array $row): bool => ($row['source'] ?? null) === $source
            && (int) ($row['invoice_id'] ?? 0) === $invoiceId
            && ($row['document_kind'] ?? null) !== 'cash'
            && !isset($row['s46_invoice_id']) && !isset($row['s74b_purchase_invoice_id']) && !isset($row['s43_id']);
        foreach ($list as $i => $row) {
            if ($isOriginal($row)) {
                array_splice($list, $i, 1);
                return $row;
            }
        }
        foreach ($summary['docs'] as $i => $row) {
            if ($isOriginal($row)) {
                array_splice($summary['docs'], $i, 1);
                $summary['count']--;
                foreach (['base21', 'vat21', 'base12', 'vat12'] as $k) {
                    $summary[$k] -= (float) ($row[$k] ?? 0.0);
                }
                return $row;
            }
        }
        return null;
    }

    /**
     * Zařadí řádek do jednotlivé věty (A.4/B.2), nebo do souhrnné (A.5/B.3).
     *
     * @param list<array<string,mixed>> $list by-ref
     * @param array<string,mixed> $summary by-ref
     * @param array<string,mixed> $row
     */
    private static function placeRow(array &$list, array &$summary, array $row, bool $individually): void
    {
        if ($individually) {
            $list[] = $row;
            return;
        }
        $summary['count']++;
        foreach (['base21', 'vat21', 'base12', 'vat12'] as $k) {
            $summary[$k] += (float) ($row[$k] ?? 0.0);
        }
        $summary['docs'][] = $row;
    }

    /**
     * Jediné pravidlo, zda tuzemský doklad jde do KH jednotlivě (A.4/B.2), nebo do souhrnné
     * věty (A.5/B.3). Běžné doklady se uvádějí jednotlivě s DIČ protistrany a celkovou
     * částkou dokladu včetně daně nad limit. Vybraná oprava patří jednotlivě bez ohledu
     * na částku, chybějící DIČ u ní řeší kontrola příslušného oddílu. Výjimkou je vystavená
     * oprava L (§ 42a) odběrateli bez českého DIČ: metodika GFŘ k A.4 řadí plnění bez
     * tuzemského DIČ odběratele do A.5 bez ohledu na limit.
     *
     * „Doklad" podle pokynů GFŘ (KH Časté dotazy, oddíl IX): opravný doklad podle § 42 je
     * samostatné plnění, rozhoduje jeho vlastní částka opravy, bez ohledu na oddíl původního
     * dokladu. Oprava výše daně podle § 43 se uvádí jako opravené plnění, rozhoduje jeho
     * opravená celková částka ({@see appendSection43Corrections()}).
     */
    public static function reportedIndividually(float $documentTotalCzk, string $dic, ?string $badDebt, float $threshold, bool $sale = false): bool
    {
        if ($sale && $badDebt === 'L' && $dic === '') {
            return false;
        }
        return self::isSelectedCorrection($badDebt) || ($dic !== '' && abs($documentTotalCzk) > $threshold);
    }

    /** Kontrolní hlášení od tohoto roku značí vybrané druhy oprav příznaky L, F a S (vedle P a A). */
    public const SELECTED_CORRECTION_CODES_FROM_YEAR = 2027;

    /**
     * Je příznak `zdph_44` vybranou opravou, která jde do A.4/B.2 bez ohledu na limit? Platí pro
     * všechny hodnoty kromě N: P a A (nedobytná pohledávka § 46 a § 74b, § 44 do 31. 3. 2019)
     * i nové L (§ 42a, § 74a), F (§ 46fa) a S (drobná pohledávka § 46 odst. 1 písm. i),
     * pohledávka po splatnosti § 74b odst. 3 a 4) z XSD DPHKH1 pro období od 1. 1. 2027.
     */
    public static function isSelectedCorrection(?string $badDebt): bool
    {
        return $badDebt !== null && $badDebt !== '' && $badDebt !== 'N';
    }

    /** @param list<array<string,mixed>> $rows @return array<string,int> */
    private static function correctionCounts(array $rows): array
    {
        $codes = array_filter(array_column($rows, 'kh_bad_debt'), self::isSelectedCorrection(...));
        $counts = array_count_values($codes);
        ksort($counts);
        return $counts;
    }

    /**
     * Příznak `zdph_44` z klasifikace v podobě platné pro KH za daný rok a oddíl. Jediné
     * místo, které rozhoduje, zda se kód z číselníku zapíše tak, jak je.
     *
     * Upozornění v XSD DPHKH1: KH za období před 1. 1. 2027 nese jen N, P nebo A. Nové kódy
     * se proto převádějí podle tehdejších pokynů: S a F jsou podtypy opravy nedobytné
     * pohledávky (§ 46 odst. 1 písm. i), § 46fa; v B.2 S = § 74b odst. 3 a 4, dříve součást P)
     * → P; L (§ 42a / § 74a, osoba přestala být plátcem) do vybraných oprav nepatřilo → N.
     * Shodně převádějí automatické opravy {@see section46CorrectionCode()} a
     * {@see section74bCorrectionCode()}.
     *
     * F (§ 46fa) zná jen A.4. V B.2 v žádném roce neexistuje: dlužník na opravu věřitele
     * podle § 46fa opravuje odpočet podle § 74b, tedy P.
     */
    public static function khBadDebtCode(?string $code, int $khYear, bool $sale): string
    {
        $code = $code === null || $code === '' ? 'N' : $code;
        if (!$sale && $code === 'F') {
            return 'P';
        }
        if ($khYear >= self::SELECTED_CORRECTION_CODES_FROM_YEAR) {
            return $code;
        }
        return match ($code) {
            'S', 'F' => 'P',
            'L'      => 'N',
            default  => $code,
        };
    }

    /**
     * Upozornění na doklady, u kterých KH nese jiný příznak opravy než klasifikace
     * ({@see khBadDebtCode()}). Text se drží oddílu, do kterého doklad reálně šel.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<string>
     */
    private static function remappedBadDebtWarnings(array $rows, int $khYear): array
    {
        $warnings = [];
        foreach ($rows as $row) {
            foreach ($row['kh_bad_debt_remapped'] ?? [] as $from => $to) {
                $number = (string) (($row['varsymbol'] ?? '') ?: ($row['vendor_invoice_number'] ?? '') ?: 'bez čísla');
                $warnings[] = ($row['source'] ?? '') !== 'sale' && $from === 'F'
                    ? "Doklad {$number}: příznak opravy „F“ (§ 46fa) v KH B.2 neexistuje, uveden je jako „P“ "
                        . '(oprava odpočtu podle § 74b). Ověřte klasifikaci přijatého plnění.'
                    : "Doklad {$number}: příznak opravy „{$from}“ z klasifikace platí v KH až od období "
                        . self::SELECTED_CORRECTION_CODES_FROM_YEAR . ", za rok {$khYear} je uveden jako „{$to}“.";
            }
        }
        return $warnings;
    }

    private function appendPostRegistrationWarnings(array &$warnings, array $rows, int $supplierId, string $start, string $end): void
    {
        $repairs = [];
        $checkDeductionAtDeregistration = false;
        foreach ($rows as $row) {
            foreach ($row['kh_post_registration_codes'] as $code => $_) {
                $sale = $row['source'] === 'sale';
                $number = (string) (($sale ? $row['varsymbol'] : $row['vendor_invoice_number']) ?: 'bez čísla');
                $law = $sale ? ($code === 'F' ? '§ 46fa' : '§ 42a') : '§ 74a';
                $lines = $sale ? 'ř. 14 a současně 1 nebo 2' : 'ř. 48 a současně 40 nebo 41';
                $checkDeductionAtDeregistration = $checkDeductionAtDeregistration || !$sale;
                $repairs[] = $end < '2025-01-01'
                    ? "Doklad {$number} ({$law}): ověřte právní důvod a období opravy. Evidenční řádky 14 a 48 v přiznání před rokem 2025 nebyly."
                    : "Doklad {$number} ({$law}): ověřte vykázání v KH za období, do kterého spadá poslední zdaňovací období registrace, "
                        . "a v dodatečném přiznání k DPH za toto poslední zdaňovací období ({$lines}).";
            }
        }
        if ($repairs === []) {
            return;
        }

        $dayAfterEnd = (new \DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d');
        $history = $this->db->pdo()->prepare(
            'SELECT effective_from, is_vat_payer FROM supplier_vat_status_history '
            . 'WHERE supplier_id = ? AND effective_from <= ? ORDER BY effective_from, id',
        );
        $history->execute([$supplierId, $dayAfterEnd]);
        $lastPayerDay = null;
        $wasPayer = null;
        foreach ($history as $status) {
            $isPayer = (bool) $status['is_vat_payer'];
            if ($isPayer) {
                $lastPayerDay = null;
            } elseif ($wasPayer === true) {
                $lastPayerDay = (new \DateTimeImmutable($status['effective_from']))->modify('-1 day')->format('Y-m-d');
            }
            $wasPayer = $isPayer;
        }

        array_push($warnings, ...array_values(array_unique($repairs)));
        if ($lastPayerDay === null) {
            $warnings[] = 'Pro kontrolu oprav po skončení registrace doložte datum zániku plátcovství a poslední zdaňovací období.';
        } else {
            $when = $this->formatDate($lastPayerDay);
            $where = $lastPayerDay >= $start ? 'spadá do zvoleného období KH' : 'spadá před zvolené období KH';
            $warnings[] = "Poslední evidovaný den plátcovství {$when} {$where}. "
                . 'Před vykázáním ověřte podle rozhodnutí, že jde o registraci související s původním plněním.';
        }
        $warnings[] = 'Příznak L nebo F označuje opravu v KH. Ověřte datum původního plnění, právní důvod, vykazované období a částky přiznání včetně evidenčního řádku.';
        if ($checkDeductionAtDeregistration && $end >= '2025-01-01') {
            $warnings[] = 'U opravy podle § 74a ověřte, zda je třeba upravit také snížení odpočtu vykázané při zrušení registrace na ř. 45 přiznání.';
        }
    }

    /**
     * Příznak B.2 pro korekci odpočtu dlužníka podle § 74b odst. 3 a 4 (závazek po splatnosti,
     * i obnova po úhradě). Od KH za období 2027 je to S, P od té doby znamená jen opravu
     * navázanou na opravu věřitele. Do roku 2026 včetně dodatečných KH jen P.
     */
    public static function section74bCorrectionCode(int $khYear): string
    {
        return self::khBadDebtCode('S', $khYear, false);
    }

    /**
     * Příznak A.4 pro věřitelskou opravu § 46 (i obnovu po úhradě podle důvodu původní opravy).
     * Od KH za období 2027 má drobná pohledávka § 46 odst. 1 písm. i) příznak S, ostatní
     * nedobytné pohledávky P. Do roku 2026 včetně dodatečných KH jen P.
     */
    public static function section46CorrectionCode(int $khYear, ?string $legalGround): string
    {
        return $legalGround === 'small_receivable' ? self::khBadDebtCode('S', $khYear, true) : 'P';
    }

    /** Normalizace vstupního data (Y-m-d) — null pokud prázdné/neplatné. */
    private function normalizeDate(?string $date): ?string
    {
        $date = trim((string) $date);
        if ($date === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($date))->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Datum, které MUSÍ být platné. `normalizeDate()` vrací u nesmyslu null, takže zadané
     * datum tiše zmizelo z XML a uživatel se to nedozvěděl — u data, kterým běží lhůta,
     * je to nepřijatelné. Prázdný vstup → null (povinnost řeší volající).
     */
    private function requireValidDate(?string $date): ?string
    {
        if (trim((string) $date) === '') {
            return null;
        }
        $normalized = $this->normalizeDate($date);
        if ($normalized === null) {
            throw new PostingException('kh_d_zjist_invalid', 'Neplatné datum zjištění důvodů.', 422);
        }
        return $normalized;
    }

    /**
     * Č.j. výzvy správce daně (XSD c_jed_vyzvy, maxLength 32). Prázdné → null.
     *
     * Tvar 99999999/99/9999-99999-999999 hlídáme sami: XSD kontroluje jen délku, a dřívější
     * `mb_substr(..., 0, 32)` překlep tiše zkomolil a poslal do XML — správce daně pak
     * odpověď nespáruje s výzvou. Oddělovače uživatel často vynechá, nahradí mezerami nebo
     * zkopíruje z PDF s typografickou pomlčkou, proto se nejdřív sjednotí.
     */
    private function normalizeVyzva(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        // Libovolná směs mezer, lomítek a pomlček (i typografických) mezi částmi je jeden oddělovač.
        $unified = trim(preg_replace(['~\p{Cf}+~u', '~[\s\p{Z}/\p{Pd}\x{2212}]+~u'], ['', '/'], $value) ?? '', '/');
        $digits = preg_replace('~[\s\p{Z}\p{Cf}]+~u', '', $value) ?? '';
        if (preg_match('~^(\d{1,8})/(\d{2})/(\d{4})/(\d{5})/(\d{6})$~D', $unified, $parts) === 1
            || preg_match('/^(\d{1,8})(\d{2})(\d{4})(\d{5})(\d{6})$/D', $digits, $parts) === 1) {
            return sprintf('%s/%s/%s-%s-%s', $parts[1], $parts[2], $parts[3], $parts[4], $parts[5]);
        }
        throw new PostingException(
            'kh_vyzva_ref_invalid',
            'Č.j. výzvy musí být ve tvaru 99999999/99/9999-99999-999999.',
            422,
        );
    }

    /**
     * Datum + N pracovních dnů (§ 101f odst. 2 — lhůta následného KH). Víkendy a svátky
     * se nepočítají; výsledek je vždy pracovní den.
     */
    private static function addWorkingDays(string $from, int $days): string
    {
        return CzechWorkingDays::addWorkingDays($from, $days);
    }

    /**
     * RYCHLÁ ODPOVĚĎ NA VÝZVU (§ 101g) — KH bez jediného řádku oddílů A/B/C.
     *
     * XSD to vyžaduje doslova: „V případě použití této volby nesmějí být vyplněny řádky
     * v oddílech A, B i C… vyplnění údajů o Plátci a Záhlaví je pro další zpracování
     * nezbytné." Proto se tahle větev vůbec nedotýká sběru sekcí — ne že by je odfiltrovala,
     * ona je nesbírá.
     *
     * @return array{xml: string, summary: array<string,mixed>, warnings: list<string>, missing_rates: list<array<string,mixed>>}
     */
    private function buildQuickReply(
        int $supplierId,
        int $year,
        int $month,
        string $period,
        string $variant,
        string $forma,
        string $vyzvaOdp,
        string $cJedVyzvy,
        ?int $quarter,
        int $endMonth,
        string $end,
    ): array {
        $supplier = $this->loadSupplier($supplierId, $end);
        $warnings = $this->validateSupplier($supplier, $period, true);
        $warnings[] = $vyzvaOdp === 'B'
            ? 'Rychlá odpověď na výzvu: „Nemám povinnost podat kontrolní hlášení za období." '
                . 'Hlášení je bez oddílů A/B/C — ověřte, že za období opravdu nevznikla povinnost.'
            : 'Rychlá odpověď na výzvu: „Potvrzuji správnost naposledy podaného kontrolního '
                . 'hlášení." Podáním se nemění žádná data.';
        $warnings[] = 'Odpověď na výzvu se podává do 5 pracovních dnů od oznámení výzvy '
            . '(resp. do 17 dnů od dodání do datové schránky) — termín si ohlídejte, aplikace '
            . 'datum dodání výzvy nezná.';

        [$dom, $dphkh] = EpoEnvelope::create('DPHKH1', '03.01');

        $vetaD = $dom->createElement('VetaD');
        $vetaD->setAttribute('dokument', 'KH1');
        $vetaD->setAttribute('k_uladis', 'DPH');
        if ($period === 'quarterly' && $quarter !== null) {
            $vetaD->setAttribute('ctvrt', (string) $quarter);
        } else {
            $vetaD->setAttribute('mesic', (string) $month);
        }
        $vetaD->setAttribute('rok', (string) $year);
        $vetaD->setAttribute('d_poddp', date('d.m.Y'));
        $vetaD->setAttribute('khdph_forma', $forma);
        $vetaD->setAttribute('c_jed_vyzvy', $cJedVyzvy);
        $vetaD->setAttribute('vyzva_odp', $vyzvaOdp);
        $dphkh->appendChild($vetaD);

        $vetaP = $dom->createElement('VetaP');
        EpoSupplierBlockBuilder::fillVetaP($vetaP, $supplier);
        $dphkh->appendChild($vetaP);

        $deadlineMonth = $endMonth + 1;
        $deadlineYear = $year;
        if ($deadlineMonth > 12) { $deadlineMonth -= 12; $deadlineYear++; }

        return [
            'xml'      => $dom->saveXML() ?: '',
            'summary'  => [
                'period'              => $period === 'quarterly' && $quarter !== null
                    ? sprintf('%04d-Q%d', $year, $quarter)
                    : sprintf('%04d-%02d', $year, $month),
                'a1_count'            => 0,
                'a2_count'            => 0,
                'a4_count'            => 0,
                'a5_count_aggregated' => 0,
                'b1_count'            => 0,
                'b2_count'            => 0,
                'b3_count_aggregated' => 0,
                'submission_deadline' => CzechWorkingDays::deadline($deadlineYear, $deadlineMonth),
                'variant'             => $variant,
                'khdph_forma'         => $forma,
                'is_follow_up'        => $forma === 'N' || $forma === 'E',
                'is_vyzva_odpoved'    => true,
                'vyzva_odp'           => $vyzvaOdp,
                'd_zjist'             => null,
                'c_jed_vyzvy'         => $cJedVyzvy,
            ],
            'warnings' => $warnings,
            'missing_rates' => [],
        ];
    }

    /**
     * Hranice období výkazu (start, end, kvartál) — sdílené build() i invoiceSections().
     * Kvartál končí posledním dnem měsíce quarter*3 NEZÁVISLE na předaném $month (jinak
     * build(..., 4, 'quarterly') utne období na duben a zahodí květen+červen). Stejná
     * logika jako DphBookBuilder::build().
     *
     * @return array{0:string, 1:string, 2:?int, 3:int} [start, end, quarter|null, endMonth]
     */
    private static function periodBounds(int $year, int $month, string $period): array
    {
        if ($period === 'quarterly') {
            $quarter = (int) ceil($month / 3);
            $startMonth = ($quarter - 1) * 3 + 1;
            $endMonth = $quarter * 3;
            $start = sprintf('%04d-%02d-01', $year, $startMonth);
        } else {
            $quarter = null;
            $endMonth = $month;
            $start = sprintf('%04d-%02d-01', $year, $month);
        }
        $end = (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $endMonth)))
            ->modify('last day of this month')->format('Y-m-d');
        return [$start, $end, $quarter, $endMonth];
    }

    /**
     * Per-doklad zařazení do sekcí KH (audit 2026-07 C8' — křížová kontrola DPHDP3↔KH).
     * Vrací TÉTOŽ směrování jako build() (sdílené {@see buildSections()}), jen keyed per
     * faktura + s efektivní sekcí, ať se reconciliation nerozejde s reálně podaným
     * hlášením. Read-only, bez XML. section=null = doklad se do KH nevykazuje (osvobozené,
     * dovoz ze 3. země, plnění bez nároku).
     *
     * @return list<array{invoice_id:int, source:string, doc_number:?string, section:?string,
     *                     base_total:float, base21:float, base12:float}>
     */
    public function invoiceSections(int $supplierId, int $year, int $month, string $period = 'monthly'): array
    {
        [$start, $end] = self::periodBounds($year, $month, $period);
        return $this->buildSections($supplierId, $start, $end)['invoices'];
    }

    /**
     * Podklad křížové kontroly z jednoho průchodu: zařazení dokladů jako {@see invoiceSections()}
     * a vybrané opravy, které v KH chybí, protože protistrana nemá platné české DIČ.
     *
     * @return array{invoices:list<array<string,mixed>>, corrections_without_dic:list<array<string,mixed>>}
     */
    public function crossCheckSections(int $supplierId, int $year, int $month, string $period = 'monthly'): array
    {
        [$start, $end] = self::periodBounds($year, $month, $period);
        $warnings = [];
        $excluded = [];
        $invoices = $this->finalSections($supplierId, $year, $month, $period, $start, $end, $warnings, $excluded)['invoices'];
        return [
            'invoices' => $invoices,
            'corrections_without_dic' => array_values(array_filter($excluded, static fn (array $row): bool =>
                $row['excluded_reason'] === 'missing_dic' && self::isSelectedCorrection($row['kh_bad_debt'] ?? null))),
        ];
    }

    /**
     * Projekce kanonických řádků (VatLedgerService) na sekce KH. Nahrazuje 5 původních
     * SQL kolektorů + loadInvoiceVatBreakdown. Per faktura agregujeme základ/daň po
     * sazbách + příznaky sekce, pak směrujeme:
     *   - A.1 = vystavený reverse charge
     *   - A.2 = pořízení zboží z JČS (kh_section A.2; samovyměřená daň ze služby)
     *   - A.4/A.5 = vystavená tuzemská zdanitelná (nad/do limitu + DIČ)
     *   - B.1 = přijatý tuzemský RC (ne A.2)
     *   - B.2/B.3 = přijatá tuzemská zdanitelná
     * Práh `abs()`, plnění bez DIČ → sumace, bez zdanitelného základu → vyloučeno.
     *
     * @return array{a1:list<array<string,mixed>>, a2:list<array<string,mixed>>,
     *   a4:list<array<string,mixed>>, a5:array<string,mixed>, b1:list<array<string,mixed>>,
     *   b2:list<array<string,mixed>>, b3:array<string,mixed>, missing_rates:list<array<string,mixed>>}
     */
    private function finalSections(int $supplierId, int $year, int $month, string $period, string $start, string $end, array &$warnings, array &$excluded = [], bool $includeDrafts = false, ?array $documentIds = null, ?DimensionFilter $dimension = null): array
    {
        $r = $this->buildSections($supplierId, $start, $end, $includeDrafts, $documentIds, $dimension);
        ['a1' => $a1, 'a2' => $a2, 'a4' => $a4, 'a5' => $a5, 'b1' => $b1, 'b2' => $b2, 'b3' => $b3] = $r['sections'];
        $missingRates = $r['missing_rates'];
        // #238: doklady v cizí měně bez kurzu — akce je při stažení doplní z ČNB.
        if ($missingRates !== []) {
            $warnings[] = 'Chybí kurz u dokladů v cizí měně: '
                . implode(', ', VatLedgerService::missingExchangeRateLabels($missingRates))
                . '. Při stažení XML se doplní z ČNB.';
        }
        $a1 = $this->filterRequiredDic($a1, 'A.1', $warnings, $excluded);
        $b1 = $this->filterRequiredDic($b1, 'B.1', $warnings, $excluded);
        // A.2 — doplnění identifikace dodavatele. Řádek se nevyřazuje ani bez ní; musí
        // předcházet rekapitulaci VetaC, ať celk_zd_a2 sedí s tím, co odešlo.
        $a2 = $this->resolveA2Identification($a2, $warnings);
        $this->appendPostRegistrationWarnings($warnings, array_merge($a4, $a5['docs'], $b2, $b3['docs']), $supplierId, $start, $end);
        $a4 = $this->filterKhAttributeConflicts($a4, 'A.4', $warnings, $excluded);
        $b2 = $this->filterKhAttributeConflicts($b2, 'B.2', $warnings, $excluded);
        array_push($warnings, ...self::remappedBadDebtWarnings(
            array_merge($a4, $a5['docs'], $b2, $b3['docs']),
            $year,
        ));
        foreach ($a5['docs'] as $row) {
            if (($row['kh_bad_debt'] ?? null) === 'L') {
                $warnings[] = 'Doklad ' . ((string) ($row['varsymbol'] ?? '') ?: 'bez čísla') . ' s příznakem opravy „L“ je v KH A.5, '
                    . 'protože odběratel nemá české DIČ. Má-li ho, doplňte ho na kartě partnera a převezměte na doklad, oprava pak půjde do A.4.';
            }
        }
        // § 74b korekce odpočtu dlužníka — do B.2 VŽDY (i pod 10 000 Kč), zdph_44 P, od 2027 S;
        // musí předcházet rekapitulaci VetaC, ať pln23/pln5 sedí s DPHDP3 ř. 40/41.
        $this->appendSection74bCorrections($b2, $supplierId, $year, $month, $period, $warnings, $excluded);
        // § 46 věřitelská oprava u nedobytné pohledávky — zrcadlo výše na vydané straně:
        // do A.4 VŽDY (i pod 10 000 Kč), zdph_44 P, u drobné pohledávky od 2027 S, před VetaC.
        $this->appendSection46Corrections($a4, $supplierId, $year, $month, $period, $warnings, $excluded);
        // § 43 oprava výše daně — opravný doklad do období původního plnění, A.4/A.5
        // (dodavatel) nebo B.2/B.3 (odběratel), před rekapitulací VetaC.
        $this->appendSection43Corrections($a4, $a5, $b2, $b3, $supplierId, $year, $month, $period, $warnings);
        $a4 = $this->filterRequiredDic($a4, 'A.4', $warnings, $excluded, selectedCorrectionsOnly: true);
        $b2 = $this->filterRequiredDic($b2, 'B.2', $warnings, $excluded, selectedCorrectionsOnly: true);

        $outside = $r['outside'];
        if ($dimension !== null) {
            // Oddíly jsou určené jako ve skutečném KH (všechny řádky dokladů, opravy § 74b,
            // § 46 a § 43 včetně přesunu opraveného plnění mezi A.4 a A.5). Teprve teď se
            // částky omezí na díl hodnoty dimenze. Řádky oprav podíl na dimenzi nemají
            // a vypadnou (sestava DPH podle dimenze je vykazuje v řádku oprav).
            foreach (['a1' => &$a1, 'a2' => &$a2, 'a4' => &$a4, 'b1' => &$b1, 'b2' => &$b2, 'outside' => &$outside] as $kind => &$list) {
                $list = self::weightedRows($list, $kind);
            }
            unset($list);
            foreach (['a5' => &$a5, 'b3' => &$b3] as $kind => &$summary) {
                $summary['docs'] = self::weightedRows($summary['docs'], $kind);
                $summary['count'] = count($summary['docs']);
                foreach (['base21', 'vat21', 'base12', 'vat12'] as $k) {
                    $summary[$k] = array_sum(array_map(static fn (array $row): float => (float) $row[$k], $summary['docs']));
                }
            }
            unset($summary);
            // Vyřazené doklady (chybějící DIČ u přenesení, rozdílný režim) se vyřazují podle
            // celého dokladu, ale vypisují jen dílem hodnoty, stejně jako oddíly.
            $kinds = ['A.1' => 'a1', 'B.1' => 'b1', 'A.4' => 'a4', 'B.2' => 'b2'];
            $weightedExcluded = [];
            foreach ($excluded as $row) {
                array_push($weightedExcluded, ...self::weightedRows([$row], $kinds[(string) ($row['excluded_section'] ?? '')] ?? 'a4'));
            }
            $excluded = $weightedExcluded;
            foreach ($r['dimension_unassigned'] as $u) {
                $warnings[] = sprintf(
                    'Doklad %s: rozpis DPH nejde přiřadit k položkám s různými dimenzemi, základ %s Kč a DPH %s Kč '
                        . 've výpisu za hodnotu dimenze nejsou (sestava DPH podle dimenze je vykazuje samostatně).',
                    $u['doc'] !== '' ? $u['doc'] : 'bez čísla',
                    number_format($u['base'], 2, ',', ' '),
                    number_format($u['vat'], 2, ',', ' '),
                );
            }
        }

        return ['a1' => $a1, 'a2' => $a2, 'a4' => $a4, 'a5' => $a5, 'b1' => $b1, 'b2' => $b2, 'b3' => $b3,
                'missing_rates' => $missingRates, 'outside' => $outside, 'invoices' => $r['invoices']];
    }

    /** Klíče agregace dokladu, které se u filtru dimenze sčítají i po dílech hodnoty. */
    private const WEIGHTED_KEYS = [
        'all_base21' => true, 'all_vat21' => true, 'all_base12' => true, 'all_vat12' => true, 'all_base0' => true,
        'a1_by_code' => true, 'b1_by_code' => true,
        'has_a1' => true, 'has_a2' => true, 'has_b1' => true, 'is_pomer' => true,
        'dom_base21' => true, 'dom_vat21' => true, 'dom_base12' => true, 'dom_vat12' => true,
        'a2_base21' => true, 'a2_vat21' => true, 'a2_base12' => true, 'a2_vat12' => true,
        'kh_regime_codes' => true, 'kh_bad_debt_codes' => true,
    ];

    /**
     * Řádky oddílu s částkami omezenými na díl hodnoty dimenze (`dimension_w`). Řádek bez
     * dílů (oprava § 46, § 74b, samostatná § 43) a řádek s nulovým dílem vypadne.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private static function weightedRows(array $rows, string $kind): array
    {
        $out = [];
        foreach ($rows as $row) {
            $w = $row['dimension_w'] ?? null;
            if ($w === null) {
                continue;
            }
            $code = (string) ($row['kod_pred_pl'] ?? '');
            $amounts = match ($kind) {
                'a1' => ['base' => (float) ($w['a1_by_code'][$code] ?? 0.0)],
                'a2' => ['base21' => $w['a2_base21'], 'vat21' => $w['a2_vat21'], 'base12' => $w['a2_base12'], 'vat12' => $w['a2_vat12']],
                'b1' => ($b1 = $w['b1_by_code'][$code] ?? ['base21' => 0.0, 'vat21' => 0.0, 'base12' => 0.0, 'vat12' => 0.0])
                    + ['base' => $b1['base21'] + $b1['base12']],
                'outside' => ['base21' => $w['all_base21'], 'vat21' => $w['all_vat21'], 'base12' => $w['all_base12'],
                    'vat12' => $w['all_vat12'], 'base0' => $w['all_base0']],
                default => ['base21' => $w['dom_base21'], 'vat21' => $w['dom_vat21'], 'base12' => $w['dom_base12'], 'vat12' => $w['dom_vat12']],
            };
            if (array_filter($amounts, static fn (float $v): bool => abs($v) >= 0.005) === []) {
                continue;
            }
            unset($row['dimension_w']);
            $out[] = $amounts + $row;
        }
        return $out;
    }

    /** Oddíly KH v pořadí výkazu; `none` = doklady evidence DPH mimo KH. */
    public const SOUPIS_SECTIONS = ['A.1', 'A.2', 'A.4', 'A.5', 'B.1', 'B.2', 'B.3', 'none'];

    /**
     * Soupis dokladů po oddílech KH (issue #142) — evidence pro kontrolu správce daně.
     *
     * Čte TENTÝŽ výsledek {@see finalSections()}, ze kterého build() skládá XML, takže
     * zařazení dokladu (limit 10 000 Kč na DOKLAD, DIČ, vyřazení konfliktních řádků,
     * opravy § 46 / § 74b) nemůže mít vlastní kopii pravidla.
     *
     * Částky: řádky nesou haléřové hodnoty tak, jak jdou do věty KH (2 desetinná místa).
     * Součty oddílu se počítají v haléřích: u vět s jednotlivými doklady (A.1, A.2, A.4,
     * B.1, B.2) jako součet řádků, u souhrnných vět A.5/B.3 z nezaokrouhlených částek
     * dokladů a zaokrouhlují se až na konci — přesně jako hodnota věty A.5/B.3 v XML.
     *
     * `$dimension` (jeden typ) zúží soupis na díl dokladů připadající na hodnotu dimenze:
     * částky řádků jsou jen díl položek hodnoty ({@see VatLedgerService::iterateRows()}),
     * zařazení do oddílu (limit 10 000 Kč) se ale dál posuzuje podle CELÉHO dokladu.
     * Opravy § 43, § 46 a § 74b ve filtrovaném soupisu nejsou.
     *
     * @return array{period: array<string,mixed>, sections: array<string, array{rows: list<array<string,mixed>>, totals: array<string,mixed>}>,
     *               excluded: list<array<string,mixed>>, warnings: list<string>}
     */
    public function sectionDocuments(int $supplierId, int $year, int $month, string $period = 'monthly', ?DimensionFilter $dimension = null): array
    {
        [$start, $end, $quarter] = self::periodBounds($year, $month, $period);
        $warnings = [];
        $excludedRaw = [];
        $s = $this->finalSections($supplierId, $year, $month, $period, $start, $end, $warnings, $excludedRaw, false, null, $dimension);

        $map = [
            'A.1' => [$s['a1'], 'sale'], 'A.2' => [$s['a2'], 'purchase'], 'A.4' => [$s['a4'], 'sale'],
            'A.5' => [$s['a5']['docs'], 'sale'], 'B.1' => [$s['b1'], 'purchase'], 'B.2' => [$s['b2'], 'purchase'],
            'B.3' => [$s['b3']['docs'], 'purchase'], 'none' => [$s['outside'], null],
        ];
        $sections = [];
        foreach ($map as $section => [$rows, $defaultSource]) {
            $out = [];
            foreach ($rows as $row) {
                $out[] = self::soupisRow($section, $row, $defaultSource);
            }
            $aggregate = match ($section) { 'A.5' => $s['a5'], 'B.3' => $s['b3'], default => null };
            $sections[$section] = ['rows' => $out, 'totals' => self::soupisTotals($out, $aggregate)];
        }
        $excluded = [];
        foreach ($excludedRaw as $row) {
            $excluded[] = self::soupisRow((string) $row['excluded_section'], $row, null)
                + ['reason' => (string) $row['excluded_reason']];
        }

        return [
            'period' => [
                'year' => $year, 'month' => $month, 'period_type' => $period, 'quarter' => $quarter,
                'start' => $start, 'end' => $end,
                'label' => $quarter !== null ? sprintf('%d. čtvrtletí %04d', $quarter, $year) : sprintf('%02d/%04d', $month, $year),
            ],
            'sections' => $sections,
            'excluded' => $excluded,
            'warnings' => $warnings,
        ];
    }

    /**
     * Zařazení dokladů do oddílů KH pro sloupec „KH" Knihy DPH.
     *
     * Čte TENTÝŽ výsledek {@see finalSections()} jako XML i soupis (#142), takže Kniha
     * nemá vlastní kopii pravidla: limit 10 000 Kč na doklad, DIČ, příznak opravy
     * nedobytné pohledávky, doklad bez částky, vyřazené řádky i opravy § 74b a § 46. Na rozdíl
     * od podání umí zahrnout koncepty, protože Kniha je pracovní žurnál a koncept v ní
     * má ukázat oddíl, do kterého po vystavení půjde.
     *
     * Klíč je {@see documentSectionKey()}, hodnota množina oddílů dokladu (smíšený doklad
     * může být současně v A.1 a A.4). Doklad, který v KH není, v mapě chybí.
     *
     * Zařazení dokladu závisí jen na jeho vlastních řádcích (limit, DIČ i konflikty se
     * posuzují per doklad), proto `$documentIds` smí výpočet zúžit na vybrané doklady;
     * opravy § 74b, § 46 a § 43 se přidají za celé období jako bez zúžení.
     *
     * @param array{sale?: list<int>, purchase?: list<int>}|null $documentIds
     * @return array<string, array<string,true>>
     */
    public function documentSections(int $supplierId, int $year, int $month, string $period = 'monthly', bool $includeDrafts = false, ?array $documentIds = null): array
    {
        [$start, $end] = self::periodBounds($year, $month, $period);
        $warnings = [];
        $excluded = [];
        $s = $this->finalSections($supplierId, $year, $month, $period, $start, $end, $warnings, $excluded, $includeDrafts, $documentIds);
        $map = [
            'A.1' => $s['a1'], 'A.2' => $s['a2'], 'A.4' => $s['a4'], 'A.5' => $s['a5']['docs'],
            'B.1' => $s['b1'], 'B.2' => $s['b2'], 'B.3' => $s['b3']['docs'],
        ];
        $out = [];
        foreach ($map as $section => $rows) {
            foreach ($rows as $row) {
                $key = self::documentSectionKey($row);
                if ($key !== null) {
                    $out[$key][$section] = true;
                }
                // Opravené plnění § 43 nese i oddíl svých oprav (řádek opravy v Knize DPH).
                foreach ($row['s43_ids'] ?? [] as $s43Id) {
                    $out[self::documentSectionKey(['s43_id' => $s43Id])][$section] = true;
                }
            }
        }
        return $out;
    }

    /**
     * Klíč dokladu v {@see documentSections()}: identita kanonického řádku
     * ({@see VatLedgerService::documentIdentity()}), u opravy § 74b `s74b:<id přijaté faktury>`,
     * u věřitelské opravy § 46 `s46:<id vydané faktury>`, u opravy výše daně § 43
     * `s43:<id záznamu opravy>`. Oprava má vlastní klíč, protože se vykazuje v jiném období
     * nebo jiném oddílu než opravovaný doklad.
     *
     * @param array<string,mixed> $row
     */
    public static function documentSectionKey(array $row): ?string
    {
        if (isset($row['s74b_purchase_invoice_id'])) {
            return 's74b:' . (int) $row['s74b_purchase_invoice_id'];
        }
        if (isset($row['s46_invoice_id'])) {
            return 's46:' . (int) $row['s46_invoice_id'];
        }
        if (isset($row['s43_id'])) {
            return 's43:' . (int) $row['s43_id'];
        }
        if (!isset($row['source'], $row['invoice_id'])) {
            return null;
        }
        return VatLedgerService::documentIdentity($row);
    }

    /**
     * Do kterých oddílů KH může kanonický řádek ledgeru přispět. Jediné místo pravidla pro
     * směrování řádku ({@see buildSections()}) i pro sloupec Knihy DPH: A.1/A.2/B.1 podle
     * klasifikace, tuzemská část jen řádky s nárokem (přijaté bez řádku přiznání, kód 42,
     * do KH nepatří), bez přenesené daně a se sekcí odpovídající směru dokladu. Který
     * z dvojice A.4/A.5 nebo B.2/B.3 to bude, rozhoduje doklad, ne řádek.
     *
     * Přenesenou daň posuzuje KLASIFIKACE řádku, ne příznak v hlavičce dokladu. Smíšený
     * doklad (řádek § 92a + řádek kódu 40 s daní dodavatele) vykazuje přiznání na ř. 10
     * i ř. 40, takže tuzemský řádek patří do B.2/B.3 stejně jako na ř. 40.
     *
     * @param array<string,mixed> $r
     * @return list<string>
     */
    public static function rowSections(array $r): array
    {
        $kh = $r['kh_section'] ?? null;
        if (in_array($kh, ['A.1', 'A.2', 'B.1'], true)) {
            return [$kh];
        }
        $sale = ($r['source'] ?? '') === 'sale';
        $domestic = $sale ? ['A.4', 'A.5'] : ['B.2', 'B.3'];
        $eligible = $sale || ($r['dphdp3_line'] ?? null) !== null;
        return $eligible && in_array($kh, $domestic, true) && empty($r['classification_reverse_charge']) ? $domestic : [];
    }

    /** @param array<string,mixed> $r */
    private static function soupisRow(string $section, array $r, ?string $defaultSource): array
    {
        $source = (string) ($r['source'] ?? $defaultSource ?? '');
        if ($source === '') {
            $source = str_starts_with($section, 'A.') && $section !== 'A.2' ? 'sale' : 'purchase';
        }
        // Evidenční číslo dokladu přesně tak, jak jde do věty KH (c_evid_dd).
        $docNumber = $source === 'sale'
            ? (string) ($r['varsymbol'] ?? $r['vendor_invoice_number'] ?? '')
            : (string) ($r['vendor_invoice_number'] ?? '');
        $dic = match ($section) {
            'A.2'   => (string) ($r['k_stat'] ?? '') . (string) ($r['vatid_dod'] ?? ''),
            'none'  => (string) ($r['counterparty_dic'] ?? ''),
            default => self::cleanDic($r['counterparty_dic'] ?? ''),
        };
        $h = static fn (mixed $v): int => (int) round(((float) $v) * 100);
        if ($section === 'A.1') {
            // VetaA1 nese jen základ (zakl_dane1) bez rozpadu sazeb — daň přiznává odběratel.
            $cents = ['base21' => null, 'vat21' => null, 'base12' => null, 'vat12' => null,
                      'base_total' => $h($r['base'] ?? 0), 'vat_total' => 0];
        } else {
            $b21 = $h($r['base21'] ?? 0); $v21 = $h($r['vat21'] ?? 0);
            $b12 = $h($r['base12'] ?? 0); $v12 = $h($r['vat12'] ?? 0);
            $cents = ['base21' => $b21, 'vat21' => $v21, 'base12' => $b12, 'vat12' => $v12,
                      'base_total' => $b21 + $b12 + $h($r['base0'] ?? 0), 'vat_total' => $v21 + $v12];
        }
        $amounts = array_map(static fn (?int $c): ?float => $c === null ? null : $c / 100, $cents);

        return [
            'section'           => $section,
            'source'            => $source,
            'invoice_id'        => isset($r['invoice_id']) ? (int) $r['invoice_id'] : (isset($r['purchase_invoice_id']) ? (int) $r['purchase_invoice_id'] : null),
            'doc_number'        => $docNumber,
            'internal_number'   => isset($r['internal_number']) ? (string) $r['internal_number'] : null,
            'counterparty_name' => (string) ($r['counterparty_name'] ?? ''),
            'counterparty_dic'  => $dic,
            'tax_date'          => $r['tax_date'] ?? null,
            'kod_pred_pl'       => $r['kod_pred_pl'] ?? null,
            'kh_regime_code'    => $r['kh_regime_code'] ?? null,
            'kh_bad_debt'       => $r['kh_bad_debt'] ?? null,
            'is_correction'     => self::isSelectedCorrection($r['kh_bad_debt'] ?? null),
        ] + $amounts;
    }

    /**
     * Součty oddílu v haléřích. Souhrnná věta (A.5/B.3) se v XML skládá z nezaokrouhlených
     * částek dokladů a zaokrouhluje až výsledek — součet se proto bere z agregátu, ne z řádků.
     *
     * @param list<array<string,mixed>> $rows
     * @param array<string,mixed>|null $aggregate
     * @return array<string,mixed>
     */
    private static function soupisTotals(array $rows, ?array $aggregate): array
    {
        $keys = ['base21', 'vat21', 'base12', 'vat12', 'base_total', 'vat_total'];
        $cents = array_fill_keys($keys, 0);
        foreach ($rows as $row) {
            foreach ($keys as $k) {
                $cents[$k] += (int) round(((float) ($row[$k] ?? 0)) * 100);
            }
        }
        $rowsCents = $cents;
        if ($aggregate !== null) {
            foreach (['base21', 'vat21', 'base12', 'vat12'] as $k) {
                $cents[$k] = (int) round(((float) $aggregate[$k]) * 100);
            }
            $cents['base_total'] = $cents['base21'] + $cents['base12'];
            $cents['vat_total'] = $cents['vat21'] + $cents['vat12'];
        }
        $totals = ['count' => count($rows)];
        foreach ($keys as $k) {
            $totals[$k] = $cents[$k] / 100;
        }
        // DPHDP3 vykazuje celé koruny: zaokrouhluje se až součet, nikdy jednotlivé řádky.
        $totals['base_total_whole'] = (float) round($cents['base_total'] / 100);
        $totals['vat_total_whole'] = (float) round($cents['vat_total'] / 100);
        // Haléřový rozdíl mezi součtem zaokrouhlených řádků a souhrnnou větou (A.5/B.3).
        $totals['rounding_difference'] = ($cents['base_total'] - $rowsCents['base_total']
            + $cents['vat_total'] - $rowsCents['vat_total']) / 100;
        return $totals;
    }

    /**
     * Jádro směrování dokladů do sekcí KH — postaví jak agregované sekce (pro build()),
     * tak per-doklad tagy s efektivní sekcí (pro invoiceSections() / křížovou kontrolu C8')
     * z JEDNÉ projekce kanonických řádků, aby se KH výkaz a jeho reconciliation nikdy
     * nerozešly.
     *
     * @return array{sections: array<string,mixed>, invoices: list<array<string,mixed>>}
     */
    private function buildSections(int $supplierId, string $start, string $end, bool $includeDrafts = false, ?array $documentIds = null, ?DimensionFilter $dimension = null): array
    {
        // Konstanty pro rok OBDOBÍ výkazu (ne aktuální) — zpětně generované KH za
        // staré období musí použít tehdejší limit/sazby.
        $periodYear = (int) substr($start, 0, 4);
        $itemThreshold = $this->taxConstants->khItemThreshold($periodYear);
        $bucket = $this->taxConstants->vatBucketThreshold($periodYear);

        // Agregace kanonických řádků per (zdroj, faktura). Koncepty jen pro Knihu DPH
        // ({@see documentSections()}), podané hlášení je nikdy nenese.
        // Daňová pojistka (issue #238): non-CZK doklad bez kurzu by se do KH dostal
        // s náhradním kurzem 1.0 (cizí měna jako CZK). NEházíme chybu — vrátíme doklady
        // bez kurzu, akce je při stažení doplní z ČNB (náhled jen varuje).
        //
        // Doklad se vydá ke směrování hned, jak jeho řádky skončí: evidence vrací řádky
        // jednoho dokladu za sebou (ORDER BY … id dokladu, id položky), takže se nedrží
        // agregace celého období najednou. Pořadí dokladů zůstává pořadím prvního výskytu.
        //
        // S filtrem dimenze se čtou VŠECHNY řádky dokladu: zařazení do oddílu, vyřazení
        // (rozdílný režim, chybějící DIČ) i nulový doklad po odpočtu zálohy (§ 37a) se
        // posuzují jako ve skutečném KH. Vedle se sčítají díly řádků připadající na hodnotu
        // (`w`), na které se částky výpisu omezí až v {@see finalSections()}.
        $missingByDoc = [];
        $unassigned = [];
        $documents = (function () use ($supplierId, $start, $end, $includeDrafts, $documentIds, $dimension, $bucket, $periodYear, &$missingByDoc, &$unassigned): \Generator {
            $inv = [];
            $currentKey = null;
            $finished = [];
            $rows = $dimension === null
                ? $this->ledger->iterateRows($supplierId, $start, $end, $includeDrafts, $documentIds)
                : $this->ledger->iterateRowsWithDimensionShare($supplierId, $start, $end, $dimension, $includeDrafts, $documentIds);
            foreach ($rows as $r) {
                VatLedgerService::collectMissingExchangeRate($missingByDoc, $r);
                $key = VatLedgerService::documentIdentity($r);
                if ($key !== $currentKey) {
                    if ($currentKey !== null) {
                        yield $inv[$currentKey];
                        unset($inv[$currentKey]);
                        $finished[$currentKey] = true;
                    }
                    if (isset($finished[$key])) {
                        throw new \LogicException("Řádky evidence DPH dokladu {$key} nejdou za sebou.");
                    }
                    $currentKey = $key;
                }
                if (!isset($inv[$key])) {
                    $inv[$key] = [
                        'source'                => $r['source'],
                        'invoice_id'            => (int) $r['invoice_id'],
                        'varsymbol'             => $r['doc_number'],
                        'vendor_invoice_number' => $r['vendor_invoice_number'],
                        'document_kind'         => $r['document_kind'] ?? null,
                        // Číslo opravované faktury (rodiče dobropisu) pro obrannou pojistku KH.
                        'parent_vendor_invoice_number' => $r['parent_vendor_invoice_number'] ?? null,
                        'tax_date'              => $r['tax_date'],
                        // Pro soupis dokladů oddílu (issue #142) — do XML se nepropisují.
                        'counterparty_name'     => (string) ($r['counterparty_name'] ?? ''),
                        'internal_number'       => $r['doc_number'],
                        'all_base21' => 0.0, 'all_vat21' => 0.0, 'all_base12' => 0.0, 'all_vat12' => 0.0, 'all_base0' => 0.0,
                        // Tuzemský oddíl nese jen české DIČ: cizí DIČ na dokladu s českou daní
                        // by oříznutím prefixu dalo neplatné české DIČ ({@see CounterpartyDic}).
                        'dic'                   => CounterpartyDic::khDic($r['counterparty_dic']),
                        'dic_raw'               => $r['counterparty_dic'], // syrové VAT ID pro A.2 (EU alfanum.)
                        'country_iso2'          => $r['country_iso2'],
                        'country_is_eu'         => $r['country_is_eu'],
                        'total_czk'             => (float) $r['total_with_vat_czk'],
                        // KH kód předmětu plnění (RC) z klasifikace. Doklad může nést VÍC režimů
                        // § 92 najednou (stavební práce + odpad), a XSD chce větu A.1/B.1 per kód —
                        // proto se základ i daň sčítají PER KÓD, ne do jednoho čísla za doklad.
                        // Dřív tu byl skalár, který přepsala poslední neprázdná hodnota, takže
                        // celý doklad odešel pod jedním (často cizím) kódem.
                        'a1_by_code'            => [],
                        'b1_by_code'            => [],
                        'has_a1' => false, 'has_a2' => false, 'has_b1' => false, 'is_pomer' => false,
                        'dom_base21' => 0.0, 'dom_vat21' => 0.0, 'dom_base12' => 0.0, 'dom_vat12' => 0.0,
                        'a2_base21' => 0.0, 'a2_vat21' => 0.0, 'a2_base12' => 0.0, 'a2_vat12' => 0.0,
                        'kh_regime_codes' => [], 'kh_bad_debt_codes' => [], 'kh_bad_debt_remapped' => [],
                        'kh_post_registration_codes' => [],
                    ];
                    if ($dimension !== null) {
                        $inv[$key]['w'] = array_intersect_key($inv[$key], self::WEIGHTED_KEYS);
                    }
                }
                if (isset($r['dimension_unassigned'])) {
                    $unassigned[$key] = ($unassigned[$key] ?? ['doc' => (string) ($r['doc_number'] ?? $r['vendor_invoice_number'] ?? ''),
                        'base' => 0.0, 'vat' => 0.0]);
                    $unassigned[$key]['base'] += (float) $r['base_czk'];
                    $unassigned[$key]['vat'] += (float) $r['vat_czk'];
                }
                $targets = [[(float) $r['base_czk'], (float) $r['vat_czk'], false]];
                if ($dimension !== null) {
                    $targets[] = [(float) $r['dimension_selected']['base_czk'], (float) $r['dimension_selected']['vat_czk'], true];
                }
                foreach ($targets as [$base, $vat, $weighted]) {
                    if ($weighted) {
                        $g = &$inv[$key]['w'];
                    } else {
                        $g = &$inv[$key];
                    }
                    if ($r['kh_section'] === 'A.1') $g['has_a1'] = true;
                    if ($r['kh_section'] === 'A.2') $g['has_a2'] = true;
                    if ($r['kh_section'] === 'B.1') $g['has_b1'] = true;
                    if (!empty($r['vat_deduction_partial'])) $g['is_pomer'] = true;
                    $rowKodPredPl = (string) ($r['kod_pred_pl'] ?? '');
                    $rateKind = VatLedgerService::rateBucket((float) $r['vat_rate'], $bucket);
                    $is21 = $rateKind === VatLedgerService::RATE_BASIC;
                    $is12 = $rateKind === VatLedgerService::RATE_REDUCED;
                    if ($is21) { $g['all_base21'] += $base; $g['all_vat21'] += $vat; }
                    elseif ($is12) { $g['all_base12'] += $base; $g['all_vat12'] += $vat; }
                    else { $g['all_base0'] += $base; }
                    // Rozřazení základu/daně do KH kbelíků PODLE SEKCE klasifikace — každá položka
                    // přispěje jen do JEDNÉ sekce. Tím se mixed faktura (např. §92 RC řádek +
                    // běžný 21% řádek) rozdělí správně (RC část do A.1/B.1, zdanitelná do A.4/B.2),
                    // místo aby celý součet spadl do jedné sekce (issue — audit KH/DPH 2026-07).
                    // Přijaté bez nároku (kód 42, dphdp3_line=NULL) do KH nepatří ({@see rowSections()}).
                    switch ($r['kh_section']) {
                        case 'A.1': // tuzemský §92 dodavatel — jen základ (VetaA1 nemá sazbové sloupce)
                            $g['a1_by_code'][$rowKodPredPl] = ($g['a1_by_code'][$rowKodPredPl] ?? 0.0) + $base;
                            break;
                        case 'A.2': // přeshraniční samovyměřené (§ 24 služby, § 25 pořízení zboží z JČS)
                            if ($is21) { $g['a2_base21'] += $base; $g['a2_vat21'] += $vat; }
                            elseif ($is12) { $g['a2_base12'] += $base; $g['a2_vat12'] += $vat; }
                            break;
                        case 'B.1': // tuzemský §92 příjemce — samovyměřená daň (vat z rcSelfAssess)
                            $b1 = $g['b1_by_code'][$rowKodPredPl]
                                ?? ['base21' => 0.0, 'vat21' => 0.0, 'base12' => 0.0, 'vat12' => 0.0];
                            if ($is21) { $b1['base21'] += $base; $b1['vat21'] += $vat; }
                            elseif ($is12) { $b1['base12'] += $base; $b1['vat12'] += $vat; }
                            $g['b1_by_code'][$rowKodPredPl] = $b1;
                            break;
                        default:
                            // Tuzemská plnění výhradně s explicitní KH sekcí. Řádky DPH přiznání
                            // bez KH sekce (např. vývoz nebo služba do EU) sem nepatří.
                            if (self::rowSections($r) !== []) {
                                $g['kh_regime_codes'][(string) ($r['kh_regime_code'] ?? '0')] = true;
                                // Příznak opravy v podobě platné pro rok KH: kódy L/F/S před 2027
                                // a F v B.2 převede {@see khBadDebtCode()}, oddíl se pak určí
                                // z převedené hodnoty (L → N může doklad poslat do souhrnu).
                                $rawBadDebt = (string) ($r['kh_bad_debt'] ?? 'N');
                                if ($rawBadDebt === 'L' || ($rawBadDebt === 'F' && $r['source'] === 'sale')) {
                                    $g['kh_post_registration_codes'][$rawBadDebt] = true;
                                }
                                $badDebt = self::khBadDebtCode($rawBadDebt, $periodYear, $r['source'] === 'sale');
                                $g['kh_bad_debt_codes'][$badDebt] = true;
                                if ($badDebt !== $rawBadDebt && $rawBadDebt !== '') {
                                    $g['kh_bad_debt_remapped'][$rawBadDebt] = $badDebt;
                                }
                                if ($is21) { $g['dom_base21'] += $base; $g['dom_vat21'] += $vat; }
                                elseif ($is12) { $g['dom_base12'] += $base; $g['dom_vat12'] += $vat; }
                            }
                    }
                    unset($g);
                }
            }
            if ($currentKey !== null) {
                yield $inv[$currentKey];
            }
        })();

        $a1 = []; $a2 = []; $a4 = []; $b1 = []; $b2 = [];
        // `docs` = doklady, ze kterých se souhrnná věta skládá (soupis oddílu, issue #142).
        $a5 = ['count' => 0, 'base21' => 0.0, 'vat21' => 0.0, 'base12' => 0.0, 'vat12' => 0.0, 'docs' => []];
        $b3 = ['count' => 0, 'base21' => 0.0, 'vat21' => 0.0, 'base12' => 0.0, 'vat12' => 0.0, 'docs' => []];
        $invoices = [];
        // Doklady z evidence DPH, které do žádného oddílu KH nepatří (soupis „mimo KH").
        $outside = [];
        // Identifikace dokladu pro soupis; XML emise tyhle klíče nečte.
        // S filtrem dimenze nese řádek i díly dokladu připadající na hodnotu (`dimension_w`).
        $meta = static fn (array $g): array => [
            'source'            => $g['source'],
            'document_kind'     => $g['document_kind'],
            'invoice_id'        => $g['invoice_id'],
            'counterparty_name' => $g['counterparty_name'],
            'internal_number'   => $g['internal_number'],
        ] + (isset($g['w']) ? ['dimension_w' => $g['w']] : []);

        // Per-doklad tag pro křížovou kontrolu C8' (VatCrossCheckService::invoiceSections).
        // Mixed doklad přispívá do VÍCE sekcí (RC část do A.1/B.1 + tuzemská do A.4/A.5/B.2/B.3),
        // proto emitujeme řádek za KAŽDOU sekci se základem, který do ní reálně spadl. Kontrola 1
        // (A.4/A.5) čte base21+base12, kontrola 2 (B.1) čte base_total (= B.1 základ) → base_total
        // = base21+base12 dané sekce. Dřív se tagovala jen jedna sekce z celo-dokladového základu.
        $tag = function (array $g, string $section, float $base21, float $base12) use (&$invoices): void {
            $invoices[] = [
                'invoice_id' => $g['invoice_id'],
                'source'     => $g['source'],
                'document_kind' => $g['document_kind'],
                'doc_number' => $g['source'] === 'sale' ? $g['varsymbol'] : $g['vendor_invoice_number'],
                'section'    => $section,
                'base_total' => $base21 + $base12,
                'base21'     => $base21,
                'base12'     => $base12,
            ];
        };

        foreach ($documents as $g) {
            $taggedBefore = count($invoices);
            // Limit 10 000 Kč (§ 101e) posuzuje {@see reportedIndividually()} podle celkové
            // částky DOKLADU včetně daně; u opravného dokladu § 42 je to jeho vlastní částka.
            // U vyúčtování zálohy je to částka po odpočtu zálohy (doplatek/přeplatek), protože
            // řádek odpočtu podle § 37a je položkou téhož dokladu: GFŘ, KH Časté dotazy,
            // oddíl VI (dodavatel): doplatek 8 470 Kč z plnění 60 500 Kč jde do A.5, přeplatek
            // 15 730 Kč do A.4 („celková hodnota plnění na daňovém dokladu").
            // Tuzemská zdanitelná část faktury (může být 0 u čistě RC/osvobozeného dokladu).
            // Faktura může přispět SOUČASNĚ do RC sekce (A.1/B.1/A.2) i do A.4/A.5/B.2/B.3
            // (mixed doklad) — proto žádný `continue`, sekce se vyhodnocují nezávisle.
            $domZero = self::isNilKhAmount($g['dom_base21'], $g['dom_vat21'], $g['dom_base12'], $g['dom_vat12']);

            if ($g['source'] === 'sale') {
                // A.1 — tuzemský režim přenesení (§ 92a–92e, kód 25s). Jen položky sekce A.1.
                if ($g['has_a1']) {
                    // Věta per kód předmětu plnění (XSD), rekapitulace VetaC jednou za doklad.
                    $a1Total = 0.0;
                    foreach ($g['a1_by_code'] as $code => $codeBase) {
                        // PHP číselný klíč pole automaticky přetypuje na int — zpět na string.
                        $code = (string) $code;
                        if (abs($codeBase) < 0.005) {
                            continue;
                        }
                        $a1[] = ['counterparty_dic' => $g['dic_raw'], 'vendor_invoice_number' => $g['varsymbol'],
                                 'tax_date' => $g['tax_date'], 'base' => $codeBase,
                                 'kod_pred_pl' => $code !== '' ? $code : null] + $meta($g);
                        $a1Total += $codeBase;
                    }
                    if (abs($a1Total) >= 0.005) {
                        $tag($g, 'A.1', $a1Total, 0.0);
                    }
                }
                // A.4/A.5 — tuzemská zdanitelná část (RC/osvobozené/EU dodání/vývoz nepřispěly).
                if (!$domZero) {
                    $regimeCodes = array_keys($g['kh_regime_codes']);
                    $badDebtCodes = array_keys($g['kh_bad_debt_codes']);
                    $row = ['varsymbol' => $g['varsymbol'], 'tax_date' => $g['tax_date'], 'counterparty_dic' => $g['dic'],
                            'base21' => $g['dom_base21'], 'vat21' => $g['dom_vat21'],
                            'base12' => $g['dom_base12'], 'vat12' => $g['dom_vat12'],
                            'kh_regime_code' => count($regimeCodes) === 1 ? $regimeCodes[0] : null,
                            'kh_bad_debt' => count($badDebtCodes) === 1 ? $badDebtCodes[0] : null,
                            'kh_attribute_conflict' => count($regimeCodes) > 1 || count($badDebtCodes) > 1,
                            'kh_bad_debt_remapped' => $g['kh_bad_debt_remapped'],
                            'kh_post_registration_codes' => $g['kh_post_registration_codes'],
                            'kh_total_czk' => $g['total_czk']] + $meta($g);
                    if (count($badDebtCodes) > 1 || self::reportedIndividually($g['total_czk'], $g['dic'], $row['kh_bad_debt'], $itemThreshold, true)) {
                        $a4[] = $row;
                        $tag($g, 'A.4', $g['dom_base21'], $g['dom_base12']);
                    } else {
                        $a5['count']++; $a5['base21'] += $g['dom_base21']; $a5['vat21'] += $g['dom_vat21'];
                        $a5['base12'] += $g['dom_base12']; $a5['vat12'] += $g['dom_vat12'];
                        $a5['docs'][] = $row;
                        $tag($g, 'A.5', $g['dom_base21'], $g['dom_base12']);
                    }
                }
            } else { // purchase
                // A.2 — přijatá plnění od OSOBY NEUSAZENÉ V TUZEMSKU, kde daň přiznává
                // příjemce (§ 108): pořízení zboží z JČS (§ 25), přijetí služby (§ 24 /
                // § 9 odst. 1), zboží s instalací. Rozhoduje režim plnění, ne sídlo
                // dodavatele — samovyměření od dodavatele ze 3. země sem patří stejně
                // jako od dodavatele z EU, jen bez identifikace ({@see a2Identification()},
                // issue #53). Historie: migrace 0129 to z A.2 vyřadila, 0130 vrátila zpět;
                // pravidlo proto drží KÓD, ne řádek v číselníku — seed `vat_classifications`
                // u kódu 24 drží `kh_section = 'A.2'` a novou přepínací migraci nepřidávat.
                if ($g['has_a2']) {
                    $a2[] = ['vendor_invoice_number' => $g['vendor_invoice_number'], 'tax_date' => $g['tax_date'],
                             'counterparty_dic' => $g['dic_raw'], 'country_iso2' => $g['country_iso2'],
                             'country_is_eu' => $g['country_is_eu'],
                             'base21' => $g['a2_base21'], 'vat21' => $g['a2_vat21'],
                             'base12' => $g['a2_base12'], 'vat12' => $g['a2_vat12']] + $meta($g);
                }
                // B.1 — tuzemský režim přenesení (§ 92a–92e) příjemce. Per-sazbové agregáty
                // nesou i samovyměřenou daň (vat z rcSelfAssess) — B.1 ji vykazuje, ne jen základ.
                if ($g['has_b1']) {
                    // Věta per kód předmětu plnění (XSD), rekapitulace VetaC jednou za doklad.
                    $b1Base21 = 0.0;
                    $b1Base12 = 0.0;
                    foreach ($g['b1_by_code'] as $code => $sums) {
                        // PHP číselný klíč pole automaticky přetypuje na int — zpět na string.
                        $code = (string) $code;
                        $b1[] = ['counterparty_dic' => $g['dic_raw'], 'vendor_invoice_number' => $g['vendor_invoice_number'],
                                 'tax_date' => $g['tax_date'], 'base' => $sums['base21'] + $sums['base12'],
                                 'base21' => $sums['base21'], 'vat21' => $sums['vat21'],
                                 'base12' => $sums['base12'], 'vat12' => $sums['vat12'],
                                 'kod_pred_pl' => $code !== '' ? $code : null] + $meta($g);
                        $b1Base21 += $sums['base21'];
                        $b1Base12 += $sums['base12'];
                    }
                    $tag($g, 'B.1', $b1Base21, $b1Base12);
                }
                // B.2/B.3 — tuzemská přijatá zdanitelná (s nárokem). RC bez KH sekce (dovoz
                // ze 3. země kód 25) a plnění bez nároku (kód 42) do dom_* nepřispěly.
                if (!$domZero) {
                    $badDebtCodes = array_keys($g['kh_bad_debt_codes']);
                    $row = ['vendor_invoice_number' => $g['vendor_invoice_number'], 'tax_date' => $g['tax_date'],
                            'counterparty_dic' => $g['dic'], 'base21' => $g['dom_base21'], 'vat21' => $g['dom_vat21'],
                            'base12' => $g['dom_base12'], 'vat12' => $g['dom_vat12'], 'is_pomer' => $g['is_pomer'],
                            'document_kind' => $g['document_kind'],
                            'parent_vendor_invoice_number' => $g['parent_vendor_invoice_number'],
                            'kh_bad_debt' => count($badDebtCodes) === 1 ? $badDebtCodes[0] : null,
                            'kh_attribute_conflict' => count($badDebtCodes) > 1,
                            'kh_bad_debt_remapped' => $g['kh_bad_debt_remapped'],
                            'kh_post_registration_codes' => $g['kh_post_registration_codes'],
                            'kh_total_czk' => $g['total_czk']] + $meta($g);
                    if (count($badDebtCodes) > 1 || self::reportedIndividually($g['total_czk'], $g['dic'], $row['kh_bad_debt'], $itemThreshold)) {
                        $b2[] = $row;
                        $tag($g, 'B.2', $g['dom_base21'], $g['dom_base12']);
                    } else {
                        $b3['count']++; $b3['base21'] += $g['dom_base21']; $b3['vat21'] += $g['dom_vat21'];
                        $b3['base12'] += $g['dom_base12']; $b3['vat12'] += $g['dom_vat12'];
                        $b3['docs'][] = $row;
                        $tag($g, 'B.3', $g['dom_base21'], $g['dom_base12']);
                    }
                }
            }
            if (count($invoices) === $taggedBefore) {
                $outside[] = [
                    'varsymbol' => $g['varsymbol'], 'vendor_invoice_number' => $g['vendor_invoice_number'],
                    'tax_date' => $g['tax_date'], 'counterparty_dic' => $g['dic_raw'],
                    'base21' => $g['all_base21'], 'vat21' => $g['all_vat21'],
                    'base12' => $g['all_base12'], 'vat12' => $g['all_vat12'], 'base0' => $g['all_base0'],
                ] + $meta($g);
            }
        }

        return [
            'sections' => ['a1' => $a1, 'a2' => $a2, 'a4' => $a4, 'a5' => $a5, 'b1' => $b1, 'b2' => $b2, 'b3' => $b3],
            'invoices' => $invoices,
            'outside' => $outside,
            'missing_rates' => array_values($missingByDoc),
            'dimension_unassigned' => array_values($unassigned),
        ];
    }

    /** @return list<string> warnings — is_vat_payer v $s je stav k poslednímu dni období (viz build) */
    private function validateSupplier(array $s, string $period = 'monthly', ?bool $payerDuringPeriod = null): array
    {
        $w = [];
        if (!$s['is_vat_payer'] && !($payerDuringPeriod ?? false)) {
            // Identifikovaná osoba (§ 6g–6l, issue #94) KH nepodává NIKDY (§ 101c
            // jen plátci) — přeshraniční povinnosti pokrývá DPHDP3 typ I + SHV.
            $w[] = !empty($s['is_identified'])
                ? 'Identifikovaná osoba kontrolní hlášení nepodává (§ 101c — jen plátci DPH). Přeshraniční plnění patří do přiznání DPH (typ I) a souhrnného hlášení.'
                : 'Tenant nebyl v průběhu období plátcem DPH — KH nemusí být relevantní.';
        }
        if ($period === 'quarterly' && ($s['taxpayer_type'] ?? '') === 'po') {
            $w[] = 'Právnické osoby podávají kontrolní hlášení VŽDY měsíčně (§ 101e odst. 1 zákona 235/2004 Sb.). Kvartální podání je povoleno pouze fyzickým osobám.';
        }
        if (empty($s['financial_office_code'])) $w[] = 'Chybí kód finančního úřadu.';
        if (empty($s['dic'])) $w[] = 'Chybí DIČ.';
        return $w;
    }

    private function loadSupplier(int $supplierId, ?string $statusDate = null): array
    {
        return EpoSupplierBlockBuilder::loadSupplier($this->db->pdo(), $supplierId, $statusDate);
    }


    /**
     * KH „Kód předmětu plnění" (VetaA1/VetaB1.kod_pred_pl) z klasifikace. Není-li na
     * klasifikaci vyplněn, spadne na '5' (odpad/šrot §92c) + jednorázový warning —
     * nejčastější tuzemský RC jsou ale stavební/montážní práce (§92e, kód '4').
     *
     * @param list<string> $warnings by-ref
     */
    private function resolveKodPredPl(?string $value, array &$warnings): string
    {
        if ($value !== null && $value !== '') {
            return $value;
        }
        $w = 'U některých plnění v přenesené povinnosti není na klasifikaci vyplněn kód '
           . 'předmětu plnění — použit default „5" (odpad/šrot §92c). Ověřte správný kód '
           . '(stavební/montážní práce = „4").';
        if (!in_array($w, $warnings, true)) {
            $warnings[] = $w;
        }
        return '5';
    }

    /**
     * Tuzemské přenesení a vybrané opravy vyžadují české DIČ. Řádek bez platného DIČ se
     * vyřadí i z rekapitulace VetaC.
     *
     * @param list<array<string,mixed>> $rows
     * @param list<string> $warnings
     * @return list<array<string,mixed>>
     */
    private function filterRequiredDic(array $rows, string $section, array &$warnings, array &$excluded, bool $selectedCorrectionsOnly = false): array
    {
        return array_values(array_filter($rows, static function (array $row) use ($section, &$warnings, &$excluded, $selectedCorrectionsOnly): bool {
            if (($selectedCorrectionsOnly && !self::isSelectedCorrection($row['kh_bad_debt'] ?? null))
                || self::isValidCzechDic($row['counterparty_dic'] ?? '')) {
                return true;
            }
            $number = (string) ($row['varsymbol'] ?? $row['vendor_invoice_number'] ?? 'bez čísla');
            $warnings[] = "Doklad {$number} nelze uvést v KH {$section}: chybí platné české DIČ protistrany. Doplňte ho na kartě partnera a převezměte na doklad.";
            $excluded[] = $row + ['excluded_section' => $section, 'excluded_reason' => 'missing_dic'];
            return false;
        }));
    }

    /**
     * Doplní řádkům A.2 identifikaci dodavatele (`k_stat` + `vatid_dod`).
     * Řádek se NEVYŘAZUJE ani tehdy, když identifikaci sestavit nejde — prázdné
     * „Identifikace dodavatele“ je podle metodiky GFŘ správný stav, ne vada
     * ({@see a2Identification()} a komentář u emisního bloku VetaA2).
     *
     * Varování dostane jen dodavatel SE SÍDLEM V EU bez použitelného VAT ID: tam jde
     * skoro vždy o nekompletní údaj na kontaktu, který lze před podáním doplnit. U 3. země
     * je prázdná identifikace běžný stav a uživatel nemá co doplnit — varování na každý
     * zahraniční SaaS doklad by bylo jen šum.
     *
     * @param list<array<string,mixed>> $rows
     * @param list<string> $warnings by-ref
     * @return list<array<string,mixed>>
     */
    private function resolveA2Identification(array $rows, array &$warnings): array
    {
        $out = [];
        foreach ($rows as $row) {
            $ident = self::a2Identification(
                $row['country_iso2'] ?? null,
                !empty($row['country_is_eu']),
                $row['counterparty_dic'] ?? null,
            );
            if ($ident['vatid_dod'] === '' && !empty($row['country_is_eu'])) {
                $number = (string) ($row['vendor_invoice_number'] ?? '') ?: 'bez čísla';
                $warnings[] = "Doklad {$number} půjde do KH A.2 bez identifikace dodavatele: "
                    . 'u dodavatele z EU chybí DIČ registrace k DPH (VAT ID). Doplňte ho na '
                    . 'kontaktu před podáním; EPO jinak vypíše propustné chyby č. 58 a č. 60.';
            }
            $out[] = $row + $ident;
        }
        return $out;
    }

    /**
     * Identifikace dodavatele pro KH oddíl A.2 (VetaA2.k_stat + vatid_dod), s prázdnými
     * řetězci tam, kde ji sestavit nejde.
     *
     * NEVRACÍ `null` a není to filtr: plnění od dodavatele bez EU DIČ do A.2 PATŘÍ —
     * dokumentace `vatid_dod` v dphkh1.xsd i metodická informace GFŘ k vyplnění KH
     * shodně uvádějí, že včetně „identifikace zahraniční osoby povinné k dani“ pole
     * „Identifikace dodavatele“ zůstává prázdné, a EPO na to reaguje jen PROPUSTNýMI
     * chybami č. 58 / č. 60 (issue #53).
     *
     * Rozhoduje EXISTENCE DIČ registrace k DPH v členském státě, ne sídlo dodavatele:
     * osoba se sídlem ve 3. zemi může být registrovaná k DPH v EU (a pak identifikaci má),
     * neplátce se sídlem v EU registraci nemá (a pak ji nemá). U sídla mimo EU se proto
     * kód státu bere z prefixu samotného VAT ID, ne ze země kontaktu.
     *
     * Public static: stejné pravidlo potřebuje i Kniha DPH (sloupec „KH“), ať se výkaz
     * a Kniha nerozejdou.
     *
     * @return array{k_stat: string, vatid_dod: string} prázdné řetězce = bez identifikace
     */
    public static function a2Identification(?string $countryIso2, bool $countryIsEu, ?string $vatId): array
    {
        $none = ['k_stat' => '', 'vatid_dod' => ''];
        // Identifikační číslo zvláštního režimu OSS pro osoby mimo EU („EU372041333") není
        // DIČ registrace v členském státě a do A.2 nepatří (dodavatel bez EU registrace).
        if (preg_match('/^EU\d+$/', preg_replace('/[^A-Z0-9]/', '', strtoupper(trim((string) $vatId))) ?? '') === 1) {
            return $none;
        }
        // Sídlo v EU: `k_stat` i číslo bez prefixu určuje registrace ({@see euVatRegistration()}),
        // ne adresa — dodavatel se sídlem v DE registrovaný v AT má `k_stat` AT a číslo U….
        if ($countryIsEu && self::khCountryCode($countryIso2) !== '') {
            $reg = self::euVatRegistration($vatId, $countryIso2);
            // A.2 je plnění od osoby neusazené v tuzemsku: české DIČ (typicky chybně
            // vyplněná země kontaktu) identifikací zahraničního dodavatele není.
            return $reg['vat_id'] === '' || $reg['k_stat'] === 'CZ' ? $none : ['k_stat' => $reg['k_stat'], 'vatid_dod' => $reg['vat_id']];
        }
        // Sídlo mimo EU (nebo neznámé): jediná použitelná identifikace je registrace
        // v členském státě, kterou nese prefix samotného VAT ID.
        $kStat = self::euVatIdPrefix($vatId);
        if ($kStat === '') {
            return $none;
        }
        $clean = self::cleanEuVatId($vatId, $kStat);
        return $clean === '' ? $none : ['k_stat' => $kStat, 'vatid_dod' => $clean];
    }

    /**
     * Kód členského státu z prefixu VAT ID, nebo '' když prefix není kód členského státu
     * anebo hodnota vůbec nevypadá jako DIČ.
     * Slouží dodavateli se sídlem mimo EU, který je přesto registrovaný k DPH v některém
     * členském státě — `k_stat` je „kód státu, který přidělil DIČ registrace k DPH“,
     * takže se řídí registrací, ne sídlem.
     *
     * Public static: totéž pravidlo potřebuje AI import přijatých dokladů
     * ({@see \MyInvoice\Service\Import\AiPdfExtractor::vatIdCountryCandidate}), kde
     * rozhoduje, jestli přijatá služba půjde na ř. 5, nebo na ř. 12. Kopie pravidla
     * v importu by se rozešla s touhle tabulkou členských států z dphkh1.xsd — a právě
     * podle ní se pak plní VetaA2 téhož dokladu.
     *
     * Tvarová kontrola není kosmetika: `clients.dic` plní i AI extrakce a formát DIČ se
     * jen VARUJE, neblokuje ({@see \MyInvoice\Service\Validation::clientWarnings}), takže do pole doteče
     * i volný text — „DEutschland s.r.o.“ po stržení oddělovačů začíná na `DE`. Bez
     * kontroly by z toho vznikla vymyšlená identifikace ve VetaA2. Tvar vychází z formátů
     * DIČ členských států: národní část je 2–12 alfanumerických znaků, obsahuje číslici
     * a před první číslicí smí stát nejvýš dvojice písmen (AT `U…`, FR dvouznakový
     * kontrolní prefix) — slovo ani slovo s číslicí uvnitř tím neprojde.
     */
    public static function euVatIdPrefix(?string $vatId): string
    {
        $s = preg_replace('/[^A-Z0-9]/', '', strtoupper(trim((string) $vatId))) ?? '';
        $prefix = substr($s, 0, 2);
        if (!in_array($prefix, self::KH_MEMBER_STATE_CODES, true)) {
            return '';
        }
        return preg_match('/^(?=[A-Z0-9]{2,12}$)[A-Z]{0,2}\d[A-Z0-9]*$/D', substr($s, 2)) === 1 ? $prefix : '';
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param list<string> $warnings
     * @return list<array<string,mixed>>
     */
    private function filterKhAttributeConflicts(array $rows, string $section, array &$warnings, array &$excluded = []): array
    {
        return array_values(array_filter($rows, static function (array $row) use ($section, &$warnings, &$excluded): bool {
            if (empty($row['kh_attribute_conflict'])) {
                return true;
            }
            $number = (string) ($row['varsymbol'] ?? $row['vendor_invoice_number'] ?? 'bez čísla');
            $warnings[] = "Doklad {$number} nelze uvést v KH {$section}: položky mají rozdílný režim plnění nebo příznak opravy. Sjednoťte klasifikaci před podáním.";
            $excluded[] = $row + ['excluded_section' => $section, 'excluded_reason' => 'attribute_conflict'];
            return false;
        }));
    }

    /**
     * Tvar českého DIČ, jak ho KH přijme do vět s protistranou. Public záměrně:
     * kdo plní `counterparty_dic`, musí umět zkontrolovat totéž ještě před podáním
     * (M-9 — pokladní prodej s cizím VAT ID by se do A.4 dostal jako české DIČ
     * osekané na číslice). Jediná definice, žádná kopie regexu.
     */
    /**
     * Nemá tuzemská zdanitelná část dokladu (A.4/A.5, B.2/B.3) v žádné sazbě základ ani
     * daň? Takový doklad se do KH neuvádí: typicky vyúčtování plně předplacené zálohy,
     * kde položka a odpočet zálohy podle § 37a dají nulu. Plnění vykázal daňový doklad
     * k přijaté platbě. Stačí jediná nenulová částka (základ nebo daň v kterékoli sazbě)
     * a doklad v KH zůstává. Jediné místo pravidla pro výkaz i Knihu DPH.
     */
    public static function isNilKhAmount(float ...$amounts): bool
    {
        foreach ($amounts as $amount) {
            if (abs($amount) >= 0.005) {
                return false;
            }
        }

        return true;
    }

    public static function isValidCzechDic(?string $dic): bool
    {
        $value = strtoupper(trim((string) $dic));
        return preg_match('/^(?:CZ)?[0-9]{1,10}$/', $value) === 1;
    }

    /** DIČ pro KH XML — odstraní CZ prefix, jen číslice. */
    /** Public static: stejnou normalizaci DIČ používá DphBookBuilder pro efektivní KH sekci. */
    public static function cleanDic(?string $dic): string
    {
        // SSOT je EpoSupplierBlockBuilder::normalizeDic — tahle metoda je jen zavedený
        // vstupní bod pro KH a zůstává kvůli volajícím.
        return EpoSupplierBlockBuilder::normalizeDic($dic);
    }

    /**
     * VAT ID dodavatele z jiného členského státu pro VetaA2.vatid_dod (KH oddíl A.2).
     *
     * Na rozdíl od českého DIČ (jen číslice, viz cleanDic) je EU VAT ID alfanumerické a
     * u řady států obsahuje písmena (IE 1234567X, AT U12345678, NL 123456789B01, …).
     * XSD vyžaduje formát BEZ kódu členského státu — odstraníme prefix země, mezery a
     * oddělovače, zachováme alfanumerickou kmenovou část.
     *
     * Strháváme JEN prefix odpovídající kódu země — buď ISO 3166 (country_iso2), nebo
     * VIES/DPH kód (u Řecka se liší: ISO "GR" vs VIES "EL", takže akceptujeme obojí).
     * NEstrháváme libovolná 2 písmena — některá DIČ mají alfanumerickou vnitrostátní
     * část (FR: „FRAB123456789" → „AB123456789", ne „123456789"). Issue #238.
     */
    public static function cleanEuVatId(?string $vatId, ?string $countryIso2): string
    {
        if (!$vatId) return '';
        $s = preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($vatId))) ?? '';
        $iso  = strtoupper(trim((string) $countryIso2)); // ISO 3166 (GR)
        $vies = self::khCountryCode($countryIso2);        // VIES/DPH kód (EL pro Řecko)
        foreach ([$vies, $iso] as $prefix) {
            if ($prefix !== '' && str_starts_with($s, $prefix)) {
                return substr($s, strlen($prefix));
            }
        }
        return $s;
    }

    /**
     * Kód státu, který DIČ registrace k DPH přidělil, a číslo BEZ tohoto kódu — dvojice
     * `k_stat` + `c_vat` (souhrnné hlášení) resp. `k_stat` + `vatid_dod` (KH A.2).
     *
     * Obě XSD (dphshv.xsd `c_vat`, dphkh1.xsd `vatid_dod`) chtějí číslo „bez kódu státu"
     * a `k_stat` jako „kód státu, který přidělil daňové identifikační číslo". Karta
     * kontaktu DIČ ukládá s prefixem, import často bez něj.
     *
     * Pořadí pravidel:
     *  1. prefix odpovídající zemi adresy (DPH kód i ISO, Řecko EL/GR) se strhne —
     *     tím zůstane zachovaná alfanumerická národní část (FR „FRAB123…" → „AB123…"),
     *  2. jinak prefix JINÉHO členského státu (tvarově platné DIČ, {@see euVatIdPrefix()})
     *     určuje `k_stat` a strhne se — dřív se tu strhával jen prefix země adresy, takže
     *     odběratel s adresou v jiném státě, než který mu DIČ přidělil, šel do SH jako
     *     `k_stat="PL" c_vat="PL5372631811"`,
     *  3. bez prefixu je `k_stat` země adresy a číslo zůstává, jak je.
     *
     * @return array{k_stat:string, vat_id:string} vat_id '' = DIČ chybí
     */
    public static function euVatRegistration(?string $vatId, ?string $countryIso2): array
    {
        $s = preg_replace('/[^A-Z0-9]/', '', strtoupper(trim((string) $vatId))) ?? '';
        $address = self::khCountryCode($countryIso2);
        if ($s === '') {
            return ['k_stat' => $address, 'vat_id' => ''];
        }
        $addressIso = strtoupper(trim((string) $countryIso2));
        foreach (array_unique([$address, $addressIso]) as $prefix) {
            if ($prefix !== '' && str_starts_with($s, $prefix)) {
                return ['k_stat' => $address, 'vat_id' => substr($s, strlen($prefix))];
            }
        }
        // Řecké DIČ zapsané s ISO kódem GR u odběratele s adresou jinde.
        $normalized = str_starts_with($s, 'GR') ? 'EL' . substr($s, 2) : $s;
        $issuer = self::euVatIdPrefix($normalized);
        if ($issuer !== '') {
            return ['k_stat' => $issuer, 'vat_id' => substr($normalized, 2)];
        }
        return ['k_stat' => $address, 'vat_id' => $s];
    }

    /**
     * Kód státu pro KH (VetaA2.k_stat / prefix VAT ID). Vychází z ISO 3166-1 alpha-2,
     * ale s odchylkami EU registru DPH: Řecko má ISO "GR", ale DPH kód "EL".
     */
    public static function khCountryCode(?string $iso2): string
    {
        $c = strtoupper(trim((string) $iso2));
        return $c === 'GR' ? 'EL' : $c;
    }

    /** Date pro KH XML — convert YYYY-MM-DD na DD.MM.YYYY (EPO datum format). */
    private function formatDate(?string $isoDate): string
    {
        if (!$isoDate) return '';
        try {
            return (new \DateTimeImmutable($isoDate))->format('d.m.Y');
        } catch (\Throwable) {
            return '';
        }
    }

    private function formatAmount(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }
}
