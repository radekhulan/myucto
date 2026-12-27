import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { J6DraftEnvelope, J6LegalProfileStatus, J6Proposal } from '@/api/nonprofitTaxJ6Types'
import J6AssessmentWorkspace from '../J6AssessmentWorkspace.vue'

const api = vi.hoisted(() => ({
  periodSummary: vi.fn(), history: vi.fn(), currentDraft: vi.fn(), draftSource: vi.fn(),
  openDraft: vi.fn(), resetDraft: vi.fn(), pinLegalProfile: vi.fn(), preview: vi.fn(),
  restorePreview: vi.fn(), restorePreviewPage: vi.fn(), restore: vi.fn(), proposals: vi.fn(), resolveProposals: vi.fn(),
}))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: api }))
vi.mock('@/api/nonprofitTaxPeriodFunding', () => ({ nonprofitTaxPeriodFundingApi: { missing: () => Promise.resolve({ count: 0, hash: null, rows: [], entries: [], next: null, head: 0 }) } }))
const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))
vi.mock('@/composables/useToast', () => ({ useToast: () => toast }))
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: () => Promise.resolve([]) } }))
vi.mock('@/api/dimensions', () => ({ dimensionsApi: { overview: () => Promise.resolve({ enabled: true, group: null, types: [], values: [] }) } }))
vi.mock('vue-router', () => ({ useRoute: () => ({ query: {} }), useRouter: () => ({ replace: () => Promise.resolve() }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key,
  te: (key: string) => key === 'nonprofitTaxJ6.legalProfile.errors.nonprofit_dppo_legal_profile_invalid', locale: { value: 'cs' } }) }))

