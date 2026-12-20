<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Reports;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\LedgerReportRepository;
use MyInvoice\Service\Accounting\AccountingPeriodStatus;
use MyInvoice\Service\Accounting\Closing\ClosingException;
use MyInvoice\Service\Accounting\Closing\ClosingSourceId;
use MyInvoice\Service\Accounting\Closing\StockClosingValuation;
use MyInvoice\Service\Stock\StockValuationMethod;

/**
 * Průběžné ocenění zásob ve výkazech mimo deník (volba výkazu, výchozí zapnutá).
 *
 * Firma účtující zásoby způsobem B (ČÚS 015) dává pořízení rovnou do 501/504 a účty
 * zásob 112/132/123 nese až krok uzávěrky „Zásoby" k rozvahovému dni. Průběžná výsledovka
 * proto ukazuje v nákladech i zboží a materiál, které ještě leží na skladě. S touto volbou
 * výkaz k dni „Sestaveno k" ukáže stav, jako by krok proběhl k tomu dni. Do deníku se
 * nic nezapisuje.
 *
 * Podklady i kontace jsou krokem uzávěrky ({@see StockClosingValuation}): stav zásob po
 * druzích ze skladové knihy k datu výkazu (`totals()` s koncem období = den výkazu, tedy
 * vážený průměr, nebo zbylé vrstvy účetního FIFO, jak je nesou řádky skladových dokladů),
 * inventurní manka a přebytky od začátku období do dne výkazu a kontace `stock.*`.
 *
 * Odvození úprav (účet => změna zůstatku MD − D) pro druh k s kontací MD Z_k / D N_k
 * (materiál 112/501, zboží 132/504, výrobky 123/583):
 *
 *  - C_k = hodnota zásob druhu k ze skladové evidence ke dni výkazu,
 *  - B_k = zůstatek syntetického účtu zásob Z_k (včetně analytik) v deníku ke dni výkazu,
 *    tedy počáteční stav a vše, co je k tomu dni zaúčtované,
 *  - Δ Z_k = C_k − B_k, Δ N_k = −(C_k − B_k).
 *
 * Krok uzávěrky předpokládá, že účty zásob jsou před ním nulové: počáteční stav rozpustí
 * otevření roku (MD 501/504/583 / D 112/132/123 k prvnímu dni období). Je-li rozpuštění
 * zaúčtované, je B_k = 0 a úprava je přesně zápis kroku (MD Z_k / D N_k částkou C_k).
 * Nese-li účet zásob ještě počáteční stav (počáteční stavy převzaté bez rozpuštění), výkaz
 * ho zároveň rozpustí, takže v nákladech je počáteční stav + nákupy − konečný stav, jak
 * to po uzávěrce bude. Úprava může vyjít i záporná (stav na skladě klesl pod počáteční).
 *
 * K tomu reklasifikace jako v kroku: manko MD 549 / D 501|504, přebytek MD 501|504 / D 648
 * (vůči výsledku neutrální). Výsledek hospodaření se mění o Σ_k (C_k − B_k).
 *
 * Neupravuje se nic, když je období uzavřené nebo když krok „Zásoby" za toto období už
 * proběhl (krok je hotový nebo deník nese některý jeho zápis): zásoby roku pak nese
 * deník sám. Běží-li převzetí skladové historie nebo import počátečních stavů, je skladová
 * kniha neúplná a výkaz místo tiché nuly hlásí, že ocenění není k dispozici. Stejně při
 * záporné hodnotě zásob nebo chybějící kontaci (krok by v té situaci také nešel spustit).
 *
 * Výkon: stav k datu je jediný agregační dotaz kroku nad skladovou knihou (žádný dotaz
 * na kartu), zůstatky účtů zásob jeden dotaz omezený na tři syntetiky. Výsledek se v rámci
 * požadavku pamatuje, protože měsíční přehled a výkazy s minulým obdobím se ptají víckrát.
 */
final class InterimInventoryAdjustment
{
    /** @var array<string, array<string,mixed>> */
    private array $memo = [];

    public function __construct(
        private readonly Connection $db,
        private readonly StockClosingValuation $valuation,
        private readonly LedgerReportRepository $ledger,
    ) {}

    /** Nabízí se volba firmě? Jen sklad vedený v podvojném účetnictví způsobem B. */
    public function offered(int $supplierId, ?string $date = null): bool
    {
        return $this->valuation->methodBApplies($supplierId, $date);
    }

    /**
     * @param array<string,mixed> $period účetní období (id, starts_on, ends_on, status)
     * @return array{status:'applied'|'posted'|'unavailable', reason:?string, deltas:array<string,float>,
     *   closing:array{material:float,goods:float,product:float}, booked:array{material:float,goods:float,product:float},
     *   shortage:float, surplus:float, vh_effect:float, valuation_method?:array{method:string,fifo_from:?string}}
     */
    public function compute(int $supplierId, array $period, string $asOf): array
    {
        $key = $supplierId . '|' . (int) $period['id'] . '|' . $asOf;
        return $this->memo[$key] ??= $this->build($supplierId, $period, $asOf);
    }

