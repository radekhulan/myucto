<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Activation\OpeningBalanceDocuments;
use MyInvoice\Service\Accounting\TakenOverRecord;
use MyInvoice\Service\Accounting\Card\CardSettlementService;
use MyInvoice\Service\Accounting\Closing\ClosingSourceId;
use MyInvoice\Service\Accounting\Closing\FxCaseCarryingProjection;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\ForeignCurrencyAccountPolicy;
use MyInvoice\Service\Accounting\JournalLineAmount;
use MyInvoice\Service\Accounting\JournalLineComparison;
use MyInvoice\Service\Invoice\IssuedCzkAmounts;
use MyInvoice\Support\Sql\AdvanceDrawSql;
use MyInvoice\Support\Sql\IssuedSettledExpr;
use MyInvoice\Support\Sql\LinkedManualSettlementSql;
use MyInvoice\Support\Sql\NothingToPostSql;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use MyInvoice\Support\Sql\StockTransitSql;
use PDO;

/**
 * Repository pro uzávěrku období (Epic F4) — SQL podklady závěrkových zápisů
 * (R8/R9/R10), CRUD kroků průvodce (accounting_closing_steps) a hard delete
 * závěrkových zápisů při revertu (R12).
 *
 * Okna zůstatků (R9): výsledkové účty za období (BETWEEN starts_on AND ends_on),
 * rozvahové od posledního účetního otevření k ends_on (bez otevření kumulativně)
 * — vždy s vyloučením VLASTNÍHO closing zápisu období
 * (idempotentní re-run). Všechny dotazy jsou tenant-scoped přes supplier_id.
 */
final class ClosingRepository
{
    public const FRAMEWORK_CONVERSION_CURRENT_READ_VERSION = 1;
    /**
     * Haléřová tolerance nerozpuštěného dohadu (ČÚS 019). Odhad se od doručené faktury
     * o pár haléřů liší běžně a rozdíl se doúčtuje do nákladu — hlásit ho jako
     * „nerozpuštěný dohad" by kontrolu utopilo v šumu.
     */
    private const ESTIMATE_TOLERANCE = 0.50;

    /**
     * Vypne pro jeden dotaz rozklad agregačního CTE na LATERAL DERIVED (optimalizace
     * `split_materialized`). U K3 salda ho MariaDB volí pro CTE úhrad napojené přes
     * LEFT JOIN na doklad a pak VNOŘENÉ CTE (`alloc`) materializuje znovu za každý
     * řádek dokladu: nad 8 tisíci přijatých faktur 130 mil. přečtených řádků a 31 s na
     * produkci. S jedinou materializací CTE je výsledek shodný a dotaz trvá 0,4 s.
     * Jen pro dotaz, ne pro spojení: jinde (saldo, výkazy) rozklad naopak pomáhá.
     */
    private const NO_LATERAL_SPLIT = "SET STATEMENT optimizer_switch='split_materialized=off' FOR ";

    /** Zápisy bankovního pohybu, které snižují závazek: přímá platba a vypořádání platby kartou přes mezičlen. */
    private const BANK_PAYABLE_SOURCES = "'bank', '" . CardSettlementService::SOURCE_SETTLEMENT . "'";

    /** @var list<array{pairing_id:int, entry_id:int, line_no:int}> okruhy uvolněné nahrazením zápisů od posledního {@see takeReleasedPairings()} */
    private array $releasedPairings = [];

    public function __construct(private readonly Connection $db) {}

    /**
     * Položky okruhů párování, které uvolnily smazané zápisy uzávěrky od posledního volání,
     * a vynulování počítadla. Volá ho {@see \MyInvoice\Service\Accounting\Closing\ClosingService}
     * kolem každé akce kroku, aby počet uvolněných párování ukázal v odpovědi.
     *
     * @return list<array{pairing_id:int, entry_id:int, line_no:int}>
     */
    public function takeReleasedPairings(): array
    {
        $released = $this->releasedPairings;
        $this->releasedPairings = [];
        return $released;
    }

