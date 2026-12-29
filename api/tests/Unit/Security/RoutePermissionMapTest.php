<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Security;

use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\PermissionCatalog;
use MyInvoice\Security\RoutePermissionMap;
use PHPUnit\Framework\TestCase;

final class RoutePermissionMapTest extends TestCase
{
    public function testNaceCodebookSupportsEetSettingsWithoutCompanySettings(): void
    {
        $map = new RoutePermissionMap();
        $read = $map->match('GET', '/api/settings/nace-codes');

        self::assertSame('settings.company', $read?->key);
        self::assertSame(AccessLevel::READ, $read?->minimum);
        self::assertSame(['eet.settings'], $read?->alternativeKeys);
        self::assertSame([], $map->match('GET', '/api/settings/supplier')?->alternativeKeys);
        self::assertSame([], $map->match('PUT', '/api/settings/nace-codes')?->alternativeKeys);
    }

    public function testSpecificActionsPrecedeModuleFallbacks(): void
    {
        $map = new RoutePermissionMap();
        $cases = [
            ['PUT', '/api/purchase-invoices/cash-intake/settings', 'settings.company.write', AccessLevel::WRITE],
            ['POST', '/api/purchase-invoices/cash-intake/preview', 'cash.document.write', AccessLevel::WRITE],
            ['POST', '/api/purchase-invoices/cash-intake/process', 'cash.document.write', AccessLevel::WRITE],
            ['POST', '/api/stock/items/7/serial-assignments', 'stock.documents.write', AccessLevel::WRITE],
            ['GET', '/api/settings/client/invoice-defaults', 'settings.invoice_defaults', AccessLevel::WRITE],
            ['PUT', '/api/settings/client/invoice-defaults', 'settings.invoice_defaults', AccessLevel::WRITE],
            ['POST', '/api/accounting/assets/7/depreciation/revision', 'assets.depreciation', AccessLevel::WRITE],
            ['POST', '/api/accounting/assets/7/depreciation/revision/preview', 'assets.depreciation', AccessLevel::WRITE],
            ['POST', '/api/recurring/7/reschedule', 'recurring', AccessLevel::WRITE],
            ['POST', '/api/invoices/7/issue', 'invoices.issue', AccessLevel::WRITE],
            ['POST', '/api/invoices/7/send', 'invoices.send', AccessLevel::WRITE],
            ['POST', '/api/invoices/bulk-reminder', 'invoices.reminder', AccessLevel::WRITE],
            ['POST', '/api/invoices/bulk-reissue', 'invoices.clone', AccessLevel::WRITE],
            ['DELETE', '/api/invoices/7', 'invoices.delete', AccessLevel::WRITE],
            ['GET', '/api/invoices/7', 'invoices', AccessLevel::READ],
            ['GET', '/api/invoices/7/tax-document-advance-candidates', 'invoices', AccessLevel::READ],
            ['POST', '/api/invoices/7/tax-document-advance', 'invoices', AccessLevel::WRITE],
            ['DELETE', '/api/invoices/7/tax-document-advance', 'invoices', AccessLevel::WRITE],
            ['GET', '/api/purchase-invoices/payment-orders/history', 'purchase_invoices.payment_orders', AccessLevel::READ],
            ['POST', '/api/purchase-invoices/scan-inbox', 'purchase_invoices.scan', AccessLevel::WRITE],
            ['POST', '/api/purchase-invoices/import-structured', 'purchase_invoices.create', AccessLevel::WRITE],
            ['POST', '/api/purchase-invoices/import-ai', 'purchase_invoices.extract', AccessLevel::WRITE],
            ['GET', '/api/purchase-invoice-submissions', 'documents.inbox', AccessLevel::READ],
            ['POST', '/api/purchase-invoice-submissions', 'documents.inbox', AccessLevel::WRITE],
            ['DELETE', '/api/purchase-invoice-submissions/7', 'documents.inbox.delete', AccessLevel::WRITE],
            ['GET', '/api/purchase-invoice-submissions/7/preview', 'documents.inbox', AccessLevel::READ],
            ['GET', '/api/purchase-invoice-submissions/email-status', 'documents.inbox', AccessLevel::READ],
            ['POST', '/api/purchase-invoice-submissions/email-oversized/7/dismiss', 'documents.inbox', AccessLevel::WRITE],
            ['POST', '/api/purchase-invoice-submissions/7/extract', 'documents.inbox', AccessLevel::WRITE],
            ['GET', '/api/portal/purchase-invoice-submissions', 'documents.submit', AccessLevel::WRITE],
            ['GET', '/api/portal/purchase-invoice-submissions/7/preview', 'documents.submit', AccessLevel::WRITE],
            ['POST', '/api/portal/purchase-invoice-submissions/7/resubmit', 'documents.submit', AccessLevel::WRITE],
            ['GET', '/api/portal/document-requests', 'documents.submit', AccessLevel::READ],
            ['POST', '/api/portal/document-requests/7/upload', 'documents.submit', AccessLevel::WRITE],
            ['DELETE', '/api/purchase-invoices/7/link-advance', 'purchase_invoices', AccessLevel::WRITE],
            ['DELETE', '/api/purchase-invoices/7/advance-suggestion', 'purchase_invoices', AccessLevel::WRITE],
            ['DELETE', '/api/purchase-invoices/7/pdf', 'purchase_invoices', AccessLevel::WRITE],
            // Schvalování manažerem střediska (F6): rozhodnutí stačí na úrovni čtení,
            // aby šlo oprávnění dát i roli jen pro čtení.
            ['GET', '/api/purchase-invoice-approvals', 'purchase_invoices.approve', AccessLevel::READ],
            ['GET', '/api/purchase-invoice-approvals/count', 'purchase_invoices.approve', AccessLevel::READ],
            ['POST', '/api/purchase-invoice-approvals/7/decide', 'purchase_invoices.approve', AccessLevel::READ],
            ['POST', '/api/purchase-invoice-approvals/7/remind', 'purchase_invoices.transition', AccessLevel::WRITE],
            ['GET', '/api/purchase-invoices/7/approvals', 'purchase_invoices', AccessLevel::READ],
            ['POST', '/api/purchase-invoices/7/approvals/request', 'purchase_invoices.transition', AccessLevel::WRITE],
            ['POST', '/api/purchase-invoices/7/approvals/cancel', 'purchase_invoices.transition', AccessLevel::WRITE],
            ['GET', '/api/projects/7/work-report-link', 'clients.public_links', AccessLevel::READ],
            ['GET', '/api/projects/7/work-report-link/recipients', 'clients.public_links', AccessLevel::READ],
            ['POST', '/api/projects/7/work-report-link/send', 'clients.public_links', AccessLevel::WRITE],
            ['DELETE', '/api/projects/7/work-report-link', 'clients.public_links', AccessLevel::WRITE],
            ['GET', '/api/clients/7/work-report-link', 'clients.public_links', AccessLevel::READ],
            ['POST', '/api/clients/7/work-report-link/send', 'clients.public_links', AccessLevel::WRITE],
            ['GET', '/api/reports/monthly-export/preview', 'reports.export', AccessLevel::READ],
            ['POST', '/api/reports/monthly-export/start', 'reports.export', AccessLevel::WRITE],
            ['POST', '/api/reports/monthly-export/jobs/7/cancel', 'reports.export', AccessLevel::WRITE],
            ['DELETE', '/api/reports/monthly-export/jobs/7', 'reports.export', AccessLevel::WRITE],
            ['GET', '/api/reports/submissions/settings', 'reports.submit', AccessLevel::READ],
            ['GET', '/api/reports/submissions/7/artifacts/9/download', 'reports.export', AccessLevel::READ],
            ['POST', '/api/accounting/periods/4/close', 'accounting.periods.close', AccessLevel::WRITE],
            ['POST', '/api/accounting/assets/4/dispose', 'assets.dispose', AccessLevel::WRITE],
            ['POST', '/api/accounting/cash-documents', 'cash.document.write', AccessLevel::WRITE],
            ['GET', '/api/property/service-lifecycles', 'property', AccessLevel::READ],
            ['GET', '/api/property/service-lifecycles/choices', 'property', AccessLevel::READ],
            ['GET', '/api/property/service-lifecycles/sources/estimates', 'property', AccessLevel::READ],
            ['GET', '/api/property/service-lifecycles/7', 'property', AccessLevel::READ],
            ['POST', '/api/property/service-lifecycles/preview/start', 'property.settlements.manage', AccessLevel::WRITE],
            ['POST', '/api/property/service-lifecycles/preview/start_opening', 'property.settlements.manage', AccessLevel::WRITE],
            ['POST', '/api/property/service-lifecycles/preview/unwind', 'property.settlements.unwind', AccessLevel::WRITE],
            ['POST', '/api/property/service-lifecycles/preview/finalize', 'property.settlements.post', AccessLevel::WRITE],
            ['POST', '/api/property/service-lifecycles/commands/start', 'property.settlements.manage', AccessLevel::WRITE],
            ['POST', '/api/property/service-lifecycles/commands/start_opening', 'property.settlements.manage', AccessLevel::WRITE],
            ['POST', '/api/property/service-lifecycles/commands/unwind', 'property.settlements.unwind', AccessLevel::WRITE],
            ['POST', '/api/property/service-lifecycles/policies', 'property.settlements.manage', AccessLevel::WRITE],
            ['POST', '/api/property/service-settlements/12/objections', 'property.settlements.manage', AccessLevel::WRITE],
            ['POST', '/api/property/service-settlements/objections/3/resolve', 'property.settlements.manage', AccessLevel::WRITE],
            ['POST', '/api/property/service-lifecycles/commands/finalize', 'property.settlements.post', AccessLevel::WRITE],
            ['GET', '/api/property/payments/debts', 'property', AccessLevel::READ],
            ['GET', '/api/property/payments/debts/7', 'property', AccessLevel::READ],
            ['GET', '/api/property/payments/source', 'property', AccessLevel::READ],
            ['GET', '/api/property/payments/candidates', 'property', AccessLevel::READ],
            ['GET', '/api/property/payments/context', 'property', AccessLevel::READ],
            ['GET', '/api/property/payments/history', 'property', AccessLevel::READ],
            ['GET', '/api/property/payments/card', 'property', AccessLevel::READ],
            ['POST', '/api/property/payments/source-revisions/preview', 'property.payments.manage', AccessLevel::WRITE],
            ['POST', '/api/property/payments/source-revisions/confirm', 'property.payments.post', AccessLevel::WRITE],
            ['POST', '/api/property/payments/preview', 'property.payments.manage', AccessLevel::WRITE],
            ['POST', '/api/property/payments/confirm', 'property.payments.post', AccessLevel::WRITE],
            ['POST', '/api/property/payments/debts/register', 'property.payments.manage', AccessLevel::WRITE],
            ['POST', '/api/property/payments/debts/7/accessories', 'property.payments.manage', AccessLevel::WRITE],
            ['POST', '/api/property/payments/credits/7/reserve', 'property.payments.manage', AccessLevel::WRITE],
            ['POST', '/api/property/payments/reservations/7/cancel', 'property.payments.manage', AccessLevel::WRITE],
            ['POST', '/api/property/payments/reservations/7/cancel-submission', 'property.payments.manage', AccessLevel::WRITE],
            ['POST', '/api/property/payments/reservations/abo/preview', 'property.payments.manage', AccessLevel::WRITE],
            ['POST', '/api/property/payments/reservations/abo/confirm', 'property.payments.manage', AccessLevel::WRITE],
            ['POST', '/api/property/payments/reservations/abo/9/download', 'property.payments.manage', AccessLevel::WRITE],
            ['POST', '/api/property/payments/setoffs/preview', 'property.payments.manage', AccessLevel::WRITE],
            ['POST', '/api/property/payments/setoffs/confirm', 'property.payments.post', AccessLevel::WRITE],
            ['POST', '/api/property/payments/corrections/preview', 'property.payments.manage', AccessLevel::WRITE],
            ['POST', '/api/property/payments/corrections/confirm', 'property.payments.post', AccessLevel::WRITE],
            ['POST', '/api/property/payments/operations/7/reverse', 'property.payments.reverse', AccessLevel::WRITE],
            ['POST', '/api/property/payments/corrections/7/reverse', 'property.payments.reverse', AccessLevel::WRITE],
            ['GET', '/api/accounting/bank-accounts', 'accounting', AccessLevel::READ],
            ['PATCH', '/api/accounting/bank-accounts/7', 'accounting', AccessLevel::WRITE],
            ['GET', '/api/accounting/bank-posting-unposted', 'bank.rules', AccessLevel::READ],
            ['GET', '/api/accounting/bank-posting-unposted/count', 'bank.rules', AccessLevel::READ],
            // #136: přehled všech pohybů patří k výpisům, ne k účetnictví.
            ['GET', '/api/bank-transactions', 'bank', AccessLevel::READ],
            // §DM — pravidla klasifikace výdaje spadají pod fallback `accounting`; role
            // „client" ho nemá, takže na ně (včetně GETů bez self-checku v Action) nedosáhne.
            ['GET', '/api/accounting/expense-rules', 'accounting', AccessLevel::READ],
            ['POST', '/api/accounting/expense-rules', 'accounting', AccessLevel::WRITE],
            ['PUT', '/api/accounting/expense-rules/7', 'accounting', AccessLevel::WRITE],
            ['DELETE', '/api/accounting/expense-rules/7', 'accounting', AccessLevel::WRITE],
            ['GET', '/api/accounting/purchase-invoices/7/expense-suggestions', 'accounting', AccessLevel::READ],
            ['GET', '/api/accounting/setup-assistant', 'accounting', AccessLevel::READ],
            ['POST', '/api/accounting/setup-assistant/analysis', 'accounting.templates', AccessLevel::WRITE],
            ['PUT', '/api/accounting/setup-assistant/runs/7/proposals/9', 'accounting.templates', AccessLevel::WRITE],
            ['POST', '/api/accounting/setup-assistant/runs/7/approve', 'accounting.templates', AccessLevel::WRITE],
            ['POST', '/api/accounting/setup-assistant/runs/7/approval-preview', 'accounting.templates', AccessLevel::WRITE],
            ['POST', '/api/accounting/setup-assistant/runs/7/reject', 'accounting.templates', AccessLevel::WRITE],
            ['POST', '/api/accounting/setup-assistant/bundles/7/reclassification', 'accounting.journal.post', AccessLevel::WRITE],
            ['POST', '/api/accounting/setup-assistant/jobs/7/cancel', 'accounting', AccessLevel::READ],
            ['POST', '/api/accounting/setup-assistant/jobs/7/rollback', 'accounting.journal.post', AccessLevel::WRITE],
            ['DELETE', '/api/accounting/setup-assistant/jobs/7/snapshot', 'accounting.journal.post', AccessLevel::WRITE],
            ['POST', '/api/stock/takes/4/close', 'stock.close', AccessLevel::WRITE],
            ['POST', '/api/stock/intrastat/preview', 'stock', AccessLevel::READ],
            ['POST', '/api/stock/intrastat/export', 'stock', AccessLevel::READ],
            ['GET', '/api/settings/currencies', 'settings.bank_accounts', AccessLevel::READ],
            ['POST', '/api/settings/currencies', 'settings.bank_accounts', AccessLevel::WRITE],
            ['GET', '/api/settings/email-branding/preview', 'settings.branding', AccessLevel::READ],
            ['POST', '/api/settings/email-branding/logo', 'settings.branding', AccessLevel::WRITE],
            // Klientsky delegovatelná provozní nastavení mají vlastní přesný allowlist.
            // Nikdy nesmí propadnout na široké settings.company.write, které otevírá
            // i daňové, účetní a právně významné údaje dodavatele.
            ['GET', '/api/settings/client/signing', 'settings.signing_profiles', AccessLevel::WRITE],
            ['POST', '/api/settings/client/signing/profiles', 'settings.signing_profiles', AccessLevel::WRITE],
            ['GET', '/api/settings/client/signing/profiles/7/credentials/certificate', 'settings.signing_profiles', AccessLevel::WRITE],
            ['PUT', '/api/settings/client/signing/profiles/7/credentials/certificate', 'settings.signing_profiles', AccessLevel::WRITE],
            ['DELETE', '/api/settings/client/signing/profiles/7', 'settings.signing_profiles', AccessLevel::WRITE],
            ['GET', '/api/settings/client/pdf-signing', 'settings.signing_profiles', AccessLevel::WRITE],
            ['PUT', '/api/settings/client/pdf-signing/output-settings', 'settings.signing_profiles', AccessLevel::WRITE],
            ['POST', '/api/settings/client/pdf-signing/test', 'settings.signing_profiles', AccessLevel::WRITE],
            ['GET', '/api/settings/client/email-profiles', 'settings.email_profiles', AccessLevel::WRITE],
            ['POST', '/api/settings/client/email-profiles', 'settings.email_profiles', AccessLevel::WRITE],
            ['GET', '/api/settings/client/email-templates', 'settings.email_templates', AccessLevel::WRITE],
            ['PUT', '/api/settings/client/email-templates/invoice_send/cs', 'settings.email_templates', AccessLevel::WRITE],
            ['DELETE', '/api/settings/client/email-templates/invoice_send/en', 'settings.email_templates', AccessLevel::WRITE],
            ['POST', '/api/settings/client/email-templates/invoice_send/cs/preview', 'settings.email_templates', AccessLevel::WRITE],
            ['GET', '/api/settings/email-templates', 'settings.email_templates', AccessLevel::WRITE],
            ['POST', '/api/settings/email-templates/invoice_send/cs/preview', 'settings.email_templates', AccessLevel::WRITE],
            ['POST', '/api/settings/client/email-profiles/7/imap-test', 'settings.email_profiles', AccessLevel::WRITE],
            ['GET', '/api/settings/client/branding', 'settings.branding', AccessLevel::WRITE],
            ['PUT', '/api/settings/client/branding', 'settings.branding', AccessLevel::WRITE],
            ['POST', '/api/settings/client/branding/profiles/7/logo', 'settings.branding', AccessLevel::WRITE],
            ['DELETE', '/api/settings/client/branding/profiles/default', 'settings.branding', AccessLevel::WRITE],
            ['DELETE', '/api/settings/branding-profiles/default', 'settings.branding', AccessLevel::WRITE],
            ['GET', '/api/settings/client/payment-qr', 'settings.payment_qr', AccessLevel::WRITE],
            ['PUT', '/api/settings/client/payment-qr', 'settings.payment_qr', AccessLevel::WRITE],
            ['PUT', '/api/settings/supplier', 'settings.company.write', AccessLevel::WRITE],
            ['GET', '/api/settings/accounting-activation/status', 'settings.company', AccessLevel::READ],
            ['POST', '/api/settings/accounting-activation/start', 'accounting.periods.manage', AccessLevel::WRITE],
            ['GET', '/api/price-list-items', 'price_list', AccessLevel::READ],
            ['GET', '/api/price-list-items/7/resolve', 'price_list', AccessLevel::READ],
            ['GET', '/api/bank-statements/7/match-suggestions', 'bank', AccessLevel::READ],
            ['GET', '/api/bank-match-suggestions', 'bank', AccessLevel::READ],
            ['POST', '/api/bank-match-suggestions/7/accept', 'bank.match', AccessLevel::WRITE],
            ['POST', '/api/bank-match-suggestions/7/reject', 'bank.match', AccessLevel::WRITE],
            ['GET', '/api/payroll/capabilities', 'payroll', AccessLevel::READ],
            ['GET', '/api/payroll/operational-health', 'payroll', AccessLevel::READ],
            ['GET', '/api/payroll/operational-reconciliation', 'payroll', AccessLevel::READ],
            ['GET', '/api/payroll/operational-reconciliation/issues/42', 'payroll', AccessLevel::READ],
            ['POST', '/api/payroll/operational-reconciliation/sweep', 'payroll', AccessLevel::WRITE],
            ['GET', '/api/payroll/components/jmhz-targets', 'payroll', AccessLevel::READ],
            ['GET', '/api/payroll/components/jmhz-mappings', 'payroll', AccessLevel::READ],
            ['GET', '/api/payroll/components/42/jmhz-mapping', 'payroll', AccessLevel::READ],
            ['PUT', '/api/payroll/components/42/jmhz-mapping', 'payroll.inputs.write', AccessLevel::WRITE],
            ['DELETE', '/api/payroll/components/42/jmhz-mapping', 'payroll.inputs.write', AccessLevel::WRITE],
            ['GET', '/api/payroll/people', 'payroll', AccessLevel::READ],
            ['POST', '/api/payroll/people', 'payroll.person.write', AccessLevel::WRITE],
            ['GET', '/api/payroll/people/42', 'payroll', AccessLevel::READ],
            ['GET', '/api/payroll/people/42/profile', 'payroll', AccessLevel::READ],
            ['PUT', '/api/payroll/people/42/profile', 'payroll.person.write', AccessLevel::WRITE],
            ['PUT', '/api/payroll/people/42/quick-edit', 'payroll.person.write', AccessLevel::WRITE],
            ['POST', '/api/payroll/people/42/sensitive-reveal', 'payroll.person.read_sensitive', AccessLevel::READ],
            ['POST', '/api/payroll/people/42/employments', 'payroll.employment.write', AccessLevel::WRITE],
            ['GET', '/api/payroll/insolvency/people/42/month/2026-08/options', 'payroll.insolvency', AccessLevel::READ],
            ['GET', '/api/payroll/insolvency/people/42/month/2026-08/evidence', 'payroll.insolvency', AccessLevel::READ],
            ['PUT', '/api/payroll/insolvency/people/42/month/2026-08/evidence', 'payroll.insolvency', AccessLevel::WRITE],
            ['POST', '/api/payroll/insolvency/people/42/month/2026-08/commands/cancel', 'payroll.insolvency', AccessLevel::WRITE],
            ['POST', '/api/payroll/enforcement/cooperation/requests/import', 'payroll.enforcement.cooperation', AccessLevel::WRITE],
            ['GET', '/api/payroll/enforcement/cooperation/candidates', 'payroll.enforcement.cooperation', AccessLevel::READ],
            ['GET', '/api/payroll/enforcement/cooperation/requests/42', 'payroll.enforcement.cooperation', AccessLevel::READ],
            ['POST', '/api/payroll/enforcement/cooperation/requests/42/preview', 'payroll.enforcement.cooperation', AccessLevel::WRITE],
            ['POST', '/api/payroll/enforcement/cooperation/requests/42/responses', 'payroll.enforcement.cooperation', AccessLevel::WRITE],
            ['POST', '/api/payroll/enforcement/cooperation/responses/42/enqueue', 'payroll.enforcement.cooperation', AccessLevel::WRITE],
            ['GET', '/api/payroll/submissions/regzel/profile', 'payroll.submissions', AccessLevel::READ],
            ['PUT', '/api/payroll/submissions/regzel/profile', 'payroll.submissions', AccessLevel::WRITE],
            ['POST', '/api/payroll/submissions/regzel/prepare', 'payroll.submissions', AccessLevel::WRITE],
            ['GET', '/api/payroll/submissions/regzel/snapshots', 'payroll.submissions', AccessLevel::READ],
            ['GET', '/api/payroll/submissions/regzel/snapshots/42/xml', 'payroll.submissions', AccessLevel::READ],
            ['GET', '/api/payroll/submissions/overview', 'payroll.submissions', AccessLevel::READ],
            ['POST', '/api/payroll/submissions/isds-gateway/outbox/42', 'payroll.submissions', AccessLevel::WRITE],
            ['POST', '/api/payroll/submissions/isds-gateway/callback', 'payroll.submissions', AccessLevel::WRITE],
            ['GET', '/api/submissions/gateway/capability', 'settings.signing', AccessLevel::READ],
            ['GET', '/api/payroll/submissions/inbox', 'payroll.submissions', AccessLevel::READ],
            ['POST', '/api/payroll/submissions/inbox/42/acknowledge', 'payroll.submissions', AccessLevel::WRITE],
            ['POST', '/api/payroll/submissions/inbox/42/snooze', 'payroll.submissions', AccessLevel::WRITE],
            ['GET', '/api/payroll/submissions/jmhz-pvpoj/42', 'payroll.submissions', AccessLevel::READ],
            ['GET', '/api/payroll/submissions/jmhz-pvpoj/42/download', 'payroll.submissions', AccessLevel::READ],
            ['GET', '/api/payroll/submissions/jmhz-ordinary-evidence/42', 'payroll.submissions', AccessLevel::READ],
            ['POST', '/api/payroll/submissions/jmhz-ordinary-evidence/42/101', 'payroll.submissions', AccessLevel::WRITE],
            ['POST', '/api/payroll/submissions/eldp/42/manual-completion', 'payroll.submissions', AccessLevel::WRITE],
            ['GET', '/api/payroll/submissions/registration/42/a1-profile', 'payroll.submissions', AccessLevel::READ],
            ['PUT', '/api/payroll/submissions/registration/42/a1-profile', 'payroll.submissions', AccessLevel::WRITE],
            ['POST', '/api/payroll/submissions/registration/42/a1-profile/check', 'payroll.submissions', AccessLevel::WRITE],
            ['GET', '/api/payroll/submissions/registration/42/a2-evidence-candidates', 'payroll.submissions', AccessLevel::READ],
            ['GET', '/api/payroll/submissions/42/jmhz-content-correction', 'payroll.submissions', AccessLevel::WRITE],
            ['GET', '/api/payroll/submissions/42/jmhz-content-correction-preparations', 'payroll.submissions', AccessLevel::WRITE],
            ['POST', '/api/payroll/submissions/42/jmhz-content-correction', 'payroll.submissions', AccessLevel::WRITE],
            ['GET', '/api/payroll/submissions/jmhz-post20/42', 'payroll.submissions', AccessLevel::READ],
            ['GET', '/api/payroll/submissions/42/jmhz-zero-amendment', 'payroll.submissions', AccessLevel::WRITE],
            ['POST', '/api/payroll/submissions/42/jmhz-zero-amendment', 'payroll.submissions', AccessLevel::WRITE],
            ['GET', '/api/payroll/submissions/42', 'payroll.submissions', AccessLevel::READ],
            ['GET', '/api/payroll/submissions/health-overviews/42', 'payroll.submissions', AccessLevel::READ],
            ['GET', '/api/payroll/submissions/health-overviews/42/111/download', 'payroll.submissions', AccessLevel::READ],
            ['POST', '/api/payroll/submissions/health-notifications/duties/obligations', 'payroll.submissions', AccessLevel::WRITE],
            ['GET', '/api/payroll/settings/policies', 'payroll.settings', AccessLevel::READ],
            ['POST', '/api/payroll/settings/policies', 'payroll.settings', AccessLevel::WRITE],
            ['GET', '/api/payroll/settings/policies/42', 'payroll.settings', AccessLevel::READ],
            ['PUT', '/api/payroll/settings/policies/42', 'payroll.settings', AccessLevel::WRITE],
            ['GET', '/api/payroll/setup-check', 'payroll.settings', AccessLevel::READ],
            ['PUT', '/api/payroll/employments/42/terms', 'payroll.employment.write', AccessLevel::WRITE],
            ['GET', '/api/payroll/jmhz/employment-evidence-options', 'payroll', AccessLevel::READ],
            ['GET', '/api/payroll/jmhz/municipalities', 'payroll', AccessLevel::READ],
            ['POST', '/api/payroll/employments/42/transitions/active', 'payroll.employment.write', AccessLevel::WRITE],
            ['PUT', '/api/payroll/employments/42/checklist/employment_contract', 'payroll.employment.write', AccessLevel::WRITE],
            ['GET', '/api/payroll/deadlines/groups', 'payroll.submissions', AccessLevel::READ],
            ['GET', '/api/payroll/deadlines/items', 'payroll.submissions', AccessLevel::READ],
            ['POST', '/api/payroll/deadlines/checklist/complete', 'payroll.employment.write', AccessLevel::WRITE],
            ['GET', '/api/payroll/people/42/foreign-permits', 'payroll', AccessLevel::READ],
            ['POST', '/api/payroll/people/42/foreign-permits', 'payroll.person.write', AccessLevel::WRITE],
            ['GET', '/api/payroll/settings/activation', 'payroll.settings', AccessLevel::READ],
            ['PUT', '/api/payroll/settings/activation', 'payroll.settings', AccessLevel::WRITE],
            ['GET', '/api/payroll/settings/account-options', 'payroll.settings', AccessLevel::READ],
            ['GET', '/api/payroll/settings/employer', 'payroll.settings', AccessLevel::READ],
            ['PUT', '/api/payroll/settings/employer', 'payroll.settings', AccessLevel::WRITE],
            ['GET', '/api/payroll/settings/institution-accounts', 'payroll.settings', AccessLevel::READ],
            ['POST', '/api/payroll/settings/institution-accounts', 'payroll.settings', AccessLevel::WRITE],
            ['GET', '/api/payroll/settings/institution-accounts/42', 'payroll.settings', AccessLevel::READ],
            ['PUT', '/api/payroll/settings/institution-accounts/42', 'payroll.settings', AccessLevel::WRITE],
            ['GET', '/api/payroll/time/month', 'payroll', AccessLevel::READ],
            ['PUT', '/api/payroll/time/calendars/42', 'payroll.time.write', AccessLevel::WRITE],
            ['GET', '/api/payroll/time/calendars/42/draft', 'payroll.time.write', AccessLevel::WRITE],
            ['POST', '/api/payroll/time/absences/batch-approval/preview', 'payroll.time.write', AccessLevel::WRITE],
            ['POST', '/api/payroll/time/absences/batch-approval', 'payroll.time.write', AccessLevel::WRITE],
            ['POST', '/api/payroll/time/absences/sickness-window-carried/batch', 'payroll.time.write', AccessLevel::WRITE],
            ['GET', '/api/payroll/imports/attendance/batches/42/report.xlsx', 'payroll.inputs.write', AccessLevel::WRITE],
            ['GET', '/api/payroll/runs/42/component-summary', 'payroll', AccessLevel::READ],
            ['POST', '/api/payroll/time/shifts', 'payroll.time.write', AccessLevel::WRITE],
            ['POST', '/api/payroll/time/entries', 'payroll.time.write', AccessLevel::WRITE],
            ['POST', '/api/payroll/time/entries/batch', 'payroll.time.write', AccessLevel::WRITE],
            ['GET', '/api/payroll/time/imports/template', 'payroll', AccessLevel::READ],
            ['POST', '/api/payroll/time/imports/preview', 'payroll.time.write', AccessLevel::WRITE],
            ['POST', '/api/payroll/time/imports', 'payroll.time.write', AccessLevel::WRITE],
            ['POST', '/api/payroll/time/months/2026-05/approve', 'payroll.approve', AccessLevel::WRITE],
            ['POST', '/api/payroll/time/months/2026-05/reopen', 'payroll.reopen', AccessLevel::WRITE],
            ['GET', '/api/payroll/year-close/2026', 'payroll', AccessLevel::READ],
            ['POST', '/api/payroll/year-close/2026/close', 'payroll.approve', AccessLevel::WRITE],
            ['POST', '/api/payroll/year-close/2026/reopen', 'payroll.reopen', AccessLevel::WRITE],
            ['POST', '/api/payroll/inputs/42/approve', 'payroll.approve', AccessLevel::WRITE],
            // Hromadné schválení nesmí spadnout do obecného
            // `payroll.inputs.write` — schvaluje se jím tisíc řádků naráz.
            ['POST', '/api/payroll/inputs/approve-batch', 'payroll.approve', AccessLevel::WRITE],
            ['DELETE', '/api/payroll/runs/42', 'payroll.inputs.write', AccessLevel::WRITE],
            ['GET', '/api/payroll/documents', 'payroll.documents', AccessLevel::READ],
            ['GET', '/api/payroll/documents/annual', 'payroll.documents', AccessLevel::READ],
            ['POST', '/api/payroll/people/7/documents/payroll-sheet/2026', 'payroll.documents', AccessLevel::WRITE],
            ['POST', '/api/payroll/runs/7/revisions/9/documents/monthly-bundle', 'payroll.documents', AccessLevel::WRITE],
            ['GET', '/api/payroll/employments/7/termination', 'payroll.employment.write', AccessLevel::READ],
            ['PUT', '/api/payroll/employments/7/termination', 'payroll.employment.write', AccessLevel::WRITE],
            ['POST', '/api/payroll/employments/7/termination/leave-settlement', 'payroll.employment.write', AccessLevel::WRITE],
            ['POST', '/api/payroll/employments/7/termination/leave-settlement/reverse', 'payroll.employment.write', AccessLevel::WRITE],
            ['POST', '/api/payroll/employments/7/termination/severance-input', 'payroll.employment.write', AccessLevel::WRITE],
            ['POST', '/api/payroll/employments/7/termination/survivors', 'payroll.employment.write', AccessLevel::WRITE],
            ['DELETE', '/api/payroll/employments/7/termination/survivors/3', 'payroll.employment.write', AccessLevel::WRITE],
            ['POST', '/api/payroll/employments/7/termination/death-tax-assessment', 'payroll.employment.write', AccessLevel::WRITE],
            ['GET', '/api/payroll/employments/7/documents/exit', 'payroll.documents', AccessLevel::READ],
            ['POST', '/api/payroll/employments/7/documents/exit/employment-certificate', 'payroll.documents', AccessLevel::WRITE],
            ['POST', '/api/payroll/employments/7/documents/exit/average-earnings-certificate', 'payroll.documents', AccessLevel::WRITE],
            ['POST', '/api/payroll/documents/42/download-grant', 'payroll.documents', AccessLevel::READ],
            ['GET', '/api/payroll/documents/42/download', 'payroll.documents', AccessLevel::READ],
        ];
        foreach ($cases as [$method, $path, $key, $level]) {
            $match = $map->match($method, $path);
            self::assertNotNull($match, "$method $path");
            self::assertSame($key, $match->key, "$method $path");
            self::assertSame($level, $match->minimum, "$method $path");
        }
    }

