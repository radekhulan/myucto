<?php

declare(strict_types=1);

namespace MyInvoice\Support;

/**
 * Normalizace IČO/DIČ pro POROVNÁNÍ — jediný zdroj pravdy pro tvar, který dřív
 * duplikovaly per-file `normalizeIc()` metody v importních třídách.
 *
 * IČO: české IČO má vždy 8 číslic. AI extrakce z PDF čte IČO jako číslo, takže u
 * firem s IČO začínajícím nulou (např. „01234567") ztratí úvodní nulu a vrátí jen
 * 7 číslic. Bez zero-padu na 8 míst pak řetězcové porovnání dvou correctních IČO
 * vypadá jako neshoda — cross-tenant guard (»Faktura adresovaná jinému plátci«)
 * legitimní doklad odmítne (BUG 2, vendor bugreport 2026-08-06) a karta dodavatele
 * se založí podruhé místo napárování na existující (FR 2, tamtéž).
 *
 * DIČ: porovnáváme bez mezer a bez jiných než alfanumerických znaků, velkými
 * písmeny — v datech se vyskytuje jak „CZ 12345678", tak „CZ12345678" pro týž
 * subjekt.
 *
 * Použití: guard adresáta v {@see \MyInvoice\Service\Import\AiPdfExtractor},
 * {@see \MyInvoice\Service\Import\AiIssuedInvoiceExtractor},
 * {@see \MyInvoice\Service\Import\IsdocToPurchaseInvoiceMapper}, a zakládání/dedup
 * karty dodavatele v {@see \MyInvoice\Service\Import\ClientResolver} a
 * {@see \MyInvoice\Service\Client\VendorDuplicateFinder}.
 */
final class CompanyIdNormalizer
{
    /**
     * Jen číslice; pokud jich je 1–8, doplní zleva nulami na 8 (kanonický tvar
     * českého IČO). Delší (chybná/zahraniční) hodnoty necháváme beze změny — tady
     * neřešíme validitu, jen odstraňujeme zero-pad artefakt AI extrakce.
     */
    public static function ic(?string $ic): ?string
    {
        $clean = preg_replace('/\D/', '', (string) $ic) ?? '';
        if ($clean === '') {
            return null;
        }
        return strlen($clean) <= 8 ? str_pad($clean, 8, '0', STR_PAD_LEFT) : $clean;
    }

    /**
     * SQL výraz se stejnou normalizací jako {@see self::ic()} nad sloupcem s IČO.
     * Samotný `LPAD(…, 8, '0')` delší hodnotu ořízne na 8 znaků, takže zahraniční
     * identifikátor s víc číslicemi (maďarské daňové číslo apod.) se s výsledkem
     * ic() nikdy neshodl a import zakládal ke každému dokladu novou kartu.
     */
    public static function icSql(string $column): string
    {
        $digits = "REGEXP_REPLACE({$column}, '[^0-9]', '')";
        return "IF(CHAR_LENGTH({$digits}) <= 8, LPAD({$digits}, 8, '0'), {$digits})";
    }

    /**
     * Odstraní mezery a jakékoli nealfanumerické znaky, převede na velká písmena.
     * „CZ 12345678" i „cz12345678" normalizuje na „CZ12345678".
     */
    public static function dic(?string $dic): ?string
    {
        $clean = preg_replace('/[^A-Za-z0-9]/', '', (string) $dic) ?? '';
        $clean = strtoupper($clean);
        return $clean !== '' ? $clean : null;
    }

    /** Právní formy jako sledy tokenů po {@see self::nameKey()} normalizaci, delší dřív. */
    private const LEGAL_FORM_SUFFIXES = [
        'spol s r o', 'sp z o o', 's r o', 'v o s', 'k s', 'z s', 'z u', 'o p s', 'a s',
        'sro', 'as', 'spol', 'gmbh', 'ltd', 'llc', 'inc', 'plc', 'se', 'ag', 'kg', 'sa',
    ];

    /**
     * Klíč názvu firmy pro tolerantní porovnání: malá písmena, bez diakritiky,
     * interpunkce a koncové právní formy. „Novák, spol. s r.o." i „NOVAK s.r.o."
     * dají „novak". Právní forma se odstraňuje jen na konci názvu, uprostřed může
     * být součástí jména.
     */
    public static function nameKey(?string $name): ?string
    {
        $key = self::plainKey($name);
        do {
            $before = $key;
            foreach (self::LEGAL_FORM_SUFFIXES as $form) {
                if ($key !== $form && str_ends_with($key, ' ' . $form)) {
                    $key = rtrim(substr($key, 0, -strlen($form)));
                    break;
                }
            }
        } while ($key !== $before);
        return $key !== '' ? $key : null;
    }

