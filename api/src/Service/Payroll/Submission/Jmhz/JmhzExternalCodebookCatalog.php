<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\Jmhz;

use MyInvoice\Service\Payroll\CzIscoCodebook;
use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;

final class JmhzExternalCodebookCatalog
{
    /**
     * Původní otisk ze 13. 8. 2026. Soubory se nedistribuují (zdroje jsou bajtově
     * shodné s pokrytím do 31. 8.) a k výběru podle data se nepoužívá; identita
     * zůstává registrovaná kvůli uloženým proveniencím pracovišť.
     */
    public const HISTORICAL_OVERLAY_KEY =
        'jmhz-external-codebooks-cisob-2026_czemalfa-2026-08-13-v1';
    public const HISTORICAL_MANIFEST_SHA256 =
        '9135eb3396c7ee35268de74b7c3c0b0e330f44e8c918e3fd2f1540d3bff45f13';
    public const AUGUST_2026_OVERLAY_KEY =
        'jmhz-external-codebooks-cisob-511-2025-through-2026-08-31_czemalfa-2026-08-13-v1';
    public const AUGUST_2026_MANIFEST_SHA256 =
        '4f974e3de74e82dfeb381b37c884d15668a7bd4f9b91281f5d765bb79627a432';
    public const DEFAULT_OVERLAY_KEY =
        'jmhz-external-codebooks-cisob-145-2026_czemalfa-2026-08-26-v1';
    public const DEFAULT_MANIFEST_SHA256 =
        'e6ade447d3fbde4c7b8854a843d1d4caa3bd031dbd309e8ef028cfa84879d780';

    public const JANUARY_2027_OVERLAY_KEY =
        'jmhz-external-codebooks-cisob-145-2026_czemalfa-2027-01-01-v1';
    public const JANUARY_2027_MANIFEST_SHA256 =
        'b05f98079feb2b6594243b48c10099ca2adb8f1b8a978ac2d26fa074c1a9c40e';
    public const FEBRUARY_2027_OVERLAY_KEY =
        'jmhz-external-codebooks-cisob-145-2026_czemalfa-2027-02-01-v1';
    public const FEBRUARY_2027_MANIFEST_SHA256 =
        'b20c57f162d58ab63ad3247aaf241bd1b1e1fc2681ba08a2050fcf7144c443f3';

    /** @var array<string,array{manifest_sha256:string,directory:string,source_directory?:string,snapshot_date:string,effective_from:string,effective_to:?string,verified_through:string,selectable:bool}> */
    private const PACKAGES = [
        self::HISTORICAL_OVERLAY_KEY => [
            'manifest_sha256' => self::HISTORICAL_MANIFEST_SHA256,
            'directory' => 'external-codebooks-2026-08-13',
            'snapshot_date' => '2026-08-13',
            'effective_from' => '2026-01-01',
            'effective_to' => null,
            'verified_through' => '2026-08-13',
            'selectable' => false,
        ],
        self::AUGUST_2026_OVERLAY_KEY => [
            'manifest_sha256' => self::AUGUST_2026_MANIFEST_SHA256,
            'directory' => 'external-codebooks-2026-08-31',
            'snapshot_date' => '2026-08-13',
            'effective_from' => '2026-01-01',
            'effective_to' => '2026-08-31',
            'verified_through' => '2026-08-31',
            'selectable' => true,
        ],
        self::DEFAULT_OVERLAY_KEY => [
            'manifest_sha256' => self::DEFAULT_MANIFEST_SHA256,
            'directory' => 'external-codebooks-2026-09-01',
            'snapshot_date' => '2026-08-26',
            'effective_from' => '2026-09-01',
            'effective_to' => '2026-12-31',
            'verified_through' => '2026-12-31',
            'selectable' => true,
        ],
        self::JANUARY_2027_OVERLAY_KEY => [
            'manifest_sha256' => self::JANUARY_2027_MANIFEST_SHA256,
            'directory' => 'external-codebooks-2027-01-01',
            'source_directory' => 'external-codebooks-2026-09-01',
            'snapshot_date' => '2027-01-01',
            'effective_from' => '2027-01-01',
            'effective_to' => '2027-01-31',
            'verified_through' => '2027-01-31',
            'selectable' => true,
        ],
        self::FEBRUARY_2027_OVERLAY_KEY => [
            'manifest_sha256' => self::FEBRUARY_2027_MANIFEST_SHA256,
            'directory' => 'external-codebooks-2027-02-01',
            'source_directory' => 'external-codebooks-2026-09-01',
            'snapshot_date' => '2027-02-01',
            'effective_from' => '2027-02-01',
            'effective_to' => '2027-08-31',
            'verified_through' => '2027-08-31',
            'selectable' => true,
        ],
    ];

