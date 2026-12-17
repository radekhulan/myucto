<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Pohoda;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\AdvanceDeductionRepository;
use MyInvoice\Repository\PohodaImportRepository;
use MyInvoice\Repository\SaldoRepository;
use MyInvoice\Service\Accounting\AccountingPeriodStatus;
use MyInvoice\Service\Accounting\AdvanceDeductionService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Vat\FiledVatPeriodLookup;
use PDO;

/**
 * Oprava čerpání přijatých záloh vydanými fakturami převzatými z POHODY.
 *
 * Dřívější převod přiřazoval čerpání (`invoice_advance_deductions`, zdroj `import`) podle
 * data od nejstarší zálohy odběratele se zůstatkem, bez ohledu na číslo zálohy v textu
 * položek konečné faktury a na to, kdy byla záloha vystavena. Saldokonto pak drželo
 * zálohy čerpané nesprávnou fakturou a nové konečné faktury nešlo se skutečně volnou
 * zálohou vystavit (pojistka {@see AdvanceDeductionRepository::assertLinkAllowed()}).
 *
 * Nástroj přepočítá importovaná čerpání konečných faktur převzatých z POHODY stejným
 * pravidlem jako převod ({@see PohodaIssuedAdvanceDeductions}) a nahradí jen čerpání
 * faktur, u kterých se výsledek liší. Potřeba faktury = její dosavadní importované čerpání
 * plus nepřiřazená strana čerpání podle služby čerpání ({@see AdvanceDeductionService::importState()}).
 * Beze změny zůstává:
 *   - čerpání zadané v saldokontu (zdroj `saldo`) a čerpání z jiných převodů: snižuje
 *     zůstatek zálohy i potřebu faktury, nemění se,
 *   - faktura bez zaúčtované strany čerpání v Kč (cizí měna, nezaúčtovaná) a faktura
 *     v uzavřeném účetním období (bez `$includeClosed`): čerpání se ponechá a dál snižuje
 *     zůstatek svých záloh.
 * Zůstatek zálohy je její otevřená částka v saldokontu 324 bez přepočítávaných čerpání
 * ({@see PohodaIssuedAdvanceDeductions::capacities()}): záloha vyrovnaná v deníku převodu nebo
 * jiným čerpáním se znovu nečerpá. Změna, po které by čerpání některé zálohy přepočítávanými
 * fakturami převýšilo tento zůstatek, se nezapíše vůbec (`refused`) a zálohy se vypíšou;
 * přečerpání před změnou se vypíše také.
 *
 * Faktura v období s podaným přiznáním nebo kontrolním hlášením se přepočítá s upozorněním:
 * čerpání po dvojicích nemění deník, DPH ani daňové doklady, jen saldokonto 324.
 *
 * Na čerpání po dvojicích nic uloženého nezávisí: zaúčtování převzaté z POHODY ho nenese,
 * saldokonto 324, sestava nevyúčtovaných záloh, příznak vyúčtované proformy
 * ({@see \MyInvoice\Support\Sql\AdvanceSettledSql}) i pojistky vazby záloh se počítají živě
 * z tabulky; `amount_to_pay` ani stav faktur se z něj neodvozuje. Po změně se proto nic
 * nepřepočítává, kontrolní součty se jen změří znovu.
 *
 * Všechno v jedné transakci (uvnitř cizí transakce pod savepointem). Nanečisto se změny
 * provedou, změří a odvolají, takže i kontrolní součty „po" jsou skutečné. Každá změněná
 * faktura má záznam v auditní stopě.
 */
final class PohodaIssuedAdvanceDeductionRepair
{
    public const AUDIT_ACTION = 'invoice.pohoda_advance_deductions_repaired';
    private const DOC_TYPE = 'invoice';
    private const EPSILON = 0.005;
    private const SAVEPOINT = 'pohoda_advance_deduction_repair';
    private const CAPACITY_SAVEPOINT = 'pohoda_advance_deduction_capacity';

