<?php

declare(strict_types=1);

namespace MyInvoice\Action\Settings;

use MyInvoice\Http\Json;
use MyInvoice\Service\Invoice\DefaultInvoiceNote;
use MyInvoice\Service\Invoice\InvoiceNumberFormat;
use MyInvoice\Service\Invoice\ProformaPaymentDocuments;
use MyInvoice\Service\Tax\TaxOfficeCatalog;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\LicenseMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\SupplierPaymentQrSettingsRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\OperationalSettingsAccess;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Accounting\AccountingFrameworkException;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Bank\CurrencyBankAccountFields;
use MyInvoice\Service\Bank\OwnBankAccountRegistrar;
use MyInvoice\Service\Codebook\UnitPrecision;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\License\LicenseCapacityGate;
use MyInvoice\Service\License\LicenseCompanyLimitExceeded;
use MyInvoice\Service\License\LicensePayrollLimitExceeded;
use MyInvoice\Service\Mail\RecipientResolver;
use MyInvoice\Service\Mail\SafeLogoPath;
use MyInvoice\Service\Payroll\PayrollEmployerLegacyIdentifierCarryOver;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Service\PurchaseInvoice\PurchaseNumberSeries;
use MyInvoice\Service\PurchaseInvoice\PurchaseNumberingDate;
use MyInvoice\Service\Epo\EpoStepUpService;
use MyInvoice\Service\Epo\EpoSubmissionException;
use MyInvoice\Service\Supplier\SupplierCarryOver;
use MyInvoice\Service\Supplier\SupplierBrandingSettings;
use MyInvoice\Service\Supplier\SupplierInvoiceDefaults;
use MyInvoice\Service\Supplier\SupplierCreator;
use MyInvoice\Service\Supplier\SupplierDirectory;
use MyInvoice\Service\Supplier\SupplierDirectoryQuery;
use MyInvoice\Service\Supplier\SupplierInitializer;
use MyInvoice\Service\Supplier\SupplierPersonTitle;
use MyInvoice\Service\Supplier\SupplierResponseFields;
use MyInvoice\Service\Tax\Return\TaxpayerTypeCodebook;
use MyInvoice\Service\Tax\Return\AccountingDecreeService;
use MyInvoice\Service\Payroll\PayrollInstanceAvailability;
use MyInvoice\Service\Stock\StockAccountingMethod;
use MyInvoice\Service\Stock\StockAccountingMethodSettings;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockInstanceAvailability;
use MyInvoice\Service\Tenant\CrossSupplierCopyPolicy;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Settings — multi-supplier + currencies (per-supplier bankovní účty).
 *
 *   GET  /api/settings/supplier             — aktuální supplier (X-Supplier-Id)
 *   PUT  /api/settings/supplier             — update aktuálního (admin)
 *   GET  /api/suppliers                     — list všech (pro switcher)
 *   POST /api/suppliers                     — nový supplier (admin)
 *   GET  /api/suppliers/{id}                — detail
 *   PUT  /api/suppliers/{id}                — update (admin)
 *   DELETE /api/suppliers/{id}              — smaz (admin, jen pokud nemá data)
 *   GET  /api/settings/currencies           — currencies aktuálního supplier
 *   PUT  /api/settings/currencies/{id}      — update (admin, jen vlastní supplier)
 */
final class SettingsAction
{
    private const UNIT_DECIMALS_ERROR = 'Desetinná místa množství musí být 0 až 3, nebo prázdné (bez omezení).';

    /**
     * Číselné a datumové sloupce `supplier`, které formulář nastavení pošle jako
     * prázdný řetězec, když uživatel pole vymaže. Striktní MariaDB '' do INT/DECIMAL/DATE
     * odmítne (1366 Incorrect value) a celé uložení firmy spadne na 500.
     * Hodnota v mapě je to, co se místo prázdného pole uloží (nullable sloupec → NULL).
     */
    private const SUPPLIER_BLANK_VALUES = [
        'oss_valid_from' => null,
        'oss_valid_to' => null,
        'tax_entity_status_date' => null,
    ];

    /** NOT NULL sloupce bez smysluplné prázdné hodnoty: prázdné pole nechá uloženou hodnotu. */
    private const SUPPLIER_BLANK_KEEPS_CURRENT = [
        'country_id', 'default_currency_id', 'default_vat_rate_id',
        'reminder_days_after_due', 'fiscal_year_start_month',
    ];

    /**
     * Sloupce s FK RESTRICT na `currencies`, které brání smazání měny. Seznam musí
     * pokrýt všechny RESTRICT reference, jinak DELETE skončí chybou DB (hlídá test).
     * Klíč skupiny určuje hlášku uživateli.
     *
     * @var array<string, array<string, list<string>>>
     */
    /** Šířky textových sloupců `currencies` mimo bankovní údaje: pole => [popisek, znaků]. */
    private const CURRENCY_TEXT_LIMITS = [
        'label' => ['Název účtu', 60], 'symbol' => ['Symbol měny', 8],
        'name_cs' => ['Český název měny', 60], 'name_en' => ['Anglický název měny', 60],
    ];

    public const CURRENCY_DELETE_BLOCKERS = [
        'documents' => [
            'invoices' => ['currency_id'],
            'purchase_invoices' => ['currency_id', 'payment_currency_id'],
            'projects' => ['currency_id'],
            'recurring_invoice_templates' => ['currency_id'],
            'purchase_orders' => ['currency_id'],
            'sales_orders' => ['currency_id'],
            'sales_quotes' => ['currency_id'],
        ],
        'clients' => ['clients' => ['currency_default_id']],
        'supplier' => ['supplier' => ['default_currency_id']],
        'bank_connections' => ['bank_connections' => ['currency_id']],
    ];

    /** Odvozené cache s FK RESTRICT na `currencies`: přepočítají se z dokladů, při smazání nevyužité měny se zahodí. */
    public const CURRENCY_DELETE_CACHES = [
        'client_revenue_cache' => 'currency_id',
        'project_revenue_cache' => 'currency_id',
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly InvoicePdfRenderer $pdf,
        private readonly Config $config,
        // Výchozí nastavení nové firmy — sdílené s prvotním setupem (SetupAction).
        private readonly SupplierInitializer $supplierInitializer,
        private readonly \MyInvoice\Repository\UserSupplierRepository $userSuppliers,
        // Epic F1: při zapnutí podvojného účetnictví naseedujeme směrnou osnovu.
        private readonly \MyInvoice\Service\Accounting\ChartOfAccountsSeeder $coaSeeder,
        private readonly \MyInvoice\Repository\AccountingModeRepository $accountingModes,
        private readonly \MyInvoice\Service\Accounting\Activation\PendingBackfillCounter $pendingBackfill,
        private readonly \MyInvoice\Service\Invoice\VarsymbolSeriesCollisionChecker $seriesCollisions,
        // SEC-01: brání „nárokování" cizího bankovního účtu do currencies.
        private readonly \MyInvoice\Repository\BankStatementOwnershipResolver $bankOwnership,
        // E4: atomický licenční limit počtu firem při zakládání dodavatele.
        private readonly LicenseCapacityGate $licenseCapacity,
        // VH-01: sdílená zápisová cesta do supplier_vat_status_history.
        private readonly \MyInvoice\Service\Vat\VatStatusService $vatStatus,
        private readonly \MyInvoice\Service\Vat\VatStatusGuard $vatStatusGuard,
        private readonly \MyInvoice\Service\Payroll\PayrollModuleAccess $payrollAccess,
        // MZ-03: legacy identifikátory odvodů PO se se zapnutými Mzdami přenesou do Mezd
        // a smažou až potom (viz updateSupplierById()).
        private readonly PayrollEmployerLegacyIdentifierCarryOver $employerIdentifiers,
        // Zastoupení daňovým poradcem (§29/2 DŘ) — jen ke čtení historie do respondSupplier();
        // zápis jde přes TaxRepresentationAction (samostatná historizovaná evidence, vzor VH-01).
        private readonly \MyInvoice\Service\Tax\Return\TaxRepresentationService $taxRepresentation,
        private readonly SupplierPaymentQrSettingsRepository $paymentQrSettings,
        private readonly SupplierCreator $supplierCreator,
        private readonly SupplierDirectory $supplierDirectory,
        private readonly \MyInvoice\Service\Accounting\FiscalYearStartChanger $fiscalYearStart,
        // Převzetí AI klíče a certifikátu ze stávajících firem do nové firmy.
        private readonly SupplierCarryOver $carryOver,
        private readonly EpoStepUpService $stepUp,
        private readonly AccountingFrameworkService $accountingFramework,
        private readonly AccountingDecreeService $accountingDecree,
        private readonly SupplierBrandingSettings $brandingSettings,
        private readonly \MyInvoice\Service\Tenant\SupplierAccessResolver $supplierAccess,
        private readonly \MyInvoice\Service\System\CompanyPurgeService $companyPurge,
        private readonly \Psr\Log\LoggerInterface $diagnostics,
        // Zaškrtávátka auto_post_* ovládají úroveň document.* v Automatice účtování.
        private readonly \MyInvoice\Service\Accounting\AutoPostingPolicyService $autoPostingPolicy,
    ) {}

    /**
     * SEC-01: číslo účtu (resp. IBAN) evidované jinou firmou nesmí jít uložit.
     * Vlastní účet nemohou mít dvě firmy současně a útok na bankovní výpisy
     * začínal právě tím, že si útočník do své měny zapsal cizí (z faktur veřejně
     * známé) číslo účtu. Vrací chybovou odpověď, nebo NULL když je vše v pořádku.
     *
     * @param array<string,mixed> $body
     */
    private function rejectForeignBankAccount(Request $request, Response $response, int $sid, array $body): ?Response
    {
        if (!array_key_exists('account_number', $body) && !array_key_exists('iban', $body)) {
            return null;
        }
        $account = trim((string) ($body['account_number'] ?? ''));
        $iban    = trim((string) ($body['iban'] ?? ''));
        $acc  = $account !== '' ? $account : null;
        $ibn  = $iban !== '' ? $iban : null;

        if ($this->bankOwnership->accountClaimedByOtherSupplier($sid, $acc, $ibn)) {
            $this->log($request, 'currency.foreign_account_rejected', null, [
                'account_number' => $account,
                'iban'           => $iban,
                'reason'         => 'claimed_by_other_supplier',
            ]);

            return Json::error(
                $response,
                'account_claimed',
                'Tento bankovní účet už je evidovaný u jiné firmy. Opravte číslo účtu, nebo ho nejdřív odeberte tam.',
                409,
            );
        }

        // SEC-01 (2. kolo): účet zatím nikdo nemá v currencies, ale v DB k němu leží
        // výpisy cizí/nejasné firmy → nesmí si ho zabrat kdokoliv kdo přijde první.
        if ($this->bankOwnership->accountBlockedByForeignStatements($sid, $acc, $ibn)) {
            $this->log($request, 'currency.foreign_account_rejected', null, [
                'account_number' => $account,
                'iban'           => $iban,
                'reason'         => 'foreign_statements',
            ]);

            return Json::error(
                $response,
                'account_has_foreign_statements',
                'K tomuto účtu jsou v systému bankovní výpisy jiné firmy. Přiřazení účtu musí potvrdit správce.',
                409,
            );
        }

        return null;
    }

    /**
     * Varianta {@see rejectForeignBankAccount()} pro zakládání firmy, kde bankovní
     * účet chodí zanořený v `bank_account` a supplier ještě nemá id (porovnává se
     * proti všem firmám). SEC-01, 2. kolo: bez tohohle šlo guard v updateCurrency
     * obejít prostým POST /api/suppliers s cizím účtem.
     *
     * @param array<string,mixed> $body
     */
    private function rejectForeignBankAccountOnCreate(Request $request, Response $response, array $body): ?Response
    {
        $bank = isset($body['bank_account']) && is_array($body['bank_account']) ? $body['bank_account'] : null;
        if ($bank === null) {
            return null;
        }

        return $this->rejectForeignBankAccount($request, $response, 0, [
            'account_number' => (string) ($bank['account_number'] ?? ''),
            'iban'           => (string) ($bank['iban'] ?? ''),
        ]);
    }

