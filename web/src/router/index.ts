import {
  createRouter,
  createWebHistory,
  START_LOCATION,
  type RouteLocationNormalized,
  type RouteLocationRaw,
  type RouteRecordRaw,
} from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { getWindowManager } from '@/workspace/windowRegistry'
import { captureCanonicalDomainLogin, hasPendingCanonicalDomainLogin, hasPendingCanonicalDomainLoginCleanup, pendingCanonicalDomainLoginQuery } from '@/security/domainLogin'
import type { DomainContext } from '@/api/auth'
import { useSupplierStore } from '@/stores/supplier'
import { useSessionSecurityStore } from '@/stores/sessionSecurity'
import { OPERATIONAL_SETTINGS_KEYS, type AccessLevel, type PermissionKey } from '@/security/permissions'
import { ensureNamespaces, i18n, namespacesForRoute } from '@/i18n'
import { hasFrameworkScope, type FrameworkScope } from '@/security/frameworkScope'
import { useToast } from '@/composables/useToast'
import { createWorkspaceRoutes } from './workspaceRoutes'
import { workspaceShellRoutes } from './workspaceShellRoutes'
import { switchSupplierForDeepLink } from './supplierDeepLink'
import { isInstanceAdminRouteName } from '@/security/instanceAdminRoutePolicy'
import { beginSsoRenewal, ssoRenewalDue, ssoRenewalPending } from '@/security/ssoRenewal'
import { isMobileAuthorizeReturn } from '@/security/oidc'
import { isMyeetCheckoutReturn, isPosReturn } from '@/utils/returnPath'
import { getWindowSupplierScope } from '@/workspace/supplierContext'
import { payrollStartPeriodGuard } from './payrollStartPeriodGuard'
import {
  canonicalDomainLoginHandoffPath,
  clientDomainCanonicalHandoffPath,
  clientDomainRedirect,
  isClientDomainAuthenticatedPath,
  isClientDomainRouteName,
  usesClientNavigation,
} from '@/security/clientRoutePolicy'

declare module 'vue-router' {
  interface RouteMeta {
    permission?: PermissionKey
    permissionAny?: readonly PermissionKey[]
    additionalPermissions?: PermissionKey[]
    access?: AccessLevel
    staffOnly?: boolean
    superadminOnly?: boolean
    /** Na ukázkové instanci (demo) se stránka nesmí otevřít vůbec, ani superadminovi. */
    demoHidden?: boolean
    instanceAdminOnly?: boolean
    adminPlusOnly?: boolean
    companyAdminOnly?: boolean
    requiresSupplier?: boolean
    requiresDoubleEntry?: boolean
    requiresTaxEvidence?: boolean
    requiresCashMode?: boolean
    requiresAccountingMode?: boolean
    requiresStock?: boolean
    requiresPayroll?: boolean
    requiresPayrollModule?: boolean
    commercialOnly?: boolean
    requiresNoStock?: boolean
    requiresOss?: boolean
    frameworkScope?: FrameworkScope
    requiresAuth?: boolean
    public?: boolean
    totpSetupOnly?: boolean
    mfaSetupOnly?: boolean
  }
}

const routes: RouteRecordRaw[] = [
  {
    path: '/instance-admin',
    component: () => import('@/components/layout/InstanceAdminLayout.vue'),
    meta: { requiresAuth: true, instanceAdminOnly: true },
    children: [
      { path: '', name: 'instance-admin', component: () => import('@/pages/admin/InstanceAdmin.vue') },
      { path: 'profile', name: 'instance-admin-profile', component: () => import('@/pages/PasswordChange.vue') },
    ],
  },
  {
    path: '/',
    component: () => import('@/components/layout/AppLayout.vue'),
    meta: { requiresAuth: true },
    children: workspaceShellRoutes(createWorkspaceRoutes()),
  },
  { path: '/pos/order', name: 'pos-public-order', component: () => import('@/pages/pos/PosPublicOrder.vue'), meta: { public: true } },
  { path: '/pos', name: 'pos', component: () => import('@/pages/pos/PosCheckout.vue'), meta: { requiresAuth: true, requiresSupplier: true, staffOnly: true, commercialOnly: true } },
  { path: '/login',  name: 'login',  component: () => import('@/pages/Login.vue'),          meta: { public: true } },
  { path: '/oauth/continue', name: 'mcp-oauth-continue', component: () => import('@/pages/McpOAuthContinue.vue'), meta: { requiresAuth: true, canonicalOnly: true } },
  { path: '/myeet/checkout', name: 'myeet-checkout', component: () => import('@/pages/MyeetCheckoutContinue.vue'), meta: { requiresAuth: true, canonicalOnly: true } },
  { path: '/domain-login/callback', name: 'domain-login-callback', component: () => import('@/pages/DomainLoginCallback.vue'), meta: { public: true } },
  { path: '/setup',  name: 'setup',  component: () => import('@/pages/Setup.vue'),          meta: { public: true } },
  { path: '/setup-mfa', name: 'setup-mfa', component: () => import('@/pages/ForcedMfaSetup.vue'), meta: { requiresAuth: true, mfaSetupOnly: true } },
  { path: '/setup-totp', name: 'setup-totp', redirect: { path: '/setup-mfa', query: { method: 'totp' } } },
  { path: '/forgot', name: 'forgot', component: () => import('@/pages/ForgotPassword.vue'), meta: { public: true } },
  { path: '/reset',  name: 'reset',  component: () => import('@/pages/ResetPassword.vue'),  meta: { public: true } },
  { path: '/approval/:token([a-f0-9]{32,128})', name: 'approval',
    component: () => import('@/pages/ApprovalPublic.vue'), meta: { public: true } },
  // Schválení přijatého dokladu manažerem střediska (F6) — odkaz z e-mailu, bez přihlášení.
  { path: '/purchase-approval/:token([a-f0-9]{32,128})', name: 'purchase-approval-public',
    component: () => import('@/pages/PurchaseApprovalPublic.vue'), meta: { public: true } },
  { path: '/work-report/:token([a-f0-9]{32,128})', name: 'work-report-tracking',
    component: () => import('@/pages/WorkReportTrackingPublic.vue'), meta: { public: true } },
  { path: '/payroll-document/:token([a-f0-9]{64})', name: 'payroll-document-access',
    component: () => import('@/pages/PayrollDocumentAccessPublic.vue'), meta: { public: true, requiresPayrollModule: true } },
  // Web faktura — veřejný náhled vystavené faktury (singular /invoice/…, interní UI je /invoices/…)
  { path: '/invoice/:token([a-f0-9]{32,128})', name: 'invoice-public',
    component: () => import('@/pages/InvoicePublic.vue'), meta: { public: true } },
  // Veřejná účtenka zákazníka (QR z mobilní aplikace) — token s omezenou platností, bez přihlášení
  { path: '/r/:token([a-f0-9]{64})', name: 'receipt-public',
    component: () => import('@/pages/public/PublicReceipt.vue'), meta: { public: true } },
  {
    path: '/:pathMatch(.*)*',
    name: 'not-found',
    component: () => import('@/pages/NotFound.vue'),
  },
]

