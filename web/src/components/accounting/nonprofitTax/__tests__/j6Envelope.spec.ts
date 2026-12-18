import { describe, expect, it } from 'vitest'
import type { J6ActionCapability, J6Capabilities, J6DraftAction, J6DraftEnvelope } from '@/api/nonprofitTaxJ6Types'
import { mergeJ6Envelope } from '../j6Envelope'

const allowed: J6ActionCapability = { allowed: true, code: null, message: null }
const rules: J6ActionCapability = { allowed: false, code: 'nonprofit_tax_draft_rules_changed', message: 'Obnovte koncept.' }
const actions = (over: Partial<Record<J6DraftAction, J6ActionCapability>> = {}) => ({ open: allowed, restore: allowed, reset: allowed,
  pin: allowed, preview: allowed, confirm: allowed, resolve: allowed, ...over }) as Record<J6DraftAction, J6ActionCapability>
const caps = (over: Partial<J6Capabilities> = {}): J6Capabilities => ({ can_edit: true, can_preview: true, can_confirm: true,
  rules_checked: true, source_complete: true, source_stale: false, actions: actions(), reason_code: null, ...over })
const env = (id: number, hash: string, capabilities: J6Capabilities): J6DraftEnvelope =>
  ({ draft: { id, source_input_hash: hash } as J6DraftEnvelope['draft'], capabilities, legal_profile: null as unknown as J6DraftEnvelope['legal_profile'] })
const changed = caps({ can_preview: false, can_confirm: false, reason_code: 'nonprofit_tax_draft_rules_changed',
  actions: actions({ preview: rules, confirm: rules }) })
const unchecked: J6ActionCapability = { allowed: false, code: 'nonprofit_tax_draft_rules_unchecked', message: 'Načtěte koncept znovu.' }
const skipped = caps({ rules_checked: false, source_stale: null, can_preview: false, can_confirm: false,
  actions: actions({ preview: unchecked, confirm: unchecked }) })

describe('J6 envelope after a draft edit', () => {
  it('keeps the changed rules of the same draft when the edit skipped the probe', () => {
    const merged = mergeJ6Envelope(env(1, 'a', changed), env(1, 'a', skipped))
    expect(merged.capabilities).toMatchObject({ can_preview: false, can_confirm: false, reason_code: 'nonprofit_tax_draft_rules_changed' })
    expect(merged.capabilities.actions?.preview).toEqual(rules)
    expect(merged.capabilities.actions?.confirm).toEqual(rules)
    expect(merged.capabilities.actions?.restore).toEqual(allowed)
  })

  it('takes the server state when it probed, the draft differs or the restore captured new sources', () => {
    const probed = env(1, 'a', caps())
    expect(mergeJ6Envelope(env(1, 'a', changed), probed)).toBe(probed)
    const other = env(2, 'b', skipped)
    expect(mergeJ6Envelope(env(1, 'a', changed), other)).toBe(other)
    const restored = env(1, 'b', skipped)
    expect(mergeJ6Envelope(env(1, 'a', changed), restored)).toBe(restored)
    expect(mergeJ6Envelope(null, env(1, 'a', skipped)).capabilities.can_preview).toBe(false)
  })

  it('keeps preview of an unchanged earlier-rules draft after an edit skipped the probe', () => {
    const merged = mergeJ6Envelope(env(1, 'a', caps()), env(1, 'a', skipped)).capabilities
    expect(merged).toMatchObject({ can_preview: true, can_confirm: true, reason_code: null })
    expect(merged.actions?.preview).toEqual(allowed)
  })

  it('keeps the last known group action of the same snapshot only for reasons behind the rules check', () => {
    const locked: J6ActionCapability = { allowed: false, code: 'nonprofit_tax_legal_profile_conflict', message: 'Syntetický konflikt.' }
    const before = env(1, 'a', caps({ actions: actions({ group: locked }) }))
    const after = env(1, 'a', caps({ ...skipped, actions: actions({ preview: unchecked, confirm: unchecked, group: unchecked }) }))
    // Důvod vyhodnocený před změnou pravidel (profil) nová odpověď už prošla: starý důvod se nepřevezme.
    expect(mergeJ6Envelope(before, after).capabilities.actions?.group).toEqual(unchecked)
    const incomplete: J6ActionCapability = { allowed: false, code: 'nonprofit_tax_sources_incomplete', message: 'Neúplný podklad.' }
    expect(mergeJ6Envelope(env(1, 'a', caps({ actions: actions({ group: incomplete }) })), after).capabilities.actions?.group).toEqual(incomplete)
    expect(mergeJ6Envelope(env(1, 'a', caps({ actions: actions({ group: allowed }) })), after).capabilities.actions?.group).toEqual(allowed)
    // Starší odpověď bez příznaku skupin ho nevyrobí.
    expect(mergeJ6Envelope(env(1, 'a', changed), env(1, 'a', skipped)).capabilities.actions?.group).toBeUndefined()
  })

  it('keeps a server reason that the edit itself found (pending proposals) instead of the earlier state', () => {
    const pending: J6ActionCapability = { allowed: false, code: 'nonprofit_tax_draft_proposals_pending', message: 'Vyřiďte návrhy.' }
    const next = caps({ rules_checked: false, can_preview: false, can_confirm: false, actions: actions({ preview: pending, confirm: pending }) })
    expect(mergeJ6Envelope(env(1, 'a', caps()), env(1, 'a', next)).capabilities.actions?.preview).toEqual(pending)
  })

  it('keeps detected stale sources of the same snapshot until the next check', () => {
    const stale = caps({ source_stale: true })
    expect(mergeJ6Envelope(env(1, 'a', stale), env(1, 'a', skipped)).capabilities.source_stale).toBe(true)
    expect(mergeJ6Envelope(env(1, 'a', stale), env(1, 'a', caps({ source_stale: false }))).capabilities.source_stale).toBe(false)
    expect(mergeJ6Envelope(env(1, 'a', stale), env(1, 'b', skipped)).capabilities.source_stale).toBeNull()
  })
})
