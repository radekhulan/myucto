<?php

declare(strict_types=1);

namespace MyInvoice;

use DI\ContainerBuilder;
use MyInvoice\Infrastructure\Cache\RedisFactory;
use MyInvoice\Infrastructure\Cache\RedisProbe;
use MyInvoice\Infrastructure\Clock\UtcClock;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\ApiRequestLogMiddleware;
use MyInvoice\Middleware\ApiScopeMiddleware;
use MyInvoice\Middleware\ApiVersionRewriteMiddleware;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\DomainLoginSessionMiddleware;
use MyInvoice\Middleware\CsrfMiddleware;
use MyInvoice\Middleware\DemoReadOnlyMiddleware;
use MyInvoice\Middleware\FirstRunLockMiddleware;
use MyInvoice\Middleware\IpAllowlistMiddleware;
use MyInvoice\Middleware\LicenseMiddleware;
use MyInvoice\Middleware\MaintenanceModeMiddleware;
use MyInvoice\Middleware\RateLimitMiddleware;
use MyInvoice\Middleware\PermissionMiddleware;
use MyInvoice\Middleware\RequireMfaMiddleware;
use MyInvoice\Middleware\SessionLockMiddleware;
use MyInvoice\Middleware\StorageQuotaReadOnlyMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Middleware\WebAuthnBodyLimitMiddleware;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Auth\PasskeyService;
use MyInvoice\Service\Auth\PepperPolicy;
use MyInvoice\Service\Auth\DatabaseSecurityClock;
use MyInvoice\Service\Auth\SecurityClock;
use MyInvoice\Service\Auth\WebAuthnConfigProvider;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Logger;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;

