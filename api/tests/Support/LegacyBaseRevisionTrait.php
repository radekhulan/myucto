<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\NonprofitTaxAssessmentRepository;
use MyInvoice\Repository\NonprofitTaxSourceRepository;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxCalculator;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules;
use Psr\Container\ContainerInterface;

/**
 * Legacy (JSON) revize J6 potvrzená podle pravidel čtečky BASE: stejný snímek, výsledek a otisk požadavku,
 * jaký ukládalo potvrzení před zavedením verzí pravidel (NonprofitTaxAssessmentService::confirm).
 */
trait LegacyBaseRevisionTrait
{
    /** @param callable(array<string,mixed>):array<string,mixed> $decide rozhodnutí pro zdrojový řádek snímku */
    private function appendLegacyBaseRevision(ContainerInterface $container, int $supplier, int $period, int $actor,
        int $activityKind, callable $decide, string $key): array
    {
        $db = $container->get(Connection::class);
        $snapshot = $container->get(NonprofitTaxSourceRepository::class)->snapshot($supplier, $period, false, J6SourceRules::BASE);
        $assessment = ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy'],
            'activities' => [$activityKind => ['evidence' => 'Syntetická činnost']], 'decisions' => [], 'funding' => []];
        foreach ($snapshot['sources'] as $source) $assessment['decisions'][$source['id']] = $decide($source);
        $result = NonprofitTaxCalculator::forConnection($db)->calculate($snapshot, $assessment);
        $reason = 'Syntetické potvrzení podle dřívějších pravidel';
        $request = NonprofitTaxRules::hash(['action' => 'confirm', 'period_id' => $period, 'assessment' => $assessment,
            'input_hash' => $snapshot['input_hash'], 'reason' => $reason, 'actor' => $actor, 'expected_assessment_id' => null]);
        return $container->get(NonprofitTaxAssessmentRepository::class)->append($supplier, $period, null, 'confirmed',
            $reason, $key, $request, $snapshot, $assessment, $result, $actor);
    }
}
