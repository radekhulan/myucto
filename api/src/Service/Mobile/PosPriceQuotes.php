<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mobile;

use DateTimeImmutable;
use DateTimeZone;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\StockPriceLevelRepository;
use MyInvoice\Service\Eet\EetValues;
use MyInvoice\Service\Invoice\UnitPricePrecision;
use MyInvoice\Service\Stock\StockItemQuoteService;
use MyInvoice\Service\Stock\StockSalePrice;
use PDO;
use Psr\Clock\ClockInterface;

final class PosPriceQuotes
{
    private const QUOTE_TTL = 600;
    private const PAYMENT_TTL = 600;

    public function __construct(
        private readonly Connection $db,
        private readonly StockPriceLevelRepository $levels,
        private readonly StockItemQuoteService $prices,
        private readonly QuickReceiptService $receipts,
        private readonly ClockInterface $clock,
    ) {}

    public function levels(int $company): array
    {
        $date = EetValues::local($this->clock->now())->format('Y-m-d');
        return array_map(static fn (array $level): array => [
            'id' => $level['id'], 'code' => $level['code'], 'name' => $level['name'],
            'campaign_name' => $level['pos_campaign_name'], 'campaign_from' => $level['pos_campaign_from'],
            'campaign_to' => $level['pos_campaign_to'],
        ], $this->levels->listForSupplier($company, activeOnly: true, posDate: $date));
    }

