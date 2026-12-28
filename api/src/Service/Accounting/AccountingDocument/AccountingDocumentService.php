<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\AccountingDocument;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DimensionRepository;
use MyInvoice\Repository\InternalDocumentRepository;
use MyInvoice\Repository\OtherItemRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\Activation\OpeningBalanceDocuments;
use MyInvoice\Service\Accounting\Cash\CashDocumentService;
use MyInvoice\Service\Accounting\Cash\CashException;
use MyInvoice\Service\Accounting\Dimension\DimensionSplitAllocation;
use MyInvoice\Service\Accounting\Dimension\DimensionValueLabel;
use MyInvoice\Service\Accounting\OtherItemService;

/**
 * Data strany „Účetní doklad": souhrn dokladu, jak ho vidí účetnictví. Typ a naše
 * číslo, číslo dokladu protistrany, protistrana, data, částky, předkontace s dimenzemi
 * (řádky zápisů v deníku) a souhrn úhrad. Tiskne se samostatně z detailu dokladu
 * a slouží jako průvodní strana ke skenu dokladu.
 *
 * Hlavička se čte stejnými metodami jako detail dokladu (všechny omezují firmou),
 * předkontace přes {@see DocumentJournalEntries} stejně jako sekce „Zaúčtování",
 * úhrady přijaté faktury z {@see \MyInvoice\Support\Sql\PurchaseSettledExpr} (přes
 * {@see PurchaseInvoiceRepository::find()}) a úhrady ostatní položky z
 * {@see OtherItemService::allocations()}, časové rozlišení z {@see DocumentAccruals}.
 * Nic se tu nepočítá znovu.
 */
final class AccountingDocumentService
{
    /** Typy dokladů, které strana umí (segment URL → typ). */
    public const TYPES = [
        'purchase-invoices'  => 'purchase_invoice',
        'internal-documents' => 'internal_document',
        'cash-documents'     => 'cash_document',
        'other-items'        => 'other_item',
    ];

    /** Popisky druhů {@see \MyInvoice\Service\Accounting\InternalDocumentService::KINDS}; shodu klíčů hlídá test. */
    public const INTERNAL_KINDS = [
        'other' => 'Ostatní', 'offset' => 'Zápočet', 'reclassification' => 'Přeúčtování',
        'write_off' => 'Odpis pohledávky', 'fx_difference' => 'Kurzový rozdíl',
        'correction' => 'Oprava', 'accrual' => 'Dohadná položka',
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly DocumentJournalEntries $entries,
        private readonly PurchaseInvoiceRepository $purchaseInvoices,
        private readonly InternalDocumentRepository $internalDocuments,
        private readonly CashDocumentService $cashDocuments,
        private readonly OtherItemRepository $otherItems,
        private readonly OtherItemService $otherItemService,
        private readonly DimensionRepository $dimensions,
        private readonly DocumentAccruals $accruals,
    ) {}

