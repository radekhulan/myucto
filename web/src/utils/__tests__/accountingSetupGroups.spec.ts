import { describe, expect, it } from 'vitest'
import type { SetupProposal, SetupProposalGroup } from '@/api/accountingSetupAssistant'
import {
  groupSelectionState,
  safeSelection,
  toggleGroupSelection,
  visibleGroups,
} from '@/utils/accountingSetupGroups'

function proposal(id: number, type: SetupProposal['proposal_type'], json: Record<string, unknown>, extra: Partial<SetupProposal> = {}): SetupProposal {
  return {
    id, proposal_type: type, title: `Návrh ${id}`, confidence: 0.9, occurrence_count: 2, affected_amount: 0,
    proposal_json: json, evidence_json: {}, decision: 'pending', ...extra,
  }
}

function group(key: string, ids: number[]): SetupProposalGroup {
  return {
    key, type: 'expense_rule', account_code: null, account_name: null, ai_label: null, ai_reason: null,
    proposal_ids: ids, pending_ids: ids, safe_ids: [], count: ids.length, occurrence_count: 0, affected_amount: 0,
    min_confidence: 0.9, all_safe: false, decision: 'pending',
  }
}

describe('accounting setup proposal groups', () => {
  const proposals = [
    proposal(1, 'chart_account', { account_code: '518.100' }),
    proposal(2, 'expense_rule', { target_account_code: '518.100' }, { is_safe: true }),
    proposal(3, 'expense_rule', { target_account_code: '518.100' }),
    proposal(4, 'expense_rule', { target_account_code: '501.900' }, { is_safe: true, decision: 'rejected' }),
  ]
  const selectable = (p: SetupProposal) => p.decision === 'pending'

  it('preselects only safe pending proposals with the analytic they need', () => {
    expect([...safeSelection(proposals, selectable)].sort()).toEqual([1, 2])
  })

  it('selects and clears a whole group with one checkbox', () => {
    const views = visibleGroups([group('expense_rule:518.100', [2, 3]), group('expense_rule:501.900', [4])], proposals, selectable)
    expect(views.map(v => v.selectableIds)).toEqual([[2, 3], []])

    const some = new Set([2])
    expect(groupSelectionState(views[0], some)).toBe('some')
    const all = toggleGroupSelection(proposals, some, views[0])
    expect([...all].sort()).toEqual([1, 2, 3])
    expect(groupSelectionState(views[0], all)).toBe('all')
    const none = toggleGroupSelection(proposals, all, views[0])
    expect(groupSelectionState(views[0], none)).toBe('none')
  })

  it('hides groups without visible proposals', () => {
    const views = visibleGroups([group('a', [2]), group('b', [99])], proposals, selectable)
    expect(views.map(v => v.group.key)).toEqual(['a'])
  })
})
