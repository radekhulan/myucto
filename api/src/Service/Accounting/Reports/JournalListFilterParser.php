<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Reports;

use InvalidArgumentException;
use MyInvoice\Http\IsoDate;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Service\Accounting\AccountCodeRange;
use MyInvoice\Service\Accounting\AccountCodeRangeException;
use MyInvoice\Service\Accounting\Dimension\DimensionException;
use MyInvoice\Service\Accounting\Dimension\DimensionFilter;
use MyInvoice\Service\Accounting\Dimension\DimensionFilterQuery;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Service\Accounting\JournalIntegrityService;
use MyInvoice\Service\DocumentList\DocumentListQuery;

/**
 * Filtr seznamu Deníku z query parametrů. Jediné místo, kde se parametry seznamu převádějí
 * na filtr {@see \MyInvoice\Repository\JournalEntryRepository::buildWhere()}: seznam, export,
 * soupiska, hromadné akce i balíček podkladů běžící na pozadí z uložených parametrů tak berou
 * přesně tytéž zápisy, které uživatel vidí na obrazovce.
 */
final class JournalListFilterParser
{
    /**
     * Strop počtu zápisů, které filtr `?integrity=` promítne do WHERE ... IN (…).
     * Nálezů integrity bývají jednotky až desítky; strop je pojistka proti
     * neomezenému IN listu, kdyby se v datech něco rozjelo.
     */
    public const INTEGRITY_FILTER_LIMIT = 1000;

    /**
     * Všechny parametry, které parser čte (seznam, soupiska i balíček podkladů). Kdo filtr
     * ukládá a přehrává později (balíček podkladů), bere je odsud, aby nový filtr nevypadl.
     */
    public const QUERY_KEYS = [
        'integrity', 'document_no', 'period_id', 'date_from', 'date_to', 'source_type', 'source_id', 'entry_id',
        'posted', 'automation', 'reversal', 'pair_status', 'account_from', 'account_to', 'q', 'amount_from', 'amount_to',
        'dimension_value_id', 'dimension_descendants', 'line_account_from', 'line_account_to',
        'advanced_filter', 'global_dimension_value_id', 'global_dimension_descendants',
    ];

    public function __construct(
        private readonly JournalIntegrityService $integrity,
        private readonly ChartOfAccountsRepository $accounts,
        private readonly DimensionService $dimensions,
    ) {}

    /**
     * Filtr seznamu bez dimenze (tu přidá {@see dimension()}).
     *
     * @param array<string,mixed> $q query params (Request::getQueryParams())
     * @throws InvalidArgumentException|DimensionException
     * @return array<string,mixed>
     */
    public function parse(array $q, int $supplierId, bool $insights = false): array
    {
        $filters = [];
        $globalDimension = DimensionFilterQuery::parse($this->dimensions, $supplierId,
            $q['global_dimension_value_id'] ?? null, $q['global_dimension_descendants'] ?? null);
        $advancedParams = $insights ? $q : ['advanced_filter' => $q['advanced_filter'] ?? ''];
        $advanced = DocumentListQuery::parse($advancedParams, DocumentListQuery::JOURNAL, $globalDimension);
        if ($advanced !== null) {
            $filters['document_list'] = $advanced;
        }
        // „Jen nálezy kontroly integrity deníku" — dashboard akce journal_integrity
        // umí prokliknout jen JEDEN zápis, takže u víc nálezů uživatel skončil na
        // nefiltrovaném deníku a neměl jak zjistit, co vlastně nesedí. Seznam se
        // počítá NAŽIVO (ne z journal_integrity_findings, kde je jen vzorek 100
        // nálezů z posledního nočního běhu), aby filtr odpovídal aktuálním datům.
        if (($q['integrity'] ?? '') === JournalIntegrityService::TYPE_AMOUNT_MISMATCH) {
            $filters['entry_ids'] = $this->integrity->amountMismatchEntryIds($supplierId, self::INTEGRITY_FILTER_LIMIT);
        }
        if (!empty($q['document_no'])) $filters['document_no'] = mb_substr(trim((string) $q['document_no']), 0, 50);
        if (!empty($q['period_id']))   $filters['period_id'] = (int) $q['period_id'];
        if (!empty($q['date_from']))   $filters['date_from'] = (string) $q['date_from'];
        if (!empty($q['date_to']))     $filters['date_to'] = (string) $q['date_to'];
        if (!empty($q['source_type'])) $filters['source_type'] = (string) $q['source_type'];
        if (!empty($q['source_id']))   $filters['source_id'] = (int) $q['source_id'];
        // Přesný odskok na jeden zápis (deep-link ?entry_id=) — bez něj se filtrovalo
        // jen datem zápisu a vedle hledaného se vypsal celý ten den.
        if (!empty($q['entry_id']))    $filters['entry_id'] = (int) $q['entry_id'];
        if (array_key_exists('posted', $q) && $q['posted'] !== '') {
            $filters['posted'] = filter_var($q['posted'], FILTER_VALIDATE_BOOLEAN);
        }
        if (in_array(($q['automation'] ?? null), ['auto', 'approved', 'manual'], true)) {
            $filters['automation'] = (string) $q['automation'];
        }
        // Stav stornování. `reversed` = zápis, který byl stornovaný; `reversal` = samotný
        // protizápis; `none` = zápis, kterého se stornování netýká. Bez filtru se v deníku
        // stornované dvojice hledají očima, protože stojí u sebe jen když se nefiltruje datem.
        if (in_array(($q['reversal'] ?? null), ['reversed', 'reversal', 'any', 'none'], true)) {
            $filters['reversal'] = (string) $q['reversal'];
        }
        // Zápisy jednoduché formy, které zůstaly složené (M : N k ruční úpravě) nebo
        // převod nepřipadá v úvahu.
        if (in_array(($q['pair_status'] ?? null), ['composite_mn', 'ineligible'], true)) {
            $filters['pair_status'] = (string) $q['pair_status'];
        }
        // Rozsah účtů je prefixový včetně krajů (AccountCodeRange): 5 až 5 = celá třída 5.
        $from = $q['account_from'] ?? '';
        $to = $q['account_to'] ?? '';
        if (!is_string($from) || !is_string($to)) {
            throw new AccountCodeRangeException('account_from a account_to musí být jedna hodnota.');
        }
        $range = AccountCodeRange::parse($from, $to);
        if ($range->from !== '') $filters['account_from'] = $range->from;
        if ($range->to !== '')   $filters['account_to'] = $range->to;
        // Jedno vyhledávací pole přijímá i přesný kód účtu. Překládá se na tentýž
        // rozsah jako explicitní účetní filtr, takže částka i export zůstanou na
        // společné cestě. Explicitní rozsah má přednost a q pak zůstává fulltextem.
        if (!empty($q['q'])) {
            $query = mb_substr(trim((string) $q['q']), 0, 100);
            $account = !isset($filters['account_from']) && !isset($filters['account_to'])
                ? $this->findAccountFromSearch($supplierId, $query)
                : null;
            if ($account !== null) {
                $code = (string) $account['account_code'];
                // Prefixový rozsah: syntetika 221 až 221 zahrne i své analytiky.
                $filters['account_from'] = $code;
                $filters['account_to'] = $code;
            } else {
                $filters['q'] = $query;
            }
        }
        if (isset($q['amount_from']) && $q['amount_from'] !== '' && is_numeric($q['amount_from'])) {
            $filters['amount_from'] = (float) $q['amount_from'];
        }
        if (isset($q['amount_to']) && $q['amount_to'] !== '' && is_numeric($q['amount_to'])) {
            $filters['amount_to'] = (float) $q['amount_to'];
        }
        return $filters;
    }