final class Bootstrap
{
    public static function rootDir(): string
    {
        return dirname(__DIR__, 2);
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * Postaví JEN DI kontejner — bez rout a bez middleware.
     *
     * Tohle je vstupní bod pro CLI (api/bin/cron-*.php, workery, backfilly).
     * `buildApp()` registruje 586 rout a instancuje 14 middleware, což je pro
     * skript spouštěný z cronu čistá režie: rozdíl je ~220 vs ~100 načtených
     * souborů na jeden běh. Při frekvenci „každou minutu" × počet tenantů to
     * přestává být kosmetika.
     *
     * Definice služeb jsou tady, ne v buildApp(), aby obě cesty (web i CLI)
     * dostaly bit po bitu stejný kontejner — jinak by se konfigurace časem
     * rozešla a chyba by se projevila jen v jedné z nich.
     */
    public static function buildContainer(): ContainerInterface
    {
        $rootDir = self::rootDir();
        $config  = Config::load($rootDir);

        // Bezpečnostní guard: v produkci pepper musí být nastavený a skutečně tajný
        // (jinak hesla nemají druhotnou ochranu a HKDF fallback šifruje veřejným klíčem).
        $env    = (string) $config->get('app.env', 'production');
        $pepper = (string) $config->get('app.pepper', '');
        if ($env === 'production') {
            $pepperProblem = PepperPolicy::productionProblem($pepper);
            if ($pepperProblem !== null) {
                throw new \RuntimeException($pepperProblem);
            }
        }

        date_default_timezone_set((string) $config->get('app.timezone', 'Europe/Prague'));

        // Schvalovatel dodaných mzdových legislativních sad = provozovatel TÉHLE
        // instalace. Sada se sestavuje statickou tovární metodou volanou i mimo
        // kontejner (CLI, fixtury), takže se hodnota předává jednou tady a dál se
        // čte staticky; bez tohohle volání platí ENV a pak výchozí hodnota.
        \MyInvoice\Service\Payroll\Ruleset\VendorRulesetApprover::configure(
            self::stringOrNull($config->get(
                \MyInvoice\Service\Payroll\Ruleset\VendorRulesetApprover::CONFIG_KEY,
            )),
        );

        // PHP error log → log/php-errors.log (jinak by warnings/notices padaly do
        // system php_errors.log, který je mimo repo). Display_errors v dev=on, prod=off.
        // Pokud je nastaven MYINVOICE_DATA_DIR, ukládáme i tento log do data_dir
        // (drží všechen state pod jediným perzistentním volume).
        $logDir = ($config->dataDir() ?? $rootDir) . '/log';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        ini_set('log_errors', '1');
        ini_set('error_log', $logDir . '/php-errors.log');
        // NIKDY display_errors=on pro API endpoints — JSON response by byla kontaminována
        // deprecation/notice warningy (typicky vendor 3rd-party kód). Logujeme do souboru.
        // Dev env: warnings se objeví v log/php-errors.log + log/app-YYYY-MM-DD.log.
        ini_set('display_errors', '0');
        // Reporting: E_ALL minus E_DEPRECATED (PHP 8.5 deprecates older patterns ve vendoru,
        // které nemůžeme fixnout — nechceme je v error log spamovat).
        error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

        $builder = new ContainerBuilder();
        $builder->useAttributes(false);
        $builder->addDefinitions([
            Config::class => $config,
            // Aplikační hodiny zůstávají v `app.timezone` (Europe/Prague) — účetní kód
            // (odpisy, období) porovnává kalendářní datum, a UTC by ho mezi půlnocí
            // a 2:00 posunul o den zpět. Autentizace na tom nestojí: bezpečnostní časy
            // bere SecurityClock z databáze a zbytek se normalizuje na UTC explicitně.
            ClockInterface::class => fn () => new \Symfony\Component\Clock\NativeClock(),
            \MyInvoice\Repository\AccountingPeriodRepository::class => fn (ContainerInterface $c) => new \MyInvoice\Repository\AccountingPeriodRepository(
                $c->get(Connection::class),
                $c->get(ClockInterface::class),
            ),
            SecurityClock::class => fn () => new DatabaseSecurityClock(),
            // Limit souběžných relací a licenční brána tokenů jsou v konstruktoru
            // volitelné (přímo sestavené testy je nepotřebují), a PHP-DI volitelný
            // parametr nevyplní. Proto explicitní bindy, jinak by v provozu chyběly.
            \MyInvoice\Service\Auth\SessionManager::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Auth\SessionManager(
                $c->get(Connection::class),
                $c->get(Config::class),
                $c->get(SecurityClock::class),
                $c->get(\MyInvoice\Service\License\SessionConcurrencyPolicy::class),
            ),
            \MyInvoice\Service\Auth\ApiTokenService::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Auth\ApiTokenService(
                $c->get(Connection::class),
                $c->get(\MyInvoice\Infrastructure\Cache\RedisFactory::class),
                $c->get(\MyInvoice\Service\License\LicenseCapacityGate::class),
                $c->get(Config::class),
            ),

            LoggerInterface::class => function (ContainerInterface $c) use ($config): LoggerInterface {
                $logger = new Logger('myinvoice');
                $path   = (string) $config->get('logging.path');
                $level  = self::resolveLogLevel((string) $config->get('logging.level', 'info'));
                $maxFiles = (int) $config->get('logging.max_files', 90);
                if (!is_dir(dirname($path))) {
                    @mkdir(dirname($path), 0755, true);
                }
                $logger->pushHandler(new RotatingFileHandler($path, $maxFiles, $level));
                return $logger;
            },

            ResponseFactory::class => fn () => new ResponseFactory(),
            Connection::class      => fn (ContainerInterface $c) => new Connection(
                $c->get(Config::class),
                $c->get(LoggerInterface::class),
                $c->get(\MyInvoice\Infrastructure\Database\SlowQueryLog::class),
            ),
            // Vlastní denní soubor vedle app logu (slow-query-YYYY-MM-DD.log), ne app log:
            // ten se drží 90 dní a pomalé dotazy by v něm zapadly mezi ostatní záznamy.
            \MyInvoice\Infrastructure\Database\SlowQueryLog::class => function () use ($config): \MyInvoice\Infrastructure\Database\SlowQueryLog {
                $thresholdMs = (int) $config->get('logging.slow_query_ms', 1000);
                if ($thresholdMs <= 0) {
                    return new \MyInvoice\Infrastructure\Database\SlowQueryLog(new \Psr\Log\NullLogger(), 0);
                }
                $path = dirname((string) $config->get('logging.path')) . '/slow-query.log';
                $logger = new Logger('slowquery');
                $logger->pushHandler(new RotatingFileHandler($path, max(1, (int) $config->get('logging.slow_query_days', 14)), \Monolog\Level::Warning));
                return new \MyInvoice\Infrastructure\Database\SlowQueryLog($logger, $thresholdMs);
            },
            \MyInvoice\Repository\IntrastatDataSource::class => fn (ContainerInterface $c) =>
                $c->get(\MyInvoice\Repository\IntrastatRepository::class),
            \MyInvoice\Service\Eshop\Import\CatalogMediaFetcher::class => fn (ContainerInterface $c) =>
                new \MyInvoice\Service\Eshop\Import\GuardedCatalogMediaFetcher(
                    $c->get(\MyInvoice\Service\Http\OutboundUrlGuard::class),
                ),
            \MyInvoice\Service\Stock\SalesOrderLineExpander::class => fn (ContainerInterface $c) =>
                $c->get(\MyInvoice\Service\Stock\ProductSetSalesOrderLineExpander::class),
            \MyInvoice\Service\Payroll\Document\AnnualTaxCertificateGenerator::class =>
                fn (ContainerInterface $c) => $c->get(
                    \MyInvoice\Service\Payroll\Document\AnnualTaxCertificateService::class,
                ),
            \MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementPerformer::class =>
                fn (ContainerInterface $c) => $c->get(
                    \MyInvoice\Service\Payroll\AnnualSettlement\AnnualTaxSettlementService::class,
                ),
            \MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzProtocolSignatureVerifierInterface::class =>
                fn (ContainerInterface $c) => $c->get(
                    \MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzProtocolSignatureVerifier::class,
                ),
            \MyInvoice\Service\Eet\Transport\EetTransportInterface::class =>
                fn () => new \MyInvoice\Service\Eet\Transport\SoapEetTransport(),
            \MyInvoice\Service\Eet\EetCredentialProvider::class =>
                fn (ContainerInterface $c) => $c->get(\MyInvoice\Service\Eet\EetCertificateVault::class),
            \MyInvoice\Service\Submission\SubmissionInboxMessageProcessor::class =>
                fn (ContainerInterface $c) => $c->get(
                    \MyInvoice\Service\Submission\CompositeSubmissionInboxMessageProcessor::class,
                ),
            // Zpracování protokolu z došlé zprávy je NEPOVINNÝ parametr služby,
            // protože testy si ji staví bez něj. Autowiring ale nepovinné
            // parametry nedoplňuje — nechá výchozí `null` — takže se celá
            // automatika po vyzvednutí schránky tiše nespouštěla. Musí se proto
            // předat výslovně.
            \MyInvoice\Service\Submission\SubmissionInboxService::class =>
                \DI\autowire()->constructorParameter(
                    'messageProcessor',
                    \DI\get(\MyInvoice\Service\Submission\SubmissionInboxMessageProcessor::class),
                )->constructorParameter(
                    'categories',
                    \DI\get(\MyInvoice\Service\Submission\SubmissionInboxCategoryService::class),
                ),
            // Promítnutí odeslaného daňového podání do `tax_submissions` je nepovinný
            // parametr (testy si služby staví bez něj), takže ho autowiring nedoplní.
            \MyInvoice\Service\Submission\SubmissionOutboxService::class =>
                \DI\autowire()->constructorParameter(
                    'taxProjection',
                    \DI\get(\MyInvoice\Service\Epo\Isds\TaxSubmissionDispatchProjection::class),
                ),
            \MyInvoice\Service\Submission\Channel\Isds\Gateway\IsdsGatewayDispatchService::class =>
                \DI\autowire()->constructorParameter(
                    'taxProjection',
                    \DI\get(\MyInvoice\Service\Epo\Isds\TaxSubmissionDispatchProjection::class),
                ),
            \MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalNotifier::class =>
                \DI\get(\MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalMailer::class),
            // Roční soubory ČNB: produkce stahuje z webu ČNB, pod PHPUnitem žádná síť (test, který
            // kurzy potřebuje, podstrčí vlastní zdroj). MYINVOICE_CNB_OFFLINE=1 vypne síť i CLI
            // skriptům (test podprocesu, instalace bez odchozího provozu). Konfigurace (demo bez
            // odchozího provozu) je nepovinný parametr, autowiring ho nedoplní.
            \MyInvoice\Service\Currency\CnbYearRateSource::class => defined('PHPUNIT_COMPOSER_INSTALL') || getenv('MYINVOICE_CNB_OFFLINE') === '1'
                ? \DI\get(\MyInvoice\Service\Currency\CnbOfflineYearRateSource::class)
                : \DI\get(\MyInvoice\Service\Currency\CnbHttpYearRateSource::class),
            // Sdílená cache veřejných zdrojů (public_data.proxy) je nepovinný parametr klientů
            // ČNB a ARES (testy si je staví bez ní), autowiring ho nedoplní.
            \MyInvoice\Service\Currency\CnbHttp::class =>
                \DI\autowire()->constructorParameter('proxy', \DI\get(\MyInvoice\Service\PublicData\PublicDataProxy::class)),
            \MyInvoice\Service\Ares\AresClient::class =>
                \DI\autowire()->constructorParameter('proxy', \DI\get(\MyInvoice\Service\PublicData\PublicDataProxy::class)),
            \MyInvoice\Service\Currency\CnbRateHistory::class =>
                \DI\autowire()->constructorParameter('config', \DI\get(\MyInvoice\Infrastructure\Config\Config::class)),
            \MyInvoice\Action\PurchaseInvoice\PaymentQrAction::class => \DI\autowire()->constructorParameter(
                'approvals', \DI\get(\MyInvoice\Service\PurchaseInvoice\Approval\PurchaseInvoiceApprovalService::class),
            ),
            // PDF přijatého dokladu pro jeho schvalovatele (F6) — nepovinné kvůli
            // testům, které middleware staví ručně.
            \MyInvoice\Middleware\PermissionMiddleware::class =>
                \DI\autowire()->constructorParameter(
                    'purchaseApprovals',
                    \DI\get(\MyInvoice\Repository\PurchaseInvoiceApprovalRepository::class),
                )->constructorParameter(
                    'frameworkScope',
                    \DI\get(\MyInvoice\Security\FrameworkScopePolicy::class),
                ),
            // Historie podání předchozím programem je nepovinná kvůli testům mostu;
            // bez výslovného předání by kontrola duplicitního řádného hlášení neběžela.
            \MyInvoice\Service\Payroll\Submission\Jmhz\JmhzScenario1XmlDryRunService::class =>
                \DI\autowire()->constructorParameter('people', \DI\get(\MyInvoice\Repository\Payroll\PayrollPeopleRepository::class)),
            \MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSubmissionBridgeService::class =>
                \DI\autowire()->constructorParameter(
                    'external',
                    \DI\get(\MyInvoice\Service\Payroll\Import\Jmhz\JmhzExternalSubmissionStore::class),
                )->constructorParameter(
                    'registrationSettlement',
                    \DI\get(\MyInvoice\Service\Payroll\Submission\Registration\PayrollRegistrationChangeSettlement::class),
                )->constructorParameter(
                    'people',
                    \DI\get(\MyInvoice\Repository\Payroll\PayrollPeopleRepository::class),
                )->constructorParameter(
                    'frozenSource',
                    \DI\get(\MyInvoice\Service\Payroll\Submission\Jmhz\JmhzFrozenSourceAdvisor::class),
                ),
            \MyInvoice\Service\Payroll\Submission\Jmhz\JmhzDeferralService::class =>
                \DI\autowire()->constructorParameter(
                    'settlement',
                    \DI\get(\MyInvoice\Service\Payroll\Submission\Registration\PayrollRegistrationChangeSettlement::class),
                ),
            // Nepodané hlášení JMHZ za převzatý měsíc (Q15-17) — nepovinné kvůli
            // jednotkovým testům přehledů, v aplikaci se předává výslovně.
            \MyInvoice\Service\Payroll\Submission\PayrollMonthlyChecklistService::class =>
                \DI\autowire()->constructorParameter(
                    'predecessorGaps',
                    \DI\get(\MyInvoice\Service\Payroll\Submission\Jmhz\JmhzPredecessorGapService::class),
                )->constructorParameter(
                    'awaitingRuns',
                    \DI\get(\MyInvoice\Service\Payroll\Submission\PayrollAwaitingRunDutyService::class),
                )->constructorParameter(
                    'signingProfiles',
                    \DI\get(\MyInvoice\Repository\Payroll\PayrollSigningProfileRepository::class),
                )->constructorParameter(
                    'jmhzGate',
                    \DI\get(\MyInvoice\Service\Payroll\Submission\Jmhz\JmhzPreparationGate::class),
                )->constructorParameter(
                    'historicalPeriods',
                    \DI\get(\MyInvoice\Service\Payroll\PayrollHistoricalPeriodService::class),
                )->constructorParameter(
                    'healthNotifications',
                    \DI\get(\MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceSubmissionService::class),
                )->constructorParameter(
                    'subjects',
                    \DI\get(\MyInvoice\Service\Payroll\Submission\PayrollObligationSubjectResolver::class),
                ),
            \MyInvoice\Service\Payroll\Submission\Sickness\SicknessCaseFromAbsenceService::class =>
                \DI\autowire()->constructorParameter(
                    'sicknessEvents',
                    \DI\get(\MyInvoice\Repository\Payroll\PayrollSicknessRepository::class),
                ),
            \MyInvoice\Service\Payroll\Submission\PayrollSubmissionInboxService::class =>
                \DI\autowire()->constructorParameter(
                    'historicalPeriods',
                    \DI\get(\MyInvoice\Service\Payroll\PayrollHistoricalPeriodService::class),
                ),
            \MyInvoice\Service\Payroll\Deadline\PayrollDeadlineOverviewService::class =>
                \DI\autowire()->constructorParameter(
                    'predecessorGaps',
                    \DI\get(\MyInvoice\Service\Payroll\Submission\Jmhz\JmhzPredecessorGapService::class),
                )->constructorParameter(
                    'awaitingRuns',
                    \DI\get(\MyInvoice\Service\Payroll\Submission\PayrollAwaitingRunDutyService::class),
                )->constructorParameter(
                    'agendaDuties',
                    \DI\get(\MyInvoice\Service\Payroll\Submission\PayrollMonthlyAgendaDutyService::class),
                )->constructorParameter(
                    'historicalPeriods',
                    \DI\get(\MyInvoice\Service\Payroll\PayrollHistoricalPeriodService::class),
                )->constructorParameter(
                    'healthNotifications',
                    \DI\get(\MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceSubmissionService::class),
                )->constructorParameter(
                    'checklistCoverage',
                    \DI\get(\MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthBulkNotificationChecklistCoverage::class),
                )->constructorParameter(
                    'healthFacts',
                    \DI\get(\MyInvoice\Repository\Payroll\PayrollHealthNotificationRepository::class),
                ),
            \MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthBulkNotificationChecklistCoverage::class =>
                fn (ContainerInterface $c) => new \MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthBulkNotificationChecklistCoverage(
                    $c->get(\MyInvoice\Infrastructure\Database\Connection::class),
                    static fn () => $c->get(\MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceSubmissionService::class),
                ),
            // Karta vztahu: oznámení pojišťovně pokryté hromadným oznámením.
            \MyInvoice\Repository\Payroll\PayrollEmploymentRepository::class =>
                \DI\autowire()->constructorParameter(
                    'healthChecklistCoverage',
                    \DI\get(\MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthBulkNotificationChecklistCoverage::class),
                ),
            \MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthOfficialFormProvider::class =>
                fn (ContainerInterface $c) => $c->get(
                    \MyInvoice\Service\Payroll\Submission\HealthInsurance\CachedHealthOfficialFormProvider::class,
                ),
            \MyInvoice\Service\Payroll\Garnishment\EnforcementCaseSource::class =>
                fn (ContainerInterface $c) => $c->get(
                    \MyInvoice\Repository\Payroll\PayrollEnforcementRepository::class,
                ),
            \MyInvoice\Service\Payroll\Garnishment\PayrollGarnishmentSnapshotWriter::class =>
                fn (ContainerInterface $c) => $c->get(
                    \MyInvoice\Repository\Payroll\PayrollEnforcementRepository::class,
                ),
            \MyInvoice\Service\Payroll\Garnishment\PayrollGarnishmentPort::class =>
                fn (ContainerInterface $c) => $c->get(
                    \MyInvoice\Service\Payroll\Garnishment\RepositoryPayrollGarnishmentPort::class,
                ),
            // Noční detekce hlásitelných změn v registru pojištěnců
            // (cron-payroll-registration-changes). Obě rozhraní míří na tutéž
            // implementaci, jakou volá karta zaměstnance i tlačítko ve frontě
            // podání — druhá cesta k detekci vzniknout nesmí, jinak by se
            // výsledek lišil podle toho, kdo ji spustil.
            \MyInvoice\Service\Payroll\Submission\Registration\Change\PayrollRegistrationChangeSweeper::class =>
                fn (ContainerInterface $c) => $c->get(
                    \MyInvoice\Service\Payroll\Submission\Registration\Change\PayrollRegistrationChangeDetectionService::class,
                ),
            \MyInvoice\Service\Payroll\Submission\Registration\Change\PayrollRegistrationSweepTargets::class =>
                fn (ContainerInterface $c) => $c->get(
                    \MyInvoice\Repository\Payroll\PayrollModuleStateRepository::class,
                ),
            \MyInvoice\Action\Payroll\PayrollEmploymentAction::class =>
                \DI\autowire()->constructorParameter(
                    'rulesets',
                    \DI\get(\MyInvoice\Service\Payroll\Ruleset\PayrollRulesetProvider::class),
                ),
            // Runtime registry = ověřený default z kódu (CzechPayrollRulesets2026)
            // sloučený s DB overridem z administrace (migrace 1306), stejně jako
            // u ročních daňových konstant. Bez tohohle bindu by „aktivace" rulesetu
            // znamenala nasazení nové verze aplikace. Registry při nekonzistentním
            // overridu degraduje zpět na default, ne na výjimku.
            \MyInvoice\Service\Payroll\Ruleset\PayrollRulesetProvider::class =>
                fn (ContainerInterface $c) => $c
                    ->get(\MyInvoice\Service\Payroll\Ruleset\PayrollRulesetRegistry::class)
                    ->provider(),
            \MyInvoice\Repository\Payroll\PayrollEmployerPolicyRepository::class =>
                fn (ContainerInterface $c) =>
                    new \MyInvoice\Repository\Payroll\PayrollEmployerPolicyRepository(
                        $c->get(Connection::class),
                        $c->get(
                            \MyInvoice\Repository\Payroll\PayrollEmployerPolicyDeletionRepository::class,
                        ),
                    ),
            \MyInvoice\Service\Payroll\Settings\PayrollEmployerPolicyService::class =>
                fn (ContainerInterface $c) =>
                    new \MyInvoice\Service\Payroll\Settings\PayrollEmployerPolicyService(
                        $c->get(
                            \MyInvoice\Repository\Payroll\PayrollEmployerPolicyRepository::class,
                        ),
                        $c->get(\MyInvoice\Repository\Payroll\PayrollComponentRepository::class),
                    ),
            \MyInvoice\Service\Payroll\Settings\PayrollSetupFeaturesResolver::class =>
                fn (ContainerInterface $c) =>
                    new \MyInvoice\Service\Payroll\Settings\PayrollSetupFeaturesResolver(
                        $c->get(Connection::class),
                        $c->get(
                            \MyInvoice\Repository\Payroll\PayrollEmployerPolicyRepository::class,
                        ),
                        $c->get(\MyInvoice\Service\Payroll\SupportMatrix::class),
                    ),
            \MyInvoice\Service\Payroll\Settings\PayrollSetupCheckService::class =>
                fn (ContainerInterface $c) =>
                    new \MyInvoice\Service\Payroll\Settings\PayrollSetupCheckService(
                        $c->get(Connection::class),
                        $c->get(
                            \MyInvoice\Repository\Payroll\PayrollEmployerPolicyRepository::class,
                        ),
                    ),
            \MyInvoice\Service\Payroll\Run\PayrollRunSnapshotBuilder::class =>
                fn (ContainerInterface $c) => new \MyInvoice\Service\Payroll\Run\PayrollRunSnapshotBuilder(
                    $c->get(Connection::class),
                    $c->get(\MyInvoice\Service\Payroll\Ruleset\PayrollRulesetProvider::class),
                    $c->get(
                        \MyInvoice\Service\Payroll\Garnishment\EnforcementCaseSource::class,
                    ),
                    $c->get(
                        \MyInvoice\Repository\Payroll\PayrollPersonStatutoryEvidenceRepository::class,
                    ),
                    $c->get(
                        \MyInvoice\Service\Payroll\Run\PayrollStatutoryPeriodResolver::class,
                    ),
                    $c->get(
                        \MyInvoice\Repository\Payroll\PayrollStatutoryAccumulatorRepository::class,
                    ),
                    $c->get(
                        \MyInvoice\Repository\Payroll\PayrollEmployerSettingsRepository::class,
                    ),
                    $c->get(
                        \MyInvoice\Repository\Payroll\PayrollEmployerPolicyRepository::class,
                    ),
                    $c->get(
                        \MyInvoice\Service\Payroll\Submission\Jmhz\JmhzExternalCodebookCatalog::class,
                    ),
                    // Volitelné class-parametry PHP-DI neautowiruje — bez tohohle
                    // bindu by se limity § 93 tiše nehlídaly vůbec.
                    $c->get(
                        \MyInvoice\Service\Payroll\Time\Overtime\PayrollOvertimeLimitService::class,
                    ),
                    $c->get(
                        \MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthBulkNotificationChecklistCoverage::class,
                    ),
                    $c->get(\MyInvoice\Service\Payroll\Run\PayrollRunBaseWageProration::class),
                ),
            \MyInvoice\Service\Payroll\Time\Overtime\OvertimeLimitRules::class =>
                fn (ContainerInterface $c) =>
                    new \MyInvoice\Service\Payroll\Time\Overtime\OvertimeLimitRules(
                        $c->get(\MyInvoice\Service\Payroll\Ruleset\PayrollRulesetProvider::class),
                    ),
            \MyInvoice\Service\Payroll\Time\Overtime\PayrollOvertimeLimitService::class =>
                fn (ContainerInterface $c) =>
                    new \MyInvoice\Service\Payroll\Time\Overtime\PayrollOvertimeLimitService(
                        $c->get(\MyInvoice\Repository\Payroll\PayrollOvertimeRepository::class),
                        $c->get(
                            \MyInvoice\Service\Payroll\Time\Overtime\OvertimeLimitRules::class,
                        ),
                    ),
            // Katalog kontrol se načítá z připnutého manifestu a ověřuje otisk
            // zdrojového XLSX, což je na každý požadavek zbytečně drahé —
            // kontejner ho proto drží jako singleton.
            \MyInvoice\Service\Payroll\Submission\Jmhz\JmhzScenario1ControlValidator::class =>
                static fn (ContainerInterface $c): \MyInvoice\Service\Payroll\Submission\Jmhz\JmhzScenario1ControlValidator
                    => \MyInvoice\Service\Payroll\Submission\Jmhz\JmhzScenario1ControlValidator::create(
                        $c->get(\MyInvoice\Service\Payroll\Ruleset\PayrollRulesetProvider::class),
                    ),
            // Volitelný class-parametr PHP-DI neautowiruje — bez tohohle bindu
            // by se doplatek z ročního zúčtování do mzdového běhu nikdy
            // nedostal a přeplatek by se zaměstnanci nevrátil.
            \MyInvoice\Service\Payroll\Run\PayrollRunStatutoryCalculationService::class =>
                fn (ContainerInterface $c) =>
                    new \MyInvoice\Service\Payroll\Run\PayrollRunStatutoryCalculationService(
                        $c->get(\MyInvoice\Service\Payroll\Ruleset\PayrollRulesetProvider::class),
                        $c->get(
                            \MyInvoice\Service\Payroll\Run\PayrollRunStatutoryInputAssembler::class,
                        ),
                        $c->get(
                            \MyInvoice\Service\Payroll\Run\PayrollRunStatutoryResultPersister::class,
                        ),
                        $c->get(
                            \MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementPayoutService::class,
                        ),
                    ),
            \MyInvoice\Service\Payroll\Run\PayrollRunCalculationPipeline::class =>
                fn (ContainerInterface $c) => new \MyInvoice\Service\Payroll\Run\PayrollRunCalculationPipeline(
                    $c->get(\MyInvoice\Service\Payroll\Run\PayrollRunCalculator::class),
                    $c->get(\MyInvoice\Service\Payroll\Run\PayrollRunGarnishmentProcessor::class),
                    $c->get(
                        \MyInvoice\Service\Payroll\Run\PayrollRunStatutoryCalculationService::class,
                    ),
                    $c->get(
                        \MyInvoice\Service\Payroll\Run\PayrollRunStatutoryAccumulatorApprover::class,
                    ),
                    $c->get(
                        \MyInvoice\Service\Payroll\Run\PayrollRunDeductionLedgerApprover::class,
                    ),
                    $c->get(
                        \MyInvoice\Service\Payroll\RiskySavings\PayrollRiskySavingsApprover::class,
                    ),
                ),
            \MyInvoice\Service\Payroll\Run\PayrollRunCommandService::class =>
                fn (ContainerInterface $c) => new \MyInvoice\Service\Payroll\Run\PayrollRunCommandService(
                    $c->get(Connection::class),
                    $c->get(\MyInvoice\Repository\Payroll\PayrollRunRepository::class),
                    $c->get(\MyInvoice\Service\Payroll\Run\PayrollRunSnapshotBuilder::class),
                    $c->get(\MyInvoice\Service\Payroll\Run\PayrollRunCalculationPipeline::class),
                    $c->get(\MyInvoice\Service\Payroll\Run\PayrollRunWorkflow::class),
                    $c->get(\MyInvoice\Service\Payroll\PayrollPeriodOwnershipService::class),
                    $c->get(
                        \MyInvoice\Service\Payroll\Posting\PayrollApprovedRevisionPostingService::class,
                    ),
                    $c->get(
                        \MyInvoice\Service\Payroll\Document\ApprovedRevisionPayslipBatchService::class,
                    ),
                    $c->get(
                        \MyInvoice\Service\Payroll\ControlTotals\PayrollControlTotalsService::class,
                    ),
                    // Volitelné class-parametry PHP-DI neautowiruje — bez
                    // explicitního bindu by mzdový běh neuměl `prepare_payments`,
                    // `mark_paid` ani překlopení modulu do `active`.
                    $c->get(
                        \MyInvoice\Service\Payroll\Run\PayrollRunPaymentPreparationService::class,
                    ),
                    $c->get(
                        \MyInvoice\Service\Payroll\Run\PayrollRunPaymentSettlementService::class,
                    ),
                    $c->get(
                        \MyInvoice\Service\Payroll\PayrollModuleActivationService::class,
                    ),
                    $c->get(
                        \MyInvoice\Service\Payroll\Document\PayrollDocumentBatchQueueService::class,
                    ),
                    $c->get(\MyInvoice\Service\Payroll\PayrollHourlyWageMaterializer::class),
                ),
            // Překlopení běhu do `paid` ze skutečnosti v platebním ledgeru.
            // Volitelné parametry výš PHP-DI neautowiruje, tady je jen
            // explicitní bind kvůli konzistenci s okolím.
            \MyInvoice\Service\Payroll\Run\PayrollRunAutoSettlementService::class =>
                fn (ContainerInterface $c) => new \MyInvoice\Service\Payroll\Run\PayrollRunAutoSettlementService(
                    $c->get(Connection::class),
                    $c->get(\MyInvoice\Repository\Payroll\PayrollRunRepository::class),
                    $c->get(
                        \MyInvoice\Service\Payroll\Run\PayrollRunPaymentSettlementService::class,
                    ),
                    $c->get(\MyInvoice\Service\Payroll\Run\PayrollRunCommandService::class),
                ),
            // Identifikace software jde do datové věty JMHZ a ČSSZ ji porovnává
            // s obálkou. Verze se čte ze souboru VERSION, aby v protokolu
            // seděla se skutečně nasazeným buildem — natvrdo zapsaná verze
            // znemožní dohledat, která zpráva odkud pochází.
            \MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzSoftwareIdentification::class
                => function () use ($rootDir): \MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzSoftwareIdentification {
                    $versionFile = $rootDir . DIRECTORY_SEPARATOR . 'VERSION';
                    $version = is_file($versionFile)
                        ? trim((string) @file_get_contents($versionFile))
                        : '';

                    return new \MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzSoftwareIdentification(
                        'MyÚčto.cz',
                        $version === '' ? '0.0.0' : $version,
                    );
                },
            \MyInvoice\Service\Payroll\Submission\PayrollSubmissionService::class
                => fn (ContainerInterface $c) => new \MyInvoice\Service\Payroll\Submission\PayrollSubmissionService(
                    $c->get(\MyInvoice\Repository\Payroll\PayrollSubmissionRepository::class),
                    $c->get(\MyInvoice\Service\Payroll\Submission\PayrollSubmissionStateMachine::class),
                    $c->get(\MyInvoice\Service\Auth\SecretEncryption::class),
                    $c->get(ClockInterface::class),
                    $c->get(\MyInvoice\Service\Payroll\Submission\Registration\PayrollRegistrationReceiptIdentityService::class),
                    $c->get(\MyInvoice\Service\Payroll\Submission\Jmhz\JmhzReceiptIdentityService::class),
                    $c->get(\MyInvoice\Repository\Payroll\PayrollSubmissionManualAcceptanceRepository::class),
                ),
            \MyInvoice\Service\Payroll\Submission\Jmhz\JmhzContentCorrectionSubmissionService::class =>
                \DI\autowire()->constructorParameter(
                    'externalRoots',
                    \DI\get(\MyInvoice\Repository\Payroll\JmhzExternalRootRepository::class),
                ),
            // Ruční potvrzení přijetí je u resolveru volitelné (testy ho staví
            // bez něj); autowiring by volitelný parametr nevyplnil spolehlivě.
            \MyInvoice\Service\Payroll\Submission\Jmhz\JmhzEffectiveFormLedgerResolver::class
                => fn (ContainerInterface $c) => new \MyInvoice\Service\Payroll\Submission\Jmhz\JmhzEffectiveFormLedgerResolver(
                    $c->get(\MyInvoice\Repository\Payroll\PayrollSubmissionRepository::class),
                    $c->get(\MyInvoice\Service\Payroll\Submission\Jmhz\JmhzFrozenPayloadReader::class),
                    new \MyInvoice\Service\Payroll\Submission\Jmhz\JmhzEffectiveFormStateResolver(),
                    $c->get(\MyInvoice\Repository\Payroll\PayrollSubmissionManualAcceptanceRepository::class),
                ),
            // Hodiny jsou v builderu volitelné (čisté sestavení v unit testech), PHP-DI
            // je ale autowiringem nevyplní. Bez nich by logický test ELDP12 č. 54
            // (datum vyhotovení v budoucnosti) v produkci tiše neproběhl.
            \MyInvoice\Service\Payroll\Submission\Eldp\EldpAnnualStatementBuilder::class
                => fn (ContainerInterface $c) => new \MyInvoice\Service\Payroll\Submission\Eldp\EldpAnnualStatementBuilder(
                    clock: $c->get(ClockInterface::class),
                ),
            // Zmrazená datová věta se čte až v okamžiku, kdy protokol opravdu
            // nese identitu. Přímá závislost by byla kruhová: čtečka artefaktu
            // si bere PayrollSubmissionService, který si bere tuhle službu.
            \MyInvoice\Service\Payroll\Submission\Jmhz\JmhzReceiptIdentityService::class
                => fn (ContainerInterface $c) => new \MyInvoice\Service\Payroll\Submission\Jmhz\JmhzReceiptIdentityService(
                    $c->get(\MyInvoice\Repository\Payroll\PayrollSubmissionRepository::class),
                    $c->get(\MyInvoice\Repository\Payroll\PayrollRegistrationIdentityRepository::class),
                    $c->get(\MyInvoice\Service\Payroll\Submission\Registration\PayrollRegistrationIdentityService::class),
                    $c->get(\MyInvoice\Service\Payroll\Security\PayrollSensitiveData::class),
                    static fn (): \MyInvoice\Service\Payroll\Submission\Jmhz\JmhzFrozenPayloadReader
                        => $c->get(\MyInvoice\Service\Payroll\Submission\Jmhz\JmhzFrozenPayloadReader::class),
                ),
            \MyInvoice\Service\Epo\EpoDirectResponseParser::class => function () use ($config, $rootDir): \MyInvoice\Service\Epo\EpoDirectResponseParser {
                $caBundle = trim((string) $config->get('epo.ca_bundle_path', ''));
                if (
                    $caBundle !== ''
                    && !preg_match('/^(?:[A-Za-z]:[\\\\\/]|\\\\\\\\|\/)/', $caBundle)
                ) {
                    $caBundle = $rootDir . DIRECTORY_SEPARATOR . $caBundle;
                }
                $fingerprints = $config->get('epo.receipt_signer_fingerprints_sha256', []);
                if (is_string($fingerprints)) {
                    $fingerprints = array_filter(array_map('trim', explode(',', $fingerprints)));
                }
                $testFingerprints = $config->get('epo.test_receipt_signer_fingerprints_sha256', []);
                if (is_string($testFingerprints)) {
                    $testFingerprints = array_filter(array_map('trim', explode(',', $testFingerprints)));
                }
                return new \MyInvoice\Service\Epo\EpoDirectResponseParser(
                    $caBundle !== '' ? $caBundle : null,
                    is_array($fingerprints) ? array_values($fingerprints) : [],
                    is_array($testFingerprints) ? array_values($testFingerprints) : [],
                );
            },
            \MyInvoice\Service\Migration\Myucto\MyuctoImporter::class => \DI\autowire()->constructorParameter(
                'payrollAvailabilityConfig', \DI\get(Config::class),
            ),
            \MyInvoice\Service\Migration\Myucto\MyuctoImportJobService::class => \DI\autowire()
                ->constructorParameter('legacy', \DI\get(\MyInvoice\Service\Migration\MyInvoice\MyInvoiceBackupImportBridge::class))
                // Průběh obnovy po tabulkách se zapisuje vlastním spojením (obnova běží v jedné transakci).
                ->constructorParameter('config', \DI\get(Config::class)),
            \MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxMicrosoftBusiness::class => \DI\autowire()
                ->constructorParameter('store', \DI\get(\MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxSettingsStore::class)),
            \MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxSettingsService::class => \DI\autowire()
                ->constructorParameter('microsoft', \DI\get(\MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxMicrosoftBusiness::class)),
            // Rozdělování do firem je konstrukčně volitelné (testy workeru ho nepředávají),
            // autowire volitelný parametr třídy nevyplní.
            \MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxWorker::class => \DI\autowire()
                ->constructorParameter('distribution', \DI\get(\MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxDistribution::class)),
            // DPPO podklady: ClosingService (4. arg) je konstrukčně volitelný (unit testy nad SQLite
            // ho nepředávají), ale PHP-DI autowire optional class-param nevyplní → explicitní bind,
            // aby náhled DPPO měl projekci závěrkových operací (Feature 1) i v produkci.
            \MyInvoice\Service\Tax\Return\DppoReturnDataProvider::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Tax\Return\DppoReturnDataProvider(
                $c->get(Connection::class),
                $c->get(\MyInvoice\Repository\AccountingPeriodRepository::class),
                $c->get(\MyInvoice\Service\Tax\Return\NonDeductibleCostsService::class),
                $c->get(\MyInvoice\Service\Accounting\Closing\ClosingService::class),
                // § 23/3/a/11 — rovněž volitelná, takže bez tohohle bindu by návrh
                // připočtení neuhrazených dluhů v produkci tiše nevznikl.
                $c->get(\MyInvoice\Service\Tax\Return\UnpaidLiabilityService::class),
                // § 23/7 — ze stejného důvodu: volitelný parametr PHP-DI neautowiruje,
                // takže bez tohohle bindu by podklad ke spojeným osobám zůstal v produkci
                // navždy prázdný a nikdo by se to nedozvěděl.
                $c->get(\MyInvoice\Service\Tax\RelatedPartyService::class),
                // Tabulka C přílohy č. 1 II. oddílu (VetaG) — bez bindu by rozpad zákonných
                // OP a rezerv zůstal v produkci prázdný a přiznání by k ř. 62/162 přílohu nemělo.
                $c->get(\MyInvoice\Service\Tax\Return\LegalProvisionLedgerService::class),
                // Nezaúčtované odpisy roku do projekce uzávěrky — bez bindu by je náhled DPPO
                // v produkci tiše vynechal.
                $c->get(\MyInvoice\Service\Accounting\Assets\DepreciationPostingService::class),
                $c->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoDataProvider::class),
                // Upozornění na zálohy zaplacené po lhůtě — bez bindu by se v produkci neukázalo.
                $c->get(\MyInvoice\Service\Tax\Return\PaidTaxAdvances::class),
            ),
            // JMHZ transport — poslední dva argumenty jsou volitelné kvůli
            // testovacím dvojníkům (falešný VREP, mockovaný ledger), ale
            // PHP-DI optional class-param neautowiruje. Bez tohohle bindu by
            // v produkci odeslané podání zůstalo navždy ve stavu `ready`
            // a nešlo by odeslat storno ani opravu bez ručně předaného XML.
            \MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzDispatchService::class
                => fn (ContainerInterface $c) => new \MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzDispatchService(
                    $c->get(\MyInvoice\Repository\Payroll\PayrollSubmissionTransportAttemptRepository::class),
                    $c->get(\MyInvoice\Repository\Payroll\PayrollSigningProfileRepository::class),
                    $c->get(\MyInvoice\Service\Signing\PersonalCertificateVaultService::class),
                    $c->get(\MyInvoice\Service\Auth\SecretEncryption::class),
                    $c->get(\MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzSoftwareIdentification::class),
                    null,
                    new \MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzAcknowledgementParser(),
                    new \MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzProtocolParser(),
                    $c->get(\MyInvoice\Service\Payroll\Submission\Jmhz\JmhzFrozenPayloadReader::class),
                    $c->get(\MyInvoice\Service\Payroll\Submission\PayrollSubmissionService::class),
                    // Ověření podpisu protokolu proti připnutému certifikátu ČSSZ.
                    // Bez něj by dotažený protokol skončil jako nedůvěryhodná
                    // příloha a podání by navždy zůstalo ve stavu `submitted`.
                    new \MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzProtocolSignatureVerifier(),
                    // Výsledek NEMPRI, HZUPN a OZUSPOJ do případu dávky a záměru slevy.
                    $c->get(\MyInvoice\Service\Payroll\Submission\Vrep\CsszFormReceiptRecorder::class),
                ),
            // § 33a — zřetězení auditní stopy hashem. Druhý argument loggeru je volitelný
            // kvůli testovacím dvojníkům; bez explicitního bindu by se v produkci nic
            // nepečetilo a řetěz by neexistoval, aniž by to cokoli ohlásilo.
            \MyInvoice\Service\ActivityLogger::class => fn (ContainerInterface $c) => new \MyInvoice\Service\ActivityLogger(
                $c->get(Connection::class),
                $c->get(\MyInvoice\Service\ActivityLogHashChain::class),
            ),
            // Epic #48 — dashboard „Akce pro tebe" potřebuje živý náhled doplatku DPPO
            // (TaxReturnService::balanceDuePreview). Konstrukčně volitelný (2. arg) kvůli
            // ReceivablesPayablesServiceTest, který CrmAggregationService staví ručně jen
            // s Connection — PHP-DI autowire optional class-param nevyplní, proto explicitní
            // bind, aby produkce/CrmDashboardAction reálnou instanci vždy dostaly.
            \MyInvoice\Service\Crm\CrmAggregationService::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Crm\CrmAggregationService(
                $c->get(Connection::class),
                $c->get(\MyInvoice\Service\Tax\Return\TaxReturnService::class),
                $c->get(\MyInvoice\Service\Accounting\JournalIntegrityService::class),
                $c->get(\MyInvoice\Service\License\LicenseService::class),
                $c->get(\MyInvoice\Service\Report\VatRegistrationService::class),
                // Bez tohohle argumentu spadne služba na průchozí EntityCache::disabled()
                // a náhled doplatku daně (~450 ms) se počítá při každém načtení znovu.
                $c->get(\MyInvoice\Infrastructure\Cache\EntityCache::class),
                $c->get(\MyInvoice\Service\Invoice\OverduePolicy::class),
            ),
            // Epic F0 — seam pro budoucí shard-routing per supplier; nový účetní kód (F1+)
            // si PDO bere přes forSupplier(), dnes vrací sdílené spojení.
            \MyInvoice\Infrastructure\Database\ConnectionResolver::class => fn (ContainerInterface $c) => new \MyInvoice\Infrastructure\Database\ConnectionResolver($c->get(Connection::class)),
            // Nativní updater si cesty (root / data dir) rozřeší sám; explicitní bind,
            // ať PHP-DI nemusí hádat volitelné string parametry konstruktoru.
            \MyInvoice\Service\Update\NativeUpdateService::class => fn () => new \MyInvoice\Service\Update\NativeUpdateService(),
            RedisProbe::class      => fn (ContainerInterface $c) => new RedisProbe($c->get(Config::class)),
            RedisFactory::class    => fn (ContainerInterface $c) => new RedisFactory($c->get(Config::class)),
            // Entity cache se při vytvoření zaregistruje do WriteWatcheru, aby
            // invalidaci odchytávala PDO vrstva. Bez toho by cache držela
            // zastaralá data po jakémkoli zápisu, který nejde přes její API —
            // a takových je u `users` většina.
            \MyInvoice\Infrastructure\Cache\EntityCache::class => function (ContainerInterface $c) {
                $cache = new \MyInvoice\Infrastructure\Cache\EntityCache(
                    $c->get(RedisFactory::class),
                    $c->get(Config::class),
                );
                \MyInvoice\Infrastructure\Database\WriteWatcher::attach($cache);
                if (!defined('PHPUNIT_COMPOSER_INSTALL')) {
                    \MyInvoice\Infrastructure\Cache\SupplierWriteGenerations::bind($c->get(RedisFactory::class));
                }

                return $cache;
            },
            PasskeyService::class  => fn (ContainerInterface $c) => new PasskeyService(
                $c->get(WebAuthnConfigProvider::class),
            ),
            \MyInvoice\Service\Signing\SigningPassphraseProviderInterface::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Signing\SigningPassphraseProvider(
                $c->get(Config::class),
                $c->get(\MyInvoice\Service\Auth\SecretEncryption::class),
            ),
            \MyInvoice\Service\Signing\Pdf\PdfSigningService::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Signing\Pdf\PdfSigningService(
                $c->get(Config::class),
                $c->get(\MyInvoice\Service\ActivityLogger::class),
                $c->get(\MyInvoice\Service\Signing\Pdf\NativePdfSignatureBackend::class),
                $c->get(\MyInvoice\Repository\SigningProfileRepository::class),
                $c->get(\MyInvoice\Service\Signing\SigningPassphraseProviderInterface::class),
                $c->get(\MyInvoice\Service\Signing\PersonalCertificateVaultService::class),
                new \MyInvoice\Service\Signing\SigningCredentialUnlocker(
                    $c->get(\MyInvoice\Service\Auth\SecretEncryption::class),
                ),
                $c->get(\MyInvoice\Service\Signing\Xml\XmlDsigEnvelopedSigner::class),
            ),
            \MyInvoice\Service\Signing\Email\EmailSigningService::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Signing\Email\EmailSigningService(
                $c->get(Config::class),
                $c->get(\MyInvoice\Service\ActivityLogger::class),
                $c->get(\MyInvoice\Repository\SigningProfileRepository::class),
                $c->get(\MyInvoice\Service\Signing\SigningPassphraseProviderInterface::class),
                $c->get(\MyInvoice\Service\Auth\SecretEncryption::class),
                $c->get(\MyInvoice\Service\Signing\PersonalCertificateVaultService::class),
            ),
            \MyInvoice\Service\Mail\Mailer::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Mail\Mailer(
                $c->get(Config::class),
                $c->get(LoggerInterface::class),
                $c->get(Connection::class),
                $c->get(\MyInvoice\Repository\EmailTemplateRepository::class),
                $c->get(\MyInvoice\Service\Signing\Email\EmailSigningService::class),
                $c->get(\MyInvoice\Repository\EmailProfileRepository::class),
                $c->get(\MyInvoice\Service\Mail\SentMailImapAppender::class),
                invoiceIsdoc: $c->get(\MyInvoice\Service\Mail\InvoiceIsdocAttachments::class),
                activity: $c->get(\MyInvoice\Service\ActivityLogger::class),
            ),
            \MyInvoice\Service\Mail\Imap\ImapAuthentication::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Mail\Imap\ImapAuthentication(
                new \MyInvoice\Service\OAuth\OAuthTokenClient(new \GuzzleHttp\Client(), $c->get(LoggerInterface::class), 'imap_oauth'),
                $c->get(\MyInvoice\Service\Auth\SecretEncryption::class),
                $c->get(ClockInterface::class),
                $c->get(LoggerInterface::class),
            ),
            \MyInvoice\Service\Mail\SentMailImapAppender::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Mail\SentMailImapAppender(
                authentication: $c->get(\MyInvoice\Service\Mail\Imap\ImapAuthentication::class),
            ),
            \MyInvoice\Service\Bank\EmailNotice\ImapMailboxClientInterface::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Bank\EmailNotice\WebklexImapMailboxClient(
                $c->get(\MyInvoice\Service\Bank\EmailNotice\EmailNoticeTextNormalizer::class),
                authentication: $c->get(\MyInvoice\Service\Mail\Imap\ImapAuthentication::class),
            ),
            \MyInvoice\Service\Bank\EmailNotice\Parser\BankEmailNoticeParserRepository::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Bank\EmailNotice\Parser\BankEmailNoticeParserRepository(
                $c->get(Connection::class),
                self::bankEmailNoticeParsers($c, $config),
            ),
            \MyInvoice\Service\Bank\StatementMatcher::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Bank\StatementMatcher(
                $c->get(Connection::class),
                $c->get(\MyInvoice\Service\Invoice\FinalFromProformaCreator::class),
                // #127 — automatické párování (GPC import, e-mailové avízo, cron) musí
                // poslat děkovný e-mail za úhradu stejně jako ruční mark-paid/manualMatch.
                $c->get(\MyInvoice\Service\Mail\PaymentThanksMailer::class),
                // #89 — evidence plateb (exact i částečné úhrady přes invoice_payments)
                // + auto DRAFT daňového dokladu k přijaté platbě u částečně uhrazené proformy.
                $c->get(\MyInvoice\Service\Invoice\InvoicePaymentService::class),
                $c->get(\MyInvoice\Service\Invoice\PaymentTaxDocumentCreator::class),
                // Aktivita dokladu — „payment_matched" záznam u auto-spárování platby
                // (vidět v aktivitě vystavené i přijaté faktury).
                $c->get(\MyInvoice\Service\ActivityLogger::class),
                $c->get(\MyInvoice\Repository\ClientBankAccountRepository::class),
                $c->get(\MyInvoice\Service\Bank\Match\MatchSuggestionService::class),
                // C-09 — bankovní pohyb spotřebovaný mzdovou platbou se nesmí
                // nabídnout znovu k fakturačnímu párování.
                $c->get(\MyInvoice\Service\Payroll\Payment\PayrollBankEvidenceGuard::class),
                $c->get(\MyInvoice\Service\Bank\MatchedInvoicePaymentRepair::class),
                $c->get(\MyInvoice\Service\Accounting\Bank\TransferPairService::class),
                $c->get(\MyInvoice\Service\Accounting\OtherItemAutoMatcher::class),
                $c->get(\MyInvoice\Service\Accounting\Bank\DocumentMatchingRulePrecedence::class),
            ),
            // ?ActivityLogger je optional class-param, autowire ho nevyplní; bez něj by
            // automatické přiřazení úhrady chybělo v aktivitě položky.
            \MyInvoice\Service\Accounting\OtherItemAutoMatcher::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Accounting\OtherItemAutoMatcher(
                $c->get(Connection::class),
                $c->get(\MyInvoice\Service\Accounting\OtherItemBankMatchService::class),
                $c->get(\MyInvoice\Repository\OtherItemRepository::class),
                $c->get(\MyInvoice\Service\ActivityLogger::class),
            ),

            // Autowire by optional ?PayrollBankEvidenceGuard nevyplnil (nullable
            // class-param) — bez explicitní vazby by stráž zůstala null a
            // schválení staršího návrhu by mzdovou platbu přepsalo.
            \MyInvoice\Service\Bank\Match\MatchSuggestionService::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Bank\Match\MatchSuggestionService(
                $c->get(Connection::class),
                $c->get(\MyInvoice\Service\Bank\Match\MatchCandidateProvider::class),
                $c->get(\MyInvoice\Service\Bank\Match\MatchScorer::class),
                $c->get(\MyInvoice\Service\Bank\Match\CounterpartyMapService::class),
                $c->get(\MyInvoice\Service\Invoice\InvoicePaymentService::class),
                $c->get(\MyInvoice\Service\Payroll\Payment\PayrollBankEvidenceGuard::class),
            ),

            \MyInvoice\Service\Accounting\Bank\TransferAutoPolicyInterface::class => fn (ContainerInterface $c) =>
                $c->get(\MyInvoice\Service\Accounting\AutoPostingPolicyService::class),
            // TransferPairService je jinak autowired, ale ?BankAnalyticResolver je optional
            // class-param (PHP-DI autowire ho nevyplní) — explicitní bind, ať #35 analytika
            // vlastního účtu funguje i na noze převodu mezi vlastními účty (221/261).
            \MyInvoice\Service\Accounting\Bank\TransferPairService::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Accounting\Bank\TransferPairService(
                $c->get(Connection::class),
                $c->get(\MyInvoice\Service\Accounting\PostingService::class),
                $c->get(\MyInvoice\Repository\PostingRuleRepository::class),
                $c->get(\MyInvoice\Repository\JournalEntryRepository::class),
                $c->get(\MyInvoice\Repository\BankPostingSuggestionRepository::class),
                $c->get(\MyInvoice\Service\Accounting\Bank\OwnTransferDetector::class),
                $c->get(\MyInvoice\Service\Accounting\Bank\TransferAutoPolicyInterface::class),
                $c->get(\MyInvoice\Service\ActivityLogger::class),
                $c->get(\MyInvoice\Service\Currency\CnbExchangeRateClient::class),
                $c->get(\MyInvoice\Service\Accounting\Bank\BankAnalyticResolver::class),
            ),
            \MyInvoice\Service\Accounting\Bank\BankPostingService::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Accounting\Bank\BankPostingService(
                $c->get(Connection::class),
                $c->get(\MyInvoice\Service\Accounting\PostingService::class),
                $c->get(\MyInvoice\Repository\PostingRuleRepository::class),
                $c->get(\MyInvoice\Repository\AccountingPeriodRepository::class),
                $c->get(\MyInvoice\Repository\JournalEntryRepository::class),
                $c->get(\MyInvoice\Repository\BankPostingRuleRepository::class),
                $c->get(\MyInvoice\Repository\BankPostingSuggestionRepository::class),
                $c->get(\MyInvoice\Service\Accounting\Bank\BankRuleMatcher::class),
                $c->get(\MyInvoice\Service\ActivityLogger::class),
                $c->get(\MyInvoice\Service\Currency\CnbExchangeRateClient::class),
                $c->get(\MyInvoice\Service\Currency\FixedExchangeRateService::class),
                $c->get(\MyInvoice\Service\Accounting\Bank\Detect\BankDetectorChain::class),
                $c->get(\MyInvoice\Service\Accounting\Bank\TransferPairService::class),
                $c->get(\MyInvoice\Service\Accounting\AutoPostingPolicyService::class),
                $c->get(\MyInvoice\Repository\TaxAdvanceScheduleRepository::class),
                $c->get(\MyInvoice\Service\Accounting\Learning\CorrectionRecorder::class),
                $c->get(\MyInvoice\Service\Accounting\Learning\RulePromotionService::class),
                $c->get(\MyInvoice\Service\Ai\AnomalyDetector::class),
                $c->get(\MyInvoice\Service\Ai\AiSuggestionService::class),
                $c->get(\MyInvoice\Service\Ai\AiKillSwitchService::class),
                $c->get(\MyInvoice\Service\Ai\EmbeddingWriter::class),
                $c->get(\MyInvoice\Service\Accounting\Bank\LegacyBankPaymentReconciler::class),
                $c->get(\MyInvoice\Service\Accounting\Bank\BankAnalyticResolver::class),
                $c->get(\MyInvoice\Service\Accounting\Bank\BankPostingPreview::class),
                // Ú-16 — pohyb spotřebovaný mzdovou platbou účtuje mzdová
                // strana; bez explicitní vazby by autowire nullable class-param
                // nechal null a odvod by se zaúčtoval dvakrát.
                $c->get(\MyInvoice\Service\Payroll\Payment\PayrollBankEvidenceGuard::class),
                // Platby kartou přes mezičlen 378.x a jejich vypořádání s dokladem.
                $c->get(\MyInvoice\Service\Accounting\Card\CardClearingRegime::class),
                $c->get(\MyInvoice\Service\Accounting\Card\CardSettlementService::class),
                // Dorovnání zúčtování zálohy na konečné faktuře po změně úhrady zálohy.
                $c->get(\MyInvoice\Service\Accounting\AdvanceSettlementSync::class),
                // Pravidlo s cílovou ostatní položkou pohyb zároveň přiřadí položce.
                $c->get(\MyInvoice\Service\Accounting\OtherItemService::class),
            ),

            // Ú-16 — protizápis úhrady mzdového závazku. ?BankAnalyticResolver je
            // optional class-param, který PHP-DI s useAttributes(false) nevyplní;
            // bez něj by úhrada seděla na syntetice 221 místo na analytice účtu.
            \MyInvoice\Service\Payroll\Payment\PayrollPaymentPostingService::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Payroll\Payment\PayrollPaymentPostingService(
                $c->get(\MyInvoice\Repository\Payroll\PayrollPaymentPostingRepository::class),
                $c->get(\MyInvoice\Service\Payroll\Payment\PayrollInsurancePaymentAccounts::class),
                $c->get(\MyInvoice\Service\Accounting\PostingService::class),
                $c->get(\MyInvoice\Repository\AccountingModeRepository::class),
                $c->get(\MyInvoice\Service\Accounting\Bank\BankAnalyticResolver::class),
                $c->get(\MyInvoice\Repository\BankPostingSuggestionRepository::class),
                $c->get(\MyInvoice\Service\Payroll\Payment\PayrollAccidentInsurancePosting::class),
            ),
            // Totéž pro ?PayrollPaymentPostingService a ?PayrollPaymentSettlementSignalRepository
            // v párovací službě — bez explicitní vazby by zůstal viset zhasnutý
            // termín z avíza i po skutečné úhradě.
            \MyInvoice\Service\Payroll\Payment\PayrollPaymentReconciliationService::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Payroll\Payment\PayrollPaymentReconciliationService(
                $c->get(\MyInvoice\Repository\Payroll\PayrollPaymentMatchRepository::class),
                $c->get(\MyInvoice\Service\Payroll\Payment\PayrollPaymentPostingService::class),
                $c->get(\MyInvoice\Repository\Payroll\PayrollPaymentSettlementSignalRepository::class),
                $c->get(\MyInvoice\Service\Accounting\PostingService::class),
            ),
            // Totéž pro ?LoggerInterface v rozpoznávači úhrad.
            \MyInvoice\Service\Payroll\Payment\PayrollPaymentSettlementRecognizer::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Payroll\Payment\PayrollPaymentSettlementRecognizer(
                $c->get(Connection::class),
                $c->get(\MyInvoice\Repository\Payroll\PayrollPaymentSettlementSignalRepository::class),
                $c->get(\MyInvoice\Service\Payroll\Payment\PayrollPaymentReconciliationService::class),
                $c->get(LoggerInterface::class),
            ),
            // ?PayrollPaymentSettlementRecognizer je volitelný class-param, který
            // PHP-DI s useAttributes(false) nevyplní — bez bindu by avízo nikdy
            // nezhaslo termín zaplaceného odvodu.
            \MyInvoice\Service\Import\PurchaseInvoiceInboxScanner::class => \DI\autowire()
                ->constructorParameter('intake', \DI\get(\MyInvoice\Repository\PurchaseManagedIntakeRepository::class))
                ->constructorParameter('staging', \DI\get(\MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceSubmissionUploadService::class)),
            \MyInvoice\Service\Bank\EmailNotice\BankEmailNoticeScanner::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Bank\EmailNotice\BankEmailNoticeScanner(
                $c->get(\MyInvoice\Repository\BankEmailNoticeRepository::class),
                $c->get(\MyInvoice\Service\Bank\EmailNotice\Parser\BankEmailNoticeParserRepository::class),
                $c->get(\MyInvoice\Service\Bank\EmailNotice\ImapMailboxClientInterface::class),
                $c->get(\MyInvoice\Service\Bank\StatementMatcher::class),
                payrollSettlements: $c->get(\MyInvoice\Service\Payroll\Payment\PayrollPaymentSettlementRecognizer::class),
                // Totéž pro ?EmailPdfInvoiceIngestor — bez bindu by se PDF faktury
                // z příloh nikdy nenačetly, i kdyby to účet měl zapnuté.
                pdfInvoices: $c->get(\MyInvoice\Service\Bank\EmailNotice\EmailPdfInvoiceIngestor::class),
                pdfStatements: $c->get(\MyInvoice\Service\Bank\EmailNotice\EmailPdfStatementIngestor::class),
                crossSupplier: $c->get(\MyInvoice\Security\CrossSupplierAuthorization::class),
                intake: $c->get(\MyInvoice\Repository\PurchaseManagedIntakeRepository::class),
            ),
            \MyInvoice\Service\Bank\EmailNotice\EmailPdfStatementIngestor::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Bank\EmailNotice\EmailPdfStatementIngestor(
                $c->get(Connection::class),
                $c->get(\MyInvoice\Repository\BankEmailAttachmentIngestRepository::class),
                $c->get(\MyInvoice\Service\Bank\Pdf\BankStatementPdfParserRegistry::class),
                $c->get(\MyInvoice\Service\Bank\StatementImporter::class),
                $c->get(\MyInvoice\Service\Bank\CreditCard\CreditCardStatementImportService::class),
                $c->get(\MyInvoice\Repository\CreditCardAccountRepository::class),
            ),
            \MyInvoice\Service\Bank\StatementImporter::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Bank\StatementImporter(
                $c->get(Connection::class),
                $c->get(\MyInvoice\Service\Bank\GpcParser::class),
                $c->get(\MyInvoice\Service\Bank\StatementMatcher::class),
                $c->get(\MyInvoice\Service\Bank\EmailNoticeReconciler::class),
                $c->get(\MyInvoice\Service\Accounting\Bank\BankPostingService::class),
                $c->get(\MyInvoice\Repository\SupplierBankAccountRepository::class),
                $c->get(\MyInvoice\Service\Payroll\Payment\PayrollPaymentSettlementRecognizer::class),
                $c->get(LoggerInterface::class),
                $c->get(\MyInvoice\Service\TaxEvidence\TaxEvidenceBankRules::class),
                $c->get(\MyInvoice\Service\Property\Payments\BankProposalService::class),
            ),

            // EntityCache je v obou službách volitelný class-param (kvůli testovacím
            // dvojníkům) a PHP-DI s useAttributes(false) takový parametr NEVYPLNÍ —
            // dosadí null. Bez těchhle bindů by obě spadly na EntityCache::disabled()
            // a cache by v produkci tiše nedělala vůbec nic. Přesně to se stalo při
            // prvním nasazení: dotazy zůstaly na osmi, dokud se bindy nedoplnily.
            \MyInvoice\Service\License\LicenseService::class => fn (ContainerInterface $c) => new \MyInvoice\Service\License\LicenseService(
                $c->get(Connection::class),
                $c->get(Config::class),
                $c->get(\MyInvoice\Service\License\LicenseTokenVerifier::class),
                $c->get(\MyInvoice\Service\License\LicenseClient::class),
                $c->get(LoggerInterface::class),
                $c->get(\MyInvoice\Infrastructure\Cache\EntityCache::class),
                // Telemetrie se dopočítá lazily (viz docblock služby), rozsah
                // zaplacené služby ale musí být TÁŽ instance jako všude jinde —
                // jinak by se po zápisu nového rozsahu nezahodila jeho cache.
                entitlement: $c->get(\MyInvoice\Service\System\InstanceEntitlement::class),
                consistency: $c->get(\MyInvoice\Service\License\LicenseConsistency::class),
            ),
            \MyInvoice\Service\Tenant\SupplierAccessResolver::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Tenant\SupplierAccessResolver(
                $c->get(Connection::class),
                $c->get(\MyInvoice\Repository\UserSupplierRepository::class),
                $c->get(\MyInvoice\Infrastructure\Cache\EntityCache::class),
                $c->get(\MyInvoice\Service\Tenant\DefaultSupplierService::class),
                $c->get(\MyInvoice\Service\Tenant\MyeetCompanyAccess::class),
            ),
            \MyInvoice\Service\Invoice\InvoicePublicLinkService::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Invoice\InvoicePublicLinkService(
                $c->get(Config::class),
                $c->get(\MyInvoice\Repository\InvoiceRepository::class),
                $c->get(\MyInvoice\Service\Tenant\TenantUrlResolver::class),
            ),
            \MyInvoice\Service\Mail\ApprovalEmailVarsBuilder::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Mail\ApprovalEmailVarsBuilder(
                $c->get(Connection::class),
                $c->get(Config::class),
                $c->get(\MyInvoice\Repository\WorkReportRepository::class),
                $c->get(\MyInvoice\Service\Tenant\TenantUrlResolver::class),
            ),
            \MyInvoice\Service\WorkReport\WorkReportLinkService::class => fn (ContainerInterface $c) => new \MyInvoice\Service\WorkReport\WorkReportLinkService(
                $c->get(Connection::class),
                $c->get(Config::class),
                $c->get(\MyInvoice\Service\Mail\Mailer::class),
                $c->get(\MyInvoice\Repository\WorkReportRepository::class),
                $c->get(\MyInvoice\Repository\WorkReportLinkRepository::class),
                $c->get(LoggerInterface::class),
                $c->get(\MyInvoice\Service\Vat\VatStatusService::class),
                $c->get(\MyInvoice\Service\Tenant\TenantUrlResolver::class),
            ),
            \MyInvoice\Action\Mcp\HostedMcpSettingsAction::class => \DI\autowire()->constructorParameter(
                'resources', \DI\get(\MyInvoice\Service\Mcp\McpResourcePolicy::class),
            )->constructorParameter(
                'suppliers', \DI\get(\MyInvoice\Service\Tenant\SupplierAccessResolver::class),
            ),
            \MyInvoice\Action\Mcp\HostedMcpEndpointAction::class => \DI\autowire()->constructorParameter(
                'clientTools', \DI\get(\MyInvoice\Service\Mcp\ClientMcpToolPolicy::class),
            )->constructorParameter(
                'staffTools', \DI\get(\MyInvoice\Service\Mcp\StaffMcpToolPolicy::class),
            )->constructorParameter(
                'supplierAccess', \DI\get(\MyInvoice\Service\Tenant\SupplierAccessResolver::class),
            )->constructorParameter(
                'instanceTools', \DI\get(\MyInvoice\Service\Mcp\McpInstanceToolFilter::class),
            ),
            \MyInvoice\Action\Auth\Tokens\CreateTokenAction::class => \DI\autowire()->constructorParameter(
                'supplierAccess', \DI\get(\MyInvoice\Service\Tenant\SupplierAccessResolver::class),
            ),
            AuthMiddleware::class => \DI\autowire()->constructorParameter(
                'mcpResources', \DI\get(\MyInvoice\Service\Mcp\McpResourcePolicy::class),
            )->constructorParameter(
                'loginPolicy', \DI\get(\MyInvoice\Service\Auth\LoginPolicyService::class),
            ),
            // Vynucený poskytovatel identity omezuje metody step-up ověření.
            \MyInvoice\Service\Auth\MfaStepUpService::class => \DI\autowire()->constructorParameter(
                'loginPolicy', \DI\get(\MyInvoice\Service\Auth\LoginPolicyService::class),
            ),
            \MyInvoice\Security\UserRoleProfile::class => fn (ContainerInterface $c) => new \MyInvoice\Security\UserRoleProfile(
                $c->get(Connection::class),
                $c->get(\MyInvoice\Infrastructure\Cache\EntityCache::class),
            ),
            // Volitelný notifier na konci konstruktoru (unit testy akci staví pozičně);
            // PHP-DI volitelný parametr autowiringem nevyplní, proto explicitně.
            \MyInvoice\Action\Auth\LoginAction::class => \DI\autowire()->constructorParameter(
                'recoveryNotifier', \DI\get(\MyInvoice\Service\Auth\MfaRecoveryCodeNotifier::class),
            ),
            \MyInvoice\Action\Auth\MeAction::class => fn (ContainerInterface $c) => new \MyInvoice\Action\Auth\MeAction(
                $c->get(Connection::class),
                $c->get(Config::class),
                $c->get(\MyInvoice\Repository\UserSupplierRepository::class),
                $c->get(\MyInvoice\Security\PermissionResolver::class),
                $c->get(\MyInvoice\Service\License\LicenseService::class),
                $c->get(\MyInvoice\Repository\PasskeyCredentialRepository::class),
                $c->get(\MyInvoice\Service\Auth\MfaPolicyService::class),
                $c->get(\MyInvoice\Service\Auth\MfaOfferService::class),
                $c->get(\MyInvoice\Service\Auth\SessionLockPolicy::class),
                $c->get(ClockInterface::class),
                $c->get(\MyInvoice\Service\Tenant\SupplierAccessResolver::class),
                $c->get(\MyInvoice\Infrastructure\Cache\EntityCache::class),
                $c->get(\MyInvoice\Service\Import\ClientAiExtractionPolicy::class),
                $c->get(\MyInvoice\Service\Auth\MfaRecoveryInsight::class),
                $c->get(\MyInvoice\Service\Auth\MyeetRenewal::class),
            ),

            // ⚠️ `?InstanceHealthProbe $probe = null` v HealthAction je test seam
            // (health musí odpovědět kompletním tvarem i bez DB). PHP-DI ale
            // VOLITELNÉ parametry autowiringem přeskakuje — bez tohohle bindu by
            // probe zůstal null a `/api/health` by v provozu vracel samé null
            // u údržby, běžících úloh, cronu, zálohy i migrací. Tiché selhání
            // přesně toho, kvůli čemu endpoint vznikl (H-09).
            \MyInvoice\Action\System\HealthAction::class => \DI\autowire()
                ->constructorParameter(
                    'probe',
                    \DI\get(\MyInvoice\Service\System\InstanceHealthProbe::class),
                )
                ->constructorParameter(
                    'securityConfig',
                    \DI\get(\MyInvoice\Service\System\InstanceSecurityConfigurationCheck::class),
                ),

            // Licenční klient (E4) má volitelný `?GuzzleHttp\Client $http = null` (test
            // seam). Autowire by ho vyplnil bare Guzzle (bez base_uri/verify z cfg) →
            // definujeme explicitně s $http = null, ať si klient postaví vlastní klienta.
            \MyInvoice\Service\License\LicenseClient::class => fn (ContainerInterface $c) => new \MyInvoice\Service\License\LicenseClient(
                $c->get(Config::class),
                $c->get(LoggerInterface::class),
            ),
            // EPO klient má volitelný Guzzle pouze jako test seam. Produkce musí
            // použít jeho vlastní timeout/TLS/no-redirect konfiguraci.
            \MyInvoice\Service\Epo\EpoClient::class => fn () => new \MyInvoice\Service\Epo\EpoClient(
                null,
            ),
            // ⚠️ `epo_test` prochází zámkem spravovaného režimu, a to PRÁVĚ TADY,
            // protože tohle je jediné místo, které rozhoduje o skutečném prostředí.
            // Zkušební prostředí daňové správy v ostré zákaznické instanci znamená
            // tiše nepodaná hlášení — a poznat se to dá až po termínu.
            \MyInvoice\Service\Epo\EpoDirectClient::class => fn () => new \MyInvoice\Service\Epo\EpoDirectClient(
                null,
                (new \MyInvoice\Service\System\ManagedModeGuard($config))->effectiveFlag(
                    \MyInvoice\Service\System\ManagedModeGuard::KEY_EPO_TEST,
                    (bool) $config->get('epo_test', false),
                ) ? 'test' : 'production',
            ),

            // IpMatcher má v konstruktoru volitelný `?Config $config = null`. Autowiring
            // takový parametr neresolvuje (dosadí default null), takže clientIpFromRequest()
            // by ignorovalo cfg.ip_allowlist.trusted_proxies a vždy vracelo REMOTE_ADDR.
            // Za reverse proxy → audit log a brute-force lockout vidí IP proxy místo
            // reálného klienta. Explicitní injekce Configu to opravuje.
            IpMatcher::class       => fn (ContainerInterface $c) => new IpMatcher($c->get(Config::class)),

            // Repo sazba ČNB pro úrok z prodlení (penalizace) — interface → repository.
            \MyInvoice\Service\Penalty\RepoRateProvider::class => fn (ContainerInterface $c) => $c->get(\MyInvoice\Repository\CnbRepoRateRepository::class),

            // Kniha jízd — registry parserů detailních výpisů tankování. Pořadí = priorita:
            // konkrétní vendor parsery → AI fallback → univerzální summary (vždy uspěje).
            // PŘIDÁNÍ NOVÉ TANKOVACÍ SPOLEČNOSTI: vytvoř třídu implements FuelStatementParser
            // a vlož ji do tohoto pole PŘED AiFuelStatementParser.
            \MyInvoice\Service\Logbook\Fuel\FuelStatementParserRegistry::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Logbook\Fuel\FuelStatementParserRegistry([
                $c->get(\MyInvoice\Service\Logbook\Fuel\AxigonStatementParser::class),
                $c->get(\MyInvoice\Service\Logbook\Fuel\AiFuelStatementParser::class),
                $c->get(\MyInvoice\Service\Logbook\Fuel\SummaryFuelParser::class),
            ]),
            // Vozidlo podle platební karty (karta → držitel → jeho vozidlo). VehicleResolver
            // má `?CardHolderVehicleResolver $byCard = null` a PHP-DI parametr s výchozí
            // hodnotou nedosadí — bez explicitního bindu by krok „karta" v produkci tiše chyběl.
            \MyInvoice\Service\Logbook\CardHolderVehicleResolver::class => fn (ContainerInterface $c)
                => $c->get(\MyInvoice\Service\Bank\Card\PaymentCardVehicleResolver::class),
            \MyInvoice\Service\Logbook\VehicleResolver::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Logbook\VehicleResolver(
                    $c->get(Connection::class),
                    $c->get(\MyInvoice\Repository\CarRepository::class),
                    $c->get(\MyInvoice\Service\Logbook\CardHolderVehicleResolver::class),
                ),

            // Kanál datové schránky. PHP-DI neumí autowire interface → explicitní
            // bind, a je to jediné místo, kde se volba dopravy rozhoduje. Zbytek
            // modulu — fronta, ledger, číselník, trezor, inbox, cron i UI —
            // o žádné knihovně ani bráně neví a vědět nesmí.
            //
            // ── Fail-closed rozcestník ──────────────────────────────────────
            // Nahoře stojí `SessionAwareIsdsTransport`. Ten rozhoduje až za
            // běhu, podle KONKRÉTNÍHO volání: nese-li `ChannelContext` živou
            // relaci, kterou člověk právě potvrdil v Mobilním klíči (nebo SMS
            // kódem), jde úkon přímo do ISDS přes `DirectIsdsInboxTransport`.
            // Nově se tou cestou i ODESÍLÁ — souhlas člověka je u Mobilního
            // klíče součástí přihlášení, takže odeslání v takové relaci není
            // strojové odeslání za zády účetní, ale její vlastní úkon. Relace
            // do kontejneru nikdy nedorazí, proto se to nedá rozhodnout tady.
            //
            // Bez takové relace se jede náhradní cestou a ta je beze změny:
            // je-li zaregistrovaná a zapnutá odesílací brána VČETNĚ certifikátu,
            // bindne se `GatewayIsdsTransport`. Ten neodesílá (nemůže — mezi
            // přípravou a odesláním stojí člověk, viz jeho docblock), ale říká
            // pravdu o tom, kudy cesta ven vede a že po bráně NEVEDE čtení
            // schránky. Jinak zůstává `UnavailableIsdsTransport`: nenastavená
            // instalace nesmí spadnout, ale musí hlásit srozumitelnou překážku.
            //
            // Volba náhradní cesty ovlivňuje jen TEXT překážky. Povolení
            // cokoliv odeslat dává až `IsdsGatewayRegistrationService::load()`
            // v okamžiku odesílání, resp. u přímé cesty kontrola živé relace
            // v `DirectIsdsInboxTransport::assertConfirmedSession()` — obojí
            // hází pojmenované chyby.
            \MyInvoice\Service\Submission\Channel\Isds\IsdsTransport::class => function (ContainerInterface $c) {
                $registrations = $c->get(
                    \MyInvoice\Service\Submission\Channel\Isds\Gateway\IsdsGatewayRegistrationService::class,
                );
                $fallback = \MyInvoice\Service\Submission\Channel\Isds\Gateway\GatewayIsdsTransport::isConfigured($registrations)
                    ? $c->get(\MyInvoice\Service\Submission\Channel\Isds\Gateway\GatewayIsdsTransport::class)
                    : $c->get(\MyInvoice\Service\Submission\Channel\Isds\UnavailableIsdsTransport::class);

                return new \MyInvoice\Service\Submission\Channel\Isds\SessionAwareIsdsTransport(
                    $c->get(\MyInvoice\Service\Submission\Channel\Isds\DirectIsdsInboxTransport::class),
                    $fallback,
                );
            },

            // Testovací šev registrace brány — bez něj by se `GatewayIsdsTransport`
            // nedal otestovat bez databázového schématu.
            \MyInvoice\Service\Submission\Channel\Isds\Gateway\IsdsGatewayRegistrationSource::class => fn (ContainerInterface $c)
                => $c->get(\MyInvoice\Service\Submission\Channel\Isds\Gateway\IsdsGatewayRegistrationService::class),

            // ── Sdílený trezor certifikátů pro obě ISDS cesty (migrace 1711) ──
            // Obě služby mají poslední parametr `?SharedCertificateResolver = null`,
            // aby si je testy postavily bez plného grafu. To je tatáž past jako níž:
            // PHP-DI parametr s výchozí hodnotou nikdy nedosadí, takže bez těchhle
            // bindů by v PRODUKCI nešel odemknout ŽÁDNÝ řádek navázaný na trezor —
            // skončil by chybou `shared_certificate_unavailable`, přestože testy
            // (které si závislost předávají ručně) zůstanou zelené.
            \MyInvoice\Service\Submission\SubmissionCredentialService::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Submission\SubmissionCredentialService(
                    $c->get(\MyInvoice\Repository\Submission\SubmissionChannelCredentialRepository::class),
                    $c->get(\MyInvoice\Service\Auth\SecretEncryption::class),
                    $c->get(\MyInvoice\Service\Submission\SharedCertificateResolver::class),
                ),
            \MyInvoice\Service\Submission\Channel\Isds\Gateway\IsdsGatewayRegistrationService::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Submission\Channel\Isds\Gateway\IsdsGatewayRegistrationService(
                    $c->get(\MyInvoice\Repository\Submission\IsdsGatewayRegistrationRepository::class),
                    $c->get(\MyInvoice\Service\Auth\SecretEncryption::class),
                    $c->get(\MyInvoice\Service\Submission\SharedCertificateResolver::class),
                ),

            // ── Past PHP-DI: nullable parametr S výchozí hodnotou se NEautowiruje ──
            // `PayrollIsdsSubmissionService` a `HealthInsuranceIsdsSubmissionService`
            // mají poslední konstruktorový parametr `?IsdsTransportAvailabilityResolver
            // $transportAvailability = null` — schválně, aby si je testy mohly stavět
            // ručně bez plné DI grafu (viz docblock u parametru). Jenže PHP-DI
            // autowiring parametr s VÝCHOZÍ HODNOTOU nikdy nezkouší dosadit typem,
            // i když je třída bez problému sestavitelná — prostě použije `null`.
            // Bez tohohle bindu by tedy `transportAvailability` bylo v PRODUKCI vždycky
            // `null` a dostupnost datovky by tiše spadla na `manual_upload`, přestože
            // testy (které si závislost předávají explicitně) by zůstaly zelené.
            // Ověřeno reflexí nad reálným kontejnerem, ne jen testem.
            //
            // Pozor, tatáž past platí i pro `$agendas` a `$builder`: mají výchozí
            // hodnotu `new …()`, takže je PHP-DI nedosadí — a to je v pořádku,
            // obojí je bezstavový katalog bez závislostí.
            \MyInvoice\Service\Payroll\Submission\Isds\PayrollIsdsSubmissionService::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Payroll\Submission\Isds\PayrollIsdsSubmissionService(
                    $c->get(\MyInvoice\Repository\Payroll\PayrollSubmissionRepository::class),
                    $c->get(\MyInvoice\Service\Payroll\Submission\PayrollSubmissionService::class),
                    $c->get(\MyInvoice\Repository\Submission\SubmissionRecipientRepository::class),
                    $c->get(\MyInvoice\Service\Submission\SubmissionOutboxService::class),
                    new \MyInvoice\Service\Payroll\Submission\Isds\PayrollIsdsAgendaCatalog(),
                    new \MyInvoice\Service\Payroll\Submission\Isds\PayrollIsdsMessageBuilder(),
                    $c->get(\MyInvoice\Service\Submission\Channel\Isds\IsdsTransportAvailabilityResolver::class),
                ),
            \MyInvoice\Service\Payroll\PayrollProductionGate::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Payroll\PayrollProductionGate(
                    $c->get(\MyInvoice\Repository\Payroll\PayrollModuleStateRepository::class),
                ),
            \MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceIsdsSubmissionService::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceIsdsSubmissionService(
                    $c->get(\MyInvoice\Repository\Payroll\PayrollSubmissionRepository::class),
                    $c->get(\MyInvoice\Repository\Submission\SubmissionRecipientRepository::class),
                    $c->get(\MyInvoice\Service\Submission\SubmissionOutboxService::class),
                    $c->get(\MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsurerChannelCatalog::class),
                    $c->get(\MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthBulkNotificationHistory::class),
                    $c->get(\MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthBulkNotificationDispatchPolicy::class),
                    $c->get(\MyInvoice\Repository\Submission\SubmissionOutboxRepository::class),
                    $c->get(\MyInvoice\Service\Submission\Channel\Isds\IsdsTransportAvailabilityResolver::class),
                ),

            \MyInvoice\Service\Submission\Channel\Isds\IsdsAuthFlowStore::class => fn (ContainerInterface $c)
                => $c->get(\MyInvoice\Repository\Submission\IsdsAuthFlowRepository::class),

            // Odesílací brána ISDS (`SetConcept`). Vědomě NENÍ implementací
            // `IsdsTransport` výš: brána umí JEN odesílat, a to s člověkem
            // uprostřed (dvě přesměrování prohlížeče), kdežto `IsdsTransport`
            // je synchronní port včetně čtení schránky a doručenek. Čtecí
            // operace proto dál fail-closed odmítají — brána je neumí a
            // předstírat to by byla lež. Viz `odesilaci_brana_ISDS.pdf` v. 1.11.
            //
            // Klient má poslední parametr jako testovací šev (`$httpDouble`).
            // Produkce ho musí dostat jako `null`, aby si postavil vlastní cURL
            // volání s timeouty, TLS 1.2 a klientským certifikátem.
            \MyInvoice\Service\Submission\Channel\Isds\Gateway\IsdsGatewayClient::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Submission\Channel\Isds\Gateway\SoapIsdsGatewayClient(
                    new \MyInvoice\Service\Submission\Channel\Isds\Gateway\SetConceptRequestWriter(),
                    $c->get(LoggerInterface::class),
                    null,
                ),
            \MyInvoice\Service\Submission\Channel\Epo\EpoAttemptStatusReader::class => fn (ContainerInterface $c)
                => $c->get(\MyInvoice\Service\Submission\Channel\Epo\EpoAttemptStatusRepository::class),
            \MyInvoice\Service\Submission\SubmissionArtifactResolver::class => fn (ContainerInterface $c)
                => $c->get(\MyInvoice\Service\Submission\DefaultSubmissionArtifactResolver::class),

            // F7 — AI extrakční brána (LlmGateway). PHP-DI s useAttributes(false)
            // neumí autowire interface → explicitní bind na router. Konkrétní klienti
            // (AnthropicClient), LlmProviderRegistry i ResidencyPolicy zůstávají autowired.
            \MyInvoice\Service\Import\LlmGatewayInterface::class => fn (ContainerInterface $c) => $c->get(\MyInvoice\Service\Import\LlmGatewayRouter::class),
            \MyInvoice\Service\Import\PdfBundleBoundaryGateway::class => fn (ContainerInterface $c) => $c->get(\MyInvoice\Service\Import\LlmGatewayRouter::class),
            \MyInvoice\Service\Ai\EmbeddingGatewayInterface::class => fn (ContainerInterface $c) => $c->get(\MyInvoice\Service\Ai\EmbeddingGatewayRouter::class),
            \MyInvoice\Service\Ai\LlmClassifierInterface::class => fn (ContainerInterface $c) => $c->get(\MyInvoice\Service\Ai\LlmClassifierRouter::class),
            \MyInvoice\Service\Accounting\Setup\AccountingSetupAiEnricherInterface::class => fn (ContainerInterface $c)
                => $c->get(\MyInvoice\Service\Accounting\Setup\AccountingSetupAiEnricher::class),
            \MyInvoice\Service\Ai\AiProviderHttpClient::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Ai\AiProviderHttpClient(
                $c->get(Connection::class),
                $c->get(\MyInvoice\Service\Import\LlmProviderRegistry::class),
                $c->get(\MyInvoice\Service\Import\ResidencyPolicy::class),
                $c->get(\MyInvoice\Service\Ai\AiDpaGate::class),
                $c->get(LoggerInterface::class),
            ),

            // Non-Anthropic klienti mají volitelný `?GuzzleHttp\Client $http = null`
            // (test seam). Autowire by ho vyplnil bare Guzzle (bez http_errors=false →
            // non-2xx by házelo výjimky) → definujeme explicitně s $http = null,
            // aby si klient postavil vlastní nakonfigurovaný Guzzle interně.
            \MyInvoice\Service\Import\AzureOpenAiClient::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Import\AzureOpenAiClient(
                $c->get(Connection::class),
                $c->get(\MyInvoice\Service\Auth\SecretEncryption::class),
                $c->get(LoggerInterface::class),
            ),
            \MyInvoice\Service\Import\OpenAiClient::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Import\OpenAiClient(
                $c->get(Connection::class),
                $c->get(\MyInvoice\Service\Auth\SecretEncryption::class),
                $c->get(LoggerInterface::class),
            ),
            \MyInvoice\Service\Import\GeminiClient::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Import\GeminiClient(
                $c->get(Connection::class),
                $c->get(\MyInvoice\Service\Auth\SecretEncryption::class),
                $c->get(LoggerInterface::class),
            ),
            // Ollama: guard a rasterizér mají volitelné test seamy (resolver, binárka),
            // OllamaClient volitelný Guzzle — proto explicitně, ať autowire nic nedosadí.
            \MyInvoice\Service\Ai\OllamaEndpointGuard::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Ai\OllamaEndpointGuard(
                managed: $c->get(\MyInvoice\Service\System\ManagedModeGuard::class)->isManaged(),
            ),
            \MyInvoice\Service\Import\PdfPageRasterizerInterface::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Import\PdfPageRasterizer($c->get(LoggerInterface::class)),
            \MyInvoice\Service\Import\OllamaClient::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Import\OllamaClient(
                $c->get(Connection::class),
                $c->get(\MyInvoice\Service\Auth\SecretEncryption::class),
                $c->get(LoggerInterface::class),
                $c->get(\MyInvoice\Service\Ai\OllamaEndpointGuard::class),
                $c->get(\MyInvoice\Service\Import\PdfPageRasterizerInterface::class),
                $c->get(\MyInvoice\Service\Import\PdfTotalExtractor::class),
            ),

            // "Upload PDF" bankovních výpisů — registry bank-specifických PDF parserů
            // (banky bez GPC/ABO exportu). PŘIDÁNÍ NOVÉ BANKY: nová třída implements
            // BankStatementPdfParserInterface a vlož ji do tohoto pole.
            \MyInvoice\Service\Bank\Pdf\BankStatementPdfParserRegistry::class => fn (ContainerInterface $c) => new \MyInvoice\Service\Bank\Pdf\BankStatementPdfParserRegistry([
                // Výpisy kreditních karet PŘED běžnými účty: parser běžného účtu téže banky
                // by je jinak přijal (ČSOB je tiskne stejným layoutem) a zaúčtoval na 221.
                $c->get(\MyInvoice\Service\Bank\Pdf\CreditCard\KbCreditCardStatementPdfParser::class),
                $c->get(\MyInvoice\Service\Bank\Pdf\CreditCard\RaiffeisenbankCreditCardStatementPdfParser::class),
                $c->get(\MyInvoice\Service\Bank\Pdf\CreditCard\CsobCreditCardStatementPdfParser::class),
                $c->get(\MyInvoice\Service\Bank\Pdf\CreditCard\ErsteCreditCardStatementPdfParser::class),
                // Revolut před českými bankami: popis jeho pohybu může nést název nebo BIC
                // české banky protistrany, jeho vlastní značky (Revolut Bank UAB, sloupec
                // „Datum (UTC)") výpis české banky nemá.
                $c->get(\MyInvoice\Service\Bank\Pdf\RevolutStatementPdfParser::class),
                $c->get(\MyInvoice\Service\Bank\Pdf\CreditasStatementPdfParser::class),
                $c->get(\MyInvoice\Service\Bank\Pdf\CsobStatementPdfParser::class),
                $c->get(\MyInvoice\Service\Bank\Pdf\CeskaSporitelnaStatementPdfParser::class),
                // Novější layout KB před starším: oba nesou patičku Komerční banky.
                $c->get(\MyInvoice\Service\Bank\Pdf\KbAccountStatementPdfParser::class),
                // Výpis vytištěný z internetového bankovnictví („Vytištěno dne … pro účet").
                $c->get(\MyInvoice\Service\Bank\Pdf\KbPrintedStatementPdfParser::class),
                $c->get(\MyInvoice\Service\Bank\Pdf\KbStatementPdfParser::class),
                $c->get(\MyInvoice\Service\Bank\Pdf\MonetaStatementPdfParser::class),
                $c->get(\MyInvoice\Service\Bank\Pdf\RaiffeisenbankStatementPdfParser::class),
            ]),
            \MyInvoice\Service\Bank\Connector\FioBankConnector::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Bank\Connector\FioBankConnector(
                    $c->get(\MyInvoice\Service\Bank\Connector\BankHttpClientFactory::class)->create('fio'),
                    $c->get(LoggerInterface::class)),
            \MyInvoice\Service\Bank\Connector\RaiffeisenbankPremiumClient::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Bank\Connector\RaiffeisenbankPremiumClient(
                    $c->get(\MyInvoice\Service\Bank\Connector\BankHttpClientFactory::class)->create('raiffeisenbank', new \GuzzleHttp\Handler\CurlHandler([
                        'handle_factory' => new \MyInvoice\Service\Bank\Connector\BankCertificateCurlFactory(),
                    ]))),
            \MyInvoice\Service\Bank\Connector\CsobBusinessConnectorClient::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Bank\Connector\CsobBusinessConnectorClient(
                    $c->get(\MyInvoice\Service\Bank\Connector\BankHttpClientFactory::class)->create('csob', new \GuzzleHttp\Handler\CurlHandler([
                        'handle_factory' => new \MyInvoice\Service\Bank\Connector\BankCertificateCurlFactory(),
                    ]))),
            \MyInvoice\Service\Bank\Connector\CreditasPremiumClient::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Bank\Connector\CreditasPremiumClient(
                    $c->get(\MyInvoice\Service\Bank\Connector\BankHttpClientFactory::class)->create('creditas', new \GuzzleHttp\Handler\CurlHandler([
                        'handle_factory' => new \MyInvoice\Service\Bank\Connector\BankCertificateCurlFactory(allowTokenOnly: true),
                    ])), $c->get(\MyInvoice\Service\Bank\Connector\BankHttpClientFactory::class)->diagnosticLogger()),
            \MyInvoice\Service\Bank\Connector\CreditasBankConnector::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Bank\Connector\CreditasBankConnector(
                    $c->get(\MyInvoice\Service\Bank\Connector\CreditasPremiumClient::class),
                    $c->get(\MyInvoice\Service\Bank\CreditasTransactionParser::class),
                    $c->get(LoggerInterface::class),
                ),
            \MyInvoice\Service\Bank\Connector\MonetaApiClient::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Bank\Connector\MonetaApiClient(
                    $c->get(\MyInvoice\Service\Bank\Connector\BankHttpClientFactory::class)->create('moneta')),
            \MyInvoice\Service\Bank\Connector\KbPlusApiClient::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Bank\Connector\KbPlusApiClient(
                    $c->get(\MyInvoice\Service\Bank\Connector\BankHttpClientFactory::class)->create('kb_plus'),
                    $c->get(ClockInterface::class),
                    $c->get(\MyInvoice\Service\Bank\Connector\BankHttpClientFactory::class)->diagnosticLogger(),
                    null,
                    $c->get(\MyInvoice\Service\Bank\Connector\BankBroker::class)),
            \MyInvoice\Service\Logbook\OdometerSource\Bmw\BmwCarDataClient::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Logbook\OdometerSource\Bmw\BmwCarDataClient(new \GuzzleHttp\Client()),
            \MyInvoice\Service\Auth\Oidc\OidcHttpClient::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Auth\Oidc\OidcHttpClient(new \GuzzleHttp\Client()),
            \MyInvoice\Service\Auth\Oidc\JwksCache::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Auth\Oidc\JwksCache($c->get(\MyInvoice\Service\Auth\Oidc\OidcHttpClient::class)),
            // Zdroje automatického stavu tachometru; nový zdroj se přidá sem.
            \MyInvoice\Service\Logbook\OdometerSource\OdometerSourceRegistry::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Logbook\OdometerSource\OdometerSourceRegistry([
                    $c->get(\MyInvoice\Service\Logbook\OdometerSource\Bmw\BmwCarDataProvider::class),
                ]),
            // Handlery společného OAuth callbacku (/api/oauth/callback); nová doména se přidá sem.
            \MyInvoice\Service\OAuth\OAuthCallbackRegistry::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\OAuth\OAuthCallbackRegistry([
                    $c->get(\MyInvoice\Service\Logbook\OdometerSource\OdometerOAuthCallbackHandler::class),
                    $c->get(\MyInvoice\Service\Bank\Connector\BankOAuthCallbackHandler::class),
                ]),
            \MyInvoice\Service\Bank\Connector\CsasApiClient::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Bank\Connector\CsasApiClient(
                    $c->get(\MyInvoice\Service\Bank\Connector\BankHttpClientFactory::class)->create('csas'),
                    filter_var($c->get(Config::class)->get('bank_connectors.csas.sandbox', false), FILTER_VALIDATE_BOOL),
                    $c->get(\MyInvoice\Service\Bank\Connector\BankHttpClientFactory::class)->diagnosticLogger(),
                    $c->get(\MyInvoice\Service\Bank\Connector\BankBroker::class)),
            // Banky přes aplikaci MyÚčta (ČS, KB+): klíče drží licenční server, jen pro spravované instalace.
            \MyInvoice\Service\Bank\Connector\BankBroker::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Bank\Connector\BankBroker(
                    $c->get(Config::class),
                    $c->get(\MyInvoice\Service\Bank\Connector\BankHttpClientFactory::class)->create('csas_broker'),
                    $c->get(\MyInvoice\Service\Auth\SecretEncryption::class),
                    static fn (): ?array => $c->get(\MyInvoice\Service\License\LicenseService::class)->licenseIdentity()),
            \MyInvoice\Service\Bank\Connector\KbPlusRegistrationClient::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Bank\Connector\KbPlusRegistrationClient(
                    $c->get(\MyInvoice\Service\Bank\Connector\BankHttpClientFactory::class)->create('kb_plus_registration', new \GuzzleHttp\Handler\CurlHandler([
                        'handle_factory' => new \MyInvoice\Service\Bank\Connector\BankCertificateCurlFactory(),
                    ])),
                    $c->get(\MyInvoice\Service\Bank\Connector\BankBroker::class)),
            \MyInvoice\Service\Bank\Connector\BankConnectorRegistry::class => fn (ContainerInterface $c)
                => new \MyInvoice\Service\Bank\Connector\BankConnectorRegistry([
                    $c->get(\MyInvoice\Service\Bank\Connector\CsasBankConnector::class),
                    $c->get(\MyInvoice\Service\Bank\Connector\FioBankConnector::class),
                    $c->get(\MyInvoice\Service\Bank\Connector\RaiffeisenbankConnector::class),
                    $c->get(\MyInvoice\Service\Bank\Connector\CsobBankConnector::class),
                    $c->get(\MyInvoice\Service\Bank\Connector\KbPlusConnector::class),
                    $c->get(\MyInvoice\Service\Bank\Connector\CreditasBankConnector::class),
                    $c->get(\MyInvoice\Service\Bank\Connector\MonetaBankConnector::class),
                ]),
        ]);

        $container = $builder->build();

        // Entity cache se resolvuje EAGERNĚ, na rozdíl od middleware. Důvod je
        // korektnost, ne výkon: registrace do WriteWatcheru musí proběhnout dřív,
        // než stihne poběžet první zápis. Kdyby se cache vytvořila až u prvního
        // čtení, zápis provedený před tím by neinvalidoval generaci v Redisu a
        // NÁSLEDUJÍCÍ request by dostal zastaralá data.
        //
        // Cena je jen konstrukce objektu — spojení do Redisu si RedisFactory
        // otevírá až při prvním použití.
        $container->get(\MyInvoice\Infrastructure\Cache\EntityCache::class);

        // Číselník státních svátků (migrace 1781). Lhůty podání se posouvají podle
        // § 33 odst. 4 daňového řádu a `CzechWorkingDays` je jejich jediný zdroj —
        // jenže je to statický helper volaný z desítek míst bez DI, takže mu zdroj
        // musí předat kontejner. Továrna je LÍNÁ: helper se používá i tam, kde by
        // otevírat spojení do databáze byla čistá režie.
        \MyInvoice\Service\Report\CzechWorkingDays::configure(
            static fn (): \MyInvoice\Service\Report\PublicHolidayProvider
                => $container->get(\MyInvoice\Repository\PublicHolidayRepository::class),
        );

        return $container;
    }