const routePermissions: Record<string, [PermissionKey | readonly PermissionKey[], AccessLevel?]> = {
  pos: [['invoices.create', 'pos.gastro', 'pos.kitchen']],
  'admin-work-report-billing-templates': ['price_list'],
  'admin-price-list': ['price_list'], 'admin-price-list-view': ['price_list'],
  'admin-price-list-new': ['price_list', 'write'], 'admin-price-list-edit': ['price_list', 'write'],
  home: ['dashboard'], 'workspace-new-tab': ['dashboard'], portal: ['profile'], 'portal-document-requests': ['documents.submit'],
  'portal-purchase-invoice-submissions': ['documents.submit', 'write'], 'portal-company-settings': [OPERATIONAL_SETTINGS_KEYS, 'write'],
  clients: ['clients'], 'client-new': ['clients.create', 'write'], 'client-detail': ['clients'], 'client-edit': ['clients', 'write'],
  projects: ['projects'], 'project-new': ['projects.create', 'write'], 'project-detail': ['projects'], 'project-edit': ['projects', 'write'],
  invoices: ['invoices'], 'invoice-new': ['invoices.create', 'write'], 'invoice-detail': ['invoices'], 'invoice-edit': ['invoices', 'write'],
  'sales-quotes': ['sales_quotes'], 'sales-quote-new': ['sales_quotes.write', 'write'], 'sales-quote-detail': ['sales_quotes'],
  // AI import vydané faktury jede na invoices.create (write) — stejný klíč kontroluje BE AiExtractPdfIssuedAction.
  'invoice-ai-import': ['invoices.create', 'write'],
  // Export/Import vydaných (reorg UX 2026-07) — nav pod Prodej, viz AppLayout.vue.
  'invoices-export': ['invoices'], 'invoices-import': ['invoices'],
  'purchase-invoices': ['purchase_invoices'], 'purchase-invoices-payment-orders': ['purchase_invoices.payment_orders'],
  'purchase-invoice-submissions': ['documents.inbox'],
  // Schvalovací schránka (F6): oprávnění lze přidělit i roli readonly, bez zápisu přijatých faktur.
  'purchase-approvals': [['purchase_invoices.approve', 'purchase_invoices']],
  procurement: ['purchase_invoices'], 'procurement-detail': [['purchase_invoices', 'purchase_invoices.approve']],
  'procurement-new': ['purchase_invoices', 'write'], 'procurement-edit': ['purchase_invoices', 'write'],
  'purchase-invoice-new': ['purchase_invoices.create', 'write'], 'purchase-invoice-detail': ['purchase_invoices'], 'purchase-invoice-edit': ['purchase_invoices', 'write'],
  // Export/Import přijatých (reorg UX 2026-07) — nav pod Nákup, viz AppLayout.vue.
  'purchase-invoices-export': ['purchase_invoices'], 'purchase-invoices-import': ['purchase_invoices'],
  // Přechod z Money S3 — stejné právo jako BE MoneyS3MigrationAction (utilities.import, zápis).
  'imports-overview': ['utilities.import', 'write'],
  'imports-myucto': ['utilities.import', 'write'],
  'imports-money-s3': ['utilities.import', 'write'],
  // Kontrola dat po převodu — stejné právo jako BE MigrationDataCheckAction (accounting, čtení).
  'imports-checks': ['accounting'], 'imports-check-detail': ['accounting'],
  'imports-pohoda': ['utilities.import', 'write'],
  'imports-pamica': ['utilities.import', 'write'],
  'imports-premier': ['utilities.import', 'write'],
  'imports-stereo-nx': ['utilities.import', 'write'],
  'imports-abra-flexi': ['utilities.import', 'write'],
  // AI import má samostatné oprávnění (oddělené od skenování schránek).
  // Firemní povolení a připravenost AI pro klienty navíc ověřuje importní stránka i backend.
  'purchase-invoice-ai-import': ['purchase_invoices.extract', 'write'],
  // Záložky agend (přijaté, pokladna, OP/OZ, interní doklady): stačí zápis kterékoli
  // z nich, stránka pak ukáže jen záložky s právem — stejným, jaké chce server.
  'purchase-invoices-renumber': [['purchase_invoices', 'cash.document.write', 'other_items', 'accounting.journal.write'], 'write'],
  'documents-messages': ['documents.messages'],
  'documents-collection': [['documents.requests', 'documents.submit']],
  documents: ['documents'], 'document-detail': ['documents'], 'document-requests': ['documents.requests'],
  'other-items': ['other_items'], 'other-item-new': ['other_items', 'write'], 'other-item-detail': ['other_items'], 'other-item-edit': ['other_items', 'write'],
  'scan-attach': ['documents.upload', 'write'],
  'accounting-accounts': ['accounting'], 'accounting-account-detail': ['accounting'],
  'accounting-journal': ['accounting'], 'accounting-journal-new': ['accounting.journal.write', 'write'], 'accounting-ai-assistant': ['accounting'],
  // Interní doklady: čtení jako deník, koncept jako ruční zápis (zaúčtování hlídá server právem accounting.journal.post).
  'accounting-internal-documents': ['accounting'], 'accounting-internal-document-detail': ['accounting'],
  'accounting-internal-document-new': ['accounting.journal.write', 'write'], 'accounting-internal-document-edit': ['accounting.journal.write', 'write'],
  'accounting-accruals': ['accounting.accruals'], 'accounting-accrual-detail': ['accounting.accruals'],
  'accounting-accrual-new': ['accounting.accruals.write', 'write'], 'accounting-accrual-edit': ['accounting.accruals.write', 'write'],
  'accounting-accruals-takeover': ['accounting.accruals.write', 'write'],
  // Čtení = zobrazení rozpadu mzdy; samotné zaúčtování hlídá server (accounting.journal.post).
  // Bez záznamu v téhle mapě guard route zahodí na homepage (deny-by-default, :327).
  'accounting-payroll': ['accounting'],
  // Doúčtování nezaúčtovaných dokladů: čtení = kolik čeká (stejné právo jako deník),
  // samotné spuštění hlídá server právem `accounting.journal.post` jako hromadné
  // zaúčtování z výběru — jedna operace, jedno právo.
  'accounting-posting-backfill': ['accounting'],
  'accounting-journal-rebook': ['accounting'],
  'accounting-setup-assistant': ['accounting'],
  'payroll-dashboard': ['payroll'],
  'payroll-runs': ['payroll'],
  'payroll-month-guide': ['payroll'],
  'payroll-payments': ['payroll.payments'],
  'payroll-posting-reconciliation': ['payroll.post'],
  'payroll-posting-detail': ['payroll.reports'],
  'payroll-people': ['payroll'],
  // Adresa karty člověka jen přesměruje na seznam; práva musí být stejná, jinak
  // by odkaz končil na homepage dřív, než se přesměrování vůbec provede.
  'payroll-person': ['payroll'],
  'payroll-quick-inputs': ['payroll'],
  'payroll-components': ['payroll'],
  'payroll-benefit-baskets': ['payroll'],
  'payroll-time': ['payroll'],
  'payroll-absences': ['payroll'],
  'payroll-travel': ['payroll'],
  'payroll-deduction-agreements': ['payroll'],
  'payroll-enforcement': ['payroll.enforcement'],
  'payroll-enforcement-cooperation': ['payroll.enforcement.cooperation'],
  'payroll-insolvency': ['payroll.insolvency'],
  'payroll-personnel-file': ['payroll.personnel'],
  'payroll-documents': ['payroll.documents'],
  'payroll-annual-settlement': ['payroll.documents'],
  'payroll-submissions': ['payroll.submissions'],
  'payroll-submissions-tab': ['payroll.submissions'],
  'payroll-settings': ['payroll.settings'],
  // Importy zakládají osoby i mzdové vstupy, ale drží i agendu přechodu
  // (převzaté mzdy, kontrola přepočtu, kontace) s vlastními právy. Branou je
  // proto základní `payroll` a jednotlivé záložky se filtrují podle práv;
  // server si každou cestu hlídá sám v RoutePermissionMap.
  'payroll-imports': ['payroll'],
  'payroll-rulesets': ['payroll.rulesets'],
  'payroll-retention': ['payroll.retention'],
  'payroll-erasure': ['payroll.erasure'],
  'accounting-general-ledger': ['accounting'], 'accounting-trial-balance': ['accounting'], 'accounting-account-statement': ['accounting'],
  'accounting-balance-sheet': ['accounting'], 'accounting-income-statement': ['accounting'], 'accounting-income-statement-by-function': ['accounting'], 'accounting-saldo': ['accounting'],
  'accounting-dimension-profit': ['accounting'], 'company-dimensions': ['accounting'],
  'accounting-joint-allocations': ['accounting'],
  'accounting-nonprofit-tax': ['accounting'], 'accounting-nonprofit-dppo': ['accounting'], 'accounting-nonprofit-funding': ['accounting'], 'accounting-nonprofit-capital': ['accounting'],
  'accounting-nonprofit-membership': ['accounting'], 'accounting-nonprofit-member-detail': ['accounting'],
  'accounting-statement-mapping': ['accounting'],
  'accounting-document-completeness': ['accounting'], 'accounting-unsettled-advances': ['accounting'],
  'accounting-balance-inventory': ['accounting'],
  'accounting-section18-statements': ['accounting'],
  'accounting-periods': ['accounting'], 'accounting-securities-debt': ['accounting'], 'accounting-framework-conversion': ['accounting'],
  'accounting-monthly-check': ['accounting'], 'accounting-parallel-run': ['accounting'], 'accounting-monthly-report': ['accounting'], 'accounting-offsets': ['accounting.offsets'],
  'accounting-tax-base-adjustments': ['accounting'],
  'manual-posting-queue': ['accounting'],
  'accounting-assets': ['assets'], 'accounting-asset-new': ['assets.write', 'write'], 'accounting-asset-detail': ['assets'], 'accounting-asset-edit': ['assets.write', 'write'],
  // Drobný majetek jede na `accounting`, ne na `assets` — musí sedět na RoutePermissionMap
  // na BE, kde /api/accounting/small-assets spadá pod fallback `accounting` (negativní
  // lookahead vylučuje jen `assets`, ne `small-assets`). Jiný klíč tady = menu svítí,
  // ale API vrátí 403.
  'accounting-small-assets': ['accounting'],
  'accounting-period-closing': ['accounting.periods.close'], 'accounting-closing-package': ['reports.export'], 'accounting-statement-notes': ['accounting'], 'accounting-retention': ['accounting'], 'accounting-transition-report': ['tax_evidence'], 'accounting-cash': ['cash'], 'accounting-cash-new': ['cash.document.write', 'write'], 'accounting-cash-edit': ['cash.document.write', 'write'], 'accounting-cash-book': ['cash'],
  'tax-evidence-cash-journal': ['tax_evidence'], 'tax-evidence-receivables-payables': ['tax_evidence'], 'tax-evidence-tax-estimate': ['tax_evidence'], 'tax-evidence-expense-rules': ['accounting'], 'tax-evidence-bank-rules': ['tax_evidence'],
  'stock-items': ['stock'], 'stock-item-new': ['stock.items.write', 'write'], 'stock-item-detail': ['stock'], 'stock-item-edit': ['stock.items.write', 'write'],
  'stock-documents': ['stock'], 'stock-document-new': ['stock.documents.write', 'write'], 'stock-document-detail': ['stock'],
  'stock-opening-import': ['stock.documents.write', 'write'],
  'stock-history-import': ['stock.documents.write', 'write'],
  'stock-sales-orders': ['stock'], 'stock-sales-order-new': ['stock.orders.write', 'write'], 'stock-sales-order-detail': ['stock'],
  'stock-fulfillment': ['stock'],
  'stock-purchase-orders': ['stock'], 'stock-purchase-order-new': ['stock.orders.write', 'write'], 'stock-purchase-order-detail': ['stock'],
  'stock-replenishment': ['stock'],
  'stock-warehouses': ['stock'], 'stock-vendor-offers': ['stock'],
  'stock-assemblies': ['stock'], 'eshop-set-editor': ['eshop'],
  'stock-takes': ['stock'], 'stock-take-detail': ['stock'], 'stock-reports': ['stock'], 'stock-intrastat': ['stock'], 'eshop-jobs': ['eshop'], 'eshop-integrations': ['eshop.integrations'], 'eshop-shoptet': ['eshop'], eshop: ['eshop'],
  'eshop-product-master-new': ['eshop.write', 'write'], 'eshop-product-master-detail': ['eshop'],
  logbook: ['logbook'], 'property-registry': ['property'], 'property-charges': ['property'], 'property-charge-issues': ['property'], 'property-payments': ['property'], 'property-openings': ['property'], 'property-funds': ['property'], 'property-service-settlements': ['property'], 'property-service-lifecycles': ['property'], stats: ['dashboard'], 'group-stats': ['dashboard.portfolio'], 'purchase-stats': ['dashboard'], 'dimension-stats': ['accounting'], 'bank-statements': ['bank'], 'bank-detail': ['bank'], gopay: ['bank'],
  'admin-electronic-signatures': ['settings.signing', 'write'], 'admin-databox': ['settings.signing', 'write'], templates: ['accounting.templates'], tools: ['utilities'], 'crm-dashboard': ['dashboard.portfolio'], 'portfolio-overview': ['dashboard.portfolio'],
  'automation-cockpit': ['accounting'],
  'admin-settings': ['settings.company.write', 'write'], 'admin-branding': ['settings.branding', 'write'], 'admin-integrations': ['settings.company.write', 'write'], 'admin-codebooks': ['settings.company'], 'admin-bank-rule-templates': ['bank.rules'], 'admin-approvals': ['invoices.approval'], 'admin-support': ['profile'],
  'accounting-activation': ['accounting.periods.manage', 'write'],
  'payment-cards': ['settings.bank_accounts'], 'payment-card-new': ['settings.bank_accounts', 'write'], 'payment-card-detail': ['settings.bank_accounts'],
  'eet-settings': ['eet.settings', 'read'],
  'eet-records': ['eet', 'read'], 'eet-record-detail': ['eet', 'read'],
  // Kreditní karty čte RoutePermissionMap jako bankovní data (`bank`).
  'credit-cards': ['bank'], 'credit-card-detail': ['bank'],
  'reports-dph': ['reports'], 'reports-kh': ['reports'], 'reports-dph-book': ['reports'], 'reports-vat-by-dimension': ['reports'], 'reports-s74b': ['reports'], 'reports-related-parties': ['reports'], 'reports-vat-coefficient': ['reports'], 'reports-s46': ['reports'], 'reports-vat-corrections': ['reports'], 'reports-shv': ['reports'], 'reports-oss': ['reports'],
  'reports-oss-threshold': ['reports'],
  'reports-income-tax': ['reports'], 'reports-cnb-rate-audit': ['reports'], 'reports-invoice-series-completeness': ['reports'], 'reports-foreign-income': ['reports'], 'reports-submissions': [['reports', 'reports.submissions']], 'reports-submissions-kh-evidence': ['reports'],'reports-monthly-export': ['reports.export'], 'tax-optimizer': ['reports'], recurring: ['recurring'], 'recurring-new': ['recurring.create', 'write'],
  'recurring-detail': ['recurring'], 'recurring-edit': ['recurring', 'write'], 'profile-api-tokens': ['profile.tokens'], 'profile-mcp-server': ['profile.tokens'], 'mcp-oauth-continue': ['profile'], 'profile-shortcuts': ['profile', 'write'], 'profile-display': ['profile'], 'whats-new': ['profile'],
  'profile-subscription': ['profile'],
}

