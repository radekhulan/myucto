<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Tax\Nonprofit\GiftElectionReadMemo;
use MyInvoice\Service\Tax\Nonprofit\J6AuthoritativeCalculator;
use MyInvoice\Service\Tax\Nonprofit\NonprofitGiftElectionGuard;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use PDO;

/**
 * Řádky konceptu, které rozhodují o přijetích na fond, pro jednu nabídku přijetí (J6ReceiptCandidates). Strážce
 * je chce po dávkách kandidátů (až NonprofitGiftElectionGuard::CANDIDATE_BATCHES na požadavek); řádky deníku, rozhodnutí
 * konceptu i řádky snímku se proto pamatují pro celý požadavek ({@see GiftElectionReadMemo}) a každý chunk snímku se
 * přečte a ověří nejvýš jednou ({@see chunk()}). Čtení běží uvnitř `GiftElectionReadMemo::run()` volajícího.
 */
final class J6DraftElectionRows
{
    /**
     * @param callable(int):array{rows:list<array<string,mixed>>, findings:list<array<string,mixed>>, next_cursor:?int} $readChunk
     *        ověřené čtení stránky snímku konceptu za pořadím chunku
     * @param array{profile:string, manual:bool, asserted:string} $posture postavení konceptu (J6DraftRestorePlanner::posture)
     * @param ?callable():?bool $stale zastarání podkladů konceptu ({@see J6DraftSourceStaleness::stale()}); null = nezjišťovat
     */
    public function __construct(
        private readonly Connection $db,
        private readonly J6SourceFilterScan $scan,
        private readonly GiftElectionReadMemo $memo,
        private readonly J6DraftContext $context,
        private readonly int $manifest,
        private readonly mixed $readChunk,
        private readonly array $posture,
        private readonly int $exclude,
        private readonly mixed $stale = null,
    ) {}

    /** Stránka snímku za pořadím chunku, v rámci požadavku přečtená jednou. */
    public function chunk(int $afterOrdinal): array
    {
        return $this->memo->once('chunk:' . $afterOrdinal, fn (): array => ($this->readChunk)($afterOrdinal));
    }

    /**
     * Řádky podkladu podle řádků deníku (J6SourceFilterScan::rowsByLine, jen chunky podle rozsahu) zapamatované pro
     * požadavek (nalezené i nenalezené id). Hledané řádky jsou řádky snímku konceptu (řádek editoru, řádky s rozhodnutím).
     * Nenajde-li se některý podle dnešního deníku, deník ho od snímku změnil nebo smazal, nebo ve snímku není: o tom
     * rozhodne jednou za požadavek otisk podkladů. Zastaralý koncept skončí 409 `nonprofit_tax_draft_source_stale` (jako
     * náhled a potvrzení, náprava je obnova konceptu), jinak řádek ve snímku není a ve výsledku chybí. Snímek se neprochází,
     * výsledek tak nezávisí na jeho velikosti.
     *
     * @param list<int> $lines
     * @return array<int,array{row:array<string,mixed>, findings:list<array<string,mixed>>}>
     */
    public function rowsByLine(array $lines): array
    {
        $found = $this->memo->byId('source_row', $lines,
            fn (array $missing): array => $this->scan->rowsByLine($this->chunk(...), $this->context->supplierId, $this->manifest, $missing));
        if (count($found) < count(array_unique($lines)) && $this->stale !== null
            && $this->memo->once('source_stale', fn (): ?bool => ($this->stale)()) === true) {
            throw J6DraftAvailability::staleSources();
        }
        return $found;
    }

    /**
     * Řádky konceptu podle přijetí ({@see NonprofitGiftElectionGuard::electionRow()}): rozhodnutí řádků zápisů období,
     * které debetují účet fondu některého z přijetí, a řádků událostí zdroje modulu fondů, zařazená pravidly výpočtu.
     * Bez řádku editoru (`exclude`, ten nese rozhodnutí z požadavku).
     *
     * @param list<int> $origins
     * @return array<int,list<array<string,mixed>>>
     */
    public function forOrigins(array $origins): array
    {
        if ($origins === []) return [];
        $ids = array_fill_keys($origins, true);
        $accounts = array_values(array_unique($this->memo->byId('origin_account', $origins, fn (array $missing): array => $this->originAccounts($missing))));
        foreach ($this->memo->byId('fund_debit_lines', $accounts, fn (array $missing): array => $this->fundDebitLines($missing)) as $lines) {
            foreach ($lines as $id) $ids[$id] = true;
        }
        foreach ($this->memo->byId('capital_lines', $origins, fn (array $missing): array => $this->capitalLines($missing)) as $lines) {
            foreach ($lines as $id) $ids[$id] = true;
        }
        unset($ids[$this->exclude]);
        $decisions = $this->memo->byId('draft_decision', array_keys($ids), fn (array $missing): array => $this->decisions($missing));
        if ($decisions === []) return [];
        $wanted = array_fill_keys($origins, true);
        $out = [];
        foreach ($this->rowsByLine(array_keys($decisions)) as $line => $found) {
            $row = $found['row'];
            $decision = $decisions[$line];
            // Výsledek ročního testu přijetí v témže konceptu se nepřebírá (classifyDecisionBeforeTest): strážce zúčtování
            // s přijetím v testu neporovnává (electionRow: přijetí `pending` výsledek nemá) a zúčtování bez uvedeného výsledku
            // i v testu (`pending`) vychází jako zdaněné, takže by se výsledek strážce nezměnil.
            try {
                $classification = J6AuthoritativeCalculator::classifyDecision($row, $decision, $this->posture['profile'], $this->posture['manual'],
                    $this->posture['asserted'])['classification'];
            } catch (NonprofitTaxAssessmentException) {
                // Rozhodnutí, které pravidla odmítnou, potvrzení konceptu nepustí. Čerpání a úbytek s odkazem na přijetí se
                // přesto počítají do stropu přijetí (bez zařazení, jako kandidát nabídky): vynechané by ukázaly vyšší zůstatek,
                // než potvrzení dovolí. Rozhodnutí přijetí bez zařazení se vynechá (volbu daru by zkreslilo).
                if (($row['kind'] ?? null) === 'receipt') continue;
                $classification = [];
            }
            $election = NonprofitGiftElectionGuard::electionRow($row + ['decision' => $decision, 'classification' => $classification]);
            if ($election !== null && isset($wanted[$election['origin']])) $out[$election['origin']][] = $election;
        }
        return $out;
    }