    /** @return App<ContainerInterface|null> */
    public static function buildApp(): App
    {
        $container = self::buildContainer();
        $config    = $container->get(Config::class);

        AppFactory::setContainer($container);

        $app = AppFactory::create();

        Routes::register($app);

        // AŽ ZA registrací: otisk cache se počítá z rout, které jsou reálně
        // v paměti tohohle procesu (viz enableRouteCache()).
        self::enableRouteCache($app, $config);

        // Slim 4 LIFO: poslední `add()` = NEJVĚTŠÍ vrstva = běží JAKO PRVNÍ.
        // Cílový order běhu (outside → inside):
        //   InternalErrorRedaction → ApiVersionRewrite → MaintenanceMode → IpAllowlist → FirstRunLock → TenantDomain → Auth → ApiRequestLog → SessionLock → RequireMfa → License → StorageQuotaReadOnly → DemoReadOnly → SupplierScope → Permission → ApiScope → RateLimit → CSRF → WebAuthnBodyLimit → Routing → BodyParsing → SubmissionEnvironment → Action
        // → add() v opačném pořadí (innermost první):
        //
        // ⚠️ Middleware se předávají jako CLASS-STRING, ne jako instance. Slim je pak
        // přidá přes addDeferred() a z kontejneru je vytáhne až ve chvíli, kdy k nim
        // request skutečně sestoupí. Předávat `$container->get(...)` znamenalo postavit
        // všech 14 (i s jejich stromy závislostí) na KAŽDÝ request — naměřeno +7,2 ms
        // a +79 načtených tříd, i když request skončil na 401 hned v první vrstvě.
        // Pořadí zůstává beze změny; líné je jen vytvoření instance.
        // Politika prostředí podání potřebuje argumenty trefené routy i rozparsované
        // tělo, proto jako jediná sedí UVNITŘ routingu a parsování.
        $app->add(\MyInvoice\Middleware\SubmissionEnvironmentMiddleware::class);
        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();
        $app->add(\MyInvoice\Middleware\PosGuestBodyLimitMiddleware::class);
        $app->add(WebAuthnBodyLimitMiddleware::class);               // limit raw WebAuthn credential před JSON parsingem
        $app->add(CsrfMiddleware::class);                            // potřebuje session z Auth (bearer skip)
        $app->add(RateLimitMiddleware::class);                       // chrání forgot/setup/login/ARES + per-user/per-token limity
        $app->add(ApiScopeMiddleware::class);                        // bearer-only: enforce read / read_write scope
        $app->add(PermissionMiddleware::class);                      // jemnozrnná route permission kontrola
        $app->add(\MyInvoice\Middleware\AppDemoAccessMiddleware::class);
        $app->add(SupplierScopeMiddleware::class);                   // multi-supplier scope (X-Supplier-Id / token's supplier_id)
        $app->add(DemoReadOnlyMiddleware::class);                    // demo: globální zákaz business mutací
        // H-10: vyčerpaná disková kvóta → 507 na zápisy, čtení projde. Sedí ZA
        // autentizací schválně: údaje o zaplnění se tak nedostanou anonymnímu
        // volajícímu a přihlášení (výjimka) stihne proběhnout dřív, než se
        // pravidlo uplatní. Bez `app.managed` a bez nastavené kvóty je to
        // konfigurační no-op — self-hosted instalace se nikdy nezamkne sama.
        $app->add(StorageQuotaReadOnlyMiddleware::class);            // 507 + X-Storage-Quota-* hlavičky
        $app->add(LicenseMiddleware::class);                         // E4: denní obnova tokenu + blokace komerčních modulů po expiraci
        $app->add(\MyInvoice\Middleware\PayrollInstanceMiddleware::class);
        $app->add(\MyInvoice\Middleware\StockInstanceMiddleware::class);
        $app->add(RequireMfaMiddleware::class);                      // assurance + povinný MFA setup (bearer skip)
        $app->add(SessionLockMiddleware::class);                     // autoritativní idle/manual lock browser session
        $app->add(ApiRequestLogMiddleware::class);                   // bearer-only: per-request log do api_request_log (nad scope/právy, ať jsou vidět i zamítnutá volání)
        $app->add(AuthMiddleware::class);                            // načte session nebo bearer token
        $app->add(DomainLoginSessionMiddleware::class);             // oddělená session klientského přihlášení
        $app->add(TenantDomainMiddleware::class);                   // Host autoritativně určí tenant před autentizací
        $app->add(FirstRunLockMiddleware::class);                    // 423 pokud users prázdná
        $app->add(IpAllowlistMiddleware::class);                     // outermost user mw
        // H-03: zámek údržby musí být PŘED autentizací (503 dostane i nepřihlášený)
        // a zároveň UVNITŘ ApiVersionRewrite, aby se výjimka pro /api/health testovala
        // na už přepsané cestě (jinak by /api/v1/health v údržbě spadlo na 503).
        $app->add(MaintenanceModeMiddleware::class);                 // 503 + Retry-After na vše kromě /api/health
        $app->add(new ApiVersionRewriteMiddleware());                // /api/v1/* → /api/* před vším ostatním
        // Nejvnější uživatelská vrstva: v produkci skryje text výjimky v 500
        // odpovědích všech vrstev pod ní a detail zaloguje pod request id.
        $app->add(\MyInvoice\Middleware\InternalErrorRedactionMiddleware::class);

        // Stack trace v odpovědích API na cizí infrastruktuře nemá co dělat,
        // takže `app.debug` ve spravované instalaci neplatí, i kdyby se do
        // konfigurace dostal.
        $displayErrors = (new \MyInvoice\Service\System\ManagedModeGuard($config))->effectiveFlag(
            \MyInvoice\Service\System\ManagedModeGuard::KEY_APP_DEBUG,
            (bool) $config->get('app.debug', false),
        );
        $errors = $app->addErrorMiddleware($displayErrors, true, true, $container->get(LoggerInterface::class));
        // Odpověď na nezachycenou výjimku nikdy nenese soubor, řádek ani trace
        // (ani s `app.debug`) a chybějící šifrovací klíč hlásí jako stav instance.
        $errors->setDefaultErrorHandler(new \MyInvoice\Http\ApiErrorHandler(
            $app->getCallableResolver(),
            $app->getResponseFactory(),
            $container->get(LoggerInterface::class),
        ));
        $errors->setErrorHandler(
            \PDOException::class,
            new \MyInvoice\Http\ForeignKeyConflictHandler($app->getResponseFactory(), $errors->getDefaultErrorHandler()),
            true,
        );

        return $app;
    }

