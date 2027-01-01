<?php
declare(strict_types=1);
namespace MyInvoice\Tests\Integration\Nonprofit;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Tests\Support\CloneSandbox;
use MyInvoice\Tests\Support\FundingDimensionFixture;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** A24: skutečná anonymizovaná kopie firmy se zdrojem z dimenzí (#403) dává stejné částky a nenese žádný původní text. */
#[Group('integration')]
final class FundingDimensionCloneTest extends TestCase
{
    use FundingDimensionFixture;

    /** @var list<string> */
    private array $owned = [];
    private PDO $server;
    private string|false $database = false;

    protected function tearDown(): void
    {
        if (isset($this->c)) $this->c->get(Connection::class)->close();
        putenv($this->database === false ? 'MYINVOICE_DB_NAME' : 'MYINVOICE_DB_NAME=' . $this->database);
        foreach (array_reverse($this->owned) as $schema) CloneSandbox::release($this->server, $schema);
    }

    public function testAnonymizedCopyKeepsAmountsAndHidesTexts(): void
    {
        $config = Config::load(Bootstrap::rootDir());
        $base = (string) $config->get('db.name');
        self::assertStringEndsWith('_test', $base);
        $this->server = new PDO('mysql:host=' . $config->get('db.host') . ';port=' . $config->get('db.port', 3306) . ';charset=utf8mb4', $config->get('db.user'), $config->get('db.pass', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->database = getenv('MYINVOICE_DB_NAME');
        $source = $this->owned[] = CloneSandbox::acquire($this->server, $base, true);
        $this->connect($source);

        $invoice = $this->invoice();
        [, [$line]] = $this->post([['518', 1000, ['A' => 0.6, 'B' => 0.4]]], '2026-06-01', ['purchase_invoice', $invoice]);
        [, [$manual, $income]] = $this->post([['501', 300, ['A']], ['691', -500]]);
        $grant = $this->grant(['A'], [], ['title' => 'Grant secret@synthetic.invalid', 'contract_ref' => 'SYN secret@synthetic.invalid', 'max_share_percent' => '50', 'budget_items' => [['title' => 'Item secret@synthetic.invalid', 'account_prefixes' => ['518'], 'limit_cents' => 50000, 'limit_percent' => null]], 'income_line_ids' => [$income]]);
        $this->exception($grant, $manual, 200, 'Reason secret@synthetic.invalid');
        $this->post([['518', -100, ['A']]], '2027-02-01', ['purchase_invoice', $this->invoice($invoice)]);
        $expected = [$this->outcome($grant), $this->group($grant)['document_key'], $this->group($grant, '501')['origin']];
        self::assertSame([50000, 70000], [$expected[0]['items'][0]['limit_cents'], $expected[0]['limited_cents']]);
        unset($expected[0]['items'][0]['title']);
        self::assertSame([800.0, 600.0], [$expected[0]['claimed_cents'] / 100.0, $this->group($grant)['claimed_cents'] / 100.0]);
        $this->pdo->commit();
        $period = $this->periods[2026];
        $supplier = $this->supplier;
        $this->c->get(Connection::class)->close();

        $copy = $this->owned[] = CloneSandbox::anonymized($this->server, $config, $source, 'synthetic-dimension-clone');
        putenv('MYINVOICE_DB_NAME=' . $copy);
        $this->c = Connection::withoutSharedTestConnection(static function (): \DI\Container {
            $container = Bootstrap::buildContainer();
            $container->get(Connection::class)->pdo();
            return $container;
        });
        $this->pdo = $this->c->get(Connection::class)->pdo();
        self::assertSame($copy, $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->work = $this->c->get(\MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkService::class);
        [$this->supplier, $this->periods[2026]] = [$supplier, $period];
        $outcome = $this->outcome($grant);
        unset($outcome['items'][0]['title']);
        self::assertEquals($expected, [$outcome, $this->group($grant)['document_key'], $this->group($grant, '501')['origin']]);
        foreach (['sources', 'items', 'exceptions', 'history'] as $table) {
            $rows = json_encode($this->pdo->query("SELECT * FROM nonprofit_funding_work_{$table} WHERE supplier_id = {$supplier}")->fetchAll(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            self::assertStringNotContainsStringIgnoringCase('secret', $rows, $table);
            self::assertNotSame('[]', $rows);
        }
    }

    /** Reset se zachovanou firmou odebere zdroje i s podmínkami, výjimkami a historií a nespadne na cizích klíčích. */
    public function testResetRemovesSources(): void
    {
        $config = Config::load(Bootstrap::rootDir());
        $base = (string) $config->get('db.name');
        self::assertStringEndsWith('_test', $base);
        $this->server = new PDO('mysql:host=' . $config->get('db.host') . ';port=' . $config->get('db.port', 3306) . ';charset=utf8mb4', $config->get('db.user'), $config->get('db.pass', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->database = getenv('MYINVOICE_DB_NAME');
        $schema = $this->owned[] = CloneSandbox::acquire($this->server, $base, true);
        $this->connect($schema);
        [, [$line]] = $this->post([['518', 1000, ['A']]]);
        $this->exception($this->grant(['A'], [], ['budget_items' => [['title' => 'Synthetic item', 'account_prefixes' => ['518'], 'limit_cents' => 50000]]]), $line, 200);
        $this->pdo->commit();
        $tables = ['sources', 'conditions', 'items', 'exceptions', 'history'];
        $count = fn(string $table): int => (int) $this->pdo->query("SELECT COUNT(*) FROM nonprofit_funding_work_{$table}")->fetchColumn();
        self::assertNotContains(0, array_map($count, $tables));
        putenv('MYINVOICE_DB_NAME=' . $schema);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(Bootstrap::rootDir() . '/api/bin/reset.php') . ' --yes --keep-users-supplier --skip-files 2>&1', $output, $code);
        self::assertSame(0, $code, implode("\n", array_slice($output, -15)));
        self::assertSame([0, 0, 0, 0, 0], array_map($count, $tables));
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM supplier WHERE id = {$this->supplier}")->fetchColumn());
    }

    private function connect(string $schema): void
    {
        putenv('MYINVOICE_DB_NAME=' . $schema);
        Connection::withoutSharedTestConnection(fn() => $this->openFixture());
    }
}
