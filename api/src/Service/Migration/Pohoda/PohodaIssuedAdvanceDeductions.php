<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Pohoda;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AdvanceDeductionRepository;
use MyInvoice\Repository\SaldoRepository;
use PDO;

/**
 * Čerpání přijatých záloh (proforem na 324) vydanými konečnými fakturami převzatými
 * z POHODY (`invoice_advance_deductions`, zdroj `import`). POHODA čerpání vede jen řádkem
 * zápisu faktury na zálohovém účtu (324 MD), bez vazby na zálohu. Pravidlo přiřazení
 * sdílí převod ({@see DocumentLinker}) i opravný nástroj
 * ({@see PohodaIssuedAdvanceDeductionRepair}):
 *
 *   1. párovací symbol řádku zápisu faktury shodný s číslicemi variabilního symbolu zálohy
 *      (POHODA páruje čerpání symbolem zálohy), u více záloh se stejným symbolem od nejstarší,
 *   2. číslo zálohy (nebo jejího daňového dokladu k platbě) v textu položky konečné faktury,
 *      typicky odpočtový řádek „Odpočet zálohy 25V110016" ({@see InvoiceImporter}), v pořadí
 *      položek,
 *   3. jen faktura, které symbol ani text nic neříkají: zálohy téhož odběratele od nejstarší.
 * Všechny tři kroky berou jen zálohu téhož odběratele vystavenou nejpozději k DUZP konečné
 * faktury (bez DUZP k datu vystavení). Odkaz textem nebo symbolem připouští i zálohu
 * vystavenou mezi DUZP a vystavením faktury: doklad může uvádět jen to, co v den vystavení
 * existuje. Zálohu vystavenou až po faktuře nečerpá nic.
 *
 * Kroky 1 a 2 se provedou pro všechny faktury dřív než krok 3, takže faktura s dřívějším
 * datem nevyčerpá podle data zálohu, kterou výslovně odečítá pozdější faktura.
 *
 * Zůstatek zálohy je její otevřená částka v saldokontu 324 ({@see SaldoRepository::openItems()},
 * stejně jako párování převodu Money S3): přijatá úhrada zaúčtovaná na 324 snížená o čerpání
 * navázanými doklady, po dvojicích i odpočtovými řádky. Záloha, kterou saldokonto nevede jako
 * otevřenou (vyrovnaná v deníku převodu, z doby před převodem, nezaúčtovaná úhrada), se
 * nečerpá nikdy a čerpá se nejvýš do otevřené částky; přečerpat zálohu tak nejde. Odkaz
 * v textu na takovou zálohu znamená „už vyrovnáno" ({@see UNMATCHED_SETTLED}), faktura se
 * pak podle data nedoplňuje.
 */
final class PohodaIssuedAdvanceDeductions
{
    public const METHOD_SYMBOL = 'symbol';
    public const METHOD_TEXT = 'text';
    public const METHOD_DATE = 'date';

    public const UNMATCHED_SYMBOL = 'symbol';
    public const UNMATCHED_TEXT = 'text';
    public const UNMATCHED_DATE = 'date';
    /** Faktura odkazuje na zálohu, kterou saldokonto už vede jako vyrovnanou. */
    public const UNMATCHED_SETTLED = 'settled';

    private const EPSILON = 0.005;

    public function __construct(private readonly Connection $db) {}

