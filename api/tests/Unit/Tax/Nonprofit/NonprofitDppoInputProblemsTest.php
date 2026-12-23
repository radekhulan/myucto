<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoInputProblems;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use PHPUnit\Framework\TestCase;

final class NonprofitDppoInputProblemsTest extends TestCase
{
    private const PROFILE = ['kind' => 'narrow_vpp', 'entity_type' => 'association', 'main_activity_nonbusiness' => true,
        'evidence' => 'Syntetický doklad', 'legal_basis' => 'Syntetický základ'];

    /** Chybu, kterou vstupy nezpůsobily, nesmí zakrýt dřív vynechaný vstup: vede uživatele na jinou opravu. */
    public function testForeignErrorIsNotMaskedByDroppedInput(): void
    {
        $this->expectExceptionObject($foreign = new TaxReturnException('statement_result_pending_approval_unresolved', 'Cizí chyba', 422));
        NonprofitDppoInputProblems::run(['nonprofit' => ['reduction_kc' => 100]], static function (NonprofitDppoInputProblems $p) use ($foreign): array {
            throw $p->any() ? $foreign : new TaxReturnException('nonprofit_dppo_reduction_exceeded', 'Limit', 422);
        });
    }

    public function testReductionMeasuredAfterInvalidLossIsRestored(): void
    {
        [$used, $invalid] = NonprofitDppoInputProblems::run(['loss_carryforward' => 50, 'nonprofit' => ['reduction_kc' => 50]],
            static function (NonprofitDppoInputProblems $p): array {
                $inputs = $p->inputs();
                if ($inputs['nonprofit']['reduction_kc'] > 80 - $inputs['loss_carryforward']) throw new TaxReturnException('nonprofit_dppo_reduction_exceeded', 'Limit', 422);
                if ($inputs['loss_carryforward'] > 0) throw new TaxReturnException('loss_allocation_insufficient', 'Ztráta', 409);
                return $inputs;
            });
        self::assertSame([50, ['loss_carryforward']], [$used['nonprofit']['reduction_kc'], array_column($invalid, 'kind')]);
    }

    /** Vada evidence ani nepodporované období neobviní uložený odečet a mají každé svůj důvod. */
    public function testAppendixFailureKeepsDeduction(): void
    {
        foreach (['loss_appendix_period_proof_required' => 'loss_register', 'loss_allocation_period_unsupported' => 'loss_period'] as $code => $kind) {
            [$used, $invalid] = NonprofitDppoInputProblems::run(['loss_carryforward' => 50], static function (NonprofitDppoInputProblems $p) use ($code): array {
                self::assertTrue($p->lossAppendixFailed(new TaxReturnException($code, 'Syntetický důvod', 422)));
                return $p->inputs();
            });
            self::assertSame([50, $kind, $code, null], [$used['loss_carryforward'], $invalid[0]['kind'], $invalid[0]['code'], $invalid[0]['removal']]);
        }
    }

    /** Chyba evidence ztrát odečet nikdy nevynechá, ani když ji výpočet přílohy nezachytí. */
    public function testLossRegisterErrorNeverDropsDeduction(): void
    {
        try {
            NonprofitDppoInputProblems::run(['loss_carryforward' => 50], static function (NonprofitDppoInputProblems $p): array {
                if ($p->inputs()['loss_carryforward'] > 0) throw new TaxReturnException('loss_appendix_period_proof_required', 'Syntetický důvod', 422);
                return $p->inputs();
            });
            self::fail('Vadná evidence nesmí vynechat uložený odečet.');
        } catch (TaxReturnException $e) {
            self::assertSame('loss_appendix_period_proof_required', $e->errorCode);
        }
    }

