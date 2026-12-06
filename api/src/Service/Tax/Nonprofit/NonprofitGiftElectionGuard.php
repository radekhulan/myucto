<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\NonprofitTaxAssessmentRepository;
use MyInvoice\Service\Accounting\AccountRoleResolver;
use MyInvoice\Repository\NonprofitTaxSnapshotManifestRepository;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotBatchReader;
use PDO;

/**
 * Volba osvobození daru (`claim_exemption`) je po potvrzení posouzení nevratná: daň
 * z daru se jednou rozhodnutou volbou řídí i v dalších letech. Platí pro každé potvrzení
 * posouzení bez ohledu na cestu (původní posouzení s řádky v JSON i stránkované J6),
 * proto je kontrola tady a volají ji obě. Dřív žila jako privátní metoda původní služby
 * a stránkované potvrzení ji obcházelo (#399).
 *
 * Dar se páruje podle původního řádku deníku (`origin.line_id`), takže rozdělený dar je
 * jeden dar: všechny jeho části musí mít stejný právní titul i volbu. Dar přijatý na fond
 * je jeden dar s řádkem přijetí: zúčtování z fondu (`facts.receipt.line_id`) se páruje s přijetím,
 * takže volbu nese rozhodnutí v období přijetí a čerpání ji jen přebírají.
 */
