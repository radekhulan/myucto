<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Assets;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\AssetRepository;
use MyInvoice\Service\Accounting\FiscalPeriodKey;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\UnbalancedEntryException;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Migration\Shared\MigratedDisposal;
use MyInvoice\Service\Tax\Return\BookedAccountingDepreciation;

/**
 * Hromadné zařazení převzatých karet majetku, které zůstaly v konceptu.
 *
 * Převod z jiného programu (POHODA, PREMIER, Money S3, Stereo NX) zakládá kartu jako
 * historický majetek: počáteční stav (`opening_*`) pokrývá všechno, co původní program
 * odepsal, a odpisy roku nese převzatý deník (551 s číslem dokladu = inventární číslo).
 * Karta, u které převod něco nezvládl ověřit, vznikne jako koncept a koncept se neodpisuje:
 * přiznání DPPO pak nemá její daňový odpis a finalizaci zablokuje (`draft_assets_551`).
 *
 * Zařazení tu je totéž co ruční zařazení karty bez zápisu ({@see AssetService::putIntoUse()}
 * s `book_entry = false`, R23): zařazení i dosavadní odpisy už v deníku jsou. Žádný odpis
 * se nevytváří; další odpis modulu připadne až na první měsíc po konci počátečního stavu.
 * Proto se karta zařadí jen tehdy, když převzatý deník roku nemá odpis karty po konci jejího
 * počátečního stavu (jinak by modul ten měsíc odepsal podruhé). Karta vyřazená v deníku
 * (zápis s jejím číslem připisuje celou cenu na její majetkový účet) se po zařazení vyřadí
 * bez zaúčtování ({@see MigratedDisposal}).
 *
 * Co z dat spolehlivě nevyplývá, zůstane na kartě s důvodem a odkazem: karta se zařadí
 * ručně po doplnění. Poznámku převodu „ke kontrole" musí uživatel potvrdit výběrem karty;
 * po zařazení se z popisu odstraní a zůstane v auditu.
 */
final class TakenOverDraftActivation
{
    public const AUDIT_ACTION = 'asset.taken_over_activated';

    public const READY = 'ready';
    public const REVIEW = 'review';
    public const BLOCKED = 'blocked';

    /** Poznámka převodu ke kontrole (POHODA, PREMIER, Money S3 „Převod z … - ke kontrole: …", Stereo NX „Ke kontrole: …"). */
    private const REVIEW_NOTE = '~(?:Převod z [^\r\n]*? - ke kontrole|Ke kontrole): [^\r\n]*?\.(?=[ \t]*(?:\r?\n|$))~u';

