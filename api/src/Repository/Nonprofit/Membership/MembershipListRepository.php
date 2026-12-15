<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Nonprofit\Membership;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Nonprofit\Membership\MembershipListFilter;
use MyInvoice\Service\Nonprofit\Membership\MembershipReconciliationService;
use PDO;

final class MembershipListRepository
{
    /** Nejvyšší počet členů, které jeden dotaz s filtrem úhrady prověří. */
    private const MAX_CHUNK = 4000;

    /** @param int $firstChunk počet členů v první prověřované dávce filtru úhrady (testy ho zmenšují) */
    public function __construct(private readonly Connection $db, private readonly int $firstChunk = 200)
    {
    }

    /**
     * Souhrn i filtr úhrady před stránkováním; částky souhrnů zůstávají přesné řetězce.
     * Bez filtru úhrady stačí jeden dotaz nad stránkou členů. S filtrem se kandidáti prověřují po dávkách
     * podle ID od kurzoru, dokud se stránka nezaplní nebo kandidáti nedojdou. Každé „Načíst další“ tak
     * pokračuje od posledního vráceného člena a nepočítá znovu stav celé firmy. Kandidáty stavů s předpisem
     * vybírá index předpisů, takže řídký titul neagreguje členy bez předpisu ve zvoleném roce nebo titulu.
     */
    public function page(int $supplier, int $after, int $limit, array $filter): array
    {
        if ($filter['payment_status'] === 'all') {
            return $this->fetch($supplier, $after, $limit, $filter, null);
        }
        $rows = [];
        $cursor = $after;
        $chunk = max($this->firstChunk, $limit);
        while (true) {
            $upper = $this->chunkUpperBound($supplier, $cursor, $chunk, $filter);
            array_push($rows, ...$this->fetch($supplier, $cursor, $limit - count($rows), $filter, $upper));
            if (count($rows) >= $limit || $upper === null) {
                return $rows;
            }
            // Řídký výskyt stavu: dávka se zdvojuje až do MAX_CHUNK, nad ním počet dotazů roste lineárně s kandidáty.
            $cursor = $upper;
            $chunk = min(self::MAX_CHUNK, $chunk * 2);
        }
    }