    /**
     * Zapne FastRoute cache — předpočítané regexy pro routy.
     *
     * Bez ní se vzory parsují při KAŽDÉM requestu: naměřeno 10,2 ms dispatch
     * proti 1,5 ms s cache. Registrace rout se tím neušetří (Route objekty
     * vznikají vždy), ale kompilace regexů ano — a ta je tou drahou částí.
     *
     * INVALIDACE JMÉNEM SOUBORU: v názvu je otisk rout, které TENHLE proces
     * právě zaregistroval — identifikátor, metody a vzor každé z nich. Volá se
     * proto až ZA {@see Routes::register()}; Slim si cacheFile přečte líně, až
     * při prvním dispatchi, takže pozdější nastavení nic nerozbíjí.
     *
     * Otisk se dřív počítal z mtime + velikosti `Routes.php` a z `VERSION`,
     * tedy z metadat na disku. To je proti procesu, který má v opcache ještě
     * starý bytekód (nebo běží nad rozpracovaným swapem), slepé: disk už hlásí
     * novou verzi, ale proces registruje staré routy — a zapíše je pod jméno
     * nové. Ostatní procesy pak čtou mapping, kde `route757` znamená něco
     * jiného, než co mají v paměti, a aplikace tiše routuje na cizí handlery
     * (25. 8. 2026: `GET /api/dashboard/summary` končilo na `undoBatch`
     * s `invalid_batch`). Otisk z živých rout tuhle skulinu zavírá: proces se
     * starým kódem si sáhne na jiný soubor a ten správný nezamoří.
     *
     * Selhání je vždy tiché a bezpečné: bez cache aplikace jen běží pomaleji.
     *
     * @param App<ContainerInterface|null> $app
     */
    private static function enableRouteCache(App $app, Config $config): void
    {
        try {
            if ((bool) $config->get('cache.routes_enabled', true) === false) {
                return;
            }
            // Pod PHPUnitem ne: testy staví aplikaci tisíckrát a sdílený soubor
            // by mezi nimi přenášel stav.
            if (defined('PHPUNIT_COMPOSER_INSTALL')) {
                return;
            }

            $collector = $app->getRouteCollector();
            $signature = '';
            foreach ($collector->getRoutes() as $identifier => $route) {
                $signature .= $identifier . ' ' . implode(',', $route->getMethods())
                    . ' ' . $route->getPattern() . "\n";
            }
            if ($signature === '') {
                return; // routy ještě nejsou zaregistrované — cache by byla prázdná
            }

            $fingerprint = substr(hash('xxh128', $signature), 0, 16);
            $dir = ($config->dataDir() ?? self::rootDir())
                . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache';
            if (!is_dir($dir) && !@mkdir($dir, 0o775, true) && !is_dir($dir)) {
                return;
            }
            if (!is_writable($dir)) {
                return;
            }

            $cacheFile = $dir . DIRECTORY_SEPARATOR . 'routes-' . $fingerprint . '.php';

            // Nový otisk → ukliď cache předchozích verzí, ať se v data adresáři
            // nehromadí po každém deployi jeden soubor navíc.
            if (!is_file($cacheFile)) {
                foreach (glob($dir . DIRECTORY_SEPARATOR . 'routes-*.php') ?: [] as $stale) {
                    @unlink($stale);
                }
            }

            $collector->setCacheFile($cacheFile);
        } catch (\Throwable) {
            // Cache je optimalizace — nikdy nesmí bránit startu aplikace.
        }
    }

