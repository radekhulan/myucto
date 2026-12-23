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

/** Ruční položku přiznání, kterou nejde uložit beze změny, uložení odmítne. Dřív se částka tiše přepsala a seznam ořízl. */
#[Group('integration')]
final class TaxReturnInvalidItemHttpTest extends TestCase
{
    private const PROFILES = ['DPPO 500' => 'po', 'DPPO 504' => '504', 'DPFO' => 'fo'];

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

    /** @return iterable<string, array{string, string, string}> */
    public static function manualItems(): iterable
    {
        foreach (['DPPO 500' => 'po', 'DPFO' => 'fo'] as $name => $kind) {
            yield $name . ' zvyšující' => [$kind, 'manual_increase_items', 'mezi snižující položky'];
            yield $name . ' snižující' => [$kind, 'manual_decrease_items', 'mezi zvyšující položky'];
        }
        yield 'DPPO 500 dar' => ['po', 'donation_items', 'položku odeberte'];
        yield 'DPPO 504 dar' => ['504', 'donation_items', 'položku odeberte'];
    }

    #[DataProvider('manualItems')]
    public function testNegativeItemIsRejectedAndDraftStaysUntouched(string $kind, string $list, string $advice): void
    {
        $path = $this->openReturn($kind);
        [$status, $body] = $this->put($path, ['notes' => 'před chybou']);
        self::assertSame(200, $status, json_encode($body));
        $before = $this->draft($kind);

        // Kladná položka před zápornou: chyba musí ukázat na druhou, ne na první.
        [$status, $body] = $this->put($path, ['notes' => 'po chybě', $list => [
            ['text' => 'Syntetická kladná', 'amount' => 2500], ['text' => '', 'amount' => -100]]]);
        self::assertSame(422, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertSame('tax_return_items_invalid', $body['error']['code']);
        self::assertSame([$list . '.1.amount'], array_keys($body['error']['fields']));
        self::assertStringContainsString($advice, $body['error']['fields'][$list . '.1.amount'][0]);
        self::assertSame($before, $this->draft($kind));
    }

    /** Přiznání 504 ruční úpravy základu nepřijímá vůbec, rada „zadejte ji mezi snižující“ by vedla do další chyby. */
    #[DataProvider('nonprofitManualItems')]
    public function testNonprofitReturnRefusesInvalidManualItemAsUnsupported(string $list, mixed $items): void
    {
        $path = $this->openReturn('504');
        $before = $this->draft('504');
        [$status, $body] = $this->put($path, [$list => $items]);
        self::assertSame(422, $status, json_encode($body['return']['inputs'] ?? $body, JSON_UNESCAPED_UNICODE));
        self::assertSame('nonprofit_dppo_manual_items_unsupported', $body['error']['code']);
        self::assertSame($before, $this->draft('504'));
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function nonprofitManualItems(): iterable
    {
        foreach (['manual_increase_items', 'manual_decrease_items'] as $list) {
            yield $list . ' záporná s textem' => [$list, [['text' => 'Syntetická položka', 'amount' => -100]]];
            yield $list . ' záporná bez textu' => [$list, [['text' => '', 'amount' => -100]]];
            yield $list . ' slovo bez textu' => [$list, [['text' => '', 'amount' => 'abc']]];
            yield $list . ' nad mezí' => [$list, [['text' => '', 'amount' => 1000000000001]]];
            yield $list . ' 201 položek' => [$list, array_fill(0, 201, ['text' => '', 'amount' => 1])];
            yield $list . ' není seznam' => [$list, 'abc'];
        }
    }

    /** Rozhodnutí: poplatník bez nároku na dary se o něm dozví až u platné částky, zápornou odmítne kontrola vstupu. */
    public function testNonprofitWithoutDonationClaimGetsItsOwnErrorForValidAmount(): void
    {
        $path = $this->openReturn('504');
        foreach ([[-100, 'tax_return_items_invalid'], [5000, 'nonprofit_dppo_donation_ineligible']] as [$amount, $code]) {
            [$status, $body] = $this->put($path, ['donation_items' => [['text' => 'Dar', 'amount' => $amount]]]);
            self::assertSame([422, $code], [$status, $body['error']['code'] ?? null]);
        }
    }

    /** Rok převedený z vyhlášky 500 na 504 má uložené ruční položky: uložení jiného pole je nechá být. */
    public function testNonprofitKeepsStoredManualItemsOnPartialSave(): void
    {
        $path = $this->openReturn('504');
        $this->storeInputs('504', ['manual_increase_items' => [['text' => 'Z přiznání 500', 'amount' => 3000]]]);
        // Formulář posílá vždy celé vstupy, tedy i tyto nezměněné položky.
        foreach ([[], ['manual_increase_items' => [['text' => 'Z přiznání 500', 'amount' => 3000]]]] as $i => $sent) {
            [$status, $body] = $this->put($path, $sent + ['notes' => 'jiné pole ' . $i]);
            self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
            self::assertEquals([['text' => 'Z přiznání 500', 'amount' => 3000]], $body['return']['inputs']['manual_increase_items']);
        }
    }

    /** Neznámý řádek nebo druh se dřív vynechal a částka se vykázala na jiném řádku přiznání. */
    #[DataProvider('unknownPlacements')]
    public function testUnknownLineOrKindIsRejected(string $kind, string $list, string $field, mixed $value): void
    {
        $path = $this->openReturn($kind);
        $before = $this->draft($kind);
        [$status, $body] = $this->put($path, [$list => [['text' => 'Syntetická', 'amount' => 5000, $field => $value]]]);
        self::assertSame(422, $status, json_encode($body['return']['inputs'] ?? $body, JSON_UNESCAPED_UNICODE));
        self::assertSame('tax_return_items_invalid', $body['error']['code']);
        self::assertSame([$list . '.0.' . $field], array_keys($body['error']['fields']));
        self::assertSame($before, $this->draft($kind));
    }

    /** @return iterable<string, array{string, string, string, mixed}> */
    public static function unknownPlacements(): iterable
    {
        foreach ([['po', 'manual_increase_items'], ['po', 'manual_decrease_items'], ['po', 'donation_items'], ['fo', 'manual_increase_items'], ['fo', 'manual_decrease_items']] as [$kind, $list]) {
            foreach (['cizí řádek' => ['line', 45], 'text v řádku' => ['line', 'abc'], 'neceločíselný řádek' => ['line', '40.7'],
                'řádek jako pole' => ['line', [40]], 'neznámý druh' => ['kind', 'neznamy'], 'druh jako číslo' => ['kind', 5]] as $name => [$field, $value]) {
                yield "{$kind} {$list} {$name}" => [$kind, $list, $field, $value];
            }
        }
        yield 'řádek druhého seznamu' => ['po', 'manual_increase_items', 'line', 162];
        yield 'DPFO řádek nemá' => ['fo', 'manual_increase_items', 'line', 40];
        yield 'dar řádek nemá' => ['po', 'donation_items', 'line', 40];
    }

    /** Povolený, prázdný i chybějící řádek a druh se ukládají jako dosud. */
    public function testKnownAndEmptyPlacementIsStored(): void
    {
        $item = ['text' => 'A', 'amount' => 5000];
        [$status, $body] = $this->put($this->openReturn('po'), [
            'manual_increase_items' => [$item + ['line' => 40, 'kind' => ''], $item + ['line' => null, 'kind' => null], $item + ['line' => ''], $item],
            'manual_decrease_items' => [$item + ['line' => '112', 'kind' => 'flat_rate_travel']],
        ]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $inputs = $body['return']['inputs'];
        self::assertSame([40, null, null, null], array_map(static fn (array $i): ?int => $i['line'] ?? null, $inputs['manual_increase_items']));
        self::assertSame([112, 'flat_rate_travel'], [$inputs['manual_decrease_items'][0]['line'], $inputs['manual_decrease_items'][0]['kind']]);
    }

    /** Chybný tvar dřív smazal uložený seznam nebo tiše vynechal položku. */
    #[DataProvider('malformedLists')]
    public function testMalformedListIsRejectedInsteadOfErasingStoredItems(string $kind, string $list, mixed $items, string $key): void
    {
        $path = $this->openReturn($kind);
        $this->storeInputs($kind, [$list => [['text' => 'Uložená', 'amount' => 3000]]]);
        $before = $this->draft($kind);
        [$status, $body] = $this->put($path, [$list => $items]);
        self::assertSame(422, $status, json_encode($body['return']['inputs'] ?? $body, JSON_UNESCAPED_UNICODE));
        self::assertSame([$list . $key], array_keys($body['error']['fields']));
        self::assertSame($before, $this->draft($kind));

        [$status, $body] = $this->put($path, [$list => [['text' => str_repeat('ž', 255), 'amount' => 1]]]);
        self::assertSame([200, 255], [$status, mb_strlen($body['return']['inputs'][$list][0]['text'] ?? '')]);
        // Prázdný seznam i null položky smažou; `{}` je po dekódování JSON totéž co `[]`.
        foreach ([[], null] as $empty) {
            $this->storeInputs($kind, [$list => [['text' => 'Uložená', 'amount' => 3000]]]);
            [$status, $body] = $this->put($path, [$list => $empty]);
            self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
            self::assertSame([], $body['return']['inputs'][$list]);
        }
    }

    /** @return iterable<string, array{string, string, mixed, string}> */
    public static function malformedLists(): iterable
    {
        foreach ([['po', 'manual_increase_items'], ['po', 'manual_decrease_items'], ['po', 'donation_items'], ['fo', 'manual_increase_items'], ['fo', 'manual_decrease_items']] as [$kind, $list]) {
            yield "{$kind} {$list} text" => [$kind, $list, 'abc', ''];
            yield "{$kind} {$list} objekt místo seznamu" => [$kind, $list, ['text' => 'A', 'amount' => 100], ''];
            yield "{$kind} {$list} číslo místo položky" => [$kind, $list, [['text' => 'A', 'amount' => 1], 5000], '.1'];
            yield "{$kind} {$list} text nad 255 znaků" => [$kind, $list, [['text' => str_repeat('ž', 256), 'amount' => 1]], '.0.text'];
            yield "{$kind} {$list} text jako pole" => [$kind, $list, [['text' => ['A'], 'amount' => 1]], '.0.text'];
            yield "{$kind} {$list} seznam místo položky" => [$kind, $list, [[5000]], '.0'];
        }
    }

    /** Do limitu se počítá každá položka, která by se uložila nebo je chybná, ne jen úplná. */
    #[DataProvider('countedItems')]
    public function testLimitCountsItemsWithAmountOrTextOnly(array $items, array $keys): void
    {
        [$status, $body] = $this->put($this->openReturn('po'), ['manual_increase_items' => $items]);
        self::assertSame(422, $status, 'uloženo položek: ' . count($body['return']['inputs']['manual_increase_items'] ?? []));
        self::assertSame($keys, array_keys($body['error']['fields']));
    }

    /** @return iterable<string, array{list<array<string,mixed>>, list<string>}> */
    public static function countedItems(): iterable
    {
        $list = 'manual_increase_items';
        yield 'jen částky' => [array_fill(0, 201, ['text' => '', 'amount' => 1]), [$list]];
        yield 'jen texty' => [array_fill(0, 201, ['text' => 'A', 'amount' => 0]), [$list]];
        yield 'poslední má jen chybný text' => [[...array_fill(0, 200, ['text' => 'A', 'amount' => 1]), ['text' => ['A'], 'amount' => 0]], [$list . '.200.text', $list]];
        yield 'poslední je záporná bez textu' => [[...array_fill(0, 200, ['text' => 'A', 'amount' => 1]), ['text' => '', 'amount' => -1]], [$list . '.200.amount', $list]];
    }

    /** @return iterable<string, array{string, string, mixed, string}> */
    public static function unusableAmounts(): iterable
    {
        $lists = ['po' => ['manual_increase_items', 'manual_decrease_items', 'donation_items'],
            'fo' => ['manual_increase_items', 'manual_decrease_items'], '504' => ['donation_items']];
        $amounts = ['formátovaný text' => ['1 234,50', 'jako číslo'], 'slovo' => ['abc', 'jako číslo'], 'pole' => [[5], 'jako číslo'],
            'logická hodnota' => [true, 'jako číslo'], 'nad mezí' => [1000000000000.01, 'příliš vysoká'], 'nekonečno' => ['1e999', 'příliš vysoká']];
        foreach ($lists as $kind => $names) {
            foreach ($names as $list) {
                foreach ($amounts as $name => [$amount, $message]) {
                    yield "{$kind} {$list} {$name}" => [(string) $kind, $list, $amount, $message];
                }
            }
        }
    }

    #[DataProvider('unusableAmounts')]
    public function testUnusableAmountIsRejectedInsteadOfRewritten(string $kind, string $list, mixed $amount, string $message): void
    {
        $path = $this->openReturn($kind);
        $before = $this->draft($kind);
        [$status, $body] = $this->put($path, [$list => [['text' => 'Syntetická', 'amount' => $amount]]]);
        self::assertSame(422, $status, json_encode($body['return']['inputs'] ?? $body, JSON_UNESCAPED_UNICODE));
        self::assertSame('tax_return_items_invalid', $body['error']['code']);
        self::assertStringContainsString($message, $body['error']['fields'][$list . '.0.amount'][0]);
        self::assertSame($before, $this->draft($kind));
    }

    /** Nad 200 položek se seznam neořízne; prázdné řádky formuláře se do počtu neberou. */
    #[DataProvider('longLists')]
    public function testListOverLimitIsRejectedWhole(string $kind, string $list): void
    {
        $path = $this->openReturn($kind);
        $items = array_map(static fn (int $i): array => ['text' => 'Položka ' . $i, 'amount' => 2000 + $i], range(1, 201));
        $before = $this->draft($kind);
        [$status, $body] = $this->put($path, [$list => $items]);
        self::assertSame(422, $status, 'uloženo položek: ' . count($body['return']['inputs'][$list] ?? []));
        self::assertSame([$list], array_keys($body['error']['fields']));
        // Limit 2 000 Kč platí pro jednotlivý dar (§ 20 odst. 8 ZDP), sloučení by ho obešlo.
        self::assertStringContainsString($list === 'donation_items' ? 'neslučujte' : 'nejvýš 200', $body['error']['fields'][$list][0]);
        self::assertSame($before, $this->draft($kind));

        [$status, $body] = $this->put($path, [$list => [['text' => ' ', 'amount' => ''], ...array_slice($items, 0, 200)]]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertCount(200, $body['return']['inputs'][$list]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function longLists(): iterable
    {
        yield 'DPPO zvyšující' => ['po', 'manual_increase_items'];
        yield 'DPPO snižující' => ['po', 'manual_decrease_items'];
        yield 'DPPO dary' => ['po', 'donation_items'];
        yield 'DPFO zvyšující' => ['fo', 'manual_increase_items'];
        yield 'DPFO snižující' => ['fo', 'manual_decrease_items'];
    }

    /** Platné tvary beze změny: číselný text, prázdná hodnota, null a přesně horní mez. */
    public function testUsableAmountsAreStoredUnchanged(): void
    {
        $items = array_map(static fn (mixed $amount): array => ['text' => 'Syntetická', 'amount' => $amount], ['1234.50', '', null, 1000000000000, 0.01]);
        [$status, $body] = $this->put($this->openReturn('po'), ['manual_increase_items' => [...$items, ['text' => 'Bez částky']]]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertEquals([1234.5, 0, 0, 1000000000000, 0.01, 0], array_column($body['return']['inputs']['manual_increase_items'], 'amount'));
    }

    /** Uložený koncept, který by dnes neprošel, uložení jiného pole neblokuje a jeho seznam se neořízne. */
    public function testStoredLongListSurvivesPartialSave(): void
    {
        $path = $this->openReturn('po');
        $this->storeInputs('po', ['manual_increase_items' => array_map(static fn (int $i): array => ['text' => 'Položka ' . $i, 'amount' => $i], range(1, 205))]);
        [$status, $body] = $this->put($path, ['notes' => 'jiné pole']);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertCount(205, $body['return']['inputs']['manual_increase_items']);
    }

    public function testAllNegativeItemsAreReportedAtOnce(): void
    {
        $path = $this->openReturn('po');
        [$status, $body] = $this->put($path, [
            'manual_increase_items' => [['text' => 'A', 'amount' => -1], ['text' => 'B', 'amount' => '-0.005']],
            'donation_items' => [['text' => 'C', 'amount' => -5000]],
        ]);
        self::assertSame(422, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertSame(['manual_increase_items.0.amount', 'manual_increase_items.1.amount', 'donation_items.0.amount'],
            array_keys($body['error']['fields']));
    }

    /** Nula, částka zaokrouhlená na 0,00 a uložení bez položek projdou jako dřív. */
    #[DataProvider('profiles')]
    public function testZeroRoundedZeroAndPartialSavePass(string $kind): void
    {
        $path = $this->openReturn($kind);
        $list = $kind === '504' ? 'donation_items' : 'manual_increase_items';
        if ($kind !== '504') {
            $this->storeInputs($kind, [$list => [['text' => 'Uložená nula', 'amount' => 0]]]);
            [$status, $body] = $this->put($path, ['notes' => 'bez položek']);
            self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
            self::assertSame('Uložená nula', $body['return']['inputs'][$list][0]['text']);
        }
        $items = $kind === '504' ? [['text' => '', 'amount' => -0.004]] : [['text' => 'Zaokrouhlená', 'amount' => -0.004], ['text' => 'Nula', 'amount' => 0]];
        [$status, $body] = $this->put($path, [$list => $items]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertEquals($kind === '504' ? [] : [0, 0], array_column($body['return']['inputs'][$list], 'amount'));
    }

    /** @return iterable<string, array{string}> */
    public static function profiles(): iterable
    {
        foreach (self::PROFILES as $name => $kind) {
            yield $name => [$kind];
        }
    }

    /** Ztráta ze zahraniční provozovny se zadává záporně (ř. 210), oprava ručních položek se jí netýká. */
    public function testForeignLossStaysNegative(): void
    {
        [$status, $body] = $this->put($this->openReturn('po'), ['foreign_exempt_items' => [['country' => 'DE', 'text' => 'Ztráta provozovny', 'amount' => -50000]]]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertEquals(-50000, $body['return']['inputs']['foreign_exempt_items'][0]['amount']);
    }

    public function testErrorFollowsRequestLanguage(): void
    {
        $path = $this->openReturn('po');
        Locale::set('en');
        foreach (['manual_increase_items' => 'decreasing items', 'manual_decrease_items' => 'increasing items', 'donation_items' => 'remove the item'] as $list => $advice) {
            [$status, $body] = $this->put($path, [$list => [['text' => 'Synthetic', 'amount' => -100]]]);
            self::assertSame(422, $status);
            self::assertStringContainsString('was not saved', $body['error']['message']);
            self::assertStringContainsString($advice, $body['error']['fields'][$list . '.0.amount'][0]);
        }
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
                SELECT ?, "Testovací 1", "Praha", "11000", country_id, "negative-item@example.test", default_currency_id, default_vat_rate_id,
                    ?, ?, "12345679", ?, "451", "62020" FROM supplier WHERE id = ?')
                ->execute(['Záporná položka', $kind, $kind === 'po' ? 'double_entry' : 'tax_evidence',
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

    /** @return array{int, array<string,mixed>} */
    private function put(string $path, array $inputs): array
    {
        $kind = str_contains($path, '/fo/') ? 'fo' : 'po';
        $request = (new ServerRequestFactory())->createServerRequest('PUT', $path)
            ->withParsedBody(['inputs' => $inputs, 'row_version' => (int) $this->draft($kind)['row_version']])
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
