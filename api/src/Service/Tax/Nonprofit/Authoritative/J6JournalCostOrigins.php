<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Allocation\JointAllocationException;
use MyInvoice\Service\Accounting\Funding\CostCorrections;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;

/** Původ nákladových řádků z vazeb deníku ({@see CostCorrections}). */
final readonly class J6JournalCostOrigins implements J6CostOrigins
{
    /**
     * @param array{id:int|string,ends_on:string} $period
     * @param bool $lock zamykající čtení (potvrzení); náhled čte bez zámků
     */
    public function __construct(private Connection $db, private int $supplier, private array $period, private bool $lock) {}

    public function of(array $lineIds): array
    {
        return $this->read($lineIds, static fn (CostCorrections $corrections, int $line): array => ['document' => $corrections->of($line)['group'],
            'linked' => $corrections->linked($line), 'earlier' => $corrections->earlier($line), 'offset' => $corrections->offset($line)]);
    }

    public function costs(array $lineIds): array
    {
        return $this->read($lineIds, static fn (CostCorrections $corrections, int $line): array => $corrections->documentCosts($line));
    }

    /**
     * @template T
     * @param list<int> $lineIds
     * @param callable(CostCorrections,int):T $fact
     * @return array<int,T>
     */
    private function read(array $lineIds, callable $fact): array
    {
        if ($lineIds === []) return [];
        try {
            $corrections = CostCorrections::forLines($this->db, $this->supplier, $lineIds, $this->period, $this->lock);
            $out = [];
            foreach ($lineIds as $line) $out[$line] = $fact($corrections, $line);

            return $out;
        } catch (JointAllocationException $e) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_joint_changed', $e->getMessage(), 409, previous: $e);
        } catch (PostingException $e) {
            throw new NonprofitTaxAssessmentException($e->errorCode, $e->getMessage(), $e->httpStatus, previous: $e);
        }
    }
}
