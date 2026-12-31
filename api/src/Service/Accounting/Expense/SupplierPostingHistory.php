<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Expense;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Bank\BankMessageNormalizer;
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
 * U konkrétního dokladu má přednost shoda textu hlavní položky ({@see self::forInvoice()}).
 */
final class SupplierPostingHistory
{
    public const WINDOW = 10;
    public const MIN_DOCS = 3;
    public const MIN_SHARE = 0.8;
    public const PREFERRED_DAYS = 730;
    private const FETCH_LIMIT = 40;
    /** Tolik posledních shodných dokladů stačí, když se účtování dodavatele změnilo. */
    private const CHANGED_PRACTICE = 4;
    /** Stejný text u jiných dodavatelů rozhodne jen při opakované jednoznačné shodě. */
    private const MIN_SAME_TEXT = 3;
    private const MAIN_ITEM_SQL = '(SELECT main_item.description FROM purchase_invoice_items main_item
         WHERE main_item.purchase_invoice_id = pi.id
         ORDER BY ABS(main_item.total_without_vat) DESC, main_item.id LIMIT 1)';
    private const EXCLUDED_REGEXP = '^(311|321|314|324|325|33|34|221|211)';

    /** @var array<string,array{decision:?array<string,mixed>,documents:int}> */
    private array $cache = [];

    public function __construct(
        private readonly Connection $db,
        private readonly PostingService $posting,
    ) {}

    /**
     * Účet pro konkrétní doklad. Od lookup() se liší tím, že zná text hlavní položky:
     * dodavatel, který fakturuje zboží i služby, se pozná podle položky, ne podle průměru.
     *
     * Pořadí: stejná položka téhož dodavatele, převažující účet dodavatele, čtyři poslední
     * shodné doklady, dva shodné doklady, jediná stejná položka. U nového dodavatele se
     * stejný text hledá v ostatních dokladech firmy.
     *
     * @return array{account_code:string,account_name:?string,hits:int,total:int,last_date:string,recent:bool,basis:string}|null
     */
    public function forInvoice(int $supplierId, int $invoiceId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT pi.vendor_id, COALESCE(pi.tax_date, pi.issue_date) dt, ' . self::MAIN_ITEM_SQL . ' item_text
               FROM purchase_invoices pi WHERE pi.id = ? AND pi.supplier_id = ? AND pi.document_kind = "invoice"'
        );
        $stmt->execute([$invoiceId, $supplierId]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($invoice === false || (int) $invoice['vendor_id'] <= 0) {
            return null;
        }
        $date = self::date($invoice['dt'] === null ? null : (string) $invoice['dt']);
        $text = BankMessageNormalizer::normalize((string) ($invoice['item_text'] ?? ''));
        $documents = $this->documents($supplierId, (int) $invoice['vendor_id'], $date, $invoiceId);
        $decision = self::decideForText($documents, $text, $date ?? date('Y-m-d'));
        if ($decision === null && $documents === [] && $text !== '') {
            $decision = $this->sameTextElsewhere($supplierId, $invoiceId, (string) $invoice['item_text'], $text, $date);
        }
        if ($decision === null) {
            return null;
        }
        $usable = $this->usableAccount($supplierId, $decision, $date ?? date('Y-m-d'));
        return $usable === null ? null : $usable + ['basis' => $decision['basis']];
    }

    /**
     * @param list<array{date:string,account_code:string,text:string}> $documents od nejnovějšího
     * @return array{account_code:string,hits:int,total:int,last_date:string,recent:bool,basis:string}|null
     */
    public static function decideForText(array $documents, string $text, string $asOf): ?array
    {
        $same = $text === '' ? [] : array_values(array_filter($documents, static fn (array $doc): bool => $doc['text'] === $text));
        $agreed = self::unanimous($same, 2);
        if ($agreed !== null) {
            return $agreed + ['basis' => 'item'];
        }
        $vendor = self::decide($documents, $asOf)
            ?? self::unanimous(array_slice($documents, 0, self::CHANGED_PRACTICE), self::CHANGED_PRACTICE)
            ?? self::unanimous($documents, 2);
        if ($vendor !== null) {
            return $vendor + ['basis' => 'vendor'];
        }
        $single = count($documents) === 1 ? self::unanimous($same, 1) : null;
        return $single === null ? null : $single + ['basis' => 'item'];
    }

    /**
     * @param list<array{date:string,account_code:string}> $documents
     * @return array{account_code:string,hits:int,total:int,last_date:string,recent:bool}|null
     */
    private static function unanimous(array $documents, int $minimum): ?array
    {
        $window = array_slice($documents, 0, self::WINDOW);
        if (count($window) < $minimum || count(array_unique(array_column($window, 'account_code'))) !== 1) {
            return null;
        }
        return [
            'account_code' => $window[0]['account_code'],
            'hits' => count($window),
            'total' => count($window),
            'last_date' => $window[0]['date'],
            'recent' => true,
        ];
    }

    /** @return array{account_code:string,hits:int,total:int,last_date:string,recent:bool,basis:string}|null */
    private function sameTextElsewhere(int $supplierId, int $invoiceId, string $rawText, string $text, ?string $ceiling): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT DISTINCT pi.id
               FROM purchase_invoice_items pii
               JOIN purchase_invoices pi ON pi.id = pii.purchase_invoice_id
              WHERE pi.supplier_id = ? AND pi.id <> ? AND pi.status <> "cancelled" AND pi.document_kind = "invoice"
                AND (? IS NULL OR COALESCE(pi.tax_date, pi.issue_date) <= ?)
                AND REGEXP_REPLACE(pii.description, "[0-9]+", "") = REGEXP_REPLACE(?, "[0-9]+", "")
              ORDER BY COALESCE(pi.tax_date, pi.issue_date) DESC, pi.id DESC
              LIMIT ' . self::FETCH_LIMIT
        );
        $stmt->execute([$supplierId, $invoiceId, $ceiling, $ceiling, $rawText]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if (count($ids) < self::MIN_SAME_TEXT) {
            return null;
        }
        $documents = array_values(array_filter(
            $this->mainAccounts($supplierId, 'pi.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids),
            static fn (array $doc): bool => $doc['text'] === $text,
        ));
        $agreed = self::unanimous($documents, self::MIN_SAME_TEXT);
        return $agreed === null ? null : $agreed + ['basis' => 'other_vendor'];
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

    /** @return list<array{date:string,account_code:string,text:string}> */
    private function documents(int $supplierId, int $vendorId, ?string $ceiling, ?int $excludeInvoiceId): array
    {
        return $this->mainAccounts(
            $supplierId,
            'pi.vendor_id = ? AND pi.id <> ? AND (? IS NULL OR COALESCE(pi.tax_date, pi.issue_date) <= ?)',
            [$vendorId, $excludeInvoiceId ?? 0, $ceiling, $ceiling],
        );
    }

    /**
     * Hlavní MD účet a text hlavní položky zaúčtovaných dokladů od nejnovějšího.
     *
     * @param list<mixed> $params
     * @return list<array{date:string,account_code:string,text:string}>
     */
    private function mainAccounts(int $supplierId, string $condition, array $params): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT d.id, d.dt, d.item_text, coa.account_code, SUM(jel.signed_amount) amount
               FROM (
                    SELECT pi.id, COALESCE(pi.tax_date, pi.issue_date) dt, je.id entry_id, ' . self::MAIN_ITEM_SQL . ' item_text
                      FROM purchase_invoices pi
                      JOIN journal_entries je
                        ON je.supplier_id = pi.supplier_id AND je.source_type = "purchase_invoice"
                       AND je.source_id = pi.id AND je.reversed_by IS NULL
                     WHERE pi.supplier_id = ? AND ' . $condition . '
                       AND pi.status <> "cancelled" AND pi.document_kind = "invoice"
                     ORDER BY dt DESC, pi.id DESC
                     LIMIT ' . self::FETCH_LIMIT . '
               ) d
               JOIN journal_entry_lines jel ON jel.entry_id = d.entry_id AND jel.side = "debit"
               JOIN chart_of_accounts coa ON coa.id = jel.account_id AND coa.supplier_id = ?
              WHERE coa.account_code NOT REGEXP "' . self::EXCLUDED_REGEXP . '"
              GROUP BY d.id, d.dt, d.item_text, coa.account_code'
        );
        $stmt->execute([$supplierId, ...$params, $supplierId]);
        $main = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['id'];
            $amount = (float) $row['amount'];
            $code = (string) $row['account_code'];
            if (!isset($main[$id]) || $amount > $main[$id]['amount']
                || ($amount === $main[$id]['amount'] && strcmp($code, $main[$id]['account_code']) < 0)) {
                $main[$id] = ['id' => $id, 'date' => (string) $row['dt'], 'account_code' => $code, 'amount' => $amount,
                    'text' => BankMessageNormalizer::normalize((string) ($row['item_text'] ?? ''))];
            }
        }
        usort($main, static fn (array $a, array $b): int => strcmp($b['date'], $a['date']) ?: ($b['id'] <=> $a['id']));
        return array_map(static fn (array $doc): array => [
            'date' => $doc['date'], 'account_code' => $doc['account_code'], 'text' => $doc['text'],
        ], $main);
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
