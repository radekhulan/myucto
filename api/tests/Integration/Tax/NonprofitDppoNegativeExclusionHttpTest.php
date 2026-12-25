<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\CsrfMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\Submission\SubmissionOutboxAttemptRepository;
use MyInvoice\Repository\Submission\SubmissionOutboxRepository;
use MyInvoice\Repository\Submission\SubmissionRecipientRepository;
use MyInvoice\Repository\TaxReturnRepository;
use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Reports\StatementNotesService;
use MyInvoice\Service\Epo\Isds\TaxSubmissionDispatchProjection;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionDispatchProjection;
use MyInvoice\Service\Submission\Channel\ChannelContext;
use MyInvoice\Service\Submission\Channel\ChannelCredentials;
use MyInvoice\Service\Submission\Channel\Epo\EpoChannel;
use MyInvoice\Service\Submission\Channel\Isds\IsdsChannel;
use MyInvoice\Service\Submission\SubmissionArtifactResolver;
use MyInvoice\Service\Submission\SubmissionArtifactValidator;
use MyInvoice\Service\Submission\SubmissionChannelRegistry;
use MyInvoice\Service\Submission\SubmissionOutboxService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoArchiveBuilder;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoClassificationBridge;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoComputation;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoFilingGate;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoStoredProof;
use MyInvoice\Service\Tax\Nonprofit\NonprofitLegalProfileService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxSavingsLedger;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxSavingsService;
use MyInvoice\Service\Migration\Shared\FiledDppoImporter;
use MyInvoice\Service\Tax\Return\DppoReconciliationService;
use MyInvoice\Service\Tax\Return\DppoReturnCalculator;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use MyInvoice\Service\Tax\Return\TaxReturnReportBuilder;
use MyInvoice\Service\Tax\Return\TaxReturnService;
use MyInvoice\Service\Tenant\TenantDomainContext;
use MyInvoice\Service\Validation\XmlSchemaValidator;
use MyInvoice\Tests\Support\FakeIsdsTransport;
use MyInvoice\Tests\Support\NonprofitDppoAcceptanceFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Záporný vyloučený příjem z posouzení J6 v přiznání DPPO přes HTTP až do XML. */
final class NonprofitDppoNegativeExclusionHttpTest extends TestCase
{
    private const INTEREST = 'ř. 120 úrok s konečnou srážkou';
    private const GRANT = 'ř. 101 dotace spolku';

    private NonprofitDppoDataProviderTest $fixture;
    private \Slim\App $app;
    private int $supplier;
    private int $period;
    private int $actor;
    /** @var array<string, ?string> zdroj posouzení se záporným výnosem => klíč z {@see lines()}, null = titul z volání confirm() */
    private array $negative = [];

    protected function setUp(): void
    {
        $this->fixture = new NonprofitDppoDataProviderTest('testCanonicalJ6AndNativeStatementsUseTrueFiscalInterval');
        $this->invoke('setUp');
        $this->supplier = $this->property('supplier');
        $this->period = $this->property('period');
        $this->actor = $this->property('actor');
        $container = $this->property('container');
        $this->app = \Slim\Factory\AppFactory::create(new ResponseFactory(), $container);
        \MyInvoice\Routes::register($this->app);
        $this->app->add($container->get(CsrfMiddleware::class));
    }

    protected function tearDown(): void
    {
        $this->invoke('tearDown');
    }

    /** @return array<string, array{int, string, string, string, array<string,mixed>}> */
    public static function lines(): array
    {
        return [
            'ř. 100 dotace SVJ' => [100, 'kc_ii110_100', 'svj', 'public_operating_grant', ['public_budget' => true]],
            self::GRANT => [101, 'kc_ii111_101', 'narrow_vpp', 'public_operating_grant', ['public_budget' => true]],
            'ř. 109 osvobozený dar' => [109, 'kc_ii_109', 'narrow_vpp', 'gift', ['claim_exemption' => true, 'qualifying_purpose' => true,
                'election_evidence' => 'Synthetic exemption election']],
            'ř. 110 členský příspěvek' => [110, 'kc_ii120_110', 'narrow_vpp', 'membership', ['qualifying_membership' => true]],
            self::INTEREST => [120, 'kc_ii130_120', 'narrow_vpp', 'bank_interest', ['domestic_bank_account' => true,
                'foundation_endowment' => false, 'gross_interest_cents' => -1900, 'withholding_cents' => 0]],
            // Období obsahuje jen samostatný řádek sražené daně, úrok patří do jiného období.
            'ř. 120 sražená daň bez úroku' => [120, 'kc_ii130_120', 'narrow_vpp', 'bank_interest', ['domestic_bank_account' => true,
                'foundation_endowment' => false, 'gross_interest_cents' => 0, 'withholding_cents' => 1900]],
        ];
    }

