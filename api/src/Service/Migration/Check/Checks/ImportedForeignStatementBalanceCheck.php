<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Check\Checks;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Bank\AuthoritativeTransactionReconciler;
use MyInvoice\Service\Bank\BankLedgerAccount;
use MyInvoice\Service\Migration\Check\CheckItem;
use MyInvoice\Service\Migration\Check\CheckResult;
use MyInvoice\Service\Migration\Check\FixableMigrationDataCheck;
use MyInvoice\Service\Migration\Check\FixPreview;
use MyInvoice\Service\Migration\Check\FixResult;
use MyInvoice\Service\Migration\Check\MigrationCheckLocks;
use MyInvoice\Service\Migration\Check\MigrationSources;
use MyInvoice\Service\Migration\Check\SourceScopedCheck;
use MyInvoice\Service\Migration\Pohoda\PohodaForeignBank;
use MyInvoice\Service\Migration\Shared\MigrationExchangeRates;
use PDO;

/**
 * Převzaté výpisy účtu v cizí měně bez stavů (počáteční a konečný stav, příjmy a výdaje).
 *
 * Převod z POHODY nechal výpisy účtu v cizí měně bez stavů, když počáteční stav v měně
 * nedokázal určit: kurz ČNB k poslednímu dni před obdobím chyběl v uložených kurzech
 * (`foreign_opening_unknown`, výsledek převodu závisel na obsahu cache kurzů), nebo účet
 * daňové evidence nemá analytiku 221 a starší převod přebral doklad „Počáteční stav
 * bankovního účtu" jako pohyb prvního výpisu. Opakovaný převod existující výpisy nemění.
 *
 * Oprava spočte stavy řetězu výpisů účtu v roce ({@see PohodaForeignBank::rechain()}, stejně
 * jako převod) od počátečního stavu v měně, určeného jednoznačně:
 *  - konečný stav výpisů účtu v předchozím roce, když navazují;
 *  - pohyb „Počáteční stav" na začátku roku v prvním výpisu: počáteční stav nese pohyb, před ním 0;
 *  - korunový počáteční stav analytiky 221 v deníku přepočtený kurzem ČNB posledního dne před
 *    obdobím (logika převodu, {@see \MyInvoice\Service\Migration\Pohoda\CashBankImporter}),
 *    nula bez přepočtu. Kurz jen z uložených kurzů sdílené přípravy převodů
 *    ({@see MigrationExchangeRates}); bez kurzu nález zůstane ke kontrole s postupem.
 * Ostatní případy (bez analytiky i bez pohybu počátečního stavu, pohyby na více analytikách)
 * jen vypíše ke kontrole. Uzavřené a zamčené období jen ohlásí ({@see MigrationCheckLocks}).
 * Pohyby ani deník se nemění.
 */
final class ImportedForeignStatementBalanceCheck extends SourceScopedCheck implements FixableMigrationDataCheck
{
    public const KEY = 'imported_foreign_statement_balances';
    public const AUDIT_ACTION = 'bank.imported_foreign_statements_rechained';

    public function __construct(
        MigrationSources $sources,
        private readonly Connection $db,
        private readonly BankLedgerAccount $ledger,
        private readonly PohodaForeignBank $chain,
        private readonly MigrationCheckLocks $locks,
        private readonly ActivityLogger $activity,
        private readonly MigrationExchangeRates $fxRates,
    ) {
        parent::__construct($sources);
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Převzaté výpisy v cizí měně bez stavů';
    }

    public function manual(): string
    {
        return self::MANUAL_CHAPTER . '#12618-prevzate-vypisy-v-cizi-mene-bez-stavu';
    }

    protected function sources(): array
    {
        return [MigrationSources::POHODA, MigrationSources::MONEY_S3, MigrationSources::ABRA, MigrationSources::PREMIER,
            MigrationSources::STEREO_NX, MigrationSources::HELIOS];
    }