    /**
     * Resolve class names ze slotů cfg.bank_email.notice_parsers na instance.
     * Validaci (interface, prázdný/duplicitní key) dělá konstruktor
     * BankEmailNoticeParserRepository — tady se jen vypínají sloty (null/false/'').
     *
     * @return list<object>
     */
    private static function bankEmailNoticeParsers(ContainerInterface $container, Config $config): array
    {
        $classes = $config->get('bank_email.notice_parsers', []);
        if (!is_array($classes) || $classes === []) {
            throw new \RuntimeException('cfg.bank_email.notice_parsers musí být neprázdná mapa parser slot => class.');
        }

        $parsers = [];
        foreach ($classes as $class) {
            if ($class === null || $class === false || trim((string) $class) === '') {
                continue; // slot vypnutý přes cfg.php
            }
            $parsers[] = $container->get(trim((string) $class));
        }

        return $parsers;
    }

    private static function resolveLogLevel(string $level): \Monolog\Level
    {
        return match (strtolower($level)) {
            'debug'   => \Monolog\Level::Debug,
            'info'    => \Monolog\Level::Info,
            'notice'  => \Monolog\Level::Notice,
            'warning' => \Monolog\Level::Warning,
            'error'   => \Monolog\Level::Error,
            default   => \Monolog\Level::Info,
        };
    }
}