    public function resultDecisionPeriods(int $supplierId, bool $forUpdate = false): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM accounting_periods WHERE supplier_id = ? ORDER BY starts_on, id' . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function pendingResultLines(int $supplierId, int $targetPeriodId, string $asOf, string $accountPrefix, ?int $sourcePeriodId, bool $forUpdate = false): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT l.id, l.side, l.signed_amount, l.cost_center, l.project_id, a.account_code
            FROM journal_entries e JOIN journal_entry_lines l ON l.entry_id=e.id AND l.supplier_id=e.supplier_id
            JOIN chart_of_accounts a ON a.id=l.account_id AND a.supplier_id=l.supplier_id
            WHERE e.supplier_id=? AND e.period_id=? AND e.entry_date<=? AND e.posted_at IS NOT NULL
            AND a.account_code LIKE CONCAT(?, '%')
            " . ($sourcePeriodId === null ? '' : "AND NOT(e.source_type='profit_distribution' AND e.source_id <=> ? AND e.reversed_by IS NULL)") . "
            ORDER BY e.id,l.id" . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId,$targetPeriodId,$asOf,$accountPrefix,...($sourcePeriodId === null ? [] : [$sourcePeriodId])]);
        $lines = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $ids = array_column($lines, 'id');
        $assignments = new DimensionAssignmentRepository($this->db);
        $dimensions = $assignments->lineDimensions($supplierId, $ids, $forUpdate);
        $splits = $assignments->lineSplits($supplierId, $ids, $forUpdate);
        foreach ($lines as &$line) {
            $line['dimensions'] = $dimensions[(int) $line['id']] ?? [];
            $line['dimension_splits'] = $splits[(int) $line['id']] ?? [];
        }
        unset($line);
        return $lines;
    }

    public function resultDecisionOpeningStep(int $supplierId, int $periodId, bool $forUpdate = false): ?array
    {
        $stmt = $this->db->pdo()->prepare("SELECT * FROM accounting_closing_steps WHERE supplier_id=? AND period_id=? AND step_key='open_next'" . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId,$periodId]);
        $step = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($step === false) return null;
        $step['payload'] = json_decode((string) ($step['payload'] ?? '{}'), true, flags: JSON_THROW_ON_ERROR);
        return $step;
    }

    public function resultDecisionDimensionLabels(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT v.id, CONCAT(t.name, \': \', v.name) AS label FROM dimension_values v
            JOIN dimension_types t ON t.id=v.type_id AND t.supplier_id=v.supplier_id WHERE v.supplier_id=? ORDER BY v.id');
        $stmt->execute([$supplierId]);
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function adjacentPeriodForUpdate(int $supplierId, string $boundary, bool $previous): ?array
    {
        $predicate = $previous ? 'ends_on < ? ORDER BY ends_on DESC' : 'starts_on = DATE_ADD(?, INTERVAL 1 DAY)';
        $stmt = $this->db->pdo()->prepare('SELECT id, supplier_id, fiscal_year, starts_on, ends_on, status, row_version
            FROM accounting_periods WHERE supplier_id = ? AND ' . $predicate . ' LIMIT 1 FOR UPDATE');
        $stmt->execute([$supplierId, $boundary]);
        $period = $stmt->fetch(PDO::FETCH_ASSOC);
        return $period === false ? null : $period;
    }

    /**
     * Aktuální návazné zápisy po period-first zámku volajícího (včetně staršího RR snapshotu).
     * Existuje na některý z $accountCodes zaúčtovaný zápis mimo profit_distribution
     * s pozdějším datem, nebo při zadaném ID i pozdější zápis stejného dne. Prefix-match
     * jako {@see ClosingRepository::accountBalance}, aby chytil i analytiky.
     * Vynechá jen celý aktuálně ověřený storno pár uvnitř téhož období a časového okna.
     *
     * @param list<string> $accountCodes
     */
    public function hasFollowUpPostingsForUpdate(int $supplierId, array $accountCodes, string $afterDate, ?int $afterEntryId = null): bool
    {
        if ($accountCodes === []) {
            return false;
        }
        $conditions = [];
        $params = [$supplierId];
        foreach ($accountCodes as $code) {
            $conditions[] = '(a.account_code LIKE CONCAT(?, \'%\') OR COALESCE(p.account_code, a.account_code) LIKE CONCAT(?, \'%\'))';
            $params[] = $code;
            $params[] = $code;
        }
        $params[] = $afterDate;
        if ($afterEntryId !== null) array_push($params, $afterDate, $afterEntryId);
        $stmt = $this->db->pdo()->prepare(
            'SELECT e.id, e.reversed_by
               FROM journal_entry_lines l
               JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
               JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
               LEFT JOIN chart_of_accounts p ON p.id = a.parent_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL
                AND e.source_type <> \'profit_distribution\'
                AND (' . implode(' OR ', $conditions) . ')
                AND (e.entry_date > ?' . ($afterEntryId !== null ? ' OR (e.entry_date = ? AND e.id > ?)' : '') . ')
              ORDER BY e.id, l.id FOR UPDATE'
        );
        $stmt->execute($params);
        $candidates = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $candidates[(int) $row['id']] = $row['reversed_by'];
        foreach ($candidates as $id => $reversalId) {
            if (!array_key_exists($id, $candidates)) continue;
            $reversalId = (int) $reversalId;
            if ($reversalId <= $id || !array_key_exists($reversalId, $candidates)
                || !$this->exactFollowUpReversalForUpdate($supplierId, $id, $reversalId)) return true;
            unset($candidates[$id], $candidates[$reversalId]);
        }
        return false;
    }

    private function exactFollowUpReversalForUpdate(int $supplierId, int $originalId, int $reversalId): bool
    {
        $journal = new JournalEntryRepository($this->db, new \MyInvoice\Service\ActivityLogger($this->db));
        $original = $journal->findForUpdate($originalId, $supplierId);
        $reversal = $journal->findForUpdate($reversalId, $supplierId);
        if ($original === null || $reversal === null || $original['posted_at'] === null || $reversal['posted_at'] === null
            || (int) $original['reversed_by'] !== $reversalId || $reversal['reversed_by'] !== null
            || $reversal['source_id'] !== null || $original['source_type'] !== $reversal['source_type']
            || $original['period_id'] !== $reversal['period_id'] || $original['lines'] === []) return false;
        $links = $this->db->pdo()->prepare('SELECT id FROM journal_entries WHERE supplier_id = ? AND reversed_by = ? ORDER BY id FOR UPDATE');
        $links->execute([$supplierId, $reversalId]);
        if (array_map('intval', $links->fetchAll(PDO::FETCH_COLUMN)) !== [$originalId]) return false;
        $period = (new AccountingPeriodRepository($this->db))->findForUpdate((int) $original['period_id'], $supplierId);
        if ($period === null || $original['entry_date'] < $period['starts_on'] || $original['entry_date'] > $period['ends_on']
            || $reversal['entry_date'] < $period['starts_on'] || $reversal['entry_date'] > $period['ends_on']) return false;
        $assignments = new DimensionAssignmentRepository($this->db);
        foreach ([$originalId => &$original, $reversalId => &$reversal] as $entryId => &$entry) {
            $dimensions = $assignments->entryLineDimensions($supplierId, $entryId, true);
            $splits = $assignments->entryLineSplits($supplierId, $entryId, true);
            foreach ($entry['lines'] as &$line) {
                $line['dimensions'] = $dimensions[$line['id']] ?? [];
                $line['dimension_splits'] = $splits[$line['id']] ?? [];
            }
            unset($line);
        }
        unset($entry);
        return JournalLineComparison::sameLines(array_map(JournalLineAmount::reversal(...), $original['lines']), $reversal['lines']);
    }

    public function provisionSourceId(int $supplierId, int $periodId, int $invoiceId, bool $currentRead = false): int
    {
        $pdo = $this->db->pdo();
        if ($currentRead && !$pdo->inTransaction()) throw new \LogicException('Current provision mapping requires a transaction.');
        $lock = $currentRead ? ' FOR UPDATE' : '';
        $mapped = $pdo->prepare('SELECT id FROM accounting_receivable_provisions WHERE supplier_id = ? AND period_id = ? AND invoice_id = ?' . $lock);
        $mapped->execute([$supplierId, $periodId, $invoiceId]);
        $mappedId = $mapped->fetchColumn();
        if ($mappedId !== false) {
            return ClosingSourceId::PROVISION_BASE + (int) $mappedId;
        }
        $legacy = $pdo->prepare("SELECT period_id FROM journal_entries WHERE supplier_id = ? AND source_type = 'provision' AND source_id = ? LIMIT 1" . $lock);
        $legacy->execute([$supplierId, $invoiceId]);
        $legacyPeriod = $legacy->fetchColumn();
        if ($legacyPeriod === false || (int) $legacyPeriod === $periodId) {
            return $invoiceId;
        }
        $pdo->prepare('INSERT INTO accounting_receivable_provisions (supplier_id, period_id, invoice_id) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE id = id')
            ->execute([$supplierId, $periodId, $invoiceId]);
        $stmt = $pdo->prepare('SELECT id FROM accounting_receivable_provisions WHERE supplier_id = ? AND period_id = ? AND invoice_id = ?' . $lock);
        $stmt->execute([$supplierId, $periodId, $invoiceId]);
        return ClosingSourceId::PROVISION_BASE + (int) $stmt->fetchColumn();
    }

    public function provisionOpeningState(int $supplierId, string $startsOn, string $endsOn, bool $currentRead = false): array
    {
        if ($currentRead && !$this->db->pdo()->inTransaction()) throw new \LogicException('Current provision balances require a transaction.');
        $lock = $currentRead ? ' FOR UPDATE' : '';
        $origin = \MyInvoice\Service\Tax\Return\JournalTaxOrigin::provisionsBeforeCte($supplierId, $currentRead);
        $stmt = $this->db->pdo()->prepare(
            "WITH RECURSIVE {$origin}
             SELECT COALESCE(pr.invoice_id, tax_origin.source_id) AS invoice_id,
                    SUM(CASE WHEN a.account_code LIKE '558%' OR parent.account_code LIKE '558%' THEN IF(l.side = 'debit', l.signed_amount, -l.signed_amount) ELSE 0 END) AS legal_amount,
                    SUM(CASE WHEN a.account_code LIKE '559%' OR parent.account_code LIKE '559%' THEN IF(l.side = 'debit', l.signed_amount, -l.signed_amount) ELSE 0 END) AS acct_amount
               FROM journal_entries e
               JOIN tax_journal_origins tax_origin ON tax_origin.id = e.id
               JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
               JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = e.supplier_id
               LEFT JOIN chart_of_accounts parent ON parent.id = a.parent_id AND parent.supplier_id = a.supplier_id
               LEFT JOIN accounting_receivable_provisions pr
                      ON pr.id = CASE WHEN tax_origin.source_id >= ? THEN tax_origin.source_id - ? ELSE NULL END
                     AND pr.supplier_id = e.supplier_id
              WHERE e.supplier_id = ? AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                AND tax_origin.source_type = 'provision' AND tax_origin.source_id IS NOT NULL
              GROUP BY COALESCE(pr.invoice_id, tax_origin.source_id){$lock}"
        );
        $stmt->execute([$startsOn, ClosingSourceId::PROVISION_BASE, ClosingSourceId::PROVISION_BASE, $supplierId, $endsOn]);
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(int) $row['invoice_id']] = [
                'invoice_id' => (int) $row['invoice_id'],
                'legal_amount' => round((float) $row['legal_amount'], 2),
                'acct_amount' => round((float) $row['acct_amount'], 2),
            ];
        }
        $sections = $this->db->pdo()->prepare(
            "SELECT s.payload FROM accounting_closing_steps s
               JOIN accounting_periods p ON p.id = s.period_id AND p.supplier_id = s.supplier_id
              WHERE s.supplier_id = ? AND s.step_key = 'provisions' AND p.ends_on < ? ORDER BY p.ends_on{$lock}"
        );
        $sections->execute([$supplierId, $startsOn]);
        foreach ($sections->fetchAll(PDO::FETCH_COLUMN) as $raw) {
            foreach ((json_decode((string) $raw, true)['entries'] ?? []) as $entry) {
                $id = (int) ($entry['invoice_id'] ?? 0);
                if (isset($result[$id])) {
                    $result[$id]['legal_section'] = $entry['legal_section'] ?? null;
                }
            }
        }
        return $result;
    }

    /**
     * Zůstatky výsledkových účtů za období (R9), per účet vč. analytik,
     * jen nenulové. `bal` je signed netto (MD kladně).
     *
     * Vylučuje se JEN close_books zápis samotný (source_id = period_id) —
     * idempotence re-runu. Zápisy kroku „Zásoby" (source_type 'closing' se
     * slotovaným source_id, SKLAD §3.4) se do zůstatků POČÍTAJÍ — jejich efekt
     * (112/132 v rozvaze, snížení 501/504) musí projít do closing zápisu.
     * `<=>` = NULL-safe rovnost (storno má source_id NULL → nesmí vypadnout).
     *
     * @return list<array{account_id:int, account_code:string, name:string, bal:float}>
     */
    public function plBalances(int $supplierId, int $periodId, string $startsOn, string $endsOn, bool $currentRead = false, array $excludeEntryIds = []): array
    {
        if ($currentRead && !$this->db->pdo()->inTransaction()) throw new \LogicException('Current native balances require caller locks.');
        $exclude = self::excludeEntriesSql($excludeEntryIds);
        $stmt = $this->db->pdo()->prepare(
            "SELECT l.account_id, a.account_code, a.name,
                    SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS bal
               FROM journal_entry_lines l
               JOIN journal_entries e   ON e.id = l.entry_id
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL
                AND e.entry_date BETWEEN ? AND ?
                AND a.account_type IN ('revenue','expense')
                AND NOT (e.source_type = 'closing' AND e.period_id = ? AND e.source_id <=> ?)
                {$exclude}
              GROUP BY l.account_id, a.account_code, a.name
             HAVING bal <> 0
              ORDER BY a.account_code" . ($currentRead ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId, $startsOn, $endsOn, $periodId, $periodId, ...$excludeEntryIds]);
        return array_map(self::castBalance(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Zůstatky rozvahových účtů k ends_on (R9) od kotvy shodné s účetními sestavami,
     * po účtech, dimenzích a měně, bez vlastního close_books zápisu období
     * (source_id = period_id; slotované stock zápisy §3.4 se počítají —
     * viz plBalances).
     *
     * Cizí měna se nese stejně jako u rámce 504 ({@see \MyInvoice\Service\Accounting\Closing\ClosingCurrency504Builder}):
     * buňka účtu se rozdělí po měnách, korunové řádky (bez měny) zůstávají korunovým
     * zůstatkem a každá cizí měna má vlastní zůstatek s `currency_code` a `amount_foreign`.
     * Uzavírací i otevírací zápis tak nesou cizoměnový zůstatek dál a přecenění dalšího
     * roku ho najde v počátečním stavu. Cizoměnová část, kterou přenést nejde, se vrátí
     * do korunového zůstatku buňky (dosavadní chování): řádek bez cizí částky, cizí
     * zůstatek s opačným znaménkem než korunový nebo nulový korunový, převodové účty
     * skupiny 26 ({@see TRANSFER_ACCOUNT_GROUP}) a účet, jehož
     * počáteční stav vznikl bez měny ({@see foreignOpeningGaps()}).
     *
     * @return list<array{account_id:int, account_code:string, name:string, bal:float, currency_code?:string, amount_foreign?:float, fx_rate?:null}>
     */
    public function bsBalances(int $supplierId, int $periodId, string $endsOn, bool $currentRead = false, array $excludeEntryIds = []): array
    {
        $anchor = (new LedgerReportRepository($this->db))->openingAnchor($supplierId, $endsOn, $currentRead);
        $where = "e.entry_date <= ? AND a.account_type IN ('asset','liability','equity')
                  AND NOT (e.source_type = 'closing' AND e.period_id = ? AND e.source_id <=> ?) "
                  . self::excludeEntriesSql($excludeEntryIds);
        $params = [$endsOn, $periodId, $periodId, ...$excludeEntryIds];
        if ($anchor !== null) {
            $where .= ' AND e.entry_date >= ?';
            $params[] = $anchor;
        }
        return $this->balancesWithDimensions(
            $supplierId,
            $where,
            $params,
            $currentRead,
            $anchor === null ? [] : $this->foreignOpeningGaps($supplierId, $anchor, $endsOn, $currentRead),
        );
    }

    /**
     * Účty, jejichž počáteční stav ke kotvě vznikl bez cizí měny, ač účet cizoměnové řádky
     * před kotvou má: otevírací zápis má na účtu jen korunové řádky. Typicky rok otevřený
     * před tím, než uzávěrka uměla nést měnu. Cizoměnový zůstatek od kotvy by u nich
     * zachytil jen pohyby od kotvy, ne celý zůstatek, proto se jim měna nepřenáší
     * ({@see bsBalances()}) a návrh přecenění je počítá z celého deníku ({@see bankProposals()}).
     *
     * @return array<int,true> account_id => true
     */
    public function foreignOpeningGaps(int $supplierId, string $anchor, string $asOf, bool $currentRead = false): array
    {
        $lock = $currentRead ? ' FOR UPDATE' : '';
        $foreign = "l.currency_code IS NOT NULL AND l.currency_code <> 'CZK'";
        $opening = $this->db->pdo()->prepare(
            "SELECT l.account_id
               FROM journal_entry_lines l
               JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
              WHERE l.supplier_id = ? AND e.source_type = 'opening' AND e.posted_at IS NOT NULL
                AND e.entry_date >= ? AND e.entry_date <= ?
              GROUP BY l.account_id
             HAVING SUM({$foreign}) = 0{$lock}"
        );
        $opening->execute([$supplierId, $anchor, $asOf]);
        $candidates = array_map('intval', $opening->fetchAll(PDO::FETCH_COLUMN));
        if ($candidates === []) {
            return [];
        }
        $before = $this->db->pdo()->prepare(
            "SELECT DISTINCT l.account_id
               FROM journal_entry_lines l
               JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL AND e.entry_date < ? AND {$foreign}
                AND l.account_id IN (" . implode(',', array_fill(0, count($candidates), '?')) . "){$lock}"
        );
        $before->execute([$supplierId, $anchor, ...$candidates]);
        return array_fill_keys(array_map('intval', $before->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /** @param list<int> $entryIds */
    private static function excludeEntriesSql(array $entryIds): string
    {
        return $entryIds === [] ? '' : 'AND e.id NOT IN (' . implode(',', array_fill(0, count($entryIds), '?')) . ')';
    }

    /**
     * Uzávěrka převzatá z původního systému (převod z POHODY apod.): zaúčtované zápisy
     * `closing` období bez source_id, které nejsou stornem jiného zápisu a samy stornované
     * nejsou. Průvodce je do zůstatků počítá záměrně (jinak by rok uzavřel podruhé), ale
     * skutečný výsledek hospodaření a očekávané počáteční stavy dalšího roku se počítají
     * bez nich ({@see \MyInvoice\Service\Accounting\Closing\ClosingService::takenOverClosingEntryIds()}).
     *
     * @return list<int>
     */
    public function takenOverClosingEntryIds(int $supplierId, int $periodId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT e.id FROM journal_entries e
              WHERE e.supplier_id = ? AND e.period_id = ? AND e.source_type = 'closing'
                AND e.source_id IS NULL AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                AND NOT EXISTS (SELECT 1 FROM journal_entries o
                                 WHERE o.supplier_id = e.supplier_id AND o.reversed_by = e.id)
              ORDER BY e.id"
        );
        $stmt->execute([$supplierId, $periodId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Netto zůstatek účtu (prefix kódu, MD kladně) ze zápisů dat období bez vybraných zápisů.
     * U převzaté uzávěrky jde o haléřový zbytek na počátečním účtu rozvažném, který původní
     * systém přenáší z roku do roku.
     *
     * @param list<int> $excludeEntryIds
     */
    public function periodBalanceExcluding(int $supplierId, string $accountCode, string $from, string $to, array $excludeEntryIds): float
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END), 0)
               FROM journal_entry_lines l
               JOIN journal_entries e   ON e.id = l.entry_id
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL
                AND e.entry_date BETWEEN ? AND ?
                AND a.account_code LIKE CONCAT(?, '%') " . self::excludeEntriesSql($excludeEntryIds)
        );
        $stmt->execute([$supplierId, $from, $to, $accountCode, ...$excludeEntryIds]);
        return round((float) $stmt->fetchColumn(), 2);
    }

    public function plBalancesWithDimensions(int $supplierId, int $periodId, string $startsOn, string $endsOn): array
    {
        return $this->balancesWithDimensions(
            $supplierId,
            "e.entry_date BETWEEN ? AND ? AND a.account_type IN ('revenue','expense')
             AND NOT (e.source_type = 'closing' AND e.period_id = ? AND e.source_id <=> ?)",
            [$startsOn, $endsOn, $periodId, $periodId],
        );
    }

    public function openingBalancesWithDimensionsInPeriod(int $supplierId, int $periodId): array
    {
        return $this->balancesWithDimensions(
            $supplierId,
            "e.period_id = ? AND e.source_type = 'opening'",
            [$periodId],
        );
    }

    /**
     * @param array<int,true>|null $currencyBlocked null = zůstatky bez měny; pole = rozdělit
     *     buňky po měnách ({@see bsBalances()}), u vyjmenovaných účtů měnu nenést
     */
    private function balancesWithDimensions(int $supplierId, string $where, array $params, bool $currentRead = false, ?array $currencyBlocked = null): array
    {
        if ($currentRead && !$this->db->pdo()->inTransaction()) throw new \LogicException('Current native balances require caller locks.');
        $withCurrency = $currencyBlocked !== null;
        $currencySelect = $withCurrency
            ? ", CASE WHEN l.currency_code IS NULL OR l.currency_code = 'CZK' THEN NULL ELSE l.currency_code END AS fx_currency,
                    SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount_foreign ELSE -l.signed_amount_foreign END) AS fx_bal,
                    SUM(CASE WHEN l.amount_foreign IS NULL THEN 1 ELSE 0 END) AS fx_missing"
            : '';
        $stmt = $this->db->pdo()->prepare(
            "SELECT l.account_id, a.account_code, a.name, l.cost_center, l.project_id,
                    d.dimensions, s.splits,
                    CASE WHEN s.splits IS NULL THEN 0 ELSE l.amount END AS split_amount,
                    SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS bal{$currencySelect}
               FROM journal_entry_lines l
               JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
               JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
               LEFT JOIN (
                   SELECT line_id,
                          JSON_ARRAYAGG(JSON_ARRAY(dimension_type_id, dimension_value_id)
                              ORDER BY dimension_type_id) AS dimensions
                     FROM journal_entry_line_dimensions WHERE supplier_id = ? GROUP BY line_id
               ) d ON d.line_id = l.id
               LEFT JOIN (
                   SELECT line_id,
                          JSON_ARRAYAGG(JSON_ARRAY(dimension_type_id, dimension_value_id, share)
                              ORDER BY dimension_type_id, dimension_value_id) AS splits
                     FROM journal_entry_line_dimension_splits WHERE supplier_id = ? GROUP BY line_id
               ) s ON s.line_id = l.id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL
                AND {$where}
              GROUP BY l.account_id, a.account_code, a.name, l.cost_center, l.project_id,
                       d.dimensions, s.splits, split_amount" . ($withCurrency ? ', fx_currency' : '') . "
             HAVING bal <> 0
              ORDER BY a.account_code, l.cost_center, l.project_id, d.dimensions, s.splits, split_amount" . ($withCurrency ? ', fx_currency' : '') . ($currentRead ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId, $supplierId, $supplierId, ...$params]);
        $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($withCurrency) {
            $records = self::mergeUncarriedCurrency($records, $currencyBlocked);
        }
        $balances = [];
        foreach ($records as $record) {
            $row = self::castBalance($record);
            foreach (json_decode((string) ($record['dimensions'] ?? '[]'), true, 512, JSON_THROW_ON_ERROR) as [$typeId, $valueId]) {
                $row['dimensions'][(int) $typeId] = (int) $valueId;
            }
            foreach (json_decode((string) ($record['splits'] ?? '[]'), true, 512, JSON_THROW_ON_ERROR) as [$typeId, $valueId, $share]) {
                $row['dimension_splits'][(int) $typeId][(int) $valueId] = (float) $share;
            }
            if ($record['cost_center'] !== null) {
                $row['cost_center'] = (string) $record['cost_center'];
            }
            if ($record['project_id'] !== null) {
                $row['project_id'] = (int) $record['project_id'];
            }
            $splitCents = (int) round((float) $record['split_amount'] * 100);
            $balanceCents = (int) round($row['bal'] * 100);
            $count = $splitCents > 0 ? intdiv(abs($balanceCents), $splitCents) : 1;
            if ($splitCents > 0) {
                $row['bal'] = ($balanceCents < 0 ? -$splitCents : $splitCents) / 100;
            }
            $foreignCents = ($record['fx_currency'] ?? null) === null ? null : abs((int) round((float) $record['fx_bal'] * 100));
            for ($i = 0; $i < $count; $i++) {
                if ($foreignCents !== null) {
                    // Rozpad na shodné díly (sdílené rozpouštění) dělí i cizí částku, zbytek haléřů jde prvním dílům.
                    $share = intdiv($foreignCents, $count) + ($i < $foreignCents % $count ? 1 : 0);
                    $row['currency_code'] = (string) $record['fx_currency'];
                    $row['amount_foreign'] = $share / 100;
                    $row['fx_rate'] = null;
                }
                $balances[] = $row;
            }
        }
        return $balances;
    }

    /**
     * Převodové účty skupiny 26 (261 peníze na cestě a analytiky): peníze přijdou v jedné
     * měně a odejdou v jiné (konverze). Cizí částka řádků se tam jen hromadí a zůstatek
     * v cizí měně nemá význam, proto se přenáší jen v korunách ({@see bsBalances()}).
     */
    private const TRANSFER_ACCOUNT_GROUP = '26';

    /**
     * Cizoměnové části buněk, které přenést nejde, sečte do korunové části téže buňky
     * ({@see bsBalances()}). Pořadí záznamů zůstává.
     *
     * @param list<array<string,mixed>> $records
     * @param array<int,true> $blocked
     * @return list<array<string,mixed>>
     */
    private static function mergeUncarriedCurrency(array $records, array $blocked): array
    {
        $merged = [];
        foreach ($records as $record) {
            $currency = $record['fx_currency'];
            if ($currency !== null) {
                $balCents = (int) round((float) $record['bal'] * 100);
                $fxCents = (int) round((float) $record['fx_bal'] * 100);
                if (isset($blocked[(int) $record['account_id']]) || (int) $record['fx_missing'] > 0
                    || ($fxCents !== 0 && ($fxCents < 0) !== ($balCents < 0))
                    || str_starts_with((string) $record['account_code'], self::TRANSFER_ACCOUNT_GROUP)) {
                    $currency = null;
                }
            }
            $key = json_encode([$record['account_id'], $record['cost_center'], $record['project_id'], $record['dimensions'],
                $record['splits'], $record['split_amount'], $currency], JSON_THROW_ON_ERROR);
            if (!isset($merged[$key])) {
                $merged[$key] = ['fx_currency' => $currency] + $record;
                $merged[$key]['bal'] = 0.0;
                $merged[$key]['fx_bal'] = $currency === null ? null : $record['fx_bal'];
            }
            $merged[$key]['bal'] = round((float) $merged[$key]['bal'] + (float) $record['bal'], 2);
        }
        return array_values(array_filter($merged, static fn (array $r): bool => (int) round((float) $r['bal'] * 100) !== 0));
    }

    /**
     * Σ netto výsledkových účtů PŘED starts_on — precheck R9: nenulová stará
     * neuzavřená historie by zfalšovala VH prvního closingu (error).
     */
    public function plBalanceBefore(int $supplierId, string $startsOn): float
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END), 0)
               FROM journal_entry_lines l
               JOIN journal_entries e   ON e.id = l.entry_id
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL
                AND e.entry_date < ?
                AND a.account_type IN ('revenue','expense')"
        );
        $stmt->execute([$supplierId, $startsOn]);
        return round((float) $stmt->fetchColumn(), 2);
    }

    /**
     * ČÚS 019 — dohadné položky (388 aktivní / 389 pasivní) PŘENESENÉ z minulého období,
     * které se v tomhle období nerozpustily.
     *
     * Dohad je odhad nákladu/výnosu, u kterého k rozvahovému dni chybí doklad. Jakmile
     * doklad v N+1 dorazí, dohad se musí rozpustit (389: MD 389 / D 321) — jinak knihy
     * nesou náklad DVAKRÁT: jednou v dohadu z minulého roku a podruhé v doručené faktuře.
     * Rozpuštění je dnes čistě ruční úkon a nic ho nehlídalo; `estimates_balances` je
     * `info` s `ok => true`, takže zůstatek projde tiše.
     *
     * Počítá se z POČÁTEČNÍHO zůstatku, ne koncového: dohad zaúčtovaný na konci TOHOTO
     * období má na účtu zůstat, ten z minulého ne. Rozpuštěním je pohyb na opačné straně,
     * než na které dohad sedí (389 pasivní → MD, 388 aktivní → D).
     *
     * Počáteční zůstatek se bere K PRVNÍMU DNI období, ne ke dni předchozímu: otevírací
     * zápis má `entry_date = starts_on` (OpeningBalanceService), takže měření „den před"
     * by u firmy, která zůstatky přenáší otevíracím zápisem, vracelo nulu a kontrola by
     * nikdy nesepnula. Rozpuštění se proto počítá až OD DALŠÍHO DNE — jinak by se pohyb
     * z prvního dne odečetl dvakrát (jednou v zůstatku, jednou v rozpuštění).
     *
     * Tolerance {@see self::ESTIMATE_TOLERANCE} kryje haléřové rozdíly mezi odhadem
     * a skutečnou fakturou; ty se doúčtovávají do nákladu, ne že by dohad zbyl.
     *
     * @return list<array{account_code:string, opening:float, released:float, unreleased:float}>
     */
    public function unreleasedEstimates(int $supplierId, string $rangeFrom, string $rangeTo): array
    {
        $dayAfter = (new \DateTimeImmutable($rangeFrom))->modify('+1 day')->format('Y-m-d');

        $out = [];
        foreach (['388' => 'debit', '389' => 'credit'] as $code => $side) {
            $opening = $this->accountBalance($supplierId, (string) $code, $rangeFrom);
            // 389 má kreditní (záporný) zůstatek, 388 debetní — obojí na absolutní hodnotu.
            $carried = $side === 'credit' ? -$opening : $opening;
            if ($carried <= self::ESTIMATE_TOLERANCE) {
                continue; // z minulého období nic nepřešlo (nebo účet stojí na opačné straně)
            }

            $released = $this->accountMovement(
                $supplierId,
                (string) $code,
                $dayAfter,
                $rangeTo,
                $side === 'credit' ? 'debit' : 'credit',
            );
            $unreleased = round($carried - $released, 2);
            if ($unreleased <= self::ESTIMATE_TOLERANCE) {
                continue;
            }

            $out[] = [
                'account_code' => (string) $code,
                'opening'      => round($carried, 2),
                'released'     => round($released, 2),
                'unreleased'   => $unreleased,
            ];
        }

        return $out;
    }

    /** Součet pohybů účtu (dle prefixu kódu) na dané straně v období. Vždy kladný. */
    private function accountMovement(int $supplierId, string $accountCode, string $from, string $to, string $side): float
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM(l.signed_amount), 0)
               FROM journal_entry_lines l
               JOIN journal_entries e   ON e.id = l.entry_id
               JOIN chart_of_accounts a ON a.id = l.account_id
               LEFT JOIN chart_of_accounts p ON p.id = a.parent_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL
                AND e.entry_date BETWEEN ? AND ?
                AND l.side = ?
                AND (a.account_code LIKE CONCAT(?, '%')
                     OR COALESCE(p.account_code, a.account_code) LIKE CONCAT(?, '%'))"
        );
        $stmt->execute([$supplierId, $from, $to, $side, $accountCode, $accountCode]);

        return round((float) $stmt->fetchColumn(), 2);
    }

    /**
     * Netto zůstatek účtu dle KÓDU k datu — prefix match na analytiky (vzor F2
     * netTurnoverForCodes: chytí analytiku dle prefixu kódu i dle kódu syntetiky
     * po roll-upu). Pro precheck (261, 431, 395, 041, 042) a Kč zůstatky
     * bank/pokladen ve FX kroku. Signed (MD kladně).
     */
    public function accountBalance(int $supplierId, string $accountCode, string $asOf, ?string $excludeSourceType = null, ?int $excludeSourceId = null): float
    {
        // excludeSource*: idempotence FX slotu 2 — zůstatek banky/pokladny se
        // počítá BEZ vlastního přeceňovacího zápisu, jinak by re-run kroku viděl
        // diff 0 a zákonné přecenění smazal (§24/6 ZoÚ).
        $exclude = $excludeSourceType !== null
            ? 'AND NOT (e.source_type = ? AND e.source_id = ?)'
            : '';
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END), 0)
               FROM journal_entry_lines l
               JOIN journal_entries e   ON e.id = l.entry_id
               JOIN chart_of_accounts a ON a.id = l.account_id
               LEFT JOIN chart_of_accounts p ON p.id = a.parent_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL
                AND e.entry_date <= ?
                {$exclude}
                AND (a.account_code LIKE CONCAT(?, '%')
                     OR COALESCE(p.account_code, a.account_code) LIKE CONCAT(?, '%'))"
        );
        $params = [$supplierId, $asOf];
        if ($excludeSourceType !== null) {
            $params[] = $excludeSourceType;
            $params[] = $excludeSourceId;
        }
        $params[] = $accountCode;
        $params[] = $accountCode;
        $stmt->execute($params);
        return round((float) $stmt->fetchColumn(), 2);
    }

    /**
     * Netto obrat účtu (prefix kódu, MD kladně) mezi daty BEZ zápisů uzavření knih
     * ({@see ClosingSourceId::closeBooksSql()}, včetně uzávěrky převzaté z jiného programu).
     * Podklad kontroly zaúčtované daně z příjmů: uzavření knih převádí 591 na 710, takže
     * by obrat roku po uzávěrce vyšel nulový.
     */
    public function turnoverWithoutCloseBooks(int $supplierId, string $accountCode, string $from, string $to, ?string $excludeSourceType = null, ?int $excludeSourceId = null): float
    {
        // excludeSource*: obrat bez vlastního zápisu kroku (např. předpis daně průvodcem),
        // tedy jen to, co do roku zaúčtovalo něco jiného.
        $exclude = $excludeSourceType !== null ? ' AND NOT (e.source_type = ? AND e.source_id <=> ?)' : '';
        return $this->periodTurnover($supplierId, $accountCode, $from, $to, 'NOT (' . ClosingSourceId::closeBooksSql('e') . ')' . $exclude,
            $excludeSourceType !== null ? [$excludeSourceType, $excludeSourceId] : []);
    }

    /**
     * Odklad nákladu na účet časového rozlišení zaúčtovaný v rozsahu zápisy mimo kroky
     * uzávěrky (ruční interní doklad, deník převzatý z jiného programu): zápis s čistým MD
     * na účtu odkladu a čistým D na nákladovém účtu (prefixy kódů). Částka zápisu je menší
     * z obou pohybů. Zápis, který odklad rozpouští (MD náklad / D odklad), se nepočítá,
     * stejně jako stornovaný zápis a storno samo.
     *
     * @param list<string> $excludeSourceTypes zápisy kroků uzávěrky a otevření roku
     * @return list<array{entry_id:int, document_no:?string, entry_date:string, amount:float}>
     */
    public function deferralsByOtherEntries(int $supplierId, string $deferPrefix, string $expensePrefix, string $from, string $to, array $excludeSourceTypes): array
    {
        $types = $excludeSourceTypes === [] ? '' : ' AND e.source_type NOT IN (' . implode(',', array_fill(0, count($excludeSourceTypes), '?')) . ')';
        // Kandidáti jdou od řádků účtu odkladu (381 bývá řídký), ne od všech zápisů roku.
        $stmt = $this->db->pdo()->prepare(
            "WITH candidates AS (
                SELECT DISTINCT l.entry_id
                  FROM chart_of_accounts a
                  JOIN journal_entry_lines l ON l.supplier_id = a.supplier_id AND l.account_id = a.id
                  JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
                 WHERE a.supplier_id = ? AND a.account_code LIKE CONCAT(?, '%')
                   AND e.posted_at IS NOT NULL AND e.entry_date BETWEEN ? AND ?{$types}
                   AND e.reversed_by IS NULL
                   AND NOT EXISTS (SELECT 1 FROM journal_entries o WHERE o.supplier_id = e.supplier_id AND o.reversed_by = e.id)
             )
             SELECT e.id, e.document_no, e.entry_date,
                    SUM(CASE WHEN a.account_code LIKE CONCAT(?, '%')
                             THEN CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END ELSE 0 END) AS defer_net,
                    SUM(CASE WHEN a.account_code LIKE CONCAT(?, '%')
                             THEN CASE WHEN l.side = 'credit' THEN l.signed_amount ELSE -l.signed_amount END ELSE 0 END) AS expense_net
               FROM candidates c
               JOIN journal_entries e ON e.id = c.entry_id AND e.supplier_id = ?
               JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
               JOIN chart_of_accounts a ON a.id = l.account_id
              GROUP BY e.id, e.document_no, e.entry_date
             HAVING defer_net > 0.005 AND expense_net > 0.005
              ORDER BY e.entry_date, e.id"
        );
        $stmt->execute([$supplierId, $deferPrefix, $from, $to, ...$excludeSourceTypes, $deferPrefix, $expensePrefix, $supplierId]);
        return array_map(static fn (array $r): array => [
            'entry_id' => (int) $r['id'],
            'document_no' => $r['document_no'] !== null ? (string) $r['document_no'] : null,
            'entry_date' => (string) $r['entry_date'],
            'amount' => round(min((float) $r['defer_net'], (float) $r['expense_net']), 2),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Netto obrat účtu (prefix kódu, MD kladně) mezi daty JEN ze zápisů uzavření knih
     * (včetně uzávěrky převzaté z jiného programu). Zůstatek účtu před uzávěrkou roku je
     * zůstatek k rozvahovému dni bez tohoto obratu.
     */
    public function closeBooksTurnover(int $supplierId, string $accountCode, string $from, string $to): float
    {
        return $this->periodTurnover($supplierId, $accountCode, $from, $to, ClosingSourceId::closeBooksSql('e'));
    }

    /** @param list<mixed> $params parametry podmínky $where */
    /**
     * Zápisy, které v rozsahu tvoří obrat účtu mimo uzavření knih a mimo daný zdroj
     * ({@see turnoverWithoutCloseBooks}), po zápisech: aby účetní viděla, co na účtu leží
     * (např. doúčtování daně minulých let na 591 vedle předpisu daně roku).
     *
     * @return list<array{entry_id:int, document_no:?string, entry_date:string, description:?string, amount:float}>
     */
    public function entriesWithoutCloseBooks(int $supplierId, string $accountCode, string $from, string $to, string $excludeSourceType, ?int $excludeSourceId, int $limit = 20): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT e.id, e.document_no, e.entry_date, e.description,
                    ROUND(SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END), 2) AS amount
               FROM journal_entry_lines l
               JOIN journal_entries e   ON e.id = l.entry_id
               JOIN chart_of_accounts a ON a.id = l.account_id
               LEFT JOIN chart_of_accounts p ON p.id = a.parent_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL
                AND e.entry_date BETWEEN ? AND ?
                AND NOT (" . ClosingSourceId::closeBooksSql('e') . ")
                AND NOT (e.source_type = ? AND e.source_id <=> ?)
                AND (a.account_code LIKE CONCAT(?, '%')
                     OR COALESCE(p.account_code, a.account_code) LIKE CONCAT(?, '%'))
              GROUP BY e.id, e.document_no, e.entry_date, e.description
             HAVING ABS(amount) >= 0.005
              ORDER BY e.entry_date, e.id
              LIMIT " . max(1, $limit)
        );
        $stmt->execute([$supplierId, $from, $to, $excludeSourceType, $excludeSourceId, $accountCode, $accountCode]);
        return array_map(static fn (array $r): array => [
            'entry_id' => (int) $r['id'],
            'document_no' => $r['document_no'] !== null ? (string) $r['document_no'] : null,
            'entry_date' => (string) $r['entry_date'],
            'description' => $r['description'] !== null ? (string) $r['description'] : null,
            'amount' => (float) $r['amount'],
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    private function periodTurnover(int $supplierId, string $accountCode, string $from, string $to, string $where, array $params = []): float
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END), 0)
               FROM journal_entry_lines l
               JOIN journal_entries e   ON e.id = l.entry_id
               JOIN chart_of_accounts a ON a.id = l.account_id
               LEFT JOIN chart_of_accounts p ON p.id = a.parent_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL
                AND e.entry_date BETWEEN ? AND ?
                AND ({$where})
                AND (a.account_code LIKE CONCAT(?, '%')
                     OR COALESCE(p.account_code, a.account_code) LIKE CONCAT(?, '%'))"
        );
        $stmt->execute([$supplierId, $from, $to, ...$params, $accountCode, $accountCode]);
        return round((float) $stmt->fetchColumn(), 2);
    }

    /**
     * Náhled čte skutečný 431; opakované rozdělení vynechá pouze aktivní vlastní zápis.
     * Historické originály a jejich storna s NULL source_id zůstávají společně v saldu.
     * Zamykající varianta vyžaduje předchozí period-first zámky volajícího.
     *
     * @return array{balance_431:float,undistributed_balance_431:float,balance_428:float,balance_429:float}
     */
    public function profitDistributionSnapshot(int $supplierId, ?int $activeEntryId, string $asOf, bool $forUpdate = false): array
    {
        if ($forUpdate && !$this->db->pdo()->inTransaction()) {
            throw new \LogicException('Current distribution balances require a transaction.');
        }
        $stmt = $this->db->pdo()->prepare("SELECT l.entry_id, l.side, l.signed_amount, a.account_code,
                COALESCE(p.account_code, a.account_code) AS parent_code
            FROM journal_entry_lines l JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
            JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
            LEFT JOIN chart_of_accounts p ON p.id = a.parent_id
            WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                AND (a.account_code REGEXP '^(431|428|429)' OR COALESCE(p.account_code, a.account_code) REGEXP '^(431|428|429)')
            ORDER BY e.id, l.id" . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, $asOf]);
        $actual431 = 0;
        $balances = ['431' => 0, '428' => 0, '429' => 0];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $amount = (int) round((float) $row['signed_amount'] * 100) * ($row['side'] === 'debit' ? 1 : -1);
            foreach ($balances as $code => $_) {
                if (!str_starts_with($row['account_code'], (string) $code) && !str_starts_with($row['parent_code'], (string) $code)) continue;
                if ((string) $code === '431') $actual431 += $amount;
                if ((int) $row['entry_id'] !== $activeEntryId) $balances[$code] += $amount;
            }
        }
        return ['balance_431' => $actual431 / 100, 'undistributed_balance_431' => $balances['431'] / 100,
            'balance_428' => $balances['428'] / 100, 'balance_429' => $balances['429'] / 100];
    }

    /**
     * @param list<string> $accountCodes
     * @return array<int|string,float>
     */
    public function accountBalances(int $supplierId, array $accountCodes, string $asOf): array
    {
        $accountCodes = array_values(array_unique($accountCodes));
        if ($accountCodes === []) {
            return [];
        }

        $balances = array_fill_keys($accountCodes, 0.0);
        $requested = implode(' UNION ALL ', array_fill(0, count($accountCodes), 'SELECT ? AS code'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT requested.code, a.id
               FROM ({$requested}) requested
               JOIN chart_of_accounts a ON a.supplier_id = ?
               LEFT JOIN chart_of_accounts p ON p.id = a.parent_id
              WHERE a.account_code LIKE CONCAT(requested.code, '%')
                 OR COALESCE(p.account_code, a.account_code) LIKE CONCAT(requested.code, '%')"
        );
        $stmt->execute([...$accountCodes, $supplierId]);

        $codesByAccount = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $codesByAccount[(int) $row['id']][] = (string) $row['code'];
        }
        if ($codesByAccount === []) {
            return $balances;
        }

        $ids = array_keys($codesByAccount);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT l.account_id,
                    SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS balance
               FROM journal_entry_lines l
               JOIN journal_entries e ON e.id = l.entry_id
              WHERE l.supplier_id = ? AND l.account_id IN ({$placeholders})
                AND e.posted_at IS NOT NULL AND e.entry_date <= ?
              GROUP BY l.account_id"
        );
        $stmt->execute([$supplierId, ...$ids, $asOf]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            foreach ($codesByAccount[(int) $row['account_id']] as $code) {
                $balances[$code] += (float) $row['balance'];
            }
        }

        return array_map(static fn (float $balance): float => round($balance, 2), $balances);
    }

    /**
     * Účty se zůstatkem na neobvyklé straně dle normal_side k datu (audit 2026-07,
     * D8 — inventarizační kontrola: pohledávka v kreditu, závazek v debetu apod.
     * signalizuje přeplatek/chybu). Saldní účty (normal_side IS NULL, např. 343)
     * se nekontrolují — nemají jednoznačnou „obvyklou" stranu. Vylučuje se vlastní
     * closing zápis období (idempotence, vzor bsBalances).
     *
     * @return list<array{account_id:int, account_code:string, name:string, normal_side:string, bal:float}>
     */
    public function accountsOnUnusualSide(int $supplierId, int $periodId, string $asOf): array
    {
        $accountDefinitions=AccountDefinitionRepository::relation($asOf,$supplierId);
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.id AS account_id, a.account_code, a.name, a.normal_side,
                    SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS bal
               FROM journal_entry_lines l
               JOIN journal_entries e   ON e.id = l.entry_id
               JOIN {$accountDefinitions} a ON a.id = l.account_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL
                AND e.entry_date <= ?
                AND a.normal_side IS NOT NULL
                AND NOT (e.source_type = 'closing' AND e.period_id = ? AND e.source_id <=> ?)
              GROUP BY a.id, a.account_code, a.name, a.normal_side
             HAVING (a.normal_side = 'debit'  AND bal < -0.005)
                 OR (a.normal_side = 'credit' AND bal >  0.005)
              ORDER BY a.account_code"
        );
        $stmt->execute([$supplierId, $asOf, $periodId, $periodId]);
        return array_map(static function (array $r): array {
            $r['account_id'] = (int) $r['account_id'];
            $r['normal_side'] = (string) $r['normal_side'];
            $r['bal'] = round((float) $r['bal'], 2);
            return $r;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * K1: zůstatky ZÚČTOVACÍCH (průběžných) účtů k rozvahovému dni nad příznakem
     * chart_of_accounts.is_clearing — generická náhrada dnešních ad-hoc kontrol
     * jednotlivých kódů (261/04x/111/131/395/314/324). Roll-up analytik na syntetiku
     * (COALESCE parent). BEZ filtru na reversed_by — originál i storno se v SUM vyruší
     * (vzor accountBalance/bsBalances; `reversed_by IS NULL` by účet posunul o storno).
     * Jen nenulové (tolerance 0,5 Kč — účty jsou saldokontní/haléřové zbytky nehlásíme).
     *
     * Doložené zboží a materiál na cestě (119/139, {@see StockTransitSql}) se odečítá po
     * analytikách; u takového účtu se hlásí jen analytiky s nedoloženým zůstatkem.
     *
     * `$excludeCodes`: analytiky, které hlídá jiná kontrola (mezičlen plateb kartou pod
     * 261/395) — jinak by se tentýž zůstatek hlásil dvakrát.
     *
     * @param list<string> $excludeCodes
     * @return list<array{account_id:int, account_code:string, name:string, bal:float}>
     */
    public function clearingAccountsWithBalance(int $supplierId, string $asOf, array $excludeCodes = []): array
    {
        $exclude = $excludeCodes === []
            ? ''
            : 'AND a.account_code NOT IN (' . implode(',', array_fill(0, count($excludeCodes), '?')) . ')';
        $stmt = $this->db->pdo()->prepare(
            "SELECT t.*, " . StockTransitSql::DOCUMENTED . " AS documented
               FROM (SELECT ? AS supplier_id, CAST(? AS DATE) AS ends_on,
                    a.id AS account_id, a.account_code, a.name,
                    COALESCE(p.id, a.id) AS parent_id, COALESCE(p.account_code, a.account_code) AS parent_code,
                    COALESCE(p.name, a.name) AS parent_name,
                    SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS bal
               FROM journal_entry_lines l
               JOIN journal_entries e   ON e.id = l.entry_id
               JOIN chart_of_accounts a ON a.id = l.account_id
               LEFT JOIN chart_of_accounts p ON p.id = a.parent_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL
                AND e.entry_date <= ?
                AND (a.is_clearing = 1 OR COALESCE(p.is_clearing, 0) = 1)
                {$exclude}
              GROUP BY a.id, a.account_code, a.name, p.id, p.account_code, p.name
             HAVING ABS(bal) > 0.005) t
              ORDER BY parent_code, account_code"
        );
        $stmt->execute([$supplierId, $asOf, $supplierId, $asOf, ...array_values($excludeCodes)]);

        $groups = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $groups[(int) $row['parent_id']][] = $row;
        }
        $out = [];
        foreach ($groups as $parentId => $rows) {
            if (array_filter($rows, static fn (array $r): bool => (float) $r['documented'] !== 0.0) !== []) {
                // Doklad vysvětluje jen svou analytiku, protizůstatek na jiné ho nesmí vyrušit.
                foreach ($rows as $row) {
                    if (abs((float) $row['bal'] - (float) $row['documented']) > 0.005) {
                        $out[] = self::castBalance($row);
                    }
                }
                continue;
            }
            $bal = round(array_sum(array_map(static fn (array $r): float => (float) $r['bal'], $rows)), 2);
            if ($bal !== 0.0) {
                $out[] = [
                    'account_id'   => $parentId,
                    'account_code' => (string) $rows[0]['parent_code'],
                    'name'         => (string) $rows[0]['parent_name'],
                    'bal'          => $bal,
                ];
            }
        }
        return $out;
    }

    /**
     * K6: řádky deníku s NEÚPLNOU cizoměnovou stopou k rozvahovému dni — XOR mezi
     * currency_code (cizí měna) a amount_foreign. FxRevaluationService potřebuje OBĚ
     * hodnoty pro nerealizované přecenění (§24/6 ZoÚ); půl-vyplněný řádek na devizovém
     * účtu (typicky 221/211/261) přecenění tiše zkreslí. Surfacing — nic nepřepisuje.
     *
     * Jen ŽIVÉ řádky (e.reversed_by IS NULL — nejde o zůstatek, ale o hledání
     * rozbitých live řádků; stornované originály nemá smysl hlásit), posted, do asOf.
     * Seskupeno per účet s počtem řádků a ukázkou entry_id (proklik do deníku).
     *
     * @return list<array{account_id:int, account_code:string, name:string, line_count:int, entry_ids:list<int>}>
     */
    public function foreignCurrencyFootprintMissing(int $supplierId, string $asOf): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.id AS account_id, a.account_code, a.name,
                    COUNT(*) AS line_count,
                    SUBSTRING_INDEX(GROUP_CONCAT(DISTINCT e.id ORDER BY e.id), ',', 20) AS entry_ids
               FROM journal_entry_lines l
               JOIN journal_entries e   ON e.id = l.entry_id
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                AND e.entry_date <= ?
                AND (
                     (l.currency_code IS NOT NULL AND l.currency_code <> 'CZK'
                        AND (l.signed_amount_foreign IS NULL OR l.signed_amount_foreign = 0))
                  OR (l.signed_amount_foreign IS NOT NULL AND l.signed_amount_foreign <> 0
                        AND (l.currency_code IS NULL OR l.currency_code = 'CZK'))
                )
              GROUP BY a.id, a.account_code, a.name
              ORDER BY a.account_code"
        );
        $stmt->execute([$supplierId, $asOf]);
        return array_map(static function (array $r): array {
            $ids = $r['entry_ids'] === null || $r['entry_ids'] === ''
                ? []
                : array_map('intval', explode(',', (string) $r['entry_ids']));
            return [
                'account_id'   => (int) $r['account_id'],
                'account_code' => (string) $r['account_code'],
                'name'         => (string) $r['name'],
                'line_count'   => (int) $r['line_count'],
                'entry_ids'    => $ids,
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Cizoměnové saldokontní řádky deníku otevřených dokladů k rozvahovému dni
     * (R10a, open-item): fix kurzu dokladu z 1008 withForeign je přesný podklad
     * pro nerealizovaný rozdíl. Storno páry: originál má reversed_by IS NOT NULL
     * → vyloučen; storno samo má source_id NULL → JOIN ho nechytí.
     *
     * `doc_date` a `partner_name` přecenění nepotřebuje — nese je kvůli kontrole
     * `fx_open_items`, která z týchž řádků staví seznam do detailu. Bez nich by popup
     * ukázal jen čísla dokladů bez data a protistrany.
     *
     * @return list<array{doc_type:'invoice'|'purchase_invoice', doc_id:int, varsymbol:?string,
     *                    doc_date:?string, partner_name:?string,
     *                    account_id:int, account_code:string, currency_code:string, fx_rate:float,
     *                    amount_foreign:float, total_with_vat:float, paid_at:?string, status:string}>
     */
    public function openFxItems(int $supplierId, string $asOf, bool $currentRead = false, ?array $issuedIds = null): array
    {
        if ($issuedIds === []) {
            return [];
        }
        $lock = $currentRead ? ' FOR UPDATE' : '';
        $issuedScope = $issuedIds === null ? '' : ' AND i.id IN (' . implode(',', array_map('intval', $issuedIds)) . ')';
        $purchaseScope = $issuedIds === null ? '' : ' AND 1 = 0';
        if ($currentRead) (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->lockPeriods($supplierId);
        $stmt = $this->db->pdo()->prepare(
            "(SELECT 'invoice' AS doc_type, i.id AS doc_id, i.varsymbol,
                    i.issue_date AS doc_date, cl.company_name AS partner_name,
                    l.account_id, ca.account_code, l.currency_code, l.fx_rate, l.id AS source_line_id, e.id AS source_entry_id, l.amount AS source_amount, l.amount_foreign AS source_foreign, l.side AS source_side, l.is_red_storno AS source_is_red_storno, e.entry_date AS source_entry_date, l.cost_center, l.project_id,
                    CASE WHEN l.side = 'debit' THEN l.signed_amount_foreign ELSE -l.signed_amount_foreign END AS amount_foreign,
                    i.total_with_vat, i.paid_at, i.status
               FROM journal_entry_lines l
               JOIN journal_entries e    ON e.id = l.entry_id AND e.source_type = 'invoice'
               LEFT JOIN journal_entries rev ON rev.id=e.reversed_by AND rev.supplier_id=e.supplier_id
               JOIN chart_of_accounts ca ON ca.id = l.account_id
               JOIN invoices i           ON i.id = e.source_id AND i.supplier_id = l.supplier_id
               LEFT JOIN clients cl      ON cl.id = i.client_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                AND l.currency_code IS NOT NULL AND l.currency_code <> 'CZK'
                AND e.entry_date <= ?
                AND i.status <> 'draft'
                AND (i.status <> 'cancelled' OR i.cancelled_at IS NULL OR DATE(i.cancelled_at) > ?){$issuedScope}{$lock})
             UNION ALL
             (SELECT 'purchase_invoice' AS doc_type, pi.id AS doc_id, pi.varsymbol,
                    pi.issue_date AS doc_date, vn.company_name AS partner_name,
                    l.account_id, ca.account_code, l.currency_code, l.fx_rate, l.id AS source_line_id, e.id AS source_entry_id, l.amount AS source_amount, l.amount_foreign AS source_foreign, l.side AS source_side, l.is_red_storno AS source_is_red_storno, e.entry_date AS source_entry_date, l.cost_center, l.project_id,
                    CASE WHEN l.side = 'credit' THEN l.signed_amount_foreign ELSE -l.signed_amount_foreign END AS amount_foreign,
                    pi.total_with_vat, pi.paid_at, pi.status
               FROM journal_entry_lines l
               JOIN journal_entries e    ON e.id = l.entry_id AND e.source_type = 'purchase_invoice'
               LEFT JOIN journal_entries rev ON rev.id=e.reversed_by AND rev.supplier_id=e.supplier_id
               JOIN chart_of_accounts ca ON ca.id = l.account_id
               JOIN purchase_invoices pi ON pi.id = e.source_id AND pi.supplier_id = l.supplier_id
               LEFT JOIN clients vn      ON vn.id = pi.vendor_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                AND l.currency_code IS NOT NULL AND l.currency_code <> 'CZK'
                AND e.entry_date <= ?
                AND pi.status <> 'draft'
                AND (pi.status <> 'cancelled' OR pi.cancelled_at IS NULL OR DATE(pi.cancelled_at) > ?){$purchaseScope}{$lock})
              ORDER BY doc_type, doc_id"
        );
        $stmt->execute([$supplierId, $asOf, $asOf, $asOf, $supplierId, $asOf, $asOf, $asOf]);
        return array_map(static function (array $r): array {
            $r['doc_id'] = (int) $r['doc_id'];
            $r['account_id'] = (int) $r['account_id'];
            $r['fx_rate'] = (float) $r['fx_rate'];
            $r['amount_foreign'] = (float) $r['amount_foreign'];
            $r['total_with_vat'] = (float) $r['total_with_vat'];
            return $r;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Už zaúčtované přecenění saldokonta (sloty saldo a storno). Slot banky se sem
     * nepočítá: přeceňuje bankovní účty a peněžní účty 378/379 proti vlastnímu
     * zůstatku a nikdy se nestornuje, takže by ho saldokonto při opakovaném běhu
     * i v dalším roce protiúčtovalo jako „přecenění, které už nemá být".
     *
     * @return list<array{account_id:int,account_code:string,currency_code:string,amount:float}>
     */
    public function fxCarryingAdjustments(int $supplierId, string $asOf, int $excludeSourceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT l.account_id, a.account_code, l.currency_code,
                    SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS amount
               FROM journal_entry_lines l
               JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
               JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
              WHERE l.supplier_id = ? AND l.currency_code IS NOT NULL AND l.currency_code <> 'CZK'
                AND e.source_type = 'fx_revaluation' AND e.posted_at IS NOT NULL
                AND e.entry_date <= ? AND e.source_id <> ?
                AND MOD(e.source_id, 10) <> ?
              GROUP BY l.account_id, a.account_code, l.currency_code
             HAVING ABS(amount) >= 0.005"
        );
        $stmt->execute([$supplierId, $asOf, $excludeSourceId, ClosingSourceId::SLOT_FX_BANK]);
        return array_map(static fn (array $row): array => [
            'account_id' => (int) $row['account_id'],
            'account_code' => (string) $row['account_code'],
            'currency_code' => (string) $row['currency_code'],
            'amount' => round((float) $row['amount'], 2),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Cizoměnové zůstatky peněžních účtů přeceňovaných z deníku
     * ({@see ForeignCurrencyAccountPolicy::LEDGER_REVALUED_PREFIXES}) k rozvahovému dni,
     * per (účet, měna). Sčítají se JEN řádky nesoucí danou měnu: `foreign_balance` je
     * zůstatek v cizí měně, `czk_balance` jeho dosavadní Kč hodnota včetně přecenění
     * z dřívějších let (ta nese měnu s cizí částkou 0). Kč pohyby téhož účtu bez měny
     * (CZK faktoring na tomtéž 379) do Kč hodnoty eurové pozice nepatří.
     *
     * $excludeSourceId vynechá vlastní zápis slotu (re-run kroku nesmí vidět diff 0,
     * idempotence R6, §24/6 ZoÚ) — stejný vzor jako accountBalance pro banku.
     *
     * @return list<array{account_code:string, currency_code:string, label:string,
     *                    foreign_balance:float, czk_balance:float}>
     */
    public function ledgerFxBalances(int $supplierId, string $asOf, int $excludeSourceId): array
    {
        $prefixes = ForeignCurrencyAccountPolicy::LEDGER_REVALUED_PREFIXES;
        $accountFilter = implode(' OR ', array_fill(0, count($prefixes), "a.account_code LIKE CONCAT(?, '%')"));
        [$window, $windowParams] = $this->foreignWindow($supplierId, $asOf, 'e', 'l');
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.account_code, a.name AS label, l.currency_code,
                    SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount_foreign ELSE -l.signed_amount_foreign END) AS foreign_balance,
                    SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS czk_balance
               FROM journal_entry_lines l
               JOIN journal_entries e   ON e.id = l.entry_id
               JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL
                AND e.entry_date <= ?
                AND NOT (e.source_type = 'fx_revaluation' AND e.source_id = ?)
                AND l.currency_code IS NOT NULL AND l.currency_code <> 'CZK'
                AND ({$accountFilter}){$window}
              GROUP BY a.account_code, a.name, l.currency_code
             HAVING ABS(foreign_balance) >= 0.005 OR ABS(czk_balance) >= 0.005
              ORDER BY a.account_code, l.currency_code"
        );
        $stmt->execute([$supplierId, $asOf, $excludeSourceId, ...$prefixes, ...$windowParams]);
        return array_map(static function (array $r): array {
            return [
                'account_code' => (string) $r['account_code'],
                'currency_code' => (string) $r['currency_code'],
                'label' => (string) $r['label'],
                'foreign_balance' => round((float) $r['foreign_balance'], 2),
                'czk_balance' => round((float) $r['czk_balance'], 2),
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function fxCaseSnapshot(int $supplierId, array $period, bool $currentRead = false): array
    {
        return (new FxCaseHistoryRepository($this->db, $this))->snapshot($supplierId, $period, $currentRead);
    }

    public function fxItemsWithSettlement(int $supplierId, string $asOf, bool $currentRead = false): array
    {
        $pdo = $this->db->pdo();
        $ownTx = !$currentRead && !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->exec('SET TRANSACTION READ ONLY');
            $pdo->beginTransaction();
        }
        try {
            $result = [];
            $items = $this->openFxItems($supplierId, $asOf, $currentRead);
            $counts = array_count_values(array_map(FxCaseCarryingProjection::key(...), $items));
            $reader = new FxSettlementEvidenceRepository($this->db, new SaldoRepository($this->db));
            $reader->prefetchComponents($supplierId, $items, $asOf, $currentRead);
            foreach ($items as $item) {
                $split = $counts[FxCaseCarryingProjection::key($item)] > 1;
                $result[] = ['item' => $item, 'evidence' => $reader->read($supplierId, $item, $asOf, $currentRead, $split)];
            }
            return $result;
        } finally {
            if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
        }
    }

    /** Zůstatek dokladu doložený z deníku pro rozhodnutí účetní, {@see FxSettlementEvidenceRepository::ledgerProof()}. */
    public function fxLedgerProof(int $supplierId, array $item, string $asOf): array
    {
        return (new FxSettlementEvidenceRepository($this->db, new SaldoRepository($this->db)))->ledgerProof($supplierId, $item, $asOf);
    }

    public function fxSettlementEvidence(int $supplierId, array $item, string $asOf, bool $currentRead = false): array
    {
        return (new FxSettlementEvidenceRepository($this->db, new SaldoRepository($this->db)))->read($supplierId, $item, $asOf, $currentRead);
    }

    public function bankCurrencyReview(int $supplierId, string $asOf): array
    {
        [$window, $params] = $this->foreignWindow($supplierId, $asOf, 'e', 'l');
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.account_code,
                    GROUP_CONCAT(DISTINCT COALESCE(t.currency, s.currency, l.currency_code)
                                 ORDER BY COALESCE(t.currency, s.currency, l.currency_code)) AS currencies,
                    SUM(CASE WHEN COALESCE(t.currency, s.currency) <> 'CZK'
                                  AND (NOT (l.currency_code <=> COALESCE(t.currency, s.currency))
                                       OR l.amount_foreign IS NULL)
                             THEN 1 ELSE 0 END) AS missing_lines
               FROM chart_of_accounts a
               JOIN journal_entry_lines l ON l.account_id = a.id AND l.supplier_id = a.supplier_id
               JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
          LEFT JOIN bank_transactions t ON e.source_type = 'bank' AND t.id = e.source_id
          LEFT JOIN bank_statements s ON s.id = t.statement_id AND s.supplier_id = e.supplier_id
              WHERE a.supplier_id = ? AND a.account_code LIKE '221%'
                AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL AND e.entry_date <= ?{$window}
                AND (e.source_type <> 'bank' OR s.id IS NOT NULL)
              GROUP BY a.account_code
             HAVING COUNT(DISTINCT COALESCE(t.currency, s.currency, l.currency_code)) > 1 OR missing_lines > 0
              ORDER BY a.account_code"
        );
        $stmt->execute([$supplierId, $asOf, ...$params]);
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[] = [
                'account_code' => (string) $row['account_code'],
                'currencies' => explode(',', $row['currencies']),
                'missing_lines' => (int) $row['missing_lines'],
            ];
        }
        // Účet vedený jen v cizí měně, jehož část zůstatku (typicky počáteční stav z jiného
        // programu) měnu nenese: návrh přecenění ho vynechá, bez upozornění by zůstal nepřeceněný.
        $listed = array_column($result, 'account_code');
        foreach ($this->foreignCashBalances($supplierId, $asOf) as $row) {
            $unmarked = round((float) $row['total_czk'] - (float) $row['czk_balance'], 2);
            if (abs($unmarked) < 0.5 || abs((float) $row['total_czk']) < 0.5
                || !str_starts_with((string) $row['account_code'], '221')
                || in_array((string) $row['account_code'], $listed, true)) {
                continue;
            }
            $result[] = [
                'account_code' => (string) $row['account_code'],
                'currencies' => [(string) $row['currency_code']],
                'missing_lines' => 0,
                'unmarked_balance' => $unmarked,
            ];
        }
        return $result;
    }

    /**
     * Návrh devizových zůstatků pro FX krok banka/pokladna (R10b): per devizový
     * BANKOVNÍ/POKLADNÍ účet (211 valutová pokladna, 221 banka, 261 peníze na
     * cestě) zůstatek z DENÍKU k
     * rozvahovému dni $asOf — na rozdíl od starší verze (jeden účet per měnu
     * z posledního bank_statements.curr_balance) tak nabídne VŠECHNY cizoměnové
     * analytiky (i termínované vklady bez bankovního výpisu) a Kč zůstatek přesně
     * k D, ne k datu posledního výpisu.
     *
     * Agregace od kotvy počátečních stavů jako u bsBalances ({@see foreignWindow()}),
     * bez filtru na reversed_by: storno nese vlastní
     * řádky se stejnou částkou na opačné straně (PostingService::reverse), takže
     * se v SUM per (účet, měna) samo vynuluje — stejný vzor jako accountBalance/
     * bsBalances/plBalances. Filtr na source_id (jak to dělá dokladové openFxItems)
     * by tu byl nesprávný: nejde o join přes konkrétní doklad, ale o čistý
     * zůstatek účtu, a storno záznam sám nese source_id NULL.
     *
     * Nabízí JEN účty 211/221 vedené ČISTĚ v jedné cizí měně — tj. kde se Kč hodnota
     * cizoměnových řádků (`czk_balance`) rovná CELÉMU Kč zůstatku účtu (`total_czk`,
     * tolerance 0,5 Kč).
     * Tím se vyloučí účty, kde by FxRevaluationService (diff = foreign × kurz −
     * accountBalance) spočetl nesmysl:
     *  - „plochý" 221 se smíchanými EUR+CZK pohyby (celkový Kč zůstatek ≫ cizoměnová část),
     *  - 261 „peníze na cestě" (cizí měna přijde a hned se převede na CZK → celkový
     *    Kč zůstatek účtu je ~0, ale cizoměnové řádky nesou nenulovou částku).
     * Takové účty (bez samostatné analytiky měny) se přeceňují ručně, ne v poloautomatu.
     *
     * @return list<array{account_code:string, currency_code:string, label:string,
     *                    foreign_balance:float, czk_balance:float}>
     */
    public function bankProposals(int $supplierId, string $asOf, ?array $bankReview = null): array
    {
        $excluded = array_fill_keys(array_column($bankReview ?? $this->bankCurrencyReview($supplierId, $asOf), 'account_code'), true);
        $proposals = [];
        foreach ($this->foreignCashBalances($supplierId, $asOf) as $r) {
            if (isset($excluded[$r['account_code']]) || abs((float) $r['czk_balance'] - (float) $r['total_czk']) >= 0.5) {
                continue;
            }
            $r['foreign_balance'] = round((float) $r['foreign_balance'], 2);
            $r['czk_balance'] = round((float) $r['czk_balance'], 2);
            unset($r['total_czk']);
            $proposals[] = $r;
        }
        return $proposals;
    }

    /**
     * Zůstatky účtů 211/221 po měnách k datu a k nim celý korunový zůstatek účtu (`total_czk`).
     *
     * @return list<array<string,mixed>>
     */
    private function foreignCashBalances(int $supplierId, string $asOf): array
    {
        [$window, $windowParams] = $this->foreignWindow($supplierId, $asOf, 'e', 'l');
        [$totalWindow, $totalParams] = $this->foreignWindow($supplierId, $asOf, 'et', 'lt');
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.account_code, a.name AS label, l.currency_code,
                    SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount_foreign ELSE -l.signed_amount_foreign END) AS foreign_balance,
                    SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS czk_balance,
                    (
                    SELECT COALESCE(SUM(CASE WHEN lt.side = 'debit' THEN lt.signed_amount ELSE -lt.signed_amount END), 0)
                      FROM journal_entry_lines lt
                      JOIN journal_entries et ON et.id = lt.entry_id
                     WHERE lt.supplier_id = ? AND lt.account_id = MAX(l.account_id)
                       AND et.posted_at IS NOT NULL AND et.entry_date <= ?{$totalWindow}) AS total_czk
               FROM journal_entry_lines l
               JOIN journal_entries e   ON e.id = l.entry_id
               -- a.supplier_id plyne už z FK řádku na osnovu (supplier_id, account_id);
               -- výslovně uvedená dovolí začít od pár účtů 211/221 místo všech řádků deníku.
               JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL
                AND e.entry_date <= ?
                AND l.currency_code IS NOT NULL AND l.currency_code <> 'CZK'
                AND (a.account_code LIKE '211%' OR a.account_code LIKE '221%'){$window}
              GROUP BY a.account_code, a.name, l.currency_code
             HAVING (ABS(foreign_balance) >= 0.005 OR ABS(czk_balance) >= 0.005)
              ORDER BY a.account_code, l.currency_code"
        );
        $stmt->execute([$supplierId, $asOf, ...$totalParams, $supplierId, $asOf, ...$windowParams]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Okno deníku pro cizoměnové zůstatky peněžních účtů k datu: od kotvy počátečních
     * stavů jako rozvaha ({@see bsBalances()}). Uzavírací a otevírací zápis nesou měnu,
     * součet přes celý deník by ji tak počítal znovu za každý rok, ve kterém otevření
     * měnu neslo a uzavření ne (uzávěrka převzatá z původního systému, převod
     * s počátečními stavy každého roku).
     *
     * Účty, jejichž počáteční stav měnu nenese ({@see foreignOpeningGaps()}), se sčítají
     * z pohybů celého deníku a počátečního stavu na jeho začátku: roční uzavření (close_books
     * i převzaté) a otevření, kterému v deníku předcházejí pohyby (přenáší jen jejich
     * zůstatek), se vynechají. Uzavření s měnou proti převzatému
     * otevření bez měny by se jinak od cizího zůstatku odečetlo bez protějšku; uzavření
     * i otevření bez měny se vzájemně ruší, takže jejich vynechání nic nemění.
     *
     * @return array{0:string, 1:list<string|int>} SQL podmínka (začíná AND) a parametry
     */
    private function foreignWindow(int $supplierId, string $asOf, string $entryAlias, string $lineAlias): array
    {
        $anchor = (new LedgerReportRepository($this->db))->openingAnchor($supplierId, $asOf);
        if ($anchor === null) {
            return ['', []];
        }
        $gaps = array_keys($this->foreignOpeningGaps($supplierId, $anchor, $asOf));
        if ($gaps === []) {
            return [" AND {$entryAlias}.entry_date >= ?", [$anchor]];
        }
        $first = $this->db->pdo()->prepare(
            "SELECT MIN(entry_date) FROM journal_entries WHERE supplier_id = ? AND source_type <> 'opening' AND posted_at IS NOT NULL"
        );
        $first->execute([$supplierId]);
        $firstMovement = (string) $first->fetchColumn();
        $in = implode(',', array_fill(0, count($gaps), '?'));
        $e = $entryAlias;
        return [" AND (({$lineAlias}.account_id NOT IN ({$in}) AND {$e}.entry_date >= ?)
                    OR ({$lineAlias}.account_id IN ({$in})
                        AND NOT ({$e}.source_type = 'closing' AND ({$e}.source_id IS NULL OR {$e}.source_id = {$e}.period_id))
                        AND NOT ({$e}.source_type = 'opening' AND {$e}.entry_date > ?)))",
            [...$gaps, $anchor, ...$gaps, $firstMovement]];
    }

    // ── kroky průvodce (accounting_closing_steps) ─────────────────────────────

    /**
     * Kroky průvodce daného období v závazném pořadí wizardu; payload
     * dekódovaný z JSON.
     *
     * @return list<array<string,mixed>>
     */
    public function steps(int $periodId, bool $currentRead = false): array
    {
        if ($currentRead && !$this->db->pdo()->inTransaction()) throw new \LogicException('Current closing steps require a transaction.');
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, supplier_id, period_id, step_key, status, payload, note, done_at, done_by,
                    created_at, updated_at
               FROM accounting_closing_steps
              WHERE period_id = ?
              ORDER BY FIELD(step_key, 'precheck','depreciation','fx_revaluation','estimates',
                             'deferrals','close_books','open_next')" . ($currentRead ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$periodId]);
        return array_map(static function (array $r): array {
            $r['id'] = (int) $r['id'];
            $r['supplier_id'] = (int) $r['supplier_id'];
            $r['period_id'] = (int) $r['period_id'];
            $r['done_by'] = $r['done_by'] === null ? null : (int) $r['done_by'];
            $r['payload'] = $r['payload'] === null ? null : json_decode((string) $r['payload'], true);
            return $r;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Založí/aktualizuje krok průvodce (INSERT ... ON DUPLICATE KEY UPDATE na
     * uq_acs_period_step). done_at/done_by se plní jen u done/skipped.
     *
     * Payload se ukládá VŽDY jako JSON objekt, nikdy jako pole. Prázdné PHP pole by
     * `json_encode` uložil jako `[]` a frontend pak na něm čte klíč (`payload.entries`)
     * — jenže `[].entries` v JavaScriptu není `undefined`, ale zděděná metoda
     * `Array.prototype.entries`, takže `?? []` nezabere a následné `.map()` shodí
     * celou stránku uzávěrky do bílé obrazovky. JSON_FORCE_OBJECT tuhle třídu chyb
     * odřízne u zdroje.
     *
     * @param 'pending'|'done'|'skipped' $status
     */
    public function upsertStep(
        int $supplierId,
        int $periodId,
        string $key,
        string $status,
        ?array $payload,
        ?string $note,
        ?int $userId,
    ): void {
        $isDone = $status === 'done' || $status === 'skipped';
        $this->db->pdo()->prepare(
            'INSERT INTO accounting_closing_steps
                (supplier_id, period_id, step_key, status, payload, note, done_at, done_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                status = VALUES(status), payload = VALUES(payload), note = VALUES(note),
                done_at = VALUES(done_at), done_by = VALUES(done_by)'
        )->execute([
            $supplierId,
            $periodId,
            $key,
            $status,
            $payload === null ? null : json_encode(
                $payload,
                JSON_UNESCAPED_UNICODE | ($payload === [] ? JSON_FORCE_OBJECT : 0),
            ),
            $note,
            $isDone ? date('Y-m-d H:i:s') : null,
            $isDone ? $userId : null,
        ]);
    }

    /**
     * Přepíše jen payload existujícího kroku; stav, poznámka a čas i autor potvrzení
     * zůstávají (příznak k přepočtu u daně z příjmů po vrácení jiného kroku).
     *
     * @param array<string,mixed> $payload
     */
    public function updateStepPayload(int $supplierId, int $periodId, string $key, array $payload): void
    {
        $this->db->pdo()->prepare(
            'UPDATE accounting_closing_steps SET payload = ?
              WHERE supplier_id = ? AND period_id = ? AND step_key = ?'
        )->execute([
            json_encode($payload, JSON_UNESCAPED_UNICODE | ($payload === [] ? JSON_FORCE_OBJECT : 0)),
            $supplierId,
            $periodId,
            $key,
        ]);
    }

    /**
     * Vrátí krok do stavu pending a smaže payload (revert kroku, R12).
     */
    public function resetStep(int $supplierId, int $periodId, string $key): void
    {
        $this->db->pdo()->prepare(
            'UPDATE accounting_closing_steps
                SET status = ?, payload = NULL, note = NULL, done_at = NULL, done_by = NULL
              WHERE supplier_id = ? AND period_id = ? AND step_key = ?'
        )->execute(['pending', $supplierId, $periodId, $key]);
    }

    // ── delete závěrkových zápisů (R12) + guardy (R3) ─────────────────────────

    /**
     * HARD DELETE závěrkového zápisu (R12): SELECT zápisu + řádků (audit dump)
     * → DELETE hlavičky (řádky kaskádují přes fk_jel_entry). GUARD: jiné
     * source_type než closing/opening/fx_revaluation se NIKDY nemaže — pojistka
     * jak v PHP, tak ve WHERE. Vrací dump {entry, lines} nebo null (neexistoval).
     *
     * @return array{entry: array<string,mixed>, lines: list<array<string,mixed>>}|null
     */
    public function deleteClosingEntry(int $supplierId, string $sourceType, int $sourceId, ?int $periodId = null, bool $forUpdate = false): ?array
    {
        return (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $sourceType, $sourceId, $periodId, $forUpdate): ?array {
            (new \MyInvoice\Service\Accounting\Dimension\SystemDimensionWritePolicy($this->db))->lockContext($supplierId);
            $forUpdate = true;
            // Tvrdě mazat lze jen zápisy generované uzávěrkovým průvodcem / asistenty (revert
            // kroku = čistý úklid s auditním dumpem, ne §35 storno externího dokladu):
            // closing/opening/fx_revaluation (bilanční, vč. slotů zásob způsobu B), provision
            // (OP k pohledávkám, D9), income_tax (splatná daň, D11), profit_distribution
            // (rozdělení VH, D10). Ostatní source_type (invoice/purchase/bank/cash/manual…) NIKDY.
            $allowed = ['closing', 'opening', 'fx_revaluation', 'provision', 'income_tax', 'deferred_tax', 'partner_share', 'profit_distribution', 'small_asset_accrual', 'prepaid_expense_accrual', 'deferred_revenue_accrual'];
            if (!in_array($sourceType, $allowed, true)) {
                return null;
            }
            $pdo = $this->db->pdo();
            $stmt = $pdo->prepare(
                "SELECT id, supplier_id, period_id, entry_date, document_date, document_no, description,
                        source_type, source_id, posted_at, posted_by, reversed_by, row_version
                   FROM journal_entries
                  WHERE supplier_id = ? AND source_type = ? AND source_id = ?
                  " . ($sourceType === 'profit_distribution' ? 'AND reversed_by IS NULL ' : '')
                    . ($forUpdate ? 'ORDER BY id DESC LIMIT 1 FOR UPDATE' : 'LIMIT 1')
            );
            $stmt->execute([$supplierId, $sourceType, $sourceId]);
            $entry = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($entry === false) {
                return null;
            }
            if ($periodId !== null && (int) $entry['period_id'] !== $periodId) {
                return null;
            }
            return $this->hardDeleteWithDump(
                $supplierId,
                $entry,
                $sourceType === 'closing' && $sourceId === (int) $entry['period_id'],
                $forUpdate,
            );
        });
    }

    /**
     * HARD DELETE převzatého otevíracího zápisu podle id — výslovná náhrada převzatých
     * počátečních stavů vypočtenými v kroku open_next. Převzatý zápis nemusí mít
     * uzávěrkový klíč (source_id bývá NULL), proto nejde přes {@see deleteClosingEntry}.
     * Guard: jen source_type 'opening' a jen v otevřeném/uzavíraném období.
     *
     * @return array{entry: array<string,mixed>, lines: list<array<string,mixed>>}|null
     */
    public function deleteOpeningEntry(int $supplierId, int $entryId): ?array
    {
        return (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $entryId): ?array {
            (new \MyInvoice\Service\Accounting\Dimension\SystemDimensionWritePolicy($this->db))->lockContext($supplierId);
            $stmt = $this->db->pdo()->prepare(
                "SELECT id, supplier_id, period_id, entry_date, document_date, document_no, description,
                        source_type, source_id, posted_at, posted_by, reversed_by, row_version
                   FROM journal_entries
                  WHERE supplier_id = ? AND id = ? AND source_type = 'opening'
                  LIMIT 1"
            );
            $stmt->execute([$supplierId, $entryId]);
            $entry = $stmt->fetch(PDO::FETCH_ASSOC);
            return $entry === false ? null : $this->hardDeleteWithDump($supplierId, $entry, false);
        });
    }

    /**
     * @param array<string,mixed> $entry
     * @return array{entry: array<string,mixed>, lines: list<array<string,mixed>>}
     */
    private function hardDeleteWithDump(int $supplierId, array $entry, bool $allowClosedPeriod, bool $forUpdate = false): array
    {
        $pdo = $this->db->pdo();
        $status = $pdo->prepare('SELECT status FROM accounting_periods WHERE supplier_id = ? AND id = ? FOR UPDATE');
        $status->execute([$supplierId, $entry['period_id']]);
        $periodStatus = $status->fetchColumn();
        if (!in_array($periodStatus, ['open', 'closing'], true)
            && !($allowClosedPeriod && $periodStatus === 'closed')) {
            throw new \MyInvoice\Service\Accounting\Closing\ClosingException('period_not_open', 'Zápis uzavřeného období nelze smazat.', 409);
        }
        $entryId = (int) $entry['id'];
        try {
            (new \MyInvoice\Service\Accounting\Closing\AssetReserveSourceUseGuard($this->db, new JournalEntryRepository($this->db, new \MyInvoice\Service\ActivityLogger($this->db))))->assertEntriesMutable($supplierId, [$entryId]);
            (new \MyInvoice\Service\Property\Services\Settlement\SettlementUseGuard($this->db))->assertEntriesMutable($supplierId, [$entryId]);
            // Rozpad saldokonta systém neobnoví (předpis ostatní položky by osiřel), proto blokuje.
            (new \MyInvoice\Service\Accounting\JournalSettlementUseGuard($this->db))->assertEntriesFree($supplierId, [$entryId]);
        } catch (\MyInvoice\Service\Accounting\PostingException|\MyInvoice\Service\Property\Charges\Issuance\IssuanceException $e) {
            throw new \MyInvoice\Service\Accounting\Closing\ClosingException($e->errorCode, $e->getMessage(), $e->httpStatus);
        }

        $linesStmt = $pdo->prepare(
            'SELECT id, entry_id, supplier_id, account_id, side, amount, currency_code, fx_rate,
                    amount_foreign, cost_center, line_no
               FROM journal_entry_lines
              WHERE entry_id = ? AND supplier_id = ?
              ORDER BY line_no ASC, id ASC' . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $linesStmt->execute([$entryId, $supplierId]);
        $lines = $linesStmt->fetchAll(PDO::FETCH_ASSOC);

        $released = $this->releasePairings($supplierId, $entry);

        $pdo->prepare('DELETE FROM journal_entries WHERE id = ? AND supplier_id = ?')
            ->execute([$entryId, $supplierId]);

        return ['entry' => $entry, 'lines' => $lines, 'released_pairings' => $released];
    }

    /**
     * Systémový přepočet uzávěrky zápis jen nahrazuje (vzetí zpět kroku, opakovaný běh,
     * náhrada převzatých počátečních stavů). Okruhy párování jeho řádků proto neblokují
     * jako ruční mazání ({@see \MyInvoice\Service\Accounting\JournalPairingUseGuard}), ale
     * uvolní se stejně jako při stornu ({@see JournalLinePairingRepository::releaseEntry()})
     * a do auditu se zapíše, co se uvolnilo: okruhy, zápisy a účty všech jejich řádků.
     *
     * @param array<string,mixed> $entry
     * @return list<array{pairing_id:int, entry_id:int, line_no:int}>
     */
    private function releasePairings(int $supplierId, array $entry): array
    {
        $entryId = (int) $entry['id'];
        $stmt = $this->db->pdo()->prepare(
            'SELECT i.pairing_id, i.entry_id, i.line_no, i.account_id, ca.account_code
               FROM journal_line_pairing_items i
               JOIN chart_of_accounts ca ON ca.supplier_id = i.supplier_id AND ca.id = i.account_id
              WHERE i.supplier_id = ?
                AND i.pairing_id IN (SELECT o.pairing_id FROM journal_line_pairing_items o
                                      WHERE o.supplier_id = ? AND o.entry_id = ?)
              ORDER BY i.pairing_id, i.entry_id, i.line_no'
        );
        $stmt->execute([$supplierId, $supplierId, $entryId]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($items === []) {
            return [];
        }
        $released = (new JournalLinePairingRepository($this->db))->releaseEntry($supplierId, $entryId);
        $this->releasedPairings = [...$this->releasedPairings, ...$released];
        (new \MyInvoice\Service\ActivityLogger($this->db))->log('accounting.pairing_released', null, 'journal_entry', $entryId, [
            'reason'        => 'closing_replace',
            'source_type'   => (string) $entry['source_type'],
            'source_id'     => $entry['source_id'] === null ? null : (int) $entry['source_id'],
            'pairing_count' => count(array_unique(array_column($items, 'pairing_id'))),
            'entry_ids'     => array_values(array_unique(array_map('intval', array_column($items, 'entry_id')))),
            'accounts'      => array_values(array_unique(array_column($items, 'account_code'))),
            'items'         => array_map(static fn (array $i): array => [
                'pairing_id'   => (int) $i['pairing_id'],
                'entry_id'     => (int) $i['entry_id'],
                'line_no'      => (int) $i['line_no'],
                'account_code' => (string) $i['account_code'],
            ], $items),
            'released'      => $released,
        ], null, null, $supplierId);
        return $released;
    }

    /**
     * Existují zaúčtované závěrkové zápisy období — close_books, slotované
     * zápisy kroku „Zásoby" (SKLAD §3.4), OP, splatnou daň NEBO libovolný FX
     * slot (R3 reopen / abort guard)? Stock release v N+1 (slot 7) se nekontroluje — patří
     * otevření následujícího období a maže se s revertem open_next.
     *
     * DŮLEŽITÉ: §DM / §DČR rozpouštěcí zápisy (small_asset_accrual /
     * prepaid_expense_accrual), které do N+1 zrcadlí open_next období N, mají
     * source_id ve vysokém RELEASE pásmu (≥ 2e12 / 3e12) a NESMÍ se počítat jako
     * „vlastní uzávěrka N+1" — jinak by období, které cokoli odloží do dalšího
     * roku, už nešlo znovuotevřít (revert open_next by guard vždy zablokoval).
     * Vlastní odklad období má source_id = period_id (< RELEASE_BASE). Symetricky
     * se stock/fx_reversal mirrorem výše.
     */
    public function hasClosingEntries(int $supplierId, int $periodId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT EXISTS (
                SELECT 1 FROM journal_entries
                 WHERE supplier_id = ? AND posted_at IS NOT NULL
                   AND ((source_type = 'closing' AND source_id IN (?, ?, ?, ?))
                        OR (source_type = 'fx_revaluation' AND source_id IN (?, ?, ?))
                        OR (source_type IN ('provision', 'income_tax', 'deferred_tax', 'partner_share') AND period_id = ?)
                        OR (source_type = 'small_asset_accrual' AND period_id = ? AND source_id < ?)
                        OR (source_type = 'prepaid_expense_accrual' AND period_id = ? AND source_id < ?)
                        OR (source_type = 'deferred_revenue_accrual' AND period_id = ? AND source_id < ?))
             )"
        );
        $fxSlots = ClosingSourceId::allFxSlots($periodId);
        $stockSlots = ClosingSourceId::stockClosingSlots($periodId);
        $stmt->execute([
            $supplierId,
            $periodId, $stockSlots[0], $stockSlots[1], $stockSlots[2],
            $fxSlots[0], $fxSlots[1], $fxSlots[2],
            $periodId,
            $periodId, ClosingSourceId::SMALL_ASSET_RELEASE_BASE,
            $periodId, ClosingSourceId::PREPAID_EXPENSE_RELEASE_BASE,
            $periodId, ClosingSourceId::DEFERRED_REVENUE_RELEASE_BASE,
        ]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Existuje zaúčtovaný opening zápis následujícího období pod klíčem průvodce (R3 guard)?
     *
     * Záměrně podle klíče ('opening', next_period_id): ptá se, jestli v N+1 leží zápis,
     * který na uzávěrce N stojí. `$excludeEntryIds` = převzaté zápisy, které krok
     * open_next jen převzal ({@see takenOverOpeningEntryIds}) — na uzávěrce N nestojí,
     * i když nesou stejný klíč (ruční otevírací rozvaha při zahájení účetnictví).
     *
     * @param list<int> $excludeEntryIds
     */
    public function hasOpeningEntries(int $supplierId, int $nextPeriodId, array $excludeEntryIds = []): bool
    {
        $exclude = '';
        $params = [$supplierId, $nextPeriodId];
        if ($excludeEntryIds !== []) {
            $exclude = ' AND id NOT IN (' . implode(',', array_fill(0, count($excludeEntryIds), '?')) . ')';
            array_push($params, ...array_map('intval', $excludeEntryIds));
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT EXISTS (
                SELECT 1 FROM journal_entries
                 WHERE supplier_id = ? AND source_type = 'opening' AND source_id = ?
                   AND posted_at IS NOT NULL{$exclude}
             )"
        );
        $stmt->execute($params);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Živé otevírací zápisy období: zaúčtované, source_type 'opening', BEZ OHLEDU na
     * source_id. Převzatý zápis (převod z jiného systému) klíč nemá, ruční otevírací
     * rozvaha ho má shodný s průvodcem — kdo se ptá „má rok počáteční stavy?", musí se
     * ptát takhle, jinak zápis přehlédne a založí druhý. Stornovaný zápis a jeho storno
     * (storno nese tentýž source_type) se vzájemně ruší, proto se vynechávají oba.
     *
     * @return list<array{id:int, document_no:?string, entry_date:string, description:?string, source_id:?int}>
     */
    public function openingEntriesInPeriod(int $supplierId, int $periodId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT e.id, e.document_no, e.entry_date, e.description, e.source_id
               FROM journal_entries e
              WHERE e.supplier_id = ? AND ' . self::LIVE_OPENING_SQL . '
              ORDER BY e.id'
        );
        $stmt->execute([$supplierId, $periodId, $supplierId]);
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'document_no' => $r['document_no'] === null ? null : (string) $r['document_no'],
            'entry_date' => (string) $r['entry_date'],
            'description' => $r['description'] === null ? null : (string) $r['description'],
            'source_id' => $r['source_id'] === null ? null : (int) $r['source_id'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Zůstatky živých otevíracích zápisů období per účet (signed netto, MD kladně) —
     * druhá strana porovnání převzatých počátečních stavů s vypočtenými.
     *
     * @return array<string,float>
     */
    public function openingBalancesInPeriod(int $supplierId, int $periodId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.account_code, SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS bal
               FROM journal_entries e
               JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
               JOIN chart_of_accounts a   ON a.id = l.account_id
              WHERE e.supplier_id = ? AND " . self::LIVE_OPENING_SQL . '
              GROUP BY a.account_code'
        );
        $stmt->execute([$supplierId, $periodId, $supplierId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['account_code']] = (float) $r['bal'];
        }
        return $out;
    }

    /**
     * Id otevíracích zápisů N+1, které krok open_next období N převzal (payload kroku,
     * i po revertu kroku — převzatý zápis revert nemaže a nesmí pak blokovat guardy).
     *
     * @return list<int>
     */
    public function takenOverOpeningEntryIds(int $supplierId, int $periodId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT payload FROM accounting_closing_steps
              WHERE supplier_id = ? AND period_id = ? AND step_key = 'open_next'"
        );
        $stmt->execute([$supplierId, $periodId]);
        $payload = json_decode((string) ($stmt->fetchColumn() ?: ''), true);
        if (!is_array($payload) || ($payload['opening_source'] ?? null) !== 'taken_over') {
            return [];
        }
        return array_values(array_map('intval', (array) ($payload['taken_over_entry_ids'] ?? [])));
    }

    /**
     * Filtr živých otevíracích zápisů za `e.supplier_id = ? AND`, který stojí v každém
     * statementu doslova (tenant guard); parametry (supplier_id, period_id, supplier_id).
     */
    private const LIVE_OPENING_SQL = "e.period_id = ? AND e.source_type = 'opening'
                AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                AND NOT EXISTS (SELECT 1 FROM journal_entries o WHERE o.supplier_id = ? AND o.reversed_by = e.id)";

    // ── prechecky (§3.4) ──────────────────────────────────────────────────────

    /**
     * Id draft zápisů (posted_at IS NULL) s entry_date v období.
     *
     * @return list<int>
     */
    public function draftsInPeriod(int $supplierId, string $startsOn, string $endsOn): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id FROM journal_entries
              WHERE supplier_id = ? AND posted_at IS NULL AND entry_date BETWEEN ? AND ?
              ORDER BY id'
        );
        $stmt->execute([$supplierId, $startsOn, $endsOn]);
        return array_map(static fn (array $r): int => (int) $r['id'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Vydané faktury s účetním datem (effective_tax_date, 1009) v období bez
     * ŽIVÉHO journal zápisu — precheck warning unposted_invoices.
     *
     * Za zaúčtovaný se považuje jen AKTIVNÍ zápis (posted_at IS NOT NULL
     * AND reversed_by IS NULL). Draft (posted_at NULL) ani reverzovaný zápis
     * warning nepotlačí — doklad pak správně figuruje jako nezaúčtovaný.
     *
     * Vyloučeny typy, které nemají VLASTNÍ účetní předpis a hlásily by se
     * jako trvalé false-positives: proforma (účtuje se až vyúčtovací doklad)
     * a cancellation (interní storno, žádný samostatný zápis). Stejně tak nulová
     * faktura, která nemá co zaúčtovat ({@see NothingToPostSql}).
     *
     * @return list<array{id:int, varsymbol:?string}>
     */
    public function unpostedInvoices(int $supplierId, string $startsOn, string $endsOn): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT i.id, i.varsymbol, i.issue_date AS doc_date
               FROM invoices i
              WHERE i.supplier_id = ?
                AND i.status NOT IN ('draft','cancelled')
                AND i.invoice_type NOT IN ('proforma','cancellation','rent_calendar','advance_calendar')
                AND i.effective_tax_date BETWEEN ? AND ?
                AND NOT " . NothingToPostSql::issued('i') . "
                AND " . OpeningBalanceDocuments::notInOpeningSql('invoice', 'i') . "
                AND NOT " . DocumentPostingGroup::activePostingExistsSql("'invoice'", 'i.id', 'i.supplier_id') . "
              ORDER BY i.id"
        );
        $stmt->execute([$supplierId, $startsOn, $endsOn]);
        return array_map(static fn (array $r): array => [
            'id'        => (int) $r['id'],
            'varsymbol' => $r['varsymbol'],
            // Datum jde až do detailu kontroly — bez něj má sloupec Datum prázdno.
            'doc_date'  => isset($r['doc_date']) ? (string) $r['doc_date'] : null,
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Přijaté faktury s účetním datem (effective_cost_date, 1010) v období bez
     * ŽIVÉHO journal zápisu — precheck warning unposted_purchases.
     *
     * Za zaúčtovaný se považuje jen AKTIVNÍ zápis (posted_at IS NOT NULL
     * AND reversed_by IS NULL). Draft (posted_at NULL) ani reverzovaný zápis
     * warning nepotlačí — doklad pak správně figuruje jako nezaúčtovaný.
     *
     * Vyloučeny zálohové doklady (document_kind='advance'): záloha nemá vlastní
     * účetní předpis, dokud nedojde k vyúčtování — jinak trvalý false-positive.
     *
     * @return list<array{id:int, varsymbol:?string}>
     */
    public function unpostedPurchases(int $supplierId, string $startsOn, string $endsOn): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT pi.id, pi.varsymbol, pi.issue_date AS doc_date
               FROM purchase_invoices pi
              WHERE pi.supplier_id = ?
                AND pi.status NOT IN ('draft','cancelled')
                AND pi.document_kind <> 'advance'
                AND pi.effective_cost_date BETWEEN ? AND ?
                AND " . OpeningBalanceDocuments::notInOpeningSql('purchase_invoice', 'pi') . "
                AND NOT " . DocumentPostingGroup::activePostingExistsSql("'purchase_invoice'", 'pi.id', 'pi.supplier_id') . "
              ORDER BY pi.id"
        );
        $stmt->execute([$supplierId, $startsOn, $endsOn]);
        return array_map(static fn (array $r): array => [
            'id'        => (int) $r['id'],
            'varsymbol' => $r['varsymbol'],
            // Datum jde až do detailu kontroly — bez něj má sloupec Datum prázdno.
            'doc_date'  => isset($r['doc_date']) ? (string) $r['doc_date'] : null,
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * K3: zaplacené VYDANÉ faktury, jejichž saldo na 311 v DENÍKU není vynulované
     * („doklad říká zaplaceno, ale deník o úhradě neví"). Per doklad:
     *
     *   booked  = Σ(MD − D) řádků 311* z vlastního zápisu faktury (source_type
     *             'invoice', posted, storno platné k asOf dle entry_date protizápisu),
     *   settled = Σ(D − MD) řádků 311* ze zaúčtovaných ÚHRADOVÝCH zápisů dohledatelných
     *             k dokladu: bankovní (invoice_payments.bank_transaction_id → zápis
     *             source_type='bank'; víc dokladů na jedné tx se rozpočítá poměrem
     *             ip.amount) a pokladní (cash_documents.invoice_id / invoice_payment_id
     *             → zápis source_type='cash'),
     *   saldo   = booked − settled.
     *
     * Úhrada bez vazby na deník (mark_paid / ruční platba bez dokladu) settled
     * nezvýší → doklad se objeví v nálezu. Zápočty (source_type='offset') vazbu na
     * doklad nenesou — projeví se jako otevřené saldo, což je pro inventarizační
     * kontrolu žádoucí (člověk ověří). Ruční zápis na 311 se jako vyrovnání počítá
     * jen tehdy, když ho účetní na doklad výslovně navázala
     * ({@see linkedManualSettledSql}). Tolerance
     * |saldo| > 0,50 Kč (haléřová/kurzová zaokrouhlení nehlásíme).
     *
     * Placeholdery jsou v každém CTE zvlášť (žádné `params` CTE): MariaDB 11.8
     * s prepared-statement placeholdery uvnitř CTE odkazovaného přes LEFT JOIN
     * vrací tiše NULL místo joinnutých hodnot (ověřeno reprodukcí při vývoji).
     *
     * Výkon: MariaDB materializuje CTE zvlášť za KAŽDÝ odkaz (ověřeno na EXPLAIN —
     * neplatí tu „spočítá se jednou"). Proto se `bank_credit` čte jen z jediného
     * místa: mapa transakce → doklad se staví napřed v `bank_target` (dvě disjunktní
     * větve) a teprve ta se joinuje na `bank_credit`. Nový odkaz na `bank_credit`
     * nebo `booked` = další plný průchod deníkem. K rozkladu na LATERAL DERIVED viz
     * {@see self::NO_LATERAL_SPLIT}. Bankovní zápisy se berou po idx_je_supplier_source:
     * bez něj optimizer začínal plným průchodem řádků deníku všech firem instalace.
     * Konečnou fakturu proformy dává jediná agregace {@see firstFinalInvoiceSql}.
     *
     * @return list<array{id:int, doc_no:string, partner_name:string, booked:float, settled:float, saldo:float}>
     */
    public function paidInvoicesOpenSaldo(int $supplierId, string $asOf): array
    {
        $sql = self::NO_LATERAL_SPLIT .
            "WITH booked AS (
                -- Předpis ze všech zápisů dokladu včetně skupiny zaúčtování (doklad převzatý
                -- z programu, který účtuje po řádcích). Ruční vyrovnání ji vynechává.
                SELECT de.doc_id AS invoice_id,
                       SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS booked
                  FROM (" . DocumentPostingGroup::entriesSql('invoice', $supplierId) . ") de
                  JOIN journal_entries e ON e.id = de.entry_id
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                 WHERE e.supplier_id = ?
                   AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                   AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                   AND (ca.account_code LIKE '311%' OR COALESCE(pa.account_code, '') LIKE '311%')
                 GROUP BY de.doc_id
            ), bank_credit AS (
                SELECT e.source_id AS bank_transaction_id,
                       SUM(CASE WHEN l.side = 'credit' THEN l.signed_amount ELSE -l.signed_amount END) AS net_credit
                  FROM journal_entries e FORCE INDEX (idx_je_supplier_source)
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                 WHERE e.supplier_id = ? AND e.source_type = 'bank'
                   AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                   AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                   AND (ca.account_code LIKE '311%' OR COALESCE(pa.account_code, '') LIKE '311%')
                 GROUP BY e.source_id
            ), alloc AS (
                SELECT ip.bank_transaction_id, SUM(ip.amount) AS total_alloc
                  FROM invoice_payments ip
                 WHERE ip.supplier_id = ? AND ip.bank_transaction_id IS NOT NULL
                 GROUP BY ip.bank_transaction_id
            ), final_of AS (
                " . self::firstFinalInvoiceSql($supplierId) . "
            ), advance_311 AS (
                " . self::advancePaidOn311Sql($supplierId) . "
            ), advance_draw AS (
                " . self::advanceDrawSql($supplierId) . "
            ), draw_proforma AS (
                SELECT DISTINCT proforma_id FROM advance_draw
            ), draw_final AS (
                SELECT final_id, SUM(drawn) AS drawn FROM advance_draw GROUP BY final_id
            ), bank_target AS (
                -- Mapa bankovní transakce → cílový doklad a podíl úhrady (num/den).
                -- Postavená PŘED sáhnutím na `bank_credit`, aby se deník pro 311
                -- procházel jen jednou: MariaDB materializuje CTE zvlášť za KAŽDÝ
                -- odkaz, takže dřívější dvojice settled_bank + settled_bank_matched
                -- znamenala dva plné průchody týchž řádků.
                --
                -- Větev 1 — úhrada s vazbou invoice_payments; rozpad poměrem
                -- ip.amount / total_alloc, když na jedné transakci visí víc dokladů.
                -- Úhrada proformy se musí započítat FINÁLNÍ faktuře, ne proformě:
                -- proforma sama nemá předpis na 311 (nezakládá pohledávku), takže by
                -- ji `JOIN booked` zahodilo a konečná faktura by svítila jako
                -- neuhrazená, přestože je zaplacená předem. Jen konečné faktuře, ne
                -- DDKP: ten zálohu nevyúčtovává, jen z ní odvádí daň (skupinu s konečnou
                -- fakturou mu dává `doc` níž). Bez konečné faktury úhrada zůstane na
                -- proformě a `JOIN booked` ji zahodí — přijatá záloha na 311 není
                -- nesoulad zaplaceného dokladu, ukazuje ji saldokonto.
                -- Záloha, kterou konečné faktury čerpají odpočtem (`draw_proforma`), zůstává
                -- na proformě: každá faktura dostane jen svůj díl v `draw_final` níž.
                SELECT ip.bank_transaction_id,
                       COALESCE(CASE WHEN dp.proforma_id IS NULL THEN ch.final_id END, ip.invoice_id) AS invoice_id,
                       ip.amount AS num, a.total_alloc AS den
                  FROM invoice_payments ip
                  JOIN alloc a       ON a.bank_transaction_id = ip.bank_transaction_id
                  LEFT JOIN invoices pf ON pf.id = ip.invoice_id
                                       AND pf.supplier_id = ip.supplier_id
                                       AND pf.invoice_type = 'proforma'
                  -- Zálohu čerpanou postupně víc fakturami (milníky) nese jen první z nich,
                  -- shodně se skupinou DDKP v `doc` níž; jinak by se úhrada rozpadla na
                  -- každou konečnou fakturu zvlášť a započetla se vícekrát.
                  LEFT JOIN final_of ch ON ch.proforma_id = pf.id
                  LEFT JOIN draw_proforma dp ON dp.proforma_id = pf.id
                 WHERE ip.supplier_id = ?
                UNION ALL
                -- Větev 2 — úhrady spárované jen přes bank_transactions.matched_invoice_id
                -- (bez invoice_payments vazby) — legacy import / ruční match cizoměnové
                -- platby (např. CZK faktura placená z EUR účtu). Bez tohohle by reálně
                -- vypořádaná faktura (311 v deníku nulové) svítila jako otevřená. Bereme
                -- jen banky nepokryté v `alloc`, ať se úhrada nezapočítá dvakrát — obě
                -- větve jsou tím pádem DISJUNKTNÍ a smí se sečíst jedním SUM.
                -- num/den NULL = bere se celá částka, žádný rozpad.
                SELECT bt.id, bt.matched_invoice_id, NULL, NULL
                  FROM bank_transactions bt
                 WHERE bt.matched_invoice_id IS NOT NULL
                   AND bt.id NOT IN (SELECT bank_transaction_id FROM alloc)
            ), settled_bank AS (
                -- Pořadí operací v rozpadu (net_credit * num / den) je schválně shodné
                -- s původním zápisem — DECIMAL dělení zaokrouhluje, takže přeskupení
                -- na net_credit * (num / den) by hnulo posledním desetinným místem.
                SELECT t.invoice_id,
                       SUM(CASE WHEN t.den IS NULL THEN bc.net_credit
                                ELSE bc.net_credit * t.num / NULLIF(t.den, 0) END) AS settled
                  FROM bank_target t
                  JOIN bank_credit bc ON bc.bank_transaction_id = t.bank_transaction_id
                 GROUP BY t.invoice_id
            ), settled_cash AS (
                SELECT COALESCE(cd.invoice_id, ip.invoice_id) AS invoice_id,
                       SUM(CASE WHEN l.side = 'credit' THEN l.signed_amount ELSE -l.signed_amount END) AS settled
                  FROM cash_documents cd
                  LEFT JOIN invoice_payments ip ON ip.id = cd.invoice_payment_id
                  JOIN journal_entries e ON e.supplier_id = cd.supplier_id
                   AND e.source_type = 'cash' AND e.source_id = cd.id
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                 WHERE cd.supplier_id = ?
                   AND (cd.invoice_id IS NOT NULL OR ip.invoice_id IS NOT NULL)
                   AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                   AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                   AND (ca.account_code LIKE '311%' OR COALESCE(pa.account_code, '') LIKE '311%')
                 GROUP BY COALESCE(cd.invoice_id, ip.invoice_id)
            ), settled_offset AS (
                -- Zápočet proti účtu (invoice_settlements, migrace 1126) — úhrada bez peněz,
                -- na výnosové straně zvolený účet MD / 311 D pod source_type 'settlement'.
                -- Bez něj by kontrola započtenou fakturu hlásila jako otevřené saldo v plné
                -- výši, přestože 311 je vyrovnané.
                SELECT stl.doc_id AS invoice_id,
                       SUM(CASE WHEN l.side = 'credit' THEN l.signed_amount ELSE -l.signed_amount END) AS settled
                  FROM invoice_settlements stl
                  JOIN journal_entries e ON e.supplier_id = stl.supplier_id
                   AND e.source_type = 'settlement' AND e.source_id = stl.id
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                 WHERE stl.supplier_id = ? AND stl.doc_type = 'invoice'
                   AND stl.status = 'confirmed'
                   AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                   AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                   AND (ca.account_code LIKE '311%' OR COALESCE(pa.account_code, '') LIKE '311%')
                 GROUP BY stl.doc_id
            ), settled_imported AS (
                " . self::importedSettlementSql('invoice', $supplierId) . "
            ), settled_gopay AS (
                -- Inkaso z platební brány: GoPay se do banky promítne až SOUHRNNOU výplatou
                -- za celé vyúčtování, takže úhrada JEDNÉ faktury nemá vlastní bankovní pohyb
                -- ani `invoice_payments.bank_transaction_id` — vazbu na doklad nese pohyb
                -- vyúčtování (`gopay_movements.invoice_id`, u vratky `credit_note_id`) a jeho
                -- zápis `source_type='gopay'` (221.x / 311.x). Bez téhle větve hlásila
                -- kontrola každou fakturu placenou kartou jako marked_paid_unposted,
                -- přestože 311 je v deníku vyrovnané.
                SELECT COALESCE(gm.invoice_id, gm.credit_note_id) AS invoice_id,
                       SUM(CASE WHEN l.side = 'credit' THEN l.signed_amount ELSE -l.signed_amount END) AS settled
                  FROM gopay_movements gm
                  JOIN journal_entries e ON e.supplier_id = gm.supplier_id
                   AND e.source_type = 'gopay' AND e.source_id = gm.id
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                 WHERE gm.supplier_id = ?
                   AND (gm.invoice_id IS NOT NULL OR gm.credit_note_id IS NOT NULL)
                   AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                   AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                   AND (ca.account_code LIKE '311%' OR COALESCE(pa.account_code, '') LIKE '311%')
                 GROUP BY COALESCE(gm.invoice_id, gm.credit_note_id)
            ), settled_manual AS (
                " . self::linkedManualSettledSql('invoice', '311', 'credit') . "
            ), doc AS (
                -- Doklad + jeho peněžní vyrovnání; dobropis patří do skupiny svého RODIČE,
                -- po zápočtu k rozvahovému dni do skupiny CÍLE zápočtu (dohoda o zápočtu
                -- s jinou fakturou téhož odběratele, credit_note_offsets.invoice_id).
                -- Zdůvodnění skupiny viz {@see paidPurchasesOpenSaldo} — na výnosové straně
                -- platí zrcadlově (dobropis snižuje pohledávku na 311 i bez pohybu peněz).
                -- DDKP k proformě patří do skupiny konečné faktury téže proformy: jeho
                -- 311 MD / 343 D a její zúčtování DPH ze zálohy se na 311 potkají až spolu.
                SELECT i.id,
                       CASE WHEN i.invoice_type = 'credit_note'
                            THEN COALESCE((
                                SELECT cno.invoice_id FROM credit_note_offsets cno
                                 WHERE cno.doc_type = 'invoice' AND cno.credit_note_id = i.id
                                   AND cno.supplier_id = i.supplier_id AND cno.offset_on <= ?
                            ), i.parent_invoice_id, i.id)
                            WHEN i.invoice_type = 'tax_document' AND i.parent_invoice_id IS NOT NULL
                            THEN COALESCE(CASE WHEN dpp.proforma_id IS NULL THEN ff.final_id END, i.id)
                            ELSE i.id END AS group_id,
                       b.booked,
                       COALESCE(sb.settled, 0) + COALESCE(sc.settled, 0)
                         + COALESCE(so.settled, 0) + COALESCE(sg.settled, 0)
                         + COALESCE(sm.settled, 0) + COALESCE(si.settled, 0)
                         + COALESCE(dfin.drawn, 0) AS settled
                  FROM booked b
                  JOIN invoices i ON i.id = b.invoice_id AND i.supplier_id = ?
                  LEFT JOIN final_of ff ON ff.proforma_id = i.parent_invoice_id
                  LEFT JOIN draw_proforma dpp ON dpp.proforma_id = i.parent_invoice_id
                  LEFT JOIN draw_final dfin ON dfin.final_id = i.id
                  LEFT JOIN settled_bank sb ON sb.invoice_id = i.id
                  LEFT JOIN settled_cash sc ON sc.invoice_id = i.id
                  LEFT JOIN settled_offset so ON so.invoice_id = i.id
                  LEFT JOIN settled_imported si ON si.doc_id = i.id
                  LEFT JOIN settled_gopay sg ON sg.invoice_id = i.id
                  LEFT JOIN settled_manual sm ON sm.doc_id = i.id
            ), grp AS (
                SELECT group_id, SUM(booked) AS booked, SUM(settled) AS settled
                  FROM doc
                 GROUP BY group_id
            )
            SELECT i.id,
                   COALESCE(NULLIF(i.varsymbol, ''), CONCAT('#', i.id)) AS doc_no,
                   i.issue_date AS doc_date,
                   cl.company_name AS partner_name,
                   g.booked,
                   g.settled,
                   g.booked - g.settled AS saldo,
                   CASE WHEN ABS(g.settled) < 0.005 THEN 'marked_paid_unposted' END AS note
              FROM grp g
              JOIN invoices i ON i.id = g.group_id AND i.supplier_id = ?
              JOIN clients cl ON cl.id = i.client_id
             WHERE i.status = 'paid'
               AND (i.paid_at IS NULL OR i.paid_at <= ?)
               -- Úhrada zaúčtovaná až po rozvahovém dni, zdůvodnění viz paidPurchasesOpenSaldo.
               AND NOT (ABS(g.settled) < 0.005 AND EXISTS (
                   SELECT 1 FROM invoice_payments lip
                     JOIN journal_entries le ON le.supplier_id = lip.supplier_id
                      AND le.source_type = 'bank' AND le.source_id = lip.bank_transaction_id
                    WHERE lip.supplier_id = i.supplier_id AND lip.invoice_id = i.id
                      AND le.posted_at IS NOT NULL AND le.reversed_by IS NULL AND le.entry_date > ?
               ))
               -- DDKP bez konečné faktury = čerpání přijaté zálohy, která na 311 čeká na
               -- vyúčtování. Úhradu nese proforma, takže by tu svítil jako nezaplacený.
               AND NOT (i.invoice_type = 'tax_document' AND i.parent_invoice_id IS NOT NULL)
            -- Tolerance 1 Kč — zdůvodnění viz paidPurchasesOpenSaldo.
            HAVING ABS(saldo) > 1.0
             ORDER BY ABS(saldo) DESC, i.id";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            $supplierId, $asOf, $asOf,          // booked
            $supplierId, $asOf, $asOf,          // bank_credit
            $supplierId,                        // alloc
            $supplierId,                        // bank_target
            $supplierId, $asOf, $asOf,          // settled_cash
            $supplierId, $asOf, $asOf,          // settled_offset
            $asOf, $asOf,                       // settled_imported
            $supplierId, $asOf, $asOf,          // settled_gopay
            $supplierId, $asOf, $asOf,          // settled_manual (vazba bez částky)
            $supplierId, $asOf, $asOf,          // settled_manual (rozpad řádků)
            $asOf,                              // doc (cíl zápočtu dobropisu)
            $supplierId,                        // doc
            $supplierId, $asOf, $asOf,          // final SELECT
        ]);
        return array_map(static fn (array $r): array => self::castPaidSaldoRow($r), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * První konečná faktura každé proformy firmy: `proforma_id`, `final_id`. Úhradu proformy
     * i DDKP k ní K3 přiřazuje této faktuře (záloha čerpaná víc fakturami jen té první).
     *
     * Jedna agregace místo závislého poddotazu za každou úhradu a každý DDKP: ten na
     * produkci s neaktuálními statistikami šel po indexu jen na `supplier_id` a za každou
     * úhradu proformy prošel všechny faktury firmy (desítky milionů řádků, 9 až 26 s).
     * Agregace jde po idx_inv_supplier_parent. Bez placeholderů, firma literálem.
     */
    private static function firstFinalInvoiceSql(int $supplierId): string
    {
        // Konečná faktura čerpající víc záloh vazbu dokladu nemá, proformu na ni váže
        // odpočtový řádek ({@see \MyInvoice\Support\Sql\AdvanceDrawSql}).
        return "SELECT lnk.proforma_id, MIN(lnk.final_id) AS final_id
                  FROM (SELECT fin.parent_invoice_id AS proforma_id, fin.id AS final_id
                          FROM invoices fin
                         WHERE fin.supplier_id = {$supplierId} AND fin.parent_invoice_id IS NOT NULL
                           AND fin.invoice_type NOT IN ('proforma', 'tax_document')
                           AND fin.cancelled_at IS NULL
                        UNION ALL
                        SELECT fii.advance_invoice_id, fin.id
                          FROM invoice_items fii
                          JOIN invoices fin ON fin.id = fii.invoice_id
                         WHERE fii.advance_invoice_id IS NOT NULL AND fin.supplier_id = {$supplierId}
                           AND fin.invoice_type = 'invoice' AND fin.cancelled_at IS NULL) lnk
                 GROUP BY lnk.proforma_id";
    }

    /**
     * Proformy firmy, jejichž úhrada (banka nebo pokladna) je zaúčtovaná přímo na 311
     * (`proforma_id`). Jen u nich se záloha na 311 vypořádává čerpáním konečných faktur;
     * záloha přes 324 se na 311 nepotká. Bez placeholderů, firma literálem.
     */
    private static function advancePaidOn311Sql(int $supplierId): string
    {
        $on311 = "JOIN journal_entry_lines l3 ON l3.entry_id = e3.id AND l3.supplier_id = e3.supplier_id AND l3.side = 'credit'
                  JOIN chart_of_accounts ca3 ON ca3.id = l3.account_id
                  LEFT JOIN chart_of_accounts pa3 ON pa3.id = ca3.parent_id";
        $where = "e3.posted_at IS NOT NULL AND e3.reversed_by IS NULL
                  AND (ca3.account_code LIKE '311%' OR COALESCE(pa3.account_code, '') LIKE '311%')";
        return "SELECT ip3.invoice_id AS proforma_id
                  FROM invoice_payments ip3
                  JOIN invoices pf3 ON pf3.id = ip3.invoice_id AND pf3.supplier_id = ip3.supplier_id AND pf3.invoice_type = 'proforma'
                  JOIN journal_entries e3 ON e3.supplier_id = ip3.supplier_id AND e3.source_type = 'bank'
                                         AND e3.source_id = ip3.bank_transaction_id
                  {$on311}
                 WHERE ip3.supplier_id = {$supplierId} AND ip3.bank_transaction_id IS NOT NULL AND {$where}
                UNION
                SELECT ip3.invoice_id
                  FROM cash_documents cd3
                  JOIN invoice_payments ip3 ON ip3.id = cd3.invoice_payment_id AND ip3.supplier_id = cd3.supplier_id
                  JOIN invoices pf3 ON pf3.id = ip3.invoice_id AND pf3.supplier_id = ip3.supplier_id AND pf3.invoice_type = 'proforma'
                  JOIN journal_entries e3 ON e3.supplier_id = cd3.supplier_id AND e3.source_type = 'cash' AND e3.source_id = cd3.id
                  {$on311}
                 WHERE cd3.supplier_id = {$supplierId} AND {$where}";
    }

    /**
     * Čerpání zálohy uhrazené na 311 konečnými fakturami: `final_id`, `proforma_id`, `drawn`
     * (Kč). Faktura s odpočtovými řádky zálohy ubírá jejich základ (daň zálohy z 311 odčerpal
     * daňový doklad k platbě) a k nim odečet úhrady bez DDKP v hlavičce. Čerpá-li zálohu postupně víc faktur
     * (milníky) nebo jedna faktura víc záloh, má tak každá faktura vyrovnaný jen svůj díl;
     * úhrada zálohy a její DDKP pak do skupiny konečné faktury nepatří. Faktura bez odpočtových
     * řádků zálohy (ručně navázaná, převzatá, vyúčtování jen odečtem v hlavičce) sem nepatří,
     * zálohu jí dál přiřadí `final_of`.
     * Vyžaduje CTE `advance_311`. Bez placeholderů, firma literálem.
     */
    private static function advanceDrawSql(int $supplierId): string
    {
        $rate = "CASE WHEN fcur.code = 'CZK' OR f.exchange_rate IS NULL OR f.exchange_rate <= 0 THEN 1 ELSE f.exchange_rate END";
        $deduction = AdvanceDrawSql::deductionLine('pii');
        $parentCzk = AdvanceDrawSql::parentDrawCzk('f', $rate);
        return "SELECT d.final_id, d.proforma_id, SUM(d.drawn) AS drawn
                  FROM (SELECT f.id AS final_id, f.parent_invoice_id AS proforma_id,
                               {$parentCzk} AS drawn
                          FROM advance_311 a3
                          JOIN invoices f ON f.supplier_id = {$supplierId} AND f.parent_invoice_id = a3.proforma_id
                                         AND f.invoice_type = 'invoice' AND f.cancelled_at IS NULL
                          JOIN currencies fcur ON fcur.id = f.currency_id
                        UNION ALL
                        SELECT f.id, pii.advance_invoice_id, ROUND(-SUM(COALESCE(pii.import_tax_base_czk, pii.total_without_vat * {$rate})), 2)
                          FROM advance_311 a3
                          JOIN invoice_items pii ON pii.advance_invoice_id = a3.proforma_id
                          JOIN invoices f ON f.id = pii.invoice_id AND f.supplier_id = {$supplierId}
                                         AND f.invoice_type = 'invoice' AND f.cancelled_at IS NULL
                                         AND pii.advance_invoice_id <> COALESCE(f.parent_invoice_id, 0)
                          JOIN currencies fcur ON fcur.id = f.currency_id
                         WHERE {$deduction}
                         GROUP BY f.id, pii.advance_invoice_id, fcur.code, f.exchange_rate) d
                 WHERE d.drawn > 0.005
                 GROUP BY d.final_id, d.proforma_id";
    }

    /**
     * Zápočet převzatý z jiného programu: `invoice_settlements` s vazbou na převzatý zápis
     * jiného druhu než zápočet (interní doklad Money S3 vyrovnávající víc dokladů, zápis
     * POHODY). Jeho řádky k dokladu nepatří celé ani je nelze rozpočítat, rozpad nese jen
     * zápočet. Do vyrovnání proto jde `amount` zápočtu v Kč (cizí měna kurzem dokladu),
     * stejně jako ho saldokonto bere do poměru úhrady (u vydané faktury přes evidovanou
     * platbu se zdrojem `settlement`). Bankovní a pokladní zápis se nebere: jeho řádky už
     * nese kanál banky či pokladny. Zápočet z MyÚčta (`source_type='settlement'`) čte
     * `settled_offset` z řádků.
     *
     * Výstup `doc_id`, `settled`. Dva placeholdery asOf (datum zápočtu, storno zápisu).
     *
     * @param 'invoice'|'purchase_invoice' $docType
     */
    private static function importedSettlementSql(string $docType, int $supplierId): string
    {
        [$table, $paymentJoin] = $docType === 'invoice'
            ? ['invoices', " JOIN invoice_payments sip ON sip.id = stl.invoice_payment_id AND sip.supplier_id = stl.supplier_id
                              AND sip.source = 'settlement'"]
            : ['purchase_invoices', ''];
        $amount = $docType === 'invoice' ? 'sip.amount' : 'stl.amount';
        $foreign = "ROUND({$amount} * sd.exchange_rate, 2)";
        if ($docType === 'invoice') {
            $foreign = IssuedCzkAmounts::allocationSql('sd', $amount, $foreign);
        }
        return "SELECT stl.doc_id,
                       SUM(CASE WHEN scur.code = 'CZK' OR sd.exchange_rate IS NULL OR sd.exchange_rate <= 0 THEN {$amount}
                                ELSE {$foreign} END) AS settled
                  FROM invoice_settlements stl
                  JOIN {$table} sd ON sd.id = stl.doc_id AND sd.supplier_id = stl.supplier_id
                  JOIN currencies scur ON scur.id = sd.currency_id{$paymentJoin}
                  JOIN journal_entries se ON se.id = stl.journal_entry_id AND se.supplier_id = stl.supplier_id
                  LEFT JOIN journal_entries srev ON srev.id = se.reversed_by
                 WHERE stl.supplier_id = {$supplierId} AND stl.doc_type = '{$docType}'
                   AND se.source_type NOT IN ('settlement', 'bank', 'cash')
                   AND se.posted_at IS NOT NULL AND stl.settled_on <= ?
                   AND (stl.status = 'confirmed' OR srev.entry_date > ?)
                 GROUP BY stl.doc_id";
    }

    /**
     * Vyrovnání ručním zápisem navázaným na doklad nebo rozepsaným na doklady, viz
     * {@see LinkedManualSettlementSql::settledSql}. Šest placeholderů (dvakrát firma, asOf, asOf).
     */
    private static function linkedManualSettledSql(string $docType, string $accountPrefix, string $settleSide): string
    {
        return LinkedManualSettlementSql::settledSql(
            $docType,
            $settleSide,
            LinkedManualSettlementSql::accountPrefixPredicate($accountPrefix),
            includeRevaluation: true,
        );
    }

    /**
     * K3 zrcadlově pro PŘIJATÉ faktury na 321: booked = Σ(D − MD) z předpisu
     * (source_type 'purchase_invoice'), settled = Σ(MD − D) z úhrad — bankovní
     * přes payment_matches.purchase_invoice_id (poměr pm.amount při více
     * dokladech na jedné tx), pokladní přes cash_documents.purchase_invoice_id.
     * Detaily sémantiky viz {@see paidInvoicesOpenSaldo}.
     *
     * Saldo se počítá za **skupinu doklad + navázané dobropisy**, ne za jednotlivý doklad.
     * Opravný doklad nese na 321 opačné znaménko, takže dvojice faktura + dobropis účet
     * vynuluje, i když peníze nikdy netekly (vrácené zboží prostě sníží závazek) — a když
     * dodavatel dobropis proplatí, sedí to taky, protože do skupiny vstupují i obě peněžní
     * vyrovnání. Po dokladech to nešlo spočítat ani jedním směrem: bez dobropisů kontrola
     * hlásila obě strany dvojice v plné výši, s naivním přičtením dobropisu k rodiči zase
     * proplacený dobropis vyrobil záporné saldo. Vazbu nese `parent_purchase_invoice_id`
     * (migrace 1096); skupina se hlásí pod rodičovským dokladem.
     *
     * `note` označí doklad, který je 'paid', ale nemá ŽÁDNOU zaznamenanou úhradu (banka
     * ani pokladna) — typicky ruční „označit jako uhrazené" po zápočtu. To není totéž
     * jako „úhrada nesedí" a účetní to potřebuje v seznamu rozlišit.
     *
     * Výkon viz {@see self::NO_LATERAL_SPLIT}: bez něj tu MariaDB přepočítávala `alloc`
     * za každou přijatou fakturu zvlášť (velká firma 17 s, s ním 0,4 s).
     *
     * @return list<array{id:int, doc_no:string, partner_name:string, booked:float, settled:float, saldo:float, note:?string}>
     */
    public function paidPurchasesOpenSaldo(int $supplierId, string $asOf): array
    {
        $sql = self::NO_LATERAL_SPLIT .
            "WITH booked AS (
                SELECT de.doc_id AS purchase_invoice_id,
                       SUM(CASE WHEN l.side = 'credit' THEN l.signed_amount ELSE -l.signed_amount END) AS booked
                  FROM (" . DocumentPostingGroup::entriesSql('purchase_invoice', $supplierId) . ") de
                  JOIN journal_entries e ON e.id = de.entry_id
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                 WHERE e.supplier_id = ?
                   AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                   AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                   AND (ca.account_code LIKE '321%' OR COALESCE(pa.account_code, '') LIKE '321%')
                 GROUP BY de.doc_id
            ), bank_debit AS (
                SELECT e.source_id AS bank_transaction_id,
                       SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS net_debit
                  FROM journal_entries e FORCE INDEX (idx_je_supplier_source)
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                 WHERE e.supplier_id = ? AND e.source_type IN (" . self::BANK_PAYABLE_SOURCES . ")
                   AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                   AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                   AND (ca.account_code LIKE '321%' OR COALESCE(pa.account_code, '') LIKE '321%')
                 GROUP BY e.source_id
            ), alloc AS (
                SELECT pm.bank_transaction_id, SUM(pm.amount) AS total_alloc
                  FROM payment_matches pm
                 WHERE pm.supplier_id = ? AND pm.purchase_invoice_id IS NOT NULL
                 GROUP BY pm.bank_transaction_id
            ), settled_bank AS (
                SELECT pm.purchase_invoice_id,
                       SUM(bd.net_debit * pm.amount / NULLIF(a.total_alloc, 0)) AS settled
                  FROM payment_matches pm
                  JOIN alloc a      ON a.bank_transaction_id = pm.bank_transaction_id
                  JOIN bank_debit bd ON bd.bank_transaction_id = pm.bank_transaction_id
                 WHERE pm.supplier_id = ? AND pm.purchase_invoice_id IS NOT NULL
                 GROUP BY pm.purchase_invoice_id
            ), settled_cash AS (
                SELECT cd.purchase_invoice_id,
                       SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS settled
                  FROM cash_documents cd
                  JOIN journal_entries e ON e.supplier_id = cd.supplier_id
                   AND e.source_type = 'cash' AND e.source_id = cd.id
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                 WHERE cd.supplier_id = ? AND cd.purchase_invoice_id IS NOT NULL
                   AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                   AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                   AND (ca.account_code LIKE '321%' OR COALESCE(pa.account_code, '') LIKE '321%')
                 GROUP BY cd.purchase_invoice_id
            ), settled_offset AS (
                -- Zápočet proti účtu (invoice_settlements, migrace 1126): úhrada bez peněz,
                -- zápis 321 MD / zvolený účet D pod source_type 'settlement'. Třetí kanál
                -- vedle banky a pokladny — bez něj by kontrola započtenou fakturu hlásila
                -- jako otevřené saldo v plné výši, přestože 321 je vyrovnané.
                SELECT stl.doc_id AS purchase_invoice_id,
                       SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS settled
                  FROM invoice_settlements stl
                  JOIN journal_entries e ON e.supplier_id = stl.supplier_id
                   AND e.source_type = 'settlement' AND e.source_id = stl.id
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                 WHERE stl.supplier_id = ? AND stl.doc_type = 'purchase_invoice'
                   AND stl.status = 'confirmed'
                   AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                   AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                   AND (ca.account_code LIKE '321%' OR COALESCE(pa.account_code, '') LIKE '321%')
                 GROUP BY stl.doc_id
            ), settled_imported AS (
                " . self::importedSettlementSql('purchase_invoice', $supplierId) . "
            ), agreement_debit AS (
                -- Vzájemný zápočet FV↔PF (offset_agreements): JEDEN zápis 321 MD / 311 D
                -- za celou dohodu, ne za položku. Rozpouští se proto poměrem stejně jako
                -- bankovní pohyb rozdělený mezi víc faktur — bez toho by dohoda pokrývající
                -- dvě přijaté faktury přiznala každé z nich celý debet.
                SELECT e.source_id AS agreement_id,
                       SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS net_debit
                  FROM journal_entries e
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                 WHERE e.supplier_id = ? AND e.source_type = 'offset'
                   AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                   AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                   AND (ca.account_code LIKE '321%' OR COALESCE(pa.account_code, '') LIKE '321%')
                 GROUP BY e.source_id
            ), agreement_alloc AS (
                SELECT oi.agreement_id, SUM(oi.amount) AS total_alloc
                  FROM offset_agreement_items oi
                 WHERE oi.supplier_id = ? AND oi.doc_type = 'purchase_invoice'
                 GROUP BY oi.agreement_id
            ), settled_agreement AS (
                SELECT oi.doc_id AS purchase_invoice_id,
                       SUM(ad.net_debit * oi.amount / NULLIF(aa.total_alloc, 0)) AS settled
                  FROM offset_agreement_items oi
                  JOIN agreement_alloc aa ON aa.agreement_id = oi.agreement_id
                  JOIN agreement_debit ad ON ad.agreement_id = oi.agreement_id
                 WHERE oi.supplier_id = ? AND oi.doc_type = 'purchase_invoice'
                 GROUP BY oi.doc_id
            ), settled_advance AS (
                -- ZÁLOHA UHRAZENÁ PŘÍMO NA SALDOKONTNÍ ÚČET (bez 314). Zálohová faktura je
                -- samostatný doklad a výpis se páruje NA NI (variabilní symbol nese ona),
                -- kdežto na 321 visí předpis až konečné faktury. Bez tohohle kanálu se
                -- úhrada a závazek nikdy nepotkají a plně předplacená faktura se hlásí jako
                -- otevřené saldo v plné výši. Zrcadlo SaldoRepository::advanceOnAccountCte.
                --
                -- Podmínka „záloha nemá vlastní předpis na 321\" brání dvojímu započtení:
                -- když účetní zálohu na saldokonto předepsala, vyrovná si ji sama ve své
                -- vlastní skupině a konečná faktura si na ni nesmí sáhnout podruhé.
                --
                -- Konečná faktura s víc zálohami (PurchaseAdvanceLinks) přebírá úhrady všech
                -- svých záloh, proto vazby z linksSql a součet po faktuře.
                SELECT pi.id AS purchase_invoice_id,
                       SUM(COALESCE(sb.settled, 0) + COALESCE(sc.settled, 0) + COALESCE(so.settled, 0)) AS settled
                  FROM purchase_invoices pi
                  JOIN (" . \MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinks::linksSql((string) $supplierId) . ") lnk
                    ON lnk.final_id = pi.id
                  JOIN purchase_invoices adv
                    ON adv.id = lnk.advance_id AND adv.supplier_id = pi.supplier_id
                  LEFT JOIN settled_bank sb ON sb.purchase_invoice_id = adv.id
                  LEFT JOIN settled_cash sc ON sc.purchase_invoice_id = adv.id
                  LEFT JOIN settled_offset so ON so.purchase_invoice_id = adv.id
                 WHERE pi.supplier_id = ?
                   -- Tentýž guard jako `NOT EXISTS (SELECT 1 FROM booked …)`, ale bez
                   -- odkazu na CTE: MariaDB materializuje CTE zvlášť za každý odkaz, a
                   -- `booked` je plný průchod deníkem. Korelovaně na jedno source_id to
                   -- je bodový dotaz přes idx_je_supplier_source. Podmínky musí zůstat
                   -- SHODNÉ s `booked` — jinak se guard rozejde s předpisem, na který
                   -- se ptá (GROUP BY tam vrací řádek právě tehdy, když sem něco padne).
                   AND NOT EXISTS (
                       SELECT 1
                         FROM journal_entries ea
                         JOIN journal_entry_lines la ON la.entry_id = ea.id AND la.supplier_id = ea.supplier_id
                         JOIN chart_of_accounts caa ON caa.id = la.account_id
                         LEFT JOIN chart_of_accounts paa ON paa.id = caa.parent_id
                         LEFT JOIN journal_entries reva ON reva.id = ea.reversed_by
                        WHERE ea.supplier_id = ? AND ea.source_type = 'purchase_invoice'
                          AND ea.source_id = adv.id
                          AND ea.posted_at IS NOT NULL AND ea.entry_date <= ?
                          AND (ea.reversed_by IS NULL OR reva.entry_date > ?)
                          AND (caa.account_code LIKE '321%' OR COALESCE(paa.account_code, '') LIKE '321%')
                   )
                   AND NOT EXISTS (
                       SELECT 1
                         FROM journal_document_postings jdpa
                         JOIN journal_entries ea ON ea.supplier_id = jdpa.supplier_id AND ea.id = jdpa.entry_id
                         JOIN journal_entry_lines la ON la.entry_id = ea.id AND la.supplier_id = ea.supplier_id
                         JOIN chart_of_accounts caa ON caa.id = la.account_id
                         LEFT JOIN chart_of_accounts paa ON paa.id = caa.parent_id
                         LEFT JOIN journal_entries reva ON reva.id = ea.reversed_by
                        WHERE jdpa.supplier_id = {$supplierId} AND jdpa.doc_type = 'purchase_invoice'
                          AND jdpa.doc_id = adv.id AND ea.source_id IS NULL
                          AND ea.posted_at IS NOT NULL AND ea.entry_date <= ?
                          AND (ea.reversed_by IS NULL OR reva.entry_date > ?)
                          AND (caa.account_code LIKE '321%' OR COALESCE(paa.account_code, '') LIKE '321%')
                   )
                 GROUP BY pi.id
            ), settled_manual AS (
                " . self::linkedManualSettledSql('purchase_invoice', '321', 'debit') . "
            ), doc AS (
                -- Doklad = předpis + jeho vlastní peněžní vyrovnání. Dobropis se přiřadí
                -- ke skupině svého RODIČE: opravný doklad nese na 321 opačné znaménko,
                -- takže dvojice účet vynuluje, i když peníze nikdy netekly (vrácené zboží
                -- prostě sníží závazek). Hodnotit každou stranu zvlášť znamenalo hlásit
                -- obě jako otevřené saldo v plné výši, přestože 321 je po nich nula.
                -- Přijatý DDKP k záloze placené na 321 patří do skupiny konečné faktury téže
                -- zálohy (zrcadlo paidInvoicesOpenSaldo): úhradu nese záloha a konečná faktura
                -- ji přebírá přes settled_advance.
                -- Dobropis započtený k rozvahovému dni proti JINÉ faktuře téhož dodavatele
                -- (dohoda o zápočtu, credit_note_offsets.invoice_id) patří do skupiny cíle
                -- zápočtu: tam se jeho 321 MD potká s předpisem, který vyrovnal. Opravovaná
                -- faktura zůstává vyrovnaná svou úhradou.
                SELECT pi.id,
                       CASE WHEN pi.document_kind = 'credit_note'
                            THEN COALESCE((
                                SELECT cno.invoice_id FROM credit_note_offsets cno
                                 WHERE cno.doc_type = 'purchase_invoice' AND cno.credit_note_id = pi.id
                                   AND cno.supplier_id = pi.supplier_id AND cno.offset_on <= ?
                            ), pi.parent_purchase_invoice_id, pi.id)
                            WHEN pi.document_kind = 'tax_document' AND pi.parent_purchase_invoice_id IS NOT NULL
                            THEN COALESCE((
                                SELECT MIN(fin.id) FROM purchase_invoices fin
                                 WHERE fin.supplier_id = pi.supplier_id
                                   AND fin.advance_purchase_invoice_id = pi.parent_purchase_invoice_id
                                   AND fin.document_kind NOT IN ('advance', 'tax_document')
                                   AND fin.cancelled_at IS NULL
                            ), (
                                SELECT MIN(fin.id) FROM purchase_advance_deductions lnk
                                  JOIN purchase_invoices fin ON fin.id = lnk.final_invoice_id
                                 WHERE lnk.supplier_id = pi.supplier_id
                                   AND lnk.advance_invoice_id = pi.parent_purchase_invoice_id
                                   AND lnk.source = '" . \MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinks::SOURCE . "'
                                   AND fin.cancelled_at IS NULL
                            ), pi.id)
                            ELSE pi.id END AS group_id,
                       b.booked,
                       COALESCE(sb.settled, 0) + COALESCE(sc.settled, 0) + COALESCE(so.settled, 0)
                       + COALESCE(sg.settled, 0) + COALESCE(sa.settled, 0)
                       + COALESCE(sm.settled, 0) + COALESCE(si.settled, 0) AS settled
                  FROM booked b
                  JOIN purchase_invoices pi ON pi.id = b.purchase_invoice_id AND pi.supplier_id = ?
                  LEFT JOIN settled_bank sb ON sb.purchase_invoice_id = pi.id
                  LEFT JOIN settled_cash sc ON sc.purchase_invoice_id = pi.id
                  LEFT JOIN settled_offset so ON so.purchase_invoice_id = pi.id
                  LEFT JOIN settled_imported si ON si.doc_id = pi.id
                  LEFT JOIN settled_agreement sg ON sg.purchase_invoice_id = pi.id
                  LEFT JOIN settled_advance sa ON sa.purchase_invoice_id = pi.id
                  LEFT JOIN settled_manual sm ON sm.doc_id = pi.id
            ), grp AS (
                SELECT group_id, SUM(booked) AS booked, SUM(settled) AS settled
                  FROM doc
                 GROUP BY group_id
            )
            SELECT pi.id,
                   COALESCE(NULLIF(pi.vendor_invoice_number, ''), NULLIF(pi.varsymbol, ''), CONCAT('#', pi.id)) AS doc_no,
                   pi.issue_date AS doc_date,
                   cl.company_name AS partner_name,
                   g.booked,
                   g.settled,
                   g.booked - g.settled AS saldo,
                   -- Doklad tvrdí, že je zaplacený, ale žádná úhrada (banka ani pokladna) k němu
                   -- zaznamenaná není — typicky ruční označení po zápočtu. Jiná diagnóza než
                   -- rozdíl v částce, a účetní to v seznamu potřebuje rozlišit.
                   CASE WHEN ABS(g.settled) < 0.005 THEN 'marked_paid_unposted' END AS note
              FROM grp g
              JOIN purchase_invoices pi ON pi.id = g.group_id AND pi.supplier_id = ?
              JOIN clients cl ON cl.id = pi.vendor_id
             WHERE pi.status = 'paid'
               AND (pi.paid_at IS NULL OR pi.paid_at <= ?)
               -- Úhrada zaúčtovaná až po rozvahovém dni, `paid_at` z hlavičky je dřívější (datum
               -- dokladu). K tomu dni byl doklad prostě nezaplacený, úhrada v deníku nechybí.
               AND NOT (ABS(g.settled) < 0.005 AND EXISTS (
                   SELECT 1 FROM payment_matches lpm
                     JOIN journal_entries le ON le.supplier_id = lpm.supplier_id
                      AND le.source_type IN (" . self::BANK_PAYABLE_SOURCES . ") AND le.source_id = lpm.bank_transaction_id
                    WHERE lpm.supplier_id = pi.supplier_id AND lpm.purchase_invoice_id = pi.id
                      AND le.posted_at IS NOT NULL AND le.reversed_by IS NULL AND le.entry_date > ?
               ))
               -- DDKP bez konečné faktury = čerpání poskytnuté zálohy, která na 321 čeká na
               -- vyúčtování; úhradu nese záloha.
               AND NOT (pi.document_kind = 'tax_document' AND pi.parent_purchase_invoice_id IS NOT NULL)
            -- Tolerance 1 Kč: haléřové rozdíly vznikají zaokrouhlením úhrady (banka pošle
            -- 1 637 Kč proti faktuře 1 637,52) a chybějící úhrada to být nemůže. Dřív 0,50 Kč
            -- propouštělo i takové řádky a účetní je musela odbavovat jednu po druhé.
            HAVING ABS(saldo) > 1.0
             ORDER BY ABS(saldo) DESC, pi.id";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            $supplierId, $asOf, $asOf,          // booked
            $supplierId, $asOf, $asOf,          // bank_debit
            $supplierId,                        // alloc
            $supplierId,                        // settled_bank
            $supplierId, $asOf, $asOf,          // settled_cash
            $supplierId, $asOf, $asOf,          // settled_offset
            $asOf, $asOf,                       // settled_imported
            $supplierId, $asOf, $asOf,          // agreement_debit
            $supplierId,                        // agreement_alloc
            $supplierId,                        // settled_agreement
            $supplierId, $supplierId, $asOf, $asOf, // settled_advance (+ guard nad deníkem)
            $asOf, $asOf,                       // settled_advance (guard nad skupinou zaúčtování)
            $supplierId, $asOf, $asOf,          // settled_manual (vazba bez částky)
            $supplierId, $asOf, $asOf,          // settled_manual (rozpad řádků)
            $asOf,                              // doc (cíl zápočtu dobropisu)
            $supplierId,                        // doc
            $supplierId, $asOf, $asOf,          // final SELECT
        ]);
        return array_map(static fn (array $r): array => self::castPaidSaldoRow($r), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Je cizoměnový doklad k datu v deníku vyrovnaný? Čistý pohyb na saldokontním účtu ze
     * zápisů dokladu a bankovních úhrad na něj spárovaných. Platba rozdělená mezi víc dokladů
     * vyjde nenulově, takže odpověď je konzervativní: „ano" znamená doložené vyrovnání.
     *
     * @param 'invoice'|'purchase_invoice'|string $docType
     */
    public function fxDocumentSettledInLedger(int $supplierId, string $docType, int $docId, int $accountId, string $asOf): bool
    {
        [$link, $column] = $docType === 'invoice'
            ? ['invoice_payments', 'invoice_id']
            : ['payment_matches', 'purchase_invoice_id'];
        // Předpis dokladu a jeho bankovní úhrady zvlášť: obě větve jdou bodově přes index zdroje
        // zápisu. Podmínka s OR procházela všechny zápisy firmy za každý doklad.
        $branch = static fn (string $source): string => "SELECT l.side, l.signed_amount
               FROM journal_entries e
               JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
               LEFT JOIN journal_entries rev ON rev.id = e.reversed_by AND rev.supplier_id = e.supplier_id
              WHERE e.supplier_id = ? AND l.account_id = ?
                AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                AND {$source}";
        $stmt = $this->db->pdo()->prepare(
            "SELECT COUNT(*) AS line_count,
                    COALESCE(SUM(CASE WHEN x.side = 'debit' THEN x.signed_amount ELSE -x.signed_amount END), 0) AS balance
               FROM (" . $branch('e.source_type = ? AND e.source_id = ?') . "
                     UNION ALL
                     " . $branch("e.source_type = 'bank' AND e.source_id IN (
                         SELECT bank_transaction_id FROM {$link}
                          WHERE supplier_id = ? AND {$column} = ? AND bank_transaction_id IS NOT NULL)") . ") x"
        );
        $stmt->execute([
            $supplierId, $accountId, $asOf, $asOf, $docType, $docId,
            $supplierId, $accountId, $asOf, $asOf, $supplierId, $docId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return (int) $row['line_count'] > 0 && abs((float) $row['balance']) < 0.005;
    }

    /**
     * K3 (proformy): zálohové PROFORMY označené 'paid', ale na 324 (přijatá záloha) NENÍ
     * v deníku žádné inkaso — přijatá záloha nebyla zaúčtována. Zrcadlo
     * {@see paidInvoicesOpenSaldo} pro zálohové doklady, které nemají účetní PŘEDPIS na
     * 311 (proforma není daňový doklad, money leg jde 221/211/261 MD → 324 D — viz
     * PostingService::buildFromAdvancePayment). „324 bez inkasa" = proforma tvrdí
     * zaplaceno, ale deník o přijaté záloze neví.
     *
     * Vazba inkasa na proformu: invoice_payments.invoice_id (banka) / cash_documents.invoice_id
     * (pokladna). Konzervativně jen EXISTENČNÍ kontrola (žádný 324 kredit navázaný na
     * doklad) — bez dopočtu částky, ať nevznikají falešné poplachy z částečných záloh.
     *
     * Uznává se kredit na účtu přijatých záloh NEBO na saldokontní 311, stejně jako
     * {@see paidAdvancesWithoutBookedPayment} uznává 314 i 321. Záloha inkasovaná na 311
     * je legitimní varianta a deník o ní ví. Firma, která z 311 přešla na 324 a staré roky
     * nechala být, by jinak dostávala nález ke každé proformě z uzavřených let.
     *
     * Uznává se i úhrada převzatá z počátečních stavů
     * ({@see \MyInvoice\Service\Accounting\AdvanceSettlementEvidenceReader::openingReceiptSql()}):
     * ruční úhrada před datem zaúčtovaného a nestornovaného otevíracího zápisu, na který
     * je proforma navázaná a který je nejpozději ke dni kontroly. Zálohu pak v deníku nese
     * zůstatek 324 v počátečních stavech.
     *
     * @return list<array{id:int, doc_no:string, partner_name:string, booked:float, settled:float, saldo:float}>
     */
    /**
     * Účet, na který firma účtuje inkaso přijaté zálohy. Standardně 324, ale firma
     * si ho může přesměrovat kontací `advance.received.collection` — některé účetní
     * 324 nevedou vůbec a platbu zálohy dávají rovnou na pohledávku 311. Kontrola
     * „zaplacená proforma bez závazku ze zálohy“ pak musí hledat tenhle účet, jinak
     * by u takové firmy hlásila jako chybu úplně každou zaplacenou proformu.
     */
    private function advanceReceivedAccount(int $supplierId): string
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT credit_account_code FROM posting_rules
              WHERE rule_key = 'advance.received.collection' AND is_active = 1
                AND (supplier_id = ? OR supplier_id IS NULL)
                AND credit_account_code IS NOT NULL
              ORDER BY supplier_id IS NULL, priority
              LIMIT 1"
        );
        $stmt->execute([$supplierId]);
        $code = $stmt->fetchColumn();

        return is_string($code) && $code !== '' ? $code : '324';
    }

    public function paidProformasWithoutAdvance(int $supplierId, string $asOf): array
    {
        $gross = IssuedCzkAmounts::grossSql('i', 'ROUND(i.total_with_vat, 2)');
        $sql =
            "SELECT i.id,
                    COALESCE(NULLIF(i.varsymbol, ''), CONCAT('#', i.id)) AS doc_no,
                    i.issue_date AS doc_date,
                    cl.company_name AS partner_name,
                    {$gross} AS booked,
                    0 AS settled,
                    {$gross} AS saldo
               FROM invoices i
               JOIN clients cl ON cl.id = i.client_id
              WHERE i.supplier_id = ? AND i.invoice_type = 'proforma' AND i.status = 'paid'
                AND (i.paid_at IS NULL OR i.paid_at <= ?)
                AND NOT EXISTS (
                    SELECT 1 FROM invoice_payments ip
                      JOIN journal_entries e ON e.supplier_id = i.supplier_id
                        AND e.source_type = 'bank' AND e.source_id = ip.bank_transaction_id
                        AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL AND e.entry_date <= ?
                      JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                      JOIN chart_of_accounts ca ON ca.id = l.account_id
                      LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                     WHERE ip.supplier_id = i.supplier_id AND ip.invoice_id = i.id AND l.side = 'credit'
                       AND (ca.account_code LIKE ? OR COALESCE(pa.account_code, '') LIKE ?
                            OR ca.account_code LIKE '311%' OR COALESCE(pa.account_code, '') LIKE '311%')
                )
                AND NOT EXISTS (
                    SELECT 1 FROM cash_documents cd
                      JOIN journal_entries e ON e.supplier_id = cd.supplier_id
                        AND e.source_type = 'cash' AND e.source_id = cd.id
                        AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL AND e.entry_date <= ?
                      JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                      JOIN chart_of_accounts ca ON ca.id = l.account_id
                      LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                     WHERE cd.supplier_id = i.supplier_id AND cd.invoice_id = i.id AND l.side = 'credit'
                       AND (ca.account_code LIKE ? OR COALESCE(pa.account_code, '') LIKE ?
                            OR ca.account_code LIKE '311%' OR COALESCE(pa.account_code, '') LIKE '311%')
                )
                -- Záloha přijatá před otevřením knih: přijatou zálohu nese otevírací zápis
                -- (issue #474), stejná podmínka jako zúčtování a saldokonto 324 (#409).
                AND NOT EXISTS (
                    SELECT 1 FROM invoice_payments op
                     WHERE op.supplier_id = i.supplier_id AND op.invoice_id = i.id
                       AND " . \MyInvoice\Service\Accounting\AdvanceSettlementEvidenceReader::openingReceiptSql('op', 'i', '?') . "
                )
              ORDER BY i.id";
        $adv = $this->advanceReceivedAccount($supplierId) . '%';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$supplierId, $asOf, $asOf, $adv, $adv, $asOf, $adv, $adv, $asOf]);
        return array_map(static fn (array $r): array => self::castPaidSaldoRow($r), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Zaplacená POSKYTNUTÁ záloha (`document_kind='advance'`), ke které v deníku není
     * žádná úhrada na 314 — zrcadlo {@see paidProformasWithoutAdvance} pro přijatou stranu.
     *
     * Zálohová faktura od dodavatele není daňový doklad a nemá účetní PŘEDPIS na 321;
     * do deníku vstupuje až peněžní nohou 314 MD / 221–211 D
     * (PostingService::buildFromAdvancePayment, resp. CashDocumentService). „Záloha
     * zaplacená, ale 314 prázdné" tedy znamená, že doklad tvrdí úhradu, o které deník neví —
     * chybí pohledávka za dodavatelem a uzávěrka by ten rozdíl zabetonovala.
     *
     * Vazba úhrady na zálohu: payment_matches.purchase_invoice_id (banka) /
     * cash_documents.purchase_invoice_id (pokladna). Konzervativně jen EXISTENČNÍ kontrola
     * (žádný debet navázaný na doklad), bez dopočtu částky — částečné zálohy by jinak
     * dělaly falešné poplachy.
     *
     * Uznává se debet na 314 NEBO na saldokontní 321. Účtovat zálohu rovnou na 321 je
     * legitimní varianta — na 321 pak visí předpis konečné faktury a úhrada zálohy ho
     * vyruší, takže deník o penězích ví a saldo sedí (zrcadlo
     * {@see SaldoRepository::advanceOnAccountCte}). Trvat jen na 314 znamenalo hlásit
     * takovou zálohu jako „deník o úhradě neví", přestože o ní ví — jen jinou nohou.
     *
     * @return list<array{id:int, doc_no:string, partner_name:string, booked:float, settled:float, saldo:float}>
     */
    public function paidAdvancesWithoutBookedPayment(int $supplierId, string $asOf): array
    {
        $sql =
            "SELECT p.id,
                    COALESCE(NULLIF(p.vendor_invoice_number, ''), NULLIF(p.varsymbol, ''), CONCAT('#', p.id)) AS doc_no,
                    p.issue_date AS doc_date,
                    cl.company_name AS partner_name,
                    ROUND(p.total_with_vat, 2) AS booked,
                    0 AS settled,
                    ROUND(p.total_with_vat, 2) AS saldo
               FROM purchase_invoices p
               JOIN clients cl ON cl.id = p.vendor_id
              WHERE p.supplier_id = ? AND p.document_kind = 'advance' AND p.status = 'paid'
                AND (p.paid_at IS NULL OR p.paid_at <= ?)
                AND " . OpeningBalanceDocuments::notInOpeningSql('purchase_invoice', 'p') . "
                -- Záloha převzatá z jiného programu, uhrazená před počátečním stavem: platbu
                -- i vyúčtování zaúčtoval zdroj v letech, které MyÚčto nevede.
                AND NOT (" . TakenOverRecord::documentSql('purchase_invoice', 'p') . "
                         AND COALESCE(p.paid_at, p.issue_date) < (SELECT MIN(oe.entry_date) FROM journal_entries oe
                                                                   WHERE oe.supplier_id = p.supplier_id AND oe.source_type = 'opening'))
                -- Banka a vypořádání karty zvlášť: s IN () optimalizátor opustí index podle zdroje zápisu.
                AND NOT EXISTS (
                    SELECT 1 FROM payment_matches pm
                      JOIN journal_entries e ON e.supplier_id = p.supplier_id
                        AND e.source_type = 'bank' AND e.source_id = pm.bank_transaction_id
                        AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL AND e.entry_date <= ?
                      JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                      JOIN chart_of_accounts ca ON ca.id = l.account_id
                      LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                     WHERE pm.supplier_id = p.supplier_id AND pm.purchase_invoice_id = p.id AND l.side = 'debit'
                       AND (ca.account_code LIKE '314%' OR COALESCE(pa.account_code, '') LIKE '314%'
                            OR ca.account_code LIKE '321%' OR COALESCE(pa.account_code, '') LIKE '321%')
                )
                AND NOT EXISTS (
                    SELECT 1 FROM payment_matches pm
                      JOIN journal_entries e ON e.supplier_id = p.supplier_id
                        AND e.source_type = '" . CardSettlementService::SOURCE_SETTLEMENT . "' AND e.source_id = pm.bank_transaction_id
                        AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL AND e.entry_date <= ?
                      JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                      JOIN chart_of_accounts ca ON ca.id = l.account_id
                      LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                     WHERE pm.supplier_id = p.supplier_id AND pm.purchase_invoice_id = p.id AND l.side = 'debit'
                       AND (ca.account_code LIKE '314%' OR COALESCE(pa.account_code, '') LIKE '314%'
                            OR ca.account_code LIKE '321%' OR COALESCE(pa.account_code, '') LIKE '321%')
                )
                AND NOT EXISTS (
                    SELECT 1 FROM cash_documents cd
                      JOIN journal_entries e ON e.supplier_id = cd.supplier_id
                        AND e.source_type = 'cash' AND e.source_id = cd.id
                        AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL AND e.entry_date <= ?
                      JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                      JOIN chart_of_accounts ca ON ca.id = l.account_id
                      LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                     WHERE cd.supplier_id = p.supplier_id AND cd.purchase_invoice_id = p.id AND l.side = 'debit'
                       AND (ca.account_code LIKE '314%' OR COALESCE(pa.account_code, '') LIKE '314%'
                            OR ca.account_code LIKE '321%' OR COALESCE(pa.account_code, '') LIKE '321%')
                )
                AND NOT EXISTS (
                    SELECT 1 FROM invoice_settlements stl
                      JOIN journal_entries e ON e.supplier_id = stl.supplier_id
                        AND e.source_type = 'settlement' AND e.source_id = stl.id
                        AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL AND e.entry_date <= ?
                      JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                      JOIN chart_of_accounts ca ON ca.id = l.account_id
                      LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                     WHERE stl.supplier_id = p.supplier_id AND stl.doc_type = 'purchase_invoice' AND stl.doc_id = p.id AND l.side = 'debit'
                       AND (ca.account_code LIKE '314%' OR COALESCE(pa.account_code, '') LIKE '314%'
                            OR ca.account_code LIKE '321%' OR COALESCE(pa.account_code, '') LIKE '321%')
                )
              ORDER BY p.id";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$supplierId, $asOf, $asOf, $asOf, $asOf, $asOf]);
        return array_map(static fn (array $r): array => self::castPaidSaldoRow($r), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * § 11 odst. 1 písm. b) ZoÚ — účetní doklad musí obsahovat OBSAH účetního případu.
     * Zaúčtované zápisy, které v uzavíraném období popis nemají: částky i účty sedí, ale
     * z deníku nejde poznat, čeho se případ týkal, takže auditní stopa (§ 33a) doloží
     * jen KDY a KOLIK, ne CO.
     *
     * Nové zápisy tímhle projít nemůžou — od 2359ae10 si {@see PostingService} popis
     * dopočítá ze zdrojového dokladu, když ho volající nedodá. Kontrola cílí na HISTORII
     * zaúčtovanou dřív a na zápisy vzniklé mimo aplikaci (import, přímý zásah do DB).
     * Proto se popis nevynucuje při zaúčtování — blokující kontrola by nic nového
     * nezachytila a jen by odmítala existující data.
     *
     * Nález míří na ZÁPIS (`doc_type = journal_entry`), ne na zdrojový doklad: opravuje se
     * popis zápisu v deníku, a část zápisů (uzávěrkové, kurzové, ruční) žádný doklad, na
     * který by šlo odkázat, nemá. Původ zůstává v `note`, aby bylo poznat, odkud zápis je.
     *
     * @return list<array{entry_id:int, doc_type:string, doc_id:int, doc_no:string, partner_name:string, note:string, entry_date:string, booked:float}>
     */
    public function entriesWithoutDescription(int $supplierId, string $rangeFrom, string $rangeTo): array
    {
        $sql =
            "SELECT e.id AS entry_id, e.entry_date, e.source_type, e.source_id,
                    COALESCE(NULLIF(e.document_no, ''), CONCAT('#', e.id)) AS doc_no,
                    COALESCE(ci.company_name, cv.company_name, '') AS partner_name,
                    ROUND(COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE 0 END), 0), 2) AS booked
               FROM journal_entries e
               LEFT JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
               LEFT JOIN invoices i
                      ON e.source_type = 'invoice' AND i.id = e.source_id AND i.supplier_id = e.supplier_id
               LEFT JOIN clients ci ON ci.id = i.client_id
               LEFT JOIN purchase_invoices p
                      ON e.source_type = 'purchase_invoice' AND p.id = e.source_id AND p.supplier_id = e.supplier_id
               LEFT JOIN clients cv ON cv.id = p.vendor_id
              WHERE e.supplier_id = ?
                AND e.posted_at IS NOT NULL
                AND e.reversed_by IS NULL
                AND e.entry_date BETWEEN ? AND ?
                AND (e.description IS NULL OR TRIM(e.description) = '')
              GROUP BY e.id, e.entry_date, e.source_type, e.source_id, doc_no, partner_name
              ORDER BY e.entry_date, e.id";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$supplierId, $rangeFrom, $rangeTo]);

        return array_map(static fn (array $r): array => [
            'entry_id'     => (int) $r['entry_id'],
            'doc_type'     => 'journal_entry',
            'doc_id'       => (int) $r['entry_id'],
            'doc_no'       => (string) $r['doc_no'],
            'partner_name' => (string) ($r['partner_name'] ?? ''),
            'note'         => (string) $r['source_type'],
            'entry_date'   => (string) $r['entry_date'],
            'booked'       => (float) $r['booked'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * Stornovaný doklad, jehož zápis je v deníku pořád AKTIVNÍ (posted, nestornovaný)
     * a spadá do uzavíraného období. Účetnictví se řídí deníkem, takže takový doklad
     * nese náklad/výnos a saldokonto, přestože evidence tvrdí, že neexistuje — knihy
     * a doklady si přímo protiřečí a uzávěrka by ten rozpor zabetonovala.
     *
     * Vzniká stornem, které neprošlo přes DocumentJournalSync::onCancel (import,
     * přímý zásah do DB, migrace dat) — aplikační cesta protizápis vždy vytvoří,
     * a u zavřeného období ho PostingService::reverse posune do otevřeného data.
     *
     * Řeší se buď vrácením dokladu ze storna (když je zápis správný), nebo stornem
     * zápisu protizápisem v otevřeném období (když je správné storno).
     *
     * Zrcadlí JournalIntegrityService::TYPE_CANCELLED_WITH_ENTRY, ale omezeně na
     * uzavírané období — noční job kontroluje celý deník bez ohledu na období.
     *
     * @return list<array{id:int, doc_no:string, partner_name:string, source_type:string, entry_id:int, booked:float}>
     */
    public function cancelledDocumentsWithActiveEntry(int $supplierId, string $rangeFrom, string $rangeTo): array
    {
        $sql =
            "SELECT d.id, d.doc_no, d.partner_name, d.source_type, e.id AS entry_id,
                    ROUND(COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE 0 END), 0), 2) AS booked
               FROM (
                   SELECT 'invoice' AS source_type, i.id, i.supplier_id,
                          COALESCE(NULLIF(i.varsymbol, ''), CONCAT('#', i.id)) AS doc_no,
                          cl.company_name AS partner_name
                     FROM invoices i
                     LEFT JOIN clients cl ON cl.id = i.client_id
                    WHERE i.supplier_id = ? AND i.status = 'cancelled'
                   UNION ALL
                   SELECT 'purchase_invoice', p.id, p.supplier_id,
                          COALESCE(NULLIF(p.vendor_invoice_number, ''), CONCAT('#', p.id)),
                          cv.company_name
                     FROM purchase_invoices p
                     LEFT JOIN clients cv ON cv.id = p.vendor_id
                    WHERE p.supplier_id = ? AND p.status = 'cancelled'
               ) d
               JOIN journal_entries e
                 ON e.supplier_id = d.supplier_id AND e.source_type = d.source_type AND e.source_id = d.id
               LEFT JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
              WHERE e.posted_at IS NOT NULL
                AND e.reversed_by IS NULL
                AND e.entry_date BETWEEN ? AND ?
              GROUP BY d.id, d.doc_no, d.partner_name, d.source_type, e.id
              ORDER BY e.entry_date, e.id";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$supplierId, $supplierId, $rangeFrom, $rangeTo]);
        return array_map(static fn (array $r): array => [
            'id'           => (int) $r['id'],
            'doc_no'       => (string) $r['doc_no'],
            'partner_name' => (string) ($r['partner_name'] ?? ''),
            'source_type'  => (string) $r['source_type'],
            'entry_id'     => (int) $r['entry_id'],
            'booked'       => (float) $r['booked'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * K3 (opačný směr): vystavené doklady neoznačené jako paid, které evidované úhrady kryjí
     * celé a jejichž úhrada je V DENÍKU na saldokontním účtu (FV 311 / FP 321). Signalizuje
     * neaktualizovaný stav dokladu (platba zaúčtovaná, status nedotažen). Částečně uhrazený
     * doklad se nehlásí, jeho stav je správně. DDKP pohledávku nenese.
     *
     * @return list<array{id:int, doc_no:string, partner_name:string, booked:float}>
     */
    public function settledButUnpaidInvoices(int $supplierId, string $asOf): array
    {
        $sql =
            "SELECT i.id,
                    COALESCE(NULLIF(i.varsymbol, ''), CONCAT('#', i.id)) AS doc_no,
                    i.issue_date AS doc_date,
                    cl.company_name AS partner_name,
                    bk.booked
               FROM invoices i
               JOIN clients cl ON cl.id = i.client_id
               JOIN (
                    SELECT de.doc_id AS invoice_id,
                           SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS booked
                      FROM (" . DocumentPostingGroup::entriesSql('invoice', $supplierId) . ") de
                      JOIN journal_entries e ON e.id = de.entry_id
                      JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                      JOIN chart_of_accounts ca ON ca.id = l.account_id
                      LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                     WHERE e.supplier_id = ?
                       AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL AND e.entry_date <= ?
                       AND (ca.account_code LIKE '311%' OR COALESCE(pa.account_code, '') LIKE '311%')
                     GROUP BY de.doc_id
               ) bk ON bk.invoice_id = i.id
              WHERE i.supplier_id = ? AND i.status IN ('issued', 'sent', 'reminded') AND i.invoice_type <> 'tax_document'
                AND ABS(i.amount_to_pay) - " . IssuedSettledExpr::paid('i') . " <= 0.05
                AND (
                    EXISTS (
                        SELECT 1 FROM invoice_payments ip
                          JOIN journal_entries e ON e.supplier_id = i.supplier_id
                            AND e.source_type = 'bank' AND e.source_id = ip.bank_transaction_id
                            AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL AND e.entry_date <= ?
                          JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                          JOIN chart_of_accounts ca ON ca.id = l.account_id
                          LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                         WHERE ip.supplier_id = i.supplier_id AND ip.invoice_id = i.id AND l.side = 'credit'
                           AND (ca.account_code LIKE '311%' OR COALESCE(pa.account_code, '') LIKE '311%')
                    )
                    OR EXISTS (
                        SELECT 1 FROM cash_documents cd
                          JOIN journal_entries e ON e.supplier_id = cd.supplier_id
                            AND e.source_type = 'cash' AND e.source_id = cd.id
                            AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL AND e.entry_date <= ?
                          JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                          JOIN chart_of_accounts ca ON ca.id = l.account_id
                          LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                         WHERE cd.supplier_id = i.supplier_id AND cd.invoice_id = i.id AND l.side = 'credit'
                           AND (ca.account_code LIKE '311%' OR COALESCE(pa.account_code, '') LIKE '311%')
                    )
                )
              ORDER BY i.id";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$supplierId, $asOf, $supplierId, $asOf, $asOf]);
        return array_map(static fn (array $r): array => [
            'id'           => (int) $r['id'],
            'doc_no'       => (string) $r['doc_no'],
            'partner_name' => (string) $r['partner_name'],
            'booked'       => round((float) $r['booked'], 2),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * K3 (opačný směr, přijaté): purchase_invoices 'received'/'booked' (stav 'sent' přijaté doklady
     * nemají) plně uhrazené, s úhradou na 321 v deníku (banka přes payment_matches, pokladna přes
     * cash_documents). Viz {@see settledButUnpaidInvoices}.
     *
     * @return list<array{id:int, doc_no:string, partner_name:string, booked:float}>
     */
    public function settledButUnpaidPurchases(int $supplierId, string $asOf): array
    {
        $sql =
            "SELECT pi.id,
                    COALESCE(NULLIF(pi.vendor_invoice_number, ''), NULLIF(pi.varsymbol, ''), CONCAT('#', pi.id)) AS doc_no,
                    cl.company_name AS partner_name,
                    bk.booked
               FROM purchase_invoices pi
               JOIN clients cl ON cl.id = pi.vendor_id
               JOIN (
                    SELECT de.doc_id AS purchase_invoice_id,
                           SUM(CASE WHEN l.side = 'credit' THEN l.signed_amount ELSE -l.signed_amount END) AS booked
                      FROM (" . DocumentPostingGroup::entriesSql('purchase_invoice', $supplierId) . ") de
                      JOIN journal_entries e ON e.id = de.entry_id
                      JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                      JOIN chart_of_accounts ca ON ca.id = l.account_id
                      LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                     WHERE e.supplier_id = ?
                       AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL AND e.entry_date <= ?
                       AND (ca.account_code LIKE '321%' OR COALESCE(pa.account_code, '') LIKE '321%')
                     GROUP BY de.doc_id
               ) bk ON bk.purchase_invoice_id = pi.id
              WHERE pi.supplier_id = ? AND pi.status IN ('received', 'booked') AND pi.document_kind <> 'tax_document'
                AND (" . PurchaseSettledExpr::remaining('pi') . ") * SIGN(pi.amount_to_pay) <= 0.05
                AND (
                    EXISTS (
                        SELECT 1 FROM payment_matches pm
                          JOIN journal_entries e ON e.supplier_id = pi.supplier_id
                            AND e.source_type = 'bank' AND e.source_id = pm.bank_transaction_id
                            AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL AND e.entry_date <= ?
                          JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                          JOIN chart_of_accounts ca ON ca.id = l.account_id
                          LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                         WHERE pm.supplier_id = pi.supplier_id AND pm.purchase_invoice_id = pi.id AND l.side = 'debit'
                           AND (ca.account_code LIKE '321%' OR COALESCE(pa.account_code, '') LIKE '321%')
                    )
                    OR EXISTS (
                        SELECT 1 FROM cash_documents cd
                          JOIN journal_entries e ON e.supplier_id = cd.supplier_id
                            AND e.source_type = 'cash' AND e.source_id = cd.id
                            AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL AND e.entry_date <= ?
                          JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                          JOIN chart_of_accounts ca ON ca.id = l.account_id
                          LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                         WHERE cd.supplier_id = pi.supplier_id AND cd.purchase_invoice_id = pi.id AND l.side = 'debit'
                           AND (ca.account_code LIKE '321%' OR COALESCE(pa.account_code, '') LIKE '321%')
                    )
                )
              ORDER BY pi.id";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$supplierId, $asOf, $supplierId, $asOf, $asOf]);
        return array_map(static fn (array $r): array => [
            'id'           => (int) $r['id'],
            'doc_no'       => (string) $r['doc_no'],
            'partner_name' => (string) $r['partner_name'],
            'booked'       => round((float) $r['booked'], 2),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Realizovaný kurzový rozdíl NEZAÚČTOVANÝ na 563/663 (audit 2026-07 — VF 2405007).
     * Cizoměnové PLNĚ zaplacené doklady (FV 311 / FP 321), jejichž úhrada vypořádala
     * pohledávku/závazek JINÝM kurzem než doklad, takže na saldokontním účtu zůstal
     * reziduální rozdíl, který NEBYL přeúčtován na 563 (kurzová ztráta) / 663 (kurzový
     * zisk). Reziduum = booked (311/321 z předpisu) − settled (311/321 z úhrad) shodně
     * s {@see paidInvoicesOpenSaldo} — ale JEN pro řádky v cizí měně (currency_code <>
     * 'CZK').
     *
     * Odlišení od NEREALIZOVANÝCH rozdílů k rozvahovému dni ({@see openFxItems} / krok
     * fx_revaluation): sem patří jen doklady se statusem 'paid' k asOf — realizovaný,
     * uzavřený případ, ne otevřená položka.
     *
     * Ne-dvojité hlášení (guard): doklad, jehož úhradový (bankovní/pokladní) zápis už
     * NESE řádek 563/663 „pro tuto úhradu" (auto-B6 v {@see BankPostingService} nebo
     * ruční korekce v úhradovém dokladu), se vynechá — kurzový výsledek je zaúčtovaný.
     * Ruční korekce SAMOSTATNÝM zápisem (manual 311/663) se k dokladu přes deník
     * nedohledá (řádky deníku nemají partnera) → takový doklad tu zůstane, stejně jako
     * u {@see paidInvoicesOpenSaldo}; to je záměrně konzervativní (účetní ověří).
     *
     * Tolerance |residual| > 0,50 Kč. Placeholdery po CTE zvlášť (viz poznámka u
     * {@see paidInvoicesOpenSaldo}).
     *
     * @return list<array{id:int, doc_type:'invoice'|'purchase_invoice', doc_no:string,
     *                    partner:string, residual:float, currency:string}>
     */
    public function realizedFxUnbooked(int $supplierId, string $asOf): array
    {
        $rows = array_merge(
            $this->realizedFxIssuedUnbooked($supplierId, $asOf),
            $this->realizedFxReceivedUnbooked($supplierId, $asOf),
        );
        usort($rows, static fn (array $a, array $b): int => abs($b['residual']) <=> abs($a['residual']) ?: $a['id'] <=> $b['id']);
        return $rows;
    }

    /**
     * FV na 311 — realizovaný kurzový rozdíl nezaúčtovaný. Struktura shodná s
     * {@see paidInvoicesOpenSaldo}, navíc cizoměnový filtr + guard 563/663.
     *
     * @return list<array{id:int, doc_type:'invoice', doc_no:string, partner:string, residual:float, currency:string}>
     */
    private function realizedFxIssuedUnbooked(int $supplierId, string $asOf): array
    {
        $sql = self::NO_LATERAL_SPLIT .
            "WITH booked AS (
                SELECT e.source_id AS invoice_id,
                       SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS booked,
                       MAX(l.currency_code) AS currency
                  FROM journal_entries e
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                 WHERE e.supplier_id = ? AND e.source_type = 'invoice'
                   AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                   AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                   AND (ca.account_code LIKE '311%' OR COALESCE(pa.account_code, '') LIKE '311%')
                   AND l.currency_code IS NOT NULL AND l.currency_code <> 'CZK'
                 GROUP BY e.source_id
            ), bank_credit AS (
                SELECT e.source_id AS bank_transaction_id,
                       SUM(CASE WHEN l.side = 'credit' THEN l.signed_amount ELSE -l.signed_amount END) AS net_credit
                  FROM journal_entries e FORCE INDEX (idx_je_supplier_source)
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                 WHERE e.supplier_id = ? AND e.source_type = 'bank'
                   AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                   AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                   AND (ca.account_code LIKE '311%' OR COALESCE(pa.account_code, '') LIKE '311%')
                 GROUP BY e.source_id
            ), alloc AS (
                SELECT ip.bank_transaction_id, SUM(ip.amount) AS total_alloc
                  FROM invoice_payments ip
                 WHERE ip.supplier_id = ? AND ip.bank_transaction_id IS NOT NULL
                 GROUP BY ip.bank_transaction_id
            ), settled_bank AS (
                SELECT ip.invoice_id,
                       SUM(bc.net_credit * ip.amount / NULLIF(a.total_alloc, 0)) AS settled
                  FROM invoice_payments ip
                  JOIN alloc a       ON a.bank_transaction_id = ip.bank_transaction_id
                  JOIN bank_credit bc ON bc.bank_transaction_id = ip.bank_transaction_id
                 WHERE ip.supplier_id = ?
                 GROUP BY ip.invoice_id
            ), settled_cash AS (
                SELECT COALESCE(cd.invoice_id, ip.invoice_id) AS invoice_id,
                       SUM(CASE WHEN l.side = 'credit' THEN l.signed_amount ELSE -l.signed_amount END) AS settled
                  FROM cash_documents cd
                  LEFT JOIN invoice_payments ip ON ip.id = cd.invoice_payment_id
                  JOIN journal_entries e ON e.supplier_id = cd.supplier_id
                   AND e.source_type = 'cash' AND e.source_id = cd.id
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                 WHERE cd.supplier_id = ?
                   AND (cd.invoice_id IS NOT NULL OR ip.invoice_id IS NOT NULL)
                   AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                   AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                   AND (ca.account_code LIKE '311%' OR COALESCE(pa.account_code, '') LIKE '311%')
                 GROUP BY COALESCE(cd.invoice_id, ip.invoice_id)
            ), fx_booked AS (
                SELECT ip.invoice_id
                  FROM invoice_payments ip
                  JOIN journal_entries e ON e.supplier_id = ?
                   AND e.source_type = 'bank' AND e.source_id = ip.bank_transaction_id
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                 WHERE ip.supplier_id = ? AND ip.bank_transaction_id IS NOT NULL
                   AND (ca.account_code LIKE '563%' OR ca.account_code LIKE '663%'
                        OR COALESCE(pa.account_code, '') LIKE '563%' OR COALESCE(pa.account_code, '') LIKE '663%')
                 UNION
                SELECT COALESCE(cd.invoice_id, ip.invoice_id) AS invoice_id
                  FROM cash_documents cd
                  LEFT JOIN invoice_payments ip ON ip.id = cd.invoice_payment_id
                  JOIN journal_entries e ON e.supplier_id = cd.supplier_id
                   AND e.source_type = 'cash' AND e.source_id = cd.id
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                 WHERE cd.supplier_id = ? AND (cd.invoice_id IS NOT NULL OR ip.invoice_id IS NOT NULL)
                   AND (ca.account_code LIKE '563%' OR ca.account_code LIKE '663%'
                        OR COALESCE(pa.account_code, '') LIKE '563%' OR COALESCE(pa.account_code, '') LIKE '663%')
            )
            SELECT i.id,
                   COALESCE(NULLIF(i.varsymbol, ''), CONCAT('#', i.id)) AS doc_no,
                   i.issue_date AS doc_date,
                   cl.company_name AS partner,
                   b.currency,
                   b.booked - (COALESCE(sb.settled, 0) + COALESCE(sc.settled, 0)) AS residual
              FROM booked b
              JOIN invoices i ON i.id = b.invoice_id AND i.supplier_id = ?
              JOIN clients cl ON cl.id = i.client_id
              LEFT JOIN settled_bank sb ON sb.invoice_id = i.id
              LEFT JOIN settled_cash sc ON sc.invoice_id = i.id
              LEFT JOIN fx_booked fb ON fb.invoice_id = i.id
             WHERE i.status = 'paid'
               AND (i.paid_at IS NULL OR i.paid_at <= ?)
               AND fb.invoice_id IS NULL
               -- Zbytek na saldokontu je kurzovým rozdílem JEN tehdy, když úhrada
               -- vůbec zaúčtovaná je. Bez téhle podmínky se sem dostal doklad
               -- s NEZAÚČTOVANOU platbou, u kterého zbytek == celá faktura:
               -- doklad hlásil kurzový rozdíl ve výši celé
               -- své hodnoty. Ten případ hlásí kontrola otevřeného salda, a to
               -- správně; tady by svedl k zaúčtování celé faktury do 563/663.
               AND (COALESCE(sb.settled, 0) + COALESCE(sc.settled, 0)) <> 0
            HAVING ABS(residual) > 0.5
             ORDER BY ABS(residual) DESC, i.id";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            $supplierId, $asOf, $asOf,          // booked
            $supplierId, $asOf, $asOf,          // bank_credit
            $supplierId,                        // alloc
            $supplierId,                        // settled_bank
            $supplierId, $asOf, $asOf,          // settled_cash
            $supplierId, $supplierId,           // fx_booked bank
            $supplierId,                        // fx_booked cash
            $supplierId, $asOf,                 // final SELECT
        ]);
        return array_map(static fn (array $r): array => self::castFxRow($r, 'invoice'), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * FP na 321 — zrcadlově k {@see realizedFxIssuedUnbooked} (payment_matches, 321,
     * vendor). Struktura shodná s {@see paidPurchasesOpenSaldo} + cizoměnový filtr a guard.
     *
     * @return list<array{id:int, doc_type:'purchase_invoice', doc_no:string, partner:string, residual:float, currency:string}>
     */
    private function realizedFxReceivedUnbooked(int $supplierId, string $asOf): array
    {
        $sql = self::NO_LATERAL_SPLIT .
            "WITH booked AS (
                SELECT e.source_id AS purchase_invoice_id,
                       SUM(CASE WHEN l.side = 'credit' THEN l.signed_amount ELSE -l.signed_amount END) AS booked,
                       MAX(l.currency_code) AS currency
                  FROM journal_entries e
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                 WHERE e.supplier_id = ? AND e.source_type = 'purchase_invoice'
                   AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                   AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                   AND (ca.account_code LIKE '321%' OR COALESCE(pa.account_code, '') LIKE '321%')
                   AND l.currency_code IS NOT NULL AND l.currency_code <> 'CZK'
                 GROUP BY e.source_id
            ), bank_debit AS (
                SELECT e.source_id AS bank_transaction_id,
                       SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS net_debit
                  FROM journal_entries e FORCE INDEX (idx_je_supplier_source)
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                 WHERE e.supplier_id = ? AND e.source_type IN (" . self::BANK_PAYABLE_SOURCES . ")
                   AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                   AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                   AND (ca.account_code LIKE '321%' OR COALESCE(pa.account_code, '') LIKE '321%')
                 GROUP BY e.source_id
            ), alloc AS (
                SELECT pm.bank_transaction_id, SUM(pm.amount) AS total_alloc
                  FROM payment_matches pm
                 WHERE pm.supplier_id = ? AND pm.purchase_invoice_id IS NOT NULL
                 GROUP BY pm.bank_transaction_id
            ), settled_bank AS (
                SELECT pm.purchase_invoice_id,
                       SUM(bd.net_debit * pm.amount / NULLIF(a.total_alloc, 0)) AS settled
                  FROM payment_matches pm
                  JOIN alloc a      ON a.bank_transaction_id = pm.bank_transaction_id
                  JOIN bank_debit bd ON bd.bank_transaction_id = pm.bank_transaction_id
                 WHERE pm.supplier_id = ? AND pm.purchase_invoice_id IS NOT NULL
                 GROUP BY pm.purchase_invoice_id
            ), settled_cash AS (
                SELECT cd.purchase_invoice_id,
                       SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS settled
                  FROM cash_documents cd
                  JOIN journal_entries e ON e.supplier_id = cd.supplier_id
                   AND e.source_type = 'cash' AND e.source_id = cd.id
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                  LEFT JOIN journal_entries rev ON rev.id = e.reversed_by
                 WHERE cd.supplier_id = ? AND cd.purchase_invoice_id IS NOT NULL
                   AND e.posted_at IS NOT NULL AND e.entry_date <= ?
                   AND (e.reversed_by IS NULL OR rev.entry_date > ?)
                   AND (ca.account_code LIKE '321%' OR COALESCE(pa.account_code, '') LIKE '321%')
                 GROUP BY cd.purchase_invoice_id
            ), fx_booked AS (
                SELECT pm.purchase_invoice_id
                  FROM payment_matches pm
                  JOIN journal_entries e ON e.supplier_id = ?
                   AND e.source_type IN (" . self::BANK_PAYABLE_SOURCES . ") AND e.source_id = pm.bank_transaction_id
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                 WHERE pm.supplier_id = ? AND pm.purchase_invoice_id IS NOT NULL
                   AND (ca.account_code LIKE '563%' OR ca.account_code LIKE '663%'
                        OR COALESCE(pa.account_code, '') LIKE '563%' OR COALESCE(pa.account_code, '') LIKE '663%')
                 UNION
                SELECT cd.purchase_invoice_id
                  FROM cash_documents cd
                  JOIN journal_entries e ON e.supplier_id = cd.supplier_id
                   AND e.source_type = 'cash' AND e.source_id = cd.id
                  JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                  JOIN chart_of_accounts ca ON ca.id = l.account_id
                  LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                 WHERE cd.supplier_id = ? AND cd.purchase_invoice_id IS NOT NULL
                   AND (ca.account_code LIKE '563%' OR ca.account_code LIKE '663%'
                        OR COALESCE(pa.account_code, '') LIKE '563%' OR COALESCE(pa.account_code, '') LIKE '663%')
            )
            SELECT pi.id,
                   COALESCE(NULLIF(pi.vendor_invoice_number, ''), NULLIF(pi.varsymbol, ''), CONCAT('#', pi.id)) AS doc_no,
                   pi.issue_date AS doc_date,
                   cl.company_name AS partner,
                   b.currency,
                   b.booked - (COALESCE(sb.settled, 0) + COALESCE(sc.settled, 0)) AS residual
              FROM booked b
              JOIN purchase_invoices pi ON pi.id = b.purchase_invoice_id AND pi.supplier_id = ?
              JOIN clients cl ON cl.id = pi.vendor_id
              LEFT JOIN settled_bank sb ON sb.purchase_invoice_id = pi.id
              LEFT JOIN settled_cash sc ON sc.purchase_invoice_id = pi.id
              LEFT JOIN fx_booked fb ON fb.purchase_invoice_id = pi.id
             WHERE pi.status = 'paid'
               AND (pi.paid_at IS NULL OR pi.paid_at <= ?)
               AND fb.purchase_invoice_id IS NULL
               -- Zbytek na saldokontu je kurzovým rozdílem JEN tehdy, když úhrada
               -- vůbec zaúčtovaná je. Bez téhle podmínky se sem dostal doklad
               -- s NEZAÚČTOVANOU platbou, u kterého zbytek == celá faktura:
               -- doklad hlásil kurzový rozdíl ve výši celé
               -- své hodnoty. Ten případ hlásí kontrola otevřeného salda, a to
               -- správně; tady by svedl k zaúčtování celé faktury do 563/663.
               AND (COALESCE(sb.settled, 0) + COALESCE(sc.settled, 0)) <> 0
            HAVING ABS(residual) > 0.5
             ORDER BY ABS(residual) DESC, pi.id";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            $supplierId, $asOf, $asOf,          // booked
            $supplierId, $asOf, $asOf,          // bank_debit
            $supplierId,                        // alloc
            $supplierId,                        // settled_bank
            $supplierId, $asOf, $asOf,          // settled_cash
            $supplierId, $supplierId,           // fx_booked bank
            $supplierId,                        // fx_booked cash
            $supplierId, $asOf,                 // final SELECT
        ]);
        return array_map(static fn (array $r): array => self::castFxRow($r, 'purchase_invoice'), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param array<string,mixed> $r
     * @param 'invoice'|'purchase_invoice' $docType
     * @return array{id:int, doc_type:'invoice'|'purchase_invoice', doc_no:string, partner:string, residual:float, currency:string}
     */
    private static function castFxRow(array $r, string $docType): array
    {
        return [
            'id'       => (int) $r['id'],
            'doc_type' => $docType,
            'doc_no'   => (string) $r['doc_no'],
            'doc_date' => isset($r['doc_date']) ? (string) $r['doc_date'] : null,
            'partner'  => (string) $r['partner'],
            'residual' => round((float) $r['residual'], 2),
            // Zbytek na saldokontu je v KORUNÁCH — je to rozdíl dvou korunových
            // přepočtů. Vydávat ho v měně dokladu znamenalo psát u částky 4 365,00
            // jednotku EUR, přestože jde o koruny.
            'currency' => 'CZK',
            'doc_currency' => (string) $r['currency'],
        ];
    }

    /**
     * @param array<string,mixed> $r
     * @return array{id:int, doc_no:string, partner_name:string, booked:float, settled:float, saldo:float}
     */
    /**
     * Které z dokladů mají víc evidovaných úhrad než částku k úhradě (o víc než korunu). Odliší
     * přeplacenou fakturu od záporného salda, které nechal neproplacený dobropis ve skupině dokladu.
     *
     * @param 'invoice'|'purchase_invoice' $docType
     * @param list<int> $ids
     * @return array<int,true>
     */
    public function overpaidAmong(int $supplierId, string $docType, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', array_map('intval', $chunk));
            $stmt = $this->db->pdo()->prepare($docType === 'invoice'
                ? "SELECT d.id FROM invoices d
                     JOIN invoice_payments p ON p.invoice_id = d.id AND p.supplier_id = d.supplier_id
                    WHERE d.supplier_id = ? AND d.id IN ({$in}) AND d.amount_to_pay > 0
                      AND NOT " . \MyInvoice\Support\Sql\PurchaseSettledExpr::paidFromForeignAccount('invoice_payments', 'invoice_id', 'd') . "
                    GROUP BY d.id, d.amount_to_pay HAVING SUM(p.amount) > d.amount_to_pay + 1"
                : "SELECT d.id FROM purchase_invoices d
                     JOIN currencies cur ON cur.id = d.currency_id
                    WHERE d.supplier_id = ? AND d.id IN ({$in}) AND " . \MyInvoice\Support\Sql\PurchaseSettledExpr::overpaidCondition('d', 'cur.code'));
            $stmt->execute([$supplierId]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $out[(int) $id] = true;
            }
        }
        return $out;
    }

    private static function castPaidSaldoRow(array $r): array
    {
        return [
            'id'           => (int) $r['id'],
            'doc_no'       => (string) $r['doc_no'],
            // Bez data nejde nález zařadit v čase a účetní musí každý řádek dohledávat
            // ručně — sloupec Datum v detailu kontroly zůstával prázdný.
            'doc_date'     => isset($r['doc_date']) ? (string) $r['doc_date'] : null,
            'partner_name' => (string) $r['partner_name'],
            'booked'       => round((float) $r['booked'], 2),
            'settled'      => round((float) $r['settled'], 2),
            'saldo'        => round((float) $r['saldo'], 2),
            // Kód nálezu, ne hotová věta: klient ho překládá (`checks.issue.*`), stejně
            // jako u kontroly spárovaných plateb. Diagnóza „doklad označen jako uhrazený,
            // ale žádná úhrada k němu není" se liší od „úhrada je, jen nesedí částka".
            'issues'       => isset($r['note']) && $r['note'] !== null ? [(string) $r['note']] : null,
        ];
    }

    /**
     * @param array<string,mixed> $r
     * @return array{account_id:int, account_code:string, name:string, bal:float}
     */
    private static function castBalance(array $r): array
    {
        return [
            'account_id'   => (int) $r['account_id'],
            'account_code' => (string) $r['account_code'],
            'name'         => (string) $r['name'],
            'bal'          => round((float) $r['bal'], 2),
        ];
    }
}
