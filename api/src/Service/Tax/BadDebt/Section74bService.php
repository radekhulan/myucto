<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\BadDebt;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Section74bCorrectionRepository;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Report\KontrolniHlaseniBuilder;
use MyInvoice\Service\Report\VatLedgerService;
use MyInvoice\Service\Vat\VatStatusService;
use MyInvoice\Support\Sql\PurchaseSettledExpr;

/**
 * § 74b ZDPH — korekce odpočtu u neuhrazených závazků dlužníka (audit §2.5, PODVOJNE-AUDIT.md).
 *
 * Od 1. 1. 2025 musí dlužník-plátce snížit dříve uplatněný odpočet u přijatého zdanitelného
 * plnění, které neuhradil a uplynulo 6 kalendářních měsíců následujících po měsíci splatnosti
 * (3 měsíce u plnění od 1. 1. 2027 podle § 32 bodu 10 a § 33 bodu 1 zákona č. 180/2026 Sb.);
 * po (částečné) úhradě se odpočet ve stejném poměru obnoví.
 *
 * ── MODEL VÝPOČTU (netting) ─────────────────────────────────────────────────────────────
 * Pro dané období (rok, měsíc) se u každého dotčeného plnění spočte CÍLOVÉ snížení:
 *
 *     target = aged ? round(claimed_deduction_vat × unpaid_ratio, 2) : 0
 *
 * kde `aged` = uplynula lhůta § 74b odst. 3 po měsíci splatnosti, `unpaid_ratio` = neuhrazená část
 * / celková částka s DPH (0..1), `claimed_deduction_vat` = původně uplatněný odpočet z dokladu
 * (respektuje poměrný/krácený/žádný odpočet §75/§76). Pohyb v běžném období:
 *
 *     delta = target − net_corrected_so_far
 *
 * delta > 0 → snížení odpočtu (reduction), delta < 0 → obnovení (restoration). `unpaid` se
 * počítá ze SKUTEČNÝCH úhrad dokladu (záloha advance_paid_amount + bankovní úhrady přes
 * payment_matches + hotovostní úhrady cash_documents v měně dokladu, i nezaúčtované, jen ne
 * stornované ({@see PurchaseSettledExpr::paymentLiveSql()}), + zápočty; vratka od dodavatele
 * úhradu snižuje), vždy ke konci posuzovaného období, NE z generovaného amount_to_pay (ten
 * úhrady bankou/hotovostí neodráží). Tím netting sám správně zvládá částečné úhrady, splátky,
 * zápočty i úplnou úhradu (unpaid_ratio → 0 ⇒ target 0 ⇒ plná obnova).
 *
 * ── BEZPEČNOST ──────────────────────────────────────────────────────────────────────────
 * {@see previewAging()} je READ-ONLY dry-run (nic nezapisuje/neúčtuje). Teprve
 * {@see recordAging()} vědomě zapíše pohyby do ledgeru §74b + auditní stopu — nikdy se
 * nevolá automaticky. Reverse-charge plnění (samovyměření, odpočet zrcadlí daň na výstupu)
 * jsou z §74b vyloučena, protože se dodavateli žádná úplata s DPH nedluží.
 *
 * ── FÁZOVÁNÍ ────────────────────────────────────────────────────────────────────────────
 * Jádro (aging, výpočet dotčené DPH, ledger, audit, dry-run, testy) je zde. Napojení výstupu
 * do DPHDP3/KH/knihy DPH XML (přesné řádkové mapování §74b) je označeno jako navazující —
 * viz {@see reportHintFor()} a poznámky v auditu; přesná ř. DPHDP3 vyžaduje potvrzení výkladu.
 *
 * ── VÝBĚR DOKLADŮ A OPRAVY MIMO MyÚčto ──────────────────────────────────────────────────
 * Náhled je kumulativní: nese i doklady, u kterých lhůta uplynula v DŘÍVĚJŠÍM období a korekce
 * v evidenci chybí (`catch_up`). Taková oprava patří do období uplynutí lhůty (dodatečné
 * přiznání), u převzatých firem bývá už vykázaná v původním systému. Zaevidování proto zapisuje
 * jen vybrané doklady; bez výběru jen ty, které patří do zvoleného období
 * (`selected_by_default`: lhůta uplynula v něm, obnovy a dorovnání dříve opravených dokladů).
 * Doklad opravený jinde se označí {@see markExternal()}: pohyb s `is_external = 1` se počítá
 * do čisté korekce (doklad se už nenabízí a pozdější úhrada dá běžnou obnovu), ale do přiznání,
 * KH ani Knihy DPH nevstupuje ({@see correctionMovements()}).
 *
 * @phpstan-type S74bRow array{
 *     purchase_invoice_id:int, vendor_name:string, vendor_dic:?string,
 *     vendor_invoice_number:string, tax_date:?string, due_date:string,
 *     total_with_vat:float, claimed_deduction_vat:float, unpaid_ratio:float,
 *     aged:bool, lapse_period:string, lapsed_in_period:bool, catch_up:bool,
 *     selected_by_default:bool, target_reduction:float, net_corrected:float, delta:float,
 *     movement:?string, state:string, later_movement_period:?string, dphdp3_line_hint:?string, kh_zdph_44:string,
 *     external_mark:?array{id:int, period:string, vat_amount:float, note:?string, created_at:string}
 * }
 */
