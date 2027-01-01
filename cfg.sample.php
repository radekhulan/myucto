<?php
/**
 * MyÚčto.cz — VZOROVÁ konfigurace.
 *
 * Postup:
 *   1. Zkopíruj tento soubor jako cfg.php (`cp cfg.sample.php cfg.php`)
 *   2. Vyplň reálné hodnoty (DB heslo, SMTP, Cloudflare Turnstile, IP allowlist, …)
 *   3. cfg.php je v .gitignore — NIKDY ho necommituj
 *
 * Per-environment override můžeš dát do cfg.local.php (taky gitignored).
 *
 * Docker / kontejnerový deploy: stačí prázdný `<?php return [];` a všechny
 * citlivé hodnoty předat přes ENV (viz envOverrideMap v Config.php). Veřejné
 * URL (ARES, VIES) mají defaultní hodnoty zabudované v `Config::baselineDefaults()`,
 * takže ENV-only deploy je plně funkční bez bind-mountu cfg.docker.php — vyplň
 * jen ENV s pověřeními (DB, SMTP, pepper, secret_encryption_key, Turnstile).
 * Volitelná ENV `MYINVOICE_DATA_DIR=/data` přesune VŠECHNY stateful adresáře
 * (log/, storage/{invoices,uploads,backup,sessions,cache}, private/dkim/) pod
 * jediný volume — zbytek kontejneru pak může běžet read-only a image updaty
 * jsou bezbolestné. `${MYINVOICE_DATA_DIR}/cfg.local.php` se navíc auto-loaduje,
 * takže per-instance konfigurace přežije image update.
 *
 * Serverový MCP je výchozně vypnutý. Superadmin jej zapíná v aplikaci na
 * /profile/mcp-server, v záložce Připojit online. Přepínač není v cfg.php;
 * pro Docker a IIS lze stav vynutit proměnnou prostředí
 * MYINVOICE_MCP_ENABLED=1 (nebo =0). Při nastavení ENV má přednost před
 * přepínačem v aplikaci. Při app.managed = true je serverový MCP vypnutý
 * bez ohledu na ENV i databázový přepínač, dokud provozovatel nenastaví
 * MYINVOICE_MCP_NODE_BINARY na spouštěč Node (typicky kontejner bez sítě).
 * Node pak jen čte zadání a píše odpovědi; volání API odbavuje PHP.
 */

