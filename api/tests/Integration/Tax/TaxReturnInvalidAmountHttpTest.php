<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\I18n\Locale;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\CsrfMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Tenant\TenantDomainContext;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Částku přiznání nebo rozhodnutí o zálohách, kterou nejde uložit beze změny, uložení odmítne. Dřív se zápor a text uložily jako nula a vysoká částka se ořízla. */
#[Group('integration')]
final class TaxReturnInvalidAmountHttpTest extends TestCase
{
    private NonprofitDppoDataProviderTest $fixture;
    private PDO $pdo;
    private \Slim\App $app;
    private int $supplier;
    private int $actor;

    protected function setUp(): void
    {
        $this->fixture = new NonprofitDppoDataProviderTest('testCanonicalJ6AndNativeStatementsUseTrueFiscalInterval');
        $this->invoke('setUp');
        $this->pdo = $this->property('db')->pdo();
        $this->supplier = $this->property('supplier');
        $this->actor = $this->property('actor');
        $container = $this->property('container');
        $this->app = \Slim\Factory\AppFactory::create(new ResponseFactory(), $container);
        \MyInvoice\Routes::register($this->app);
        $this->app->add($container->get(CsrfMiddleware::class));
    }

    protected function tearDown(): void
    {
        Locale::set('cs');
        $this->invoke('tearDown');
    }

    /** Pole vstupu podle druhu přiznání a rada, kterou musí hláška u záporné částky nést. */
    private const FIELDS = [
        'po' => ['tax_paid_advances' => 'kladně', 'loss_carryforward' => 'bez znaménka minus', 'donations' => 'kladně', 'rnd_deduction' => 'kladně',
            'education_deduction' => 'kladně', 'stopped_execution_credit' => 'kladně'],
        'fo' => ['tax_paid_advances' => 'kladně', 's6_employment.income' => 'kladně', 's6_employment.withholding' => 'ročního zúčtování', 's8_capital.base' => 'kladně',
            's9_rental.income' => 'jako výdaj', 's9_rental.expenses' => 'jako příjem', 's10_other.income' => 'jako výdaj', 's10_other.expenses' => 'jako příjem',
            's7_payroll_gross' => 'kladně', 's16a_separate_base' => 'kladně', 'social_paid_advances' => 'kladně', 'health_paid_advances' => 'kladně',
            'loss_carryforward' => 'bez znaménka minus'],
        '504' => ['tax_paid_advances' => 'kladně', 'loss_carryforward' => 'bez znaménka minus', 'donations' => 'kladně'],
    ];

    /** @return iterable<string, array{string, string, mixed, string}> */
    public static function invalidAmounts(): iterable
    {
        foreach (self::FIELDS as $kind => $fields) {
            foreach ($fields as $path => $advice) {
                foreach (['zápor' => [-100, $advice], 'text' => ['abc', 'jako číslo'], 'formátovaný text' => ['1 234,50', 'jako číslo'], 'pole' => [[5], 'jako číslo'],
                    'nad mezí' => [1000000000000.01, 'příliš vysoká']] as $name => [$value, $message]) {
                    yield "{$kind} {$path} {$name}" => [(string) $kind, $path, $value, $message];
                }
            }
        }
        foreach (['disabled_employees_avg', 'disabled_employees_severe_avg'] as $path) {
            foreach (['zápor' => -0.5, 'text' => 'abc', 'nad mezí' => 1000001] as $name => $value) {
                yield "po {$path} {$name}" => ['po', $path, $value, 'od 0 do 1 000 000'];
            }
        }
    }

    #[DataProvider('invalidAmounts')]
    public function testAmountIsRejectedInsteadOfRewritten(string $kind, string $path, mixed $value, string $message): void
    {
        $url = $this->openReturn($kind);
        $before = $this->draft($kind);
        [$status, $body] = $this->put($url, self::nested($path, $value));
        self::assertSame(422, $status, json_encode($body['return']['inputs'] ?? $body, JSON_UNESCAPED_UNICODE));
        self::assertSame('tax_return_items_invalid', $body['error']['code']);
        self::assertSame('Přiznání se neuložilo, zkontrolujte zadané částky', $body['error']['message']);
        self::assertSame([$path], array_keys($body['error']['fields']));
        self::assertStringContainsString($message, $body['error']['fields'][$path][0]);
        self::assertSame($before, $this->draft($kind));
    }

