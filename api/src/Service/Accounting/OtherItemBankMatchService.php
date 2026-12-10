<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\OtherItemRepository;
use MyInvoice\Service\Accounting\Bank\BankPostingService;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Currency\PaymentExchangeRate;
use PDO;

/**
 * Párování bankovního pohybu s ostatní pohledávkou nebo závazkem z dialogu „Spárovat"
 * u pohybu. Protějšek výběru platby z detailu položky ({@see OtherItemService::paymentCandidates}).
 *
 * Korunový nezaúčtovaný pohyb zaúčtuje ručním zápisem
 * banka / účet pohledávky či závazku ({@see BankPostingService::postManual}) a úhradu
 * přiřadí přes {@see OtherItemService::allocate}, který hlídá přeplatek, měnu, směr
 * i zaúčtování proti správnému účtu. Eurový pohyb odúčtuje jistinu v korunové
 * účetní hodnotě a kurzový rozdíl vyrovná v témže zápisu.
 */
final class OtherItemBankMatchService
{
    private const AMOUNT_TOLERANCE = 0.01;
    private const RATE_TOLERANCE = 0.2;

    public function __construct(
        private readonly Connection $db,
        private readonly OtherItemService $items,
        private readonly BankPostingService $bankPosting,
        private readonly OtherItemRepository $repository,
        private readonly OtherItemPostingResolver $postingResolver,
        private readonly OtherItemForeignBalance $foreignBalance,
    ) {}