final class Section74bService
{
    /**
     * Fallback default, kdyby daný rok neměl v TaxConstants klíč (nemělo by nastat).
     * Primárně se čte {@see TaxConstantsRepository::forYear()}.
     */
    private const AGING_MONTHS = 6;
    private const SHORT_AGING_FROM_YEAR = 2027;

    /** Texty odmítnutí jsou pevné, aby je přeložil {@see \MyInvoice\I18n\ErrorCatalog}. */
    public const MSG_SELECTION_EMPTY = 'Vyberte v náhledu alespoň jeden doklad.';
    public const MSG_SELECTION_STALE = 'Některé vybrané doklady nejsou v aktuálním náhledu § 74b nebo u nich už není co evidovat. Načtěte náhled znovu a vyberte doklady podle aktuálního stavu.';
    public const MSG_EXTERNAL_RESTORATION = 'Obnovu odpočtu nelze označit jako opravenou mimo MyÚčto, vykazuje se v přiznání za období úhrady. Zrušte u obnov výběr a zaevidujte je tlačítkem Zaevidovat vybrané.';
    public const MSG_MOVEMENT_NOT_FOUND = 'Označení opravy podle § 74b nebylo nalezeno, mezitím ho nejspíš někdo vrátil. Načtěte náhled znovu.';
    public const MSG_NOT_EXTERNAL = 'Vrátit lze jen označení Opraveno mimo MyÚčto. Oprava zaevidovaná v MyÚčtu se vykazuje v přiznání, případnou chybu opravte dodatečným přiznáním za její období.';
    public const MSG_LATER_MOVEMENT = 'Na označení už navazuje pozdější pohyb evidence § 74b u tohoto dokladu (například obnova po úhradě), proto ho nelze vrátit. Je-li označení chybné, opravte rozdíl dodatečným přiznáním za období, kdy lhůta uplynula.';

    public function __construct(
        private readonly Connection $db,
        private readonly Section74bCorrectionRepository $ledger,
        private readonly ActivityLogger $logger,
        private readonly TaxConstantsRepository $taxConstants,
    ) {}

    /**
     * READ-ONLY náhled (dry-run) korekcí §74b za dané období. Nezapisuje ani neúčtuje.
     *
     * @return array{
     *   period:array{year:int, month:int, period_end:string},
     *   rows:list<S74bRow>,
     *   totals:array{reduction:float, restoration:float, net_delta:float}
     * }
     */
    public function previewAging(int $supplierId, int $year, int $month): array
    {
        $agingMonths = (int) ($this->taxConstants->forYear($year)['s74b_aging_months'] ?? self::AGING_MONTHS);
        $legacyAgingMonths = $year < self::SHORT_AGING_FROM_YEAR
            ? $agingMonths
            : (int) ($this->taxConstants->forYear(self::SHORT_AGING_FROM_YEAR - 1)['s74b_aging_months'] ?? self::AGING_MONTHS);
        $periodEnd = self::monthEnd($year, $month);
        $candidates = $this->fetchCandidates($supplierId, $periodEnd);

        $invoiceIds = array_map(static fn ($r) => (int) $r['id'], $candidates);
        // Korekce ke konci období: pohyb zaevidovaný později do něj nepatří.
        $netCorrectedMap = $this->ledger->netCorrectedByInvoice(
            $supplierId, $invoiceIds, sprintf('%04d-%02d', $month === 12 ? $year + 1 : $year, $month % 12 + 1),
        );
        $laterMap = $this->ledger->latestPeriodAfter($supplierId, $invoiceIds, $year, $month);
        $externalMap = $this->ledger->latestExternalByInvoice($supplierId, array_keys(array_filter($netCorrectedMap, static fn ($v) => $v != 0.0)));

        $periodYm = $year * 12 + $month;
        $rows = [];
        $sumReduction = 0.0;
        $sumRestoration = 0.0;

        foreach ($candidates as $c) {
            $invoiceId = (int) $c['id'];
            $totalWithVat = (float) $c['total_with_vat'];
            $claimed = $this->claimedDeductionVat($c);
            $netCorrected = $netCorrectedMap[$invoiceId] ?? 0.0;

            if ($claimed <= 0.0 && $netCorrected == 0.0) {
                continue;
            }

            // Stav 'paid' kryje i ruční úhrady bez platebních řádků a starší doklady
            // bez data. Známé datum úhrady po konci období smí ovlivnit až pozdější náhled.
            // Vratka po označení za uhrazené doklad znovu otevře (bankovní stav nemění).
            $paidByStatus = $c['status'] === 'paid'
                && ($c['paid_at'] === null || substr((string) $c['paid_at'], 0, 10) <= $periodEnd);
            $evidenced = (float) $c['advance_paid_amount'] + (float) $c['bank_paid'] + (float) $c['cash_paid'] + (float) $c['offset_paid'];
            $realPaid = $paidByStatus
                ? PurchaseSettledExpr::paidStatusSettled($totalWithVat, $evidenced, (float) $c['after_paid'], (float) $c['exchange_rate'])
                : $evidenced;
            $unpaid = max(0.0, $totalWithVat - $realPaid);
            $unpaidRatio = $totalWithVat > 0.0 ? min(1.0, $unpaid / $totalWithVat) : 0.0;

            $taxYear = (int) substr((string) ($c['tax_date'] ?? $c['issue_date']), 0, 4);
            $invoiceAgingMonths = $taxYear < self::SHORT_AGING_FROM_YEAR ? $legacyAgingMonths : $agingMonths;
            $lapseYm = self::correctionPeriodYm((string) $c['due_date'], $invoiceAgingMonths);
            $aged = $lapseYm <= $periodYm;
            $target = $aged ? round($claimed * $unpaidRatio, 2) : 0.0;
            // Pozdější pohyb už vychází ze stavu dokladu v tomto období. Dorovnat ho zpětně by
            // korekci zapsalo podruhé, proto se jen ukáže.
            $laterMovement = $laterMap[$invoiceId] ?? null;
            $delta = $laterMovement === null ? round($target - $netCorrected, 2) : 0.0;

            // Nezobrazuj plnění, které není dotčené ani nemá historii korekce.
            if (!$aged && $netCorrected == 0.0) {
                continue;
            }
            if ($target == 0.0 && $netCorrected == 0.0) {
                continue;
            }

            $movement = $delta > 0.0 ? 'reduction' : ($delta < 0.0 ? 'restoration' : null);
            $state = $target > 0.0 ? 'corrected' : ($netCorrected > 0.0 ? 'restored' : 'identified');
            $lapsedInPeriod = $lapseYm === $periodYm;
            // Dosud neopravený doklad s lhůtou uplynulou dřív: oprava patří do toho období.
            $catchUp = $movement === 'reduction' && !$lapsedInPeriod && $netCorrected == 0.0;
            $external = $externalMap[$invoiceId] ?? null;

            if ($movement === 'reduction') {
                $sumReduction += $delta;
            } elseif ($movement === 'restoration') {
                $sumRestoration += -$delta;
            }

            $rows[] = [
                'purchase_invoice_id'   => $invoiceId,
                'vendor_name'           => (string) ($c['vendor_name'] ?? ''),
                'vendor_dic'            => $c['vendor_dic'] !== null ? (string) $c['vendor_dic'] : null,
                'vendor_invoice_number' => (string) ($c['vendor_invoice_number'] ?? ''),
                'tax_date'              => $c['tax_date'] !== null ? (string) $c['tax_date'] : null,
                'due_date'              => (string) $c['due_date'],
                'total_with_vat'        => round($totalWithVat, 2),
                'claimed_deduction_vat' => round($claimed, 2),
                'unpaid_ratio'          => round($unpaidRatio, 6),
                'aged'                  => $aged,
                'lapse_period'          => self::ymLabel($lapseYm),
                'lapsed_in_period'      => $lapsedInPeriod,
                'catch_up'              => $catchUp,
                'selected_by_default'   => $movement !== null && !$catchUp,
                'target_reduction'      => $target,
                'net_corrected'         => round($netCorrected, 2),
                'delta'                 => $delta,
                'movement'              => $movement,
                'state'                 => $state,
                'later_movement_period' => $laterMovement,
                'dphdp3_line_hint'      => self::reportHintFor($movement),
                'kh_zdph_44'            => KontrolniHlaseniBuilder::section74bCorrectionCode($year),
                'external_mark'         => $external === null ? null : [
                    'id'         => $external['id'],
                    'period'     => sprintf('%04d-%02d', $external['period_year'], $external['period_month']),
                    'vat_amount' => $external['vat_amount'],
                    'note'       => $external['note'],
                    'created_at' => $external['created_at'],
                ],
            ];
        }

        return [
            'period' => ['year' => $year, 'month' => $month, 'period_end' => $periodEnd],
            'rows'   => $rows,
            'totals' => [
                'reduction'   => round($sumReduction, 2),
                'restoration' => round($sumRestoration, 2),
                'net_delta'   => round($sumReduction - $sumRestoration, 2),
            ],
        ];
    }

