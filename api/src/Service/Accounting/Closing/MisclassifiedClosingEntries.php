<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Closing;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\ClosingRepository;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Accounting\AccountingPeriodStatus;
use MyInvoice\Service\Accounting\AccountingRoleProfile;
use MyInvoice\Service\Accounting\AccountRoleResolver;
use MyInvoice\Service\ActivityLogger;
use PDO;

/**
 * Uzávěrkové a otevírací zápisy, které v deníku nenesou uzávěrkový ani otevírací typ.
 *
 * Výsledek hospodaření pro DPPO i výkazy vylučuje jen zápisy `closing`
 * ({@see \MyInvoice\Service\Tax\Return\JournalTaxOrigin::includedSql()}). Převede-li se
 * uzávěrka původního systému (převod výsledkových účtů na 710/702) jako ruční zápis,
 * vynuluje výsledovku a VH vyjde 0 - bez varování. Tahle třída je jediné místo, které
 * takové zápisy hledá (kontrola uzávěrky i předfinalizační kontrola DPPO) a které je
 * přeznačuje na převzatou uzávěrku ({@see ClosingRepository::takenOverClosingEntryIds()}:
 * `closing` bez source_id) a zpět.
 *
 * Nález = zaúčtovaný živý zápis období (není stornovaný ani stornem) mimo typy
 * `closing`/`opening` s řádkem na účtu uzávěrky dle účetního rámce: konečný účet
 * rozvažný a účet zisků a ztrát (`kind = closing`), nebo jen počáteční účet rozvažný
 * (`kind = opening`). Přeznačit jde jen ruční uzávěrkový zápis; ruční otevírací zápis
 * VH nemění a zůstává jen nálezem.
 */
final class MisclassifiedClosingEntries
{
    public const CHECK_KEY = 'closing_entries_misclassified';

    /** Kroky uzávěrky, jejichž výsledek stojí na VH - po přeznačení by zastaraly. */
    private const RESULT_STEPS = ['income_tax', 'deferred_tax', 'partner_share'];

    public function __construct(
        private readonly Connection $db,
        // Jen pro přeznačení ({@see relabel()}); kontrola (find/check) audit nepotřebuje.
        private readonly ?ActivityLogger $activity = null,
    ) {}

