<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Http\IsoDate;
use MyInvoice\Service\Xml\SafeXmlLoader;
use MyInvoice\Service\Xml\UnsafeXmlException;

/**
 * Parser podaného EPO XML (daň z příjmů PO) — Featura A („Rekonciliace proti
 * PODANÉMU přiznání", `private/REAL_data_followup_UX.md` §A). Čte VetaD/VetaP/VetaO
 * atributy z reálně podaného souboru (staženého z EPO/portálu Moje daně), NE náš export.
 *
 * **Robustnost napříč verzemi formuláře:** různé `verzePis` (04.01, 05.01, 09.01, …) mění
 * detailní strukturu formuláře (přibývají/mizí řádky), ale atributy `kc_ii{starý}_{aktuální}`
 * jsou stabilní napříč verzemi — druhé číslo (aktuální řádek) odpovídá stejnému číslu řádku
 * formuláře bez ohledu na verzi. Parser proto čte podle NÁZVU atributu (reverzní mapa
 * {@see DppoXmlBuilder::LINE_ATTR}), ne podle pozice/pořadí — neznámé atributy (řádky
 * podrobnějšího rozpisu, které náš zjednodušený kalkulátor nepočítá) se nezahodí, jen
 * skončí v `extra` (informativní, bez diffu).
 *
 * Bezpečnost uploadu: DOMDocument s `resolveExternals=false`, `substituteEntities=false`,
 * `LIBXML_NONET` — žádné externí entity/DTD ze souboru nahraného uživatelem (XXE).
 */
final class DppoEpoXmlParser
{
    /** Stejný strop jako upload v TaxReturnAction. */
    public const MAX_XML_BYTES = \MyInvoice\Service\Epo\EpoSchemaCatalog::MAX_BYTES;
    /** Přiznání má stovky až nižší tisíce uzlů; strop s velkou rezervou. */
    private const MAX_XML_NODES = 200_000;

    /** Rozpoznané „vedlejší" atributy VetaO mimo naši sadu řádků — jen popisky pro drill-down. */
    private const EXTRA_LABELS = [
        'kc_ii_220' => 'Základ daně před odečtem ztráty a darů (ř. 220)',
        'kc_ii270_280' => 'Sazba daně v % (ř. 280)',
        'kc_ii320_330' => 'Daň po zápočtu (ř. 330 = ř. 310 − ř. 320)',
        'kc_ii_332' => 'Sazba daně pro samostatný základ v % (ř. 332)',
    ];

