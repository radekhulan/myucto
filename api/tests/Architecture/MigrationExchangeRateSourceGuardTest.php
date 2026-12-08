<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Architecture;

use MyInvoice\Tests\Support\PhpSourceRegions;
use MyInvoice\Tests\Support\SourceCorpus;
use PHPUnit\Framework\TestCase;

/**
 * Převody z jiných programů čtou kurzy ČNB jen přes sdílenou přípravu kurzů
 * ({@see \MyInvoice\Service\Migration\Shared\MigrationExchangeRates}).
 *
 * Vzniklo z převodu POHODY za rok 2026 na instanci, která měla kurzy EUR až od 24. 9. 2026:
 * `PohodaForeignBank` četl `exchange_rates` přímo a počáteční stav měnového účtu bez chyby
 * nedopočítal, `PohodaForeignIssuedRepair` bez kurzu nic neporovnal a změnu měny pustil.
 * Výsledek převodu tak závisel na obsahu cache kurzů. Sdílená cesta kurzy před převodem
 * doplní, bez nich převod zastaví a chybějící kurz vrací jako null.
 *
 * Guard hlídá, že žádná služba v `api/src/Service/Migration` nesáhne na tabulku
 * `exchange_rates`, na `CnbExchangeRateClient` ani na `CnbRateHistory` mimo sdílenou třídu.
 * Výjimku dostává METODA (soubor::metoda) s důvodem, nikdy celý soubor.
 */
final class MigrationExchangeRateSourceGuardTest extends TestCase
{
    /** Sdílená cesta převodů ke kurzům (SSOT), ne výjimka. */
    private const SSOT = 'Shared/MigrationExchangeRates.php';

    private const PATTERNS = [
        'exchange_rates' => '/\bexchange_rates\b/',
        'CnbExchangeRateClient' => '/\bCnbExchangeRateClient\b/',
        'CnbRateHistory' => '/\bCnbRateHistory\b/',
    ];

    /**
     * Metody, které smí kurzy číst mimo sdílenou cestu. Klíč `soubor::metoda` (pod
     * api/src/Service/Migration), hodnota = důvod. Nový záznam jen s věcným odůvodněním.
     *
     * @var array<string,string>
     */
    private const ALLOWED = [];

    public function testMigrationServicesReadRatesOnlyThroughSharedPath(): void
    {
        $offenders = [];
        foreach ($this->sources() as $rel => $code) {
            if ($rel === self::SSOT) {
                continue;
            }
            array_push($offenders, ...self::offenders($rel, $code));
        }
        self::assertSame([], $offenders, sprintf(
            "Převod čte kurzy ČNB mimo sdílenou cestu. Kurz převodu čti přes\n"
                . "MigrationExchangeRates (rateOn/ratesBetween, příprava ensure/check), jinak výsledek\n"
                . "převodu závisí na obsahu cache kurzů. Výjimku uděl metodě s důvodem:\n  %s",
            implode("\n  ", $offenders),
        ));
    }

    public function testAllowlistPointsToExistingMethods(): void
    {
        $sources = $this->sources();
        $stale = [];
        foreach (array_keys(self::ALLOWED) as $key) {
            [$rel, $symbol] = explode('::', $key, 2);
            if (!isset($sources[$rel]) || PhpSourceRegions::missingSymbols($sources[$rel], [$symbol]) !== []) {
                $stale[] = $key;
            }
        }
        self::assertSame([], $stale, 'Výjimka pro metodu, která už neexistuje, nic nekryje.');
    }

    public function testSharedPathExistsAndUsesRateHistory(): void
    {
        $sources = $this->sources();
        self::assertArrayHasKey(self::SSOT, $sources, 'Sdílená cesta převodů ke kurzům zmizela - guard by nic nehlídal.');
        self::assertMatchesRegularExpression(self::PATTERNS['CnbRateHistory'], $sources[self::SSOT]);
    }

    /** Pojistka proti tichému guardu: kanonické porušení musí najít, komentář ne. */
    public function testGuardFindsCanonicalViolationAndIgnoresComments(): void
    {
        $code = <<<'PHP'
            <?php
            final class Sample
            {
                /** Kurz z tabulky exchange_rates jen v komentáři. */
                public function documented(): void
                {
                    // CnbExchangeRateClient tu jen popisujeme.
                }

                public function reads(\PDO $pdo): mixed
                {
                    return $pdo->query('SELECT rate FROM exchange_rates')->fetchColumn();
                }

                public function fetches(CnbExchangeRateClient $cnb): void
                {
                }
            }
            PHP;
        self::assertSame([
            'Sample.php:12 reads() exchange_rates',
            'Sample.php:15 fetches() CnbExchangeRateClient',
        ], self::offenders('Sample.php', $code));
    }

    /** @return list<string> */
    private static function offenders(string $rel, string $code): array
    {
        $out = [];
        $lines = explode("\n", self::withoutComments($code));
        foreach ($lines as $i => $line) {
            foreach (self::PATTERNS as $label => $pattern) {
                if (preg_match($pattern, $line) !== 1) {
                    continue;
                }
                $symbol = PhpSourceRegions::symbolAtLine($code, $i + 1);
                if ($symbol !== null && isset(self::ALLOWED[$rel . '::' . $symbol])) {
                    continue;
                }
                $out[] = sprintf('%s:%d %s %s', $rel, $i + 1, $symbol !== null ? $symbol . '()' : '(hlavička)', $label);
            }
        }
        return $out;
    }

    /** Kód bez komentářů; čísla řádků zůstanou. */
    private static function withoutComments(string $code): string
    {
        $out = '';
        foreach (token_get_all($code) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $out .= str_repeat("\n", substr_count($token[1], "\n"));
                continue;
            }
            $out .= is_array($token) ? $token[1] : $token;
        }
        return $out;
    }

    /** @return array<string,string> cesta pod api/src/Service/Migration => kód */
    private function sources(): array
    {
        $dir = dirname(__DIR__, 2) . '/src/Service/Migration';
        $out = [];
        foreach (SourceCorpus::files($dir) as $path) {
            $out[str_replace('\\', '/', substr($path, strlen($dir) + 1))] = SourceCorpus::read($path);
        }
        return $out;
    }
}