    /**
     * Návrh čerpání pro firmu.
     *
     * `$finalIds = null`: konečné faktury bez jakéhokoli čerpání po dvojicích (převod),
     * potřeba = strana čerpání zápisů faktury na 324. Jinak jen zadané faktury a potřeba
     * z `$needs` (opravný nástroj ji bere ze služby čerpání). `$capacity` = zůstatky záloh
     * (bez něj {@see capacities()}); opravný nástroj je měří bez čerpání, které přepočítává.
     * `$skipFinal` vyřadí fakturu (rok mimo převod).
     *
     * @param list<int>|null $finalIds
     * @param array<int,float>|null $needs
     * @param (callable(array<string,mixed>):bool)|null $skipFinal
     * @param array<int,float>|null $capacity
     * @return array{advances:array<int,array<string,mixed>>, finals:list<array<string,mixed>>,
     *               deductions:array<int,array<int,float>>, methods:array<int,array<int,string>>,
     *               unmatched:array<int,array{amount:float,reason:string}>}
     */
    public function plan(int $supplierId, ?array $finalIds = null, ?array $needs = null, ?callable $skipFinal = null, ?array $capacity = null): array
    {
        $advances = $this->advances($supplierId, $capacity ?? $this->capacities($supplierId));
        if ($advances === [] || $finalIds === []) {
            return ['advances' => $advances, 'finals' => [], 'deductions' => [], 'methods' => [], 'unmatched' => []];
        }
        $finals = $this->finals($supplierId, $finalIds);
        if ($needs !== null) {
            foreach ($finals as $i => $f) {
                $finals[$i]['need'] = round(max(0.0, $needs[$f['id']] ?? 0.0), 2);
            }
        }
        if ($skipFinal !== null) {
            $finals = array_values(array_filter($finals, static fn (array $f): bool => !$skipFinal($f)));
        }
        $index = $this->numberIndex($supplierId, $advances);
        $texts = $this->itemTexts(array_column($finals, 'id'));
        foreach ($finals as $i => $f) {
            $finals[$i]['refs'] = self::textRefs($texts[$f['id']] ?? [], $index[$f['client']] ?? []);
        }
        return ['advances' => $advances, 'finals' => $finals] + self::allocate($advances, $finals);
    }

    /**
     * Otevřené částky záloh v saldokontu 324 (záloha => Kč). Záloha, kterou saldokonto
     * nevede jako otevřenou, ve výsledku není.
     *
     * @return array<int,float>
     */
    public function capacities(int $supplierId): array
    {
        $saldo = new SaldoRepository($this->db);
        $account = $saldo->resolveAccount($supplierId, '324');
        if ($account === null) {
            return [];
        }
        $out = [];
        foreach ($saldo->openItems($supplierId, (int) $account['id'], AdvanceDeductionRepository::ANY_DATE, '324') as $item) {
            if ($item['doc_type'] !== 'invoice') {
                continue;
            }
            // Přijatá záloha je na 324 dal - saldokonto ji vede se záporným znaménkem.
            $remaining = -SaldoRepository::settlementAmounts((float) $item['booked_signed'], (float) $item['paid_ratio'])['remaining'];
            if ($remaining >= 0.01) {
                $out[(int) $item['doc_id']] = round($remaining, 2);
            }
        }
        return $out;
    }

    /**
     * Které z faktur mají stranu čerpání na 324 v zápisech, se kterými pravidlo počítá.
     *
     * @param list<int> $finalIds
     * @return list<int>
     */
    public function finalIdsWithDeductionSide(int $supplierId, array $finalIds): array
    {
        return $finalIds === [] ? [] : array_column($this->finals($supplierId, $finalIds), 'id');
    }

