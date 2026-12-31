<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Architecture;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Limit počtu položek na serveru musí znát i obrazovka, která seznam posílá.
 *
 * Bez toho hromadná akce funguje na testovací firmě a u velké skončí odmítnutím celé
 * dávky, ze kterého obrazovka nenabízí cestu dál. Každý limit má proto buď odkaz na
 * velikost dávky ve webu (nesmí být větší než limit), nebo důvod, proč k jeho
 * překročení z obrazovky nedojde.
 */
final class PayrollBatchLimitContractTest extends TestCase
{
    /** Místo na serveru => soubory webu a výraz, jehož první skupina je velikost dávky. */
    private const WEB = [
        'Action/Payroll/PayrollAnnualSettlementAction.php self::BULK_MAX_IDS' => [
            ['pages/payroll/PayrollAnnualSettlement.vue', 'BULK_REQUEST_CHUNK = ([\d_]+)'],
        ],
        'Action/Payroll/PayrollEnforcementBulkActivationAction.php self::MAX_ITEMS' => [
            ['components/payroll/EnforcementBulkActivationPanel.vue', 'ACTIVATE_CHUNK = ([\d_]+)'],
        ],
        'Repository/Payroll/PayrollInputRepository.php self::APPROVE_BATCH_MAX' => [
            ['pages/payroll/PayrollComponents.vue', 'ids\.slice\(index, index \+ ([\d_]+)\)'],
            ['pages/payroll/PayrollQuickInputs.vue', 'RECURRING_APPROVE_CHUNK = ([\d_]+)'],
        ],
        'Service/Payroll/Absence/AutomaticLeaveEntitlementService.php self::MAX_LIMIT' => [
            ['pages/payroll/AbsenceManagement.vue', 'leaveCandidatePageSize = ([\d_]+)'],
        ],
        'Service/Payroll/Absence/AverageEarningBatchService.php self::MAX_LIMIT' => [
            ['pages/payroll/AbsenceManagement.vue', 'averageCandidatePageSize = ([\d_]+)'],
        ],
        'Service/Payroll/Absence/PayrollLeaveCarryoverService.php self::MAX_BATCH' => [
            ['pages/payroll/PayrollLeaveCarryoverCard.vue', 'CARRYOVER_CHUNK = ([\d_]+)'],
        ],
        'Service/Payroll/Absence/ProbableEarningBulkService.php self::MAX_EMPLOYMENTS' => [
            ['pages/payroll/AbsenceManagement.vue', 'averageCandidatePageSize = ([\d_]+)'],
        ],
        'Service/Payroll/Component/PayrollQuickInputValidator.php 500' => [
            ['pages/payroll/PayrollQuickInputs.vue', 'SAVE_CHUNK = ([\d_]+)'],
        ],
        'Service/Payroll/Import/Agreement/AgreementImportService.php self::MAX_PERSONS_PER_REQUEST' => [
            ['components/payroll/imports/AgreementImportPanel.vue', '\bCHUNK = ([\d_]+)'],
        ],
        'Service/Payroll/Import/Attendance/AttendanceImportService.php self::MAX_PERSONS_PER_REQUEST' => [
            ['components/payroll/imports/AttendanceImportPanel.vue', 'PERSONS_PER_REQUEST = ([\d_]+)'],
        ],
        'Service/Payroll/Import/ImportFiles.php self::MAX_FILES' => [
            ['components/payroll/imports/importHelpers.ts', 'IMPORT_MAX_FILES = ([\d_]+)'],
        ],
        'Service/Payroll/Payment/PayrollPaymentBatchBuilder.php self::MAX_LIABILITIES' => [
            ['pages/payroll/PayrollPayments.vue', 'BATCH_MAX_ITEMS = ([\d_]+)'],
        ],
        'Service/Payroll/PayrollTaxpayerDeclarationPdf.php self::MAX_CHILDREN' => [
            ['components/payroll/PayrollTaxpayerDeclarationDialog.vue', 'MAX_CHILDREN = ([\d_]+)'],
        ],
        'Service/Payroll/PayrollTaxpayerDeclarationRequest.php self::MAX_EMPLOYEES' => [
            ['api/payrollTaxpayerDeclarations.ts', 'MAX_DECLARATION_PEOPLE = ([\d_]+)'],
        ],
        'Service/Payroll/Submission/PayrollSubmissionQueueService.php self::MAX_BATCH_SIZE' => [
            ['api/payroll.ts', 'PAYROLL_QUEUE_BATCH_SIZE = ([\d_]+)'],
        ],
        'Service/Payroll/Submission/Registration/PayrollRegistrationA1BatchService.php self::MAX_BATCH' => [
            ['pages/payroll/usePayrollRegistrationBatch.ts', 'MAX_BATCH = ([\d_]+)'],
        ],
        'Service/Payroll/Submission/Registration/PayrollRegistrationA1DefaultsService.php self::MAX_BATCH' => [
            ['pages/payroll/usePayrollRegistrationBatch.ts', 'MAX_BATCH = ([\d_]+)'],
        ],
        'Service/Payroll/Submission/Registration/PayrollRegistrationCompletionService.php self::MAX_BATCH' => [
            ['pages/payroll/usePayrollRegistrationBatch.ts', 'MAX_BATCH = ([\d_]+)'],
        ],
        'Service/Payroll/Time/PayrollTimeService.php self::BATCH_MAX_CELLS' => [
            ['pages/payroll/TimeAttendance.vue', 'GRID_BATCH_MAX = ([\d_]+)'],
        ],
    ];