const superadminRouteNames = new Set([
  'activity-log', 'sent-emails', 'cron-jobs', 'admin-users', 'admin-roles',
  'admin-tax-constants', 'admin-email-templates', 'admin-emails', 'admin-update',
  'admin-isds-gateway', 'admin-access-credentials', 'admin-instance',
  'activation-license', 'activation-terms', 'activation-purchase',
  'admin-diagnostics',
  // Obojí čte administrátorské endpointy (/api/admin/*, /api/license/status),
  // takže sem patří ze stejného důvodu jako aktivace a diagnostika:
  // deny-by-default guard by je jinak tiše přesměroval na homepage.
  'admin-instance-export', 'hosting',
  // Adresář se zálohami je celá instalace, ne jedna firma — čte /api/admin/backups.
  'admin-backups',
])

const adminPlusRouteNames = new Set(['admin-suppliers'])
const companyAdminRouteNames = new Set([] as string[])

// Routy, které projdou deny-by-default guardem (:361) bez permission meta jinak než
// přes routePermissions — musí být zrcadleny se `selfServiceRoute` v beforeEach.
//
// Vynucené nastavení MFA (`meta.mfaSetupOnly`) tady ZÁMĚRNĚ není jménem: výjimku
// nese meta, ne seznam, aby druhá taková routa nezopakovala smyčku
// home → setup-mfa → home (#5). Deny-by-default to neoslabuje — routa je pořád za
// `requiresAuth` a `mfaSetupOnly` je sama gate: koho MFA nečeká, toho guard níž
// pošle z té stránky pryč.
const selfServiceRouteNames = new Set(['profile-password', 'setup-totp', 'isds-gateway-callback', 'portal-mcp', 'myeet-checkout'])
const commercialOnlyRouteNames = new Set([
  'accounting-activation',
  'sales-quotes', 'sales-quote-new', 'sales-quote-detail',
  // GoPay vede podvojné účetnictví i daňová evidence (requiresAccountingMode), licence platí stejně.
  'gopay',
  // Majetek je dostupný i v daňové evidenci (requiresAccountingMode), licence platí stejně.
  'accounting-assets', 'accounting-asset-new', 'accounting-asset-detail', 'accounting-asset-edit',
  // Dimenze: v daňové evidenci z peněžního deníku (requiresAccountingMode), licence platí stejně.
  'accounting-dimension-profit', 'dimension-stats',
  'automation-cockpit',
  'accounting-setup-assistant',
  'portfolio-overview',
  'group-stats',
  'reports-s74b',
  'reports-related-parties',
  'reports-vat-corrections',
  'templates',
  'tools',
])