    /** ID posledního kandidáta dávky, nebo null, když za kurzorem už víc kandidátů není. */
    private function chunkUpperBound(int $supplier, int $after, int $chunk, array $filter): ?int
    {
        [$sql, $params] = $this->chunkQuery($supplier, $after, $chunk, $filter);
        $q = $this->db->pdo()->prepare($sql);
        $q->execute($params);
        $id = $q->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /**
     * Veřejné sestavení hranice dávky pro EXPLAIN (stejné hledání jako seznam).
     * Stav „bez předpisu“ prochází členy bez předpisu v rozsahu; ostatní stavy jen členy s předpisem v rozsahu,
     * v pořadí členů od kurzoru, takže dávka nečte předpisy před kurzorem a nic netřídí.
     */
    public function chunkQuery(int $supplier, int $after, int $chunk, array $filter): array
    {
        [$search, $params] = $this->searchCondition($filter);
        if ($filter['payment_status'] === 'none') {
            [$none, $noneParams] = $this->withoutClaimCondition($filter);
            $sql = 'SELECT m.id FROM nonprofit_members m FORCE INDEX(uq_nm_tenant)
                JOIN clients c ON c.supplier_id=m.supplier_id AND c.id=m.client_id
                WHERE m.supplier_id=? AND m.id>?' . $search . $none . ' ORDER BY m.id';
            $params = [$supplier, $after, ...$params, ...$noneParams];
        } else {
            [$cases, $caseParams] = $this->caseCondition($filter, 'x');
            $join = $search === '' ? '' : ' JOIN nonprofit_members m ON m.supplier_id=x.supplier_id AND m.id=x.member_id
                JOIN clients c ON c.supplier_id=m.supplier_id AND c.id=m.client_id';
            $sql = 'SELECT x.member_id FROM nonprofit_membership_charge_cases x FORCE INDEX(' . $this->candidateIndex($filter) . ')' . $join . '
                WHERE x.supplier_id=? AND x.member_id>?' . $cases . $search . ' GROUP BY x.member_id ORDER BY x.member_id';
            $params = [$supplier, $after, ...$caseParams, ...$params];
        }
        return [$sql . ' LIMIT 1 OFFSET ' . max(0, $chunk - 1), $params];
    }

    /**
     * Index pro výběr kandidátů v pořadí členů: u titulu ix_nmcc_list_title (titul, člen, období), takže řídký titul
     * nečte předpisy ostatních titulů a dávka čte jen předpisy titulu od kurzoru; bez titulu uq_nmcc_identity.
     */
    private function candidateIndex(array $filter): string
    {
        return $filter['title_key'] === '' ? 'uq_nmcc_identity' : 'ix_nmcc_list_title';
    }

    /**
     * Člen bez předpisu v rozsahu: přesně tytéž spojení a podmínky jako CTE claims v query(),
     * takže finanční agregace pro tyto členy nic nenačte a stav „bez předpisu“ nepočítá úhrady.
     */
    private function withoutClaimCondition(array $filter): array
    {
        [$cases, $params] = $this->caseCondition($filter, 'nx');
        return [' AND NOT EXISTS(SELECT 1 FROM nonprofit_membership_charge_cases nx FORCE INDEX(uq_nmcc_identity)
            JOIN nonprofit_membership_charge_operations nxo ON nxo.supplier_id=nx.supplier_id AND nxo.case_id=nx.id AND nxo.id=nx.head_operation_id AND nxo.operation=\'issue\'
            JOIN nonprofit_membership_charge_claims nxc ON nxc.supplier_id=nxo.supplier_id AND nxc.operation_id=nxo.id AND nxc.kind=\'issue\'
            WHERE nx.supplier_id=m.supplier_id AND nx.member_id=m.id' . $cases . ')', $params];
    }

    /** Rozsah předpisů podle roku a titulu; stejné podmínky pro výběr kandidátů, finanční agregaci i upomínky. */
    public function caseCondition(array $filter, string $alias): array
    {
        $sql = '';
        $params = [];
        if ($filter['year'] !== null) {
            $sql .= " AND {$alias}.period_to>=? AND {$alias}.period_from<?";
            array_push($params, $filter['year'] . '-01-01', ($filter['year'] + 1) . '-01-01');
        }
        if ($filter['title_key'] !== '') {
            $sql .= " AND {$alias}.title_key=?";
            $params[] = $filter['title_key'];
        }
        return [$sql, $params];
    }

    private function fetch(int $supplier, int $after, int $limit, array $filter, ?int $upper): array
    {
        [$sql, $params] = $this->query($supplier, $after, $limit, $filter, null, $upper);
        $q = $this->db->pdo()->prepare($sql);
        $q->execute($params);
        return array_map(static function (array $row): array {
            foreach (['id', 'supplier_id', 'client_id', 'created_by'] as $field) {
                $row[$field] = (int) $row[$field];
            }
            $row['revision_no'] = $row['revision_no'] === null ? null : (int) $row['revision_no'];
            $row['all_revisions_voided'] = (int) $row['all_revisions_voided'] === 1;
            $row['erased'] = (int) $row['erased'] === 1;
            $row['contribution'] = [
                'status' => $row['dues_status'],
                'claim_count' => (int) $row['dues_count'],
                'prescribed_cents' => (string) $row['dues_prescribed'],
                'paid_cents' => $row['dues_paid'],
                'open_cents' => $row['dues_open'],
                'unpaired_count' => (int) $row['dues_unpaired'],
            ];
            foreach (['dues_status', 'dues_count', 'dues_prescribed', 'dues_paid', 'dues_open', 'dues_unpaired'] as $field) {
                unset($row[$field]);
            }
            return $row;
        }, $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Hledání nad aliasy m (člen) a c (kontakt), sdílí ho i výběr upomínek. @return array{string, list<string>} */
    public function searchCondition(array $filter): array
    {
        if ($filter['search'] === '') {
            return ['', []];
        }
        // Každé slovo musí sedět na číslo člena, název, jméno nebo příjmení: najde i celé zobrazené jméno v libovolném pořadí.
        $sql = '';
        $params = [];
        foreach (MembershipListFilter::searchWords($filter['search']) as $word) {
            $like = MembershipListFilter::containsPattern($word);
            $sql .= " AND (m.member_number LIKE ? ESCAPE '=' OR (NOT " . self::erasedSql('m') . " AND (c.company_name LIKE ? ESCAPE '=' OR c.first_name LIKE ? ESCAPE '=' OR c.last_name LIKE ? ESCAPE '=')))";
            array_push($params, $like, $like, $like, $like);
        }
        return [$sql, $params];
    }

    /**
     * Omezení členů na (after, upper] a případně na výběr ID nad daným sloupcem.
     * @return array{string, list<int>}
     */
    private function memberRange(string $column, int $after, ?int $upper, ?array $memberIds): array
    {
        $sql = " AND {$column}>?";
        $params = [$after];
        if ($upper !== null) {
            $sql .= " AND {$column}<=?";
            $params[] = $upper;
        }
        if ($memberIds !== null) {
            $sql .= " AND {$column} IN (" . implode(',', array_fill(0, count($memberIds), '?')) . ')';
            array_push($params, ...$memberIds);
        }
        return [$sql, $params];
    }

    /**
     * Veřejné sestavení pro EXPLAIN stejného dotazu jako v aplikaci, bez odlišné měřicí kopie.
     * $upper omezuje členy na dávku (after, upper]; bez filtru úhrady se místo toho omezí přímo stránka.
     */
    public function query(int $supplier, int $after, int $limit, array $filter, ?array $memberIds = null, ?int $upper = null): array
    {
        $limit = max(1, min(501, $limit));
        if ($memberIds !== null && ($memberIds === [] || count($memberIds) > 500)) {
            throw new \InvalidArgumentException('Výběr vyžaduje 1–500 členů.');
        }
        [$search, $searchParams] = $this->searchCondition($filter);
        if (in_array($filter['payment_status'], ['all', 'none'], true)) {
            [$range, $rangeParams] = $this->memberRange('m.id', $after, $upper, $memberIds);
            $scopeSql = 'nonprofit_members m FORCE INDEX(uq_nm_tenant)
              JOIN clients c ON c.supplier_id=m.supplier_id AND c.id=m.client_id
              WHERE m.supplier_id=?' . $range . $search;
            $params = [$supplier, ...$rangeParams, ...$searchParams];
            if ($filter['payment_status'] === 'none') {
                [$none, $noneParams] = $this->withoutClaimCondition($filter);
                $scopeSql .= $none;
                array_push($params, ...$noneParams);
            }
        } else {
            // Stav s předpisem: rozsah začíná předpisy v rozsahu dávky nebo výběru v pořadí členů, ne členy
            // ID pásma. Řídký titul ani rok tak nečtou členy, kteří v rozsahu žádný předpis nemají.
            [$range, $rangeParams] = $this->memberRange('x.member_id', $after, $upper, $memberIds);
            [$cases, $caseParams] = $this->caseCondition($filter, 'x');
            $scopeSql = '(SELECT DISTINCT x.member_id FROM nonprofit_membership_charge_cases x FORCE INDEX(' . $this->candidateIndex($filter) . ')
                WHERE x.supplier_id=?' . $range . $cases . ') k
              STRAIGHT_JOIN nonprofit_members m FORCE INDEX(uq_nm_tenant) ON m.id=k.member_id
              STRAIGHT_JOIN clients c ON c.supplier_id=m.supplier_id AND c.id=m.client_id
              WHERE m.supplier_id=?' . $search;
            $params = [$supplier, ...$rangeParams, ...$caseParams, $supplier, ...$searchParams];
        }
        [$cases, $caseParams] = $this->caseCondition($filter, 'cc');
        $condition = 'cc.supplier_id=?' . $cases;
        $params[] = $supplier;
        array_push($params, ...$caseParams);
        // Finanční agregace vždy začíná omezenými členy: bez filtru úhrady stránkou, s filtrem dávkou
        // (after, upper] nebo výběrem ID. Stav celé firmy se nepočítá ani pro další stránky.
        $scopeLimit = $filter['payment_status'] === 'all' ? " ORDER BY m.id LIMIT {$limit}" : '';
        $claimsSource = 'scope m STRAIGHT_JOIN nonprofit_membership_charge_cases cc FORCE INDEX(uq_nmcc_identity) ON cc.supplier_id=m.supplier_id AND cc.member_id=m.id';
        $pairingSql = MembershipBalanceRepository::nativePairingTotalsSql();
        // Požadavky materializujeme podle pohledávky, aby optimizer nezačal účetními řádky celé firmy.
        // Unikátní claim/receivable-line/PK párovací položky zaručují shodu pro validní data.
        $statusSql = MembershipReconciliationService::settlementStatusSql();
        $receiptSql = MembershipBalanceRepository::receiptValiditySql();
        // DISTINCT materializuje unikátní pohledávky; bez něj sloučení CTE dovolilo číst deník před omezením stránky.
        $params[] = $supplier;
        $statusFilter = '';
        if ($filter['payment_status'] !== 'all') {
            $statusFilter = ' WHERE dues_status=?';
            $params[] = $filter['payment_status'];
        }
        // Vymazaný člen (krok 10) nevrací jméno ani tehdy, když jeho kontakt drží jiný doklad.
        $erased = self::erasedSql('m');
        $names = "IF({$erased},NULL,c.company_name) company_name,IF({$erased},NULL,c.first_name) first_name,IF({$erased},NULL,c.last_name) last_name,IF({$erased},NULL,c.main_email) main_email,{$erased} erased";
        $sql = "WITH scope AS (
            SELECT m.*,{$names} FROM {$scopeSql}{$scopeLimit}
          ), claims AS (
            SELECT DISTINCT STRAIGHT_JOIN c.id claim_id,c.supplier_id,c.member_id,c.amount_cents,o.journal_entry_id,o.receivable_line_id,
              l.line_no,l.account_id,e.posted_at,e.reversed_by,{$receiptSql} receipt_valid
            FROM {$claimsSource}
              JOIN nonprofit_membership_charge_operations o ON o.supplier_id=cc.supplier_id AND o.case_id=cc.id AND o.id=cc.head_operation_id AND o.operation='issue'
              JOIN nonprofit_membership_charge_claims c ON c.supplier_id=o.supplier_id AND c.operation_id=o.id AND c.kind='issue'
              LEFT JOIN journal_entries e ON e.supplier_id=o.supplier_id AND e.id=o.journal_entry_id
              LEFT JOIN journal_entry_lines l ON l.supplier_id=o.supplier_id AND l.id=o.receivable_line_id AND l.entry_id=o.journal_entry_id
            WHERE {$condition}
          ), requested AS (
            SELECT STRAIGHT_JOIN c.claim_id,i.pairing_id,c.account_id FROM claims c
              JOIN journal_line_pairing_items i ON i.supplier_id=c.supplier_id AND i.entry_id=c.journal_entry_id AND i.line_no=c.line_no AND i.account_id=c.account_id
              WHERE EXISTS(SELECT 1 FROM journal_line_pairing_items other WHERE other.supplier_id=i.supplier_id AND other.pairing_id=i.pairing_id
                AND (other.entry_id<>i.entry_id OR other.line_no<>i.line_no))
            GROUP BY c.claim_id,i.pairing_id,c.account_id
          ), pairing_totals AS ({$pairingSql}), facts AS (
            SELECT c.*,p.net_cents,{$statusSql} settlement_status FROM claims c LEFT JOIN pairing_totals p ON p.claim_id=c.claim_id
          ), totals AS (
            SELECT member_id,COUNT(*) claim_count,CAST(SUM(amount_cents) AS CHAR) prescribed,
              CASE WHEN SUM(settlement_status='ambiguous')>0 THEN NULL
                ELSE CAST(SUM(CASE WHEN settlement_status='unreconciled' THEN 0 ELSE amount_cents-net_cents END) AS CHAR) END paid,
              CASE WHEN SUM(settlement_status='ambiguous')>0 THEN NULL
                ELSE CAST(SUM(CASE WHEN settlement_status='unreconciled' THEN amount_cents ELSE net_cents END) AS CHAR) END open_cents,
              SUM(settlement_status='ambiguous') unknown_count,SUM(settlement_status='unreconciled') unpaired_count
            FROM facts GROUP BY member_id
          ), filtered AS (
            SELECT m.*,COALESCE(t.claim_count,0) dues_count,COALESCE(t.prescribed,'0') dues_prescribed,COALESCE(t.unpaired_count,0) dues_unpaired,
              CASE WHEN t.claim_count IS NULL THEN '0' ELSE t.paid END dues_paid,
              CASE WHEN t.claim_count IS NULL THEN '0' ELSE t.open_cents END dues_open,
              CASE WHEN t.claim_count IS NULL THEN 'none' WHEN t.unknown_count>0 THEN 'unproven'
                WHEN t.open_cents=0 THEN 'paid' ELSE 'unpaid' END dues_status
            FROM scope m LEFT JOIN totals t ON t.member_id=m.id
          ), paged AS (SELECT * FROM filtered{$statusFilter} ORDER BY id LIMIT {$limit})
          SELECT p.*,r.revision_no,r.effective_from,r.status,
            -- Člen má historii, ale žádnou platnou revizi: všechny revize byly zrušené (krok 7).
            (r.id IS NULL AND EXISTS(SELECT 1 FROM nonprofit_member_revisions h FORCE INDEX(uq_nmr_revision)
              WHERE h.supplier_id=p.supplier_id AND h.member_id=p.id)) all_revisions_voided,
            (SELECT MAX(rm.sent_at) FROM nonprofit_membership_reminders rm FORCE INDEX(ix_nmrem_member)
              WHERE rm.supplier_id=p.supplier_id AND rm.member_id=p.id) last_reminder_at
          FROM paged p
            LEFT JOIN nonprofit_member_revisions r ON r.supplier_id=p.supplier_id AND r.id=" . self::latestValidRevisionIdSql('p') . "
          ORDER BY p.id";
        return [$sql, $params];
    }

    /** Vymazaný člen (MembershipErasureService::isErasedMember) jako SQL nad aliasem člena. */
    public static function erasedSql(string $member): string
    {
        // Bajtově jako MembershipErasureService::isErasedMember(): starší číslo „VYMAZANO-57“ člena 57 není pseudonym.
        return "(CAST({$member}.member_number AS BINARY)=CONCAT('vymazano-',{$member}.id))";
    }

    /**
     * Poslední platná revize člena (zrušené a rušící články se vynechají) jako korelovaný poddotaz.
     * SQL podoba MembershipRevisionTimeline::effective(); sdílí ji seznam i posouzení výmazu.
     * `$member` je alias řádku s `supplier_id` a `id` člena.
     */
    public static function latestValidRevisionIdSql(string $member): string
    {
        return "(SELECT latest.id FROM nonprofit_member_revisions latest
              WHERE latest.supplier_id={$member}.supplier_id AND latest.member_id={$member}.id AND latest.voids_revision_id IS NULL
                AND NOT EXISTS(SELECT 1 FROM nonprofit_member_revisions v FORCE INDEX(uq_nmr_voids)
                  WHERE v.supplier_id=latest.supplier_id AND v.member_id=latest.member_id AND v.voids_revision_id=latest.id)
              ORDER BY latest.revision_no DESC LIMIT 1)";
    }

