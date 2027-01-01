<?php

declare(strict_types=1);

namespace MyInvoice\Infrastructure\Config;

/**
 * Konfigurace aplikace — načítá `cfg.php` z rootu repa,
 * volitelně mergne `cfg.local.php` přes `array_replace_recursive`,
 * a nakonec aplikuje environment overrides (12-factor).
 *
 * Přístup přes dot notation: $cfg->get('db.host'), $cfg->get('smtp.from_email').
 *
 * Environment overrides: pokud je nastavena ENV proměnná z mapy v
 * `envOverrideMap()`, přepíše hodnotu z cfg.php. To umožňuje běh v rootless
 * kontejnerových PaaS (Railway, Heroku, Fly.io) bez bind-mount cfg.php.
 *
 * V kontejnerovém deploymentu stačí dodat soubor cfg.php se základní
 * strukturou (může být celý prázdný `<?php return [];`) a všechny citlivé
 * údaje předat přes ENV. Lokální dev / VPS nasazení funguje beze změny
 * (cfg.php má přednost před chybějícími ENV).
 *
 * `MYINVOICE_DATA_DIR` (volitelná ENV): pokud je nastavená, **všechny**
 * stateful adresáře (log/, storage/{invoices,uploads,backup,sessions,cache},
 * private/dkim/) se přesunou pod tuto cestu. Cílem je mít v Dockeru jediný
 * persistentní volume (např. /data) a zbytek kontejneru jako read-only —
 * eliminuje potřebu symlinkovat /storage, /private, /log, cfg.php zvlášť.
 * Navíc se z `${MYINVOICE_DATA_DIR}/cfg.local.php` (pokud existuje) načte
 * per-instance override, takže uživatelská konfigurace přežije image update.
 */
final class Config
{
    private const UNRESOLVED_ENV_REFERENCE_PATTERN = '/^\$\{[A-Za-z_][A-Za-z0-9_]*\}$/';

    private array $data;
    private ?string $dataDir;

    public function __construct(array $data, ?string $dataDir = null)
    {
        $this->data    = $data;
        $this->dataDir = $dataDir;
    }

    public static function load(string $rootDir): self
    {
        $basePath  = $rootDir . DIRECTORY_SEPARATOR . 'cfg.php';
        $localPath = $rootDir . DIRECTORY_SEPARATOR . 'cfg.local.php';

        if (!is_file($basePath)) {
            throw new \RuntimeException("cfg.php nenalezen v {$rootDir}");
        }

        $base  = require $basePath;
        $local = is_file($localPath) ? require $localPath : [];

        if (!is_array($base) || !is_array($local)) {
            throw new \RuntimeException('cfg.php (a cfg.local.php) musí vracet pole');
        }

        // Baseline defaults pro non-secret veřejné konstanty (ARES/VIES URLs,
        // timeouty, cache TTL, ...). Cíl: image-baked stub `<?php return [];`
        // musí dát funkční ARES/VIES lookup bez nutnosti bind-mountu cfg.docker.php
        // ani ENV overrides. Reportováno v issue #30 — uživatel nasadil přes
        // GHCR image bez cfg mountu a ARES vracela cURL error 3 "no host"
        // protože $config->get('ares.api') byl prázdný string.
        // Pořadí: defaults → cfg.php → cfg.local.php → DATA_DIR cfg.local → ENV.
        $merged = array_replace_recursive(self::baselineDefaults(), $base, $local);

        // Volitelně merge cfg.local.php z DATA_DIR (pokud je set), aby uživatel
        // mohl držet kompletní per-instance override mimo image.
        $dataDir = self::resolveDataDir();
        if ($dataDir !== null) {
            $dataLocalPath = $dataDir . DIRECTORY_SEPARATOR . 'cfg.local.php';
            if (is_file($dataLocalPath)) {
                $dataLocal = require $dataLocalPath;
                if (!is_array($dataLocal)) {
                    throw new \RuntimeException('cfg.local.php v MYINVOICE_DATA_DIR musí vracet pole');
                }
                $merged = array_replace_recursive($merged, $dataLocal);
            }
        }

        $merged = self::applyEnvOverrides($merged);

        // DATA_DIR má přednost před per-key path konfigurací — sjednocení všech
        // stateful adresářů (log/, storage/, private/) pod jediný volume.
        if ($dataDir !== null) {
            $merged = self::applyDataDirOverrides($merged, $dataDir);
        }

        // Poslední krok: relativní cesty v cfg ukotvi k rootu aplikace.
        // Pod cron/Task Scheduler je CWD procesu jinde (System32, $HOME, …),
        // takže např. 'output_dir' => 'storage/backup' by vyrobilo adresář
        // mimo aplikaci. Po applyDataDirOverrides je to pro přepsané klíče
        // no-op (data-dir cesty jsou absolutní).
        $merged = self::anchorRelativePaths($merged, $rootDir);

        // Časová zóna se nastavuje TADY, ne až v Bootstrap::buildContainer().
        //
        // Důvod: zónu potřebuje mít proces nastavenou dřív, než vznikne první
        // spojení do databáze — Connection::pdo() z ní odvozuje `SET time_zone`
        // celé session. Skripty v api/bin/, které si PDO staví ručně a kontejner
        // nepotřebují (cron-backup, cron-cleanup, cron-license-renew, …), se do
        // buildContainer() nikdy nedostanou, takže jim session zůstávala v tom,
        // co má php.ini. Na hostingu bez `date.timezone` je to UTC — a v jedné
        // instalaci pak vedle sebe žily DATETIME hodnoty ve dvou zónách.
        // Config::load() je jediné místo, kterým projde úplně každý vstupní bod.
        $timezone = self::dig($merged, 'app.timezone');
        date_default_timezone_set(is_string($timezone) && $timezone !== '' ? $timezone : 'Europe/Prague');

        return new self($merged, $dataDir);
    }

