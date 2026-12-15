<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Vat;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\TakenOverRecord;
use MyInvoice\Service\Report\DphPriznaniBuilder;
use MyInvoice\Service\Report\Vat343Turnover;
use PDO;

/**
 * Posouzení, zda a jak vyrovnat DPH za zdaňovací období (343.100/343.200 → 343.900).
 *
 * Výpočet sám nedělá: částku k převodu bere z {@see VatClearingService::preview()}, aktuálnost
 * vlastního dokladu a zapisovatelnost z {@see VatClearingService::status()} a daň podle
 * přiznání z {@see DphPriznaniBuilder}. Přidává jen to, co náhled potřebuje navíc, aby se
 * DPH nevyrovnalo dvakrát: CIZÍ VYROVNÁNÍ v deníku. Převzatý deník (POHODA, Money S3,
 * Helios …) ho může nést uvnitř období (obrat vyjde ~0) i mimo něj, typicky k datu podání
 * nebo úhrady v dalším měsíci. Tam by zúčtovací doklad MyÚčta daň převedl podruhé.
 *
 * Cizí vyrovnání = zaúčtovaný zápis mimo vlastní zúčtování, banku, uzavření a otevření
 * knih, který má řádek na zúčtovacím účtu (343.900), nebo jen účty 343 s MD i D (převod
 * 343 → 343), v okně od začátku období do konce druhého měsíce po něm. Zápis s datem
 * konce POZDĚJŠÍHO zdaňovacího období patří tomu období, ne tomuhle. U převzatého období
 * se počítá i bankovní úhrada daně na jinou analytiku 343 po konci období (POHODA platí
 * daň rovnou na svůj účet zúčtování s FÚ, viz {@see foreignPayments()}).
 *
 * Doporučení (`recommendation`), server zaúčtuje jen {@see POSTABLE}:
 *  - `post`            daň zůstala na účtech, vyrovnání se nenašlo → zaúčtovat,
 *  - `recompute`       vlastní doklad existuje, ale obrat se od něj změnil → přepočítat,
 *  - `zero`            v období není co převádět,
 *  - `already_cleared` vyrovnané vlastním dokladem nebo cizím zápisem uvnitř období,
 *  - `foreign_found`   cizí vyrovnání po konci období, zaúčtování by daň zdvojilo,
 *  - `mismatch_review` cizí vyrovnání je, ale daň na účtech zbývá → ruční kontrola,
 *  - `blocked_locked`  bylo by `post`/`recompute`, ale datum je pod zámkem bez výjimky,
 *  - `blocked_closed`  bylo by `post`/`recompute`, ale účetní období není otevřené,
 *  - `not_applicable`  firma nemá podvojné účetnictví s analytikami DPH.
 * `content_recommendation` je doporučení bez ohledu na zámek a stav období (pro nález
 * kontroly uzávěrky, který se nemá ztratit jen proto, že je období zamčené).
 */
final class VatClearingAssessment
{
    public const POST = 'post';
    public const RECOMPUTE = 'recompute';
    public const ZERO = 'zero';
    public const ALREADY_CLEARED = 'already_cleared';
    public const FOREIGN_FOUND = 'foreign_found';
    public const MISMATCH_REVIEW = 'mismatch_review';
    public const BLOCKED_LOCKED = 'blocked_locked';
    public const BLOCKED_CLOSED = 'blocked_closed';
    public const NOT_APPLICABLE = 'not_applicable';

    /** Doporučení, která server smí zaúčtovat. */
    public const POSTABLE = [self::POST, self::RECOMPUTE];

    /** Okno hledání cizího vyrovnání za koncem období (měsíce). */
    public const FOREIGN_WINDOW_MONTHS = 2;

    /** Zdroje zápisů, které cizím vyrovnáním nejsou. */
    private const NOT_FOREIGN_SOURCES = [VatClearingService::SOURCE_TYPE, 'bank', 'closing', 'opening'];

    public function __construct(
        private readonly Connection $db,
        private readonly VatClearingService $clearing,
        private readonly ?DphPriznaniBuilder $dph,
    ) {}

    /** Klíč období v náhledu i v požadavku: '2026-03' (měsíc), '2026-Q1' (čtvrtletí). */
    public static function periodKey(int $year, int $month, string $periodType): string
    {
        return $periodType === 'quarterly'
            ? sprintf('%04d-Q%d', $year, (int) ceil($month / 3))
            : sprintf('%04d-%02d', $year, $month);
    }