    /** Horní mez, číselný text, prázdná hodnota a zápor zaokrouhlený na 0,00 projdou. */
    public function testUsableAmountsAreStoredUnchanged(): void
    {
        foreach (['po', 'fo'] as $kind) {
            $url = $this->openReturn($kind);
            foreach ([[1000000000000, 1000000000000], ['1234.50', 1234.5], ['', 0], [null, 0], [-0.004, 0]] as [$sent, $stored]) {
                foreach (array_keys(self::FIELDS[$kind]) as $path) {
                    if (str_starts_with($path, 's10_other') || $path === 'loss_carryforward') continue;
                    [$status, $body] = $this->put($url, self::nested($path, $sent));
                    self::assertSame(200, $status, $path . ' ' . json_encode($body, JSON_UNESCAPED_UNICODE));
                    [$key, $part] = explode('.', $path) + [1 => null];
                    $value = $part === null ? $body['return']['inputs'][$key] : $body['return']['inputs'][$key][$part];
                    self::assertEquals($path === 's7_payroll_gross' && in_array($sent, ['', null], true) ? null : $stored, $value, $path);
                }
            }
        }
        $url = $this->openReturn('po');
        [$status, $body] = $this->put($url, ['disabled_employees_avg' => 1.2345, 'disabled_employees_severe_avg' => '']);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertEquals([1.2345, 0], [$body['return']['inputs']['disabled_employees_avg'], $body['return']['inputs']['disabled_employees_severe_avg']]);
    }

    /** Mezery v prázdném poli mezd znamenají „vezmi z modulu Mzdy“, ne nulu. */
    public function testBlankPayrollStaysAutomatic(): void
    {
        [$status, $body] = $this->put($this->openReturn('fo'), ['s7_payroll_gross' => ' ']);
        self::assertSame(200, $status);
        self::assertNull($body['return']['inputs']['s7_payroll_gross']);
    }

    public function testAllInvalidFieldsAreReportedAtOnce(): void
    {
        [$status, $body] = $this->put($this->openReturn('po'), [
            'manual_increase_items' => [['text' => 'A', 'amount' => -1]], 'donations' => -1, 'disabled_employees_avg' => 'abc']);
        self::assertSame(422, $status);
        self::assertSame(['manual_increase_items.0.amount', 'donations', 'disabled_employees_avg'], array_keys($body['error']['fields']));
    }

    /** Uložený koncept s hodnotou, která by dnes neprošla, zůstane čitelný a uložení jiného pole ho nezablokuje. */
    public function testStoredInvalidAmountDoesNotBlockOtherField(): void
    {
        $url = $this->openReturn('po');
        $this->storeInputs('po', ['disabled_employees_avg' => 5000000]);
        [$status, $body] = $this->put($url, ['notes' => 'jiné pole']);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertEquals(5000000, $body['return']['inputs']['disabled_employees_avg']);
    }

    /** Neexistující datum se dřív posunulo (31. 2. na 3. 3.) a nečitelné zmizelo. */
    public function testInvalidDatesAreRejectedInsteadOfShifted(): void
    {
        $url = $this->openReturn('po');
        self::assertSame(200, $this->put($url, ['filing_deadline' => '2027-07-01'])[0]);
        foreach (['2027-02-31', '2027-02-31T00:00:00', '1.7.2027', 'abc', '2027-07-01abc', 20270701, ['2027-07-01']] as $value) {
            [$status, $body] = $this->put($url, ['filing_deadline' => $value]);
            self::assertSame([422, 'tax_return_items_invalid', ['filing_deadline']],
                [$status, $body['error']['code'] ?? null, array_keys($body['error']['fields'] ?? [])], json_encode($value));
            self::assertStringContainsString('údaje', $body['error']['message']);
        }
        self::assertSame('2027-07-01', json_decode($this->draft('po')['inputs'], true)['filing_deadline']);
        // Datum s časem je platný vstup, uloží se z něj den.
        self::assertSame(200, $this->put($url, ['filing_deadline' => '2027-06-30T00:00:00'])[0]);
        self::assertSame('2027-06-30', json_decode($this->draft('po')['inputs'], true)['filing_deadline']);
        foreach (['', null] as $blank) {
            self::assertSame(200, $this->put($url, ['filing_deadline' => $blank])[0]);
            self::assertSame('', json_decode($this->draft('po')['inputs'], true)['filing_deadline']);
        }
        foreach (['po', 'fo'] as $kind) {
            if ($kind === 'fo') {
                $this->openReturn('fo');
            }
            [$status, $body] = $this->putAdditional($kind, ['d_zjist' => '2027-02-31']);
            self::assertSame([422, ['d_zjist']], [$status, array_keys($body['error']['fields'] ?? [])], $kind);
            // Dřív uložené neplatné datum se do rozdílu a XML nedostane posunuté.
            self::assertSame(200, $this->putAdditional($kind, ['d_zjist' => '2027-02-28'])[0]);
            $this->pdo->prepare("UPDATE income_tax_returns SET inputs = JSON_SET(inputs, '$.d_zjist', '2027-02-31') WHERE supplier_id = ? AND variant = 'dodatecne'")
                ->execute([$this->supplier]);
            [$status, $body] = $this->send('GET', '/api/tax-return/' . $kind . '/2026', [], ['variant' => 'dodatecne', 'seq' => '1']);
            self::assertSame([200, '2027-02-31'], [$status, $body['return']['inputs']['d_zjist']]);
            self::assertStringNotContainsString('2027-03-03', json_encode($body));
        }
    }

