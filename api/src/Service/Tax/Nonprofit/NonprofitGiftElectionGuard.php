<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6InBatch;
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
 *
 * Nezměnitelné je podle § 19b odst. 3 ZDP rozhodnutí veřejně prospěšného poplatníka (VPP).
 * Revize s postavením, které osvobození nepřipouští (non_vpp, SVJ), volbu nenese, pokud to
 * postavení doložil právní profil, pod kterým se revize počítala: u potvrzované revize platný
 * profil období, u uložené legacy revize profil v jejím snímku. Prohlášení v posouzení bez
 * profilu zamyká jako VPP a pozdější změna profilu ho zpětně nedoloží ani neodvolá.
 *
 * Doložená revize non_vpp/SVJ nepodléhá rozhodnutí VPP z téhož období (oprava postavení
 * v tomtéž roce) a neruší ho: při návratu k VPP platí dál. Dar přenesený společnou alokací
 * do jiného období (dřívějšího i pozdějšího) váží revize toho období, které volbu nesou;
 * období se pomine, jen když jeho platná (poslední potvrzená) revize volbu nenese. Revize bez
 * uloženého postavení a ruční metoda (`documented`) zamykají jako VPP. Postavení se čte ze
 * souhrnu výsledku revize (`J6FundingProjection::profile`), který zapsal kalkulátor.
 * U daru přijatého na fond rozhoduje postavení období přijetí; postavení období čerpání se
 * nezkoumá (`NonprofitTaxRules::releasedGift`). Opraví-li se postavení roku přijetí, platná
 * zúčtování jiných období, která převzala původní rozhodnutí, se musí nejdřív odvolat.
 *
 * Uložená stránkovaná revize profil, pod kterým vznikla, nenese, takže její doložení nejde
 * zjistit. Volbu nese jako VPP, ale jen u darů, které žádná jiná revize nezavazuje, a rozpor
 * nevyvolá: nedoložená by při potvrzení musela dodržet všechny tehdy závazné volby, doložená
 * volbu nenese. Tak nejistá revize sama nevytvoří slepou uličku VPP → non_vpp → VPP; dřívější doložené
 * prohlášení čerpání téhož přijetí ji přebije (viz `assert`). Rozpor dvou doložených
 * období (jedno dar ve společné alokaci osvobodilo, druhé ne) návrat k VPP nesplní žádnou volbou: období
 * pak zůstane s postavením, které osvobození nepřipouští, nebo se upraví společná alokace.
 *
 * Změna volby mění i režim zdroje financování, a tím vyloučení nákladů hrazených z daru
 * (§ 25 odst. 1 písm. i) ZDP; `J6FundingResolver` počítá podle režimu zdroje v revizi).
 * Pozdější období, která dar čerpala, tu znovu neověřujeme: znovupotvrzení období se
 * zdrojem, na který navazuje potvrzené čerpání, odmítne `J6FundingDependencyGuard`.
 */
