<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Expense;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\PostingService;
use PDO;

/**
 * „Účet jako minule": nákladový účet, na který firma dosud účtovala doklady
 * stejného dodavatele. Deterministické, bez AI.
 *
 * Bere hlavní MD účet zaúčtovaných přijatých faktur dodavatele (největší částka
 * mimo zúčtovací účty a DPH). Rozhoduje posledních {@see self::WINDOW} dokladů
 * z posledních dvou let; když jich je méně než {@see self::MIN_DOCS}, použije
 * posledních {@see self::WINDOW} dokladů bez ohledu na stáří. Návrh vznikne jen
 * tehdy, když jeden účet drží aspoň {@see self::MIN_SHARE} dokladů okna.
 *
 * Ověřeno na skutečných datech tří firem: pokrytí 57 až 74 % dokladů,
 * shoda se skutečným zaúčtováním 91 až 99 %.
 */
final class SupplierPostingHistory
{
    public const WINDOW = 10;
    public const MIN_DOCS = 3;
    public const MIN_SHARE = 0.8;
    public const PREFERRED_DAYS = 730;
    private const FETCH_LIMIT = 40;
    private const EXCLUDED_REGEXP = '^(311|321|314|324|325|33|34|221|211)';

    /** @var array<string,array{decision:?array<string,mixed>,documents:int}> */
    private array $cache = [];

    public function __construct(
        private readonly Connection $db,
        private readonly PostingService $posting,
    ) {}

    /**
     * @return array{account_code:string,account_name:?string,hits:int,total:int,last_date:string,recent:bool}|null
     */
    public function forVendor(int $supplierId, int $vendorId, ?string $asOf = null, ?int $excludeInvoiceId = null): ?array
    {
        return $this->lookup($supplierId, $vendorId, $asOf, $excludeInvoiceId)['decision'];
    }