export function applyAuthorizationMeta(records: RouteRecordRaw[], inheritedRequiresAuth = false): void {
  for (const record of records) {
    const name = typeof record.name === 'string' ? record.name : ''
    const requiresAuth = inheritedRequiresAuth || !!record.meta?.requiresAuth
    if (superadminRouteNames.has(name)) record.meta = { ...record.meta, superadminOnly: true }
    if (adminPlusRouteNames.has(name)) record.meta = { ...record.meta, adminPlusOnly: true }
    if (companyAdminRouteNames.has(name)) record.meta = { ...record.meta, companyAdminOnly: true }
    if (record.meta?.requiresDoubleEntry || record.meta?.requiresStock || record.meta?.frameworkScope === 'svj' || commercialOnlyRouteNames.has(name)) {
      record.meta = { ...record.meta, commercialOnly: true }
    }
    if (name === 'admin-branding' || name === 'purchase-approvals') record.meta = { ...record.meta, staffOnly: true }
    if (name.startsWith('stock-') && !['stock-items', 'stock-item-new', 'stock-item-detail', 'stock-item-edit', 'stock-fulfillment'].includes(name)) {
      record.meta = { ...record.meta, staffOnly: true }
    }
    const rule = routePermissions[name]
    if (rule) {
      const mayRenderWithoutSupplier = rule[0] === 'dashboard' || rule[0] === 'profile' || rule[0] === 'profile.tokens'
      record.meta = { ...record.meta,
        ...(Array.isArray(rule[0]) ? { permissionAny: rule[0] } : { permission: rule[0] as PermissionKey }),
        access: rule[1] ?? 'read', requiresSupplier: !mayRenderWithoutSupplier }
    }
    // Dev-time pojistka proti P1.5b (5b v REAL_data_followup_UX.md): route bez záznamu
    // v routePermissions projde deny-by-default guardem tiše na homepage — bez chyby,
    // bez logu. Upozorni na to hned při startu, ne až po hodině hledání v produkci.
    if (import.meta.env.DEV && name && requiresAuth && !rule
      && !superadminRouteNames.has(name) && !selfServiceRouteNames.has(name)
      && !adminPlusRouteNames.has(name) && !isInstanceAdminRouteName(name)
      && !companyAdminRouteNames.has(name)
      && !record.meta?.mfaSetupOnly
      && !record.meta?.public && !record.redirect) {
      console.warn(`[router] Route "${name}" nemá záznam v routePermissions ani superadminOnly/self-service výjimku — deny-by-default guard ji bude tiše přesměrovávat na homepage/portal.`)
    }
    if (record.children) applyAuthorizationMeta(record.children, requiresAuth)
  }
}
applyAuthorizationMeta(routes)