    public function options(): array
    {
        return [];
    }

    public function detect(int $supplierId): CheckResult
    {
        return new CheckResult(array_values(array_filter(array_column($this->chains($supplierId, false), 'item'))));
    }

    /**
     * Kurzy ČNB pro přepočet počátečních stavů z deníku (síť, jen CLI a úlohy na pozadí):
     * měny účtů s nálezem od týdne před nejstarším výpisem do dneška.
     */
    public function prepareRates(int $supplierId): void
    {
        $stmt = $this->db->pdo()->prepare("SELECT currency, MIN(statement_date) FROM bank_statements
            WHERE supplier_id = ? AND source = 'import' AND currency <> 'CZK'
              AND (prev_balance IS NULL OR curr_balance IS NULL OR credit_total IS NULL OR debit_total IS NULL)
            GROUP BY currency");
        $stmt->execute([$supplierId]);
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$currency, $from]) {
            $this->fxRates->ensure(MigrationExchangeRates::requirement([(string) $currency], substr((string) $from, 0, 4) . '-01-01'));
        }
    }

    /** @param array<string,bool> $options */
    public function preview(int $supplierId, array $options = []): FixPreview
    {
        return FixPreview::fromResult($this->detect($supplierId));
    }

    /** @param array<string,bool> $options */
    public function fix(int $supplierId, ?int $userId, array $options = [], ?string $fingerprint = null): FixResult
    {
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        $own ? $pdo->beginTransaction() : $pdo->exec('SAVEPOINT migration_check_foreign_statements');
        try {
            $fixed = [];
            $skipped = [];
            $chains = array_values(array_filter($this->chains($supplierId, true), static fn (array $c): bool => $c['item'] !== null));
            FixPreview::fromResult(new CheckResult(array_column($chains, 'item')))->assertConfirmed($fingerprint);
            foreach ($chains as $chain) {
                $item = $chain['item'];
                if ($item->state !== CheckItem::FIXABLE) {
                    $skipped[] = $item;
                    continue;
                }
                $this->chain->rechain($supplierId, $chain['statement_ids'], $chain['opening']);
                $this->activity->log(self::AUDIT_ACTION, $userId, 'bank_statement', $chain['statement_ids'][0], [
                    'source' => 'migration_data_check',
                    'check' => self::KEY,
                    'account' => $item->label,
                    'currency' => $item->currency,
                    'statements' => $chain['statement_ids'],
                    'opening' => PohodaForeignBank::amount((int) $chain['opening']),
                    'opening_from' => $item->details['opening_from'] ?? null,
                    'rate' => $item->details['rate'] ?? null,
                ], null, null, $supplierId);
                $fixed[] = $item;
            }
            $own ? $pdo->commit() : $pdo->exec('RELEASE SAVEPOINT migration_check_foreign_statements');
            return new FixResult($fixed, $skipped);
        } catch (\Throwable $e) {
            if (TransactionFailure::rollbackIfAborted($pdo, $e)) {
                throw $e;
            }
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            } elseif (!$own) {
                $pdo->exec('ROLLBACK TO SAVEPOINT migration_check_foreign_statements');
            }
            throw $e;
        }
    }

    /**
     * Řetězy převzatých výpisů účtů v cizí měně po letech. Nález má řetěz, ve kterém některý
     * výpis nemá stav nebo obraty; řetězy bez nálezu (`item` null) nesou konečný stav pro
     * počáteční stav dalšího roku.
     *
     * @return list<array{item:?CheckItem,statement_ids:list<int>,opening:?int}>
     */
    private function chains(int $supplierId, bool $forUpdate): array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            "SELECT bs.id, bs.account_number, COALESCE(bs.bank_code, '') AS bank_code, bs.currency,
                    bs.statement_date, bs.prev_balance, bs.curr_balance, bs.credit_total, bs.debit_total
               FROM bank_statements bs
              WHERE bs.supplier_id = ? AND bs.source = 'import' AND bs.currency IS NOT NULL AND bs.currency <> 'CZK'
              ORDER BY bs.statement_date, bs.id" . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId]);
        $groups = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $key = (AuthoritativeTransactionReconciler::account((string) $r['account_number'], (string) $r['bank_code']) ?? ('#' . $r['account_number'])) . '|' . $r['currency'];
            $groups[$key][] = $r;
        }
        if ($groups === []) {
            return [];
        }
        $periods = $pdo->prepare('SELECT id, fiscal_year, starts_on, ends_on, status FROM accounting_periods WHERE supplier_id = ? ORDER BY starts_on');
        $periods->execute([$supplierId]);
        $periods = $periods->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($groups as $statements) {
            $closing = null;
            foreach ($this->years($statements, $periods) as $year) {
                $result = $this->evaluate($supplierId, $year['statements'], $year['period'], $year['starts_on'], $closing);
                $out[] = $result;
                $closing = $result['closing'];
            }
        }
        return array_map(static fn (array $r): array => ['item' => $r['item'], 'statement_ids' => $r['statement_ids'], 'opening' => $r['opening']], $out);
    }

    /**
     * Výpisy účtu po účetních obdobích (bez období po kalendářních letech, daňová evidence).
     *
     * @param list<array<string,mixed>> $statements
     * @param list<array<string,mixed>> $periods
     * @return list<array{statements:list<array<string,mixed>>,period:?array<string,mixed>,starts_on:string}>
     */
    private function years(array $statements, array $periods): array
    {
        $out = [];
        foreach ($statements as $s) {
            $date = substr((string) $s['statement_date'], 0, 10);
            $period = null;
            foreach ($periods as $p) {
                if ($date >= (string) $p['starts_on'] && $date <= (string) $p['ends_on']) {
                    $period = $p;
                    break;
                }
            }
            $key = $period !== null ? 'p' . $period['id'] : 'y' . substr($date, 0, 4);
            $out[$key] ??= ['statements' => [], 'period' => $period, 'starts_on' => $period !== null ? (string) $period['starts_on'] : substr($date, 0, 4) . '-01-01'];
            $out[$key]['statements'][] = $s;
        }
        return array_values($out);
    }

    /**
     * @param list<array<string,mixed>> $chain
     * @param array<string,mixed>|null $period
     * @param int|null $previousClosing konečný stav výpisů účtu v předchozím roce (haléře měny), když navazují
     * @return array{item:?CheckItem,statement_ids:list<int>,opening:?int,closing:?int}
     */
    private function evaluate(int $supplierId, array $chain, ?array $period, string $startsOn, ?int $previousClosing): array
    {
        $ids = array_map(static fn (array $s): int => (int) $s['id'], $chain);
        $totals = $this->totals($ids);
        $complete = array_all($chain, static fn (array $s): bool => $s['prev_balance'] !== null && $s['curr_balance'] !== null
            && $s['credit_total'] !== null && $s['debit_total'] !== null);
        if ($complete) {
            return ['item' => null, 'statement_ids' => $ids, 'opening' => null, 'closing' => PohodaForeignBank::cents((float) end($chain)['curr_balance'])];
        }
        $currency = (string) $chain[0]['currency'];
        $year = $period !== null ? (int) $period['fiscal_year'] : (int) substr($startsOn, 0, 4);
        $label = sprintf('%s/%s %s, rok %d', $chain[0]['account_number'], $chain[0]['bank_code'], $currency, $year);
        $firstDate = substr((string) $chain[0]['statement_date'], 0, 10);
        $lastDate = substr((string) end($chain)['statement_date'], 0, 10);
        $details = ['currency' => $currency, 'year' => $year, 'statements' => count($ids)];

        $opening = null;
        $reason = null;
        if ($chain[0]['prev_balance'] !== null) {
            $opening = PohodaForeignBank::cents((float) $chain[0]['prev_balance']);
            $details['opening_from'] = 'statement';
        } elseif ($previousClosing !== null) {
            $opening = $previousClosing;
            $details['opening_from'] = 'previous_year';
        } elseif ($this->openingMovement($supplierId, $ids[0], $startsOn)) {
            // Starší převod daňové evidence přebral doklad počátečního stavu jako pohyb prvního
            // výpisu: počáteční stav nese ten pohyb, před ním je účet prázdný.
            $opening = 0;
            $details['opening_from'] = 'opening_movement';
        } else {
            [$accountId, $accountCode, $share] = $this->ledgerAccount($supplierId, $ids);
            if ($period === null || $accountId === null) {
                $reason = 'Účet nemá analytiku 221 v deníku ani pohyb počátečního stavu na začátku roku, počáteční stav v měně nejde určit. Zadejte stavy výpisů ručně podle výpisu banky.';
            } elseif ($share < 0.999) {
                $reason = sprintf('Zápisy pohybů účtu nejdou všechny na analytiku %s, počáteční stav nejde určit jednoznačně.', $accountCode);
            } else {
                $ledgerOpening = $this->ledger->openingCents($supplierId, (int) $period['id'], $accountId);
                $day = (new \DateTimeImmutable($startsOn))->modify('-1 day')->format('Y-m-d');
                $details['ledger_account'] = $accountCode;
                if ($ledgerOpening === null) {
                    $reason = sprintf('Deník nemá počáteční stav analytiky %s v roce %d, počáteční stav v měně nejde určit.', $accountCode, $year);
                } elseif ($ledgerOpening === 0) {
                    $opening = 0;
                    $details['opening_from'] = 'ledger';
                } else {
                    $rate = $this->fxRates->rateOn($currency, $day);
                    if ($rate === null) {
                        $reason = sprintf('Chybí kurz ČNB %s k %s pro přepočet počátečního stavu z deníku (%s Kč). Doplňte kurzy příkazem `php api/bin/backfill-cnb-rates.php --from=%d --to=%d --apply` nebo `php api/bin/migration-data-check.php --supplier=%d --check=%s --fix` a kontrolu spusťte znovu.',
                            $currency, $day, number_format($ledgerOpening / 100, 2, ',', ' '), (int) substr($day, 0, 4), (int) substr($day, 0, 4), $supplierId, self::KEY);
                    } else {
                        $opening = (int) round($ledgerOpening / $rate);
                        $details['opening_from'] = 'ledger';
                        $details['rate'] = $rate;
                        $details['opening_ledger_czk'] = PohodaForeignBank::amount($ledgerOpening);
                    }
                }
            }
        }
        $closing = null;
        if ($opening !== null) {
            $closing = $opening;
            foreach ($ids as $id) {
                [$credit, $debit] = $totals[$id] ?? [0, 0];
                $closing += $credit - $debit;
            }
            $details['opening'] = PohodaForeignBank::amount($opening);
            $details['closing'] = PohodaForeignBank::amount($closing);
        }
        $lock = null;
        if ($reason === null) {
            $lock = $period !== null && (string) $period['status'] !== 'open'
                ? sprintf('Účetní období %d není otevřené.', $year)
                : ($this->locks->reason($supplierId, $firstDate) ?? $this->locks->reason($supplierId, $lastDate));
        }
        $state = $lock !== null ? CheckItem::LOCKED : ($reason !== null ? CheckItem::REVIEW : CheckItem::FIXABLE);
        if ($state === CheckItem::FIXABLE) {
            $reason = sprintf('Výpisy nemají stavy. Spočtou se od počátečního stavu %s %s (%s).',
                number_format(((int) $opening) / 100, 2, ',', ' '), $currency, match ($details['opening_from'] ?? '') {
                    'previous_year' => 'konečný stav výpisů předchozího roku',
                    'opening_movement' => 'počáteční stav nese pohyb na začátku roku',
                    'statement' => 'počáteční stav prvního výpisu',
                    default => isset($details['rate'])
                        ? sprintf('deník %s Kč kurzem ČNB %s', number_format((float) $details['opening_ledger_czk'], 2, ',', ' '), number_format((float) $details['rate'], 3, ',', ' '))
                        : 'deník',
                });
        }
        // Otisk vstupů plánu: stavy a obraty každého výpisu a počáteční stav.
        $inputs = [$opening];
        foreach ($chain as $s) {
            $inputs[] = [(int) $s['id'], (string) $s['prev_balance'], (string) $s['curr_balance'], (string) $s['credit_total'], (string) $s['debit_total'],
                $totals[(int) $s['id']] ?? [0, 0]];
        }
        $details['inputs'] = substr(hash('sha256', (string) json_encode($inputs)), 0, 16);
        return [
            'item' => new CheckItem('bank_statement', $ids[0], $label, $firstDate, null, $state, $lock ?? (string) $reason,
                $closing !== null ? $closing / 100 : null, $currency, $details),
            'statement_ids' => $ids,
            'opening' => $opening,
            'closing' => $state === CheckItem::FIXABLE ? $closing : null,
        ];
    }

    /**
     * Pohyb počátečního stavu v prvním výpisu roku: doklad, který POHODA zakládá pro počáteční
     * stav bankovního účtu (bez čísla dokladu i výpisu, k prvnímu dni roku) a starší převod
     * daňové evidence ho přebral jako jediný pohyb výpisu `mNN` bez čísla výpisu.
     */
    private function openingMovement(int $supplierId, int $statementId, string $startsOn): bool
    {
        $stmt = $this->db->pdo()->prepare("SELECT s.statement_number, COUNT(t.id) AS n,
                SUM(t.posted_at = ? AND COALESCE(t.source_ref, '') = '') AS opening
              FROM bank_statements s JOIN bank_transactions t ON t.statement_id = s.id AND t.source = 'statement'
             WHERE s.supplier_id = ? AND s.id = ? GROUP BY s.id, s.statement_number");
        $stmt->execute([$startsOn, $supplierId, $statementId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false && (int) $row['n'] === 1 && (int) $row['opening'] === 1
            && preg_match('~ m\d{2}/\d{4}$~', (string) $row['statement_number']) === 1;
    }

    /**
     * @param list<int> $ids
     * @return array{0:?int,1:?string,2:float}
     */
    private function ledgerAccount(int $supplierId, array $ids): array
    {
        $in = implode(',', array_map('intval', $ids));
        $tx = array_map('intval', $this->db->pdo()->query("SELECT id FROM bank_transactions WHERE statement_id IN ({$in})")->fetchAll(PDO::FETCH_COLUMN));
        return $tx === [] ? [null, null, 0.0] : $this->ledger->forTransactions($supplierId, $tx);
    }

    /**
     * Příjmy a výdaje výpisů v haléřích měny (pohyby výpisu, shodně s {@see PohodaForeignBank::rechain()}).
     *
     * @param list<int> $ids
     * @return array<int,array{0:int,1:int}>
     */
    private function totals(array $ids): array
    {
        $totals = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', array_map('intval', $chunk));
            foreach ($this->db->pdo()->query("SELECT statement_id, SUM(CASE WHEN amount > 0 THEN amount ELSE 0 END) AS credit,
                    -SUM(CASE WHEN amount < 0 THEN amount ELSE 0 END) AS debit
                  FROM bank_transactions WHERE statement_id IN ({$in}) AND source = 'statement' GROUP BY statement_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $totals[(int) $r['statement_id']] = [PohodaForeignBank::cents((float) $r['credit']), PohodaForeignBank::cents((float) $r['debit'])];
            }
        }
        return $totals;
    }
}
