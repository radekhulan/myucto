<?php

declare(strict_types=1);

namespace MyInvoice;

use MyInvoice\Action\AresVies\AresLookupAction;
use MyInvoice\Action\AresVies\CrpDphLookupAction;
use MyInvoice\Action\AresVies\ViesLookupAction;
use MyInvoice\Action\Auth\ChangePasswordAction;
use MyInvoice\Action\Client\ArchiveClientAction;
use MyInvoice\Action\Client\ClientDuplicatesAction;
use MyInvoice\Action\Client\CreateClientAction;
use MyInvoice\Action\Client\DeleteClientAction;
use MyInvoice\Action\Client\GetClientAction;
use MyInvoice\Action\Client\ClientVatStatusAction;
use MyInvoice\Action\Client\ClientBankAccountAction;
use MyInvoice\Action\Client\ListClientsAction;
use MyInvoice\Action\Client\UpdateClientAction;
use MyInvoice\Action\Codebook\CodebookAction;
use MyInvoice\Action\Admin\ApprovalListAction;
use MyInvoice\Action\Admin\BankRuleTemplateAdminAction;
use MyInvoice\Action\Admin\DiagnosticsAction;
use MyInvoice\Action\Admin\EmailTemplateAction;
use MyInvoice\Action\Approval\PublicApprovalDecideAction;
use MyInvoice\Action\Approval\PublicApprovalGetAction;
use MyInvoice\Action\Approval\PublicApprovalLogoAction;
use MyInvoice\Action\Approval\RequestApprovalAction;
use MyInvoice\Action\Approval\RequestApprovalTestAction;
use MyInvoice\Action\Approval\UpdateApprovalStatusAction;
use MyInvoice\Action\Admin\ExportAction;
use MyInvoice\Action\Admin\ImportAction;
use MyInvoice\Action\Admin\BackupDownloadAction;
use MyInvoice\Action\Export\InstanceExportAction;
use MyInvoice\Action\Admin\Import\StartIdokladImportAction;
use MyInvoice\Action\Admin\Import\StartFakturoidImportAction;
use MyInvoice\Action\Admin\Import\ImportJobStatusAction;
use MyInvoice\Action\Admin\Import\CancelImportJobAction;
use MyInvoice\Action\Admin\Import\IdokladCredentialsAction;
use MyInvoice\Action\Admin\Import\FakturoidCredentialsAction;
use MyInvoice\Action\Admin\Import\AnthropicCredentialsAction;
use MyInvoice\Action\Admin\Import\AiProviderCredentialsAction;
use MyInvoice\Action\Admin\Import\AiExtractPdfAction;
use MyInvoice\Action\Admin\Import\AiExtractPdfIssuedAction;
use MyInvoice\Action\Crm\CrmDashboardAction;
use MyInvoice\Action\Portfolio\PortfolioAction;
use MyInvoice\Action\Report\DphPriznaniAction;
use MyInvoice\Action\Report\VatCoefficientAction;
use MyInvoice\Action\Report\KontrolniHlaseniAction;
use MyInvoice\Action\Report\DphBookAction;
use MyInvoice\Action\Report\MonthlyExportAction;
use MyInvoice\Action\Report\ClosingPackageAction;
use MyInvoice\Action\Oss\OssFilingArchiveAction;
use MyInvoice\Action\Report\OssReportAction;
use MyInvoice\Action\Report\SouhrnneHlaseniAction;
use MyInvoice\Action\Admin\InvoicesZipAction;
use MyInvoice\Action\Admin\CronJobsAction;
use MyInvoice\Action\Admin\RunCronJobAction;
use MyInvoice\Action\Admin\ListActivityLogAction;
use MyInvoice\Action\Admin\ListSentEmailsAction;
use MyInvoice\Action\Admin\UserAdminAction;
use MyInvoice\Action\Admin\RoleAdminAction;
use MyInvoice\Action\Admin\SupplierSearchAction;
use MyInvoice\Action\Settings\EmailBrandingAction;
use MyInvoice\Action\Settings\BrandingProfilesAction;
use MyInvoice\Action\Settings\ClientBrandingSettingsAction;
use MyInvoice\Action\Settings\ClientInvoiceDefaultsSettingsAction;
use MyInvoice\Action\Settings\ClientPaymentQrSettingsAction;
use MyInvoice\Action\Settings\DownloadMicrosoft365ImapSetupAction;
use MyInvoice\Action\Settings\EmailProfilesAction;
use MyInvoice\Action\Settings\SupplierEmailTemplateAction;
use MyInvoice\Action\Settings\PdfSigningDiagnosticsAction;
use MyInvoice\Action\Settings\SettingsAction;
use MyInvoice\Action\Settings\BankConnectionAction;
use MyInvoice\Action\Settings\KbPlusOnboardingAction;
use MyInvoice\Action\Settings\AccountingActivationAction;
use MyInvoice\Action\Payroll\AnnualTaxCertificateAction;
use MyInvoice\Action\Payroll\PayrollAnnualDocumentBatchAction;
use MyInvoice\Action\Payroll\PayrollAnnualSettlementAction;
use MyInvoice\Action\Payroll\PayrollAnnualReportAction;
use MyInvoice\Action\Payroll\PayrollMigrationReconciliationAction;
use MyInvoice\Action\Payroll\PayrollYearCloseAction;
use MyInvoice\Action\Payroll\PayrollActivationAction;
use MyInvoice\Action\Payroll\PayrollAccountOptionsAction;
use MyInvoice\Action\Payroll\PayrollAbsenceAction;
use MyInvoice\Action\Payroll\PayrollBenefitBasketOverviewAction;
use MyInvoice\Action\Payroll\PayrollFoodServiceTipAction;
use MyInvoice\Action\Payroll\PayrollCapabilitiesAction;
use MyInvoice\Action\Payroll\PayrollComponentsAction;
use MyInvoice\Action\Payroll\PayrollComponentJmhzMappingsAction;
use MyInvoice\Action\Payroll\PayrollCzIscoAction;
use MyInvoice\Action\Payroll\PayrollDeadlineOverviewAction;
use MyInvoice\Action\Payroll\PayrollDeductionAgreementAction;
use MyInvoice\Action\Payroll\PayrollDimensionAction;
use MyInvoice\Action\Payroll\PayrollDimensionCostReportAction;
use MyInvoice\Action\Payroll\PayrollPostingDetailReportAction;
use MyInvoice\Action\Payroll\PayrollDiscountIntentAction;
use MyInvoice\Action\Payroll\PayrollDocumentAction;
use MyInvoice\Action\Payroll\PayrollDocumentDeliveryAction;
use MyInvoice\Action\Payroll\PublicPayrollDocumentAccessAction;
use MyInvoice\Action\Payroll\PayrollEldpAction;
use MyInvoice\Action\Payroll\PayrollEmploymentExitDocumentAction;
use MyInvoice\Action\Payroll\PayrollWageStatementAction;
use MyInvoice\Action\Payroll\PayrollEnforcementAction;
use MyInvoice\Action\Payroll\PayrollEnforcementBulkActivationAction;
use MyInvoice\Action\Payroll\PayrollEnforcementFactsAction;
use MyInvoice\Action\Payroll\PayrollXmlzamCooperationAction;
use MyInvoice\Action\Payroll\PayrollEmployerPolicyAction;
use MyInvoice\Action\Payroll\PayrollEmployerSettingsAction;
use MyInvoice\Action\Payroll\PayrollPostingMapAction;
use MyInvoice\Action\Payroll\PayrollMigrationStateAction;
use MyInvoice\Action\Payroll\PayrollOfficeRegistrationAction;
use MyInvoice\Action\Payroll\PayrollAccidentInsuranceRateAction;
use MyInvoice\Action\Payroll\PayrollOperationalHealthAction;
use MyInvoice\Action\Payroll\PayrollOperationalReconciliationAction;
use MyInvoice\Action\Payroll\PayrollJmhzEmployerAnnualEvidenceAction;
use MyInvoice\Action\Payroll\PayrollAgreementTemplateAction;
use MyInvoice\Action\Payroll\PayrollEmploymentAction;
use MyInvoice\Action\Payroll\PayrollDeferredIncomeAction;
use MyInvoice\Action\Payroll\PayrollDependantAction;
use MyInvoice\Action\Payroll\PayrollEmploymentAgendaSummaryAction;
use MyInvoice\Action\Payroll\PayrollEmploymentDimensionAction;
use MyInvoice\Action\Payroll\PayrollEmploymentSurchargePolicyAction;
use MyInvoice\Action\Payroll\PayrollHourlyEvidenceAction;
use MyInvoice\Action\Payroll\PayrollEmploymentTerminationAction;
use MyInvoice\Action\Payroll\PayrollHealthInsuranceOverviewAction;
use MyInvoice\Action\Payroll\PayrollHealthInsuranceIsdsAction;
use MyInvoice\Action\Payroll\PayrollHealthNotificationAction;
use MyInvoice\Action\Payroll\PayrollInputImportsAction;
use MyInvoice\Action\Payroll\PayrollInputsAction;
use MyInvoice\Action\Payroll\PayrollInputsExportAction;
use MyInvoice\Action\Payroll\PayrollInstitutionAccountsAction;
use MyInvoice\Action\Payroll\PayrollInsuranceBreakdownAction;
use MyInvoice\Action\Payroll\PayrollJmhzCorrectionAction;
use MyInvoice\Action\Payroll\PayrollJmhzDeferralAction;
use MyInvoice\Action\Payroll\PayrollJmhzPost20Action;
use MyInvoice\Action\Payroll\PayrollJmhzIdentityAction;
use MyInvoice\Action\Payroll\PayrollJmhzProtocolImportAction;
use MyInvoice\Action\Payroll\PayrollJmhzExternalSubmissionAction;
use MyInvoice\Action\Payroll\PayrollJmhzExternalRootAction;
use MyInvoice\Action\Payroll\PayrollJmhzPvpojPreviewAction;
use MyInvoice\Action\Payroll\PayrollJmhzOrdinaryEvidenceAction;
use MyInvoice\Action\Payroll\PayrollJmhzPreparationAction;
use MyInvoice\Action\Payroll\PayrollJmhzSigningProfileAction;
use MyInvoice\Action\Payroll\PayrollJmhzSubmissionFreezeAction;
use MyInvoice\Action\Payroll\PayrollJmhzIsdsAction;
use MyInvoice\Action\Payroll\PayrollJmhzTransportAction;
use MyInvoice\Action\Payroll\PayrollJmhzXmlDryRunAction;
use MyInvoice\Action\Payroll\PayrollMonthlyChecklistAction;
use MyInvoice\Action\Payroll\PayrollMonthlyChecklistPrepareAction;
use MyInvoice\Action\Payroll\PayrollNetResultAction;
use MyInvoice\Action\Payroll\PayrollPaymentAction;
use MyInvoice\Action\Payroll\PayrollPeriodExportAction;
use MyInvoice\Action\Payroll\PayrollRiskySavingsAction;
use MyInvoice\Action\Payroll\PayrollPayoutRulesAction;
use MyInvoice\Action\Payroll\PayrollPeopleAction;
use MyInvoice\Action\Payroll\PayrollForeignPermitAction;
use MyInvoice\Action\Payroll\PayrollPersonProfileAction;
use MyInvoice\Action\Payroll\PayrollPersonQuickEditAction;
use MyInvoice\Action\Payroll\PayrollOpeningBalanceAction;
use MyInvoice\Action\Payroll\PayrollTakeoverWageAction;
use MyInvoice\Action\Payroll\PayrollPersonSensitiveRevealAction;
use MyInvoice\Action\Payroll\PayrollPersonStatutoryEvidenceAction;
use MyInvoice\Action\Payroll\PayrollTaxpayerDeclarationAction;
use MyInvoice\Action\Payroll\PayrollStatutoryEvidenceBulkDefaultsAction;
use MyInvoice\Action\Payroll\PayrollPostingReconciliationAction;
use MyInvoice\Action\Payroll\PayrollQuickInputsAction;
use MyInvoice\Action\Payroll\PayrollRegistrationAction;
use MyInvoice\Action\Payroll\PayrollRegistrationTransportAction;
use MyInvoice\Action\Payroll\PayrollRegzelAction;
use MyInvoice\Action\Payroll\PayrollRecurringComponentsAction;
use MyInvoice\Action\Payroll\PayrollRetentionAction;
use MyInvoice\Action\Payroll\PayrollRulesetAction;
use MyInvoice\Action\Payroll\PayrollRunValidationOverrideAction;
use MyInvoice\Action\Payroll\PayrollWarningSuppressionsAction;
use MyInvoice\Action\Payroll\PayrollRunsAction;
use MyInvoice\Action\Payroll\PayrollSicknessCaseAction;
use MyInvoice\Action\Payroll\PayrollSubmissionArtifactDownloadAction;
use MyInvoice\Action\Payroll\PayrollSubmissionDetailAction;
use MyInvoice\Action\Payroll\PayrollSubmissionInboxAction;
use MyInvoice\Action\Payroll\PayrollSubmissionOverviewAction;
use MyInvoice\Action\Payroll\PayrollSubmissionQueueAction;
use MyInvoice\Action\Payroll\PayrollSubmissionSettlementAction;
use MyInvoice\Action\Payroll\PayrollStatutoryObligationAction;
use MyInvoice\Action\Payroll\PayrollTimeAction;
use MyInvoice\Action\Payroll\PayrollImportedHoursAction;
use MyInvoice\Action\Payroll\PayrollTravelAction;
use MyInvoice\Action\Settings\SignatureDocumentSelectionAction;
use MyInvoice\Action\Settings\SigningProfilesAction;
use MyInvoice\Action\Settings\SupplierInvoiceCounterAction;
use MyInvoice\Action\Bank\BankEmailNoticeAction;
use MyInvoice\Action\Bank\BankStatementAction;
use MyInvoice\Action\Dashboard\SummaryAction;
use MyInvoice\Action\Dashboard\PurchaseSummaryAction;
use MyInvoice\Action\Invoice\BookInvoiceAction;
use MyInvoice\Action\Invoice\CancelInvoiceAction;
use MyInvoice\Action\Invoice\CreateInvoiceAction;
use MyInvoice\Action\Invoice\DeleteInvoiceAction;
use MyInvoice\Action\Invoice\ExportSelectedPdfAction;
use MyInvoice\Action\Invoice\InvoiceActivityAction;
use MyInvoice\Action\Invoice\GetInvoiceAction;
use MyInvoice\Action\Invoice\GetInvoiceItemsAction;
use MyInvoice\Action\Invoice\InvoiceIsdocAction;
use MyInvoice\Action\Invoice\IssueInvoiceAction;
use MyInvoice\Action\Invoice\ListInvoicesAction;
use MyInvoice\Action\Invoice\PreviewVarsymbolAction;
use MyInvoice\Action\Invoice\MarkPaidAction;
use MyInvoice\Action\Invoice\SetInvoiceProjectAction;
use MyInvoice\Action\Invoice\UnmarkPaidAction;
use MyInvoice\Action\Invoice\ListPaymentsAction;
use MyInvoice\Action\Invoice\CreatePaymentAction;
use MyInvoice\Action\Invoice\DeletePaymentAction;
use MyInvoice\Action\Invoice\CreatePaymentTaxDocumentAction;
use MyInvoice\Action\Invoice\BulkReissueAction;
use MyInvoice\Action\Invoice\CloneInvoiceAction;
use MyInvoice\Action\PurchaseInvoice\AdvanceCandidatesAction;
use MyInvoice\Action\PurchaseInvoice\SettlementCandidatesAction;
use MyInvoice\Action\PurchaseInvoice\CreatePurchaseInvoiceAction;
use MyInvoice\Action\PurchaseInvoice\DeletePurchaseInvoiceAction;
use MyInvoice\Action\PurchaseInvoice\DeletePurchaseInvoicePdfAction;
use MyInvoice\Action\PurchaseInvoice\DismissAdvanceSuggestionAction;
use MyInvoice\Action\PurchaseInvoice\DismissExtractionWarningAction;
use MyInvoice\Action\PurchaseInvoice\LinkAdvancePurchaseInvoiceAction;
use MyInvoice\Action\PurchaseInvoice\UnlinkAdvancePurchaseInvoiceAction;
use MyInvoice\Action\PurchaseInvoice\DownloadPurchaseInvoicePdfAction;
use MyInvoice\Action\PurchaseInvoice\DownloadPurchaseInvoiceSourceAction;
use MyInvoice\Action\PurchaseInvoice\OurPdfPurchaseInvoiceAction;
use MyInvoice\Action\PurchaseInvoice\ExportPurchaseInvoiceAction;
use MyInvoice\Action\PurchaseInvoice\ExportPurchaseInvoicesAction;
use MyInvoice\Action\PurchaseInvoice\GetPurchaseInvoiceAction;
use MyInvoice\Action\PurchaseInvoice\GetPurchaseInvoiceItemsAction;
use MyInvoice\Action\PurchaseInvoice\ImportStructuredPurchaseInvoiceAction;
use MyInvoice\Action\PurchaseInvoice\PaymentQrAction;
use MyInvoice\Action\PurchaseInvoice\PaymentOrderAction;
use MyInvoice\Action\PurchaseInvoice\BankPaymentOrderSubmissionAction;
use MyInvoice\Action\PurchaseInvoice\ListPurchaseInvoicesAction;
use MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceImportBatchesAction;
use MyInvoice\Action\PurchaseInvoice\SetPurchaseInvoiceDocumentKindAction;
use MyInvoice\Action\PurchaseInvoice\SetPurchaseInvoiceExpenseKindsAction;
use MyInvoice\Action\PurchaseInvoice\SetPurchaseInvoiceProjectAction;
use MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceActivityAction;
use MyInvoice\Action\PurchaseInvoice\ScanInboxAction;
use MyInvoice\Action\PurchaseInvoice\SetPurchaseInvoiceExchangeRateAction;
use MyInvoice\Action\PurchaseInvoice\SetPurchaseInvoiceItemsAction;
use MyInvoice\Action\PurchaseInvoice\TransitionPurchaseInvoiceStatusAction;
use MyInvoice\Action\PurchaseInvoice\UpdatePurchaseInvoiceAction;
use MyInvoice\Action\PurchaseInvoice\UploadPurchaseInvoicePdfAction;
use MyInvoice\Action\PriceList\PriceListItemAction;
use MyInvoice\Action\Recurring\RecurringTemplateAction;
use MyInvoice\Action\Invoice\IssueFinalFromProformaAction;
use MyInvoice\Action\Invoice\AdvanceCandidatesAction as InvoiceAdvanceCandidatesAction;
use MyInvoice\Action\Invoice\FinalCandidatesAction;
use MyInvoice\Action\Invoice\LinkAdvanceAction as LinkInvoiceAdvanceAction;
use MyInvoice\Action\Invoice\UnlinkAdvanceAction as UnlinkInvoiceAdvanceAction;
use MyInvoice\Action\Invoice\TaxDocumentAdvanceLinkAction;
use MyInvoice\Action\Invoice\PdfAction;
use MyInvoice\Action\Invoice\PublicInvoiceAttachmentAction;
use MyInvoice\Action\Invoice\PublicInvoiceGetAction;
use MyInvoice\Action\Invoice\PublicInvoicePdfAction;
use MyInvoice\Action\Invoice\PublicInvoiceIsdocAction;
use MyInvoice\Action\Invoice\PublicLinkAction;
use MyInvoice\Action\Invoice\ListPdfsAction;
use MyInvoice\Action\Invoice\DownloadArchivedPdfAction;
use MyInvoice\Action\Invoice\DownloadImportedPdfAction;
use MyInvoice\Action\Invoice\Attachment\ListAttachmentsAction;
use MyInvoice\Action\Invoice\Attachment\UploadAttachmentAction;
use MyInvoice\Action\Invoice\Attachment\DeleteAttachmentAction;
use MyInvoice\Action\Invoice\Attachment\DownloadAttachmentAction;
use MyInvoice\Action\Invoice\GetRecipientsAction;
use MyInvoice\Action\Invoice\SendEmailAction;
use MyInvoice\Action\Invoice\SendReminderAction;
use MyInvoice\Action\Invoice\BulkSendRemindersAction;
use MyInvoice\Action\Invoice\SendTestEmailAction;
use MyInvoice\Action\Invoice\SendTestReminderAction;
use MyInvoice\Action\Invoice\UpdateInvoiceAction;
use MyInvoice\Action\WorkReport\GetWorkReportAction;
use MyInvoice\Action\WorkReport\SaveWorkReportAction;
use MyInvoice\Action\WorkReport\SaveWorkReportMaterialsAction;
use MyInvoice\Action\WorkReport\DeleteWorkReportAction;
use MyInvoice\Action\WorkReport\WorkReportLinkAction;
use MyInvoice\Action\WorkReport\PublicWorkReportGetAction;
use MyInvoice\Action\WorkReport\PublicWorkReportRequestCodeAction;
use MyInvoice\Action\WorkReport\PublicWorkReportVerifyAction;
use MyInvoice\Action\Project\ArchiveProjectAction;
use MyInvoice\Action\Project\CreateProjectAction;
use MyInvoice\Action\Project\DeleteProjectAction;
use MyInvoice\Action\Project\GetProjectAction;
use MyInvoice\Action\Project\ListProjectsAction;
use MyInvoice\Action\Project\ProjectProfitAction;
use MyInvoice\Action\Project\ProjectStatsAction;
use MyInvoice\Action\Project\UpdateProjectAction;
use MyInvoice\Action\Auth\ApiMeAction;
use MyInvoice\Action\Auth\ForgotPasswordAction;
use MyInvoice\Action\Auth\LoginAction;
use MyInvoice\Action\Auth\LogoutAction;
use MyInvoice\Action\Auth\MeAction;
use MyInvoice\Action\Auth\MfaStepUpAction;
use MyInvoice\Action\Auth\PasskeyAction;
use MyInvoice\Action\Auth\ResetPasswordAction;
use MyInvoice\Action\Auth\SessionAction;
use MyInvoice\Action\Auth\SetupAction;
use MyInvoice\Action\Auth\SetupAresLookupAction;
use MyInvoice\Action\Auth\SetupCrpDphLookupAction;
use MyInvoice\Action\Auth\SetupSampleAction;
use MyInvoice\Action\Auth\SetupPreflightAction;
use MyInvoice\Action\Auth\SetupStatusAction;
use MyInvoice\Action\Auth\Tokens\CreateTokenAction;
use MyInvoice\Action\Auth\Tokens\DeleteTokenAction;
use MyInvoice\Action\Auth\Tokens\ListTokensAction;
use MyInvoice\Action\Auth\Tokens\RevokeTokenAction;
use MyInvoice\Action\Auth\TotpAction;
use MyInvoice\Action\Document\FoldersAction;
use MyInvoice\Action\Document\DocumentsAction;
use MyInvoice\Action\Document\UploadDocumentAction;
use MyInvoice\Action\Document\DocumentFileAction;
use MyInvoice\Action\Document\DocumentFilesAction;
use MyInvoice\Action\Document\LinkSearchAction;
use MyInvoice\Action\Document\DocumentJobsAction;
use MyInvoice\Action\Accounting\AccountingPeriodAction;
use MyInvoice\Action\Accounting\Attachment\DeleteJournalAttachmentAction;
use MyInvoice\Action\Accounting\Attachment\DownloadJournalAttachmentAction;
use MyInvoice\Action\Accounting\Attachment\ListJournalAttachmentsAction;
use MyInvoice\Action\Accounting\Attachment\PatchJournalAttachmentDescriptionAction;
use MyInvoice\Action\Accounting\Attachment\UploadJournalAttachmentAction;
use MyInvoice\Action\Accounting\JournalForDocumentAction;
use MyInvoice\Action\Accounting\JournalRelatedAction;
use MyInvoice\Action\Accounting\JournalSourceAction;
use MyInvoice\Action\Accounting\Note\CreateJournalNoteAction;
use MyInvoice\Action\Accounting\Note\DeleteJournalNoteAction;
use MyInvoice\Action\Accounting\Note\ListJournalNotesAction;
use MyInvoice\Action\Accounting\Note\PatchJournalNoteAction;
use MyInvoice\Action\Accounting\Assets\AssetAction;
use MyInvoice\Action\Accounting\Assets\AssetLifecycleAction;
use MyInvoice\Action\Accounting\Assets\DepreciationAction;
use MyInvoice\Action\Accounting\ChartOfAccountsAction;
use MyInvoice\Action\Accounting\CostCenterAction;
use MyInvoice\Action\Accounting\Closing\ClosingAction;
use MyInvoice\Action\Accounting\Closing\DocumentSeriesAction;
use MyInvoice\Action\Accounting\Closing\JournalTransferAction;
use MyInvoice\Action\Accounting\Closing\TaxBaseReportAction;
use MyInvoice\Action\Accounting\JournalAction;
use MyInvoice\Action\Accounting\JournalDocumentLinkAction;
use MyInvoice\Action\Accounting\JournalTemplateAction;
use MyInvoice\Action\Accounting\PayrollAction;
use MyInvoice\Action\Accounting\PayrollEmployeeAction;
use MyInvoice\Action\Accounting\PeriodLockAction;
use MyInvoice\Action\Accounting\PostingRuleAction;
use MyInvoice\Action\Accounting\Reports\AccountStatementAction;
use MyInvoice\Action\Accounting\Reports\BalanceInventoryAction;
use MyInvoice\Action\Accounting\Reports\EntityCategoryAction;
use MyInvoice\Action\Accounting\Reports\FinancialStatementAction;
use MyInvoice\Action\Accounting\Reports\GeneralLedgerAction;
use MyInvoice\Action\Accounting\Reports\MonthlyReportAction;
use MyInvoice\Action\Accounting\Reports\PayrollSheetAction;
use MyInvoice\Action\Accounting\Reports\ReportingSettingsAction;
use MyInvoice\Action\Accounting\Reports\SaldoAction;
use MyInvoice\Action\Accounting\Reports\SmallAssetReportAction;
use MyInvoice\Action\Accounting\Reports\TrialBalanceAction;
use MyInvoice\Action\License\LicenseBillingAction;
use MyInvoice\Action\License\LicenseStatusAction;
use MyInvoice\Action\License\LicenseSummaryAction;
use MyInvoice\Action\License\ActivateLicenseAction;
use MyInvoice\Action\License\DeactivateLicenseAction;
use MyInvoice\Action\License\RefreshLicenseAction;
use MyInvoice\Action\License\CancelRenewalLicenseAction;
use MyInvoice\Action\License\ResumeRenewalLicenseAction;
use MyInvoice\Action\License\StorageQuoteAction;
use MyInvoice\Action\License\StorageUpgradeAction;
use MyInvoice\Action\License\UpgradeQuoteLicenseAction;
use MyInvoice\Action\License\UpgradeLicenseAction;
use MyInvoice\Action\License\SupportLinkAction;
use MyInvoice\Action\License\AnnualSwitchAction;
use MyInvoice\Action\License\AnnualSwitchQuoteAction;
use MyInvoice\Action\License\TierQuoteAction;
use MyInvoice\Action\License\TierChangeAction;
use MyInvoice\Action\License\PayrollQuoteAction;
use MyInvoice\Action\License\PayrollChangeAction;
use MyInvoice\Action\License\PerformanceQuoteAction;
use MyInvoice\Action\License\PerformanceChangeAction;
use MyInvoice\Action\License\ChangeStatusAction;
use MyInvoice\Action\License\PurchaseStartAction;
use MyInvoice\Action\License\PurchaseCompleteAction;
use MyInvoice\Action\System\HealthAction;
use MyInvoice\Action\System\OpenApiAction;
use MyInvoice\Action\System\VersionAction;
use MyInvoice\Action\Mcp\HostedMcpEndpointAction;
use MyInvoice\Action\Mcp\HostedMcpSettingsAction;
use MyInvoice\Action\Mcp\McpOAuthAction;
use MyInvoice\Action\Mcp\McpOAuthGrantsAction;
use MyInvoice\Action\Admin\UpdateAction;
use Slim\App;

final class Routes
{
    public static function register(App $app): void
    {
        \MyInvoice\Routes\ServiceLifecycleRoutes::register($app);
        \MyInvoice\Routes\FundingRoutes::register($app);
        \MyInvoice\Routes\PropertyAccountingCatalogRoutes::register($app);
        \MyInvoice\Routes\SecuritiesDebt504Routes::register($app);
        \MyInvoice\Routes\FrameworkConversionRoutes::register($app);
        \MyInvoice\Routes\EetSettingsRoutes::register($app);
        \MyInvoice\Routes\EetPaymentRoutes::register($app);
        $app->get('/api/health',  HealthAction::class);
        $app->get('/api/version', VersionAction::class);
        $app->get('/api/public/microsoft365-imap-setup', DownloadMicrosoft365ImapSetupAction::class);

        $app->get   ('/api/mcp/settings', [HostedMcpSettingsAction::class, 'show']);
        $app->put   ('/api/mcp/settings', [HostedMcpSettingsAction::class, 'update']);
        $app->get   ('/api/mcp/diagnostics', [HostedMcpSettingsAction::class, 'diagnostics']);
        $app->get   ('/api/mcp/grants', [McpOAuthGrantsAction::class, 'listing']);
        $app->delete('/api/mcp/grants/{id:[0-9]+}', [McpOAuthGrantsAction::class, 'revoke']);
        $app->map   (['GET', 'POST', 'DELETE'], '/mcp', [HostedMcpEndpointAction::class, 'handle']);
        $app->get   ('/.well-known/oauth-protected-resource', [McpOAuthAction::class, 'protectedResource']);
        $app->get   ('/.well-known/oauth-protected-resource/mcp', [McpOAuthAction::class, 'protectedResource']);
        $app->get   ('/.well-known/oauth-authorization-server', [McpOAuthAction::class, 'serverMetadata']);
        $app->post  ('/oauth/register', [McpOAuthAction::class, 'register']);
        $app->map   (['GET', 'POST'], '/oauth/authorize', [McpOAuthAction::class, 'authorize']);
        $app->post  ('/oauth/token', [McpOAuthAction::class, 'token']);

        // Public REST API v1 — dokumentace
        $app->get('/api/openapi.yaml', [OpenApiAction::class, 'spec']);
        $app->get('/api/docs',         [OpenApiAction::class, 'docs']);       // Swagger UI (Try it out)
        $app->get('/api/reference',    [OpenApiAction::class, 'reference']);  // Redoc (pretty static)
        $app->get('/api/scalar',       [OpenApiAction::class, 'scalar']);     // Scalar (moderní reference)

        // Admin — kontrola a upgrade nové verze (M9, issue „Kontrola a upgrade")
        $app->get  ('/api/admin/update/status',  [UpdateAction::class, 'status']);
        $app->get  ('/api/admin/update/preflight', [UpdateAction::class, 'preflight']);
        $app->post ('/api/admin/update/refresh', [UpdateAction::class, 'refresh']);
        $app->post ('/api/admin/update/trigger', [UpdateAction::class, 'trigger']);
        $app->post ('/api/admin/update/cancel',  [UpdateAction::class, 'cancel']);
        $app->get  ('/api/admin/update/changes', [UpdateAction::class, 'changes']);
        $app->get  ('/api/admin/update/history', [UpdateAction::class, 'history']);
        $app->post ('/api/admin/update/history/{id:[0-9]+}/send', [UpdateAction::class, 'sendRun']);
        $app->get  ('/api/admin/update/settings', [UpdateAction::class, 'settings']);
        $app->put  ('/api/admin/update/settings', [UpdateAction::class, 'saveSettings']);
        $app->post ('/api/admin/update/settings/test', [UpdateAction::class, 'testSettings']);
        $app->get  ('/api/whats-new', [\MyInvoice\Action\System\WhatsNewAction::class, 'show']);
        $app->post ('/api/whats-new/seen', [\MyInvoice\Action\System\WhatsNewAction::class, 'seen']);

        // Admin — Systém → Diagnostika: audit prostředí a podklad k incidentu podpory.
        // Balíček se NIKAM neodesílá; zákazník si ho stáhne a k incidentu ho přiloží sám.
        $app->get  ('/api/admin/diagnostics',                 [DiagnosticsAction::class, 'report']);
        $app->get  ('/api/admin/diagnostics/logs',            [DiagnosticsAction::class, 'logPreview']);
        $app->get  ('/api/admin/diagnostics/bundle/preview',  [DiagnosticsAction::class, 'preview']);
        $app->get  ('/api/admin/diagnostics/bundle/download', [DiagnosticsAction::class, 'download']);
        $app->post ('/api/admin/diagnostics/bundle',          [DiagnosticsAction::class, 'create']);
        // Šifrování mzdového archivu a rotace klíče: akce z kontrol Diagnostiky.
        $app->post ('/api/admin/diagnostics/payroll-archive/reencrypt', [\MyInvoice\Action\Admin\PayrollArchiveEncryptionAction::class, 'reencrypt']);
        $app->post ('/api/admin/diagnostics/payroll-archive/rewrap',    [\MyInvoice\Action\Admin\PayrollArchiveEncryptionAction::class, 'rewrap']);
        $app->post ('/api/admin/diagnostics/payroll-archive/measure',   [\MyInvoice\Action\Admin\PayrollArchiveEncryptionAction::class, 'measure']);

        $app->get   ('/api/admin/roles',                    [RoleAdminAction::class, 'list']);
        $app->get   ('/api/admin/roles/permissions',        [RoleAdminAction::class, 'permissions']);
        $app->get   ('/api/admin/roles/{id:[0-9]+}',        [RoleAdminAction::class, 'detail']);
        $app->post  ('/api/admin/roles',                    [RoleAdminAction::class, 'create']);
        $app->put   ('/api/admin/roles/{id:[0-9]+}',        [RoleAdminAction::class, 'update']);
        $app->post  ('/api/admin/roles/{id:[0-9]+}/duplicate', [RoleAdminAction::class, 'duplicate']);
        $app->delete('/api/admin/roles/{id:[0-9]+}',        [RoleAdminAction::class, 'delete']);
        $app->get   ('/api/admin/suppliers/search',          SupplierSearchAction::class);

        // Admin — správa ukázkových (sample) dat (issue #162); admin-only přes PermissionMiddleware
        $app->get   ('/api/maintenance/sample-data', [\MyInvoice\Action\Maintenance\SampleDataAction::class, 'status']);
        $app->delete('/api/maintenance/sample-data', [\MyInvoice\Action\Maintenance\SampleDataAction::class, 'delete']);

        // Slug helper (název → kód) — sdílený Slugifier; předvyplnění kódu v UI číselníků (eshop, admin/codebooks)
        $app->get   ('/api/slug', \MyInvoice\Action\SlugAction::class);

        $app->post('/api/public/myeet/preflight', [\MyInvoice\Action\Auth\MyeetCheckoutActivationAction::class, 'preflight']);
        $app->post('/api/public/myeet/activate', [\MyInvoice\Action\Auth\MyeetCheckoutActivationAction::class, 'activate']);
        $app->post('/api/public/myeet/license', [\MyInvoice\Action\Auth\MyeetCheckoutActivationAction::class, 'license']);
        foreach (['google', 'apple'] as $myeetProvider) {
            $app->get('/api/public/myeet/auth/' . $myeetProvider, [\MyInvoice\Action\Auth\MyeetCheckoutOidcAction::class, 'start'])
                ->setArgument('provider', $myeetProvider);
            $app->get('/api/public/myeet/auth/' . $myeetProvider . '/callback', [\MyInvoice\Action\Auth\MyeetCheckoutOidcAction::class, 'callback'])
                ->setArgument('provider', $myeetProvider);
        }
        $app->post('/api/public/myeet/auth/apple/callback', [\MyInvoice\Action\Auth\MyeetCheckoutOidcAction::class, 'appleFormCallback']);

        $app->get('/api/public/mobile-auth/providers', [\MyInvoice\Action\Auth\MobileOidcAction::class, 'providers']);
        $app->map(['GET', 'POST'], '/api/auth/mobile/authorize', [\MyInvoice\Action\Auth\MobileOidcAction::class, 'authorize']);
        $app->post('/api/public/mobile-auth/token', [\MyInvoice\Action\Auth\MobileOidcAction::class, 'token']);
        $app->post('/api/public/mobile-auth/identity', [\MyInvoice\Action\Auth\MobileOidcAction::class, 'identity']);
        $app->post('/api/public/mobile-auth/nonce', [\MyInvoice\Action\Auth\MobileOidcNativeAction::class, 'nonce']);
        $app->post('/api/public/mobile-auth/native', [\MyInvoice\Action\Auth\MobileOidcNativeAction::class, 'native']);
        $app->post('/api/public/mobile-auth/native/token', [\MyInvoice\Action\Auth\MobileOidcNativeAction::class, 'token']);
        $app->post('/api/public/mobile-auth/native/retry', [\MyInvoice\Action\Auth\MobileOidcNativeAction::class, 'retry']);

        $app->group('/api/auth', function ($g) {
            $g->get ('/setup-status',    SetupStatusAction::class);
            $g->get ('/setup-preflight', SetupPreflightAction::class);        // audit prostředí před prvním setupem (jen dokud není admin)
            $g->post('/setup',           SetupAction::class);
            $g->post('/setup-ares-lookup', SetupAresLookupAction::class);  // public ARES proxy během setup wizardu
            $g->post('/setup-crpdph-lookup', SetupCrpDphLookupAction::class);  // public proxy do registru plátců DPH (účty z DIČ)
            $g->post('/setup-sample',    SetupSampleAction::class);         // public sample data generator (jen pokud nejsou data)
            $g->post('/login',           LoginAction::class);
            // Výměna hesla (a TOTP) za API token pro aplikace bez webového přihlášení.
            $g->post('/password-token',  \MyInvoice\Action\Auth\PasswordTokenAction::class);
            $g->get ('/domain-context',  \MyInvoice\Action\Auth\DomainContextAction::class);
            $g->post('/domain-login/start',     [\MyInvoice\Action\Auth\DomainLoginAction::class, 'start']);
            $g->post('/domain-login/authorize', [\MyInvoice\Action\Auth\DomainLoginAction::class, 'authorize']);
            $g->post('/domain-login/exchange',  [\MyInvoice\Action\Auth\DomainLoginAction::class, 'exchange']);
            $g->post('/webauthn/login/options', [LoginAction::class, 'passkeyOptions']);
            // Přihlášení přes poskytovatele identity (OpenID Connect), viz OidcAction.
            // Cesty jsou doslovné kvůli seznamům veřejných a self-service cest; další
            // poskytovatel přidá vlastní řádky (a do OidcProviderRegistry::PROVIDERS).
            $g->get   ('/oidc/entra/login',    [\MyInvoice\Action\Auth\OidcAction::class, 'login'])->setArgument('provider', 'entra');
            $g->get   ('/oidc/entra/callback', [\MyInvoice\Action\Auth\OidcAction::class, 'callback'])->setArgument('provider', 'entra');
            $g->post  ('/oidc/entra/link',     [\MyInvoice\Action\Auth\OidcAction::class, 'link'])->setArgument('provider', 'entra');
            $g->post  ('/oidc/entra/step-up',  [\MyInvoice\Action\Auth\OidcAction::class, 'stepUp'])->setArgument('provider', 'entra');
            // Google, Apple a Seznam nahrazují jen heslo: přihlášení a propojení, ověření citlivé operace ne.
            foreach (['google', 'apple', 'seznam'] as $oidcProvider) {
                $g->get ('/oidc/' . $oidcProvider . '/login',    [\MyInvoice\Action\Auth\OidcAction::class, 'login'])->setArgument('provider', $oidcProvider);
                $callback = $oidcProvider === 'seznam'
                    ? [\MyInvoice\Action\Auth\OidcAction::class, 'callback']
                    : [\MyInvoice\Action\Auth\MyeetCheckoutOidcAction::class, 'signInCallback'];
                $g->get ('/oidc/' . $oidcProvider . '/callback', $callback)->setArgument('provider', $oidcProvider);
                $g->post('/oidc/' . $oidcProvider . '/link',     [\MyInvoice\Action\Auth\OidcAction::class, 'link'])->setArgument('provider', $oidcProvider);
            }
            $g->post  ('/oidc/apple/callback', [\MyInvoice\Action\Auth\OidcAction::class, 'formCallback'])->setArgument('provider', 'apple');
            $g->get   ('/oidc/identities',                [\MyInvoice\Action\Auth\OidcAction::class, 'identities']);
            $g->delete('/oidc/identities/{id:[0-9]+}',    [\MyInvoice\Action\Auth\OidcAction::class, 'unlink']);
            $g->post('/logout',          LogoutAction::class);
            $g->get ('/me',              MeAction::class);
            $g->get ('/myeet/checkout',  [\MyInvoice\Action\Auth\MyeetCheckoutOidcAction::class, 'account']);
            $g->post('/myeet/renew',     \MyInvoice\Action\Auth\MyeetRenewalAction::class);
            $g->get ('/api-me',          ApiMeAction::class);  // connection-test pro bearer i session
            $g->post('/change-password', ChangePasswordAction::class);
            $g->post('/forgot',          ForgotPasswordAction::class);
            $g->post('/reset',           ResetPasswordAction::class);
            // TOTP (2FA)
            $g->get ('/totp/status',     [TotpAction::class, 'status']);
            $g->post('/totp/setup',      [TotpAction::class, 'setup']);
            $g->post('/totp/enable',     [TotpAction::class, 'enable']);
            // WebAuthn/passkeys — interní session-only self-service API
            $g->get   ('/webauthn/credentials',              [PasskeyAction::class, 'credentials']);
            $g->post  ('/webauthn/register/options',          [PasskeyAction::class, 'registerOptions']);
            $g->post  ('/webauthn/register/verify',           [PasskeyAction::class, 'registerVerify']);
            $g->post  ('/webauthn/login/verify',              [PasskeyAction::class, 'loginVerify']);
            $g->post  ('/webauthn/step-up/options',           [PasskeyAction::class, 'stepUpOptions']);
            $g->post  ('/webauthn/step-up/verify',            [PasskeyAction::class, 'stepUpVerify']);
            $g->patch ('/webauthn/credentials/{id:[0-9]+}',   [PasskeyAction::class, 'rename']);
            $g->delete('/webauthn/credentials/{id:[0-9]+}',   [PasskeyAction::class, 'revoke']);
            $g->post  ('/webauthn/credentials/{id:[0-9]+}/test/options', [PasskeyAction::class, 'testOptions']);
            $g->post  ('/webauthn/credentials/{id:[0-9]+}/test/verify',  [PasskeyAction::class, 'testVerify']);
            $g->post  ('/mfa/step-up/totp',                   [MfaStepUpAction::class, 'totp']);
            $g->post  ('/mfa/step-up/recovery',               [MfaStepUpAction::class, 'recovery']);
            $g->get   ('/mfa/recovery-codes',                 [\MyInvoice\Action\Auth\MfaRecoveryCodeAction::class, 'status']);
            $g->post  ('/mfa/recovery-codes',                 [\MyInvoice\Action\Auth\MfaRecoveryCodeAction::class, 'generate']);
            // Dobrovolná nabídka MFA — „pokračovat bez ověření". Jen když se MFA nevynucuje;
            // při require_mfa = true endpoint odpoví 409 (viz MfaOfferService::dismiss).
            $g->post  ('/mfa/offer/dismiss',                  [\MyInvoice\Action\Auth\MfaOfferAction::class, 'dismiss']);
            $g->get   ('/session/status',                     [SessionAction::class, 'status']);
            $g->post  ('/session/activity',                   [SessionAction::class, 'activity']);
            $g->post  ('/session/lock',                       [SessionAction::class, 'lock']);
            $g->get   ('/session/lock-preference',            [SessionAction::class, 'lockPreference']);
            $g->put   ('/session/lock-preference',            [SessionAction::class, 'updateLockPreference']);
            // Výchozí firma uživatele (přepínač firem) — viz DefaultSupplierService.
            $g->put   ('/default-supplier',                   \MyInvoice\Action\Auth\DefaultSupplierAction::class);
            $g->post  ('/session/unlock/options',             [SessionAction::class, 'unlockOptions']);
            $g->post  ('/session/unlock/verify',              [SessionAction::class, 'unlockVerify']);
            // API tokeny (Personal Access Tokens) — správa jen ze session auth
            $g->get   ('/tokens',                  ListTokensAction::class);
            $g->post  ('/tokens',                  CreateTokenAction::class);
            $g->delete('/tokens/{id:[0-9]+}',      RevokeTokenAction::class);
            // Trvalé smazání — na rozdíl od zrušení po něm v přehledu nezůstane
            // náhrobek a volání v api-logu ztratí přiřazení k tokenu.
            $g->delete('/tokens/{id:[0-9]+}/purge', DeleteTokenAction::class);
            // Volitelný IP allowlist tokenu (IPv4/IPv6, adresa i CIDR rozsah)
            $g->get   ('/tokens/{id:[0-9]+}/ips',                  [\MyInvoice\Action\Auth\Tokens\TokenIpRuleAction::class, 'list']);
            $g->post  ('/tokens/{id:[0-9]+}/ips',                  [\MyInvoice\Action\Auth\Tokens\TokenIpRuleAction::class, 'create']);
            $g->delete('/tokens/{id:[0-9]+}/ips/{ipId:[0-9]+}',    [\MyInvoice\Action\Auth\Tokens\TokenIpRuleAction::class, 'delete']);
            // Úhrady z tokenu bez kontextu EET eviduje externí systém (e-shop)
            $g->put   ('/tokens/{id:[0-9]+}/eet-external',         \MyInvoice\Action\Auth\Tokens\TokenEetExternalAction::class);
            // Log volání veřejného API vlastními tokeny (MCP server i přímá integrace)
            $g->get   ('/api-log',                 \MyInvoice\Action\Auth\Tokens\ApiRequestLogAction::class);
        });

        // Licencování a aktivace (E4) — admin only (RoutePermissionMap → superadmin).
        $app->get ('/api/license/status',        LicenseStatusAction::class);
        $app->get ('/api/license/summary',       LicenseSummaryAction::class);
        // ⚠️ Jediná výjimka z té brány: dunning stav (co dlužím, dokdy, kde zaplatit)
        // vidí i běžný admin — jinak se o neúspěšné platbě dozví až tím, že
        // instalace přestane fungovat. Rozsah viz BillingSnapshot::dunning().
        $app->get ('/api/license/billing',       LicenseBillingAction::class);
        // Přehled využití licence pro veřejné API a MCP (superadmin); záložka Licence volá admin cestu.
        $app->get ('/api/license-usage',         \MyInvoice\Action\License\LicenseUsageAction::class);
        $app->post('/api/license/activate',      ActivateLicenseAction::class);
        // ⚠️ Mimo admin bránu schválně: tohle volá licenční server, ne člověk.
        // Autentizace je Ed25519 podpis obálky, ověřený zabudovaným veřejným
        // klíčem — nepodepsaný požadavek neudělá nic.
        $app->post('/api/managed/license',       \MyInvoice\Action\License\ManagedLicenseAction::class);
        $app->post('/api/license/deactivate',    DeactivateLicenseAction::class);
        // Okamžité stažení rozsahu z licenčního serveru — zaplacené navýšení
        // se jinak projeví až denní obnovou tokenu a zákazník kouká na staré
        // počty. Nic nekupuje, jen si řekne o čerstvý token.
        $app->post('/api/license/refresh',       RefreshLicenseAction::class);
        // Vypnutí automatického prodlužování — licence doběhne do valid_until.
        $app->post('/api/license/cancel-renewal', CancelRenewalLicenseAction::class);
        $app->post('/api/license/resume-renewal', ResumeRenewalLicenseAction::class);
        // In-place navýšení počtu uživatelů (poměrný doplatek z uložené karty).
        $app->post('/api/license/upgrade/quote', UpgradeQuoteLicenseAction::class);
        $app->post('/api/license/upgrade',       UpgradeLicenseAction::class);
        // Rozšíření úložiště hostované instance (poměrný doplatek z karty).
        $app->post('/api/license/quota/quote', StorageQuoteAction::class);
        $app->post('/api/license/quota',       StorageUpgradeAction::class);
        $app->post('/api/license/tier/quote', TierQuoteAction::class);
        $app->post('/api/license/tier',       TierChangeAction::class);
        // Přechod z měsíčního předplatného na roční. Roční období se přilepí
        // na konec už zaplaceného měsíce, takže se zaplacené dny neztratí.
        // Zpátky ani o rok dopředu to nejde - server to odmítne sám.
        $app->post('/api/license/period/quote', AnnualSwitchQuoteAction::class);
        $app->post('/api/license/period',       AnnualSwitchAction::class);
        $app->post('/api/license/payroll/quote', PayrollQuoteAction::class);
        $app->post('/api/license/payroll',       PayrollChangeAction::class);
        $app->post('/api/license/performance/quote', PerformanceQuoteAction::class);
        $app->post('/api/license/performance',       PerformanceChangeAction::class);
        $app->post('/api/license/change-status', ChangeStatusAction::class);
        // Nový nákup: PKCE session a serverový claim bez licenčního klíče v URL.
        $app->post('/api/license/purchase/start', PurchaseStartAction::class);
        $app->post('/api/license/purchase/complete', PurchaseCompleteAction::class);
        // Přihlášený přechod na portál podpory (myucto.cz/support) — jednorázový token.
        $app->post('/api/license/support-link',  SupportLinkAction::class);

        // ARES + VIES lookups (vyžadují auth)
        $app->post('/api/clients/lookup-ares', AresLookupAction::class);
        $app->post('/api/clients/lookup-vies', ViesLookupAction::class);
        $app->post('/api/clients/lookup-bank', CrpDphLookupAction::class);  // účty z DIČ přes registr plátců DPH

        // Globální vyhledávač pro sidebar (klienti/dodavatelé + vydané/přijaté faktury)
        $app->get('/api/search', \MyInvoice\Action\Search\GlobalSearchAction::class);
        // Ke které firmě doklad patří — frontend podle toho přepne firmu u odkazu na doklad jiné firmy.
        $app->get('/api/locate/{type}/{id:[0-9]+}', \MyInvoice\Action\Search\LocateEntityAction::class);
        $app->get('/api/branding-profiles', [BrandingProfilesAction::class, 'publicList']);

        // Codebooks
        $app->get('/api/codebooks/countries',  [CodebookAction::class, 'countries']);
        $app->get('/api/codebooks/currencies', [CodebookAction::class, 'currencies']);
        $app->get('/api/codebooks/vat-rates',  [CodebookAction::class, 'vatRates']);
        $app->get('/api/codebooks/units',      [CodebookAction::class, 'units']);
        $app->get('/api/codebooks/years',      [CodebookAction::class, 'years']);
        $app->get('/api/codebooks/cnb-rate',   \MyInvoice\Action\Codebook\CnbRateAction::class);

        // Expense categories (pro rozpad nákladů v CRM dashboardu)
        $app->get   ('/api/expense-categories',                  [\MyInvoice\Action\Codebook\ExpenseCategoriesAction::class, 'list']);
        $app->post  ('/api/expense-categories',                  [\MyInvoice\Action\Codebook\ExpenseCategoriesAction::class, 'create']);
        $app->put   ('/api/expense-categories/{id:[0-9]+}',      [\MyInvoice\Action\Codebook\ExpenseCategoriesAction::class, 'update']);
        $app->delete('/api/expense-categories/{id:[0-9]+}',      [\MyInvoice\Action\Codebook\ExpenseCategoriesAction::class, 'delete']);

        // Revenue categories (pro rozpad tržeb v CRM dashboardu + Stats)
        $app->get   ('/api/revenue-categories',                  [\MyInvoice\Action\Codebook\RevenueCategoriesAction::class, 'list']);
        $app->post  ('/api/revenue-categories',                  [\MyInvoice\Action\Codebook\RevenueCategoriesAction::class, 'create']);
        $app->put   ('/api/revenue-categories/{id:[0-9]+}',      [\MyInvoice\Action\Codebook\RevenueCategoriesAction::class, 'update']);
        $app->delete('/api/revenue-categories/{id:[0-9]+}',      [\MyInvoice\Action\Codebook\RevenueCategoriesAction::class, 'delete']);

        // Ceníkové položky (interní session API; správa admin, čtení accountant)
        $app->get   ('/api/price-list-items', [PriceListItemAction::class, 'list']);
        $app->get   ('/api/price-list-items/pos-picker', [PriceListItemAction::class, 'posPicker']);
        $app->get   ('/api/price-list-items/pos-categories', [PriceListItemAction::class, 'posCategories']);
        $app->post  ('/api/price-list-items', [PriceListItemAction::class, 'create']);
        $app->get   ('/api/price-list-items/{id:[0-9]+}', [PriceListItemAction::class, 'get']);
        $app->put   ('/api/price-list-items/{id:[0-9]+}', [PriceListItemAction::class, 'update']);
        $app->delete('/api/price-list-items/{id:[0-9]+}', [PriceListItemAction::class, 'delete']);
        $app->get   ('/api/price-list-items/{id:[0-9]+}/resolve', [PriceListItemAction::class, 'resolve']);
        $app->get   ('/api/price-list-items/{id:[0-9]+}/prices', [PriceListItemAction::class, 'prices']);
        $app->put   ('/api/price-list-items/{id:[0-9]+}/prices/{currencyCode:[A-Za-z][A-Za-z][A-Za-z]}', [PriceListItemAction::class, 'upsertPrice']);
        $app->delete('/api/price-list-items/{id:[0-9]+}/prices/{currencyCode:[A-Za-z][A-Za-z][A-Za-z]}', [PriceListItemAction::class, 'deletePrice']);
        $app->get   ('/api/price-list-items/{id:[0-9]+}/customer-overrides', [PriceListItemAction::class, 'customerOverrides']);
        $app->put   ('/api/price-list-items/{id:[0-9]+}/customer-overrides/{clientId:[0-9]+}/{currencyCode:[A-Za-z][A-Za-z][A-Za-z]}', [PriceListItemAction::class, 'upsertCustomerOverride']);
        $app->delete('/api/price-list-items/{id:[0-9]+}/customer-overrides/{clientId:[0-9]+}/{currencyCode:[A-Za-z][A-Za-z][A-Za-z]}', [PriceListItemAction::class, 'deleteCustomerOverride']);

        // Roční daňové konstanty (globální číselník, override defaultů z TaxConstants; migrace 0079)
        $app->get   ('/api/codebooks/tax-constants',                [\MyInvoice\Action\Codebook\TaxConstantsAction::class, 'list']);
        $app->put   ('/api/codebooks/tax-constants/{year:[0-9]+}',  [\MyInvoice\Action\Codebook\TaxConstantsAction::class, 'update']);
        $app->delete('/api/codebooks/tax-constants/{year:[0-9]+}',  [\MyInvoice\Action\Codebook\TaxConstantsAction::class, 'reset']);

        // Sazby DPH členských států pro OSS (globální číselník; zápis jen superadmin — OSS-9)
        $app->get   ('/api/codebooks/oss-member-state-rates',                [\MyInvoice\Action\Codebook\OssMemberStateRatesAction::class, 'list']);
        $app->post  ('/api/codebooks/oss-member-state-rates',                [\MyInvoice\Action\Codebook\OssMemberStateRatesAction::class, 'create']);
        $app->put   ('/api/codebooks/oss-member-state-rates/{id:[0-9]+}',    [\MyInvoice\Action\Codebook\OssMemberStateRatesAction::class, 'update']);
        $app->delete('/api/codebooks/oss-member-state-rates/{id:[0-9]+}',    [\MyInvoice\Action\Codebook\OssMemberStateRatesAction::class, 'delete']);

        // Státní a ostatní svátky (globální číselník, z. 245/2000 Sb.; zápis jen superadmin — migrace 1781).
        // Jeden řádek posouvá přes § 33 odst. 4 daňového řádu lhůty všech firem v instanci.
        $app->get   ('/api/codebooks/public-holidays',              [\MyInvoice\Action\Codebook\PublicHolidaysAction::class, 'list']);
        $app->post  ('/api/codebooks/public-holidays',              [\MyInvoice\Action\Codebook\PublicHolidaysAction::class, 'create']);
        $app->put   ('/api/codebooks/public-holidays/{id:[0-9]+}',  [\MyInvoice\Action\Codebook\PublicHolidaysAction::class, 'update']);
        $app->delete('/api/codebooks/public-holidays/{id:[0-9]+}',  [\MyInvoice\Action\Codebook\PublicHolidaysAction::class, 'delete']);

        // VAT klasifikační kódy (pro DPHDP3 + KH)
        $app->get   ('/api/vat-classifications',                 [\MyInvoice\Action\Codebook\VatClassificationsAction::class, 'list']);
        $app->get   ('/api/vat-classifications/lines',           [\MyInvoice\Action\Codebook\VatClassificationsAction::class, 'lines']);
        $app->post  ('/api/vat-classifications',                 [\MyInvoice\Action\Codebook\VatClassificationsAction::class, 'create']);
        $app->put   ('/api/vat-classifications/{id:[0-9]+}',     [\MyInvoice\Action\Codebook\VatClassificationsAction::class, 'update']);
        $app->delete('/api/vat-classifications/{id:[0-9]+}',     [\MyInvoice\Action\Codebook\VatClassificationsAction::class, 'delete']);

        // Clients
        $app->get   ('/api/clients',                 ListClientsAction::class);
        $app->get   ('/api/clients/duplicates',      ClientDuplicatesAction::class);  // FR 2 — report duplicitních karet (IČO/DIČ)
        $app->post  ('/api/clients',                 CreateClientAction::class);
        $app->get   ('/api/clients/{id:[0-9]+}',     GetClientAction::class);
        $app->get   ('/api/clients/{id:[0-9]+}/vat-status', ClientVatStatusAction::class);  // online ARES/VIES plátcovství
        $app->get   ('/api/clients/{id:[0-9]+}/document-dic', [\MyInvoice\Action\Client\ClientDocumentDicAction::class, 'preview']);
        $app->post  ('/api/clients/{id:[0-9]+}/document-dic', [\MyInvoice\Action\Client\ClientDocumentDicAction::class, 'apply']);
        $app->put   ('/api/clients/{id:[0-9]+}',     UpdateClientAction::class);
        $app->post  ('/api/clients/{id:[0-9]+}/archive',   ArchiveClientAction::class);
        $app->post  ('/api/clients/{id:[0-9]+}/unarchive', ArchiveClientAction::class);
        $app->get   ('/api/clients/{id:[0-9]+}/merge-preview', [\MyInvoice\Action\Client\ClientMergeAction::class, 'preview']);  // náhled sloučení duplicitní karty do {id}
        $app->post  ('/api/clients/{id:[0-9]+}/merge',         [\MyInvoice\Action\Client\ClientMergeAction::class, 'merge']);
        $app->delete('/api/clients/{id:[0-9]+}',           DeleteClientAction::class);
        $app->get   ('/api/clients/{id:[0-9]+}/bank-accounts', [ClientBankAccountAction::class, 'list']);
        $app->post  ('/api/clients/{id:[0-9]+}/bank-accounts', [ClientBankAccountAction::class, 'create']);
        $app->post  ('/api/clients/{id:[0-9]+}/bank-accounts/sync-registry', [ClientBankAccountAction::class, 'syncRegistry']);
        $app->delete('/api/clients/{id:[0-9]+}/bank-accounts/{accountId:[0-9]+}', [ClientBankAccountAction::class, 'delete']);
        // Sledovací odkaz na výkaz práce (klient — všechny otevřené výkazy klienta)
        $app->get   ('/api/clients/{id:[0-9]+}/work-report-link',            [WorkReportLinkAction::class, 'getClient']);
        $app->get   ('/api/clients/{id:[0-9]+}/work-report-link/recipients', [WorkReportLinkAction::class, 'recipientsClient']);
        $app->post  ('/api/clients/{id:[0-9]+}/work-report-link/send',       [WorkReportLinkAction::class, 'sendClient']);
        $app->delete('/api/clients/{id:[0-9]+}/work-report-link',            [WorkReportLinkAction::class, 'revokeClient']);
        // Výchozí dimenze klienta (Firma → Dimenze, migrace 1861)
        $app->get   ('/api/clients/{id:[0-9]+}/dimensions', [\MyInvoice\Action\Accounting\DimensionDefaultsAction::class, 'getClient']);
        $app->put   ('/api/clients/{id:[0-9]+}/dimensions', [\MyInvoice\Action\Accounting\DimensionDefaultsAction::class, 'saveClient']);

        // Projects
        $app->get   ('/api/clients/{client_id:[0-9]+}/projects', ListProjectsAction::class);
        $app->get   ('/api/projects/stats',          ProjectStatsAction::class);
        // Výsledovka po zakázkách (issue #29). Statická cesta MUSÍ být před /{id}.
        $app->get   ('/api/projects/profitability',  [ProjectProfitAction::class, 'overview']);
        $app->get   ('/api/projects',                ListProjectsAction::class);
        $app->post  ('/api/projects',                CreateProjectAction::class);
        $app->get   ('/api/projects/{id:[0-9]+}',    GetProjectAction::class);
        $app->put   ('/api/projects/{id:[0-9]+}',    UpdateProjectAction::class);
        $app->get   ('/api/projects/{id:[0-9]+}/profit',   [ProjectProfitAction::class, 'detail']);
        $app->post  ('/api/projects/{id:[0-9]+}/archive', ArchiveProjectAction::class);
        $app->delete('/api/projects/{id:[0-9]+}',         DeleteProjectAction::class);
        // Sledovací odkaz na výkaz práce (zakázka — jen otevřené výkazy dané zakázky)
        $app->get   ('/api/projects/{id:[0-9]+}/work-report-link',            [WorkReportLinkAction::class, 'getProject']);
        $app->get   ('/api/projects/{id:[0-9]+}/work-report-link/recipients', [WorkReportLinkAction::class, 'recipientsProject']);
        $app->post  ('/api/projects/{id:[0-9]+}/work-report-link/send',       [WorkReportLinkAction::class, 'sendProject']);
        $app->delete('/api/projects/{id:[0-9]+}/work-report-link',            [WorkReportLinkAction::class, 'revokeProject']);
        // Výchozí dimenze zakázky (Firma → Dimenze, migrace 1861)
        $app->get   ('/api/projects/{id:[0-9]+}/dimensions', [\MyInvoice\Action\Accounting\DimensionDefaultsAction::class, 'getProject']);
        $app->put   ('/api/projects/{id:[0-9]+}/dimensions', [\MyInvoice\Action\Accounting\DimensionDefaultsAction::class, 'saveProject']);

        $quotes = \MyInvoice\Action\SalesQuote\QuoteAction::class;
        $app->get('/api/sales-quotes', [$quotes, 'list']);
        $app->post('/api/sales-quotes', [$quotes, 'create']);
        $app->get('/api/sales-quotes/{id:[0-9]+}', [$quotes, 'get']);
        $app->put('/api/sales-quotes/{id:[0-9]+}', [$quotes, 'update']);
        $app->post('/api/sales-quotes/{id:[0-9]+}/revise', [$quotes, 'revise']);
        $app->post('/api/sales-quotes/{id:[0-9]+}/state', [$quotes, 'state']);
        $app->post('/api/sales-quotes/{id:[0-9]+}/history', [$quotes, 'history']);
        $app->post('/api/sales-quotes/{id:[0-9]+}/send', [$quotes, 'send']);
        $app->post('/api/sales-quotes/{id:[0-9]+}/invoice', [$quotes, 'invoice']);
        $app->post('/api/sales-quotes/{id:[0-9]+}/order', [$quotes, 'order']);
        $app->post('/api/sales-quotes/{id:[0-9]+}/files', [$quotes, 'upload']);
        $app->get('/api/sales-quotes/{id:[0-9]+}/files/{fileId:[0-9]+}', [$quotes, 'file']);
        $app->delete('/api/sales-quotes/{id:[0-9]+}/files/{fileId:[0-9]+}', [$quotes, 'deleteFile']);
        $app->get('/api/sales-quotes/{id:[0-9]+}/pdf', [$quotes, 'pdf']);
        $app->get('/api/sales-quotes/{id:[0-9]+}/history/{eventId:[0-9]+}/files/{fileId:[0-9]+}', [$quotes, 'historyFile']);
        $app->get('/api/sales-quotes/{id:[0-9]+}/history/{eventId:[0-9]+}/pdf', [$quotes, 'pdf']);

        // Invoices (M3 — draft + editor + sumace; vystavení/odeslání/PDF přijde v M4)
        $app->get    ('/api/invoices/tags',         \MyInvoice\Action\Tag\SuggestEntityTagsAction::class);
        // Našeptávač dříve použitých popisů položek v editoru (volba firmy, migrace 2480).
        $app->get    ('/api/invoices/item-descriptions', \MyInvoice\Action\Invoice\InvoiceItemDescriptionSuggestAction::class);
        $app->get    ('/api/invoices',              ListInvoicesAction::class);
        $app->get    ('/api/invoices/export.pdf',   ExportSelectedPdfAction::class);
        // Kniha vystavených faktur (PDF/XLSX) nad filtrem seznamu.
        $app->get    ('/api/invoices/book',         [\MyInvoice\Action\Invoice\InvoiceBookAction::class, 'issued']);
        // Veřejný alias admin exportu (bearer allowlist pokrývá /api/invoices/*):
        // ?format=pdf-zip|isdoc|pohoda|stereo|money_s3|abra_flexi|csv & month=YYYY-MM nebo period=quarterly&year&quarter
        $app->get    ('/api/invoices/export',       ExportAction::class);
        $app->get    ('/api/invoices/preview-varsymbol', PreviewVarsymbolAction::class);
        // Výběr řady z číselníku v editoru a výchozí řada uživatele (bod 4).
        $app->get    ('/api/invoices/number-series',         [\MyInvoice\Action\NumberSeries\NumberSeriesOptionsAction::class, 'invoices']);
        $app->put    ('/api/invoices/number-series/default', [\MyInvoice\Action\NumberSeries\NumberSeriesOptionsAction::class, 'setInvoicesDefault']);
        $app->post   ('/api/invoices',              CreateInvoiceAction::class);
        // Recyklační příspěvek (§ 73 z. 542/2020 Sb.): šablony řádků pro editor a souhrn za období.
        $app->post   ('/api/invoices/recycling-fee-templates', [\MyInvoice\Action\Invoice\RecyclingFeeAction::class, 'templates']);
        $app->get    ('/api/invoices/recycling-fees',          [\MyInvoice\Action\Invoice\RecyclingFeeAction::class, 'summary']);
        // Převzetí faktury/dobropisu už vystaveného jinde (e-shop) bez přepočtu (issue #145).
        $app->get('/api/invoices/opening-items-xlsx/template', [\MyInvoice\Action\Accounting\OpeningXlsxAction::class, 'issuedTemplate']);
        $app->post('/api/invoices/opening-items-xlsx', [\MyInvoice\Action\Accounting\OpeningXlsxAction::class, 'issuedImport']);
        $app->post   ('/api/invoices/import',       \MyInvoice\Action\Invoice\ImportIssuedInvoiceAction::class);
        $app->get    ('/api/invoices/{id:[0-9]+}',  GetInvoiceAction::class);
        $app->get    ('/api/invoices/{id:[0-9]+}/items', GetInvoiceItemsAction::class);
        $app->get    ('/api/invoices/{id:[0-9]+}/activity', InvoiceActivityAction::class);
        $app->get    ('/api/invoices/{id:[0-9]+}/attachment-check',             [\MyInvoice\Action\Document\AttachmentCheckAction::class, 'showInvoice']);
        $app->post   ('/api/invoices/{id:[0-9]+}/attachment-check/acknowledge', [\MyInvoice\Action\Document\AttachmentCheckAction::class, 'acknowledgeInvoice']);
        // Epic SKLAD (§7.3 Detail FV) — výdejky/vratky vzniklé k této faktuře.
        $app->get    ('/api/invoices/{id:[0-9]+}/stock-documents', [\MyInvoice\Action\Stock\StockDocumentAction::class, 'forInvoice']);
        $app->get    ('/api/invoices/{id:[0-9]+}/source-receipts', [\MyInvoice\Action\Stock\StockDocumentAction::class, 'sourceReceipts']);
        $app->put    ('/api/invoices/{id:[0-9]+}',  UpdateInvoiceAction::class);
        $app->delete ('/api/invoices/{id:[0-9]+}',  DeleteInvoiceAction::class);
        $app->post   ('/api/invoices/{id:[0-9]+}/issue',     IssueInvoiceAction::class);
        $app->post   ('/api/invoices/{id:[0-9]+}/mark-paid', MarkPaidAction::class);
        $app->post   ('/api/invoices/{id:[0-9]+}/unmark-paid', UnmarkPaidAction::class);
        // Zápočet dobropisu proti opravované faktuře (issue #140).
        $app->get    ('/api/invoices/{id:[0-9]+}/credit-note-offset', [\MyInvoice\Action\Invoice\CreditNoteOffsetAction::class, 'getInvoice']);
        $app->post   ('/api/invoices/{id:[0-9]+}/credit-note-offset', [\MyInvoice\Action\Invoice\CreditNoteOffsetAction::class, 'applyInvoice']);
        $app->delete ('/api/invoices/{id:[0-9]+}/credit-note-offset', [\MyInvoice\Action\Invoice\CreditNoteOffsetAction::class, 'revertInvoice']);
        // Zakázka (issue #29) — smí i u zaúčtovaného dokladu, je to analytická dimenze.
        $app->post   ('/api/invoices/{id:[0-9]+}/project',   SetInvoiceProjectAction::class);
        // Interní štítky — i u vystaveného a zaúčtovaného dokladu, nejsou účetním údajem.
        $app->post   ('/api/invoices/{id:[0-9]+}/tags',      \MyInvoice\Action\Invoice\SetInvoiceTagsAction::class);
        // Popis faktury (#522) a interní poznámka (#389) — i u vystaveného a zaúčtovaného dokladu, nikam se netisknou.
        $app->post   ('/api/invoices/{id:[0-9]+}/texts',     \MyInvoice\Action\Invoice\SetInvoiceTextsAction::class);
        // Období časového rozlišení výnosu (384) — smí i u zaúčtovaného dokladu, čte ho až uzávěrka.
        $app->put    ('/api/invoices/{id:[0-9]+}/accrual',   \MyInvoice\Action\Invoice\SetInvoiceAccrualAction::class);
        // Splatnost pozastávky (migrace 2409) — platební podmínka, smí i u vystaveného a zaúčtovaného dokladu.
        $app->put    ('/api/invoices/{id:[0-9]+}/retention', \MyInvoice\Action\Invoice\SetInvoiceRetentionAction::class);
        $app->post   ('/api/invoices/{id:[0-9]+}/rebuild-snapshots', \MyInvoice\Action\Invoice\RebuildInvoiceSnapshotsAction::class);
        $app->get    ('/api/invoices/{id:[0-9]+}/client-from-card', [\MyInvoice\Action\Document\PartnerFromCardAction::class, 'salePreview']);
        $app->post   ('/api/invoices/{id:[0-9]+}/client-from-card', [\MyInvoice\Action\Document\PartnerFromCardAction::class, 'saleApply']);
        // Evidence plateb / částečné úhrady (#89) + daňový doklad k přijaté platbě (zálohy)
        $app->get    ('/api/invoices/{id:[0-9]+}/payments', ListPaymentsAction::class);
        $app->post   ('/api/invoices/{id:[0-9]+}/payments', CreatePaymentAction::class);
        $app->delete ('/api/invoices/{id:[0-9]+}/payments/{paymentId:[0-9]+}', DeletePaymentAction::class);
        $app->post   ('/api/invoices/{id:[0-9]+}/payments/{paymentId:[0-9]+}/tax-document', CreatePaymentTaxDocumentAction::class);
        $app->post   ('/api/invoices/{id:[0-9]+}/convert-to-tax-document', \MyInvoice\Action\Invoice\ConvertFinalDraftToTaxDocumentAction::class);
        $app->post   ('/api/invoices/{id:[0-9]+}/cancel',    CancelInvoiceAction::class);
        $app->post   ('/api/invoices/{id:[0-9]+}/uncancel',  \MyInvoice\Action\Invoice\UncancelInvoiceAction::class);
        // Ruční book/unbook (Epic F6, §4.6) — zámek pro roli client u tax_evidence firem.
        // Kryje route permission rules; v client permission rules není → klient 403.
        $app->post   ('/api/invoices/{id:[0-9]+}/book',      [BookInvoiceAction::class, 'book']);
        $app->delete ('/api/invoices/{id:[0-9]+}/book',      [BookInvoiceAction::class, 'unbook']);
        $app->get    ('/api/invoices/{id:[0-9]+}/isdoc',     InvoiceIsdocAction::class);
        $app->get    ('/api/invoices/{id:[0-9]+}/pdf',       PdfAction::class);
        $app->get    ('/api/invoices/{id:[0-9]+}/pdfs',      ListPdfsAction::class);
        $app->get    ('/api/invoices/{id:[0-9]+}/pdfs/{archiveId:[0-9]+}', DownloadArchivedPdfAction::class);
        $app->get    ('/api/invoices/{id:[0-9]+}/imported-pdf', DownloadImportedPdfAction::class);
        // Ruční nahrání / odebrání originálu PDF a náhled hromadného párování podle názvu souboru.
        $app->post   ('/api/invoices/{id:[0-9]+}/imported-pdf', [\MyInvoice\Action\Invoice\InvoiceOriginalPdfAction::class, 'upload']);
        $app->delete ('/api/invoices/{id:[0-9]+}/imported-pdf', [\MyInvoice\Action\Invoice\InvoiceOriginalPdfAction::class, 'remove']);
        $app->post   ('/api/invoices/imported-pdf/match',       [\MyInvoice\Action\Invoice\InvoiceOriginalPdfAction::class, 'match']);
        $app->get    ('/api/invoices/{id:[0-9]+}/attachments', ListAttachmentsAction::class);
        $app->post   ('/api/invoices/{id:[0-9]+}/attachments', UploadAttachmentAction::class);
        $app->get    ('/api/invoices/{id:[0-9]+}/attachments/{attId:[0-9]+}', DownloadAttachmentAction::class);
        $app->delete ('/api/invoices/{id:[0-9]+}/attachments/{attId:[0-9]+}', DeleteAttachmentAction::class);
        $app->get    ('/api/invoices/{id:[0-9]+}/recipients', GetRecipientsAction::class);  // #86 vyřešení příjemců pro modal
        $app->post   ('/api/invoices/{id:[0-9]+}/send',      SendEmailAction::class);
        $app->post   ('/api/invoices/{id:[0-9]+}/send-test', SendTestEmailAction::class);
        $app->post   ('/api/invoices/{id:[0-9]+}/reminder',  SendReminderAction::class);
        $app->post   ('/api/invoices/{id:[0-9]+}/reminder-test', SendTestReminderAction::class);
        // Penalizace — úrok z prodlení (NV 351/2013): náhled výpočtu + založení penalizační faktury.
        $app->get    ('/api/invoices/{id:[0-9]+}/penalty/preview', [\MyInvoice\Action\Invoice\PenaltyInvoiceAction::class, 'preview']);
        $app->post   ('/api/invoices/{id:[0-9]+}/penalty',    [\MyInvoice\Action\Invoice\PenaltyInvoiceAction::class, 'create']);
        $app->post   ('/api/invoices/{id:[0-9]+}/issue-final', IssueFinalFromProformaAction::class);
        // Zpětné propojení daňového dokladu se zálohovou fakturou (proforma)
        $app->get    ('/api/invoices/{id:[0-9]+}/advance-candidates', InvoiceAdvanceCandidatesAction::class);
        $app->get    ('/api/invoices/{id:[0-9]+}/final-candidates',   FinalCandidatesAction::class);
        $app->post   ('/api/invoices/{id:[0-9]+}/link-advance',       LinkInvoiceAdvanceAction::class);
        $app->delete ('/api/invoices/{id:[0-9]+}/link-advance',       UnlinkInvoiceAdvanceAction::class);
        $app->get    ('/api/invoices/{id:[0-9]+}/tax-document-advance-candidates', [TaxDocumentAdvanceLinkAction::class, 'candidates']);
        $app->post   ('/api/invoices/{id:[0-9]+}/tax-document-advance', [TaxDocumentAdvanceLinkAction::class, 'link']);
        $app->delete ('/api/invoices/{id:[0-9]+}/tax-document-advance', [TaxDocumentAdvanceLinkAction::class, 'unlink']);
        // Faktura krytá ostatní pohledávkou (prodej zaúčtovaný už smlouvou)
        $app->get    ('/api/invoices/{id:[0-9]+}/other-item-candidates', [\MyInvoice\Action\Invoice\InvoiceOtherItemLinkAction::class, 'candidates']);
        $app->post   ('/api/invoices/{id:[0-9]+}/other-item-link',       [\MyInvoice\Action\Invoice\InvoiceOtherItemLinkAction::class, 'link']);
        $app->delete ('/api/invoices/{id:[0-9]+}/other-item-link',       [\MyInvoice\Action\Invoice\InvoiceOtherItemLinkAction::class, 'unlink']);
        // Postupné čerpání zálohy konceptem faktury (milníky smlouvy o dílo)
        $app->get    ('/api/invoices/{id:[0-9]+}/advance-drawdown', [\MyInvoice\Action\Invoice\AdvanceDrawdownAction::class, 'candidates']);
        $app->post   ('/api/invoices/{id:[0-9]+}/advance-drawdown', [\MyInvoice\Action\Invoice\AdvanceDrawdownAction::class, 'apply']);
        $app->delete ('/api/invoices/{id:[0-9]+}/advance-drawdown', [\MyInvoice\Action\Invoice\AdvanceDrawdownAction::class, 'remove']);
        // Odečtení celých záloh (i víc najednou, vyúčtování s přeplatkem) a návrh podle variabilního symbolu
        $app->post   ('/api/invoices/{id:[0-9]+}/advance-drawdown/full', [\MyInvoice\Action\Invoice\AdvanceDrawdownAction::class, 'applyFull']);
        $app->get    ('/api/invoices/{id:[0-9]+}/advance-drawdown/suggestions', [\MyInvoice\Action\Invoice\AdvanceDrawdownAction::class, 'suggestions']);
        $app->post   ('/api/invoices/advance-drawdown/by-vs/preview', [\MyInvoice\Action\Invoice\AdvanceDrawdownAction::class, 'bulkPreview']);
        $app->post   ('/api/invoices/advance-drawdown/by-vs/apply', [\MyInvoice\Action\Invoice\AdvanceDrawdownAction::class, 'bulkApply']);
        // Doklad převzatý z počátečních stavů (vazba na otevírací zápis)
        $app->get    ('/api/invoices/{id:[0-9]+}/opening-balance', [\MyInvoice\Action\Accounting\OpeningBalanceDocumentAction::class, 'invoiceState']);
        $app->put    ('/api/invoices/{id:[0-9]+}/opening-balance', [\MyInvoice\Action\Accounting\OpeningBalanceDocumentAction::class, 'markInvoice']);
        $app->delete ('/api/invoices/{id:[0-9]+}/opening-balance', [\MyInvoice\Action\Accounting\OpeningBalanceDocumentAction::class, 'unmarkInvoice']);
        $app->post   ('/api/invoices/bulk-reissue',          BulkReissueAction::class);
        $app->post   ('/api/invoices/bulk-reminder',         BulkSendRemindersAction::class);
        // Hromadné nastavení OSS nad výběrem dokladů (OSS-7). Náhled je povinný, proto
        // jsou to dvě routy — provedení bez předchozího potvrzení vrátí 428.
        $app->post   ('/api/invoices/bulk-oss/preview',      [\MyInvoice\Action\Invoice\BulkOssUpdateAction::class, 'preview']);
        $app->post   ('/api/invoices/bulk-oss',              [\MyInvoice\Action\Invoice\BulkOssUpdateAction::class, 'apply']);
        $app->post   ('/api/invoices/{id:[0-9]+}/clone',     CloneInvoiceAction::class);
        $app->get    ('/api/invoices/{id:[0-9]+}/refund-order/prefill', [\MyInvoice\Action\Invoice\RefundPaymentOrderAction::class, 'prefill']);
        $app->post   ('/api/invoices/{id:[0-9]+}/refund-order',         [\MyInvoice\Action\Invoice\RefundPaymentOrderAction::class, 'create']);
        $app->get    ('/api/documents/{entity_type:invoice|work_report}/{id:[0-9]+}/signature-selection', [SignatureDocumentSelectionAction::class, 'get']);
        $app->put    ('/api/documents/{entity_type:invoice|work_report}/{id:[0-9]+}/signature-selection', [SignatureDocumentSelectionAction::class, 'put']);
        $app->delete ('/api/documents/{entity_type:invoice|work_report}/{id:[0-9]+}/signature-selection', [SignatureDocumentSelectionAction::class, 'delete']);

        // Přijaté faktury (purchase invoices) — fáze 1 integrace forku.
        // Všechny chráněné AuthMiddleware + SupplierScopeMiddleware (skrz globální group).
        // scan-inbox je admin/accountant only (check v Action).
        $app->get    ('/api/purchase-invoice-submissions', [\MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceSubmissionAction::class, 'list']);
        $app->post   ('/api/purchase-invoice-submissions', [\MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceSubmissionAction::class, 'upload']);
        $app->get    ('/api/purchase-invoice-submissions/email-status', \MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceEmailStatusAction::class);
        $app->post   ('/api/purchase-invoice-submissions/email-oversized/{id:[0-9]+}/dismiss', \MyInvoice\Action\Bank\DismissOversizedEmailMessageAction::class);
        $app->get    ('/api/purchase-invoice-submissions/cloud-settings', [\MyInvoice\Action\PurchaseInvoice\PurchaseCloudSettingsAction::class, 'get']);
        $app->put    ('/api/purchase-invoice-submissions/cloud-settings', [\MyInvoice\Action\PurchaseInvoice\PurchaseCloudSettingsAction::class, 'save']);
        $app->delete ('/api/purchase-invoice-submissions/cloud-settings', [\MyInvoice\Action\PurchaseInvoice\PurchaseCloudSettingsAction::class, 'delete']);
        $app->post   ('/api/purchase-invoice-submissions/cloud-settings/verify', [\MyInvoice\Action\PurchaseInvoice\PurchaseCloudSettingsAction::class, 'verify']);
        $app->post   ('/api/purchase-invoice-submissions/cloud-settings/enabled', [\MyInvoice\Action\PurchaseInvoice\PurchaseCloudSettingsAction::class, 'setEnabled']);
        $app->post   ('/api/purchase-invoice-submissions/cloud-settings/distribution', [\MyInvoice\Action\PurchaseInvoice\PurchaseCloudSettingsAction::class, 'setDistribution']);
        $app->post   ('/api/purchase-invoice-submissions/cloud-settings/onedrive/start', [\MyInvoice\Action\PurchaseInvoice\PurchaseCloudSettingsAction::class, 'startPersonal']);
        $app->post   ('/api/purchase-invoice-submissions/cloud-settings/onedrive/poll', [\MyInvoice\Action\PurchaseInvoice\PurchaseCloudSettingsAction::class, 'pollPersonal']);
        $app->get    ('/api/purchase-invoice-submissions/cloud-settings/microsoft', [\MyInvoice\Action\PurchaseInvoice\PurchaseCloudSettingsAction::class, 'microsoftOptions']);
        $app->post   ('/api/purchase-invoice-submissions/cloud-settings/microsoft', [\MyInvoice\Action\PurchaseInvoice\PurchaseCloudSettingsAction::class, 'microsoft']);
        $app->get    ('/api/purchase-invoice-submissions/intake/settings', [\MyInvoice\Action\PurchaseInvoice\PurchaseManagedIntakeAction::class, 'getSettings']);
        $app->put    ('/api/purchase-invoice-submissions/intake/settings', [\MyInvoice\Action\PurchaseInvoice\PurchaseManagedIntakeAction::class, 'saveSettings']);
        $app->get    ('/api/purchase-invoice-submissions/intake/purchase-invoice/{id:[0-9]+}', [\MyInvoice\Action\PurchaseInvoice\PurchaseManagedIntakeAction::class, 'invoice']);
        $app->get    ('/api/purchase-invoice-submissions/{id:[0-9]+}/intake', [\MyInvoice\Action\PurchaseInvoice\PurchaseManagedIntakeAction::class, 'evidence']);
        $app->put    ('/api/purchase-invoice-submissions/{id:[0-9]+}/intake/attachments/{attachmentId:[0-9]+}', [\MyInvoice\Action\PurchaseInvoice\PurchaseManagedIntakeAction::class, 'attachment']);
        $app->post   ('/api/purchase-invoice-submissions/dimensions', [\MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceSubmissionAction::class, 'bulkDimensions']);
        $app->get    ('/api/purchase-invoice-submissions/{id:[0-9]+}', [\MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceSubmissionAction::class, 'get']);
        $app->get    ('/api/purchase-invoice-submissions/{id:[0-9]+}/preview', [\MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceSubmissionFileAction::class, 'staffPreview']);
        $app->get    ('/api/purchase-invoice-submissions/{id:[0-9]+}/download', [\MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceSubmissionFileAction::class, 'staffDownload']);
        $app->post   ('/api/purchase-invoice-submissions/{id:[0-9]+}/extract', [\MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceSubmissionAction::class, 'extract']);
        $app->post   ('/api/purchase-invoice-submissions/{id:[0-9]+}/needs-information', [\MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceSubmissionAction::class, 'needsInformation']);
        $app->post   ('/api/purchase-invoice-submissions/{id:[0-9]+}/reject', [\MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceSubmissionAction::class, 'reject']);
        $app->get    ('/api/purchase-invoice-submissions/{id:[0-9]+}/move-targets', [\MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceSubmissionAction::class, 'moveTargets']);
        $app->post   ('/api/purchase-invoice-submissions/{id:[0-9]+}/move', [\MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceSubmissionAction::class, 'move']);
        $app->delete ('/api/purchase-invoice-submissions/{id:[0-9]+}', [\MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceSubmissionAction::class, 'delete']);

        $app->get('/api/purchase-invoices/opening-items-xlsx/template', [\MyInvoice\Action\Accounting\OpeningXlsxAction::class, 'purchaseTemplate']);
        $app->post('/api/purchase-invoices/opening-items-xlsx', [\MyInvoice\Action\Accounting\OpeningXlsxAction::class, 'purchaseImport']);
        $app->post   ('/api/purchase-invoices/scan-inbox',                ScanInboxAction::class);
        $app->post   ('/api/purchase-invoices/import-structured',         ImportStructuredPurchaseInvoiceAction::class);
        $app->get('/api/purchase-invoices/cash-intake/settings', [\MyInvoice\Action\PurchaseInvoice\CashIntakeAction::class, 'settings']);
        $app->put('/api/purchase-invoices/cash-intake/settings', [\MyInvoice\Action\PurchaseInvoice\CashIntakeAction::class, 'settings']);
        $app->post('/api/purchase-invoices/cash-intake/preview', [\MyInvoice\Action\PurchaseInvoice\CashIntakeAction::class, 'preview']);
        $app->post('/api/purchase-invoices/cash-intake/process', [\MyInvoice\Action\PurchaseInvoice\CashIntakeAction::class, 'process']);
        $app->post   ('/api/purchase-invoices/import-ai',                 AiExtractPdfAction::class);
        $app->get    ('/api/purchase-invoices/export',                     ExportPurchaseInvoicesAction::class);
        $app->get    ('/api/purchase-invoices/book',                       [\MyInvoice\Action\Invoice\InvoiceBookAction::class, 'received']);
        $app->get    ('/api/purchase-invoices/import-batches',             PurchaseInvoiceImportBatchesAction::class);
        // Řádky odpočtu poskytnuté zálohy z jejích DDKP pro editor konečné faktury.
        $app->get    ('/api/purchase-invoices/advance-deduction-lines',    \MyInvoice\Action\PurchaseInvoice\AdvanceDeductionLinesAction::class);
        $app->get    ('/api/purchase-invoices/advance-candidates',         \MyInvoice\Action\PurchaseInvoice\NewInvoiceAdvanceCandidatesAction::class);
        // Přečíslování měsíce podle data pro číslování (náhled + provedení).
        $app->get    ('/api/purchase-invoices/renumber',                   [\MyInvoice\Action\PurchaseInvoice\RenumberPurchaseInvoicesAction::class, 'preview']);
        $app->post   ('/api/purchase-invoices/renumber',                   [\MyInvoice\Action\PurchaseInvoice\RenumberPurchaseInvoicesAction::class, 'renumber']);
        $app->get    ('/api/purchase-invoices',                           ListPurchaseInvoicesAction::class);
        $app->get    ('/api/purchase-invoices/number-series',             [\MyInvoice\Action\NumberSeries\NumberSeriesOptionsAction::class, 'purchase']);
        $app->put    ('/api/purchase-invoices/number-series/default',     [\MyInvoice\Action\NumberSeries\NumberSeriesOptionsAction::class, 'setPurchaseDefault']);
        $app->post   ('/api/purchase-invoices',                           CreatePurchaseInvoiceAction::class);
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}',                GetPurchaseInvoiceAction::class);
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/items',          GetPurchaseInvoiceItemsAction::class);
        $app->post   ('/api/purchase-invoices/payment-registry/preview',  \MyInvoice\Action\PurchaseInvoice\PreviewPaymentRegistryCheckAction::class);
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/preview',        \MyInvoice\Action\PurchaseInvoice\GetPurchaseInvoicePreviewAction::class);
        $app->put    ('/api/purchase-invoices/{id:[0-9]+}',                UpdatePurchaseInvoiceAction::class);
        $app->delete ('/api/purchase-invoices/{id:[0-9]+}',                DeletePurchaseInvoiceAction::class);
        $app->put    ('/api/purchase-invoices/{id:[0-9]+}/items',          SetPurchaseInvoiceItemsAction::class);
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/clone',         \MyInvoice\Action\PurchaseInvoice\ClonePurchaseInvoiceAction::class);
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/exchange-rate', SetPurchaseInvoiceExchangeRateAction::class);
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/transition',     TransitionPurchaseInvoiceStatusAction::class);
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/opening-balance', [\MyInvoice\Action\Accounting\OpeningBalanceDocumentAction::class, 'purchaseState']);
        $app->put    ('/api/purchase-invoices/{id:[0-9]+}/opening-balance', [\MyInvoice\Action\Accounting\OpeningBalanceDocumentAction::class, 'markPurchase']);
        $app->delete ('/api/purchase-invoices/{id:[0-9]+}/opening-balance', [\MyInvoice\Action\Accounting\OpeningBalanceDocumentAction::class, 'unmarkPurchase']);
        // Platební kalendář (issue #140): další platby se stejným číslem dokladu podle vzoru.
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/payment-calendar', \MyInvoice\Action\PurchaseInvoice\PurchasePaymentCalendarAction::class);
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/credit-note-offset', [\MyInvoice\Action\Invoice\CreditNoteOffsetAction::class, 'getPurchase']);
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/credit-note-offset', [\MyInvoice\Action\Invoice\CreditNoteOffsetAction::class, 'applyPurchase']);
        $app->delete ('/api/purchase-invoices/{id:[0-9]+}/credit-note-offset', [\MyInvoice\Action\Invoice\CreditNoteOffsetAction::class, 'revertPurchase']);
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/document-kind',   SetPurchaseInvoiceDocumentKindAction::class);
        // Zakázka (issue #29) — smí i u zaúčtovaného dokladu, je to analytická dimenze.
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/project',         SetPurchaseInvoiceProjectAction::class);
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/vendor-from-card', [\MyInvoice\Action\Document\PartnerFromCardAction::class, 'purchasePreview']);
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/vendor-from-card', [\MyInvoice\Action\Document\PartnerFromCardAction::class, 'purchaseApply']);
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/dismiss-extraction-warning', DismissExtractionWarningAction::class);
        $app->put    ('/api/purchase-invoices/{id:[0-9]+}/expense-kinds',   SetPurchaseInvoiceExpenseKindsAction::class);
        // Oprava DPH zařazení (nárok, klasifikace, rozpis) i u zaúčtovaného dokladu, bez storna.
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/vat-treatment',   \MyInvoice\Action\PurchaseInvoice\ChangePurchaseInvoiceVatTreatmentAction::class);
        // Kontrola dokladu proti vytěžení přílohy (odznak v detailu) a potvrzení „v pořádku"
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/attachment-check',             [\MyInvoice\Action\Document\AttachmentCheckAction::class, 'showPurchaseInvoice']);
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/attachment-check/acknowledge', [\MyInvoice\Action\Document\AttachmentCheckAction::class, 'acknowledgePurchaseInvoice']);
        // Propojení se zálohovou fakturou (advance) — proti dvojímu započtení nákladu
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/advance-candidates', AdvanceCandidatesAction::class);
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/settlement-candidates', SettlementCandidatesAction::class);
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/link-advance',     LinkAdvancePurchaseInvoiceAction::class);
        $app->delete ('/api/purchase-invoices/{id:[0-9]+}/link-advance',     UnlinkAdvancePurchaseInvoiceAction::class);
        $app->delete ('/api/purchase-invoices/{id:[0-9]+}/advance-suggestion', DismissAdvanceSuggestionAction::class);
        // Vazba samostatného DDKP na uhrazenou zálohu z detailu DDKP (bez úpravy dokladu)
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/tax-document-advance-candidates', [\MyInvoice\Action\PurchaseInvoice\TaxDocumentAdvanceAction::class, 'candidates']);
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/tax-document-advance', [\MyInvoice\Action\PurchaseInvoice\TaxDocumentAdvanceAction::class, 'link']);
        $app->delete ('/api/purchase-invoices/{id:[0-9]+}/tax-document-advance', [\MyInvoice\Action\PurchaseInvoice\TaxDocumentAdvanceAction::class, 'unlink']);
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/pdf',            UploadPurchaseInvoicePdfAction::class);
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/pdf',            DownloadPurchaseInvoicePdfAction::class);
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/source',         DownloadPurchaseInvoiceSourceAction::class);
        $app->delete ('/api/purchase-invoices/{id:[0-9]+}/pdf',            DeletePurchaseInvoicePdfAction::class);
        // Our generated PDF + Pohoda/ISDOC export pro přijatou
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/our-pdf',        OurPdfPurchaseInvoiceAction::class);
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/isdoc',          [ExportPurchaseInvoiceAction::class, 'isdoc']);
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/pohoda',         [ExportPurchaseInvoiceAction::class, 'pohoda']);
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/activity',       PurchaseInvoiceActivityAction::class);
        // PF ↔ DMS provázání (Epic F7 §6) — link/list/unlink DMS dokumentů přes
        // document_links(entity_type='purchase_invoice'); fixní pdf_/source_ sloupce PF netknuté.
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/documents',      [\MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceDocumentsAction::class, 'list']);
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/documents',      [\MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceDocumentsAction::class, 'link']);
        $app->delete ('/api/purchase-invoices/{id:[0-9]+}/documents',      [\MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceDocumentsAction::class, 'unlink']);
        // Epic SKLAD (§5.6) — příjem na sklad z PF. Vlastní PermissionMiddleware pravidla
        // (stejná skupina jako ostatní /api/purchase-invoices cesty); Action navíc
        // hlídá supplier.stock_enabled (GuardsStockEnabled).
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/stock-receipt',  [\MyInvoice\Action\Stock\StockReceiptAction::class, 'propose']);
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/stock-receipt',  [\MyInvoice\Action\Stock\StockReceiptAction::class, 'create']);
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/stock-receipts', [\MyInvoice\Action\Stock\StockReceiptAction::class, 'list']);
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/procurement-review', [\MyInvoice\Action\Stock\PurchaseProcurementReviewAction::class, 'get']);
        $app->put    ('/api/purchase-invoices/{id:[0-9]+}/procurement-review', [\MyInvoice\Action\Stock\PurchaseProcurementReviewAction::class, 'put']);
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/procurement-review/tasks', [\MyInvoice\Action\Stock\PurchaseProcurementReviewAction::class, 'assign']);
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/stock-price-credits', [\MyInvoice\Action\Stock\StockReturnMatchingAction::class, 'priceDetail']);
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/stock-price-credits/{operation:preview|confirm|reverse}', [\MyInvoice\Action\Stock\StockReturnMatchingAction::class, 'priceSettle']);
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/stock-return-matches', [\MyInvoice\Action\Stock\StockReturnMatchingAction::class, 'detail']);
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/stock-return-matches/preview', [\MyInvoice\Action\Stock\StockReturnMatchingAction::class, 'preview']);
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/stock-return-matches', [\MyInvoice\Action\Stock\StockReturnMatchingAction::class, 'create']);
        $app->delete ('/api/purchase-invoices/{id:[0-9]+}/stock-return-matches/{matchId:[0-9]+}', [\MyInvoice\Action\Stock\StockReturnMatchingAction::class, 'delete']);
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/stock-matches', [\MyInvoice\Action\Stock\StockPurchaseMatchingAction::class, 'detail']);
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/stock-matches', [\MyInvoice\Action\Stock\StockPurchaseMatchingAction::class, 'create']);
        $app->delete ('/api/purchase-invoices/{id:[0-9]+}/stock-matches/{matchId:[0-9]+}', [\MyInvoice\Action\Stock\StockPurchaseMatchingAction::class, 'delete']);
        // „Zaplatit pomocí QR" — QR z uloženého účtu (GET, read), jednorázové lazy
        // doplnění účtu z ISDOC/AI (POST, write), ruční editace účtu (PUT, write).
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/payment-qr',     PaymentQrAction::class);
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/payment-qr/extract-account', [PaymentQrAction::class, 'extractAccount']);
        $app->put    ('/api/purchase-invoices/{id:[0-9]+}/payment-account', [PaymentQrAction::class, 'updateAccount']);
        // Platební příkazy (payment orders) — hromadný příkaz k úhradě z nezaplacených
        // přijatých faktur do CSV/PDF/ABO(KPC). Literální „payment-orders" je nečíselné,
        // takže nekoliduje s GET /{id:[0-9]+}. POST je write (PermissionMiddleware dle metody).
        $app->get    ('/api/purchase-invoices/payment-orders/candidates',          [PaymentOrderAction::class, 'candidates']);
        $app->get    ('/api/purchase-invoices/payment-orders/verify-account',       [PaymentOrderAction::class, 'verifyAccount']);
        $app->get    ('/api/purchase-invoices/payment-orders',                      [PaymentOrderAction::class, 'history']);
        $app->post   ('/api/purchase-invoices/payment-orders',                      [PaymentOrderAction::class, 'create']);
        $app->post   ('/api/purchase-invoices/payment-orders/mark',                 [PaymentOrderAction::class, 'markOrdered']);
        $app->post   ('/api/purchase-invoices/payment-orders/{id:[0-9]+}/approve-batch', [PaymentOrderAction::class, 'approveBatch']);
        $app->get    ('/api/purchase-invoices/payment-orders/{id:[0-9]+}/download', [PaymentOrderAction::class, 'download']);
        $app->get    ('/api/purchase-invoices/payment-orders/{orderId:[0-9]+}/submission', [BankPaymentOrderSubmissionAction::class, 'get']);
        $app->post   ('/api/purchase-invoices/payment-orders/{orderId:[0-9]+}/submit', [BankPaymentOrderSubmissionAction::class, 'post']);
        $app->post   ('/api/purchase-invoices/payment-orders/{orderId:[0-9]+}/submission/sign', [BankPaymentOrderSubmissionAction::class, 'sign']);
        $app->post   ('/api/purchase-invoices/payment-orders/{orderId:[0-9]+}/submission/refresh', [BankPaymentOrderSubmissionAction::class, 'refresh']);
        $app->get    ('/api/purchase-invoices/payment-orders/{orderId:[0-9]+}/submission/items', [BankPaymentOrderSubmissionAction::class, 'items']);
        $app->get    ('/api/purchase-invoices/payment-orders/{id:[0-9]+}',          [PaymentOrderAction::class, 'show']);
        $app->delete ('/api/purchase-invoices/payment-orders/{id:[0-9]+}',          [PaymentOrderAction::class, 'delete']);
        $app->post   ('/api/purchase-invoices/payment-orders/{id:[0-9]+}/archive',  [PaymentOrderAction::class, 'archive']);

        $app->map(['GET', 'POST'], '/api/admin/webhooks', \MyInvoice\Action\Admin\WebhookAction::class);
        $app->map(['PATCH', 'DELETE'], '/api/admin/webhooks/{id:[0-9]+}', \MyInvoice\Action\Admin\WebhookAction::class);
        $app->post('/api/admin/webhooks/{id:[0-9]+}/{operation:rotate|test}', \MyInvoice\Action\Admin\WebhookAction::class);
        $app->get('/api/admin/webhooks/{id:[0-9]+}/deliveries', \MyInvoice\Action\Admin\WebhookAction::class);
        $app->post('/api/admin/webhooks/{id:[0-9]+}/deliveries/{deliveryId:[0-9]+}/retry', \MyInvoice\Action\Admin\WebhookAction::class);

        // Pravidelné fakturace (recurring templates)
        $app->get    ('/api/recurring',                       [RecurringTemplateAction::class, 'list']);
        $app->get    ('/api/recurring/tags',                  \MyInvoice\Action\Tag\SuggestEntityTagsAction::class);
        $app->post   ('/api/recurring',                       [RecurringTemplateAction::class, 'create']);
        $app->get    ('/api/recurring/{id:[0-9]+}',           [RecurringTemplateAction::class, 'get']);
        $app->get    ('/api/recurring/{id:[0-9]+}/invoices',  [RecurringTemplateAction::class, 'invoices']);
        $app->put    ('/api/recurring/{id:[0-9]+}',           [RecurringTemplateAction::class, 'update']);
        $app->delete ('/api/recurring/{id:[0-9]+}',           [RecurringTemplateAction::class, 'delete']);
        $app->post   ('/api/recurring/{id:[0-9]+}/pause',     [RecurringTemplateAction::class, 'pause']);
        $app->post   ('/api/recurring/{id:[0-9]+}/resume',    [RecurringTemplateAction::class, 'resume']);
        $app->post   ('/api/recurring/{id:[0-9]+}/run-now',   [RecurringTemplateAction::class, 'runNow']);
        $app->post   ('/api/recurring/{id:[0-9]+}/reschedule', [RecurringTemplateAction::class, 'reschedule']);

        // Work reports — výkaz víceprací (M5)
        $app->get('/api/work-report-billing-templates', \MyInvoice\Action\WorkReport\BillingTemplateAction::class);
        $app->post('/api/work-report-billing-templates', \MyInvoice\Action\WorkReport\BillingTemplateAction::class);
        $app->map(['PUT', 'DELETE'], '/api/work-report-billing-templates/{id:[0-9]+}', \MyInvoice\Action\WorkReport\BillingTemplateAction::class);
        $app->post('/api/work-report-billing-preview', [\MyInvoice\Action\WorkReport\BillingAction::class, 'previewUnsaved']);
        $app->get('/api/invoices/{id:[0-9]+}/work-report/billing-preview', [\MyInvoice\Action\WorkReport\BillingAction::class, 'preview']);
        $app->post('/api/invoices/{id:[0-9]+}/work-report/billing-transfer', [\MyInvoice\Action\WorkReport\BillingAction::class, 'transfer']);
        $app->get    ('/api/invoices/{id:[0-9]+}/work-report', GetWorkReportAction::class);
        $app->put    ('/api/invoices/{id:[0-9]+}/work-report', SaveWorkReportAction::class);
        $app->put    ('/api/invoices/{id:[0-9]+}/work-report/materials', SaveWorkReportMaterialsAction::class);
        $app->delete ('/api/invoices/{id:[0-9]+}/work-report', DeleteWorkReportAction::class);

        // Schvalování výkazu zákazníkem (M8)
        $app->post   ('/api/invoices/{id:[0-9]+}/request-approval',      RequestApprovalAction::class);
        $app->post   ('/api/invoices/{id:[0-9]+}/request-approval-test', RequestApprovalTestAction::class);
        $app->put    ('/api/invoices/{id:[0-9]+}/approval-status',       UpdateApprovalStatusAction::class);

        // Web faktura — správa trvalého veřejného odkazu (authenticated)
        $app->post   ('/api/invoices/{id:[0-9]+}/public-link',            [PublicLinkAction::class, 'ensure']);
        $app->post   ('/api/invoices/{id:[0-9]+}/public-link/regenerate', [PublicLinkAction::class, 'regenerate']);
        $app->post   ('/api/invoices/{id:[0-9]+}/public-link/publish',    [PublicLinkAction::class, 'publish']);

        // Veřejná účtenka zákazníka /r/{token} — vytvoření a odvolání odkazu (authenticated)
        $app->post   ('/api/invoices/{id:[0-9]+}/receipt-link',           [\MyInvoice\Action\Invoice\ReceiptLinkAction::class, 'create']);
        $app->delete ('/api/invoices/{id:[0-9]+}/receipt-link',           [\MyInvoice\Action\Invoice\ReceiptLinkAction::class, 'revoke']);

        // Rychlá účtenka z mobilní aplikace: doklad + úhrada + pokladna + EET v jedné transakci
        $app->post   ('/api/mobile/receipts',                             \MyInvoice\Action\Mobile\QuickReceiptAction::class);
        $app->post   ('/api/mobile/receipts/{id:[0-9]+}/cancel',            \MyInvoice\Action\Mobile\CancelQuickReceiptAction::class);
        $app->get('/api/stock/pos-pricing/levels', [\MyInvoice\Action\Mobile\PosPriceQuotesAction::class, 'levels']);
        $app->post('/api/stock/pos-pricing/quotes', [\MyInvoice\Action\Mobile\PosPriceQuotesAction::class, 'quote']);
        $app->post('/api/stock/pos-pricing/quotes/{quote:[a-f0-9]{32}}/authorize', [\MyInvoice\Action\Mobile\PosPriceQuotesAction::class, 'authorize']);
        $app->post('/api/pos/pricing/quotes/{quote:[a-f0-9]{32}}/complete', [\MyInvoice\Action\Mobile\PosPriceQuotesAction::class, 'complete']);
        $app->get('/api/stock/pos-weighted-barcodes', [\MyInvoice\Action\Mobile\PosWeightedBarcodesAction::class, 'list']);
        $app->post('/api/stock/pos-weighted-barcodes', [\MyInvoice\Action\Mobile\PosWeightedBarcodesAction::class, 'add']);
        $app->delete('/api/stock/pos-weighted-barcodes/{prefix:28|29}/{plu:[0-9]{4}}', [\MyInvoice\Action\Mobile\PosWeightedBarcodesAction::class, 'remove']);
        $posReceipts = \MyInvoice\Action\Mobile\PosReceiptReturnAction::class;
        $app->get('/api/pos/sales-report', \MyInvoice\Action\Mobile\PosSalesReportAction::class);
        $app->post('/api/pos/comgate/payout-preview', \MyInvoice\Action\Mobile\ComgatePayoutPreviewAction::class);
        $app->get('/api/pos/receipts', [$posReceipts, 'list']);
        $app->get('/api/pos/receipts/{id:[0-9]+}/returns', [$posReceipts, 'detail']);
        $app->post('/api/pos/receipts/{id:[0-9]+}/returns', [$posReceipts, 'prepare']);
        $app->post('/api/pos/receipts/{id:[0-9]+}/returns/{credit:[0-9]+}/complete', [$posReceipts, 'complete']);
        $posShifts = \MyInvoice\Action\Mobile\PosShiftAction::class;
        $app->get('/api/pos/shifts', [$posShifts, 'status']);
        $app->get('/api/pos/shifts/{id:[0-9]+}', [$posShifts, 'detail']);
        $app->post('/api/pos/shifts/open', [$posShifts, 'open']);
        $app->post('/api/pos/shifts/{id:[0-9]+}/movements', [$posShifts, 'transfer']);
        $app->post('/api/pos/shifts/{id:[0-9]+}/close', [$posShifts, 'close']);

        $posGastro = \MyInvoice\Action\Mobile\PosGastroAction::class;
        $app->get('/api/pos/gastro', [$posGastro, 'list']);
        $app->post('/api/pos/gastro/tables', [$posGastro, 'createTable']);
        $guestOrders = \MyInvoice\Action\Mobile\PosGuestOrderAction::class;
        $app->get('/api/pos/gastro/guest-catalog', [$guestOrders, 'catalog']);
        $app->get('/api/pos/gastro/tables/{id:[0-9]+}/guest-orders', [$guestOrders, 'status']);
        $app->post('/api/pos/gastro/tables/{id:[0-9]+}/guest-orders', [$guestOrders, 'issue']);
        $app->delete('/api/pos/gastro/tables/{id:[0-9]+}/guest-orders', [$guestOrders, 'revoke']);
        $app->post('/api/pos/gastro/guest-orders/{id:[0-9]+}/{decision:accept|dismiss}', [$guestOrders, 'review']);
        $app->get('/api/public/pos-order/menu', [$guestOrders, 'menu']);
        $app->post('/api/public/pos-order/submit', [$guestOrders, 'submit']);
        $app->post('/api/pos/gastro/tables/{id:[0-9]+}/order', [$posGastro, 'open']);
        $app->get('/api/pos/gastro/orders/{id:[0-9]+}', [$posGastro, 'detail']);
        $app->post('/api/pos/gastro/orders/{id:[0-9]+}/items', [$posGastro, 'append']);
        $app->put('/api/pos/gastro/orders/{id:[0-9]+}', [$posGastro, 'edit']);
        $app->post('/api/pos/gastro/orders/{id:[0-9]+}/{command:send|ready|reopen|cancel|move|merge|split}', [$posGastro, 'orderCommand']);
        $app->get('/api/pos/gastro/reservations', [$posGastro, 'reservations']);
        $app->post('/api/pos/gastro/reservations', [$posGastro, 'bookReservation']);
        $app->post('/api/pos/gastro/reservations/{id:[0-9]+}/{command:arrive|complete|cancel}', [$posGastro, 'reservationCommand']);
        $app->get('/api/pos/gastro/kitchen', [$posGastro, 'kitchen']);
        $app->get('/api/pos/gastro/kitchen/pickup', [$posGastro, 'pickupBoard']);
        $app->post('/api/pos/gastro/kitchen/{id:[0-9]+}/ready', [$posGastro, 'kitchenReady']);
        $app->post('/api/pos/gastro/orders/{id:[0-9]+}/payment/{command:reserve|release|settle|recover}',
            \MyInvoice\Action\Mobile\PosGastroSettlementAction::class);

        $posTerminals = \MyInvoice\Action\Mobile\PosTerminalAction::class;
        $app->get('/api/pos/terminal', [$posTerminals, 'available']);
        $app->post('/api/pos/terminal/attempts', [$posTerminals, 'start']);
        $app->post('/api/pos/terminal/attempts/{key:[a-f0-9-]+}/sync', [$posTerminals, 'sync']);

        // Public schvalovací endpointy (bez auth, jen token)
        $app->get    ('/api/public/approval/{token:[a-f0-9]{32,128}}',          PublicApprovalGetAction::class);
        $app->get    ('/api/public/approval/{token:[a-f0-9]{32,128}}/logo',     PublicApprovalLogoAction::class);
        $app->post   ('/api/public/approval/{token:[a-f0-9]{32,128}}/decide',   PublicApprovalDecideAction::class);

        // Schvalování přijatých dokladů manažerem střediska (F6) — interní API
        $app->get    ('/api/purchase-invoice-approvals',                         [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseInvoiceApprovalAction::class, 'list']);
        $app->get    ('/api/purchase-invoice-approvals/count',                   [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseInvoiceApprovalAction::class, 'count']);
        $app->get    ('/api/purchase-invoice-approvals/notification-snapshot',   \MyInvoice\Action\PurchaseInvoice\Approval\PurchaseApprovalPendingNotificationsAction::class);
        $app->post   ('/api/purchase-invoice-approvals/{id:[0-9]+}/decide',      [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseInvoiceApprovalAction::class, 'decide']);
        $app->post   ('/api/purchase-invoice-approvals/{id:[0-9]+}/remind',      [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseInvoiceApprovalAction::class, 'remind']);
        $app->post('/api/purchase-invoices/{id:[0-9]+}/flow-payment', \MyInvoice\Action\PurchaseInvoice\Approval\ReleasePaymentAction::class);
        $app->get('/api/purchase-invoices/{id:[0-9]+}/recurring-contract', [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseRecurringContractAction::class, 'get']);
        $app->post('/api/purchase-invoices/{id:[0-9]+}/recurring-contract/policies', [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseRecurringContractAction::class, 'savePolicy']);
        $app->post('/api/purchase-invoices/{id:[0-9]+}/recurring-contract/policies/{policyId:[0-9]+}/state', [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseRecurringContractAction::class, 'state']);
        $app->post('/api/purchase-invoices/{id:[0-9]+}/recurring-contract/assignment', [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseRecurringContractAction::class, 'assignment']);
        $app->post('/api/purchase-invoices/{id:[0-9]+}/recurring-contract/exception', [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseRecurringContractAction::class, 'exception']);
        $app->get('/api/purchase-invoices/{id:[0-9]+}/workflow-recurring', [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseInvoiceApprovalAction::class, 'recurringReview']);
        $app->get('/api/purchase-invoices/{id:[0-9]+}/workflow-discussion', [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseApprovalDiscussionAction::class, 'list']);
        $app->post('/api/purchase-invoices/{id:[0-9]+}/workflow-discussion', [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseApprovalDiscussionAction::class, 'change']);
        $app->post('/api/purchase-invoice-approvals/{id:[0-9]+}/handoff', [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseInvoiceApprovalAction::class, 'handoff']);
        $app->get('/api/purchase-invoice-approvals/work-queue', [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseInvoiceApprovalAction::class, 'workQueue']);
        $app->get('/api/procurement/settings', [\MyInvoice\Action\PurchaseInvoice\ProcurementAction::class, 'handle']);
        $app->put('/api/procurement/settings', [\MyInvoice\Action\PurchaseInvoice\ProcurementAction::class, 'handle']);
        $app->get('/api/procurement/lookups', [\MyInvoice\Action\PurchaseInvoice\ProcurementAction::class, 'handle']);
        $app->get('/api/procurement/tasks', [\MyInvoice\Action\PurchaseInvoice\ProcurementAction::class, 'handle']);
        $app->get('/api/procurement/documents', [\MyInvoice\Action\PurchaseInvoice\ProcurementAction::class, 'handle']);
        $app->post('/api/procurement/documents', [\MyInvoice\Action\PurchaseInvoice\ProcurementAction::class, 'handle']);
        $app->get('/api/procurement/documents/{id:[0-9]+}', [\MyInvoice\Action\PurchaseInvoice\ProcurementAction::class, 'handle']);
        $app->put('/api/procurement/documents/{id:[0-9]+}', [\MyInvoice\Action\PurchaseInvoice\ProcurementAction::class, 'handle']);
        $app->post('/api/procurement/stock/{stockId:[0-9]+}', [\MyInvoice\Action\PurchaseInvoice\ProcurementAction::class, 'handle']);
        $app->post('/api/procurement/documents/{id:[0-9]+}/preview', [\MyInvoice\Action\PurchaseInvoice\ProcurementAction::class, 'handle']);
        $app->post('/api/procurement/documents/{id:[0-9]+}/submit', [\MyInvoice\Action\PurchaseInvoice\ProcurementAction::class, 'handle']);
        $app->post('/api/procurement/documents/{id:[0-9]+}/decide', [\MyInvoice\Action\PurchaseInvoice\ProcurementAction::class, 'handle']);
        $app->post('/api/procurement/documents/{id:[0-9]+}/amend', [\MyInvoice\Action\PurchaseInvoice\ProcurementAction::class, 'handle']);
        $app->post('/api/procurement/documents/{id:[0-9]+}/close', [\MyInvoice\Action\PurchaseInvoice\ProcurementAction::class, 'handle']);
        $app->post('/api/procurement/documents/{id:[0-9]+}/close-line', [\MyInvoice\Action\PurchaseInvoice\ProcurementAction::class, 'handle']);
        $app->post('/api/procurement/documents/{id:[0-9]+}/cancel', [\MyInvoice\Action\PurchaseInvoice\ProcurementAction::class, 'handle']);
        $app->get('/api/procurement/report', [\MyInvoice\Action\PurchaseInvoice\ProcurementAction::class, 'handle']);
        $app->get('/api/procurement/budgets', [\MyInvoice\Action\PurchaseInvoice\ProcurementAction::class, 'handle']);
        $app->put('/api/procurement/budgets', [\MyInvoice\Action\PurchaseInvoice\ProcurementAction::class, 'handle']);
        $app->get('/api/procurement/invoices/{id:[0-9]+}', [\MyInvoice\Action\PurchaseInvoice\ProcurementMatchingAction::class, 'get']);
        $app->put('/api/procurement/invoices/{id:[0-9]+}', [\MyInvoice\Action\PurchaseInvoice\ProcurementMatchingAction::class, 'put']);
        $app->post('/api/purchase-approval-workflow/settings/simulate', [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseApprovalWorkflowSettingsAction::class, 'simulate']);
        $app->get('/api/purchase-approval-workflow/settings/history', [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseApprovalWorkflowSettingsAction::class, 'history']);
        $app->get('/api/purchase-approval-workflow/settings', [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseApprovalWorkflowSettingsAction::class, 'get']);
        $app->put('/api/purchase-approval-workflow/settings', [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseApprovalWorkflowSettingsAction::class, 'save']);
        $app->get    ('/api/purchase-invoices/{id:[0-9]+}/approvals',            [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseInvoiceApprovalAction::class, 'forInvoice']);
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/approvals/request',    [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseInvoiceApprovalAction::class, 'request']);
        $app->post   ('/api/purchase-invoices/{id:[0-9]+}/approvals/cancel',     [\MyInvoice\Action\PurchaseInvoice\Approval\PurchaseInvoiceApprovalAction::class, 'cancel']);

        // Schválení přijatého dokladu z e-mailu (bez auth, jen token)
        $app->get    ('/api/public/purchase-approval/{token:[a-f0-9]{64}}',        [\MyInvoice\Action\PurchaseInvoice\Approval\PublicPurchaseApprovalAction::class, 'get']);
        $app->get    ('/api/public/purchase-approval/{token:[a-f0-9]{64}}/pdf',    [\MyInvoice\Action\PurchaseInvoice\Approval\PublicPurchaseApprovalAction::class, 'pdf']);
        $app->get    ('/api/public/purchase-approval/{token:[a-f0-9]{64}}/logo',   [\MyInvoice\Action\PurchaseInvoice\Approval\PublicPurchaseApprovalAction::class, 'logo']);
        $app->post   ('/api/public/purchase-approval/{token:[a-f0-9]{64}}/decide', [\MyInvoice\Action\PurchaseInvoice\Approval\PublicPurchaseApprovalAction::class, 'decide']);

        // Web faktura — veřejný náhled + PDF + přílohy (bez auth, jen token)
        $app->get    ('/api/public/invoice/{token:[a-f0-9]{32,128}}',     PublicInvoiceGetAction::class);
        $app->get    ('/api/public/invoice/{token:[a-f0-9]{32,128}}/pdf', PublicInvoicePdfAction::class);
        $app->get    ('/api/public/invoice/{token:[a-f0-9]{32,128}}/isdoc', PublicInvoiceIsdocAction::class);
        $app->get    ('/api/public/invoice/{token:[a-f0-9]{32,128}}/attachment/{attId:[0-9]+}', PublicInvoiceAttachmentAction::class);

        // Veřejná účtenka zákazníka (bez auth, jen token s omezenou platností)
        $app->get    ('/api/public/receipt/{token:[a-f0-9]{64}}',     [\MyInvoice\Action\Invoice\PublicReceiptAction::class, 'show']);
        $app->get    ('/api/public/receipt/{token:[a-f0-9]{64}}/pdf', [\MyInvoice\Action\Invoice\PublicReceiptAction::class, 'pdf']);

        // Public náhled na výkaz práce (bez auth; token + e-mailová autorizace kódem)
        $app->get    ('/api/public/work-report/{token:[a-f0-9]{32,128}}',              PublicWorkReportGetAction::class);
        $app->post   ('/api/public/work-report/{token:[a-f0-9]{32,128}}/request-code', PublicWorkReportRequestCodeAction::class);
        $app->post   ('/api/public/work-report/{token:[a-f0-9]{32,128}}/verify',       PublicWorkReportVerifyAction::class);
        $app->get    ('/api/public/domain-verification/{token:[a-f0-9]{64}}', \MyInvoice\Action\Public\DomainVerificationAction::class);
        // Feed zásob a cen pro automatický import produktů Shoptetu (bez auth, jen token).
        $app->get    ('/api/public/shoptet/feed/{token:[a-f0-9]{64}}', \MyInvoice\Action\Eshop\PublicShoptetFeedAction::class);

        // Zabezpečený odkaz na osobní mzdový dokument (bez auth; lokátor + jednorázový
        // kód na známou adresu zaměstnance). Zaměstnanec není uživatel aplikace.
        // Lokátor je přesně 64 hex znaků — kratší varianty nepřipouštíme, ať se
        // nedá formát degradovat na hádatelnou délku.
        $app->get ('/api/public/payroll-document/{token:[a-f0-9]{64}}',
                   [PublicPayrollDocumentAccessAction::class, 'state']);
        $app->post('/api/public/payroll-document/{token:[a-f0-9]{64}}/request-code',
                   [PublicPayrollDocumentAccessAction::class, 'requestCode']);
        $app->post('/api/public/payroll-document/{token:[a-f0-9]{64}}/verify',
                   [PublicPayrollDocumentAccessAction::class, 'verify']);
        $app->get ('/api/public/payroll-document/{token:[a-f0-9]{64}}/download',
                   [PublicPayrollDocumentAccessAction::class, 'download']);

        // Úplné mzdy — samostatný bounded context nezávislý na účetním režimu.
        $app->group('/api/payroll', function ($g) {
            $g->get('/capabilities', PayrollCapabilitiesAction::class);
            $g->get('/components/jmhz-targets', [PayrollComponentJmhzMappingsAction::class, 'targets']);
            $g->get('/components/jmhz-mappings', [PayrollComponentJmhzMappingsAction::class, 'list']);
            $g->get('/components', [PayrollComponentsAction::class, 'list']);
            $g->post('/components', [PayrollComponentsAction::class, 'create']);
            $g->get('/components/{id:[0-9]+}/jmhz-mapping', [PayrollComponentJmhzMappingsAction::class, 'get']);
            $g->put('/components/{id:[0-9]+}/jmhz-mapping', [PayrollComponentJmhzMappingsAction::class, 'put']);
            $g->delete('/components/{id:[0-9]+}/jmhz-mapping', [PayrollComponentJmhzMappingsAction::class, 'remove']);
            $g->put('/components/{id:[0-9]+}', [PayrollComponentsAction::class, 'update']);
            // Smazat jde jen NIKDY NEPOUŽITÁ verze složky; u použité zůstává
            // deaktivace a ukončení platnosti přes PUT výše.
            $g->delete('/components/{id:[0-9]+}', [PayrollComponentsAction::class, 'delete']);
            $g->get('/risky-savings', [PayrollRiskySavingsAction::class, 'list']);
            $g->put('/risky-savings/evidence', [PayrollRiskySavingsAction::class, 'save']);
            $g->get('/deduction-agreements', [PayrollDeductionAgreementAction::class, 'list']);
            $g->post('/deduction-agreements', [PayrollDeductionAgreementAction::class, 'create']);
            $g->get(
                '/deduction-agreements/{id:[0-9]+}',
                [PayrollDeductionAgreementAction::class, 'detail'],
            );
            $g->put(
                '/deduction-agreements/{id:[0-9]+}',
                [PayrollDeductionAgreementAction::class, 'update'],
            );
            $g->post(
                '/deduction-agreements/{id:[0-9]+}/commands/{command:[a-z_]+}',
                [PayrollDeductionAgreementAction::class, 'transition'],
            );
            $g->get('/enforcement/cases', [PayrollEnforcementAction::class, 'list']);
            $g->get('/enforcement/bulk-activation', [PayrollEnforcementBulkActivationAction::class, 'readiness']);
            $g->post('/enforcement/bulk-activation', [PayrollEnforcementBulkActivationAction::class, 'activate']);
            $g->get('/enforcement/cooperation/candidates', [PayrollXmlzamCooperationAction::class, 'candidates']);
            $g->get('/enforcement/cooperation/requests/{id:[0-9]+}', [PayrollXmlzamCooperationAction::class, 'detail']);
            $g->post('/enforcement/cooperation/requests/import', [PayrollXmlzamCooperationAction::class, 'import']);
            $g->post('/enforcement/cooperation/requests/{id:[0-9]+}/preview', [PayrollXmlzamCooperationAction::class, 'preview']);
            $g->post('/enforcement/cooperation/requests/{id:[0-9]+}/responses', [PayrollXmlzamCooperationAction::class, 'freeze']);
            $g->post('/enforcement/cooperation/responses/{id:[0-9]+}/enqueue', [PayrollXmlzamCooperationAction::class, 'enqueue']);
            $g->post('/enforcement/cases', [PayrollEnforcementAction::class, 'create']);
            $g->get('/enforcement/cases/{id:[0-9]+}', [PayrollEnforcementAction::class, 'detail']);
            $g->get('/enforcement/cases/{id:[0-9]+}/parties', [PayrollEnforcementFactsAction::class, 'parties']);
            $g->post('/enforcement/cases/{id:[0-9]+}/parties', [PayrollEnforcementFactsAction::class, 'appendParty']);
            $g->get('/enforcement/cases/{id:[0-9]+}/recipient-instructions', [PayrollEnforcementFactsAction::class, 'recipientInstructions']);
            $g->post('/enforcement/cases/{id:[0-9]+}/recipient-instructions', [PayrollEnforcementFactsAction::class, 'appendRecipientInstruction']);
            $g->delete('/enforcement/cases/{id:[0-9]+}', [PayrollEnforcementAction::class, 'delete']);
            $g->post('/enforcement/cases/{id:[0-9]+}/claims', [PayrollEnforcementAction::class, 'addClaim']);
            $g->get('/enforcement/cases/{id:[0-9]+}/claims/{claimId:[0-9]+}/breakdowns', [PayrollEnforcementFactsAction::class, 'breakdowns']);
            $g->post('/enforcement/cases/{id:[0-9]+}/claims/{claimId:[0-9]+}/breakdowns', [PayrollEnforcementFactsAction::class, 'appendBreakdown']);
            $g->put(
                '/enforcement/cases/{id:[0-9]+}/claims/{claimId:[0-9]+}',
                [PayrollEnforcementAction::class, 'updateClaim'],
            );
            $g->delete(
                '/enforcement/cases/{id:[0-9]+}/claims/{claimId:[0-9]+}',
                [PayrollEnforcementAction::class, 'deleteClaim'],
            );
            $g->put('/enforcement/cases/{id:[0-9]+}/evidence', [PayrollEnforcementAction::class, 'updateEvidence']);
            $g->post(
                '/enforcement/cases/{id:[0-9]+}/commands/{command:[a-z_]+}',
                [PayrollEnforcementAction::class, 'transition'],
            );
            // Oznámení o skončení poměru povinného (§ 295 odst. 2 o. s. ř.).
            $g->get('/enforcement/cases/{id:[0-9]+}/termination-notices', [\MyInvoice\Action\Payroll\PayrollEnforcementTerminationNoticeAction::class, 'overview']);
            $g->post('/enforcement/cases/{id:[0-9]+}/termination-notices', [\MyInvoice\Action\Payroll\PayrollEnforcementTerminationNoticeAction::class, 'generate']);
            $g->get('/enforcement/termination-notices/{noticeId:[0-9]+}/pdf', [\MyInvoice\Action\Payroll\PayrollEnforcementTerminationNoticeAction::class, 'pdf']);
            $g->post('/enforcement/termination-notices/{noticeId:[0-9]+}/sent', [\MyInvoice\Action\Payroll\PayrollEnforcementTerminationNoticeAction::class, 'markSent']);
            $g->post('/enforcement/termination-notices/{noticeId:[0-9]+}/isds', [\MyInvoice\Action\Payroll\PayrollEnforcementTerminationNoticeAction::class, 'enqueue']);
            $g->put(
                '/enforcement/people/{employeeId:[0-9]+}/month/{period:[0-9]{4}-[0-9]{2}}/evidence',
                [PayrollEnforcementAction::class, 'saveMonthEvidence'],
            );
            $g->get(
                '/enforcement/people/{employeeId:[0-9]+}/month/{period:[0-9]{4}-[0-9]{2}}/evidence',
                [PayrollEnforcementAction::class, 'monthEvidence'],
            );
            $g->get(
                '/insolvency/people/{employeeId:[0-9]+}/month/{period:[0-9]{4}-[0-9]{2}}/options',
                [PayrollEnforcementAction::class, 'insolvencyOptions'],
            );
            $g->get(
                '/insolvency/people/{employeeId:[0-9]+}/month/{period:[0-9]{4}-[0-9]{2}}/evidence',
                [PayrollEnforcementAction::class, 'monthEvidence'],
            );
            $g->put(
                '/insolvency/people/{employeeId:[0-9]+}/month/{period:[0-9]{4}-[0-9]{2}}/evidence',
                [PayrollEnforcementAction::class, 'saveMonthEvidence'],
            );
            $g->post(
                '/insolvency/people/{employeeId:[0-9]+}/month/{period:[0-9]{4}-[0-9]{2}}/commands/cancel',
                [PayrollEnforcementAction::class, 'cancelInsolvency'],
            );
            $g->post(
                '/enforcement/people/{employeeId:[0-9]+}/dependants',
                [PayrollEnforcementAction::class, 'addDependant'],
            );
            $g->get(
                '/enforcement/people/{employeeId:[0-9]+}/dependants',
                [PayrollEnforcementAction::class, 'dependants'],
            );
            /*
             * Oprava a smazání vyživované osoby. Nezabavitelná částka se čte
             * podle `valid_from`, takže dítě zapsané se špatnou platností
             * znamená, že se srazilo VÍC, než zákon dovoluje — a bez těchto
             * dvou cest to nešlo opravit vůbec.
             */
            $g->put(
                '/enforcement/people/{employeeId:[0-9]+}/dependants/{dependantId:[0-9]+}',
                [PayrollEnforcementAction::class, 'updateDependant'],
            );
            $g->delete(
                '/enforcement/people/{employeeId:[0-9]+}/dependants/{dependantId:[0-9]+}',
                [PayrollEnforcementAction::class, 'deleteDependant'],
            );
            $g->get(
                '/benefit-baskets',
                [PayrollBenefitBasketOverviewAction::class, 'list'],
            );
            // Spropitné ze stravovacích služeb (§ 6 odst. 9 písm. g) ZDP, od 2027).
            $g->get(
                '/food-service-tips/{period:[0-9]{4}-[0-9]{2}}',
                [PayrollFoodServiceTipAction::class, 'show'],
            );
            $g->put(
                '/food-service-tips/{period:[0-9]{4}-[0-9]{2}}',
                [PayrollFoodServiceTipAction::class, 'save'],
            );
            $g->get('/inputs', [PayrollInputsAction::class, 'list']);
            // Export celého filtru výpisu; parametry filtru jsou tytéž jako u `/inputs`.
            $g->get('/inputs/export.{format:xlsx|pdf}', [PayrollInputsExportAction::class, 'export']);
            $g->post('/inputs/preview', [PayrollInputsAction::class, 'preview']);
            $g->post('/inputs', [PayrollInputsAction::class, 'create']);
            $g->put('/inputs/{id:[0-9]+}', [PayrollInputsAction::class, 'update']);
            // Musí předcházet `/inputs/{id}` — jinak by `approve-batch` spadlo
            // do vzoru s číselným id a skončilo jako 404.
            $g->post('/inputs/approve-batch', [PayrollInputsAction::class, 'approveBatch']);
            $g->post('/inputs/cancel-batch', [PayrollInputsAction::class, 'cancelBatch']);
            $g->post('/inputs/reverse-meal-batch', [PayrollInputsAction::class, 'reverseMealsBatch']);
            $g->post('/inputs/round-whole-crowns', [PayrollInputsAction::class, 'roundWholeCrowns']);
            $g->post('/inputs/{id:[0-9]+}/approve', [PayrollInputsAction::class, 'approve']);
            $g->post('/inputs/{id:[0-9]+}/cancel', [PayrollInputsAction::class, 'cancel']);
            $g->post(
                '/inputs/{id:[0-9]+}/reverse-benefit',
                [PayrollInputsAction::class, 'reverseBenefit'],
            );
            $g->get('/quick-inputs', [PayrollQuickInputsAction::class, 'list']);
            $g->put('/quick-inputs', [PayrollQuickInputsAction::class, 'save']);
            $g->get('/recurring-components', [PayrollRecurringComponentsAction::class, 'list']);
            $g->post('/recurring-components', [PayrollRecurringComponentsAction::class, 'create']);
            $g->post('/recurring-components/materialize', [PayrollRecurringComponentsAction::class, 'materialize']);
            $g->put('/recurring-components/{id:[0-9]+}', [PayrollRecurringComponentsAction::class, 'update']);
            // Smazat jde jen předpis, ze kterého ještě nevznikl mzdový vstup.
            $g->delete('/recurring-components/{id:[0-9]+}', [PayrollRecurringComponentsAction::class, 'delete']);
            $g->get('/travel/trips', [PayrollTravelAction::class, 'list']);
            $g->post('/travel/trips', [PayrollTravelAction::class, 'create']);
            $g->post('/travel/preview', [PayrollTravelAction::class, 'preview']);
            $g->put('/travel/trips/{id:[0-9]+}', [PayrollTravelAction::class, 'update']);
            $g->get('/travel/trips/{id:[0-9]+}/calculation', [PayrollTravelAction::class, 'recalculate']);
            $g->post('/travel/trips/{id:[0-9]+}/approve', [PayrollTravelAction::class, 'approve']);
            $g->post('/travel/trips/{id:[0-9]+}/materialize', [PayrollTravelAction::class, 'materialize']);
            $g->post('/travel/trips/{id:[0-9]+}/move-period', [PayrollTravelAction::class, 'movePeriod']);
            // Dvě různé akce: `cancel` nechá stopu po cestě, která se nekonala,
            // `delete` odklidí koncept, který vůbec neměl vzniknout.
            $g->post('/travel/trips/{id:[0-9]+}/cancel', [PayrollTravelAction::class, 'cancel']);
            $g->delete('/travel/trips/{id:[0-9]+}', [PayrollTravelAction::class, 'delete']);
            $g->post('/input-imports/preview', [PayrollInputImportsAction::class, 'preview']);
            $g->post('/input-imports/apply', [PayrollInputImportsAction::class, 'apply']);
            // Mzdy → Importy: registrace ČSSZ (REGZEC/PREZEC) a měsíční podklady
            // z docházkového systému. Obojí je náhled → použití nad týmiž soubory.
            $g->post('/imports/registrations/preview', [\MyInvoice\Action\Payroll\PayrollRegistrationImportAction::class, 'preview']);
            $g->post('/imports/registrations/apply', [\MyInvoice\Action\Payroll\PayrollRegistrationImportAction::class, 'apply']);
            $g->get('/imports/registrations/stored-reports', [\MyInvoice\Action\Payroll\PayrollRegistrationImportAction::class, 'storedReports']);
            $g->post('/imports/pohoda-oic/preview', [\MyInvoice\Action\Payroll\PayrollPohodaOicImportAction::class, 'preview']);
            $g->post('/imports/pohoda-oic/apply', [\MyInvoice\Action\Payroll\PayrollPohodaOicImportAction::class, 'apply']);
            $g->post('/imports/attendance/preview', [\MyInvoice\Action\Payroll\PayrollAttendanceImportAction::class, 'preview']);
            $g->post('/imports/attendance/apply', [\MyInvoice\Action\Payroll\PayrollAttendanceImportAction::class, 'apply']);
            $g->post('/imports/attendance/persons', [\MyInvoice\Action\Payroll\PayrollAttendanceImportAction::class, 'persons']);
            $g->get('/imports/attendance/batches', [\MyInvoice\Action\Payroll\PayrollAttendanceImportAction::class, 'batches']);
            $g->get('/imports/attendance/batches/{id:[0-9]+}', [\MyInvoice\Action\Payroll\PayrollAttendanceImportAction::class, 'batch']);
            $g->get('/imports/attendance/batches/{id:[0-9]+}/report.xlsx', [\MyInvoice\Action\Payroll\PayrollAttendanceImportAction::class, 'report']);
            $g->get('/imports/attendance/batches/{id:[0-9]+}/comparison', [\MyInvoice\Action\Payroll\PayrollAttendanceImportAction::class, 'comparison']);
            $g->get('/imports/attendance/profiles', [\MyInvoice\Action\Payroll\PayrollAttendanceImportAction::class, 'profiles']);
            $g->post('/imports/attendance/profiles', [\MyInvoice\Action\Payroll\PayrollAttendanceImportAction::class, 'saveProfile']);
            $g->delete('/imports/attendance/profiles/{id:[0-9]+}', [\MyInvoice\Action\Payroll\PayrollAttendanceImportAction::class, 'deleteProfile']);
            $g->post('/imports/attendance/profiles/{id:[0-9]+}/copy', [\MyInvoice\Action\Payroll\PayrollAttendanceImportAction::class, 'copyProfile']);
            $g->get('/imports/attendance/profiles/{id:[0-9]+}/export', [\MyInvoice\Action\Payroll\PayrollAttendanceImportAction::class, 'exportProfile']);
            $g->post('/imports/attendance/profiles/import', [\MyInvoice\Action\Payroll\PayrollAttendanceImportAction::class, 'importProfile']);
            $g->post('/imports/attendance/profiles/sample', [\MyInvoice\Action\Payroll\PayrollAttendanceImportAction::class, 'restoreSampleProfile']);
            $g->get('/imports/attendance/template', [\MyInvoice\Action\Payroll\PayrollAttendanceImportAction::class, 'template']);
            $g->post('/imports/agreements/preview', [\MyInvoice\Action\Payroll\PayrollAgreementImportAction::class, 'preview']);
            $g->post('/imports/agreements/apply', [\MyInvoice\Action\Payroll\PayrollAgreementImportAction::class, 'apply']);
            $g->get('/imports/agreements/template', [\MyInvoice\Action\Payroll\PayrollAgreementImportAction::class, 'template']);
            // Dodatečné hromadné schválení pracovních měsíců z použité dávky docházky.
            $g->post('/time/imports/attendance/{id:[0-9]+}/apply', [\MyInvoice\Action\Payroll\PayrollAttendanceImportAction::class, 'approveTimeMonths']);
            $g->post('/time/imports/attendance/{id:[0-9]+}/adopt-hourly-agreement-hours', [\MyInvoice\Action\Payroll\PayrollAttendanceImportAction::class, 'adoptHourlyAgreementHours']);
            $g->get('/payments/liabilities', [PayrollPaymentAction::class, 'listLiabilities']);
            $g->get('/payments/payer-options', [PayrollPaymentAction::class, 'listPayerOptions']);
            $g->get('/payments/batches', [PayrollPaymentAction::class, 'listBatches']);
            $g->get('/payments/batches/{batchId:[0-9]+}/bank-submission', [\MyInvoice\Action\Payroll\PayrollBankSubmissionAction::class, 'get']);
            $g->post('/payments/batches/{batchId:[0-9]+}/bank-submission', [\MyInvoice\Action\Payroll\PayrollBankSubmissionAction::class, 'post']);
            $g->post('/payments/batches/{batchId:[0-9]+}/bank-submission/sign', [\MyInvoice\Action\Payroll\PayrollBankSubmissionAction::class, 'sign']);
            $g->post('/payments/batches/{batchId:[0-9]+}/bank-submission/refresh', [\MyInvoice\Action\Payroll\PayrollBankSubmissionAction::class, 'refresh']);
            $g->get('/payments/batches/{batchId:[0-9]+}/bank-submission/items', [\MyInvoice\Action\Payroll\PayrollBankSubmissionAction::class, 'items']);
            $g->post('/payments/batches', [PayrollPaymentAction::class, 'createBatch']);
            // Zahození dávky (i stažené / předané bance, po potvrzení zrušení
            // v bankovnictví) a náhradní dávka s jiným datem úhrady.
            $g->post('/payments/batches/{batchId:[0-9]+}/discard', [PayrollPaymentAction::class, 'discardBatch']);
            $g->post('/payments/batches/{batchId:[0-9]+}/reschedule', [PayrollPaymentAction::class, 'rescheduleBatch']);
            $g->post('/payments/batches/{batchId:[0-9]+}/cash-payout', \MyInvoice\Action\Payroll\PayrollCashPayoutAction::class);
            // Legislativní rulesety — globální číselník (default v kódu + DB override),
            // konkrétnější cesty musí být před `/rulesets/{rulesetId}`.
            $g->get('/rulesets', [PayrollRulesetAction::class, 'list']);
            $g->get('/rulesets/{rulesetId:[A-Za-z0-9][A-Za-z0-9._-]{0,159}}/impact-preview', [PayrollRulesetAction::class, 'impactPreview']);
            $g->get('/rulesets/{rulesetId:[A-Za-z0-9][A-Za-z0-9._-]{0,159}}/diff', [PayrollRulesetAction::class, 'diff']);
            $g->post(
                '/rulesets/{rulesetId:[A-Za-z0-9][A-Za-z0-9._-]{0,159}}/commands/{command:review|approve|activate|supersede}',
                [PayrollRulesetAction::class, 'command'],
            );
            $g->get('/rulesets/{rulesetId:[A-Za-z0-9][A-Za-z0-9._-]{0,159}}', [PayrollRulesetAction::class, 'detail']);
            $g->put('/rulesets/{rulesetId:[A-Za-z0-9][A-Za-z0-9._-]{0,159}}', [PayrollRulesetAction::class, 'update']);
            $g->delete('/rulesets/{rulesetId:[A-Za-z0-9][A-Za-z0-9._-]{0,159}}', [PayrollRulesetAction::class, 'reset']);
            $g->get('/payments/reconciliation', [PayrollPaymentAction::class, 'listReconciliation']);
            $g->get('/payments/reconciliation/options', [PayrollPaymentAction::class, 'searchReconciliationOptions']);
            $g->post('/payments/reconciliation/matches', [PayrollPaymentAction::class, 'matchPayment']);
            $g->post('/payments/reconciliation/recognize', [PayrollPaymentAction::class, 'recognizeSettlements']);
            $g->post(
                '/payments/liabilities/{liabilityId:[0-9]+}/settlement-signal',
                [PayrollPaymentAction::class, 'declareSettlement'],
            );
            $g->delete(
                '/payments/liabilities/{liabilityId:[0-9]+}/settlement-signal',
                [PayrollPaymentAction::class, 'revokeSettlementDeclaration'],
            );
            $g->post('/payments/reconciliation/reversals', [PayrollPaymentAction::class, 'reversePayment']);
            $g->post(
                '/payments/reconciliation/matches/{matchId:[0-9]+}/unmatch',
                [PayrollPaymentAction::class, 'unmatchPayment'],
            );
            $g->post(
                '/payments/reconciliation/incoming-refunds',
                [PayrollPaymentAction::class, 'matchIncomingRefund'],
            );
            $g->post(
                '/payments/reconciliation/incoming-refund-reversals',
                [PayrollPaymentAction::class, 'reverseIncomingRefund'],
            );
            $g->post(
                '/payments/batches/{batchId:[0-9]+}/exports',
                [PayrollPaymentAction::class, 'generateExport'],
            );
            $g->post(
                '/payments/exports/{exportId:[0-9]+}/download-grants',
                [PayrollPaymentAction::class, 'createDownloadGrant'],
            );
            $g->post('/payments/exports/download', [PayrollPaymentAction::class, 'downloadExport']);
            // Skrytí nahrazené revize ze seznamu. DELETE proto, že se tak
            // chová z pohledu uživatele; samotný export se ale nemaže -
            // tabulka je neměnná, viz PayrollPaymentExportRepository::hide().
            $g->delete(
                '/payments/exports/{exportId:[0-9]+}',
                [PayrollPaymentAction::class, 'hideExport'],
            );
            $g->post(
                '/revisions/{revisionId:[0-9]+}/payments/liabilities',
                [PayrollPaymentAction::class, 'materializeLiabilities'],
            );
            $g->post(
                '/revisions/{revisionId:[0-9]+}/payments/net-wage-liabilities',
                [PayrollPaymentAction::class, 'materializeNetWages'],
            );
            $g->get(
                '/revisions/{revisionId:[0-9]+}/net-results/{employeeId:[0-9]+}',
                [PayrollNetResultAction::class, 'detail'],
            );
            // MZ-10-W07 / MZ-11-W07 — jak vzniklo sociální a zdravotní pojistné.
            // Rozklad se nedotahuje se seznamem běhů: je objemný a potřebný jen
            // tehdy, když si ho účetní vyžádá u konkrétní osoby.
            $g->get(
                '/revisions/{revisionId:[0-9]+}/insurance-breakdowns/{employeeId:[0-9]+}',
                [PayrollInsuranceBreakdownAction::class, 'detail'],
            );
            // MZ-18-W07 — read-only reconciliation účetního můstku mezd.
            $g->get(
                '/posting/reconciliation',
                [PayrollPostingReconciliationAction::class, 'get'],
            );
            $g->get('/runs', [PayrollRunsAction::class, 'list']);
            $g->get('/month-guide', \MyInvoice\Action\Payroll\PayrollMonthGuideAction::class);
            $g->get('/reports/annual/{year:[0-9]{4}}', [PayrollAnnualReportAction::class, 'show']);
            // Náklady na zaměstnance po dimenzi — nad cílovými alokacemi
            // účetního můstku, ne nad deníkem (ten se po zaměstnanci neúčtuje).
            $g->get(
                '/reports/dimension-costs/{year:[0-9]{4}}',
                [PayrollDimensionCostReportAction::class, 'show'],
            );
            // Podrobné zaúčtování mezd po zaměstnancích a druzích mezd za měsíc.
            $g->get(
                '/reports/posting-detail',
                [PayrollPostingDetailReportAction::class, 'show'],
            );
            $g->get(
                '/reports/posting-detail/export.{format:xlsx|csv}',
                [PayrollPostingDetailReportAction::class, 'export'],
            );
            // Kontrola přepočtu převzatého měsíce proti číslům původního systému.
            // Bez ní je přepočet historického měsíce hazard: původní systém ta čísla
            // už podal do JMHZ, na pojišťovny a na finanční úřad.
            $g->get(
                '/reports/migration-reconciliation/{year:[0-9]{4}}',
                [PayrollMigrationReconciliationAction::class, 'show'],
            );
            // Převzaté mzdy roku přechodu. Vzor a import stojí před rokovými
            // routami, aby `import` nespadl do `{year}` — regulární výraz na
            // čtyři číslice by ho sice nechytil, ale pořadí to říká nahlas.
            $g->get(
                '/takeover-wages/import/template',
                [PayrollTakeoverWageAction::class, 'importTemplate'],
            );
            $g->post(
                '/takeover-wages/import/preview',
                [PayrollTakeoverWageAction::class, 'importPreview'],
            );
            $g->post(
                '/takeover-wages/import/apply',
                [PayrollTakeoverWageAction::class, 'importApply'],
            );
            $g->get(
                '/takeover-wages/{year:[0-9]{4}}',
                [PayrollTakeoverWageAction::class, 'overview'],
            );
            // Podklad pro evidenční list a pro zpětnou evidenci plateb za osobu.
            $g->get(
                '/takeover-wages/{year:[0-9]{4}}/people/{employeeId:[0-9]+}',
                [PayrollTakeoverWageAction::class, 'person'],
            );
            // Kontrola převzaté části roku a ruční zadání převzatých mezd,
            // které plní počáteční stavy i převzaté mzdy jedním zápisem.
            $g->get(
                '/takeover-wages/{year:[0-9]{4}}/check',
                [PayrollTakeoverWageAction::class, 'check'],
            );
            $g->get(
                '/takeover-wages/{year:[0-9]{4}}/manual/{employeeId:[0-9]+}',
                [PayrollTakeoverWageAction::class, 'manualForm'],
            );
            $g->get(
                '/takeover-wages/{year:[0-9]{4}}/manual/{employeeId:[0-9]+}/filed-forms',
                [PayrollTakeoverWageAction::class, 'manualFiledForms'],
            );
            $g->put(
                '/takeover-wages/{year:[0-9]{4}}/manual/{employeeId:[0-9]+}',
                [PayrollTakeoverWageAction::class, 'manualSave'],
            );
            // Žádosti o poukázání chybějící částky na daňovém bonusu
            // (§ 35d odst. 5 = DPZMB1, odst. 9 = DPZDB1). Vyplacené bonusy nad
            // rámec sražených záloh doplácí zaměstnavatel ze svého a bez téhle
            // žádosti mu ty peníze zůstanou u státu.
            $g->get('/reports/tax-bonus-request/preview',
                [\MyInvoice\Action\Payroll\TaxBonusRequestAction::class, 'preview']);
            $g->get('/reports/tax-bonus-request',
                [\MyInvoice\Action\Payroll\TaxBonusRequestAction::class, 'download']);
            // Roční vyúčtování daně ze závislé činnosti (DPZVD6, § 38j odst. 4)
            // a daně vybírané srážkou (DPSVD2, § 38d). Dvě samostatná podání
            // s vlastní lhůtou, ne jedno se dvěma přílohami.
            $g->get('/reports/tax-statement/preview',
                [\MyInvoice\Action\Payroll\TaxStatementAction::class, 'preview']);
            $g->get('/reports/tax-statement',
                [\MyInvoice\Action\Payroll\TaxStatementAction::class, 'download']);
            // Roční uzávěrka mzdových běhů je úmyslně samostatná od ročního
            // zúčtování daně zaměstnanců; všechna mutace jsou session-only.
            $g->get('/year-close/{year:[0-9]{4}}', [PayrollYearCloseAction::class, 'get']);
            $g->post('/year-close/{year:[0-9]{4}}/close', [PayrollYearCloseAction::class, 'close']);
            $g->post('/year-close/{year:[0-9]{4}}/reopen', [PayrollYearCloseAction::class, 'reopen']);
            $g->get('/runs/{id:[0-9]+}/history', [PayrollRunsAction::class, 'history']);
            // Převzatý mzdový běh roku přechodu (PAM-17) a doložení jeho plateb
            // (PAM-18). Není to příkaz workflow: převzatý běh neprochází
            // výpočtem ani schválením, takže pod `commands/` nepatří. Rok stojí
            // před `{id}`, aby bylo na první pohled vidět, že se nepřekrývají.
            $g->get(
                '/runs/takeover/{year:[0-9]{4}}',
                [PayrollRunsAction::class, 'takeoverOverview'],
            );
            $g->post('/runs/takeover', [PayrollRunsAction::class, 'takeoverBuild']);
            $g->get(
                '/runs/{id:[0-9]+}/takeover',
                [PayrollRunsAction::class, 'takeoverDetail'],
            );
            $g->post(
                '/runs/{id:[0-9]+}/takeover/discard',
                [PayrollRunsAction::class, 'takeoverDiscard'],
            );
            // Detail nese hlavičku, souhrn výsledku a nálezy kontrol. Výsledky
            // osob se stránkují zvlášť, aby odpověď nerostla s počtem lidí.
            $g->get('/runs/{id:[0-9]+}', [PayrollRunsAction::class, 'detail']);
            $g->get(
                '/runs/{id:[0-9]+}/component-summary',
                [\MyInvoice\Action\Payroll\PayrollRunComponentSummaryAction::class, 'view'],
            );
            $g->get(
                '/runs/{id:[0-9]+}/people',
                [\MyInvoice\Action\Payroll\PayrollRunPeopleAction::class, 'list'],
            );
            $g->get(
                '/runs/{id:[0-9]+}/people/{employeeId:[0-9]+}',
                [\MyInvoice\Action\Payroll\PayrollRunPeopleAction::class, 'detail'],
            );
            $g->post('/runs', [PayrollRunsAction::class, 'create']);
            $g->get('/runs/{id:[0-9]+}/employment-repair', [PayrollRunsAction::class, 'employmentRepairDetails']);
            $g->post(
                '/runs/{id:[0-9]+}/employment-repair/{operation:release|recalculate|discard}',
                [PayrollRunsAction::class, 'repairEmployment'],
            );
            $g->delete('/runs/{id:[0-9]+}', [PayrollRunsAction::class, 'delete']);
            $g->post(
                '/runs/{id:[0-9]+}/commands/{command:[a-z_]+}',
                [PayrollRunsAction::class, 'command'],
            );
            // Rezervace mzdového období. `release-legacy` je jediná cesta, jak
            // z aplikace uvolnit období zabrané původním ručním zaúčtováním —
            // bez ní se muselo zasahovat přímo v databázi.
            $g->get(
                '/periods/{period:[0-9]{4}-[0-9]{2}}/ownership',
                [PayrollRunsAction::class, 'periodOwnership'],
            );
            $g->post(
                '/periods/{period:[0-9]{4}-[0-9]{2}}/ownership/release-legacy',
                [PayrollRunsAction::class, 'releaseLegacyPeriod'],
            );
            // Převzetí měsíce od ruční rekapitulace: storno zápisu, odložení
            // mzdového listu a uvolnění rezervace v jednom kroku. `release-legacy`
            // je fail-closed a sama o sobě z toho ven nevede — mzdový list dřív
            // nešlo odstranit odnikud než ruční editací databáze.
            $g->get(
                '/periods/{period:[0-9]{4}-[0-9]{2}}/legacy-recapitulation',
                [PayrollRunsAction::class, 'legacyRecapitulation'],
            );
            $g->post(
                '/periods/{period:[0-9]{4}-[0-9]{2}}/legacy-recapitulation/hand-over',
                [PayrollRunsAction::class, 'handOverLegacyRecapitulation'],
            );
            // Uvolnění období, které si modul zabral mzdovým během. Zrušení
            // běhu ho dřív neuvolnilo a hláška přitom tvrdila, že ano —
            // měsíc tak zůstal zamčený napořád.
            $g->post(
                '/periods/{period:[0-9]{4}-[0-9]{2}}/ownership/release-payroll',
                [PayrollRunsAction::class, 'releasePayrollPeriod'],
            );
            // MZ-01-W07 — chybějící půlka override: varování vyžadující schválení
            // dosud zastavilo `approve` a nešlo ho odklidit žádnou routou.
            $g->post(
                '/runs/{id:[0-9]+}/validations/{validationId:[0-9]+}/override',
                [PayrollRunValidationOverrideAction::class, 'grant'],
            );
            $g->delete(
                '/runs/{id:[0-9]+}/validations/{validationId:[0-9]+}/override',
                [PayrollRunValidationOverrideAction::class, 'revoke'],
            );
            // Hromadné schválení výjimky u skupiny kontrol jednoho kódu — u 225
            // lidí bez přihlášky by to jinak bylo 225 dialogů se stejným důvodem.
            $g->post(
                '/runs/{id:[0-9]+}/validations/override-bulk',
                [PayrollRunValidationOverrideAction::class, 'grantBulk'],
            );
            // Trvale skrytá varování (po osobě nebo celý typ ve firmě).
            $g->get('/warning-suppressions', [PayrollWarningSuppressionsAction::class, 'list']);
            $g->post('/warning-suppressions', [PayrollWarningSuppressionsAction::class, 'hide']);
            $g->post('/warning-suppressions/restore', [PayrollWarningSuppressionsAction::class, 'restore']);
            $g->delete(
                '/warning-suppressions/{id:[0-9]+}',
                [PayrollWarningSuppressionsAction::class, 'restoreOne'],
            );
            $g->get('/documents', [PayrollDocumentAction::class, 'list']);
            $g->get('/documents/annual', [PayrollDocumentAction::class, 'listAnnual']);
            // Přehled mezd za měsíc (všichni zaměstnanci) — pracovní sestava
            // účetní, nearchivuje se.
            $g->get(
                '/documents/monthly-overview',
                [\MyInvoice\Action\Payroll\PayrollMonthlyOverviewAction::class, 'pdf'],
            );
            // Skrytí nahrazené verze ze seznamu. DELETE proto, že se tak chová
            // z pohledu uživatele; dokument se ale nemaže - tabulka je
            // neměnná, viz PayrollDocumentRepository::hide().
            $g->delete(
                '/documents/{id:[0-9]+}',
                [PayrollDocumentAction::class, 'hide'],
            );
            $g->post(
                '/exports/monthly/{period:[0-9]{4}-[0-9]{2}}',
                [PayrollPeriodExportAction::class, 'createMonthly'],
            );
            $g->post(
                '/exports/annual/{year:[0-9]{4}}',
                [PayrollPeriodExportAction::class, 'createAnnual'],
            );
            $g->get(
                '/exports/jobs/{jobId:[0-9]+}',
                [PayrollPeriodExportAction::class, 'status'],
            );
            // Ruční doběhnutí uvízlého archivu — bez něj se čekalo na cron.
            $g->post(
                '/exports/jobs/{jobId:[0-9]+}/run',
                [PayrollPeriodExportAction::class, 'run'],
            );
            $g->post(
                '/exports/jobs/{jobId:[0-9]+}/download-grants',
                [PayrollPeriodExportAction::class, 'grantJob'],
            );
            $g->post(
                '/exports/{exportId:[0-9]+}/download-grants',
                [PayrollPeriodExportAction::class, 'grant'],
            );
            $g->post(
                '/exports/download',
                [PayrollPeriodExportAction::class, 'download'],
            );
            $g->post(
                '/people/{employeeId:[0-9]+}/documents/payroll-sheet/{year:[0-9]{4}}',
                [PayrollDocumentAction::class, 'generatePayrollSheet'],
            );
            $g->post(
                '/people/{employeeId:[0-9]+}/documents/tax-certificate/{kind:advance|withholding}/{year:[0-9]{4}}',
                [AnnualTaxCertificateAction::class, 'generate'],
            );
            // MZ-25 — roční zúčtování záloh a daňového zvýhodnění (§ 38ch ZDP).
            // Náhled a provedení jsou dvě routy schválně: provedení je právní
            // úkon plátce daně a nesmí se stát tím, že se někdo podívá.
            $g->get(
                '/annual-settlements/{year:[0-9]{4}}',
                [PayrollAnnualSettlementAction::class, 'list'],
            );
            $g->get(
                '/annual-settlements/{year:[0-9]{4}}/people/{employeeId:[0-9]+}',
                [PayrollAnnualSettlementAction::class, 'preview'],
            );
            $g->put(
                '/annual-settlements/{year:[0-9]{4}}/requests/bulk',
                [PayrollAnnualSettlementAction::class, 'saveRequestsBulk'],
            );
            $g->put(
                '/annual-settlements/{year:[0-9]{4}}/people/{employeeId:[0-9]+}/request',
                [PayrollAnnualSettlementAction::class, 'saveRequest'],
            );
            // Potvrzení od předchozích plátců (§ 38ch odst. 3). Celý seznam za
            // rok jedním PUT — doklady dávají smysl jen jako úplná sada od
            // VŠECH předchozích plátců.
            $g->put(
                '/annual-settlements/{year:[0-9]{4}}/people/{employeeId:[0-9]+}/certificates',
                [PayrollAnnualSettlementAction::class, 'saveCertificates'],
            );
            // Ročně uplatňované položky (§ 38h odst. 6): nezdanitelné části, sleva
            // za exekuci a sleva na manžela. Celá sada za rok jedním PUT.
            $g->put(
                '/annual-settlements/{year:[0-9]{4}}/people/{employeeId:[0-9]+}/annual-claims',
                [PayrollAnnualSettlementAction::class, 'saveAnnualClaims'],
            );
            $g->post(
                '/annual-settlements/{year:[0-9]{4}}/people/{employeeId:[0-9]+}/settle',
                [PayrollAnnualSettlementAction::class, 'settle'],
            );
            $g->post(
                '/annual-settlements/{year:[0-9]{4}}/people/{employeeId:[0-9]+}/cancel',
                [PayrollAnnualSettlementAction::class, 'cancel'],
            );
            $g->post(
                '/runs/{runId:[0-9]+}/revisions/{revisionId:[0-9]+}/documents/monthly-bundle',
                [PayrollDocumentAction::class, 'generateBundle'],
            );
            // Dávková orchestrace rendererů nad schválenou revizí: vrací
            // zprávu o dokumentační úplnosti měsíce, ne jen vytvořená PDF.
            $g->post(
                '/runs/{runId:[0-9]+}/revisions/{revisionId:[0-9]+}/documents/batch',
                [PayrollDocumentAction::class, 'generateBatch'],
            );
            $g->get(
                '/documents/batches/{batchId:[0-9]+}',
                [PayrollDocumentAction::class, 'batchDetail'],
            );
            $g->get(
                '/documents/batches/{batchId:[0-9]+}/items',
                [PayrollDocumentAction::class, 'batchItems'],
            );
            $g->post(
                '/documents/batches/{batchId:[0-9]+}/run',
                [PayrollDocumentAction::class, 'runBatch'],
            );
            $g->post(
                '/documents/batches/{batchId:[0-9]+}/items/{itemId:[0-9]+}/retry',
                [PayrollDocumentAction::class, 'retryBatchItem'],
            );
            // Roční dokumenty (mzdový list, potvrzení o zdanitelných příjmech)
            // za celou firmu. Rozsahem je zdaňovací období, ne běh a revize —
            // proto vlastní fronta i vlastní routy.
            $g->post(
                '/documents/annual-batches/{kind:payroll-sheet|advance|withholding|annual-settlement}/{year:[0-9]{4}}',
                [PayrollAnnualDocumentBatchAction::class, 'enqueue'],
            );
            $g->get(
                '/documents/annual-batches/unresolved/{year:[0-9]{4}}',
                [PayrollAnnualDocumentBatchAction::class, 'unresolved'],
            );
            $g->get(
                '/documents/annual-batches/{batchId:[0-9]+}',
                [PayrollAnnualDocumentBatchAction::class, 'detail'],
            );
            $g->get(
                '/documents/annual-batches/{batchId:[0-9]+}/items',
                [PayrollAnnualDocumentBatchAction::class, 'items'],
            );
            $g->post(
                '/documents/annual-batches/{batchId:[0-9]+}/items/{itemId:[0-9]+}/retry',
                [PayrollAnnualDocumentBatchAction::class, 'retryItem'],
            );
            $g->get(
                '/employments/{id:[0-9]+}/documents/exit',
                [PayrollEmploymentExitDocumentAction::class, 'list'],
            );
            $g->post(
                '/employments/{id:[0-9]+}/documents/exit/{kind:employment-certificate|average-earnings-certificate|average-earnings-statement}',
                [PayrollEmploymentExitDocumentAction::class, 'generate'],
            );
            $g->get(
                '/employments/{id:[0-9]+}/documents/wage-statement',
                [PayrollWageStatementAction::class, 'list'],
            );
            $g->post(
                '/employments/{id:[0-9]+}/documents/wage-statement',
                [PayrollWageStatementAction::class, 'generate'],
            );
            $g->post(
                '/documents/{documentId:[0-9]+}/download-grant',
                [PayrollDocumentAction::class, 'grant'],
            );
            $g->get(
                '/documents/{documentId:[0-9]+}/download',
                [PayrollDocumentAction::class, 'download'],
            );
            $g->get(
                '/documents/{documentId:[0-9]+}/delivery-events',
                [PayrollDocumentAction::class, 'deliveryEvents'],
            );
            $g->post(
                '/documents/{documentId:[0-9]+}/delivery-events',
                [PayrollDocumentAction::class, 'recordDeliveryEvent'],
            );
            $g->get(
                '/documents/{documentId:[0-9]+}/secure-links',
                [PayrollDocumentDeliveryAction::class, 'list'],
            );
            $g->post(
                '/documents/{documentId:[0-9]+}/secure-links',
                [PayrollDocumentDeliveryAction::class, 'send'],
            );
            $g->delete(
                '/documents/{documentId:[0-9]+}/secure-links/{linkId:[0-9]+}',
                [PayrollDocumentDeliveryAction::class, 'revoke'],
            );
            $g->post(
                '/runs/{runId:[0-9]+}/revisions/{revisionId:[0-9]+}/documents/secure-links',
                [PayrollDocumentDeliveryAction::class, 'sendRevisionPayslips'],
            );
            $g->get('/people', [PayrollPeopleAction::class, 'list']);
            $g->post('/people', [PayrollPeopleAction::class, 'create']);
            $g->get('/people/{id:[0-9]+}', [PayrollPeopleAction::class, 'detail']);
            $g->delete('/people/{id:[0-9]+}', [PayrollPeopleAction::class, 'delete']);
            $g->post('/people/{id:[0-9]+}/employments', [PayrollEmploymentAction::class, 'create']);
            $g->delete('/employments/{id:[0-9]+}', [PayrollEmploymentAction::class, 'delete']);
            $g->get('/employments/remuneration-options', [PayrollEmploymentAction::class, 'remunerationOptions']);
            $g->get('/agreement-templates', [PayrollAgreementTemplateAction::class, 'list']);
            $g->post('/agreement-templates', [PayrollAgreementTemplateAction::class, 'create']);
            $g->put('/agreement-templates/{id:[0-9]+}', [PayrollAgreementTemplateAction::class, 'update']);
            $g->delete('/agreement-templates/{id:[0-9]+}', [PayrollAgreementTemplateAction::class, 'delete']);
            $g->get(
                '/jmhz/employment-evidence-options',
                [PayrollEmploymentAction::class, 'jmhzEvidenceOptions'],
            );
            $g->get(
                '/jmhz/municipalities',
                [PayrollEmploymentAction::class, 'jmhzMunicipalities'],
            );
            $g->get(
                '/jmhz/identities/{employmentId:[0-9]+}',
                [PayrollJmhzIdentityAction::class, 'show'],
            );
            $g->put(
                '/jmhz/identities/{employmentId:[0-9]+}',
                [PayrollJmhzIdentityAction::class, 'put'],
            );
            // Odkrytí plné hodnoty OIČ / ID PPV. POST kvůli povinnému důvodu
            // v těle a auditní stopě, ne kvůli zápisu do evidence.
            $g->post(
                '/jmhz/identities/{employmentId:[0-9]+}/reveal',
                [PayrollJmhzIdentityAction::class, 'reveal'],
            );
            // Našeptávač klasifikace zaměstnání ČSÚ — hledání běží na serveru,
            // do prohlížeče jde jen shoda (viz PayrollCzIscoAction).
            $g->get('/cz-isco', [PayrollCzIscoAction::class, 'search']);
            $g->put('/employments/{id:[0-9]+}/terms', [PayrollEmploymentAction::class, 'addTerms']);
            // PUT zakládá NOVOU verzi podmínek, PATCH opravuje tu platnou.
            // Dvě různé věci, dvě routy — ať se nedají splést jedním příznakem v těle.
            $g->patch(
                '/employments/{id:[0-9]+}/terms/current',
                [PayrollEmploymentAction::class, 'correctTerms'],
            );
            // Odložený příjem (JMHZ scénář 8) za skončený vztah a měsíc zúčtování.
            $g->get(
                '/employments/{id:[0-9]+}/deferred-income',
                [PayrollDeferredIncomeAction::class, 'list'],
            );
            $g->put(
                '/employments/{id:[0-9]+}/deferred-income/{period:[0-9]{4}-[0-9]{2}}',
                [PayrollDeferredIncomeAction::class, 'save'],
            );
            $g->delete(
                '/employments/{id:[0-9]+}/deferred-income/{period:[0-9]{4}-[0-9]{2}}',
                [PayrollDeferredIncomeAction::class, 'delete'],
            );
            $g->patch('/employments/{id:[0-9]+}/code', [PayrollEmploymentAction::class, 'rename']);
            $g->patch('/employments/{id:[0-9]+}/relation-type', [PayrollEmploymentAction::class, 'changeRelationType']);
            $g->post('/employments/{id:[0-9]+}/merge-into', [PayrollEmploymentAction::class, 'mergeInto']);
            $g->patch('/employments/{id:[0-9]+}/meal-entitlement-basis', [PayrollEmploymentAction::class, 'setMealEntitlementBasis']);
            $g->patch('/employments/{id:[0-9]+}/statutory-partner', [PayrollEmploymentAction::class, 'setStatutoryPartner']);
            $g->post('/employments/{id:[0-9]+}/start-confirmation', [PayrollEmploymentAction::class, 'confirmStart']);
            $g->post('/employments/{id:[0-9]+}/actual-start', [PayrollEmploymentAction::class, 'correctActualStart']);
            $g->post(
                '/employments/{id:[0-9]+}/transitions/{target:preregistered|active|suspended|ended|archived|no_show}',
                [PayrollEmploymentAction::class, 'transition'],
            );
            $g->put(
                '/employments/{id:[0-9]+}/checklist/{item_key:[a-z0-9_]+}',
                [PayrollEmploymentAction::class, 'checklist'],
            );
            $g->get('/people/{id:[0-9]+}/profile', [PayrollPersonProfileAction::class, 'get']);
            $g->put('/people/{id:[0-9]+}/profile', [PayrollPersonProfileAction::class, 'put']);
            $g->get(
                '/people/{id:[0-9]+}/dependants',
                [PayrollDependantAction::class, 'list'],
            );
            $g->post(
                '/people/{id:[0-9]+}/dependants',
                [PayrollDependantAction::class, 'create'],
            );
            $g->put(
                '/people/{id:[0-9]+}/dependants/{dependantId:[0-9]+}',
                [PayrollDependantAction::class, 'update'],
            );
            $g->post(
                '/people/{id:[0-9]+}/dependants/{dependantId:[0-9]+}/claims',
                [PayrollDependantAction::class, 'createClaim'],
            );
            $g->put(
                '/people/{id:[0-9]+}/dependants/{dependantId:[0-9]+}/claims/{claimId:[0-9]+}',
                [PayrollDependantAction::class, 'saveClaim'],
            );
            $g->put(
                '/people/{id:[0-9]+}/quick-edit',
                [PayrollPersonQuickEditAction::class, 'put'],
            );
            $g->post(
                '/people/{id:[0-9]+}/sensitive-reveal',
                [PayrollPersonSensitiveRevealAction::class, 'post'],
            );
            $g->get(
                '/people/{id:[0-9]+}/statutory-evidence',
                [PayrollPersonStatutoryEvidenceAction::class, 'show'],
            );
            $g->put(
                '/people/{id:[0-9]+}/statutory-evidence',
                [PayrollPersonStatutoryEvidenceAction::class, 'save'],
            );
            // První měsíc prohlášení poplatníka podle dne podpisu (§ 38k ZDP).
            $g->get(
                '/people/{id:[0-9]+}/statutory-evidence/tax-declaration-start',
                [PayrollPersonStatutoryEvidenceAction::class, 'taxDeclarationStart'],
            );
            // Sdělení zdravotní pojišťovny zaměstnancem a písemné potvrzení
            // zaměstnavatele (§ 12 písm. b) zákona č. 48/1997 Sb.).
            $g->get(
                '/people/{id:[0-9]+}/health-insurer-notices',
                [\MyInvoice\Action\Payroll\PayrollHealthInsurerNoticeAction::class, 'list'],
            );
            $g->put(
                '/people/{id:[0-9]+}/health-insurer-notices/{coverageId:[0-9]+}',
                [\MyInvoice\Action\Payroll\PayrollHealthInsurerNoticeAction::class, 'record'],
            );
            $g->get(
                '/people/{id:[0-9]+}/health-insurer-notices/{coverageId:[0-9]+}/confirmation',
                [\MyInvoice\Action\Payroll\PayrollHealthInsurerNoticeAction::class, 'confirmation'],
            );
            $g->post(
                '/statutory-evidence/bulk-defaults/preview',
                [PayrollStatutoryEvidenceBulkDefaultsAction::class, 'preview'],
            );
            $g->post(
                '/statutory-evidence/bulk-defaults/apply',
                [PayrollStatutoryEvidenceBulkDefaultsAction::class, 'apply'],
            );
            // Hromadné zadání zdravotní pojišťovny (hlášení JMHZ ji nenese).
            $g->post(
                '/statutory-evidence/health-insurer-bulk/preview',
                [\MyInvoice\Action\Payroll\PayrollHealthInsurerBulkAction::class, 'preview'],
            );
            $g->post(
                '/statutory-evidence/health-insurer-bulk/apply',
                [\MyInvoice\Action\Payroll\PayrollHealthInsurerBulkAction::class, 'apply'],
            );
            // Hromadný zápis podepsaných prohlášení poplatníka.
            $g->post(
                '/statutory-evidence/declaration-signed-bulk/preview',
                [\MyInvoice\Action\Payroll\PayrollTaxDeclarationBulkSignAction::class, 'preview'],
            );
            $g->post(
                '/statutory-evidence/declaration-signed-bulk/apply',
                [\MyInvoice\Action\Payroll\PayrollTaxDeclarationBulkSignAction::class, 'apply'],
            );
            $g->get(
                '/statutory-evidence/declaration-signature-dates',
                [\MyInvoice\Action\Payroll\PayrollTaxDeclarationSignatureDatesAction::class, 'preview'],
            );
            $g->post('/taxpayer-declarations/preview', [PayrollTaxpayerDeclarationAction::class, 'preview']);
            $g->post('/taxpayer-declarations/pdf', [PayrollTaxpayerDeclarationAction::class, 'pdf']);
            $g->post('/taxpayer-declarations/zip', [PayrollTaxpayerDeclarationAction::class, 'zip']);
            $g->post(
                '/statutory-evidence/declaration-signature-dates',
                [\MyInvoice\Action\Payroll\PayrollTaxDeclarationSignatureDatesAction::class, 'apply'],
            );
            // Hromadné doplnění místa výkonu práce (obec a stát pro JMHZ).
            $g->post(
                '/employments/workplace-bulk/preview',
                [\MyInvoice\Action\Payroll\PayrollEmploymentWorkplaceBulkFillAction::class, 'preview'],
            );
            $g->post(
                '/employments/workplace-bulk/apply',
                [\MyInvoice\Action\Payroll\PayrollEmploymentWorkplaceBulkFillAction::class, 'apply'],
            );
            // Hromadná úprava podmínek vybraných vztahů (sazba, pravděpodobný výdělek, CZ-ISCO…).
            $g->post(
                '/employments/terms-bulk/preview',
                [\MyInvoice\Action\Payroll\PayrollEmploymentTermsBulkEditAction::class, 'preview'],
            );
            $g->post(
                '/employments/terms-bulk/apply',
                [\MyInvoice\Action\Payroll\PayrollEmploymentTermsBulkEditAction::class, 'apply'],
            );
            // Hromadné ukončení skončených dohod a archivace dávno ukončených vztahů.
            $g->post(
                '/employments/bulk-closure/preview',
                [\MyInvoice\Action\Payroll\PayrollEmploymentBulkClosureAction::class, 'preview'],
            );
            $g->post(
                '/employments/bulk-closure/apply',
                [\MyInvoice\Action\Payroll\PayrollEmploymentBulkClosureAction::class, 'apply'],
            );
            $g->get(
                '/people/{id:[0-9]+}/foreign-permits',
                [PayrollForeignPermitAction::class, 'show'],
            );
            $g->post(
                '/people/{id:[0-9]+}/foreign-permits',
                [PayrollForeignPermitAction::class, 'create'],
            );
            // Personální spis: nahrané dokumenty a poznámky (vlastní úložiště mimo DMS).
            $g->get(
                '/people/{id:[0-9]+}/personnel-file',
                [\MyInvoice\Action\Payroll\PayrollPersonnelFileAction::class, 'show'],
            );
            $g->post(
                '/people/{id:[0-9]+}/personnel-file/documents',
                [\MyInvoice\Action\Payroll\PayrollPersonnelFileAction::class, 'upload'],
            );
            $g->put(
                '/people/{id:[0-9]+}/personnel-file/documents/{documentId:[0-9]+}',
                [\MyInvoice\Action\Payroll\PayrollPersonnelFileAction::class, 'updateDocument'],
            );
            $g->delete(
                '/people/{id:[0-9]+}/personnel-file/documents/{documentId:[0-9]+}',
                [\MyInvoice\Action\Payroll\PayrollPersonnelFileAction::class, 'deleteDocument'],
            );
            $g->get(
                '/people/{id:[0-9]+}/personnel-file/documents/{documentId:[0-9]+}/content',
                [\MyInvoice\Action\Payroll\PayrollPersonnelFileAction::class, 'content'],
            );
            $g->post(
                '/people/{id:[0-9]+}/personnel-file/notes',
                [\MyInvoice\Action\Payroll\PayrollPersonnelFileAction::class, 'createNote'],
            );
            $g->put(
                '/people/{id:[0-9]+}/personnel-file/notes/{noteId:[0-9]+}',
                [\MyInvoice\Action\Payroll\PayrollPersonnelFileAction::class, 'updateNote'],
            );
            $g->delete(
                '/people/{id:[0-9]+}/personnel-file/notes/{noteId:[0-9]+}',
                [\MyInvoice\Action\Payroll\PayrollPersonnelFileAction::class, 'deleteNote'],
            );
            $g->get(
                '/people/{id:[0-9]+}/taxable-income-requests',
                [\MyInvoice\Action\Payroll\PayrollTaxableIncomeConfirmationRequestAction::class, 'show'],
            );
            $g->post(
                '/people/{id:[0-9]+}/taxable-income-requests',
                [\MyInvoice\Action\Payroll\PayrollTaxableIncomeConfirmationRequestAction::class, 'save'],
            );            $g->get(
                '/people/{id:[0-9]+}/pension-requests',
                [\MyInvoice\Action\Payroll\PayrollPensionRequestAction::class, 'show'],
            );
            $g->post(
                '/people/{id:[0-9]+}/pension-requests',
                [\MyInvoice\Action\Payroll\PayrollPensionRequestAction::class, 'save'],
            );
            $g->get(
                '/people/{id:[0-9]+}/pension-requests/{requestId:[0-9]+}/certificate',
                [\MyInvoice\Action\Payroll\PayrollPensionRequestAction::class, 'certificate'],
            );
            $g->get(
                '/people/{id:[0-9]+}/statutory-openings',
                [PayrollOpeningBalanceAction::class, 'show'],
            );
            $g->put(
                '/people/{id:[0-9]+}/statutory-openings',
                [PayrollOpeningBalanceAction::class, 'save'],
            );
            $g->get(
                '/statutory-openings/import/template',
                [PayrollOpeningBalanceAction::class, 'importTemplate'],
            );
            $g->post(
                '/statutory-openings/import/preview',
                [PayrollOpeningBalanceAction::class, 'importPreview'],
            );
            $g->post(
                '/statutory-openings/import/apply',
                [PayrollOpeningBalanceAction::class, 'importApply'],
            );
            $g->post(
                '/people/{employeeId:[0-9]+}/accounts/{accountId:[0-9]+}/verify',
                [PayrollPaymentAction::class, 'verifyPersonAccount'],
            );
            $g->post(
                '/payout-rules/defaults/preview',
                [PayrollPayoutRulesAction::class, 'previewDefaultsBulk'],
            );
            $g->post(
                '/payout-rules/defaults/apply',
                [PayrollPayoutRulesAction::class, 'applyDefaultsBulk'],
            );
            $g->get(
                '/people/{employeeId:[0-9]+}/payout-rules',
                [PayrollPayoutRulesAction::class, 'list'],
            );
            $g->post(
                '/people/{employeeId:[0-9]+}/payout-rules',
                [PayrollPayoutRulesAction::class, 'create'],
            );
            $g->post(
                '/people/{employeeId:[0-9]+}/payout-rules/apply-defaults',
                [PayrollPayoutRulesAction::class, 'applyDefaults'],
            );
            $g->put(
                '/people/{employeeId:[0-9]+}/payout-rules/{ruleId:[0-9]+}',
                [PayrollPayoutRulesAction::class, 'update'],
            );
            $g->delete(
                '/people/{employeeId:[0-9]+}/payout-rules/{ruleId:[0-9]+}',
                [PayrollPayoutRulesAction::class, 'deactivate'],
            );
            $g->get(
                '/submissions/regzel/profile',
                [PayrollRegzelAction::class, 'profile'],
            );
            $g->put(
                '/submissions/regzel/profile',
                [PayrollRegzelAction::class, 'saveProfile'],
            );
            $g->post(
                '/submissions/regzel/prepare',
                [PayrollRegzelAction::class, 'prepare'],
            );
            $g->get(
                '/submissions/regzel/snapshots',
                [PayrollRegzelAction::class, 'snapshots'],
            );
            $g->get(
                '/submissions/regzel/snapshots/{id:[0-9]+}/xml',
                [PayrollRegzelAction::class, 'download'],
            );
            $g->get(
                '/submissions/overview',
                PayrollSubmissionOverviewAction::class,
            );
            // Ruční uzavření podání, na které úřad neodpoví. Zdravotní
            // pojišťovna na přehled o platbě pojistného nic strojově
            // čitelného neposílá, takže by povinnost zůstala navždy ve stavu
            // „čeká na výsledek". Brána je úzká — viz
            // PayrollSubmissionSettlementService.
            $g->post(
                '/submissions/{submissionId:[0-9]+}/settle',
                PayrollSubmissionSettlementAction::class,
            );
            // Hlášení podané na portálu úřadu. Vlastní adresa i vlastní brána:
            // aplikace ho nikdy neodeslala, takže na něj protokol nedorazí
            // a povinnost by jinak visela navždy. Zápis v historii výslovně
            // říká, že podal člověk jinudy.
            $g->post(
                '/submissions/{submissionId:[0-9]+}/filed-externally',
                [PayrollSubmissionSettlementAction::class, 'fileExternally'],
            );
            // Ruční potvrzení přijetí podle aplikace úřadu (JMHZ). Podání
            // přejde na přijaté, ale výrok člověka se drží zvlášť od protokolů
            // a pozdější ověřený protokol má přednost.
            $g->get(
                '/submissions/{submissionId:[0-9]+}/manual-acceptance',
                [\MyInvoice\Action\Payroll\PayrollSubmissionManualAcceptanceAction::class, 'show'],
            );
            $g->post(
                '/submissions/{submissionId:[0-9]+}/manual-acceptance',
                [\MyInvoice\Action\Payroll\PayrollSubmissionManualAcceptanceAction::class, 'accept'],
            );
            // Fronta odchozích podání: jedno místo pro všechno připravené
            // a neodeslané napříč agendami. Odesílá přes TYTÉŽ služby jako
            // původní tlačítka u jednotlivých agend — je to druhá cesta
            // k témuž, ne náhrada, takže `jmhz-transport`
            // i `registration-transport` zůstávají.
            $g->get(
                '/submissions/queue',
                [PayrollSubmissionQueueAction::class, 'list'],
            );
            $g->post(
                '/submissions/queue/{submissionId:[0-9]+}/dispatch',
                [PayrollSubmissionQueueAction::class, 'dispatch'],
            );
            // Zahození rozdělaného odeslání. Úřad zprávu převezme, ale zpracovat ji
            // odmítne (např. certifikát nezapsaný v registru podávajících u OSSZ);
            // odeslané pak nic není, ale podání uvízne ve stavu, ze kterého nevede
            // cesta zpět a povinnost je z aplikace trvale nepodatelná.
            $g->post(
                '/submissions/queue/{submissionId:[0-9]+}/abandon',
                [PayrollSubmissionQueueAction::class, 'abandon'],
            );
            // Zrušení zmrazeného, ale neodeslaného řádného měsíčního hlášení,
            // aby šlo po opravě mzdy připravit znovu z opravené revize.
            $g->post(
                '/submissions/queue/{submissionId:[0-9]+}/withdraw',
                \MyInvoice\Action\Payroll\PayrollUnsentSubmissionWithdrawAction::class,
            );
            // Potvrzení opakování u podání „možná doručeno": požadavek odešel,
            // odpověď nepřišla. Opakuje se až po dohledání protokolu a se
            // stejným GUID; samo potvrzení nic neodesílá.
            $g->post(
                '/submissions/queue/{submissionId:[0-9]+}/confirm-retry',
                [PayrollSubmissionQueueAction::class, 'confirmRetry'],
            );
            // Hromadné odeslání. Cesta je bez ID, protože předmětem je DÁVKA;
            // klient ji posílá po porcích, aby žádný požadavek neběžel minuty.
            $g->post(
                '/submissions/queue/dispatch',
                [PayrollSubmissionQueueAction::class, 'dispatchBatch'],
            );
            // Detekce hlásitelných změn za CELOU firmu. Metoda je POST, ne
            // GET: zakládá povinnosti s běžící osmidenní lhůtou, a to není
            // bezpečná operace, kterou by směl zopakovat prefetch prohlížeče.
            $g->post(
                '/submissions/queue/detect-changes',
                [PayrollSubmissionQueueAction::class, 'detectChanges'],
            );
            $g->get(
                '/submissions/monthly-checklist',
                PayrollMonthlyChecklistAction::class,
            );
            // Příprava jedné povinnosti přímo z přehledu. POST, protože
            // zakládá podání se zmrazeným artefaktem.
            $g->post(
                '/submissions/monthly-checklist/prepare',
                PayrollMonthlyChecklistPrepareAction::class,
            );
            $g->get('/deadlines', PayrollDeadlineOverviewAction::class);
            // Seskupený přehled termínů: skupiny s počty, stránka lidí skupiny
            // a hromadné odškrtnutí položek checklistu (POST, zapisuje).
            $g->get('/deadlines/groups', [\MyInvoice\Action\Payroll\PayrollDeadlineGroupsAction::class, 'groups']);
            $g->get('/deadlines/items', [\MyInvoice\Action\Payroll\PayrollDeadlineGroupsAction::class, 'items']);
            $g->post('/deadlines/checklist/complete', [\MyInvoice\Action\Payroll\PayrollDeadlineGroupsAction::class, 'completeChecklist']);
            $g->get('/operational-health', PayrollOperationalHealthAction::class);
            $g->get(
                '/operational-reconciliation',
                [PayrollOperationalReconciliationAction::class, 'get'],
            );
            $g->post(
                '/operational-reconciliation/sweep',
                [PayrollOperationalReconciliationAction::class, 'sweep'],
            );
            $g->get(
                '/operational-reconciliation/issues/{issueId:[0-9]+}',
                [PayrollOperationalReconciliationAction::class, 'detail'],
            );
            $g->get(
                '/submissions/statutory-obligations',
                [PayrollStatutoryObligationAction::class, 'overview'],
            );
            $g->post(
                '/submissions/statutory-obligations/evidence',
                [PayrollStatutoryObligationAction::class, 'record'],
            );
            $g->get(
                '/submissions/inbox',
                [PayrollSubmissionInboxAction::class, 'list'],
            );
            $g->post(
                '/submissions/inbox/{itemId:[0-9]+}/acknowledge',
                [PayrollSubmissionInboxAction::class, 'acknowledge'],
            );
            $g->post(
                '/submissions/inbox/{itemId:[0-9]+}/snooze',
                [PayrollSubmissionInboxAction::class, 'snooze'],
            );
            $g->get(
                '/submissions/jmhz-pvpoj/{revisionId:[0-9]+}/offices',
                [PayrollJmhzPvpojPreviewAction::class, 'offices'],
            );
            $g->get(
                '/submissions/jmhz-pvpoj/{revisionId:[0-9]+}',
                PayrollJmhzPvpojPreviewAction::class,
            );
            $g->get(
                '/submissions/jmhz-pvpoj/{revisionId:[0-9]+}/download',
                [PayrollJmhzPvpojPreviewAction::class, 'download'],
            );
            $g->get(
                '/submissions/jmhz-ordinary-evidence/{revisionId:[0-9]+}',
                [PayrollJmhzOrdinaryEvidenceAction::class, 'get'],
            );
            $g->post(
                '/submissions/jmhz-ordinary-evidence/{revisionId:[0-9]+}/{employmentId:[0-9]+}',
                [PayrollJmhzOrdinaryEvidenceAction::class, 'confirm'],
            );
            $g->get(
                '/submissions/jmhz-employer-annual-evidence/{reportYear:[0-9]{4}}',
                [PayrollJmhzEmployerAnnualEvidenceAction::class, 'get'],
            );
            $g->post(
                '/submissions/jmhz-employer-annual-evidence/{reportYear:[0-9]{4}}',
                [PayrollJmhzEmployerAnnualEvidenceAction::class, 'save'],
            );
            $g->post(
                '/submissions/jmhz-preparation/{revisionId:[0-9]+}',
                PayrollJmhzPreparationAction::class,
            );
            $g->get(
                '/submissions/jmhz-xml-dry-run/{preparationId:[0-9]+}',
                PayrollJmhzXmlDryRunAction::class,
            );
            $g->post(
                '/submissions/jmhz-freeze/{preparationId:[0-9]+}',
                PayrollJmhzSubmissionFreezeAction::class,
            );
            // Odložení vztahu z řádného hlášení a jeho doplnění opravou.
            $g->get(
                '/submissions/jmhz-deferrals',
                [PayrollJmhzDeferralAction::class, 'list'],
            );
            $g->post(
                '/submissions/jmhz-deferrals',
                [PayrollJmhzDeferralAction::class, 'create'],
            );
            $g->post(
                '/submissions/jmhz-deferrals/bulk',
                [PayrollJmhzDeferralAction::class, 'createMany'],
            );
            $g->post(
                '/submissions/jmhz-deferrals/carry-over',
                [PayrollJmhzDeferralAction::class, 'carryOver'],
            );
            $g->post(
                '/submissions/jmhz-deferrals/complete-all',
                [PayrollJmhzDeferralAction::class, 'completeAll'],
            );
            $g->post(
                '/submissions/jmhz-deferrals/{id:[0-9]+}/revoke',
                [PayrollJmhzDeferralAction::class, 'revoke'],
            );
            $g->post(
                '/submissions/jmhz-deferrals/{id:[0-9]+}/complete',
                [PayrollJmhzDeferralAction::class, 'complete'],
            );
            // Evidenční list důchodového pojištění. Vlastní zákonná povinnost
            // s vlastní lhůtou; `prepare` končí ve stavu `prepared`, odeslání
            // spouští člověk.
            $g->get(
                '/submissions/eldp',
                [PayrollEldpAction::class, 'get'],
            );
            $g->get(
                '/submissions/eldp/copy',
                [PayrollEldpAction::class, 'copy'],
            );
            $g->post(
                '/submissions/eldp',
                [PayrollEldpAction::class, 'prepare'],
            );
            $g->post(
                '/submissions/eldp/{statementId:[0-9]+}/manual-completion',
                [PayrollEldpAction::class, 'complete'],
            );
            // Přihlášení pracovního vztahu u ČSSZ. Cesta nenese kód formuláře:
            // PREZEC vs. REGZEC rozhoduje resolver z faktů, ne volající.
            $g->get(
                '/submissions/registration/{employmentId:[0-9]+}',
                [PayrollRegistrationAction::class, 'preview'],
            );
            $g->post(
                '/submissions/registration/{employmentId:[0-9]+}',
                [PayrollRegistrationAction::class, 'prepare'],
            );
            $g->get(
                '/submissions/registration/{employmentId:[0-9]+}/current',
                [PayrollRegistrationAction::class, 'current'],
            );
            $g->get(
                '/submissions/registration/{employmentId:[0-9]+}/a1-profile',
                [PayrollRegistrationAction::class, 'a1Profile'],
            );
            $g->put(
                '/submissions/registration/{employmentId:[0-9]+}/a1-profile',
                [PayrollRegistrationAction::class, 'saveA1Profile'],
            );
            $g->post(
                '/submissions/registration/{employmentId:[0-9]+}/a1-profile/check',
                [PayrollRegistrationAction::class, 'checkA1Profile'],
            );
            // Opačný směr než „Vyplnit znovu podle karty": hodnota
            // z formuláře se zapíše zpátky do evidence osoby a vztahu.
            // Právo je proto `payroll.person.write`, ne `payroll.submissions`.
            $g->post(
                '/submissions/registration/{employmentId:[0-9]+}/a1-profile/master-data',
                [PayrollRegistrationAction::class, 'writeA1MasterData'],
            );
            $g->get(
                '/submissions/registration/{employmentId:[0-9]+}/events',
                [PayrollRegistrationAction::class, 'events'],
            );
            $g->get(
                '/submissions/registration/{employmentId:[0-9]+}/a2-evidence-candidates',
                [PayrollRegistrationAction::class, 'a2EvidenceCandidates'],
            );
            $g->post(
                '/submissions/registration/{employmentId:[0-9]+}/events',
                [PayrollRegistrationAction::class, 'approveEvent'],
            );
            // Detekce změn hlásitelných do registru pojištěnců. Metoda je POST,
            // ne GET: přepočet zakládá návrhy povinností s běžící osmidenní
            // lhůtou, a to není bezpečná operace, kterou by směl zopakovat
            // prefetch prohlížeče.
            $g->post(
                '/submissions/registration/{employmentId:[0-9]+}/changes',
                [PayrollRegistrationAction::class, 'changeDetection'],
            );
            $g->post(
                '/submissions/registration/{employmentId:[0-9]+}/changes/{proposalId:[0-9]+}/file',
                [PayrollRegistrationAction::class, 'fileChange'],
            );
            $g->post(
                '/submissions/registration/{employmentId:[0-9]+}/changes/{proposalId:[0-9]+}/dismiss',
                [PayrollRegistrationAction::class, 'dismissChange'],
            );
            // Dohlášení údajů zaměstnanců přihlášených dřív přes ONZ (A3).
            $g->get(
                '/submissions/registration-completion',
                [\MyInvoice\Action\Payroll\PayrollRegistrationCompletionAction::class, 'candidates'],
            );
            $g->post(
                '/submissions/registration-completion',
                [\MyInvoice\Action\Payroll\PayrollRegistrationCompletionAction::class, 'complete'],
            );
            // Hromadná příprava přihlášek zaměstnanců (A1).
            $g->get(
                '/submissions/registration-a1',
                [\MyInvoice\Action\Payroll\PayrollRegistrationA1BatchAction::class, 'candidates'],
            );
            $g->post(
                '/submissions/registration-a1',
                [\MyInvoice\Action\Payroll\PayrollRegistrationA1BatchAction::class, 'prepare'],
            );
            $g->post(
                '/submissions/registration-a1/defaults',
                [\MyInvoice\Action\Payroll\PayrollRegistrationA1BatchAction::class, 'defaults'],
            );
            $g->post(
                '/submissions/registration-transport/{submissionId:[0-9]+}',
                [PayrollRegistrationTransportAction::class, 'send'],
            );
            $g->get(
                '/submissions/registration-transport/{submissionId:[0-9]+}',
                [PayrollRegistrationTransportAction::class, 'status'],
            );
            $g->post(
                '/submissions/registration-transport/{attemptId:[0-9]+}/poll',
                [PayrollRegistrationTransportAction::class, 'poll'],
            );
            $g->post(
                '/submissions/registration-transport/{attemptId:[0-9]+}/close',
                [PayrollRegistrationTransportAction::class, 'close'],
            );
            // NEMPRI, HZUPN a OZUSPOJ přes VREP (CSSZSubmClasses.pdf).
            $g->post(
                '/submissions/cssz-form-transport/{submissionId:[0-9]+}',
                [\MyInvoice\Action\Payroll\PayrollCsszFormTransportAction::class, 'send'],
            );
            $g->get(
                '/submissions/cssz-form-transport/{submissionId:[0-9]+}',
                [\MyInvoice\Action\Payroll\PayrollCsszFormTransportAction::class, 'status'],
            );
            $g->post(
                '/submissions/cssz-form-transport/{attemptId:[0-9]+}/poll',
                [\MyInvoice\Action\Payroll\PayrollCsszFormTransportAction::class, 'poll'],
            );
            $g->post(
                '/submissions/cssz-form-transport/{attemptId:[0-9]+}/close',
                [\MyInvoice\Action\Payroll\PayrollCsszFormTransportAction::class, 'close'],
            );
            // Případy dávek nemocenského pojištění (NEMPRI, HZUPN).
            // Dvě podání s vlastními lhůtami podle § 97 zák. č. 187/2006 Sb.
            // Případ žije i bez podání — lhůta podle odst. 2 běží od 15. dne
            // trvání neschopnosti bez ohledu na to, jestli si toho někdo všiml.
            $g->get(
                '/submissions/sickness-cases',
                [PayrollSicknessCaseAction::class, 'list'],
            );
            $g->post(
                '/submissions/sickness-cases',
                [PayrollSicknessCaseAction::class, 'create'],
            );
            $g->put(
                '/submissions/sickness-cases/{caseId:[0-9]+}',
                [PayrollSicknessCaseAction::class, 'update'],
            );
            $g->get(
                '/submissions/sickness-cases/{caseId:[0-9]+}/preview',
                [PayrollSicknessCaseAction::class, 'preview'],
            );
            $g->post(
                '/submissions/sickness-cases/{caseId:[0-9]+}/prepare',
                [PayrollSicknessCaseAction::class, 'prepare'],
            );
            $g->post(
                '/submissions/sickness-cases/{caseId:[0-9]+}/receipt',
                [PayrollSicknessCaseAction::class, 'receipt'],
            );
            // Odeslání datovou schránkou visí na PŘÍPADU, ne na obrazovce
            // „Stav odeslání": ta patří kanálu VREP/APEP, kterým NEMPRI ani
            // HZUPN odeslat nejde. Endpoint jen ZAŘADÍ podání do obecné fronty;
            // dál se pokračuje `/api/submissions/outbox/{id}/…`, aby doručenka
            // a rozhodný den doručení měly jedinou evidenci.
            $g->post(
                '/submissions/sickness-cases/{caseId:[0-9]+}/dispatch',
                [PayrollSicknessCaseAction::class, 'dispatch'],
            );
            // Oznámení záměru uplatňovat slevu na pojistném (OZUSPOJ).
            // Vlastní podání s vlastní lhůtou: sleva podle § 7a bez doručeného
            // záměru nenáleží, i když se v měsíčním hlášení vykáže.
            $g->get(
                '/submissions/discount-intents',
                [PayrollDiscountIntentAction::class, 'list'],
            );
            $g->post(
                '/submissions/discount-intents',
                [PayrollDiscountIntentAction::class, 'create'],
            );
            $g->get(
                '/submissions/discount-intents/{intentId:[0-9]+}/preview',
                [PayrollDiscountIntentAction::class, 'preview'],
            );
            $g->post(
                '/submissions/discount-intents/{intentId:[0-9]+}/prepare',
                [PayrollDiscountIntentAction::class, 'prepare'],
            );
            $g->post(
                '/submissions/discount-intents/{intentId:[0-9]+}/end',
                [PayrollDiscountIntentAction::class, 'end'],
            );
            $g->post(
                '/submissions/discount-intents/{intentId:[0-9]+}/receipt',
                [PayrollDiscountIntentAction::class, 'receipt'],
            );
            $g->post(
                '/submissions/discount-intents/{intentId:[0-9]+}/employee-informed',
                [PayrollDiscountIntentAction::class, 'employeeInformed'],
            );
            $g->get(
                '/submissions/signing-profile',
                [PayrollJmhzSigningProfileAction::class, 'show'],
            );
            $g->put(
                '/submissions/signing-profile',
                [PayrollJmhzSigningProfileAction::class, 'save'],
            );
            $g->delete(
                '/submissions/signing-profile',
                [PayrollJmhzSigningProfileAction::class, 'delete'],
            );
            $g->post(
                '/submissions/{submissionId:[0-9]+}/jmhz-transport',
                [PayrollJmhzTransportAction::class, 'send'],
            );
            $g->get(
                '/submissions/jmhz-transport',
                [PayrollJmhzTransportAction::class, 'history'],
            );
            $g->get(
                '/submissions/jmhz-transport/{attemptId:[0-9]+}',
                [PayrollJmhzTransportAction::class, 'poll'],
            );
            $g->get(
                '/submissions/jmhz-transport/{attemptId:[0-9]+}/protocol',
                [PayrollJmhzTransportAction::class, 'protocol'],
            );
            $g->post(
                '/submissions/jmhz-transport/{attemptId:[0-9]+}/close',
                [PayrollJmhzTransportAction::class, 'close'],
            );
            // Znovu ověření protokolu, který se uložil jako neověřený. Vede
            // přes tentýž verifier i import jako dotažení stavu.
            $g->post(
                '/submissions/{submissionId:[0-9]+}/jmhz-protocol-reverify',
                [PayrollJmhzTransportAction::class, 'reverifyProtocol'],
            );
            // Trvalé smazání pokusu z historie. Běžná cesta ven je zahození
            // (`/submissions/queue/{id}/abandon`), kde pokus zůstane i s odpovědí
            // úřadu; tohle je pro záznam, který nic nedokládá a jen mate.
            $g->delete(
                '/submissions/jmhz-transport/{attemptId:[0-9]+}',
                [PayrollJmhzTransportAction::class, 'delete'],
            );
            // Datová schránka je druhý rovnocenný kanál JMHZ vedle VREP, ne
            // náhradní cesta — ČSSZ pro JMHZ zřídila vlastní schránku iie254d.
            // `jmhz-isds` jen ZAŘADÍ podání do fronty a vrátí hotovou zprávu;
            // odesílá se dál obecnou cestou `/api/submissions/outbox/{id}/…`,
            // aby doručenka a rozhodný den doručení měly jedinou evidenci.
            $g->get(
                '/submissions/jmhz-isds/recipients',
                [PayrollJmhzIsdsAction::class, 'recipients'],
            );
            $g->get(
                '/submissions/jmhz-isds/match-response',
                [PayrollJmhzIsdsAction::class, 'matchResponse'],
            );
            $g->post(
                '/submissions/{submissionId:[0-9]+}/jmhz-isds',
                [PayrollJmhzIsdsAction::class, 'enqueue'],
            );
            // Storno ruší za období všechno, oprava jen vyjmenované vztahy —
            // rozdíl musí být vidět i v adrese, ne až v těle požadavku.
            $g->post(
                '/submissions/{submissionId:[0-9]+}/jmhz-cancel',
                [PayrollJmhzCorrectionAction::class, 'cancel'],
            );
            $g->get(
                '/submissions/{submissionId:[0-9]+}/jmhz-cancel-components',
                [PayrollJmhzCorrectionAction::class, 'components'],
            );
            $g->post(
                '/submissions/{submissionId:[0-9]+}/jmhz-cancel-components',
                [PayrollJmhzCorrectionAction::class, 'cancelComponents'],
            );
            $g->get(
                '/submissions/{submissionId:[0-9]+}/jmhz-content-correction-preparations',
                [PayrollJmhzCorrectionAction::class, 'contentCorrectionPreparations'],
            );
            $g->get(
                '/submissions/{submissionId:[0-9]+}/jmhz-content-correction',
                [PayrollJmhzCorrectionAction::class, 'contentCorrection'],
            );
            $g->post(
                '/submissions/{submissionId:[0-9]+}/jmhz-content-correction',
                [PayrollJmhzCorrectionAction::class, 'freezeContentCorrection'],
            );
            $g->get(
                '/submissions/jmhz-post20/{employmentId:[0-9]+}',
                PayrollJmhzPost20Action::class,
            );
            $g->get(
                '/submissions/{submissionId:[0-9]+}/jmhz-zero-amendment',
                [PayrollJmhzCorrectionAction::class, 'zeroAmendmentCandidates'],
            );
            $g->post(
                '/submissions/{submissionId:[0-9]+}/jmhz-zero-amendment',
                [PayrollJmhzCorrectionAction::class, 'freezeZeroAmendment'],
            );
            $g->get(
                '/submissions/jmhz-protocol-import',
                [PayrollJmhzProtocolImportAction::class, 'history'],
            );
            $g->post(
                '/submissions/jmhz-protocol-import',
                [PayrollJmhzProtocolImportAction::class, 'import'],
            );
            $g->get(
                '/submissions/jmhz-protocol-import/{id:[0-9]+}/errors',
                [PayrollJmhzProtocolImportAction::class, 'errors'],
            );
            // Podání předchozím programem (PAMICA, nahrané XML hlášení).
            $g->get(
                '/submissions/jmhz-external',
                [PayrollJmhzExternalSubmissionAction::class, 'list'],
            );
            $g->get(
                '/submissions/jmhz-external/{id:[0-9]+}',
                [PayrollJmhzExternalSubmissionAction::class, 'detail'],
            );
            $g->delete(
                '/submissions/jmhz-external/{id:[0-9]+}',
                [PayrollJmhzExternalSubmissionAction::class, 'delete'],
            );
            // Potvrzení, že řádné hlášení převzatého měsíce podal předchozí program.
            $g->post(
                '/submissions/jmhz-external/attestations',
                [PayrollJmhzExternalSubmissionAction::class, 'attest'],
            );
            $g->delete(
                '/submissions/jmhz-external/attestations/{id:[0-9]+}',
                [PayrollJmhzExternalSubmissionAction::class, 'revokeAttestation'],
            );
            $g->get(
                '/submissions/jmhz-external-roots',
                [PayrollJmhzExternalRootAction::class, 'list'],
            );
            $g->get(
                '/submissions/jmhz-external-roots/candidates',
                [PayrollJmhzExternalRootAction::class, 'candidates'],
            );
            $g->post(
                '/submissions/jmhz-external-roots',
                [PayrollJmhzExternalRootAction::class, 'attach'],
            );
            $g->get(
                '/submissions/{submissionId:[0-9]+}',
                PayrollSubmissionDetailAction::class,
            );
            $g->post(
                '/submissions/{submissionId:[0-9]+}/artifacts/{artifactId:[0-9]+}/download-grant',
                [PayrollSubmissionArtifactDownloadAction::class, 'grant'],
            );
            $g->get(
                '/submissions/{submissionId:[0-9]+}/artifacts/{artifactId:[0-9]+}/download',
                [PayrollSubmissionArtifactDownloadAction::class, 'download'],
            );
            $g->get(
                '/submissions/health-overviews/{revisionId:[0-9]+}',
                [PayrollHealthInsuranceOverviewAction::class, 'index'],
            );
            $g->get(
                '/submissions/health-overviews/{revisionId:[0-9]+}/{insurerCode:[0-9]{3}}/download',
                [PayrollHealthInsuranceOverviewAction::class, 'download'],
            );
            $g->get(
                '/submissions/health-notifications/capability',
                [PayrollHealthNotificationAction::class, 'capability'],
            );
            $g->put(
                '/submissions/health-notifications/insurers/{insurerCode:[0-9]{3}}/isds-format',
                [PayrollHealthNotificationAction::class, 'saveIsdsFormat'],
            );
            // Přehled za období musí stát PŘED variantou s ID vztahu —
            // jinak by ji router považoval za neúplnou adresu detailu.
            $g->get(
                '/submissions/health-notifications/duties',
                [PayrollHealthNotificationAction::class, 'periodDuties'],
            );
            $g->post(
                '/submissions/health-notifications/duties/obligations',
                [PayrollHealthNotificationAction::class, 'registerPeriodObligations'],
            );
            $g->get(
                '/submissions/health-notifications/duties/{employmentId:[0-9]+}',
                [PayrollHealthNotificationAction::class, 'duties'],
            );
            $g->post(
                '/submissions/health-notifications/duties/{employmentId:[0-9]+}/obligations',
                [PayrollHealthNotificationAction::class, 'registerObligations'],
            );
            $g->post(
                '/submissions/health-notifications/payment-overview/{revisionId:[0-9]+}/{insurerCode:[0-9]{3}}/prepare',
                [PayrollHealthNotificationAction::class, 'preparePaymentOverview'],
            );
            $g->post(
                '/submissions/health-notifications/bulk/{period:[0-9]{4}-[0-9]{2}}/{insurerCode:[0-9]{3}}/prepare',
                [PayrollHealthNotificationAction::class, 'prepareBulkNotification'],
            );
            $g->get(
                '/submissions/health-notifications/bulk/{period:[0-9]{4}-[0-9]{2}}/{insurerCode:[0-9]{3}}/download',
                [PayrollHealthNotificationAction::class, 'downloadBulkNotification'],
            );
            $g->post(
                '/submissions/{submissionId:[0-9]+}/health-isds/{insurerCode:[0-9]{3}}',
                [PayrollHealthInsuranceIsdsAction::class, 'enqueue'],
            );
            $g->get('/time/month', [PayrollTimeAction::class, 'month']);
            $g->get('/time/history', [PayrollTimeAction::class, 'history']);
            $g->get('/time/calendars/{employmentId:[0-9]+}/draft', [PayrollTimeAction::class, 'calendarDraft']);
            $g->put('/time/calendars/{employmentId:[0-9]+}', [PayrollTimeAction::class, 'calendar']);
            $g->post('/time/shifts', [PayrollTimeAction::class, 'shift']);
            $g->post('/time/months/{period:[0-9]{4}-[0-9]{2}}/unpublish-shifts', [PayrollTimeAction::class, 'unpublishShifts']);
            $g->post('/time/entries', [PayrollTimeAction::class, 'entry']);
            $g->post('/time/entries/batch', [PayrollTimeAction::class, 'entryBatch']);
            $g->post('/time/{kind:shifts|entries}/{id:[0-9]+}/cancel', [PayrollTimeAction::class, 'cancel']);
            $g->post('/time/overtime-consents', [PayrollTimeAction::class, 'overtimeConsent']);
            $g->post('/time/overtime-protections', [PayrollTimeAction::class, 'overtimeProtection']);
            $g->post(
                '/time/overtime-compensations',
                [PayrollTimeAction::class, 'overtimeCompensation'],
            );
            $g->get(
                '/time/overtime-averaging-periods',
                [PayrollTimeAction::class, 'overtimeAveragingPeriods'],
            );
            $g->post(
                '/time/overtime-averaging-periods',
                [PayrollTimeAction::class, 'overtimeAveragingPeriod'],
            );
            $g->get('/time/imports/template', [PayrollTimeAction::class, 'importTemplate']);
            $g->post('/time/imports/preview', [PayrollTimeAction::class, 'previewImport']);
            $g->post('/time/imports', [PayrollTimeAction::class, 'import']);
            $g->post('/time/months/{period:[0-9]{4}-[0-9]{2}}/approve', [PayrollTimeAction::class, 'approve']);
            $g->post('/time/months/{period:[0-9]{4}-[0-9]{2}}/manual-summary', [PayrollTimeAction::class, 'saveManualSummary']);
            $g->map(['GET', 'POST'], '/time/months/{period:[0-9]{4}-[0-9]{2}}/imported-hours/{employmentId:[0-9]+}/convert', PayrollImportedHoursAction::class);
            $g->post('/time/months/{period:[0-9]{4}-[0-9]{2}}/work-source', [PayrollTimeAction::class, 'restoreEntries']);
            $g->post('/time/months/{period:[0-9]{4}-[0-9]{2}}/switch-to-entries', [PayrollTimeAction::class, 'switchToEntries']);
            $g->post('/time/months/{period:[0-9]{4}-[0-9]{2}}/reopen', [PayrollTimeAction::class, 'reopen']);
            $g->get('/settings/activation', [PayrollActivationAction::class, 'get']);
            $g->put('/settings/activation', [PayrollActivationAction::class, 'put']);
            $g->post('/settings/activation/advance-start', [PayrollActivationAction::class, 'advanceStart']);
            $g->get('/settings/account-options', PayrollAccountOptionsAction::class);
            $g->get('/settings/employer', [PayrollEmployerSettingsAction::class, 'get']);
            $g->get('/onboarding-defaults', [PayrollEmployerSettingsAction::class, 'onboardingDefaults']);
            $g->put('/settings/employer', [PayrollEmployerSettingsAction::class, 'put']);
            // Návrh předkontací z převzatého zaúčtování (PAM-16). Potvrzení jde
            // dovnitř přes tutéž cestu jako `/settings/employer`, jen s účty,
            // které účetní vybrala.
            // Jen příznaky „je co převzatého": Importy podle nich schovají celou
            // agendu přechodu firmě, která mzdy od začátku počítá tady.
            $g->get('/migration/state', [PayrollMigrationStateAction::class, 'show']);
            $g->get('/migration/posting-map', [PayrollPostingMapAction::class, 'show']);
            $g->post('/migration/posting-map/confirm', [PayrollPostingMapAction::class, 'confirm']);
            $g->get('/settings/offices/{officeId:[0-9]+}/registrations', [PayrollOfficeRegistrationAction::class, 'list']);
            $g->post('/settings/offices/{officeId:[0-9]+}/registrations', [PayrollOfficeRegistrationAction::class, 'create']);
            // Vzít zpět špatně datovanou registraci; pustí jen tu poslední.
            $g->delete('/settings/offices/{officeId:[0-9]+}/registrations/{registrationId:[0-9]+}', [PayrollOfficeRegistrationAction::class, 'delete']);
            $g->get('/settings/accident-insurance-rates', [PayrollAccidentInsuranceRateAction::class, 'list']);
            $g->post('/settings/accident-insurance-rates', [PayrollAccidentInsuranceRateAction::class, 'create']);
            $g->get('/settings/accident-insurance-rate-schedule', [PayrollAccidentInsuranceRateAction::class, 'schedule']);
            $g->get('/settings/policies', [PayrollEmployerPolicyAction::class, 'list']);
            $g->post('/settings/policies', [PayrollEmployerPolicyAction::class, 'create']);
            $g->get('/settings/policies/{id:[0-9]+}', [PayrollEmployerPolicyAction::class, 'detail']);
            $g->put('/settings/policies/{id:[0-9]+}', [PayrollEmployerPolicyAction::class, 'update']);
            // Smazat jde jen verze, podle které se ještě nic nespočítalo.
            $g->delete('/settings/policies/{id:[0-9]+}', [PayrollEmployerPolicyAction::class, 'delete']);
            $g->get('/setup-check', [PayrollEmployerPolicyAction::class, 'setupCheck']);
            $g->get('/settings/institution-accounts', [PayrollInstitutionAccountsAction::class, 'list']);
            $g->post('/settings/institution-accounts', [PayrollInstitutionAccountsAction::class, 'create']);
            $g->get('/settings/institution-accounts/{id:[0-9]+}', [PayrollInstitutionAccountsAction::class, 'detail']);
            $g->put('/settings/institution-accounts/{id:[0-9]+}', [PayrollInstitutionAccountsAction::class, 'update']);
            // Duplicitní nebo omylem založený účet, ze kterého se nikdy neplatilo.
            $g->delete('/settings/institution-accounts/{id:[0-9]+}', [PayrollInstitutionAccountsAction::class, 'delete']);
            $g->get('/settings/dimensions', [PayrollDimensionAction::class, 'list']);
            $g->post('/settings/dimensions', [PayrollDimensionAction::class, 'create']);
            $g->get('/settings/dimensions/company-values', [PayrollDimensionAction::class, 'companyValues']);
            $g->get('/settings/dimensions/{id:[0-9]+}', [PayrollDimensionAction::class, 'detail']);
            $g->put('/settings/dimensions/{id:[0-9]+}', [PayrollDimensionAction::class, 'update']);
            $g->delete('/settings/dimensions/{id:[0-9]+}', [PayrollDimensionAction::class, 'delete']);
            // Rozcestník karty zaměstnance — kolik toho na vztahu visí v navazujících
            // agendách. Agendy si akce filtruje podle oprávnění volajícího sama.
            $g->get(
                '/employments/{id:[0-9]+}/agenda-summary',
                [PayrollEmploymentAgendaSummaryAction::class, 'show'],
            );
            // Sjednané zásady zákonných příplatků § 114 až § 118 ZP. Bez nich
            // nešel schválit měsíc s prací o svátku ani ve ztíženém prostředí:
            // materializace příplatků je fail-closed a sjednat se to dosud
            // nedalo nikde.
            // Skončení vztahu: jediný zdroj důvodu skončení (A2, potvrzení pro
            // Úřad práce, odstupné), vyrovnání dovolené a úmrtí (§ 328 ZP).
            $g->get('/employments/{id:[0-9]+}/termination', [PayrollEmploymentTerminationAction::class, 'show']);
            $g->put('/employments/{id:[0-9]+}/termination', [PayrollEmploymentTerminationAction::class, 'save']);
            $g->post('/employments/{id:[0-9]+}/termination/leave-settlement', [PayrollEmploymentTerminationAction::class, 'settleLeave']);
            $g->post('/employments/{id:[0-9]+}/termination/leave-settlement/reverse', [PayrollEmploymentTerminationAction::class, 'reverseLeave']);
            $g->post('/employments/{id:[0-9]+}/termination/severance-input', [PayrollEmploymentTerminationAction::class, 'createSeverance']);
            $g->post('/employments/{id:[0-9]+}/termination/work-injury-compensation', [PayrollEmploymentTerminationAction::class, 'createWorkInjuryCompensation']);
            $g->post('/employments/{id:[0-9]+}/termination/survivors', [PayrollEmploymentTerminationAction::class, 'addSurvivor']);
            $g->delete('/employments/{id:[0-9]+}/termination/survivors/{survivorId:[0-9]+}', [PayrollEmploymentTerminationAction::class, 'removeSurvivor']);
            $g->post('/employments/{id:[0-9]+}/termination/death-tax-assessment', [PayrollEmploymentTerminationAction::class, 'assessDeathTax']);
            $g->get('/employments/{id:[0-9]+}/hourly-evidence', [PayrollHourlyEvidenceAction::class, 'show']);
            $g->post('/employments/{id:[0-9]+}/hourly-evidence', [PayrollHourlyEvidenceAction::class, 'save']);
            $g->get(
                '/employments/{id:[0-9]+}/surcharge-policies',
                [PayrollEmploymentSurchargePolicyAction::class, 'list'],
            );
            $g->post(
                '/employments/{id:[0-9]+}/surcharge-policies',
                [PayrollEmploymentSurchargePolicyAction::class, 'create'],
            );
            // Oprava překlepu v OTEVŘENÉ verzi a ukončení její platnosti.
            // Uzavřenou ani překrytou verzi tyhle routy nepustí — mzdy spočítané
            // podle ní na ni dál ukazují.
            $g->put(
                '/employments/{id:[0-9]+}/surcharge-policies/{policyId:[0-9]+}',
                [PayrollEmploymentSurchargePolicyAction::class, 'update'],
            );
            $g->post(
                '/employments/{id:[0-9]+}/surcharge-policies/{policyId:[0-9]+}/close',
                [PayrollEmploymentSurchargePolicyAction::class, 'close'],
            );
            // Posun začátku verze, podle které se ještě nepočítalo; hranice
            // s předchozí verzí se posune s ním.
            $g->post(
                '/employments/{id:[0-9]+}/surcharge-policies/{policyId:[0-9]+}/valid-from',
                [PayrollEmploymentSurchargePolicyAction::class, 'moveStart'],
            );
            $g->get('/employments/{id:[0-9]+}/dimensions', [PayrollEmploymentDimensionAction::class, 'list']);
            $g->post('/employments/{id:[0-9]+}/dimensions', [PayrollEmploymentDimensionAction::class, 'create']);
            // Procentní rozpad vztahu na víc hodnot jednoho typu (70 / 30) — celý
            // najednou, protože součet 100 % musí platit i uprostřed uložení.
            $g->post('/employments/{id:[0-9]+}/dimension-splits', [PayrollEmploymentDimensionAction::class, 'split']);
            $g->put(
                '/employments/{id:[0-9]+}/dimensions/{assignmentId:[0-9]+}',
                [PayrollEmploymentDimensionAction::class, 'update'],
            );
            $g->get('/time/context', [PayrollAbsenceAction::class, 'context']);
            $g->get('/time/absences', [PayrollAbsenceAction::class, 'list']);
            $g->post('/time/absences', [PayrollAbsenceAction::class, 'create']);
            $g->post('/time/absences/batch-approval/preview', [PayrollAbsenceAction::class, 'previewBatchApproval']);
            $g->post('/time/absences/batch-approval', [PayrollAbsenceAction::class, 'batchApproval']);
            $g->post('/time/absences/sickness-window-carried/batch', [PayrollAbsenceAction::class, 'batchSicknessWindow']);
            $g->post('/time/absences/{id:[0-9]+}/decision', [PayrollAbsenceAction::class, 'decision']);
            $g->post('/time/absences/{id:[0-9]+}/cancel', [PayrollAbsenceAction::class, 'cancel']);
            $g->post('/time/absences/{id:[0-9]+}/childbirth', [PayrollAbsenceAction::class, 'childbirth']);
            $g->post(
                '/time/absences/{id:[0-9]+}/sickness-window-carried',
                [PayrollAbsenceAction::class, 'sicknessWindowCarried'],
            );
            $g->get('/time/averages', [PayrollAbsenceAction::class, 'averages']);
            // Konkrétní cesta musí předcházet `{id}` routám níž — jinak by
            // `suggestion` spadlo do parametru. Je to čtení: návrh vstupů
            // průměru z uzavřených běhů, který účetní teprve potvrzuje.
            $g->get('/time/averages/suggestion', [PayrollAbsenceAction::class, 'averageSuggestion']);
            // Návrhy za čtvrtletí pro celou firmu a jejich hromadné založení
            // se schválením (AverageEarningBatchService).
            $g->get('/time/average-candidates', [PayrollAbsenceAction::class, 'averageCandidates']);
            $g->post('/time/averages/bulk', [PayrollAbsenceAction::class, 'createAutomaticAverages']);
            $g->post('/time/averages/probable-from-rate', [PayrollAbsenceAction::class, 'fillProbableFromRate']);
            // Pravděpodobný výdělek zadaný účetní vybraným vztahům (podmínky + průměr).
            $g->post('/time/averages/probable-bulk', [PayrollAbsenceAction::class, 'setProbableEarningBulk']);
            $g->post('/time/averages', [PayrollAbsenceAction::class, 'createAverage']);
            $g->post('/time/averages/{id:[0-9]+}/approve', [PayrollAbsenceAction::class, 'approveAverage']);
            $g->delete('/time/averages/{id:[0-9]+}', [PayrollAbsenceAction::class, 'deleteAverage']);
            // Přepočet náhrad z nového průměru: náhled a výslovné potvrzení účetní.
            $g->get(
                '/time/compensation-recalculation',
                [\MyInvoice\Action\Payroll\PayrollCompensationRecalculationAction::class, 'preview'],
            );
            $g->post(
                '/time/compensation-recalculation',
                [\MyInvoice\Action\Payroll\PayrollCompensationRecalculationAction::class, 'apply'],
            );
            $g->get('/time/leave-ledger', [PayrollAbsenceAction::class, 'leaveLedger']);
            $g->post('/time/leave-ledger', [PayrollAbsenceAction::class, 'createLeaveEntry']);
            $g->delete('/time/leave-ledger/{id:[0-9]+}', [PayrollAbsenceAction::class, 'deleteLeaveEntry']);
            $g->get('/time/leave-carryover', [\MyInvoice\Action\Payroll\PayrollLeaveCarryoverAction::class, 'candidates']);
            $g->post('/time/leave-carryover', [\MyInvoice\Action\Payroll\PayrollLeaveCarryoverAction::class, 'apply']);
            $g->post('/time/leave-entitlements', [PayrollAbsenceAction::class, 'createEntitlement']);
            $g->get(
                '/time/leave-entitlement-candidates',
                [PayrollAbsenceAction::class, 'leaveEntitlementCandidates'],
            );
            $g->post(
                '/time/leave-entitlements/bulk',
                [PayrollAbsenceAction::class, 'createAutomaticEntitlements'],
            );
            $g->delete('/time/leave-entitlements/{id:[0-9]+}', [PayrollAbsenceAction::class, 'deleteEntitlement']);

            // Retence osobních údajů, zadržení výmazu a výmaz jako NÁVRH ke schválení.
            // Konkrétní cesty jdou před `{id}` (jinak by `erasure` spadlo do id).
            // `execute` je samostatný požadavek po `approve` — výmaz se nedá odklepnout
            // jedním kliknutím a bez schválení se neprovede vůbec.
            $g->get('/retention', [PayrollRetentionAction::class, 'overview']);
            $g->get('/retention/assessment', [PayrollRetentionAction::class, 'assessment']);
            $g->get('/retention/holds', [PayrollRetentionAction::class, 'listHolds']);
            $g->post('/retention/holds', [PayrollRetentionAction::class, 'placeHold']);
            $g->delete('/retention/holds/{id:[0-9]+}', [PayrollRetentionAction::class, 'releaseHold']);
            $g->get('/retention/erasure', [PayrollRetentionAction::class, 'listProposals']);
            $g->post('/retention/erasure', [PayrollRetentionAction::class, 'createProposal']);
            $g->get('/retention/erasure/{id:[0-9]+}', [PayrollRetentionAction::class, 'showProposal']);
            $g->post('/retention/erasure/{id:[0-9]+}/approve', [PayrollRetentionAction::class, 'approveProposal']);
            $g->post('/retention/erasure/{id:[0-9]+}/reject', [PayrollRetentionAction::class, 'rejectProposal']);
            $g->post('/retention/erasure/{id:[0-9]+}/execute', [PayrollRetentionAction::class, 'executeProposal']);
            // Odvolání schválení během odkladné lhůty (W30 / C-07).
            $g->post('/retention/erasure/{id:[0-9]+}/revoke', [PayrollRetentionAction::class, 'revokeProposal']);
            $g->put('/retention/policies/{category:[a-z_]+}', [PayrollRetentionAction::class, 'putPolicy']);
            $g->delete('/retention/policies/{category:[a-z_]+}', [PayrollRetentionAction::class, 'deletePolicy']);
        });

        $app->group('/api/property', function ($g) {
            $g->get('/service-settlements', [\MyInvoice\Action\Property\Services\Settlement\SettlementAction::class, 'list']);
            $g->get('/service-settlements/catalog/{collection:s3|opening|costs}', [\MyInvoice\Action\Property\Services\Settlement\SettlementAction::class, 'catalog']);
            $g->get('/service-settlements/{id:[0-9]+}', [\MyInvoice\Action\Property\Services\Settlement\SettlementAction::class, 'detail']);
            $g->get('/service-settlements/{id:[0-9]+}/dossier', [\MyInvoice\Action\Property\Services\Settlement\SettlementAction::class, 'dossier']);
            $g->post('/service-settlements/{id:[0-9]+}/dossier-events', [\MyInvoice\Action\Property\Services\Settlement\SettlementAction::class, 'appendDossierEvent']);
            $g->get('/service-settlements/{id:[0-9]+}/deadlines', [\MyInvoice\Action\Property\Services\Settlement\SettlementAction::class, 'deadlines']);
            $g->post('/service-settlements/{id:[0-9]+}/objections', [\MyInvoice\Action\Property\Services\Settlement\SettlementAction::class, 'recordObjection']);
            $g->post('/service-settlements/objections/{id:[0-9]+}/resolve', [\MyInvoice\Action\Property\Services\Settlement\SettlementAction::class, 'resolveObjection']);
            $g->get('/service-settlements/{id:[0-9]+}/disposition', [\MyInvoice\Action\Property\Services\Settlement\SettlementAction::class, 'disposition']);
            $g->get('/service-settlements/{id:[0-9]+}/current', [\MyInvoice\Action\Property\Services\Settlement\SettlementAction::class, 'current']);
            $g->post('/service-settlements/prepare', [\MyInvoice\Action\Property\Services\Settlement\SettlementAction::class, 'prepare']);
            $g->post('/service-settlements', [\MyInvoice\Action\Property\Services\Settlement\SettlementAction::class, 'save']);
            $g->post('/service-settlements/{id:[0-9]+}/preview', [\MyInvoice\Action\Property\Services\Settlement\SettlementAction::class, 'preview']);
            $g->post('/service-settlements/{id:[0-9]+}/apply', [\MyInvoice\Action\Property\Services\Settlement\SettlementAction::class, 'apply']);
            $g->post('/service-settlements/applications/{id:[0-9]+}/reverse', [\MyInvoice\Action\Property\Services\Settlement\SettlementAction::class, 'reverse']);
            $g->get('/catalog/service-settlements', [\MyInvoice\Action\Property\Services\Settlement\SettlementAction::class, 'publicList']);
            $g->get('/catalog/service-settlements/{id:[0-9]+}', [\MyInvoice\Action\Property\Services\Settlement\SettlementAction::class, 'publicDetail']);
            $g->get('/catalog/service-settlements/{id:[0-9]+}/current', [\MyInvoice\Action\Property\Services\Settlement\SettlementAction::class, 'publicCurrent']);
            $g->get('/openings', [\MyInvoice\Action\Property\Opening\OpeningAction::class, 'list']);
            $g->post('/openings/preview', [\MyInvoice\Action\Property\Opening\OpeningAction::class, 'preview']);
            $g->post('/openings/confirm', [\MyInvoice\Action\Property\Opening\OpeningAction::class, 'confirm']);
            $g->post('/openings/revise', [\MyInvoice\Action\Property\Opening\OpeningAction::class, 'revise']);
            $g->get('/catalog/openings', [\MyInvoice\Action\Property\Opening\OpeningAction::class, 'catalog']);
            $g->get('/catalog/payments/saldo', \MyInvoice\Action\Property\Receivables\PropertySaldoPublicAction::class);
            $g->get('/catalog/payments/card', [\MyInvoice\Action\Property\Payments\PaymentPublicAction::class, 'card']);
            $g->get('/catalog/payments/operations', [\MyInvoice\Action\Property\Payments\PaymentPublicAction::class, 'operations']);
            $g->get('/catalog/payments/history', [\MyInvoice\Action\Property\Payments\PaymentPublicAction::class, 'history']);
            $g->get('/catalog/payments/reconciliation', [\MyInvoice\Action\Property\Payments\PaymentPublicAction::class, 'reconciliation']);
            $g->get('/catalog/payments/reconciliation/parties', [\MyInvoice\Action\Property\Payments\PaymentPublicAction::class, 'partyReconciliation']);
            $g->get('/payments/{collection:debts|charges|credits|reservations|operations|corrections}', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'page']);
            $g->get('/payments/{collection:debts|charges|credits|reservations|operations|corrections}/{id:[0-9]+}', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'detail']);
            $g->get('/payments/parties', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'parties']);
            $g->get('/payments/correction-options', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'correctionOptions']);
            $g->get('/receivables/context', [\MyInvoice\Action\Property\Receivables\ReceivableWorkflowAction::class, 'context']);
            $g->get('/receivables/certificates/{id:[0-9]+}', [\MyInvoice\Action\Property\Receivables\ReceivableWorkflowAction::class, 'certificate']);
            $g->post('/receivables/transfers/preview', [\MyInvoice\Action\Property\Receivables\ReceivableWorkflowAction::class, 'transferPreview']);
            $g->post('/receivables/transfers/confirm', [\MyInvoice\Action\Property\Receivables\ReceivableWorkflowAction::class, 'transferConfirm']);
            $g->post('/receivables/certificates/preview', [\MyInvoice\Action\Property\Receivables\ReceivableWorkflowAction::class, 'certificatePreview']);
            $g->post('/receivables/certificates/issue', [\MyInvoice\Action\Property\Receivables\ReceivableWorkflowAction::class, 'certificateIssue']);
            $g->get('/payments/card', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'card']);
            $g->get('/payments/bank-accounts', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'bankAccounts']);
            $g->get('/payments/accessory-candidates', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'accessoryCandidates']);
            $g->post('/payments/debts/{id:[0-9]+}/accessories', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'bindAccessory']);
            $g->get('/payments/reservations/{id:[0-9]+}/abo-export', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'exportMetadata']);
            $g->post('/payments/reservations/abo/{id:[0-9]+}/download', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'exportDownload']);
            $g->post('/payments/reservations/abo/preview', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'exportPreview']);
            $g->post('/payments/reservations/abo/confirm', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'exportConfirm']);
            $g->post('/payments/reservations/{id:[0-9]+}/cancel-submission', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'cancelExport']);
            $g->post('/payments/reservations/{id:[0-9]+}/release-unexecuted', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'releaseUnexecuted']);
            $g->post('/payments/debts/register', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'registerDebt']);
            $g->post('/payments/credits/{id:[0-9]+}/reserve', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'reserve']);
            $g->post('/payments/reservations/{id:[0-9]+}/cancel', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'cancelReservation']);
            $g->post('/payments/setoffs/preview', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'setoffPreview']);
            $g->post('/payments/setoffs/confirm', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'setoffConfirm']);
            $g->post('/payments/corrections/preview', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'correctionPreview']);
            $g->post('/payments/corrections/confirm', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'correctionConfirm']);
            $g->post('/payments/operations/{id:[0-9]+}/reverse', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'reverse']);
            $g->post('/payments/corrections/{id:[0-9]+}/reverse', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'correctionReverse']);
            $g->get('/payments/source', [\MyInvoice\Action\Property\Payments\PaymentWorkflowAction::class, 'source']);
            $g->post('/payments/source-revisions/preview', [\MyInvoice\Action\Property\Payments\PaymentWorkflowAction::class, 'revisionPreview']);
            $g->post('/payments/source-revisions/confirm', [\MyInvoice\Action\Property\Payments\PaymentWorkflowAction::class, 'revisionConfirm']);
            $g->get('/payments/context', [\MyInvoice\Action\Property\Payments\PaymentWorkflowAction::class, 'context']);
            $g->get('/payments/candidates', [\MyInvoice\Action\Property\Payments\PaymentOperationsAction::class, 'candidates']);
            $g->get('/payments/history', [\MyInvoice\Action\Property\Payments\PaymentWorkflowAction::class, 'history']);
            $g->post('/payments/preview', [\MyInvoice\Action\Property\Payments\PaymentWorkflowAction::class, 'preview']);
            $g->post('/payments/confirm', [\MyInvoice\Action\Property\Payments\PaymentWorkflowAction::class, 'confirm']);
            $g->get('/payments/bank-proposals', [\MyInvoice\Action\Property\Payments\PaymentBankProposalAction::class, 'queue']);
            $g->get('/payments/bank-proposals/{id:[0-9]+}', [\MyInvoice\Action\Property\Payments\PaymentBankProposalAction::class, 'detail']);
            $g->post('/payments/bank-proposals/{id:[0-9]+}/plan', [\MyInvoice\Action\Property\Payments\PaymentBankProposalAction::class, 'plan']);
            $g->get('/payments/bank-links', [\MyInvoice\Action\Property\Payments\PaymentBankProposalAction::class, 'links']);

            $g->get('/charges/issues', [\MyInvoice\Action\Property\Charges\Issuance\IssuanceAction::class, 'list']);
            $g->get('/charges/issues/context', [\MyInvoice\Action\Property\Charges\Issuance\IssuanceAction::class, 'context']);
            $g->get('/charges/issues/batches/{id:[0-9]+}', [\MyInvoice\Action\Property\Charges\Issuance\IssuanceAction::class, 'batch']);
            $g->get('/charges/issues/{id:[0-9]+}', [\MyInvoice\Action\Property\Charges\Issuance\IssuanceAction::class, 'detail']);
            $g->post('/charges/issues/preview', [\MyInvoice\Action\Property\Charges\Issuance\IssuanceAction::class, 'preview']);
            $g->post('/charges/issues', [\MyInvoice\Action\Property\Charges\Issuance\IssuanceAction::class, 'issue']);
            $g->post('/charges/issues/batches/{id:[0-9]+}/post', [\MyInvoice\Action\Property\Charges\Issuance\IssuanceAction::class, 'post']);
            $g->post('/charges/issues/{id:[0-9]+}/reverse', [\MyInvoice\Action\Property\Charges\Issuance\IssuanceAction::class, 'reverse']);
            $g->post('/charges/issues/{id:[0-9]+}/evidence', [\MyInvoice\Action\Property\Charges\Issuance\IssuanceAction::class, 'recordEvidence']);
            $g->get('/catalog/charges/components', [\MyInvoice\Action\Property\Charges\ChargeAction::class, 'catalogComponents']);
            $g->get('/catalog/charges/issues', [\MyInvoice\Action\Property\Charges\Issuance\IssuanceAction::class, 'catalogList']);
            $g->get('/catalog/charges/issues/{id:[0-9]+}', [\MyInvoice\Action\Property\Charges\Issuance\IssuanceAction::class, 'catalogDetail']);
            $g->get('/catalog/charges/versions', [\MyInvoice\Action\Property\Charges\ChargeAction::class, 'catalogVersions']);
            $g->get('/catalog/charges/versions/{id:[0-9]+}', [\MyInvoice\Action\Property\Charges\ChargeAction::class, 'catalogDetail']);
            $g->get('/charges/components', [\MyInvoice\Action\Property\Charges\ChargeAction::class, 'components']);
            $g->post('/charges/components', [\MyInvoice\Action\Property\Charges\ChargeAction::class, 'createComponent']);
            $g->get('/charges/context', [\MyInvoice\Action\Property\Charges\ChargeAction::class, 'context']);
            $g->get('/charges/versions', [\MyInvoice\Action\Property\Charges\ChargeAction::class, 'versions']);
            $g->get('/charges/versions/{id:[0-9]+}', [\MyInvoice\Action\Property\Charges\ChargeAction::class, 'detail']);
            $g->post('/charges/preview', [\MyInvoice\Action\Property\Charges\ChargeAction::class, 'preview']);
            $g->post('/charges/versions', [\MyInvoice\Action\Property\Charges\ChargeAction::class, 'saveVersion']);
            $g->get('/catalog/profile', [\MyInvoice\Action\Property\PropertyAction::class, 'catalogProfile']);
            $g->get('/catalog/summary', [\MyInvoice\Action\Property\PropertyAction::class, 'summary']);
            $g->get('/catalog/unit-legal-roles', [\MyInvoice\Action\Property\Catalog\PropertyLegalRoleCatalogAction::class, 'list']);
            $g->get('/catalog/unit-legal-roles/{unit_id:[0-9]+}', [\MyInvoice\Action\Property\Catalog\PropertyLegalRoleCatalogAction::class, 'detail']);
            $g->get('/catalog/{kind:houses|units|services}', [\MyInvoice\Action\Property\PropertyAction::class, 'catalogList']);
            $g->get('/profile', [\MyInvoice\Action\Property\PropertyAction::class, 'profile']);
            $g->post('/profile', [\MyInvoice\Action\Property\PropertyAction::class, 'saveProfile']);
            $g->get('/summary', [\MyInvoice\Action\Property\PropertyAction::class, 'summary']);
            $g->get('/export', [\MyInvoice\Action\Property\PropertyAction::class, 'export']);
            $g->post('/import/preview', [\MyInvoice\Action\Property\PropertyAction::class, 'importPreview']);
            $g->post('/import/apply', [\MyInvoice\Action\Property\PropertyAction::class, 'importApply']);
            $g->get('/{kind:houses|units|services}', [\MyInvoice\Action\Property\PropertyAction::class, 'list']);
            $g->post('/{kind:houses|units|services}', [\MyInvoice\Action\Property\PropertyAction::class, 'create']);
            $g->get('/objects/{id:[0-9]+}', [\MyInvoice\Action\Property\PropertyAction::class, 'detail']);
            $g->post('/objects/{id:[0-9]+}/revisions', [\MyInvoice\Action\Property\PropertyAction::class, 'revise']);
            $g->post('/objects/{id:[0-9]+}/revisions/{revisionId:[0-9]+}/confirm', [\MyInvoice\Action\Property\PropertyAction::class, 'confirm']);
        });

        // Podvojné účetnictví (Epic F1) — účtová osnova, období, deník, kontace.
        // Vše tenant-scoped (ATTR_CURRENT_ID). Zápisy = účetní|admin, GET = readonly+;
        // změna stavu období = admin (PermissionMiddleware + guard v Action).
        $app->group('/api/accounting', function ($g) {
            $g->get('/catalog/nonprofit-membership/roles', [\MyInvoice\Action\Nonprofit\Catalog\MembershipResourceCatalogAction::class, 'roles']);
            $g->get('/catalog/nonprofit-membership/roles/{member_id:[0-9]+}', [\MyInvoice\Action\Nonprofit\Catalog\MembershipResourceCatalogAction::class, 'roles']);
            $g->get('/catalog/nonprofit-membership/receivables', [\MyInvoice\Action\Nonprofit\Catalog\MembershipResourceCatalogAction::class, 'receivables']);
            $g->get('/catalog/nonprofit-membership/receivables/{claim_id:[0-9]+}', [\MyInvoice\Action\Nonprofit\Catalog\MembershipResourceCatalogAction::class, 'receivables']);
            $g->get('/catalog/context', [\MyInvoice\Action\Accounting\Catalog\AccountingContextAction::class, 'get']);
            $g->get('/catalog/nonprofit-funding', [\MyInvoice\Action\Nonprofit\Catalog\NonprofitResourceCatalogAction::class, 'funding']);
            $g->get('/catalog/nonprofit-funding/{id:[0-9]+}', [\MyInvoice\Action\Nonprofit\Catalog\NonprofitResourceCatalogAction::class, 'funding']);
            $g->get('/catalog/nonprofit-funding/{id:[0-9]+}/evidence', [\MyInvoice\Action\Nonprofit\Catalog\NonprofitResourceCatalogAction::class, 'fundingEvidence']);
            $g->get('/catalog/nonprofit-capital', [\MyInvoice\Action\Nonprofit\Catalog\NonprofitResourceCatalogAction::class, 'capital']);
            $g->get('/catalog/nonprofit-capital/{id:[0-9]+}', [\MyInvoice\Action\Nonprofit\Catalog\NonprofitResourceCatalogAction::class, 'capital']);
            $g->get('/catalog/nonprofit-capital/{id:[0-9]+}/events', [\MyInvoice\Action\Nonprofit\Catalog\NonprofitResourceCatalogAction::class, 'events']);
            // AI asistent účetní — odpověď a návrhy zápisů, nic se tu nezaúčtuje
            $g->get   ('/ai-assistant/status', [\MyInvoice\Action\Accounting\AiAssistantAction::class, 'status']);
            $g->get   ('/ai-assistant/manual', [\MyInvoice\Action\Accounting\AiAssistantAction::class, 'manual']);
            $g->get   ('/ai-assistant/progress/{token:[a-f0-9-]+}', [\MyInvoice\Action\Accounting\AiAssistantAction::class, 'progress']);
            $g->get   ('/ai-assistant/messages/{id:[0-9]+}/proposals/{kind:journal_entry|internal_document|other_item}/{index:[0-9]+}', [\MyInvoice\Action\Accounting\AiAssistantProposalAction::class, 'preview']);
            $g->post  ('/ai-assistant/messages/{id:[0-9]+}/proposals/{kind:journal_entry|internal_document|other_item}/{index:[0-9]+}', [\MyInvoice\Action\Accounting\AiAssistantProposalAction::class, 'apply']);
            $g->post  ('/ai-assistant/ask',    [\MyInvoice\Action\Accounting\AiAssistantAction::class, 'ask']);
            $g->get   ('/ai-assistant/conversations', [\MyInvoice\Action\Accounting\AiAssistantAction::class, 'conversations']);
            $g->get   ('/ai-assistant/conversations/{id:[0-9]+}', [\MyInvoice\Action\Accounting\AiAssistantAction::class, 'conversation']);
            $g->delete('/ai-assistant/conversations/{id:[0-9]+}', [\MyInvoice\Action\Accounting\AiAssistantAction::class, 'deleteConversation']);
            $g->post  ('/ai-assistant/messages/{id:[0-9]+}/applied', [\MyInvoice\Action\Accounting\AiAssistantAction::class, 'markApplied']);
            // Účtová osnova
            $g->get   ('/accounts',             [ChartOfAccountsAction::class, 'list']);
            $g->post  ('/accounts',             [ChartOfAccountsAction::class, 'create']);
            // Karta účtu (drill-through osnova → účet → analytiky) — až ZA /accounts,
            // ale před ním nic kolizního není (segment je čistě numerický).
            $g->get   ('/accounts/{id:[0-9]+}', [ChartOfAccountsAction::class, 'detail']);
            $g->patch ('/accounts/{id:[0-9]+}', [ChartOfAccountsAction::class, 'update']);
            $g->delete('/accounts/{id:[0-9]+}', [ChartOfAccountsAction::class, 'delete']);
            // Účetní období
            $g->get   ('/periods',                    [AccountingPeriodAction::class, 'list']);
            $g->post  ('/periods',                    [AccountingPeriodAction::class, 'create']);
            $g->post  ('/periods/{id:[0-9]+}/status', [AccountingPeriodAction::class, 'status']);
            $g->patch ('/periods/{id:[0-9]+}',        [AccountingPeriodAction::class, 'updateStart']);
            $g->post  ('/periods/{id:[0-9]+}/year-change', [AccountingPeriodAction::class, 'changeYear']);
            $g->delete('/periods/{id:[0-9]+}/year-change', [AccountingPeriodAction::class, 'undoYearChange']);
            $g->delete('/periods/{id:[0-9]+}',        [AccountingPeriodAction::class, 'delete']);
            // Deník — specifické cesty PŘED generickým /journal/{id}
            $g->get   ('/journal',                            [JournalAction::class, 'list']);
            $g->post  ('/journal',                            [JournalAction::class, 'create']);
            $g->post  ('/journal/post-invoice/{id:[0-9]+}',   [JournalAction::class, 'postInvoice']);
            $g->post  ('/journal/post-purchase/{id:[0-9]+}',  [JournalAction::class, 'postPurchase']);
            // Náhled kontace před zaúčtováním — tatáž cesta jako post, jen bez zápisu.
            // `source` je `invoices` nebo `purchase-invoices`.
            $g->get   ('/journal/posting-preview/{source:invoices|purchase-invoices}/{id:[0-9]+}',
                [JournalAction::class, 'postingPreview']);
            // Náhled zápisu v editoru faktury z neuloženého stavu (uložení v odvolané transakci).
            $g->post  ('/journal/draft-posting-preview/{source:invoices|purchase-invoices}',
                \MyInvoice\Action\Accounting\DraftPostingPreviewAction::class);
            // Přeúčtování už zaúčtovaného dokladu — plán (co se stane) + provedení.
            // KONKRÉTNÍ cesty PŘED generickým /journal/{id} (segmenty nejsou číselné).
            // `bank-transactions` = bankovní pohyb (v deníku zdroj `bank`); bankovní
            // invarianty (221 = částka výpisu, analytika vlastního účtu) hlídá
            // BankPostingService, ne obecná cesta.
            $g->get   ('/journal/repost-plan/{source:invoices|purchase-invoices|bank-transactions|internal-documents|cash-documents}/{id:[0-9]+}',
                [JournalAction::class, 'repostPlan']);
            $g->post  ('/journal/repost-plan/{source:invoices|purchase-invoices|bank-transactions|internal-documents|cash-documents}/{id:[0-9]+}',
                [JournalAction::class, 'repostPlan']);
            $g->post  ('/journal/repost/{source:invoices|purchase-invoices|bank-transactions|internal-documents|cash-documents}/{id:[0-9]+}',
                [JournalAction::class, 'repost']);
            // Podle jaké šablony (předkontace / pravidla) kontace vznikla a kde se opraví.
            $g->get   ('/journal/posting-origin/{source:invoices|purchase-invoices|bank-transactions}/{id:[0-9]+}',
                [JournalAction::class, 'postingOrigin']);
            // Hromadné zaúčtování z výběru v seznamu (A2) — tělo { ids: [...] }.
            $g->post  ('/journal/post-invoices-bulk',         [JournalAction::class, 'postInvoicesBulk']);
            $g->post  ('/journal/post-purchases-bulk',        [JournalAction::class, 'postPurchasesBulk']);
            // Doúčtování VŠECH nezaúčtovaných dokladů na pozadí. Hromadné zaúčtování výš
            // jede z výběru v seznamu a má strop 500 dokladů; po importu historie jde
            // o tisíce dokladů, které uživatel nemá jak označit.
            $g->get   ('/posting-backfill',                   [\MyInvoice\Action\Accounting\PostingBackfillAction::class, 'status']);
            $g->post  ('/posting-backfill/start',             [\MyInvoice\Action\Accounting\PostingBackfillAction::class, 'start']);
            $g->get   ('/posting-backfill/{id:[0-9]+}',       [\MyInvoice\Action\Accounting\PostingBackfillAction::class, 'job']);
            $g->post  ('/posting-backfill/{id:[0-9]+}/cancel',[\MyInvoice\Action\Accounting\PostingBackfillAction::class, 'cancel']);
            // Hromadné přeúčtování (účet X → Y podle filtru): nanečisto, ostře podle běhu
            // nanečisto a vrácení ostrého běhu, vše na pozadí jako doúčtování.
            $g->get   ('/journal-rebook',                     [\MyInvoice\Action\Accounting\JournalRebookAction::class, 'status']);
            $g->post  ('/journal-rebook/count',               [\MyInvoice\Action\Accounting\JournalRebookAction::class, 'count']);
            $g->post  ('/journal-rebook/start',               [\MyInvoice\Action\Accounting\JournalRebookAction::class, 'start']);
            $g->get   ('/journal-rebook/{id:[0-9]+}',         [\MyInvoice\Action\Accounting\JournalRebookAction::class, 'job']);
            $g->get   ('/journal-rebook/{id:[0-9]+}/items',   [\MyInvoice\Action\Accounting\JournalRebookAction::class, 'items']);
            $g->post  ('/journal-rebook/{id:[0-9]+}/rollback',[\MyInvoice\Action\Accounting\JournalRebookAction::class, 'rollback']);
            $g->post  ('/journal-rebook/{id:[0-9]+}/cancel',  [\MyInvoice\Action\Accounting\JournalRebookAction::class, 'cancel']);
            // Nespárované bankovní pohyby podle filtru: hromadně zaúčtovat na protiúčet,
            // nebo spárovat s jedním dokladem (box na stránce Doúčtovat doklady).
            $g->get   ('/bank-bulk',                          [\MyInvoice\Action\Accounting\BankBulkAction::class, 'status']);
            $g->post  ('/bank-bulk/count',                    [\MyInvoice\Action\Accounting\BankBulkAction::class, 'count']);
            $g->post  ('/bank-bulk/start',                    [\MyInvoice\Action\Accounting\BankBulkAction::class, 'start']);
            $g->get   ('/bank-bulk/{id:[0-9]+}',              [\MyInvoice\Action\Accounting\BankBulkAction::class, 'job']);
            $g->get   ('/bank-bulk/{id:[0-9]+}/items',        [\MyInvoice\Action\Accounting\BankBulkAction::class, 'items']);
            $g->post  ('/bank-bulk/{id:[0-9]+}/rollback',     [\MyInvoice\Action\Accounting\BankBulkAction::class, 'rollback']);
            $g->post  ('/bank-bulk/{id:[0-9]+}/cancel',       [\MyInvoice\Action\Accounting\BankBulkAction::class, 'cancel']);
            // Hromadné akce v seznamech (deník, vydané a přijaté faktury), viz BulkActionAction.
            $g->get   ('/bulk-actions',                       [\MyInvoice\Action\Accounting\BulkActionAction::class, 'status']);
            $g->post  ('/bulk-actions/start',                 [\MyInvoice\Action\Accounting\BulkActionAction::class, 'start']);
            $g->get   ('/bulk-actions/document-items',        \MyInvoice\Action\Accounting\BulkDocumentItemsAction::class);
            $g->get   ('/bulk-actions/{id:[0-9]+}',           [\MyInvoice\Action\Accounting\BulkActionAction::class, 'job']);
            $g->get   ('/bulk-actions/{id:[0-9]+}/items',     [\MyInvoice\Action\Accounting\BulkActionAction::class, 'itemsPage']);
            $g->post  ('/bulk-actions/{id:[0-9]+}/rollback',  [\MyInvoice\Action\Accounting\BulkActionAction::class, 'rollback']);
            $g->post  ('/bulk-actions/{id:[0-9]+}/cancel',    [\MyInvoice\Action\Accounting\BulkActionAction::class, 'cancel']);
            $g->get   ('/setup-assistant', [\MyInvoice\Action\Accounting\AccountingSetupAssistantAction::class, 'status']);
            $g->post  ('/setup-assistant/analysis', [\MyInvoice\Action\Accounting\AccountingSetupAssistantAction::class, 'startAnalysis']);
            $g->get   ('/setup-assistant/runs/{id:[0-9]+}', [\MyInvoice\Action\Accounting\AccountingSetupAssistantAction::class, 'run']);
            $g->get   ('/setup-assistant/runs/{id:[0-9]+}/proposals', [\MyInvoice\Action\Accounting\AccountingSetupAssistantAction::class, 'proposals']);
            $g->put   ('/setup-assistant/runs/{id:[0-9]+}/proposals/{proposalId:[0-9]+}', [\MyInvoice\Action\Accounting\AccountingSetupAssistantAction::class, 'updateProposal']);
            $g->post  ('/setup-assistant/runs/{id:[0-9]+}/approve', [\MyInvoice\Action\Accounting\AccountingSetupAssistantAction::class, 'approve']);
            $g->post  ('/setup-assistant/runs/{id:[0-9]+}/approval-preview', [\MyInvoice\Action\Accounting\AccountingSetupAssistantAction::class, 'approvalPreview']);
            $g->post  ('/setup-assistant/runs/{id:[0-9]+}/reject', [\MyInvoice\Action\Accounting\AccountingSetupAssistantAction::class, 'reject']);
            $g->post  ('/setup-assistant/bundles/{id:[0-9]+}/reclassification', [\MyInvoice\Action\Accounting\AccountingSetupAssistantAction::class, 'startReclassification']);
            $g->get   ('/setup-assistant/jobs/{id:[0-9]+}', [\MyInvoice\Action\Accounting\AccountingSetupAssistantAction::class, 'job']);
            $g->post  ('/setup-assistant/jobs/{id:[0-9]+}/cancel', [\MyInvoice\Action\Accounting\AccountingSetupAssistantAction::class, 'cancel']);
            $g->post  ('/setup-assistant/jobs/{id:[0-9]+}/rollback', [\MyInvoice\Action\Accounting\AccountingSetupAssistantAction::class, 'rollback']);
            $g->delete('/setup-assistant/jobs/{id:[0-9]+}/snapshot', [\MyInvoice\Action\Accounting\AccountingSetupAssistantAction::class, 'deleteSnapshot']);
            $g->post  ('/journal/{id:[0-9]+}/reverse',        [JournalAction::class, 'reverse']);
            // Jednoduchý (párový) zápis: storno vybraných dvojic a přeúčtování jedné dvojice.
            // KONKRÉTNÍ cesty PŘED generickým /journal/{id}.
            $g->post  ('/journal/{id:[0-9]+}/pairs/reverse',                [\MyInvoice\Action\Accounting\JournalPairAction::class, 'reverse']);
            $g->post  ('/journal/{id:[0-9]+}/pairs/{pairNo:[0-9]+}/repost', [\MyInvoice\Action\Accounting\JournalPairAction::class, 'repost']);
            // Forma účetního zápisu firmy v čase (jednoduchý / složený).
            $g->get   ('/entry-form', [\MyInvoice\Action\Accounting\EntryFormAction::class, 'get']);
            $g->post  ('/entry-form', [\MyInvoice\Action\Accounting\EntryFormAction::class, 'schedule']);
            // Převod starších zápisů na dvojice (náhled nanečisto, provedení, stav běhu).
            $g->get   ('/pair-conversion',                      [\MyInvoice\Action\Accounting\PairConversionAction::class, 'list']);
            $g->post  ('/pair-conversion/preview',              [\MyInvoice\Action\Accounting\PairConversionAction::class, 'preview']);
            $g->post  ('/pair-conversion/apply',                [\MyInvoice\Action\Accounting\PairConversionAction::class, 'apply']);
            $g->get   ('/pair-conversion/{id:[0-9]+}',          [\MyInvoice\Action\Accounting\PairConversionAction::class, 'get']);
            $g->post  ('/pair-conversion/{id:[0-9]+}/cancel',   [\MyInvoice\Action\Accounting\PairConversionAction::class, 'cancel']);
            // Smazání celé storno dvojice (zápis + protizápis) v otevřeném období.
            $g->delete('/journal/{id:[0-9]+}/reversal-pair', [JournalAction::class, 'deleteReversalPair']);
            $g->delete('/journal/{id:[0-9]+}',                [JournalAction::class, 'delete']);
            // §35 popis + §33a přílohy — KONKRÉTNÍ cesty PŘED generickým /journal/{id}
            $g->patch ('/journal/{id:[0-9]+}/description',                          [JournalAction::class, 'updateDescription']);
            $g->get   ('/journal/{id:[0-9]+}/attachments',                          ListJournalAttachmentsAction::class);
            $g->post  ('/journal/{id:[0-9]+}/attachments',                          UploadJournalAttachmentAction::class);
            $g->get   ('/journal/{id:[0-9]+}/attachments/{attId:[0-9]+}',           DownloadJournalAttachmentAction::class);
            $g->patch ('/journal/{id:[0-9]+}/attachments/{attId:[0-9]+}/description', PatchJournalAttachmentDescriptionAction::class);
            $g->delete('/journal/{id:[0-9]+}/attachments/{attId:[0-9]+}',           DeleteJournalAttachmentAction::class);
            // Poznámky k zápisu (1:N) — KONKRÉTNÍ cesty PŘED generickým /journal/{id},
            // jinak by {id} pohltilo i segment 'notes'. Práva řeší RoutePermissionMap
            // fallbackem: GET → 'accounting' READ, zápisy → 'accounting.journal.write' WRITE.
            $g->get   ('/journal/{id:[0-9]+}/notes',                      ListJournalNotesAction::class);
            $g->post  ('/journal/{id:[0-9]+}/notes',                      CreateJournalNoteAction::class);
            $g->patch ('/journal/{id:[0-9]+}/notes/{noteId:[0-9]+}',      PatchJournalNoteAction::class);
            $g->delete('/journal/{id:[0-9]+}/notes/{noteId:[0-9]+}',      DeleteJournalNoteAction::class);
            // Náhled zdrojového dokladu pro drawer — KONKRÉTNÍ cesta PŘED generickým /journal/{id}.
            $g->get   ('/journal/{id:[0-9]+}/source',         JournalSourceAction::class);
            // Zaúčtování prvotního dokladu pro sekci „Zaúčtování" na detailu faktury —
            // KONKRÉTNÍ cesta PŘED generickým /journal/{id} (segment 'for-document' není číselný).
            $g->get   ('/journal/for-document/{source:invoices|purchase-invoices|other-items}/{id:[0-9]+}',
                                                             JournalForDocumentAction::class);
            // Strana „Účetní doklad" (souhrn s předkontací a dimenzemi) jako PDF.
            $g->get   ('/journal/for-document/{source:purchase-invoices|internal-documents|cash-documents|other-items}/{id:[0-9]+}/accounting-document.pdf',
                                                             \MyInvoice\Action\Accounting\AccountingDocumentPdfAction::class);
            // Protějšky zápisu (doklad ↔ úhrada) — KONKRÉTNÍ cesta PŘED generickým /journal/{id}.
            $g->get   ('/journal/{id:[0-9]+}/related',        JournalRelatedAction::class);
            // Měkká vazba zápisu na doklad (migrace 1514) — KONKRÉTNÍ cesty PŘED generickým /journal/{id}.
            // `link-candidates` je našeptávač dokladů; nekoliduje s /journal/{id}, který je číselný.
            $g->get   ('/journal/link-candidates',                        [JournalDocumentLinkAction::class, 'candidates']);
            $g->get   ('/journal/{id:[0-9]+}/links',                      [JournalDocumentLinkAction::class, 'list']);
            $g->post  ('/journal/{id:[0-9]+}/links',                      [JournalDocumentLinkAction::class, 'create']);
            $g->delete('/journal/{id:[0-9]+}/links/{linkId:[0-9]+}',      [JournalDocumentLinkAction::class, 'delete']);
            // SYSTEM VERSIONING auditní historie (audit 2026-07) — KONKRÉTNÍ cesta PŘED generickým /journal/{id}.
            $g->get   ('/journal/{id:[0-9]+}/history',        [JournalAction::class, 'history']);
            $g->get   ('/journal/{id:[0-9]+}',                [JournalAction::class, 'get']);
            // Šablony ručních zápisů (Fáze F, mzdový můstek) — KONKRÉTNÍ cesty PŘED generickým /journal-templates/{id}.
            $g->get   ('/journal-templates',                        [JournalTemplateAction::class, 'list']);
            $g->post  ('/journal-templates',                        [JournalTemplateAction::class, 'create']);
            $g->post  ('/journal-templates/{id:[0-9]+}/import-csv', [JournalTemplateAction::class, 'importCsv']);
            $g->get   ('/journal-templates/{id:[0-9]+}',            [JournalTemplateAction::class, 'get']);
            $g->put   ('/journal-templates/{id:[0-9]+}',            [JournalTemplateAction::class, 'update']);
            $g->delete('/journal-templates/{id:[0-9]+}',            [JournalTemplateAction::class, 'delete']);
            // Mzdová rekapitulace (Fáze F) — rozpad hrubé mzdy počítá PayrollCalculator,
            // účtuje se přes PostingService s source_id = RRRRMM (idempotentní na měsíc).
            $g->post  ('/payroll/preview',                          [PayrollAction::class, 'preview']);
            $g->post  ('/payroll/post',                             [PayrollAction::class, 'post']);
            // Zaměstnanci pro mzdový list (§38j) — identifikace + prohlášení poplatníka.
            $g->get   ('/payroll/employees',                        [PayrollEmployeeAction::class, 'list']);
            $g->post  ('/payroll/employees',                        [PayrollEmployeeAction::class, 'create']);
            $g->put   ('/payroll/employees/{id:[0-9]+}',            [PayrollEmployeeAction::class, 'update']);
            $g->delete('/payroll/employees/{id:[0-9]+}',            [PayrollEmployeeAction::class, 'delete']);
            // Firemní číselník středisek pro řádky deníku a šablon.
            $g->get   ('/cost-centers',                 [CostCenterAction::class, 'list']);
            $g->post  ('/cost-centers',                 [CostCenterAction::class, 'create']);
            $g->patch ('/cost-centers/{id:[0-9]+}',     [CostCenterAction::class, 'update']);
            $g->delete('/cost-centers/{id:[0-9]+}',     [CostCenterAction::class, 'delete']);
            // Firma → Dimenze (migrace 1860) — typy, stromy hodnot, dimenze dokladů a řádků deníku.
            $g->get   ('/dimensions',                                    [\MyInvoice\Action\Accounting\DimensionAction::class, 'overview']);
            $g->put   ('/dimensions/settings',                           [\MyInvoice\Action\Accounting\DimensionAction::class, 'settings']);
            $g->post  ('/dimensions/defaults',                           [\MyInvoice\Action\Accounting\DimensionAction::class, 'defaults']);
            $g->post  ('/dimensions/system',                             [\MyInvoice\Action\Accounting\DimensionAction::class, 'systemDimensions']);
            $g->get   ('/dimensions/rules',                              [\MyInvoice\Action\Accounting\DimensionAction::class, 'listRules']);
            $g->post  ('/dimensions/rules',                              [\MyInvoice\Action\Accounting\DimensionAction::class, 'createRule']);
            $g->get   ('/dimensions/rules/audit',                        [\MyInvoice\Action\Accounting\DimensionAction::class, 'auditRules']);
            $g->get   ('/dimensions/rules/coverage',                     [\MyInvoice\Action\Accounting\DimensionAction::class, 'ruleCoverage']);
            $g->put   ('/dimensions/rules/{id:[0-9]+}',                  [\MyInvoice\Action\Accounting\DimensionAction::class, 'updateRule']);
            $g->delete('/dimensions/rules/{id:[0-9]+}',                  [\MyInvoice\Action\Accounting\DimensionAction::class, 'deleteRule']);
            $g->post  ('/dimensions/types',                              [\MyInvoice\Action\Accounting\DimensionAction::class, 'createType']);
            $g->patch ('/dimensions/types/{id:[0-9]+}',                  [\MyInvoice\Action\Accounting\DimensionAction::class, 'updateType']);
            $g->delete('/dimensions/types/{id:[0-9]+}',                  [\MyInvoice\Action\Accounting\DimensionAction::class, 'deleteType']);
            $g->post  ('/dimensions/types/{id:[0-9]+}/values',           [\MyInvoice\Action\Accounting\DimensionAction::class, 'createValue']);
            $g->patch ('/dimensions/values/{id:[0-9]+}',                 [\MyInvoice\Action\Accounting\DimensionAction::class, 'updateValue']);
            $g->delete('/dimensions/values/{id:[0-9]+}',                 [\MyInvoice\Action\Accounting\DimensionAction::class, 'deleteValue']);
            $g->get   ('/dimensions/account-map',                        [\MyInvoice\Action\Accounting\DimensionAction::class, 'accountMap']);
            $g->get   ('/dimensions/types/{id:[0-9]+}/account-candidates', [\MyInvoice\Action\Accounting\DimensionAction::class, 'accountCandidates']);
            $g->put   ('/dimensions/values/{id:[0-9]+}/account-map',     [\MyInvoice\Action\Accounting\DimensionAction::class, 'saveAccountMap']);
            $g->put   ('/dimensions/values/{id:[0-9]+}/implication',     [\MyInvoice\Action\Accounting\DimensionAction::class, 'saveImplication']);
            $g->get   ('/dimensions/responsible-candidates',             [\MyInvoice\Action\Accounting\DimensionAction::class, 'responsibleCandidates']);
            $g->get   ('/dimensions/documents/{doc:purchase-invoices|invoices|cash-documents|bank-transactions|journal-templates|recurring-templates|other-items|assets}/{id:[0-9]+}',
                [\MyInvoice\Action\Accounting\DimensionAction::class, 'getDocument']);
            $g->put   ('/dimensions/documents/{doc:purchase-invoices|invoices|cash-documents|bank-transactions|journal-templates|recurring-templates|other-items|assets}/{id:[0-9]+}',
                [\MyInvoice\Action\Accounting\DimensionAction::class, 'saveDocument']);
            $g->post  ('/dimensions/documents/{doc:purchase-invoices|invoices|cash-documents|bank-transactions|other-items|assets}/{id:[0-9]+}/preview',
                [\MyInvoice\Action\Accounting\DimensionAction::class, 'previewDocument']);
            $g->post  ('/dimensions/documents/{doc:invoices}/bulk',
                [\MyInvoice\Action\Accounting\DimensionAction::class, 'bulkDocuments']);
            $g->get   ('/dimensions/journal/{id:[0-9]+}',                [\MyInvoice\Action\Accounting\DimensionAction::class, 'getJournal']);
            $g->put   ('/dimensions/journal/{id:[0-9]+}',                [\MyInvoice\Action\Accounting\DimensionAction::class, 'saveJournal']);
            $g->get   ('/dimensions/group',                              [\MyInvoice\Action\Accounting\DimensionAction::class, 'group']);
            $g->post  ('/dimensions/group',                              [\MyInvoice\Action\Accounting\DimensionAction::class, 'createGroup']);
            $g->put   ('/dimensions/group',                              [\MyInvoice\Action\Accounting\DimensionAction::class, 'updateGroup']);
            $g->delete('/dimensions/group',                              [\MyInvoice\Action\Accounting\DimensionAction::class, 'leaveGroup']);
            $g->get   ('/dimensions/prefill',                            [\MyInvoice\Action\Accounting\DimensionDefaultsAction::class, 'prefill']);
            // Kontační pravidla
            $g->get   ('/posting-rules',                            [PostingRuleAction::class, 'list']);
            // Srovnání kontací s analytickou osnovou. MUSÍ být nad {rule_key} — jinak by
            // se `chart-alignment` chytlo jako název pravidla (vzor matchuje i pomlčku).
            $g->get   ('/posting-rules/chart-alignment',            [PostingRuleAction::class, 'chartAlignment']);
            $g->post  ('/posting-rules/chart-alignment',            [PostingRuleAction::class, 'applyChartAlignment']);
            $g->put   ('/posting-rules/{rule_key:[A-Za-z0-9._-]+}', [PostingRuleAction::class, 'put']);
            // Pravidla klasifikace druhu výdaje (§DM) — předvyplňují expense_kind na řádku
            // přijaté faktury. Návrh je READ-ONLY: nic neúčtuje, uživatel ho potvrdí v editoru.
            $g->get   ('/expense-rules',                            [\MyInvoice\Action\Accounting\ExpenseClassificationRuleAction::class, 'list']);
            $g->get   ('/expense-rules/{id:[0-9]+}',                [\MyInvoice\Action\Accounting\ExpenseClassificationRuleAction::class, 'get']);
            $g->post  ('/expense-rules',                            [\MyInvoice\Action\Accounting\ExpenseClassificationRuleAction::class, 'create']);
            $g->put   ('/expense-rules/{id:[0-9]+}',                [\MyInvoice\Action\Accounting\ExpenseClassificationRuleAction::class, 'update']);
            $g->delete('/expense-rules/{id:[0-9]+}',                [\MyInvoice\Action\Accounting\ExpenseClassificationRuleAction::class, 'delete']);
            $g->get   ('/purchase-invoices/{id:[0-9]+}/expense-suggestions', [\MyInvoice\Action\Accounting\ExpenseClassificationRuleAction::class, 'suggestions']);
            // Pravidla výnosů (2217): účet položky vydané faktury podle kódu, textu nebo sazby.
            $g->get   ('/revenue-rules',                            [\MyInvoice\Action\Accounting\RevenueClassificationRuleAction::class, 'list']);
            $g->get   ('/revenue-rules/{id:[0-9]+}',                [\MyInvoice\Action\Accounting\RevenueClassificationRuleAction::class, 'get']);
            $g->post  ('/revenue-rules',                            [\MyInvoice\Action\Accounting\RevenueClassificationRuleAction::class, 'create']);
            $g->put   ('/revenue-rules/{id:[0-9]+}',                [\MyInvoice\Action\Accounting\RevenueClassificationRuleAction::class, 'update']);
            $g->delete('/revenue-rules/{id:[0-9]+}',                [\MyInvoice\Action\Accounting\RevenueClassificationRuleAction::class, 'delete']);
            // Karty evidence drobného majetku (§DM krok 3) — §28/5 ZoÚ a ČÚS 013 chtějí
            // evidenci majetku účtovaného rovnou do spotřeby. Karta NIC neúčtuje; náklad
            // na 501 vzniká už zaúčtováním dokladu podle expense_kind (1092).
            // KONKRÉTNÍ cesty PŘED generickým /small-assets/{id}.
            $g->get   ('/small-assets',                             [\MyInvoice\Action\Accounting\SmallAssetAction::class, 'list']);
            $g->post  ('/small-assets',                             [\MyInvoice\Action\Accounting\SmallAssetAction::class, 'create']);
            $g->post  ('/small-assets/{id:[0-9]+}/dispose',         [\MyInvoice\Action\Accounting\SmallAssetAction::class, 'dispose']);
            $g->post  ('/small-assets/{id:[0-9]+}/sell',            [\MyInvoice\Action\Accounting\SmallAssetAction::class, 'sell']);
            $g->post  ('/small-assets/{id:[0-9]+}/restore',         [\MyInvoice\Action\Accounting\SmallAssetAction::class, 'restore']);
            $g->get   ('/small-assets/{id:[0-9]+}',                 [\MyInvoice\Action\Accounting\SmallAssetAction::class, 'get']);
            $g->put   ('/small-assets/{id:[0-9]+}',                 [\MyInvoice\Action\Accounting\SmallAssetAction::class, 'update']);
            $g->delete('/small-assets/{id:[0-9]+}',                 [\MyInvoice\Action\Accounting\SmallAssetAction::class, 'delete']);
            $g->post  ('/purchase-invoices/{id:[0-9]+}/small-assets', [\MyInvoice\Action\Accounting\SmallAssetAction::class, 'generateFromPurchaseInvoice']);
            // Sestavy (Epic F2) — hlavní kniha, předvaha, opis účtu, výkazy, kategorie ÚJ.
            // GET = readonly+; PUT reporting-settings = účetní|admin (PermissionMiddleware + guard v Action).
            $g->get('/reports/general-ledger',                    [GeneralLedgerAction::class, 'get']);
            $g->get('/reports/general-ledger/export',             [GeneralLedgerAction::class, 'export']);
            $g->get('/reports/trial-balance',                     [TrialBalanceAction::class, 'get']);
            $g->get('/reports/trial-balance/export',              [TrialBalanceAction::class, 'export']);
            $g->get('/reports/account-statement/{accountId:[0-9]+}',        [AccountStatementAction::class, 'get']);
            $g->get('/reports/account-statement/{accountId:[0-9]+}/export', [AccountStatementAction::class, 'export']);
            $g->get('/reports/open-items-list',                   [\MyInvoice\Action\Accounting\Reports\OpenItemsAction::class, 'listing']);
            $g->get('/reports/open-items-list/export',            [\MyInvoice\Action\Accounting\Reports\OpenItemsAction::class, 'exportListing']);
            // Otevřené položky a párování řádků deníku (okruhy) na libovolném účtu.
            $g->post  ('/open-items/pairings/delete',                         [\MyInvoice\Action\Accounting\Reports\OpenItemsAction::class, 'delete']);
            $g->get   ('/open-items/pairings/{id:[0-9]+}',                    [\MyInvoice\Action\Accounting\Reports\OpenItemsAction::class, 'pairing']);
            $g->post  ('/open-items/pairings/{id:[0-9]+}/lines',              [\MyInvoice\Action\Accounting\Reports\OpenItemsAction::class, 'addLines']);
            $g->delete('/open-items/pairings/{id:[0-9]+}/lines/{entryId:[0-9]+}/{lineNo:[0-9]+}', [\MyInvoice\Action\Accounting\Reports\OpenItemsAction::class, 'removeLine']);
            $g->get   ('/open-items/{accountId:[0-9]+}',                      [\MyInvoice\Action\Accounting\Reports\OpenItemsAction::class, 'get']);
            $g->get   ('/open-items/{accountId:[0-9]+}/suggestions',          [\MyInvoice\Action\Accounting\Reports\OpenItemsAction::class, 'suggestions']);
            $g->post  ('/open-items/{accountId:[0-9]+}/suggestions/apply',    [\MyInvoice\Action\Accounting\Reports\OpenItemsAction::class, 'applySuggestions']);
            $g->post  ('/open-items/{accountId:[0-9]+}/pairings',             [\MyInvoice\Action\Accounting\Reports\OpenItemsAction::class, 'create']);
            $g->get('/reports/balance-sheet',                     [FinancialStatementAction::class, 'balanceSheet']);
            $g->get('/reports/balance-sheet/export',              [FinancialStatementAction::class, 'exportBalanceSheet']);
            $g->get('/reports/income-statement',                  [FinancialStatementAction::class, 'incomeStatement']);
            $g->get('/reports/income-statement/export',           [FinancialStatementAction::class, 'exportIncomeStatement']);
            $g->get('/reports/statement-accounts',                [FinancialStatementAction::class, 'accountView']);
            $g->get('/reports/statement-accounts/export',         [FinancialStatementAction::class, 'exportAccountView']);
            $g->get('/reports/statement-accounts/tax-estimate',   [\MyInvoice\Action\Accounting\Reports\YearEndTaxEstimateAction::class, 'get']);
            // VZZ v účelovém členění (vyhl. 500/2002 Sb., př. 2 část II, § 39b) — jiný výkaz
            // s jinými řádky, proto vlastní adresa, ne `?variant=` nad druhovým.
            $g->get('/reports/income-statement-by-function',        [FinancialStatementAction::class, 'incomeStatementByFunction']);
            $g->get('/reports/income-statement-by-function/export', [FinancialStatementAction::class, 'exportIncomeStatementByFunction']);
            $g->get('/reports/statement-function-map',              [FinancialStatementAction::class, 'functionMap']);
            $g->put('/reports/statement-function-map',              [FinancialStatementAction::class, 'setFunctionMapping']);
            // Výjimky mapování účtů do výkazů pro konkrétní firmu (splatnost, spřízněné osoby,
            // zařazení analytiky). Konkrétní cesty preview/suggestions před {id}.
            $g->get   ('/reports/statement-overrides',             [\MyInvoice\Action\Accounting\Reports\StatementOverrideAction::class, 'list']);
            $g->put   ('/reports/statement-overrides',             [\MyInvoice\Action\Accounting\Reports\StatementOverrideAction::class, 'save']);
            $g->post  ('/reports/statement-overrides',             [\MyInvoice\Action\Accounting\Reports\StatementOverrideAction::class, 'create']);
            $g->post  ('/reports/statement-overrides/preview',     [\MyInvoice\Action\Accounting\Reports\StatementOverrideAction::class, 'preview']);
            $g->get   ('/reports/statement-overrides/suggestions', [\MyInvoice\Action\Accounting\Reports\StatementOverrideAction::class, 'suggestions']);
            $g->post  ('/reports/statement-overrides/suggestions', [\MyInvoice\Action\Accounting\Reports\StatementOverrideAction::class, 'suggestFromUpload']);
            $g->put   ('/reports/statement-overrides/{id:[0-9]+}', [\MyInvoice\Action\Accounting\Reports\StatementOverrideAction::class, 'update']);
            $g->delete('/reports/statement-overrides/{id:[0-9]+}', [\MyInvoice\Action\Accounting\Reports\StatementOverrideAction::class, 'delete']);
            $g->get('/joint-allocations/keys',                    [\MyInvoice\Action\Accounting\JointAllocationAction::class, 'keys']);
            $g->post('/joint-allocations/keys',                   [\MyInvoice\Action\Accounting\JointAllocationAction::class, 'createKey']);
            $g->post('/joint-allocations/keys/{id:[0-9]+}/versions', [\MyInvoice\Action\Accounting\JointAllocationAction::class, 'createVersion']);
            $g->get('/joint-allocations/candidates',              [\MyInvoice\Action\Accounting\JointAllocationAction::class, 'candidates']);
            $g->get('/joint-allocations/revenue-proposal',        [\MyInvoice\Action\Accounting\JointAllocationAction::class, 'revenueProposal']);
            $g->post('/joint-allocations/preview',                [\MyInvoice\Action\Accounting\JointAllocationAction::class, 'preview']);
            $g->post('/joint-allocations/apply',                  [\MyInvoice\Action\Accounting\JointAllocationAction::class, 'apply']);
            $g->get('/joint-allocations/batches',                 [\MyInvoice\Action\Accounting\JointAllocationAction::class, 'batches']);
            $g->get('/joint-allocations/batches/{id:[0-9]+}',       [\MyInvoice\Action\Accounting\JointAllocationAction::class, 'detail']);
            $g->post('/joint-allocations/batches/{id:[0-9]+}/cancel', [\MyInvoice\Action\Accounting\JointAllocationAction::class, 'cancel']);
            $g->get('/reports/dimension-profit',                  \MyInvoice\Action\Accounting\Reports\DimensionProfitAction::class);
            $g->get('/reports/dimension-analytics',               [\MyInvoice\Action\Accounting\Reports\DimensionProfitAction::class, 'analytics']);
            $g->get('/reports/dimension-analytics/export',        [\MyInvoice\Action\Accounting\Reports\DimensionProfitAction::class, 'exportAnalytics']);
            $g->get('/reports/dimension-profit/export',           [\MyInvoice\Action\Accounting\Reports\DimensionProfitAction::class, 'export']);
            $g->get('/reports/dimension-cash-flow',               \MyInvoice\Action\Accounting\Reports\DimensionCashFlowAction::class);
            $g->get('/reports/dimension-cash-flow/export',        [\MyInvoice\Action\Accounting\Reports\DimensionCashFlowAction::class, 'export']);
            $g->get('/reports/saldo',                             [SaldoAction::class, 'get']);
            $g->get('/reports/saldo/export',                      [SaldoAction::class, 'export']);
            // Vyrovnání položky saldokonta zápisem v deníku (rozpad řádku na doklady).
            $g->get   ('/saldo-settlements/candidates',          [\MyInvoice\Action\Accounting\JournalSettlementAction::class, 'candidates']);
            $g->get   ('/saldo-settlements/residual-lines',      [\MyInvoice\Action\Accounting\JournalSettlementAction::class, 'residualLines']);
            $g->get   ('/saldo-settlements/suggestions',         [\MyInvoice\Action\Accounting\JournalSettlementAction::class, 'suggestions']);
            $g->post  ('/saldo-settlements',                     [\MyInvoice\Action\Accounting\JournalSettlementAction::class, 'create']);
            $g->post  ('/saldo-settlements/other-item',          [\MyInvoice\Action\Accounting\JournalSettlementAction::class, 'createOtherItem']);
            $g->delete('/saldo-settlements/{id:[0-9]+}',         [\MyInvoice\Action\Accounting\JournalSettlementAction::class, 'delete']);
            $g->get   ('/saldo-settlements/advance-candidates',  [\MyInvoice\Action\Accounting\JournalSettlementAction::class, 'advanceCandidates']);
            $g->post  ('/saldo-settlements/advance-deductions',  [\MyInvoice\Action\Accounting\JournalSettlementAction::class, 'createAdvanceDeductions']);
            $g->delete('/saldo-settlements/advance-deductions/{doc_type:invoice|purchase_invoice}/{id:[0-9]+}', [\MyInvoice\Action\Accounting\JournalSettlementAction::class, 'deleteAdvanceDeduction']);
            // Kontrola souběhu se starým účetním programem (měsíční rekonciliace K1, K5–K13).
            $g->get   ('/parallel-run/sources',                            [\MyInvoice\Action\Accounting\ParallelRunAction::class, 'sources']);
            $g->get   ('/parallel-run/backups',                            [\MyInvoice\Action\Accounting\ParallelRunAction::class, 'backups']);
            $g->get   ('/parallel-run/checks',                             [\MyInvoice\Action\Accounting\ParallelRunAction::class, 'list']);
            $g->post  ('/parallel-run/checks',                             [\MyInvoice\Action\Accounting\ParallelRunAction::class, 'create']);
            $g->get   ('/parallel-run/checks/{id:[0-9]+}',                 [\MyInvoice\Action\Accounting\ParallelRunAction::class, 'get']);
            $g->get   ('/parallel-run/checks/{id:[0-9]+}/export',          [\MyInvoice\Action\Accounting\ParallelRunAction::class, 'export']);
            $g->put   ('/parallel-run/checks/{id:[0-9]+}/classification',  [\MyInvoice\Action\Accounting\ParallelRunAction::class, 'classify']);
            $g->post  ('/parallel-run/checks/{id:[0-9]+}/close',           [\MyInvoice\Action\Accounting\ParallelRunAction::class, 'close']);
            $g->post  ('/parallel-run/checks/{id:[0-9]+}/reopen',          [\MyInvoice\Action\Accounting\ParallelRunAction::class, 'reopen']);
            $g->delete('/parallel-run/checks/{id:[0-9]+}',                 [\MyInvoice\Action\Accounting\ParallelRunAction::class, 'delete']);
            // Kontrola úplnosti dokladů proti bance (REAL_data_followup_UX.md E) — read-only
            // report: bankovní pohyby bez dokladu po prahu X dní (§24/1) + doklady po splatnosti.
            $g->get('/reports/document-completeness',             [\MyInvoice\Action\Accounting\Reports\DocumentCompletenessAction::class, 'get']);
            // Nevyúčtované zálohy (vydané proformy a přijaté zálohy bez vyúčtování konečnou fakturou).
            $g->get('/reports/unsettled-advances',                [\MyInvoice\Action\Accounting\Reports\UnsettledAdvancesAction::class, 'get']);
            $g->get('/reports/unsettled-advances/export',         [\MyInvoice\Action\Accounting\Reports\UnsettledAdvancesAction::class, 'export']);
            // Inventarizace rozvahových účtů (§29–30 ZoÚ, T2) — soupis účtů tříd 0–4 s KZ
            // k rozvahovému dni + doložení + prostor pro podpis (REAL_data_followup_UX.md T2).
            $g->get('/reports/balance-inventory',                 [BalanceInventoryAction::class, 'get']);
            $g->get('/reports/balance-inventory/export',          [BalanceInventoryAction::class, 'export']);
            $g->get('/reports/balance-inventory/account/{accountId:[0-9]+}', [BalanceInventoryAction::class, 'account']);
            // § 18 odst. 2 ZoÚ — přehled o peněžních tocích a o změnách vlastního kapitálu.
            // U velké a střední ÚJ (a u každé s povinným auditem) jsou povinnou součástí
            // závěrky stejně jako rozvaha a výsledovka.
            $g->get('/reports/section18-statements',
                [\MyInvoice\Action\Accounting\Reports\Section18StatementsAction::class, 'get']);
            $g->get('/reports/section18-statements/export',
                [\MyInvoice\Action\Accounting\Reports\Section18StatementsAction::class, 'export']);
            // Sestavy drobného majetku (§DM) — soupis k datu je podklad účetní
            // k inventarizaci (§28/5 ZoÚ), rozpis 501 sedí na hlavní knihu (501.100/501.200).
            $g->get('/reports/small-assets/inventory',                  [SmallAssetReportAction::class, 'inventory']);
            $g->get('/reports/small-assets/inventory/export',           [SmallAssetReportAction::class, 'exportInventory']);
            $g->get('/reports/small-assets/movements',                  [SmallAssetReportAction::class, 'movements']);
            $g->get('/reports/small-assets/movements/export',           [SmallAssetReportAction::class, 'exportMovements']);
            $g->get('/reports/small-assets/expense-breakdown',          [SmallAssetReportAction::class, 'expenseBreakdown']);
            $g->get('/reports/small-assets/expense-breakdown/export',   [SmallAssetReportAction::class, 'exportExpenseBreakdown']);
            // Měsíční přehled klientovi (Fáze F, audit 2026-07, P3) — PDF balíček nad
            // existujícími sestavami + odeslání e-mailem/archivace do DMS.
            $g->get ('/reports/monthly-report/preview',           [MonthlyReportAction::class, 'preview']);
            $g->get ('/reports/monthly-report/download',          [MonthlyReportAction::class, 'download']);
            $g->post('/reports/monthly-report/send',              [MonthlyReportAction::class, 'send']);
            $g->get ('/reports/monthly-report/history',           [MonthlyReportAction::class, 'history']);
            // Export deníku (audit 2026-07) — filtry shodné s GET /journal, viz JournalAction::export.
            $g->get('/reports/journal/export',                    [JournalAction::class, 'export']);
            $g->get('/reports/journal/document-list',             [JournalAction::class, 'documentList']);
            // Balíček podkladů k vyúčtování (#356): ZIP se soupiskou, originály a kontrolním seznamem.
            $g->post  ('/reports/journal/document-package/start',                     [\MyInvoice\Action\Accounting\JournalDocumentPackageAction::class, 'start']);
            $g->get   ('/reports/journal/document-package/jobs',                      [\MyInvoice\Action\Accounting\JournalDocumentPackageAction::class, 'list']);
            $g->get   ('/reports/journal/document-package/jobs/{id:[0-9]+}',          [\MyInvoice\Action\Accounting\JournalDocumentPackageAction::class, 'status']);
            $g->get   ('/reports/journal/document-package/jobs/{id:[0-9]+}/download', [\MyInvoice\Action\Accounting\JournalDocumentPackageAction::class, 'download']);
            $g->post  ('/reports/journal/document-package/jobs/{id:[0-9]+}/cancel',   [\MyInvoice\Action\Accounting\JournalDocumentPackageAction::class, 'cancel']);
            $g->delete('/reports/journal/document-package/jobs/{id:[0-9]+}',          [\MyInvoice\Action\Accounting\JournalDocumentPackageAction::class, 'delete']);
            // Mzdový list (§38j ZDP) — roční evidence za zaměstnance z payroll_monthly_records (1105).
            $g->get('/reports/payroll-sheet',                     [PayrollSheetAction::class, 'export']);
            $g->get('/reports/entity-category',                   [EntityCategoryAction::class, 'get']);
            $g->get('/reporting-settings',                        [ReportingSettingsAction::class, 'get']);
            // Nezávazný podklad k výnosům obchodního modelu: návrh podle CZ-NACE
            // a obraty nabízených řádků. Vlastní routa, protože kvůli obratům
            // sestavuje celý VZZ — to nesmí platit každé čtení nastavení.
            $g->get('/reporting-settings/net-turnover-hints',     [ReportingSettingsAction::class, 'netTurnoverHints']);
            $g->put('/reporting-settings',                        [ReportingSettingsAction::class, 'update']);
            // Průměrný přepočtený počet zaměstnanců období: uložený údaj + návrh ze mzdové evidence.
            $g->get('/periods/{id:[0-9]+}/average-employees',     [\MyInvoice\Action\Accounting\Reports\AverageEmployeesAction::class, 'get']);
            $g->put('/periods/{id:[0-9]+}/average-employees',     [\MyInvoice\Action\Accounting\Reports\AverageEmployeesAction::class, 'update']);
            // Příloha k účetní závěrce (§ 18/1/c ZoÚ, § 39/39a/39b vyhl. 500/2002) —
            // rozsah sekcí se stupňuje podle kategorie účetní jednotky a povinného auditu.
            $g->get('/periods/{id:[0-9]+}/statement-notes',
                [\MyInvoice\Action\Accounting\Reports\StatementNotesAction::class, 'get']);
            $g->put('/periods/{id:[0-9]+}/statement-notes/{section:[a-z0-9_]+}',
                [\MyInvoice\Action\Accounting\Reports\StatementNotesAction::class, 'save']);
            $g->post('/periods/{id:[0-9]+}/statement-notes/carry-over',
                [\MyInvoice\Action\Accounting\Reports\StatementNotesAction::class, 'carryOver']);
            // Interní doklad zúčtování DPH (migrace 1332). Primární spouštěč je PODÁNÍ
            // přiznání (VatClearingTrigger); tohle je ruční cesta z agendy DPH s náhledem
            // před zápisem. GET = náhled (accounting READ), POST = zaúčtování (journal.post).
            $g->get ('/vat-clearing',                             [\MyInvoice\Action\Accounting\VatClearingAction::class, 'preview']);
            $g->post('/vat-clearing',                             [\MyInvoice\Action\Accounting\VatClearingAction::class, 'run']);
            // Náhled vyrovnání po obdobích (sdílený s dialogem podání mimo MyÚčto) a zaúčtování
            // vybraných období z kontroly uzávěrky; server zaúčtuje jen post/recompute.
            $g->get ('/vat-clearing/assessment',                  [\MyInvoice\Action\Accounting\VatClearingAction::class, 'assessment']);
            $g->post('/vat-clearing/assessment',                  [\MyInvoice\Action\Accounting\VatClearingAction::class, 'applyAssessment']);
            // Měkký zámek účtování k datu (B8). GET = readonly+; PUT = admin-only
            // (není v route permission rules → PermissionMiddleware fallback admin; Action self-check requireAdmin).
            $g->get('/period-lock',                               [PeriodLockAction::class, 'get']);
            $g->put('/period-lock',                               [PeriodLockAction::class, 'update']);
            // Kurzový režim firmy (§24/7 ZoÚ — pevný kurz). GET readonly+, zápisy účetní|admin.
            $g->get   ('/fx-rate-settings',                       [\MyInvoice\Action\Accounting\FxRateSettingsAction::class, 'get']);
            $g->put   ('/fx-rate-settings',                       [\MyInvoice\Action\Accounting\FxRateSettingsAction::class, 'updateMode']);
            $g->get   ('/fx-rate-settings/cnb-prefill',           [\MyInvoice\Action\Accounting\FxRateSettingsAction::class, 'cnbPrefill']);
            $g->put   ('/fx-rate-settings/annual-period',         [\MyInvoice\Action\Accounting\FxRateSettingsAction::class, 'setAnnualPeriod']);
            $g->put   ('/fx-rate-settings/rates',                 [\MyInvoice\Action\Accounting\FxRateSettingsAction::class, 'upsertRate']);
            $g->delete('/fx-rate-settings/rates/{id:[0-9]+}',     [\MyInvoice\Action\Accounting\FxRateSettingsAction::class, 'deleteRate']);
            // Role účtů (PHM, DPH, OSS, mzdy …): na který účet role ukazuje a zda mu odpovídá
            // název. Zapisovat jde jen role z nastavení účetnictví. GET readonly+, zápis účetní|admin.
            $g->get('/account-roles',                             [\MyInvoice\Action\Accounting\AccountRolesAction::class, 'list']);
            $g->put('/account-roles/{role:[a-z_.]+}',             [\MyInvoice\Action\Accounting\AccountRolesAction::class, 'update']);
            // Repo sazba ČNB (číselník pro úrok z prodlení, NV 351/2013). GET readonly+, zápisy účetní|admin.
            $g->get   ('/repo-rates',                             [\MyInvoice\Action\Accounting\CnbRepoRateAction::class, 'get']);
            $g->put   ('/repo-rates',                             [\MyInvoice\Action\Accounting\CnbRepoRateAction::class, 'upsert']);
            $g->delete('/repo-rates/{date:\d{4}-\d{2}-\d{2}}',    [\MyInvoice\Action\Accounting\CnbRepoRateAction::class, 'delete']);
            // Vzájemné zápočty (Fáze F). Specifické cesty PŘED generickým /offsets/{id}.
            $g->get   ('/offsets',                                [\MyInvoice\Action\Accounting\OffsetAction::class, 'list']);
            $g->post  ('/offsets',                                [\MyInvoice\Action\Accounting\OffsetAction::class, 'create']);
            $g->get   ('/offsets/partners',                       [\MyInvoice\Action\Accounting\OffsetAction::class, 'partners']);
            $g->get   ('/offsets/open',                           [\MyInvoice\Action\Accounting\OffsetAction::class, 'open']);
            $g->get   ('/offsets/{id:[0-9]+}',                    [\MyInvoice\Action\Accounting\OffsetAction::class, 'get']);
            $g->post  ('/offsets/{id:[0-9]+}/confirm',            [\MyInvoice\Action\Accounting\OffsetAction::class, 'confirm']);
            $g->post  ('/offsets/{id:[0-9]+}/cancel',             [\MyInvoice\Action\Accounting\OffsetAction::class, 'cancel']);
            $g->get   ('/offsets/{id:[0-9]+}/pdf',                [\MyInvoice\Action\Accounting\OffsetAction::class, 'pdf']);
            // Úhrada faktury zápočtem proti zvolenému účtu (355/365) — mini-epic „úhrada jinak".
            $g->get   ('/settlements',                            [\MyInvoice\Action\Accounting\InvoiceSettlementAction::class, 'list']);
            $g->post  ('/settlements',                            [\MyInvoice\Action\Accounting\InvoiceSettlementAction::class, 'create']);
            $g->post  ('/settlements/{id:[0-9]+}/cancel',         [\MyInvoice\Action\Accounting\InvoiceSettlementAction::class, 'cancel']);
            // Doúčtování zápočtu bez zápisu (daňová evidence, hromadné přeúčtování deníku).
            $g->post  ('/settlements/{id:[0-9]+}/post',           [\MyInvoice\Action\Accounting\InvoiceSettlementAction::class, 'post']);
            // Majetek a odpisy (Epic F3). Specifické cesty PŘED generickým /assets/{id}.
            $g->get   ('/assets',                                   [AssetAction::class, 'list']);
            $g->post  ('/assets',                                   [AssetAction::class, 'create']);
            $g->get   ('/assets/purchase-candidates',               [AssetAction::class, 'purchaseCandidates']);
            $g->get   ('/assets/taken-over-drafts',                 [\MyInvoice\Action\Accounting\Assets\TakenOverDraftAction::class, 'preview']);
            $g->post  ('/assets/taken-over-drafts/activate',        [\MyInvoice\Action\Accounting\Assets\TakenOverDraftAction::class, 'activate']);
            $g->post  ('/assets/depreciations/book',                [DepreciationAction::class, 'bookYear']);
            $g->get   ('/assets/account-summary',                   [\MyInvoice\Action\Accounting\Assets\AssetAccountSummaryAction::class, 'candidates']);
            $g->post  ('/assets/account-summary',                   [\MyInvoice\Action\Accounting\Assets\AssetAccountSummaryAction::class, 'sync']);
            $g->get   ('/assets/{id:[0-9]+}',                       [AssetAction::class, 'get']);
            $g->put   ('/assets/{id:[0-9]+}',                       [AssetAction::class, 'update']);
            $g->delete('/assets/{id:[0-9]+}',                       [AssetAction::class, 'delete']);
            $g->get   ('/assets/{id:[0-9]+}/depreciation-plan',     [DepreciationAction::class, 'plan']);
            $g->get   ('/assets/{id:[0-9]+}/depreciation-card',     [AssetAction::class, 'depreciationCard']);
            $g->post  ('/assets/{id:[0-9]+}/put-into-use',          [AssetLifecycleAction::class, 'putIntoUse']);
            $g->post  ('/assets/{id:[0-9]+}/put-into-use/revert',   [AssetLifecycleAction::class, 'revertPutIntoUse']);
            $g->post  ('/assets/{id:[0-9]+}/improvements',          [AssetLifecycleAction::class, 'addImprovement']);
            $g->delete('/assets/{id:[0-9]+}/improvements/{impId:[0-9]+}', [AssetLifecycleAction::class, 'deleteImprovement']);
            $g->get   ('/assets/{id:[0-9]+}/vat-adjustment',        [AssetLifecycleAction::class, 'vatAdjustment']);
            $g->put   ('/assets/{id:[0-9]+}/vat-adjustment',        [AssetLifecycleAction::class, 'saveVatAdjustment']);
            $g->post  ('/assets/{id:[0-9]+}/dispose',               [AssetLifecycleAction::class, 'dispose']);
            $g->post  ('/assets/{id:[0-9]+}/dispose/revert',        [AssetLifecycleAction::class, 'revertDisposal']);
            $g->post('/assets/{id:[0-9]+}/depreciation/revision/preview', [DepreciationAction::class, 'previewRevision']);
            $g->post('/assets/{id:[0-9]+}/depreciation/revision', [DepreciationAction::class, 'revise']);
            $g->post  ('/assets/{id:[0-9]+}/depreciation/pause',    [DepreciationAction::class, 'pause']);
            $g->delete('/assets/{id:[0-9]+}/depreciation/pause/{year:[0-9]+}', [DepreciationAction::class, 'unpause']);
            $g->post  ('/assets/{id:[0-9]+}/depreciation/tax-override', [DepreciationAction::class, 'overrideTax']);
            $g->delete('/assets/{id:[0-9]+}/depreciation/tax-override/{year:[0-9]+}', [DepreciationAction::class, 'clearTaxOverride']);
            // Uzávěrka období (Epic F4). Segmenty se s /periods/{id}/status nekryjí;
            // celá rodina closing/close/open-next/revert běží na právu accounting.periods.close
            // (RoutePermissionMap + Action requireClose), /status na accounting.periods.manage.
            $g->get   ('/periods/{id:[0-9]+}/closing',                          [ClosingAction::class, 'state']);
            $g->get('/nonprofit-capital', [\MyInvoice\Action\Nonprofit\CapitalAction::class, 'read']);
            $g->get('/periods/{id:[0-9]+}/nonprofit-capital/choices', [\MyInvoice\Action\Nonprofit\CapitalAction::class, 'choices']);
            $g->post('/nonprofit-capital/preview', [\MyInvoice\Action\Nonprofit\CapitalAction::class, 'preview']);
            $g->post('/nonprofit-capital/confirm', [\MyInvoice\Action\Nonprofit\CapitalAction::class, 'confirm']);
            $g->get('/nonprofit-funding', [\MyInvoice\Action\Nonprofit\FundingAction::class, 'read']);
            $g->get('/nonprofit-funding/document-list', [\MyInvoice\Action\Nonprofit\FundingDocumentListAction::class, 'confirmed']);
            $g->post('/nonprofit-funding/document-package/start', [\MyInvoice\Action\Accounting\JournalDocumentPackageAction::class, 'startFundingConfirmed']);
            $g->get('/periods/{id:[0-9]+}/nonprofit-funding/choices', [\MyInvoice\Action\Nonprofit\FundingAction::class, 'choices']);
            $g->post('/periods/{id:[0-9]+}/nonprofit-funding/preview', [\MyInvoice\Action\Nonprofit\FundingAction::class, 'preview']);
            $g->post('/periods/{id:[0-9]+}/nonprofit-funding/confirm', [\MyInvoice\Action\Nonprofit\FundingAction::class, 'confirm']);
            // Pracovní evidence čerpání dotací (#403): interní, jen relace; čtení accounting READ, zápis accounting WRITE.
            $g->get('/periods/{id:[0-9]+}/funding-work', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'overview']);
            $g->get('/periods/{id:[0-9]+}/funding-work/totals', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'sourceTotals']);
            $g->get('/periods/{id:[0-9]+}/funding-work/choices', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'choices']);
            $g->get('/periods/{id:[0-9]+}/funding-work/sources/{sid:[0-9]+}/income-candidates', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'incomeCandidates']);
            $g->post('/periods/{id:[0-9]+}/funding-work/sources', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'create']);
            $g->get('/periods/{id:[0-9]+}/funding-work/sources/{sid:[0-9]+}', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'detail']);
            $g->get('/periods/{id:[0-9]+}/funding-work/sources/{sid:[0-9]+}/confirmed-prefill', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'prefill']);
            $g->get('/periods/{id:[0-9]+}/funding-work/sources/{sid:[0-9]+}/document-list', [\MyInvoice\Action\Nonprofit\FundingDocumentListAction::class, 'work']);
            $g->post('/periods/{id:[0-9]+}/funding-work/sources/{sid:[0-9]+}/document-package/start', [\MyInvoice\Action\Accounting\JournalDocumentPackageAction::class, 'startFundingWork']);
            $g->post('/periods/{id:[0-9]+}/funding-work/sources/preview', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'preview']);
            $g->put('/periods/{id:[0-9]+}/funding-work/sources/{sid:[0-9]+}', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'update']);
            $g->put('/periods/{id:[0-9]+}/funding-work/sources/{sid:[0-9]+}/exceptions', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'saveException']);
            $g->post('/periods/{id:[0-9]+}/funding-work/exceptions/{xid:[0-9]+}/remove', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'removeException']);
            $g->post('/periods/{id:[0-9]+}/funding-work/sources/{sid:[0-9]+}/cancel', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'cancel']);
            $g->post('/periods/{id:[0-9]+}/funding-work/sources/{sid:[0-9]+}/incomes', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'addIncomes']);
            $g->get('/periods/{id:[0-9]+}/funding-work/sources/{sid:[0-9]+}/cost-candidates', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'costCandidates']);
            $g->post('/periods/{id:[0-9]+}/funding-work/sources/{sid:[0-9]+}/allocations', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'allocate']);
            $g->post('/periods/{id:[0-9]+}/funding-work/incomes/{iid:[0-9]+}/remove', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'removeIncome']);
            $g->post('/periods/{id:[0-9]+}/funding-work/incomes/{iid:[0-9]+}/relink', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'relinkIncome']);
            $g->put('/periods/{id:[0-9]+}/funding-work/allocations/{aid:[0-9]+}', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'updateAllocation']);
            $g->post('/periods/{id:[0-9]+}/funding-work/allocations/{aid:[0-9]+}/remove', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'removeAllocation']);
            $g->post('/periods/{id:[0-9]+}/funding-work/allocations/{aid:[0-9]+}/relink', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'relinkAllocation']);
            $g->get('/periods/{id:[0-9]+}/funding-work/cost-lines/{lid:[0-9]+}/allocations', [\MyInvoice\Action\Nonprofit\FundingWorkAction::class, 'costLine']);
            $g->get('/periods/{id:[0-9]+}/nonprofit-legal-profile', [\MyInvoice\Action\Accounting\Closing\NonprofitDppoAction::class, 'profile']);
            $g->post('/periods/{id:[0-9]+}/nonprofit-legal-profile/confirm', [\MyInvoice\Action\Accounting\Closing\NonprofitDppoAction::class, 'confirmProfile']);
            $g->post('/periods/{id:[0-9]+}/nonprofit-legal-profile/readiness', [\MyInvoice\Action\Accounting\Closing\NonprofitDppoAction::class, 'readiness']);
            $g->get('/nonprofit-dppo/acceptance', [\MyInvoice\Action\Accounting\Closing\NonprofitDppoAction::class, 'acceptance']);
            $g->post('/nonprofit-dppo/acceptance/{operation:accept|revoke}', [\MyInvoice\Action\Accounting\Closing\NonprofitDppoAction::class, 'changeAcceptance']);
            $g->get('/nonprofit-membership/members', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'members']);
            $g->get('/nonprofit-membership/members/export', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'exportMembers']);
            $g->post('/nonprofit-membership/members/import', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'importMembers']);
            $g->get('/nonprofit-membership/titles', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'titles']);
            $g->post('/nonprofit-membership/members/selection-check', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'selectionCheck']);
            $g->get('/nonprofit-membership/bank-candidates', [\MyInvoice\Action\Nonprofit\MembershipBankMatchAction::class, 'candidates']);
            $g->post('/nonprofit-membership/bank-match', [\MyInvoice\Action\Nonprofit\MembershipBankMatchAction::class, 'match']);
            $g->get('/nonprofit-membership/rates', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'rates']);
            $g->get('/nonprofit-membership/batches', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'batches']);
            $g->get('/nonprofit-membership/batches/{id:[0-9]+}', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'batch']);
            $g->post('/nonprofit-membership/batches', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'createBatch']);
            $g->post('/nonprofit-membership/batches/{id:[0-9]+}/prepare', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'prepareBatch']);
            $g->post('/nonprofit-membership/batches/{id:[0-9]+}/confirm', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'confirmBatch']);
            $g->post('/nonprofit-membership/batches/{id:[0-9]+}/cancel', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'cancelBatch']);
            $g->post('/nonprofit-membership/batches/{id:[0-9]+}/renew-preview', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'renewBatchPreview']);
            $g->get('/nonprofit-membership/rates/{id:[0-9]+}', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'rate']);
            $g->post('/nonprofit-membership/rates', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'createRate']);
            $g->put('/nonprofit-membership/rates/{id:[0-9]+}', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'updateRate']);
            $g->get('/nonprofit-membership/members/{id:[0-9]+}', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'member']);
            $g->get('/nonprofit-membership/claims/{id:[0-9]+}', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'claim']);
            $g->get('/periods/{id:[0-9]+}/nonprofit-membership/reconciliation', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'reconciliation']);
            $g->post('/nonprofit-membership/members', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'createMember']);
            $g->post('/nonprofit-membership/members/{id:[0-9]+}/revisions', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'appendRevision']);
            $g->put('/nonprofit-membership/members/{id:[0-9]+}', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'updateMember']);
            $g->delete('/nonprofit-membership/members/{id:[0-9]+}', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'deleteMember']);
            // Kontakt člena (e-mail, telefon na kartě kontaktu) a upomínky neuhrazených členských předpisů.
            $g->put('/nonprofit-membership/members/{id:[0-9]+}/contact', [\MyInvoice\Action\Nonprofit\MembershipReminderAction::class, 'updateContact']);
            $g->post('/nonprofit-membership/reminders/preview', [\MyInvoice\Action\Nonprofit\MembershipReminderAction::class, 'preview']);
            $g->post('/nonprofit-membership/reminders/send', [\MyInvoice\Action\Nonprofit\MembershipReminderAction::class, 'send']);
            $g->get('/nonprofit-membership/reminder-settings', [\MyInvoice\Action\Nonprofit\MembershipReminderAction::class, 'settings']);
            $g->put('/nonprofit-membership/reminder-settings', [\MyInvoice\Action\Nonprofit\MembershipReminderAction::class, 'saveSettings']);
            // Výmaz osobních údajů bývalých členů (#321, krok 10); konkrétní cesty před `{id}`.
            $g->get('/nonprofit-membership/erasure/assessment', [\MyInvoice\Action\Nonprofit\MembershipErasureAction::class, 'assessment']);
            $g->get('/nonprofit-membership/erasure', [\MyInvoice\Action\Nonprofit\MembershipErasureAction::class, 'proposals']);
            $g->post('/nonprofit-membership/erasure', [\MyInvoice\Action\Nonprofit\MembershipErasureAction::class, 'create']);
            $g->get('/nonprofit-membership/erasure/{id:[0-9]+}', [\MyInvoice\Action\Nonprofit\MembershipErasureAction::class, 'proposal']);
            $g->post('/nonprofit-membership/erasure/{id:[0-9]+}/approve', [\MyInvoice\Action\Nonprofit\MembershipErasureAction::class, 'approve']);
            $g->post('/nonprofit-membership/erasure/{id:[0-9]+}/revoke', [\MyInvoice\Action\Nonprofit\MembershipErasureAction::class, 'revoke']);
            $g->post('/nonprofit-membership/erasure/{id:[0-9]+}/reject', [\MyInvoice\Action\Nonprofit\MembershipErasureAction::class, 'reject']);
            $g->post('/nonprofit-membership/erasure/{id:[0-9]+}/execute', [\MyInvoice\Action\Nonprofit\MembershipErasureAction::class, 'execute']);
            $g->post('/nonprofit-membership/members/{id:[0-9]+}/revisions/{revisionId:[0-9]+}/void', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'voidRevision']);
            $g->post('/nonprofit-membership/charges/preview', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'preview']);
            $g->post('/nonprofit-membership/charges/confirm', [\MyInvoice\Action\Nonprofit\MembershipAction::class, 'confirm']);
            $g->get('/nonprofit-tax-savings', [\MyInvoice\Action\Accounting\Closing\NonprofitDppoAction::class, 'savings']);
            $g->post('/nonprofit-tax-savings/sources/{id:[0-9]+}/preview', [\MyInvoice\Action\Accounting\Closing\NonprofitDppoAction::class, 'previewUse']);
            $g->post('/nonprofit-tax-savings/sources/{id:[0-9]+}/confirm', [\MyInvoice\Action\Accounting\Closing\NonprofitDppoAction::class, 'confirmUse']);
            $g->post('/nonprofit-tax-savings/sources/{id:[0-9]+}/events/{event:[0-9]+}/reverse-preview', [\MyInvoice\Action\Accounting\Closing\NonprofitDppoAction::class, 'previewReverse']);
            $g->post('/nonprofit-tax-savings/sources/{id:[0-9]+}/events/{event:[0-9]+}/reverse-confirm', [\MyInvoice\Action\Accounting\Closing\NonprofitDppoAction::class, 'confirmReverse']);
            $g->get('/periods/{id:[0-9]+}/nonprofit-tax', [\MyInvoice\Action\Accounting\Closing\NonprofitTaxAssessmentAction::class, 'read']);
            $g->get('/periods/{id:[0-9]+}/nonprofit-tax/history', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'history']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/source', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'source']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/draft', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'open']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/draft', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'currentDraft']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'getDraft']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/reset', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'reset']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/legal-profile', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'pinLegalProfile']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/restore-preview', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'restorePreview']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/restore-previews/{token:[a-f0-9]{64}}/{kind:[a-z_]+}', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'restorePreviewPage']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/restore', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'restore']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/proposals', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'proposals']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/proposals/resolve', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'resolveProposals']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/period-records', [\MyInvoice\Action\Accounting\Closing\J6PeriodRecordAction::class, 'list']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/period-records/{recordId:[0-9]+}/history', [\MyInvoice\Action\Accounting\Closing\J6PeriodRecordAction::class, 'history']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/period-records/cancel', [\MyInvoice\Action\Accounting\Closing\J6PeriodRecordAction::class, 'cancel']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/period-records/vanished', [\MyInvoice\Action\Accounting\Closing\J6PeriodRecordAction::class, 'vanished']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/period-records/{mode:save|apply}-plan', [\MyInvoice\Action\Accounting\Closing\J6PeriodRecordAction::class, 'plan']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/period-records/{mode:save|apply}', [\MyInvoice\Action\Accounting\Closing\J6PeriodRecordAction::class, 'write']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/period-funding/missing', [\MyInvoice\Action\Accounting\Closing\J6PeriodFundingAction::class, 'missing']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/funding-takeover-plan', [\MyInvoice\Action\Accounting\Closing\J6PeriodFundingAction::class, 'takeoverPlan']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/funding-takeover', [\MyInvoice\Action\Accounting\Closing\J6PeriodFundingAction::class, 'takeover']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/period-funding/take-plan', [\MyInvoice\Action\Accounting\Closing\J6PeriodFundingAction::class, 'takePlan']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/period-funding/take', [\MyInvoice\Action\Accounting\Closing\J6PeriodFundingAction::class, 'take']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/period-funding/{kind:pool|link}/{mode:save|apply}-plan', [\MyInvoice\Action\Accounting\Closing\J6PeriodFundingAction::class, 'plan']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/period-funding/{kind:pool|link}/{mode:save|apply}', [\MyInvoice\Action\Accounting\Closing\J6PeriodFundingAction::class, 'write']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/source', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'draftSource']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/source-groups', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'sourceGroups']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/source-groups/rows', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'sourceGroupRows']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/source-groups/check', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'sourceGroupCheck']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/receipt-candidates', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'receiptCandidates']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/{collection:decisions|activities|funding-pools|funding-links}', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'collection']);
            $g->patch('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/{collection:decisions|activities|funding-pools|funding-links}', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'patch']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/funding-pools/{poolKind:revenue|expense}/{anchor}/members', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'members']);
            $g->patch('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/funding-pools/{poolKind:revenue|expense}/{anchor}/members', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'patchMembers']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/preview', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'preview']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/previews/{token:[a-f0-9]{64}}/{kind:decision|result|coverage|usage|funding_reference|funding_history|activity}', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'previewPage']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/confirm', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'confirm']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/summary', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'periodSummary']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/source-findings', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'sourceFindings']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/source-findings/lines', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'sourceFindingLines']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/source-classification', [\MyInvoice\Action\Accounting\Closing\NonprofitSourceClassificationAction::class, 'list']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/source-classification/preview', [\MyInvoice\Action\Accounting\Closing\NonprofitSourceClassificationAction::class, 'preview']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/source-classification', [\MyInvoice\Action\Accounting\Closing\NonprofitSourceClassificationAction::class, 'apply']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/drafts/{draftId:[0-9]+}/source-summary', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'draftSourceSummary']);
            $g->get('/periods/{periodId:[0-9]+}/nonprofit-tax/assessments/{assessmentId:[0-9]+}/source', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'assessmentSource']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/assessments/{assessmentId:[0-9]+}/withdraw', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'withdraw']);
            $g->post('/periods/{periodId:[0-9]+}/nonprofit-tax/assessments/{assessmentId:[0-9]+}/convert', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'convertLegacy']);
            $g->post('/periods/{id:[0-9]+}/nonprofit-tax/preview', [\MyInvoice\Action\Accounting\Closing\NonprofitTaxAssessmentAction::class, 'preview']);
            $g->post('/periods/{id:[0-9]+}/nonprofit-tax/confirm', [\MyInvoice\Action\Accounting\Closing\NonprofitTaxAssessmentAction::class, 'confirm']);
            $g->post('/periods/{id:[0-9]+}/nonprofit-tax/withdraw', [\MyInvoice\Action\Accounting\Closing\NonprofitTaxAssessmentAction::class, 'withdraw']);
            $g->get('/nonprofit-tax-assessments/{assessmentId:[0-9]+}', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'summary']);
            $g->get('/nonprofit-tax-assessments/{assessmentId:[0-9]+}/{kind:source|decision|result|coverage|usage}', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'frozenPage']);
            $g->get('/nonprofit-tax-assessments/{assessmentId:[0-9]+}/export', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'export']);
            $g->get('/nonprofit-tax-assessments/{assessmentId:[0-9]+}/summary.{format:pdf|xlsx}', [\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'document']);
            $g->get('/nonprofit-tax-assessments/{assessmentId:[0-9]+}/export.pdf', [\MyInvoice\Action\Accounting\Closing\NonprofitTaxAssessmentAction::class, 'exportPdf']);
            $g->get('/nonprofit-tax-assessments/{assessmentId:[0-9]+}/export.xlsx', [\MyInvoice\Action\Accounting\Closing\NonprofitTaxAssessmentAction::class, 'exportXlsx']);
            $g->get   ('/periods/{id:[0-9]+}/monthly-check',                    [ClosingAction::class, 'monthlyCheck']);
            // CSV export nálezů jedné kontroly — BEZ stropu (náhled je capnutý na 50).
            // Sdílí ho uzávěrkový průvodce i měsíční kontrola, protože obě stavějí
            // tytéž kontroly (buildChecks).
            $g->get   ('/periods/{id:[0-9]+}/checks/{key:[a-z0-9_]+}/export',   [ClosingAction::class, 'exportCheckFindings']);
            $g->get   ('/periods/{id:[0-9]+}/checks/{key:[a-z0-9_]+}',          [ClosingAction::class, 'checkFindings']);
            $g->get   ('/periods/{id:[0-9]+}/finding-remedy',                   [ClosingAction::class, 'findingRemedy']);
            $g->post  ('/periods/{id:[0-9]+}/closing/start',                    [ClosingAction::class, 'start']);
            $g->post  ('/periods/{id:[0-9]+}/closing/abort',                    [ClosingAction::class, 'abort']);
            $g->get   ('/periods/{id:[0-9]+}/closing/fx-preview',               [ClosingAction::class, 'fxPreview']);
            $g->post  ('/periods/{id:[0-9]+}/closing/fx-preview',               [ClosingAction::class, 'fxCasePreview']);
            $g->get   ('/periods/{id:[0-9]+}/closing/fx-decisions',             [ClosingAction::class, 'fxDecisions']);
            $g->post  ('/periods/{id:[0-9]+}/closing/fx-decisions',             [ClosingAction::class, 'fxDecide']);
            $g->delete('/periods/{id:[0-9]+}/closing/fx-decisions/{decisionId:[0-9]+}', [ClosingAction::class, 'fxRevokeDecision']);
            $g->get   ('/periods/{id:[0-9]+}/closing/provisions-preview',       [ClosingAction::class, 'provisionsPreview']);
            $g->get('/periods/{id:[0-9]+}/closing/asset-reserve/workspace', [ClosingAction::class, 'assetReserveWorkspace']);
            $g->get('/periods/{id:[0-9]+}/closing/legal-provisions/workspace', [ClosingAction::class, 'legalProvisionsWorkspace']);
            $g->post('/periods/{id:[0-9]+}/closing/asset-reserve/preview', [ClosingAction::class, 'assetReservePreview']);
            $g->post('/periods/{id:[0-9]+}/closing/asset-reserve/correction-preview', [ClosingAction::class, 'assetReserveCorrectionPreview']);
            $g->post('/periods/{id:[0-9]+}/closing/asset-reserve/correct', [ClosingAction::class, 'assetReserveCorrect']);
            $g->get   ('/periods/{id:[0-9]+}/closing/estimates-suggest',        [ClosingAction::class, 'estimatesSuggest']);
            $g->get   ('/periods/{id:[0-9]+}/closing/income-tax-preview',       [ClosingAction::class, 'incomeTaxPreview']);
            // ČÚS 003 — odložená daň (přechodné rozdíly, 592/481).
            $g->get   ('/periods/{id:[0-9]+}/closing/deferred-tax-preview',     [ClosingAction::class, 'deferredTaxPreview']);
            $g->post  ('/periods/{id:[0-9]+}/closing/deferred-tax-504-preview', [ClosingAction::class, 'deferredTax504Preview']);
            $g->post  ('/periods/{id:[0-9]+}/closing/partner-share-preview', [ClosingAction::class, 'partnerSharePreview']);
            $g->get   ('/periods/{id:[0-9]+}/closing/small-asset-accrual-preview', [ClosingAction::class, 'smallAssetAccrualPreview']);
            $g->get   ('/periods/{id:[0-9]+}/closing/prepaid-expense-accrual-preview', [ClosingAction::class, 'prepaidExpenseAccrualPreview']);
            $g->get   ('/periods/{id:[0-9]+}/closing/deferred-revenue-accrual-preview', [ClosingAction::class, 'deferredRevenueAccrualPreview']);
            $g->post  ('/periods/{id:[0-9]+}/closing/book-depreciation',        [ClosingAction::class, 'bookDepreciation']);
            // EP-6: povinná inventarizace rozvahových účtů (§29–30 ZoÚ) — náhled + uložení
            // skutečného stavu / rozdílů / odpovědné osoby / protokolu (blokuje uzavření knih).
            $g->get   ('/periods/{id:[0-9]+}/closing/inventory',                [ClosingAction::class, 'inventory']);
            $g->post  ('/periods/{id:[0-9]+}/closing/inventory',                [ClosingAction::class, 'saveInventory']);
            $g->post  ('/periods/{id:[0-9]+}/closing/steps/{step:[a-z_]+}/run', [ClosingAction::class, 'runStep']);
            $g->post  ('/periods/{id:[0-9]+}/closing/steps/{step:[a-z_]+}/revert', [ClosingAction::class, 'revertStep']);
            $g->post  ('/periods/{id:[0-9]+}/closing/entries',                  [ClosingAction::class, 'createEntry']);
            $g->post  ('/periods/{id:[0-9]+}/closing/entries/{entryId:[0-9]+}/reverse', [ClosingAction::class, 'reverseEntry']);
            $g->post  ('/periods/{id:[0-9]+}/closing/taken-over-closing', [ClosingAction::class, 'relabelTakenOverClosing']);
            $g->post  ('/periods/{id:[0-9]+}/close',                            [ClosingAction::class, 'close']);
            $g->post  ('/periods/{id:[0-9]+}/open-next',                        [ClosingAction::class, 'openNext']);
            $g->get   ('/periods/{id:[0-9]+}/profit-distribution/preview',      [ClosingAction::class, 'profitDistributionPreview']);
            $g->post  ('/periods/{id:[0-9]+}/profit-distribution/revert',       [ClosingAction::class, 'profitDistributionRevert']);
            $g->post  ('/periods/{id:[0-9]+}/profit-distribution',              [ClosingAction::class, 'profitDistribution']);
            $g->post  ('/journal/transfer',                                     [JournalTransferAction::class, 'transfer']);
            $g->get   ('/reports/tax-base-adjustments',                         [TaxBaseReportAction::class, 'get']);
            $g->get   ('/document-series',                                      [DocumentSeriesAction::class, 'list']);
            $g->put   ('/document-series/{code:[a-z_]+}/{year:[0-9]+}',         [DocumentSeriesAction::class, 'update']);
            // Retenční lhůty § 31/§ 32 ZoÚ a § 35a ZDPH. Přehled je informativní —
            // uplynulá lhůta je konec povinnosti uchovávat, ne pokyn ke skartaci.
            $g->get   ('/retention',                        [\MyInvoice\Action\Accounting\RetentionAction::class, 'overview']);
            $g->get   ('/retention/holds',                  [\MyInvoice\Action\Accounting\RetentionAction::class, 'listHolds']);
            $g->post  ('/retention/holds',                  [\MyInvoice\Action\Accounting\RetentionAction::class, 'placeHold']);
            $g->delete('/retention/holds/{id:[0-9]+}',      [\MyInvoice\Action\Accounting\RetentionAction::class, 'releaseHold']);
            // Pokladna (mini-epic #14). Specifické cesty PŘED generickým /cash-documents/{id}.
            $g->get   ('/cash-registers',                      [\MyInvoice\Action\Accounting\Cash\CashRegisterAction::class, 'list']);
            $g->post  ('/cash-registers',                      [\MyInvoice\Action\Accounting\Cash\CashRegisterAction::class, 'create']);
            $g->get   ('/cash-registers/{id:[0-9]+}',          [\MyInvoice\Action\Accounting\Cash\CashRegisterAction::class, 'get']);
            $g->put   ('/cash-registers/{id:[0-9]+}',          [\MyInvoice\Action\Accounting\Cash\CashRegisterAction::class, 'update']);
            $g->delete('/cash-registers/{id:[0-9]+}',          [\MyInvoice\Action\Accounting\Cash\CashRegisterAction::class, 'delete']);
            $g->get   ('/cash-registers/{id:[0-9]+}/book',     [\MyInvoice\Action\Accounting\Cash\CashBookAction::class, 'get']);
            $g->get   ('/cash-registers/{id:[0-9]+}/book/pdf', [\MyInvoice\Action\Accounting\Cash\CashBookAction::class, 'pdf']);
            $g->get   ('/cash-documents',                      [\MyInvoice\Action\Accounting\Cash\CashDocumentAction::class, 'list']);
            // Přečíslování měsíce podle data (vzor /api/purchase-invoices/renumber), interní plumbing.
            $g->get   ('/cash-documents/renumber',             [\MyInvoice\Action\Accounting\RenumberAgendaDocumentsAction::class, 'cashPreview']);
            $g->post  ('/cash-documents/renumber',             [\MyInvoice\Action\Accounting\RenumberAgendaDocumentsAction::class, 'cashRenumber']);
            $g->get   ('/other-items/renumber',                [\MyInvoice\Action\Accounting\RenumberAgendaDocumentsAction::class, 'otherItemsPreview']);
            $g->post  ('/other-items/renumber',                [\MyInvoice\Action\Accounting\RenumberAgendaDocumentsAction::class, 'otherItemsRenumber']);
            $g->get   ('/internal-documents/renumber',         [\MyInvoice\Action\Accounting\RenumberAgendaDocumentsAction::class, 'internalPreview']);
            $g->post  ('/internal-documents/renumber',         [\MyInvoice\Action\Accounting\RenumberAgendaDocumentsAction::class, 'internalRenumber']);
            // Agenda Časové rozlišení (migrace 2331). Specifické cesty PŘED /accruals/{id}.
            $g->get   ('/accruals',                                             [\MyInvoice\Action\Accounting\AccrualAction::class, 'list']);
            $g->post  ('/accruals',                                             [\MyInvoice\Action\Accounting\AccrualAction::class, 'create']);
            $g->get   ('/accruals/reconciliation',                              [\MyInvoice\Action\Accounting\AccrualAction::class, 'reconcile']);
            $g->get   ('/accruals/unallocated',                                 [\MyInvoice\Action\Accounting\AccrualAction::class, 'unallocated']);
            $g->get   ('/accruals/projection',                                  [\MyInvoice\Action\Accounting\AccrualAction::class, 'projection']);
            $g->get   ('/accruals/book',                                        [\MyInvoice\Action\Accounting\AccrualAction::class, 'book']);
            $g->get   ('/accruals/source-candidates',                           [\MyInvoice\Action\Accounting\AccrualAction::class, 'sourceCandidates']);
            $g->post  ('/accruals/plan-preview',                                [\MyInvoice\Action\Accounting\AccrualAction::class, 'planPreview']);
            $g->get   ('/accruals/closing',                                     [\MyInvoice\Action\Accounting\AccrualAction::class, 'closingPending']);
            $g->post  ('/accruals/closing/{period:[0-9]+}/post',                [\MyInvoice\Action\Accounting\AccrualAction::class, 'closingPost']);
            $g->get   ('/accruals/takeover/pohoda',                             [\MyInvoice\Action\Accounting\AccrualAction::class, 'takeoverPreview']);
            $g->post  ('/accruals/takeover/pohoda',                             [\MyInvoice\Action\Accounting\AccrualAction::class, 'takeoverApply']);
            $g->get   ('/accruals/{id:[0-9]+}',                                 [\MyInvoice\Action\Accounting\AccrualAction::class, 'get']);
            $g->put   ('/accruals/{id:[0-9]+}',                                 [\MyInvoice\Action\Accounting\AccrualAction::class, 'update']);
            $g->delete('/accruals/{id:[0-9]+}',                                 [\MyInvoice\Action\Accounting\AccrualAction::class, 'delete']);
            $g->get   ('/accruals/{id:[0-9]+}/schedule',                        [\MyInvoice\Action\Accounting\AccrualAction::class, 'schedule']);
            $g->get   ('/accruals/{id:[0-9]+}/activity',                        [\MyInvoice\Action\Accounting\AccrualAction::class, 'activity']);
            $g->post  ('/accruals/{id:[0-9]+}/activate',                        [\MyInvoice\Action\Accounting\AccrualAction::class, 'activate']);
            $g->post  ('/accruals/{id:[0-9]+}/cancel',                          [\MyInvoice\Action\Accounting\AccrualAction::class, 'cancel']);
            $g->post  ('/accruals/{id:[0-9]+}/links',                           [\MyInvoice\Action\Accounting\AccrualAction::class, 'addLink']);
            $g->delete('/accruals/{id:[0-9]+}/links/{link:[0-9]+}',             [\MyInvoice\Action\Accounting\AccrualAction::class, 'removeLink']);
            $g->get   ('/accruals/{id:[0-9]+}/schedule/{row:[0-9]+}/preview',   [\MyInvoice\Action\Accounting\AccrualAction::class, 'rowPreview']);
            $g->post  ('/accruals/{id:[0-9]+}/schedule/{row:[0-9]+}/post',      [\MyInvoice\Action\Accounting\AccrualAction::class, 'postRow']);
            $g->post  ('/accruals/{id:[0-9]+}/schedule/{row:[0-9]+}/unpost',    [\MyInvoice\Action\Accounting\AccrualAction::class, 'unpostRow']);
            $g->get   ('/accruals/{id:[0-9]+}/termination-preview',             [\MyInvoice\Action\Accounting\AccrualAction::class, 'terminationPreview']);
            $g->post  ('/accruals/{id:[0-9]+}/terminate',                       [\MyInvoice\Action\Accounting\AccrualAction::class, 'terminate']);
            $g->post  ('/accruals/{id:[0-9]+}/cancel-termination',              [\MyInvoice\Action\Accounting\AccrualAction::class, 'cancelTermination']);
            $g->get   ('/other-items',                         [\MyInvoice\Action\Accounting\OtherItemAction::class, 'list']);
            $g->get   ('/other-items/book',                    [\MyInvoice\Action\Accounting\OtherItemBookAction::class, 'book']);
            $g->post  ('/other-items',                         [\MyInvoice\Action\Accounting\OtherItemAction::class, 'create']);
            $g->post  ('/other-items/loan-plan-import',        [\MyInvoice\Action\Accounting\OtherItemLoanPlanAction::class, 'import']);
            $g->get   ('/other-items/bank-candidates',         [\MyInvoice\Action\Accounting\OtherItemAction::class, 'bankMatchCandidates']);
            $g->get   ('/other-items/settings',                [\MyInvoice\Action\Accounting\OtherItemSettingsAction::class, 'get']);
            $g->put   ('/other-items/settings',                [\MyInvoice\Action\Accounting\OtherItemSettingsAction::class, 'update']);
            $g->get   ('/other-items/kinds',                   [\MyInvoice\Action\Accounting\OtherItemKindAction::class, 'list']);
            $g->post  ('/other-items/kinds',                   [\MyInvoice\Action\Accounting\OtherItemKindAction::class, 'create']);
            $g->put   ('/other-items/kinds/{id:[0-9]+}',       [\MyInvoice\Action\Accounting\OtherItemKindAction::class, 'update']);
            $g->put   ('/other-items/kinds/builtin/{side:receivable|payable}/{code:[a-z]+}', [\MyInvoice\Action\Accounting\OtherItemKindAction::class, 'updateBuiltin']);
            $g->delete('/other-items/kinds/{id:[0-9]+}',       [\MyInvoice\Action\Accounting\OtherItemKindAction::class, 'delete']);
            $g->get   ('/other-items/kinds/{id:[0-9]+}/posting-profiles', [\MyInvoice\Action\Accounting\OtherItemKindAction::class, 'postingProfiles']);
            $g->put   ('/other-items/kinds/{id:[0-9]+}/posting-profiles', [\MyInvoice\Action\Accounting\OtherItemKindAction::class, 'savePostingProfiles']);
            $g->put   ('/other-items/kinds/builtin/{side:receivable|payable}/{code:[a-z]+}/posting-profiles', [\MyInvoice\Action\Accounting\OtherItemKindAction::class, 'saveBuiltinPostingProfiles']);
            $g->get   ('/other-items/schedules',              [\MyInvoice\Action\Accounting\OtherItemScheduleAction::class, 'list']);
            $g->get   ('/other-items/schedules/{id:[0-9]+}',   [\MyInvoice\Action\Accounting\OtherItemScheduleAction::class, 'get']);
            $g->delete('/other-items/schedules/{id:[0-9]+}',   [\MyInvoice\Action\Accounting\OtherItemScheduleAction::class, 'delete']);
            $g->post  ('/other-items/schedules/{id:[0-9]+}/generate', [\MyInvoice\Action\Accounting\OtherItemScheduleAction::class, 'generate']);
            $g->put   ('/other-items/schedules/{id:[0-9]+}/status', [\MyInvoice\Action\Accounting\OtherItemScheduleAction::class, 'status']);
            $g->put   ('/other-items/schedules/{id:[0-9]+}/title', [\MyInvoice\Action\Accounting\OtherItemScheduleAction::class, 'title']);
            $g->get   ('/other-items/{item_id:[0-9]+}/schedule/title-preview', [\MyInvoice\Action\Accounting\OtherItemScheduleAction::class, 'titlePreview']);
            $g->post  ('/other-items/{item_id:[0-9]+}/schedule', [\MyInvoice\Action\Accounting\OtherItemScheduleAction::class, 'create']);
            $g->get   ('/other-items/{item_id:[0-9]+}/installments', [\MyInvoice\Action\Accounting\OtherItemScheduleAction::class, 'installments']);
            $g->put   ('/other-items/{item_id:[0-9]+}/installments', [\MyInvoice\Action\Accounting\OtherItemScheduleAction::class, 'setInstallments']);
            $g->post  ('/other-items/{item_id:[0-9]+}/installments/plan', [\MyInvoice\Action\Accounting\OtherItemScheduleAction::class, 'planInstallments']);
            $g->put   ('/other-items/{item_id:[0-9]+}/installments/deductible-interest', [\MyInvoice\Action\Accounting\OtherItemScheduleAction::class, 'setDeductibleInterest']);
            $g->get   ('/other-items/{id:[0-9]+}',             [\MyInvoice\Action\Accounting\OtherItemAction::class, 'get']);
            $g->get   ('/other-items/{id:[0-9]+}/loan-plan',   [\MyInvoice\Action\Accounting\OtherItemLoanPlanAction::class, 'get']);
            $g->put   ('/other-items/{id:[0-9]+}',             [\MyInvoice\Action\Accounting\OtherItemAction::class, 'update']);
            $g->delete('/other-items/{id:[0-9]+}',             [\MyInvoice\Action\Accounting\OtherItemAction::class, 'delete']);
            $g->put   ('/other-items/{id:[0-9]+}/counterparty-account', [\MyInvoice\Action\Accounting\OtherItemAction::class, 'updateCounterpartyAccount']);
            $g->put   ('/other-items/{id:[0-9]+}/variable-symbol', [\MyInvoice\Action\Accounting\OtherItemAction::class, 'updateVariableSymbol']);
            $g->put   ('/other-items/{id:[0-9]+}/text',        [\MyInvoice\Action\Accounting\OtherItemAction::class, 'updateText']);
            $g->put   ('/other-items/{id:[0-9]+}/accrual',     [\MyInvoice\Action\Accounting\OtherItemAction::class, 'updateAccrual']);
            $g->delete('/other-items/{id:[0-9]+}/posted',      [\MyInvoice\Action\Accounting\OtherItemAction::class, 'deletePosted']);
            $g->post  ('/other-items/{id:[0-9]+}/post',        [\MyInvoice\Action\Accounting\OtherItemAction::class, 'post']);
            $g->post  ('/other-items/{id:[0-9]+}/reverse',     [\MyInvoice\Action\Accounting\OtherItemAction::class, 'reverse']);
            $g->post  ('/other-items/{id:[0-9]+}/repost',      [\MyInvoice\Action\Accounting\OtherItemAction::class, 'repost']);
            $g->put   ('/other-items/{id:[0-9]+}/posting-overrides', [\MyInvoice\Action\Accounting\OtherItemAction::class, 'setPostingOverrides']);
            $g->get   ('/other-items/{id:[0-9]+}/allocations', [\MyInvoice\Action\Accounting\OtherItemAction::class, 'allocations']);
            $g->get   ('/other-items/{id:[0-9]+}/payment-candidates', [\MyInvoice\Action\Accounting\OtherItemAction::class, 'paymentCandidates']);
            $g->post  ('/other-items/{id:[0-9]+}/allocations', [\MyInvoice\Action\Accounting\OtherItemAction::class, 'allocate']);
            $g->post  ('/other-items/{id:[0-9]+}/match-bank-transaction', [\MyInvoice\Action\Accounting\OtherItemAction::class, 'matchBankTransaction']);
            $g->delete('/other-items/{id:[0-9]+}/allocations/{allocation_id:[0-9]+}', [\MyInvoice\Action\Accounting\OtherItemAction::class, 'unallocate']);
            $g->get   ('/other-items/{id:[0-9]+}/offset',       [\MyInvoice\Action\Accounting\OtherItemOffsetAction::class, 'context']);
            $g->get   ('/other-items/{id:[0-9]+}/offset/lines', [\MyInvoice\Action\Accounting\OtherItemOffsetAction::class, 'lines']);
            $g->get   ('/other-items/{id:[0-9]+}/offset/preview', [\MyInvoice\Action\Accounting\OtherItemOffsetAction::class, 'preview']);
            $g->post  ('/other-items/{id:[0-9]+}/offset',       [\MyInvoice\Action\Accounting\OtherItemOffsetAction::class, 'create']);
            $g->post  ('/other-items/{id:[0-9]+}/offset/attach', [\MyInvoice\Action\Accounting\OtherItemOffsetAction::class, 'attach']);
            $g->delete('/other-items/{id:[0-9]+}/offset/{allocation_id:[0-9]+}', [\MyInvoice\Action\Accounting\OtherItemOffsetAction::class, 'detach']);
            $g->post  ('/other-items/{id:[0-9]+}/offset/{allocation_id:[0-9]+}/cancel', [\MyInvoice\Action\Accounting\OtherItemOffsetAction::class, 'cancel']);
            // Měsíční zaúčtování mezd z PAMICY: interní doklad + ostatní závazky (migrace 2300).
            $g->post  ('/payroll-posting-imports/preview',          [\MyInvoice\Action\Accounting\PayrollPostingImportAction::class, 'preview']);
            $g->post  ('/payroll-posting-imports/apply',            [\MyInvoice\Action\Accounting\PayrollPostingImportAction::class, 'apply']);
            $g->get   ('/payroll-posting-imports/code-map',         [\MyInvoice\Action\Accounting\PayrollPostingImportAction::class, 'codeMap']);
            $g->put   ('/payroll-posting-imports/code-map',         [\MyInvoice\Action\Accounting\PayrollPostingImportAction::class, 'saveCodeMap']);
            // Interní doklady (migrace 2193). Specifické cesty PŘED generickým /internal-documents/{id}.
            $g->get   ('/internal-documents',                       [\MyInvoice\Action\Accounting\InternalDocumentAction::class, 'list']);
            $g->post  ('/internal-documents',                       [\MyInvoice\Action\Accounting\InternalDocumentAction::class, 'create']);
            $g->get   ('/internal-documents/export',                [\MyInvoice\Action\Accounting\InternalDocumentAction::class, 'export']);
            $g->get   ('/internal-documents/number-series',         [\MyInvoice\Action\NumberSeries\NumberSeriesOptionsAction::class, 'internal']);
            $g->put   ('/internal-documents/number-series/default', [\MyInvoice\Action\NumberSeries\NumberSeriesOptionsAction::class, 'setInternalDefault']);
            $g->post  ('/internal-documents/from-entry/{id:[0-9]+}', [\MyInvoice\Action\Accounting\InternalDocumentAction::class, 'fromEntry']);
            // Opakované interní doklady (migrace 2413).
            $g->get   ('/internal-documents/schedules',                    [\MyInvoice\Action\Accounting\InternalDocumentScheduleAction::class, 'list']);
            $g->post  ('/internal-documents/schedules',                    [\MyInvoice\Action\Accounting\InternalDocumentScheduleAction::class, 'create']);
            $g->post  ('/internal-documents/schedules/preview',            [\MyInvoice\Action\Accounting\InternalDocumentScheduleAction::class, 'preview']);
            $g->get   ('/internal-documents/schedules/candidates',         [\MyInvoice\Action\Accounting\InternalDocumentScheduleAction::class, 'candidates']);
            $g->post  ('/internal-documents/schedules/candidates/{signature:[0-9a-f]{40}}/dismiss', [\MyInvoice\Action\Accounting\InternalDocumentScheduleAction::class, 'dismissCandidate']);
            $g->get   ('/internal-documents/schedules/{id:[0-9]+}',        [\MyInvoice\Action\Accounting\InternalDocumentScheduleAction::class, 'get']);
            $g->put   ('/internal-documents/schedules/{id:[0-9]+}',        [\MyInvoice\Action\Accounting\InternalDocumentScheduleAction::class, 'update']);
            $g->delete('/internal-documents/schedules/{id:[0-9]+}',        [\MyInvoice\Action\Accounting\InternalDocumentScheduleAction::class, 'delete']);
            $g->post  ('/internal-documents/schedules/{id:[0-9]+}/generate', [\MyInvoice\Action\Accounting\InternalDocumentScheduleAction::class, 'generate']);
            $g->get   ('/internal-documents/{id:[0-9]+}',           [\MyInvoice\Action\Accounting\InternalDocumentAction::class, 'get']);
            $g->get   ('/internal-documents/{id:[0-9]+}/clone', [\MyInvoice\Action\Accounting\InternalDocumentAction::class, 'clone']);
            $g->put   ('/internal-documents/{id:[0-9]+}',           [\MyInvoice\Action\Accounting\InternalDocumentAction::class, 'update']);
            $g->delete('/internal-documents/{id:[0-9]+}',           [\MyInvoice\Action\Accounting\InternalDocumentAction::class, 'delete']);
            $g->put   ('/internal-documents/{id:[0-9]+}/text',      [\MyInvoice\Action\Accounting\InternalDocumentAction::class, 'updateText']);
            $g->delete('/internal-documents/{id:[0-9]+}/posted',    [\MyInvoice\Action\Accounting\InternalDocumentAction::class, 'deletePosted']);
            $g->post  ('/internal-documents/{id:[0-9]+}/post',      [\MyInvoice\Action\Accounting\InternalDocumentAction::class, 'post']);
            $g->post  ('/internal-documents/{id:[0-9]+}/reverse',   [\MyInvoice\Action\Accounting\InternalDocumentAction::class, 'reverse']);
            $g->post  ('/cash-documents',                      [\MyInvoice\Action\Accounting\Cash\CashDocumentAction::class, 'create']);
            $g->get   ('/cash-documents/unpaid',               [\MyInvoice\Action\Accounting\Cash\CashDocumentAction::class, 'unpaid']);
            $g->get   ('/cash-documents/rule-presets',         [\MyInvoice\Action\Accounting\Cash\CashDocumentAction::class, 'rulePresets']);
            $g->get   ('/cash-documents/vat-status',           [\MyInvoice\Action\Accounting\Cash\CashDocumentAction::class, 'vatStatus']);
            $g->get   ('/cash-documents/number-series',        [\MyInvoice\Action\NumberSeries\NumberSeriesOptionsAction::class, 'cash']);
            $g->put   ('/cash-documents/number-series/default', [\MyInvoice\Action\NumberSeries\NumberSeriesOptionsAction::class, 'setCashDefault']);
            $g->get   ('/cash-documents/{id:[0-9]+}',          [\MyInvoice\Action\Accounting\Cash\CashDocumentAction::class, 'get']);
            $g->get   ('/cash-documents/{id:[0-9]+}/clone', [\MyInvoice\Action\Accounting\Cash\CashDocumentAction::class, 'clone']);
            $g->put   ('/cash-documents/{id:[0-9]+}',          [\MyInvoice\Action\Accounting\Cash\CashDocumentAction::class, 'update']);
            $g->delete('/cash-documents/{id:[0-9]+}',          [\MyInvoice\Action\Accounting\Cash\CashDocumentAction::class, 'delete']);
            $g->post  ('/cash-documents/{id:[0-9]+}/post',     [\MyInvoice\Action\Accounting\Cash\CashDocumentAction::class, 'post']);
            $g->post  ('/cash-documents/{id:[0-9]+}/reverse',  [\MyInvoice\Action\Accounting\Cash\CashDocumentAction::class, 'reverse']);
            $g->get   ('/cash-documents/{id:[0-9]+}/pdf',      [\MyInvoice\Action\Accounting\Cash\CashDocumentAction::class, 'pdf']);
            $g->get   ('/cash-documents/{id:[0-9]+}/attachment-check',             [\MyInvoice\Action\Document\AttachmentCheckAction::class, 'showCashDocument']);
            $g->post  ('/cash-documents/{id:[0-9]+}/attachment-check/acknowledge', [\MyInvoice\Action\Document\AttachmentCheckAction::class, 'acknowledgeCashDocument']);
            // Automatizace (mini-epic) — pravidla účtování + fronta návrhů.
            $g->get   ('/bank-accounts',                              [\MyInvoice\Action\Accounting\Bank\SupplierBankAccountAction::class, 'list']);
            $g->patch ('/bank-accounts/{id:[0-9]+}',                  [\MyInvoice\Action\Accounting\Bank\SupplierBankAccountAction::class, 'update']);
            $g->get   ('/bank-accounts/{id:[0-9]+}/dimensions',       [\MyInvoice\Action\Accounting\DimensionDefaultsAction::class, 'getBankAccount']);
            $g->put   ('/bank-accounts/{id:[0-9]+}/dimensions',       [\MyInvoice\Action\Accounting\DimensionDefaultsAction::class, 'saveBankAccount']);
            $g->get   ('/gopay/settings',                             [\MyInvoice\Action\Accounting\GoPay\GoPayAction::class, 'settings']);
            $g->put   ('/gopay/settings',                             [\MyInvoice\Action\Accounting\GoPay\GoPayAction::class, 'saveSettings']);
            $g->get   ('/gopay/pending',                              [\MyInvoice\Action\Accounting\GoPay\GoPayAction::class, 'pending']);
            $g->post  ('/gopay/pending/post',                         [\MyInvoice\Action\Accounting\GoPay\GoPayAction::class, 'postPending']);
            $g->get   ('/gopay/clearings',                            [\MyInvoice\Action\Accounting\GoPay\GoPayAction::class, 'list']);
            $g->post  ('/gopay/clearings/import',                     [\MyInvoice\Action\Accounting\GoPay\GoPayAction::class, 'import']);
            $g->get   ('/gopay/clearings/{id:[0-9]+}',                [\MyInvoice\Action\Accounting\GoPay\GoPayAction::class, 'detail']);
            $g->delete('/gopay/clearings/{id:[0-9]+}',                [\MyInvoice\Action\Accounting\GoPay\GoPayAction::class, 'delete']);
            $g->get   ('/gopay/clearings/{id:[0-9]+}/download',       [\MyInvoice\Action\Accounting\GoPay\GoPayAction::class, 'download']);
            $g->post  ('/gopay/clearings/{id:[0-9]+}/pdf',            [\MyInvoice\Action\Accounting\GoPay\GoPayAction::class, 'uploadPdf']);
            $g->get   ('/gopay/clearings/{id:[0-9]+}/pdf',            [\MyInvoice\Action\Accounting\GoPay\GoPayAction::class, 'downloadPdf']);
            $g->delete('/gopay/clearings/{id:[0-9]+}/pdf',            [\MyInvoice\Action\Accounting\GoPay\GoPayAction::class, 'deletePdf']);
            $g->post  ('/gopay/clearings/{id:[0-9]+}/process',        [\MyInvoice\Action\Accounting\GoPay\GoPayAction::class, 'process']);
            $g->post  ('/gopay/clearings/{id:[0-9]+}/payout-match',   [\MyInvoice\Action\Accounting\GoPay\GoPayAction::class, 'associatePayout']);
            $g->get   ('/gopay/payout-candidates/{transactionId:[0-9]+}', [\MyInvoice\Action\Accounting\GoPay\GoPayAction::class, 'payoutCandidate']);
            $g->get   ('/bank-posting-rules',                        [\MyInvoice\Action\Accounting\Bank\BankPostingRuleAction::class, 'list']);
            $g->post  ('/bank-posting-rules',                        [\MyInvoice\Action\Accounting\Bank\BankPostingRuleAction::class, 'create']);
            $g->post  ('/bank-posting-rules/dry-run',                [\MyInvoice\Action\Accounting\Bank\BankPostingRuleAction::class, 'dryRun']);
            $g->put   ('/bank-posting-rules/{id:[0-9]+}',            [\MyInvoice\Action\Accounting\Bank\BankPostingRuleAction::class, 'update']);
            $g->delete('/bank-posting-rules/{id:[0-9]+}',            [\MyInvoice\Action\Accounting\Bank\BankPostingRuleAction::class, 'delete']);
            $g->post  ('/bank-posting-rules/{id:[0-9]+}/promote',    [\MyInvoice\Action\Accounting\Bank\BankPostingRuleAction::class, 'promote']);
            $g->post  ('/bank-posting-rules/{id:[0-9]+}/demote',     [\MyInvoice\Action\Accounting\Bank\BankPostingRuleAction::class, 'demote']);
            $g->post  ('/bank-posting-rules/{id:[0-9]+}/backfill',   [\MyInvoice\Action\Accounting\Bank\BankPostingRuleAction::class, 'backfillRule']);
            $g->get   ('/bank-posting-rules/{id:[0-9]+}/history',    [\MyInvoice\Action\Accounting\Bank\BankPostingRuleAction::class, 'history']);
            $g->get   ('/bank-rule-templates',                       [\MyInvoice\Action\Accounting\Bank\BankRuleTemplateAction::class, 'list']);
            $g->post  ('/bank-rule-templates/{key:[a-z0-9._-]+}/instantiate', [\MyInvoice\Action\Accounting\Bank\BankRuleTemplateAction::class, 'instantiate']);
            $g->get   ('/auto-posting-policy',                       [\MyInvoice\Action\Accounting\Bank\AutoPostingPolicyAction::class, 'get']);
            $g->put   ('/auto-posting-policy',                       [\MyInvoice\Action\Accounting\Bank\AutoPostingPolicyAction::class, 'put']);
            $g->get   ('/bank-posting-suggestions',                  [\MyInvoice\Action\Accounting\Bank\BankPostingSuggestionAction::class, 'list']);
            $g->get   ('/bank-posting-suggestions/count',            [\MyInvoice\Action\Accounting\Bank\BankPostingSuggestionAction::class, 'count']);
            $g->get   ('/bank-posting-unposted',                     [\MyInvoice\Action\Accounting\Bank\BankPostingSuggestionAction::class, 'unposted']);
            $g->get   ('/bank-posting-unposted/count',               [\MyInvoice\Action\Accounting\Bank\BankPostingSuggestionAction::class, 'unpostedCount']);
            $g->post  ('/bank-posting-suggestions/bulk-preview',     [\MyInvoice\Action\Accounting\Bank\BankPostingSuggestionAction::class, 'bulkPreview']);
            $g->post  ('/bank-posting-suggestions/bulk-approve',     [\MyInvoice\Action\Accounting\Bank\BankPostingSuggestionAction::class, 'bulkApprove']);
            $g->post  ('/bank-posting-suggestions/bulk-reject',      [\MyInvoice\Action\Accounting\Bank\BankPostingSuggestionAction::class, 'bulkReject']);
            $g->post  ('/bank-posting-suggestions/batches/{batchId:[a-fA-F0-9]{32}}/undo', [\MyInvoice\Action\Accounting\Bank\BankPostingSuggestionAction::class, 'undoBatch']);
            $g->post  ('/bank-posting-suggestions/{id:[0-9]+}/approve', [\MyInvoice\Action\Accounting\Bank\BankPostingSuggestionAction::class, 'approve']);
            $g->post  ('/bank-posting-suggestions/{id:[0-9]+}/reject',  [\MyInvoice\Action\Accounting\Bank\BankPostingSuggestionAction::class, 'reject']);
            $g->post  ('/bank-posting-suggestions/{id:[0-9]+}/snooze',  [\MyInvoice\Action\Accounting\Bank\BankPostingSuggestionAction::class, 'snooze']);
            // Featura H — jednotná fronta ručního doúčtování (read-only agregace).
            $g->get   ('/manual-posting-queue',                      [\MyInvoice\Action\Accounting\ManualPostingQueueAction::class, 'list']);
            // Kontrola dat po převodu z jiného účetního programu (POHODA, Money S3, ABRA …).
            $g->get   ('/migration-checks',                          [\MyInvoice\Action\Accounting\MigrationDataCheckAction::class, 'list']);
            $g->get   ('/migration-checks/{key:[a-z0-9_]+}',         [\MyInvoice\Action\Accounting\MigrationDataCheckAction::class, 'show']);
            $g->post  ('/migration-checks/{key:[a-z0-9_]+}/preview', [\MyInvoice\Action\Accounting\MigrationDataCheckAction::class, 'preview']);
            $g->post  ('/migration-checks/{key:[a-z0-9_]+}/fix',     [\MyInvoice\Action\Accounting\MigrationDataCheckAction::class, 'fix']);
        });

        // Dashboard
        $app->get ('/api/dashboard/summary',          SummaryAction::class);
        $app->get ('/api/dashboard/purchase-summary', PurchaseSummaryAction::class);

        // Osobní rozložení přehledu: pouze webová relace a vlastní uživatelská preference.
        $app->get('/api/user/dashboard-layouts/{board:home|portal}', [\MyInvoice\Action\Dashboard\DashboardLayoutAction::class, 'get']);
        $app->put('/api/user/dashboard-layouts/{board:home|portal}', [\MyInvoice\Action\Dashboard\DashboardLayoutAction::class, 'put']);
        $app->delete('/api/user/dashboard-layouts/{board:home|portal}', [\MyInvoice\Action\Dashboard\DashboardLayoutAction::class, 'delete']);

        // Čtecí poskytovatelé widgetů; oprávnění jednotlivých dat určuje registr.
        $app->get('/api/dashboard-widgets/catalog', \MyInvoice\Action\Dashboard\DashboardCatalogAction::class);
        $app->post('/api/dashboard-widgets/query', \MyInvoice\Action\Dashboard\DashboardWidgetQueryAction::class);

        // Admin (M6)
        // Technická správa má vlastní úzké akce; neotevírá obecnou administraci.
        $app->get('/api/instance-admin/status', [\MyInvoice\Action\InstanceAdmin\InstanceAdminAction::class, 'status']);
        $app->get('/api/instance-admin/suppliers', [\MyInvoice\Action\InstanceAdmin\InstanceAdminAction::class, 'suppliers']);
        $app->get('/api/instance-admin/suppliers/{id:[0-9]+}/status', [\MyInvoice\Action\InstanceAdmin\InstanceAdminAction::class, 'supplierStatus']);
        $app->get('/api/instance-admin/smtp', [\MyInvoice\Action\InstanceAdmin\InstanceAdminAction::class, 'smtp']);
        $app->put('/api/instance-admin/smtp', [\MyInvoice\Action\InstanceAdmin\InstanceAdminAction::class, 'saveSmtp']);
        $app->post('/api/instance-admin/smtp/test', [\MyInvoice\Action\InstanceAdmin\InstanceAdminAction::class, 'testSmtp']);
        $app->get('/api/instance-admin/suppliers/{id:[0-9]+}/smtp', [\MyInvoice\Action\InstanceAdmin\InstanceAdminAction::class, 'supplierSmtp']);
        $app->post('/api/instance-admin/suppliers/{id:[0-9]+}/smtp/test', [\MyInvoice\Action\InstanceAdmin\InstanceAdminAction::class, 'testSmtp']);
        $app->get('/api/instance-admin/audit', [\MyInvoice\Action\InstanceAdmin\InstanceAdminAction::class, 'audit']);
        $app->get('/api/admin/instance-smtp/targets', [\MyInvoice\Action\InstanceAdmin\InstanceAdminAction::class, 'targets']);
        $app->post('/api/admin/instance-smtp/targets', [\MyInvoice\Action\InstanceAdmin\InstanceAdminAction::class, 'createTarget']);
        $app->delete('/api/admin/instance-smtp/targets/{id:[0-9]+}', [\MyInvoice\Action\InstanceAdmin\InstanceAdminAction::class, 'deleteTarget']);
        $app->delete('/api/admin/instance-smtp/override', [\MyInvoice\Action\InstanceAdmin\InstanceAdminAction::class, 'resetSmtpOverride']);
        $app->get('/api/admin/users/{id:[0-9]+}/technical-suppliers', [\MyInvoice\Action\Admin\TechnicalSupplierAccessAction::class, 'get']);
        $app->put('/api/admin/users/{id:[0-9]+}/technical-suppliers', [\MyInvoice\Action\Admin\TechnicalSupplierAccessAction::class, 'put']);
        $app->get    ('/api/admin/activity-log',    ListActivityLogAction::class);
        $app->get    ('/api/admin/sent-emails',     ListSentEmailsAction::class);
        $app->get    ('/api/admin/smtp-log-analysis', \MyInvoice\Action\Admin\SmtpLogAnalysisAction::class);
        $app->get    ('/api/admin/smtp-log-analysis/status', [\MyInvoice\Action\Admin\InvoiceSmtpLogAction::class, 'status']);
        $app->get    ('/api/admin/invoices/{id:[0-9]+}/smtp-log', [\MyInvoice\Action\Admin\InvoiceSmtpLogAction::class, 'forInvoice']);
        $app->get    ('/api/admin/cron-jobs',       CronJobsAction::class);
        // PUT, ne POST — nekoliduje s /{script}/run níže a je idempotentní.
        $app->put    ('/api/admin/cron-jobs/schedule-mode', \MyInvoice\Action\Admin\SetCronScheduleModeAction::class);
        $app->post   ('/api/admin/cron-jobs/{script:cron-[a-z0-9-]+}/run', RunCronJobAction::class);
        $app->get    ('/api/admin/invoices-zip',    InvoicesZipAction::class);  // legacy — drží se kvůli historickým bookmark URL
        $app->get    ('/api/admin/export',          ExportAction::class);       // generic export (?format=pdf-zip|isdoc|pohoda|stereo|money_s3|abra_flexi|csv&month=YYYY-MM nebo period=quarterly)
        $app->post   ('/api/admin/import',          ImportAction::class);       // import vystavených faktur z Pohoda XML / ISDOC (single nebo ZIP)
        // Tatáž dávka na pozadí: tisíce dokladů z jiného systému synchronní request
        // nepřežije a jeho utnutí uprostřed nechá doklady založené, ale nedorovná
        // číselné řady ani nepřepočte statistiky klientů (obojí je až na konci běhu).
        $app->post   ('/api/admin/import/start',    \MyInvoice\Action\Admin\Import\StartFileImportAction::class);
        // Zahození celé importní dávky — první dávka se téměř nikdy nenahraje správně
        // a mazat tisíce dokladů po jednom nejde.
        $app->post   ('/api/admin/import/batches/{batch:[A-Za-z0-9]{4,32}}/delete',
            \MyInvoice\Action\Admin\Import\DeleteImportBatchAction::class);
        // Přenos firmy ze stávajícího Kompletního exportu dat MyÚčta.
        $app->get('/api/admin/imports/myucto/runs', [\MyInvoice\Action\Admin\Import\MyuctoMigrationAction::class, 'runs']);
        $app->get('/api/admin/imports/myucto/runs/{id:[0-9]+}', [\MyInvoice\Action\Admin\Import\MyuctoMigrationAction::class, 'status']);
        $app->post('/api/admin/imports/myucto/uploads/chunked', [\MyInvoice\Action\Admin\Import\MyuctoMigrationAction::class, 'initChunked']);
        $app->post('/api/admin/imports/myucto/uploads/{token:[a-f0-9]{16}}/chunks', [\MyInvoice\Action\Admin\Import\MyuctoMigrationAction::class, 'chunk']);
        $app->post('/api/admin/imports/myucto/uploads/{token:[a-f0-9]{16}}/complete', [\MyInvoice\Action\Admin\Import\MyuctoMigrationAction::class, 'complete']);
        $app->get('/api/admin/imports/myucto/uploads/{token:[a-f0-9]{16}}', [\MyInvoice\Action\Admin\Import\MyuctoMigrationAction::class, 'show']);
        $app->post('/api/admin/imports/myucto/uploads/{token:[a-f0-9]{16}}/run', [\MyInvoice\Action\Admin\Import\MyuctoMigrationAction::class, 'run']);
        // Průvodce „Přechod z Money S3" — záloha agendy, náhled, zkouška nanečisto, převod, protokoly.
        $app->post   ('/api/admin/imports/money-s3/uploads', [\MyInvoice\Action\Admin\Import\MoneyS3MigrationAction::class, 'upload']);
        $app->post   ('/api/admin/imports/money-s3/uploads/chunked', [\MyInvoice\Action\Admin\Import\MoneyS3MigrationAction::class, 'initChunked']);
        $app->post   ('/api/admin/imports/money-s3/uploads/{token:[a-f0-9]{16}}/chunks', [\MyInvoice\Action\Admin\Import\MoneyS3MigrationAction::class, 'chunk']);
        $app->post   ('/api/admin/imports/money-s3/uploads/{token:[a-f0-9]{16}}/complete', [\MyInvoice\Action\Admin\Import\MoneyS3MigrationAction::class, 'complete']);
        $app->get    ('/api/admin/imports/money-s3/uploads/{token:[a-f0-9]{16}}', [\MyInvoice\Action\Admin\Import\MoneyS3MigrationAction::class, 'show']);
        $app->post   ('/api/admin/imports/money-s3/uploads/{token:[a-f0-9]{16}}/reports', [\MyInvoice\Action\Admin\Import\MoneyS3MigrationAction::class, 'attachReport']);
        $app->post   ('/api/admin/imports/money-s3/uploads/{token:[a-f0-9]{16}}/start', [\MyInvoice\Action\Admin\Import\MoneyS3MigrationAction::class, 'start']);
        $app->get    ('/api/admin/imports/money-s3/runs', [\MyInvoice\Action\Admin\Import\MoneyS3MigrationAction::class, 'runs']);
        $app->get    ('/api/admin/imports/money-s3/runs/{id:[0-9]+}', [\MyInvoice\Action\Admin\Import\MoneyS3MigrationAction::class, 'run']);
        $app->delete ('/api/admin/imports/money-s3/runs/{id:[0-9]+}', [\MyInvoice\Action\Admin\Import\MoneyS3MigrationAction::class, 'deleteRun']);
        // Dávkový převod více záloh Money S3 (účetní kancelář) - zálohy, podaná DPPO, spuštění, protokol dávky.
        $app->get    ('/api/admin/imports/money-s3/batch/uploads', [\MyInvoice\Action\Admin\Import\MoneyS3BatchAction::class, 'listUploads']);
        $app->post   ('/api/admin/imports/money-s3/batch/uploads/chunked', [\MyInvoice\Action\Admin\Import\MoneyS3BatchAction::class, 'initChunked']);
        $app->post   ('/api/admin/imports/money-s3/batch/uploads/{token:[a-f0-9]{16}}/chunks', [\MyInvoice\Action\Admin\Import\MoneyS3BatchAction::class, 'chunk']);
        $app->post   ('/api/admin/imports/money-s3/batch/uploads/{token:[a-f0-9]{16}}/complete', [\MyInvoice\Action\Admin\Import\MoneyS3BatchAction::class, 'complete']);
        $app->delete ('/api/admin/imports/money-s3/batch/uploads/{token:[a-f0-9]{16}}', [\MyInvoice\Action\Admin\Import\MoneyS3BatchAction::class, 'deleteUpload']);
        $app->post   ('/api/admin/imports/money-s3/batch/filings', [\MyInvoice\Action\Admin\Import\MoneyS3BatchAction::class, 'uploadFiling']);
        $app->delete ('/api/admin/imports/money-s3/batch/filings/{id:[a-f0-9]{40}}', [\MyInvoice\Action\Admin\Import\MoneyS3BatchAction::class, 'deleteFiling']);
        $app->post   ('/api/admin/imports/money-s3/batch/start', [\MyInvoice\Action\Admin\Import\MoneyS3BatchAction::class, 'start']);
        $app->get    ('/api/admin/imports/money-s3/batch/jobs', [\MyInvoice\Action\Admin\Import\MoneyS3BatchAction::class, 'jobs']);
        $app->get    ('/api/admin/imports/money-s3/batch/jobs/{id:[0-9]+}', [\MyInvoice\Action\Admin\Import\MoneyS3BatchAction::class, 'job']);
        // Průvodce „Přechod z POHODA" - XML export (ZIP), náhled, zkouška nanečisto, převod, protokoly, exportní nástroj.
        $app->post   ('/api/admin/imports/pohoda/uploads/chunked', [\MyInvoice\Action\Admin\Import\PohodaMigrationAction::class, 'initChunked']);
        $app->post   ('/api/admin/imports/pohoda/uploads/{token:[a-f0-9]{16}}/chunks', [\MyInvoice\Action\Admin\Import\PohodaMigrationAction::class, 'chunk']);
        $app->post   ('/api/admin/imports/pohoda/uploads/{token:[a-f0-9]{16}}/complete', [\MyInvoice\Action\Admin\Import\PohodaMigrationAction::class, 'complete']);
        $app->get    ('/api/admin/imports/pohoda/uploads/{token:[a-f0-9]{16}}', [\MyInvoice\Action\Admin\Import\PohodaMigrationAction::class, 'show']);
        $app->post   ('/api/admin/imports/pohoda/uploads/{token:[a-f0-9]{16}}/start', [\MyInvoice\Action\Admin\Import\PohodaMigrationAction::class, 'start']);
        $app->get    ('/api/admin/imports/pohoda/runs', [\MyInvoice\Action\Admin\Import\PohodaMigrationAction::class, 'runs']);
        $app->get    ('/api/admin/imports/pohoda/runs/{id:[0-9]+}', [\MyInvoice\Action\Admin\Import\PohodaMigrationAction::class, 'run']);
        $app->delete ('/api/admin/imports/pohoda/runs/{id:[0-9]+}', [\MyInvoice\Action\Admin\Import\PohodaMigrationAction::class, 'deleteRun']);
        $app->get    ('/api/admin/imports/pohoda/tool', [\MyInvoice\Action\Admin\Import\PohodaMigrationAction::class, 'tool']);
        $app->get    ('/api/admin/imports/pohoda/tool/download', [\MyInvoice\Action\Admin\Import\PohodaMigrationAction::class, 'toolDownload']);
        // Průvodce „Přechod z PREMIER" - záloha dat (.izip/.icab), náhled, zkouška nanečisto, převod, protokoly.
        $app->post   ('/api/admin/imports/premier/uploads/chunked', [\MyInvoice\Action\Admin\Import\PremierMigrationAction::class, 'initChunked']);
        $app->post   ('/api/admin/imports/premier/uploads/{token:[a-f0-9]{16}}/chunks', [\MyInvoice\Action\Admin\Import\PremierMigrationAction::class, 'chunk']);
        $app->post   ('/api/admin/imports/premier/uploads/{token:[a-f0-9]{16}}/complete', [\MyInvoice\Action\Admin\Import\PremierMigrationAction::class, 'complete']);
        $app->get    ('/api/admin/imports/premier/uploads/{token:[a-f0-9]{16}}', [\MyInvoice\Action\Admin\Import\PremierMigrationAction::class, 'show']);
        $app->post   ('/api/admin/imports/premier/uploads/{token:[a-f0-9]{16}}/start', [\MyInvoice\Action\Admin\Import\PremierMigrationAction::class, 'start']);
        $app->get    ('/api/admin/imports/premier/runs', [\MyInvoice\Action\Admin\Import\PremierMigrationAction::class, 'runs']);
        $app->get    ('/api/admin/imports/premier/runs/{id:[0-9]+}', [\MyInvoice\Action\Admin\Import\PremierMigrationAction::class, 'run']);
        $app->delete ('/api/admin/imports/premier/runs/{id:[0-9]+}', [\MyInvoice\Action\Admin\Import\PremierMigrationAction::class, 'deleteRun']);
        $app->get    ('/api/admin/imports/stereo-nx/uploads', [\MyInvoice\Action\Admin\Import\StereoNxMigrationAction::class, 'index']);
        $app->post   ('/api/admin/imports/stereo-nx/uploads/chunked', [\MyInvoice\Action\Admin\Import\StereoNxMigrationAction::class, 'init']);
        $app->post   ('/api/admin/imports/stereo-nx/uploads/{token:[a-f0-9]{32}}/chunks', [\MyInvoice\Action\Admin\Import\StereoNxMigrationAction::class, 'chunk']);
        $app->post   ('/api/admin/imports/stereo-nx/uploads/{token:[a-f0-9]{32}}/complete', [\MyInvoice\Action\Admin\Import\StereoNxMigrationAction::class, 'complete']);
        $app->get    ('/api/admin/imports/stereo-nx/uploads/{token:[a-f0-9]{32}}', [\MyInvoice\Action\Admin\Import\StereoNxMigrationAction::class, 'show']);
        $app->post   ('/api/admin/imports/stereo-nx/uploads/{token:[a-f0-9]{32}}/preview', [\MyInvoice\Action\Admin\Import\StereoNxMigrationAction::class, 'preview']);
        $app->post   ('/api/admin/imports/stereo-nx/uploads/{token:[a-f0-9]{32}}/company-profile', [\MyInvoice\Action\Admin\Import\StereoNxMigrationAction::class, 'fillCompanyProfile']);
        $app->post   ('/api/admin/imports/stereo-nx/uploads/{token:[a-f0-9]{32}}/account-mapping', [\MyInvoice\Action\Admin\Import\StereoNxMigrationAction::class, 'accountMapping']);
        $app->post   ('/api/admin/imports/stereo-nx/uploads/{token:[a-f0-9]{32}}/partner-countries', [\MyInvoice\Action\Admin\Import\StereoNxMigrationAction::class, 'partnerCountries']);
        $app->post   ('/api/admin/imports/stereo-nx/uploads/{token:[a-f0-9]{32}}/run', [\MyInvoice\Action\Admin\Import\StereoNxMigrationAction::class, 'run']);
        $app->get    ('/api/admin/imports/stereo-nx/uploads/{token:[a-f0-9]{32}}/runs/{id:[0-9]+}', [\MyInvoice\Action\Admin\Import\StereoNxMigrationAction::class, 'result']);
        $app->get    ('/api/admin/imports/stereo-nx/uploads/{token:[a-f0-9]{32}}/runs/{id:[0-9]+}/pdf', [\MyInvoice\Action\Admin\Import\StereoNxMigrationAction::class, 'resultPdf']);
        $app->delete ('/api/admin/imports/stereo-nx/uploads/{token:[a-f0-9]{32}}', [\MyInvoice\Action\Admin\Import\StereoNxMigrationAction::class, 'delete']);

        $app->get    ('/api/admin/imports/abra-flexi/connection', [\MyInvoice\Action\Admin\Import\AbraMigrationAction::class, 'status']);
        $app->put    ('/api/admin/imports/abra-flexi/connection', [\MyInvoice\Action\Admin\Import\AbraMigrationAction::class, 'update']);
        $app->delete ('/api/admin/imports/abra-flexi/connection', [\MyInvoice\Action\Admin\Import\AbraMigrationAction::class, 'remove']);
        $app->post   ('/api/admin/imports/abra-flexi/discover', [\MyInvoice\Action\Admin\Import\AbraMigrationAction::class, 'discover']);
        $app->post   ('/api/admin/imports/abra-flexi/start', [\MyInvoice\Action\Admin\Import\AbraMigrationAction::class, 'start']);
        $app->post   ('/api/admin/imports/abra-flexi/sync', [\MyInvoice\Action\Admin\Import\AbraMigrationAction::class, 'sync']);
        $app->post   ('/api/admin/imports/abra-flexi/catalog', [\MyInvoice\Action\Admin\Import\AbraMigrationAction::class, 'catalog']);
        $app->get    ('/api/admin/imports/abra-flexi/runs', [\MyInvoice\Action\Admin\Import\AbraMigrationAction::class, 'runs']);
        $app->get    ('/api/admin/imports/abra-flexi/runs/{id:[0-9]+}', [\MyInvoice\Action\Admin\Import\AbraMigrationAction::class, 'run']);

        // Kompletní export dat firmy (H-14) — DB + PDF doklady + přílohy do jednoho
        // archivu s manifestem a kontrolními součty. Běží na pozadí
        // (api/bin/export-instance.php), archiv leží mimo docroot a stahuje se jen
        // odsud. Pod /api/admin/ ⇒ superadmin (fail-closed fallback RoutePermissionMap).
        $app->get    ('/api/admin/instance-export',                        [InstanceExportAction::class, 'list']);
        $app->post   ('/api/admin/instance-export/start',                  [InstanceExportAction::class, 'start']);
        $app->get    ('/api/admin/instance-export/{id:[0-9]+}',            [InstanceExportAction::class, 'status']);
        $app->get    ('/api/admin/instance-export/{id:[0-9]+}/download',   [InstanceExportAction::class, 'download']);
        $app->post   ('/api/admin/instance-export/{id:[0-9]+}/cancel',     [InstanceExportAction::class, 'cancel']);
        $app->delete ('/api/admin/instance-export/{id:[0-9]+}',            [InstanceExportAction::class, 'delete']);

        // Stažení automatických záloh (cron-backup*.php) z prohlížeče. Doplněk
        // kompletního exportu: ten dělá balíček jedné firmy na vyžádání, tohle
        // zpřístupňuje historii záloh celé instalace, která dosud šla jen přes SSH.
        // Heslo k šifrovaným ZIPům se odhaluje až proti čerstvému ověření (POST).
        $app->get    ('/api/admin/backups',                                   [BackupDownloadAction::class, 'list']);
        $app->post   ('/api/admin/backups/password',                          [BackupDownloadAction::class, 'revealPassword']);
        $app->get    ('/api/admin/backups/download/{name:[A-Za-z0-9._-]{1,255}}', [BackupDownloadAction::class, 'download']);

        // iDoklad API import (fáze 2a) — credentials + background job lifecycle
        $app->get    ('/api/admin/imports/idoklad/credentials', [IdokladCredentialsAction::class, 'status']);
        $app->put    ('/api/admin/imports/idoklad/credentials', [IdokladCredentialsAction::class, 'update']);
        $app->delete ('/api/admin/imports/idoklad/credentials', [IdokladCredentialsAction::class, 'delete']);
        $app->post   ('/api/admin/imports/idoklad/start',       StartIdokladImportAction::class);

        // Fakturoid (fáze 2b) — credentials + start
        $app->get    ('/api/admin/imports/fakturoid/credentials', [FakturoidCredentialsAction::class, 'status']);
        $app->put    ('/api/admin/imports/fakturoid/credentials', [FakturoidCredentialsAction::class, 'update']);
        $app->delete ('/api/admin/imports/fakturoid/credentials', [FakturoidCredentialsAction::class, 'delete']);
        $app->post   ('/api/admin/imports/fakturoid/start',       StartFakturoidImportAction::class);

        // F7 — AI extrakční brána (LlmGateway): per-provider credentials (admin-only).
        // všichni provideři (LlmProviderRegistry::PROVIDERS) přes jeden endpoint.
        $app->get    ('/api/admin/imports/ai/credentials',        [AiProviderCredentialsAction::class, 'status']);
        $app->put    ('/api/admin/imports/ai/credentials',        [AiProviderCredentialsAction::class, 'update']);
        $app->delete ('/api/admin/imports/ai/credentials',        [AiProviderCredentialsAction::class, 'delete']);
        // TestConnection bez změny uložených creds (admin-only; default 403 fallback).
        $app->post   ('/api/admin/imports/ai/credentials/test',   [AiProviderCredentialsAction::class, 'test']);
        // Ollama: modely nainstalované na zadané adrese (admin-only, přes SSRF guard).
        // POST, ne GET: request jde ze serveru ven a podvržený odkaz nesmí projít bez CSRF tokenu.
        $app->post   ('/api/admin/imports/ai/ollama/models',     [AiProviderCredentialsAction::class, 'ollamaModels']);
        $app->post   ('/api/admin/imports/ai/{provider:anthropic|openai|gemini}/models', [AiProviderCredentialsAction::class, 'cloudModels']);
        // Ladění extrakce (poznámky do promptu + rychle/přesně). Žádné secrety.
        $app->put    ('/api/admin/imports/ai/tuning',             [AiProviderCredentialsAction::class, 'updateTuning']);

        // Anthropic Claude AI extraction (fáze 2c) — BYOK + synchronní PDF extract.
        // /anthropic/credentials zůstává jako back-compat alias (F7 §3.8).
        $app->get    ('/api/admin/imports/anthropic/credentials', [AnthropicCredentialsAction::class, 'status']);
        $app->put    ('/api/admin/imports/anthropic/credentials', [AnthropicCredentialsAction::class, 'update']);
        $app->delete ('/api/admin/imports/anthropic/credentials', [AnthropicCredentialsAction::class, 'delete']);
        $app->post   ('/api/admin/imports/ai-extract-pdf',        AiExtractPdfAction::class);
        // Prodejní zrcadlo — AI import vydané faktury (ISDOC priorita, AI fallback → draft vydané faktury).
        $app->post   ('/api/admin/imports/ai-extract-pdf-issued', AiExtractPdfIssuedAction::class);
        $app->get    ('/api/admin/imports/ai-extract-pdf/status',        [AiProviderCredentialsAction::class, 'extractionStatus']);
        $app->get    ('/api/admin/imports/ai-extract-pdf-issued/status', [AiProviderCredentialsAction::class, 'issuedExtractionStatus']);

        // CRM dashboard (fáze 5)
        $app->get    ('/api/crm/overview',     [CrmDashboardAction::class, 'overview']);
        $app->get    ('/api/crm/monthly',      [CrmDashboardAction::class, 'monthly']);
        $app->get    ('/api/crm/top-clients',  [CrmDashboardAction::class, 'topClients']);
        $app->get    ('/api/crm/top-vendors',  [CrmDashboardAction::class, 'topVendors']);
        $app->get    ('/api/crm/aging-receivables', [CrmDashboardAction::class, 'agingReceivables']);
        $app->get    ('/api/crm/aging-payables',    [CrmDashboardAction::class, 'agingPayables']);
        $app->get    ('/api/crm/yearly',            [CrmDashboardAction::class, 'yearly']);
        $app->get    ('/api/crm/dso',               [CrmDashboardAction::class, 'dso']);
        $app->get    ('/api/crm/payment-punctuality', [CrmDashboardAction::class, 'punctuality']);
        $app->get    ('/api/crm/concentration',     [CrmDashboardAction::class, 'concentration']);
        $app->get    ('/api/crm/vendor-concentration', [CrmDashboardAction::class, 'vendorConcentration']);
        $app->get    ('/api/crm/dpo',               [CrmDashboardAction::class, 'dpo']);
        $app->get    ('/api/crm/expense-breakdown', [CrmDashboardAction::class, 'expenseBreakdown']);
        $app->get    ('/api/crm/revenue-breakdown', [CrmDashboardAction::class, 'revenueBreakdown']);
        $app->get    ('/api/crm/churn-risk',        [CrmDashboardAction::class, 'churnRisk']);
        $app->get    ('/api/crm/action-items',      [CrmDashboardAction::class, 'actionItems']);
        // Doplatek DPPO má vlastní endpoint — je to nejdražší výpočet feedu a
        // dashboard na něj nemá čekat. Musí být PŘED /{script}-like patterny níže.
        $app->get    ('/api/crm/action-items/tax-balance', [CrmDashboardAction::class, 'taxBalanceItem']);
        $app->post   ('/api/crm/action-items/dismiss', [CrmDashboardAction::class, 'dismissActionItem']);
        $app->post   ('/api/crm/action-items/restore', [CrmDashboardAction::class, 'restoreActionItem']);
        $app->post   ('/api/crm/action-items/restore-all', [CrmDashboardAction::class, 'restoreAllActionItems']);
        $app->get    ('/api/crm/cash-flow-forecast', [CrmDashboardAction::class, 'cashFlowForecast']);
        $app->get    ('/api/crm/late-risk',         [CrmDashboardAction::class, 'lateRisk']);
        $app->get    ('/api/crm/reminder-effectiveness', [CrmDashboardAction::class, 'reminderEffectiveness']);
        $app->get    ('/api/crm/payment-time-histogram', [CrmDashboardAction::class, 'paymentTimeHistogram']);
        $app->get    ('/api/crm/tax-calendar', [CrmDashboardAction::class, 'taxCalendar']);
        $app->post   ('/api/crm/recompute',    [CrmDashboardAction::class, 'recompute']);

        // Přehled firem pro účetní kancelář (cross-supplier dashboard, Fáze F,
        // audit 2026-07 P2/M) — NENÍ scoped na X-Supplier-Id, agreguje přes
        // user_suppliers membership. RBAC: READONLY_RULES (accountant/admin/
        // readonly), role 'client' zamítnuta (PermissionMiddleware terminální větev).
        $app->get    ('/api/portfolio/overview', [PortfolioAction::class, 'overview']);
        $app->get    ('/api/portfolio/agendas', [\MyInvoice\Action\Portfolio\PortfolioAgendaAction::class, 'overview']);
        $app->get    ('/api/portfolio/obligations', [\MyInvoice\Action\Portfolio\PortfolioAgendaAction::class, 'obligations']);
        $app->put    ('/api/portfolio/obligations/watch-from', [\MyInvoice\Action\Portfolio\PortfolioAgendaAction::class, 'watchFrom']);
        $app->get    ('/api/portfolio/agenda-completions', [\MyInvoice\Action\Portfolio\PortfolioAgendaAction::class, 'completions']);
        $app->post   ('/api/portfolio/agendas/auto-setup', [\MyInvoice\Action\Portfolio\PortfolioAgendaAction::class, 'autoSetup']);
        $app->put    ('/api/portfolio/agendas/{supplierId:[0-9]+}/{agendaCode:[a-z_]+}/rule', [\MyInvoice\Action\Portfolio\PortfolioAgendaAction::class, 'saveRule']);
        $app->put    ('/api/portfolio/agendas/{supplierId:[0-9]+}/{agendaCode:[a-z_]+}/period', [\MyInvoice\Action\Portfolio\PortfolioAgendaAction::class, 'savePeriod']);
        $app->get    ('/api/portfolio/group-dashboard', \MyInvoice\Action\Portfolio\GroupDashboardAction::class);
        // Souhrn měsíční kontroly jedné firmy do přehledu — vlastní endpoint, aby se
        // tabulka firem zobrazila hned a kontroly se dotáhly až po ní.
        $app->get    ('/api/portfolio/monthly-check/{supplierId:[0-9]+}', [PortfolioAction::class, 'monthlyCheck']);

        // Kokpit Automat — cross-supplier read model; mutace návrhů zůstávají na
        // tenant-scoped bankovních endpointech.
        $app->get    ('/api/automation/feed',      [\MyInvoice\Action\Automation\AutomationFeedAction::class, 'feed']);
        $app->get    ('/api/automation/counts',    [\MyInvoice\Action\Automation\AutomationFeedAction::class, 'counts']);
        $app->get    ('/api/automation/stats',     [\MyInvoice\Action\Automation\AutomationFeedAction::class, 'stats']);
        $app->get    ('/api/automation/overview',  [\MyInvoice\Action\Automation\AutomationFeedAction::class, 'overview']);
        $app->get    ('/api/automation/checklist', [\MyInvoice\Action\Automation\AutomationFeedAction::class, 'checklist']);
        $app->get    ('/api/automation/history',   [\MyInvoice\Action\Automation\AutomationFeedAction::class, 'history']);
        $app->get    ('/api/automation/recommendations', [\MyInvoice\Action\Automation\AutomationRecommendationAction::class, 'recommendations']);
        $app->post   ('/api/automation/recommendations/refresh', [\MyInvoice\Action\Automation\AutomationRecommendationAction::class, 'refresh']);
        $app->post   ('/api/automation/recommendations/apply', [\MyInvoice\Action\Automation\AutomationRecommendationStateAction::class, 'apply']);
        $app->post   ('/api/automation/recommendations/dismiss', [\MyInvoice\Action\Automation\AutomationRecommendationStateAction::class, 'dismiss']);
        $app->post   ('/api/automation/recommendations/restore', [\MyInvoice\Action\Automation\AutomationRecommendationStateAction::class, 'restore']);
        $app->get    ('/api/automation/safe-auto', [\MyInvoice\Action\Automation\AutomationSafeAutoAction::class, 'list']);
        $app->post   ('/api/automation/safe-auto/{id:[0-9]+}/enable', [\MyInvoice\Action\Automation\AutomationSafeAutoAction::class, 'enable']);
        $app->get    ('/api/automation/recommendations/job', [\MyInvoice\Action\Automation\AutomationRecommendationJobAction::class, 'status']);
        $app->post   ('/api/automation/recommendations/job', [\MyInvoice\Action\Automation\AutomationRecommendationJobAction::class, 'start']);
        $app->get    ('/api/automation/wizard/analysis', [\MyInvoice\Action\Automation\AutomationWizardAction::class, 'analysis']);
        $app->post   ('/api/automation/wizard/apply',    [\MyInvoice\Action\Automation\AutomationWizardAction::class, 'apply']);
        $app->post   ('/api/ai/suggestions/{id:[0-9]+}/accept', [\MyInvoice\Action\Ai\AiSuggestionAction::class, 'accept']);
        $app->post   ('/api/ai/suggestions/{id:[0-9]+}/reject', [\MyInvoice\Action\Ai\AiSuggestionAction::class, 'reject']);

        // Klientský portál (Epic F6) — agregovaný přehled hospodaření aktivní firmy,
        // dostupný všem přihlášeným rolím (klient = primární konzument).
        $app->get    ('/api/portal/summary',   \MyInvoice\Action\Portal\PortalSummaryAction::class);

        // Vyžádání chybějících dokladů od klienta (Fáze F, audit 2026-07):
        //   účetní pohled (accountant|admin CRUD, readonly GET) — PermissionMiddleware níže.
        $app->get('/api/document-messages', [\MyInvoice\Action\Document\CompanyMessageAction::class, 'list']);
        $app->get('/api/document-messages/unread', [\MyInvoice\Action\Document\CompanyMessageAction::class, 'unread']);
        $app->get('/api/document-messages/latest-open', [\MyInvoice\Action\Document\CompanyMessageAction::class, 'latestOpen']);
        $app->get('/api/document-messages/deadlines', [\MyInvoice\Action\Document\CompanyMessageAction::class, 'deadlines']);
        $app->get('/api/document-messages/workload', \MyInvoice\Action\Document\CompanyMessageWorkloadAction::class);
        $app->get('/api/document-messages/assignees', [\MyInvoice\Action\Document\CompanyMessageAction::class, 'assignees']);
        $app->get('/api/document-messages/context/{kind:[a-z_]+}/{targetId:[0-9]+}', [\MyInvoice\Action\Document\CompanyMessageContextAction::class, 'find']);
        $app->post('/api/document-messages', [\MyInvoice\Action\Document\CompanyMessageAction::class, 'create']);
        $app->get('/api/document-messages/{id:[0-9]+}', [\MyInvoice\Action\Document\CompanyMessageAction::class, 'get']);
        $app->get('/api/document-messages/{id:[0-9]+}/context', [\MyInvoice\Action\Document\CompanyMessageContextAction::class, 'get']);
        $app->post('/api/document-messages/{id:[0-9]+}/replies', [\MyInvoice\Action\Document\CompanyMessageAction::class, 'reply']);
        $app->post('/api/document-messages/{id:[0-9]+}/workflow', [\MyInvoice\Action\Document\CompanyMessageAction::class, 'updateWorkflow']);
        $app->post('/api/document-messages/{id:[0-9]+}/archive', [\MyInvoice\Action\Document\CompanyMessageAction::class, 'archive']);
        $app->post('/api/document-messages/{id:[0-9]+}/restore', [\MyInvoice\Action\Document\CompanyMessageAction::class, 'restore']);
        $app->delete('/api/document-messages/{id:[0-9]+}', [\MyInvoice\Action\Document\CompanyMessageAction::class, 'delete']);
        $app->post('/api/document-messages/{id:[0-9]+}/read', [\MyInvoice\Action\Document\CompanyMessageAction::class, 'markRead']);
        $app->get('/api/document-messages/{id:[0-9]+}/attachments/{messageId:[0-9]+}', [\MyInvoice\Action\Document\CompanyMessageAction::class, 'download']);
        $app->post('/api/document-messages/{id:[0-9]+}/attachments/{messageId:[0-9]+}/intake', [\MyInvoice\Action\Document\CompanyMessageContextAction::class, 'intake']);

        $app->get('/api/document-collections', [\MyInvoice\Action\Document\ClientDocumentCollectionAction::class, 'list']);
        $app->get('/api/document-collections/{id:[0-9]+}', [\MyInvoice\Action\Document\ClientDocumentCollectionAction::class, 'get']);
        $app->put('/api/document-collections/settings', [\MyInvoice\Action\Document\ClientDocumentCollectionAction::class, 'saveSettings']);
        $app->put('/api/document-collections/{id:[0-9]+}/items/{itemId:[0-9]+}', [\MyInvoice\Action\Document\ClientDocumentCollectionAction::class, 'setItem']);
        $app->post('/api/document-collections/{id:[0-9]+}/items/{itemId:[0-9]+}/upload', [\MyInvoice\Action\Document\ClientDocumentCollectionAction::class, 'upload']);
        $app->delete('/api/document-collections/{id:[0-9]+}/items/{itemId:[0-9]+}/uploads/{submissionId:[0-9]+}', [\MyInvoice\Action\Document\ClientDocumentCollectionAction::class, 'unlink']);
        $app->post('/api/document-collections/{id:[0-9]+}/submit', [\MyInvoice\Action\Document\ClientDocumentCollectionAction::class, 'submit']);
        $app->post('/api/document-collections/{id:[0-9]+}/review', [\MyInvoice\Action\Document\ClientDocumentCollectionAction::class, 'review']);

        $app->get    ('/api/document-requests',                [\MyInvoice\Action\Document\DocumentRequestAction::class, 'list']);
        $app->post   ('/api/document-requests',                [\MyInvoice\Action\Document\DocumentRequestAction::class, 'create']);
        $app->get    ('/api/document-requests/{id:[0-9]+}',    [\MyInvoice\Action\Document\DocumentRequestAction::class, 'get']);
        $app->post   ('/api/document-requests/{id:[0-9]+}/resolve', [\MyInvoice\Action\Document\DocumentRequestAction::class, 'resolve']);
        $app->post   ('/api/document-requests/{id:[0-9]+}/reopen',  [\MyInvoice\Action\Document\DocumentRequestAction::class, 'reopen']);
        $app->delete ('/api/document-requests/{id:[0-9]+}',    [\MyInvoice\Action\Document\DocumentRequestAction::class, 'delete']);

        //   klientský portál — vlastní požadavky + předání originálu do staging fronty.
        $app->get    ('/api/portal/document-requests',                    [\MyInvoice\Action\Portal\PortalDocumentRequestAction::class, 'list']);
        $app->post   ('/api/portal/document-requests/{id:[0-9]+}/upload', [\MyInvoice\Action\Portal\PortalDocumentRequestAction::class, 'upload']);
        $app->get    ('/api/portal/purchase-invoice-submissions', [\MyInvoice\Action\Portal\PortalPurchaseInvoiceSubmissionAction::class, 'list']);
        $app->post   ('/api/portal/purchase-invoice-submissions', [\MyInvoice\Action\Portal\PortalPurchaseInvoiceSubmissionAction::class, 'upload']);
        $app->get    ('/api/portal/purchase-invoice-submissions/cloud-settings', [\MyInvoice\Action\PurchaseInvoice\PurchaseCloudSettingsAction::class, 'get']);
        $app->put    ('/api/portal/purchase-invoice-submissions/cloud-settings', [\MyInvoice\Action\PurchaseInvoice\PurchaseCloudSettingsAction::class, 'save']);
        $app->delete ('/api/portal/purchase-invoice-submissions/cloud-settings', [\MyInvoice\Action\PurchaseInvoice\PurchaseCloudSettingsAction::class, 'delete']);
        $app->post   ('/api/portal/purchase-invoice-submissions/cloud-settings/verify', [\MyInvoice\Action\PurchaseInvoice\PurchaseCloudSettingsAction::class, 'verify']);
        $app->post   ('/api/portal/purchase-invoice-submissions/cloud-settings/enabled', [\MyInvoice\Action\PurchaseInvoice\PurchaseCloudSettingsAction::class, 'setEnabled']);
        $app->post   ('/api/portal/purchase-invoice-submissions/cloud-settings/onedrive/start', [\MyInvoice\Action\PurchaseInvoice\PurchaseCloudSettingsAction::class, 'startPersonal']);
        $app->post   ('/api/portal/purchase-invoice-submissions/cloud-settings/onedrive/poll', [\MyInvoice\Action\PurchaseInvoice\PurchaseCloudSettingsAction::class, 'pollPersonal']);
        $app->get    ('/api/portal/purchase-invoice-submissions/cloud-settings/microsoft', [\MyInvoice\Action\PurchaseInvoice\PurchaseCloudSettingsAction::class, 'microsoftOptions']);
        $app->post   ('/api/portal/purchase-invoice-submissions/cloud-settings/microsoft', [\MyInvoice\Action\PurchaseInvoice\PurchaseCloudSettingsAction::class, 'microsoft']);
        $app->get    ('/api/portal/purchase-invoice-submissions/dimensions', [\MyInvoice\Action\Portal\PortalPurchaseInvoiceSubmissionAction::class, 'dimensions']);
        $app->delete ('/api/portal/purchase-invoice-submissions/{id:[0-9]+}', [\MyInvoice\Action\Portal\PortalPurchaseInvoiceSubmissionAction::class, 'delete']);
        $app->post   ('/api/portal/purchase-invoice-submissions/{id:[0-9]+}/resubmit', [\MyInvoice\Action\Portal\PortalPurchaseInvoiceSubmissionAction::class, 'resubmit']);
        $app->get    ('/api/portal/purchase-invoice-submissions/{id:[0-9]+}/preview', [\MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceSubmissionFileAction::class, 'portalPreview']);
        $app->get    ('/api/portal/purchase-invoice-submissions/{id:[0-9]+}/download', [\MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceSubmissionFileAction::class, 'portalDownload']);

        // EPO výkazy (fáze 6) — DPH přiznání DPHDP3
        $app->get    ('/api/reports/dphdp3/settings', [DphPriznaniAction::class, 'settings']);
        $app->get    ('/api/reports/dphdp3/preview',  [DphPriznaniAction::class, 'preview']);
        $app->get    ('/api/reports/dphdp3/trend',    [DphPriznaniAction::class, 'trend']);
        $app->get    ('/api/reports/dphdp3/drafts-prediction', [DphPriznaniAction::class, 'draftsPrediction']);
        // Fronta „doklady změněné po podání" (C7') — kandidáti na dodatečné přiznání.
        $app->get    ('/api/reports/dphdp3/post-filing-changes', [DphPriznaniAction::class, 'postFilingChanges']);
        $app->get    ('/api/reports/dphdp3',          [DphPriznaniAction::class, 'download']);
        // § 74b — korekce odpočtu dlužníka u neuhrazených závazků (audit §2.5): GET dry-run
        // náhled (účetní|admin), POST zaevidování období do ledgeru (reports.finalize).
        $app->get    ('/api/reports/s74b/preview',    [\MyInvoice\Action\Report\Section74bAction::class, 'preview']);
        $app->post   ('/api/reports/s74b/record',     [\MyInvoice\Action\Report\Section74bAction::class, 'record']);
        // Oprava vykázaná mimo MyÚčto (převzaté firmy): do čisté korekce ano, do přiznání ne.
        $app->post   ('/api/reports/s74b/external',   [\MyInvoice\Action\Report\Section74bAction::class, 'markExternal']);
        $app->delete ('/api/reports/s74b/external/{id:[0-9]+}', [\MyInvoice\Action\Report\Section74bAction::class, 'undoExternal']);
        // § 46 — věřitelská oprava u nedobytné pohledávky. Oprava se ZADÁVÁ (právní důvod
        // systém neověří), obnova po úhradě (§ 46e) se odvozuje z evidovaných úhrad.
        $app->get    ('/api/reports/s46/candidates',   [\MyInvoice\Action\Report\Section46Action::class, 'candidates']);
        $app->post   ('/api/reports/s46/correction',   [\MyInvoice\Action\Report\Section46Action::class, 'correction']);
        $app->get    ('/api/reports/s46/restorations', [\MyInvoice\Action\Report\Section46Action::class, 'restorationsPreview']);
        $app->post   ('/api/reports/s46/restorations', [\MyInvoice\Action\Report\Section46Action::class, 'restorationsRecord']);
        // § 43 oprava VÝŠE daně per doklad — zpětně do období původního plnění.
        $app->get    ('/api/reports/s43',              [\MyInvoice\Action\Report\Section43Action::class, 'list']);
        $app->post   ('/api/reports/s43',              [\MyInvoice\Action\Report\Section43Action::class, 'create']);
        $app->delete ('/api/reports/s43/{id:[0-9]+}',  [\MyInvoice\Action\Report\Section43Action::class, 'delete']);
        // § 79 / § 79a odpočet při registraci a jeho snížení při zrušení registrace (ř. 45).
        // Eviduje účetní — podmínku „je součástí obchodního majetku" systém z dokladů nevidí.
        // § 78a ZDPH: každoroční úprava odpočtu u dlouhodobého majetku (ř. 60).
        $app->get    ('/api/reports/s78',                        [\MyInvoice\Action\Report\Section78Action::class, 'list']);
        $app->get    ('/api/reports/s78/asset/{id:[0-9]+}',      [\MyInvoice\Action\Report\Section78Action::class, 'asset']);
        $app->post   ('/api/reports/s78',                        [\MyInvoice\Action\Report\Section78Action::class, 'create']);
        $app->put    ('/api/reports/s78/{id:[0-9]+}/ratio',      [\MyInvoice\Action\Report\Section78Action::class, 'ratio']);
        $app->delete ('/api/reports/s78/{id:[0-9]+}',            [\MyInvoice\Action\Report\Section78Action::class, 'delete']);
        $app->get    ('/api/reports/s79',              [\MyInvoice\Action\Report\Section79Action::class, 'list']);
        $app->post   ('/api/reports/s79',              [\MyInvoice\Action\Report\Section79Action::class, 'create']);
        $app->delete ('/api/reports/s79/{id:[0-9]+}',  [\MyInvoice\Action\Report\Section79Action::class, 'delete']);
        // § 36a ZDPH / § 23 odst. 7 ZDP — spojené osoby, ceny obvyklé, úprava základu daně.
        $app->get    ('/api/reports/related-parties',                          [\MyInvoice\Action\Report\RelatedPartyAction::class, 'overview']);
        $app->get    ('/api/reports/related-parties/adjustments',              [\MyInvoice\Action\Report\RelatedPartyAction::class, 'adjustments']);
        $app->post   ('/api/reports/related-parties/adjustments',              [\MyInvoice\Action\Report\RelatedPartyAction::class, 'createAdjustment']);
        $app->delete ('/api/reports/related-parties/adjustments/{id:[0-9]+}',  [\MyInvoice\Action\Report\RelatedPartyAction::class, 'deleteAdjustment']);
        // § 76 koeficient krácení nároku na odpočet (C2'): GET čtení, PUT zálohový
        // koeficient (účetní|admin), POST /settle roční vypořádání (admin-only).
        $app->get    ('/api/reports/vat-coefficient',        [VatCoefficientAction::class, 'get']);
        $app->put    ('/api/reports/vat-coefficient',        [VatCoefficientAction::class, 'setProvisional']);
        $app->post   ('/api/reports/vat-coefficient/settle', [VatCoefficientAction::class, 'settle']);
        // Kontrolní hlášení DPHKH1 (vždy měsíční)
        $app->get    ('/api/reports/dphkh1/preview',  [KontrolniHlaseniAction::class, 'preview']);
        $app->get    ('/api/reports/dphkh1',          [KontrolniHlaseniAction::class, 'download']);
        // Kniha DPH (interní VAT žurnál — NE EPO podání, vždy měsíční)
        $app->get    ('/api/reports/dph-book/preview', [DphBookAction::class, 'preview']);
        $app->get    ('/api/reports/dph-book',         [DphBookAction::class, 'download']);
        // DPH podle dimenze — evidence DPH za období po hodnotách typu dimenze s kontrolou na
        // přiznání a obrat účtu 343. Práva jako Kniha DPH (náhled reports, export reports.export).
        $app->get    ('/api/reports/vat-by-dimension/preview', [\MyInvoice\Action\Report\VatDimensionReportAction::class, 'preview']);
        $app->get    ('/api/reports/vat-by-dimension',         [\MyInvoice\Action\Report\VatDimensionReportAction::class, 'download']);
        // Evidence pro KH (issue #142) — soupis dokladů oddílu KH, PDF/XLSX export.
        $app->get    ('/api/reports/kh-evidence/preview', [\MyInvoice\Action\Report\KhEvidenceAction::class, 'preview']);
        $app->get    ('/api/reports/kh-evidence',         [\MyInvoice\Action\Report\KhEvidenceAction::class, 'download']);
        $app->get    ('/api/reports/submissions/{id:[0-9]+}/kh-evidence',        [\MyInvoice\Action\Report\KhEvidenceAction::class, 'submittedPreview']);
        $app->get    ('/api/reports/submissions/{id:[0-9]+}/kh-evidence/export', [\MyInvoice\Action\Report\KhEvidenceAction::class, 'submittedDownload']);
        // OSS (One Stop Shop) — kvartální dashboard; zařazení řádků se odvozuje automaticky.
        $app->get    ('/api/reports/oss/preview',      [OssReportAction::class, 'preview']);
        // Práh 10 000 EUR (§ 8 odst. 3 ZDPH) — bez guardu oss_disabled, protože ho
        // potřebuje znát právě ten, kdo ještě registrovaný není.
        $app->get    ('/api/reports/oss/threshold',    [OssReportAction::class, 'threshold']);
        $app->get('/api/reports/oss/threshold/items', [\MyInvoice\Action\Oss\OssThresholdItemsAction::class, 'index']);
        $app->put('/api/reports/oss/threshold/items/{id:[0-9]+}', [\MyInvoice\Action\Oss\OssThresholdItemsAction::class, 'classify']);
        // Archiv OSS podání, rekonciliace a evidence § 110f. Vlastní Action, ale POD
        // /api/reports/oss — díky tomu je chytí modulový fallback `reports` READ
        // v RoutePermissionMap a export navíc pravidlo `reports.export` (klíč `export`
        // v cestě). Detail snapshotu a stažení XML sdílí /api/reports/submissions/{id}.
        $app->get    ('/api/reports/oss/submissions',      [OssFilingArchiveAction::class, 'archive']);
        $app->get    ('/api/reports/oss/reconciliation',   [OssFilingArchiveAction::class, 'reconciliation']);
        $app->get    ('/api/reports/oss/evidence',         [OssFilingArchiveAction::class, 'evidence']);
        $app->get    ('/api/reports/oss/evidence/export',  [OssFilingArchiveAction::class, 'evidenceExport']);
        $app->get    ('/api/reports/oss',              [OssReportAction::class, 'download']);
        // Audit kurzů vs. ČNB (§C / K4) — cizoměnové doklady s odchylkou účetního kurzu od ČNB
        $app->get    ('/api/reports/cnb-rate-audit',   \MyInvoice\Action\Report\CnbRateAuditAction::class);
        // Úplnost číselné řady vydaných dokladů (FR3, vendor audit 2026-08) — mezera
        // v řadě je auditní signál pro FÚ. Read-only, dostupné bez ohledu na účetní režim.
        $app->get    ('/api/reports/invoice-series-completeness', \MyInvoice\Action\Report\InvoiceSeriesCompletenessAction::class);
        // Měsíční export — background job: jeden ZIP s vybranými exporty za měsíc
        // (VF/PF PDF+ISDOC, výpisy PDF+GPC, Kniha DPH). Běží na pozadí (import_jobs).
        // Plánovaný export dokladů do Pohody e-mailem účetní (nastavení, evidence běhů, spustit teď).
        $app->get    ('/api/reports/pohoda-schedule',     [\MyInvoice\Action\Report\PohodaScheduleAction::class, 'get']);
        $app->put    ('/api/reports/pohoda-schedule',     [\MyInvoice\Action\Report\PohodaScheduleAction::class, 'save']);
        $app->post   ('/api/reports/pohoda-schedule/run', [\MyInvoice\Action\Report\PohodaScheduleAction::class, 'run']);
        $app->get    ('/api/reports/monthly-export/preview',                  [MonthlyExportAction::class, 'preview']);
        $app->post   ('/api/reports/monthly-export/start',                    [MonthlyExportAction::class, 'start']);
        $app->get    ('/api/reports/monthly-export/jobs',                     [MonthlyExportAction::class, 'list']);
        $app->get    ('/api/reports/monthly-export/jobs/{id:[0-9]+}',          [MonthlyExportAction::class, 'jobStatus']);
        $app->get    ('/api/reports/monthly-export/jobs/{id:[0-9]+}/download', [MonthlyExportAction::class, 'download']);
        $app->post   ('/api/reports/monthly-export/jobs/{id:[0-9]+}/cancel',   [MonthlyExportAction::class, 'cancel']);
        $app->delete ('/api/reports/monthly-export/jobs/{id:[0-9]+}',          [MonthlyExportAction::class, 'delete']);
        // Uzávěrkový balíček — background job: jeden ZIP se VŠEMI sestavami uzávěrky
        // účetního období (rozvaha, výsledovka, hlavní kniha, deník, obratová předvaha,
        // Kniha DPH, přiznání k dani). Jen podvojné účetnictví (guard v Action).
        $app->get    ('/api/reports/closing-package/preview',                  [ClosingPackageAction::class, 'preview']);
        $app->post   ('/api/reports/closing-package/start',                    [ClosingPackageAction::class, 'start']);
        $app->get    ('/api/reports/closing-package/jobs',                     [ClosingPackageAction::class, 'list']);
        $app->get    ('/api/reports/closing-package/jobs/{id:[0-9]+}',          [ClosingPackageAction::class, 'jobStatus']);
        $app->get    ('/api/reports/closing-package/jobs/{id:[0-9]+}/download', [ClosingPackageAction::class, 'download']);
        $app->post   ('/api/reports/closing-package/jobs/{id:[0-9]+}/cancel',   [ClosingPackageAction::class, 'cancel']);
        $app->delete ('/api/reports/closing-package/jobs/{id:[0-9]+}',          [ClosingPackageAction::class, 'delete']);
        // Souhrnné hlášení DPHSHV (EU dodání, měsíční — podávají i identifikované osoby)
        $app->get    ('/api/reports/dphshv/preview',  [SouhrnneHlaseniAction::class, 'preview']);
        $app->get    ('/api/reports/dphshv',          [SouhrnneHlaseniAction::class, 'download']);
        // Tax submission archive (historie všech generovaných EPO XML)
        $app->post   ('/api/reports/submissions/check-xml',       [\MyInvoice\Action\Report\TaxSubmissionAction::class, 'checkXml']);
        $app->get    ('/api/reports/submissions',                 [\MyInvoice\Action\Report\TaxSubmissionAction::class, 'list']);
        $app->get    ('/api/reports/submissions/external/preview', [\MyInvoice\Action\Report\TaxSubmissionExternalAction::class, 'preview']);
        $app->post   ('/api/reports/submissions/external',        \MyInvoice\Action\Report\TaxSubmissionExternalAction::class);
        $app->get    ('/api/reports/submissions/settings',        [\MyInvoice\Action\Report\TaxSubmissionEpoAction::class, 'settings']);
        $app->put    ('/api/reports/submissions/settings',        [\MyInvoice\Action\Report\TaxSubmissionEpoAction::class, 'updateSettings']);
        $app->get    ('/api/reports/submissions/epo-credentials', [\MyInvoice\Action\Report\EpoDirectSubmissionAction::class, 'credentials']);
        $app->post   ('/api/reports/submissions/epo-credentials', [\MyInvoice\Action\Report\EpoDirectSubmissionAction::class, 'uploadCredential']);
        $app->put    ('/api/reports/submissions/epo-credentials/{credentialId:[0-9]+}/supplier', [\MyInvoice\Action\Report\EpoDirectSubmissionAction::class, 'setCredentialSupplier']);
        $app->delete ('/api/reports/submissions/epo-credentials/{credentialId:[0-9]+}', [\MyInvoice\Action\Report\EpoDirectSubmissionAction::class, 'deleteCredential']);
        // Podání datovou schránkou: směrování na schránky FÚ, zařazení do fronty,
        // odesílací brána, doručenka a zprávy od FÚ.
        $app->get    ('/api/reports/submissions/isds-routes',     [\MyInvoice\Action\Report\TaxSubmissionIsdsAction::class, 'routes']);
        $app->put    ('/api/reports/submissions/isds-routes',     [\MyInvoice\Action\Report\TaxSubmissionIsdsAction::class, 'saveRoutes']);
        $app->post   ('/api/reports/submissions/isds-gateway/outbox/{id:[0-9]+}', [\MyInvoice\Action\Submission\IsdsGatewayAction::class, 'taxStart']);
        $app->post   ('/api/reports/submissions/isds-gateway/callback', [\MyInvoice\Action\Submission\IsdsGatewayAction::class, 'taxComplete']);
        $app->post   ('/api/reports/submissions/{id:[0-9]+}/isds', [\MyInvoice\Action\Report\TaxSubmissionIsdsAction::class, 'enqueue']);
        $app->post   ('/api/reports/submissions/{id:[0-9]+}/isds-cancel', [\MyInvoice\Action\Report\TaxSubmissionIsdsAction::class, 'cancel']);
        $app->post   ('/api/reports/submissions/{id:[0-9]+}/isds-resolve-not-sent', [\MyInvoice\Action\Report\TaxSubmissionIsdsAction::class, 'resolveAsNotSent']);
        $app->post   ('/api/reports/submissions/{id:[0-9]+}/isds-receipt', [\MyInvoice\Action\Report\TaxSubmissionIsdsAction::class, 'uploadReceipt']);
        $app->get    ('/api/reports/submissions/{id:[0-9]+}/isds-inbox', [\MyInvoice\Action\Report\TaxSubmissionIsdsAction::class, 'inboxCandidates']);
        $app->post   ('/api/reports/submissions/{id:[0-9]+}/isds-inbox/{messageId:[0-9]+}', [\MyInvoice\Action\Report\TaxSubmissionIsdsAction::class, 'linkInbox']);
        $app->get    ('/api/reports/submissions/{id:[0-9]+}',     [\MyInvoice\Action\Report\TaxSubmissionAction::class, 'detail']);
        $app->get    ('/api/reports/submissions/{id:[0-9]+}/xml', [\MyInvoice\Action\Report\TaxSubmissionAction::class, 'downloadXml']);
        $app->get    ('/api/reports/submissions/{id:[0-9]+}/pdf', [\MyInvoice\Action\Report\TaxSubmissionAction::class, 'downloadPdf']);
        $app->get    ('/api/reports/submissions/{id:[0-9]+}/payment', [\MyInvoice\Action\Report\TaxSubmissionAction::class, 'payment']);
        $app->post   ('/api/reports/submissions/{id:[0-9]+}/epo-handoff', [\MyInvoice\Action\Report\TaxSubmissionEpoAction::class, 'handoff']);
        $app->post   ('/api/reports/submissions/{id:[0-9]+}/epo-handoff-check', [\MyInvoice\Action\Report\TaxSubmissionEpoAction::class, 'checkHandoff']);
        $app->post   ('/api/reports/submissions/{id:[0-9]+}/epo-test', [\MyInvoice\Action\Report\EpoDirectSubmissionAction::class, 'test']);
        $app->post   ('/api/reports/submissions/{id:[0-9]+}/epo-submit', [\MyInvoice\Action\Report\EpoDirectSubmissionAction::class, 'submit']);
        $app->post   ('/api/reports/submissions/{id:[0-9]+}/epo-status', [\MyInvoice\Action\Report\EpoDirectSubmissionAction::class, 'refreshStatus']);
        $app->post   ('/api/reports/submissions/{id:[0-9]+}/epo-attempts/{attemptId:[0-9]+}/confirmation', [\MyInvoice\Action\Report\EpoDirectSubmissionAction::class, 'recoverConfirmation']);
        $app->post   ('/api/reports/submissions/{id:[0-9]+}/epo-attempts/{attemptId:[0-9]+}/resolve-not-submitted', [\MyInvoice\Action\Report\EpoDirectSubmissionAction::class, 'resolveAsNotSubmitted']);
        // POST, ne GET: odhalení hesla pro dotaz na stav je vědomá akce se step-up ověřením
        // a auditní stopou, ne čtení, které by se dalo předvyplnit do odkazu nebo nacachovat.
        $app->post   ('/api/reports/submissions/{id:[0-9]+}/epo-attempts/{attemptId:[0-9]+}/state-password', [\MyInvoice\Action\Report\EpoDirectSubmissionAction::class, 'revealStatePassword']);
        $app->post   ('/api/reports/submissions/{id:[0-9]+}/artifacts', [\MyInvoice\Action\Report\TaxSubmissionEpoAction::class, 'uploadArtifacts']);
        $app->get    ('/api/reports/submissions/{id:[0-9]+}/artifacts/{artifactId:[0-9]+}/download', [\MyInvoice\Action\Report\TaxSubmissionEpoAction::class, 'downloadArtifact']);
        $app->post   ('/api/reports/submissions/{id:[0-9]+}/submit', [\MyInvoice\Action\Report\TaxSubmissionAction::class, 'submit']);
        $app->delete ('/api/reports/submissions/{id:[0-9]+}',     [\MyInvoice\Action\Report\TaxSubmissionAction::class, 'delete']);

        $app->get    ('/api/admin/imports/{id:[0-9]+}',         ImportJobStatusAction::class);
        $app->get    ('/api/admin/imports/{id:[0-9]+}/report',  \MyInvoice\Action\Admin\Import\ImportJobReportAction::class);
        $app->post   ('/api/admin/imports/{id:[0-9]+}/cancel',  CancelImportJobAction::class);
        $app->delete ('/api/admin/imports/{id:[0-9]+}',         \MyInvoice\Action\Admin\Import\DeleteImportJobAction::class);
        $app->get('/api/admin/user-sessions', [\MyInvoice\Action\Admin\UserSessionAction::class, 'list']);
        $app->post('/api/admin/user-sessions/terminate', [\MyInvoice\Action\Admin\UserSessionAction::class, 'terminateSelected']);
        $app->delete('/api/admin/user-sessions/{id}', [\MyInvoice\Action\Admin\UserSessionAction::class, 'terminate']);
        $app->get    ('/api/admin/users',           [UserAdminAction::class, 'list']);
        $app->get    ('/api/admin/users/license-usage', \MyInvoice\Action\License\LicenseUsageAction::class);
        $app->post   ('/api/admin/users',           [UserAdminAction::class, 'create']);
        $app->put    ('/api/admin/users/{id:[0-9]+}', [UserAdminAction::class, 'update']);
        $app->post   ('/api/admin/users/{id:[0-9]+}/password-link', [UserAdminAction::class, 'sendPasswordSetup']);
        $app->post   ('/api/admin/users/{id:[0-9]+}/mfa-reset', \MyInvoice\Action\Admin\UserMfaResetAction::class);
        $app->get    ('/api/admin/users/{id:[0-9]+}/identities', [\MyInvoice\Action\Admin\UserExternalIdentityAdminAction::class, 'list']);
        $app->post   ('/api/admin/users/{id:[0-9]+}/identities/invite', [\MyInvoice\Action\Admin\UserExternalIdentityAdminAction::class, 'invite']);
        $app->delete ('/api/admin/users/{id:[0-9]+}/identities/{identityId:[0-9]+}', [\MyInvoice\Action\Admin\UserExternalIdentityAdminAction::class, 'unlink']);
        $app->delete ('/api/admin/users/{id:[0-9]+}', [UserAdminAction::class, 'delete']);
        $app->delete ('/api/admin/users/{id:[0-9]+}/permanent', [UserAdminAction::class, 'purge']);
        // Epic F0 — membership uživatel ↔ supplier (fine-grained tenant přístup)
        $app->get    ('/api/admin/users/{id:[0-9]+}/suppliers', [\MyInvoice\Action\Admin\UserSupplierAdminAction::class, 'list']);
        $app->put    ('/api/admin/users/{id:[0-9]+}/suppliers', [\MyInvoice\Action\Admin\UserSupplierAdminAction::class, 'replace']);

        // Approval inbox (admin only) — globální seznam schvalování
        $app->get    ('/api/admin/approvals',       ApprovalListAction::class);

        // Email šablony (admin only)
        $app->get    ('/api/admin/email-templates',                                  [EmailTemplateAction::class, 'list']);
        $app->get    ('/api/admin/email-templates/{code:[a-z_]+}/{locale:cs|en}',    [EmailTemplateAction::class, 'get']);
        $app->put    ('/api/admin/email-templates/{code:[a-z_]+}/{locale:cs|en}',    [EmailTemplateAction::class, 'put']);
        $app->delete ('/api/admin/email-templates/{code:[a-z_]+}/{locale:cs|en}',    [EmailTemplateAction::class, 'delete']);

        // Firemní katalog šablon bankovních pravidel (session + bank.rules).
        $app->get    ('/api/admin/bank-rule-templates',              [BankRuleTemplateAdminAction::class, 'list']);
        $app->post   ('/api/admin/bank-rule-templates',              [BankRuleTemplateAdminAction::class, 'create']);
        $app->put    ('/api/admin/bank-rule-templates/{id:[0-9]+}',  [BankRuleTemplateAdminAction::class, 'update']);
        $app->delete ('/api/admin/bank-rule-templates/{id:[0-9]+}',  [BankRuleTemplateAdminAction::class, 'delete']);

        // Multi-supplier (M7)
        $app->get    ('/api/suppliers',                     [SettingsAction::class, 'listSuppliers']);
        $app->get    ('/api/suppliers/directory',           [SettingsAction::class, 'supplierDirectory']);
        $app->get    ('/api/suppliers/carry-over',          \MyInvoice\Action\Settings\SupplierCarryOverAction::class);
        $app->post   ('/api/suppliers',                     [SettingsAction::class, 'createSupplier']);
        $app->get    ('/api/suppliers/{id:[0-9]+}',         [SettingsAction::class, 'getSupplierById']);
        $app->put    ('/api/suppliers/{id:[0-9]+}',         [SettingsAction::class, 'updateSupplierById']);
        $app->delete ('/api/suppliers/{id:[0-9]+}',         [SettingsAction::class, 'deleteSupplierById']);
        $app->get    ('/api/suppliers/{id:[0-9]+}/delete-preview', [SettingsAction::class, 'deleteSupplierPreview']);

        // Settings (M6) — aktuální supplier (z X-Supplier-Id)
        $app->get ('/api/settings/supplier',                [SettingsAction::class, 'getSupplier']);
        $app->get ('/api/settings/tax-offices',             [\MyInvoice\Action\Settings\TaxOfficeCatalogAction::class, 'list']);
        $app->get    ('/api/settings/domains',                         [\MyInvoice\Action\Settings\SupplierDomainAction::class, 'list']);
        $app->post   ('/api/settings/domains',                         [\MyInvoice\Action\Settings\SupplierDomainAction::class, 'create']);
        $app->put    ('/api/settings/domains/{id:[0-9]+}',              [\MyInvoice\Action\Settings\SupplierDomainAction::class, 'update']);
        $app->post   ('/api/settings/domains/{id:[0-9]+}/challenge',    [\MyInvoice\Action\Settings\SupplierDomainAction::class, 'rotateChallenge']);
        $app->post   ('/api/settings/domains/{id:[0-9]+}/verify',       [\MyInvoice\Action\Settings\SupplierDomainAction::class, 'verify']);
        $app->post   ('/api/settings/domains/{id:[0-9]+}/activate',     [\MyInvoice\Action\Settings\SupplierDomainAction::class, 'activate']);
        $app->post   ('/api/settings/domains/{id:[0-9]+}/disable',      [\MyInvoice\Action\Settings\SupplierDomainAction::class, 'disable']);
        $app->delete ('/api/settings/domains/{id:[0-9]+}',              [\MyInvoice\Action\Settings\SupplierDomainAction::class, 'delete']);
        $app->put ('/api/settings/supplier',                [SettingsAction::class, 'updateSupplier']);
        // Historie plátcovství DPH (EPIC VH-01) — seznam vrací GET /api/settings/supplier.
        $app->post   ('/api/settings/vat-status-history',              [\MyInvoice\Action\Settings\VatStatusHistoryAction::class, 'save']);
        $app->delete ('/api/settings/vat-status-history/{id:[0-9]+}',  [\MyInvoice\Action\Settings\VatStatusHistoryAction::class, 'delete']);
        // § 6/§ 94 hlídač obratu pro banner Plátcovství DPH (EPIC VH-07).
        $app->get    ('/api/settings/vat-status-history/registration-check', [\MyInvoice\Action\Settings\VatStatusHistoryAction::class, 'registrationCheck']);
        // Historie zastoupení daňovým poradcem (§29/2 DŘ) — seznam vrací GET /api/settings/supplier.
        $app->post   ('/api/settings/tax-representation-history',             [\MyInvoice\Action\Settings\TaxRepresentationAction::class, 'save']);
        $app->delete ('/api/settings/tax-representation-history/{id:[0-9]+}', [\MyInvoice\Action\Settings\TaxRepresentationAction::class, 'delete']);
        $app->get ('/api/settings/ai-assist',               [\MyInvoice\Action\Settings\AiAssistSettingsAction::class, 'get']);
        $app->put ('/api/settings/ai-assist',               [\MyInvoice\Action\Settings\AiAssistSettingsAction::class, 'put']);
        $app->get ('/api/settings/mode-switch-preview',     [SettingsAction::class, 'modeSwitchPreview']);
        // Profil firmy — export/nahrání ručně vybudovaného nastavení (přežije nový převod firmy).
        $app->get ('/api/settings/company-profile',         [\MyInvoice\Action\Settings\CompanyProfileAction::class, 'export']);
        $app->post('/api/settings/company-profile/import',  [\MyInvoice\Action\Settings\CompanyProfileAction::class, 'import']);
        // Ciselnik CINNOSTI (CZ-NACE) - read-only referencni data pro c_okec.
        $app->get ('/api/settings/nace-codes',              \MyInvoice\Action\Settings\NaceCodesAction::class);
        $app->get ('/api/settings/accounting-activation/status', [AccountingActivationAction::class, 'status']);
        $app->post('/api/settings/accounting-activation/start', [AccountingActivationAction::class, 'start']);
        $app->get ('/api/settings/accounting-activation/opening', [AccountingActivationAction::class, 'opening']);
        $app->put ('/api/settings/accounting-activation/opening', [AccountingActivationAction::class, 'saveOpening']);
        $app->get('/api/settings/accounting-activation/opening/xlsx/template', [\MyInvoice\Action\Accounting\OpeningXlsxAction::class, 'balanceTemplate']);
        $app->post('/api/settings/accounting-activation/opening/xlsx', [\MyInvoice\Action\Accounting\OpeningXlsxAction::class, 'balancePreview']);
        $app->post('/api/settings/accounting-activation/opening/xlsx/analytic', [\MyInvoice\Action\Accounting\OpeningXlsxAction::class, 'createAnalytic']);
        $app->post('/api/settings/accounting-activation/opening/prefill', [AccountingActivationAction::class, 'prefillOpening']);
        $app->post('/api/settings/accounting-activation/dry-run', [AccountingActivationAction::class, 'dryRun']);
        $app->post('/api/settings/accounting-activation/execute', [AccountingActivationAction::class, 'execute']);
        $app->get ('/api/settings/accounting-activation/jobs', [AccountingActivationAction::class, 'jobs']);
        $app->get ('/api/settings/accounting-activation/jobs/{id:[0-9]+}', [AccountingActivationAction::class, 'job']);
        $app->post('/api/settings/accounting-activation/jobs/{id:[0-9]+}/cancel', [AccountingActivationAction::class, 'cancel']);
        $app->post('/api/settings/accounting-activation/jobs/{id:[0-9]+}/force-complete', [AccountingActivationAction::class, 'forceComplete']);
        $app->get ('/api/settings/supplier/invoice-counter', [SupplierInvoiceCounterAction::class, 'peek']);
        $app->put ('/api/settings/supplier/invoice-counter', SupplierInvoiceCounterAction::class);
        // Číselník řad všech druhů dokladů (migrace 2265).
        $app->get   ('/api/settings/number-series',                       [\MyInvoice\Action\Settings\NumberSeriesAction::class, 'list']);
        $app->get   ('/api/settings/number-series/completeness',          [\MyInvoice\Action\Settings\NumberSeriesAction::class, 'completeness']);
        $app->post  ('/api/settings/number-series',                       [\MyInvoice\Action\Settings\NumberSeriesAction::class, 'create']);
        $app->put   ('/api/settings/number-series/{id:[0-9]+}',           [\MyInvoice\Action\Settings\NumberSeriesAction::class, 'update']);
        $app->post  ('/api/settings/number-series/{id:[0-9]+}/default',   [\MyInvoice\Action\Settings\NumberSeriesAction::class, 'setDefault']);
        $app->delete('/api/settings/number-series/{id:[0-9]+}',           [\MyInvoice\Action\Settings\NumberSeriesAction::class, 'delete']);
        $app->get('/api/settings/email-templates', [SupplierEmailTemplateAction::class, 'list']);
        $app->get('/api/settings/email-templates/{code:[a-z_]+}/{locale:cs|en}', [SupplierEmailTemplateAction::class, 'get']);
        $app->put('/api/settings/email-templates/{code:[a-z_]+}/{locale:cs|en}', [SupplierEmailTemplateAction::class, 'put']);
        $app->delete('/api/settings/email-templates/{code:[a-z_]+}/{locale:cs|en}', [SupplierEmailTemplateAction::class, 'delete']);
        $app->post('/api/settings/email-templates/{code:[a-z_]+}/{locale:cs|en}/preview', [SupplierEmailTemplateAction::class, 'preview']);
        $app->get('/api/settings/client/email-templates', [SupplierEmailTemplateAction::class, 'list']);
        $app->get('/api/settings/client/email-templates/{code:[a-z_]+}/{locale:cs|en}', [SupplierEmailTemplateAction::class, 'get']);
        $app->put('/api/settings/client/email-templates/{code:[a-z_]+}/{locale:cs|en}', [SupplierEmailTemplateAction::class, 'put']);
        $app->delete('/api/settings/client/email-templates/{code:[a-z_]+}/{locale:cs|en}', [SupplierEmailTemplateAction::class, 'delete']);
        $app->post('/api/settings/client/email-templates/{code:[a-z_]+}/{locale:cs|en}/preview', [SupplierEmailTemplateAction::class, 'preview']);

        $app->get    ('/api/settings/email-profiles',       [EmailProfilesAction::class, 'list']);
        $app->post   ('/api/settings/email-profiles',       [EmailProfilesAction::class, 'create']);
        $app->post   ('/api/settings/email-profiles/test',  [EmailProfilesAction::class, 'testDraft']);
        $app->post   ('/api/settings/email-profiles/imap-test', [EmailProfilesAction::class, 'testImapSettings']);
        $app->post   ('/api/settings/email-profiles/folders', [EmailProfilesAction::class, 'browseImapFolders']);
        $app->post   ('/api/settings/email-profiles/{id:[0-9]+}/test', [EmailProfilesAction::class, 'test']);
        $app->post   ('/api/settings/email-profiles/{id:[0-9]+}/imap-test', [EmailProfilesAction::class, 'testImapSettings']);
        $app->post   ('/api/settings/email-profiles/{id:[0-9]+}/folders', [EmailProfilesAction::class, 'browseImapFolders']);
        $app->put    ('/api/settings/email-profiles/{id:[0-9]+}', [EmailProfilesAction::class, 'update']);
        $app->delete ('/api/settings/email-profiles/{id:[0-9]+}', [EmailProfilesAction::class, 'delete']);
        // Klientský allowlist používá stejné supplier-scoped akce, ale vlastní URL.
        // RoutePermissionMap na těchto aliasových cestách vyžaduje settings.company WRITE.
        // Klientská správa firemních podpisů má vlastní úzkou autorizační bránu.
        $app->get('/api/settings/client/signing', [SigningProfilesAction::class, 'client'])->setArgument('operation', 'settings');
        $app->get('/api/settings/client/signing/profiles', [SigningProfilesAction::class, 'client'])->setArgument('operation', 'listProfiles');
        $app->post('/api/settings/client/signing/profiles', [SigningProfilesAction::class, 'client'])->setArgument('operation', 'createProfile');
        $app->get('/api/settings/client/signing/profiles/{id:[0-9]+}', [SigningProfilesAction::class, 'client'])->setArgument('operation', 'getProfile');
        $app->put('/api/settings/client/signing/profiles/{id:[0-9]+}', [SigningProfilesAction::class, 'client'])->setArgument('operation', 'updateProfile');
        $app->delete('/api/settings/client/signing/profiles/{id:[0-9]+}', [SigningProfilesAction::class, 'client'])->setArgument('operation', 'deleteProfile');
        $app->get('/api/settings/client/signing/profiles/{id:[0-9]+}/credentials/certificate', [SigningProfilesAction::class, 'client'])->setArgument('operation', 'credentialCertificate');
        $app->post('/api/settings/client/signing/profiles/{id:[0-9]+}/credentials/certificate', [SigningProfilesAction::class, 'client'])->setArgument('operation', 'uploadCredentialCertificate');
        $app->put('/api/settings/client/signing/profiles/{id:[0-9]+}/credentials/certificate', [SigningProfilesAction::class, 'client'])->setArgument('operation', 'updateCredentialCertificate');
        $app->delete('/api/settings/client/signing/profiles/{id:[0-9]+}/credentials/certificate', [SigningProfilesAction::class, 'client'])->setArgument('operation', 'deleteCredentialCertificate');
        $app->get('/api/settings/client/pdf-signing', [SigningProfilesAction::class, 'client'])->setArgument('operation', 'pdfSettings');
        $app->put('/api/settings/client/pdf-signing/output-settings', [SigningProfilesAction::class, 'client'])->setArgument('operation', 'updatePdfOutputSettings');
        $app->put('/api/settings/client/pdf-signing/output-settings/{output_type:[a-z_]+}', [SigningProfilesAction::class, 'client'])->setArgument('operation', 'updatePdfOutputSetting');
        $app->post('/api/settings/client/pdf-signing/test', [SigningProfilesAction::class, 'client'])->setArgument('operation', 'testPdfSigning');
        $app->get    ('/api/settings/client/email-profiles',       [EmailProfilesAction::class, 'list']);
        $app->post   ('/api/settings/client/email-profiles',       [EmailProfilesAction::class, 'create']);
        $app->post   ('/api/settings/client/email-profiles/test',  [EmailProfilesAction::class, 'testDraft']);
        $app->post   ('/api/settings/client/email-profiles/imap-test', [EmailProfilesAction::class, 'testImapSettings']);
        $app->post   ('/api/settings/client/email-profiles/folders', [EmailProfilesAction::class, 'browseImapFolders']);
        $app->post   ('/api/settings/client/email-profiles/{id:[0-9]+}/test', [EmailProfilesAction::class, 'test']);
        $app->post   ('/api/settings/client/email-profiles/{id:[0-9]+}/imap-test', [EmailProfilesAction::class, 'testImapSettings']);
        $app->post   ('/api/settings/client/email-profiles/{id:[0-9]+}/folders', [EmailProfilesAction::class, 'browseImapFolders']);
        $app->put    ('/api/settings/client/email-profiles/{id:[0-9]+}', [EmailProfilesAction::class, 'update']);
        $app->delete ('/api/settings/client/email-profiles/{id:[0-9]+}', [EmailProfilesAction::class, 'delete']);
        $app->get    ('/api/settings/client/invoice-defaults', [ClientInvoiceDefaultsSettingsAction::class, 'get']);
        $app->put    ('/api/settings/client/invoice-defaults', [ClientInvoiceDefaultsSettingsAction::class, 'update']);
        $app->get    ('/api/settings/client/branding', [ClientBrandingSettingsAction::class, 'get']);
        $app->put    ('/api/settings/client/branding', [ClientBrandingSettingsAction::class, 'update']);
        $app->get    ('/api/settings/client/payment-qr', [ClientPaymentQrSettingsAction::class, 'get']);
        $app->put    ('/api/settings/client/payment-qr', [ClientPaymentQrSettingsAction::class, 'update']);
        $app->get    ('/api/settings/client/branding/preview', [EmailBrandingAction::class, 'preview']);
        $app->post   ('/api/settings/client/branding/logo', [EmailBrandingAction::class, 'uploadLogo']);
        $app->delete ('/api/settings/client/branding/logo', [EmailBrandingAction::class, 'deleteLogo']);
        $app->get    ('/api/settings/client/branding/profiles', [BrandingProfilesAction::class, 'list']);
        $app->post   ('/api/settings/client/branding/profiles', [BrandingProfilesAction::class, 'create']);
        $app->put    ('/api/settings/client/branding/profiles/{id:[0-9]+}', [BrandingProfilesAction::class, 'update']);
        $app->delete ('/api/settings/client/branding/profiles/{id:[0-9]+}', [BrandingProfilesAction::class, 'delete']);
        $app->post   ('/api/settings/client/branding/profiles/{id:[0-9]+}/default', [BrandingProfilesAction::class, 'setDefault']);
        $app->delete ('/api/settings/client/branding/profiles/default', [BrandingProfilesAction::class, 'clearDefault']);
        $app->post   ('/api/settings/client/branding/profiles/{id:[0-9]+}/logo', [BrandingProfilesAction::class, 'uploadLogo']);
        $app->delete ('/api/settings/client/branding/profiles/{id:[0-9]+}/logo', [BrandingProfilesAction::class, 'deleteLogo']);
        $app->get    ('/api/settings/branding-profiles',                 [BrandingProfilesAction::class, 'list']);
        $app->post   ('/api/settings/branding-profiles',                 [BrandingProfilesAction::class, 'create']);
        $app->put    ('/api/settings/branding-profiles/{id:[0-9]+}',     [BrandingProfilesAction::class, 'update']);
        $app->delete ('/api/settings/branding-profiles/{id:[0-9]+}',     [BrandingProfilesAction::class, 'delete']);
        $app->post   ('/api/settings/branding-profiles/{id:[0-9]+}/default', [BrandingProfilesAction::class, 'setDefault']);
        $app->delete ('/api/settings/branding-profiles/default', [BrandingProfilesAction::class, 'clearDefault']);
        $app->post   ('/api/settings/branding-profiles/{id:[0-9]+}/logo', [BrandingProfilesAction::class, 'uploadLogo']);
        $app->delete ('/api/settings/branding-profiles/{id:[0-9]+}/logo', [BrandingProfilesAction::class, 'deleteLogo']);
        $app->get    ('/api/settings/pdf-signing/diagnostics', PdfSigningDiagnosticsAction::class);
        $app->get    ('/api/settings/pdf-signing',          [SigningProfilesAction::class, 'pdfSettings']);
        $app->post   ('/api/settings/pdf-signing/test',     [SigningProfilesAction::class, 'testPdfSigning']);
        $app->put    ('/api/settings/pdf-signing/output-settings', [SigningProfilesAction::class, 'updatePdfOutputSettings']);
        $app->put    ('/api/settings/pdf-signing/output-settings/{output_type:[a-z_]+}', [SigningProfilesAction::class, 'updatePdfOutputSetting']);
        $app->get    ('/api/settings/pdf-signing/user-defaults', [SigningProfilesAction::class, 'userDefaults']);
        $app->put    ('/api/settings/pdf-signing/user-defaults/{output_type:[a-z_]+}', [SigningProfilesAction::class, 'updateUserDefault']);
        // Certifikáty centrálně: jedno úložiště pro podpisy e-mailů, PDF, EPO
        // i mzdová podání. EPO endpointy zůstávají a míří do téhož trezoru.
        $app->get    ('/api/settings/certificates',        [\MyInvoice\Action\Settings\CertificateVaultAction::class, 'list']);
        $app->post   ('/api/settings/certificates',        [\MyInvoice\Action\Settings\CertificateVaultAction::class, 'upload']);
        $app->get    ('/api/settings/certificates/{credentialId:[0-9]+}/usage', [\MyInvoice\Action\Settings\CertificateVaultAction::class, 'usage']);
        $app->post   ('/api/settings/certificates/{credentialId:[0-9]+}/share', [\MyInvoice\Action\Settings\CertificateVaultAction::class, 'shareWithOtherSuppliers']);
        $app->delete ('/api/settings/certificates/{credentialId:[0-9]+}', [\MyInvoice\Action\Settings\CertificateVaultAction::class, 'delete']);
        // Datová schránka jako průřezový kanál podání (DPH, KH, SH, DPPO,
        // přehledy ZP…). Systémový certifikát je vždy nastavení aktuální firmy.
        $app->get    ('/api/settings/databox',             [\MyInvoice\Action\Submission\DataBoxSettingsAction::class, 'list']);
        $app->post   ('/api/settings/databox',             [\MyInvoice\Action\Submission\DataBoxSettingsAction::class, 'save']);
        // Nabídka certifikátů ze sdíleného trezoru — jen metadata, bez tajemství.
        $app->get    ('/api/settings/databox/certificates', [\MyInvoice\Action\Submission\DataBoxSettingsAction::class, 'certificates']);
        $app->get    ('/api/settings/databox/mobile-key',  [\MyInvoice\Action\Submission\DataBoxSettingsAction::class, 'mobileKeyProfile']);
        $app->post   ('/api/settings/databox/mobile-key',  [\MyInvoice\Action\Submission\DataBoxSettingsAction::class, 'saveMobileKeyProfile']);
        $app->delete ('/api/settings/databox/mobile-key/{environment:production|test}', [\MyInvoice\Action\Submission\DataBoxSettingsAction::class, 'deleteMobileKeyProfile']);
        $app->get    ('/api/settings/databox/inbox-storage', [\MyInvoice\Action\Submission\SubmissionInboxStorageSettingsAction::class, 'list']);
        $app->put    ('/api/settings/databox/inbox-storage/{environment:production|test}', [\MyInvoice\Action\Submission\SubmissionInboxStorageSettingsAction::class, 'save']);
        $app->delete ('/api/settings/databox/{environment:production|test}', [\MyInvoice\Action\Submission\DataBoxSettingsAction::class, 'delete']);
        // Registrace odesílací brány je věc PROVOZOVATELE, ne zákazníka:
        // certifikát je jeden pro celou službu a zákazník k odeslání přes bránu
        // nepotřebuje nastavit nic.
        $app->get    ('/api/settings/isds-gateway',        [\MyInvoice\Action\Submission\IsdsGatewayAction::class, 'settings']);
        $app->post   ('/api/settings/isds-gateway',        [\MyInvoice\Action\Submission\IsdsGatewayAction::class, 'saveSettings']);
        $app->post   ('/api/settings/isds-gateway/active', [\MyInvoice\Action\Submission\IsdsGatewayAction::class, 'setActive']);
        $app->delete ('/api/settings/isds-gateway/{environment:production|test}', [\MyInvoice\Action\Submission\IsdsGatewayAction::class, 'deleteSettings']);
        $app->get    ('/api/admin/isds/access', [\MyInvoice\Action\Submission\IsdsAccessAction::class, 'adminList']);
        $app->post   ('/api/admin/isds/access', [\MyInvoice\Action\Submission\IsdsAccessAction::class, 'adminSave']);
        $app->put    ('/api/admin/isds/access/{id:[0-9]+}', [\MyInvoice\Action\Submission\IsdsAccessAction::class, 'adminSave']);
        $app->delete ('/api/admin/isds/access/{id:[0-9]+}', [\MyInvoice\Action\Submission\IsdsAccessAction::class, 'adminRemove']);
        $app->get    ('/api/submissions/isds/access', [\MyInvoice\Action\Submission\IsdsAccessAction::class, 'choices']);
        $app->post   ('/api/submissions/isds/access/personal', [\MyInvoice\Action\Submission\IsdsAccessAction::class, 'remember']);
        $app->delete ('/api/submissions/isds/access/personal/{id:[0-9]+}', [\MyInvoice\Action\Submission\IsdsAccessAction::class, 'forget']);
        $app->get    ('/api/submissions/recipients',       [\MyInvoice\Action\Submission\SubmissionRecipientAction::class, 'list']);
        $app->post   ('/api/submissions/recipients',       [\MyInvoice\Action\Submission\SubmissionRecipientAction::class, 'save']);
        $app->delete ('/api/submissions/recipients/{id:[0-9]+}', [\MyInvoice\Action\Submission\SubmissionRecipientAction::class, 'delete']);
        $app->get    ('/api/submissions/outbox',           [\MyInvoice\Action\Submission\SubmissionOutboxAction::class, 'list']);
        $app->post   ('/api/submissions/outbox',           [\MyInvoice\Action\Submission\SubmissionOutboxAction::class, 'enqueue']);
        $app->get    ('/api/submissions/outbox/{id:[0-9]+}/attempts', [\MyInvoice\Action\Submission\SubmissionOutboxAction::class, 'attempts']);
        // Soubor odesílaný tímhle podáním. Ruční cesta datovkou ho po člověku
        // chce jako přílohu, takže musí jít stáhnout přímo z podání.
        $app->get    ('/api/submissions/outbox/{id:[0-9]+}/artifact',  [\MyInvoice\Action\Submission\SubmissionOutboxAction::class, 'artifact']);
        $app->post   ('/api/submissions/outbox/{id:[0-9]+}/confirm',  [\MyInvoice\Action\Submission\SubmissionOutboxAction::class, 'confirm']);
        // Odeslání datovkou v relaci potvrzené Mobilním klíčem. Stav a odeslání
        // je JEDEN endpoint schválně: potvrzení se dá vyzvednout jen jednou.
        // Uložené přihlášení i odeslání certifikátem se výslovně potvrzuje.
        $app->post   ('/api/submissions/outbox/{id:[0-9]+}/password-send', [\MyInvoice\Action\Submission\SubmissionOutboxAction::class, 'passwordSend']);
        $app->post   ('/api/submissions/outbox/{id:[0-9]+}/certificate-send', [\MyInvoice\Action\Submission\SubmissionOutboxAction::class, 'certificateSend']);
        $app->post   ('/api/submissions/outbox/{id:[0-9]+}/sms/start',    [\MyInvoice\Action\Submission\SubmissionOutboxAction::class, 'smsStart']);
        $app->post   ('/api/submissions/outbox/{id:[0-9]+}/sms/complete', [\MyInvoice\Action\Submission\SubmissionOutboxAction::class, 'smsComplete']);
        $app->post   ('/api/submissions/outbox/{id:[0-9]+}/mobile-key/start',   [\MyInvoice\Action\Submission\SubmissionOutboxAction::class, 'mobileKeyStart']);
        $app->post   ('/api/submissions/outbox/{id:[0-9]+}/mobile-key/confirm', [\MyInvoice\Action\Submission\SubmissionOutboxAction::class, 'mobileKeyConfirm']);
        // Dávka: JEDNO potvrzení v mobilu pošle VÍC podání (typicky ČSSZ +
        // víc zdravotních pojišťoven za týž měsíc). Bez `{id}` schválně —
        // přihlášení k ISDS není vázané na jedno konkrétní podání.
        $app->post   ('/api/submissions/outbox/mobile-key/start-batch',   [\MyInvoice\Action\Submission\SubmissionOutboxAction::class, 'mobileKeyStartBatch']);
        $app->post   ('/api/submissions/outbox/mobile-key/confirm-batch', [\MyInvoice\Action\Submission\SubmissionOutboxAction::class, 'mobileKeyConfirmBatch']);
        // Dávka ostatními způsoby přihlášení: jedno zadání údajů (heslo, SMS
        // kód, potvrzení certifikátu) pro všechna vybraná podání.
        $app->post   ('/api/submissions/outbox/password-send-batch',    [\MyInvoice\Action\Submission\SubmissionOutboxAction::class, 'passwordSendBatch']);
        $app->post   ('/api/submissions/outbox/certificate-send-batch', [\MyInvoice\Action\Submission\SubmissionOutboxAction::class, 'certificateSendBatch']);
        $app->post   ('/api/submissions/outbox/sms/start-batch',        [\MyInvoice\Action\Submission\SubmissionOutboxAction::class, 'smsStartBatch']);
        $app->post   ('/api/submissions/outbox/sms/complete-batch',     [\MyInvoice\Action\Submission\SubmissionOutboxAction::class, 'smsCompleteBatch']);
        $app->post   ('/api/submissions/outbox/{id:[0-9]+}/resolve',  [\MyInvoice\Action\Submission\SubmissionOutboxAction::class, 'resolve']);
        $app->post   ('/api/submissions/outbox/{id:[0-9]+}/cancel',   [\MyInvoice\Action\Submission\SubmissionOutboxAction::class, 'cancel']);
        // Trvalé smazání ZRUŠENÉ zprávy, která nikdy neopustila aplikaci.
        // Maže se odchozí zpráva, ne podání — povinnost zůstává nesplněná.
        // Doklad o skutečně podaném podání se nemaže nikdy; hlídá to
        // SubmissionOutboxDeletionPolicy a jako poslední pojistka WHERE
        // v samotném DELETE.
        $app->delete ('/api/submissions/outbox/{id:[0-9]+}',          [\MyInvoice\Action\Submission\SubmissionOutboxAction::class, 'delete']);
        // Ruční cesta: uživatel odešle zprávu ze své datové schránky a přinese
        // zpátky doručenku. Bez těchhle dvou kroků by podání odeslané ručně
        // zůstalo navždy v „připraveno".
        $app->post   ('/api/submissions/outbox/{id:[0-9]+}/mark-sent', [\MyInvoice\Action\Submission\SubmissionReceiptAction::class, 'markSent']);
        $app->post   ('/api/submissions/outbox/{id:[0-9]+}/receipt',   [\MyInvoice\Action\Submission\SubmissionReceiptAction::class, 'upload']);
        // Dodejku k odeslané zprávě si aplikace umí vyžádat sama
        // (`GetSignedDeliveryInfo`). Není to doručení podle § 17 odst. 3
        // zák. 300/2008 Sb. — ptáme se na NAŠI odeslanou zprávu, ne na dodané.
        // Dávka MUSÍ být nad `{id}` cestami, jinak by `receipts` spadlo do
        // parametru a router by hledal podání s takovým číslem.
        $app->post   ('/api/submissions/outbox/receipts/download', [\MyInvoice\Action\Submission\SubmissionReceiptAction::class, 'downloadBatch']);
        $app->post   ('/api/submissions/outbox/receipts/download/password', [\MyInvoice\Action\Submission\SubmissionReceiptAction::class, 'downloadBatchWithPassword']);
        $app->post   ('/api/submissions/outbox/receipts/download/sms/start', [\MyInvoice\Action\Submission\SubmissionReceiptAction::class, 'downloadBatchSmsStart']);
        $app->post   ('/api/submissions/outbox/receipts/download/sms/complete', [\MyInvoice\Action\Submission\SubmissionReceiptAction::class, 'downloadBatchSmsComplete']);
        $app->post   ('/api/submissions/outbox/receipts/download/mobile-key/confirm', [\MyInvoice\Action\Submission\SubmissionReceiptAction::class, 'downloadBatchWithMobileKey']);
        $app->post   ('/api/submissions/outbox/receipts/download/mobile-key/session', [\MyInvoice\Action\Submission\SubmissionReceiptAction::class, 'downloadBatchInMobileKeySession']);
        $app->post   ('/api/submissions/outbox/{id:[0-9]+}/receipt/download', [\MyInvoice\Action\Submission\SubmissionReceiptAction::class, 'download']);
        $app->post   ('/api/submissions/outbox/{id:[0-9]+}/receipt/download/mobile-key/confirm', [\MyInvoice\Action\Submission\SubmissionReceiptAction::class, 'downloadWithMobileKey']);
        // Odesílací brána ISDS (SetConcept): aplikace vloží KONCEPT do perimetru
        // datové schránky a odeslání schválí uživatel přímo v ISDS. Přihlašovací
        // údaje ke schránce tudy neprocházejí — zadávají se v ISDS (§ 9 odst. 2
        // zák. 300/2008 Sb. je tak splněn konstrukcí, ne výkladem).
        // `callback` je návratové URL registrace; oprávnění drží přihlášená
        // relace, `appToken` z přesměrování jen dohledává rozpracované podání.
        $app->post   ('/api/submissions/outbox/{id:[0-9]+}/gateway',   [\MyInvoice\Action\Submission\IsdsGatewayAction::class, 'start']);
        $app->post   ('/api/submissions/gateway/callback',             [\MyInvoice\Action\Submission\IsdsGatewayAction::class, 'complete']);
        $app->get    ('/api/submissions/gateway/capability',           [\MyInvoice\Action\Submission\IsdsGatewayAction::class, 'capability']);
        // Tatáž brána pro mzdovou roli. Globální registraci certifikátu tím
        // nezískává — aliasy jen zahájí a dokončí její vlastní podání.
        $app->post   ('/api/payroll/submissions/isds-gateway/outbox/{id:[0-9]+}', [\MyInvoice\Action\Submission\IsdsGatewayAction::class, 'payrollStart']);
        $app->post   ('/api/payroll/submissions/isds-gateway/callback',            [\MyInvoice\Action\Submission\IsdsGatewayAction::class, 'payrollComplete']);
        $app->post   ('/api/submissions/receipts',                     [\MyInvoice\Action\Submission\SubmissionReceiptAction::class, 'upload']);
        $app->get    ('/api/submissions/receipts/unmatched',           [\MyInvoice\Action\Submission\SubmissionReceiptAction::class, 'unmatched']);
        $app->get    ('/api/submissions/receipts/{id:[0-9]+}/candidates', [\MyInvoice\Action\Submission\SubmissionReceiptAction::class, 'candidates']);
        $app->post   ('/api/submissions/receipts/{id:[0-9]+}/match',   [\MyInvoice\Action\Submission\SubmissionReceiptAction::class, 'match']);
        $app->get    ('/api/submissions/inbox',            [\MyInvoice\Action\Submission\SubmissionInboxAction::class, 'list']);
        $app->post   ('/api/submissions/inbox/poll',       [\MyInvoice\Action\Submission\SubmissionInboxAction::class, 'poll']);
        $app->post   ('/api/submissions/inbox/poll/password', [\MyInvoice\Action\Submission\SubmissionInboxAction::class, 'pollWithPassword']);
        $app->post   ('/api/submissions/inbox/mobile-key/start', [\MyInvoice\Action\Submission\SubmissionInboxAction::class, 'mobileKeyStart']);
        $app->post   ('/api/submissions/inbox/mobile-key/status', [\MyInvoice\Action\Submission\SubmissionInboxAction::class, 'mobileKeyStatus']);
        $app->post   ('/api/submissions/inbox/sms/start', [\MyInvoice\Action\Submission\SubmissionInboxAction::class, 'smsStart']);
        $app->post   ('/api/submissions/inbox/sms/complete', [\MyInvoice\Action\Submission\SubmissionInboxAction::class, 'smsComplete']);
        $app->post   ('/api/submissions/inbox/{id:[0-9]+}/classify', [\MyInvoice\Action\Submission\SubmissionInboxAction::class, 'reclassify']);
        // Opakované zpracování už stažené zprávy. Nesahá na síť — vyzvednutí
        // schránky je právní úkon a kvůli našemu nedodělku se opakovat nemá.
        $app->post   ('/api/submissions/inbox/{id:[0-9]+}/reprocess', [\MyInvoice\Action\Submission\SubmissionInboxAction::class, 'reprocess']);
        $app->post   ('/api/submissions/inbox/{id:[0-9]+}/hide', [\MyInvoice\Action\Submission\SubmissionInboxAction::class, 'hide']);
        $app->post   ('/api/submissions/inbox/{id:[0-9]+}/restore', [\MyInvoice\Action\Submission\SubmissionInboxAction::class, 'restore']);
        $app->delete ('/api/submissions/inbox/{id:[0-9]+}/local-content', [\MyInvoice\Action\Submission\SubmissionInboxAction::class, 'purgeLocalContent']);
        // Kategorie zpráv, pravidla zařazení, ruční přeřazení a stav přečtení.
        $app->post   ('/api/submissions/inbox/{id:[0-9]+}/category', [\MyInvoice\Action\Submission\SubmissionInboxCategoryAction::class, 'assign']);
        $app->post   ('/api/submissions/inbox/read-all', [\MyInvoice\Action\Submission\SubmissionInboxCategoryAction::class, 'markAllRead']);
        $app->post   ('/api/submissions/inbox/{id:[0-9]+}/read', [\MyInvoice\Action\Submission\SubmissionInboxCategoryAction::class, 'markRead']);
        $app->get    ('/api/submissions/inbox/categories', [\MyInvoice\Action\Submission\SubmissionInboxCategoryAction::class, 'overview']);
        $app->post   ('/api/submissions/inbox/categories', [\MyInvoice\Action\Submission\SubmissionInboxCategoryAction::class, 'createCategory']);
        $app->put    ('/api/submissions/inbox/categories/{id:[0-9]+}', [\MyInvoice\Action\Submission\SubmissionInboxCategoryAction::class, 'updateCategory']);
        $app->delete ('/api/submissions/inbox/categories/{id:[0-9]+}', [\MyInvoice\Action\Submission\SubmissionInboxCategoryAction::class, 'deleteCategory']);
        $app->post   ('/api/submissions/inbox/category-rules', [\MyInvoice\Action\Submission\SubmissionInboxCategoryAction::class, 'createRule']);
        $app->put    ('/api/submissions/inbox/category-rules/{id:[0-9]+}', [\MyInvoice\Action\Submission\SubmissionInboxCategoryAction::class, 'updateRule']);
        $app->delete ('/api/submissions/inbox/category-rules/{id:[0-9]+}', [\MyInvoice\Action\Submission\SubmissionInboxCategoryAction::class, 'deleteRule']);
        // Doručení a jeho následky. `delivery/refresh` nesahá na síť — jen znovu
        // posoudí už stažené zprávy, protože běžící lhůta fikce (§ 17 odst. 4
        // zák. 300/2008 Sb.) se mění pouhým během času.
        $app->post   ('/api/submissions/inbox/delivery/refresh', [\MyInvoice\Action\Submission\SubmissionDefectNoticeAction::class, 'refreshDelivery']);
        $app->get    ('/api/submissions/defect-notices',   [\MyInvoice\Action\Submission\SubmissionDefectNoticeAction::class, 'list']);
        $app->post   ('/api/submissions/defect-notices',   [\MyInvoice\Action\Submission\SubmissionDefectNoticeAction::class, 'create']);
        $app->patch  ('/api/submissions/defect-notices/{id:[0-9]+}', [\MyInvoice\Action\Submission\SubmissionDefectNoticeAction::class, 'amend']);
        $app->post   ('/api/submissions/defect-notices/{id:[0-9]+}/response', [\MyInvoice\Action\Submission\SubmissionDefectNoticeAction::class, 'respond']);
        $app->get    ('/api/settings/signing',              [SigningProfilesAction::class, 'settings']);
        $app->put    ('/api/settings/signing',              [SigningProfilesAction::class, 'updateSettings']);
        $app->get    ('/api/settings/signing/profiles',              [SigningProfilesAction::class, 'listProfiles']);
        $app->post   ('/api/settings/signing/profiles',              [SigningProfilesAction::class, 'createProfile']);
        $app->get    ('/api/settings/signing/profiles/{id:[0-9]+}/credentials/certificate', [SigningProfilesAction::class, 'credentialCertificate']);
        $app->post   ('/api/settings/signing/profiles/{id:[0-9]+}/credentials/certificate', [SigningProfilesAction::class, 'uploadCredentialCertificate']);
        $app->put    ('/api/settings/signing/profiles/{id:[0-9]+}/credentials/certificate', [SigningProfilesAction::class, 'updateCredentialCertificate']);
        $app->delete ('/api/settings/signing/profiles/{id:[0-9]+}/credentials/certificate', [SigningProfilesAction::class, 'deleteCredentialCertificate']);
        $app->get    ('/api/settings/signing/personal-certificates', [SigningProfilesAction::class, 'personalVaultCredentials']);
        $app->put    ('/api/settings/signing/profiles/{id:[0-9]+}/credentials/personal-vault', [SigningProfilesAction::class, 'linkPersonalVaultCredential']);
        $app->get    ('/api/settings/signing/profiles/{id:[0-9]+}', [SigningProfilesAction::class, 'getProfile']);
        $app->put    ('/api/settings/signing/profiles/{id:[0-9]+}', [SigningProfilesAction::class, 'updateProfile']);
        $app->delete ('/api/settings/signing/profiles/{id:[0-9]+}', [SigningProfilesAction::class, 'deleteProfile']);
        $app->get    ('/api/settings/currencies',                     [SettingsAction::class, 'listCurrencies']);
        $app->post   ('/api/settings/currencies',                     [SettingsAction::class, 'createCurrency']);
        $app->put    ('/api/settings/currencies/{id:[0-9]+}',         [SettingsAction::class, 'updateCurrency']);
        $app->delete ('/api/settings/currencies/{id:[0-9]+}',         [SettingsAction::class, 'deleteCurrency']);
        // Společný návrat z OAuth přihlášení k externím službám (OAuthClientFlow).
        $app->get    ('/api/oauth/callback', \MyInvoice\Action\OAuth\OAuthCallbackAction::class);
        $app->get    ('/api/settings/bank-connections', [BankConnectionAction::class, 'list']);
        $app->get    ('/api/settings/bank-connections/{currencyId:[0-9]+}/kb-plus/onboarding',[KbPlusOnboardingAction::class, 'status']);
        $app->get    ('/api/settings/bank-connections/{currencyId:[0-9]+}/csas/onboarding', [\MyInvoice\Action\Settings\CsasOnboardingAction::class, 'status']);
        $app->post   ('/api/settings/bank-connections/{currencyId:[0-9]+}/csas/onboarding', [\MyInvoice\Action\Settings\CsasOnboardingAction::class, 'start']);
        $app->get    ('/api/settings/bank-connections/csas/oauth/callback', [\MyInvoice\Action\Settings\CsasOnboardingAction::class, 'callback']);
        $app->post   ('/api/settings/bank-connections/{currencyId:[0-9]+}/kb-plus/onboarding', [KbPlusOnboardingAction::class, 'start']);
        $app->put    ('/api/settings/bank-connections/{currencyId:[0-9]+}/kb-plus/plan', [KbPlusOnboardingAction::class, 'plan']);
        $app->get    ('/api/settings/bank-connections/kb-plus/registration/callback', [KbPlusOnboardingAction::class, 'registrationCallback']);
        $app->get    ('/api/settings/bank-connections/kb-plus/oauth/callback', [KbPlusOnboardingAction::class, 'oauthCallback']);
        $app->put    ('/api/settings/bank-connections/{currencyId:[0-9]+}', [BankConnectionAction::class, 'put']);
        $app->delete ('/api/settings/bank-connections/{currencyId:[0-9]+}', [BankConnectionAction::class, 'delete']);
        $app->post   ('/api/settings/bank-connections/{currencyId:[0-9]+}/sync', [BankConnectionAction::class, 'sync']);
        $app->get    ('/api/settings/bank-email-notices',             [BankEmailNoticeAction::class, 'overview']);
        $app->put    ('/api/settings/bank-email-notices/imap',        [BankEmailNoticeAction::class, 'updateImap']);
        $app->post   ('/api/settings/bank-email-notices/imap/test',   [BankEmailNoticeAction::class, 'testImap']);
        $app->post   ('/api/settings/bank-email-notices/imap-accounts', [BankEmailNoticeAction::class, 'createImapAccount']);
        $app->post   ('/api/settings/bank-email-notices/imap-accounts/folders', [BankEmailNoticeAction::class, 'browseImapFolders']);
        $app->put    ('/api/settings/bank-email-notices/imap-accounts/{id:[0-9]+}', [BankEmailNoticeAction::class, 'updateImapAccount']);
        $app->delete ('/api/settings/bank-email-notices/imap-accounts/{id:[0-9]+}', [BankEmailNoticeAction::class, 'deleteImapAccount']);
        $app->post   ('/api/settings/bank-email-notices/imap-accounts/{id:[0-9]+}/test', [BankEmailNoticeAction::class, 'testImapAccount']);
        $app->post   ('/api/settings/bank-email-notices/imap-accounts/{id:[0-9]+}/folders', [BankEmailNoticeAction::class, 'browseImapFolders']);
        $app->post   ('/api/settings/bank-email-notices/providers',   [BankEmailNoticeAction::class, 'createProvider']);
        $app->put    ('/api/settings/bank-email-notices/providers/{id:[0-9]+}', [BankEmailNoticeAction::class, 'updateProvider']);
        $app->delete ('/api/settings/bank-email-notices/providers/{id:[0-9]+}', [BankEmailNoticeAction::class, 'deleteProvider']);
        $app->put    ('/api/settings/bank-email-notices/mappings',    [BankEmailNoticeAction::class, 'updateMappings']);
        $app->post   ('/api/settings/bank-email-notices/parser/test', [BankEmailNoticeAction::class, 'testParser']);
        $app->post   ('/api/settings/bank-email-notices/scan',        [BankEmailNoticeAction::class, 'scan']);
        $app->get    ('/api/settings/bank-email-notices/messages',    [BankEmailNoticeAction::class, 'messages']);
        $app->get    ('/api/settings/bank-email-notices/messages/{id:[0-9]+}/preview', [BankEmailNoticeAction::class, 'messagePreview']);
        $app->delete ('/api/settings/bank-email-notices/messages/{id:[0-9]+}', [BankEmailNoticeAction::class, 'deleteMessage']);
        $app->post   ('/api/settings/bank-email-notices/oversized/{id:[0-9]+}/dismiss', \MyInvoice\Action\Bank\DismissOversizedEmailMessageAction::class);

        $app->get    ('/api/settings/vat-rates',                      [SettingsAction::class, 'listVatRates']);
        $app->post   ('/api/settings/vat-rates',                      [SettingsAction::class, 'createVatRate']);
        $app->put    ('/api/settings/vat-rates/{id:[0-9]+}',          [SettingsAction::class, 'updateVatRate']);
        $app->delete ('/api/settings/vat-rates/{id:[0-9]+}',          [SettingsAction::class, 'deleteVatRate']);

        $app->get    ('/api/settings/countries',                      [SettingsAction::class, 'listCountries']);
        $app->post   ('/api/settings/countries',                      [SettingsAction::class, 'createCountry']);
        $app->put    ('/api/settings/countries/{id:[0-9]+}',          [SettingsAction::class, 'updateCountry']);
        $app->delete ('/api/settings/countries/{id:[0-9]+}',          [SettingsAction::class, 'deleteCountry']);

        // Email branding (M16) — per-supplier logo + accent color v hlavičce odchozích emailů
        $app->post   ('/api/settings/email-branding/logo',            [EmailBrandingAction::class, 'uploadLogo']);
        $app->delete ('/api/settings/email-branding/logo',            [EmailBrandingAction::class, 'deleteLogo']);
        $app->get    ('/api/settings/email-branding/preview',         [EmailBrandingAction::class, 'preview']);
        // Veřejné API aliasy pro logo (bearer allowlist) — stejná logika, jiná cesta.
        // Preview zůstává interní (čte soubory z disku → jen session admin).
        $app->post   ('/api/settings/supplier/logo',                  [EmailBrandingAction::class, 'uploadLogo']);
        $app->delete ('/api/settings/supplier/logo',                  [EmailBrandingAction::class, 'deleteLogo']);

        $app->get    ('/api/settings/units',                          [SettingsAction::class, 'listUnits']);
        $app->post   ('/api/settings/units',                          [SettingsAction::class, 'createUnit']);
        $app->put    ('/api/settings/units/{id:[0-9]+}',              [SettingsAction::class, 'updateUnit']);
        $app->delete ('/api/settings/units/{id:[0-9]+}',              [SettingsAction::class, 'deleteUnit']);

        // Tax optimizer — daňový optimalizátor (srovnání režimů + predikce limitů)
        $app->get ('/api/tax/analysis',  [\MyInvoice\Action\Tax\TaxAction::class, 'analysis']);
        $app->post('/api/tax/eet-off/projection', [\MyInvoice\Action\Tax\TaxAction::class, 'projectEetOff']);
        $app->put ('/api/tax/profile',   [\MyInvoice\Action\Tax\TaxAction::class, 'updateProfile']);
        $app->post('/api/tax/profile/family-reveal', [\MyInvoice\Action\Tax\TaxAction::class, 'revealFamily']);

        // Písemnosti k příjmům daňových nerezidentů — oznámení o příjmech
        // plynoucích do zahraničí (DPSHL1, § 38da) a hlášení o srážce zajištění
        // daně (DPSZD1, § 38e). Nejsou pod `/api/payroll` schválně: z mezd
        // nevznikají (viz ForeignIncomeNoticeAction).
        $app->get  ('/api/tax/foreign-income/catalog',
            [\MyInvoice\Action\Tax\ForeignIncomeNoticeAction::class, 'catalog']);
        $app->post ('/api/tax/foreign-income/{form:[a-z0-9]+}/xml',
            [\MyInvoice\Action\Tax\ForeignIncomeNoticeAction::class, 'download']);

        // Bank statements (M5b)
        $app->post ('/api/bank-statements/upload',           [BankStatementAction::class, 'upload']);
        $app->post ('/api/bank-statements/upload-pdf',       [BankStatementAction::class, 'importPdf']);
        $app->post ('/api/bank-statements/scan',             [BankStatementAction::class, 'scan']);
        $app->get  ('/api/bank-statements',                  [BankStatementAction::class, 'list']);
        $app->get  ('/api/bank-statements/account-balances', [BankStatementAction::class, 'accountBalances']);
        $app->get  ('/api/bank-statements/{id:[0-9]+}',      [BankStatementAction::class, 'detail']);
        $app->get  ('/api/bank-statements/{id:[0-9]+}/download', [BankStatementAction::class, 'download']);
        $app->get  ('/api/bank-statements/{id:[0-9]+}/export-gpc', \MyInvoice\Action\Bank\GpcExportAction::class);
        $app->get  ('/api/bank-statements/export-unmatched', [\MyInvoice\Action\Bank\UnmatchedBankExportAction::class, 'downloadAll']);
        $app->get  ('/api/bank-statements/{id:[0-9]+}/export-unmatched', [\MyInvoice\Action\Bank\UnmatchedBankExportAction::class, 'download']);
        $app->get  ('/api/bank-statements/{id:[0-9]+}/unmatched-recipients', [\MyInvoice\Action\Bank\UnmatchedBankExportAction::class, 'recipients']);
        $app->post ('/api/bank-statements/{id:[0-9]+}/send-unmatched', [\MyInvoice\Action\Bank\UnmatchedBankExportAction::class, 'send']);
        $app->post ('/api/bank-statements/{id:[0-9]+}/pdf',  [BankStatementAction::class, 'uploadPdf']);
        $app->get  ('/api/bank-statements/{id:[0-9]+}/pdf',  [BankStatementAction::class, 'downloadPdf']);
        $app->delete('/api/bank-statements/{id:[0-9]+}/pdf', [BankStatementAction::class, 'deletePdf']);
        $app->delete('/api/bank-statements/{id:[0-9]+}',     [BankStatementAction::class, 'delete']);
        $app->post ('/api/bank-statements/{id:[0-9]+}/rematch', [BankStatementAction::class, 'rematch']);
        $app->get  ('/api/bank-statements/{id:[0-9]+}/advances-from-payments', [\MyInvoice\Action\Bank\AdvancesFromPaymentsAction::class, 'preview']);
        $app->post ('/api/bank-statements/{id:[0-9]+}/advances-from-payments', [\MyInvoice\Action\Bank\AdvancesFromPaymentsAction::class, 'execute']);
        $app->get  ('/api/bank-statements/{id:[0-9]+}/match-suggestions', [BankStatementAction::class, 'matchSuggestions']);
        $app->get  ('/api/bank-match-suggestions', [BankStatementAction::class, 'matchSuggestionsBatch']);
        $app->post ('/api/bank-match-suggestions/{id:[0-9]+}/accept', [BankStatementAction::class, 'acceptMatchSuggestion']);
        $app->post ('/api/bank-match-suggestions/{id:[0-9]+}/reject', [BankStatementAction::class, 'rejectMatchSuggestion']);
        $app->get  ('/api/bank-transactions',                \MyInvoice\Action\Bank\BankTransactionListAction::class);
        $app->get  ('/api/bank-transactions/{id:[0-9]+}',    [\MyInvoice\Action\Bank\BankTransactionListAction::class, 'detail']);
        $app->get  ('/api/bank-transactions/{id:[0-9]+}/match-candidates', [BankStatementAction::class, 'matchCandidates']);
        $app->get  ('/api/bank-transactions/payment-candidates', [\MyInvoice\Action\Bank\BankPaymentCandidatesAction::class, 'list']);
        $app->post ('/api/bank-transactions/match-document-batch', [\MyInvoice\Action\Bank\BankPaymentCandidatesAction::class, 'batch']);
        $app->post ('/api/bank-transactions/{id:[0-9]+}/match-document', [\MyInvoice\Action\Bank\BankPaymentCandidatesAction::class, 'match']);
        $app->get  ('/api/bank-transactions/{id:[0-9]+}/split-suggestions', [BankStatementAction::class, 'splitSuggestions']);
        $app->post ('/api/bank-transactions/{id:[0-9]+}/match',   [BankStatementAction::class, 'manualMatch']);
        $app->post ('/api/bank-transactions/{id:[0-9]+}/unmatch', [BankStatementAction::class, 'unmatch']);
        $app->post ('/api/bank-transactions/{id:[0-9]+}/ignore',  [BankStatementAction::class, 'ignore']);
        $app->post ('/api/bank-transactions/{id:[0-9]+}/unignore', [BankStatementAction::class, 'unignore']);
        $app->delete('/api/bank-transactions/{id:[0-9]+}', [BankStatementAction::class, 'deleteTransaction']);
        $app->put  ('/api/bank-transactions/{id:[0-9]+}/original-amount', \MyInvoice\Action\Bank\BankTransactionOriginalAmountAction::class);
        $app->post ('/api/bank-transactions/{id:[0-9]+}/create-purchase-invoice', [BankStatementAction::class, 'createPurchaseInvoice']);
        $app->post ('/api/bank-transactions/{id:[0-9]+}/document-request', [BankStatementAction::class, 'createDocumentRequest']);
        // Automatizace (mini-epic) — ruční zaúčtování / storno transakce.
        $app->get  ('/api/bank-transactions/{id:[0-9]+}/posting-preview', [\MyInvoice\Action\Accounting\Bank\BankTransactionPostingAction::class, 'preview']);
        $app->post ('/api/bank-transactions/{id:[0-9]+}/post',   [\MyInvoice\Action\Accounting\Bank\BankTransactionPostingAction::class, 'post']);
        $app->post ('/api/bank-transactions/{id:[0-9]+}/unpost', [\MyInvoice\Action\Accounting\Bank\BankTransactionPostingAction::class, 'unpost']);
        $app->post ('/api/bank-transactions/{id:[0-9]+}/ai-suggest', \MyInvoice\Action\Ai\BankAiSuggestionAction::class);
        $app->get  ('/api/bank-ai-suggestion-availability', [\MyInvoice\Action\Ai\BankAiSuggestionAction::class, 'availability']);
        // Protějšek pro doklady — účetní se u konkrétní faktury může zeptat a doplnit
        // souvislost, kterou z faktury není vidět (a která rozhoduje o nákladovém účtu).
        $app->post ('/api/purchase-invoices/{id:[0-9]+}/ai-suggest', \MyInvoice\Action\Ai\PurchaseAiSuggestionAction::class);
        $app->get  ('/api/purchase-ai-suggestion-availability', [\MyInvoice\Action\Ai\PurchaseAiSuggestionAction::class, 'availability']);

        // Dokumenty (sekce Dokumenty — plán source/11)
        // Specifické cesty PŘED {id:[0-9]+}, aby je fast-route nepohltil.
        $app->get   ('/api/document-folders',                     [FoldersAction::class, 'list']);
        $app->post  ('/api/document-folders',                     [FoldersAction::class, 'create']);
        $app->patch ('/api/document-folders/{id:[0-9]+}',         [FoldersAction::class, 'rename']);
        $app->post  ('/api/document-folders/{id:[0-9]+}/move',    [FoldersAction::class, 'move']);
        $app->post  ('/api/document-folders/{id:[0-9]+}/restore', [FoldersAction::class, 'restore']);
        $app->delete('/api/document-folders/{id:[0-9]+}',         [FoldersAction::class, 'delete']);

        $app->get   ('/api/documents/search',         [DocumentsAction::class, 'search']);
        $app->get   ('/api/documents/link-search',    LinkSearchAction::class);
        // Background joby (rozbalení ZIP importu / ZIP export)
        $app->post  ('/api/documents/zip-import',     [DocumentJobsAction::class, 'zipImport']);
        $app->post  ('/api/documents/export',         [DocumentJobsAction::class, 'export']);
        // Chunkovaný upload (obchází PHP post_max_size) — velký ZIP / složka / velký soubor
        $app->post  ('/api/documents/upload/start',       [DocumentJobsAction::class, 'uploadStart']);
        $app->post  ('/api/documents/upload/chunk-bytes', [DocumentJobsAction::class, 'uploadChunkBytes']);
        $app->post  ('/api/documents/upload/chunk-files', [DocumentJobsAction::class, 'uploadChunkFiles']);
        $app->post  ('/api/documents/upload/finish',      [DocumentJobsAction::class, 'uploadFinish']);
        $app->get   ('/api/documents/jobs',           [DocumentJobsAction::class, 'list']);
        $app->get   ('/api/documents/jobs/{id:[0-9]+}',          [DocumentJobsAction::class, 'status']);
        $app->get   ('/api/documents/jobs/{id:[0-9]+}/download', [DocumentJobsAction::class, 'download']);
        $app->post  ('/api/documents/jobs/{id:[0-9]+}/cancel',   [DocumentJobsAction::class, 'cancel']);
        $app->delete('/api/documents/jobs/{id:[0-9]+}',          [DocumentJobsAction::class, 'delete']);
        // Připojení skenů k existujícím dokladům (dávky na pozadí)
        $app->get   ('/api/scan-attach/targets',                          [\MyInvoice\Action\Document\ScanAttachAction::class, 'targets']);
        $app->get   ('/api/scan-attach/batches',                          [\MyInvoice\Action\Document\ScanAttachAction::class, 'list']);
        $app->post  ('/api/scan-attach/batches',                          [\MyInvoice\Action\Document\ScanAttachAction::class, 'start']);
        $app->post  ('/api/scan-attach/batches/{id:[0-9]+}/chunk-bytes',  [\MyInvoice\Action\Document\ScanAttachAction::class, 'chunkBytes']);
        $app->post  ('/api/scan-attach/batches/{id:[0-9]+}/chunk-files',  [\MyInvoice\Action\Document\ScanAttachAction::class, 'chunkFiles']);
        $app->post  ('/api/scan-attach/batches/{id:[0-9]+}/finish',       [\MyInvoice\Action\Document\ScanAttachAction::class, 'finish']);
        $app->post  ('/api/scan-attach/batches/{id:[0-9]+}/resume',       [\MyInvoice\Action\Document\ScanAttachAction::class, 'resume']);
        $app->post  ('/api/scan-attach/batches/{id:[0-9]+}/cancel',       [\MyInvoice\Action\Document\ScanAttachAction::class, 'cancel']);
        $app->get   ('/api/scan-attach/batches/{id:[0-9]+}',              [\MyInvoice\Action\Document\ScanAttachAction::class, 'show']);
        $app->delete('/api/scan-attach/batches/{id:[0-9]+}',              [\MyInvoice\Action\Document\ScanAttachAction::class, 'delete']);
        $app->post  ('/api/scan-attach/matches/{id:[0-9]+}/confirm',      [\MyInvoice\Action\Document\ScanAttachAction::class, 'confirm']);
        $app->post  ('/api/scan-attach/matches/{id:[0-9]+}/reject',       [\MyInvoice\Action\Document\ScanAttachAction::class, 'reject']);
        // Kontrola zaúčtovaných dokladů proti vytěžení příloh — přehled a hromadný přepočet
        $app->get   ('/api/attachment-checks',          [\MyInvoice\Action\Document\AttachmentCheckAction::class, 'list']);
        $app->post  ('/api/attachment-checks/recheck',  [\MyInvoice\Action\Document\AttachmentCheckAction::class, 'recheck']);
        $app->get   ('/api/documents/tags',           [DocumentsAction::class, 'listTags']);
        $app->get   ('/api/documents/trash',          [DocumentsAction::class, 'trash']);
        $app->post  ('/api/documents/trash/empty',    [DocumentsAction::class, 'emptyTrash']);
        $app->post  ('/api/documents/bulk',           [DocumentsAction::class, 'bulk']);
        $app->get   ('/api/documents/bulk-download',  [DocumentFileAction::class, 'bulkDownload']);
        $app->get   ('/api/documents/by-entity/{type:[a-z_]+}/{id:[0-9]+}', [DocumentsAction::class, 'byEntity']);
        $app->get   ('/api/documents',                [DocumentsAction::class, 'list']);
        $app->post  ('/api/documents',                UploadDocumentAction::class);
        $app->get   ('/api/documents/{id:[0-9]+}/text',       [DocumentsAction::class, 'text']);
        $app->get   ('/api/documents/{id:[0-9]+}',            [DocumentsAction::class, 'get']);
        $app->patch ('/api/documents/{id:[0-9]+}',            [DocumentsAction::class, 'update']);
        $app->post  ('/api/documents/{id:[0-9]+}/ai/summary',  [\MyInvoice\Action\Document\DocumentAiAction::class, 'summary']);
        $app->post  ('/api/documents/{id:[0-9]+}/ai/analysis', [\MyInvoice\Action\Document\DocumentAiAction::class, 'analysis']);
        $app->post  ('/api/documents/{id:[0-9]+}/move',       [DocumentsAction::class, 'move']);
        $app->post  ('/api/documents/{id:[0-9]+}/restore',    [DocumentsAction::class, 'restore']);
        $app->post  ('/api/documents/{id:[0-9]+}/links',      [DocumentsAction::class, 'addLink']);
        $app->delete('/api/documents/{id:[0-9]+}/links',      [DocumentsAction::class, 'removeLink']);
        $app->delete('/api/documents/{id:[0-9]+}',            [DocumentsAction::class, 'delete']);
        $app->get   ('/api/documents/{id:[0-9]+}/download',   [DocumentFileAction::class, 'download']);
        $app->get   ('/api/documents/{id:[0-9]+}/preview',    [DocumentFileAction::class, 'preview']);
        $app->get   ('/api/documents/{id:[0-9]+}/thumb',      [DocumentFileAction::class, 'thumb']);
        // N-souborů-na-doklad (Epic F7 §6) — primary + attachments. Per-file download
        // PŘED generickou /files patch/delete kvůli čitelnosti (FastRoute matchuje plnou cestu).
        $app->get   ('/api/documents/{id:[0-9]+}/files',                    [DocumentFilesAction::class, 'list']);
        $app->post  ('/api/documents/{id:[0-9]+}/files',                    [DocumentFilesAction::class, 'add']);
        $app->get   ('/api/documents/{id:[0-9]+}/files/{fileId:[0-9]+}/download', [DocumentFilesAction::class, 'download']);
        $app->patch ('/api/documents/{id:[0-9]+}/files/{fileId:[0-9]+}',    [DocumentFilesAction::class, 'patch']);
        $app->delete('/api/documents/{id:[0-9]+}/files/{fileId:[0-9]+}',    [DocumentFilesAction::class, 'delete']);

        // Kniha jízd (logbook) — auta, jízdy, tankování, kategorie cest
        $app->get   ('/api/logbook/cars',                 [\MyInvoice\Action\Logbook\CarsAction::class, 'list']);
        $app->post  ('/api/logbook/cars',                 [\MyInvoice\Action\Logbook\CarsAction::class, 'create']);
        $app->get   ('/api/logbook/cars/{id:[0-9]+}',     [\MyInvoice\Action\Logbook\CarsAction::class, 'get']);
        $app->put   ('/api/logbook/cars/{id:[0-9]+}',     [\MyInvoice\Action\Logbook\CarsAction::class, 'update']);
        $app->delete('/api/logbook/cars/{id:[0-9]+}',     [\MyInvoice\Action\Logbook\CarsAction::class, 'delete']);
        $app->get   ('/api/logbook/odometer-sources',                                  [\MyInvoice\Action\Logbook\OdometerSourceAction::class, 'catalog']);
        $app->get   ('/api/logbook/cars/{id:[0-9]+}/odometer-source',                  [\MyInvoice\Action\Logbook\OdometerSourceAction::class, 'status']);
        $app->post  ('/api/logbook/cars/{id:[0-9]+}/odometer-source/connect',          [\MyInvoice\Action\Logbook\OdometerSourceAction::class, 'connect']);
        $app->post  ('/api/logbook/cars/{id:[0-9]+}/odometer-source/connect/continue', [\MyInvoice\Action\Logbook\OdometerSourceAction::class, 'continue']);
        $app->post  ('/api/logbook/cars/{id:[0-9]+}/odometer-source/attach',           [\MyInvoice\Action\Logbook\OdometerSourceAction::class, 'attach']);
        $app->post  ('/api/logbook/cars/{id:[0-9]+}/odometer-source/vehicle',          [\MyInvoice\Action\Logbook\OdometerSourceAction::class, 'selectVehicle']);
        $app->post  ('/api/logbook/cars/{id:[0-9]+}/odometer-source/sync',             [\MyInvoice\Action\Logbook\OdometerSourceAction::class, 'sync']);
        $app->delete('/api/logbook/cars/{id:[0-9]+}/odometer-source',                  [\MyInvoice\Action\Logbook\OdometerSourceAction::class, 'disconnect']);

        // Platební karty firmy + platby kartou bez dokladu. Specifické cesty PŘED /{id}.
        $app->get   ('/api/payment-cards',                                          [\MyInvoice\Action\Bank\PaymentCardAction::class, 'list']);
        $app->post  ('/api/payment-cards',                                          [\MyInvoice\Action\Bank\PaymentCardAction::class, 'create']);
        $app->get   ('/api/payment-cards/holders',                                  [\MyInvoice\Action\Bank\PaymentCardAction::class, 'holders']);
        $app->get   ('/api/payment-cards/unmatched-payments',                       [\MyInvoice\Action\Bank\CardPaymentOverviewAction::class, 'list']);
        $app->post  ('/api/payment-cards/unmatched-payments/{id:[0-9]+}/receipt',   [\MyInvoice\Action\Bank\CardPaymentOverviewAction::class, 'uploadReceipt']);
        $app->post  ('/api/payment-cards/unmatched-payments/{id:[0-9]+}/rematch',   [\MyInvoice\Action\Bank\CardPaymentOverviewAction::class, 'rematch']);
        $app->post  ('/api/payment-cards/unmatched-payments/{id:[0-9]+}/write-off', [\MyInvoice\Action\Bank\CardClearingAction::class, 'writeOff']);
        $app->delete('/api/payment-cards/unmatched-payments/{id:[0-9]+}/write-off', [\MyInvoice\Action\Bank\CardClearingAction::class, 'cancelWriteOff']);
        $app->get   ('/api/payment-cards/settings',                                 [\MyInvoice\Action\Bank\CardClearingAction::class, 'settings']);
        $app->put   ('/api/payment-cards/settings',                                 [\MyInvoice\Action\Bank\CardClearingAction::class, 'saveSettings']);
        $app->put   ('/api/payment-cards/{id:[0-9]+}/analytic',                     [\MyInvoice\Action\Bank\CardClearingAction::class, 'setAnalytic']);
        $app->post  ('/api/payment-cards/{id:[0-9]+}/verify',                       [\MyInvoice\Action\Bank\CardClearingAction::class, 'verify']);
        $app->get   ('/api/payment-cards/{id:[0-9]+}',                              [\MyInvoice\Action\Bank\PaymentCardAction::class, 'get']);
        $app->put   ('/api/payment-cards/{id:[0-9]+}',                              [\MyInvoice\Action\Bank\PaymentCardAction::class, 'update']);
        $app->post  ('/api/payment-cards/{id:[0-9]+}/archive',                      [\MyInvoice\Action\Bank\PaymentCardAction::class, 'archive']);
        $app->post  ('/api/payment-cards/{id:[0-9]+}/restore',                      [\MyInvoice\Action\Bank\PaymentCardAction::class, 'restore']);

        // Kreditní karty: úvěrové účty ke kartě (231.x). Specifické cesty PŘED /{id}.
        $app->get   ('/api/credit-cards',                          [\MyInvoice\Action\Bank\CreditCardAction::class, 'list']);
        $app->post  ('/api/credit-cards/import',                   [\MyInvoice\Action\Bank\CreditCardAction::class, 'import']);
        $app->post  ('/api/credit-cards/convert',                  [\MyInvoice\Action\Bank\CreditCardAction::class, 'convert']);
        $app->get   ('/api/credit-cards/settings',                 [\MyInvoice\Action\Bank\CreditCardAction::class, 'getSettings']);
        $app->put   ('/api/credit-cards/settings',                 [\MyInvoice\Action\Bank\CreditCardAction::class, 'saveSettings']);
        $app->get   ('/api/credit-cards/{id:[0-9]+}',              [\MyInvoice\Action\Bank\CreditCardAction::class, 'get']);
        $app->put   ('/api/credit-cards/{id:[0-9]+}',              [\MyInvoice\Action\Bank\CreditCardAction::class, 'update']);
        $app->put   ('/api/credit-cards/{id:[0-9]+}/analytic',     [\MyInvoice\Action\Bank\CreditCardAction::class, 'setAnalytic']);
        $app->put   ('/api/credit-cards/{id:[0-9]+}/purchase-mode', [\MyInvoice\Action\Bank\CreditCardAction::class, 'setPurchaseMode']);
        $app->put   ('/api/credit-cards/{id:[0-9]+}/clearing-analytic', [\MyInvoice\Action\Bank\CreditCardAction::class, 'setClearingAnalytic']);
        $app->post  ('/api/credit-cards/{id:[0-9]+}/post-pending', [\MyInvoice\Action\Bank\CreditCardAction::class, 'postPending']);
        $app->post  ('/api/credit-cards/{id:[0-9]+}/opening',      [\MyInvoice\Action\Bank\CreditCardAction::class, 'postOpening']);
        $app->post  ('/api/credit-cards/{id:[0-9]+}/archive',      [\MyInvoice\Action\Bank\CreditCardAction::class, 'archive']);
        $app->post  ('/api/credit-cards/{id:[0-9]+}/restore',      [\MyInvoice\Action\Bank\CreditCardAction::class, 'restore']);

        $app->get   ('/api/logbook/trip-categories',              [\MyInvoice\Action\Logbook\TripCategoriesAction::class, 'list']);
        $app->post  ('/api/logbook/trip-categories',              [\MyInvoice\Action\Logbook\TripCategoriesAction::class, 'create']);
        $app->put   ('/api/logbook/trip-categories/{id:[0-9]+}',  [\MyInvoice\Action\Logbook\TripCategoriesAction::class, 'update']);
        $app->delete('/api/logbook/trip-categories/{id:[0-9]+}',  [\MyInvoice\Action\Logbook\TripCategoriesAction::class, 'delete']);

        $app->get   ('/api/logbook/trip-templates',               [\MyInvoice\Action\Logbook\TripTemplatesAction::class, 'list']);
        $app->post  ('/api/logbook/trip-templates',               [\MyInvoice\Action\Logbook\TripTemplatesAction::class, 'create']);
        $app->put   ('/api/logbook/trip-templates/{id:[0-9]+}',   [\MyInvoice\Action\Logbook\TripTemplatesAction::class, 'update']);
        $app->delete('/api/logbook/trip-templates/{id:[0-9]+}',   [\MyInvoice\Action\Logbook\TripTemplatesAction::class, 'delete']);

        $app->get   ('/api/logbook/odometer-readings',              [\MyInvoice\Action\Logbook\OdometerReadingsAction::class, 'list']);
        $app->post  ('/api/logbook/odometer-readings',              [\MyInvoice\Action\Logbook\OdometerReadingsAction::class, 'create']);
        $app->delete('/api/logbook/odometer-readings/{id:[0-9]+}',  [\MyInvoice\Action\Logbook\OdometerReadingsAction::class, 'delete']);
        $app->get   ('/api/logbook/odometer-gaps',                  [\MyInvoice\Action\Logbook\OdometerGapsAction::class, 'list']);
        $app->post  ('/api/logbook/odometer-gaps/fill',             [\MyInvoice\Action\Logbook\OdometerGapsAction::class, 'fill']);

        $app->post  ('/api/logbook/trips/import',         \MyInvoice\Action\Logbook\ImportTripsAction::class);
        $app->post  ('/api/logbook/trips/bulk-delete',    [\MyInvoice\Action\Logbook\TripsAction::class, 'bulkDelete']);
        $app->post  ('/api/logbook/trips/recalculate-odometer', [\MyInvoice\Action\Logbook\TripsAction::class, 'recalculateOdometer']);
        $app->get   ('/api/logbook/trips/export',         \MyInvoice\Action\Logbook\ExportTripsAction::class);
        $app->get   ('/api/logbook/trips/purposes',       [\MyInvoice\Action\Logbook\TripsAction::class, 'purposes']);
        $app->get   ('/api/logbook/trips/places',         [\MyInvoice\Action\Logbook\TripsAction::class, 'places']);
        $app->get   ('/api/logbook/trips',                [\MyInvoice\Action\Logbook\TripsAction::class, 'list']);
        $app->post  ('/api/logbook/trips',                [\MyInvoice\Action\Logbook\TripsAction::class, 'create']);
        $app->get   ('/api/logbook/trips/{id:[0-9]+}',    [\MyInvoice\Action\Logbook\TripsAction::class, 'get']);
        $app->put   ('/api/logbook/trips/{id:[0-9]+}',    [\MyInvoice\Action\Logbook\TripsAction::class, 'update']);
        $app->delete('/api/logbook/trips/{id:[0-9]+}',    [\MyInvoice\Action\Logbook\TripsAction::class, 'delete']);

        $app->get   ('/api/logbook/fuelings/export',      \MyInvoice\Action\Logbook\ExportFuelingsAction::class);
        $app->post  ('/api/logbook/fuelings/import',      \MyInvoice\Action\Logbook\ImportFuelingsAction::class);
        $app->get   ('/api/logbook/fuelings/warnings',    [\MyInvoice\Action\Logbook\FuelingsAction::class, 'warnings']);
        $app->post  ('/api/logbook/fuelings/estimate-odometers', [\MyInvoice\Action\Logbook\FuelingsAction::class, 'estimateOdometers']);
        $app->get   ('/api/logbook/fuelings/link-candidates', [\MyInvoice\Action\Logbook\FuelingsAction::class, 'linkCandidates']);
        $app->get   ('/api/logbook/drivers',              \MyInvoice\Action\Logbook\LogbookDriversAction::class);
        $app->get   ('/api/logbook/fuel-cash-documents',                    [\MyInvoice\Action\Logbook\FuelCashDocumentsAction::class, 'list']);
        $app->post  ('/api/logbook/fuel-cash-documents/backfill',           [\MyInvoice\Action\Logbook\FuelCashDocumentsAction::class, 'backfill']);
        $app->post  ('/api/logbook/fuel-cash-documents/{id:[0-9]+}/assign', [\MyInvoice\Action\Logbook\FuelCashDocumentsAction::class, 'assign']);
        $app->get   ('/api/logbook/fuelings',             [\MyInvoice\Action\Logbook\FuelingsAction::class, 'list']);
        $app->post  ('/api/logbook/fuelings',             [\MyInvoice\Action\Logbook\FuelingsAction::class, 'create']);
        $app->get   ('/api/logbook/fuelings/{id:[0-9]+}', [\MyInvoice\Action\Logbook\FuelingsAction::class, 'get']);
        $app->put   ('/api/logbook/fuelings/{id:[0-9]+}', [\MyInvoice\Action\Logbook\FuelingsAction::class, 'update']);
        $app->delete('/api/logbook/fuelings/{id:[0-9]+}', [\MyInvoice\Action\Logbook\FuelingsAction::class, 'delete']);

        $app->get   ('/api/logbook/summary/export',       [\MyInvoice\Action\Logbook\SummaryAction::class, 'export']);
        $app->get   ('/api/logbook/summary',              [\MyInvoice\Action\Logbook\SummaryAction::class, 'view']);

        $app->post  ('/api/logbook/fuel-invoices/backfill',           [\MyInvoice\Action\Logbook\FuelInvoicesAction::class, 'backfill']);
        $app->get   ('/api/logbook/fuel-invoices',                    [\MyInvoice\Action\Logbook\FuelInvoicesAction::class, 'list']);
        $app->get   ('/api/logbook/fuel-invoices/{id:[0-9]+}/items',  [\MyInvoice\Action\Logbook\FuelInvoicesAction::class, 'items']);
        $app->post  ('/api/logbook/fuel-invoices/{id:[0-9]+}/assign', [\MyInvoice\Action\Logbook\FuelInvoicesAction::class, 'assign']);

        // F5: per-user UI stav — ukládané filtry a preference tabulek (všechny role vč. readonly)
        $app->get   ('/api/user/filters',                     [\MyInvoice\Action\UserSettings\SavedFilterAction::class, 'list']);
        $app->post  ('/api/user/filters',                     [\MyInvoice\Action\UserSettings\SavedFilterAction::class, 'create']);
        $app->put   ('/api/user/filters/{id:[0-9]+}',         [\MyInvoice\Action\UserSettings\SavedFilterAction::class, 'update']);
        $app->delete('/api/user/filters/{id:[0-9]+}',         [\MyInvoice\Action\UserSettings\SavedFilterAction::class, 'delete']);

        $app->get   ('/api/user/favorites',                   [\MyInvoice\Action\UserSettings\FavoriteAction::class, 'list']);
        $app->post  ('/api/user/favorites',                   [\MyInvoice\Action\UserSettings\FavoriteAction::class, 'create']);
        $app->put   ('/api/user/favorites/{id:[0-9]+}',       [\MyInvoice\Action\UserSettings\FavoriteAction::class, 'update']);
        $app->delete('/api/user/favorites/{id:[0-9]+}',       [\MyInvoice\Action\UserSettings\FavoriteAction::class, 'delete']);

        $app->get   ('/api/user/preferences',                 [\MyInvoice\Action\UserSettings\UserPreferenceAction::class, 'list']);
        $app->get   ('/api/user/preferences/notifications.company_messages_email', [\MyInvoice\Action\UserSettings\UserPreferenceAction::class, 'companyMessageEmail']);
        $app->put   ('/api/user/preferences/{key:[a-z0-9_.-]+}', [\MyInvoice\Action\UserSettings\UserPreferenceAction::class, 'put']);
        $app->delete('/api/user/preferences/{key:[a-z0-9_.-]+}', [\MyInvoice\Action\UserSettings\UserPreferenceAction::class, 'delete']);

        // F5: Excel export/import číselníků (osnova, kontace, majetek)
        $app->group('/api/accounting', function ($g) {
            $g->get ('/accounts/export',       [\MyInvoice\Action\Accounting\Codebooks\ChartOfAccountsExportAction::class, 'export']);
            $g->get ('/posting-rules/export',  [\MyInvoice\Action\Accounting\Codebooks\PostingRulesExportAction::class,   'export']);
            $g->get ('/assets/export',         [\MyInvoice\Action\Accounting\Codebooks\AssetsExportAction::class,         'export']);
            $g->post('/accounts/import',       [\MyInvoice\Action\Accounting\Codebooks\ChartOfAccountsImportAction::class, 'import']);
            $g->post('/posting-rules/import',  [\MyInvoice\Action\Accounting\Codebooks\PostingRulesImportAction::class,   'import']);
            $g->post('/assets/import',         [\MyInvoice\Action\Accounting\Codebooks\AssetsImportAction::class,         'import']);
        });

        // Sklad (Epic SKLAD) — evidence zásob způsobem B (skladová kniha, ne účetní
        // zápisy). Vlastní top-level skupina (NE pod /api/accounting) — modul je
        // opt-in přes supplier.stock_enabled a má vlastní PermissionMiddleware pravidla.
        // Specifické cesty PŘED generickými /{id}.
        $app->group('/api/stock', function ($g) {
            $g->get('/direct-consumption', [\MyInvoice\Action\Stock\StockDirectConsumptionAction::class, 'list']);
            $g->post('/direct-consumption', [\MyInvoice\Action\Stock\StockDirectConsumptionAction::class, 'approve']);
            $g->get ('/tax', [\MyInvoice\Action\Stock\StockTaxAction::class, 'list']);
            $g->get ('/tax/documents/{id:[0-9]+}', [\MyInvoice\Action\Stock\StockTaxAction::class, 'document']);
            $g->post('/tax/documents/{id:[0-9]+}/vat-preview', [\MyInvoice\Action\Stock\StockTaxAction::class, 'previewVat']);
            $g->post('/tax/documents/{id:[0-9]+}/approve', [\MyInvoice\Action\Stock\StockTaxAction::class, 'approve']);
            $g->post('/tax/assessments/{id:[0-9]+}/cancel', [\MyInvoice\Action\Stock\StockTaxAction::class, 'cancel']);
            $g->post('/tax/assessments/{id:[0-9]+}/norm-reclassification', [\MyInvoice\Action\Stock\StockTaxAction::class, 'recordReclassification']);
            $g->post('/tax/assessments/{id:[0-9]+}/gift-review', [\MyInvoice\Action\Stock\StockTaxAction::class, 'recordGiftReview']);
            $g->post('/tax/assessments/{id:[0-9]+}/vat-review', [\MyInvoice\Action\Stock\StockTaxAction::class, 'reviewVat']);
            $g->post('/tax/assessments/{id:[0-9]+}/recoveries', [\MyInvoice\Action\Stock\StockTaxAction::class, 'approveRecovery']);
            $g->post('/tax/recoveries/{id:[0-9]+}/cancel', [\MyInvoice\Action\Stock\StockTaxAction::class, 'cancelRecovery']);
            $g->get ('/tax/norms', [\MyInvoice\Action\Stock\StockTaxAction::class, 'norms']);
            $g->post('/tax/norms', [\MyInvoice\Action\Stock\StockTaxAction::class, 'approveNorm']);
            $g->get ('/tax/allowances', [\MyInvoice\Action\Stock\StockTaxAction::class, 'allowances']);
            $g->post('/tax/allowances', [\MyInvoice\Action\Stock\StockTaxAction::class, 'approveAllowance']);
            $g->put   ('/fifo-settings',                \MyInvoice\Action\Stock\StockFifoSettingsAction::class);
            $g->get   ('/accounting-method',           [\MyInvoice\Action\Stock\StockAccountingMethodAction::class, 'show']);
            $g->put   ('/accounting-method',           [\MyInvoice\Action\Stock\StockAccountingMethodAction::class, 'update']);
            $g->get   ('/accounting-analytics',        [\MyInvoice\Action\Stock\StockWarehouseAnalyticsAction::class, 'show']);
            $g->put   ('/accounting-analytics',        [\MyInvoice\Action\Stock\StockWarehouseAnalyticsAction::class, 'update']);
            $g->get   ('/fifo-accounting',              [\MyInvoice\Action\Stock\StockFifoAccountingAction::class, 'preview']);
            $g->put   ('/fifo-accounting',              [\MyInvoice\Action\Stock\StockFifoAccountingAction::class, 'activate']);
            $g->get   ('/intrastat/threshold',          [\MyInvoice\Action\Intrastat\IntrastatAction::class, 'threshold']);
            $g->post  ('/intrastat/preview',            [\MyInvoice\Action\Intrastat\IntrastatAction::class, 'preview']);
            $g->post  ('/intrastat/export',             [\MyInvoice\Action\Intrastat\IntrastatAction::class, 'export']);
            $g->get   ('/warehouses',                   [\MyInvoice\Action\Stock\WarehouseAction::class, 'list']);
            $g->post  ('/warehouses',                   [\MyInvoice\Action\Stock\WarehouseAction::class, 'create']);
            $g->get   ('/warehouses/{id:[0-9]+}',       [\MyInvoice\Action\Stock\WarehouseAction::class, 'get']);
            $g->put   ('/warehouses/{id:[0-9]+}',       [\MyInvoice\Action\Stock\WarehouseAction::class, 'update']);
            $g->delete('/warehouses/{id:[0-9]+}',       [\MyInvoice\Action\Stock\WarehouseAction::class, 'delete']);
            $g->get   ('/locations',                    [\MyInvoice\Action\Stock\StockTrackingAction::class, 'locations']);
            $g->get   ('/locations/{id:[0-9]+}/contents', [\MyInvoice\Action\Stock\StockTrackingAction::class, 'locationContents']);
            $g->post  ('/locations',                    [\MyInvoice\Action\Stock\StockTrackingAction::class, 'saveLocation']);
            $g->put   ('/locations/{id:[0-9]+}',        [\MyInvoice\Action\Stock\StockTrackingAction::class, 'saveLocation']);

            $g->get   ('/items/search',                 [\MyInvoice\Action\Stock\StockItemAction::class, 'search']);
            $g->get   ('/items/pos-picker',             [\MyInvoice\Action\Stock\StockItemAction::class, 'posPicker']);
            $g->get   ('/items/pos-categories',         [\MyInvoice\Action\Stock\StockItemAction::class, 'posCategories']);
            $g->get   ('/items/scan',                   [\MyInvoice\Action\Stock\StockItemAction::class, 'scan']);
            $g->get   ('/items/{id:[0-9]+}/locations',   [\MyInvoice\Action\Stock\StockTrackingAction::class, 'itemLocations']);
            // Nacenění řádků dokladu v jednotce řádku (balení) — issue #17.
            $g->post  ('/items/quote',                  [\MyInvoice\Action\Stock\StockItemQuoteAction::class, 'quote']);
            $g->get   ('/item-templates',               [\MyInvoice\Action\Stock\StockItemAction::class, 'templates']);
            $g->post  ('/item-templates/{templateId:[0-9]+}/apply', [\MyInvoice\Action\Stock\StockItemAction::class, 'applyTemplate']);
            $g->delete('/item-templates/{templateId:[0-9]+}', [\MyInvoice\Action\Stock\StockItemAction::class, 'deleteTemplate']);
            // Sady (virtuální sety) ve veřejném API — issue #138.
            $g->get   ('/sets',                         [\MyInvoice\Action\Stock\StockSetAction::class, 'list']);
            $g->post  ('/sets',                         [\MyInvoice\Action\Stock\StockSetAction::class, 'create']);
            $g->post  ('/sets/bulk',                    [\MyInvoice\Action\Stock\StockSetAction::class, 'bulk']);
            $g->get   ('/sets/{id:[0-9]+}',             [\MyInvoice\Action\Stock\StockSetAction::class, 'get']);
            $g->put   ('/sets/{id:[0-9]+}',             [\MyInvoice\Action\Stock\StockSetAction::class, 'update']);
            $g->get   ('/items',                        [\MyInvoice\Action\Stock\StockItemAction::class, 'list']);
            $g->post  ('/items',                        [\MyInvoice\Action\Stock\StockItemAction::class, 'create']);
            $g->get   ('/items/{id:[0-9]+}',            [\MyInvoice\Action\Stock\StockItemAction::class, 'get']);
            $g->get   ('/items/{id:[0-9]+}/label-pdf',  \MyInvoice\Action\Stock\StockItemLabelAction::class);
            $g->get   ('/items/{id:[0-9]+}/tracking',   [\MyInvoice\Action\Stock\StockTrackingAction::class, 'item']);
            $g->post  ('/items/{id:[0-9]+}/serial-assignments', [\MyInvoice\Action\Stock\StockTrackingAction::class, 'assignSerials']);
            $g->get   ('/items/{id:[0-9]+}/tracking-choices', [\MyInvoice\Action\Stock\StockTrackingAction::class, 'choices']);
            // Výchozí účet a dimenze produktu (Účtování podle dimenzí, F1).
            $g->get   ('/items/{id:[0-9]+}/dimensions', [\MyInvoice\Action\Accounting\DimensionDefaultsAction::class, 'getProduct']);
            $g->put   ('/items/{id:[0-9]+}/dimensions', [\MyInvoice\Action\Accounting\DimensionDefaultsAction::class, 'saveProduct']);
            $g->get   ('/items/{id:[0-9]+}/posting-defaults', [\MyInvoice\Action\Accounting\DimensionDefaultsAction::class, 'productPostingDefaults']);
            $g->put   ('/items/{id:[0-9]+}/posting-defaults', [\MyInvoice\Action\Stock\StockItemAction::class, 'updateAccounts']);
            $g->put   ('/items/{id:[0-9]+}/units',      [\MyInvoice\Action\Stock\StockTrackingAction::class, 'replaceUnits']);
            $g->get   ('/items/{id:[0-9]+}/tracking-units', [\MyInvoice\Action\Stock\StockTrackingAction::class, 'units']);
            $g->put   ('/items/{id:[0-9]+}/tracking-units/{unitId:[0-9]+}', [\MyInvoice\Action\Stock\StockTrackingAction::class, 'updateUnit']);
            // Balení karty a individuální ceny zákazníků (issue #17).
            $g->get   ('/items/{id:[0-9]+}/packaging',  [\MyInvoice\Action\Stock\StockItemPackagingAction::class, 'get']);
            $g->put   ('/items/{id:[0-9]+}/packaging',  [\MyInvoice\Action\Stock\StockItemPackagingAction::class, 'put']);
            $g->get   ('/items/{id:[0-9]+}/customer-prices', [\MyInvoice\Action\Stock\StockItemCustomerPriceAction::class, 'get']);
            $g->put   ('/items/{id:[0-9]+}/customer-prices', [\MyInvoice\Action\Stock\StockItemCustomerPriceAction::class, 'put']);
            // Cenové hladiny odběratelů na kartě — náhled a výjimky produktu (1833).
            $g->get   ('/items/{id:[0-9]+}/price-levels', [\MyInvoice\Action\Stock\StockItemPriceLevelAction::class, 'get']);
            $g->put   ('/items/{id:[0-9]+}/price-levels', [\MyInvoice\Action\Stock\StockItemPriceLevelAction::class, 'put']);
            $g->post  ('/items/{id:[0-9]+}/neighbors',  \MyInvoice\Action\Stock\StockItemNeighborsAction::class);
            $g->post  ('/items/{id:[0-9]+}/lifecycle',  [\MyInvoice\Action\Stock\StockItemAction::class, 'lifecycle']);
            $g->post  ('/items/{id:[0-9]+}/duplicate',  [\MyInvoice\Action\Stock\StockItemAction::class, 'duplicate']);
            $g->post  ('/items/{id:[0-9]+}/templates',  [\MyInvoice\Action\Stock\StockItemAction::class, 'saveTemplate']);
            $g->put   ('/items/{id:[0-9]+}',            [\MyInvoice\Action\Stock\StockItemAction::class, 'update']);
            $g->delete('/items/{id:[0-9]+}',            [\MyInvoice\Action\Stock\StockItemAction::class, 'delete']);
            $g->get   ('/items/{id:[0-9]+}/movements',        [\MyInvoice\Action\Stock\StockItemAction::class, 'movements']);
            $g->get   ('/items/{id:[0-9]+}/movements/export', [\MyInvoice\Action\Stock\StockItemAction::class, 'movementsExport']);

            $g->get   ('/levels',                       [\MyInvoice\Action\Stock\StockLevelAction::class, 'levels']);
            $g->get   ('/availability',                 [\MyInvoice\Action\Stock\StockLevelAction::class, 'availability']);

            // „U dodavatele" (fáze 3) — nabídky nad stock_item_vendors.
            // /import je literální cesta, musí být PŘED generickým /{id}.
            $g->post  ('/vendor-offers/import',         [\MyInvoice\Action\Stock\VendorOfferImportAction::class, 'import']);
            $g->get   ('/vendor-offers',                [\MyInvoice\Action\Stock\VendorOfferAction::class, 'list']);
            $g->post  ('/vendor-offers',                [\MyInvoice\Action\Stock\VendorOfferAction::class, 'create']);
            $g->get   ('/vendor-offers/{id:[0-9]+}',    [\MyInvoice\Action\Stock\VendorOfferAction::class, 'get']);
            $g->patch ('/vendor-offers/{id:[0-9]+}',    [\MyInvoice\Action\Stock\VendorOfferAction::class, 'patch']);
            $g->delete('/vendor-offers/{id:[0-9]+}',    [\MyInvoice\Action\Stock\VendorOfferAction::class, 'delete']);

            // Tři dimenze množství pohromadě (fáze 2) — skladem / rezervováno /
            // na cestě / u dodavatele. Karta bez jediného pohybu musí vrátit nuly,
            // ne prázdno (rozhodnutí #12). Stávající /availability zůstává beze změny.
            $g->get   ('/quantities',                   [\MyInvoice\Action\Stock\StockQuantityAction::class, 'quantities']);
            $g->get   ('/in-transit',                   [\MyInvoice\Action\Stock\StockQuantityAction::class, 'inTransit']);
            $g->get   ('/reservations',                 [\MyInvoice\Action\Stock\StockQuantityAction::class, 'reservations']);
            $g->get   ('/replenishment',                [\MyInvoice\Action\Stock\StockQuantityAction::class, 'replenishment']);

            $g->get   ('/sales-orders/shortages',                    [\MyInvoice\Action\Stock\SalesOrderAction::class, 'shortages']);
            $g->post  ('/sales-orders/expiry-jobs/run',              [\MyInvoice\Action\Stock\SalesOrderAction::class, 'runExpiry']);
            $g->post  ('/sales-orders/expiry-jobs',                  [\MyInvoice\Action\Stock\SalesOrderAction::class, 'enqueueExpiry']);
            $g->get   ('/sales-orders/expiry-jobs/{id:[0-9]+}',      [\MyInvoice\Action\Stock\SalesOrderAction::class, 'expiryJob']);
            $g->get   ('/sales-orders',                              [\MyInvoice\Action\Stock\SalesOrderAction::class, 'list']);
            $g->post  ('/sales-orders',                              [\MyInvoice\Action\Stock\SalesOrderAction::class, 'create']);
            $g->get   ('/sales-orders/{id:[0-9]+}',                  [\MyInvoice\Action\Stock\SalesOrderAction::class, 'get']);
            $g->put   ('/sales-orders/{id:[0-9]+}',                  [\MyInvoice\Action\Stock\SalesOrderAction::class, 'update']);
            $g->post  ('/sales-orders/{id:[0-9]+}/confirm',          [\MyInvoice\Action\Stock\SalesOrderAction::class, 'confirm']);
            $g->post  ('/sales-orders/{id:[0-9]+}/cancel',           [\MyInvoice\Action\Stock\SalesOrderAction::class, 'cancel']);
            $g->post  ('/sales-orders/{id:[0-9]+}/release',          [\MyInvoice\Action\Stock\SalesOrderAction::class, 'releaseReservation']);
            $g->post  ('/sales-orders/{id:[0-9]+}/payment-status',   [\MyInvoice\Action\Stock\SalesOrderAction::class, 'payment']);
            $g->post  ('/sales-orders/{id:[0-9]+}/invoice',          [\MyInvoice\Action\Stock\SalesOrderAction::class, 'invoice']);
            $g->post  ('/sales-orders/{id:[0-9]+}/returns',          [\MyInvoice\Action\Stock\SalesOrderAction::class, 'createReturn']);
            $g->get   ('/sales-orders/{id:[0-9]+}/pdf',              [\MyInvoice\Action\Stock\SalesOrderAction::class, 'pdf']);

            // Objednávky dodavatelům (fáze 1) — literální /bulk PŘED generickým /{id}.
            $g->post  ('/purchase-orders/bulk',                    [\MyInvoice\Action\Stock\PurchaseOrderBulkAction::class, 'create']);
            $g->get   ('/purchase-orders/approval-policy',         [\MyInvoice\Action\Stock\PurchaseOrderAction::class, 'approvalPolicy']);
            $g->get   ('/purchase-orders',                         [\MyInvoice\Action\Stock\PurchaseOrderAction::class, 'list']);
            $g->post  ('/purchase-orders',                         [\MyInvoice\Action\Stock\PurchaseOrderAction::class, 'create']);
            $g->get   ('/purchase-orders/{id:[0-9]+}',             [\MyInvoice\Action\Stock\PurchaseOrderAction::class, 'get']);
            $g->put   ('/purchase-orders/{id:[0-9]+}',             [\MyInvoice\Action\Stock\PurchaseOrderAction::class, 'update']);
            $g->delete('/purchase-orders/{id:[0-9]+}',             [\MyInvoice\Action\Stock\PurchaseOrderAction::class, 'delete']);
            $g->post  ('/purchase-orders/{id:[0-9]+}/send',        [\MyInvoice\Action\Stock\PurchaseOrderAction::class, 'send']);
            $g->post  ('/purchase-orders/{id:[0-9]+}/approval/{operation:request|approve|reject}', [\MyInvoice\Action\Stock\PurchaseOrderAction::class, 'approval']);
            $g->get   ('/purchase-orders/{id:[0-9]+}/review-tasks', [\MyInvoice\Action\Stock\PurchaseOrderAction::class, 'reviewTasks']);
            $g->post  ('/purchase-orders/{id:[0-9]+}/review-tasks/{taskId:[0-9]+}/resolve', [\MyInvoice\Action\Stock\PurchaseOrderAction::class, 'resolveReviewTask']);
            $g->post  ('/purchase-orders/{id:[0-9]+}/confirm',     [\MyInvoice\Action\Stock\PurchaseOrderAction::class, 'confirm']);
            $g->post  ('/purchase-orders/{id:[0-9]+}/cancel',      [\MyInvoice\Action\Stock\PurchaseOrderAction::class, 'cancel']);
            $g->post  ('/purchase-orders/{id:[0-9]+}/close',       [\MyInvoice\Action\Stock\PurchaseOrderAction::class, 'close']);
            $g->post  ('/purchase-orders/{id:[0-9]+}/reopen',      [\MyInvoice\Action\Stock\PurchaseOrderAction::class, 'reopen']);
            $g->get   ('/purchase-orders/{id:[0-9]+}/pdf',         [\MyInvoice\Action\Stock\PurchaseOrderAction::class, 'pdf']);
            // Příjem z objednávky (fáze 2) — zakládá DRAFT stock_documents
            // s origin='purchase_order'. Zaúčtování zůstává na existujícím
            // POST /api/stock/documents/{id}/post, žádný paralelní post endpoint.
            $g->get   ('/purchase-orders/{id:[0-9]+}/receipt',     [\MyInvoice\Action\Stock\PurchaseOrderReceiptAction::class, 'propose']);
            $g->post  ('/purchase-orders/{id:[0-9]+}/receipt',     [\MyInvoice\Action\Stock\PurchaseOrderReceiptAction::class, 'create']);
            $g->get   ('/purchase-orders/{id:[0-9]+}/receipts',    [\MyInvoice\Action\Stock\PurchaseOrderReceiptAction::class, 'list']);

            $g->get   ('/documents',                    [\MyInvoice\Action\Stock\StockDocumentAction::class, 'list']);
            $g->post  ('/documents',                    [\MyInvoice\Action\Stock\StockDocumentAction::class, 'create']);
            $g->get   ('/documents/{id:[0-9]+}',        [\MyInvoice\Action\Stock\StockDocumentAction::class, 'get']);
            $g->put   ('/documents/{id:[0-9]+}',        [\MyInvoice\Action\Stock\StockDocumentAction::class, 'update']);
            $g->put   ('/documents/{id:[0-9]+}/landed-costs', [\MyInvoice\Action\Stock\StockDocumentAction::class, 'updateLandedCosts']);
            $g->post  ('/documents/{id:[0-9]+}/landed-costs/preview', [\MyInvoice\Action\Stock\StockDocumentAction::class, 'previewLandedCosts']);
            $g->delete('/documents/{id:[0-9]+}',        [\MyInvoice\Action\Stock\StockDocumentAction::class, 'delete']);
            $g->post  ('/documents/{id:[0-9]+}/post',   [\MyInvoice\Action\Stock\StockDocumentAction::class, 'post']);
            $g->post  ('/documents/{id:[0-9]+}/reverse',[\MyInvoice\Action\Stock\StockDocumentAction::class, 'reverse']);
            $g->get   ('/documents/{id:[0-9]+}/pdf',    [\MyInvoice\Action\Stock\StockDocumentAction::class, 'pdf']);
            $g->post  ('/documents/{id:[0-9]+}/invoice', [\MyInvoice\Action\Stock\ReceiptInvoiceAction::class, 'create']);

            // Příjem dodávky ze souboru: náhled a potvrzení zakládají jen KONCEPT příjemky.
            $g->post  ('/receipt-import/sources',       [\MyInvoice\Action\Stock\ReceiptImportAction::class, 'upload']);
            $g->get   ('/receipt-import/sources/{id:[0-9]+}/sample', [\MyInvoice\Action\Stock\ReceiptImportAction::class, 'sample']);
            $g->get   ('/receipt-import/profiles',      [\MyInvoice\Action\Stock\ReceiptImportAction::class, 'listProfiles']);
            $g->post  ('/receipt-import/profiles',      [\MyInvoice\Action\Stock\ReceiptImportAction::class, 'createProfile']);
            $g->put   ('/receipt-import/profiles/{id:[0-9]+}', [\MyInvoice\Action\Stock\ReceiptImportAction::class, 'updateProfile']);
            $g->delete('/receipt-import/profiles/{id:[0-9]+}', [\MyInvoice\Action\Stock\ReceiptImportAction::class, 'deleteProfile']);
            $g->post  ('/receipt-import/preview',       [\MyInvoice\Action\Stock\ReceiptImportAction::class, 'preview']);
            $g->post  ('/receipt-import/confirm',       [\MyInvoice\Action\Stock\ReceiptImportAction::class, 'confirm']);

            $g->post  ('/opening-import/sources',       [\MyInvoice\Action\Stock\OpeningStockImportAction::class, 'upload']);
            $g->get   ('/opening-import/sources/{id:[0-9]+}/sample', [\MyInvoice\Action\Stock\OpeningStockImportAction::class, 'sample']);
            $g->post  ('/opening-import/preview',       [\MyInvoice\Action\Stock\OpeningStockImportAction::class, 'preview']);
            $g->post  ('/opening-import/{id:[0-9]+}/apply', [\MyInvoice\Action\Stock\OpeningStockImportAction::class, 'apply']);
            $g->get   ('/opening-import/jobs/{id:[0-9]+}', [\MyInvoice\Action\Eshop\CatalogJobAction::class, 'get']);
            $g->get   ('/opening-import/jobs/{id:[0-9]+}/items', [\MyInvoice\Action\Eshop\CatalogJobAction::class, 'items']);
            $g->post  ('/opening-import/jobs/{id:[0-9]+}/{operation:retry|cancel}', [\MyInvoice\Action\Eshop\CatalogJobAction::class, 'change']);

            $g->get   ('/history-import',               [\MyInvoice\Action\Stock\StockHistoryImportAction::class, 'status']);
            $g->post  ('/history-import/sources',       [\MyInvoice\Action\Stock\StockHistoryImportAction::class, 'upload']);
            $g->get   ('/history-import/sources/{id:[0-9]+}/sample', [\MyInvoice\Action\Stock\StockHistoryImportAction::class, 'sample']);
            $g->post  ('/history-import/preview',       [\MyInvoice\Action\Stock\StockHistoryImportAction::class, 'preview']);
            $g->post  ('/history-import/{id:[0-9]+}/apply', [\MyInvoice\Action\Stock\StockHistoryImportAction::class, 'apply']);
            $g->post  ('/history-import/{id:[0-9]+}/rollback', [\MyInvoice\Action\Stock\StockHistoryImportAction::class, 'rollback']);
            $g->get   ('/history-import/jobs/{id:[0-9]+}', [\MyInvoice\Action\Eshop\CatalogJobAction::class, 'get']);
            $g->get   ('/history-import/jobs/{id:[0-9]+}/items', [\MyInvoice\Action\Eshop\CatalogJobAction::class, 'items']);
            $g->get   ('/history-import/jobs/{id:[0-9]+}/end-state', [\MyInvoice\Action\Stock\StockHistoryImportAction::class, 'endState']);
            $g->post  ('/history-import/jobs/{id:[0-9]+}/{operation:retry|cancel}', [\MyInvoice\Action\Eshop\CatalogJobAction::class, 'change']);

            $g->get   ('/fulfillment/cases',                                      \MyInvoice\Action\Stock\StockDeliveryCaseAction::class);
            $g->post  ('/fulfillment/cases',                                      \MyInvoice\Action\Stock\StockDeliveryCaseAction::class);
            $g->get   ('/fulfillment/tasks',                                      [\MyInvoice\Action\Stock\FulfillmentAction::class, 'list']);
            $g->post  ('/fulfillment/tasks',                                      [\MyInvoice\Action\Stock\FulfillmentAction::class, 'create']);
            $g->get   ('/fulfillment/tasks/{id:[0-9]+}',                          [\MyInvoice\Action\Stock\FulfillmentAction::class, 'get']);
            $g->post  ('/fulfillment/tasks/{id:[0-9]+}/scan',                     [\MyInvoice\Action\Stock\FulfillmentAction::class, 'scan']);
            $g->post  ('/fulfillment/tasks/{id:[0-9]+}/shipments',                [\MyInvoice\Action\Stock\FulfillmentAction::class, 'createShipment']);
            $g->post  ('/fulfillment/shipments/{shipmentId:[0-9]+}/dispatch',     [\MyInvoice\Action\Stock\FulfillmentAction::class, 'dispatch']);
            $g->post  ('/fulfillment/shipments/{shipmentId:[0-9]+}/returns',      [\MyInvoice\Action\Stock\FulfillmentAction::class, 'receiveReturn']);

            // Inventury (§7.2 TakeWizard) — specifické cesty před generickým /{id}.
            $g->get   ('/takes',                        [\MyInvoice\Action\Stock\StockTakeAction::class, 'list']);
            $g->post  ('/takes',                        [\MyInvoice\Action\Stock\StockTakeAction::class, 'create']);
            $g->get   ('/takes/{id:[0-9]+}',            [\MyInvoice\Action\Stock\StockTakeAction::class, 'get']);
            $g->put   ('/takes/{id:[0-9]+}',            [\MyInvoice\Action\Stock\StockTakeAction::class, 'update']);
            $g->post  ('/takes/{id:[0-9]+}/start',      [\MyInvoice\Action\Stock\StockTakeAction::class, 'start']);
            $g->post  ('/takes/{id:[0-9]+}/{operation:cancel-preparation|retry-preparation}', [\MyInvoice\Action\Stock\StockTakeAction::class, 'preparation']);
            $g->post  ('/takes/{id:[0-9]+}/close',      [\MyInvoice\Action\Stock\StockTakeAction::class, 'close']);
            $g->get   ('/takes/{id:[0-9]+}/pdf',        [\MyInvoice\Action\Stock\StockTakeAction::class, 'pdf']);

            $g->get   ('/cycle-counts',                 [\MyInvoice\Action\Stock\CycleCountAction::class, 'list']);
            $g->post  ('/cycle-counts',                 [\MyInvoice\Action\Stock\CycleCountAction::class, 'create']);
            $g->get   ('/cycle-counts/{id:[0-9]+}',     [\MyInvoice\Action\Stock\CycleCountAction::class, 'get']);
            $g->put   ('/cycle-counts/{id:[0-9]+}',     [\MyInvoice\Action\Stock\CycleCountAction::class, 'update']);
            $g->post  ('/cycle-counts/{id:[0-9]+}/close', [\MyInvoice\Action\Stock\CycleCountAction::class, 'close']);

            // Sestavy (§6) — /export s literálním jménem PŘED generickým /{name}? zde
            // name je vždy poslední segment /reports/{name}/export, konflikt nehrozí.
            $g->get('/assemblies', [\MyInvoice\Action\Stock\ProductAssemblyAction::class, 'list']);
            $g->post('/assemblies', [\MyInvoice\Action\Stock\ProductAssemblyAction::class, 'create']);
            $g->get('/assemblies/{id:[0-9]+}', [\MyInvoice\Action\Stock\ProductAssemblyAction::class, 'get']);
            $g->post('/assemblies/{id:[0-9]+}/reverse', [\MyInvoice\Action\Stock\ProductAssemblyAction::class, 'reverse']);
            $g->get   ('/accounting-calendar',           [\MyInvoice\Action\Stock\StockReportAction::class, 'accountingCalendar']);
            $g->get   ('/opening-reviews',               [\MyInvoice\Action\Stock\StockReportAction::class, 'openingReviews']);
            $g->post  ('/opening-reviews',               [\MyInvoice\Action\Stock\StockReportAction::class, 'openingReviews']);
            $g->get   ('/reports/accounting-history',    [\MyInvoice\Action\Stock\StockReportAction::class, 'accountingHistory']);
            $g->get   ('/reports/accounting',            [\MyInvoice\Action\Stock\StockReportAction::class, 'accounting']);
            $g->get   ('/acquisition-review',            [\MyInvoice\Action\Stock\StockAcquisitionCaseAction::class, 'review']);
            $g->get   ('/acquisition-cases',             [\MyInvoice\Action\Stock\StockAcquisitionCaseAction::class, 'index']);
            $g->get   ('/acquisition-cases/quote',       [\MyInvoice\Action\Stock\StockAcquisitionCaseAction::class, 'quote']);
            $g->get   ('/acquisition-cases/export',      [\MyInvoice\Action\Stock\StockAcquisitionCaseAction::class, 'export']);
            $g->get   ('/acquisition-cases/{id:[0-9]+}', [\MyInvoice\Action\Stock\StockAcquisitionCaseAction::class, 'detail']);
            $g->post  ('/acquisition-cases',             [\MyInvoice\Action\Stock\StockAcquisitionCaseAction::class, 'save']);
            $g->post  ('/acquisition-cases/{id:[0-9]+}/confirm', [\MyInvoice\Action\Stock\StockAcquisitionCaseAction::class, 'confirm']);
            $g->post  ('/acquisition-cases/{id:[0-9]+}/reviews', [\MyInvoice\Action\Stock\StockAcquisitionCaseAction::class, 'recordReview']);
            $g->post  ('/acquisition-cases/{id:[0-9]+}/release', [\MyInvoice\Action\Stock\StockAcquisitionCaseAction::class, 'release']);
            $g->post  ('/acquisition-cases/{id:[0-9]+}/cancel',  [\MyInvoice\Action\Stock\StockAcquisitionCaseAction::class, 'cancel']);
            $g->get   ('/reports/cutoff',                \MyInvoice\Action\Stock\StockCutoffAction::class);
            $g->get   ('/reports/cutoff/evidence',       [\MyInvoice\Action\Stock\StockCutoffEvidenceAction::class, 'list']);
            $g->post  ('/reports/cutoff/evidence',       [\MyInvoice\Action\Stock\StockCutoffEvidenceAction::class, 'record']);
            $g->post  ('/reports/cutoff/evidence/{id:[0-9]+}/remove', [\MyInvoice\Action\Stock\StockCutoffEvidenceAction::class, 'remove']);
            $g->get   ('/reports/status',                [\MyInvoice\Action\Stock\StockReportAction::class, 'status']);
            $g->get   ('/reports/valuation',              [\MyInvoice\Action\Stock\StockReportAction::class, 'valuation']);
            $g->get   ('/reports/sales',                  [\MyInvoice\Action\Stock\StockReportAction::class, 'sales']);
            $g->post  ('/reports/valuation-jobs',         [\MyInvoice\Action\Stock\StockReportAction::class, 'createValuationJob']);
            $g->get   ('/reports/valuation-jobs/{id:[0-9]+}', [\MyInvoice\Action\Stock\StockReportAction::class, 'valuationJobResult']);
            $g->get   ('/reports/valuation-jobs/{id:[0-9]+}/status', [\MyInvoice\Action\Stock\StockReportAction::class, 'valuationJobStatus']);
            $g->post  ('/reports/valuation-jobs/{id:[0-9]+}/cancel', [\MyInvoice\Action\Stock\StockReportAction::class, 'cancelValuationJob']);
            $g->post  ('/reports/value-trend-jobs',       [\MyInvoice\Action\Stock\StockReportAction::class, 'createValueTrendJob']);
            $g->get   ('/reports/value-trend-jobs/{id:[0-9]+}', [\MyInvoice\Action\Stock\StockReportAction::class, 'valueTrendJobResult']);
            $g->get   ('/reports/value-trend-jobs/{id:[0-9]+}/status', [\MyInvoice\Action\Stock\StockReportAction::class, 'valueTrendJobStatus']);
            $g->post  ('/reports/value-trend-jobs/{id:[0-9]+}/cancel', [\MyInvoice\Action\Stock\StockReportAction::class, 'cancelValueTrendJob']);
            $g->get   ('/reports/{name}/export',          [\MyInvoice\Action\Stock\StockReportAction::class, 'export']);
        });

        // Eshop (Epic ESHOP) — karta Zboží nad stock_items (item_type='goods') +
        // číselníky (výrobci, kategorie strom, atributy, tagy, poplatky) + média.
        // Vlastní top-level skupina; opt-in přes stock_enabled (GuardsStockEnabled),
        // PermissionMiddleware pravidla pro ^/api/eshop. Specifické cesty PŘED generickými /{id}.
        $app->post('/api/catalog/products/batch', [\MyInvoice\Action\Eshop\CatalogReadAction::class, 'products']);
        $app->get('/api/catalog/facets', [\MyInvoice\Action\Eshop\CatalogReadAction::class, 'facets']);
        $app->post('/api/catalog/exports', [\MyInvoice\Action\Eshop\CatalogExportAction::class, 'create']);
        $app->get('/api/catalog/exports/{id:[0-9]+}/download', [\MyInvoice\Action\Eshop\CatalogExportAction::class, 'download']);
        $app->post('/api/catalog/prices/batch', [\MyInvoice\Action\Eshop\CatalogReadAction::class, 'prices']);
        $app->get('/api/catalog/changes', [\MyInvoice\Action\Eshop\IntegrationChangeFeedAction::class, 'list']);
        $app->post('/api/public/integrations/webhooks/{uuid:[0-9a-f-]{36}}', [\MyInvoice\Action\Eshop\IntegrationWebhookAction::class, 'receive']);
        $app->post(\MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxMicrosoftBusiness::BROKER_PATH,
            \MyInvoice\Action\PurchaseInvoice\PurchaseCloudMicrosoftBrokerAction::class);
        $app->get(\MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxMicrosoftBusiness::CALLBACK_PATH,
            [\MyInvoice\Action\PurchaseInvoice\PurchaseCloudMicrosoftBrokerAction::class, 'consentReturn']);
        $app->group('/api/eshop', function ($g) {
            $g->get('/integrations', [\MyInvoice\Action\Eshop\IntegrationAction::class, 'list']);
            $g->get('/integrations/connectors', [\MyInvoice\Action\Eshop\IntegrationAction::class, 'connectors']);
            $g->post('/integrations/sample', [\MyInvoice\Action\Eshop\IntegrationAction::class, 'sample']);
            $g->post('/integrations', [\MyInvoice\Action\Eshop\IntegrationAction::class, 'create']);
            $g->put('/integrations/{id:[0-9]+}', [\MyInvoice\Action\Eshop\IntegrationAction::class, 'update']);
            $g->delete('/integrations/{id:[0-9]+}', [\MyInvoice\Action\Eshop\IntegrationAction::class, 'delete']);
            $g->put('/integrations/{id:[0-9]+}/credentials', [\MyInvoice\Action\Eshop\IntegrationAction::class, 'credentials']);
            $g->post('/integrations/{id:[0-9]+}/webhook-secret', [\MyInvoice\Action\Eshop\IntegrationAction::class, 'rotateWebhookSecret']);
            $g->get('/integrations/{id:[0-9]+}/diagnostics', [\MyInvoice\Action\Eshop\IntegrationAction::class, 'diagnostics']);
            $g->post('/integrations/{id:[0-9]+}/reconcile', [\MyInvoice\Action\Eshop\IntegrationAction::class, 'reconcile']);
            $g->post('/integrations/{id:[0-9]+}/outbox/{eventId:[0-9]+}/retry', [\MyInvoice\Action\Eshop\IntegrationAction::class, 'retryOutbox']);
            // Shoptet bez API — import objednávek a dokladů ze souborů / odkazu, feed zásob.
            $g->get('/shoptet/settings', [\MyInvoice\Action\Eshop\ShoptetAction::class, 'settings']);
            $g->put('/shoptet/settings', [\MyInvoice\Action\Eshop\ShoptetAction::class, 'saveSettings']);
            $g->put('/shoptet/order-url', [\MyInvoice\Action\Eshop\ShoptetAction::class, 'setOrderUrl']);
            $g->delete('/shoptet/order-url', [\MyInvoice\Action\Eshop\ShoptetAction::class, 'clearOrderUrl']);
            $g->post('/shoptet/orders/preview', [\MyInvoice\Action\Eshop\ShoptetAction::class, 'previewOrders']);
            $g->post('/shoptet/orders/batches/{id:[0-9]+}/apply', [\MyInvoice\Action\Eshop\ShoptetAction::class, 'applyOrders']);
            $g->post('/shoptet/orders/batches/{id:[0-9]+}/discard', [\MyInvoice\Action\Eshop\ShoptetAction::class, 'discardOrders']);
            $g->post('/shoptet/orders/batches/{id:[0-9]+}/erase', [\MyInvoice\Action\Eshop\ShoptetAction::class, 'eraseOrders']);
            $g->get('/shoptet/orders/review', [\MyInvoice\Action\Eshop\ShoptetAction::class, 'reviewQueue']);
            $g->post('/shoptet/orders/{id:[0-9]+}/reviewed', [\MyInvoice\Action\Eshop\ShoptetAction::class, 'markReviewed']);
            $g->get('/shoptet/batches', [\MyInvoice\Action\Eshop\ShoptetAction::class, 'batches']);
            $g->get('/shoptet/batches/{id:[0-9]+}', [\MyInvoice\Action\Eshop\ShoptetAction::class, 'batch']);
            $g->post('/shoptet/documents/import', [\MyInvoice\Action\Eshop\ShoptetAction::class, 'importDocuments']);
            $g->post('/shoptet/feed/token', [\MyInvoice\Action\Eshop\ShoptetAction::class, 'rotateFeed']);
            $g->delete('/shoptet/feed/token', [\MyInvoice\Action\Eshop\ShoptetAction::class, 'disableFeed']);
            $g->get('/shoptet/feed/download', [\MyInvoice\Action\Eshop\ShoptetAction::class, 'downloadFeed']);
            $g->post('/imports/sources', [\MyInvoice\Action\Eshop\CatalogImportAction::class, 'upload']);
            $g->get('/imports/sources/{id:[0-9]+}/sample', [\MyInvoice\Action\Eshop\CatalogImportAction::class, 'sample']);
            $g->get('/imports/profiles', [\MyInvoice\Action\Eshop\CatalogImportAction::class, 'profiles']);
            $g->post('/imports/profiles', [\MyInvoice\Action\Eshop\CatalogImportAction::class, 'saveProfile']);
            $g->put('/imports/profiles/{id:[0-9]+}', [\MyInvoice\Action\Eshop\CatalogImportAction::class, 'saveProfile']);
            $g->post('/imports/preview', [\MyInvoice\Action\Eshop\CatalogImportAction::class, 'preview']);
            $g->post('/imports/{id:[0-9]+}/apply', [\MyInvoice\Action\Eshop\CatalogImportAction::class, 'apply']);
            $g->get('/sets/{id:[0-9]+}', [\MyInvoice\Action\Eshop\ProductSetAction::class, 'get']);
            $g->put('/sets/{id:[0-9]+}', [\MyInvoice\Action\Eshop\ProductSetAction::class, 'save']);
            $g->post('/sets/{id:[0-9]+}/quote', [\MyInvoice\Action\Eshop\ProductSetAction::class, 'quote']);
            $g->post('/bulk/preview', [\MyInvoice\Action\Eshop\CatalogBulkAction::class, 'preview']);
            $g->post('/bulk/{id:[0-9]+}/apply', [\MyInvoice\Action\Eshop\CatalogBulkAction::class, 'apply']);
            $g->post('/bulk/{id:[0-9]+}/restore', [\MyInvoice\Action\Eshop\CatalogBulkAction::class, 'restore']);
            $g->get('/pricing/profiles', [\MyInvoice\Action\Eshop\CatalogPricingProfileAction::class, 'list']);
            $g->post('/pricing/profiles', [\MyInvoice\Action\Eshop\CatalogPricingProfileAction::class, 'create']);
            $g->put('/pricing/profiles/{id:[0-9]+}', [\MyInvoice\Action\Eshop\CatalogPricingProfileAction::class, 'update']);
            $g->delete('/pricing/profiles/{id:[0-9]+}', [\MyInvoice\Action\Eshop\CatalogPricingProfileAction::class, 'delete']);
            $g->get('/pricing/rules', [\MyInvoice\Action\Eshop\CatalogPricingRuleAction::class, 'list']);
            $g->post('/pricing/rules', [\MyInvoice\Action\Eshop\CatalogPricingRuleAction::class, 'create']);
            $g->put('/pricing/rules/{id:[0-9]+}', [\MyInvoice\Action\Eshop\CatalogPricingRuleAction::class, 'update']);
            $g->delete('/pricing/rules/{id:[0-9]+}', [\MyInvoice\Action\Eshop\CatalogPricingRuleAction::class, 'delete']);
            $g->get('/pricing/exchange-rates', [\MyInvoice\Action\Eshop\CatalogPricingExchangeRateAction::class, 'list']);
            $g->put('/pricing/exchange-rates', [\MyInvoice\Action\Eshop\CatalogPricingExchangeRateAction::class, 'save']);
            $g->post('/pricing/matrix/preview', [\MyInvoice\Action\Eshop\PriceMatrixAction::class, 'preview']);
            $g->post('/pricing/matrix/import/preview', [\MyInvoice\Action\Eshop\PriceMatrixAction::class, 'importPreview']);
            $g->post('/pricing/matrix/{id:[0-9]+}/apply', [\MyInvoice\Action\Eshop\PriceMatrixAction::class, 'apply']);
            $g->get('/pricing/matrix/{id:[0-9]+}/items', [\MyInvoice\Action\Eshop\PriceMatrixAction::class, 'items']);
            $g->get('/pricing/matrix/{id:[0-9]+}/export', [\MyInvoice\Action\Eshop\PriceMatrixAction::class, 'export']);
            // Výrobci
            $g->get   ('/manufacturers',                 [\MyInvoice\Action\Eshop\ManufacturerAction::class, 'list']);
            $g->post  ('/manufacturers',                 [\MyInvoice\Action\Eshop\ManufacturerAction::class, 'create']);
            $g->get   ('/manufacturers/{id:[0-9]+}',     [\MyInvoice\Action\Eshop\ManufacturerAction::class, 'get']);
            $g->put   ('/manufacturers/{id:[0-9]+}',     [\MyInvoice\Action\Eshop\ManufacturerAction::class, 'update']);
            $g->delete('/manufacturers/{id:[0-9]+}',     [\MyInvoice\Action\Eshop\ManufacturerAction::class, 'delete']);

            // Jazyky (číselník jazykových mutací karty a kategorií)
            $g->get   ('/locales',                       [\MyInvoice\Action\Eshop\LocaleAction::class, 'list']);
            $g->post  ('/locales',                       [\MyInvoice\Action\Eshop\LocaleAction::class, 'create']);
            $g->get   ('/locales/{id:[0-9]+}',           [\MyInvoice\Action\Eshop\LocaleAction::class, 'get']);
            $g->put   ('/locales/{id:[0-9]+}',           [\MyInvoice\Action\Eshop\LocaleAction::class, 'update']);
            $g->delete('/locales/{id:[0-9]+}',           [\MyInvoice\Action\Eshop\LocaleAction::class, 'delete']);

            // Prodejní měny (číselník cen a akčních cen; NE měnové účty z /settings/currencies)
            $g->get   ('/currencies',                    [\MyInvoice\Action\Eshop\CurrencyAction::class, 'list']);
            $g->post  ('/currencies',                    [\MyInvoice\Action\Eshop\CurrencyAction::class, 'create']);
            $g->get   ('/currencies/{id:[0-9]+}',        [\MyInvoice\Action\Eshop\CurrencyAction::class, 'get']);
            $g->put   ('/currencies/{id:[0-9]+}',        [\MyInvoice\Action\Eshop\CurrencyAction::class, 'update']);
            $g->delete('/currencies/{id:[0-9]+}',        [\MyInvoice\Action\Eshop\CurrencyAction::class, 'delete']);

            // Štítky
            $g->get   ('/tags',                          [\MyInvoice\Action\Eshop\StockTagAction::class, 'list']);
            $g->post  ('/tags',                          [\MyInvoice\Action\Eshop\StockTagAction::class, 'create']);
            $g->get   ('/tags/{id:[0-9]+}',              [\MyInvoice\Action\Eshop\StockTagAction::class, 'get']);
            $g->put   ('/tags/{id:[0-9]+}',              [\MyInvoice\Action\Eshop\StockTagAction::class, 'update']);
            $g->delete('/tags/{id:[0-9]+}',              [\MyInvoice\Action\Eshop\StockTagAction::class, 'delete']);

            // Poplatky
            $g->get   ('/fee-types',                     [\MyInvoice\Action\Eshop\FeeTypeAction::class, 'list']);
            $g->post  ('/fee-types',                     [\MyInvoice\Action\Eshop\FeeTypeAction::class, 'create']);
            $g->get   ('/fee-types/{id:[0-9]+}',         [\MyInvoice\Action\Eshop\FeeTypeAction::class, 'get']);
            $g->put   ('/fee-types/{id:[0-9]+}',         [\MyInvoice\Action\Eshop\FeeTypeAction::class, 'update']);
            $g->delete('/fee-types/{id:[0-9]+}',         [\MyInvoice\Action\Eshop\FeeTypeAction::class, 'delete']);

            // Balení (číselník nadřazených jednotek; převod drží karta) — issue #17
            $g->get   ('/packaging-units',               [\MyInvoice\Action\Eshop\PackagingUnitAction::class, 'list']);
            $g->post  ('/packaging-units',               [\MyInvoice\Action\Eshop\PackagingUnitAction::class, 'create']);
            $g->get   ('/packaging-units/{id:[0-9]+}',   [\MyInvoice\Action\Eshop\PackagingUnitAction::class, 'get']);
            $g->put   ('/packaging-units/{id:[0-9]+}',   [\MyInvoice\Action\Eshop\PackagingUnitAction::class, 'update']);
            $g->delete('/packaging-units/{id:[0-9]+}',   [\MyInvoice\Action\Eshop\PackagingUnitAction::class, 'delete']);

            // Cenové hladiny odběratelů (Bronze/Silver/Gold) — migrace 1833
            $g->get   ('/price-levels',                  [\MyInvoice\Action\Eshop\PriceLevelAction::class, 'list']);
            $g->post  ('/price-levels',                  [\MyInvoice\Action\Eshop\PriceLevelAction::class, 'create']);
            $g->get   ('/price-levels/{id:[0-9]+}',      [\MyInvoice\Action\Eshop\PriceLevelAction::class, 'get']);
            $g->put   ('/price-levels/{id:[0-9]+}',      [\MyInvoice\Action\Eshop\PriceLevelAction::class, 'update']);
            $g->delete('/price-levels/{id:[0-9]+}',      [\MyInvoice\Action\Eshop\PriceLevelAction::class, 'delete']);
            $g->get   ('/price-levels/{id:[0-9]+}/rules', [\MyInvoice\Action\Eshop\PriceLevelAction::class, 'rules']);
            $g->put   ('/price-levels/{id:[0-9]+}/rules', [\MyInvoice\Action\Eshop\PriceLevelAction::class, 'replaceRules']);

            // Parametry/atributy (+ enum options); specifické PŘED generickými.
            $g->get   ('/attributes',                    [\MyInvoice\Action\Eshop\AttributeAction::class, 'list']);
            $g->post  ('/attributes',                    [\MyInvoice\Action\Eshop\AttributeAction::class, 'create']);
            $g->get   ('/attributes/{id:[0-9]+}/options',[\MyInvoice\Action\Eshop\AttributeAction::class, 'listOptions']);
            $g->post  ('/attributes/{id:[0-9]+}/options',[\MyInvoice\Action\Eshop\AttributeAction::class, 'createOption']);
            $g->get   ('/attributes/{id:[0-9]+}',        [\MyInvoice\Action\Eshop\AttributeAction::class, 'get']);
            $g->put   ('/attributes/{id:[0-9]+}',        [\MyInvoice\Action\Eshop\AttributeAction::class, 'update']);
            $g->delete('/attributes/{id:[0-9]+}',        [\MyInvoice\Action\Eshop\AttributeAction::class, 'delete']);
            $g->put   ('/attribute-options/{oid:[0-9]+}',[\MyInvoice\Action\Eshop\AttributeAction::class, 'updateOption']);
            $g->delete('/attribute-options/{oid:[0-9]+}',[\MyInvoice\Action\Eshop\AttributeAction::class, 'deleteOption']);

            // Kategorie — strom (materialized path) + i18n; specifické PŘED generickými.
            $g->get   ('/categories',                    [\MyInvoice\Action\Eshop\CategoryAction::class, 'list']);
            $g->post  ('/categories',                    [\MyInvoice\Action\Eshop\CategoryAction::class, 'create']);
            $g->get   ('/categories/{id:[0-9]+}/i18n',   [\MyInvoice\Action\Eshop\CategoryAction::class, 'getI18n']);
            $g->put   ('/categories/{id:[0-9]+}/i18n',   [\MyInvoice\Action\Eshop\CategoryAction::class, 'putI18n']);
            $g->post  ('/categories/{id:[0-9]+}/move',   [\MyInvoice\Action\Eshop\CategoryAction::class, 'move']);
            $g->get   ('/categories/{id:[0-9]+}',        [\MyInvoice\Action\Eshop\CategoryAction::class, 'get']);
            $g->put   ('/categories/{id:[0-9]+}',        [\MyInvoice\Action\Eshop\CategoryAction::class, 'update']);
            $g->delete('/categories/{id:[0-9]+}',        [\MyInvoice\Action\Eshop\CategoryAction::class, 'delete']);
            $g->get   ('/categories/{id:[0-9]+}/dimensions', [\MyInvoice\Action\Accounting\DimensionDefaultsAction::class, 'getCategory']);
            $g->put   ('/categories/{id:[0-9]+}/dimensions', [\MyInvoice\Action\Accounting\DimensionDefaultsAction::class, 'saveCategory']);

            // Import zboží (XLS/CSV) — literální cesta PŘED generickými /products/{id}.
            $g->post  ('/products/import',                     [\MyInvoice\Action\Eshop\ProductImportAction::class, 'import']);
            $g->get   ('/product-masters',                     [\MyInvoice\Action\Eshop\ProductMasterAction::class, 'list']);
            $g->post  ('/product-masters',                     [\MyInvoice\Action\Eshop\ProductMasterAction::class, 'create']);
            $g->get   ('/product-masters/{id:[0-9]+}',         [\MyInvoice\Action\Eshop\ProductMasterAction::class, 'get']);
            $g->put   ('/product-masters/{id:[0-9]+}',         [\MyInvoice\Action\Eshop\ProductMasterAction::class, 'update']);
            $g->post  ('/product-masters/{id:[0-9]+}/{operation:archive|restore}', [\MyInvoice\Action\Eshop\ProductMasterAction::class, 'status']);
            $g->post  ('/product-masters/{id:[0-9]+}/variants', [\MyInvoice\Action\Eshop\ProductMasterAction::class, 'attach']);
            $g->put   ('/product-masters/{id:[0-9]+}/variants/{itemId:[0-9]+}', [\MyInvoice\Action\Eshop\ProductMasterAction::class, 'updateVariant']);
            $g->get   ('/product-masters/{id:[0-9]+}/variants/{itemId:[0-9]+}/detach-preview', [\MyInvoice\Action\Eshop\ProductMasterAction::class, 'detachPreview']);
            $g->post  ('/product-masters/{id:[0-9]+}/variants/{itemId:[0-9]+}/detach', [\MyInvoice\Action\Eshop\ProductMasterAction::class, 'detach']);
            $g->post  ('/product-masters/{id:[0-9]+}/content-transfer/preview', [\MyInvoice\Action\Eshop\ProductMasterAction::class, 'transferPreview']);
            $g->post  ('/product-masters/{id:[0-9]+}/content-transfer/apply', [\MyInvoice\Action\Eshop\ProductMasterAction::class, 'transferApply']);
            $g->get   ('/jobs',                                [\MyInvoice\Action\Eshop\CatalogJobAction::class, 'list']);
            $g->post  ('/jobs/prices-recompute',                [\MyInvoice\Action\Eshop\CatalogJobAction::class, 'prices']);
            $g->get   ('/jobs/{id:[0-9]+}',                     [\MyInvoice\Action\Eshop\CatalogJobAction::class, 'get']);
            $g->get   ('/jobs/{id:[0-9]+}/items',               [\MyInvoice\Action\Eshop\CatalogJobAction::class, 'items']);
            $g->post  ('/jobs/{id:[0-9]+}/{operation:retry|cancel}', [\MyInvoice\Action\Eshop\CatalogJobAction::class, 'change']);

            // Karta Zboží (agregát) + média; specifické PŘED generickými.
            $g->get   ('/products/{id:[0-9]+}/i18n',           [\MyInvoice\Action\Eshop\ProductCardAction::class, 'getI18n']);
            $g->get   ('/products/{id:[0-9]+}/relations',      [\MyInvoice\Action\Eshop\ProductRelationAction::class, 'get']);
            $g->put   ('/products/{id:[0-9]+}/relations',      [\MyInvoice\Action\Eshop\ProductRelationAction::class, 'put']);
            $g->put   ('/products/{id:[0-9]+}/editor',         [\MyInvoice\Action\Eshop\ProductCardAction::class, 'saveEditor']);
            $g->get   ('/products/{id:[0-9]+}/media',          [\MyInvoice\Action\Eshop\ProductMediaAction::class, 'list']);
            $g->post  ('/products/{id:[0-9]+}/media',          [\MyInvoice\Action\Eshop\ProductMediaAction::class, 'upload']);
            $g->put   ('/products/{id:[0-9]+}/media/reorder',  [\MyInvoice\Action\Eshop\ProductMediaAction::class, 'reorder']);
            // Cenotvorba + dodavatelé (F2)
            $g->get   ('/products/{id:[0-9]+}/prices',            [\MyInvoice\Action\Eshop\ProductPriceAction::class, 'get']);
            $g->put   ('/products/{id:[0-9]+}/prices',            [\MyInvoice\Action\Eshop\ProductPriceAction::class, 'put']);
            $g->patch ('/products/{id:[0-9]+}/prices',            [\MyInvoice\Action\Eshop\ProductPriceAction::class, 'put']);
            $g->delete('/products/{id:[0-9]+}/prices/{currency:[A-Za-z]{3}}', [\MyInvoice\Action\Eshop\ProductPriceAction::class, 'delete']);
            $g->post  ('/products/{id:[0-9]+}/prices/recompute',  [\MyInvoice\Action\Eshop\ProductPriceAction::class, 'recompute']);
            // Akční (promoční) ceny — dočasný override nad cenotvorbou (migrace 1328)
            $g->get   ('/products/{id:[0-9]+}/promo-prices',       [\MyInvoice\Action\Eshop\ProductPromoPriceAction::class, 'get']);
            $g->put   ('/products/{id:[0-9]+}/promo-prices',       [\MyInvoice\Action\Eshop\ProductPromoPriceAction::class, 'put']);
            $g->get   ('/products/{id:[0-9]+}/effective-price',    [\MyInvoice\Action\Eshop\ProductPromoPriceAction::class, 'effective']);
            $g->get   ('/products/{id:[0-9]+}/vendors',           [\MyInvoice\Action\Eshop\ProductVendorAction::class, 'get']);
            $g->put   ('/products/{id:[0-9]+}/vendors',           [\MyInvoice\Action\Eshop\ProductVendorAction::class, 'put']);
            $g->get   ('/products/{id:[0-9]+}',                [\MyInvoice\Action\Eshop\ProductCardAction::class, 'get']);
            $g->put   ('/products/{id:[0-9]+}',                [\MyInvoice\Action\Eshop\ProductCardAction::class, 'update']);

            // Média podle id přílohy (serve bajtů PŘED generickým /{mid}).
            $g->get   ('/media/{mid:[0-9]+}/file',       [\MyInvoice\Action\Eshop\ProductMediaAction::class, 'file']);
            $g->put   ('/media/{mid:[0-9]+}',            [\MyInvoice\Action\Eshop\ProductMediaAction::class, 'update']);
            $g->delete('/media/{mid:[0-9]+}',            [\MyInvoice\Action\Eshop\ProductMediaAction::class, 'delete']);
        });

        // Daňová evidence OSVČ (Epic DE) — vlastní top-level skupina (NE pod
        // /api/accounting, R1). READ-ONLY reporting: peněžní deník (kasová báze §7b)
        // a pohledávky/závazky (aging reuse CRM). GET = readonly+; klient DENY
        // (PermissionMiddleware). Specifické /export cesty PŘED generickými.
        $app->group('/api/tax-evidence', function ($g) {
            $g->get('/cash-journal',                 [\MyInvoice\Action\TaxEvidence\CashJournalAction::class, 'get']);
            $g->get('/cash-journal/export',          [\MyInvoice\Action\TaxEvidence\CashJournalAction::class, 'export']);
            $g->get('/cash-journal/openings',         [\MyInvoice\Action\TaxEvidence\CashJournalOpeningAction::class, 'get']);
            $g->post('/cash-journal/openings',        [\MyInvoice\Action\TaxEvidence\CashJournalOpeningAction::class, 'save']);
            $g->post('/cash-journal/openings/import', [\MyInvoice\Action\TaxEvidence\CashJournalOpeningAction::class, 'preview']);
            $g->get('/cash-journal/openings/{id:[0-9]+}/proof', [\MyInvoice\Action\TaxEvidence\CashJournalOpeningAction::class, 'proof']);
            // Poznámky k pohybům peněžního deníku (migrace 1993); přílohy přes document_links.
            $g->get   ('/cash-journal/notes/{source:cash|bank|invoice_payment|purchase_invoice|gopay|credit_note_offset}/{id:[0-9]+}',                     [\MyInvoice\Action\TaxEvidence\CashJournalNoteAction::class, 'list']);
            $g->post  ('/cash-journal/notes/{source:cash|bank|invoice_payment|purchase_invoice|gopay|credit_note_offset}/{id:[0-9]+}',                     [\MyInvoice\Action\TaxEvidence\CashJournalNoteAction::class, 'create']);
            $g->patch ('/cash-journal/notes/{source:cash|bank|invoice_payment|purchase_invoice|gopay|credit_note_offset}/{id:[0-9]+}/{noteId:[0-9]+}',     [\MyInvoice\Action\TaxEvidence\CashJournalNoteAction::class, 'update']);
            $g->delete('/cash-journal/notes/{source:cash|bank|invoice_payment|purchase_invoice|gopay|credit_note_offset}/{id:[0-9]+}/{noteId:[0-9]+}',     [\MyInvoice\Action\TaxEvidence\CashJournalNoteAction::class, 'delete']);
            $g->get('/closing/{year:[0-9]+}',        [\MyInvoice\Action\TaxEvidence\AnnualClosingAction::class, 'get']);
            $g->put('/closing/{year:[0-9]+}',        [\MyInvoice\Action\TaxEvidence\AnnualClosingAction::class, 'save']);
            $g->post('/closing/{year:[0-9]+}/finalize', [\MyInvoice\Action\TaxEvidence\AnnualClosingAction::class, 'finalize']);
            $g->post('/closing/{year:[0-9]+}/reopen', [\MyInvoice\Action\TaxEvidence\AnnualClosingAction::class, 'reopen']);
            $g->get('/receivables-payables',         [\MyInvoice\Action\TaxEvidence\ReceivablesPayablesAction::class, 'get']);
            $g->get('/receivables-payables/export',  [\MyInvoice\Action\TaxEvidence\ReceivablesPayablesAction::class, 'export']);
            // G2 (audit 2026-07) — ruční klasifikační override pohybu (migrace 1027).
            // Zápis = účetní|admin (route permission rules); GET/write obojí kryje CLIENT_DENY výše.
            $g->post  ('/classification',                                       [\MyInvoice\Action\TaxEvidence\MovementClassificationAction::class, 'create']);
            $g->delete('/classification/{source_type:bank|cash}/{source_id:[0-9]+}', [\MyInvoice\Action\TaxEvidence\MovementClassificationAction::class, 'delete']);
            // Pravidla bankovních pohybů v daňové evidenci (issue #140, migrace 1990).
            $g->get   ('/bank-rules',                 [\MyInvoice\Action\TaxEvidence\TaxEvidenceBankRuleAction::class, 'list']);
            $g->post  ('/bank-rules',                 [\MyInvoice\Action\TaxEvidence\TaxEvidenceBankRuleAction::class, 'create']);
            $g->post  ('/bank-rules/apply',           [\MyInvoice\Action\TaxEvidence\TaxEvidenceBankRuleAction::class, 'apply']);
            $g->put   ('/bank-rules/{id:[0-9]+}',     [\MyInvoice\Action\TaxEvidence\TaxEvidenceBankRuleAction::class, 'update']);
            $g->delete('/bank-rules/{id:[0-9]+}',     [\MyInvoice\Action\TaxEvidence\TaxEvidenceBankRuleAction::class, 'delete']);
            // G7 (audit 2026-07) — podklady pro přechodový můstek §7b→§24 ZDP (příloha č. 3).
            $g->get('/transition-report',            [\MyInvoice\Action\TaxEvidence\TransitionReportAction::class, 'get']);
            // Odhad daně z příjmů a pojistného OSVČ během roku (vrstva přiznání DPFO).
            $g->get('/tax-estimate',                 [\MyInvoice\Action\TaxEvidence\TaxEstimateAction::class, 'get']);
        });

        // Epic DP (issue #18) — přiznání k dani z příjmů (DPPO/DPFO). Nové routy,
        // staré /api/reports/income-tax* zůstávají (upstream kompatibilita).
        $app->group('/api/tax-return', function ($g) {
            $g->get('/{type}/{year:[0-9]+}',           [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'get']);
            $g->delete('/{type}/{year:[0-9]+}',        [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'deleteDraft']);
            $g->post('/{type}/{year:[0-9]+}/statement-pdf', [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'statementPdf']);
            $g->get('/{type}/{year:[0-9]+}/statement-pdf', [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'statementPdf']);
            $g->put('/{type}/{year:[0-9]+}/inputs',    [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'putInputs']);
            $g->post('/{type}/{year:[0-9]+}/finalize', [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'finalize']);
            $g->post('/{type}/{year:[0-9]+}/reopen',   [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'reopen']);
            // Ruční evidence daňových ztrát z let před MyÚčtem (karta Daňové ztráty přiznání).
            $g->put('/{type}/{year:[0-9]+}/losses/{origin:[0-9]+}',    [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'putOpeningLoss']);
            $g->delete('/{type}/{year:[0-9]+}/losses/{origin:[0-9]+}', [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'deleteOpeningLoss']);
            // E10 (audit 2026-07) — předfinalizační kontrolní checklist („závěrková kontrola").
            $g->get('/{type}/{year:[0-9]+}/prefinalize-check', [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'prefinalizeCheck']);
            $g->get('/{type}/{year:[0-9]+}/xml/preview', [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'previewXml']);
            $g->get('/{type}/{year:[0-9]+}/xml',       [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'xml']);
            // Pracovní PDF sestava přiznání (DPPO i DPFO), není podáním; data z téhož XML.
            $g->get('/{type}/{year:[0-9]+}/pdf',       [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'pdf']);
            // Featura A — rekonciliace proti PODANÉMU přiznání (upload EPO XML DPPDP9 od účetní).
            $g->post('/{type}/{year:[0-9]+}/reconcile', [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'reconcile']);
            // Převzetí podaného přiznání (EPO XML) do vstupů přiznání a evidence ztrát.
            $g->post('/{type}/{year:[0-9]+}/filed-import/preview', [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'filedImportPreview']);
            $g->post('/{type}/{year:[0-9]+}/filed-import', [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'filedImportApply']);
            $g->post('/{type}/{year:[0-9]+}/filed-import/cancel', [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'filedImportCancel']);
            $g->get('/{type}/{year:[0-9]+}/insurance/pdf', [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'insurancePdf']);
            // E11 (audit 2026-07): PDF Přehled OSVČ pro zdravotní pojišťovnu.
            $g->get('/{type}/{year:[0-9]+}/insurance/pdf/health', [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'healthPdf']);
            // DP v2 fáze 3 (issue #19): XML přehledu OSVČ pro ČSSZ (sociální pojištění).
            $g->get('/{type}/{year:[0-9]+}/insurance/xml/cssz', [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'csszXml']);
            $g->get('/{type}/{year:[0-9]+}/insurance', [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'insurance']);
            // E9 (audit 2026-07): předpisy záloh na daň a pojistné + párování s bankou.
            $g->get('/advances/upcoming',              [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'upcomingAdvances']);
            $g->get('/{type}/{year:[0-9]+}/advances',  [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'advanceSchedules']);
            $g->post('/{type}/{year:[0-9]+}/advances/generate', [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'generateAdvances']);
            $g->post('/{type}/{year:[0-9]+}/advances/match',    [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'matchAdvances']);
            // #42 — vygenerovat předpisy PRO tento rok (z draftu min. roku / z rozhodnutí FÚ).
            $g->post('/{type}/{year:[0-9]+}/advances/generate-period', [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'generateAdvancesForPeriod']);
            // #43 — rozhodnutí FÚ o výši záloh §174 (override) + ruční potvrzení úhrad.
            // Per-rok override (#43, /advances/override) odstraněn — nahrazen id-based
            // CRUD s rozsahem OD-DO (#46, /advances/overrides níže).
            // #46 — rozhodnutí FÚ s rozsahem OD-DO: id-based CRUD napříč roky (globální tabulka).
            $g->get('/{type}/{year:[0-9]+}/advances/overrides',                    [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'advanceOverrides']);
            $g->post('/{type}/{year:[0-9]+}/advances/overrides',                   [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'createAdvanceOverride']);
            $g->put('/{type}/{year:[0-9]+}/advances/overrides/{overrideId:[0-9]+}',    [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'updateAdvanceOverride']);
            $g->delete('/{type}/{year:[0-9]+}/advances/overrides/{overrideId:[0-9]+}', [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'deleteAdvanceOverrideEntry']);
            $g->post('/{type}/{year:[0-9]+}/advances/confirm-all', [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'confirmAllAdvances']);
            $g->post('/{type}/{year:[0-9]+}/advances/{scheduleId:[0-9]+}/amount',    [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'updateAdvanceAmount']);
            $g->post('/{type}/{year:[0-9]+}/advances/{scheduleId:[0-9]+}/confirm',   [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'confirmAdvance']);
            $g->post('/{type}/{year:[0-9]+}/advances/{scheduleId:[0-9]+}/unconfirm', [\MyInvoice\Action\Tax\Return\TaxReturnAction::class, 'unconfirmAdvance']);
        });

        // 404 fallback pro /api/*
        $app->any('/api/{path:.*}', function ($req, $res) {
            return \MyInvoice\Http\Json::error($res, 'not_found', 'Route not found', 404);
        });
    }
}