    /**
     * Otevřené ostatní položky, které jde k pohybu přiřadit. Bez hledání nabídne shodu
     * VS, účtu protistrany, částky otevřené splátky nebo celého zbývajícího dluhu,
     * s hledáním položky podle čísla, VS, partnera či názvu bez ohledu na částku.
     * Pořadí a důvod shody určuje {@see OtherItemPaymentCandidateRanker}.
     *
     * Částka splátky se v předvýběru porovnává s celou splátkou; zbytek částečně
     * uhrazené splátky najde položku jen přes VS, účet nebo hledání.
     *
     * @return list<array{type:string,id:int,ref:?string,amount:float,currency:string,
     *   converted_amount:null,converted_currency:null,issue_date:string,due_date:?string,
     *   party:?string,paid:bool,currency_mismatch:bool,side:string,match_score:int,
     *   match_confidence:float,match_reasons:list<string>,installment:?array<string,mixed>,
     *   requires_payment_components?:bool}>
     */
    public function candidates(int $supplierId, int $txId, string $search = '', int $limit = 25): array
    {
        $tx = $this->freeTransaction($supplierId, $txId, false, includeEuro: true);
        if ($tx === null) return [];
        $euro = $tx['currency'] === 'EUR';
        $posted = $this->hasLiveEntry($supplierId, $txId);
        if ($euro && ($posted || $tx['used_amount'] > 0 || !$this->bankPosting->supportsEuroOtherItemStatement($supplierId, $tx))) return [];
        // Korunový pohyb, kterým banka zaplatila eurovou položku: jen celý a dosud nezaúčtovaný.
        $foreignFromCzk = !$euro && !$posted && $tx['used_amount'] <= 0 && $this->bankPosting->supportsCzkOtherItemForeignPayment($tx);
        $limit = max(1, min(50, $limit));
        $free = round(abs((float) $tx['amount']) - (float) $tx['used_amount'], 2);
        $account = OtherItemCounterpartyAccount::fromTransaction($tx['counterparty_account'], $tx['counterparty_bank']);
        $remaining = 'oi.amount - oi.settled_outside_amount - COALESCE(p.paid_amount, 0)';
        $params = [$supplierId, $supplierId, (float) $tx['amount'] > 0 ? 'receivable' : 'payable'];
        $openCzk = "{$remaining} > 0.005";
        $openEur = "(oi.status = 'posted' OR EXISTS (
                SELECT 1 FROM journal_settlement_allocations oa
                  JOIN journal_entries e ON e.id = oa.entry_id AND e.supplier_id = oa.supplier_id
                 WHERE oa.supplier_id = oi.supplier_id AND oa.doc_type = 'other_item' AND oa.doc_id = oi.id
                   AND oa.kind = 'origin' AND oa.released_on IS NULL AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
            )) AND (
                {$openCzk} OR (SELECT COALESCE(SUM(i.interest_amount + i.fee_amount), 0)
                    FROM other_item_installments i WHERE i.supplier_id = oi.supplier_id AND i.other_item_id = oi.id)
                > COALESCE(p.paid_components, 0)
            )";
        $open = match (true) {
            $euro => "oi.currency = 'EUR' AND {$openEur}",
            $foreignFromCzk => "(oi.currency = 'CZK' AND {$openCzk} OR oi.currency = 'EUR' AND {$openEur})",
            default => "oi.currency = 'CZK' AND {$openCzk}",
        };
        $where = '';
        if ($tx['locked_item_ids'] !== []) {
            // Po stornu přiřazení smí platba zpět jen k původním položkám (pravidlo allocate()).
            $where .= ' AND oi.id IN (' . implode(',', array_fill(0, count($tx['locked_item_ids']), '?')) . ')';
            array_push($params, ...$tx['locked_item_ids']);
        }
        $search = trim($search);
        if ($search !== '') {
            $term = '%' . addcslashes($search, '%_\\') . '%';
            $where .= ' AND (oi.document_no LIKE ? OR oi.variable_symbol LIKE ? OR oi.partner_name LIKE ? OR oi.title LIKE ?)';
            array_push($params, $term, $term, $term, $term);
        } else {
            $where .= " AND (ABS({$remaining} - ?) <= ? OR (oi.variable_symbol <> '' AND oi.variable_symbol = ?)
                OR EXISTS (SELECT 1 FROM other_item_installments i
                            WHERE i.supplier_id = oi.supplier_id AND i.other_item_id = oi.id AND ABS(i.amount - ?) <= ?)
                OR (? <> '' AND oi.counterparty_account = ?))";
            array_push($params, $free, self::AMOUNT_TOLERANCE, (string) ($tx['variable_symbol'] ?? ''),
                $free, self::AMOUNT_TOLERANCE, (string) ($account['account'] ?? ''), (string) ($account['account'] ?? ''));
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT oi.id, oi.document_no, oi.title, oi.partner_name, oi.issued_on, oi.due_on, oi.side,
                    oi.journal_entry_id, oi.account_code, oi.variable_symbol, oi.counterparty_account,
                    oi.counterparty_bank_code, oi.currency, oi.kind, {$remaining} AS remaining_amount
               FROM other_items oi
          LEFT JOIN (SELECT other_item_id, SUM(amount) paid_amount, SUM(interest_amount + fee_amount) paid_components FROM other_item_allocations
                      WHERE supplier_id = ? AND reversed_on IS NULL GROUP BY other_item_id) p
                 ON p.other_item_id = oi.id
              WHERE oi.supplier_id = ? AND oi.side = ? AND oi.status IN ('confirmed', 'posted')
                AND oi.deleted_at IS NULL
                AND {$open}{$where}
              ORDER BY ABS({$remaining} - ?) <= ? DESC, oi.due_on DESC, oi.id DESC
              LIMIT {$limit}"
        );
        // Shoda částky první — stejný VS mívá u jednoho partnera víc položek.
        array_push($params, $free, self::AMOUNT_TOLERANCE);
        $stmt->execute($params);
        $found = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            // Pohyb zaúčtovaný jinam by potvrzení odmítlo, stejně filtruje výběr z detailu položky.
            if ($posted && !$this->postedOnItemAccount($supplierId, $txId, $row)) continue;
            $found[] = $row;
        }
        $coverage = $this->repository->installmentCoverage($supplierId, array_map(
            static fn (array $row): int => (int) $row['id'], $found));
        $payment = [
            'amount' => $free, 'variable_symbol' => $tx['variable_symbol'],
            'counterparty_account' => $tx['counterparty_account'], 'counterparty_bank' => $tx['counterparty_bank'],
            'payment_on' => $tx['posted_at'],
        ];
        $rows = [];
        foreach ($found as $row) {
            $installments = $coverage[(int) $row['id']] ?? [];
            // Rozdělené splátky: zbývá zaplatit i úrok a poplatek, nejen jistina (saldo).
            $row['remaining_amount'] = OtherItemService::payableOf($row, $installments);
            $crossCurrency = $row['currency'] !== $tx['currency'];
            // Korunovou částku pohybu s eurovým dluhem porovnat nejde; shodu nese VS a účet protistrany.
            $match = OtherItemPaymentCandidateRanker::evaluate($crossCurrency ? ['amount' => 0.0] + $payment : $payment, [
                'variable_symbol' => $row['variable_symbol'], 'counterparty_account' => $row['counterparty_account'],
                'counterparty_bank_code' => $row['counterparty_bank_code'],
                'remaining_amount' => (float) $row['remaining_amount'],
                'installments' => $installments,
            ]);
            // Předvýběr podle celé splátky propustí i už uhrazenou splátku; bez hledání nemá důvod.
            if ($search === '' && $match['score'] === 0) continue;
            $rows[] = [
                'type' => 'other_item',
                'id' => (int) $row['id'],
                'ref' => ($row['document_no'] ?? '') !== '' ? (string) $row['document_no'] : null,
                'amount' => round((float) $row['remaining_amount'], 2),
                'currency' => (string) $row['currency'],
                'converted_amount' => null,
                'converted_currency' => null,
                'issue_date' => (string) $row['issued_on'],
                'due_date' => $row['due_on'] !== null ? (string) $row['due_on'] : null,
                'party' => ($row['partner_name'] ?? '') !== '' ? (string) $row['partner_name'] : (string) $row['title'],
                'paid' => false,
                'currency_mismatch' => false,
                'side' => (string) $row['side'],
                'match_score' => $match['score'],
                'match_confidence' => $match['confidence'],
                'match_reasons' => $match['reasons'],
                'installment' => $match['installment'],
            ] + ($row['currency'] === 'EUR' ? [
                'requires_payment_components' => $row['kind'] === 'loan' && $installments === [],
                'allows_payment_components' => $installments === [],
                'requires_foreign_amount' => $crossCurrency,
            ] : []);
        }
        usort($rows, static fn (array $a, array $b): int => $b['match_score'] <=> $a['match_score']);
        return $rows;
    }

    /**
     * Přiřadí pohyb položce. Nezaúčtovaný pohyb nejdřív zaúčtuje proti účtu položky;
     * částka je volná část pohybu, nanejvýš zbývající dluh (víc nepřiřadí, přeplatek
     * odmítne allocate() i u kandidáta bez shody částky).
     *
     * Eurovou položku hradí celý nezaúčtovaný pohyb: eurový pohyb vlastního eurového účtu,
     * nebo korunový pohyb, kterým eura zaplatila banka. `$foreignAmount` je částka v EUR,
     * kterou pohyb na položku připadá (u korunového pohybu povinná, u eurového jen při
     * rozdělení pohybu); `$additionalItems` jsou další eurové položky téhož pohybu,
     * každá `{other_item_id, foreign_amount?, principal_amount?, interest_amount?, fee_amount?}`.
     *
     * @param array<string,mixed> $meta auditní údaje pro ruční zápis pohybu
     * @param bool $mayPost volající smí zapisovat do účetnictví (zaúčtování pohybu)
     */
    public function match(int $supplierId, int $txId, int $itemId, ?int $userId, array $meta, bool $mayPost,
        ?array $foreignComponents = null, mixed $foreignAmount = null, mixed $additionalItems = null): array
    {
        $pdo = $this->db->pdo();
        $parts = self::settlementParts($itemId, $foreignComponents, $foreignAmount, $additionalItems);
        return TransactionFailure::retrying($pdo,
            fn (): array => $this->matchOnce($pdo, $supplierId, $txId, $itemId, $userId, $meta, $mayPost, $parts));
    }

    /**
     * Úhrady položek z požadavku: první je položka z cesty, další položky téhož pohybu za ní.
     *
     * @return list<array{item_id:int,amount:?float,components:?array<string,mixed>}>
     */
    private static function settlementParts(int $itemId, ?array $components, mixed $amount, mixed $additional): array
    {
        $parts = [['item_id' => $itemId, 'amount' => self::foreignAmount($amount), 'components' => $components]];
        if ($additional === null || $additional === []) return $parts;
        if (!is_array($additional) || !array_is_list($additional) || count($additional) > 49) {
            throw new OtherItemException('invalid_foreign_items', 'Další položky úhrady zadejte jako seznam nejvýš 49 položek.', 422);
        }
        $seen = [$itemId => true];
        foreach ($additional as $row) {
            $id = is_array($row) ? filter_var($row['other_item_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
            if ($id === false || isset($seen[$id])) {
                throw new OtherItemException('invalid_foreign_items', 'Každá další položka úhrady musí být jiná existující položka.', 422);
            }
            $seen[$id] = true;
            $rowComponents = array_intersect_key($row, array_fill_keys(['principal_amount', 'interest_amount', 'fee_amount'], true));
            $parts[] = ['item_id' => $id, 'amount' => self::foreignAmount($row['foreign_amount'] ?? null),
                'components' => $rowComponents !== [] ? $rowComponents : null];
        }
        return $parts;
    }

    private static function foreignAmount(mixed $input): ?float
    {
        if ($input === null || $input === '') return null;
        $value = is_scalar($input) && !is_bool($input) ? filter_var($input, FILTER_VALIDATE_FLOAT) : false;
        if ($value === false || !is_finite($value) || $value <= 0 || round($value, 2) !== $value || $value > 999999999.99) {
            throw new OtherItemException('invalid_foreign_amount', 'Částku úhrady v EUR zadejte kladně na centy.', 422);
        }
        return $value;
    }

    /** @param list<array{item_id:int,amount:?float,components:?array<string,mixed>}> $parts */
    private function matchOnce(PDO $pdo, int $supplierId, int $txId, int $itemId, ?int $userId, array $meta, bool $mayPost, array $parts): array
    {
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) $pdo->beginTransaction();
        try {
            $currency = $pdo->prepare('SELECT currency FROM other_items WHERE supplier_id = ? AND id = ?');
            $currency->execute([$supplierId, $itemId]);
            $euroItem = $currency->fetchColumn() === 'EUR';
            if ($euroItem) (new DimensionPeriodGuard($this->db))->lockPeriods($supplierId);
            // Pořadí zámků položka, pohyb sdílí s allocate(); zbytek se čte až pod zámkem položky.
            // Víc položek jednoho pohybu se zamyká vzestupně podle ID.
            $ids = array_column($parts, 'item_id');
            $order = $ids;
            sort($order);
            $locked = [];
            foreach ($order as $id) $locked[$id] = $this->items->lockForAllocation($supplierId, $id);
            $item = $locked[$itemId];
            $tx = $this->freeTransaction($supplierId, $txId, true, includeEuro: $item['currency'] === 'EUR')
                ?? throw new OtherItemException('payment_unavailable',
                    'Platbu nelze přiřadit: je už spárovaná, vyčerpaná nebo má nepodporovanou měnu.', 409);
            $side = (float) $tx['amount'] > 0 ? 'receivable' : 'payable';
            foreach ($locked as $id => $row) {
                if ($tx['locked_item_ids'] !== [] && !in_array($id, $tx['locked_item_ids'], true)) {
                    throw new OtherItemException('payment_reallocation_conflict',
                        'Po stornu lze platbu znovu přiřadit jen k původní položce.', 409);
                }
                if ($row['side'] !== $side) {
                    throw new OtherItemException('payment_direction', $side === 'receivable'
                        ? 'Příchozí platbu lze přiřadit jen pohledávce.'
                        : 'Odchozí platbu lze přiřadit jen závazku.', 409);
                }
            }
            if ($euroItem && $item['currency'] === 'EUR') {
                $result = (new DimensionPeriodGuard($this->db))->transaction(fn (): array =>
                    $this->matchEuro($supplierId, $locked, $parts, $tx, $userId, $meta, $mayPost));
                if ($ownTx) $pdo->commit();
                return $result;
            }
            if ($parts[0]['components'] !== null || $parts[0]['amount'] !== null || count($parts) > 1) {
                throw new OtherItemException('foreign_payment_currency',
                    'Částku v EUR, složky úhrady a další položky lze zadat jen k položce v EUR.', 422);
            }
            // Rozdělené splátky: platí se jistina, úrok i poplatek, saldo snižuje jen jistina.
            $payable = OtherItemService::payableOf($item,
                $this->repository->installmentCoverage($supplierId, [$itemId])[$itemId] ?? []);
            $amount = round(min(abs((float) $tx['amount']) - (float) $tx['used_amount'], $payable), 2);
            if ($amount <= 0) {
                throw new OtherItemException('overpayment', 'Položka už nemá co uhradit.', 409);
            }
            $split = $this->items->splitPayment($supplierId, $item, $amount);
            $account = $this->items->settlementAccountCode($supplierId, $item);
            if ($account !== null && !$this->hasLiveEntry($supplierId, $txId)) {
                if (abs((float) $tx['amount']) - (float) $tx['used_amount'] - $amount > 0.005) {
                    // Zaúčtovat celý pohyb proti účtu položky by vytvořilo přeplatek na saldokontu.
                    throw new OtherItemException('payment_exceeds_item',
                        'Platba je vyšší než zbývající dluh. Zaúčtujte ji rozúčtováním a položce ji přiřaďte z jejího detailu.', 409);
                }
                if (!$mayPost) {
                    throw new OtherItemException('posting_forbidden',
                        'Platbu je potřeba zaúčtovat a k tomu chybí oprávnění k účetnictví.', 403);
                }
                $this->postPayment($supplierId, $txId, $itemId, $item, $account, $split, $meta, $userId);
            }
            // Položka ze zůstatku nemá vlastní zápis a allocate() její zaúčtování nekontroluje.
            $this->items->assertBankPaymentPosted($supplierId, $txId, $item, $split['principal']);
            $result = $this->items->allocate($supplierId, $itemId,
                ['bank_transaction_id' => $txId, 'amount' => $amount], $userId);
            if ($ownTx) $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Eurová úhrada jedné nebo více položek jedním pohybem. Každá položka: doložený zůstatek
     * k datu pohybu, rozdělení na jistinu, úrok a poplatek a jistina odúčtovaná v korunové
     * účetní hodnotě (poměrem k zůstatku, poslední úhrada celým zbytkem). Zápis pohybu je
     * jeden ({@see BankPostingService::postOtherItemEuro}), přiřazení má každá položka vlastní.
     *
     * @param array<int,array<string,mixed>> $items zamčené položky podle ID
     * @param list<array{item_id:int,amount:?float,components:?array<string,mixed>}> $parts
     * @param array<string,mixed> $tx
     * @param array<string,mixed> $meta
     */
    private function matchEuro(int $supplierId, array $items, array $parts, array $tx, ?int $userId, array $meta, bool $mayPost): array
    {
        $txId = (int) $tx['id'];
        $euroTx = $tx['currency'] === 'EUR';
        if ($euroTx ? !$this->bankPosting->supportsEuroOtherItemStatement($supplierId, $tx, true)
            : !$this->bankPosting->supportsCzkOtherItemForeignPayment($tx)) {
            throw new OtherItemException('foreign_payment_currency',
                'Eurovou položku lze uhradit pohybem v EUR z vlastního eurového účtu nebo korunovým pohybem z vlastního účtu.', 409);
        }
        if ($tx['used_amount'] > 0 || $this->hasLiveEntry($supplierId, $txId)) {
            throw new OtherItemException('foreign_payment_already_posted',
                'Eurovou úhradu lze spárovat jen jako dosud nepřiřazený nezaúčtovaný pohyb v celé částce.', 409);
        }
        if (!$mayPost) {
            throw new OtherItemException('posting_forbidden', 'Platbu je potřeba zaúčtovat a k tomu chybí oprávnění k účetnictví.', 403);
        }
        $date = (string) $tx['posted_at'];
        $gross = JournalLineAmount::cents(abs((float) $tx['amount']));
        $single = count($parts) === 1;
        $settlements = [];
        $postings = [];
        $moneyAccount = null;
        $total = 0;
        foreach ($parts as $part) {
            $itemId = $part['item_id'];
            $item = $items[$itemId];
            if ($item['currency'] !== 'EUR') {
                throw new OtherItemException('foreign_payment_currency', 'Jedním eurovým pohybem lze uhradit jen položky v EUR.', 409);
            }
            if (!in_array($item['status'], ['posted', 'confirmed'], true)
                || ($account = $this->items->settlementAccountCode($supplierId, $item)) === null) {
                throw new OtherItemException('payment_not_posted', 'Eurová položka potřebuje doložený účetní předpis.', 409);
            }
            if (!in_array(substr($account, 0, 3), OtherItemService::EUR_SETTLEMENT_ACCOUNTS, true)) {
                throw new OtherItemException('foreign_item_account', OtherItemService::EUR_ACCOUNT_MESSAGE, 409);
            }
            $this->assertEuroPaymentChronology($supplierId, $itemId, $txId, $date);
            $this->foreignBalance->assertNotBackdated($supplierId, $itemId, $date);
            $amount = $this->partAmount($part, $euroTx && $single ? $gross / 100 : null, $item);
            $split = $this->items->splitForeignBankPayment($supplierId, $item, $amount, $part['components']);
            $carrying = $this->releasedCarrying($supplierId, $item, $split['principal'], $date);
            $rule = $this->postingResolver->payment($supplierId, $item, OtherItemPostingEvent::PaymentBank, $account);
            if ($moneyAccount !== null && $rule['money_account_code'] !== $moneyAccount) {
                throw new OtherItemException('foreign_payment_account',
                    'Položky hrazené jedním pohybem musí mít stejný bankovní účet úhrady v kontaci.', 409);
            }
            $moneyAccount = $rule['money_account_code'];
            $applied = [$rule];
            $components = [];
            foreach ([OtherItemPostingEvent::Interest, OtherItemPostingEvent::Fee] as $event) {
                $value = $split[$event->value];
                if ($value <= 0) continue;
                $component = $this->postingResolver->component($supplierId, $item, $event);
                $components[] = ['account' => $component['account_code'], 'amount' => $value];
                $applied[] = $component;
            }
            $total += JournalLineAmount::cents($amount);
            $settlements[] = ['item_id' => $itemId, 'account' => $account, 'principal' => $split['principal'],
                'carrying' => $carrying, 'components' => $components, 'amount' => $amount,
                'input_components' => $part['components'], 'description' => $rule['description']];
            $postings[$itemId] = $applied;
        }
        if ($euroTx && $total !== $gross) {
            throw new OtherItemException('foreign_payment_amount', sprintf(
                'Úhrady položek v EUR musí dát dohromady celý bankovní pohyb %s EUR, zadáno je %s EUR.',
                number_format($gross / 100, 2, ',', ' '), number_format($total / 100, 2, ',', ' ')), 422);
        }
        if (!$euroTx) $this->assertPlausibleRate($supplierId, $gross, $total, $date);
        $entryId = $this->bankPosting->postOtherItemEuro($supplierId, $txId, (string) $moneyAccount, $settlements,
            $settlements[0]['description'], $meta);
        $ids = array_column($settlements, 'item_id');
        $result = null;
        foreach ($settlements as $settlement) {
            $itemId = $settlement['item_id'];
            $allocated = $this->items->allocateForeignBank($supplierId, $itemId, $txId, $settlement['amount'], $entryId,
                $settlement['carrying'], $userId, $settlement['input_components'], array_values(array_diff($ids, [$itemId])));
            $result ??= $allocated;
            foreach ($postings[$itemId] as $applied) {
                if ($applied['source'] !== OtherItemPostingResolver::SOURCE_DEFAULT) {
                    $this->items->logPostingProvenance($supplierId, $itemId, $applied, $entryId, $userId);
                }
            }
        }
        return $result;
    }

    /**
     * Částka v EUR, kterou pohyb hradí položku: součet zadaných složek, zadaná částka,
     * nebo celý eurový pohyb jediné položky.
     *
     * @param array{amount:?float,components:?array<string,mixed>} $part
     * @param array<string,mixed> $item
     */
    private function partAmount(array $part, ?float $whole, array $item): float
    {
        $amount = $part['amount'];
        if ($part['components'] !== null) {
            $sum = 0;
            foreach (['principal_amount', 'interest_amount', 'fee_amount'] as $key) {
                $value = $part['components'][$key] ?? null;
                $value = is_scalar($value) && !is_bool($value) ? filter_var($value, FILTER_VALIDATE_FLOAT) : false;
                // Neplatné složky odmítne splitForeignBankPayment s vlastní chybou.
                if ($value === false || !is_finite($value)) return $amount ?? $whole ?? 0.0;
                $sum += JournalLineAmount::cents($value);
            }
            if ($amount !== null && JournalLineAmount::cents($amount) !== $sum) {
                throw new OtherItemException('invalid_payment_components',
                    'Součet složek musí odpovídat částce úhrady položky v EUR.', 422);
            }
            return $sum / 100;
        }
        return $amount ?? $whole ?? throw new OtherItemException('foreign_amount_required', sprintf(
            'Zadejte, kolik EUR pohyb hradí u položky %s.', ($item['document_no'] ?? '') !== '' ? $item['document_no'] : '#' . $item['id']), 422);
    }

    /** Korunová účetní hodnota jistiny, kterou úhrada odúčtuje (poměrem k doloženému zůstatku). */
    private function releasedCarrying(int $supplierId, array $item, float $principal, string $date): float
    {
        $cents = JournalLineAmount::cents($principal);
        if ($cents <= 0) return 0.0;
        $balance = $this->foreignBalance->beforePayment($supplierId, $item, $date);
        $open = JournalLineAmount::cents($balance['amount']);
        $openCzk = JournalLineAmount::cents($balance['amount_czk']);
        if ($open < $cents || $openCzk <= 0) {
            throw new OtherItemException('foreign_payment_unproven', 'Účetní hodnotu zbývající jistiny nelze doložit.', 409);
        }
        $carrying = ($cents === $open ? $openCzk : PaymentExchangeRate::roundCents($openCzk * ($cents / $open))) / 100;
        if ($carrying <= 0 || ($cents < $open && JournalLineAmount::cents($carrying) >= $openCzk)) {
            throw new OtherItemException('foreign_payment_unproven', 'Účetní hodnotu této částečné úhrady nelze rozdělit na haléře.', 409);
        }
        return $carrying;
    }

    /**
     * Kurz, kterým banka směnila (Kč pohybu za zadaná eura), se od kurzu dne nesmí lišit
     * o víc než pětinu. Překlep v částce v EUR by jinak skončil jako vysoký kurzový rozdíl.
     */
    private function assertPlausibleRate(int $supplierId, int $czkCents, int $eurCents, string $date): void
    {
        $reference = $this->bankPosting->czkRateFor($supplierId, 'EUR', $date);
        if ($reference === null || $reference <= 0 || $eurCents <= 0) return;
        $implied = $czkCents / $eurCents;
        if (abs($implied / $reference - 1) > self::RATE_TOLERANCE) {
            throw new OtherItemException('foreign_payment_rate_implausible', sprintf(
                'Pohyb %s Kč za %s EUR odpovídá kurzu %s Kč/EUR, kurz dne je %s Kč/EUR. Zkontrolujte částku v EUR.',
                number_format($czkCents / 100, 2, ',', ' '), number_format($eurCents / 100, 2, ',', ' '),
                number_format($implied, 4, ',', ' '), number_format($reference, 4, ',', ' ')), 422);
        }
    }

    private function assertEuroPaymentChronology(int $supplierId, int $itemId, int $txId, string $date): void
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM other_item_allocations
              WHERE supplier_id = ? AND other_item_id = ? AND bank_transaction_id = ? AND reversed_on > ?
              LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([$supplierId, $itemId, $txId, $date]);
        if ($stmt->fetchColumn() !== false) {
            throw new OtherItemException('foreign_payment_chronology',
                'Dřívější úhradu nelze znovu přiřadit před datem jejího storna.', 409);
        }
    }

    /**
     * Zaúčtuje pohyb podle kontace úhrady z banky (vlastní kontace položky, profil druhu,
     * výchozí 221 / účet položky; 221 doplní analytiku podle účtu výpisu). Strana položky je
     * vždy účet položky (saldokonto). Úhrada rozdělené splátky dá JEDEN zápis s dvojicí řádků
     * na každou složku: jistina proti účtu položky, úrok a poplatek proti jejich účtům
     * ({@see OtherItemPostingResolver::component}); peněžní účet je u všech stejný.
     *
     * @param array<string,mixed> $item
     * @param array{principal:float,interest:float,fee:float} $split
     * @param array<string,mixed> $meta
     */
    private function postPayment(int $supplierId, int $txId, int $itemId, array $item, string $account,
        array $split, array $meta, ?int $userId): void
    {
        $rule = $this->postingResolver->payment($supplierId, $item, OtherItemPostingEvent::PaymentBank, $account);
        $description = $rule['description'] !== null ? ['description' => $rule['description']] : [];
        if ($split['interest'] + $split['fee'] <= 0) {
            $posted = $this->bankPosting->postManual($supplierId, $txId, [
                'debit_account_code' => $rule['debit_account_code'],
                'credit_account_code' => $rule['credit_account_code'],
                ...$description,
            ], $meta);
            if ($rule['source'] !== OtherItemPostingResolver::SOURCE_DEFAULT) {
                $this->items->logPostingProvenance($supplierId, $itemId, $rule, (int) $posted['entry_id'], $userId);
            }
            return;
        }
        $money = $rule['money_account_code'];
        $incoming = $item['side'] === 'receivable';
        $parts = [['account' => $account, 'amount' => $split['principal']]];
        $components = [];
        foreach ([OtherItemPostingEvent::Interest, OtherItemPostingEvent::Fee] as $event) {
            $components[$event->value] = $this->postingResolver->component($supplierId, $item, $event);
            $parts[] = ['account' => $components[$event->value]['account_code'], 'amount' => $split[$event->value]];
        }
        $lines = [];
        foreach ($parts as $part) {
            if ($part['amount'] <= 0) continue;
            $lines[] = ['account_code' => $incoming ? $money : $part['account'], 'side' => 'debit', 'amount' => $part['amount']];
            $lines[] = ['account_code' => $incoming ? $part['account'] : $money, 'side' => 'credit', 'amount' => $part['amount']];
        }
        $posted = $this->bankPosting->postManual($supplierId, $txId, ['lines' => $lines, ...$description], $meta);
        foreach ([$rule, ...array_values($components)] as $applied) {
            if ($applied['source'] !== OtherItemPostingResolver::SOURCE_DEFAULT) {
                $this->items->logPostingProvenance($supplierId, $itemId, $applied, (int) $posted['entry_id'], $userId);
            }
        }
    }

    /**
     * Pohyb firmy volný k přiřazení ({@see OtherItemService::freeBankPaymentSql}) s jeho
     * již přiřazenou částkou; `locked_item_ids` jsou položky, ke kterým se smí vrátit po stornu.
     *
     * @return array{id:int,amount:float,variable_symbol:?string,counterparty_account:?string,
     *     counterparty_bank:?string,posted_at:?string,used_amount:float,locked_item_ids:list<int>}|null
     */
    public function freeTransaction(int $supplierId, int $txId, bool $lock, bool $membershipReplay = false, bool $includeEuro = false): ?array
    {
        if ($lock && $this->bankPosting->lockTransaction($supplierId, $txId) === null) return null;
        $stmt = $this->db->pdo()->prepare(
            'SELECT bt.id, bt.amount, ROUND(bt.amount*100) amount_cents, bt.variable_symbol, bt.counterparty_account, bt.counterparty_bank, bt.posted_at,
                    COALESCE(a.used_amount, 0) used_amount, COALESCE(bt.currency, bs.currency, \'CZK\') AS currency,
                    bs.currency AS statement_currency, bs.account_number AS recipient_account, bs.bank_code AS recipient_bank,
                    bt.source, bt.card_last4, bt.match_reason,
                    (SELECT GROUP_CONCAT(DISTINCT previous.other_item_id) FROM other_item_allocations previous
                      WHERE previous.supplier_id = bs.supplier_id AND previous.bank_transaction_id = bt.id
                        AND previous.reversed_on IS NOT NULL) locked_item_ids
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id AND bs.supplier_id = ?
          LEFT JOIN (SELECT bank_transaction_id, SUM(' . OtherItemService::ALLOCATION_TOTAL_SQL . ') used_amount
                       FROM other_item_allocations
                      WHERE supplier_id = ? AND bank_transaction_id = ? AND reversed_on IS NULL
                      GROUP BY bank_transaction_id) a
                 ON a.bank_transaction_id = bt.id
              WHERE bt.id = ? AND bt.amount <> 0
                AND ' . OtherItemService::freeBankPaymentSql($membershipReplay, $includeEuro) . ($lock && $includeEuro ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId, $supplierId, $txId, $txId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) return null;
        return [
            'id' => (int) $row['id'],
            'amount' => (float) $row['amount'],
            'amount_cents' => (string) $row['amount_cents'],
            'currency' => (string) $row['currency'],
            'statement_currency' => $row['statement_currency'],
            'recipient_account' => $row['recipient_account'],
            'recipient_bank' => $row['recipient_bank'],
            'source' => $row['source'],
            'card_last4' => $row['card_last4'],
            'match_reason' => $row['match_reason'],
            'variable_symbol' => $row['variable_symbol'] !== null ? (string) $row['variable_symbol'] : null,
            'counterparty_account' => $row['counterparty_account'] !== null ? (string) $row['counterparty_account'] : null,
            'counterparty_bank' => $row['counterparty_bank'] !== null ? (string) $row['counterparty_bank'] : null,
            'posted_at' => $row['posted_at'] !== null ? substr((string) $row['posted_at'], 0, 10) : null,
            'used_amount' => (float) $row['used_amount'],
            'locked_item_ids' => $row['locked_item_ids'] !== null
                ? array_map('intval', explode(',', (string) $row['locked_item_ids'])) : [],
        ];
    }

    /** @param array<string,mixed> $item */
    private function postedOnItemAccount(int $supplierId, int $txId, array $item): bool
    {
        try {
            $this->items->assertBankPaymentPosted($supplierId, $txId, $item, 0.01);
            return true;
        } catch (OtherItemException) {
            return false;
        }
    }

    private function hasLiveEntry(int $supplierId, int $txId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT 1 FROM journal_entries WHERE supplier_id = ? AND source_type = 'bank' AND source_id = ?
                AND reversed_by IS NULL LIMIT 1"
        );
        $stmt->execute([$supplierId, $txId]);
        return $stmt->fetchColumn() !== false;
    }
}