    /**
     * @param string $type jedna z hodnot {@see TYPES}
     * @return array<string,mixed>
     * @throws AccountingDocumentNotFound doklad neexistuje nebo patří jiné firmě
     */
    public function build(int $supplierId, string $type, int $id): array
    {
        $data = match ($type) {
            'purchase_invoice'  => $this->purchaseInvoice($supplierId, $id),
            'internal_document' => $this->internalDocument($supplierId, $id),
            'cash_document'     => $this->cashDocument($supplierId, $id),
            'other_item'        => $this->otherItem($supplierId, $id),
            default             => throw new \InvalidArgumentException('Neznámý typ dokladu: ' . $type),
        };
        $data['type'] = $type;
        // Doklad zastoupený v počátečních stavech vlastní zápis nemá a mít nesmí; jeho částka je
        // v souhrnném řádku otevíracího zápisu, takže se místo předkontace uvede ten zápis.
        $openingType = ['purchase_invoice' => 'purchase_invoice', 'cash_document' => 'cash'][$type] ?? null;
        // Předpis ze zůstatku, jehož rozpad už nesedí s řádkem zápisu (přeúčtovaný řádek):
        // položka zaúčtovaná je, ale řádek předpisu nejde určit.
        if ($type === 'other_item') {
            $data['origin_mismatch'] = $data['entries'] === []
                ? $this->otherItemService->hasJournalOrigin($supplierId, $id)
                : !empty($data['entries'][0]['origin_mismatch']);
        }
        $data['company'] = $this->company($supplierId);
        // Záloha bez vlastního zápisu: tiskne se jen úhrada zálohy. Zápis konečné faktury nese
        // náklad jiného dokladu (při vyúčtování dotace by vypadal jako dvojí doložení), proto
        // jen poznámka s jejím číslem; sekce Zaúčtování na detailu ho ukazuje dál.
        $data['advance_finals'] = array_values(array_unique(array_map(
            static fn (array $e): string => (string) ($e['document_no'] ?? ''),
            array_filter($data['entries'], static fn (array $e): bool => ($e['relation'] ?? null) === 'advance_final'),
        )));
        $entries = $this->entries->validOnly($supplierId, array_values(array_filter(
            $data['entries'], static fn (array $e): bool => ($e['relation'] ?? null) !== 'advance_final')));
        $entries = $this->entries->withSharedPayments($supplierId, $entries, $type, $id);
        // Až nad platným zaúčtováním: doklad, jehož vlastní zápis je stornovaný, může mít vazbu
        // na otevírací zápis a ta pak platí.
        $data['opening_entry'] = $entries === [] && $openingType !== null
            ? OpeningBalanceDocuments::openingEntry($this->db->pdo(), $supplierId, $openingType, $id)
            : null;
        $data['entries'] = $this->entryBlocks($supplierId, $entries);
        return $data;
    }

    /** @return array<string,mixed> */
    private function purchaseInvoice(int $supplierId, int $id): array
    {
        $pi = $this->purchaseInvoices->find($id, $supplierId);
        if ($pi === null) {
            throw new AccountingDocumentNotFound();
        }
        $currency = (string) ($pi['currency'] ?? 'CZK');
        $amounts = [];
        if ((float) $pi['total_vat'] !== 0.0) {
            $amounts[] = ['label' => 'Základ', 'amount' => (float) $pi['total_without_vat']];
            $amounts[] = ['label' => 'DPH', 'amount' => (float) $pi['total_vat']];
        }
        if ((float) $pi['rounding'] !== 0.0) {
            $amounts[] = ['label' => 'Zaokrouhlení', 'amount' => (float) $pi['rounding']];
        }
        $amounts[] = ['label' => 'Celkem', 'amount' => (float) $pi['total_with_vat'], 'strong' => true];
        $rate = (float) ($pi['exchange_rate'] ?? 0);
        if ($currency !== 'CZK' && $rate > 0) {
            $amounts[] = ['label' => 'Kurz', 'amount' => $rate, 'format' => 'rate'];
            $amounts[] = ['label' => 'Celkem v CZK', 'amount' => round((float) $pi['total_with_vat'] * $rate, 2), 'currency' => 'CZK'];
        }
        if ((float) $pi['advance_paid_amount'] !== 0.0) {
            $amounts[] = ['label' => 'Uhrazeno zálohou', 'amount' => (float) $pi['advance_paid_amount']];
            $amounts[] = ['label' => 'K úhradě', 'amount' => (float) $pi['amount_to_pay'], 'strong' => true];
        }

        return [
            'title'        => match ((string) $pi['document_kind']) {
                'receipt'      => 'Přijatá účtenka',
                'credit_note'  => 'Přijatý dobropis',
                'advance'      => 'Přijatá zálohová faktura',
                'tax_document' => 'Přijatý daňový doklad k platbě',
                default        => 'Přijatá faktura',
            },
            'our_number'          => $this->str($pi['varsymbol'] ?? null),
            'counterparty_number' => $this->str($pi['vendor_invoice_number'] ?? null),
            'variable_symbol'     => $this->str($pi['payment_variable_symbol'] ?? null),
            'description'         => $this->purchaseDescription($pi['items'] ?? []),
            'partner'             => $this->partner($pi['vendor_company_name'] ?? null, $pi['vendor_ic'] ?? null, $pi['vendor_dic'] ?? null),
            'dates'               => $this->dates([
                'Vystaveno'          => $pi['issue_date'] ?? null,
                'DUZP'               => $pi['tax_date'] ?? null,
                'Splatnost'          => $pi['due_date'] ?? null,
            ]),
            'currency'            => $currency,
            'amounts'             => $amounts,
            'state'               => (string) $pi['status'] === 'cancelled' ? 'Stornováno' : null,
            'payments'            => $this->purchasePayments($supplierId, $id, $pi, $currency),
            'accruals'            => $this->accruals->forPurchaseInvoice($supplierId, $pi),
            'entries'             => $this->purchaseEntries($supplierId, $id),
        ];
    }

