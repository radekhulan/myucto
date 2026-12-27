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
        self::assertSame(['effective_from'], $required);
        $saved = $this->send('post', self::COLLECTION, 200, array_intersect_key($all, array_flip($required)))->override;
        self::assertNull($saved->effective_to);
        self::assertEqualsWithDelta(0.0, $saved->amount, 0.001);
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
        self::assertSame('override_overlap', $this->send('post', self::COLLECTION, 409, ['effective_from' => self::YEAR . '-06-30'])->error->code);
        $second = $this->send('post', self::COLLECTION, 200, ['effective_from' => self::YEAR . '-07-01'])->override->id;
        self::assertSame('override_overlap', $this->send('put', self::ITEM, 409, ['effective_from' => self::YEAR . '-06-30'], $second)->error->code);
        self::assertSame('invalid_range', $this->send('put', self::ITEM, 422, ['effective_to' => (self::YEAR - 1) . '-12-31'], $id)->error->code);
        self::assertTrue($this->send('delete', self::ITEM, 200, id: $second)->deleted);
        self::assertFalse($this->send('delete', self::ITEM, 200, id: $second)->deleted, 'Opakované smazání není chyba.');
        self::assertSame('override_not_found', $this->send('put', self::ITEM, 404, ['effective_from' => self::YEAR . '-07-01'], $second)->error->code);
        self::assertSame('invalid_range', $this->send('put', self::ITEM, 422, ['amount' => 1], $second)->error->code, 'Bez uloženého rozhodnutí není odkud vzít začátek.');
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
        $this->pdo->prepare("UPDATE supplier SET dic = 'CZ12345678' WHERE id = ?")->execute([$this->supplier]);
        $this->pdo->prepare("INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, account_number, bank_code)
            VALUES (?, 'CZK', 'CZK test', 'Kc', 'Koruna', 'Koruna', '1000000005', '0100')")->execute([$this->supplier]);
        $this->pdo->prepare("INSERT INTO bank_statements (file_name, file_hash, account_number, bank_code, currency, statement_date, transaction_count)
            VALUES ('test.gpc', ?, '1000000005', '0100', 'CZK', ?, 2)")->execute([hash('sha256', uniqid('contract', true)), self::YEAR . '-12-31']);
        $statement = (int) $this->pdo->lastInsertId();
        $payment = $this->pdo->prepare("INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, variable_symbol) VALUES (?, ?, ?, 'CZK', '12345678')");
        $payment->execute([$statement, self::YEAR . '-06-14', -20000]);
        $payment->execute([$statement, self::YEAR . '-12-14', -5000]);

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
        $constants = \MyInvoice\Service\Tax\TaxConstants::forYear(2026);
        $save = $this->pdo->prepare('INSERT INTO tax_constants (year, data) VALUES (?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data)');
        foreach ([self::YEAR - 1, self::YEAR, self::YEAR + 1] as $year) {
            $save->execute([$year, json_encode(['year' => $year] + $constants, JSON_THROW_ON_ERROR)]);
        }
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

    /** Popsané zacházení s hodnotami, které server neodmítá. Zpřísní-li se vstup, změň i popis v `openapi.yaml`. */
    public function testDocumentedHandlingOfUnusableValues(): void
    {
        $saved = $this->send('post', self::COLLECTION, 200, [
            'effective_from' => '2047-02-31', 'effective_to' => '30.6.2047', 'periodicity' => 'monthly', 'source' => 'synthetic',
        ])->override;
        self::assertSame('2047-03-03', $saved->effective_from);
        self::assertNull($saved->effective_to);
        self::assertSame('quarterly', $saved->periodicity);
        self::assertSame('fu_decision', $saved->source);
        $saved = $this->send('put', self::ITEM, 200, ['effective_to' => '2047-06-31', 'note' => str_repeat('ž', 256)], $saved->id)->override;
        self::assertSame('2047-07-01', $saved->effective_to);
        self::assertSame(str_repeat('ž', 255), $saved->note);
        $saved = $this->send('put', self::ITEM, 200, ['effective_to' => '2047-12-31T00:00:00'], $saved->id)->override;
        self::assertSame('2047-12-31', $saved->effective_to);
        self::assertSame('invalid_range', $this->send('post', self::COLLECTION, 422, ['effective_from' => '1.1.2048'])->error->code);
        self::assertSame('validation_failed', $this->send('get', self::COLLECTION, 400, year: 2019)->error->code);
        self::assertSame('validation_failed', $this->send('get', self::COLLECTION, 400, year: 2051)->error->code);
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
    private function send(string $method, string $path, int $status, array $body = [], ?int $id = null, int $year = self::YEAR, string $type = 'po'): stdClass
    {
        $url = strtr(str_replace('/api/v1/', '/api/', $path), ['{type}' => $type, '{year}' => (string) $year, '{overrideId}' => (string) $id]);
        $request = (new ServerRequestFactory())->createServerRequest(strtoupper($method), $url)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 1, 'role' => 'accountant'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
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
                    self::ADVANCES, self::MATCH,
                ])
                . "components:\n  schemas:\n" . self::sections($source, 4, [
                    'Error', 'TaxAdvanceConfirmAllResult', 'TaxAdvanceExcludedPayment', 'TaxAdvanceGeneratedCounts', 'TaxAdvanceMatchResult', 'TaxAdvanceOverride', 'TaxAdvanceOverrideInput', 'TaxAdvanceOverridesOverview', 'TaxAdvanceSchedule', 'TaxAdvanceUpcoming', 'TaxAdvanceYearSchedules',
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