    private const FROM_SERVER = 'Velikost dávky i pokračování určuje server.';
    private const ONE_RECORD = 'Seznam patří k jednomu záznamu, s počtem zaměstnanců neroste.';
    private const FILE = 'Limit nahraného souboru; hlásí se před zápisem a soubor jde rozdělit.';
    private const DOCUMENT = 'Pojistka obsahu jednoho dokumentu, ne vstup z obrazovky.';
    private const HEADROOM = 'Strop je nad počtem vztahů, který obrazovka načte najednou; chyba říká povolený počet.';

    /** Limity bez dávky ve webu, s důvodem. */
    private const REASONS = [
        'Action/Payroll/PayrollAnnualSettlementAction.php 100' => self::ONE_RECORD,
        'Action/Payroll/PayrollHealthNotificationAction.php 1000' => 'Výběr je za jeden měsíc a jednu pojišťovnu; bez výběru se bere vše.',
        'Action/Payroll/PayrollJmhzExternalSubmissionAction.php 24' => 'Počet měsíců, ne lidí.',
        'Repository/Payroll/PayrollAbsenceRepository.php self::BATCH_LIMIT' => 'Náhled hlásí překročení předem a filtr jde zúžit.',
        'Repository/Payroll/PayrollInputFilter.php self::LIST_MAX_ITEMS' => 'Hodnoty jednoho filtru, ne vybrané záznamy.',
        'Service/Payroll/Absence/PayrollCompensationRecalculationService.php 12' => 'Počet měsíců, ne lidí.',
        'Service/Payroll/AnnualSettlement/AnnualSettlementClaimsService.php self::MAX_DEDUCTIONS' => self::ONE_RECORD,
        'Service/Payroll/Component/PayrollFoodServiceTipService.php self::MAX_ALLOCATIONS' => self::HEADROOM,
        'Service/Payroll/Component/PayrollInputTabularParser.php self::MAX_COLUMNS' => self::FILE,
        'Service/Payroll/Component/PayrollQuickInputValidator.php 200' => self::ONE_RECORD,
        'Service/Payroll/Deadline/PayrollDeadlineChecklistBulkService.php self::IDS_MAX' => self::FROM_SERVER,
        'Service/Payroll/Document/AnnualTaxCertificateDocumentData.php 20' => self::DOCUMENT,
        'Service/Payroll/Document/PayrollSheetDocumentData.php 20' => self::DOCUMENT,
        'Service/Payroll/Document/PayrollSheetDocumentData.php 200' => self::DOCUMENT,
        'Service/Payroll/Document/PayslipDocumentData.php self::MAX_LINES' => self::DOCUMENT,
        'Service/Payroll/Garnishment/Xmlzam/XmlzamCooperationFlowService.php 24' => 'Počet měsíců, ne lidí.',
        'Service/Payroll/Import/Attendance/AttendancePamicaExport.php self::MAX_ITEMS' => self::FILE,
        'Service/Payroll/Import/Attendance/AttendanceProfileComponents.php self::MAX_COMPONENTS' => self::ONE_RECORD,
        'Service/Payroll/Import/Attendance/AttendanceRules.php self::MAX_RULES' => self::ONE_RECORD,
        'Service/Payroll/Import/Attendance/AttendanceWorkbookReader.php self::MAX_SHEETS' => self::FILE,
        'Service/Payroll/Net/PayrollPayoutRuleDefaultsService.php self::BULK_LIMIT' => 'Náhled vrací nejvýše tolik osob a obrazovka píše, že je seznam zkrácený.',
        'Service/Payroll/PayrollEmploymentBulkClosure.php self::MAX_ITEMS' => 'Limit posílá náhled v max_items a dialog nad něj nepustí.',
        'Service/Payroll/PayrollEmploymentTermsBulkEdit.php self::MAX_EMPLOYMENTS' => self::HEADROOM,
        'Service/Payroll/PayrollEmploymentWorkplaceBulkFill.php self::MAX_EMPLOYMENTS' => self::HEADROOM,
        'Service/Payroll/PayrollHealthInsurerBulkAssignment.php self::MAX_ASSIGNMENTS' => self::HEADROOM,
        'Service/Payroll/PayrollOpeningBalanceService.php 11' => 'Počet měsíců, ne lidí.',
        'Service/Payroll/PayrollStatutoryEvidenceBulkDefaults.php self::MAX_EMPLOYEES' => self::HEADROOM,
        'Service/Payroll/PayrollTaxDeclarationBulkSign.php self::MAX_EMPLOYEES' => self::HEADROOM,
        'Service/Payroll/PayrollTaxDeclarationSignatureDates.php self::BATCH_SIZE' => self::FROM_SERVER,
        'Service/Payroll/Run/PayrollRunEmploymentRepairService.php 500' => self::ONE_RECORD,
        'Service/Payroll/Run/PayrollRunValidationOverrideService.php self::BULK_LIMIT' => self::HEADROOM,
        'Service/Payroll/Run/PayrollWarningSuppressionService.php self::BULK_LIMIT' => self::HEADROOM,
        'Service/Payroll/Time/PayrollTimeService.php 31' => 'Počet dnů, ne lidí.',
        'Service/Payroll/Travel/BusinessTripValidator.php self::MAX_ITEMS' => self::ONE_RECORD,
    ];