    /**
     * Přiřazení čerpání zálohám. Čistá funkce, pořadí výsledku je stabilní.
     *
     * @param array<int,array{client:int, date:string, left:float, number?:string}> $advances podle id, vzestupně podle data vystavení
     * @param list<array{id:int, client:int, entry_date:string, tax_date:?string, issue_date:string, need:float,
     *                   symbols?:list<array{symbol:string,amount:float}>, refs?:list<int>}> $finals
     * @return array{deductions:array<int,array<int,float>>, methods:array<int,array<int,string>>,
     *               unmatched:array<int,array{amount:float,reason:string}>}
     */
    public static function allocate(array $advances, array $finals): array
    {
        usort($finals, static fn (array $a, array $b): int => [$a['entry_date'], $a['id']] <=> [$b['entry_date'], $b['id']]);
        $left = [];
        $bySymbol = [];
        $byClient = [];
        foreach ($advances as $id => $a) {
            $left[$id] = round((float) $a['left'], 2);
            $digits = self::digits((string) ($a['number'] ?? ''));
            if ($digits !== '') {
                $bySymbol[$digits][] = $id;
            }
            $byClient[(int) $a['client']][] = $id;
        }
        $need = [];
        $out = [];
        $methods = [];
        $explicit = [];
        $take = static function (array $f, int $advanceId, string $method, string $limit) use (&$left, &$need, &$out, &$methods, $advances): void {
            $a = $advances[$advanceId] ?? null;
            if ($a === null || (int) $a['client'] !== (int) $f['client'] || (string) $a['date'] > $limit
                || $need[$f['id']] < 0.01 || $left[$advanceId] < 0.01) {
                return;
            }
            $amount = round(min($need[$f['id']], $left[$advanceId]), 2);
            $left[$advanceId] = round($left[$advanceId] - $amount, 2);
            $need[$f['id']] = round($need[$f['id']] - $amount, 2);
            $out[$f['id']][$advanceId] = round(($out[$f['id']][$advanceId] ?? 0.0) + $amount, 2);
            $methods[$f['id']][$advanceId] ??= $method;
        };
        foreach ($finals as $f) {
            $need[$f['id']] = round(max(0.0, (float) $f['need']), 2);
        }
        // 1) Párovací symbol zálohy na řádku zápisu faktury.
        foreach ($finals as $f) {
            $limit = self::referenceLimit($f);
            foreach ($f['symbols'] ?? [] as $s) {
                $before = $need[$f['id']];
                $lineNeed = round(min((float) $s['amount'], $need[$f['id']]), 2);
                $rest = round($need[$f['id']] - $lineNeed, 2);
                $need[$f['id']] = $lineNeed;
                foreach ($bySymbol[self::digits((string) $s['symbol'])] ?? [] as $advanceId) {
                    $take($f, $advanceId, self::METHOD_SYMBOL, $limit);
                }
                $need[$f['id']] = round($need[$f['id']] + $rest, 2);
                if ($need[$f['id']] < $before - self::EPSILON) {
                    $explicit[$f['id']] = self::UNMATCHED_SYMBOL;
                }
            }
        }
        // 2) Číslo zálohy v textu položek faktury. Záloha bez zůstatku už na začátku je
        //    vyrovnaná jinak (deník, jiné čerpání): odkaz na ni je „už vyrovnáno".
        foreach ($finals as $f) {
            if (($f['refs'] ?? []) === []) {
                continue;
            }
            $settled = array_filter($f['refs'], static fn (int $id): bool => isset($advances[$id]) && (float) $advances[$id]['left'] < 0.01);
            $explicit[$f['id']] = $settled !== [] ? self::UNMATCHED_SETTLED : self::UNMATCHED_TEXT;
            $limit = self::referenceLimit($f);
            foreach ($f['refs'] as $advanceId) {
                $take($f, (int) $advanceId, self::METHOD_TEXT, $limit);
            }
        }
        // 3) Podle data, jen faktura bez odkazu na zálohu.
        foreach ($finals as $f) {
            if (isset($explicit[$f['id']])) {
                continue;
            }
            $limit = self::supplyLimit($f);
            foreach ($byClient[(int) $f['client']] ?? [] as $advanceId) {
                if ($need[$f['id']] < 0.01) {
                    break;
                }
                $take($f, $advanceId, self::METHOD_DATE, $limit);
            }
        }
        $unmatched = [];
        foreach ($finals as $f) {
            if ($need[$f['id']] >= 0.01) {
                $unmatched[$f['id']] = ['amount' => $need[$f['id']], 'reason' => $explicit[$f['id']] ?? self::UNMATCHED_DATE];
            }
        }
        ksort($out);
        ksort($methods);
        ksort($unmatched);
        return ['deductions' => $out, 'methods' => $methods, 'unmatched' => $unmatched];
    }

