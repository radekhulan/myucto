<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Reports;

use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Repository\LedgerReportRepository;
use MyInvoice\Service\Accounting\AccountCodeRange;
use MyInvoice\Service\Accounting\AccountCodeRangeException;
use MyInvoice\Service\Accounting\JournalDescriptionBuilder;

/**
 * Podrobný export sdílí PS a obraty s hlavní knihou; doklady předává po dávkách.
 * U firmy s jednoduchým zápisem nese pohyb pole dvojic jako opis účtu a řádek staršího
 * zápisu 1 : N se rozloží na díly ({@see JournalLineContext::pieceMovements()}).
 * Popis řádku je bez čísla dokladu, pokladny a protistrany jako v deníku
 * ({@see JournalDescriptionBuilder::withoutDocumentHead()}): číslo dokladu má vlastní sloupec.
 */
final class GeneralLedgerDetailService
{
    /**
     * Rozpis se skládá v paměti (mPDF i PhpSpreadsheet drží celý dokument) a musí
     * stihnout limit PHP (512 MB, 60 s). Změřeno na syntetickém deníku: 10 000 řádků
     * ≈ 30 s. Nad limitem vrací 422 dřív, než se začne sázet.
     */
    public const MAX_LINES = 10000;

    /** Účty jdou v PDF plynule za sebou; hlavička, počáteční stav a součty účtu zaberou asi 6 řádků. */
    public const PDF_ACCOUNT_LINES = 6;

    public function __construct(
        private readonly LedgerReportRepository $ledger,
        private readonly JournalLineContext $context,
        private readonly JournalEntryRepository $entries,
        /** Limit rozpisu pro tuto instanci; test akce ho snižuje, aby nepotřeboval 10 000 řádků. */
        private readonly int $maxLines = self::MAX_LINES,
    ) {}

    /** Limit velikosti rozpisu (viz assertExportSize()) s limitem této instance. */
    public function checkExportSize(array $data): void
    {
        self::assertExportSize($data, $this->maxLines);
    }

    /**
     * Účty knihy v rozsahu (pravidlo AccountCodeRange, stejné jako filtr deníku) a součty
     * přepočtené jen z nich. Akce rozsah ověřuje už před sestavením knihy.
     */
    public static function selectAccounts(array $data, string $from = '', string $to = ''): array
    {
        try {
            $range = AccountCodeRange::parse($from, $to);
        } catch (AccountCodeRangeException $e) {
            throw new ReportException('validation_failed', $e->getMessage(), 422);
        }
        $data['account_from'] = $range->from;
        $data['account_to'] = $range->to;
        // Bez rozpadu jsou v datech jen syntetiky: mez s analytikou (501.100) vybere celou
        // syntetiku 501 na obou krajích rozsahu, ne jen na horním.
        $syntheticOnly = empty($data['analytics']);
        $data['accounts'] = array_values(array_filter($data['accounts'],
            static fn (array $a): bool => $range->contains((string) $a['account_code'], $syntheticOnly)));
        return self::recountTotals($data);
    }

    /**
     * Volba „Skrýt účty s nulovým obratem i zůstatkem": vynechá účty, jejichž počáteční
     * i konečný zůstatek je nulový, takže se jejich pohyby v období vyrušily (typicky
     * zápis a jeho storno opačnou stranou). Obraty takového účtu jsou MD = D, součty
     * knihy proto zůstanou vyrovnané.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function hideZeroAccounts(array $data): array
    {
        $cents = static fn (mixed $v): int => (int) round(((float) $v) * 100);
        $data['accounts'] = array_values(array_filter($data['accounts'], static fn (array $a): bool =>
            $cents($a['opening_md']) !== $cents($a['opening_d'])
            || $cents($a['closing_md']) !== 0 || $cents($a['closing_d']) !== 0
            || $cents($a['turnover_md']) !== $cents($a['turnover_d'])));
        $data['hide_zero'] = true;
        return self::recountTotals($data);
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private static function recountTotals(array $data): array
    {
        foreach ($data['totals'] as $key => $_) {
            $cents = 0;
            foreach ($data['accounts'] as $a) $cents += (int) round($a[$key] * 100);
            $data['totals'][$key] = $cents / 100;
        }
        return $data;
    }

    /** @return array{name:string, ic:string} */
    public function supplierIdentity(int $supplierId): array
    {
        return $this->ledger->supplierIdentity($supplierId);
    }

    /** Velikost rozpisu vybraných účtů (`line_count` ze souhrnu a hlavičky a součty účtů) proti limitu PDF. */
    public static function assertExportSize(array $data, int $maxLines = self::MAX_LINES): void
    {
        $lines = 0;
        foreach ($data['accounts'] as $a) {
            // Počet řádků dává jen kniha sestavená pro rozpis (`forDetail`). Bez něj by
            // limit propustil libovolně velký rozpis a vynechal účty vyrušené červeným stornem.
            if (!array_key_exists('line_count', $a)) {
                throw new \LogicException('Rozpis hlavní knihy potřebuje knihu sestavenou s forDetail.');
            }
            $lines += (int) $a['line_count'];
        }
        $size = $lines + count($data['accounts']) * self::PDF_ACCOUNT_LINES;
        if ($size > $maxLines) {
            throw new ReportException('export_too_large', sprintf(
                'Rozpis má %s řádků v %s účtech, pro PDF je to příliš mnoho (nejvýše %s řádků, hlavička a součty účtu se počítají jako %d řádků). Zužte období nebo rozsah účtů.',
                number_format($lines, 0, ',', ' '), number_format(count($data['accounts']), 0, ',', ' '),
                number_format($maxLines, 0, ',', ' '), self::PDF_ACCOUNT_LINES,
            ), 422);
        }
    }

