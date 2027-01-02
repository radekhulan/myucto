<?php
declare(strict_types=1);
namespace MyInvoice\Service\Nonprofit\Funding\Work;

use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\ReadOnlySnapshot;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Repository\Nonprofit\FundingRepository;
use MyInvoice\Service\Accounting\AccountingPeriodStatus;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Nonprofit\Funding\FundingAssessmentEvidence;
use MyInvoice\Service\Nonprofit\Funding\FundingService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use PDO;

/**
 * Pracovní evidence čerpání dotací a účelových darů (#403): průběžné přiřazení výnosových
 * a nákladových řádků deníku ke zdroji. Je to pracovní podklad vedle potvrzených zdrojů
 * a J6 ({@see FundingService}). Daňový výpočet z něj nečte; do konceptu J6 ho na pokyn účetní převezme J6FundingTakeover.
 *
 * Vazba na řádek účetnictví neblokuje. Přeúčtování řádek smaže (vazba ztratí line_id),
 * storno označí zápis `reversed_by`, dobropis přijaté faktury přibude; vše se při čtení ukáže
 * jako vazba ke kontrole podle snímku pořízeného při přiřazení ({@see FundingClaims::linksSql()}) a opraví
 * se „Navázat znovu“ (týž zápis nebo týž doklad) nebo odebráním.
 *
 * Zápisy běží v jedné transakci s pořadím zámků: období → zdroj → zápisy deníku (podle id),
 * stejně jako zaúčtování (období před zápisy). Zámek období serializuje zápisy evidence v období;
 * čtení uvnitř zápisu jsou zamykací, aby viděla potvrzená data souběžného uživatele.
 */
final class FundingWorkService
{
    private const KINDS = ['operating_grant', 'investment_grant', 'gift'];
    private const MAX_CENTS = 999999999999999;
    /** Řádků na stránku nabídky nákladů. */
    private const CANDIDATES = 50;

    private const PROBLEMS = [
        'not_posted' => ['funding_work_line_ineligible', 'Řádek není zaúčtovaný.', 422],
        'reversed' => ['funding_work_line_reversed', 'Stornovaný zápis ani storno nelze přiřadit.', 409],
        'other_period' => ['funding_work_line_other_period', 'Řádek patří do jiného účetního období než zdroj.', 422],
        'amount' => ['funding_work_line_ineligible', 'Řádek musí mít kladnou částku.', 422],
        'not_cost' => ['funding_work_line_ineligible', 'Náklad zdroje musí být řádek na straně Má dáti na nákladovém účtu třídy 5 (mimo daň z příjmů a uzávěrkové zápisy).', 422],
        'not_income' => ['funding_work_line_ineligible', 'Výnos zdroje musí být řádek na straně Dal na výnosovém účtu třídy 6.', 422],
        'date' => ['funding_work_line_ineligible', 'Datum nákladu je mimo období způsobilosti zdroje.', 422],
        'account' => ['funding_work_line_ineligible', 'Účet nákladu nepatří mezi způsobilé účty zdroje.', 422],
        'activity' => ['funding_work_line_ineligible', 'Druh činnosti nákladu neodpovídá zdroji.', 422],
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly FundingWorkLedger $ledger,
        private readonly FundingClaims $claims,
        private readonly FundingWorkSources $sources,
        private readonly FundingConditions $conditions,
        private readonly DimensionPeriodGuard $guard,
        private readonly FundingRepository $confirmed,
        private readonly ActivityLogger $activity,
        // Čerpání nákladů v potvrzeném J6 jen jako upozornění (rozhodnutí uživatele 23. 11.).
        private readonly FundingService $confirmedUse,
        private readonly FundingAssessmentEvidence $assessments,
        private readonly JournalEntryRepository $journal,
        private readonly FundingWorkCosts $costs,
    ) {}

    // ---------------------------------------------------------------- čtení

    /** Nejvíc zdrojů v jedné dávce {@see self::sourceTotals()}. */
    public const TOTALS_BATCH = 10;

    /** Kolik řádků nejvýš přečte jeden požadavek na nabídku vedle zdrojů z dimenzí a kolik z nich napřed. */
    private const OFFER_LINES = 4000;
    private const OFFER_FIRST = 500;

    /** Uložení, při kterém není o vazbách ani ručních částkách co rozhodnout. */
    private const NO_FATE = ['links' => [], 'exceptions' => []];
    /**
     * Verze nové ruční částky navazuje na zrušené částky téhož dokladu a účtu. Začínala-li by znovu od jedné, uložení z okna otevřeného
     * nad zrušenou částkou by novou přepsalo bez konfliktu.
     */
    private const FIRST_VERSION = '(SELECT COALESCE(MAX(p.row_version), 0) + 1 FROM nonprofit_funding_work_exceptions p WHERE p.supplier_id = ? AND p.source_id = ? AND p.doc_type = ? AND p.doc_id = ? AND p.account_id = ?)';
    private const NO_CHANGE = ['rows' => self::NO_FATE, 'manual' => null, 'events' => [], 'items' => [], 'lines' => []];

    /**
     * Přehled zdrojů období. Náklady zdrojů z dimenzí v něm nejsou (`costs_pending`, částky null), dočítají se po dávkách
     * přes {@see self::sourceTotals()}; ostatní zdroje mají souhrn celý. Řádky deníku se nenačítají.
     */
    public function overview(int $supplier, int $period): array
    {
        return ReadOnlySnapshot::run($this->db->pdo(), function () use ($supplier, $period): array {
            $periodRow = $this->period($supplier, $period, false);
            $sources = $this->sources->rows($supplier, 's.period_id = ?', [$period]);
            $totals = $this->claims->totals($supplier, $sources, null);
            $out = [];
            foreach ($sources as $id => $source) $out[] = $source + ['totals' => $totals[$id], 'costs_pending' => array_key_exists('dimension', $totals[$id])];
            return ['period' => $periodRow, 'editable' => !AccountingPeriodStatus::isClosed($periodRow['status']), 'totals_batch' => self::TOTALS_BATCH, 'sources' => $out];
        });
    }

    /**
     * Celé souhrny dávky zdrojů, stejným výpočtem jako detail. Podle `row_version` pozná přehled, že se zdroj mezitím změnil.
     *
     * @param list<int> $ids
     * @return array{period_id:int,sources:list<array{id:int,row_version:int,totals:array<string,mixed>}>}
     */
    public function sourceTotals(int $supplier, int $period, array $ids): array
    {
        return ReadOnlySnapshot::run($this->db->pdo(), function () use ($supplier, $period, $ids): array {
            $ids = array_values(array_unique($ids));
            if ($ids === [] || count($ids) > self::TOTALS_BATCH) throw new FundingWorkException('funding_work_invalid', 'Souhrny jde načíst aspoň pro jeden zdroj a jen pro omezený počet najednou. Nejvýš zdrojů: ' . self::TOTALS_BATCH);
            $periodRow = $this->period($supplier, $period, false);
            $sources = $this->sources->rows($supplier, 's.period_id = ? AND s.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', [$period, ...$ids]);
            if (count($sources) !== count($ids)) throw new FundingWorkException('funding_work_not_found', 'Zdroj nebyl nalezen.', 404);
            $totals = $this->claims->totals($supplier, $sources, $this->dimension($supplier, $periodRow, $sources));
            return ['period_id' => $period, 'sources' => array_map(static fn(array $source): array => ['id' => $source['id'], 'row_version' => $source['row_version'], 'totals' => $totals[$source['id']]], array_values($sources))];
        });
    }