    /** @var array<string,array{manifest:array{manifest_sha256:string,payload:array<string,mixed>},entries:array<string,array<string,array<string,mixed>>>}> */
    private array $loaded = [];

    public function __construct(
        private readonly JmhzSpecPackageCatalog $specPackages,
        private readonly ?string $resourceRoot = null,
    ) {}

    /** @return array{manifest_sha256:string,payload:array<string,mixed>} */
    public function manifest(): array
    {
        return $this->package(self::DEFAULT_OVERLAY_KEY)['manifest'];
    }

    /** @return array{manifest_sha256:string,payload:array<string,mixed>} */
    public function manifestForIdentity(string $overlayKey, string $manifestSha256): array
    {
        return $this->package($overlayKey, $manifestSha256)['manifest'];
    }

    public function hasLoadableIdentity(string $overlayKey, string $manifestSha256): bool
    {
        try {
            $this->manifestForIdentity($overlayKey, $manifestSha256);
            return true;
        } catch (JmhzCodebookUnavailableException|\UnexpectedValueException|\JsonException) {
            return false;
        }
    }

    /**
     * Obec podle kódu, bez porovnání s uloženým názvem.
     *
     * Název obce se u pracovního vztahu NEUKLÁDÁ — evidence drží jen kód
     * (`jmhz_workplace_municipality_code`, migrace 1345) a název je vlastnost
     * připnutého číselníku. {@see requireMunicipality()} je proto na něco
     * jiného: ověřuje, že název, který někdo zadal nebo odeslal, sedí s tím
     * v číselníku. Kdo název jen POTŘEBUJE ZOBRAZIT, se nemá co ptát na shodu.
     *
     * @return array<string,mixed>|null `null` = kód v číselníku k datu není
     */
    public function findMunicipality(string $code, string $validOn): ?array
    {
        try {
            $package = $this->packageForDate($validOn);
            $this->assertCovered($package['manifest'], 'obce', $validOn);
            $entry = $this->codebookEntries($package, 'obce')[$code] ?? null;
        } catch (JmhzCodebookUnavailableException|JmhzCodebookValueException|\UnexpectedValueException|\JsonException) {
            return null;
        }

        return $entry !== null && $this->entryCovers($entry, $validOn) ? $entry : null;
    }

    /**
     * Obec podle kódu s plnou chybou (nepokryté období, neznámý kód). Název
     * se neporovnává — na to je {@see requireMunicipality()}.
     *
     * @return array<string,mixed>
     */
    public function requireMunicipalityCode(string $code, string $validOn): array
    {
        $package = $this->packageForDate($validOn);
        $this->assertCovered($package['manifest'], 'obce', $validOn);
        $entry = $this->codebookEntries($package, 'obce')[$code] ?? null;
        if ($entry === null || !$this->entryCovers($entry, $validOn)) {
            throw new JmhzCodebookValueException("Kód obce {$code} není v předepsaném číselníku CISOB platný.");
        }

        return $entry;
    }

    /** @return array<string,mixed> */
    public function requireMunicipality(string $code, string $name, string $validOn): array
    {
        $entry = $this->requireMunicipalityCode($code, $validOn);
        if (!self::municipalityNameMatches($code, $entry['label'], $name)) {
            throw new JmhzCodebookValueException(
                "Název obce neodpovídá předepsanému číselníku CISOB pro kód {$code}.",
            );
        }

        return $entry;
    }

    private static function municipalityNameMatches(string $code, string $official, string $name): bool
    {
        return $name === $official
            || ($code === '554782' && $official === 'Hlavní město Praha' && $name === 'Praha');
    }

    /** @return array<string,mixed> */
    public function requireCountry(string $code, string $validOn): array
    {
        $package = $this->packageForDate($validOn);
        $this->assertCovered($package['manifest'], 'stat', $validOn);
        $entry = $this->codebookEntries($package, 'stat')[$code] ?? null;
        if ($entry === null || !$this->entryCovers($entry, $validOn)) {
            throw new JmhzCodebookValueException("Kód státu {$code} není v předepsaném číselníku CZEMALFA platný.");
        }

        return $entry;
    }