    public function quote(int $company, int $cashier, array $input): array
    {
        $levelId = self::id($input['price_level_id'] ?? null, 'price_level_id');
        $now = $this->clock->now();
        $date = EetValues::local($now)->format('Y-m-d');
        $level = $this->level($company, $levelId, $date);
        $items = self::selection($input['items'] ?? null);
        $clientId = isset($input['client_id']) ? self::id($input['client_id'], 'client_id') : null;
        $cards = $this->stockCards($company, array_values(array_unique(array_column($items, 'stock_item_id'))), $date);
        $groups = [];
        foreach ($items as $item) {
            $id = $item['stock_item_id'];
            if (!isset($cards[$id])) {
                throw new QuickReceiptException('pos_pricing_stock_only', 'Cenovou hladinu lze použít jen pro dostupné skladové karty bez sledování šarží.', 422);
            }
            $groups[$id] = [
                'key' => (string) $id, 'stock_item_id' => $id, 'unit' => $cards[$id]['unit'],
                'quantity' => bcadd($groups[$id]['quantity'] ?? '0', $item['quantity'], 3),
            ];
        }
        $quotes = $this->prices->quote($company, [
            'client_id' => $clientId, 'price_level_id' => $levelId, 'currency' => 'CZK', 'date' => $date,
            'lines' => array_values($groups),
        ]);
        $byCard = array_column($quotes['lines'], null, 'stock_item_id');
        $priced = [];
        foreach ($items as $item) {
            $card = $cards[$item['stock_item_id']];
            $line = $byCard[$item['stock_item_id']];
            $rate = $card['is_vat_payer'] ? $card['rate_percent'] : '0';
            if ($rate === null || $line['unit_price'] === null) {
                throw new QuickReceiptException('pos_pricing_item_unpriced', 'Některá položka nemá cenu nebo platnou sazbu DPH.', 422);
            }
            $priced[] = $item + [
                'description' => $card['name'],
                'unit' => $card['unit'],
                'unit_price' => self::cardGross($card, (string) $line['unit_price'], (string) $rate),
                'list_unit_price' => $line['list_unit_price'] === null ? null : self::cardGross($card, (string) $line['list_unit_price'], (string) $rate),
                'vat_rate' => (string) $rate,
                'prices_include_vat' => true,
                'price_source' => $line['price_source'],
            ];
        }
        $token = bin2hex(random_bytes(16));
        $expiry = self::expiry($now, self::QUOTE_TTL, $level['pos_campaign_to']);
        $quote = [
            'token' => $token, 'expires_at' => self::iso($expiry), 'quoted_date' => $date,
            'price_level_id' => $levelId, 'price_level_name' => $level['name'], 'client_id' => $clientId,
            'campaign_name' => $level['pos_campaign_name'],
            'items' => $priced,
        ];

        $pdo = $this->db->pdo();
        $pdo->prepare('DELETE FROM pos_price_quotes
            WHERE supplier_id = ? AND expires_at < ? AND approved_at IS NULL LIMIT 40')
            ->execute([$company, self::dbTime($now)]);
        $pdo->prepare('INSERT INTO pos_price_quotes
            (supplier_id, quote_token, cashier_id, receipt_key, quote_json, expires_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$company, $token, $cashier, 'pos-price-' . bin2hex(random_bytes(16)), self::encode($quote), self::dbTime($expiry)]);
        return $quote;
    }

    public function authorize(int $company, int $cashier, string $token, array $input, bool $mayRecordEet): array
    {
        $method = $input['channel'] ?? null;
        if (!in_array($method, ['cash', 'card_terminal'], true)) {
            throw QuickReceiptException::validation('Cenová hladina podporuje hotovost a ručně potvrzený externí terminál.', 'channel');
        }
        $request = [
            'channel' => $method,
            ...(array_key_exists('consumer_sale', $input) ? ['consumer_sale' => $input['consumer_sale']] : []),
            'cash_register_id' => $method === 'cash' ? self::id($input['cash_register_id'] ?? null, 'cash_register_id') : null,
            'device_id' => isset($input['device_id']) ? self::id($input['device_id'], 'device_id') : null,
        ];
        $row = $this->load($company, $cashier, $token);
        $now = $this->clock->now();
        $quote = self::decode($row['quote_json']);
        if ($row['approval_json'] !== null) {
            $approval = self::decode($row['approval_json']);
            if ($approval['request'] !== $request) {
                throw new QuickReceiptException('pos_price_quote_locked', 'Nabídka už je schválená pro jiný způsob úhrady nebo pokladnu.', 409);
            }
            self::assertBefore($now, $approval['expires_at']);
            $this->level($company, (int) $quote['price_level_id'], EetValues::local($now)->format('Y-m-d'));
            return $this->presentApproval($approval);
        }

        self::assertBefore($now, $quote['expires_at']);
        if (EetValues::local($now)->format('Y-m-d') !== $quote['quoted_date']) {
            throw self::expired();
        }
        $this->level($company, (int) $quote['price_level_id'], $quote['quoted_date']);
        $warehouse = $this->receipts->captureStockWarehouse($company, $cashier, $request['device_id']);
        $total = $this->receipts->previewPricedAmount($company, $cashier, self::receiptInput($quote, $request), $mayRecordEet, $warehouse);
        if ($total <= 0 || $total > EetValues::MAX_ABS_CENTS) {
            throw QuickReceiptException::validation('Částka musí být v rozsahu pro rychlý prodej.', 'amount');
        }
        $approvedAt = $this->clock->now();
        self::assertBefore($approvedAt, $quote['expires_at']);
        if (EetValues::local($approvedAt)->format('Y-m-d') !== $quote['quoted_date']) {
            throw self::expired();
        }
        $level = $this->level($company, (int) $quote['price_level_id'], $quote['quoted_date']);
        $approval = [
            'request' => $request, 'amount' => EetValues::fromCents($total), 'approved_at' => self::iso($approvedAt),
            'expires_at' => self::iso(self::expiry($approvedAt, self::PAYMENT_TTL, $level['pos_campaign_to'])),
            'stock_warehouse_id' => $warehouse->id,
        ];
        $lock = $this->db->pdo()->prepare('UPDATE pos_price_quotes q
            JOIN stock_price_levels l ON l.supplier_id = q.supplier_id AND l.id = ?
            SET q.approved_at = ?, q.approval_json = ?
            WHERE q.supplier_id = ? AND q.cashier_id = ? AND q.quote_token = ? AND q.approval_json IS NULL AND q.expires_at > ?
                AND l.is_active = 1 AND (l.pos_campaign_from IS NULL OR l.pos_campaign_from <= ?) AND l.pos_campaign_to <=> ?');
        $time = self::dbTime($approvedAt);
        $lock->execute([(int) $quote['price_level_id'], $time, self::encode($approval), $company, $cashier, $token,
            $time, $quote['quoted_date'], $level['pos_campaign_to']]);
        if ($lock->rowCount() !== 1) {
            $stored = $this->load($company, $cashier, $token);
            if ($stored['approval_json'] === null) {
                throw self::expired();
            }
            $won = self::decode($stored['approval_json']);
            if ($won['request'] !== $request) {
                throw new QuickReceiptException('pos_price_quote_locked', 'Nabídka už je schválená pro jiný způsob úhrady nebo pokladnu.', 409);
            }
            self::assertBefore($this->clock->now(), $won['expires_at']);
            return $this->presentApproval($won);
        }
        return $this->presentApproval($approval);
    }

    public function payment(int $company, int $cashier, string $token, array $input): array
    {
        $row = $this->load($company, $cashier, $token);
        if ($row['approval_json'] === null) {
            throw new QuickReceiptException('pos_price_quote_unapproved', 'Nejdřív schvalte cenu pro tento způsob úhrady.', 409);
        }
        $allowed = ['received_at', 'received_amount', 'staff_cash_tip', 'resume_receipt_id'];
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw QuickReceiptException::validation('Položky, cenu a způsob úhrady určuje schválená nabídka.', 'quote');
        }
        $approval = self::decode($row['approval_json']);
        $quote = self::decode($row['quote_json']);
        if (!is_string($input['received_at'] ?? null) || trim($input['received_at']) === '') {
            throw QuickReceiptException::validation('Uveďte čas přijetí platby.', 'received_at');
        }
        $paidAt = EetValues::clientTime($input['received_at'], $this->clock->now(), 'received_at', allowLate: true);
        $earliest = new DateTimeImmutable($approval['approved_at']);
        if ($paidAt < $earliest) {
            throw new QuickReceiptException('pos_price_payment_time', 'Platbu přijměte až po schválení cenové nabídky.', 409);
        }
        self::assertBefore($paidAt, $approval['expires_at']);

        $key = $row['receipt_key'];
        if (isset($input['resume_receipt_id'])) {
            $resumeId = self::id($input['resume_receipt_id'], 'resume_receipt_id');
            $stmt = $this->db->pdo()->prepare('SELECT id FROM quick_receipts WHERE supplier_id = ? AND idempotency_key = ?');
            $stmt->execute([$company, $key]);
            if ((int) $stmt->fetchColumn() !== $resumeId) {
                throw new QuickReceiptException('pos_price_quote_missing', 'Doklad k cenové nabídce nenalezen.', 404);
            }
            $key .= '-resume';
        }
        $body = self::receiptInput($quote, $approval['request']) + [
            'payment_received' => true, 'confirmed_amount' => $approval['amount'],
        ] + $input;
        return [
            'key' => $key, 'input' => $body, 'pricing' => new PosReceiptPricing((int) $quote['price_level_id'], $quote['items'], $paidAt),
            'warehouse' => new PosStockWarehouse(isset($approval['stock_warehouse_id']) ? (int) $approval['stock_warehouse_id'] : null),
        ];
    }

    private function level(int $company, int $id, string $date): array
    {
        return $this->levels->activeLevel($company, $id, posDate: $date)
            ?? throw new QuickReceiptException('pos_price_level_unavailable', 'Cenová hladina teď v pokladně není dostupná.', 422);
    }

    private static function expiry(DateTimeImmutable $now, int $seconds, ?string $campaignTo): DateTimeImmutable
    {
        $expiry = $now->modify('+' . $seconds . ' seconds');
        return $campaignTo === null ? $expiry : min($expiry,
            (new DateTimeImmutable($campaignTo, EetValues::zone()))->modify('+1 day'));
    }

    private function load(int $company, int $cashier, string $token): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT receipt_key, quote_json, approval_json FROM pos_price_quotes
            WHERE supplier_id = ? AND quote_token = ? AND cashier_id = ?');
        $stmt->execute([$company, $token, $cashier]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new QuickReceiptException('pos_price_quote_missing', 'Cenová nabídka nenalezena.', 404);
        }
        return $row;
    }

