<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Action\Tax\Return\TaxReturnAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\TaxProfileRepository;
use MyInvoice\Repository\TaxReturnRepository;
use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Rozdílový blok dodatečného přiznání vychází z doloženě podaného přiznání, ne z posledního
 * finalizovaného. DPPO 500 a DPFO přes akce až do XML; rámec 504 je v {@see NonprofitDppoNativeWorkflowTest}.
 */
#[Group('integration')]
final class AmendedReturnFiledBaselineHttpTest extends TestCase
{
    private const YEAR = 2047;

    private Connection $db;
    private TaxReturnAction $action;
    private TaxSubmissionRepository $submissions;
    private TaxProfileRepository $profiles;
    private int $supplierId = 0;
    private int $userId = 0;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->action = $container->get(TaxReturnAction::class);
        $this->submissions = $container->get(TaxSubmissionRepository::class);
        $this->profiles = $container->get(TaxProfileRepository::class);
        $pdo = $this->db->pdo();
        self::assertStringEndsWith('_test', (string) $pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $pdo->beginTransaction();
        $constants = ['year' => self::YEAR] + \MyInvoice\Service\Tax\TaxConstants::forYear(2026);
        $pdo->prepare('INSERT INTO tax_constants (year, data) VALUES (?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data)')
            ->execute([self::YEAR, json_encode($constants, JSON_UNESCAPED_UNICODE)]);
        $pdo->exec(
            "INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id,
                                   taxpayer_type, ic, dic, financial_office_code, cz_nace_code, opr_jmeno, opr_prijmeni, opr_postaveni)
             SELECT 'Syntetická firma', 'Zkušební 123/4', 'Vzorov', '10000',
                    (SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1), 'amended@example.com',
                    (SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1), (SELECT id FROM vat_rates ORDER BY id LIMIT 1),
                    'po', '12345678', 'CZ12345678', '451', '62020', 'Jan', 'Novák', 'jednatel'"
        );
        $this->supplierId = (int) $pdo->lastInsertId();
        $container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
        $container->get(AccountingPeriodRepository::class)->create($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    public static function types(): array
    {
        return ['DPPO 500' => ['po'], 'DPFO' => ['fo']];
    }

    /** Podané řádné, vrácené, přepočtené a znovu finalizované: základem zůstává podaná daň. */
    #[DataProvider('types')]
    public function testRecalculatedRegularDoesNotReplaceTheFiledTax(string $type): void
    {
        $this->prepare($type);
        $filed = $this->finalize($type, 'radne', 1, 600000);
        $this->file($type, 'radne');
        $this->reopen($type, 'radne');
        self::assertSame($filed, (float) $this->get($type, 'dodatecne', 1)['last_known_tax_suggested'], 'Vrácení podání neruší.');
        $recalculated = $this->finalize($type, 'radne', 1, 700000);
        self::assertGreaterThan($filed, $recalculated);
        self::assertSame($recalculated, (new \MyInvoice\Repository\TaxReturnRepository($this->db))->findLastKnownTax($this->supplierId, self::YEAR, $type, false),
            'Uzávěrka účtuje poslední finální výpočet, ne podanou daň.');

        $draft = $this->get($type, 'dodatecne', 1);
        self::assertSame($filed, (float) $draft['last_known_tax_suggested']);
        $this->finalize($type, 'dodatecne', 1, 700000);
        $this->assertBlock($type, 1, $recalculated, $filed);
        self::assertStringContainsString('jiné částky než podané', $this->warnings($type, 1));
    }

    #[DataProvider('types')]
    public function testUnfiledCorrectiveIsIgnoredUntilFiled(string $type): void
    {
        $this->prepare($type);
        $filed = $this->finalize($type, 'radne', 1, 600000);
        $this->file($type, 'radne');
        $corrective = $this->finalize($type, 'opravne', 1, 700000);
        self::assertSame($filed, (float) $this->get($type, 'dodatecne', 1)['last_known_tax_suggested']);

        $id = $this->file($type, 'opravne', '2048-04-02 10:00:00');
        self::assertSame($corrective, (float) $this->get($type, 'dodatecne', 1)['last_known_tax_suggested']);
        $this->db->pdo()->prepare("UPDATE tax_submissions SET status = 'rejected' WHERE id = ?")->execute([$id]);
        self::assertSame($filed, (float) $this->get($type, 'dodatecne', 1)['last_known_tax_suggested'], 'Odmítnuté podání daň nestanoví.');
    }

    #[DataProvider('types')]
    public function testSecondAdditionalReturnSkipsUnfiledFirst(string $type): void
    {
        $this->prepare($type);
        $regular = $this->finalize($type, 'radne', 1, 600000);
        $this->file($type, 'radne');
        $first = $this->finalize($type, 'dodatecne', 1, 700000);
        self::assertSame($regular, (float) $this->get($type, 'dodatecne', 2)['last_known_tax_suggested']);
        $second = $this->finalize($type, 'dodatecne', 2, 800000);
        $this->assertBlock($type, 2, $second, $regular);

        // Podání č. 1 už finalizované č. 2 nemění, po vrácení se ale rozdíl počítá proti němu.
        $this->file($type, 'dodatecne', '2048-08-01 10:00:00', 1);
        $this->assertBlock($type, 2, $second, $regular);
        self::assertSame($regular, (float) $this->get($type, 'dodatecne', 2)['last_known_tax_suggested']);
        $this->reopen($type, 'dodatecne', 2);
        self::assertSame($first, (float) $this->get($type, 'dodatecne', 2)['last_known_tax_suggested']);
    }

    /** Vrácené podané dodatečné č. 1 nemá za základ samo sebe. */
    #[DataProvider('types')]
    public function testReopenedFiledAdditionalReturnIsNotItsOwnBaseline(string $type): void
    {
        $this->prepare($type);
        $regular = $this->finalize($type, 'radne', 1, 600000);
        $this->file($type, 'radne');
        $this->finalize($type, 'dodatecne', 1, 700000);
        $this->file($type, 'dodatecne', '2048-08-01 10:00:00', 1);
        $this->reopen($type, 'dodatecne', 1);
        $again = $this->finalize($type, 'dodatecne', 1, 800000);
        $this->assertBlock($type, 1, $again, $regular);
    }

    public function testChangedLossUsesTheFiledLoss(): void
    {
        $this->prepare('po');
        $this->finalize('po', 'radne', 1, -300000);
        $this->file('po', 'radne');
        $this->reopen('po', 'radne');
        $this->finalize('po', 'radne', 1, -320000);
        self::assertSame(300000.0, (float) $this->get('po', 'dodatecne', 1)['last_known_loss_suggested']);
        $this->finalize('po', 'dodatecne', 1, -320000);
        $xml = $this->xml('po', 'dodatecne', 1);
        self::assertStringContainsString('kc_dppiv4="320000"', $xml);
        self::assertStringContainsString('kc_dppiv5="300000"', $xml);
        self::assertStringContainsString('kc_dppiv6="20000"', $xml);
    }

    /** Bez dokladu o podání platí dosavadní chování, jen s upozorněním. */
    #[DataProvider('types')]
    public function testWithoutEvidenceTheFinalReturnIsUsedWithNotice(string $type): void
    {
        $this->prepare($type);
        $final = $this->finalize($type, 'radne', 1, 600000);
        $draft = $this->get($type, 'dodatecne', 1);
        self::assertSame($final, (float) $draft['last_known_tax_suggested']);
        self::assertStringContainsString('nemá doklad o podání', implode("\n", $draft['warnings']));

        // Formulář předvyplněnou částku uloží jako ruční, upozornění přesto zůstane.
        $saved = $this->put($type, 'dodatecne', 1, ['last_known_tax' => $final]);
        self::assertStringContainsString('nemá doklad o podání', implode("\n", $saved['warnings']));

        // Totéž po přepočtu řádného, kdy uložená částka už nesouhlasí.
        $this->reopen($type, 'radne');
        $this->finalize($type, 'radne', 1, 700000);
        self::assertStringContainsString('se liší od finálního přiznání', $this->warnings($type, 1));
        self::assertStringContainsString('nemá doklad o podání', $this->warnings($type, 1));
    }

    /** Doložené podání samotného počítaného přiznání doklad o předchozím nenahrazuje. */
    #[DataProvider('types')]
    public function testOnlyOwnFilingFallsBackToTheEarlierFinal(string $type): void
    {
        $this->prepare($type);
        $regular = $this->finalize($type, 'radne', 1, 600000);
        $this->finalize($type, 'dodatecne', 1, 700000);
        $this->finalize($type, 'dodatecne', 2, 800000);
        $this->file($type, 'dodatecne', '2048-08-01 10:00:00', 1);
        $this->reopen($type, 'dodatecne', 1);
        self::assertSame($regular, (float) $this->get($type, 'dodatecne', 1)['last_known_tax_suggested'], 'Ani finální č. 2 není základem č. 1.');
        self::assertStringContainsString('nemá doklad o podání', $this->warnings($type, 1));
    }

    #[DataProvider('types')]
    public function testDifferenceNoticeIgnoresFinalReturnsReplacedByTheFiledOne(string $type): void
    {
        $this->prepare($type);
        $this->finalize($type, 'radne', 1, 600000);
        $this->file($type, 'radne');
        $corrective = $this->finalize($type, 'opravne', 1, 700000);
        $this->file($type, 'opravne', '2048-03-20 10:00:00');
        $this->reopen($type, 'opravne');
        self::assertSame($corrective, (float) $this->get($type, 'dodatecne', 1)['last_known_tax_suggested']);
        self::assertStringNotContainsString('jiné částky než podané', $this->warnings($type, 1));

        // Pozdější finální dodatečné přepočtené opravné nezakryje.
        $this->finalize($type, 'opravne', 1, 750000);
        $this->finalize($type, 'dodatecne', 1, 700000);
        $this->finalize($type, 'dodatecne', 2, 800000);
        $this->reopen($type, 'dodatecne', 1);
        self::assertStringContainsString('jiné částky než podané', $this->warnings($type, 1));
    }

    /** Nové opravné nahrazuje předchozí opravné: rozhoduje čas podání, bez něj se pořadí neodhaduje. */
    #[DataProvider('types')]
    public function testLaterOfTwoFiledCorrectivesWins(string $type): void
    {
        $this->prepare($type);
        $this->finalize($type, 'opravne', 1, 600000);
        $first = $this->file($type, 'opravne', '2048-03-20 10:00:00');
        $this->reopen($type, 'opravne');
        $later = $this->finalize($type, 'opravne', 1, 700000);
        $this->file($type, 'opravne', '2048-03-10 10:00:00');
        self::assertNotSame($later, (float) $this->get($type, 'dodatecne', 1)['last_known_tax_suggested'], 'Rozhoduje čas podání, ne pořadí v archivu.');
        $time = $this->db->pdo()->prepare('UPDATE tax_submissions SET submitted_at = ? WHERE id = ?');
        $time->execute(['2048-03-01 10:00:00', $first]);
        self::assertSame($later, (float) $this->get($type, 'dodatecne', 1)['last_known_tax_suggested']);
        $time->execute([null, $first]);
        self::assertNull($this->get($type, 'dodatecne', 1)['last_known_tax_suggested']);
    }

    /** Finální přiznání bez uloženého výpočtu se dopočítává, základ rozdílu mu ale pozdější podání nemění. */
    public function testFinalWithoutStoredComputationKeepsItsBaseline(): void
    {
        $this->finalize('po', 'radne', 1, 600000);
        $this->file('po', 'radne');
        $this->reopen('po', 'radne');
        $recalculated = $this->finalize('po', 'radne', 1, 700000);
        $this->finalize('po', 'dodatecne', 1, 800000);
        $this->db->pdo()->prepare("UPDATE income_tax_returns SET computed = NULL, final_snapshot_id = NULL WHERE supplier_id = ? AND variant = 'dodatecne'")
            ->execute([$this->supplierId]);
        self::assertSame($recalculated, (float) $this->get('po', 'dodatecne', 1)['computed']['amendment']['last_known_tax']);
    }

    public function testFilingOfAnotherCompanyIsIgnored(): void
    {
        $final = $this->finalize('po', 'radne', 1, 600000);
        $xml = $this->xml('po', 'radne', 1);
        $other = (int) $this->db->pdo()->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        self::assertNotSame($this->supplierId, $other);
        $id = $this->submissions->archive($other, 'dppdp9', self::YEAR, null, null, $xml, [], 'passed', [], $this->userId);
        $this->submissions->markSubmitted($id, $other, '2048-03-01 10:00:00', 'TEST-O', $this->userId);
        $draft = $this->get('po', 'dodatecne', 1);
        self::assertSame($final, (float) $draft['last_known_tax_suggested']);
        self::assertStringContainsString('nemá doklad o podání', implode("\n", $draft['warnings']));
    }

    public static function foreignXml(): array
    {
        return [
            'jen ř. 220' => ['kc_ii_220="-5000"', [0.0, 5000.0]],
            'ztráta se samostatným základem bez ř. 340' => ['kc_ii200_200="-5000" kc_ii_335="7500"', null],
            'zisk bez ř. 340' => ['kc_ii200_200="5000"', null],
            'zisk' => ['kc_ii200_200="5000" kc_ii_340="1050"', [1050.0, 0.0]],
        ];
    }

    #[DataProvider('foreignXml')]
    public function testForeignDppoXmlIsReadOnlyWhenComplete(string $lines, ?array $expected): void
    {
        $xml = '<Pisemnost><DPPDP9><VetaD dokument="DP9" dapdpp_forma="B"/><VetaO ' . $lines . '/></DPPDP9></Pisemnost>';
        $id = $this->submissions->archive($this->supplierId, 'dppdp9', self::YEAR, null, null, $xml, [], 'passed', [], $this->userId);
        $this->submissions->markSubmitted($id, $this->supplierId, '2048-03-01 10:00:00', 'TEST-F', $this->userId);
        $draft = $this->get('po', 'dodatecne', 1);
        $expected === null ? self::assertNull($draft['last_known_tax_suggested'])
            : self::assertSame($expected, [(float) $draft['last_known_tax_suggested'], (float) $draft['last_known_loss_suggested']]);
    }

    #[DataProvider('types')]
    public function testManualValueWins(string $type): void
    {
        $this->prepare($type);
        $filed = $this->finalize($type, 'radne', 1, 600000);
        $this->file($type, 'radne');
        $saved = $this->put($type, 'dodatecne', 1, ['last_known_tax' => 12345]);
        self::assertSame(12345.0, (float) $saved['computed']['amendment']['last_known_tax']);
        self::assertStringContainsString('se liší od podaného přiznání', implode("\n", $saved['warnings']));
        $saved = $this->put($type, 'dodatecne', 1, ['last_known_tax' => $filed]);
        self::assertStringNotContainsString('se liší od podaného přiznání', implode("\n", $saved['warnings']));
    }

    /** Podané XML bez snímku nese částky samo. */
    #[DataProvider('types')]
    public function testFiledXmlWithoutSnapshotSuppliesTheValues(string $type): void
    {
        $this->prepare($type);
        $filed = $this->finalize($type, 'radne', 1, 600000);
        $this->file($type, 'radne');
        $this->reopen($type, 'radne');
        $this->db->pdo()->prepare('DELETE FROM income_tax_return_snapshots WHERE supplier_id = ?')->execute([$this->supplierId]);
        $this->finalize($type, 'radne', 1, 700000);
        self::assertSame($filed, (float) $this->get($type, 'dodatecne', 1)['last_known_tax_suggested']);
    }

    public function testFiledXmlWithoutSnapshotSuppliesTheLoss(): void
    {
        $this->prepare('po');
        $this->finalize('po', 'radne', 1, -300000);
        $this->file('po', 'radne');
        $this->reopen('po', 'radne');
        $this->db->pdo()->prepare('DELETE FROM income_tax_return_snapshots WHERE supplier_id = ?')->execute([$this->supplierId]);
        $draft = $this->get('po', 'dodatecne', 1);
        self::assertSame([0.0, 300000.0], [(float) $draft['last_known_tax_suggested'], (float) $draft['last_known_loss_suggested']]);
    }

    /** Starší XML bez snímku drží pořadí jen vazbou na poslední stažení, nové stažení ho nesmí ztratit. */
    #[DataProvider('types')]
    public function testLegacyFiledAdditionalReturnKeepsItsOrderAfterNewDownload(string $type): void
    {
        $this->prepare($type);
        $this->finalize($type, 'radne', 1, 600000);
        $this->file($type, 'radne');
        $filed = $this->finalize($type, 'dodatecne', 1, 700000);
        $id = $this->file($type, 'dodatecne', '2048-08-01 10:00:00');
        $this->dropSnapshot($id);
        $summary = '{"base":1,"warnings":["starší"],"variant":"dodatecne"}';
        $this->db->pdo()->prepare('UPDATE tax_submissions SET summary_json = ? WHERE id = ?')->execute([$summary, $id]);
        self::assertSame($filed, (float) $this->get($type, 'dodatecne', 2)['last_known_tax_suggested']);

        $this->reopen($type, 'dodatecne', 1);
        self::assertGreaterThan($filed, $this->finalize($type, 'dodatecne', 1, 750000));
        $this->xml($type, 'dodatecne', 1);
        self::assertSame($filed, (float) $this->get($type, 'dodatecne', 2)['last_known_tax_suggested']);
        $stored = $this->db->pdo()->prepare('SELECT summary_json FROM tax_submissions WHERE id = ?');
        $stored->execute([$id]);
        self::assertSame(json_decode($summary, true) + ['variant_seq' => 1], json_decode((string) $stored->fetchColumn(), true));
    }

    /** Dvě dodatečná se stejným obsahem mají stejný otisk, podané č. 1 se nesmí vydávat za č. 2. */
    #[DataProvider('types')]
    public function testFiledReturnIsNotMistakenForItsTwin(string $type): void
    {
        $this->prepare($type);
        $this->finalize($type, 'radne', 1, 600000);
        $this->file($type, 'radne');
        $filed = $this->finalize($type, 'dodatecne', 1, 700000);
        $this->finalize($type, 'dodatecne', 2, 700000);
        self::assertSame($this->xml($type, 'dodatecne', 1), $this->xml($type, 'dodatecne', 2));
        $this->file($type, 'dodatecne', '2048-08-01 10:00:00');
        $this->reopen($type, 'dodatecne', 2);
        self::assertSame($filed, (float) $this->get($type, 'dodatecne', 2)['last_known_tax_suggested']);
    }

    /** Nové XML nese pořadí samo, bez snímku i bez vazby na poslední stažení. */
    #[DataProvider('types')]
    public function testArchivedXmlCarriesItsOrder(string $type): void
    {
        $this->prepare($type);
        $this->finalize($type, 'radne', 1, 600000);
        $this->file($type, 'radne');
        $filed = $this->finalize($type, 'dodatecne', 1, 700000);
        $this->dropSnapshot($this->file($type, 'dodatecne', '2048-08-01 10:00:00'));
        $this->db->pdo()->prepare('UPDATE income_tax_returns SET last_submission_id = NULL WHERE supplier_id = ?')->execute([$this->supplierId]);
        self::assertSame($filed, (float) $this->get($type, 'dodatecne', 2)['last_known_tax_suggested']);
    }

    /** Z nečitelného XML ani z dodatečného neznámého pořadí se nic neodhaduje. */
    #[DataProvider('types')]
    public function testUnreadableOrUnorderedFilingIsNotGuessed(string $type): void
    {
        $this->prepare($type);
        $regular = $this->finalize($type, 'radne', 1, 600000);
        $this->file($type, 'radne');
        $this->get($type, 'dodatecne', 1);
        $form = $type === 'po' ? 'DPPDP9' : 'DPFDP7';
        $attribute = $type === 'po' ? 'dapdpp_forma' : 'dap_typ';
        $archive = function (string $xml) use ($form): int {
            $id = $this->submissions->archive($this->supplierId, strtolower($form), self::YEAR, null, null, $xml, [], 'passed', [], $this->userId);
            $this->submissions->markSubmitted($id, $this->supplierId, '2048-09-01 10:00:00', 'TEST-X', $this->userId);
            return $id;
        };

        $archive("<Pisemnost><$form><VetaD $attribute=\"D\"/></$form></Pisemnost>");
        self::assertSame($regular, (float) $this->get($type, 'dodatecne', 1)['last_known_tax_suggested'], 'Před č. 1 žádné dodatečné není.');
        $draft = $this->get($type, 'dodatecne', 2);
        self::assertNull($draft['last_known_tax_suggested']);
        self::assertStringContainsString('nejde spolehlivě určit', implode("\n", $draft['warnings']));

        $archive('<rozbité');
        self::assertNull($this->get($type, 'dodatecne', 1)['last_known_tax_suggested']);
        $this->put($type, 'dodatecne', 1, ['last_known_tax' => 1000, 'last_known_loss' => 0]);
        self::assertStringContainsString('nejde ověřit', $this->warnings($type, 1));

        // Finalizovat jde i bez zadané částky, rozdíl je pak proti nule a upozornění v přiznání zůstane.
        $new = $this->finalize($type, 'dodatecne', 2, 700000);
        $this->assertBlock($type, 2, $new, 0.0);
        self::assertStringContainsString('jinak se rozdíl počítá proti nule', $this->warnings($type, 2));
    }

    /** Formulář nezměněné předvyplnění posílá jako null: koncept se po zaznamenání podání řídí jím. */
    #[DataProvider('types')]
    public function testSavedDraftFollowsLaterFiling(string $type): void
    {
        $this->prepare($type);
        $filed = $this->finalize($type, 'radne', 1, 600000);
        $id = $this->file($type, 'radne');
        $this->db->pdo()->prepare("UPDATE tax_submissions SET status = 'generated', submission_ref = NULL, submitted_by = NULL WHERE id = ?")->execute([$id]);
        $this->reopen($type, 'radne');
        $new = $this->finalize($type, 'radne', 1, 700000);
        // Starý koncept s uloženou částkou: vymazání pole vrátí odvození.
        $this->put($type, 'dodatecne', 1, ['last_known_tax' => $new]);
        $saved = $this->put($type, 'dodatecne', 1, ['last_known_tax' => null]);
        self::assertSame($new, (float) $saved['computed']['amendment']['last_known_tax']);

        $this->submissions->markSubmitted($id, $this->supplierId, '2048-03-01 10:00:00', 'TEST-L', $this->userId);
        $this->finalize($type, 'dodatecne', 1, 700000);
        $this->assertBlock($type, 1, $new, $filed);
    }

    /** Potvrzená částka shodná s návrhem je ruční a přepočet řádného ji nezmění. */
    public function testConfirmedAmountSurvivesRecalculation(): void
    {
        $filed = $this->finalize('po', 'radne', 1, 600000);
        $this->put('po', 'dodatecne', 1, ['last_known_tax' => $filed]);
        $this->reopen('po', 'radne');
        $new = $this->finalize('po', 'radne', 1, 700000);
        $draft = $this->get('po', 'dodatecne', 1);
        self::assertSame($filed, (float) $draft['computed']['amendment']['last_known_tax']);
        self::assertStringContainsString('se liší od finálního přiznání', implode("\n", $draft['warnings']));
        $this->finalize('po', 'dodatecne', 1, 700000);
        $this->assertBlock('po', 1, $new, $filed);
    }

    public function testManualLossWins(): void
    {
        $this->finalize('po', 'radne', 1, -300000);
        $this->file('po', 'radne');
        $saved = $this->put('po', 'dodatecne', 1, ['last_known_loss' => 250000]);
        self::assertSame(250000.0, (float) $saved['computed']['amendment']['last_known_loss']);
        self::assertStringContainsString('se liší od podaného přiznání', implode("\n", $saved['warnings']));
    }

    /** Pokyny DPFDP7 k ř. 78 a 79: daňový bonus se uvádí záporně, rozdíl 45 612 → 15 204 je tedy vrácení 30 408 Kč. */
    public function testAdditionalReturnCountsChildBonusOnBothSides(): void
    {
        $this->prepare('fo');
        $this->children(3);
        $this->finalize('fo', 'radne', 1, 200000);
        $this->file('fo', 'radne');
        self::assertSame(-45612.0, (float) $this->get('fo', 'dodatecne', 1)['last_known_tax_suggested']);

        $this->children(1);
        $this->finalize('fo', 'dodatecne', 1, 200000);
        $this->assertBlock('fo', 1, -15204.0, -45612.0);
        self::assertStringNotContainsString('nemění poslední známou daň', $this->warnings('fo', 1));
        $computed = $this->get('fo', 'dodatecne', 1)['computed'];
        self::assertEquals([0, -15204], [$computed['tax'], $computed['balance_due']], 'Daň ř. 74 ani doplatek se nemění.');

        // Druhé dodatečné vychází z prvního, po smazání snímků z podaného XML.
        $this->file('fo', 'dodatecne', '2048-08-01 10:00:00', 1);
        self::assertSame(-15204.0, (float) $this->get('fo', 'dodatecne', 2)['last_known_tax_suggested']);
        $this->reopen('fo', 'dodatecne', 1);
        $this->reopen('fo', 'radne', 1);
        $this->db->pdo()->prepare('DELETE FROM income_tax_return_snapshots WHERE supplier_id = ?')->execute([$this->supplierId]);
        self::assertSame(-45612.0, (float) $this->get('fo', 'dodatecne', 1)['last_known_tax_suggested']);
    }

    /** Ř. 75 = ř. 74 + ř. 74a: daň ze samostatného základu podle § 16a patří do nové i poslední známé daně. */
    public function testAdditionalReturnCountsSeparateBaseTax(): void
    {
        $this->prepare('fo');
        $this->finalize('fo', 'radne', 1, 100000, ['s16a_separate_base' => 100000]);
        $this->file('fo', 'radne');
        $this->finalize('fo', 'dodatecne', 1, 100000, ['s16a_separate_base' => 120000]);
        $this->assertBlock('fo', 1, 18000.0, 15000.0);
        self::assertStringContainsString('§ 16a, kterou v EPO doplňujete ručně', $this->warnings('fo', 1));
    }

    /** Ř. 81 až 83: ztráta bez znaménka, snížení ztráty záporně; ř. 78 až 80 s nulovou daní. */
    public function testAdditionalPersonalReturnReportsLoss(): void
    {
        $this->prepare('fo');
        $this->finalize('fo', 'radne', 1, 0, ['s9_rental' => ['income' => 0, 'expenses' => 300000]]);
        $this->file('fo', 'radne');
        self::assertSame(300000.0, (float) $this->get('fo', 'dodatecne', 1)['last_known_loss_suggested']);
        $loss = ['s9_rental' => ['income' => 0, 'expenses' => 200000]];
        $saved = $this->put('fo', 'dodatecne', 1, $loss + ['last_known_loss' => 250000]);
        self::assertEquals(-50000, $saved['computed']['amendment']['loss_difference'], 'Ruční ztráta má přednost.');
        $this->finalize('fo', 'dodatecne', 1, 0, $loss + ['last_known_loss' => null]);
        $xml = $this->xml('fo', 'dodatecne', 1);
        foreach (['kc_pzdp="0"', 'kc_zjidp="0"', 'kc_rozdil_dp="0"', 'kc_pzzt="300000"', 'kc_zjizt="200000"', 'kc_rozdil_zt="-100000"', 'kc_dztrata="200000"'] as $attribute) {
            self::assertStringContainsString($attribute, $xml);
        }
        self::assertStringNotContainsString('kc_pzdp', $this->xml('fo', 'radne', 1), 'Řádné přiznání 6. oddíl nemá.');
        $this->file('fo', 'dodatecne', '2048-08-01 10:00:00', 1);
        $this->dropSnapshot((int) (new TaxReturnRepository($this->db))->find($this->supplierId, self::YEAR, 'fo', 'dodatecne', 1)['last_submission_id']);
        self::assertSame(200000.0, (float) $this->get('fo', 'dodatecne', 2)['last_known_loss_suggested'], 'Ztrátu nese i podané XML.');
    }

    /** Starší uložený výpočet: celkovou daň složí z údajů, které nese, a bez bonusu ji neuhodne. */
    public function testStoredComputationWithoutFinalTaxIsNotGuessed(): void
    {
        $this->prepare('fo');
        $this->children(1);
        $this->finalize('fo', 'radne', 1, 200000);
        $stored = $this->db->pdo()->prepare("UPDATE income_tax_returns SET computed = JSON_REMOVE(computed, '$.computed.summary.final_tax') WHERE supplier_id = ? AND variant = 'radne'");
        $stored->execute([$this->supplierId]);
        self::assertSame(-15204.0, (float) $this->get('fo', 'dodatecne', 1)['last_known_tax_suggested']);
        $this->db->pdo()->prepare("UPDATE income_tax_returns SET computed = JSON_REMOVE(computed, '$.computed.summary.child_bonus', '$.computed.fields.kc_danbonus') WHERE supplier_id = ? AND variant = 'radne'")
            ->execute([$this->supplierId]);
        self::assertNull($this->get('fo', 'dodatecne', 1)['last_known_tax_suggested']);
        self::assertStringContainsString('nejde spolehlivě určit', $this->warnings('fo', 1));
    }

    /** Ruční bonus stejný jako podaný je v pořádku, jiný aplikace proti podanému přiznání porovná. */
    public function testManualBonusIsComparedWithTheFiledOne(): void
    {
        $this->prepare('fo');
        $this->children(1);
        $this->finalize('fo', 'radne', 1, 200000);
        $this->file('fo', 'radne');
        $this->put('fo', 'dodatecne', 1, ['last_known_tax' => -15204]);
        self::assertStringNotContainsString('se liší od', $this->warnings('fo', 1));
        $this->put('fo', 'dodatecne', 1, ['last_known_tax' => 0]);
        self::assertStringContainsString('se liší od podaného přiznání (daň -15 204 Kč, ztráta 0 Kč)', $this->warnings('fo', 1));
    }

    private function children(int $count): void
    {
        $months = array_map(static fn (int $month): array => ['month' => $month, 'order' => 1, 'ztpp' => false, 'claimed' => true], range(1, 12));
        $this->profiles->upsert($this->supplierId, self::YEAR, ['children' => array_map(static fn (int $i): array => [
            'first_name' => 'Dítě' . $i, 'last_name' => 'Novák', 'birth_date' => '2040-01-0' . $i, 'shared_household_proved' => true,
            'other_parent_not_claimed_proved' => true, 'months' => $months,
        ], range(1, $count))]);
    }

    private function prepare(string $type): void
    {
        if ($type === 'po') {
            return;
        }
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET taxpayer_type = 'fo', accounting_mode = 'tax_evidence', company_name = 'Jan Novák', dic = 'CZ7801011234' WHERE id = ?")
            ->execute([$this->supplierId]);
        $snapshot = json_encode(['year' => self::YEAR, 'journal' => ['totals' => [], 'rows' => []]], JSON_THROW_ON_ERROR);
        $pdo->prepare("INSERT INTO tax_evidence_closings (supplier_id, year, status, checklist, source_snapshot, source_hash, row_version, finalized_at, finalized_by)
             VALUES (?, ?, 'final', '{}', ?, ?, 1, NOW(), ?)")
            ->execute([$this->supplierId, self::YEAR, $snapshot, hash('sha256', $snapshot), $this->userId]);
    }

    /** Neexistující datum zjištění uložené před zpřísněním finalizaci nebrání. Neposune se, přiznání na chybějící datum upozorní. */
    #[DataProvider('types')]
    public function testStoredInvalidDiscoveryDateIsNotShiftedByFinalization(string $type): void
    {
        $this->prepare($type);
        $this->finalize($type, 'radne', 1, 600000);
        $this->put($type, 'dodatecne', 1, ['d_zjist' => '2048-09-01', 'amend_reason' => 'Syntetický důvod.']);
        $this->db->pdo()->prepare("UPDATE income_tax_returns SET inputs = JSON_SET(inputs, '$.d_zjist', '2048-02-30') WHERE supplier_id = ? AND variant = 'dodatecne'")
            ->execute([$this->supplierId]);
        $version = $this->get($type, 'dodatecne', 1)['return']['row_version'];
        $final = $this->call('finalize', 'POST', $type, 'dodatecne', 1, ['row_version' => $version]);
        self::assertSame(['final', '2048-02-30', ''], [$final['return']['status'], $final['return']['inputs']['d_zjist'], $final['computed']['amendment']['d_zjist']]);
        self::assertStringNotContainsString('2048-03-01', json_encode($final, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('vyžaduje datum zjištění', implode("\n", $final['warnings']));
    }

    /** Uloží vstupy se zadaným základem, finalizuje a vrátí daň. */
    private function finalize(string $type, string $variant, int $seq, int $base, array $extra = []): float
    {
        $inputs = $extra + ($type === 'fo' ? ['s6_employment' => ['income' => $base, 'withholding' => 0]] : [
            'manual_increase_items' => $base > 0 ? [['text' => 'Syntetická úprava', 'amount' => $base]] : [],
            'manual_decrease_items' => $base < 0 ? [['text' => 'Syntetická úprava', 'amount' => -$base]] : [],
        ]);
        if ($variant === 'dodatecne') {
            $inputs += ['d_zjist' => (self::YEAR + 1) . '-09-01', 'amend_reason' => 'Syntetický důvod.'];
        }
        $state = $this->put($type, $variant, $seq, $inputs);
        $final = $this->call('finalize', 'POST', $type, $variant, $seq, ['row_version' => $state['return']['row_version']]);
        self::assertSame('final', $final['return']['status']);
        return (float) ($type === 'po' ? $final['computed']['summary']['total_tax'] : $final['computed']['tax']);
    }

    private function put(string $type, string $variant, int $seq, array $inputs): array
    {
        $version = $this->get($type, $variant, $seq)['return']['row_version'];
        return $this->call('putInputs', 'PUT', $type, $variant, $seq, ['row_version' => $version, 'inputs' => $inputs]);
    }

    private function get(string $type, string $variant, int $seq): array
    {
        return $this->call('get', 'GET', $type, $variant, $seq);
    }

    /** Snímek se stejným otiskem starší přiznání nemají. */
    private function dropSnapshot(int $submissionId): void
    {
        $this->db->pdo()->prepare(
            "UPDATE income_tax_return_snapshots s JOIN tax_submissions t ON t.id = ? AND t.xml_sha256 = s.xml_sha256 AND t.supplier_id = s.supplier_id
                SET s.xml_sha256 = REPEAT('0', 64)"
        )->execute([$submissionId]);
    }

    private function reopen(string $type, string $variant, int $seq = 1): void
    {
        $this->call('reopen', 'POST', $type, $variant, $seq, ['row_version' => $this->get($type, $variant, $seq)['return']['row_version']]);
    }

    /** Stáhne XML do archivu a označí ho za podané. */
    private function file(string $type, string $variant, string $at = '2048-03-01 10:00:00', int $seq = 1): int
    {
        $this->xml($type, $variant, $seq);
        $id = (int) (new TaxReturnRepository($this->db))->find($this->supplierId, self::YEAR, $type, $variant, $seq)['last_submission_id'];
        self::assertNotNull($this->submissions->markSubmitted($id, $this->supplierId, $at, 'TEST-' . $id, $this->userId));
        return $id;
    }

    private function xml(string $type, string $variant, int $seq): string
    {
        $response = $this->action->xml($this->request('GET', $type, $variant, $seq), new Psr7Response(), ['type' => $type, 'year' => (string) self::YEAR]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('passed', $response->getHeaderLine('X-Validation-Status'));
        return (string) $response->getBody();
    }

    private function assertBlock(string $type, int $seq, float $new, float $last): void
    {
        $block = $this->get($type, 'dodatecne', $seq)['computed']['amendment'];
        self::assertSame([$new, $last, $new - $last], [(float) $block['new_tax'], (float) $block['last_known_tax'], (float) $block['tax_difference']]);
        $xml = $this->xml($type, 'dodatecne', $seq);
        if ($type === 'po') {
            self::assertStringContainsString('kc_dppiv2="' . (int) $last . '"', $xml);
            self::assertStringContainsString('kc_dppiv3="' . (int) ($new - $last) . '"', $xml);
        } else {
            self::assertStringContainsString('kc_pzdp="' . (int) $last . '"', $xml);
            self::assertStringContainsString('kc_zjidp="' . (int) $new . '"', $xml);
            self::assertStringContainsString('kc_rozdil_dp="' . (int) ($new - $last) . '"', $xml);
        }
    }

    private function warnings(string $type, int $seq): string
    {
        return implode("\n", $this->get($type, 'dodatecne', $seq)['warnings']);
    }

    private function call(string $method, string $http, string $type, string $variant, int $seq, array $body = []): array
    {
        $response = $this->action->$method($this->request($http, $type, $variant, $seq, $body), new Psr7Response(), ['type' => $type, 'year' => (string) self::YEAR]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function request(string $http, string $type, string $variant, int $seq, array $body = []): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest($http, "/api/tax-return/$type/" . self::YEAR)
            ->withQueryParams(['variant' => $variant, 'seq' => (string) $seq])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withParsedBody($body);
    }
}