    /** @return array<string,mixed> */
    public function requireKnownMunicipality(string $code, string $name, string $termEffectiveOn): array
    {
        return $this->requireMunicipality($code, $name, $termEffectiveOn);
    }

    /** @return array<string,mixed> */
    public function requireKnownCountry(string $code, string $termEffectiveOn): array
    {
        return $this->requireCountry($code, $termEffectiveOn);
    }

    /** @return list<array{code:string,label:string}> */
    public function countries(string $validOn): array
    {
        $package = $this->packageForDate($validOn);
        $this->assertCovered($package['manifest'], 'stat', $validOn);
        $result = [];
        foreach ($this->codebookEntries($package, 'stat') as $entry) {
            if ($this->entryCovers($entry, $validOn)) {
                $result[] = ['code' => $entry['item_code'], 'label' => $entry['label']];
            }
        }
        usort(
            $result,
            static fn (array $left, array $right): int => strnatcasecmp($left['label'], $right['label'])
                ?: strcmp($left['code'], $right['code']),
        );

        return $result;
    }

    /** @return list<array{code:string,label:string}> */
    public function searchMunicipalities(string $query, string $validOn, int $limit): array
    {
        $package = $this->packageForDate($validOn);
        $this->assertCovered($package['manifest'], 'obce', $validOn);
        if ($limit < 1 || $limit > 50) {
            throw new \InvalidArgumentException('Limit vyhledávání obcí musí být od 1 do 50.');
        }
        /*
         * Hledá se bez diakritiky a nejlepší shody jdou dopředu. Dřív se
         * řadilo jen abecedně a bralo prvních dvacet, takže „Praha" skončila
         * za desítkami obcí s „praha" uprostřed názvu a „Plzen" bez háčku
         * nenašla nic. Pořadí: shoda celého názvu, začátek názvu, začátek
         * slova, kdekoli; kód obce se hledá doslova.
         */
        $needle = CzIscoCodebook::fold($query);
        if (mb_strlen($needle, 'UTF-8') < 2) {
            throw new \InvalidArgumentException('Pro vyhledání obce zadejte alespoň dva znaky.');
        }
        $result = [];
        foreach ($this->codebookEntries($package, 'obce') as $entry) {
            if (!$this->entryCovers($entry, $validOn)) {
                continue;
            }
            $label = CzIscoCodebook::fold($entry['label']);
            $rank = match (true) {
                $label === $needle || $entry['item_code'] === $needle => 0,
                str_starts_with($label, $needle) => 1,
                preg_match('/(^|[\s\-])' . preg_quote($needle, '/') . '/u', $label) === 1 => 2,
                str_contains($label, $needle) || str_contains($entry['item_code'], $needle) => 3,
                default => null,
            };
            if ($rank === null) {
                continue;
            }
            $result[] = ['code' => $entry['item_code'], 'label' => $entry['label'], 'rank' => $rank];
        }
        usort(
            $result,
            static fn (array $left, array $right): int => $left['rank'] <=> $right['rank']
                ?: strnatcasecmp($left['label'], $right['label'])
                ?: strcmp($left['code'], $right['code']),
        );

        return array_map(
            static fn (array $item): array => ['code' => $item['code'], 'label' => $item['label']],
            array_slice($result, 0, $limit),
        );
    }

    /** @return list<array{code:string,label:string}> */
    public function searchKnownMunicipalities(string $query, int $limit): array
    {
        return $this->searchMunicipalities(
            $query,
            self::PACKAGES[self::DEFAULT_OVERLAY_KEY]['effective_from'],
            $limit,
        );
    }

    /** @return array{overlay_key:string,manifest_sha256:string,snapshot_date:string,effective_from:string,effective_to:?string,verified_through:string,base_spec_manifest_sha256:string} */
    public function provenance(): array
    {
        return $this->provenanceFromManifest($this->manifest());
    }

    /** @return array{overlay_key:string,manifest_sha256:string,snapshot_date:string,effective_from:string,effective_to:?string,verified_through:string,base_spec_manifest_sha256:string} */
    public function provenanceForDate(string $validOn): array
    {
        return $this->provenanceFromManifest($this->packageForDate($validOn)['manifest']);
    }

