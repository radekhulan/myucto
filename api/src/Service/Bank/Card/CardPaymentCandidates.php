<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\Card;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\BankStatementOwnershipResolver;
use MyInvoice\Service\Bank\BankNoticeLifecycle;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use PDO;

/**
 * Kandidáti pro párování pohybu kartou s přijatým dokladem.
 *
 * Silný kandidát = doklad se stejnou koncovkou karty. Slabý = doklad placený kartou
 * (`payment_method = card`), u kterého koncovka chybí nebo ji banka firmy nezná: platba
 * telefonem či hodinkami tiskne na účtenku číslo zařízení, ne číslo karty z výpisu.
 * Doklad s koncovkou JINÉ známé karty firmy není kandidát nikdy — to je pravidlo, které
 * brání spárovat dvě stejné částky dvěma kartami téhož dne křížem.
 *
 * Číslo zařízení se učí z potvrzených párování: koncovka, která u firmy dosud patřila
 * jen k pohybům jedné karty, platí jako její druhé číslo ({@see isAliasOf()}).
 *
 * Datum: účtenka vzniká v den nákupu, banka pohyb zaúčtuje typicky o 0–5 dní
 * později. Okno je proto nesouměrné (doklad až {@see DAYS_BEFORE_POSTING} dní před
 * zaúčtováním, nejvýš {@see DAYS_AFTER_POSTING} dny po něm).
 */
final class CardPaymentCandidates
{
    public const DAYS_BEFORE_POSTING = 7;
    public const DAYS_AFTER_POSTING = 2;
    /** Okno, ve kterém se hledají „konkurenční" pohyby téže částky. */
    public const COMPETING_DAY_WINDOW = 7;

    /** Od tolika potvrzených párování je koncovka z účtenky druhým číslem karty. */
    private const ALIAS_MIN_MATCHES = 2;

    /** @var array<int, array<string,true>> koncovky karet, které banka firmy zná */
    private array $knownCards = [];

    public function __construct(private readonly Connection $db) {}

