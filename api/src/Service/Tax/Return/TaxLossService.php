<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Service\Accounting\FiscalCalendar;
use MyInvoice\Service\Accounting\FiscalPeriodKey;

/**
 * Evidence daňových ztrát §34 ZDP (Fáze E, audit 2026-07) — FO i PO.
 *
 * Ztráta vzniká automaticky při finalizaci přiznání se záporným základem (tax_losses)
 * a v dalších letech se uplatňuje (tax_loss_applications, FIFO od nejstarší). Zbývající
 * zůstatek každé ztráty = amount − Σ applications. Uplatnit lze v 5 zdaňovacích obdobích
 * bezprostředně následujících po období vzniku (origin_year+1 … origin_year+5; období před návratem
 * z hospodářského roku na kalendářní se nepočítá, {@see TaxLossAllocationPlan::eligibleOrigin()}).
 *
 * Uplatnění je vázané na rok uplatnění (applied_year), takže re-finalizace téhož roku je
 * idempotentní (nejprve se smažou dosavadní uplatnění daného roku, pak zapíšou znovu).
 *
 * ── Zpětné uplatnění (§ 34 odst. 1 ve znění novely 299/2020) ────────────────────────
 * Od roku 2020 lze ztrátu odečíst i ve 2 obdobích bezprostředně PŘEDCHÁZEJÍCÍCH období
 * jejího vzniku, nejvýše však v souhrnné výši 30 000 000 Kč. Systém to neuměl vůbec:
 * okno bylo natvrdo `origin_year <= year - 1`, takže poplatník, kterému vznikla ztráta,
 * neměl jak snížit daň už zaplacenou za předchozí roky — a šlo o peníze navíc, které
 * systém neuměl ani navrhnout.
 *
 * Zpětné uplatnění se v evidenci liší jen tím, že `applied_year < origin_year`; mechanika
 * (FIFO, idempotence per rok, zákaz snížení ztráty pod uplatněné) zůstává stejná. Navenek
 * se provede DODATEČNÝM přiznáním za dřívější rok, což systém už umí.
 *
 * Pořadí FIFO (origin_year ASC) přitom dává správnou přednost: dopředu přenášené starší
 * ztráty se spotřebují dřív než ztráta budoucí, protože ta má vyšší `origin_year`. Zpětné
 * uplatnění je navíc PRÁVO, ne povinnost — systém ho nabídne, ale sám nikdy nezaúčtuje
 * dodatečné přiznání za uzavřený rok.
 */
final class TaxLossService
{
    public const LOSS_USED = 'Převzatou ztrátu už uplatnilo pozdější přiznání. Nejdřív zrušte uplatnění v přiznání za rok: ';

    public function __construct(private readonly Connection $db, private readonly TaxConstantsRepository $constants) {}

    /**
     * Karta „Daňové ztráty" pro FE: seznam ztrát se zůstatkem a expirací + FIFO návrh
     * uplatnění pro daný rok.
     *
     * @return array{
     *   losses: list<array{origin_year:int,amount:float,applied:float,remaining:float,expires_year:int,applicable:bool}>,
     *   available_total: float, suggested: float, year: int, carry_years: int
     * }
     */
    public function card(int $supplierId, int $year, string $type): array
    {
        $periods = $this->periods($supplierId, $type);
        $rows = self::withCarrybackLimit($this->rows($supplierId, $type), $periods);
        $c = $this->constants->forYear($this->constantsYear($supplierId, $type, $year));
        $carryYears = (int) ($c['tax_loss_carry_years'] ?? 5);
        $carrybackYears = (int) ($c['tax_loss_carryback_years'] ?? 0);
        $carrybackLimit = (float) ($c['tax_loss_carryback_limit'] ?? 0);
        $calendar = self::calendar($periods);

        $losses = [];
        $available = 0.0;
        $carrybackAvailable = 0.0;
        foreach ($rows as $r) {
            $remaining = round((float) $r['amount'] - (float) $r['applied'], 2);
            $originYear = (int) $r['origin_year'];
            $eligible = TaxLossAllocationPlan::eligibleLoss($r, $year, $carryYears, $carrybackYears, $calendar);
            $forward = $remaining > 0 && FiscalPeriodKey::compare($originYear, $year) < 0 && $eligible;

            // Zpětné uplatnění: ztráta vznikla POZDĚJI než rok, do kterého se odečítá,
            // nejvýš však o `carrybackYears` období — a jen do zbývajícího stropu 30 mil.
            $carrybackRoom = $carrybackYears > 0
                ? round(max(0.0, $carrybackLimit - $this->carriedBackTotal($supplierId, $type, $originYear)), 2)
                : 0.0;
            $backward = $remaining > 0 && $carrybackYears > 0
                && FiscalPeriodKey::compare($originYear, $year) > 0 && $eligible
                && $carrybackRoom > 0;

            if ($forward) {
                $available = round($available + $remaining, 2);
            }
            if ($backward) {
                $carrybackAvailable = round($carrybackAvailable + min($remaining, $carrybackRoom), 2);
            }

            $losses[] = [
                'origin_year' => $originYear,
                'amount' => round((float) $r['amount'], 2),
                'applied' => round((float) $r['applied'], 2),
                'remaining' => $remaining,
                'expires_year' => TaxLossAllocationPlan::lastForwardYear($originYear, $carryYears, $calendar),
                'applicable' => $forward,
                'carryback_applicable' => $backward,
                'carryback_room' => $carrybackRoom,
                // Ručně zaevidovaná ztráta (bez přiznání v MyÚčtu) jde v kartě upravit a smazat.
                'editable' => ($r['source_return_id'] ?? null) === null,
                'starts_on' => $r['origin_starts_on'] ?? null,
                'ends_on' => $r['origin_ends_on'] ?? null,
                'applied_opening' => round((float) ($r['applied_opening'] ?? 0), 2),
                'applied_opening_year' => isset($r['applied_opening_year']) ? (int) $r['applied_opening_year'] : null,
            ];
        }

        return [
            'losses' => $losses,
            'available_total' => $available,
            // Návrh drží jen DOPŘEDNÉ uplatnění. Zpětné je právo vázané na podání
            // dodatečného přiznání za uzavřený rok — přednabídnout ho jako samozřejmost
            // by uživatele tlačilo k úkonu, který musí zvážit sám.
            'suggested' => $available,
            'carryback_available_total' => $carrybackAvailable,
            'year' => $year,
            'carry_years' => $carryYears,
            'carryback_years' => $carrybackYears,
            'carryback_limit' => $carrybackLimit,
        ];
    }

    /**
     * Pravidla odečtu ztráty (5 období vpřed, 2 zpět, limit 30 mil. Kč) se berou ze stejného roku jako sazba daně, tedy
     * u DPPO podle prvního dne období ({@see TaxPeriodShape::constantsYear()}). Zákon rok na období uplatnění neváže:
     * znění § 34 odst. 1 ZDP se volí podle KONCE období, za které ztráta VZNIKLA (čl. III zák. č. 299/2020 Sb., období
     * skončená ode dne 30. 6. 2020), a hodnoty jsou ve všech podporovaných letech stejné, výběr roku tedy výsledek nemění.
     * Změní-li je novela, rozhodne o výběru její přechodné ustanovení. Jediný rok pro celé přiznání je důležitý i kvůli
     * zámkům: druhý řádek konstant by různé firmy zamykaly v opačném pořadí.
     */
    private function constantsYear(int $supplierId, string $type, int $year): int
    {
        return $type === 'po'
            ? TaxPeriodShape::constantsYear((new AccountingPeriodRepository($this->db))->findByYear($supplierId, $year), $year)
            : $year;
    }

    /** @return array<string,mixed> */
    private function exactConstants(int $supplierId, string $type, int $year, bool $currentRead): array
    {
        try {
            return $this->constants->forExactYear($this->constantsYear($supplierId, $type, $year), $currentRead);
        } catch (\OutOfRangeException $e) {
            throw new TaxReturnException('missing_tax_constants', $e->getMessage(), 422);
        }
    }

