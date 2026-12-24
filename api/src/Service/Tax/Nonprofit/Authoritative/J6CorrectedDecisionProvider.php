<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

/** Uložené zadání posouzení se změnami {@see J6Correction}, ostatní podklady beze změny. */
final readonly class J6CorrectedDecisionProvider implements J6AssessmentDecisionProvider
{
    public function __construct(private J6AssessmentDecisionProvider $stored, private J6CorrectedSourceProvider $sources, private J6Correction $correction) {}

    public function context(): J6DecisionContext
    {
        $stored = $this->stored->context();

        return new J6DecisionContext($stored->supplierId, $stored->periodId, $stored->mode, $this->sources->inputHash(), $stored->draftId, $stored->draftRevision,
            $stored->actorId, $stored->assessmentId, $stored->decisionManifestId);
    }

    public function header(): array { return $this->stored->header(); }

    public function decisionPages(int $limit = 500): iterable
    {
        $hosts = [];
        foreach ($this->stored->decisionPages($limit) as $page) {
            foreach ($page as &$record) {
                $id = $record['source_id'];
                if (isset($this->correction->moved[$id])) $hosts[] = ['source_id' => J6Correction::host($id), 'payload' => ['deductible_cents' => 0] + $record['payload']] + $record;
                $record['payload'] = ($this->correction->decisions[$id] ?? []) + $record['payload'];
            }
            unset($record);
            yield $page;
        }
        yield from array_chunk($hosts, $limit);
    }

    public function activityPages(int $limit = 500): iterable { yield from $this->stored->activityPages($limit); }

    public function fundingPoolPages(int $limit = 500): iterable
    {
        yield from $this->stored->fundingPoolPages($limit);
        yield from array_chunk(array_map(static fn (string $id): array => ['pool_kind' => 'expense', 'anchor' => J6Correction::host($id),
            'payload' => ['evidence' => 'Přepočet kontroly oprav nákladů'], 'record_hash' => hash('sha256', $id)], array_map(strval(...), array_keys($this->correction->moved))), $limit);
    }

    public function fundingMemberPages(int $limit = 500): iterable
    {
        foreach ($this->stored->fundingMemberPages($limit) as $page) {
            $page = array_values(array_filter($page, fn (array $member): bool => $member['pool_kind'] !== 'expense' || !isset($this->correction->moved[$member['member_id']])));
            if ($page !== []) yield $page;
        }
        foreach (array_keys($this->correction->moved) as $id) {
            $host = J6Correction::host((string) $id);
            yield [['pool_kind' => 'expense', 'anchor' => $host, 'member_id' => $host], ['pool_kind' => 'expense', 'anchor' => $host, 'member_id' => (string) $id]];
        }
    }

    public function fundingLinkPages(int $limit = 500): iterable
    {
        foreach ($this->stored->fundingLinkPages($limit) as $page) {
            foreach ($page as &$link) {
                $more = $this->correction->drawn[$link['source_id']][$link['cost_id']] ?? 0;
                if ($more === 0) continue;
                $link['payload']['amount_cents'] += $more;
                // Překryv zvýšeného čerpání s uznatelnou částí nikdo nedoložil: zčásti uznaný náklad J6 bez něj nespočítá.
                unset($link['payload']['deductible_funded_cents']);
            }
            unset($link);
            yield $page;
        }
    }
}
