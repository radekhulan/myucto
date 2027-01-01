<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Closing;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\CashRegisterRepository;
use MyInvoice\Repository\DocumentSeriesRepository;
use MyInvoice\Service\Accounting\FiscalPeriodKey;

/**
 * Číselné řady deníku (Epic F4, R13 / F1 B-b — §11 ZoÚ označení dokladu).
 *
 * Výdej čísla MUSÍ běžet uvnitř probíhající transakce volajícího
 * (ClosingService/akce ji drží): lazy INSERT řádku řady → SELECT ... FOR UPDATE
 * → UPDATE čítače → vyrenderování šablony. FOR UPDATE eliminuje race dvou
 * souběžných výdejů; mezery po smazaných zápisech se nedorovnávají
 * (R12/R13 — dokumentováno).
 *
 * Tvar čísla je per firma × řada × rok volitelný (#22 — přechod z jiného
 * systému): `number_format` se stejnými placeholdery jako u faktur, NULL =
 * vestavěný `{PREFIX}-{YYYY}-{CCCC}` (tedy `UZ-2026-0001` jako dosud).
 *
 * `$registerId` rozlišuje vlastní řadu od společné řady firmy: 0 = společná řada
 * (výchozí a jediná, pokud si to firma nepřepne), >0 = vlastní řada. U `cash_in`/`cash_out`
 * je to id pokladny (L-3, migrace 1506), u `other_receivable`/`other_payable` id vlastního
 * druhu ostatní položky (migrace 2228). Ostatní řady jsou vždy firemní.
 */
final class DocumentSeriesService
{
    /** Výchozí prefixy řad (R13); per firma editovatelné přes updateSeries. */
    public const DEFAULT_PREFIXES = [
        'closing'  => 'UZ',
        'opening'  => 'OT',
        'fx'       => 'KR',
        'transfer' => 'PP',
        'manual'   => 'ID',
        'cash_in'  => 'PPD',
        'cash_out' => 'VPD',
        'stock_in'       => 'PRI',
        'stock_out'      => 'VYD',
        'stock_transfer' => 'PRE',
        'offset'         => 'ZAP',
        // Objednávka vydaná dodavateli (Epic SKLAD „na cestě"). Není účetní
        // doklad (§ 11 ZoÚ), řadu ale sdílí — číslo musí být unikátní a bez
        // souběhových děr stejně jako u dokladů.
        'purchase_order' => 'OBJ',
        'other_receivable' => 'OP',
        'other_payable' => 'OZ',
    ];

    /**
     * Řady vázané na účetní deník — v daňové evidenci deník neexistuje, takže je
     * firma v DE nevydává ani needituje. Pokladní, skladové a objednávkové řady
     * naopak DE používá (`CashDocumentService` vydává čísla PPD/VPD bez ohledu na
     * režim), proto celá routa `/document-series` pro DE zavřená být nesmí —
     * jinak si firma vlastní řadu pokladny zapne, ale prefix už nespraví.
     */
    public const DOUBLE_ENTRY_ONLY_SERIES = ['closing', 'opening', 'fx', 'transfer', 'manual', 'offset'];

    /**
     * Řady, které vydávají čísla do jedné tabulky dokladů s jednou unikátností čísla
     * (`uq_cashdoc_supplier_number`, `uq_other_item_doc_no`). Všechny začínají od jedničky,
     * takže dvě řady skupiny se stejným prefixem vydají totéž číslo dokladu.
     */
    public const PREFIX_GROUPS = [
        'pokladní řada' => ['cash_in', 'cash_out'],
        'řada ostatních položek' => ['other_receivable', 'other_payable'],
    ];

    /** Vestavěná šablona = dosavadní chování (`UZ-2026-0001`). */
    public const DEFAULT_TEMPLATE = '{PREFIX}-{YYYY}-{CCCC}';

    /** Horní mez čítače řady (stejný řád jako u faktur). */
    public const MAX_NEXT_NUMBER = 999999999;