    /** @param list<int> $origins @return array<int,int> přijetí => účet fondu (řádky po primárním klíči, po dávkách {@see J6InBatch}) */
    private function originAccounts(array $origins): array
    {
        $out = [];
        foreach (J6InBatch::chunks($origins) as $batch) {
            $stmt = $this->db->pdo()->prepare('SELECT id, account_id FROM journal_entry_lines WHERE supplier_id=? AND id IN (' . J6InBatch::marks($batch) . ')');
            $stmt->execute([$this->context->supplierId, ...$batch]);
            foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $account) $out[(int) $id] = (int) $account;
        }
        return $out;
    }

    /**
     * Řádky zápisů období s debetem účtu fondu. Debety jdou po indexu (firma, účet, zápis) jen v rozsahu id zápisů období
     * (první a poslední zápis období po indexu (firma, období), dvě čtení indexu), ne přes debety všech let; přesné období
     * hlídá spojení se zápisem po primárním klíči, řádky zápisu jdou po indexu (firma, zápis). Účty po dávkách {@see J6InBatch}.
     *
     * @param list<int> $accounts
     * @return array<int,list<int>> účet => řádky zápisů
     */
    private function fundDebitLines(array $accounts): array
    {
        $out = array_fill_keys($accounts, []);
        $bounds = $this->db->pdo()->prepare('SELECT (SELECT id FROM journal_entries WHERE supplier_id=? AND period_id=? ORDER BY id LIMIT 1),
            (SELECT id FROM journal_entries WHERE supplier_id=? AND period_id=? ORDER BY id DESC LIMIT 1)');
        $bounds->execute([$this->context->supplierId, $this->context->periodId, $this->context->supplierId, $this->context->periodId]);
        [$first, $last] = $bounds->fetch(PDO::FETCH_NUM) ?: [null, null];
        if ($first === null || $last === null) return $out;
        foreach (J6InBatch::chunks($accounts) as $batch) {
            $stmt = $this->db->pdo()->prepare('SELECT STRAIGHT_JOIN DISTINCT f.account_id, o.id FROM journal_entry_lines f FORCE INDEX (ix_jel_closing_by_account)
                JOIN journal_entries e ON e.supplier_id=f.supplier_id AND e.id=f.entry_id AND e.period_id=?
                JOIN journal_entry_lines o ON o.supplier_id=f.supplier_id AND o.entry_id=f.entry_id
                WHERE f.supplier_id=? AND f.account_id IN (' . J6InBatch::marks($batch) . ') AND f.entry_id BETWEEN ? AND ? AND f.side=\'debit\'');
            $stmt->execute([$this->context->periodId, $this->context->supplierId, ...$batch, (int) $first, (int) $last]);
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$account, $id]) $out[(int) $account][] = (int) $id;
        }
        return $out;
    }

    /** @param list<int> $origins @return array<int,list<int>> přijetí => řádky zápisů událostí zdroje modulu fondů (po dávkách {@see J6InBatch}) */
    private function capitalLines(array $origins): array
    {
        $out = array_fill_keys($origins, []);
        foreach (J6InBatch::chunks($origins) as $batch) {
            $stmt = $this->db->pdo()->prepare('SELECT s.source_line_id, l.id FROM nonprofit_capital_sources s
                JOIN nonprofit_capital_events ev ON ev.supplier_id=s.supplier_id AND ev.source_id=s.id
                JOIN journal_entry_lines l ON l.supplier_id=ev.supplier_id AND l.entry_id=ev.entry_id
                WHERE s.supplier_id=? AND s.source_line_id IN (' . J6InBatch::marks($batch) . ')');
            $stmt->execute([$this->context->supplierId, ...$batch]);
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$origin, $id]) $out[(int) $origin][] = (int) $id;
        }
        return $out;
    }

    /** @param list<int> $lines @return array<int,array<string,mixed>> řádek => rozhodnutí konceptu (po klíči, dávky 500) */
    private function decisions(array $lines): array
    {
        $out = [];
        foreach (J6InBatch::chunks($lines, 500) as $batch) {
            $sources = array_map(static fn (int $id): string => 'line:' . $id, $batch);
            $stmt = $this->db->pdo()->prepare('SELECT source_id, payload_json FROM nonprofit_tax_draft_decisions WHERE supplier_id=? AND draft_id=? AND source_id IN (' . J6InBatch::marks($sources) . ')');
            $stmt->execute([$this->context->supplierId, $this->context->draftId, ...$sources]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $decision = json_decode((string) $row['payload_json'], true, flags: JSON_THROW_ON_ERROR);
                if (is_array($decision)) $out[(int) substr((string) $row['source_id'], 5)] = $decision;
            }
        }
        return $out;
    }
}
