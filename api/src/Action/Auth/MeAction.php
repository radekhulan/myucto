<?php

declare(strict_types=1);

namespace MyInvoice\Action\Auth;

use MyInvoice\Http\Json;
use MyInvoice\Repository\AccountingFrameworkRepository;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Accounting\LegalFormProfileRecommendation;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Cache\EntityCache;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\LicenseMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Repository\PasskeyCredentialRepository;
use MyInvoice\Security\PermissionCatalog;
use MyInvoice\Security\PermissionResolver;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Security\InstanceAdminRoutePolicy;
use MyInvoice\Service\Auth\MfaOfferService;
use MyInvoice\Service\Invoice\DefaultInvoiceNote;
use MyInvoice\Service\Invoice\InvoiceRounding;
use MyInvoice\Service\Export\ScheduledPohodaExportFeature;
use MyInvoice\Service\Invoice\InvoicePublicLinkFeature;
use MyInvoice\Service\Auth\MfaPolicyService;
use MyInvoice\Service\Auth\SessionAuthContext;
use MyInvoice\Service\Auth\SessionLockPolicy;
use MyInvoice\Service\Tenant\TenantDomainContext;
use MyInvoice\Service\License\LicenseService;
use MyInvoice\Service\Submission\SubmissionEnvironmentPolicy;
use Psr\Clock\ClockInterface;
use MyInvoice\Service\Payroll\PayrollInstanceAvailability;
use MyInvoice\Service\Stock\StockInstanceAvailability;
use MyInvoice\Service\Tenant\CrossSupplierCopyPolicy;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class MeAction
{
    private readonly EntityCache $cache;

    public function __construct(
        private readonly Connection $db,
        private readonly Config $config,
        private readonly \MyInvoice\Repository\UserSupplierRepository $userSuppliers,
        private readonly PermissionResolver $permissions,
        private readonly LicenseService $license,
        private readonly PasskeyCredentialRepository $credentials,
        private readonly MfaPolicyService $mfaPolicy,
        private readonly MfaOfferService $mfaOffers,
        private readonly SessionLockPolicy $lockPolicy,
        private readonly ClockInterface $clock,
        private readonly \MyInvoice\Service\Tenant\SupplierAccessResolver $supplierAccess,
        ?EntityCache $cache = null,
        private readonly ?\MyInvoice\Service\Import\ClientAiExtractionPolicy $clientAi = null,
        private readonly ?\MyInvoice\Service\Auth\MfaRecoveryInsight $recoveryInsight = null,
        private readonly ?\MyInvoice\Service\Auth\MyeetRenewal $myeetRenewal = null,
    ) {
        // Volitelná a na konci, ať se nerozbijí volající, kteří akci staví
        // pozičně (unit testy). Produkci ji předává explicitní bind v Bootstrapu —
        // PHP-DI volitelný class-param sám nevyplní.
        $this->cache = $cache ?? EntityCache::disabled();
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $session = (array) $request->getAttribute(AuthMiddleware::ATTR_SESSION, []);
        $currentSupplierId = (int) $request->getAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0);

        // Epic F0/F6: membership filtr (zrcadlí SettingsAction::listSuppliers) —
        // uživatel s membership řádky vidí jen přiřazené firmy; role 'client'
        // VŽDY jen membership (0 řádků → prázdný seznam, fail-closed). Bez filtru
        // by klient viděl názvy/IČO cizích firem instance.
        $isSuperadmin = (bool) ($user['is_superadmin'] ?? false);
        $isInstanceAdmin = InstanceAdminRoutePolicy::isTechnicalUser($user);
        $allowed = $isSuperadmin || $isInstanceAdmin
            ? []
            : $this->userSuppliers->allowedSupplierIds((int) ($user['id'] ?? 0));
        if ($isInstanceAdmin || (!$isSuperadmin && $allowed === [])) {
            $suppliers = [];
            if ($isInstanceAdmin) $currentSupplierId = 0;
        } else {
            $ossSelect = $this->db->hasColumn('supplier', 'oss_enabled')
                ? 'oss_enabled'
                : '0 AS oss_enabled';
            // Zjednodušený doklad (migrace 2037): instalace pozadu s migrací sloupec nemá.
            $simplifiedSelect = $this->db->hasColumn('supplier', 'simplified_hide_customer_default')
                ? 'simplified_hide_customer_default'
                : '0 AS simplified_hide_customer_default';
            // Zjednodušený doklad bez převodu (migrace 2538), bez migrace vypnuto.
            $simplifiedSelect .= ', ' . ($this->db->hasColumn('supplier', 'simplified_no_bank_transfer')
                ? 'simplified_no_bank_transfer' : '0 AS simplified_no_bank_transfer');
            // Nulová faktura (migrace 2541), výchozí vypnuto i bez migrace.
            $simplifiedSelect .= ', ' . ($this->db->hasColumn('supplier', 'allow_zero_invoices')
                ? 'allow_zero_invoices' : '0 AS allow_zero_invoices');
            // Rozpis slevy z ceníku na PDF (migrace 2035), stejná pojistka pro instalaci pozadu s migrací.
            $lineDiscountSelect = $this->db->hasColumn('supplier', 'invoice_pdf_show_line_discount')
                ? 'invoice_pdf_show_line_discount'
                : '0 AS invoice_pdf_show_line_discount';
            $workReportSelect = $this->db->hasColumn('supplier', 'work_report_display_options')
                ? 'work_report_display_options' : 'NULL AS work_report_display_options';
            $hourlyRateSelect = $this->db->hasColumn('supplier', 'default_hourly_rate')
                ? 'default_hourly_rate' : '0 AS default_hourly_rate';
            // Výkazy práce na úvodní stránce (migrace 2312), výchozí zapnuto i bez migrace.
            $dashboardWorkReportsSelect = $this->db->hasColumn('supplier', 'dashboard_work_reports')
                ? 'dashboard_work_reports' : '1 AS dashboard_work_reports';
            // Interní štítky (migrace 2349), výchozí vypnuto i bez migrace.
            $tagsSelect = $this->db->hasColumn('supplier', 'tags_enabled')
                ? 'tags_enabled' : '0 AS tags_enabled';
            // Interní poznámka vydané faktury (migrace 2479, #389), výchozí vypnuto i bez migrace.
            $tagsSelect .= ', ' . ($this->db->hasColumn('supplier', 'invoice_internal_note_enabled')
                ? 'invoice_internal_note_enabled' : '0 AS invoice_internal_note_enabled');
            // Našeptávač popisů položek v editoru faktury (migrace 2480), výchozí vypnuto i bez migrace.
            $descriptionSuggestSelect = $this->db->hasColumn('supplier', 'invoice_item_description_suggest')
                ? 'invoice_item_description_suggest' : '0 AS invoice_item_description_suggest';
            $stockFifoSelect = $this->db->hasColumn('supplier', 'stock_fifo_from')
                ? 'stock_fifo_from' : 'NULL AS stock_fifo_from';
            $stockFifoAccountingSelect = $this->db->hasColumn('supplier', 'stock_fifo_accounting_from')
                ? 'stock_fifo_accounting_from' : 'NULL AS stock_fifo_accounting_from';
            $gatewaySelect = $this->db->hasColumn('supplier', 'payment_gateway_name')
                ? 'payment_gateway_name' : 'NULL AS payment_gateway_name';
            $where  = '';
            $params = [];
            if ($allowed !== []) {
                $where  = ' WHERE id IN (' . implode(',', array_fill(0, count($allowed), '?')) . ')';
                $params = $allowed;
            }
            // /api/auth/me volá frontend při každém načtení stránky, takže tenhle
            // seznam je na horké cestě. Skupina `supplier` — změna nastavení firmy
            // (plátcovství DPH, režim účetnictví, sklad) ji přetočí na úrovni PDO.
            // Rozsah přiřazených firem je součástí KLÍČE, takže změna membershipu
            // vede na jiný klíč a starou odpověď nemůže vrátit.
            $cacheKey = 'me:suppliers:' . ($allowed === [] ? 'all' : implode(',', $allowed))
                . ':' . ($ossSelect === 'oss_enabled' ? '1' : '0') . ':client-ai'
                . ':simplified:' . $simplifiedSelect
                . ':legal-form:work-report-display:' . $workReportSelect
                . ':hourly-rate:' . $hourlyRateSelect
                . ':dashboard-work-reports:' . $dashboardWorkReportsSelect
                . ':tags:' . $tagsSelect
                . ':description-suggest:' . $descriptionSuggestSelect
                . ':stock-fifo:' . $stockFifoSelect
                . ':stock-fifo-accounting:' . $stockFifoAccountingSelect
                . ':gateway:' . $gatewaySelect
                . ':' . ($lineDiscountSelect === 'invoice_pdf_show_line_discount' ? '1' : '0');
            $suppliers = (array) $this->cache->remember(
                EntityCache::GROUP_SUPPLIER,
                $cacheKey,
                function () use ($where, $params, $ossSelect, $simplifiedSelect, $lineDiscountSelect, $workReportSelect, $hourlyRateSelect, $dashboardWorkReportsSelect, $tagsSelect, $descriptionSuggestSelect, $stockFifoSelect, $stockFifoAccountingSelect, $gatewaySelect): array {
                    $stmt = $this->db->pdo()->prepare(
                        // dic + adresa: dashboard pod názvem firmy vypisuje identifikaci
                        // (IČ · DIČ · adresa) na jeden řádek — bez nich by musel dělat
                        // druhý dotaz jen kvůli hlavičce stránky.
                        'SELECT id, company_name, ic, dic, street, city, zip, legal_form,
                                is_vat_payer, is_identified, taxpayer_type,
                                default_payment_due_days, default_payment_due_unit, default_prices_include_vat, default_rounding_mode, ' . $gatewaySelect . ',
                                allow_refund_invoices, auto_send_reminders, payment_thanks_enabled, payment_thanks_default_checked,
                                ' . $lineDiscountSelect . ', ' . $workReportSelect . ', ' . $hourlyRateSelect . ', ' . $dashboardWorkReportsSelect . ', ' . $tagsSelect . ', ' . $descriptionSuggestSelect . ',
                                ' . $simplifiedSelect . ',
                                accounting_mode, accounting_enabled, payroll_enabled, stock_enabled, ' . $stockFifoSelect . ', ' . $stockFifoAccountingSelect . ',
                                dimensions_enabled, fiscal_year_start_month, ' . $ossSelect . ',
                                ai_provider, ai_data_region, ai_eu_residency_required, client_ai_extraction_enabled, '
                        // Výchozí poznámka pod položkami (#79) — editor faktury ji
                        // předvyplní, a ten běží i pod rolí bez `settings.company.write`,
                        // takže na GET /settings/supplier nedosáhne.
                        . implode(', ', DefaultInvoiceNote::supplierColumns()) . '
                           FROM supplier' . $where . ' ORDER BY id'
                    );
                    $stmt->execute($params);

                    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
                },
            );
        }
        $domainContext = $request->getAttribute(TenantDomainMiddleware::ATTR_CONTEXT);
        if ($domainContext instanceof TenantDomainContext && $domainContext->locksSupplier()) {
            $suppliers = array_values(array_filter(
                $suppliers,
                static fn (array $supplier): bool => (int) ($supplier['id'] ?? 0) === $domainContext->supplierId,
            ));
        }

        $candidateIds = array_map('intval', array_column($suppliers, 'id'));
        $bound = RequestAuthorization::boundSupplierId($request);
        if ($bound !== null) {
            $candidateIds = in_array($bound, $candidateIds, true) ? [$bound] : [];
        }
        $blockedIds = $this->supplierAccess->expiredMyeetSupplierIds($request, $candidateIds);
        $visibleIds = array_values(array_diff($candidateIds, $blockedIds));
        // Firmy v ochranné lhůtě MyEET jen pro čtení: čtení a export běží, zápis vrací 402
        // `myeet_license_readonly`. Plátce tu má cestu k úhradě stejně jako u zablokované firmy.
        $readonlyIds = array_values(array_diff(
            $this->supplierAccess->renewableMyeetSupplierIds($request, $candidateIds), $blockedIds,
        ));
        $renewalCompanies = [];
        if ($blockedIds !== [] || $readonlyIds !== []) {
            $orders = $this->myeetRenewal?->orders($request, [...$blockedIds, ...$readonlyIds]) ?? [];
            foreach ($suppliers as $supplier) {
                $id = (int) $supplier['id'];
                if (isset($orders[$id])) {
                    $renewalCompanies[] = [
                        'id' => $id,
                        'name' => (string) $supplier['company_name'],
                        'ic' => (string) $supplier['ic'],
                        'expired' => in_array($id, $blockedIds, true),
                    ];
                }
            }
        }
        $visibleSet = array_fill_keys($visibleIds, true);
        $suppliers = array_values(array_filter($suppliers, static fn (array $s): bool => isset($visibleSet[(int) $s['id']])));
        if (!isset($visibleSet[$currentSupplierId])) $currentSupplierId = $visibleIds[0] ?? 0;
        $roleRequest = $request->withHeader(SupplierScopeMiddleware::HEADER_NAME, (string) $currentSupplierId)
            ->withQueryParams([])->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $currentSupplierId);

        $payrollAvailable = PayrollInstanceAvailability::allows($this->config);
        $stockAvailable = StockInstanceAvailability::allows($this->config);
        $frameworks = new AccountingFrameworkService($this->db, new AccountingFrameworkRepository($this->db));
        $effectiveFrameworks = $frameworks->forDateForSuppliers(array_map(static fn (array $supplier): int => (int) $supplier['id'], $suppliers), date('Y-m-d'));
        foreach ($suppliers as &$s) {
            $s['id']                       = (int) $s['id'];
            $s['accounting_framework']     = $effectiveFrameworks[$s['id']];
            // Profil podle právní formy řídí, zda menu a router nabídnou agendy NNO a SVJ.
            $s['entity_profile']           = LegalFormProfileRecommendation::forLegalForm(
                isset($s['legal_form']) ? (string) $s['legal_form'] : null,
                isset($s['accounting_mode']) ? (string) $s['accounting_mode'] : null,
            )['entity_profile'];
            unset($s['legal_form']);
            $s['is_vat_payer']             = (bool) $s['is_vat_payer'];
            // Identifikace firmy pro hlavičku dashboardu. `??` drží kompatibilitu
            // se záznamy, které mohou ještě viset v entity cache z doby před
            // rozšířením SELECTu výš — chybějící sloupec nesmí shodit odpověď.
            $s['dic']                      = isset($s['dic']) && $s['dic'] !== null ? (string) $s['dic'] : null;
            $s['street']                   = (string) ($s['street'] ?? '');
            $s['city']                     = (string) ($s['city'] ?? '');
            $s['zip']                      = (string) ($s['zip'] ?? '');
            // Režim účetnictví (Epic F1) — 'double_entry' zpřístupní účetní UI (deník,
            // osnova, období). Nav sekce se řídí touto hodnotou přes supplier store.
            $s['accounting_mode']          = (string) ($s['accounting_mode'] ?? 'tax_evidence');
            // Začátek účetního roku (migrace 2003): 1 = kalendářní rok; předvyplní nové období.
            $s['fiscal_year_start_month']  = (int) ($s['fiscal_year_start_month'] ?? 1);
            // „Vést účetnictví" (migrace 1179) — vypnuté schová účetní sekce z menu stejně,
            // jako by nebyla licence. Default TRUE i pro řádky bez sloupce (starší schéma),
            // aby vypnutí bylo vždy vědomé rozhodnutí, ne důsledek chybějící migrace.
            $s['accounting_enabled']       = (bool) ($s['accounting_enabled'] ?? true);
            // „Vést mzdy" (migrace 1187, opt-in od 1290) — narozdíl od účetnictví výš je
            // to samostatná agenda, kterou většina firem nevede, takže se zapíná vědomě.
            $s['payroll_enabled']          = $payrollAvailable && (bool) ($s['payroll_enabled'] ?? false);
            // Sklad (Epic SKLAD, migrace 1023) — opt-in modul; nav sekce Sklad se řídí
            // touto hodnotou (stejný vzor jako accounting_mode výše).
            $s['stock_enabled']            = $stockAvailable && (bool) ($s['stock_enabled'] ?? false);
            $s['stock_fifo_from']          = $s['stock_enabled'] ? ($s['stock_fifo_from'] ?? null) : null;
            $s['stock_fifo_accounting_from'] = $s['stock_enabled'] ? ($s['stock_fifo_accounting_from'] ?? null) : null;
            // Firma → Dimenze (migrace 1860) — opt-in; vypnuté schová sekci i výběr dimenzí na dokladech.
            $s['dimensions_enabled']       = (bool) ($s['dimensions_enabled'] ?? false);
            $s['oss_enabled']              = (bool) ($s['oss_enabled'] ?? false);
            // Identifikovaná osoba (§ 6g–6l, issue #94) — neplátce s přeshraničními
            // povinnostmi; editor podle ní nabídne RC u zahraničních faktur.
            $s['is_identified']            = (bool) ($s['is_identified'] ?? false);
            // 'fo' = OSVČ (fyzická osoba), 'po' = s.r.o. (právnická osoba), null = nenastaveno.
            $s['taxpayer_type']            = $s['taxpayer_type'] !== null ? (string) $s['taxpayer_type'] : null;
            $s['default_hourly_rate']      = (float) ($s['default_hourly_rate'] ?? 0);
            $s['default_payment_due_days'] = (int) $s['default_payment_due_days'];
            $s['default_payment_due_unit'] = (string) ($s['default_payment_due_unit'] ?? 'days');
            // Výchozí režim cen u nových faktur (0 = bez DPH, 1 = ceny s DPH) — předvyplní editor.
            $s['default_prices_include_vat'] = (bool) ($s['default_prices_include_vat'] ?? false);
            // Výchozí zaokrouhlení nových faktur (migrace 2031), předvyplní editor.
            $s['default_rounding_mode'] = InvoiceRounding::orDefault($s['default_rounding_mode'] ?? null);
            // Vyúčtování s výsledkem k vyplacení (migrace 1937) — editor povolí zápornou fakturu.
            $s['allow_refund_invoices']    = (bool) ($s['allow_refund_invoices'] ?? false);
            // Nulová faktura (migrace 2541), editor ji podle volby pustí.
            $s['allow_zero_invoices']      = (bool) ($s['allow_zero_invoices'] ?? false);
            // Zjednodušený doklad (migrace 2037), editor podle ní předvyplní „netisknout
            // odběratele" při zaškrtnutí zjednodušeného dokladu.
            $s['simplified_hide_customer_default'] = (bool) ($s['simplified_hide_customer_default'] ?? false);
            $s['simplified_no_bank_transfer'] = (bool) ($s['simplified_no_bank_transfer'] ?? false);
            // Rozpis slevy z ceníku na PDF (migrace 2035), editor podle ní ukáže u řádku pole „Sleva %".
            $s['work_report_display_options'] = \MyInvoice\Service\WorkReport\WorkReportDisplayOptions::resolve($s['work_report_display_options'] ?? null);
            // Výkazy práce na úvodní stránce (migrace 2312), výchozí zapnuto.
            $s['dashboard_work_reports'] = (bool) ($s['dashboard_work_reports'] ?? true);
            // Interní štítky (migrace 2349): vypnuto skryje štítky v editoru, detailu i seznamech.
            $s['tags_enabled'] = (bool) ($s['tags_enabled'] ?? false);
            // Interní poznámka vydané faktury (#389): editor, detail i seznam ji ukážou jen se zapnutou volbou.
            $s['invoice_internal_note_enabled'] = (bool) ($s['invoice_internal_note_enabled'] ?? false);
            // Našeptávač dříve použitých popisů položek v editoru vystavené faktury (migrace 2480).
            $s['invoice_item_description_suggest'] = (bool) ($s['invoice_item_description_suggest'] ?? false);
            $s['invoice_pdf_show_line_discount'] = (bool) ($s['invoice_pdf_show_line_discount'] ?? false);
            // Per-faktura přepínač upomínek v editoru se skryje, když dodavatel auto-upomínky nemá.
            $s['auto_send_reminders']      = (bool) ($s['auto_send_reminders'] ?? true);
            // Děkovný e-mail (issue #57) — UI v mark-paid modalu podle nich zobrazí checkbox.
            $s['payment_thanks_enabled']         = (bool) ($s['payment_thanks_enabled'] ?? false);
            $s['payment_thanks_default_checked'] = (bool) ($s['payment_thanks_default_checked'] ?? false);
            // Výchozí poznámka pod položkami na nových dokladech (#79, migrace 1855).
            // Vypnuto + prázdno = dnešní chování; `??` drží odpověď i pro řádky, které
            // ještě visí v entity cache z doby před rozšířením SELECTu výš.
            $s[DefaultInvoiceNote::ENABLED_COLUMN] = (bool) ($s[DefaultInvoiceNote::ENABLED_COLUMN] ?? false);
            foreach (DefaultInvoiceNote::COLUMNS as $column) {
                $s[$column] = isset($s[$column]) ? (string) $s[$column] : null;
            }
            // F7 — AI provider selection (pro FE badge / Settings sekci; nav gate).
            $s = array_replace($s, $this->clientAi?->supplierState($s['id'], (bool) ($s['client_ai_extraction_enabled'] ?? false)) ?? [
                'client_ai_extraction_enabled' => (bool) ($s['client_ai_extraction_enabled'] ?? false),
                'client_ai_extraction_available' => false,
            ]);
            $s['ai_provider']                    = (string) ($s['ai_provider'] ?? 'anthropic');
            $s['ai_data_region']                 = (string) ($s['ai_data_region'] ?? 'us');
            $s['ai_eu_residency_required']       = (bool) ($s['ai_eu_residency_required'] ?? false);
            // Konec ochranné lhůty MyEET jen pro čtení (unix čas), null = firma není v lhůtě.
            $s['myeet_readonly_until'] = in_array($s['id'], $readonlyIds, true)
                ? (int) ($this->supplierAccess->myeetLicense($request, $s['id'])['readonly_until'] ?? 0)
                : null;
        }

        $totpEnabled  = (bool) ($user['totp_enabled'] ?? false);
        $requireTotp  = (bool) $this->config->get('auth.require_totp', false);
        $mustSetupTotp = $requireTotp && !$totpEnabled;
        $defaultRole = $this->permissions->resolveDefault($request);
        $effectiveRole = $currentSupplierId > 0 ? $this->permissions->resolve($roleRequest) : $defaultRole;
        $roleSummary = $effectiveRole->id > 0 ? [
            'id' => $effectiveRole->id,
            'name' => $effectiveRole->name,
            'type' => $effectiveRole->type,
            'is_active' => $effectiveRole->isActive,
            'system_key' => $effectiveRole->systemKey,
        ] : (array) ($user['role_summary'] ?? []);
        $userId = (int) ($user['id'] ?? 0);
        $passkeyCount = $userId > 0 ? $this->credentials->countActiveForUser($userId) : 0;
        $mfaMethods = [];
        if ($passkeyCount > 0) {
            $mfaMethods[] = 'passkey';
        }
        if ($totpEnabled) {
            $mfaMethods[] = 'totp';
        }
        $assurance = (string) ($session['assurance_level'] ?? 'legacy');
        // ⚠️ Politika, ne jen historie session. `assurance_level` se do session
        // zapíše při vydání a nikdy se nemění, takže po vypnutí
        // `auth.require_mfa` by stará setup session pořád hlásila
        // `must_setup_mfa: true` a frontend by ji držel na `/setup-mfa`.
        // Viz {@see \MyInvoice\Middleware\RequireMfaMiddleware}, kde platí totéž.
        $mustSetupMfa = $assurance === 'setup' && $this->mfaPolicy->isRequired();
        // Protipól `must_setup_mfa`: když se MFA NEvynucuje, uživatel se o něm
        // jinak nedozví — /setup-mfa se mu nikdy nezobrazí. Nabídku dostane, dokud
        // nemá žádný faktor a dokud ji neodmítl (users.mfa_offer_dismissed_at).
        $shouldOfferMfa = $this->mfaOffers->shouldOffer($userId, $mfaMethods !== []);
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $userTimeout = ($user['session_lock_after_minutes'] ?? null) !== null
            ? (int) $user['session_lock_after_minutes']
            : null;
        $effectiveTimeout = $this->lockPolicy->effectiveTimeoutMinutes($userTimeout);
        $idleExpiresAt = null;
        if ($assurance !== 'setup' && $effectiveTimeout > 0) {
            // Autoritou zámku je SessionLockMiddleware; /me jen reportuje. Chybějící
            // nebo pokažený čas aktivity proto nesmí shodit celý profil na 500 —
            // klient si deadline dotáhne z /api/auth/session/status.
            $lastActivity = self::tryParseUtc((string) ($session['last_user_activity_at'] ?? ''));
            $idleExpiresAt = $lastActivity !== null
                ? self::isoUtc($lastActivity->modify(sprintf('+%d minutes', $effectiveTimeout)))
                : null;
        }

        // Sezení z poskytovatele, který nahrazuje celé přihlášení, má pevnou
        // platnost (SessionManager::externalSessionLifetimeSeconds). Frontend podle
        // toho po vypršení přihlášení u poskytovatele tiše obnoví.
        $authMethod = (string) ($session['auth_method'] ?? '');
        $ssoSession = null;
        if ($assurance === 'strong' && SessionAuthContext::isExternalMethod($authMethod)
            && (int) ($session['expires_at'] ?? 0) > 0
        ) {
            $ssoSession = [
                'provider' => substr($authMethod, strlen(SessionAuthContext::EXTERNAL_PREFIX)),
                'expires_at' => self::isoUtc((new \DateTimeImmutable('@' . (int) $session['expires_at']))),
            ];
        }

        // Obnova faktoru po přihlášení záložním kódem a docházející sada kódů.
        // Banner po přihlášení i varování v profilu stojí jen na těchhle polích.
        $recovery = $this->recoveryInsight?->sessionSummary($userId, $session, $mfaMethods !== [], $totpEnabled) ?? [
            'auth_method' => $authMethod !== '' ? $authMethod : null,
            'recovery_codes_remaining' => null,
            'recovery_codes_low' => false,
            'recovery_login' => null,
        ];

        $licenseSummary = $isInstanceAdmin ? null
            : (LicenseMiddleware::state($request) ?? $this->license->current())->toMeSummary();
        if ($effectiveRole->isClientType()) {
            $licenseSummary['subscription_state'] = null;
        }

        return Json::ok($response, [
            'user' => [
                'id'              => $userId,
                'email'           => $user['email'] ?? '',
                'name'            => $user['name'] ?? '',
                'role'            => $roleSummary,
                'is_superadmin'   => $isSuperadmin,
                'is_instance_admin' => $isInstanceAdmin,
                'can_create_supplier' => $defaultRole->canCreateSupplier(),
                'locale'          => $user['locale'] ?? 'cs',
                'totp_enabled'    => $totpEnabled,
                'must_setup_totp' => $mustSetupTotp,
                'mfa_enabled'     => $mfaMethods !== [],
                'mfa_methods'     => $mfaMethods,
                'passkey_count'   => $passkeyCount,
                'must_setup_mfa'  => $mustSetupMfa,
                'should_offer_mfa' => $shouldOfferMfa,
                'auth_method'     => $recovery['auth_method'],
                'recovery_codes_remaining' => $recovery['recovery_codes_remaining'],
                'recovery_codes_low' => $recovery['recovery_codes_low'],
                'recovery_login'  => $recovery['recovery_login'],
            ],
            'csrf_token'          => $session['csrf_token'] ?? '',
            'current_supplier_id' => $currentSupplierId,
            'suppliers'           => $suppliers,
            'payroll_module_available' => $payrollAvailable,
            'stock_module_available' => $stockAvailable,
            'cross_supplier_copy_available' => CrossSupplierCopyPolicy::allows($this->config),
            'myeet_company_blocked' => $blockedIds !== [],
            'myeet_renewal_available' => $renewalCompanies !== [],
            'myeet_renewal_companies' => $renewalCompanies,
            'domain_context'      => !$isInstanceAdmin && $domainContext instanceof TenantDomainContext
                && !in_array($domainContext->supplierId, $blockedIds, true)
                ? $domainContext->toArray()
                : null,
            'permissions'         => $effectiveRole->isSuperadmin() ? [] : $effectiveRole->permissions,
            'permission_catalog_version' => PermissionCatalog::VERSION,
            'require_totp'        => $requireTotp,
            'require_mfa'         => $this->mfaPolicy->isRequired(),
            'allowed_mfa_methods' => $this->mfaPolicy->allowedMethods(),
            'session_state'       => 'active',
            'lock_after_minutes'  => $effectiveTimeout,
            'server_time'         => self::isoUtc($now),
            'idle_expires_at'     => $idleExpiresAt,
            'sso_session'         => $ssoSession,
            // Stav licence (E4) pro FE bannery (trial odpočet, overage, degraded).
            'license'             => $licenseSummary,
            // Výběr testovacího prostředí podání úřadům (ČSSZ, ZP, ISDS). Mimo
            // vývojovou instalaci ho UI skryje a backend test odmítne.
            'submission_test_environment_allowed' => !$isInstanceAdmin && (new SubmissionEnvironmentPolicy($this->config))->testAllowed(),
            // Web faktura (veřejný odkaz) — vypnutá instalace UI tlačítko skryje.
            'invoice_public_links_enabled' => !$isInstanceAdmin && (new InvoicePublicLinkFeature($this->config))->isEnabled(),
            // Tlačítko „Uložit a zaúčtovat“ v editorech faktur (volba instalace, výchozí vypnuto).
            'save_and_post_enabled' => !$isInstanceAdmin
                && filter_var($this->config->get('accounting.save_and_post', false), FILTER_VALIDATE_BOOL),
            // Automatický export do Pohody (volba instalace, výchozí vypnuto) — vypnutá panel skryje.
            'scheduled_pohoda_export_enabled' => !$isInstanceAdmin
                && (new ScheduledPohodaExportFeature($this->config))->isEnabled(),
        ]);
    }

    private static function tryParseUtc(string $time): ?\DateTimeImmutable
    {
        foreach (['!Y-m-d H:i:s.u', '!Y-m-d H:i:s'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat($format, $time, new \DateTimeZone('UTC'));
            if ($parsed !== false) {
                return $parsed;
            }
        }
        return null;
    }

    private static function isoUtc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
