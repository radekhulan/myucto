<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Stock\StockUnitConverter;
use MyInvoice\Support\Sql\AdvanceDrawSql;
use PDO;

/**
 * Dobropisy k jednomu dokladu nesmí dohromady přesáhnout jeho částku.
 *
 * Opravný daňový doklad (§ 42 a 45 ZDPH) snižuje původní plnění. Dobropisy nad částku
 * dokladu by snížily daň i tržby o víc, než kolik doklad vůbec vyfakturoval. Platí pro každý
 * dobropis s vazbou na opravovaný doklad (`parent_invoice_id`), u drobného zákazníka (§ 45
 * odst. 2) stejně jako u běžného odběratele. Samostatný dobropis bez vazby se neřídí ničím.
 *
 * Kontroluje se vystavení dobropisu (ručně i schválením výkazu) a úprava vystaveného dobropisu,
 * která dobropisovanou částku zvyšuje. Převzatý doklad (import z e-shopu, převod z jiného
 * programu) se nekontroluje: dobropis už vystavil jiný systém a evidence ho musí převzít
 * takový, jaký je. Do součtu se ale počítá.
 *
 * Limitem je plnění opravovaného dokladu: k jeho částce se přičtou zpět odpočtové řádky
 * záloh ({@see AdvanceDrawSql::deductionLine()}). Konečná faktura po zúčtování daňového
 * dokladu k přijaté platbě má částku jen doplatek (i nulovou), dobropis na vrácené plnění
 * ale smí jít do výše celého plnění. Záporný řádek zadaný jako sleva se tím také přičte,
 * limit je pak mírnější, nikdy přísnější.
 *
 * Řádky se skladovou kartou (`stock_item_id`, i služby z karet) hlídá navíc množství: karta musí
 * být na opravovaném dokladu a součet jejího množství ve vystavených nestornovaných dobropisech
 * včetně tohoto nesmí přesáhnout množství, které doklad fakturoval. Vystavený dobropis řádek
 * s kartou naskladní jako vratku ({@see \MyInvoice\Service\Stock\StockIssueService::returnForCreditNote()}),
 * takže bez této kontroly by na sklad přibylo zboží, které se neprodalo. Množství se porovnává
 * v základní jednotce karty, převodem balení stejně jako sklad ({@see StockUnitConverter}); jednotka,
 * kterou převod nezná, se bere 1:1. Řádky bez karty (sleva, text, odpočet zálohy) hlídá jen částka.
 *
 * Porovnávají se částky před zaokrouhlením na celé koruny (`total_with_vat - rounding`).
 * Zaokrouhlení hotovostní platby není součástí plnění: dva dobropisy po řádcích faktury
 * placené hotově by ji se zaokrouhlením přesáhly o korunu, i když vracejí přesně to, co
 * faktura prodala.
 */
final class CreditNoteLimit
{
    /**
     * Haléřová tolerance. DPH se zaokrouhluje po řádcích, takže řádek faktury rozdělený do
     * několika dobropisů dá v součtu až o haléř víc za každý dobropis. Stejná tolerance jako
     * u zápočtu dobropisu se zbytkem faktury.
     */
    public const TOLERANCE = CreditNoteOffsetService::TOLERANCE;

    public function __construct(private readonly Connection $db, private readonly StockUnitConverter $units) {}

