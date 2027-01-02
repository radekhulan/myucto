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
        return $this->read($lineIds, static function (CostCorrections $corrections) use ($lineIds): array {
            $out = [];
            foreach ($lineIds as $line) {
                $out[$line] = ['document' => $corrections->of($line)['group'], 'linked' => $corrections->linked($line),
                    'earlier' => $corrections->earlier($line), 'offset' => $corrections->offset($line)];
            }

            return $out;
        });
    }

    public function misplaced(array $lineIds): array
    {
        return $this->read($lineIds, static fn (CostCorrections $corrections): array => $corrections->misplaced($lineIds));
    }

    /** @param list<int> $lineIds @param callable(CostCorrections):array $facts */
    private function read(array $lineIds, callable $facts): array
    {
        if ($lineIds === []) return [];
        try {
            return $facts(CostCorrections::forLines($this->db, $this->supplier, $lineIds, $this->period, $this->lock));
        } catch (JointAllocationException $e) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_joint_changed', $e->getMessage(), 409, previous: $e);
        } catch (PostingException $e) {
            throw new NonprofitTaxAssessmentException($e->errorCode, $e->getMessage(), $e->httpStatus, previous: $e);
        }
    }
}
