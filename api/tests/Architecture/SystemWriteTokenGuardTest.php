<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Architecture;

use MyInvoice\Middleware\ApiScopeMiddleware;
use MyInvoice\Tests\Support\SourceCorpus;
use PHPUnit\Framework\TestCase;

/**
 * Token s plným zápisem (`system_write`, #371) jedná v agendách jako přihlášený
 * uživatel. Brány agend proto stojí na `RequestAuthorization::actsAsSession()`
 * a `isSessionAuth()` zůstává jen tam, kam token nesmí nikdy: přihlášení, MFA,
 * správa tokenů a relací, licence, správa instance a přístupové údaje firmy.
 *
 * Seznam níž je úplný. Nová brána na `isSessionAuth()` mimo něj znamená vědomé
 * rozhodnutí, že ani token s plným zápisem na místo nesmí; pak ji sem přidej
 * s důvodem. Jinak patří na `actsAsSession()`.
 */
final class SystemWriteTokenGuardTest extends TestCase
{
    /** @var array<string,string> soubor => proč tam token s plným zápisem nesmí */
    private const SESSION_ONLY_SURFACES = [
        'Action/Accounting/AiAssistantAction.php' => 'předání výpočtu daňového přiznání do osobní konverzace při dotazu v aplikaci',
        'Action/Accounting/AiAssistantProposalAction.php' => 'osobní potvrzení návrhu uloženého v soukromé konverzaci v aplikaci',
        'Action/Accounting/JournalDocumentPackageAction.php' => 'balíčky ze zdroje v Grantech vidí jen relace; název zdroje a jeho podklady do veřejného API nepatří',
        'Action/Admin/Import/AiProviderCredentialsAction.php' => 'klíče AI poskytovatelů',
        'Action/Admin/Import/MyuctoMigrationAction.php' => 'správa instance (migrace celé instalace)',
        'Action/Admin/TechnicalSupplierAccessAction.php' => 'superadmin: přístupy technického účtu',
        'Action/Admin/UserSessionAction.php' => 'superadmin: relace uživatelů',
        'Action/Auth/DefaultSupplierAction.php' => 'nastavení účtu',
        'Action/Auth/DomainLoginAction.php' => 'přihlášení',
        'Action/Auth/MfaOfferAction.php' => 'MFA',
        'Action/Auth/MfaRecoveryCodeAction.php' => 'MFA',
        'Action/Auth/MfaStepUpAction.php' => 'MFA step-up',
        'Action/Auth/MobileOidcAction.php' => 'vydání mobilního tokenu po přihlášení v prohlížeči',
        'Action/Auth/MyeetCheckoutOidcAction.php' => 'potvrzení účtu MyEET pro nákup přes přihlášený prohlížeč',
        'Action/Auth/OidcAction.php' => 'přihlášení přes poskytovatele identity',
        'Action/Auth/PasskeyAction.php' => 'passkey',
        'Action/Auth/SessionAction.php' => 'relace',
        'Action/Auth/Tokens/CreateTokenAction.php' => 'token nesmí zakládat tokeny',
        'Action/Auth/Tokens/DeleteTokenAction.php' => 'správa tokenů',
        'Action/Auth/TotpAction.php' => 'MFA',
        'Action/Bank/BankEmailNoticeAction.php' => 'soukromý obsah zpráv z připojené IMAP schránky',
        'Action/Document/ClientDocumentCollectionAction.php' => 'soukromý portál pro předávání podkladů mezi klientem a účetní',
        'Action/Document/CompanyMessageAction.php' => 'soukromá komunikace klienta a účetní včetně příloh a osobního stavu přečtení',
        'Action/Document/CompanyMessageContextAction.php' => 'vazby soukromých konverzací k dokladům a převod příloh do příjmu',
        'Action/Document/CompanyMessageWorkloadAction.php' => 'osobní stav přečtení a přidělená práce v soukromé komunikaci',
        'Action/Eet/EetCertificatesAction.php' => 'certifikáty EET',
        'Action/InstanceAdmin/InstanceAdminAction.php' => 'správa instance',
        'Action/Invoice/UpdateInvoiceAction.php' => 'schopnost #355 rozlišuje kanál, ne bránu agendy',
        'Action/License/LicenseSummaryAction.php' => 'obnova rozsahu licence správcem hostované instalace v přihlášené relaci',
        'Action/License/PurchaseCompleteAction.php' => 'licence',
        'Action/License/PurchaseStartAction.php' => 'licence',
        'Action/Logbook/OdometerSourceAction.php' => 'připojení účtu u výrobce vozidla',
        'Action/Mcp/HostedMcpSettingsAction.php' => 'připojení MCP',
        'Action/Mcp/McpOAuthAction.php' => 'připojení MCP (OAuth)',
        'Action/Mcp/McpOAuthGrantsAction.php' => 'připojení MCP (OAuth)',
        'Action/OAuth/OAuthCallbackAction.php' => 'OAuth napojení',
        'Action/Oss/OssThresholdItemsAction.php' => 'posouzení dokladů pro práh OSS potvrzuje účetní v přihlášené relaci',
        'Action/Payroll/PayrollJmhzSigningProfileAction.php' => 'podpisový profil',
        'Action/Payroll/PayrollTaxpayerDeclarationAction.php' => 'tisk prohlášení zpřístupňuje úplná rodná čísla zaměstnanců a vybraných dětí',
        'Action/PurchaseInvoice/BankPaymentOrderSubmissionAction.php' => 'podpis plateb v bance (přesměrování prohlížeče)',
        'Action/PurchaseInvoice/Approval/PurchaseApprovalWorkflowSettingsAction.php' => 'nastavení osob s právem schvalovat za firmu',
        'Action/PurchaseInvoice/PurchaseCloudSettingsAction.php' => 'OAuth přihlášení a správa uložených přihlašovacích údajů sdíleného disku',
        'Action/Search/LocateEntityAction.php' => 'vyhledání firmy pro soukromé předání podkladů je dostupné jen v relaci',
        'Action/Settings/CertificateVaultAction.php' => 'trezor certifikátů',
        'Action/Settings/CsasOnboardingAction.php' => 'napojení banky',
        'Action/Settings/EmailProfilesAction.php' => 'SMTP přístupy',
        'Action/Settings/KbPlusOnboardingAction.php' => 'napojení banky',
        'Action/Settings/SettingsAction.php' => 'převzetí certifikátů z jiných firem',
        'Action/Settings/SigningProfilesAction.php' => 'podpisové profily',
        'Action/Settings/SupplierCarryOverAction.php' => 'převzetí certifikátů z jiných firem',
        'Action/Settings/SupplierDomainAction.php' => 'přihlašovací domény',
        'Action/Submission/DataBoxSettingsAction.php' => 'přístup do datové schránky',
        'Action/Submission/IsdsAccessAction.php' => 'správa uložených přihlašovacích údajů k datovým schránkám',
        'Action/Submission/SubmissionInboxStorageSettingsAction.php' => 'nastavení datové schránky',
        'Action/UserSettings/UserPreferenceAction.php' => 'změna doručování soukromých zpráv jen v přihlášené relaci',
        'Action/WorkReport/PublicWorkReportGetAction.php' => 'veřejný odkaz, náhled jen pro člověka v aplikaci',
        'Middleware/PermissionMiddleware.php' => 'technický účet instance',
        'Middleware/SessionLockMiddleware.php' => 'zámek relace',
        'Middleware/SupplierScopeMiddleware.php' => 'technický účet instance',
        'Security/RequestAuthorization.php' => 'helpery samotné',
        'Service/Ai/AiAssistantHistoryAccess.php' => 'ověření přístupu k soukromým podkladům konverzace pod původní rolí',
        'Service/Ai/Assistant/AssistantDataTools.php' => 'AI asistent čte data relací přihlášeného uživatele, token ji nemá',
        'Service/Ai/Assistant/AssistantRuleDiagnostics.php' => 'diagnostika skutečných oprávnění a úloh uživatele přihlášeného v aplikaci',
        'Service/Auth/LoginPolicyService.php' => 'politika přihlášení',
        'Service/Auth/MyeetRenewal.php' => 'platební odkaz k vlastnímu předplatnému v přihlášeném webu',
        'Service/Auth/SensitiveOperationReauth.php' => 'opětovné ověření',
        'Service/Bank/Connector/BankOAuthCallbackHandler.php' => 'napojení banky',
        'Service/Epo/EpoStepUpService.php' => 'MFA step-up podání',
        'Service/Portfolio/PortfolioAggregationService.php' => 'počty nepřečtené soukromé komunikace jen v přihlášené relaci',
        'Service/Submission/IsdsAccessService.php' => 'použití osobních či sdílených údajů k datové schránce po potvrzení v relaci',
    ];