    /**
     * Otevřené (neuhrazené) doklady firmy placené kartou s koncovkou $last4, nebo
     * placené kartou bez uvedené koncovky, v datovém okně kolem zaúčtování.
     *
     * @return list<array<string,mixed>>
     */
    public function openDocuments(int $supplierId, string $last4, string $postedAt): array
    {
        $settled = PurchaseSettledExpr::settled('pi');
        $stmt = $this->db->pdo()->prepare(
            "SELECT pi.id, pi.card_last4, pi.payment_method,
                    COALESCE(pi.amount_to_pay, pi.total_with_vat, 0) + COALESCE(pi.rounding, 0) AS amount_to_pay,
                    ({$settled}) AS settled_amount,
                    pi.exchange_rate, cur.code AS currency
               FROM purchase_invoices pi
          LEFT JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pi.supplier_id = ?
                AND (pi.status IN ('received','booked')
                     -- Účtenka, kterou import rovnou označil jako zaplacenou (uhrazeno kartou),
                     -- ale k níž ještě není žádná úhrada: pohyb její karty je právě ta úhrada.
                     OR (pi.status = 'paid' AND pi.card_last4 = ?
                         AND NOT EXISTS (SELECT 1 FROM payment_matches pm0
                                          WHERE pm0.supplier_id = pi.supplier_id AND pm0.purchase_invoice_id = pi.id)))
                AND pi.document_kind <> 'tax_document'
                AND pi.cash_register_id IS NULL
                AND (pi.card_last4 = ? OR pi.payment_method = 'card')
                AND DATEDIFF(?, COALESCE(pi.tax_date, pi.issue_date)) BETWEEN ? AND ?
              ORDER BY pi.id"
        );
        $stmt->execute([$supplierId, $last4, $last4, $postedAt, -self::DAYS_AFTER_POSTING, self::DAYS_BEFORE_POSTING]);
        return $this->withoutOtherCards($supplierId, $last4, $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * Otevřené doklady bez koncovky známé karty, které mohly být zaplacené kartou, i když to na
     * nich nestojí (AI import přečte „Google Pay" jako jiný způsob, e-shop nechá převod).
     * Kandidátem se stanou až shodou dodavatele s obchodníkem na pohybu
     * ({@see \MyInvoice\Service\Bank\StatementMatcher}). Hotovost, dobírka, zápočet
     * a inkaso kartou zaplacené nejsou.
     *
     * @return list<array<string,mixed>>
     */
    public function merchantDocuments(int $supplierId, string $last4, string $postedAt): array
    {
        $settled = PurchaseSettledExpr::settled('pi');
        $stmt = $this->db->pdo()->prepare(
            "SELECT pi.id, pi.card_last4, pi.payment_method,
                    COALESCE(pi.amount_to_pay, pi.total_with_vat, 0) + COALESCE(pi.rounding, 0) AS amount_to_pay,
                    ({$settled}) AS settled_amount,
                    pi.exchange_rate, cur.code AS currency, c.company_name AS vendor_name, pi.vendor_id
               FROM purchase_invoices pi
               JOIN clients c ON c.id = pi.vendor_id AND c.supplier_id = pi.supplier_id
          LEFT JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pi.supplier_id = ?
                AND pi.status IN ('received','booked')
                AND pi.document_kind <> 'tax_document'
                AND pi.cash_register_id IS NULL
                AND pi.payment_method IN ('card','other','bank_transfer')
                AND DATEDIFF(?, COALESCE(pi.tax_date, pi.issue_date)) BETWEEN ? AND ?
              ORDER BY pi.id"
        );
        $stmt->execute([$supplierId, $postedAt, -self::DAYS_AFTER_POSTING, self::DAYS_BEFORE_POSTING]);
        return $this->withoutOtherCards($supplierId, $last4, $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * Obchodník z pohybu kartou. Banky ho dávají buď do jména protistrany, nebo (Creditas)
     * do prvního řádku popisu, zatímco jménem protistrany je banka sama.
     *
     * @return list<string>
     */
    public static function merchantNames(?string $counterpartyName, ?string $description): array
    {
        $names = [];
        if (trim((string) $counterpartyName) !== '') {
            $names[] = trim((string) $counterpartyName);
        }
        $firstLine = trim((string) strtok((string) $description, "\r\n"));
        if ($firstLine !== '') {
            $names[] = $firstLine;
        }
        return $names;
    }

    /**
     * Počet JINÝCH dosud nespárovaných odchozích pohybů kartou téže firmy se stejnou
     * částkou v okně kolem data. $sameCard = true počítá pohyby téže karty (dvě stejné
     * platby), false pohyby jiných karet (kdo další si může doklad nárokovat).
     */
    public function competingTransactions(
        int $supplierId,
        int $transactionId,
        string $last4,
        float $absAmount,
        string $postedAt,
        bool $sameCard,
    ): int {
        $cardPredicate = $sameCard ? 'bt.card_last4 = ?' : 'bt.card_last4 <> ?';
        $stmt = $this->db->pdo()->prepare(
            "SELECT COUNT(*)
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE bt.id <> ?
                AND bt.match_status = 'unmatched'
                AND " . BankNoticeLifecycle::activeSql('bt') . "
                AND bt.amount < 0
                AND ABS(ABS(bt.amount) - ?) < 0.005
                AND bt.card_last4 IS NOT NULL
                AND {$cardPredicate}
                AND ABS(DATEDIFF(bt.posted_at, ?)) <= ?
                AND " . BankStatementOwnershipResolver::sql('bs')
        );
        $stmt->execute(array_merge(
            [$transactionId, $absAmount, $last4, $postedAt, self::COMPETING_DAY_WINDOW],
            BankStatementOwnershipResolver::params($supplierId),
        ));
        return (int) $stmt->fetchColumn();
    }

    /**
     * Doklad nese koncovku jiné známé karty firmy než pohyb → nesmí se spárovat žádnou
     * cestou. Koncovka, kterou banka firmy nezná, kartu nevylučuje (platba telefonem).
     */
    public function isOtherCard(int $supplierId, ?string $transactionLast4, mixed $documentLast4): bool
    {
        if (!self::differs($transactionLast4, $documentLast4)) {
            return false;
        }
        if ($this->isKnownCard($supplierId, (string) $documentLast4)) {
            return true;
        }
        $matches = $this->confirmedCards($supplierId, (string) $documentLast4);
        return array_sum($matches) >= self::ALIAS_MIN_MATCHES && !isset($matches[(string) $transactionLast4]);
    }

    /** Koncovka z účtenky je podle dřívějších párování druhým číslem karty z pohybu. */
    public function isAliasOf(int $supplierId, string $transactionLast4, mixed $documentLast4): bool
    {
        if (!self::differs($transactionLast4, $documentLast4)
            || $this->isKnownCard($supplierId, (string) $documentLast4)) {
            return false;
        }
        $matches = $this->confirmedCards($supplierId, (string) $documentLast4);
        return count($matches) === 1 && ($matches[$transactionLast4] ?? 0) >= self::ALIAS_MIN_MATCHES;
    }

    /** Doklad nese jiné číslo než pohyb a není to naučené druhé číslo téže karty. */
    public function hasUnknownNumber(int $supplierId, ?string $transactionLast4, mixed $documentLast4): bool
    {
        return self::differs($transactionLast4, $documentLast4)
            && !$this->isAliasOf($supplierId, (string) $transactionLast4, $documentLast4);
    }

    private static function differs(?string $transactionLast4, mixed $documentLast4): bool
    {
        return $transactionLast4 !== null
            && is_string($documentLast4)
            && $documentLast4 !== ''
            && $documentLast4 !== $transactionLast4;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function withoutOtherCards(int $supplierId, string $last4, array $rows): array
    {
        return array_values(array_filter(
            $rows,
            fn (array $row): bool => !$this->isOtherCard($supplierId, $last4, $row['card_last4'] ?? null),
        ));
    }

    /**
     * Karta firmy podle výpisů nebo ověřená karta z evidence. Kartu založenou z dokladu
     * (neověřenou) banka nezná, proto se nepočítá. Pamatuje se jen nalezená karta: další
     * výpis v téže dávce může přinést novou.
     */
    private function isKnownCard(int $supplierId, string $last4): bool
    {
        if (!isset($this->knownCards[$supplierId][$last4])) {
            $stmt = $this->db->pdo()->prepare(
                'SELECT 1 FROM payment_cards pc WHERE pc.supplier_id = ? AND pc.last4 = ? AND pc.is_verified = 1
                  UNION ALL
                 SELECT 1
                   FROM bank_transactions bt
                   JOIN bank_statements bs ON bs.id = bt.statement_id
                  WHERE bt.card_last4 = ? AND ' . BankStatementOwnershipResolver::sql('bs') . '
                  LIMIT 1'
            );
            $stmt->execute([$supplierId, $last4, $last4, ...BankStatementOwnershipResolver::params($supplierId)]);
            if ($stmt->fetchColumn() === false) {
                return false;
            }
            $this->knownCards[$supplierId][$last4] = true;
        }
        return true;
    }

    /**
     * Kolikrát se doklady s touto koncovkou spárovaly s pohyby jednotlivých karet.
     *
     * @return array<string,int> koncovka z výpisu => počet
     */
    private function confirmedCards(int $supplierId, string $documentLast4): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT bt.card_last4, COUNT(DISTINCT bt.id) AS n
               FROM purchase_invoices pi
               JOIN payment_matches pm ON pm.purchase_invoice_id = pi.id AND pm.supplier_id = pi.supplier_id
               JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id
              WHERE pi.supplier_id = ? AND pi.card_last4 = ? AND bt.card_last4 IS NOT NULL
              GROUP BY bt.card_last4'
        );
        $stmt->execute([$supplierId, $documentLast4]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[(string) $row['card_last4']] = (int) $row['n'];
        }
        return $out;
    }
}