export const router = createRouter({
  history: createWebHistory(),
  routes,
  // Scroll-to-top při navigaci sidebar linky; respektuj #hash a back/forward
  scrollBehavior(_to, _from, savedPosition) {
    if (getWindowManager()) return false
    if (savedPosition) return savedPosition
    if (_to.hash) return { el: _to.hash, behavior: 'smooth' }
    /*
     * Jednorázové povely v adrese (`?panel=<klíč>` = rozcestník agend → panel na
     * kartě osoby, `?new=…` = globální „+" → zakládací formulář stránky) si po
     * použití uklidí samy sebe `router.replace`em bez toho parametru. Je to
     * plnohodnotná navigace, takže by se tady jinak vrátilo `{ top: 0 }` — a
     * router by SMÁZL scroll, který obsluha povelu právě udělala. Navenek to
     * vypadalo, že proklik nedělá nic: panel se rozbalil, ale stránka zůstala
     * na začátku. Odebrání povelu proto scroll nepřepisuje; ostatní navigace
     * včetně stránkování se chovají dál stejně.
     */
    const oneShotCommands = ['panel', 'new'] as const
    if (_to.path === _from.path && oneShotCommands.some(
      key => _from.query[key] !== undefined && _to.query[key] === undefined,
    )) {
      return false
    }
    return { top: 0, left: 0 }
  },
})

/**
 * Bezpečný fallback při zamítnutí. Vrací `true` (pusť dál), když už cílíme na tu
 * samou route — jinak vznikne NEKONEČNÁ smyčka.
 *
 * Reálně nastalo: ne-superadmin bez řádku v `user_suppliers` je na backendu
 * fail-closed (SupplierAccessResolver → denied), takže `/me` vrátí PRÁZDNÁ práva.
 * Tím propadne i `dashboard` na route `home`, guard přesměruje na `home`, ta se
 * zamítne znovu… a záložka zamrzne bez jediné hlášky. Radši pustit dál a nechat
 * stránku zobrazit prázdný stav / chybu z API než točit prohlížeč donekonečna.
 */
function denyFallback(toName: unknown, auth: ReturnType<typeof useAuthStore>) {
  const target = auth.isInstanceAdmin ? 'instance-admin' : auth.isClientRole ? 'portal' : internalHome(auth)
  return toName === target ? true : { name: target }
}

/**
 * Úvodní stránka interní role bez práva Přehled: první z hlavních seznamů v pořadí
 * menu (Prodej, Nákup, Peníze, Dokumenty), který smí číst. Na `home` by dostala jen
 * hlášku o chybějícím oprávnění. Do seznamu patří jen stránky, které nehlídá nic
 * kromě práva: sklad, režim účetnictví, mzdy nebo licence vracejí na `home`, takže
 * by se to zacyklilo. Na vlastní doméně klienta vede `home` na /portal jako dosud.
 */
const HOME_WITHOUT_DASHBOARD = ['invoices', 'purchase-invoices', 'bank-statements', 'documents']

function internalHome(auth: ReturnType<typeof useAuthStore>): string {
  if (auth.canRead('dashboard') || auth.domainContext?.locked || !useSupplierStore().hasSupplier) return 'home'
  return HOME_WITHOUT_DASHBOARD.find(name => auth.canRead(routePermissions[name][0] as PermissionKey)) ?? 'home'
}

/**
 * Pojistka proti zacyklení `/` ↔ `/login`.
 *
 * Guard i `/login` čtou `auth.isAuthenticated`, takže samy o sobě smyčku neudělají.
 * Vyrobí ji ale nekonzistentní odpověď serveru: když `/api/auth/me` vrací střídavě
 * 200 a 401 (cizí service worker na recyklovaném originu jako `localhost:8080`,
 * cachující proxy), guard nás pošle na `/login`, ten se úspěšně obnoví a pošle nás
 * zpátky — donekonečna. V nainstalované PWA je to nejhorší: okno nemá adresní řádek,
 * takže se z toho nedá vyklikat ani ručně přejít jinam.
 *
 * `sessionStorage` (ne modulová proměnná) proto, že část těch odrazů jde přes tvrdý
 * `window.location` redirect z api/client.ts, který by JS stav zahodil.
 */
const BOUNCE_KEY = 'myucto.login_bounces'
const BOUNCE_WINDOW_MS = 10_000
const BOUNCE_LIMIT = 3