    private const PREFIX_PATTERN = '/^[A-Z0-9]{1,10}$/';

    /**
     * Šablona = literály A–Z/0–9/`-`/`/`/`.`/`_` a placeholdery {PREFIX},
     * {YYYY}, {YY}, {C+} (padding dle počtu C). Malá písmena a mezery jsou
     * mimo — číslo dokladu se páruje a hledá, diakritiku a whitespace tam
     * nechceme.
     */
    private const FORMAT_PATTERN = '~^(?:[A-Z0-9\-/._]|\{PREFIX\}|\{YYYY\}|\{YY\}|\{C+\})+$~';

    private const FORMAT_MAX_LENGTH = 40;

    public function __construct(
        private readonly Connection $db,
        private readonly DocumentSeriesRepository $series,
        private readonly CashRegisterRepository $registers,
    ) {}

    /**
     * Vydá další číslo řady, např. `UZ-2026-0001`. Vyžaduje transakci
     * volajícího — atomicita výdeje s INSERTem zápisu (R13). Nový rok převezme prefix
     * a tvar čísla z předchozího roku řady ({@see self::settingsForYear()}).
     */
    public function next(int $supplierId, string $seriesCode, int $fiscalYear, int $registerId = 0): string
    {
        $fiscalYear = FiscalPeriodKey::year($fiscalYear); // druhé období téhož roku pokračuje v číslování
        if (!isset(self::DEFAULT_PREFIXES[$seriesCode])) {
            throw new ClosingException('unknown_series', 'Neznámá číselná řada "' . $seriesCode . '".');
        }
        if (!$this->db->pdo()->inTransaction()) {
            throw new ClosingException(
                'series_transaction_required',
                'Výdej čísla řady ' . $seriesCode . ' vyžaduje probíhající transakci (FOR UPDATE zámek).',
                500,
            );
        }

        $this->ensureYear($supplierId, $seriesCode, $fiscalYear, $registerId);
        $row = $this->series->lockRow($supplierId, $seriesCode, $fiscalYear, $registerId);
        if ($row === null) {
            throw new ClosingException(
                'operation_failed',
                'Řadu ' . $seriesCode . '/' . $fiscalYear . ' se nepodařilo zamknout pro výdej čísla.',
                500,
            );
        }
        $number = $this->continuedNumber($supplierId, $seriesCode, $fiscalYear, $registerId, $row);
        if ($number === $row['next_number']) {
            $this->series->bumpNextNumber($row['id']);
        } else {
            $this->series->setNextNumber($row['id'], $number + 1);
        }

        return self::format($row['prefix'], $fiscalYear, $number, $row['number_format']);
    }

    /**
     * Prefix, tvar a příští číslo řady v roce bez zápisu: řádek roku, jinak nastavení
     * nejbližšího dřívějšího roku s čítačem od jedné, jinak vestavěný prefix a tvar.
     *
     * @return array{prefix:string, number_format:string|null, next_number:int}
     */
    public function settingsForYear(int $supplierId, string $seriesCode, int $fiscalYear, int $registerId = 0): array
    {
        $fiscalYear = FiscalPeriodKey::year($fiscalYear);
        $row = $this->series->findYear($supplierId, $seriesCode, $fiscalYear, $registerId);
        if ($row === null) {
            $previous = $this->series->findLatestBefore($supplierId, $seriesCode, $fiscalYear, $registerId);
            $row = [
                'prefix'        => $previous['prefix'] ?? self::DEFAULT_PREFIXES[$seriesCode] ?? '',
                'number_format' => $previous['number_format'] ?? null,
                'next_number'   => 1,
            ];
        }
        $row['next_number'] = $this->continuedNumber($supplierId, $seriesCode, $fiscalYear, $registerId, $row);
        return $row;
    }