    #[DataProvider('lines')]
    public function testNegativeLineIsFiledOnLine62WithAppendix(int $line, string $attribute, string $profile, string $title, array $facts): void
    {
        $this->profile($profile);
        $this->revenue('-19.00');
        $this->confirm($profile, $title, $facts);
        $this->acceptAndDescribe();

        [$status, $body] = $this->http('/api/tax-return/po/2026');
        self::assertSame(200, $status, $body);
        $values = array_column(json_decode($body, true, 512, JSON_THROW_ON_ERROR)['computed']['lines'], 'value', 'line');
        self::assertEquals([-19, 0, 19, 0], [$values[10], $values[$line] ?? 0, $values[62] ?? 0, $values[200]]);

        [$status, $xml] = $this->http('/api/tax-return/po/2026/xml/preview');
        self::assertSame(200, $status, $xml);
        self::assertSame('passed', (new XmlSchemaValidator())->validate($xml, 'dppdp9')['status']);
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML($xml));
        $form = $dom->getElementsByTagName('VetaO')->item(0);
        self::assertInstanceOf(\DOMElement::class, $form);
        self::assertSame(['-19', '19'], [$form->getAttribute('kc_ii10_10'), $form->getAttribute('kc_ii72_62')]);
        self::assertContains($form->getAttribute($attribute), ['', '0'], 'Záporný řádek podat nelze.');
        self::assertSame(0, (int) $form->getAttribute('kc_ii200_200'));
        $appendix = $dom->getElementsByTagName('VetaR');
        self::assertSame(1, $appendix->length);
        self::assertSame('62', $appendix->item(0)->getAttribute('c_radku'));
        self::assertStringContainsString('ř. ' . $line . ' (19 Kč)', $appendix->item(0)->getAttribute('t_prilohy'));
    }

    public function testFiledLine62CanBeReimportedOnlyWhenBackedByTheAssessment(): void
    {
        $this->profile('narrow_vpp');
        $this->negative['line:' . $this->invoke('post', '602', '100.00')] = self::GRANT;
        $this->revenue('-19.00', self::INTEREST);
        $this->confirm('narrow_vpp');
        $this->acceptAndDescribe();
        $container = $this->property('container');
        $service = $container->get(TaxReturnService::class);
        $draft = $service->getReturn($this->supplier, 2026, 'po', $this->actor);
        $xml = $service->previewXml($this->supplier, 2026, 'po')['xml'];
        $importer = $container->get(FiledDppoImporter::class);
        $different = str_replace('kc_ii72_62="19"', 'kc_ii72_62="20"', $xml);
        self::assertNotSame($xml, $different);
        try {
            $importer->apply($this->supplier, $different, $this->actor, replaceDraft: true);
            self::fail('Převzetí nesmí podsunout řádek bez opory v posouzení.');
        } catch (TaxReturnException $error) {
            self::assertSame('nonprofit_dppo_manual_items_unsupported', $error->errorCode);
        }
        $preview = $importer->preview($this->supplier, $xml);
        self::assertSame($draft['return']['row_version'], $preview['current']['row_version']);
        self::assertSame(0, $preview['diff']['mismatched']);
        self::assertSame([], $preview['proposed']['manual_increase_items'] ?? []);
        self::assertSame([], $preview['proposed']['manual_decrease_items'] ?? []);
        self::assertSame('replaced', $importer->apply($this->supplier, $xml, $this->actor, replaceDraft: true)['status']);
        $saved = $service->getReturn($this->supplier, 2026, 'po', $this->actor);
        self::assertSame([], $saved['return']['inputs']['manual_increase_items'] ?? []);
        self::assertSame([], $saved['return']['inputs']['manual_decrease_items'] ?? []);
        $values = array_column($saved['computed']['lines'], 'value', 'line');
        self::assertEquals([19, 100], [$values[62], $values[101]]);
    }

    /** Letošní dobropis k nákladu, který byl loni neuznaný: záporný ř. 40 podat nelze, částka jde na ř. 162 s přílohou. */
    public function testNegativeNonDeductibleCostIsFiledOnLine162(): void
    {
        $this->profile('narrow_vpp');
        $this->invoke('post', '602', '1000.00');
        $this->flip($this->invoke('post', '518', '19.00'));
        $this->confirm('narrow_vpp');
        $this->acceptAndDescribe();
        $service = $this->property('container')->get(TaxReturnService::class);
        $draft = $service->getReturn($this->supplier, 2026, 'po', $this->actor);
        $values = array_column($draft['computed']['lines'], 'value', 'line');
        self::assertEquals([1019, 0, 19, 19, 1000], [$values[10], $values[40], $values[162], $values[170], $values[200]]);
        $service->finalize($this->supplier, 2026, 'po', $draft['return']['row_version'], $this->actor,
            expectedNonprofitFilingProofHash: $draft['nonprofit_filing_proof_hash']);
        $xml = $service->buildXml($this->supplier, 2026, 'po')['xml'];
        self::assertSame('passed', (new XmlSchemaValidator())->validate($xml, 'dppdp9')['status']);
        self::assertStringContainsString('kc_ii182_162="19"', $xml);
        self::assertStringContainsString('t_prilohy="' . NonprofitDppoClassificationBridge::NEGATIVE_COST_TEXT . ' (19 Kč)"', $xml);
        self::assertStringNotContainsString('kc_dpp_a12', $xml);
        self::assertStringNotContainsString('="-19"', $xml);
        self::assertArrayHasKey('filing_proof_hash', (new NonprofitDppoFilingGate($this->property('db')))->submission($this->supplier,
            ['form_code' => 'dppdp9', 'period_year' => 2026, 'xml_content' => $xml], true));
    }

    /**
     * Přiznání finalizované před přesunem na ř. 62 se ověřuje novým sestavením mostu: musí zůstat čitelné, se stejným
     * XML i částkami. K podání se už nepustí; po znovuotevření a nové finalizaci ano.
     */
    public function testReturnFinalizedWithNegativeLineStaysReadableButIsNotFiled(): void
    {
        $db = $this->property('db');
        $service = $this->property('container')->get(TaxReturnService::class);
        ['snapshot_id' => $snapshotId, 'xml' => $xml, 'current' => $current] = $this->finalizeAsStoredBefore();
        self::assertStringContainsString('kc_ii72_62="19"', $current);
        self::assertStringContainsString('kc_ii130_120="-19"', $xml);
        self::assertStringNotContainsString('kc_ii72_62="19"', $xml);
        $gate = new NonprofitDppoFilingGate($db);
        $before = (new TaxReturnRepository($db))->snapshot($this->supplier, $snapshotId);

        [$status, $body] = $this->http('/api/tax-return/po/2026');
        self::assertSame(200, $status, $body);
        $body = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('final', $body['return']['status']);
        $values = array_column($body['computed']['lines'], 'value', 'line');
        self::assertEquals([-19, 0, 0], [$values[120], $values[62] ?? 0, $values[200]]);
        self::assertContains(DppoReturnCalculator::NEGATIVE_LINE_STORED, $body['warnings']);
        $built = $service->buildXml($this->supplier, 2026, 'po');
        self::assertSame($xml, $built['xml']);
        self::assertContains(DppoReturnCalculator::NEGATIVE_LINE_STORED, $built['summary']['warnings']);
        self::assertSame($before, (new TaxReturnRepository($db))->snapshot($this->supplier, $snapshotId));
        $submission = ['form_code' => 'dppdp9', 'period_year' => 2026, 'xml_content' => $xml];
        self::assertArrayHasKey('filing_proof_hash', $gate->submission($this->supplier, $submission, false));
        try {
            $gate->submission($this->supplier, $submission, true);
            self::fail('Přiznání se záporným řádkem se nesmí podat.');
        } catch (TaxReturnException $error) {
            self::assertSame('nonprofit_dppo_filing_negative_line', $error->errorCode);
            self::assertStringContainsString('line 62', \MyInvoice\I18n\ErrorCatalog::lookup($error->getMessage(), 'en'));
        }

        // Postup, který hláška radí: znovu otevřít a finalizovat.
        $service->reopen($this->supplier, 2026, 'po', $body['return']['row_version'], $this->actor);
        $draft = $service->getReturn($this->supplier, 2026, 'po', $this->actor);
        self::assertNotContains(DppoReturnCalculator::NEGATIVE_LINE_STORED, $draft['warnings']);
        $service->finalize($this->supplier, 2026, 'po', $draft['return']['row_version'], $this->actor,
            expectedNonprofitFilingProofHash: $draft['nonprofit_filing_proof_hash']);
        $again = $service->buildXml($this->supplier, 2026, 'po')['xml'];
        self::assertStringContainsString('kc_ii72_62="19"', $again);
        self::assertArrayHasKey('filing_proof_hash', $gate->submission($this->supplier, ['xml_content' => $again] + $submission, true));
    }

    /** Zpráva zařazená dřív, než se záporný ř. 40 přestal podávat, zůstane neodeslaná: kontrola se opakuje i při odeslání z fronty. */
    public function testQueuedReturnWithNegativeLine40IsNotSent(): void
    {
        $db = $this->property('db');
        $container = $this->property('container');
        $this->profile('narrow_vpp');
        $this->invoke('post', '602', '1000.00');
        $this->flip($this->invoke('post', '518', '19.00'));
        $this->confirm('narrow_vpp');
        $this->acceptAndDescribe();
        $service = $container->get(TaxReturnService::class);
        $draft = $service->getReturn($this->supplier, 2026, 'po', $this->actor);
        $final = $service->finalize($this->supplier, 2026, 'po', $draft['return']['row_version'], $this->actor,
            expectedNonprofitFilingProofHash: $draft['nonprofit_filing_proof_hash']);
        $xml = $this->rewriteAsStoredBefore((int) $final['return']['final_snapshot_id']);
        self::assertStringContainsString('kc_ii50_40="-19"', $xml);

        $artifactId = (new TaxSubmissionRepository($db))->archive($this->supplier, 'dppdp9', 2026, null, null, $xml, [], 'passed', [], $this->actor);
        $outbox = new SubmissionOutboxRepository($db);
        $id = (int) $outbox->enqueue([
            'supplier_id' => $this->supplier, 'environment' => 'test', 'channel' => 'isds',
            'agenda_code' => 'DPPDP9', 'recipient_id' => null, 'recipient_box_id' => 'abcdefg',
            'subject' => 'Syntetické DPPO', 'artifact_kind' => 'tax_submission', 'artifact_id' => $artifactId,
            'artifact_filename' => 'synthetic-dppo.xml', 'artifact_sha256' => hash('sha256', $xml),
            'correlation_reference' => 'TEST-DPPO-' . $artifactId, 'created_by' => $this->actor,
        ], 'synthetic-line-40-' . $artifactId)['row']['id'];
        $transport = new FakeIsdsTransport();
        $sender = new SubmissionOutboxService(
            $outbox,
            new SubmissionOutboxAttemptRepository($db),
            new SubmissionRecipientRepository($db),
            new SubmissionChannelRegistry($container->get(EpoChannel::class), new IsdsChannel($transport)),
            $container->get(SubmissionArtifactResolver::class),
            $container->get(SubmissionArtifactValidator::class),
            new NullLogger(),
            $container->get(PayrollSubmissionDispatchProjection::class),
            $container->get(TaxSubmissionDispatchProjection::class),
        );

        $result = $sender->confirmAndSend($this->supplier, $id, $this->actor,
            new ChannelContext($this->supplier, 'test', new ChannelCredentials('zzzzzzz', 'certificate')));
        self::assertSame([], $transport->sentMessages);
        self::assertFalse($result['dispatched']);
        self::assertSame(['failed', 'nonprofit_dppo_filing_negative_line'], [$result['row']['dispatch_state'], $result['row']['last_error_code']]);
    }

    /** Podklady se porovnají i se záznamy starších verzí důkazu, jinak by nezměněné přiznání vyšlo jako změněné. */
    public function testUnchangedSourcesMatchStoredNegativeLineInEveryProofVersion(): void
    {
        ['snapshot_id' => $snapshotId, 'record' => $record] = $this->finalizeAsStoredBefore();
        $stored = (new TaxReturnRepository($this->property('db')))->snapshot($this->supplier, $snapshotId)['snapshot_json']['podklady']['nonprofit_calculation'];
        $service = $this->property('container')->get(TaxReturnService::class);
        $kept = $service->currentNonprofitProof($this->supplier, 2026, $record['inputs'], NonprofitDppoClassificationBridge::MOVED_LINES);
        $moved = $service->currentNonprofitProof($this->supplier, 2026, $record['inputs']);
        foreach (['v3', 'v2', 'legacy'] as $version) {
            $expected = NonprofitDppoStoredProof::comparisonHash($stored, $version);
            self::assertSame($expected, NonprofitDppoStoredProof::comparisonHash($kept, $version), $version);
            self::assertNotSame($expected, NonprofitDppoStoredProof::comparisonHash($moved, $version), $version);
        }
    }

    /** Záznam verze 2 se záporným řádkem se otevře, sestaví do PDF i archivuje stejně jako verze 3. */
    #[DataProvider('versions')]
    public function testStoredNegativeLineOpensInReportAndArchive(int $version): void
    {
        ['xml' => $xml] = $this->finalizeAsStoredBefore(version: $version);
        $service = $this->property('container')->get(TaxReturnService::class);
        self::assertSame('final', $service->getReturn($this->supplier, 2026, 'po', $this->actor)['return']['status']);
        $report = $service->reportSource($this->supplier, 2026, 'po');
        self::assertSame($xml, $report['xml']);
        self::assertContains(DppoReturnCalculator::NEGATIVE_LINE_STORED, $report['warnings']);
        $lines = array_column($report['computation']['result']['lines'], 'value', 'line');
        self::assertEquals([-19, 0], [$lines[120], $lines[62] ?? 0]);
        $container = $this->property('container');
        $sheet = $container->get(TaxReturnReportBuilder::class)->build($report);
        self::assertContains(DppoReturnCalculator::NEGATIVE_LINE_STORED, $sheet['warnings']);
        // Porovnání s tímto podaným XML přesun vysvětlí.
        $compared = $container->get(DppoReconciliationService::class)->reconcile($this->supplier, 2026, $xml);
        self::assertStringContainsString('zápornou částku na ř. 120.', implode(' ', $compared['warnings']));
        $different = array_values(array_filter($compared['diff']['rows'], static fn (array $row): bool => !$row['match']));
        self::assertSame([62, 70, 120, 170], array_column($different, 'line'));
        self::assertStringContainsString('v součtech na ř. 70 a 170', implode(' ', $compared['warnings']));
        $imported = $container->get(FiledDppoImporter::class)->preview($this->supplier, $xml);
        self::assertStringContainsString('zápornou částku na ř. 120.', implode(' ', $imported['notices']));
        self::assertSame($xml, $service->generateXml($this->supplier, 2026, 'po', $this->actor)['xml']);
        try {
            (new NonprofitDppoFilingGate($this->property('db')))->submission($this->supplier, ['form_code' => 'dppdp9', 'period_year' => 2026, 'xml_content' => $xml], true);
            self::fail('Přiznání se záporným řádkem se nesmí podat.');
        } catch (TaxReturnException $error) {
            self::assertSame('nonprofit_dppo_filing_negative_line', $error->errorCode);
        }
    }

    public static function versions(): array
    {
        return ['v3' => [3], 'v2' => [2]];
    }

    /** Záporné haléře jsou v přiznání nula: podat ho jde, po změně podkladů ne. */
    public function testReturnWithNegativeHellersOnlyIsFiledUntilSourcesChange(): void
    {
        ['xml' => $xml] = $this->finalizeAsStoredBefore(negative: [['-0.40', self::INTEREST]]);
        $db = $this->property('db');
        $gate = new NonprofitDppoFilingGate($db);
        $submission = ['form_code' => 'dppdp9', 'period_year' => 2026, 'xml_content' => $xml];
        self::assertArrayHasKey('filing_proof_hash', $gate->submission($this->supplier, $submission, true));
        self::assertNotContains(DppoReturnCalculator::NEGATIVE_LINE_STORED,
            $this->property('container')->get(TaxReturnService::class)->getReturn($this->supplier, 2026, 'po', $this->actor)['warnings']);
        $db->pdo()->prepare('UPDATE supplier SET company_name=? WHERE id=?')->execute(['Synthetic changed entity', $this->supplier]);
        try {
            $gate->submission($this->supplier, $submission, true);
            self::fail('Změněné podklady prošly.');
        } catch (TaxReturnException $error) {
            self::assertSame('nonprofit_dppo_filing_sources_changed', $error->errorCode);
        }
    }

    /**
     * Snížení na hranici původního základu 250 001 Kč: nové sestavení má kvůli zaokrouhlení o korunu méně a samo by ho
     * odmítlo. Podklady se nezměnily, úspora proto zůstává použitelná.
     */
    public function testSavingAtOriginalLimitStaysUsable(): void
    {
        $this->finalizeAsStoredBefore(250000, '250000.00', [['-0.50', self::GRANT], ['-0.50', self::INTEREST]], 250001);
        $this->nextPeriodCost();
        $source = $this->activeSaving(new NonprofitTaxSavingsService($this->property('db')));
        self::assertTrue($source['eligibility']['ready'], (string) $source['eligibility']['message']);
    }

    /** Starší přiznání se snížením na původním limitu jde znovu otevřít, snížit a podat; bez toho by ho podat nešlo nikdy. */
    public function testReturnAtOriginalLimitCanBeReopenedAndFiled(): void
    {
        $stored = $this->finalizeAsStoredBefore(250000, '250000.00', [['-0.50', self::GRANT], ['-0.50', self::INTEREST]], 250001);
        $gate = new NonprofitDppoFilingGate($this->property('db'));
        $submission = ['form_code' => 'dppdp9', 'period_year' => 2026];
        try {
            $gate->submission($this->supplier, $submission + ['xml_content' => $stored['xml']], true);
            self::fail('Přiznání se záporným řádkem podat nejde.');
        } catch (TaxReturnException $e) {
            self::assertSame('nonprofit_dppo_filing_negative_line', $e->errorCode);
        }
        $reconciliation = $this->property('container')->get(DppoReconciliationService::class);
        $compared = implode(' ', $reconciliation->reconcile($this->supplier, 2026, $stored['xml'])['warnings']);
        self::assertStringContainsString('porovnání proto počítá bez nich', $compared);
        self::assertStringContainsString('250 001 / 250 000', $compared);
        // Převzetí téhož souboru pošle uživatele finální přiznání nejdřív znovu otevřít, i když výpočet narazí na limit.
        try {
            $this->property('container')->get(FiledDppoImporter::class)->preview($this->supplier, $stored['xml']);
            self::fail('Do finálního přiznání převzít nejde.');
        } catch (TaxReturnException $e) {
            self::assertSame('return_finalized', $e->errorCode);
            self::assertStringContainsString('vraťte do rozpracovaného stavu', $e->getMessage());
            self::assertStringContainsString('250 001 / 250 000', $e->getMessage());
        }
        $service = $this->property('container')->get(TaxReturnService::class);
        $final = $service->getReturn($this->supplier, 2026, 'po', $this->actor);
        $draft = $service->reopen($this->supplier, 2026, 'po', $final['return']['row_version'], $this->actor);
        self::assertSame('draft', $draft['return']['status']);
        $draft = $service->saveInputs($this->supplier, 2026, 'po', ['nonprofit' => ['reduction_kc' => 250000, 'reduction_evidence' => 'Synthetic reduction election']],
            $draft['return']['row_version'], $this->actor, partial: true);
        $service->finalize($this->supplier, 2026, 'po', $draft['return']['row_version'], $this->actor,
            expectedNonprofitFilingProofHash: $draft['nonprofit_filing_proof_hash']);
        $xml = $service->buildXml($this->supplier, 2026, 'po')['xml'];
        self::assertStringContainsString('kc_ii72_62="1"', $xml);
        self::assertSame(0, $reconciliation->reconcile($this->supplier, 2026, $xml)['diff']['mismatched']);
        self::assertSame($draft['nonprofit_filing_proof_hash'], $gate->submission($this->supplier, $submission + ['xml_content' => $xml], true)['filing_proof_hash']);
    }

    /** Výnos a jeho úplné storno v témže období nic nevylučují, ř. 62 proto nevznikne. */
    public function testReversalInSamePeriodDoesNotReachLine62(): void
    {
        $this->profile('narrow_vpp');
        $original = $this->invoke('post', '602', '19.00');
        $this->negative['line:' . $original] = self::GRANT;
        $this->revenue('-19.00', self::GRANT, '2025-08-02');
        $reversal = substr((string) array_key_last($this->negative), strlen('line:'));
        $this->property('db')->pdo()->prepare('UPDATE journal_entries o JOIN journal_entry_lines ol ON ol.entry_id=o.id AND ol.id=?
            JOIN journal_entry_lines sl ON sl.id=? SET o.reversed_by=sl.entry_id')->execute([$original, $reversal]);
        $this->confirm('narrow_vpp');
        $values = array_column($this->property('container')->get(TaxReturnService::class)
            ->getReturn($this->supplier, 2026, 'po', $this->actor)['computed']['lines'], 'value', 'line');
        self::assertEquals([0, 0, 0, 0], [$values[10], $values[62] ?? 0, $values[101] ?? 0, $values[200]]);
    }

    /** Ztráta roku v příloze E odpovídá té podobě přiznání, se kterou se podklady porovnávají. */
    public function testLossAppendixFollowsComparedForm(): void
    {
        $this->property('db')->pdo()->prepare("UPDATE accounting_periods SET starts_on='2026-01-01', ends_on='2026-12-31' WHERE id=?")->execute([$this->period]);
        $this->profile('narrow_vpp');
        $this->revenue('-0.40', self::GRANT, '2026-08-01');
        $this->revenue('-0.40', self::INTEREST, '2026-08-01');
        $this->confirm('narrow_vpp');
        $service = $this->property('container')->get(TaxReturnService::class);
        $kept = $service->currentNonprofitProof($this->supplier, 2026, [], NonprofitDppoClassificationBridge::MOVED_LINES);
        $moved = $service->currentNonprofitProof($this->supplier, 2026, []);
        self::assertSame([-1.0, 0.0], array_map(static fn (array $record): float => array_column((new DppoReturnCalculator())
            ->compute($record['data'], $record['inputs'], $record['constants'])['lines'], 'value', 'line')[200], [$kept, $moved]));
        self::assertNotSame($kept['data']['loss_appendix']['proof_hash'], $moved['data']['loss_appendix']['proof_hash']);
    }

    /** Dodatečné přiznání, které jen přesune částku na ř. 62, nesmí tvrdit, že k němu není důvod. */
    public function testAmendedReturnMovesLineWithoutTaxDifference(): void
    {
        $this->finalizeAsStoredBefore();
        $service = $this->property('container')->get(TaxReturnService::class);
        $draft = $service->getReturn($this->supplier, 2026, 'po', $this->actor, 'dodatecne');
        $draft = $service->saveInputs($this->supplier, 2026, 'po', ['nonprofit' => ['reduction_kc' => 0, 'reduction_evidence' => 'Synthetic reduction election'],
            'd_zjist' => '2026-12-01'], $draft['return']['row_version'], $this->actor, 'dodatecne', partial: true);
        $values = array_column($draft['computed']['lines'], 'value', 'line');
        self::assertEquals([0, 19, 0], [$values[120] ?? 0, $values[62], $values[200]]);
        $warnings = implode(' ', $draft['warnings']);
        self::assertStringContainsString('§ 141 odst. 4 daňového řádu', $warnings);
        self::assertStringNotContainsString('není důvod', $warnings);
    }

    /** Haléřové částky v příloze: přesné složky a ř. 62 zaokrouhlený z jejich součtu, platné XSD. */
    public function testAppendixInXmlShowsExactAmounts(): void
    {
        $this->profile('narrow_vpp');
        $this->revenue('-0.40', self::GRANT);
        $this->revenue('-19.00', self::INTEREST);
        $this->confirm('narrow_vpp');
        $this->acceptAndDescribe();
        [$status, $xml] = $this->http('/api/tax-return/po/2026/xml/preview');
        self::assertSame(200, $status, $xml);
        self::assertSame('passed', (new XmlSchemaValidator())->validate($xml, 'dppdp9')['status']);
        self::assertStringContainsString('kc_ii72_62="19"', $xml);
        self::assertStringContainsString('t_prilohy="' . NonprofitDppoClassificationBridge::NEGATIVE_TEXTS[101] . ' (0,40 Kč)"', $xml);
        self::assertStringContainsString('t_prilohy="' . NonprofitDppoClassificationBridge::NEGATIVE_TEXTS[120] . ' (19,00 Kč)"', $xml);
    }

    /**
     * Daň zaúčtovaná na 591 (srážka z úroku) do výsledku před zdaněním ani do daňového posouzení nevstupuje: přesun na
     * ř. 62 by jinak základ daně zvýšil o částku, která ř. 10 nesnížila.
     */
    public function testWithholdingTaxOn591DoesNotReachLine62(): void
    {
        $pdo = $this->property('db')->pdo();
        $this->profile('narrow_vpp');
        $pdo->prepare("INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,'591','Synthetic 591','expense')")->execute([$this->supplier]);
        $accounts = $this->property('accounts');
        (new \ReflectionProperty($this->fixture, 'accounts'))->setValue($this->fixture, $accounts + ['591' => (int) $pdo->lastInsertId()]);
        $tax = (int) $this->invoke('post', '591', '3.00');
        $this->revenue('-19.00');
        [, , , $title, $facts] = self::lines()[self::INTEREST];
        $this->confirm('narrow_vpp', $title, $facts);
        $this->acceptAndDescribe();

        $computation = $this->property('container')->get(TaxReturnService::class)->getReturn($this->supplier, 2026, 'po', $this->actor);
        $values = array_column($computation['computed']['lines'], 'value', 'line');
        self::assertEquals([-19, 19, 0], [$values[10], $values[62], $values[200]]);
        self::assertNotContains('line:' . $tax, array_column($computation['podklady']['nonprofit']['bridge']['source_lines'], 'source_id'));
    }

    /** Daňovou úsporu z přiznání se záporným řádkem lze použít, dokud se podklady nezmění. */
    public function testSavingFromReturnWithNegativeLineStaysUsableUntilSourcesChange(): void
    {
        $db = $this->property('db');
        $savings = new NonprofitTaxSavingsService($db);
        ['snapshot_id' => $snapshotId] = $this->finalizeAsStoredBefore(300000);
        self::assertSame(-1900, (new TaxReturnRepository($db))->snapshot($this->supplier, $snapshotId)['snapshot_json']['podklady']['nonprofit_calculation']['data']['nonprofit']['bridge']['line_cents'][120]);
        [$next, $cost] = $this->nextPeriodCost();

        $source = $this->activeSaving($savings);
        self::assertSame($snapshotId, $source['source']['snapshot_id']);
        self::assertTrue($source['eligibility']['ready'], (string) $source['eligibility']['message']);
        self::assertSame([$cost], array_column($source['eligible_costs'], 'cost_line_id'));
        $input = ['cost_line_id' => $cost, 'amount_cents' => '2000000', 'purpose' => 'nonbusiness', 'evidence' => 'Synthetic proven cost-use'];
        $preview = $savings->previewUse($this->supplier, $source['source']['id'], $input);
        $savings->confirmUse($this->supplier, $source['source']['id'], $input, $preview['preview_hash'], $preview['head_hash'], 'saving-use', $this->actor);
        $due = $this->locked($savings, fn (): array => (new NonprofitTaxSavingsLedger($db))->due($this->supplier, $next));
        self::assertSame('2000000', $due['sources'][0]['used_cents']);

        $db->pdo()->prepare('UPDATE supplier SET company_name=? WHERE id=?')->execute(['Synthetic changed entity', $this->supplier]);
        $eligibility = $this->activeSaving($savings)['eligibility'];
        self::assertSame('nonprofit_dppo_filing_sources_changed', $eligibility['code']);
        self::assertStringContainsString('Podané přiznání opravte opravným nebo dodatečným přiznáním.', (string) $eligibility['message']);
    }

    /** Podané přiznání s konstantami, které už neplatí: dodatečné přiznání projde a úsporu z něj jde použít, jak radí hláška. */
    public function testAdditionalReturnMakesSavingUsableAfterConstantsChange(): void
    {
        $db = $this->property('db');
        $savings = new NonprofitTaxSavingsService($db);
        $this->finalizeAsStoredBefore(300000);
        [$next, $cost] = $this->nextPeriodCost();
        self::assertTrue($this->activeSaving($savings)['eligibility']['ready']);
        $constants = $this->property('container')->get(\MyInvoice\Repository\TaxConstantsRepository::class);
        $constants->upsert(2025, ['credit_taxpayer' => 30841] + $constants->forYear(2025));
        self::assertSame('nonprofit_dppo_filing_sources_changed', $this->activeSaving($savings)['eligibility']['code']);

        $service = $this->property('container')->get(TaxReturnService::class);
        $draft = $service->getReturn($this->supplier, 2026, 'po', $this->actor, 'dodatecne');
        $draft = $service->saveInputs($this->supplier, 2026, 'po', ['nonprofit' => ['reduction_kc' => 300000, 'reduction_evidence' => 'Synthetic reduction election'],
            'd_zjist' => '2026-12-01', 'amend_reason' => 'Synthetic reason'], $draft['return']['row_version'], $this->actor, 'dodatecne', partial: true);
        $final = $service->finalize($this->supplier, 2026, 'po', $draft['return']['row_version'], $this->actor, 'dodatecne',
            expectedNonprofitFilingProofHash: $draft['nonprofit_filing_proof_hash']);
        self::assertSame('final', $final['return']['status']);

        $source = $this->activeSaving($savings);
        self::assertSame((int) $final['return']['final_snapshot_id'], $source['source']['snapshot_id']);
        self::assertTrue($source['eligibility']['ready'], (string) $source['eligibility']['message']);
        $input = ['cost_line_id' => $cost, 'amount_cents' => '2000000', 'purpose' => 'nonbusiness', 'evidence' => 'Synthetic proven cost-use'];
        $preview = $savings->previewUse($this->supplier, $source['source']['id'], $input);
        $savings->confirmUse($this->supplier, $source['source']['id'], $input, $preview['preview_hash'], $preview['head_hash'], 'saving-use', $this->actor);
        self::assertSame('2000000', $this->locked($savings, fn (): array => (new NonprofitTaxSavingsLedger($db))->due($this->supplier, $next))['sources'][0]['used_cents']);
    }

    private function activeSaving(NonprofitTaxSavingsService $savings): array
    {
        return array_values(array_filter($savings->context($this->supplier)['sources'], static fn (array $row): bool => !$row['void']))[0];
    }

    private function locked(NonprofitTaxSavingsService $savings, \Closure $work): mixed
    {
        return (new \ReflectionMethod($savings, 'transaction'))->invoke($savings, $this->supplier, $work);
    }

    /** @return array{int, int} následující období a řádek nákladu, na který lze úsporu použít */
    private function nextPeriodCost(): array
    {
        $db = $this->property('db');
        $container = $this->property('container');
        $next = $container->get(AccountingPeriodRepository::class)->create($this->supplier, 2027, '2026-07-01', '2027-06-30');
        $legal = new NonprofitLegalProfileService($db);
        $profile = array_diff_key($legal->read($this->supplier, $this->period)['latest']['profile'], ['ruleset' => 1, 'reduction_band' => 1]);
        $legal->confirm($this->supplier, $next, ['expected_revision' => 0, 'idempotency_key' => 'next-legal',
            'reason' => 'Synthetic next-period legal review', 'profile' => $profile], $this->actor);
        $catalog = (new SystemDimensionCatalog($db))->ensureForFramework($this->supplier, '2026-08-01');
        $kind = $this->property('kind');
        $dimensions = [$catalog['activity']['id'] => $catalog['activity']['values']['main'], $catalog['activity_kind']['id'] => $kind,
            $catalog['tax_regime']['id'] => $catalog['tax_regime']['values']['subject']];
        $shared = ['amount' => '100000.00', 'dimensions' => $dimensions,
            'dimension_origins' => array_fill_keys(array_keys($dimensions), ['origin' => 'explicit', 'ref' => null])];
        $entry = (int) $container->get(PostingService::class)->postDocument($this->supplier, 'manual', null,
            [['account_code' => '518', 'side' => 'debit'] + $shared, ['account_code' => '221', 'side' => 'credit'] + $shared],
            ['entry_date' => '2026-08-01', 'posted_by' => $this->actor]);
        $j6 = $container->get(NonprofitTaxAssessmentService::class);
        $snapshot = $j6->read($this->supplier, $next)['snapshot'];
        $assessment = ['profile' => ['kind' => 'documented', 'entity_kind' => 'narrow_vpp', 'evidence' => 'Synthetic supported legal form'],
            'method' => ['mode' => 'documented_manual', 'valid_from' => '2026-07-01', 'valid_to' => '2027-06-30',
                'evidence' => 'Synthetic documented future-period classification', 'legal_basis' => 'zdp_18a_24_25'],
            'activities' => [$kind => ['evidence' => 'Synthetic statutory nonbusiness activity']], 'decisions' => [], 'funding' => []];
        foreach ($snapshot['sources'] as $row) {
            $assessment['decisions'][$row['id']] = ['title' => 'nonbusiness_cost', 'deductible_cents' => 0, 'final_regime' => 'subject',
                'evidence' => 'Synthetic qualifying statutory expense', 'legal_basis' => 'zdp_25'];
        }
        $j6->confirm($this->supplier, $next, $assessment, $snapshot['input_hash'], 'Synthetic qualified-cost review', 'next-j6', $this->actor);
        $line = $db->pdo()->prepare("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts c ON c.id=l.account_id WHERE l.entry_id=? AND c.account_code='518'");
        $line->execute([$entry]);
        return [$next, (int) $line->fetchColumn()];
    }

    /**
     * Snížení základu nad nulu přidá zdanitelný výnos a založí daňovou úsporu; ta patří ke konkrétnímu snapshotu
     * a nejde přepsat, původní podoba proto dostane vlastní revizi a vlastní úsporu.
     *
     * @param list<array{string, string}> $negative záporné výnosy a jejich klíč z {@see lines()}
     * @param ?int $storedReduction snížení původní podoby, liší-li se od nového sestavení
     * @return array{snapshot_id:int, xml:string, current:string, record:array<string,mixed>} snapshot v původní podobě, XML a důkaz nového sestavení
     */
    private function finalizeAsStoredBefore(int $reduction = 0, string $rent = '800000.00', array $negative = [['-19.00', self::INTEREST]], ?int $storedReduction = null, int $version = 3): array
    {
        $db = $this->property('db');
        $container = $this->property('container');
        $this->profile('narrow_vpp');
        if ($reduction > 0) {
            $this->invoke('post', '602', $rent);
        }
        foreach ($negative as [$amount, $kind]) $this->revenue($amount, $kind);
        $this->confirm('narrow_vpp');
        $this->acceptAndDescribe();
        $service = $container->get(TaxReturnService::class);
        $read = $service->getReturn($this->supplier, 2026, 'po', $this->actor);
        $draft = $service->saveInputs($this->supplier, 2026, 'po', ['nonprofit' => ['reduction_kc' => $reduction, 'reduction_evidence' => 'Synthetic reduction election']],
            $read['return']['row_version'], $this->actor, partial: true);
        $final = $service->finalize($this->supplier, 2026, 'po', $draft['return']['row_version'], $this->actor,
            expectedNonprofitFilingProofHash: $draft['nonprofit_filing_proof_hash']);
        $current = $service->buildXml($this->supplier, 2026, 'po')['xml'];
        (new NonprofitDppoFilingGate($db))->submission($this->supplier, ['form_code' => 'dppdp9', 'period_year' => 2026, 'xml_content' => $current], true);
        $snapshotId = (int) $final['return']['final_snapshot_id'];
        $record = (new TaxReturnRepository($db))->snapshot($this->supplier, $snapshotId)['snapshot_json']['podklady']['nonprofit_calculation'];
        if ($reduction === 0) {
            return ['snapshot_id' => $snapshotId, 'xml' => $this->rewriteAsStoredBefore($snapshotId, null, $version), 'current' => $current, 'record' => $record];
        }
        $savings = new NonprofitTaxSavingsService($db);
        $savings->preparePeriodReplacement($this->supplier, $this->period, $this->actor, 'stored-before');
        $copy = $db->pdo()->query('SELECT * FROM income_tax_return_snapshots WHERE id=' . $snapshotId)->fetch(\PDO::FETCH_ASSOC);
        unset($copy['id']);
        $copy['revision_no']++;
        $db->pdo()->prepare('INSERT INTO income_tax_return_snapshots(' . implode(',', array_keys($copy)) . ') VALUES(' . implode(',', array_fill(0, count($copy), '?')) . ')')
            ->execute(array_values($copy));
        $snapshotId = (int) $db->pdo()->lastInsertId();
        $db->pdo()->prepare('UPDATE income_tax_returns SET final_snapshot_id=? WHERE supplier_id=? AND id=?')
            ->execute([$snapshotId, $this->supplier, $copy['tax_return_id']]);
        $xml = $this->rewriteAsStoredBefore($snapshotId, $storedReduction);
        $this->locked($savings, fn (): ?array => (new NonprofitTaxSavingsLedger($db))->registerFinal($this->supplier, $snapshotId, $this->actor));
        return ['snapshot_id' => $snapshotId, 'xml' => $xml, 'current' => $current, 'record' => $record];
    }

    /** Přepíše finální snapshot do podoby, v jaké by vznikl před přesunem záporného řádku na ř. 62; vrátí jeho XML. */
    private function rewriteAsStoredBefore(int $snapshotId, ?int $reduction = null, int $version = 3): string
    {
        $db = $this->property('db');
        $snapshot = (new TaxReturnRepository($db))->snapshot($this->supplier, $snapshotId)['snapshot_json'];
        $record = $snapshot['podklady']['nonprofit_calculation'];
        if ($reduction !== null) {
            $record['inputs']['nonprofit']['reduction_kc'] = $reduction;
            $record['data']['nonprofit']['elections_hash'] = NonprofitTaxRules::hash($record['inputs']['nonprofit']);
            $db->pdo()->prepare("UPDATE income_tax_returns SET inputs=JSON_SET(inputs,'$.nonprofit.reduction_kc',CAST(? AS SIGNED)) WHERE supplier_id=? AND final_snapshot_id=?")
                ->execute([$reduction, $this->supplier, $snapshotId]);
        }
        $data = $record['data'];
        $data['nonprofit']['bridge'] = (new NonprofitDppoClassificationBridge())->build($data['nonprofit']['assessment']['result'], [], NonprofitDppoClassificationBridge::MOVED_LINES);
        $data['nonprofit'] = NonprofitDppoComputation::seal($data['nonprofit']);
        $data['source_manifest']['nonprofit_proof_hash'] = $data['nonprofit']['proof_hash'];
        $record = NonprofitDppoStoredProof::capture($data, $record['inputs'], $record['constants'], $record['entity_proof']);
        $computed = (new DppoReturnCalculator())->compute($record['data'], $record['inputs'], $record['constants']);
        if ($version === 2) {
            unset($record['form_manifest'], $record['line_coverage'], $record['proof_hash_mode'], $record['filing_proof_hash'], $record['data']['j6_receipt'],
                $record['data']['loss_appendix'], $record['data']['nonprofit']['j6_receipt'], $record['data']['source_manifest']['j6_receipt_hash'],
                $record['data']['source_manifest']['loss_appendix_hash']);
            $record['version'] = 2;
            $record['data']['nonprofit'] = NonprofitDppoComputation::seal($record['data']['nonprofit']);
            $record['data']['source_manifest']['nonprofit_proof_hash'] = $record['data']['nonprofit']['proof_hash'];
            $record['filing_proof_hash'] = NonprofitTaxRules::hash($record);
            $data = $record['data'];
        }
        $manifest = $data['source_manifest'] + ['nonprofit_filing_proof_hash' => $record['filing_proof_hash'],
            'nonprofit_data_manifest_hash' => NonprofitTaxRules::hash($data['source_manifest'])];
        $snapshot['computed'] = $computed;
        $snapshot['podklady']['nonprofit_calculation'] = $record;
        $snapshot['podklady']['source_manifest'] = $manifest;
        $xml = $this->property('container')->get(NonprofitDppoArchiveBuilder::class)->build($record, $computed)['xml'];
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $manifestJson = json_encode($manifest, $flags);
        $db->pdo()->prepare('UPDATE income_tax_return_snapshots SET snapshot_json=?,source_manifest=?,source_sha256=?,xml_content=?,xml_sha256=? WHERE supplier_id=? AND id=?')
            ->execute([json_encode($snapshot, $flags), $manifestJson, hash('sha256', $manifestJson), $xml, hash('sha256', $xml), $this->supplier, $snapshotId]);
        $db->pdo()->prepare('UPDATE income_tax_returns SET computed=? WHERE supplier_id=? AND final_snapshot_id=?')
            ->execute([json_encode($snapshot, $flags), $this->supplier, $snapshotId]);
        return $xml;
    }

    private function profile(string $kind): void
    {
        (new NonprofitLegalProfileService($this->property('db')))->confirm($this->supplier, $this->period, ['expected_revision' => 0,
            'idempotency_key' => 'legal', 'reason' => 'Synthetic review', 'profile' => ['kind' => $kind,
                'entity_type' => $kind === 'svj' ? 'svj' : 'association', 'main_activity_nonbusiness' => true, 'legal_basis' => 'zdp_17a',
                'evidence' => 'Synthetic statutes']], $this->actor);
    }

    /** Akceptace výpočtu 504 a příloha závěrky, bez nichž se XML nesestaví. */
    private function acceptAndDescribe(): void
    {
        NonprofitDppoAcceptanceFixture::accept($this->property('db'), $this->supplier, $this->actor);
        $notes = $this->property('container')->get(StatementNotesService::class);
        foreach ($notes->build($this->supplier, $this->period)['sections'] as $section) {
            $notes->saveSection($this->supplier, 2026, $section['key'], 'Synthetic reviewed disclosure', $this->actor);
        }
    }

    /** Záporný výnos se účtuje obráceně: debet 602 proti kreditu 221. */
    private function revenue(string $amount, ?string $kind = null, string $date = '2025-08-01'): void
    {
        $line = $this->invoke('post', '602', ltrim($amount, '-'), $date);
        $this->negative['line:' . $line] = $kind;
        $this->flip($line);
    }

    private function flip(int|string $line): void
    {
        $pdo = $this->property('db')->pdo();
        $entry = (int) $pdo->query('SELECT entry_id FROM journal_entry_lines WHERE id=' . (int) $line)->fetchColumn();
        $pdo->prepare('UPDATE journal_entries SET posted_at=NULL WHERE id=?')->execute([$entry]);
        $pdo->prepare("UPDATE journal_entry_lines SET side=IF(side='debit','credit','debit') WHERE entry_id=?")->execute([$entry]);
        $pdo->prepare('UPDATE journal_entries SET posted_at=NOW() WHERE id=?')->execute([$entry]);
    }

    private function confirm(string $profile, string $title = '', array $facts = []): void
    {
        $j6 = $this->property('container')->get(NonprofitTaxAssessmentService::class);
        $snapshot = $j6->read($this->supplier, $this->period)['snapshot'];
        $assessment = ['profile' => ['kind' => $profile, 'evidence' => 'Synthetic status'],
            'activities' => [$this->property('kind') => ['evidence' => 'Synthetic activity']], 'decisions' => [], 'funding' => []];
        foreach ($snapshot['sources'] as $row) {
            [, , , $rowTitle, $rowFacts] = isset($this->negative[$row['id']]) ? self::lines()[$this->negative[$row['id']]] : [0, '', '', $title, $facts];
            $rowFacts = ($rowFacts['withholding_cents'] ?? null) === 0 ? ['gross_interest_cents' => $row['amount_cents']] + $rowFacts : $rowFacts;
            $assessment['decisions'][$row['id']] = array_key_exists($row['id'], $this->negative)
                ? ['title' => $rowTitle, 'evidence' => 'Synthetic title', 'facts' => $rowFacts]
                : ['title' => $row['kind'] === 'expense' ? 'cost' : 'rent', 'evidence' => 'Synthetic title', 'legal_basis' => 'zdp_24_1', 'deductible_cents' => 0];
        }
        $j6->confirm($this->supplier, $this->period, $assessment, $snapshot['input_hash'], 'Synthetic review', 'j6', $this->actor);
    }

    private function invoke(string $method, mixed ...$arguments): mixed
    {
        return (new \ReflectionMethod($this->fixture, $method))->invoke($this->fixture, ...$arguments);
    }

    private function property(string $name): mixed
    {
        return (new \ReflectionProperty($this->fixture, $name))->getValue($this->fixture);
    }

    /** @return array{int, string} */
    private function http(string $path): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', $path)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'accountant'])
            ->withAttribute('auth.effective_role', new EffectiveRole(124, 'Synthetic DPPO', 'staff', true,
                ['accounting' => 2, 'reports' => 2, 'reports.export' => 2], null))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(TenantDomainMiddleware::ATTR_CONTEXT, new TenantDomainContext('canonical', 'example.test', 'https://example.test'));
        $response = $this->app->handle($request);
        return [$response->getStatusCode(), (string) $response->getBody()];
    }
}