    /**
     * @param bool $lockConstants zamykající čtení konstant pro zápis přiznání, volající musí mít otevřenou transakci.
     *        Řádek konstant je společný všem firmám: kdyby ho zamykalo i čtení, dvě firmy s opačným pořadím let by se zablokovaly.
     */
    public function dppoAppendixCard(int $supplierId, int $year, array $period, float $requested, float $yearLoss, bool $lockConstants = false): array
    {
        $constants = $this->exactConstants($supplierId, 'po', $year, $lockConstants);
        $carryYears = (int) ($constants['tax_loss_carry_years'] ?? 0);
        $carrybackYears = (int) ($constants['tax_loss_carryback_years'] ?? 0);
        $carrybackLimit = (float) ($constants['tax_loss_carryback_limit'] ?? 0);
        $periods = $this->periods($supplierId, 'po');
        $calendar = self::calendar($periods);
        $q=$this->db->pdo()->prepare('SELECT tl.id,tl.origin_year,tl.origin_starts_on,tl.origin_ends_on,tl.period_proof_kind,tl.period_proof_hash,tl.amount,tl.source_return_id,
                COALESCE(SUM(CASE WHEN ' . FiscalPeriodKey::sqlOrdinal('a.applied_year') . '<? THEN a.amount ELSE 0 END),0) AS applied_before_period,
                COALESCE(SUM(CASE WHEN a.applied_year<>? THEN a.amount ELSE 0 END),0) AS applied,
                COALESCE(SUM(CASE WHEN ' . self::earlier('a.applied_year', 'tl.origin_year') . ' AND a.applied_year<>? THEN a.amount ELSE 0 END),0) AS carried_back
            FROM tax_losses tl LEFT JOIN tax_loss_applications a ON a.loss_id=tl.id
            WHERE tl.supplier_id=? AND tl.taxpayer_type=? AND tl.origin_year<>?
            GROUP BY tl.id,tl.origin_year,tl.origin_starts_on,tl.origin_ends_on,tl.period_proof_kind,tl.period_proof_hash,tl.amount,tl.source_return_id
            ORDER BY tl.origin_year,tl.id');
        $q->execute([FiscalPeriodKey::ordinal($year),$year,$year,$supplierId,'po',$year]);
        return DppoLossAppendix::build($supplierId,'po',$year,$period,self::withCarrybackLimit($q->fetchAll(\PDO::FETCH_ASSOC),$periods),$requested,$yearLoss,$carryYears,$carrybackYears,$carrybackLimit,$calendar);
    }

    /**
     * Tabulka E přiznání DPPO 500 ({@see DppoLossAppendix::buildLedger()}): ztráty uplatnitelné
     * v roce `$year` s obdobím vzniku z evidence, z účetního období MyÚčta, jinak kalendářní rok.
     *
     * @param array{starts_on:string,ends_on:string} $period zdaňovací období přiznání
     */
    public function dppoLedgerAppendixCard(int $supplierId, int $year, array $period, float $requested, float $yearLoss): array
    {
        $constants = $this->exactConstants($supplierId, 'po', $year, false);
        $carryYears = (int) ($constants['tax_loss_carry_years'] ?? 5);
        $carrybackYears = (int) ($constants['tax_loss_carryback_years'] ?? 0);
        $carrybackLimit = (float) ($constants['tax_loss_carryback_limit'] ?? 0);
        $periods = $this->periods($supplierId, 'po');
        $calendar = self::calendar($periods);
        $q = $this->db->pdo()->prepare('SELECT tl.id, tl.origin_year, tl.amount,
                COALESCE(tl.origin_starts_on, ap.starts_on, CONCAT(tl.origin_year, \'-01-01\')) AS period_starts_on,
                COALESCE(tl.origin_ends_on, ap.ends_on, CONCAT(tl.origin_year, \'-12-31\')) AS period_ends_on,
                COALESCE(SUM(CASE WHEN ' . FiscalPeriodKey::sqlOrdinal('a.applied_year') . ' < ? THEN a.amount ELSE 0 END), 0) AS applied_before_period,
                COALESCE(SUM(CASE WHEN a.applied_year <> ? THEN a.amount ELSE 0 END), 0) AS applied,
                COALESCE(SUM(CASE WHEN ' . self::earlier('a.applied_year', 'tl.origin_year') . ' AND a.applied_year <> ? THEN a.amount ELSE 0 END), 0) AS carried_back
            FROM tax_losses tl
            LEFT JOIN tax_loss_applications a ON a.loss_id = tl.id
            LEFT JOIN accounting_periods ap ON ap.supplier_id = tl.supplier_id AND ap.fiscal_year = tl.origin_year
            WHERE tl.supplier_id = ? AND tl.taxpayer_type = \'po\' AND tl.origin_year <> ?
            GROUP BY tl.id, tl.origin_year, tl.amount, period_starts_on, period_ends_on
            ORDER BY tl.origin_year, tl.id');
        $q->execute([FiscalPeriodKey::ordinal($year), $year, $year, $supplierId, $year]);
        return DppoLossAppendix::buildLedger($year, $period, self::withCarrybackLimit($q->fetchAll(\PDO::FETCH_ASSOC), $periods), $requested, $yearLoss, $carryYears, $carrybackYears, $carrybackLimit, $calendar);
    }

    /**
     * Příloha k ř. 44 DPFDP7 (VetaM): rozpis uplatňované ztráty podle let vzniku. Rozdělení
     * je stejné FIFO jako při finalizaci ({@see TaxLossAllocationPlan::build}); uplatnění
     * v tomtéž roce (re-finalizace) se do sloupce 3 nepočítá. Sloupce podle zkušebního EPO
     * (8. 12. 2026): 1 období vzniku, 2 výše ztráty, 3 uplatněno v jiných obdobích,
     * 4 uplatňováno nyní, 5 = 2 − 3 − 4. Prázdný seznam, když evidence odpočet celý nepokryje.
     *
     * @return list<array{period:string,amount:float,applied_before:float,applied_now:float,remaining:float}>
     */
    public function dpfoAppendixRows(int $supplierId, int $year, float $appliedNow): array
    {
        if ($appliedNow <= 0.0) {
            return [];
        }
        $c = $this->constants->forYear($year);
        $q = $this->db->pdo()->prepare(
            "SELECT tl.id, tl.origin_year, tl.amount,
                    COALESCE(SUM(CASE WHEN a.applied_year <> ? THEN a.amount ELSE 0 END), 0) AS applied,
                    COALESCE(SUM(CASE WHEN " . self::earlier('a.applied_year', 'tl.origin_year') . " AND a.applied_year <> ? THEN a.amount ELSE 0 END), 0) AS carried_back
               FROM tax_losses tl
          LEFT JOIN tax_loss_applications a ON a.loss_id = tl.id
              WHERE tl.supplier_id = ? AND tl.taxpayer_type = 'fo'
           GROUP BY tl.id, tl.origin_year, tl.amount
           ORDER BY tl.origin_year, tl.id"
        );
        $q->execute([$year, $year, $supplierId]);
        $losses = array_column(self::withCarrybackLimit($q->fetchAll(\PDO::FETCH_ASSOC), []), null, 'id');
        $plan = TaxLossAllocationPlan::build(
            array_values($losses),
            $year,
            $appliedNow,
            (int) ($c['tax_loss_carry_years'] ?? 5),
            (int) ($c['tax_loss_carryback_years'] ?? 0),
            (float) ($c['tax_loss_carryback_limit'] ?? 0),
        );
        if ($plan['unallocated_cents'] !== '0') {
            return [];
        }
        $rows = [];
        foreach ($plan['chunks'] as $chunk) {
            $loss = $losses[$chunk['loss_id']];
            $amount = round((float) $loss['amount'], 2);
            $before = round((float) $loss['applied'], 2);
            $now = (float) TaxLossAllocationPlan::amount($chunk['amount_cents']);
            $rows[] = [
                'period' => (string) $chunk['origin_year'],
                'amount' => $amount,
                'applied_before' => $before,
                'applied_now' => $now,
                'remaining' => round($amount - $before - $now, 2),
            ];
        }
        return $rows;
    }

    /**
     * Ztráty vzniklé do období `$year` včetně, které po něm ještě půjde odečíst dopředu. Uplatnění v pozdějších
     * obdobích se neodečítá: k rozvahovému dni ztráta ještě trvala.
     */
    public function carryforwardAfter(int $supplierId, string $type, int $year): float
    {
        $q = $this->db->pdo()->prepare(
            'SELECT tl.origin_year, tl.amount, COALESCE(SUM(a.amount), 0) AS applied
               FROM tax_losses tl
          LEFT JOIN tax_loss_applications a ON a.loss_id = tl.id AND ' . FiscalPeriodKey::sqlOrdinal('a.applied_year') . ' <= ?
              WHERE tl.supplier_id = ? AND tl.taxpayer_type = ? AND ' . FiscalPeriodKey::sqlOrdinal('tl.origin_year') . ' <= ?
           GROUP BY tl.id, tl.origin_year, tl.amount'
        );
        $q->execute([FiscalPeriodKey::ordinal($year), $supplierId, $type, FiscalPeriodKey::ordinal($year)]);
        $losses = $q->fetchAll(\PDO::FETCH_ASSOC);
        if ($losses === []) {
            return 0.0;
        }
        $carryYears = (int) ($this->constants->forYear($this->constantsYear($supplierId, $type, $year))['tax_loss_carry_years'] ?? 5);
        $calendar = self::calendar($this->periods($supplierId, $type));
        $total = '0';
        foreach ($losses as $loss) {
            if (FiscalPeriodKey::compare(TaxLossAllocationPlan::lastForwardYear((int) $loss['origin_year'], $carryYears, $calendar), $year) <= 0) {
                continue;
            }
            $total = bcadd($total, bcsub(TaxLossAllocationPlan::cents($loss['amount']), TaxLossAllocationPlan::cents($loss['applied']), 0), 0);
        }
        return (float) TaxLossAllocationPlan::amount($total);
    }

    /** Dosud zpětně uplatněná část ztráty daného roku (applied_year < origin_year). */
    private function carriedBackTotal(int $supplierId, string $type, int $originYear): float
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COALESCE(SUM(a.amount), 0)
               FROM tax_losses l
               JOIN tax_loss_applications a ON a.loss_id = l.id
              WHERE l.supplier_id = ? AND l.taxpayer_type = ? AND l.origin_year = ?
                AND ' . self::earlier('a.applied_year', 'l.origin_year') . ''
        );
        $stmt->execute([$supplierId, $type, $originYear]);

        return round((float) $stmt->fetchColumn(), 2);
    }

    /**
     * Rekonciliace evidence ztrát při finalizaci přiznání (idempotentně dle roku):
     *  1) zruší dosavadní uplatnění tohoto roku (re-finalizace),
     *  2) zaeviduje/zruší ztrátu vzniklou v tomto roce (yearLoss),
     *  3) FIFO uplatní appliedLoss proti nejstarším uplatnitelným ztrátám.
     */
    public function reconcileFinalize(int $supplierId, string $type, int $year, float $yearLoss, float $appliedLoss, ?int $returnId): void
    {
        (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $type, $year, $yearLoss, $appliedLoss, $returnId): void {
            $this->lockNativeContext($supplierId, $type);
            $this->reconcileFinalizeInTransaction($supplierId, $type, $year, $yearLoss, $appliedLoss, $returnId);
        });
    }

    private function reconcileFinalizeInTransaction(int $supplierId, string $type, int $year, float $yearLoss, float $appliedLoss, ?int $returnId): void
    {
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            // (1) zrušit dosavadní uplatnění tohoto roku
            $pdo->prepare('DELETE FROM tax_loss_applications WHERE supplier_id = ? AND taxpayer_type = ? AND applied_year = ?')
                ->execute([$supplierId, $type, $year]);

            $this->assertLossAmountCanBeSet($supplierId, $type, $year, $yearLoss);

            // (2) ztráta vzniklá v tomto roce
            if ($yearLoss > 0) {
                $pdo->prepare(
                    'INSERT INTO tax_losses (supplier_id, taxpayer_type, origin_year, amount, source_return_id)
                     VALUES (?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE amount = VALUES(amount), source_return_id = VALUES(source_return_id)'
                )->execute([$supplierId, $type, $year, round($yearLoss, 2), $returnId]);
            } else {
                // Rok už ztrátu netvoří — smaž auto-založený záznam, pokud ho nikdo neuplatnil.
                $pdo->prepare(
                    'DELETE FROM tax_losses
                      WHERE supplier_id = ? AND taxpayer_type = ? AND origin_year = ?
                        AND NOT EXISTS (SELECT 1 FROM tax_loss_applications a WHERE a.loss_id = tax_losses.id)'
                )->execute([$supplierId, $type, $year]);
            }

            // (3) FIFO uplatnění ztráty minulých let
            if ($appliedLoss > 0) {
                $this->consumeFifo($supplierId, $type, $year, round($appliedLoss, 2), $returnId);
            }

            if ($ownTx) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Ztráta roku, za který přiznání v systému není (vznikla před převzetím účetnictví):
     * jen výše vzniklé ztráty, bez zásahu do uplatnění. Uplatnění v dalších letech
     * zapíše {@see reconcileFinalize()} přiznání roku uplatnění.
     * Toto rozhraní eviduje kalendářní originYear; hospodářské ani zkrácené období nepopisuje.
     */
    public function registerOpeningLoss(int $supplierId, string $type, int $originYear, float $amount): void
    {
        (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $type, $originYear, $amount): void {
            $this->lockNativeContext($supplierId, $type);
            $amount = round(max(0.0, $amount), 2);
            $this->assertLossAmountCanBeSet($supplierId, $type, $originYear, $amount);
            $this->db->pdo()->prepare(
                'INSERT INTO tax_losses (supplier_id, taxpayer_type, origin_year, amount, source_return_id)
                 VALUES (?, ?, ?, ?, NULL)
                 ON DUPLICATE KEY UPDATE amount = VALUES(amount)'
            )->execute([$supplierId, $type, $originYear, $amount]);
        });
    }

    public function assertLossAmountCanBeSet(int $supplierId, string $type, int $year, float $yearLoss): void
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT a.amount
               FROM tax_losses l
               JOIN tax_loss_applications a ON a.loss_id = l.id
              WHERE l.supplier_id = ? AND l.taxpayer_type = ? AND l.origin_year = ?' . ($this->db->pdo()->inTransaction() ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId, $type, $year]);
        $usedCents = '0';
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $amount) $usedCents = bcadd($usedCents, TaxLossAllocationPlan::cents($amount), 0);
        $alreadyUsed = (float) TaxLossAllocationPlan::amount($usedCents);
        if ($alreadyUsed > round($yearLoss, 2)) {
            throw new \DomainException(
                'Daňovou ztrátu roku ' . FiscalPeriodKey::label($year) . ' nelze snížit na ' . number_format($yearLoss, 2, ',', ' ')
                . ' Kč; v pozdějších přiznáních je již uplatněno ' . number_format($alreadyUsed, 2, ',', ' ')
                . ' Kč. Nejprve znovu otevřete a opravte tato přiznání.'
            );
        }
    }

    /**
     * Uvolní vazby evidence při vrácení přiznání do draftu (reopen): zruší uplatnění
     * provedená v daném roce. Ztrátu vzniklou v roce ponecháváme (živý ledger; při
     * re-finalizaci se přepíše nebo smaže dle nového výsledku).
     */
    public function releaseReturn(int $supplierId, string $type, int $year): void
    {
        (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $type, $year): void {
            $this->lockNativeContext($supplierId, $type);
            $this->db->pdo()
                ->prepare('DELETE FROM tax_loss_applications WHERE supplier_id = ? AND taxpayer_type = ? AND applied_year = ?')
                ->execute([$supplierId, $type, $year]);
        });
    }

    /**
     * Uvolní ztrátu a uplatnění, které do evidence zapsalo zrušené převzetí podaného přiznání. Starší převzetí vlastníka
     * nezapisovala: záznam roku bez vlastníka patří převzetí, jen když rok nemá finální přiznání a ztrátu nezadal uživatel ručně.
     */
    public function releaseFiledImport(int $supplierId, int $year, int $returnId, bool $includeUnowned): void
    {
        $this->lockNativeContext($supplierId, 'po');
        $pdo = $this->db->pdo();
        $pdo->prepare('DELETE FROM tax_loss_applications WHERE supplier_id = ? AND taxpayer_type = \'po\' AND applied_year = ? AND (applied_return_id = ?'
                . ($includeUnowned ? ' OR applied_return_id IS NULL' : '') . ')')
            ->execute([$supplierId, $year, $returnId]);
        $q = $pdo->prepare('SELECT id FROM tax_losses WHERE supplier_id = ? AND taxpayer_type = \'po\' AND origin_year = ? AND (source_return_id = ?'
            . ($includeUnowned ? ' OR (source_return_id IS NULL AND period_proof_kind IS NULL)' : '') . ')');
        $q->execute([$supplierId, $year, $returnId]);
        $lossId = $q->fetchColumn();
        if ($lossId === false) {
            return;
        }
        $q = $pdo->prepare('SELECT DISTINCT applied_year FROM tax_loss_applications WHERE loss_id = ? ORDER BY applied_year');
        $q->execute([$lossId]);
        $years = $q->fetchAll(\PDO::FETCH_COLUMN);
        if ($years !== []) {
            throw new TaxReturnException('loss_already_applied', self::LOSS_USED . implode(', ', $years), 409);
        }
        $pdo->prepare('DELETE FROM tax_losses WHERE id = ?')->execute([$lossId]);
    }

    /**
     * FIFO spotřeba uplatňované ztráty. Okno zahrnuje jak DOPŘEDU přenášené ztráty
     * (origin_year < year), tak ZPĚTNÉ uplatnění ztráty vzniklé až po tomto roce
     * (§ 34 odst. 1, novela 299/2020) — u té se navíc hlídá souhrnný strop 30 mil. Kč.
     *
     * Řazení podle origin_year ASC dává správnou přednost: starší dopředu přenášené
     * ztráty se spotřebují dřív než ztráta budoucí, protože ta má vyšší origin_year.
     */
    private function consumeFifo(int $supplierId, string $type, int $year, float $toApply, ?int $returnId): void
    {
        $c = $this->constants->forYear($this->constantsYear($supplierId, $type, $year));
        $carryYears = (int) ($c['tax_loss_carry_years'] ?? 5);
        $carrybackYears = (int) ($c['tax_loss_carryback_years'] ?? 0);
        $carrybackLimit = (float) ($c['tax_loss_carryback_limit'] ?? 0);
        $periods = $this->periods($supplierId, $type);
        $calendar = self::calendar($periods);
        $pdo = $this->db->pdo();
        // FOR UPDATE (nález N4): zamkne řádky tax_losses po dobu transakce, aby souběžná
        // finalizace jiného přiznání téhož poplatníka nepočítala "remaining" ze zastaralého
        // stavu a neuplatnila tutéž ztrátu dvakrát (race condition).
        $stmt = $pdo->prepare(
            'SELECT tl.id, tl.origin_year, tl.amount,
                    COALESCE((SELECT SUM(a.amount) FROM tax_loss_applications a WHERE a.loss_id = tl.id), 0) AS applied,
                    COALESCE((SELECT SUM(a.amount) FROM tax_loss_applications a
                               WHERE a.loss_id = tl.id AND ' . self::earlier('a.applied_year', 'tl.origin_year') . '), 0) AS carried_back
               FROM tax_losses tl
              WHERE tl.supplier_id = ? AND tl.taxpayer_type = ?
                AND tl.origin_year <> ?
              ORDER BY tl.origin_year ASC, tl.id ASC
                FOR UPDATE'
        );
        $stmt->execute([$supplierId, $type, $year]);

        $plan = TaxLossAllocationPlan::build(self::withCarrybackLimit($stmt->fetchAll(\PDO::FETCH_ASSOC), $periods), $year, $toApply, $carryYears, $carrybackYears, $carrybackLimit, $calendar);
        $insert = $pdo->prepare(
            'INSERT INTO tax_loss_applications (supplier_id, taxpayer_type, loss_id, applied_year, applied_return_id, amount)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($plan['chunks'] as $chunk) {
            $insert->execute([$supplierId, $type, $chunk['loss_id'], $year, $returnId, TaxLossAllocationPlan::amount($chunk['amount_cents'])]);
        }
    }

    public function lockNativeContext(int $supplierId, string $type): void
    {
        if (!$this->db->pdo()->inTransaction()) throw new \LogicException('Loss allocation requires a caller transaction.');
        if (!in_array($type, ['fo', 'po'], true)) throw new \InvalidArgumentException('Invalid taxpayer type.');
        (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->lockPeriods($supplierId);
        foreach ([
            ['SELECT id FROM supplier WHERE id=? FOR UPDATE', [$supplierId]],
            ['SELECT id FROM income_tax_returns WHERE supplier_id=? AND taxpayer_type=? ORDER BY year,id FOR UPDATE', [$supplierId, $type]],
            ['SELECT id FROM tax_losses WHERE supplier_id=? AND taxpayer_type=? ORDER BY origin_year,id FOR UPDATE', [$supplierId, $type]],
            ['SELECT id FROM tax_loss_applications FORCE INDEX (idx_loss_app_applied) WHERE supplier_id=? AND taxpayer_type=? ORDER BY id FOR UPDATE', [$supplierId, $type]],
        ] as [$sql, $args]) {
            $q = $this->db->pdo()->prepare($sql); $q->execute($args); $q->fetchAll();
        }
    }

    /**
     * Uplatnění firmy a uplatnění jejích ztrát. Dva dotazy s vynuceným indexem: podmínka OR přes spojení
     * by při zamykajícím čtení prošla a zamkla uplatnění všech firem.
     *
     * @param list<int|string> $lossIds
     * @return list<array<string,mixed>>
     */
    private function applications(int $supplierId, string $type, array $lossIds, string $forUpdate): array
    {
        $q = $this->db->pdo()->prepare('SELECT * FROM tax_loss_applications FORCE INDEX (idx_loss_app_applied) WHERE supplier_id=? AND taxpayer_type=? ORDER BY id' . $forUpdate);
        $q->execute([$supplierId, $type]);
        $rows = array_column($q->fetchAll(\PDO::FETCH_ASSOC), null, 'id');
        if ($lossIds !== []) {
            $q = $this->db->pdo()->prepare('SELECT * FROM tax_loss_applications FORCE INDEX (idx_loss_app_loss) WHERE loss_id IN (' . implode(',', array_fill(0, count($lossIds), '?')) . ') ORDER BY id' . $forUpdate);
            $q->execute($lossIds);
            $rows += array_column($q->fetchAll(\PDO::FETCH_ASSOC), null, 'id');
        }
        ksort($rows);
        return array_values($rows);
    }

    public function allocationPlan(int $supplierId, string $type, int $year, float $requested, ?int $previousOwnerId, ?int $nextOwnerId, bool $lock = true): array
    {
        // Bez zámků jen pro náhled ({@see previewAllocationProblem()}): stejná pravidla jako finalizace.
        if ($lock) $this->lockNativeContext($supplierId, $type);
        $forUpdate = $lock ? ' FOR UPDATE' : '';
        $pdo = $this->db->pdo();
        $q = $pdo->prepare('SELECT id,year,status,inputs,computed FROM income_tax_returns WHERE supplier_id=? AND taxpayer_type=? ORDER BY year,id' . $forUpdate);
        $q->execute([$supplierId, $type]); $owners = array_column($q->fetchAll(\PDO::FETCH_ASSOC), null, 'id');
        $effective = (new \MyInvoice\Repository\TaxReturnRepository($this->db))->findLastFinalized($supplierId, $year, $type, null, $lock);
        if (($effective === null ? null : (int) $effective['id']) !== $previousOwnerId) $this->ownerChanged();
        if ($nextOwnerId !== null && (!isset($owners[$nextOwnerId]) || (int) $owners[$nextOwnerId]['year'] !== $year)) $this->ownerChanged();
        $q = $pdo->prepare('SELECT id,origin_year,origin_starts_on,origin_ends_on,period_proof_kind,period_proof_hash,amount,source_return_id FROM tax_losses WHERE supplier_id=? AND taxpayer_type=? ORDER BY origin_year,id' . $forUpdate);
        $q->execute([$supplierId, $type]); $losses = $q->fetchAll(\PDO::FETCH_ASSOC);
        $applications = $this->applications($supplierId, $type, array_column($losses, 'id'), $forUpdate);
        $lossById = array_column($losses, null, 'id'); $release = [];
        foreach ($applications as $app) {
            if ((int) $app['supplier_id'] !== $supplierId || $app['taxpayer_type'] !== $type || !isset($lossById[$app['loss_id']]) || bccomp(TaxLossAllocationPlan::cents($app['amount']), '0', 0) <= 0) $this->ownerChanged();
            if ((int) $app['applied_year'] !== $year) continue;
            $ownerId = $app['applied_return_id'] === null ? null : (int) $app['applied_return_id'];
            $imported = $previousOwnerId === null && $ownerId === $nextOwnerId && $ownerId !== null && $this->importedOwner($owners[$ownerId], $year);
            if ($ownerId === null || ($ownerId !== $previousOwnerId && !$imported)) $this->ownerChanged();
            $release[] = (int) $app['id'];
        }
        foreach ($losses as &$loss) {
            $applied = '0'; $back = '0';
            foreach ($applications as $app) if ((int) $app['loss_id'] === (int) $loss['id'] && !in_array((int) $app['id'], $release, true)) {
                $applied = bcadd($applied, TaxLossAllocationPlan::cents($app['amount']), 0);
                if (FiscalPeriodKey::compare((int) $app['applied_year'], (int) $loss['origin_year']) < 0) $back = bcadd($back, TaxLossAllocationPlan::cents($app['amount']), 0);
            }
            $loss['applied'] = TaxLossAllocationPlan::amount($applied); $loss['carried_back'] = TaxLossAllocationPlan::amount($back);
            if (bccomp(TaxLossAllocationPlan::cents($loss['amount']), $applied, 0) < 0) $this->ownerChanged();
        }
        unset($loss);
        $constants = []; $periods = []; $calendar = null;
        if (bccomp(TaxLossAllocationPlan::cents($requested), '0', 0) > 0) {
            $constants = $this->exactConstants($supplierId, $type, $year, $lock);
            foreach (['tax_loss_carry_years', 'tax_loss_carryback_years', 'tax_loss_carryback_limit'] as $key) if (!isset($constants[$key]) || !is_numeric($constants[$key]) || (float) $constants[$key] < 0) throw new TaxReturnException('missing_tax_constants', 'Pro přesnou alokaci ztráty chybějí ověřené konstanty.', 422);
            $q = $pdo->prepare('SELECT id,fiscal_year,starts_on,ends_on,before_year_change FROM accounting_periods WHERE supplier_id=? ORDER BY starts_on,id' . $forUpdate);
            $q->execute([$supplierId]); $periods = $q->fetchAll(\PDO::FETCH_ASSOC);
            $calendar = self::calendar($type === 'po' ? $periods : []);
            $losses = self::withCarrybackLimit($losses, $type === 'po' ? $periods : []);
            foreach ($losses as $loss) {
                if (!TaxLossAllocationPlan::eligibleLoss($loss, $year, (int) $constants['tax_loss_carry_years'], (int) $constants['tax_loss_carryback_years'], $calendar) || bccomp(TaxLossAllocationPlan::cents($loss['amount']), TaxLossAllocationPlan::cents($loss['applied']), 0) <= 0) continue;
                $this->assertPeriodChain($type, $year, $loss, $owners, $periods, $calendar);
            }
        }
        $plan = TaxLossAllocationPlan::build($losses, $year, $requested, (int) ($constants['tax_loss_carry_years'] ?? 0), (int) ($constants['tax_loss_carryback_years'] ?? 0), (float) ($constants['tax_loss_carryback_limit'] ?? 0), $calendar);
        return $plan + ['supplier_id' => $supplierId, 'taxpayer_type' => $type, 'year' => $year, 'previous_owner_id' => $previousOwnerId, 'next_owner_id' => $nextOwnerId, 'release_ids' => $release,
            'proof' => ['losses' => $losses, 'applications' => $applications, 'constants' => $constants, 'periods' => $periods]];
    }

    /**
     * Problém, na kterém by finalizace přiznání odmítla zadaný odečet ztráty (nedostatek
     * evidované ztráty, nedoložené období, neověřený vlastník), nebo null. Předfinalizační
     * kontrola z něj dělá blokující nález, aby `can_finalize` odpovídalo finalizaci.
     *
     * @return array{code:string,message:string}|null
     */
    public function previewAllocationProblem(int $supplierId, string $type, int $year, float $requested, ?int $previousOwnerId, ?int $nextOwnerId): ?array
    {
        try {
            $this->assertExact($this->allocationPlan($supplierId, $type, $year, $requested, $previousOwnerId, $nextOwnerId, false));
            return null;
        } catch (TaxReturnException $e) {
            return ['code' => $e->errorCode, 'message' => $e->getMessage()];
        }
    }

    public function currentAllocationPlan(int $supplierId, string $type, int $year, float $requested, ?int $ownerId): array
    {
        $plan = $this->allocationPlan($supplierId, $type, $year, $requested, $ownerId, $ownerId);
        $this->assertExact($plan); $chunks = []; $total = '0'; $constants = $plan['proof']['constants'];
        $byLoss = array_column($plan['proof']['losses'], null, 'id');
        foreach ($plan['proof']['applications'] as $app) if (in_array((int) $app['id'], $plan['release_ids'], true)) {
            $id = (int) $app['loss_id']; $amount = TaxLossAllocationPlan::cents($app['amount']);
            $chunks[$id] ??= ['loss_id' => $id, 'origin_year' => (int) $byLoss[$id]['origin_year'], 'amount_cents' => '0'];
            $chunks[$id]['amount_cents'] = bcadd($chunks[$id]['amount_cents'], $amount, 0); $total = bcadd($total, $amount, 0);
        }
        if ($total !== $plan['requested_cents']) $this->ownerChanged();
        $calendar = self::calendar($type === 'po' ? $plan['proof']['periods'] : []);
        foreach ($chunks as $chunk) {
            $single = TaxLossAllocationPlan::build([$byLoss[$chunk['loss_id']]], $year, (float) TaxLossAllocationPlan::amount($chunk['amount_cents']), (int) $constants['tax_loss_carry_years'], (int) $constants['tax_loss_carryback_years'], (float) $constants['tax_loss_carryback_limit'], $calendar);
            $this->assertExact($single);
        }
        $plan['chunks'] = array_values($chunks); return $plan;
    }

    public function reconcileExact(array $plan, float $yearLoss, ?array $originPeriod = null): void
    {
        (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($plan, $yearLoss, $originPeriod): void {
            $actual = $this->allocationPlan($plan['supplier_id'], $plan['taxpayer_type'], $plan['year'], (float) TaxLossAllocationPlan::amount($plan['requested_cents']), $plan['previous_owner_id'], $plan['next_owner_id']);
            if ($actual !== $plan) $this->ownerChanged();
            $this->assertExact($plan);
            foreach ($plan['proof']['losses'] as $loss) if ((int) $loss['origin_year'] === $plan['year'] && $loss['source_return_id'] !== null && (int) $loss['source_return_id'] !== $plan['previous_owner_id']) {
                $q = $this->db->pdo()->prepare('SELECT id,year,status,inputs,computed FROM income_tax_returns WHERE supplier_id=? AND taxpayer_type=? AND id=? FOR UPDATE');
                $q->execute([$plan['supplier_id'], $plan['taxpayer_type'], $loss['source_return_id']]); $owner = $q->fetch(\PDO::FETCH_ASSOC);
                if ($plan['previous_owner_id'] !== null || (int) $loss['source_return_id'] !== $plan['next_owner_id'] || !$owner || !$this->importedOwner($owner, $plan['year'])) $this->ownerChanged();
            }
            $pdo = $this->db->pdo();
            foreach ($plan['release_ids'] as $id) {
                $q = $pdo->prepare('DELETE FROM tax_loss_applications WHERE supplier_id=? AND taxpayer_type=? AND id=?');
                $q->execute([$plan['supplier_id'], $plan['taxpayer_type'], $id]); if ($q->rowCount() !== 1) $this->ownerChanged();
            }
            $this->assertLossAmountCanBeSet($plan['supplier_id'], $plan['taxpayer_type'], $plan['year'], $yearLoss);
            if ($yearLoss > 0) {
                $proof=$originPeriod===null?null:TaxLossPeriodProof::native($plan['supplier_id'],$plan['taxpayer_type'],$plan['year'],$originPeriod,$yearLoss,$plan['next_owner_id'],$plan['taxpayer_type']==='po'&&self::calendar($plan['proof']['periods'])->isBeforeSplit($plan['year']));
                $pdo->prepare('INSERT INTO tax_losses(supplier_id,taxpayer_type,origin_year,origin_starts_on,origin_ends_on,period_proof_kind,period_proof_hash,amount,source_return_id)VALUES(?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE origin_starts_on=VALUES(origin_starts_on),origin_ends_on=VALUES(origin_ends_on),period_proof_kind=VALUES(period_proof_kind),period_proof_hash=VALUES(period_proof_hash),amount=VALUES(amount),source_return_id=VALUES(source_return_id)')
                    ->execute([$plan['supplier_id'],$plan['taxpayer_type'],$plan['year'],$proof['starts_on']??null,$proof['ends_on']??null,$proof['kind']??null,$proof['proof_hash']??null,round($yearLoss,2),$plan['next_owner_id']]);
            } else {
                $pdo->prepare('DELETE FROM tax_losses WHERE supplier_id=? AND taxpayer_type=? AND origin_year=? AND NOT EXISTS(SELECT 1 FROM tax_loss_applications a WHERE a.loss_id=tax_losses.id)')
                    ->execute([$plan['supplier_id'], $plan['taxpayer_type'], $plan['year']]);
            }
            $insert = $pdo->prepare('INSERT INTO tax_loss_applications(supplier_id,taxpayer_type,loss_id,applied_year,applied_return_id,amount)VALUES(?,?,?,?,?,?)');
            foreach ($plan['chunks'] as $chunk) $insert->execute([$plan['supplier_id'], $plan['taxpayer_type'], $chunk['loss_id'], $plan['year'], $plan['next_owner_id'], TaxLossAllocationPlan::amount($chunk['amount_cents'])]);
            $this->assertPersistedPlan($plan);
        });
    }

    public function assertExact(array $plan): void
    {
        if (($plan['unallocated_cents'] ?? null) !== '0' || ($plan['allocated_cents'] ?? null) !== ($plan['requested_cents'] ?? null)) throw new TaxReturnException('loss_allocation_insufficient', 'Vypočtený odpočet ztráty nelze celý přiřadit k evidovaným ztrátám. Opravte výši odpočtu nebo doplňte evidenci.', 409);
    }

    public function assertPersistedPlan(array $plan): void
    {
        if (!$this->db->pdo()->inTransaction()) throw new \LogicException('Loss allocation requires a caller transaction.');
        $q = $this->db->pdo()->prepare('SELECT loss_id,amount,applied_return_id FROM tax_loss_applications FORCE INDEX (idx_loss_app_applied) WHERE supplier_id=? AND taxpayer_type=? AND applied_year=? ORDER BY loss_id,id FOR UPDATE');
        $q->execute([$plan['supplier_id'], $plan['taxpayer_type'], $plan['year']]); $actual = [];
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if ($row['applied_return_id'] === null || (int) $row['applied_return_id'] !== $plan['next_owner_id']) $this->ownerChanged();
            $actual[] = ['loss_id' => (int) $row['loss_id'], 'amount_cents' => TaxLossAllocationPlan::cents($row['amount'])];
        }
        $expected = array_map(static fn (array $chunk): array => array_intersect_key($chunk, array_flip(['loss_id', 'amount_cents'])), $plan['chunks']);
        usort($expected, static fn (array $a, array $b): int => $a['loss_id'] <=> $b['loss_id']);
        if ($actual !== $expected) $this->ownerChanged();
    }

    private function assertPeriodChain(string $type, int $year, array $loss, array $owners, array $periods, FiscalCalendar $calendar): void
    {
        $origin = (int) $loss['origin_year'];
        $source = $loss['source_return_id'] === null ? null : ($owners[(int) $loss['source_return_id']] ?? null);
        if ($loss['source_return_id'] !== null && ($source === null || (int) $source['year'] !== $origin || ($source['status'] !== 'final' && !$this->importedOwner($source, $origin)))) $this->ownerChanged();
        if ($type === 'fo') return;
        // Převzaté podané přiznání (import EPO XML) nemá snapshot výpočtu MyÚčta; období vzniku
        // dokládá samo podání, stejně jako u ručně zaevidované ztráty.
        $imported = $source !== null && $source['status'] !== 'final' && $this->importedOwner($source, $origin);
        if ($source !== null && !$imported) {
            if ($source['status'] !== 'final') $this->unsupportedPeriod();
            $snapshot = ($source['computed'] ?? null) === null ? null : TaxReturnSnapshotJson::decode((string) $source['computed']);
            $period = $snapshot['podklady']['period'] ?? null;
            if (!is_array($period) || !(self::wholeYearPeriod($period, $origin) || self::firstPeriod($period, $periods)
                || (self::knownException($calendar, $origin) && self::samePeriod($period, $periods, $origin)))) $this->unsupportedPeriod();
        }
        // Zdaňovací období před prvním účetním obdobím v MyÚčtu (účetnictví se vedlo jinde)
        // evidence nezná; počet období mezi vznikem a uplatněním dokládá ručně zaevidovaná nebo
        // převzatá ztráta. Mezery a jiná zkrácená období UVNITŘ vedení účetnictví v MyÚčtu dál blokují; zkrácené i prodloužené první
        // období firmy je jedno období, řetěz jím proto smí začínat. Období před změnou účetního roku a část roku před vstupem do likvidace lhůta přeskakuje.
        $first = $periods === [] ? null : (string) $periods[0]['starts_on'];
        [$low, $high] = FiscalPeriodKey::compare($origin, $year) < 0 ? [$origin, $year] : [$year, $origin];
        for ($item = $low; FiscalPeriodKey::compare($item, $high) <= 0; $item = $next) {
            $starts = $calendar->periodStart($item);
            $ends = $calendar->periodEnd($item);
            $next = $calendar->next($item);
            if (FiscalPeriodKey::compare($next, $item) <= 0) $this->unsupportedPeriod();
            $labelled = array_values(array_filter($periods, static fn (array $p): bool => (int) $p['fiscal_year'] === $item));
            if (count($labelled) === 1 && self::wholeYearPeriod($labelled[0], $item)) continue;
            if (count($labelled) === 1 && $item === $low && self::firstPeriod($labelled[0], $periods)) continue;
            if (count($labelled) === 1 && self::knownException($calendar, $item)) continue;
            $matches = array_filter($periods, static fn (array $p): bool => (int) $p['fiscal_year'] === $item || ($p['starts_on'] <= $ends && $p['ends_on'] >= $starts));
            if ($matches === [] && ($item === $origin || ($first !== null && $ends < $first))) continue;
            $this->unsupportedPeriod();
        }
    }

    /** Období, které netrvá rok, ale jeho místo v řadě zdaňovacích období je dané zákonem: změna účetního roku a vstup do likvidace. */
    private static function knownException(FiscalCalendar $calendar, int $key): bool
    {
        return $calendar->isPeriodChange($key) || $calendar->isBeforeSplit($key) || $calendar->isAfterSplit($key);
    }

    /**
     * Celé dvanáctiměsíční zdaňovací období začínající v roce `$year`: kalendářní rok, nebo
     * hospodářský rok od prvního dne měsíce (§ 21a ZDP). Zkrácené a prodloužené období ne.
     *
     * @param array<string,mixed> $period
     */
    private static function wholeYearPeriod(array $period, int $year): bool
    {
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($period['starts_on'] ?? ''));
        if ($start === false || (int) $start->format('Y') !== FiscalPeriodKey::year($year) || $start->format('d') !== '01') return false;
        return ($period['ends_on'] ?? null) === $start->modify('+1 year -1 day')->format('Y-m-d');
    }