    /**
     * Ověření pracoviště (obec 10229, stát 10230 a název obce) proti číselníku
     * účinnému pro CELÉ vykazované období. `null` = neověřeno.
     *
     * Jediné místo, kde se tahle otázka rozhoduje — ptá se na ni mzdový běh
     * při zmrazení podmínek do revize (a podle toho příprava JMHZ hlásí
     * `jmhz_workplace_codebooks_unverified`) i hromadné doplnění pracoviště.
     * Kdyby si pravidlo každý opsal, mohl by náhled slibovat „ověřeno" tam,
     * kde příprava podání zastaví.
     *
     * Uložená provenience u podmínek je doklad navíc: když je, musí patřit
     * registrovanému balíčku (a být úplná — půl provenience není provenience);
     * zastaralý otisk téhož balíčku po připnutí nové verze specifikace ověření
     * pro období neruší. Když není,
     * rozhoduje jen platnost obce a státu v číselníku pro začátek i konec
     * období; vztah starší než číselníky ČSSZ ji mít nemůže.
     *
     * @return array{overlay_key:string,manifest_sha256:string,snapshot_date:string,effective_from:string,effective_to:?string,verified_through:string,base_spec_manifest_sha256:string}|null
     */
    public function workplaceProvenanceForPeriod(
        ?string $municipalityCode,
        ?string $municipalityName,
        ?string $countryCode,
        ?string $overlayKey,
        ?string $manifestSha256,
        string $periodStart,
        string $periodEnd,
    ): ?array {
        if ($municipalityCode === null || $countryCode === null || $municipalityName === null) {
            return null;
        }
        if (($overlayKey === null) !== ($manifestSha256 === null)) {
            return null;
        }
        // Otisk balíčku se mění s každým připnutím nové verze specifikace
        // (řetěz otisků manifestů), obsah číselníku ne. Provenience, kterou
        // zapsal starší otisk TÉHOŽ registrovaného balíčku, proto není podvrh,
        // jen zastaralý otisk — a ověření pro období níž proběhne stejně
        // proti číselníku, který období pokrývá. Jinak by každé přepnutí verze
        // specifikace zablokovalo měsíční hlášení všem převzatým vztahům.
        if ($overlayKey !== null && $manifestSha256 !== null
            && !isset(self::PACKAGES[$overlayKey])
            && !$this->hasLoadableIdentity($overlayKey, $manifestSha256)
        ) {
            return null;
        }
        try {
            $startProvenance = $this->provenanceForDate($periodStart);
            $endProvenance = $this->provenanceForDate($periodEnd);
            if ($startProvenance['overlay_key'] !== $endProvenance['overlay_key']
                || $startProvenance['manifest_sha256'] !== $endProvenance['manifest_sha256']
            ) {
                return null;
            }
            $this->requireMunicipality($municipalityCode, $municipalityName, $periodStart);
            $this->requireCountry($countryCode, $periodStart);
            $this->requireMunicipality($municipalityCode, $municipalityName, $periodEnd);
            $this->requireCountry($countryCode, $periodEnd);

            return $endProvenance;
        } catch (JmhzCodebookUnavailableException|JmhzCodebookValueException) {
            return null;
        }
    }