    /** Obnova ověřuje celý výběr, nikoli jen právě zobrazenou stránku. */
    public function matchingSelection(int $supplier, array $memberIds, array $filter): array
    {
        if ($memberIds === []) {
            return [];
        }
        [$sql, $params] = $this->query($supplier, 0, 501, $filter, $memberIds);
        $q = $this->db->pdo()->prepare($sql);
        $q->execute($params);
        return array_map('intval', array_column($q->fetchAll(PDO::FETCH_ASSOC), 'id'));
    }

    /**
     * Poslední nestornovaný předpis každého člena výběru ve stejném roce a označení jako seznam (export, krok 8).
     * Jeden dotaz nad stránkou nejvýše 500 členů přes index případů člena, žádné čtení po členech.
     *
     * @param list<int> $memberIds
     * @return array<int,array{title_key:string,period_from:string,period_to:string,amount_cents:string}>
     */
    public function latestClaims(int $supplier, array $memberIds, array $filter): array
    {
        if ($memberIds === []) {
            return [];
        }
        if (count($memberIds) > 500) {
            throw new \InvalidArgumentException('Výběr vyžaduje 1–500 členů.');
        }
        [$cases, $caseParams] = $this->caseCondition($filter, 'cc');
        $marks = implode(',', array_fill(0, count($memberIds), '?'));
        $q = $this->db->pdo()->prepare("WITH ranked AS (
            SELECT STRAIGHT_JOIN cc.member_id,cc.title_key,cc.period_from,cc.period_to,CAST(c.amount_cents AS CHAR) amount_cents,
              ROW_NUMBER() OVER (PARTITION BY cc.member_id ORDER BY cc.period_to DESC,cc.period_from DESC,cc.id DESC) rn
            FROM nonprofit_membership_charge_cases cc FORCE INDEX(uq_nmcc_identity)
              JOIN nonprofit_membership_charge_operations o ON o.supplier_id=cc.supplier_id AND o.case_id=cc.id AND o.id=cc.head_operation_id AND o.operation='issue'
              JOIN nonprofit_membership_charge_claims c ON c.supplier_id=o.supplier_id AND c.operation_id=o.id AND c.kind='issue'
            WHERE cc.supplier_id=? AND cc.member_id IN ({$marks}){$cases}
          ) SELECT member_id,title_key,period_from,period_to,amount_cents FROM ranked WHERE rn=1");
        $q->execute([$supplier, ...$memberIds, ...$caseParams]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['member_id']] = ['title_key' => $row['title_key'], 'period_from' => $row['period_from'],
                'period_to' => $row['period_to'], 'amount_cents' => (string) $row['amount_cents']];
        }
        return $out;
    }

    public function titles(int $supplier, ?int $year, string $after, int $limit): array
    {
        $limit = max(1, min(101, $limit));
        $range = $year === null ? '' : ' AND period_to>=? AND period_from<?';
        $q = $this->db->pdo()->prepare("SELECT title_key FROM nonprofit_membership_charge_cases FORCE INDEX(ix_nmcc_list_title)
            WHERE supplier_id=? AND title_key>?{$range} GROUP BY title_key ORDER BY title_key LIMIT {$limit}");
        $params = [$supplier, $after];
        if ($year !== null) {
            array_push($params, $year . '-01-01', ($year + 1) . '-01-01');
        }
        $q->execute($params);
        return $q->fetchAll(PDO::FETCH_COLUMN);
    }
}
