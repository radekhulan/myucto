<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Service\Accounting\JournalLineAmount;
use PDO;

/**
 * Kontext jedné stránky podkladů pracovní plochy J6: doklad, popis a protistrana zápisu, název druhu
 * činnosti a u konceptu rozhodnutí k řádkům stránky.
 *
 * Řádky podkladů se nemění: kontext jde do odpovědi vedle nich a volá se až nad odříznutou stránkou
 * (po ověření otisku chunku), takže otisk řádků i stránek zůstává stejný. Doklad a popis se čtou
 * ze současného deníku: zápis, který od zachycení podkladů zmizel, v kontextu chybí a podklad platí dál.
 */
final readonly class J6SourcePageContext
{
    /** Strop řádků jedné stránky (meze stránkování podkladů v J6NonprofitTaxAction). */
    public const MAX_ROWS = 100;
    /** Chyby, jejichž hláška pojmenuje řádek dokladem ({@see withErrorLines()}). */
    private const array NAMED_ROW_ERRORS = ['nonprofit_tax_facts_incomplete', 'nonprofit_tax_review_required',
        'nonprofit_tax_funding_native_credit_note', 'nonprofit_funding_cost_overcovered'];

    public function __construct(private Connection $db, private JournalEntryRepository $journal) {}

    /**
     * @param list<array<string,mixed>> $rows řádky stránky podkladů beze změny
     * @param ?int $draftId koncept, jehož rozhodnutí se k řádkům připojí; null u zmrazeného posouzení
     * @return array{entries: array<int,array<string,mixed>>, activity_kinds: array<int,array{code:?string,name:?string}>, decisions?: array<string,array<string,mixed>>}
     */
    public function forRows(int $supplierId, array $rows, ?int $draftId = null): array
    {
        if ($supplierId <= 0 || ($draftId !== null && $draftId <= 0)) throw new \InvalidArgumentException('Source page context identity is invalid.');
        if (count($rows) > self::MAX_ROWS) throw new \InvalidArgumentException('Source page context accepts at most 100 rows.');
        $entryIds = [];
        $kindIds = [];
        $sourceIds = [];
        foreach ($rows as $row) {
            if (is_int($row['entry_id'] ?? null) && $row['entry_id'] > 0) $entryIds[$row['entry_id']] = $row['entry_id'];
            if (is_int($row['activity_kind_id'] ?? null) && $row['activity_kind_id'] > 0) $kindIds[$row['activity_kind_id']] = $row['activity_kind_id'];
            if (is_string($row['id'] ?? null)) $sourceIds[$row['id']] = $row['id'];
        }
        $out = ['entries' => $this->entries($supplierId, array_values($entryIds)),
            'activity_kinds' => $this->activityKinds($supplierId, array_values($kindIds))];
        if ($draftId !== null) $out['decisions'] = $this->decisions($supplierId, $draftId, array_values($sourceIds));
        return $out;
    }

    /**
     * Řádky deníku zmíněné na stránce kolekce konceptu (rozhodnutí, fondy, vazby, členové fondu), náhledu nebo
     * zmrazeného posouzení (rozhodnutí, čerpání, reference a historie financování): datum, doklad,
     * popis a protistrana zápisu, aby plocha neukazovala holé `line:<id>`. Řádek se čte jedním dotazem po
     * primárním klíči s omezením na firmu, údaje zápisu stejnou cestou jako kontext stránky podkladů. Id, které
     * není řádkem deníku firmy (smazaný zápis, cizí firma, jiný tvar identifikátoru), v mapě chybí.
     *
     * @param list<string> $sourceIds identifikátory ze stránky (např. `line:123`), nejvýše 4 × MAX_ROWS (stránka náhledu
     *        se čtyřmi sloupci identifikátorů)
     * @param bool $accounts přidá účet, stranu a částku řádku z deníku (`account_code`, `side`, `amount_cents`)
     *        a záznam o stornu v deníku: `reversal` = `has_reversal` (k zápisu existuje storno, `reversed_by`), jinak
     *        `row_has_reversal` (k dvojici řádku existuje storno, `journal_pair_reversals`), jinak `reversal` nebo `row_reversal`
     *        (zápis nebo dvojice řádku je sama stornem), jinak null. Je to jen záznam z deníku: storno mohlo být samo stornované
     *        nebo zčásti opravené, současný účinek řádku proto z něj neplyne. O podkladech daně neříká nic.
     * @return array<string,array{entry_id:int, date:string, document_no:?string, description:?string, partner:?string, account_code?:string, side?:string, amount_cents?:int, reversal?:?string}>
     */
    public function forLines(int $supplierId, array $sourceIds, bool $accounts = false): array
    {
        if ($supplierId <= 0) throw new \InvalidArgumentException('Source page context identity is invalid.');
        $ids = [];
        foreach ($sourceIds as $sourceId) {
            if (is_string($sourceId) && preg_match('/^line:([1-9][0-9]{0,18})$/D', $sourceId, $match) === 1) {
                $id = filter_var($match[1], FILTER_VALIDATE_INT);
                if (is_int($id)) $ids[$id] = $id;
            }
        }
        if (count($ids) > 4 * self::MAX_ROWS) throw new \InvalidArgumentException('Source page context accepts at most 400 lines.');
        if ($ids === []) return [];
        // Storno skalárními poddotazy: EXISTS by MariaDB (`exists_to_in`) mohla převést na průchod všech storen.
        $stmt = $this->db->pdo()->prepare('SELECT l.id, l.entry_id, e.entry_date' . ($accounts ? ', l.side, l.amount, l.is_red_storno, a.account_code,
            CASE WHEN e.reversed_by IS NOT NULL THEN \'has_reversal\'
                WHEN (SELECT pr.entry_id FROM journal_pair_reversals pr FORCE INDEX (PRIMARY)
                    WHERE pr.supplier_id=l.supplier_id AND pr.entry_id=l.entry_id AND pr.pair_no=l.pair_no) IS NOT NULL THEN \'row_has_reversal\'
                WHEN (SELECT o.id FROM journal_entries o FORCE INDEX (idx_je_supplier_reversed_by) WHERE o.supplier_id=e.supplier_id AND o.reversed_by=e.id LIMIT 1) IS NOT NULL THEN \'reversal\'
                WHEN (SELECT pr.entry_id FROM journal_pair_reversals pr FORCE INDEX (idx_jpr_reversal)
                    WHERE pr.supplier_id=l.supplier_id AND pr.reversal_entry_id=l.entry_id AND pr.reversal_pair_no=l.pair_no LIMIT 1) IS NOT NULL THEN \'row_reversal\' END AS reversal' : '') . '
            FROM journal_entry_lines l
            JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id'
            . ($accounts ? ' JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id' : '') . '
            WHERE l.supplier_id=? AND l.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$supplierId, ...array_values($ids)]);
        $lines = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $entries = $this->entries($supplierId, array_values(array_unique(array_map(static fn (array $row): int => (int) $row['entry_id'], $lines))));
        $out = [];
        foreach ($lines as $row) {
            $entry = $entries[(int) $row['entry_id']] ?? null;
            if ($entry === null) continue;
            $out['line:' . $row['id']] = ['entry_id' => (int) $row['entry_id'], 'date' => (string) $row['entry_date'],
                'document_no' => $entry['document_no'], 'description' => $entry['description'], 'partner' => $entry['partner']]
                + ($accounts ? self::account($row) + ['reversal' => $row['reversal']] : []);
        }
        ksort($out, SORT_NATURAL);
        return $out;
    }

    /**
     * Podrobnosti chyby, u které hláška pojmenuje řádek, doplněné o doklady: řádek k doplnění nebo posouzení, u krytí nákladu
     * ({@see \MyInvoice\Service\Tax\Nonprofit\J6FundingCapacity}) i chybějící řádky jeho opravy. Ostatní chyby se vrací beze změny.
     *
     * @param array<string,mixed> $details
     * @return array<string,mixed>
     */
    public function withErrorLines(int $supplierId, string $code, array $details): array
    {
        if (!isset($details['source_id']) || !in_array($code, self::NAMED_ROW_ERRORS, true)) return $details;
        $lines = $this->forLines($supplierId, [$details['source_id'], ...isset($details['funding_source_id']) ? [$details['funding_source_id']] : [], ...$details['pool_anchors'] ?? [], ...$details['missing_source_ids'] ?? []]);
        if ($lines === []) return $details + ['lines' => []];
        // Zápis s více řádky: text, účet, strana a částka z deníku řeknou, který z nich to je.
        $stmt = $this->db->pdo()->prepare('SELECT l.id, l.line_text, l.side, l.amount, l.is_red_storno, a.account_code FROM journal_entry_lines l
            JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            WHERE l.supplier_id=? AND l.id IN (' . implode(',', array_fill(0, count($lines), '?')) . ')');
        $stmt->execute([$supplierId, ...array_map(static fn (string $id): int => (int) substr($id, 5), array_keys($lines))]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $lines['line:' . $row['id']] += ['line_text' => $row['line_text']] + self::account($row);
        }
        return $details + ['lines' => $lines];
    }

    /** Účet, strana a částka řádku deníku (záporná jen u červeného storna). */
    private static function account(array $row): array
    {
        return ['account_code' => (string) $row['account_code'], 'side' => $row['side'],
            'amount_cents' => JournalLineAmount::signedCents(['amount' => $row['amount'], 'is_red_storno' => !empty($row['is_red_storno'])])];
    }

    /**
     * Kód a název druhů činnosti stránky obnovy a návrhů přenosu, které nesou jen id. Hodnota smazaná z dimenzí v mapě chybí.
     *
     * @param list<mixed> $ids nejvýše 500 (stránka náhledu obnovy)
     * @return array<int,array{code:?string,name:?string}>
     */
    public function forActivityKinds(int $supplierId, array $ids): array
    {
        if ($supplierId <= 0) throw new \InvalidArgumentException('Source page context identity is invalid.');
        $ids = array_values(array_unique(array_filter(array_map(static fn (mixed $id): int => (int) $id, $ids), static fn (int $id): bool => $id > 0)));
        if (count($ids) > 500) throw new \InvalidArgumentException('Source page context accepts at most 500 activity kinds.');
        return $this->activityKinds($supplierId, $ids);
    }

    /**
     * Posouzení zmíněná na stránce reference a historie financování (dřívější období): období, rok, revize a stav,
     * aby plocha neukazovala holé id. Jedním dotazem po klíči (supplier_id, id); posouzení jiné firmy v mapě chybí.
     *
     * @param list<int> $ids id posouzení ze stránky, nejvýše MAX_ROWS
     * @return array<int,array{period_id:int, fiscal_year:int, revision_no:int, status:string}>
     */
    public function forAssessments(int $supplierId, array $ids): array
    {
        if ($supplierId <= 0) throw new \InvalidArgumentException('Source page context identity is invalid.');
        $ids = array_values(array_unique(array_filter($ids, static fn (mixed $id): bool => is_int($id) && $id > 0)));
        if (count($ids) > self::MAX_ROWS) throw new \InvalidArgumentException('Source page context accepts at most 100 assessments.');
        if ($ids === []) return [];
        $stmt = $this->db->pdo()->prepare('SELECT a.id, a.period_id, p.fiscal_year, a.revision_no, a.status FROM nonprofit_tax_assessments a
            JOIN accounting_periods p ON p.supplier_id=a.supplier_id AND p.id=a.period_id
            WHERE a.supplier_id=? AND a.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY a.id');
        $stmt->execute([$supplierId, ...$ids]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['id']] = ['period_id' => (int) $row['period_id'], 'fiscal_year' => (int) $row['fiscal_year'],
                'revision_no' => (int) $row['revision_no'], 'status' => (string) $row['status']];
        }
        return $out;
    }

    /**
     * Údaje zápisu přímo ze seznamu deníku ({@see JournalEntryRepository::paginate()} s filtrem entry_ids),
     * aby proklik vedl na tentýž prvotní doklad jako v deníku; stejně jako {@see J6SourceFindingService}.
     *
     * @param list<int> $ids
     * @return array<int,array<string,mixed>>
     */
    private function entries(int $supplierId, array $ids): array
    {
        if ($ids === []) return [];
        $out = [];
        foreach ($this->journal->paginate($supplierId, ['entry_ids' => $ids], count($ids), 0)['items'] as $entry) {
            $item = ['document_no' => $entry['document_no'] ?? null, 'description' => $entry['description'] ?? null,
                'partner' => $entry['partner_name'] ?? null];
            // Všechna pole zdroje, ne výčet: nový druh prokliku v deníku platí i tady (viz journalSourceLink ve frontendu).
            foreach ($entry as $key => $value) if (str_starts_with((string) $key, 'source_')) $item[$key] = $value;
            $out[(int) $entry['id']] = $item;
        }
        return $out;
    }

    /**
     * Kód a název hodnoty druhu činnosti. Řádky přijetí na fond nesou jen `activity_kind_id` bez os,
     * proto se název čte z číselníku dimenzí firmy, ne z řádku.
     *
     * @param list<int> $ids
     * @return array<int,array{code:?string,name:?string}>
     */
    private function activityKinds(int $supplierId, array $ids): array
    {
        if ($ids === []) return [];
        $stmt = $this->db->pdo()->prepare("SELECT v.id, v.code, v.name FROM dimension_values v
            JOIN dimension_types t ON t.supplier_id=v.supplier_id AND t.id=v.type_id
            WHERE v.supplier_id=? AND v.id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") AND t.system_key='activity_kind'");
        $stmt->execute([$supplierId, ...$ids]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['id']] = ['code' => $row['code'] === null ? null : (string) $row['code'],
                'name' => $row['name'] === null ? null : (string) $row['name']];
        }
        return $out;
    }

    /**
     * Rozhodnutí konceptu k řádkům stránky jedním dotazem po primárním klíči.
     *
     * @param list<string> $sourceIds
     * @return array<string,array<string,mixed>>
     */
    private function decisions(int $supplierId, int $draftId, array $sourceIds): array
    {
        if ($sourceIds === []) return [];
        $stmt = $this->db->pdo()->prepare('SELECT source_id, payload_json FROM nonprofit_tax_draft_decisions
            WHERE supplier_id=? AND draft_id=? AND source_id IN (' . implode(',', array_fill(0, count($sourceIds), '?')) . ')');
        $stmt->execute([$supplierId, $draftId, ...$sourceIds]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(string) $row['source_id']] = json_decode((string) $row['payload_json'], true, flags: JSON_THROW_ON_ERROR);
        }
        return $out;
    }
}