    private function ensureYear(int $supplierId, string $seriesCode, int $fiscalYear, int $registerId): void
    {
        $previous = $this->series->findLatestBefore($supplierId, $seriesCode, $fiscalYear, $registerId);
        $this->series->ensure(
            $supplierId,
            $seriesCode,
            $fiscalYear,
            $previous['prefix'] ?? self::DEFAULT_PREFIXES[$seriesCode],
            $registerId,
            $previous['number_format'] ?? null,
        );
    }

    /**
     * Tvar bez roku by po lednovém návratu čítače na jedničku vydal čísla loňských dokladů,
     * proto taková řada pokračuje za nejvyšším číslem téhož prefixu a tvaru v ostatních letech.
     *
     * @param array{prefix:string, number_format:string|null, next_number:int} $row
     */
    private function continuedNumber(int $supplierId, string $seriesCode, int $fiscalYear, int $registerId, array $row): int
    {
        $format = $row['number_format'];
        if ($format === null || str_contains($format, '{YYYY}') || str_contains($format, '{YY}')) {
            return $row['next_number'];
        }
        return max($row['next_number'], $this->series->highestNextInOtherYears(
            $supplierId, $seriesCode, $fiscalYear, $registerId, $row['prefix'], $format,
        ));
    }

    /**
     * Formát čísla dokladu řady — čistá funkce (unit-testovatelná bez DB).
     * `$template` NULL/prázdná = vestavěný `{PREFIX}-{YYYY}-{CCCC}`.
     */
    public static function format(string $prefix, int $fiscalYear, int $number, ?string $template = null): string
    {
        $fiscalYear = FiscalPeriodKey::year($fiscalYear); // druhé období téhož roku pokračuje v číslování
        $template = trim((string) $template);
        if ($template === '') {
            $template = self::DEFAULT_TEMPLATE;
        }

        $out = strtr($template, [
            '{PREFIX}' => $prefix,
            '{YYYY}'   => (string) $fiscalYear,
            '{YY}'     => substr((string) $fiscalYear, -2),
        ]);

        // Padding dle počtu C; delší číslo se NEZKRACUJE (po 9999 řada pokračuje pětimístně).
        return preg_replace_callback(
            '/\{(C+)\}/',
            static fn (array $m): string => str_pad((string) $number, strlen($m[1]), '0', STR_PAD_LEFT),
            $out,
        ) ?? $out;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function list(int $supplierId): array
    {
        return $this->series->list($supplierId);
    }

    /**
     * Nastaví prefix řady (validace `^[A-Z0-9]{1,10}$`); řádek lazy založí,
     * takže edit funguje i před prvním výdejem čísla.
     */
    public function updatePrefix(int $supplierId, string $seriesCode, int $fiscalYear, string $prefix): bool
    {
        return $this->updateSeries($supplierId, $seriesCode, $fiscalYear, ['prefix' => $prefix]);
    }

    /**
     * Nastaví prefix / šablonu čísla / čítač řady; řádek lazy založí, takže
     * edit funguje i před prvním výdejem čísla (#22 — převzetí řady z jiného
     * systému). `number_format => null` vrátí řadu na vestavěnou šablonu.
     *
     * `next_number` je číslo PŘÍŠTÍHO vydaného dokladu (stejná sémantika jako
     * u faktur, PUT /settings/supplier/invoice-counter). Čítač jde i snížit —
     * unikátnost čísla si hlídá cílová tabulka (např. `uq_cashdoc_supplier_number`),
     * takže kolize s už vystaveným dokladem skončí chybou uložení, ne tichým duplikátem.
     *
     * @param array{prefix?:string, number_format?:string|null, next_number?:int} $changes
     */
    /**
     * Založí řádek řady s daným prefixem a šablonou, pokud pro rok ještě není;
     * existující řádek nechá BEZE ZMĚNY, čítač včetně.
     *
     * Proti `updateSeries(['next_number' => 1])`, které se tady používalo: to jede
     * přes `ON DUPLICATE KEY UPDATE next_number = VALUES(next_number)`, takže dvě
     * souběžná vystavení dokladu skončila tak, že B po commitu A vrátilo čítač na 1
     * a obě transakce vydaly totéž číslo (spadne na `uq_cashdoc_supplier_number`).
     */
    public function ensureSeriesRow(
        int $supplierId,
        string $seriesCode,
        int $fiscalYear,
        string $prefix,
        ?string $numberFormat = null,
        int $registerId = 0,
    ): void {
        $fiscalYear = FiscalPeriodKey::year($fiscalYear); // druhé období téhož roku pokračuje v číslování
        if (!isset(self::DEFAULT_PREFIXES[$seriesCode])) {
            throw new ClosingException('unknown_series', 'Neznámá číselná řada "' . $seriesCode . '".');
        }
        if (preg_match(self::PREFIX_PATTERN, $prefix) !== 1) {
            throw new ClosingException(
                'invalid_prefix',
                'Prefix řady musí být 1–10 znaků A–Z/0–9 (zadáno "' . $prefix . '").',
            );
        }
        $this->assertPrefixFree($supplierId, $prefix, $seriesCode, $fiscalYear, $registerId);
        $this->series->ensure(
            $supplierId,
            $seriesCode,
            $fiscalYear,
            $prefix,
            $registerId,
            self::normalizeTemplate($numberFormat),
        );
    }

    public function updateSeries(int $supplierId, string $seriesCode, int $fiscalYear, array $changes, int $registerId = 0): bool
    {
        $fiscalYear = FiscalPeriodKey::year($fiscalYear); // druhé období téhož roku pokračuje v číslování
        if (!isset(self::DEFAULT_PREFIXES[$seriesCode])) {
            throw new ClosingException('unknown_series', 'Neznámá číselná řada "' . $seriesCode . '".');
        }

        $patch = [];

        if (array_key_exists('prefix', $changes)) {
            $prefix = (string) $changes['prefix'];
            if (preg_match(self::PREFIX_PATTERN, $prefix) !== 1) {
                throw new ClosingException(
                    'invalid_prefix',
                    'Prefix řady musí být 1–10 znaků A–Z/0–9 (zadáno "' . $prefix . '").',
                );
            }
            $patch['prefix'] = $prefix;
        }

        if (array_key_exists('number_format', $changes)) {
            $patch['number_format'] = self::normalizeTemplate($changes['number_format']);
        }

        if (array_key_exists('next_number', $changes)) {
            $next = (int) $changes['next_number'];
            if ($next < 1 || $next > self::MAX_NEXT_NUMBER) {
                throw new ClosingException(
                    'invalid_next_number',
                    'Další číslo řady musí být celé číslo 1–' . self::MAX_NEXT_NUMBER . '.',
                );
            }
            $patch['next_number'] = $next;
        }

        if ($patch === []) {
            throw new ClosingException('validation_failed', 'Není co měnit — zadej prefix, number_format nebo next_number.');
        }

        $scopedCash = $registerId > 0 && in_array($seriesCode, self::PREFIX_GROUPS['pokladní řada'], true);
        $pdo = $this->db->pdo();
        $ownTx = $scopedCash && !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            if ($scopedCash && !$this->registers->existsForUpdate($supplierId, $registerId)) {
                throw new ClosingException('validation_failed', 'Pokladna register_id=' . $registerId . ' u této firmy neexistuje.');
            }

            // Řady jedné skupiny (pokladní, ostatní položky) se potkávají v jedné tabulce
            // dokladů: firemní řada a vlastní řada pokladny nebo druhu obě začínají od
            // jedničky, takže shodný prefix = duplicitní číslo dokladu při ukládání. Ruční
            // editaci prefixu v Nástrojích proto hlídáme tady, ne až v databázi.
            if (isset($patch['prefix'])) {
                $this->assertPrefixFree($supplierId, $patch['prefix'], $seriesCode, $fiscalYear, $registerId);
            }

            // Řádek nového roku vzniká s nastavením z předchozího roku i tehdy, když se mění
            // jen část (třeba příští číslo).
            $this->ensureYear($supplierId, $seriesCode, $fiscalYear, $registerId);
            $changed = $this->series->upsert(
                $supplierId,
                $seriesCode,
                $fiscalYear,
                self::DEFAULT_PREFIXES[$seriesCode],
                $patch,
                $registerId,
            );
            if ($ownTx) {
                $pdo->commit();
            }
            return $changed;
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Prefix řady ze skupiny {@see PREFIX_GROUPS} nesmí držet jiná řada téže skupiny —
     * ani firemní (register_id = 0), ani vlastní řada jiné pokladny nebo druhu.
     * Kontroluje se přes obě řady skupiny (PPD i VPD, OP i OZ), protože sdílejí jednu
     * unikátnost čísla. Řady mimo skupiny se nekontrolují.
     *
     * Řádek firemní řady vzniká až s prvním dokladem roku (lazy `ensure()` ve {@see next()})
     * a dostane výchozí prefix. Ten si proto firemní řada drží i bez řádku: vlastní řada si
     * vestavěné prefixy skupiny (PPD/VPD, OP/OZ) nevezme nikdy, jiná firemní řada skupiny
     * ne v roce, kdy jejich řada ještě nemá řádek.
     */
    private function assertPrefixFree(int $supplierId, string $prefix, string $seriesCode, int $fiscalYear, int $registerId): void
    {
        $label = self::prefixGroup($seriesCode);
        if ($label === null) {
            return;
        }
        $group = self::PREFIX_GROUPS[$label];
        $rows = $this->series->list($supplierId);
        if ($registerId > 0) {
            foreach ($group as $companyCode) {
                if (strcasecmp(self::DEFAULT_PREFIXES[$companyCode], $prefix) === 0) {
                    throw new ClosingException(
                        'series_prefix_taken',
                        'Prefix "' . $prefix . '" patří společné řadě firmy — vlastní řada potřebuje jiný.',
                    );
                }
            }
        }

        $companyRowThisYear = [];
        foreach ($rows as $row) {
            if ((int) $row['register_id'] === 0 && (int) $row['fiscal_year'] === $fiscalYear) {
                $companyRowThisYear[(string) $row['series_code']] = true;
            }
        }
        foreach ($group as $companyCode) {
            if ($companyCode === $seriesCode || isset($companyRowThisYear[$companyCode])) {
                continue;
            }
            if ($registerId === 0 && strcasecmp(self::DEFAULT_PREFIXES[$companyCode], $prefix) === 0) {
                throw new ClosingException(
                    'series_prefix_taken',
                    'Prefix "' . $prefix . '" dostane při prvním dokladu roku jiná ' . $label . ' — zvolte jiný.',
                );
            }
        }

        foreach ($rows as $row) {
            if (!in_array((string) $row['series_code'], $group, true)) {
                continue;
            }
            $sameScope = (int) $row['register_id'] === $registerId && (string) $row['series_code'] === $seriesCode;
            if ($sameScope || strcasecmp((string) $row['prefix'], $prefix) !== 0) {
                continue;
            }
            throw new ClosingException(
                'series_prefix_taken',
                'Prefix "' . $prefix . '" už používá jiná ' . $label . ' — dvě řady se stejným prefixem by vydaly totéž číslo dokladu.',
            );
        }
    }

    /** Skupina řady z {@see PREFIX_GROUPS} (klíč = název do hlášky); null = řada mimo skupiny. */
    private static function prefixGroup(string $seriesCode): ?string
    {
        foreach (self::PREFIX_GROUPS as $label => $group) {
            if (in_array($seriesCode, $group, true)) {
                return $label;
            }
        }
        return null;
    }

    /**
     * Vlastní řada (pokladny nebo druhu ostatní položky) pro rok: má-li řádek, nic nemění;
     * jinak ho založí s prefixem a šablonou z nejnovějšího roku téže řady. Prefix i šablona
     * se přes roky nemění — účetní řadu zná a řada převzatá z jiného systému
     * (`{YY}{PREFIX}{CCCCC}`) by v lednu jinak tiše přešla na vestavěný tvar.
     *
     * Lazy `ensure()` v {@see next()} zná jen výchozí prefix firemní řady, takže by pro rok
     * bez řádku vyrobil kolizní řadu; proto volající tohle volá před každým výdejem čísla.
     * Vrací false, když řada nemá žádný rok — prefix pak musí zvolit volající.
     */
    public function ensureOwnSeriesYear(int $supplierId, string $seriesCode, int $registerId, int $fiscalYear): bool
    {
        $fiscalYear = FiscalPeriodKey::year($fiscalYear); // druhé období téhož roku pokračuje v číslování
        if ($registerId <= 0) {
            throw new \LogicException('ensureOwnSeriesYear je jen pro vlastní řadu (register_id > 0).');
        }
        $latest = null;
        // list() řadí roky sestupně, první shoda je nejnovější rok řady.
        foreach ($this->series->list($supplierId) as $row) {
            if ((string) $row['series_code'] !== $seriesCode || (int) $row['register_id'] !== $registerId) {
                continue;
            }
            if ((int) $row['fiscal_year'] === $fiscalYear) {
                return true;
            }
            $latest ??= $row;
        }
        if ($latest === null) {
            return false;
        }
        // `ensure` semantika, ne `updateSeries`: čítač se smí nastavit jen při skutečném
        // zakládání řádku, jinak ho souběžné vystavení vrátí na 1.
        $this->ensureSeriesRow($supplierId, $seriesCode, $fiscalYear, (string) $latest['prefix'],
            $latest['number_format'] !== null ? (string) $latest['number_format'] : null, $registerId);
        return true;
    }

    /**
     * Smaže vlastní řadu (všechny roky) — volá se při mazání nepoužitého druhu ostatní
     * položky, aby v Nástrojích nezůstala řada, ze které už nikdo nevydá číslo.
     */
    public function deleteOwnSeries(int $supplierId, string $seriesCode, int $registerId): void
    {
        if ($registerId <= 0) {
            throw new \LogicException('Společnou řadu firmy nelze smazat.');
        }
        $this->series->deleteScope($supplierId, $seriesCode, $registerId);
    }

    /**
     * Ověří šablonu čísla a vrátí ji k uložení; prázdná / vestavěná = NULL
     * (řada se vrací na `{PREFIX}-{YYYY}-{CCCC}`).
     */
    public static function normalizeTemplate(mixed $template): ?string
    {
        $t = strtoupper(trim((string) $template));
        if ($t === '' || $t === self::DEFAULT_TEMPLATE) {
            return null;
        }
        if (mb_strlen($t) > self::FORMAT_MAX_LENGTH) {
            throw new ClosingException(
                'invalid_number_format',
                'Šablona čísla řady smí mít nejvýše ' . self::FORMAT_MAX_LENGTH . ' znaků.',
            );
        }
        if (preg_match(self::FORMAT_PATTERN, $t) !== 1) {
            throw new ClosingException(
                'invalid_number_format',
                'Šablona čísla řady smí obsahovat jen A–Z, 0–9, "-", "/", ".", "_"'
                . ' a placeholdery {PREFIX}, {YYYY}, {YY}, {C…} (zadáno "' . $t . '").',
            );
        }
        if (preg_match('/\{C+\}/', $t) !== 1) {
            throw new ClosingException(
                'invalid_number_format',
                'Šablona čísla řady musí obsahovat čítač {C…} (např. {CCCCC}), jinak by se čísla opakovala.',
            );
        }
        return $t;
    }
}
