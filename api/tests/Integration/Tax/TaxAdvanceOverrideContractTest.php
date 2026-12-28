<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Routes;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Errors\ErrorFormatter;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use stdClass;
use Symfony\Component\Yaml\Yaml;

/**
 * Zálohy na daň a rozhodnutí FÚ: požadavek sestavený z `openapi.yaml` musí server přijmout a každá
 * odpověď musí mít popsaný stavový kód i tvar. Dokumentace dřív uváděla jiné názvy polí než
 * služba, takže požadavek podle ní skončil 422.
 */
#[Group('integration')]
final class TaxAdvanceOverrideContractTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const COLLECTION = '/api/v1/tax-return/{type}/{year}/advances/overrides';
    private const ITEM = self::COLLECTION . '/{overrideId}';
    private const ADVANCES = '/api/v1/tax-return/{type}/{year}/advances';
    private const MATCH = '/api/v1/tax-return/{type}/{year}/advances/match';
    private const GENERATE = '/api/v1/tax-return/{type}/{year}/advances/generate';
    private const GENERATE_PERIOD = '/api/v1/tax-return/{type}/{year}/advances/generate-period';
    private const CONFIRM_ALL = '/api/v1/tax-return/{type}/{year}/advances/confirm-all';
    private const AMOUNT = self::ADVANCES . '/{scheduleId}/amount';
    private const CONFIRM = self::ADVANCES . '/{scheduleId}/confirm';
    private const UNCONFIRM = self::ADVANCES . '/{scheduleId}/unconfirm';
    private const UPCOMING = '/api/v1/tax-return/advances/upcoming';
    private const YEAR = 2048;

    private PDO $pdo;
    private App $app;
    private int $supplier;
    private static ?stdClass $openApi = null;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->pdo = $container->get(Connection::class)->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->beginTransaction();
        $seed = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        self::assertGreaterThan(0, $seed, 'Integrační databáze musí mít dodavatele z ci-seed.php.');
        $this->supplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $this->app = AppFactory::create(new ResponseFactory(), $container);
        Routes::register($this->app);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function testDocumentedRequestIsAcceptedAndEveryFieldIsStored(): void
    {
        $properties = $this->requestProperties(self::COLLECTION, 'post');
        $body = $this->documentedBody($properties, self::YEAR);
        $created = $this->send('post', self::COLLECTION, 200, $body);
        $this->assertStored($body, $created->override);
        self::assertSame([$created->override->id], array_column($created->overrides, 'id'));
        self::assertNotSame([], $created->schedules, 'Předpisy se přepočtou podle rozhodnutí.');

        $update = $this->requestProperties(self::ITEM, 'put');
        $body = $this->documentedBody($update, self::YEAR + 1);
        $this->assertStored($body, $this->send('put', self::ITEM, 200, $body, $created->override->id)->override);

        $list = $this->send('get', self::COLLECTION, 200);
        self::assertSame([$created->override->id], array_column($list->overrides, 'id'));
    }

    public function testDocumentedRequiredFieldsAreEnough(): void
    {
        $required = $this->schemaParts($this->requestSchema(self::COLLECTION, 'post'))['required'];
        $all = $this->documentedBody($this->requestProperties(self::COLLECTION, 'post'), self::YEAR);
        self::assertSame(['effective_from', 'amount'], $required);
        $saved = $this->send('post', self::COLLECTION, 200, array_intersect_key($all, array_flip($required)))->override;
        self::assertNull($saved->effective_to);
        self::assertEquals($all['amount'], $saved->amount);
        self::assertSame('quarterly', $saved->periodicity);
        self::assertSame('fu_decision', $saved->source);
        self::assertNull($saved->note);

        unset($all['effective_from']);
        self::assertSame('invalid_range', $this->send('post', self::COLLECTION, 422, $all)->error->code);
    }

    public function testDocumentedEnumsMatchTheDatabase(): void
    {
        $id = $this->send('post', self::COLLECTION, 200, ['effective_from' => self::YEAR . '-01-01', 'amount' => 1000])->override->id;
        $columns = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/db/schema.snapshot.json'), true, flags: JSON_THROW_ON_ERROR)
            ['tables']['tax_advance_overrides']['columns'];
        $request = $this->requestProperties(self::COLLECTION, 'post');
        $response = self::openApi()->components->schemas->TaxAdvanceOverride->properties;
        foreach (['periodicity', 'source'] as $field) {
            self::assertSame(1, preg_match('/^enum\(([^)]+)\)/i', (string) $columns[$field], $enum));
            self::assertGreaterThan(1, preg_match_all("/'([^']+)'/", $enum[1], $values));
            self::assertEqualsCanonicalizing($values[1], $request[$field]->enum, $field);
            self::assertEqualsCanonicalizing($values[1], $response->{$field}->enum, $field);
            foreach ($request[$field]->enum as $value) {
                self::assertSame($value, $this->send('put', self::ITEM, 200, [$field => $value], $id)->override->{$field});
            }
        }
    }

    public function testDocumentedErrorsAndDeletion(): void
    {
        $id = $this->send('post', self::COLLECTION, 200, [
            'effective_from' => self::YEAR . '-01-01', 'effective_to' => self::YEAR . '-06-30', 'amount' => 1000,
        ])->override->id;
        self::assertSame('override_overlap', $this->send('post', self::COLLECTION, 409, ['effective_from' => self::YEAR . '-06-30', 'amount' => 1000])->error->code);
        $second = $this->send('post', self::COLLECTION, 200, ['effective_from' => self::YEAR . '-07-01', 'amount' => 1000])->override->id;
        self::assertSame('override_overlap', $this->send('put', self::ITEM, 409, ['effective_from' => self::YEAR . '-06-30'], $second)->error->code);
        $error = $this->send('put', self::ITEM, 422, ['effective_to' => (self::YEAR - 1) . '-12-31'], $id)->error;
        self::assertSame(['invalid_range', ['effective_to']], [$error->code, array_keys(get_object_vars($error->fields))]);
        self::assertStringNotContainsString($error->fields->effective_to[0], $error->message, 'Klient hlavní zprávu a důvod spojuje.');
        self::assertTrue($this->send('delete', self::ITEM, 200, id: $second)->deleted);
        self::assertFalse($this->send('delete', self::ITEM, 200, id: $second)->deleted, 'Opakované smazání není chyba.');
        self::assertSame('override_not_found', $this->send('put', self::ITEM, 404, ['effective_from' => self::YEAR . '-07-01'], $second)->error->code);
        self::assertSame('override_not_found', $this->send('put', self::ITEM, 404, ['amount' => 1], $second)->error->code);
    }

    public function testScheduleResponsesMatchTheDocumentation(): void
    {
        self::assertSame('no_advance_source', $this->send('post', self::GENERATE, 409)->error->code);
        self::assertSame('no_advance_source', $this->send('post', self::GENERATE_PERIOD, 409)->error->code);
        $this->send('post', self::COLLECTION, 200, ['effective_from' => self::YEAR . '-01-01', 'amount' => 1000]);

        // Rok v cestě je u `generate` rok přiznání, předpisy vzniknou na následující.
        $next = $this->assertDocumentedKeys('post', self::GENERATE, $this->send('post', self::GENERATE, 200, year: self::YEAR - 1));
        $same = $this->assertDocumentedKeys('post', self::GENERATE_PERIOD, $this->send('post', self::GENERATE_PERIOD, 200));
        self::assertSame(4, $next->tax);
        self::assertEquals($next, $same);

        $upcoming = $this->assertDocumentedKeys('get', self::UPCOMING, $this->send('get', self::UPCOMING, 200));
        self::assertCount(4, $upcoming->items);
        $confirmed = $this->assertDocumentedKeys('post', self::CONFIRM_ALL, $this->send('post', self::CONFIRM_ALL, 200, ['kind' => 'tax']));
        self::assertSame(4, $confirmed->confirmed);
        self::assertSame(['paid'], array_values(array_unique(array_column($confirmed->schedules, 'status'))));

        // Počet je podle výpočtu: zaplacené splatnosti zahrnuje, i když se u nich nic nezaložilo.
        self::assertSame(4, $this->send('post', self::GENERATE_PERIOD, 200)->tax);
        $rows = $this->assertDocumentedKeys('get', self::ADVANCES, $this->send('get', self::ADVANCES, 200))->schedules;
        self::assertEquals($confirmed->schedules, $rows);
    }

    public function testMatchResponseMatchesTheDocumentation(): void
    {
        $this->send('post', self::COLLECTION, 200, ['effective_from' => self::YEAR . '-01-01', 'effective_to' => self::YEAR . '-12-31', 'amount' => 20000]);
        $this->bankPayments([self::YEAR . '-06-14' => -20000, self::YEAR . '-12-14' => -5000]);

        $result = $this->assertDocumentedKeys('post', self::MATCH, $this->send('post', self::MATCH, 200));
        self::assertSame(1, $result->matched);
        self::assertGreaterThan(0, $result->suggested);
        self::assertCount($result->matched + $result->suggested, $result->details);
        self::assertSame(['tax'], $result->skipped_existing, 'Bez rozpracovaného přiznání není kam zálohu zapsat.');
        self::assertSame(0, $this->send('post', self::MATCH, 200)->matched, 'Dřív spárovaná platba se podruhé nepočítá.');

        // Rada z hlášky stránky: po úpravě předpisu na zaplacenou částku se navržená platba spáruje,
        // i když předpis patří do tabulky předchozího roku a jen jeho splatnost do tohoto období.
        $december = array_values(array_filter($result->details, static fn (stdClass $d): bool => $d->suggested && str_contains($d->due_date, '-12-')));
        self::assertCount(1, $december);
        $change = $this->pdo->prepare('UPDATE tax_advance_schedules SET amount = ?, period_year = ? WHERE id = ?');
        $change->execute([5000, self::YEAR - 1, $december[0]->schedule_id]);
        $again = $this->send('post', self::MATCH, 200);
        self::assertSame([1, 0], [$again->matched, $again->suggested]);
        self::assertEquals(25000, $again->totals->tax);

        $this->pdo->prepare('UPDATE tax_advance_schedules SET paid_on = ?, period_year = ? WHERE id = ?')
            ->execute([(self::YEAR + 2) . '-01-15', self::YEAR, $december[0]->schedule_id]);
        self::assertCount(1, $this->send('post', self::MATCH, 200)->late);
        $this->pdo->prepare('UPDATE tax_advance_schedules SET due_date = ? WHERE id = ?')->execute([(self::YEAR + 1) . '-03-15', $december[0]->schedule_id]);
        self::assertCount(1, $this->send('post', self::MATCH, 200)->other_period);
    }

    /** Rozpracované přiznání, které nejde spočítat, skončí popsanou chybou 422. */
    public function testUncomputableDraftIsDocumented(): void
    {
        $this->pdo->prepare("INSERT INTO income_tax_returns (supplier_id, year, taxpayer_type, status) VALUES (?, ?, 'po', 'draft')")
            ->execute([$this->supplier, self::YEAR - 1]);
        self::assertSame('missing_tax_constants', $this->send('post', self::GENERATE, 422, year: self::YEAR - 1)->error->code);
        self::assertSame('missing_tax_constants', $this->send('post', self::GENERATE_PERIOD, 422)->error->code);
    }

    public function testIndividualTaxpayerResponsesMatchTheDocumentation(): void
    {
        $this->constants();
        $this->send('post', self::COLLECTION, 200, [
            'effective_from' => self::YEAR . '-01-01', 'effective_to' => self::YEAR . '-12-31', 'amount' => 1000,
        ], type: 'fo');
        $counts = $this->assertDocumentedKeys('post', self::GENERATE_PERIOD, $this->send('post', self::GENERATE_PERIOD, 200, type: 'fo'));
        self::assertSame(4, $counts->tax);
        $rows = $this->send('get', self::ADVANCES, 200, type: 'fo')->schedules;
        self::assertCount($counts->tax + $counts->social + $counts->health, $rows);
        self::assertSame(count($rows), $this->send('post', self::CONFIRM_ALL, 200, type: 'fo')->confirmed);
        $this->assertDocumentedKeys('post', self::MATCH, $this->send('post', self::MATCH, 200, type: 'fo'));
    }

    /** Dílčí úprava: vynechané pole zůstane, výslovné `null` konec účinnosti zruší. */
    public function testPartialUpdateKeepsOmittedFieldsAndNullRemovesTheEnd(): void
    {
        $body = $this->documentedBody($this->requestProperties(self::COLLECTION, 'post'), self::YEAR);
        $id = $this->send('post', self::COLLECTION, 200, $body)->override->id;
        $this->assertStored(['effective_to' => null] + $body, $this->send('put', self::ITEM, 200, ['effective_to' => null], $id)->override);
    }

    /** Hodnota, která nejde uložit beze změny, skončí chybou u pole a nic nezapíše. */
    public function testUnusableDecisionValuesAreRejected(): void
    {
        $valid = ['effective_from' => self::YEAR . '-01-01', 'effective_to' => self::YEAR . '-12-31', 'amount' => 20000, 'periodicity' => 'semiannual', 'source' => 'manual'];
        $invalid = [
            'effective_from' => ['invalid_range', ['2048-02-31', '1.1.2048', '2048-01-01T00:00:00', 20480101, ['2048-01-01']]],
            'effective_to' => ['invalid_range', ['2048-06-31', '30.6.2048', '2048-12-31T00:00:00', 20481231, ['2048-12-31']]],
            'periodicity' => ['advance_decision_invalid', ['monthly', '', null, 1, ['quarterly']]],
            'source' => ['advance_decision_invalid', ['synthetic', '', null, 1, ['manual']]],
            'amount' => ['advance_amount_invalid', ['', ' ', null, -100, 'abc', 1000000000000, [20000]]],
            'note' => ['advance_note_invalid', [str_repeat('ž', 256), ['text']]],
        ];
        $reject = function (string $method, string $path, ?int $id) use ($invalid, $valid): void {
            foreach ($invalid as $field => [$code, $values]) {
                foreach ($values as $value) {
                    $error = $this->send($method, $path, 422, [$field => $value] + ($id === null ? $valid : []), $id)->error;
                    self::assertSame($code, $error->code, $method . ' ' . $field . ' ' . json_encode($value));
                    self::assertSame([$field], array_keys(get_object_vars($error->fields)), $method . ' ' . $field);
                }
            }
        };
        $reject('post', self::COLLECTION, null);
        self::assertSame('advance_amount_invalid', $this->send('post', self::COLLECTION, 422, array_diff_key($valid, ['amount' => 0]))->error->code);
        self::assertSame([], $this->rows('tax_advance_overrides'));

        $id = $this->send('post', self::COLLECTION, 200, $valid)->override->id;
        $before = [$this->rows('tax_advance_overrides'), $this->rows('tax_advance_schedules')];
        $reject('put', self::ITEM, $id);
        $error = $this->send('put', self::ITEM, 422, ['effective_from' => null], $id)->error;
        self::assertSame(['invalid_range', ['effective_from']], [$error->code, array_keys(get_object_vars($error->fields))]);
        self::assertSame($before, [$this->rows('tax_advance_overrides'), $this->rows('tax_advance_schedules')]);

        self::assertEquals(20000, $this->send('put', self::ITEM, 200, ['note' => str_repeat('ž', 255)], $id)->override->amount, 'Vynechaná částka zůstane.');
        self::assertSame(str_repeat('ž', 255), $this->rows('tax_advance_overrides')[0]['note']);
        self::assertEquals(0, $this->send('put', self::ITEM, 200, ['amount' => 0], $id)->override->amount, 'Výslovná nula platí.');
        self::assertNull($this->send('put', self::ITEM, 200, ['effective_to' => ''], $id)->override->effective_to);
        self::assertSame('validation_failed', $this->send('get', self::COLLECTION, 400, year: 2019)->error->code);
        self::assertSame('validation_failed', $this->send('get', self::COLLECTION, 400, year: 2051)->error->code);
    }

    /** Čtení přes API token (i MCP) nespáruje platby ani nepředvyplní přiznání, otevření v aplikaci ano. */
    public function testReadingWithApiTokenChangesNothing(): void
    {
        $this->send('post', self::COLLECTION, 200, ['effective_from' => self::YEAR . '-01-01', 'effective_to' => self::YEAR . '-12-31', 'amount' => 20000]);
        $this->bankPayments([self::YEAR . '-06-14' => -20000]);
        $this->pdo->prepare("INSERT INTO income_tax_returns (supplier_id, year, taxpayer_type, status, inputs) VALUES (?, ?, 'po', 'draft', '{}')")
            ->execute([$this->supplier, self::YEAR]);
        $state = fn (): array => [$this->rows('tax_advance_schedules'), $this->rows('income_tax_returns')];
        $before = $state();
        foreach ([self::COLLECTION, self::ADVANCES] as $path) {
            $this->send('get', $path, 200, auth: 'bearer');
            self::assertSame($before, $state(), $path);
        }
        $this->send('get', self::COLLECTION, 200);
        [$schedules, $returns] = $state();
        self::assertContains('paid', array_column($schedules, 'status'));
        self::assertEquals(20000, json_decode((string) $returns[0]['inputs'], true)['tax_paid_advances'] ?? null);
    }

    public function testDecisionOfAnotherTaxpayerTypeIsNotFound(): void
    {
        $id = $this->send('post', self::COLLECTION, 200, ['effective_from' => self::YEAR . '-01-01', 'effective_to' => self::YEAR . '-12-31', 'amount' => 20000])->override->id;
        $before = [$this->rows('tax_advance_overrides'), $this->rows('tax_advance_schedules')];
        self::assertSame('override_not_found', $this->send('put', self::ITEM, 404, ['amount' => 5000], $id, type: 'fo')->error->code);
        self::assertSame('override_not_found', $this->send('delete', self::ITEM, 404, id: $id, type: 'fo')->error->code);
        self::assertSame($before, [$this->rows('tax_advance_overrides'), $this->rows('tax_advance_schedules')]);
    }

    /** Konec se uloží beze změny, předpisy vzniknou jen pro roky, které jde otevřít. */
    public function testDistantEndCreatesSchedulesOnlyForYearsThatCanBeOpened(): void
    {
        $years = fn (): array => array_values(array_unique(array_map(static fn (array $r): int => (int) $r['period_year'], $this->rows('tax_advance_schedules'))));
        $id = $this->send('post', self::COLLECTION, 200, ['effective_from' => self::YEAR . '-01-01', 'effective_to' => '2060-12-31', 'amount' => 1000])->override->id;
        self::assertSame([2048, 2049, 2050], $years());
        self::assertSame('9999-12-31', $this->send('put', self::ITEM, 200, ['effective_to' => '9999-12-31'], $id)->override->effective_to);
        self::assertSame([2048, 2049, 2050], $years());

        // Předpisy založené dřív za vzdálený rok se s rozhodnutím přepočtou i zruší.
        $this->pdo->prepare("INSERT INTO tax_advance_schedules (supplier_id, taxpayer_type, advance_kind, period_year, seq_no, amount, due_date) VALUES (?, 'po', 'tax', 2055, 1, 1000, '2055-03-15')")
            ->execute([$this->supplier]);
        $this->send('put', self::ITEM, 200, ['amount' => 3000], $id);
        self::assertSame([2048, 2049, 2050, 2055], $years());
        self::assertSame(['3000.00'], array_values(array_unique(array_column($this->rows('tax_advance_schedules'), 'amount'))));
        $this->send('delete', self::ITEM, 200, id: $id);
        self::assertSame([], $years());

        // Dávný začátek: první rok jako u otevřeného konce a pak roky, které jde otevřít.
        $this->send('post', self::COLLECTION, 200, ['effective_from' => '1000-01-01', 'effective_to' => '2021-12-31', 'amount' => 1000]);
        self::assertSame([1000, 2020, 2021], $years());
    }

    /** Další roky otevřeného rozhodnutí zakládá uživatel sám, změna i zrušení rozhodnutí je ale musí přepočítat také. */
    public function testOpenEndedDecisionRebuildsLaterYears(): void
    {
        $amounts = fn (): array => array_column($this->pdo->query("SELECT period_year, MIN(amount) FROM tax_advance_schedules
            WHERE supplier_id = {$this->supplier} AND status = 'planned' GROUP BY period_year ORDER BY period_year")->fetchAll(PDO::FETCH_NUM), 1, 0);
        $id = $this->send('post', self::COLLECTION, 200, ['effective_from' => self::YEAR . '-01-01', 'amount' => 20000])->override->id;
        $this->send('post', self::GENERATE_PERIOD, 200, year: self::YEAR + 1);
        self::assertSame([2048 => '20000.00', 2049 => '20000.00'], $amounts());
        // Zaplacený předpis dalšího roku zůstane beze změny.
        $this->pdo->exec("UPDATE tax_advance_schedules SET status = 'paid', paid_amount = 20000, paid_on = due_date, match_confidence = 'exact'
            WHERE supplier_id = {$this->supplier} AND period_year = 2049 ORDER BY due_date LIMIT 1");
        $paid = fn (): array => $this->pdo->query("SELECT * FROM tax_advance_schedules WHERE supplier_id = {$this->supplier} AND status = 'paid'")->fetchAll(PDO::FETCH_ASSOC);
        $before = $paid();
        self::assertCount(1, $before);
        $this->send('put', self::ITEM, 200, ['amount' => 5000], $id);
        self::assertSame([2048 => '5000.00', 2049 => '5000.00'], $amounts());
        $this->send('delete', self::ITEM, 200, id: $id);
        self::assertSame([], $amounts());
        self::assertSame($before, $paid());
    }

    /** Přepočet zahodí ručně upravenou výši, bez věcné změny rozhodnutí proto neproběhne. */
    public function testNoteAloneDoesNotRebuildSchedules(): void
    {
        $id = $this->send('post', self::COLLECTION, 200, ['effective_from' => self::YEAR . '-01-01', 'amount' => 20000])->override->id;
        $this->send('post', self::GENERATE_PERIOD, 200, year: self::YEAR + 1);
        foreach ($this->rows('tax_advance_schedules') as $row) {
            $this->send('post', self::AMOUNT, 200, ['amount' => 15000], (int) $row['id'], year: (int) $row['period_year']);
        }
        $edited = $this->rows('tax_advance_schedules');
        foreach ([['note' => 'Poznámka', 'amount' => '20000.00'], ['source' => 'manual']] as $change) {
            $this->send('put', self::ITEM, 200, $change, $id);
            self::assertSame($edited, $this->rows('tax_advance_schedules'), json_encode($change));
        }
        $this->send('put', self::ITEM, 200, ['periodicity' => 'semiannual'], $id);
        self::assertSame(['20000.00'], array_values(array_unique(array_column($this->rows('tax_advance_schedules'), 'amount'))));
    }

    /** Rok, který nešel přepočítat, obnoví po odstranění příčiny generování záloh pro tento rok, shodné uložení ne. */
    public function testGeneratingThePeriodRepairsSchedulesThatCouldNotBeRebuilt(): void
    {
        $id = $this->send('post', self::COLLECTION, 200, ['effective_from' => self::YEAR . '-01-01', 'amount' => 20000])->override->id;
        $amounts = fn (): array => array_values(array_unique(array_column($this->rows('tax_advance_schedules'), 'amount')));
        $this->pdo->prepare("INSERT INTO income_tax_returns (supplier_id, year, taxpayer_type, status) VALUES (?, ?, 'po', 'draft')")
            ->execute([$this->supplier, self::YEAR - 1]);
        $this->send('put', self::ITEM, 200, ['amount' => 5000], $id);
        self::assertSame(['20000.00'], $amounts());
        $this->pdo->prepare('DELETE FROM income_tax_returns WHERE supplier_id = ?')->execute([$this->supplier]);
        $this->send('put', self::ITEM, 200, ['amount' => 5000], $id);
        self::assertSame(['20000.00'], $amounts());
        $this->send('post', self::GENERATE_PERIOD, 200);
        self::assertSame(['5000.00'], $amounts());
    }

    /** U hospodářského roku patří datum k roku, ve kterém období začalo. */
    public function testFiscalYearDecisionRebuildsItsOwnYears(): void
    {
        foreach ([2047, 2048] as $year) {
            $this->pdo->prepare("INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status) VALUES (?, ?, ?, ?, 'open')")
                ->execute([$this->supplier, $year, "$year-07-01", ($year + 1) . '-06-30']);
        }
        $state = fn (): array => array_values(array_unique(array_map(static fn (array $r): string => $r['period_year'] . ':' . $r['amount'], $this->rows('tax_advance_schedules'))));
        $id = $this->send('post', self::COLLECTION, 200, ['effective_from' => '2047-07-01', 'amount' => 20000])->override->id;
        $this->send('post', self::GENERATE_PERIOD, 200, year: 2048);
        self::assertSame(['2047:20000.00', '2048:20000.00'], $state());
        $this->send('put', self::ITEM, 200, ['amount' => 5000], $id);
        self::assertSame(['2047:5000.00', '2048:5000.00'], $state());
        $this->send('put', self::ITEM, 200, ['effective_to' => '2048-06-30'], $id);
        self::assertSame(['2047:5000.00'], $state());
    }

    public function testScheduleAmountIsNeverRewritten(): void
    {
        $this->send('post', self::COLLECTION, 200, ['effective_from' => self::YEAR . '-01-01', 'effective_to' => self::YEAR . '-12-31', 'amount' => 20000]);
        $id = (int) $this->rows('tax_advance_schedules')[0]['id'];
        $before = $this->rows('tax_advance_schedules');
        foreach ([-100, '-0.01', 1000000000000, '1e400'] as $amount) {
            $error = $this->send('post', self::AMOUNT, 422, ['amount' => $amount], $id)->error;
            self::assertSame(['advance_amount_invalid', ['amount']], [$error->code, array_keys(get_object_vars($error->fields))]);
        }
        foreach ([['amount' => 'abc'], []] as $body) {
            self::assertSame('validation_failed', $this->send('post', self::AMOUNT, 400, $body, $id)->error->code);
        }
        self::assertSame($before, $this->rows('tax_advance_schedules'));
        foreach (['999999999999.99' => 999999999999.99, '0.00' => null, '150.50' => 150.5] as $stored => $amount) {
            $this->send('post', self::AMOUNT, 200, ['amount' => $amount], $id);
            self::assertSame((string) $stored, $this->rows('tax_advance_schedules')[0]['amount']);
        }
    }

    /** Uložení stejné částky není chyba, MariaDB u něj hlásí nula změněných řádků. */
    public function testUnchangedScheduleAmountIsAccepted(): void
    {
        $this->send('post', self::COLLECTION, 200, ['effective_from' => self::YEAR . '-01-01', 'effective_to' => self::YEAR . '-12-31', 'amount' => 20000]);
        $id = (int) $this->rows('tax_advance_schedules')[0]['id'];
        foreach ([20000, 20000, '20000.001'] as $amount) {
            $this->send('post', self::AMOUNT, 200, ['amount' => $amount], $id);
            self::assertSame('20000.00', $this->rows('tax_advance_schedules')[0]['amount']);
        }
        $this->send('post', self::CONFIRM, 200, [], $id);
        foreach ([20000, 5000] as $amount) {
            self::assertSame('not_planned', $this->send('post', self::AMOUNT, 409, ['amount' => $amount], $id)->error->code);
        }
        self::assertFalse(Bootstrap::buildContainer()->get(\MyInvoice\Service\Tax\Return\TaxAdvanceScheduleService::class)->updatePlannedAmount($this->supplier, 0, 1.0));
        self::assertSame('20000.00', $this->rows('tax_advance_schedules')[0]['amount']);
    }

    public function testPaymentConfirmationRejectsUnusableValues(): void
    {
        $this->send('post', self::COLLECTION, 200, ['effective_from' => self::YEAR . '-01-01', 'effective_to' => self::YEAR . '-12-31', 'amount' => 20000]);
        $before = $this->rows('tax_advance_schedules');
        $ids = array_map(intval(...), array_column($before, 'id'));
        foreach ([-100, 'abc', 0, '0', 0.004, 1000000000000, [20000], false] as $amount) {
            $error = $this->send('post', self::CONFIRM, 422, ['amount' => $amount], $ids[0])->error;
            self::assertSame(['advance_amount_invalid', ['amount']], [$error->code, array_keys(get_object_vars($error->fields))], json_encode($amount));
        }
        foreach (['2048-02-31', 'abc', '15.6.2048', 20480615, ['2048-06-15']] as $paidOn) {
            $error = $this->send('post', self::CONFIRM, 422, ['paid_on' => $paidOn], $ids[0])->error;
            self::assertSame(['advance_paid_on_invalid', ['paid_on']], [$error->code, array_keys(get_object_vars($error->fields))], json_encode($paidOn));
        }
        self::assertSame($before, $this->rows('tax_advance_schedules'));

        foreach ([[], ['amount' => null, 'paid_on' => null], ['amount' => '', 'paid_on' => '']] as $i => $body) {
            $this->send('post', self::CONFIRM, 200, $body, $ids[$i]);
            $row = $this->rows('tax_advance_schedules')[$i];
            self::assertSame(['paid', '20000.00', $row['due_date']], [$row['status'], $row['paid_amount'], $row['paid_on']]);
        }
        $this->send('post', self::CONFIRM, 200, ['amount' => 60.5, 'paid_on' => '2048-12-20'], $ids[3]);
        $row = $this->rows('tax_advance_schedules')[3];
        self::assertSame(['60.50', '2048-12-20'], [$row['paid_amount'], $row['paid_on']]);
    }

    /** Skutečně zaplacená částka se dostane do rozpracovaného přiznání, zrušení úhrady ji z něj zase odečte. */
    public function testConfirmedAmountIsTheOneUsedInTheReturn(): void
    {
        $this->constants();
        $this->send('post', self::COLLECTION, 200, ['effective_from' => self::YEAR . '-01-01', 'effective_to' => self::YEAR . '-12-31', 'amount' => 150000]);
        $this->draft('po', ['notes' => 'Poznámka']);
        $ids = array_map(intval(...), array_column($this->rows('tax_advance_schedules'), 'id'));
        $result = $this->assertDocumentedKeys('post', self::CONFIRM, $this->send('post', self::CONFIRM, 200, ['amount' => 60000, 'paid_on' => '2048-06-15'], $ids[1]));
        self::assertTrue($result->return_prefilled);
        self::assertEquals(60000, $this->draftInputs()['tax_paid_advances']);
        $this->send('post', self::CONFIRM, 200, ['amount' => 1000], $ids[2]);
        self::assertEquals(61000, $this->draftInputs()['tax_paid_advances']);
        $result = $this->assertDocumentedKeys('post', self::UNCONFIRM, $this->send('post', self::UNCONFIRM, 200, [], $ids[2]));
        self::assertEquals(60000, $result->totals->tax);
        self::assertEquals(60000, $this->draftInputs()['tax_paid_advances']);
        $this->send('post', self::UNCONFIRM, 200, [], $ids[1]);
        self::assertEquals(0, $this->draftInputs()['tax_paid_advances']);
        self::assertSame('Poznámka', $this->draftInputs()['notes']);
        self::assertSame('not_paid', $this->send('post', self::UNCONFIRM, 409, [], $ids[1])->error->code);
    }

    /** Pojistné zaplacené v jiné výši: potvrzení započte skutečnou částku jednou a vazbu na pohyb banky zachová. */
    public function testMismatchedBankPaymentIsConfirmedInItsRealAmount(): void
    {
        [$schedule, $transaction] = $this->mismatchedInsurance();
        self::assertEquals(0, $this->draftInputs()['social_paid_advances'] ?? 0);
        $before = $this->rows('tax_advance_schedules');
        foreach (['amount' => 5000, 'paid_on' => '2048-07-01'] as $field => $value) {
            $error = $this->send('post', self::CONFIRM, 422, [$field => $value], $schedule, type: 'fo')->error;
            self::assertSame(['advance_payment_bank_mismatch', [$field]], [$error->code, array_keys(get_object_vars($error->fields))]);
        }
        self::assertSame($before, $this->rows('tax_advance_schedules'));

        $result = $this->send('post', self::CONFIRM, 200, [], $schedule, type: 'fo');
        self::assertEquals(3000, $result->totals->social);
        self::assertEquals(3000, $this->draftInputs()['social_paid_advances']);
        self::assertSame('not_planned', $this->send('post', self::CONFIRM, 409, [], $schedule, type: 'fo')->error->code);

        $again = $this->send('post', self::MATCH, 200, type: 'fo');
        self::assertSame(0, $again->matched);
        self::assertEquals(3000, $again->totals->social);
        $row = $this->schedule($schedule);
        self::assertSame(['paid', '3000.00', '2048-06-28', $transaction, 'exact', 'bank'],
            [$row['status'], $row['paid_amount'], $row['paid_on'], (int) $row['matched_transaction_id'], $row['match_confidence'], $row['paid_source']]);
    }

    /** Zrušené spárování se nesmí při dalším čtení vrátit, ani na sousední měsíc. */
    public function testRemovedBankMatchDoesNotComeBack(): void
    {
        [$schedule, $transaction] = $this->mismatchedInsurance();
        $matched = fn (): array => array_values(array_filter(array_column($this->rows('tax_advance_schedules'), 'matched_transaction_id')));
        $this->send('post', self::UNCONFIRM, 200, [], $schedule, type: 'fo');
        $this->send('get', self::ADVANCES, 200, type: 'fo');
        $this->send('post', self::MATCH, 200, type: 'fo');
        self::assertSame([], $matched());
        $this->send('post', self::GENERATE_PERIOD, 200, type: 'fo');
        $this->send('get', self::ADVANCES, 200, type: 'fo');
        self::assertSame([], $matched(), 'Nové předpisy se stejnou splatností zrušení převezmou.');

        // Ruční zápis jiné částky a jeho zrušení platbu z banky zpátky nepřivede.
        $schedule = $this->juneSocial();
        $this->send('post', self::CONFIRM, 200, ['amount' => 5000], $schedule, type: 'fo');
        $this->send('get', self::ADVANCES, 200, type: 'fo');
        self::assertSame([], $matched());
        self::assertEquals(5000, $this->draftInputs()['social_paid_advances']);
        $this->send('post', self::UNCONFIRM, 200, [], $schedule, type: 'fo');

        // Po úpravě předpisu na zaplacenou částku ji výslovné párování najde.
        $this->send('post', self::AMOUNT, 200, ['amount' => 3000], $schedule, type: 'fo');
        $this->send('get', self::ADVANCES, 200, type: 'fo');
        self::assertSame([], $matched());
        self::assertSame(1, $this->send('post', self::MATCH, 200, type: 'fo')->matched);
        $row = $this->schedule($schedule);
        self::assertSame([$transaction, null], [(int) $row['matched_transaction_id'], $row['released_transaction_id']]);
        self::assertEquals(3000, $this->draftInputs()['social_paid_advances']);
    }

    /** Odpověď vyjmenuje roky, které nešlo přepočítat, i s důvodem; jejich předpisy zůstanou beze změny. */
    public function testDecisionReportsYearsThatCouldNotBeRebuilt(): void
    {
        $body = ['effective_from' => self::YEAR . '-01-01', 'effective_to' => (self::YEAR + 1) . '-12-31', 'amount' => 20000];
        $created = $this->send('post', self::COLLECTION, 200, $body);
        self::assertSame([[2048, 2049], []], [$created->recalculated_years, $created->failed_years]);
        $id = $created->override->id;
        $this->pdo->prepare("INSERT INTO income_tax_returns (supplier_id, year, taxpayer_type, status) VALUES (?, ?, 'po', 'draft')")
            ->execute([$this->supplier, self::YEAR - 1]);
        $amounts = fn (): array => array_column($this->pdo->query("SELECT period_year, GROUP_CONCAT(DISTINCT amount) FROM tax_advance_schedules
            WHERE supplier_id = {$this->supplier} GROUP BY period_year ORDER BY period_year")->fetchAll(PDO::FETCH_NUM), 1, 0);

        $changed = $this->send('put', self::ITEM, 200, ['amount' => 5000], $id);
        self::assertSame([2049], $changed->recalculated_years);
        self::assertSame([[2048, 'missing_tax_constants']], array_map(static fn (stdClass $f): array => [$f->year, $f->code], $changed->failed_years));
        self::assertStringContainsString('2047', $changed->failed_years[0]->message);
        self::assertSame([2048 => '20000.00', 2049 => '5000.00'], $amounts());

        $note = $this->send('put', self::ITEM, 200, ['note' => 'Poznámka'], $id);
        self::assertSame([[], []], [$note->recalculated_years, $note->failed_years]);

        $deleted = $this->send('delete', self::ITEM, 200, id: $id);
        self::assertSame([[2049], [2048]], [$deleted->recalculated_years, array_column($deleted->failed_years, 'year')]);
        self::assertSame([2048 => '20000.00'], $amounts());
    }

    /** Neočekávaná chyba uprostřed nahrazení předpisů: rok zůstane celý původní a technický text se neukáže. */
    public function testUnexpectedRebuildFailureKeepsTheWholeYear(): void
    {
        $id = $this->send('post', self::COLLECTION, 200, ['effective_from' => self::YEAR . '-01-01', 'effective_to' => self::YEAR . '-12-31', 'amount' => 20000])->override->id;
        $before = $this->rows('tax_advance_schedules');
        self::assertCount(4, $before);
        // Vložení třetího předpisu selže, první dva už jsou přepsané.
        $this->pdo->exec('CREATE TEMPORARY TABLE tax_advance_schedules_copy AS SELECT * FROM tax_advance_schedules WHERE supplier_id = ' . $this->supplier);
        $definition = (string) $this->pdo->query('SHOW CREATE TABLE tax_advance_schedules')->fetch(PDO::FETCH_NUM)[1];
        $definition = (string) preg_replace('/^\s*CONSTRAINT .*? FOREIGN KEY .*$\n?/m', '', $definition);
        $definition = (string) preg_replace('/,?\s*\n\)/', ",\nCONSTRAINT synthetic_limit CHECK (seq_no < 3 OR amount <> 5000)\n)", $definition, 1);
        $this->pdo->exec((string) preg_replace('/^CREATE TABLE/', 'CREATE TEMPORARY TABLE', $definition));
        $this->pdo->exec('INSERT INTO tax_advance_schedules SELECT * FROM tax_advance_schedules_copy');
        $log = tempnam(sys_get_temp_dir(), 'zal');
        $previous = ini_set('error_log', $log);
        try {
            $failed = $this->send('put', self::ITEM, 200, ['amount' => 5000], $id)->failed_years;
            self::assertSame([[2048, 'server_error']], array_map(static fn (stdClass $f): array => [$f->year, $f->code], $failed));
            self::assertStringNotContainsString('synthetic_limit', $failed[0]->message);
            self::assertStringContainsString('synthetic_limit', (string) file_get_contents($log));
            self::assertSame($before, $this->rows('tax_advance_schedules'));
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
            $this->pdo->exec('DROP TEMPORARY TABLE IF EXISTS tax_advance_schedules');
            $this->pdo->exec('DROP TEMPORARY TABLE IF EXISTS tax_advance_schedules_copy');
        }
    }

    /** U fyzické osoby se rozhodnutí týká jen daně, chybějící přehled pojistného proto není nepřepočtený rok. */
    public function testInsuranceFailureDoesNotMarkTheYearAsFailed(): void
    {
        $this->constants([self::YEAR, self::YEAR + 1]);
        $created = $this->send('post', self::COLLECTION, 200, ['effective_from' => self::YEAR . '-01-01', 'effective_to' => self::YEAR . '-12-31', 'amount' => 1000], type: 'fo');
        self::assertSame([[2048], []], [$created->recalculated_years, $created->failed_years]);
        self::assertSame('missing_tax_constants', $this->send('post', self::GENERATE_PERIOD, 422, type: 'fo')->error->code);
    }

    /** `GET …/advances` parametry přiznání nečte, dokumentace je nesmí slibovat. */
    public function testScheduleListDocumentsNoQueryParameters(): void
    {
        $names = array_map(static fn (stdClass $p): string => $p->name ?? basename((string) $p->{'$ref'}), self::openApi()->paths->{self::ADVANCES}->parameters);
        self::assertSame(['SupplierIdHeader', 'type', 'year'], $names);
    }

    public function testDocumentedAmountLimitsMatchTheServer(): void
    {
        $amount = $this->requestProperties(self::COLLECTION, 'post')['amount'];
        self::assertSame([0, \MyInvoice\Service\Tax\Return\StorableAmount::MAX_COLUMN], [$amount->minimum, $amount->maximum]);
        foreach ([$amount->minimum, $amount->maximum] as $i => $limit) {
            $year = self::YEAR + $i;
            $saved = $this->send('post', self::COLLECTION, 200, ['effective_from' => "$year-01-01", 'effective_to' => "$year-12-31", 'amount' => $limit])->override;
            self::assertEquals($limit, $saved->amount);
        }
    }

    /** @param list<int> $years */
    private function constants(array $years = [self::YEAR - 1, self::YEAR, self::YEAR + 1]): void
    {
        $constants = \MyInvoice\Service\Tax\TaxConstants::forYear(2026);
        $save = $this->pdo->prepare('INSERT INTO tax_constants (year, data) VALUES (?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data)');
        foreach ($years as $year) {
            $save->execute([$year, json_encode(['year' => $year] + $constants, JSON_THROW_ON_ERROR)]);
        }
    }

    /** @param array<string,mixed> $inputs */
    private function draft(string $type, array $inputs = []): void
    {
        $this->pdo->prepare("INSERT INTO income_tax_returns (supplier_id, year, taxpayer_type, status, inputs) VALUES (?, ?, ?, 'draft', ?)")
            ->execute([$this->supplier, self::YEAR, $type, json_encode((object) $inputs, JSON_THROW_ON_ERROR)]);
    }

    /** @return array<string,mixed> */
    private function draftInputs(): array
    {
        return json_decode((string) $this->rows('income_tax_returns')[0]['inputs'], true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string,mixed> */
    private function schedule(int $id): array
    {
        return array_column($this->rows('tax_advance_schedules'), null, 'id')[$id];
    }

    private function juneSocial(): int
    {
        return (int) $this->pdo->query("SELECT id FROM tax_advance_schedules WHERE supplier_id = {$this->supplier} AND advance_kind = 'social' AND due_date = '2048-06-30'")->fetchColumn();
    }

    /**
     * Sociální pojištění za červen předepsané na 5 000 Kč a zaplacené bankou ve výši 3 000 Kč.
     *
     * @return array{0:int,1:int} předpis a pohyb banky
     */
    private function mismatchedInsurance(): array
    {
        $this->constants();
        $this->send('post', self::COLLECTION, 200, ['effective_from' => self::YEAR . '-01-01', 'effective_to' => self::YEAR . '-12-31', 'amount' => 1000], type: 'fo');
        $this->pdo->exec("UPDATE tax_advance_schedules SET amount = 5000 WHERE supplier_id = {$this->supplier} AND advance_kind = 'social'");
        $this->draft('fo');
        $this->bankPayments([self::YEAR . '-06-28' => -3000]);
        $this->pdo->prepare("UPDATE supplier SET dic = NULL, cssz_vsdp = '12345678' WHERE id = ?")->execute([$this->supplier]);
        // Dřívější měsíce by si platbu podle pořadí splatností vzaly první.
        $this->pdo->exec("DELETE FROM tax_advance_schedules WHERE supplier_id = {$this->supplier} AND advance_kind = 'social' AND due_date < '2048-06-30'");
        $this->send('get', self::ADVANCES, 200, type: 'fo');
        $row = $this->schedule($id = $this->juneSocial());
        self::assertSame(['paid', 'uncertain', '3000.00'], [$row['status'], $row['match_confidence'], $row['paid_amount']]);
        return [$id, (int) $row['matched_transaction_id']];
    }

    /** @return list<array<string,mixed>> */
    private function rows(string $table): array
    {
        return $this->pdo->query("SELECT * FROM $table WHERE supplier_id = {$this->supplier} ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string,int> $payments datum => částka, VS firmy je 12345678 */
    private function bankPayments(array $payments): void
    {
        $this->pdo->prepare("UPDATE supplier SET dic = 'CZ12345678' WHERE id = ?")->execute([$this->supplier]);
        $this->pdo->prepare("INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, account_number, bank_code)
            VALUES (?, 'CZK', 'CZK test', 'Kc', 'Koruna', 'Koruna', '1000000005', '0100')")->execute([$this->supplier]);
        $this->pdo->prepare("INSERT INTO bank_statements (file_name, file_hash, account_number, bank_code, currency, statement_date, transaction_count)
            VALUES ('test.gpc', ?, '1000000005', '0100', 'CZK', ?, ?)")->execute([hash('sha256', uniqid('contract', true)), self::YEAR . '-12-31', count($payments)]);
        $statement = (int) $this->pdo->lastInsertId();
        $payment = $this->pdo->prepare("INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, variable_symbol) VALUES (?, ?, ?, 'CZK', '12345678')");
        foreach ($payments as $date => $amount) {
            $payment->execute([$statement, $date, $amount]);
        }
    }

    private function assertDocumentedKeys(string $method, string $path, stdClass $value): stdClass
    {
        $schema = self::openApi()->paths->{$path}->{$method}->responses->{'200'}->content->{'application/json'}->schema;
        self::assertEqualsCanonicalizing(array_keys($this->schemaParts($schema)['properties']), array_keys(get_object_vars($value)), "$method $path");
        return $value;
    }

    /** @param array<string,mixed> $sent */
    private function assertStored(array $sent, stdClass $saved): void
    {
        foreach ($sent as $field => $value) {
            self::assertObjectHasProperty($field, $saved, "Dokumentované pole $field server nezná.");
            is_int($value) ? self::assertEqualsWithDelta($value, $saved->{$field}, 0.001, $field) : self::assertSame($value, $saved->{$field}, $field);
        }
        self::assertEqualsCanonicalizing(
            array_keys(get_object_vars(self::openApi()->components->schemas->TaxAdvanceOverride->properties)),
            array_keys(get_object_vars($saved)),
        );
    }

    /**
     * Tělo se všemi dokumentovanými poli; z výčtu bere poslední hodnotu, aby se nekryla s výchozí.
     *
     * @param array<string,stdClass> $properties
     * @return array<string,mixed>
     */
    private function documentedBody(array $properties, int $year): array
    {
        $body = [];
        foreach ($properties as $name => $property) {
            $body[$name] = match (true) {
                isset($property->enum) => $property->enum[count($property->enum) - 1],
                ($property->format ?? '') === 'date' => $year . (str_ends_with($name, '_to') ? '-12-31' : '-01-01'),
                $property->type === 'number' => 12000,
                default => 'Syntetická poznámka',
            };
        }
        // `none` by nevytvořilo žádný předpis a přehled by se neověřil.
        if (isset($body['periodicity'])) {
            $body['periodicity'] = 'semiannual';
        }
        return $body;
    }

    /** @param array<string,mixed> $body */
    private function send(string $method, string $path, int $status, array $body = [], ?int $id = null, int $year = self::YEAR, string $type = 'po', string $auth = 'session'): stdClass
    {
        $url = strtr(str_replace('/api/v1/', '/api/', $path), ['{type}' => $type, '{year}' => (string) $year, '{overrideId}' => (string) $id, '{scheduleId}' => (string) $id]);
        $request = (new ServerRequestFactory())->createServerRequest(strtoupper($method), $url)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 1, 'role' => 'accountant'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, $auth)
            ->withParsedBody($body);
        $response = $this->app->handle($request);
        $json = (string) $response->getBody();
        self::assertSame($status, $response->getStatusCode(), "$method $path: $json");
        $value = json_decode($json, flags: JSON_THROW_ON_ERROR);
        $documented = self::openApi()->paths->{$path}->{$method}->responses->{(string) $status} ?? null;
        self::assertInstanceOf(stdClass::class, $documented, "$method $path nepopisuje odpověď $status.");
        $schema = clone $documented->content->{'application/json'}->schema;
        $schema->components = self::openApi()->components;
        $error = (new CompliantValidator())->validate($value, $schema)->error();
        self::assertNull($error, $error === null ? '' : json_encode((new ErrorFormatter())->format($error), JSON_THROW_ON_ERROR));
        return $value;
    }

    private function requestSchema(string $path, string $method): stdClass
    {
        return self::openApi()->paths->{$path}->{$method}->requestBody->content->{'application/json'}->schema;
    }

    /** @return array<string,stdClass> */
    private function requestProperties(string $path, string $method): array
    {
        return $this->schemaParts($this->requestSchema($path, $method))['properties'];
    }

    /** @return array{properties: array<string,stdClass>, required: list<string>} */
    private function schemaParts(stdClass $schema): array
    {
        if (isset($schema->{'$ref'})) {
            $schema = self::openApi()->components->schemas->{basename($schema->{'$ref'})};
        }
        $parts = ['properties' => get_object_vars($schema->properties ?? new stdClass()), 'required' => $schema->required ?? []];
        foreach ($schema->allOf ?? [] as $part) {
            $parts = array_merge_recursive($parts, $this->schemaParts($part));
        }
        return $parts;
    }

    private static function openApi(): stdClass
    {
        if (self::$openApi === null) {
            $source = (string) file_get_contents(dirname(__DIR__, 3) . '/openapi.yaml');
            self::$openApi = Yaml::parse(
                "paths:\n" . self::sections($source, 2, [
                    self::COLLECTION, self::ITEM, self::GENERATE, self::GENERATE_PERIOD, self::CONFIRM_ALL, self::UPCOMING,
                    self::ADVANCES, self::MATCH, self::AMOUNT, self::CONFIRM, self::UNCONFIRM,
                ])
                . "components:\n  schemas:\n" . self::sections($source, 4, [
                    'Error', 'TaxAdvanceConfirmAllResult', 'TaxAdvanceExcludedPayment', 'TaxAdvanceGeneratedCounts', 'TaxAdvanceMatchResult', 'TaxAdvanceOverride', 'TaxAdvanceOverrideInput', 'TaxAdvanceOverridesOverview', 'TaxAdvancePaymentResult', 'TaxAdvanceRebuildResult', 'TaxAdvanceSchedule', 'TaxAdvanceUpcoming', 'TaxAdvanceYearSchedules',
                ]),
                Yaml::PARSE_OBJECT_FOR_MAP,
            );
        }
        return self::$openApi;
    }

    /** @param list<string> $names */
    private static function sections(string $source, int $indent, array $names): string
    {
        $keys = implode('|', array_map(static fn (string $key): string => preg_quote($key, '~'), $names));
        preg_match_all('~^ {' . $indent . '}(?:' . $keys . '):[^\r\n]*(?:\R(?: {' . ($indent + 1) . ',}\S[^\r\n]*|[ \t]*$))*~m', $source, $blocks);
        return implode("\n", $blocks[0]) . "\n";
    }
}