    /**
     * Posoudí jedno zdaňovací období.
     *
     * @param 'monthly'|'quarterly' $periodType periodicita podání
     * @param bool $assumeFiled posoudit zapisovatelnost, jako by přiznání už bylo podané
     *        (náhled před zápisem podání: výjimka ze zámku {@see FiledVatClearingLock})
     * @param bool $withTaxDue spočítat i daň podle přiznání MyÚčta (staví celé přiznání)
     * @return array<string,mixed>
     */
    public function assess(int $supplierId, int $year, int $month, string $periodType, bool $assumeFiled = false, bool $withTaxDue = false): array
    {
        $status = $this->clearing->status($supplierId, $year, $month, $periodType);
        $lastMonth = (int) substr((string) $status['period_end'], 5, 2);
        $settlementAccount = (string) $status['accounts']['settlement'];

        $writable = (bool) $status['writable'];
        $reason = $status['writable_reason'];
        $lockException = (bool) ($status['writable_lock_exception'] ?? false);
        if (!$writable && $reason === 'date_locked' && $assumeFiled) {
            // `date_locked` padá až po kontrole existence a otevřenosti účetního období,
            // takže s podaným přiznáním by výjimka platila.
            $writable = true;
            $reason = null;
            $lockException = true;
        }

        $applicable = $this->clearing->isCandidate($supplierId, (string) $status['period_start'], (string) $status['period_end'])
            && $status['freshness'] !== VatClearingService::FRESHNESS_NOT_APPLICABLE;
        $foreign = $applicable ? $this->foreignClearings($supplierId, $status, $settlementAccount) : [];

        $result = [
            'period_key'         => self::periodKey($year, $lastMonth, $periodType),
            'period_label'       => $status['period_label'],
            'period_type'        => $status['period_type'],
            'period_start'       => $status['period_start'],
            'period_end'         => $status['period_end'],
            'year'               => $year,
            'month'              => $lastMonth,
            'quarter'            => $periodType === 'quarterly' ? (int) ceil($lastMonth / 3) : null,
            'source_id'          => $status['source_id'],
            'input_vat'          => $status['input_vat'],
            'output_vat'         => $status['output_vat'],
            'settlement'         => $status['settlement'],
            'accounts_detail'    => $status['accounts_detail'],
            'settlement_account' => $settlementAccount,
            'entry_id'           => $status['entry_id'],
            'freshness'          => $status['freshness'],
            'posted'             => $status['posted'],
            'taken_over'         => (bool) $status['taken_over'],
            'writable'           => $writable,
            'writable_reason'    => $reason,
            'writable_lock_exception' => $writable && $lockException,
            'foreign'            => $foreign,
            'account_ids'        => $applicable ? $this->accountIds($supplierId, [...array_column($status['accounts_detail'], 'account_code'), $settlementAccount]) : [],
            'unsettled_balance'  => $applicable ? $this->unsettledBalance($supplierId, (string) $status['period_end'], $settlementAccount) : 0.0,
            'tax_due'            => $withTaxDue ? $this->taxDue($supplierId, $year, $lastMonth, $periodType) : null,
        ];
        $content = $applicable ? self::contentRecommendation($status, $foreign) : self::NOT_APPLICABLE;
        $result['content_recommendation'] = $content;
        $result['recommendation'] = $content;
        if (in_array($content, self::POSTABLE, true) && !$writable) {
            $result['recommendation'] = $reason === 'date_locked' ? self::BLOCKED_LOCKED : self::BLOCKED_CLOSED;
        }

        return $result;
    }

    /**
     * Posoudí období rozsahu (výstup {@see \MyInvoice\Service\Report\ExternalVatFilingService::periods()}).
     *
     * @param list<array{year:int, month:?int, quarter:?int}> $periods
     * @return list<array<string,mixed>>
     */
    public function assessPeriods(int $supplierId, string $periodType, array $periods, bool $assumeFiled = false, bool $withTaxDue = false): array
    {
        $out = [];
        foreach ($periods as $p) {
            $month = $p['month'] ?? ((int) $p['quarter'] * 3);
            $out[] = $this->assess($supplierId, (int) $p['year'], (int) $month, $periodType, $assumeFiled, $withTaxDue);
        }
        return $out;
    }