    /**
     * Zálohy, na které odkazují texty položek (v pořadí výskytu, bez opakování). Bere se jen
     * řádek, který zálohu zmiňuje slovem („záloha", „odpočet") nebo je záporný (odpočtový
     * řádek), a jen celé číslo dokladu: „25V110016" nenajde zálohu „5V11001".
     *
     * @param list<array{text:string, amount:float}> $items položky faktury v pořadí
     * @param array<string,int> $index číslo dokladu (velkými písmeny) => záloha
     * @return list<int>
     */
    public static function textRefs(array $items, array $index): array
    {
        if ($index === []) {
            return [];
        }
        $out = [];
        foreach ($items as $item) {
            $text = (string) $item['text'];
            if ($text === '' || ((float) $item['amount'] >= 0.0 && preg_match('/z[aá]loh|odpo[cč]et|advance/iu', $text) !== 1)) {
                continue;
            }
            if (preg_match_all('/[\p{L}\p{N}](?:[\p{L}\p{N}\/\-]*[\p{L}\p{N}])?/u', mb_strtoupper($text), $m) < 1) {
                continue;
            }
            foreach ($m[0] as $token) {
                $id = $index[$token] ?? null;
                if ($id !== null && !in_array($id, $out, true)) {
                    $out[] = $id;
                }
            }
        }
        return $out;
    }