    /** Datum uložené před zpřísněním nezablokuje načtení ani uložení jiného pole, finální přiznání jde otevřít. */
    public function testStoredInvalidDateDoesNotBlockTheReturn(): void
    {
        $url = $this->openReturn('po');
        $this->storeInputs('po', ['filing_deadline' => '2027-02-31']);
        $read = fn (): int => $this->send('GET', '/api/tax-return/po/2026', [])[0];
        self::assertSame(200, $read());
        // Formulář posílá celé vstupy, klient API jen změněné pole.
        foreach ([['notes' => 'jiné pole'], ['notes' => 'jiné pole', 'filing_deadline' => '2027-02-31']] as $inputs) {
            $this->storeInputs('po', ['filing_deadline' => '2027-02-31']);
            [$status, $body] = $this->put($url, $inputs);
            self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
            self::assertSame('2027-02-31', $body['return']['inputs']['filing_deadline']);
        }
        $this->storeInputs('po', ['filing_deadline' => '2027-02-31']);
        $this->pdo->prepare("UPDATE income_tax_returns SET status='final', computed='{}' WHERE supplier_id=?")->execute([$this->supplier]);
        self::assertSame(200, $read());
    }

    /** Vstupy se slučují po klíčích, prázdný oddíl uložené částky nemaže. */
    public function testEmptySectionKeepsStoredAmounts(): void
    {
        $url = $this->openReturn('fo');
        $stored = ['s6_employment' => ['income' => 500000, 'withholding' => 70000], 's8_capital' => ['base' => 300], 's9_rental' => ['income' => 900, 'expenses' => 100]];
        self::assertSame(200, $this->put($url, $stored)[0]);
        // Prázdný oddíl, vynechaný oddíl i oddíl s jediným klíčem nechají ostatní částky být.
        foreach ([['s6_employment' => [], 's8_capital' => [], 's9_rental' => []], ['notes' => 'jiné pole'], ['s6_employment' => ['income' => 500000], 's9_rental' => ['expenses' => 100]]] as $sent) {
            [$status, $body] = $this->put($url, $sent);
            self::assertSame(200, $status);
            foreach ($stored as $section => $values) {
                foreach ($values as $key => $value) {
                    self::assertEquals($value, $body['return']['inputs'][$section][$key], json_encode($sent) . ' ' . $section . '.' . $key);
                }
            }
        }
        // Vynulovat oddíl jde výslovně.
        self::assertEquals(0, $this->put($url, ['s6_employment' => ['income' => 0]])[1]['return']['inputs']['s6_employment']['income']);
    }

