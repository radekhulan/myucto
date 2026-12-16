<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Run;

use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;

final class PayrollRunSocialCapAllocation
{
    public const FIELD = 'social_cap_allocation';
    public const REMEDIATION_PATH = '/payroll/runs?social_cap=1';

    /** @param array<string,mixed>|null $previousRevision */
    public static function apply(
        PayrollRunInputSnapshot $snapshot,
        ?array $previousRevision,
        mixed $choice,
        int $actorUserId,
    ): PayrollRunInputSnapshot {
        $employeeId = $choice['employee_id'] ?? null;
        $ids = $choice['employment_ids'] ?? null;
        $evidence = $choice['evidence_reference'] ?? null;
        if ($choice !== null && (!is_int($employeeId) || $employeeId <= 0
            || !is_array($ids) || !array_is_list($ids) || count($ids) < 2
            || array_filter($ids, static fn (mixed $id): bool => !is_int($id) || $id <= 0) !== []
            || count(array_unique($ids)) !== count($ids)
            || !is_string($evidence) || trim($evidence) === '' || mb_strlen(trim($evidence)) > 190)
        ) {
            throw new \InvalidArgumentException('Doplňte jedinečné pořadí vztahů a odkaz na doklad k rozdělení ročního stropu.');
        }
        $oldPeople = [];
        if (($previousRevision['ruleset_manifest_hash'] ?? null) === $snapshot->rulesetManifestHash) {
            foreach ($previousRevision['input_snapshot']['people'] ?? [] as $person) {
                if ($person['employee']['id'] === $employeeId || isset($person[self::FIELD])) {
                    $oldPeople[$person['employee']['id']] = $person;
                }
            }
        }
        if ($choice === null && $oldPeople === []) {
            return $snapshot;
        }

        $applied = false;
        $changed = false;
        $data = $snapshot->data;
        foreach ($data['people'] as &$person) {
            $id = $person['employee']['id'];
            $old = $oldPeople[$id] ?? null;
            $prior = $old[self::FIELD] ?? null;
            if ($id === $employeeId) {
                if ($old === null || !self::sameSources($person, $old)) {
                    throw new \DomainException('Podklady osoby se změnily. Obnovte podklady a posuďte zbytek ročního stropu znovu.');
                }
                $eligibleIds = self::eligibleRelationships($previousRevision['result_snapshot'] ?? null, $employeeId);
                if (count($ids) !== count($eligibleIds) || array_diff($ids, $eligibleIds) !== []) {
                    throw new \DomainException('Doložte pořadí všech vztahů, které mají kladný pojistný základ a dělí se o zbytek ročního stropu.');
                }
                $person[self::FIELD] = [
                    'employment_ids' => $ids,
                    'evidence_reference' => trim($evidence),
                    'actor_user_id' => $actorUserId,
                ];
                $applied = $changed = true;
            } elseif ($prior !== null && self::sameSources($person, $old)) {
                $person[self::FIELD] = $prior;
                $changed = true;
            }
        }
        unset($person);
        if ($choice !== null && !$applied) {
            throw new \DomainException('Vybraná osoba v aktuálních podkladech běhu chybí.');
        }
        if (!$changed) {
            return $snapshot;
        }

        $json = CanonicalJson::encode($data);
        return new PayrollRunInputSnapshot(
            $data, $json, hash('sha256', $json), $snapshot->rulesetManifestHash, $snapshot->validations,
        );
    }

    /** @param array<string,mixed>|null $result @return list<int> */
    private static function eligibleRelationships(?array $result, int $employeeId): array
    {
        foreach ($result['statutory']['people'] ?? [] as $person) {
            if (($person['person_reference'] ?? null) !== "employee:{$employeeId}") {
                continue;
            }
            $social = $person['social_insurance'] ?? [];
            $cap = $social['unallocated_annual_maximum_base_minor_units']
                ?? $social['capped_assessment_base_minor_units'] ?? 0;
            if ($cap <= 0 || $cap >= ($social['participating_assessment_base_minor_units'] ?? 0)) {
                break;
            }
            $eligibleIds = [];
            foreach ($social['relationships'] ?? [] as $relationship) {
                if (($relationship['participation']['status'] ?? null) === 'participates'
                    && ($relationship['assessment_base_minor_units'] ?? 0) > 0
                ) {
                    $id = PayrollRunIssueGuidance::reference($relationship['relationship_id'], 'employment');
                    if ($id !== null) {
                        $eligibleIds[] = $id;
                    }
                }
            }
            return $eligibleIds;
        }

        return [];
    }

    /** @param array<string,mixed> $current @param array<string,mixed> $previous */
    private static function sameSources(array $current, array $previous): bool
    {
        $keys = array_flip(['statutory_accumulators', 'statutory_evidence', 'employments']);
        return PayrollHourlyWageClaimComparison::sameSnapshot(
            array_intersect_key($current, $keys),
            array_intersect_key($previous, $keys),
        );
    }
}
