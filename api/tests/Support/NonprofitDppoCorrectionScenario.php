<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support;

use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\CsrfMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Reports\StatementNotesService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CorrectedCalculation;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6Correction;
use MyInvoice\Service\Tax\Nonprofit\J6AuthoritativeCalculator;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoAssessmentSource;
use MyInvoice\Service\Tax\Nonprofit\NonprofitLegalProfileService;
use MyInvoice\Service\Tax\Return\TaxReturnService;
use MyInvoice\Service\Tenant\TenantDomainContext;
use MyInvoice\Tests\Integration\Tax\NonprofitDppoDataProviderTest;
use PDO;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Přiznání 504 s opravou nákladu přes HTTP: firma, posouzení J6 a finalizace. */
trait NonprofitDppoCorrectionScenario
{
    private NonprofitDppoDataProviderTest $fixture;
    private EarlierRulesJ6Calculator $calculator;
    private \Slim\App $app;
    private PDO $pdo;
    private int $supplier;
    private int $period;
    private int $actor;
    private int $vendor;
    private int $currency;
    private int $grant = 0;
    /** `grant` byla přijatá v dřívějším roce. */
    private bool $priorGrant = false;
    /** @var list<int> další dotace vedle `grant` */
    private array $otherGrants = [];
    /** Zdrojem je dar uplatněný jako osvobozený místo dotace. */
    private bool $exemptGift = false;
    /** @var list<int> řádky nepodnikatelské činnosti v ročním testu */
    private array $nonbusiness = [];
    /** @var array<int,string> neosvobozené dary: výnos => příslušnost příjmu (`income_treatment`) */
    private array $taxedGifts = [];
    /** @var array<int,string> titul nákladu, liší-li se od obvyklého */
    private array $titles = [];
    /** @var array<int,string> cenová kohorta řádků; ostatní řádky jsou v kohortě `other` */
    private array $cohorts = [];

    protected function setUp(): void
    {
        $this->fixture = new NonprofitDppoDataProviderTest('testCanonicalJ6AndNativeStatementsUseTrueFiscalInterval');
        $this->invoke('setUp');
        $this->supplier = $this->property('supplier');
        $this->period = $this->property('period');
        $this->actor = $this->property('actor');
        $this->pdo = $this->property('pdo');
        $container = $this->property('container');
        $container->set(J6AuthoritativeCalculator::class, $this->calculator = new EarlierRulesJ6Calculator($this->property('db')));
        (new NonprofitLegalProfileService($this->property('db')))->confirm($this->supplier, $this->period, ['expected_revision' => 0,
            'idempotency_key' => 'legal', 'reason' => 'Synthetic review', 'profile' => ['kind' => 'narrow_vpp',
                'entity_type' => 'association', 'main_activity_nonbusiness' => true, 'legal_basis' => 'zdp_17a', 'evidence' => 'Synthetic statutes']], $this->actor);
        $this->currency = (int) $this->pdo->query('SELECT id FROM currencies ORDER BY id LIMIT 1')->fetchColumn();
        $this->pdo->prepare("INSERT INTO clients(supplier_id,company_name,street,city,zip,country_id,main_email,language,currency_default_id,is_customer,is_vendor)
            VALUES(?,'Synthetic vendor','Synthetic street','Synthetic city','10000',203,'vendor@example.test','cs',?,0,1)")->execute([$this->supplier, $this->currency]);
        $this->vendor = (int) $this->pdo->lastInsertId();
        $this->app = \Slim\Factory\AppFactory::create(new ResponseFactory(), $container);
        \MyInvoice\Routes::register($this->app);
        $this->app->add($container->get(CsrfMiddleware::class));
    }

    protected function tearDown(): void
    {
        $this->invoke('tearDown');
    }

    /**
     * Nájem 1 000, dotace, letošní náklad 100 a dobropis 30 k loňské faktuře na 100.
     *
     * @param ?int $original uznatelná část loňského nákladu v potvrzeném posouzení, null = loňský rok posouzení nemá
     * @return array{int, int} náklad, oprava
     */
    private function ledger(?int $original = null, string $grant = '100.00'): array
    {
        $current = $this->period;
        $this->period = $this->previousPeriod();
        $invoice = $this->purchase();
        $first = $this->post('518', '100.00', '2025-06-01', $invoice);
        if ($original !== null) {
            [$status, $body] = $this->assess([], [], [$first => $original]);
            self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        }
        $this->period = $current;
        $this->post('602', '1000.00');
        $this->grant = $this->post('602', $grant);

        return [$this->post('518', '100.00'), $this->post('518', '-30.00', source: $this->purchase($invoice))];
    }

    private function finalize(array $draft): array
    {
        return $this->property('container')->get(TaxReturnService::class)->finalize($this->supplier, 2026, 'po', $draft['return']['row_version'], $this->actor,
            expectedNonprofitFilingProofHash: $draft['nonprofit_filing_proof_hash']);
    }

    private function check(): array
    {
        return $this->property('container')->get(TaxReturnService::class)->prefinalizeCheck($this->supplier, 2026, 'po');
    }

    private function taxBase(): int
    {
        [$status, $body] = $this->http('GET', '/api/tax-return/po/2026');
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));