    /**
     * @param array<string,mixed> $period
     * @return array<string,mixed>
     */
    private function build(int $supplierId, array $period, string $asOf): array
    {
        $zero = ['material' => 0.0, 'goods' => 0.0, 'product' => 0.0];
        $out = [
            'status' => 'applied', 'reason' => null, 'deltas' => [],
            'closing' => $zero, 'booked' => $zero, 'shortage' => 0.0, 'surplus' => 0.0, 'vh_effect' => 0.0,
        ];
        $periodId = (int) $period['id'];
        if (!$this->offered($supplierId, $asOf) || AccountingPeriodStatus::isClosed((string) $period['status']) || $this->stepPosted($supplierId, $periodId)) {
            return ['status' => 'posted'] + $out;
        }
        if ($this->valuation->importRunning($supplierId)) {
            return ['status' => 'unavailable', 'reason' => 'stock_import_running'] + $out;
        }

        $totals = $this->valuation->totals($supplierId, (string) $period['starts_on'], $asOf);
        $out['closing'] = $totals['closing'];
        $out['shortage'] = round(array_sum($totals['shortage']), 2);
        $out['surplus'] = round(array_sum($totals['surplus']), 2);
        $out += StockValuationMethod::field(StockValuationMethod::forSupplier($this->db->pdo(), $supplierId, $asOf));

        try {
            $lines = $this->valuation->slotLines($supplierId, $totals);
            $accounts = [];
            foreach (StockClosingValuation::SLOT_RULES['closing'] as $kind => $ruleKey) {
                $accounts[$kind] = $this->valuation->ruleAccounts($supplierId, $ruleKey);
            }
        } catch (ClosingException $e) {
            return ['status' => 'unavailable', 'reason' => $e->errorCode] + $out;
        }

        $cents = [];
        $add = static function (string $account, int $amount) use (&$cents): void {
            $cents[$account] = ($cents[$account] ?? 0) + $amount;
        };
        foreach ($lines as $slotLines) {
            foreach ($slotLines as $line) {
                $amount = (int) round((float) $line['amount'] * 100);
                $add((string) $line['account_code'], $line['side'] === 'debit' ? $amount : -$amount);
            }
        }

        // B_k: zůstatek účtu zásob v deníku k datu. O něj se zápis kroku (MD Z_k / D N_k částkou C_k)
        // sníží, takže účet zásob skončí přesně na C_k.
        $booked = $this->bookedBalances($supplierId, (string) $period['starts_on'], $asOf, $accounts);
        $effect = 0;
        foreach ($accounts as $kind => [$stockAccount, $expenseAccount]) {
            $balance = $booked[self::synthetic($stockAccount)] ?? 0;
            $out['booked'][$kind] = $balance / 100;
            if ($balance !== 0) {
                $add($stockAccount, -$balance);
                $add($expenseAccount, $balance);
            }
            $effect += (int) round($totals['closing'][$kind] * 100) - $balance;
        }

        $out['deltas'] = array_map(
            static fn (int $c): float => $c / 100,
            array_filter($cents, static fn (int $c): bool => $c !== 0),
        );
        $out['vh_effect'] = $effect / 100;
        return $out;
    }

    /** Proběhl už krok „Zásoby" za období (hotový krok nebo některý jeho zápis v deníku)? */
    private function stepPosted(int $supplierId, int $periodId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT EXISTS(SELECT 1 FROM accounting_closing_steps
                            WHERE supplier_id = ? AND period_id = ? AND step_key = 'stock' AND status = 'done')
                 OR EXISTS(SELECT 1 FROM journal_entries
                            WHERE supplier_id = ? AND source_type = 'closing' AND source_id IN (?, ?, ?))"
        );
        $stmt->execute([
            $supplierId, $periodId, $supplierId,
            ClosingSourceId::stockClosing($periodId),
            ClosingSourceId::stockShortage($periodId),
            ClosingSourceId::stockSurplus($periodId),
        ]);
        return (int) $stmt->fetchColumn() === 1;
    }

    /**
     * Zůstatky (MD − D v haléřích) syntetických účtů zásob z kontací kroku ke dni výkazu.
     *
     * @param array<string, array{0:string, 1:string}> $accounts druh => [účet zásob, nákladový účet]
     * @return array<string,int> syntetika => zůstatek
     */
    private function bookedBalances(int $supplierId, string $startsOn, string $asOf, array $accounts): array
    {
        $codes = array_values(array_unique(array_map(static fn (array $pair): string => self::synthetic($pair[0]), $accounts)));
        $out = [];
        foreach ($this->ledger->syntheticBalances($supplierId, $asOf, $startsOn, [], [], null, $codes) as $row) {
            $code = (string) $row['code'];
            $out[$code] = ($out[$code] ?? 0) + (int) round(((float) $row['md'] - (float) $row['d']) * 100);
        }
        return $out;
    }

    /** Syntetika účtu (první tři číslice), pod kterou výkaz skládá i jeho analytiky. */
    private static function synthetic(string $code): string
    {
        return substr($code, 0, 3);
    }
}
