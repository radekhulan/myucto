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
use MyInvoice\Service\Accounting\Funding\CostCoverage;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CorrectedCalculation;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6Correction;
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
    /** Totéž, ale opravit je nutné účet nebo doklad, v posouzení to nejde. */
    public const string FORCED_OFFSET = 'forced_offset';
    /** Oprava omezila čerpání ve fondu, základ ale vyrovnal jiný rozpor. */
    public const string POOLED_OFFSET = 'pooled_offset';
    /** Oprava omezila čerpání ve fondu, dopad na základ ale z účetnictví jednoznačně neplyne. */
    public const string POOLED_UNCLEAR = 'pooled_unclear';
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
        self::FORCED => 'Oprava uznaného nákladu je na daňově neuznatelném účtu nebo dokladu. Základ daně kvůli tomu vychází nižší, nebo to nejde vyloučit. Opravte účet nebo daňovou uznatelnost dokladu, pak v daňovém posouzení načtěte aktuální podklady a znovu ho potvrďte.',
        self::POOLED => 'Oprava nákladu z dřívějšího roku je ve stejném fondu nákladů jako letošní náklad hrazený z dotace nebo daru. Snížila částku, kterou na něj jde čerpat, a základ daně kvůli tomu vychází nižší. V daňovém posouzení ji přesuňte do fondu jiného letošního nákladu téže činnosti, na který se nečerpá, a čerpání doplňte. Není-li takový náklad, zrušte u hrazeného nákladu vazbu na dotaci nebo dar, jako uznatelnou zadejte jen část, kterou dotace nebo dar nepokryje, a zdroj uveďte v jeho doložení.',
        self::UNKNOWN => 'Zadání opravy nákladu neodpovídá původnímu nákladu a program neumí spočítat, jak by základ daně vyšel se správným zadáním. Nižší základ proto nejde vyloučit. V daňovém posouzení nastavte uznatelnou část opravy podle původního nákladu. Je-li oprava nákladu z dřívějšího roku ve fondu nákladu hrazeného z dotace nebo daru, přesuňte ji do fondu jiného letošního nákladu téže činnosti. Není-li takový náklad, zrušte u hrazeného nákladu vazbu na dotaci nebo dar, jako uznatelnou zadejte jen část, kterou dotace nebo dar nepokryje, a zdroj uveďte v jeho doložení.',
        self::DIFFERENT => 'Oprava nákladu má v daňovém posouzení jinou uznatelnou část, než jakou měl původní náklad. Uvedené opravy dohromady základ daně nesnižují, může být ale zbytečně vyšší. Opravte v daňovém posouzení všechny najednou: po opravě jen některých může základ vyjít nižší a přiznání pak nepůjde finalizovat.',
        self::FORCED_OFFSET => 'Oprava uznaného nákladu je na daňově neuznatelném účtu nebo dokladu. Uvedené opravy dohromady základ daně nesnižují, může být ale zbytečně vyšší. Opravte účet nebo daňovou uznatelnost dokladu, pak v daňovém posouzení načtěte aktuální podklady a opravte zároveň i ostatní uvedené opravy: po opravě jen některých může základ vyjít nižší a přiznání pak nepůjde finalizovat.',
        self::POOLED_OFFSET => 'Oprava nákladu z dřívějšího roku je ve stejném fondu nákladů jako letošní náklad hrazený z dotace nebo daru a snížila částku, kterou na něj jde čerpat. Základ daně kvůli tomu teď nižší není jen proto, že ho vyrovnala jiná chybně zadaná oprava. V daňovém posouzení ji přesuňte do fondu jiného letošního nákladu téže činnosti a opravte ji společně s ostatními. Není-li takový náklad, zrušte u hrazeného nákladu vazbu na dotaci nebo dar, jako uznatelnou zadejte jen část, kterou dotace nebo dar nepokryje, a zdroj uveďte v jeho doložení.',
        self::POOLED_UNCLEAR => 'Oprava nákladu z dřívějšího roku je ve stejném fondu nákladů jako letošní náklad hrazený z dotace nebo daru a snížila částku, kterou na něj jde čerpat. Jestli to mění základ daně, program neurčil: záleží na tom, na který náklad nebo kterou jeho část by zbytek dotace nebo daru připadl. Ověřte, zda oprava do tohoto fondu patří. Pokud ne, přesuňte ji v daňovém posouzení do fondu jiného letošního nákladu téže činnosti a čerpání doplňte podle skutečnosti.',
        self::PARTIAL => 'Původní náklad byl daňově uznaný jen zčásti nebo jde o odpis a uznatelná část opravy neodpovídá jeho poměru. Ověřte ji v daňovém posouzení podle toho, které části nákladu se oprava týká.',
        self::UNLINKED => 'Účetnictví neprokazuje, ke kterému nákladu oprava patří nebo jak byl daňově uznaný. Ověřte v daňovém posouzení, že uznatelná část opravy odpovídá původnímu nákladu.',
    ];
    private const string LOCKED = 'Období je uzavřené: nejdřív ho v uzávěrce znovu otevřete, jinak daňové posouzení změnit nejde. U zkontrolovaného období před tím zrušte kontrolu. Je-li uzavřené i následující období, otevřete nejdřív to.';
    private const string CLOSED_FOR_GOOD = 'Období už znovu otevřít nejde, protože je schválené nebo uplynula lhůta pro znovuotevření účetních knih. Daňové posouzení proto v aplikaci změnit nejde.';
    private const string OUTSIDE = 'Opravu řeší přiznání připravené mimo tento výpočet.';
    private const string FAILED = 'Opravy nákladů se nepodařilo zkontrolovat: vazby účetních zápisů nebo dřívější daňové posouzení jsou poškozené. Ověřte ručně, že dobropisy a storna mají v daňovém posouzení stejnou uznatelnou část jako původní náklady, a chybu nahlaste správci aplikace.';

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
        } catch (JointAllocationException|PostingException|TaxReturnException|NonprofitTaxAssessmentException|\UnexpectedValueException|\InvalidArgumentException|\OutOfBoundsException|\JsonException $e) {
            // Poškozená vazba dokladu nebo dřívější posouzení nesmí zabránit načtení přiznání; kontrola ale nesmí svítit jako splněná.
            error_log(sprintf('Kontrola oprav nákladů (supplier %d, období %d) selhala: %s: %s', $supplierId, $periodId, $e::class, $e->getMessage()));

            return [['key' => self::REVIEW, 'severity' => 'warning', 'ok' => false, 'value' => ['reason' => 'check_failed', 'issues' => [ErrorCatalog::lookup(self::FAILED, Locale::current())], 'items' => [], 'period_id' => $periodId]]];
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
            if ($items !== [] && $blocking && $locked === self::CLOSED_FOR_GOOD) $issues[] = ErrorCatalog::lookup(self::OUTSIDE, $locale);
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
        $addbacks = [];
        foreach ($nonprofit['adjustments'] ?? [] as $adjustment) {
            if ($adjustment['kind'] === 'expense_addback') $addbacks[$adjustment['source_id']] = ($addbacks[$adjustment['source_id']] ?? 0) + $adjustment['amount_cents'];
        }
        $pools = $this->pools($supplierId, $assessmentId, $period, $rows, $originals, $changes);
        [$impact, $unclear] = $this->impact($supplierId, $assessmentId, $rows, $changes, $pools, $addbacks, J6CorrectedCalculation::total($result, $addbacks));

        // Tatáž oprava může mít chybnou uznatelnou část, neurčený dopad na čerpání i neprokázané zacházení: hlásí se vše.
        return [...$this->described($supplierId, $rows, $impact), ...$this->described($supplierId, $rows, $unclear), ...$this->described($supplierId, $rows, $reasons)];
    }

    /**
     * Důvody prokázaných rozporů podle společného výsledku, ve kterém jsou opravené všechny najednou, a opravy, u kterých
     * dopad omezeného čerpání určit nejde.
     *
     * @param array<string,array<string,mixed>> $rows
     * @param array<string,array{cents:int,certain:bool,title:?string}> $changes
     * @param array{moved:array<string,true>,drawn:array<string,array<string,int>>,limited:array<string,true>,unclear:array<string,true>} $pools
     * @param array<string,int> $addbacks
     * @return array{array<string,string>,array<string,string>}
     */
    private function impact(int $supplierId, int $assessmentId, array $rows, array $changes, array $pools, array $addbacks, int $current): array
    {
        ['limited' => $limited, 'unclear' => $unclear] = $pools;
        $reasons = $decisions = $forced = [];
        foreach ($changes as $id => $target) {
            if (NonprofitTaxRules::deductibleZeroReason($rows[$id]) !== null) $forced[$id] = true;
            $decisions[$id] = ['deductible_cents' => $target['cents']]
                + ($target['title'] !== null && $rows[$id]['decision']['title'] === 'excluded_cost' ? ['title' => $target['title']] : []);
        }
        $calculate = fn (array $drawn): ?array => $this->calculation->result($supplierId, $assessmentId, new J6Correction($decisions, $forced, $pools['moved'], $drawn), $addbacks);
        $result = $limited === [] ? null : $calculate($pools['drawn']);
        if ($limited !== [] && $result === null) {
            // Vyšší čerpání J6 nepřijme: o jeho dopadu účetnictví nic neříká, uznatelná část oprav se posoudí bez něj.
            $unclear += $limited;
            $limited = [];
        }
        if ($changes !== []) {
            $undrawn = $calculate([]);
            // Omezené čerpání je nález, jen když po opravě zadání výsledek opravdu mění.
            if ($result !== null && $undrawn !== null && $result['cents'] <= $undrawn['cents']) $limited = [];
            $result ??= $undrawn;
        }
        $blocked = $result === null || $result['cents'] > $current;
        if ($blocked || $changes !== []) foreach (array_keys($limited) as $id) $reasons[$id] = $blocked ? self::POOLED : self::POOLED_OFFSET;
        foreach (array_keys($changes) as $id) {
            // Řádek činnosti, která není předmětem daně před opravou ani po ní, základ nemění.
            if (isset($result['out_of_scope'][$id]) && $rows[$id]['classification']['regime'] === 'out_of_scope') continue;
            $reasons[$id] = isset($forced[$id]) ? ($blocked ? self::FORCED : self::FORCED_OFFSET) : (!$blocked ? self::DIFFERENT : ($result === null ? self::UNKNOWN : self::LOWERED));
        }

        return [$reasons, array_fill_keys(array_keys($unclear), self::POOLED_UNCLEAR)];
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
            // Náklad správy SVJ mimo předmět daně je neuznatelný ze zákona, zadání na něm nic nemění.
            if (($row['svj_owner_facts'] ?? null) !== null) continue;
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
        // Storno letošní opravy přebírá její správné zacházení, ne to zadané: posuzuje se až po ní.
        $chained = array_filter($originals, static fn (array $original): bool => array_intersect_key(array_flip(array_column($original['lines'], 'line_id')), $originals) !== []);
        $out = self::targets($rows, $candidates, array_diff_key($originals, $chained), $known);
        foreach ($out as $line => $target) if ($target['certain'] && isset($known['line:' . $line])) $known['line:' . $line][0] = $target['cents'];

        return $out + self::targets($rows, $candidates, $chained, $known);
    }

    /**
     * @param array<string,array<string,mixed>> $rows
     * @param array<int,string> $candidates
     * @param array<int,array<string,mixed>> $originals
     * @param array<string,array{int,int,?string}> $known uznatelná část, částka a titul původních nákladů
     * @return array<int,array{cents:int,certain:bool,title:?string}>
     */
    private static function targets(array $rows, array $candidates, array $originals, array $known): array
    {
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
            return $nonprofit === null ? [] : self::deductible(array_intersect_key(array_column($nonprofit['assessment']['result']['rows'] ?? [], null, 'id'), $ids), $nonprofit['adjustments'] ?? [], false);
        }
        $assessment = $this->assessments->latest($supplierId, $periodId);

        return ($assessment['status'] ?? null) !== 'confirmed' ? []
            : self::deductible($this->funding->rows($assessment, array_map(strval(...), array_keys($ids))), [], false);
    }

    /**
     * Opravy dřívějších nákladů ve fondech letošních nákladů, které jsou vyčerpané do stropu a zdroj má ještě zbytek.
     *
     * Kolik by se bez opravy čerpalo, účetnictví říká jen v jednoznačném případě: ve fondu je jediný hrazený náklad, celý
     * uznaný, v činnosti, která je předmětem daně, bez opravy téhož dokladu, a jediný zdroj, který ho krátí a jehož zbytek
     * nejde použít v jiném takovém fondu. Jen tam jde o `limited` a `drawn` říká, o kolik by se čerpalo víc; jak to náklad
     * krátí, posoudí až J6. Všude jinde záleží na rozdělení zbytku, oprava je proto `unclear` a kontrola nic nedopočítává.
     *
     * Rozhoduje režim zdroje v uloženém výsledku, tedy po ročním testu. Začne-li zdroj náklad krátit až po opravě jiného
     * rozporu, ohlásí omezené čerpání následující kontrola.
     *
     * @param array<string,mixed> $period
     * @param array<string,array<string,mixed>> $rows
     * @param array<int,array<string,mixed>> $originals
     * @param array<string,array{cents:int,certain:bool,title:?string}> $changes
     * @return array{moved:array<string,true>,drawn:array<string,array<string,int>>,limited:array<string,true>,unclear:array<string,true>}
     *     `moved` = opravy, které přepočet přesune mimo fond hrazeného nákladu
     */
    private function pools(int $supplierId, int $assessmentId, array $period, array $rows, array $originals, array $changes): array
    {
        $out = ['moved' => [], 'drawn' => [], 'limited' => [], 'unclear' => []];
        $prior = [];
        foreach ($originals as $line => $original) {
            if (!in_array((int) $period['id'], array_column($original['lines'], 'period_id'), true) && $rows['line:' . $line]['amount_cents'] < 0) $prior['line:' . $line] = -$rows['line:' . $line]['amount_cents'];
        }
        if ($prior === []) return $out;
        $revision = $this->assessments->find($supplierId, $assessmentId);
        $facts = $this->funding->coverageFacts($revision);
        $links = $used = $lines = $remaining = $pools = [];
        foreach ($facts['links'] as $link) {
            $links[$link['cost_id']][] = $link['source_id'];
            $used[$link['cost_id']] = ($used[$link['cost_id']] ?? 0) + $link['amount_cents'];
        }
        foreach ($facts['cost_pools'] as $pool) {
            if (array_intersect_key($prior, array_flip($pool['members'])) === [] || array_intersect_key($links, array_flip($pool['members'])) === []) continue;
            $pools[] = $pool['members'];
            foreach ($pool['members'] as $id) if ($rows[$id]['amount_cents'] > 0) $lines[] = (int) $rows[$id]['line_id'];
        }
        if ($pools === []) return $out;
        // Strop fondu ubírá i čerpání ostatních modulů, ať náklad krátí, nebo ne ({@see J6FundingCapacity}).
        foreach ($rows as $row) {
            $release = $row['fund_release'] ?? null;
            if (is_array($release) && ($release['mode'] ?? null) === 'capital' && $release['cost_line_id'] !== null) $used['line:' . $release['cost_line_id']] = ($used['line:' . $release['cost_line_id']] ?? 0) + $row['amount_cents'];
        }
        $corrections = CostCorrections::forLines($this->db, $supplierId, $lines, $period, false);
        foreach ($this->outside($supplierId, $lines, $corrections) as $line => $cents) $used['line:' . $line] = ($used['line:' . $line] ?? 0) + $cents;
        // Zdroj z dřívějšího období mezi letošními řádky není, jeho režim nese dřívější posouzení.
        $sources = $rows + $this->funding->rows($revision, array_values(array_diff(array_unique(array_column($facts['links'], 'source_id')), array_keys($rows))));
        foreach ($this->funding->usagePages($revision) as $page) foreach ($page as $usage) $remaining[$usage['anchor']] = $usage['remaining_cents'];
        $full = $shared = [];
        foreach ($pools as $members) {
            $own = array_intersect_key($prior, array_flip($members));
            $out['moved'] += array_fill_keys(array_keys($own), true);
            $net = 0;
            foreach ($members as $id) $net += $rows[$id]['amount_cents'] - ($used[$id] ?? 0);
            if ($net >= self::FULL_TOLERANCE_CENTS) continue;
            $funded = array_intersect_key($links, array_flip($members));
            $options = $open = [];
            foreach ($funded as $id => $anchors) foreach (array_unique($anchors) as $source) {
                // Režim je v uloženém výsledku vždy konečný, nevyřešený výpočet J6 odmítne. Kdyby chyběl, zdroj se nevynechá.
                $regime = $sources[$source]['classification']['regime'] ?? null;
                if (($remaining[$source] ?? 0) <= 0 || ($regime !== null && !NonprofitTaxRules::restrictsFundedCost($regime))) continue;
                $open[$source] = true;
                // Vyšší čerpání nic nezmění, když náklad uznatelnou část nemá nebo ji už celou kryje.
                $deductible = $changes[$id]['cents'] ?? $rows[$id]['decision']['deductible_cents'];
                if ($deductible === (int) ($rows[$id]['funded_excluded_cents'] ?? 0) || $rows[$id]['amount_cents'] <= ($used[$id] ?? 0)) continue;
                $options[] = ['source' => $source, 'cost' => $id, 'certain' => $regime !== null && $deductible === $rows[$id]['amount_cents']
                    && $rows[$id]['classification']['regime'] !== 'out_of_scope' && !$corrections->of((int) $rows[$id]['line_id'])['corrected']];
            }
            foreach (array_keys($open) as $source) $shared[$source] = ($shared[$source] ?? 0) + 1;
            if ($options !== []) $full[] = [$own, count($funded) === 1 && count($options) === 1, $options[0]];
        }
        foreach ($full as [$own, $single, $option]) {
            ['source' => $source, 'cost' => $id] = $option;
            $certain = $single && $option['certain'] && $shared[$source] === 1;
            $out[$certain ? 'limited' : 'unclear'] += array_fill_keys(array_keys($own), true);
            if ($certain) $out['drawn'][$source][$id] = min(array_sum($own), $remaining[$source], $rows[$id]['amount_cents'] - ($used[$id] ?? 0));
        }

        return $out;
    }

    /**
     * Krytí mimo výsledek J6. Přímé krytí stornovaného nákladu a storna storna neplatí, stejně jako ve stropu fondu
     * ({@see J6FundingCapacity}); o stavu ke konci období rozhoduje {@see CostCorrections::of()}.
     *
     * @param list<int> $lines
     * @return array<int,int> řádek nákladu => haléře
     */
    private function outside(int $supplierId, array $lines, CostCorrections $corrections): array
    {
        $direct = array_values(array_filter($lines, static function (int $line) use ($corrections): bool {
            $state = $corrections->of($line);

            return !$state['reversed'] && !$state['restored'];
        }));

        return (new CostCoverage($this->db))->outsideAssessment($supplierId, $lines, $direct);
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