    /**
     * Věta pro účetní, proč pracoviště za měsíc neprošlo CISOB: neplatný kód
     * obce, nebo místo výkonu práce jiné než úřední název. `null` = příčinu
     * neznáme konkrétně (chybí kód, číselník měsíc nepokrývá) a stačí obecné
     * vysvětlení nálezu `jmhz_workplace_codebooks_unverified`.
     */
    public function workplaceMismatchMessage(
        ?string $municipalityCode,
        ?string $workPlace,
        string $periodStart,
        ?string $countryCode = null,
    ): ?string {
        $periodEnd = (new \DateTimeImmutable($periodStart))->modify('last day of this month')->format('Y-m-d');
        if ($municipalityCode === null || $municipalityCode === ''
            || !$this->coversDate($periodStart) || !$this->coversDate($periodEnd)
        ) {
            return null;
        }
        $official = $this->findMunicipality($municipalityCode, $periodStart)['label'] ?? null;
        if (!is_string($official)) {
            return sprintf(
                'Kód obce pracoviště %s není v číselníku CISOB platný pro vykazovaný měsíc. '
                    . 'Na kartě pracovního vztahu vyberte obec našeptávačem znovu, uložte a obnovte podklady mzdového běhu.',
                $municipalityCode,
            );
        }
        if ($workPlace !== null && !self::municipalityNameMatches($municipalityCode, $official, $workPlace)) {
            return sprintf(
                'Místo výkonu práce „%s" neodpovídá úřednímu názvu obce „%s" (kód %s) v číselníku CISOB. '
                    . 'Na kartě pracovního vztahu ho opravte na „%s", uložte a obnovte podklady mzdového běhu.',
                $workPlace,
                $official,
                $municipalityCode,
                $official,
            );
        }
        /*
         * Obec, název i stát dnes za celý měsíc platí, a přesto snímek běhu
         * nese „neověřeno": běh se spočítal dřív, než aplikace číselník pro
         * období měla (typicky leden po vyhlášení číselníku na nový rok).
         * Oprava na kartě nic nezmění, potřeba je nový snímek běhu.
         */
        if ($countryCode !== null
            && $this->workplaceProvenanceForPeriod(
                $municipalityCode,
                $workPlace ?? $official,
                $countryCode,
                null,
                null,
                $periodStart,
                $periodEnd,
            ) !== null
        ) {
            return 'Obec i stát pracoviště v číselníku za celý měsíc platí, ale mzdový běh se spočítal dřív, '
                . 'než aplikace číselník pro toto období měla. Údaje pracoviště neměňte: otevřete Mzdy → Mzdové '
                . 'běhy, u běhu za tento měsíc zvolte „Vyžádat opravu" a „Otevřít opravu", spočítejte a schvalte ho znovu (částky '
                . 'se nezmění) a hlášení připravte znovu.';
        }

        return null;
    }

    /** @param array{manifest_sha256:string,payload:array<string,mixed>} $manifest */
    public static function validateManifest(array $manifest, bool $requirePinnedHash = false): void
    {
        $payload = $manifest['payload'] ?? null;
        $declaredHash = $manifest['manifest_sha256'] ?? null;
        if (!is_array($payload) || !is_string($declaredHash)) {
            throw new \UnexpectedValueException('Soupis externích číselníků JMHZ nemá očekávanou strukturu.');
        }
        $overlayKey = $payload['overlay_key'] ?? null;
        $descriptor = is_string($overlayKey) ? (self::PACKAGES[$overlayKey] ?? null) : null;
        $actualHash = hash('sha256', CanonicalJson::encode($payload));
        if (!hash_equals($declaredHash, $actualHash)
            || ($requirePinnedHash && ($descriptor === null
                || !hash_equals($descriptor['manifest_sha256'], $actualHash)))
        ) {
            throw new \UnexpectedValueException('Soupis externích číselníků JMHZ nemá předepsaný SHA-256.');
        }
        if ($descriptor === null
            || ($payload['schema_version'] ?? null) !== 'jmhz-external-codebook-overlay.v1'
            || ($payload['snapshot_date'] ?? null) !== $descriptor['snapshot_date']
            || ($payload['parser_version'] ?? null) !== 1
            || ($payload['usage_policy'] ?? null) !== 'authoritative_validation_only'
        ) {
            throw new \UnexpectedValueException('Soupis externích číselníků JMHZ má neznámou identitu.');
        }
        $base = $payload['base_spec'] ?? null;
        $version = JmhzSpecVersion::forPeriodStart($descriptor['effective_from']);
        $spec = (new JmhzSpecPackageCatalog())->requirePin($version);
        if (!is_array($base)
            || ($base['package_key'] ?? null) !== $spec['package_key']
            || ($base['manifest_sha256'] ?? null) !== $spec['manifest_sha256']
        ) {
            throw new \UnexpectedValueException('Soupis externích číselníků JMHZ má neplatný základ.');
        }
        $codebooks = self::list($payload['codebooks'] ?? null, 'codebooks');
        $actualCounts = ['codebooks' => count($codebooks), 'municipalities' => 0, 'countries' => 0, 'entries' => 0];
        $keys = [];
        foreach ($codebooks as $codebook) {
            $key = self::string($codebook, 'codebook_key');
            if (!in_array($key, ['obce', 'stat'], true) || isset($keys[$key])) {
                throw new \UnexpectedValueException("Overlay obsahuje neplatný nebo duplicitní číselník {$key}.");
            }
            $keys[$key] = true;
            if (($codebook['effective_from'] ?? null) !== $descriptor['effective_from']
                || ($codebook['effective_to'] ?? null) !== $descriptor['effective_to']
                || ($codebook['verified_through'] ?? null) !== $descriptor['verified_through']
            ) {
                throw new \UnexpectedValueException("Číselník {$key} má neplatné období ověření.");
            }
            $entries = self::list($codebook['entries'] ?? null, "codebooks.{$key}.entries");
            if (($codebook['entry_count'] ?? null) !== count($entries)
                || !hash_equals(
                    self::string($codebook, 'content_hash'),
                    hash('sha256', CanonicalJson::encode(['entries' => $entries])),
                )
            ) {
                throw new \UnexpectedValueException("Číselník {$key} má neplatný počet nebo hash položek.");
            }
            $codes = [];
            foreach ($entries as $ordinal => $entry) {
                $code = self::string($entry, 'item_code');
                $pattern = $key === 'obce' ? '/\A[0-9]{6}\z/D' : '/\A[A-Z]{2}\z/D';
                if (preg_match($pattern, $code) !== 1 || isset($codes[$code])
                    || ($entry['ordinal'] ?? null) !== $ordinal + 1
                    || self::string($entry, 'label') !== trim(self::string($entry, 'label'))
                    || !self::date($entry['valid_from'] ?? null)
                    || (($entry['valid_to'] ?? null) !== null && !self::date($entry['valid_to']))
                    || (($entry['valid_to'] ?? null) !== null && $entry['valid_to'] < $entry['valid_from'])
                ) {
                    throw new \UnexpectedValueException("Číselník {$key} má neplatnou položku {$code}.");
                }
                $codes[$code] = true;
                $rowHash = self::string($entry, 'row_hash');
                $withoutHash = $entry;
                unset($withoutHash['row_hash']);
                if (!hash_equals($rowHash, hash('sha256', CanonicalJson::encode($withoutHash)))) {
                    throw new \UnexpectedValueException("Položka {$key}/{$code} má neplatný hash.");
                }
            }
            $countKey = $key === 'obce' ? 'municipalities' : 'countries';
            $actualCounts[$countKey] = count($entries);
            $actualCounts['entries'] += count($entries);
        }
        if (array_keys($keys) !== ['obce', 'stat']
            || CanonicalJson::encode($payload['counts'] ?? null) !== CanonicalJson::encode($actualCounts)
        ) {
            throw new \UnexpectedValueException('Overlay externích číselníků JMHZ nemá úplný obsah.');
        }
    }