    /**
     * Zaeviduje pohyby §74b za období do ledgeru + auditní stopa. Zapisuje jen nenulové delty
     * vybraných dokladů; `$purchaseInvoiceIds = null` = výchozí výběr (`selected_by_default`).
     * Vybraný doklad, který v aktuálním náhledu nemá co evidovat, odmítne celé zaevidování.
     * Vrací náhled PO zaevidování doplněný o počet a součty zapsaných pohybů.
     *
     * @param list<int>|null $purchaseInvoiceIds
     * @return array<string,mixed>
     * @throws Section74bException výběr neodpovídá aktuálnímu náhledu
     */
    public function recordAging(int $supplierId, int $year, int $month, ?int $userId, ?array $purchaseInvoiceIds = null): array
    {
        return $this->inTransaction(function () use ($supplierId, $year, $month, $userId, $purchaseInvoiceIds): array {
            $this->ledger->lockSupplier($supplierId);
            $preview = $this->previewAging($supplierId, $year, $month);
            $selected = $purchaseInvoiceIds === null
                ? self::defaultSelection($preview['rows'])
                : self::selectRows($preview, $purchaseInvoiceIds, false);

            $recorded = 0;
            $reduction = 0.0;
            $restoration = 0.0;
            foreach ($selected as $row) {
                $this->ledger->recordMovement(
                    $supplierId,
                    $row['purchase_invoice_id'],
                    $year,
                    $month,
                    $row['movement'],
                    abs($row['delta']),
                    $row['claimed_deduction_vat'],
                    $row['unpaid_ratio'],
                    $row['state'],
                    null,
                    $userId,
                );
                $recorded++;
                if ($row['movement'] === 'reduction') {
                    $reduction += $row['delta'];
                } else {
                    $restoration += -$row['delta'];
                }
            }

            $this->logger->log('tax.s74b_period_recorded', $userId, null, null, [
                'period'          => sprintf('%04d-%02d', $year, $month),
                'recorded'        => $recorded,
                'reduction'       => round($reduction, 2),
                'restoration'     => round($restoration, 2),
                'invoice_ids'     => array_map(static fn ($r) => $r['purchase_invoice_id'], $selected),
                'default_selection' => $purchaseInvoiceIds === null,
            ], null, null, $supplierId);

            $result = $this->previewAging($supplierId, $year, $month);
            $result['recorded'] = $recorded;
            $result['recorded_totals'] = [
                'reduction'   => round($reduction, 2),
                'restoration' => round($restoration, 2),
                'net_delta'   => round($reduction - $restoration, 2),
            ];
            return $result;
        });
    }