    /**
     * Čtení dot-notation cesty z holého pole — použitelné ještě před vznikem
     * instance (viz nastavení zóny v {@see self::load()}).
     */
    private static function dig(array $data, string $path): mixed
    {
        $value = $data;

        foreach (explode('.', $path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return null;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    public function get(string $path, mixed $default = null): mixed
    {
        $segments = explode('.', $path);
        $value    = $this->data;

        foreach ($segments as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    public function all(): array
    {
        return $this->data;
    }

    /** Je některý klíč sekce skutečně přepsán prostředím, podle stejných pravidel jako load()? */
    public static function hasEnvironmentOverride(string $section): bool
    {
        foreach (self::envOverrideMap() as $name => [$path]) {
            if (($path === $section || str_starts_with($path, $section . '.')) && self::hasEnvValue($name)) return true;
        }
        return false;
    }

    private static function hasEnvValue(string $name): bool
    {
        $raw = getenv($name);
        return $raw !== false && $raw !== '' && !self::isUnresolvedEnvReference($raw);
    }

    /**
     * Vrací absolutní cestu z `MYINVOICE_DATA_DIR`, pokud je ENV nastavená.
     * Když je nastavená, všechny stateful adresáře žijí pod touto cestou.
     */
    public function dataDir(): ?string
    {
        return $this->dataDir;
    }

    /**
     * Načte hodnotu MYINVOICE_DATA_DIR z prostředí. Vrací normalizovanou
     * absolutní cestu (bez závěrečného oddělovače) nebo null pokud není set.
     *
     * Public static, aby ji mohly volat konzumenti, kteří si Config neumí
     * snadno vstříknout (např. `VersionService` má jen `Connection`).
     */
    /**
     * Kde leží stateful data instalace (`cfg.local.php`, `storage/`, `log/`).
     *
     * Primárně `MYINVOICE_DATA_DIR` — ta má VŽDY přednost, protože je to
     * vědomé nastavení provozovatele (Docker volume, sdílený hosting).
     *
     * ⚠️ Když proměnná chybí, adresář se DOHLEDÁ. Není to kosmetika:
     * proměnnou má nastavenou webserver a systémový cron, ale NE přihlášení
     * přes SSH. Cokoliv spuštěného z příkazové řádky proto konfiguraci
     * nenačetlo a spadlo na výchozí přihlašovací údaje k databázi — přesně
     * takhle 2026-08-24 selhaly migrace uprostřed aktualizace spravované
     * instalace (`Access denied for user 'root'`), takže kód byl nasazený
     * a schéma ne. Dopad je širší než migrace: podle téhle metody se hledá
     * i stav probíhající aktualizace, takže bez ní hlásí UI něco jiného, než
     * co se doopravdy děje.
     *
     * Dohledání je záměrně úzké — kandidát se přijme jen tehdy, když v něm
     * `cfg.local.php` SKUTEČNĚ leží. Instalace, která datový adresář nemá
     * (všechno v kořeni), tak dál dostane null a chová se beze změny.
     */
    public static function resolveDataDir(): ?string
    {
        $raw = getenv('MYINVOICE_DATA_DIR');
        if (is_string($raw) && trim($raw) !== '') {
            $path = rtrim(trim($raw), "/\\");
            if ($path !== '') {
                return $path;
            }
        }

        return self::discoverDataDir();
    }

    /**
     * Datový adresář vedle kořene aplikace, poznaný podle `cfg.local.php`.
     *
     * Spravovaná instalace má aplikaci v `<web>/` a data v `<web>/../private/myucto`
     * — hosting je drží mimo webroot, aby se konfigurace nedala stáhnout přes HTTP.
     */
    private static function discoverDataDir(?string $root = null): ?string
    {
        // Kořen se počítá z vlastní cesty, ne přes Bootstrap::rootDir():
        // Bootstrap si sám načítá Config, takže by to byla závislost tam
        // a zpátky, a Infrastructure vrstva navíc nemá sahat do kořenového
        // jmenného prostoru. Tenhle soubor je api/src/Infrastructure/Config/.
        // Parametr je JEN pro testy — v běhu se předává vždy null.
        $root ??= dirname(__DIR__, 4);
        $candidates = [
            $root . '/../private/myucto',
            $root . '/../private',
        ];

        foreach ($candidates as $candidate) {
            if (!is_file($candidate . '/cfg.local.php')) {
                continue;
            }
            $real = realpath($candidate);
            if ($real !== false) {
                return rtrim($real, "/\\");
            }
        }

        return null;
    }

    /**
     * Sjednotí všechny stateful cesty pod `${dataDir}` — pokud uživatel
     * nastaví MYINVOICE_DATA_DIR, nemusí řešit jednotlivé volume mounty
     * pro log/, storage/ a private/.
     *
     * Mapa: cfg klíč (dot notation) => relativní podcesta uvnitř data_dir.
     */
    private static function applyDataDirOverrides(array $data, string $dataDir): array
    {
        $sep = DIRECTORY_SEPARATOR;
        $map = [
            'logging.path'                => 'log' . $sep . 'app.log',
            'storage.invoices_dir'        => 'storage' . $sep . 'invoices',
            'storage.uploads_dir'         => 'storage' . $sep . 'uploads',
            'storage.backup_dir'          => 'storage' . $sep . 'backup',
            'storage.sessions_dir'        => 'storage' . $sep . 'sessions',
            'storage.cache_dir'           => 'storage' . $sep . 'cache',
            'cron.backup.output_dir'      => 'storage' . $sep . 'backup',
            // #115: archiv PDF přijatých faktur — cfg.sample.php má `__DIR__ . '/storage/...'`,
            // což v Dockeru míří do vrstvy kontejneru (NE do /data volume) → soubory
            // zmizely při každém image updatu. Musí žít pod data dir jako ostatní storage.
            'purchase_invoice.archive_storage' => 'storage' . $sep . 'purchase-invoices',
            'invoice.import_archive_storage'   => 'storage' . $sep . 'invoices-imported',
            'smtp.dkim.private_key_path'  => 'private' . $sep . 'dkim' . $sep . 'myinvoice.pem',
            'smtp.dkim.public_key_path'   => 'private' . $sep . 'dkim' . $sep . 'myinvoice.pub',
            'smtp.dkim.dns_doc_path'      => 'private' . $sep . 'dkim' . $sep . 'dns.txt',
        ];

        foreach ($map as $path => $rel) {
            $data = self::setByPath($data, $path, $dataDir . $sep . $rel);
        }

        return $data;
    }

    /**
     * Mapa ENV proměnných na cfg klíče (dot notation) + cast typ.
     * Pokud ENV není nastavena (getenv vrátí false), cfg hodnota se nemění.
     *
     * Konvence: prefix MYINVOICE_ pro app-specific. Sekundárně podporujeme
     * i běžné názvy (DATABASE_URL, REDIS_URL, PORT) z PaaS platforem.
     *
     * @return array<string,array{0:string,1:string}> ENV name => [cfg path, type]
     */
    /**
     * Baseline defaults aplikované **před** cfg.php — jen pro non-secret veřejné
     * konstanty a statické registry služeb (URLs třetích stran, timeouty,
     * TTL cache, výchozí parser class names). Vše, co je opravdu
     * tajné nebo per-instance (DB credentials, pepper, SMTP host, ...), tady
     * NESMÍ být — to musí přijít z cfg.php / ENV.
     *
     * Smysl: image-baked stub `<?php return [];` musí být plně funkční pro
     * základní use case (ARES/VIES lookup), aby ENV-only deploy fungoval bez
     * dalšího setupu. Per issue #30 (cURL error 3 "no host part" z prázdné ARES URL).
     *
     * @return array<string, mixed>
     */
    private static function baselineDefaults(): array
    {
        return [
            'invoices' => ['overdue_includes_today' => false, 'public_links' => true],
            'api' => ['allow_system_write_tokens' => true],
            // Výchozí šablony čísla dokladu (shodné s cfg.sample.php). Bez nich by ENV-only
            // instalace s prázdným cfg.php nemohla vystavit první doklad, dokud si firma
            // číslování sama nenastaví. Šablona firmy, klienta a kategorie má přednost.
            'varsymbol' => [
                'templates' => [
                    'invoice'     => '{YY}{MM}{CCC}',
                    'proforma'    => '9{YY}{MM}{CCC}',
                    'credit_note' => '7{YY}{MM}{CCC}',
                ],
            ],
            'epo_test' => false,
            'accounting_office' => false,
            'epo' => [
                // Bundle se nasazuje spolu s aplikací, takže výchozí instalace ověří pečeť
                // dodejky bez jakéhokoli setupu. Prázdná hodnota tady byla past: ostré podání
                // platný řetězec VYŽADUJE, systémový CA store (bundle pro TLS) žádnou českou
                // kvalifikovanou autoritu neobsahuje, a tak reálně podaný výkaz skončil jako
                // `uncertain`. Cesta je relativní ke kořeni aplikace; kdo má vlastní bundle,
                // přebije ji v cfg.php.
                'ca_bundle_path' => 'api/resources/epo/epo-ca-bundle.pem',
                'receipt_signer_fingerprints_sha256' => [],
                'test_receipt_signer_fingerprints_sha256' => [],
            ],
            'session' => [
                'lock_after_minutes' => 0,
            ],
            'auth' => [
                'require_mfa'         => null,
                'allowed_mfa_methods' => ['passkey', 'totp'],
                'passwordless_login'  => [
                    'enabled' => false,
                ],
                // Přihlášení přes poskytovatele identity (OpenID Connect). Registrace
                // aplikace u poskytovatele je vždy vlastní pro každou instalaci, proto
                // je všechno vypnuté a bez hodnot. Viz OidcProviderRegistry.
                'oidc' => [
                    'enabled' => false,
                    'session_lifetime_hours' => 12,
                    // API tokeny a MCP připojení vydané z přihlášení přes Entra ID platí
                    // jen do session_lifetime_hours od posledního ověření v Entra ID, takže
                    // uživatele zablokovaného v Entra ID nepřežijí. Vypnuto = tokeny platí
                    // do své vlastní expirace a přístup se odebírá deaktivací účtu.
                    'tokens_follow_identity' => false,
                    // Poskytovatel povinný pro celou instalaci (např. 'entra'). Platí
                    // pro všechny firmy i uživatele včetně správce instance, heslo
                    // se pak nepoužívá. Prázdné = přihlášení heslem i přes poskytovatele.
                    'required_provider' => '',
                    'providers' => [
                        'entra' => [
                            'enabled' => false,
                            'label' => 'Microsoft Entra ID',
                            'tenant_id' => '',
                            'client_id' => '',
                            'client_secret' => '',
                            'allow_guests' => false,
                            'skip_mfa' => true,
                        ],
                        'google' => [
                            'enabled' => false,
                            'label' => 'Google',
                            'client_id' => '',
                            'client_secret' => '',
                            'allowed_hosted_domains' => [],
                        ],
                        'apple' => [
                            'enabled' => false,
                            'label' => 'Apple',
                            'team_id' => '',
                            'key_id' => '',
                            'services_id' => '',
                            'private_key' => '',
                            'private_key_file' => '',
                        ],
                        'seznam' => [
                            'enabled' => false,
                            'label' => 'Seznam',
                            'client_id' => '',
                            'client_secret' => '',
                        ],
                    ],
                ],
            ],
            'app' => [
                'name'   => 'MyÚčto.cz',
                'domain' => 'myucto.cz',
                // Spravovaná instalace (SaaS): konfiguraci drží provozovatel, ne
                // uživatel. Výchozí false = self-hosted chování beze změny.
                'managed'          => false,
                'managed_provider' => '',
            ],
            // Zaplacený rozsah instalace. Zapisuje ho při zřízení provisioning,
            // aplikace ho jen ČTE — sama si ho odvodit nedokáže: disková kvóta
            // nastavená na hostingu je „zaplacený objem + rezerva na dumpy", takže
            // by z ní instalace hlásila víc, než si zákazník koupil.
            //
            // ⚠️ Klíče jsou pojmenované OBECNĚ, nikdy po dodavateli. Aplikace nesmí
            // vědět, KDO ji hostuje (to je diagnostické `app.managed_provider`
            // v /api/health) — jen CO má zaplaceno. Jedna větev podle dodavatele
            // je začátek konce přenositelnosti.
            //
            //   quota_gb      — zaplacený objem v GB (prázdné = neznámý; pak se
            //                   NIKDE nepočítají procenta, viz StorageQuotaPolicy)
            //   plan          — kód tarifu provozu (prázdné = neuvedeno)
            //   managed_since — datum zřízení (ISO), volitelné
            //   portal_url    — adresa správy předplatného; prázdné = odkaz se
            //                   neukáže vůbec (raději kontakt než mrtvý odkaz)
            'instance' => [
                'quota_gb'      => '',
                'plan'          => '',
                'managed_since' => '',
                'portal_url'    => '',
            ],
            // První nastavení instance. Ve spravovaném režimu je token POVINNÝ —
            // pravidlo visí na app.managed, ne na přítomnosti klíče, aby selhání
            // zápisu do cfg.local.php setup neotevřelo komukoli.
            'setup' => [
                'provision_token' => '',
            ],
            // Zámek údržby. Prázdná cesta = ${MYINVOICE_DATA_DIR}/storage/maintenance.lock.
            'maintenance' => [
                'lock_file'   => '',
                'retry_after' => 300,
            ],
            // Ohlášení plánované údržby ze serveru provozovatele
            // (MaintenanceNoticeService). Ve spravovaném provozu se stahuje vždy,
            // self-hosted instalace si úlohu zapíná sama. Prázdné `url` = licenční server.
            'maintenance_notice' => [
                'enabled' => false,
                'url'     => '',
            ],
            // Vlastní domény firem (#11) jsou opt-in a defaultně VYPNUTÉ.
            // Zapnutí mění hostname na tenantovou hranici: jiný host než ten
            // z `app.url` (a než registrovaná doména firmy) dostane 421.
            'domains' => [
                'enabled' => false,
            ],
            // Kdo nese odpovědnost za odbornou správnost DODANÝCH mzdových
            // legislativních sad v téhle instalaci. Je to vlastnost provozovatele,
            // ne produktu — viz \MyInvoice\Service\Payroll\Ruleset\VendorRulesetApprover.
            'payroll' => [
                'ruleset' => [
                    'approver' => \MyInvoice\Service\Payroll\Ruleset\VendorRulesetApprover::DEFAULT_NAME,
                ],
            ],
            // Výchozí forma účetního zápisu NOVÝCH firem instalace ('composite' = složený,
            // 'single' = jednoduchý po dvojicích). Stávající firmy se nemění, firma si formu
            // dál přepíná sama v nastavení účetnictví. Viz EntryFormInstallationDefault.
            'accounting' => [
                'default_entry_form' => 'composite',
                // Tlačítko „Uložit a zaúčtovat“ v editorech vydané a přijaté faktury.
                // Výchozí vypnuto; zaúčtování z detailu dokladu funguje vždy.
                'save_and_post' => false,
            ],
            // Automatický měsíční export dokladů do Pohody e-mailem účetní.
            // Výchozí vypnuto; viz ScheduledPohodaExportFeature.
            'export' => [
                'scheduled_pohoda' => false,
            ],
            'ares' => [
                'api'       => 'https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/ekonomicke-subjekty',
                'cache_ttl' => 86400,
                'timeout'   => 5,
            ],
            // Sdílená cache veřejných zdrojů (kurzy ČNB, ARES) pro hosting s mnoha instancemi.
            // Prázdné = vypnuto, viz PublicDataProxy.
            'public_data' => [
                'proxy'         => '',
                'proxy_timeout' => 2,
            ],
            'vies' => [
                'rest_api'  => 'https://ec.europa.eu/taxation_customs/vies/rest-api/ms',
                'wsdl'      => 'http://ec.europa.eu/taxation_customs/vies/services/checkVatService.wsdl',
                'cache_ttl' => 10800,
                'timeout'   => 8,
            ],
            // Registr plátců DPH (CRPDPH/MFČR) — zveřejněné bankovní účty + nespolehlivý plátce.
            'crpdph' => [
                'endpoint'  => 'https://adisrws.mfcr.cz/adistc/axis2/services/rozhraniCRPDPH.rozhraniCRPDPHSOAP',
                'cache_ttl' => 86400,
                'timeout'   => 8,
            ],
            'bank_email' => [
                'notice_parsers' => [
                    'regex' => \MyInvoice\Service\Bank\EmailNotice\Parser\RegexBankEmailNoticeParser::class,
                    'raiffeisenbank' => \MyInvoice\Service\Bank\EmailNotice\Parser\RaiffeisenbankEmailNoticeParser::class,
                    'unicredit' => \MyInvoice\Service\Bank\EmailNotice\Parser\UnicreditBankEmailNoticeParser::class,
                    'csob' => \MyInvoice\Service\Bank\EmailNotice\Parser\CsobBankEmailNoticeParser::class,
                    'fio' => \MyInvoice\Service\Bank\EmailNotice\Parser\FioBankEmailNoticeParser::class,
                    'creditas' => \MyInvoice\Service\Bank\EmailNotice\Parser\CreditasBankEmailNoticeParser::class,
                    'moneta' => \MyInvoice\Service\Bank\EmailNotice\Parser\MonetaBankEmailNoticeParser::class,
                    'airbank' => \MyInvoice\Service\Bank\EmailNotice\Parser\AirBankBankEmailNoticeParser::class,
                ],
            ],
        ];
    }

    private static function envOverrideMap(): array
    {
        return [
            // App
            'MYINVOICE_APP_ENV'     => ['app.env', 'string'],
            'MYINVOICE_APP_DEBUG'   => ['app.debug', 'bool'],
            'MYINVOICE_OVERDUE_INCLUDES_TODAY' => ['invoices.overdue_includes_today', 'bool'],
            'MYINVOICE_ACCOUNTING_DEFAULT_ENTRY_FORM' => ['accounting.default_entry_form', 'string'],
            'MYINVOICE_ACCOUNTING_SAVE_AND_POST' => ['accounting.save_and_post', 'bool'],
            'MYINVOICE_SCHEDULED_POHODA_EXPORT' => ['export.scheduled_pohoda', 'bool'],
            'MYINVOICE_INVOICE_PUBLIC_LINKS' => ['invoices.public_links', 'bool'],
            'MYINVOICE_WEBHOOKS_MODE' => ['webhooks.mode', 'string'],
            'MYINVOICE_WEBHOOKS_ALLOWED_HOSTS' => ['webhooks.allowed_hosts', 'csv'],
            'MYINVOICE_API_ALLOW_SYSTEM_WRITE_TOKENS' => ['api.allow_system_write_tokens', 'bool'],
            'MYINVOICE_APP_URL'     => ['app.url', 'string'],
            'MYINVOICE_DOMAINS_ENABLED' => ['domains.enabled', 'bool'],
            'MYINVOICE_APP_MANAGED'  => ['app.managed', 'bool'],
            'MYINVOICE_APP_MANAGED_PROVIDER' => ['app.managed_provider', 'string'],
            // Zaplacený rozsah instalace (zapisuje provisioning; obecné názvy,
            // nikdy po dodavateli — viz baselineDefaults()).
            'MYINVOICE_INSTANCE_QUOTA_GB'      => ['instance.quota_gb', 'float'],
            'MYINVOICE_INSTANCE_PLAN'          => ['instance.plan', 'string'],
            'MYINVOICE_INSTANCE_MANAGED_SINCE' => ['instance.managed_since', 'string'],
            'MYINVOICE_INSTANCE_PORTAL_URL'    => ['instance.portal_url', 'string'],
            'MYINVOICE_SETUP_PROVISION_TOKEN' => ['setup.provision_token', 'string'],
            'MYINVOICE_MAINTENANCE_LOCK_FILE' => ['maintenance.lock_file', 'string'],
            'MYINVOICE_MAINTENANCE_NOTICE_ENABLED' => ['maintenance_notice.enabled', 'bool'],
            'MYINVOICE_MAINTENANCE_NOTICE_URL' => ['maintenance_notice.url', 'string'],
            'MYINVOICE_PEPPER'      => ['app.pepper', 'string'],
            'MYINVOICE_SECRET_KEY'  => ['app.secret_encryption_key', 'string'],
            'MYINVOICE_PAYROLL_HASH_KEY' => ['app.payroll_hash_key', 'string'],
            'MYINVOICE_TIMEZONE'    => ['app.timezone', 'string'],
            'MYINVOICE_LOCALE'      => ['app.locale_default', 'string'],

            // Database (jednotlivé klíče i kompozitní DATABASE_URL)
            'MYINVOICE_DB_HOST'    => ['db.host', 'string'],
            'MYINVOICE_DB_PORT'    => ['db.port', 'int'],
            'MYINVOICE_DB_NAME'    => ['db.name', 'string'],
            'MYINVOICE_DB_USER'    => ['db.user', 'string'],
            'MYINVOICE_DB_PASS'    => ['db.pass', 'string'],
            'MYINVOICE_DB_SOCKET'  => ['db.socket', 'string'],

            // Mainstream PaaS aliasy (Railway, Heroku, Fly.io)
            'MYSQL_HOST'     => ['db.host', 'string'],
            'MYSQL_PORT'     => ['db.port', 'int'],
            'MYSQL_DATABASE' => ['db.name', 'string'],
            'MYSQL_USER'     => ['db.user', 'string'],
            'MYSQL_PASSWORD' => ['db.pass', 'string'],

            // Redis
            'MYINVOICE_REDIS_ENABLED' => ['redis.enabled', 'bool'],
            'MYINVOICE_REDIS_HOST'    => ['redis.host', 'string'],
            'MYINVOICE_REDIS_PORT'    => ['redis.port', 'int'],
            'MYINVOICE_REDIS_AUTH'    => ['redis.auth', 'string'],
            'MYINVOICE_REDIS_DB'      => ['redis.db', 'int'],
            'MYINVOICE_REDIS_PREFIX'  => ['redis.prefix', 'string'],
            'REDIS_HOST'              => ['redis.host', 'string'],
            'REDIS_PORT'              => ['redis.port', 'int'],
            'REDIS_PASSWORD'          => ['redis.auth', 'string'],

            // Session
            'MYINVOICE_SESSION_COOKIE_SECURE'=> ['session.cookie_secure', 'bool'],
            // Cookie name přes ENV kvůli full-ENV deployům (Portainer/Dockge/PaaS):
            // přes plain HTTP musí být ne-`__Host-` jméno (`__Host-` vyžaduje Secure),
            // jinak se přihlašovací cookie neuloží. Default je `__Host-myinvoice_session`.
            'MYINVOICE_SESSION_COOKIE_NAME'  => ['session.cookie_name', 'string'],
            'MYINVOICE_SESSION_SAMESITE'     => ['session.cookie_samesite', 'string'],
            'MYINVOICE_SESSION_LOCK_AFTER_MINUTES' => ['session.lock_after_minutes', 'lock_timeout'],

            // Auth
            'MYINVOICE_AUTH_REQUIRE_TOTP'    => ['auth.require_totp', 'bool'],
            'MYINVOICE_AUTH_MOBILE_OIDC_ENABLED' => ['auth.mobile_oidc.enabled', 'bool'],
            'MYINVOICE_AUTH_MOBILE_OIDC_NATIVE_GOOGLE_CLIENT_IDS' => ['auth.mobile_oidc.native.google_client_ids', 'csv'],
            'MYINVOICE_AUTH_MOBILE_OIDC_NATIVE_GOOGLE_ANDROID_CLIENT_IDS' => ['auth.mobile_oidc.native.google_android_client_ids', 'csv'],
            'MYINVOICE_AUTH_MOBILE_OIDC_NATIVE_APPLE_BUNDLE_IDS' => ['auth.mobile_oidc.native.apple_bundle_ids', 'csv'],
            'MYINVOICE_AUTH_REQUIRE_MFA'     => ['auth.require_mfa', 'bool'],
            'MYINVOICE_AUTH_MFA_METHODS'     => ['auth.allowed_mfa_methods', 'csv'],
            'MYINVOICE_AUTH_PASSWORDLESS_LOGIN' => ['auth.passwordless_login.enabled', 'bool'],
            'MYINVOICE_OIDC_ENABLED'                 => ['auth.oidc.enabled', 'bool'],
            'MYINVOICE_OIDC_SESSION_LIFETIME_HOURS'  => ['auth.oidc.session_lifetime_hours', 'int'],
            'MYINVOICE_OIDC_REQUIRED'                => ['auth.oidc.required_provider', 'string'],
            'MYINVOICE_OIDC_TOKENS_FOLLOW_IDENTITY'  => ['auth.oidc.tokens_follow_identity', 'bool'],
            'MYINVOICE_OIDC_ENTRA_ENABLED'           => ['auth.oidc.providers.entra.enabled', 'bool'],
            'MYINVOICE_OIDC_ENTRA_LABEL'             => ['auth.oidc.providers.entra.label', 'string'],
            'MYINVOICE_OIDC_ENTRA_TENANT_ID'         => ['auth.oidc.providers.entra.tenant_id', 'string'],
            'MYINVOICE_OIDC_ENTRA_CLIENT_ID'         => ['auth.oidc.providers.entra.client_id', 'string'],
            'MYINVOICE_OIDC_ENTRA_CLIENT_SECRET'     => ['auth.oidc.providers.entra.client_secret', 'string'],
            'MYINVOICE_OIDC_ENTRA_ALLOW_GUESTS'      => ['auth.oidc.providers.entra.allow_guests', 'bool'],
            'MYINVOICE_OIDC_ENTRA_SKIP_MFA'          => ['auth.oidc.providers.entra.skip_mfa', 'bool'],
            'MYINVOICE_OIDC_GOOGLE_ENABLED'          => ['auth.oidc.providers.google.enabled', 'bool'],
            'MYINVOICE_OIDC_GOOGLE_CLIENT_ID'        => ['auth.oidc.providers.google.client_id', 'string'],
            'MYINVOICE_OIDC_GOOGLE_CLIENT_SECRET'    => ['auth.oidc.providers.google.client_secret', 'string'],
            'MYINVOICE_OIDC_GOOGLE_HOSTED_DOMAINS'   => ['auth.oidc.providers.google.allowed_hosted_domains', 'csv'],
            'MYINVOICE_OIDC_APPLE_ENABLED'           => ['auth.oidc.providers.apple.enabled', 'bool'],
            'MYINVOICE_OIDC_APPLE_TEAM_ID'           => ['auth.oidc.providers.apple.team_id', 'string'],
            'MYINVOICE_OIDC_APPLE_KEY_ID'            => ['auth.oidc.providers.apple.key_id', 'string'],
            'MYINVOICE_OIDC_APPLE_SERVICES_ID'       => ['auth.oidc.providers.apple.services_id', 'string'],
            'MYINVOICE_OIDC_APPLE_PRIVATE_KEY'       => ['auth.oidc.providers.apple.private_key', 'string'],
            'MYINVOICE_OIDC_APPLE_PRIVATE_KEY_FILE'  => ['auth.oidc.providers.apple.private_key_file', 'string'],
            'MYINVOICE_OIDC_SEZNAM_ENABLED'          => ['auth.oidc.providers.seznam.enabled', 'bool'],
            'MYINVOICE_OIDC_SEZNAM_CLIENT_ID'        => ['auth.oidc.providers.seznam.client_id', 'string'],
            'MYINVOICE_OIDC_SEZNAM_CLIENT_SECRET'    => ['auth.oidc.providers.seznam.client_secret', 'string'],
            'MYINVOICE_DEMO_ENABLED'         => ['demo.enabled', 'bool'],
            'MYINVOICE_EPO_TEST'             => ['epo_test', 'bool'],
            'MYINVOICE_ACCOUNTING_OFFICE'    => ['accounting_office', 'bool'],
            'MYINVOICE_EPO_TEST_RECEIPT_SIGNER_FINGERPRINTS_SHA256'
                => ['epo.test_receipt_signer_fingerprints_sha256', 'csv'],

            // SMTP
            'MYINVOICE_SMTP_HOST'       => ['smtp.host', 'string'],
            'MYINVOICE_SMTP_PORT'       => ['smtp.port', 'int'],
            'MYINVOICE_SMTP_ENCRYPTION' => ['smtp.encryption', 'string'],
            'MYINVOICE_SMTP_AUTH'       => ['smtp.auth_enabled', 'bool'],
            'MYINVOICE_SMTP_USER'       => ['smtp.user', 'string'],
            'MYINVOICE_SMTP_PASS'       => ['smtp.pass', 'string'],
            'MYINVOICE_SMTP_FROM_EMAIL' => ['smtp.from_email', 'string'],
            'MYINVOICE_SMTP_FROM_NAME'  => ['smtp.from_name', 'string'],
            'MYINVOICE_SMTP_LOCAL_DOMAIN' => ['smtp.local_domain', 'string'],

            'MYINVOICE_PURCHASE_CLOUD_INBOX_ENABLED' => ['purchase_invoice.cloud_inbox.enabled', 'bool'],
            'MYINVOICE_PURCHASE_CLOUD_MICROSOFT_CLIENT_ID' => ['purchase_invoice.cloud_inbox.microsoft.client_id', 'string'],
            'MYINVOICE_PURCHASE_CLOUD_MICROSOFT_CONSENT_REDIRECT_URI' => ['purchase_invoice.cloud_inbox.microsoft.consent_redirect_uri', 'string'],

            // Captcha (Cloudflare Turnstile)
            'MYINVOICE_TURNSTILE_SITE_KEY'   => ['captcha.site_key', 'string'],
            'MYINVOICE_TURNSTILE_SECRET_KEY' => ['captcha.secret_key', 'string'],

            // ARES / VIES (veřejné registry — URLs mají baselineDefaults(),
            // ENV jen pro override v izolovaných prostředích nebo na staging
            // mirror endpoint)
            'MYINVOICE_ARES_API'       => ['ares.api', 'string'],
            'MYINVOICE_ARES_TIMEOUT'   => ['ares.timeout', 'int'],
            'MYINVOICE_VIES_REST_API'  => ['vies.rest_api', 'string'],
            'MYINVOICE_VIES_TIMEOUT'   => ['vies.timeout', 'int'],
            'MYINVOICE_CRPDPH_ENDPOINT' => ['crpdph.endpoint', 'string'],
            'MYINVOICE_CRPDPH_TIMEOUT'  => ['crpdph.timeout', 'int'],
            // Sdílená cache kurzů ČNB a ARES (hosting s mnoha instancemi), viz PublicDataProxy
            'MYINVOICE_PUBLIC_DATA_PROXY'         => ['public_data.proxy', 'string'],
            'MYINVOICE_PUBLIC_DATA_PROXY_TIMEOUT' => ['public_data.proxy_timeout', 'float'],

            // Mzdy — schvalovatel dodaných legislativních sad (provozovatel instalace)
            'MYINVOICE_PAYROLL_RULESET_APPROVER' => ['payroll.ruleset.approver', 'string'],

            // Logging
            'MYINVOICE_LOG_LEVEL' => ['logging.level', 'string'],
        ];
    }

    private static function applyEnvOverrides(array $data): array
    {
        // 1) Strukturovaný DATABASE_URL (mysql://user:pass@host:port/db)
        $dbUrl = getenv('DATABASE_URL') ?: getenv('MYSQL_URL');
        if (is_string($dbUrl) && $dbUrl !== '' && !self::isUnresolvedEnvReference($dbUrl)) {
            $parts = parse_url($dbUrl);
            if (is_array($parts)) {
                if (isset($parts['host']))     { $data['db']['host'] = $parts['host']; }
                if (isset($parts['port']))     { $data['db']['port'] = (int) $parts['port']; }
                if (isset($parts['user']))     { $data['db']['user'] = urldecode($parts['user']); }
                if (isset($parts['pass']))     { $data['db']['pass'] = urldecode($parts['pass']); }
                if (isset($parts['path']))     { $data['db']['name'] = ltrim($parts['path'], '/'); }
            }
        }

        // 2) Strukturovaný REDIS_URL (redis://[:pass]@host:port/db)
        $redisUrl = getenv('REDIS_URL');
        if (is_string($redisUrl) && $redisUrl !== '' && !self::isUnresolvedEnvReference($redisUrl)) {
            $parts = parse_url($redisUrl);
            if (is_array($parts)) {
                if (isset($parts['host'])) { $data['redis']['host'] = $parts['host']; }
                if (isset($parts['port'])) { $data['redis']['port'] = (int) $parts['port']; }
                if (isset($parts['pass'])) { $data['redis']['auth'] = urldecode($parts['pass']); }
                if (isset($parts['path'])) {
                    $db = ltrim($parts['path'], '/');
                    if ($db !== '') { $data['redis']['db'] = (int) $db; }
                }
                $data['redis']['enabled'] = true;
            }
        }

        // 3) Per-key ENV overrides
        foreach (self::envOverrideMap() as $envName => [$path, $type]) {
            // Nepřítomná i prázdná ENV se ignoruje. Docker Compose při mapovém
            // zápisu `KEY: ${VAR}` dosadí prázdný řetězec i když VAR v .env chybí
            // — bez tohoto guardu by takový prázdný override přebil hodnotu
            // z cfg.php (např. SMTP z bind-mountnutého cfg.docker.php → smtp.port=0).
            if (!self::hasEnvValue($envName)) {
                continue;
            }
            $raw = (string) getenv($envName);
            $value = self::castEnv($raw, $type);
            $data  = self::setByPath($data, $path, $value);
        }

        return $data;
    }

    private static function isUnresolvedEnvReference(string $raw): bool
    {
        return preg_match(self::UNRESOLVED_ENV_REFERENCE_PATTERN, trim($raw)) === 1;
    }

    private static function castEnv(string $raw, string $type): mixed
    {
        return match ($type) {
            'bool'       => filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $raw,
            'int'        => (int) $raw,
            'lock_timeout' => self::castSessionLockTimeoutEnv($raw),
            'csv'        => self::castCsvEnv($raw),
            'float'      => (float) $raw,
            default      => $raw,
        };
    }

    private static function castSessionLockTimeoutEnv(string $raw): int|string
    {
        $value = trim($raw);
        if (preg_match('/^(?:0|[1-9][0-9]*)$/D', $value) === 1) {
            return (int) $value;
        }

        // Zámek je volitelná ochrana. Neplatnou hodnotu ponecháme policy
        // vrstvě, která ji fail-soft vypne a vystaví diagnostiku v health.
        return $value;
    }

    /**
     * @return list<string>
     */
    private static function castCsvEnv(string $raw): array
    {
        return array_values(array_filter(
            array_map(static fn (string $value): string => trim($value), explode(',', $raw)),
            static fn (string $value): bool => $value !== '',
        ));
    }

    /**
     * Cfg klíče (dot notation) nesoucí cestu na filesystem. Pokud uživatel
     * zadá relativní hodnotu (např. 'storage/backup'), ukotví se k rootu
     * aplikace — jinak by se resolvovala proti CWD procesu, které je pod
     * cron/Task Scheduler jinde a soubory by končily mimo aplikaci (reálně
     * se stalo s cron.backup.output_dir z cfg.sample.php).
     *
     * Superset mapy v applyDataDirOverrides() + purchase_invoice.inbox_dir
     * (ta pod data dir nepatří — je to uživatelův vstupní adresář).
     * Záměrně NEobsahuje db.dump_tool: jméno binárky bez cesty se hledá v PATH.
     */
    private const PATH_KEYS = [
        'logging.path',
        'storage.invoices_dir',
        'storage.uploads_dir',
        'storage.backup_dir',
        'storage.sessions_dir',
        'storage.cache_dir',
        'cron.backup.output_dir',
        'purchase_invoice.archive_storage',
        'purchase_invoice.inbox_dir',
        'invoice.import_archive_storage',
        'smtp.dkim.private_key_path',
        'smtp.dkim.public_key_path',
        'smtp.dkim.dns_doc_path',
    ];

    private static function anchorRelativePaths(array $data, string $rootDir): array
    {
        $root = rtrim($rootDir, '/\\');
        foreach (self::PATH_KEYS as $key) {
            $value = self::getByPath($data, $key);
            if (!is_string($value) || $value === '' || self::isAbsolutePath($value)) {
                continue;
            }
            $data = self::setByPath($data, $key, $root . DIRECTORY_SEPARATOR . $value);
        }
        return $data;
    }

    /** Windows drive (C:\ i C:/), UNC (\\server\share) i POSIX (/var) tvar. */
    private static function isAbsolutePath(string $path): bool
    {
        return (bool) preg_match('~^(?:[A-Za-z]:[\\\\/]|[\\\\/])~', $path);
    }

    private static function getByPath(array $data, string $path): mixed
    {
        $value = $data;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return null;
            }
            $value = $value[$segment];
        }
        return $value;
    }

    private static function setByPath(array $data, string $path, mixed $value): array
    {
        $segments = explode('.', $path);
        $ref      = &$data;
        foreach ($segments as $i => $segment) {
            if ($i === count($segments) - 1) {
                $ref[$segment] = $value;
                break;
            }
            if (!isset($ref[$segment]) || !is_array($ref[$segment])) {
                $ref[$segment] = [];
            }
            $ref = &$ref[$segment];
        }
        return $data;
    }
}
