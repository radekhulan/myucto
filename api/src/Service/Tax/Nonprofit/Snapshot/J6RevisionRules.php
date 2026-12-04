<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Snapshot;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingFrameworkRepository;
use MyInvoice\Repository\JointAllocationReadRepository;
use MyInvoice\Repository\NonprofitTaxSnapshotManifestRepository;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Accounting\AccountingRoleProfile;
use MyInvoice\Service\Tax\Nonprofit\NonprofitFundOpening;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\SourceFacts\NonprofitTaxSourceFactRegistry;

/**
 * Verze pravidel čtečky, ve které se ověřuje aktuálnost revize J6 (stránkované i legacy).
 *
 * Potvrzená revize se ověřuje ve verzi, se kterou vznikla ({@see J6SourceRules::forRevision()}). Výjimkou je revize
 * podle {@see J6SourceRules::BASE} v otevřeném (nebo uzavíraném) období, jehož podklady podle nejnovějších pravidel
 * obsahují řádky fondu (přijetí na fond, vazbu zúčtování fondu nebo zjištění fondu): ta se ověřuje nejnovějšími
 * pravidly, takže zastará a posouzení se potvrdí znovu. Uzamčené období potvrdit znovu nejde, revize v něm zůstane
 * platná a {@see outdated()} vrátí upozornění (oprava je rozhodnutí poplatníka, dodatečné přiznání).
 */
final class J6RevisionRules
{
    public function __construct(
        private readonly Connection $db,
        private readonly NonprofitTaxSnapshotBatchReader $reader,
        private readonly NonprofitTaxSnapshotManifestRepository $manifests,
    ) {}

    /** Pro místa sestavovaná bez kontejneru (legacy snímek, odložená daň). */
    public static function create(Connection $db, ?AccountingFrameworkService $frameworks = null, ?JointAllocationReadRepository $joint = null): self
    {
        $frameworks ??= new AccountingFrameworkService($db, new AccountingFrameworkRepository($db));
        return new self($db,
            new NonprofitTaxSnapshotBatchReader($db, $frameworks, $joint ?? new JointAllocationReadRepository($db), new NonprofitTaxSourceFactRegistry()),
            new NonprofitTaxSnapshotManifestRepository($db, new NonprofitTaxSnapshotHasher()));
    }

    /** Pravidla, ve kterých se ověřuje aktuálnost revize (řádek `nonprofit_tax_assessments`). */
    public function forRevision(?array $revision, bool $currentRead = false): string
    {
        $rules = J6SourceRules::forRevision($revision, $this->manifests, $currentRead);
        if ($rules !== J6SourceRules::BASE) return $rules;
        [$supplierId, $periodId] = [(int) $revision['supplier_id'], (int) $revision['period_id']];
        return $this->periodOpen($supplierId, $periodId, $currentRead) && $this->hasFundSources($supplierId, $periodId, $currentRead)
            ? J6SourceRules::LATEST : J6SourceRules::BASE;
    }

    /**
     * Potvrzená revize uzamčeného období vznikla podle pravidel bez fondu, ale podklady podle nejnovějších pravidel
     * řádky fondu obsahují: revize zůstává platná, posouzení a přiznání roku je však třeba prověřit (dodatečné přiznání).
     */
    public function outdated(?array $revision, bool $currentRead = false): bool
    {
        if (J6SourceRules::forRevision($revision, $this->manifests, $currentRead) !== J6SourceRules::BASE) return false;
        [$supplierId, $periodId] = [(int) $revision['supplier_id'], (int) $revision['period_id']];
        if ($this->periodOpen($supplierId, $periodId, $currentRead)) return false;
        try {
            return $this->hasFundSources($supplierId, $periodId, $currentRead);
        } catch (NonprofitTaxAssessmentException) {
            // Podklady podle nejnovějších pravidel nejdou sestavit (např. zápis modulu fondů bez události): uzamčené
            // období se tím neblokuje, revize platí dál a upozornění vede k prověření posouzení.
            return true;
        }
    }

    /**
     * Obsahují podklady období podle nejnovějších pravidel řádky fondu? Bez řádku účtu fondu v období se podklady
     * nečtou (jeden dotaz přes index řádků podle účtu); jinak rozhodne čtečka, ne odhad z deníku.
     */
    public function hasFundSources(int $supplierId, int $periodId, bool $currentRead = false): bool
    {
        $fund = (new AccountingRoleProfile(AccountingFrameworkService::CZ_504))->account('result.funds');
        // Sonda je nadmnožinou kritérií čtečky: systémové zápisy (uzávěrka, příděl ze zisku, otevření účtů) řádky
        // fondu ani zjištění nedávají, zápisy modulu fondů ano (vazba zúčtování). Jde po zápisech období.
        $stmt = $this->db->pdo()->prepare("SELECT 1 FROM journal_entries e
            JOIN journal_entry_lines l ON l.supplier_id=e.supplier_id AND l.entry_id=e.id
            JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            WHERE e.supplier_id=? AND e.period_id=? AND e.posted_at IS NOT NULL AND a.account_code LIKE ?
              AND e.source_type NOT IN ('closing','profit_distribution') AND NOT " . NonprofitFundOpening::entrySql('e') . ' LIMIT 1'
            . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, $periodId, $fund . '%']);
        if ($stmt->fetchColumn() === false) return false;
        $after = null;
        do {
            $page = $this->reader->page($supplierId, $periodId, $after, 500, $currentRead, J6SourceRules::LATEST);
            foreach ($page->rows as $row) if (self::fundRow($row)) return true;
            foreach ($page->findings as $finding) if (str_starts_with((string) ($finding['code'] ?? ''), 'fund_')) return true;
            $after = $page->nextCursor;
        } while ($after !== null);
        return false;
    }

    private static function fundRow(array $row): bool
    {
        return in_array($row['kind'] ?? null, ['receipt', 'fund_decrease'], true) || isset($row['fund_release']);
    }

    private function periodOpen(int $supplierId, int $periodId, bool $currentRead): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT status FROM accounting_periods WHERE supplier_id=? AND id=?'
            . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, $periodId]);
        return in_array($stmt->fetchColumn(), ['open', 'closing'], true);
    }
}
