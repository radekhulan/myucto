<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\I18n\Locale;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\NonprofitTaxAssessmentRepository;
use MyInvoice\Repository\TaxReturnRepository;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Accounting\AccountingRoleProfile;
use MyInvoice\Service\Accounting\Allocation\JointAllocationException;
use MyInvoice\Service\Accounting\Funding\CostCorrections;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CorrectedCalculation;
use MyInvoice\Service\Tax\Return\PreFinalizeCheckService;
use MyInvoice\Service\Tax\Return\TaxReturnException;

/**
 * Opravy nákladů (dobropisy, storna) zadané v posouzení J6 jinak, než jak se zacházelo s původním nákladem.
 *
 * Přiznání bere uznatelnost opravy z J6 a s původním nákladem ji neporovnává. Oprava uznaného nákladu zadaná jako neuznaná
 * proto sníží základ daně bez upozornění (§ 23 odst. 1 ZDP), opačně zadaná ho zvýší. Kontrola původ najde podle vazeb
 * ({@see CostCorrections::original()}), všechny prokázané rozpory opraví najednou a výsledek nechá spočítat výpočtem J6
 * ({@see J6CorrectedCalculation}). Finalizaci zastaví, jen když by takto opravené zadání dalo vyšší základ (nižší ztrátu),
 * nebo to nejde vyloučit. Rozpory, které se navzájem vyrovnají, a nejisté nálezy jen oznámí.
 *
 * Mimo kontrolu jsou rezervy a opravné položky, aktivace, změna stavu zásob a uzávěrkové zápisy: na straně Dal mají
 * zůstatek běžně a původní náklad nemají.
 */
