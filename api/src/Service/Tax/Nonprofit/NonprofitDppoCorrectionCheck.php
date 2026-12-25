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
use MyInvoice\Service\Accounting\Closing\AccrualDeferralService;
use MyInvoice\Service\Accounting\Closing\ClosingSourceId;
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
 * Mimo kontrolu jsou rezervy a opravné položky, aktivace, změna stavu zásob a uzávěrkové zápisy včetně časového rozlišení: na straně Dal mají
 * zůstatek běžně a původní náklad nemají.
 */
final readonly class NonprofitDppoCorrectionCheck
{
    /** Uznatelnost opravy neodpovídá původnímu nákladu a prokázané rozpory dohromady snižují základ. */
    public const string LOWERED = 'lowered';
    /** Totéž, ale opravu na nedaňovém účtu nebo dokladu J6 jako uznanou nepřijme. */
    public const string FORCED = 'forced';
    /** Dopad rozporu výpočet J6 neurčil, nižší základ vyloučit nejde. */
    public const string UNKNOWN = 'unknown';
    /** Uznatelnost opravy neodpovídá původnímu nákladu, prokázané rozpory ale dohromady základ nesnižují. */
    public const string DIFFERENT = 'different';
    /** Totéž, ale opravit je nutné účet nebo doklad, v posouzení to nejde. */
    public const string FORCED_OFFSET = 'forced_offset';
    /** Oprava dřívějšího nákladu ve fondu letošního nákladu omezila čerpání: kolik se opravdu použilo, účetnictví neříká. */
    public const string POOLED = 'pooled';
    /** Původní náklad byl uznaný jen zčásti nebo jde o odpis: poměr posoudí účetní. */
    public const string PARTIAL = 'partial';
    /** Původní náklad nebo jeho zacházení účetnictví neprokazuje. */
    public const string UNLINKED = 'unlinked';

    public const string BLOCKED = 'cost_corrections';
    public const string REVIEW = 'cost_corrections_review';
    public const array BLOCKING = [self::LOWERED, self::FORCED, self::UNKNOWN];

    /** Čerpání o méně než korunu pod stropem fondu je čerpání do stropu: částky vazeb se zadávají i v celých korunách. */
    private const int FULL_TOLERANCE_CENTS = 100;

    /** @var array<string,string> důvod => co s nálezem udělat */
    private const array MESSAGES = [
        self::LOWERED => 'Oprava nákladu má v daňovém posouzení jinou uznatelnou část, než jakou měl původní náklad, a základ daně kvůli uvedeným opravám vychází nižší. Nastavte u všech v daňovém posouzení uznatelnou část podle původního nákladu a posouzení znovu potvrďte. Odmítne-li posouzení opravenou část, protože je oprava nákladu z dřívějšího roku ve fondu nákladu hrazeného z dotace nebo daru, přesuňte ji nejdřív do fondu jiného letošního nákladu téže činnosti. Není-li takový náklad, zrušte u hrazeného nákladu vazbu na dotaci nebo dar (fond nákladů ponechte), jako uznatelnou zadejte jen část, kterou nepokryje dotace nebo nezdaněný dar, a zdroj uveďte v jeho doložení. Použitou část zdroje pak další rok znovu nečerpejte.',
        self::FORCED => 'Oprava uznaného nákladu je na daňově neuznatelném účtu nebo dokladu. Základ daně kvůli tomu vychází nižší, nebo to nejde vyloučit. Opravte účet nebo daňovou uznatelnost dokladu, pak v daňovém posouzení načtěte aktuální podklady a znovu ho potvrďte.',
        self::UNKNOWN => 'Zadání opravy nákladu neodpovídá původnímu nákladu a program neumí spočítat, jak by základ daně vyšel se správným zadáním. Nižší základ proto nejde vyloučit. V daňovém posouzení nastavte uznatelnou část opravy podle původního nákladu. Je-li oprava nákladu z dřívějšího roku ve fondu nákladu hrazeného z dotace nebo daru, přesuňte ji do fondu jiného letošního nákladu téže činnosti. Není-li takový náklad, zrušte u hrazeného nákladu vazbu na dotaci nebo dar (fond nákladů ponechte), jako uznatelnou zadejte jen část, kterou nepokryje dotace nebo nezdaněný dar, a zdroj uveďte v jeho doložení. Použitou část zdroje pak další rok znovu nečerpejte.',
        self::DIFFERENT => 'Oprava nákladu má v daňovém posouzení jinou uznatelnou část, než jakou měl původní náklad. Uvedené opravy dohromady základ daně nesnižují, může být ale zbytečně vyšší. Opravte v daňovém posouzení všechny najednou: po opravě jen některých může základ vyjít nižší a přiznání pak nepůjde finalizovat. Odmítne-li posouzení opravenou část, protože je oprava nákladu z dřívějšího roku ve fondu nákladu hrazeného z dotace nebo daru, přesuňte ji nejdřív do fondu jiného letošního nákladu téže činnosti. Není-li takový náklad, zrušte u hrazeného nákladu vazbu na dotaci nebo dar (fond nákladů ponechte), jako uznatelnou zadejte jen část, kterou nepokryje dotace nebo nezdaněný dar, a zdroj uveďte v jeho doložení. Použitou část zdroje pak další rok znovu nečerpejte.',
        self::FORCED_OFFSET => 'Oprava uznaného nákladu je na daňově neuznatelném účtu nebo dokladu. Uvedené opravy dohromady základ daně nesnižují, může být ale zbytečně vyšší. Opravte účet nebo daňovou uznatelnost dokladu, pak v daňovém posouzení načtěte aktuální podklady a opravte zároveň i ostatní uvedené opravy: po opravě jen některých může základ vyjít nižší a přiznání pak nepůjde finalizovat.',
        self::POOLED => 'Oprava nákladu z dřívějšího roku je ve stejném fondu nákladů jako letošní náklad hrazený z dotace nebo daru a snížila částku, kterou na něj jde čerpat. Ověřte, kolik se z dotace nebo daru na tento náklad opravdu použilo. Bylo-li to víc, než kolik je zadáno, přesuňte opravu v daňovém posouzení do fondu jiného letošního nákladu téže činnosti a čerpání doplňte podle skutečnosti. Není-li takový náklad, zrušte u hrazeného nákladu vazbu na dotaci nebo dar (fond nákladů ponechte), jako uznatelnou zadejte jen část, kterou nepokryje dotace nebo nezdaněný dar, a zdroj uveďte v jeho doložení. Použitou část zdroje pak další rok znovu nečerpejte. Je-li zadané čerpání správné, například protože se oprava započetla proti letošní platbě, základ daně se nemění: posouzení můžete ponechat, nebo jen přesuňte opravu a čerpání neměňte.',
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
            $messages = array_map(static fn (string $message): string => ErrorCatalog::lookup($message, $locale), array_intersect_key(self::MESSAGES, array_flip(array_column($items, 'reason'))));
            $issues = array_values($messages);
            // Každá oprava nese svou hlášku, jinak by nešlo poznat, co opravit u které.
            foreach ($items as &$item) $item['issue'] = $messages[$item['reason']];
            unset($item);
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
        $reasons = $this->withoutDeferrals($supplierId, $rows, $originals, $reasons);
        $addbacks = [];
        foreach ($nonprofit['adjustments'] ?? [] as $adjustment) {
            if ($adjustment['kind'] === 'expense_addback') $addbacks[$adjustment['source_id']] = ($addbacks[$adjustment['source_id']] ?? 0) + $adjustment['amount_cents'];
        }
        $pools = $this->pools($supplierId, $assessmentId, $period, $rows, $originals);
        $impact = $this->impact($supplierId, $assessmentId, $rows, $changes, $pools['moved'], $addbacks, J6CorrectedCalculation::total($result, $addbacks));

        // Tatáž oprava může mít chybnou uznatelnou část, omezené čerpání i neprokázané zacházení: hlásí se vše.
        return [...$this->described($supplierId, $rows, $impact), ...$this->described($supplierId, $rows, array_fill_keys(array_keys($pools['limited']), self::POOLED)),
            ...$this->described($supplierId, $rows, $reasons)];
    }

    /**
     * Důvody prokázaných rozporů podle společného výsledku, ve kterém jsou opravené všechny najednou. Čerpání se nemění.
     *
     * @param array<string,array<string,mixed>> $rows
     * @param array<string,array{cents:int,certain:bool,title:?string}> $changes
     * @param array<string,true> $moved
     * @param array<string,int> $addbacks
     * @return array<string,string>
     */
    private function impact(int $supplierId, int $assessmentId, array $rows, array $changes, array $moved, array $addbacks, int $current): array
    {
        if ($changes === []) return [];
        $reasons = $decisions = $forced = [];
        foreach ($changes as $id => $target) {
            if (NonprofitTaxRules::deductibleZeroReason($rows[$id]) !== null) $forced[$id] = true;
            $decisions[$id] = ['deductible_cents' => $target['cents']]
                + ($target['title'] !== null && $rows[$id]['decision']['title'] === 'excluded_cost' ? ['title' => $target['title']] : []);
        }
        $result = $this->calculation->result($supplierId, $assessmentId, new J6Correction($decisions, $forced, $moved), $addbacks);
        $blocked = $result === null || $result['cents'] > $current;
        foreach (array_keys($changes) as $id) {
            // Řádek činnosti, která není předmětem daně před opravou ani po ní, základ nemění.
            if (isset($result['out_of_scope'][$id]) && $rows[$id]['classification']['regime'] === 'out_of_scope') continue;
            $reasons[$id] = isset($forced[$id]) ? ($blocked ? self::FORCED : self::FORCED_OFFSET) : (!$blocked ? self::DIFFERENT : ($result === null ? self::UNKNOWN : self::LOWERED));
        }

        return $reasons;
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
            if ($row['kind'] !== 'expense' || ($row['line_id'] ?? null) === null || self::closing($row['origin'] ?? [])) continue;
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
     * Zápis uzávěrky. Rozpuštění odloženého nákladu je letošní náklad, u odloženého dobropisu tedy oprava, a posuzuje se dál.
     *
     * @param array<string,mixed> $origin
     */
    private static function closing(array $origin): bool
    {
        return in_array($origin['type'] ?? null, AccrualDeferralService::CLOSING_SOURCE_TYPES, true)
            && !($origin['type'] === 'prepaid_expense_accrual' && (int) ($origin['id'] ?? 0) >= ClosingSourceId::PREPAID_EXPENSE_RELEASE_BASE);
    }

    /**
     * Bez ručních odkladů nákladu na příští období (MD 381; účet 382 výkaz 504 nemá), které účtuje i asistent uzávěrky, a jejich storen:
     * opravou nákladu nejsou. Protiúčet se hledá u původního řádku, protože společná alokace ho v zápisu nemá, a jen ve stejné
     * dvojici. Musí pokrýt všechny snížené náklady a jiný protiúčet (třeba 389 nebo 321) být nesmí, jinak nejde poznat, ke kterému
     * náklad patří.
     *
     * Ruční rozpuštění odloženého dobropisu má tytéž účty i strany, a proto se nevypíše. Odklad na jiném účtu se jen vypíše
     * k ověření, stejně jako storno loňského nákladu.
     *
     * @param array<string,array<string,mixed>> $rows
     * @param array<int,array<string,mixed>> $originals
     * @param array<string,string> $reasons
     * @return array<string,string>
     */
    private function withoutDeferrals(int $supplierId, array $rows, array $originals, array $reasons): array
    {
        $manual = [];
        foreach ($reasons as $id => $reason) {
            if ($rows[$id]['amount_cents'] < 0 && isset($originals[(int) $rows[$id]['line_id']])) continue;
            if ($reason === self::UNLINKED && ($rows[$id]['origin']['type'] ?? null) === 'manual') $manual[(int) ($rows[$id]['origin']['line_id'] ?? $rows[$id]['line_id'])][] = $id;
        }
        foreach (array_chunk(array_keys($manual), 500) as $lines) {
            // Částka na straně odkladu, tedy proti sníženému nákladu; na jeho straně je záporná.
            $amount = "IF((l.side='debit')=(l.is_red_storno=0),-1,1)*IF((d.side='debit')=(d.is_red_storno=0),d.amount,-d.amount)";
            $stmt = $this->db->pdo()->prepare("SELECT l.id FROM journal_entry_lines l
                STRAIGHT_JOIN journal_entry_lines d FORCE INDEX (idx_jel_supplier_entry_pair) ON d.supplier_id=l.supplier_id AND d.entry_id=l.entry_id AND d.pair_no<=>l.pair_no
                STRAIGHT_JOIN chart_of_accounts a ON a.id=d.account_id
                WHERE l.supplier_id=? AND l.id IN (" . implode(',', array_fill(0, count($lines), '?')) . ") GROUP BY l.id
                HAVING SUM(IF(a.account_code LIKE '381%',GREATEST($amount,0),0))>=SUM(IF(a.account_code LIKE '5%',GREATEST(-($amount),0),0))
                    AND SUM(a.account_code NOT LIKE '381%' AND a.account_code NOT LIKE '5%')=0");
            $stmt->execute([$supplierId, ...$lines]);
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $line) $reasons = array_diff_key($reasons, array_flip($manual[(int) $line]));
        }

        return $reasons;
    }

    /**
     * Uznatelná část oprav podle původního nákladu (se znaménkem řádku). `certain` = zacházení plyne z původního nákladu, jinak
     * jde jen o jeho poměr.
     *
     * Storno opravuje jeden řádek. Dobropis patří k řádkům dokladu ve stejné činnosti, jinak k celému dokladu. Jsou-li uznané
     * jen některé, platí meze: do základu musí aspoň to, co přesahuje jejich neuznanou část (u celého neuznaného dokladu její
     * dosud neopravený zbytek), a nejvýš to, co bylo uznané.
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
        foreach ($out as $line => $target) if ($target['certain'] && isset($known['line:' . $line])) $known['line:' . $line] = [$target['cents'], $known['line:' . $line][1], $target['title'] ?? $known['line:' . $line][2], $known['line:' . $line][3]];

        return $out + self::targets($rows, $candidates, $chained, $known);
    }

    /**
     * @param array<string,array<string,mixed>> $rows
     * @param array<int,string> $candidates
     * @param array<int,array<string,mixed>> $originals
     * @param array<string,array{int,int,?string,string}> $known uznatelná část, částka, titul a činnost původních nákladů
     * @return array<int,array{cents:int,certain:bool,title:?string}>
     */
    private static function targets(array $rows, array $candidates, array $originals, array $known): array
    {
        $out = $notes = $same = $credited = [];
        $lines = array_map(static fn (array $original): array => array_column($original['lines'], 'account_code', 'line_id'), $originals);
        // Dobropis opravuje řádky dokladu ve stejné činnosti. Je-li na ně moc velký, členění mu neodpovídá a platí celý doklad.
        foreach ($originals as $line => $original) {
            if ($original['basis'] !== CostCorrections::CREDIT_NOTE || !$original['standing']) continue;
            $activity = self::activity($rows[$candidates[$line]]);
            $matched = array_filter($lines[$line], static fn (int $id): bool => ($known["line:$id"][3] ?? $activity) === $activity, ARRAY_FILTER_USE_KEY);
            if ($matched === []) continue;
            $same[$line] = $matched;
            $key = implode(',', array_keys($matched));
            $credited[$key] ??= array_sum(array_map(static fn (int $id): int => $known["line:$id"][1] ?? 0, array_keys($matched)));
            $credited[$key] += $rows[$candidates[$line]]['amount_cents'];
        }
        $same = array_filter($same, static fn (array $matched): bool => $credited[implode(',', array_keys($matched))] >= 0);
        $lines = array_replace($lines, $same);
        foreach ($originals as $line => $original) {
            $amount = $deductible = 0;
            $title = null;
            $whole = true;
            $accounts = [];
            foreach ($lines[$line] as $id => $account) {
                $source = $known["line:$id"] ?? null;
                if ($source === null) continue 2;
                $deductible += $source[0];
                $amount += $source[1];
                $whole = $whole && ($source[0] === 0 || $source[0] === $source[1]);
                if ($source[0] === 0) continue;
                $title ??= $source[2];
                $accounts[$account] = true;
            }
            if ($amount === 0) continue;
            $row = $rows[$candidates[$line]];
            $certain = $whole && !str_starts_with((string) $row['account_code'], '551');
            $ratio = $deductible === $amount ? $row['amount_cents'] : (int) round($row['amount_cents'] * $deductible / $amount);
            $out[$line] = ['cents' => $ratio, 'certain' => $certain && ($deductible === 0 || $deductible === $amount), 'title' => $title];
            if (!$certain || $original['basis'] !== CostCorrections::CREDIT_NOTE || $deductible === $amount) continue;
            // Zrušený dobropis zčásti uznaného dokladu nic neopravuje, meze pro něj neplatí.
            if ($deductible !== 0 && !$original['standing']) continue;
            // Dosavadní opravy jsou známé jen za celý doklad, s dílem činnosti nebo alokace se porovnat nedají.
            if ($original['total_cents'] !== $amount && ($deductible === 0 || !isset($same[$line]))) continue;
            $key = implode(',', array_keys($lines[$line]));
            $notes[$key] ??= ['deductible' => $deductible, 'nondeductible' => $amount - $deductible, 'corrected' => 0, 'lines' => []];
            $notes[$key]['corrected'] = max($notes[$key]['corrected'], $original['corrected_cents']);
            // Částka připadne nejdřív řádku, u kterého uznatelnost změnit jde a který má účet uznané části dokladu.
            $notes[$key]['lines'][$line] = (NonprofitTaxRules::deductibleZeroReason($row) === null ? 2 : 0) + (isset($accounts[$row['account_code']]) ? 1 : 0);
        }
        foreach ($notes as $note) {
            $sum = $entered = 0;
            foreach (array_keys($note['lines']) as $line) {
                $sum -= $rows[$candidates[$line]]['amount_cents'];
                $entered -= $rows[$candidates[$line]]['decision']['deductible_cents'];
            }
            // Co z neuznané části zčásti uznaného dokladu vyčerpal dřívější rok, vazby neříkají; víc než celá zbýt nemohla.
            $least = min($sum, max(0, ($note['deductible'] !== 0 ? $sum : $note['corrected']) - $note['nondeductible']));
            $most = max($least, min($sum, $note['deductible']));
            $move = $entered < $least ? $least - $entered : min(0, $most - $entered);
            if ($note['deductible'] !== 0 && $move === 0) continue;
            // Zadání se mění co nejméně; která z oprav neuznanou část vyčerpala, neříká nic jiného než pořadí.
            $order = array_keys($note['lines']);
            usort($order, static fn (int $a, int $b): int => ($move < 0 ? -1 : 1) * ($note['lines'][$b] <=> $note['lines'][$a]) ?: $b <=> $a);
            foreach ($order as $line) {
                $row = $rows[$candidates[$line]];
                $now = -$row['decision']['deductible_cents'];
                $step = $move > 0 ? min($move, -$row['amount_cents'] - $now) : max($move, -$now);
                $move -= $step;
                $out[$line] = ['cents' => -($now + $step), 'certain' => true] + $out[$line];
            }
        }

        return $out;
    }

    /** Činnost řádku J6 podle členění: hlavní nebo hospodářská a její druh. @param array<string,mixed> $row */
    private static function activity(array $row): string
    {
        return ($row['activity'] ?? '') . '|' . ($row['activity_kind_id'] ?? '');
    }

    /**
     * Uznatelná část a částka nákladů po ručních úpravách přiznání. Letošní náklad se bere tak, jak je zadaný v J6: krácení
     * financováním i roční test se počítají až z celku včetně opravy.
     *
     * @param array<string,array<string,mixed>> $rows
     * @param list<array<string,mixed>> $adjustments
     * @return array<string,array{int,int,?string,string}> uznatelná část, částka, titul a činnost nákladu
     */
    private static function deductible(array $rows, array $adjustments, bool $entered): array
    {
        $out = [];
        foreach ($rows as $id => $row) {
            if ($row['kind'] === 'expense') $out[$id] = [$entered ? $row['decision']['deductible_cents'] : $row['deductible_cents'], $row['amount_cents'], $row['decision']['title'] ?? null, self::activity($row)];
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
     * Opravy dřívějších nákladů ve fondech hrazených letošních nákladů. `limited` = fond je vyčerpaný do stropu, hrazený
     * náklad má po všech kráceních ještě uznatelnou část a některý zdroj, který náklady krátí, má zbytek.
     *
     * Snížení základu to neprokazuje: stejná čísla dá náklad, na který se použilo víc, než strop dovolil zadat, i náklad,
     * u kterého se oprava započetla proti platbě a víc se nepoužilo (§ 25 odst. 1 písm. i) ZDP). Kontrola proto jen upozorní
     * a možné čerpání nedopočítává.
     *
     * Fond bez čerpání se nevypisuje: oprava, která strop snížila na nulu, vypadá stejně jako oprava správně přesunutá do
     * fondu nákladu, na který se nečerpá.
     *
     * @param array<string,mixed> $period
     * @param array<string,array<string,mixed>> $rows
     * @param array<int,array<string,mixed>> $originals
     * @return array{moved:array<string,true>,limited:array<string,true>} `moved` = opravy, které přepočet přesune mimo fond
     *     hrazeného nákladu, protože jejich správnou uznatelnou část by v něm J6 nepřijal
     */
    private function pools(int $supplierId, int $assessmentId, array $period, array $rows, array $originals): array
    {
        $out = ['moved' => [], 'limited' => []];
        $prior = [];
        foreach ($originals as $line => $original) {
            if (!in_array((int) $period['id'], array_column($original['lines'], 'period_id'), true) && $rows['line:' . $line]['amount_cents'] < 0) $prior['line:' . $line] = true;
        }
        if ($prior === []) return $out;
        $revision = $this->assessments->find($supplierId, $assessmentId);
        $facts = $this->funding->coverageFacts($revision);
        $pools = array_values(array_filter(array_column($facts['cost_pools'], 'members'), static fn (array $members): bool => array_intersect_key($prior, array_flip($members)) !== []));
        if ($pools === []) return $out;
        $used = [];
        foreach ($facts['links'] as $link) $used[$link['cost_id']] = ($used[$link['cost_id']] ?? 0) + $link['amount_cents'];
        // Strop fondu ubírá i čerpání ostatních modulů, ať náklad krátí, nebo ne ({@see J6FundingCapacity}).
        foreach ($rows as $row) {
            $release = $row['fund_release'] ?? null;
            if (is_array($release) && ($release['mode'] ?? null) === 'capital' && $release['cost_line_id'] !== null) $used['line:' . $release['cost_line_id']] = ($used['line:' . $release['cost_line_id']] ?? 0) + $row['amount_cents'];
        }
        $lines = [];
        foreach ($pools as $members) foreach ($members as $id) if ($rows[$id]['amount_cents'] > 0) $lines[] = (int) $rows[$id]['line_id'];
        foreach ($this->outside($supplierId, $lines, $period) as $line => $cents) $used['line:' . $line] = ($used['line:' . $line] ?? 0) + $cents;
        $full = [];
        foreach ($pools as $members) {
            $funded = array_filter($members, static fn (string $id): bool => ($used[$id] ?? 0) > 0);
            $own = array_intersect_key($prior, array_flip($members));
            $out['moved'] += $own;
            $net = 0;
            foreach ($members as $id) $net += $rows[$id]['amount_cents'] - ($used[$id] ?? 0);
            if ($net < self::FULL_TOLERANCE_CENTS && array_any($funded, static fn (string $id): bool => $rows[$id]['deductible_cents'] > 0)) $full += $own;
        }
        if ($full !== [] && $this->restrictingRemainder($revision, $rows)) $out['limited'] = $full;

        return $out;
    }

    /**
     * Má některý zdroj letošního posouzení, který náklady krátí, nepoužitý zbytek? Letošní zdroj bez vazby má zbytek celý.
     * Rozhoduje režim v uloženém výsledku, tedy po ročním testu. Zúčtování modulu fondů je použité celé a zdroj z dřívějšího
     * období bez vazby v letošním posouzení není.
     *
     * @param array<string,mixed> $revision
     * @param array<string,array<string,mixed>> $rows
     */
    private function restrictingRemainder(array $revision, array $rows): bool
    {
        $drawn = $open = [];
        foreach ($this->funding->usagePages($revision) as $page) foreach ($page as $usage) {
            $drawn[$usage['member_id']] = true;
            if ($usage['remaining_cents'] > 0) $open[$usage['member_id']] = true;
        }
        foreach (array_diff_key($rows, $drawn) as $id => $row) {
            if ($row['kind'] === 'revenue' && $row['amount_cents'] > 0 && in_array($row['decision']['title'] ?? null, NonprofitTaxRules::FUNDING_SOURCE_TITLES, true)
                && NonprofitTaxRules::fundingSourceOwned($row)) $open[$id] = true;
        }
        // Zdroj z dřívějšího období mezi letošními řádky není, jeho režim nese dřívější posouzení.
        $sources = array_intersect_key($rows, $open) + $this->funding->rows($revision, array_map(strval(...), array_keys(array_diff_key($open, $rows))));

        return array_any($sources, static fn (array $row): bool => NonprofitTaxRules::restrictsFundedCost($row['classification']['regime']));
    }

    /**
     * Krytí mimo výsledek J6. Přímé krytí stornovaného nákladu a storna storna neplatí, stejně jako ve stropu fondu
     * ({@see J6FundingCapacity}); o stavu ke konci období rozhoduje {@see CostCorrections::of()}.
     *
     * @param list<int> $lines
     * @param array<string,mixed> $period
     * @return array<int,int> řádek nákladu => haléře
     */
    private function outside(int $supplierId, array $lines, array $period): array
    {
        $corrections = CostCorrections::forLines($this->db, $supplierId, $lines, $period, false);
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