return [
    'myeet' => [
        'checkout_origin' => '',
        'use_sign_in_callbacks' => false,
        'sale_managed' => false,
        'payroll_disabled' => false,
        'stock_disabled' => false,
        'isolate_companies' => false,
        'license_sync_token' => '',
        'renewal_sandbox_origin' => '',
        'checkout_token' => '',
        'sandbox' => true,
        'billing_url' => '',
        'billing_token' => '',
    ],

    // true = všechny EPO operace používají volné zkušební prostředí
    // https://zkus.mojedane.gov.cz; zkušební potvrzení nikdy neoznačí snapshot
    // jako skutečně podaný. V produkční konfiguraci ponechte false.
    'epo_test' => false,

    // true = hostovaná účetní kancelář (nebo MYINVOICE_ACCOUNTING_OFFICE=true). Záložka
    // Licence v Systém → Uživatelé pak rozdělí uživatele s licenčním místem na členy
    // jediné firmy a ostatní pracovníky kanceláře. Na počet míst nemá vliv.
    'accounting_office' => false,
    'app' => [
        'env'    => 'production',                    // 'development' | 'production' (řídí debug výpisy, error reporting). Nikdy nedávat 'development' na veřejně dostupný server.
        'debug'  => false,                           // false v produkci — skryje stack trace v API odpovědích
        'url'    => 'https://dev.example.com',       // veřejná URL aplikace, používá se v emailech (odkazy na faktury, reset hesla) a její doménou se aplikace představuje SMTP serveru (EHLO)
        'pepper' => 'CHANGE-ME',                     // doplňková sůl k password_hash, 32B base64: openssl rand -base64 32
        'secret_encryption_key' => '',               // 32B base64 pro AES-256-GCM (TOTP secrets); openssl rand -base64 32. Pokud prázdné, fallback HKDF z pepperu.
        'secret_encryption_previous_keys' => [],      // při rotaci sem dočasně vlož staré 32B base64 klíče; nové zápisy používají pouze aktuální klíč
        // Oddělený 32B base64 klíč pro HMAC citlivých mzdových identifikátorů (openssl rand -base64 32).
        // NOVÁ instalace: vyplň (setup wizard i api/bin/setup.php ho doplní samy do cfg.local.php, když chybí).
        // EXISTUJÍCÍ instalace s mzdovými daty: NEMĚŇ a nedoplňuj, uložené otisky by přestaly platit;
        // prázdná hodnota = doménově oddělený HKDF z pepperu (pepper pak chraň stejně jako tento klíč).
        'payroll_hash_key' => '',
        'timezone' => 'Europe/Prague',               // PHP date_default_timezone_set
        'locale_default' => 'cs',                    // jazyk UI při prvním načtení (před přihlášením)

        // SPRAVOVANÁ INSTALACE (SaaS). true = konfiguraci drží provozovatel, ne
        // uživatel: zamkne se self-update, změna app.url, SMTP nastavení, cesty
        // do souborového systému (bank_import.scan_root, purchase_invoice.inbox_dir),
        // epo_test, app.debug, demo režim a vlastní domény. UI místo tlačítka
        // Aktualizovat ukáže „spravovaná instalace".
        //
        // Přepínač se ZÁMĚRNĚ nejmenuje po dodavateli — aplikace nesmí vědět,
        // kdo ji hostuje, jen že si nesmí sahat na vlastní konfiguraci. Ve
        // spravovaném provozu ho zapisuje provisioning šablona do cfg.local.php.
        'managed' => false,

        // Volitelný DIAGNOSTICKÝ údaj do /api/health — kdo instanci provozuje.
        // Na hodnotě NESMÍ viset žádné chování; jedna větev podle dodavatele
        // je začátek konce přenositelnosti.
        'managed_provider' => '',
    ],

    // První nastavení instance (POST /api/auth/setup).
    'setup' => [
        // Jednorázový token, kterým se prokazuje ten, kdo smí instanci poprvé
        // nastavit. Ve spravovaném provozu ho do cfg.local.php zapisuje hosting
        // už při zřízení a v callbacku ho pošle nám.
        //
        // ⚠️ Ve spravovaném režimu (app.managed = true) je token POVINNÝ: když
        // chybí, setup odmítne úplně. Pravidlo záměrně nezní „je-li klíč
        // vyplněný, vyžaduj shodu" — to by při selhání zápisu do cfg.local.php
        // setup otevřelo komukoli, tedy fail-open přesně ve chvíli, kdy něco
        // selhalo. Bez app.managed se chování self-hosted instalací nemění.
        'provision_token' => '',
    ],

    // Údržba instance. Existuje-li zámek, dispatcher nespustí žádnou novou úlohu
    // (běžící nechá doběhnout) a web vrací 503 s Retry-After na všechno kromě
    // /api/health. Zámek zakládá a maže provozovatel; odstranění souboru je
    // konec údržby, nic se nerestartuje.
    'maintenance' => [
        // Absolutní cesta k zámku. Prázdné = ${MYINVOICE_DATA_DIR}/storage/maintenance.lock
        // (tedy vedle cfg.local.php, mimo veřejný datový prostor).
        'lock_file'    => '',
        'retry_after'  => 300,                       // sekundy do hlavičky Retry-After u 503
    ],

    // Ohlášení plánované údržby. Úloha cron-maintenance-notice stahuje hlášky
    // provozovatele (od-do, text) a aplikace je ukazuje v pruhu nahoře. Ve
    // spravovaném provozu běží vždy, tady si ji zapínáte sami. Hlášku lze zadat
    // i lokálně souborem ${MYINVOICE_DATA_DIR}/storage/maintenance-notice.json.
    'maintenance_notice' => [
        'enabled' => false,
        'url'     => '',                              // prázdné = license.server_url + /api/maintenance-notice
    ],
    'epo' => [
        // Spravovaný PEM bundle pro ověřování pečeti dodejek EPO. V ostrém provozu
        // je POVINNÝ: `confirm()` u produkčního podání vyžaduje platný certifikační
        // řetězec potvrzenky, a systémový CA store (Mozilla bundle pro TLS) žádnou
        // českou kvalifikovanou autoritu neobsahuje — ověření by vždy selhalo a
        // reálně podané hlášení by skončilo ve stavu `uncertain`.
        // Pečeť EPO vydává I.CA (CN=I.CA EU Qualified CA2/RSA, O=První certifikační
        // autorita, a.s.); přiložený bundle drží kořeny i podřízené CA I.CA
        // a PostSignum. Cesta je relativní ke kořeni aplikace.
        //
        // Tuhle hodnotu už nese i baseline default v Config.php, takže instalace, která
        // sekci `epo` vůbec nemá, ověří dodejku správně. Uvedená je tu pro přehlednost
        // a jako místo, kam sáhnout, když má provozovatel vlastní bundle.
        //
        // POZOR fail-closed: je-li cesta vyplněná a soubor chybí, ověření selže a
        // NESPADNE zpět na systémový CA store. Aplikace to hlásí jako chybu konfigurace
        // (`confirmation_trust_store_unavailable`), ne jako vadnou dodejku.
        'ca_bundle_path' => 'api/resources/epo/epo-ca-bundle.pem',
        // SHA-256 otisky právě platných podpisových certifikátů dodejek EPO.
        // Při vyplnění musí sedět jak identita GFŘ v certifikátu, tak jeden z otisků.
        // Prázdné = kontroluje se jen identita GFŘ a řetězec z bundlu výše.
        // Otisk produkční pečeti doplňte po prvním úspěšném ostrém podání.
        'receipt_signer_fingerprints_sha256' => [],
        // Sandbox nemá produkční důvěryhodný řetězec, proto je zde shoda s konkrétním
        // SHA-256 otiskem povinná. Bez otisku zůstane testovací dodejka neověřená.
        'test_receipt_signer_fingerprints_sha256' => [],
    ],
    // Vlastní domény firem (#11) — klientský portál a veřejné odkazy na doméně
    // zákazníka. VYPNUTÉ (výchozí) = instalace se chová jako bez téhle featury:
    // každý hostname vede na aplikaci a správa domén se v Nastavení nenabízí.
    // ZAPNUTÉ = hostname je autoritativní tenantová hranice. Pak ale jakýkoli
    // host, který není hostname z `app.url` ani aktivní doména firmy, dostane
    // 421 — včetně www/bez-www varianty, LAN IP nebo staging jména. Zapínat až
    // s reverse proxy, která na aplikaci routuje jen známé hostnames.
    // ENV varianta: MYINVOICE_DOMAINS_ENABLED=1
    'domains' => [
        'enabled' => false,
    ],

    // Licencování a aktivace (E4). Ed25519 podepsané tokeny se ověřují zabudovaným
    // veřejným klíčem a jednou denně se obnovují u licenčního serveru.
    'license' => [
        'server_url'  => 'https://myucto.cz',   // licenční server (aktivace/obnova/deaktivace)
        'public_key'  => '',                    // base64 Ed25519 veřejný klíč; prázdné = zabudovaný default
        'verify_tls'  => true,                  // ověřovat TLS certifikát serveru (false jen pro lokální .web dev doménu)

        // Provozní telemetrie (H-21): verze, stav migrací, stáří zálohy
        // a dispatcheru, režim údržby. Veze se s denní obnovou licence, žádný
        // nový kanál ani cron. NEODESÍLÁ nic osobního ani identifikujícího —
        // whitelist polí je uzavřený a hlídá ho test.
        //
        // null = podle režimu instalace (spravovaná zapnuto, self-hosted
        // vypnuto); true/false přebije obojí. Ponechat null: jinak by
        // spravovaná flotila musela klíč přepisovat.
        'telemetry' => ['enabled' => null],
    ],

    // Co má instance zaplaceno. Zapisuje to provisioning při zřízení; aplikace
    // se tím dozví, CO má zaplaceno, ne KDO ji hostuje.
    //
    // ⚠️ Zaplacený objem si aplikace odvodit nemůže: disková kvóta, kterou
    // nastavuje hosting, je „zaplacený objem + rezerva na dumpy", takže by
    // hlásila víc, než si zákazník koupil.
    'instance' => [
        'quota_gb'      => '',   // zaplacený objem v GB; prázdné = neznámý (neukazují se procenta ani pruh)
        'plan'          => '',   // kód tarifu provozu
        'managed_since' => '',   // datum zřízení (ISO), volitelné
        'portal_url'    => '',   // správa předplatného; prázdné = odvodí se z license.server_url, jinak kontakt
    ],

    // Disková kvóta spravované instalace (H-10). Bez `app.managed` a bez
    // `limit_mb` je celý blok no-op — self-hosted instalace se nikdy nezamkne
    // sama.
    //
    // ⚠️ `limit_mb` je PROVOZNÍ mez a má přednost před `instance.quota_gb`:
    // zámek zápisu musí stát na hodnotě, kterou provozovatel vědomě zapsal.
    // Zákazníkovi se naopak poměr počítá ze SMLUVNÍHO objemu, jinak by viděl
    // víc místa, než zaplatil.
    'storage_quota' => [
        'enabled'                  => true,  // vypínač funkční na KTERÉKOLI instalaci
        'limit_mb'                 => 0,     // 0 = nenastaveno → odvodí se z instance.quota_gb
        'warn_percent'             => 90,    // upozornění správci
        'read_only_percent'        => 100,   // režim jen pro čtení (nikdy nespadne pod warn_percent)
        'min_measure_interval_sec' => 300,   // brzda proti opakovanému měření
        'exclude_dirs'             => [],    // další vyloučené podstromy (zálohy jsou vyloučené vždy)
    ],
    'db' => [
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'name'    => 'myucto',
        'user'    => 'root',
        'pass'    => 'CHANGE-ME',
        'charset' => 'utf8mb4',
        'socket'  => null,                           // unix socket path (nebo null pro TCP); na Windows vždy null
        'dump_tool' => '',                           // absolutní cesta k mariadb-dump / mysqldump pro cron-backup.php. Prázdné = auto-detekce z PATH a běžných instalačních lokací (Win: C:\Program Files\MariaDB*\bin, C:\inetpub\MariaDB\bin, XAMPP, Laragon).
        'backup_skip_routines' => false,             // true = vynechat stored procedures/functions ze zálohy. Dej true pokud DB user nemá privilege a nechceš grantovat (např. shared hosting). Default false = včetně procedur; při permission erroru auto-fallback s warningem.
    ],
    'redis' => [
        'enabled' => false,                           // distribuovaný cache, rate limiting a brute-force ochrana
        'host'    => '127.0.0.1',
        'port'    => 6379,
        'auth'    => null,                           // heslo nebo null
        'db'      => 0,                              // číslo Redis databáze 0..15
        'prefix'  => 'myinvoice:dev:',               // namespace všech klíčů — změň na 'myinvoice:prod:' v produkci
    ],
    'session' => [
        'lifetime_days' => 30,                       // platnost cookie i serverové session
        // Výchozí interval a maximum osobní volby; 0 nic nevynucuje, uživatel si může
        // nastavit 1–1440 min. POZOR: odemknout zamčenou session jde POUZE passkey —
        // vlastní interval server bez aktivní passkey odmítne a při kladné hodnotě zde
        // se uživatelům bez passkey (typicky instalace s e-mailovým OTP) ukáže health
        // warning `session_lock_without_unlock_method`; jejich jediná cesta ven je logout.
        'lock_after_minutes' => 0,
        'cookie_name'   => '__Host-myinvoice_session', // __Host- prefix → vyžaduje Secure + Path=/ + bez Domain (přísnější CSRF). Pro HTTP dev změnit na 'myinvoice_session' a cookie_secure=false.
        'cookie_secure' => true,                     // true vyžaduje HTTPS, false jen pro lokální HTTP instalaci (a __Host- nebude fungovat); při https app.url a false hlásí diagnostika varování
        'cookie_samesite' => 'Lax',                  // 'Lax' | 'Strict' | 'None' (None vyžaduje secure=true)
    ],
    'auth' => [
        // null = zachovat legacy auth.require_totp; true/false = explicitní obecná MFA politika.
        'require_mfa' => null,

        // Které metody SPLNÍ povinné MFA. Podporované hodnoty jsou pouze 'passkey'
        // a 'totp' — e-mailové OTP se sem NEPÍŠE, zapíná se níž přes email_otp.enabled
        // a povinné MFA nesplňuje. Neznámá hodnota nezhavaruje boot: použije se
        // výchozí seznam a v health se objeví warning `mfa_methods_configuration`.
        //
        // Zúžení seznamu neruší faktor, který uživatel už má — kdo má TOTP, bude
        // se na něj i nadále ptát; jen mu takové ověření nebude stačit jako „strong"
        // a systém ho pošle zaregistrovat povolenou metodu.
        'allowed_mfa_methods' => ['passkey', 'totp'],

        // Mobilní přihlášení Google/Apple na eet.myucto.online (MYINVOICE_AUTH_MOBILE_OIDC_ENABLED).
        'mobile_oidc' => [
            'enabled' => false,
            'require_password_without_mfa' => false,
            // Nativní přihlášení z aplikace (Google na Androidu, Apple na iOS). Prázdný
            // seznam = nativní přihlášení poskytovatele vypnuté, webové běží dál.
            'native' => [
                // ID klientů Google, pro které smí být id_token vydaný: Android klienti
                // aplikace a webový client ID jako server client ID
                // (MYINVOICE_AUTH_MOBILE_OIDC_NATIVE_GOOGLE_CLIENT_IDS, čárkami).
                'google_client_ids' => [],
                // Android client ID aplikace (claim azp), bez webového client ID
                // (MYINVOICE_AUTH_MOBILE_OIDC_NATIVE_GOOGLE_ANDROID_CLIENT_IDS, čárkami).
                'google_android_client_ids' => [],
                // Bundle ID aplikací pro Sign in with Apple
                // (MYINVOICE_AUTH_MOBILE_OIDC_NATIVE_APPLE_BUNDLE_IDS, čárkami).
                'apple_bundle_ids' => [],
            ],
        ],

        // Výměna e-mailu a hesla za API token (POST /api/v1/auth/password-token) pro
        // mobilní a jiné nativní aplikace bez webového přihlášení. Default vypnuto.
        'password_token' => [
            'enabled' => false,
        ],

        // Opt-in přihlášení discoverable passkey bez zadání e-mailu a hesla.
        // Vyžaduje povolenou passkey metodu a správně nastavený HTTPS WebAuthn origin.
        'passwordless_login' => [
            'enabled' => false,
        ],

        // true = vynutit TOTP (2FA) pro VŠECHNY uživatele. Po loginu, pokud uživatel
        // ještě nemá totp_enabled=1, je zamčen na stránce /setup-totp dokud 2FA
        // neaktivuje. Single escape route je odhlášení. Doporučeno pro produkci
        // s citlivými daty. Vyžaduje validní `app.secret_encryption_key` (jinak
        // by uživatelé skončili v silent-500 — viz health warning).
        'require_totp' => false,

        // E-mailové OTP jako 2. faktor pro uživatele BEZ TOTP. Opt-in (default OFF).
        // Když ho zapneš, každý, kdo nemá aktivní authenticator app (totp_enabled=0),
        // dostane po ověření hesla 6místný kód na e-mail a musí ho zadat. Vhodné pro
        // uživatele (typicky účetní), kteří nechtějí/neumí authenticator appku.
        //
        // POZOR: vyžaduje funkční `smtp`. Když e-maily nechodí, uživatelé bez
        // TOTP se nepřihlásí — pak buď oprav SMTP, nebo nastav enabled=false.
        // „Důvěryhodné zařízení" (remember-device cookie) druhý faktor po danou
        // dobu přeskakuje; heslo se vyžaduje vždy.
        'email_otp' => [
            'enabled'                 => false, // true = vyžadovat e-mailový kód u uživatelů bez TOTP
            'code_ttl_minutes'        => 10,    // platnost kódu
            'max_attempts'            => 5,     // pokusů o zadání jednoho kódu, pak je nutný nový
            'resend_cooldown_seconds' => 60,    // min. prodleva mezi rozesláním nového kódu
            'trusted_device_days'     => 30,    // „zapamatovat toto zařízení" na kolik dní
            'trusted_cookie_name'     => '__Host-myinvoice_td', // pro HTTP dev změnit (viz session.cookie_name)
        ],

        // Přihlášení přes poskytovatele identity (OpenID Connect). Aplikaci si u
        // poskytovatele registruje každá instalace sama, návratová adresa je vždy
        // {app.url}/api/auth/oidc/<poskytovatel>/callback (app.url musí být https).
        // Účty v MyÚčto zakládá dál správce; s identitou se propojí pozvánkou
        // (Nastavení → Uživatelé) nebo z profilu. Podle e-mailu se nepropojuje nikdy.
        //
        // Microsoft Entra ID výchozně nahrazuje celé přihlášení včetně MFA (MFA vynucuje
        // tenant, typicky Conditional Access). skip_mfa=false zachová místní MFA.
        // required_provider='entra' (ENV MYINVOICE_OIDC_REQUIRED) vynutí přihlášení
        // přes Entra pro celou instalaci, tedy pro všechny firmy a všechny uživatele
        // včetně technického správce. Heslo, passkey ani záložní kód pak neplatí
        // a výjimka neexistuje; při výpadku Entra se vynucení vypne v konfiguraci.
        // Tajemství patří do ENV (MYINVOICE_OIDC_ENTRA_CLIENT_SECRET), ne sem.
        'oidc' => [
            'enabled'                => false,
            'required_provider'      => '', // 'entra' = přihlášení jen přes Entra ID
            // Strop platnosti sezení z Entra ID od posledního ověření u Entra.
            'session_lifetime_hours' => 12,
            // true = stejný strop platí i pro API tokeny a MCP připojení vydané ze sezení
            // přes Entra ID, takže uživatel zablokovaný v Entra ID přestane mít přístup
            // nejpozději po něm (ENV MYINVOICE_OIDC_TOKENS_FOLLOW_IDENTITY=1).
            // false = tokeny platí do své vlastní expirace, přístup ukončí deaktivace účtu.
            'tokens_follow_identity' => false,
            // true = první přihlášení přes Google nebo Apple propojí existující interní účet
            // se shodným ověřeným e-mailem (ne superadmina). Jen pro instalace, kde e-mail
            // účtu patří jeho uživateli, například eet.myucto.online.
            'autolink_verified_email' => false,
            'providers' => [
                'entra' => [
                    'enabled'       => false,
                    'label'         => 'Microsoft',
                    'tenant_id'     => '', // Directory (tenant) ID, GUID; ne common/organizations
                    'client_id'     => '', // Application (client) ID
                    'client_secret' => '', // ENV MYINVOICE_OIDC_ENTRA_CLIENT_SECRET
                    'allow_guests'  => false, // true = smí i hosté B2B tenantu
                    'skip_mfa'      => true,
                ],
                // Google, Apple a Seznam nahrazují jen heslo. Druhý faktor (passkey,
                // TOTP) se po návratu ověří v MyÚčto stejně jako po hesle, citlivé
                // operace je potvrdit nemohou a instalace je nemůže vynutit.
                'google' => [
                    'enabled'       => false,
                    'client_id'     => '', // …apps.googleusercontent.com
                    'client_secret' => '', // ENV MYINVOICE_OIDC_GOOGLE_CLIENT_SECRET
                    'allowed_hosted_domains' => [], // jen účty Google Workspace těchto domén
                ],
                'apple' => [
                    'enabled'          => false,
                    'team_id'          => '', // Team ID (10 znaků)
                    'key_id'           => '', // Key ID klíče Sign in with Apple
                    'services_id'      => '', // Services ID = client_id webu
                    'private_key'      => '', // obsah .p8, ENV MYINVOICE_OIDC_APPLE_PRIVATE_KEY
                    'private_key_file' => '', // nebo cesta k .p8 mimo webroot
                ],
                'seznam' => [
                    'enabled'       => false,
                    'client_id'     => '',
                    'client_secret' => '', // ENV MYINVOICE_OIDC_SEZNAM_CLIENT_SECRET
                ],
            ],
        ],
    ],
    'smtp' => [
        // Connection
        'host'           => 'smtp.example.com',
        'port'           => 587,                     // 25 plain | 465 SSL | 587 STARTTLS
        'encryption'     => 'tls',                   // 'ssl' | 'tls' | '' (žádné, jen lokální dev nebo plain relay)
        'local_domain'   => '',                      // jméno aplikace pro SMTP server (EHLO), např. 'ucto.example.cz'; prázdné = doména z app.url

        // Authentication
        'auth_enabled'   => false,                    // false pro plain relay (např. interní MTA bez auth)
        'auth_type'      => 'PLAIN',                 // 'LOGIN' | 'PLAIN' | 'CRAM-MD5' | 'XOAUTH2'
        'user'           => 'CHANGE-ME',
        'pass'           => 'CHANGE-ME',

        // OAuth2 (jen pokud auth_type='XOAUTH2', např. Gmail/M365 moderní auth)
        'oauth' => [
            'provider'      => null,                 // 'google' | 'microsoft' | null
            'client_id'     => '',
            'client_secret' => '',
            'refresh_token' => '',
        ],

        // Sender identity
        'from_email'     => 'noreply@example.com',   // adresa v hlavičce From: (musí být na doméně, kde máš DKIM/SPF)
        'from_name'      => 'MyÚčto.cz',             // zobrazované jméno odesílatele
        'reply_to_email' => '',                      // pokud prázdné, použije se from_email
        'reply_to_name'  => '',

        // Při odeslání faktury klientovi přidá supplier.email (z Nastavení > Dodavatel)
        // do CC. Hlavní To = client_main_email + project_billing_emails (vždy).
        //
        // POZN.: Tohle je jen globální DEFAULT — per-supplier override (vč. volby
        // CC vs. BCC vs. vypnuto) je v Nastavení > Dodavatel (supplier.self_copy,
        // migrace 0102). Cfg flag platí, jen dokud supplier daný typ zprávy
        // explicitně nepřenastaví.
        'cc_supplier_on_send'     => false,
        // Stejné CC pro upomínky (ruční i z cronu, vč. proforma_reminder).
        // Většinou nechcete sobě chodit kopie každé odeslané upomínky → default false.
        // Per-supplier override: supplier.self_copy['reminders'].
        'cc_supplier_on_reminder' => false,

        // TLS validation
        'verify_peer'      => true,                  // ověřit cert serveru — vypnout JEN pro self-signed dev SMTP
        'verify_peer_name' => true,
        'allow_self_signed'=> false,

        // Behavior
        'timeout'        => 30,                      // socket timeout (s)
        'keepalive'      => false,                   // true = jeden persistent connection pro batch (rychlejší pro N emailů)
        'charset'        => 'UTF-8',
        'encoding'       => '8bit',                  // '7bit' | '8bit' | 'base64' | 'quoted-printable'
        'wordwrap'       => 78,                      // line wrap (RFC 5322 doporučuje 78)

        // Anti-spam / deliverability — DKIM podpis odchozí pošty
        //
        // Klíče dej do /private/dkim/ (gitignored). Doména DKIM = doména z from_email.
        // Selector: myucto → DNS hostname:  myucto._domainkey.{domain}
        // Po publikaci DNS TXT záznamu přepnout enabled => true.
        'dkim' => [
            'enabled'         => false,
            'domain'          => 'example.com',
            'selector'        => 'myucto',
            'passphrase'      => '',                                          // pokud je private key šifrovaný
            'private_key_path'=> __DIR__ . '/private/dkim/myucto.pem',
            'public_key_path' => __DIR__ . '/private/dkim/myucto.pub',
            'dns_doc_path'    => __DIR__ . '/private/dkim/dns.txt',           // návod na DNS nastavení (SPF/DKIM/DMARC)
        ],

        // Debug & monitoring (jen pro lokální dev, v produkci vždy 0)
        'debug_level'    => 0,                       // 0=off, 1=client, 2=client+server, 3=+connection, 4=low-level
        'debug_log_file' => '',                      // pokud nastaven, debug se loguje do souboru místo stderr

        // Retry & queueing
        'max_retries'    => 3,                       // počet retry pokud SMTP odmítne (4xx soft-fail)
        'retry_delay_s'  => 60,                      // pauza mezi retry
    ],

    // Analýza logů poštovního serveru (Admin → E-maily → SMTP log analýza).
    // Přečte logy MTA a ukáže, kam co bylo doručeno a kde nastal problém
    // (odložená/odmítnutá doručení). Formátově nezávislé — `connector` vybírá
    // parser pro konkrétní server; zatím je podporován 'hmailserver'.
    // Přidání dalšího serveru = nová třída SmtpLogConnectorInterface + zápis
    // do SmtpLogAnalyzer::CONNECTORS, cfg se nemění.
    'smtp_log' => [
        'enabled'   => false,                        // true = záložka v Admin → E-maily je aktivní
        // Parser pro konkrétní poštovní server. Podporováno:
        //   'hmailserver' — hMailServer (Windows MTA), soubory hmailserver_*.log
        //   'mailenable'  — MailEnable (Windows MTA), sada SMTP-Activity-*.log
        //                   (NE SMTP-Debug ani W3C ex* — ty se ignorují)
        //   'postfix'     — Postfix (Linux MTA), syslog řádky postfix/* z mail.log;
        //                   v Dockeru Postfix hostitele zapisuje do datového svazku
        //                   ('path' => '/data/log/mail/mail.log*', postup v manuálu 96.8.3)
        // Vyber jeden dle serveru, kterým aplikace odesílá poštu. Architektura je
        // pluggable — další server = nová třída SmtpLogConnectorInterface zapsaná
        // do SmtpLogAnalyzer::CONNECTORS; tento klíč pak jen přepneš.
        'connector' => 'hmailserver',
        // Glob vzor k log souborům (absolutní cesta). Hvězdička pokryje rotaci po dnech.
        // hMailServer typicky: C:\Program Files (x86)\hMailServer\Logs\hmailserver_*.log
        'path'      => 'C:\\Program Files (x86)\\hMailServer\\Logs\\hmailserver_*.log',
        'max_files' => 60,                           // strop počtu souborů (nejnovější dle data)
        'max_bytes' => 20971520,                     // strop velikosti čteného souboru (20 MB; větší se čte od konce)
        'window_events' => 5000,                     // bez filtru data parsuj od nejnovějšího jen dokud nepřekročíš tolik událostí (výkon u velkých serverů; starší se doberou filtrem data)
    ],

    // Brzda odchozí pošty (H-16). Hosting spravované instalace počítá ZPRÁVY
    // (SMTP transakce), ne příjemce, a obě okna jsou KLOUZAVÁ — půlnoc
    // počítadlo nenuluje. Nad limit odpovídá dočasným odmítnutím, takže
    // zpráva zůstane ve frontě a odejde později; nic se nezahazuje.
    'smtp_rate_limit' => [
        'enabled'                    => null,  // null = zapnuto jen při app.managed; true/false přebije
        'per_hour'                   => 160,   // mez hostingu je 200 — rezerva na souběh procesů
        'per_day'                    => 800,   // mez hostingu je 1000
        'max_recipients_per_message' => 100,   // ⚠️ TVRDÝ strop: nad něj je odmítnutí TRVALÉ a fronta nepomůže. Konfigurace ho smí jen SNÍŽIT.
        'warn_percent'               => 90,    // od kolika % naplnění varovat správce
        'defer_retry_seconds'        => 900,   // záložní odstup, když nejde spočítat, kdy se okno uvolní
        'alert_email'                => '',    // kam upozornit správce; prázdné = jen do logu
        'alert_cooldown_minutes'     => 60,
        'drain_on_cli'               => true,  // vyprazdňovat frontu při běhu cronu (pod webem nikdy)
        'drain_batch'                => 25,
        'log_retention_days'         => 3,     // okno je nejvýš den, delší historie není potřeba
    ],

    'ares' => [
        'api'       => 'https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/ekonomicke-subjekty',
        'cache_ttl' => 86400,                        // 24h cache odpovědí ARES (per IČO)
        'timeout'   => 5,                            // HTTP timeout v sekundách
    ],
    // Sdílená cache veřejných zdrojů pro hosting s mnoha instancemi (kurzy ČNB, ARES).
    // Cachující reverzní proxy dostane požadavek ve tvaru {proxy}/{host}{cesta}?{dotaz},
    // např. http://127.0.0.1:8090/api.cnb.cz/cnbapi/exrates/daily?date=2026-12-16&lang=EN.
    // Když proxy selže (spojení, timeout, HTTP 5xx, 403, prázdná odpověď), aplikace se ve
    // stejném volání zeptá zdroje přímo a proxy na 10 minut vynechá. Ukázka konfigurace
    // nginx: docker/public-data-proxy.nginx.conf.example. ENV: MYINVOICE_PUBLIC_DATA_PROXY.
    'public_data' => [
        'proxy'         => '',                       // základ URL proxy bez lomítka na konci; '' = vypnuto
        'proxy_timeout' => 2,                        // timeout spojení na proxy (s), celý požadavek nejvýš 15 s
    ],
    'vies' => [
        // REST API (preferováno, jednodušší než SOAP). Pattern: /ms/{COUNTRY}/vat/{VAT_NUMBER_BEZ_PREFIXU}
        'rest_api'  => 'https://ec.europa.eu/taxation_customs/vies/rest-api/ms',
        // SOAP fallback pokud REST vypadne
        'wsdl'      => 'http://ec.europa.eu/taxation_customs/vies/services/checkVatService.wsdl',
        'cache_ttl' => 10800,                        // 3h cache odpovědí VIES (per DIČ) — VIES občas vrací false-negative při výpadku, krátká cache omezí dopad
        'timeout'   => 8,
    ],
    'logging' => [
        'level'    => 'info',                        // debug | info | notice | warning | error
        'path'     => __DIR__ . '/log/app.log',
        'max_files'=> 90,                            // rotace: drž posledních N denních souborů
        'slow_query_ms'   => 1000,                   // SQL dotazy delší než N ms → log/slow-query-YYYY-MM-DD.log (0 = vypnuto)
        'slow_query_days' => 14,                     // kolik denních souborů slow logu držet
    ],
    'storage' => [
        'invoices_dir' => __DIR__ . '/storage/invoices',  // vygenerovaná PDF
        'uploads_dir'  => __DIR__ . '/storage/uploads',   // dočasné upload soubory (GPC výpisy, attachementy)
        'backup_dir'   => __DIR__ . '/storage/backup',    // mysqldump zálohy z cron-backup.php
        'sessions_dir' => __DIR__ . '/storage/sessions',  // rezervovaný runtime adresář (browser session jsou v MariaDB)
        'cache_dir'    => __DIR__ . '/storage/cache',     // file cache (ARES/VIES odpovědi, PDF mezikroky)
    ],
    'pdf_signing' => [
        // Platform-level switch pro podpisovou infrastrukturu. Konkrétní certifikáty
        // a TSA se nastavují přes podpisové profily v administraci.
        'enabled'        => true,
        'default_backend'=> 'native',                  // první iterace: pouze native backend nad PdfSigner
        'failure_policy' => 'fallback_unsigned',       // fallback_unsigned | fail_closed | skip_when_unconfigured
        'enabled_outputs'=> [
            'invoices'     => true,
            'work_reports' => true,
        ],
    ],
    'signing' => [
        // Volitelný passphrase file pro podpisové profily s politikou passphrase_file.
        // Soubor může být Docker secret (/run/secrets/...) nebo relativní cesta vůči data dir.
        // Formát INI:
        //   [profile_code]
        //   passphrase=heslo
        'passphrase_file' => '',

        // SEC-04 — administrátorský allowlist hostů pro TSA (RFC 3161 časové razítko).
        // Prázdné pole = allowlist vypnutý, platí jen obecná anti-SSRF pravidla
        // (jen https, jen veřejné IP, bez userinfo/fragmentu, bez redirectů).
        // Vyplněné = TSA URL projde jen při PŘESNÉ shodě hostu (bez wildcardů,
        // subdoména se nepočítá). Kontroluje se při ukládání profilu i před odesláním.
        // Lze zadat i jako string oddělený čárkami/mezerami.
        // Např.: ['freetsa.org', 'tsa.example.org']
        'tsa_allowed_hosts' => [],
    ],

    // Importy z externích služeb.
    'import' => [
        'fakturoid' => [
            // SEC-13 — přesné hosty, ze kterých se smí stáhnout příloha výdaje
            // (URL přílohy určuje Fakturoid, ne my). Vestavěné jsou vždy
            // 'app.fakturoid.cz' a 'files.fakturoid.cz'; tady se jen DOPLŇUJÍ další.
            // Použij, když Fakturoid začne servírovat přílohy z jiného storage hostu
            // (typicky podepsaná S3 URL) — jinak se stahování fail-closed odmítne.
            // Authorization hlavička na doplněné hosty NEODCHÁZÍ (jen na app.fakturoid.cz).
            // Lze zadat i jako string oddělený čárkami/mezerami.
            'attachment_hosts' => [],
        ],
    ],
    'qr' => [
        'czk_constant_symbol' => '0308',             // KS pro CZK platby (0308 = běžný platební styk)
    ],
    'invoices' => [
        // true = v seznamech a souhrnech zahrnout mezi doklady po splatnosti i dnešní.
        // Odeslání upomínky zůstává možné až po dni splatnosti.
        'overdue_includes_today' => false,
        // Web faktura — trvalý veřejný odkaz /invoice/{token} v e-mailu s fakturou
        // a v detailu faktury. false = instalace, na kterou se klient nedostane
        // (server jen v LAN/VPN): odkaz z e-mailu zmizí, tlačítko Web faktura se
        // skryje a veřejné stránky dřív rozeslaných odkazů vrací 404.
        // ENV varianta: MYINVOICE_INVOICE_PUBLIC_LINKS=0
        'public_links' => true,
    ],
    'accounting' => [
        // Výchozí forma účetního zápisu nově založených firem: 'composite' (složený
        // zápis, výchozí) nebo 'single' (jednoduchý zápis po dvojicích MD/Dal od
        // začátku účetnictví). Týká se jen firem založených nebo aktivovaných
        // v podvojném účetnictví po nastavení; stávající firmy se nemění.
        // ENV varianta: MYINVOICE_ACCOUNTING_DEFAULT_ENTRY_FORM=single
        'default_entry_form' => 'composite',
        // Tlačítko „Uložit a zaúčtovat“ v editorech vydané a přijaté faktury (jen pro
        // firmy v podvojném účetnictví a uživatele s právem zaúčtovat). Výchozí je
        // vypnuto; náhled zápisu pod položkami i zaúčtování z detailu dokladu fungují
        // vždy.
        // ENV varianta: MYINVOICE_ACCOUNTING_SAVE_AND_POST=1
        'save_and_post' => false,
    ],
    'export' => [
        // Automatický měsíční export vydaných dokladů do Pohody e-mailem účetní
        // (Prodej → Export, panel Automatický export do Pohody, a úloha
        // cron-scheduled-pohoda-export). Výchozí je vypnuto: panel se nezobrazí,
        // API vrací 404 a cron skončí bez práce. Uložená nastavení firem zůstávají.
        // ENV varianta: MYINVOICE_SCHEDULED_POHODA_EXPORT=1
        'scheduled_pohoda' => false,
    ],
    'pagination' => [
        // Velikost stránky pro tlačítko "Další" v UI seznamech.
        // Min/max hranice (5 / 200) se enforcují v API; mimo rozsah API hodnotu clampuje.
        // invoices_per_page slouží i pro purchase-invoices a admin approvals inbox.
        'invoices_per_page'  => 50,
        'clients_per_page'   => 50,
        'projects_per_page'  => 50,
        'recurring_per_page' => 50,
    ],
    'varsymbol' => [
        // Template pro var. symbol per typ dokladu.
        // Placeholdery:
        //   {YYYY} = rok (4 číslice, např. 2026)
        //   {YY}   = rok (2 číslice, např. 26)
        //   {MM}   = měsíc (2 číslice, 01..12)
        //   {C}    = counter v rámci měsíce + typu, padded podle počtu znaků (CCC = 001..999)
        // Counter se reset na 1 každý měsíc, samostatně per typ dokladu.
        'templates' => [
            'invoice'     => '{YY}{MM}{CCC}',        // např. 2604001
            'proforma'    => '9{YY}{MM}{CCC}',       // např. 92604001 (prefix 9 = záloha)
            'credit_note' => '7{YY}{MM}{CCC}',       // např. 72604001 (prefix 7 = dobropis)
        ],
    ],
    // Ukázková instalace (`demo.enabled`): e-maily účtů, kterým ukázka vydá API token
    // přihlášením heslem (POST /api/v1/auth/password-token), typicky účet pro review
    // mobilní aplikace. Prázdný seznam = výjimka vypnutá. Ostatní zápisy dál blokuje.
    // 'demo' => ['password_token_emails' => ['review@example.com']],

    'pos' => [
        'terminals' => [],
    ],

    // Oddělený mobilní demo účet v běžné instalaci. Vyžaduje jednu testovací
    // firmu, EET Playground a výchozí zařízení. Zapněte v privátním cfg.local.php.
    'app_demo' => [
        'enabled' => false,
        'expected_host' => '',
        'expected_database' => '',
        'user_id' => 0,
        'supplier_id' => 0,
        'email' => '',
        'password' => '', // Veřejné heslo výhradně pro tento samostatný účet.
        'token_create_per_hour' => 60,
    ],
    'rate_limits' => [
        // Limity nad rámec brute_force (ten řeší jen login). Klíč = max požadavků v daném okně.
        'login_per_min_per_ip'      => 10,           // doplněk k brute_force; ochrana proti spamu z 1 IP (i výměna hesla za API token)
        'password_token_failures_per_min' => 60,     // neúspěchy POST /api/v1/auth/password-token ze všech IP dohromady
        'password_token_failures_per_hour_per_account' => 20, // neúspěchy jednoho účtu ze všech IP
        'forgot_per_hour_per_email' => 3,            // POST /auth/forgot-password
        'mutation_per_min_per_user' => 120,          // všechna POST/PUT/PATCH/DELETE (bulk akce + import jobs)
        'read_per_min_per_user'     => 1200,         // GET endpointy (CRM dashboard ~16 paralelně, časté refresh)
        'upload_chunks_per_min_per_user' => 600,     // části velkých záloh (Money S3 po 8 MB), mimo mutation limit
        'ares_per_min_per_user'     => 30,           // proxy na ARES (cachované, ale brzdí abuse)
        'ai_per_5min_per_user'      => 30,           // Anthropic AI extract + inbox scan (BYOK billing protection)
        'setup_per_hour_per_ip'     => 5,            // /setup wizard endpoint
        'approval_per_min_per_ip'   => 30,           // veřejné schvalování výkazu /api/public/approval/* (anon DoS)
        'invoice_public_per_min_per_ip' => 60,       // veřejná web faktura /api/public/invoice/* (anon DoS: náhled + PDF + přílohy)
        'work_report_public_per_min_per_ip' => 60,       // veřejný náhled výkazu práce (anon DoS)
        'work_report_public_post_per_min_per_ip' => 10,  // request-code (ODESÍLÁ e-mail) + verify (brute force OTP)
        'payroll_document_public_per_min_per_ip' => 30,      // zabezpečený odkaz na mzdový dokument (stav + stažení PDF)
        'payroll_document_public_post_per_min_per_ip' => 5,  // request-code (ODESÍLÁ e-mail) + verify; přísnější, za odkazem je výplatní páska
    ],
    'api' => [
        // Plný zápis API tokenem (příznak tokenu `system_write`): token se chová jako
        // přihlášený uživatel ve webovém rozhraní ve všech agendách, včetně zaúčtování,
        // storen, uzávěrek, mezd a SVJ. Platí jen oprávnění uživatele tokenu; přihlášení,
        // MFA, heslo, správa tokenů, licence a správa instance zůstávají tokenu
        // nedostupné a uzavřené ani podané období token nepřebije.
        // Výchozí hodnota je true. Příznak povolte jen tokenu pro integraci, které
        // věříte jako člověku s tímtéž účtem. Hodnota false vrátí i vydané tokeny
        // s příznakem do běžného režimu.
        // Vypnutí přes ENV: MYINVOICE_API_ALLOW_SYSTEM_WRITE_TOKENS=0
        'allow_system_write_tokens' => true,
    ],

    // ── Doručování mzdových dokumentů zaměstnancům ────────────────────────────────
    // Výplatní páska se zaměstnanci NEPOSÍLÁ jako příloha, ale jako zabezpečený
    // odkaz: přílohu nelze vzít zpět, odkaz umí expirovat, jde zneplatnit a jeho
    // převzetí je doložitelné.
    //
    // Doručování je výchozím nastavením povolené. Hodnotou `enabled` => false ho
    // vypnete pro celou instalaci, například při práci s kopií ostrých dat.
    // Odeslání vyžaduje dokončené nastavení mezd, zaměstnavatelskou politiku
    // `delivery_channel = 'employee_portal'` s potvrzeným `delivery_verified_on`,
    // volbu osoby `secure_delivery_channel = 'portal'` a aktivní primární e-mail.
    'payroll' => [
        'secure_delivery' => [
            // 'enabled'                   => false,
            'link_ttl_days'                => 30,     // jak dlouho odkaz žije (1–90)
            'code_ttl_seconds'             => 600,    // platnost jednorázového kódu (60–3600)
            'code_resend_cooldown_seconds' => 60,     // pauza mezi vyžádáními kódu (15–600)
            'max_code_attempts'            => 5,      // chybných pokusů, pak se kód spálí (3–10)
            'session_ttl_seconds'          => 7200,   // ověřená relace; krátká, prohlížeč bývá sdílený (300–43200)
            'max_dispatch_attempts'        => 3,      // pokusů o odeslání, pak fronta položku vzdá (1–10)
        ],
    ],
    'brute_force' => [
        // Progresivní obrana login formuláře. Počítá selhání per (email, IP) v posuvných oknech.
        'captcha_after'   => 5,                      // selhání / 5 min  → vyžadovat CAPTCHA
        'lockout_15m_at'  => 10,                     // selhání / 15 min → lockout 15 min
        'lockout_24h_at'  => 30,                     // selhání / 60 min → lockout 24h
        'window_seconds'  => [300, 900, 3600],       // okna v sekundách: 5 min, 15 min, 60 min
    ],
    'captcha' => [
        'provider'    => 'none',                // 'turnstile' (Cloudflare) | 'none' (vypnout)
        'site_key'    => 'CHANGE-ME',                // public, vkládá se do HTML <div data-sitekey="...">
        'secret_key'  => 'CHANGE-ME',                // server-side verify — NIKDY do frontend bundle
        'verify_url'  => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        'script_url'  => 'https://challenges.cloudflare.com/turnstile/v0/api.js',
        'timeout'     => 5,                          // siteverify HTTP timeout (s)
        'fail_open'   => true,                       // pokud Cloudflare API timeoutuje: true=povolit login, false=odmítnout
        'action'      => 'login',                    // pro Turnstile analytics, lze rozlišit per route
    ],
    'approval' => [
        // Schvalování výkazu zákazníkem přes veřejný odkaz s tokenem.
        'token_ttl_days'        => 30,               // za kolik dní token vyprší (přesměrovat „odeslat znovu" v UI)
        'reminder_after_days'   => 5,                // cron: kolik dní bez reakce → poslat upomínku
        'max_reminders'         => 3,                // max počet upomínek na 1 token, pak přestat
        // BCC dodavateli pro audit — jen globální DEFAULT; per-supplier override
        // (CC/BCC/vypnuto, společný pro žádost i upomínku) je v Nastavení > Dodavatel
        // (supplier.self_copy['approvals'], migrace 0102).
        'cc_supplier_on_approval'          => true,  // BCC dodavateli u první žádosti o schválení (audit)
        'cc_supplier_on_approval_reminder' => true,  // BCC dodavateli u schvalovacích upomínek (audit)
    ],
    'ip_allowlist' => [
        // Volitelný IP firewall na úrovni aplikace (mimo Apache/IIS).
        'enabled' => false,                          // true = blokovat mimo allow seznam
        'mode'    => 'block',                        // 'block' = vrátit 403 | 'log_only' = jen logovat (audit fáze)
        'allow'   => [
            // '127.0.0.1',
            // '192.168.1.0/24',
            // '2001:db8::/56',
        ],
        'apply_to' => 'all',                         // 'all' = celá app | 'admin_only' = jen /admin/* | 'mutations_only' = jen POST/PUT/PATCH/DELETE
        'trusted_proxies' => [                       // CIDR proxy, jejichž X-Forwarded-For je důvěryhodný (Cloudflare ranges atd.)
            // '10.0.0.0/8',
        ],
        'header' => 'X-Forwarded-For',               // hlavička se skutečnou klient IP (přepíše REMOTE_ADDR za trusted proxy)
    ],

    // Parsery bankovních e-mailových avíz se registrují automaticky z kódu
    // (baseline defaults v Config) — v cfg NIC nenastavuj, nové parsery se
    // objeví s update aplikace. Override jen pro speciální případy: hodnota
    // null/false slot vypne, class name vlastní služby (implementující
    // BankEmailNoticeParserInterface) slot nahradí.
    // 'bank_email' => [
    //     'notice_parsers' => [
    //         'csob' => null,                          // vypnutí vestavěného parseru
    //         'mybank' => \My\Custom\BankParser::class, // vlastní parser
    //     ],
    // ],

    'bank_connectors' => [
        // Banky přes aplikaci MyÚčta (ČS a KB+): klíče a certifikát aplikace drží licenční
        // server, firma je nezadává. Výchozí jen pro hostované instance (app.managed).
        // Velká spravovaná instalace mimo hosting ho zapne tady; licenční server ji musí mít
        // zapsanou (BANK_BROKER_INSTALLATIONS), jinak odmítne. U banky jde přepsat zvlášť
        // ('csas' => ['broker' => …], 'kb_plus' => ['broker' => …]); bez výslovného zapnutí
        // u ČS mají přednost klíče provozovatele (csas.platform).
        // 'broker' => true,
        // 'kb_plus' => ['broker' => true],
        'csas' => [
            'sandbox' => false,
            // Klíče aplikace provozovatele registrované u ČS. Když jsou vyplněné, firmy
            // klíče nezadávají a jen udělí souhlas v George Business. redirect_uri je
            // společná návratová adresa (myucto.cz), která návrat předá této instanci.
            // 'platform' => [
            //     'api_key' => '', 'client_id' => '', 'client_secret' => '',
            //     'redirect_uri' => 'https://myucto.cz/oauth/csas/callback',
            // ],
            // Aplikace MyÚčta přes licenční server (viz bank_connectors.broker výše): client_secret
            // zůstává na myucto.cz, api_key si instance stáhne. true = i při klíčích platformy,
            // false = vypnout.
            // 'broker' => false,
            // Souhlas sdílený mezi firmami: vrací-li banka v souhlasu jedné firmy i účty
            // ostatních firem instalace, napojí se přes něj (včetně plateb, pokud je souhlas obsahuje) a ta firma se
            // pro ně stává nosnou. Firma s vlastním souhlasem si ho ponechá. Propojení dělá
            // cron bankovních spojení, ihned `php api/bin/bank-link-sibling-accounts.php --apply`.
            // Výchozí = sdílí každý souhlas; false = nesdílí se; ['supplier_id' => N] = jen firma N.
            // 'shared_consent' => false,
        ],
    ],

    // Auto-import bankovních výpisů (GPC/ABO) z monitorovaného adresáře.
    // Manuální upload přes UI funguje vždy bez ohledu na tuto sekci.
    'bank_import' => [
        'scan_root'      => '',                      // absolutní cesta (např. 'C:/Users/me/FIO/exports'); prázdné = scan vypnutý
        'allowed_exts'   => ['gpc', 'txt'],          // jen tyto přípony se zpracují
        'auto_match'     => true,                    // automatické párování transakcí na faktury podle VS
        'partial_match_tolerance' => 1.00,           // částečná shoda částky: 1.00 = jen přesně, 0.99 = ±1%, 0.0 = jakákoliv částka
    ],

    // Scan adresáře s PDF/ISDOC pro automatický import přijatých faktur.
    // Admin spustí v UI "Nascanovat inbox" → projde rekurzivně inbox_dir, dedup
    // přes SHA-256 (proti purchase_invoices.pdf_hash), z ISDOC vytvoří draft.
    // Plain PDF (bez embedded ISDOC) se ve fázi 1 přeskakují — AI extrakce v fázi 2c je doplní.
    'purchase_invoice' => [
        'inbox_dir'         => '',                   // absolutní cesta (např. 'C:/inetpub/wwwroot/myucto.cz/inbox' nebo '/var/lib/myucto/inbox'); prázdné = scan vypnutý
        // Jen automatický cron: vlastník společného inbox_dir (kladné ID existující firmy).
        // null = nenastaveno: explicitní app.default_supplier_id bez scan_all_suppliers,
        // jinak jediná firma v DB; u více firem firma 1 s varováním. Ruční sken volí firma v UI.
        'cron_supplier_id'  => null,
        'inbox_recursive'   => true,                 // procházet i podadresáře
        // Jen tyto přípony se zpracují (.xml = ISDOC payload bez wrapping PDF).
        // Fotky (jpg/png/webp/heic/…) se před importem převedou na PDF; HEIC vyžaduje Imagick.
        'allowed_exts'      => ['pdf', 'isdoc', 'isdocx', 'xml', 'jpg', 'jpeg', 'png', 'webp', 'heic', 'heif', 'gif', 'bmp'],
        'cloud_inbox' => ['enabled' => false, 'sources' => [], 'microsoft' => [
            'client_id' => '',
            'broker_url' => '',
            'companies' => [],
            'certificate_file' => '',
            'private_key_file' => '',
            'broker_connections' => [],
        ]],
        'move_processed_to' => '',                   // relativní podadresář inboxu (např. 'processed') pro ověřené importy včetně starších, se zachováním podsložek. Prázdné = bez přesunu.
        'archive_storage'   => __DIR__ . '/storage/purchase-invoices', // kam přesouvat originální PDF po importu (mimo webroot)
    ],

    // Cron retention (api/bin/cron-cleanup.php + cron-backup.php)
    // Mzdy — provozní volby mzdového modulu.
    'payroll' => [
        // Hlídač veřejných zdrojů JMHZ (MPSV, ČSSZ, finanční správa) — cron-jmhz-source-monitor.
        // VÝCHOZÍ STAV JE VYPNUTO a je to záměr: hlídač jen hlásí, že se na cizím portálu
        // objevil nový dokument nebo verze číselníku, a zpracovat takový nález umí jen ten,
        // kdo vydává aktualizace aplikace. Do běžné instalace přijdou nové podklady s další
        // verzí, takže by tu úloha denně ťukala na cizí server pro nikoho — a když tam změní
        // tvar odpovědi, svítila by tu červená úloha, se kterou nejde nic udělat.
        'jmhz_source_monitor' => false,
    ],

    'cron' => [
        // Úlohy, které se na téhle instalaci nemají spouštět vůbec — seznam
        // jmen z katalogu (`cron-backup-pdf`, `cron-backup-documents`, …).
        // Dispatcher je přeskočí a v přehledu úloh se ukážou jako vypnuté
        // konfigurací, ne jako zmeškané. Ve spravovaném provozu se tím vypínají
        // zálohy, které si dělá hosting sám.
        'disabled_jobs' => [],

        'cleanup' => [
            'login_attempts_hours' => 24,            // po N hodinách smaž záznamy z login_attempts
            'password_resets_days' => 7,             // po N dnech smaž expirované reset tokeny
            'cache_ttl_days'       => 30,            // po N dnech smaž záznamy v cache (ARES/VIES)
            'pdf_cache_days'       => 90,            // po N dnech smaž generované PDF (regenerují se on-demand)
        ],
        'backup' => [
            'daily_retention_days'   => 30,          // drž denní mysqldump zálohy N dnů
            'monthly_retention_days' => 365,         // drž 1. v měsíci jako "monthly" zálohu N dnů

            // ⚠️ JEDNOTKA JE SOUČÁST NASTAVENÍ. Při 4× denním dumpu (H-25) je
            // „7 dnů" 28 souborů, ale „7 kusů" necelé dva dny. Spravovaná
            // instalace chce to druhé — zálohy si dělá hosting a naše jen
            // ujídají zaplacenou kvótu.
            'retention_profile'        => 'default', // 'default' = 30/365 dnů | 'managed' = 7 KUSŮ / 0
            'retention_mode'           => 'days',    // 'days' = kalendářní dny | 'copies' = počet souborů
            'daily_retention_copies'   => 7,         // platí jen při retention_mode='copies'
            'monthly_retention_copies' => 0,         // 0 = měsíční zálohy nedržet vůbec (NE „drž všechno")

            'output_dir'             => __DIR__ . '/storage/backup', // absolutní cesta! (relativní by se ukotvila k rootu aplikace, ne k CWD cronu)
            'password'               => '',          // volitelné heslo ZIP záloh (DB + PDF + Dokumenty), AES-256. Prázdné = bez šifrování.
                                                     // Rozbalení: 7-Zip / WinRAR / `unzip -P` — Průzkumník Windows AES-256 neumí.
                                                     // Šifruje se obsah souborů; názvy souborů uvnitř ZIPu zůstávají čitelné.
        ],

        // Úklid záloh, logů a dočasných souborů (cron-retention). Ve spravovaném
        // provozu běží vždy; na self-hostu jen po zapnutí, protože naše zálohy
        // tam bývají jediné, které zákazník má. Zpřísňuje retenci záloh výše.
        // ⚠️ 0 = tuhle kategorii NEUKLÍZET (ne „nedrž nic").
        'retention' => [
            'enabled'           => false, // self-host: true = úklid zapnutý
            'db_days'           => 7,     // dumpy databáze nejvýš N dnů zpět
            'db_keep_all_hours' => 48,    // ... z toho posledních N hodin všechny, starší jen poslední dump dne
            'snapshot_copies'   => 3,     // PDF, Dokumenty, Mzdy: N posledních plných snímků od každého
            'log_days'          => 14,    // log/*.log a log/cron/*.log starší N dnů
            'log_max_mb'        => 20,    // log nad N MB (nerotovaný) se zkrátí na poslední desetinu
            'tmp_hours'         => 48,    // storage/tmp, support balíčky, mPDF temp, rozdělané dumpy
            'twig_cache_days'   => 30,    // zkompilované Twig šablony PDF (po smazání se zkompilují znovu)
            // Archivy kompletního exportu se mažou po vlastní platnosti export.instance.ttl_days.
        ],
    ],
];
