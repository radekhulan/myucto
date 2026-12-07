<?php

declare(strict_types=1);

namespace MyInvoice\Service\Import;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Support\CompanyIdNormalizer;

/**
 * Kontrola ODBĚRATELE vydaného dokladu ze souboru ještě před dohledáním karty
 * ({@see ClientResolver}).
 *
 * ── Vlastní firma podle IČO (oba režimy) ────────────────────────────────────────────
 * Zdrojový systém umí u odběratele omylem nechat IČO VYSTAVITELE (faktura polskému
 * odběrateli se správným jménem, adresou a DIČ PL…, ale s IČO vlastní firmy). Dohledání
 * podle IČO pak z odběratele udělalo vlastní firmu: kartu i ARES našly vystavitele, doklad
 * dostal jeho jméno, adresu a DIČ CZ… a jako tuzemské plnění vypadl z přiznání k DPH
 * i ze souhrnného hlášení. Odběratelem vlastní firma jen kvůli IČO být nesmí, proto se
 * tohle hlídá v OBOU režimech: když doklad vlastní firmu jinak vyvrací (jiné DIČ, jiný
 * název), IČO se zahodí a odběratel se dohledá podle DIČ a jména z dokladu. Když ji
 * nevyvrací ničím, doklad zůstane, jak je, ale vždy s varováním.
 *
 * ── Země odběratele (jen přísný režim) ──────────────────────────────────────────────
 * Chybí-li v dokladu země, dosazuje karta odběratele výchozí ČR a doklad pro slovenskou
 * firmu s DIČ SK… se pak tváří jako tuzemský. V přísném režimu se země vezme z prefixu
 * DIČ, který je součástí dokladu; rozpor země a prefixu DIČ se jen ohlásí.
 */
final class ImportedClientIdentity
{
    /**
     * Prefixy DIČ členských států EU (VIES) → ISO kód země. Řecko má prefix EL.
     * Jiné prefixy zemi neurčují spolehlivě, proto se z nich nic neodvozuje.
     */
    private const EU_VAT_PREFIXES = [
        'AT' => 'AT', 'BE' => 'BE', 'BG' => 'BG', 'CY' => 'CY', 'CZ' => 'CZ', 'DE' => 'DE',
        'DK' => 'DK', 'EE' => 'EE', 'EL' => 'GR', 'ES' => 'ES', 'FI' => 'FI', 'FR' => 'FR',
        'HR' => 'HR', 'HU' => 'HU', 'IE' => 'IE', 'IT' => 'IT', 'LT' => 'LT', 'LU' => 'LU',
        'LV' => 'LV', 'MT' => 'MT', 'NL' => 'NL', 'PL' => 'PL', 'PT' => 'PT', 'RO' => 'RO',
        'SE' => 'SE', 'SI' => 'SI', 'SK' => 'SK',
    ];

    /** @var array<int, array{ic:?string, dic:?string, name:string}> */
    private array $own = [];

    public function __construct(private readonly Connection $db) {}