    public function __construct(
        private readonly Connection $db,
        private readonly AdvanceDeductionService $service,
        private readonly AdvanceDeductionRepository $repo,
        private readonly SaldoRepository $saldo,
        private readonly FiledVatPeriodLookup $filed,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @return array{supplier_id:int, committed:bool,
     *               totals:array{before:array<string,float|int>, after:array<string,float|int>},
     *               finals:list<array<string,mixed>>,
     *               delete:list<array{id:int, final_id:int, final_no:string, advance_id:int, advance_no:string, amount:float}>,
     *               insert:list<array{final_id:int, final_no:string, advance_id:int, advance_no:string, amount:float, method:string}>,
     *               unmatched:list<array{final_id:int, final_no:string, amount:float, reason:string}>}
     */
    public function run(int $supplierId, bool $commit, bool $includeClosed = false, ?int $userId = null): array
    {
        $pdo = $this->db->pdo();
        $nested = $pdo->inTransaction();
        $nested ? $pdo->exec('SAVEPOINT ' . self::SAVEPOINT) : $pdo->beginTransaction();
        try {
            $report = $this->repair($supplierId, $includeClosed, $commit ? $userId : null, $commit);
            if ($commit) {
                $nested ? $pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT) : $pdo->commit();
            } else {
                $nested ? $pdo->exec('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT) : $pdo->rollBack();
            }
            $report['committed'] = $commit;
            return $report;
        } catch (\Throwable $e) {
            if (TransactionFailure::rollbackIfAborted($pdo, $e)) {
                throw $e;
            }
            if ($nested) {
                if ($pdo->inTransaction()) {
                    $pdo->exec('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
                }
            } elseif ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return array<string,mixed> */
    private function repair(int $supplierId, bool $includeClosed, ?int $userId, bool $audit): array
    {
        $rows = $this->importedRows($supplierId);
        $before = $this->totals($supplierId);
        $finalIds = array_values(array_unique(array_column($rows, 'final_id')));
        $advanceIds = array_values(array_unique(array_column($rows, 'advance_id')));
        $this->repo->lockDocuments($supplierId, self::DOC_TYPE, [...$finalIds, ...$advanceIds]);

        $byFinal = [];
        foreach ($rows as $r) {
            $byFinal[$r['final_id']][] = $r;
        }
        $state = $finalIds === [] ? [] : $this->service->importState($supplierId, self::DOC_TYPE, $finalIds);
        $posted = $this->repo->postedEntries($supplierId, self::DOC_TYPE, $finalIds);
        $docs = $this->documents($supplierId, $finalIds);

        $finals = [];
        $skip = [];
        $needs = [];
        foreach ($finalIds as $id) {
            $imported = round(array_sum(array_column($byFinal[$id], 'amount')), 2);
            $s = $state[$id] ?? null;
            $period = $posted[$id]['period_status'] ?? null;
            $filed = isset($docs[$id]) ? $this->filed->describe($supplierId, (string) ($docs[$id]['tax_date'] ?? $docs[$id]['issue_date'])) : null;
            $finals[$id] = [
                'final_id'  => $id,
                'final_no'  => $docs[$id]['doc_no'] ?? '#' . $id,
                'tax_date'  => $docs[$id]['tax_date'] ?? null,
                'status'    => 'unchanged',
                'reason'    => null,
                'warnings'  => $filed !== null ? ['Podané ' . $filed . ': čerpání nemění DPH ani deník, jen saldokonto 324.'] : [],
                'before'    => self::pairs($byFinal[$id]),
                'after'     => self::pairs($byFinal[$id]),
                'imported'  => $imported,
                'need'      => null,
            ];
            if ($s === null || !$s['posted'] || $s['deductible'] < self::EPSILON) {
                $skip[$id] = 'Faktura nemá zaúčtovanou stranu čerpání na 324 v Kč (cizí měna nebo bez zaúčtování).';
                continue;
            }
            if ($period !== null && AccountingPeriodStatus::isClosed($period)) {
                if (!$includeClosed) {
                    $skip[$id] = 'Faktura je zaúčtovaná v uzavřeném účetním období (přepočet jen s --include-closed).';
                    continue;
                }
                $finals[$id]['warnings'][] = 'Uzavřené účetní období: mění se saldokonto uzavřeného roku.';
            }
            // Přečerpaná faktura (záporný nepřiřazený odpočet) dostane jen to, co zápis nese.
            $needs[$id] = round(max(0.0, $s['unassigned'] + $imported), 2);
            $finals[$id]['need'] = $needs[$id];
        }

        // Faktury, které pravidlo převodu nezná (bez strany čerpání v zápisech), se ponechají.
        $allocator = new PohodaIssuedAdvanceDeductions($this->db);
        $scope = array_values(array_diff($finalIds, array_keys($skip)));
        foreach (array_diff($scope, $allocator->finalIdsWithDeductionSide($supplierId, $scope)) as $id) {
            $skip[$id] = 'Faktura nemá stranu čerpání na 324 v zápisech převzatých z POHODY.';
        }
        $scope = array_values(array_diff($finalIds, array_keys($skip)));
        $exclude = [];
        foreach ($scope as $id) {
            foreach ($byFinal[$id] as $r) {
                $exclude[] = $r['id'];
            }
        }
        // Zůstatky záloh podle saldokonta 324 bez přepočítávaných čerpání.
        $capacity = $this->capacityWithout($supplierId, $exclude, $allocator);
        $plan = $allocator->plan($supplierId, $scope, $needs, null, $capacity);
        foreach ($skip as $id => $reason) {
            $finals[$id]['status'] = 'skipped';
            $finals[$id]['reason'] = $reason;
        }

        $fixedPairs = $this->fixedPairs($supplierId, $finalIds);
        $delete = [];
        $insert = [];
        $unmatched = [];
        $numbers = $this->numbers($supplierId, array_unique([...$advanceIds, ...array_merge([], ...array_map('array_keys', $plan['deductions']))]));
        foreach (array_keys($needs) as $id) {
            if (isset($skip[$id])) {
                continue;
            }
            $after = $plan['deductions'][$id] ?? [];
            foreach ($after as $advanceId => $amount) {
                if (isset($fixedPairs[$id][$advanceId])) {
                    // Dvojici už spojuje čerpání zadané v saldokontu, převod ji nemění.
                    unset($after[$advanceId]);
                    $finals[$id]['warnings'][] = 'Zálohu ' . ($numbers[$advanceId] ?? '#' . $advanceId) . ' už faktura čerpá v saldokontu, převzaté čerpání ' . self::money($amount) . ' Kč se nezapíše.';
                    $unmatched[] = ['final_id' => $id, 'final_no' => $finals[$id]['final_no'], 'amount' => $amount, 'reason' => 'pair_exists'];
                }
            }
            ksort($after);
            if (isset($plan['unmatched'][$id])) {
                $unmatched[] = ['final_id' => $id, 'final_no' => $finals[$id]['final_no'], 'amount' => $plan['unmatched'][$id]['amount'], 'reason' => $plan['unmatched'][$id]['reason']];
            }
            if (self::samePairs($finals[$id]['before'], $after)) {
                continue;
            }
            $finals[$id]['status'] = 'changed';
            $finals[$id]['after'] = $after;
            foreach ($byFinal[$id] as $r) {
                $delete[] = ['id' => $r['id'], 'final_id' => $id, 'final_no' => $finals[$id]['final_no'],
                    'advance_id' => $r['advance_id'], 'advance_no' => $numbers[$r['advance_id']] ?? '#' . $r['advance_id'], 'amount' => $r['amount']];
            }
            foreach ($after as $advanceId => $amount) {
                $insert[] = ['final_id' => $id, 'final_no' => $finals[$id]['final_no'], 'advance_id' => $advanceId,
                    'advance_no' => $numbers[$advanceId] ?? '#' . $advanceId, 'amount' => $amount,
                    'method' => $plan['methods'][$id][$advanceId] ?? PohodaIssuedAdvanceDeductions::METHOD_DATE];
            }
        }

        // Přečerpání: čerpání zálohy přepočítávanými fakturami nad její zůstatek v saldokontu
        // (měřený bez nich). Před změnou se jen vypíše, po změně by se nic nezapsalo.
        $beforeByAdvance = [];
        $afterByAdvance = [];
        foreach ($scope as $id) {
            foreach ($byFinal[$id] as $r) {
                $beforeByAdvance[$r['advance_id']] = round(($beforeByAdvance[$r['advance_id']] ?? 0.0) + $r['amount'], 2);
            }
            $after = $finals[$id]['status'] === 'changed' ? $finals[$id]['after'] : $finals[$id]['before'];
            foreach ($after as $advanceId => $amount) {
                $afterByAdvance[$advanceId] = round(($afterByAdvance[$advanceId] ?? 0.0) + $amount, 2);
            }
        }
        $overdrawnBefore = self::overdrawn($beforeByAdvance, $capacity, $numbers);
        $overdrawnAfter = self::overdrawn($afterByAdvance, $capacity, $numbers);
        $refused = $overdrawnAfter !== [];
        if ($refused) {
            foreach ($finals as $id => $f) {
                if ($f['status'] === 'changed') {
                    $finals[$id]['warnings'][] = 'Nezapíše se: změna by přečerpala zálohu.';
                }
            }
        }

        $pdo = $this->db->pdo();
        if ($refused) {
            $delete = $insert = [];
        }
        if ($delete !== []) {
            foreach (array_chunk(array_column($delete, 'id'), 500) as $chunk) {
                $pdo->prepare('DELETE FROM invoice_advance_deductions WHERE supplier_id = ? AND source = \'import\' AND id IN (' . implode(',', array_map('intval', $chunk)) . ')')
                    ->execute([$supplierId]);
            }
        }
        $write = $pdo->prepare("INSERT INTO invoice_advance_deductions (supplier_id, final_invoice_id, advance_invoice_id, amount, source, created_by) VALUES (?, ?, ?, ?, 'import', ?)");
        foreach ($insert as $r) {
            $write->execute([$supplierId, $r['final_id'], $r['advance_id'], number_format($r['amount'], 2, '.', ''), $userId]);
        }
        if ($audit) {
            foreach ($finals as $f) {
                if ($f['status'] === 'changed' && !$refused) {
                    $this->activity->log(self::AUDIT_ACTION, $userId, 'invoice', $f['final_id'], [
                        'source'      => 'repair-pohoda-advance-deductions',
                        'document_no' => $f['final_no'],
                        'before'      => self::labelled($f['before'], $numbers),
                        'after'       => self::labelled($f['after'], $numbers),
                    ], null, null, $supplierId);
                }
            }
        }

        foreach ($finals as $id => $f) {
            $finals[$id]['before'] = self::labelled($f['before'], $numbers);
            $finals[$id]['after'] = self::labelled($f['after'], $numbers);
        }
        $afterTotals = $this->totals($supplierId);
        $before['overdrawn'] = round(array_sum(array_column($overdrawnBefore, 'excess')), 2);
        $before['overdrawn_count'] = count($overdrawnBefore);
        $afterTotals['overdrawn'] = round(array_sum(array_column($refused ? $overdrawnBefore : $overdrawnAfter, 'excess')), 2);
        $afterTotals['overdrawn_count'] = count($refused ? $overdrawnBefore : $overdrawnAfter);
        return [
            'supplier_id' => $supplierId,
            'committed'   => false,
            'refused'     => $refused,
            'overdrawn_before' => $overdrawnBefore,
            'overdrawn_after'  => $overdrawnAfter,
            'totals'      => ['before' => $before, 'after' => $afterTotals],
            'finals'      => array_values($finals),
            'delete'      => $delete,
            'insert'      => $insert,
            'unmatched'   => $unmatched,
        ];
    }

    /**
     * Importovaná čerpání konečných faktur převzatých z POHODY.
     *
     * @return list<array{id:int, final_id:int, advance_id:int, amount:float}>
     */
    private function importedRows(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT iad.id, iad.final_invoice_id, iad.advance_invoice_id, iad.amount
               FROM invoice_advance_deductions iad
              WHERE iad.supplier_id = ? AND iad.source = 'import'
                AND EXISTS (SELECT 1 FROM pohoda_import_map m
                             WHERE m.supplier_id = iad.supplier_id AND m.kind = ? AND m.target_id = iad.final_invoice_id)
              ORDER BY iad.final_invoice_id, iad.id"
        );
        $stmt->execute([$supplierId, PohodaImportRepository::KIND_INVOICE]);
        return array_map(static fn (array $r): array => [
            'id'         => (int) $r['id'],
            'final_id'   => (int) $r['final_invoice_id'],
            'advance_id' => (int) $r['advance_invoice_id'],
            'amount'     => round((float) $r['amount'], 2),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Dvojice faktura × záloha s čerpáním, které nástroj nemění (jiný zdroj než `import`).
     *
     * @param list<int> $finalIds
     * @return array<int,array<int,true>>
     */
    private function fixedPairs(int $supplierId, array $finalIds): array
    {
        if ($finalIds === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT final_invoice_id, advance_invoice_id FROM invoice_advance_deductions
              WHERE supplier_id = ? AND source <> 'import' AND final_invoice_id IN (" . implode(',', array_map('intval', $finalIds)) . ')'
        );
        $stmt->execute([$supplierId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$final, $advance]) {
            $out[(int) $final][(int) $advance] = true;
        }
        return $out;
    }

    /**
     * Kontrolní součty: čerpání po dvojicích (všechna a převzatá) a nevyčerpané zálohy podle
     * saldokonta 324 ({@see SaldoRepository::openItems()}, stejně jako párování převodů).
     *
     * @return array{deductions:float, imported:float, rows:int, open_advances:float, open_count:int, overdeducted_finals:int}
     */
    private function totals(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM(amount), 0), COALESCE(SUM(CASE WHEN source = 'import' THEN amount ELSE 0 END), 0), COUNT(*)
               FROM invoice_advance_deductions WHERE supplier_id = ?"
        );
        $stmt->execute([$supplierId]);
        [$sum, $imported, $count] = $stmt->fetch(PDO::FETCH_NUM);
        $open = 0.0;
        $openCount = 0;
        $account = $this->saldo->resolveAccount($supplierId, '324');
        if ($account !== null) {
            foreach ($this->saldo->openItems($supplierId, (int) $account['id'], AdvanceDeductionRepository::ANY_DATE, '324') as $item) {
                if ($item['doc_type'] !== self::DOC_TYPE) {
                    continue;
                }
                // Přijatá záloha je na 324 dal - saldokonto ji vede se záporným znaménkem.
                $remaining = -SaldoRepository::settlementAmounts((float) $item['booked_signed'], (float) $item['paid_ratio'])['remaining'];
                if ($remaining >= 0.01) {
                    $open += $remaining;
                    $openCount++;
                }
            }
        }
        return [
            'deductions'          => round((float) $sum, 2),
            'imported'            => round((float) $imported, 2),
            'rows'                => (int) $count,
            'open_advances'       => round($open, 2),
            'open_count'          => $openCount,
            'overdeducted_finals' => count($this->service->deductionIssues($supplierId, '324')),
        ];
    }

    /**
     * Zůstatky záloh v saldokontu 324, jako by čerpání `$rowIds` neexistovala: změří se pod
     * savepointem, ve kterém se řádky smažou, a smazání se hned vrátí.
     *
     * @param list<int> $rowIds
     * @return array<int,float>
     */
    private function capacityWithout(int $supplierId, array $rowIds, PohodaIssuedAdvanceDeductions $allocator): array
    {
        if ($rowIds === []) {
            return $allocator->capacities($supplierId);
        }
        $pdo = $this->db->pdo();
        $pdo->exec('SAVEPOINT ' . self::CAPACITY_SAVEPOINT);
        try {
            foreach (array_chunk($rowIds, 500) as $chunk) {
                $pdo->prepare('DELETE FROM invoice_advance_deductions WHERE supplier_id = ? AND id IN (' . implode(',', array_map('intval', $chunk)) . ')')
                    ->execute([$supplierId]);
            }
            $capacity = $allocator->capacities($supplierId);
        } catch (\Throwable $e) {
            if (!TransactionFailure::rollbackIfAborted($pdo, $e) && $pdo->inTransaction()) {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . self::CAPACITY_SAVEPOINT);
            }
            throw $e;
        }
        $pdo->exec('ROLLBACK TO SAVEPOINT ' . self::CAPACITY_SAVEPOINT);
        return $capacity;
    }

    /**
     * Zálohy, jejichž čerpání převyšuje zůstatek v saldokontu.
     *
     * @param array<int,float> $drawn záloha => čerpání
     * @param array<int,float> $capacity záloha => zůstatek
     * @param array<int,string> $numbers
     * @return list<array{advance_id:int, advance_no:string, drawn:float, capacity:float, excess:float}>
     */
    private static function overdrawn(array $drawn, array $capacity, array $numbers): array
    {
        $out = [];
        ksort($drawn);
        foreach ($drawn as $id => $amount) {
            $cap = round($capacity[$id] ?? 0.0, 2);
            if ($amount > $cap + self::EPSILON) {
                $out[] = ['advance_id' => $id, 'advance_no' => $numbers[$id] ?? '#' . $id, 'drawn' => $amount, 'capacity' => $cap,
                    'excess' => round($amount - $cap, 2)];
            }
        }
        return $out;
    }

    /**
     * @param list<int> $ids
     * @return array<int,array{doc_no:string, tax_date:?string, issue_date:string}>
     */
    private function documents(int $supplierId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, COALESCE(NULLIF(varsymbol, ''), CONCAT('#', id)) AS doc_no, tax_date, issue_date
               FROM invoices WHERE supplier_id = ? AND id IN (" . implode(',', array_map('intval', $ids)) . ')'
        );
        $stmt->execute([$supplierId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['id']] = ['doc_no' => (string) $r['doc_no'], 'tax_date' => $r['tax_date'] !== null ? (string) $r['tax_date'] : null,
                'issue_date' => (string) $r['issue_date']];
        }
        return $out;
    }

    /**
     * @param list<int> $ids
     * @return array<int,string>
     */
    private function numbers(int $supplierId, array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
        return array_map(static fn (array $d): string => $d['doc_no'], $this->documents($supplierId, $ids));
    }

    /**
     * @param list<array{advance_id:int, amount:float}> $rows
     * @return array<int,float>
     */
    private static function pairs(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[$r['advance_id']] = round(($out[$r['advance_id']] ?? 0.0) + $r['amount'], 2);
        }
        ksort($out);
        return $out;
    }

    /**
     * @param array<int,float> $a
     * @param array<int,float> $b
     */
    private static function samePairs(array $a, array $b): bool
    {
        if (array_keys($a) !== array_keys($b)) {
            return false;
        }
        foreach ($a as $id => $amount) {
            if (abs($amount - $b[$id]) >= self::EPSILON) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<int,float> $pairs
     * @param array<int,string> $numbers
     * @return list<array{advance_id:int, advance_no:string, amount:float}>
     */
    private static function labelled(array $pairs, array $numbers): array
    {
        $out = [];
        foreach ($pairs as $id => $amount) {
            $out[] = ['advance_id' => $id, 'advance_no' => $numbers[$id] ?? '#' . $id, 'amount' => $amount];
        }
        return $out;
    }

    private static function money(float $amount): string
    {
        return number_format($amount, 2, ',', ' ');
    }
}
