<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Import;

use MyInvoice\Service\Import\IdokladImportService;
use PHPUnit\Framework\TestCase;

/**
 * Dvě chyby importu z iDokladu:
 *
 *  1. Sleva na celý doklad (DiscountType = 3) se aplikovala dvakrát. Jednotkové ceny z
 *     `Items[].Prices.TotalWithoutVat` jsou v iDokladu už po slevě, hlavičková sleva se
 *     k nim nesmí přičíst znovu (vydané faktury, dobropisy ani přijaté faktury).
 *  2. Dobropisy končily `Too few arguments` — `importIssuedCorrections()` volalo
 *     `applyIssuedPaymentState()` bez osmého argumentu `$documentDate`.
 *
 * Testovací data jsou syntetická.
 */
final class IdokladDiscountAndCreditNoteTest extends TestCase
{
    private const SERVICE = __DIR__ . '/../../../../src/Service/Import/IdokladImportService.php';

    /**
     * Doklad se slevou 25 % na celý doklad. Částky v `Prices` jsou už po slevě.
     *
     * @return array<string,mixed>
     */
    private static function discountedDocument(): array
    {
        return [
            'DiscountType'       => 3,
            'DiscountPercentage' => 25.0,
            'Items' => [
                [
                    'Name' => 'Položka A', 'Amount' => 2.0, 'VatRate' => 21.0, 'PriceType' => 0,
                    'Prices' => ['UnitPrice' => 242.0, 'TotalWithoutVat' => 300.0, 'TotalWithVat' => 363.0, 'TotalVat' => 63.0],
                ],
                [
                    'Name' => 'Položka B', 'Amount' => 1.0, 'VatRate' => 21.0, 'PriceType' => 0,
                    'Prices' => ['UnitPrice' => 121.0, 'TotalWithoutVat' => 75.0, 'TotalWithVat' => 90.75, 'TotalVat' => 15.75],
                ],
            ],
        ];
    }

    public function testHeaderDiscountIsNotCarriedOverBecauseItemPricesAreAlreadyDiscounted(): void
    {
        $doc = self::discountedDocument();

        self::assertSame(0.0, IdokladImportService::idokladHeaderDiscountPercent($doc));
    }

    public function testDocumentTotalMatchesIdokladAfterImportPricing(): void
    {
        $doc = self::discountedDocument();

        $net = 0.0;
        foreach ($doc['Items'] as $line) {
            $net += IdokladImportService::idokladNetUnitPrice($line, (float) $line['VatRate']) * (float) $line['Amount'];
        }
        $net *= 1 - IdokladImportService::idokladHeaderDiscountPercent($doc) / 100.0;

        // iDoklad: 300 + 75 = 375 bez DPH. Dvojí odečtení slevy by dalo 281,25.
        self::assertEqualsWithDelta(375.0, $net, 0.005);
    }

    public function testServiceNeverReadsHeaderDiscountDirectly(): void
    {
        // Hlavičkovou slevu smí číst jen idokladHeaderDiscountPercent(); vydané doklady,
        // dobropisy i přijaté faktury ji berou odtamtud. Tokeny, ne řetězec v textu,
        // aby komentář guard neotrávil.
        $literals = [];
        foreach (token_get_all((string) file_get_contents(self::SERVICE)) as $token) {
            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $literals[] = trim($token[1], "'\"");
            }
        }
        $headerReads = array_keys(array_filter($literals, static fn (string $s): bool => $s === 'DiscountType'));

        self::assertSame([], $headerReads, 'Hlavičková sleva (DiscountType) se v importu nesmí číst mimo helper.');

        $calls = preg_match_all('/self::idokladHeaderDiscountPercent\(/', (string) file_get_contents(self::SERVICE));
        self::assertGreaterThanOrEqual(3, $calls, 'Vydané faktury, dobropisy i přijaté faktury musí volat společný helper.');
    }

    public function testEveryApplyIssuedPaymentStateCallPassesAllRequiredArguments(): void
    {
        $required = (new \ReflectionMethod(IdokladImportService::class, 'applyIssuedPaymentState'))
            ->getNumberOfRequiredParameters();

        $tokens = token_get_all((string) file_get_contents(self::SERVICE));
        $count = count($tokens);
        $callCounts = [];

        for ($n = 0; $n < $count; $n++) {
            if (!is_array($tokens[$n]) || $tokens[$n][0] !== T_STRING || $tokens[$n][1] !== 'applyIssuedPaymentState') {
                continue;
            }
            // Jen volání `->applyIssuedPaymentState(`, ne deklarace metody.
            $prev = self::previousSignificant($tokens, $n);
            if ($prev === null || !is_array($prev) || $prev[0] !== T_OBJECT_OPERATOR) {
                continue;
            }

            $depth = 0;
            $args = 0;
            $hasContent = false;
            for ($m = $n + 1; $m < $count; $m++) {
                $t = $tokens[$m];
                $text = is_array($t) ? $t[1] : $t;
                if ($text === '(' || $text === '[' || $text === '{') {
                    $depth++;
                    if ($depth > 1) $hasContent = true;
                    continue;
                }
                if ($text === ')' || $text === ']' || $text === '}') {
                    $depth--;
                    if ($depth === 0) break;
                    continue;
                }
                if ($depth === 1 && $text === ',') {
                    $args++;
                    $hasContent = false;
                    continue;
                }
                if (!is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    $hasContent = true;
                }
            }
            $callCounts[] = $args + ($hasContent ? 1 : 0);
        }

        self::assertNotSame([], $callCounts, 'Guard nenašel žádné volání applyIssuedPaymentState().');
        foreach ($callCounts as $given) {
            self::assertGreaterThanOrEqual($required, $given, 'applyIssuedPaymentState() volaná s méně argumenty, než vyžaduje (dobropisy končily Too few arguments).');
        }
    }

    /**
     * @param list<array{0:int,1:string,2:int}|string> $tokens
     * @return array{0:int,1:string,2:int}|string|null
     */
    private static function previousSignificant(array $tokens, int $index): array|string|null
    {
        for ($k = $index - 1; $k >= 0; $k--) {
            $t = $tokens[$k];
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return $t;
        }
        return null;
    }
}