    public function testEveryMappedPermissionExistsInCatalog(): void
    {
        $catalog = new PermissionCatalog();
        $map = new RoutePermissionMap();
        foreach ([
            ['GET', '/api/dashboard/summary'], ['GET', '/api/clients'], ['POST', '/api/projects'],
            ['GET', '/api/documents'], ['PUT', '/api/settings/supplier'], ['GET', '/api/tax-return/dpfo/2026'],
            ['POST', '/api/stock/takes'], ['DELETE', '/api/logbook/trips/2'], ['POST', '/api/eshop/categories'],
        ] as [$method, $path]) {
            $match = $map->match($method, $path);
            self::assertNotNull($match, "$method $path");
            self::assertTrue($catalog->has((string) $match->key), (string) $match->key);
        }
    }

    public function testUnknownProtectedRouteIsNotMatched(): void
    {
        self::assertNull((new RoutePermissionMap())->match('GET', '/api/future-dangerous-feature'));
    }

    /**
     * Import dokladů je práce s daty firmy, ne konfigurace systému — Action vrstva
     * u něj oprávnění deklaruje sama a middleware ji musí nechat rozhodnout. Dokud
     * všechno pod `/api/admin/` padalo rovnou na superadmina, byl `utilities.import`
     * mrtvý klíč: nešlo ho v rolích uplatnit, protože se guard nikdy nespustil.
     */
    public function testAdminImportRoutesAreResolvedByPermission(): void
    {
        $map = new RoutePermissionMap();
        foreach ([
            ['POST', '/api/admin/import', 'utilities.import', AccessLevel::WRITE],
            ['POST', '/api/admin/imports/idoklad/start', 'utilities.import', AccessLevel::WRITE],
            ['POST', '/api/admin/imports/fakturoid/start', 'utilities.import', AccessLevel::WRITE],
            ['GET', '/api/admin/imports/42', 'utilities.import', AccessLevel::READ],
            ['POST', '/api/admin/imports/42/cancel', 'utilities.import', AccessLevel::WRITE],
            ['DELETE', '/api/admin/imports/42', 'utilities.import', AccessLevel::WRITE],
            ['GET', '/api/admin/imports/idoklad/credentials', 'utilities.import', AccessLevel::WRITE],
            ['PUT', '/api/admin/imports/fakturoid/credentials', 'utilities.import', AccessLevel::WRITE],
            ['DELETE', '/api/admin/imports/idoklad/credentials', 'utilities.import', AccessLevel::WRITE],
            ['POST', '/api/admin/imports/ai-extract-pdf', 'purchase_invoices.extract', AccessLevel::WRITE],
            ['POST', '/api/admin/imports/ai-extract-pdf-issued', 'invoices.create', AccessLevel::WRITE],
        ] as [$method, $path, $key, $level]) {
            $match = $map->match($method, $path);
            self::assertSame(RoutePermissionMap::PERMISSION, $match?->kind, "$method $path");
            self::assertSame($key, $match?->key, "$method $path");
            self::assertSame($level, $match?->minimum, "$method $path");
        }
    }