    /**
     * Zápisy přijaté faktury včetně skupiny zaúčtování a u zálohy i jejích úhrad.
     *
     * Úhrada zálohy z banky nebo pokladny se tiskne vždy, i u převzaté zálohy s vlastními
     * zápisy: je to jiný účetní případ téhož dokladu. Konečná faktura (pak jen poznámka
     * s číslem jejího zápisu) se přidá jen záloze bez platného vlastního zápisu; stornované
     * zápisy a koncepty se nepočítají. validOnly se tu volá nad vlastními zápisy a v build()
     * znovu nad výsledkem; dotazů je konstantní počet, předávat mezivýsledek nestojí za to.
     *
     * @return list<array<string,mixed>>
     */
    private function purchaseEntries(int $supplierId, int $id): array
    {
        $isAdvance = static fn (array $e): bool => in_array($e['relation'] ?? null, ['advance_payment', 'advance_final'], true);
        $mine = [
            ...array_filter($this->entries->forSource($supplierId, 'purchase_invoice', $id), static fn (array $e): bool => !$isAdvance($e)),
            ...$this->entries->groupOwned($supplierId, 'purchase_invoice', $id),
        ];
        $advance = $this->entries->purchaseAdvanceEntries($supplierId, $id);
        if ($advance === []) {
            return array_values($mine);
        }
        $hasOwn = $this->entries->validOnly($supplierId, array_values($mine)) !== [];
        return [...array_values($mine), ...array_filter(
            $advance,
            static fn (array $e): bool => $e['relation'] === 'advance_payment' || !$hasOwn,
        )];
    }

    /** @return array<string,mixed> */
    private function internalDocument(int $supplierId, int $id): array
    {
        $doc = $this->internalDocuments->find($supplierId, $id);
        if ($doc === null) {
            throw new AccountingDocumentNotFound();
        }
        $partner = $doc['partner_id'] !== null ? $this->client($supplierId, (int) $doc['partner_id']) : null;
        return [
            'title'               => 'Interní doklad',
            'subtitle'            => self::INTERNAL_KINDS[(string) $doc['kind']] ?? null,
            'our_number'          => $this->str($doc['document_no'] ?? null),
            'counterparty_number' => null,
            'variable_symbol'     => null,
            'description'         => $this->str($doc['title'] ?? null),
            'note'                => $this->str($doc['note'] ?? null),
            'partner'             => $partner ?? $this->partner($doc['partner_name'] ?? null, null, null),
            'dates'               => $this->dates([
                'Datum dokladu'           => $doc['document_date'] ?? null,
                'Datum účetního případu'  => $doc['entry_date'] ?? null,
            ]),
            'currency'            => 'CZK',
            'amounts'             => [['label' => 'Částka', 'amount' => (float) $doc['amount'], 'strong' => true]],
            'state'               => (string) $doc['status'] === 'reversed'
                ? 'Stornováno' . ($this->str($doc['reversal_reason'] ?? null) !== null ? ': ' . $doc['reversal_reason'] : '')
                : null,
            'payments'            => null,
            'entries'             => $this->entries->forEntryIds(
                $supplierId,
                [$doc['journal_entry_id'] ?? null, $doc['reversal_entry_id'] ?? null],
            ),
        ];
    }