    /** Aktuální supplier (z X-Supplier-Id middleware). */
    public function getSupplier(Request $request, Response $response): Response
    {
        $id = (int) $request->getAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0);
        return $this->respondSupplier($request, $response, $id);
    }

    /** Update aktuálního supplier (admin). */
    public function updateSupplier(Request $request, Response $response): Response
    {
        $id = (int) $request->getAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0);
        return $this->updateSupplierById($request, $response, ['id' => (string) $id]);
    }

    /** GET /api/suppliers — list pro switcher. Epic F0: uživatel s membership vidí jen přiřazené firmy. */
    public function listSuppliers(Request $request, Response $response): Response
    {
        $allowed = $this->listableSupplierIds($request);
        if ($allowed === null) {
            return Json::ok($response, []);
        }
        $where   = '';
        $params  = [];
        if ($allowed !== []) {
            $where  = ' WHERE s.id IN (' . implode(',', array_fill(0, count($allowed), '?')) . ')';
            $params = $allowed;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT s.id, s.company_name, s.display_name, s.ic, s.dic, s.is_vat_payer,
                    s.email, s.accounting_mode, c.iso2 AS country_iso,
                    (SELECT COUNT(*) FROM clients cl  WHERE cl.supplier_id  = s.id) AS clients_count,
                    (SELECT COUNT(*) FROM invoices i  WHERE i.supplier_id   = s.id) AS invoices_count
               FROM supplier s
               JOIN countries c ON c.id = s.country_id'
            . $where .
            ' ORDER BY s.id'
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id']             = (int) $r['id'];
            $r['is_vat_payer']   = (bool) $r['is_vat_payer'];
            $r['clients_count']  = (int) $r['clients_count'];
            $r['invoices_count'] = (int) $r['invoices_count'];
        }
        return Json::ok($response, $rows);
    }

    /**
     * GET /api/suppliers/directory — seznam firem pro správu firem s řazením, filtry
     * a urgencí ({@see SupplierDirectory}). Rozsah firem je tentýž jako u přepínače
     * ({@see listableSupplierIds()}). Interní endpoint pro UI, ne veřejné API.
     */
    public function supplierDirectory(Request $request, Response $response): Response
    {
        if (RequestAuthorization::isBearerAuth($request) || RequestAuthorization::isClientType($request)) {
            return Json::error($response, 'forbidden', 'Přehled firem není dostupný.', 403);
        }
        $allowed = $this->listableSupplierIds($request);
        if ($allowed === null) {
            return Json::ok($response, []);
        }

        return Json::ok($response, $this->supplierDirectory->list(
            $allowed === [] ? null : $allowed,
            SupplierDirectoryQuery::fromArray($request->getQueryParams()),
            new \DateTimeImmutable(),
        ));
    }

    /**
     * Firmy, které smí volající vypsat: [] = bez omezení, null = nic (fail-closed).
     *
     * @return list<int>|null
     */
    private function listableSupplierIds(Request $request): ?array
    {
        $user    = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $boundSupplierId = $this->boundSupplierId($request);
        // Bound PAT je autoritativní i pro globálního admina. Bez omezení zde by
        // token vydaný pro jedinou firmu přes switcher vypsal všechny tenanty.
        $allowed = $boundSupplierId !== null
            ? [$boundSupplierId]
            : (RequestAuthorization::isSuperadmin($request)
                ? []
                : $this->userSuppliers->allowedSupplierIds((int) ($user['id'] ?? 0)));
        // Epic F6 (H3): client bez membershipu = prázdný seznam (fail-closed),
        // ne fail-open "bez omezení" jako u legacy rolí.
        if (RequestAuthorization::isClientType($request) && $allowed === []) {
            return null;
        }

        if ($allowed === [] && RequestAuthorization::isSuperadmin($request)) {
            $allowed = array_map('intval', $this->db->pdo()->query('SELECT id FROM supplier ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
        }
        $allowed = $this->supplierAccess->filterAllowedSupplierIds($request, $allowed);
        return $allowed !== [] ? $allowed : null;
    }

    /**
     * GET /api/settings/mode-switch-preview — kolik historických dokladů (pokladna,
     * vydané/přijaté faktury) čeká na doúčtování do deníku (audit 2026-07, nález G5).
     * Slouží FE confirm dialogu PŘED přepnutím accounting_mode na 'double_entry' —
     * počty platí bez ohledu na aktuální režim firmy (co by po přepnutí zbylo
     * nedoúčtované). Backfill samotný běží mimo web (CLI skripty
     * api/bin/backfill-accounting.php a api/bin/backfill-cash-accounting.php).
     */
    public function modeSwitchPreview(Request $request, Response $response): Response
    {
        if (!$this->guard($request, $response, $err)) return $err;
        $id = (int) $request->getAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0);
        if ($id <= 0) return Json::error($response, 'not_found', 'Supplier nenalezen.', 404);
        return Json::ok($response, $this->pendingAccountingBackfillCounts($id));
    }

    /**
     * @return array{cash_documents:int, invoices:int, purchase_invoices:int, bank_transactions:int, total:int}
     */
    private function pendingAccountingBackfillCounts(int $supplierId): array
    {
        return $this->pendingBackfill->count($supplierId);
    }

    /**
     * GET /api/suppliers/{id}. Epic F0: firma mimo membership → 404 (konvence pro cizí entity).
     *
     * Route mapa sem pouští už s `profile` READ (endpoint patří k přepínači firem),
     * plný detail ale dostane jen ten, kdo smí číst nastavení TÉTO firmy: aktuální firma
     * požadavku a `settings.company` READ, nebo globální správce. Ostatním jde stejný
     * bezpečný výřez jako v seznamu firem, ne 403, aby se nerozbili stávající volající.
     */
    public function getSupplierById(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        if ($this->membershipDenies($request, $id)) {
            return Json::error($response, 'not_found', 'Supplier nenalezen.', 404);
        }

        $currentId = (int) $request->getAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0);
        $full = RequestAuthorization::isSuperadmin($request)
            || ($id === $currentId && RequestAuthorization::allows($request, 'settings.company', AccessLevel::READ));

        return $this->respondSupplier($request, $response, $id, !$full);
    }

    /** Epic F0: true = supplier je mimo bound PAT nebo membership. Nebound globální admin vidí vše. */
    private function membershipDenies(Request $request, int $supplierId): bool
    {
        if ($supplierId <= 0) return true;
        $boundSupplierId = $this->boundSupplierId($request);
        if ($boundSupplierId !== null) {
            if ($supplierId !== $boundSupplierId) return true;
        } elseif (!RequestAuthorization::isSuperadmin($request)) {
            // Stejně jako SupplierAccessResolver: kdo není globální správce, smí jen
            // do přiřazené firmy; bez členství nesmí nikam (fail-closed).
            $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
            if (!in_array($supplierId, $this->userSuppliers->allowedSupplierIds((int) ($user['id'] ?? 0)), true)) return true;
        }
        // Členství výše; doména a povinné SSO cílové firmy platí pro každého včetně správce.
        return $this->supplierAccess->filterAllowedSupplierIds($request, [$supplierId]) === [];
    }

    private function boundSupplierId(Request $request): ?int
    {
        $apiToken = $request->getAttribute(AuthMiddleware::ATTR_API_TOKEN);
        if (!is_array($apiToken) || ($apiToken['supplier_id'] ?? null) === null) {
            return null;
        }
        $supplierId = (int) $apiToken['supplier_id'];
        return $supplierId > 0 ? $supplierId : null;
    }

    /** POST /api/suppliers — nový supplier (admin). */
    public function createSupplier(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::canCreateSupplier($request)) {
            return Json::error($response, 'forbidden_permission', 'Pro tuto akci nemáte oprávnění.', 403);
        }

        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $creatorUserId = (int) ($user['id'] ?? 0);
        $assignCreator = !RequestAuthorization::isSuperadmin($request);

        $b = (array) ($request->getParsedBody() ?? []);
        try {
            $carryOver = CrossSupplierCopyPolicy::allows($this->config)
                ? SupplierCarryOver::parse($b['carry_over'] ?? null)
                : null;
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 400);
        }
        unset($b['carry_over']);
        if (array_key_exists('person_title', $b)) {
            try {
                $b['person_title'] = SupplierPersonTitle::normalize($b['person_title']);
            } catch (\InvalidArgumentException $e) {
                return Json::error($response, 'validation_failed', $e->getMessage(), 400);
            }
        }

        $required = ['company_name', 'street', 'city', 'zip', 'email'];
        foreach ($required as $f) {
            if (trim((string) ($b[$f] ?? '')) === '') {
                return Json::error($response, 'validation_failed', "Pole '$f' je povinné.", 400);
            }
        }

        if (isset($b['bank_account']) && is_array($b['bank_account'])
            && ($bankErrors = CurrencyBankAccountFields::validationErrors($b['bank_account'])) !== []) {
            return Json::error($response, 'validation_failed', (string) reset($bankErrors)[0], 422, ['fields' => array_combine(
                array_map(static fn (string $field): string => 'bank_account.' . $field, array_keys($bankErrors)),
                array_values($bankErrors),
            )]);
        }

        // SEC-01: cizí bankovní účet nesmí projít ani přes zakládání nové firmy
        // (createSupplier píše do currencies tytéž sloupce jako updateCurrency).
        if (($claimed = $this->rejectForeignBankAccountOnCreate($request, $response, $b)) !== null) {
            return $claimed;
        }

        // Převzetí z ostatních firem jen z přihlášené relace, stejně jako hromadné
        // akce, které kopíruje. Certifikát navíc chce tentýž step-up jako jeho
        // sdílení v trezoru; ověří se PŘED založením, aby odmítnutí nenechalo
        // firmu napůl hotovou.
        if ($carryOver !== null) {
            if (!RequestAuthorization::isSessionAuth($request) || $creatorUserId <= 0) {
                return Json::sessionRequired($response, 'Převzetí ze stávajících firem lze potvrdit jen z webového rozhraní.');
            }
            if ($carryOver['certificate_ids'] !== []) {
                try {
                    $this->stepUp->verify($request, $creatorUserId, $carryOver['step_up'], 'credential_supplier_access');
                } catch (EpoSubmissionException $e) {
                    return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
                }
            }
        }

        $isVatPayer = SupplierCreator::isVatPayer($b);

        try {
            $newSupplierId = $this->supplierCreator->create($b, $creatorUserId, $assignCreator);
        } catch (LicenseCompanyLimitExceeded) {
            return Json::error($response, 'license_company_limit',
                'Byl dosažen počet firem podle vaší licence. Rozšiřte předplatné na myucto.cz.', 403);
        } catch (\Throwable $e) {
            return Json::internalError($response, 'create_failed', 'Vytvoření supplier selhalo: ' . $e->getMessage(), 500);
        }

        // Po commitu (mimo DB transakci — síťová volání na ARES a registr plátců):
        // obohacení, srovnání režimu s právní formou, účetní období, výchozí
        // automatika účtování, zdaňovací období. Plátcovství už je rozhodnuté výš,
        // proto se předává výslovně — registr ho nepřepisuje (u IO by jinak mohl).
        $this->supplierInitializer->completeAfterCommit(
            $newSupplierId,
            ['is_vat_payer' => $isVatPayer] + $b,
            $creatorUserId > 0 ? $creatorUserId : null,
        );

        $this->log($request, 'supplier.created', $newSupplierId, ['company_name' => $b['company_name'], 'ic' => $b['ic'] ?? null]);
        if ($carryOver === null) {
            return Json::ok($response, ['id' => $newSupplierId], 201);
        }

        // Firma už stojí; nepovedené převzetí se jen ohlásí v odpovědi.
        return Json::ok($response, [
            'id'                => $newSupplierId,
            'carry_over_result' => $this->carryOver->apply(
                $request,
                $newSupplierId,
                $carryOver,
                $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
                $request->getHeaderLine('User-Agent'),
            ),
        ], 201);
    }

    /** PUT /api/suppliers/{id} (admin; výjimka stock_enabled/stock_auto_issue níže). */
    /** @param array<string,mixed> $body */
    private function taxOfficeError(int $supplierId, array $body): ?string
    {
        $stmt = $this->db->pdo()->prepare('SELECT financial_office_code, workplace_code FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $stored = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        $office = trim((string) (array_key_exists('financial_office_code', $body) ? $body['financial_office_code'] : ($stored['financial_office_code'] ?? '')));
        $workplace = trim((string) (array_key_exists('workplace_code', $body) ? $body['workplace_code'] : ($stored['workplace_code'] ?? '')));
        if ($office !== '' && TaxOfficeCatalog::officeName($office) === null) {
            return 'Kód finančního úřadu ' . $office . ' není v číselníku EPO. Vyberte úřad ze seznamu '
                . '(např. 451 pro Prahu; čtyřmístné kódy patří jen mzdovým podáním).';
        }
        if ($workplace !== '' && TaxOfficeCatalog::officeOfWorkplace($workplace) === null) {
            return 'Kód územního pracoviště ' . $workplace . ' není v číselníku EPO. Vyberte pracoviště ze seznamu.';
        }
        if ($workplace !== '' && TaxOfficeCatalog::officeOfWorkplace($workplace) !== ltrim($office, '0')) {
            return 'Územní pracoviště ' . $workplace . ' nepatří k vybranému finančnímu úřadu' . ($office !== '' ? ' ' . $office : '')
                . '. Vyberte pracoviště tohoto úřadu.';
        }
        return null;
    }

    public function updateSupplierById(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) return Json::error($response, 'validation_failed', 'Neplatné id.', 400);

        $body = (array) ($request->getParsedBody() ?? []);
        if ((array_key_exists('client_ai_extraction_enabled', $body) || array_key_exists('client_ai_extraction_monthly_limit', $body))
            && (RequestAuthorization::isClientType($request)
                || !RequestAuthorization::allows($request, 'settings.ai_provider', AccessLevel::WRITE))) {
            return Json::error($response, 'forbidden', 'Povolení AI vytěžení klientům smí měnit pouze správce AI nastavení.', 403);
        }
        if (array_key_exists('client_ai_extraction_enabled', $body) && !is_bool($body['client_ai_extraction_enabled'])) {
            return Json::error($response, 'validation_failed', 'client_ai_extraction_enabled musí být boolean.', 400);
        }
        if (array_key_exists('client_ai_extraction_monthly_limit', $body)
            && (!is_int($body['client_ai_extraction_monthly_limit']) || $body['client_ai_extraction_monthly_limit'] < 0 || $body['client_ai_extraction_monthly_limit'] > 100000)) {
            return Json::error($response, 'validation_failed', 'Měsíční limit klientského AI vytěžení musí být celé číslo od 0 do 100000.', 400);
        }
        $blankError = self::normalizeSupplierBlankFields($body);
        if ($blankError !== null) {
            return Json::error($response, 'validation_failed', $blankError, 400);
        }

        if (!$this->db->hasColumn('supplier', 'oss_enabled')) {
            $ossFields = ['oss_enabled', 'oss_valid_from', 'oss_valid_to', 'oss_identification_country', 'oss_return_currency'];
            $wantsOss = !empty($body['oss_enabled']);
            foreach (['oss_valid_from', 'oss_valid_to', 'oss_identification_country'] as $field) {
                if (trim((string) ($body[$field] ?? '')) !== '') {
                    $wantsOss = true;
                }
            }
            if ($wantsOss) {
                return Json::error($response, 'migration_required',
                    'Nastavení OSS vyžaduje databázovou migraci 0137_oss_foundation.sql. Spusťte php api/bin/migrate.php.', 409);
            }
            foreach ($ossFields as $field) {
                unset($body[$field]);
            }
        }

        // Sklad (Epic SKLAD): stock_enabled/stock_auto_issue/stock_in_transit_from smí
        // přepínat i účetní, ne jen admin — cílený bypass guard() JEN pro tato pole
        // (least-invasive: guard() zůstává admin-only pro všechno ostatní; sem se
        // accountant dostane pouze pokud body neobsahuje NIC jiného než tato pole).
        $stockOnlyFields = ['stock_enabled', 'stock_auto_issue', 'stock_in_transit_from'];
        $isStockOnlyUpdate = $body !== [] && array_diff(array_keys($body), $stockOnlyFields) === [];
        if ($isStockOnlyUpdate) {
            if (!RequestAuthorization::allows($request, 'stock', AccessLevel::WRITE)) {
                return Json::error($response, 'forbidden', 'Pouze admin nebo účetní.', 403);
            }
        } elseif (!$this->guard($request, $response, $err)) {
            return $err;
        }

        if ($this->membershipDenies($request, $id)) {
            return Json::error($response, 'not_found', 'Supplier nenalezen.', 404);
        }

        $hasAccountingFramework = array_key_exists('accounting_framework', $body);
        $hasAccountingFrameworkDate = array_key_exists('accounting_framework_effective_from', $body);
        if ($hasAccountingFramework !== $hasAccountingFrameworkDate) {
            return Json::error(
                $response,
                'accounting_framework_pair_required',
                'Účetní rámec a datum účinnosti musí být zadány společně.',
                400,
            );
        }
        $accountingFramework = null;
        $accountingFrameworkEffectiveFrom = null;
        if ($hasAccountingFramework) {
            if (!is_string($body['accounting_framework'])
                || !is_string($body['accounting_framework_effective_from'])
            ) {
                return Json::error(
                    $response,
                    'accounting_framework_pair_required',
                    'Účetní rámec a datum účinnosti musí být textové hodnoty.',
                    400,
                );
            }
            $accountingFramework = trim($body['accounting_framework']);
            $accountingFrameworkEffectiveFrom = trim($body['accounting_framework_effective_from']);
        }

        try {
            $body = SupplierBrandingSettings::validate($body, blankColorUsesDefault: true);
            $body = SupplierInvoiceDefaults::validate($body);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 400);
        }

        // Široká správa firmy nesmí obnovit odvolané provozní oprávnění.
        // Starší formuláře posílají i nezměněné hodnoty; ty odstraňujeme z UPDATE.
        foreach ([
            [OperationalSettingsAccess::paymentQr($request), SupplierPaymentQrSettingsRepository::FIELDS],
            [OperationalSettingsAccess::branding($request), SupplierBrandingSettings::FIELDS],
            [OperationalSettingsAccess::invoiceDefaults($request), SupplierInvoiceDefaults::FIELDS],
        ] as [$allowedArea, $fields]) {
            if ($allowedArea) continue;
            $postedFields = array_values(array_intersect($fields, array_keys($body)));
            if ($postedFields === []) continue;
            $current = $this->db->pdo()->prepare('SELECT ' . implode(', ', $postedFields) . ' FROM supplier WHERE id = ?');
            $current->execute([$id]);
            $stored = $current->fetch(\PDO::FETCH_ASSOC);
            foreach ($postedFields as $field) {
                $same = $stored !== false && (in_array($field, SupplierInvoiceDefaults::FIELDS, true)
                    ? SupplierInvoiceDefaults::sameValue($field, $body[$field], $stored[$field])
                    : SupplierBrandingSettings::sameValue($field, $body[$field], $stored[$field]));
                if (!$same) return Json::error($response, 'forbidden_permission', 'Nemáš oprávnění měnit toto provozní nastavení firmy.', 403);
                unset($body[$field]);
            }
        }

        if (array_key_exists('person_title', $body)) {
            try {
                $body['person_title'] = SupplierPersonTitle::normalize($body['person_title']);
            } catch (\InvalidArgumentException $e) {
                return Json::error($response, 'validation_failed', $e->getMessage(), 400);
            }
        }

        if (!empty($body['dimensions_enabled']) && LicenseMiddleware::state($request)?->hasCommercialFeatures() === false) {
            $current = $this->db->pdo()->prepare('SELECT dimensions_enabled FROM supplier WHERE id = ?');
            $current->execute([$id]);
            if ((int) $current->fetchColumn() !== 1) {
                return Json::error($response, 'license_commercial_feature_unavailable',
                    'Zapnutí dimenzí vyžaduje aktivní licenci účetnictví.', 403);
            }
        }

        $badReferences = (new \MyInvoice\Http\TenantReferenceGuard($this->db))->violations(
            $id, ['currency_id' => $body['default_currency_id'] ?? null], ['currency_id'],
        );
        if ($badReferences !== []) {
            return Json::error($response, 'invalid_reference', 'Neplatná výchozí měna.', 400);
        }

        $payrollAvailable = PayrollInstanceAvailability::allows($this->config);
        if (!$payrollAvailable) {
            if (!empty($body['payroll_enabled'])) {
                return Json::error($response, 'payroll_module_unavailable', 'Modul Mzdy není na této instalaci dostupný.', 403);
            }
            unset($body['payroll_enabled']);
        }
        if (!StockInstanceAvailability::allows($this->config)) {
            if (!empty($body['stock_enabled'])) {
                return Json::error($response, 'stock_module_unavailable', 'Sklad není na této instalaci dostupný.', 403);
            }
            $body = array_diff_key($body, array_flip($stockOnlyFields));
        }
        $activatesPayroll = false;
        if (array_key_exists('payroll_enabled', $body) && (bool) $body['payroll_enabled']) {
            $currentPayroll = $this->db->pdo()->prepare('SELECT payroll_enabled FROM supplier WHERE id = ?');
            $currentPayroll->execute([$id]);
            $activatesPayroll = (int) $currentPayroll->fetchColumn() !== 1;
        }
        if ($activatesPayroll && !$this->payrollAccess->isLicensed()) {
            return Json::error(
                $response,
                'license_payroll_feature_unavailable',
                'Modul Mzdy lze po skončení zkušební doby zapnout až po zakoupení mzdového doplňku.',
                403,
                ['buy_url' => '/activation/purchase#payroll-addon'],
            );
        }

        $allowed = [
            'company_name', 'display_name', 'street', 'city', 'zip', 'country_id',
            'ic', 'dic', 'is_vat_payer', 'is_identified', 'email', 'phone', 'web', 'tagline', 'commercial_register',
            // Anglické znění zápisu v rejstříku pro doklady v angličtině (#486).
            'commercial_register_en',
            // Právní forma (kód ARES, např. 112 s.r.o., 141 o.p.s.): DPPO podle ní určuje osobní
            // společnost (ř. 201) a vyloučení odečtu ztráty (§ 34 odst. 3 ZDP).
            'legal_form',
            'default_currency_id', 'default_vat_rate_id', 'default_payment_due_days', 'default_payment_due_unit',
            // logo_path / signature_path se NIKDY nemění přes mass-assignment — jen přes
            // dedikované endpointy EmailBrandingAction::uploadLogo (multipart, processed by
            // SupplierLogoConverter do storage/branding/sup-N/). Mass-assign by umožnil
            // admin-planted LFI (security report @andrejtomci #2).
            'default_hourly_rate', 'auto_send_reminders', 'reminder_days_after_due', 'auto_generate_recurring', 'embed_isdoc', 'public_isdoc_enabled', 'email_attach_isdoc',
            'invoice_qr_include_due_date', 'purchase_invoice_qr_include_due_date',
            'default_prices_include_vat',
            // Výchozí zaokrouhlení nových faktur (migrace 2031), viz InvoiceRounding::supplierDefault().
            'default_rounding_mode', 'payment_gateway_name',
            // Pohoda kódy; `pohoda_accounting_code` = předkontace (migrace 1376) — bez ní
            // si Pohoda po importu dosadí vlastní default a doklad se zaúčtuje jinam.
            'pohoda_account_code', 'pohoda_centre_code', 'pohoda_activity_code', 'pohoda_contract_code',
            'pohoda_accounting_code', 'pohoda_card_online_code',
            // Per-supplier konfigurace číslování faktur (migrace 0014; přijaté 0095)
            'invoice_number_format', 'proforma_number_format', 'credit_note_number_format',
            'purchase_invoice_number_format',
            // Zjednodušený daňový doklad (migrace 2037): vlastní řada (NULL = řada faktur)
            // a výchozí „netisknout odběratele" na novém dokladu. Bez převodu: migrace 2538.
            'simplified_number_format', 'simplified_hide_customer_default', 'simplified_no_bank_transfer',
            // Číslování přijatých dokladů podle typu (migrace 2001)
            'purchase_invoice_numbering', 'purchase_receipt_number_format', 'purchase_credit_note_number_format',
            'purchase_advance_number_format', 'purchase_tax_document_number_format',
            // Datum pro měsíc a rok čísla přijatých dokladů i přečíslování (migrace 2336)
            'purchase_numbering_date_basis',
            'invoice_number_period',
            // Per-supplier branding emailů (migrace 0016) + PDF logo+název (migrace 0058)
            'email_branding_enabled', 'email_accent_color', 'pdf_logo_show_name', 'email_logo_show_name', 'branding_profiles_enabled',
            // Úsporná černobílá faktura (migrace 2033)
            'invoice_pdf_monochrome',
            // Tax settings pro EPO výkazy (migrace 0038, fáze 6)
            'taxpayer_type', 'vat_period', 'financial_office_code', 'workplace_code',
            'cz_nace_code', 'data_box_type', 'data_box_id', 'flat_tax_band',
            // Vědomé příznaky poplatníka pro přiznání k dani z příjmů (migrace 1782).
            // Aplikace je z účetních dat odvodit neumí; přiznání podle nich upozorní na
            // situaci, kterou neumí sestavit správně (viz UnsupportedCaseDetector).
            'epo_taxpayer_code', 'tax_entity_status', 'tax_entity_status_date',
            'tax_accounting_decree', 'tax_investment_incentive', 'tax_atad_cfc',
            'tax_public_benefit', 'tax_cooperating_person', 'tax_foreign_income_credit',
            // Začátek účetního roku (hospodářský rok, migrace 2003)
            'fiscal_year_start_month',
            'oss_enabled', 'oss_valid_from', 'oss_valid_to', 'oss_identification_country', 'oss_return_currency',
            // Identifikátory ČSSZ/ZP pro přehled OSVČ (Epic DP v2, migrace 1032)
            'cssz_vsdp', 'cssz_ossz_code', 'health_insurance_number',
            'sest_jmeno', 'sest_prijmeni', 'sest_telefon', 'sest_email', 'sest_funkce',
            // Doplňky pro DPH/KH XML VetaP (migrace 0043)
            'street_number_pop', 'street_number_orient',
            'opr_jmeno', 'opr_prijmeni', 'opr_postaveni', 'person_title',
            // Děkovný e-mail za úhradu (issue #57)
            'payment_thanks_enabled', 'payment_thanks_auto_send', 'payment_thanks_default_checked', 'payment_thanks_attach_paid_pdf',
            'payment_thanks_max_age_days',
            // Kopie odchozích e-mailů dodavateli (migrace 0102) — JSON, validace níže
            'self_copy',
            // Režim účetnictví (Epic F0, migrace 1001) — daňová evidence vs podvojné
            'accounting_mode',
            // „Vést účetnictví" (migrace 1179) — opt-out účetní nadstavby v menu.
            'accounting_enabled',
            // „Vést mzdy" (migrace 1187), firemní opt-in pod samostatným entitlementem.
            'payroll_enabled',
            // Doklad po úhradě proformy (issue #39, migrace 1565) — rychlý prodej vs.
            // zakázková výroba; výchozí hodnota drží dnešní chování.
            'proforma_payment_document',
            // Vyúčtování s výsledkem k vyplacení (migrace 1937), viz RefundDocument.
            'allow_refund_invoices',
            // Automatický zápočet dobropisu i v podvojném účetnictví (migrace 2410).
            'credit_note_auto_offset',
            // Sklad (Epic SKLAD, migrace 1023) — opt-in modul evidence zásob + auto-výdejka
            // při vystavení FV; smí přepínat i účetní (viz bypass guard() výše).
            // `stock_in_transit_from` (migrace 1331) rozhoduje, od kterého stavu objednávky
            // se zboží počítá „na cestě" — čte ho InTransitRepository::inTransitStates().
            'stock_enabled', 'stock_auto_issue', 'stock_in_transit_from',
            // Firma → Dimenze (migrace 1860) — opt-in sekce analytického členění.
            'dimensions_enabled',
            // Rozpis balení na základní jednotky na PDF faktury (issue #17, migrace 1832).
            'invoice_pdf_show_base_qty',
            // Řádek „Vystavil" na PDF faktury (migrace 2032).
            'invoice_pdf_show_issued_by',
            // Ceníková cena a sleva u položky na PDF faktury (migrace 2035), výchozí vypnuto.
            'invoice_pdf_show_line_discount',
            // Kompaktní řádky položek na PDF faktury (migrace 2199), výchozí vypnuto.
            'invoice_pdf_compact_items', 'work_report_display_options',
            // Kompaktní hlavička PDF faktury (migrace 2366), výchozí vypnuto.
            'invoice_pdf_compact_header',
            // Výkazy práce na úvodní stránce (migrace 2312), výchozí zapnuto.
            'dashboard_work_reports',
            // Interní štítky na fakturách a šablonách pravidelné fakturace (migrace 2349), výchozí vypnuto.
            'tags_enabled',
            // Interní poznámka vydané faktury (migrace 2479, #389), výchozí vypnuto.
            'invoice_internal_note_enabled',
            // Našeptávač dříve použitých popisů položek v editoru vystavené faktury (migrace 2480), výchozí vypnuto.
            'invoice_item_description_suggest',
            // Bankovní spojení v patičce PDF faktury, u součtu jen QR (migrace 2200), výchozí vypnuto.
            'invoice_pdf_bank_in_footer',
            // Bankovní spojení na všech dokladech bez ohledu na formu úhrady (migrace 2367), výchozí vypnuto.
            'invoice_pdf_bank_always',
            'invoice_pdf_payment_breakdown',
            // Kód položky a skrytý sloupec „S DPH" u položek PDF faktury (migrace 2385), výchozí vypnuto.
            'invoice_pdf_show_item_code', 'invoice_pdf_hide_item_with_vat',
            // EAN a cena za jednotku s DPH u položek PDF faktury (migrace 2480), výchozí vypnuto.
            'invoice_pdf_show_ean', 'invoice_pdf_show_unit_price_with_vat',
            // Auto-post hook (A2, migrace 1035) — auto-zaúčtování FV po vystavení / PF po
            // přijetí; admin-only (jako ostatní účetní nastavení firmy), účinek jen v double_entry.
            'auto_post_invoices', 'auto_post_purchases',
            // Automatické párování banky s ostatními pohledávkami a závazky (migrace 2239),
            // výchozí vypnuto; účinek i v daňové evidenci (přiřazení bez zaúčtování).
            'auto_match_other_items',
            // Účet závazku pro účtenky / paragony (migrace 2204), viz PurchasePayableAccount.
            'receipt_payable_account_code',
            // Účet závazku pro zahraniční dodavatele (migrace 2353), viz PartnerSettlementAccount.
            'foreign_payable_account_code',
            // Datum zápisu přijatého dokladu (migrace 2459), viz DocumentEntryDate.
            'purchase_entry_date_basis',
            // F7 — AI provider selection (NON-secret; secrety `*_enc` jdou VÝHRADNĚ přes
            // AiProviderCredentialsAction, NIKDY tady — mustFix #11).
            'ai_provider', 'ai_data_region', 'ai_eu_residency_required', 'client_ai_extraction_enabled', 'client_ai_extraction_monthly_limit',
            // Datum přijetí u importovaných přijatých dokladů (migrace 1848) — 'issue_date'
            // (z dokladu, výchozí) vs 'import_date' (den importu, chování do 1848).
            // Platí pro VŠECHNY importní kanály, ne jen AI extrakci.
            'purchase_import_received_at',
            // Výchozí poznámka pod položkami na nových vystavených dokladech (#79,
            // migrace 1855) — přepínač + text pro každý jazyk dokladu.
            DefaultInvoiceNote::ENABLED_COLUMN,
            ...array_values(DefaultInvoiceNote::COLUMNS),
        ];

        if (array_key_exists('default_rounding_mode', $body)
            && (!is_string($body['default_rounding_mode'])
                || !in_array($body['default_rounding_mode'], \MyInvoice\Service\Invoice\InvoiceRounding::MODES, true))
        ) {
            return Json::error(
                $response,
                'validation_failed',
                'default_rounding_mode musí být jedna z hodnot: ' . implode(', ', \MyInvoice\Service\Invoice\InvoiceRounding::MODES) . '.',
                400,
            );
        }

        // ENUM validace volby data přijetí u importu (migrace 1848).
        if (array_key_exists('purchase_import_received_at', $body)
            && !in_array(
                $body['purchase_import_received_at'],
                \MyInvoice\Service\Import\ImportedReceivedDatePolicy::MODES,
                true,
            )
        ) {
            return Json::error(
                $response,
                'validation_failed',
                "purchase_import_received_at musí být 'issue_date' nebo 'import_date'.",
                400,
            );
        }

        if (array_key_exists('purchase_entry_date_basis', $body)
            && !in_array($body['purchase_entry_date_basis'], \MyInvoice\Service\Accounting\DocumentEntryDate::BASES, true)
        ) {
            return Json::error($response, 'validation_failed', "purchase_entry_date_basis musí být 'tax_date' nebo 'received'.", 400);
        }

        // F7 — ENUM validace AI provider selection (§3.8).
        if (array_key_exists('ai_provider', $body)
            && !in_array($body['ai_provider'], \MyInvoice\Service\Import\LlmProviderRegistry::PROVIDERS, true)
        ) {
            return Json::error($response, 'validation_failed', 'ai_provider musí být jedna z hodnot: ' . implode(', ', \MyInvoice\Service\Import\LlmProviderRegistry::PROVIDERS) . '.', 400);
        }
        if (array_key_exists('ai_data_region', $body)
            && !in_array($body['ai_data_region'], ['eu', 'us'], true)
        ) {
            return Json::error($response, 'validation_failed', "ai_data_region musí být 'eu' nebo 'us'.", 400);
        }

        // Validace accounting_mode (Epic F0)
        if (array_key_exists('accounting_mode', $body)
            && !in_array($body['accounting_mode'], ['tax_evidence', 'double_entry'], true)
        ) {
            return Json::error($response, 'validation_failed', "accounting_mode musí být 'tax_evidence' nebo 'double_entry'.", 400);
        }

        if (array_key_exists('receipt_payable_account_code', $body)) {
            try {
                $body['receipt_payable_account_code'] = (new \MyInvoice\Service\Accounting\PurchasePayableAccount($this->db))
                    ->validateReceiptSetting($id, $body['receipt_payable_account_code']);
            } catch (\MyInvoice\Service\Accounting\PostingException $e) {
                return Json::error($response, $e->errorCode, $e->getMessage(), 422, $e->context);
            }
        }
        if (array_key_exists('foreign_payable_account_code', $body)) {
            try {
                $body['foreign_payable_account_code'] = (new \MyInvoice\Service\Accounting\PartnerSettlementAccount($this->db))
                    ->validatePayable($id, $body['foreign_payable_account_code'], 'foreign_payable_account_code');
            } catch (\MyInvoice\Service\Accounting\PostingException $e) {
                return Json::error($response, $e->errorCode, $e->getMessage(), 422, $e->context);
            }
        }

        // Vědomé příznaky poplatníka (migrace 1782). CHECK constraint v DB by z cizí
        // hodnoty udělal PDOException → 500; tady je z ní čitelná 400. Prázdný řetězec
        // u typu poplatníka znamená „neurčeno" a ukládá se jako NULL — je to jiný stav
        // než výslovně potvrzená „1" (viz UnsupportedCaseDetector).
        if (array_key_exists('epo_taxpayer_code', $body)) {
            $code = trim((string) ($body['epo_taxpayer_code'] ?? ''));
            if ($code !== '' && !TaxpayerTypeCodebook::isValidTaxpayerType($code)) {
                return Json::error($response, 'validation_failed', 'epo_taxpayer_code musí být číslice 0-9 podle číselníku typ_popldpp.', 400);
            }
            $body['epo_taxpayer_code'] = $code === '' ? null : $code;
        }
        if (array_key_exists('legal_form', $body)) {
            $legalForm = trim((string) ($body['legal_form'] ?? ''));
            if ($legalForm !== '' && preg_match('/^\d{3}$/D', $legalForm) !== 1) {
                return Json::error($response, 'validation_failed', 'Právní forma je třímístný kód podle číselníku ARES (např. 112 pro s.r.o.).', 400);
            }
            $body['legal_form'] = $legalForm === '' ? null : $legalForm;
        }
        if (array_key_exists('tax_entity_status', $body)
            && !array_key_exists((string) $body['tax_entity_status'], TaxpayerTypeCodebook::ENTITY_STATUSES)
        ) {
            return Json::error($response, 'validation_failed', "tax_entity_status musí být 'normal', 'liquidation', 'insolvency' nebo 'transformation'.", 400);
        }
        if (array_key_exists('tax_accounting_decree', $body)
            && !array_key_exists((string) $body['tax_accounting_decree'], TaxpayerTypeCodebook::ACCOUNTING_DECREES)
        ) {
            return Json::error($response, 'validation_failed', 'tax_accounting_decree musí být číslo účetní vyhlášky (500/501/502/503/504/325/410).', 400);
        }
        // Začátek účetního roku (migrace 2003). Zadává se PŘEDEM: jakmile firma má použitá
        // účetní období, tvar roku určují ta a změna účetního roku je samostatný zákonný úkon
        // s přechodným obdobím (§ 3 odst. 2 ZoÚ) — přes nastavení ji tiše neprovedeme.
        // Období jen otevřená při založení firmy (nic v nich není) se nahradí novým tvarem.
        $replaceUnusedPeriods = false;
        if (array_key_exists('fiscal_year_start_month', $body)) {
            $month = filter_var($body['fiscal_year_start_month'], FILTER_VALIDATE_INT);
            if ($month === false || $month < 1 || $month > 12) {
                return Json::error($response, 'validation_failed', 'fiscal_year_start_month musí být měsíc 1–12.', 400);
            }
            $body['fiscal_year_start_month'] = $month;
            $taxpayer = $body['taxpayer_type'] ?? $this->db->pdo()->query(
                'SELECT taxpayer_type FROM supplier WHERE id = ' . (int) $id
            )->fetchColumn();
            if ($month !== 1 && $taxpayer === 'fo') {
                return Json::error($response, 'fiscal_year_not_for_fo',
                    'Hospodářský rok může mít jen právnická osoba. Zdaňovacím obdobím fyzické osoby je vždy kalendářní rok (§ 16b ZDP).', 400);
            }
            $periodsRepo = new \MyInvoice\Repository\AccountingPeriodRepository($this->db);
            $changed = $periodsRepo->fiscalYearStartMonth((int) $id) !== $month;
            $periods = $changed ? $periodsRepo->listForTenant((int) $id) : [];
            if ($periods !== [] && $periodsRepo->fiscalCalendar((int) $id)->startMonth() !== $month) {
                if ($this->fiscalYearStart->blockingPeriods((int) $id) !== []) {
                    return Json::error($response, 'fiscal_year_conflicts_periods',
                        self::fiscalYearConflictMessage($month), 409);
                }
                $replaceUnusedPeriods = true;
            }
        }
        if (array_key_exists('tax_entity_status_date', $body)) {
            $statusDate = trim((string) ($body['tax_entity_status_date'] ?? ''));
            if ($statusDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $statusDate) !== 1) {
                return Json::error($response, 'validation_failed', 'tax_entity_status_date musí být datum ve tvaru RRRR-MM-DD.', 400);
            }
            $body['tax_entity_status_date'] = $statusDate === '' ? null : $statusDate;
        }

        // Jaký doklad vzniká po úhradě proformy (issue #39, migrace 1565). Cizí hodnota
        // by v strict mode shodila UPDATE na PDOException → 500; tady je z ní čitelná 400.
        if (array_key_exists('proforma_payment_document', $body)
            && !in_array($body['proforma_payment_document'], ProformaPaymentDocuments::modes(), true)
        ) {
            return Json::error(
                $response,
                'validation_failed',
                "proforma_payment_document musí být 'final_on_full_payment' nebo 'always_tax_document'.",
                400,
            );
        }

        // Sklad — od kterého stavu objednávky se zboží počítá „na cestě" (rozhodnutí #2).
        // ENUM v DB je ('sent','confirmed'); cizí hodnota by v strict mode shodila UPDATE
        // na PDOException → 500, tady se z ní stane čitelná 400.
        if (array_key_exists('stock_in_transit_from', $body)
            && !in_array($body['stock_in_transit_from'], ['sent', 'confirmed'], true)
        ) {
            return Json::error($response, 'validation_failed', "stock_in_transit_from musí být 'sent' nebo 'confirmed'.", 400);
        }
        $modeEffectiveFrom = null;
        $current = [];
        if (array_key_exists('accounting_mode', $body)) {
            $currentStmt = $this->db->pdo()->prepare('SELECT accounting_mode, taxpayer_type FROM supplier WHERE id = ?');
            $currentStmt->execute([$id]);
            $current = $currentStmt->fetch(\PDO::FETCH_ASSOC) ?: [];
            $currentMode = (string) ($current['accounting_mode'] ?? 'tax_evidence');
            $currentTaxpayerType = (string) ($current['taxpayer_type'] ?? '');
            $effectiveTaxpayerType = (string) ($body['taxpayer_type'] ?? $current['taxpayer_type'] ?? 'fo');
            // Formulář nastavení posílá celý objekt, tedy i režim, který uživatel
            // nesahal. Kontroly proto platí jen na SKUTEČNOU změnu: jinak by firma
            // převzatá z MyInvoice (právnická osoba, kterou migrace nechala
            // v daňové evidenci) nemohla uložit ani e-mail — každé uložení by
            // spadlo na pravidlo o vedení účetnictví, které vůbec neporušuje
            // (issue myinvoice#265). Zakázaná kombinace se hlídá tam, kde vzniká:
            // při přepnutí režimu nebo právní formy.
            $modeChanged = (string) $body['accounting_mode'] !== $currentMode;
            $taxpayerTypeChanged = array_key_exists('taxpayer_type', $body)
                && (string) ($body['taxpayer_type'] ?? '') !== $currentTaxpayerType;
            if ($body['accounting_mode'] === 'tax_evidence' && $effectiveTaxpayerType === 'po'
                && ($modeChanged || $taxpayerTypeChanged)
            ) {
                return Json::error($response, 'legal_form_requires_accounting', 'Právnická osoba musí vést účetnictví.', 422);
            }
            // Datum účinnosti se řeší jen u změny režimu — nebo když ho volající
            // pošle sám, protože opravuje historii.
            if ($modeChanged || array_key_exists('accounting_mode_effective_from', $body)) {
                $modeEffectiveFrom = trim((string) ($body['accounting_mode_effective_from'] ?? date('Y-01-01')));
                $effectiveDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $modeEffectiveFrom);
                if ($effectiveDate === false || $effectiveDate->format('Y-m-d') !== $modeEffectiveFrom
                    || substr($modeEffectiveFrom, 5) !== '01-01') {
                    return Json::error($response, 'accounting_mode_effective_date', 'Změna účetního režimu musí být účinná k 1. lednu.', 422);
                }
                if ($currentMode === 'double_entry' && $body['accounting_mode'] === 'tax_evidence') {
                    $doubleEntrySince = $this->accountingModes->continuousDoubleEntrySince($id, $modeEffectiveFrom);
                    // Podvojné účetnictví zapsané až od data, ke kterému se teď mění,
                    // nemá za sebou žádné účetní období. Změna jen přepíše tentýž řádek
                    // historie, takže jde o opravu omylem zvoleného režimu (typicky při
                    // založení firmy od 1. 1. letošního roku), ne o ukončení účetnictví
                    // podle § 4 odst. 7 ZoÚ. Chybějící historie dál končí chybou.
                    if ($doubleEntrySince === null) {
                        if ($this->accountingModes->recordedModeOn($id, $modeEffectiveFrom) !== 'double_entry') {
                            return Json::error($response, 'accounting_mode_history_missing', 'Nelze ověřit zákonnou dobu vedení účetnictví; zkontrolujte historii účetního režimu.', 422);
                        }
                    } elseif ((int) substr($modeEffectiveFrom, 0, 4) - (int) substr($doubleEntrySince, 0, 4) < 5) {
                        $earliestYear = (int) substr($doubleEntrySince, 0, 4) + 5;
                        return Json::error(
                            $response,
                            'accounting_minimum_periods',
                            sprintf('Vedení účetnictví lze podle § 4 odst. 7 ZoÚ ukončit nejdříve po 5 po sobě jdoucích účetních obdobích, tedy k 1. 1. %d.', $earliestYear),
                            422,
                        );
                    }
                }
            }
        }

        if (($body['accounting_mode'] ?? null) === 'double_entry'
            && ($current['accounting_mode'] ?? null) !== 'double_entry'
        ) {
            $pending = $this->pendingAccountingBackfillCounts($id);
            if ($pending['total'] > 0) {
                return Json::error(
                    $response,
                    'backfill_required',
                    'Firma má nedoúčtované historické doklady — použijte průvodce aktivací podvojného účetnictví.',
                    409,
                    $pending,
                );
            }
        }

        // Identifikovaná osoba (§ 6g–6l ZDPH, issue #94) je z definice NEPLÁTCE
        // v tuzemsku — kombinace obou flagů je nevalidní. Kontrolujeme efektivní
        // stav po této změně (z body, jinak ze současného řádku).
        $cur = [];
        if (array_key_exists('is_identified', $body)
            || array_key_exists('is_vat_payer', $body)
            || array_key_exists('vat_status_effective_from', $body)
        ) {
            $stmt = $this->db->pdo()->prepare('SELECT is_vat_payer, is_identified FROM supplier WHERE id = ?');
            $stmt->execute([$id]);
            $cur = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
            $effVatPayer = array_key_exists('is_vat_payer', $body) ? (bool) $body['is_vat_payer'] : (bool) ($cur['is_vat_payer'] ?? false);
            $effIdentified = array_key_exists('is_identified', $body) ? (bool) $body['is_identified'] : (bool) ($cur['is_identified'] ?? false);
            if ($effVatPayer && $effIdentified) {
                return Json::error($response, 'validation_failed',
                    'Identifikovaná osoba je z definice neplátce DPH — nelze kombinovat s plátcovstvím. Plátce DPH přepínač identifikované osoby vypne.', 422);
            }
        }
        $vatStatusEffectiveFrom = null;
        $vatStatusChanged = (array_key_exists('is_vat_payer', $body)
                && (bool) $body['is_vat_payer'] !== (bool) ($cur['is_vat_payer'] ?? false))
            || (array_key_exists('is_identified', $body)
                && (bool) $body['is_identified'] !== (bool) ($cur['is_identified'] ?? false));
        if ($vatStatusChanged || array_key_exists('vat_status_effective_from', $body)) {
            $vatStatusEffectiveFrom = trim((string) ($body['vat_status_effective_from'] ?? date('Y-m-d')));
            $effectiveDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $vatStatusEffectiveFrom);
            if ($effectiveDate === false || $effectiveDate->format('Y-m-d') !== $vatStatusEffectiveFrom) {
                return Json::error($response, 'validation_failed', 'Datum účinnosti plátcovství DPH není platné.', 422);
            }
            // Retro-guard sdílený s VatStatusHistoryAction — legacy checkbox nesmí
            // obcházet zámky období a podaná přiznání (nález review security-tenant).
            $collisions = $this->vatStatusGuard->collisions($id, $vatStatusEffectiveFrom);
            if ($collisions !== [] && empty($body['vat_status_acknowledge'])) {
                return Json::error($response, 'vat_status_locked_conflict',
                    'Změna plátcovství zasahuje do uzamčeného období nebo už podaných přiznání.', 409,
                    ['collisions' => $collisions]);
            }
        }
        // Validace tax fields
        if (array_key_exists('taxpayer_type', $body) && $body['taxpayer_type'] !== null
            && !in_array($body['taxpayer_type'], ['fo', 'po'], true)) {
            return Json::error($response, 'validation_failed', "taxpayer_type musí být 'fo' (fyzická) nebo 'po' (právnická).", 400);
        }
        if (array_key_exists('vat_period', $body) && $body['vat_period'] !== null
            && !in_array($body['vat_period'], ['monthly', 'quarterly'], true)) {
            return Json::error($response, 'validation_failed', "vat_period musí být 'monthly' nebo 'quarterly'.", 400);
        }
        if (array_key_exists('oss_identification_country', $body)) {
            $value = strtoupper(trim((string) ($body['oss_identification_country'] ?? '')));
            $body['oss_identification_country'] = $value === '' ? null : $value;
            if ($body['oss_identification_country'] !== null && !preg_match('/^[A-Z]{2}$/', $body['oss_identification_country'])) {
                return Json::error($response, 'validation_failed', 'oss_identification_country musí být ISO kód země (např. CZ).', 400);
            }
        }
        if (array_key_exists('oss_return_currency', $body)) {
            $value = strtoupper(trim((string) ($body['oss_return_currency'] ?? 'EUR')));
            $body['oss_return_currency'] = $value === '' ? 'EUR' : $value;
            if (!preg_match('/^[A-Z]{3}$/', $body['oss_return_currency'])) {
                return Json::error($response, 'validation_failed', 'oss_return_currency musí být ISO kód měny (např. EUR).', 400);
            }
        }
        foreach (['oss_valid_from', 'oss_valid_to'] as $field) {
            if (!array_key_exists($field, $body)) continue;
            $value = trim((string) ($body[$field] ?? ''));
            if ($value === '') continue;
            $date = \DateTimeImmutable::createFromFormat('Y-m-d', $value);
            if ($date === false || $date->format('Y-m-d') !== $value) {
                return Json::error($response, 'validation_failed', "{$field} musí být platné datum ve formátu RRRR-MM-DD.", 400);
            }
        }
        // Paušální daň pásmo — enum + podmínka §7a ZDP: paušalista nesmí být plátce DPH.
        if (array_key_exists('flat_tax_band', $body)) {
            $band = trim((string) ($body['flat_tax_band'] ?? ''));
            if ($band === '') { $band = 'none'; }
            $body['flat_tax_band'] = $band;
            if (!in_array($band, ['none', 'band1', 'band2', 'band3'], true)) {
                return Json::error($response, 'validation_failed', "flat_tax_band musí být 'none', 'band1', 'band2' nebo 'band3'.", 400);
            }
            if ($band !== 'none') {
                // Efektivní plátcovství DPH po této změně (z body, jinak ze současného stavu).
                if (array_key_exists('is_vat_payer', $body)) {
                    $vatPayer = (bool) $body['is_vat_payer'];
                } else {
                    $stmt = $this->db->pdo()->prepare('SELECT is_vat_payer FROM supplier WHERE id = ?');
                    $stmt->execute([$id]);
                    $vatPayer = (bool) $stmt->fetchColumn();
                }
                if ($vatPayer) {
                    return Json::error($response, 'validation_failed',
                        'Paušální daň lze zvolit jen pro neplátce DPH (§ 7a ZDP).', 422);
                }
            }
        }
        // Empty string → null pro tax fields (NULL = nevyplněno)
        foreach (['taxpayer_type', 'vat_period', 'financial_office_code', 'workplace_code',
                  'cz_nace_code', 'data_box_type', 'data_box_id',
                  'oss_valid_from', 'oss_valid_to', 'oss_identification_country',
                  'cssz_vsdp', 'cssz_ossz_code', 'health_insurance_number',
                  'sest_jmeno', 'sest_prijmeni', 'sest_telefon', 'sest_email', 'sest_funkce',
                  'street_number_pop', 'street_number_orient',
                  'opr_jmeno', 'opr_prijmeni', 'opr_postaveni'] as $f) {
            if (array_key_exists($f, $body) && trim((string) ($body[$f] ?? '')) === '') {
                $body[$f] = null;
            }
        }
        // Kód FÚ a územního pracoviště jdou do podání EPO (DPH, KH, přiznání k dani z příjmů)
        // a úřad je ověřuje proti svému číselníku. Kontroluje se jen tehdy, mění-li se
        // aspoň jeden z nich; druhý se doplní z uloženého stavu.
        if (array_key_exists('financial_office_code', $body) || array_key_exists('workplace_code', $body)) {
            $officeError = $this->taxOfficeError($id, $body);
            if ($officeError !== null) {
                return Json::error($response, 'validation_failed', $officeError, 422);
            }
        }
        // Identifikátory odvodů: u OSVČ jsou to VŽDY osobní údaje na supplier. U právnické
        // osoby je kanonickým zdrojem mzdový modul (migrace 1189/1221) — ale jen když je
        // zapnutý. S vypnutými Mzdami (payroll_enabled = 0) zůstávají tahle pole jediným
        // zdrojem pro detekci odvodů v bance i pro šablony pravidel. Se zapnutými Mzdami
        // se po uložení nejdřív přenesou do prázdných cílů v Mzdách a smažou se jen ty,
        // které Mzdy opravdu drží (viz PayrollEmployerLegacyIdentifierCarryOver::settle()).
        // Dřív se nulovaly vždy, takže zapnutí Mezd firmě bez nastavení zaměstnavatele
        // údaj nenávratně smazalo.
        $settlesEmployerIdentifiers = $payrollAvailable && array_intersect_key(
            $body,
            array_flip(['taxpayer_type', 'payroll_enabled', ...PayrollEmployerLegacyIdentifierCarryOver::LEGACY_FIELDS]),
        ) !== [];
        // Validace per-supplier varsymbol templatů: prázdný string → NULL (= fallback na cfg);
        // jinak max 60 znaků a musí obsahovat alespoň jeden counter placeholder {C+}.
        foreach (['invoice_number_format', 'proforma_number_format', 'credit_note_number_format', 'simplified_number_format', 'purchase_invoice_number_format',
            'purchase_receipt_number_format', 'purchase_credit_note_number_format', 'purchase_advance_number_format',
            'purchase_tax_document_number_format'] as $f) {
            if (array_key_exists($f, $body)) {
                $v = trim((string) ($body[$f] ?? ''));
                if ($v === '') {
                    $body[$f] = null;
                } else {
                    // Řady vydaných i přijatých dokladů: tvar (symboly, mezery, právě jeden čítač,
                    // délka) hlídá sdílený InvoiceNumberFormat, závorky ()[] převede na {}.
                    try {
                        $v = (string) InvoiceNumberFormat::templateOrNull($v, $f, !in_array($f, InvoiceNumberFormat::SUPPLIER_COLUMNS, true));
                    } catch (\InvalidArgumentException $e) {
                        return Json::error($response, 'validation_failed', $e->getMessage(), 400);
                    }
                    $body[$f] = $v;
                }
            }
        }
        if (array_key_exists('purchase_invoice_numbering', $body)
            && !in_array($body['purchase_invoice_numbering'], [PurchaseNumberSeries::MODE_SHARED, PurchaseNumberSeries::MODE_BY_KIND], true)
        ) {
            return Json::error($response, 'validation_failed', 'Neplatné purchase_invoice_numbering (shared|by_kind).', 400);
        }
        if (array_key_exists(PurchaseNumberingDate::COLUMN, $body) && !PurchaseNumberingDate::isValid($body[PurchaseNumberingDate::COLUMN])) {
            return Json::error($response, 'validation_failed', 'Neplatné purchase_numbering_date_basis (issue|received|tax).', 400);
        }
        // Řady přijatých dokladů podle typu musí jít od sebe rozeznat, jinak by se
        // počítadla i přečíslování pletla (číslo účtenky by prošlo vzorem faktur).
        if (array_intersect_key($body, array_flip(PurchaseNumberSeries::supplierColumns())) !== []) {
            $numberSeriesStmt = $this->db->pdo()->prepare(
                'SELECT ' . implode(', ', PurchaseNumberSeries::supplierColumns()) . ' FROM supplier WHERE id = ?'
            );
            $numberSeriesStmt->execute([$id]);
            $merged = array_intersect_key($body, array_flip(PurchaseNumberSeries::supplierColumns()))
                + ((array) ($numberSeriesStmt->fetch(\PDO::FETCH_ASSOC) ?: []));
            if ($overlaps = PurchaseNumberSeries::overlaps($merged)) {
                $pairs = implode(', ', array_map(static fn (array $p): string => implode(' × ', array_map(
                    static fn (string $k): string => $k === '' ? 'invoice' : $k,
                    $p,
                )), $overlaps));
                return Json::error($response, 'validation_failed',
                    "Číselné řady přijatých dokladů se překrývají ({$pairs}). Každá řada potřebuje vlastní předponu.", 400);
            }
        }
        if (array_key_exists('invoice_number_period', $body)
            && !in_array($body['invoice_number_period'], ['year', 'month', 'none'], true)
        ) {
            return Json::error($response, 'validation_failed', "Neplatné invoice_number_period (year|month|none).", 400);
        }
        // Legacy: pokud frontend pošle 'default_currency' jako code, převedeme na id (scoped to supplier)
        if (isset($body['default_currency']) && !isset($body['default_currency_id'])) {
            $stmt = $this->db->pdo()->prepare(
                'SELECT id FROM currencies WHERE supplier_id = ? AND code = ? ORDER BY is_default DESC, id ASC LIMIT 1'
            );
            $stmt->execute([$id, strtoupper((string) $body['default_currency'])]);
            $body['default_currency_id'] = (int) $stmt->fetchColumn();
        }
        // Práh dní pro první upomínku je INT — clamp zrcadlí rozsah UI (1–365 dní),
        // ať přímý API caller neuloží nesmyslnou hodnotu.
        if (array_key_exists('reminder_days_after_due', $body)) {
            $body['reminder_days_after_due'] = max(1, min(365, (int) $body['reminder_days_after_due']));
        }
        // 0 = auto poděkování bez omezení stáří platby (migrace 2073).
        if (array_key_exists('payment_thanks_max_age_days', $body)) {
            $body['payment_thanks_max_age_days'] = max(0, min(365, (int) $body['payment_thanks_max_age_days']));
        }
        // Kopie odchozích e-mailů dodavateli — JSON {typ: 'off'|'cc'|'bcc'},
        // klíče = typy zpráv resolveru. Ukládají se jen explicitně zvolené typy;
        // null/prázdný objekt → NULL = vše dle cfg (živý fallback).
        if (array_key_exists('self_copy', $body)) {
            $sc = $body['self_copy'];
            if ($sc === null || $sc === [] || $sc === '') {
                $body['self_copy'] = null;
            } else {
                if (!is_array($sc)) {
                    return Json::error($response, 'validation_failed', 'self_copy musí být objekt {typ: off|cc|bcc} nebo null.', 400);
                }
                $validTypes = [RecipientResolver::TYPE_DOCUMENTS, RecipientResolver::TYPE_REMINDERS, RecipientResolver::TYPE_APPROVALS];
                $clean = [];
                foreach ($sc as $k => $v) {
                    if (!in_array($k, $validTypes, true)) {
                        return Json::error($response, 'validation_failed', "self_copy: neznámý typ zprávy '$k' (documents|reminders|approvals).", 400);
                    }
                    if (!in_array($v, RecipientResolver::SELF_COPY_MODES, true)) {
                        return Json::error($response, 'validation_failed', "self_copy.$k: hodnota musí být off|cc|bcc.", 400);
                    }
                    $clean[$k] = $v;
                }
                $body['self_copy'] = $clean === [] ? null : json_encode($clean, JSON_UNESCAPED_UNICODE);
            }
        }
        if (isset($body['payment_gateway_name'])) {
            $name = $body['payment_gateway_name'];
            if (!is_string($name) || mb_strlen(trim($name)) > 80 || preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $name)) {
                return Json::error($response, 'validation_failed', 'Název platební brány může mít nejvýše 80 znaků a nesmí obsahovat řídicí znaky.', 400);
            }
            $body['payment_gateway_name'] = trim($name) === '' ? null : trim($name);
        }
        if (isset($body['pohoda_card_online_code'])) {
            $code = $body['pohoda_card_online_code'];
            if (!is_string($code) || mb_strlen($code) > 32 || preg_match('/[\x00-\x1F\x7F\x{FFFE}\x{FFFF}]/u', $code) !== 0) {
                return Json::error($response, 'validation_failed', 'Forma úhrady přes platební bránu pro Pohodu musí být text o nejvýše 32 znacích bez řídicích znaků.', 400);
            }
            $body['pohoda_card_online_code'] = trim($code) === '' ? null : trim($code);
        }
        if (array_key_exists('commercial_register_en', $body)) {
            if ($body['commercial_register_en'] !== null && !is_string($body['commercial_register_en'])) {
                return Json::error($response, 'validation_failed', 'commercial_register_en musí být text.', 400);
            }
            $registerEn = trim((string) $body['commercial_register_en']);
            if (mb_strlen($registerEn) > 255) {
                return Json::error($response, 'validation_failed', 'Zápis v rejstříku anglicky může mít nejvýše 255 znaků.', 400, [
                    'fields' => ['commercial_register_en' => ['Nejvýše 255 znaků.']],
                ]);
            }
            $body['commercial_register_en'] = $registerEn === '' ? null : $registerEn;
        }
        $paymentQrBody = [];
        foreach (SupplierPaymentQrSettingsRepository::FIELDS as $field) {
            if (!array_key_exists($field, $body)) continue;
            if (!is_bool($body[$field]) && !in_array($body[$field], [0, 1], true)) {
                return Json::error($response, 'validation_failed', "$field musí mít logickou hodnotu.", 400);
            }
            $paymentQrBody[$field] = (bool) $body[$field];
        }
        if (array_key_exists('simplified_no_bank_transfer', $body)) {
            if (!in_array($body['simplified_no_bank_transfer'], [true, false, 1, 0], true)) {
                return Json::error($response, 'validation_failed', 'simplified_no_bank_transfer musí mít logickou hodnotu.', 400);
            }
            if (!$this->db->hasColumn('supplier', 'simplified_no_bank_transfer')) {
                if ($body['simplified_no_bank_transfer']) {
                    return Json::error($response, 'migration_required', 'Nejdřív dokončete aktualizaci databáze.', 409);
                }
                unset($body['simplified_no_bank_transfer']);
            }
        }
        $sets = [];
        $params = [];
        foreach ($allowed as $f) {
            // Plátcovství/IO jde přes historii + přepočet cache (níže) — přímý zápis
            // by u budoucí účinnosti přepnul cache hned a cron ji druhý den vracel.
            if ($vatStatusEffectiveFrom !== null && in_array($f, ['is_vat_payer', 'is_identified'], true)) {
                continue;
            }
            // QR přepínače ukládá společný repository níže, aby interní a klientská
            // cesta sdílely detekci skutečné změny a invalidaci PDF cache.
            if (in_array($f, SupplierPaymentQrSettingsRepository::FIELDS, true)) {
                continue;
            }
            if (array_key_exists($f, $body)) {
                $sets[] = "$f = ?";
                $params[] = in_array($f, ['is_vat_payer', 'simplified_hide_customer_default', 'simplified_no_bank_transfer', 'is_identified', 'oss_enabled', 'auto_send_reminders', 'auto_generate_recurring', 'embed_isdoc', 'public_isdoc_enabled', 'email_attach_isdoc', 'default_prices_include_vat', 'email_branding_enabled', 'pdf_logo_show_name', 'email_logo_show_name', 'invoice_pdf_monochrome', 'branding_profiles_enabled', 'payment_thanks_enabled', 'payment_thanks_auto_send', 'payment_thanks_default_checked', 'payment_thanks_attach_paid_pdf', 'stock_enabled', 'stock_auto_issue', 'invoice_pdf_show_base_qty', 'invoice_pdf_show_issued_by', 'invoice_pdf_show_line_discount', 'invoice_pdf_compact_items', 'invoice_pdf_compact_header', 'invoice_pdf_bank_in_footer', 'invoice_pdf_bank_always', 'invoice_pdf_payment_breakdown', 'invoice_pdf_show_item_code', 'invoice_pdf_hide_item_with_vat', 'dimensions_enabled', 'accounting_enabled', 'payroll_enabled', 'auto_post_invoices', 'auto_post_purchases', 'auto_match_other_items', 'ai_eu_residency_required', 'client_ai_extraction_enabled', 'tax_investment_incentive', 'tax_atad_cfc', 'tax_public_benefit', 'tax_cooperating_person', 'tax_foreign_income_credit', 'allow_refund_invoices', 'credit_note_auto_offset', 'dashboard_work_reports', 'tags_enabled', 'invoice_internal_note_enabled', 'invoice_pdf_show_ean', 'invoice_pdf_show_unit_price_with_vat', 'invoice_item_description_suggest', DefaultInvoiceNote::ENABLED_COLUMN], true)
                    ? ((int) (bool) $body[$f])
                    : $body[$f];
            }
        }

        $requiresStockDisableGuard = (array_key_exists('stock_enabled', $body) && !(bool) $body['stock_enabled'])
            || (array_key_exists('accounting_enabled', $body) && !(bool) $body['accounting_enabled'])
            || ($body['accounting_mode'] ?? null) === 'tax_evidence';
        $settingsTransactionActive = $accountingFramework !== null || $requiresStockDisableGuard;
        $settingsTransactionOwner = false;
        $frameworkChanged = false;
        if ($settingsTransactionActive) {
            $pdo = $this->db->pdo();
            $settingsTransactionOwner = !$pdo->inTransaction();
            if ($settingsTransactionOwner) {
                $pdo->beginTransaction();
            } else {
                $pdo->exec('SAVEPOINT settings_company_change');
            }
        }
        if ($accountingFramework !== null) {
            try {
                $frameworkChanged = $this->accountingFramework->changeFromSettings(
                    $id,
                    (string) $accountingFrameworkEffectiveFrom,
                    $accountingFramework,
                    (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0) ?: null,
                );
            } catch (AccountingFrameworkException $e) {
                $this->rollbackSettingsTransaction($settingsTransactionOwner, $e);
                return Json::error(
                    $response,
                    $e->errorCode,
                    $e->getMessage(),
                    $e->httpStatus,
                    $e->errorCode === AccountingFrameworkService::CONVERSION_REQUIRED
                        ? ['conversion_url' => AccountingFrameworkService::CONVERSION_ROUTE]
                        : [],
                );
            } catch (\Throwable $e) {
                $this->rollbackSettingsTransaction($settingsTransactionOwner, $e);
                throw $e;
            }
        }

        try {
            if ($replaceUnusedPeriods) {
                try {
                    $this->fiscalYearStart->replaceUnusedPeriods(
                        $id,
                        (int) $body['fiscal_year_start_month'],
                        (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0) ?: null,
                    );
                } catch (\DomainException) {
                    if ($settingsTransactionActive) {
                        $this->rollbackSettingsTransaction($settingsTransactionOwner);
                    }
                    return Json::error($response, 'fiscal_year_conflicts_periods',
                        self::fiscalYearConflictMessage((int) $body['fiscal_year_start_month']), 409);
                }
            }
            if (!empty($sets)) {
                $params[] = $id;
                $sql = 'UPDATE supplier SET ' . implode(', ', $sets) . ' WHERE id = ?';
                $persist = fn (): bool => $this->brandingSettings->persist(
                    $id, $body, function () use ($sql, $params, $id, $requiresStockDisableGuard): bool {
                        $pdo = $this->db->pdo();
                        if ($requiresStockDisableGuard) {
                            StockAccountingMethodSettings::assertCompanyCanDisable($pdo, $id);
                        }
                        return $pdo->prepare($sql)->execute($params);
                    },
                );
                try {
                    if (array_key_exists('payroll_enabled', $body)) {
                        $this->licenseCapacity->mutateSeats($persist);
                    } else {
                        $persist();
                    }
                } catch (StockException $e) {
                    if ($settingsTransactionActive) $this->rollbackSettingsTransaction($settingsTransactionOwner, $e);
                    return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
                } catch (LicensePayrollLimitExceeded) {
                    if ($settingsTransactionActive) {
                        $this->rollbackSettingsTransaction($settingsTransactionOwner);
                    }
                    return Json::error(
                        $response,
                        'license_payroll_user_limit',
                        'Zapnutí Mezd by překročilo zaplacený počet uživatelů mzdového modulu. Navyšte rozsah doplňku.',
                        403,
                        ['buy_url' => '/activation/purchase#payroll-addon'],
                    );
                }
            }
            foreach ([
                'auto_post_invoices' => \MyInvoice\Service\Accounting\OperationType::DOCUMENT_INVOICE,
                'auto_post_purchases' => \MyInvoice\Service\Accounting\OperationType::DOCUMENT_PURCHASE,
            ] as $flag => $operation) {
                if (array_key_exists($flag, $body)) {
                    $this->autoPostingPolicy->setDocumentAutoPost(
                        $id,
                        $operation,
                        (bool) $body[$flag],
                        (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0) ?: null,
                    );
                }
            }
            if ($settlesEmployerIdentifiers) {
                $settled = $this->employerIdentifiers->settle(
                    $id,
                    (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0) ?: null,
                );
                if ($settled['carried'] !== [] || $settled['cleared'] !== []) {
                    $this->log($request, 'supplier.employer_identifiers_moved_to_payroll', $id, [
                        'carried' => array_keys($settled['carried']),
                        'cleared' => $settled['cleared'],
                    ]);
                }
            }
            if ($paymentQrBody !== []) {
                $qrResult = $this->paymentQrSettings->update($id, $paymentQrBody);
                $invalidated = 0;
                if (SupplierPaymentQrSettingsRepository::invalidatesInvoicePdfs($qrResult['changed'])) {
                    $invalidated = $this->pdf->invalidatePaymentQrBySupplier($id);
                }
                if ($qrResult['changed'] !== []) {
                    $changes = [];
                    foreach ($qrResult['changed'] as $field) {
                        $changes[$field] = [
                            'before' => $qrResult['before'][$field],
                            'after' => $qrResult['settings'][$field],
                        ];
                    }
                    $this->log($request, 'supplier.payment_qr_settings_updated', $id, [
                        'changes' => $changes,
                        'invalidated_invoice_pdfs' => $invalidated,
                    ]);
                }
            }
            if ($vatStatusEffectiveFrom !== null) {
                // Stejná kódová cesta jako správa historie (VatStatusHistoryAction):
                // upsert řádku + přepočet živé cache z historie. Budoucí účinnost tak
                // cache nemění — propíše ji až cron vat-status-apply v den účinnosti.
                $this->vatStatus->upsert(
                    $id,
                    $vatStatusEffectiveFrom,
                    array_key_exists('is_vat_payer', $body)
                        ? !empty($body['is_vat_payer'])
                        : !empty($cur['is_vat_payer']),
                    array_key_exists('is_identified', $body)
                        ? !empty($body['is_identified'])
                        : !empty($cur['is_identified']),
                    null,
                    (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0) ?: null,
                );
                $this->vatStatus->refreshLiveCache($id);
            }
            if ($modeEffectiveFrom !== null) {
                $this->accountingModes->record($id, $modeEffectiveFrom, (string) $body['accounting_mode']);
            }
            // Branding (barva/toggle) se v PDF renderuje živě → po změně invaliduj cached
            // draft PDF dodavatele, ať se přegenerují s novou barvou (mtime cache je sama
            // od sebe neobnoví). Vystavené regenerují přes ?regenerate=1.
            if (array_intersect(SupplierBrandingSettings::FIELDS, array_keys($body)) !== []) {
                $this->pdf->invalidateDraftsBySupplier($id);
            }
            // Epic F1: zapnutí podvojného účetnictví → naseeduj směrnou osnovu (idempotentní,
            // takže opakované uložení double_entry nic nerozbije). Bez osnovy by PostingService
            // neměl na co mapovat account_code.
            // Audit 2026-07 (G5): seed osnovy NEDOÚČTOVÁVÁ historické doklady (FV/PF/pokladna) —
            // ty zůstanou beze zápisu v deníku, dokud se ručně nespustí backfill CLI
            // (api/bin/backfill-accounting.php, api/bin/backfill-cash-accounting.php). Pending
            // počet se zaloguje do audit logu, FE si stav před přepnutím ověří přes
            // GET /api/settings/mode-switch-preview a nabídne uživateli instrukci k backfillu.
            if (array_key_exists('accounting_mode', $body) && $body['accounting_mode'] === 'double_entry') {
                if (($current['accounting_mode'] ?? null) !== 'double_entry') {
                    // Stejný vstup do podvojného účetnictví jako zřízení firmy a aktivační
                    // průvodce: osnova, výchozí automatika účetní jednotky a forma zápisu.
                    $actor = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
                    $this->supplierInitializer->enterDoubleEntry($id, (int) ($actor['id'] ?? 0) ?: null);
                } else {
                    $this->coaSeeder->seedForSupplier($id);
                }
                $pending = $this->pendingAccountingBackfillCounts($id);
                if ($pending['total'] > 0) {
                    $this->log($request, 'supplier.mode_switch_pending_backfill', $id, $pending);
                }
            }
            // F7 (mustFix #9) — WARN (nebrání) při přepnutí ai_provider na providera BEZ
            // nakonfigurovaných credentials → extrakce by tiše selhala. Audit warning;
            // FE si stav creds tahá z /ai/credentials a zobrazí banner.
            if (array_key_exists('ai_provider', $body) && !$this->aiProviderHasCredentials($id, (string) $body['ai_provider'])) {
                $this->log($request, 'supplier.ai_provider_no_credentials', $id, ['ai_provider' => (string) $body['ai_provider']]);
            }
            if ($frameworkChanged) {
                $this->log($request, 'supplier.accounting_framework_changed', $id, [
                    'accounting_framework' => $accountingFramework,
                    'effective_from' => $accountingFrameworkEffectiveFrom,
                ]);
            }
            $this->log($request, 'supplier.updated', $id, ['fields' => array_keys(array_intersect_key($body, array_flip($allowed)))]);
            if ($settingsTransactionActive) {
                $this->finishSettingsTransaction($settingsTransactionOwner);
            }
        } catch (\Throwable $e) {
            if ($settingsTransactionActive) {
                $this->rollbackSettingsTransaction($settingsTransactionOwner, $e);
            }
            throw $e;
        }
        return $this->respondSupplier($request, $response, $id);
    }

    /**
     * GET /api/suppliers/{id}/delete-preview — co smazání firmy odstraní (počty řádků),
     * a čím se smazání potvrzuje (IČO, u firmy bez IČO přesný název).
     */
    public function deleteSupplierPreview(Request $request, Response $response, array $args): Response
    {
        if (!$this->guard($request, $response, $err)) return $err;
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0 || $this->membershipDenies($request, $id)) {
            return Json::error($response, 'not_found', 'Supplier nenalezen.', 404);
        }
        try {
            $plan = $this->companyPurge->preview($id, true);
        } catch (\MyInvoice\Service\System\CompanyPurgeException $e) {
            return Json::error($response, $e->reason === 'not_found' ? 'not_found' : $e->reason, $e->getMessage(), $e->reason === 'not_found' ? 404 : 409);
        }
        $tables = [];
        foreach ($plan['children'] as $child) {
            $tables[$child['table']] = ($tables[$child['table']] ?? 0) + $child['rows'];
        }
        foreach ($plan['counts'] as $table => $n) {
            $tables[$table] = ($tables[$table] ?? 0) + $n;
        }
        arsort($tables);
        $ic = $plan['supplier']['ic'];
        return Json::ok($response, [
            'id' => $id,
            'company_name' => $plan['supplier']['company_name'],
            'ic' => $ic !== '' ? $ic : null,
            'confirm_with' => $ic !== '' ? 'ic' : 'company_name',
            'total_rows' => array_sum($tables),
            'tables' => array_map(static fn (string $t, int $n): array => ['table' => $t, 'rows' => $n], array_keys($tables), array_values($tables)),
            'protected_tables' => count(array_unique($plan['guards'])),
            'files' => count($plan['files']),
            'is_last' => (int) $this->db->pdo()->query('SELECT COUNT(*) FROM supplier')->fetchColumn() <= 1,
        ]);
    }

    /**
     * DELETE /api/suppliers/{id} — nevratně smaže firmu se VŠEMI daty (doklady, deník,
     * mzdy, podání, SVJ, DMS) i soubory v úložišti. Rozhodnutí vlastníka produktu:
     * smazání projde vždy, odpovědnost nese uživatel. Pojistkou je opsání IČO (u firmy
     * bez IČO přesného názvu) v těle `confirm`. Mazání dělá {@see \MyInvoice\Service\System\CompanyPurgeService}
     * v jedné transakci; tabulky jen pro přidávání jen na dobu mazání zbaví triggerů.
     * Auditní záznam se zapíše mimo smazanou firmu (`activity_log.supplier_id` NULL).
     */
    public function deleteSupplierById(Request $request, Response $response, array $args): Response
    {
        if (!$this->guard($request, $response, $err)) return $err;
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) return Json::error($response, 'validation_failed', 'Neplatné id.', 400);
        if ($this->membershipDenies($request, $id)) {
            return Json::error($response, 'not_found', 'Supplier nenalezen.', 404);
        }

        $pdo = $this->db->pdo();
        $count = (int) $pdo->query("SELECT COUNT(*) FROM supplier")->fetchColumn();
        if ($count <= 1) {
            return Json::error($response, 'cannot_delete_last', 'Posledního supplier nelze smazat.', 409);
        }
        $stmt = $pdo->prepare('SELECT company_name, ic FROM supplier WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return Json::error($response, 'not_found', 'Supplier nenalezen.', 404);
        }
        $ic = trim((string) $row['ic']);
        $expected = $ic !== '' ? $ic : trim((string) $row['company_name']);
        $body = (array) ($request->getParsedBody() ?? []);
        $confirm = is_scalar($body['confirm'] ?? null) ? trim((string) $body['confirm']) : '';
        if ($expected === '' || $confirm !== $expected) {
            return Json::error($response, 'confirmation_mismatch', $ic !== ''
                ? 'Smazání potvrďte opsáním IČO firmy.'
                : 'Smazání potvrďte opsáním přesného názvu firmy.', 422);
        }

        try {
            $result = $this->companyPurge->purge($id, true, true);
        } catch (\MyInvoice\Service\System\CompanyPurgeException $e) {
            $this->diagnostics->error('Smazání firmy selhalo', ['supplier_id' => $id, 'reason' => $e->reason, 'error' => $e->getMessage()]);
            return match ($e->reason) {
                'not_found' => Json::error($response, 'not_found', 'Supplier nenalezen.', 404),
                'trigger_restore_failed' => Json::internalError($response, 'trigger_restore_failed', $e->getMessage(), 500),
                default => Json::error($response, $e->reason, $e->getMessage(), 409),
            };
        } catch (\Throwable $e) {
            $this->diagnostics->error('Smazání firmy selhalo', ['supplier_id' => $id, 'error' => $e->getMessage()]);
            return Json::internalError($response, 'delete_failed', 'Smazání firmy selhalo, nic se nesmazalo: ' . $e->getMessage(), 500);
        }

        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $audit = [
            'company_name' => (string) $row['company_name'],
            'ic' => $ic !== '' ? $ic : null,
            'rows' => (int) $result['preview']['total'],
            'tables' => count($result['preview']['counts']),
            'protected_tables' => (int) $result['triggers'],
            'files' => (int) $result['files_removed'],
        ];
        $this->diagnostics->notice('Firma smazána', ['supplier_id' => $id, 'user_id' => (int) ($user['id'] ?? 0)] + $audit);
        $this->logger->log('supplier.deleted', (int) ($user['id'] ?? 0), 'supplier', $id, $audit,
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'));
        return Json::ok($response, ['deleted' => true, 'rows' => $audit['rows']]);
    }

    private function finishSettingsTransaction(bool $ownsTransaction): void
    {
        if ($ownsTransaction) {
            $this->db->pdo()->commit();
        } else {
            $this->db->pdo()->exec('RELEASE SAVEPOINT settings_company_change');
        }
    }

    private function rollbackSettingsTransaction(bool $ownsTransaction, ?\Throwable $failure = null): void
    {
        $pdo = $this->db->pdo();
        if ($failure !== null && TransactionFailure::rollbackIfAborted($pdo, $failure)) {
            return;
        }
        if (!$pdo->inTransaction()) {
            return;
        }
        if ($ownsTransaction) {
            $pdo->rollBack();
        } else {
            $pdo->exec('ROLLBACK TO SAVEPOINT settings_company_change');
            $pdo->exec('RELEASE SAVEPOINT settings_company_change');
        }
    }

    /**
     * Detail firmy. Sloupce se načtou všechny kvůli dopočtům níže, ven ale jde jen
     * allowlist {@see SupplierResponseFields} podle oprávnění volajícího.
     */
    private function respondSupplier(Request $request, Response $response, int $id, bool $minimal = false): Response
    {
        if ($id <= 0) return Json::error($response, 'not_found', 'Supplier nenalezen.', 404);
        $stmt = $this->db->pdo()->prepare(
            'SELECT s.*, c.name_cs AS country_name_cs, c.name_en AS country_name_en, c.iso2 AS country_iso,
                    cur.code AS default_currency
               FROM supplier s
               JOIN countries c ON c.id = s.country_id
          LEFT JOIN currencies cur ON cur.id = s.default_currency_id AND cur.supplier_id = s.id
              WHERE s.id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) return Json::error($response, 'not_found', 'Supplier nenalezen.', 404);
        $row['id']                       = (int) $row['id'];
        if ($minimal) {
            $row['is_vat_payer']    = (bool) $row['is_vat_payer'];
            $row['accounting_mode'] = (string) ($row['accounting_mode'] ?? 'tax_evidence');
            return Json::ok($response, SupplierResponseFields::minimal($row));
        }
        $row['stock_method'] = StockAccountingMethod::isA($this->db->pdo(), $id, date('Y-m-d')) ? 'A' : 'B';
        $row['accounting_framework']     = $this->accountingFramework->forDate($id, date('Y-m-d'));
        $row['accounting_framework_history'] = $this->accountingFramework->history($id);
        $row['tax_accounting_decree_effective'] = $this->accountingDecree->forDate($id, date('Y-m-d'));
        $accountingMode = $this->accountingModes->forDate($id, date('Y-m-d'));
        $row['tax_accounting_decree_is_derived'] = $accountingMode === 'double_entry';
        $row['accounting_profile_recommendation'] = \MyInvoice\Service\Accounting\LegalFormProfileRecommendation::forLegalForm($row['legal_form'] ?? null, $accountingMode);
        $row['is_vat_payer']             = (bool) $row['is_vat_payer'];
        // Uložený CZ-NACE přeložený přes číselník ČINNOSTI — UI z něj pozná, že kód
        // sice existuje, ale po přechodu na NACE rev. 2.1 (1. 1. 2026) už EXPIROVAL
        // a EPO by na něj hlásilo propustnou chybu 30. Read-only, dopočítané.
        $row['cz_nace_resolved'] = \MyInvoice\Service\Report\EpoOkecCodebook::describe(
            $row['cz_nace_code'] ?? null
        );
        $history = $this->db->pdo()->prepare(
            'SELECT id, effective_from, is_vat_payer, is_identified, note, annual_deduction_percent
               FROM supplier_vat_status_history WHERE supplier_id = ? ORDER BY effective_from'
        );
        $history->execute([$id]);
        $row['vat_status_history'] = array_map(static fn (array $item): array => [
            'id' => (int) $item['id'],
            'effective_from' => (string) $item['effective_from'],
            'is_vat_payer' => (bool) $item['is_vat_payer'],
            'is_identified' => (bool) $item['is_identified'],
            'note' => $item['note'] !== null ? (string) $item['note'] : null,
            'annual_deduction_percent' => (float) $item['annual_deduction_percent'],
        ], $history->fetchAll(\PDO::FETCH_ASSOC) ?: []);
        // Zastoupení daňovým poradcem (§29/2 DŘ, migrace 1662) — stejný vzor jako
        // vat_status_history výše, jen bez annual_deduction_percent.
        $row['tax_representation_history'] = $this->taxRepresentation->history($id);
        // Identifikovaná osoba (§ 6g–6l, issue #94) — doplněk k neplátci.
        $row['is_identified']            = (bool) ($row['is_identified'] ?? false);
        $row['oss_enabled']              = (bool) ($row['oss_enabled'] ?? false);
        $row['oss_return_currency']      = (string) ($row['oss_return_currency'] ?? 'EUR');
        $row['default_vat_rate_id']      = (int) $row['default_vat_rate_id'];
        $row['default_currency_id']      = (int) $row['default_currency_id'];
        $row = SupplierInvoiceDefaults::normalizeResponse($row);
        $row['auto_send_reminders']      = (bool) $row['auto_send_reminders'];
        $row['reminder_days_after_due']  = (int) ($row['reminder_days_after_due'] ?? 3);
        $row['auto_generate_recurring']  = (bool) ($row['auto_generate_recurring'] ?? true);
        $row['default_prices_include_vat'] = (bool) ($row['default_prices_include_vat'] ?? false);
        $row['default_rounding_mode'] = \MyInvoice\Service\Invoice\InvoiceRounding::orDefault($row['default_rounding_mode'] ?? null);
        $row['embed_isdoc']              = (bool) ($row['embed_isdoc'] ?? true);
        $row['public_isdoc_enabled']     = (bool) ($row['public_isdoc_enabled'] ?? false);
        $row['email_attach_isdoc']       = (bool) ($row['email_attach_isdoc'] ?? false);
        $row['invoice_qr_include_due_date'] = (bool) ($row['invoice_qr_include_due_date'] ?? false);
        $row['purchase_invoice_qr_include_due_date'] = (bool) ($row['purchase_invoice_qr_include_due_date'] ?? false);
        // Režim účetnictví (Epic F0, migrace 1001)
        $row['accounting_mode']          = (string) ($row['accounting_mode'] ?? 'tax_evidence');
        // „Vést účetnictví" (migrace 1179) — vypnuté schová účetní sekce z menu. Na licenci
        // vliv nemá: licencují se všechny firmy i uživatelé bez ohledu na tenhle přepínač.
        $row['accounting_enabled']       = (bool) ($row['accounting_enabled'] ?? true);
        // „Vést mzdy" (migrace 1187, opt-in od 1290) — stejný vzor jako sklad níž:
        // chybějící hodnota znamená vypnuto, ne zapnuto.
        $row['payroll_enabled']          = PayrollInstanceAvailability::allows($this->config) && (bool) ($row['payroll_enabled'] ?? false);
        // Doklad po úhradě proformy (issue #39, migrace 1565 + 1567). Chybějící hodnota
        // = nedoběhlá migrace; fallback drží VÝCHOZÍ režim (daňový doklad k přijaté
        // platbě) a hlavně nenechá FE select bez vybrané položky — ten by se vykreslil
        // prázdný a uložil prázdnou hodnotu.
        $row['proforma_payment_document'] = in_array(
            $row['proforma_payment_document'] ?? null,
            ProformaPaymentDocuments::modes(),
            true,
        ) ? (string) $row['proforma_payment_document'] : ProformaPaymentDocuments::MODE_ALWAYS_TAX_DOCUMENT;
        $row['allow_refund_invoices']    = (bool) ($row['allow_refund_invoices'] ?? false);
        $row['credit_note_auto_offset']  = (bool) ($row['credit_note_auto_offset'] ?? false);
        $row['dashboard_work_reports']   = (bool) ($row['dashboard_work_reports'] ?? true);
        $row['tags_enabled']             = (bool) ($row['tags_enabled'] ?? false);
        $row['invoice_internal_note_enabled'] = (bool) ($row['invoice_internal_note_enabled'] ?? false);
        $row['invoice_item_description_suggest'] = (bool) ($row['invoice_item_description_suggest'] ?? false);
        // Zjednodušený daňový doklad (migrace 2037): klíče vrátit vždy, i bez migrace.
        $row['simplified_number_format'] = ($row['simplified_number_format'] ?? null) ?: null;
        $row['simplified_hide_customer_default'] = (bool) ($row['simplified_hide_customer_default'] ?? false);
        $row['simplified_no_bank_transfer'] = (bool) ($row['simplified_no_bank_transfer'] ?? false);
        // Sklad (Epic SKLAD, migrace 1023) — opt-in modul; FE nav sekci gatuje MeAction.
        $row['stock_enabled']            = StockInstanceAvailability::allows($this->config) && (bool) ($row['stock_enabled'] ?? false);
        $row['stock_fifo_from']          = $row['stock_enabled'] ? ($row['stock_fifo_from'] ?? null) : null;
        $row['stock_fifo_opening_basis'] = $row['stock_fifo_from'] !== null ? ($row['stock_fifo_opening_basis'] ?? 'book') : null;
        $row['stock_fifo_accounting_from'] = $row['stock_enabled'] ? ($row['stock_fifo_accounting_from'] ?? null) : null;
        $row['dimensions_enabled']       = (bool) ($row['dimensions_enabled'] ?? false);
        $row['stock_auto_issue']         = (bool) ($row['stock_auto_issue'] ?? true);
        // Od kterého stavu objednávky se zboží počítá „na cestě" (migrace 1331,
        // rozhodnutí #2). Výchozí 'sent' musí odpovídat fallbacku
        // v InTransitRepository::inTransitStates(), jinak by obrazovka ukazovala
        // jiný stav, než podle kterého se doopravdy počítá.
        $row['stock_in_transit_from']    = (string) ($row['stock_in_transit_from'] ?? 'sent');
        // Auto-post hook (A2, migrace 1035) — opt-in auto-zaúčtování; FE gatuje na double_entry.
        // Efektivní stav: úroveň document.* v Automatice účtování, podle které se opravdu účtuje.
        $row['auto_post_invoices']       = $this->autoPostingPolicy->documentAutoPostEnabled($id, \MyInvoice\Service\Accounting\OperationType::DOCUMENT_INVOICE);
        $row['auto_post_purchases']      = $this->autoPostingPolicy->documentAutoPostEnabled($id, \MyInvoice\Service\Accounting\OperationType::DOCUMENT_PURCHASE);
        $row['auto_match_other_items']   = (bool) ($row['auto_match_other_items'] ?? false);
        // Datum přijetí u importu (migrace 1848). Chybějící hodnota = nedoběhlá migrace;
        // fallback drží VÝCHOZÍ režim a hlavně nenechá FE select bez vybrané položky.
        $row['purchase_import_received_at'] = in_array(
            $row['purchase_import_received_at'] ?? null,
            \MyInvoice\Service\Import\ImportedReceivedDatePolicy::MODES,
            true,
        ) ? (string) $row['purchase_import_received_at']
          : \MyInvoice\Service\Import\ImportedReceivedDatePolicy::DEFAULT_MODE;
        // F7 — AI provider selection (non-secret; klíče `*_enc` jsou níže redigovány).
        $row['ai_provider']              = (string) ($row['ai_provider'] ?? 'anthropic');
        $row['ai_data_region']           = (string) ($row['ai_data_region'] ?? 'us');
        $row['client_ai_extraction_enabled'] = (bool) ($row['client_ai_extraction_enabled'] ?? false);
        $row['client_ai_extraction_monthly_limit'] = (int) ($row['client_ai_extraction_monthly_limit'] ?? 100);
        $row['ai_eu_residency_required'] = (bool) ($row['ai_eu_residency_required'] ?? false);
        $row = SupplierBrandingSettings::normalizeResponse($row);
        $row['default_branding_profile_id'] = $row['default_branding_profile_id'] !== null
            ? (int) $row['default_branding_profile_id']
            : null;
        $row['has_email_logo']           = SafeLogoPath::resolve($row['logo_path'] ?? null, $row['id']) !== null;
        $row['payment_thanks_enabled']        = (bool) ($row['payment_thanks_enabled'] ?? false);
        $row['payment_thanks_auto_send']      = (bool) ($row['payment_thanks_auto_send'] ?? false);
        $row['payment_thanks_default_checked']= (bool) ($row['payment_thanks_default_checked'] ?? false);
        $row['payment_thanks_attach_paid_pdf']= (bool) ($row['payment_thanks_attach_paid_pdf'] ?? false);
        $row['payment_thanks_max_age_days']   = (int) ($row['payment_thanks_max_age_days'] ?? 30);
        // Kopie odchozích e-mailů dodavateli (migrace 0102) — parsed objekt nebo null.
        $sc = $row['self_copy'] !== null ? json_decode((string) $row['self_copy'], true) : null;
        $row['self_copy'] = is_array($sc) && $sc !== [] ? $sc : null;
        // Efektivní cfg fallback per typ — UI ho ukáže u volby „dle konfigurace".
        // `approvals` má v cfg dva flagy (žádost/upomínka) — posíláme oba.
        $row['cfg_self_copy_fallback'] = [
            'documents'          => ((bool) $this->config->get('smtp.cc_supplier_on_send', false)) ? 'cc' : 'off',
            'reminders'          => ((bool) $this->config->get('smtp.cc_supplier_on_reminder', false)) ? 'cc' : 'off',
            'approvals'          => ((bool) $this->config->get('approval.cc_supplier_on_approval', true)) ? 'bcc' : 'off',
            'approval_reminders' => ((bool) $this->config->get('approval.cc_supplier_on_approval_reminder', true)) ? 'bcc' : 'off',
        ];
        // Globální cfg fallback pro varsymbol — UI ho použije jako placeholder
        // u prázdných per-supplier polí (aby uživatel viděl, jaká šablona by se
        // použila kdyby ponechal pole prázdné).
        $row['cfg_varsymbol_fallback'] = [
            'invoice'     => (string) $this->config->get('varsymbol.templates.invoice', ''),
            'proforma'    => (string) $this->config->get('varsymbol.templates.proforma', ''),
            'credit_note' => (string) $this->config->get('varsymbol.templates.credit_note', ''),
            // Přijaté faktury nemají cfg fallback — výchozí je vestavěná šablona generátoru.
            'purchase'    => \MyInvoice\Repository\PurchaseInvoiceRepository::PURCHASE_DEFAULT_TEMPLATE,
        ];
        // Featura G — preventivní varování na kolizi číselných řad (VS napříč
        // supplier-wide i per-client šablonami). FE dělá živou kontrolu jen nad
        // supplier-wide poli; backend navíc pokrývá per-client přepsání.
        $row['number_series_collisions'] = $this->seriesCollisions->findForSupplier($id);
        // Bezpečnost: ven jde jen allowlist, ne `s.*` minus denylist. Tajemství (`*_enc`,
        // salt, tokeny integrací), adresy AI endpointů, počítadla a interní značky
        // v něm nejsou vůbec; citlivé skupiny dostane jen ten, kdo je smí upravovat.
        return Json::ok($response, SupplierResponseFields::full($row, $request));
    }

    private function nullable(array $b, string $key): ?string
    {
        $v = trim((string) ($b[$key] ?? ''));
        return $v === '' ? null : $v;
    }

    /**
     * Prázdná číselná a datumová pole firmy převede na hodnotu, kterou sloupec unese
     * (viz SUPPLIER_BLANK_VALUES / SUPPLIER_BLANK_KEEPS_CURRENT). Vyplněné celočíselné
     * pole musí být nezáporné celé číslo, jinak by UPDATE spadl na téže chybě DB.
     *
     * @param array<string, mixed> $body
     * @return string|null chybová hláška, nebo null
     */
    private static function normalizeSupplierBlankFields(array &$body): ?string
    {
        foreach ([...array_keys(self::SUPPLIER_BLANK_VALUES), ...self::SUPPLIER_BLANK_KEEPS_CURRENT] as $field) {
            if (!array_key_exists($field, $body)) {
                continue;
            }
            $value = is_string($body[$field]) ? trim($body[$field]) : $body[$field];
            if ($value !== null && $value !== '') {
                // Odkaz na číselník (`*_id`) nulu neunese, skončil by na cizím klíči.
                $isReference = str_ends_with($field, '_id');
                if (in_array($field, self::SUPPLIER_BLANK_KEEPS_CURRENT, true)
                    && (is_bool($value) || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $isReference ? 1 : 0]]) === false)
                ) {
                    return $isReference
                        ? "Pole '$field' musí být kladné celé číslo."
                        : "Pole '$field' musí být nezáporné celé číslo.";
                }
                continue;
            }
            if (array_key_exists($field, self::SUPPLIER_BLANK_VALUES)) {
                $body[$field] = self::SUPPLIER_BLANK_VALUES[$field];
            } else {
                unset($body[$field]);
            }
        }
        return null;
    }

    /**
     * F7 — má daný provider u suppliera nakonfigurovaný API klíč (`*_enc` non-null)?
     * Používá se jen pro non-blocking warning při přepnutí ai_provider.
     */
    private function aiProviderHasCredentials(int $supplierId, string $provider): bool
    {
        $col = match ($provider) {
            'anthropic'    => 'anthropic_api_key_enc',
            'azure_openai' => 'azure_openai_api_key_enc',
            'openai'       => 'openai_api_key_enc',
            'gemini'       => 'gemini_api_key_enc',
            'ollama'       => 'ollama_default_model',
            default        => null,
        };
        if ($col === null) {
            return false;
        }
        $stmt = $this->db->pdo()->prepare("SELECT $col IS NOT NULL FROM supplier WHERE id = ?");
        $stmt->execute([$supplierId]);
        return (bool) $stmt->fetchColumn();
    }

    public function listCurrencies(Request $request, Response $response): Response
    {
        $sid = (int) $request->getAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0);
        $stmt = $this->db->pdo()->prepare(
            'SELECT c.id, c.code, c.label, c.symbol, c.name_cs, c.name_en, c.decimals,
                    c.is_active, c.is_default,
                    c.account_number, c.bank_code, c.bank_name, c.iban, c.bic,
                    (
                        (SELECT COUNT(*) FROM invoices i WHERE i.currency_id = c.id)
                      + (SELECT COUNT(*) FROM purchase_invoices pi WHERE pi.currency_id = c.id OR pi.payment_currency_id = c.id)
                      + (SELECT COUNT(*) FROM projects p WHERE p.currency_id = c.id)
                      + (SELECT COUNT(*) FROM recurring_invoice_templates rit WHERE rit.currency_id = c.id)
                    ) AS invoices_count
               FROM currencies c
              WHERE c.supplier_id = ?
           ORDER BY c.code, c.is_default DESC, c.label'
        );
        $stmt->execute([$sid]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id']              = (int) $r['id'];
            $r['decimals']        = (int) $r['decimals'];
            $r['is_active']       = (bool) $r['is_active'];
            $r['is_default']      = (bool) $r['is_default'];
            $r['invoices_count']  = (int) $r['invoices_count'];
        }
        return Json::ok($response, $rows);
    }

    public function updateCurrency(Request $request, Response $response, array $args): Response
    {
        if (!$this->guard($request, $response, $err)) return $err;
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) return Json::error($response, 'validation_failed', 'Neplatné id.', 400);

        $sid = (int) $request->getAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0);
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT code, supplier_id, account_number, bank_code, bank_name, iban, bic FROM currencies WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) return Json::error($response, 'not_found', 'Měna nenalezena.', 404);
        if ((int) $row['supplier_id'] !== $sid) {
            return Json::error($response, 'wrong_supplier', 'Tato měna patří jinému supplier.', 403);
        }
        $code = (string) $row['code'];

        $body = (array) ($request->getParsedBody() ?? []);
        if (($claimed = $this->rejectForeignBankAccount($request, $response, $sid, $body)) !== null) {
            return $claimed;
        }
        // label je NOT NULL; prázdný název by níž spadl na chybě DB (500).
        if (array_key_exists('label', $body) && (!is_scalar($body['label']) || trim((string) $body['label']) === '')) {
            return Json::error($response, 'validation_failed', 'Název účtu je povinný.', 400,
                ['fields' => ['label' => ['Název účtu je povinný.']]]);
        }
        if (($fieldErrors = self::currencyFieldErrors($body, $row)) !== []) {
            return Json::error($response, 'validation_failed', (string) reset($fieldErrors)[0], 422, ['fields' => $fieldErrors]);
        }
        $allowed = ['label', 'symbol', 'decimals', 'is_active', 'is_default', 'account_number', 'bank_code', 'bank_name', 'iban', 'bic'];
        $sets = [];
        $params = [];
        foreach ($allowed as $f) {
            if (array_key_exists($f, $body)) {
                $sets[] = "$f = ?";
                if (in_array($f, ['is_active', 'is_default'], true)) {
                    $params[] = (int) (bool) $body[$f];
                } elseif ($f === 'decimals') {
                    $params[] = max(0, min(6, (int) $body[$f]));
                } elseif ($f === 'symbol') {
                    // NOT NULL sloupec — prázdné ulož jako '' (ne null).
                    $params[] = (string) $body[$f];
                } elseif (in_array($f, ['account_number', 'bank_code', 'bank_name', 'iban', 'bic'], true)) {
                    $params[] = CurrencyBankAccountFields::normalizedField($f, $body[$f]);
                } else {
                    $params[] = ($body[$f] === '' || $body[$f] === null) ? null : $body[$f];
                }
            }
        }
        if (empty($sets)) {
            return $this->respondCurrencyById($response, $id);
        }

        // Pokud je is_default=1, vypneme default na ostatních řádcích pro stejný code v RÁMCI supplier
        if (array_key_exists('is_default', $body) && (int) (bool) $body['is_default'] === 1) {
            $pdo->prepare('UPDATE currencies SET is_default = 0 WHERE supplier_id = ? AND code = ? AND id <> ?')
                ->execute([$sid, $code, $id]);
        }

        $params[] = $id;
        $sql = 'UPDATE currencies SET ' . implode(', ', $sets) . ' WHERE id = ?';
        $pdo->prepare($sql)->execute($params);

        // Pokud se měnily bank fields, invaliduj PDF cache faktur v této měně (drafty + faktury bez snapshotu)
        $bankFields = ['account_number', 'bank_code', 'bank_name', 'iban', 'bic'];
        $changedBankFields = array_intersect($bankFields, array_keys($body));
        $invalidated = 0;
        if (!empty($changedBankFields)) {
            $invalidated = $this->pdf->invalidateByCurrency($id);
            // Účet zadaný na měně musí vidět i registr vlastních účtů — jinak se do
            // něj dostane až prvním importem výpisu a do té doby nemá účtování banky
            // na co mapovat analytiku 221. Původní řádek registru se ZÁMĚRNĚ neruší:
            // váže se na něj naimportovaná historie (viz OwnBankAccountRegistrar).
            $registered = OwnBankAccountRegistrar::syncFromCurrency($pdo, $sid, $id, $this->bankOwnership);
            if (!$registered) {
                // Tichý neúspěch je horší než hlučný: firma věří, že účet má
                // zaevidovaný, a účtování banky přitom nemá co mapovat. Typicky
                // zahraniční IBAN (kanonizace umí jen CZ) nebo účet nárokovaný
                // jinou firmou.
                $this->log($request, 'currency.bank_account_not_registered', $id, [
                    'code' => $code,
                    'reason' => 'canonical_unavailable_or_claimed',
                ]);
            }
        }

        $this->log($request, 'currency.updated', $id, [
            'code' => $code,
            'fields' => array_keys(array_intersect_key($body, array_flip($allowed))),
            'pdf_invalidated' => $invalidated,
        ]);

        return $this->respondCurrencyById($response, $id);
    }

    /**
     * Ruční zadání účtu v měně: bankovní údaje ({@see CurrencyBankAccountFields}) a texty
     * delší než sloupec `currencies` jsou chyba zadání (422), ne chyba databáze.
     *
     * @param array<string,mixed> $body
     * @param array<string,mixed> $stored uložené hodnoty upravovaného účtu
     * @return array<string,list<string>>
     */
    private static function currencyFieldErrors(array $body, array $stored = []): array
    {
        $errors = CurrencyBankAccountFields::validationErrors($body, $stored);
        foreach (self::CURRENCY_TEXT_LIMITS as $field => [$label, $limit]) {
            if (is_scalar($body[$field] ?? null) && mb_strlen((string) $body[$field]) > $limit) {
                $errors[$field] = [sprintf('%s může mít nejvýše %d znaků.', $label, $limit)];
            }
        }
        return $errors;
    }

    private function respondCurrencyById(Response $response, int $id): Response
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, code, label, symbol, name_cs, name_en, decimals, is_active, is_default,
                    account_number, bank_code, bank_name, iban, bic
               FROM currencies WHERE id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) return Json::error($response, 'not_found', 'Měna nenalezena.', 404);
        $row['id']         = (int) $row['id'];
        $row['decimals']   = (int) $row['decimals'];
        $row['is_active']  = (bool) $row['is_active'];
        $row['is_default'] = (bool) $row['is_default'];
        return Json::ok($response, $row);
    }

    // ============================================================================
    // VAT RATES (číselník DPH sazeb)
    // ============================================================================

    public function listVatRates(Request $request, Response $response): Response
    {
        $rows = $this->db->pdo()->query(
            'SELECT v.id, v.code, v.rate_percent, v.country, v.label_cs, v.label_en, v.is_default,
                    v.is_reverse_charge, v.valid_from, v.valid_to,
                    (SELECT COUNT(*) FROM invoice_items i WHERE i.vat_rate_id = v.id) AS items_count
               FROM vat_rates v
           ORDER BY v.country, v.rate_percent DESC'
        )->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id']                = (int) $r['id'];
            $r['rate_percent']      = (float) $r['rate_percent'];
            $r['is_default']        = (bool) $r['is_default'];
            $r['is_reverse_charge'] = (bool) $r['is_reverse_charge'];
            $r['items_count']       = (int) $r['items_count'];
        }
        return Json::ok($response, $rows);
    }

    public function createVatRate(Request $request, Response $response): Response
    {
        if (!$this->globalCodebookGuard($request, $response, $err)) return $err;
        $b = (array) ($request->getParsedBody() ?? []);
        $code = trim((string) ($b['code'] ?? ''));
        $rate = (float) ($b['rate_percent'] ?? -1);
        if ($code === '' || $rate < 0) {
            return Json::error($response, 'validation_failed', 'code a rate_percent jsou povinné.', 400);
        }
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO vat_rates (code, rate_percent, country, label_cs, label_en, is_default,
                                    is_reverse_charge, valid_from, valid_to)
             VALUES (?,?,?,?,?,?,?,?,?)'
        );
        $stmt->execute([
            $code, $rate,
            strtoupper((string) ($b['country'] ?? 'CZ')),
            (string) ($b['label_cs'] ?? $code),
            (string) ($b['label_en'] ?? $code),
            !empty($b['is_default']) ? 1 : 0,
            !empty($b['is_reverse_charge']) ? 1 : 0,
            (string) ($b['valid_from'] ?? date('Y-m-d')),
            !empty($b['valid_to']) ? (string) $b['valid_to'] : null,
        ]);
        $id = (int) $this->db->pdo()->lastInsertId();
        if (!empty($b['is_default'])) $this->makeOnlyDefault($id, (string) ($b['country'] ?? 'CZ'));
        $this->log($request, 'vat_rate.created', $id, ['code' => $code, 'rate' => $rate]);
        return Json::ok($response, ['id' => $id], 201);
    }

    public function updateVatRate(Request $request, Response $response, array $args): Response
    {
        if (!$this->globalCodebookGuard($request, $response, $err)) return $err;
        $id = (int) ($args['id'] ?? 0);
        $b = (array) ($request->getParsedBody() ?? []);
        $allowed = ['code', 'rate_percent', 'country', 'label_cs', 'label_en',
                    'is_default', 'is_reverse_charge', 'valid_from', 'valid_to'];
        $sets = []; $params = [];
        foreach ($allowed as $f) {
            if (array_key_exists($f, $b)) {
                $sets[] = "$f = ?";
                $params[] = in_array($f, ['is_default', 'is_reverse_charge'], true)
                    ? ((int) (bool) $b[$f])
                    : ($b[$f] === '' ? null : $b[$f]);
            }
        }
        if (empty($sets)) return Json::ok($response, ['ok' => true]);
        $params[] = $id;
        $this->db->pdo()->prepare('UPDATE vat_rates SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
        if (!empty($b['is_default'])) $this->makeOnlyDefault($id, (string) ($b['country'] ?? 'CZ'));
        $this->log($request, 'vat_rate.updated', $id, ['fields' => array_keys($b)]);
        return Json::ok($response, ['ok' => true]);
    }

    public function deleteVatRate(Request $request, Response $response, array $args): Response
    {
        if (!$this->globalCodebookGuard($request, $response, $err)) return $err;
        $id = (int) ($args['id'] ?? 0);
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM invoice_items WHERE vat_rate_id = ?');
        $stmt->execute([$id]);
        $count = (int) $stmt->fetchColumn();
        if ($count > 0) {
            return Json::error($response, 'has_dependencies',
                "Sazbu nelze smazat — používá ji $count položek faktur. Nastav jí konec platnosti (valid_to).", 409);
        }
        try {
            $this->db->pdo()->prepare('DELETE FROM vat_rates WHERE id = ?')->execute([$id]);
        } catch (\PDOException $e) {
            if ($e->getCode() !== '23000') {
                throw $e;
            }
            return Json::error($response, 'has_dependencies',
                'Sazbu nelze smazat — používají ji jiné záznamy (klienti, karty, ceník, doklady). Nastav jí konec platnosti (valid_to).', 409);
        }
        $this->log($request, 'vat_rate.deleted', $id, []);
        return Json::ok($response, ['deleted' => true]);
    }

    private function makeOnlyDefault(int $id, string $country): void
    {
        $this->db->pdo()->prepare(
            'UPDATE vat_rates SET is_default = 0 WHERE id <> ? AND country = ?'
        )->execute([$id, strtoupper($country)]);
    }

    // ============================================================================
    // COUNTRIES (číselník zemí)
    // ============================================================================

    public function listCountries(Request $request, Response $response): Response
    {
        $rows = $this->db->pdo()->query(
            'SELECT c.id, c.iso2, c.iso3, c.name_cs, c.name_en, c.is_eu,
                    (SELECT COUNT(*) FROM clients cl WHERE cl.country_id = c.id) +
                    (SELECT COUNT(*) FROM supplier s WHERE s.country_id = c.id) AS uses_count
               FROM countries c ORDER BY c.name_cs'
        )->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id']         = (int) $r['id'];
            $r['is_eu']      = (bool) $r['is_eu'];
            $r['uses_count'] = (int) $r['uses_count'];
        }
        return Json::ok($response, $rows);
    }

    public function createCountry(Request $request, Response $response): Response
    {
        if (!$this->globalCodebookGuard($request, $response, $err)) return $err;
        $b = (array) ($request->getParsedBody() ?? []);
        $iso2 = strtoupper(trim((string) ($b['iso2'] ?? '')));
        if (!preg_match('/^[A-Z]{2}$/', $iso2)) {
            return Json::error($response, 'validation_failed', 'iso2 musí být 2 znaky.', 400);
        }
        try {
            $this->db->pdo()->prepare(
                'INSERT INTO countries (iso2, iso3, name_cs, name_en, is_eu) VALUES (?,?,?,?,?)'
            )->execute([
                $iso2,
                strtoupper((string) ($b['iso3'] ?? '')),
                (string) ($b['name_cs'] ?? ''),
                (string) ($b['name_en'] ?? ''),
                !empty($b['is_eu']) ? 1 : 0,
            ]);
        } catch (\PDOException $e) {
            return Json::error($response, 'duplicate', 'Země s tímto iso2 už existuje.', 409);
        }
        $id = (int) $this->db->pdo()->lastInsertId();
        $this->log($request, 'country.created', $id, ['iso2' => $iso2]);
        return Json::ok($response, ['id' => $id], 201);
    }

    public function updateCountry(Request $request, Response $response, array $args): Response
    {
        if (!$this->globalCodebookGuard($request, $response, $err)) return $err;
        $id = (int) ($args['id'] ?? 0);
        $b = (array) ($request->getParsedBody() ?? []);
        $allowed = ['iso3', 'name_cs', 'name_en', 'is_eu'];
        $sets = []; $params = [];
        foreach ($allowed as $f) {
            if (array_key_exists($f, $b)) {
                $sets[] = "$f = ?";
                $params[] = $f === 'is_eu' ? (int) (bool) $b[$f] : $b[$f];
            }
        }
        if (empty($sets)) return Json::ok($response, ['ok' => true]);
        $params[] = $id;
        $this->db->pdo()->prepare('UPDATE countries SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
        $this->log($request, 'country.updated', $id, ['fields' => array_keys($b)]);
        return Json::ok($response, ['ok' => true]);
    }

    public function deleteCountry(Request $request, Response $response, array $args): Response
    {
        if (!$this->globalCodebookGuard($request, $response, $err)) return $err;
        $id = (int) ($args['id'] ?? 0);
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM clients WHERE country_id = ?');
        $stmt->execute([$id]);
        $clients = (int) $stmt->fetchColumn();
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM supplier WHERE country_id = ?');
        $stmt->execute([$id]);
        $supplier = (int) $stmt->fetchColumn();
        if ($clients > 0 || $supplier > 0) {
            return Json::error($response, 'has_dependencies',
                "Zemi nelze smazat — používá ji $clients klientů + supplier=$supplier.", 409);
        }
        $this->db->pdo()->prepare('DELETE FROM countries WHERE id = ?')->execute([$id]);
        $this->log($request, 'country.deleted', $id, []);
        return Json::ok($response, ['deleted' => true]);
    }

    // ============================================================================
    // CURRENCIES — create/delete (update existující)
    // ============================================================================

    public function createCurrency(Request $request, Response $response): Response
    {
        if (!$this->guard($request, $response, $err)) return $err;
        $sid = (int) $request->getAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0);
        $b = (array) ($request->getParsedBody() ?? []);
        $code = strtoupper(trim((string) ($b['code'] ?? '')));
        if (!preg_match('/^[A-Z]{3}$/', $code)) {
            return Json::error($response, 'validation_failed', 'code musí být 3 znaky.', 400);
        }
        $label = trim((string) ($b['label'] ?? "$code — výchozí"));
        if ($label === '') $label = $code;
        if (($fieldErrors = self::currencyFieldErrors(['label' => $label] + $b)) !== []) {
            return Json::error($response, 'validation_failed', (string) reset($fieldErrors)[0], 422, ['fields' => $fieldErrors]);
        }
        if (($claimed = $this->rejectForeignBankAccount($request, $response, $sid, $b)) !== null) {
            return $claimed;
        }

        $pdo = $this->db->pdo();
        // Existuje code v rámci tohoto supplier?
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM currencies WHERE supplier_id = ? AND code = ?');
        $stmt->execute([$sid, $code]);
        $existsForCode = (int) $stmt->fetchColumn();
        $isDefault = array_key_exists('is_default', $b) ? ((int) (bool) $b['is_default']) : ($existsForCode === 0 ? 1 : 0);

        if ($isDefault === 1 && $existsForCode > 0) {
            $pdo->prepare('UPDATE currencies SET is_default = 0 WHERE supplier_id = ? AND code = ?')->execute([$sid, $code]);
        }

        $pdo->prepare(
            'INSERT INTO currencies
                (supplier_id, code, label, symbol, name_cs, name_en, decimals, is_active, is_default,
                 account_number, bank_code, bank_name, iban, bic)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $sid,
            $code,
            $label,
            (string) ($b['symbol'] ?? $code),
            (string) ($b['name_cs'] ?? $code),
            (string) ($b['name_en'] ?? $code),
            (int) ($b['decimals'] ?? 2),
            array_key_exists('is_active', $b) ? ((int) (bool) $b['is_active']) : 1,
            $isDefault,
            CurrencyBankAccountFields::normalizedField('account_number', $b['account_number'] ?? null),
            CurrencyBankAccountFields::normalizedField('bank_code', $b['bank_code'] ?? null),
            CurrencyBankAccountFields::normalizedField('bank_name', $b['bank_name'] ?? null),
            CurrencyBankAccountFields::normalizedField('iban', $b['iban'] ?? null),
            CurrencyBankAccountFields::normalizedField('bic', $b['bic'] ?? null),
        ]);
        $newId = (int) $pdo->lastInsertId();
        // Nová měna může rovnou nést vlastní účet (typicky EUR účet vedle CZK) —
        // ať se do registru dostane hned, ne až prvním importem výpisu.
        OwnBankAccountRegistrar::syncFromCurrency($pdo, $sid, $newId, $this->bankOwnership);
        $this->log($request, 'currency.created', $newId, ['supplier_id' => $sid, 'code' => $code, 'label' => $label]);
        return Json::ok($response, ['id' => $newId, 'code' => $code], 201);
    }

    public function deleteCurrency(Request $request, Response $response, array $args): Response
    {
        if (!$this->guard($request, $response, $err)) return $err;
        $sid = (int) $request->getAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0);
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) return Json::error($response, 'validation_failed', 'Neplatné id.', 400);

        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT supplier_id FROM currencies WHERE id = ?');
        $stmt->execute([$id]);
        $ownerSid = (int) $stmt->fetchColumn();
        if ($ownerSid === 0) return Json::error($response, 'not_found', 'Měna nenalezena.', 404);
        if ($ownerSid !== $sid) return Json::error($response, 'wrong_supplier', 'Tato měna patří jinému supplier.', 403);

        // Použití se zjišťuje předem pro všechny RESTRICT reference: chyba FK z DELETE
        // by se zapsala do logu jako ERROR, i když ji níž převedeme na 409.
        $usage = $this->currencyUsage($id);
        $messages = [
            'documents' => static fn (int $n): string => "Měnu nelze smazat — je použita na $n dokladech.",
            'clients' => static fn (int $n): string => "Měnu nelze smazat — je výchozí měnou u $n klientů.",
            'supplier' => static fn (int $n): string => 'Měnu nelze smazat — je výchozí měnou firmy.',
            'bank_connections' => static fn (int $n): string => 'Měnu nelze smazat — je na ni napojené bankovní spojení.',
        ];
        foreach ($messages as $group => $message) {
            if (($usage[$group] ?? 0) > 0) {
                return Json::error($response, 'has_dependencies', $message($usage[$group]), 409, ['usage' => $usage]);
            }
        }
        $ownsTransaction = !$pdo->inTransaction();
        try {
            if ($ownsTransaction) {
                $pdo->beginTransaction();
            }
            foreach (self::CURRENCY_DELETE_CACHES as $table => $column) {
                $pdo->prepare("DELETE FROM $table WHERE $column = ?")->execute([$id]);
            }
            $pdo->prepare('DELETE FROM currencies WHERE id = ?')->execute([$id]);
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\PDOException $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Pojistka pro referenci, která vznikla mezi kontrolou a smazáním.
            if ($e->getCode() === '23000') {
                return Json::error($response, 'has_dependencies', 'Měnu nelze smazat — je použita v jiných záznamech.', 409);
            }
            throw $e;
        }
        $this->log($request, 'currency.deleted', $id, []);
        return Json::ok($response, ['deleted' => true]);
    }

    /**
     * Počet záznamů, které měnu drží přes FK RESTRICT, po skupinách CURRENCY_DELETE_BLOCKERS.
     * Doklad s měnou i platební měnou se počítá jednou.
     *
     * @return array<string, int>
     */
    private function currencyUsage(int $currencyId): array
    {
        $parts = [];
        $params = [];
        foreach (self::CURRENCY_DELETE_BLOCKERS as $group => $tables) {
            $counts = [];
            foreach ($tables as $table => $columns) {
                $counts[] = "(SELECT COUNT(*) FROM $table WHERE "
                    . implode(' OR ', array_map(static fn (string $c): string => "$c = ?", $columns)) . ')';
                array_push($params, ...array_fill(0, count($columns), $currencyId));
            }
            $parts[] = '(' . implode(' + ', $counts) . ") AS $group";
        }
        $stmt = $this->db->pdo()->prepare('SELECT ' . implode(', ', $parts));
        $stmt->execute($params);
        return array_map('intval', (array) $stmt->fetch(\PDO::FETCH_ASSOC));
    }

    // ============================================================================
    // UNITS (číselník měrných jednotek — globální, ne per-supplier)
    // ============================================================================

    public function listUnits(Request $request, Response $response): Response
    {
        $rows = $this->db->pdo()->query(
            'SELECT u.id, u.code, u.label_cs, u.label_en, u.is_default, u.display_order, u.quantity_decimals,
                    (SELECT COUNT(*) FROM invoice_items i WHERE i.unit = u.code) AS items_count
               FROM units u ORDER BY u.display_order, u.code'
        )->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id']            = (int) $r['id'];
            $r['is_default']    = (bool) $r['is_default'];
            $r['display_order'] = (int) $r['display_order'];
            $r['items_count']   = (int) $r['items_count'];
            $r['quantity_decimals'] = $r['quantity_decimals'] !== null ? (int) $r['quantity_decimals'] : null;
        }
        return Json::ok($response, $rows);
    }

    public function createUnit(Request $request, Response $response): Response
    {
        if (!$this->globalCodebookGuard($request, $response, $err)) return $err;
        $b = (array) ($request->getParsedBody() ?? []);
        $code = trim((string) ($b['code'] ?? ''));
        if ($code === '' || mb_strlen($code) > 20) {
            return Json::error($response, 'validation_failed', 'code je povinný (max 20 znaků).', 400);
        }
        $decimals = UnitPrecision::parseSetting($b['quantity_decimals'] ?? null);
        if (!$decimals['ok']) {
            return Json::error($response, 'validation_failed', self::UNIT_DECIMALS_ERROR, 400);
        }
        try {
            $this->db->pdo()->prepare(
                'INSERT INTO units (code, label_cs, label_en, is_default, display_order, quantity_decimals)
                 VALUES (?,?,?,?,?,?)'
            )->execute([
                $code,
                (string) ($b['label_cs'] ?? $code),
                (string) ($b['label_en'] ?? $code),
                !empty($b['is_default']) ? 1 : 0,
                (int) ($b['display_order'] ?? 0),
                $decimals['value'],
            ]);
        } catch (\PDOException $e) {
            return Json::error($response, 'duplicate', 'Jednotka s tímto kódem už existuje.', 409);
        }
        $id = (int) $this->db->pdo()->lastInsertId();
        if (!empty($b['is_default'])) $this->makeOnlyDefaultUnit($id);
        $this->log($request, 'unit.created', $id, ['code' => $code]);
        return Json::ok($response, ['id' => $id], 201);
    }

    public function updateUnit(Request $request, Response $response, array $args): Response
    {
        if (!$this->globalCodebookGuard($request, $response, $err)) return $err;
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) return Json::error($response, 'validation_failed', 'Neplatné id.', 400);
        $b = (array) ($request->getParsedBody() ?? []);
        $allowed = ['code', 'label_cs', 'label_en', 'is_default', 'display_order'];
        $sets = []; $params = [];
        // Desetinná místa množství (2036): null / "" = bez omezení, jinak 0 až 3.
        if (array_key_exists('quantity_decimals', $b)) {
            $decimals = UnitPrecision::parseSetting($b['quantity_decimals']);
            if (!$decimals['ok']) {
                return Json::error($response, 'validation_failed', self::UNIT_DECIMALS_ERROR, 400);
            }
            $sets[] = 'quantity_decimals = ?';
            $params[] = $decimals['value'];
        }
        foreach ($allowed as $f) {
            if (array_key_exists($f, $b)) {
                $sets[] = "$f = ?";
                $params[] = $f === 'is_default'
                    ? ((int) (bool) $b[$f])
                    : ($f === 'display_order' ? (int) $b[$f] : $b[$f]);
            }
        }
        if (empty($sets)) return Json::ok($response, ['ok' => true]);
        $params[] = $id;
        try {
            $this->db->pdo()->prepare('UPDATE units SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
        } catch (\PDOException $e) {
            return Json::error($response, 'duplicate', 'Jednotka s tímto kódem už existuje.', 409);
        }
        if (!empty($b['is_default'])) $this->makeOnlyDefaultUnit($id);
        $this->log($request, 'unit.updated', $id, ['fields' => array_keys($b)]);
        return Json::ok($response, ['ok' => true]);
    }

    public function deleteUnit(Request $request, Response $response, array $args): Response
    {
        if (!$this->globalCodebookGuard($request, $response, $err)) return $err;
        $id = (int) ($args['id'] ?? 0);
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT code FROM units WHERE id = ?');
        $stmt->execute([$id]);
        $code = (string) $stmt->fetchColumn();
        if ($code === '') return Json::error($response, 'not_found', 'Jednotka nenalezena.', 404);

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM invoice_items WHERE unit = ?');
        $stmt->execute([$code]);
        $count = (int) $stmt->fetchColumn();
        if ($count > 0) {
            return Json::error($response, 'has_dependencies',
                "Jednotku nelze smazat — používá ji $count položek faktur.", 409);
        }
        $pdo->prepare('DELETE FROM units WHERE id = ?')->execute([$id]);
        $this->log($request, 'unit.deleted', $id, ['code' => $code]);
        return Json::ok($response, ['deleted' => true]);
    }

    private function makeOnlyDefaultUnit(int $id): void
    {
        $this->db->pdo()->prepare('UPDATE units SET is_default = 0 WHERE id <> ?')->execute([$id]);
    }

    private function globalCodebookGuard(Request $request, Response $response, ?Response &$err): bool
    {
        if (!RequestAuthorization::isSuperadmin($request)) {
            $err = Json::error($response, 'forbidden', 'Pouze správce instalace.', 403);
            return false;
        }
        $err = null;
        return true;
    }

    private function guard(Request $request, Response $response, ?Response &$err): bool
    {
        if (!RequestAuthorization::allows($request, 'settings.company.write', AccessLevel::WRITE)) {
            $err = Json::error($response, 'forbidden', 'Pouze admin.', 403);
            return false;
        }
        $err = null;
        return true;
    }

    private function log(Request $request, string $action, ?int $entityId, array $payload): void
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log($action, (int) ($user['id'] ?? 0), 'supplier', $entityId, $payload, $ip, $request->getHeaderLine('User-Agent'));
    }

    private static function fiscalYearConflictMessage(int $month): string
    {
        return $month === 1
            ? 'Firma už má použitá účetní období jiného tvaru. Návrat na kalendářní rok se řeší přechodným obdobím do 31. prosince, které založíte na stránce Účetní období.'
            : 'Firma už má použitá účetní období jiného tvaru. Přechod na hospodářský rok u firmy s použitými obdobími zatím MyÚčto vést neumí, napište prosím podpoře.';
    }
}
