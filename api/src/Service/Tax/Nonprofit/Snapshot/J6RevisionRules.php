<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Snapshot;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingFrameworkRepository;
use MyInvoice\Repository\JointAllocationReadRepository;
use MyInvoice\Repository\NonprofitTaxSnapshotManifestRepository;
use MyInvoice\Repository\NonprofitTaxSourceRepository;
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
 *
 * Revize podle verze bez {@see J6SourceRules::CANCELLED_ALLOCATIONS} se ověřuje ve své verzi i v období s alokací
 * zrušenou v témže období, takže beze změny dat platí dál. Nejnovějšími pravidly se v otevřeném období ověřuje, až když
 * podle své verze podklady sestavit nejde, protože se po zrušení změnil zdroj zrušené dávky (409
 * nonprofit_tax_joint_changed, {@see NonprofitTaxSnapshotBatchReader::cancelledSourcesChanged()}): zastará a potvrdí se znovu, místo aby trvale blokovala
 * kontrolu uzávěrky i historii financování dalších let. Uzamčené období se nemění a upozornění nedostane: data se v něm
 * nemění a pravidla fund-gifts.v1 řádky dávky ukazovala všechny, rozhodnutí o nich potvrdil poplatník.
 *
 * Revize podle verze bez {@see J6SourceRules::REVERSED_PAIRS} čte zápis a jeho storno v témže období jako dřív (oba
 * řádky a jejich zjištění), podle své verze jde ověřit vždy a platí dál v otevřeném i uzamčeném období.
 *
 * Rozepsaný koncept ({@see forDraft()}) se ověřuje ve verzi svých podkladů stejně. Koncept podle dřívější verze
 * s řádkem před první definicí účtu, řádky fondu (u BASE), alokací zrušenou v témže období nebo neutrálním
 * stornovaným párem potvrdit nejde: vrátí `nonprofit_tax_draft_rules_changed` a podklady konceptu se obnoví se zachováním rozhodnutí
 * u nezměněných řádků. Koncept se na rozdíl od revize převádí hned: podle dřívější verze nese u kompenzací zdroje bez
 * členění zjištění, která doplnění na zdroji neopraví, a potvrdit by ho nešlo ani beze změny dat.
 */
final class J6RevisionRules
{
    /** @var array<string,bool> výsledek sondy uzamčeného období podle dodavatele, období a verze řádku období */
    private array $lockedFundSources = [];
    private ?J6ReversedPairs $pairs = null;

    public function __construct(
        private readonly Connection $db,
        private readonly NonprofitTaxSnapshotBatchReader $reader,
        private readonly NonprofitTaxSnapshotManifestRepository $manifests,
        /** Pravidla nových podkladů (shodně s {@see NonprofitTaxSnapshotMaterializer::$rules}); jen podle nich koncept zastará. */
        private readonly string $rules = J6SourceRules::LATEST,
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
        if ($revision === null || $rules === $this->rules) return $rules;
        [$supplierId, $periodId] = [(int) $revision['supplier_id'], (int) $revision['period_id']];
        return $this->periodOpen($supplierId, $periodId, $currentRead) && $this->superseded($rules, $supplierId, $periodId, $currentRead, true)
            ? $this->rules : $rules;
    }

    /**
     * Čtou nejnovější pravidla období jinak než verze revize nebo konceptu tak, že ji nahrazují? Řádky fondu
     * ({@see hasFundSources()}) proti {@see J6SourceRules::BASE}, alokace zrušená v témže období proti verzím bez
     * {@see J6SourceRules::CANCELLED_ALLOCATIONS}; u revize jen tehdy, když ji podle její verze ověřit nejde.
     */
    private function superseded(string $rules, int $supplierId, int $periodId, bool $currentRead, bool $revision = false): bool
    {
        if (J6SourceRules::cancelledAllocations($this->rules) && !J6SourceRules::cancelledAllocations($rules)
            && ($revision ? $this->reader->cancelledSourcesChanged($supplierId, $this->cancelledBatchIds($supplierId, $periodId, $currentRead), $currentRead)
                : $this->hasCancelledAllocations($supplierId, $periodId, $currentRead))) return true;
        return $rules === J6SourceRules::BASE && J6SourceRules::fundGifts($this->rules) && $this->hasFundSources($supplierId, $periodId, $currentRead);
    }

    /**
     * Má období alokaci zrušenou v témže období (alokační zápis i protizápis zrušení jsou zápisy období)? Nadmnožina
     * {@see \MyInvoice\Repository\NonprofitTaxSourceRepository::cancelledJointBatchIds()}: ta navíc vyžaduje shodné
     * členění dvojic, které se liší jen po ručním zásahu do deníku; takové období se pak jen znovu potvrdí. Zrušení
     * jsou vzácná, dotaz jde po zrušeních dodavatele.
     */
    public function hasCancelledAllocations(int $supplierId, int $periodId, bool $currentRead = false): bool
    {
        return $this->cancelledBatchIds($supplierId, $periodId, $currentRead, 1) !== [];
    }

