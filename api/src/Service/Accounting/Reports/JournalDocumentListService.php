<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Reports;

use MyInvoice\Repository\JournalDocumentShares;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionFilter;

/**
 * Soupiska dokladů z filtru Deníku (#356): doklady, jejichž řádky v rozsahu účtů soupisky
 * (a v dimenzi filtru) tvoří částku k doložení, například k vyúčtování dotace. Výběr dělá
 * {@see JournalEntryRepository::documentSelection()}; tahle služba k němu přidá hlavičku
 * (firma, filtr Deníku, rozsah soupisky, datum vytvoření) a u dokladu důvody k ověření.
 *
 * Soupiska je pracovní podklad ke dni vytvoření: zaúčtování a dimenze se později mohou
 * změnit, proto nese datum a stav v hlavičce.
 */
final class JournalDocumentListService
{
    public const MAX_DOCUMENTS = 5000;

    private const NO_DOCUMENT = 'Zápis bez dokladu v evidenci';
    private const ALLOCATION_UNRESOLVED = 'Společná alokace: původní doklad nejde z uloženého plánu určit, dohledejte ho ručně';

    /** Druhy skupin, které nejsou typem zdroje deníku. */
    private const KIND_LABELS = [
        'internal_document' => 'Interní doklad',
        'entry'             => 'Účetní zápis bez dokladu',
        // Z uzávěrky zbývají jen skladové sloty (uzavření knih soupiska vynechává).
        'closing'           => 'Uzávěrka zásob',
    ];

    private const REVERSAL_LABELS = [
        'reversed' => 'jen stornované zápisy',
        'reversal' => 'jen protizápisy storna',
        'any'      => 'stornované zápisy i protizápisy',
        'none'     => 'bez storen',
    ];

    private const AUTOMATION_LABELS = [
        'auto'     => 'automaticky zaúčtované',
        'approved' => 'potvrzené návrhy',
        'manual'   => 'ručně zaúčtované',
    ];

    private const PAIR_STATUS_LABELS = [
        'composite_mn' => 'zápisy M : N k ruční úpravě',
        'ineligible'   => 'zápisy, které nejde rozložit na dvojice',
    ];

    public function __construct(
        private readonly JournalEntryRepository $journal,
        private readonly JournalExportService $journalExport,
    ) {}

    /**
     * @param array<string,mixed> $filters filtr seznamu Deníku (JournalAction::parseFilters)
     * @return array{entity:array<string,mixed>, filters:array<string,mixed>, documents:list<array<string,mixed>>, totals:array{amount:float, count:int, to_check:int}}
     * @throws ReportException 422 too_many_rows
     */
    public function build(
        int $supplierId,
        array $filters,
        string $lineAccountFrom,
        string $lineAccountTo,
        bool $dimensionDescendants = true,
        ?string $preparedBy = null,
        int $maxDocuments = self::MAX_DOCUMENTS,
    ): array {
        $rows = $this->journal->documentSelection($supplierId, $filters, $lineAccountFrom, $lineAccountTo, $maxDocuments);
        if (count($rows) > $maxDocuments) {
            throw new ReportException(
                'too_many_rows',
                'Filtru odpovídá příliš mnoho dokladů (nad ' . $maxDocuments . ') pro jednu soupisku — zúžte rozsah dat (období/datum).',
                422,
            );
        }

        $rows = $this->withSelfAssessedVat($rows, fn(array $entryIds): array => $this->journal->reverseChargePostings($supplierId, $entryIds, $filters, $lineAccountFrom, $lineAccountTo));
        $documents = [];
        $amount = 0.0;
        $toCheck = 0;
        foreach ($rows as $row) {
            $row = self::withLabels($row);
            $row['checks'] = self::checks($row);
            $documents[] = $row;
            $amount += (float) $row['amount'];
            if ($row['checks'] !== []) {
                $toCheck++;
            }
        }

        [$dateFrom, $dateTo] = $this->journalExport->periodBounds($supplierId, $filters);
        $dimension = $filters['dimension'] ?? null;
        return [
            'entity'    => $this->journalExport->loadEntity($supplierId) + ['prepared_by' => $preparedBy],
            'filters'   => [
                'date_from'             => $dateFrom,
                'date_to'               => $dateTo,
                'line_account_from'     => $lineAccountFrom,
                'line_account_to'       => $lineAccountTo,
                'dimension'             => $dimension instanceof DimensionFilter ? $dimension->toArray()['label'] : null,
                'dimension_descendants' => $dimensionDescendants,
                'journal'               => self::journalFilterLabels($filters),
                'drafts_excluded'       => $this->journal->documentSelectionDraftCount($supplierId, $filters, $lineAccountFrom, $lineAccountTo),
            ],
            'documents' => $documents,
            'totals'    => [
                'amount'   => round($amount, 2),
                'count'    => count($documents),
                'to_check' => $toCheck,
            ],
        ];
    }

