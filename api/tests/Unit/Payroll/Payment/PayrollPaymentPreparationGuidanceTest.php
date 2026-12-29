<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Payment;

use MyInvoice\Service\Payroll\Payment\PayrollNetWageLiabilityMaterializer;
use MyInvoice\Service\Payroll\Payment\PayrollPaymentPreparationException;
use MyInvoice\Service\Payroll\Run\PayrollRunSnapshotFixableException;
use PHPUnit\Framework\TestCase;

final class PayrollPaymentPreparationGuidanceTest extends TestCase
{
    public function testUnapprovedRevisionKeepsReasonAndLeadsToRuns(): void
    {
        $exception = $this->failure('assertRevisionContext', [['revision_status' => 'draft']]);
        $issue = PayrollPaymentPreparationException::issue('net_wage', $exception);
        self::assertSame('net_wage', $issue['liability_kind']);
        self::assertSame('revision_not_approved', $issue['reason']);
        self::assertSame('/payroll/runs', $issue['remediation_path']);
    }

    public function testFrozenAccountValidityFailureKeepsEmployeeAndExplainsNewRevision(): void
    {
        $exception = $this->failure('verifiedAccounts', [[[
            'id' => 8,
            'bank_account_hash' => str_repeat('a', 64),
            'effective_from' => '2026-09-01',
            'effective_to' => null,
        ]], '2026-08-15', 42]);
        $issue = PayrollPaymentPreparationException::issue('net_wage', $exception);
        self::assertSame('person_account_not_effective', $issue['reason']);
        self::assertSame('/payroll/people?person=42&panel=accounts', $issue['remediation_path']);
        self::assertStringContainsString('opravnou revizi', $issue['message']);
    }

    public function testInstitutionAccountFailureDoesNotLoseItsDetailedCause(): void
    {
        $exception = new PayrollPaymentPreparationException('institution_account_ambiguous', 'Byly nalezeny dva ověřené účty. Ukončete platnost nepoužívaného účtu.');
        $issue = PayrollPaymentPreparationException::issue('health_insurance', $exception);
        self::assertSame('institution_account_ambiguous', $issue['reason']);
        self::assertSame($exception->getMessage(), $issue['message']);
        self::assertSame('/payroll/settings?tab=institutions', $issue['remediation_path']);
    }

    public function testIntegrityFailureIsNotMisdiagnosedAsMissingInstitutionAccount(): void
    {
        $exception = new \DomainException('snapshot_hash_mismatch');
        $issue = PayrollPaymentPreparationException::issue('health_insurance', $exception);
        self::assertSame('support_required', $issue['reason']);
        self::assertSame('/admin/support', $issue['remediation_path']);
        self::assertStringNotContainsString('snapshot_hash_mismatch', $issue['message']);
        self::assertSame('snapshot_hash_mismatch', $issue['technical_detail']);
    }

    /**
     * Každá příčina, kterou materializátory hlásí jako opravitelnou, musí mít
     * vlastní text a místo opravy; pád na správce znamená chybějící mapování.
     */
    public function testEveryReportedReasonHasItsOwnRemediation(): void
    {
        $reasons = [];
        foreach (glob(dirname(__DIR__, 4) . '/src/Service/Payroll/Payment/Payroll*LiabilityMaterializer.php') ?: [] as $file) {
            preg_match_all("/new PayrollPaymentPreparationException\(\s*'([a-z_]+)'/", (string) file_get_contents($file), $found);
            $reasons = [...$reasons, ...$found[1]];
        }
        $reasons = array_values(array_unique($reasons));
        self::assertContains('payout_rule_missing', $reasons);
        self::assertContains('accident_rate_missing', $reasons);
        foreach ($reasons as $reason) {
            $issue = PayrollPaymentPreparationException::issue(
                'net_wage',
                new PayrollPaymentPreparationException($reason, 'Popis příčiny.', 42, '/payroll/enforcement?case=7'),
            );
            self::assertSame($reason, $issue['reason']);
            self::assertNotSame('contact_support', $issue['remediation_action'], $reason);
            self::assertNull($issue['technical_detail'], $reason);
        }
    }

    public function testMissingAccidentRateLeadsToTheRate(): void
    {
        $issue = PayrollPaymentPreparationException::issue('accident_insurance', new PayrollPaymentPreparationException(
            'accident_rate_missing',
            'Pro čtvrtletí není uložena sazba zákonného pojištění.',
        ));
        self::assertSame('/payroll/settings?tab=institutions#payroll-accident-insurance-rate', $issue['remediation_path']);
        self::assertStringContainsString('sazba zákonného pojištění', $issue['message']);
    }

    public function testMissingPayoutRulesLeadToAllAffectedPeople(): void
    {
        $issue = PayrollPaymentPreparationException::issue('net_wage', new PayrollPaymentPreparationException(
            'payout_rule_missing',
            'Dvě osoby nemají výplatní pravidlo.',
            remediationPath: '/payroll/people?filter=run_finding&finding=payout_rule_missing',
        ));
        self::assertSame('open_people', $issue['remediation_action']);
        self::assertSame('/payroll/people?filter=run_finding&finding=payout_rule_missing', $issue['remediation_path']);
    }

    public function testFixableSnapshotFailureKeepsItsOwnRemediation(): void
    {
        $issue = PayrollPaymentPreparationException::issue('income_tax', new PayrollRunSnapshotFixableException(
            'office_missing',
            'Doplňte účtárnu.',
            '/payroll/settings?tab=employer',
        ));
        self::assertSame('office_missing', $issue['reason']);
        self::assertSame('Doplňte účtárnu.', $issue['message']);
        self::assertSame('/payroll/settings?tab=employer', $issue['remediation_path']);
    }

    private function failure(string $method, array $arguments): \DomainException
    {
        $class = new \ReflectionClass(PayrollNetWageLiabilityMaterializer::class);
        try {
            $class->getMethod($method)->invokeArgs($class->newInstanceWithoutConstructor(), $arguments);
            self::fail('Invalid payment source was accepted.');
        } catch (\DomainException $exception) {
            return $exception;
        }
    }
}