    /**
     * Zámek při currentRead drží řádky zrušení, dávek a jejich alokačních zápisů a zápisů zrušení: ty jsou neměnné
     * (JointAllocationUseGuard::assertNotAllocationEntries), souběžný zápis do období je nezamyká.
     * @return list<int> dávky zrušené v témže období
     */
    private function cancelledBatchIds(int $supplierId, int $periodId, bool $currentRead, ?int $limit = null): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT c.batch_id FROM joint_allocation_cancellations c
            JOIN joint_allocation_batches b ON b.supplier_id=c.supplier_id AND b.id=c.batch_id
            JOIN journal_entries eb ON eb.supplier_id=b.supplier_id AND eb.id=b.journal_entry_id
            JOIN journal_entries ec ON ec.supplier_id=c.supplier_id AND ec.id=c.reversal_entry_id
            WHERE c.supplier_id=? AND eb.period_id=? AND ec.period_id=? ORDER BY c.batch_id' . ($limit !== null ? ' LIMIT ' . $limit : '')
            . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, $periodId, $periodId]);
        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Má období neutrální stornovaný pár, který čtečky čtou ({@see J6ReversedPairs::exists()})? Čte jen páry období podle
     * SSOT hlavní knihy a jejich řádky do první dávky s neutrálním párem, ne celé podklady.
     */
    public function hasReversedPairs(int $supplierId, int $periodId, bool $currentRead = false): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT id, starts_on, ends_on FROM accounting_periods WHERE supplier_id=? AND id=?' . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, $periodId]);
        $period = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $period !== false && ($this->pairs ??= new J6ReversedPairs($this->db))->exists($supplierId, $period, $currentRead);
    }

    private function capturedLineBeforeFirstDefinition(int $supplierId, int $periodId, int $manifestId, bool $currentRead): bool
    {
        if ($manifestId <= 0) return false;
        $lock = $currentRead ? ' FOR UPDATE' : '';
        $stmt = $this->db->pdo()->prepare("SELECT d.account_id, d.effective_from
            FROM accounting_account_definition_history d
            JOIN accounting_periods p ON p.supplier_id=d.supplier_id AND p.id=?
            WHERE d.supplier_id=? AND d.effective_from>p.starts_on
              AND NOT EXISTS (SELECT 1 FROM accounting_account_definition_history h
                  WHERE h.supplier_id=d.supplier_id AND h.account_id=d.account_id AND h.effective_from<d.effective_from{$lock})
              AND EXISTS (SELECT 1 FROM journal_entry_lines l
                  JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
                  WHERE l.supplier_id=d.supplier_id AND l.account_id=d.account_id AND e.period_id=p.id
                    AND e.posted_at IS NOT NULL AND e.entry_date<d.effective_from{$lock}){$lock}");
        $stmt->execute([$periodId, $supplierId]);
        $first = $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
        if ($first === []) return false;

        $until = max($first);
        $after = -1;
        do {
            $chunks = $this->manifests->chunkPage($supplierId, $manifestId, $after, 4, $currentRead);
            foreach ($chunks as $chunk) {
                $after = (int) $chunk['ordinal'];
                $payload = json_decode($chunk['payload_json'], true, flags: JSON_THROW_ON_ERROR);
                if (($payload['first_cursor']['entry_date'] ?? '') >= $until) return false;
                foreach ($payload['rows'] as $row) {
                    if (isset($first[$row['account_id']]) && $row['date'] < $first[$row['account_id']]
                        && NonprofitTaxSourceRepository::taxAccount($row['account_code'])) return true;
                }
            }
        } while (count($chunks) === 4);
        return false;
    }

    /** Verze pravidel, podle které vznikl zmrazený snímek konceptu (bez sondy podkladů). */
    public function capturedRules(array $draft, bool $currentRead = false): string
    {
        return J6SourceRules::forDraft($draft, $this->manifests, $currentRead);
    }

    /**
     * Pravidla, ve kterých se ověřuje rozepsaný koncept (náhled i potvrzení).
     *
     * @throws NonprofitTaxAssessmentException nonprofit_tax_draft_rules_changed koncept podle {@see J6SourceRules::BASE}
     *         v období, jehož podklady podle nejnovějších pravidel obsahují řádky fondu; koncept bez zmrazeného zdroje
     *         obnovit nejde, proto stejně jako obálka nonprofit_tax_draft_source_not_captured (jen reset)
     */
    public function forDraft(array $draft, bool $currentRead = false): string
    {
        $rules = J6SourceRules::forDraft($draft, $this->manifests, $currentRead);
        if (!$this->draftRulesChanged($draft, $currentRead)) return $rules;
        if ((int) ($draft['source_manifest_id'] ?? 0) <= 0) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_source_not_captured', 'Koncept nemá neměnný stránkovaný zdroj.', 409);
        }
        throw self::rulesChangedError();
    }

    /** Jedna chyba pro příznak akce (J6DraftAvailability) i pro odmítnutí náhledu a potvrzení. */
    public static function rulesChangedError(): NonprofitTaxAssessmentException
    {
        return new NonprofitTaxAssessmentException('nonprofit_tax_draft_rules_changed',
            'Pravidla pro výběr podkladů se změnila. Obnovte koncept a zkontrolujte převzatá rozhodnutí.', 409);
    }

    /**
     * Koncept s neutrálním stornovaným párem nebo s řádkem před první definicí účtu vyžaduje obnovu, pokud
     * vznikl před {@see J6SourceRules::REVERSED_PAIRS}. Potvrzená revize se dál ověřuje podle své verze.
     */
    public function draftRulesChanged(array $draft, bool $currentRead = false): bool
    {
        $rules = J6SourceRules::forDraft($draft, $this->manifests, $currentRead);
        if ($rules === $this->rules) return false;
        try {
            $supplierId = (int) $draft['supplier_id'];
            $periodId = (int) $draft['period_id'];
            if (J6SourceRules::reversedPairs($this->rules) && !J6SourceRules::reversedPairs($rules)
                && ($this->hasReversedPairs($supplierId, $periodId, $currentRead)
                    || $this->capturedLineBeforeFirstDefinition($supplierId, $periodId, (int) ($draft['source_manifest_id'] ?? 0), $currentRead))) return true;
            return $this->superseded($rules, $supplierId, $periodId, $currentRead);
        } catch (NonprofitTaxAssessmentException) {
            // Podklady podle nejnovějších pravidel nejdou sestavit (např. zápis modulu fondů bez události): podle starých
            // pravidel by se potvrdilo bez nich. Potvrdit nejde a obnovení podkladů vrátí důvod ze čtečky, dokud se zápis neopraví.
            return true;
        }
    }

    /**
     * Potvrzená revize uzamčeného období vznikla podle pravidel bez fondu, ale podklady podle nejnovějších pravidel
     * řádky fondu obsahují: revize zůstává platná, posouzení a přiznání roku je však třeba prověřit (dodatečné přiznání).
     */
    public function outdated(?array $revision, bool $currentRead = false): bool
    {
        if (J6SourceRules::forRevision($revision, $this->manifests, $currentRead) !== J6SourceRules::BASE) return false;
        [$supplierId, $periodId] = [(int) $revision['supplier_id'], (int) $revision['period_id']];
        [$status, $rowVersion] = $this->periodState($supplierId, $periodId, $currentRead);
        if (in_array($status, ['open', 'closing'], true)) return false;
        // Podklady uzamčeného období se nemění (deník, moduly fondů a párování storna zámek období odmítá): výsledek sondy
        // (čte i celý rok) platí, dokud se období znovu neotevře (row_version). Paměť drží jen instance, tedy jeden požadavek
        // nebo jednu úlohu workeru; změna číselníku účtů se tak projeví nejpozději v dalším požadavku. Čtení se zámkem
        // výsledek čtení bez zámku nepřebírá.
        return $this->lockedFundSources[$supplierId . ':' . $periodId . ':' . $rowVersion . ':' . (int) $currentRead] ??= (function () use ($supplierId, $periodId, $currentRead): bool {
            try {
                return $this->hasFundSources($supplierId, $periodId, $currentRead);
            } catch (NonprofitTaxAssessmentException) {
                // Podklady podle nejnovějších pravidel nejdou sestavit (např. zápis modulu fondů bez události): uzamčené
                // období se tím neblokuje, revize platí dál a upozornění vede k prověření posouzení.
                return true;
            }
        })();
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
            $page = $this->reader->page($supplierId, $periodId, $after, 500, $currentRead, $this->rules);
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
        return in_array($this->periodState($supplierId, $periodId, $currentRead)[0], ['open', 'closing'], true);
    }

    /** @return array{0:?string,1:int} stav a verze řádku období */
    private function periodState(int $supplierId, int $periodId, bool $currentRead): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT status, row_version FROM accounting_periods WHERE supplier_id=? AND id=?'
            . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, $periodId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? [null, 0] : [(string) $row['status'], (int) $row['row_version']];
    }
}