    public function testStereoNxJsonAndPdfProtocolsUseReadImportPermission(): void
    {
        $map = new RoutePermissionMap();
        $base = '/api/admin/imports/stereo-nx/uploads/' . str_repeat('a', 32) . '/runs/42';
        foreach ([$base, $base . '/pdf'] as $path) {
            $match = $map->match('GET', $path);
            self::assertSame(RoutePermissionMap::PERMISSION, $match?->kind, $path);
            self::assertSame('utilities.import', $match?->key, $path);
            self::assertSame(AccessLevel::READ, $match?->minimum, $path);
        }
        self::assertSame(RoutePermissionMap::SUPERADMIN, $map->match('POST', $base . '/pdf')?->kind);
        self::assertSame(RoutePermissionMap::SUPERADMIN, $map->match('GET', $base . '/pdf/extra')?->kind);
    }

    /** Klíče z admin výjimek musí existovat v katalogu — jinak by je nešlo v rolích nastavit. */
    public function testAdminImportPermissionKeysExistInCatalog(): void
    {
        $map = new RoutePermissionMap();
        $catalog = new PermissionCatalog();
        foreach ([
            ['POST', '/api/admin/import'],
            ['POST', '/api/admin/imports/idoklad/start'],
            ['GET', '/api/admin/imports/42'],
            ['POST', '/api/admin/imports/ai-extract-pdf'],
            ['POST', '/api/admin/imports/ai-extract-pdf-issued'],
        ] as [$method, $path]) {
            $key = (string) $map->match($method, $path)?->key;
            self::assertTrue($catalog->has($key), "$method $path → $key");
        }
    }

