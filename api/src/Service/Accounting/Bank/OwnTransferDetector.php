<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Bank;

use DateTimeImmutable;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\SupplierBankAccountRepository;
use MyInvoice\Service\Bank\AccountNumberNormalizer;
use MyInvoice\Service\Currency\CnbExchangeRateClient;
use MyInvoice\Support\CompanyIdNormalizer;
use PDO;

final class OwnTransferDetector
{
    /** Okno hledání druhé nohy, stejné jako párování v {@see TransferPairService}. */
    public const MIRROR_WINDOW_DAYS = 7;

    /**
     * Nejvyšší relativní odchylka korunových protihodnot dvou nohou převodu mezi měnami.
     * Banka konvertuje svým kurzem, ne kurzem ČNB; rozpětí bankovních kurzů bývá do 3 %.
     */
    public const FX_TOLERANCE = 0.05;

    /** Nejkratší klíč názvu protistrany, který smí sedět jako zkrácený začátek názvu firmy. */
    private const MIN_NAME_PREFIX = 8;

    public function __construct(
        private readonly SupplierBankAccountRepository $accounts,
        private readonly Connection $db,
        private readonly CnbExchangeRateClient $cnb,
    ) {}

    /**
     * Pohyb mezi vlastními účty firmy.
     *
     * Jistotu dává protiúčet evidovaný v registru vlastních účtů. Banka ale u některých
     * odchozích převodů (typicky konverze z korunového na cizoměnový účet) protiúčet
     * neuvede, jen název příjemce. Takový pohyb se uzná jen tehdy, když jeho název
     * protistrany je název firmy A na jiném vlastním účtu leží právě jedna druhá noha,
     * jejíž protiúčet je účet tohoto výpisu ({@see detectByMirror()}).
     *
     * @return array{account:array<string,mixed>,direction:'out'|'in',cross_currency:bool,inferred?:bool,mirror_tx_id?:int}|null
     */
    public function detect(int $supplierId, array $tx): ?array
    {
        if (abs((float) ($tx['amount'] ?? 0)) < 0.005) {
            return null;
        }
        if (trim((string) ($tx['counterparty_account'] ?? '')) === '') {
            return $this->detectByMirror($supplierId, $tx);
        }
        return $this->detectByAccount($supplierId, $tx);
    }

    /** @return array{account:array<string,mixed>,direction:'out'|'in',cross_currency:bool}|null */
    private function detectByAccount(int $supplierId, array $tx): ?array
    {
        $counterparty = trim((string) ($tx['counterparty_account'] ?? ''));
        $amount = (float) ($tx['amount'] ?? 0);
        if ($counterparty === '' || abs($amount) < 0.005) {
            return null;
        }
        $counterpartyCanonical = AccountNumberNormalizer::canonical($counterparty);
        if ($counterpartyCanonical === null) {
            return null;
        }
        $account = $this->accounts->matchCounterparty(
            $supplierId,
            $counterparty,
            isset($tx['counterparty_bank']) ? (string) $tx['counterparty_bank'] : null,
        );
        if ($account === null) {
            return null;
        }
        $recipientCanonical = AccountNumberNormalizer::canonical((string) ($tx['recipient_account'] ?? ''));
        if ($recipientCanonical !== null && $recipientCanonical === $counterpartyCanonical) {
            $recipientBank = AccountNumberNormalizer::canonicalBankCode(
                isset($tx['recipient_bank']) ? (string) $tx['recipient_bank'] : null,
                (string) ($tx['recipient_account'] ?? ''),
            );
            $counterpartyBank = AccountNumberNormalizer::canonicalBankCode(
                isset($tx['counterparty_bank']) ? (string) $tx['counterparty_bank'] : null,
                $counterparty,
            );
            if ($recipientBank === null || $counterpartyBank === null || $recipientBank === $counterpartyBank) {
                return null;
            }
        }
        $txCurrency = strtoupper((string) ($tx['currency'] ?? $tx['statement_currency'] ?? 'CZK'));
        $accountCurrency = strtoupper((string) ($account['currency'] ?? ''));
        return [
            'account' => $account,
            'direction' => $amount < 0 ? 'out' : 'in',
            'cross_currency' => $accountCurrency === '' || $txCurrency === '' || $accountCurrency !== $txCurrency,
        ];
    }