    /**
     * Zálohy firmy (vzestupně podle data vystavení) se zůstatkem podle `$capacity`.
     *
     * @param array<int,float> $capacity
     * @return array<int,array{client:int, date:string, left:float, number:string}>
     */
    private function advances(int $supplierId, array $capacity): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, client_id, issue_date, varsymbol FROM invoices
              WHERE supplier_id = ? AND invoice_type = 'proforma' AND status NOT IN ('draft', 'cancelled')
              ORDER BY issue_date, id"
        );
        $stmt->execute([$supplierId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['id']] = [
                'client' => (int) $r['client_id'],
                'date'   => (string) $r['issue_date'],
                'left'   => round($capacity[(int) $r['id']] ?? 0.0, 2),
                'number' => (string) $r['varsymbol'],
            ];
        }
        return $out;
    }

    /**
     * Konečné faktury se stranou čerpání na 324 a párovacími symboly jejích řádků.
     *
     * @param list<int>|null $finalIds null = faktury bez čerpání po dvojicích
     * @return list<array{id:int, client:int, entry_date:string, tax_date:?string, issue_date:string, need:float,
     *                    symbols:list<array{symbol:string,amount:float}>}>
     */
    private function finals(int $supplierId, ?array $finalIds): array
    {
        $s = $supplierId;
        $account = "(ca.account_code LIKE '324%' OR COALESCE(pa.account_code, '') LIKE '324%')";
        $scope = $finalIds === null
            ? 'AND NOT EXISTS (SELECT 1 FROM invoice_advance_deductions iad WHERE iad.supplier_id = f.supplier_id AND iad.final_invoice_id = f.id)'
            : 'AND f.id IN (' . implode(',', array_map('intval', $finalIds) ?: [0]) . ')';
        $pdo = $this->db->pdo();
        $finals = [];
        foreach ($pdo->query(
            "SELECT f.id, f.client_id, f.tax_date, f.issue_date, MIN(e.entry_date) AS entry_date, SUM(l.signed_amount) AS debit
               FROM invoices f
               JOIN journal_entries e ON e.supplier_id = f.supplier_id AND e.source_type = 'invoice' AND e.source_id = f.id AND e.reversed_by IS NULL
               JOIN journal_entry_lines l ON l.entry_id = e.id AND l.side = 'debit'
               JOIN chart_of_accounts ca ON ca.id = l.account_id LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
              WHERE f.supplier_id = {$s} AND f.invoice_type = 'invoice' AND f.parent_invoice_id IS NULL
                AND f.status NOT IN ('draft', 'cancelled') AND {$account} {$scope}
              GROUP BY f.id, f.client_id, f.tax_date, f.issue_date
              ORDER BY entry_date, f.id"
        )->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $finals[(int) $r['id']] = [
                'id'         => (int) $r['id'],
                'client'     => (int) $r['client_id'],
                'entry_date' => (string) $r['entry_date'],
                'tax_date'   => $r['tax_date'] !== null ? (string) $r['tax_date'] : null,
                'issue_date' => (string) $r['issue_date'],
                'need'       => round((float) $r['debit'], 2),
                'symbols'    => [],
            ];
        }
        if ($finals === []) {
            return [];
        }
        foreach ($pdo->query(
            "SELECT f.id, p.pairing_symbol, SUM(l.signed_amount) AS amount
               FROM invoices f
               JOIN journal_entries e ON e.supplier_id = f.supplier_id AND e.source_type = 'invoice' AND e.source_id = f.id AND e.reversed_by IS NULL
               JOIN journal_entry_lines l ON l.entry_id = e.id AND l.side = 'debit'
               JOIN journal_line_pairing p ON p.supplier_id = l.supplier_id AND p.entry_id = l.entry_id AND p.line_no = l.line_no
               JOIN chart_of_accounts ca ON ca.id = l.account_id LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
              WHERE f.supplier_id = {$s} AND f.id IN (" . implode(',', array_keys($finals)) . ") AND {$account}
              GROUP BY f.id, p.pairing_symbol
              ORDER BY f.id, MIN(l.line_no)"
        )->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $finals[(int) $r['id']]['symbols'][] = ['symbol' => (string) $r['pairing_symbol'], 'amount' => round((float) $r['amount'], 2)];
        }
        return array_values($finals);
    }

    /**
     * Čísla záloh a jejich daňových dokladů k platbě po odběratelích (velkými písmeny).
     *
     * @param array<int,array{client:int, number:string}> $advances
     * @return array<int,array<string,int>>
     */
    private function numberIndex(int $supplierId, array $advances): array
    {
        $out = [];
        foreach ($advances as $id => $a) {
            $no = mb_strtoupper(trim($a['number']));
            if ($no !== '') {
                $out[$a['client']][$no] ??= $id;
            }
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT varsymbol, parent_invoice_id FROM invoices
              WHERE supplier_id = ? AND invoice_type = 'tax_document' AND parent_invoice_id IS NOT NULL
                AND status NOT IN ('draft', 'cancelled')"
        );
        $stmt->execute([$supplierId]);
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$no, $parent]) {
            $parent = (int) $parent;
            $no = mb_strtoupper(trim((string) $no));
            if ($no !== '' && isset($advances[$parent])) {
                $out[$advances[$parent]['client']][$no] ??= $parent;
            }
        }
        return $out;
    }

    /**
     * @param list<int> $finalIds
     * @return array<int,list<array{text:string, amount:float}>>
     */
    private function itemTexts(array $finalIds): array
    {
        $out = [];
        foreach (array_chunk($finalIds, 500) as $chunk) {
            $stmt = $this->db->pdo()->query(
                'SELECT invoice_id, description, total_with_vat FROM invoice_items
                  WHERE invoice_id IN (' . implode(',', array_map('intval', $chunk)) . ')
                  ORDER BY invoice_id, order_index, id'
            );
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$id, $text, $amount]) {
                if ($text !== null && trim((string) $text) !== '') {
                    $out[(int) $id][] = ['text' => (string) $text, 'amount' => (float) $amount];
                }
            }
        }
        return $out;
    }

    /** Nejpozdější vystavení zálohy, kterou faktura smí čerpat podle data: DUZP, bez něj vystavení. */
    private static function supplyLimit(array $final): string
    {
        return (string) ($final['tax_date'] ?? $final['issue_date']);
    }

    /** Nejpozdější vystavení zálohy, na kterou faktura smí odkazovat: pozdější z DUZP a vystavení. */
    private static function referenceLimit(array $final): string
    {
        return max(self::supplyLimit($final), (string) $final['issue_date']);
    }

    private static function digits(string $symbol): string
    {
        return preg_replace('/\D+/', '', $symbol) ?? '';
    }
}