    /**
     * Detail zdroje: souhrn, výnosy, stránka přiřazených nákladů se stavem, nabídka k opětovnému navázání a historie. Bez `$costs`
     * se náklady z dimenzí nepočítají (`costs_pending`, částky null), nastavení zdroje tak jde otevřít a uložit vždy.
     * Srovnání s posouzením J6 v něm také není; `assessed_pending` říká, že u zdroje s vazbami má smysl si o něj říct.
     */
    public function detail(int $supplier, int $period, int $sourceId, int $page = 1, bool $costs = true): array
    {
        return ReadOnlySnapshot::run($this->db->pdo(), function () use ($supplier, $period, $sourceId, $page, $costs): array {
            $periodRow = $this->period($supplier, $period, false);
            $source = $this->source($supplier, $period, $sourceId, false);
            $dimension = $costs ? $this->dimension($supplier, $periodRow, [$source]) : null;
            $totals = $this->claims->totals($supplier, [$sourceId => $source], $dimension, $index)[$sourceId];
            $index = $index[$sourceId] ?? [];
            $groups = array_slice($index, (max(1, $page) - 1) * FundingClaims::PAGE, FundingClaims::PAGE);
            $incomes = $this->claims->links($supplier, 'income', [$sourceId], null);
            $allocations = $this->claims->links($supplier, 'cost', [$sourceId], max(1, $page));
            $more = count($allocations) > FundingClaims::PAGE;
            $allocations = array_slice($allocations, 0, FundingClaims::PAGE);
            $this->attachRelinkCandidates($supplier, $period, $sourceId, $incomes, $allocations);
            $this->attachConfirmedLinks($supplier, $incomes, $allocations);
            $this->attachPaymentState($supplier, $allocations);
            $history = $this->db->pdo()->prepare('SELECT h.id, h.income_id, h.allocation_id, h.exception_id, h.action, h.before_json, h.after_json, h.reason, h.created_at, u.name AS actor_name
                FROM nonprofit_funding_work_history h LEFT JOIN users u ON u.id = h.created_by
                WHERE h.supplier_id = ? AND h.source_id = ? ORDER BY h.id DESC LIMIT 200');
            $history->execute([$supplier, $sourceId]);
            $rows = array_map(static fn(array $r) => [
                'id' => (int) $r['id'], 'income_id' => $r['income_id'] === null ? null : (int) $r['income_id'],
                'allocation_id' => $r['allocation_id'] === null ? null : (int) $r['allocation_id'],
                'exception_id' => $r['exception_id'] === null ? null : (int) $r['exception_id'], 'action' => $r['action'],
                'before' => $r['before_json'] === null ? null : json_decode($r['before_json'], true),
                'after' => $r['after_json'] === null ? null : json_decode($r['after_json'], true),
                'reason' => $r['reason'], 'created_at' => $r['created_at'], 'actor' => $r['actor_name'],
            ], $history->fetchAll(PDO::FETCH_ASSOC));
            $groups = $dimension === null || $groups === [] ? [] : $this->withOverlaps($supplier, $sourceId, $this->withEntries($supplier, $dimension->page($sourceId, $groups)));
            $pending = $dimension === null && array_key_exists('dimension', $totals);
            // Vazby posouzení se čtou s ověřením celé revize (kolem 1 ms na vazbu), rychlé otevření na ně nečeká.
            $assessed = !$costs ? null : $this->assessed($supplier, $periodRow, $source, $dimension, $index, $incomes, $totals);
            if (isset($assessed['costs'])) {
                foreach ($groups as &$group) $group['assessed_cents'] = $assessed['costs'][$group['key']] ?? 0;
                foreach ($allocations as &$allocation) $allocation['assessed_cents'] = $assessed['costs']['allocation:' . $allocation['id']] ?? 0;
                unset($group, $allocation, $assessed['costs']);
            }
            return [
                'period' => $periodRow,
                'editable' => !AccountingPeriodStatus::isClosed($periodRow['status']) && $source['status'] === 'active',
                'source' => $source,
                'totals' => $totals,
                'costs_pending' => $pending,
                'assessed_pending' => !$costs && !$pending && $incomes !== [] && $this->assessments->confirmed($supplier, $period),
                'incomes' => $incomes,
                'allocations' => $allocations,
                'allocations_page' => max(1, $page),
                'allocations_more' => $more,
                'groups' => $groups,
                'groups_more' => count($index) > max(1, $page) * FundingClaims::PAGE,
                'history' => $rows,
                'assessed' => $assessed,
            ];
        });
    }

    /** Údaje aktivního zdroje pro formulář potvrzeného zdroje; nic nezapisuje. @return array<string,mixed> */
    public function prefill(int $supplier, int $period, int $sourceId): array
    {
        return ReadOnlySnapshot::run($this->db->pdo(), function () use ($supplier, $period, $sourceId): array {
            $periodRow = $this->period($supplier, $period, false);
            $source = $this->source($supplier, $period, $sourceId, false);
            if ($source['status'] !== 'active') throw new FundingWorkException('funding_work_not_found', 'Zdroj je zrušený.', 404);
            return $this->costs->prefill($supplier, $periodRow, $source, $this->dimension($supplier, $periodRow, [$source]));
        });
    }

    /**
     * Kolik ze zdroje čerpá poslední potvrzené posouzení J6 období a jestli to sedí s dnešní uznatelnou dotací, nejvýš přijatou
     * (u zdroje jen s vazbami s vazbami v pořádku). Liší-li se součet nebo složení, přidá částky posouzení po nákladech
     * a náklady navíc. Čerpání fondu, do kterého patří i výnos jiného zdroje (`shared`), nejde mezi zdroje rozdělit, proto se neporovnává. Evidenci nemění.
     *
     * @param array<string,mixed> $source @param list<string> $index @param list<array<string,mixed>> $incomes @param array<string,mixed> $totals
     * @return ?array{state:'same'|'different'|'outdated'|'shared',cents:?int,expected_cents:int,shared?:bool,exact?:bool,costs?:array<string,int>,extra?:array<string,mixed>} null = zdroj v potvrzeném posouzení není
     */
    private function assessed(int $supplier, array $period, array $source, ?FundingDimensionClaims $dimension, array $index, array $incomes, array $totals): ?array
    {
        $expected = max(0, min($totals['received_cents'], ($totals['dimension'] ?? $totals['eligible'] ?? [])['eligible_cents'] ?? $totals['documented_cents']));
        try {
            $used = $this->assessments->drawdown($supplier, $period['id'], array_map(static fn(array $income): string => 'line:' . $income['linked_line_id'], $incomes));
        } catch (NonprofitTaxAssessmentException) {
            // Posouzení, které nejde přečíst nebo ověřit, aktuální není; důvod ukáže J6.
            return ['state' => 'outdated', 'cents' => null, 'expected_cents' => $expected];
        }
        if ($used === null) return null;
        $result = ['cents' => $used['cents'], 'expected_cents' => $expected];
        $shared = $this->othersIncome($supplier, $source['id'], $used['pooled']);
        if (!$used['current']) return ['state' => 'outdated'] + $result + ($shared ? ['shared' => true] : []);
        if ($shared) return ['state' => 'shared'] + $result;
        $found = $this->costs->compare($supplier, $period, $source['id'], $dimension, $index, $used['costs'], $expected, ($totals['dimension'] ?? $totals['eligible'] ?? [])['items'] ?? []);
        return $found['same'] ? ['state' => 'same'] + $result + ['exact' => $found['exact']] : ['state' => 'different'] + $result + ['costs' => $found['costs'], 'extra' => $found['extra']];
    }

    /** Patří některý výnosový řádek jinému aktivnímu zdroji? @param list<int> $lines */
    private function othersIncome(int $supplier, int $sourceId, array $lines): bool
    {
        foreach (array_chunk($lines, 1000) as $chunk) {
            $q = $this->db->pdo()->prepare('SELECT 1 FROM nonprofit_funding_work_incomes WHERE supplier_id = ? AND active_line_id IN (' . self::marks($chunk) . ') AND source_id <> ? LIMIT 1');
            $q->execute([$supplier, ...$chunk, $sourceId]);
            if ($q->fetchColumn() !== false) return true;
        }
        return false;
    }

    /** Ke skupinám první zápis dokladu v období: číslo, popis a zdroj pro odkaz. @param list<array<string,mixed>> $groups @return list<array<string,mixed>> */
    private function withEntries(int $supplier, array $groups): array
    {
        $ids = array_values(array_unique(array_filter(array_column($groups, 'entry_id'))));
        if ($ids === []) return array_map(static fn(array $group): array => $group + ['entry' => null], $groups);
        $q = $this->db->pdo()->prepare('SELECT e.id, e.document_no, e.description, e.source_type, e.source_id FROM journal_entries e WHERE e.supplier_id = ? AND e.id IN (' . self::marks($ids) . ')');
        $q->execute([$supplier, ...$ids]);
        $entries = $q->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        foreach ($entries as &$entry) if ($entry['source_id'] !== null) $entry['source_id'] = (int) $entry['source_id'];
        unset($entry);
        return array_map(static fn(array $group): array => $group + ['entry' => $entries[$group['entry_id']] ?? null], $groups);
    }

    /**
     * Ke skupinám s překryvem názvy zdrojů, které náklad čerpají také: z dimenzí, ruční částkou nebo vazbou na řádek.
     *
     * @param list<array<string,mixed>> $groups @return list<array<string,mixed>> místo `overlap` je `overlap_sources` = id a název
     */
    private function withOverlaps(int $supplier, int $sourceId, array $groups): array
    {
        $owners = $titles = [];
        foreach (array_chunk(array_values(array_unique(array_merge(...array_map(static fn(array $group): array => $group['overlap']['lines'], $groups)))), 1000) as $lines) {
            $q = $this->db->pdo()->prepare("SELECT x.linked_line_id, x.source_id FROM nonprofit_funding_work_allocations x JOIN nonprofit_funding_work_sources s ON s.supplier_id = x.supplier_id AND s.id = x.source_id AND s.status = 'active'
                WHERE x.supplier_id = ? AND x.status = 'active' AND x.linked_line_id IN (" . self::marks($lines) . ')');
            $q->execute([$supplier, ...$lines]);
            foreach ($q->fetchAll(PDO::FETCH_NUM) as [$line, $id]) $owners[(int) $line][(int) $id] = true;
        }
        foreach ($groups as &$group) {
            $ids = array_fill_keys($group['overlap']['sources'], true);
            foreach ($group['overlap']['lines'] as $line) $ids += $owners[$line] ?? [];
            unset($group['overlap'], $ids[$sourceId]);
            $group['overlap_sources'] = $ids;
            $titles += $ids;
        }
        unset($group);
        foreach (array_chunk(array_keys($titles), 1000) as $ids) {
            $q = $this->db->pdo()->prepare('SELECT id, title FROM nonprofit_funding_work_sources WHERE supplier_id = ? AND id IN (' . self::marks($ids) . ')');
            $q->execute([$supplier, ...$ids]);
            $titles = array_replace($titles, $q->fetchAll(PDO::FETCH_KEY_PAIR));
        }
        return array_map(static function (array $group) use ($titles): array {
            ksort($group['overlap_sources']);
            return ['overlap_sources' => array_map(static fn(int $id): array => ['id' => $id, 'title' => $titles[$id]], array_keys($group['overlap_sources']))] + $group;
        }, $groups);
    }

    /**
     * Nákladové vazby zdroje pro soupisku dokladů ({@see \MyInvoice\Service\Nonprofit\Funding\FundingDocumentListService}):
     * aktuální zápis a účet řádku, u smazaného řádku snímek z přiřazení. Souhrn i vazby čte z jednoho snímku
     * databáze, takže součty sedí i při souběžné úpravě. Vrátí nejvýš `$limit + 1` vazeb.
     *
     * @return array{period:array<string,mixed>, source:array<string,mixed>, totals:array<string,int>, links:list<array{entry_id:int, line_id:?int, account_id:int, source_type:?string, source_id:?int, date:string, amount_cents:int, review:bool, reason:?string, entry_label:?string, document_no:?string}>}
     */
    public function costLinks(int $supplier, int $period, int $sourceId, int $limit): array
    {
        return ReadOnlySnapshot::run($this->db->pdo(), function () use ($supplier, $period, $sourceId, $limit): array {
            $periodRow = $this->period($supplier, $period, false);
            $source = $this->source($supplier, $period, $sourceId, false);
            $dimension = $this->dimension($supplier, $periodRow, [$source]);
            return ['period' => $periodRow, 'source' => $source, 'totals' => $this->claims->totals($supplier, [$sourceId => $source], $dimension)[$sourceId],
                'links' => $dimension === null ? $this->claims->costLinks($supplier, $sourceId, $limit) : $this->claims->dimensionCostLinks($supplier, $dimension, $sourceId, $limit)];
        });
    }

    /** Poskytovatelé, druhy činnosti, nákladové účty a potvrzené zdroje pro formulář zdroje. */
    public function choices(int $supplier, int $period, string $search): array
    {
        $this->period($supplier, $period, false);
        if (mb_strlen($search) > 100) self::invalid('Hledaný poskytovatel je příliš dlouhý.');
        $like = '%' . addcslashes(trim($search), '%_\\') . '%';
        $q = $this->db->pdo()->prepare('SELECT id, company_name, first_name, last_name FROM clients WHERE supplier_id = ? AND (company_name LIKE ? OR first_name LIKE ? OR last_name LIKE ?) ORDER BY company_name, first_name, last_name, id LIMIT 101');
        $q->execute([$supplier, $like, $like, $like]);
        $providers = $q->fetchAll(PDO::FETCH_ASSOC);
        $more = count($providers) > 100;
        $providers = array_map(static fn(array $r) => ['id' => (int) $r['id'], 'label' => FundingWorkSources::partyLabel($r)], array_slice($providers, 0, 100));
        $q = $this->db->pdo()->prepare("SELECT v.id, v.code, v.name FROM dimension_values v JOIN dimension_types t ON t.id = v.type_id AND t.supplier_id = v.supplier_id WHERE v.supplier_id = ? AND t.system_key = 'activity_kind' ORDER BY v.code, v.id");
        $q->execute([$supplier]);
        $activities = array_map(static fn(array $r) => ['id' => (int) $r['id'], 'label' => $r['code'] . ' - ' . $r['name']], $q->fetchAll(PDO::FETCH_ASSOC));
        $q = $this->db->pdo()->prepare("SELECT account_code, name FROM chart_of_accounts WHERE supplier_id = ? AND account_code LIKE '5%' AND account_code NOT LIKE '59%' AND is_active = 1 ORDER BY account_code");
        $q->execute([$supplier]);
        $accounts = array_map(static fn(array $r) => ['code' => $r['account_code'], 'label' => $r['account_code'] . ' - ' . $r['name']], $q->fetchAll(PDO::FETCH_ASSOC));
        $confirmed = [];
        foreach ($this->confirmed->latest($supplier) as $key => $row) $confirmed[] = ['key' => (string) $key, 'label' => (string) $row['policy']['title']];
        return ['providers' => $providers, 'providers_more' => $more, 'activities' => $activities, 'accounts' => $accounts, 'confirmed_sources' => $confirmed];
    }

    public function incomeCandidates(int $supplier, int $period, int $sourceId, string $search, int $page): array
    {
        $source = $this->source($supplier, $period, $sourceId, false);
        if (mb_strlen($search) > 100) self::invalid('Hledaný text je příliš dlouhý.');
        return $this->ledger->candidates($supplier, $source, $this->period($supplier, $period, false), 'income', $search, max(1, $page));
    }

    /**
     * Nabídka nákladů. Bez zdrojů z dimenzí se stránkuje číslem stránky. Vedle nich jeden požadavek přečte nejvýš {@see self::OFFER_LINES}
     * řádků a vrátí `next`, od čeho pokračovat, a `searched_to`, kam došel. Část proto může být prázdná; že volný náklad není,
     * platí až s `next` null.
     *
     * @param ?string $after `next` z předchozí části
     * @return array{rows:list<array<string,mixed>>,more:bool,next:?string,searched_to:?string}
     */
    public function costCandidates(int $supplier, int $period, int $sourceId, string $search, int $page, ?string $after = null): array
    {
        return ReadOnlySnapshot::run($this->db->pdo(), function () use ($supplier, $period, $sourceId, $search, $page, $after): array {
            $source = $this->source($supplier, $period, $sourceId, false);
            if (mb_strlen($search) > 100) self::invalid('Hledaný text je příliš dlouhý.');
            $position = $after === null ? null : self::offerPosition($after);
            $periodRow = $this->period($supplier, $period, false);
            $dimension = $this->claims->dimension($supplier, $periodRow);
            $result = $dimension === null && $position === null ? $this->ledger->candidates($supplier, $source, $periodRow, 'cost', $search, max(1, $page)) + ['next' => null, 'searched_to' => null]
                : $this->freeCandidates($supplier, $source, $periodRow, $dimension, $search, $position);
            $this->ledger->attachCreditNotes($supplier, $result['rows']);
            $uses = $this->confirmedCostUses($supplier);
            foreach ($result['rows'] as &$row) $row['confirmed_source_key'] = $uses[$row['id']] ?? null;
            unset($row);
            return $result;
        });
    }

    /**
     * Nabídka vedle zdrojů z dimenzí: řádky, které už celé čerpají, se přeskočí a stránka se plní dál, aby volný řádek nezmizel za nimi.
     * Pokračuje se za posledním přečteným řádkem, ne pořadím, aby zápis přidaný mezi požadavky nic nepřeskočil ani nezdvojil.
     *
     * @param array{0:string,1:int,2:int}|null $position
     * @return array{rows:list<array<string,mixed>>,more:bool,next:?string,searched_to:?string}
     */
    private function freeCandidates(int $supplier, array $source, array $period, ?FundingDimensionClaims $dimension, string $search, ?array $position): array
    {
        $rows = [];
        // Volný náklad bývá hned na začátku, proto je první čtení malé.
        foreach ([self::OFFER_FIRST, self::OFFER_LINES - self::OFFER_FIRST] as $limit) {
            $found = $this->ledger->candidates($supplier, $source, $period, 'cost', $search, 1, $limit, $position);
            $documents = $this->lineDocuments($period, $dimension, $found['rows']);
            $room = self::dimensionRoom($documents);
            $last = array_key_last($found['rows']);
            foreach ($found['rows'] as $i => $row) {
                $position = [$row['date'], $row['entry_id'], $row['id']];
                $row['capacity_cents'] = min($row['capacity_cents'], $room[$row['id']] ?? $row['capacity_cents']);
                // Ruční částka nahradí vše, co zdroj z dokladu a účtu hradí, nejen vybraný řádek.
                if (isset($documents[$row['id']]) && FundingWorkSources::fromDimensions($source)) $row['manual'] = self::manualState(...$documents[$row['id']], sourceId: $source['id']);
                if ($row['capacity_cents'] > 0) $rows[] = $row;
                if (count($rows) === self::CANDIDATES && ($i !== $last || $found['more'])) break 2;
            }
            if (!$found['more']) return ['rows' => $rows, 'more' => false, 'next' => null, 'searched_to' => null];
        }
        return ['rows' => $rows, 'more' => true, 'next' => implode(':', $position), 'searched_to' => $position[0]];
    }

    /** @return array{0:string,1:int,2:int} datum, zápis, řádek */
    private static function offerPosition(string $after): array
    {
        $parts = explode(':', $after);
        if (count($parts) !== 3 || !IsoDate::isValid($parts[0]) || !self::isId($parts[1]) || !self::isId($parts[2])) self::invalid('Neplatná pozice v nabídce.');
        return [$parts[0], (int) $parts[1], (int) $parts[2]];
    }

    private static function isId(string $value): bool
    {
        return preg_match('/^[1-9]\d{0,17}$/D', $value) === 1;
    }

    /** Rozpad nákladového řádku podle zdrojů (kolik z řádku nese který zdroj). */
    public function costLineAllocations(int $supplier, int $period, int $lineId): array
    {
        return ReadOnlySnapshot::run($this->db->pdo(), function () use ($supplier, $period, $lineId): array {
            $periodRow = $this->period($supplier, $period, false);
            $q = $this->db->pdo()->prepare('SELECT ' . FundingWorkLedger::LINE_COLUMNS . ' FROM journal_entry_lines l ' . FundingWorkLedger::LINE_JOINS . ' WHERE l.supplier_id = ? AND l.id = ?');
            $q->execute([$supplier, $lineId]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            $line = $row ? FundingWorkLedger::line($row) : null;
            if ($line === null) throw new FundingWorkException('funding_work_line_not_found', 'Řádek deníku nebyl nalezen.', 404);
            $q = $this->db->pdo()->prepare("SELECT x.id, x.source_id, x.amount_cents, x.note, s.title, s.status AS source_status, s.period_id
                FROM nonprofit_funding_work_allocations x JOIN nonprofit_funding_work_sources s ON s.supplier_id = x.supplier_id AND s.id = x.source_id
                WHERE x.supplier_id = ? AND x.linked_line_id = ? AND x.status = 'active' ORDER BY x.id");
            $q->execute([$supplier, $lineId]);
            $rows = array_map(static fn(array $r) => ['id' => (int) $r['id'], 'source_id' => (int) $r['source_id'], 'period_id' => (int) $r['period_id'], 'title' => $r['title'],
                'source_status' => $r['source_status'], 'amount_cents' => (int) $r['amount_cents'], 'note' => $r['note']], $q->fetchAll(PDO::FETCH_ASSOC));
            $room = self::dimensionRoom($this->lineDocuments($periodRow, $this->claims->dimension($supplier, $periodRow), [$line]))[$line['id']] ?? null;
            $allocated = array_sum(array_map(static fn(array $r) => $r['source_status'] === 'active' ? $r['amount_cents'] : 0, $rows));
            return ['line' => $line, 'allocations' => $rows, 'allocated_cents' => $allocated, 'capacity_cents' => min($line['amount_cents'] - $allocated, $room ?? PHP_INT_MAX)];
        });
    }

    /**
     * Volná částka řádků po nárocích zdrojů z dimenzí na jejich doklad a účet, stejně jako při uložení ({@see self::assertSharedCapacity()}).
     * Řádek, který žádný zdroj z dimenzí nečerpá, ve výsledku není.
     *
     * @param array<int,array{0:array<string,mixed>,1:array<string,mixed>}> $documents {@see self::lineDocuments()} @return array<int,int> podle řádku
     */
    private static function dimensionRoom(array $documents): array
    {
        $out = [];
        foreach ($documents as $line => [, $group]) if (array_any($group['sources'], static fn(array $row): bool => $row['claimed_cents'] > 0)) $out[$line] = max(0, $group['free'][$line] ?? 0);
        return $out;
    }

    /** Doklad a jeho účet, kam řádek patří. @param list<array<string,mixed>> $lines @return array<int,array{0:array<string,mixed>,1:array<string,mixed>}> podle řádku */
    private function lineDocuments(array $period, ?FundingDimensionClaims $dimension, array $lines): array
    {
        $lines = array_filter($lines, static fn(array $line): bool => $line['period_id'] === $period['id']);
        if ($dimension === null || $lines === []) return [];
        $keys = $dimension->keys(array_values(array_unique(array_column($lines, 'entry_id'))));
        $documents = $dimension->documentsOf(array_values(array_unique($keys)));
        $out = [];
        foreach ($lines as $line) {
            $document = $documents[$keys[$line['entry_id']]] ?? null;
            if (isset($document['accounts'][$line['account_id']])) $out[$line['id']] = [$document, $document['accounts'][$line['account_id']]];
        }
        return $out;
    }

    /**
     * Podklady okna ruční částky, stejné, jaké ověří uložení: co zdroj z dokladu a účtu hradí, jaké má náklady akce, kolik nejvýš smí a kolik je k dořešení.
     *
     * @param array<string,mixed> $document @param array<string,mixed> $group @return array{net_cents:int,dimension_cents:int,claimed_cents:int,action_cents:int,available_cents:int,unresolved_cents:int,exception:?array<string,mixed>}
     */
    private static function manualState(array $document, array $group, int $sourceId): array
    {
        $row = $group['sources'][$sourceId] ?? null;
        $net = $group['available'][$sourceId] ?? 0;
        return ['net_cents' => $net, 'dimension_cents' => $row['dimension_cents'] ?? 0, 'claimed_cents' => $row['claimed_cents'] ?? 0, 'action_cents' => $row['action_cents'] ?? 0, 'available_cents' => max(0, $net), 'unresolved_cents' => $document['unresolved'][$sourceId] ?? 0, 'exception' => $row['exception'] ?? null];
    }

    // ---------------------------------------------------------------- zdroj

    /**
     * @param array<string,mixed> $input
     * @param ?string $token identifikátor formuláře: opakované odeslání téhož (ztracená odpověď) vrátí už založený zdroj, jiné údaje odmítne
     */
    public function create(int $supplier, int $period, array $input, int $actor, ?string $token = null): array
    {
        $data = $this->normalize($input, true);
        if ($token !== null && !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,79}$/D', $token)) self::invalid('Neplatný identifikátor požadavku.');
        $request = $token === null ? null : hash('sha256', json_encode([$period, $actor, $data], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        // Už provedený požadavek se vrátí i po uzavření období. Klíč se hledá mimo transakci zápisu, aby v ní nedržel zámek ani snímek.
        $id = $token === null ? null : $this->createdBefore($supplier, $token, $request);
        try {
            $id ??= $this->guard->transaction(fn(): int => $this->insertSource($supplier, $this->lockPeriod($supplier, $period), $data, $actor, $token, $request));
        } catch (FundingWorkException|\PDOException $e) {
            // Totéž mezitím uložilo souběžné odeslání: zápis narazil na jeho klíč nebo na výnosy, které už patří jeho zdroji.
            $id = $token === null || TransactionFailure::lockConflict($e) ? null : $this->createdBefore($supplier, $token, $request, true);
            if ($id === null) throw $e;
        }
        return $this->detail($supplier, $period, $id, costs: false);
    }

    /**
     * @param array<string,mixed> $input
     * @param array<int,string> $decisions rozhodnutí o vazbách ke kontrole při zapnutí podmínek, viz {@see self::convertAllocations()}
     * @param ?string $previewHash otisk osudu vazeb a ručních částek z náhledu ({@see self::preview()}); je-li o čem rozhodnout, je povinný, poslaný se ověří vždy
     * @param array<int,string> $exceptions rozhodnutí o ručních částkách, viz {@see self::lostExceptions()}
     */
    public function update(int $supplier, int $period, int $sourceId, array $input, int $expectedVersion, string $reason, int $actor, array $decisions = [], ?string $previewHash = null, array $exceptions = []): array
    {
        $data = $this->normalize($input, false);
        $reason = self::reason($reason, false);
        $this->guard->transaction(function () use ($supplier, $period, $sourceId, $data, $expectedVersion, $reason, $actor, $decisions, $previewHash, $exceptions): void {
            $fate = $this->updateSource($supplier, $this->lockPeriod($supplier, $period), $sourceId, $data, $expectedVersion, $reason, $actor, $decisions, $exceptions);
            // Vazby ani deník verzi zdroje nemění; uloží se jen to, co uživatel viděl v náhledu.
            if (($previewHash !== null || $fate !== self::NO_FATE) && $previewHash !== self::previewHash($fate)) throw new FundingWorkException('funding_work_version_conflict', 'Vazby zdroje, ruční částky nebo jejich doklady se od náhledu změnily. Načtěte nový náhled.', 409);
        });
        return $this->detail($supplier, $period, $sourceId, costs: false);
    }

    /**
     * Náhled uložení zdroje: souhrny před a po, osud ručních vazeb při zapnutí podmínek a ruční částky, na které změněný zdroj nedosáhne. Nic se neuloží.
     *
     * @param array<string,mixed> $input @param array<int,string> $decisions @param array<int,string> $exceptions
     * @param ?string $token identifikátor formuláře nového zdroje; je-li z něj zdroj už uložený, náhled by ho počítal jako cizí, proto skončí chybou
     * @return array{before:?array<string,mixed>,after:array<string,mixed>,links:list<array<string,mixed>>,exceptions:list<array<string,mixed>>,preview_hash:string}
     */
    public function preview(int $supplier, int $period, ?int $sourceId, array $input, ?int $expectedVersion, array $decisions, int $actor, array $exceptions = [], ?string $token = null): array
    {
        $data = $this->normalize($input, $sourceId === null);
        // Náhled nic nezapisuje ani nezamyká: uložení zdroje by jinak čekalo na celý výpočet, a s ním i účtování v období.
        return ReadOnlySnapshot::run($this->db->pdo(), function () use ($supplier, $period, $sourceId, $data, $expectedVersion, $decisions, $exceptions, $token): array {
            $periodRow = $this->period($supplier, $period, false);
            self::assertOpen($periodRow);
            if ($sourceId === null) {
                if ($token !== null) $this->assertNotCreated($supplier, $token);
                [$target, $incomes] = $this->newSource($supplier, $data, false);
                // Id nového zdroje zatím není; řadí se za uložené, stejně jako po uložení.
                $target = ['id' => $id = PHP_INT_MAX, 'period_id' => $periodRow['id'], 'status' => 'active'] + $target;
                $lines = $incomes === [] ? [] : $this->freeIncomes($supplier, $id, $incomes, $target);
                [$before, $fate] = [null, self::NO_CHANGE];
            } else {
                $change = $this->sourceChange($supplier, $id = $sourceId, $periodRow, $data, $expectedVersion, false);
                ['source' => $source, 'target' => $target] = $change;
                $before = $this->claims->totals($supplier, [$id => $source], $this->dimension($supplier, $periodRow, [$source]))[$id];
                $fate = $this->fate($supplier, $periodRow, $change, $decisions, $exceptions, true);
                $lines = [];
            }
            $links = $this->claims->linkTotals($supplier, [$id => $target], $target);
            $links['totals'][$id]['received_cents'] += array_sum(array_column($lines, 'amount_cents'));
            $links['totals'][$id]['income_count'] += count($lines);
            foreach ($fate['items'] as $line => $item) {
                // Nová vazba na náklad s dobropisem začíná ke kontrole, viz insertAllocations().
                $review = $fate['lines'][$line]['credit_notes'] > 0;
                foreach (['allocation_count' => 1, 'allocated_cents' => $item['amount_cents'], 'remaining_cents' => -$item['amount_cents'], $review ? 'review_cents' : 'documented_cents' => $item['amount_cents'], 'review_count' => $review ? 1 : 0] as $field => $add) $links['totals'][$id][$field] += $add;
                $code = $fate['lines'][$line]['account_code'];
                $links['accounts'][$id][$code] = ($links['accounts'][$id][$code] ?? 0) + $item['amount_cents'];
            }
            $dimension = FundingWorkSources::fromDimensions($target) ? $this->claims->dimension($supplier, $periodRow, false, [$id => $target], $fate['manual'] === null ? [] : [$id => $fate['manual']]) : null;
            return ['before' => $before, 'after' => $this->claims->withDimensions([$id => $target], $links, $dimension)[$id]] + $fate['rows'] + ['preview_hash' => self::previewHash($fate['rows'])];
        });
    }

    /** @param array<string,list<array<string,mixed>>> $fate osud vazeb a ručních částek z {@see self::updateSource()} */
    private static function previewHash(array $fate): string
    {
        return hash('sha256', json_encode($fate, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Zdroj založený dřívějším odesláním téhož požadavku. @param bool $latest i kdyby vznikl až po začátku okolní transakce */
    private function createdBefore(int $supplier, string $token, string $request, bool $latest = false): ?int
    {
        $q = $this->db->pdo()->prepare('SELECT id, request_hash FROM nonprofit_funding_work_sources WHERE supplier_id = ? AND idempotency_key = ?' . ($latest ? ' LOCK IN SHARE MODE' : ''));
        $q->execute([$supplier, $token]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        if (!hash_equals($row['request_hash'], $request)) throw new FundingWorkException('funding_work_idempotency_conflict', 'Zdroj z tohoto formuláře už je uložený s jinými údaji. Zavřete formulář a upravte uložený zdroj.', 409, ['source_id' => (int) $row['id']]);
        return (int) $row['id'];
    }

    private function assertNotCreated(int $supplier, string $token): void
    {
        $q = $this->db->pdo()->prepare('SELECT id FROM nonprofit_funding_work_sources WHERE supplier_id = ? AND idempotency_key = ?');
        $q->execute([$supplier, $token]);
        $id = $q->fetchColumn();
        if ($id !== false) throw new FundingWorkException('funding_work_idempotency_conflict', 'Zdroj z tohoto formuláře už je uložený. Zavřete formulář a otevřete zdroj v přehledu.', 409, ['source_id' => (int) $id]);
    }

    /** Ověřený nový zdroj a jeho výnosové řádky; nic nezapisuje. @return array{0:array<string,mixed>,1:list<int>} */
    private function newSource(int $supplier, array $data, bool $lock): array
    {
        $incomes = $data['income_line_ids'];
        unset($data['income_line_ids']);
        $data += ['conditions' => ['action' => [], 'funded' => []], 'action_account_prefixes' => [], 'action_budget_cents' => null, 'max_share_percent' => null, 'budget_items' => []];
        return [$this->assertReferences($supplier, $data, null, $lock), $incomes];
    }

    private function insertSource(int $supplier, array $period, array $data, int $actor, ?string $token, ?string $request): int
    {
        [$data, $incomeLines] = $this->newSource($supplier, $data, true);
        $this->db->pdo()->prepare('INSERT INTO nonprofit_funding_work_sources (supplier_id, period_id, provider_id, kind, title, contract_ref, budget_cents, valid_from, valid_to, activity_kind_ids, account_prefixes, legacy_source_key,
            action_account_prefixes, action_budget_cents, max_share_percent, created_by, idempotency_key, request_hash) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$supplier, $period['id'], ...$this->sourceColumns($data), $actor, $token, $request]);
        $id = (int) $this->db->pdo()->lastInsertId();
        $this->sources->saveConditions($supplier, $id, $data['conditions']);
        $this->sources->saveItems($supplier, $id, $data['budget_items']);
        $this->history($supplier, $id, [['source_created', null, null, null, $this->sourceAudit($supplier, $data)]], null, $actor);
        if ($incomeLines !== []) $this->attachIncomes($supplier, $this->source($supplier, $period['id'], $id, true), $incomeLines, $actor);
        return $id;
    }

    /** @return array{links:list<array<string,mixed>>,exceptions:list<array<string,mixed>>} osud ručních vazeb při zapnutí podmínek a ručních částek při jejich změně */
    private function updateSource(int $supplier, array $period, int $sourceId, array $data, int $expectedVersion, ?string $reason, int $actor, array $decisions, array $exceptions): array
    {
        $change = $this->sourceChange($supplier, $sourceId, $period, $data, $expectedVersion, true);
        ['source' => $source, 'target' => $target] = $change;
        $fate = $this->fate($supplier, $period, $change, $decisions, $exceptions, false);
        $this->db->pdo()->prepare('UPDATE nonprofit_funding_work_sources SET provider_id = ?, kind = ?, title = ?, contract_ref = ?, budget_cents = ?, valid_from = ?, valid_to = ?, activity_kind_ids = ?, account_prefixes = ?, legacy_source_key = ?,
            action_account_prefixes = ?, action_budget_cents = ?, max_share_percent = ?, row_version = row_version + 1, updated_by = ?, updated_at = NOW() WHERE supplier_id = ? AND id = ?')
            ->execute([...$this->sourceColumns($target), $actor, $supplier, $sourceId]);
        if ($target['conditions'] !== $source['conditions']) $this->sources->saveConditions($supplier, $sourceId, $target['conditions']);
        if ($target['budget_items'] !== $source['budget_items']) $this->sources->saveItems($supplier, $sourceId, $target['budget_items']);
        $this->history($supplier, $sourceId, [['source_updated', null, null, $this->sourceAudit($supplier, $source), $this->sourceAudit($supplier, $target)]], $reason, $actor);
        if ($change['links'] !== []) $this->saveConversion($supplier, $sourceId, $change['links'], $fate, $actor);
        elseif ($fate['events'] !== []) $this->saveRemovals($supplier, $sourceId, $fate['events'], FundingWorkSources::fromDimensions($target) ? 'Změna zdroje ruční částce ubrala.' : 'Zdroj už nebere náklady z dimenzí.', $actor);
        foreach (array_chunk($fate['items'], 500, true) as $items) $this->insertAllocations($supplier, $period, $sourceId, $items, $fate['lines'], $actor);
        return $fate['rows'];
    }

    /**
     * Ověřená úprava zdroje a co se s ním musí rozhodnout; nic nezapisuje.
     *
     * @param bool $lock zamknout zdroj, poskytovatele a ruční částky (uložení); náhled čte bez zámků
     * @return array{source:array<string,mixed>,target:array<string,mixed>,links:list<array<string,mixed>>,manual:array<int,array<string,mixed>>}
     */
    private function sourceChange(int $supplier, int $sourceId, array $period, array $data, ?int $expectedVersion, bool $lock): array
    {
        $source = $this->writableSource($supplier, $period['id'], $sourceId, $expectedVersion, $lock);
        $data += array_intersect_key($source, array_flip(FundingConditions::FIELDS));
        $target = array_replace($source, $this->assertReferences($supplier, $data, $source, $lock));
        $links = [];
        if (!FundingWorkSources::fromDimensions($target)) {
            $allocated = $this->allocatedOnSource($supplier, $sourceId, null, $lock);
            if ($target['budget_cents'] < $allocated) {
                throw new FundingWorkException('funding_work_budget_below_allocated', 'Rozpočet nesmí být nižší než již přiřazené náklady. Přiřazeno: ' . self::money($allocated), 422, ['allocated_cents' => $allocated]);
            }
        } elseif (!FundingWorkSources::fromDimensions($source)) {
            $links = $this->claims->links($supplier, 'cost', [$sourceId], null);
        }
        $changed = FundingWorkSources::fromDimensions($source)
            && array_any(['conditions', 'valid_from', 'valid_to', 'account_prefixes', 'action_account_prefixes'], static fn(string $field): bool => $target[$field] !== $source[$field]);
        return ['source' => $source, 'target' => $target, 'links' => $links, 'manual' => $changed ? $this->manualAmounts($supplier, $sourceId, $lock) : []];
    }

    /**
     * Co se stane s vazbami nebo ručními částkami zdroje, spočítané nad neuloženou úpravou. Náhled i uložení berou tentýž výpočet.
     *
     * @param array{source:array<string,mixed>,target:array<string,mixed>,links:list<array<string,mixed>>,manual:array<int,array<string,mixed>>} $change
     * @return array{rows:array{links:list<array<string,mixed>>,exceptions:list<array<string,mixed>>},manual:?list<array<string,mixed>>,events:list<array<int,mixed>>}
     *     `manual` ruční částky zdroje po změně (null = beze změny), `events` k zápisu do historie, `items` a `lines` nové vazby a jejich řádky
     */
    private function fate(int $supplier, array $period, array $change, array $decisions, array $exceptions, bool $preview): array
    {
        if ($change['links'] !== []) return $this->convertAllocations($supplier, $period, $change, $decisions, $preview) + self::NO_CHANGE;
        if ($change['manual'] === []) {
            if ($exceptions !== []) throw new FundingWorkException('funding_work_review_exceptions', 'Ruční částky zdroje se mezitím změnily. Načtěte aktuální náhled.', 409, ['exception_ids' => []]);
            return self::NO_CHANGE;
        }
        return (FundingWorkSources::fromDimensions($change['target']) ? $this->lostExceptions(...) : $this->releasedExceptions(...))($supplier, $period, $change, $exceptions, $preview) + self::NO_CHANGE;
    }

    /** Hodnoty sloupců zdroje v pořadí společném pro vložení i úpravu. @return list<mixed> */
    private function sourceColumns(array $data): array
    {
        return [$data['provider_id'], $data['kind'], $data['title'], $data['contract_ref'], $data['budget_cents'], $data['valid_from'], $data['valid_to'], json_encode($data['activity_kind_ids']), json_encode($data['account_prefixes']),
            $data['legacy_source_key'], $data['action_account_prefixes'] === [] ? null : json_encode($data['action_account_prefixes']), $data['action_budget_cents'], $data['max_share_percent']];
    }

    /**
     * Zapnutí podmínek nahradí vazby na řádky. Součet vazeb za doklad a účet, který se rovná dílu z dimenzí, se jen odebere,
     * odlišný se stane ruční částkou dokladu. O vazbě ke kontrole rozhodne uživatel: `remove` ji odebere, `keep` její částku
     * započte do ruční částky; bez rozhodnutí se neuloží nic a náhled ji ukáže zvlášť.
     *
     * @param array<string,mixed> $change {@see self::sourceChange()}, vazby mají stav podle dosavadních podmínek @param array<int,string> $decisions vazba => remove | keep
     * @return array<string,mixed> {@see self::fate()}
     */
    private function convertAllocations(int $supplier, array $period, array $change, array $decisions, bool $preview): array
    {
        ['links' => $links, 'target' => $target] = $change;
        $sourceId = $target['id'];
        $open = array_values(array_filter($links, static fn(array $link): bool => $link['state'] !== FundingClaims::STATE_OK && !isset($decisions[$link['id']])));
        if ($open !== [] && !$preview) {
            throw new FundingWorkException('funding_work_review_links', 'Zdroj má vazby ke kontrole. Rozhodněte u každé, zda ji odebrat, nebo zachovat její částku.', 409, ['allocation_ids' => array_column($open, 'id')]);
        }
        if (array_diff_key($decisions, array_column($links, null, 'id')) !== []) throw new FundingWorkException('funding_work_review_links', 'Vazby zdroje se mezitím změnily. Načtěte aktuální náhled.', 409, ['allocation_ids' => array_column($links, 'id')]);
        // Odebrat jde jen vazbu ke kontrole; u vazby mezitím v pořádku by rozhodnutí jinak tiše propadlo.
        foreach ($links as $link) if ($link['state'] === FundingClaims::STATE_OK && ($decisions[$link['id']] ?? null) === 'remove') {
            throw new FundingWorkException('funding_work_review_links', 'Vazba už je v pořádku a rozhodnutí o odebrání neplatí. Načtěte aktuální náhled.', 409, ['allocation_ids' => [$link['id']]]);
        }
        $dimension = $this->claims->dimension($supplier, $period, false, [$sourceId => $target], [$sourceId => []]);
        $keys = $dimension->keys(array_values(array_unique(array_column($links, 'entry_id'))));
        $lost = [];
        foreach ($links as $link) if (!isset($keys[$link['entry_id']])) $lost[$link['entry_id']] = $link['entry_source_id'] === null ? 'entry:' . $link['entry_id'] : $link['entry_source_type'] . ':' . $link['entry_source_id'];
        $keys += $dimension->invoices($lost);
        $groups = $rows = [];
        foreach ($links as $link) {
            $review = $link['state'] !== FundingClaims::STATE_OK;
            $kept = !$review || ($decisions[$link['id']] ?? null) === 'keep';
            $group = &$groups[$keys[$link['entry_id']] . '|' . $link['account_id']];
            $group ??= ['key' => $keys[$link['entry_id']], 'account_id' => $link['account_id'], 'cents' => 0, 'keep' => false];
            if ($kept) $group['cents'] += $link['amount_cents'];
            $group['keep'] = $group['keep'] || ($review && $kept);
            unset($group);
            $rows[] = ['allocation_id' => $link['id'], 'document_key' => $keys[$link['entry_id']], 'account_id' => $link['account_id'], 'account_code' => $link['account_code'], 'document_no' => $link['document_no'], 'date' => $link['entry_date'],
                'amount_cents' => $link['amount_cents'], 'review_reason' => $link['review_reason'], 'decision' => $review ? $decisions[$link['id']] ?? null : null];
        }
        $documents = $dimension->documentsOf(array_values(array_unique(array_column($groups, 'key'))));
        $events = $manual = [];
        foreach ($groups as &$group) {
            $account = $documents[$group['key']]['accounts'][$group['account_id']] ?? null;
            $group['dimension_cents'] = $account['sources'][$sourceId]['claimed_cents'] ?? 0;
            $group['outcome'] = match (true) { $group['cents'] === 0 => 'removed', $group['cents'] === $group['dimension_cents'] => 'matches', default => 'exception' };
            if ($group['outcome'] !== 'exception') continue;
            if ($group['keep'] && $account !== null && !$dimension->eligible($sourceId, $account['code'])) {
                throw new FundingWorkException('funding_work_review_links', 'Vazbu ke kontrole nejde zachovat, její účet nepatří mezi způsobilé účty zdroje. Zvolte odebrání, nebo účet doplňte do nastavení zdroje. Účet: ' . $account['code'], 409, ['document_key' => $group['key'], 'account_id' => $group['account_id']]);
            }
            if ($group['keep'] && ($account['available'][$sourceId] ?? 0) <= 0) {
                throw new FundingWorkException('funding_work_review_links', 'Vazbu ke kontrole nejde zachovat, její doklad už žádný náklad nenese. Zvolte odebrání.', 409, ['document_key' => $group['key'], 'account_id' => $group['account_id']]);
            }
            $manual[] = $group;
        }
        unset($group);
        $entries = array_filter(array_map(static fn(array $group): int => $documents[$group['key']]['entry_id'] ?? 0, $manual));
        $owners = $entries === [] ? [] : $this->journal->documentOwners($supplier, array_values($entries));
        foreach ($manual as $group) $events[] = ['exception_created', null, null, null, $this->exceptionAudit($supplier, $documents[$group['key']] ?? null, $group['key'], $group['account_id'], $group['cents'], owners: $owners)];
        $rows = array_map(static fn(array $row): array => $row + ['linked_cents' => $groups[$row['document_key'] . '|' . $row['account_id']]['cents'], 'dimension_cents' => $groups[$row['document_key'] . '|' . $row['account_id']]['dimension_cents'],
            'outcome' => $row['review_reason'] !== null && $row['decision'] !== 'keep' ? ($row['decision'] === null ? 'undecided' : 'removed') : $groups[$row['document_key'] . '|' . $row['account_id']]['outcome']], $rows);
        $codes = array_column($links, 'account_code', 'account_id');
        return ['rows' => ['links' => $rows, 'exceptions' => []], 'events' => $events, 'manual' => array_map(static fn(array $group): array => array_combine(['doc_type', 'doc_id'], explode(':', $group['key'], 2))
            + ['id' => 0, 'source_id' => $sourceId, 'account_id' => $group['account_id'], 'account_code' => $codes[$group['account_id']] ?? '', 'amount_cents' => $group['cents'], 'action_cents' => null, 'unresolved_cents' => 0, 'reason' => null, 'row_version' => 1], $manual)];
    }

    /** @param list<array<string,mixed>> $links @param array<string,mixed> $fate {@see self::convertAllocations()} */
    private function saveConversion(int $supplier, int $sourceId, array $links, array $fate, int $actor): void
    {
        $this->db->pdo()->prepare("UPDATE nonprofit_funding_work_allocations SET status = 'removed', row_version = row_version + 1, updated_by = ?, updated_at = NOW() WHERE supplier_id = ? AND source_id = ? AND status = 'active'")->execute([$actor, $supplier, $sourceId]);
        $this->history($supplier, $sourceId, array_map(static fn(array $link): array => ['allocation_removed', null, $link['id'], self::lineAudit($link) + ['amount_cents' => $link['amount_cents']], null], $links), 'Náklady zdroje se nově berou z dimenzí.', $actor);
        $this->insertExceptions($supplier, $sourceId, $fate['manual'], $actor);
        $ids = $this->exceptionIds($supplier, $sourceId);
        $this->history($supplier, $sourceId, array_map(static fn(array $event): array => [...$event, $ids[$event[4]['document_key'] . '|' . $event[4]['account_id']]], $fate['events']), null, $actor);
    }

    /** Ruční částky zdroje. @return array<int,array<string,mixed>> */
    private function manualAmounts(int $supplier, int $sourceId, bool $lock): array
    {
        $q = $this->db->pdo()->prepare("SELECT x.id, x.*, a.account_code FROM nonprofit_funding_work_exceptions x LEFT JOIN chart_of_accounts a ON a.id = x.account_id AND a.supplier_id = x.supplier_id
            WHERE x.supplier_id = ? AND x.source_id = ? AND x.status = 'active' ORDER BY x.id" . ($lock ? ' FOR UPDATE' : ''));
        $q->execute([$supplier, $sourceId]);
        return $q->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string,mixed> $source zdroj před změnou, nebo po ní @param non-empty-array<int,array<string,mixed>> $manual
     * @return array{0:array<string,array<string,mixed>>,1:array<int,array{0:int,1:int,2:bool}>} doklady; ruční částka => započtené hrazeno, náklady akce, zda na doklad dosáhne i podmínka zdroje
     */
    private function manualEffects(int $supplier, array $period, array $source, array $manual): array
    {
        $documents = $this->claims->dimension($supplier, $period, false, [$source['id'] => $source])->documentsOf(array_values(array_unique(array_map(self::documentKey(...), $manual))));
        return [$documents, array_map(static function (array $row) use ($documents, $source): array {
            $account = $documents[self::documentKey($row)]['accounts'][$row['account_id']] ?? [];
            $claim = $account['sources'][$source['id']] ?? null;
            return [$claim['claimed_cents'] ?? 0, $claim['action_cents'] ?? 0, isset($account['reached'][$source['id']])];
        }, $manual)];
    }

    /** @param array<string,mixed> $row ruční částka */
    private static function documentKey(array $row): string
    {
        return $row['doc_type'] . ':' . $row['doc_id'];
    }

    /**
     * Ruční částky, kterým změna zdroje ubere: započte se míň z částky nebo z ručně zadaných nákladů akce, nebo na doklad přestane
     * dosáhnout podmínka „hrazeno“, účty či platnost. Kam zdroj nedosáhl už dřív, tam se bez poklesu neptá. O každé rozhodne uživatel:
     * `keep` ji nechá, `remove` ji zruší; bez rozhodnutí se neuloží nic a náhled ukáže, kolik se započítalo před změnou a kolik po ní.
     *
     * @param array<string,mixed> $change {@see self::sourceChange()} @param array<int,string> $decisions ruční částka => remove | keep
     * @return array<string,mixed> {@see self::fate()}
     */
    private function lostExceptions(int $supplier, array $period, array $change, array $decisions, bool $preview): array
    {
        $key = self::documentKey(...);
        $manual = $change['manual'];
        $before = $this->manualEffects($supplier, $period, $change['source'], $manual)[1];
        [$documents, $after] = $this->manualEffects($supplier, $period, $change['target'], $manual);
        $rows = array_filter($manual, static fn(array $row, int $id): bool => $before[$id][2] && !$after[$id][2]
            || $after[$id][0] < $before[$id][0] || $row['action_cents'] !== null && $after[$id][1] < $before[$id][1], ARRAY_FILTER_USE_BOTH);
        $open = array_diff_key($rows, $decisions);
        if (array_diff_key($decisions, $rows) !== [] || ($open !== [] && !$preview)) {
            throw new FundingWorkException('funding_work_review_exceptions', 'Změna zdroje ubere ručním částkám u dokladů. Rozhodněte u každé, zda ji ponechat, nebo zrušit.', 409, ['exception_ids' => array_keys($rows)]);
        }
        $entries = array_filter(array_map(static fn(array $row): int => $documents[$key($row)]['entry_id'] ?? 0, $rows));
        $owners = $entries === [] ? [] : $this->journal->documentOwners($supplier, array_values(array_unique($entries)));
        $out = $events = [];
        foreach ($rows as $id => $row) {
            $audit = ['account_code' => $row['account_code']] + $this->exceptionAudit($supplier, $documents[$key($row)] ?? null, $key($row), (int) $row['account_id'], (int) $row['amount_cents'],
                $row['action_cents'] === null ? null : (int) $row['action_cents'], (int) $row['unresolved_cents'], $owners);
            $out[] = ['exception_id' => $id, 'reason' => $row['reason'], 'decision' => $decisions[$id] ?? null, 'before_cents' => $before[$id][0], 'after_cents' => $after[$id][0],
                'action_before_cents' => $before[$id][1], 'action_after_cents' => $after[$id][1]] + $audit;
            if (($decisions[$id] ?? null) === 'remove') $events[] = ['exception_removed', null, null, $audit, null, $id];
        }
        $left = array_diff_key($manual, array_filter($decisions, static fn(string $decision): bool => $decision === 'remove'));
        return ['rows' => ['links' => [], 'exceptions' => $out], 'events' => $events, 'manual' => $events === [] ? null : array_values($left)];
    }

    /**
     * Vypnutí podmínek: každá ruční částka se buď zruší, nebo převede na běžnou vazbu (`keep`). Převést jde jen tehdy, má-li doklad na účtu
     * jediný způsobilý řádek nákladu a částka se na něj vejde; jinak `keep_blocked` řekne proč.
     *
     * @param array<string,mixed> $change {@see self::sourceChange()} @param array<int,string> $decisions ruční částka => remove | keep
     * @return array<string,mixed> {@see self::fate()}
     */
    private function releasedExceptions(int $supplier, array $period, array $change, array $decisions, bool $preview): array
    {
        ['manual' => $manual, 'target' => $target] = $change;
        $key = self::documentKey(...);
        [$documents, $before] = $this->manualEffects($supplier, $period, $change['source'], $manual);
        $found = array_map(static fn(array $row): array => array_keys($documents[$key($row)]['accounts'][$row['account_id']]['free'] ?? []), $manual);
        $ids = array_values(array_unique(array_merge(...array_values($found))));
        if (!$preview) $this->ledger->lockEntries($supplier, $this->ledger->entryIdsOf($supplier, $ids));
        $lines = array_filter($this->ledger->linesFor($supplier, $target['id'], 'cost', $ids, $target), static fn(array $line): bool => $line['problem'] === null);
        $used = $this->ledger->allocatedOnLines($supplier, $ids, null, !$preview);
        $room = self::dimensionRoom($this->lineDocuments($period, $this->claims->dimension($supplier, $period, false, [$target['id'] => $target]), $lines));
        $blocked = $items = [];
        foreach ($manual as $id => $row) {
            $own = array_intersect_key($lines, array_flip($found[$id]));
            $line = array_key_first($own);
            $amount = (int) $row['amount_cents'];
            $blocked[$id] = match (true) {
                $amount === 0 => 'zero',
                count($own) !== 1 => 'no_line',
                $amount > min($own[$line]['amount_cents'] - ($used[$line] ?? 0), $room[$line] ?? PHP_INT_MAX) => 'capacity',
                default => null,
            };
            if ($blocked[$id] === null && ($decisions[$id] ?? null) === 'keep') $items[$line] = ['amount_cents' => $amount, 'note' => $row['reason']];
        }
        $refused = array_filter($decisions, static fn(string $decision, int $id): bool => $decision === 'keep' && ($blocked[$id] ?? null) !== null, ARRAY_FILTER_USE_BOTH);
        if (array_diff_key($decisions, $manual) !== [] || $refused !== [] || !$preview && array_diff_key($manual, $decisions) !== []) {
            throw new FundingWorkException('funding_work_review_exceptions', 'Zdroj má ruční částky k dokladům. Rozhodněte u každé, zda ji převést na vazbu, nebo zrušit.', 409, ['exception_ids' => array_keys($refused === [] ? $manual : $refused)]);
        }
        self::assertBudget($target, $this->allocatedOnSource($supplier, $target['id'], null, !$preview), array_sum(array_column($items, 'amount_cents')));
        $entries = array_filter(array_map(static fn(array $row): int => $documents[$key($row)]['entry_id'] ?? 0, $manual));
        $owners = $entries === [] ? [] : $this->journal->documentOwners($supplier, array_values(array_unique($entries)));
        $out = $events = [];
        foreach ($manual as $id => $row) {
            $audit = ['account_code' => $row['account_code']] + $this->exceptionAudit($supplier, $documents[$key($row)] ?? null, $key($row), (int) $row['account_id'], (int) $row['amount_cents'],
                $row['action_cents'] === null ? null : (int) $row['action_cents'], (int) $row['unresolved_cents'], $owners);
            $out[] = ['exception_id' => $id, 'reason' => $row['reason'], 'decision' => $decisions[$id] ?? null, 'keep_blocked' => $blocked[$id], 'before_cents' => $before[$id][0],
                'after_cents' => ($decisions[$id] ?? null) === 'keep' ? (int) $row['amount_cents'] : 0, 'action_before_cents' => $before[$id][1], 'action_after_cents' => 0] + $audit;
            $events[] = ['exception_removed', null, null, $audit, null, $id];
        }
        return ['rows' => ['links' => [], 'exceptions' => $out], 'events' => $events, 'items' => $items, 'lines' => $lines];
    }

    /** @param list<array<int,mixed>> $events {@see self::lostExceptions()}, {@see self::releasedExceptions()} */
    private function saveRemovals(int $supplier, int $sourceId, array $events, string $reason, int $actor): void
    {
        $ids = array_column($events, 5);
        $this->db->pdo()->prepare("UPDATE nonprofit_funding_work_exceptions SET status = 'removed', row_version = row_version + 1, updated_by = ?, updated_at = NOW() WHERE supplier_id = ? AND id IN (" . implode(', ', array_fill(0, count($ids), '?')) . ')')
            ->execute([$actor, $supplier, ...$ids]);
        $this->history($supplier, $sourceId, $events, $reason, $actor);
    }

    /** Zrušení zdroje jen bez aktivních přiřazení nákladů; výnosové řádky se uvolní a každý zapíše do historie. */
    public function cancel(int $supplier, int $period, int $sourceId, int $expectedVersion, string $reason, int $actor): array
    {
        $reason = self::reason($reason, true);
        $this->guard->transaction(function () use ($supplier, $period, $sourceId, $expectedVersion, $reason, $actor): void {
            $this->lockPeriod($supplier, $period);
            $source = $this->writableSource($supplier, $period, $sourceId, $expectedVersion);
            $q = $this->db->pdo()->prepare("SELECT COUNT(*) FROM nonprofit_funding_work_allocations WHERE supplier_id = ? AND source_id = ? AND status = 'active' LOCK IN SHARE MODE");
            $q->execute([$supplier, $sourceId]);
            $count = (int) $q->fetchColumn();
            if ($count > 0) throw new FundingWorkException('funding_work_source_has_allocations', 'Zdroj má přiřazené náklady. Nejdřív je odeberte.', 409, ['allocation_count' => $count]);
            $this->assertNoExceptions($supplier, $sourceId, 'Zdroj má ruční částky k dokladům. Nejdřív je zrušte.');
            $q = $this->db->pdo()->prepare("SELECT * FROM nonprofit_funding_work_incomes WHERE supplier_id = ? AND source_id = ? AND status = 'active' ORDER BY id FOR UPDATE");
            $q->execute([$supplier, $sourceId]);
            $released = array_map(FundingClaims::linkRow(...), $q->fetchAll(PDO::FETCH_ASSOC));
            $this->db->pdo()->prepare("UPDATE nonprofit_funding_work_incomes SET status = 'removed', row_version = row_version + 1, updated_by = ?, updated_at = NOW() WHERE supplier_id = ? AND source_id = ? AND status = 'active'")
                ->execute([$actor, $supplier, $sourceId]);
            $this->db->pdo()->prepare("UPDATE nonprofit_funding_work_sources SET status = 'cancelled', row_version = row_version + 1, updated_by = ?, updated_at = NOW() WHERE supplier_id = ? AND id = ?")
                ->execute([$actor, $supplier, $sourceId]);
            $events = array_map(static fn(array $i) => ['income_removed', $i['id'], null, self::lineAudit($i), null], $released);
            $events[] = ['source_cancelled', null, null, $this->sourceAudit($supplier, $source), null];
            $this->history($supplier, $sourceId, $events, $reason, $actor);
        });
        return $this->detail($supplier, $period, $sourceId, costs: false);
    }

    // ---------------------------------------------------------------- výnosy

    /** @param list<int> $lineIds */
    public function addIncomes(int $supplier, int $period, int $sourceId, array $lineIds, int $actor): array
    {
        $lineIds = self::ids($lineIds, 'Vyberte výnosové řádky.');
        $this->guard->transaction(function () use ($supplier, $period, $sourceId, $lineIds, $actor): void {
            $this->lockPeriod($supplier, $period);
            $source = $this->writableSource($supplier, $period, $sourceId, null);
            $this->attachIncomes($supplier, $source, $lineIds, $actor);
        });
        return $this->detail($supplier, $period, $sourceId, costs: false);
    }

    public function removeIncome(int $supplier, int $period, int $incomeId, int $expectedVersion, string $reason, int $actor): array
    {
        $reason = self::reason($reason, true);
        $sourceId = $this->guard->transaction(function () use ($supplier, $period, $incomeId, $expectedVersion, $reason, $actor): int {
            $this->lockPeriod($supplier, $period);
            $income = $this->link($supplier, 'income', $incomeId, false);
            $this->writableSource($supplier, $period, $income['source_id'], null);
            $income = $this->link($supplier, 'income', $incomeId, true);
            self::assertVersion($income, $expectedVersion);
            $this->db->pdo()->prepare("UPDATE nonprofit_funding_work_incomes SET status = 'removed', row_version = row_version + 1, updated_by = ?, updated_at = NOW() WHERE supplier_id = ? AND id = ?")
                ->execute([$actor, $supplier, $incomeId]);
            $this->history($supplier, $income['source_id'], [['income_removed', $incomeId, null, self::lineAudit($income), null]], $reason, $actor);
            return $income['source_id'];
        });
        return $this->detail($supplier, $period, $sourceId, costs: false);
    }

    public function relinkIncome(int $supplier, int $period, int $incomeId, int $lineId, int $expectedVersion, int $actor): array
    {
        $sourceId = $this->guard->transaction(function () use ($supplier, $period, $incomeId, $lineId, $expectedVersion, $actor): int {
            $this->lockPeriod($supplier, $period);
            $income = $this->link($supplier, 'income', $incomeId, false);
            $source = $this->writableSource($supplier, $period, $income['source_id'], null);
            $this->ledger->lockEntries($supplier, [$income['entry_id'], ...$this->ledger->entryIdsOf($supplier, [$lineId])]);
            $income = $this->link($supplier, 'income', $incomeId, true);
            self::assertVersion($income, $expectedVersion);
            $line = $this->lineFor($supplier, $source['id'], 'income', $lineId);
            self::assertRelinkTarget($income, $line);
            self::assertEligible($line);
            $this->assertIncomeFree($supplier, [$lineId], $incomeId);
            $this->db->pdo()->prepare('UPDATE nonprofit_funding_work_incomes SET line_id = ?, linked_line_id = ?, entry_id = ?, entry_source_type = ?, entry_source_id = ?, account_id = ?, amount_cents = ?, entry_date = ?, row_version = row_version + 1, updated_by = ?, updated_at = NOW() WHERE supplier_id = ? AND id = ?')
                ->execute([$line['id'], $line['id'], $line['entry_id'], $line['source_type'], $line['source_id'], $line['account_id'], $line['amount_cents'], $line['date'], $actor, $supplier, $incomeId]);
            $this->history($supplier, $source['id'], [['income_relinked', $incomeId, null, self::lineAudit($income), self::lineSnapshot($line)]], null, $actor);
            return $source['id'];
        });
        return $this->detail($supplier, $period, $sourceId, costs: false);
    }

    // ---------------------------------------------------------------- náklady

    /**
     * Přiřazení více nákladových řádků najednou; buď projdou všechny, nebo žádný.
     * @param list<array{line_id:mixed,amount_cents:mixed,note?:mixed}> $items
     */
    public function allocate(int $supplier, int $period, int $sourceId, array $items, int $actor): array
    {
        if ($items === [] || count($items) > 500 || !array_is_list($items)) self::invalid('Vyberte 1 až 500 nákladových řádků.');
        $wanted = [];
        foreach ($items as $item) {
            if (!is_array($item) || array_diff(array_keys($item), ['line_id', 'amount_cents', 'note']) !== []) self::invalid('Neplatná položka přiřazení.');
            $line = $item['line_id'] ?? null;
            if (!is_int($line) || $line <= 0) self::invalid('Neplatný řádek deníku.');
            if (isset($wanted[$line])) self::invalid('Řádek deníku je v požadavku vícekrát.');
            $wanted[$line] = ['amount_cents' => self::cents($item['amount_cents'] ?? null), 'note' => self::note($item['note'] ?? null)];
        }
        $this->guard->transaction(function () use ($supplier, $period, $sourceId, $wanted, $actor): void {
            $periodRow = $this->lockPeriod($supplier, $period);
            $source = $this->writableSource($supplier, $period, $sourceId, null);
            if (FundingWorkSources::fromDimensions($source)) throw new FundingWorkException('funding_work_source_dimensions', 'Zdroj bere náklady z dimenzí. Odlišnou částku zadejte u dokladu.', 409);
            $lineIds = array_keys($wanted);
            $this->ledger->lockEntries($supplier, $this->ledger->entryIdsOf($supplier, $lineIds));
            $lines = $this->ledger->linesFor($supplier, $sourceId, 'cost', $lineIds);
            $used = $this->ledger->allocatedOnLines($supplier, $lineIds);
            $q = $this->db->pdo()->prepare('SELECT active_line_id FROM nonprofit_funding_work_allocations WHERE supplier_id = ? AND source_id = ? AND active_line_id IN (' . self::marks($lineIds) . ') LOCK IN SHARE MODE');
            $q->execute([$supplier, $sourceId, ...$lineIds]);
            $already = array_flip(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)));
            $total = 0;
            foreach ($wanted as $lineId => $item) {
                $line = $lines[$lineId] ?? throw new FundingWorkException('funding_work_line_not_found', 'Řádek deníku nebyl nalezen.', 404);
                self::assertEligible($line);
                if (isset($already[$lineId])) throw new FundingWorkException('funding_work_line_already_allocated', 'Řádek je k tomuto zdroji už přiřazený. Upravte jeho částku.', 409);
                self::assertCapacity($line, $used[$lineId] ?? 0, $item['amount_cents']);
                $total += $item['amount_cents'];
            }
            self::assertBudget($source, $this->allocatedOnSource($supplier, $sourceId, null), $total);
            $this->insertAllocations($supplier, $periodRow, $sourceId, $wanted, $lines, $actor);
        });
        return $this->detail($supplier, $period, $sourceId, costs: false);
    }

    /** Nové vazby zdroje na ověřené řádky. @param array<int,array{amount_cents:int,note:?string}> $wanted @param array<int,array<string,mixed>> $lines */
    private function insertAllocations(int $supplier, array $period, int $sourceId, array $wanted, array $lines, int $actor): void
    {
        $lineIds = array_keys($wanted);
        $values = [];
        $params = [];
        foreach ($wanted as $lineId => $item) {
            $line = $lines[$lineId];
            $values[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
            // Dobropis zaúčtovaný už před přiřazením se počítá jako nepotvrzený (credit_notes_seen = 0), shodně
            // s J6 (NativeCostCoverage dá ke kontrole každý dobropis); potvrzení = Navázat znovu.
            array_push($params, $supplier, $sourceId, $lineId, $lineId, $line['entry_id'], $line['source_type'], $line['source_id'], $line['account_id'],
                $line['amount_cents'], $line['date'], 0, $item['amount_cents'], $item['note'], $actor);
        }
        $this->db->pdo()->prepare('INSERT INTO nonprofit_funding_work_allocations (supplier_id, source_id, line_id, linked_line_id, entry_id, entry_source_type, entry_source_id, account_id, line_amount_cents, entry_date, credit_notes_seen, amount_cents, note, created_by)
            VALUES ' . implode(', ', $values))->execute($params);
        $ids = $this->activeIds($supplier, 'cost', $sourceId, $lineIds);
        $lines = $this->withDocuments($supplier, $lines);
        $this->history($supplier, $sourceId, array_map(static fn(int $lineId) => ['allocation_created', null, $ids[$lineId], null, self::lineSnapshot($lines[$lineId]) + $wanted[$lineId]], $lineIds), null, $actor);
        $this->assertSharedCapacity($supplier, $period, array_map(static fn(int $lineId): array => [$lines[$lineId], $wanted[$lineId]['amount_cents']], $lineIds));
    }

    public function updateAllocation(int $supplier, int $period, int $allocationId, mixed $amount, mixed $note, int $expectedVersion, int $actor): array
    {
        $amount = self::cents($amount);
        $note = self::note($note);
        $sourceId = $this->guard->transaction(function () use ($supplier, $period, $allocationId, $amount, $note, $expectedVersion, $actor): int {
            $periodRow = $this->lockPeriod($supplier, $period);
            $allocation = $this->link($supplier, 'cost', $allocationId, false);
            $source = $this->writableSource($supplier, $period, $allocation['source_id'], null);
            $this->ledger->lockEntries($supplier, [$allocation['entry_id']]);
            $allocation = $this->link($supplier, 'cost', $allocationId, true);
            self::assertVersion($allocation, $expectedVersion);
            if ($amount > $allocation['amount_cents']) {
                // Zvýšení musí projít kapacitou řádku i rozpočtem; snížení je vždy v pořádku.
                if ($allocation['line_id'] === null) throw new FundingWorkException('funding_work_relink_required', 'Řádek deníku se změnil. Nejdřív vazbu navažte znovu.', 409);
                $line = $this->lineFor($supplier, $source['id'], 'cost', $allocation['line_id']);
                self::assertEligible($line);
                self::assertCapacity($line, $this->ledger->allocatedOnLines($supplier, [$line['id']], $allocationId)[$line['id']] ?? 0, $amount);
                self::assertBudget($source, $this->allocatedOnSource($supplier, $source['id'], $allocationId), $amount);
            }
            $this->db->pdo()->prepare('UPDATE nonprofit_funding_work_allocations SET amount_cents = ?, note = ?, row_version = row_version + 1, updated_by = ?, updated_at = NOW() WHERE supplier_id = ? AND id = ?')
                ->execute([$amount, $note, $actor, $supplier, $allocationId]);
            if (isset($line)) $this->assertSharedCapacity($supplier, $periodRow, [[$line, $amount]]);
            $this->history($supplier, $source['id'], [['allocation_updated', null, $allocationId,
                ['amount_cents' => $allocation['amount_cents'], 'note' => $allocation['note']], ['amount_cents' => $amount, 'note' => $note]]], null, $actor);
            return $source['id'];
        });
        return $this->detail($supplier, $period, $sourceId, costs: false);
    }

    public function removeAllocation(int $supplier, int $period, int $allocationId, int $expectedVersion, string $reason, int $actor): array
    {
        $reason = self::reason($reason, true);
        $sourceId = $this->guard->transaction(function () use ($supplier, $period, $allocationId, $expectedVersion, $reason, $actor): int {
            $this->lockPeriod($supplier, $period);
            $allocation = $this->link($supplier, 'cost', $allocationId, false);
            $source = $this->writableSource($supplier, $period, $allocation['source_id'], null);
            $allocation = $this->link($supplier, 'cost', $allocationId, true);
            self::assertVersion($allocation, $expectedVersion);
            $this->db->pdo()->prepare("UPDATE nonprofit_funding_work_allocations SET status = 'removed', row_version = row_version + 1, updated_by = ?, updated_at = NOW() WHERE supplier_id = ? AND id = ?")
                ->execute([$actor, $supplier, $allocationId]);
            $this->history($supplier, $source['id'], [['allocation_removed', null, $allocationId, self::lineAudit($allocation) + ['amount_cents' => $allocation['amount_cents']], null]], $reason, $actor);
            return $source['id'];
        });
        return $this->detail($supplier, $period, $sourceId, costs: false);
    }

    /**
     * Navázání přiřazení na aktuální řádek po přeúčtování, změně řádku nebo dobropisu. Cíl je týž řádek
     * (potvrzení změny), řádek téhož zápisu, nebo řádek zápisu téhož dokladu, vždy se stejným účtem.
     * Stornovaný zápis se znovu nenavazuje, přiřazení se odebere.
     */
    public function relinkAllocation(int $supplier, int $period, int $allocationId, int $lineId, mixed $amount, int $expectedVersion, int $actor): array
    {
        $amount = $amount === null ? null : self::cents($amount);
        $sourceId = $this->guard->transaction(function () use ($supplier, $period, $allocationId, $lineId, $amount, $expectedVersion, $actor): int {
            $periodRow = $this->lockPeriod($supplier, $period);
            $allocation = $this->link($supplier, 'cost', $allocationId, false);
            $source = $this->writableSource($supplier, $period, $allocation['source_id'], null);
            $this->ledger->lockEntries($supplier, [$allocation['entry_id'], ...$this->ledger->entryIdsOf($supplier, [$lineId])]);
            $allocation = $this->link($supplier, 'cost', $allocationId, true);
            self::assertVersion($allocation, $expectedVersion);
            $line = $this->lineFor($supplier, $source['id'], 'cost', $lineId);
            self::assertRelinkTarget($allocation, $line);
            self::assertEligible($line);
            $amount ??= $allocation['amount_cents'];
            if ($lineId !== $allocation['linked_line_id']) {
                $q = $this->db->pdo()->prepare('SELECT 1 FROM nonprofit_funding_work_allocations WHERE supplier_id = ? AND source_id = ? AND active_line_id = ? LOCK IN SHARE MODE');
                $q->execute([$supplier, $source['id'], $lineId]);
                if ($q->fetchColumn() !== false) throw new FundingWorkException('funding_work_line_already_allocated', 'Řádek je k tomuto zdroji už přiřazený. Upravte jeho částku.', 409);
            }
            self::assertCapacity($line, $this->ledger->allocatedOnLines($supplier, [$lineId], $allocationId)[$lineId] ?? 0, $amount);
            self::assertBudget($source, $this->allocatedOnSource($supplier, $source['id'], $allocationId), $amount);
            $this->db->pdo()->prepare('UPDATE nonprofit_funding_work_allocations SET line_id = ?, linked_line_id = ?, entry_id = ?, entry_source_type = ?, entry_source_id = ?, account_id = ?, line_amount_cents = ?, entry_date = ?, credit_notes_seen = ?, amount_cents = ?,
                row_version = row_version + 1, updated_by = ?, updated_at = NOW() WHERE supplier_id = ? AND id = ?')
                ->execute([$line['id'], $line['id'], $line['entry_id'], $line['source_type'], $line['source_id'], $line['account_id'], $line['amount_cents'], $line['date'], $line['credit_notes'], $amount, $actor, $supplier, $allocationId]);
            // Vazba na jiný řádek dosud z nákladu nic nebrala, na témž řádku se počítá jen zvýšení.
            $this->assertSharedCapacity($supplier, $periodRow, $allocation['line_id'] === $lineId && $amount <= $allocation['amount_cents'] ? [] : [[$line, $amount]]);
            $this->history($supplier, $source['id'], [['allocation_relinked', null, $allocationId, self::lineAudit($allocation) + ['amount_cents' => $allocation['amount_cents']],
                self::lineSnapshot($this->withDocuments($supplier, [$line])[0]) + ['amount_cents' => $amount]]], null, $actor);
            return $source['id'];
        });
        return $this->detail($supplier, $period, $sourceId, costs: false);
    }

    // ---------------------------------------------------------------- ruční částky dokladů u zdroje z dimenzí

    /**
     * Částka zadaná ručně pro doklad a účet místo dílu z dimenzí; 0 s důvodem náklad ze zdroje vyřadí. Doklad určí klíč
     * skupiny z detailu, nebo řádek deníku (i náklad mimo podmínku akce). Uloží i to, kolik měl zdroj na celém dokladu k dořešení;
     * dokud se to nezmění, je to vyřízené. Zdroj s podílem musí u takového dokladu zadat i náklady akce, jinak by se podíl
     * počítal z nejisté částky.
     *
     * @param array<string,mixed> $input document_key a account_id, nebo line_id; amount_cents, action_cents (null = vypočtené), unresolved_cents (co uživatel viděl, u dokladu k dořešení povinné), seen_net_cents, seen_claimed_cents a seen_action_cents (náklad dokladu, hrazené a náklady akce, které uživatel viděl, povinné), reason, expected_version (null = nová)
     */
    public function saveException(int $supplier, int $period, int $sourceId, array $input, int $actor): array
    {
        [$amount, $reason, $version] = self::exceptionInput($input);
        $action = $input['action_cents'] ?? null;
        $seen = $input['unresolved_cents'] ?? null;
        if ($amount === 0 && $reason === null) self::invalid('U vyřazení nákladu uveďte důvod.');
        $this->guard->transaction(function () use ($supplier, $period, $sourceId, $input, $amount, $action, $seen, $reason, $version, $actor): void {
            $periodRow = $this->lockPeriod($supplier, $period);
            $source = $this->writableSource($supplier, $period, $sourceId, null);
            if (!FundingWorkSources::fromDimensions($source)) throw new FundingWorkException('funding_work_source_dimensions', 'Ruční částku dokladu má jen zdroj, který bere náklady z dimenzí.', 409);
            $dimension = $this->claims->dimension($supplier, $periodRow);
            [$key, $account] = $this->exceptionTarget($supplier, $period, $dimension, $input);
            [$document, $group, $row] = self::group($dimension, $sourceId, $key, $account);
            $existing = $row['exception'] ?? null;
            $unresolved = $document['unresolved'][$sourceId] ?? 0;
            $current = self::manualState($document, $group, $sourceId);
            // I bez změny ruční částky se mohl změnit náklad dokladu nebo to, co z něj zdroj hradí; uložení by to tiše přepsalo.
            if (($existing['row_version'] ?? 0) !== ($version ?? 0) || ($seen ?? 0) !== $unresolved || [$input['seen_net_cents'], $input['seen_claimed_cents'], $input['seen_action_cents']] !== [$current['net_cents'], $current['claimed_cents'], $current['action_cents']]) {
                // Doklad nemusí být na stránce, kterou má uživatel načtenou, proto odpověď nese aktuální podklady.
                throw new FundingWorkException('funding_work_version_conflict', 'Doklad se mezitím změnil. Načtěte aktuální stav.', 409, ['unresolved_cents' => $unresolved, 'current' => $current]);
            }
            if ($existing !== null && [$existing['amount_cents'], $existing['action_cents'], $existing['unresolved_cents'], $existing['reason']] === [$amount, $action, $unresolved, $reason]) return;
            if (!$dimension->eligible($sourceId, $group['code'])) throw new FundingWorkException('funding_work_account_not_eligible', 'Účet nepatří mezi způsobilé účty zdroje. Má-li ho zdroj hradit, upravte účty v nastavení zdroje. Účet: ' . $group['code'], 422, ['account_code' => $group['code']]);
            $available = max(0, $group['available'][$sourceId]);
            if (max($amount, $action ?? 0) > $available) throw new FundingWorkException('funding_work_capacity_exceeded', 'Částka převyšuje náklad dokladu po opravách, který spadá do platnosti zdroje. Nejvýš lze zadat: ' . self::money($available), 422, ['capacity_cents' => $available]);
            if ($action === null && $unresolved > 0 && FundingClaimMath::needsAction($source) && $dimension->inAction($sourceId, $group['code'])) {
                throw new FundingWorkException('funding_work_action_required', 'Doklad má částku k dořešení a zdroj má podíl na nákladech akce. Zadejte i náklady akce.', 422, ['unresolved_cents' => $unresolved]);
            }
            $id = $this->writeException($supplier, $sourceId, $key, $account, $existing, $amount, $action, $unresolved, $reason, $actor);
            if ($amount > max(0, $row['claimed_cents'] ?? 0)) $this->assertSharedRoom($supplier, $periodRow, $key, $account, $amount, $sourceId);
            $audit = fn(int $cents, ?int $action, int $open): array => $this->exceptionAudit($supplier, $document, $key, $account, $cents, $action, $open);
            $this->history($supplier, $sourceId, [[$existing !== null ? 'exception_updated' : 'exception_created', null, null, $existing !== null ? $audit($existing['amount_cents'], $existing['action_cents'], $existing['unresolved_cents']) : null, $audit($amount, $action, $unresolved), $id]], $reason, $actor);
        });
        return $this->detail($supplier, $period, $sourceId, costs: false);
    }

    /** Zruší ruční částku; vrátí se díl z dimenzí. */
    public function removeException(int $supplier, int $period, int $exceptionId, int $expectedVersion, string $reason, int $actor): array
    {
        $reason = self::reason($reason, true);
        $sourceId = $this->guard->transaction(function () use ($supplier, $period, $exceptionId, $expectedVersion, $reason, $actor): int {
            $periodRow = $this->lockPeriod($supplier, $period);
            $q = $this->db->pdo()->prepare("SELECT * FROM nonprofit_funding_work_exceptions WHERE supplier_id = ? AND id = ? AND status = 'active' FOR UPDATE");
            $q->execute([$supplier, $exceptionId]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new FundingWorkException('funding_work_not_found', 'Ruční částka nebyla nalezena.', 404);
            $sourceId = (int) $row['source_id'];
            $this->writableSource($supplier, $period, $sourceId, null);
            self::assertVersion(['row_version' => (int) $row['row_version']], $expectedVersion);
            $this->db->pdo()->prepare("UPDATE nonprofit_funding_work_exceptions SET status = 'removed', row_version = row_version + 1, updated_by = ?, updated_at = NOW() WHERE supplier_id = ? AND id = ?")->execute([$actor, $supplier, $exceptionId]);
            $key = $row['doc_type'] . ':' . $row['doc_id'];
            $document = $this->claims->dimension($supplier, $periodRow)?->documentsOf([$key])[$key] ?? null;
            $this->history($supplier, $sourceId, [['exception_removed', null, null,
                $this->exceptionAudit($supplier, $document, $key, (int) $row['account_id'], (int) $row['amount_cents'], $row['action_cents'] === null ? null : (int) $row['action_cents'], (int) $row['unresolved_cents']), null, $exceptionId]], $reason, $actor);
            return $sourceId;
        });
        return $this->detail($supplier, $period, $sourceId, costs: false);
    }

    /** @param array<string,mixed> $input @return array{0:int,1:?string,2:?int} částka, důvod, očekávaná verze */
    private static function exceptionInput(array $input): array
    {
        if (array_diff(array_keys($input), ['document_key', 'account_id', 'line_id', 'amount_cents', 'action_cents', 'unresolved_cents', 'seen_net_cents', 'seen_claimed_cents', 'seen_action_cents', 'reason', 'expected_version']) !== []) self::invalid('Neznámé pole ruční částky.');
        $amount = $input['amount_cents'] ?? null;
        if (!is_int($amount) || $amount < 0 || $amount > self::MAX_CENTS) self::invalid('Částka nesmí být záporná a zadává se v haléřích.');
        $action = $input['action_cents'] ?? null;
        if ($action !== null && (!is_int($action) || $action < $amount || $action > self::MAX_CENTS)) self::invalid('Náklady akce se zadávají v haléřích a nesmí být nižší než částka hrazená ze zdroje.');
        if (isset($input['unresolved_cents']) && !is_int($input['unresolved_cents'])) self::invalid('Neplatná částka k dořešení.');
        foreach (['seen_net_cents', 'seen_claimed_cents', 'seen_action_cents'] as $field) if (!is_int($input[$field] ?? null)) self::invalid('Chybí náklad dokladu, částka hrazená ze zdroje nebo náklady akce, ze kterých ruční částka vychází. Načtěte stránku znovu.');
        $reason = $input['reason'] ?? '';
        if (!is_string($reason) || mb_strlen($reason) > 500) self::invalid('Důvod je příliš dlouhý (nejvýše 500 znaků).');
        $version = $input['expected_version'] ?? null;
        if ($version !== null && (!is_int($version) || $version <= 0)) self::invalid('Neplatná verze záznamu.');
        return [$amount, self::reason($reason, false), $version];
    }

    /** @return array{0:string,1:int} klíč dokladu a účet */
    private function exceptionTarget(int $supplier, int $period, FundingDimensionClaims $dimension, array $input): array
    {
        if (isset($input['line_id'])) {
            if (!is_int($input['line_id']) || isset($input['document_key']) || isset($input['account_id'])) self::invalid('Zadejte buď řádek deníku, nebo doklad a účet.');
            $q = $this->db->pdo()->prepare('SELECT l.entry_id, l.account_id FROM journal_entry_lines l JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id WHERE l.supplier_id = ? AND l.id = ? AND e.period_id = ?');
            $q->execute([$supplier, $input['line_id'], $period]);
            [$entry, $account] = $q->fetch(PDO::FETCH_NUM) ?: throw new FundingWorkException('funding_work_line_not_found', 'Řádek deníku nebyl nalezen.', 404);
            return [$dimension->keys([(int) $entry])[(int) $entry], (int) $account];
        }
        if (!is_string($input['document_key'] ?? null) || !preg_match('/^[a-z_]{1,40}:[1-9][0-9]{0,18}$/D', $input['document_key']) || !is_int($input['account_id'] ?? null)) self::invalid('Neplatný doklad nebo účet.');
        return [$input['document_key'], $input['account_id']];
    }

    /** @return array{0:array<string,mixed>,1:array<string,mixed>,2:?array<string,mixed>} doklad, účet dokladu a nárok zdroje */
    private static function group(FundingDimensionClaims $dimension, int $sourceId, string $key, int $account): array
    {
        $document = $dimension->documentsOf([$key])[$key] ?? null;
        $group = $document['accounts'][$account] ?? throw new FundingWorkException('funding_work_not_found', 'Doklad s tímto nákladovým účtem v období není.', 404);
        if ($document['unreadable']) self::unreadable();
        return [$document, $group, $group['sources'][$sourceId] ?? null];
    }

    private static function unreadable(): never
    {
        throw new FundingWorkException('funding_work_document_unreadable', 'Opravy dokladu nejde spolehlivě určit, částku proto nejde změnit.', 409);
    }

    /** Nové ruční částky zdroje najednou, s verzí podle {@see self::FIRST_VERSION}. @param list<array<string,mixed>> $rows */
    private function insertExceptions(int $supplier, int $sourceId, array $rows, int $actor): void
    {
        foreach (array_chunk($rows, 1000) as $chunk) {
            $params = [];
            foreach ($chunk as $row) {
                $key = [$supplier, $sourceId, $row['doc_type'], $row['doc_id'], $row['account_id']];
                array_push($params, ...$key, ...[$row['amount_cents'], $actor], ...$key);
            }
            $this->db->pdo()->prepare("INSERT INTO nonprofit_funding_work_exceptions (supplier_id, source_id, doc_type, doc_id, account_id, amount_cents, created_by, row_version) VALUES "
                . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?, ?, ' . self::FIRST_VERSION . ')')))->execute($params);
        }
    }

    /** Aktivní ruční částky zdroje podle dokladu a účtu. @return array<string,int> */
    private function exceptionIds(int $supplier, int $sourceId): array
    {
        $q = $this->db->pdo()->prepare("SELECT CONCAT(doc_type, ':', doc_id, '|', account_id), id FROM nonprofit_funding_work_exceptions WHERE supplier_id = ? AND source_id = ? AND status = 'active'");
        $q->execute([$supplier, $sourceId]);
        return array_map(intval(...), $q->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** @param ?array{id:int} $existing */
    private function writeException(int $supplier, int $sourceId, string $key, int $account, ?array $existing, int $amount, ?int $action, int $unresolved, ?string $reason, int $actor): int
    {
        if ($existing !== null) {
            $this->db->pdo()->prepare('UPDATE nonprofit_funding_work_exceptions SET amount_cents = ?, action_cents = ?, unresolved_cents = ?, reason = ?, row_version = row_version + 1, updated_by = ?, updated_at = NOW() WHERE supplier_id = ? AND id = ?')
                ->execute([$amount, $action, $unresolved, $reason, $actor, $supplier, $existing['id']]);
            return $existing['id'];
        }
        [$type, $id] = explode(':', $key, 2);
        $this->db->pdo()->prepare('INSERT INTO nonprofit_funding_work_exceptions (supplier_id, source_id, doc_type, doc_id, account_id, amount_cents, action_cents, unresolved_cents, reason, created_by, row_version) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ' . self::FIRST_VERSION . ')')
            ->execute([$supplier, $sourceId, $type, $id, $account, $amount, $action, $unresolved, $reason, $actor, $supplier, $sourceId, $type, $id, $account]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    /** Doklad do historie i s číslem; klíč `document_symbol` anonymizace zná. */
    private function exceptionAudit(int $supplier, ?array $document, string $key, int $account, int $amount, ?int $action = null, int $unresolved = 0, ?array $owners = null): array
    {
        $entry = $document['entry_id'] ?? 0;
        $owner = $entry > 0 ? ($owners ?? $this->journal->documentOwners($supplier, [$entry]))[$entry] ?? null : null;
        return ['document_key' => $key, 'account_id' => $account, 'account_code' => $document['accounts'][$account]['code'] ?? null, 'amount_cents' => $amount] + ($action === null ? [] : ['action_cents' => $action])
            + ($unresolved === 0 ? [] : ['unresolved_cents' => $unresolved]) + ($owner === null ? [] : ['document' => ['type' => $owner['type'], 'id' => $owner['id'], 'document_symbol' => $owner['number']]]);
    }

    private function assertNoExceptions(int $supplier, int $sourceId, string $message): void
    {
        $q = $this->db->pdo()->prepare("SELECT COUNT(*) FROM nonprofit_funding_work_exceptions WHERE supplier_id = ? AND source_id = ? AND status = 'active' LOCK IN SHARE MODE");
        $q->execute([$supplier, $sourceId]);
        $count = (int) $q->fetchColumn();
        if ($count > 0) throw new FundingWorkException('funding_work_source_has_exceptions', $message, 409, ['exception_count' => $count]);
    }

    /**
     * Nová nebo zvýšená ruční vazba se musí vejít i vedle zdrojů, které týž náklad berou z dimenzí. Volá se po zápisu, takže nárok
     * přepočítá stejný výpočet, který ho pak ukáže.
     *
     * @param list<array{0:array<string,mixed>,1:int}> $lines řádek a částka jeho nové nebo zvýšené vazby
     */
    private function assertSharedCapacity(int $supplier, array $period, array $lines): void
    {
        $dimension = $this->claims->dimension($supplier, $period);
        if ($dimension === null) return;
        $keys = $dimension->keys(array_values(array_unique(array_map(static fn(array $item): int => $item[0]['entry_id'], $lines))));
        $documents = $dimension->documentsOf(array_values(array_unique($keys)));
        foreach ($lines as [$line, $cents]) if ($cents > 0) {
            $document = $documents[$keys[$line['entry_id']]] ?? null;
            $group = $document['accounts'][$line['account_id']] ?? null;
            $claims = array_filter($group['sources'] ?? [], static fn(array $row): bool => $row['claimed_cents'] > 0);
            if ($claims !== [] && $document['unreadable']) self::unreadable();
            if ($claims !== [] && ($free = $group['free'][$line['id']] ?? 0) < 0) $this->capacityExceeded($cents + $free, array_keys($claims));
        }
    }

    /** Zvýšená ruční částka zdroje se musí vejít vedle ostatních. Překryv, kterého se ukládaný zdroj neúčastní, ji neblokuje. */
    private function assertSharedRoom(int $supplier, array $period, string $key, int $account, int $cents, int $saved): void
    {
        $group = $this->claims->dimension($supplier, $period)->documentsOf([$key])[$key]['accounts'][$account] ?? null;
        $over = max(-($group['room_cents'] ?? 0), $group['sources'][$saved]['reasons']['overclaimed'] ?? 0);
        if ($over <= 0) return;
        $this->capacityExceeded($cents - $over, array_keys(array_diff_key(array_filter($group['sources'], static fn(array $row): bool => $row['claimed_cents'] > 0), [$saved => true])));
    }

    /** @param list<int> $others zdroje z dimenzí, které náklad čerpají */
    private function capacityExceeded(int $free, array $others): never
    {
        throw new FundingWorkException('funding_work_capacity_exceeded', ($others === [] ? 'Náklad už čerpá zdroj s ručními vazbami.' : 'Náklad už z dimenzí čerpá jiný zdroj.') . ' Volné zbývá: ' . self::money(max(0, $free)), 422, ['capacity_cents' => max(0, $free), 'source_ids' => $others]);
    }

    // ---------------------------------------------------------------- kontroly

    /** @param list<int> $lineIds */
    private function attachIncomes(int $supplier, array $source, array $lineIds, int $actor): void
    {
        $this->ledger->lockEntries($supplier, $this->ledger->entryIdsOf($supplier, $lineIds));
        $lines = $this->freeIncomes($supplier, $source['id'], $lineIds);
        $values = [];
        $params = [];
        foreach ($lineIds as $lineId) {
            $line = $lines[$lineId];
            $values[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
            array_push($params, $supplier, $source['id'], $lineId, $lineId, $line['entry_id'], $line['source_type'], $line['source_id'], $line['account_id'], $line['amount_cents'], $line['date'], $actor);
        }
        $this->db->pdo()->prepare('INSERT INTO nonprofit_funding_work_incomes (supplier_id, source_id, line_id, linked_line_id, entry_id, entry_source_type, entry_source_id, account_id, amount_cents, entry_date, created_by) VALUES ' . implode(', ', $values))
            ->execute($params);
        $ids = $this->activeIds($supplier, 'income', $source['id'], $lineIds);
        $this->history($supplier, $source['id'], array_map(static fn(int $lineId) => ['income_added', $ids[$lineId], null, null, self::lineSnapshot($lines[$lineId])], $lineIds), null, $actor);
    }

    /** Výnosové řádky, které zdroj může dostat. @param list<int> $lineIds @param ?array<string,mixed> $draft neuložený zdroj z náhledu, čte se bez zámku @return array<int,array<string,mixed>> */
    private function freeIncomes(int $supplier, int $sourceId, array $lineIds, ?array $draft = null): array
    {
        $lines = $this->ledger->linesFor($supplier, $sourceId, 'income', $lineIds, $draft);
        foreach ($lineIds as $lineId) self::assertEligible($lines[$lineId] ?? throw new FundingWorkException('funding_work_line_not_found', 'Řádek deníku nebyl nalezen.', 404));
        $this->assertIncomeFree($supplier, $lineIds, null, $draft === null);
        return $lines;
    }

    /** Výnosový řádek smí patřit jen jednomu aktivnímu zdroji (pojistkou je i unikátní index). @param list<int> $lineIds */
    private function assertIncomeFree(int $supplier, array $lineIds, ?int $exceptIncome, bool $lock = true): void
    {
        $q = $this->db->pdo()->prepare('SELECT 1 FROM nonprofit_funding_work_incomes WHERE supplier_id = ? AND id <> ? AND active_line_id IN (' . self::marks($lineIds) . ') LIMIT 1' . ($lock ? ' LOCK IN SHARE MODE' : ''));
        $q->execute([$supplier, $exceptIncome ?? 0, ...$lineIds]);
        if ($q->fetchColumn() !== false) throw new FundingWorkException('funding_work_income_used', 'Výnosový řádek už patří jinému zdroji.', 409);
    }

    /** Důvod nezpůsobilosti z FundingWorkLedger::problemSql (jediné pravidlo pro nabídku, stav i zápis). */
    private static function assertEligible(array $line): void
    {
        if ($line['problem'] === null) return;
        [$code, $message, $status] = self::PROBLEMS[$line['problem']] ?? ['funding_work_line_ineligible', 'Řádek nelze přiřadit.', 422];
        throw new FundingWorkException($code, $message, $status);
    }

    private static function assertCapacity(array $line, int $usedByOthers, int $amount): void
    {
        $free = $line['amount_cents'] - $usedByOthers;
        if ($amount > $free) {
            throw new FundingWorkException('funding_work_capacity_exceeded', 'Částka převyšuje nepřiřazenou část řádku. Volné zbývá: ' . self::money(max(0, $free)), 422, ['capacity_cents' => max(0, $free)]);
        }
    }

    private static function assertBudget(array $source, int $allocated, int $amount): void
    {
        $free = $source['budget_cents'] - $allocated;
        if ($amount > $free) {
            throw new FundingWorkException('funding_work_budget_exceeded', 'Přiřazení překračuje rozpočet zdroje. Zbývá: ' . self::money(max(0, $free)), 422, ['remaining_cents' => max(0, $free)]);
        }
    }

    private static function assertVersion(array $row, int $expected): void
    {
        if ($row['row_version'] !== $expected) throw new FundingWorkException('funding_work_version_conflict', 'Záznam mezitím změnil jiný uživatel. Načtěte aktuální stav.', 409);
    }

    /** Cíl navázání: týž řádek, nebo řádek téhož zápisu či zápisu téhož dokladu, se stejným účtem. */
    private static function assertRelinkTarget(array $link, array $line): void
    {
        if ($line['reversed'] || $line['is_reversal']) throw new FundingWorkException('funding_work_line_reversed', 'Stornovaný zápis nelze znovu navázat. Vazbu odeberte.', 409);
        if ($line['id'] === $link['linked_line_id'] && $link['line_id'] !== null) return;
        if ($line['account_id'] === $link['account_id'] && self::sameDocument($link, $line)) return;
        throw new FundingWorkException('funding_work_relink_invalid', 'Znovu navázat lze jen na řádek téhož zápisu nebo dokladu se stejným účtem.');
    }

    private static function sameDocument(array $link, array $line): bool
    {
        return $line['entry_id'] === $link['entry_id']
            || ($link['entry_source_id'] !== null && $line['source_type'] === $link['entry_source_type'] && $line['source_id'] === $link['entry_source_id']);
    }

    // ---------------------------------------------------------------- doplnění detailu

    /**
     * Pro vazby ke kontrole nabídne řádky téhož zápisu nebo dokladu se stejným účtem, které splňují podmínky
     * zdroje (jeden dotaz pro výnosy a jeden pro náklady). Bez takového řádku se „Navázat znovu“ nenabídne.
     * Stornovaná vazba dostane nabídku jen z nového zápisu téhož dokladu (storno a nové zaúčtování).
     */
    private function attachRelinkCandidates(int $supplier, int $period, int $sourceId, array &$incomes, array &$allocations): void
    {
        $open = static fn(array $row) => $row['state'] !== FundingClaims::STATE_OK;
        $pick = static fn(array $row, array $lines) => $open($row) ? array_values(array_filter($lines, static fn(array $line) => $line['account_id'] === $row['account_id'] && self::sameDocument($row, $line))) : [];
        $pending = array_values(array_filter($incomes, $open));
        $lines = $pending === [] ? [] : $this->ledger->relinkCandidates($supplier, $period, $sourceId, 'income', $pending);
        foreach ($incomes as &$income) $income['relink_candidates'] = $pick($income, $lines);
        unset($income);
        $pending = array_values(array_filter($allocations, $open));
        $lines = $pending === [] ? [] : $this->ledger->relinkCandidates($supplier, $period, $sourceId, 'cost', $pending);
        foreach ($allocations as &$allocation) $allocation['relink_candidates'] = $pick($allocation, $lines);
        unset($allocation);
    }

    /** Výnos ve zdroji J6 i náklad čerpaný v potvrzeném J6 nesou klíč zdroje; jde jen o upozornění. */
    private function attachConfirmedLinks(int $supplier, array &$incomes, array &$allocations): void
    {
        $members = [];
        foreach ($this->confirmed->latest($supplier) as $key => $row) foreach ($row['policy']['source_members'] as $member) $members[$member] = (string) $key;
        foreach ($incomes as &$income) $income['confirmed_source_key'] = $members['line:' . $income['linked_line_id']] ?? null;
        unset($income);
        $uses = $allocations === [] ? [] : $this->confirmedCostUses($supplier);
        foreach ($allocations as &$allocation) $allocation['confirmed_source_key'] = $uses[$allocation['linked_line_id']] ?? null;
        unset($allocation);
    }

    /** Nákladové řádky čerpané potvrzenými zdroji J6 (aktuální i neaktuální posouzení). @return array<int,string> */
    private function confirmedCostUses(int $supplier): array
    {
        $out = [];
        foreach ($this->confirmedUse->read($supplier)['sources'] as $source) {
            foreach ($source['uses'] as $use) {
                if (preg_match('/^line:([1-9][0-9]*)$/D', (string) ($use['cost']['id'] ?? ''), $m)) $out[(int) $m[1]] ??= (string) $source['source_key'];
            }
        }
        return $out;
    }

    /** Stav úhrady přijaté faktury, ze které náklad pochází (jen informace, SSOT PurchaseSettledExpr). */
    private function attachPaymentState(int $supplier, array &$allocations): void
    {
        $ids = [];
        foreach ($allocations as $row) if (($row['line']['source_type'] ?? null) === 'purchase_invoice' && $row['line']['source_id'] !== null) $ids[] = $row['line']['source_id'];
        $states = [];
        if ($ids !== []) {
            $ids = array_values(array_unique($ids));
            $q = $this->db->pdo()->prepare('SELECT pi.id, pi.amount_to_pay, ' . PurchaseSettledExpr::settled('pi') . ' AS settled FROM purchase_invoices pi WHERE pi.supplier_id = ? AND pi.id IN (' . self::marks($ids) . ')');
            $q->execute([$supplier, ...$ids]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $toPay = (float) $r['amount_to_pay']; $settled = (float) $r['settled'];
                $states[(int) $r['id']] = $settled >= $toPay - 0.005 ? 'paid' : ($settled > 0.005 ? 'partial' : 'unpaid');
            }
        }
        foreach ($allocations as &$allocation) {
            $line = $allocation['line'];
            $allocation['payment_state'] = ($line['source_type'] ?? null) === 'purchase_invoice' ? ($states[(int) $line['source_id']] ?? null) : null;
        }
        unset($allocation);
    }

    // ---------------------------------------------------------------- data

    private function period(int $supplier, int $period, bool $lock): array
    {
        $q = $this->db->pdo()->prepare('SELECT id, starts_on, ends_on, status FROM accounting_periods WHERE supplier_id = ? AND id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute([$supplier, $period]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new FundingWorkException('funding_work_period_not_found', 'Účetní období nebylo nalezeno.', 404);
        return ['id' => (int) $row['id'], 'starts_on' => $row['starts_on'], 'ends_on' => $row['ends_on'], 'status' => $row['status']];
    }

    /** Uzavřené období evidenci nemění; zámek podaného DPH (locked_until) ji neblokuje, nejde o účetní zápis. */
    private function lockPeriod(int $supplier, int $period): array
    {
        return self::assertOpen($this->period($supplier, $period, true));
    }

    private static function assertOpen(array $period): array
    {
        if (AccountingPeriodStatus::isClosed($period['status'])) throw new FundingWorkException('funding_work_period_closed', 'V uzavřeném účetním období nelze měnit evidenci čerpání.', 409);
        return $period;
    }

    /** Výpočet z dimenzí, jen když ho některý ze zdrojů potřebuje. @param array<array<string,mixed>> $sources */
    private function dimension(int $supplier, array $period, array $sources): ?FundingDimensionClaims
    {
        return array_any($sources, static fn(array $source): bool => FundingWorkSources::fromDimensions($source) && $source['status'] === 'active') ? $this->claims->dimension($supplier, $period) : null;
    }

    private function source(int $supplier, int $period, int $id, bool $lock): array
    {
        return $this->sources->rows($supplier, 's.period_id = ? AND s.id = ?', [$period, $id], $lock)[$id]
            ?? throw new FundingWorkException('funding_work_not_found', 'Zdroj nebyl nalezen.', 404);
    }

    private function writableSource(int $supplier, int $period, int $id, ?int $expectedVersion, bool $lock = true): array
    {
        $source = $this->source($supplier, $period, $id, $lock);
        if ($source['status'] !== 'active') throw new FundingWorkException('funding_work_source_cancelled', 'Zrušený zdroj nelze měnit.', 409);
        if ($expectedVersion !== null) self::assertVersion($source, $expectedVersion);
        return $source;
    }

    private function link(int $supplier, string $kind, int $id, bool $lock): array
    {
        $table = $kind === 'income' ? 'nonprofit_funding_work_incomes' : 'nonprofit_funding_work_allocations';
        $q = $this->db->pdo()->prepare("SELECT * FROM $table WHERE supplier_id = ? AND id = ? AND status = 'active'" . ($lock ? ' FOR UPDATE' : ''));
        $q->execute([$supplier, $id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new FundingWorkException('funding_work_not_found', $kind === 'income' ? 'Výnos zdroje nebyl nalezen.' : 'Přiřazení nebylo nalezeno.', 404);
        return FundingClaims::linkRow($row);
    }

    private function lineFor(int $supplier, int $sourceId, string $kind, int $lineId): array
    {
        return $this->ledger->linesFor($supplier, $sourceId, $kind, [$lineId])[$lineId]
            ?? throw new FundingWorkException('funding_work_line_not_found', 'Řádek deníku nebyl nalezen.', 404);
    }

    /** Id právě vložených aktivních vazeb podle řádku (jeden dotaz místo lastInsertId v cyklu). @return array<int,int> */
    private function activeIds(int $supplier, string $kind, int $sourceId, array $lineIds): array
    {
        $table = $kind === 'income' ? 'nonprofit_funding_work_incomes' : 'nonprofit_funding_work_allocations';
        $q = $this->db->pdo()->prepare("SELECT active_line_id, id FROM $table WHERE supplier_id = ? AND source_id = ? AND active_line_id IN (" . self::marks($lineIds) . ')');
        $q->execute([$supplier, $sourceId, ...$lineIds]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_NUM) as [$line, $id]) $out[(int) $line] = (int) $id;
        return $out;
    }

    private function allocatedOnSource(int $supplier, int $sourceId, ?int $exceptAllocation, bool $lock = true): int
    {
        $q = $this->db->pdo()->prepare("SELECT COALESCE(SUM(amount_cents), 0) FROM nonprofit_funding_work_allocations WHERE supplier_id = ? AND source_id = ? AND status = 'active' AND id <> ?" . ($lock ? ' LOCK IN SHARE MODE' : ''));
        $q->execute([$supplier, $sourceId, $exceptAllocation ?? 0]);
        return (int) $q->fetchColumn();
    }

    /**
     * Poskytovatel, druhy činnosti a potvrzený zdroj patří firmě. Druh činnosti, který mezitím zmizel
     * z číselníku, se u úpravy zdroje tiše vypustí: smazat jde jen hodnotu bez řádků deníku (FK RESTRICT),
     * takže jeho vypuštění nemění, které náklady zdroj splňují.
     */
    private function assertReferences(int $supplier, array $data, ?array $existing, bool $lock = true): array
    {
        // Zamykací čtení: souběžné smazání poskytovatele počká, místo aby zápis zdroje spadl na cizím klíči (1452 = 500).
        $q = $this->db->pdo()->prepare('SELECT 1 FROM clients WHERE supplier_id = ? AND id = ?' . ($lock ? ' LOCK IN SHARE MODE' : ''));
        $q->execute([$supplier, $data['provider_id']]);
        if ($q->fetchColumn() === false) self::invalid('Poskytovatel nebyl nalezen.');
        if ($data['activity_kind_ids'] !== []) {
            $q = $this->db->pdo()->prepare("SELECT v.id FROM dimension_values v JOIN dimension_types t ON t.id = v.type_id AND t.supplier_id = v.supplier_id
                WHERE v.supplier_id = ? AND t.system_key = 'activity_kind' AND v.id IN (" . self::marks($data['activity_kind_ids']) . ')');
            $q->execute([$supplier, ...$data['activity_kind_ids']]);
            $found = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
            $missing = array_diff($data['activity_kind_ids'], $found);
            if ($missing !== [] && array_diff($missing, $existing['activity_kind_ids'] ?? []) !== []) self::invalid('Druh činnosti nepatří této firmě.');
            $data['activity_kind_ids'] = array_values(array_intersect($data['activity_kind_ids'], $found));
        }
        if ($data['legacy_source_key'] !== null && !array_key_exists($data['legacy_source_key'], $this->confirmed->latest($supplier))) self::invalid('Potvrzený zdroj nebyl nalezen.');
        $this->conditions->assert($supplier, $data, $existing, $lock);
        return $data;
    }

    /**
     * Neměnná historie zdroje (víceřádkový INSERT) a jeden záznam auditní stopy na akci.
     * @param list<array{0:string,1:?int,2:?int,3:?array,4:?array,5?:int}> $events [akce, výnos, přiřazení, před, po, ruční částka dokladu]
     */
    private function history(int $supplier, int $source, array $events, ?string $reason, int $actor): void
    {
        if ($events === []) return;
        // Po dávkách: dotaz smí mít nejvýš 65 535 parametrů a zapnutí podmínek uvolní všechny vazby zdroje.
        foreach (array_chunk($events, 1000) as $chunk) {
            $values = [];
            $params = [];
            foreach ($chunk as $event) {
                [$action, $income, $allocation, $before, $after] = $event;
                $values[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
                array_push($params, $supplier, $source, $income, $allocation, $event[5] ?? null, $action,
                    $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE), $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE), $reason, $actor);
            }
            $this->db->pdo()->prepare('INSERT INTO nonprofit_funding_work_history (supplier_id, source_id, income_id, allocation_id, exception_id, action, before_json, after_json, reason, created_by) VALUES ' . implode(', ', $values))
                ->execute($params);
        }
        $grouped = [];
        foreach ($events as $event) {
            [$action, $income, $allocation, $before, $after] = $event;
            $grouped[$action][] = array_filter(['income_id' => $income, 'allocation_id' => $allocation, 'exception_id' => $event[5] ?? null, 'before' => $before, 'after' => $after], static fn($v) => $v !== null);
        }
        foreach ($grouped as $action => $items) {
            $payload = count($items) === 1 ? $items[0] : ['items' => $items];
            if ($reason !== null) $payload['reason'] = $reason;
            $this->activity->log('nonprofit_funding_work.' . $action, $actor, 'nonprofit_funding_work_source', $source, $payload, null, null, $supplier);
        }
    }

    // ---------------------------------------------------------------- vstupy

    /** @return array<string,mixed> */
    private function normalize(array $input, bool $create): array
    {
        $fields = ['provider_id', 'kind', 'title', 'contract_ref', 'budget_cents', 'valid_from', 'valid_to', 'activity_kind_ids', 'account_prefixes', 'legacy_source_key'];
        $allowed = [...$fields, ...FundingConditions::FIELDS, ...($create ? ['income_line_ids'] : [])];
        if (array_diff(array_keys($input), $allowed) !== []) self::invalid('Neznámé pole zdroje.');
        $provider = $input['provider_id'] ?? null;
        if (!is_int($provider) || $provider <= 0) self::invalid('Vyberte poskytovatele.');
        if (!in_array($input['kind'] ?? null, self::KINDS, true)) self::invalid('Neznámý druh zdroje.');
        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        if ($title === '' || mb_strlen($title) > 255) self::invalid('Název zdroje je povinný (nejvýše 255 znaků).');
        $contract = $input['contract_ref'] ?? null;
        if ($contract !== null && !is_string($contract)) self::invalid('Číslo smlouvy musí být text.');
        $contract = $contract === null || trim($contract) === '' ? null : trim($contract);
        if ($contract !== null && mb_strlen($contract) > 100) self::invalid('Číslo smlouvy je příliš dlouhé.');
        $budget = self::cents($input['budget_cents'] ?? null);
        foreach (['valid_from', 'valid_to'] as $field) {
            if (!is_string($input[$field] ?? null) || !IsoDate::isValid($input[$field])) self::invalid('Neplatné datum způsobilosti.');
        }
        if ($input['valid_from'] > $input['valid_to']) self::invalid('Období způsobilosti je obrácené.');
        $activities = $input['activity_kind_ids'] ?? [];
        if (!is_array($activities) || !array_is_list($activities) || count($activities) > 200) self::invalid('Neplatný seznam druhů činnosti.');
        foreach ($activities as $id) if (!is_int($id) || $id <= 0) self::invalid('Neplatný druh činnosti.');
        $prefixes = FundingConditions::prefixes($input['account_prefixes'] ?? []);
        $legacy = $input['legacy_source_key'] ?? null;
        if ($legacy !== null && (!is_string($legacy) || !preg_match('/^[A-Za-z0-9_.:-]{1,80}$/D', $legacy))) self::invalid('Neplatný odkaz na potvrzený zdroj.');
        $activities = array_values(array_unique($activities));
        sort($activities, SORT_NUMERIC);
        $out = ['provider_id' => $provider, 'kind' => $input['kind'], 'title' => $title, 'contract_ref' => $contract, 'budget_cents' => $budget,
            'valid_from' => $input['valid_from'], 'valid_to' => $input['valid_to'], 'activity_kind_ids' => $activities, 'account_prefixes' => $prefixes, 'legacy_source_key' => $legacy] + FundingConditions::normalize($input, self::MAX_CENTS);
        if ($create) $out['income_line_ids'] = isset($input['income_line_ids']) ? self::ids($input['income_line_ids'], 'Neplatné výnosové řádky.', true) : [];
        return $out;
    }

    /** @return list<int> */
    private static function ids(mixed $ids, string $message, bool $allowEmpty = false): array
    {
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > 500 || (!$allowEmpty && $ids === [])) self::invalid($message);
        foreach ($ids as $id) if (!is_int($id) || $id <= 0) self::invalid($message);
        if (count(array_unique($ids)) !== count($ids)) self::invalid($message);
        return $ids;
    }

    private static function marks(array $ids): string
    {
        return implode(',', array_fill(0, count($ids), '?'));
    }

    private static function cents(mixed $value): int
    {
        if (!is_int($value) || $value <= 0 || $value > self::MAX_CENTS) self::invalid('Částka musí být kladná, v haléřích.');
        return $value;
    }

    private static function note(mixed $note): ?string
    {
        if ($note === null) return null;
        if (!is_string($note)) self::invalid('Poznámka musí být text.');
        $note = trim($note);
        if (mb_strlen($note) > 500) self::invalid('Poznámka je příliš dlouhá (nejvýše 500 znaků).');
        return $note === '' ? null : $note;
    }

    private static function reason(string $reason, bool $required): ?string
    {
        $reason = trim($reason);
        if ($required && $reason === '') self::invalid('Uveďte důvod.');
        if (mb_strlen($reason) > 1000) self::invalid('Důvod je příliš dlouhý.');
        return $reason === '' ? null : $reason;
    }

    private static function lineSnapshot(array $line): array
    {
        return ['line_id' => $line['id'], 'entry_id' => $line['entry_id'], 'account_code' => $line['account_code'], 'line_amount_cents' => $line['amount_cents'],
            'date' => $line['date'], 'document_no' => $line['document_no']] + (isset($line['document']) ? ['document' => $line['document']] : []);
    }

    /**
     * Doplní řádkům doklad zápisu pro historii: interní doklad a skupina zaúčtování ztrácejí vazbu na zápis
     * jeho smazáním, soupiska dokladů ho pak pozná jen odsud ({@see self::costLinks()}).
     *
     * @template K of array-key
     * @param array<K,array<string,mixed>> $lines
     * @return array<K,array<string,mixed>>
     */
    private function withDocuments(int $supplier, array $lines): array
    {
        $owners = $this->journal->documentOwners($supplier, array_column($lines, 'entry_id'));
        // Klíč `document_symbol` má v anonymizaci stejné pravidlo jako číslo faktury (TextScrubber).
        return array_map(static function (array $line) use ($owners): array {
            $owner = $owners[$line['entry_id']] ?? null;
            return $line + ['document' => $owner === null ? null : ['type' => $owner['type'], 'id' => $owner['id'], 'document_symbol' => $owner['number']]];
        }, $lines);
    }

    private static function lineAudit(array $link): array
    {
        return ['line_id' => $link['linked_line_id'], 'entry_id' => $link['entry_id'], 'line_amount_cents' => $link['line_amount_cents'] ?? $link['amount_cents'], 'date' => $link['entry_date']];
    }

    /** Nastavení zdroje do historie; pole dimenzí a položky rozpočtu jen u zdroje, který je má. */
    private function sourceAudit(int $supplier, array $source): array
    {
        $audit = array_intersect_key($source, array_flip(['provider_id', 'kind', 'title', 'contract_ref', 'budget_cents', 'valid_from', 'valid_to', 'activity_kind_ids', 'account_prefixes', 'legacy_source_key', 'status'])) + array_filter(['budget_items' => $source['budget_items']]);
        return FundingWorkSources::fromDimensions($source) ? $audit + array_intersect_key($source, array_flip(array_diff(FundingConditions::FIELDS, ['budget_items']))) + ['conditions_label' => $this->conditions->labels($supplier, $source['conditions'])] : $audit;
    }

    private static function money(int $cents): string
    {
        return number_format($cents / 100, 2, ',', "\u{00a0}") . "\u{00a0}Kč";
    }

    private static function invalid(string $message): never
    {
        throw new FundingWorkException('funding_work_invalid', $message);
    }
}