    public function __construct(
        private readonly Connection $db,
        private readonly AssetService $assets,
        private readonly AssetRepository $repository,
        private readonly AccountingPeriodRepository $periods,
        private readonly MigratedDisposal $disposals,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * Karta v konceptu s převzatou historií odpisů (počáteční stav). Stejná podmínka filtruje
     * seznam majetku ({@see AssetRepository::list()} `taken_over_draft`).
     */
    public static function historySql(string $alias): string
    {
        return "({$alias}.status = 'draft' AND ({$alias}.opening_acc_months > 0 OR {$alias}.opening_tax_years > 0"
            . " OR {$alias}.opening_acc_amount > 0 OR {$alias}.opening_tax_amount > 0))";
    }

    /**
     * Náhled: karty v konceptu s převzatou historií nebo s odpisy roku v převzatém deníku,
     * co se s nimi při zařazení stane a co brání automatickému zařazení.
     *
     * @return array{
     *   fiscal_year:?int, starts_on:?string, ends_on:?string,
     *   cards:list<array<string,mixed>>,
     *   summary:array{ready:int,review:int,blocked:int,booked_551:float,taken_over_551:float}
     * }
     */
    public function preview(int $supplierId, ?int $fiscalYear = null): array
    {
        $period = $this->period($supplierId, $fiscalYear);
        $empty = ['ready' => 0, 'review' => 0, 'blocked' => 0, 'booked_551' => 0.0, 'taken_over_551' => 0.0];
        if ($period === null || $this->isTaxEvidence($supplierId)) {
            return ['fiscal_year' => $period !== null ? (int) $period['fiscal_year'] : $fiscalYear,
                'starts_on' => null, 'ends_on' => null, 'cards' => [], 'summary' => $empty];
        }
        $cards = $this->evaluate($supplierId, $period, null);
        $summary = $empty;
        foreach ($cards as $card) {
            $summary[$card['state']]++;
            $summary['booked_551'] += $card['booked_551'];
            $summary['taken_over_551'] += $card['taken_over_551'];
        }
        $summary['booked_551'] = round($summary['booked_551'], 2);
        $summary['taken_over_551'] = round($summary['taken_over_551'], 2);
        return [
            'fiscal_year' => (int) $period['fiscal_year'],
            'starts_on' => (string) $period['starts_on'],
            'ends_on' => (string) $period['ends_on'],
            'cards' => $cards,
            'summary' => $summary,
        ];
    }

    /**
     * Zařadí vybrané karty. Každá karta ve vlastní transakci: stav se ověří znovu nad
     * zamčenou kartou a karta, která mezitím přestala vyhovovat, se přeskočí s důvodem.
     *
     * @param list<int> $ids
     * @param array{user_id?:?int, ip?:?string, user_agent?:?string} $meta
     * @return array{activated:list<int>, disposed:list<int>, failed:list<array{id:int,inventory_number:string,code:string,message:string}>}
     */
    public function activate(int $supplierId, ?int $fiscalYear, array $ids, array $meta = []): array
    {
        $out = ['activated' => [], 'disposed' => [], 'failed' => []];
        $period = $this->period($supplierId, $fiscalYear);
        if ($period === null) {
            throw new AssetException('period_not_found', 'Účetní období roku neexistuje.', 404);
        }
        if ($this->isTaxEvidence($supplierId)) {
            throw new AssetException('tax_evidence', 'Daňová evidence nemá deník převzatých odpisů.', 409);
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        $pdo = $this->db->pdo();
        foreach ($ids as $id) {
            try {
                $result = TransactionFailure::retrying($pdo, fn (): array => $this->activateOne($supplierId, $period, $id, $meta));
            } catch (AssetException $e) {
                $out['failed'][] = ['id' => $id, 'inventory_number' => $this->inventoryNumber($supplierId, $id), 'code' => $e->errorCode, 'message' => $e->getMessage()];
                continue;
            }
            $out['activated'][] = $id;
            if ($result['disposed']) {
                $out['disposed'][] = $id;
            }
        }
        return $out;
    }

    /**
     * Popis karty bez poznámky převodu ke kontrole; null = popis po odstranění zůstane prázdný.
     */
    public static function withoutReviewNote(?string $description): ?string
    {
        if ($description === null) {
            return null;
        }
        $result = trim((string) preg_replace(self::REVIEW_NOTE, '', $description));
        $result = (string) preg_replace("~[ \t]+(\r?\n)~u", '$1', $result);
        return $result === '' ? null : $result;
    }

    /** Poznámky převodu ke kontrole v popisu karty, prázdné = žádná. */
    public static function reviewNotes(?string $description): array
    {
        if ($description === null || preg_match_all(self::REVIEW_NOTE, $description, $matches) === 0) {
            return [];
        }
        return array_map('trim', $matches[0]);
    }

    /**
     * @param array<string,mixed> $period
     * @param array{user_id?:?int, ip?:?string, user_agent?:?string} $meta
     * @return array{disposed:bool}
     */
    private function activateOne(int $supplierId, array $period, int $id, array $meta): array
    {
        $pdo = $this->db->pdo();
        // Uvnitř cizí transakce se karta vrací jen k savepointu: nepovedená karta nesmí
        // shodit už zařazené karty dávky ani transakci volajícího.
        $own = !$pdo->inTransaction();
        $own ? $pdo->beginTransaction() : $pdo->exec('SAVEPOINT taken_over_card');
        try {
            if ($this->repository->findForUpdate($supplierId, $id) === null) {
                throw new AssetException('not_found', 'Majetek nenalezen.', 404);
            }
            $card = $this->evaluate($supplierId, $period, $id)[0] ?? null;
            if ($card === null) {
                throw new AssetException('not_taken_over_draft', 'Karta není koncept s převzatými odpisy.', 409);
            }
            if ($card['state'] === self::BLOCKED) {
                $issue = array_values(array_filter($card['issues'], static fn (array $i): bool => $i['severity'] === self::BLOCKED))[0];
                throw new AssetException($issue['code'], $issue['message'], 409);
            }
            $userId = isset($meta['user_id']) ? (int) $meta['user_id'] : null;
            $description = $card['description'];
            if ($card['review_notes'] !== []) {
                $description = self::withoutReviewNote($description);
                $this->repository->update($supplierId, $id, ['description' => $description]);
            }
            $this->assets->putIntoUse($supplierId, $id, (string) $card['put_into_use_date'], false, $meta);
            $disposed = false;
            if ($card['disposal'] !== null) {
                $result = $this->disposals->dispose($supplierId, $id, $card['disposal']['date'], null, $userId);
                if (!$result['disposed']) {
                    throw new AssetException('disposal_failed', 'Kartu se nepodařilo vyřadit bez zaúčtování: ' . $result['message'], 409);
                }
                $disposed = true;
            }
            $this->activity->log(self::AUDIT_ACTION, $userId, 'asset', $id, [
                'inventory_number' => $card['inventory_number'],
                'fiscal_year' => (int) $period['fiscal_year'],
                'put_into_use_date' => $card['put_into_use_date'],
                'opening_acc_months' => $card['opening_acc_months'],
                'opening_acc_amount' => $card['opening_acc_amount'],
                'opening_tax_years' => $card['opening_tax_years'],
                'opening_tax_amount' => $card['opening_tax_amount'],
                'taken_over_551' => $card['taken_over_551'],
                'covered_to' => $card['covered_to'],
                'tax_in_year' => $card['tax_in_year'],
                'review_notes' => $card['review_notes'],
                'disposal' => $card['disposal'],
            ], $meta['ip'] ?? null, $meta['user_agent'] ?? null, $supplierId);
            $own ? $pdo->commit() : $pdo->exec('RELEASE SAVEPOINT taken_over_card');
            return ['disposed' => $disposed];
        } catch (\Throwable $e) {
            if (TransactionFailure::aborted($e)) {
                if ($own) {
                    TransactionFailure::rollbackIfAborted($pdo, $e);
                }
                throw $e;
            }
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            } elseif (!$own) {
                $pdo->exec('ROLLBACK TO SAVEPOINT taken_over_card');
                $pdo->exec('RELEASE SAVEPOINT taken_over_card');
            }
            throw $e instanceof PostingException || $e instanceof UnbalancedEntryException
                ? new AssetException($e instanceof PostingException ? $e->errorCode : 'unbalanced_entry', $e->getMessage(), 409)
                : $e;
        }
    }

    /**
     * @param array<string,mixed> $period
     * @return list<array<string,mixed>>
     */
    private function evaluate(int $supplierId, array $period, ?int $onlyId): array
    {
        $startsOn = (string) $period['starts_on'];
        $endsOn = (string) $period['ends_on'];
        $booked = (new BookedAccountingDepreciation($this->db))->draftCards($supplierId, $startsOn, $endsOn);
        $withEntries = array_keys(array_filter($booked, static fn (array $b): bool => $b['last_date'] !== null));

        $params = [$supplierId];
        $filter = self::historySql('a');
        if ($withEntries !== []) {
            $filter = "({$filter} OR a.id IN (" . implode(',', array_fill(0, count($withEntries), '?')) . '))';
            array_push($params, ...$withEntries);
        }
        $only = '';
        if ($onlyId !== null) {
            $only = ' AND a.id = ?';
            $params[] = $onlyId;
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.*,
                    (SELECT COALESCE(SUM(i.amount), 0) FROM asset_improvements i
                      WHERE i.supplier_id = a.supplier_id AND i.asset_id = a.id) AS improvements_total
               FROM assets a
              WHERE a.supplier_id = ? AND a.status = 'draft' AND {$filter}{$only}
              ORDER BY a.inventory_number, a.id"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }
        $accounts = $this->accounts($supplierId);
        $disposals = $this->journalDisposals($supplierId, $startsOn, $endsOn, $rows);
        $year = (int) $period['fiscal_year'];

        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $entries = $booked[$id] ?? ['amount' => 0.0, 'taken_over' => 0.0, 'last_date' => null];
            $issues = [];
            $block = static function (string $code, string $message) use (&$issues): void {
                $issues[] = ['code' => $code, 'severity' => self::BLOCKED, 'message' => $message];
            };
            $warn = static function (string $code, string $message) use (&$issues): void {
                $issues[] = ['code' => $code, 'severity' => 'warning', 'message' => $message];
            };

            $inUse = $row['put_into_use_date'] !== null ? (string) $row['put_into_use_date'] : null;
            $coveredTo = null;
            if ($inUse === null) {
                $block('put_into_use_date_missing', 'Karta nemá datum zařazení. Doplňte ho na kartě podle původního programu.');
            } elseif ($inUse < (string) $row['acquisition_date']) {
                $block('put_into_use_before_acquisition', 'Datum zařazení předchází datu pořízení.');
            } elseif ($inUse > $endsOn) {
                $block('put_into_use_after_period', 'Datum zařazení je po konci účetního období ' . FiscalPeriodKey::label($year) . '.');
            } else {
                $coveredTo = self::monthIndex($inUse) + (int) $row['opening_acc_months'];
                if ($entries['last_date'] !== null && $entries['last_date'] > self::monthEnd($coveredTo)) {
                    $block('journal_beyond_opening', sprintf(
                        'Převzatý deník má odpis karty až do %s, počáteční stav karty ale končí %s. Modul majetku by odepsal měsíce po počátečním stavu podruhé: '
                        . 'na kartě zvyšte počet převzatých měsíců a oprávky o odpisy z deníku.',
                        substr($entries['last_date'], 0, 7),
                        self::month($coveredTo),
                    ));
                } elseif ($entries['last_date'] !== null && $coveredTo > self::monthIndex($entries['last_date'])
                    && $coveredTo <= self::monthIndex($endsOn) && (float) $row['opening_acc_amount'] < self::cost($row) - 0.005) {
                    $warn('opening_beyond_journal', sprintf(
                        'Počáteční stav karty pokrývá odpisy do %s, převzatý deník je má jen do %s. Měsíce mezi nimi se neodepíšou ani modulem.',
                        self::month($coveredTo),
                        substr($entries['last_date'], 0, 7),
                    ));
                }
            }
            if (in_array($row['tax_method'], ['straight', 'accelerated'], true) && $row['tax_group'] === null) {
                $block('tax_group_missing', 'Karta s daňovým odpisem nemá odpisovou skupinu.');
            }
            foreach (['asset_account_code' => 'majetkový účet', 'accumulated_account_code' => 'účet oprávek'] as $field => $label) {
                $code = trim((string) ($row[$field] ?? ''));
                if ($field === 'accumulated_account_code' && $code === '' && $row['tax_method'] === 'none' && (int) $row['opening_acc_months'] === 0) {
                    continue;
                }
                $state = $code === '' ? 'missing' : ($accounts[$code] ?? 'missing');
                if ($state !== 'ok') {
                    $block($field . '_' . $state, match ($state) {
                        'missing' => 'Karta nemá platný ' . $label . ($code !== '' ? ' (' . $code . ' v účtové osnově není)' : '') . '.',
                        'inactive' => ucfirst($label) . ' ' . $code . ' není aktivní.',
                        default => ucfirst($label) . ' ' . $code . ' má analytiky, na kartě musí být analytický účet.',
                    });
                }
            }

            $taxInYear = null;
            $accountingInYear = null;
            if (!array_any($issues, static fn (array $i): bool => $i['severity'] === self::BLOCKED)) {
                try {
                    $plan = $this->assets->plan($supplierId, $id);
                    foreach ($plan['tax'] as $taxRow) {
                        if ((int) $taxRow['fiscal_year'] === $year) {
                            $taxInYear = round((float) $taxRow['amount'], 2);
                        }
                    }
                    foreach ($plan['accounting'] as $accRow) {
                        if ((int) $accRow['fiscal_year'] === $year) {
                            $accountingInYear = round((float) $accRow['amount'], 2);
                        }
                    }
                } catch (\Throwable $e) {
                    if (TransactionFailure::aborted($e)) {
                        throw $e;
                    }
                    $block('plan_failed', 'Odpisový plán karty nejde spočítat: ' . $e->getMessage());
                }
            }

            $disposal = null;
            $found = $disposals[$id] ?? [];
            if (count($found) > 1) {
                $block('disposal_ambiguous', 'Převzatý deník má víc zápisů vyřazení karty (' . implode(', ', array_column($found, 'date')) . '). Kartu zařaďte a vyřaďte ručně.');
            } elseif (count($found) === 1) {
                $disposal = $found[0];
                if ($inUse !== null && $disposal['date'] < $inUse) {
                    $block('disposal_before_put_into_use', 'Zápis vyřazení karty v deníku (' . $disposal['date'] . ') předchází datu zařazení.');
                } elseif (!self::amountMatches($disposal['amount'], self::cost($row))) {
                    $block('disposal_partial', sprintf(
                        'Zápis vyřazení karty v deníku (%s) připisuje na majetkový účet %s, karta má cenu %s. Částečné vyřazení řešte ručně.',
                        $disposal['date'], self::money($disposal['amount']), self::money(self::cost($row)),
                    ));
                } else {
                    $disposalPeriod = $this->periods->findForDate($supplierId, $disposal['date']);
                    if ($disposalPeriod === null || $disposalPeriod['status'] !== 'open') {
                        $block('disposal_period_closed', 'Účetní období data vyřazení ' . $disposal['date'] . ' není otevřené.');
                    }
                }
            }

            $notes = self::reviewNotes($row['description'] !== null ? (string) $row['description'] : null);
            $blocked = array_any($issues, static fn (array $i): bool => $i['severity'] === self::BLOCKED);
            $out[] = [
                'id' => $id,
                'inventory_number' => (string) $row['inventory_number'],
                'name' => (string) $row['name'],
                'description' => $row['description'],
                'kind' => (string) $row['kind'],
                'input_price' => round((float) $row['input_price'], 2),
                'increased_price' => self::cost($row),
                'acquisition_date' => $row['acquisition_date'],
                'put_into_use_date' => $inUse,
                'tax_method' => (string) $row['tax_method'],
                'tax_group' => $row['tax_group'] !== null ? (int) $row['tax_group'] : null,
                'asset_account_code' => $row['asset_account_code'],
                'accumulated_account_code' => $row['accumulated_account_code'],
                'opening_acc_months' => (int) $row['opening_acc_months'],
                'opening_acc_amount' => round((float) $row['opening_acc_amount'], 2),
                'opening_tax_years' => (int) $row['opening_tax_years'],
                'opening_tax_amount' => round((float) $row['opening_tax_amount'], 2),
                'covered_to' => $coveredTo !== null ? self::month($coveredTo) : null,
                'booked_551' => $entries['amount'],
                'taken_over_551' => $entries['taken_over'],
                'last_booked_month' => $entries['last_date'] !== null ? substr($entries['last_date'], 0, 7) : null,
                'tax_in_year' => $taxInYear,
                'accounting_in_year' => $accountingInYear,
                'disposal' => $disposal,
                'review_notes' => $notes,
                'issues' => $issues,
                'state' => $blocked ? self::BLOCKED : ($notes !== [] ? self::REVIEW : self::READY),
            ];
        }
        return $out;
    }

    /**
     * Zápisy převzatého deníku v období, které vyřazují kartu: číslo dokladu = inventární
     * číslo, zaúčtované a nestornované, připisují na majetkový účet karty (u syntetického
     * účtu i na jeho analytiku).
     *
     * @param list<array<string,mixed>> $cards
     * @return array<int,list<array{entry_id:int,date:string,amount:float}>> podle id karty
     */
    private function journalDisposals(int $supplierId, string $startsOn, string $endsOn, array $cards): array
    {
        $byNumber = [];
        foreach ($cards as $card) {
            $number = mb_strtoupper(trim((string) $card['inventory_number']));
            if ($number !== '' && trim((string) $card['asset_account_code']) !== '') {
                $byNumber[$number][] = $card;
            }
        }
        if ($byNumber === []) {
            return [];
        }
        $numbers = array_map('strval', array_keys($byNumber));
        $stmt = $this->db->pdo()->prepare(
            "SELECT e.id, e.entry_date, e.document_no, c.account_code, SUM(l.signed_amount) AS amount
               FROM journal_entries e
               JOIN journal_entry_lines l ON l.supplier_id = e.supplier_id AND l.entry_id = e.id AND l.side = 'credit'
               JOIN chart_of_accounts c ON c.supplier_id = l.supplier_id AND c.id = l.account_id
              WHERE e.supplier_id = ? AND e.entry_date >= ? AND e.entry_date <= ?
                AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                AND NOT EXISTS (SELECT 1 FROM journal_entries o WHERE o.supplier_id = e.supplier_id AND o.reversed_by = e.id)
                AND e.document_no IN (" . implode(',', array_fill(0, count($numbers), '?')) . ")
                AND (c.account_code LIKE '01%' OR c.account_code LIKE '02%')
              GROUP BY e.id, e.entry_date, e.document_no, c.account_code"
        );
        $stmt->execute([$supplierId, $startsOn, $endsOn, ...$numbers]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $code = (string) $row['account_code'];
            foreach ($byNumber[mb_strtoupper(trim((string) $row['document_no']))] ?? [] as $card) {
                $account = trim((string) $card['asset_account_code']);
                if ($code === $account || str_starts_with($code, $account . '.')) {
                    $out[(int) $card['id']][] = ['entry_id' => (int) $row['id'], 'date' => (string) $row['entry_date'], 'amount' => round((float) $row['amount'], 2)];
                }
            }
        }
        return $out;
    }

    /** @return array<string,string> kód účtu => ok | inactive | has_analytics */
    private function accounts(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT c.account_code, c.is_active,
                    EXISTS (SELECT 1 FROM chart_of_accounts x WHERE x.supplier_id = c.supplier_id AND x.parent_id = c.id AND x.is_active = 1) AS has_children
               FROM chart_of_accounts c
              WHERE c.supplier_id = ? AND (c.account_code LIKE '0%')"
        );
        $stmt->execute([$supplierId]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[(string) $row['account_code']] = !(bool) $row['is_active'] ? 'inactive' : ((bool) $row['has_children'] ? 'has_analytics' : 'ok');
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    private function period(int $supplierId, ?int $fiscalYear): ?array
    {
        if ($fiscalYear !== null) {
            return $this->periods->findByYear($supplierId, $fiscalYear);
        }
        return $this->periods->findForDate($supplierId, date('Y-m-d'))
            ?? ($this->periods->listForTenant($supplierId)[0] ?? null);
    }

    private function isTaxEvidence(int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT accounting_mode FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        return $stmt->fetchColumn() === 'tax_evidence';
    }

    private function inventoryNumber(int $supplierId, int $id): string
    {
        return (string) ($this->repository->find($supplierId, $id)['inventory_number'] ?? '');
    }

    /** Vstupní cena zvýšená o technická zhodnocení. @param array<string,mixed> $row */
    private static function cost(array $row): float
    {
        return round((float) $row['input_price'] + (float) ($row['improvements_total'] ?? 0), 2);
    }

    private static function amountMatches(float $a, float $b): bool
    {
        return abs($a - $b) < 0.01;
    }

    private static function monthIndex(string $date): int
    {
        return ((int) substr($date, 0, 4)) * 12 + ((int) substr($date, 5, 2)) - 1;
    }

    private static function month(int $index): string
    {
        return sprintf('%04d-%02d', intdiv($index, 12), $index % 12 + 1);
    }

    private static function monthEnd(int $index): string
    {
        return date('Y-m-t', (int) strtotime(self::month($index) . '-01'));
    }

    private static function money(float $amount): string
    {
        return number_format($amount, 2, ',', ' ') . ' Kč';
    }
}