    /** @return array<string,mixed> */
    private function cashDocument(int $supplierId, int $id): array
    {
        try {
            $doc = $this->cashDocuments->get($supplierId, $id);
        } catch (CashException) {
            throw new AccountingDocumentNotFound();
        }
        $isIn = (string) $doc['doc_type'] === 'in';
        $currency = (string) ($doc['currency_code'] ?? 'CZK');
        $amounts = [['label' => 'Částka', 'amount' => (float) $doc['total_amount'], 'strong' => true]];
        if ($doc['amount_foreign'] !== null && $currency !== 'CZK') {
            $amounts = [
                ['label' => 'Částka v ' . $currency, 'amount' => (float) $doc['amount_foreign'], 'currency' => $currency],
                ['label' => 'Kurz', 'amount' => (float) $doc['fx_rate'], 'format' => 'rate'],
                ['label' => 'Částka v CZK', 'amount' => (float) $doc['total_amount'], 'strong' => true],
            ];
        }
        $pays = $doc['purchase_invoice_number'] ?? $doc['invoice_number'] ?? null;
        $register = is_array($doc['register'] ?? null) ? $doc['register'] : null;
        return [
            'title'               => $isIn ? 'Příjmový pokladní doklad' : 'Výdajový pokladní doklad',
            'subtitle'            => $register !== null ? 'Pokladna ' . $register['name'] . ' (' . $register['account_code'] . ')' : null,
            'our_number'          => $this->str($doc['doc_number'] ?? null),
            'counterparty_number' => null,
            'variable_symbol'     => null,
            'description'         => $this->str($doc['description'] ?? null),
            'note'                => $pays !== null ? 'Úhrada dokladu ' . $pays : null,
            'partner'             => $this->partner($doc['partner_name'] ?? null, $doc['partner_ic'] ?? null, $doc['partner_dic'] ?? null),
            'dates'               => $this->dates([
                'Vystaveno' => $doc['issue_date'] ?? null,
                'DUZP'      => $doc['tax_date'] ?? null,
            ]),
            'currency'            => 'CZK',
            'amounts'             => $amounts,
            'state'               => (string) $doc['status'] === 'reversed' ? 'Stornováno' : null,
            'payments'            => null,
            'entries'             => $this->entries->forSource($supplierId, 'cash', $id),
        ];
    }

