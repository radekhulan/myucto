<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\OtherItemInstallmentCoverage;
use MyInvoice\Service\Accounting\OtherItemSort;
use PDO;

final class OtherItemRepository
{
    public function __construct(private readonly Connection $db) {}

    public function find(int $supplierId, int $id, bool $lock = false): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT oi.*, ' . self::PAID_SQL . ' + oi.settled_outside_amount AS paid_amount,
                    oi.amount - oi.settled_outside_amount - ' . self::PAID_SQL . ' AS remaining_amount
               FROM other_items oi
              WHERE oi.supplier_id = ? AND oi.id = ? AND oi.deleted_at IS NULL' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) return null;
        // Název druhu zvlášť a bez zámku: JOIN v zamykacím čtení by zamkl i řádek druhu
        // a serializoval všechny položky stejného druhu (i s úpravou druhu v Nástrojích).
        $row['kind_name'] = null;
        if ($row['kind_id'] !== null) {
            $kind = $this->db->pdo()->prepare('SELECT name FROM other_item_kinds WHERE id = ? AND supplier_id = ?');
            $kind->execute([(int) $row['kind_id'], $supplierId]);
            $row['kind_name'] = $kind->fetchColumn() ?: null;
        }
        $row['posting_lines'] = $this->postingLines($supplierId, $id);
        if ($row['posting_lines'] === [] && $row['counter_account_code'] !== null && $row['amount_czk'] !== null) {
            $row['posting_lines'] = [[
                'account_code' => (string) $row['counter_account_code'],
                'amount' => (float) $row['amount_czk'],
            ]];
        }
        return $row;
    }

    public function postingLines(int $supplierId, int $id): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT account_code, amount FROM other_item_posting_lines
            WHERE supplier_id = ? AND other_item_id = ? ORDER BY position');
        $stmt->execute([$supplierId, $id]);
        return array_map(static fn (array $row): array => [
            'account_code' => (string) $row['account_code'], 'amount' => (float) $row['amount'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function replacePostingLines(int $supplierId, int $id, array $lines): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('DELETE FROM other_item_posting_lines WHERE supplier_id = ? AND other_item_id = ?')
            ->execute([$supplierId, $id]);
        $stmt = $pdo->prepare('INSERT INTO other_item_posting_lines
            (supplier_id, other_item_id, position, account_code, amount) VALUES (?,?,?,?,?)');
        foreach ($lines as $position => $line) {
            $stmt->execute([$supplierId, $id, $position + 1, $line['account_code'], $line['amount']]);
        }
    }

    /**
     * Spárované úhrady jedné položky (bez storen) po indexu uq_other_item_bank; sdílí je detail
     * (find) i výpis, takže stav položky je v obou stejný. Úhrady se čtou jen pro položky ve výběru
     * (okno splatnosti), ne jedním souhrnem přes všechny úhrady firmy: ten by s historií rostl,
     * i když výběr zůstává stejný (měření v PR).
     */
    private const PAID_SQL = '(SELECT COALESCE(SUM(a.amount), 0) FROM other_item_allocations a
        WHERE a.supplier_id = oi.supplier_id AND a.other_item_id = oi.id AND a.reversed_on IS NULL)';

    /**
     * Otevřená = ještě je co zaplatit: zbytek jistiny, nebo u splátek rozdělených na jistinu, úrok
     * a poplatek nezaplacený úrok či poplatek (stejně jako stav ve výpisu a v detailu podle
     * OtherItemService::payableOf). Úhrada nese úrok a poplatek nejvýš do výše plánovaných,
     * takže rozdíl součtů je přesně zbývající úrok a poplatek splátek.
     */
    private const OPEN_PAYMENT_SQL = '(oi.amount - oi.settled_outside_amount > ' . self::PAID_SQL . '
        OR ' . self::PLANNED_CHARGES_SQL . '
         > ' . self::PAID_CHARGES_SQL . ')';

    /** Úrok a poplatek podle splátek položky. */
    private const PLANNED_CHARGES_SQL = '(SELECT COALESCE(SUM(COALESCE(ins.interest_amount, 0) + COALESCE(ins.fee_amount, 0)), 0) FROM other_item_installments ins
             WHERE ins.supplier_id = oi.supplier_id AND ins.other_item_id = oi.id)';

    /** Zaplacený úrok a poplatek položky (bez storen). */
    private const PAID_CHARGES_SQL = '(SELECT COALESCE(SUM(a.interest_amount + a.fee_amount), 0) FROM other_item_allocations a
             WHERE a.supplier_id = oi.supplier_id AND a.other_item_id = oi.id AND a.reversed_on IS NULL)';

    /**
     * Výběr ručních položek výpisu: tabulka (s indexem okna splatnosti), WHERE a parametry.
     * Jediné místo podmínek filtru; sdílí ho výpis, jeho součty a kniha ({@see bookOrderedIds()}).
     *
     * @param array<string,mixed> $filters výstup {@see \MyInvoice\Http\OtherItemListFilters}
     * @return array{0:string, 1:string, 2:list<mixed>}
     */
    private function listWhere(int $supplierId, array $filters): array
    {
        $where = ['oi.supplier_id = ?', 'oi.deleted_at IS NULL'];
        $params = [$supplierId];
        if (!empty($filters['side'])) {
            $where[] = 'oi.side = ?';
            $params[] = $filters['side'];
        }
        // Vlastní druh se filtruje podle kind_id; vestavěný podle kind bez vlastního druhu,
        // jinak by „other“ vracel i položky vlastních druhů (ty nesou kind = other).
        if (!empty($filters['kind_id'])) {
            $where[] = 'oi.kind_id = ?';
            $params[] = (int) $filters['kind_id'];
        } elseif (!empty($filters['kind'])) {
            $where[] = 'oi.kind = ? AND oi.kind_id IS NULL';
            $params[] = $filters['kind'];
        }
        if (!empty($filters['status']) && $filters['status'] !== 'all') {
            if ($filters['status'] === 'open') {
                $where[] = "oi.status IN ('draft','confirmed','posted')";
                $where[] = self::OPEN_PAYMENT_SQL;
            } else {
                $where[] = 'oi.status = ?';
                $params[] = $filters['status'];
            }
        }
        if (!empty($filters['q'])) {
            $where[] = '(oi.title LIKE ? OR oi.partner_name LIKE ? OR oi.document_no LIKE ? OR oi.variable_symbol LIKE ?)';
            $term = '%' . $filters['q'] . '%';
            array_push($params, $term, $term, $term, $term);
        }
        if (!empty($filters['from'])) {
            $where[] = 'oi.due_on >= ?';
            $params[] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[] = 'oi.due_on <= ?';
            $params[] = $filters['to'];
        }
        $whereSql = implode(' AND ', $where);
        // S oknem splatnosti optimalizátor podíl okna přeceňuje a volí sken celé tabulky (všech firem),
        // i když index splatnosti čte jen výběr (měření v PR). Otevřené bez dolní meze čtou po indexu
        // historii firmy do konce okna: uhrazenost se neukládá, index ji přeskočit nemůže.
        $table = 'other_items oi' . (!empty($filters['from']) || !empty($filters['to']) ? ' FORCE INDEX (idx_other_item_due)' : '');
        return [$table, $whereSql, $params];
    }

    public function list(int $supplierId, array $filters, int $page, int $perPage): array
    {
        [$table, $whereSql, $params] = $this->listWhere($supplierId, $filters);
        $count = $this->db->pdo()->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $whereSql);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $offset = ($page - 1) * $perPage;
        $stmt = $this->db->pdo()->prepare(
            'SELECT oi.*, ' . self::PAID_SQL . ' + oi.settled_outside_amount paid_amount,
                    oi.amount - oi.settled_outside_amount - ' . self::PAID_SQL . ' remaining_amount,
                    k.name kind_name
               FROM ' . $table . '
               LEFT JOIN other_item_kinds k ON k.id = oi.kind_id AND k.supplier_id = oi.supplier_id
              WHERE ' . $whereSql . '
              ORDER BY ' . OtherItemSort::orderBy($filters) . ' LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $offset
        );
        $stmt->execute($params);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $counts = $this->documentCounts($supplierId, array_map(static fn (array $row): int => (int) $row['id'], $items));
        foreach ($items as &$item) {
            $item['document_count'] = $counts[(int) $item['id']] ?? 0;
        }
        unset($item);
        $result = ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
        if ($page === 1) {
            $result['totals'] = $this->remainingTotals($table, $whereSql, $params);
        }
        return $result;
    }

    /**
     * Počet připojených dokumentů pro řádky stránky jedním dotazem (index document_links
     * supplier_id, entity_type, entity_id), vzor InternalDocumentRepository.
     *
     * @param list<int> $ids
     * @return array<int,int>
     */
    private function documentCounts(int $supplierId, array $ids): array
    {
        if ($ids === []) return [];
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT dl.entity_id, COUNT(*)
               FROM document_links dl
              WHERE dl.supplier_id = ? AND dl.entity_type = 'other_item' AND dl.entity_id IN ({$in})
              GROUP BY dl.entity_id"
        );
        $stmt->execute([$supplierId, ...$ids]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * Zbývá uhradit za celý výběr (ne jen načtenou stránku), po straně a měně: pohledávky
     * a závazky ani dvě měny se nesčítají. Jen potvrzené a zaúčtované položky — koncept
     * ještě dluhem není, storno už ne. Přeplatek jedné položky nesnižuje dluh jiné (záporný zůstatek se počítá jako nula).
     * Totéž pravidlo sčítá kniha za běhu z tisknutých řádků ({@see \MyInvoice\Service\Accounting\OtherItemBook\OtherItemBook}),
     * shodu hlídá OtherItemBookTest.
     *
     * @param list<mixed> $params
     * @return list<array{side:string,currency:string,remaining_amount:float}>
     */
    private function remainingTotals(string $table, string $whereSql, array $params): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT oi.side, oi.currency,
                    SUM(GREATEST(oi.amount - oi.settled_outside_amount - " . self::PAID_SQL . ", 0)) remaining_amount
               FROM " . $table . "
              WHERE " . $whereSql . " AND oi.status IN ('confirmed','posted')
              GROUP BY oi.side, oi.currency
              ORDER BY oi.side, oi.currency"
        );
        $stmt->execute($params);
        return array_map(static fn (array $row): array => [
            'side' => (string) $row['side'],
            'currency' => (string) $row['currency'],
            'remaining_amount' => round((float) $row['remaining_amount'], 2),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Seřazená id knihy nad výběrem výpisu ({@see listWhere()}) jedním dotazem: jeden filesort
     * (u zbývá uhradit jedno vyhodnocení úhrad na řádek) místo řazení celého výběru v každé
     * dávce. Množina i pořadí jsou pevné od začátku exportu, takže změna řadicí hodnoty během
     * sázení (párování úhrady, přečíslování) řádek nevynechá ani nezdvojí, a není potřeba
     * transakce přes celé sázení (zámek metadat). V PHP zůstane jen pole celých čísel; řádky
     * se čtou po dávkách ({@see bookRows()}).
     *
     * Řazení převezme zvolené řazení výpisu ({@see OtherItemSort::selected()}), jinak je podle
     * čísla dokladu jako kniha faktur.
     *
     * @param array<string,mixed> $filters výstup {@see \MyInvoice\Http\OtherItemListFilters}
     * @return list<int>
     */
    public function bookOrderedIds(int $supplierId, array $filters): array
    {
        [$table, $whereSql, $params] = $this->listWhere($supplierId, $filters);
        [$key, $dir] = self::bookOrder($filters);
        $stmt = $this->db->pdo()->prepare(
            'SELECT oi.id FROM ' . $table . ' WHERE ' . $whereSql . ' ORDER BY ' . $key . ' ' . $dir . ', oi.id ' . $dir
        );
        $stmt->execute($params);
        $ids = [];
        while (($id = $stmt->fetchColumn()) !== false) $ids[] = (int) $id;
        return $ids;
    }

    /**
     * Řádky knihy pro dávku id v pořadí `$ids`. Položka smazaná během exportu vypadne; ostatní
     * se vytisknou s aktuálními hodnotami, i když mezitím přestaly odpovídat filtru (například
     * koncept potvrzený během sázení). Pevná je množina a pořadí, ne obsah, stejně jako u knihy
     * faktur; jinak by byla potřeba transakce přes celé sázení se zámkem metadat.
     *
     * @param list<int> $ids
     * @return list<array<string,mixed>>
     */
    public function bookRows(int $supplierId, array $ids): array
    {
        if ($ids === []) return [];
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            'SELECT oi.id, oi.side, oi.kind, oi.kind_id, k.name kind_name, oi.title, oi.partner_name,
                    oi.document_no, oi.variable_symbol, oi.issued_on, oi.accounting_on, oi.due_on,
                    oi.currency, oi.amount, oi.status, oi.journal_entry_id, oi.posted_at,
                    ' . self::PAID_SQL . ' + oi.settled_outside_amount paid_amount,
                    oi.amount - oi.settled_outside_amount - ' . self::PAID_SQL . ' remaining_amount
               FROM other_items oi
               LEFT JOIN other_item_kinds k ON k.id = oi.kind_id AND k.supplier_id = oi.supplier_id
              WHERE oi.supplier_id = ? AND oi.deleted_at IS NULL AND oi.id IN (' . $in . ')'
        );
        $stmt->execute([$supplierId, ...$ids]);
        $byId = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
        $out = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) $out[] = $byId[$id];
        }
        return $out;
    }

    /**
     * Řadicí výraz knihy a směr, stejný jako ORDER BY výpisu ({@see OtherItemSort::orderBy()}).
     * Dotaz knihy vybírá jen id, proto zbývá uhradit jako celý výraz místo aliasu výpisu.
     *
     * @param array<string,mixed> $filters
     * @return array{0:string, 1:'ASC'|'DESC'}
     */
    private static function bookOrder(array $filters): array
    {
        $sort = OtherItemSort::selected($filters) ?? ['key' => 'document_no', 'dir' => 'ASC'];
        $key = $sort['key'] === 'remaining_amount'
            ? '(oi.amount - oi.settled_outside_amount - ' . self::PAID_SQL . ')'
            : OtherItemSort::column($sort['key']);
        return [$key, $sort['dir']];
    }

    public function insert(int $supplierId, array $data, ?int $userId): int
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO other_items
              (supplier_id, side, kind, kind_id, title, partner_id, partner_name, issued_on, accounting_on,
               due_on, accrual_from, accrual_to, currency, amount, exchange_rate, amount_czk, variable_symbol,
               counterparty_account, counterparty_bank_code,
               account_code, counter_account_code, note, created_by, updated_by)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $stmt->execute([
            $supplierId, $data['side'], $data['kind'], $data['kind_id'] ?? null, $data['title'], $data['partner_id'],
            $data['partner_name'], $data['issued_on'], $data['accounting_on'], $data['due_on'],
            $data['accrual_from'] ?? null, $data['accrual_to'] ?? null, $data['currency'], $data['amount'], $data['exchange_rate'], $data['amount_czk'],
            $data['variable_symbol'], $data['counterparty_account'] ?? null, $data['counterparty_bank_code'] ?? null,
            $data['account_code'], $data['counter_account_code'],
            $data['note'], $userId, $userId,
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    public function updateDraft(int $supplierId, int $id, array $data, ?int $userId): void
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE other_items SET side = ?, kind = ?, kind_id = ?, title = ?, partner_id = ?, partner_name = ?,
                    issued_on = ?, accounting_on = ?, due_on = ?, accrual_from = ?, accrual_to = ?, currency = ?, amount = ?,
                    exchange_rate = ?, amount_czk = ?, variable_symbol = ?, counterparty_account = ?,
                    counterparty_bank_code = ?, account_code = ?,
                    counter_account_code = ?, note = ?, updated_by = ?, row_version = row_version + 1
              WHERE id = ? AND supplier_id = ? AND status = \'draft\' AND deleted_at IS NULL'
        );
        $stmt->execute([
            $data['side'], $data['kind'], $data['kind_id'] ?? null, $data['title'], $data['partner_id'], $data['partner_name'],
            $data['issued_on'], $data['accounting_on'], $data['due_on'], $data['accrual_from'] ?? null, $data['accrual_to'] ?? null,
            $data['currency'], $data['amount'],
            $data['exchange_rate'], $data['amount_czk'], $data['variable_symbol'],
            $data['counterparty_account'] ?? null, $data['counterparty_bank_code'] ?? null, $data['account_code'],
            $data['counter_account_code'], $data['note'], $userId, $id, $supplierId,
        ]);
    }

    public function softDeleteDraft(int $supplierId, int $id): void
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE other_items SET deleted_at = NOW(), row_version = row_version + 1
              WHERE id = ? AND supplier_id = ? AND status = \'draft\' AND deleted_at IS NULL'
        );
        $stmt->execute([$id, $supplierId]);
    }

    public function cancelDraft(int $supplierId, int $id): void
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE other_items SET status = \'cancelled\', row_version = row_version + 1
              WHERE id = ? AND supplier_id = ? AND status = \'draft\' AND deleted_at IS NULL'
        );
        $stmt->execute([$id, $supplierId]);
    }

    public function setPosted(int $supplierId, int $id, string $status, string $number, ?int $entryId): void
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE other_items SET status = ?, document_no = ?, journal_entry_id = ?, posted_at = NOW(),
                    row_version = row_version + 1 WHERE id = ? AND supplier_id = ? AND status = \'draft\''
        );
        $stmt->execute([$status, $number, $entryId, $id, $supplierId]);
    }

    /** Účet a protiúčet doplněné při zaúčtování z účetního profilu druhu. */
    public function storePostedAccounts(int $supplierId, int $id, string $accountCode, ?string $counterCode): void
    {
        $this->db->pdo()->prepare(
            'UPDATE other_items SET account_code = ?, counter_account_code = ? WHERE id = ? AND supplier_id = ?'
        )->execute([$accountCode, $counterCode, $id, $supplierId]);
    }

    public function setUnposted(int $supplierId, int $id, ?int $userId): void
    {
        $this->db->pdo()->prepare(
            "UPDATE other_items SET status = 'draft', journal_entry_id = NULL, reversal_entry_id = NULL,
                    posted_at = NULL, updated_by = ?, row_version = row_version + 1
              WHERE id = ? AND supplier_id = ? AND status = 'posted' AND deleted_at IS NULL"
        )->execute([$userId, $id, $supplierId]);
    }

    public function setReversed(int $supplierId, int $id, string $status, ?int $entryId): void
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE other_items SET status = ?, reversal_entry_id = ?, row_version = row_version + 1
              WHERE id = ? AND supplier_id = ?'
        );
        $stmt->execute([$status, $entryId, $id, $supplierId]);
    }

    public function setReposted(int $supplierId, int $id, string $accountCode, ?string $counterCode,
        string $accountingOn, int $entryId, int $reversalId, ?int $userId): void
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE other_items SET account_code = ?, counter_account_code = ?, accounting_on = ?,
                    journal_entry_id = ?, reversal_entry_id = ?, updated_by = ?, row_version = row_version + 1
              WHERE id = ? AND supplier_id = ? AND status = \'posted\' AND deleted_at IS NULL'
        );
        $stmt->execute([$accountCode, $counterCode, $accountingOn, $entryId, $reversalId,
            $userId, $id, $supplierId]);
    }

    /**
     * Stav splátek položek ({@see OtherItemInstallmentCoverage::compute}) třemi dotazy bez
     * ohledu na počet položek. Položka bez splátek v mapě chybí.
     *
     * @param list<int> $itemIds
     * @param bool $lock zamknout aktivní úhrady (přiřazení úhrady pod zámkem položky)
     * @return array<int, list<array<string,mixed>>>
     */
    public function installmentCoverage(int $supplierId, array $itemIds, ?string $today = null, bool $lock = false): array
    {
        $itemIds = array_values(array_unique(array_map('intval', $itemIds)));
        if ($itemIds === []) return [];
        $in = implode(',', array_fill(0, count($itemIds), '?'));
        $pdo = $this->db->pdo();
        $installments = $pdo->prepare("SELECT id, other_item_id, position, due_on, amount,
                principal_amount, interest_amount, fee_amount, deductible_interest_amount FROM other_item_installments
            WHERE supplier_id = ? AND other_item_id IN ({$in}) ORDER BY other_item_id, position");
        $installments->execute([$supplierId, ...$itemIds]);
        $plan = [];
        foreach ($installments->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $plan[(int) $row['other_item_id']][] = $row;
        }
        if ($plan === []) return [];
        $planned = array_keys($plan);
        $in = implode(',', array_fill(0, count($planned), '?'));
        $allocations = $pdo->prepare("SELECT other_item_id, installment_id, amount, interest_amount, fee_amount
            FROM other_item_allocations
            WHERE supplier_id = ? AND other_item_id IN ({$in}) AND reversed_on IS NULL
            ORDER BY other_item_id, payment_on, id" . ($lock ? ' FOR UPDATE' : ''));
        $allocations->execute([$supplierId, ...$planned]);
        $paid = [];
        foreach ($allocations->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $paid[(int) $row['other_item_id']][] = $row;
        }
        $settled = $pdo->prepare("SELECT id, settled_outside_amount FROM other_items WHERE supplier_id = ? AND id IN ({$in})");
        $settled->execute([$supplierId, ...$planned]);
        $outside = $settled->fetchAll(PDO::FETCH_KEY_PAIR);
        $today ??= (new \DateTimeImmutable('today'))->format('Y-m-d');
        $result = [];
        foreach ($plan as $itemId => $rows) {
            $result[$itemId] = OtherItemInstallmentCoverage::compute($rows, $paid[$itemId] ?? [],
                (float) ($outside[$itemId] ?? 0), $today);
        }
        return $result;
    }

    /**
     * Stav úhrady položek dávkově. `open` rozhoduje totéž pravidlo jako výpis agendy ({@see OPEN_PAYMENT_SQL}):
     * položka s doplacenou jistinou a nezaplaceným úrokem nebo poplatkem splátek je otevřená.
     *
     * @param list<int> $itemIds
     * @return array<int, array{number:string, side:string, status:string, currency:string, amount:float, paid:float, remaining:float, charges_paid:float, charges_remaining:float, open:bool}>
     */
    public function paymentStatesFor(array $itemIds, int $supplierId): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($itemIds)), 500) as $chunk) {
            $stmt = $this->db->pdo()->prepare('SELECT oi.id, oi.side, oi.status, oi.document_no, UPPER(oi.currency) AS currency, oi.amount, oi.settled_outside_amount AS outside, '
                . self::PAID_SQL . ' AS paid, ' . self::PLANNED_CHARGES_SQL . ' AS charges, ' . self::PAID_CHARGES_SQL . ' AS charges_paid, '
                . self::OPEN_PAYMENT_SQL . ' AS is_open
                  FROM other_items oi
                 WHERE oi.id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') AND oi.supplier_id = ? AND oi.deleted_at IS NULL');
            $stmt->execute([...$chunk, $supplierId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $paid = round((float) $r['paid'] + (float) $r['outside'], 2);
                $out[(int) $r['id']] = [
                    'number'            => trim((string) $r['document_no']) !== '' ? trim((string) $r['document_no']) : '#' . $r['id'],
                    'side'              => (string) $r['side'],
                    'status'            => (string) $r['status'],
                    'currency'          => (string) $r['currency'],
                    'amount'            => (float) $r['amount'],
                    'paid'              => $paid,
                    'remaining'         => round((float) $r['amount'] - $paid, 2),
                    'charges_paid'      => round((float) $r['charges_paid'], 2),
                    'charges_remaining' => max(round((float) $r['charges'] - (float) $r['charges_paid'], 2), 0.0),
                    'open'              => (bool) $r['is_open'],
                ];
            }
        }
        return $out;
    }

    /**
     * Položky založené ze zůstatku zápisu: vlastní zápis nemají, jejich předpisem je řádek zápisu
     * (vazba `origin`, {@see OtherItemService::hasJournalOrigin()}). Zrušený předpis (storno položky) se nepočítá.
     *
     * Celý zápis se posuzuje za každou položku zvlášť, ne za všechny dohromady jako v JournalEntryDocuments::originItems():
     * tam jde o to, komu zápis patří, tady o to, zda stav a podklad jedné položky vypovídají o celém zápisu.
     *
     * @param list<int> $entryIds
     * @return array<int, array<int,bool>> zápis → položka → odpovídá její předpis celému zápisu?
     */
    public function originItemsOf(array $entryIds, int $supplierId): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($entryIds)), 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            // Indexy zápisu jsou vynucené jako v JournalEntryDocuments::originItems(): bez nich smí optimalizátor číst celou firmu.
            $stmt = $this->db->pdo()->prepare(
                "SELECT a.entry_id, a.doc_id, SUM(a.amount) AS amount
                   FROM journal_settlement_allocations a FORCE INDEX (uq_jsa_line_doc)
                  WHERE a.supplier_id = ? AND a.entry_id IN ({$in}) AND a.doc_type = 'other_item' AND a.kind = 'origin' AND a.released_on IS NULL
                  GROUP BY a.entry_id, a.doc_id
                  ORDER BY a.entry_id, a.doc_id"
            );
            $stmt->execute([$supplierId, ...$chunk]);
            $origins = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($origins === []) {
                continue;
            }
            $entries = array_values(array_unique(array_column($origins, 'entry_id')));
            // Částka zápisu se sčítá jednou za zápis, ne za každou položku; červené storno ji snižuje.
            $stmt = $this->db->pdo()->prepare(
                "SELECT l.entry_id, SUM(l.signed_amount) FROM journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry)
                  WHERE l.supplier_id = ? AND l.entry_id IN (" . implode(',', array_fill(0, count($entries), '?')) . ") AND l.side = 'debit'
                  GROUP BY l.entry_id"
            );
            $stmt->execute([$supplierId, ...$entries]);
            $totals = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach ($origins as $r) {
                $out[(int) $r['entry_id']][(int) $r['doc_id']] = abs((float) $r['amount'] - (float) ($totals[$r['entry_id']] ?? 0)) < 0.005;
            }
        }
        return $out;
    }

    /**
     * Platné (nestornované) úhrady položek po řádcích, dávkově: jediný výčet pro účetní doklad PDF
     * i balíček podkladů, obdoba {@see PurchaseInvoiceRepository::settlementRowsFor()}. Součet `amount`
     * je „Uhrazeno" položky (jistina, {@see PAID_SQL} + mimo evidenci); úrok a poplatek saldo nesnižují,
     * proto stojí zvlášť. Zdroj zápočtu (`journal`) je zápis deníku, ne samotný rozpad řádku.
     *
     * @param list<int> $itemIds
     * @return array<int, list<array{channel:string, date:?string, reference:?string, amount:float, interest:float, fee:float, source_id:?int, posted:?bool}>>
     */
    public function paymentRowsFor(array $itemIds, int $supplierId): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($itemIds)), 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->pdo()->prepare(
                "SELECT a.other_item_id AS doc_id, a.payment_on AS paid_on, a.id AS row_id,
                        CASE WHEN a.bank_transaction_id IS NOT NULL THEN 'bank' WHEN a.cash_document_id IS NOT NULL THEN 'cash' ELSE 'journal' END AS channel,
                        CASE WHEN a.bank_transaction_id IS NOT NULL THEN IF(bs.id IS NULL, NULL, CONCAT('výpis ', COALESCE(NULLIF(bs.statement_number, ''), CONCAT('#', bs.id))))
                             WHEN a.cash_document_id IS NOT NULL THEN cd.doc_number ELSE oe.document_no END AS reference,
                        a.amount, a.interest_amount AS interest, a.fee_amount AS fee,
                        COALESCE(a.bank_transaction_id, a.cash_document_id, ja.entry_id) AS source_id,
                        IF(a.bank_transaction_id IS NULL, NULL, EXISTS (SELECT 1 FROM journal_entries je
                            WHERE je.supplier_id = a.supplier_id AND je.source_type = 'bank' AND je.active_source_id = a.bank_transaction_id
                              AND je.posted_at IS NOT NULL)) AS posted
                   FROM other_item_allocations a
              LEFT JOIN bank_transactions bt ON bt.id = a.bank_transaction_id
              LEFT JOIN bank_statements bs ON bs.id = bt.statement_id AND bs.supplier_id = a.supplier_id
              LEFT JOIN cash_documents cd ON cd.supplier_id = a.supplier_id AND cd.id = a.cash_document_id
              LEFT JOIN journal_settlement_allocations ja ON ja.id = a.journal_allocation_id AND ja.supplier_id = a.supplier_id
              LEFT JOIN journal_entries oe ON oe.id = ja.entry_id AND oe.supplier_id = ja.supplier_id
                  WHERE a.other_item_id IN ({$in}) AND a.supplier_id = ? AND a.reversed_on IS NULL
              UNION ALL
                 SELECT oi.id, NULL, NULL, 'outside', NULL, oi.settled_outside_amount, 0, 0, NULL, NULL
                   FROM other_items oi
                  WHERE oi.id IN ({$in}) AND oi.supplier_id = ? AND oi.settled_outside_amount <> 0
               ORDER BY doc_id, paid_on IS NULL, paid_on, row_id"
            );
            $stmt->execute([...$chunk, $supplierId, ...$chunk, $supplierId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $reference = trim((string) $r['reference']);
                $out[(int) $r['doc_id']][] = [
                    'channel'   => (string) $r['channel'],
                    'date'      => $r['paid_on'] !== null ? (string) $r['paid_on'] : null,
                    'reference' => $reference !== '' ? $reference : null,
                    'amount'    => (float) $r['amount'],
                    'interest'  => (float) $r['interest'],
                    'fee'       => (float) $r['fee'],
                    'source_id' => $r['source_id'] !== null ? (int) $r['source_id'] : null,
                    'posted'    => $r['posted'] !== null ? (bool) $r['posted'] : null,
                ];
            }
        }
        return $out;
    }
}