    /**
     * Sloupec Doklad doplní číslem z dokladu jako deník; popis zkrátí jen řádku, která číslo
     * dokladu ve sloupci má, jinak by identifikace dokladu z PDF zmizela úplně.
     *
     * @param array<string,mixed> $line
     * @param array{document_no:?string, parts:array{kind:?string, partner:?string, vs:?string, text:?string}}|null $facts
     * @return array<string,mixed>
     */
    private static function shortDescription(array $line, ?array $facts): array
    {
        if ($facts === null) {
            return $line;
        }
        if (JournalDescriptionBuilder::clean($line['document_no'] ?? null) === null) {
            $line['document_no'] = $facts['document_no'];
        }
        if ($line['document_no'] !== null) {
            $line['description'] = JournalDescriptionBuilder::withoutDocumentHead($line['description'] ?? null, $facts['parts'], (string) ($line['source_type'] ?? ''));
        }
        return $line;
    }

    /**
     * Události start/line/end dovolují oběma formátům zpracovat i dlouhý účet
     * bez pole celého roku. Kontrolují se proti téže agregaci jako souhrnná kniha.
     * @return \Generator<int,array<string,mixed>>
     */
    public function events(int $supplierId, array $data, array $filters, bool $afterClosing, int $batchSize = 500): \Generator
    {
        $accounts = $data['accounts'];
        if ($accounts === []) return;
        $filters = GeneralLedgerService::ledgerFilters($filters, $supplierId, (string) $data['from'], (string) $data['to']);
        $rows = $this->ledger->generalLedgerLineBatches($supplierId, $data, $filters, $afterClosing, $batchSize);
        $index = 0;
        $started = false;
        $balance = $md = $d = $count = 0;
        foreach ($rows as $batch) {
            $parts = $this->entries->descriptionParts($supplierId, array_column($batch, 'entry_id'));
            foreach ($this->context->withCounterAccounts($supplierId, $batch, true) as $line) {
                $line = self::shortDescription($line, $parts[(int) $line['entry_id']] ?? null);
                while ((int) $accounts[$index]['account_id'] !== (int) $line['group_id']) {
                    $a = $accounts[$index++];
                    if (!$started) yield ['kind' => 'start', 'account' => $a];
                    yield $this->end($a, $started ? $balance : (int) round(($a['opening_md'] - $a['opening_d']) * 100), $md, $d, $count);
                    $started = false;
                    $md = $d = $count = 0;
                    if (!isset($accounts[$index])) {
                        throw self::mismatch(['group_id' => (int) $line['group_id'], 'group_code' => (string) $line['group_code']]);
                    }
                }
                $a = $accounts[$index];
                if (!$started) {
                    $balance = (int) round(($a['opening_md'] - $a['opening_d']) * 100);
                    yield ['kind' => 'start', 'account' => $a];
                    $started = true;
                }
                $count++;
                // Jednoduchý zápis: řádek staršího zápisu 1 : N jde po dílech jako v opisu účtu;
                // počet řádků pro kontrolu proti souhrnu zůstává po řádcích deníku.
                $movements = JournalLineContext::pieceMovements($line);
                unset($line['pair_pieces']);
                if (array_key_exists('pair_status', $line)) {
                    $line += ['pair_piece' => null];
                }
                foreach ($movements === null ? [$line] : array_column($movements, 'row') as $move) {
                    $amount = (int) round($move['amount'] * 100);
                    if ($move['side'] === 'debit') { $md += $amount; $balance += $amount; }
                    else { $d += $amount; $balance -= $amount; }
                    yield ['kind' => 'line', 'item' => $move + ['balance' => $balance / 100]];
                }
            }
        }
        while (isset($accounts[$index])) {
            $a = $accounts[$index++];
            if (!$started) yield ['kind' => 'start', 'account' => $a];
            yield $this->end($a, $started ? $balance : (int) round(($a['opening_md'] - $a['opening_d']) * 100), $md, $d, $count);
            $started = false;
            $md = $d = $count = 0;
        }
    }

    private function end(array $account, int $balance, int $md, int $d, int $count): array
    {
        // Počet řádků chytí i ztracenou nebo zdvojenou dvojici, která se v částkách vynuluje
        // (zápis a jeho červené storno). Souhrn ho nese jen v knize sestavené pro rozpis.
        if ($md !== (int) round($account['turnover_md'] * 100)
            || $d !== (int) round($account['turnover_d'] * 100)
            || $balance !== (int) round(($account['closing_md'] - $account['closing_d']) * 100)
            || (array_key_exists('line_count', $account) && $count !== (int) $account['line_count'])) {
            throw self::mismatch([
                'account_code' => (string) $account['account_code'],
                'detail_cents' => ['md' => $md, 'd' => $d, 'balance' => $balance],
                'lines' => ['detail' => $count, 'summary' => $account['line_count'] ?? null],
                'summary' => ['md' => $account['turnover_md'], 'd' => $account['turnover_d'], 'balance' => $account['closing_md'] - $account['closing_d']],
            ]);
        }
        return ['kind' => 'end', 'account' => $account];
    }

    /** Souhrn i rozpis čtou tentýž snímek, nesoulad je tedy chyba sestavy, ne souběh. */
    private static function mismatch(array $context): ReportException
    {
        return new ReportException('ledger_detail_mismatch', 'Rozpis dokladů nesouhlasí se souhrnem hlavní knihy. Kontaktujte podporu.', 409, $context);
    }
}
