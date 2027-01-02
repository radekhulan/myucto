<?php

declare(strict_types=1);

namespace MyInvoice\Security;

final class RoutePermissionMap
{
    public const PUBLIC = 'public';
    public const SELF_SERVICE = 'self_service';
    public const SUPERADMIN = 'superadmin';
    public const ADMIN_PLUS = 'admin_plus';
    public const PERMISSION = 'permission';
    public const INSTANCE_ADMIN = 'instance_admin';

    /** @var list<string> */
    private const PUBLIC_PATHS = [
        '/api/health', '/api/version', '/api/openapi.yaml', '/api/docs', '/api/reference', '/api/scalar',
        '/api/auth/setup-status', '/api/auth/setup-preflight', '/api/auth/setup', '/api/auth/setup-ares-lookup',
        '/api/auth/setup-crpdph-lookup', '/api/auth/login', '/api/auth/password-token',
        '/api/auth/webauthn/login/options', '/api/auth/webauthn/login/verify',
        '/api/auth/forgot', '/api/auth/reset', '/api/auth/domain-context',
        '/api/auth/domain-login/start', '/api/auth/domain-login/exchange', '/api/csrf-token',
        // Přihlášení u poskytovatele identity: navigace prohlížeče bez session.
        '/api/auth/oidc/entra/login', '/api/auth/oidc/entra/callback',
        '/api/auth/oidc/google/login', '/api/auth/oidc/google/callback',
        '/api/auth/oidc/apple/login', '/api/auth/oidc/apple/callback',
        '/api/auth/oidc/seznam/login', '/api/auth/oidc/seznam/callback',
        // ⚠️ „Public" jen ve smyslu BEZ SESSION. Doručení licence do spravované
        // instalace volá licenční server, který se sem přihlásit nemá čím;
        // autentizace je Ed25519 podpis obálky ověřený zabudovaným veřejným
        // klíčem (ManagedLicenseAction), takže bez podpisu endpoint neudělá nic.
        '/api/managed/license',
        '/mcp', '/.well-known/oauth-protected-resource',
        '/.well-known/oauth-protected-resource/mcp', '/.well-known/oauth-authorization-server',
        '/oauth/register', '/oauth/authorize', '/oauth/token',
    ];

    /** @var list<string> */
    private const SELF_PATHS = [
        '/api/auth/logout', '/api/auth/me', '/api/auth/api-me', '/api/auth/change-password',
        '/api/auth/mobile/authorize', '/api/auth/myeet/checkout', '/api/auth/myeet/renew',
        '/api/auth/totp/status', '/api/auth/totp/setup', '/api/auth/totp/enable',
        '/api/auth/webauthn/credentials',
        '/api/auth/webauthn/register/options', '/api/auth/webauthn/register/verify',
        '/api/auth/webauthn/step-up/options', '/api/auth/webauthn/step-up/verify',
        '/api/auth/mfa/step-up/totp', '/api/auth/mfa/step-up/recovery',
        // Vlastní záložní kódy spravuje jen jejich majitel — generování si navíc
        // vynucuje čerstvý step-up skutečným faktorem (MfaRecoveryCodeAction).
        '/api/auth/mfa/recovery-codes',
        // Odmítnutí dobrovolné nabídky MFA je rozhodnutí o vlastním účtu — žádné
        // oprávnění k němu neexistuje a existovat nemá.
        '/api/auth/mfa/offer/dismiss',
        '/api/auth/session/status', '/api/auth/session/activity', '/api/auth/session/lock',
        '/api/auth/session/lock-preference',
        // Co je nového ve verzi a co z toho už uživatel viděl.
        '/api/whats-new', '/api/whats-new/seen',
        // Výchozí firma je volba vlastního účtu; přístup k firmě ověřuje akce.
        '/api/auth/default-supplier',
        // Návrat z OAuth přihlášení ke službě: firma i oprávnění v ní plynou z rozpracovaného
        // přihlášení, ne z aktuálně zvolené firmy. Ověřuje je handler domény (OAuthCallbackDispatcher).
        '/api/oauth/callback',
        '/api/auth/domain-login/authorize',
        '/api/mcp/settings', '/api/mcp/grants',
        '/api/auth/session/unlock/options', '/api/auth/session/unlock/verify',
        // Vlastní propojení s poskytovatelem identity a ověření přes něj.
        '/api/auth/oidc/identities', '/api/auth/oidc/entra/link', '/api/auth/oidc/entra/step-up',
        '/api/auth/oidc/google/link', '/api/auth/oidc/apple/link', '/api/auth/oidc/seznam/link',
    ];