    /** Při vadné příloze ztrát nejde odečet zvýšit ani nově uplatnit výjimkou § 34 odst. 3; beze změny a snížit ano. */
    public function testDeductionCannotGrowWhileAppendixIsUnavailable(): void
    {
        $state = static fn (array $inputs): NonprofitDppoInputProblems => NonprofitDppoInputProblems::run($inputs, static function (NonprofitDppoInputProblems $p): array {
            $p->lossAppendixFailed(new TaxReturnException('loss_appendix_period_proof_required', 'Syntetický důvod', 422));
            return $p->inputs();
        })[2];
        $before = $state(['loss_carryforward' => 50]);
        self::assertNull($state(['loss_carryforward' => 50, 'notes' => 'x'])->firstNewAgainst($before));
        self::assertNull($state(['loss_carryforward' => 20])->firstNewAgainst($before));
        self::assertNull($state(['loss_exception_34_3' => 'university'])->firstNewAgainst($before));
        self::assertNotNull($state(['loss_carryforward' => 60])->firstNewAgainst($before));
        self::assertNotNull($state(['loss_carryforward' => 50, 'loss_exception_34_3' => 'university'])->firstNewAgainst($before));
    }

    /** Dvě obsahově stejné neplatné úpravy: odstranění jedné nechá druhou a třetí stejná je nová. */
    public function testIdenticalAdjustmentsAreCountedSeparately(): void
    {
        $bad = ['kind' => 'expense_addback', 'amount_cents' => 100];
        [$two, $invalid] = $this->problems([$bad, $bad]);
        self::assertCount(1, $invalid[0]['removal']['nonprofit']['adjustments']);
        [$one] = $this->problems([$bad]);
        [$three] = $this->problems([$bad, $bad, $bad]);
        self::assertNull($one->firstNewAgainst($two));
        self::assertNotNull($three->firstNewAgainst($two));
    }

    /** Neplatné úpravy se najdou kdekoli v seznamu, odstranění jedné nechá ostatní a počet ověření neroste kvadraticky. */
    public function testInvalidAdjustmentsAreFoundAnywhereWithFewChecks(): void
    {
        $items = array_map(static fn (int $i): array => ['amount_cents' => $i, 'bad' => in_array($i, [0, 57, 58, 199], true)], range(0, 199));
        $calls = 0;
        [$used, $invalid] = NonprofitDppoInputProblems::run(['nonprofit' => ['adjustments' => $items]], static function (NonprofitDppoInputProblems $p) use (&$calls): array {
            return $p->usable(['result' => ['rows' => []]], self::PROFILE, static function (array $list) use (&$calls): array {
                $calls++;
                if (in_array(true, array_column($list, 'bad'), true)) throw new TaxReturnException('nonprofit_dppo_adjustment_invalid', 'Neplatná úprava', 422);
                return $list;
            });
        });
        self::assertSame(['0', '57', '58', '199'], array_column($invalid, 'id'));
        self::assertCount(196, $used['nonprofit']['adjustments']);
        self::assertSame(array_values(array_diff_key($items, [57 => 1])), $invalid[1]['removal']['nonprofit']['adjustments']);
        self::assertLessThan(50, $calls);
    }

    public function testDonationsAndManualItemsAreReportedTogether(): void
    {
        [$used, $invalid] = NonprofitDppoInputProblems::run(['donations' => 5000, 'manual_increase_items' => [['amount' => 1]], 'nonprofit' => ['reduction_kc' => 10]],
            static fn (NonprofitDppoInputProblems $p): array => $p->usable(['result' => ['rows' => []]], self::PROFILE, static fn (array $l): array => $l));
        self::assertSame(['manual_items', 'donations'], array_column($invalid, 'kind'));
        self::assertSame([0, [], 10], [$used['donations'], $used['manual_increase_items'], $used['nonprofit']['reduction_kc']]);
    }

    /** @param list<array<string,mixed>> $adjustments @return array{0:NonprofitDppoInputProblems,1:list<array<string,mixed>>} */
    private function problems(array $adjustments): array
    {
        [, $invalid, $problems] = NonprofitDppoInputProblems::run(['nonprofit' => ['adjustments' => $adjustments]], static function (NonprofitDppoInputProblems $p): array {
            return $p->usable(['result' => ['rows' => []]], self::PROFILE, static function (array $items): array {
                if ($items !== []) throw new TaxReturnException('nonprofit_dppo_adjustment_invalid', 'Neplatná úprava', 422);
                return [];
            });
        });
        return [$problems, $invalid];
    }
}
