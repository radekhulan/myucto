<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank;

use MyInvoice\Service\Accounting\Bank\BankPostingService;
use MyInvoice\Service\Accounting\PostingException;
use PDO;

/**
 * Sjednotí datum pohybu z API banky s datem zaúčtování podle výpisu.
 *
 * CREDITAS u vlastních operací (úroky) posílá přes API datum valuty: úrok za prosinec
 * přijde s datem 1. 1., výpis GPC i PDF ho ale vedou k 31. 12. Výpis má přednost. Pohyb
 * z API proto dostane jeho datum i se zápisem v deníku a výpis ho nezaloží podruhé.
 *
 * Posouvá se jen vlastní operace banky bez protistrany, nejvýš o {@see MAX_SHIFT_DAYS} dní
 * zpět a jen při jednoznačném protějšku. Běžné platby se nikdy neposouvají: stejná částka
 * ve dvou dnech po sobě (předplatné, reklama) jsou dva různé pohyby.
 */
final class BookingDateAligner
{
    public const MAX_SHIFT_DAYS = 5;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?BankPostingService $posting = null,
    ) {}

    /**
     * @param list<array<string,mixed>> $transactions pohyby nového zdroje
     * @return array{matches:array<int,int>, moved:list<array{id:int,from:string,to:string,amount:float,currency:string}>,
     *               held:array<int,array{id:int,from:string,to:string,amount:float,currency:string,reason:string}>}
     *         `matches` = index pohybu => evidovaný pohyb; `held` = datum opravit nešlo
     */
    public function align(array $transactions, int $supplierId, string $account, string $bank, string $currency, string $source, ?int $userId = null): array
    {
        $result = ['matches' => [], 'moved' => [], 'held' => []];
        $key = AuthoritativeTransactionReconciler::account($account, $bank);
        if ($transactions === [] || $supplierId <= 0 || $key === null || $currency === '') {
            return $result;
        }
        $stored = $this->stored($supplierId, $key, $currency, array_column($transactions, 'posted_at'));
        if ($stored === []) {
            return $result;
        }
        $pairs = $source === 'bank_api' ? $this->byReference($transactions, $stored) : $this->byAmount($transactions, $stored);
        $details = new StatementDetailFill($this->pdo);
        foreach ($pairs as $index => $row) {
            $id = (int) $row['id'];
            $from = (string) $row['posted_at'];
            $to = (string) $transactions[$index]['posted_at'];
            $result['matches'][$index] = $id;
            // Popis dřív než datum: přesouvaný zápis v deníku si z něj skládá svůj popis.
            $details->fill($id, $transactions[$index]);
            // API po opravě podle výpisu dál posílá původní, pozdější datum.
            if ($to >= $from) {
                continue;
            }
            $change = ['id' => $id, 'from' => $from, 'to' => $to, 'amount' => (float) $row['amount'], 'currency' => $currency];
            $reason = $this->move($row, $supplierId, $to, $userId);
            if ($reason === null) {
                (new BankApiMonthlyStatements($this->pdo))->moveTransaction($id, $supplierId, $account, $bank, $currency, $to, $userId);
                $result['moved'][] = $change;
            } else {
                $result['held'][$index] = $change + ['reason' => $reason];
            }
        }

        return $result;
    }

    /** @param list<string> $dates */
    private function stored(int $supplierId, string $key, string $currency, array $dates): array
    {
        $query = $this->pdo->prepare(
            "SELECT bt.id, bt.posted_at, bt.amount, bt.bank_ref, bt.match_status, bt.statement_id,
                    bs.account_number AS own_account, bs.bank_code AS own_bank
               FROM bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE bs.supplier_id = ? AND bs.source = 'bank_api'
                AND COALESCE(NULLIF(bt.currency, ''), bs.currency) = ? AND bt.posted_at BETWEEN ? AND ?
              ORDER BY bt.id"
        );
        $shift = static fn (string $date, string $days): string => (new \DateTimeImmutable($date))->modify($days . ' days')->format('Y-m-d');
        $query->execute([$supplierId, $currency, $shift(min($dates), '-' . self::MAX_SHIFT_DAYS), $shift(max($dates), '+' . self::MAX_SHIFT_DAYS)]);

        return array_values(array_filter($query->fetchAll(PDO::FETCH_ASSOC), static fn (array $row): bool =>
            AuthoritativeTransactionReconciler::account((string) $row['own_account'], (string) $row['own_bank']) === $key));
    }

    /** Tentýž pohyb z dalšího stažení: vlastní operace banky se stejnou referencí a částkou. */
    private function byReference(array $transactions, array $stored): array
    {
        $pairs = [];
        foreach ($transactions as $index => $tx) {
            $reference = trim((string) ($tx['bank_ref'] ?? ''));
            if ($reference === '' || !self::isBankOperation($tx['metadata'] ?? null)) {
                continue;
            }
            $same = array_values(array_filter($stored, static fn (array $row): bool =>
                (string) $row['bank_ref'] === $reference && self::cents($row) === self::cents($tx)));
            if (count($same) === 1) {
                $pairs[$index] = $same[0];
            }
        }

        return $pairs;
    }

    /** Pohyb výpisu bez protějšku ve svém dni proti vlastní operaci banky o pár dní později. */
    private function byAmount(array $transactions, array $stored): array
    {
        $byDay = [];
        foreach ($stored as $row) {
            $byDay[$row['posted_at'] . ':' . self::cents($row)][] = $row;
        }
        $free = [];
        foreach ($transactions as $index => $tx) {
            $day = $tx['posted_at'] . ':' . self::cents($tx);
            if (($byDay[$day] ?? []) !== []) {
                array_shift($byDay[$day]);
            } else {
                $free[$index] = $tx;
            }
        }
        $left = $byDay === [] ? [] : array_merge(...array_values($byDay));
        $candidates = [];
        $used = [];
        foreach ($free as $index => $tx) {
            $limit = (new \DateTimeImmutable((string) $tx['posted_at']))->modify('+' . self::MAX_SHIFT_DAYS . ' days')->format('Y-m-d');
            foreach ($left as $row) {
                if (self::cents($row) === self::cents($tx) && $row['posted_at'] > $tx['posted_at'] && $row['posted_at'] <= $limit
                    && $this->isStoredBankOperation($row)) {
                    $candidates[$index][] = $row;
                    $used[(int) $row['id']] = ($used[(int) $row['id']] ?? 0) + 1;
                }
            }
        }
        $pairs = [];
        foreach ($candidates as $index => $rows) {
            if (count($rows) === 1 && $used[(int) $rows[0]['id']] === 1) {
                $pairs[$index] = $rows[0];
            }
        }

        return $pairs;
    }

    /** @return ?string null = datum opravené, jinak důvod, proč zůstalo */
    private function move(array $row, int $supplierId, string $date, ?int $userId): ?string
    {
        if (!in_array((string) $row['match_status'], ['unmatched', 'ignored'], true)) {
            return 'Pohyb je spárovaný s dokladem.';
        }
        $this->pdo->exec('SAVEPOINT bank_booking_date');
        try {
            $this->pdo->prepare('UPDATE bank_transactions SET posted_at = ? WHERE id = ?')->execute([$date, $row['id']]);
            $this->posting?->moveEntryToBookingDate($supplierId, (int) $row['id'], $date, $userId);
            $this->pdo->exec('RELEASE SAVEPOINT bank_booking_date');

            return null;
        } catch (PostingException $e) {
            $this->pdo->exec('ROLLBACK TO SAVEPOINT bank_booking_date');
            $this->pdo->exec('RELEASE SAVEPOINT bank_booking_date');

            return $e->getMessage();
        }
    }

    /** Povahu pohybu nese jen uložená odpověď banky, v evidenci pohybů ji nemáme. */
    private function isStoredBankOperation(array $row): bool
    {
        $query = $this->pdo->prepare('SELECT file_content FROM bank_statements WHERE id = ?');
        $query->execute([$row['statement_id']]);
        $raw = json_decode((string) $query->fetchColumn(), true);
        if (!is_array($raw) || ($raw['provider'] ?? null) !== 'creditas') {
            return false;
        }
        foreach (is_array($raw['transactions'] ?? null) ? $raw['transactions'] : [] as $transaction) {
            if (is_array($transaction) && (string) ($transaction['transactionId'] ?? '') === (string) $row['bank_ref']) {
                return self::isBankOperation($transaction);
            }
        }

        return false;
    }

    private static function isBankOperation(mixed $transaction): bool
    {
        return is_array($transaction) && ($transaction['category'] ?? null) === 'OTHER';
    }

    private static function cents(array $tx): int
    {
        return (int) round((float) $tx['amount'] * 100);
    }
}