    /**
     * Specific rules precede module fallbacks.
     * @var list<array{0:string,1:string,2:string,3:AccessLevel}>
     */
    private const RULES = [
        // Provozní editory mají stejnou cílenou bránu pro GET i mutace.
        ['*', '#^/api/settings/(client/)?email-profiles(/|$)#', 'settings.email_profiles', AccessLevel::WRITE],
        ['*', '#^/api/settings/(client/)?email-templates(/|$)#', 'settings.email_templates', AccessLevel::WRITE],
        ['*', '#^/api/settings/client/branding(/|$)#', 'settings.branding', AccessLevel::WRITE],
        ['*', '#^/api/settings/branding-profiles(/|$)#', 'settings.branding', AccessLevel::WRITE],
        ['*', '#^/api/settings/client/payment-qr(/|$)#', 'settings.payment_qr', AccessLevel::WRITE],
        ['*', '#^/api/settings/client/invoice-defaults$#', 'settings.invoice_defaults', AccessLevel::WRITE],
        ['*', '#^/api/settings/client/(signing|pdf-signing)(/|$)#', 'settings.signing_profiles', AccessLevel::WRITE],
        ['GET', '#^/api/settings/domains(/|$)#', 'settings.domains', AccessLevel::READ],
        ['*', '#^/api/settings/domains(/|$)#', 'settings.domains', AccessLevel::WRITE],
        ['GET', '#^/api/auth/tokens(/|$)#', 'profile.tokens', AccessLevel::READ],
        ['*', '#^/api/auth/tokens(/|$)#', 'profile.tokens', AccessLevel::WRITE],
        // Log volání API vlastními tokeny — čtení sdílí oprávnění se správou tokenů.
        ['GET', '#^/api/auth/api-log$#', 'profile.tokens', AccessLevel::READ],

        // EET 2.0 — evidence tržeb. Bez obecného fallbacku: každá routa modulu má
        // vlastní pravidlo, nová routa bez něj spadne v RoutePermissionCoverageTest.
        ['GET', '#^/api/invoices/[0-9]+/eet$#', 'eet', AccessLevel::READ],
        ['GET', '#^/api/eet/settings$#', 'eet.settings', AccessLevel::READ],
        ['PUT', '#^/api/eet/settings$#', 'eet.settings', AccessLevel::WRITE],
        ['GET', '#^/api/eet/(units|devices)(/[0-9]+)?$#', 'eet.settings', AccessLevel::READ],
        ['GET', '#^/api/eet/units/dis-import$#', 'eet.settings', AccessLevel::READ],
        ['*', '#^/api/eet/(units|devices)(/[0-9]+)?$#', 'eet.settings', AccessLevel::WRITE],
        ['GET', '#^/api/eet/certificates$#', 'eet.certificates', AccessLevel::READ],
        ['POST', '#^/api/eet/certificates(/[0-9]+/deactivate)?$#', 'eet.certificates', AccessLevel::WRITE],
        ['POST', '#^/api/eet/diagnostics$#', 'eet.settings', AccessLevel::WRITE],
        ['POST', '#^/api/eet/payments/preview$#', 'eet.accept_payment', AccessLevel::READ],
        ['POST', '#^/api/eet/payments$#', 'eet.accept_payment', AccessLevel::WRITE],
        ['GET', '#^/api/eet/payments(/summary)?$#', 'eet', AccessLevel::READ],
        ['GET', '#^/api/eet/payments/[^/]+$#', 'eet', AccessLevel::READ],
        ['POST', '#^/api/eet/payment-intents(/[^/]+/(confirm|cancel))?$#', 'eet.accept_payment', AccessLevel::WRITE],
        ['POST', '#^/api/eet/records/[^/]+/retry$#', 'eet.correct', AccessLevel::WRITE],
        ['POST', '#^/api/eet/records/[^/]+/corrections/preview$#', 'eet.correct', AccessLevel::READ],
        ['POST', '#^/api/eet/records/[^/]+/corrections$#', 'eet.correct', AccessLevel::WRITE],
        ['GET', '#^/api/eet/records(/[^/]+)?$#', 'eet', AccessLevel::READ],
        ['GET', '#^/api/eet/queue$#', 'eet', AccessLevel::READ],
        ['GET', '#^/api/eet/summary$#', 'eet', AccessLevel::READ],
        ['GET', '#^/api/eet/export$#', 'eet.export', AccessLevel::READ],

        // Rychlá účtenka: route hlídá založení faktury; vystavení, úhradu a evidenci tržby
        // ověřuje akce (RequestAuthorization::canIssueQuickReceipt, eet.accept_payment).
        ['POST', '#^/api/mobile/receipts(?:/[0-9]+/cancel)?$#', 'invoices.create', AccessLevel::WRITE],
        ['*', '#^/api/stock/pos-pricing/(?:levels|quotes(?:/[a-f0-9]{32}/authorize)?)$#', 'pos.price_levels', AccessLevel::WRITE],
        ['POST', '#^/api/pos/pricing/quotes/[a-f0-9]{32}/complete$#', 'invoices.create', AccessLevel::WRITE],
        ['GET', '#^/api/pos/sales-report$#', 'invoices', AccessLevel::READ],
        ['POST', '#^/api/pos/comgate/payout-preview$#', 'accounting', AccessLevel::READ],
        ['*', '#^/api/stock/pos-weighted-barcodes(?:/(?:28|29)/[0-9]{4})?$#', 'stock.items.write', AccessLevel::WRITE],
        ['GET', '#^/api/pos/receipts(?:/[0-9]+/returns)?$#', 'invoices', AccessLevel::READ],
        ['POST', '#^/api/pos/receipts/[0-9]+/returns(?:/[0-9]+/complete)?$#', 'invoices.cancel', AccessLevel::WRITE],
        ['GET', '#^/api/pos/shifts(?:/[0-9]+)?$#', 'cash', AccessLevel::READ],
        ['POST', '#^/api/pos/shifts/(?:open|[0-9]+/movements)$#', 'cash.document.write', AccessLevel::WRITE],
        ['POST', '#^/api/pos/shifts/[0-9]+/close$#', 'cash.close', AccessLevel::WRITE],

        ['GET', '#^/api/pos/gastro(?:/orders/[0-9]+)?$#', 'pos.gastro', AccessLevel::READ],
        ['POST', '#^/api/pos/gastro/tables$#', 'pos.gastro.manage', AccessLevel::WRITE],
        ['GET', '#^/api/pos/gastro/guest-catalog$#', 'pos.gastro.manage', AccessLevel::WRITE],
        ['GET', '#^/api/pos/gastro/tables/[0-9]+/guest-orders$#', 'pos.gastro', AccessLevel::READ],
        ['POST', '#^/api/pos/gastro/tables/[0-9]+/guest-orders$#', 'pos.gastro.manage', AccessLevel::WRITE],
        ['DELETE', '#^/api/pos/gastro/tables/[0-9]+/guest-orders$#', 'pos.gastro.manage', AccessLevel::WRITE],
        ['POST', '#^/api/pos/gastro/guest-orders/[0-9]+/(accept|dismiss)$#', 'pos.gastro', AccessLevel::WRITE],
        ['POST', '#^/api/pos/gastro/tables/[0-9]+/order$#', 'pos.gastro', AccessLevel::WRITE],
        ['PUT', '#^/api/pos/gastro/orders/[0-9]+$#', 'pos.gastro', AccessLevel::WRITE],
        ['POST', '#^/api/pos/gastro/orders/[0-9]+/(?:items|send|ready|reopen|cancel|move|merge|split)$#', 'pos.gastro', AccessLevel::WRITE],
        ['GET', '#^/api/pos/gastro/reservations$#', 'pos.gastro', AccessLevel::READ],
        ['POST', '#^/api/pos/gastro/reservations(?:/[0-9]+/(?:arrive|complete|cancel))?$#', 'pos.gastro', AccessLevel::WRITE],
        ['GET', '#^/api/pos/gastro/kitchen(?:/pickup)?$#', 'pos.kitchen', AccessLevel::READ],
        ['POST', '#^/api/pos/gastro/kitchen/[0-9]+/ready$#', 'pos.kitchen', AccessLevel::WRITE],
        ['POST', '#^/api/pos/gastro/orders/[0-9]+/payment/(?:reserve|release|settle|recover)$#', 'pos.gastro', AccessLevel::WRITE],

        ['GET', '#^/api/pos/terminal$#', 'invoices.create', AccessLevel::WRITE],
        ['POST', '#^/api/pos/terminal/attempts(?:/[a-f0-9-]+/sync)?$#', 'invoices.create', AccessLevel::WRITE],

        ['GET', '#^/api/invoices/[0-9]+/stock-documents(/|$)#', 'stock', AccessLevel::READ],
        ['*', '#^/api/invoices/[0-9]+/stock-documents(/|$)#', 'stock', AccessLevel::WRITE],
        ['GET', '#^/api/invoices/[0-9]+/source-receipts$#', 'stock', AccessLevel::READ],
        ['*', '#^/api/invoices/[0-9]+/book$#', 'accounting.journal.post', AccessLevel::WRITE],
        // Doklad převzatý z počátečních stavů: vazba na otevírací zápis je účetní úkon.
        ['GET', '#^/api/invoices/[0-9]+/opening-balance$#', 'invoices', AccessLevel::READ],
        ['*', '#^/api/invoices/[0-9]+/opening-balance$#', 'accounting.journal.post', AccessLevel::WRITE],
        // Faktura krytá ostatní pohledávkou: výběr čte ostatní položky, vazba mění zaúčtování.
        ['GET', '#^/api/invoices/[0-9]+/other-item-candidates$#', 'other_items', AccessLevel::READ],
        ['*', '#^/api/invoices/[0-9]+/other-item-link$#', 'accounting.journal.post', AccessLevel::WRITE],
        ['POST', '#^/api/invoices/[0-9]+/issue(-final)?$#', 'invoices.issue', AccessLevel::WRITE],
        // Import už vystaveného dokladu zakládá rovnou vystavenou fakturu: vystavení
        // hlídá mapa, založení (`invoices.create`) dohlíží akce.
        ['POST', '#^/api/invoices/import$#', 'invoices.issue', AccessLevel::WRITE],
        ['POST', '#^/api/invoices/[0-9]+/(send|send-test)$#', 'invoices.send', AccessLevel::WRITE],
        ['POST', '#^/api/invoices(/[0-9]+)?/(reminder|reminder-test)$#', 'invoices.reminder', AccessLevel::WRITE],
        ['POST', '#^/api/invoices/[0-9]+/(mark-paid|unmark-paid|payments|credit-note-offset)(/|$)#', 'invoices.mark_paid', AccessLevel::WRITE],
        ['DELETE', '#^/api/invoices/[0-9]+/(payments|credit-note-offset)(/|$)#', 'invoices.mark_paid', AccessLevel::WRITE],
        // Splatnost pozastávky je platební podmínka pohledávky, spravuje ji, kdo eviduje úhrady.
        ['PUT', '#^/api/invoices/[0-9]+/retention$#', 'invoices.mark_paid', AccessLevel::WRITE],
        ['POST', '#^/api/invoices/[0-9]+/(cancel|uncancel)$#', 'invoices.cancel', AccessLevel::WRITE],
        // Obnova snapshotů stran u vystaveného dokladu — sdílí oprávnění s editací
        // faktury; navíc je v akci tvrdý admin-only check (superadmin).
        ['POST', '#^/api/invoices/[0-9]+/rebuild-snapshots$#', 'invoices.create', AccessLevel::WRITE],
        ['POST', '#^/api/invoices/[0-9]+/clone$#', 'invoices.clone', AccessLevel::WRITE],
        // Příkaz k vyplacení vratky z detailu dokladu = platební příkaz s jednou položkou.
        ['GET', '#^/api/invoices/[0-9]+/refund-order(/|$)#', 'purchase_invoices.payment_orders', AccessLevel::READ],
        ['*', '#^/api/invoices/[0-9]+/refund-order(/|$)#', 'purchase_invoices.payment_orders', AccessLevel::WRITE],
        ['POST', '#^/api/invoices/bulk-reminder$#', 'invoices.reminder', AccessLevel::WRITE],
        ['POST', '#^/api/invoices/bulk-reissue$#', 'invoices.clone', AccessLevel::WRITE],
        ['DELETE', '#^/api/invoices/[0-9]+$#', 'invoices.delete', AccessLevel::WRITE],
        ['POST', '#^/api/invoices/[0-9]+/convert-to-tax-document$#', 'invoices.delete', AccessLevel::WRITE],
        ['*', '#^/api/invoices/[0-9]+/(request-approval|request-approval-test|approval-status)$#', 'invoices.approval', AccessLevel::WRITE],
        ['POST', '#^/api/invoices$#', 'invoices.create', AccessLevel::WRITE],
        ['GET', '#^/api/invoices/[0-9]+/tax-document-advance-candidates$#', 'invoices', AccessLevel::READ],
        ['*', '#^/api/invoices/[0-9]+/tax-document-advance$#', 'invoices', AccessLevel::WRITE],
        // Šablony řádků recyklačního příspěvku jen čtou kartu, zápis do dokladu nedělají.
        ['POST', '#^/api/invoices/recycling-fee-templates$#', 'invoices', AccessLevel::READ],
        ['GET', '#^/api/invoices(/|$)#', 'invoices', AccessLevel::READ],
        ['*', '#^/api/invoices(/|$)#', 'invoices', AccessLevel::WRITE],

        ['GET', '#^/api/sales-quotes(/|$)#', 'sales_quotes', AccessLevel::READ],
        ['POST', '#^/api/sales-quotes/[0-9]+/send$#', 'sales_quotes.send', AccessLevel::WRITE],
        ['*', '#^/api/sales-quotes(/|$)#', 'sales_quotes.write', AccessLevel::WRITE],

        ['PUT', '#^/api/purchase-invoices/cash-intake/settings$#', 'settings.company.write', AccessLevel::WRITE],
        ['POST', '#^/api/purchase-invoices/cash-intake/(preview|process)$#', 'cash.document.write', AccessLevel::WRITE],
        ['POST', '#^/api/purchase-invoices/[0-9]+/flow-payment$#', 'purchase_invoices.payment_orders', AccessLevel::WRITE],
        ['GET', '#^/api/purchase-invoices/payment-orders(/|$)#', 'purchase_invoices.payment_orders', AccessLevel::READ],
        ['*', '#^/api/purchase-invoices/payment-orders(/|$)#', 'purchase_invoices.payment_orders', AccessLevel::WRITE],
        ['POST', '#^/api/purchase-invoices/scan-inbox$#', 'purchase_invoices.scan', AccessLevel::WRITE],
        ['POST', '#^/api/purchase-invoices/import-structured$#', 'purchase_invoices.create', AccessLevel::WRITE],
        ['POST', '#^/api/purchase-invoices/import-ai$#', 'purchase_invoices.extract', AccessLevel::WRITE],
        ['GET', '#^/api/purchase-invoices/[0-9]+/documents(/|$)#', 'documents', AccessLevel::READ],
        ['*', '#^/api/purchase-invoices/[0-9]+/documents(/|$)#', 'documents', AccessLevel::WRITE],
        ['GET', '#^/api/purchase-invoices/[0-9]+/(?:stock-receipts?|stock-(?:return-)?matches|stock-price-credits)(/|$)#', 'stock', AccessLevel::READ],
        ['*', '#^/api/purchase-invoices/[0-9]+/(?:stock-receipts?|stock-(?:return-)?matches|stock-price-credits)(/|$)#', 'stock', AccessLevel::WRITE],
        ['POST', '#^/api/purchase-invoices/[0-9]+/transition$#', 'purchase_invoices.transition', AccessLevel::WRITE],
        ['POST', '#^/api/purchase-invoices/[0-9]+/vat-treatment$#', 'purchase_invoices.vat_treatment', AccessLevel::WRITE],
        ['POST', '#^/api/purchase-invoices/[0-9]+/credit-note-offset$#', 'purchase_invoices.transition', AccessLevel::WRITE],
        ['POST', '#^/api/purchase-invoices/[0-9]+/payment-calendar$#', 'purchase_invoices.create', AccessLevel::WRITE],
        ['DELETE', '#^/api/purchase-invoices/[0-9]+/credit-note-offset$#', 'purchase_invoices.transition', AccessLevel::WRITE],
        // Schvalování manažerem střediska (F6). Odeslání a zrušení kola je změna stavu
        // dokladu; připomínku posílá účetní. Schránka a rozhodnutí stačí na úrovni
        // ČTENÍ, aby šlo oprávnění přidělit i roli jen pro čtení — rozhodnout jde jen
        // vlastní schválení (hlídá PurchaseInvoiceApprovalService).
        ['POST', '#^/api/purchase-invoices/[0-9]+/approvals/(request|cancel)$#', 'purchase_invoices.transition', AccessLevel::WRITE],
        ['POST', '#^/api/purchase-invoice-approvals/[0-9]+/remind$#', 'purchase_invoices.transition', AccessLevel::WRITE],
        ['POST', '#^/api/purchase-invoice-approvals/[0-9]+/handoff$#', 'purchase_invoices.transition', AccessLevel::WRITE],
        ['GET', '#^/api/purchase-invoices/[0-9]+/recurring-contract$#', 'purchase_invoices', AccessLevel::READ],
        ['POST', '#^/api/purchase-invoices/[0-9]+/recurring-contract/(policies(/[0-9]+/state)?|assignment|exception)$#', 'purchase_invoices.recurring_contracts', AccessLevel::WRITE],
        ['GET', '#^/api/purchase-invoices/[0-9]+/workflow-recurring$#', 'purchase_invoices', AccessLevel::WRITE],
        ['GET', '#^/api/purchase-invoice-approvals/work-queue$#', 'purchase_invoices', AccessLevel::WRITE],
        ['*', '#^/api/purchase-invoice-approvals(/|$)#', 'purchase_invoices.approve', AccessLevel::READ],
        ['PUT', '#^/api/procurement/(settings|budgets)$#', 'settings.company.write', AccessLevel::WRITE],
        ['GET', '#^/api/procurement/tasks$#', 'purchase_invoices.approve', AccessLevel::READ],
        ['POST', '#^/api/procurement/documents/[0-9]+/decide$#', 'purchase_invoices.approve', AccessLevel::READ],
        ['GET', '#^/api/procurement/#', 'purchase_invoices', AccessLevel::READ],
        ['*', '#^/api/procurement/#', 'purchase_invoices', AccessLevel::WRITE],
        ['*', '#^/api/purchase-approval-workflow/settings(/simulate|/history)?$#', 'settings.company.write', AccessLevel::WRITE],
        // Doklad převzatý z počátečních stavů: vazba na otevírací zápis je účetní úkon.
        ['GET', '#^/api/purchase-invoices/[0-9]+/opening-balance$#', 'purchase_invoices', AccessLevel::READ],
        ['*', '#^/api/purchase-invoices/[0-9]+/opening-balance$#', 'accounting.journal.post', AccessLevel::WRITE],
        ['DELETE', '#^/api/purchase-invoices/[0-9]+/(link-advance|tax-document-advance|advance-suggestion|pdf)$#', 'purchase_invoices', AccessLevel::WRITE],
        ['DELETE', '#^/api/purchase-invoices/[0-9]+(/|$)#', 'purchase_invoices.delete', AccessLevel::WRITE],
        ['POST', '#^/api/purchase-invoices$#', 'purchase_invoices.create', AccessLevel::WRITE],
        ['GET', '#^/api/purchase-invoices(/|$)#', 'purchase_invoices', AccessLevel::READ],
        ['*', '#^/api/purchase-invoices(/|$)#', 'purchase_invoices', AccessLevel::WRITE],

        ['*', '#^/api/purchase-invoice-submissions/cloud-settings(?:/|$)#', 'settings.company.write', AccessLevel::WRITE],
        ['*', '#^/api/purchase-invoice-submissions/intake/settings$#', 'settings.company.write', AccessLevel::WRITE],
        ['GET', '#^/api/purchase-invoice-submissions(/|$)#', 'documents.inbox', AccessLevel::READ],
        ['DELETE', '#^/api/purchase-invoice-submissions/[0-9]+$#', 'documents.inbox.delete', AccessLevel::WRITE],
        ['*', '#^/api/purchase-invoice-submissions(/|$)#', 'documents.inbox', AccessLevel::WRITE],

        ['POST', '#^/api/recurring$#', 'recurring.create', AccessLevel::WRITE],
        ['POST', '#^/api/recurring/[0-9]+/(run|run-now|generate)$#', 'recurring.run', AccessLevel::WRITE],
        ['POST', '#^/api/recurring/[0-9]+/(pause|resume)$#', 'recurring.pause', AccessLevel::WRITE],
        ['POST', '#^/api/recurring/[0-9]+/reschedule$#', 'recurring', AccessLevel::WRITE],
        ['DELETE', '#^/api/recurring/[0-9]+$#', 'recurring.delete', AccessLevel::WRITE],
        ['GET', '#^/api/recurring(/|$)#', 'recurring', AccessLevel::READ],
        ['*', '#^/api/recurring(/|$)#', 'recurring', AccessLevel::WRITE],

        ['POST', '#^/api/clients$#', 'clients.create', AccessLevel::WRITE],
        ['GET', '#^/api/clients/[0-9]+/projects$#', 'projects', AccessLevel::READ],
        ['DELETE', '#^/api/clients/[0-9]+$#', 'clients.archive', AccessLevel::WRITE],
        ['*', '#^/api/clients/[0-9]+/(archive|unarchive|restore)$#', 'clients.archive', AccessLevel::WRITE],
        ['POST', '#^/api/clients/[0-9]+/merge$#', 'clients.archive', AccessLevel::WRITE],
        ['GET', '#^/api/clients/[0-9]+/work-report-link(/|$)#', 'clients.public_links', AccessLevel::READ],
        ['*', '#^/api/clients/[0-9]+/work-report-link(/|$)#', 'clients.public_links', AccessLevel::WRITE],
        ['GET', '#^/api/clients(/|$)#', 'clients', AccessLevel::READ],
        ['*', '#^/api/clients(/|$)#', 'clients', AccessLevel::WRITE],
        // Veřejné odkazy sdílejí pravomoc s klientskými odkazy, nikoli provozní správou zakázek.
        ['GET', '#^/api/projects/[0-9]+/work-report-link(/|$)#', 'clients.public_links', AccessLevel::READ],
        ['*', '#^/api/projects/[0-9]+/work-report-link(/|$)#', 'clients.public_links', AccessLevel::WRITE],
        ['POST', '#^/api/projects$#', 'projects.create', AccessLevel::WRITE],
        ['DELETE', '#^/api/projects/[0-9]+$#', 'projects.archive', AccessLevel::WRITE],
        ['*', '#^/api/projects/[0-9]+/(archive|restore)$#', 'projects.archive', AccessLevel::WRITE],
        ['GET', '#^/api/projects(/|$)#', 'projects', AccessLevel::READ],
        ['*', '#^/api/projects(/|$)#', 'projects', AccessLevel::WRITE],

        ['*', '#^/api/bank-transactions/[0-9]+/match(?:-document)?(/|$)#', 'bank.match', AccessLevel::WRITE],
        ['POST', '#^/api/bank-transactions/match-document-batch$#D', 'bank.match', AccessLevel::WRITE],
        // Zálohy z plateb: náhled i provedení jen s právem párovat; právo založit a vystavit
        // fakturu ověřuje akce (AdvancesFromPaymentsAction::denied).
        ['*', '#^/api/bank-statements/[0-9]+/advances-from-payments$#D', 'bank.match', AccessLevel::WRITE],
        ['POST', '#^/api/bank-transactions/[0-9]+/unmatch$#', 'bank', AccessLevel::WRITE],
        ['POST', '#^/api/bank-transactions/[0-9]+/(ignore|unignore)$#', 'bank.ignore', AccessLevel::WRITE],
        ['PUT', '#^/api/bank-transactions/[0-9]+/original-amount$#D', 'bank.match', AccessLevel::WRITE],
        ['GET', '#^/api/bank-match-suggestions$#D', 'bank', AccessLevel::READ],
        ['*', '#^/api/bank-match-suggestions/[0-9]+/(accept|reject)$#', 'bank.match', AccessLevel::WRITE],
        ['POST', '#^/api/bank-transactions/[0-9]+/post$#', 'bank.post', AccessLevel::WRITE],
        ['GET', '#^/api/bank-transactions/[0-9]+/posting-preview$#', 'bank.post', AccessLevel::WRITE],
        ['POST', '#^/api/bank-transactions/[0-9]+/ai-suggest$#', 'bank.post', AccessLevel::WRITE],
        ['GET', '#^/api/bank-ai-suggestion-availability$#', 'bank.post', AccessLevel::WRITE],
        ['GET', '#^/api/purchase-ai-suggestion-availability$#', 'accounting', AccessLevel::WRITE],
        ['POST', '#^/api/bank-transactions/[0-9]+/unpost$#', 'bank.unpost', AccessLevel::WRITE],

        // Průřezová fronta podání (datová schránka i EPO). Oprávnění je stejné
        // jako u trezoru certifikátů: kdo smí spravovat podpisové prostředky,
        // smí i odesílat podání — a naopak nikdo jiný.
        // `defect-notices` = výzvy k odstranění vad podle § 74 daňového řádu.
        // Patří sem, protože se týkají osudu odeslaného podání, ne mzdové agendy.
        // `gateway` = návrat z odesílací brány ISDS. Je to sice „callback"
        // adresa, kterou zná ISDS, ale VEŘEJNÁ NENÍ: `appToken` z přesměrování
        // slouží jen k dohledání rozpracovaného podání a o oprávnění rozhoduje
        // přihlášená relace. Proto stejné právo jako zbytek fronty — odeslání
        // datové zprávy je právní úkon a nesmí ho vyvolat kdokoliv s odkazem.
        ['*', '#^/api/submissions/isds/access(/|$)#', 'settings.signing', AccessLevel::WRITE],
        ['GET', '#^/api/submissions/(outbox|inbox|recipients|receipts|defect-notices|gateway)(/|$)#', 'settings.signing', AccessLevel::READ],
        ['*', '#^/api/submissions/(outbox|inbox|recipients|receipts|defect-notices|gateway)(/|$)#', 'settings.signing', AccessLevel::WRITE],

        // Retence a výmaz. Dvě různá práva ZÁMĚRNĚ: nastavit lhůtu nebo zadržet
        // výmaz je správa evidence, kdežto schválit a provést výmaz je nevratný
        // zásah do osobních údajů. Kdo lhůty spravuje, nemusí být tentýž člověk,
        // který odklepne, že se data smažou.
        //
        // Konkrétní pravidla musí předcházet obecnému `/api/payroll/*` fallbacku
        // i pravidlu na `/people`, jinak by `retention` spadlo do modulového práva.
        ['GET', '#^/api/payroll/retention(/(assessment|holds))?$#', 'payroll.retention', AccessLevel::READ],
        ['GET', '#^/api/payroll/insolvency(?:/|$)#', 'payroll.insolvency', AccessLevel::READ],
        ['*', '#^/api/payroll/insolvency(?:/|$)#', 'payroll.insolvency', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/enforcement/cooperation/(candidates|requests/[0-9]+)$#', 'payroll.enforcement.cooperation', AccessLevel::READ],
        ['*', '#^/api/payroll/enforcement/cooperation(/|$)#', 'payroll.enforcement.cooperation', AccessLevel::WRITE],
        ['*', '#^/api/payroll/retention/(holds(/[0-9]+)?|policies/[a-z_]+)$#', 'payroll.retention', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/retention/erasure(/[0-9]+)?$#', 'payroll.erasure', AccessLevel::READ],
        ['POST', '#^/api/payroll/retention/erasure(/[0-9]+/(approve|reject|execute|revoke))?$#', 'payroll.erasure', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/people$#', 'payroll', AccessLevel::READ],
        ['POST', '#^/api/payroll/people$#', 'payroll.person.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/people/[0-9]+$#', 'payroll', AccessLevel::READ],
        // Smazání omylem založené osoby je opak jejího založení, ne přísnější úkon —
        // stejné právo jako POST /people. Před skutečnými pohyby chrání blokátory
        // v `PayrollEmployeeDeletionRepository`, ne zvláštní oprávnění.
        ['DELETE', '#^/api/payroll/people/[0-9]+$#', 'payroll.person.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/people/[0-9]+/profile$#', 'payroll', AccessLevel::READ],
        ['*', '#^/api/payroll/people/[0-9]+/profile$#', 'payroll.person.write', AccessLevel::WRITE],
        // Výplatní pravidlo je součást osobní karty (stejná rodina jako výplatní
        // účty a jejich ověření níže), proto `payroll.person.write` na zápis
        // a obecné `payroll` na čtení.
        ['GET', '#^/api/payroll/people/[0-9]+/payout-rules$#', 'payroll', AccessLevel::READ],
        ['*', '#^/api/payroll/people/[0-9]+/payout-rules(/(apply-defaults|[0-9]+))?$#', 'payroll.person.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/people/[0-9]+/dependants$#', 'payroll', AccessLevel::READ],
        ['*', '#^/api/payroll/people/[0-9]+/dependants(/[0-9]+(/claims(/[0-9]+)?)?)?$#', 'payroll.person.write', AccessLevel::WRITE],
        // Zákonná evidence osoby (prohlášení k dani, daňová rezidence, sociální
        // a zdravotní příslušnost, sleva pracujícího důchodce). Jsou to právní
        // skutečnosti vedené na OSOBĚ, ne na pracovním vztahu — jedna osoba jich
        // může mít víc a evidence platí napříč. Proto stejné právo jako profil
        // a vyživované osoby, ne `payroll.employment.write`.
        ['GET', '#^/api/payroll/people/[0-9]+/statutory-evidence$#', 'payroll', AccessLevel::READ],
        ['PUT', '#^/api/payroll/people/[0-9]+/statutory-evidence$#', 'payroll.person.write', AccessLevel::WRITE],
        // Sdělení zdravotní pojišťovny zaměstnancem a potvrzení zaměstnavatele
        // (§ 12 písm. b) zákona č. 48/1997 Sb.) - věta historie pojišťovny osoby.
        ['GET', '#^/api/payroll/people/[0-9]+/health-insurer-notices(/[0-9]+/confirmation)?$#', 'payroll', AccessLevel::READ],
        ['PUT', '#^/api/payroll/people/[0-9]+/health-insurer-notices/[0-9]+$#', 'payroll.person.write', AccessLevel::WRITE],
        // Hromadné doplnění výchozí evidence — tentýž zápis jako PUT výše, jen
        // pro víc osob. Náhled je POST (tělo se seznamem osob) a vypisuje osobní
        // údaje celé firmy, proto stejné právo jako zápis.
        ['POST', '#^/api/payroll/statutory-evidence/bulk-defaults/(preview|apply)$#', 'payroll.person.write', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/statutory-evidence/health-insurer-bulk/(preview|apply)$#', 'payroll.person.write', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/statutory-evidence/declaration-signed-bulk/(preview|apply)$#', 'payroll.person.write', AccessLevel::WRITE],
        // Hromadné doplnění pracoviště — tentýž zápis jako oprava podmínek na
        // kartě vztahu, jen pro víc vztahů. Náhled je POST se seznamem vztahů.
        ['POST', '#^/api/payroll/employments/workplace-bulk/(preview|apply)$#', 'payroll.employment.write', AccessLevel::WRITE],
        // Hromadná úprava podmínek — tatáž oprava platné verze jako na kartě vztahu.
        ['POST', '#^/api/payroll/employments/terms-bulk/(preview|apply)$#', 'payroll.employment.write', AccessLevel::WRITE],
        // Hromadné ukončení a archivace — tentýž přechod stavu jako na kartě vztahu.
        ['POST', '#^/api/payroll/employments/bulk-closure/(preview|apply)$#', 'payroll.employment.write', AccessLevel::WRITE],
        // Počáteční stavy kumulací: zápis je táž operace jako PUT
        // /people/{id}/statutory-openings, jen za víc osob naráz (soubor za celou
        // firmu). Vzorový soubor je prázdná šablona bez dat, tedy jen čtení.
        ['GET', '#^/api/payroll/statutory-openings/import/template$#', 'payroll', AccessLevel::READ],
        ['POST', '#^/api/payroll/statutory-openings/import/(preview|apply)$#', 'payroll.employment.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/people/[0-9]+/foreign-permits$#', 'payroll', AccessLevel::READ],
        ['POST', '#^/api/payroll/people/[0-9]+/foreign-permits$#', 'payroll.person.write', AccessLevel::WRITE],
        // Personální spis (pracovní smlouvy, poznámky personalisty) má vlastní
        // právo: jsou to soukromá data, která nemusí vidět každý mzdový účetní.
        ['GET', '#^/api/payroll/people/[0-9]+/personnel-file(/documents/[0-9]+/content)?$#', 'payroll.personnel', AccessLevel::READ],
        ['*', '#^/api/payroll/people/[0-9]+/personnel-file/(documents|notes)(/[0-9]+)?$#', 'payroll.personnel', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/people/[0-9]+/taxable-income-requests$#', 'payroll', AccessLevel::READ],
        ['POST', '#^/api/payroll/people/[0-9]+/taxable-income-requests$#', 'payroll.person.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/people/[0-9]+/pension-requests$#', 'payroll', AccessLevel::READ],
        ['POST', '#^/api/payroll/people/[0-9]+/pension-requests$#', 'payroll.person.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/people/[0-9]+/pension-requests/[0-9]+/certificate$#', 'payroll', AccessLevel::READ],
        ['PUT', '#^/api/payroll/people/[0-9]+/quick-edit$#', 'payroll.person.write', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/people/[0-9]+/sensitive-reveal$#', 'payroll.person.read_sensitive', AccessLevel::READ],
        ['POST', '#^/api/payroll/taxpayer-declarations/(preview|pdf|zip)$#', 'payroll.person.read_sensitive', AccessLevel::READ],
        ['POST', '#^/api/payroll/people/[0-9]+/employments$#', 'payroll.employment.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/employments/remuneration-options$#', 'payroll', AccessLevel::READ],
        ['GET', '#^/api/payroll/agreement-templates$#', 'payroll', AccessLevel::READ],
        ['POST', '#^/api/payroll/agreement-templates$#', 'payroll.employment.write', AccessLevel::WRITE],
        ['PUT', '#^/api/payroll/agreement-templates/[0-9]+$#', 'payroll.employment.write', AccessLevel::WRITE],
        ['DELETE', '#^/api/payroll/agreement-templates/[0-9]+$#', 'payroll.employment.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/jmhz/employment-evidence-options$#', 'payroll', AccessLevel::READ],
        ['GET', '#^/api/payroll/jmhz/municipalities$#', 'payroll', AccessLevel::READ],
        ['GET', '#^/api/payroll/jmhz/identities/[0-9]+$#', 'payroll', AccessLevel::READ],
        ['PUT', '#^/api/payroll/jmhz/identities/[0-9]+$#', 'payroll.employment.write', AccessLevel::WRITE],
        // Odkrytí plné hodnoty identifikátorů — táž třída operace jako
        // `sensitive-reveal` u osoby, tedy jemné právo, ne `payroll.employment.write`.
        ['POST', '#^/api/payroll/jmhz/identities/[0-9]+/reveal$#', 'payroll.person.read_sensitive', AccessLevel::READ],
        // Klasifikace zaměstnání ČSÚ je veřejná referenční data, ne data nájemce —
        // stejná úroveň jako sousední našeptávač obcí.
        ['GET', '#^/api/payroll/cz-isco$#', 'payroll', AccessLevel::READ],
        // Rozcestník karty zaměstnance. Vstupní branou je obecné `payroll` (kdo smí
        // na kartu, smí vidět, že agendy existují); citlivější agendy uvnitř si
        // PayrollEmploymentAgendaSummaryAction filtruje po jedné vlastním právem.
        ['GET', '#^/api/payroll/employments/[0-9]+/agenda-summary$#', 'payroll', AccessLevel::READ],
        ['*', '#^/api/payroll/employments/[0-9]+/(terms|transitions/[a-z_]+|checklist/[a-z0-9_]+|start-confirmation|actual-start)$#', 'payroll.employment.write', AccessLevel::WRITE],
        // Odložený příjem (JMHZ scénář 8): čtení jako karta vztahu, zápis jako
        // podmínky vztahu.
        ['GET', '#^/api/payroll/employments/[0-9]+/deferred-income$#', 'payroll', AccessLevel::READ],
        ['*', '#^/api/payroll/employments/[0-9]+/deferred-income/[0-9]{4}-[0-9]{2}$#', 'payroll.employment.write', AccessLevel::WRITE],
        // Totéž právo jako založení vztahu (POST /people/{id}/employments výše).
        ['DELETE', '#^/api/payroll/employments/[0-9]+$#', 'payroll.employment.write', AccessLevel::WRITE],
        // Oprava druhu vztahu je oprava jeho založení, proto totéž právo.
        ['PATCH', '#^/api/payroll/employments/[0-9]+/relation-type$#', 'payroll.employment.write', AccessLevel::WRITE],
        // Společník u výkonu funkce mění zaúčtování odměny, ne založení vztahu,
        // ale je to údaj vztahu, proto totéž právo.
        ['PATCH', '#^/api/payroll/employments/[0-9]+/statutory-partner$#', 'payroll.employment.write', AccessLevel::WRITE],
        // Sloučení je oprava založení dvou vztahů a končí smazáním jednoho z nich.
        ['POST', '#^/api/payroll/employments/[0-9]+/merge-into$#', 'payroll.employment.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/time/month$#', 'payroll', AccessLevel::READ],
        ['GET', '#^/api/payroll/time/history$#', 'payroll', AccessLevel::READ],
        ['GET', '#^/api/payroll/time/calendars/[0-9]+/draft$#', 'payroll.time.write', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/time/absences/(batch-approval(?:/preview)?|sickness-window-carried/batch)$#', 'payroll.time.write', AccessLevel::WRITE],
        ['*', '#^/api/payroll/time/calendars/[0-9]+$#', 'payroll.time.write', AccessLevel::WRITE],
        ['*', '#^/api/payroll/time/(shifts|entries(?:/batch)?|imports(?:/preview)?)$#', 'payroll.time.write', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/time/months/[0-9]{4}-[0-9]{2}/unpublish-shifts$#', 'payroll.time.write', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/time/months/[0-9]{4}-[0-9]{2}/approve$#', 'payroll.approve', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/time/months/[0-9]{4}-[0-9]{2}/manual-summary$#', 'payroll.time.write', AccessLevel::WRITE],
        ['*', '#^/api/payroll/time/months/[0-9]{4}-[0-9]{2}/imported-hours/[0-9]+/convert$#', 'payroll.time.write', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/time/months/[0-9]{4}-[0-9]{2}/work-source$#', 'payroll.time.write', AccessLevel::WRITE],
        // Ruší i mzdové vstupy z importu; akce navíc vyžaduje payroll.inputs.write.
        ['POST', '#^/api/payroll/time/months/[0-9]{4}-[0-9]{2}/switch-to-entries$#', 'payroll.time.write', AccessLevel::WRITE],
        // Hromadné schválení měsíců z dávky importu docházky — totéž právo jako
        // schválení měsíce po jednom. Musí stát před obecným `/payroll/time(/|$)`.
        ['POST', '#^/api/payroll/time/imports/attendance/[0-9]+/apply$#', 'payroll.approve', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/time/imports/attendance/[0-9]+/adopt-hourly-agreement-hours$#', 'payroll.time.write', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/time/months/[0-9]{4}-[0-9]{2}/reopen$#', 'payroll.reopen', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/year-close/[0-9]{4}$#', 'payroll', AccessLevel::READ],
        ['POST', '#^/api/payroll/year-close/[0-9]{4}/close$#', 'payroll.approve', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/year-close/[0-9]{4}/reopen$#', 'payroll.reopen', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/reports/annual/[0-9]{4}$#', 'payroll.reports', AccessLevel::READ],
        ['GET', '#^/api/payroll/reports/dimension-costs/[0-9]{4}$#', 'payroll.reports', AccessLevel::READ],
        ['GET', '#^/api/payroll/reports/posting-detail(?:/export\.(?:xlsx|csv))?$#', 'payroll.reports', AccessLevel::READ],
        // Kontrola přepočtu proti mzdám převzatým z původního systému — čtení
        // mzdových dat osob, tedy stejné právo jako ostatní mzdové sestavy.
        ['GET', '#^/api/payroll/reports/migration-reconciliation/[0-9]{4}$#', 'payroll.reports', AccessLevel::READ],
        // Převzaté mzdy roku přechodu. Čtení je mzdová sestava; import zapisuje
        // mzdová data osoby, takže nese totéž právo jako počáteční stavy kumulací.
        ['GET', '#^/api/payroll/takeover-wages/import/template$#', 'payroll.reports', AccessLevel::READ],
        ['POST', '#^/api/payroll/takeover-wages/import/(preview|apply)$#', 'payroll.employment.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/takeover-wages/[0-9]{4}$#', 'payroll.reports', AccessLevel::READ],
        ['GET', '#^/api/payroll/takeover-wages/[0-9]{4}/people/[0-9]+$#', 'payroll.reports', AccessLevel::READ],
        ['GET', '#^/api/payroll/takeover-wages/[0-9]{4}/check$#', 'payroll.reports', AccessLevel::READ],
        ['GET', '#^/api/payroll/takeover-wages/[0-9]{4}/manual/[0-9]+$#', 'payroll.reports', AccessLevel::READ],
        ['GET', '#^/api/payroll/takeover-wages/[0-9]{4}/manual/[0-9]+/filed-forms$#', 'payroll.reports', AccessLevel::READ],
        ['PUT', '#^/api/payroll/takeover-wages/[0-9]{4}/manual/[0-9]+$#', 'payroll.employment.write', AccessLevel::WRITE],
        // Žádosti o daňový bonus (§ 35d odst. 5 a 9). Náhled je mzdová sestava;
        // stažení XML navíc prochází `reports.export` kontrolou v Action, protože
        // vzniklý soubor je EPO podání a archivuje se mezi ostatní.
        ['GET', '#^/api/payroll/reports/tax-bonus-request(/preview)?$#', 'payroll.reports', AccessLevel::READ],
        // Roční vyúčtování zálohové (DPZVD6) a srážkové daně (DPSVD2) —
        // stejné dělení jako u žádostí: náhled je sestava, stažení je podání.
        ['GET', '#^/api/payroll/reports/tax-statement(/preview)?$#', 'payroll.reports', AccessLevel::READ],
        ['GET', '#^/api/payroll/settings/offices/[0-9]+/registrations$#', 'payroll.settings', AccessLevel::READ],
        ['POST', '#^/api/payroll/settings/offices/[0-9]+/registrations$#', 'payroll.settings', AccessLevel::WRITE],
        ['DELETE', '#^/api/payroll/settings/offices/[0-9]+/registrations/[0-9]+$#', 'payroll.settings', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/periods/[0-9]{4}-[0-9]{2}/ownership/release-payroll$#', 'payroll.reopen', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/settings/accident-insurance-rates$#', 'payroll.settings', AccessLevel::READ],
        ['POST', '#^/api/payroll/settings/accident-insurance-rates$#', 'payroll.settings', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/settings/accident-insurance-rate-schedule$#', 'payroll.settings', AccessLevel::READ],
        ['GET', '#^/api/payroll/runs$#', 'payroll', AccessLevel::READ],
        ['GET', '#^/api/payroll/month-guide$#', 'payroll', AccessLevel::READ],
        // Převzatý mzdový běh (PAM-17/PAM-18). Stavět a rušit ho smí tentýž,
        // kdo zakládá běžný běh — je to práce se vstupy roku přechodu, ne
        // výpočet ani schválení, kterým převzatý běh vůbec neprochází.
        ['GET', '#^/api/payroll/runs/takeover/[0-9]{4}$#', 'payroll', AccessLevel::READ],
        ['POST', '#^/api/payroll/runs/takeover$#', 'payroll.inputs.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/runs/[0-9]+/takeover$#', 'payroll', AccessLevel::READ],
        ['POST', '#^/api/payroll/runs/[0-9]+/takeover/discard$#', 'payroll.inputs.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/runs/[0-9]+/history$#', 'payroll', AccessLevel::READ],
        ['GET', '#^/api/payroll/operational-health$#', 'payroll', AccessLevel::READ],
        ['GET', '#^/api/payroll/operational-reconciliation(?:/issues/[0-9]+)?$#', 'payroll', AccessLevel::READ],
        ['POST', '#^/api/payroll/operational-reconciliation/sweep$#', 'payroll', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/runs/[0-9]+$#', 'payroll', AccessLevel::READ],
        ['GET', '#^/api/payroll/runs/[0-9]+/employment-repair$#', 'payroll.reopen', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/runs/[0-9]+/employment-repair/(release|recalculate|discard)$#', 'payroll.reopen', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/runs/[0-9]+/component-summary$#', 'payroll', AccessLevel::READ],
        ['GET', '#^/api/payroll/runs/[0-9]+/people(/[0-9]+)?$#', 'payroll', AccessLevel::READ],
        ['POST', '#^/api/payroll/runs$#', 'payroll.inputs.write', AccessLevel::WRITE],
        ['DELETE', '#^/api/payroll/runs/[0-9]+$#', 'payroll.inputs.write', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/runs/[0-9]+/commands/calculate$#', 'payroll.calculate', AccessLevel::WRITE],
        // Sloučené uzamčení vstupů a výpočet; akce sama vynucuje navíc
        // `payroll.inputs.write`, protože zamyká vstupy.
        ['POST', '#^/api/payroll/runs/[0-9]+/commands/lock_and_calculate$#', 'payroll.calculate', AccessLevel::WRITE],
        // Obnova podkladů otevřené revize — přepočet nad novým snímkem. Akce
        // vynucuje navíc `payroll.inputs.write` (zamyká nově schválené vstupy).
        ['POST', '#^/api/payroll/runs/[0-9]+/commands/refresh_inputs$#', 'payroll.calculate', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/runs/[0-9]+/commands/(review|request_correction|withdraw_correction|discard_correction)$#', 'payroll.review', AccessLevel::WRITE],
        // Změna data výplaty u běhu se snímkem je nová revize jako obnova
        // podkladů; akce vynucuje navíc `payroll.inputs.write`.
        ['POST', '#^/api/payroll/runs/[0-9]+/commands/change_payment_date$#', 'payroll.calculate', AccessLevel::WRITE],
        // Vyřazení osoby z běhu má váhu výjimky u kontroly; akce vynucuje
        // navíc `payroll.inputs.write` (nová revize zamyká vstupy).
        ['POST', '#^/api/payroll/runs/[0-9]+/commands/(exclude_employee|include_employee)$#', 'payroll.approve', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/runs/[0-9]+/commands/approve$#', 'payroll.approve', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/runs/[0-9]+/commands/reopen$#', 'payroll.reopen', AccessLevel::WRITE],
        // Zaúčtování a platební příkazy běhu nesmí spadnout pod catch-all
        // `payroll.inputs.write` — to je právo na zápis mzdových vstupů, ne na
        // účetní zápis v hlavní knize ani na platební ledger.
        ['POST', '#^/api/payroll/runs/[0-9]+/commands/post$#', 'payroll.post', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/runs/[0-9]+/commands/(prepare_payments|mark_paid)$#', 'payroll.payments', AccessLevel::WRITE],
        // `close` pečetí běh (stejná váha jako `approve`), `cancel` ho nevratně
        // zneplatní (stejná váha jako `reopen`). Catch-all `payroll.inputs.write`
        // je na obojí slabý — je to právo na zápis mzdových vstupů.
        // Rezervace období: čtení pod obecné `payroll`, uvolnění legacy claimu
        // pod `payroll.reopen` — je to zásah do už zabraného období, ne zápis
        // mzdového vstupu.
        ['GET', '#^/api/payroll/periods/[0-9]{4}-[0-9]{2}/ownership$#', 'payroll', AccessLevel::READ],
        ['POST', '#^/api/payroll/periods/[0-9]{4}-[0-9]{2}/ownership/release-legacy$#', 'payroll.reopen', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/periods/[0-9]{4}-[0-9]{2}/legacy-recapitulation$#', 'payroll', AccessLevel::READ],
        // Převzetí měsíce od ruční rekapitulace stornuje účetní zápis a odloží
        // mzdový list — je to zásah do už zaúčtovaného období, ne nastavení.
        // Proto totéž právo jako znovuotevření běhu, ne `payroll.settings`.
        ['POST', '#^/api/payroll/periods/[0-9]{4}-[0-9]{2}/legacy-recapitulation/hand-over$#', 'payroll.reopen', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/runs/[0-9]+/commands/close$#', 'payroll.approve', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/runs/[0-9]+/commands/cancel$#', 'payroll.reopen', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/runs/[0-9]+/commands/[a-z_]+$#', 'payroll.inputs.write', AccessLevel::WRITE],
        // Schválení a odvolání výjimky u validace běhu je věcně část schválení
        // mzdy („vím o vadě a přesto se vyplácí"), proto `payroll.approve`.
        ['POST', '#^/api/payroll/runs/[0-9]+/validations/[0-9]+/override$#', 'payroll.approve', AccessLevel::WRITE],
        ['DELETE', '#^/api/payroll/runs/[0-9]+/validations/[0-9]+/override$#', 'payroll.approve', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/runs/[0-9]+/validations/override-bulk$#', 'payroll.approve', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/payments/liabilities$#', 'payroll.payments', AccessLevel::READ],
        ['GET', '#^/api/payroll/payments/(payer-options|batches|reconciliation)$#', 'payroll.payments', AccessLevel::READ],
        // Nabídka pickeru je týž obsah jako `reconciliation`, jen zúžený —
        // samostatné právo by zamklo hledání a nechalo otevřený celý seznam.
        ['GET', '#^/api/payroll/payments/reconciliation/options$#', 'payroll.payments', AccessLevel::READ],
        ['POST', '#^/api/payroll/payments/batches$#', 'payroll.payments', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/payments/batches/[0-9]+/bank-submission(/items)?$#', 'payroll.payments', AccessLevel::READ],
        ['POST', '#^/api/payroll/payments/batches/[0-9]+/bank-submission(/sign|/refresh)?$#', 'payroll.payments', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/payments/reconciliation/(matches|reversals|incoming-refunds|incoming-refund-reversals|recognize)$#', 'payroll.payments', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/payments/liabilities/[0-9]+/settlement-signal$#', 'payroll.payments', AccessLevel::WRITE],
        ['DELETE', '#^/api/payroll/payments/liabilities/[0-9]+/settlement-signal$#', 'payroll.payments', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/payments/batches/[0-9]+/exports$#', 'payroll.payments', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/payments/batches/[0-9]+/(discard|reschedule|cash-payout)$#', 'payroll.payments', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/payments/exports/[0-9]+/download-grants$#', 'payroll.payments', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/payments/exports/download$#', 'payroll.payments', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/revisions/[0-9]+/payments/(?:liabilities|net-wage-liabilities)$#', 'payroll.payments', AccessLevel::WRITE],
        // MZ-18-W07 — reconciliation je read-only, gatovaná stejným právem jako zaúčtování mezd.
        ['GET', '#^/api/payroll/posting/reconciliation$#', 'payroll.post', AccessLevel::READ],
        ['POST', '#^/api/payroll/people/[0-9]+/accounts/[0-9]+/verify$#', 'payroll.person.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/regzel/(?:profile|snapshots(?:/[0-9]+/xml)?)$#', 'payroll.submissions', AccessLevel::READ],
        ['*', '#^/api/payroll/submissions/regzel/(?:profile|prepare)$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/overview$#', 'payroll.submissions', AccessLevel::READ],
        // Fronta odchozích podání. Zobrazení je čtení, odeslání zápis —
        // stejné právo jako u odesílacích obrazovek jednotlivých agend,
        // protože jde o tutéž operaci, jen spuštěnou odjinud.
        ['GET', '#^/api/payroll/submissions/queue$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/queue/[0-9]+/dispatch$#', 'payroll.submissions', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/submissions/queue/dispatch$#', 'payroll.submissions', AccessLevel::WRITE],
        // Detekce změn zakládá povinnosti s běžící lhůtou → zápis.
        ['POST', '#^/api/payroll/submissions/queue/detect-changes$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/deadlines$#', 'payroll.submissions', AccessLevel::READ],
        ['GET', '#^/api/payroll/deadlines/(groups|items)$#', 'payroll.submissions', AccessLevel::READ],
        // Hromadné odškrtnutí checklistu z přehledu termínů — totéž právo jako
        // odškrtnutí jedné položky na kartě vztahu (`checklist/{item_key}` výše).
        ['POST', '#^/api/payroll/deadlines/checklist/complete$#', 'payroll.employment.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/statutory-obligations$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/statutory-obligations/evidence$#', 'payroll.submissions', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/submissions/isds-gateway/(?:outbox/[0-9]+|callback)$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/inbox$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/inbox/[0-9]+/(?:acknowledge|snooze)$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/jmhz-employer-annual-evidence/[0-9]{4}$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/jmhz-employer-annual-evidence/[0-9]{4}$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/jmhz-pvpoj/[0-9]+(?:/download)?$#', 'payroll.submissions', AccessLevel::READ],
        ['GET', '#^/api/payroll/submissions/jmhz-ordinary-evidence/[0-9]+$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/jmhz-ordinary-evidence/[0-9]+/[0-9]+$#', 'payroll.submissions', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/submissions/jmhz-preparation/[0-9]+$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/jmhz-xml-dry-run/[0-9]+$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/jmhz-freeze/[0-9]+$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/jmhz-deferrals$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/jmhz-deferrals$#', 'payroll.submissions', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/submissions/jmhz-deferrals/[0-9]+/(?:revoke|complete)$#', 'payroll.submissions', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/submissions/jmhz-deferrals/(?:bulk|carry-over|complete-all)$#', 'payroll.submissions', AccessLevel::WRITE],
        // Evidenční list důchodového pojištění je podání jako každé jiné:
        // náhled READ, příprava WRITE. Odeslání tudy nevede.
        ['GET', '#^/api/payroll/submissions/eldp$#', 'payroll.submissions', AccessLevel::READ],
        ['GET', '#^/api/payroll/submissions/eldp/copy$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/eldp$#', 'payroll.submissions', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/submissions/eldp/[0-9]+/manual-completion$#', 'payroll.submissions', AccessLevel::WRITE],
        // Registrace zaměstnance je podání jako každé jiné, proto stejné právo
        // jako zbytek `/submissions/*`: náhled READ, zmrazení WRITE. Vlastní
        // právo by rozdělilo jednu roli („kdo podává za firmu") na dvě, které
        // by se v praxi vždy přidělovaly společně.
        ['GET', '#^/api/payroll/submissions/registration/[0-9]+/a1-profile$#', 'payroll.submissions', AccessLevel::READ],
        ['PUT', '#^/api/payroll/submissions/registration/[0-9]+/a1-profile$#', 'payroll.submissions', AccessLevel::WRITE],
        // Kontrola úplnosti profilu. Vlastní pravidlo, protože vzor výš končí
        // na `a1-profile$` — bez něj by kontrola spadla do obecného `payroll`
        // a byla by dostupná i tomu, kdo na podání právo nemá.
        ['POST', '#^/api/payroll/submissions/registration/[0-9]+/a1-profile/check$#', 'payroll.submissions', AccessLevel::WRITE],
        // Zápis hodnoty z formuláře A1 zpátky do kmenových dat. Mění evidenci
        // osoby a pracovního vztahu, ne podání — proto TOTÉŽ právo jako
        // editace karty osoby. Kdo smí podávat, ale kartu osoby editovat ne,
        // by tudy jinak obešel omezení, které na kartě platí.
        ['POST', '#^/api/payroll/submissions/registration/[0-9]+/a1-profile/master-data$#', 'payroll.person.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/registration/[0-9]+$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/registration/[0-9]+$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/registration/[0-9]+/current$#', 'payroll.submissions', AccessLevel::READ],
        ['GET', '#^/api/payroll/submissions/registration/[0-9]+/events$#', 'payroll.submissions', AccessLevel::READ],
        ['GET', '#^/api/payroll/submissions/registration/[0-9]+/a2-evidence-candidates$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/registration/[0-9]+/events$#', 'payroll.submissions', AccessLevel::WRITE],
        // Detekce změn hlásitelných do registru pojištěnců je WRITE i u prostého
        // přepočtu: zakládá návrhy povinností s běžící osmidenní lhůtou.
        ['POST', '#^/api/payroll/submissions/registration/[0-9]+/changes$#', 'payroll.submissions', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/submissions/registration/[0-9]+/changes/[0-9]+/file$#', 'payroll.submissions', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/submissions/registration/[0-9]+/changes/[0-9]+/dismiss$#', 'payroll.submissions', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/submissions/registration-transport/[0-9]+$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/registration-transport/[0-9]+$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/registration-transport/[0-9]+/poll$#', 'payroll.submissions', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/submissions/registration-transport/[0-9]+/close$#', 'payroll.submissions', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/submissions/cssz-form-transport/[0-9]+$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/cssz-form-transport/[0-9]+$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/cssz-form-transport/[0-9]+/poll$#', 'payroll.submissions', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/submissions/cssz-form-transport/[0-9]+/close$#', 'payroll.submissions', AccessLevel::WRITE],
        // Záměr uplatňovat slevu na pojistném (OZUSPOJ). Zápis výsledku od ČSSZ
        // je WRITE stejně jako příprava podání — mění doloženost nároku, tedy
        // i výši odvedeného pojistného.
        ['GET', '#^/api/payroll/submissions/discount-intents$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/discount-intents$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/discount-intents/[0-9]+/preview$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/discount-intents/[0-9]+/(?:prepare|end|receipt|employee-informed)$#', 'payroll.submissions', AccessLevel::WRITE],
        // Případy dávek nemocenského pojištění (NEMPRI, HZUPN). `preview` je
        // READ, ale nese celý obsah datové věty včetně rodného čísla a údajů
        // o exekuci — proto stejné oprávnění jako zbytek podání, ne obecné
        // čtení mzdových dat.
        ['GET', '#^/api/payroll/submissions/sickness-cases$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/sickness-cases$#', 'payroll.submissions', AccessLevel::WRITE],
        ['PUT', '#^/api/payroll/submissions/sickness-cases/[0-9]+$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/sickness-cases/[0-9]+/preview$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/sickness-cases/[0-9]+/(?:prepare|receipt|dispatch)$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/signing-profile$#', 'payroll.submissions', AccessLevel::READ],
        ['*', '#^/api/payroll/submissions/signing-profile$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/jmhz-transport$#', 'payroll.submissions', AccessLevel::READ],
        ['GET', '#^/api/payroll/submissions/jmhz-transport/[0-9]+$#', 'payroll.submissions', AccessLevel::READ],
        ['GET', '#^/api/payroll/submissions/jmhz-transport/[0-9]+/protocol$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/jmhz-transport/[0-9]+/close$#', 'payroll.submissions', AccessLevel::WRITE],
        // Znovu ověření uloženého protokolu má stejné právo jako „Zjistit
        // stav" (GET výše): obojí vede k `remote_status` jen přes ověřený podpis.
        ['POST', '#^/api/payroll/submissions/[0-9]+/jmhz-protocol-reverify$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/[0-9]+/jmhz-transport$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/[0-9]+/jmhz-cancel-components$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/[0-9]+/jmhz-content-correction-preparations$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/[0-9]+/jmhz-content-correction$#', 'payroll.submissions', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/submissions/[0-9]+/jmhz-content-correction$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/jmhz-post20/[0-9]+$#', 'payroll.submissions', AccessLevel::READ],
        ['GET', '#^/api/payroll/submissions/[0-9]+/jmhz-zero-amendment$#', 'payroll.submissions', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/submissions/[0-9]+/jmhz-zero-amendment$#', 'payroll.submissions', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/submissions/[0-9]+/jmhz-cancel(?:-components)?$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/jmhz-protocol-import$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/jmhz-protocol-import$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/jmhz-external$#', 'payroll.submissions', AccessLevel::READ],
        ['DELETE', '#^/api/payroll/submissions/jmhz-external/[0-9]+$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/jmhz-external-roots$#', 'payroll.submissions', AccessLevel::READ],
        ['GET', '#^/api/payroll/submissions/jmhz-external-roots/candidates$#', 'payroll.submissions', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/submissions/jmhz-external-roots$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/[0-9]+$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/[0-9]+/artifacts/[0-9]+/download-grant$#', 'payroll.submissions', AccessLevel::READ],
        ['GET', '#^/api/payroll/submissions/[0-9]+/artifacts/[0-9]+/download$#', 'payroll.submissions', AccessLevel::READ],
        ['GET', '#^/api/payroll/submissions/health-overviews/[0-9]+(?:/[0-9]{3}/download)?$#', 'payroll.submissions', AccessLevel::READ],
        ['GET', '#^/api/payroll/submissions/health-notifications/capability$#', 'payroll.submissions', AccessLevel::READ],
        ['GET', '#^/api/payroll/submissions/health-notifications/duties$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/health-notifications/duties/obligations$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/submissions/health-notifications/duties/[0-9]+$#', 'payroll.submissions', AccessLevel::READ],
        ['POST', '#^/api/payroll/submissions/health-notifications/duties/[0-9]+/obligations$#', 'payroll.submissions', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/submissions/health-notifications/payment-overview/[0-9]+/[0-9]{3}/prepare$#', 'payroll.submissions', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/settings/policies(?:/[0-9]+)?$#', 'payroll.settings', AccessLevel::READ],
        ['POST', '#^/api/payroll/settings/policies$#', 'payroll.settings', AccessLevel::WRITE],
        ['PUT', '#^/api/payroll/settings/policies/[0-9]+$#', 'payroll.settings', AccessLevel::WRITE],
        // Totéž právo jako založení verze — smazání omylem založené budoucí verze
        // je opak jejího založení, ne přísnější úkon.
        ['DELETE', '#^/api/payroll/settings/policies/[0-9]+$#', 'payroll.settings', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/setup-check$#', 'payroll.settings', AccessLevel::READ],
        ['GET', '#^/api/payroll/documents$#', 'payroll.documents', AccessLevel::READ],
        ['GET', '#^/api/payroll/documents/annual$#', 'payroll.documents', AccessLevel::READ],
        ['GET', '#^/api/payroll/documents/monthly-overview$#', 'payroll.documents', AccessLevel::READ],
        ['POST', '#^/api/payroll/people/[0-9]+/documents/payroll-sheet/[0-9]{4}$#', 'payroll.documents', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/people/[0-9]+/documents/tax-certificate/(advance|withholding)/[0-9]{4}$#', 'payroll.documents', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/runs/[0-9]+/revisions/[0-9]+/documents/monthly-bundle$#', 'payroll.documents', AccessLevel::WRITE],
        // Roční zúčtování (§ 38ch ZDP). Čtení a evidence žádosti pod
        // `payroll.documents`, ale samotné PROVEDENÍ pod `payroll.approve`:
        // je to právní úkon plátce daně, po kterém se zaměstnanci vyplácí
        // přeplatek — stejná váha jako schválení mzdového běhu.
        ['GET', '#^/api/payroll/annual-settlements/[0-9]{4}$#', 'payroll.documents', AccessLevel::READ],
        ['GET', '#^/api/payroll/annual-settlements/[0-9]{4}/people/[0-9]+$#', 'payroll.documents', AccessLevel::READ],
        ['PUT', '#^/api/payroll/annual-settlements/[0-9]{4}/people/[0-9]+/request$#', 'payroll.documents', AccessLevel::WRITE],
        ['PUT', '#^/api/payroll/annual-settlements/[0-9]{4}/requests/bulk$#', 'payroll.documents', AccessLevel::WRITE],
        // Zadání potvrzení od jiného plátce je taky `payroll.approve`: ta čísla
        // jdou přímo do úhrnu, ze kterého vychází přeplatek, takže kdo je smí
        // zadat, ten rozhoduje o penězích stejně jako ten, kdo zúčtování provede.
        ['PUT', '#^/api/payroll/annual-settlements/[0-9]{4}/people/[0-9]+/certificates$#', 'payroll.approve', AccessLevel::WRITE],
        // Roční nároky (§ 15, § 35 odst. 4, sleva na manžela) jdou rovnou do
        // základu a daně, ze kterých vychází přeplatek — stejně citlivé jako potvrzení.
        ['PUT', '#^/api/payroll/annual-settlements/[0-9]{4}/people/[0-9]+/annual-claims$#', 'payroll.approve', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/annual-settlements/[0-9]{4}/people/[0-9]+/settle$#', 'payroll.approve', AccessLevel::WRITE],
        // Hromadné zúčtování žadatelů přes frontu ročních dokumentů — týž úkon.
        ['POST', '#^/api/payroll/documents/annual-batches/annual-settlement/[0-9]{4}$#', 'payroll.approve', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/employments/[0-9]+/documents/exit$#', 'payroll.documents', AccessLevel::READ],
        ['POST', '#^/api/payroll/employments/[0-9]+/documents/exit/(employment-certificate|average-earnings-certificate|average-earnings-statement)$#', 'payroll.documents', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/runs/[0-9]+/revisions/[0-9]+/documents/batch$#', 'payroll.documents', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/runs/[0-9]+/revisions/[0-9]+/documents/secure-links$#', 'payroll.documents', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/documents/batches/[0-9]+$#', 'payroll.documents', AccessLevel::READ],
        ['GET', '#^/api/payroll/documents/batches/[0-9]+/items$#', 'payroll.documents', AccessLevel::READ],
        ['POST', '#^/api/payroll/documents/batches/[0-9]+/items/[0-9]+/retry$#', 'payroll.documents', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/documents/[0-9]+/download-grant$#', 'payroll.documents', AccessLevel::READ],
        ['GET', '#^/api/payroll/documents/[0-9]+/download$#', 'payroll.documents', AccessLevel::READ],
        ['GET', '#^/api/payroll/documents/[0-9]+/delivery-events$#', 'payroll.documents', AccessLevel::READ],
        ['POST', '#^/api/payroll/documents/[0-9]+/delivery-events$#', 'payroll.documents', AccessLevel::WRITE],
        // Legislativní rulesety jsou GLOBÁLNÍ číselník: čtení pod payroll.rulesets,
        // zápis navíc jen superadmin (tvrdý check v PayrollRulesetAction).
        ['GET', '#^/api/payroll/rulesets(?:/|$)#', 'payroll.rulesets', AccessLevel::READ],
        ['*', '#^/api/payroll/rulesets(?:/|$)#', 'payroll.rulesets', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/capabilities$#', 'payroll', AccessLevel::READ],
        ['GET', '#^/api/payroll/components$#', 'payroll', AccessLevel::READ],
        ['GET', '#^/api/payroll/components/(?:jmhz-targets|jmhz-mappings|[0-9]+/jmhz-mapping)$#', 'payroll', AccessLevel::READ],
        ['*', '#^/api/payroll/components/[0-9]+/jmhz-mapping$#', 'payroll.inputs.write', AccessLevel::WRITE],
        ['*', '#^/api/payroll/components(?:/[0-9]+)?$#', 'payroll.inputs.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/risky-savings$#', 'payroll', AccessLevel::READ],
        ['PUT', '#^/api/payroll/risky-savings/evidence$#', 'payroll.inputs.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/travel/trips(?:/[0-9]+/calculation)?$#', 'payroll', AccessLevel::READ],
        // Zrušení schválené cesty bere zpět schválení — proto stejné právo jako
        // schválit a vyúčtovat. Smazání KONCEPTU spadá pod `payroll.inputs.write`
        // v catch-all pravidle níž: kdo cestu založil, musí umět svůj překlep uklidit.
        ['POST', '#^/api/payroll/travel/trips/[0-9]+/(approve|materialize|cancel|move-period)$#', 'payroll.approve', AccessLevel::WRITE],
        ['*', '#^/api/payroll/travel(?:/.*)?$#', 'payroll.inputs.write', AccessLevel::WRITE],
        // Evidence tržeb pro osvobozené spropitné (§ 6 odst. 9 písm. g) ZDP).
        // Strop se zmrazuje do schválených vstupů a mění daň i pojistné, proto
        // zápis pod `payroll.approve` jako ostatní daňové podklady.
        ['GET', '#^/api/payroll/food-service-tips/[0-9]{4}-[0-9]{2}$#', 'payroll', AccessLevel::READ],
        ['PUT', '#^/api/payroll/food-service-tips/[0-9]{4}-[0-9]{2}$#', 'payroll.approve', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/deduction-agreements(?:/|$)#', 'payroll', AccessLevel::READ],
        ['*', '#^/api/payroll/deduction-agreements(?:/|$)#', 'payroll.inputs.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/revisions/[0-9]+/net-results/[0-9]+$#', 'payroll', AccessLevel::READ],
        ['GET', '#^/api/payroll/revisions/[0-9]+/insurance-breakdowns/[0-9]+$#', 'payroll', AccessLevel::READ],
        ['GET', '#^/api/payroll/enforcement(?:/|$)#', 'payroll.enforcement', AccessLevel::READ],
        ['*', '#^/api/payroll/enforcement(?:/|$)#', 'payroll.enforcement', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/inputs$#', 'payroll', AccessLevel::READ],
        // Export je jen jiná podoba výpisu, proto stejné právo; musí předejít
        // catch-all níž, který by na něj chtěl zápis vstupů.
        ['GET', '#^/api/payroll/inputs/export\.(?:xlsx|pdf)$#', 'payroll', AccessLevel::READ],
        ['POST', '#^/api/payroll/inputs/reverse-meal-batch$#', 'payroll.approve', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/inputs/approve-batch$#', 'payroll.approve', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/inputs/[0-9]+/approve$#', 'payroll.approve', AccessLevel::WRITE],
        ['*', '#^/api/payroll/inputs(?:/.*)?$#', 'payroll.inputs.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/quick-inputs$#', 'payroll', AccessLevel::READ],
        ['PUT', '#^/api/payroll/quick-inputs$#', 'payroll.inputs.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/recurring-components$#', 'payroll', AccessLevel::READ],
        ['*', '#^/api/payroll/recurring-components(?:/.*)?$#', 'payroll.inputs.write', AccessLevel::WRITE],
        ['*', '#^/api/payroll/input-imports/(preview|apply)$#', 'payroll.inputs.write', AccessLevel::WRITE],
        // Import registrací zakládá osoby a vztahy a zapisuje jejich identifikátory
        // od ČSSZ — stejné právo jako ruční založení osoby.
        ['POST', '#^/api/payroll/imports/registrations/(preview|apply)$#', 'payroll.person.write', AccessLevel::WRITE],
        // Seznam uložených hlášení je část téhož náhledu importu.
        ['GET', '#^/api/payroll/imports/registrations/stored-reports$#', 'payroll.person.write', AccessLevel::WRITE],
        // Založení chybějících osob z podkladů je personální zápis, ne mzdový vstup.
        ['POST', '#^/api/payroll/imports/attendance/persons$#', 'payroll.person.write', AccessLevel::WRITE],
        // Profily mapování sloupců jsou nastavení firmy; číst je smí každý, kdo importuje.
        ['POST', '#^/api/payroll/imports/attendance/profiles(?:/import|/sample|/[0-9]+/copy)?$#', 'payroll.settings', AccessLevel::WRITE],
        ['DELETE', '#^/api/payroll/imports/attendance/profiles/[0-9]+$#', 'payroll.settings', AccessLevel::WRITE],
        // Šablona XLSX Vzoru MyÚčto je bez dat firmy; stáhne si ji každý, kdo importuje.
        ['GET', '#^/api/payroll/imports/attendance/batches/[0-9]+/report\.xlsx$#', 'payroll.inputs.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/imports/attendance/(batches(?:/[0-9]+)?|profiles(?:/[0-9]+/export)?|template)$#', 'payroll.inputs.write', AccessLevel::READ],
        ['POST', '#^/api/payroll/imports/attendance/(preview|apply)$#', 'payroll.inputs.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/settings/activation$#', 'payroll.settings', AccessLevel::READ],
        ['*', '#^/api/payroll/settings/activation$#', 'payroll.settings', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/settings/account-options$#', 'payroll.settings', AccessLevel::READ],
        ['GET', '#^/api/payroll/settings/employer$#', 'payroll.settings', AccessLevel::READ],
        ['GET', '#^/api/payroll/onboarding-defaults$#', 'payroll', AccessLevel::READ],
        ['*', '#^/api/payroll/settings/employer$#', 'payroll.settings', AccessLevel::WRITE],
        // Jen příznaky „je co převzatého": rozhodnout o viditelnosti záložky musí
        // i ten, kdo nesmí otevřít sestavu za ní, proto základní právo modulu.
        ['GET', '#^/api/payroll/migration/state$#', 'payroll', AccessLevel::READ],
        // Návrh předkontací z převzatého zaúčtování (PAM-16). Potvrzení zapisuje
        // do nastavení zaměstnavatele, proto stejné oprávnění jako to nastavení.
        ['GET', '#^/api/payroll/migration/posting-map$#', 'payroll.settings', AccessLevel::READ],
        ['POST', '#^/api/payroll/migration/posting-map/confirm$#', 'payroll.settings', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/settings/institution-accounts(?:/[0-9]+)?$#', 'payroll.settings', AccessLevel::READ],
        ['*', '#^/api/payroll/settings/institution-accounts(?:/[0-9]+)?$#', 'payroll.settings', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/settings/dimensions(?:/[0-9]+)?$#', 'payroll.settings', AccessLevel::READ],
        ['GET', '#^/api/payroll/settings/dimensions/company-values$#', 'payroll.settings', AccessLevel::READ],
        ['POST', '#^/api/payroll/settings/dimensions$#', 'payroll.settings', AccessLevel::WRITE],
        ['PUT', '#^/api/payroll/settings/dimensions/[0-9]+$#', 'payroll.settings', AccessLevel::WRITE],
        ['DELETE', '#^/api/payroll/settings/dimensions/[0-9]+$#', 'payroll.settings', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/employments/[0-9]+/termination$#', 'payroll.employment.write', AccessLevel::READ],
        ['PUT', '#^/api/payroll/employments/[0-9]+/termination$#', 'payroll.employment.write', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/employments/[0-9]+/termination/(leave-settlement|leave-settlement/reverse|severance-input|survivors|death-tax-assessment)$#', 'payroll.employment.write', AccessLevel::WRITE],
        ['DELETE', '#^/api/payroll/employments/[0-9]+/termination/survivors/[0-9]+$#', 'payroll.employment.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/employments/[0-9]+/hourly-evidence$#', 'payroll', AccessLevel::READ],
        ['POST', '#^/api/payroll/employments/[0-9]+/hourly-evidence$#', 'payroll.time.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/employments/[0-9]+/surcharge-policies$#', 'payroll.employment.write', AccessLevel::READ],
        ['POST', '#^/api/payroll/employments/[0-9]+/surcharge-policies$#', 'payroll.employment.write', AccessLevel::WRITE],
        ['PUT', '#^/api/payroll/employments/[0-9]+/surcharge-policies/[0-9]+$#', 'payroll.employment.write', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/employments/[0-9]+/surcharge-policies/[0-9]+/close$#', 'payroll.employment.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/employments/[0-9]+/dimensions$#', 'payroll.employment.write', AccessLevel::READ],
        ['POST', '#^/api/payroll/employments/[0-9]+/dimensions$#', 'payroll.employment.write', AccessLevel::WRITE],
        ['POST', '#^/api/payroll/employments/[0-9]+/dimension-splits$#', 'payroll.employment.write', AccessLevel::WRITE],
        ['PUT', '#^/api/payroll/employments/[0-9]+/dimensions/[0-9]+$#', 'payroll.employment.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll/time(/|$)#', 'payroll', AccessLevel::READ],
        ['*', '#^/api/payroll/time(/|$)#', 'payroll.time.write', AccessLevel::WRITE],
        ['GET', '#^/api/payroll(/|$)#', 'payroll', AccessLevel::READ],
        ['*', '#^/api/payroll(/|$)#', 'payroll', AccessLevel::WRITE],

        ['GET', '#^/api/accounting/bank-posting-(rules|suggestions|unposted)(/|$)#', 'bank.rules', AccessLevel::READ],
        ['*', '#^/api/accounting/bank-posting-(rules|suggestions|unposted)(/|$)#', 'bank.rules', AccessLevel::WRITE],
        ['GET', '#^/api/accounting/(bank-rule-templates|auto-posting-policy)(/|$)#', 'bank.rules', AccessLevel::READ],
        ['*', '#^/api/accounting/(bank-rule-templates|auto-posting-policy)(/|$)#', 'bank.rules', AccessLevel::WRITE],
        ['POST', '#^/api/automation/wizard/apply$#', 'bank.rules', AccessLevel::WRITE],
        ['POST', '#^/api/automation/recommendations/apply$#', 'bank.rules', AccessLevel::WRITE],
        ['POST', '#^/api/automation/recommendations/(dismiss|restore)$#', 'accounting', AccessLevel::WRITE],
        ['POST', '#^/api/automation/safe-auto/[0-9]+/enable$#', 'bank.rules', AccessLevel::WRITE],
        ['GET', '#^/api/automation(/|$)#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/automation/recommendations/refresh$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/automation/recommendations/job$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/ai/suggestions/[0-9]+/(accept|reject)$#', 'accounting.journal.post', AccessLevel::WRITE],
        ['GET', '#^/api/accounting/bank-accounts(/|$)#', 'accounting', AccessLevel::READ],
        ['*', '#^/api/accounting/bank-accounts(/|$)#', 'accounting', AccessLevel::WRITE],
        ['POST', '#^/api/accounting/gopay/clearings/import$#', 'bank.import', AccessLevel::WRITE],
        ['POST', '#^/api/accounting/gopay/clearings/[0-9]+/pdf$#', 'bank.import', AccessLevel::WRITE],
        ['DELETE', '#^/api/accounting/gopay/clearings/[0-9]+/pdf$#', 'bank.import', AccessLevel::WRITE],
        ['POST', '#^/api/accounting/gopay/clearings/[0-9]+/process$#', 'bank.post', AccessLevel::WRITE],
        ['POST', '#^/api/accounting/gopay/pending/post$#', 'bank.post', AccessLevel::WRITE],
        ['POST', '#^/api/accounting/gopay/clearings/[0-9]+/payout-match$#', 'bank.match', AccessLevel::WRITE],
        ['DELETE', '#^/api/accounting/gopay/clearings/[0-9]+$#', 'bank', AccessLevel::WRITE],
        ['PUT', '#^/api/accounting/gopay/settings$#', 'bank.post', AccessLevel::WRITE],
        ['GET', '#^/api/accounting/gopay(/|$)#', 'bank', AccessLevel::READ],
        ['POST', '#^/api/bank-statements/(upload|upload-pdf|scan)$#', 'bank.import', AccessLevel::WRITE],
        ['GET', '#^/api/(bank-statements|bank-transactions)(/|$)#', 'bank', AccessLevel::READ],
        ['*', '#^/api/(bank-statements|bank-transactions)(/|$)#', 'bank', AccessLevel::WRITE],

        // Připojení skenů k dokladům: nahrání dávky = zápis do Dokumentů; oprávnění
        // k cílovému typu dokladu (přijatá/vydaná faktura, pokladna) kontroluje akce.
        ['GET', '#^/api/scan-attach(/|$)#', 'documents', AccessLevel::READ],
        ['*', '#^/api/scan-attach(/|$)#', 'documents.upload', AccessLevel::WRITE],
        // Přehled rozporů dokladů s přílohami (stránka Skeny k dokladům) a hromadný přepočet.
        // Odznak a potvrzení jednoho dokladu visí pod cestou dokladu a řídí se jeho oprávněním.
        ['GET', '#^/api/attachment-checks(/|$)#', 'documents', AccessLevel::READ],
        ['*', '#^/api/attachment-checks(/|$)#', 'documents.upload', AccessLevel::WRITE],
        ['DELETE', '#^/api/document-messages/[0-9]+$#', 'documents.messages.delete', AccessLevel::WRITE],
        ['GET', '#^/api/document-messages(/|$)#', 'documents.messages', AccessLevel::READ],
        ['POST', '#^/api/document-messages/[0-9]+/read$#', 'documents.messages', AccessLevel::READ],
        ['POST', '#^/api/document-messages(/|$)#', 'documents.messages', AccessLevel::WRITE],
        ['PUT', '#^/api/document-collections/settings$#', 'documents.requests', AccessLevel::WRITE],
        ['POST', '#^/api/document-collections/[0-9]+/review$#', 'documents.requests', AccessLevel::WRITE],
        ['POST', '#^/api/document-collections/[0-9]+/(submit|items/[0-9]+/upload)$#', 'documents.submit', AccessLevel::WRITE],
        ['PUT', '#^/api/document-collections/[0-9]+/items/[0-9]+$#', 'documents.submit', AccessLevel::WRITE],
        ['DELETE', '#^/api/document-collections/[0-9]+/items/[0-9]+/uploads/[0-9]+$#', 'documents.submit', AccessLevel::WRITE],
        ['GET', '#^/api/document-requests(/|$)#', 'documents.requests', AccessLevel::READ],
        ['*', '#^/api/document-requests(/|$)#', 'documents.requests', AccessLevel::WRITE],
        // AI shrnutí a vytěžení mění jen metadata dokumentu (ne soubor) → obecné `documents` WRITE.
        ['POST', '#^/api/documents/[0-9]+/ai/(summary|analysis)$#', 'documents', AccessLevel::WRITE],
        ['*', '#^/api/documents/[0-9]+/(move|links)(/|$)#', 'documents.move', AccessLevel::WRITE],
        ['DELETE', '#^/api/(documents|document-folders)(/|$)#', 'documents.delete', AccessLevel::WRITE],
        ['POST', '#^/api/documents/[0-9]+/restore$#', 'documents.restore', AccessLevel::WRITE],
        // Destruktivní POST akce musí stát PŘED obecným pravidlem pro nahrání,
        // jinak by je `documents.upload` pokrylo celé. Vysypání koše je
        // nevratné smazání, přesun a obnova složky totéž co u dokumentu.
        ['POST', '#^/api/documents/trash/empty$#', 'documents.delete', AccessLevel::WRITE],
        ['POST', '#^/api/document-folders/[0-9]+/move$#', 'documents.move', AccessLevel::WRITE],
        ['POST', '#^/api/document-folders/[0-9]+/restore$#', 'documents.restore', AccessLevel::WRITE],
        // Hromadná akce nese víc operací jednou cestou: trasa pustí každého, kdo
        // Dokumenty vidí, a jemné právo podle `action` ověří až DocumentsAction::bulk().
        ['POST', '#^/api/documents/bulk$#', 'documents', AccessLevel::READ],
        ['POST', '#^/api/(documents|document-folders)(/|$)#', 'documents.upload', AccessLevel::WRITE],
        ['GET', '#^/api/(documents|document-folders)(/|$)#', 'documents', AccessLevel::READ],
        ['*', '#^/api/(documents|document-folders)(/|$)#', 'documents', AccessLevel::WRITE],

        ['GET', '#^/api/accounting/ai-assistant/(status|manual|progress/[a-f0-9-]+)$#', 'accounting', AccessLevel::READ],
        ['GET', '#^/api/accounting/ai-assistant/messages/[0-9]+/proposals/(journal_entry|internal_document|other_item)/[0-9]+$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/ai-assistant/messages/[0-9]+/proposals/(journal_entry|internal_document|other_item)/[0-9]+$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/ai-assistant/ask$#', 'accounting', AccessLevel::READ],
        // Historie dotazů je osobní (jen autor), nemění účetní data → také čtení.
        ['GET', '#^/api/accounting/ai-assistant/conversations(/[0-9]+)?$#', 'accounting', AccessLevel::READ],
        ['DELETE', '#^/api/accounting/ai-assistant/conversations/[0-9]+$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/ai-assistant/messages/[0-9]+/applied$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/joint-allocations/preview$#', 'accounting', AccessLevel::READ],
        ['GET', '#^/api/property/funds(/|$)#', 'property', AccessLevel::READ],
        ['POST', '#^/api/property/funds/(preview|commands)$#', 'property', AccessLevel::READ],
        ['GET', '#^/api/property/export$#', 'property.export', AccessLevel::WRITE],
        ['POST', '#^/api/property/(profile|objects/[0-9]+/revisions/[0-9]+/confirm)$#', 'property.registry.confirm', AccessLevel::WRITE],
        ['POST', '#^/api/property/charges/issues/batches/[0-9]+/post$#', 'property.charges.post', AccessLevel::WRITE],
        ['POST', '#^/api/property/charges/issues/[0-9]+/reverse$#', 'property.charges.reverse', AccessLevel::WRITE],
        ['POST', '#^/api/property/charges/issues(?:/preview|/[0-9]+/evidence)?$#', 'property.charges.issue', AccessLevel::WRITE],
        ['POST', '#^/api/property/charges/versions$#', 'property.charges.confirm', AccessLevel::WRITE],
        ['POST', '#^/api/property/charges/(components|preview)$#', 'property.charges.manage', AccessLevel::WRITE],
        ['POST', '#^/api/property/receivables/transfers/preview$#', 'property.receivables.manage', AccessLevel::WRITE],
        ['POST', '#^/api/property/receivables/transfers/confirm$#', 'property.receivables.confirm', AccessLevel::WRITE],
        ['POST', '#^/api/property/receivables/certificates/(preview|issue)$#', 'property.receivables.certificates', AccessLevel::WRITE],
        ['GET', '#^/api/property/service-lifecycles(/|$)#', 'property', AccessLevel::READ],
        ['POST', '#^/api/property/service-lifecycles/(preview|commands)/(start|start_opening)$#', 'property.settlements.manage', AccessLevel::WRITE],
        ['POST', '#^/api/property/service-lifecycles/policies$#', 'property.settlements.manage', AccessLevel::WRITE],
        ['POST', '#^/api/property/service-lifecycles/(preview|commands)/unwind$#', 'property.settlements.unwind', AccessLevel::WRITE],
        ['POST', '#^/api/property/service-lifecycles/(preview|commands)/finalize$#', 'property.settlements.post', AccessLevel::WRITE],
        ['GET', '#^/api/property/(service-settlements|catalog/service-settlements)(/|$)#', 'property', AccessLevel::READ],
        ['POST', '#^/api/property/service-settlements(/prepare|/[0-9]+/preview)?$#', 'property.settlements.manage', AccessLevel::WRITE],
        ['POST', '#^/api/property/service-settlements/[0-9]+/dossier-events$#', 'property.settlements.manage', AccessLevel::WRITE],
        ['POST', '#^/api/property/service-settlements/([0-9]+/objections|objections/[0-9]+/resolve)$#', 'property.settlements.manage', AccessLevel::WRITE],
        ['POST', '#^/api/property/service-settlements/[0-9]+/apply$#', 'property.settlements.post', AccessLevel::WRITE],
        ['POST', '#^/api/property/service-settlements/applications/[0-9]+/reverse$#', 'property.settlements.reverse', AccessLevel::WRITE],
        ['GET', '#^/api/property/(openings|catalog/openings)$#', 'property', AccessLevel::READ],
        ['POST', '#^/api/property/openings/preview$#', 'property.opening.manage', AccessLevel::WRITE],
        ['POST', '#^/api/property/openings/confirm$#', 'property.opening.post', AccessLevel::WRITE],
        ['POST', '#^/api/property/openings/revise$#', 'property.opening.revise', AccessLevel::WRITE],
        ['GET', '#^/api/property/payments(/|$)#', 'property', AccessLevel::READ],
        ['POST', '#^/api/property/payments/(source-revisions/preview|preview|debts/register|debts/[0-9]+/accessories|credits/[0-9]+/reserve|reservations/[0-9]+/(cancel|cancel-submission|release-unexecuted)|reservations/abo/(preview|confirm|[0-9]+/download)|setoffs/preview|corrections/preview|bank-proposals/[0-9]+/plan)$#', 'property.payments.manage', AccessLevel::WRITE],
        ['POST', '#^/api/property/payments/(source-revisions/confirm|confirm|setoffs/confirm|corrections/confirm)$#', 'property.payments.post', AccessLevel::WRITE],
        ['POST', '#^/api/property/payments/(operations/[0-9]+/reverse|corrections/[0-9]+/reverse)$#', 'property.payments.reverse', AccessLevel::WRITE],
        ['GET', '#^/api/property(/|$)#', 'property', AccessLevel::READ],
        ['*', '#^/api/property(/|$)#', 'property.registry.manage', AccessLevel::WRITE],
        ['GET', '#^/api/accounting/catalog/nonprofit-membership/(roles|receivables)(/[0-9]+)?$#', 'accounting', AccessLevel::READ],
        ['GET', '#^/api/accounting/nonprofit-capital$#', 'accounting', AccessLevel::READ],
        ['GET', '#^/api/accounting/periods/[0-9]+/nonprofit-capital/choices$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/nonprofit-capital/(preview|confirm)$#', 'accounting.periods.close', AccessLevel::WRITE],
        // Balíček podkladů k vyúčtování: spuštění, zrušení i smazání vlastní úlohy je čtení účetnictví
        // jako soupiska dokladů; přístup k souborům a k cizím úlohám hlídá akce.
        ['*', '#^/api/accounting/reports/journal/document-package/(start|jobs/[0-9]+(/cancel)?)$#', 'accounting', AccessLevel::READ],
        // Balíček ze zdroje financování jen čte evidenci; pravidlo musí být před zápisem do funding-work.
        ['POST', '#^/api/accounting/(nonprofit-funding|periods/[0-9]+/funding-work/sources/[0-9]+)/document-package/start$#', 'accounting', AccessLevel::READ],
        ['GET', '#^/api/accounting/nonprofit-funding(/document-list)?$#', 'accounting', AccessLevel::READ],
        ['GET', '#^/api/accounting/periods/[0-9]+/nonprofit-funding/choices$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/periods/[0-9]+/nonprofit-funding/(preview|confirm)$#', 'accounting.periods.close', AccessLevel::WRITE],
        ['GET', '#^/api/accounting/periods/[0-9]+/funding-work(/.*)?$#', 'accounting', AccessLevel::READ],
        ['*', '#^/api/accounting/periods/[0-9]+/funding-work/.+$#', 'accounting', AccessLevel::WRITE],
        ['GET', '#^/api/accounting/periods/[0-9]+/nonprofit-legal-profile$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/periods/[0-9]+/nonprofit-legal-profile/confirm$#', 'accounting.periods.close', AccessLevel::WRITE],
        ['POST', '#^/api/accounting/periods/[0-9]+/nonprofit-legal-profile/readiness$#', 'accounting', AccessLevel::READ],
        ['GET', '#^/api/accounting/nonprofit-dppo/acceptance$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/nonprofit-dppo/acceptance/(accept|revoke)$#', 'accounting.periods.close', AccessLevel::WRITE],
        ['GET', '#^/api/accounting/(?:nonprofit-membership/(?:titles|rates(?:/[0-9]+)?|members(?:/[0-9]+)?|claims/[0-9]+)|periods/[0-9]+/nonprofit-membership/reconciliation)$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/nonprofit-membership/(?:members(?:/[0-9]+/revisions(?:/[0-9]+/void)?)?|charges/(?:preview|confirm))$#', 'accounting.journal.post', AccessLevel::WRITE],
        ['PUT', '#^/api/accounting/nonprofit-membership/members/[0-9]+$#', 'accounting.journal.post', AccessLevel::WRITE],
        ['DELETE', '#^/api/accounting/nonprofit-membership/members/[0-9]+$#', 'accounting.journal.post', AccessLevel::WRITE],
        ['GET', '#^/api/accounting/nonprofit-membership/erasure(?:/assessment|/[0-9]+)?$#', 'accounting.membership_erasure', AccessLevel::READ],
        ['POST', '#^/api/accounting/nonprofit-membership/erasure(?:/[0-9]+/(?:approve|revoke|reject|execute))?$#', 'accounting.membership_erasure', AccessLevel::WRITE],
        ['POST', '#^/api/accounting/nonprofit-membership/rates$#', 'accounting.templates', AccessLevel::WRITE],
        ['PUT', '#^/api/accounting/nonprofit-membership/rates/[0-9]+$#', 'accounting.templates', AccessLevel::WRITE],
        ['POST', '#^/api/accounting/nonprofit-membership/members/selection-check$#', 'accounting', AccessLevel::READ],
        ['GET', '#^/api/accounting/nonprofit-membership/members/export$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/nonprofit-membership/members/import$#', 'accounting.journal.post', AccessLevel::WRITE],
        ['PUT', '#^/api/accounting/nonprofit-membership/members/[0-9]+/contact$#', 'clients', AccessLevel::WRITE],
        ['POST', '#^/api/accounting/nonprofit-membership/reminders/preview$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/nonprofit-membership/reminders/send$#', 'accounting.journal.post', AccessLevel::WRITE],
        ['GET', '#^/api/accounting/nonprofit-membership/reminder-settings$#', 'accounting', AccessLevel::READ],
        ['PUT', '#^/api/accounting/nonprofit-membership/reminder-settings$#', 'accounting.journal.post', AccessLevel::WRITE],
        ['GET', '#^/api/accounting/nonprofit-membership/bank-candidates$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/nonprofit-membership/bank-match$#', 'accounting.journal.post', AccessLevel::WRITE],
        ['GET', '#^/api/accounting/nonprofit-membership/batches(/[0-9]+)?$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/nonprofit-membership/batches(/[0-9]+/(prepare|confirm|cancel|renew-preview))?$#', 'accounting.journal.post', AccessLevel::WRITE],
        ['GET', '#^/api/accounting/nonprofit-tax-savings$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/nonprofit-tax-savings/sources/[0-9]+/(preview|events/[0-9]+/reverse-preview)$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/nonprofit-tax-savings/sources/[0-9]+/(confirm|events/[0-9]+/reverse-confirm)$#', 'accounting.periods.close', AccessLevel::WRITE],
        // Hromadné členění podkladů J6 mění dimenze řádků deníku jako úprava zápisu: zápis do účetnictví.
        ['POST', '#^/api/accounting/periods/[0-9]+/nonprofit-tax/source-classification(/preview)?$#', 'accounting', AccessLevel::WRITE],
        ['POST', '#^/api/accounting/periods/[0-9]+/nonprofit-tax/preview$#', 'accounting', AccessLevel::READ],
        // Ověření šablony skupiny jen čte (tělo nese šablonu a dávku řádků); zápis rozhodnutí jde přes PATCH decisions.
        ['POST', '#^/api/accounting/periods/[0-9]+/nonprofit-tax/drafts/[0-9]+/source-groups/check$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/periods/[0-9]+/nonprofit-tax/(period-records/cancel|drafts/[0-9]+/(period-records/(save|apply)(-plan)?|period-funding/((pool|link)/(save|apply)|take)(-plan)?|funding-takeover(-plan)?))$#', 'accounting.periods.close', AccessLevel::WRITE],
        ['POST', '#^/api/accounting/periods/[0-9]+/nonprofit-tax/(confirm|withdraw)$#', 'accounting.periods.close', AccessLevel::WRITE],
        ['POST', '#^/api/accounting/periods/[0-9]+/nonprofit-tax/(draft|drafts/[0-9]+/(reset|legal-profile|preview|confirm|restore-preview|restore|proposals/resolve))$#', 'accounting.periods.close', AccessLevel::WRITE],
        ['POST', '#^/api/accounting/periods/[0-9]+/nonprofit-tax/assessments/[0-9]+/(withdraw|convert)$#', 'accounting.periods.close', AccessLevel::WRITE],
        ['PATCH', '#^/api/accounting/periods/[0-9]+/nonprofit-tax/drafts/[0-9]+/(decisions|activities|funding-pools|funding-links|funding-pools/(revenue|expense)/[^/]+/members)$#', 'accounting.periods.close', AccessLevel::WRITE],
        ['GET', '#^/api/accounting/periods/[0-9]+/nonprofit-tax(/|$)#', 'accounting', AccessLevel::READ],
        ['GET', '#^/api/accounting/nonprofit-tax-assessments/[0-9]+(?:/(?:source|decision|result|coverage|usage|export(?:\.(pdf|xlsx))?|summary\.(?:pdf|xlsx)))?$#', 'accounting', AccessLevel::READ],
        ['GET', '#^/api/accounting/joint-allocations(/|$)#', 'accounting', AccessLevel::READ],
        ['*', '#^/api/accounting/joint-allocations(/|$)#', 'accounting', AccessLevel::WRITE],
        ['POST', '#^/api/accounting/periods/[0-9]+/closing/deferred-tax-504-preview$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/periods/[0-9]+/closing/asset-reserve/(preview|correction-preview)$#', 'accounting', AccessLevel::READ],
        ['GET', '#^/api/accounting/periods(/|$)#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/periods/[0-9]+/closing/fx-preview$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/periods/[0-9]+/closing/partner-share-preview$#', 'accounting', AccessLevel::READ],
        ['*', '#^/api/accounting/periods/[0-9]+/(closing|close|open-next|revert)(/|$)#', 'accounting.periods.close', AccessLevel::WRITE],
        ['*', '#^/api/accounting/periods(/|$)#', 'accounting.periods.manage', AccessLevel::WRITE],
        // Náhled zápisu v editoru faktury nic nezapíše (uložení se odvolá). Čtení účetnictví
        // stačí, právo uložit doklad ověřuje akce stejně jako uložení samo.
        ['POST', '#^/api/accounting/journal/draft-posting-preview/(invoices|purchase-invoices)$#', 'accounting', AccessLevel::READ],
        ['*', '#^/api/accounting/journal/(post|transfer)|^/api/accounting/journal/post-(invoice|purchase)/#', 'accounting.journal.post', AccessLevel::WRITE],
        // Přeúčtování dokladu je zápis do deníku, ne editace zápisu — TOTÉŽ právo jako
        // zaúčtování výš. Bez explicitního pravidla by spadlo na obecné
        // `accounting.journal.write` níž a mohl by ho spustit i ten, kdo účtovat nesmí.
        ['POST', '#^/api/accounting/journal/repost/#', 'accounting.journal.post', AccessLevel::WRITE],
        // Doúčtování nezaúčtovaných dokladů na pozadí — TOTÉŽ právo jako hromadné
        // zaúčtování z výběru (PostingBackfillAction). Explicitně, ať o něm nerozhoduje
        // obecné `/api/accounting` níž: je to zápis do deníku, ne čtení nastavení.
        ['GET', '#^/api/accounting/posting-backfill(/|$)#', 'accounting', AccessLevel::READ],
        ['*', '#^/api/accounting/posting-backfill(/|$)#', 'accounting.journal.post', AccessLevel::WRITE],
        // Hromadné přeúčtování: čtení stavu a náhledu jako účetnictví, spuštění jako
        // zaúčtování. Že jde o správce firmy, ověřuje akce přes
        // RequestAuthorization::canRebookAccounts(). Počet odpovídajících zápisů je POST
        // jen kvůli tělu filtru, nic nezapisuje.
        ['GET', '#^/api/accounting/journal-rebook(/|$)#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/journal-rebook/count$#', 'accounting', AccessLevel::READ],
        ['*', '#^/api/accounting/journal-rebook(/|$)#', 'accounting.journal.post', AccessLevel::WRITE],
        // Bankovní pohyby podle filtru: totéž rozdělení, vlastní právo
        // `accounting.journal.bulk_repost` ověřuje akce přes canBulkRepost(). Párování navíc
        // ověřuje `bank.match` akce i jednotlivé párování, které hromadný krok volá.
        ['GET', '#^/api/accounting/bank-bulk(/|$)#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/bank-bulk/count$#', 'accounting', AccessLevel::READ],
        ['*', '#^/api/accounting/bank-bulk(/|$)#', 'accounting.journal.post', AccessLevel::WRITE],
        // Hromadné akce v seznamech: čtení stavu a výsledku jako ostatní účetnictví. Spuštění,
        // vrácení a zrušení ověřuje akce přes RequestAuthorization::canBulkChange() (právo
        // `accounting.bulk_changes`), u přeúčtování účtu canRebookAccounts(), a každý záznam
        // pak právy úpravy jednoho záznamu (smazat fakturu, zápis v deníku, dimenze…).
        ['GET', '#^/api/accounting/bulk-actions(/|$)#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/bulk-actions/(start|[0-9]+/(rollback|cancel))$#', 'accounting', AccessLevel::READ],
        // Převod starších zápisů na dvojice fyzicky dělí řádky deníku → právo účtovat.
        ['GET', '#^/api/accounting/pair-conversion(/|$)#', 'accounting', AccessLevel::READ],
        ['*', '#^/api/accounting/pair-conversion(/|$)#', 'accounting.journal.post', AccessLevel::WRITE],
        ['GET', '#^/api/accounting/setup-assistant(/|$)#', 'accounting', AccessLevel::READ],
        ['PUT', '#^/api/accounting/setup-assistant/runs/[0-9]+/proposals/[0-9]+$#', 'accounting.templates', AccessLevel::WRITE],
        ['POST', '#^/api/accounting/setup-assistant/(analysis|runs/[0-9]+/(approve|approval-preview|reject))$#', 'accounting.templates', AccessLevel::WRITE],
        ['POST', '#^/api/accounting/setup-assistant/jobs/[0-9]+/cancel$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/setup-assistant/(bundles/[0-9]+/reclassification|jobs/[0-9]+/rollback)$#', 'accounting.journal.post', AccessLevel::WRITE],
        ['DELETE', '#^/api/accounting/setup-assistant/jobs/[0-9]+/snapshot$#', 'accounting.journal.post', AccessLevel::WRITE],
        ['GET', '#^/api/accounting/journal-templates(/|$)#', 'accounting.templates', AccessLevel::READ],
        ['*', '#^/api/accounting/journal-templates(/|$)#', 'accounting.templates', AccessLevel::WRITE],
        // Mzdová rekapitulace: náhled je POST (nese vstupy v těle), ale nic nemění →
        // READ. Na této úrovni závisí demo brána; při budoucím zápisu změnit na WRITE.
        // Zaúčtování sdílí právo s ostatním účtováním deníku.
        ['*', '#^/api/accounting/payroll/preview$#', 'accounting', AccessLevel::READ],
        ['*', '#^/api/accounting/payroll/post$#', 'accounting.journal.post', AccessLevel::WRITE],
        // Zaměstnanci starší agendy sdílejí tabulku `payroll_employees` s novým mzdovým
        // modulem. Z CESTY se stav modulu poznat nedá, takže gate zůstává `accounting`
        // (shodně s POST, které tutéž kartu zakládá) — je ale zapsaný VÝSLOVNĚ, aby ho
        // nedržel jen univerzální fallback níže. Patří-li osoba novému modulu, žádá si
        // PayrollEmployeeAction::delete() navíc `payroll.person.write`, protože pak jde
        // o smazání celé mzdové karty.
        ['GET', '#^/api/accounting/payroll/employees(/|$)#', 'accounting', AccessLevel::READ],
        ['*',   '#^/api/accounting/payroll/employees(/|$)#', 'accounting', AccessLevel::WRITE],
        // Zúčtování DPH (migrace 1332): náhled je čtení, spuštění zakládá účetní zápis
        // v deníku → stejné právo jako ostatní účtování (ne pouhé `accounting` WRITE).
        ['GET', '#^/api/accounting/vat-clearing(/|$)#', 'accounting', AccessLevel::READ],
        ['*',   '#^/api/accounting/vat-clearing(/|$)#', 'accounting.journal.post', AccessLevel::WRITE],
        ['GET', '#^/api/accounting/offsets(/|$)#', 'accounting.offsets', AccessLevel::READ],
        ['*', '#^/api/accounting/offsets(/|$)#', 'accounting.offsets', AccessLevel::WRITE],
        // Zápočet faktury proti účtu — stejné právo jako vzájemné zápočty.
        ['GET', '#^/api/accounting/settlements(/|$)#', 'accounting.offsets', AccessLevel::READ],
        ['*', '#^/api/accounting/settlements(/|$)#', 'accounting.offsets', AccessLevel::WRITE],
        // Odhad daně do konce roku k výsledovce po účtech — čísla náhledu DPPO, proto
        // stejné právo jako přiznání (`reports`), ne obecné `accounting`.
        ['GET', '#^/api/accounting/reports/statement-accounts/tax-estimate$#', 'reports', AccessLevel::READ],
        // Vyrovnání položky saldokonta je rozpis zápisu v deníku na doklady → stejné právo
        // jako vazba zápisu na doklad. Založení ostatní položky ze zůstatku ověřuje Action
        // navíc proti `other_items`.
        ['GET', '#^/api/accounting/saldo-settlements(/|$)#', 'accounting', AccessLevel::READ],
        ['*', '#^/api/accounting/saldo-settlements(/|$)#', 'accounting.journal.write', AccessLevel::WRITE],
        ['GET', '#^/api/accounting/journal(/|$)#', 'accounting', AccessLevel::READ],
        ['*', '#^/api/accounting/journal(/|$)#', 'accounting.journal.write', AccessLevel::WRITE],
        // Agenda Časové rozlišení: čtení a náhledy, správa položek a vazeb, zaúčtování
        // (rozpuštění, ukončení a jejich storno) jako zápis do deníku. Akce ověří navíc
        // `accounting.accruals.write` ({@see RequestAuthorization::canPostAccruals()}).
        ['GET', '#^/api/accounting/accruals(/|$)#', 'accounting.accruals', AccessLevel::READ],
        ['POST', '#^/api/accounting/accruals/plan-preview$#', 'accounting.accruals', AccessLevel::READ],
        ['POST', '#^/api/accounting/accruals/closing/[0-9]+/post$#', 'accounting.periods.close', AccessLevel::WRITE],
        ['POST', '#^/api/accounting/accruals/[0-9]+/(?:schedule/[0-9]+/(?:post|unpost)|terminate|cancel-termination)$#', 'accounting.journal.post', AccessLevel::WRITE],
        ['*', '#^/api/accounting/accruals(/|$)#', 'accounting.accruals.write', AccessLevel::WRITE],
        ['GET', '#^/api/accounting/other-items(/|$)#', 'other_items', AccessLevel::READ],
        // Smazání zaúčtované položky maže i její zápis v deníku (akce ověří navíc `other_items`).
        ['DELETE', '#^/api/accounting/other-items/[0-9]+/posted$#', 'accounting.journal.post', AccessLevel::WRITE],
        ['*', '#^/api/accounting/other-items(/|$)#', 'other_items', AccessLevel::WRITE],
        // Zaúčtování mezd z PAMICY: náhled čte, načtení zakládá a účtuje interní doklad
        // a ostatní závazky (akce ověří navíc `accounting.journal.write` a `other_items`).
        ['POST', '#^/api/accounting/payroll-posting-imports/preview$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/payroll-posting-imports/apply$#', 'accounting.journal.post', AccessLevel::WRITE],
        // Přiřazení zkratek předkontací čte jen jeho editor, proto stejné právo jako uložení.
        ['GET', '#^/api/accounting/payroll-posting-imports/code-map$#', 'accounting.journal.post', AccessLevel::WRITE],
        ['PUT', '#^/api/accounting/payroll-posting-imports/code-map$#', 'accounting.journal.post', AccessLevel::WRITE],
        // Interní doklady: práva ručního zápisu deníku. Zaúčtování, storno, smazání
        // zaúčtovaného dokladu i se zápisem a hlavička nad existujícím zápisem jsou zápis
        // do deníku, koncept jen jeho příprava.
        ['GET', '#^/api/accounting/internal-documents(/|$)#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/internal-documents/(?:[0-9]+/(?:post|reverse)|from-entry/[0-9]+)$#', 'accounting.journal.post', AccessLevel::WRITE],
        ['DELETE', '#^/api/accounting/internal-documents/[0-9]+/posted$#', 'accounting.journal.post', AccessLevel::WRITE],
        ['*', '#^/api/accounting/internal-documents(/|$)#', 'accounting.journal.write', AccessLevel::WRITE],
        // Kontrola dat po převodu: přehled, detail a náhled opravy čtou, oprava zapisuje.
        // Roli pro opravu (správce firmy nebo zápis do účetnictví) ověřuje akce přes
        // RequestAuthorization::canFixMigrationData().
        ['GET', '#^/api/accounting/migration-checks(/[a-z0-9_]+)?$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/migration-checks/[a-z0-9_]+/preview$#', 'accounting', AccessLevel::READ],
        ['POST', '#^/api/accounting/migration-checks/[a-z0-9_]+/fix$#', 'accounting', AccessLevel::WRITE],
        ['GET', '#^/api/accounting(?:$|/(?!cash-|assets|bank-posting-))#', 'accounting', AccessLevel::READ],
        ['*', '#^/api/accounting(?:$|/(?!cash-|assets|bank-posting-))#', 'accounting', AccessLevel::WRITE],

        ['*', '#^/api/tax-evidence/classification(/|$)#', 'tax_evidence.classification.write', AccessLevel::WRITE],
        ['GET', '#^/api/tax-evidence/bank-rules(/|$)#', 'tax_evidence', AccessLevel::READ],
        ['*', '#^/api/tax-evidence/bank-rules(/|$)#', 'tax_evidence.classification.write', AccessLevel::WRITE],
        ['GET', '#^/api/tax-evidence/.*/export$#', 'tax_evidence.export', AccessLevel::READ],
        ['GET', '#^/api/tax-evidence(/|$)#', 'tax_evidence', AccessLevel::READ],
        ['*', '#^/api/tax-evidence(/|$)#', 'tax_evidence', AccessLevel::WRITE],
        ['*', '#^/api/(reports|tax-return)/.*/finalize$#', 'reports.finalize', AccessLevel::WRITE],
        ['*', '#^/api/(reports|tax-return)/.*/reopen$#', 'reports.reopen', AccessLevel::WRITE],
        // Featura A — rekonciliace proti podanému přiznání je POST (upload), ale read-only
        // (nic neukládá/neúčtuje) → jen READ, ne module-fallback WRITE níže. Na této
        // úrovni závisí demo brána; začne-li endpoint data ukládat, musí být WRITE.
        ['POST', '#^/api/tax-return/.*/reconcile$#', 'reports', AccessLevel::READ],
        ['POST', '#^/api/reports/submissions/check-xml$#', 'reports', AccessLevel::READ],
        // Náhled převzetí podaného přiznání nic neukládá (READ); samotné převzetí
        // (…/filed-import) zapisuje vstupy a evidenci ztrát a padá na WRITE níže.
        ['POST', '#^/api/tax-return/.*/filed-import/preview$#', 'reports', AccessLevel::READ],
        ['GET', '#^/api/reports/submissions/settings$#', 'reports.submit', AccessLevel::WRITE],
        ['GET', '#^/api/reports/submissions/[0-9]+/artifacts/[0-9]+/download$#', 'reports.export', AccessLevel::READ],
        ['GET', '#^/api/reports/submissions/[0-9]+/pdf$#', 'reports.export', AccessLevel::READ],
        // Náhled vyrovnání DPH k zápisu podání mimo MyÚčto čte deník a patří k zápisu podání.
        ['GET', '#^/api/reports/submissions/external/preview$#', 'reports.submit', AccessLevel::WRITE],
        ['GET', '#^/api/reports/submissions(/|$)#', 'reports', AccessLevel::READ],
        ['*', '#^/api/reports/submissions(/|$)#', 'reports.submit', AccessLevel::WRITE],
        // Plánovaný export do Pohody: čtení a „spustit teď“ patří k exportům (stejné právo jako ruční export
        // na stránce Export), změna nastavení a příjemce = kam odchází účetní data, tedy správa firmy.
        ['PUT', '#^/api/reports/pohoda-schedule$#', 'settings.company.write', AccessLevel::WRITE],
        ['GET', '#^/api/reports/pohoda-schedule(/|$)#', 'utilities.export', AccessLevel::READ],
        ['*', '#^/api/reports/pohoda-schedule(/|$)#', 'utilities.export', AccessLevel::WRITE],
        ['GET', '#^/api/reports/monthly-export(/|$)#', 'reports.export', AccessLevel::READ],
        ['*', '#^/api/reports/monthly-export(/|$)#', 'reports.export', AccessLevel::WRITE],
        ['GET', '#^/api/reports/closing-package(/|$)#', 'reports.export', AccessLevel::READ],
        ['*', '#^/api/reports/closing-package(/|$)#', 'reports.export', AccessLevel::WRITE],
        // Písemnosti k příjmům nerezidentů (§ 38da, § 38e). Číselníky pro
        // formulář jsou čtení; generování XML je POST, protože věcnou část nese
        // tělo požadavku, a zakládá archivní záznam podání — proto WRITE, ne
        // modulový fallback `reports`.
        ['GET', '#^/api/tax/foreign-income/catalog$#', 'reports', AccessLevel::READ],
        ['POST', '#^/api/tax/foreign-income/[a-z0-9]+/xml$#', 'reports.export', AccessLevel::WRITE],
        ['POST', '#^/api/tax/eet-off/projection$#', 'reports', AccessLevel::READ],
        ['GET', '#^/api/(reports|tax-return)(/|$).*(xml|export|pdf|download)#', 'reports.export', AccessLevel::READ],
        ['GET', '#^/api/(reports|tax-return|tax)(/|$)#', 'reports', AccessLevel::READ],
        ['*', '#^/api/(reports|tax-return|tax)(/|$)#', 'reports', AccessLevel::WRITE],

        ['GET', '#^/api/accounting/cash-(documents|registers)(/|$)#', 'cash', AccessLevel::READ],
        ['*', '#^/api/accounting/cash-documents(/|$)#', 'cash.document.write', AccessLevel::WRITE],
        // M-8: routa uzavření/uzamčení pokladny (inventarizace § 29–30 ZoÚ) zatím
        // NEEXISTUJE — pravidlo je připravené pro ni. Právo `cash.close` samo mrtvé
        // není: gatuje tvrdé smazání zaúčtovaného dokladu (`DELETE …?force=1`, H-4),
        // které se kontroluje v CashDocumentAction — cesta je totiž shodná s běžným
        // mazáním draftu, takže se od sebe podle URL odlišit nedají.
        ['*', '#^/api/accounting/cash-registers/[0-9]+/(close|lock)$#', 'cash.close', AccessLevel::WRITE],
        ['*', '#^/api/accounting/cash-(documents|registers)(/|$)#', 'cash', AccessLevel::WRITE],
        ['GET', '#^/api/accounting/assets(/|$)#', 'assets', AccessLevel::READ],
        ['POST', '#^/api/accounting/assets/[0-9]+/depreciation/revision(?:/preview)?$#', 'assets.depreciation', AccessLevel::WRITE],
        ['*', '#^/api/accounting/assets/[0-9]+/(depreciation|improvements)(/|$)#', 'assets.depreciation', AccessLevel::WRITE],
        ['*', '#^/api/accounting/assets/[0-9]+/(dispose|sale)$#', 'assets.dispose', AccessLevel::WRITE],
        ['*', '#^/api/accounting/assets(/|$)#', 'assets.write', AccessLevel::WRITE],

        ['POST', '#^/api/stock/(?:acquisition-cases|reports/cutoff/evidence)(/|$)#', 'accounting.journal.post', AccessLevel::WRITE],
        ['GET', '#^/api/stock(/|$)#', 'stock', AccessLevel::READ],
        ['POST', '#^/api/stock/opening-reviews$#', 'accounting.journal.post', AccessLevel::WRITE],
        ['POST', '#^/api/stock/reports/valuation-jobs$#', 'stock', AccessLevel::READ],
        ['POST', '#^/api/stock/reports/value-trend-jobs$#', 'stock', AccessLevel::READ],
        ['POST', '#^/api/stock/reports/value-trend-jobs/[0-9]+/cancel$#', 'stock', AccessLevel::READ],
        ['POST', '#^/api/stock/intrastat/(preview|export)$#', 'stock', AccessLevel::READ],
        // Objednávky dodavatelům. MUSÍ být před `^/api/stock/.*/close$` — jinak by
        // „zavřít nedodaný zbytek objednávky" spadlo pod skladovou uzávěrku
        // (`stock.close`), což je úplně jiné oprávnění — i před catch-all `^/api/stock`.
        ['*', '#^/api/stock/sales-orders(/|$)#', 'stock.orders.write', AccessLevel::WRITE],
        ['POST', '#^/api/stock/purchase-orders/[0-9]+/approval/(approve|reject)$#', 'stock.orders.approve', AccessLevel::WRITE],
        ['POST', '#^/api/stock/purchase-orders/[0-9]+/review-tasks/[0-9]+/resolve$#', 'stock', AccessLevel::READ],
        ['*', '#^/api/stock/purchase-orders(/|$)#', 'stock.orders.write', AccessLevel::WRITE],
        ['POST', '#^/api/stock/items/[0-9]+/neighbors$#', 'stock', AccessLevel::READ],
        // Nacenění řádků dokladu (balení, zákaznické ceny) jen čte — potřebuje ho
        // každý, kdo vystavuje fakturu se skladovými řádky, ne jen správce karet.
        ['POST', '#^/api/stock/items/quote$#', 'stock', AccessLevel::READ],
        ['GET', '#^/api/stock/item-templates$#', 'stock', AccessLevel::READ],
        ['GET', '#^/api/stock/fulfillment(/|$)#', 'stock', AccessLevel::READ],
        ['GET', '#^/api/stock/assemblies(/|$)#', 'stock', AccessLevel::READ],
        ['*', '#^/api/stock/assemblies(/|$)#', 'stock.documents.write', AccessLevel::WRITE],
        ['*', '#^/api/stock/fulfillment(/|$)#', 'stock.fulfillment.write', AccessLevel::WRITE],
        ['*', '#^/api/stock/item-templates(/|$)#', 'stock.items.write', AccessLevel::WRITE],
        ['POST', '#^/api/stock/items/[0-9]+/serial-assignments$#', 'stock.documents.write', AccessLevel::WRITE],
        ['*', '#^/api/stock/items(/|$)#', 'stock.items.write', AccessLevel::WRITE],
        ['*', '#^/api/stock/sets(/|$)#', 'stock.items.write', AccessLevel::WRITE],
        ['*', '#^/api/stock/receipt-import(/|$)#', 'stock.documents.write', AccessLevel::WRITE],
        ['*', '#^/api/stock/opening-import(/|$)#', 'stock.documents.write', AccessLevel::WRITE],
        ['*', '#^/api/stock/history-import(/|$)#', 'stock.documents.write', AccessLevel::WRITE],
        ['GET', '#^/api/stock/accounting-analytics$#', 'stock', AccessLevel::READ],
        ['PUT', '#^/api/stock/accounting-analytics$#', 'stock', AccessLevel::WRITE],
        ['*', '#^/api/stock/documents(/|$)#', 'stock.documents.write', AccessLevel::WRITE],
        ['*', '#^/api/stock/.*/close$#', 'stock.close', AccessLevel::WRITE],
        ['*', '#^/api/stock/takes(/|$)#', 'stock.take', AccessLevel::WRITE],
        // „U dodavatele" — nabídky dodavatelů; musí být PŘED catch-all pravidlem
        // ^/api/stock, jinak by zápis spadl pod obecné právo `stock`.
        ['*', '#^/api/stock/vendor-offers(/|$)#', 'stock.vendors.write', AccessLevel::WRITE],
        ['*', '#^/api/stock(/|$)#', 'stock', AccessLevel::WRITE],
        ['GET', '#^/api/eshop/integrations(/|$)#', 'eshop.integrations', AccessLevel::READ],
        ['*', '#^/api/eshop/integrations(/|$)#', 'eshop.integrations', AccessLevel::WRITE],
        // Shoptet: zápis objednávek je právo k prodejním objednávkám, import dokladů
        // zakládá vydané faktury. Akce navíc ověřuje i `eshop.write`.
        ['GET', '#^/api/eshop/shoptet(/|$)#', 'eshop', AccessLevel::READ],
        ['POST', '#^/api/eshop/shoptet/orders(/|$)#', 'stock.orders.write', AccessLevel::WRITE],
        ['POST', '#^/api/eshop/shoptet/documents/import$#', 'invoices.create', AccessLevel::WRITE],
        ['GET', '#^/api/eshop(/|$)#', 'eshop', AccessLevel::READ],
        ['POST', '#^/api/catalog/(products|prices)/batch$#', 'eshop', AccessLevel::READ],
        ['GET', '#^/api/catalog/facets$#', 'eshop', AccessLevel::READ],
        ['GET', '#^/api/catalog/changes$#', 'eshop', AccessLevel::READ],
        ['POST', '#^/api/catalog/exports$#', 'eshop', AccessLevel::READ],
        ['GET', '#^/api/catalog/exports/[0-9]+/download$#', 'eshop', AccessLevel::READ],
        ['*', '#^/api/eshop(/|$)#', 'eshop.write', AccessLevel::WRITE],
        // Platby kartou bez dokladu jsou bankovní data; nahrání účtenky zakládá přijatý doklad.
        ['GET', '#^/api/payment-cards/unmatched-payments$#', 'bank', AccessLevel::READ],
        ['POST', '#^/api/payment-cards/unmatched-payments/[0-9]+/receipt$#', 'purchase_invoices.scan', AccessLevel::WRITE],
        ['POST', '#^/api/payment-cards/unmatched-payments/[0-9]+/rematch$#', 'bank.match', AccessLevel::WRITE],
        // Účtování plateb kartou (nastavení, analytika karty, uzavření bez dokladu) je
        // zápis do účetnictví — stejné právo jako nastavení a zpracování GoPay.
        ['GET', '#^/api/payment-cards/settings$#', 'bank', AccessLevel::READ],
        ['PUT', '#^/api/payment-cards/settings$#', 'bank.post', AccessLevel::WRITE],
        ['PUT', '#^/api/payment-cards/[0-9]+/analytic$#', 'bank.post', AccessLevel::WRITE],
        ['POST', '#^/api/payment-cards/unmatched-payments/[0-9]+/write-off$#', 'bank.post', AccessLevel::WRITE],
        ['DELETE', '#^/api/payment-cards/unmatched-payments/[0-9]+/write-off$#', 'bank.post', AccessLevel::WRITE],
        // Evidence karet patří k nastavení bankovních účtů firmy.
        ['GET', '#^/api/payment-cards(/|$)#', 'settings.bank_accounts', AccessLevel::READ],
        ['*', '#^/api/payment-cards(/|$)#', 'settings.bank_accounts', AccessLevel::WRITE],
        // Kreditní karty: výpisy a pohyby jsou bankovní data, načtení výpisu je import banky,
        // nastavení účtování, analytika 231 a převod účtu jsou zápis do účetnictví, evidence
        // úvěrového účtu (název, limit, splátka) patří k nastavení bankovních účtů.
        ['GET', '#^/api/credit-cards(/|$)#', 'bank', AccessLevel::READ],
        ['POST', '#^/api/credit-cards/import$#', 'bank.import', AccessLevel::WRITE],
        ['POST', '#^/api/credit-cards/convert$#', 'bank.post', AccessLevel::WRITE],
        ['PUT', '#^/api/credit-cards/settings$#', 'bank.post', AccessLevel::WRITE],
        ['PUT', '#^/api/credit-cards/[0-9]+/(analytic|purchase-mode|clearing-analytic)$#', 'bank.post', AccessLevel::WRITE],
        ['POST', '#^/api/credit-cards/[0-9]+/(post-pending|opening)$#', 'bank.post', AccessLevel::WRITE],
        ['*', '#^/api/credit-cards(/|$)#', 'settings.bank_accounts', AccessLevel::WRITE],
        ['POST', '#^/api/logbook/.*/import#', 'logbook.import', AccessLevel::WRITE],
        ['DELETE', '#^/api/logbook(/|$)#', 'logbook.delete', AccessLevel::WRITE],
        ['POST', '#^/api/logbook/trips/bulk-delete$#', 'logbook.delete', AccessLevel::WRITE],
        ['GET', '#^/api/logbook(/|$)#', 'logbook', AccessLevel::READ],
        // Doplnění odhadu tachometru mění tankování, proto stejné právo jako jejich úprava.
        ['POST', '#^/api/logbook/fuelings/estimate-odometers$#', 'logbook.write', AccessLevel::WRITE],
        ['*', '#^/api/logbook(/|$)#', 'logbook.write', AccessLevel::WRITE],

        ['GET', '#^/api/settings/bank-connections/kb-plus/(registration|oauth)/callback$#', 'settings.bank_accounts', AccessLevel::WRITE],
        ['GET', '#^/api/settings/bank-connections/csas/oauth/callback$#', 'settings.bank_accounts', AccessLevel::WRITE],
        ['GET', '#^/api/settings/(bank-connections|currencies)(/|$)#', 'settings.bank_accounts', AccessLevel::READ],
        ['*', '#^/api/settings/(bank-accounts|bank-connections|currencies)(/|$)#', 'settings.bank_accounts', AccessLevel::WRITE],
        ['GET', '#^/api/settings/email-branding/preview$#', 'settings.branding', AccessLevel::READ],
        ['*', '#^/api/settings/(email-branding|supplier/logo)(/|$)#', 'settings.branding', AccessLevel::WRITE],
        ['GET', '#^/api/settings/ai-assist$#', 'settings.ai_provider', AccessLevel::READ],
        ['*', '#^/api/settings/.*/ai|^/api/settings/ai#', 'settings.ai_provider', AccessLevel::WRITE],
        // Trezor certifikátů se řídí oprávněním k podpisům, ne k firmě. Bez
        // tohohle pravidla propadne na obecný fallback `/api/settings` a hlídá
        // ho jiné oprávnění, než jaké kontroluje sama akce — dvě různá pravidla
        // na tentýž endpoint se dřív nebo později rozejdou.
        ['GET', '#^/api/settings/certificates(/|$)#', 'settings.signing', AccessLevel::READ],
        ['*', '#^/api/settings/certificates(/|$)#', 'settings.signing', AccessLevel::WRITE],
        // Datová schránka ze stejného důvodu jako trezor: certifikát ke schránce
        // je stejná třída tajemství jako podpisový klíč a akce samy kontrolují
        // `settings.signing`. Bez tohohle pravidla by na ně padl obecný fallback
        // `/api/settings` s jiným oprávněním.
        ['GET', '#^/api/settings/databox(/|$)#', 'settings.signing', AccessLevel::READ],
        ['*', '#^/api/settings/databox(/|$)#', 'settings.signing', AccessLevel::WRITE],
        ['GET', '#^/api/settings/(signing|pdf-signing)(/|$)#', 'settings.signing', AccessLevel::READ],
        ['*', '#^/api/settings/(signing|pdf-signing)(/|$)#', 'settings.signing', AccessLevel::WRITE],
        ['GET', '#^/api/settings/accounting-activation/status$#', 'settings.company', AccessLevel::READ],
        ['*', '#^/api/settings/accounting-activation(/|$)#', 'accounting.periods.manage', AccessLevel::WRITE],
        ['GET', '#^/api/settings(/|$)#', 'settings.company', AccessLevel::READ],
        ['*', '#^/api/settings(/|$)#', 'settings.company.write', AccessLevel::WRITE],

        ['GET', '#^/api/dashboard(/|$)#', 'dashboard', AccessLevel::READ],
        ['GET', '#^/api/(portfolio|crm)(/|$)#', 'dashboard.portfolio', AccessLevel::READ],
        ['PUT', '#^/api/portfolio/agendas/[0-9]+/[a-z_]+/(rule|period)$#', 'dashboard.portfolio', AccessLevel::READ],
        ['POST', '#^/api/portfolio/agendas/auto-setup$#', 'dashboard.portfolio', AccessLevel::READ],
        ['PUT', '#^/api/portfolio/obligations/watch-from$#', 'dashboard.portfolio', AccessLevel::READ],
        ['*', '#^/api/(portfolio|crm)(/|$)#', 'dashboard.portfolio', AccessLevel::WRITE],
        ['GET', '#^/api/(codebooks|expense-categories|revenue-categories|vat-classifications)(/|$)#', 'settings.company', AccessLevel::READ],
        ['*', '#^/api/(codebooks|expense-categories|revenue-categories|vat-classifications)(/|$)#', 'settings.company.write', AccessLevel::WRITE],
        // `GET /api/suppliers/{id}` s `profile` vrací jen bezpečný výřez firmy; plný detail
        // akce podmiňuje `settings.company` READ k aktuální firmě (SettingsAction::getSupplierById).
        ['GET', '#^/api/(suppliers|search|slug|locate)(/|$)#', 'profile', AccessLevel::READ],
        ['GET', '#^/api/branding-profiles$#', 'profile', AccessLevel::READ],
        ['GET', '#^/api/user/(filters|preferences|favorites)(/|$)#', 'profile', AccessLevel::READ],
        ['*', '#^/api/user/(filters|preferences|favorites)(/|$)#', 'profile', AccessLevel::WRITE],
        ['*', '#^/api/portal/purchase-invoice-submissions/cloud-settings(?:/|$)#', 'documents.submit', AccessLevel::WRITE],
        ['GET', '#^/api/portal/purchase-invoice-submissions(/|$)#', 'documents.submit', AccessLevel::WRITE],
        ['POST', '#^/api/portal/purchase-invoice-submissions(/|$)#', 'documents.submit', AccessLevel::WRITE],
        ['DELETE', '#^/api/portal/purchase-invoice-submissions/[0-9]+$#', 'documents.submit', AccessLevel::WRITE],
        ['GET', '#^/api/portal/document-requests$#', 'documents.submit', AccessLevel::READ],
        ['POST', '#^/api/portal/document-requests/[0-9]+/upload$#', 'documents.submit', AccessLevel::WRITE],
        ['GET', '#^/api/portal(/|$)#', 'profile', AccessLevel::READ],
        ['GET', '#^/api/work-report-billing-templates(/|$)#', 'price_list', AccessLevel::READ],
        ['*', '#^/api/work-report-billing-templates(/|$)#', 'price_list', AccessLevel::WRITE],
        ['POST', '#^/api/work-report-billing-preview$#', 'invoices', AccessLevel::READ],
        ['GET', '#^/api/(work-reports)(/|$)#', 'projects', AccessLevel::READ],
        ['*', '#^/api/(work-reports)(/|$)#', 'projects', AccessLevel::WRITE],
    ];

    /**
     * Výjimky ze superadmin fallbacku pro `/api/admin/*` — routy, které jsou prací
     * s daty firmy, ne konfigurací systému, a jejichž Action vrstva už oprávnění
     * sama deklaruje (`RequestAuthorization::allows`). Bez tohoto seznamu je
     * fallback níže zkratoval dřív, než se guard v akci vůbec dostal ke slovu:
     * `utilities.import` byl fakticky mrtvý klíč, protože ho nešlo uplatnit.
     *
     * Klíč i úroveň musí odpovídat guardu v příslušné akci — jinak by middleware
     * pustil dál request, který akce stejně odmítne (nebo naopak).
     *
     * Fail-closed: co se sem netrefí, spadne dál na SUPERADMIN jako dosud.
     * Vědomě sem nepatří konfigurace samotného systému (`/api/maintenance/*`,
     * uživatelé, role, licence) ani zbytek `/api/admin/*`.
     *
     * @var list<array{0:string,1:string,2:string,3:AccessLevel}>
     */
    private const ADMIN_RULES = [
        ['GET', '#^/api/admin/approvals$#', 'invoices.approval', AccessLevel::READ],
        ['GET', '#^/api/admin/bank-rule-templates(/|$)#', 'bank.rules', AccessLevel::READ],
        ['*', '#^/api/admin/bank-rule-templates(/|$)#', 'bank.rules', AccessLevel::WRITE],
        // Import dokladů (Pohoda XML / ISDOC, iDoklad, Fakturoid) — ImportAction,
        // Start{Idoklad,Fakturoid}ImportAction, ImportJobStatus/Cancel/DeleteImportJobAction.
        ['*', '#^/api/admin/webhooks(?:/|$)#', 'settings.company.write', AccessLevel::WRITE],
        ['POST',   '#^/api/admin/import$#', 'utilities.import', AccessLevel::WRITE],
        // Tatáž dávka na pozadí (StartFileImportAction) — stejné oprávnění jako
        // synchronní cesta, liší se jen tím, kdo import odbaví.
        ['POST',   '#^/api/admin/import/start$#', 'utilities.import', AccessLevel::WRITE],
        // Zahození importní dávky je MAZÁNÍ dokladů, ne import — proto právo mazat
        // faktury, ne `utilities.import`. Kdo smí nahrát, nesmí tím pádem i smazat.
        ['POST',   '#^/api/admin/import/batches/[A-Za-z0-9]+/delete$#', 'invoices.delete', AccessLevel::WRITE],
        ['POST',   '#^/api/admin/imports/(idoklad|fakturoid)/start$#', 'utilities.import', AccessLevel::WRITE],
        ['GET',    '#^/api/admin/imports/[0-9]+$#', 'utilities.import', AccessLevel::READ],
        ['GET',    '#^/api/admin/imports/[0-9]+/report$#', 'utilities.import', AccessLevel::READ],
        ['POST',   '#^/api/admin/imports/[0-9]+/cancel$#', 'utilities.import', AccessLevel::WRITE],
        ['DELETE', '#^/api/admin/imports/[0-9]+$#', 'utilities.import', AccessLevel::WRITE],
        // Průvodce „Přechod z Money S3" (MoneyS3MigrationAction) — stejné oprávnění jako
        // ostatní importy; převod zapisuje deník, proto nahrání i spuštění chce WRITE.
        ['POST',   '#^/api/admin/imports/myucto/uploads/(chunked|[a-f0-9]{16}/(chunks|complete|run))$#', 'utilities.import', AccessLevel::WRITE],
        ['GET',    '#^/api/admin/imports/myucto/runs(/[0-9]+)?$#', 'utilities.import', AccessLevel::WRITE],
        ['GET',    '#^/api/admin/imports/myucto/uploads/[a-f0-9]{16}$#', 'utilities.import', AccessLevel::WRITE],
        ['POST',   '#^/api/admin/imports/money-s3/uploads(/chunked|/[a-f0-9]+/(reports|start|chunks|complete))?$#', 'utilities.import', AccessLevel::WRITE],
        ['GET',    '#^/api/admin/imports/money-s3/(uploads/[a-f0-9]+|runs(/[0-9]+)?)$#', 'utilities.import', AccessLevel::READ],
        // Dávkový převod více záloh Money S3 (MoneyS3BatchAction) - stejná pravidla.
        ['POST',   '#^/api/admin/imports/money-s3/batch/(uploads/(chunked|[a-f0-9]{16}/(chunks|complete))|filings|start)$#', 'utilities.import', AccessLevel::WRITE],
        ['DELETE', '#^/api/admin/imports/money-s3/batch/(uploads/[a-f0-9]{16}|filings/[a-f0-9]{40})$#', 'utilities.import', AccessLevel::WRITE],
        ['GET',    '#^/api/admin/imports/money-s3/batch/(uploads|jobs(/[0-9]+)?)$#', 'utilities.import', AccessLevel::READ],
        // Průvodce „Přechod z POHODA" (PohodaMigrationAction) - stejná pravidla jako Money S3.
        ['POST',   '#^/api/admin/imports/pohoda/uploads(/chunked|/[a-f0-9]+/(start|chunks|complete))$#', 'utilities.import', AccessLevel::WRITE],
        ['GET',    '#^/api/admin/imports/pohoda/(uploads/[a-f0-9]+|runs(/[0-9]+)?|tool(/download)?)$#', 'utilities.import', AccessLevel::READ],
        ['GET',    '#^/api/admin/imports/abra-flexi/(connection|runs(/[0-9]+)?)$#', 'utilities.import', AccessLevel::WRITE],
        ['PUT',    '#^/api/admin/imports/abra-flexi/connection$#', 'utilities.import', AccessLevel::WRITE],
        ['DELETE', '#^/api/admin/imports/abra-flexi/connection$#', 'utilities.import', AccessLevel::WRITE],
        ['POST',   '#^/api/admin/imports/abra-flexi/(discover|start|sync|catalog)$#', 'utilities.import', AccessLevel::WRITE],
        // Průvodce „Přechod z PREMIER" (PremierMigrationAction) - stejná pravidla jako POHODA/Money S3.
        ['POST',   '#^/api/admin/imports/premier/uploads(/chunked|/[a-f0-9]+/(start|chunks|complete))$#', 'utilities.import', AccessLevel::WRITE],
        ['GET',    '#^/api/admin/imports/premier/(uploads/[a-f0-9]+|runs(/[0-9]+)?)$#', 'utilities.import', AccessLevel::READ],
        // Smazání protokolu zkoušky nanečisto (AbstractMigrationAction::deleteRun) - stejné právo jako spuštění.
        ['DELETE', '#^/api/admin/imports/(money-s3|pohoda|premier)/runs/[0-9]+$#', 'utilities.import', AccessLevel::WRITE],
        ['POST',   '#^/api/admin/imports/stereo-nx/uploads(/chunked|/[a-f0-9]{32}/(chunks|complete|preview|run))$#', 'utilities.import', AccessLevel::WRITE],
        ['GET',    '#^/api/admin/imports/stereo-nx/uploads(/[a-f0-9]{32}(/runs/[0-9]+(/pdf)?)?)?$#', 'utilities.import', AccessLevel::READ],
        ['DELETE', '#^/api/admin/imports/stereo-nx/uploads/[a-f0-9]{32}$#', 'utilities.import', AccessLevel::WRITE],
        // Credentials importních integrací — {Idoklad,Fakturoid}CredentialsAction hlídají
        // WRITE i u `status` (odpověď prozrazuje, že je integrace nastavená).
        ['*', '#^/api/admin/imports/(idoklad|fakturoid)/credentials$#', 'utilities.import', AccessLevel::WRITE],
        // AI extrakce z PDF — sdílí oprávnění s tou stranou dokladů, do které zapisuje
        // (AiExtractPdfAction = přijaté, AiExtractPdfIssuedAction = vystavené).
        ['POST', '#^/api/admin/imports/ai-extract-pdf$#', 'purchase_invoices.extract', AccessLevel::WRITE],
        ['POST', '#^/api/admin/imports/ai-extract-pdf-issued$#', 'invoices.create', AccessLevel::WRITE],
        ['GET', '#^/api/admin/imports/ai-extract-pdf/status$#', 'purchase_invoices.extract', AccessLevel::WRITE],
        ['GET', '#^/api/admin/imports/ai-extract-pdf-issued/status$#', 'invoices.create', AccessLevel::WRITE],
        // Klíče k AI poskytovatelům sem vědomě NEPATŘÍ — zůstávají superadmin-only
        // (F7, viz F7NestedRbacTest). Guard `settings.ai_provider` v akcích je druhá
        // vrstva pro volání mimo middleware, ne pozvánka pustit sem účetní.
    ];

    public function match(string $method, string $path): ?RoutePermission
    {
        $method = strtoupper($method);
        if (in_array($method, ['GET', 'HEAD', 'POST'], true) && preg_match('#^/api/purchase-invoices/[0-9]+/workflow-discussion$#D', $path)) {
            return new RoutePermission(self::PERMISSION, 'purchase_invoices.approve', AccessLevel::READ, ['purchase_invoices']);
        }
        if (in_array($method, ['GET', 'HEAD'], true) && $path === '/api/procurement/settings') {
            return new RoutePermission(self::PERMISSION, 'purchase_invoices', AccessLevel::READ, ['purchase_invoices.approve', 'settings.company.write']);
        }
        if (in_array($method, ['GET', 'HEAD'], true) && preg_match('#^/api/procurement/documents/[0-9]+$#D', $path)) {
            return new RoutePermission(self::PERMISSION, 'purchase_invoices', AccessLevel::READ, ['purchase_invoices.approve']);
        }
        if (in_array($method, ['GET', 'HEAD'], true) && $path === '/api/purchase-invoice-approvals/count') {
            return new RoutePermission(self::PERMISSION, 'purchase_invoices.approve', AccessLevel::READ, ['purchase_invoices']);
        }
        if (in_array($method, ['GET', 'HEAD'], true) && $path === '/api/eet/capabilities') {
            return new RoutePermission(self::PERMISSION, 'eet', AccessLevel::READ, ['pos.gastro', 'pos.kitchen']);
        }
        // I čtecí POST widgetů i osobní UI preference musí vyřešit efektivní roli aktivní firmy.
        // READ u osobní preference nepovoluje obchodní zápis; demo hlídá middleware.
        if ((in_array($method, ['GET', 'HEAD'], true) && $path === '/api/dashboard-widgets/catalog')
            || ($method === 'POST' && $path === '/api/dashboard-widgets/query')
            || (in_array($method, ['GET', 'HEAD', 'PUT', 'DELETE'], true)
                && preg_match('#^/api/user/dashboard-layouts/(home|portal)$#D', $path) === 1)) {
            return new RoutePermission(self::PERMISSION, 'profile', AccessLevel::READ, ['dashboard']);
        }
        if (in_array($method, ['GET', 'HEAD'], true) && preg_match('#^/api/document-collections(?:/[0-9]+)?$#D', $path) === 1) {
            return new RoutePermission(self::PERMISSION, 'documents.requests', AccessLevel::READ, ['documents.submit']);
        }
        if (InstanceAdminRoutePolicy::isTechnicalEndpoint($method, $path)) {
            return new RoutePermission(self::INSTANCE_ADMIN);
        }
        if ($path === '/api/mcp/settings' && $method !== 'GET') {
            return new RoutePermission(self::SUPERADMIN);
        }
        if ($path === '/api/mcp/diagnostics') {
            return new RoutePermission(self::SUPERADMIN);
        }
        if (preg_match('#^/api/mcp/grants/[0-9]+$#', $path) === 1) {
            return new RoutePermission(self::SELF_SERVICE);
        }
        if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)
            && preg_match('#^/api/(settings/(vat-rates|units|countries)|accounting/repo-rates)(/|$)#', $path) === 1
        ) {
            return new RoutePermission(self::SUPERADMIN);
        }
        if (in_array($path, self::PUBLIC_PATHS, true) || str_starts_with($path, '/api/public/')) {
            return new RoutePermission(self::PUBLIC);
        }
        if (in_array($path, self::SELF_PATHS, true)) {
            return new RoutePermission(self::SELF_SERVICE);
        }
        if (in_array($method, ['GET', 'HEAD', 'PUT'], true) && $path === '/api/user/preferences/notifications.company_messages_email') {
            return new RoutePermission(self::SELF_SERVICE);
        }
        if (in_array($method, ['GET', 'HEAD'], true) && preg_match('#^/api/locate/company_message_topic/[0-9]+$#D', $path) === 1) {
            return new RoutePermission(self::SELF_SERVICE);
        }
        // Správa vlastních přístupových klíčů (přejmenování, smazání, zkušební ověření)
        // je self-service — vazba na přihlášeného uživatele se kontroluje až v akci
        // podle ID klíče.
        if (preg_match('#^/api/auth/webauthn/credentials/[0-9]+(/test/(options|verify))?$#', $path) === 1
            || preg_match('#^/api/auth/oidc/identities/[0-9]+$#D', $path) === 1
        ) {
            return new RoutePermission(self::SELF_SERVICE);
        }
        if ($path === '/api/auth/setup-sample') {
            return new RoutePermission(self::SUPERADMIN);
        }
        if (str_starts_with($path, '/api/admin/') || str_starts_with($path, '/api/maintenance/')) {
            foreach (self::ADMIN_RULES as [$ruleMethod, $pattern, $key, $level]) {
                if (($ruleMethod === '*' || $ruleMethod === $method) && preg_match($pattern, $path) === 1) {
                    return new RoutePermission(self::PERMISSION, $key, $level);
                }
            }
            return new RoutePermission(self::SUPERADMIN);
        }
        // ⚠️ Dunning stav (co dlužím, dokdy, kde zaplatit) je jediná výjimka
        // z licenční superadmin brány: admin, který instalaci spravuje, musí
        // vidět, že se nezdařila platba — jinak se to dozví až tím, že aplikace
        // přestane fungovat. Rozsah drží {@see BillingSnapshot::dunning()},
        // klientské účty odmítá sama akce ({@see LicenseBillingAction}).
        if ($method === 'GET' && $path === '/api/license/billing') {
            return new RoutePermission(self::SELF_SERVICE);
        }
        // Licencování a aktivace (E4) — admin only.
        if (str_starts_with($path, '/api/license/') || $path === '/api/license-usage') {
            return new RoutePermission(self::SUPERADMIN);
        }
        // Výběr položky v dokladu nesmí vyžadovat správu ceníku. Celý seznam
        // zákaznických výjimek ale patří výhradně ke čtení ceníku.
        if (preg_match('#^/api/price-list-items(/|$)#', $path) === 1) {
            $read = in_array($method, ['GET', 'HEAD'], true);
            $picker = $read && preg_match('#^/api/price-list-items(?:/(?:pos-picker|pos-categories|[0-9]+(?:/(?:prices|resolve))?))?$#D', $path) === 1;
            return new RoutePermission(self::PERMISSION, 'price_list', $read ? AccessLevel::READ : AccessLevel::WRITE,
                $picker ? ['invoices', 'recurring'] : []);
        }
        if (in_array($method, ['GET', 'HEAD'], true) && $path === '/api/work-report-billing-templates') {
            return new RoutePermission(self::PERMISSION, 'price_list', AccessLevel::READ, ['invoices', 'projects']);
        }
        if ($method === 'GET' && preg_match('#^/api/codebooks/(currencies|units|vat-rates)$#D', $path) === 1) {
            return new RoutePermission(self::PERMISSION, 'settings.company', AccessLevel::READ,
                $path === '/api/codebooks/currencies' ? ['price_list', 'stock', 'projects'] : ['price_list', 'stock']);
        }
        if ($method === 'GET' && $path === '/api/settings/nace-codes') {
            return new RoutePermission(self::PERMISSION, 'settings.company', AccessLevel::READ, ['eet.settings']);
        }
        // Náhled převzetí do nové firmy patří k zakládání firmy, proto stejná brána.
        if (($method === 'POST' && $path === '/api/suppliers')
            || ($method === 'GET' && $path === '/api/suppliers/carry-over')) {
            return new RoutePermission(self::ADMIN_PLUS);
        }
        if (($method !== 'GET' && preg_match('#^/api/suppliers(/[0-9]+)?$#', $path) === 1)
            || ($method === 'GET' && preg_match('#^/api/suppliers/[0-9]+/delete-preview$#D', $path) === 1)) {
            return new RoutePermission(self::SUPERADMIN);
        }
        // Klientský archiv je úzká alternativa k internímu čtení výkazů.
        // Whitelist současně zabrání tomu, aby nová routa automaticky zdědila
        // klientská práva z obecného fallbacku podání.
        if (preg_match('#^/api/reports/submissions(?:/|$)#D', $path) === 1) {
            if ($method === 'GET' && ClientTaxSubmissionPolicy::allowsRoute($method, $path)) {
                if ($path === '/api/reports/submissions/epo-credentials') {
                    return new RoutePermission(self::PERMISSION, 'reports.submit', AccessLevel::WRITE);
                }
                $key = $path === '/api/reports/submissions/settings'
                    ? 'reports.submit'
                    : (preg_match('#/(?:xml|pdf|download)$#D', $path) === 1 ? 'reports.export' : 'reports');
                return new RoutePermission(self::PERMISSION, $key, AccessLevel::READ,
                    $path === '/api/reports/submissions/settings'
                        ? ['reports.submissions', 'reports.submissions.manage']
                        : ['reports.submissions']);
            }
            if ($method === 'PUT' && in_array($path, [
                '/api/reports/submissions/settings', '/api/reports/submissions/isds-routes',
            ], true)) {
                return new RoutePermission(self::PERMISSION, 'reports.submissions.manage', AccessLevel::WRITE, ['reports.submit']);
            }
        }
        foreach (self::RULES as [$ruleMethod, $pattern, $key, $level]) {
            if (($ruleMethod === '*' || $ruleMethod === $method) && preg_match($pattern, $path) === 1) {
                return new RoutePermission(self::PERMISSION, $key, $level);
            }
        }
        return null;
    }
}

final class RoutePermission
{
    public function __construct(
        public readonly string $kind,
        public readonly ?string $key = null,
        public readonly AccessLevel $minimum = AccessLevel::NONE,
        /** @var list<string> Další oprávnění se stejnou minimální úrovní (OR). */
        public readonly array $alternativeKeys = [],
    ) {}
}