    private function stockCards(int $company, array $ids, string $date): array
    {
        $in = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT si.id, si.name, si.unit, si.sale_price_without_vat, si.sale_price_with_vat, v.rate_percent, s.is_vat_payer
               FROM stock_items si
               JOIN supplier s ON s.id = si.supplier_id AND s.stock_enabled = 1
               LEFT JOIN vat_rates v ON v.id = si.vat_rate_id AND v.country = 'CZ' AND v.valid_from <= ?
                AND (v.valid_to IS NULL OR v.valid_to >= ?) AND v.is_reverse_charge = 0
               LEFT JOIN product_sets ps ON ps.supplier_id = si.supplier_id AND ps.stock_item_id = si.id
              WHERE si.supplier_id = ? AND si.id IN ($in) AND si.is_active = 1 AND si.lifecycle_status = 'ready'
                AND si.is_stocked = 1 AND si.tracking_mode = 'none' AND ps.stock_item_id IS NULL",
        );
        $stmt->execute([$date, $date, $company, ...$ids]);
        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
    }

    private static function selection(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw) || $raw === [] || count($raw) > 200) {
            throw QuickReceiptException::validation('Přidejte alespoň jednu a nejvýše 200 položek.', 'items');
        }
        $items = [];
        foreach ($raw as $item) {
            if (!is_array($item) || !is_string($item['key'] ?? null) || !preg_match('/\A[a-zA-Z0-9._:-]{1,80}\z/', $item['key'])
                || isset($items[$item['key']])) {
                throw QuickReceiptException::validation('Neplatný nebo duplicitní klíč položky.', 'items');
            }
            $quantity = $item['quantity'] ?? null;
            if (!is_string($quantity) || !preg_match('/\A[0-9]{1,7}(?:\.[0-9]{1,3})?\z/', $quantity)
                || bccomp($quantity, '0', 3) <= 0 || bccomp($quantity, '1000000', 3) > 0) {
                throw QuickReceiptException::validation('Zadejte platné kladné množství.', 'quantity');
            }
            $items[$item['key']] = [
                'key' => $item['key'], 'stock_item_id' => self::id($item['stock_item_id'] ?? null, 'stock_item_id'),
                'quantity' => bcadd($quantity, '0', 3),
            ];
        }
        return array_values($items);
    }

    private static function id(mixed $value, string $field): int
    {
        if (!is_int($value) || $value <= 0) {
            throw QuickReceiptException::validation('Vyberte platnou hodnotu.', $field);
        }
        return $value;
    }

    /**
     * Cena s DPH řádku: standardní cena karty se zadanou cenou s DPH jde přesně
     * ({@see StockSalePrice::enteredGross()}), jinak přepočet z ceny bez DPH.
     *
     * @param array<string,mixed> $card
     */
    private static function cardGross(array $card, string $net, string $rate): string
    {
        $entered = $card['is_vat_payer'] ? StockSalePrice::enteredGross($card, $net) : null;
        return $entered !== null ? (string) UnitPricePrecision::toDecimalString($entered) : self::gross($net, $rate);
    }

    private static function gross(string $net, string $rate): string
    {
        $gross = bcmul($net, bcadd('1', bcdiv($rate, '100', 6), 6), 12);
        return (string) UnitPricePrecision::toDecimalString(bcround($gross, UnitPricePrecision::DECIMALS));
    }

    private static function receiptInput(array $quote, array $method): array
    {
        return $method + [
            'client_id' => $quote['client_id'],
            'items' => $quote['items'],
        ];
    }

    private function presentApproval(array $approval): array
    {
        return ['channel' => $approval['request']['channel'], 'amount' => $approval['amount'],
            ...(!empty($approval['request']['consumer_sale']) ? ['consumer_sale' => true] : []),
            'approved_at' => $approval['approved_at'], 'expires_at' => $approval['expires_at'],
            'server_at' => self::iso($this->clock->now())];
    }

    private static function assertBefore(DateTimeImmutable $current, string $expiresAt): void
    {
        if ($current >= new DateTimeImmutable($expiresAt)) {
            throw self::expired();
        }
    }

    private static function expired(): QuickReceiptException
    {
        return new QuickReceiptException('pos_price_quote_expired', 'Platnost cenové nabídky vypršela. Před platbou vypočtěte novou cenu.', 409);
    }

    private static function dbTime(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    private static function iso(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    private static function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private static function decode(string $value): array
    {
        return json_decode($value, true, flags: JSON_THROW_ON_ERROR);
    }
}
