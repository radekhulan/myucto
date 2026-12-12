<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Tax\Nonprofit\NonprofitGiftElectionGuard;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use PDO;

/**
 * Výběr řádku přijetí na fond (`facts.receipt.line_id`) v editoru rozhodnutí konceptu J6: zúčtování z fondu
 * a úbytek fondu. Které řádky deníku server přijme, rozhoduje strážce volby daru
 * ({@see NonprofitGiftElectionGuard::receiptCandidates()}), tedy stejné pravidlo jako při potvrzení; tady se jen
 * najde řádek podkladu ve snímku konceptu a kandidáti se doplní o údaje řádku, zápisu a období.
 */
final readonly class J6ReceiptCandidates
{
    public function __construct(
        private Connection $db,
        private J6AssessmentDraftQueryService $queries,
        private J6SourceFilterScan $scan,
        private J6SourcePageContext $context,
        private NonprofitGiftElectionGuard $guard,
        private DimensionPeriodGuard $periods,
    ) {}

    /**
     * @return array{rows: list<array<string,mixed>>, next: ?int}
     */
    public function page(J6DraftContext $draft, string $sourceId, ?string $title, int $after, int $limit): array
    {
        // Strážce čte potvrzenou historii stejně jako potvrzení (čtení aktuálního stavu jen v transakci), jako náhled obnovy.
        return $this->periods->transaction(fn (): array => $this->read($draft, $sourceId, $title, $after, $limit));
    }

    /** @return array{rows: list<array<string,mixed>>, next: ?int} */
    private function read(J6DraftContext $draft, string $sourceId, ?string $title, int $after, int $limit): array
    {
        $source = $this->sourceRow($draft, $sourceId);
        $page = $this->guard->receiptCandidates($draft->supplierId, $draft->periodId, $source, $title, $after, $limit);
        if ($page['rows'] === []) return ['rows' => [], 'next' => $page['next']];
        $ids = array_keys($page['rows']);
        $stmt = $this->db->pdo()->prepare('SELECT l.id, l.account_id, a.account_code, a.name AS account_name, l.signed_amount,
                e.period_id, p.fiscal_year
            FROM journal_entry_lines l
            JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
            JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            JOIN accounting_periods p ON p.supplier_id=e.supplier_id AND p.id=e.period_id
            WHERE l.supplier_id=? AND l.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$draft->supplierId, ...$ids]);
        $lines = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
        $context = $this->context->forLines($draft->supplierId, array_map(static fn (int $id): string => 'line:' . $id, $ids));
        $rows = [];
        foreach ($page['rows'] as $id => $candidate) {
            $line = $lines[$id] ?? null;
            $entry = $context['line:' . $id] ?? null;
            if ($line === null || $entry === null) continue;
            $rows[] = ['id' => 'line:' . $id, 'line_id' => $id, 'date' => $entry['date'], 'entry_id' => $entry['entry_id'],
                'document_no' => $entry['document_no'], 'description' => $entry['description'], 'partner' => $entry['partner'],
                'account_id' => (int) $line['account_id'], 'account_code' => (string) $line['account_code'], 'account_name' => (string) $line['account_name'],
                'amount_cents' => (int) bcmul((string) $line['signed_amount'], '100', 0),
                'period_id' => (int) $line['period_id'], 'fiscal_year' => (int) $line['fiscal_year'],
                'confirmed' => $candidate['confirmed'], 'from_profit' => $candidate['from_profit'], 'remaining_cents' => $candidate['remaining_cents']];
        }
        return ['rows' => $rows, 'next' => $page['next']];
    }

    /**
     * Řádek podkladu konceptu podle id: týž průchod snímkem jako filtr `source_id` stránky podkladů.
     *
     * @return array<string,mixed>
     */
    private function sourceRow(J6DraftContext $draft, string $sourceId): array
    {
        $filter = J6SourceFilter::fromQuery(['source_id' => $sourceId], true);
        $position = ['after_ordinal' => -1, 'row_offset' => 0];
        do {
            $page = $this->scan->scan(fn (int $after): array => $this->queries->sourcePage($draft, $after),
                $filter, $draft->supplierId, $draft->draftId, $position, 1);
            if ($page['rows'] !== []) return $page['rows'][0];
            $position = $page['next'];
        } while ($position !== null);
        throw new NonprofitTaxAssessmentException('nonprofit_tax_source_not_found', 'Řádek podkladu v konceptu není.', 404);
    }
}
