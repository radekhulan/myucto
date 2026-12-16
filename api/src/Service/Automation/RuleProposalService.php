<?php

declare(strict_types=1);

namespace MyInvoice\Service\Automation;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\BankPostingRuleRepository;
use MyInvoice\Repository\SupplierBankAccountRepository;
use MyInvoice\Service\Accounting\Bank\BankMessageNormalizer;
use MyInvoice\Service\Accounting\Bank\BankPostingRuleValidator;
use MyInvoice\Service\Accounting\Bank\BankPostingService;
use MyInvoice\Service\Accounting\OperationType;
use MyInvoice\Service\Accounting\SaldoAccounts;
use MyInvoice\Service\Accounting\Setup\AccountingRuleEquivalence;
use MyInvoice\Service\Bank\AccountNumberNormalizer;
use MyInvoice\Service\Bank\VariableSymbolNormalizer;
use PDO;

final class RuleProposalService
{
    /**
     * Nejdelší variabilní symbol (`bank_posting_rules.variable_symbol`). Delší reference
     * z výpisu se do pravidla nevejde a zkrácená by chytala jiné platby: shluk i návrh
     * pak stojí na textu zprávy.
     */
    private const VS_MAX_LENGTH = 10;
    /** Pravidlo musí ušetřit práci: aspoň tolik pohybů shluku. */
    public const MIN_WORTHWHILE_TX = 3;
    /** Poslední pohyb shluku nesmí být starší (měsíce). */
    public const RECENT_MONTHS = 12;
    /** Okno, ve kterém musí být aspoň jeden otevřený pohyb (měsíce). */
    public const OPEN_MONTHS = 6;
    /** Shluk podle VS (číslo faktury) dává smysl jen přes tolik různých měsíců. */
    public const MIN_VS_MONTHS = 3;
    /** Převažující zaúčtování musí nést aspoň tento podíl zaúčtovaných pohybů. */
    public const MIN_POSTING_SHARE = 0.9;
    /** Z historie se učí jen shluk s aspoň tolika zaúčtovanými pohyby. */
    public const MIN_POSTED_TX = 3;
    /** Rozsah částek pravidla: pozorované minimum a maximum rozšířené o tento podíl. */
    public const AMOUNT_TOLERANCE = 0.25;
    private const BANK_SYNTHETIC = '221';
    private const NAME_MAX_LENGTH = 60;
    private const PAIRED_STATUSES = ['auto_exact', 'auto_partial', 'manual'];

    public function __construct(
        private readonly Connection $db,
        private readonly BankPostingRuleRepository $rules,
        private readonly SupplierBankAccountRepository $bankAccounts,
        private readonly AccountingPeriodRepository $periods,
        private readonly BankPostingService $posting,
    ) {}