    /**
     * Odmítnutí dobropisu, se kterým by dobropisy k opravovanému dokladu přesáhly jeho částku.
     *
     * Opravovaný doklad zamkne (FOR UPDATE), takže v transakci volajícího dva souběžně
     * vystavované dobropisy k témuž dokladu projdou jen jeden po druhém. Volat hned po zamčení
     * dobropisu, před prvním čtením bez zámku: pod REPEATABLE READ by jinak součet četl snímek
     * z doby před vystavením souběžného dobropisu.
     *
     * @param float|null $amount částka dobropisu po úpravě (záporná jako na dokladu, bez
     *                           zaokrouhlení); null = uložená
     * @param list<array<string,mixed>>|null $items řádky dobropisu po úpravě; null = uložené. Při
     *                           úpravě se odmítne jen množství karty, které se oproti uloženému zvýšilo
     * @param bool $checkAmount false = jen množství karet (úprava, která částku nezvyšuje)
     * @return array{code:string, message:string, status:int}|null
     */
    public function rejection(int $supplierId, int $creditNoteId, ?float $amount = null, ?array $items = null, bool $checkAmount = true): ?array
    {
        $pdo = $this->db->pdo();
        // Zamykací čtení i tady: prosté čtení by pod REPEATABLE READ založilo snímek ještě
        // před čekáním na zámek dokladu a součet níž by souběžný dobropis neviděl.
        $stmt = $pdo->prepare(
            "SELECT parent_invoice_id, currency_id, status, total_with_vat - rounding AS amount, rounding
               FROM invoices WHERE id = ? AND supplier_id = ? AND invoice_type = 'credit_note' FOR UPDATE"
        );
        $stmt->execute([$creditNoteId, $supplierId]);
        $creditNote = $stmt->fetch(PDO::FETCH_ASSOC);
        $credit = $creditNote === false ? 0.0 : -($amount ?? (float) $creditNote['amount']);
        if ($creditNote === false || $creditNote['parent_invoice_id'] === null
            || $creditNote['status'] === 'cancelled') {
            return null;
        }

        $stmt = $pdo->prepare(
            'SELECT p.invoice_type, p.varsymbol, p.currency_id, p.total_with_vat - p.rounding AS amount, p.rounding,
                    (SELECT COALESCE(-SUM(ii.total_with_vat), 0) FROM invoice_items ii
                      WHERE ii.invoice_id = p.id AND ' . AdvanceDrawSql::deductionLine('ii') . ') AS deducted
               FROM invoices p WHERE p.id = ? AND p.supplier_id = ? FOR UPDATE'
        );
        $parentId = (int) $creditNote['parent_invoice_id'];
        $stmt->execute([$parentId, $supplierId]);
        $parent = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($parent === false) {
            return null;
        }
        // shortcut: dobropis v jiné měně než opravovaný doklad se částkou nekontroluje (nejde porovnat
        // bez kurzu); kdyby se takové dobropisy objevily, porovnávat v Kč podle kurzů dokladů.
        if ($checkAmount && $credit > 0 && (int) $parent['currency_id'] === (int) $creditNote['currency_id']
            && ($rejected = $this->amountRejection($supplierId, $creditNoteId, $creditNote, $parent, $credit)) !== null) {
            return $rejected;
        }

        return $this->quantityRejection($supplierId, $creditNoteId, $parentId, $parent, $items);
    }