    /**
     * Otisk náhledu: mění se, kdykoli by server rozhodl jinak než v náhledu, který uživatel
     * viděl (doklad přibyl, cizí vyrovnání se objevilo, zámek se posunul).
     *
     * @param list<array<string,mixed>> $assessments
     */
    public static function hash(array $assessments): string
    {
        $basis = array_map(static fn (array $a): array => [
            $a['period_key'],
            $a['content_recommendation'],
            $a['recommendation'],
            (int) round((float) $a['settlement'] * 100),
            $a['entry_id'],
            $a['freshness'],
            (bool) $a['writable'],
            array_column($a['foreign'], 'entry_id'),
        ], $assessments);

        return hash('sha256', (string) json_encode($basis));
    }

    /**
     * Zaúčtuje vybraná období, ale jen ta, která server doporučuje zaúčtovat
     * ({@see POSTABLE}). `foreign_found` a `mismatch_review` nezaúčtuje nikdy, ani když
     * klient pošle true. Běží v transakci volajícího, výjimka zápisu ji celou odvolá.
     *
     * @param list<array<string,mixed>> $assessments výstup {@see assess()} spočítaný v téže transakci
     * @param array<string,bool> $selected klíč období => vyrovnat?
     * @param array<string,mixed> $meta auditní meta (user_id, ip, user_agent)
     * @param array<string,array<string,mixed>> $submissions klíč období => řádek podání (vazba běhu)
     * @return list<array{period_key:string, recommendation:string, status:string, entry_id:?int, settlement:float}>
     */
    public function apply(int $supplierId, array $assessments, array $selected, string $trigger, array $meta, array $submissions = []): array
    {
        $out = [];
        foreach ($assessments as $a) {
            $key = (string) $a['period_key'];
            if (($selected[$key] ?? false) !== true) {
                continue;
            }
            if (!in_array($a['recommendation'], self::POSTABLE, true)) {
                $out[] = ['period_key' => $key, 'recommendation' => $a['recommendation'], 'status' => 'skipped',
                          'entry_id' => $a['entry_id'], 'settlement' => (float) $a['settlement']];
                continue;
            }
            $result = $this->clearing->postForPeriod($supplierId, (int) $a['year'], (int) $a['month'], $meta + [
                'trigger'     => $trigger,
                'period_type' => $a['period_type'],
                'submission'  => $submissions[$key] ?? null,
            ]);
            $out[] = ['period_key' => $key, 'recommendation' => $a['recommendation'], 'status' => (string) $result['status'],
                      'entry_id' => $result['entry_id'], 'settlement' => (float) $result['settlement']];
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $status výstup {@see VatClearingService::status()}
     * @param list<array<string,mixed>> $foreign
     */
    private static function contentRecommendation(array $status, array $foreign): string
    {
        $inside = array_filter($foreign, static fn (array $f): bool => $f['inside_period']);
        $after = array_filter($foreign, static fn (array $f): bool => !$f['inside_period']);
        if ($status['entry_id'] !== null) {
            if ($after !== []) {
                return self::MISMATCH_REVIEW;
            }
            return $status['freshness'] === VatClearingService::FRESHNESS_OK ? self::ALREADY_CLEARED : self::RECOMPUTE;
        }
        // Bez vlastního dokladu říká `freshness` jen to, zda na účtech daně zbývá
        // materiální částka (`missing`) nebo ne (`ok`).
        if ($status['freshness'] === VatClearingService::FRESHNESS_OK) {
            return $inside !== [] ? self::ALREADY_CLEARED : self::ZERO;
        }
        if ($after !== []) {
            return self::FOREIGN_FOUND;
        }
        if ($inside === []) {
            return self::POST;
        }
        // Převod 343 → 343 na analytiku mimo nastavené účty (POHODA převádí 343.100/343.200
        // na 343.000): náhled ho započte jako daň té analytiky, takže zbytek je přesně
        // částka převodu. Období je pak vyrovnané zdrojem, ne nesouladné.
        $transfers = array_sum(array_map(static fn (array $f): float => abs((float) $f['amount']),
            array_filter($inside, static fn (array $f): bool => $f['kind'] === 'transfer')));
        if ($transfers > 0 && abs(abs((float) $status['settlement']) - $transfers) <= VatClearingService::MATERIALITY) {
            return self::ALREADY_CLEARED;
        }
        return self::MISMATCH_REVIEW;
    }

    /**
     * @param array<string,mixed> $status
     * @return list<array{entry_id:int, entry_date:string, document_no:?string, description:?string, kind:string, amount:float, inside_period:bool, taken_over:bool, origin:?string}>
     */
    private function foreignClearings(int $supplierId, array $status, string $settlementAccount): array
    {
        $start = (string) $status['period_start'];
        $end = (string) $status['period_end'];
        $windowEnd = (new \DateTimeImmutable($end))->modify('first day of this month')
            ->modify('+' . self::FOREIGN_WINDOW_MONTHS . ' month')->modify('last day of this month')->format('Y-m-d');
        $periodType = (string) $status['period_type'];
        $excluded = implode(', ', array_map(static fn (string $s): string => "'{$s}'", self::NOT_FOREIGN_SOURCES));

        $stmt = $this->db->pdo()->prepare(
            "SELECT e.id, e.entry_date, e.document_no, e.description,
                    x.settle_lines, x.settle_net, x.transfer_amount, x.other_lines, x.tax_debits, x.tax_credits,
                    " . TakenOverRecord::journalEntrySql('e') . " AS taken_over,
                    " . self::originSql('e') . " AS origin
               FROM (SELECT l.entry_id,
                            SUM(a.account_code = ?) AS settle_lines,
                            SUM(CASE WHEN a.account_code = ? THEN CASE WHEN l.side = 'credit' THEN l.signed_amount ELSE -l.signed_amount END ELSE 0 END) AS settle_net,
                            SUM(CASE WHEN a.account_code LIKE '343%' AND a.account_code <> ? AND l.side = 'debit' THEN l.signed_amount ELSE 0 END) AS transfer_amount,
                            SUM(a.account_code LIKE '343%' AND a.account_code <> ? AND l.side = 'debit') AS tax_debits,
                            SUM(a.account_code LIKE '343%' AND a.account_code <> ? AND l.side = 'credit') AS tax_credits,
                            SUM(a.account_code NOT LIKE '343%') AS other_lines
                       FROM journal_entries je
                       JOIN journal_entry_lines l ON l.entry_id = je.id AND l.supplier_id = je.supplier_id
                       JOIN chart_of_accounts a  ON a.id = l.account_id
                      WHERE je.supplier_id = ? AND je.entry_date BETWEEN ? AND ?
                        AND je.posted_at IS NOT NULL
                        AND je.source_type NOT IN ({$excluded})
                      GROUP BY l.entry_id) x
               JOIN journal_entries e ON e.id = x.entry_id AND e.supplier_id = ?
              WHERE x.settle_lines > 0 OR (x.other_lines = 0 AND x.tax_debits > 0 AND x.tax_credits > 0)
              ORDER BY e.entry_date, e.id"
        );
        $stmt->execute([
            $settlementAccount, $settlementAccount, $settlementAccount, $settlementAccount, $settlementAccount,
            $supplierId, $start, $windowEnd, $supplierId,
        ]);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $date = substr((string) $row['entry_date'], 0, 10);
            $inside = $date <= $end;
            // Zápis ke konci POZDĚJŠÍHO zdaňovacího období je vyrovnáním toho období.
            if (!$inside && $date === VatClearingService::periodBounds((int) substr($date, 0, 4), (int) substr($date, 5, 2), $periodType)[1]) {
                continue;
            }
            $settles = (int) $row['settle_lines'] > 0;
            $out[] = [
                'entry_id'      => (int) $row['id'],
                'entry_date'    => $date,
                'document_no'   => $row['document_no'] !== null ? (string) $row['document_no'] : null,
                'description'   => $row['description'] !== null ? (string) $row['description'] : null,
                'kind'          => $settles ? 'settlement' : 'transfer',
                'amount'        => round($settles ? (float) $row['settle_net'] : (float) $row['transfer_amount'], 2),
                'inside_period' => $inside,
                'taken_over'    => (bool) $row['taken_over'],
                'origin'        => $row['origin'] !== null ? (string) $row['origin'] : null,
            ];
        }
        if ($status['taken_over']) {
            array_push($out, ...$this->foreignPayments($supplierId, $end, $windowEnd, $settlementAccount));
        }
        return $out;
    }

    /**
     * Úhrada daně bankou na jinou analytiku 343, než je zúčtovací účet MyÚčta, po konci
     * převzatého období. POHODA daň na zúčtovací účet nepřevádí a platí ji rovnou na svůj
     * účet zúčtování s FÚ (typicky 343.000): takové období zdroj vypořádal a zúčtovací
     * doklad MyÚčta by daň v převzatém deníku převedl podruhé na jiný účet.
     * Řádek úhrady rozpoznává {@see Vat343Turnover::settlementLineSql()}.
     *
     * @return list<array<string,mixed>>
     */
    private function foreignPayments(int $supplierId, string $periodEnd, string $windowEnd, string $settlementAccount): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT e.id, e.entry_date, e.document_no, e.description,
                    SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS paid,
                    " . TakenOverRecord::journalEntrySql('e') . " AS taken_over,
                    " . self::originSql('e') . " AS origin
               FROM journal_entries e
               JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
               JOIN chart_of_accounts a  ON a.id = l.account_id
              WHERE e.supplier_id = ? AND e.entry_date > ? AND e.entry_date <= ?
                AND e.posted_at IS NOT NULL AND e.source_type = 'bank'
                AND a.account_code LIKE '343%' AND a.account_code <> ?
                AND " . Vat343Turnover::settlementLineSql('l', 'e') . "
              GROUP BY e.id, e.supplier_id, e.entry_date, e.document_no, e.description
              ORDER BY e.entry_date, e.id"
        );
        $stmt->execute([$supplierId, $periodEnd, $windowEnd, $settlementAccount]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = [
                'entry_id'      => (int) $row['id'],
                'entry_date'    => substr((string) $row['entry_date'], 0, 10),
                'document_no'   => $row['document_no'] !== null ? (string) $row['document_no'] : null,
                'description'   => $row['description'] !== null ? (string) $row['description'] : null,
                'kind'          => 'payment',
                'amount'        => round((float) $row['paid'], 2),
                'inside_period' => false,
                'taken_over'    => (bool) $row['taken_over'],
                'origin'        => $row['origin'] !== null ? (string) $row['origin'] : null,
            ];
        }
        return $out;
    }

    /**
     * Id účtů pro odkaz na kartu účtu v náhledu.
     *
     * @param list<string> $codes
     * @return array<string,int>
     */
    private function accountIds(int $supplierId, array $codes): array
    {
        $codes = array_values(array_unique($codes));
        if ($codes === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT account_code, id FROM chart_of_accounts WHERE supplier_id = ? AND account_code IN ('
                . implode(', ', array_fill(0, count($codes), '?')) . ')'
        );
        $stmt->execute([$supplierId, ...$codes]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** Název programu, ze kterého je zápis převzatý (podle mapy převodu), jinak NULL. */
    private static function originSql(string $alias): string
    {
        $cases = [];
        foreach (TakenOverRecord::MAPS as $map => $kinds) {
            $kindSql = implode(', ', array_map(static fn (string $k): string => "'{$k}'", (array) $kinds[TakenOverRecord::JOURNAL_ENTRY]));
            $program = str_replace('_import_map', '', $map);
            $cases[] = "WHEN EXISTS (SELECT 1 FROM {$map} om WHERE om.supplier_id = {$alias}.supplier_id AND om.kind IN ({$kindSql}) AND om.target_id = {$alias}.id) THEN '{$program}'";
        }
        return 'CASE ' . implode(' ', $cases) . ' ELSE NULL END';
    }

    /**
     * Kumulativní zůstatek daňových účtů 343 kromě zúčtovacího ke konci období (Dal − MD):
     * kolik daně v knihách k tomu dni čeká na vyrovnání, včetně starších období.
     */
    private function unsettledBalance(int $supplierId, string $periodEnd, string $settlementAccount): float
    {
        $accounts = $this->db->pdo()->prepare(
            "SELECT id FROM chart_of_accounts WHERE supplier_id = ? AND account_code LIKE '343%' AND account_code <> ?"
        );
        $accounts->execute([$supplierId, $settlementAccount]);
        $ids = array_map('intval', $accounts->fetchAll(PDO::FETCH_COLUMN) ?: []);
        if ($ids === []) {
            return 0.0;
        }
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM(CASE WHEN l.side = 'credit' THEN l.signed_amount ELSE -l.signed_amount END), 0)
               FROM journal_entry_lines l
               JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
              WHERE l.supplier_id = ? AND l.account_id IN ({$marks})
                AND e.posted_at IS NOT NULL AND e.entry_date <= ?"
        );
        $stmt->execute([$supplierId, ...$ids, $periodEnd]);
        return round((float) $stmt->fetchColumn(), 2);
    }

    /** Vlastní daň (+) nebo nadměrný odpočet (−) podle přiznání, které by sestavilo MyÚčto. */
    private function taxDue(int $supplierId, int $year, int $month, string $periodType): ?float
    {
        if ($this->dph === null) {
            return null;
        }
        try {
            $summary = $this->dph->build($supplierId, $year, $month, $periodType)['summary'];
        } catch (\Throwable $e) {
            if (\MyInvoice\Infrastructure\Database\TransactionFailure::aborted($e)) {
                throw $e;
            }
            return null;
        }
        return isset($summary['tax_due']) ? round((float) $summary['tax_due'], 2) : null;
    }
}