    /** @return array<string,mixed> */
    private function otherItem(int $supplierId, int $id): array
    {
        $item = $this->otherItems->find($supplierId, $id);
        if ($item === null) {
            throw new AccountingDocumentNotFound();
        }
        $currency = (string) ($item['currency'] ?? 'CZK');
        $amounts = [['label' => 'Částka', 'amount' => (float) $item['amount'], 'strong' => $currency === 'CZK']];
        // Položka v cizí měně nemusí mít kurz ani částku v Kč (DocumentAccruals s tím počítá);
        // nulu by strana tiskla jako skutečný kurz a částku.
        if ($currency !== 'CZK' && $item['exchange_rate'] !== null && (float) $item['exchange_rate'] > 0.0) {
            $amounts[] = ['label' => 'Kurz', 'amount' => (float) $item['exchange_rate'], 'format' => 'rate'];
        }
        if ($currency !== 'CZK' && $item['amount_czk'] !== null) {
            $amounts[] = ['label' => 'Částka v CZK', 'amount' => (float) $item['amount_czk'], 'strong' => true, 'currency' => 'CZK'];
        }
        $partner = $item['partner_id'] !== null ? $this->client($supplierId, (int) $item['partner_id']) : null;
        $title = (string) $item['side'] === 'receivable' ? 'Ostatní pohledávka' : 'Ostatní závazek';

        // Stejně jako „Uhrazeno" v OtherItemRepository: jistina nestornovaných úhrad;
        // úrok a poplatek se jen připíšou k odkazu.
        $allocations = $this->otherItemService->allocations($supplierId, $id);
        $statementNumbers = $this->statementNumbers($supplierId, array_column($allocations, 'bank_statement_id'));
        $rows = [];
        foreach ($allocations as $a) {
            if ($a['reversed_on'] !== null) {
                continue;
            }
            $extra = (float) $a['interest_amount'] + (float) $a['fee_amount'];
            // Kanály jako v detailu položky (OtherItemDetail): banka, pokladna, zápočet
            // (OtherItemOffsetService: alokace v deníku, odkaz = číslo zápisu zápočtu).
            [$channel, $reference] = match (true) {
                $a['bank_transaction_id'] !== null   => ['Banka', $a['bank_statement_id'] !== null
                    ? 'výpis ' . ($statementNumbers[(int) $a['bank_statement_id']] ?? '#' . $a['bank_statement_id']) : null],
                $a['cash_document_id'] !== null      => ['Pokladna', $this->str($a['cash_doc_number'] ?? null)],
                $a['journal_allocation_id'] !== null => ['Zápočet', $this->str($a['offset_document_no'] ?? null)],
                default                              => ['Úhrada', null],
            };
            if ($extra !== 0.0) {
                $reference = trim(($reference ?? '') . ' + úrok a poplatky ' . number_format($extra, 2, ',', ' '));
            }
            $rows[] = [
                'date'      => (string) $a['payment_on'],
                'channel'   => $channel,
                'reference' => $reference,
                'amount'    => (float) $a['amount'],
            ];
        }
        if ((float) $item['settled_outside_amount'] !== 0.0) {
            $rows[] = ['date' => null, 'channel' => 'Mimo evidenci', 'reference' => null,
                'amount' => (float) $item['settled_outside_amount']];
        }

        return [
            'title'               => $title,
            'subtitle'            => $this->str($item['kind_name'] ?? null),
            'our_number'          => $this->str($item['document_no'] ?? null),
            'counterparty_number' => null,
            'variable_symbol'     => $this->str($item['variable_symbol'] ?? null),
            'description'         => $this->str($item['title'] ?? null),
            'note'                => $this->str($item['note'] ?? null),
            'partner'             => $partner ?? $this->partner($item['partner_name'] ?? null, null, null),
            'dates'               => $this->dates([
                'Vystaveno'               => $item['issued_on'] ?? null,
                'Datum účetního případu'  => $item['accounting_on'] ?? null,
                'Splatnost'               => $item['due_on'] ?? null,
            ]),
            'currency'            => $currency,
            'amounts'             => $amounts,
            'state'               => in_array((string) $item['status'], ['reversed', 'cancelled'], true) ? 'Stornováno' : null,
            'accruals'            => $this->accruals->forOtherItem($supplierId, $item),
            'payments'            => [
                'currency'  => $currency,
                'rows'      => $rows,
                'paid'      => (float) $item['paid_amount'],
                'remaining' => (float) $item['remaining_amount'],
            ],
            // Položka převzatá ze zůstatku vlastní zápis nemá, předpis leží v řádku zápisu původu.
            'entries'             => $this->entries->forSource($supplierId, 'other_item', $id)
                ?: $this->entries->otherItemOrigin($supplierId, $id),
            'origin_mismatch'     => false,
        ];
    }

    private const PURCHASE_CHANNELS = [
        'bank' => 'Banka', 'cash' => 'Pokladna', 'offset' => 'Zápočtová dohoda',
        'settlement' => 'Zápočet proti účtu', 'credit_note' => 'Zápočet dobropisu',
        'credit_note_applied' => 'Započteno na fakturu', 'outside' => 'Mimo evidenci',
    ];

    /**
     * Úhrady přijaté faktury po řádcích ze stejných kanálů a ve stejné měně jako součet
     * „Uhrazeno" ({@see PurchaseInvoiceRepository::settlementRows()} nad `PurchaseSettledExpr`).
     * Rozdíl proti `paidAmount()` mají jen jeho zvláštní případy: daňový doklad k platbě
     * (uhrazený zálohou) a doklad ručně označený jako uhrazený bez evidované úhrady.
     *
     * @param array<string,mixed> $pi
     * @return array<string,mixed>
     */
    private function purchasePayments(int $supplierId, int $id, array $pi, string $currency): array
    {
        // Zvláštní případy PurchaseSettledExpr::paidAmount(), rozhodnuté stejně jako tam (settled()
        // v SQL): DDKP je uhrazený zálohou a doklad `paid` bez úhrady má „Uhrazeno" = amount_to_pay.
        $settled = $this->purchaseInvoices->settledAmount($id, $supplierId);
        $isDdkp = (string) $pi['document_kind'] === 'tax_document';
        $paid = (float) $pi['paid_amount'];
        $rows = self::paymentRows(
            $this->purchaseInvoices->settlementRows($id, $supplierId),
            $paid,
            $isDdkp,
            !$isDdkp && (string) $pi['status'] === 'paid' && abs($settled) < 0.005,
        );
        return [
            'currency'  => $currency,
            'rows'      => $rows,
            'advance'   => (float) $pi['advance_paid_amount'],
            'paid'      => $paid,
            'remaining' => (float) $pi['remaining_amount'],
        ];
    }