    /**
     * @param array<string,mixed> $period řádek accounting_periods (id, ends_on)
     * @return list<array{id:int, entry_date:string, document_no:string, description:string, amount:float,
     *     source_type:string, kind:string, transfers_pl:bool, relabelable:bool}>
     */
    public function find(int $supplierId, array $period): array
    {
        $profile = AccountRoleResolver::fromConnection($this->db)->forDate($supplierId, (string) $period['ends_on']);
        $roles = self::accountRoles($profile);
        $closingCodes = [$roles['final'], $roles['result']];
        $codes = [...$closingCodes, $roles['opening']];
        $prefix = implode(' OR ', array_fill(0, count($codes), 'c.account_code LIKE CONCAT(?, \'%\')'));
        $closingFlag = implode(' OR ', array_fill(0, count($closingCodes), 'a.account_code LIKE CONCAT(?, \'%\')'));
        $stmt = $this->db->pdo()->prepare(
            "WITH candidates AS (
                SELECT DISTINCT e.id
                  FROM chart_of_accounts c
                  JOIN journal_entry_lines l ON l.supplier_id = c.supplier_id AND l.account_id = c.id
                  JOIN journal_entries e     ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
                 WHERE c.supplier_id = ? AND ({$prefix})
                   AND e.period_id = ? AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                   AND e.source_type NOT IN ('closing', 'opening')
                   AND NOT EXISTS (SELECT 1 FROM journal_entries o WHERE o.supplier_id = e.supplier_id AND o.reversed_by = e.id)
             )
             SELECT e.id, e.entry_date, e.document_no, e.description, e.source_type, e.source_id,
                    ROUND(SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE 0 END), 2) AS amount,
                    MAX(CASE WHEN {$closingFlag} THEN 1 ELSE 0 END) AS has_closing,
                    MAX(CASE WHEN a.account_code LIKE '5%' OR a.account_code LIKE '6%' THEN 1 ELSE 0 END) AS has_pl
               FROM candidates k
               JOIN journal_entries e      ON e.id = k.id AND e.supplier_id = ?
               JOIN journal_entry_lines l  ON l.supplier_id = e.supplier_id AND l.entry_id = e.id
               JOIN chart_of_accounts a    ON a.id = l.account_id
              GROUP BY e.id, e.entry_date, e.document_no, e.description, e.source_type, e.source_id
              ORDER BY e.entry_date, e.id"
        );
        $stmt->execute([$supplierId, ...$codes, (int) $period['id'], ...$closingCodes, $supplierId]);
        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $closing = (int) $r['has_closing'] === 1;
            $items[] = [
                'id' => (int) $r['id'],
                'entry_date' => (string) $r['entry_date'],
                'document_no' => (string) ($r['document_no'] ?? ''),
                'description' => (string) ($r['description'] ?? ''),
                'amount' => (float) $r['amount'],
                'source_type' => (string) $r['source_type'],
                'kind' => $closing ? 'closing' : 'opening',
                'transfers_pl' => (int) $r['has_pl'] === 1,
                'relabelable' => $closing && $r['source_type'] === 'manual' && $r['source_id'] === null,
            ];
        }
        return $items;
    }

    /**
     * Nález kontroly pro předkontrolu uzávěrky i DPPO. Blokuje (`blocking`) zápis, který
     * převádí výsledkové účty - ten mění VH; ostatní nálezy jsou upozornění.
     *
     * @param array<string,mixed> $period
     * @return array{ok:bool, blocking:bool, value:array<string,mixed>}
     */
    public function check(int $supplierId, array $period): array
    {
        $items = $this->find($supplierId, $period);
        $blocking = array_values(array_filter($items, static fn (array $i): bool => $i['transfers_pl']));
        return [
            'ok' => $items === [],
            'blocking' => $blocking !== [],
            'value' => [
                'period_id' => (int) $period['id'],
                'count' => count($items),
                'transfers_pl' => count($blocking),
                'amount' => round(array_sum(array_column($blocking, 'amount')), 2),
                // Seznam `items` normalizace nálezů uzávěrky zkrátí a převede na `findings`;
                // id k přeznačení proto jdou zvlášť.
                'relabel_ids' => array_values(array_column(array_filter($items, static fn (array $i): bool => $i['relabelable']), 'id')),
                'items' => array_map(static fn (array $i): array => [
                    'doc_type' => 'journal_entry',
                    'doc_id' => $i['id'],
                    'doc_no' => $i['document_no'],
                    'doc_date' => $i['entry_date'],
                    'note' => $i['description'],
                    'amount' => $i['amount'],
                    'kind' => $i['kind'],
                    'transfers_pl' => $i['transfers_pl'],
                    'relabelable' => $i['relabelable'],
                ], $items),
            ],
        ];
    }

    /**
     * Přeznačí ruční uzávěrkové zápisy na převzatou uzávěrku (`closing`, source_id NULL),
     * s `$revert` převzatou uzávěrku zpět na ruční zápis. Zaúčtování se nemění, jen typ
     * zápisu: VH pro DPPO a výkazy ho pak (ne)vylučují. Důvod je povinný a zapíše se do
     * auditu firmy; deník je systémově verzovaný, takže je dohledatelná i původní hodnota.
     *
     * Uzavřené období se nemění (nejdřív se znovu otevře, stejně jako u ostatních zásahů
     * do uzávěrky). Rozpracovaná uzávěrka s už provedeným krokem, který stojí na VH (daň,
     * odložená daň, podíl společníků), se odmítne - krok by po změně VH zastaral.
     *
     * @param list<int> $entryIds
     * @param array{user_id?:?int, ip?:?string, user_agent?:?string} $meta
     * @return array{period_id:int, entry_ids:list<int>, revert:bool}
     */
    public function relabel(int $supplierId, int $periodId, array $entryIds, string $reason, bool $revert, array $meta = []): array
    {
        $entryIds = array_values(array_unique(array_filter(array_map('intval', $entryIds), static fn (int $id): bool => $id > 0)));
        if ($entryIds === []) {
            throw new ClosingException('validation_failed', 'Vyberte alespoň jeden zápis.', 422);
        }
        if (count($entryIds) > 500) {
            throw new ClosingException('validation_failed', 'Najednou lze přeznačit nejvýše 500 zápisů.', 422);
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new ClosingException('validation_failed', 'Důvod přeznačení je povinný.', 422);
        }
        $reason = mb_substr($reason, 0, 500);
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            return $this->relabelLocked($supplierId, $periodId, $entryIds, $reason, $revert, $meta);
        }
        // Vlastní transakci odvolanou souběhem (deadlock) zopakuje s novým snapshotem.
        return TransactionFailure::retrying($pdo, function () use ($pdo, $supplierId, $periodId, $entryIds, $reason, $revert, $meta): array {
            $pdo->beginTransaction();
            try {
                $result = $this->relabelLocked($supplierId, $periodId, $entryIds, $reason, $revert, $meta);
                $pdo->commit();
                return $result;
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        });
    }

    /**
     * @param list<int> $entryIds
     * @param array<string,mixed> $meta
     * @return array{period_id:int, entry_ids:list<int>, revert:bool}
     */
    private function relabelLocked(int $supplierId, int $periodId, array $entryIds, string $reason, bool $revert, array $meta): array
    {
        $pdo = $this->db->pdo();
        $period = (new AccountingPeriodRepository($this->db))->findForUpdate($periodId, $supplierId);
        if ($period === null) {
            throw new ClosingException('not_found', 'Účetní období #' . $periodId . ' neexistuje.', 404);
        }
        if (AccountingPeriodStatus::isClosed((string) $period['status'])) {
            throw new ClosingException('period_closed', 'Období je uzavřené. Typ zápisů lze změnit až po jeho znovuotevření.', 409);
        }
        $profile = AccountRoleResolver::fromConnection($this->db)->forDate($supplierId, (string) $period['ends_on']);
        if ($profile->framework === AccountingFrameworkService::CZ_504 && !$revert) {
            throw new ClosingException('closing_taken_over_504', 'Převzatou uzávěrku rámec pro neziskové organizace nepodporuje. Zápis stornujte a rok uzavřete průvodcem uzávěrky.', 409);
        }
        if ((string) $period['status'] === 'closing') {
            $steps = $pdo->prepare(
                "SELECT step_key FROM accounting_closing_steps
                  WHERE supplier_id = ? AND period_id = ? AND status = 'done' AND step_key IN ('" . implode("','", self::RESULT_STEPS) . "')"
            );
            $steps->execute([$supplierId, $periodId]);
            $done = $steps->fetchAll(PDO::FETCH_COLUMN);
            if ($done !== []) {
                throw new ClosingException('closing_result_steps_done', 'Rozpracovaná uzávěrka už má provedené kroky, které vycházejí z výsledku hospodaření ('
                    . implode(', ', $done) . '). Nejdřív je vraťte.', 409);
            }
        }

        $allowed = $revert
            ? array_fill_keys($this->relabeledEntryIds($supplierId, $periodId), true)
            : array_fill_keys(array_column(array_filter($this->find($supplierId, $period), static fn (array $i): bool => $i['relabelable']), 'id'), true);
        $rejected = array_values(array_filter($entryIds, static fn (int $id): bool => !isset($allowed[$id])));
        if ($rejected !== []) {
            throw new ClosingException('entries_not_relabelable', $revert
                ? 'Zápisy ' . implode(', ', $rejected) . ' nejsou zápisy přeznačené na převzatou uzávěrku v tomto období.'
                : 'Zápisy ' . implode(', ', $rejected) . ' nejsou ruční uzávěrkové zápisy tohoto období.', 422, ['entry_ids' => $rejected]);
        }

        $in = implode(',', array_fill(0, count($entryIds), '?'));
        $update = $pdo->prepare(
            'UPDATE journal_entries SET source_type = ?, row_version = row_version + 1
              WHERE supplier_id = ? AND period_id = ? AND source_type = ? AND source_id IS NULL AND id IN (' . $in . ')'
        );
        $update->execute([$revert ? 'manual' : 'closing', $supplierId, $periodId, $revert ? 'closing' : 'manual', ...$entryIds]);
        if ($update->rowCount() !== count($entryIds)) {
            throw new ClosingException('version_conflict', 'Zápisy se mezitím změnily - načtěte kontrolu znovu.', 409);
        }
        $bump = $pdo->prepare('UPDATE accounting_periods SET row_version = row_version + 1 WHERE id = ? AND supplier_id = ?');
        $bump->execute([$periodId, $supplierId]);

        if ($this->activity === null) {
            throw new \LogicException('Přeznačení zápisů vyžaduje ActivityLogger.');
        }
        $this->activity->log(
            $revert ? 'accounting.taken_over_closing_reverted' : 'accounting.taken_over_closing_marked',
            $meta['user_id'] ?? null,
            'accounting_period',
            $periodId,
            ['entry_ids' => $entryIds, 'reason' => $reason, 'from' => $revert ? 'closing' : 'manual', 'to' => $revert ? 'manual' : 'closing'],
            $meta['ip'] ?? null,
            $meta['user_agent'] ?? null,
            $supplierId,
        );

        return ['period_id' => $periodId, 'entry_ids' => $entryIds, 'revert' => $revert];
    }

    /**
     * Převzatá uzávěrka období, kterou vytvořilo přeznačení ({@see relabel()}): jen ty zápisy
     * jde vrátit na ruční. Uzávěrku převzatou převodem dat (bez přeznačení) zpět nevrací.
     * Záznamy auditu přeznačení nesou id zápisů; aktuální stav rozhoduje typ zápisu.
     *
     * @return list<int>
     */
    public function relabeledEntryIds(int $supplierId, int $periodId): array
    {
        $taken = (new ClosingRepository($this->db))->takenOverClosingEntryIds($supplierId, $periodId);
        if ($taken === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT payload FROM activity_log
              WHERE entity_type = 'accounting_period' AND entity_id = ? AND supplier_id = ? AND action = 'accounting.taken_over_closing_marked'"
        );
        $stmt->execute([$periodId, $supplierId]);
        $marked = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $payload) {
            foreach ((array) (json_decode((string) $payload, true)['entry_ids'] ?? []) as $id) {
                $marked[(int) $id] = true;
            }
        }
        return array_values(array_filter($taken, static fn (int $id): bool => isset($marked[$id])));
    }

    /** @return array{opening:string, final:string, result:string} */
    private static function accountRoles(AccountingRoleProfile $profile): array
    {
        return [
            'opening' => $profile->account('closing.opening_balance'),
            'final' => $profile->account('closing.final_balance'),
            'result' => $profile->account('result.current'),
        ];
    }
}