    /**
     * @param array<string,mixed> $creditNote
     * @param array<string,mixed> $parent
     * @return array{code:string, message:string, status:int}|null
     */
    private function amountRejection(int $supplierId, int $creditNoteId, array $creditNote, array $parent, float $credit): ?array
    {
        $pdo = $this->db->pdo();
        $parentId = (int) $creditNote['parent_invoice_id'];

        $stmt = $pdo->prepare(
            "SELECT varsymbol, total_with_vat - rounding AS amount, rounding
               FROM invoices
              WHERE supplier_id = ? AND parent_invoice_id = ? AND invoice_type = 'credit_note'
                AND status NOT IN ('draft', 'cancelled') AND id <> ? AND currency_id = ?
              ORDER BY issue_date, id"
        );
        $stmt->execute([$supplierId, $parentId, $creditNoteId, (int) $parent['currency_id']]);
        $earlier = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $limit = round((float) $parent['amount'] + max(0.0, (float) $parent['deducted']), 2);
        $credited = -array_sum(array_map(static fn (array $r): float => (float) $r['amount'], $earlier));
        if ($credited + $credit <= $limit + self::TOLERANCE) {
            return null;
        }

        $currency = $pdo->prepare("SELECT COALESCE(NULLIF(symbol, ''), code) FROM currencies WHERE id = ?");
        $currency->execute([(int) $parent['currency_id']]);
        $symbol = (string) ($currency->fetchColumn() ?: '');
        $money = static fn (float $value): string => trim(number_format($value, 2, ',', ' ') . ' ' . $symbol);
        $label = $parent['invoice_type'] === 'invoice' ? 'faktury' : 'dokladu';

        $message = sprintf(
            'Dobropis na %s by překročil částku %s %s (%s).',
            $money($credit),
            $label,
            (string) ($parent['varsymbol'] ?: '#' . $parentId),
            $money($limit),
        );
        if ((float) $parent['deducted'] > 0.005) {
            $message .= ' Částka je včetně odečtených záloh.';
        }
        if ($earlier !== []) {
            $message .= sprintf(
                ' Dříve vystavené dobropisy %s už dobropisují %s.',
                implode(', ', array_map(static fn (array $r): string => (string) $r['varsymbol'], $earlier)),
                $money($credited),
            );
        }
        $message .= sprintf(' Dobropisovat lze ještě nejvýš %s.', $money(max(0.0, round($limit - $credited, 2))));
        $rounded = array_filter([$parent, $creditNote, ...$earlier], static fn (array $r): bool => (float) $r['rounding'] != 0.0);
        if ($rounded !== []) {
            $message .= ' Částky jsou bez zaokrouhlení na celé koruny.';
        }

        return ['code' => 'credit_note_exceeds_invoice', 'message' => $message, 'status' => 409];
    }