    /**
     * Shluky opakovaných pohybů a návrh bankovního pravidla pro každý z nich.
     *
     * Úhrady dokladů (zaúčtování na saldokonto) se nenavrhují nikdy, patří do párování.
     * `$onlyWorthwhile` (asistent nastavení) navíc pustí jen pravidla, která ušetří
     * práci: aspoň {@see MIN_WORTHWHILE_TX} pohybů, poslední do {@see RECENT_MONTHS}
     * měsíců, aspoň jeden nespárovaný a nezaúčtovaný pohyb za {@see OPEN_MONTHS} měsíců
     * a u shluku podle VS pohyby aspoň ve {@see MIN_VS_MONTHS} různých měsících.
     *
     * @return array<string,mixed>
     */
    public function analyze(int $supplierId, int $monthsBack = 27, bool $includePostedHistory = false, bool $onlyWorthwhile = false): array
    {
        $monthsBack = max(1, min(60, $monthsBack));
        $historyFilter = $includePostedHistory ? '' : "
                AND bt.match_status='unmatched' AND hp.source_id IS NULL
                AND " . \MyInvoice\Service\Bank\BankTransactionPostingScope::noMigrationReviewSql('bt') . "
                AND NOT EXISTS(SELECT 1 FROM bank_posting_suggestions pending_bps
                                WHERE pending_bps.supplier_id=? AND pending_bps.bank_transaction_id=bt.id
                                  AND pending_bps.status IN ('pending','needs_input','blocked','approved','auto_posted'))";
        $stmt = $this->db->pdo()->prepare(
            "SELECT bt.*,bs.account_number recipient_account,bs.bank_code recipient_bank,
                    EXISTS(SELECT 1 FROM accounting_periods ap WHERE ap.supplier_id=?
                           AND bt.posted_at BETWEEN ap.starts_on AND ap.ends_on AND ap.status <> 'open') period_locked,
                    EXISTS(SELECT 1 FROM bank_posting_suggestions bps WHERE bps.supplier_id=? AND bps.bank_transaction_id=bt.id
                           AND bps.status IN ('pending','needs_input','blocked','approved','auto_posted')) suggestion_exists,
                    EXISTS(SELECT 1 FROM journal_entries historical_je
                            WHERE historical_je.supplier_id=? AND historical_je.source_type='bank'
                              AND historical_je.source_id=bt.id) posting_history_exists,
                    hp.source_id historical_entry, hp.line_count historical_line_count, hp.saldo_line historical_saldo,
                    CASE WHEN hp.line_count=2 THEN hp.debit_code END historical_debit_code,
                    CASE WHEN hp.line_count=2 THEN hp.credit_code END historical_credit_code
              FROM bank_transactions bt JOIN bank_statements bs ON bs.id=bt.statement_id
              LEFT JOIN (
                    SELECT je.source_id,
                           COUNT(DISTINCT jel.id) line_count,
                           MAX(CASE WHEN jel.side='debit' THEN coa.account_code END) debit_code,
                           MAX(CASE WHEN jel.side='credit' THEN coa.account_code END) credit_code,
                           MAX(CASE WHEN LEFT(REPLACE(coa.account_code,'.',''),3) IN (" . self::saldoSqlList() . ") THEN 1 ELSE 0 END) saldo_line
                      FROM journal_entries je
                      JOIN journal_entry_lines jel ON jel.entry_id=je.id AND jel.supplier_id=je.supplier_id
                      JOIN chart_of_accounts coa ON coa.id=jel.account_id AND coa.supplier_id=je.supplier_id
                     WHERE je.supplier_id=? AND je.source_type='bank'
                       AND je.posted_at IS NOT NULL AND je.reversed_by IS NULL
                       AND NOT EXISTS(SELECT 1 FROM journal_entries reversed_je WHERE reversed_je.reversed_by=je.id)
                     GROUP BY je.source_id
              ) hp ON hp.source_id=bt.id
              WHERE bs.supplier_id=? AND bt.posted_at >= DATE_SUB(CURDATE(),INTERVAL ? MONTH)
                AND COALESCE(bt.currency,bs.currency,'CZK')='CZK'" . $historyFilter
        );
        $params = [$supplierId, $supplierId, $supplierId, $supplierId, $supplierId, $monthsBack];
        if (!$includePostedHistory) {
            $params[] = $supplierId;
        }
        $stmt->execute($params);
        $transactions = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $clusters = [];
        $lockedPeriods = [];
        foreach ($transactions as $tx) {
            $key = $this->clusterKey($tx);
            if ($key === null) continue;
            $clusters[$key][] = $tx;
            if ($tx['historical_entry'] === null && !(bool) $tx['suggestion_exists'] && (bool) $tx['period_locked']) {
                $lockedPeriods[substr((string) $tx['posted_at'], 0, 7)] = true;
            }
        }

        $result = [];
        $covered = 0;
        $skipped = ['saldo' => 0, 'inconsistent' => 0, 'rare' => 0, 'stale' => 0, 'no_open' => 0, 'vs_months' => 0];
        $today = new \DateTimeImmutable('today');
        $recentFrom = $today->modify('-' . self::RECENT_MONTHS . ' months')->format('Y-m-d');
        $openFrom = $today->modify('-' . self::OPEN_MONTHS . ' months')->format('Y-m-d');
        foreach ($clusters as $key => $rows) {
            if (count($rows) < 2) continue;
            usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['posted_at'], (string) $b['posted_at']) ?: ((int) $a['id'] <=> (int) $b['id']));
            $first = $rows[0];
            $last = $rows[array_key_last($rows)];
            $posting = $includePostedHistory
                ? self::consistentHistoricalPosting($rows)
                : $this->historicalPostingByCounterparty($supplierId, $first);
            // Účetní pohyby shluku účtovala jako úhradu dokladu (i vícořádkově s poplatkem):
            // pravidlo by úhradu obešlo, patří do párování.
            $saldoPosted = count(array_filter($rows, static fn (array $r): bool => (bool) ($r['historical_saldo'] ?? false)));
            if (($posting === null && $saldoPosted > 0)
                || ($posting !== null && (SaldoAccounts::isSaldo($posting['debit']) || SaldoAccounts::isSaldo($posting['credit'])))) {
                $skipped['saldo']++;
                continue;
            }
            // Pohyby účtované pokaždé jinak nebo vícořádkově (splátka jistina + úrok)
            // jednoduché pravidlo MD/D nezopakuje.
            if ($includePostedHistory && $posting === null
                && count(array_filter($rows, static fn (array $r): bool => ($r['historical_entry'] ?? null) !== null)) >= self::MIN_POSTED_TX) {
                $skipped['inconsistent']++;
                continue;
            }
            $openRecent = count(array_filter($rows, static fn (array $r): bool =>
                !(bool) $r['posting_history_exists']
                && !in_array((string) ($r['match_status'] ?? ''), [...self::PAIRED_STATUSES, 'ignored'], true)
                && substr((string) $r['posted_at'], 0, 10) >= $openFrom));
            if ($onlyWorthwhile) {
                $reason = self::notWorthwhileReason($key, $rows, $openRecent, $recentFrom);
                if ($reason !== null) {
                    $skipped[$reason]++;
                    continue;
                }
            }
            $covered += count($rows);
            $recipient = $this->accountEndpoint($supplierId, (string) ($first['recipient_account'] ?? ''), isset($first['recipient_bank']) ? (string) $first['recipient_bank'] : null);
            $counterpartyEndpoint = $this->accountEndpoint(
                $supplierId,
                (string) ($first['counterparty_account'] ?? ''),
                isset($first['counterparty_bank']) ? (string) $first['counterparty_bank'] : null,
                isset($first['counterparty_name']) ? (string) $first['counterparty_name'] : null,
            );
            $incoming = (float) $first['amount'] >= 0;
            $flow = [
                'from' => $incoming ? $counterpartyEndpoint : $recipient,
                'to' => $incoming ? $recipient : $counterpartyEndpoint,
                'own_transfer' => $recipient['own'] && $counterpartyEndpoint['own'],
            ];
            if ($posting === null && $flow['own_transfer']) {
                $posting = $incoming ? ['debit' => '221', 'credit' => '261'] : ['debit' => '261', 'credit' => '221'];
            }
            $amounts = array_map(static fn (array $r): float => abs((float) $r['amount']), $rows);
            $prefix = mb_substr(BankMessageNormalizer::normalize((string) ($first['description'] ?? '')), 0, 40);
            if ($posting !== null && !$flow['own_transfer']) {
                $posting = self::plainBankSide($posting, $incoming);
            }
            $counterparty = AccountNumberNormalizer::canonical((string) ($first['counterparty_account'] ?? ''));
            $vs = VariableSymbolNormalizer::digits((string) ($first['variable_symbol'] ?? ''));
            if (strlen($vs) > self::VS_MAX_LENGTH) {
                $vs = '';
            }
            $proposal = [
                'name' => $flow['own_transfer']
                    ? trim((string) (($flow['from']['label'] ?: $flow['from']['account_number']) . ' → ' . ($flow['to']['label'] ?: $flow['to']['account_number'])))
                    : self::ruleName($first, $key),
                'direction' => (float) $first['amount'] >= 0 ? 'incoming' : 'outgoing',
                'counterparty_account' => $counterparty,
                'counterparty_bank' => AccountNumberNormalizer::canonicalBankCode((string) ($first['counterparty_bank'] ?? '')),
                'variable_symbol' => $counterparty === null && $vs !== '' ? $vs : null,
                'message_contains' => $counterparty === null && $vs === '' ? ($prefix !== '' ? $prefix : null) : null,
                'amount_min' => round(min($amounts) * (1 - self::AMOUNT_TOLERANCE), 2),
                'amount_max' => round(max($amounts) * (1 + self::AMOUNT_TOLERANCE), 2),
                'debit_account_code' => $posting['debit'] ?? null,
                'credit_account_code' => $posting['credit'] ?? null,
                'description' => $first['description'] ?: null,
                'mode' => 'suggest',
                'operation_type' => $flow['own_transfer'] ? OperationType::BANK_TRANSFER_OWN : OperationType::BANK_RULE_CUSTOM,
                'own_transfer' => $flow['own_transfer'],
                'tx_ids' => array_map(
                    static fn (array $r): int => (int) $r['id'],
                    array_values(array_filter($rows, static fn (array $r): bool =>
                        !(bool) $r['posting_history_exists'] && !(bool) $r['suggestion_exists']
                        && !in_array((string) ($r['match_status'] ?? ''), [...self::PAIRED_STATUSES, 'ignored'], true))),
                ),
            ];
            if (!$flow['own_transfer']
                && $proposal['debit_account_code'] !== null
                && $proposal['credit_account_code'] !== null
                && $this->hasEquivalentActive($supplierId, $proposal)
            ) {
                continue;
            }
            $result[] = [
                'key' => $key, 'direction' => $proposal['direction'],
                'counterparty_account' => $counterparty, 'counterparty_bank' => $proposal['counterparty_bank'],
                'counterparty_name' => trim((string) ($first['counterparty_name'] ?? '')) ?: null,
                'variable_symbol' => $proposal['variable_symbol'], 'message_prefix' => $proposal['message_contains'],
                'tx_count' => count($rows), 'first_seen' => (string) $first['posted_at'], 'last_seen' => (string) $last['posted_at'],
                'amount_min' => min($amounts), 'amount_max' => max($amounts),
                'amount_total' => round(array_sum($amounts), 2),
                'posted_count' => $posting['posted'] ?? null,
                'agreeing_count' => $posting['agreeing'] ?? null,
                'confidence' => isset($posting['posted']) && $posting['posted'] > 0
                    ? round($posting['agreeing'] / $posting['posted'], 4) : null,
                'paired_count' => count(array_filter($rows, static fn (array $r): bool =>
                    in_array((string) ($r['match_status'] ?? ''), self::PAIRED_STATUSES, true))),
                'open_recent_count' => $openRecent,
                'recent_samples' => array_map(static fn (array $r): array => [
                    'id' => (int) $r['id'],
                    'posted_at' => substr((string) $r['posted_at'], 0, 10),
                    'amount' => (float) $r['amount'],
                    'variable_symbol' => trim((string) ($r['variable_symbol'] ?? '')) ?: null,
                    'description' => $r['description'] !== null ? mb_substr((string) $r['description'], 0, 140) : null,
                ], array_reverse(array_slice($rows, -3))),
                'template_key' => ($proposal['counterparty_bank'] === '0710' ? 'remit.social.own' : null),
                'flow' => $flow,
                'proposal' => $proposal,
                'sample' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'posted_at' => (string) $r['posted_at'], 'amount' => (float) $r['amount'], 'description' => $r['description']], array_slice($rows, 0, 5)),
            ];
        }
        usort($result, static fn (array $a, array $b): int => $b['tx_count'] <=> $a['tx_count'] ?: strcmp($a['key'], $b['key']));
        return [
            'analyzed_tx' => count($transactions),
            'coverage_pct' => $transactions === [] ? 0.0 : round($covered / count($transactions) * 100, 1),
            'clusters' => $result,
            'skipped' => $skipped,
            'locked' => ['tx_count' => count(array_filter($transactions, static fn (array $r): bool =>
                $r['historical_entry'] === null && !(bool) $r['suggestion_exists'] && (bool) $r['period_locked'])), 'periods' => array_keys($lockedPeriods)],
        ];
    }

    /** @param list<array<string,mixed>> $payloads @return array<string,mixed> */
    public function apply(int $supplierId, int $userId, array $payloads, bool $backfill, bool $throwOnError = false): array
    {
        $created = 0; $existing = 0; $backfilled = 0; $locked = 0; $skipped = [];
        foreach ($payloads as $payload) {
            try {
                $data = $this->validate($supplierId, $payload);
                $ownTransfer = (bool) ($payload['own_transfer'] ?? false);
                $txIds = array_values(array_unique(array_filter(array_map('intval', (array) ($payload['tx_ids'] ?? [])), static fn (int $id): bool => $id > 0)));
                if (!$ownTransfer) {
                    if ($this->hasEquivalentActive($supplierId, $data)) {
                        $existing++;
                    } else {
                        $this->rules->insert($supplierId, $data, $userId);
                        $created++;
                    }
                }
                if ($backfill) {
                    foreach (array_slice($txIds, 0, 200) as $txId) {
                        $tx = $this->transaction($supplierId, $txId);
                        if ($tx === null) continue;
                        $period = $this->periods->findForDate($supplierId, (string) $tx['posted_at']);
                        if ($period !== null && $period['status'] !== 'open') { $locked++; continue; }
                        $result = $ownTransfer
                            ? $this->posting->handleTransaction($txId, $userId, true, $supplierId)
                            : $this->posting->applyRules($supplierId, $txId, $userId, true);
                        if (($result['action'] ?? null) === 'suggested' && ($result['created'] ?? true)) $backfilled++;
                    }
                }
            } catch (\Throwable $e) {
                if (TransactionFailure::rollbackIfAborted($this->db->pdo(), $e)) {
                    throw $e;
                }
                if ($throwOnError) {
                    throw $e;
                }
                $skipped[] = ['name' => (string) ($payload['name'] ?? ''), 'code' => $e->getMessage()];
            }
        }
        return ['created' => $created, 'existing' => $existing, 'skipped' => $skipped, 'backfilled' => $backfilled, 'locked_skipped' => $locked];
    }

    /** @param array<string,mixed> $proposal */
    public function hasEquivalentActive(int $supplierId, array $proposal): bool
    {
        $direction = trim((string) ($proposal['direction'] ?? ''));
        if (!in_array($direction, ['incoming', 'outgoing'], true)) {
            return false;
        }
        foreach ($this->rules->findActive($supplierId, $direction) as $existing) {
            if (AccountingRuleEquivalence::bank($existing, $proposal)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,mixed> $tx */
    private function clusterKey(array $tx): ?string
    {
        $direction = (float) $tx['amount'] >= 0 ? 'in' : 'out';
        $account = AccountNumberNormalizer::canonical((string) ($tx['counterparty_account'] ?? ''));
        $bank = AccountNumberNormalizer::canonicalBankCode((string) ($tx['counterparty_bank'] ?? ''));
        if ($account !== null) return $direction . ':account:' . $account . ':' . ($bank ?? '');
        $vs = VariableSymbolNormalizer::digits((string) ($tx['variable_symbol'] ?? ''));
        if ($vs !== '' && strlen($vs) <= self::VS_MAX_LENGTH) return $direction . ':vs:' . $vs;
        $message = mb_substr(BankMessageNormalizer::normalize((string) ($tx['description'] ?? '')), 0, 40);
        return mb_strlen($message) >= 4 ? $direction . ':message:' . $message : null;
    }

    /**
     * Převažující zaúčtování shluku. Shoda se počítá ze všech zaúčtovaných pohybů,
     * takže pravidlo z jednoho zaúčtovaného pohybu má jistotu 1/1, ale u shluku, kde
     * se účtovalo pokaždé jinak, nevznikne.
     *
     * @param list<array<string,mixed>> $rows
     * @return array{debit:string,credit:string,agreeing:int,posted:int}|null
     */
    private static function consistentHistoricalPosting(array $rows): ?array
    {
        $pairs = [];
        $posted = 0;
        foreach ($rows as $row) {
            if (($row['historical_entry'] ?? null) === null) continue;
            // Vícořádkový zápis (úhrada s poplatkem, splátka jistina + úrok) se počítá
            // do jmenovatele jako nesouhlas: jednoduché pravidlo MD/D ho nezopakuje.
            $posted++;
            $debit = trim((string) ($row['historical_debit_code'] ?? ''));
            $credit = trim((string) ($row['historical_credit_code'] ?? ''));
            if ($debit !== '' && $credit !== '') {
                $pairs[$debit . '/' . $credit] = ($pairs[$debit . '/' . $credit] ?? 0) + 1;
            }
        }
        if ($pairs === [] || $posted < self::MIN_POSTED_TX) return null;
        uksort($pairs, static fn (string $a, string $b): int => [$pairs[$b], $a] <=> [$pairs[$a], $b]);
        $pair = (string) array_key_first($pairs);
        if ($pairs[$pair] / $posted < self::MIN_POSTING_SHARE) return null;
        [$debit, $credit] = explode('/', $pair, 2);
        return ['debit' => $debit, 'credit' => $credit, 'agreeing' => $pairs[$pair], 'posted' => $posted];
    }

    /**
     * Bankovní strana návrhu jako čisté „221": {@see \MyInvoice\Service\Accounting\Bank\BankAnalyticResolver}
     * pak při použití doplní analytiku podle výpisu. Pravidlo naučené na jednom vlastním
     * účtu by jinak pohyb z jiného účtu poslalo na cizí analytiku banky.
     *
     * @param array{debit:string,credit:string,agreeing:int,posted:int}|array{debit:string,credit:string} $posting
     * @return array<string,mixed>
     */
    private static function plainBankSide(array $posting, bool $incoming): array
    {
        $side = $incoming ? 'debit' : 'credit';
        if (str_starts_with(preg_replace('/[^0-9]/', '', (string) $posting[$side]) ?? '', self::BANK_SYNTHETIC)) {
            $posting[$side] = self::BANK_SYNTHETIC;
        }
        return $posting;
    }

    /** Název pravidla: jméno protistrany, jinak původní (ne normalizovaná) zpráva. */
    private static function ruleName(array $tx, string $key): string
    {
        foreach ([$tx['counterparty_name'] ?? null, $tx['description'] ?? null] as $candidate) {
            $text = trim((string) preg_replace('/\s+/u', ' ', (string) $candidate));
            if ($text !== '') {
                return mb_strlen($text) > self::NAME_MAX_LENGTH
                    ? rtrim(mb_substr($text, 0, self::NAME_MAX_LENGTH - 1)) . '…'
                    : $text;
            }
        }
        return $key;
    }

    private static function saldoSqlList(): string
    {
        return implode(',', array_map(static fn (string $prefix): string => "'" . $prefix . "'", SaldoAccounts::PREFIXES));
    }

    /**
     * Proč by pravidlo práci neušetřilo (null = ušetří). Shluk podle VS je typicky
     * jedna faktura placená po částech: pravidlo by se už nikdy nepoužilo.
     *
     * @param list<array<string,mixed>> $rows seřazené podle data
     */
    private static function notWorthwhileReason(string $key, array $rows, int $openRecent, string $recentFrom): ?string
    {
        if (count($rows) < self::MIN_WORTHWHILE_TX) return 'rare';
        if (substr((string) $rows[array_key_last($rows)]['posted_at'], 0, 10) < $recentFrom) return 'stale';
        if ($openRecent === 0) return 'no_open';
        if (str_contains($key, ':vs:')) {
            $months = array_unique(array_map(static fn (array $r): string => substr((string) $r['posted_at'], 0, 7), $rows));
            if (count($months) < self::MIN_VS_MONTHS) return 'vs_months';
        }
        return null;
    }

    /** @param array<string,mixed> $tx @return array{debit:string,credit:string}|null */
    private function historicalPostingByCounterparty(int $supplierId, array $tx): ?array
    {
        $account = AccountNumberNormalizer::canonical((string) ($tx['counterparty_account'] ?? ''));
        if ($account === null) return null;
        $stmt = $this->db->pdo()->prepare(
            "SELECT MAX(CASE WHEN jel.side='debit' THEN coa.account_code END) debit_code,
                    MAX(CASE WHEN jel.side='credit' THEN coa.account_code END) credit_code,
                    COUNT(DISTINCT jel.id) line_count
               FROM bank_transactions bt JOIN journal_entries je ON je.supplier_id=? AND je.source_type='bank' AND je.source_id=bt.id
               JOIN journal_entry_lines jel ON jel.entry_id=je.id JOIN chart_of_accounts coa ON coa.id=jel.account_id
              WHERE REGEXP_REPLACE(bt.counterparty_account,'[^0-9]','') LIKE ? GROUP BY je.id HAVING line_count=2"
        );
        $stmt->execute([$supplierId, '%' . $account]);
        $pairs = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pairs[(string) $row['debit_code'] . '/' . (string) $row['credit_code']] = true;
        }
        if (count($pairs) !== 1) return null;
        [$debit, $credit] = explode('/', array_key_first($pairs), 2);
        return ['debit' => $debit, 'credit' => $credit];
    }

    /** @return array{label:?string,account_number:?string,bank_code:?string,own:bool} */
    private function accountEndpoint(int $supplierId, string $accountNumber, ?string $bankCode, ?string $fallbackLabel = null): array
    {
        $accountNumber = trim($accountNumber);
        $bankCode = AccountNumberNormalizer::canonicalBankCode($bankCode, $accountNumber);
        $own = $accountNumber !== '' ? $this->bankAccounts->matchCounterparty($supplierId, $accountNumber, $bankCode) : null;
        if ($own !== null) {
            return [
                'label' => trim((string) ($own['label'] ?? '')) ?: null,
                'account_number' => trim((string) ($own['account_number'] ?? $accountNumber)) ?: null,
                'bank_code' => trim((string) ($own['bank_code'] ?? $bankCode)) ?: null,
                'own' => true,
            ];
        }

        $currency = null;
        if ($accountNumber !== '') {
            $stmt = $this->db->pdo()->prepare(
                'SELECT label,account_number,bank_code,iban FROM currencies
                  WHERE supplier_id=? AND (account_number IS NOT NULL OR iban IS NOT NULL)'
            );
            $stmt->execute([$supplierId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $candidate) {
                if (AccountNumberNormalizer::matchesAny($accountNumber, $candidate['account_number'], $candidate['iban'])
                    && ($bankCode === null || $candidate['bank_code'] === null
                        || $bankCode === AccountNumberNormalizer::canonicalBankCode((string) $candidate['bank_code']))) {
                    $currency = $candidate;
                    break;
                }
            }
        }
        return [
            'label' => $currency !== null ? (trim((string) $currency['label']) ?: null) : (trim((string) $fallbackLabel) ?: null),
            'account_number' => $currency !== null
                ? (trim((string) ($currency['account_number'] ?: $currency['iban'])) ?: null)
                : ($accountNumber !== '' ? $accountNumber : null),
            'bank_code' => $currency !== null
                ? (trim((string) ($currency['bank_code'] ?? $bankCode)) ?: null)
                : $bankCode,
            'own' => $currency !== null,
        ];
    }

    /**
     * Ověří a normalizuje návrh pravidla; chyba je kód výjimky (`saldo_forbidden`,
     * `rule_criteria_missing`, `account_not_found`).
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function validate(int $supplierId, array $payload): array
    {
        $name = trim((string) ($payload['name'] ?? ''));
        $direction = (string) ($payload['direction'] ?? '');
        $debit = trim((string) ($payload['debit_account_code'] ?? ''));
        $credit = trim((string) ($payload['credit_account_code'] ?? ''));
        if ($name === '' || !in_array($direction, ['incoming', 'outgoing'], true)) throw new \InvalidArgumentException('rule_criteria_missing');
        if ($debit === '' || $credit === '') throw new \InvalidArgumentException('account_not_found');
        if (SaldoAccounts::isSaldo($debit) || SaldoAccounts::isSaldo($credit)) throw new \InvalidArgumentException('saldo_forbidden');
        $criteria = ['counterparty_account', 'counterparty_bank', 'variable_symbol', 'message_contains'];
        if (!array_filter($criteria, static fn (string $key): bool => trim((string) ($payload[$key] ?? '')) !== '')) throw new \InvalidArgumentException('rule_criteria_missing');
        $check = $this->db->pdo()->prepare('SELECT COUNT(*) FROM chart_of_accounts WHERE supplier_id=? AND account_code IN (?,?) AND is_active=1');
        $check->execute([$supplierId, $debit, $credit]);
        if ((int) $check->fetchColumn() !== 2) throw new \InvalidArgumentException('account_not_found');
        $rule = [
            'name' => mb_substr($name, 0, 120), 'direction' => $direction,
            'counterparty_account' => trim((string) ($payload['counterparty_account'] ?? '')) ?: null,
            'counterparty_bank' => trim((string) ($payload['counterparty_bank'] ?? '')) ?: null,
            'variable_symbol' => trim((string) ($payload['variable_symbol'] ?? '')) ?: null,
            'message_contains' => ($m = BankMessageNormalizer::normalize((string) ($payload['message_contains'] ?? ''))) !== '' ? $m : null,
            'amount_min' => isset($payload['amount_min']) ? abs((float) $payload['amount_min']) : null,
            'amount_max' => isset($payload['amount_max']) ? abs((float) $payload['amount_max']) : null,
            'debit_account_code' => $debit, 'credit_account_code' => $credit,
            'description' => trim((string) ($payload['description'] ?? '')) ?: null,
            'mode' => 'suggest', 'is_active' => true, 'priority' => 100,
            'operation_type' => (bool) ($payload['own_transfer'] ?? false)
                ? OperationType::BANK_TRANSFER_OWN : OperationType::BANK_RULE_CUSTOM,
            'applies_currency' => 'CZK',
        ];
        BankPostingRuleValidator::assertTextLimits($rule);
        return $rule;
    }

    /** @return array<string,mixed>|null */
    private function transaction(int $supplierId, int $txId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT bt.*,bs.account_number recipient_account,bs.bank_code recipient_bank
              FROM bank_transactions bt JOIN bank_statements bs ON bs.id=bt.statement_id
              WHERE bt.id=? AND bs.supplier_id=?
                AND NOT EXISTS(SELECT 1 FROM journal_entries je WHERE je.supplier_id=? AND je.source_type='bank' AND je.source_id=bt.id)"
        );
        $stmt->execute([$txId, $supplierId, $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row && $this->statementBelongsToSupplier($supplierId, $row) ? $row : null;
    }
}