    public function testSessionOnlyGateIsReservedForSecuritySurfaces(): void
    {
        $root = dirname(__DIR__, 2) . '/src';
        $users = [];
        foreach (SourceCorpus::sources($root) as $rel => $src) {
            $code = self::withoutComments($src);
            if (preg_match('/(RequestAuthorization|self)::isSessionAuth\(/', $code) === 1) {
                $users[] = $rel;
            }
        }
        sort($users);
        $expected = array_keys(self::SESSION_ONLY_SURFACES);
        sort($expected);

        self::assertSame(
            $expected,
            $users,
            "Brána agendy patří na RequestAuthorization::actsAsSession(), aby ji prošel i token\n"
            . "s plným zápisem. isSessionAuth() je jen pro přihlášení, MFA, tokeny, licenci,\n"
            . "správu instance a přístupové údaje; nové místo zdůvodni v SESSION_ONLY_SURFACES.",
        );
    }

    public function testPhysicalPosOperationsRequireStaffBrowserSession(): void
    {
        $request = new \Slim\Psr7\Request(
            'GET', new \Slim\Psr7\Uri('https', 'example.invalid', 443, '/api/pos/sales-report'),
            new \Slim\Psr7\Headers(), [], [], (new \Slim\Psr7\Factory\StreamFactory())->createStream(),
        );
        $method = \MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD;
        $user = \MyInvoice\Middleware\AuthMiddleware::ATTR_USER;
        $staff = $request->withAttribute($user, ['id' => 1, 'role' => 'admin']);
        self::assertTrue(\MyInvoice\Security\RequestAuthorization::canUsePosSession($staff->withAttribute($method, 'session')));
        self::assertFalse(\MyInvoice\Security\RequestAuthorization::canUsePosSession($staff->withAttribute($method, 'bearer')));
        self::assertFalse(\MyInvoice\Security\RequestAuthorization::canUsePosSession($staff));
        self::assertFalse(\MyInvoice\Security\RequestAuthorization::canUsePosSession(
            $request->withAttribute($method, 'session')->withAttribute($user, ['id' => 1, 'role' => 'client']),
        ));
    }

