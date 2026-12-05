<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\NonprofitTaxAssessmentRepository;
use MyInvoice\Service\Accounting\AccountRoleResolver;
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
        private NonprofitLegalProfileService $legalProfiles,
    ) {}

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
        // Volby přijetí a běžných darů, které potvrzovanou revizi váží podle postavení; rozpor v nich nejde splnit.
        ['elections' => $elections, 'conflicts' => $bound, 'binds' => $binds, 'uncertain' => $uncertain]
            = $this->bindingElections($supplierId, $periodId, $profile, $currentId);
        // Rozhodnutí přijetí na fond podle řádku přijetí a zúčtování z fondu (porovnají se s přijetím až na konci).
        $receipts = [];
        // Přijetí => id první potvrzené revize, která ho posoudila (mimo potvrzovanou): od ní o daru rozhoduje přijetí.
        $assessedReceipts = [];
        $releases = [];
        // Čerpání podle období: platí poslední potvrzená revize, potvrzované období nahrazuje revize právě potvrzovaná.
        // Odvolané období nečerpá: platná je jen poslední revize období, je-li potvrzená.
        $drawn = [];
        $effective = $this->effectiveRevisions($supplierId);
        $currentPeriod = null;
        foreach ($this->assessments->confirmedHistory($supplierId, true) as $revision) {
            if ($currentId !== null && (int) $revision['id'] === $currentId) $currentPeriod = (int) $revision['period_id'];
            if ($revision['status'] !== 'confirmed' || ($currentId !== null && (int) $revision['id'] === $currentId)) continue;
            $period = (int) $revision['period_id'];
            $isEffective = ($effective[$period] ?? null) === (int) $revision['id'];
            $drawn[$period] = [];
            foreach ($this->rowsOf($revision) as $row) {
                if ($row['release']) {
                    if ($isEffective) $drawn[$period][$row['origin']] = ($drawn[$period][$row['origin']] ?? 0) + $row['amount'];
                    $releases[] = $row + ['period' => $period, 'current' => false, 'effective' => $isEffective, 'revision' => (int) $revision['id']];
                    continue;
                }
                // Rozhodnutí přijetí nese řádek přijetí sám; jeho storno (stejný původ) ho nepřepisuje.
                if ($row['receipt'] && $row['line'] === $row['origin']) {
                    $receipts[$row['origin']] = $row + ['current' => false];
                    $assessedReceipts[$row['origin']] = min($assessedReceipts[$row['origin']] ?? PHP_INT_MAX, (int) $revision['id']);
                }
            }
        }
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
        $gifts = [];
        $others = [];
        $currentDrawn = [];
        $conflicts = [];
        foreach ($current as $row) {
            $origin = $row['origin'];
            if (($row['release'] ?? false) === true) {
                $currentDrawn[$origin] = ($currentDrawn[$origin] ?? 0) + (int) ($row['amount'] ?? 0);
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
     * volby VPP drží `bindingElections`.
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
                . '. Nejdřív posouzení těchto období odvolejte, potom potvrďte toto období a zúčtování posuďte znovu.',
            'cover' => 'Přijetí na fond je stornované nebo nižší, než kolik z něj čerpá potvrzené zúčtování v obdobích ' . $labels
                . '. Nejdřív posouzení těchto období odvolejte, potom potvrďte toto období a zúčtování posuďte znovu.',
            'withdraw' => 'Rozhodnutí o daru přijatém na fond převzalo potvrzené zúčtování v obdobích ' . $labels
                . '. Posouzení období přijetí nelze odvolat, dokud se posouzení těchto období neodvolají.',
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
            if ($release['returned'] ?? false) {
                // Úbytek fondu snižuje strop jen přijatého daru, který mu předchází (ne příděl ze zisku ani částku, která není příjmem).
                $origin = $lines[$release['origin']] ?? null;
                if ((bool) ($origin['from_profit'] ?? false) || ($receipts[$release['origin']]['title'] ?? 'gift') !== 'gift') {
                    NonprofitTaxRules::invalid('Úbytek fondu může odkazovat jen na přijetí daru na fond, ne na příděl ze zisku nebo částku, která není příjmem.');
                }
                if ($release['date'] !== null && ($origin['entry_date'] ?? '') > $release['date']) {
                    NonprofitTaxRules::invalid('Úbytek fondu může odkazovat jen na přijetí daru zaúčtované nejpozději v den úbytku.');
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

    /**
     * Řádky zápisu otevření účtů (počáteční stav fondu, {@see NonprofitFundOpening::entrySql()}) z daných řádků.
     *
     * @param list<int> $ids
     * @return array<int,true>
     */
    private function openingLines(int $supplierId, array $ids): array
    {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT l.id FROM journal_entry_lines l
            JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
            WHERE l.supplier_id=? AND l.id IN ({$marks}) AND " . NonprofitFundOpening::entrySql('e'));
        $stmt->execute([$supplierId, ...$ids]);
        return array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /** Částka přijetí, kterou lze čerpat: stornované přijetí (celý zápis i dvojice) nulu. */
    private static function available(?array $line): int
    {
        return $line === null || (bool) $line['reversed'] ? 0 : (int) bcmul(ltrim((string) $line['signed_amount'], '-'), '100', 0);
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
        $stmt = $this->db->pdo()->prepare("SELECT l.id, e.entry_date, e.reversed_by IS NOT NULL OR pr.entry_id IS NOT NULL AS reversed, a.account_code, l.side, l.signed_amount,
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
     * Volby darů, které váží revizi daného období s daným postavením: revize jiných období,
     * jejichž platná revize volbu nese, vždy; revize téhož období jen revizi s postavením,
     * které volbu nese. Porovnávají se jen volby v tomto rozsahu, takže dřívější oprava
     * postavení nezamkne nesouvisející potvrzení; rozpor v rozsahu (`conflicts`) nejde
     * splnit žádnou volbou.
     *
     * Platná revize jiného období je tu poslední POTVRZENÁ (stažení volbu neruší), ne poslední
     * revize vůbec jako u financování
     * (`NonprofitTaxAssessmentRepository::effectiveOtherPeriods`): stažené období dál chrání
     * volbu, kterou v něm veřejně prospěšný poplatník učinil.
     *
     * @return array{elections: array<int, mixed>, conflicts: array<int, true>, binds: bool, uncertain: array<int, true>}
     *         volby a rozpory podle původního řádku deníku; `binds` = postavení potvrzované revize volbu nese;
     *         `uncertain` = původy, jejichž volbu nese jen nejistá revize
     */
    public function bindingElections(int $supplierId, int $periodId, ?string $profile, ?int $exceptId = null): array
    {
        $history = array_values(array_filter($this->assessments->confirmedHistory($supplierId, true),
            static fn (array $revision): bool => $revision['status'] === 'confirmed' && ($exceptId === null || (int) $revision['id'] !== $exceptId)));
        $legal = $this->legalProfiles->latest($supplierId, $periodId, true)['profile']['kind'] ?? null;
        // Historie je řazená podle období a revize, poslední potvrzená revize období přepíše dřívější.
        // Doložení se určí z původního řádku (legacy snímek), stránkovaný řádek se pak načte
        // jednou pro řádky výsledku i postavení.
        $documented = [];
        foreach ($history as $index => $original) {
            $history[$index] = J6FundingProjection::isPaged($original) ? $this->funding->pagedRow($original) : $original;
            $documented[$index] = self::documentedAt($original, $this->funding->profile($history[$index]));
        }
        $effective = [];
        foreach ($history as $index => $revision) $effective[(int) $revision['period_id']] = $index;
        $periodBinds = [$periodId => self::binding($profile, $profile === $legal)];
        foreach ($effective as $period => $index) {
            if ($period === $periodId) continue;
            $other = $this->funding->profile($history[$index]);
            $periodBinds[$period] = self::binding($other, $documented[$index] === true);
        }
        $elections = [];
        $conflicts = [];
        $uncertain = [];
        foreach ($history as $index => $revision) {
            $period = (int) $revision['period_id'];
            if (!$periodBinds[$period]) continue;
            $gifts = [];
            foreach ($this->rowsOf($revision) as $row) {
                // Dar bez výslovné volby (starší ruleset) nic neváže, stejně jako dřív.
                // Zúčtování z fondu volbu přijetí jen přebírá (`assertReleases`, `assertOwnElections`).
                if ($row['title'] === 'gift' && $row['claim_exemption'] !== null && !$row['release']) $gifts[] = $row;
            }
            if ($gifts === [] || !self::binding($this->funding->profile($revision), $documented[$index] === true)) continue;
            if ($documented[$index] === null && !self::binding($this->funding->profile($revision), true)) {
                foreach ($gifts as $row) if (!array_key_exists($row['origin'], $uncertain)) $uncertain[$row['origin']] = $row['claim_exemption'];
                continue;
            }
            foreach ($gifts as $row) {
                if (array_key_exists($row['origin'], $elections) && $elections[$row['origin']] !== $row['claim_exemption']) $conflicts[$row['origin']] = true;
                $elections[$row['origin']] = $row['claim_exemption'];
            }
        }
        return ['elections' => $elections + $uncertain, 'conflicts' => $conflicts, 'binds' => $periodBinds[$periodId],
            'uncertain' => array_fill_keys(array_keys(array_diff_key($uncertain, $elections)), true)];
    }

    /** Uložená (stránkovaná) revize: řádky i postavení z jejího výsledku. */
    public function assertRevision(int $supplierId, array $revision): void
    {
        $revision = $this->funding->pagedRow($revision);
        $this->assert($supplierId, (int) $revision['period_id'], $this->rowsOf($revision), $this->funding->profile($revision), (int) $revision['id']);
    }

    /** Postavení revize (uložené nebo právě spočítané `['result' => …]`) pro `assert()`. */
    public function profile(array $revision): ?string
    {
        return $this->funding->profile($revision);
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
     * ho nese (bez profilu klíč chybí). Stránkovaný zdroj profil neukládá: null = nelze zjistit.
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