    /**
     * První účetní období firmy, zkrácené i prodloužené (§ 3 odst. 2 ZoÚ), které končí posledním dnem měsíce
     * a bezprostředně na něj navazuje další období. Končí-li 31. 12., pokračovat nemusí.
     *
     * @param array<string,mixed> $period
     * @param list<array<string,mixed>> $periods účetní období firmy seřazená od nejstaršího
     */
    private static function firstPeriod(array $period, array $periods): bool
    {
        $first = $periods[0] ?? null;
        if ($first === null || ($period['starts_on'] ?? null) !== $first['starts_on'] || ($period['ends_on'] ?? null) !== $first['ends_on']) return false;
        if (substr((string) $first['ends_on'], 5) === '12-31') return true;
        return isset($periods[1]) && $periods[1]['starts_on'] === (new \DateTimeImmutable((string) $first['ends_on']))->modify('+1 day')->format('Y-m-d')
            && self::wholeYearPeriod($periods[1], (int) $periods[1]['fiscal_year']);
    }

    /** @param list<array<string,mixed>> $periods */
    private static function samePeriod(array $period, array $periods, int $year): bool
    {
        foreach ($periods as $p) if ((int) $p['fiscal_year'] === $year) return ($period['starts_on'] ?? null) === $p['starts_on'] && ($period['ends_on'] ?? null) === $p['ends_on'];
        return false;
    }