final readonly class NonprofitGiftElectionGuard
{
    public function __construct(
        private NonprofitTaxAssessmentRepository $assessments,
        private J6FundingProjection $funding,
        private Connection $db,
        private NonprofitFundDecreases $decreases,
        private NonprofitTaxSnapshotManifestRepository $manifests,
        private NonprofitLegalProfileService $legalProfiles,
        // Mezipaměť z kontejneru (bez výchozí hodnoty: kontejner ji jinak nevloží a test by psal do skutečného úložiště).
        private J6HistoryProjectionCache $historyCache,
        private GiftElectionReadMemo $memo = new GiftElectionReadMemo(),
    ) {}

    /** Zařazení výnosu, které most DPPO vyloučí z výsledku (ř. 109, 110, 101, 100, 120, 140): storno s ním základ nesnižuje. */
    private const OFFSETTING = [['exempt', 'none'], ['out_of_scope', 'none'], ['subject', 'already_taxed'], ['subject', 'final_withholding']];

    /** Klíč čerpání, pod kterým jsou platné úbytky fondu ostatních období ({@see NonprofitFundDecreases}); období mají id > 0. */
    private const int RETURNS = 0;

    /**
     * @param iterable<array{origin:int, title:string, claim_exemption:mixed}> $current řádky
     *        potvrzované revize
     * @param int $periodId období potvrzované revize
     * @param ?string $profile postavení potvrzované revize ze souhrnu výsledku kalkulátoru
     * @param ?int $currentId id potvrzované revize, pokud už je uložená v historii
     *
     * @throws NonprofitTaxAssessmentException nonprofit_tax_gift_election_locked
     */
    public function assert(int $supplierId, int $periodId, iterable $current, ?string $profile, ?int $currentId = null): void
    {
        $this->check($this->historyState($supplierId, $periodId, $profile, $currentId), $supplierId, $periodId, $current);
    }

    /**
     * Kontroly {@see assert()} nad předem načteným stavem historie: potvrzení (stav se zámkem) i nabídka řádků přijetí
     * ({@see receiptCandidates()}, stav bez zámku, jeden pro všechny posuzované řádky). Stav se předává hodnotou.
     *
     * @param array<string,mixed> $state {@see historyState()}
     * @param iterable<array<string,mixed>> $current řádky potvrzované revize ve tvaru {@see electionRow()}
     */
    private function check(array $state, int $supplierId, int $periodId, iterable $current): void
    {
        ['binds' => $binds, 'elections' => $elections, 'bound' => $bound, 'receipts' => $receipts, 'assessed' => $assessedReceipts,
            'releases' => $releases, 'drawn' => $drawn, 'manual' => $manual, 'fund_revenues' => $fundRevenues,
            'reversal_rows' => $reversalRows, 'effective_revisions' => $effectiveRevisions, 'current_read' => $read] = $state;
        $currentRows = [];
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
                continue;
            }
            if (isset($bound[$origin])) self::locked();
            if (($row['receipt'] ?? false) === true && ($row['line'] ?? $origin) === $origin) $receipts[$origin] = $row + ['current' => true];
            if (array_key_exists($origin, $elections) && ($row['title'] !== 'gift' || $row['claim_exemption'] !== $elections[$origin])) $conflicts[$origin] = true;
            if ($row['title'] !== 'gift') {
                $others[$origin] = true;
                continue;
            }
            if (isset($gifts[$origin]) && $gifts[$origin] !== $row['claim_exemption']) self::inconsistent();
            $gifts[$origin] = $row['claim_exemption'];
        }
        if ($conflicts !== []) {
            // Volba je nevratná; u daru, jehož rozhodnutí už převzala platná potvrzená zúčtování, se vypíšou jejich období.
            $periods = [];
            foreach ($releases as $release) {
                if ($release['current'] || !$release['effective'] || !isset($conflicts[$release['origin']])) continue;
                // Zúčtování, které už nese volbu potvrzované revize, změnu nebrání: jeho odvolání by nic nevyřešilo.
                $receipt = $receipts[$release['origin']] ?? null;
                if ($receipt !== null && $receipt['current'] && $release['title'] === $receipt['title']
                    && $release['claim_exemption'] === $receipt['claim_exemption']) continue;
                $periods[$release['period']] = true;
            }
            if ($periods === []) self::locked();
            $this->lockedByReleases($supplierId, array_keys($periods), 'election');
        }
        if (array_intersect_key($gifts, $others) !== []) self::inconsistent();
        $this->assertOwnElections($supplierId, $releases, $receipts, $assessedReceipts, $binds);
        $this->assertReversalsKeepClassification($supplierId, $fundRevenues, $reversalRows, $currentRows, $effectiveRevisions, $read);
        // Ruční zúčtování, jehož zápis je stornovaný, přijetí nečerpá (stornovací řádek je záporný): storno ruší zúčtování
        // celé, bez ohledu na rok, navázání stornovacího řádku a posouzení roku zúčtování (stejně v modulu fondů).
        // Ruční protizápis (záporné zúčtování bez storna) čerpání nevrací: nenese vazbu na zúčtování, které vyrovnává,
        // a po odvolání či přenavázání toho zúčtování by zvedl strop přijetí. Řádky potvrzované revize zůstanou
        // v kontrolách odkazu na přijetí i s nulovou částkou.
        $voided = $this->voided($supplierId, $manual, $read);
        foreach ($manual as $row) {
            $amount = isset($voided[(int) $row['fund_line']]) ? 0 : max(0, (int) $row['amount']);
            if ($row['period'] === null) $currentDrawn[$row['origin']] = ($currentDrawn[$row['origin']] ?? 0) + $amount;
            elseif ($amount > 0) $drawn[$row['period']][$row['origin']] = ($drawn[$row['period']][$row['origin']] ?? 0) + $amount;
        }
        // Úbytek potvrzované revize, jehož storno je už zaúčtované (v pozdějším roce), přijetí nesnižuje.
        $reversed = $this->memo->byId('reversed:' . (int) $read, array_map('intval', array_column($currentReturns, 'line')),
            fn (array $ids): array => $this->decreases->reversedLines($supplierId, $ids, $read));
        foreach ($currentReturns as $row) {
            if (isset($reversed[(int) $row['line']])) $currentDrawn[$row['origin']] -= (int) $row['amount'];
        }
        // Úbytky fondu ostatních období (vrácení daru a jiná použití) snižují strop přijetí stejně jako v modulu fondů.
        $returned = $this->returnedFrom($supplierId, array_values(array_unique([...array_keys($currentDrawn),
            ...array_keys(array_filter($receipts, static fn (array $receipt): bool => $receipt['current']))])), $periodId, $read);
        if ($returned !== []) $drawn[self::RETURNS] = $returned;
        $this->assertReleases($supplierId, $releases, $receipts);
        $this->assertReceiptsCover($supplierId, $receipts, $drawn, $periodId, $releases, $currentDrawn);
        if ($currentDrawn === []) return;
        unset($drawn[$periodId]);
        foreach ($drawn as $origins) {
            foreach (array_intersect_key($origins, $currentDrawn) as $origin => $amount) $currentDrawn[$origin] += $amount;
        }
        $this->assertReceipts($supplierId, $releases, $receipts, $currentDrawn);
    }

    /**
     * Stav potvrzené historie pro potvrzení období `$periodId` s postavením `$profile` (bez revize `$currentId`):
     * závazné volby darů (`elections`, rozpor v nich `bound`), rozhodnutí přijetí, čerpání a vstupy kontroly fondu.
     * Jediný výpočet pro potvrzení ({@see assert()}) i náhled obnovy konceptu ({@see lockedElections()}).
     *
     * @return array<string, mixed>
     */
    private function historyState(int $supplierId, int $periodId, ?string $profile, ?int $currentId, bool $currentRead = true,
        bool $cachedHistory = false): array
    {
        if ($cachedHistory && $currentRead) throw new \LogicException('Cached J6 history is read-only.');
        $history = array_values(array_filter($this->assessments->confirmedHistory($supplierId, $currentRead),
            static fn (array $revision): bool => $currentId === null || (int) $revision['id'] !== $currentId));
        [$binds, $historicalElectionKinds] = $this->historicalElectionKinds($supplierId, $periodId, $profile, $history, $currentRead);
        $elections = [];
        $bound = [];
        $uncertainElections = [];
        // Rozhodnutí přijetí na fond podle řádku přijetí a zúčtování z fondu (porovnají se s přijetím až na konci).
        $receipts = [];
        // Přijetí => id první potvrzené revize, která ho posoudila (mimo potvrzovanou): od ní o daru rozhoduje přijetí.
        $assessedReceipts = [];
        $releases = [];
        // Čerpání podle období: platí poslední potvrzená revize, potvrzované období nahrazuje revize právě potvrzovaná.
        // Odvolané období nečerpá: platná je jen poslední revize období, je-li potvrzená.
        $drawn = [];
        $manual = [];
        // Výnosy 648 platných revizí a storna zúčtování z dřívějšího roku (kontrola shody zařazení oběma směry).
        $fundRevenues = [];
        $reversalRows = [];
        $effectiveRevisions = [];
        $effective = $this->effectiveRevisions($supplierId);
        foreach ($history as $revision) {
            $period = (int) $revision['period_id'];
            $revisionId = (int) $revision['id'];
            $isEffective = ($effective[$period] ?? null) === $revisionId;
            $electionKind = $historicalElectionKinds[$revisionId] ?? null;
            $drawn[$period] = [];
            if ($isEffective) $effectiveRevisions[$period] = $revision;
            foreach ($cachedHistory ? $this->cachedRowsOf($revision) : $this->rowsOf($revision) as $row) {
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
                    $releases[] = $row + ['period' => $period, 'current' => false, 'effective' => $isEffective, 'revision' => (int) $revision['id']];
                    continue;
                }
                // Rozhodnutí přijetí nese řádek přijetí sám; jeho storno (stejný původ) ho nepřepisuje.
                if ($row['receipt'] && $row['line'] === $row['origin']) {
                    $receipts[$row['origin']] = $row + ['current' => false];
                    $assessedReceipts[$row['origin']] = min($assessedReceipts[$row['origin']] ?? PHP_INT_MAX, (int) $revision['id']);
                }
                if ($electionKind === null || $row['title'] !== 'gift' || $row['claim_exemption'] === null) continue;
                $origin = $row['origin'];
                if ($electionKind === 'uncertain') {
                    $uncertainElections[$origin] ??= $row['claim_exemption'];
                    continue;
                }
                if (array_key_exists($origin, $elections) && $elections[$origin] !== $row['claim_exemption']) $bound[$origin] = true;
                $elections[$origin] = $row['claim_exemption'];
            }
        }
        $uncertain = array_diff_key($uncertainElections, $elections);
        $elections += $uncertain;
        // Nejistou volbu (uložená revize bez připnutého profilu) přebije dřívější doložené prohlášení čerpání téhož
        // přijetí: revize posoudila přijetí až po něm, takže jinou volbu mohla nést jen jako doloženě nevázající.
        // Shodu s prohlášením pak vynucuje assertOwnElections; bez toho by návrat k VPP nesplnila žádná volba.
        // Rozsah je stejný jako u prohlášení v assertOwnElections (čerpání před posouzením přijetí doložení
        // vyžaduje assertReceipts, podmínka chrání starší data). Pozdější čerpání volbu přijetí jen převzalo.
        foreach ($releases as $release) {
            $origin = $release['origin'];
            if (isset($uncertain[$origin]) && $release['title'] === 'gift' && ($release['documented'] ?? false)
                && $release['revision'] < ($assessedReceipts[$origin] ?? PHP_INT_MAX)) {
                unset($elections[$origin]);
            }
        }
        return ['binds' => $binds, 'elections' => $elections, 'bound' => $bound, 'receipts' => $receipts, 'assessed' => $assessedReceipts,
            'releases' => $releases, 'drawn' => $drawn, 'manual' => $manual, 'fund_revenues' => $fundRevenues,
            'reversal_rows' => $reversalRows, 'effective_revisions' => $effectiveRevisions, 'current_read' => $currentRead];
    }

    /**
     * Doložená volba u čerpání (`treatment_evidence`, typicky přijetí mimo J6 nebo počáteční stav) je prohlášení
     * o roce přijetí, jehož postavení J6 nezná, a zamyká jako u VPP (přes všechny potvrzené revize, odvolání ho
     * neruší). Samostatným prohlášením je jen čerpání potvrzené dřív než první posouzení přijetí (`$assessed`,
     * i později odvolané); pozdější doložená čerpání už rozhodnutí přijetí jen následují. Pořadí určuje id revize:
     * revize i odvolání vznikají vložením (autoinkrement napříč obdobími), klon id zachovává (UPDATE na místě).
     * - Dokud přijetí posouzené není, drží prohlášení vlastní řádek čerpání (`own`) a další doložená čerpání téhož
     *   přijetí musí uvést stejnou volbu (jde o jeden dar a jeden rok přijetí). Výjimkou je počáteční stav fondu:
     *   nese více dřívějších darů, posouzením přijetí neprojde, a jeho čerpání se proto dokládá každé zvlášť.
     * - Posouzení roku přijetí musí prohlášení dodržet, pokud jeho postavení volbu nese (`$binds`); postavení,
     *   které osvobození nepřipouští, doložené platným právním profilem, ho nahradí. Po návratu k VPP platí znovu
     *   a přebije nejistou volbu uložené stránkované revize non_vpp (viz `assert`).
     * - Od prvního potvrzeného posouzení přijetí rozhoduje o daru přijetí a čerpání se mu přizpůsobí (shodu hlídá
     *   `assertReleases`). Tím zámkem posouzení při svém potvrzení prošlo, proto platí i u uložené stránkované
     *   revize a i po odvolání.
     * Čerpání bez doložení volbu posouzeného přijetí jen přebírá; vlastní zámek by po doložené opravě postavení
     * roku přijetí nedovolil zúčtování přehodnotit.
     *
     * @param list<array<string,mixed>> $releases
     * @param array<int,array<string,mixed>> $receipts řádek přijetí => jeho řádek posouzení
     * @param array<int,int> $assessed řádek přijetí => id první potvrzené revize, která ho posoudila
     */
    private function assertOwnElections(int $supplierId, array $releases, array $receipts, array $assessed, bool $binds): void
    {
        $own = [];
        $byReceipt = [];
        foreach ($releases as $release) {
            if ($release['current'] || $release['title'] !== 'gift' || !($release['documented'] ?? false)) continue;
            $origin = $release['origin'];
            if ($release['revision'] > ($assessed[$origin] ?? PHP_INT_MAX)) continue;
            $byReceipt[$origin][] = $release['claim_exemption'];
            if (isset($assessed[$origin])) continue;
            if (array_key_exists($release['own'], $own) && $own[$release['own']] !== $release['claim_exemption']) self::locked();
            $own[$release['own']] = $release['claim_exemption'];
        }
        $declared = [];
        // Počáteční stavy se zjišťují jedním dotazem pro všechna doložená čerpání, až když nastane rozpor.
        $opening = null;
        $candidates = [];
        foreach ($releases as $release) if ($release['current'] && ($release['documented'] ?? false)) $candidates[] = $release['origin'];
        $candidates = array_values(array_unique($candidates));
        foreach ($releases as $release) {
            $origin = $release['origin'];
            if (!$release['current'] || ($receipts[$origin]['current'] ?? false)) continue;
            $key = $release['own'] ?? $origin;
            if (array_key_exists($key, $own) && ($release['title'] !== 'gift' || $release['claim_exemption'] !== $own[$key])) self::locked();
            // Prohlášení o témž přijetí si nesmí odporovat: posouzení roku přijetí jako VPP by nesplnilo žádné. Počáteční
            // stav fondu nese více dřívějších darů a posouzením přijetí neprojde: jeho čerpání se dokládá každé zvlášť.
            if (isset($assessed[$origin]) || $release['title'] !== 'gift' || !($release['documented'] ?? false)) continue;
            $differs = static fn (array $claims): bool => array_filter($claims, static fn ($claim): bool => $claim !== $release['claim_exemption']) !== [];
            if (($differs($byReceipt[$origin] ?? []) || $differs($declared[$origin] ?? []))
                && !isset(($opening ??= $this->openingLines($supplierId, $candidates))[$origin])) {
                NonprofitTaxRules::invalid('Doložená zúčtování téhož přijetí na fond musí uvést stejnou volbu osvobození.');
            }
            $declared[$origin][] = $release['claim_exemption'];
        }
        if (!$binds) return;
        foreach ($receipts as $origin => $receipt) {
            if (!$receipt['current'] || !isset($byReceipt[$origin])) continue;
            foreach ($byReceipt[$origin] as $claim) if ($receipt['title'] !== 'gift' || $receipt['claim_exemption'] !== $claim) self::locked();
        }
    }

    /**
     * Zúčtování daru z fondu přebírá rozhodnutí přijetí: titul, volbu osvobození, účelové určení na hmotný
     * majetek i výsledek ročního testu činnosti. Čerpání jiným titulem než dar (příděl ze zisku, zdroj, který
     * není příjmem) nesmí čerpat přijatý dar. Změnu rozhodnutí přijetí, které už převzalo potvrzené čerpání
     * jiného období, odmítne se seznamem těchto období. Porovnávají se jen platné revize (odvolané období
     * a nahrazená revize nečerpají): po odvolání vypsaných období lze rok přijetí přehodnotit. Nevratnost
     * volby VPP drží kontrola historie v `assert`.
     *
     * @param list<array<string,mixed>> $releases
     * @param array<int,array<string,mixed>> $receipts řádek přijetí => jeho řádek posouzení
     */
    private function assertReleases(int $supplierId, array $releases, array $receipts): void
    {
        $lockedPeriods = [];
        foreach ($releases as $release) {
            if (!$release['current'] && !$release['effective']) continue;
            $receipt = $receipts[$release['origin']] ?? null;
            if ($receipt === null || ($release['returned'] ?? false) || self::releaseTakesOverReceipt($release, $receipt)) continue;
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

    /** @param list<array<string,mixed>> $manual ruční zúčtování @return array<int,mixed> stornované řádky fondu (zapamatované pro nabídku) */
    private function voided(int $supplierId, array $manual, bool $read): array
    {
        return $this->memo->byId('voided:' . (int) $read, array_map(static fn (array $row): int => (int) $row['fund_line'], $manual),
            fn (array $ids): array => $this->decreases->voidedFundLines($supplierId, $ids, $read));
    }

    /** Zúčtování převzalo rozhodnutí přijetí: titul, volbu osvobození, účelové určení a výsledek ročního testu ({@see assertReleases()}). */
    private static function releaseTakesOverReceipt(array $release, array $receipt): bool
    {
        $gift = $receipt['title'] === 'gift';
        return $gift === ($release['title'] === 'gift') && (!$gift || ($release['claim_exemption'] === $receipt['claim_exemption']
            && ($release['asset'] === null || $receipt['asset'] === null || $release['asset'] === $receipt['asset'])
            && ($release['settled'] === null || $receipt['settled'] === null || $release['settled'] === $receipt['settled'])));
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
        // Nabídka přijetí potřebuje jen výsledek kontroly, výpis období se čte jen u potvrzení.
        if ($this->memo->active()) self::locked();
        $bounds = J6InBatch::fetchAll($this->db->pdo(), 'SELECT starts_on, ends_on FROM accounting_periods WHERE supplier_id=? AND id IN ({in})',
            [$supplierId], $periods);
        usort($bounds, static fn (array $a, array $b): int => $a['starts_on'] <=> $b['starts_on']);
        $labels = implode(', ', array_map(static fn (array $row): string => $row['starts_on'] . ' – ' . $row['ends_on'], $bounds));
        throw new NonprofitTaxAssessmentException('nonprofit_tax_gift_election_locked', match ($reason) {
            'revisable' => 'Rozhodnutí o daru přijatém na fond převzalo potvrzené zúčtování v obdobích ' . $labels
                . '. Nejdřív posouzení těchto období odvolejte, potom potvrďte toto období a zúčtování posuďte znovu.',
            'cover' => 'Přijetí na fond je stornované nebo nižší, než kolik z něj čerpá potvrzené zúčtování v obdobích ' . $labels
                . '. Nejdřív posouzení těchto období odvolejte, potom potvrďte toto období a zúčtování posuďte znovu.',
            'withdraw' => 'Rozhodnutí o daru přijatém na fond převzalo potvrzené zúčtování v obdobích ' . $labels
                . '. Posouzení období přijetí nelze odvolat, dokud se posouzení těchto období neodvolají.',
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
        $roles = $this->memo->once('roles', fn (): AccountRoleResolver => AccountRoleResolver::fromConnection($this->db));
        foreach ($drawn as $line => $amount) {
            $receipt = $lines[$line] ?? null;
            if (!self::isFundReceipt($roles, $supplierId, $receipt)) NonprofitTaxRules::invalid('Odkaz na přijetí daru musí být kreditní řádek fondu.');
            $available = self::available($receipt);
            if ($amount > $available) {
                NonprofitTaxRules::invalid($available === 0 ? 'Stornované přijetí na fond nelze čerpat.'
                    : 'Zúčtování a vrácení daru z fondu přesahují částku přijetí, na které odkazují.');
            }
        }
        $fundLines = [];
        foreach ($releases as $release) {
            if (!$release['current']) continue;
            $error = self::releaseError($release, $lines, $receipts);
            if ($error !== null) NonprofitTaxRules::invalid($error);
            if (($release['fund_line'] ?? null) !== null) $fundLines[$release['fund_line']] = $release['origin'];
        }
        if ($fundLines === []) return;
        $codes = $this->fundAccountCodes($supplierId, array_keys($fundLines));
        foreach ($fundLines as $fundLine => $receipt) {
            if (!isset($codes[$fundLine][$lines[$receipt]['account_code'] ?? ''])) {
                NonprofitTaxRules::invalid('Zúčtování fondu musí čerpat ze stejného analytického účtu fondu, na jehož řádek odkazuje.');
            }
        }
    }

    /** Řádků deníku, které výběr kandidátů na odkaz na přijetí posoudí v jednom volání (10 dávek po 500). */
    private const int CANDIDATE_BATCH = 500;
    private const int CANDIDATE_BATCHES = 10;

    /**
     * Řádky deníku, které potvrzení přijme jako odkaz na přijetí (`facts.receipt.line_id`) u řádku podkladu konceptu:
     * zúčtování z fondu (výnos s `fund_release`) nebo úbytek fondu. Výběr z deníku je jen hrubé zúžení (kreditní řádky
     * účtů fondu, na které se smí odkazovat) a levné předběžné kontroly ({@see plausibleReceipts()}); o každém řádku
     * pak rozhodnou tytéž kontroly jako při potvrzení ({@see check()}) nad potvrzenou historií (čtenou bez zámku)
     * a řádky konceptu, které se téhož přijetí týkají (jeho rozhodnutí přijetí a ostatní čerpání, `$current`):
     * shoda titulu a volby s rozhodnutím přijetí, nevratná volba, strop přijetí včetně čerpání téhož konceptu,
     * odkaz na řádek fondu, datum, analytika a příděl ze zisku. Pravidlo kalkulátoru ({@see NonprofitTaxRules::fundReceipt()})
     * se volá zvlášť. Kontrolu storna zúčtování z dřívějšího roku (zařazení výnosu) nabídka nepouští: nezávisí na odkazu
     * na přijetí, ale na zařazení řádku, které vznikne až výpočtem.
     *
     * Rozhodnutí řádku podkladu (`$decision`): titul a fakta, která editor zná (`claim_exemption`, `asset_purpose`).
     * Chybějící titul a fakta převezme z rozhodnutí přijetí (potvrzeného nebo v konceptu), jako to čerpání dělá; přijetí
     * bez rozhodnutí se posoudí jako dar a u volby osvobození projde, je-li přijatelná aspoň jedna. Dar, jehož přijetí
     * rozhodnutí nemá, projde jen s doložením zacházení (`needs_treatment_evidence`).
     *
     * @param array<string,mixed> $source řádek podkladu konceptu (`kind`, `line_id`, `date`, `amount_cents`, případně `fund_release`)
     * @param array{title?: ?string, facts?: array<string,mixed>} $decision rozhodnutí řádku podkladu z editoru
     * @param callable(list<int>): array<int,list<array<string,mixed>>> $current řádky konceptu ve tvaru {@see electionRow()}
     *        k daným přijetím (rozhodnutí přijetí a čerpání ostatních řádků, bez řádku podkladu)
     * @return array{rows: array<int,array<string,mixed>>, next: ?int} přijaté řádky podle id (vzestupně) a id, za kterým
     *         výběr pokračuje
     */
    public function receiptCandidates(int $supplierId, int $periodId, array $source, array $decision, ?string $profile, int $after, int $limit,
        callable $current): array
    {
        return $this->memo->run(fn (): array => $this->candidatePage($supplierId, $periodId, $source, $decision, $profile, $after, $limit, $current));
    }

    /** @return array{rows: array<int,array<string,mixed>>, next: ?int} */
    private function candidatePage(int $supplierId, int $periodId, array $source, array $decision, ?string $profile, int $after, int $limit,
        callable $current): array
    {
        if ($supplierId <= 0 || $after < 0 || $limit < 1 || $limit > 100) throw new \InvalidArgumentException('Receipt candidate page is invalid.');
        $release = self::sourceRelease($source, $decision['title'] ?? null);
        [$accounts, $codes] = $this->candidateAccounts($supplierId, $release);
        if ($accounts === []) return ['rows' => [], 'next' => null];
        $marks = implode(',', array_fill(0, count($accounts), '?'));
        // Zúčtování a úbytek smí odkazovat jen na přijetí zaúčtované nejpozději v jejich den (releaseError): zúžení dotazu.
        $dated = $release['fund_line'] !== null && $release['date'] !== null;
        // Po indexu (firma, účet) v pořadí id: řádků účtů fondu je málo a dávka končí limitem (bez řazení celé firmy).
        $stmt = $this->db->pdo()->prepare("SELECT STRAIGHT_JOIN r.id FROM journal_entry_lines r FORCE INDEX (idx_jel_supplier_account)
            JOIN journal_entries e ON e.supplier_id=r.supplier_id AND e.id=r.entry_id
            WHERE r.supplier_id=? AND r.account_id IN ({$marks}) AND r.side='credit' AND r.id>? AND e.posted_at IS NOT NULL"
            . ($dated ? ' AND e.entry_date<=?' : '') . ' ORDER BY r.id LIMIT ' . self::CANDIDATE_BATCH);
        $state = $index = null;
        $rows = [];
        for ($batch = 0; $batch < self::CANDIDATE_BATCHES; ++$batch) {
            $stmt->execute([$supplierId, ...$accounts, $after, ...($dated ? [$release['date']] : [])]);
            $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            if ($ids === []) return ['rows' => $rows, 'next' => null];
            // Nabídka jen čte: potvrzená historie bez zámku (potvrzení si zámek bere samo), v jednom snímku transakce volajícího.
            $state ??= $this->historyState($supplierId, $periodId, $profile, null, false, true);
            if ($index === null) {
                $index = self::offerIndex($state);
                // Storna ručních zúčtování historie jedním dotazem pro celou nabídku (kontrola kandidáta čte jen svá přijetí).
                $this->voided($supplierId, $state['manual'], false);
            }
            [$plausible, $lines] = $this->plausibleReceipts($supplierId, $source, $release, $codes, $state, $ids);
            $draft = $plausible === [] ? [] : $current(array_keys($plausible));
            $elsewhere = $plausible === [] ? [] : $this->drawnElsewhere($supplierId, $periodId, $state['drawn'], $state['manual'], array_keys($plausible));
            // Čtení kontrol potvrzení pro celou dávku najednou (řádky přijetí načetl už předběžný výběr).
            if ($plausible !== []) $this->openingLines($supplierId, array_keys($plausible));
            foreach ($plausible as $id => $flags) {
                $verdict = $this->evaluate($state, $index, $supplierId, $periodId, $source, $decision, $id, $draft[$id] ?? []);
                if ($verdict === null) continue;
                $drawnHere = 0;
                foreach ($draft[$id] ?? [] as $row) if (($row['release'] ?? false) === true) $drawnHere += max(0, (int) $row['amount']);
                $rows[$id] = ['remaining_cents' => self::available($lines[$id]) - ($elsewhere[$id] ?? 0) - $drawnHere] + $verdict + $flags;
                if (count($rows) === $limit) return ['rows' => $rows, 'next' => $id];
            }
            $after = $ids[array_key_last($ids)];
            if (count($ids) < self::CANDIDATE_BATCH) return ['rows' => $rows, 'next' => null];
        }
        return ['rows' => $rows, 'next' => $after];
    }

    /**
     * Rozhodne o jednom řádku přijetí kontrolami potvrzení ({@see check()}): řádek podkladu odkazující na přijetí `$id`
     * spolu s řádky konceptu téhož přijetí.
     *
     * @param array<string,mixed> $index {@see offerIndex()} stavu `$state`
     * @param list<array<string,mixed>> $draft řádky konceptu téhož přijetí ({@see electionRow()})
     * @return ?array{needs_treatment_evidence:bool, decided_in_draft:bool, receipt_title:?string, receipt_claim_exemption:mixed}
     */
    private function evaluate(array $state, array $index, int $supplierId, int $periodId, array $source, array $decision, int $id, array $draft): ?array
    {
        $receipt = null;
        foreach ($draft as $row) if (($row['receipt'] ?? false) === true && $row['line'] === $row['origin']) $receipt = $row;
        $inDraft = $receipt !== null;
        $receipt ??= $state['receipts'][$id] ?? null;
        $decrease = ($source['kind'] ?? null) === 'fund_decrease';
        $facts = is_array($decision['facts'] ?? null) ? $decision['facts'] : [];
        // Bez titulu v editoru se zkusí dar i titul výnosu, který darem není (strážce rozlišuje jen dar a ostatní):
        // nabídne se přijetí, které potvrzení přijme aspoň s jedním z nich.
        $titles = isset($decision['title']) ? [$decision['title']] : ($decrease ? ['gift_returned'] : ['gift', 'other_taxable']);
        if (!array_key_exists('asset_purpose', $facts) && is_bool($receipt['asset'] ?? null)) $facts['asset_purpose'] = $receipt['asset'];
        foreach ($titles as $title) {
            $claims = array_key_exists('claim_exemption', $facts) ? [$facts['claim_exemption']]
                : ($receipt !== null ? [$receipt['claim_exemption']] : ($title === 'gift' ? [false, true] : [null]));
            foreach ([false, true] as $documented) {
                // Doložení zacházení se zkouší jen u daru, jehož přijetí rozhodnutí nemá (jinak ho potvrzení nežádá).
                if ($documented && ($title !== 'gift' || $receipt !== null)) break;
                foreach ($claims as $claim) {
                    // Výsledek ročního testu roku přijetí uvedený u odkazu v editoru porovná strážce stejně jako při potvrzení.
                    $reference = ['line_id' => $id] + ($documented ? ['treatment_evidence' => 'nabídka'] : [])
                        + (is_string($facts['receipt']['regime'] ?? null) ? ['regime' => $facts['receipt']['regime']] : []);
                    $candidate = self::electionRow($source + ['decision' => ['title' => $title,
                        'facts' => ['receipt' => $reference] + ($claim === null ? [] : ['claim_exemption' => $claim]) + $facts], 'classification' => []]);
                    if ($candidate === null) return null;
                    // Zařazení výnosu vznikne až výpočtem: kontrola storna zúčtování (assertReversalsKeepClassification) se nepouští.
                    $candidate['fund_revenue'] = false;
                    $candidate['reversed_line'] = null;
                    $current = [$candidate, ...$draft];
                    try {
                        $this->check(self::offerState($state, $index, $current), $supplierId, $periodId, $current);
                    } catch (NonprofitTaxAssessmentException) {
                        continue;
                    }
                    return ['needs_treatment_evidence' => $documented, 'decided_in_draft' => $inDraft,
                        'receipt_title' => $receipt === null ? null : (string) $receipt['title'],
                        'receipt_claim_exemption' => $receipt['claim_exemption'] ?? null];
                }
            }
        }
        return null;
    }

    /**
     * Index potvrzené historie pro nabídku přijetí: stav historie je jeden pro celou nabídku, kontrola každého kandidáta
     * ({@see check()}) pak dostane jen řádky historie, které její výsledek mohou ovlivnit ({@see offerState()}). Práce na
     * kandidáta tak nezávisí na velikosti historie čerpání (bez indexu každá kontrola kopírovala a procházela celou historii).
     * Kromě řádků podle přijetí (`origin`), řádku čerpání (`own`) a stornovaného výnosu nese index i to, co v historii
     * neprojde samo o sobě a odmítne tak každého kandidáta: rozpor doložených prohlášení téhož čerpání (`conflicting`,
     * assertOwnElections) a platné zúčtování, které nepřevzalo rozhodnutí svého přijetí (`failing`, assertReleases).
     *
     * @param array<string,mixed> $state {@see historyState()}
     * @return array<string,mixed>
     */
    private static function offerIndex(array $state): array
    {
        $byOrigin = $byOwn = $manual = $reversals = $failing = $conflicting = $claims = [];
        foreach ($state['releases'] as $position => $release) {
            $byOrigin[$release['origin']][] = $position;
            $byOwn[$release['own'] ?? $release['origin']][] = $position;
            $origin = $release['origin'];
            if (!$release['current'] && $release['title'] === 'gift' && ($release['documented'] ?? false)
                && $release['revision'] <= ($state['assessed'][$origin] ?? PHP_INT_MAX) && !isset($state['assessed'][$origin])) {
                if (array_key_exists($release['own'], $claims) && $claims[$release['own']] !== $release['claim_exemption']) $conflicting[$release['own']] = true;
                $claims[$release['own']] = $release['claim_exemption'];
            }
            $receipt = $state['receipts'][$origin] ?? null;
            if (($release['current'] || $release['effective']) && $receipt !== null && !($release['returned'] ?? false)
                && !self::releaseTakesOverReceipt($release, $receipt)) {
                $failing[$origin] = true;
            }
        }
        foreach ($state['manual'] as $row) $manual[$row['origin']][] = $row;
        foreach ($state['reversal_rows'] as $row) $reversals[$row['reversed_line']][] = $row;
        return ['by_origin' => $byOrigin, 'by_own' => $byOwn, 'manual' => $manual, 'reversals' => $reversals,
            'failing' => $failing, 'conflicting' => $conflicting];
    }

    /**
     * Stav historie zúžený na řádky, které ovlivní kontrolu řádků `$current` ({@see check()}): čerpání a přijetí jejich
     * přijetí, dřívější revize jejich čerpání (`own`), čerpání podle období jen jejich přijetí a storna jejich výnosů 648.
     * Řádky historie, které kontrolu odmítnou samy o sobě ({@see offerIndex()}), zůstávají. Ostatní kontroly čtou historii
     * jen pro přijetí a řádky potvrzované revize, takže zúžený stav dává týž výsledek jako celý.
     *
     * @param array<string,mixed> $state {@see historyState()}
     * @param array<string,mixed> $index {@see offerIndex()}
     * @param list<array<string,mixed>> $current
     * @return array<string,mixed>
     */
    private static function offerState(array $state, array $index, array $current): array
    {
        $origins = $owns = $lines = [];
        foreach ($current as $row) {
            $origins[$row['origin']] = true;
            if (($row['release'] ?? false) === true) $owns[$row['own'] ?? $row['origin']] = true;
            if (($row['fund_revenue'] ?? false) === true) $lines[$row['line']] = true;
        }
        $origins += $index['failing'];
        $owns += $index['conflicting'];
        $positions = [];
        foreach ($origins as $origin => $_) foreach ($index['by_origin'][$origin] ?? [] as $position) $positions[$position] = true;
        foreach ($owns as $own => $_) foreach ($index['by_own'][$own] ?? [] as $position) $positions[$position] = true;
        ksort($positions);
        $releases = [];
        foreach ($positions as $position => $_) $releases[] = $state['releases'][$position];
        $manual = $reversals = [];
        foreach ($origins as $origin => $_) foreach ($index['manual'][$origin] ?? [] as $row) $manual[] = $row;
        foreach ($lines as $line => $_) foreach ($index['reversals'][$line] ?? [] as $row) $reversals[] = $row;
        $drawn = [];
        foreach ($state['drawn'] as $period => $byOrigin) $drawn[$period] = array_intersect_key($byOrigin, $origins);
        return ['releases' => $releases, 'receipts' => array_intersect_key($state['receipts'], $origins), 'manual' => $manual,
            'drawn' => $drawn, 'reversal_rows' => $reversals] + $state;
    }

    /**
     * Účty, na jejichž kreditní řádky může čerpání odkazovat: u ručního zúčtování a úbytku účty fondu na straně čerpání
     * ({@see fundAccountCodes()}), u zdroje modulu fondů účet jeho řádku přijetí (převedený počáteční stav odkazuje
     * na přijetí téže analytiky).
     *
     * @return array{list<int>, array<string,int>} id účtů a kódy účtů fondu ručního zúčtování nebo úbytku
     */
    private function candidateAccounts(int $supplierId, array $release): array
    {
        if ($release['fund_line'] !== null) {
            $codes = $this->fundAccountCodes($supplierId, [$release['fund_line']])[$release['fund_line']] ?? [];
            return [array_values(array_unique($codes)), $codes];
        }
        $stmt = $this->db->pdo()->prepare('SELECT account_id FROM journal_entry_lines WHERE supplier_id=? AND id=?');
        $stmt->execute([$supplierId, $release['source_line']]);
        $account = $stmt->fetchColumn();
        return [$account === false ? [] : [(int) $account], []];
    }

    /**
     * Předběžné kontroly odkazu (podmínky nutné, ne postačující): kreditní řádek fondu, nestornované přijetí, pravidlo
     * kalkulátoru, {@see releaseError()} vůči potvrzené historii (dar bez rozhodnutí přijetí s doložením) a shoda
     * analytiky. Rozhodne až {@see evaluate()}.
     *
     * @param array<string,mixed> $release čerpání řádku podkladu ({@see sourceRelease()})
     * @param array<string,int> $codes kódy účtů fondu ručního zúčtování nebo úbytku
     * @param array<string,mixed> $state {@see historyState()} bez potvrzované revize
     * @param list<int> $ids
     * @return array{array<int,array{confirmed:bool, from_profit:bool}>, array<int|string,array<string,mixed>>} řádky a jejich údaje
     */
    private function plausibleReceipts(int $supplierId, array $source, array $release, array $codes, array $state, array $ids): array
    {
        $lines = $this->fundLines($supplierId, $ids);
        $sourceLine = $release['source_line'];
        if ($sourceLine !== null && !isset($lines[$sourceLine])) $lines += $this->fundLines($supplierId, [$sourceLine]);
        $roles = $this->memo->once('roles', fn (): AccountRoleResolver => AccountRoleResolver::fromConnection($this->db));
        $accepted = [];
        foreach ($ids as $id) {
            $line = $lines[$id] ?? null;
            if (!self::isFundReceipt($roles, $supplierId, $line) || self::available($line) === 0) continue;
            try {
                if (is_array($source['fund_release'] ?? null)) NonprofitTaxRules::fundReceipt(['receipt' => ['line_id' => $id]], $source['fund_release']);
            } catch (NonprofitTaxAssessmentException) {
                continue;
            }
            // Titul a rozhodnutí přijetí v konceptu tu ještě nejsou: dar se předběžně posoudí s doložením (podmínka nutná).
            $candidate = ['origin' => $id, 'documented' => true] + $release;
            if (self::releaseError($candidate, $lines, []) !== null && self::releaseError(['title' => ''] + $candidate, $lines, []) !== null) continue;
            if ($release['fund_line'] !== null && !isset($codes[$line['account_code']])) continue;
            $accepted[$id] = ['confirmed' => isset($state['assessed'][$id]), 'from_profit' => (bool) $line['from_profit']];
        }
        return [$accepted, $lines];
    }

    /**
     * Čerpání řádku podkladu pro hrubý výběr a předběžné kontroly ({@see plausibleReceipts()}), bez odkazu na přijetí.
     *
     * @param array<string,mixed> $source
     * @return array<string,mixed>
     */
    private static function sourceRelease(array $source, ?string $title): array
    {
        $release = $source['fund_release'] ?? null;
        $decrease = ($source['kind'] ?? null) === 'fund_decrease';
        if (!$decrease && (($source['kind'] ?? null) !== 'revenue' || !is_array($release))) {
            NonprofitTaxRules::invalid('Odkaz na přijetí daru patří jen k zúčtování fondu.', 'facts.receipt');
        }
        $line = (int) ($source['line_id'] ?? 0);
        return ['own' => $line, 'line' => $line, 'current' => true, 'returned' => $decrease, 'documented' => false,
            'fund_line' => $decrease ? $line : (($release['mode'] ?? null) === 'manual' ? (int) $release['fund_line_id'] : null),
            'source_line' => !$decrease && ($release['mode'] ?? null) === 'capital' ? (int) $release['receipt_line_id'] : null,
            'date' => is_string($source['date'] ?? null) ? $source['date'] : null, 'title' => (string) $title];
    }

    /**
     * Čerpání přijetí platnými revizemi ostatních období než `$periodId`: zúčtování modulu fondů, ruční zúčtování
     * bez storna ({@see NonprofitFundDecreases::voidedFundLines()}) a úbytky fondu ({@see NonprofitFundDecreases::returned()}).
     *
     * @param array<int,array<int,int>> $drawn období => řádek přijetí => čerpání ({@see historyState()})
     * @param list<array<string,mixed>> $manual ruční zúčtování platných revizí
     * @param list<int> $origins
     * @return array<int,int> řádek přijetí => čerpání v haléřích
     */
    private function drawnElsewhere(int $supplierId, int $periodId, array $drawn, array $manual, array $origins): array
    {
        $wanted = array_fill_keys($origins, true);
        $out = [];
        foreach ($drawn as $period => $byOrigin) {
            if ($period === $periodId) continue;
            foreach (array_intersect_key($byOrigin, $wanted) as $origin => $amount) $out[$origin] = ($out[$origin] ?? 0) + $amount;
        }
        $manual = array_values(array_filter($manual, static fn (array $row): bool => $row['period'] !== $periodId && isset($wanted[$row['origin']])));
        $voided = $manual === [] ? [] : $this->memo->byId('voided:0', array_map(static fn (array $row): int => (int) $row['fund_line'], $manual),
            fn (array $ids): array => $this->decreases->voidedFundLines($supplierId, $ids));
        foreach ($manual as $row) {
            if (!isset($voided[(int) $row['fund_line']])) $out[$row['origin']] = ($out[$row['origin']] ?? 0) + max(0, (int) $row['amount']);
        }
        foreach ($this->returnedFrom($supplierId, $origins, $periodId, false) as $origin => $amount) $out[$origin] = ($out[$origin] ?? 0) + $amount;
        return $out;
    }

    /** Kreditní řádek účtu fondů (role `result.funds` k datu řádku). */
    private static function isFundReceipt(AccountRoleResolver $roles, int $supplierId, ?array $line): bool
    {
        return $line !== null && $line['side'] === 'credit'
            && str_starts_with($line['account_code'], $roles->forDate($supplierId, $line['entry_date'])->account('result.funds'));
    }

    /**
     * Kontroly odkazu jednoho čerpání na přijetí (`origin`) nad řádky {@see fundLines()}: zdroj modulu fondů na počátečním
     * stavu, datum přijetí, úbytek jen z přijatého daru, převedený počáteční stav a dar z přídělu ze zisku.
     *
     * @param array<string,mixed> $release čerpání ve tvaru {@see rowsOf()}
     * @param array<int|string,array<string,mixed>> $lines
     * @param array<int,array<string,mixed>> $receipts řádek přijetí => jeho řádek posouzení
     * @return ?string důvod odmítnutí, null = odkaz projde
     */
    private static function releaseError(array $release, array $lines, array $receipts): ?string
    {
        $source = $release['source_line'] ?? null;
        // Zdroj modulu fondů evidovaný na převedeném počátečním stavu: čerpání odkazuje na původní přijetí
        // téže analytiky fondu (strop, volba i příděl ze zisku se posuzují u něj).
        if ($source !== null && $source !== $release['origin']) {
            if (!(bool) ($lines[$source]['carried'] ?? false)) return 'Čerpání fondu musí odkazovat na přijetí, ze kterého modul fondů čerpá.';
            if (($lines[$release['origin']]['account_code'] ?? null) !== $lines[$source]['account_code']) {
                return 'Zúčtování fondu musí čerpat ze stejného analytického účtu fondu, na jehož řádek odkazuje.';
            }
            // Převedený zůstatek pochází z přijetí před otevřením; pozdější přijetí téže analytiky jeho původem není.
            if (($lines[$release['origin']]['entry_date'] ?? '') >= $lines[$source]['entry_date']) {
                return 'Zdroj modulu fondů je evidovaný na počátečním stavu fondu. Odkažte na přijetí téže analytiky zaúčtované před tímto počátečním stavem.';
            }
        }
        $origin = $lines[$release['origin']] ?? null;
        if (($release['fund_line'] ?? null) !== null && $release['date'] !== null && ($origin['entry_date'] ?? '') > $release['date']) {
            return $release['returned']
                ? 'Úbytek fondu může odkazovat jen na přijetí daru zaúčtované nejpozději v den úbytku.'
                : 'Zúčtování fondu může odkazovat jen na přijetí zaúčtované nejpozději v den zúčtování.';
        }
        if ($release['returned'] ?? false) {
            // Úbytek fondu snižuje strop jen přijatého daru, který mu předchází (ne příděl ze zisku ani částku, která není příjmem).
            if ((bool) ($origin['from_profit'] ?? false) || ($receipts[$release['origin']]['title'] ?? 'gift') !== 'gift') {
                return 'Úbytek fondu může odkazovat jen na přijetí daru na fond, ne na příděl ze zisku nebo částku, která není příjmem.';
            }
        }
        // Počáteční stav fondu, kterému předchází pohyb téhož účtu, jen převádí zůstatek z dřívějších období: čerpalo
        // by se dvakrát (z přijetí i z jeho převodu) a původ zůstatku (dar, příděl ze zisku) je dohledatelný.
        if ((bool) ($lines[$release['origin']]['carried'] ?? false)) {
            return $source !== null
                ? 'Zdroj modulu fondů je evidovaný na počátečním stavu fondu, který jen převádí zůstatek z dřívějšího období. V rozhodnutí čerpání odkažte na původní řádek přijetí na fond téže analytiky (u fondu ze zisku na jeho příděl).'
                : 'Počáteční stav fondu jen převádí zůstatek z dřívějšího období. Odkažte na řádek přijetí na fond, ze kterého se čerpá (u fondu ze zisku na jeho příděl).';
        }
        if ($release['title'] === 'gift') {
            // Fond vytvořený přídělem ze zisku (vyhl. 504 § 9 odst. 2) není bezúplatný příjem: zúčtování z něj nemůže být darem.
            if ((bool) ($lines[$release['origin']]['from_profit'] ?? false)) return 'Řádek fondu vznikl přídělem ze zisku, jeho zúčtování nelze posoudit jako dar.';
            if (!isset($receipts[$release['origin']]) && !$release['documented']) {
                return 'Přijetí daru nemá potvrzené posouzení svého období. Potvrďte nejdřív posouzení období přijetí, nebo doložte, jak se s darem v roce přijetí naložilo.';
            }
        }
        return null;
    }

    /**
     * Řádky zápisu otevření účtů (počáteční stav fondu, {@see NonprofitFundOpening::entrySql()}) z daných řádků.
     *
     * @param list<int> $ids
     * @return array<int,true>
     */
    /**
     * Úbytky fondu ostatních období podle přijetí ({@see NonprofitFundDecreases::returned()}).
     *
     * @param list<int> $origins
     * @return array<int,int>
     */
    private function returnedFrom(int $supplierId, array $origins, int $periodId, bool $currentRead): array
    {
        return $this->memo->byId('returned:' . $periodId . ':' . (int) $currentRead, array_map('intval', $origins),
            fn (array $ids): array => $this->decreases->returned($supplierId, $ids, $periodId, $currentRead));
    }

    private function openingLines(int $supplierId, array $ids): array
    {
        return $this->memo->byId('opening', array_map('intval', $ids), fn (array $missing): array => $this->loadOpeningLines($supplierId, $missing));
    }

    private function loadOpeningLines(int $supplierId, array $ids): array
    {
        return array_fill_keys(array_map('intval', J6InBatch::fetchAll($this->db->pdo(), "SELECT l.id FROM journal_entry_lines l
            JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
            WHERE l.supplier_id=? AND l.id IN ({in}) AND " . NonprofitFundOpening::entrySql('e'), [$supplierId], $ids, [], PDO::FETCH_COLUMN)), true);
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
        if ($ids === []) return [];
        return $this->memo->byId('lines', array_map('intval', $ids), fn (array $missing): array => $this->loadFundLines($supplierId, $missing));
    }

    private function loadFundLines(int $supplierId, array $ids): array
    {
        $rows = J6InBatch::fetchAll($this->db->pdo(), "SELECT l.id, e.entry_date, a.account_code, l.side, l.signed_amount,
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
            WHERE l.supplier_id=? AND l.id IN ({in}) AND e.posted_at IS NOT NULL ORDER BY l.id", [$supplierId], $ids);
        return array_column($rows, null, 'id');
    }

    /**
     * Ruční zúčtování čerpá z analytického účtu fondu, na který odkazuje: fond ze zisku (jiná analytika) si nesmí
     * vypůjčit rozhodnutí o daru. Účty třídy 9 na straně čerpání v téže dvojici jako řádek fondu, u zápisu bez dvojic
     * v celém zápisu (složený zápis smí čerpat z více fondů).
     *
     * @param list<int> $fundLines řádky fondu ručního zúčtování nebo úbytku
     * @return array<int,array<string,int>> řádek fondu => kód účtu fondu => id účtu
     */
    private function fundAccountCodes(int $supplierId, array $fundLines): array
    {
        return $this->memo->byId('codes', array_map('intval', $fundLines), fn (array $missing): array => $this->loadFundAccountCodes($supplierId, $missing));
    }

    private function loadFundAccountCodes(int $supplierId, array $fundLines): array
    {
        $rows = J6InBatch::fetchAll($this->db->pdo(), "SELECT f.id, a.account_code, a.id AS account_id FROM journal_entry_lines f
            JOIN journal_entry_lines o ON o.supplier_id=f.supplier_id AND o.entry_id=f.entry_id AND o.side=f.side
              AND (f.pair_no IS NULL OR o.pair_no=f.pair_no)
            JOIN chart_of_accounts a ON a.supplier_id=o.supplier_id AND a.id=o.account_id AND a.account_code LIKE '9%'
            WHERE f.supplier_id=? AND f.id IN ({in}) ORDER BY f.id", [$supplierId], $fundLines);
        $codes = [];
        foreach ($rows as $row) $codes[(int) $row['id']][$row['account_code']] = (int) $row['account_id'];
        return $codes;
    }

    /** @param list<array<string,mixed>> $history @return array{bool,array<int,string>} */
    private function historicalElectionKinds(int $supplierId, int $periodId, ?string $profile, array $history, bool $currentRead): array
    {
        $legal = $this->legalProfiles->latest($supplierId, $periodId, $currentRead)['profile']['kind'] ?? null;
        $binds = self::binding($profile, $profile === $legal);
        $periodBinds = [$periodId => $binds];
        $kinds = [];
        foreach ($history as $revision) {
            $revisionProfile = $this->funding->profile($revision);
            $documented = self::documentedAt($revision, $revisionProfile);
            $binding = self::binding($revisionProfile, $documented === true);
            $period = (int) $revision['period_id'];
            if ($period !== $periodId) $periodBinds[$period] = $binding;
            if ($binding) {
                $kinds[(int) $revision['id']] = [$period,
                    $documented === null && !self::binding($revisionProfile, true) ? 'uncertain' : 'binding'];
            }
        }
        $historical = [];
        foreach ($kinds as $id => [$period, $kind]) {
            if ($periodBinds[$period]) $historical[$id] = $kind;
        }
        return [$binds, $historical];
    }

    /**
     * Potvrzení stránkované revize konceptu s hlavičkou `$header`: postavení z {@see electionProfile()}, tedy stejné jako
     * u nabídky přijetí a náhledu obnovy. Musí souhlasit se souhrnem právě spočítaného výsledku (stejný výpočet postavení).
     */
    public function assertRevision(int $supplierId, array $revision, iterable $rows, array $header): void
    {
        $profile = self::electionProfile($header);
        if ($profile !== $this->funding->profile($revision)) throw new \LogicException('J6 election profile differs from the calculated summary.');
        $this->assert($supplierId, (int) $revision['period_id'], $rows, $profile, (int) $revision['id']);
    }

    /**
     * Postavení, se kterým strážce posuzuje volby daru konceptu s hlavičkou `$header`: totéž, co výpočet uloží do souhrnu
     * výsledku (J6AuthoritativeCalculator `profile`): u ruční metody `documented`, jinak postavení pravidel. Jediný zdroj pro
     * potvrzení ({@see assertRevision()}), nabídku přijetí (J6ReceiptCandidates) i náhled obnovy (J6DraftRestorePlanner).
     */
    public static function electionProfile(array $header): ?string
    {
        $profile = \MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftRestorePlanner::posture($header)['profile'];
        return $profile === '' ? null : $profile;
    }

    /** Postavení revize (uložené nebo právě spočítané `['result' => …]`) pro `assert()`. */
    public function profile(array $revision): ?string
    {
        return $this->funding->profile($revision);
    }

    /**
     * Volby osvobození darů, které by potvrzení období `$periodId` s postavením `$profile` muselo dodržet
     * (původní řádek deníku => volba), a dary s rozporem závazných voleb (`conflicts`, nesplnitelné). Stejný
     * výpočet jako {@see assert()}: náhled obnovy konceptu (J6DraftRestorePlanner) tak ukáže jen dar, který
     * potvrzení s cílovým postavením opravdu zablokuje; opravu postavení doloženou profilem téhož období zámek nezavazuje.
     * `released` = volba přijetí, kterou převzalo platné potvrzené zúčtování daru z fondu v jiném období: změnu
     * odmítne {@see assertReleases()}, dokud se zúčtování neodvolá. Stejný výběr jako tam (platné zúčtování, ne vrácení);
     * přijetí nemusí být posouzené v historii, assertReleases porovná zúčtování i s přijetím v potvrzované revizi.
     *
     * @return array{elections: array<int, mixed>, conflicts: array<int, true>, released: array<int, mixed>}
     */
    public function lockedElections(int $supplierId, int $periodId, ?string $profile): array
    {
        $state = $this->historyState($supplierId, $periodId, $profile, null);
        $released = [];
        foreach ($state['releases'] as $release) {
            if (!$release['effective'] || ($release['returned'] ?? false) || $release['period'] === $periodId || $release['title'] !== 'gift') continue;
            // Rozporná zúčtování téhož přijetí: osvobození (true) nesmí přepsat pozdější false, zámek platí pro obě.
            if (($released[$release['origin']] ?? null) !== true) $released[$release['origin']] = $release['claim_exemption'];
        }
        ksort($released);
        return ['elections' => $state['elections'], 'conflicts' => $state['bound'], 'released' => $released];
    }

    /**
     * Řádky potvrzené revize pro nabídku přijetí přes {@see J6HistoryProjectionCache} (klíč z id revize a kořenového
     * otisku jejího výsledku). Revize ve starším formátu (řádky v JSON) se čtou přímo.
     *
     * @return iterable<array<string,mixed>>
     */
    private function cachedRowsOf(array $revision): iterable
    {
        $identity = J6FundingProjection::isPaged($revision) ? $this->funding->resultIdentity($revision) : null;
        if ($identity === null) return $this->rowsOf($revision);
        return $this->historyCache->rows((int) $revision['supplier_id'], (int) $revision['id'], $identity, fn (): iterable => $this->rowsOf($revision));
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
                $election = self::electionRow($row);
                if ($election !== null) yield $election;
            }
        }
    }

    /**
     * Řádek výsledku (uložené revize, nebo řádek konceptu s rozhodnutím a zařazením) ve tvaru kontrol strážce.
     * Jediný převod pro historii ({@see rowsOf()}), potvrzení i nabídku řádků přijetí ({@see receiptCandidates()}).
     *
     * @param array<string,mixed> $row
     * @return ?array<string,mixed> null u řádku bez původu (s darem se nepáruje)
     */
    public static function electionRow(array $row): ?array
    {
        // Řádek bez původu (starší revize, ne dar) se s žádným darem nepáruje. Prázdná pole rozhodnutí jsou neuvedená
        // (NonprofitTaxDecisionFields::normalize), stejně jako ve výpočtu.
        $decision = NonprofitTaxDecisionFields::normalize(is_array($row['decision'] ?? null) ? $row['decision'] : []);
        $receipt = $decision['facts']['receipt'] ?? null;
        $receiptLine = is_array($receipt) && is_int($receipt['line_id'] ?? null) ? $receipt['line_id'] : null;
        // Čerpání modulu fondů zná svůj řádek přijetí i pod jiným titulem než dar: s darem ho pak nelze obejít.
        $release = $row['fund_release'] ?? null;
        if ($receiptLine === null && is_array($release) && ($release['mode'] ?? null) === 'capital') $receiptLine = (int) $release['receipt_line_id'];
        $origin = $receiptLine ?? (int) ($row['origin']['line_id'] ?? 0);
        if ($origin === 0) return null;
        $isReceipt = ($row['kind'] ?? null) === 'receipt';
        // Úbytek fondu s odkazem na přijetí (vrácení daru, dar poskytnutý z fondu, jiné použití) snižuje, co lze
        // z přijetí čerpat: počítá se do stropu přijetí jako čerpání, titul ani volbu daru ale nepřebírá.
        $returned = ($row['kind'] ?? null) === 'fund_decrease' && $receiptLine !== null;
        $title = (string) ($decision['title'] ?? '');
        $claim = $decision['facts']['claim_exemption'] ?? null;
        $taxedGift = $title === 'gift' && $claim === false;
        $asset = $decision['facts']['asset_purpose'] ?? null;
        // Účelové určení na hmotný majetek: u přijetí podle konečného zacházení (i ruční metody), u čerpání z fakt.
        $asset = $isReceipt ? ($taxedGift ? ($row['classification']['method'] ?? null) === 'deferred' : null)
            : ($receiptLine !== null && is_bool($asset) ? $asset : null);
        // Neosvobozený dar mimo majetek: přičtený v roce přijetí, nebo mimo předmět podle ročního testu činnosti (§ 18a).
        // Přijetí konceptu v ročním testu (`pending`, nabídka přijetí před výpočtem roku) výsledek ještě nemá: null = neporovnává
        // se. Potvrzení i historie dostávají řádky s vyřešeným testem (J6AuthoritativeCalculator), `pending` v nich není.
        // Zúčtování: výsledek uvedený u odkazu, jinak zařazení řádku (výpočet převezme výsledek testu přijetí v tomtéž
        // posouzení, J6AuthoritativeCalculator::takeOverReceiptTest); řádek bez zařazení (kandidát nabídky) = zdaněný.
        $settled = !$taxedGift || $asset !== false ? null
            : ($isReceipt ? match ($row['classification']['regime'] ?? null) { 'out_of_scope' => 'out_of_scope', 'pending' => null, default => 'subject' }
                : (is_string($receipt['regime'] ?? null) ? $receipt['regime']
                    : (($row['classification']['regime'] ?? null) === 'out_of_scope' ? 'out_of_scope' : 'subject')));
        return [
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
    private function assertReversalsKeepClassification(int $supplierId, array $fundRevenues, array $reversalRows, array $currentRows, array $effectiveRevisions,
        bool $currentRead = true): void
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
            if ($revision !== null && $this->memo->once('rules:' . (int) $revision['id'] . ':' . (int) $currentRead, fn () => J6SourceRules::forRevision($revision, $this->manifests, $currentRead)) === J6SourceRules::BASE) $lockedLegacy[$period] = true;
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
        return array_fill_keys(array_map('intval', J6InBatch::fetchAll($this->db->pdo(),
            "SELECT id FROM accounting_periods WHERE supplier_id=? AND id IN ({in}) AND status NOT IN ('open','closing')",
            [$supplierId], $periods, [], PDO::FETCH_COLUMN)), true);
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

    /**
     * Revize nese a dodržuje volbu, pokud její postavení osvobození daru nevylučuje (VPP, ruční
     * metoda i neznámé postavení), nebo postavení non_vpp/SVJ není doložené právním profilem.
     */
    private static function binding(?string $profile, bool $documented): bool
    {
        return !in_array($profile, NonprofitTaxRules::PROFILES, true) || in_array($profile, NonprofitTaxRules::PUBLIC_BENEFIT_PROFILES, true)
            || !$documented;
    }

    /**
     * Doložil uložené revizi její postavení právní profil, pod kterým se počítala? Legacy snímek
     * ho nese (bez profilu klíč chybí). U stránkované revize vrací null = nelze zjistit, i když novější
     * revize nesou připnutí profilu v hlavičce rozhodnutí (#451): řádek historie hlavičku nenačítá,
     * starší stránkované revize připnutí nemají a nejistota zámek jen zpřísní (volba zůstane závazná).
     *
     * @param array<string,mixed> $revision původní řádek historie (před načtením stránkované revize)
     */
    private static function documentedAt(array $revision, ?string $profile): ?bool
    {
        if (J6FundingProjection::isPaged($revision)) return null;
        return ($revision['snapshot']['legal_profile']['profile']['kind'] ?? null) === $profile;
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