final readonly class NonprofitDppoCorrectionCheck
{
    /** Uznatelnost opravy neodpovídá původnímu nákladu a prokázané rozpory dohromady snižují základ. */
    public const string LOWERED = 'lowered';
    /** Totéž, ale opravu na nedaňovém účtu nebo dokladu J6 jako uznanou nepřijme. */
    public const string FORCED = 'forced';
    /** Oprava dřívějšího nákladu ve fondu letošního nákladu omezila čerpání, a tím i jeho krácení. */
    public const string POOLED = 'pooled';
    /** Dopad rozporu výpočet J6 neurčil, nižší základ vyloučit nejde. */
    public const string UNKNOWN = 'unknown';
    /** Uznatelnost opravy neodpovídá původnímu nákladu, prokázané rozpory ale dohromady základ nesnižují. */
    public const string DIFFERENT = 'different';
    /** Oprava omezila čerpání ve fondu, základ ale vyrovnal jiný rozpor. */
    public const string POOLED_OFFSET = 'pooled_offset';
    /** Původní náklad byl uznaný jen zčásti nebo jde o odpis: poměr posoudí účetní. */
    public const string PARTIAL = 'partial';
    /** Původní náklad nebo jeho zacházení účetnictví neprokazuje. */
    public const string UNLINKED = 'unlinked';

    public const string BLOCKED = 'cost_corrections';
    public const string REVIEW = 'cost_corrections_review';
    public const array BLOCKING = [self::LOWERED, self::FORCED, self::POOLED, self::UNKNOWN];

    /** Čerpání o méně než korunu pod stropem fondu je čerpání do stropu: částky vazeb se zadávají i v celých korunách. */
    private const int FULL_TOLERANCE_CENTS = 100;

    /** @var array<string,string> důvod => co s nálezem udělat */
    private const array MESSAGES = [
        self::LOWERED => 'Oprava nákladu má v daňovém posouzení jinou uznatelnou část, než jakou měl původní náklad, a základ daně kvůli uvedeným opravám vychází nižší. Nastavte u všech v daňovém posouzení uznatelnou část podle původního nákladu a posouzení znovu potvrďte.',
        self::FORCED => 'Oprava uznaného nákladu je na daňově neuznatelném účtu nebo dokladu, a základ daně kvůli tomu vychází nižší. Opravte účet nebo daňovou uznatelnost dokladu, pak v daňovém posouzení načtěte aktuální podklady a znovu ho potvrďte.',
        self::POOLED => 'Oprava nákladu z dřívějšího roku je ve stejném fondu nákladů jako letošní náklad hrazený z dotace nebo daru. Snížila částku, kterou na něj jde čerpat, a základ daně kvůli tomu vychází nižší. V daňovém posouzení ji přesuňte do fondu jiného letošního nákladu téže činnosti, na který se nečerpá, a čerpání doplňte. Není-li takový náklad, zadejte hrazený náklad jako neuznatelný bez vazby na dotaci nebo dar a zdroj uveďte v jeho doložení.',
        self::UNKNOWN => 'Zadání opravy nákladu neodpovídá původnímu nákladu a program neumí spočítat, jak by základ daně vyšel se správným zadáním. Nižší základ proto nejde vyloučit. V daňovém posouzení nastavte uznatelnou část opravy podle původního nákladu. Je-li oprava nákladu z dřívějšího roku ve fondu nákladu hrazeného z dotace nebo daru, přesuňte ji do fondu jiného letošního nákladu téže činnosti. Není-li takový náklad, zadejte hrazený náklad jako neuznatelný bez vazby na dotaci nebo dar a zdroj uveďte v jeho doložení.',
        self::DIFFERENT => 'Oprava nákladu má v daňovém posouzení jinou uznatelnou část, než jakou měl původní náklad. Uvedené opravy dohromady základ daně nesnižují, může být ale zbytečně vyšší. Opravte v daňovém posouzení všechny najednou: po opravě jen některých může základ vyjít nižší a přiznání pak nepůjde finalizovat.',
        self::POOLED_OFFSET => 'Oprava nákladu z dřívějšího roku je ve stejném fondu nákladů jako letošní náklad hrazený z dotace nebo daru a snížila částku, kterou na něj jde čerpat. Základ daně kvůli tomu teď nižší není jen proto, že ho vyrovnala jiná chybně zadaná oprava. V daňovém posouzení ji přesuňte do fondu jiného letošního nákladu téže činnosti a opravte ji společně s ostatními.',
        self::PARTIAL => 'Původní náklad byl daňově uznaný jen zčásti nebo jde o odpis a uznatelná část opravy neodpovídá jeho poměru. Ověřte ji v daňovém posouzení podle toho, které části nákladu se oprava týká.',
        self::UNLINKED => 'Účetnictví neprokazuje, ke kterému nákladu oprava patří nebo jak byl daňově uznaný. Ověřte v daňovém posouzení, že uznatelná část opravy odpovídá původnímu nákladu.',
    ];
    private const string LOCKED = 'Období je uzavřené: nejdřív ho v uzávěrce znovu otevřete, jinak daňové posouzení změnit nejde.';
    private const string CLOSED_FOR_GOOD = 'Období už znovu otevřít nejde, protože je schválené nebo uplynula lhůta pro znovuotevření účetních knih. Daňové posouzení proto v aplikaci změnit nejde. Opravu řeší přiznání připravené mimo tento výpočet.';

    public function __construct(
        private Connection $db,
        private AccountingPeriodRepository $periods,
        private TaxReturnRepository $returns,
        private NonprofitTaxAssessmentRepository $assessments,
        private J6FundingProjection $funding,
        private J6CorrectedCalculation $calculation,
    ) {}

    /**
     * Položky předfinalizační kontroly: rozpor, který snižuje základ, finalizaci zastaví, ostatní nálezy jen upozorní.
     *
     * @param array<string,mixed> $nonprofit podklady výpočtu 504
     * @return list<array<string,mixed>>
     */
    public function checks(int $supplierId, array $nonprofit): array
    {
        $periodId = $nonprofit['assessment']['period_id'];
        try {
            $findings = $this->findings($supplierId, $nonprofit);
        } catch (JointAllocationException|PostingException|TaxReturnException $e) {
            // Poškozená vazba dokladu nesmí zabránit načtení přiznání; kontrola ale nesmí svítit jako splněná.
            error_log(sprintf('Kontrola oprav nákladů (supplier %d, období %d) selhala: %s: %s', $supplierId, $periodId, $e::class, $e->getMessage()));

            return [['key' => self::REVIEW, 'severity' => 'warning', 'ok' => false, 'value' => ['reason' => 'check_failed', 'issues' => [], 'items' => [], 'period_id' => $periodId]]];
        }
        $locale = Locale::current();
        $locked = $findings === [] ? null : $this->locked($supplierId, $periodId);
        $out = [];
        foreach ([self::BLOCKED => true, self::REVIEW => false] as $key => $blocking) {
            $items = array_values(array_filter($findings, static fn (array $item): bool => in_array($item['reason'], self::BLOCKING, true) === $blocking));
            if ($items === [] && !$blocking) continue;
            $issues = [];
            foreach (array_intersect_key(self::MESSAGES, array_flip(array_column($items, 'reason'))) as $message) $issues[] = ErrorCatalog::lookup($message, $locale);
            if ($items !== [] && $locked !== null) $issues[] = ErrorCatalog::lookup($locked, $locale);
            $out[] = ['key' => $key, 'severity' => $blocking ? PreFinalizeCheckService::BLOCKING : 'warning', 'ok' => $items === [],
                'value' => ['issues' => $issues, 'items' => $items, 'period_id' => $periodId]];
        }

        return $out;
    }

    /** Proč posouzení období teď změnit nejde; null = období je otevřené. */
    private function locked(int $supplierId, int $periodId): ?string
    {
        $period = $this->periods->findById($supplierId, $periodId);
        if ($period === null || in_array($period['status'], ['open', 'closing'], true)) return null;
        $next = $this->periods->nextPeriod($supplierId, (string) $period['ends_on']);

        return $period['status'] === 'approved' || $this->periods->expiredReopenDeadline((string) $period['ends_on'], $next['ends_on'] ?? null) !== null
            ? self::CLOSED_FOR_GOOD : self::LOCKED;
    }

    /**
     * @param array<string,mixed> $nonprofit podklady výpočtu 504 (`assessment`, `adjustments`)
     * @return list<array{reason:string,line_id:int,document:?string,date:string,account_code:string,amount:float}>
     */
    public function findings(int $supplierId, array $nonprofit): array
    {
        ['id' => $assessmentId, 'period_id' => $periodId, 'result' => $result] = $nonprofit['assessment'];
        $rows = array_column($result['rows'], null, 'id');
        $candidates = $this->candidates($supplierId, $periodId, $rows);
        $period = $candidates === [] ? null : $this->periods->findById($supplierId, $periodId);
        if ($period === null) return [];
        $corrections = CostCorrections::forLines($this->db, $supplierId, array_keys($candidates), $period, false);
        $originals = [];
        foreach (array_keys($candidates) as $line) {
            $original = $corrections->original($line);
            if ($original !== null) $originals[$line] = $original;
        }
        $expected = $this->expected($supplierId, $periodId, $rows, $nonprofit['adjustments'] ?? [], $candidates, $originals);
        $reasons = $changes = [];
        foreach ($candidates as $line => $id) {
            $row = $rows[$id];
            $target = $expected[$line] ?? null;
            if ($target === null) {
                // Kladný řádek bez vazby je běžný náklad; neuznatelnost vynucená účtem nebo dokladem se zadáním nezmění.
                if (($row['amount_cents'] < 0 || isset($originals[$line])) && NonprofitTaxRules::deductibleZeroReason($row) === null) $reasons[$id] = self::UNLINKED;
            } elseif ($row['decision']['deductible_cents'] !== $target['cents']) {
                if ($target['certain']) $changes[$id] = $target;
                else $reasons[$id] = self::PARTIAL;
            }
        }
        $reasons = $this->impact($supplierId, $assessmentId, $rows, $changes, $this->pools($supplierId, $assessmentId, $periodId, $rows, $originals), $result['assessed_result_cents']) + $reasons;

        return $this->described($supplierId, $rows, $reasons);
    }

    /**
     * Důvody prokázaných rozporů podle společného výsledku, ve kterém jsou opravené všechny najednou.
     *
     * @param array<string,array<string,mixed>> $rows
     * @param array<string,array{cents:int,certain:bool,title:?string}> $changes
     * @param list<array{corrections:array<string,int>,costs:?array<string,array{drawn:int,raised:int,base:int}>,raise:int}> $pools
     * @return array<string,string>
     */
    private function impact(int $supplierId, int $assessmentId, array $rows, array $changes, array $pools, int $current): array
    {
        $limited = array_filter($pools, static fn (array $pool): bool => $pool['raise'] > 0);
        if ($changes === [] && $limited === []) return [];
        $affected = [];
        foreach ($limited as $pool) $affected += $pool['corrections'];
        $deductible = $unlinked = $forced = [];
        $known = true;
        foreach ($pools as $pool) {
            if ($pool['raise'] === 0 && array_intersect_key($pool['corrections'], $changes) === []) continue;
            if ($pool['costs'] === null) {
                // Bez omezeného čerpání stačí změnit uznatelnou část opravy; vazby zůstanou a posoudí je J6.
                $known = $known && $pool['raise'] === 0;
                continue;
            }
            // Čerpání se zapíše přímo do uznatelné části nákladu: vazba odpadne a oprava dřívějšího nákladu ji neomezuje.
            foreach ($pool['costs'] as $id => $cost) {
                $deductible[$id] = ['deductible_cents' => max(0, $cost['base'] - $cost['raised'])];
                $unlinked[$id] = true;
            }
        }
        $calculate = fn (array $decisions): ?int => $this->calculation->assessedResult($supplierId, $assessmentId, $decisions, $unlinked);
        $decisions = $deductible;
        foreach ($changes as $id => $target) {
            if (NonprofitTaxRules::deductibleZeroReason($rows[$id]) !== null) {
                $forced[$id] = $target;
                continue;
            }
            $decisions[$id] = ['deductible_cents' => $target['cents']]
                + ($target['title'] !== null && $rows[$id]['decision']['title'] === 'excluded_cost' ? ['title' => $target['title']] : []);
        }
        foreach ($forced as $id => $target) {
            $host = self::substitute($rows, $decisions, $id, $target);
            if ($host === null) $known = false;
            else $decisions[$host] = ['deductible_cents' => ($decisions[$host] ?? $rows[$host]['decision'])['deductible_cents'] + $target['cents']];
        }
        $corrected = $known ? $calculate($decisions) : null;
        $reasons = [];
        if ($corrected === null || $corrected > $current) {
            foreach (array_keys($affected) as $id) $reasons[$id] = $corrected === null ? self::UNKNOWN : self::POOLED;
            foreach (array_keys($changes) as $id) $reasons[$id] = isset($forced[$id]) ? self::FORCED : ($corrected === null ? self::UNKNOWN : self::LOWERED);

            return $reasons;
        }
        foreach (array_keys($changes) as $id) $reasons[$id] = self::DIFFERENT;
        if ($changes !== [] && array_diff_key($affected, $changes) !== [] && ($calculate($deductible) ?? $current) > $current) $reasons += array_fill_keys(array_keys($affected), self::POOLED_OFFSET);

        return $reasons;
    }

    /**
     * Náklad téže činnosti a titulu, na kterém jde dopad opravy spočítat, když ji samotnou J6 jako uznanou nepřijme.
     *
     * @param array<string,array<string,mixed>> $rows
     * @param array<string,array<string,mixed>> $decisions už změněná rozhodnutí
     * @param array{cents:int,certain:bool,title:?string} $target
     */
    private static function substitute(array $rows, array $decisions, string $id, array $target): ?string
    {
        $title = $rows[$id]['decision']['title'] === 'excluded_cost' ? $target['title'] : $rows[$id]['decision']['title'];
        foreach ($rows as $host => $row) {
            if ($row['kind'] === 'expense' && $row['amount_cents'] > 0 && $row['activity_kind_id'] === $rows[$id]['activity_kind_id']
                && $row['decision']['title'] === $title && (int) ($row['fund_exempt_cents'] ?? 0) === 0 && (int) ($row['funded_excluded_cents'] ?? 0) === 0
                && NonprofitTaxRules::deductibleZeroReason($row) === null) {
                $left = ($decisions[$host] ?? $row['decision'])['deductible_cents'] + $target['cents'];
                if ($left >= 0 && $left <= $row['amount_cents']) return (string) $host;
            }
        }

        return null;
    }

    /**
     * Opravy v podkladech: záporné nákladové řádky a storna dřívějších oprav.
     *
     * @param array<string,array<string,mixed>> $rows
     * @return array<int,string> řádek deníku => id řádku J6
     */
    private function candidates(int $supplierId, int $periodId, array $rows): array
    {
        $roles = new AccountingRoleProfile(AccountingFrameworkService::CZ_504);
        $skipped = ['56', '57', $roles->account('reserve.legal.expense'), $roles->account('provision.legal.expense')];
        $costs = [];
        foreach ($rows as $id => $row) {
            if ($row['kind'] !== 'expense' || ($row['line_id'] ?? null) === null || ($row['origin']['type'] ?? null) === 'closing') continue;
            foreach ($skipped as $prefix) if (str_starts_with((string) $row['account_code'], $prefix)) continue 2;
            $costs[(int) $row['line_id']] = (string) $id;
        }
        $out = array_filter($costs, static fn (string $id): bool => $rows[$id]['amount_cents'] < 0);
        $reversals = CostCorrections::reversalCosts($this->db, $supplierId, $periodId);
        $out += array_intersect_key($costs, $reversals);
        // Storno rozdělené společnou alokací vstupuje do podkladů jejími cíli.
        $allocated = array_keys(array_filter($reversals));
        $period = $allocated === [] ? null : $this->periods->findById($supplierId, $periodId);
        if ($period !== null) {
            $corrections = CostCorrections::forLines($this->db, $supplierId, $allocated, $period, false);
            foreach ($allocated as $line) $out += array_intersect_key($costs, array_fill_keys($corrections->assessed($line), true));
        }

        return $out;
    }

    /**
     * Uznatelná část oprav podle původního nákladu (se znaménkem řádku). `certain` = zacházení plyne z původního nákladu, jinak
     * jde jen o jeho poměr.
     *
     * Storno opravuje jeden řádek. Dobropis patří k celému dokladu, u kterého proto platí jen meze: do základu musí aspoň to,
     * co přesahuje dosud neopravenou neuznanou část dokladu, a nejvýš to, co bylo uznané.
     *
     * @param array<string,array<string,mixed>> $rows
     * @param list<array<string,mixed>> $adjustments
     * @param array<int,string> $candidates
     * @param array<int,array<string,mixed>> $originals
     * @return array<int,array{cents:int,certain:bool,title:?string}>
     */
    private function expected(int $supplierId, int $periodId, array $rows, array $adjustments, array $candidates, array $originals): array
    {
        $wanted = [];
        foreach ($originals as $original) foreach ($original['lines'] as $line) $wanted[$line['period_id']]['line:' . $line['line_id']] = true;
        $known = [];
        foreach ($wanted as $period => $ids) {
            $known += $period === $periodId ? self::deductible(array_intersect_key($rows, $ids), $adjustments, true) : $this->prior($supplierId, $period, $ids);
        }
        $out = $notes = [];
        foreach ($originals as $line => $original) {
            $amount = $deductible = 0;
            $title = null;
            $whole = true;
            foreach ($original['lines'] as $item) {
                $source = $known['line:' . $item['line_id']] ?? null;
                if ($source === null) continue 2;
                $deductible += $source[0];
                $amount += $source[1];
                $whole = $whole && ($source[0] === 0 || $source[0] === $source[1]);
                if ($source[0] !== 0) $title ??= $source[2];
            }
            if ($amount === 0) continue;
            $row = $rows[$candidates[$line]];
            $certain = $whole && !str_starts_with((string) $row['account_code'], '551');
            $ratio = $deductible === $amount ? $row['amount_cents'] : (int) round($row['amount_cents'] * $deductible / $amount);
            $out[$line] = ['cents' => $ratio, 'certain' => $certain && ($deductible === 0 || $deductible === $amount), 'title' => $title];
            if (!$certain || $original['basis'] !== CostCorrections::CREDIT_NOTE || $deductible === $amount) continue;
            $key = implode(',', array_column($original['lines'], 'line_id'));
            $notes[$key] ??= ['deductible' => $deductible, 'nondeductible' => $amount - $deductible, 'corrected' => 0, 'comparable' => $original['total_cents'] === $amount, 'lines' => []];
            $notes[$key]['corrected'] = max($notes[$key]['corrected'], $original['corrected_cents']);
            $notes[$key]['lines'][] = $line;
        }
        foreach ($notes as $note) {
            // Společná alokace dělí doklad do činností, neuznaná část celého dokladu se s jejím dílem porovnat nedá.
            if (!$note['comparable']) continue;
            $sum = $entered = 0;
            foreach ($note['lines'] as $line) {
                $sum -= $rows[$candidates[$line]]['amount_cents'];
                $entered -= $rows[$candidates[$line]]['decision']['deductible_cents'];
            }
            // Z dokladu uznaného jen zčásti už něco opravil dřívější rok: co z něj zbylo neuznané, vazby neříkají.
            if ($note['deductible'] !== 0 && $note['corrected'] !== $sum) continue;
            $least = min($sum, max(0, $note['corrected'] - $note['nondeductible']));
            $most = max($least, min($sum, $note['deductible']));
            $move = $entered < $least ? $least - $entered : min(0, $most - $entered);
            if ($note['deductible'] !== 0 && $move === 0) continue;
            // Zadání se mění co nejméně; která z oprav neuznanou část vyčerpala, neříká nic jiného než pořadí.
            rsort($note['lines']);
            foreach ($note['lines'] as $line) {
                $row = $rows[$candidates[$line]];
                $now = -$row['decision']['deductible_cents'];
                $step = $move > 0 ? min($move, -$row['amount_cents'] - $now) : max($move, -$now);
                $move -= $step;
                $out[$line] = ['cents' => -($now + $step), 'certain' => true] + $out[$line];
            }
        }

        return $out;
    }

    /**
     * Uznatelná část a částka nákladů po ručních úpravách přiznání. Letošní náklad se bere tak, jak je zadaný v J6: krácení
     * financováním i roční test se počítají až z celku včetně opravy.
     *
     * @param array<string,array<string,mixed>> $rows
     * @param list<array<string,mixed>> $adjustments
     * @return array<string,array{int,int,?string}> uznatelná část, částka, titul nákladu
     */
    private static function deductible(array $rows, array $adjustments, bool $entered): array
    {
        $out = [];
        foreach ($rows as $id => $row) {
            if ($row['kind'] === 'expense') $out[$id] = [$entered ? $row['decision']['deductible_cents'] : $row['deductible_cents'], $row['amount_cents'], $row['decision']['title'] ?? null];
        }
        foreach ($adjustments as $adjustment) {
            $id = $adjustment['source_id'] ?? null;
            if ($adjustment['kind'] === 'expense_addback' && isset($out[$id])) $out[$id][0] = max(0, $out[$id][0] - $adjustment['amount_cents']);
        }

        return $out;
    }

    /**
     * Náklady dřívějšího období z posledního finálního přiznání, bez něj z potvrzeného posouzení J6.
     *
     * @param array<string,true> $ids
     * @return array<string,array{int,int,?string}>
     */
    private function prior(int $supplierId, int $periodId, array $ids): array
    {
        $period = $this->periods->findById($supplierId, $periodId);
        if ($period === null) return [];
        $final = $this->returns->findLastFinalized($supplierId, (int) $period['fiscal_year'], 'po');
        if ($final !== null) {
            $nonprofit = $final['computed']['podklady']['nonprofit_calculation']['data']['nonprofit'] ?? null;

            // Přiznání mimo výpočet 504 náklady po řádcích nedokládá.
            return $nonprofit === null ? [] : self::deductible(array_intersect_key(array_column($nonprofit['assessment']['result']['rows'], null, 'id'), $ids), $nonprofit['adjustments'] ?? [], false);
        }
        $assessment = $this->assessments->latest($supplierId, $periodId);

        return ($assessment['status'] ?? null) !== 'confirmed' ? []
            : self::deductible($this->funding->rows($assessment, array_map(strval(...), array_keys($ids))), [], false);
    }

    /**
     * Fondy nákladů s opravou dřívějšího nákladu, na které se čerpá ze zdroje krátícího náklad. `raise` = o kolik by šlo čerpat
     * víc, kdyby oprava čistý náklad fondu nesnížila; `costs` = hrazené náklady s čerpáním dnes a po zvýšení, null = krácení
     * závisí na doloženém překryvu nebo na výsledku ročního testu.
     *
     * @param array<string,array<string,mixed>> $rows
     * @param array<int,array<string,mixed>> $originals
     * @return list<array{corrections:array<string,int>,costs:?array<string,array{drawn:int,raised:int,base:int}>,raise:int}>
     */
    private function pools(int $supplierId, int $assessmentId, int $periodId, array $rows, array $originals): array
    {
        $prior = [];
        foreach ($originals as $line => $original) {
            if (!in_array($periodId, array_column($original['lines'], 'period_id'), true) && $rows['line:' . $line]['amount_cents'] < 0) $prior['line:' . $line] = -$rows['line:' . $line]['amount_cents'];
        }
        if ($prior === []) return [];
        $revision = $this->assessments->find($supplierId, $assessmentId);
        $facts = $this->funding->coverageFacts($revision);
        $facts['cost_pools'] = array_filter($facts['cost_pools'], static fn (array $pool): bool => array_intersect_key($prior, array_flip($pool['members'])) !== []);
        if ($facts['links'] === [] || $facts['cost_pools'] === []) return [];
        $links = $remaining = [];
        foreach ($facts['links'] as $link) $links[$link['cost_id']][] = $link;
        foreach ($this->funding->usagePages($revision) as $page) foreach ($page as $usage) $remaining[$usage['anchor']] = $usage['remaining_cents'];
        // Zdroj přijatý v dřívějším období mezi letošními řádky není.
        $sources = $rows + $this->funding->rows($revision, array_values(array_diff(array_unique(array_column($facts['links'], 'source_id')), array_keys($rows))));
        $out = [];
        foreach ($facts['cost_pools'] as $pool) {
            $members = array_flip($pool['members']);
            $net = $used = 0;
            $costs = $anchors = [];
            $computable = true;
            foreach (array_keys($members) as $id) {
                $row = $rows[$id];
                $net += $row['amount_cents'];
                $funded = (int) ($row['fund_exempt_cents'] ?? 0);
                $used += $funded;
                foreach ($links[$id] ?? [] as $link) {
                    $used += $link['amount_cents'];
                    $source = $sources[$link['source_id']] ?? null;
                    // Dar v ročním testu krátí náklad podle výsledku činnosti, který se opravou může změnit.
                    if ($source === null || ($source['decision']['facts']['income_treatment'] ?? null) === 'nonbusiness_activity') $computable = false;
                    elseif (!NonprofitTaxRules::restrictsFundedCost($source['classification']['regime'])) continue;
                    $entered = $row['decision']['deductible_cents'];
                    // Neuznaný náklad čerpání nekrátí, zčásti uznaný podle doloženého překryvu, který se zvýšením čerpání změní.
                    if ($entered !== 0 && $entered !== $row['amount_cents']) $computable = false;
                    $costs[$id] ??= ['drawn' => 0, 'raised' => 0, 'base' => $entered === 0 ? 0 : $row['amount_cents'] - $funded];
                    $costs[$id]['drawn'] += $link['amount_cents'];
                    $anchors[$link['source_id']] = true;
                }
            }
            if ($costs === []) continue;
            $corrections = array_intersect_key($prior, $members);
            $raise = 0;
            if ($net - $used < self::FULL_TOLERANCE_CENTS) {
                foreach (array_keys($anchors) as $anchor) {
                    // Tentýž zbytek zdroje jde vyčerpat jen jednou, i když ho čekají dva fondy.
                    $part = min(array_sum($corrections) - $raise, $remaining[$anchor] ?? 0);
                    $raise += $part;
                    $remaining[$anchor] = ($remaining[$anchor] ?? 0) - $part;
                }
            }
            $left = $raise;
            // Zvýšení se přičte nejdřív uznanému nákladu: jen tam čerpání základ zvyšuje.
            foreach ([true, false] as $deductible) foreach ($costs as $id => $cost) {
                if (($cost['base'] !== 0) !== $deductible) continue;
                $more = min($left, max(0, ($deductible ? $cost['base'] : $rows[$id]['amount_cents']) - $cost['drawn']));
                $costs[$id]['raised'] = $cost['drawn'] + $more;
                $left -= $more;
            }
            $out[] = ['corrections' => $corrections, 'costs' => $computable ? $costs : null, 'raise' => $raise];
        }

        return $out;
    }

    /**
     * @param array<string,array<string,mixed>> $rows
     * @param array<string,string> $reasons
     * @return list<array{reason:string,line_id:int,document:?string,date:string,account_code:string,amount:float}>
     */
    private function described(int $supplierId, array $rows, array $reasons): array
    {
        $documents = [];
        foreach (array_chunk(array_map(static fn (string $id): int => (int) $rows[$id]['line_id'], array_map(strval(...), array_keys($reasons))), 500) as $chunk) {
            $stmt = $this->db->pdo()->prepare("SELECT l.id, COALESCE(NULLIF(e.document_no,''),e.description) AS document, e.entry_date AS entry_date
                FROM journal_entry_lines l JOIN journal_entries e ON e.id=l.entry_id
                WHERE l.supplier_id=? AND l.id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $stmt->execute([$supplierId, ...$chunk]);
            $documents += $stmt->fetchAll(\PDO::FETCH_UNIQUE | \PDO::FETCH_ASSOC);
        }
        $out = [];
        foreach ($reasons as $id => $reason) {
            $line = (int) $rows[$id]['line_id'];
            $out[] = ['reason' => $reason, 'line_id' => $line, 'document' => $documents[$line]['document'] ?? null, 'date' => (string) ($documents[$line]['entry_date'] ?? ''),
                'account_code' => (string) $rows[$id]['account_code'], 'amount' => $rows[$id]['amount_cents'] / 100];
        }

        return $out;
    }
}