    /**
     * Soupiska z předem určených dílů, například z vazeb zdroje financování (#356). Doklady seskupuje
     * totéž pravidlo jako {@see build()}; `amount` sčítá díly v pořádku, `review_amount` díly ke kontrole.
     *
     * @param array<string,mixed> $funding hlavička zdroje, soupiska ji jen předá exportu
     * @param array<string,string> $reasonLabels texty důvodů dílů podle kódu
     * @return array{entity:array<string,mixed>, funding:array<string,mixed>, documents:list<array<string,mixed>>, totals:array{amount:float, review:float, count:int, to_check:int}}
     * @throws ReportException 422 too_many_rows
     */
    public function buildFromShares(
        int $supplierId,
        JournalDocumentShares $shares,
        array $funding,
        array $reasonLabels,
        ?string $preparedBy = null,
        int $maxDocuments = self::MAX_DOCUMENTS,
    ): array {
        $rows = $this->journal->documentSelectionFromShares($supplierId, $shares, $maxDocuments);
        if (count($rows) > $maxDocuments) {
            throw new ReportException('too_many_rows', 'Zdroj má pro jednu soupisku příliš mnoho dokladů. Limit: ' . $maxDocuments, 422);
        }
        $rows = $this->withSelfAssessedVat($rows, fn(array $entryIds): array => $this->journal->reverseChargePostingsFromShares($supplierId, $entryIds, $shares));
        $documents = [];
        $amount = $review = 0.0;
        $toCheck = 0;
        foreach ($rows as $row) {
            $row = self::withLabels($row);
            $checks = array_map(static fn(string $code): string => $reasonLabels[$code] ?? $code, $row['reasons']);
            if ($row['corrected_outside'] && !in_array('reversed', $row['reasons'], true)) {
                $checks[] = 'Doklad má storno nebo opravu, která není mezi vazbami zdroje';
            }
            if ($row['entry_missing']) {
                $checks[] = 'Účetní zápis už v Deníku není';
            }
            // Text o filtru Deníku se zdroje netýká, storno mimo vazby má vlastní.
            $own = self::checks(['corrected_outside' => false] + $row);
            if ($row['doc_kind'] === 'entry' && $row['entry_ids'] === []) {
                $own = array_map(static fn(string $check): string => $check === self::NO_DOCUMENT ? 'Doklad smazaného zápisu evidence zdroje nenese' : $check, $own);
            }
            $row['checks'] = [...$checks, ...$own];
            $documents[] = $row;
            $amount += (float) $row['amount'];
            $review += (float) $row['review_amount'];
            if ($row['checks'] !== []) {
                $toCheck++;
            }
        }
        return [
            'entity'    => $this->journalExport->loadEntity($supplierId) + ['prepared_by' => $preparedBy],
            'funding'   => $funding,
            'documents' => $documents,
            'totals'    => ['amount' => round($amount, 2), 'review' => round($review, 2), 'count' => count($documents), 'to_check' => $toCheck],
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function withLabels(array $row): array
    {
        $row['kind_label'] = self::KIND_LABELS[$row['doc_kind']] ?? JournalSourceLabel::label((string) $row['doc_kind']);
        $row['date'] = $row['document_date'] ?? $row['first_entry_date'];
        return $row;
    }

    /**
     * Za celou nákladovou stranu zápisů lze převzít zaúčtovanou DPH. Pokud filtr
     * vybral jen některé řádky nebo část dimenze, samotný obrat účtu 343 její podíl neurčuje.
     *
     * @param list<array<string,mixed>> $rows
     * @param callable(list<int>):array<int,array<string,mixed>> $postingsOf zaúčtovaná daň a náklad zápisů
     * @return list<array<string,mixed>>
     */
    private function withSelfAssessedVat(array $rows, callable $postingsOf): array
    {
        $entryIds = [];
        foreach ($rows as $row) {
            if ($row['reverse_charge'] ?? false) {
                array_push($entryIds, ...$row['entry_ids'], ...$row['origin_entry_ids']);
            }
        }
        $postings = $postingsOf(array_values(array_unique($entryIds)));
        $out = [];
        foreach ($rows as $row) {
            $vat = 0.0;
            $toCheck = false;
            if ($row['reverse_charge']) {
                // Zaúčtovanou daň smazaného zápisu už zjistit nejde (jen soupiska z dílů).
                $toCheck = $row['entry_missing'] ?? false;
                // Zápis společné alokace daň nenese: vyruší-li se jeho řádky, DPH dokladu nemění. Díl alokace
                // je bez výhrady, jen když původní zápis dokládá, že daň v nákladu není (plný odpočet).
                if ((float) $row['allocation_amount'] !== 0.0) {
                    $toCheck = $toCheck || $row['allocation_source_missing'] || $row['origin_entry_ids'] === [] || (float) $row['supplier_vat'] !== 0.0
                        || array_any($row['origin_entry_ids'], static fn (int $id): bool => !($postings[$id]['has_vat'] ?? false) || (float) $postings[$id]['vat'] !== 0.0);
                }
                foreach (array_diff($row['entry_ids'], $row['allocation_entry_ids']) as $id) {
                    $entry = $postings[$id] ?? null;
                    if ($entry === null) {
                        $toCheck = true;
                        break;
                    }
                    if ((float) $entry['selected_cost'] === 0.0) {
                        continue;
                    }
                    $wholeCost = !$row['mixed_sides'] && (float) $entry['selected_cost'] === (float) $entry['cost_turnover'];
                    if (!$entry['has_vat'] || (float) $row['supplier_vat'] !== 0.0 || (!$wholeCost && (float) $entry['vat'] !== 0.0)) {
                        $toCheck = true;
                        break;
                    }
                    $vat += (float) $entry['vat'];
                }
            }
            $vat = round($vat, 2);
            $row['vat_to_check'] = $toCheck;
            $row['self_assessed_vat'] = !$toCheck && $vat !== 0.0 ? $vat : null;
            unset($row['supplier_vat'], $row['allocation_amount']);
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Další zúžení výběru filtrem Deníku do hlavičky soupisky (období, rozsah soupisky
     * a dimenzi hlavička uvádí zvlášť). Bez nich by soupiska vypadala jako úplná.
     *
     * @param array<string,mixed> $filters
     * @return list<string>
     */
    public static function journalFilterLabels(array $filters): array
    {
        $labels = [];
        if (!empty($filters['source_type'])) {
            $labels[] = 'zdroj ' . JournalSourceLabel::label((string) $filters['source_type'])
                . (!empty($filters['source_id']) ? ' #' . (int) $filters['source_id'] : '');
        } elseif (!empty($filters['source_id'])) {
            $labels[] = 'zdroj #' . (int) $filters['source_id'];
        }
        if (!empty($filters['entry_id'])) {
            $labels[] = 'zápis #' . (int) $filters['entry_id'];
        }
        if (isset($filters['entry_ids'])) {
            $labels[] = 'jen nálezy kontroly integrity';
        }
        if (!empty($filters['document_no'])) {
            $labels[] = 'číslo dokladu „' . (string) $filters['document_no'] . '“';
        }
        if (!empty($filters['q'])) {
            $labels[] = 'hledání „' . (string) $filters['q'] . '“';
        }
        if ((string) ($filters['account_from'] ?? '') !== '' || (string) ($filters['account_to'] ?? '') !== '') {
            $labels[] = 'zápisy s účtem ' . ((string) ($filters['account_from'] ?? '') ?: '…') . ' až ' . ((string) ($filters['account_to'] ?? '') ?: '…');
        }
        if (array_key_exists('posted', $filters)) {
            $labels[] = $filters['posted'] ? 'jen zaúčtované' : 'jen koncepty';
        }
        if (isset($filters['reversal'])) {
            $labels[] = self::REVERSAL_LABELS[$filters['reversal']] ?? (string) $filters['reversal'];
        }
        if (isset($filters['automation'])) {
            $labels[] = self::AUTOMATION_LABELS[$filters['automation']] ?? (string) $filters['automation'];
        }
        if (isset($filters['pair_status'])) {
            $labels[] = self::PAIR_STATUS_LABELS[$filters['pair_status']] ?? (string) $filters['pair_status'];
        }
        if (isset($filters['amount_from']) || isset($filters['amount_to'])) {
            $labels[] = 'částka zápisu ' . (isset($filters['amount_from']) ? 'od ' . self::number((float) $filters['amount_from']) : '')
                . (isset($filters['amount_from'], $filters['amount_to']) ? ' ' : '')
                . (isset($filters['amount_to']) ? 'do ' . self::number((float) $filters['amount_to']) : '');
        }
        return $labels;
    }

    /**
     * Důvody, proč doklad v soupisce ověřit ručně (prázdné = bez výhrad).
     *
     * @param array<string,mixed> $row
     * @return list<string>
     */
    public static function checks(array $row): array
    {
        $checks = [];
        $selfAssessedVat = (float) ($row['self_assessed_vat'] ?? 0);
        if ($row['vat_to_check'] ?? false) {
            $checks[] = 'Reverse charge: podíl DPH v částce k doložení nelze určit ze zaúčtování. Ověřte jej podle položek faktury a rozpisu daně.';
        } elseif ($selfAssessedVat !== 0.0) {
            $checks[] = 'Reverse charge: k doložení zahrnuje DPH přiznanou odběratelem, která na faktuře není; doložte ji výpočtem k faktuře a rekapitulací přiznání a úhrady za období';
        }
        if ($row['allocation_unresolved'] ?? false) {
            $checks[] = self::ALLOCATION_UNRESOLVED;
        }
        // Druhý údaj mají jen díly zdroje: zmizel zápis bez odkazu na doklad, proto je u nich i důvod výše.
        if (($row['allocation_source_missing'] ?? false) || ($row['allocation_origin_gone'] ?? false)) {
            $checks[] = 'Společná alokace: původní zápis dokladu už v Deníku není';
        }
        if ($row['doc_kind'] === 'entry') {
            $checks[] = self::NO_DOCUMENT;
        } elseif ($row['document_total'] === null) {
            $checks[] = 'Celková částka dokladu není v evidenci';
        }
        if ($row['mixed_sides'] ?? false) {
            $checks[] = 'V rozsahu jsou účty různých druhů (náklady, výnosy, rozvaha), částka sčítá obě strany';
        }
        if ($row['corrected_outside'] ?? false) {
            $checks[] = 'Storno nebo oprava dokladu leží mimo filtr (jiné období, koncept nebo jiný filtr Deníku)';
        }
        $currency = $row['document_currency'] ?? null;
        if ($currency !== null && $currency !== 'CZK') {
            $checks[] = 'Doklad v cizí měně, celkem v ' . $currency;
        }
        if ((float) $row['amount'] < 0) {
            $checks[] = 'Záporná částka (vratka nebo storno)';
        } elseif (!($row['vat_to_check'] ?? false) && $row['document_total'] !== null && $currency === 'CZK'
            && round(abs((float) $row['amount'] - $selfAssessedVat) - abs((float) $row['document_total']), 2) > 0) {
            $checks[] = 'K doložení převyšuje celkovou částku dokladu';
        }
        return $checks;
    }

    private static function number(float $value): string
    {
        return number_format($value, 2, ',', ' ');
    }
}
