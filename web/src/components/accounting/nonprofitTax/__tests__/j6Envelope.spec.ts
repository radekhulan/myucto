import { describe, expect, it } from 'vitest'
import type { J6Capabilities, J6DraftEnvelope, J6RefreshSummary } from '@/api/nonprofitTaxJ6Types'
import { mergeJ6Envelope, nextRefreshSummary } from '../j6Envelope'

const caps = (over: Partial<J6Capabilities> = {}): J6Capabilities => ({ can_edit: true, can_preview: true, can_confirm: true,
  can_refresh: false, rules_checked: true, source_complete: true, reason_code: null, ...over })
const env = (id: number, hash: string, capabilities: J6Capabilities, refresh?: J6RefreshSummary): J6DraftEnvelope =>
  ({ draft: { id, source_input_hash: hash } as J6DraftEnvelope['draft'], capabilities, refresh })
const summary: J6RefreshSummary = { kept: { decision: 1 }, discarded: { decision: 1 }, discarded_records: [{ kind: 'decision', id: 'line:1' }], truncated: false }
const changed = caps({ can_preview: false, can_confirm: false, can_refresh: true, reason_code: 'nonprofit_tax_draft_rules_changed' })

describe('J6 envelope after a draft edit', () => {
  it('keeps the changed rules of the same draft when the edit skipped the probe', () => {
    const merged = mergeJ6Envelope(env(1, 'a', changed), env(1, 'a', caps({ rules_checked: false })))
    expect(merged.capabilities).toMatchObject({ can_preview: false, can_confirm: false, can_refresh: true, reason_code: 'nonprofit_tax_draft_rules_changed' })
  })

  it('takes the server state when it probed, the draft differs or the rules were unchanged', () => {
    const probed = env(1, 'a', caps())
    expect(mergeJ6Envelope(env(1, 'a', changed), probed)).toBe(probed)
    const other = env(2, 'b', caps({ rules_checked: false }))
    expect(mergeJ6Envelope(env(1, 'a', changed), other)).toBe(other)
  })

  it('restores preview of an unchanged earlier-rules draft after an edit skipped the probe', () => {
    const skipped = caps({ rules_checked: false, can_preview: false, can_confirm: false })
    expect(mergeJ6Envelope(env(1, 'a', caps()), env(1, 'a', skipped)).capabilities).toMatchObject({ can_preview: true, can_confirm: true, can_refresh: false })
    expect(mergeJ6Envelope(env(1, 'a', caps()), env(1, 'a', { ...skipped, source_complete: false })).capabilities).toMatchObject({ can_preview: false, can_confirm: false })
    expect(mergeJ6Envelope(null, env(1, 'a', skipped)).capabilities).toMatchObject({ can_preview: false })
  })

  it('keeps the refresh summary until the next refresh, reset or another draft', () => {
    const refreshed = env(1, 'b', caps(), summary)
    expect(nextRefreshSummary(null, env(1, 'a', changed), refreshed)).toBe(summary)
    expect(nextRefreshSummary(summary, refreshed, env(1, 'b', caps({ rules_checked: false })))).toBe(summary)
    expect(nextRefreshSummary(summary, refreshed, env(1, 'c', caps()))).toBeNull()
    expect(nextRefreshSummary(summary, refreshed, env(2, 'b', caps()))).toBeNull()
  })
})