    /** @return array{manifest:array{manifest_sha256:string,payload:array<string,mixed>},entries:array<string,array<string,array<string,mixed>>>} */
    private function package(string $overlayKey, ?string $manifestSha256 = null): array
    {
        $descriptor = self::PACKAGES[$overlayKey] ?? null;
        if ($descriptor === null
            || ($manifestSha256 !== null && !hash_equals($descriptor['manifest_sha256'], $manifestSha256))
        ) {
            throw new JmhzCodebookUnavailableException('Požadovaný balíček externích číselníků JMHZ není registrovaný.');
        }
        if (isset($this->loaded[$overlayKey])) {
            return $this->loaded[$overlayKey];
        }
        $root = $this->resourceRoot ?? dirname(__DIR__, 5) . '/resources/payroll/jmhz';
        $directory = $root . DIRECTORY_SEPARATOR . $descriptor['directory'];
        $manifestPath = $directory . DIRECTORY_SEPARATOR . 'manifest.json';
        $json = is_file($manifestPath) ? file_get_contents($manifestPath) : false;
        if ($json === false) {
            throw new JmhzCodebookUnavailableException('Soupis externích číselníků JMHZ nelze načíst.');
        }
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || !is_string($decoded['manifest_sha256'] ?? null)
            || !is_array($decoded['payload'] ?? null)
        ) {
            throw new \UnexpectedValueException('Soupis externích číselníků JMHZ nemá očekávanou strukturu.');
        }
        self::validateManifest($decoded, true);
        if (!hash_equals($descriptor['manifest_sha256'], $decoded['manifest_sha256'])) {
            throw new \UnexpectedValueException('Soupis externích číselníků JMHZ neodpovídá registru.');
        }
        $base = $decoded['payload']['base_spec'];
        $spec = $this->specPackages->load($base['package_key'], $base['manifest_sha256']);
        if (!hash_equals($base['manifest_sha256'], $spec['manifest_sha256'])) {
            throw new \UnexpectedValueException('Overlay externích číselníků neodpovídá základní specifikaci JMHZ.');
        }
        $sources = $root . DIRECTORY_SEPARATOR . ($descriptor['source_directory'] ?? $descriptor['directory']);
        $this->verifySources($sources, $decoded['payload']);
        $entries = [];
        foreach ($decoded['payload']['codebooks'] as $codebook) {
            $key = $codebook['codebook_key'];
            foreach ($codebook['entries'] as $entry) {
                $entries[$key][$entry['item_code']] = $entry;
            }
        }
        return $this->loaded[$overlayKey] = ['manifest' => $decoded, 'entries' => $entries];
    }

    /**
     * Má aplikace pro CELÝ měsíc připnutý číselník obcí a států vůbec?
     *
     * Rozlišuje dvě příčiny neověřeného pracoviště, které účetní řeší úplně
     * jinak: „kód obce či státu u vztahu chybí nebo v číselníku neplatí"
     * (opraví ho na kartě vztahu, hromadné doplnění pomůže) a „číselník pro
     * období ještě nevyšel" (pro období od 01/2027 do vyhlášení vyhlášky
     * podle zákona o rozpočtovém určení daní a aktualizace aplikace se nedá
     * udělat nic). Rozhoduje jen o připnutých balících, nečte soubory, takže
     * se na ni smí ptát i místo, které katalog jako závislost nemá.
     */
    public static function publishedForPeriod(string $periodStart, string $periodEnd): bool
    {
        if (!self::date($periodStart) || !self::date($periodEnd) || $periodEnd < $periodStart) {
            return false;
        }
        foreach ([$periodStart, $periodEnd] as $validOn) {
            $covered = false;
            foreach (self::PACKAGES as $descriptor) {
                if ($descriptor['selectable']
                    && $validOn >= $descriptor['effective_from']
                    && ($descriptor['effective_to'] === null || $validOn <= $descriptor['effective_to'])
                    && $validOn <= $descriptor['verified_through']
                ) {
                    $covered = true;
                    break;
                }
            }
            if (!$covered) {
                return false;
            }
        }

        return true;
    }

    /**
     * Věta pro účetní, když se pracoviště má ověřit za měsíc, pro který
     * číselník v aplikaci ještě není ({@see publishedForPeriod()}).
     */
    public static function unpublishedPeriodMessage(string $periodStart): string
    {
        return sprintf(
            'Číselník obcí a států pro období %s není v aplikaci dostupný, pracoviště proto za tento měsíc '
                . 'nejde ověřit ani hromadně doplnit (týká se i správně vyplněné obce). Údaje pracoviště '
                . 'neměňte. Po aktualizaci číselníku spusťte ověření znovu.',
            substr($periodStart, 5, 2) . '/' . substr($periodStart, 0, 4),
        );
    }

    /** Poslední den, do kterého připnuté číselníky obcí a států sahají. */
    public static function publishedThrough(): string
    {
        $through = '0000-00-00';
        foreach (self::PACKAGES as $descriptor) {
            if ($descriptor['selectable'] && $descriptor['verified_through'] > $through) {
                $through = $descriptor['verified_through'];
            }
        }

        return $through;
    }

    /**
     * Sahá připnutá sada číselníků na tohle datum?
     *
     * Není to totéž co „je hodnota platná". JMHZ začalo platit až 2026 a
     * číselníky k němu nemají dřívější stav — pro rok 2025 tedy není co
     * ověřovat, ne že by ověření selhalo. Kdo se ptá na období mimo pokrytí,
     * má kontrolu přeskočit, ne uživatele zastavit: dokud se z těch dat
     * nesestavuje podání, nemá nedostupnost číselníku žádný následek.
     */
    public function coversDate(string $validOn): bool
    {
        try {
            $this->packageForDate($validOn);
            return true;
        } catch (JmhzCodebookUnavailableException|\InvalidArgumentException) {
            return false;
        }
    }

    /** @return array{manifest:array{manifest_sha256:string,payload:array<string,mixed>},entries:array<string,array<string,array<string,mixed>>>} */
    private function packageForDate(string $validOn): array
    {
        if (!self::date($validOn)) {
            throw new \InvalidArgumentException('Datum platnosti externího číselníku JMHZ není platné.');
        }
        foreach (self::PACKAGES as $overlayKey => $descriptor) {
            if ($descriptor['selectable']
                && $validOn >= $descriptor['effective_from']
                && ($descriptor['effective_to'] === null || $validOn <= $descriptor['effective_to'])
                && $validOn <= $descriptor['verified_through']
            ) {
                return $this->package($overlayKey);
            }
        }
        throw new JmhzCodebookUnavailableException(
            "Externí číselníky JMHZ nejsou pro datum {$validOn} právně pokryté.",
        );
    }

    /** @param array<string,mixed> $payload */
    private function verifySources(string $directory, array $payload): void
    {
        foreach (self::list($payload['sources'] ?? null, 'sources') as $source) {
            $filename = self::string($source, 'filename');
            if (basename($filename) !== $filename) {
                throw new \UnexpectedValueException('Zdroj overlay externích číselníků má neplatnou cestu.');
            }
            $path = $directory . DIRECTORY_SEPARATOR . $filename;
            $hash = hash_file('sha256', $path);
            if (!is_string($hash) || !hash_equals(self::string($source, 'sha256'), $hash)
                || ($source['byte_length'] ?? null) !== filesize($path)
            ) {
                throw new \UnexpectedValueException("Zdroj externího číselníku {$filename} neodpovídá soupisu.");
            }
        }
    }

    /** @param array{manifest_sha256:string,payload:array<string,mixed>} $manifest */
    private function assertCovered(array $manifest, string $codebookKey, string $validOn): void
    {
        foreach ($manifest['payload']['codebooks'] as $codebook) {
            if ($codebook['codebook_key'] === $codebookKey) {
                if ($validOn < $codebook['effective_from']
                    || ($codebook['effective_to'] !== null && $validOn > $codebook['effective_to'])
                    || $validOn > $codebook['verified_through']
                ) {
                    throw new JmhzCodebookUnavailableException(
                        "Číselník JMHZ {$codebookKey} není pro datum {$validOn} ověřený.",
                    );
                }
                return;
            }
        }
        throw new JmhzCodebookUnavailableException("Číselník JMHZ {$codebookKey} není v overlay dostupný.");
    }

    /**
     * @param array{manifest:array{manifest_sha256:string,payload:array<string,mixed>},entries:array<string,array<string,array<string,mixed>>>} $package
     * @return array<string,array<string,mixed>>
     */
    private function codebookEntries(array $package, string $codebookKey): array
    {
        $entries = $package['entries'][$codebookKey] ?? null;
        if (!is_array($entries)) {
            throw new JmhzCodebookUnavailableException(
                "Číselník JMHZ {$codebookKey} není v overlay dostupný.",
            );
        }
        return $entries;
    }

    /** @param array<string,mixed> $entry */
    private function entryCovers(array $entry, string $validOn): bool
    {
        return $entry['valid_from'] <= $validOn
            && ($entry['valid_to'] === null || $entry['valid_to'] >= $validOn);
    }

    /**
     * @param array{manifest_sha256:string,payload:array<string,mixed>} $manifest
     * @return array{overlay_key:string,manifest_sha256:string,snapshot_date:string,effective_from:string,effective_to:?string,verified_through:string,base_spec_manifest_sha256:string}
     */
    private function provenanceFromManifest(array $manifest): array
    {
        $payload = $manifest['payload'];
        $municipalities = $payload['codebooks'][0];

        return [
            'overlay_key' => $payload['overlay_key'],
            'manifest_sha256' => $manifest['manifest_sha256'],
            'snapshot_date' => $payload['snapshot_date'],
            'effective_from' => $municipalities['effective_from'],
            'effective_to' => $municipalities['effective_to'],
            'verified_through' => $municipalities['verified_through'],
            'base_spec_manifest_sha256' => $payload['base_spec']['manifest_sha256'],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function list(mixed $value, string $field): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new \UnexpectedValueException("Pole {$field} overlay externích číselníků není seznam.");
        }
        foreach ($value as $row) {
            if (!is_array($row)) {
                throw new \UnexpectedValueException("Pole {$field} obsahuje neplatný řádek.");
            }
        }

        return $value;
    }

    /** @param array<string,mixed> $row */
    private static function string(array $row, string $field): string
    {
        $value = $row[$field] ?? null;
        if (!is_string($value) || $value === '') {
            throw new \UnexpectedValueException("Pole {$field} overlay externích číselníků není text.");
        }

        return $value;
    }

    private static function date(mixed $value): bool
    {
        if (!is_string($value) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D', $value) !== 1) {
            return false;
        }
        [$year, $month, $day] = array_map('intval', explode('-', $value));

        return checkdate($month, $day, $year);
    }
}