    /** Starší souhrn § 10 nahrazuje položky, jen když něco nese. */
    public function testEmptySection10SummaryKeepsStoredItems(): void
    {
        $url = $this->openReturn('fo');
        self::assertSame(200, $this->put($url, ['s10_items' => [['kind_code' => 'A', 'text' => 'Příjem', 'income' => 900, 'expenses' => 100]]])[0]);
        [$status, $body] = $this->put($url, ['s10_other' => []]);
        self::assertSame(200, $status);
        self::assertSame([[900.0, 100.0]], array_map(static fn (array $i): array => [(float) $i['income'], (float) $i['expenses']], $body['return']['inputs']['s10_items']));
        // Výslovně prázdný seznam položky odstraní.
        self::assertSame([], $this->put($url, ['s10_items' => []])[1]['return']['inputs']['s10_items']);
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function malformedSections(): iterable
    {
        yield 'oddíl není objekt' => [['s6_employment' => 'abc'], 's6_employment'];
        yield 'oddíl je seznam' => [['s9_rental' => [5000]], 's9_rental'];
        yield '§ 10 není seznam' => [['s10_items' => 'abc'], 's10_items'];
        yield '§ 10 je objekt' => [['s10_items' => ['income' => 5]], 's10_items'];
        yield 'položka § 10 není objekt' => [['s10_items' => ['abc']], 's10_items.0'];
    }

    /** Jiný tvar dřív uložené částky tiše vymazal. */
    #[DataProvider('malformedSections')]
    public function testMalformedSectionIsRejected(array $inputs, string $key): void
    {
        $url = $this->openReturn('fo');
        $before = $this->draft('fo');
        [$status, $body] = $this->put($url, $inputs);
        self::assertSame(422, $status, json_encode($body['return']['inputs'] ?? $body, JSON_UNESCAPED_UNICODE));
        self::assertSame([$key], array_keys($body['error']['fields']));
        self::assertSame($before, $this->draft('fo'));
    }

    public function testSection10ItemAmountsAreRejected(): void
    {
        $url = $this->openReturn('fo');
        foreach (['income' => 'jako výdaj', 'expenses' => 'jako příjem'] as $part => $advice) {
            foreach ([[-100, $advice], ['abc', 'jako číslo'], [1000000000001, 'příliš vysoká']] as [$value, $message]) {
                [$status, $body] = $this->put($url, ['s10_items' => [['kind_code' => 'A', 'income' => 500, 'expenses' => 0], ['kind_code' => 'A', $part => $value]]]);
                self::assertSame(422, $status, json_encode($body['return']['inputs'] ?? $body, JSON_UNESCAPED_UNICODE));
                self::assertSame(['s10_items.1.' . $part], array_keys($body['error']['fields']));
                self::assertStringContainsString($message, $body['error']['fields']['s10_items.1.' . $part][0]);
            }
        }
    }

    /** Seznam § 10 nad 200 položek se neořízne; prázdné řádky se nepočítají, starší souhrn se počítá jako položka. */
    public function testSection10ListOverLimitIsRejectedWhole(): void
    {
        $url = $this->openReturn('fo');
        $items = array_map(static fn (int $i): array => ['kind_code' => 'A', 'text' => 'Příjem ' . $i, 'income' => $i], range(1, 201));
        $before = $this->draft('fo');
        foreach ([['s10_items' => $items], ['s10_items' => array_slice($items, 0, 200), 's10_other' => ['income' => 5]]] as $inputs) {
            [$status, $body] = $this->put($url, $inputs);
            self::assertSame(422, $status, 'uloženo položek: ' . count($body['return']['inputs']['s10_items'] ?? []));
            self::assertSame(['s10_items'], array_keys($body['error']['fields']));
        }
        self::assertSame($before, $this->draft('fo'));
        [$status, $body] = $this->put($url, ['s10_items' => [['kind_code' => '', 'text' => ' ', 'income' => ''], ...array_slice($items, 0, 200)]]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertCount(200, $body['return']['inputs']['s10_items']);
    }

    /** Volný popis ve starém `kind_code` se dál zachraňuje do popisu. */
    public function testLegacyKindTextIsKept(): void
    {
        [$status, $body] = $this->put($this->openReturn('fo'), ['s10_items' => [['kind_code' => 'Příležitostný prodej', 'income' => 5000]]]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertSame('Příležitostný prodej', $body['return']['inputs']['s10_items'][0]['text']);
    }

    /** @return iterable<string, array{string, string, mixed, string}> */
    public static function invalidLastKnown(): iterable
    {
        foreach (['po' => ['last_known_tax', 'last_known_loss'], 'fo' => ['last_known_tax', 'last_known_loss']] as $kind => $fields) {
            foreach ($fields as $field) {
                if ($kind === 'po' || $field === 'last_known_loss') yield "{$kind} {$field} zápor" => [$kind, $field, -100, $field === 'last_known_loss' ? 'bez znaménka minus' : 'kladně'];
                yield "{$kind} {$field} text" => [$kind, $field, 'abc', 'jako číslo'];
                yield "{$kind} {$field} nad mezí" => [$kind, $field, 1000000000001, 'příliš vysoká'];
            }
        }
        yield 'fo last_known_tax pod mezí' => ['fo', 'last_known_tax', -1000000000001, 'příliš vysoká'];
    }

    #[DataProvider('invalidLastKnown')]
    public function testLastKnownAmountIsRejected(string $kind, string $field, mixed $value, string $message): void
    {
        $this->openReturn($kind);
        [$status, $body] = $this->putAdditional($kind, [$field => $value]);
        self::assertSame(422, $status, json_encode($body['return']['inputs'] ?? $body, JSON_UNESCAPED_UNICODE));
        self::assertStringContainsString($message, $body['error']['fields'][$field][0]);
        self::assertSame([], $this->additionalInputs($kind));
    }

    /** DPFO ř. 78: poslední známý daňový bonus se uvádí se záporným znaménkem, uloží se beze změny. */
    public function testLastKnownBonusStaysNegative(): void
    {
        $this->openReturn('fo');
        [$status, $body] = $this->putAdditional('fo', ['last_known_tax' => -15000]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertEquals(-15000, $body['return']['inputs']['last_known_tax']);
        self::assertEquals(-15000, $this->additionalInputs('fo')['last_known_tax']);
        self::assertEquals(-15000, $body['computed']['amendment']['last_known_tax']);
    }

    /** Mezery neznamenají ruční nulu, základ se dál odvozuje. */
    public function testBlankLastKnownIsNotStoredAsManualZero(): void
    {
        $this->openReturn('po');
        [$status, $body] = $this->putAdditional('po', ['last_known_tax' => ' ', 'last_known_loss' => ' ']);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertArrayNotHasKey('last_known_tax', $this->additionalInputs('po'));
        self::assertArrayNotHasKey('last_known_loss', $this->additionalInputs('po'));
    }

    /** Rozhodnutí FÚ o zálohách (§ 174 DŘ): sloupec DECIMAL(14,2) pojme méně než přiznání, nula je výjimka z povinnosti zálohovat. */
    public function testAdvanceDecisionAmountIsRejectedInsteadOfRewritten(): void
    {
        $this->openReturn('po');
        $url = '/api/tax-return/po/2026/advances/overrides';
        $decision = ['effective_from' => '2026-01-01', 'effective_to' => '2026-12-31', 'periodicity' => 'quarterly', 'amount' => 20000];
        $stored = fn (): array => $this->pdo->query('SELECT amount FROM tax_advance_overrides WHERE supplier_id = ' . $this->supplier)->fetchAll(PDO::FETCH_COLUMN);
        $invalid = [[-100, 'kladně'], ['abc', 'jako číslo'], [1000000000000, 'příliš vysoká']];
        foreach ($invalid as [$amount, $message]) {
            [$status, $body] = $this->send('POST', $url, ['amount' => $amount] + $decision);
            self::assertSame([422, 'advance_amount_invalid'], [$status, $body['error']['code'] ?? null], json_encode($body, JSON_UNESCAPED_UNICODE));
            self::assertStringContainsString($message, $body['error']['fields']['amount'][0]);
        }
        self::assertSame([], $stored());
        [$status, $body] = $this->send('POST', $url, $decision);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $id = (int) $body['override']['id'];
        foreach ($invalid as [$amount]) {
            self::assertSame(422, $this->send('PUT', $url . '/' . $id, ['amount' => $amount])[0]);
        }
        self::assertSame(['20000.00'], $stored());
        self::assertSame(200, $this->send('PUT', $url . '/' . $id, ['note' => 'Bez částky'])[0]);
        self::assertSame(['20000.00'], $stored());
        self::assertSame(200, $this->send('PUT', $url . '/' . $id, ['amount' => 0])[0]);
        self::assertSame(['0.00'], $stored());
        self::assertSame(200, $this->send('PUT', $url . '/' . $id, ['amount' => 999999999999.99])[0]);
        self::assertSame(['999999999999.99'], $stored());
        // Smazané pole nesmí rozhodnutí přepsat na nulu, tu je potřeba zadat výslovně.
        foreach (['', null] as $blank) {
            [$status, $body] = $this->send('PUT', $url . '/' . $id, ['amount' => $blank]);
            self::assertSame(422, $status);
            self::assertStringContainsString('zadejte 0', $body['error']['fields']['amount'][0]);
        }
        self::assertSame(['999999999999.99'], $stored());
    }

    public function testAdvanceDecisionNoteIsNotShortened(): void
    {
        $this->openReturn('po');
        $url = '/api/tax-return/po/2026/advances/overrides';
        $decision = ['effective_from' => '2026-01-01', 'effective_to' => '2026-12-31', 'periodicity' => 'quarterly', 'amount' => 20000];
        foreach ([str_repeat('n', 256), ['text']] as $note) {
            [$status, $body] = $this->send('POST', $url, ['note' => $note] + $decision);
            self::assertSame([422, 'advance_note_invalid'], [$status, $body['error']['code'] ?? null], json_encode($body, JSON_UNESCAPED_UNICODE));
            self::assertSame(['note'], array_keys($body['error']['fields']));
        }
        [$status, $body] = $this->send('POST', $url, ['note' => str_repeat('n', 255)] + $decision);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertSame(255, mb_strlen((string) $body['override']['note']));
    }

    /** Ruční evidence ztráty z let před MyÚčtem: text a částku nad mez odmítne, dřív přetypovala („1 500 000“ na 1 Kč). */
    public function testOpeningLossAmountIsRejectedInsteadOfRewritten(): void
    {
        $this->openReturn('po');
        $url = '/api/tax-return/po/2026/losses/2024';
        $loss = ['amount' => 1500000, 'applied_before' => 0, 'reason' => 'Podané přiznání 2024.'];
        $stored = fn (): array => $this->pdo->query('SELECT l.origin_year, l.amount, a.amount AS applied FROM tax_losses l LEFT JOIN tax_loss_applications a ON a.loss_id = l.id WHERE l.supplier_id = ' . $this->supplier)->fetchAll(PDO::FETCH_NUM);
        $invalid = [['amount', '1 500 000', 'jako číslo'], ['amount', 'abc', 'jako číslo'], ['amount', [5], 'jako číslo'], ['amount', -5, 'bez znaménka minus'], ['amount', 1000000000000, 'příliš vysoká'],
            ['applied_before', 'abc', 'jako číslo'], ['applied_before', -5, 'kladně'], ['applied_before', 1000000000000, 'příliš vysoká']];
        $expect = [];
        foreach ([1500000, '1500000'] as $valid) {
            foreach ($invalid as [$field, $value, $message]) {
                [$status, $body] = $this->send('PUT', $url, [$field => $value] + $loss);
                self::assertSame([422, 'loss_opening_invalid'], [$status, $body['error']['code'] ?? null], $field . ' ' . json_encode([$value, $body['error'] ?? null], JSON_UNESCAPED_UNICODE));
                self::assertStringContainsString($message, $body['error']['fields'][$field][0]);
                // Klient hlavní zprávu a pole spojuje, stejný text by ukázal dvakrát.
                self::assertSame('Ztráta se neuložila, zkontrolujte zadané částky', $body['error']['message']);
                self::assertSame($expect, $stored());
            }
            [$status, $body] = $this->send('PUT', $url, ['amount' => $valid] + $loss);
            self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
            self::assertSame($expect = [[2024, '1500000.00', null]], array_map(static fn (array $r): array => [(int) $r[0], $r[1], $r[2]], $stored()));
            $expect = $stored();
        }
        // Prázdná ztráta se dál odmítá, prázdná uplatněná část je nula.
        self::assertSame(422, $this->send('PUT', $url, ['amount' => ''] + $loss)[0]);
        self::assertSame(200, $this->send('PUT', $url, ['applied_before' => ''] + $loss)[0]);
        self::assertSame($expect, $stored());
        self::assertSame(200, $this->send('PUT', $url, ['amount' => 999999999999] + $loss)[0]);
        self::assertSame('999999999999.00', $stored()[0][1]);
    }

    /** @return iterable<string, array{string, array<string,mixed>, list<string>}> */
    public static function invalidDetails(): iterable
    {
        $long = str_repeat('ž', 2001);
        yield 'fo způsob výdajů § 9' => ['fo', ['s9_rental' => ['income' => 900, 'expense_mode' => 'pausál']], ['s9_rental.expense_mode']];
        yield 'fo druh a kód § 10 vedle popisu' => ['fo', ['s10_items' => [['kind_code' => 'A', 'income' => 1], ['kind_code' => 'X1', 'code' => 'Q', 'text' => 'Popis', 'income' => 5]]], ['s10_items.1.kind_code', 's10_items.1.code']];
        yield 'fo neznámé písmeno druhu § 10' => ['fo', ['s10_items' => [['kind_code' => 'X', 'income' => 5]]], ['s10_items.0.kind_code']];
        yield 'fo dlouhé texty § 10' => ['fo', ['s10_items' => [['kind_code' => 'A', 'text' => str_repeat('ž', 256), 'evidence_ref' => str_repeat('ž', 191), 'income' => 5]]], ['s10_items.0.text', 's10_items.0.evidence_ref']];
        yield 'fo dlouhá poznámka' => ['fo', ['notes' => $long], ['notes']];
        yield 'po dlouhá poznámka a NACE' => ['po', ['notes' => $long, 'nace_code' => '62020000000'], ['notes', 'nace_code']];
        yield 'po text místo poznámky' => ['po', ['notes' => ['x']], ['notes']];
        yield 'po účet pro přeplatek' => ['po', ['bank_account_id' => 'CZ65'], ['bank_account_id']];
        yield 'po účet pro přeplatek s desetinnou částí' => ['po', ['bank_account_id' => 12.7], ['bank_account_id']];
        yield 'po předání do sbírky listin' => ['po', ['puz_to_registry' => 'možná'], ['puz_to_registry']];
        yield 'po dlouhý text zahraničního příjmu' => ['po', ['foreign_exempt_items' => [['country' => 'DE', 'text' => str_repeat('ž', 256), 'amount' => 5]]], ['foreign_exempt_items.0.text']];
    }

    /** Neznámou volbu dřív nahradila výchozí hodnota a delší text se ořízl. */
    #[DataProvider('invalidDetails')]
    public function testUnknownChoiceAndLongTextAreRejected(string $kind, array $inputs, array $fields): void
    {
        $url = $this->openReturn($kind);
        $before = $this->draft($kind);
        [$status, $body] = $this->put($url, $inputs);
        self::assertSame(422, $status, json_encode($body['return']['inputs'] ?? $body, JSON_UNESCAPED_UNICODE));
        self::assertSame('tax_return_items_invalid', $body['error']['code']);
        self::assertEqualsCanonicalizing($fields, array_keys($body['error']['fields']));
        foreach ($body['error']['fields'] as $messages) {
            self::assertNotSame($messages[0], \MyInvoice\I18n\ErrorCatalog::lookup($messages[0], 'en'), 'Hláška nemá anglický překlad.');
        }
        self::assertSame($before, $this->draft($kind));
    }

    /** Řádek jen se zvoleným státem dřív tiše zmizel; úplně prázdný řádek formuláře se vynechá dál. */
    public function testForeignIncomeWithCountryOnlyIsNotDropped(): void
    {
        $url = $this->openReturn('po');
        [$status, $body] = $this->put($url, ['separate_base_items' => [['country' => 'DE', 'text' => '', 'amount' => 0]]]);
        self::assertSame([422, 'validation_failed'], [$status, $body['error']['code'] ?? null]);
        self::assertStringContainsString('ř. 331', $body['error']['message']);
        self::assertSame(200, $this->put($url, ['separate_base_items' => [['country' => '', 'text' => '', 'amount' => 0]]])[0]);
    }

    public function testLongAmendReasonIsRejected(): void
    {
        $this->openReturn('po');
        [$status, $body] = $this->putAdditional('po', ['amend_reason' => str_repeat('ž', 2001)]);
        self::assertSame([422, ['amend_reason']], [$status, array_keys($body['error']['fields'] ?? [])]);
        self::assertSame([], $this->additionalInputs('po'));
    }

    /** Vlastní odpověď přiznání, prázdné volby i text na mezi se dají uložit. */
    public function testOwnResponseAndBlankChoicesAreAccepted(): void
    {
        foreach (['po' => ['bank_account_id' => '', 'puz_to_registry' => null, 'nace_code' => null, 'notes' => str_repeat('ž', 2000)],
            'fo' => ['s9_rental' => ['income' => 5, 'expense_mode' => ''], 's10_items' => [['kind_code' => 'a', 'code' => 'z', 'text' => 'Popis', 'income' => 5]]]] as $kind => $inputs) {
            $url = $this->openReturn($kind);
            [$status, $body] = $this->put($url, $inputs);
            self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
            $stored = $body['return']['inputs'];
            [$status, $body] = $this->put($url, $stored);
            self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
            self::assertSame($stored, $body['return']['inputs']);
        }
    }

    /** Překlep v druhu přiznání dřív četl a přepsal řádné přiznání. */
    public function testUnknownVariantOrSequenceIsNotReplaced(): void
    {
        $url = $this->openReturn('po');
        $before = $this->draft('po');
        foreach ([['variant' => 'dodatecna'], ['variant' => ['opravne']], ['variant' => 'dodatecne', 'seq' => 'druhe'], ['variant' => 'dodatecne', 'seq' => '-1']] as $query) {
            [$status, $body] = $this->send('PUT', $url, ['inputs' => ['notes' => 'dodatečné'], 'row_version' => (int) $before['row_version']], $query);
            self::assertSame([400, isset($query['seq']) ? 'invalid_variant_seq' : 'invalid_variant'], [$status, $body['error']['code'] ?? null], json_encode($query));
            self::assertSame(400, $this->send('GET', '/api/tax-return/po/2026', [], $query)[0]);
        }
        self::assertSame($before, $this->draft('po'));
        self::assertSame(200, $this->send('GET', '/api/tax-return/po/2026', [], ['variant' => 'RADNE', 'seq' => ''])[0]);
    }

    /** Neznámý druh dřív potvrdil jako zaplacené zálohy všech druhů. */
    public function testConfirmAllRejectsUnknownAdvanceKind(): void
    {
        $this->openReturn('fo');
        foreach (['tax', 'social'] as $kind) {
            $this->pdo->prepare("INSERT INTO tax_advance_schedules (supplier_id, taxpayer_type, advance_kind, period_year, seq_no, amount, due_date)
                VALUES (?, 'fo', ?, 2026, 1, 1000, '2026-03-15')")->execute([$this->supplier, $kind]);
        }
        $paid = fn (): array => array_values(array_column(array_filter($this->send('GET', '/api/tax-return/fo/2026/advances', [])[1]['schedules'], static fn (array $r): bool => $r['status'] === 'paid'), 'advance_kind'));
        foreach (['dan', ['tax']] as $kind) {
            [$status, $body] = $this->send('POST', '/api/tax-return/fo/2026/advances/confirm-all', ['kind' => $kind]);
            self::assertSame([422, ['kind']], [$status, array_keys($body['error']['fields'] ?? [])], json_encode($body, JSON_UNESCAPED_UNICODE));
            self::assertSame([], $paid());
        }
        self::assertSame(200, $this->send('POST', '/api/tax-return/fo/2026/advances/confirm-all', ['kind' => 'tax'])[0]);
        self::assertSame(['tax'], $paid());
        self::assertSame(200, $this->send('POST', '/api/tax-return/fo/2026/advances/confirm-all', ['kind' => null])[0]);
        self::assertSame(['tax', 'social'], $paid());
    }

    public function testErrorFollowsRequestLanguage(): void
    {
        $url = $this->openReturn('po');
        Locale::set('en');
        [$status, $body] = $this->put($url, ['donations' => -100]);
        self::assertSame(422, $status);
        self::assertStringContainsString('was not saved', $body['error']['message']);
        self::assertStringContainsString('positive amount', $body['error']['fields']['donations'][0]);
    }

    /** @return array<string,mixed> */
    private static function nested(string $path, mixed $value): array
    {
        [$key, $part] = explode('.', $path) + [1 => null];
        return [$key => $part === null ? $value : [$part => $value]];
    }

    /** Založí poplatníka a koncept přiznání 2026, vrátí jeho cestu. */
    private function openReturn(string $kind): string
    {
        if ($kind === '504') {
            $this->invoke('profile');
            $this->invoke('post', '602', '800000.00');
            $this->invoke('confirm');
        } else {
            $this->pdo->prepare('INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id,
                    taxpayer_type, accounting_mode, ic, dic, financial_office_code, cz_nace_code)
                SELECT ?, "Testovací 1", "Praha", "11000", country_id, "negative-amount@example.test", default_currency_id, default_vat_rate_id,
                    ?, ?, "12345679", ?, "451", "62020" FROM supplier WHERE id = ?')
                ->execute(['Záporná částka', $kind, $kind === 'po' ? 'double_entry' : 'tax_evidence',
                    $kind === 'po' ? 'CZ12345679' : 'CZ7801011234', $this->supplier]);
            $this->supplier = (int) $this->pdo->lastInsertId();
        }
        $this->storeInputs($kind, []);
        return '/api/tax-return/' . self::type($kind) . '/2026/inputs';
    }

    private static function type(string $kind): string
    {
        return $kind === 'fo' ? 'fo' : 'po';
    }

    private function storeInputs(string $kind, array $inputs): void
    {
        $this->pdo->prepare("INSERT INTO income_tax_returns(supplier_id,year,taxpayer_type,status,inputs) VALUES(?,2026,?,'draft',?)
            ON DUPLICATE KEY UPDATE inputs=VALUES(inputs)")->execute([$this->supplier, self::type($kind), json_encode((object) $inputs)]);
    }

    private function draft(string $kind): array
    {
        $statement = $this->pdo->prepare('SELECT status,inputs,row_version FROM income_tax_returns WHERE supplier_id=? AND year=2026 AND taxpayer_type=?');
        $statement->execute([$this->supplier, self::type($kind)]);
        return $statement->fetch(PDO::FETCH_ASSOC);
    }

    private function invoke(string $method, mixed ...$arguments): mixed
    {
        return (new \ReflectionMethod($this->fixture, $method))->invoke($this->fixture, ...$arguments);
    }

    private function property(string $name): mixed
    {
        return (new \ReflectionProperty($this->fixture, $name))->getValue($this->fixture);
    }

    /** Uložené vstupy dodatečného č. 1. */
    private function additionalInputs(string $kind): array
    {
        $statement = $this->pdo->prepare("SELECT inputs FROM income_tax_returns WHERE supplier_id=? AND year=2026 AND taxpayer_type=? AND variant='dodatecne' AND variant_seq=1");
        $statement->execute([$this->supplier, self::type($kind)]);
        return (array) json_decode((string) $statement->fetchColumn(), true);
    }

    /** @return array{int, array<string,mixed>} */
    private function put(string $path, array $inputs): array
    {
        return $this->send('PUT', $path, ['inputs' => $inputs, 'row_version' => (int) $this->draft(str_contains($path, '/fo/') ? 'fo' : 'po')['row_version']]);
    }

    /** @return array{int, array<string,mixed>} */
    private function putAdditional(string $kind, array $inputs, int $version = 0): array
    {
        return $this->send('PUT', '/api/tax-return/' . self::type($kind) . '/2026/inputs', ['inputs' => $inputs, 'row_version' => $version], ['variant' => 'dodatecne', 'seq' => '1']);
    }

    /** @return array{int, array<string,mixed>} */
    private function send(string $method, string $path, array $body, array $query = []): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path)
            ->withQueryParams($query)
            ->withParsedBody($body)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'accountant'])
            ->withAttribute(AuthMiddleware::ATTR_SESSION, ['csrf_token' => 'synthetic-negative-item-csrf'])
            ->withAttribute('auth.effective_role', new EffectiveRole(124, 'Synthetic DPPO', 'staff', true, ['accounting' => 2, 'reports' => 2], null))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(TenantDomainMiddleware::ATTR_CONTEXT, new TenantDomainContext('canonical', 'example.test', 'https://example.test'))
            ->withHeader('Origin', 'https://example.test')
            ->withHeader('X-CSRF-Token', 'synthetic-negative-item-csrf');
        $response = $this->app->handle($request);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)];
    }
}
