<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

/** Rozhodnutí uloženého posouzení se změněnými poli vybraných nákladů a bez vybraných vazeb čerpání. */
final readonly class J6CorrectedDecisionProvider implements J6AssessmentDecisionProvider
{
    /**
     * @param array<string,array<string,mixed>> $changes id řádku => změněná pole rozhodnutí
     * @param array<string,true> $unlinked náklady, na které se čerpání nepočítá
     */
    public function __construct(private J6AssessmentDecisionProvider $stored, private array $changes, private array $unlinked) {}

    public function context(): J6DecisionContext { return $this->stored->context(); }

    public function header(): array { return $this->stored->header(); }

    public function decisionPages(int $limit = 500): iterable
    {
        foreach ($this->stored->decisionPages($limit) as $page) {
            foreach ($page as &$record) {
                $record['payload'] = ($this->changes[$record['source_id']] ?? []) + $record['payload'];
            }
            unset($record);
            yield $page;
        }
    }

    public function activityPages(int $limit = 500): iterable { yield from $this->stored->activityPages($limit); }

    public function fundingPoolPages(int $limit = 500): iterable { yield from $this->stored->fundingPoolPages($limit); }

    public function fundingMemberPages(int $limit = 500): iterable { yield from $this->stored->fundingMemberPages($limit); }

    public function fundingLinkPages(int $limit = 500): iterable
    {
        foreach ($this->stored->fundingLinkPages($limit) as $page) {
            $page = array_values(array_filter($page, fn (array $link): bool => !isset($this->unlinked[$link['cost_id']])));
            if ($page !== []) yield $page;
        }
    }
}