    /**
     * Řádky úhrad pro tisk z řádků {@see PurchaseInvoiceRepository::settlementRows()}.
     *
     * Zápočet dobropisu na fakturu (`credit_note_applied`) zvedá „Uhrazeno" dobropisu jen
     * ve zvláštním případu „paid bez úhrady" (PurchaseSettledExpr::paidAmount()); jinde se
     * vynechá. Rozdíl proti `$paid` dostane vlastní řádek: u DDKP „Uhrazeno zálohou", u dokladu
     * `paid` bez úhrady „Označeno jako uhrazené bez úhrady". Jinak by rozdíl znamenal, že
     * settled() má kanál, který settlementRows() nezná; nesmí se tiše ztratit. Další klíče řádku
     * ({@see PurchaseInvoiceRepository::settlementRowsFor()}) projdou beze změny.
     *
     * @param list<array{channel:string, date:?string, reference:?string, amount:float}> $raw
     * @return list<array<string,mixed>> date, channel (popisek), reference, amount a další klíče vstupu
     */
    public static function paymentRows(array $raw, float $paid, bool $isDdkp, bool $paidWithoutSettlement): array
    {
        if (!$paidWithoutSettlement) {
            $raw = array_values(array_filter($raw, static fn (array $r): bool => $r['channel'] !== 'credit_note_applied'));
        }
        $rows = array_map(static fn (array $r): array => [
            'date'      => $r['date'],
            'channel'   => self::PURCHASE_CHANNELS[$r['channel']] ?? $r['channel'],
            'reference' => $r['reference'],
            'amount'    => $r['amount'],
        ] + $r, $raw);
        $rest = round($paid - array_sum(array_column($rows, 'amount')), 2);
        if (abs($rest) >= 0.01) {
            $rows[] = ['date' => null, 'reference' => null, 'amount' => $rest, 'channel' => match (true) {
                $isDdkp                => 'Uhrazeno zálohou',
                $paidWithoutSettlement => 'Označeno jako uhrazené bez úhrady',
                default                => 'Nevysvětlený rozdíl proti stavu úhrad',
            }];
        }
        return $rows;
    }

