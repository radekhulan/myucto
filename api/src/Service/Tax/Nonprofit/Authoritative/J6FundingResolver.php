<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;

/**
 * Vyhodnocení financování a ročního testu činností nad pracovním úložištěm J6.
 * Veškeré mezivýsledky jsou dočasné tabulky téže instance úložiště.
 */
final readonly class J6FundingResolver
{
    private const string ID = 'VARCHAR(160) CHARACTER SET ascii COLLATE ascii_bin NOT NULL';
    private const string CODE = 'VARCHAR(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL';
    private const string JSON = 'LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL';
    private const string KIND = 'VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL';

    /** Neutrální režim zúčtování, které převezme výsledek testu přijetí ({@see deferReceiptTests()}): krácení neomezuje. */
    private const string RECEIPT_TEST = 'receipt_test';
    private const string MIXED_POOL = 'Spojení zdrojů s odlišnou činností nebo právním režimem vyžaduje samostatné posouzení.';

    public function __construct(private J6WorkingStore $store) {}

    /**
     * Zúčtování daru, která převezmou výsledek ročního testu přijetí v tomtéž posouzení (zúčtování => přijetí,
     * J6AuthoritativeCalculator::receiptTestReference()). Jako zdroj financování se chovají stejně jako přímý dar v testu
     * (`pending`), za který rozhoduje činnost a skupina přijetí ({@see testDependentLinksSql()}): činnost přijetí je rodičem
     * činnosti financovaného nákladu, u nákladu téže činnosti včetně smyčky do sebe, která vede na podmíněné řešení
     * kruhové závislosti s krácením v testu ({@see resolveConditionalCycle()}). Zúčtování převezme režim přijetí hned po
     * jeho vyřešení ({@see takeOverReceiptRegimes()}). Uvedený výsledek testu u zúčtování (`receipt.regime`) proto dává
     * totéž co neuvedený.
     * Volá se před {@see prepare()}; bez volání žádné zúčtování výsledek testu nepřebírá.
     *
     * @param array<string,string> $releases zúčtování => přijetí
     */
    public function deferReceiptTests(array $releases): void
    {
        $this->receiptTakeoverTable();
        $insert = $this->store->prepare('INSERT INTO {receipt_takeover}(release_id,receipt_id) VALUES(?,?)');
        foreach ($releases as $release => $receipt) $insert->execute([(string) $release, $receipt]);
        $this->store->exec("UPDATE {sources} s JOIN {receipt_takeover} t ON t.release_id=s.source_id
            SET s.regime='" . self::RECEIPT_TEST . "' WHERE s.current_row=1");
    }

    private function receiptTakeoverTable(): void
    {
        $id = self::ID;
        $this->store->exec("CREATE TEMPORARY TABLE IF NOT EXISTS {receipt_takeover} (release_id $id PRIMARY KEY, receipt_id $id) ENGINE=InnoDB");
    }

    /**
     * Čerpání modulu fondů na náklad (`fund_release.mode` = `capital`, `cost_line_id`), jehož režim určí teprve roční test
     * tohoto posouzení: čerpání v testu (`pending`) a čerpání s přijetím v testu ({@see deferReceiptTests()}). Krátí náklad
     * (§ 25 odst. 1 písm. i) ZDP) ve stejném pořadí jako vazba financování z přímého daru v testu: je hranou činností
     * ({@see testDependentLinksSql()}), náklad jiné činnosti se krátí před jejím testem, náklad téže činnosti přes podmíněné
     * řešení kruhové závislosti. Krácení v testu počítá {@see testCostSql()} stejně jako výpočet po testu
     * (J6AuthoritativeCalculator::exemptFundedCost: uznatelná část nejvýše náklad bez čerpání). Volá se před {@see prepare()}.
     *
     * @param array<string,array{cost:string, amount:int, base:int}> $releases čerpání => náklad, částka čerpání a náklad
     *        bez čerpání známého předem
     */
    public function deferCapitalReleases(array $releases): void
    {
        $this->capitalTables();
        $link = $this->store->prepare('INSERT INTO {capital_links}(release_id,cost_id,amount_cents) VALUES(?,?,?)');
        $cost = $this->store->prepare('INSERT IGNORE INTO {capital_costs}(cost_id,base_cents) VALUES(?,?)');
        foreach ($releases as $release => $item) {
            $link->execute([(string) $release, $item['cost'], $item['amount']]);
            $cost->execute([$item['cost'], $item['base']]);
        }
    }

    private function capitalTables(): void
    {
        $id = self::ID;
        $this->store->exec("CREATE TEMPORARY TABLE IF NOT EXISTS {capital_links} (release_id $id PRIMARY KEY, cost_id $id,
            amount_cents BIGINT NOT NULL, KEY ix_j6_capital_cost(cost_id,release_id)) ENGINE=InnoDB");
        $this->store->exec("CREATE TEMPORARY TABLE IF NOT EXISTS {capital_costs} (cost_id $id PRIMARY KEY, base_cents BIGINT NOT NULL) ENGINE=InnoDB");
    }

    private function label(): string
    {
        return J6WorkingStore::LABEL;
    }

    /**
     * Bez financování ($hasFunding = false) zůstanou fondy a vazby prázdné: resolver pak řeší jen roční test činností
     * s čerpáním modulu fondů v testu ({@see deferCapitalReleases()}).
     */
    public function prepare(bool $hasFunding): void
    {
        $id = self::ID;
        $kind = self::KIND;
        $json = self::JSON;
        $this->store->exec("CREATE TEMPORARY TABLE {resolved_pools} (
            pool_kind $kind,
            anchor $id,
            amount_cents BIGINT NOT NULL,
            deductible_cents BIGINT NOT NULL,
            prior_drawdown_cents BIGINT NOT NULL DEFAULT 0,
            payload_json $json CHECK(JSON_VALID(payload_json)),
            PRIMARY KEY(pool_kind,anchor)
        ) ENGINE=InnoDB");
        $this->store->exec("CREATE TEMPORARY TABLE {resolved_pool_members} (
            pool_kind $kind,
            anchor $id,
            member_id $id,
            PRIMARY KEY(pool_kind,anchor,member_id),
            UNIQUE KEY uq_j6_resolved_kind(pool_kind,member_id),
            KEY ix_j6_resolved_member(member_id,pool_kind,anchor)
        ) ENGINE=InnoDB");
        $this->store->exec("CREATE TEMPORARY TABLE {funding_link_eval} (
            source_anchor $id,
            cost_id $id,
            cost_anchor $id,
            amount_cents BIGINT NOT NULL CHECK(amount_cents>0),
            overlap_cents BIGINT NOT NULL CHECK(overlap_cents>=0),
            max_overlap_cents BIGINT NOT NULL,
            payload_json $json CHECK(JSON_VALID(payload_json)),
            PRIMARY KEY(source_anchor,cost_id),
            KEY ix_j6_eval_cost(cost_id,source_anchor),
            KEY ix_j6_eval_pool(cost_anchor,source_anchor,cost_id)
        ) ENGINE=InnoDB");
        if (!$hasFunding) return;
        $this->declaredPools();
        $this->implicitPools();
        $this->history();
        $this->links();
        $this->capacities();
    }

    /**
     * Storno čerpání modulu fondů se s čerpáním vyrovná ve výnosech, v ročním testu i v krácení nákladu, jen když mají stejný titul, zařazení
     * a skupinu činnosti. U ručního zúčtování to hlídá fond příjmů ({@see assertPoolComposition()}), tady fond být nemůže. Podklad nenese
     * číslo stornované události, každé storno proto musí mít ve shodné skupině svoje čerpání téže částky, zdroje a nákladu; ze dvou takových
     * čerpání s různým rozhodnutím smí být storno posouzené podle kteréhokoli. Způsob zdanění zúčtování, které teprve převezme výsledek testu přijetí
     * ({@see deferReceiptTests()}), je prozatímní a neporovnává se. Volá se před krácením nákladů, jen pro nové posouzení: storno s jiným titulem
     * než dar a dotace procházelo i dřív a uložené posouzení ho může mít.
     */
    public function assertCapitalReversals(): void
    {
        $reversal = NonprofitTaxRules::capitalReversalSql('s.row_json');
        $unmatched = $this->store->scalar("SELECT MAX(CASE WHEN c.reversal THEN c.source_id END) AS reversal_id
            FROM (SELECT s.source_id,s.title,s.regime,CASE WHEN s.regime='" . self::RECEIPT_TEST . "' THEN '' ELSE s.method END AS method,
                    s.activity_kind_id,s.group_id,ABS(s.amount_cents) AS amount_cents,$reversal AS reversal,
                    COALESCE(JSON_VALUE(s.row_json,'$.fund_release.capital_source_id'),'') AS capital_source_id,
                    COALESCE(JSON_VALUE(s.row_json,'$.fund_release.cost_line_id'),'') AS cost_line_id
                FROM {sources} s WHERE s.current_row=1 AND s.kind='revenue' AND JSON_VALUE(s.row_json,'$.fund_release.mode')='capital') c
            GROUP BY c.capital_source_id,c.cost_line_id,c.amount_cents,c.title,c.regime,c.method,c.activity_kind_id,c.group_id
            HAVING SUM(c.reversal)*2>COUNT(*) ORDER BY reversal_id LIMIT 1");
        if ($unmatched !== false) throw NonprofitTaxAssessmentException::capitalReversalMismatch((string) $unmatched);
    }

    /**
     * Uznatelné části vazeb na náklad dohromady nesmějí převýšit jeho uznatelnou část ani to, co z něj zbude po čerpání modulu fondů. Součet
     * platí stejně jako mez jednotlivé vazby v {@see links()}: před ročním testem a pro každou činnost. Počítá se zdroj, který náklad krátí,
     * i ten, o kterém teprve rozhodne test, ať rozhodne jakkoli. Fond nákladů s opravou jako celek se
     * neomezuje. Opravy hlídá {@see J6CostCorrectionGuard::assertCorrectedCosts()}, dolní mez {@see NonprofitTaxRules::cumulativeFundingOverlap()} a {@see assertResolvedOverlap()}.
     * Volá se po {@see prepare()}, jen pro nové posouzení.
     */
    public function assertOverlapInput(): void
    {
        $exceeded = $this->store->stream("SELECT s.source_id,s.row_json,s.amount_cents,s.deductible_cents,e.overlap_cents,
                LEAST(s.deductible_cents,COALESCE(k.left_cents,s.deductible_cents)) AS max_cents
            FROM (SELECT l.cost_id,SUM(l.overlap_cents) AS overlap_cents FROM {funding_link_eval} l JOIN {sources} src ON src.source_id=l.source_anchor
                WHERE src.regime IN (" . NonprofitTaxRules::costRestrictingRegimesSql() . ",'pending','" . self::RECEIPT_TEST . "') GROUP BY l.cost_id) e
            JOIN {sources} s ON s.source_id=e.cost_id
            LEFT JOIN (SELECT c.cost_id,b.base_cents-SUM(c.amount_cents) AS left_cents FROM {capital_links} c JOIN {capital_costs} b ON b.cost_id=c.cost_id
                GROUP BY c.cost_id,b.base_cents) k ON k.cost_id=e.cost_id
            WHERE e.overlap_cents>LEAST(s.deductible_cents,COALESCE(k.left_cents,s.deductible_cents)) ORDER BY s.source_id LIMIT 1", [], 'source_id');
        foreach ($exceeded as $cost) {
            $row = json_decode($cost['row_json'], true, flags: JSON_THROW_ON_ERROR);
            $deductible = (int) $cost['deductible_cents'];
            // Čerpání modulu fondů známé předem uznatelnou část už snížilo; uživatel zná částku ze svého rozhodnutí.
            $known = (int) ($row['fund_exempt_cents'] ?? 0);
            if ($known > 0 && $deductible === (int) $cost['amount_cents'] - $known) $deductible = (int) ($row['decision']['deductible_cents'] ?? $deductible);
            $capital = $deductible - (int) $cost['max_cents'];
            throw NonprofitTaxAssessmentException::fundingOverlapExceeded((string) $cost['source_id'], (int) $cost['overlap_cents'] + $capital, $deductible, $capital);
        }
    }

    /**
     * Uznatelná část nákladu, která zbude po čerpání modulu fondů a po financování, nesmí převýšit to, co z nákladu nezaplatily zdroje osvobozené nebo mimo předmět daně.
     * Neuznatelnou část nákladu ubírá nejdřív modul fondů (J6AuthoritativeCalculator::exemptFundedCost), vazbám tak zbude jen zbytek.
     * {@see NonprofitTaxRules::cumulativeFundingOverlap()} čerpání modulu fondů nezná. Počítají se jen zdroje a čerpání, které podle výsledku
     * testu náklad opravdu krátí: předem by se odmítlo i správné zadání s čerpáním, které vyjde zdanitelné a jinak zadat nejde.
     * Náklad, na který čerpají všechny vazby a modul fondů dohromady víc než 100 %, se vynechá: přípustnou část nemá a v obou cestách potvrzení
     * ho odmítne {@see \MyInvoice\Service\Tax\Nonprofit\J6FundingCapacity}. Ta sčítá všechna čerpání bez ohledu na režim, proto je stejně sčítá i tato podmínka;
     * počítat jen krátící by u zdanitelného čerpání vedlo k mezi, která odporuje {@see assertOverlapInput()}.
     * Volá se z {@see resolveActivities()} po ročním testu, jen pro nové posouzení; výsledek nemění. Nechá tabulku {resolved_capital} pro
     * {@see J6CostCorrectionGuard::assertCorrectedCosts()}.
     */
    public function assertResolvedOverlap(): void
    {
        $this->materializeCapital('resolved_capital');
        $restricts = 'src.regime IN (' . NonprofitTaxRules::costRestrictingRegimesSql() . ')';
        $short = $this->store->stream("SELECT c.* FROM (SELECT s.source_id,s.amount_cents,s.deductible_cents,e.amount_cents AS funded_cents,e.overlap_cents,
                    e.drawn_cents+COALESCE(m.drawn_cents,0) AS drawn_cents,
                    s.amount_cents-COALESCE(CAST(JSON_VALUE(s.row_json,'$.fund_exempt_cents') AS SIGNED),0)-COALESCE(k.funded_cents,0) AS left_cents
                FROM (SELECT l.cost_id,SUM(l.amount_cents) AS drawn_cents,SUM(CASE WHEN $restricts THEN l.amount_cents ELSE 0 END) AS amount_cents,
                        SUM(CASE WHEN $restricts THEN l.overlap_cents ELSE 0 END) AS overlap_cents
                    FROM {funding_link_eval} l JOIN {sources} src ON src.source_id=l.source_anchor GROUP BY l.cost_id) e
                JOIN {sources} s ON s.source_id=e.cost_id
                LEFT JOIN {resolved_capital} k ON k.cost_id=e.cost_id
                LEFT JOIN (" . self::capitalDrawnSql() . ") m ON m.cost_id=e.cost_id) c
            WHERE c.drawn_cents<=c.amount_cents AND c.funded_cents-c.overlap_cents>c.left_cents-LEAST(c.deductible_cents,c.left_cents)
            ORDER BY c.source_id LIMIT 1", [], 'source_id');
        foreach ($short as $cost) {
            $left = (int) $cost['left_cents'];
            throw NonprofitTaxAssessmentException::fundingOverlapShort((string) $cost['source_id'], (int) $cost['overlap_cents'],
                (int) $cost['funded_cents'] - $left + min((int) $cost['deductible_cents'], $left), (int) $cost['amount_cents'] - $left);
        }
    }

    /** Čerpání modulu fondů na náklady po odečtení storen, bez ohledu na režim zdroje: cost_id, drawn_cents. */
    public static function capitalDrawnSql(): string
    {
        return "SELECT CAST(CONCAT('line:',JSON_VALUE(r.row_json,'$.fund_release.cost_line_id')) AS CHAR(160) CHARACTER SET ascii) COLLATE ascii_bin AS cost_id,
                SUM(r.amount_cents) AS drawn_cents FROM {sources} r
            WHERE r.current_row=1 AND r.kind='revenue' AND JSON_VALUE(r.row_json,'$.fund_release.mode')='capital' GROUP BY 1";
    }

    /** @param ?\Closure():void $beforePools kontrola zadání, když je znám výsledek testu a náklady samostatně vyhověly, před kontrolou fondů jako celku */
    public function resolveActivities(?\Closure $beforePools = null): int
    {
        $id = self::ID;
        $this->receiptTakeoverTable();
        $this->capitalTables();
        $this->store->exec("CREATE TEMPORARY TABLE {activity_nodes} (
            activity_kind_id $id PRIMARY KEY,
            resolved TINYINT NOT NULL DEFAULT 0 CHECK(resolved IN (0,1))
        ) ENGINE=InnoDB");
        $this->store->exec("INSERT INTO {activity_nodes}(activity_kind_id)
            SELECT DISTINCT activity_kind_id FROM {sources} WHERE current_row=1 AND regime='pending'");
        $this->store->exec("CREATE TEMPORARY TABLE {activity_edges} (
            parent_activity $id,
            child_activity $id,
            PRIMARY KEY(parent_activity,child_activity),
            KEY ix_j6_edges_child(child_activity,parent_activity)
        ) ENGINE=InnoDB");
        $this->store->exec("INSERT IGNORE INTO {activity_edges}(parent_activity,child_activity)
            SELECT d.activity_kind_id,cost.activity_kind_id
            FROM (" . $this->testDependentLinksSql() . ") d JOIN {sources} cost ON cost.source_id=d.cost_id AND cost.current_row=1
            WHERE cost.regime='pending' AND cost.deductible_cents<>0");
        $this->store->exec("CREATE TEMPORARY TABLE {activity_group_results} (
            group_id {$this->label()} PRIMARY KEY,
            activity_kind_id $id,
            cohort {$this->label()},
            revenue_cents BIGINT NOT NULL,
            cost_cents BIGINT NOT NULL,
            regime VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(regime IN ('subject','out_of_scope')),
            contribution_cents BIGINT NOT NULL
        ) ENGINE=InnoDB");
        $groups = 0;
        $markResolved = $this->store->prepare('UPDATE {activity_nodes} SET resolved=1 WHERE activity_kind_id=?');
        while (($unresolved = (int) $this->store->scalar('SELECT COUNT(*) FROM {activity_nodes} WHERE resolved=0')) > 0) {
            $activity = $this->store->scalar("SELECT n.activity_kind_id FROM {activity_nodes} n WHERE n.resolved=0
                AND NOT EXISTS(SELECT 1 FROM {activity_edges} e JOIN {activity_nodes} p ON p.activity_kind_id=e.parent_activity
                    WHERE e.child_activity=n.activity_kind_id AND p.resolved=0)
                ORDER BY n.activity_kind_id LIMIT 1");
            if (!is_string($activity)) {
                // Po vyřešení kruhové závislosti se pokračuje činnostmi, které na ní závisejí; kruh bez postupu = posouzení.
                $groups += $this->resolveConditionalCycle();
                if ((int) $this->store->scalar('SELECT COUNT(*) FROM {activity_nodes} WHERE resolved=0') >= $unresolved) $this->cycleReview();
                continue;
            }
            $groups += $this->resolveActivity($activity);
            $markResolved->execute([$activity]);
            $this->takeOverReceiptRegimes();
        }
        $this->takeOverReceiptRegimes();
        // Každá skupina v testu dostane výsledek s celou svou činností (test činnosti i kruhová závislost řeší všechny
        // skupiny činnosti, {@see resolveConditionalCycle()}). Skupina bez výsledku je pojistka proti chybě sestavení:
        // samostatné posouzení, ne chybějící výsledek při sestavení řádků.
        if ($this->store->scalar("SELECT 1 FROM {sources} s LEFT JOIN {activity_group_results} g ON g.group_id=s.group_id
            WHERE s.current_row=1 AND s.regime='pending' AND g.group_id IS NULL LIMIT 1") !== false) {
            $this->review('Roční test činnosti nedal výsledek všem skupinám a vyžaduje samostatné posouzení.');
        }
        if ($this->store->scalar("SELECT 1 FROM {sources} WHERE current_row=1 AND regime='" . self::RECEIPT_TEST . "' LIMIT 1") !== false) {
            throw new \UnexpectedValueException('J6 activity result of fund receipt is missing.');
        }
        $this->assertRevenuePoolRegimes();
        $this->resolvedFunding($beforePools);
        return $groups;
    }

    /**
     * Krácení nákladů ze zdrojů, jejichž režim určí teprve roční test tohoto posouzení: vazba financování z přímého daru
     * v testu (`pending`) a ze zúčtování s přijetím v testu ({@see deferReceiptTests()}), za které rozhoduje činnost
     * a skupina přijetí, a čerpání modulu fondů na náklad v testu nebo s přijetím v testu ({@see deferCapitalReleases()}).
     * Jediné místo pro závislosti činností i pro skupiny kruhové závislosti, aby se všechny cesty chovaly stejně (včetně
     * nákladu téže činnosti). Sloupce: cost_id, activity_kind_id a group_id rozhodující činnosti.
     */
    private function testDependentLinksSql(): string
    {
        return "SELECT e.cost_id,src.activity_kind_id,src.group_id
                FROM {funding_link_eval} e JOIN {sources} src ON src.source_id=e.source_anchor
                WHERE src.current_row=1 AND src.kind='revenue' AND src.regime='pending'
            UNION ALL
            SELECT e.cost_id,r.activity_kind_id,r.group_id
                FROM {funding_link_eval} e JOIN {receipt_takeover} t ON t.release_id=e.source_anchor
                JOIN {sources} r ON r.source_id=t.receipt_id AND r.current_row=1
                WHERE r.regime='pending'
            UNION ALL
            SELECT c.cost_id,src.activity_kind_id,src.group_id
                FROM {capital_links} c JOIN {sources} src ON src.source_id=c.release_id
                WHERE src.current_row=1 AND src.regime='pending'
            UNION ALL
            SELECT c.cost_id,r.activity_kind_id,r.group_id
                FROM {capital_links} c JOIN {receipt_takeover} t ON t.release_id=c.release_id
                JOIN {sources} r ON r.source_id=t.receipt_id AND r.current_row=1
                WHERE r.regime='pending'";
    }

    /**
     * Čerpání modulu fondů na náklad, jehož zdroj má teď režim krátící náklad ({@see NonprofitTaxRules::COST_RESTRICTING_REGIMES}):
     * náklad => součet čerpání a náklad bez čerpání známého předem.
     */
    private function materializeCapital(string $table): void
    {
        $id = self::ID;
        $this->store->dropTable($table);
        $this->store->exec("CREATE TEMPORARY TABLE {" . $table . "} (cost_id $id PRIMARY KEY, base_cents BIGINT NOT NULL, funded_cents BIGINT NOT NULL) ENGINE=InnoDB");
        $this->store->exec("INSERT INTO {" . $table . "}(cost_id,base_cents,funded_cents)
            SELECT c.cost_id,b.base_cents,SUM(c.amount_cents)
            FROM {capital_links} c JOIN {capital_costs} b ON b.cost_id=c.cost_id
            JOIN {sources} src ON src.source_id=c.release_id AND src.current_row=1
            WHERE src.regime IN (" . NonprofitTaxRules::costRestrictingRegimesSql() . ") GROUP BY c.cost_id,b.base_cents");
    }

    /**
     * Uznatelná část nákladu `s` v ročním testu: krácení čerpáním modulu fondů `k` ({@see materializeCapital()}, uznatelná
     * část nejvýše náklad bez čerpání jako J6AuthoritativeCalculator::exemptFundedCost) a překryvem vazeb financování `x`.
     * Výpočet po testu (krácení čerpáním v J6AuthoritativeCalculator::applyLateFunded, překryv ve {@see finalRows()}) dává
     * pro týž režim zdrojů touž částku. Čerpání nad náklad odmítne výpočet předem (J6AuthoritativeCalculator), krácení čerpáním proto nemění
     * znaménko. Čerpání spolu s překryvem financování ale náklad přesáhnout může: v testu se pak náklad počítá nulou (nesmí
     * činnosti přidat přebytek) a po testu takový stav odmítne J6AuthoritativeCalculator::applyLateFunded, pokud náklad
     * zůstane uznatelný (v kruhu i mimo něj stejně).
     */
    private static function testCostSql(): string
    {
        $cost = "CASE WHEN k.cost_id IS NULL OR ABS(s.deductible_cents)<=ABS(k.base_cents-k.funded_cents) THEN s.deductible_cents
                    ELSE k.base_cents-k.funded_cents END - COALESCE(x.excluded_cents,0)";
        return "CASE WHEN s.kind<>'expense' THEN 0 WHEN k.cost_id IS NOT NULL AND SIGN($cost)=-SIGN(s.deductible_cents) THEN 0
            ELSE $cost END";
    }

    /**
     * Zúčtování s přijetím v testu ({@see deferReceiptTests()}) převezme režim přijetí, jakmile je přijetí vyřešené
     * (po každé činnosti i po každém předpokladu kruhové závislosti), aby krátilo náklad činností řešených později.
     */
    private function takeOverReceiptRegimes(): void
    {
        $this->store->exec("UPDATE {sources} s JOIN {receipt_takeover} t ON t.release_id=s.source_id
            JOIN {sources} r ON r.source_id=t.receipt_id AND r.current_row=1
            SET s.regime=r.regime WHERE s.current_row=1 AND r.regime IN ('subject','out_of_scope')");
    }

    public function activityRows(): iterable
    {
        $rows = $this->store->stream('SELECT group_id,activity_kind_id,cohort,revenue_cents,cost_cents,regime,contribution_cents
            FROM {activity_group_results}', [], 'group_id');
        foreach ($rows as $row) {
            yield ['group' => $row['group_id'], 'activity_kind_id' => $row['activity_kind_id'], 'cohort' => $row['cohort'],
                'revenue_cents' => (int) $row['revenue_cents'], 'cost_cents' => (int) $row['cost_cents'],
                'regime' => $row['regime'], 'contribution_cents' => (int) $row['contribution_cents']];
        }
    }

    public function externalAdjustmentRows(): iterable
    {
        $rows = $this->store->stream("SELECT anchor,payload_json,prior_drawdown_cents,amount_cents
            FROM {resolved_pools} WHERE pool_kind='revenue' AND amount_cents-prior_drawdown_cents<0", [], 'anchor');
        foreach ($rows as $row) {
            $payload = json_decode($row['payload_json'], true, flags: JSON_THROW_ON_ERROR);
            $review = $payload['prior_period_review'];
            yield ['evidence' => $review['evidence'], 'legal_basis' => $review['legal_basis'],
                'adjustment_cents' => $review['adjustment_cents'], 'funding_anchor' => $row['anchor'],
                'prior_drawdown_cents' => (int) $row['prior_drawdown_cents'], 'net_source_cents' => (int) $row['amount_cents'],
                'included_in_bridge' => false];
        }
    }

    public function finalRows(): iterable
    {
        $this->materializeExclusions('final_exclusions');
        $rows = $this->store->stream('SELECT s.source_id,s.row_json,s.regime AS stored_regime,s.method AS stored_method,
                g.regime AS group_regime,COALESCE(x.excluded_cents,0) AS funded_excluded_cents
            FROM {sources} s
            LEFT JOIN {activity_group_results} g ON g.group_id=s.group_id
            LEFT JOIN {final_exclusions} x ON x.cost_id=s.source_id
            WHERE s.current_row=1', [], 'source_id');
        foreach ($rows as $stored) {
            $row = json_decode($stored['row_json'], true, flags: JSON_THROW_ON_ERROR);
            $regime = $stored['stored_regime'] === 'pending' ? $stored['group_regime'] : $stored['stored_regime'];
            if (!is_string($regime)) throw new \UnexpectedValueException('J6 activity result is missing.');
            // Výnosy roční test přepíše už v pracovní tabulce, proto se porovnává s původním
            // zařazením řádku: každý řádek vyřešený testem dostane konečný způsob zdanění.
            $original = $row['classification']['regime'] ?? null;
            $row['classification']['regime'] = $regime;
            if ($original !== $regime) {
                $row['classification']['method'] = $regime === 'subject' ? 'return' : 'none';
            }
            $excluded = (int) $stored['funded_excluded_cents'];
            $row['funded_excluded_cents'] = $excluded;
            if ($row['kind'] === 'expense') {
                $row['deductible_cents'] = $regime === 'out_of_scope' ? 0
                    : ($row['amount_cents'] <=> 0) * (abs($row['deductible_cents']) - abs($excluded));
            }
            yield $row;
        }
    }

    /** Nejvýše tolik id v jednom dotazu {@see resolvedRegimes()} (zúčtování a čerpání posouzení může být hodně). */
    public const int REGIME_BATCH = J6InBatch::SIZE;

    /**
     * Konečný režim vybraných zdrojových řádků po ročním testu činnosti (čerpání fondu, které krátí náklad až podle testu,
     * a přijetí, jehož výsledek testu převezme zúčtování). Po dávkách `$batch` id.
     *
     * @param list<string> $sourceIds
     * @return array<string,string>
     */
    public function resolvedRegimes(array $sourceIds, int $batch = self::REGIME_BATCH): array
    {
        $out = [];
        foreach (J6InBatch::chunks($sourceIds, $batch) as $ids) {
            $marks = J6InBatch::marks($ids);
            foreach ($this->store->stream("SELECT s.source_id, CASE WHEN s.regime='pending' THEN g.regime ELSE s.regime END AS regime
                FROM {sources} s LEFT JOIN {activity_group_results} g ON g.group_id=s.group_id
                WHERE s.current_row=1 AND s.source_id IN ($marks)", $ids, 'source_id') as $row) {
                if (!is_string($row['regime'])) throw new \UnexpectedValueException('J6 activity result is missing.');
                $out[(string) $row['source_id']] = $row['regime'];
            }
        }
        return $out;
    }

    public function usageRows(): iterable
    {
        $id = self::ID;
        $this->store->dropTable('usage_draw');
        $this->store->exec("CREATE TEMPORARY TABLE {usage_draw} (source_anchor $id PRIMARY KEY) ENGINE=InnoDB
            SELECT source_anchor,SUM(amount_cents) AS drawdown_cents FROM {funding_link_eval} GROUP BY source_anchor");
        $this->store->dropTable('usage_members');
        $this->store->exec("CREATE TEMPORARY TABLE {usage_members} (pool_kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            anchor $id, PRIMARY KEY(pool_kind,anchor)) ENGINE=InnoDB
            SELECT pool_kind,anchor,COUNT(*) AS member_count FROM {resolved_pool_members} GROUP BY pool_kind,anchor");
        $rows = $this->store->stream("SELECT p.anchor,m.member_id,p.amount_cents AS net_source_cents,p.prior_drawdown_cents,
                COALESCE(u.drawdown_cents,0) AS drawdown_cents,
                p.amount_cents-p.prior_drawdown_cents-COALESCE(u.drawdown_cents,0) AS remaining_cents
            FROM {resolved_pools} p JOIN {resolved_pool_members} m ON m.pool_kind=p.pool_kind AND m.anchor=p.anchor
            LEFT JOIN {usage_draw} u ON u.source_anchor=p.anchor
            JOIN {usage_members} c ON c.pool_kind=p.pool_kind AND c.anchor=p.anchor
            WHERE p.pool_kind='revenue' AND (u.drawdown_cents IS NOT NULL OR p.prior_drawdown_cents<>0 OR c.member_count>1)",
            [], 'anchor,member_id');
        foreach ($rows as $row) {
            $row = ['anchor' => $row['anchor'], 'member_id' => $row['member_id'],
                'net_source_cents' => (int) $row['net_source_cents'], 'prior_drawdown_cents' => (int) $row['prior_drawdown_cents'],
                'drawdown_cents' => (int) $row['drawdown_cents'], 'remaining_cents' => (int) $row['remaining_cents']];
            $row['usage_record_hash'] = NonprofitTaxRules::hash(['domain' => 'J6FUNDINGUSAGE2', 'row' => $row]);
            yield $row;
        }
    }

    private function declaredPools(): void
    {
        $rows = $this->store->stream("SELECT p.pool_kind,p.anchor,p.payload_json,a.member_count,a.source_count,a.anchor_count,
                a.valid_anchor_count,a.negative_count,a.unowned_count,a.eligible_count,a.current_count,a.activity_count,a.title_count,
                a.amount_cents,a.deductible_cents
            FROM {funding_pools} p JOIN (
                SELECT p.pool_kind,p.anchor,
                    COUNT(m.member_id) AS member_count,
                    COALESCE(SUM(s.source_id IS NOT NULL),0) AS source_count,
                    COALESCE(SUM(m.member_id=p.anchor),0) AS anchor_count,
                    COALESCE(SUM(p.pool_kind='revenue' AND s.funding_owner=0),0) AS unowned_count,
                    COALESCE(SUM(m.member_id=p.anchor AND s.source_id IS NOT NULL AND s.amount_cents>0),0) AS valid_anchor_count,
                    COALESCE(SUM(s.amount_cents<0),0) AS negative_count,
                    COALESCE(SUM(CASE WHEN p.pool_kind='expense' THEN s.kind='expense'
                        ELSE s.kind='revenue' AND s.title IN ('gift','public_operating_grant','public_investment_grant') END),0) AS eligible_count,
                    COALESCE(SUM(s.current_row=1 OR s.reference_current=1),0) AS current_count,
                    COUNT(DISTINCT s.activity_kind_id) AS activity_count,
                    COUNT(DISTINCT CASE WHEN p.pool_kind='revenue' THEN s.title END) AS title_count,
                    COALESCE(SUM(s.amount_cents),0) AS amount_cents,
                    COALESCE(SUM(s.deductible_cents),0) AS deductible_cents
                FROM {funding_pools} p
                LEFT JOIN {funding_members} m ON m.pool_kind=p.pool_kind AND m.anchor=p.anchor
                LEFT JOIN {sources} s ON s.source_id=m.member_id
                GROUP BY p.pool_kind,p.anchor
            ) a ON a.pool_kind=p.pool_kind AND a.anchor=p.anchor", [], 'pool_kind,anchor');
        $insertPool = $this->store->prepare('INSERT INTO {resolved_pools}(pool_kind,anchor,amount_cents,deductible_cents,payload_json) VALUES(?,?,?,?,?)');
        foreach ($rows as $row) {
            $payload = json_decode($row['payload_json'], true, flags: JSON_THROW_ON_ERROR);
            NonprofitTaxRules::evidence($payload['evidence'] ?? null);
            self::assertPoolComposition($row);
            $insertPool->execute([$row['pool_kind'], $row['anchor'], (int) $row['amount_cents'],
                (int) $row['deductible_cents'], $row['payload_json']]);
        }
        $this->assertRevenuePoolRegimes();
        $this->store->exec('INSERT INTO {resolved_pool_members}(pool_kind,anchor,member_id)
            SELECT pool_kind,anchor,member_id FROM {funding_members}');
    }

    /**
     * Složení fondu ze souhrnu jeho členů ({@see declaredPools()}): totéž pravidlo a tytéž chyby má výpočet i uložení
     * fondu k období. Kotvou je kladný řádek. Jen fond nákladů smí být složený ze samých záporných řádků: dokládá, že tyto opravy
     * nepatří k nákladu, na který se letos čerpá. Doložení fondu a shodu režimů ({@see assertPoolRegimes()}) kontroluje volající zvlášť.
     *
     * @param array<string,mixed> $row
     */
    public static function assertPoolComposition(array $row): void
    {
        $count = (int) $row['member_count'];
        if ((int) $row['unowned_count'] !== 0) NonprofitTaxRules::fundingSourceNotOwned();
        $correctionsOnly = $row['pool_kind'] === 'expense' && (int) $row['negative_count'] === $count;
        if ($count === 0 || (int) $row['anchor_count'] !== 1 || ((int) $row['valid_anchor_count'] !== 1 && !$correctionsOnly)) {
            self::review('Financování vyžaduje jednoznačný původní kladný řádek a doložené členy včetně oprav.');
        }
        if ((int) $row['source_count'] !== $count || (int) $row['eligible_count'] !== $count) {
            NonprofitTaxRules::invalid('Fond financování nemá jednoznačný původní kladný řádek a doložené členy včetně oprav.');
        }
        if ((int) $row['current_count'] !== $count) {
            self::review('Historický zdroj financování nemá aktuálně ověřený účetní podklad.');
        }
        if ((int) $row['activity_count'] !== 1 || ($row['pool_kind'] === 'revenue' && (int) $row['title_count'] !== 1)) {
            self::review(self::MIXED_POOL);
        }
    }

    /** Členové fondu příjmů smějí mít nejvýš jeden právní režim; zástupný režim zúčtování v testu se nepočítá. */
    public static function assertPoolRegimes(int $distinct): void
    {
        if ($distinct > 1) self::review(self::MIXED_POOL);
    }

    /**
     * Členové fondu příjmů musí mít týž právní režim: fond krátí financované náklady podle režimu kotvy
     * ({@see resolvedFunding()}). Zúčtování s přijetím v ročním testu ({@see deferReceiptTests()}) má před testem jen
     * zástupný režim a porovná se až s převzatým výsledkem: kontrola běží při sestavení fondů a znovu po převzetí.
     */
    private function assertRevenuePoolRegimes(): void
    {
        self::assertPoolRegimes((int) $this->store->scalar("SELECT COUNT(DISTINCT s.regime) FROM {funding_members} m
            JOIN {sources} s ON s.source_id=m.member_id
            WHERE m.pool_kind='revenue' AND s.regime<>'" . self::RECEIPT_TEST . "'
            GROUP BY m.anchor HAVING COUNT(DISTINCT s.regime)>1 LIMIT 1"));
    }

    /**
     * Každý výnos a náklad mimo zadané fondy je fond sám o sobě. Záporný řádek mezi nimi zastaví posouzení: program neví, který zdroj
     * nebo náklad snižuje. U nákladu to doloží fond s původním nákladem, nebo fond jen z oprav ({@see assertPoolComposition()}). Výjimku má jen řízené storno čerpání modulu fondů ({@see NonprofitTaxRules::capitalReversalSql()}); že je
     * posouzené stejně jako stornované čerpání, hlídá {@see assertCapitalReversals()}.
     */
    private function implicitPools(): void
    {
        $revenue = "s.kind='revenue' AND s.title IN ('gift','public_operating_grant','public_investment_grant')";
        $negative = $this->store->scalar("SELECT s.source_id FROM {sources} s LEFT JOIN {funding_members} m
            ON m.pool_kind=s.kind AND m.member_id=s.source_id
            WHERE s.current_row=1 AND m.member_id IS NULL AND " . NonprofitTaxRules::fundingCorrectionSql('s') . " ORDER BY s.source_id LIMIT 1");
        if ($negative !== false) {
            throw NonprofitTaxAssessmentException::unlinkedFundingCorrection((string) $negative,
                $this->store->scalar('SELECT kind FROM {sources} WHERE source_id=?', [$negative]) === 'expense');
        }
        $this->store->exec("INSERT INTO {resolved_pools}(pool_kind,anchor,amount_cents,deductible_cents,payload_json)
            SELECT s.kind,s.source_id,s.amount_cents,s.deductible_cents,'{}'
            FROM {sources} s LEFT JOIN {funding_members} m ON m.pool_kind=s.kind AND m.member_id=s.source_id
            WHERE m.member_id IS NULL AND s.current_row=1 AND s.amount_cents>0
                AND (s.kind='expense' OR s.funding_owner=1 AND $revenue)");
        $this->store->exec('INSERT INTO {resolved_pool_members}(pool_kind,anchor,member_id)
            SELECT r.pool_kind,r.anchor,r.anchor FROM {resolved_pools} r
            WHERE NOT EXISTS(SELECT 1 FROM {funding_members} m WHERE m.pool_kind=r.pool_kind AND m.anchor=r.anchor)');
    }

    private function history(): void
    {
        $id = self::ID;
        $this->store->exec("CREATE TEMPORARY TABLE {history_pool_map} (
            assessment_id BIGINT NOT NULL,
            history_anchor $id,
            current_anchor $id,
            PRIMARY KEY(assessment_id,history_anchor,current_anchor)
        ) ENGINE=InnoDB");
        $this->store->exec("INSERT INTO {history_pool_map}(assessment_id,history_anchor,current_anchor)
            SELECT DISTINCT h.assessment_id,h.anchor,p.anchor
            FROM {funding_history} h JOIN {resolved_pools} p ON p.pool_kind='revenue'
            WHERE h.anchor=p.anchor OR EXISTS (
                SELECT 1 FROM {funding_history} hm JOIN {resolved_pool_members} pm
                    ON pm.pool_kind='revenue' AND pm.anchor=p.anchor AND pm.member_id=hm.member_id
                WHERE hm.assessment_id=h.assessment_id AND hm.anchor=h.anchor
            )");
        $bad = $this->store->scalar("SELECT 1 FROM {history_pool_map} x
            WHERE x.history_anchor<>x.current_anchor
                OR (SELECT COUNT(*) FROM {history_pool_map} y WHERE y.assessment_id=x.assessment_id AND y.history_anchor=x.history_anchor)<>1
                OR EXISTS(SELECT 1 FROM {funding_history} h WHERE h.assessment_id=x.assessment_id AND h.anchor=x.history_anchor
                    AND (h.status<>'confirmed' OR h.current_proof<>1))
                OR EXISTS(SELECT 1 FROM {funding_history} h WHERE h.assessment_id=x.assessment_id AND h.anchor=x.history_anchor
                    AND NOT EXISTS(SELECT 1 FROM {resolved_pool_members} p
                        WHERE p.pool_kind='revenue' AND p.anchor=x.current_anchor AND p.member_id=h.member_id))
            LIMIT 1");
        if ($bad !== false) $this->review('Předchozí čerpání nebo odvolané posouzení nemá průkaznou návaznost na současný zdroj financování.');
        $this->store->exec("CREATE TEMPORARY TABLE {history_drawdowns} (anchor $id PRIMARY KEY, drawdown_cents BIGINT NOT NULL) ENGINE=InnoDB");
        $this->store->exec('INSERT INTO {history_drawdowns}(anchor,drawdown_cents)
            SELECT u.anchor,SUM(u.drawdown_cents) FROM (
                SELECT h.assessment_id,h.anchor,MIN(h.drawdown_cents) AS drawdown_cents
                FROM {funding_history} h GROUP BY h.assessment_id,h.anchor
            ) u GROUP BY u.anchor');
        $this->store->exec("UPDATE {resolved_pools} p LEFT JOIN {history_drawdowns} d ON d.anchor=p.anchor
            SET p.prior_drawdown_cents=COALESCE(d.drawdown_cents,0) WHERE p.pool_kind='revenue'");
    }

    private function links(): void
    {
        // Zdroj bez vlastníka účetního toku (NonprofitTaxRules::fundingSourceOwned()) mezi fondy příjmů není; vazba na něj
        // skončí touž chybou jako potvrzení krytí, ne obecnou chybou chybějícího zdroje.
        if ($this->store->scalar('SELECT 1 FROM {funding_links} l JOIN {sources} s ON s.source_id=l.source_id WHERE s.funding_owner=0 LIMIT 1') !== false) {
            NonprofitTaxRules::fundingSourceNotOwned();
        }
        $rows = $this->store->stream("SELECT l.source_id,l.cost_id,l.payload_json,r.amount_cents AS source_amount,r.prior_drawdown_cents,
                c.amount_cents AS cost_amount,c.deductible_cents,m.anchor AS cost_anchor
            FROM {funding_links} l
            LEFT JOIN {resolved_pools} r ON r.pool_kind='revenue' AND r.anchor=l.source_id
            LEFT JOIN {sources} c ON c.source_id=l.cost_id AND c.current_row=1
            LEFT JOIN {resolved_pool_members} m ON m.pool_kind='expense' AND m.member_id=l.cost_id", [], 'source_id,cost_id');
        $insert = $this->store->prepare('INSERT INTO {funding_link_eval}(source_anchor,cost_id,cost_anchor,amount_cents,overlap_cents,max_overlap_cents,payload_json)
            VALUES(?,?,?,?,?,?,?)');
        foreach ($rows as $row) {
            $payload = json_decode($row['payload_json'], true, flags: JSON_THROW_ON_ERROR);
            NonprofitTaxRules::evidence($payload['evidence'] ?? null);
            $amount = $payload['amount_cents'] ?? null;
            if (!is_int($amount) || $amount <= 0 || $row['source_amount'] === null || $row['cost_amount'] === null
                || $row['cost_anchor'] === null || (int) $row['source_amount'] <= 0 || (int) $row['cost_amount'] <= 0) {
                NonprofitTaxRules::invalid('Vazba financování musí spojovat kladný doložený příjem a náklad.');
            }
            $allowed = (int) $row['deductible_cents'];
            $cost = (int) $row['cost_amount'];
            $overlap = $allowed === $cost ? $amount : ($allowed === 0 ? 0 : ($payload['deductible_funded_cents'] ?? null));
            $min = max(0, $amount + $allowed - $cost);
            $max = min($amount, $allowed);
            if (!is_int($overlap) || $overlap < $min || $overlap > $max) {
                NonprofitTaxRules::invalidRow('U částečně uznatelného nákladu musí být doložen překryv financované a uznatelné části.',
                    (string) $row['cost_id'], $amount > $cost ? 'amount_cents' : 'deductible_funded_cents',
                    ['funding_source_id' => (string) $row['source_id']] + ($amount > $cost ? [] : ['deductible_min_cents' => $min, 'deductible_max_cents' => $max]));
            }
            $insert->execute([$row['source_id'], $row['cost_id'], $row['cost_anchor'], $amount, $overlap, $max, $row['payload_json']]);
        }
    }

    /**
     * Vazby na částečně uznatelný náklad s nulovým překryvem, u kterých zdroj náklad krátí a rozsah samotné vazby připouští
     * i vyšší překryv ({@see links()}). Plně uznatelný náklad má překryv roven čerpání a neuznatelný horní mez nula. Ostatní
     * vazby nákladu se nezapočítávají a náklad vyřazený ročním testem se nevynechává: vyšší překryv ho v testu sníží.
     * Volá se po {@see resolveActivities()}, výsledek nemění.
     *
     * @return iterable<array{source_id:string, funding_source_id:string, account_code:string, amount_cents:int, max_cents:int}>
     */
    public function zeroOverlaps(): iterable
    {
        $rows = $this->store->stream("SELECT e.cost_id,e.source_anchor,e.amount_cents,e.max_overlap_cents AS max_cents,c.row_json
            FROM {funding_link_eval} e JOIN {sources} src ON src.source_id=e.source_anchor
            JOIN {sources} c ON c.source_id=e.cost_id AND c.current_row=1
            WHERE e.overlap_cents=0 AND e.max_overlap_cents>0
                AND src.regime IN (" . NonprofitTaxRules::costRestrictingRegimesSql() . ")", [], 'cost_id,source_anchor');
        foreach ($rows as $row) {
            yield ['source_id' => (string) $row['cost_id'], 'funding_source_id' => (string) $row['source_anchor'],
                'account_code' => (string) (json_decode($row['row_json'], true, flags: JSON_THROW_ON_ERROR)['account_code'] ?? ''),
                'amount_cents' => (int) $row['amount_cents'], 'max_cents' => (int) $row['max_cents']];
        }
    }

    private function capacities(): void
    {
        $bad = $this->store->scalar("SELECT 1 FROM (
                SELECT e.source_anchor AS anchor
                FROM {funding_link_eval} e JOIN {resolved_pools} p ON p.pool_kind='revenue' AND p.anchor=e.source_anchor
                GROUP BY e.source_anchor,p.amount_cents,p.prior_drawdown_cents
                HAVING SUM(e.amount_cents)>GREATEST(0,p.amount_cents-p.prior_drawdown_cents)
                UNION ALL
                SELECT e.cost_id
                FROM {funding_link_eval} e JOIN {sources} s ON s.source_id=e.cost_id
                GROUP BY e.cost_id,s.amount_cents HAVING SUM(e.amount_cents)>s.amount_cents
                UNION ALL
                SELECT e.cost_anchor
                FROM {funding_link_eval} e JOIN {resolved_pools} p ON p.pool_kind='expense' AND p.anchor=e.cost_anchor
                GROUP BY e.cost_anchor,p.amount_cents HAVING SUM(e.amount_cents)>GREATEST(0,p.amount_cents)
            ) overdrawn LIMIT 1");
        if ($bad !== false) NonprofitTaxRules::invalid('Čerpání překračuje čistý zdroj po vrácení a předchozím čerpání nebo čistý náklad po opravách.');
    }

    /** Financovaná a z testu vyloučená část nákladu podle aktuálního režimu zdroje. */
    private function materializeExclusions(string $table): void
    {
        $id = self::ID;
        $this->store->dropTable($table);
        $this->store->exec("CREATE TEMPORARY TABLE {" . $table . "} (cost_id $id PRIMARY KEY, excluded_cents BIGINT NOT NULL) ENGINE=InnoDB");
        $this->store->exec("INSERT INTO {" . $table . "}(cost_id,excluded_cents)
            SELECT e.cost_id,SUM(e.overlap_cents)
            FROM {funding_link_eval} e JOIN {sources} src ON src.source_id=e.source_anchor
            WHERE src.regime IN (" . NonprofitTaxRules::costRestrictingRegimesSql() . ") GROUP BY e.cost_id");
    }

    private function resolveActivity(string $activity): int
    {
        $this->materializeExclusions('activity_exclusions');
        $this->materializeCapital('activity_capital');
        $stmt = $this->store->prepare("SELECT s.group_id,s.cohort,
                SUM(CASE WHEN s.kind IN ('revenue','receipt') THEN s.amount_cents ELSE 0 END) AS revenue_cents,
                SUM(" . self::testCostSql() . ") AS cost_cents
            FROM {sources} s LEFT JOIN {activity_exclusions} x ON x.cost_id=s.source_id
            LEFT JOIN {activity_capital} k ON k.cost_id=s.source_id
            WHERE s.current_row=1 AND s.activity_kind_id=? AND s.regime='pending'
            GROUP BY s.group_id,s.cohort ORDER BY s.group_id");
        $stmt->execute([$activity]);
        $groups = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $positive = $nonpositive = false;
        foreach ($groups as $group) {
            if ($group['cohort'] !== '') {
                (int) $group['revenue_cents'] > (int) $group['cost_cents'] ? $positive = true : $nonpositive = true;
            }
        }
        $mixed = $positive && $nonpositive;
        $insert = $this->store->prepare('INSERT INTO {activity_group_results}(group_id,activity_kind_id,cohort,revenue_cents,cost_cents,regime,contribution_cents)
            VALUES(?,?,?,?,?,?,?)');
        $update = $this->store->prepare("UPDATE {sources} SET regime=?,method=? WHERE current_row=1 AND kind IN ('revenue','receipt') AND group_id=? AND regime='pending'");
        $count = 0;
        foreach ($groups as $group) {
            $revenue = (int) $group['revenue_cents'];
            $cost = (int) $group['cost_cents'];
            $out = $mixed ? $revenue <= $cost : $revenue < $cost;
            $regime = $out ? 'out_of_scope' : 'subject';
            $insert->execute([$group['group_id'], $activity, $group['cohort'], $revenue, $cost, $regime, $out ? 0 : $revenue - $cost]);
            $update->execute([$regime, $regime === 'subject' ? 'return' : 'none', $group['group_id']]);
            ++$count;
        }
        return $count;
    }

    /**
     * Podmíněné řešení jedné kruhové závislosti: kruh činností, který sám nezávisí na žádné jiné nevyřešené činnosti
     * ({@see cycleActivities()}). Předpokládá se režim skupin, které uvnitř kruhu krátí náklad (zdroje hran kruhu,
     * nejvýše 10), a výsledek se přijme, jen když test všech skupin činností kruhu (i skupin bez zdroje, s pravidlem
     * smíšených kohort přes celou činnost) předpoklad potvrdí právě jednou. Činnosti pod kruhem se řeší až po něm.
     */
    private function resolveConditionalCycle(): int
    {
        $id = self::ID;
        foreach (['cycle_activities', 'cycle_groups', 'cycle_revenues', 'cycle_solution'] as $table) $this->store->dropTable($table);
        $this->store->exec("CREATE TEMPORARY TABLE {cycle_activities} (activity_kind_id $id PRIMARY KEY) ENGINE=InnoDB");
        $insertActivity = $this->store->prepare('INSERT INTO {cycle_activities}(activity_kind_id) VALUES(?)');
        foreach ($this->cycleActivities() as $activity) $insertActivity->execute([$activity]);
        $this->store->exec("CREATE TEMPORARY TABLE {cycle_groups} (
            group_id {$this->label()} PRIMARY KEY,
            bit INT NOT NULL CHECK(bit>=0),
            UNIQUE KEY uq_j6_cycle_bit(bit)
        ) ENGINE=InnoDB");
        // Předpoklad jen u skupin, které krátí náklad činnosti téhož kruhu (hrany kruhu, {@see testDependentLinksSql()}).
        $this->store->exec("INSERT INTO {cycle_groups}(group_id,bit)
            SELECT d.group_id,ROW_NUMBER() OVER(ORDER BY d.group_id)-1 FROM (
                SELECT DISTINCT f.group_id FROM (" . $this->testDependentLinksSql() . ") f
                JOIN {sources} cost ON cost.source_id=f.cost_id AND cost.current_row=1
                JOIN {cycle_activities} a ON a.activity_kind_id=f.activity_kind_id
                JOIN {cycle_activities} b ON b.activity_kind_id=cost.activity_kind_id
                WHERE cost.regime='pending' AND cost.deductible_cents<>0
            ) d");
        $this->store->exec("CREATE TEMPORARY TABLE {cycle_revenues} (source_id $id PRIMARY KEY, group_id {$this->label()}) ENGINE=InnoDB");
        $this->store->exec("INSERT INTO {cycle_revenues}(source_id,group_id)
            SELECT s.source_id,s.group_id FROM {sources} s JOIN {cycle_groups} g ON g.group_id=s.group_id
            WHERE s.current_row=1 AND s.kind IN ('revenue','receipt') AND s.regime='pending'");
        $this->store->exec($this->groupResultSchema('cycle_solution'));
        $count = (int) $this->store->scalar('SELECT COUNT(*) FROM {cycle_groups}');
        if ($count === 0 || $count > 10) $this->cycleReview();
        $keys = [];
        $groups = $this->store->prepare('SELECT group_id,bit FROM {cycle_groups} ORDER BY bit');
        $groups->execute();
        foreach ($groups->fetchAll(\PDO::FETCH_ASSOC) as $group) $keys[(int) $group['bit']] = $group['group_id'];
        $groups->closeCursor();
        $reset = $this->store->prepare("UPDATE {sources} s JOIN {cycle_revenues} c ON c.source_id=s.source_id
            SET s.regime='pending',s.method='return'");
        // Předpoklad i návrat platí jen pro výnosy skupiny v testu; výnos s pevným zařazením (i zúčtování, které režim
        // převezme až od přijetí) se nepřepisuje.
        $assume = $this->store->prepare("UPDATE {sources} s JOIN {cycle_revenues} c ON c.source_id=s.source_id
            SET s.regime=?,s.method=? WHERE c.group_id=?");
        $solution = false;
        $uncertain = false;
        for ($state = 0; $state < (1 << $count); ++$state) {
            $reset->execute();
            $assumed = [];
            foreach ($keys as $bit => $groupId) {
                $regime = ($state & (1 << $bit)) !== 0 ? 'out_of_scope' : 'subject';
                $assume->execute([$regime, $regime === 'subject' ? 'return' : 'none', $groupId]);
                $assumed[$groupId] = $regime;
            }
            $this->takeOverReceiptRegimes();
            try {
                $this->resolvedFunding();
            } catch (NonprofitTaxAssessmentException) {
                $uncertain = true;
                continue;
            }
            $this->candidateGroupResults();
            $lookup = $this->store->prepare('SELECT regime FROM {candidate_group_results} WHERE group_id=?');
            $matches = true;
            foreach ($assumed as $groupId => $regime) {
                $lookup->execute([$groupId]);
                $actual = $lookup->fetchColumn();
                $lookup->closeCursor();
                if ($actual !== $regime) {
                    $matches = false;
                    break;
                }
            }
            if (!$matches) continue;
            if ($solution) $this->cycleReview();
            $this->store->exec('DELETE FROM {cycle_solution}');
            $this->store->exec('INSERT INTO {cycle_solution} SELECT * FROM {candidate_group_results}');
            $solution = true;
        }
        if (!$solution || $uncertain) $this->cycleReview();
        $reset->execute();
        $this->store->exec('INSERT INTO {activity_group_results} SELECT * FROM {cycle_solution}');
        $this->store->exec("UPDATE {sources} s JOIN {cycle_solution} c ON c.group_id=s.group_id
            SET s.regime=c.regime,s.method=CASE c.regime WHEN 'subject' THEN 'return' ELSE 'none' END
            WHERE s.current_row=1 AND s.kind IN ('revenue','receipt') AND s.regime='pending'");
        $this->takeOverReceiptRegimes();
        $this->store->exec('UPDATE {activity_nodes} n JOIN {cycle_activities} c ON c.activity_kind_id=n.activity_kind_id SET n.resolved=1');
        $this->resolvedFunding();
        return (int) $this->store->scalar('SELECT COUNT(*) FROM {cycle_solution}');
    }

    /**
     * Činnosti jednoho kruhu závislostí mezi nevyřešenými činnostmi: silně souvislá komponenta grafu hran ({@see activity_edges}),
     * do které nevede hrana z jiné nevyřešené činnosti (z té, která nemá nevyřešeného rodiče mimo sebe). Volá se, když
     * žádná činnost nemá všechny rodiče vyřešené; taková komponenta pak vždy obsahuje kruh. Činností je málo (číselník
     * druhů činnosti), graf se proto skládá v paměti. Více takových kruhů se řeší postupně, první podle id činnosti.
     *
     * @return list<string>
     */
    private function cycleActivities(): array
    {
        $nodes = [];
        foreach ($this->store->stream('SELECT activity_kind_id FROM {activity_nodes} WHERE resolved=0', [], 'activity_kind_id') as $row) {
            $nodes[(string) $row['activity_kind_id']] = [];
        }
        foreach ($this->store->stream('SELECT e.parent_activity,e.child_activity FROM {activity_edges} e
                JOIN {activity_nodes} p ON p.activity_kind_id=e.parent_activity AND p.resolved=0
                JOIN {activity_nodes} c ON c.activity_kind_id=e.child_activity AND c.resolved=0', [], 'parent_activity,child_activity') as $edge) {
            $nodes[(string) $edge['parent_activity']][] = (string) $edge['child_activity'];
        }
        $components = self::components($nodes);
        $incoming = [];
        foreach ($nodes as $parent => $children) {
            foreach ($children as $child) if ($components[$parent] !== $components[$child]) $incoming[$components[$child]] = true;
        }
        $members = [];
        foreach ($components as $node => $component) if (!isset($incoming[$component])) $members[$component][] = (string) $node;
        if ($members === []) $this->cycleReview();
        foreach ($members as &$list) sort($list, SORT_STRING);
        unset($list);
        uasort($members, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));
        return reset($members);
    }

    /**
     * Silně souvislé komponenty (Tarjan, iterativně): uzel => číslo komponenty.
     *
     * @param array<string,list<string>> $graph
     * @return array<string,int>
     */
    private static function components(array $graph): array
    {
        $index = $low = $component = [];
        $onStack = [];
        $stack = [];
        $next = $count = 0;
        foreach (array_keys($graph) as $root) {
            $root = (string) $root;
            if (isset($index[$root])) continue;
            $work = [[$root, 0]];
            while ($work !== []) {
                [$node, $edge] = array_pop($work);
                if ($edge === 0) {
                    $index[$node] = $low[$node] = $next++;
                    $stack[] = $node;
                    $onStack[$node] = true;
                }
                $children = $graph[$node] ?? [];
                if ($edge < count($children)) {
                    $child = $children[$edge];
                    $work[] = [$node, $edge + 1];
                    if (!isset($index[$child])) {
                        $work[] = [$child, 0];
                    } elseif (isset($onStack[$child])) {
                        $low[$node] = min($low[$node], $index[$child]);
                    }
                    continue;
                }
                if ($work !== []) {
                    $parent = $work[array_key_last($work)][0];
                    $low[$parent] = min($low[$parent], $low[$node]);
                }
                if ($low[$node] === $index[$node]) {
                    do {
                        $member = array_pop($stack);
                        unset($onStack[$member]);
                        $component[$member] = $count;
                    } while ($member !== $node);
                    ++$count;
                }
            }
        }
        return $component;
    }

    private function groupResultSchema(string $table): string
    {
        $id = self::ID;
        return "CREATE TEMPORARY TABLE {" . $table . "} (
            group_id {$this->label()} PRIMARY KEY,
            activity_kind_id $id,
            cohort {$this->label()},
            revenue_cents BIGINT NOT NULL,
            cost_cents BIGINT NOT NULL,
            regime VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            contribution_cents BIGINT NOT NULL
        ) ENGINE=InnoDB";
    }

    private function candidateGroupResults(): void
    {
        $id = self::ID;
        $this->store->dropTable('candidate_group_results');
        $this->store->dropTable('candidate_group_totals');
        $this->store->dropTable('candidate_activity_mix');
        $this->materializeExclusions('candidate_exclusions');
        $this->materializeCapital('candidate_capital');
        $this->store->exec("CREATE TEMPORARY TABLE {candidate_group_totals} (
            group_id {$this->label()} PRIMARY KEY,
            activity_kind_id $id,
            cohort {$this->label()},
            revenue_cents BIGINT NOT NULL,
            cost_cents BIGINT NOT NULL,
            KEY ix_j6_candidate_activity(activity_kind_id)
        ) ENGINE=InnoDB");
        // Tytéž řádky jako v testu činnosti ({@see resolveActivity()}): všechny skupiny činností kruhu, řádky v testu
        // a výnosy s předpokládaným režimem; pravidlo smíšených kohort tak vidí celou činnost.
        $this->store->exec("INSERT INTO {candidate_group_totals}(group_id,activity_kind_id,cohort,revenue_cents,cost_cents)
            SELECT s.group_id,s.activity_kind_id,s.cohort,
                SUM(CASE WHEN s.kind IN ('revenue','receipt') THEN s.amount_cents ELSE 0 END),
                SUM(" . self::testCostSql() . ")
            FROM {sources} s LEFT JOIN {candidate_exclusions} x ON x.cost_id=s.source_id
            LEFT JOIN {candidate_capital} k ON k.cost_id=s.source_id
            LEFT JOIN {cycle_revenues} r ON r.source_id=s.source_id
            WHERE s.current_row=1 AND EXISTS(SELECT 1 FROM {cycle_activities} c WHERE c.activity_kind_id=s.activity_kind_id)
                AND (s.regime='pending' OR r.source_id IS NOT NULL)
            GROUP BY s.group_id,s.activity_kind_id,s.cohort");
        $this->store->exec("CREATE TEMPORARY TABLE {candidate_activity_mix} (
            activity_kind_id $id PRIMARY KEY,
            positive TINYINT NOT NULL,
            nonpositive TINYINT NOT NULL
        ) ENGINE=InnoDB");
        $this->store->exec("INSERT INTO {candidate_activity_mix}(activity_kind_id,positive,nonpositive)
            SELECT activity_kind_id,
                MAX(CASE WHEN cohort<>'' AND revenue_cents>cost_cents THEN 1 ELSE 0 END),
                MAX(CASE WHEN cohort<>'' AND revenue_cents<=cost_cents THEN 1 ELSE 0 END)
            FROM {candidate_group_totals} GROUP BY activity_kind_id");
        $this->store->exec($this->groupResultSchema('candidate_group_results'));
        $this->store->exec("INSERT INTO {candidate_group_results}(group_id,activity_kind_id,cohort,revenue_cents,cost_cents,regime,contribution_cents)
            SELECT g.group_id,g.activity_kind_id,g.cohort,g.revenue_cents,g.cost_cents,
                CASE WHEN (m.positive=1 AND m.nonpositive=1 AND g.revenue_cents<=g.cost_cents)
                        OR (NOT(m.positive=1 AND m.nonpositive=1) AND g.revenue_cents<g.cost_cents)
                    THEN 'out_of_scope' ELSE 'subject' END,
                CASE WHEN (m.positive=1 AND m.nonpositive=1 AND g.revenue_cents<=g.cost_cents)
                        OR (NOT(m.positive=1 AND m.nonpositive=1) AND g.revenue_cents<g.cost_cents)
                    THEN 0 ELSE g.revenue_cents-g.cost_cents END
            FROM {candidate_group_totals} g JOIN {candidate_activity_mix} m ON m.activity_kind_id=g.activity_kind_id");
    }

    private function resolvedFunding(?\Closure $beforePools = null): void
    {
        $costs = $this->store->stream("SELECT s.source_id,s.amount_cents,s.deductible_cents,
                COALESCE(SUM(CASE WHEN src.regime IN (" . NonprofitTaxRules::costRestrictingRegimesSql() . ") THEN e.amount_cents ELSE 0 END),0) AS exempt_total,
                COALESCE(SUM(CASE WHEN src.regime IN (" . NonprofitTaxRules::costRestrictingRegimesSql() . ") THEN e.overlap_cents ELSE 0 END),0) AS excluded_total
            FROM {sources} s JOIN {funding_link_eval} e ON e.cost_id=s.source_id
            JOIN {sources} src ON src.source_id=e.source_anchor GROUP BY s.source_id,s.amount_cents,s.deductible_cents", [], 'source_id');
        foreach ($costs as $row) NonprofitTaxRules::cumulativeFundingOverlap(
            (int) $row['exempt_total'], (int) $row['excluded_total'], (int) $row['amount_cents'], (int) $row['deductible_cents']);
        if ($beforePools !== null) $beforePools();
        $pools = $this->store->stream("SELECT p.anchor,p.amount_cents,p.deductible_cents,
                COALESCE(SUM(CASE WHEN src.regime IN (" . NonprofitTaxRules::costRestrictingRegimesSql() . ") THEN e.amount_cents ELSE 0 END),0) AS exempt_total,
                COALESCE(SUM(CASE WHEN src.regime IN (" . NonprofitTaxRules::costRestrictingRegimesSql() . ") THEN e.overlap_cents ELSE 0 END),0) AS excluded_total
            FROM {resolved_pools} p JOIN {funding_link_eval} e ON e.cost_anchor=p.anchor
            JOIN {sources} src ON src.source_id=e.source_anchor WHERE p.pool_kind='expense'
            GROUP BY p.anchor,p.amount_cents,p.deductible_cents", [], 'anchor');
        foreach ($pools as $row) NonprofitTaxRules::cumulativeFundingOverlap(
            (int) $row['exempt_total'], (int) $row['excluded_total'], (int) $row['amount_cents'], (int) $row['deductible_cents']);
        $negative = $this->store->stream("SELECT p.anchor,p.payload_json,p.prior_drawdown_cents,p.amount_cents FROM {resolved_pools} p
            WHERE p.pool_kind='revenue' AND p.amount_cents-p.prior_drawdown_cents<0", [], 'anchor');
        foreach ($negative as $row) {
            $payload = json_decode($row['payload_json'], true, flags: JSON_THROW_ON_ERROR);
            $review = $payload['prior_period_review'] ?? null;
            if (!is_array($review) || !is_int($review['adjustment_cents'] ?? null)) {
                $this->review('Vrácení zdroje zasahuje do dříve potvrzeného čerpání. Je nutné doložit samostatné daňové posouzení předchozích období.');
            }
            NonprofitTaxRules::evidence($review['evidence'] ?? null);
            NonprofitTaxRules::evidence($review['legal_basis'] ?? null);
        }
    }

    private function cycleReview(): never
    {
        $this->review('Kruhová závislost financování nebo čerpání fondu a ročního testu nemá doložené jediné řešení a vyžaduje samostatné posouzení.');
    }

    private static function review(string $message): never
    {
        throw new NonprofitTaxAssessmentException('nonprofit_tax_review_required', $message);
    }
}