    /**
     * Označí snížení odpočtu u vybraných dokladů jako provedené mimo MyÚčto (typicky v původním
     * systému před převodem). Pohyb se zapíše do evidence s `is_external = 1` do období, kdy
     * lhůta uplynula: doklad se pak už nenabízí a pozdější úhrada dá běžnou obnovu, ale do
     * přiznání, KH ani Knihy DPH se označení nepromítne. Obnovu označit nejde, ta se vykazuje.
     *
     * @param list<int> $purchaseInvoiceIds
     * @return array<string,mixed> náhled po označení + `marked`
     * @throws Section74bException výběr neodpovídá aktuálnímu náhledu nebo obsahuje obnovu
     */
    public function markExternal(int $supplierId, int $year, int $month, array $purchaseInvoiceIds, ?string $note, ?int $userId): array
    {
        $note = $note !== null ? trim($note) : '';
        $note = $note === '' ? null : mb_substr($note, 0, 255);

        return $this->inTransaction(function () use ($supplierId, $year, $month, $purchaseInvoiceIds, $note, $userId): array {
            $this->ledger->lockSupplier($supplierId);
            $preview = $this->previewAging($supplierId, $year, $month);
            $selected = self::selectRows($preview, $purchaseInvoiceIds, true);

            foreach ($selected as $row) {
                [$lapseYear, $lapseMonth] = array_map('intval', explode('-', $row['lapse_period']));
                $id = $this->ledger->recordMovement(
                    $supplierId,
                    $row['purchase_invoice_id'],
                    $lapseYear,
                    $lapseMonth,
                    'reduction',
                    $row['delta'],
                    $row['claimed_deduction_vat'],
                    $row['unpaid_ratio'],
                    $row['state'],
                    $note,
                    $userId,
                    true,
                );
                $this->logger->log('tax.s74b_external_marked', $userId, 'purchase_invoice', $row['purchase_invoice_id'], [
                    'movement_id'  => $id,
                    'period'       => sprintf('%04d-%02d', $year, $month),
                    'lapse_period' => $row['lapse_period'],
                    'vat_amount'   => $row['delta'],
                    'note'         => $note,
                ], null, null, $supplierId);
            }

            $result = $this->previewAging($supplierId, $year, $month);
            $result['marked'] = count($selected);
            return $result;
        });
    }

    /**
     * Vrátí označení „opraveno mimo MyÚčto" (smaže ten pohyb evidence). Jde jen u posledního
     * pohybu dokladu: na pozdější pohyb už navazuje výpočet další korekce.
     *
     * @return array{deleted:int, purchase_invoice_id:int}
     * @throws Section74bException pohyb neexistuje, není označení mimo MyÚčto, nebo na něj navazuje další
     */
    public function undoExternal(int $supplierId, int $movementId, ?int $userId): array
    {
        return $this->inTransaction(function () use ($supplierId, $movementId, $userId): array {
            $this->ledger->lockSupplier($supplierId);
            $row = $this->ledger->findForUpdate($supplierId, $movementId);
            if ($row === null) {
                throw new Section74bException(self::MSG_MOVEMENT_NOT_FOUND, 's74b_movement_not_found', 404);
            }
            if (!$row['is_external']) {
                throw new Section74bException(self::MSG_NOT_EXTERNAL, 's74b_not_external', 422);
            }
            if ($row['latest_id'] !== $row['id']) {
                throw new Section74bException(self::MSG_LATER_MOVEMENT, 's74b_external_has_later_movement', 409);
            }

            $this->ledger->delete($supplierId, $movementId);
            $this->logger->log('tax.s74b_external_unmarked', $userId, 'purchase_invoice', $row['purchase_invoice_id'], [
                'movement_id' => $movementId,
                'period'      => sprintf('%04d-%02d', $row['period_year'], $row['period_month']),
                'vat_amount'  => $row['vat_amount'],
                'note'        => $row['note'],
            ], null, null, $supplierId);

            return ['deleted' => $movementId, 'purchase_invoice_id' => $row['purchase_invoice_id']];
        });
    }