    /**
     * Uzavřené a podané období token nepřebije nikdy (#371 bod 5). Pravidlo žije
     * v jediném helperu a všechny brány přebití se na něj ptají.
     */
    public function testPeriodProtectionStaysSessionOnly(): void
    {
        $root = dirname(__DIR__, 2) . '/src';
        $auth = self::withoutComments(SourceCorpus::read($root . '/Security/RequestAuthorization.php'));

        self::assertMatchesRegularExpression(
            '/function mayOverridePeriodProtection\(Request \$request\): bool\s*\{\s*return !self::isBearerAuth\(\$request\);\s*\}/',
            $auth,
            'Přebití uzavřeného a podaného období API token nesmí nikdy, ani s plným zápisem (ne actsAsSession()).',
        );
        foreach (['canChangeFiledVatPeriod', 'canUnlockProtectedPeriods', 'acknowledgesLockedPeriod'] as $method) {
            self::assertSame(1, preg_match('/function ' . $method . '\(.*?\n    \}/s', $auth, $m), $method);
            self::assertStringContainsString('self::mayOverridePeriodProtection($request)', $m[0], $method);
        }

        $guard = self::withoutComments(SourceCorpus::read($root . '/Http/GuardsDocumentLock.php'));
        self::assertStringContainsString('RequestAuthorization::isSystemWriteToken($request)', $guard);
        self::assertStringContainsString('RequestAuthorization::mayOverridePeriodProtection($request)', $guard);
        self::assertStringContainsString('$lock->inClosingPeriod || $lock->dateLocked', $guard);

        foreach ([
            'Action/Accounting/AccountingPeriodAction.php',
            'Action/TaxEvidence/AnnualClosingAction.php',
            'Action/Invoice/UpdateInvoiceAction.php',
        ] as $rel) {
            self::assertStringContainsString(
                'RequestAuthorization::mayOverridePeriodProtection($request)',
                self::withoutComments(SourceCorpus::read($root . '/' . $rel)),
                $rel,
            );
        }

        $readers = [];
        foreach (SourceCorpus::sources($root) as $rel => $src) {
            if (str_contains(self::withoutComments($src), 'ACK_LOCKED_PARAM]')) {
                $readers[] = $rel;
            }
        }
        self::assertSame(
            ['Security/RequestAuthorization.php'],
            $readers,
            'Potvrzení zásahu do zamčeného data (ack_locked) se čte jen přes RequestAuthorization::acknowledgesLockedPeriod().',
        );
    }

    public function testSystemWriteForbiddenCoversSecuritySurfaces(): void
    {
        foreach ([
            '/api/auth/tokens', '/api/auth/tokens/7', '/api/auth/change-password', '/api/auth/totp/setup',
            '/api/auth/webauthn/credentials', '/api/auth/me', '/api/auth/logout', '/api/admin/users',
            '/api/admin/roles/3', '/api/admin/user-sessions', '/api/instance-admin/status', '/api/license/activate',
            '/api/managed/license', '/api/mcp/grants', '/api/oauth/callback', '/api/maintenance/sample-data',
            '/api/settings/signing', '/api/settings/pdf-signing/profiles', '/api/settings/certificates',
            '/api/settings/email-profiles', '/api/settings/databox', '/api/settings/isds-gateway',
            '/api/settings/bank-connections', '/api/settings/domains', '/api/settings/ai-assist',
            '/api/settings/client/signing/profiles',
            '/api/document-messages', '/api/document-messages/unread', '/api/document-messages/7/attachments/8',
            '/api/document-messages/workload', '/api/document-collections', '/api/document-collections/7/submit',
            '/api/purchase-approval-workflow/settings',
        ] as $path) {
            self::assertTrue(ApiScopeMiddleware::isSystemWriteForbidden($path), $path);
        }
        foreach ([
            '/api/auth/api-me', '/api/accounting/other-items/1/post', '/api/property/charges/issues',
            '/api/invoices/1/book', '/api/payroll/runs', '/api/settings/supplier', '/api/settings/number-series',
            '/api/settings/client/invoice-defaults', '/api/purchase-invoices/1/transition',
        ] as $path) {
            self::assertFalse(ApiScopeMiddleware::isSystemWriteForbidden($path), $path);
        }
    }

    private static function withoutComments(string $source): string
    {
        $out = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out .= is_array($token) ? $token[1] : $token;
        }
        return $out;
    }
}