    /** Stav AI pro vytěžení má stejné právo jako samotné vytěžení dané strany dokladů. */
    public function testAiExtractionStatusUsesExtractionPermission(): void
    {
        $map = new RoutePermissionMap();
        foreach ([
            '/api/admin/imports/ai-extract-pdf/status' => 'purchase_invoices.extract',
            '/api/admin/imports/ai-extract-pdf-issued/status' => 'invoices.create',
        ] as $path => $key) {
            $rule = $map->match('GET', $path);
            self::assertSame(RoutePermissionMap::PERMISSION, $rule?->kind, $path);
            self::assertSame($key, $rule->key, $path);
            self::assertSame(AccessLevel::WRITE, $rule->minimum, $path);
        }
    }

    /**
     * Výjimka je úzká a fail-closed: cokoli mimo vyjmenované importní routy zůstává
     * superadmin-only. Hlídá hlavně to, aby regex na `/imports/…` neuklouzl na
     * konfiguraci systému nebo na sousední admin agendy.
     */
    public function testOtherAdminRoutesStaySuperadminOnly(): void
    {
        $map = new RoutePermissionMap();
        foreach ([
            ['GET', '/api/admin/users'],
            ['POST', '/api/admin/users'],
            ['GET', '/api/admin/roles'],
            ['GET', '/api/admin/export'],
            ['GET', '/api/admin/invoices-zip'],
            ['GET', '/api/admin/imports'],
            ['POST', '/api/admin/imports/idoklad/credentials/rotate'],
            ['GET', '/api/admin/imports/42/download'],
            ['POST', '/api/maintenance/reindex'],
            // Klíče k AI poskytovatelům zůstávají superadmin-only (F7).
            ['GET', '/api/admin/imports/ai/credentials'],
            ['PUT', '/api/admin/imports/ai/credentials'],
            ['DELETE', '/api/admin/imports/anthropic/credentials'],
            ['POST', '/api/admin/imports/ai/credentials/test'],
            ['POST', '/api/admin/imports/ai/ollama/models'],
        ] as [$method, $path]) {
            self::assertSame(RoutePermissionMap::SUPERADMIN, $map->match($method, $path)?->kind, "$method $path");
        }
    }