function readBounces(): number[] {
  try {
    const raw = JSON.parse(sessionStorage.getItem(BOUNCE_KEY) || '[]')
    return Array.isArray(raw) ? raw.filter((t): t is number => typeof t === 'number') : []
  } catch {
    return []
  }
}

function recentBounces(): number[] {
  const now = Date.now()
  return readBounces().filter((t) => now - t < BOUNCE_WINDOW_MS)
}

function recordLoginBounce(): void {
  const recent = recentBounces()
  recent.push(Date.now())
  try {
    sessionStorage.setItem(BOUNCE_KEY, JSON.stringify(recent))
  } catch {
    // Private mode / zaplněné úložiště — pojistka je nice-to-have, ne blokující.
  }
}

/** `/login` se podle tohohle rozhodne, že se NEMÁ automaticky vracet na `/`. */
export function loginRedirectLoopDetected(): boolean {
  return recentBounces().length >= BOUNCE_LIMIT
}

export function clearLoginBounces(): void {
  try {
    sessionStorage.removeItem(BOUNCE_KEY)
  } catch {
    // viz výše
  }
}

export async function authorizationGuard(
  to: RouteLocationNormalized,
  from?: RouteLocationNormalized,
  options: {
    allowGlobalSideEffects?: boolean
    onGlobalNavigation?: (to: RouteLocationRaw) => void
  } = {},
): Promise<boolean | RouteLocationRaw> {
  const auth = useAuthStore()

  const fetchSetupStatus = auth.setupStatus === null
    || (to.name === 'login' && from !== undefined && from !== START_LOCATION)
  let loadedDomainContext = false
  if (fetchSetupStatus) {
    try {
      await auth.fetchSetupStatus()
      loadedDomainContext = auth.domainContext !== null
    } catch {
      // ignore
    }
  }

  if (to.name === 'login' && auth.domainContext?.mode === 'canonical') {
    captureCanonicalDomainLogin(to.query.domain_login_request, to.query.state, to.query.domain_login_handoff)
  }
  if (auth.prepareDomainLogin()) useSessionSecurityStore().clear()

  if (auth.needsSetup && to.name !== 'setup') {
    return { name: 'setup' }
  }
  if (!auth.needsSetup && to.name === 'setup') {
    return { name: 'login' }
  }

  const requiresAuth = to.matched.some((r) => r.meta.requiresAuth)
  if (requiresAuth && auth.domainContext?.mode === 'canonical' && hasPendingCanonicalDomainLogin()
      && (hasPendingCanonicalDomainLoginCleanup()
        || (to.name !== 'setup-mfa' && canonicalDomainLoginHandoffPath(to.fullPath) === null))) {
    // Obnovení stránky po MFA nesmí pustit dočasnou relaci do hlavní aplikace.
    return { name: 'login', query: pendingCanonicalDomainLoginQuery() ?? {} }
  }
  if (requiresAuth && auth.domainContext?.locked) {
    const redirect = clientDomainRedirect(to.name)
    if (redirect !== null) return { path: redirect }

    if (clientDomainCanonicalHandoffPath(to.fullPath) !== null) {
      const returnPath = from
        && isClientDomainAuthenticatedPath(from.fullPath)
        && clientDomainCanonicalHandoffPath(from.fullPath) === null
        ? from.fullPath
        : '/portal'
      return {
        name: 'login',
        query: {
          return_to: returnPath,
          domain_handoff: to.fullPath,
        },
      }
    }

    const canonicalUrl = canonicalInternalUrl(to, auth.domainContext)
    if (canonicalUrl !== null) {
      if (options.allowGlobalSideEffects !== false) window.location.replace(canonicalUrl)
      else options.onGlobalNavigation?.(canonicalUrl)
      return false
    }
  }
  if (requiresAuth && !auth.isAuthenticated) {
    // Rozhoduje stav storu, ne návratová hodnota: refresh() při síťovém výpadku
    // vrací false, ale známou identitu si záměrně drží.
    await auth.refresh({ reuseDomainContext: loadedDomainContext, suppressLoginRedirect: true })
    if (!auth.isAuthenticated) {
      // Prohlížeč už odchází k tichému obnovení přihlášení (api/client.ts).
      if (ssoRenewalPending()) return false
      if (auth.domainContext?.mode === 'canonical' && hasPendingCanonicalDomainLogin()) {
        return { name: 'login', query: pendingCanonicalDomainLoginQuery() ?? {} }
      }
      recordLoginBounce()
      if (auth.domainContext?.locked && isClientDomainAuthenticatedPath(to.fullPath)) {
        return { name: 'login', query: { return_to: to.fullPath } }
      }
      /*
       * Adresa, na kterou uživatel mířil, se nese do přihlášení.
       *
       * Bez toho skončil každý, kdo dostal odkaz do aplikace bez živé relace,
       * na přehledu a hledanou stránku si musel najít znovu. Přihlášení ho na
       * ni po ověření vrátí; kontrolu, že jde o vlastní cestu, dělá `Login`,
       * protože ta hodnota může přijít i z ručně upravené adresy.
       *
       * Na zamčené zákaznické doméně se adresa nenese: tam ji o řádek výš
       * pustí jen auditovaná klientská routa a cokoli mimo ni by přes
       * `return_to` rozšířilo klientskou plochu.
       */
      return auth.domainContext?.locked
        ? { name: 'login' }
        : { name: 'login', query: { return_to: to.fullPath } }
    }
  }

  // Sezení z Entra ID brzy vyprší: obnoví se při přechodu na jinou stránku, ne
  // až uprostřed rozpracovaného formuláře. Jen v hlavním okně, ne v panelech.
  if (requiresAuth && auth.isAuthenticated && !auth.lockedSession && !auth.domainContext?.locked
      && options.allowGlobalSideEffects !== false && getWindowSupplierScope() === null && ssoRenewalDue()) {
    const renewal = beginSsoRenewal(to.fullPath)
    if (renewal.action === 'renew') {
      window.location.assign(renewal.url)
      return false
    }
  }

  // Klientská role se z canonical kořene posílá na svůj přehled. Vlastní doména
  // řeší stejný vstup výše přes sdílenou route policy i pro staff náhled klienta.
  if (auth.isClientRole && to.name === 'home') {
    return { name: 'portal' }
  }
  // Technický účet nesmí namontovat obchodní shell ani při zamčené relaci.
  if (auth.isInstanceAdmin && to.name === 'profile-password') return { name: 'instance-admin-profile', query: to.query }
  if (auth.isInstanceAdmin && !isInstanceAdminRouteName(to.name)) {
    return { name: 'instance-admin' }
  }
  const instanceAdminOnly = to.matched.some(r => r.meta.instanceAdminOnly)
  if (instanceAdminOnly && auth.isSuperadmin && !auth.isInstanceAdmin && !auth.isManagedInstallation) {
    // Superadmin používá běžné panely; oddělený shell patří technickému účtu.
    return { name: to.name === 'instance-admin-profile' ? 'profile-password' : 'admin-instance', query: to.query, hash: to.hash }
  }
  if (instanceAdminOnly && !auth.isInstanceAdmin) return denyFallback(to.name, auth)
  // Na spravované instalaci se o provoz stará provozovatel, API správy tam vrací 404.
  if (to.name === 'admin-instance' && auth.isManagedInstallation) return denyFallback(to.name, auth)
  if (requiresAuth && auth.lockedSession) {
    useSessionSecurityStore().apply(auth.lockedSession)
    return true
  }
  if (requiresAuth) {
    const sessionSecurity = useSessionSecurityStore()
    if (sessionSecurity.state === null) {
      await sessionSecurity.refresh()
    }
  }

  // Setup session nemá přístup k business routám, dokud uživatel nedokončí MFA.
  // Cíl se pozná podle `meta.mfaSetupOnly`, ne podle jména: jméno by muselo být
  // udržované na třech místech (redirect sem, výjimka z deny-by-default, odchod
  // pryč) a právě jejich rozejití vyrobilo smyčku home → setup-mfa → home (#5).
  const mfaSetupRoute = to.matched.some((r) => r.meta.mfaSetupOnly)
  const mustSetupMfa = auth.mustSetupMfa || auth.mustSetupTotp
  if (auth.isAuthenticated && mustSetupMfa && !mfaSetupRoute && requiresAuth) {
    return isMobileAuthorizeReturn(to.fullPath) || isMyeetCheckoutReturn(to.fullPath) || isPosReturn(to.fullPath)
      ? { name: 'setup-mfa', query: { return_to: to.fullPath } }
      : { name: 'setup-mfa' }
  }
  // Dobrovolná nabídka (`should_offer_mfa`) stránku POUZE otevírá — sem uživatele
  // posílá jen Login/ResetPassword po přihlášení, guard nikdy. Kdyby nabídka
  // uměla i přesměrovat dovnitř jako `must_setup_mfa`, byla by z ní vynucená MFA
  // bez politiky a odmítnutí by muselo dorazit dřív než další navigace — přesně
  // ta závislost vyrobila smyčku home → setup-mfa → home (#5).
  if (auth.isAuthenticated && !mustSetupMfa && !auth.shouldOfferMfa && mfaSetupRoute) {
    const domainLoginQuery = auth.domainContext?.mode === 'canonical' ? pendingCanonicalDomainLoginQuery() : null
    if (domainLoginQuery) return { name: 'login', query: domainLoginQuery }
    return { name: auth.isInstanceAdmin ? 'instance-admin' : 'home' }
  }

  if (instanceAdminOnly) return true
  if (auth.isInstanceAdmin && mfaSetupRoute) return true

  if (auth.payrollModuleDisabled && to.matched.some(r => r.meta.requiresPayroll || r.meta.requiresPayrollModule)) {
    return { name: 'home' }
  }

  if (to.name === 'profile-subscription') {
    return auth.myeetCompanyBlocked ? true : { name: 'home' }
  }
  if (requiresAuth && auth.myeetCompanyBlocked && !useSupplierStore().hasSupplier && !mfaSetupRoute) {
    if (to.name === 'profile-password' || to.name === 'profile-display') return true
    if (to.name === 'profile-api-tokens' || to.name === 'profile-mcp-server') return true
    if (to.name !== 'mcp-oauth-continue' && to.name !== 'myeet-checkout') return { name: 'profile-subscription' }
  }

  // Odkaz na doklad jiné firmy, do které uživatel smí: přepnout firmu dřív, než
  // kontroly níž (režim účetnictví, sklad…) posoudí cíl podle špatné firmy.
  // Přepnutí přenačte stránku, v panelu pracovní plochy se nepřepíná.
  if (requiresAuth && auth.isAuthenticated && options.allowGlobalSideEffects !== false
    && await switchSupplierForDeepLink(to)) {
    return false
  }

  if (auth.isClientRole && to.matched.some(r => r.meta.staffOnly)) return denyFallback(to.name, auth)

  if (auth.isDemo && to.matched.some((r) => r.meta.demoHidden)) return denyFallback(to.name, auth)

  const superadminOnly = to.matched.some((r) => r.meta.superadminOnly)
  if (superadminOnly && !auth.isSuperadmin) {
    return denyFallback(to.name, auth)
  }

  const adminPlusOnly = to.matched.some((r) => r.meta.adminPlusOnly)
  if (adminPlusOnly && !auth.isSuperadmin && !auth.isAdminPlusRole) {
    return denyFallback(to.name, auth)
  }

  const companyAdminOnly = to.matched.some((r) => r.meta.companyAdminOnly)
  if (companyAdminOnly && !auth.isCompanyAdminRole) {
    return denyFallback(to.name, auth)
  }

  const permissionMeta = [...to.matched].reverse().find(r => r.meta.permission || r.meta.permissionAny)?.meta
  const additionalPermissionDenied = to.matched.some(record =>
    record.meta.additionalPermissions?.some(permission => !auth.can(permission, 'read')),
  )
  if ((permissionMeta?.permission
      && !auth.can(permissionMeta.permission, permissionMeta.access ?? 'read'))
    || (permissionMeta?.permissionAny && !permissionMeta.permissionAny.some(permission => auth.can(permission, permissionMeta.access ?? 'read')))
    || additionalPermissionDenied
  ) {
    return denyFallback(to.name, auth)
  }
  // Přehled firmy ukazuje obrat celé firmy a `profile` má každý uživatel, interní role
  // ho proto otevře jen s právem Přehled. Klientská navigace zůstává na `profile`: na
  // vlastní doméně je /portal vstupní stránka (home vede na něj) a data hlídá API.
  if (to.name === 'portal' && !usesClientNavigation(auth.isClientRole, auth.domainContext)
    && !auth.can('dashboard', 'read')) {
    return denyFallback(to.name, auth)
  }
  const selfServiceRoute = mfaSetupRoute
    || (typeof to.name === 'string' && selfServiceRouteNames.has(to.name))
  if (requiresAuth && !permissionMeta?.permission && !permissionMeta?.permissionAny && !superadminOnly && !adminPlusOnly && !companyAdminOnly && !selfServiceRoute) {
    return denyFallback(to.name, auth)
  }

  const commercialOnly = to.matched.some((r) => r.meta.commercialOnly)
  if (commercialOnly && !auth.hasCommercialFeatures) {
    return auth.isSuperadmin ? { name: 'activation-license' } : denyFallback(to.name, auth)
  }

  // Onboarding gate: pokud uživatel v úvodním nastavení přeskočil dodavatele, nemá v DB
  // žádného supplier-a. Data (klienti, faktury, currencies) jsou supplier-scoped, takže
  // zakládací formuláře by jinak spadly na matoucí „Validace selhala" (#151). Místo toho
  // ho pošleme na dashboard, kde se zobrazí výzva k vytvoření prvního dodavatele.
  // Klient bez membershipu (žádná firma) končí na /portal s empty state
  // „kontaktujte svou účetní" — NE na dashboardu s výzvou „vytvořte dodavatele".
  const requiresSupplier = to.matched.some((r) => r.meta.requiresSupplier)
  if (requiresSupplier && auth.isAuthenticated && !useSupplierStore().hasSupplier) {
    return denyFallback(to.name, auth)
  }

  const requiresOss = to.matched.some((r) => r.meta.requiresOss)
  if (requiresOss && auth.isAuthenticated && useSupplierStore().currentSupplier?.oss_enabled !== true) {
    return { name: 'home' }
  }

  // Účetnictví (Epic F1) je dostupné jen firmám v režimu podvojného účetnictví.
  // Nav sekci gatuje AppLayout; tady tvrdě blokujeme i přímý přístup přes URL.
  const requiresDoubleEntry = to.matched.some((r) => r.meta.requiresDoubleEntry)
  if (requiresDoubleEntry && useSupplierStore().currentSupplier?.accounting_mode !== 'double_entry') {
    return { name: 'home' }
  }

  // Agendy NNO/504 a SVJ: menu je běžné firmě neukáže, přímá adresa ji vrátí
  // na přehled s vysvětlením, proč stránka pro tuto firmu není.
  const frameworkScope = [...to.matched].reverse().find(r => r.meta.frameworkScope)?.meta.frameworkScope
  if (frameworkScope && !hasFrameworkScope(useSupplierStore().currentSupplier, frameworkScope)) {
    useToast().warning(i18n.global.t(`nav.framework_scope_denied.${frameworkScope}`))
    return { name: 'home' }
  }

  // Daňová evidence (Epic DE) je dostupná jen firmám v režimu daňové evidence.
  // Nav sekci gatuje AppLayout; tady tvrdě blokujeme i přímý přístup přes URL (zrcadlo double_entry).
  const requiresTaxEvidence = to.matched.some((r) => r.meta.requiresTaxEvidence)
  if (requiresTaxEvidence && useSupplierStore().currentSupplier?.accounting_mode !== 'tax_evidence') {
    return { name: 'home' }
  }

  // Pokladna (Epic DE §6) je dostupná v OBOU účetních režimech (double_entry i tax_evidence).
  // Nav položku gatuje AppLayout; tady jen zajistíme, že firma má některý z účetních režimů.
  const requiresCashMode = to.matched.some((r) => r.meta.requiresCashMode)
  if (requiresCashMode) {
    const mode = useSupplierStore().currentSupplier?.accounting_mode
    if (mode !== 'double_entry' && mode !== 'tax_evidence') {
      return { name: 'home' }
    }
  }

  const requiresAccountingMode = to.matched.some((r) => r.meta.requiresAccountingMode)
  if (requiresAccountingMode) {
    const mode = useSupplierStore().currentSupplier?.accounting_mode
    if (mode !== 'double_entry' && mode !== 'tax_evidence') return { name: 'home' }
  }

  // Sklad (Epic SKLAD) je dostupný jen firmám s zapnutou skladovou evidencí.
  // Nav sekci gatuje AppLayout; tady tvrdě blokujeme i přímý přístup přes URL.
  const requiresStock = to.matched.some((r) => r.meta.requiresStock)
  const stockEnabled = !auth.stockModuleDisabled && useSupplierStore().currentSupplier?.stock_enabled
  if (requiresStock && !stockEnabled) {
    return { name: 'home' }
  }

  const requiresPayroll = to.matched.some((r) => r.meta.requiresPayroll)
  if (requiresPayroll && !useSupplierStore().currentSupplier?.payroll_enabled) {
    return { name: 'home' }
  }

  // Upstreamový ceník je fallback pro firmy bez našeho skladu/e-shopu. Jakmile je
  // stock_enabled aktivní, zdrojem položek jsou výhradně skladové karty.
  const requiresNoStock = to.matched.some((r) => r.meta.requiresNoStock)
  if (requiresNoStock && stockEnabled) {
    return { name: 'home' }
  }

  return true
}