final readonly class NonprofitGiftElectionGuard
{
    public function __construct(
        private NonprofitTaxAssessmentRepository $assessments,
        private J6FundingProjection $funding,
        private Connection $db,
        private NonprofitFundDecreases $decreases,
        private NonprofitTaxSnapshotManifestRepository $manifests,
    ) {}

    /** Zařazení výnosu, které most DPPO vyloučí z výsledku (ř. 109, 110, 101, 100, 120, 140): storno s ním základ nesnižuje. */
    private const OFFSETTING = [['exempt', 'none'], ['out_of_scope', 'none'], ['subject', 'already_taxed'], ['subject', 'final_withholding']];

    /** Klíč čerpání, pod kterým jsou platné úbytky fondu ostatních období ({@see NonprofitFundDecreases}); období mají id > 0. */
    private const int RETURNS = 0;

    /**
     * @param iterable<array{origin:int, title:string, claim_exemption:mixed}> $current řádky
     *        potvrzované revize
     * @param ?int $currentId id potvrzované revize, pokud už je uložená v historii
     *
     * @throws NonprofitTaxAssessmentException nonprofit_tax_gift_election_locked
     */
    public function assert(int $supplierId, iterable $current, ?int $currentId = null): void
    {
        $elections = [];
        // Rozhodnutí přijetí na fond podle řádku přijetí a zúčtování z fondu (porovnají se s přijetím až na konci).
        $receipts = [];
        $releases = [];
        // Volba u čerpání bez posouzeného přijetí se dokládá u každého čerpání zvlášť a drží ji jeho vlastní řádek.
        $ownElections = [];
        // Čerpání podle období: platí poslední potvrzená revize, potvrzované období nahrazuje revize právě potvrzovaná.
        // Odvolané období nečerpá: platná je jen poslední revize období, je-li potvrzená.
        $drawn = [];
        $manual = [];
        // Výnosy 648 platných revizí a storna zúčtování z dřívějšího roku (kontrola shody zařazení oběma směry).
        $fundRevenues = [];
        $reversalRows = [];
        $effectiveRevisions = [];
        $currentRows = [];
        $effective = $this->effectiveRevisions($supplierId);
        $currentPeriod = null;
        foreach ($this->assessments->confirmedHistory($supplierId, true) as $revision) {
            if ($currentId !== null && (int) $revision['id'] === $currentId) $currentPeriod = (int) $revision['period_id'];
            if ($revision['status'] !== 'confirmed' || ($currentId !== null && (int) $revision['id'] === $currentId)) continue;
            $period = (int) $revision['period_id'];
            $isEffective = ($effective[$period] ?? null) === (int) $revision['id'];
            $drawn[$period] = [];
            if ($isEffective) $effectiveRevisions[$period] = $revision;
            foreach ($this->rowsOf($revision) as $row) {
                // Jen zařazení a účelové určení: výnosy 648 všech let se drží do konce kontroly.
                if ($isEffective && $row['fund_revenue']) $fundRevenues[$row['line']] = ['classification' => $row['classification'], 'asset' => $row['asset'],
                    'period' => $period, 'legacy' => !$row['fund_release_known']];
                if ($isEffective && ($row['reversed_line'] ?? null) !== null) $reversalRows[] = ['reversed_line' => $row['reversed_line'],
                    'classification' => $row['classification'], 'period' => $period];
                if ($row['release']) {
                    // Úbytky s odkazem na přijetí dodá po cyklu NonprofitFundDecreases (bez stornovaných úbytků).
                    // Ruční zúčtování (řádek fondu) se připočte až po vyřazení stornovaných zápisů.
                    if ($isEffective && !$row['returned'] && ($row['fund_line'] ?? null) !== null) $manual[] = $row + ['period' => $period];
                    elseif ($isEffective && !$row['returned']) $drawn[$period][$row['origin']] = ($drawn[$period][$row['origin']] ?? 0) + $row['amount'];
                    $releases[] = $row + ['period' => $period, 'current' => false, 'effective' => $isEffective];
                    if ($row['title'] !== 'gift') continue;
                    if (isset($ownElections[$row['own']]) && $ownElections[$row['own']] !== $row['claim_exemption']) self::locked();
                    $ownElections[$row['own']] = $row['claim_exemption'];
                    continue;
                }
                // Rozhodnutí přijetí nese řádek přijetí sám; jeho storno (stejný původ) ho nepřepisuje.
                if ($row['receipt'] && $row['line'] === $row['origin']) $receipts[$row['origin']] = $row + ['current' => false];
                if ($row['title'] !== 'gift') continue;
                if (isset($elections[$row['origin']]) && $elections[$row['origin']] !== $row['claim_exemption']) self::locked();
                $elections[$row['origin']] = $row['claim_exemption'];
            }
        }
        $gifts = [];
        $others = [];
        $currentDrawn = [];
        $currentReturns = [];
        $conflicts = [];
        foreach ($current as $row) {
            if (($row['fund_revenue'] ?? false) || ($row['reversed_line'] ?? null) !== null) $currentRows[] = $row;
            $origin = $row['origin'];
            if (($row['release'] ?? false) === true) {
                if (!($row['returned'] ?? false) && ($row['fund_line'] ?? null) !== null) $manual[] = $row + ['period' => null];
                else $currentDrawn[$origin] = ($currentDrawn[$origin] ?? 0) + (int) ($row['amount'] ?? 0);
                if ($row['returned'] ?? false) $currentReturns[] = $row;
                $releases[] = $row + ['current' => true];
                $own = $row['own'] ?? $origin;
                if (isset($ownElections[$own]) && ($row['title'] !== 'gift' || $row['claim_exemption'] !== $ownElections[$own])) self::locked();
                continue;
            }
            if (($row['receipt'] ?? false) === true && ($row['line'] ?? $origin) === $origin) $receipts[$origin] = $row + ['current' => true];
            if (isset($elections[$origin]) && ($row['title'] !== 'gift' || $row['claim_exemption'] !== $elections[$origin])) $conflicts[$origin] = true;
            if ($row['title'] !== 'gift') {
                $others[$origin] = true;
                continue;
            }
            if (isset($gifts[$origin]) && $gifts[$origin] !== $row['claim_exemption']) self::inconsistent();
            $gifts[$origin] = $row['claim_exemption'];
        }
        if ($conflicts !== []) {
            // Volba je nevratná; u daru, jehož rozhodnutí už převzala potvrzená zúčtování, se vypíšou jejich období.
            $periods = [];
            foreach ($releases as $release) if (!$release['current'] && isset($conflicts[$release['origin']])) $periods[$release['period']] = true;
            if ($periods === []) self::locked();
            $this->lockedByReleases($supplierId, array_keys($periods), 'election');
        }
        if (array_intersect_key($gifts, $others) !== []) self::inconsistent();
        $this->assertReversalsKeepClassification($supplierId, $fundRevenues, $reversalRows, $currentRows, $effectiveRevisions);
        // Ruční zúčtování, jehož zápis je stornovaný, přijetí nečerpá (stornovací řádek je záporný): storno ruší zúčtování
        // celé, bez ohledu na rok, navázání stornovacího řádku a posouzení roku zúčtování (stejně v modulu fondů).
        // Ruční protizápis (záporné zúčtování bez storna) čerpání nevrací: nenese vazbu na zúčtování, které vyrovnává,
        // a po odvolání či přenavázání toho zúčtování by zvedl strop přijetí. Řádky potvrzované revize zůstanou
        // v kontrolách odkazu na přijetí i s nulovou částkou.
        $voided = $this->decreases->voidedFundLines($supplierId, array_map(static fn (array $row): int => (int) $row['fund_line'], $manual), true);
        foreach ($manual as $row) {
            $amount = isset($voided[(int) $row['fund_line']]) ? 0 : max(0, (int) $row['amount']);
            if ($row['period'] === null) $currentDrawn[$row['origin']] = ($currentDrawn[$row['origin']] ?? 0) + $amount;
            elseif ($amount > 0) $drawn[$row['period']][$row['origin']] = ($drawn[$row['period']][$row['origin']] ?? 0) + $amount;
        }
        // Úbytek potvrzované revize, jehož storno je už zaúčtované (v pozdějším roce), přijetí nesnižuje.
        $reversed = $this->decreases->reversedLines($supplierId, array_column($currentReturns, 'line'), true);
        foreach ($currentReturns as $row) {
            if (isset($reversed[(int) $row['line']])) $currentDrawn[$row['origin']] -= (int) $row['amount'];
        }
        // Úbytky fondu ostatních období (vrácení daru a jiná použití) snižují strop přijetí stejně jako v modulu fondů.
        $returned = $this->decreases->returned($supplierId, [...array_keys($currentDrawn),
            ...array_keys(array_filter($receipts, static fn (array $receipt): bool => $receipt['current']))], $currentPeriod, true);
        if ($returned !== []) $drawn[self::RETURNS] = $returned;
        $this->assertReleases($supplierId, $releases, $receipts);
        $this->assertReceiptsCover($supplierId, $receipts, $drawn, $currentPeriod, $releases, $currentDrawn);
        if ($currentDrawn === []) return;
        unset($drawn[$currentPeriod]);
        foreach ($drawn as $origins) {
            foreach (array_intersect_key($origins, $currentDrawn) as $origin => $amount) $currentDrawn[$origin] += $amount;
        }
        $this->assertReceipts($supplierId, $releases, $receipts, $currentDrawn);
    }

    /**
     * Zúčtování daru z fondu přebírá rozhodnutí přijetí: titul, volbu osvobození, účelové určení na hmotný
     * majetek i výsledek ročního testu činnosti. Čerpání jiným titulem než dar (příděl ze zisku, zdroj, který
     * není příjmem) nesmí čerpat přijatý dar. Změnu rozhodnutí přijetí, které už převzalo potvrzené čerpání
     * pozdějšího období, odmítne se seznamem těchto období.
     *
     * @param list<array<string,mixed>> $releases
     * @param array<int,array<string,mixed>> $receipts řádek přijetí => jeho řádek posouzení
     */
    private function assertReleases(int $supplierId, array $releases, array $receipts): void
    {
        $lockedPeriods = [];
        foreach ($releases as $release) {
            $receipt = $receipts[$release['origin']] ?? null;
            if ($receipt === null || ($release['returned'] ?? false)) continue;
            $gift = $receipt['title'] === 'gift';
            $same = $gift === ($release['title'] === 'gift') && (!$gift || ($release['claim_exemption'] === $receipt['claim_exemption']
                && ($release['asset'] === null || $receipt['asset'] === null || $release['asset'] === $receipt['asset'])
                && ($release['settled'] === null || $receipt['settled'] === null || $release['settled'] === $receipt['settled'])));
            if ($same) continue;
            if ($release['current'] && $receipt['current']) self::inconsistent();
            if ($release['current']) self::locked();
            $lockedPeriods[$release['period']] = true;
        }
        if ($lockedPeriods !== []) $this->lockedByReleases($supplierId, array_keys($lockedPeriods), 'revisable');
    }

    /**
     * Přijetí na fond v potvrzované revizi: potvrzená zúčtování ostatních období z něj nesmí přesáhnout dnešní
     * částku přijetí (stornované přijetí má nulu). Nové posouzení roku přijetí po stornu přijetí, které už čerpají
     * jiná období, se odmítne se seznamem těchto období: nejdřív se musí přehodnotit jejich zúčtování.
     *
     * @param array<int,array<string,mixed>> $receipts řádek přijetí => jeho řádek posouzení
     * @param array<int,array<int,int>> $drawn období => řádek přijetí => čerpání poslední potvrzené revize
     * @param list<array<string,mixed>> $releases
     * @param array<int,int> $currentDrawn řádek přijetí => čerpání potvrzované revize
     */
    private function assertReceiptsCover(int $supplierId, array $receipts, array $drawn, ?int $currentPeriod, array $releases, array $currentDrawn): void
    {
        $own = array_filter($receipts, static fn (array $receipt): bool => $receipt['current']);
        if ($own === []) return;
        $other = [];
        foreach ($drawn as $period => $origins) {
            if ($period === $currentPeriod) continue;
            foreach (array_intersect_key($origins, $own) as $origin => $amount) $other[$origin] = ($other[$origin] ?? 0) + $amount;
        }
        if ($other === []) return;
        $lines = $this->fundLines($supplierId, array_keys($other));
        $periods = [];
        foreach ($other as $origin => $amount) {
            if ($amount + ($currentDrawn[$origin] ?? 0) <= self::available($lines[$origin] ?? null)) continue;
            foreach ($releases as $release) {
                if (!$release['current'] && ($release['effective'] ?? false) && $release['origin'] === $origin
                    && $release['period'] !== $currentPeriod) $periods[$release['period']] = true;
            }
        }
        if ($periods !== []) $this->lockedByReleases($supplierId, array_keys($periods), 'cover');
    }

    /** @return array<int,int> období => id poslední revize, je-li potvrzená (odvolaná období chybí) */
    private function effectiveRevisions(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT period_id, id FROM (SELECT period_id, id, status,
                ROW_NUMBER() OVER (PARTITION BY period_id ORDER BY revision_no DESC) AS position
            FROM nonprofit_tax_assessments WHERE supplier_id=?) ranked WHERE position=1 AND status='confirmed'");
        $stmt->execute([$supplierId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $out[(int) $row['period_id']] = (int) $row['id'];
        return $out;
    }

    /**
     * Odvolání revize: rozhodnutí o přijetí na fond, které převzalo potvrzené zúčtování jiného období, nesmí zmizet
     * (zúčtování by zůstalo vyloučené na ř. 140 bez přičtení na ř. 30). Odvolání se odmítne se seznamem období.
     *
     * @param array<string,mixed> $revision odvolávaná revize
     * @throws NonprofitTaxAssessmentException nonprofit_tax_gift_election_locked
     */
    public function assertWithdrawable(int $supplierId, array $revision): void
    {
        $receipts = [];
        foreach ($this->rowsOf($revision) as $row) {
            if ($row['receipt'] && $row['line'] === $row['origin']) $receipts[$row['origin']] = true;
        }
        if ($receipts === []) return;
        $own = (int) $revision['period_id'];
        $periods = [];
        foreach ($this->assessments->latestOfConfirmedPeriods($supplierId, true) as $latest) {
            if ($latest['status'] !== 'confirmed' || (int) $latest['period_id'] === $own) continue;
            foreach ($this->rowsOf($latest) as $row) {
                if ($row['release'] && isset($receipts[$row['origin']])) $periods[(int) $latest['period_id']] = true;
            }
        }
        if ($periods !== []) $this->lockedByReleases($supplierId, array_keys($periods), 'withdraw');
    }

    /**
     * @param list<int> $periods období potvrzených zúčtování, která převzala rozhodnutí přijetí
     * @param string $reason `election` volba osvobození a titul (nevratné), `revisable` účelové určení a výsledek
     *        testu (lze po přehodnocení zúčtování), `cover` storno nebo snížení přijetí, `withdraw` odvolání posouzení přijetí
     */
    private function lockedByReleases(int $supplierId, array $periods, string $reason): never
    {
        $marks = implode(',', array_fill(0, count($periods), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT starts_on, ends_on FROM accounting_periods WHERE supplier_id=? AND id IN ({$marks}) ORDER BY starts_on");
        $stmt->execute([$supplierId, ...$periods]);
        $labels = implode(', ', array_map(static fn (array $bounds): string => $bounds['starts_on'] . ' – ' . $bounds['ends_on'], $stmt->fetchAll(PDO::FETCH_ASSOC)));
        throw new NonprofitTaxAssessmentException('nonprofit_tax_gift_election_locked', match ($reason) {
            'revisable' => 'Rozhodnutí o daru přijatém na fond převzalo potvrzené zúčtování v obdobích ' . $labels
                . '. Nejdřív je nutné doloženě přehodnotit posouzení těchto období.',
            'cover' => 'Přijetí na fond je stornované nebo nižší, než kolik z něj čerpá potvrzené zúčtování v obdobích ' . $labels
                . '. Nejdřív je nutné doloženě přehodnotit posouzení těchto období.',
            'withdraw' => 'Rozhodnutí o daru přijatém na fond převzalo potvrzené zúčtování v obdobích ' . $labels
                . '. Posouzení období přijetí nelze odvolat, dokud se posouzení těchto období nepřehodnotí.',
            'reversal' => 'Zúčtování daru z fondu je stornované v obdobích ' . $labels . ' a storno tam převzalo jeho dosavadní zařazení.'
                . ' Jiné zařazení zúčtování vyžaduje nejdřív doloženě přehodnotit posouzení těchto období.',
            default => 'Potvrzenou volbu osvobození a právní titul daru nelze zpětně změnit; převzalo je i potvrzené zúčtování z fondu v obdobích '
                . $labels . '.',
        }, 409);
    }

    /**
     * Zúčtování z fondu musí odkazovat na skutečné přijetí na fond (kredit účtu fondů). Dar bez potvrzeného
     * posouzení přijetí (např. z doby před nasazením J6 nebo z počátečního stavu fondu) vyžaduje u každého
     * čerpání doložení, jak se s darem v roce přijetí naložilo (`treatment_evidence`).
     * Čerpání všech období z jednoho přijetí nesmí přesáhnout jeho částku; stornované přijetí čerpat nelze.
     *
     * @param list<array<string,mixed>> $releases
     * @param array<int,array<string,mixed>> $receipts řádek přijetí => jeho řádek posouzení
     * @param array<int,int> $drawn řádek přijetí => čerpání všech období v haléřích
     */
    private function assertReceipts(int $supplierId, array $releases, array $receipts, array $drawn): void
    {
        $sources = array_filter(array_map(static fn (array $release): ?int => $release['current'] ? ($release['source_line'] ?? null) : null, $releases));
        $lines = $this->fundLines($supplierId, array_values(array_unique([...array_keys($drawn), ...$sources])));
        $roles = AccountRoleResolver::fromConnection($this->db);
        foreach ($drawn as $line => $amount) {
            $receipt = $lines[$line] ?? null;
            if ($receipt === null || $receipt['side'] !== 'credit'
                || !str_starts_with($receipt['account_code'], $roles->forDate($supplierId, $receipt['entry_date'])->account('result.funds'))) {
                NonprofitTaxRules::invalid('Odkaz na přijetí daru musí být kreditní řádek fondu.');
            }
            $available = self::available($receipt);
            if ($amount > $available) {
                NonprofitTaxRules::invalid($available === 0 ? 'Stornované přijetí na fond nelze čerpat.'
                    : 'Zúčtování a vrácení daru z fondu přesahují částku přijetí, na které odkazují.');
            }
        }
        $fundLines = [];
        foreach ($releases as $release) {
            if (!$release['current']) continue;
            $source = $release['source_line'] ?? null;
            // Zdroj modulu fondů evidovaný na převedeném počátečním stavu: čerpání odkazuje na původní přijetí
            // téže analytiky fondu (strop, volba i příděl ze zisku se posuzují u něj).
            if ($source !== null && $source !== $release['origin']) {
                if (!(bool) ($lines[$source]['carried'] ?? false)) NonprofitTaxRules::invalid('Čerpání fondu musí odkazovat na přijetí, ze kterého modul fondů čerpá.');
                if (($lines[$release['origin']]['account_code'] ?? null) !== $lines[$source]['account_code']) {
                    NonprofitTaxRules::invalid('Zúčtování fondu musí čerpat ze stejného analytického účtu fondu, na jehož řádek odkazuje.');
                }
                // Převedený zůstatek pochází z přijetí před otevřením; pozdější přijetí téže analytiky jeho původem není.
                if (($lines[$release['origin']]['entry_date'] ?? '') >= $lines[$source]['entry_date']) {
                    NonprofitTaxRules::invalid('Zdroj modulu fondů je evidovaný na počátečním stavu fondu. Odkažte na přijetí téže analytiky zaúčtované před tímto počátečním stavem.');
                }
            }
            $origin = $lines[$release['origin']] ?? null;
            if (($release['fund_line'] ?? null) !== null && $release['date'] !== null && ($origin['entry_date'] ?? '') > $release['date']) {
                NonprofitTaxRules::invalid($release['returned']
                    ? 'Úbytek fondu může odkazovat jen na přijetí daru zaúčtované nejpozději v den úbytku.'
                    : 'Zúčtování fondu může odkazovat jen na přijetí zaúčtované nejpozději v den zúčtování.');
            }
            if ($release['returned'] ?? false) {
                // Úbytek fondu snižuje strop jen přijatého daru, který mu předchází (ne příděl ze zisku ani částku, která není příjmem).
                if ((bool) ($origin['from_profit'] ?? false) || ($receipts[$release['origin']]['title'] ?? 'gift') !== 'gift') {
                    NonprofitTaxRules::invalid('Úbytek fondu může odkazovat jen na přijetí daru na fond, ne na příděl ze zisku nebo částku, která není příjmem.');
                }
            }
            // Počáteční stav fondu, kterému předchází pohyb téhož účtu, jen převádí zůstatek z dřívějších období: čerpalo
            // by se dvakrát (z přijetí i z jeho převodu) a původ zůstatku (dar, příděl ze zisku) je dohledatelný.
            if ((bool) ($lines[$release['origin']]['carried'] ?? false)) {
                NonprofitTaxRules::invalid($source !== null
                    ? 'Zdroj modulu fondů je evidovaný na počátečním stavu fondu, který jen převádí zůstatek z dřívějšího období. V rozhodnutí čerpání odkažte na původní řádek přijetí na fond téže analytiky (u fondu ze zisku na jeho příděl).'
                    : 'Počáteční stav fondu jen převádí zůstatek z dřívějšího období. Odkažte na řádek přijetí na fond, ze kterého se čerpá (u fondu ze zisku na jeho příděl).');
            }
            if ($release['title'] === 'gift') {
                // Fond vytvořený přídělem ze zisku (vyhl. 504 § 9 odst. 2) není bezúplatný příjem: zúčtování z něj nemůže být darem.
                if ((bool) ($lines[$release['origin']]['from_profit'] ?? false)) {
                    NonprofitTaxRules::invalid('Řádek fondu vznikl přídělem ze zisku, jeho zúčtování nelze posoudit jako dar.');
                }
                if (!isset($receipts[$release['origin']]) && !$release['documented']) {
                    NonprofitTaxRules::invalid('Přijetí daru nemá potvrzené posouzení svého období. Potvrďte nejdřív posouzení období přijetí, nebo doložte, jak se s darem v roce přijetí naložilo.');
                }
            }
            if (($release['fund_line'] ?? null) !== null) $fundLines[$release['fund_line']] = $release['origin'];
        }
        $this->assertSameFundAccount($supplierId, $fundLines, $lines);
    }

    /** Částka přijetí, kterou lze čerpat: stornované přijetí (celý zápis i dvojice) nulu. */
    private static function available(?array $line): int
    {
        return $line === null || (bool) $line['reversed'] ? 0 : max(0, (int) bcmul((string) $line['signed_amount'], '100', 0));
    }

    /**
     * Řádky deníku, na které odkazují zúčtování z fondu, se stavem storna, původem v přídělu ze zisku a příznakem
     * počátečního stavu, kterému předchází pohyb téhož účtu (`carried`).
     *
     * @param list<int> $ids
     * @return array<int|string,array<string,mixed>>
     */
    private function fundLines(int $supplierId, array $ids): array
    {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT l.id, e.entry_date, a.account_code, l.side, l.signed_amount,
                (e.reversed_by IS NOT NULL OR pr.entry_id IS NOT NULL
                    OR EXISTS (SELECT 1 FROM journal_entries original WHERE original.supplier_id=e.supplier_id AND original.reversed_by=e.id)
                    OR EXISTS (SELECT 1 FROM journal_pair_reversals rp WHERE rp.supplier_id=l.supplier_id
                        AND rp.reversal_entry_id=l.entry_id AND rp.reversal_pair_no=l.pair_no)) AS reversed,
                e.source_type IN ('profit_distribution','closing') OR EXISTS (SELECT 1 FROM journal_entry_lines d
                    JOIN chart_of_accounts da ON da.supplier_id=d.supplier_id AND da.id=d.account_id
                    WHERE d.supplier_id=l.supplier_id AND d.entry_id=l.entry_id AND d.side='debit'
                      AND (l.pair_no IS NULL OR d.pair_no=l.pair_no) AND da.account_code LIKE '93%') AS from_profit,
                (" . NonprofitFundOpening::carriedSql('l', 'e') . ") AS carried
            FROM journal_entry_lines l
            JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
            LEFT JOIN journal_pair_reversals pr ON pr.supplier_id=l.supplier_id AND pr.entry_id=l.entry_id AND pr.pair_no=l.pair_no
            JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            WHERE l.supplier_id=? AND l.id IN ({$marks}) AND e.posted_at IS NOT NULL ORDER BY l.id");
        $stmt->execute([$supplierId, ...$ids]);
        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
    }

    /**
     * Ruční zúčtování čerpá z analytického účtu fondu, na který odkazuje: fond ze zisku (jiná analytika) si nesmí
     * vypůjčit rozhodnutí o daru. Porovnává se se řádky fondu na straně čerpání v téže dvojici, u zápisu bez dvojic
     * v celém zápisu (složený zápis smí čerpat z více fondů).
     *
     * @param array<int,int> $fundLines řádek fondu ručního zúčtování => odkazovaný řádek
     * @param array<int|string,array<string,mixed>> $lines odkazované řádky podle id
     */
    private function assertSameFundAccount(int $supplierId, array $fundLines, array $lines): void
    {
        if ($fundLines === []) return;
        $marks = implode(',', array_fill(0, count($fundLines), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT f.id, a.account_code FROM journal_entry_lines f
            JOIN journal_entry_lines o ON o.supplier_id=f.supplier_id AND o.entry_id=f.entry_id AND o.side=f.side
              AND (f.pair_no IS NULL OR o.pair_no=f.pair_no)
            JOIN chart_of_accounts a ON a.supplier_id=o.supplier_id AND a.id=o.account_id AND a.account_code LIKE '9%'
            WHERE f.supplier_id=? AND f.id IN ({$marks}) ORDER BY f.id");
        $stmt->execute([$supplierId, ...array_keys($fundLines)]);
        $codes = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $codes[(int) $row['id']][$row['account_code']] = true;
        foreach ($fundLines as $fundLine => $receipt) {
            if (!isset($codes[$fundLine][$lines[$receipt]['account_code'] ?? ''])) {
                NonprofitTaxRules::invalid('Zúčtování fondu musí čerpat ze stejného analytického účtu fondu, na jehož řádek odkazuje.');
            }
        }
    }

    /**
     * Řádky uložené revize (původní i stránkované) v jednotném tvaru.
     *
     * @param array<string,mixed> $revision
     * @return \Generator<array{origin:int, title:string, claim_exemption:mixed}>
     */
    public function rowsOf(array $revision): \Generator
    {
        // Stránkovaná revize nemá řádky v JSON; přečte je stejná projekce jako financování.
        foreach ($this->funding->resultPages($revision) as $rows) {
            foreach ($rows as $row) {
                // Řádek bez původu (starší revize, ne dar) se s žádným darem nepáruje.
                $receipt = $row['decision']['facts']['receipt'] ?? null;
                $receiptLine = is_array($receipt) && is_int($receipt['line_id'] ?? null) ? $receipt['line_id'] : null;
                // Čerpání modulu fondů zná svůj řádek přijetí i pod jiným titulem než dar: s darem ho pak nelze obejít.
                $release = $row['fund_release'] ?? null;
                if ($receiptLine === null && is_array($release) && ($release['mode'] ?? null) === 'capital') $receiptLine = (int) $release['receipt_line_id'];
                $origin = $receiptLine ?? (int) ($row['origin']['line_id'] ?? 0);
                if ($origin === 0) continue;
                $isReceipt = ($row['kind'] ?? null) === 'receipt';
                // Úbytek fondu s odkazem na přijetí (vrácení daru, dar poskytnutý z fondu, jiné použití) snižuje, co lze
                // z přijetí čerpat: počítá se do stropu přijetí jako čerpání, titul ani volbu daru ale nepřebírá.
                $returned = ($row['kind'] ?? null) === 'fund_decrease' && $receiptLine !== null;
                $title = (string) ($row['decision']['title'] ?? '');
                $claim = $row['decision']['facts']['claim_exemption'] ?? null;
                $taxedGift = $title === 'gift' && $claim === false;
                $asset = $row['decision']['facts']['asset_purpose'] ?? null;
                // Účelové určení na hmotný majetek: u přijetí podle konečného zacházení (i ruční metody), u čerpání z fakt.
                $asset = $isReceipt ? ($taxedGift ? ($row['classification']['method'] ?? null) === 'deferred' : null)
                    : ($receiptLine !== null && is_bool($asset) ? $asset : null);
                // Neosvobozený dar mimo majetek: přičtený v roce přijetí, nebo mimo předmět podle ročního testu činnosti (§ 18a).
                $settled = !$taxedGift || $asset !== false ? null
                    : ($isReceipt ? (($row['classification']['regime'] ?? null) === 'out_of_scope' ? 'out_of_scope' : 'subject')
                        : (is_string($receipt['regime'] ?? null) ? $receipt['regime'] : 'subject'));
                yield [
                    'origin' => $origin,
                    'own' => (int) ($row['origin']['line_id'] ?? 0),
                    'line' => (int) ($row['line_id'] ?? 0),
                    'fund_line' => is_array($release) && ($release['mode'] ?? null) === 'manual' ? (int) $release['fund_line_id']
                        : ($returned ? (int) ($row['line_id'] ?? 0) : null),
                    // Storno zúčtování z dřívějšího roku: řádek výnosu stornovaného zúčtování; výnos 648 (možné zúčtování) a zařazení.
                    'reversed_line' => is_array($release) && is_int($release['reversed_line_id'] ?? null) ? $release['reversed_line_id'] : null,
                    'fund_revenue' => ($row['kind'] ?? null) === 'revenue'
                        && str_starts_with((string) ($row['account_code'] ?? ''), NonprofitTaxSnapshotBatchReader::FUND_RELEASE_ACCOUNT),
                    // Výnos 648 posouzený podle pravidel bez fondu (revize před nimi) vazbu na fond nenese.
                    'fund_release_known' => is_array($release),
                    'classification' => [(string) ($row['classification']['regime'] ?? ''), (string) ($row['classification']['method'] ?? ''),
                        (string) ($row['classification']['legal_basis'] ?? '')],
                    'returned' => $returned,
                    'date' => is_string($row['date'] ?? null) ? $row['date'] : null,
                    // Řádek zdroje modulu fondů (u zdroje na převedeném počátečním stavu se liší od odkazovaného přijetí).
                    'source_line' => is_array($release) && ($release['mode'] ?? null) === 'capital' ? (int) $release['receipt_line_id'] : null,
                    'title' => $title,
                    'claim_exemption' => $claim,
                    'receipt' => $isReceipt,
                    'release' => $receiptLine !== null,
                    'asset' => $asset,
                    'settled' => $settled,
                    'documented' => is_array($receipt) && is_string($receipt['treatment_evidence'] ?? null)
                        && trim($receipt['treatment_evidence']) !== '',
                    'amount' => (int) ($row['amount_cents'] ?? 0),
                ];
            }
        }
    }

    /**
     * Storno zúčtování z dřívějšího roku převezme konečné zařazení stornovaného zúčtování z platné revize jeho roku
     * (režim a metodu, u ročního testu činnosti jeho výsledek), oběma směry: storno potvrzované revize proti platné revizi
     * roku zúčtování i zúčtování potvrzované revize proti potvrzeným stornům. Jen tak ho most vyrovná na tomtéž řádku a základ
     * pozdějšího roku nesníží (NonprofitTaxRules::releasedGift). Storno výnosu z ročního testu činnosti roku zúčtování
     * (`fund_prior_period_reversal`) zůstává ve výsledku hospodaření: patří jen ke zúčtování, které test zdanil; mimo
     * předmět daně musí storno převzít. Zúčtování bez platné revize se ověří až s jejím potvrzením.
     *
     * @param array<int,array<string,mixed>> $fundRevenues výnosy 648 platných revizí ostatních období podle řádku
     * @param list<array<string,mixed>> $reversalRows storna zúčtování z platných revizí ostatních období
     * @param list<array<string,mixed>> $currentRows výnosy 648 a storna potvrzované revize
     * @param array<int,array<string,mixed>> $effectiveRevisions platná revize ostatních období podle období
     */
    private function assertReversalsKeepClassification(int $supplierId, array $fundRevenues, array $reversalRows, array $currentRows, array $effectiveRevisions): void
    {
        // Revizi podle pravidel bez fondu v uzamčeném roce už přehodnotit nejde (rok prověří upozornění fund_rules_outdated,
        // případně dodatečné přiznání). Proti ní projde storno, které základ pozdějšího roku nesnižuje (vyrovná ř. 109,
        // 101, 140); storno, které ho sníží (subject/return), vyžaduje zdaněné zúčtování i tam.
        $originalOf = static fn (array $row): ?array => ($row['reversed_line'] ?? null) !== null ? ($fundRevenues[$row['reversed_line']] ?? null) : null;
        $legacyPeriods = [];
        foreach ($currentRows as $row) {
            $original = $originalOf($row);
            if ($original !== null && $original['legacy']) $legacyPeriods[$original['period']] = true;
        }
        // Uzamčené období, jehož platná revize vznikla podle pravidel bez fondu (verze pravidel zdroje se čte jen tady).
        $lockedLegacy = [];
        foreach ($legacyPeriods === [] ? [] : $this->lockedPeriods($supplierId, array_keys($legacyPeriods)) as $period => $_) {
            $revision = $effectiveRevisions[$period] ?? null;
            if ($revision !== null && J6SourceRules::forRevision($revision, $this->manifests, true) === J6SourceRules::BASE) $lockedLegacy[$period] = true;
        }
        $currentRevenues = [];
        foreach ($currentRows as $row) {
            $original = $originalOf($row);
            $neutral = in_array(array_slice($row['classification'], 0, 2), self::OFFSETTING, true);
            if ($original !== null && !($original['legacy'] && isset($lockedLegacy[$original['period']]) && $neutral)
                && !self::keepsClassification($row['classification'], $original)) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_facts_incomplete', 'Storno zúčtování daru z fondu z dřívějšího roku musí'
                    . ' převzít zařazení stornovaného zúčtování z posouzení jeho roku (osvobození, účelové určení, příslušnost k činnosti'
                    . ' a u daru na majetek výsledek ročního testu činnosti v roce zúčtování).', 422);
            }
            if ($row['fund_revenue'] ?? false) $currentRevenues[$row['line']] = ['classification' => $row['classification'], 'asset' => $row['asset']];
        }
        $periods = [];
        foreach ($reversalRows as $row) {
            $original = $currentRevenues[$row['reversed_line']] ?? null;
            if ($original !== null && !self::keepsClassification($row['classification'], $original)) $periods[$row['period']] = true;
        }
        if ($periods !== []) $this->lockedByReleases($supplierId, array_keys($periods), 'reversal');
    }

    /**
     * @param list<int> $periods
     * @return array<int,true> uzamčená období (ne otevřená ani v uzávěrce)
     */
    private function lockedPeriods(int $supplierId, array $periods): array
    {
        $marks = implode(',', array_fill(0, count($periods), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT id FROM accounting_periods WHERE supplier_id=? AND id IN ({$marks}) AND status NOT IN ('open','closing')");
        $stmt->execute([$supplierId, ...$periods]);
        return array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /**
     * @param array{0:string,1:string,2:string} $reversal zařazení storna
     * @param array{classification:array{0:string,1:string,2:string}, asset:?bool} $original stornované zúčtování
     */
    private static function keepsClassification(array $reversal, array $original): bool
    {
        [$regime, $method, $basis] = $reversal;
        [$originalRegime, $originalMethod] = $original['classification'];
        // Storno výnosu z ročního testu, které zůstává ve výsledku hospodaření, patří jen ke zúčtování, které test zdanil
        // (subject/return má jen dar na majetek); vyšel-li test mimo předmět daně, musí ho storno převzít (ř. 101).
        return $basis === 'fund_prior_period_reversal'
            ? [$originalRegime, $originalMethod] === ['subject', 'return']
            : $regime === $originalRegime && $method === $originalMethod;
    }

    private static function locked(): never
    {
        throw new NonprofitTaxAssessmentException('nonprofit_tax_gift_election_locked', 'Potvrzenou volbu osvobození daru nelze zpětně změnit.', 409);
    }

    private static function inconsistent(): never
    {
        NonprofitTaxRules::invalid('Části téhož daru musí mít shodnou volbu osvobození a právní titul.');
    }
}