    /** SQL podmínka: období v prvním sloupci předchází období ve druhém. */
    private static function earlier(string $a, string $b): string
    {
        return FiscalPeriodKey::sqlOrdinal($a) . ' < ' . FiscalPeriodKey::sqlOrdinal($b);
    }

    /**
     * Pořadí a délka lhůt podle skutečných období firmy; fyzická osoba a firma bez období mají kalendářní roky.
     *
     * @param list<array<string,mixed>> $periods
     */
    private static function calendar(array $periods): FiscalCalendar
    {
        return FiscalCalendar::fromPeriods($periods, static fn (): int => 1);
    }

    /** @return list<array<string,mixed>> účetní období právnické osoby od nejstaršího; fyzická osoba má vždy kalendářní rok */
    private function periods(int $supplierId, string $type): array
    {
        if ($type !== 'po') return [];
        $q = $this->db->pdo()->prepare('SELECT fiscal_year, starts_on, ends_on, before_year_change FROM accounting_periods WHERE supplier_id = ? ORDER BY starts_on, id');
        $q->execute([$supplierId]);
        return $q->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Doplní ke ztrátám, jestli je období jejich vzniku vylučuje ze zpětného odečtu. Konec období se bere z evidence
     * ztráty, jinak z účetního období, jinak je to kalendářní rok.
     *
     * @param list<array<string,mixed>> $losses
     * @param list<array<string,mixed>> $periods
     * @return list<array<string,mixed>>
     */
    private static function withCarrybackLimit(array $losses, array $periods): array
    {
        $ends = array_column($periods, 'ends_on', 'fiscal_year');
        foreach ($losses as &$loss) {
            $origin = (int) $loss['origin_year'];
            $loss['carryback_excluded'] = TaxLossAllocationPlan::carrybackExcluded(
                (string) ($loss['origin_ends_on'] ?? $loss['period_ends_on'] ?? $ends[$origin] ?? sprintf('%04d-12-31', $origin)));
        }
        return $losses;
    }

    private function importedOwner(array $owner, int $year): bool
    {
        $input = json_decode((string) $owner['inputs'], true, flags: JSON_THROW_ON_ERROR);
        $source = $input['filed_source'] ?? [];
        // Rok převzetí je označení účetního období, u hospodářského roku jiné než rok konce. Starší převzetí ho nemá uložený
        // a vždy patřilo k roku, ve kterém období končí.
        return is_string($source['period_to'] ?? null) && ($source['year'] ?? (int) substr($source['period_to'], 0, 4)) === $year && preg_match('/^[a-f0-9]{40}$/D', (string) ($source['file_sha1'] ?? '')) === 1;
    }

    private function unsupportedPeriod(): never
    {
        throw new TaxReturnException('loss_allocation_period_unsupported', 'Přesná alokace ztráty vyžaduje souvislou řadu účetních období od vzniku ztráty po rok uplatnění. V řadě chybí období, nebo je uprostřed zkrácené či prodloužené. Zkontrolujte ji v Nástroje → Uzávěrka.', 422);
    }

    private function ownerChanged(): never
    {
        throw new TaxReturnException('loss_allocation_owner_unverified', 'Vlastník nebo stav uplatnění daňové ztráty není průkazný. Evidence se nezměnila.', 409);
    }

    /** Druh dokladu období ztráty zaevidované ručně z podaných přiznání (bez přiznání v MyÚčtu). */
    public const OPENING_DECLARED = 'opening_declared';

    /**
     * Ruční zaevidování daňové ztráty z období před vedením účetnictví v MyÚčtu (karta Daňové
     * ztráty u přiznání). Údaje se přebírají z podaných přiznání: období vzniku (u hospodářského
     * roku jeho skutečné hranice), výše ztráty v celých Kč a součet uplatněný v přiznáních
     * podaných mimo MyÚčto do roku `appliedUntilYear` včetně. Uplatnění z přiznání MyÚčta
     * evidence vlastní sama a ruční zápis je nemění.
     *
     * Ztrátu, kterou stanovilo přiznání v MyÚčtu (nebo převzaté podané přiznání), takto přepsat
     * nejde. Snížit ztrátu pod částku už uplatněnou v přiznáních MyÚčta také ne.
     *
     * @return array{origin_year:int,amount:float,applied_before:float,applied_until_year:?int,starts_on:string,ends_on:string}
     */
    public function registerOpening(int $supplierId, string $type, int $originYear, float $amount, float $appliedBefore = 0.0, ?int $appliedUntilYear = null, ?string $startsOn = null, ?string $endsOn = null): array
    {
        if (!in_array($type, ['fo', 'po'], true)) throw new \InvalidArgumentException('Invalid taxpayer type.');
        $startsOn ??= sprintf('%04d-01-01', $originYear);
        $endsOn ??= sprintf('%04d-12-31', $originYear);
        $amountCents = TaxLossAllocationPlan::cents(round($amount, 2));
        $beforeCents = TaxLossAllocationPlan::cents(round($appliedBefore, 2));
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $startsOn);
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $endsOn);
        if ($originYear < 2000 || $originYear > 2100 || $start === false || $end === false
            || $start->format('Y-m-d') !== $startsOn || $end->format('Y-m-d') !== $endsOn
            || (int) $start->format('Y') !== $originYear || $end <= $start || $end > $start->modify('+24 months')) {
            throw new TaxReturnException('loss_opening_invalid', 'Zadejte rok vzniku ztráty a skutečné hranice zdaňovacího období, které v daném roce začalo (nejvýše 24 měsíců).', 422);
        }
        if (bccomp($amountCents, '0', 0) <= 0 || bcmod($amountCents, '100', 0) !== '0' || bcmod($beforeCents, '100', 0) !== '0'
            || bccomp($beforeCents, '0', 0) < 0 || bccomp($beforeCents, $amountCents, 0) > 0) {
            throw new TaxReturnException('loss_opening_invalid', 'Ztráta i již uplatněná část se zadávají v celých Kč; uplatněná část nesmí převýšit ztrátu.', 422);
        }
        if (bccomp($beforeCents, '0', 0) > 0 && ($appliedUntilYear === null || $appliedUntilYear <= $originYear || $appliedUntilYear > $originYear + 5)) {
            throw new TaxReturnException('loss_opening_invalid', 'U již uplatněné části uveďte poslední rok, ve kterém byla v podaném přiznání uplatněna (1 až 5 let po vzniku).', 422);
        }
        return (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $type, $originYear, $amountCents, $beforeCents, $appliedUntilYear, $startsOn, $endsOn): array {
            $this->lockNativeContext($supplierId, $type);
            $pdo = $this->db->pdo();
            $q = $pdo->prepare('SELECT id, source_return_id FROM tax_losses WHERE supplier_id=? AND taxpayer_type=? AND origin_year=? FOR UPDATE');
            $q->execute([$supplierId, $type, $originYear]);
            $existing = $q->fetch(\PDO::FETCH_ASSOC) ?: null;
            if ($existing !== null && $existing['source_return_id'] !== null) {
                throw new TaxReturnException('loss_opening_owned', 'Ztrátu roku ' . FiscalPeriodKey::label($originYear) . ' stanovilo přiznání evidované v MyÚčtu; opravte ji tímto přiznáním.', 409);
            }
            if ($appliedUntilYear !== null && bccomp($beforeCents, '0', 0) > 0) {
                $q = $pdo->prepare('SELECT MIN(fiscal_year) FROM accounting_periods WHERE supplier_id=?');
                $q->execute([$supplierId]);
                $first = $q->fetchColumn();
                if ($first !== null && $first !== false && $appliedUntilYear >= (int) $first) {
                    throw new TaxReturnException('loss_opening_invalid', 'Ručně se zadává jen uplatnění v přiznáních za roky před vedením účetnictví v MyÚčtu (do roku ' . ((int) $first - 1) . '); od roku ' . (int) $first . ' ho eviduje přiznání v MyÚčtu.', 422);
                }
            }
            $owned = '0';
            if ($existing !== null) {
                $q = $pdo->prepare('SELECT applied_year, amount, applied_return_id FROM tax_loss_applications FORCE INDEX (idx_loss_app_loss) WHERE loss_id=? FOR UPDATE');
                $q->execute([(int) $existing['id']]);
                foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $app) {
                    if ($app['applied_return_id'] === null) continue;
                    $owned = bcadd($owned, TaxLossAllocationPlan::cents($app['amount']), 0);
                    if ($appliedUntilYear !== null && bccomp($beforeCents, '0', 0) > 0 && (int) $app['applied_year'] <= $appliedUntilYear) {
                        throw new TaxReturnException('loss_opening_invalid', 'V roce ' . $app['applied_year'] . ' uplatňuje ztrátu přiznání v MyÚčtu; ruční uplatnění zadejte jen za dřívější roky.', 422);
                    }
                }
            }
            if (bccomp(bcadd($owned, $beforeCents, 0), $amountCents, 0) > 0) {
                throw new TaxReturnException('loss_already_applied', 'Ztrátu nelze snížit pod částku už uplatněnou v přiznáních (' . number_format((float) TaxLossAllocationPlan::amount(bcadd($owned, $beforeCents, 0)), 0, ',', ' ') . ' Kč).', 409);
            }
            $pdo->prepare('INSERT INTO tax_losses (supplier_id, taxpayer_type, origin_year, origin_starts_on, origin_ends_on, period_proof_kind, period_proof_hash, amount, source_return_id)
                           VALUES (?, ?, ?, ?, ?, ?, NULL, ?, NULL)
                           ON DUPLICATE KEY UPDATE origin_starts_on=VALUES(origin_starts_on), origin_ends_on=VALUES(origin_ends_on),
                                                   period_proof_kind=VALUES(period_proof_kind), period_proof_hash=NULL, amount=VALUES(amount)')
                ->execute([$supplierId, $type, $originYear, $startsOn, $endsOn, self::OPENING_DECLARED, TaxLossAllocationPlan::amount($amountCents)]);
            $lossId = $existing !== null ? (int) $existing['id'] : (int) $pdo->lastInsertId();
            $pdo->prepare('DELETE FROM tax_loss_applications WHERE loss_id=? AND supplier_id=? AND applied_return_id IS NULL')->execute([$lossId, $supplierId]);
            if (bccomp($beforeCents, '0', 0) > 0) {
                $pdo->prepare('INSERT INTO tax_loss_applications (supplier_id, taxpayer_type, loss_id, applied_year, applied_return_id, amount) VALUES (?, ?, ?, ?, NULL, ?)')
                    ->execute([$supplierId, $type, $lossId, $appliedUntilYear, TaxLossAllocationPlan::amount($beforeCents)]);
            }
            return ['origin_year' => $originYear, 'amount' => (float) TaxLossAllocationPlan::amount($amountCents),
                'applied_before' => (float) TaxLossAllocationPlan::amount($beforeCents), 'applied_until_year' => bccomp($beforeCents, '0', 0) > 0 ? $appliedUntilYear : null,
                'starts_on' => $startsOn, 'ends_on' => $endsOn];
        });
    }

    /** Smaže ručně zaevidovanou ztrátu, pokud ji žádné přiznání v MyÚčtu neuplatnilo. */
    public function deleteOpening(int $supplierId, string $type, int $originYear): void
    {
        (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $type, $originYear): void {
            $this->lockNativeContext($supplierId, $type);
            $pdo = $this->db->pdo();
            $q = $pdo->prepare('SELECT tl.id, tl.source_return_id, (SELECT COUNT(*) FROM tax_loss_applications a WHERE a.loss_id = tl.id AND a.applied_return_id IS NOT NULL) AS owned
                                  FROM tax_losses tl WHERE tl.supplier_id=? AND tl.taxpayer_type=? AND tl.origin_year=? FOR UPDATE');
            $q->execute([$supplierId, $type, $originYear]);
            $row = $q->fetch(\PDO::FETCH_ASSOC);
            if ($row === false) throw new TaxReturnException('not_found', 'Ztráta roku ' . FiscalPeriodKey::label($originYear) . ' v evidenci není.', 404);
            if ($row['source_return_id'] !== null) throw new TaxReturnException('loss_opening_owned', 'Ztrátu roku ' . FiscalPeriodKey::label($originYear) . ' stanovilo přiznání evidované v MyÚčtu; opravte ji tímto přiznáním.', 409);
            if ((int) $row['owned'] > 0) throw new TaxReturnException('loss_already_applied', 'Ztrátu roku ' . FiscalPeriodKey::label($originYear) . ' už uplatňuje přiznání v MyÚčtu; nejdřív ho vraťte do rozpracovaného stavu.', 409);
            $pdo->prepare('DELETE FROM tax_losses WHERE id=? AND supplier_id=?')->execute([(int) $row['id'], $supplierId]);
        });
    }

    /** @return list<array{origin_year:int,amount:float,applied:float}> */
    private function rows(int $supplierId, string $type): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT tl.origin_year, tl.amount, tl.source_return_id, tl.period_proof_kind, tl.origin_starts_on, tl.origin_ends_on,
                    COALESCE((SELECT SUM(a.amount) FROM tax_loss_applications a WHERE a.loss_id = tl.id), 0) AS applied,
                    COALESCE((SELECT SUM(a.amount) FROM tax_loss_applications a WHERE a.loss_id = tl.id AND a.applied_return_id IS NULL), 0) AS applied_opening,
                    (SELECT MAX(a.applied_year) FROM tax_loss_applications a WHERE a.loss_id = tl.id AND a.applied_return_id IS NULL) AS applied_opening_year
               FROM tax_losses tl
              WHERE tl.supplier_id = ? AND tl.taxpayer_type = ?
              ORDER BY tl.origin_year ASC'
        );
        $stmt->execute([$supplierId, $type]);
        /** @var list<array{origin_year:int,amount:float,applied:float}> */
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