    /**
     * Končí název právní formou („s.r.o.", „sp. z o.o.", „GmbH")? Takový odběratel je firma,
     * ne fyzická osoba, i když doklad neuvádí IČO.
     */
    public static function hasLegalForm(?string $name): bool
    {
        $plain = self::plainKey($name);
        return $plain !== '' && self::nameKey($name) !== $plain;
    }

    /** Malá písmena bez diakritiky a interpunkce, slova oddělená mezerou. */
    private static function plainKey(?string $name): string
    {
        $lower = mb_strtolower(trim((string) $name), 'UTF-8');
        $ascii = strtr($lower, [
            'á' => 'a', 'č' => 'c', 'ď' => 'd', 'é' => 'e', 'ě' => 'e', 'í' => 'i',
            'ň' => 'n', 'ó' => 'o', 'ř' => 'r', 'š' => 's', 'ť' => 't', 'ú' => 'u',
            'ů' => 'u', 'ý' => 'y', 'ž' => 'z', 'ä' => 'a', 'ô' => 'o', 'ĺ' => 'l',
            'ľ' => 'l', 'ŕ' => 'r', 'ü' => 'u', 'ö' => 'o', 'ß' => 'ss', 'à' => 'a',
            'è' => 'e', 'ç' => 'c', 'ê' => 'e', 'î' => 'i', 'û' => 'u', 'ł' => 'l',
            'ą' => 'a', 'ę' => 'e', 'ś' => 's', 'ź' => 'z', 'ż' => 'z', 'ć' => 'c', 'ń' => 'n',
        ]);
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $ascii));
    }

    /**
     * Akademické tituly a vědecké hodnosti jako tokeny po {@see self::plainKey()} normalizaci.
     * Víceslovné tvary vznikají z teček uvnitř zkratky („Ph.D." → „ph d").
     */
    private const PERSON_TITLE_SEQUENCES = [
        ['dr', 'h', 'c'], ['ph', 'd'], ['th', 'd'], ['ll', 'm'], ['ll', 'b'], ['ing', 'arch'],
    ];

    private const PERSON_TITLE_TOKENS = [
        'bc', 'bca', 'ing', 'ingarch', 'mgr', 'mga', 'mudr', 'mddr', 'mvdr', 'judr', 'phdr', 'rndr',
        'paeddr', 'pharmdr', 'thdr', 'thlic', 'thmgr', 'thbc', 'icdr', 'rsdr', 'dr', 'drsc', 'csc',
        'phd', 'thd', 'artd', 'dis', 'mba', 'emba', 'dba', 'mpa', 'msc', 'bsc', 'llm', 'llb',
        'doc', 'prof',
    ];

    /**
     * Klíč jména osoby nezávislý na pořadí slov a na titulech: {@see self::nameKey()} se
     * seřazenými slovy, bez akademických titulů a hodností před jménem i za ním. Jméno
     * fyzické osoby se v různých systémech píše „Novák Jan", „Jan Novák" i „Ing. Jan Novák,
     * Ph.D."; všechny podoby dají „jan novak".
     *
     * Jen pro jména osob (párování odběratele bez IČO a DIČ, shoda jména u stejného IČO).
     * Název firmy porovnává {@see self::nameKey()}, kde tituly zůstávají („Dr. Max").
     * Skládá-li se jméno jen z titulů, zůstanou.
     */
    public static function nameTokensKey(?string $name): ?string
    {
        $key = self::nameKey($name);
        if ($key === null) {
            return null;
        }
        $tokens = explode(' ', $key);
        $withoutTitles = self::withoutPersonTitles($tokens);
        if ($withoutTitles !== []) {
            $tokens = $withoutTitles;
        }
        sort($tokens, SORT_STRING);

        return implode(' ', $tokens);
    }

    /**
     * @param list<string> $tokens
     * @return list<string>
     */
    private static function withoutPersonTitles(array $tokens): array
    {
        $out = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            foreach (self::PERSON_TITLE_SEQUENCES as $sequence) {
                if (array_slice($tokens, $i, count($sequence)) === $sequence) {
                    $i += count($sequence) - 1;
                    continue 2;
                }
            }
            if (!in_array($tokens[$i], self::PERSON_TITLE_TOKENS, true)) {
                $out[] = $tokens[$i];
            }
        }

        return $out;
    }
}