        return (int) array_column($body['computed']['lines'], 'value', 'line')[200];
    }

    /** Posouzení uložené dřív, než platila pravidla pro opravy ve fondu, na který se čerpá. Jeho kontrola v přiznání platí dál. */
    private function confirmEarlier(array $funding, array $pools, array $deductible = []): void
    {
        $this->calculator->earlierRules = true;
        try {
            $this->confirm($funding, $pools, $deductible);
        } finally {
            $this->calculator->earlierRules = false;
        }
    }

    /** Potvrdí posouzení a připraví období k finalizaci. */
    private function confirm(array $funding, array $pools, array $deductible = []): void
    {
        [$status, $body] = $this->assess($funding, $pools, $deductible);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $stored = $this->property('container')->get(NonprofitDppoAssessmentSource::class)->historicalView($this->supplier, $this->assessmentId())['result'];
        self::assertSame(J6CorrectedCalculation::total($stored, []), $this->recalculated([], []), 'Přepočet beze změn musí vyjít stejně jako potvrzené posouzení.');
        NonprofitDppoAcceptanceFixture::accept($this->property('db'), $this->supplier, $this->actor);
        $notes = $this->property('container')->get(StatementNotesService::class);
        foreach ($notes->build($this->supplier, $this->period)['sections'] as $section) {
            $notes->saveSection($this->supplier, 2026, $section['key'], 'Synthetic reviewed disclosure', $this->actor);
        }
    }

    /**
     * @param list<array{0:int,1:int,2:int,3?:int}> $funding zdroj, náklad, čerpání a u částečně uznaného nákladu překryv s uznatelnou částí
     * @param list<list<int>> $pools fondy nákladů, první člen je kotva
     * @param array<int,int> $deductible uznatelná část, jinak je náklad uznaný celý
     * @return array{0:int, 1:array<string,mixed>} první odmítnutí, nebo potvrzení
     */
    private function assess(array $funding, array $pools, array $deductible = []): array
    {
        $base = '/api/accounting/periods/' . $this->period . '/nonprofit-tax';
        $profile = ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Synthetic statutes']];
        [$status, $body] = $this->http('POST', $base . '/draft', $profile);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $path = $base . '/drafts/' . $body['draft']['id'];
        [$status, $body] = $this->http('POST', $path . '/reset', ['expected_revision' => $body['draft']['revision_no']] + $profile);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $revision = $body['draft']['revision_no'];
        $id = static fn (int $line): string => 'line:' . $line;
        $steps = [['activities', [['activity_kind_id' => (string) $this->property('kind'), 'payload' => ['evidence' => 'Synthetic activity']
                + ($this->cohorts === [] ? [] : ['cohorts' => array_fill_keys(['other', ...array_values($this->cohorts)], 'Synthetic price list')])]]],
            ['decisions', array_map(fn (array $row): array => ['source_id' => $row['id'], 'payload' => ($this->cohorts === [] ? [] : ['cohort' => $this->cohorts[(int) substr($row['id'], 5)] ?? 'other']) + match (true) {
                $row['kind'] === 'expense' => ['title' => $this->titles[(int) substr($row['id'], 5)] ?? (in_array((int) substr($row['id'], 5), $this->nonbusiness, true) ? 'nonbusiness_cost' : 'cost'), 'evidence' => 'Synthetic cost', 'legal_basis' => 'zdp_24_1',
                    'deductible_cents' => $deductible[(int) substr($row['id'], 5)] ?? $row['amount_cents']],
                $row['id'] === $id($this->grant) || in_array((int) substr($row['id'], 5), $this->otherGrants, true) => $this->exemptGift
                    ? ['title' => 'gift', 'evidence' => 'Synthetic gift', 'facts' => ['claim_exemption' => true, 'qualifying_purpose' => true, 'election_evidence' => 'Synthetic election']]
                    : ['title' => 'public_operating_grant', 'evidence' => 'Synthetic grant', 'facts' => ['public_budget' => true]],
                isset($this->taxedGifts[(int) substr($row['id'], 5)]) => ['title' => 'gift', 'evidence' => 'Synthetic taxed gift', 'facts' => ['claim_exemption' => false,
                    'income_treatment' => $this->taxedGifts[(int) substr($row['id'], 5)], 'income_attribution_evidence' => 'Synthetic attribution'] + ($row['kind'] === 'receipt' ? ['asset_purpose' => false] : [])],
                in_array((int) substr($row['id'], 5), $this->nonbusiness, true) => ['title' => 'nonbusiness', 'evidence' => 'Synthetic mission activity'],
                default => ['title' => 'rent', 'evidence' => 'Synthetic lease'],
            }], $this->http('GET', $path . '/source')[1]['rows'])]];
        foreach ($pools as $pool) {
            $steps[] = ['funding-pools', [['pool_kind' => 'expense', 'anchor' => $id($pool[0]), 'payload' => ['evidence' => 'Synthetic pool']]]];
            $steps[] = ['funding-pools/expense/line%3A' . $pool[0] . '/members', array_map($id, $pool)];
        }
        // Zdroj z dřívějšího roku mezi letošními řádky není, posouzení ho zná až z fondu příjmů.
        if ($this->priorGrant && $funding !== []) {
            $steps[] = ['funding-pools', [['pool_kind' => 'revenue', 'anchor' => $id($this->grant), 'payload' => ['evidence' => 'Synthetic prior grant']]]];
            $steps[] = ['funding-pools/revenue/line%3A' . $this->grant . '/members', [$id($this->grant)]];
        }
        if ($funding !== []) $steps[] = ['funding-links', array_map(static fn (array $link): array => ['source_id' => $id($link[0]), 'cost_id' => $id($link[1]),
            'payload' => ['amount_cents' => $link[2], 'evidence' => 'Synthetic grant use'] + (isset($link[3]) ? ['deductible_funded_cents' => $link[3]] : [])], $funding)];
        foreach ($steps as [$collection, $upserts]) {
            [$status, $body] = $this->http('PATCH', $path . '/' . $collection, ['expected_revision' => $revision, 'upserts' => $upserts, 'deletes' => []]);
            self::assertSame(200, $status, $collection . ': ' . json_encode($body, JSON_UNESCAPED_UNICODE));
            $revision = $body['draft']['revision_no'];
        }
        $preview = $this->http('POST', $path . '/preview', ['expected_revision' => $revision]);
        if ($preview[0] !== 200) return $preview;

        return $this->http('POST', $path . '/confirm', ['expected_revision' => $revision, 'expected_assessment_id' => $this->assessmentId() ?: null,
            'expected_preview_hash' => $preview[1]['preview_hash'], 'reason' => 'Synthetic review', 'idempotency_key' => 'confirm-' . bin2hex(random_bytes(8))]);
    }

    /** Potvrzené posouzení období, 0 = žádné. */
    private function assessmentId(): int
    {
        $head = $this->pdo->prepare("SELECT MAX(id) FROM nonprofit_tax_assessments WHERE supplier_id=? AND period_id=? AND status='confirmed'");
        $head->execute([$this->supplier, $this->period]);

        return (int) $head->fetchColumn();
    }

    /**
     * Posouzený výsledek po změně zadání, jak ho počítá kontrola; null = takové zadání posouzení nepřijme.
     *
     * @param array<string,array<string,mixed>> $decisions
     * @param array<string,true> $moved
     */
    private function recalculated(array $decisions, array $moved): ?int
    {
        return $this->property('container')->get(J6CorrectedCalculation::class)
            ->result($this->supplier, $this->assessmentId(), new J6Correction($decisions, [], $moved), [])['cents'] ?? null;
    }

    private function previousPeriod(): int
    {
        $previous = $this->property('container')->get(AccountingPeriodRepository::class)->create($this->supplier, 2025, '2025-01-01', '2025-06-30');
        (new NonprofitLegalProfileService($this->property('db')))->confirm($this->supplier, $previous, ['expected_revision' => 0,
            'idempotency_key' => 'legal-previous', 'reason' => 'Synthetic review', 'profile' => ['kind' => 'narrow_vpp',
                'entity_type' => 'association', 'main_activity_nonbusiness' => true, 'legal_basis' => 'zdp_17a', 'evidence' => 'Synthetic statutes']], $this->actor);
        return $previous;
    }

    private function purchase(?int $parent = null): int
    {
        $this->pdo->prepare("INSERT INTO purchase_invoices(supplier_id,vendor_id,vendor_invoice_number,document_kind,parent_purchase_invoice_id,issue_date,due_date,received_at,currency_id,vendor_snapshot,created_by)
            VALUES(?,?,?,?,?,'2025-08-01','2025-08-15','2025-08-01',?,'{}',?)")->execute([$this->supplier, $this->vendor, 'SYNTHETIC-' . bin2hex(random_bytes(4)),
                $parent === null ? 'invoice' : 'credit_note', $parent, $this->currency, $this->actor]);
        return (int) $this->pdo->lastInsertId();
    }

    private function postLines(array $rows, string $date = '2025-08-01', ?int $source = null): array
    {
        $catalog = $this->property('catalog');
        $lines = [];
        foreach ($rows as $row) {
            [$account, $amount] = $row;
            $dimensions = [$catalog['activity']['id'] => $catalog['activity']['values'][$row[2]['activity'] ?? 'main'],
                $catalog['activity_kind']['id'] => $row[2]['kind'] ?? $this->property('kind'),
                $catalog['tax_regime']['id'] => $catalog['tax_regime']['values']['subject']];
            $side = str_starts_with($account, '5') ? 'debit' : 'credit';
            $shared = ['amount' => ltrim($amount, '-'), 'is_red_storno' => str_starts_with($amount, '-'), 'dimensions' => $dimensions,
                'dimension_origins' => array_fill_keys(array_keys($dimensions), ['origin' => 'explicit', 'ref' => null])];
            array_push($lines, ['account_code' => $account, 'side' => $side] + $shared,
                ['account_code' => '221', 'side' => $side === 'debit' ? 'credit' : 'debit'] + $shared);
        }
        $entry = (int) $this->property('container')->get(PostingService::class)->postDocument($this->supplier, $source === null ? 'manual' : 'purchase_invoice', $source, $lines,
            ['entry_date' => $date, 'posted_by' => $this->actor, 'description' => 'Synthetic entry']);
        $stmt = $this->pdo->prepare("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id
            WHERE l.supplier_id=? AND l.entry_id=? AND a.account_code<>'221' ORDER BY l.line_no");
        $stmt->execute([$this->supplier, $entry]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        self::assertCount(count($rows), $ids);
        return $ids;
    }

    private function post(string $account, string $amount, string $date = '2025-08-01', ?int $source = null): int
    {
        return $this->postLines([[$account, $amount]], $date, $source)[0];
    }

    private function invoke(string $method, mixed ...$arguments): mixed
    {
        return (new \ReflectionMethod($this->fixture, $method))->invoke($this->fixture, ...$arguments);
    }

    private function property(string $name): mixed
    {
        return (new \ReflectionProperty($this->fixture, $name))->getValue($this->fixture);
    }

    private function http(string $method, string $path, array $body = []): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path)
            ->withParsedBody($body)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'accountant'])
            ->withAttribute(AuthMiddleware::ATTR_SESSION, ['csrf_token' => 'synthetic-csrf'])
            ->withAttribute('auth.effective_role', new EffectiveRole(126, 'Synthetic correction funding', 'staff', true,
                ['accounting' => 2, 'accounting.periods.close' => 2, 'reports' => 2], null))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(TenantDomainMiddleware::ATTR_CONTEXT, new TenantDomainContext('canonical', 'example.test', 'https://example.test'))
            ->withHeader('Origin', 'https://example.test')->withHeader('X-CSRF-Token', 'synthetic-csrf');
        $response = $this->app->handle($request);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)];
    }
}
