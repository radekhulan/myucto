<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

use MyInvoice\Repository\NonprofitTaxAssessmentRepository;
use MyInvoice\Repository\NonprofitTaxPagedAssessmentRepository;
use MyInvoice\Repository\NonprofitTaxSourceRepository;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentGraphReceipt;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CurrentProviderFactory;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6HistoricProviderFactory;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6ReadMode;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6RevisionCurrency;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules;
use MyInvoice\Service\Tax\Return\TaxReturnException;

/**
 * Jediná čtecí cesta DPPO 504 k aktuálnímu potvrzenému posouzení J6.
 *
 * Legacy (a výslovně převedené) revize se ověřují dosavadním způsobem nad uloženým JSON.
 * Revize uložená jen ve stránkovaném formátu (paged_v2) se ověří proti aktuálnímu otisku
 * účetních podkladů a její výsledek se sestaví z ověřených stránek neměnného grafu.
 */
final readonly class NonprofitDppoAssessmentSource
{
    /** Strop řádků výsledku, které DPPO přebírá do jednoho výpočtu a důkazu. */
    public const int MAX_RESULT_ROWS = 100000;

    /** Hláška končí výčtem období a čísel zápisů zdroje, v katalogu překladů je jen její začátek. */
    private const string PRIOR_YEAR_STALE = 'Potvrzené posouzení J6 navazuje na zdroj z dřívějšího roku, který se od svého potvrzení změnil nebo už potvrzený není. Od nejnovějšího roku odvolejte všechna posouzení, která na uvedené roky navazují čerpáním nebo vratkou, přímo nebo přes jiný rok, včetně uvedených let, pokud sama navazují na dřívější. Potom posouzení znovu potvrďte od nejstaršího roku. Uzavřené období je potřeba nejdřív otevřít; když už otevřít nejde, opravu řeší dodatečné přiznání připravené mimo tento výpočet. Dotčené roky a zápisy zdroje: ';

    public function __construct(
        private NonprofitTaxAssessmentRepository $legacy,
        private NonprofitTaxPagedAssessmentRepository $paged,
        private J6FundingCapacity $fundingCapacity,
        private J6CurrentProviderFactory $current,
        private J6HistoricProviderFactory $historic,
        private \MyInvoice\Infrastructure\Database\Connection $db,
        private NonprofitTaxSourceRepository $sources,
        private J6RevisionCurrency $currency,
    ) {}

    /**
     * @return array{0: array<string,mixed>, 1: array<string,mixed>} [posouzení ve tvaru legacy, receipt pro DPPO]
     */
    public function current(int $supplierId, array $period, array $legacySnapshot): array
    {
        $view = $this->currentView($supplierId, (int) $period['id']);
        if (($view['storage_version'] ?? null) !== 'paged_v2' || !isset($view['graph_receipt_hash'])) {
            return [$view, NonprofitDppoJ6Receipt::capture($period, $legacySnapshot, $view)];
        }
        return [$view, NonprofitDppoJ6Receipt::capturePaged($period, $view, $view['graph_receipt_hash'])];
    }

    /** Poslední revize období je potvrzená; o aktuálnosti vůči podkladům nerozhoduje. */
    public static function confirmed(?array $assessment): bool
    {
        return $assessment !== null && $assessment['status'] === 'confirmed';
    }

    /** Má období potvrzené posouzení (bez ohledu na aktuálnost)? */
    public function hasConfirmed(int $supplierId, int $periodId): bool
    {
        return self::confirmed($this->legacy->latest($supplierId, $periodId, true));
    }

    /** Období bez potvrzeného posouzení J6; sdílí ho výpočet i připravenost DPPO. */
    public static function assessmentRequired(): TaxReturnException
    {
        return new TaxReturnException('nonprofit_dppo_assessment_required', 'DPPO 504 vyžaduje aktuální potvrzené posouzení J6.', 422);
    }

    /** Podklady období mají zjištění, které je třeba opravit; ukáže je Zjištění podkladů. */
    public static function sourcesIncomplete(): TaxReturnException
    {
        return new TaxReturnException('nonprofit_dppo_sources_incomplete', NonprofitTaxAssessmentException::MSG_SOURCES_INCOMPLETE, 422);
    }

    /** Mají podklady s řádky fondu zjištění k opravě ({@see J6CurrentProviderFactory::fundSourcesIncomplete()})? */
    public function fundSourcesIncomplete(int $supplierId, int $periodId, array $legacyFindings): bool
    {
        return $this->current->fundSourcesIncomplete($supplierId, $periodId, $legacyFindings, true);
    }

    /**
     * Aktuální potvrzené posouzení období ve tvaru legacy (result.rows, snapshot.legal_profile),
     * ověřené proti dnešním účetním podkladům. Používá DPPO i použití daňové úspory.
     * Podklady se zjištěním k opravě hlásí zvlášť, i když posouzení chybí: potvrzení by s nimi neprošlo.
     */
    public function currentView(int $supplierId, int $periodId): array
    {
        $assessment = $this->legacy->latest($supplierId, $periodId, true);
        if (!self::confirmed($assessment)) {
            throw $this->current->hasFindings($supplierId, $periodId, true) ? self::sourcesIncomplete() : self::assessmentRequired();
        }
        if (!self::pagedOnly($assessment)) {
            try {
                $this->fundingCapacity->assertCurrentReceipt($supplierId, $assessment);
            } catch (NonprofitTaxAssessmentException $e) {
                if (!in_array($e->errorCode, ['nonprofit_tax_funding_changed', 'nonprofit_tax_paged_history_required'], true)) throw $e;
                // Legacy snímek za stránkovaně posouzeným obdobím nejde sestavit, revize aktuální být nemůže (stejně
                // NonprofitTaxAssessmentGuard): o zjištěních rozhodnou stránkované podklady.
                if (self::pagedHistory($this->db, $supplierId, $periodId, true)) {
                    $incomplete = $this->current->hasFindings($supplierId, $periodId, true);
                } else {
                    $findings = $this->sources->snapshot($supplierId, $periodId, true)['findings'];
                    $incomplete = J6SourceRules::withoutUnsupportedFund($findings) !== [] || $this->fundSourcesIncomplete($supplierId, $periodId, $findings);
                }
                if ($incomplete) throw self::sourcesIncomplete();
                self::stale();
            }
            return $assessment;
        }
        [$row, $receipt] = $this->pagedRow($supplierId, $assessment['id']);
        $rules = $this->current->rules($assessment, true);
        $fingerprint = $this->current->fingerprint($supplierId, $periodId, true, rules: $rules);
        if ($this->current->sourcesIncomplete($supplierId, $periodId, $fingerprint, $rules, $receipt->snapshotInputHash, true)) throw self::sourcesIncomplete();
        if ($fingerprint->findingCount !== 0 || !hash_equals($fingerprint->inputHash, $receipt->snapshotInputHash)) self::stale();
        $priorYears = $this->currency->stalePriorYears($row, true);
        if ($priorYears !== []) self::priorYearStale($priorYears);
        return $this->pagedView($row, $receipt);
    }

    /**
     * Konkrétní (i historická) potvrzená revize ve tvaru legacy pro ověření dříve
     * zaznamenaného použití úspory. Neověřuje aktuálnost podkladů, jen neměnnost revize.
     */
    public function historicalView(int $supplierId, int $assessmentId): array
    {
        $assessment = $this->legacy->find($supplierId, $assessmentId);
        if (!self::pagedOnly($assessment)) {
            $this->fundingCapacity->assertHistoricalReceipt($supplierId, $assessment);
            return $assessment;
        }
        [$row, $receipt] = $this->pagedRow($supplierId, $assessmentId);
        return $this->pagedView($row, $receipt);
    }

    /** @return array{0: array<string,mixed>, 1: J6AssessmentGraphReceipt} */
    private function pagedRow(int $supplierId, int $assessmentId): array
    {
        $row = $this->paged->find($supplierId, $assessmentId, true);
        $receipt = $row['graph_receipt'] ?? null;
        if (!$receipt instanceof J6AssessmentGraphReceipt || $row['status'] !== 'confirmed') self::stale();
        return [$row, $receipt];
    }

    private function pagedView(array $row, J6AssessmentGraphReceipt $receipt): array
    {
        $providers = $this->historic->create($this->paged->binding($row), J6ReadMode::HISTORIC);
        return ['id' => $row['id'], 'supplier_id' => $row['supplier_id'], 'period_id' => $row['period_id'],
            'revision_no' => $row['revision_no'], 'status' => $row['status'], 'ruleset' => $row['ruleset'],
            'storage_version' => 'paged_v2', 'input_hash' => $receipt->snapshotInputHash,
            'request_hash' => $row['request_hash'], 'graph_receipt_hash' => (string) $receipt->toArray()['receipt_hash'],
            // Stránkovaný zdroj právní profil nenese; použije se potvrzený profil období jako v legacy snímku.
            'snapshot' => ['legal_profile' => (new NonprofitLegalProfileService($this->db))->assessmentContext($row['supplier_id'], $row['period_id'], true)['legal_profile'] ?? null],
            'result' => $this->result($providers, $receipt)];
    }

    /**
     * Potvrzená revize uzamčeného období nezná řádky fondu, které podklady dnes obsahují
     * ({@see \MyInvoice\Service\Tax\Nonprofit\Snapshot\J6RevisionRules::outdated()}).
     */
    public function rulesOutdated(int $supplierId, int $periodId): bool
    {
        return $this->current->outdated($this->legacy->latest($supplierId, $periodId, true), true);
    }

    /** Verze pravidel čtečky, ve které se ověřují podklady aktuální revize období ({@see J6SourceRules}). */
    public function currentRules(int $supplierId, int $periodId): string
    {
        return $this->current->rules($this->legacy->latest($supplierId, $periodId, true), true);
    }

    /** Aktuální revize období vznikla stránkovanou cestou a nemá legacy snímek podkladů. */
    public function currentIsPagedOnly(int $supplierId, int $periodId): bool
    {
        $assessment = $this->legacy->latest($supplierId, $periodId, true);
        return $assessment !== null && $assessment['status'] === 'confirmed' && self::pagedOnly($assessment);
    }

    /**
     * Legacy snímek zdrojů období nejde sestavit: aktuální revize období nebo revize
     * některého předchozího období vznikla stránkovanou cestou. Podklady období se pak
     * dokládají otiskem stránkovaného zdroje (J6CurrentProviderFactory::fingerprint).
     */
    public static function pagedHistory(\MyInvoice\Infrastructure\Database\Connection $db, int $supplierId, int $periodId, bool $currentRead = false): bool
    {
        $assessments = new NonprofitTaxAssessmentRepository($db);
        $latest = $assessments->latest($supplierId, $periodId, $currentRead);
        if ($latest !== null && $latest['status'] === 'confirmed' && self::pagedOnly($latest)) return true;
        $paged = array_values(array_filter($assessments->effectiveOtherPeriods($supplierId, $periodId, $currentRead), self::pagedOnly(...)));
        if ($paged === []) return false;
        $stmt = $db->pdo()->prepare('SELECT id, starts_on, ends_on FROM accounting_periods WHERE supplier_id = ?');
        $stmt->execute([$supplierId]);
        $periods = array_column($stmt->fetchAll(\PDO::FETCH_ASSOC), null, 'id');
        $startsOn = (string) ($periods[$periodId]['starts_on'] ?? '');
        foreach ($paged as $revision) if ((string) ($periods[$revision['period_id']]['ends_on'] ?? '') < $startsOn) return true;
        return false;
    }

    /** Revize bez původního legacy JSON (vznikla stránkovanou cestou). */
    public static function pagedOnly(array $assessment): bool
    {
        return ($assessment['storage_version'] ?? null) === 'paged_v2' && ($assessment['legacy_input_hash'] ?? null) === null;
    }

    private function result(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6HistoricProviderSet $providers, J6AssessmentGraphReceipt $receipt): array
    {
        if ($receipt->ruleset !== NonprofitTaxRules::VERSION) self::stale();
        if (($receipt->counts['result'] ?? PHP_INT_MAX) > self::MAX_RESULT_ROWS) {
            throw new TaxReturnException('nonprofit_dppo_assessment_too_large',
                'Posouzení má příliš mnoho řádků pro jeden výpočet DPPO 504.', 422);
        }
        $rows = [];
        foreach ($providers->calculation->pages('result', 500) as $page) {
            foreach ($page as $result) {
                unset($result['result_row_hash']);
                $rows[] = $result;
            }
        }
        $summary = $receipt->summary;
        return ['ruleset' => NonprofitTaxRules::VERSION, 'profile' => $summary['profile'],
            'assessment_method' => $summary['assessment_method'],
            'accounting_result_cents' => $summary['accounting_result_cents'],
            'excluded_revenue_cents' => $summary['excluded_revenue_cents'],
            'cost_addbacks_cents' => $summary['cost_addbacks_cents'],
            'assessed_result_cents' => $summary['assessed_result_cents'],
            'scope' => 'classification_bridge_before_general_adjustments', 'dppo_supported' => false,
            'rows' => $rows, 'external_adjustments' => []];
    }

    /** @param list<array{starts_on:string,ends_on:string,entry_ids:list<int>,source_count:int,entry_count?:int}> $priorYears */
    private static function priorYearStale(array $priorYears): never
    {
        $date = static fn (string $value): string => (new \DateTimeImmutable($value))->format('d.m.Y');
        $years = array_map(static fn (array $year): string => $date($year['starts_on']) . '–' . $date($year['ends_on'])
            . ($year['entry_ids'] === [] ? '' : ' (' . implode(', ', array_map(static fn (int $id): string => '#' . $id, $year['entry_ids']))
                . (($year['entry_count'] ?? $year['source_count']) > count($year['entry_ids']) ? ', …' : '') . ')'), $priorYears);
        throw new TaxReturnException('nonprofit_dppo_j6_receipt_invalid', self::PRIOR_YEAR_STALE . implode('; ', $years), 409);
    }

    private static function stale(): never
    {
        throw new TaxReturnException('nonprofit_dppo_j6_receipt_invalid',
            'Potvrzené posouzení J6 neodpovídá aktuálním účetním podkladům nebo právnímu profilu období. Potvrďte posouzení znovu. V uzavřeném období to jde až po jeho otevření; když už otevřít nejde, opravu řeší dodatečné přiznání připravené mimo tento výpočet.', 409);
    }
}