    /**
     * Výchozí výběr k zaevidování: řádky s pohybem, které patří do zvoleného období.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private static function defaultSelection(array $rows): array
    {
        return array_values(array_filter($rows, static fn (array $r): bool => $r['selected_by_default']));
    }

    /**
     * Řádky náhledu podle výběru uživatele. Každé id musí v náhledu mít pohyb (u označení
     * mimo MyÚčto snížení), jinak se odmítne celý výběr: náhled se mezitím změnil.
     *
     * @param array{rows:list<array<string,mixed>>} $preview
     * @param list<int> $ids
     * @return list<array<string,mixed>>
     */
    private static function selectRows(array $preview, array $ids, bool $reductionsOnly): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            throw new Section74bException(self::MSG_SELECTION_EMPTY, 's74b_selection_empty');
        }
        $byId = [];
        foreach ($preview['rows'] as $r) {
            if ($r['movement'] !== null) {
                $byId[$r['purchase_invoice_id']] = $r;
            }
        }
        $invalid = array_values(array_filter($ids, static fn (int $id): bool => !isset($byId[$id])));
        if ($invalid !== []) {
            throw new Section74bException(self::MSG_SELECTION_STALE, 's74b_selection_stale', 422, ['invalid_ids' => $invalid]);
        }
        if ($reductionsOnly) {
            $restorations = array_values(array_filter($ids, static fn (int $id): bool => $byId[$id]['movement'] !== 'reduction'));
            if ($restorations !== []) {
                throw new Section74bException(self::MSG_EXTERNAL_RESTORATION, 's74b_external_restoration', 422, ['invalid_ids' => $restorations]);
            }
        }
        return array_map(static fn (int $id): array => $byId[$id], $ids);
    }

    /**
     * @template T
     * @param callable():T $work
     * @return T
     */
    private function inTransaction(callable $work): mixed
    {
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $result = $work();
            if ($own) {
                $pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Původně uplatněný odpočet DPH z dokladu. Respektuje poměrný/krácený/žádný odpočet
     * (§75/§76) přes `purchase_invoice_vat_allocations`; bez alokací = plný odpočet (total_vat).
     *
     * @param array<string,mixed> $c řádek kandidáta (musí nést claimed_alloc, alloc_count, total_vat)
     */
    private function claimedDeductionVat(array $c): float
    {
        $allocCount = (int) ($c['alloc_count'] ?? 0);
        if ($allocCount > 0) {
            return round((float) ($c['claimed_alloc'] ?? 0.0), 2);
        }
        // Bez alokací: úroveň dokladu (vat_deduction / vat_deduction_percent). Plný odpočet = total_vat.
        $deduction = (string) ($c['vat_deduction'] ?? 'full');
        if ($deduction === 'none') {
            return 0.0;
        }
        $percent = $c['vat_deduction_percent'] !== null ? (float) $c['vat_deduction_percent'] : 100.0;
        return round((float) $c['total_vat'] * $percent / 100.0, 2);
    }

    /**
     * Kandidáti §74b: tuzemská přijatá zdanitelná plnění s uplatnitelným odpočtem, jejichž
     * splatnost je do konce období. Reverse-charge (samovyměření), stornované a doklady
     * z doby, kdy firma k DUZP nebyla plátcem (odpočet neuplatnila), vyloučeny.
     *
     * @return list<array<string,mixed>>
     */
    private function fetchCandidates(int $supplierId, string $periodEnd): array
    {
        // Zápočty posuzujeme k rozhodnému dni stejným pravidlem jako v saldokontu.
        $offsetPaid = PurchaseSettledExpr::offsetSettledAsOf('pi');
        $outsidePaid = PurchaseSettledExpr::outsideSettledAsOf('pi');
        $bankAmount = PurchaseSettledExpr::bankAmountSql('pm', 'bt', 'bs', 'pi', 'cur');
        $cashAmount = PurchaseSettledExpr::cashAmountSql('cd', 'pi', 'cur');
        $bankAfterPaid = PurchaseSettledExpr::afterPaidSql($bankAmount, 'bt.posted_at');
        $cashAfterPaid = PurchaseSettledExpr::afterPaidSql($cashAmount, 'cd.issue_date');
        $bankLive = PurchaseSettledExpr::paymentLiveSql('bank', 'pm.supplier_id', 'pm.bank_transaction_id');
        $cashLive = PurchaseSettledExpr::paymentLiveSql('cash', 'cd.supplier_id', 'cd.id');
        $vendorDic = VatLedgerService::purchaseCounterpartyDicExpr($this->db, 'pi', 'c');
        $payerAtTaxDate = VatStatusService::payerAtExpr(
            'pi.supplier_id',
            'COALESCE(pi.tax_date, pi.issue_date)',
            '(SELECT s.is_vat_payer FROM supplier s WHERE s.id = pi.supplier_id)',
        );
        $sql =
            "SELECT pi.id, pi.vendor_id, pi.tax_date, pi.issue_date, pi.due_date,
                    pi.total_vat, pi.total_with_vat, pi.advance_paid_amount, pi.exchange_rate,
                    pi.paid_at, pi.status, pi.reverse_charge, pi.vendor_invoice_number,
                    pi.vat_classification_code, pi.vat_deduction, pi.vat_deduction_percent,
                    c.company_name AS vendor_name, {$vendorDic} AS vendor_dic,
                    alloc.claimed_alloc, alloc.alloc_count,
                    ({$offsetPaid}) + {$outsidePaid} AS offset_paid,
                    (SELECT COALESCE(SUM({$bankAmount}), 0)
                       FROM payment_matches pm
                       JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id
                       JOIN bank_statements bs ON bs.id = bt.statement_id
                      WHERE pm.supplier_id = pi.supplier_id AND pm.purchase_invoice_id = pi.id
                        AND bt.posted_at <= ? AND {$bankLive}
                    ) AS bank_paid,
                    (SELECT COALESCE(SUM({$cashAmount}), 0)
                       FROM cash_documents cd
                      WHERE cd.supplier_id = pi.supplier_id AND cd.purchase_invoice_id = pi.id
                        AND cd.issue_date <= ? AND cd.status = 'posted' AND {$cashLive}
                    ) AS cash_paid,
                    IF(pi.status <> 'paid', 0,
                       (SELECT COALESCE(SUM({$bankAfterPaid}), 0)
                          FROM payment_matches pm
                          JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id
                          JOIN bank_statements bs ON bs.id = bt.statement_id
                         WHERE pm.supplier_id = pi.supplier_id AND pm.purchase_invoice_id = pi.id
                           AND bt.posted_at <= ? AND {$bankLive})
                       + (SELECT COALESCE(SUM({$cashAfterPaid}), 0)
                            FROM cash_documents cd
                           WHERE cd.supplier_id = pi.supplier_id AND cd.purchase_invoice_id = pi.id
                             AND cd.issue_date <= ? AND cd.status = 'posted' AND {$cashLive})
                    ) AS after_paid
               FROM purchase_invoices pi
               JOIN clients c ON c.id = pi.vendor_id
               JOIN currencies cur ON cur.id = pi.currency_id
               LEFT JOIN (
                   SELECT purchase_invoice_id,
                          SUM(CASE WHEN vat_deduction = 'none' THEN 0
                                   ELSE vat_amount * vat_deduction_percent / 100 END) AS claimed_alloc,
                          COUNT(*) AS alloc_count
                     FROM purchase_invoice_vat_allocations
                    WHERE supplier_id = ?
                 GROUP BY purchase_invoice_id
               ) alloc ON alloc.purchase_invoice_id = pi.id
              WHERE pi.supplier_id = ?
                AND pi.document_kind = 'invoice'
                -- 'draft' (odpočet ještě neuplatněn) a 'cancelled' se §74b netýkají; 'paid' se
                -- PONECHÁVÁ kvůli obnově odpočtu po úhradě (výpočet níže dá unpaid=0).
                AND pi.status IN ('received', 'booked', 'paid')
                AND pi.reverse_charge = 0
                AND pi.total_vat > 0
                AND pi.due_date <= ?
                -- Odpočet vznikl jen u dokladu z doby plátcovství (k DUZP), jinak není co korigovat.
                AND {$payerAtTaxDate} = 1
           ORDER BY pi.due_date, pi.id";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([...array_fill(0, 10, $periodEnd), $supplierId, $supplierId, $periodEnd]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Období (year*12+month), do kterého náleží poslední den lhůty §74b a od kterého tak
     * u dokladu se splatností `dueDate` vzniká korekce odpočtu (§ 74b odst. 3 ZDPH).
     * Např. splatnost 2025-01 → 6 následujících měsíců únor–červenec → poslední den lhůty
     * 31. 7. 2025 → korekce za období 2025-07 (M + AGING_MONTHS).
     */
    private static function correctionPeriodYm(string $dueDate, int $agingMonths): int
    {
        $d = new \DateTimeImmutable($dueDate);
        $dueYm = ((int) $d->format('Y')) * 12 + (int) $d->format('n');
        return $dueYm + $agingMonths;
    }

    /** Období year*12+month jako 'YYYY-MM'. */
    private static function ymLabel(int $ym): string
    {
        return sprintf('%04d-%02d', intdiv($ym - 1, 12), ($ym - 1) % 12 + 1);
    }

    private static function monthEnd(int $year, int $month): string
    {
        return (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))
            ->modify('last day of this month')->format('Y-m-d');
    }

    /**
     * Popisný hint, kam korekce §74b vstupuje v DPHDP3 (výklad potvrzen účetní expertízou):
     *   - SNÍŽENÍ (odst. 1/3): ř. 34 opr_dluz KLADNĚ + ř. 40/41 (základ i daň) ZÁPORNĚ.
     *   - OBNOVA (odst. 2/4): ř. 34 opr_dluz ZÁPORNĚ + ř. 40/41 (základ i daň) KLADNĚ.
     * Řádek 34 je informativní (daňovou povinnost neovlivní), skutečný efekt nese ř. 40/41.
     * Čistě popisné pro UI/report — samotné mapování řeší DphPriznaniBuilder.
     */
    private static function reportHintFor(?string $movement = null): string
    {
        return match ($movement) {
            'reduction'   => 'ř. 34 (+ DPH) a ř. 40/41 (− základ i daň)',
            'restoration' => 'ř. 34 (− DPH) a ř. 40/41 (+ základ i daň)',
            default       => 'ř. 34 + ř. 40/41',
        };
    }

    /**
     * EVIDOVANÉ korekce §74b za dané zdaňovací období, rozpadlé podle sazby DPH — podklad pro
     * napojení do DPHDP3 (ř. 34 + ř. 40/41) a KH (B.2, zdph_44='P'). Čte LEDGER (ne dry-run):
     * korekce se do přiznání promítne teprve po vědomém "zaevidování období" ({@see recordAging()}).
     *
     * Rozpad per sazba: zdroj je `purchase_invoice_vat_allocations` (respektuje §75/§76 odpočet),
     * jinak fallback na `purchase_invoice_items`, případně úroveň dokladu. Pohyb se rozpočítá
     * v poměru delta/claimed (base i daň stejným poměrem jako evidovaná delta) konzistentně
     * s netting modelem.
     *
     * Znaménka (potvrzený výklad + XSD anotace dphdp3.xsd):
     *   reduction (odst. 1/3):   ř. 40/41 základ i daň ZÁPORNĚ, ř. 34 opr_dluz KLADNĚ.
     *   restoration (odst. 2/4): ř. 40/41 základ i daň KLADNĚ,  ř. 34 opr_dluz ZÁPORNĚ.
     *
     * @param string $period 'monthly' (default) nebo 'quarterly' (sečte 3 měsíce čtvrtletí)
     * @return array{
     *   basic:array{base:float, vat:float}, reduced:array{base:float, vat:float}, opr_dluz:float,
     *   invoices:list<array{purchase_invoice_id:int, vendor_dic:?string, vendor_invoice_number:string,
     *                       tax_date:?string, base21:float, vat21:float, base12:float, vat12:float,
     *                       movement:string}>
     * }
     */
    public function periodCorrectionLines(int $supplierId, int $year, int $month, string $period = 'monthly'): array
    {
        $months = $period === 'quarterly' ? self::quarterMonths($month) : [$month];
        $movements = $this->correctionMovements($supplierId, $year, $months);

        $basic   = ['base' => 0.0, 'vat' => 0.0];
        $reduced = ['base' => 0.0, 'vat' => 0.0];
        $oprDluz = 0.0;
        $byInvoice = [];
        $bucketCache = [];
        // Práh dělící ř. 40 (základní sazba) od ř. 41 (snížená) se NEURČUJE konstantou, ale
        // odvozuje ze sazeb daného roku — střed mezi základní a sníženou
        // ({@see TaxConstantsRepository::vatBucketThreshold()}, tentýž zdroj jako DPHDP3
        // a KH). Natvrdo 16,5 platilo jen „dokud existují 21 a 12"; po změně kterékoli
        // sazby by tiše zařadilo korekci na špatný řádek. Rok bere z OBDOBÍ korekce, ne
        // z roku původního dokladu — sazba na řádku je snapshot dokladu, ale řádek
        // přiznání se plní ve formuláři TOHOTO období.
        $bucket = $this->taxConstants->vatBucketThreshold($year);

        foreach ($movements as $m) {
            $claimed  = (float) $m['claimed_deduction_vat'];
            $vatMoved = (float) $m['vat_amount']; // kladná absolutní hodnota pohybu
            if ($claimed <= 0.0 || $vatMoved == 0.0) {
                continue;
            }
            $invoiceId = (int) $m['purchase_invoice_id'];
            $fraction  = $vatMoved / $claimed; // podíl dokladu dotčený tímto pohybem
            if (!isset($bucketCache[$invoiceId])) {
                $bucketCache[$invoiceId] = $this->rateBucketsForInvoice($supplierId, $invoiceId, $claimed);
            }
            // reduction → ř. 40/41 záporně (sign −1); restoration → kladně (sign +1).
            $sign = $m['movement'] === 'reduction' ? -1.0 : 1.0;

            $b21 = 0.0; $v21 = 0.0; $b12 = 0.0; $v12 = 0.0;
            foreach ($bucketCache[$invoiceId] as $bk) {
                // Položky 0 % na ř. 1/2 ani 40/41 nebyly, opravu nenesou.
                $kind = VatLedgerService::rateBucket((float) $bk['rate'], $bucket);
                if ($kind === null) {
                    continue;
                }
                $baseCorr = round($bk['base'] * $fraction, 2);
                $vatCorr  = round($bk['claimed_vat'] * $fraction, 2);
                if ($kind === VatLedgerService::RATE_BASIC) {
                    $b21 += $baseCorr; $v21 += $vatCorr;
                } else {
                    $b12 += $baseCorr; $v12 += $vatCorr;
                }
            }

            $basic['base']   += $sign * $b21;
            $basic['vat']    += $sign * $v21;
            $reduced['base'] += $sign * $b12;
            $reduced['vat']  += $sign * $v12;
            // ř. 34 opr_dluz nese OPAČNÉ znaménko než ř. 40/41 (reduction kladně, restoration záporně).
            $oprDluz += (-$sign) * ($v21 + $v12);

            $key = $invoiceId;
            if (!isset($byInvoice[$key])) {
                $byInvoice[$key] = [
                    'purchase_invoice_id'   => $invoiceId,
                    'vendor_dic'            => $m['vendor_dic'] !== null ? (string) $m['vendor_dic'] : null,
                    'vendor_invoice_number' => (string) ($m['vendor_invoice_number'] ?? ''),
                    'tax_date'              => $m['tax_date'] !== null ? (string) $m['tax_date'] : null,
                    'base21' => 0.0, 'vat21' => 0.0, 'base12' => 0.0, 'vat12' => 0.0,
                ];
            }
            $byInvoice[$key]['base21'] += $sign * $b21;
            $byInvoice[$key]['vat21']  += $sign * $v21;
            $byInvoice[$key]['base12'] += $sign * $b12;
            $byInvoice[$key]['vat12']  += $sign * $v12;
        }

        $invoices = [];
        foreach ($byInvoice as $row) {
            $netVat = round($row['vat21'] + $row['vat12'], 2);
            if ($netVat == 0.0 && round($row['base21'] + $row['base12'], 2) == 0.0) {
                continue;
            }
            $invoices[] = [
                'purchase_invoice_id'   => $row['purchase_invoice_id'],
                'vendor_dic'            => $row['vendor_dic'],
                'vendor_invoice_number' => $row['vendor_invoice_number'],
                'tax_date'              => $row['tax_date'],
                'base21' => round($row['base21'], 2),
                'vat21'  => round($row['vat21'], 2),
                'base12' => round($row['base12'], 2),
                'vat12'  => round($row['vat12'], 2),
                // net < 0 = převažuje snížení (reduction), jinak obnova (restoration).
                'movement' => $netVat < 0.0 ? 'reduction' : 'restoration',
            ];
        }

        return [
            'basic'    => ['base' => round($basic['base'], 2), 'vat' => round($basic['vat'], 2)],
            'reduced'  => ['base' => round($reduced['base'], 2), 'vat' => round($reduced['vat'], 2)],
            'opr_dluz' => round($oprDluz, 2),
            'invoices' => $invoices,
        ];
    }

    /**
     * Evidované pohyby §74b za období, agregované per (doklad, typ pohybu) + metadata dokladu
     * (číslo, DUZP, DIČ dodavatele) pro KH. Kvartál = IN přes 3 měsíce.
     *
     * @param list<int> $months
     * @return list<array<string,mixed>>
     */
    private function correctionMovements(int $supplierId, int $year, array $months): array
    {
        $months = array_values(array_unique(array_map('intval', $months)));
        if ($months === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($months), '?'));
        $vendorDic = VatLedgerService::purchaseCounterpartyDicExpr($this->db, 'pi', 'cl');
        $sql =
            "SELECT c.purchase_invoice_id, c.movement,
                    SUM(c.vat_amount) AS vat_amount,
                    MAX(c.claimed_deduction_vat) AS claimed_deduction_vat,
                    pi.vendor_invoice_number, pi.tax_date, {$vendorDic} AS vendor_dic
               FROM vat_s74b_corrections c
               JOIN purchase_invoices pi ON pi.id = c.purchase_invoice_id
               JOIN clients cl ON cl.id = pi.vendor_id
              WHERE c.supplier_id = ? AND c.period_year = ? AND c.period_month IN ({$ph})
                -- Oprava vykázaná mimo MyÚčto se do přiznání, KH ani Knihy DPH nepromítá.
                AND c.is_external = 0
           GROUP BY c.purchase_invoice_id, c.movement, pi.vendor_invoice_number, pi.tax_date, {$vendorDic}
           ORDER BY c.purchase_invoice_id";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(array_merge([$supplierId, $year], $months));
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Rozpad dokladu na sazbové kbelíky {rate, base, claimed_vat} pro rozpočet korekce §74b.
     * Priorita zdroje: (1) `purchase_invoice_vat_allocations` (nese §75/§76 odpočet), (2) položky
     * `purchase_invoice_items` (daň se zkrátí doc-level odpočtem), (3) úroveň dokladu (jediná sazba
     * odvozená z total_vat/total_without_vat) jako poslední záchrana.
     *
     * @return list<array{rate:float, base:float, claimed_vat:float}>
     */
    private function rateBucketsForInvoice(int $supplierId, int $invoiceId, float $claimedFallback): array
    {
        $pdo = $this->db->pdo();

        // (1) Alokace — claimed_vat už respektuje rozsah odpočtu (none/proportional/reduced).
        $stmt = $pdo->prepare(
            "SELECT vat_rate AS rate,
                    SUM(base_amount) AS base,
                    SUM(CASE WHEN vat_deduction = 'none' THEN 0
                             ELSE vat_amount * vat_deduction_percent / 100 END) AS claimed_vat
               FROM purchase_invoice_vat_allocations
              WHERE supplier_id = ? AND purchase_invoice_id = ?
           GROUP BY vat_rate"
        );
        $stmt->execute([$supplierId, $invoiceId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if ($rows !== []) {
            return array_map(static fn ($r) => [
                'rate'        => (float) $r['rate'],
                'base'        => (float) $r['base'],
                'claimed_vat' => round((float) $r['claimed_vat'], 2),
            ], $rows);
        }

        // (2) Položky dokladu — daň zkrátíme doc-level odpočtem (§75/§76).
        $stmt = $pdo->prepare(
            "SELECT vat_rate_snapshot AS rate,
                    SUM(total_without_vat) AS base,
                    SUM(total_vat) AS vat
               FROM purchase_invoice_items
              WHERE purchase_invoice_id = ?
           GROUP BY vat_rate_snapshot"
        );
        $stmt->execute([$invoiceId]);
        $items = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare(
            'SELECT total_without_vat, total_vat, vat_deduction, vat_deduction_percent
               FROM purchase_invoices WHERE id = ? AND supplier_id = ?'
        );
        $stmt->execute([$invoiceId, $supplierId]);
        $doc = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        $deduction = (string) ($doc['vat_deduction'] ?? 'full');
        $percent = $deduction === 'none'
            ? 0.0
            : ($doc['vat_deduction_percent'] !== null ? (float) $doc['vat_deduction_percent'] : 100.0);

        if ($items !== []) {
            return array_map(static fn ($r) => [
                'rate'        => (float) $r['rate'],
                'base'        => (float) $r['base'],
                'claimed_vat' => round((float) $r['vat'] * $percent / 100.0, 2),
            ], $items);
        }

        // (3) Poslední záchrana: doklad bez položek i alokací — jediná sazba z poměru daň/základ.
        $base = (float) ($doc['total_without_vat'] ?? 0.0);
        $vat  = (float) ($doc['total_vat'] ?? 0.0);
        if ($base <= 0.0) {
            return [];
        }
        $rate = round($vat / $base * 100.0);
        return [[
            'rate'        => $rate,
            'base'        => $base,
            'claimed_vat' => round($claimedFallback, 2),
        ]];
    }

    /** @return list<int> tři měsíce čtvrtletí, do kterého spadá $month */
    private static function quarterMonths(int $month): array
    {
        $q = (int) ceil($month / 3);
        $start = ($q - 1) * 3 + 1;
        return [$start, $start + 1, $start + 2];
    }
}