const RouterLink = { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' }
// ActionBar jen vypíše viditelné akce jako tlačítka, aby šlo ověřit jejich stav.
const ActionBar = {
  props: ['actions'],
  template: '<div><button v-for="a in actions.filter((x) => x.show !== false)" :key="a.key" type="button" :data-action="a.key" :data-tier="a.tier" :data-reason="a.disabled ? a.disabledReason : undefined" :disabled="a.disabled" @click="a.run()">{{ a.label }}</button></div>',
}

// Potvrzovací dialog aplikace (ConfirmDialog) bez Modalu: zpráva, varianta a obě tlačítka přímo ve stromu komponenty.
const ConfirmDialog = {
  props: ['title', 'message', 'confirmLabel', 'variant', 'busy'],
  emits: ['confirm', 'cancel'],
  template: '<div data-dialog :data-variant="variant" :data-title="title"><p data-test="confirm-message">{{ message }}</p>'
    + '<button type="button" data-test="confirm-ok" :disabled="busy" @click="$emit(\'confirm\')">{{ confirmLabel }}</button>'
    + '<button type="button" data-test="confirm-cancel" @click="$emit(\'cancel\')">cancel</button></div>',
}
async function approve(w: ReturnType<typeof render>) {
  await w.get('[data-dialog] [data-test=confirm-ok]').trigger('click')
}

const period = { id: 7, fiscal_year: 2026, starts_on: '2026-01-01', ends_on: '2026-12-31' }
const current = { id: 31, revision_no: 2, kind: 'narrow_vpp' as const, entity_type: 'association' }
function status(over: Partial<J6LegalProfileStatus>): J6LegalProfileStatus {
  return { state: null, current: null, pinned: null, pinnable: false, ...over }
}
function envelope(legal: J6LegalProfileStatus, kind: 'narrow_vpp' | 'broad_vpp' = 'narrow_vpp', revision = 3): J6DraftEnvelope {
  return {
    draft: { id: 11, supplier_id: 1, period_id: 7, revision_no: revision, source_manifest_id: 5, source_input_hash: 'a'.repeat(64),
      header: { profile: { kind, evidence: 'Synthetic statutes' }, ...(legal.pinned ? { legal_profile: { ...legal.pinned, record_hash: 'b'.repeat(64) } } : {}) },
      created_by: 1, created_at: '2026-11-24', updated_at: '2026-11-24' },
    capabilities: { can_edit: true, can_preview: true, can_confirm: true, source_complete: true, reason_code: null },
    legal_profile: legal,
  }
}

function restorePreview() {
  const counts = { carried: 2, carried_result_changed: 0, review: 1, invalid: 0, changed: 0, vanished: 0, unverified: 0, new: 0, activity_carried: 0,
    activity_vanished: 0, pool_carried: 0, pool_review: 0, link_carried: 0, link_review: 0, blocking: 0, proposals: 1 }
  return { preview_token: 'd'.repeat(64), plan_hash: 'c'.repeat(64), counts, posture_changed: true, source_changed: false,
    target: { profile: { kind: 'narrow_vpp', evidence: 'Synthetic statutes' }, legal_profile: { id: 31, revision_no: 2, record_hash: 'b'.repeat(64) }, method: false },
    expires_in: 900 }
}

function render(canManage = true) {
  return mount(J6AssessmentWorkspace, {
    props: { supplierId: 1, periodId: 7, canManage, reloadKey: 0 },
    global: { stubs: { RouterLink, ActionBar, ConfirmDialog, J6SourceFindings: true } },
  })
}

beforeEach(() => {
  vi.resetAllMocks()
  api.periodSummary.mockResolvedValue({ source: { header: { period, ruleset: 'r' }, input_hash: 'h', row_count: 0, finding_count: 0 }, latest: null })
  api.history.mockResolvedValue({ head: { assessment_id: null, revision_no: 0, status: null, legal_status: { kind: null, unprovable: false, conflict: null, manual: false } }, rows: [], after: null })
  api.draftSource.mockResolvedValue({ draft: {}, rows: [], findings: [], after: null })
})

describe('J6 workspace and the confirmed CIT legal profile', () => {
  it('locks the posture to the confirmed profile and opens the draft without sending it', async () => {
    api.currentDraft.mockResolvedValue({ draft: null, capabilities: null, legal_profile: status({ current }) })
    api.openDraft.mockResolvedValue(envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } })))
    const w = render()
    await flushPromises()

    const select = w.get('[data-test=profile-kind]')
    expect((select.element as HTMLSelectElement).value).toBe('narrow_vpp')
    expect(select.attributes('disabled')).toBeDefined()
    expect(w.get('[data-test=profile-evidence]').attributes('disabled')).toBeDefined()
    expect(w.get('[data-test=legal-profile-status]').text()).toContain('nonprofitTaxJ6.legalProfile.adopted {"revision":2}')
    expect(w.get('[data-test=legal-profile-link]').attributes('data-to')).toBe(JSON.stringify({ name: 'accounting-nonprofit-dppo', query: { period: '7', step: 'profile' } }))
    expect(w.get('[data-action=open]').attributes('disabled')).toBeUndefined()

    await w.get('[data-action=open]').trigger('click')
    await flushPromises()
    expect(api.openDraft).toHaveBeenCalledWith(1, 7, {})
    expect(w.find('[data-test=legal-profile-pin]').exists()).toBe(false)
  })

  it('offers pinning the current revision of the same posture and keeps the decisions', async () => {
    const outdated = status({ state: 'pinned_same_kind_outdated', current, pinned: { id: 30, revision_no: 1 }, pinnable: true })
    api.currentDraft.mockResolvedValue(envelope(outdated))
    api.pinLegalProfile.mockResolvedValue(envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } }), 'narrow_vpp', 4))
    const w = render()
    await flushPromises()

    expect(w.get('[data-test=legal-profile-status]').text()).toContain('nonprofitTaxJ6.legalProfile.outdated {"pinned":1,"current":2}')
    await w.get('[data-test=legal-profile-pin]').trigger('click')
    await flushPromises()
    expect(api.pinLegalProfile).toHaveBeenCalledWith(1, 7, 11, { expected_revision: 3 })
    expect(api.resetDraft).not.toHaveBeenCalled()
    expect(w.get('[data-test=legal-profile-status]').text()).toContain('nonprofitTaxJ6.legalProfile.adopted {"revision":2}')
    expect(w.find('[data-test=legal-profile-pin]').exists()).toBe(false)
  })

  it('without carry-over proposals the restore neither announces proposals to resolve nor asks about them', async () => {
    api.currentDraft.mockResolvedValue(envelope(status({ state: 'conflict', current, pinned: null }), 'broad_vpp'))
    const none = restorePreview()
    none.counts = { ...none.counts, review: 0, proposals: 0 }
    api.restorePreview.mockResolvedValueOnce(none).mockResolvedValueOnce(restorePreview())
    const w = render()
    await flushPromises()
    await w.get('[data-action=restore]').trigger('click')
    await w.get('[data-test=restore-preview]').trigger('click')
    await flushPromises()

    expect(w.get('[data-test=restore-proposals-note]').text()).toBe('nonprofitTaxJ6.restore.proposalsNone')
    await w.get('[data-test=restore-apply]').trigger('click')
    expect(w.get('[data-dialog] [data-test=confirm-message]').text()).toBe('nonprofitTaxJ6.restore.confirmAll')
    await w.get('[data-dialog] [data-test=confirm-cancel]').trigger('click')
    expect(w.find('[data-dialog]').exists()).toBe(false)
    expect(api.restore).not.toHaveBeenCalled()

    await w.findAll('button').find(button => button.text() === 'nonprofitTaxJ6.restore.refresh')!.trigger('click')
    await flushPromises()
    expect(w.get('[data-test=restore-proposals-note]').text()).toBe('nonprofitTaxJ6.restore.proposalsNote {"count":1}')
    await w.get('[data-test=restore-apply]').trigger('click')
    expect(w.get('[data-dialog] [data-test=confirm-message]').text()).toBe('nonprofitTaxJ6.restore.confirm {"count":1}')
    expect(api.restore).not.toHaveBeenCalled()
  })

  it('warns about a different posture, blocks the preview and restores the draft without sending a posture', async () => {
    const conflict = status({ state: 'conflict', current, pinned: null })
    api.currentDraft.mockResolvedValue(envelope(conflict, 'broad_vpp'))
    api.restorePreview.mockResolvedValue(restorePreview())
    api.restore.mockResolvedValue(envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } }), 'narrow_vpp', 4))
    const w = render()
    await flushPromises()

    const box = w.get('[data-test=legal-profile-status]')
    expect(box.text()).toContain('nonprofitTaxJ6.legalProfile.conflictTitle')
    expect(box.text()).toContain('"draft":"nonprofitTaxJ6.profiles.broad_vpp","profile":"nonprofitTaxJ6.profiles.narrow_vpp"')
    expect(w.get('[data-action=preview]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test=legal-profile-pin]').exists()).toBe(false)

    await w.get('[data-action=restore]').trigger('click')
    await w.get('[data-test=restore-preview]').trigger('click')
    await flushPromises()
    expect(api.restorePreview).toHaveBeenCalledWith(1, 7, 11, { expected_revision: 3 })
    expect(w.findAll('[data-test=restore-class]').map(item => item.text())).toEqual([
      expect.stringContaining('nonprofitTaxJ6.restore.classes.carried'), expect.stringContaining('nonprofitTaxJ6.restore.classes.review')])
    await w.get('[data-test=restore-apply]').trigger('click')
    expect(api.restore).not.toHaveBeenCalled()
    await approve(w)
    await flushPromises()
    expect(api.restore).toHaveBeenCalledWith(1, 7, 11, { expected_revision: 3, plan_hash: 'c'.repeat(64) })
    expect(toast.success).toHaveBeenCalledWith('nonprofitTaxJ6.restore.done')
    expect(api.resetDraft).not.toHaveBeenCalled()
    expect(w.find('[data-test=restore-panel]').exists()).toBe(false)
    expect((w.get('[data-test=profile-kind]').element as HTMLSelectElement).value).toBe('narrow_vpp')
    expect(w.get('[data-action=preview]').attributes('disabled')).toBeUndefined()
  })

  it('keeps the manual posture without a profile and refreshes after the profile is confirmed elsewhere', async () => {
    api.currentDraft.mockResolvedValueOnce({ draft: null, capabilities: null, legal_profile: status({}) })
    const w = render()
    await flushPromises()

    expect(w.get('[data-test=profile-kind]').attributes('disabled')).toBeUndefined()
    expect(w.get('[data-test=legal-profile-status]').text()).toContain('nonprofitTaxJ6.legalProfile.none')
    expect(w.get('[data-test=legal-profile-link]').text()).toContain('nonprofitTaxJ6.legalProfile.confirm')
    expect(w.get('[data-action=open]').attributes('disabled')).toBeDefined()

    // Návrat do záložky v KeepAlive zvýší reloadKey; profil mezitím potvrzený jinde se převezme.
    api.currentDraft.mockResolvedValueOnce({ draft: null, capabilities: null, legal_profile: status({ current }) })
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    expect(w.get('[data-test=profile-kind]').attributes('disabled')).toBeDefined()
    expect(w.get('[data-action=open]').attributes('disabled')).toBeUndefined()
  })

  it('does not show the legal profile box to read-only users', async () => {
    const w = render(false)
    await flushPromises()
    expect(api.currentDraft).not.toHaveBeenCalled()
    expect(w.find('[data-test=legal-profile-status]').exists()).toBe(false)
  })

  it('opens a documented manual draft with the locked profile by sending only the method', async () => {
    api.currentDraft.mockResolvedValue({ draft: null, capabilities: null, legal_profile: status({ current }) })
    api.openDraft.mockResolvedValue(envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } })))
    const w = render()
    await flushPromises()
    // Ruční metoda je přepínač aplikace (ToggleSwitch), ne nativní checkbox.
    const toggle = w.get('[data-test=manual-method]')
    expect(toggle.attributes('role')).toBe('switch')
    expect(toggle.attributes('aria-label')).toBe('nonprofitTaxJ6.manualMethod')
    await toggle.trigger('click')
    expect(w.get('[data-test=manual-method]').attributes('aria-checked')).toBe('true')
    expect((w.get('[data-test=profile-kind]').element as HTMLSelectElement).value).toBe('documented')
    expect((w.get('[data-test=entity-kind]').element as HTMLInputElement).value).toBe('nonprofitTaxJ6.profiles.narrow_vpp')
    const areas = w.findAll('textarea').filter(a => a.attributes('data-test') !== 'profile-evidence')
    await areas[0]!.setValue('Synthetic method basis')
    await areas[1]!.setValue('Synthetic method evidence')
    await w.get('[data-action=open]').trigger('click')
    await flushPromises()
    expect(api.openDraft).toHaveBeenCalledWith(1, 7, { method: { mode: 'documented_manual', valid_from: '2026-01-01', valid_to: '2026-12-31',
      legal_basis: 'Synthetic method basis', evidence: 'Synthetic method evidence' } })
  })

  it('offers restoring, not pinning, a manual draft that does not assert the profile posture', async () => {
    const manual = envelope(status({ state: 'conflict', current, pinnable: false }))
    manual.draft.header = { profile: { kind: 'documented', evidence: 'Synthetic' }, method: { mode: 'documented_manual', valid_from: '2026-01-01', valid_to: '2026-12-31', legal_basis: 'b', evidence: 'e' } }
    api.currentDraft.mockResolvedValue(manual)
    const w = render()
    await flushPromises()
    expect(w.get('[data-test=legal-profile-status]').text()).toContain('"draft":"nonprofitTaxJ6.profiles.documented"')
    expect(w.find('[data-action=restore]').exists()).toBe(true)
    expect(w.find('[data-test=legal-profile-pin]').exists()).toBe(false)
  })

  it('explains an SVJ module conflict without a profile and restores only after choosing the SVJ posture', async () => {
    api.currentDraft.mockResolvedValue(envelope(status({ state: 'conflict', current: null })))
    api.restorePreview.mockResolvedValue(restorePreview())
    const w = render()
    await flushPromises()
    expect(w.get('[data-test=legal-profile-status]').text()).toContain('nonprofitTaxJ6.legalProfile.svjModule')
    expect(w.get('[data-test=legal-profile-status]').text()).not.toContain('nonprofitTaxJ6.legalProfile.conflict ')
    expect(w.get('[data-action=restore]').attributes('disabled')).toBeDefined()
    await w.get('[data-test=profile-kind]').setValue('svj')
    expect(w.get('[data-action=restore]').attributes('disabled')).toBeUndefined()
    await w.get('[data-action=restore]').trigger('click')
    await w.get('[data-test=restore-preview]').trigger('click')
    await flushPromises()
    expect(api.restorePreview).toHaveBeenCalledWith(1, 7, 11, { expected_revision: 3, profile: { kind: 'svj', evidence: 'Synthetic statutes' } })
  })

  it('takes action availability from the server and lists pending carry-over proposals', async () => {
    const pending = envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } }))
    const blocked = { allowed: false, code: 'nonprofit_tax_draft_proposals_pending', message: 'x' }
    const allowed = { allowed: true, code: null, message: null }
    pending.capabilities = { ...pending.capabilities, can_preview: false, can_confirm: false, pending_proposals: 1, source_stale: false,
      actions: { open: allowed, restore: blocked, reset: allowed, pin: blocked, preview: blocked, confirm: blocked, resolve: allowed, group: blocked } }
    api.currentDraft.mockResolvedValue(pending)
    api.proposals.mockResolvedValue({ draft: pending.draft, rows: [{ record_kind: 'decision', record_key: 'line:5', candidate_key: 'line:5',
      reason: 'changed', payload: { title: 'business' }, detail: { row: null, title: 'business' }, created_revision: 3 }], after: null })
    api.resolveProposals.mockResolvedValue(envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } }), 'narrow_vpp', 4))
    const w = render()
    await flushPromises()

    expect(w.get('[data-action=preview]').attributes('disabled')).toBeDefined()
    expect(w.get('[data-action=restore]').attributes('disabled')).toBeDefined()
    expect(w.findAll('[data-test=carry-proposal]')).toHaveLength(1)
    await w.get('[data-test=carry-proposal-apply]').trigger('click')
    expect(w.get('[data-dialog]').attributes('data-variant')).toBe('success')
    expect(api.resolveProposals).not.toHaveBeenCalled()
    await approve(w)
    await flushPromises()
    expect(toast.success).toHaveBeenCalledWith('nonprofitTaxJ6.proposals.applied {"count":1}')
    expect(api.resolveProposals).toHaveBeenCalledWith(1, 7, 11, { expected_revision: 3, apply: [{ record_kind: 'decision', record_key: 'line:5' }], dismiss: [] })
    expect(w.find('[data-test=carry-proposals]').exists()).toBe(false)
    expect(w.get('[data-action=preview]').attributes('disabled')).toBeUndefined()
  })

  it('waits with the overview reload until the carry-over proposals are resolved', async () => {
    const pending = envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } }))
    pending.capabilities = { ...pending.capabilities, pending_proposals: 1 }
    api.currentDraft.mockResolvedValue(pending)
    api.proposals.mockResolvedValue({ draft: pending.draft, rows: [{ record_kind: 'decision', record_key: 'line:5', candidate_key: 'line:5',
      reason: 'changed', payload: { title: 'business' }, detail: { row: null, title: 'business' }, created_revision: 3 }], after: null })
    let resolve!: (value: unknown) => void
    api.resolveProposals.mockImplementationOnce(() => new Promise(done => { resolve = done }))
    const w = render()
    await flushPromises()
    await w.get('[data-test=carry-proposal-apply]').trigger('click')
    await approve(w)
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    expect(api.periodSummary).toHaveBeenCalledTimes(1)
    const next = envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } }), 'narrow_vpp', 4)
    api.currentDraft.mockResolvedValue(next)
    resolve(next)
    await flushPromises()
    expect(toast.success).toHaveBeenCalledWith('nonprofitTaxJ6.proposals.applied {"count":1}')
    expect(api.periodSummary).toHaveBeenCalledTimes(2)
  })

  it('recommends restoring when the sources changed since the draft was captured', async () => {
    const changed = envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } }))
    changed.capabilities = { ...changed.capabilities, source_stale: true }
    api.currentDraft.mockResolvedValue(changed)
    const w = render()
    await flushPromises()
    expect(w.get('[data-test=source-stale]').text()).toContain('nonprofitTaxJ6.restore.staleSources')
    // Koncept dostal otisk podkladů z přehledu období (bez druhého průchodu podkladů na serveru).
    expect(api.currentDraft).toHaveBeenCalledWith(1, 7, 'h')
    expect(w.get('[data-action=preview]').attributes('disabled')).toBeDefined()
    await w.get('[data-action=restore]').trigger('click')
    expect(w.find('[data-test=restore-panel]').exists()).toBe(true)
    // Review FE5: přehled jiného období nebo návrat do záložky panel zavře.
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    expect(w.find('[data-test=restore-panel]').exists()).toBe(false)
  })

  it('keeps the changed-sources state after a draft mutation whose response does not determine it', async () => {
    const pinnedNow = status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } })
    const changed = envelope(pinnedNow)
    changed.capabilities = { ...changed.capabilities, source_stale: true, pending_proposals: 1 }
    api.currentDraft.mockResolvedValue(changed)
    api.proposals.mockResolvedValue({ draft: changed.draft, rows: [{ record_kind: 'decision', record_key: 'line:5', candidate_key: 'line:5',
      reason: 'changed', payload: { title: 'business' }, detail: { row: null, title: 'business' }, created_revision: 3 }], after: null })
    const resolved = envelope(pinnedNow, 'narrow_vpp', 4)
    resolved.capabilities = { ...resolved.capabilities, source_stale: null, pending_proposals: 0 }
    api.resolveProposals.mockResolvedValue(resolved)
    const w = render()
    await flushPromises()
    await w.get('[data-test=carry-proposal-apply]').trigger('click')
    await approve(w)
    await flushPromises()
    expect(w.find('[data-test=carry-proposals]').exists()).toBe(false)
    expect(w.find('[data-test=source-stale]').exists()).toBe(true)
    expect(w.get('[data-action=preview]').attributes('disabled')).toBeDefined()
  })

  it('offers a recommended restore once, as the main action, and the warnings are text only', async () => {
    const changed = envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } }))
    changed.capabilities = { ...changed.capabilities, source_stale: true }
    api.currentDraft.mockResolvedValueOnce(envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } })))
      .mockResolvedValueOnce(changed).mockResolvedValueOnce(envelope(status({ state: 'conflict', current, pinned: null }), 'broad_vpp'))
    const w = render()
    await flushPromises()
    // Bez důvodu k obnově zůstává v nabídce „…“ a hlavní krok je náhled.
    expect(w.get('[data-action=restore]').attributes('data-tier')).toBe('overflow')
    expect(w.get('[data-action=preview]').attributes('data-tier')).toBe('primary')
    for (const [reloadKey, box] of [[1, 'source-stale'], [2, 'legal-profile-status']] as const) {
      await w.setProps({ reloadKey })
      await flushPromises()
      expect(w.get('[data-action=restore]').attributes('data-tier')).toBe('primary')
      expect(w.get('[data-action=preview]').attributes('data-tier')).toBe('secondary')
      expect(w.get(`[data-test=${box}]`).findAll('button')).toHaveLength(0)
      expect(w.findAll('button').filter(button => button.text() === 'nonprofitTaxJ6.restore.open')).toHaveLength(1)
    }
  })

  it('does not make a restore the server refuses the main action', async () => {
    const pending = envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } }))
    const allowed = { allowed: true, code: null, message: null }
    const refused = { allowed: false, code: 'nonprofit_tax_draft_proposals_pending', message: 'Nevyřízené návrhy.' }
    pending.capabilities = { ...pending.capabilities, source_stale: true,
      actions: { open: allowed, restore: refused, reset: allowed, pin: refused, preview: refused, confirm: refused, resolve: allowed, group: refused } }
    api.currentDraft.mockResolvedValue(pending)
    const w = render()
    await flushPromises()
    expect(w.get('[data-action=restore]').attributes('data-tier')).toBe('secondary')
    expect(w.get('[data-action=restore]').attributes('data-reason')).toBe('Nevyřízené návrhy.')
  })

  it('does not offer pinning the profile while the restore, which takes the revision over, is recommended', async () => {
    const outdated = envelope(status({ state: 'pinned_same_kind_outdated', current, pinned: { id: 30, revision_no: 1 }, pinnable: true }))
    outdated.capabilities = { ...outdated.capabilities, source_stale: true }
    api.currentDraft.mockResolvedValue(outdated)
    const w = render()
    await flushPromises()
    expect(w.find('[data-test=legal-profile-pin]').exists()).toBe(false)
    // Text nesmí radit k připnutí, které není v nabídce.
    expect(w.get('[data-test=legal-profile-status]').text()).toContain('nonprofitTaxJ6.legalProfile.outdatedRestore {"pinned":1,"current":2}')
  })

  it('reports a failed restore through the workspace with the translated reason and drops the stale preview', async () => {
    const conflict = envelope(status({ state: 'conflict', current, pinned: null }), 'broad_vpp')
    api.currentDraft.mockResolvedValue(conflict)
    api.restorePreview.mockResolvedValue(restorePreview())
    api.restore.mockRejectedValue({ response: { status: 409, data: { error: { code: 'nonprofit_tax_restore_plan_changed', message: 'Česká hláška serveru.' } } } })
    const w = render()
    await flushPromises()
    await w.get('[data-action=restore]').trigger('click')
    await w.get('[data-test=restore-preview]').trigger('click')
    await flushPromises()
    await w.get('[data-test=restore-apply]').trigger('click')
    await approve(w)
    await flushPromises()
    expect(w.get('[role=alert]').text()).toBe('nonprofitTaxJ6.errors.nonprofit_tax_restore_plan_changed')
    expect(toast.success).not.toHaveBeenCalled()
    expect(w.find('[data-test=restore-apply]').exists()).toBe(false)
    expect(w.find('[data-test=restore-preview]').exists()).toBe(true)
  })

  it('keeps the other draft actions disabled while the restore runs', async () => {
    api.currentDraft.mockResolvedValue(envelope(status({ state: 'conflict', current, pinned: null }), 'broad_vpp'))
    api.restorePreview.mockResolvedValue(restorePreview())
    let finish: (value: J6DraftEnvelope) => void = () => {}
    api.restore.mockImplementation(() => new Promise((resolve) => { finish = resolve }))
    const w = render()
    await flushPromises()
    await w.get('[data-action=restore]').trigger('click')
    await w.get('[data-test=restore-preview]').trigger('click')
    await flushPromises()
    await w.get('[data-test=restore-apply]').trigger('click')
    await approve(w)
    expect(w.get('[data-action=reset]').attributes('disabled')).toBeDefined()
    finish(envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } }), 'narrow_vpp', 4))
    await flushPromises()
    expect(w.get('[data-action=reset]').attributes('disabled')).toBeUndefined()
  })

  it('drops the restore preview when the posture in the form changes', async () => {
    api.currentDraft.mockResolvedValue(envelope(status({ state: 'conflict', current: null })))
    api.restorePreview.mockResolvedValue(restorePreview())
    const w = render()
    await flushPromises()
    await w.get('[data-test=profile-kind]').setValue('svj')
    await w.get('[data-action=restore]').trigger('click')
    await w.get('[data-test=restore-preview]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test=restore-apply]').exists()).toBe(true)
    await w.get('[data-test=profile-evidence]').setValue('Jiné syntetické prohlášení')
    expect(w.find('[data-test=restore-apply]').exists()).toBe(false)
  })

  it('restores a manual draft with its method and requires the SVJ identity under the SVJ module', async () => {
    const method = { mode: 'documented_manual' as const, valid_from: '2026-01-01', valid_to: '2026-12-31', legal_basis: 'b', evidence: 'e' }
    const manual = envelope(status({ state: 'conflict', current: null }))
    manual.draft.header = { profile: { kind: 'documented', evidence: 'Synthetic' }, method }
    api.currentDraft.mockResolvedValue(manual)
    api.restorePreview.mockResolvedValue(restorePreview())
    const w = render()
    await flushPromises()
    // Ruční metoda: modul vyžaduje doložený druh organizace SVJ; formulář ho předvyplní jako server.
    expect((w.get('[data-test=profile-kind]').element as HTMLSelectElement).value).toBe('documented')
    expect((w.get('[data-test=entity-kind]').element as HTMLInputElement).value).toBe('svj')
    expect(w.get('[data-action=restore]').attributes('disabled')).toBeUndefined()
    // Vědomě: „Začít znovu“ (v nabídce …, s potvrzením) použije stejnou doplněnou identitu jako obnova.
    expect(w.get('[data-action=reset]').attributes('disabled')).toBeUndefined()
    // Samotné postavení SVJ bez doloženého druhu organizace obnovu nepustí.
    await w.get('[data-test=profile-kind]').setValue('svj')
    expect(w.get('[data-action=restore]').attributes('disabled')).toBeDefined()
    await w.get('[data-test=profile-kind]').setValue('documented')
    await w.get('[data-test=entity-kind]').setValue('svj')
    await w.get('[data-action=restore]').trigger('click')
    await w.get('[data-test=restore-preview]').trigger('click')
    await flushPromises()
    expect(api.restorePreview).toHaveBeenCalledWith(1, 7, 11, { expected_revision: 3,
      profile: { kind: 'documented', evidence: 'Synthetic', entity_kind: 'svj' }, method })
  })

  it('does not overwrite another documented organisation type of a manual draft under the SVJ module', async () => {
    const manual = envelope(status({ state: 'conflict', current: null }))
    manual.draft.header = { profile: { kind: 'documented', evidence: 'Synthetic', entity_kind: 'non_vpp' },
      method: { mode: 'documented_manual', valid_from: '2026-01-01', valid_to: '2026-12-31', legal_basis: 'b', evidence: 'e' } }
    api.currentDraft.mockResolvedValue(manual)
    const w = render()
    await flushPromises()
    expect((w.get('[data-test=entity-kind]').element as HTMLInputElement).value).toBe('non_vpp')
    expect(w.get('[data-action=restore]').attributes('disabled')).toBeDefined()
  })

  it('shows why the server refuses an action and disables opening a draft the server would refuse', async () => {
    const blocked = { allowed: false, code: 'nonprofit_tax_period_locked', message: 'Zamčeno.' }
    api.currentDraft.mockResolvedValue({ draft: null, capabilities: null, legal_profile: status({ current }),
      actions: { open: blocked, restore: blocked, reset: blocked, pin: blocked, preview: blocked, confirm: blocked, resolve: blocked } })
    const w = render()
    await flushPromises()
    expect(w.get('[data-action=open]').attributes('disabled')).toBeDefined()
  })

  it('applies or discards the shown proposals in batches the server accepts and labels pools', async () => {
    const pending = envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } }))
    pending.capabilities = { ...pending.capabilities, pending_proposals: 501 }
    api.currentDraft.mockResolvedValue(pending)
    const rows: J6Proposal[] = Array.from({ length: 501 }, (_, i) => ({ record_kind: 'decision' as const, record_key: 'line:' + (i + 1), candidate_key: null,
      reason: 'vanished', payload: {}, detail: { row: null }, created_revision: 3 }))
    rows[0] = { record_kind: 'pool', record_key: 'revenue|line:9', candidate_key: 'revenue|line:9', reason: 'pool_member_changed', payload: {}, detail: { row: null }, created_revision: 3 }
    api.proposals.mockResolvedValue({ draft: pending.draft, rows, after: null })
    api.resolveProposals.mockResolvedValue(envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } }), 'narrow_vpp', 4))
    const w = render()
    await flushPromises()
    expect(w.findAll('[data-test=carry-proposal-label]')[0]!.text()).toContain('nonprofitTaxJ6.funding.poolKinds.revenue')
    await w.get('[data-test=carry-proposal-dismiss-page]').trigger('click')
    // Zahození je nevratné: dialog v nebezpečné barvě a s počtem zahazovaných návrhů.
    expect(w.get('[data-dialog]').attributes('data-variant')).toBe('danger')
    expect(w.get('[data-dialog] [data-test=confirm-message]').text()).toBe('nonprofitTaxJ6.proposals.dismissConfirm {"count":500}')
    await approve(w)
    await flushPromises()
    expect(api.resolveProposals.mock.calls[0]![3].dismiss).toHaveLength(500)
  })

  it('reloads the legal profile when the server reports a posture mismatch', async () => {
    api.currentDraft.mockResolvedValueOnce({ draft: null, capabilities: null, legal_profile: status({}) })
      .mockResolvedValueOnce({ draft: null, capabilities: null, legal_profile: status({ current }) })
    api.openDraft.mockRejectedValue({ response: { status: 422, data: { error: { code: 'nonprofit_tax_legal_profile_mismatch', message: 'x' } } } })
    const w = render()
    await flushPromises()
    await w.get('[data-test=profile-kind]').setValue('broad_vpp')
    await w.get('[data-test=profile-evidence]').setValue('Synthetic')
    await w.get('[data-action=open]').trigger('click')
    await flushPromises()
    expect(w.text()).toContain('nonprofitTaxJ6.errors.nonprofit_tax_legal_profile_mismatch')
    expect(api.currentDraft).toHaveBeenCalledTimes(2)
    // Obnova stavu profilu posílá otisk podkladů z přehledu (server je kvůli zastarání neprochází znovu).
    expect(api.currentDraft).toHaveBeenLastCalledWith(1, 7, 'h')
    expect(w.get('[data-test=profile-kind]').attributes('disabled')).toBeDefined()
    expect((w.get('[data-test=profile-kind]').element as HTMLSelectElement).value).toBe('narrow_vpp')
  })

  it('keeps opening disabled while the legal profile state is unknown', async () => {
    api.currentDraft.mockRejectedValue({ response: { status: 503, data: { error: { code: 'unavailable', message: 'down' } } } })
    const w = render()
    await flushPromises()
    expect(w.get('[role=alert]').text()).toContain('down')
    expect(w.get('[data-action=open]').attributes('disabled')).toBeDefined()
  })

  it('shows the profile revision of the latest confirmed assessment and an unavailable profile', async () => {
    api.periodSummary.mockResolvedValue({ source: { header: { period, ruleset: 'r' }, input_hash: 'h', row_count: 0, finding_count: 0 },
      latest: { id: 9, revision_no: 1, status: 'confirmed', created_at: '2026-12-01 10:00:00', summary: null, legal_profile: { id: 31, revision_no: 2, record_hash: 'c'.repeat(64) } } })
    api.currentDraft.mockResolvedValue(envelope(status({ state: 'unavailable', error: { code: 'nonprofit_dppo_legal_profile_invalid', message: 'Synthetic invalid.' } })))
    const w = render()
    await flushPromises()
    expect(w.get('[data-test=latest-legal-profile]').text()).toContain('nonprofitTaxJ6.legalProfile.latest {"revision":2}')
    // Známý kód se přeloží (en nedostane českou serverovou hlášku); akce, které server odmítne, jsou vypnuté.
    expect(w.get('[data-test=legal-profile-error]').text()).toContain('nonprofitTaxJ6.legalProfile.errors.nonprofit_dppo_legal_profile_invalid')
    expect(w.get('[data-test=legal-profile-error]').text()).not.toContain('Synthetic invalid.')
    expect(w.get('[data-action=preview]').attributes('disabled')).toBeDefined()
    expect(w.get('[data-action=reset]').attributes('disabled')).toBeDefined()
  })

  it('disables opening a draft while the legal profile cannot be verified and shows an unknown reason as sent', async () => {
    api.currentDraft.mockResolvedValue({ draft: null, capabilities: null, legal_profile: status({ current, error: { code: 'synthetic_other', message: 'Synthetic reason.' } }) })
    const w = render()
    await flushPromises()
    expect(w.get('[data-test=legal-profile-error]').text()).toContain('Synthetic reason.')
    expect(w.get('[data-action=open]').attributes('disabled')).toBeDefined()
  })

  it('offers the reset in the action bar only when it fixes an SVJ module conflict', async () => {
    api.currentDraft.mockResolvedValue(envelope(status({ state: 'conflict', current: null })))
    const w = render()
    await flushPromises()
    expect(w.get('[data-action=reset]').attributes('disabled')).toBeDefined()
    await w.get('[data-test=profile-kind]').setValue('svj')
    expect(w.get('[data-action=reset]').attributes('disabled')).toBeUndefined()
  })

  it('shows the reset target in the locked posture of a conflicting draft regardless of the previous method state', async () => {
    const conflict = () => envelope(status({ state: 'conflict', current }), 'broad_vpp')
    api.currentDraft.mockResolvedValue(conflict())
    const w = render()
    await flushPromises()
    expect((w.get('[data-test=profile-kind]').element as HTMLSelectElement).value).toBe('narrow_vpp')
    expect((w.get('[data-test=profile-evidence]').element as HTMLTextAreaElement).value).toBe('')
    // Přepnutí metody tam a zpět ani nové načtení téhož konceptu výběr nezmění.
    await w.get('[data-test=manual-method]').trigger('click')
    await w.get('[data-test=manual-method]').trigger('click')
    expect(w.get('[data-test=manual-method]').attributes('aria-checked')).toBe('false')
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    expect((w.get('[data-test=profile-kind]').element as HTMLSelectElement).value).toBe('narrow_vpp')
  })

  it('locks the posture of an existing draft after a mismatch when the profile was confirmed elsewhere', async () => {
    api.currentDraft.mockResolvedValueOnce(envelope(status({ state: 'none' })))
      .mockResolvedValueOnce(envelope(status({ state: 'conflict', current })))
    api.resetDraft.mockRejectedValue({ response: { status: 422, data: { error: { code: 'nonprofit_tax_legal_profile_mismatch', message: 'x' } } } })
    const w = render()
    await flushPromises()
    await w.get('[data-test=profile-kind]').setValue('broad_vpp')
    await w.get('[data-action=reset]').trigger('click')
    await approve(w)
    await flushPromises()
    expect(w.get('[data-test=profile-kind]').attributes('disabled')).toBeDefined()
    expect((w.get('[data-test=profile-kind]').element as HTMLSelectElement).value).toBe('narrow_vpp')
  })

  it('does not carry the posture adopted from another period profile into a period without a profile', async () => {
    api.currentDraft.mockResolvedValueOnce({ draft: null, capabilities: null, legal_profile: status({ current }) })
      .mockResolvedValueOnce({ draft: null, capabilities: null, legal_profile: status({}) })
    const w = render()
    await flushPromises()
    expect((w.get('[data-test=profile-kind]').element as HTMLSelectElement).value).toBe('narrow_vpp')
    await w.setProps({ periodId: 8, reloadKey: 1 })
    await flushPromises()
    expect(w.get('[data-test=profile-kind]').attributes('disabled')).toBeUndefined()
    expect((w.get('[data-test=profile-kind]').element as HTMLSelectElement).value).toBe('')
    expect(w.get('[data-action=open]').attributes('disabled')).toBeDefined()
  })

  it('keeps a typed manual posture when the same period reloads', async () => {
    api.currentDraft.mockResolvedValue({ draft: null, capabilities: null, legal_profile: status({}) })
    const w = render()
    await flushPromises()
    await w.get('[data-test=profile-kind]').setValue('broad_vpp')
    await w.get('[data-test=profile-evidence]').setValue('Synthetic typed evidence')
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    expect((w.get('[data-test=profile-kind]').element as HTMLSelectElement).value).toBe('broad_vpp')
    expect((w.get('[data-test=profile-evidence]').element as HTMLTextAreaElement).value).toBe('Synthetic typed evidence')
  })

  it('shows the server message of a row error together with the source row it refers to', async () => {
    api.currentDraft.mockResolvedValue(envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } })))
    api.preview.mockRejectedValue({ response: { status: 422, data: { error: { code: 'nonprofit_tax_facts_incomplete',
      message: 'Druh činnosti řádku nemá v konceptu doložení.', source_id: 'line:42', field: 'activity_kind_id',
      lines: { 'line:42': { entry_id: 9, date: '2026-05-31', document_no: 'SYN-42', description: 'Synthetic', partner: null } } } } } })
    const w = render()
    await flushPromises()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    const alert = w.get('[role=alert]').text()
    expect(alert).toContain('Druh činnosti řádku nemá v konceptu doložení.')
    // Řádek se označí čitelně (doklad, popis, datum), ne interním `line:42`.
    expect(alert).toContain('nonprofitTaxJ6.errorRow {"row":"SYN-42 · Synthetic · ')
    expect(alert).not.toContain('42"')
  })

  it('marks the draft stale instead of showing a profile state of a newer draft revision', async () => {
    const pinned = status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } })
    api.currentDraft.mockResolvedValueOnce(envelope(pinned))
      .mockResolvedValueOnce(envelope(status({ state: 'conflict', current }), 'narrow_vpp', 4))
    api.preview.mockRejectedValue({ response: { status: 409, data: { error: { code: 'nonprofit_tax_legal_profile_conflict', message: 'x' } } } })
    const w = render()
    await flushPromises()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.text()).toContain('nonprofitTaxJ6.stale')
    expect(w.get('[data-test=legal-profile-status]').text()).not.toContain('nonprofitTaxJ6.legalProfile.conflictTitle')
    // Rada k resetu by odporovala pruhu „obnovte přehled“ (reset je u zastaralého konceptu vypnutý).
    expect(w.find('[role=alert]').exists()).toBe(false)
  })

  it('discards a profile refresh that finishes after the local draft changed', async () => {
    let resolveRefresh: (value: unknown) => void = () => {}
    api.currentDraft.mockResolvedValueOnce(envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } })))
      .mockImplementationOnce(() => new Promise((resolve) => { resolveRefresh = resolve }))
    api.preview.mockRejectedValue({ response: { status: 409, data: { error: { code: 'nonprofit_tax_legal_profile_conflict', message: 'x' } } } })
    api.resetDraft.mockResolvedValue(envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } }), 'narrow_vpp', 4))
    const w = render()
    await flushPromises()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    await w.get('[data-action=reset]').trigger('click')
    await approve(w)
    await flushPromises()
    resolveRefresh(envelope(status({ state: 'conflict', current }), 'narrow_vpp', 3))
    await flushPromises()
    expect(w.text()).not.toContain('nonprofitTaxJ6.stale')
    expect(w.get('[data-action=reset]').attributes('disabled')).toBeUndefined()
    expect(w.get('[data-test=legal-profile-status]').text()).toContain('nonprofitTaxJ6.legalProfile.adopted')
  })

  it('clears the stale state when the overview reloads without a draft', async () => {
    api.currentDraft.mockResolvedValueOnce(envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } })))
      .mockResolvedValueOnce({ draft: null, capabilities: null, legal_profile: status({ current }) })
      .mockResolvedValueOnce({ draft: null, capabilities: null, legal_profile: status({ current }) })
    api.preview.mockRejectedValue({ response: { status: 409, data: { error: { code: 'nonprofit_tax_legal_profile_conflict', message: 'x' } } } })
    const w = render()
    await flushPromises()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.text()).toContain('nonprofitTaxJ6.stale')
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    expect(w.text()).not.toContain('nonprofitTaxJ6.stale')
  })

  it('does not ask to repeat a mismatched action when the draft turned out stale', async () => {
    api.currentDraft.mockResolvedValueOnce(envelope(status({ state: 'none' })))
      .mockResolvedValueOnce(envelope(status({ state: 'conflict', current }), 'narrow_vpp', 4))
    api.resetDraft.mockRejectedValue({ response: { status: 422, data: { error: { code: 'nonprofit_tax_legal_profile_mismatch', message: 'Synthetic mismatch.' } } } })
    const w = render()
    await flushPromises()
    await w.get('[data-test=profile-kind]').setValue('broad_vpp')
    await w.get('[data-action=reset]').trigger('click')
    await approve(w)
    await flushPromises()
    expect(w.text()).toContain('nonprofitTaxJ6.stale')
    expect(w.find('[role=alert]').exists()).toBe(false)
  })

  it('asks to reload the overview after a mismatch when the profile state cannot be refreshed', async () => {
    api.currentDraft.mockResolvedValueOnce({ draft: null, capabilities: null, legal_profile: status({}) })
      .mockRejectedValueOnce({ response: { status: 503, data: { error: { code: 'unavailable', message: 'down' } } } })
    api.openDraft.mockRejectedValue({ response: { status: 422, data: { error: { code: 'nonprofit_tax_legal_profile_mismatch', message: 'Synthetic mismatch.' } } } })
    const w = render()
    await flushPromises()
    await w.get('[data-test=profile-kind]').setValue('broad_vpp')
    await w.get('[data-test=profile-evidence]').setValue('Synthetic')
    await w.get('[data-action=open]').trigger('click')
    await flushPromises()
    expect(w.get('[role=alert]').text()).toContain('nonprofitTaxJ6.legalProfile.refreshFailed')
    expect(w.get('[role=alert]').text()).not.toContain('Synthetic mismatch.')
  })

  it('ignores a late profile refresh after the overview reloaded the same draft revision', async () => {
    let resolveRefresh: (value: unknown) => void = () => {}
    const pinned = status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } })
    api.currentDraft.mockResolvedValueOnce(envelope(pinned))
      .mockImplementationOnce(() => new Promise((resolve) => { resolveRefresh = resolve }))
      .mockResolvedValueOnce(envelope(status({ state: 'conflict', current })))
    api.preview.mockRejectedValue({ response: { status: 409, data: { error: { code: 'nonprofit_tax_legal_profile_conflict', message: 'x' } } } })
    const w = render()
    await flushPromises()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    resolveRefresh(envelope(pinned))
    await flushPromises()
    expect(w.find('[role=alert]').exists()).toBe(false)
    expect(w.get('[data-test=legal-profile-status]').text()).toContain('nonprofitTaxJ6.legalProfile.conflictTitle')
  })

  it('keeps the history reload notice when an earlier profile refresh finishes later', async () => {
    let rejectRefresh: (value: unknown) => void = () => {}
    // Selhaná obnova po nesouladu nepřepíše novější hlášku o přenačtené historii.
    api.history.mockResolvedValueOnce({ head: { assessment_id: null, revision_no: 0, status: null, legal_status: { kind: null, unprovable: false, conflict: null, manual: false } }, rows: [], after: 'cursor-1' })
      .mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_cursor_stale', message: 'x' } } } })
    api.currentDraft.mockResolvedValueOnce({ draft: null, capabilities: null, legal_profile: status({}) })
      .mockImplementationOnce(() => new Promise((_, reject) => { rejectRefresh = reject }))
    api.openDraft.mockRejectedValue({ response: { status: 422, data: { error: { code: 'nonprofit_tax_legal_profile_mismatch', message: 'x' } } } })
    const w = render()
    await flushPromises()
    await w.get('[data-test=profile-kind]').setValue('broad_vpp')
    await w.get('[data-test=profile-evidence]').setValue('Synthetic')
    await w.get('[data-action=open]').trigger('click')
    await flushPromises()
    await w.get('[data-test=history-next]').trigger('click')
    await flushPromises()
    expect(w.get('[role=alert]').text()).toContain('nonprofitTaxJ6.historyChanged')
    rejectRefresh({ response: { status: 503, data: { error: { code: 'unavailable', message: 'down' } } } })
    await flushPromises()
    expect(w.get('[role=alert]').text()).toContain('nonprofitTaxJ6.historyChanged')
  })

  it('applies a profile refresh that finishes after paging the history', async () => {
    let resolveRefresh: (value: unknown) => void = () => {}
    api.history.mockResolvedValueOnce({ head: { assessment_id: null, revision_no: 0, status: null, legal_status: { kind: null, unprovable: false, conflict: null, manual: false } }, rows: [], after: 'cursor-1' })
      .mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_cursor_stale', message: 'x' } } } })
    api.currentDraft.mockResolvedValueOnce({ draft: null, capabilities: null, legal_profile: status({}) })
      .mockImplementationOnce(() => new Promise((resolve) => { resolveRefresh = resolve }))
    api.openDraft.mockRejectedValue({ response: { status: 422, data: { error: { code: 'nonprofit_tax_legal_profile_mismatch', message: 'x' } } } })
    const w = render()
    await flushPromises()
    await w.get('[data-test=profile-kind]').setValue('broad_vpp')
    await w.get('[data-test=profile-evidence]').setValue('Synthetic')
    await w.get('[data-action=open]').trigger('click')
    await flushPromises()
    await w.get('[data-test=history-next]').trigger('click')
    await flushPromises()
    resolveRefresh({ draft: null, capabilities: null, legal_profile: status({ current }) })
    await flushPromises()
    expect(w.get('[role=alert]').text()).toContain('nonprofitTaxJ6.historyChanged')
    expect(w.get('[data-test=profile-kind]').attributes('disabled')).toBeDefined()
    expect((w.get('[data-test=profile-kind]').element as HTMLSelectElement).value).toBe('narrow_vpp')
  })

  it('keeps the translated missing-profile message when the profile state cannot be refreshed', async () => {
    api.currentDraft.mockResolvedValueOnce(envelope(status({ state: 'pinned_same_kind_outdated', current, pinned: { id: 30, revision_no: 1 }, pinnable: true })))
      .mockRejectedValueOnce({ response: { status: 503, data: { error: { code: 'unavailable', message: 'down' } } } })
    api.pinLegalProfile.mockRejectedValue({ response: { status: 409, data: { error: { code: 'nonprofit_tax_legal_profile_missing', message: 'Synthetic missing.' } } } })
    const w = render()
    await flushPromises()
    await w.get('[data-test=legal-profile-pin]').trigger('click')
    await flushPromises()
    expect(w.get('[role=alert]').text()).toContain('nonprofitTaxJ6.errors.nonprofit_tax_legal_profile_missing')
    expect(w.get('[role=alert]').text()).not.toContain('Synthetic missing.')
  })

  it('sends one reset for a double click', async () => {
    let resolveReset: (value: unknown) => void = () => {}
    api.currentDraft.mockResolvedValue(envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } })))
    api.resetDraft.mockImplementation(() => new Promise((resolve) => { resolveReset = resolve }))
    const w = render()
    await flushPromises()
    await w.get('[data-action=reset]').trigger('click')
    // „Začít znovu“ zahodí rozpracovaná data: potvrzuje se nebezpečnou akcí v dialogu aplikace.
    const dialog = w.get('[data-dialog]')
    expect(dialog.attributes('data-variant')).toBe('danger')
    expect(dialog.attributes('data-title')).toBe('nonprofitTaxJ6.resetTitle')
    expect(dialog.get('[data-test=confirm-message]').text()).toBe('nonprofitTaxJ6.resetWarning')
    expect(api.resetDraft).not.toHaveBeenCalled()
    await approve(w)
    expect(w.get('[data-action=reset]').attributes('disabled')).toBeDefined()
    expect(w.get('[data-dialog] [data-test=confirm-ok]').attributes('disabled')).toBeDefined()
    // Druhé potvrzení během běžícího resetu nic neodešle (tlačítko i akce jsou zablokované).
    await w.get('[data-dialog] [data-test=confirm-ok]').trigger('click')
    await w.get('[data-action=reset]').trigger('click')
    expect(api.resetDraft).toHaveBeenCalledTimes(1)
    resolveReset(envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } }), 'narrow_vpp', 4))
    await flushPromises()
  })

  it('clears an earlier error after a successful reset', async () => {
    api.currentDraft.mockResolvedValueOnce(envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } })))
      .mockRejectedValueOnce({ response: { status: 503, data: { error: { code: 'unavailable', message: 'down' } } } })
    api.preview.mockRejectedValue({ response: { status: 409, data: { error: { code: 'nonprofit_tax_legal_profile_conflict', message: 'x' } } } })
    api.resetDraft.mockResolvedValue(envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } }), 'narrow_vpp', 4))
    const w = render()
    await flushPromises()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.find('[role=alert]').exists()).toBe(true)
    await w.get('[data-action=reset]').trigger('click')
    await approve(w)
    await flushPromises()
    expect(api.resetDraft).toHaveBeenCalled()
    expect(w.find('[role=alert]').exists()).toBe(false)
  })

  it('ignores a profile refresh that finishes after switching the period', async () => {
    let resolveRefresh: (value: unknown) => void = () => {}
    api.currentDraft.mockResolvedValueOnce({ draft: null, capabilities: null, legal_profile: status({}) })
      .mockImplementationOnce(() => new Promise((resolve) => { resolveRefresh = resolve }))
      .mockResolvedValueOnce({ draft: null, capabilities: null, legal_profile: status({}) })
    api.openDraft.mockRejectedValue({ response: { status: 422, data: { error: { code: 'nonprofit_tax_legal_profile_mismatch', message: 'x' } } } })
    const w = render()
    await flushPromises()
    await w.get('[data-test=profile-kind]').setValue('broad_vpp')
    await w.get('[data-test=profile-evidence]').setValue('Synthetic')
    await w.get('[data-action=open]').trigger('click')
    await flushPromises()
    await w.setProps({ periodId: 8 })
    await flushPromises()
    resolveRefresh({ draft: null, capabilities: null, legal_profile: status({ current }) })
    await flushPromises()
    expect(w.get('[data-test=profile-kind]').attributes('disabled')).toBeUndefined()
    expect(w.get('[data-test=legal-profile-status]').text()).toContain('nonprofitTaxJ6.legalProfile.none')
  })

  it('explains a posture conflict from the server only in the profile box', async () => {
    api.currentDraft.mockResolvedValueOnce(envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } })))
      .mockResolvedValueOnce(envelope(status({ state: 'conflict', current: { ...current, kind: 'broad_vpp' } })))
    api.preview.mockRejectedValue({ response: { status: 409, data: { error: { code: 'nonprofit_tax_legal_profile_conflict', message: 'x' } } } })
    const w = render()
    await flushPromises()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.get('[data-test=legal-profile-status]').text()).toContain('nonprofitTaxJ6.legalProfile.conflictTitle')
    expect(w.find('[role=alert]').exists()).toBe(false)
  })

  it('keeps the conflict error in the alert when the profile state cannot be refreshed', async () => {
    api.currentDraft.mockResolvedValueOnce(envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } })))
      .mockRejectedValueOnce({ response: { status: 503, data: { error: { code: 'unavailable', message: 'down' } } } })
    api.preview.mockRejectedValue({ response: { status: 409, data: { error: { code: 'nonprofit_tax_legal_profile_conflict', message: 'x' } } } })
    const w = render()
    await flushPromises()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.get('[role=alert]').text()).toContain('nonprofitTaxJ6.errors.nonprofit_tax_legal_profile_conflict')
  })

  // obnovení přehledu uprostřed náhledu obnovy panel odpojí; pracovní plocha nesmí zůstat zablokovaná.
  it('releases the busy state when the overview reloads during a restore preview', async () => {
    api.currentDraft.mockResolvedValue(envelope(status({ state: 'conflict', current, pinned: null }), 'broad_vpp'))
    api.restorePreview.mockImplementation(() => new Promise(() => {}))
    const w = render()
    await flushPromises()
    await w.get('[data-action=restore]').trigger('click')
    await w.get('[data-test=restore-preview]').trigger('click')
    await flushPromises()
    expect(w.get('[data-action=reset]').attributes('disabled')).toBeDefined()
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    expect(w.find('[data-test=restore-preview]').exists()).toBe(false)
    expect(w.get('[data-action=reset]').attributes('disabled')).toBeUndefined()
  })

  // návrhy přenosu se řídí dostupností vyřízení ze serveru (zamčené období) a ukážou důvod.
  it('disables resolving carry-over proposals the server would refuse and shows why', async () => {
    const pending = envelope(status({ state: 'pinned_current', current, pinned: { id: 31, revision_no: 2 } }))
    const locked = { allowed: false, code: 'nonprofit_tax_period_locked', message: 'Zamčeno.' }
    pending.capabilities = { ...pending.capabilities, can_preview: false, can_confirm: false, pending_proposals: 1, source_stale: false,
      actions: { open: locked, restore: locked, reset: locked, pin: locked, preview: locked, confirm: locked, resolve: locked, group: locked } }
    api.currentDraft.mockResolvedValue(pending)
    api.proposals.mockResolvedValue({ draft: pending.draft, rows: [{ record_kind: 'decision', record_key: 'line:5', candidate_key: 'line:5',
      reason: 'changed', payload: { title: 'business' }, detail: { row: null, title: 'business' }, created_revision: 3 }], after: null })
    const w = render()
    await flushPromises()
    expect(w.get('[data-test=carry-proposal-apply]').attributes('disabled')).toBeDefined()
    expect(w.get('[data-test=carry-proposal-dismiss]').attributes('disabled')).toBeDefined()
    expect(w.get('[data-test=carry-proposals-reason]').text()).toBe('Zamčeno.')
  })

  // připnutí, které server zrovna nepustí, zůstane vidět vypnuté s důvodem místo rady bez tlačítka.
  it('keeps the pin visible but disabled with the server reason', async () => {
    const outdated = envelope(status({ state: 'pinned_same_kind_outdated', current, pinned: { id: 30, revision_no: 1 }, pinnable: true }))
    const allowed = { allowed: true, code: null, message: null }
    const pending = { allowed: false, code: 'nonprofit_tax_draft_proposals_pending', message: 'Nevyřízené návrhy.' }
    outdated.capabilities = { ...outdated.capabilities, pending_proposals: 0, source_stale: false,
      actions: { open: allowed, restore: allowed, reset: allowed, pin: pending, preview: allowed, confirm: allowed, resolve: allowed, group: pending } }
    api.currentDraft.mockResolvedValue(outdated)
    const w = render()
    await flushPromises()
    expect(w.get('[data-test=legal-profile-pin]').attributes('disabled')).toBeDefined()
    expect(w.get('[data-test=legal-profile-pin-reason]').text()).toBe('Nevyřízené návrhy.')
  })

  // druh organizace se vybírá ze stejného výčtu jako na serveru; obnova bez SVJ řekne proč.
  it('offers only supported organisation types and explains why restoring waits for the SVJ posture', async () => {
    const manual = envelope(status({ state: 'conflict', current: null }))
    manual.draft.header = { profile: { kind: 'documented', evidence: 'Synthetic', entity_kind: 'non_vpp' },
      method: { mode: 'documented_manual', valid_from: '2026-01-01', valid_to: '2026-12-31', legal_basis: 'b', evidence: 'e' } }
    api.currentDraft.mockResolvedValue(manual)
    const w = render()
    await flushPromises()
    const select = w.get('[data-test=entity-kind]')
    expect(select.element.tagName).toBe('SELECT')
    expect(select.findAll('option').map(o => o.attributes('value'))).toEqual(['', 'narrow_vpp', 'broad_vpp', 'non_vpp', 'svj'])
    expect(w.get('[data-action=restore]').attributes('data-reason')).toBe('nonprofitTaxJ6.restore.needsSvj')
    expect(w.get('[data-action=restore]').attributes('data-tier')).toBe('secondary')
    await select.setValue('svj')
    expect(w.get('[data-action=restore]').attributes('disabled')).toBeUndefined()
    expect(w.get('[data-action=restore]').attributes('data-reason')).toBeUndefined()
    expect(w.get('[data-action=restore]').attributes('data-tier')).toBe('primary')
  })

  // bez konceptu i profilu se zapnutým modulem SVJ formulář předvyplní SVJ a jiné postavení nezaloží.
  it('preselects the SVJ posture without a draft under the SVJ module and explains why another one cannot be opened', async () => {
    const allowed = { allowed: true, code: null, message: null }
    api.currentDraft.mockResolvedValue({ draft: null, capabilities: null,
      actions: { open: allowed, restore: allowed, reset: allowed, pin: allowed, preview: allowed, confirm: allowed, resolve: allowed },
      legal_profile: status({ svj_module: true }) })
    const w = render()
    await flushPromises()
    expect((w.get('[data-test=profile-kind]').element as HTMLSelectElement).value).toBe('svj')
    await w.get('[data-test=profile-evidence]').setValue('Syntetické prohlášení')
    expect(w.get('[data-action=open]').attributes('disabled')).toBeUndefined()
    await w.get('[data-test=profile-kind]').setValue('non_vpp')
    expect(w.get('[data-action=open]').attributes('disabled')).toBeDefined()
  })

  it('preselects the documented SVJ identity for the manual method without a draft under the SVJ module', async () => {
    const allowed = { allowed: true, code: null, message: null }
    api.currentDraft.mockResolvedValue({ draft: null, capabilities: null,
      actions: { open: allowed, restore: allowed, reset: allowed, pin: allowed, preview: allowed, confirm: allowed, resolve: allowed },
      legal_profile: status({ svj_module: true }) })
    const w = render()
    await flushPromises()
    await w.get('[data-test=manual-method]').trigger('click')
    await w.get('[data-test=profile-kind]').setValue('')
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    expect((w.get('[data-test=profile-kind]').element as HTMLSelectElement).value).toBe('documented')
    expect((w.get('[data-test=entity-kind]').element as HTMLSelectElement).value).toBe('svj')
  })
})