    /**
     * Seznam modelů Ollamy otevírá spojení ze serveru na zadanou adresu. Jako GET by ho
     * spustil i podvržený odkaz (SameSite=Lax cookie, CSRF kontrola jen pro ne-GET).
     */
    public function testOllamaModelsRouteIsPostOnly(): void
    {
        $app = \Slim\Factory\AppFactory::create();
        \MyInvoice\Routes::register($app);
        $methods = [];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            if ($route->getPattern() === '/api/admin/imports/ai/ollama/models') {
                $methods = array_merge($methods, $route->getMethods());
            }
        }
        self::assertSame(['POST'], $methods);
    }

    public function testApprovalInboxUsesCompanyPermission(): void
    {
        $route = (new RoutePermissionMap())->match('GET', '/api/admin/approvals');

        self::assertSame(RoutePermissionMap::PERMISSION, $route?->kind);
        self::assertSame('invoices.approval', $route?->key);
        self::assertSame(AccessLevel::READ, $route?->minimum);
    }

    public function testBankRuleTemplateAdminRoutesUseCompanyPermission(): void
    {
        $map = new RoutePermissionMap();
        foreach ([
            ['GET', AccessLevel::READ],
            ['POST', AccessLevel::WRITE],
            ['PUT', AccessLevel::WRITE],
            ['DELETE', AccessLevel::WRITE],
        ] as [$method, $level]) {
            $path = in_array($method, ['PUT', 'DELETE'], true)
                ? '/api/admin/bank-rule-templates/7'
                : '/api/admin/bank-rule-templates';
            $match = $map->match($method, $path);
            self::assertSame(RoutePermissionMap::PERMISSION, $match?->kind, $method);
            self::assertSame('bank.rules', $match?->key, $method);
            self::assertSame($level, $match?->minimum, $method);
        }
    }

    public function testSupplierCreationHasFixedAdminPlusClass(): void
    {
        $map = new RoutePermissionMap();
        self::assertSame(RoutePermissionMap::ADMIN_PLUS, $map->match('POST', '/api/suppliers')?->kind);
        self::assertSame(RoutePermissionMap::ADMIN_PLUS, $map->match('GET', '/api/suppliers/carry-over')?->kind);
        self::assertSame(RoutePermissionMap::SUPERADMIN, $map->match('PUT', '/api/suppliers/7')?->kind);
        self::assertSame(RoutePermissionMap::SUPERADMIN, $map->match('DELETE', '/api/suppliers/7')?->kind);
        self::assertSame(RoutePermissionMap::SUPERADMIN, $map->match('GET', '/api/suppliers/7/delete-preview')?->kind);
    }

    /** Metoda mimo pravidlo nesmí propadnout na permission větev (GET nespouští import). */
    public function testAdminImportRulesRespectMethod(): void
    {
        $map = new RoutePermissionMap();
        self::assertSame(RoutePermissionMap::SUPERADMIN, $map->match('GET', '/api/admin/import')?->kind);
        self::assertSame(RoutePermissionMap::SUPERADMIN, $map->match('GET', '/api/admin/imports/idoklad/start')?->kind);
        self::assertSame(RoutePermissionMap::SUPERADMIN, $map->match('PUT', '/api/admin/imports/42')?->kind);
        self::assertSame(RoutePermissionMap::SUPERADMIN, $map->match('GET', '/api/admin/imports/ai-extract-pdf')?->kind);
    }

    public function testAdminAndSelfServiceAreFixedClasses(): void
    {
        $map = new RoutePermissionMap();
        self::assertSame(RoutePermissionMap::SUPERADMIN, $map->match('GET', '/api/admin/users')?->kind);
        self::assertSame(RoutePermissionMap::PERMISSION, $map->match('POST', '/api/price-list-items')?->kind);
        self::assertSame(RoutePermissionMap::PERMISSION, $map->match('DELETE', '/api/price-list-items/7')?->kind);
        self::assertSame(RoutePermissionMap::SELF_SERVICE, $map->match('GET', '/api/auth/me')?->kind);
        self::assertSame(RoutePermissionMap::PUBLIC, $map->match('POST', '/api/auth/login')?->kind);
    }
}