    /**
     * @return array{
     *   form_code:string, dokument:string, verze_pis:string, dapdpp_forma:string,
     *   typ_dapdpp:string, typ_zo:string, zdobd_od:?string, zdobd_do:?string,
     *   supplier: array{ic:string,dic:string,name:string},
     *   lines: array<int,float>, extra: array<string,array{value:float,label:string}>,
     *   rate_pct: ?float, amendment: array{kc_dppiv1:?float,kc_dppiv2:?float,kc_dppiv3:?float,kc_dppiv4:?float,kc_dppiv5:?float,kc_dppiv6:?float,d_zjist:string},
     *   advances_paid: ?float, credits: array{kc_dpp_f1:?float,kc_dpp_f2:?float,kc_dpp_f3:?float},
     *   appendix: array<int,list<string>>, table_b: array<string,int>,
     *   deductions: array<string,list<array<string,int|string|null>>>,
     *   foreign_tax: array{foreign_tax_full:int,foreign_tax_states:list<array{country:string,tax:int,income:int,expenses:int}>},
     * }
     */
    public function parse(string $xml): array
    {
        $xml = trim($xml);
        if ($xml === '') {
            throw new TaxReturnException('invalid_xml', 'Nahraný soubor je prázdný.', 400);
        }

        // Sdílený loader: DOCTYPE v jakémkoli kódování a dokument, jehož DOM by
        // stál násobky velikosti souboru, se odmítnou dřív, než se strom postaví.
        try {
            $dom = SafeXmlLoader::load($xml, self::MAX_XML_BYTES, 0, self::MAX_XML_NODES);
        } catch (UnsafeXmlException $e) {
            if ($e->reason === UnsafeXmlException::INVALID) {
                $detail = $e->detail;
                throw new TaxReturnException('invalid_xml', 'Soubor není platné XML' . ($detail !== '' ? " ({$detail})" : '') . '.', 400);
            }
            throw new TaxReturnException('invalid_xml', $e->getMessage(), 400);
        }

        $root = DppoEpoForm::element($dom);
        if ($root === null) {
            throw new TaxReturnException('wrong_form', 'Nahraný soubor není přiznání k dani z příjmů právnických osob (DPPDP9 nebo DPPD10).', 400);
        }
        $verzaPis = trim($root->getAttribute('verzePis'));

        $vetaD = $root->getElementsByTagName('VetaD')->item(0);
        if ($vetaD === null) {
            throw new TaxReturnException('wrong_form', 'V XML chybí věta VetaD (hlavička přiznání).', 400);
        }
        $dokument = trim($vetaD->getAttribute('dokument'));
        if (!DppoEpoForm::matchesDocument($root, $dokument)) {
            throw new TaxReturnException('wrong_form', "Typ dokumentu \"{$dokument}\" neodpovídá formuláři {$root->tagName}.", 400);
        }
        $forma = trim($vetaD->getAttribute('dapdpp_forma')) ?: 'B';
        $typZo = trim($vetaD->getAttribute('typ_zo')) ?: 'A';
        $zdobdOd = $this->isoDate($vetaD->getAttribute('zdobd_od'));
        $zdobdDo = $this->isoDate($vetaD->getAttribute('zdobd_do'));

        $vetaP = $root->getElementsByTagName('VetaP')->item(0);
        $supplier = [
            'ic' => $vetaP !== null ? trim($vetaP->getAttribute('rod_c')) : '',
            'dic' => $vetaP !== null ? trim($vetaP->getAttribute('dic')) : '',
            'name' => $vetaP !== null ? trim($vetaP->getAttribute('zkrobchjm')) : '',
        ];

        $vetaO = $root->getElementsByTagName('VetaO')->item(0);
        if ($vetaO === null) {
            throw new TaxReturnException('wrong_form', 'V XML chybí věta VetaO (řádky II. oddílu — vlastní výpočet daně).', 400);
        }

        $reverse = $this->reverseLineAttr();
        $lines = [];
        $extra = [];
        /** @var \DOMAttr $attr */
        foreach ($vetaO->attributes as $attr) {
            $name = $attr->nodeName;
            $raw = trim($attr->nodeValue ?? '');
            if ($raw === '' || !is_numeric($raw)) {
                continue; // datumy (d_hospvysl) a jiné netextové atributy nás nezajímají
            }
            $value = (float) $raw;
            if (isset($reverse[$name])) {
                $lines[$reverse[$name]] = $value;
                continue;
            }
            // Jiná verze formuláře může u téhož řádku nést jiné „staré" číslo
            // (kc_ii_110 místo kc_ii120_110); rozhoduje druhé číslo = aktuální řádek.
            if (preg_match('/^kc_ii\d*_(\d+)$/', $name, $m) === 1
                && isset(DppoXmlBuilder::LINE_ATTR[(int) $m[1]]) && !isset($lines[(int) $m[1]])) {
                $lines[(int) $m[1]] = $value;
                continue;
            }
            if ($name === 'kc_ii270_280') {
                // sazba v % — zvlášť, ne řádek Kč
                continue;
            }
            $extra[$name] = ['value' => $value, 'label' => self::EXTRA_LABELS[$name] ?? $name];
        }

        $ratePct = $vetaO->hasAttribute('kc_ii270_280') && is_numeric($vetaO->getAttribute('kc_ii270_280'))
            ? (float) $vetaO->getAttribute('kc_ii270_280')
            : null;

        $amendment = ['kc_dppiv1' => null, 'kc_dppiv2' => null, 'kc_dppiv3' => null, 'kc_dppiv4' => null, 'kc_dppiv5' => null, 'kc_dppiv6' => null, 'd_zjist' => ''];
        if (in_array($forma, ['D', 'E'], true)) {
            foreach (['kc_dppiv1', 'kc_dppiv2', 'kc_dppiv3', 'kc_dppiv4', 'kc_dppiv5', 'kc_dppiv6'] as $k) {
                if ($vetaD->hasAttribute($k) && is_numeric($vetaD->getAttribute($k))) {
                    $amendment[$k] = (float) $vetaD->getAttribute($k);
                }
            }
            $amendment['d_zjist'] = $this->isoDate($vetaD->getAttribute('d_zjist')) ?? '';
        }

        // Údaje mimo II. oddíl, které převzetí podaného přiznání do vstupů potřebuje:
        // zaplacené zálohy (VetaD kc_v_1), slevy § 35 z tabulky H (VetaM) a texty
        // zvláštních příloh II. oddílu (VetaR) po řádcích.
        $advancesPaid = $vetaD->hasAttribute('kc_v_1') && is_numeric($vetaD->getAttribute('kc_v_1'))
            ? (float) $vetaD->getAttribute('kc_v_1')
            : null;
        $credits = ['kc_dpp_f1' => null, 'kc_dpp_f2' => null, 'kc_dpp_f3' => null];
        $vetaM = $root->getElementsByTagName('VetaM')->item(0);
        foreach (array_keys($credits) as $k) {
            if ($vetaM !== null && $vetaM->hasAttribute($k) && is_numeric($vetaM->getAttribute($k))) {
                $credits[$k] = (float) $vetaM->getAttribute($k);
            }
        }
        // Tabulka B přílohy č. 1 II. oddílu (odpisy) — atributy VetaF tak, jak jsou v podání.
        $tableB = [];
        $vetaF = $root->getElementsByTagName('VetaF')->item(0);
        if ($vetaF !== null) {
            /** @var \DOMAttr $attr */
            foreach ($vetaF->attributes as $attr) {
                $raw = trim($attr->nodeValue ?? '');
                if ($raw !== '' && is_numeric($raw)) {
                    $tableB[$attr->nodeName] = (int) round((float) $raw);
                }
            }
        }
        $appendix = [];
        foreach ($root->getElementsByTagName('VetaR') as $vetaR) {
            $line = (int) $vetaR->getAttribute('c_radku');
            $text = trim($vetaR->getAttribute('t_prilohy'));
            if ($line > 0 && $text !== '' && in_array(trim($vetaR->getAttribute('kod_sekce')), ['', '2'], true)) {
                $appendix[$line][] = $text;
            }
        }

        return [
            'form_code' => 'dppdp9',
            'dokument' => $dokument,
            'verze_pis' => $verzaPis,
            'dapdpp_forma' => $forma,
            'typ_dapdpp' => strtoupper(trim($vetaD->getAttribute('typ_dapdpp'))),
            'typ_zo' => $typZo,
            'zdobd_od' => $zdobdOd,
            'zdobd_do' => $zdobdDo,
            'supplier' => $supplier,
            'lines' => $lines,
            'extra' => $extra,
            'rate_pct' => $ratePct,
            'amendment' => $amendment,
            'advances_paid' => $advancesPaid,
            'credits' => $credits,
            'appendix' => $appendix,
            'table_b' => $tableB,
            'deductions' => self::deductionDetails($root),
            'partner_appendix' => self::partnerAppendix($root),
            'foreign_tax' => self::foreignTax($root),
        ];
    }

