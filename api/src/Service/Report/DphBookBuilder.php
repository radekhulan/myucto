<?php

declare(strict_types=1);

namespace MyInvoice\Service\Report;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionFilter;
use MyInvoice\Service\Tax\BadDebt\Section46Service;
use MyInvoice\Service\Tax\BadDebt\Section74bService;
use MyInvoice\Service\Tax\Vat\Section43Service;

/**
 * Builder pro **Knihu DPH** (interní VAT žurnál).
 *
 * Není to podání FÚ — je to interní účetní pomůcka která seskupí vystavené
 * i přijaté faktury podle řádků DPH přiznání (DPHDP3) a kombinuje:
 *
 *   - **Vystavené faktury** (invoices) → sekce s prefixem `36.001`, `36.002` …
 *     (řádky 1, 2, … DPHDP3 — uskutečněná plnění)
 *   - **Přijaté faktury** (purchase_invoices) → sekce `15.040`, `15.041` …
 *     (řádky 40, 41 … — přijatá tuzemská), `43.012` + `43.043` (dovoz služby:
 *     primary i mirror pod členěním 43, jako POHODA)
 *
 * Scope = **vystavené + přijaté včetně draftů**. Drafty jsou označeny
 * `is_draft=true` v rows; UI je vizuálně odlišuje (badge "Koncept"). Storno
 * (`status='cancelled'`) je vyloučeno, proformy taky.
 *
 * Section key formát:
 *   - **15.XXX** = řádek pro přijatá plnění (sekce 15)
 *   - **36.XXX** = řádek pro vystavená plnění (sekce 36)
 *   - **43.XXX** = RC/dovozové páry — primary samovyměření (43.003/43.010/43.012 …)
 *     i mirror odpočet ř.43 (43.043); celý pár pohromadě za sekcí 36 jako POHODA
 *
 * Pokud má klasifikační kód `dphdp3_line_secondary` (typicky dovoz služby:
 * ř.12 + ř.43), pak builder generuje DVĚ sekce ze stejné faktury (data se
 * objeví ve dvou tabulkách na PDF — viz reference DPH_LIST_KH 42026.pdf).
 *
 * Periodicita: **měsíční nebo kvartální** (period 'monthly'/'quarterly'; u kvartálu
 * nese $month libovolný měsíc kvartálu, rozsah se natáhne na celé čtvrtletí).
 */
final class DphBookBuilder
{
    public function __construct(
        private readonly Connection $db,
        private readonly VatLedgerService $ledger,
        private readonly TaxConstantsRepository $taxConstants,
        // § 74b ZDPH — evidované korekce odpočtu dlužníka (ř. 40/41, KH B.2 zdph_44='P').
        private readonly Section74bService $section74b,
        // Sloupec „KH" = zařazení dokladu v kontrolním hlášení, žádná vlastní kopie pravidla.
        private readonly KontrolniHlaseniBuilder $kontrolniHlaseni,
        // § 46 ZDPH — evidované věřitelské opravy u nedobytné pohledávky (ř. 1/2, KH A.4 zdph_44='P').
        private readonly Section46Service $section46,
        // § 43 ZDPH — oprava výše daně do období původního plnění (ř. 1/2), týž zdroj jako přiznání.
        private readonly Section43Service $section43,
        // § 79/§ 79a ZDPH — korekce odpočtu při registraci a zrušení registrace (ř. 45).
        private readonly Section79Service $section79,
    ) {}

