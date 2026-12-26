import { describe, expect, it } from 'vitest'
import type { J6Capabilities, J6SourceGroup } from '@/api/nonprofitTaxJ6Types'
import { emptyGroups, groupBlock, groupSourceFilter, groupState, mergeGroupPage, parseGroupKey, topCounts } from '../j6SourceGroups'

function group(extra: Partial<J6SourceGroup> = {}): J6SourceGroup {
  return { key: 'expense|41|main|77|subject', branch: 'expense', account_id: 41, activity: 'main', activity_kind_id: 77, tax_regime: 'subject',
    account_code: '501000', rows: 0, amount_cents: 0, decided: 0, writable: 0, exceptions: [], titles: [], cohorts: [], ...extra }
}
const capabilities = (extra: Partial<J6Capabilities> = {}): J6Capabilities => ({
  can_edit: true, can_preview: true, can_confirm: false, source_complete: true, source_stale: false, pending_proposals: 0, reason_code: null, ...extra })

describe('source group summary', () => {
  it('adds the parts of one group by key and keeps other groups apart', () => {
    const merged = emptyGroups()
    mergeGroupPage(merged, { groups: [
      group({ rows: 3, amount_cents: -300, decided: 1, writable: 1, exceptions: { finding: 1 }, titles: { cost: 1 } }),
      group({ key: 'revenue|60|main||subject', branch: 'revenue', account_id: 60, rows: 2, amount_cents: 500, writable: 2 }),
    ], declared_cohorts: [] })
    mergeGroupPage(merged, { groups: [
      group({ rows: 4, amount_cents: -400, decided: 2, writable: 1, exceptions: { finding: 1, unknown: 0 }, titles: { cost: 1, excluded_cost: 1 }, cohorts: { members: 2 } }),
    ], declared_cohorts: { 77: ['members', 'public'] } })

    expect(merged.groups.size).toBe(2)
    expect(merged.groups.get('expense|41|main|77|subject')).toMatchObject({ rows: 7, amount_cents: -700, decided: 3, writable: 2,
      exceptions: { finding: 2, unknown: 0 }, titles: { cost: 2, excluded_cost: 1 }, cohorts: { members: 2 } })
    expect(merged.groups.get('revenue|60|main||subject')).toMatchObject({ rows: 2, amount_cents: 500, decided: 0, writable: 2, exceptions: {} })
    expect(merged.declaredCohorts).toEqual({ 77: ['members', 'public'] })
  })

  it('tells decided, partial, open and row-only groups apart', () => {
    const merged = emptyGroups()
    mergeGroupPage(merged, { groups: [
      group({ key: 'a', rows: 2, decided: 2 }), group({ key: 'b', rows: 2, decided: 1 }), group({ key: 'c', rows: 2 }),
      group({ key: 'd', branch: 'fund_release', rows: 2 }), group({ key: 'e', branch: 'fund_release', rows: 2, decided: 2 }),
    ], declared_cohorts: [] })
    expect(['a', 'b', 'c', 'd', 'e'].map(key => groupState(merged.groups.get(key)!))).toEqual(['decided', 'partial', 'open', 'rowOnly', 'decided'])
  })

  it('keeps the suggested title of a group only when every part suggests it', () => {
    const suggested = (...parts: (string | null)[]) => {
      const merged = emptyGroups()
      for (const title_suggested of parts) mergeGroupPage(merged, { groups: [group({ rows: 1, title_suggested })], declared_cohorts: [] })
      return merged.groups.get(group().key)!.title_suggested
    }
    expect([suggested('gift', 'gift'), suggested('gift', null), suggested(null, 'gift'), suggested('gift', null, 'gift')]).toEqual(['gift', null, null, null])
  })

  it('allows group decisions only on a complete, current, editable draft without pending proposals and with a posture', () => {
    expect(groupBlock(capabilities(), true, true)).toBeNull()
    expect(groupBlock(capabilities(), false, true)).toBe('readOnly')
    expect(groupBlock(capabilities({ source_complete: false, reason_code: 'nonprofit_tax_draft_source_not_captured' }), true, true)).toBe('sourceNotCaptured')
    expect(groupBlock(capabilities({ can_edit: false }), true, true)).toBe('readOnly')
    expect(groupBlock(capabilities({ reason_code: 'nonprofit_tax_draft_rules_changed' }), true, true)).toBe('rulesChanged')
    expect(groupBlock(capabilities({ source_stale: true }), true, true)).toBe('sourceStale')
    expect(groupBlock(capabilities({ source_complete: false }), true, true)).toBe('sourceIncomplete')
    expect(groupBlock(capabilities({ pending_proposals: 2 }), true, true)).toBe('proposals')
    expect(groupBlock(capabilities(), true, false)).toBe('noSchema')
    expect(groupBlock(null, true, true)).toBe('readOnly')
    // Ostatní důvody serveru (příznak actions.group); neověřená pravidla po úpravě konceptu blokaci nedělají.
    const group = (code: string) => capabilities({ actions: { group: { allowed: false, code, message: 'Syntetický důvod serveru.' } } as never })
    expect(groupBlock(group('nonprofit_tax_legal_profile_conflict'), true, true)).toBe('profileConflict')
    expect(groupBlock(group('nonprofit_tax_legal_profile_conflict'), true, false)).toBe('profileConflict')
    expect(groupBlock(group('nonprofit_tax_legal_profile_unavailable'), true, true)).toBe('notAllowed')
    expect(groupBlock(group('nonprofit_tax_period_locked'), true, true)).toBe('notAllowed')
    expect(groupBlock(group('nonprofit_tax_draft_rules_unchecked'), true, true)).toBeNull()
    expect(groupBlock(capabilities({ actions: { group: { allowed: true, code: null, message: null } } as never }), true, true)).toBeNull()
  })

  it('filters the source table by the group key and reads it back for the filter chip', () => {
    expect(groupSourceFilter(group())).toEqual({ group: 'expense|41|main|77|subject' })
    // Osa mimo číselník (skupina zjištění): filtr účtu s čipem, ne tiše zahozený filtr.
    expect(groupSourceFilter(group({ key: 'expense|41|Bad Axis|77|subject' }))).toEqual({ account_id: 41 })
    expect(parseGroupKey('expense:zero|41|main||subject')).toEqual({ branch: 'expense:zero', account_id: 41, activity: 'main', activity_kind_id: null, tax_regime: 'subject' })
    expect(parseGroupKey('expense|41|main|77|subject')).toEqual({ branch: 'expense', account_id: 41, activity: 'main', activity_kind_id: 77, tax_regime: 'subject' })
    expect(parseGroupKey('expense|0|main||')).toBeNull()
  })

  it('lists the most frequent titles and sums the rest', () => {
    expect(topCounts({ a: 1, b: 5, c: 3, d: 2, e: 2, f: 1, g: 4 }, 3)).toEqual({ items: [['b', 5], ['g', 4], ['c', 3]], other: 6 })
  })
})
