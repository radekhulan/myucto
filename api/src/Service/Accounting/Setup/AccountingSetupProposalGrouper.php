<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Setup;

/**
 * Seskupí návrhy asistenta podle cílového účtu, aby účetní rozhodovala o skupině
 * („náklady na 518.100: 27 pravidel") a ne o stovkách řádků. Čistá funkce bez DB.
 */
final class AccountingSetupProposalGrouper
{
    private const TYPE_ORDER = ['chart_account', 'expense_rule', 'posting_rule', 'bank_rule', 'asset_candidate', 'data_quality'];

    /**
     * @param list<array<string,mixed>> $proposals řádky z AccountingSetupRepository::proposals()
     * @param array<string,string> $accountNames kód účtu => název
     * @return list<array<string,mixed>>
     */
    public static function group(array $proposals, array $accountNames = []): array
    {
        $groups = [];
        foreach ($proposals as $proposal) {
            $type = (string) ($proposal['proposal_type'] ?? '');
            $account = self::targetAccount($proposal);
            $key = $type === 'data_quality'
                ? 'data_quality:' . (int) $proposal['id']
                : $type . ':' . ($account ?? '-');
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'key' => $key,
                    'type' => $type,
                    'account_code' => $account,
                    'account_name' => $account !== null ? ($accountNames[$account] ?? null) : null,
                    'ai_label' => null,
                    'ai_reason' => null,
                    'proposal_ids' => [],
                    'pending_ids' => [],
                    'safe_ids' => [],
                    'decisions' => ['pending' => 0, 'approved' => 0, 'rejected' => 0],
                    'occurrence_count' => 0,
                    'affected_amount' => 0.0,
                    'min_confidence' => null,
                ];
            }
            $group = &$groups[$key];
            $id = (int) $proposal['id'];
            $decision = (string) ($proposal['decision'] ?? 'pending');
            $group['proposal_ids'][] = $id;
            $group['decisions'][$decision] = ($group['decisions'][$decision] ?? 0) + 1;
            if ($decision === 'pending') {
                $group['pending_ids'][] = $id;
                if (!empty($proposal['is_safe'])) {
                    $group['safe_ids'][] = $id;
                }
            }
            $group['occurrence_count'] += (int) ($proposal['occurrence_count'] ?? 0);
            $group['affected_amount'] = round($group['affected_amount'] + (float) ($proposal['affected_amount'] ?? 0), 2);
            $confidence = (float) ($proposal['confidence'] ?? 0);
            $group['min_confidence'] = $group['min_confidence'] === null ? $confidence : min($group['min_confidence'], $confidence);
            $evidence = (array) ($proposal['evidence_json'] ?? []);
            if ($group['ai_label'] === null && trim((string) ($evidence['ai_group_label'] ?? '')) !== '') {
                $group['ai_label'] = mb_substr(trim((string) $evidence['ai_group_label']), 0, 80);
                $group['ai_reason'] = trim((string) ($evidence['ai_group_reason'] ?? '')) ?: null;
            }
            unset($group);
        }
        $out = array_map(static function (array $group): array {
            $pending = count($group['pending_ids']);
            $group['count'] = count($group['proposal_ids']);
            $group['all_safe'] = $pending > 0 && count($group['safe_ids']) === $pending;
            $group['decision'] = match (true) {
                $pending === $group['count'] => 'pending',
                $group['decisions']['approved'] === $group['count'] => 'approved',
                $group['decisions']['rejected'] === $group['count'] => 'rejected',
                default => 'mixed',
            };
            return $group;
        }, array_values($groups));
        usort($out, static fn (array $a, array $b): int => [
            self::typeRank($a['type']), -$a['occurrence_count'], (string) $a['account_code'],
        ] <=> [
            self::typeRank($b['type']), -$b['occurrence_count'], (string) $b['account_code'],
        ]);
        return $out;
    }

    /** Účet, na který návrh míří (u banky protiúčet, ne strana 221). */
    public static function targetAccount(array $proposal): ?string
    {
        $json = (array) ($proposal['proposal_json'] ?? []);
        $code = match ((string) ($proposal['proposal_type'] ?? '')) {
            'expense_rule', 'asset_candidate' => $json['target_account_code'] ?? null,
            'posting_rule' => $json['debit_account_code'] ?? null,
            'chart_account' => $json['parent_account_code'] ?? null,
            'bank_rule' => ($json['direction'] ?? '') === 'incoming'
                ? ($json['credit_account_code'] ?? null)
                : ($json['debit_account_code'] ?? null),
            default => null,
        };
        $code = trim((string) $code);
        return $code === '' ? null : $code;
    }

    private static function typeRank(string $type): int
    {
        $rank = array_search($type, self::TYPE_ORDER, true);
        return $rank === false ? count(self::TYPE_ORDER) : $rank;
    }
}