    /**
     * @param array<string,mixed> $client odběratel z dokladu (výstup parseru)
     * @return array{client:array<string,mixed>, warnings:list<string>, notes:list<string>}
     */
    public function review(array $client, int $supplierId, bool $strict): array
    {
        $warnings = [];
        $notes = [];

        $ic = CompanyIdNormalizer::ic(isset($client['ic']) ? (string) $client['ic'] : null);
        $own = $this->ownCompany($supplierId);
        if ($ic !== null && $own['ic'] !== null && $ic === $own['ic']) {
            $name = trim((string) ($client['company_name'] ?? ''));
            $docDic = CompanyIdNormalizer::dic(isset($client['dic']) ? (string) $client['dic'] : null);
            $dicDiffers = $docDic !== null && !self::sameDic($docDic, $own['dic']);
            $nameKey = CompanyIdNormalizer::nameKey($name);
            $nameDiffers = $nameKey !== null && $nameKey !== CompanyIdNormalizer::nameKey($own['name']);
            if ($dicDiffers || ($docDic === null && $nameDiffers)) {
                $client['ic'] = null;
                $warnings[] = sprintf(
                    'Odběratel „%s"%s má v dokladu IČO %s, což je IČO vaší vlastní firmy. Doklad jsme podle IČO '
                        . 'nespárovali s vaší firmou: IČO jsme u odběratele vynechali a převzali ho podle %s z dokladu. '
                        . 'Opravte IČO odběratele ve zdrojovém systému a zkontrolujte kartu odběratele.',
                    $name !== '' ? $name : '?',
                    $docDic !== null ? ' (DIČ ' . $docDic . ')' : '',
                    $ic,
                    $docDic !== null ? 'jména, adresy a DIČ' : 'jména a adresy',
                );
            } else {
                $warnings[] = sprintf(
                    'Odběratelem dokladu je podle IČO %s vaše vlastní firma. Zkontrolujte, že doklad '
                        . 'skutečně patří vaší firmě jako odběrateli, jinak opravte odběratele ve zdrojovém systému.',
                    $ic,
                );
            }
        }

        if ($strict) {
            $country = strtoupper(trim((string) ($client['country_iso2'] ?? '')));
            $dicCountry = self::countryFromDic(isset($client['dic']) ? (string) $client['dic'] : null);
            if ($country === '' && $dicCountry !== null) {
                $client['country_iso2'] = $dicCountry;
                $notes[] = sprintf(
                    'Doklad neuvádí zemi odběratele; převzali jsme ji z prefixu jeho DIČ (%s).',
                    $dicCountry,
                );
            } elseif ($country !== '' && $dicCountry !== null && $dicCountry !== $country) {
                $warnings[] = sprintf(
                    'Země odběratele v dokladu (%s) neodpovídá prefixu jeho DIČ (%s). Převzali jsme zemi '
                        . 'z dokladu; ověřte ji, rozhoduje o zařazení plnění v přiznání k DPH '
                        . 'a v souhrnném hlášení.',
                    $country,
                    (string) CompanyIdNormalizer::dic((string) $client['dic']),
                );
            }
        }

        return ['client' => $client, 'warnings' => $warnings, 'notes' => $notes];
    }

    /** Země členského státu podle prefixu DIČ, nebo `null`. */
    public static function countryFromDic(?string $dic): ?string
    {
        $normalized = CompanyIdNormalizer::dic($dic);
        if ($normalized === null || preg_match('/^([A-Z]{2})[0-9A-Z]/', $normalized, $m) !== 1) {
            return null;
        }

        return self::EU_VAT_PREFIXES[$m[1]] ?? null;
    }

    /**
     * Shoda dvou normalizovaných DIČ. Česká karta mívá DIČ i bez prefixu země
     * („12345678" proti „CZ12345678"), proto se prefix porovná jen tam, kde ho mají obě.
     */
    public static function sameDic(?string $a, ?string $b): bool
    {
        if ($a === null || $b === null) {
            return false;
        }
        if ($a === $b) {
            return true;
        }
        $strip = static fn (string $v): string => (string) preg_replace('/^[A-Z]{2}(?=\d)/', '', $v);
        $aPrefixed = $strip($a) !== $a;
        $bPrefixed = $strip($b) !== $b;

        return $aPrefixed !== $bPrefixed && $strip($a) === $strip($b);
    }

    /** @return array{ic:?string, dic:?string, name:string} */
    private function ownCompany(int $supplierId): array
    {
        if (!isset($this->own[$supplierId])) {
            $stmt = $this->db->pdo()->prepare('SELECT ic, dic, company_name FROM supplier WHERE id = ?');
            $stmt->execute([$supplierId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
            $this->own[$supplierId] = [
                'ic'   => CompanyIdNormalizer::ic(isset($row['ic']) ? (string) $row['ic'] : null),
                'dic'  => CompanyIdNormalizer::dic(isset($row['dic']) ? (string) $row['dic'] : null),
                'name' => (string) ($row['company_name'] ?? ''),
            ];
        }

        return $this->own[$supplierId];
    }
}