    /**
     * Filtr na hodnotu dimenze (`dimension_value_id`, `dimension_descendants`) se stejnými
     * parametry i sémantikou řádku jako sestavy.
     *
     * @param array<string,mixed> $q
     * @throws DimensionException neplatná nebo cizí hodnota dimenze
     */
    public function dimension(array $q, int $supplierId): ?DimensionFilter
    {
        return DimensionFilterQuery::parse($this->dimensions, $supplierId, $q['dimension_value_id'] ?? null, $q['dimension_descendants'] ?? null);
    }

    /**
     * Výběr soupisky dokladů (#356): filtr seznamu Deníku včetně dimenze a povinný rozsah
     * účtů soupisky `line_account_from`/`line_account_to`. Soupiska i balíček podkladů
     * validují parametry stejně.
     *
     * @param array<string,mixed> $q
     * @return array{filters:array<string,mixed>, line_account_from:string, line_account_to:string, dimension_descendants:bool}
     * @throws ReportException neplatný vstup (validation_failed 422, nebo kód chyby dimenze)
     */
    public function documentList(array $q, int $supplierId): array
    {
        $lineFrom = $q['line_account_from'] ?? null;
        $lineTo = $q['line_account_to'] ?? null;
        if (!is_string($lineFrom) || !is_string($lineTo) || trim($lineFrom) === '' || trim($lineTo) === '') {
            throw new ReportException('validation_failed', 'Zadejte rozsah účtů soupisky (line_account_from a line_account_to), například 5 až 5 pro nákladové účty.', 422);
        }
        foreach (['date_from', 'date_to'] as $key) {
            if (isset($q[$key]) && $q[$key] !== '' && (!is_string($q[$key]) || !IsoDate::isValid($q[$key]))) {
                throw new ReportException('validation_failed', "{$key} musí být platné datum ve tvaru RRRR-MM-DD.", 422);
            }
        }
        try {
            $lineRange = AccountCodeRange::parse($lineFrom, $lineTo);
            $filters = $this->parse($q, $supplierId);
            $dimension = $this->dimension($q, $supplierId);
        } catch (InvalidArgumentException $e) {
            throw new ReportException('validation_failed', $e->getMessage(), 422);
        } catch (DimensionException $e) {
            throw new ReportException($e->errorCode, $e->getMessage(), $e->httpStatus);
        }
        if ($dimension !== null) {
            $filters['dimension'] = $dimension;
        }
        return [
            'filters'               => $filters,
            'line_account_from'     => $lineRange->from,
            'line_account_to'       => $lineRange->to,
            'dimension_descendants' => (string) ($q['dimension_descendants'] ?? '1') !== '0',
        ];
    }

    /** @return array<string,mixed>|null */
    private function findAccountFromSearch(int $supplierId, string $query): ?array
    {
        $exact = $this->accounts->findByCode($supplierId, $query);
        if ($exact !== null) return $exact;

        $normalized = preg_replace('/[.\s_-]+/u', '', $query) ?? '';
        if ($normalized === '' || !ctype_digit($normalized)) return null;

        $matches = array_values(array_filter(
            $this->accounts->listForTenant($supplierId, true),
            static fn (array $account): bool => preg_replace('/[.\s_-]+/u', '', (string) $account['account_code']) === $normalized,
        ));
        return count($matches) === 1 ? $matches[0] : null;
    }
}