    /**
     * Zápočet daně zaplacené v zahraničí: tabulka I (VetaN) a její samostatné přílohy (VetaZ).
     *
     * @return array{foreign_tax_full:int,foreign_tax_states:list<array{country:string,tax:int,income:int,expenses:int}>}
     */
    public static function foreignTax(\DOMElement $form): array
    {
        $states = [];
        foreach ($form->getElementsByTagName('VetaZ') as $state) {
            $states[] = [
                'country' => strtoupper(trim($state->getAttribute('zvl_pr_i_k_stat'))),
                'tax' => (int) $state->getAttribute('zvl_pr_i_r3'),
                'income' => (int) $state->getAttribute('zvl_pr_i_r4'),
                'expenses' => (int) $state->getAttribute('zvl_pr_i_r5'),
            ];
        }
        return [
            'foreign_tax_full' => (int) ($form->getElementsByTagName('VetaN')->item(0)?->getAttribute('pr1i_1') ?? 0),
            'foreign_tax_states' => $states,
        ];
    }

    /** Podíly komplementářů na nárocích z přílohy č. 4 komanditní společnosti (VetaQ). @return ?array<string,int> */
    public static function partnerAppendix(\DOMElement $form): ?array
    {
        $appendix = $form->getElementsByTagName('VetaQ')->item(0);
        if ($appendix === null) {
            return null;
        }
        $shares = [];
        foreach (['partner_education' => 3, 'partner_rnd' => 4, 'partner_credits' => 7] as $key => $row) {
            if ($appendix->getAttribute("pr1j_sl_2_r{$row}") !== '') {
                $shares[$key] = (int) $appendix->getAttribute("pr1j_sl_2_r{$row}");
            }
        }
        return $shares;
    }