    public function testEveryListLimitIsKnownToTheScreenOrExplained(): void
    {
        $limits = array_keys(self::limits());
        self::assertGreaterThan(40, count($limits), 'Hledání limitů nic nenašlo, test by nehlídal nic.');
        $known = array_keys(self::WEB + self::REASONS);

        self::assertSame([], array_values(array_diff($limits, $known)), 'Nový limit počtu položek: doplňte dávku ve webu, nebo důvod.');
        self::assertSame([], array_values(array_diff($known, $limits)), 'Limit už v kódu není, smažte ho i tady.');
    }

    public function testWebBatchNeverExceedsTheServerLimit(): void
    {
        $limits = self::limits();
        $web = dirname(__DIR__, 3) . '/web/src/';
        foreach (self::WEB as $key => $places) {
            foreach ($places as [$file, $pattern]) {
                self::assertSame(
                    1,
                    preg_match('~' . $pattern . '~', (string) file_get_contents($web . $file), $match),
                    "{$file}: velikost dávky k limitu {$key} nenalezena.",
                );
                $size = (int) str_replace('_', '', $match[1]);
                self::assertGreaterThan(0, $size);
                self::assertLessThanOrEqual($limits[$key], $size, "{$file} posílá víc položek, než přijme {$key}.");
            }
        }
    }

    /** @return array<string,int> */
    private static function limits(): array
    {
        $src = dirname(__DIR__, 2) . '/src/';
        $limits = [];
        foreach (['Action', 'Repository', 'Service'] as $layer) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$src}{$layer}/Payroll", FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $code = (string) file_get_contents((string) $file);
                preg_match_all('~if \((?:(?!\{\s*\n).)*?count\(\$\w+\) > (self::\w+|\d[\d_]+)(?:(?!\{\s*\n).)*\)\s*\{\s*(?:throw|return )~s', $code, $matches);
                foreach ($matches[1] as $limit) {
                    $value = $limit;
                    if (str_starts_with($limit, 'self::')) {
                        self::assertSame(1, preg_match('~const (?:int )?' . substr($limit, 6) . ' = ([\d_]+);~', $code, $constant), "{$file}: {$limit}");
                        $value = $constant[1];
                    }
                    $limits[str_replace([$src, '\\'], ['', '/'], (string) $file) . ' ' . $limit] = (int) str_replace('_', '', $value);
                }
            }
        }
        ksort($limits);

        return $limits;
    }
}