    /**
     * Rozpady řádků po typech s procentem a dílem částky v haléřích. Díly počítá
     * {@see DimensionSplitAllocation::linePartsSql()} v SQL nad DECIMAL, tedy tatáž čísla jako
     * v sestavách po dimenzi; součet dílů dává částku řádku. Pořadí hodnot je pořadí, ve kterém
     * dostávají zbytek po zaokrouhlení (větší podíl, pak nižší id hodnoty).
     *
     * @param list<int> $lineIds
     * @param array<int,float> $partialAmounts
     * @return array<int,array<int,list<array{value_id:int, share:string, cents:int}>>> řádek => typ => díly
     */
    private function lineSplitParts(int $supplierId, array $lineIds, array $partialAmounts): array
    {
        [$sql, $params] = DimensionSplitAllocation::linePartsSql($supplierId, $lineIds, $partialAmounts);
        if ($params === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['line_id']][(int) $r['type_id']][] = [
                'value_id' => (int) $r['value_id'],
                'share'    => str_replace('.', ',', (string) round((float) $r['share'] * 100, 2)),
                'cents'    => (int) round((float) $r['amount'] * 100),
            ];
        }
        return $out;
    }

    /**
     * Zápisy do podoby pro tisk: strana MD/D, částka se znaménkem (červené storno
     * záporně), dimenze jako dvojice `type` a `value` v pořadí typů a součty MD a D.
     *
     * @param list<array<string,mixed>> $entries
     * @return list<array<string,mixed>>
     */
    private function entryBlocks(int $supplierId, array $entries): array
    {
        if ($entries === []) {
            return [];
        }
        $valueIds = [];
        $lineIds = [];
        $partialAmounts = [];
        foreach ($entries as $entry) {
            foreach ($entry['lines'] as $line) {
                array_push($valueIds, ...array_values($line['dimensions']));
                $lineId = (int) $line['id'];
                $lineIds[] = $lineId;
                if (!empty($entry['partial'])) {
                    $partialAmounts[$lineId] = (float) $line['amount'];
                }
            }
        }
        // Typ s rozpadem nemá na řádku jedinou hodnotu, jeho hodnoty jsou jen v rozpadu.
        $splits = $this->lineSplitParts($supplierId, $lineIds, $partialAmounts);
        foreach ($splits as $byType) {
            foreach ($byType as $parts) {
                array_push($valueIds, ...array_column($parts, 'value_id'));
            }
        }
        $typeNames = [];
        $typeOrder = [];
        $valueLabels = [];
        if ($valueIds !== []) {
            // listTypes řadí typy skupiny před vlastními typy firmy, uvnitř podle sort_order; v tom pořadí se dimenze tisknou na každém řádku.
            foreach ($this->dimensions->listTypes($supplierId) as $t) {
                $typeNames[(int) $t['id']] = (string) $t['name'];
                $typeOrder[(int) $t['id']] = count($typeOrder);
            }
            // Popisky po typech (fullAll): systémová hodnota, jejíž název je popiskem jiné hodnoty téhož typu,
            // dostane kód. Porovnává se s celým typem včetně podřízených a vyřazených hodnot, ne jen
            // s hodnotami dokladu, aby měla hodnota na každém dokladu stejný popisek.
            $byType = [];
            $systemTypes = [];
            $systemNames = [];
            foreach ($this->dimensions->valuesByIds($supplierId, array_values(array_unique($valueIds))) as $vid => $v) {
                $byType[(int) $v['type_id']][(int) $vid] = $v;
                if ((string) ($v['semantic_key'] ?? '') !== '') {
                    $systemTypes[] = (int) $v['type_id'];
                    $systemNames[] = trim((string) $v['name']);
                }
            }
            foreach ($this->dimensions->valuesWithLabels($supplierId, $systemTypes, $systemNames) as $vid => $v) {
                $byType[(int) $v['type_id']][(int) $vid] ??= $v;
            }
            foreach ($byType as $values) {
                $valueLabels += DimensionValueLabel::fullAll($values);
            }
        }

        $out = [];
        foreach ($entries as $entry) {
            $debit = 0.0;
            $credit = 0.0;
            $lines = [];
            foreach ($entry['lines'] as $line) {
                $amount = $line['is_red_storno'] ? -(float) $line['amount'] : (float) $line['amount'];
                if ($line['side'] === 'debit') {
                    $debit += $amount;
                } else {
                    $credit += $amount;
                }
                // Rozpad přebíjí jedinou hodnotu téhož typu (jako DimensionStamper::expandSplits a sestavy).
                $lineDims = ($splits[(int) $line['id']] ?? []) + $line['dimensions'];
                uksort($lineDims, static fn (int $a, int $b): int => ($typeOrder[$a] ?? PHP_INT_MAX) <=> ($typeOrder[$b] ?? PHP_INT_MAX) ?: $a <=> $b);
                $dims = [];
                foreach ($lineDims as $typeId => $value) {
                    $type = $typeNames[(int) $typeId] ?? '?';
                    $dims[] = is_array($value)
                        ? ['type' => $type, 'parts' => array_map(static fn (array $p): array => [
                            'label'  => $valueLabels[$p['value_id']] ?? ('#' . $p['value_id']),
                            'share'  => $p['share'],
                            // Díl je z kladné částky řádku, červené storno obrací znaménko až nad ním.
                            'amount' => ($line['is_red_storno'] ? -$p['cents'] : $p['cents']) / 100.0,
                        ], $value)]
                        : ['type' => $type, 'value' => $valueLabels[(int) $value] ?? ('#' . $value)];
                }
                $lines[] = [
                    'side'         => $line['side'] === 'debit' ? 'MD' : 'D',
                    'account_code' => (string) ($line['account_code'] ?? ''),
                    'account_name' => (string) ($line['account_name'] ?? ''),
                    'text'         => $this->str($line['line_text'] ?? null),
                    'amount'       => $amount,
                    'dimensions'   => $dims,
                ];
            }
            $out[] = [
                'document_no' => (string) ($entry['document_no'] ?? ''),
                'entry_date'  => (string) $entry['entry_date'],
                'description' => $this->str($entry['description'] ?? null),
                'posted'      => $entry['posted_at'] !== null,
                'label'       => match (true) {
                    $entry['relation'] === 'other_item_origin' => 'Předpis v zápisu původu (převzato ze zůstatku)',
                    isset($entry['corrects_document_no'])      => 'Přeúčtování dvojice zápisu ' . $entry['corrects_document_no'],
                    $entry['relation'] === 'advance_payment' => 'Úhrada zálohy',
                    default                                  => null,
                },
                'lines'       => $lines,
                'shared_with' => $entry['shared_with'] ?? [],
                // Výřez řádků (zápis původu) nemá vyrovnané strany, součty by mátly.
                'partial'     => !empty($entry['partial']),
                'debit'       => round($debit, 2),
                'credit'      => round($credit, 2),
            ];
        }
        return $out;
    }

    /**
     * Čísla výpisů, jak je zná banka (`statement_number`); bez něj interní id.
     *
     * @param list<int|null> $ids
     * @return array<int,string>
     */
    private function statementNumbers(int $supplierId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, statement_number FROM bank_statements
              WHERE supplier_id = ? AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
                AND statement_number IS NOT NULL AND statement_number <> ''"
        );
        $stmt->execute([$supplierId, ...$ids]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['id']] = (string) $r['statement_number'];
        }
        return $out;
    }

    /** @param list<array<string,mixed>> $items */
    private function purchaseDescription(array $items): ?string
    {
        $names = array_values(array_filter(array_map(
            fn (array $i): ?string => $this->str($i['description'] ?? null),
            $items,
        )));
        if ($names === []) {
            return null;
        }
        $text = implode(', ', array_slice($names, 0, 3));
        return count($names) > 3 ? $text . ' a další (' . (count($names) - 3) . ')' : $text;
    }

    /**
     * @param array<string,mixed> $labelled popisek => datum
     * @return list<array{label:string, date:string}>
     */
    private function dates(array $labelled): array
    {
        $out = [];
        foreach ($labelled as $label => $date) {
            if ($this->str($date) !== null) {
                $out[] = ['label' => (string) $label, 'date' => substr((string) $date, 0, 10)];
            }
        }
        return $out;
    }

    /** @return array{name:string, ic:?string, dic:?string}|null */
    private function partner(mixed $name, mixed $ic, mixed $dic): ?array
    {
        $name = $this->str($name);
        return $name === null ? null : ['name' => $name, 'ic' => $this->str($ic), 'dic' => $this->str($dic)];
    }

    /** @return array{name:string, ic:?string, dic:?string}|null */
    private function client(int $supplierId, int $clientId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(NULLIF(company_name, ''), TRIM(CONCAT_WS(' ', first_name, last_name))) AS name, ic, dic
               FROM clients WHERE id = ? AND supplier_id = ?"
        );
        $stmt->execute([$clientId, $supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $this->partner($row['name'], $row['ic'], $row['dic']);
    }

    /** @return array{name:string, ic:?string, dic:?string} */
    private function company(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT company_name, ic, dic FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        return ['name' => (string) ($row['company_name'] ?? ''), 'ic' => $this->str($row['ic'] ?? null), 'dic' => $this->str($row['dic'] ?? null)];
    }

    private function str(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $s = trim((string) $value);
        return $s === '' ? null : $s;
    }
}