    /**
     * Karta musí být na opravovaném dokladu a dobropisy ji nesmí vrátit víc, než doklad prodal.
     * Počítají se vystavené nestornované dobropisy k dokladu; převzaté také.
     *
     * @param array<string,mixed> $parent
     * @param list<array<string,mixed>>|null $items
     * @return array{code:string, message:string, status:int}|null
     */
    private function quantityRejection(int $supplierId, int $creditNoteId, int $parentId, array $parent, ?array $items): ?array
    {
        $pdo = $this->db->pdo();
        $cardRows = static fn (array $rows): array => array_values(array_filter(
            $rows,
            static fn (array $r): bool => (int) ($r['stock_item_id'] ?? 0) > 0,
        ));
        $stored = $this->cardRows($supplierId, [$creditNoteId]);
        $now = $items === null ? $stored : array_map(
            static fn (array $r): array => ['stock_item_id' => (int) $r['stock_item_id'], 'unit' => $r['unit'] ?? null, 'quantity' => $r['quantity'] ?? 0],
            $cardRows($items),
        );
        if ($now === []) {
            return null;
        }
        $wanted = $this->baseQuantities($supplierId, $now, true);
        // Úprava: kontroluje se jen to, co se oproti uloženému dobropisu zvýšilo.
        $before = $items === null ? [] : $this->baseQuantities($supplierId, $stored, true);

        $parentQty = $this->baseQuantities($supplierId, $this->cardRows($supplierId, [$parentId]), false);
        $stmt = $pdo->prepare(
            "SELECT id, varsymbol FROM invoices
              WHERE supplier_id = ? AND parent_invoice_id = ? AND invoice_type = 'credit_note'
                AND status NOT IN ('draft', 'cancelled') AND id <> ? ORDER BY issue_date, id"
        );
        $stmt->execute([$supplierId, $parentId, $creditNoteId]);
        $earlier = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $returned = $this->baseQuantities($supplierId, $this->cardRows($supplierId, array_map(static fn (array $r): int => (int) $r['id'], $earlier)), true);

        $parentName = ($parent['invoice_type'] === 'invoice' ? 'faktuře' : 'dokladu') . ' ' . ((string) ($parent['varsymbol'] ?: '#' . $parentId));
        foreach ($wanted as $cardId => $qty) {
            if (bccomp($qty, $before[$cardId] ?? '0', 3) <= 0) {
                continue;
            }
            $card = $pdo->prepare('SELECT name, sku, unit FROM stock_items WHERE id = ? AND supplier_id = ?');
            $card->execute([$cardId, $supplierId]);
            $c = $card->fetch(PDO::FETCH_ASSOC) ?: ['name' => '#' . $cardId, 'sku' => '', 'unit' => ''];
            $name = '„' . $c['name'] . '“' . ($c['sku'] !== null && $c['sku'] !== '' ? ' (' . $c['sku'] . ')' : '');
            $fmt = static fn (string $q): string => trim((rtrim(rtrim($q, '0'), '.') ?: '0') . ' ' . $c['unit']);

            if (!isset($parentQty[$cardId])) {
                return ['code' => 'credit_note_item_not_on_invoice', 'status' => 409, 'message' => sprintf(
                    'Dobropis vrací položku %s, která není na %s. Dobropisovat lze jen položky a množství původního dokladu.',
                    $name,
                    $parentName,
                )];
            }
            $sold = $parentQty[$cardId];
            $alreadyReturned = $returned[$cardId] ?? '0';
            if (bccomp(bcadd($alreadyReturned, $qty, 3), $sold, 3) > 0) {
                $numbers = array_map(static fn (array $r): string => (string) $r['varsymbol'], $earlier);
                $message = sprintf('Dobropis vrací %s položky %s, ale na %s je %s', $fmt($qty), $name, $parentName, $fmt($sold));
                $message .= bccomp($alreadyReturned, '0', 3) > 0
                    ? sprintf(' a dřívější dobropisy %s už vrátily %s.', implode(', ', $numbers), $fmt($alreadyReturned))
                    : '.';
                $message .= sprintf(' Vrátit lze ještě nejvýš %s.', $fmt(bccomp($sold, $alreadyReturned, 3) > 0 ? bcsub($sold, $alreadyReturned, 3) : '0'));

                return ['code' => 'credit_note_quantity_exceeds_invoice', 'message' => $message, 'status' => 409];
            }
        }

        return null;
    }

    /**
     * Řádky se skladovou kartou zadaných dokladů.
     *
     * @param list<int> $invoiceIds
     * @return list<array{stock_item_id:int, unit:?string, quantity:string}>
     */
    private function cardRows(int $supplierId, array $invoiceIds): array
    {
        if ($invoiceIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($invoiceIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT ii.stock_item_id, ii.unit, ii.quantity FROM invoice_items ii
               JOIN invoices i ON i.id = ii.invoice_id AND i.supplier_id = ?
              WHERE ii.invoice_id IN ({$in}) AND ii.stock_item_id IS NOT NULL"
        );
        $stmt->execute([$supplierId, ...$invoiceIds]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Množství po kartách v základní jednotce karty (převod balení jako u skladu).
     *
     * @param list<array{stock_item_id:int|string, unit:?string, quantity:mixed}> $rows
     * @return array<int,string> stock_item_id => množství (3 desetinná místa)
     */
    private function baseQuantities(int $supplierId, array $rows, bool $absolute): array
    {
        $ratios = $this->units->ratios($supplierId, array_map(
            static fn (array $r): array => ['stock_item_id' => (int) $r['stock_item_id'], 'unit' => $r['unit'] ?? null],
            $rows,
        ));
        $sum = [];
        foreach ($rows as $i => $r) {
            $qty = StockUnitConverter::applyRatio((string) $r['quantity'], $ratios[$i]['numerator'], $ratios[$i]['denominator']);
            $card = (int) $r['stock_item_id'];
            $sum[$card] = bcadd($sum[$card] ?? '0', $absolute ? ltrim($qty, '-') : $qty, 3);
        }

        return $sum;
    }
}