    /** @return array<string,list<array<string,int|string|null>>> */
    public static function deductionDetails(\DOMElement $form): array
    {
        $details = ['rnd_periods' => [], 'education_periods' => [], 'rnd_group' => []];
        $newForm = $form->tagName === 'DPPD10';
        $table = $form->getElementsByTagName('VetaJ')->item(0);
        if ($table !== null) {
            $lastRow = $newForm ? 6 : 4;
            foreach (['rnd_periods' => 'pr1f', 'education_periods' => 'pr1fc'] as $key => $prefix) {
                for ($row = 1; $row <= $lastRow; $row++) {
                    $start = self::isoDate($table->getAttribute("{$prefix}_sl_1_r{$row}_od"));
                    $end = self::isoDate($table->getAttribute("{$prefix}_sl_1_r{$row}_do"));
                    if ($start === null || $end === null || $start > $end) {
                        continue;
                    }
                    $details[$key][] = [
                        'starts_on' => $start,
                        'ends_on' => $end,
                        'entitlement' => (int) $table->getAttribute("{$prefix}_sl_2_r{$row}"),
                        'used_before' => (int) $table->getAttribute("{$prefix}_sl_3_r{$row}"),
                        'applied' => (int) $table->getAttribute("{$prefix}_sl_4_r{$row}"),
                        'remaining' => (int) $table->getAttribute("{$prefix}_sl_5_r{$row}"),
                    ];
                }
            }
        }
        if ($newForm) {
            foreach ($form->getElementsByTagName('VetaJA') as $member) {
                $amount = $member->getAttribute('ovlos_castka');
                $details['rnd_group'][] = [
                    'name' => trim($member->getAttribute('ovlos_nazev')),
                    'identifier' => trim($member->getAttribute('ovlos_ic')),
                    'country' => trim($member->getAttribute('ovlos_stat')),
                    'expenses' => is_numeric($amount) ? (int) $amount : null,
                ];
            }
        }
        return $details;
    }

    /** @return array<string,int> atribut VetaO → číslo řádku (reverzní {@see DppoXmlBuilder::LINE_ATTR}) */
    private function reverseLineAttr(): array
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach (DppoXmlBuilder::LINE_ATTR as $line => $attr) {
                $map[$attr] = $line;
            }
        }
        return $map;
    }

    /** dd.mm.rrrr (EPO dateInMultiFormat, i bez vedoucích nul) → ISO YYYY-MM-DD; neplatné/prázdné → null. */
    private static function isoDate(string $v): ?string
    {
        $v = trim($v);
        if ($v === '') {
            return null;
        }
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $v, $m) !== 1) {
            return null;
        }
        $date = sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]);
        return IsoDate::isValid($date) ? $date : null;
    }
}