/** Vrátí bezpečný canonical cíl jen pro routy mimo sdílenou klientskou plochu. */
export function canonicalInternalUrl(
  to: RouteLocationNormalized,
  context: DomainContext | null,
): string | null {
  if (!context?.locked || (!to.meta.canonicalOnly && isClientDomainRouteName(to.name))) return null
  if (!context.canonical_base_url || !to.fullPath.startsWith('/') || to.fullPath.startsWith('//')) return null
  try {
    const origin = new URL(context.canonical_base_url).origin
    return new URL(to.fullPath, `${origin}/`).toString()
  } catch {
    return null
  }
}

router.beforeEach((to, from) => authorizationGuard(to, from))
router.beforeEach(to => payrollStartPeriodGuard(to))

/**
 * Dotáhne překlady, které daná routa potřebuje nad rámec jádra (viz i18n/index.ts).
 *
 * `beforeResolve`, ne `beforeEach`: až tady jsou vyřešená všechna přesměrování
 * i líné komponenty, takže se nenačítají překlady pro stránku, na kterou se
 * nakonec vůbec nedostaneme. Navigace na výsledek čeká — bez toho by se stránka
 * na okamžik vykreslila se syrovými klíči.
 *
 * Selhání načtení nesmí zablokovat navigaci: bez překladu je stránka ošklivá,
 * bez navigace je aplikace rozbitá. Chybějící klíče stejně spadnou na fallback.
 */
router.beforeResolve(async (to) => {
  const needed = namespacesForRoute(to.name as string | undefined)
  if (needed.length > 0) {
    try {
      await ensureNamespaces(needed)
    } catch {
      // viz komentář výš — navigaci pouštíme dál
    }
  }
  return true
})
