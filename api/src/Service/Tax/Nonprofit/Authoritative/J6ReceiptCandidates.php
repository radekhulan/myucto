<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Tax\Nonprofit\J6AuthoritativeCalculator;
use MyInvoice\Service\Tax\Nonprofit\NonprofitGiftElectionGuard;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use PDO;

/**
 * Výběr řádku přijetí na fond (`facts.receipt.line_id`) v editoru rozhodnutí konceptu J6: zúčtování z fondu
 * a úbytek fondu. Které řádky deníku server přijme, rozhoduje strážce volby daru
 * ({@see NonprofitGiftElectionGuard::receiptCandidates()}) kontrolami potvrzení. Tady se najde řádek podkladu
 * ve snímku konceptu (bez průchodu snímkem, {@see J6SourceFilterScan::rowsByLine()}), řádky konceptu téhož přijetí
 * (jeho rozhodnutí a ostatní čerpání, zařazené pravidly výpočtu) a kandidáti se doplní o údaje řádku, zápisu a období.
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
     * @param array{title?: ?string, facts?: array<string,mixed>} $decision rozhodnutí řádku podkladu z editoru
     * @param bool $journalContext doklad, popis a protistrana zápisu (jen přihlášená relace, ne token)
     * @return array{rows: list<array<string,mixed>>, next: ?int}
     */
    public function page(J6DraftContext $draft, string $sourceId, array $decision, int $after, int $limit, bool $journalContext = true): array
    {
        // Jeden konzistentní snímek čtení (REPEATABLE READ) bez zamykání: strážce čte historii bez zámku,
        // potvrzování a odvolávání tak nabídku neblokuje a nabídka je neblokuje.
        return $this->periods->transaction(fn (): array => $this->read($draft, $sourceId, $decision, $after, $limit, $journalContext));
    }

    /** @return array{rows: list<array<string,mixed>>, next: ?int} */
    private function read(J6DraftContext $context, string $sourceId, array $decision, int $after, int $limit, bool $journalContext): array
    {
        if (preg_match('/^line:([1-9][0-9]{0,18})$/D', $sourceId, $match) !== 1) throw new \InvalidArgumentException('Source id is invalid.');
        $line = (int) $match[1];
        $draft = $this->queries->get($context->supplierId, $context->periodId, $context->draftId, $context->actor);
        $manifest = $draft['source_manifest_id'] ?? null;
        if (!is_int($manifest) || $manifest <= 0) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_source_not_captured', 'Koncept nemá neměnný stránkovaný zdroj.', 409);
        }
        $chunk = fn (int $ordinal): array => $this->queries->sourcePage($context, $ordinal);
        $source = $this->scan->rowsByLine($chunk, $context->supplierId, $manifest, [$line])[$line]['row']
            ?? throw new NonprofitTaxAssessmentException('nonprofit_tax_source_not_found', 'Řádek podkladu v konceptu není.', 404);
        $posture = J6DraftRestorePlanner::posture(is_array($draft['header'] ?? null) ? $draft['header'] : []);
        $current = fn (array $origins): array => $this->draftRows($context, $manifest, $chunk, $posture, $line, $origins);
        $page = $this->guard->receiptCandidates($context->supplierId, $context->periodId, $source, $decision,
            $posture['asserted'] === '' ? null : $posture['asserted'], $after, $limit, $current);
        if ($page['rows'] === []) return ['rows' => [], 'next' => $page['next']];
        $ids = array_keys($page['rows']);
        // Údaje řádku po LEFT JOIN: kandidát přijatý strážcem se nevynechá ani bez kontextu zápisu.
        $stmt = $this->db->pdo()->prepare('SELECT l.id, l.account_id, a.account_code, a.name AS account_name, l.signed_amount,
                e.entry_date, e.period_id, p.fiscal_year
            FROM journal_entry_lines l
            LEFT JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
            LEFT JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            LEFT JOIN accounting_periods p ON p.supplier_id=e.supplier_id AND p.id=e.period_id
            WHERE l.supplier_id=? AND l.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$context->supplierId, ...$ids]);
        $details = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
        $entries = !$journalContext ? [] : $this->context->forLines($context->supplierId, array_map(static fn (int $id): string => 'line:' . $id, $ids));
        return ['rows' => self::rows($page['rows'], $details, $entries), 'next' => $page['next']];
    }

    /**
     * Řádky nabídky: každý kandidát strážce právě jednou, chybějící údaje řádku nebo zápisu jako null.
     *
     * @param array<int,array<string,mixed>> $candidates kandidáti strážce podle id řádku (vzestupně)
     * @param array<int|string,array<string,mixed>> $details údaje řádku deníku podle id
     * @param array<string,array<string,mixed>> $entries kontext zápisu podle `line:<id>` ({@see J6SourcePageContext::forLines()})
     * @return list<array<string,mixed>>
     */
    public static function rows(array $candidates, array $details, array $entries): array
    {
        $rows = [];
        foreach ($candidates as $id => $candidate) {
            $line = $details[$id] ?? [];
            $entry = $entries['line:' . $id] ?? [];
            $rows[] = ['id' => 'line:' . $id, 'line_id' => $id,
                'date' => isset($line['entry_date']) ? (string) $line['entry_date'] : ($entry['date'] ?? null),
                'entry_id' => $entry['entry_id'] ?? null,
                'document_no' => $entry['document_no'] ?? null, 'description' => $entry['description'] ?? null, 'partner' => $entry['partner'] ?? null,
                'account_id' => isset($line['account_id']) ? (int) $line['account_id'] : null,
                'account_code' => isset($line['account_code']) ? (string) $line['account_code'] : null,
                'account_name' => isset($line['account_name']) ? (string) $line['account_name'] : null,
                'amount_cents' => isset($line['signed_amount']) ? (int) bcmul((string) $line['signed_amount'], '100', 0) : null,
                'period_id' => isset($line['period_id']) ? (int) $line['period_id'] : null,
                'fiscal_year' => isset($line['fiscal_year']) ? (int) $line['fiscal_year'] : null,
                'confirmed' => $candidate['confirmed'], 'decided_in_draft' => $candidate['decided_in_draft'],
                'needs_treatment_evidence' => $candidate['needs_treatment_evidence'],
                'receipt_title' => $candidate['receipt_title'], 'receipt_claim_exemption' => $candidate['receipt_claim_exemption'],
                'from_profit' => $candidate['from_profit'], 'remaining_cents' => $candidate['remaining_cents']];
        }
        return $rows;
    }

    /**
     * Řádky konceptu, které se týkají daných přijetí: rozhodnutí řádku přijetí a čerpání ostatních řádků (odkaz
     * `facts.receipt.line_id`, zdroj modulu fondů), zařazené pravidly výpočtu ({@see J6AuthoritativeCalculator::classifyDecision()})
     * a převedené na tvar strážce ({@see NonprofitGiftElectionGuard::electionRow()}). Řádek bez rozhodnutí nebo
     * s rozhodnutím, které výpočet odmítne, se nepočítá (potvrzení by neprošlo z jiného důvodu). Řádek podkladu
     * editoru (`$exclude`) se vynechá: nahrazuje ho posuzované čerpání.
     *
     * Čerpání přijetí je řádek zápisu s debetem téhož analytického účtu fondu (ruční zúčtování i úbytek; jiný účet
     * potvrzení odmítne samo). Rozhodnutí se proto hledají jen u řádků takových zápisů období, ne průchodem všemi
     * rozhodnutími konceptu: rozsah dotazu roste s pohyby fondu, ne s podkladem.
     *
     * @param list<int> $origins
     * @return array<int,list<array<string,mixed>>>
     */
    private function draftRows(J6DraftContext $context, int $manifest, callable $chunk, array $posture, int $exclude, array $origins): array
    {
        if ($origins === []) return [];
        $pdo = $this->db->pdo();
        $marks = static fn (array $values): string => implode(',', array_fill(0, count($values), '?'));
        $ids = [];
        foreach ($origins as $origin) $ids[$origin] = true;
        // Řádky zápisů období s debetem účtu fondu některého z přijetí: účty přijetí po primárním klíči, debety po indexu
        // (firma, účet, zápis, strana), zápis a jeho řádky po klíči.
        $stmt = $pdo->prepare('SELECT DISTINCT account_id FROM journal_entry_lines WHERE supplier_id=? AND id IN (' . $marks($origins) . ')');
        $stmt->execute([$context->supplierId, ...$origins]);
        $accounts = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if ($accounts !== []) {
            $stmt = $pdo->prepare('SELECT DISTINCT o.id FROM journal_entry_lines f
                JOIN journal_entries e ON e.supplier_id=f.supplier_id AND e.id=f.entry_id AND e.period_id=?
                JOIN journal_entry_lines o ON o.supplier_id=f.supplier_id AND o.entry_id=f.entry_id
                WHERE f.supplier_id=? AND f.account_id IN (' . $marks($accounts) . ') AND f.side=\'debit\'');
            $stmt->execute([$context->periodId, $context->supplierId, ...$accounts]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $ids[(int) $id] = true;
        }
        // Zdroj modulu fondů: řádky zápisů jeho událostí (odkaz na přijetí nese snímek v `fund_release`).
        $stmt = $pdo->prepare('SELECT l.id FROM nonprofit_capital_sources s
            JOIN nonprofit_capital_events ev ON ev.supplier_id=s.supplier_id AND ev.source_id=s.id
            JOIN journal_entry_lines l ON l.supplier_id=ev.supplier_id AND l.entry_id=ev.entry_id
            WHERE s.supplier_id=? AND s.source_line_id IN (' . $marks($origins) . ')');
        $stmt->execute([$context->supplierId, ...$origins]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $ids[(int) $id] = true;
        unset($ids[$exclude]);
        $decisions = [];
        foreach (array_chunk(array_keys($ids), 500) as $batch) {
            $sources = array_map(static fn (int $id): string => 'line:' . $id, $batch);
            $stmt = $pdo->prepare('SELECT source_id, payload_json FROM nonprofit_tax_draft_decisions WHERE supplier_id=? AND draft_id=? AND source_id IN (' . $marks($sources) . ')');
            $stmt->execute([$context->supplierId, $context->draftId, ...$sources]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $decisions[(string) $row['source_id']] = json_decode((string) $row['payload_json'], true, flags: JSON_THROW_ON_ERROR);
        }
        $lines = array_map(static fn (string $id): int => (int) substr($id, 5), array_keys($decisions));
        if ($lines === []) return [];
        $wanted = array_fill_keys($origins, true);
        $out = [];
        foreach ($this->scan->rowsByLine($chunk, $context->supplierId, $manifest, $lines) as $found) {
            $row = $found['row'];
            $decision = $decisions[$row['id']] ?? null;
            if (!is_array($decision)) continue;
            try {
                $classified = J6AuthoritativeCalculator::classifyDecision($row, $decision, $posture['profile'], $posture['manual'], $posture['asserted']);
            } catch (NonprofitTaxAssessmentException) {
                continue;
            }
            $election = NonprofitGiftElectionGuard::electionRow($row + ['decision' => $decision, 'classification' => $classified['classification']]);
            if ($election !== null && isset($wanted[$election['origin']])) $out[$election['origin']][] = $election;
        }
        return $out;
    }
}