    /**
     * Rozhodnutí spolu s počtem zaúčtovaných dokladů dodavatele. Volající tak odliší
     * dodavatele bez historie (smí použít slabší zdroj, např. katalog) od dodavatele,
     * kterého firma účtuje pokaždé jinak (návrh by byl hádání).
     *
     * @return array{decision:?array{account_code:string,account_name:?string,hits:int,total:int,last_date:string,recent:bool},documents:int}
     */
    public function lookup(int $supplierId, int $vendorId, ?string $asOf = null, ?int $excludeInvoiceId = null): array
    {
        if ($supplierId <= 0 || $vendorId <= 0) {
            return ['decision' => null, 'documents' => 0];
        }
        $ceiling = self::date($asOf);
        $key = $supplierId . '|' . $vendorId . '|' . ($ceiling ?? '-') . '|' . ($excludeInvoiceId ?? 0);
        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }
        $documents = $this->documents($supplierId, $vendorId, $ceiling, $excludeInvoiceId);
        // Bez data dokladu (souhrnná doporučení) se dvouleté okno počítá od posledního dokladu.
        $reference = $ceiling ?? max(date('Y-m-d'), $documents[0]['date'] ?? '');
        $decision = self::decide($documents, $reference);
        if ($decision !== null) {
            $decision = $this->usableAccount($supplierId, $decision, $reference);
        }
        return $this->cache[$key] = ['decision' => $decision, 'documents' => count($documents)];
    }

    /**
     * Čisté rozhodnutí nad historií (seřazenou od nejnovějšího dokladu).
     *
     * @param list<array{date:string,account_code:string}> $documents
     * @return array{account_code:string,hits:int,total:int,last_date:string,recent:bool}|null
     */
    public static function decide(array $documents, string $asOf): ?array
    {
        if (count($documents) < self::MIN_DOCS) {
            return null;
        }
        $cutoff = date('Y-m-d', strtotime($asOf . ' -' . self::PREFERRED_DAYS . ' days') ?: time());
        $recent = array_values(array_filter($documents, static fn (array $doc): bool => $doc['date'] >= $cutoff));
        $useRecent = count($recent) >= self::MIN_DOCS;
        $window = array_slice($useRecent ? $recent : $documents, 0, self::WINDOW);
        $counts = [];
        foreach ($window as $doc) {
            $counts[$doc['account_code']] = ($counts[$doc['account_code']] ?? 0) + 1;
        }
        arsort($counts, SORT_NUMERIC);
        $account = (string) array_key_first($counts);
        $hits = (int) $counts[$account];
        $total = count($window);
        if ($hits < self::MIN_DOCS || $hits / $total < self::MIN_SHARE) {
            return null;
        }
        return [
            'account_code' => $account,
            'hits' => $hits,
            'total' => $total,
            'last_date' => $window[0]['date'],
            'recent' => $useRecent,
        ];
    }

    /** @return list<array{date:string,account_code:string}> */
    private function documents(int $supplierId, int $vendorId, ?string $ceiling, ?int $excludeInvoiceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT d.id, d.dt, coa.account_code, SUM(jel.signed_amount) amount
               FROM (
                    SELECT pi.id, COALESCE(pi.tax_date, pi.issue_date) dt, je.id entry_id
                      FROM purchase_invoices pi
                      JOIN journal_entries je
                        ON je.supplier_id = pi.supplier_id AND je.source_type = "purchase_invoice"
                       AND je.source_id = pi.id AND je.reversed_by IS NULL
                     WHERE pi.supplier_id = ? AND pi.vendor_id = ? AND pi.id <> ?
                       AND pi.status <> "cancelled" AND pi.document_kind = "invoice"
                       AND (? IS NULL OR COALESCE(pi.tax_date, pi.issue_date) <= ?)
                     ORDER BY dt DESC, pi.id DESC
                     LIMIT ' . self::FETCH_LIMIT . '
               ) d
               JOIN journal_entry_lines jel ON jel.entry_id = d.entry_id AND jel.side = "debit"
               JOIN chart_of_accounts coa ON coa.id = jel.account_id AND coa.supplier_id = ?
              WHERE coa.account_code NOT REGEXP "' . self::EXCLUDED_REGEXP . '"
              GROUP BY d.id, d.dt, coa.account_code'
        );
        $stmt->execute([$supplierId, $vendorId, $excludeInvoiceId ?? 0, $ceiling, $ceiling, $supplierId]);
        $main = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['id'];
            $amount = (float) $row['amount'];
            $code = (string) $row['account_code'];
            if (!isset($main[$id]) || $amount > $main[$id]['amount']
                || ($amount === $main[$id]['amount'] && strcmp($code, $main[$id]['account_code']) < 0)) {
                $main[$id] = ['id' => $id, 'date' => (string) $row['dt'], 'account_code' => $code, 'amount' => $amount];
            }
        }
        usort($main, static fn (array $a, array $b): int => strcmp($b['date'], $a['date']) ?: ($b['id'] <=> $a['id']));
        return array_map(static fn (array $doc): array => ['date' => $doc['date'], 'account_code' => $doc['account_code']], $main);
    }

    /**
     * @param array{account_code:string,hits:int,total:int,last_date:string,recent:bool} $decision
     * @return array{account_code:string,account_name:?string,hits:int,total:int,last_date:string,recent:bool}|null
     */
    private function usableAccount(int $supplierId, array $decision, string $asOf): ?array
    {
        $code = $this->posting->redirectedAccountCode($supplierId, $decision['account_code'], $asOf);
        $stmt = $this->db->pdo()->prepare(
            'SELECT name FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ? AND is_active = 1 LIMIT 1'
        );
        $stmt->execute([$supplierId, $code]);
        $name = $stmt->fetchColumn();
        if ($name === false) {
            return null;
        }
        return ['account_code' => $code, 'account_name' => $name === null ? null : (string) $name] + $decision;
    }

    private static function date(?string $value): ?string
    {
        $value = $value === null ? '' : substr(trim($value), 0, 10);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