    /**
     * `$documentIds` zúží řádky dokladů na vybrané vydané a přijaté doklady (sloupec KH
     * a DPH na stránce seznamu); součty a opravy pak nepopisují celé období.
     *
     * `$dimension` zúží knihu na hodnotu dimenze (jeden typ): u dokladu rozděleného mezi
     * hodnoty zůstane jen díl řádků připadající na filtr ({@see VatLedgerService::iterateRows()}).
     * Opravy § 43, § 46, § 74b a § 79 se do filtrované knihy nepřidávají: vážou se
     * k dokladu po sazbách, ne k položkám, a podíl na hodnotě dimenze nemají. Zařazení
     * do oddílů KH (sloupec KH) zůstává podle celého dokladu.
     *
     * @param array{sale?: list<int>, purchase?: list<int>}|null $documentIds
     * @return array{
     *   period: array{year:int, month:int, period_type:string, quarter:int|null, start:string, end:string, label:string},
     *   supplier: array<string,mixed>,
     *   sections: list<array<string,mixed>>,
     *   totals: array{
     *     issued: array{base:float, vat:float, total:float},
     *     received: array{base:float, vat:float, total:float},
     *     vat_balance: float
     *   }
     * }
     */
    public function build(int $supplierId, int $year, int $month, ?string $period = null, ?array $documentIds = null, ?DimensionFilter $dimension = null): array
    {
        $period = in_array($period, ['monthly', 'quarterly'], true) ? $period : 'monthly';
        // Kvartální období: $month nese (jako u DPH přiznání) libovolný měsíc kvartálu;
        // kvartál odvodíme přes ceil($month/3) a rozsah natáhneme na celé čtvrtletí.
        $quarter = $period === 'quarterly' ? (int) ceil($month / 3) : null;
        if ($quarter !== null) {
            $start = sprintf('%04d-%02d-01', $year, ($quarter - 1) * 3 + 1);
            $end = (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $quarter * 3)))
                ->modify('last day of this month')->format('Y-m-d');
        } else {
            $start = sprintf('%04d-%02d-01', $year, $month);
            $end = (new \DateTimeImmutable($start))->modify('last day of this month')->format('Y-m-d');
        }
        // Rozhodný stav plátcovství = POSLEDNÍ DEN období knihy, ne dnešek (EPIC VH-04).
        $supplier = $this->loadSupplier($supplierId, $end);

        // Konstanty pro rok období (číselník daňových konstant, admin override).
        $vatBucket = $this->taxConstants->vatBucketThreshold($year);

        // Zařazení dokladů do oddílů KH za totéž období, vč. konceptů (Kniha je pracovní žurnál).
        $khSections = $this->kontrolniHlaseni->documentSections($supplierId, $year, $month, $period, true, $documentIds);

        // Kanonické řádky ze sdílené VatLedgerService (vč. draftů — Kniha je pracovní
        // žurnál). Seskupíme per (doklad, kód, sazba) do jednoho řádku přehledu a
        // zařadíme do sekcí dle dphdp3_line (+ mirror 43, + ř.47 majetek).
        $sections = [];
        $groups = $this->groupLedgerRows($supplierId, $start, $end, $documentIds, $dimension, $unassigned);
        foreach ($groups as $g) {
            $scope = $g['source'] === 'sale' ? 'issued' : 'received';
            $line = $g['dphdp3_line'];
            if ($line === null) {
                // Kód s vědomě prázdným řádkem (např. 42 "bez nároku na odpočet") do
                // Knihy DPH nepatří — přeskočíme. Fallback dle sazby použij jen pro
                // doklady úplně bez klasifikace (chybějící, ne vyloučená).
                if (($g['code'] ?? '') !== '') {
                    continue;
                }
                $line = match (VatLedgerService::rateBucket((float) $g['vat_rate'], $vatBucket)) {
                    VatLedgerService::RATE_BASIC   => $g['source'] === 'sale' ? '1' : '40',
                    VatLedgerService::RATE_REDUCED => $g['source'] === 'sale' ? '2' : '41',
                    default                        => null,
                };
            }
            $cls = [
                'code'                  => $g['code'] ?? '',
                'label'                 => $g['label'] !== '' ? $g['label'] : '(bez klasifikace)',
                'dphdp3_line'           => $line,
                'dphdp3_line_secondary' => $g['dphdp3_line_secondary'],
                'kh_section'            => $this->effectiveKhSection($g, $khSections),
                'vat_rate'              => $g['vat_rate'],
            ];
            $row = $this->toBookRow($g);
            $this->addToSection($sections, $scope, $cls, $row);

            // Secondary (ř.43/44 mirror odpočet u RC / dovozu služby). U plnění bez nároku
            // na odpočet ('none', § 72/4) se mirror POTLAČÍ — konzistentně s DPHDP3
            // (VatClassificationMapper) a KH: výstupní samovyměření zůstává, odpočet ne.
            // Zrcadlový odpočet ze samovyměření (ř. 43/44) počítá TÝŽ pravidlo jako přiznání
            // ({@see DphLineProjection::secondaryAmounts()}): poměrný nárok § 75 ho krátí.
            // Ostatní secondary řádky (ř. 51 u prodeje majetku) i ř. 47 Kniha ukazuje
            // s částkami primárního řádku jako dosud.
            $secondary = $cls['dphdp3_line_secondary'];
            if (!empty($secondary) && empty($g['vat_deduction_none'])) {
                $secondaryRow = $row;
                if (DphLineProjection::isSelfAssessmentMirror($secondary)) {
                    [$secondaryBase, $secondaryVat] = DphLineProjection::secondaryAmounts($g, $secondary);
                    $secondaryRow = $this->toBookRow(['base_czk' => $secondaryBase, 'vat_czk' => $secondaryVat] + $g);
                }
                $this->addToSection($sections, $scope, array_merge($cls, [
                    'dphdp3_line'           => $secondary,
                    'dphdp3_line_secondary' => null,
                    'is_secondary'          => true,
                ]), $secondaryRow);
            }
            // ř.47 — hodnota pořízeného majetku (primary nebo secondary v 40-45).
            if ($g['is_fixed_asset']) {
                $p = (int) ($cls['dphdp3_line'] ?? 0);
                $s = (int) ($cls['dphdp3_line_secondary'] ?? 0);
                if (($p >= 40 && $p <= 45) || ($s >= 40 && $s <= 45)) {
                    $this->addToSection($sections, $scope, array_merge($cls, [
                        'dphdp3_line'           => '47',
                        'dphdp3_line_secondary' => null,
                        'is_secondary'          => true,
                    ]), $row);
                }
            }
        }

        // EVIDOVANÉ korekce §74b (dlužník) — snížení/obnovení odpočtu za období vstupují do
        // sekcí přijatých ř.40/41 se znaménkem z periodCorrectionLines (snížení záporně,
        // obnova kladně), aby součet odpočtu Knihy DPH seděl s ř. 40/41 DPHDP3 po korekci.
        // EVIDOVANÉ opravy §46 (věřitel) jsou zrcadlo na straně výstupu: ř.1/2 (oprava
        // záporně, obnova po úhradě kladně), aby daň na výstupu seděla s ř. 1/2 DPHDP3.
        // Opravy §74b, §46 i §43 jen u plátce k poslednímu dni období, stejně jako DphPriznaniBuilder.
        if (!empty($supplier['is_vat_payer']) && $dimension === null) {
            $this->appendSection74bCorrections($sections, $supplierId, $year, $month, $period, $khSections);
            $this->appendSection46Corrections($sections, $supplierId, $year, $month, $period, $khSections);
            $this->appendSection43Corrections($sections, $supplierId, $year, $month, $period, $khSections);
        }
        // §79/§79a (ř. 45) přiznání započítává bez podmínky plátcovství: snížení při zrušení
        // registrace patří do posledního období registrace, kdy stav k poslednímu dni
        // období už může být „neplátce".
        if ($dimension === null) {
            $this->appendLine45Corrections($sections, $supplierId, $start, $end);
        }

        // Convert sections asociativní mapy → indexované pole, seřazené.
        $sectionList = array_values($sections);
        usort($sectionList, function ($a, $b) {
            // Vzestupně dle čísla členění (15 přijatá → 36 uskutečněná → 43 mirror
            // → 47 majetek) — stejně řadí POHODA (reference DPH_LIST_KH 42026.pdf),
            // ať Kniha DPH sedí vedle výstupu účetní bez přeskakování.
            $oa = $this->sectionOrder($a['key']);
            $ob = $this->sectionOrder($b['key']);
            if ($oa !== $ob) return $oa <=> $ob;
            return strcmp($a['key'], $b['key']);
        });

        // Per-sekce subtotal + global totals.
        //
        // Totals JE NUTNÉ držet odděleně pro uskutečněná (daň na výstupu, sekce 36)
        // a přijatá plnění (odpočet na vstupu, sekce 15) — sčítat je dohromady nedává
        // účetní smysl. Výsledná bilance DPH = daň na výstupu − odpočet na vstupu
        // (kladná = vlastní daňová povinnost, záporná = nadměrný odpočet).
        $issued   = ['base' => 0.0, 'vat' => 0.0, 'total' => 0.0];
        $received = ['base' => 0.0, 'vat' => 0.0, 'total' => 0.0];
        foreach ($sectionList as &$s) {
            // Řádky uvnitř sekce dle interního čísla dokladu (natural sort) —
            // stejně řadí POHODA (PF 31 před PF 33 i při pozdějším datu plnění);
            // doklady bez čísla (drafty) nakonec, fallback datum plnění + id.
            usort($s['rows'], static function (array $a, array $b): int {
                $da = (string) ($a['doc_number'] ?? '');
                $db = (string) ($b['doc_number'] ?? '');
                if ($da !== '' && $db !== '') {
                    $c = strnatcasecmp($da, $db);
                    if ($c !== 0) return $c;
                } elseif ($da === '' || $db === '') {
                    if (($da === '') !== ($db === '')) {
                        return $da === '' ? 1 : -1;
                    }
                }
                return [(string) ($a['tax_date'] ?? ''), (int) $a['invoice_id']]
                    <=> [(string) ($b['tax_date'] ?? ''), (int) $b['invoice_id']];
            });

            $sb = $sv = $st = 0.0;
            foreach ($s['rows'] as $row) {
                $sb += (float) $row['base'];
                $sv += (float) $row['vat'];
                $st += (float) $row['total'];
            }
            $s['subtotal_base']  = $sb;
            $s['subtotal_vat']   = $sv;
            $s['subtotal_total'] = $st;
            // Bilance DPH = daň na výstupu − odpočet na vstupu. Bucket dle ČÍSLA ŘÁDKU
            // DPHDP3, ne dle prefixu sekce ani is_secondary:
            //   - ř. < 40  = výstup (prodej ř.1/2 I samovyměření reverse charge ř.3–13),
            //   - ř. ≥ 40  = odpočet na vstupu (ř.40/41/42 + zrcadlo ř.43),
            //   - ř. 47    = jen doplňující údaj o hodnotě majetku → mimo bilanci.
            // Tím se reverse charge ve „Výsledné DPH" SPRÁVNĚ vyruší (samovyměřená daň
            // ř.3–13 na výstupu +X, zrcadlový odpočet ř.43 −X = 0) a Kniha sedí s DPH
            // přiznáním. Dřív padal RC primární řádek (43.0xx) do `received`, čímž se
            // bilance o samovyměřenou daň podhodnocovala.
            $lineNo = (int) $s['dphdp3_line'];
            if ($lineNo !== 47) {
                $bucket = $lineNo > 0
                    ? ($lineNo < 40 ? 'issued' : 'received')
                    : (str_starts_with($s['key'], '36.') ? 'issued' : 'received');
                ${$bucket}['base']  += $sb;
                ${$bucket}['vat']   += $sv;
                ${$bucket}['total'] += $st;
            }
        }
        unset($s);

        $label = (new \DateTimeImmutable($start))->format('d.m.Y') . ' - ' . (new \DateTimeImmutable($end))->format('d.m.Y');

        return [
            'period' => [
                'year'        => $year,
                'month'       => $month,
                'period_type' => $period,
                'quarter'     => $quarter,
                'start'       => $start,
                'end'         => $end,
                'label'       => $label,
            ],
            'supplier' => $supplier,
            'dimension' => $dimension?->toArray(),
            // Doklady s hodnotou filtru, jejichž rozpis DPH nejde přiřadit k položkám
            // s různými dimenzemi: v knize hodnoty nejsou, sestava DPH podle dimenze je
            // vykazuje samostatným řádkem.
            'dimension_unassigned' => $dimension !== null ? array_values($unassigned) : [],
            'sections' => $sectionList,
            'totals' => [
                'issued'      => $issued,
                'received'    => $received,
                // DPH na výstupu − odpočet na vstupu.
                'vat_balance' => $issued['vat'] - $received['vat'],
            ],
        ];
    }

    /**
     * Přimíchá EVIDOVANÉ korekce §74b (dlužník) do sekcí přijatých plnění. Per doklad a sazba
     * (21 % → ř.40 sekce 15.040, 12 % → ř.41 sekce 15.041) přidá řádek se znaménkem z
     * {@see Section74bService::periodCorrectionLines()} (snížení záporně, obnova kladně).
     * Sloupec KH nese B.2 jen tehdy, když oprava v KH B.2 opravdu je (bez platného DIČ
     * dodavatele ji KH neuvede). Když za období nic evidováno není, `invoices` je prázdné.
     *
     * @param array<string,array<string,mixed>> $sections by-ref
     * @param array<string,array<string,true>> $khSections {@see KontrolniHlaseniBuilder::documentSections()}
     */
    private function appendSection74bCorrections(array &$sections, int $supplierId, int $year, int $month, string $period, array $khSections): void
    {
        $s74b = $this->section74b->periodCorrectionLines($supplierId, $year, $month, $period);
        $c = $this->taxConstants->forYear($year);
        foreach ($s74b['invoices'] as $inv) {
            $buckets = [
                ['40', (float) $c['vat_rate_standard'], (float) $inv['base21'], (float) $inv['vat21']],
                ['41', (float) $c['vat_rate_reduced'], (float) $inv['base12'], (float) $inv['vat12']],
            ];
            foreach ($buckets as [$line, $rate, $base, $vat]) {
                if (round($base, 2) == 0.0 && round($vat, 2) == 0.0) {
                    continue;
                }
                $cls = [
                    'code'                  => '',
                    'label'                 => 'Oprava odpočtu §74b',
                    'dphdp3_line'           => $line,
                    'dphdp3_line_secondary' => null,
                    'kh_section'            => isset($khSections[KontrolniHlaseniBuilder::documentSectionKey(
                        ['s74b_purchase_invoice_id' => (int) $inv['purchase_invoice_id']],
                    )]['B.2']) ? 'B.2' : null,
                    'vat_rate'              => $rate,
                ];
                $this->addToSection($sections, 'received', $cls, $this->section74bBookRow($inv, $rate, $base, $vat));
            }
        }
    }

    /**
     * Přimíchá EVIDOVANÉ věřitelské opravy §46 (nedobytná pohledávka) do sekcí uskutečněných
     * plnění. Per doklad a sazba (21 % → ř.1 sekce 36.001, 12 % → ř.2 sekce 36.002) přidá
     * řádek se znaménkem z {@see Section46Service::periodCorrectionLines()} (oprava záporně,
     * obnova po úhradě podle § 46e kladně). Informativní ř. 33 do Knihy nepatří, daňový
     * efekt nese ř. 1/2. Odlišné od §74b záměrně: jiná strana, jiné řádky i oddíl KH (A.4).
     *
     * @param array<string,array<string,mixed>> $sections by-ref
     * @param array<string,array<string,true>> $khSections {@see KontrolniHlaseniBuilder::documentSections()}
     */
    private function appendSection46Corrections(array &$sections, int $supplierId, int $year, int $month, string $period, array $khSections): void
    {
        $s46 = $this->section46->periodCorrectionLines($supplierId, $year, $month, $period);
        $c = $this->taxConstants->forYear($year);
        foreach ($s46['invoices'] as $inv) {
            $buckets = [
                ['1', (float) $c['vat_rate_standard'], (float) $inv['base21'], (float) $inv['vat21']],
                ['2', (float) $c['vat_rate_reduced'], (float) $inv['base12'], (float) $inv['vat12']],
            ];
            foreach ($buckets as [$line, $rate, $base, $vat]) {
                if (round($base, 2) == 0.0 && round($vat, 2) == 0.0) {
                    continue;
                }
                $cls = [
                    'code'                  => '',
                    'label'                 => 'Oprava daně §46',
                    'dphdp3_line'           => $line,
                    'dphdp3_line_secondary' => null,
                    'kh_section'            => isset($khSections[KontrolniHlaseniBuilder::documentSectionKey(
                        ['s46_invoice_id' => (int) $inv['invoice_id']],
                    )]['A.4']) ? 'A.4' : null,
                    'vat_rate'              => $rate,
                ];
                $this->addToSection($sections, 'issued', $cls, $this->section46BookRow($inv, $rate, $base, $vat));
            }
        }
    }

    /**
     * Přimíchá EVIDOVANÉ opravy výše daně §43. Opravy patří do období PŮVODNÍHO plnění
     * (u přijatého dokladu do období odpočtu), takže je Kniha bere za období, které se
     * staví, z {@see Section43Service::periodCorrections()}, tedy z týchž záznamů a se
     * stejným řádkem, jaký sčítá přiznání: vydaný doklad ř.1/2, přijatý odpočet ř.40/41
     * (krácený 40k/41k). Oprava bez řádku přiznání (bez nároku, přenesení daně) se
     * nevykazuje. Sloupec KH nese oddíl, do kterého opravu zařadilo KH.
     *
     * @param array<string,array<string,mixed>> $sections by-ref
     * @param array<string,array<string,true>> $khSections {@see KontrolniHlaseniBuilder::documentSections()}
     */
    private function appendSection43Corrections(array &$sections, int $supplierId, int $year, int $month, string $period, array $khSections): void
    {
        $c = $this->taxConstants->forYear($year);
        foreach ($this->section43->periodCorrections($supplierId, $year, $month, $period) as $corr) {
            $line = $corr['dphdp3_line'];
            if ($line === null) {
                continue;
            }
            $isSale = $corr['side'] === 'output';
            $rate = $corr['rate_kind'] === 'basic' ? (float) $c['vat_rate_standard'] : (float) $c['vat_rate_reduced'];
            $base = (float) $corr['base'];
            $vat = (float) $corr['vat'];
            $doc = (string) ($corr['corrective_doc_number'] ?? '');
            $placed = array_keys($khSections[KontrolniHlaseniBuilder::documentSectionKey(['s43_id' => $corr['id']])] ?? []);
            $cls = [
                'code'                  => '',
                'label'                 => 'Oprava výše daně §43',
                'dphdp3_line'           => $line,
                'dphdp3_line_secondary' => null,
                'kh_section'            => $placed[0] ?? null,
                'vat_rate'              => $rate,
            ];
            $this->addToSection($sections, $isSale ? 'issued' : 'received', $cls, [
                'invoice_id'              => (int) $corr['source_id'],
                'direction'               => $isSale ? 'issued' : 'received',
                'doc_number'              => $doc !== '' ? $doc : $corr['source_doc_number'],
                'original_doc_number'     => $corr['source_doc_number'] !== '' ? $corr['source_doc_number'] : null,
                'tax_date'                => $corr['source_tax_date'] ?? $corr['delivered_on'],
                'accounting_date'         => $corr['delivered_on'],
                'claim_date'              => null,
                'claim_basis'             => null,
                'received_at'             => null,
                'description'             => 'Oprava výše daně §43 - ' . $corr['reason'],
                'counterparty_name'       => '',
                'counterparty_dic'        => $corr['counterparty_dic'],
                'vat_classification_code' => null,
                'vat_rate'                => $rate,
                'currency'                => 'CZK',
                'exchange_rate'           => 1.0,
                'base'                    => $base,
                'vat'                     => $vat,
                'total'                   => $base + $vat,
                'status'                  => 'posted',
                'is_draft'                => false,
                'is_fixed_asset'          => false,
                // Řádek opravy nese id PŮVODNÍHO dokladu; seznam dokladů (InvoiceKhSections)
                // ho nesmí vzít za zařazení původního dokladu v KH.
                'is_correction'           => true,
            ]);
        }
    }

    /**
     * Přimíchá korekce odpočtu §79/§79a do sekce přijatých plnění ř.45 (15.045) z
     * {@see Section79Service::preview()}, tedy z týchž položek, které přiznání sčítá přes
     * totalForReturn(). Jen položky, které do ř.45 vstupují (`applies`). Přiznání součet
     * zaokrouhluje na celé Kč, Kniha ukazuje položky v haléřích.
     *
     * @param array<string,array<string,mixed>> $sections by-ref
     */
    private function appendLine45Corrections(array &$sections, int $supplierId, string $start, string $end): void
    {
        $registration = $this->section79->preview($supplierId, $start, $end);
        $stock = $this->ledger->stockSection77Corrections($supplierId, $start, $end);
        foreach ([...$registration, ...$stock] as $item) {
            if (!($item['applies'] ?? true) || round((float) $item['amount'], 2) == 0.0) {
                continue;
            }
            $vat = (float) $item['amount'];
            $cls = [
                'code'                  => '',
                'label'                 => 'Vyrovnání a korekce odpočtu',
                'dphdp3_line'           => '45',
                'dphdp3_line_secondary' => null,
                'kh_section'            => null,
                'vat_rate'              => 0.0,
            ];
            // invoice_id nese id položky evidence §79, ne doklad; směr „correction“ ji drží
            // mimo párování na faktury (InvoiceKhSections porovnává směr).
            $this->addToSection($sections, 'received', $cls, [
                'invoice_id'              => (int) $item['id'],
                'direction'               => 'correction',
                'doc_number'              => '',
                'original_doc_number'     => null,
                'tax_date'                => $item['effective_on'],
                'accounting_date'         => $item['accounting_on'] ?? $item['effective_on'],
                'claim_date'              => null,
                'claim_basis'             => null,
                'received_at'             => null,
                'description'             => match ($item['kind'] ?? null) {
                    'registration' => 'Odpočet při registraci §79 - ',
                    'deregistration' => 'Snížení odpočtu při zrušení registrace §79a - ',
                    'stock_section77_restoration' => 'Obnovení odpočtu u zásob §77 - ',
                    default => 'Vyrovnání odpočtu §77 - ',
                } . $item['label'],
                'counterparty_name'       => '',
                'counterparty_dic'        => '',
                'vat_classification_code' => null,
                'vat_rate'                => 0.0,
                'currency'                => 'CZK',
                'exchange_rate'           => 1.0,
                'base'                    => 0.0,
                'vat'                     => $vat,
                'total'                   => $vat,
                'status'                  => 'posted',
                'is_draft'                => false,
                'is_fixed_asset'          => false,
            ]);
        }
    }

    /**
     * Řádek Knihy DPH pro jednu sazbovou opravu §46 (base/vat už nesou znaménko pohybu).
     *
     * @param array<string,mixed> $inv položka periodCorrectionLines()['invoices']
     * @return array<string,mixed>
     */
    private function section46BookRow(array $inv, float $rate, float $base, float $vat): array
    {
        $khDoc = Section46Service::khDocument($inv);
        $doc = $khDoc['number'];
        $desc = $inv['movement'] === 'correction'
            ? 'Oprava daně §46 - nedobytná pohledávka'
            : 'Oprava daně §46 - obnovení po úhradě';
        return [
            'invoice_id'              => (int) $inv['invoice_id'],
            'direction'               => 'issued',
            'doc_number'              => $doc,
            'original_doc_number'     => $khDoc['original_number'],
            'tax_date'                => $khDoc['date'],
            'accounting_date'         => $khDoc['date'],
            'claim_date'              => null,
            'claim_basis'             => null,
            'received_at'             => null,
            'description'             => $desc,
            'counterparty_name'       => '',
            'counterparty_dic'        => (string) ($inv['client_dic'] ?? ''),
            'vat_classification_code' => null,
            'vat_rate'                => $rate,
            'currency'                => 'CZK',
            'exchange_rate'           => 1.0,
            'base'                    => $base,
            'vat'                     => $vat,
            'total'                   => $base + $vat,
            'status'                  => 'posted',
            'is_draft'                => false,
            'is_fixed_asset'          => false,
        ];
    }

    /**
     * Řádek Knihy DPH pro jednu sazbovou korekci §74b (base/vat už nesou znaménko pohybu).
     *
     * @param array<string,mixed> $inv položka periodCorrectionLines()['invoices']
     * @return array<string,mixed>
     */
    private function section74bBookRow(array $inv, float $rate, float $base, float $vat): array
    {
        $doc = (string) ($inv['vendor_invoice_number'] ?? '');
        $desc = $inv['movement'] === 'reduction'
            ? 'Oprava odpočtu §74b - snížení'
            : 'Oprava odpočtu §74b - obnovení';
        return [
            'invoice_id'              => (int) $inv['purchase_invoice_id'],
            'direction'               => 'received',
            'doc_number'              => $doc,
            'original_doc_number'     => $doc !== '' ? $doc : null,
            'tax_date'                => $inv['tax_date'],
            'accounting_date'         => $inv['tax_date'],
            // Korekce § 74b se do období nezařazuje přes § 73 (rozhoduje období, kdy
            // nastaly rozhodné skutečnosti u dlužníka) → žádné claim_basis; sloupec
            // období odpočtu zůstává u tohoto řádku prázdný, ať nepředstírá pravidlo,
            // které se na něj nevztahuje.
            'claim_date'              => null,
            'claim_basis'             => null,
            'received_at'             => null,
            'description'             => $desc,
            'counterparty_name'       => '',
            'counterparty_dic'        => (string) ($inv['vendor_dic'] ?? ''),
            'vat_classification_code' => null,
            'vat_rate'                => $rate,
            'currency'                => 'CZK',
            'exchange_rate'           => 1.0,
            'base'                    => $base,
            'vat'                     => $vat,
            'total'                   => $base + $vat,
            'status'                  => 'posted',
            'is_draft'                => false,
            'is_fixed_asset'          => false,
        ];
    }

    /**
     * Kanonické řádky ze služby seskupené per (zdroj, doklad, kód, sazba) — jeden
     * řádek přehledu Knihy DPH. Vč. draftů.
     *
     * @param array{sale?: list<int>, purchase?: list<int>}|null $documentIds
     * @return list<array<string,mixed>>
     */
    private function groupLedgerRows(int $supplierId, string $start, string $end, ?array $documentIds = null, ?DimensionFilter $dimension = null, ?array &$unassigned = null): array
    {
        $unassigned = [];
        $grouped = [];
        foreach ($this->ledger->iterateReturnRows($supplierId, $start, $end, true, $documentIds, $dimension) as $r) {
            if (isset($r['dimension_unassigned'])) {
                // Rozpis DPH dokladu s hodnotou filtru, který nejde přiřadit k položkám
                // (VatLedgerDimensionAllocation): do knihy hodnoty nepatří, vypíše se zvlášť.
                $u = VatLedgerService::documentIdentity($r);
                $unassigned[$u] ??= ['source' => $r['source'], 'document_kind' => $r['document_kind'], 'invoice_id' => (int) $r['invoice_id'],
                    'doc_number' => $r['doc_number'] ?? $r['vendor_invoice_number'], 'counterparty_name' => (string) $r['counterparty_name'],
                    'base' => 0.0, 'vat' => 0.0];
                $unassigned[$u]['base'] = round($unassigned[$u]['base'] + (float) $r['dimension_unassigned_amounts']['base_czk'], 2);
                $unassigned[$u]['vat'] = round($unassigned[$u]['vat'] + (float) $r['dimension_unassigned_amounts']['vat_czk'], 2);
                continue;
            }
            // Řádek přiznání patří do klíče: rozpis DPH může mít pod týmž kódem a sazbou
            // část s kráceným nárokem (ř. 40k) i část s plným (ř. 40) a přiznání je vykazuje zvlášť.
            $key = VatLedgerService::documentIdentity($r) . ':' . ($r['code'] ?? '') . ':' . $r['vat_rate']
                . ':' . ($r['dphdp3_line'] ?? '');
            if (!isset($grouped[$key])) {
                // Jen atributy, které build() a toBookRow() čtou: kniha firmy s desítkami
                // tisíc dokladů by s celými řádky ledgeru nevešla do paměti PHP.
                $grouped[$key] = array_intersect_key($r, self::GROUP_FIELDS);
                foreach (self::GROUP_AMOUNTS as $amount) {
                    $grouped[$key][$amount] = 0.0;
                }
            }
            foreach (self::GROUP_AMOUNTS as $amount) {
                $grouped[$key][$amount] += (float) ($r[$amount] ?? $r[str_replace('deduction_', '', $amount)]);
            }
        }
        return array_values($grouped);
    }

    /** Částky seskupeného řádku (odpočtové varianty pro zrcadlový ř. 43/44 a ř. 47). */
    private const GROUP_AMOUNTS = ['base_czk', 'vat_czk', 'deduction_base_czk', 'deduction_vat_czk'];

    /** Atributy seskupeného řádku, které čte {@see build()} a {@see toBookRow()}. */
    private const GROUP_FIELDS = [
        'source' => true, 'document_kind' => true, 'invoice_id' => true,
        'doc_number' => true, 'vendor_invoice_number' => true,
        'tax_date' => true, 'issue_date' => true, 'claim_date' => true, 'claim_basis' => true, 'received_at' => true,
        'description' => true, 'counterparty_name' => true, 'counterparty_dic' => true,
        'code' => true, 'label' => true, 'dphdp3_line' => true, 'dphdp3_line_secondary' => true,
        'kh_section' => true, 'classification_reverse_charge' => true, 'vat_deduction_none' => true,
        'vat_rate' => true, 'currency' => true, 'exchange_rate' => true,
        'status' => true, 'is_draft' => true, 'is_fixed_asset' => true,
    ];

    /**
     * Mapuje kanonický (seskupený) řádek na řádek přehledu Knihy DPH (PDF/UI shape).
     *
     * @param array<string,mixed> $g
     * @return array<string,mixed>
     */
    private function toBookRow(array $g): array
    {
        $base = (float) $g['base_czk'];
        $vat = (float) $g['vat_czk'];
        return [
            'invoice_id'              => (int) $g['invoice_id'],
            'direction'               => $g['source'] === 'sale' ? 'issued' : 'received',
            'document_kind'           => $g['document_kind'] ?? null,
            'doc_number'              => $g['doc_number'],
            'original_doc_number'     => $g['source'] === 'purchase' ? $g['vendor_invoice_number'] : null,
            'tax_date'                => $g['tax_date'],
            'accounting_date'         => $g['issue_date'],
            // Období odpočtu a jeho důvod (issue #9). Bez toho Kniha ukazovala doklad
            // s červnovým DUZP v červenci a jediné vysvětlení bylo „takhle to vyšlo".
            'claim_date'              => $g['claim_date'] ?? null,
            'claim_basis'             => $g['claim_basis'] ?? null,
            'received_at'             => $g['received_at'] ?? null,
            'description'             => (string) ($g['description'] ?? ''),
            'counterparty_name'       => (string) ($g['counterparty_name'] ?? ''),
            'counterparty_dic'        => (string) ($g['counterparty_dic'] ?? ''),
            'vat_classification_code' => $g['code'],
            'vat_rate'                => (float) $g['vat_rate'],
            'currency'                => (string) $g['currency'],
            'exchange_rate'           => (float) $g['exchange_rate'],
            'base'                    => $base,
            'vat'                     => $vat,
            'total'                   => $base + $vat,
            'status'                  => (string) $g['status'],
            'is_draft'                => (bool) $g['is_draft'],
            'is_fixed_asset'          => (bool) $g['is_fixed_asset'],
        ];
    }

    /**
     * Připojí row do správné sekce, vytvoří sekci pokud neexistuje.
     *
     * @param array<string,array<string,mixed>> $sections by-ref
     * @param array<string,mixed> $cls
     * @param array<string,mixed> $row
     */
    private function addToSection(array &$sections, string $directionScope, array $cls, array $row): void
    {
        $sectionPrefix = $directionScope === 'issued' ? '36' : '15';
        // RC/dovozový pár (samovyměření + mirror odpočet ř.43) patří CELÝ pod
        // členění 43 — POHODA (reference DPH_LIST_KH 42026.pdf) řadí "43 ř.012"
        // i "43 ř.043" až ZA sekci 36, ne mezi přijaté 15.xxx. Primary řádek
        // páru proto dostává stejný prefix jako jeho mirror.
        if ($cls['dphdp3_line'] === '43' || $cls['dphdp3_line'] === '43k'
            || ($directionScope === 'received' && !empty($cls['dphdp3_line_secondary']))) {
            $sectionPrefix = '43';
        }
        // Sekce ř.47 = doplňující údaj o hodnotě pořízeného majetku
        if ($cls['dphdp3_line'] === '47') {
            $sectionPrefix = '47';
        }
        $line = $cls['dphdp3_line'] ?: '000';
        $linePadded = str_pad($line, 3, '0', \STR_PAD_LEFT);
        // Sekce klíč: NN.LLL (NN=15/36/43, LLL=padded line). Sazba je v label.
        $key = $sectionPrefix . '.' . $linePadded;

        if (!isset($sections[$key])) {
            $sections[$key] = [
                'key'             => $key,
                'direction'       => $directionScope === 'issued' ? 'USKUTEČNĚNÁ' : 'PŘIJATÁ',
                'label'           => $this->buildSectionLabel($sectionPrefix, $line, (float) $cls['vat_rate'], $directionScope),
                'dphdp3_line'     => $line,
                'vat_rate'        => (float) $cls['vat_rate'],
                'is_secondary'    => !empty($cls['is_secondary']),
                'rows'            => [],
                'subtotal_base'   => 0.0,
                'subtotal_vat'    => 0.0,
                'subtotal_total'  => 0.0,
            ];
        }
        // Doplň KH section do row (zobrazuje se v poslední koloně PDF: A.4, B.2, …)
        $rowWithKh = array_merge($row, [
            'kh_section' => $cls['kh_section'],
        ]);
        $sections[$key]['rows'][] = $rowWithKh;
    }

    /**
     * Label sekce — paste-and-modify ze stylu reference PDF:
     *   "15 ř.040 - PŘIJATÁ: Z tuzemska - sazba 21 %"
     *   "36 ř.001 - USKUTEČNĚNÁ: Základ daně"
     *   "43 ř.012 - PŘIJATÁ: Z dovozu služby - sazba"
     *   "43 ř.043 - PŘIJATÁ: Z dovozu služby - sazba"
     */
    private function buildSectionLabel(string $prefix, string $line, float $vatRate, string $directionScope): string
    {
        $direction = $directionScope === 'issued' ? 'USKUTEČNĚNÁ' : 'PŘIJATÁ';
        $rateLabel = $vatRate > 0 ? sprintf(' %g %%', $vatRate) : '';
        if ($prefix === '36') {
            // Vystavené: "Základ daně" nebo sazba podle řádku
            $what = ($line === '1' || $line === '2') ? 'Základ daně' : 'Plnění';
            return sprintf('%s ř.%s - %s: %s', $prefix, str_pad($line, 3, '0', \STR_PAD_LEFT), $direction, $what . $rateLabel);
        }
        if ($prefix === '43') {
            // Pod 43 jsou primary řádky RC/dovozových párů (ř.3/7/10/12 …) i mirror
            // odpočet ř.43 — popis dle řádku, stejně jako POHODA u svého členění.
            $what = match ($line) {
                '5', '6'   => 'Přijetí služby z EU - sazba',
                '12', '13' => 'Z dovozu služby - sazba',
                '3', '4'   => 'Pořízení z EU',
                '7'        => 'Dovoz zboží ze 3. země',
                '10', '11' => 'Tuzemský reverse charge - sazba',
                default    => 'Z reverse charge / dovozu služby - sazba',
            };
            return sprintf('%s ř.%s - %s: %s%s', $prefix, str_pad($line, 3, '0', \STR_PAD_LEFT), $direction, $what, $rateLabel);
        }
        if ($prefix === '47') {
            return sprintf('%s ř.%s - PŘIJATÁ: Hodnota pořízeného majetku (§ 4 odst. 4 písm. c)', $prefix, str_pad($line, 3, '0', \STR_PAD_LEFT));
        }
        // 15.XXX = přijaté
        // Speciální popisy pro 40/41 (tuzemsko), 12 (dovoz služby), 7 (dovoz zboží), atd.
        $what = match ($line) {
            '40', '41', '42' => 'Z tuzemska - sazba',
            '45'             => 'Korekce odpočtu při registraci a zrušení registrace (§ 79)',
            '12'             => 'Z dovozu služby - sazba',
            '7'              => 'Dovoz zboží ze 3. země',
            '3', '4'         => 'Pořízení z EU',
            default          => 'Plnění',
        };
        return sprintf('%s ř.%s - %s: %s%s', $prefix, str_pad($line, 3, '0', \STR_PAD_LEFT), $direction, $what, $rateLabel);
    }

    /**
     * Sloupec „KH" Knihy DPH = oddíl, do kterého doklad reálně jde v kontrolním hlášení.
     * Číselník nese jen statický default (kód 40 → B.2), A.4/A.5 a B.2/B.3 jsou ale
     * vlastnost DOKLADU (limit 10 000 Kč, DIČ, příznak opravy nedobytné pohledávky)
     * a doklad může z KH vypadnout úplně (rozdílné atributy položek, přenesená daň bez
     * DIČ, nulová tuzemská částka). Proto se nic nepřepočítává tady: řádek najde svůj
     * oddíl v {@see KontrolniHlaseniBuilder::documentSections()} mezi oddíly, do kterých
     * podle {@see KontrolniHlaseniBuilder::rowSections()} smí přispět. Doklad v KH
     * nezařazený = prázdný sloupec.
     *
     * @param array<string,mixed> $g kanonický (seskupený) řádek ledgeru
     * @param array<string,array<string,true>> $khSections
     */
    private function effectiveKhSection(array $g, array $khSections): ?string
    {
        $placed = $khSections[VatLedgerService::documentIdentity($g)] ?? [];
        foreach (KontrolniHlaseniBuilder::rowSections($g) as $section) {
            if (isset($placed[$section])) {
                return $section;
            }
        }
        return null;
    }

    private function sectionOrder(string $key): int
    {
        // Vzestupně dle čísla členění jako POHODA: 15.XXX přijaté (0),
        // 36.XXX vystavené (1), 43.XXX RC/dovozové páry vč. primary (2),
        // 47.XXX majetek (3).
        $prefix = substr($key, 0, 2);
        return match ($prefix) {
            '15' => 0,
            '36' => 1,
            '43' => 2,
            '47' => 3,
            default => 9,
        };
    }

    /**
     * S $statusDate (poslední den období knihy) nese is_vat_payer stav k tomuto
     * datu z historie (VatStatusService), ne živou cache dneška.
     *
     * @return array<string,mixed>
     */
    private function loadSupplier(int $supplierId, ?string $statusDate = null): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT s.id, s.company_name, s.street, s.city, s.zip,
                    COALESCE(c.iso2, 'CZ') AS country_iso2,
                    s.ic, s.dic, s.is_vat_payer
               FROM supplier s
          LEFT JOIN countries c ON c.id = s.country_id
              WHERE s.id = ?"
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new \RuntimeException("Supplier #{$supplierId} nenalezen.");
        }
        // hasTable kryje minimalistická SQLite schémata unit testů bez tabulky
        // historie — tam zůstává živý flag (fallback shodný s VatStatusService).
        if ($statusDate !== null && $this->db->hasTable('supplier_vat_status_history')) {
            $row['is_vat_payer'] = \MyInvoice\Service\Vat\VatStatusService::payerAt($this->db->pdo(), $supplierId, $statusDate) ? 1 : 0;
        }
        return $row;
    }
}