    /**
     * Noha bez protiúčtu: protistrana se jmenuje jako firma a na jiném vlastním účtu
     * v okně {@see MIRROR_WINDOW_DAYS} leží právě jeden volný protipohyb, který
     * {@see detectByAccount()} uzná jako převod z účtu tohoto výpisu a jehož částka
     * odpovídá ({@see amountsCompatible()}). Víc kandidátů = žádná detekce.
     *
     * @return array{account:array<string,mixed>,direction:'out'|'in',cross_currency:bool,inferred:bool,mirror_tx_id:int}|null
     */
    private function detectByMirror(int $supplierId, array $tx): ?array
    {
        $txId = (int) ($tx['id'] ?? 0);
        $postedAt = (string) ($tx['posted_at'] ?? '');
        $recipient = trim((string) ($tx['recipient_account'] ?? ''));
        if ($txId <= 0 || $postedAt === '' || $recipient === ''
            || !$this->isOwnName($supplierId, (string) ($tx['counterparty_name'] ?? ''))) {
            return null;
        }
        $amount = (float) $tx['amount'];
        $window = self::MIRROR_WINDOW_DAYS;
        $stmt = $this->db->pdo()->prepare(
            'SELECT bt.*, bs.account_number AS recipient_account, bs.bank_code AS recipient_bank,
                    bs.currency AS statement_currency, bs.supplier_id AS statement_supplier_id
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE bt.match_status = "unmatched"
                AND bt.posted_at BETWEEN DATE_SUB(?, INTERVAL ' . $window . ' DAY) AND DATE_ADD(?, INTERVAL ' . $window . ' DAY)
                AND bs.supplier_id = ? AND bt.id <> ? AND bt.source = "statement"
                AND bt.amount ' . ($amount < 0 ? '> 0' : '< 0') . '
                AND bt.counterparty_account IS NOT NULL AND bt.counterparty_account <> ""
              ORDER BY ABS(DATEDIFF(bt.posted_at, ?)), bt.id
              LIMIT 50'
        );
        $stmt->execute([$postedAt, $postedAt, $supplierId, $txId, $postedAt]);
        $matches = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!self::sameAccount(
                (string) $row['counterparty_account'], $row['counterparty_bank'] ?? null,
                $recipient, $tx['recipient_bank'] ?? null,
            ) || self::sameAccount(
                (string) ($row['recipient_account'] ?? ''), $row['recipient_bank'] ?? null,
                $recipient, $tx['recipient_bank'] ?? null,
            )) {
                continue;
            }
            if ($this->detectByAccount($supplierId, $row) === null || !$this->amountsCompatible($tx, $row)) {
                continue;
            }
            $matches[] = $row;
            if (count($matches) > 1) {
                return null;
            }
        }
        if ($matches === []) {
            return null;
        }
        $mirror = $matches[0];
        $account = $this->accounts->matchCounterparty(
            $supplierId,
            (string) $mirror['recipient_account'],
            isset($mirror['recipient_bank']) ? (string) $mirror['recipient_bank'] : null,
        ) ?? [
            'account_number' => (string) $mirror['recipient_account'],
            'bank_code' => $mirror['recipient_bank'] ?? null,
            'currency' => self::currency($mirror),
            'label' => null,
        ];
        return [
            'account' => $account,
            'direction' => $amount < 0 ? 'out' : 'in',
            'cross_currency' => self::currency($mirror) !== self::currency($tx),
            'inferred' => true,
            'mirror_tx_id' => (int) $mirror['id'],
        ];
    }

    /**
     * Odpovídají si částky dvou nohou převodu? Stejná měna = přesně opačná částka.
     * Různé měny = korunové protihodnoty podle kurzu ČNB ke dni každé nohy se liší
     * nejvýš o {@see FX_TOLERANCE}. Bez kurzu ČNB se nohy nespárují.
     *
     * @param array<string,mixed> $a
     * @param array<string,mixed> $b
     */
    public function amountsCompatible(array $a, array $b): bool
    {
        $amountA = (float) ($a['amount'] ?? 0);
        $amountB = (float) ($b['amount'] ?? 0);
        if (abs($amountA) < 0.005 || abs($amountB) < 0.005 || ($amountA < 0) === ($amountB < 0)) {
            return false;
        }
        $currencyA = self::currency($a);
        $currencyB = self::currency($b);
        if ($currencyA === $currencyB) {
            return abs(abs($amountA) - abs($amountB)) < 0.005;
        }
        $czkA = $this->czk(abs($amountA), $currencyA, (string) ($a['posted_at'] ?? ''));
        $czkB = $this->czk(abs($amountB), $currencyB, (string) ($b['posted_at'] ?? ''));
        if ($czkA === null || $czkB === null || $czkB < 0.005) {
            return false;
        }
        return abs($czkA / $czkB - 1) <= self::FX_TOLERANCE;
    }

    private function czk(float $amount, string $currency, string $date): ?float
    {
        if ($currency === 'CZK') {
            return $amount;
        }
        if ($date === '') {
            return null;
        }
        $rate = $this->cnb->getRate($currency, new DateTimeImmutable($date));
        if ($rate === null || (float) $rate['rate'] <= 0) {
            return null;
        }
        return $amount * (float) $rate['rate'];
    }

    /**
     * Název protistrany je název firmy (obchodní nebo zobrazovaný), bez ohledu na
     * diakritiku, velikost písmen a právní formu ({@see CompanyIdNormalizer::nameKey()}).
     * Banky název zkracují (GPC na 20 znaků), proto stačí i delší začátek názvu firmy.
     */
    public function isOwnName(int $supplierId, string $counterpartyName): bool
    {
        $key = CompanyIdNormalizer::nameKey($counterpartyName);
        if ($key === null) {
            return false;
        }
        $stmt = $this->db->pdo()->prepare('SELECT company_name, display_name FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return false;
        }
        foreach ([$row['company_name'] ?? null, $row['display_name'] ?? null] as $name) {
            $own = CompanyIdNormalizer::nameKey(is_string($name) ? $name : null);
            if ($own === null) {
                continue;
            }
            if ($key === $own) {
                return true;
            }
            if (strlen($key) >= self::MIN_NAME_PREFIX
                && (str_starts_with($own, $key) || str_starts_with($key, $own . ' '))) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,mixed> $tx */
    public static function currency(array $tx): string
    {
        return strtoupper((string) (($tx['currency'] ?? null) ?: (($tx['statement_currency'] ?? null) ?: 'CZK')));
    }

    private static function sameAccount(string $a, mixed $aBank, string $b, mixed $bBank): bool
    {
        $ac = AccountNumberNormalizer::canonical($a);
        $bc = AccountNumberNormalizer::canonical($b);
        if ($ac === null || $bc === null || $ac !== $bc) {
            return false;
        }
        $ab = AccountNumberNormalizer::canonicalBankCode(is_string($aBank) ? $aBank : null, $a);
        $bb = AccountNumberNormalizer::canonicalBankCode(is_string($bBank) ? $bBank : null, $b);
        return $ab === null || $bb === null || $ab === $bb;
    }
}
