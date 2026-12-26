import { useToast } from '@/composables/useToast'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import J6AssessmentWorkspace from '../J6AssessmentWorkspace.vue'

const api = vi.hoisted(() => ({
  periodSummary: vi.fn(), preview: vi.fn(), history: vi.fn(), currentDraft: vi.fn(), draftSource: vi.fn(), activities: vi.fn(), decisions: vi.fn(), proposals: vi.fn(), sourceGroups: vi.fn(), getDraft: vi.fn(),
}))
const records = vi.hoisted(() => ({ plan: vi.fn(), write: vi.fn(), list: vi.fn() }))
vi.mock('@/api/nonprofitTaxPeriodRecords', () => ({ nonprofitTaxPeriodRecordsApi: records }))
vi.mock('@/api/nonprofitTaxPeriodFunding', () => ({ nonprofitTaxPeriodFundingApi: { plan: () => Promise.resolve({ counts: {}, items: [], entries: [], item_count: 0, changes: 0, replaceable: 0, revision: 4, head: 9, check: 'f' }) } }))
const router = vi.hoisted(() => ({ replace: vi.fn() }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: api }))
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: () => Promise.resolve([]) } }))
vi.mock('@/api/dimensions', () => ({ dimensionsApi: { overview: () => Promise.resolve({ enabled: true, group: null, types: [], values: [] }) } }))
vi.mock('vue-router', () => ({ useRoute: () => ({ query: { tab: 'j6' }, name: 'j6' }), useRouter: () => router }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({
  t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key, te: () => false, locale: { value: 'cs' },
}) }))
// Souhrn skupin má vlastní spec; plocha jen předává stav a reaguje na jeho události.
vi.mock('../J6SourceGroups.vue', async () => {
  const { defineComponent, h } = await import('vue')
  return { default: defineComponent({
    name: 'GroupsStub', props: ['draft', 'capabilities', 'editable', 'outdated', 'busy', 'reloadToken', 'resolvable', 'restoreDisabled', 'restoreReason'],
    emits: ['changed', 'failed', 'running', 'open', 'show-rows', 'resolve', 'declare-activity', 'period-records', 'started'],
    setup: props => () => h('div', { 'data-test': 'groups-stub', 'data-token': props.reloadToken, 'data-revision': (props.draft as { revision_no: number }).revision_no }),
  }) }
})

const RouterLink = { props: ['to'], template: '<a><slot /></a>' }
const ActionBar = { name: 'ActionBar', props: ['actions'], template: '<div />' }
const period = { id: 7, fiscal_year: 2026, starts_on: '2026-01-01', ends_on: '2026-12-31' }
const draft = { id: 11, supplier_id: 1, period_id: 7, revision_no: 3, source_manifest_id: 5, source_input_hash: 'a'.repeat(64),
  header: { profile: { kind: 'narrow_vpp', evidence: 'Synthetic statutes' } }, created_by: 1, created_at: '2026-12-01', updated_at: '2026-12-01' }
const capabilities = { can_edit: true, can_preview: true, can_confirm: true, source_complete: true, reason_code: null }
const legal = { state: 'manual', current: null, pinned: null, pinnable: false }

function render(attach = false, progress = '') {
  return mount(J6AssessmentWorkspace, { props: { supplierId: 1, periodId: 7, canManage: true, reloadKey: 0 }, slots: progress ? { progress } : {},
    global: { stubs: { RouterLink, ActionBar, J6SourceFindings: true } }, ...(attach ? { attachTo: document.body } : {}) })
}
async function groupsMode(w: ReturnType<typeof render>) {
  await flushPromises()
  await w.get('[data-test=source-mode-groups]').trigger('click')
  await flushPromises()
  return w.getComponent({ name: 'GroupsStub' })
}

beforeEach(() => {
  vi.resetAllMocks()
  api.sourceGroups.mockResolvedValue({ revision: 3, groups: [], declared_cohorts: [], after: null })
  router.replace.mockResolvedValue(undefined)
  api.periodSummary.mockResolvedValue({ source: { header: { period, ruleset: 'r' }, input_hash: 'h', row_count: 12, finding_count: 0 }, latest: null })
  api.history.mockResolvedValue({ head: { assessment_id: null, revision_no: 0, status: null, legal_status: { kind: null, unprovable: false, conflict: null, manual: false } }, rows: [], after: null })
  api.currentDraft.mockResolvedValue({ draft, capabilities, legal_profile: legal, decision_schema: {} })
  api.activities.mockResolvedValue({ rows: [], after: null })
  api.draftSource.mockResolvedValue({ draft, rows: [], findings: [], after: null, entries: [], activity_kinds: [], decisions: [] })
  api.decisions.mockResolvedValue({ draft, rows: [], after: null })
})

describe('J6 workspace source groups', () => {
  it('switches the source between rows and groups', async () => {
    const w = render()
    await flushPromises()
    expect(w.find('[data-test=j6-source-table]').exists()).toBe(true)
    expect(w.find('[data-test=groups-stub]').exists()).toBe(false)
    await w.get('[data-test=source-mode-groups]').trigger('click')
    expect(w.find('[data-test=j6-source-table]').exists()).toBe(false)
    // Přepínač pohledu jsou sdílené záložky plochy (role tab, aria-selected), ne řada tlačítek.
    expect(w.get('[data-test=source-mode-groups]').attributes()).toMatchObject({ role: 'tab', 'aria-selected': 'true' })
    expect(w.get('[data-test=source-mode-rows]').attributes('aria-selected')).toBe('false')
    expect(w.get('[data-test=groups-stub]').attributes('role')).toBe('tabpanel')
    const stub = w.getComponent({ name: 'GroupsStub' })
    expect(stub.props('capabilities')).toEqual(capabilities)
    expect(stub.props('editable')).toBe(true)
  })

  it('opens the rows of a group in the source table filtered through the URL', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-test=source-mode-groups]').trigger('click')
    w.getComponent({ name: 'GroupsStub' }).vm.$emit('show-rows', { group: 'expense|41|main|77|subject' })
    await flushPromises()
    expect(router.replace).toHaveBeenCalledWith({ query: { tab: 'j6', j6_group: 'expense|41|main|77|subject' } })
    expect(w.find('[data-test=j6-source-table]').exists()).toBe(true)
    expect(w.find('[data-test=groups-stub]').exists()).toBe(false)
  })

  it('adopts the draft after a group write and reloads the summary through the reload token', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-test=source-mode-groups]').trigger('click')
    const before = Number(w.get('[data-test=groups-stub]').attributes('data-token'))
    w.getComponent({ name: 'GroupsStub' }).vm.$emit('changed', { draft: { ...draft, revision_no: 8 }, capabilities, legal_profile: legal })
    await flushPromises()
    expect(w.get('[data-test=groups-stub]').attributes('data-revision')).toBe('8')
    expect(Number(w.get('[data-test=groups-stub]').attributes('data-token'))).toBeGreaterThan(before)
  })

  it('keeps the tab and postpones the overview reload while a group write runs', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-test=source-mode-groups]').trigger('click')
    const stub = w.getComponent({ name: 'GroupsStub' })
    stub.vm.$emit('running', true)
    await flushPromises()
    expect(stub.props('busy')).toBe(true)
    expect(w.get('[data-test=source-mode-rows]').attributes('disabled')).toBeDefined()
    await w.get('[data-test=tab-decisions]').trigger('click')
    expect(w.get('[data-test=tab-source]').attributes('aria-selected')).toBe('true')

    const loads = api.currentDraft.mock.calls.length
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    expect(api.currentDraft.mock.calls.length).toBe(loads)
    stub.vm.$emit('running', false)
    await flushPromises()
    expect(api.currentDraft.mock.calls.length).toBe(loads + 1)
  })

  it('resolves a stale snapshot from the group block by opening the restore panel with focus', async () => {
    const w = render(true)
    const stub = await groupsMode(w)
    expect(stub.props('resolvable')).toEqual(['sourceStale', 'rulesChanged', 'sourceNotCaptured', 'profileConflict', 'noSchema'])
    expect(stub.props('restoreDisabled')).toBe(false)
    expect(w.find('[data-test=restore-panel]').exists()).toBe(false)
    stub.vm.$emit('resolve', 'sourceStale')
    await flushPromises()
    const panel = w.get('[data-test=restore-panel]')
    expect(document.activeElement).toBe(panel.element)
    w.unmount()
  })

  it('treats a draft deleted meanwhile as a stale page', async () => {
    const w = render(true)
    const stub = await groupsMode(w)
    expect(stub.props('editable')).toBe(true)
    stub.vm.$emit('failed', { response: { status: 404, data: { error: { code: 'nonprofit_tax_draft_not_found' } } } })
    await flushPromises()
    // Zastaralá plocha: skupiny zmizí a plocha nabídne nové načtení (stejně jako po změně konceptu).
    expect(w.find('[data-test=groups-stub]').exists()).toBe(false)
    w.unmount()
  })

  it('resolves a conflict with the confirmed legal profile by opening the restore panel', async () => {
    const w = render(true)
    const stub = await groupsMode(w)
    stub.vm.$emit('resolve', 'profileConflict')
    await flushPromises()
    expect(w.find('[data-test=restore-panel]').exists()).toBe(true)
    w.unmount()
  })

  it('moves focus to pending restore proposals; a posture already chosen is taken over by the restore', async () => {
    api.currentDraft.mockResolvedValue({ draft, capabilities: { ...capabilities, pending_proposals: 2 }, legal_profile: legal, decision_schema: {} })
    api.proposals.mockResolvedValue({ rows: [], after: null })
    const w = render(true)
    const stub = await groupsMode(w)
    expect(stub.props('resolvable')).toContain('proposals')
    stub.vm.$emit('resolve', 'proposals')
    await flushPromises()
    expect(document.activeElement).toBe(w.get('[data-test=carry-proposals]').element)
    stub.vm.$emit('resolve', 'noSchema')
    await flushPromises()
    expect(document.activeElement).toBe(w.get('[data-test=restore-panel]').element)
    w.unmount()
  })

  it('moves focus to the posture choice while the draft has no valid posture', async () => {
    api.currentDraft.mockResolvedValue({ draft: { ...draft, header: { profile: { kind: '', evidence: '' } } }, capabilities, legal_profile: legal, decision_schema: null })
    const w = render(true)
    const stub = await groupsMode(w)
    stub.vm.$emit('resolve', 'noSchema')
    await flushPromises()
    expect(w.find('[data-test=restore-panel]').exists()).toBe(false)
    expect(document.activeElement).toBe(w.get('[data-test=profile-kind]').element)
    w.unmount()
  })

  it('does not leave the groups for the rows while a group write runs', async () => {
    const w = render()
    const stub = await groupsMode(w)
    stub.vm.$emit('running', true)
    stub.vm.$emit('show-rows', { account_id: 41 })
    await flushPromises()
    expect(w.find('[data-test=groups-stub]').exists()).toBe(true)
    expect(router.replace).not.toHaveBeenCalledWith(expect.objectContaining({ query: expect.objectContaining({ account_id: expect.anything() }) }))
  })

  it('offers the findings fix only while the live source has findings', async () => {
    api.periodSummary.mockResolvedValue({ source: { header: { period, ruleset: 'r' }, input_hash: 'h', row_count: 12, finding_count: 3 }, latest: null })
    const w = render()
    const stub = await groupsMode(w)
    expect(stub.props('resolvable')).toContain('sourceIncomplete')
  })

  it('opens the activities to document the activity type of a refused group', async () => {
    const w = render()
    const stub = await groupsMode(w)
    stub.vm.$emit('declare-activity')
    await flushPromises()
    expect(w.get('[data-test=tab-activities]').attributes('aria-selected')).toBe('true')
  })
})

describe('J6 workspace progress', () => {
  const summary = { revision: 3, after: null, declared_cohorts: [], groups: [{ key: 'expense|41|main|77|subject', branch: 'expense', account_id: 41, account_code: '501000', activity: 'main',
    activity_kind_id: 77, tax_regime: 'subject', rows: 12, amount_cents: 0, decided: 5, writable: 7, exceptions: [], titles: [], cohorts: [] }] }
  const last = (w: ReturnType<typeof render>) => w.emitted('progress')!.at(-1)![0] as import('../j6WorkspaceProgress').J6WorkspaceProgress

  it('reports the state with the counts of the current draft read once', async () => {
    api.sourceGroups.mockResolvedValue(summary)
    const w = render()
    expect(w.emitted('progress')).toEqual([[null]])
    await flushPromises()
    expect(api.sourceGroups).toHaveBeenCalledTimes(1)
    expect(last(w)).toMatchObject({ supplierId: 1, periodId: 7, profile: 'missing', findings: 0, draft: { issue: null, unchangedSinceRevision: false },
      groups: { state: 'complete', rows: 12, decided: 5, missingKinds: 1 }, assessment: { status: null } })
  })

  it('counts a line decided from the saved records, not one the draft had decided before', async () => {
    for (const [decided, count] of [[false, 6], [true, 5]] as const) {
      api.sourceGroups.mockResolvedValue(summary)
      const w = render()
      await flushPromises()
      w.getComponent({ name: 'J6PeriodRecordsPanel' }).vm.$emit('assess', { source_id: 'line:1', payload: { title: 'business', evidence: 'Syntetická faktura' }, decided })
      await flushPromises()
      w.getComponent({ name: 'J6DecisionEditor' }).vm.$emit('saved', { draft: { ...draft, revision_no: 4 }, capabilities, legal_profile: legal, decision_schema: {} })
      await flushPromises()
      expect(last(w).groups).toMatchObject({ decided: count })
      w.unmount()
    }
  })

  it('does not count over a draft whose sources have changed', async () => {
    api.currentDraft.mockResolvedValue({ draft, capabilities: { ...capabilities, can_edit: false, reason_code: 'nonprofit_tax_draft_source_not_captured' }, legal_profile: legal, decision_schema: {} })
    const w = render()
    await flushPromises()
    expect(api.sourceGroups).not.toHaveBeenCalled()
    expect(last(w)).toMatchObject({ draft: { issue: 'notCaptured' }, groups: { state: 'none' } })
  })

  it('counts large sources only on request', async () => {
    api.sourceGroups.mockResolvedValue(summary)
    api.periodSummary.mockResolvedValue({ source: { header: { period, ruleset: 'r' }, input_hash: 'h', row_count: 10_001, finding_count: 0 }, latest: null })
    const w = render()
    await flushPromises()
    expect(api.sourceGroups).not.toHaveBeenCalled()
    expect(last(w).groups).toEqual({ state: 'partial' })
    await (w.vm as unknown as { goToStep: (action: string) => Promise<void> }).goToStep('count')
    await flushPromises()
    expect(last(w).groups).toMatchObject({ state: 'complete', rows: 12 })
  })

  it('drops the counts of large sources when the draft changes elsewhere', async () => {
    api.sourceGroups.mockResolvedValue(summary)
    api.periodSummary.mockResolvedValue({ source: { header: { period, ruleset: 'r' }, input_hash: 'h', row_count: 10_001, finding_count: 0 }, latest: null })
    const w = render()
    await flushPromises()
    await (w.vm as unknown as { goToStep: (action: string) => Promise<void> }).goToStep('count')
    const stub = await groupsMode(w)
    stub.vm.$emit('changed', { draft: { ...draft, revision_no: 8 }, capabilities, legal_profile: legal })
    await flushPromises()
    expect(last(w).groups).toEqual({ state: 'partial' })
  })

  it('claims nothing about the draft after a failed reload', async () => {
    api.sourceGroups.mockResolvedValue(summary)
    api.periodSummary.mockResolvedValueOnce({ source: { header: { period, ruleset: 'r' }, input_hash: 'h', row_count: 12, finding_count: 0 },
      latest: { id: 4, revision_no: 2, status: 'confirmed', created_at: '2026-12-01 10:00:00', snapshot_input_hash: 'h' } }).mockRejectedValueOnce(new Error('offline'))
    const w = render()
    await flushPromises()
    const signature = last(w).signature
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    expect(last(w)).toMatchObject({ findings: null, profile: null, draft: null, assessment: null, groups: { state: 'none' } })
    // Dřívější ověření aktuálnosti po novém načtení neplatí.
    expect(last(w).signature).not.toBe(signature)
  })

  it('sends a conflict with the confirmed profile to the draft, not back to the profile', async () => {
    api.sourceGroups.mockResolvedValue(summary)
    api.currentDraft.mockResolvedValue({ draft, capabilities, legal_profile: { state: 'conflict', current: { id: 2, profile: { kind: 'broad_vpp' } }, pinned: null, pinnable: false }, decision_schema: {} })
    const w = render()
    await flushPromises()
    expect(last(w)).toMatchObject({ profile: 'confirmed', draft: { issue: 'profileConflict' } })
  })

  const confirmedSummary = { source: { header: { period, ruleset: 'r' }, input_hash: draft.source_input_hash, row_count: 12, finding_count: 0 },
    latest: { id: 4, revision_no: 2, status: 'confirmed', created_by: 1, created_at: '2026-12-02 10:00:00', snapshot_input_hash: draft.source_input_hash, legal_profile: null } }
  const headOf = (kind: string | null, conflict: boolean | null) => ({ head: { assessment_id: 4, revision_no: 2, status: 'confirmed', legal_status: { kind, unprovable: false, conflict, manual: false } }, rows: [], after: null })
  const profileOf = (kind: string | null, state: string) => ({ state, current: kind && { id: 2, revision_no: 2, kind, entity_type: null }, pinned: null, pinnable: false })
  const go = (w: ReturnType<typeof render>, action: string) => (w.vm as unknown as { goToStep: (action: string) => Promise<void> }).goToStep(action)
  const refuse = (code: string) => api.preview.mockRejectedValue({ response: { status: 409, data: { error: { code, message: 'Synthetic refusal' } } } })
  it.each([
    ['own draft in conflict, revision of a colleague valid', 'conflict', false], ['restored draft, revision still in conflict', 'pinned_current', true],
    ['the server cannot tell', 'conflict', null], ['matching profile', 'pinned_current', false],
  ] as const)('takes the conflict of the confirmed revision from the server only: %s', async (_name, own, conflict) => {
    api.sourceGroups.mockResolvedValue(summary)
    api.periodSummary.mockResolvedValue(confirmedSummary)
    api.history.mockResolvedValue(headOf('broad_vpp', conflict))
    api.currentDraft.mockResolvedValue({ draft, capabilities, legal_profile: profileOf('broad_vpp', own), decision_schema: {} })
    const w = render()
    await flushPromises()
    expect(last(w).assessment).toMatchObject({ status: 'confirmed', profileConflict: conflict, rejected: false })
    // Platnou revizi kolegy hlavní tlačítko nezpochybní; obnova vlastního konceptu zůstává po ruce.
    if (own === 'conflict') expect((w.getComponent(ActionBar).props('actions') as { key: string; tier: string }[]).find(item => item.key === 'restore')?.tier).toBe(conflict === false ? 'secondary' : 'primary')
  })

  it.each([true, false])('knows the conflict without a draft of its own (manages: %s)', async canManage => {
    api.periodSummary.mockResolvedValue(confirmedSummary)
    api.history.mockResolvedValue(headOf('broad_vpp', true))
    api.currentDraft.mockResolvedValue({ draft: null, capabilities: null, legal_profile: { ...profileOf('broad_vpp', 'none'), state: null }, decision_schema: null })
    const w = render()
    await w.setProps({ canManage, reloadKey: 1 })
    await flushPromises()
    expect(last(w).assessment).toMatchObject({ profileConflict: true, rejected: false })
  })

  it.each(['nonprofit_tax_draft_source_stale', 'nonprofit_tax_draft_rules_changed', 'nonprofit_tax_assessment_changed', 'nonprofit_tax_legal_profile_conflict'])(
    'drops an earlier check and doubts the revision until the next overview after %s', async code => {
      api.sourceGroups.mockResolvedValue(summary)
      api.periodSummary.mockResolvedValue(confirmedSummary)
      api.history.mockResolvedValue(headOf(null, false))
      // Modul SVJ bez profilu: postavení profilu je celou dobu null.
      api.currentDraft.mockResolvedValue({ draft, capabilities, legal_profile: profileOf(null, 'none'), decision_schema: {} })
      const w = render()
      await flushPromises()
      const before = last(w)
      expect(before.assessment).toMatchObject({ rejected: false })
      refuse(code)
      await go(w, 'preview')
      await flushPromises()
      expect(last(w).assessment).toMatchObject({ rejected: true })
      expect(last(w).signature).not.toBe(before.signature)
      await w.setProps({ reloadKey: 1 })
      await flushPromises()
      expect(last(w).assessment).toMatchObject({ rejected: false })
    })

  it('keeps the page working when the count fails', async () => {
    api.sourceGroups.mockRejectedValue(new Error('offline'))
    const w = render()
    await flushPromises()
    expect(last(w).groups).toEqual({ state: 'failed' })
    expect(w.find('[data-test=j6-source-table]').exists()).toBe(true)
    expect(w.text()).not.toContain('offline')
  })

  it('recognises the draft behind the confirmed revision', async () => {
    api.sourceGroups.mockResolvedValue(summary)
    api.periodSummary.mockResolvedValue({ source: { header: { period, ruleset: 'r' }, input_hash: 'h', row_count: 12, finding_count: 0 },
      latest: { id: 4, revision_no: 2, status: 'confirmed', created_by: 1, created_at: '2026-12-01 10:00:00.500000', snapshot_input_hash: draft.source_input_hash } })
    api.currentDraft.mockResolvedValue({ draft: { ...draft, updated_at: '2026-12-01 10:00:00.700000' }, capabilities, legal_profile: legal, decision_schema: {} })
    const w = render()
    await flushPromises()
    expect(last(w)).toMatchObject({ draft: { unchangedSinceRevision: true }, assessment: { revision: 2, status: 'confirmed', sameSources: false } })
    // Kroky dokládá revize, počty by nikdo neviděl.
    expect(api.sourceGroups).not.toHaveBeenCalled()
    api.currentDraft.mockResolvedValue({ draft: { ...draft, updated_at: '2026-12-01 10:00:01.000000' }, capabilities, legal_profile: legal, decision_schema: {} })
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    expect(last(w).draft).toMatchObject({ unchangedSinceRevision: false })
  })

  it('reloads the overview for findings that only the check has found', async () => {
    const w = render()
    await flushPromises()
    api.periodSummary.mockClear()
    await (w.vm as unknown as { goToStep: (action: string) => Promise<void> }).goToStep('findings')
    expect(api.periodSummary).toHaveBeenCalledTimes(1)
  })

  it.each([['open', 'refreshAfterGroup'], ['running', 'refreshAfterWrite']] as const)('postpones that reload while the group panel is %s and says why', async (event, reason) => {
    useToast().toasts.value = []
    const w = render()
    const stub = await groupsMode(w)
    stub.vm.$emit(event, true)
    api.periodSummary.mockClear()
    await (w.vm as unknown as { goToStep: (action: string) => Promise<void> }).goToStep('findings')
    expect(api.periodSummary).not.toHaveBeenCalled()
    // Klik nesmí zůstat bez odezvy.
    expect(useToast().toasts.value.map(item => item.text)).toEqual(['nonprofitTaxJ6.' + reason])
    stub.vm.$emit(event, false)
    await flushPromises()
    expect(api.periodSummary).toHaveBeenCalledTimes(1)
  })

  it('keeps the filled action of the bar for the current step', async () => {
    const tier = (w: ReturnType<typeof render>, key: string) => (w.getComponent(ActionBar).props('actions') as { key: string; tier: string; show?: boolean }[]).find(item => item.key === key)?.tier
    const w = render()
    await flushPromises()
    expect(tier(w, 'preview')).toBe('primary')
    w.unmount()
    // Nerozhodnuté řádky: náhled jde udělat, ale na řadě je rozhodování.
    api.sourceGroups.mockResolvedValue({ revision: 3, groups: [{ rows: 12, decided: 5, cohorts: [] }], declared_cohorts: [], after: null })
    const undecided = render()
    await flushPromises()
    expect(tier(undecided, 'preview')).toBe('secondary')
    undecided.unmount()
    // Nevyřízené návrhy a nezachycené podklady: vypnutý náhled nemá být hlavní tlačítko.
    for (const extra of [{ pending_proposals: 2 }, { can_preview: false, reason_code: 'nonprofit_tax_draft_source_not_captured' }]) {
      api.currentDraft.mockResolvedValue({ draft, capabilities: { ...capabilities, ...extra }, legal_profile: legal, decision_schema: {} })
      const waiting = render()
      await flushPromises()
      expect(tier(waiting, 'preview')).toBe('secondary')
      waiting.unmount()
    }
    api.sourceGroups.mockResolvedValue({ revision: 3, groups: [], declared_cohorts: [], after: null })
    // Potvrzená revize beze změny: další náhled už není hlavní krok.
    api.periodSummary.mockResolvedValue({ source: { header: { period, ruleset: 'r' }, input_hash: 'h', row_count: 12, finding_count: 0 },
      latest: { id: 4, revision_no: 2, status: 'confirmed', created_by: 99, created_at: '2026-12-02 10:00:00', snapshot_input_hash: 'h' } })
    api.currentDraft.mockResolvedValue({ draft: { ...draft, updated_at: '2026-12-01 10:00:00' }, capabilities, legal_profile: legal, decision_schema: {} })
    const covered = render()
    await flushPromises()
    expect(tier(covered, 'preview')).toBe('secondary')
    covered.unmount()
    // Podklady se zjištěními: koncept je až další krok.
    api.periodSummary.mockResolvedValue({ source: { header: { period, ruleset: 'r' }, input_hash: 'h', row_count: 12, finding_count: 2 }, latest: null })
    api.currentDraft.mockResolvedValue({ draft: null, capabilities, legal_profile: legal, decision_schema: {} })
    const findings = render()
    await flushPromises()
    expect(tier(findings, 'open')).toBe('secondary')
    findings.unmount()
    // Posouzení potvrdil kolega: vlastní koncept není další krok.
    api.periodSummary.mockResolvedValue({ source: { header: { period, ruleset: 'r' }, input_hash: 'h', row_count: 12, finding_count: 0 },
      latest: { id: 4, revision_no: 2, status: 'confirmed', created_by: 99, created_at: '2026-12-02 10:00:00', snapshot_input_hash: 'h' } })
    const colleague = render()
    await flushPromises()
    expect(tier(colleague, 'open')).toBe('secondary')
  })

  it('keeps the steps beside the content and the heading with the actions above both', async () => {
    api.sourceGroups.mockResolvedValue(summary)
    const w = render(false, '<p data-test="kroky">kroky</p>')
    await flushPromises()
    const [steps, content] = [w.get('[data-steps]').element, w.get('[data-steps] + div').element]
    expect(steps.querySelector('[data-test=kroky]')).not.toBeNull()
    for (const selector of ['[data-test=sources-state]', '[data-test=tab-source]']) expect(content.contains(w.get(selector).element), selector).toBe(true)
    expect(content.contains(w.get('[data-test=workspace-title]').element)).toBe(false)
    expect(content.contains(w.getComponent({ name: 'ActionBar' }).element)).toBe(false)
  })

  it('only shows the place of a step opened from the progress box', async () => {
    useToast().toasts.value = []
    api.sourceGroups.mockResolvedValue(summary)
    const w = render()
    await flushPromises()
    const open = (w.vm as unknown as { openStep: (place: string) => Promise<void> }).openStep
    const selected = () => w.get('[data-test^="tab-"][aria-selected="true"]').attributes('data-test')
    for (const [place, tab] of [['activities', 'activities'], ['preview', 'preview'], ['history', 'history'], ['decisions', 'source']] as const) {
      await open(place)
      await flushPromises()
      expect(selected(), place).toBe('tab-' + tab)
    }
    expect(api.preview).not.toHaveBeenCalled()
    // Během zápisu se záložka nepřepne, ale klik to vysvětlí.
    const stub = await groupsMode(w)
    stub.vm.$emit('running', true)
    await flushPromises()
    await open('preview')
    expect(selected()).toBe('tab-source')
    expect(useToast().toasts.value.map(item => item.text)).toEqual(['nonprofitTaxJ6.refreshAfterWrite'])
    // Stejně odpoví i tlačítko kroku.
    const go = (w.vm as unknown as { goToStep: (action: string) => Promise<void> }).goToStep
    for (const action of ['activities', 'decisions', 'confirm', 'history']) {
      useToast().toasts.value = []
      await go(action)
      expect(selected(), action).toBe('tab-source')
      expect(useToast().toasts.value.map(item => item.text), action).toEqual(['nonprofitTaxJ6.refreshAfterWrite'])
    }
  })

  it('leaves the profile alone when another action is running', async () => {
    useToast().toasts.value = []
    api.preview.mockReturnValue(new Promise(() => undefined))
    const w = render()
    await flushPromises()
    const go = (w.vm as unknown as { goToStep: (action: string) => Promise<void> }).goToStep
    void go('preview')
    await flushPromises()
    await go('restore')
    expect(useToast().toasts.value.map(item => item.text)).toEqual(['nonprofitTaxJ6.refreshAfterWrite'])
  })

  it('does not throw away a running preview for that reload', async () => {
    useToast().toasts.value = []
    api.preview.mockReturnValue(new Promise(() => undefined))
    const w = render()
    await groupsMode(w)
    const go = (w.vm as unknown as { goToStep: (action: string) => Promise<void> }).goToStep
    void go('preview')
    await flushPromises()
    expect(api.preview).toHaveBeenCalledTimes(1)
    api.periodSummary.mockClear()
    await go('findings')
    expect(api.periodSummary).not.toHaveBeenCalled()
    expect(useToast().toasts.value.map(item => item.text)).toEqual(['nonprofitTaxJ6.refreshAfterWrite'])
  })

  it('takes the draft unchanged since the confirmation as covered whoever confirmed it', async () => {
    api.periodSummary.mockResolvedValue({ source: { header: { period, ruleset: 'r' }, input_hash: 'h', row_count: 12, finding_count: 0 },
      latest: { id: 4, revision_no: 2, status: 'confirmed', created_by: 99, created_at: '2026-12-02 10:00:00', snapshot_input_hash: 'h' } })
    api.currentDraft.mockResolvedValue({ draft: { ...draft, updated_at: '2026-12-01 10:00:00' }, capabilities, legal_profile: legal, decision_schema: {} })
    const w = render()
    await flushPromises()
    expect(last(w).draft).toMatchObject({ unchangedSinceRevision: true })
  })

  it('takes the user to the undecided rows and to the activities', async () => {
    api.sourceGroups.mockResolvedValue(summary)
    const w = render()
    await flushPromises()
    await (w.vm as unknown as { goToStep: (action: string) => Promise<void> }).goToStep('decisions')
    expect(router.replace).toHaveBeenCalledWith({ query: expect.objectContaining({ j6_decided: 'no' }) })
    await (w.vm as unknown as { goToStep: (action: string) => Promise<void> }).goToStep('activities')
    await flushPromises()
    expect(api.activities).toHaveBeenCalled()
  })

  it('applies the saved records of a group in the panel above the draft and takes the draft over', async () => {
    const w = render()
    const groups = await groupsMode(w)
    records.plan.mockResolvedValue({ counts: { write: 1 }, items: [], activities: [], changes: 1, next: null, revision: 3, head: 9, posture: 'rules:narrow_vpp', check: 'token', invalidated: [] })
    records.write.mockResolvedValue({ counts: { write: 1 }, items: [], activities: [], changes: 1, next: null, revision: 4, head: 9 })
    api.getDraft.mockResolvedValue({ draft: { ...draft, revision_no: 4 }, capabilities, legal_profile: legal, decision_schema: {} })
    groups.vm.$emit('period-records', 'apply', 'g', '602')
    await flushPromises()
    expect(records.plan.mock.calls[0]!.slice(0, 5)).toEqual([1, 7, 11, 'apply', { group: 'g', revision: 3, replace: false }])
    await w.get('[data-test=period-records-run]').trigger('click')
    await flushPromises()
    expect(groups.props('draft')).toMatchObject({ revision_no: 4 })
    expect(groups.props('busy')).toBe(false)
  })

  it('keeps the message of a stopped apply after taking the written part over', async () => {
    const w = render()
    const groups = await groupsMode(w)
    records.plan.mockResolvedValue({ counts: { write: 2 }, items: [], activities: [], changes: 2, next: null, revision: 3, head: 9, posture: 'rules:narrow_vpp', check: 'token', invalidated: [] })
    records.write.mockResolvedValueOnce({ counts: { write: 1 }, items: [], activities: [], changes: 1, next: 500, revision: 4, head: 9 })
      .mockRejectedValueOnce({ response: { data: { error: { code: 'nonprofit_tax_period_records_changed', message: 'Syntetická souběžná změna' } } } })
    api.getDraft.mockResolvedValue({ draft: { ...draft, revision_no: 4 }, capabilities, legal_profile: legal, decision_schema: {} })
    groups.vm.$emit('period-records', 'apply', 'g', '602')
    await flushPromises()
    await w.get('[data-test=period-records-run]').trigger('click')
    await flushPromises()
    expect(groups.props('draft')).toMatchObject({ revision_no: 4 })
    expect(w.get('[role=alert]').text()).toContain('nonprofitTaxJ6.errors.nonprofit_tax_period_records_changed')
    // Nová akce starou hlášku smaže hned, ne až po úspěchu.
    records.plan.mockReturnValue(new Promise(() => {}))
    groups.vm.$emit('period-records', 'apply', 'g', '602')
    await flushPromises()
    expect(w.find('[role=alert]').exists()).toBe(false)
  })

  it('opens the editor prefilled with the saved decision, a line decided in the draft stays decided', async () => {
    const w = render()
    await groupsMode(w)
    const payload = { title: 'business', evidence: 'Syntetická faktura' }
    for (const decided of [false, true]) {
      w.getComponent({ name: 'J6PeriodRecordsPanel' }).vm.$emit('assess', { source_id: 'line:1', payload, decided })
      await flushPromises()
      expect(w.getComponent({ name: 'J6DecisionEditor' }).props('target')).toMatchObject({ source_id: 'line:1', payload, prefilled: !decided })
    }
  })

  describe('saved records of the period changed', () => {
    const line = (id: string) => ({ id, account_code: '682', date: '2026-03-01', kind: 'revenue', amount_cents: 1000, activity: null, activity_kind_id: null, tax_regime: null,
      mandatory_non_deductible: false, neutral: false, axes: [], provenance: {}, origin: { line_id: 1, type: 'journal', id: null }, source_type: 'journal', source_id: null, allocation: null, module_facts: [] })
    const pages = (suggested: boolean) => api.draftSource.mockImplementation((...args: unknown[]) => Promise.resolve({ draft, rows: [line(args[3] ? 'line:2' : 'line:1')], findings: [],
      after: args[3] ? null : 'page-2', entries: [], activity_kinds: [], decisions: [], title_suggestions: suggested ? { 'line:1': 'gift', 'line:2': 'gift' } : [] }))
    const emitter = (w: ReturnType<typeof render>) => async (event: string, ...args: unknown[]) => {
      const before = api.draftSource.mock.calls.length
      w.getComponent({ name: 'J6PeriodRecordsPanel' }).vm.$emit(event, ...args)
      await flushPromises()
      return api.draftSource.mock.calls.slice(before).map(call => call[3])
    }

    it('reads the shown page of the source again, the revision of the draft does not tell it', async () => {
      pages(true)
      const w = render()
      await flushPromises()
      await w.get('[data-test=source-next]').trigger('click')
      await flushPromises()
      const table = w.get('[data-test=j6-source-table]').element
      const emit = emitter(w)
      // Uložení, zrušení a náhled nad novějším stavem období, než jaký plocha viděla; týž stav (i po vlastním uložení) nečte.
      expect([await emit('planned', 0), await emit('stored', 9), await emit('planned', 9), await emit('planned', 12), await emit('planned', 12), await emit('cancelled')])
        .toEqual([[], ['page-2'], [], ['page-2'], [], ['page-2']])
      expect(w.get('[data-test=j6-source-table]').element === table).toBe(true)
      expect(w.get('[data-test=source-previous]').attributes('disabled')).toBeUndefined()
    })

    it('reads the source even without a shown suggestion, a change of the period may bring one back', async () => {
      pages(false)
      const w = render()
      await flushPromises()
      const emit = emitter(w)
      expect([await emit('stored', 9), await emit('planned', 12), await emit('cancelled')]).toEqual([[null], [null], [null]])
    })

    it('tries again with the next plan when the source could not be read', async () => {
      pages(true)
      const w = render()
      await flushPromises()
      const emit = emitter(w)
      api.draftSource.mockRejectedValueOnce(new Error('Synthetic'))
      expect([await emit('planned', 12), await emit('planned', 12), await emit('planned', 12)]).toEqual([[null], [null], []])
    })

    it('reads the source once when the records were applied to the draft', async () => {
      pages(true)
      const w = render()
      await flushPromises()
      const panel = w.getComponent({ name: 'J6PeriodRecordsPanel' }).vm
      const before = api.draftSource.mock.calls.length
      panel.$emit('changed', { draft: { ...draft, revision_no: 4 }, capabilities, legal_profile: legal, decision_schema: {} })
      panel.$emit('stored', 9)
      await flushPromises()
      expect(api.draftSource.mock.calls.length - before).toBe(1)
    })

    it('reads the summary of the groups again', async () => {
      pages(false)
      api.sourceGroups.mockResolvedValue({ revision: 3, declared_cohorts: [], after: null, groups: [{ key: 'revenue|60|main|77|subject', branch: 'revenue', account_id: 60, activity: 'main',
        activity_kind_id: 77, tax_regime: 'subject', account_code: '682', rows: 1, amount_cents: 0, decided: 0, writable: 1, exceptions: [], titles: [], cohorts: [], title_suggested: null }] })
      const w = render()
      const stub = await groupsMode(w)
      const source = stub.vm.$attrs.source as { ensureAll: () => void }
      const summaries = async () => { source.ensureAll(); await flushPromises(); return api.sourceGroups.mock.calls.length }
      const token = stub.props('reloadToken')
      const before = await summaries()
      expect(await summaries()).toBe(before)
      await emitter(w)('stored', 9)
      expect(stub.props('reloadToken')).toBe(token + 1)
      expect(await summaries()).toBe(before + 1)
      await emitter(w)('planned', 12)
      expect(stub.props('reloadToken')).toBe(token + 2)
      expect(await summaries()).toBe(before + 2)
    })
  })

  it('locks the saved records in a closed period', async () => {
    const w = render()
    await groupsMode(w)
    expect(w.getComponent({ name: 'J6PeriodRecordsPanel' }).props('locked')).toBe(false)
    const allowed = { allowed: true, code: null, message: null }
    api.currentDraft.mockResolvedValue({ draft, capabilities: { ...capabilities, actions: { group: { allowed: false, code: 'nonprofit_tax_period_locked', message: 'x' }, open: allowed } }, legal_profile: legal, decision_schema: {} })
    const closed = render()
    await flushPromises()
    expect(closed.getComponent({ name: 'J6PeriodRecordsPanel' }).props('locked')).toBe(true)
  })

  it('a draft changed elsewhere asks for reloading the overview, not for restoring the draft', async () => {
    const w = render()
    await groupsMode(w)
    w.getComponent({ name: 'J6PeriodRecordsPanel' }).vm.$emit('failed', { response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_changed', message: 'Syntetická změna' } } } })
    await flushPromises()
    expect(w.get('[data-test=period-records-reason]').text()).toBe('nonprofitTaxJ6.stale')
  })

  // Koncept mohl v jiném okně dostat jinou metodu i podklady: načtený koncept sám plochu nesrovná.
  it.each(['nonprofit_tax_draft_changed', 'nonprofit_tax_assessment_changed'])('a concurrent change stops applying until the overview is reloaded (%s)', async code => {
    const w = render()
    const groups = await groupsMode(w)
    const plan = { counts: { write: 2 }, items: [], activities: [], changes: 2, next: null, revision: 3, head: 9, posture: 'rules:narrow_vpp', check: 'token', invalidated: [] }
    records.plan.mockResolvedValue(plan)
    records.write.mockResolvedValueOnce({ counts: { write: 1 }, items: [], activities: [], changes: 1, next: 500, revision: 4, head: 9 })
      .mockRejectedValueOnce({ response: { status: 409, data: { error: { code, message: 'Syntetická změna' } } } })
    api.getDraft.mockResolvedValue({ draft: { ...draft, revision_no: 6 }, capabilities, legal_profile: legal, decision_schema: {} })
    groups.vm.$emit('period-records', 'apply', 'g', '602')
    await flushPromises()
    await w.get('[data-test=period-records-run]').trigger('click')
    await flushPromises()
    expect(w.get('[role=alert]').text()).toContain('nonprofitTaxJ6.errors.' + code)
    expect(w.get('[data-test=period-records-count-write]').text()).toContain('nonprofitTaxPeriodRecords.result.apply.classes.write')
    expect(w.get('[data-test=period-records-rest]').attributes('disabled')).toBeDefined()
    expect(w.get('[data-test=period-records-reason]').text()).toBe('nonprofitTaxJ6.stale')
    expect(w.emitted('progress')!.at(-1)![0]).toMatchObject({ outdated: true })
  })

  it.each(['nonprofit_tax_draft_source_stale', 'nonprofit_tax_draft_rules_changed'])('a change found by the write holds saving and applying until the draft is restored (%s)', async code => {
    const w = render()
    await groupsMode(w)
    w.getComponent({ name: 'J6PeriodRecordsPanel' }).vm.$emit('failed', { response: { status: 409, data: { error: { code, message: 'Syntetická změna' } } } })
    await flushPromises()
    expect(w.get('[data-test=period-records-apply]').attributes('disabled')).toBeDefined()
    expect(w.get('[data-test=period-records-reason]').text()).toBe('nonprofitTaxJ6.errors.' + code)
  })

  it.each([true, false])('applied records whose draft could not be loaded leave the workspace outdated (finished %s)', async finished => {
    const w = render()
    const groups = await groupsMode(w)
    records.plan.mockResolvedValue({ counts: { write: 2 }, items: [], activities: [], changes: 2, next: null, revision: 3, head: 9, posture: 'rules:narrow_vpp', check: 'token', invalidated: [] })
    records.write.mockResolvedValueOnce({ counts: { write: 1 }, items: [], activities: [], changes: 1, next: finished ? null : 500, revision: 4, head: 9 }).mockRejectedValueOnce(new Error('Network Error'))
    api.getDraft.mockRejectedValue(new Error('Network Error'))
    groups.vm.$emit('period-records', 'apply', 'g', '602')
    await flushPromises()
    await w.get('[data-test=period-records-run]').trigger('click')
    await flushPromises()
    expect(w.get('[data-test=period-records-reason]').text()).toBe('nonprofitTaxJ6.stale')
    expect(w.get('[data-test=period-records-rest]').attributes('disabled')).toBeDefined()
    expect(w.emitted('progress')!.at(-1)![0]).toMatchObject({ outdated: true })
  })

  // Převzetí konceptu zastaralost ruší: panel ji proto musí ohlásit až po něm.
  it.each([['a lost answer', 500, 4], ['another revision', null, 6]])('the reloaded draft does not hide that the workspace is outdated: %s', async (_, next, revision) => {
    const w = render()
    const groups = await groupsMode(w)
    records.plan.mockResolvedValue({ counts: { write: 2 }, items: [], activities: [], changes: 2, next: null, revision: 3, head: 9, posture: 'rules:narrow_vpp', check: 'token', invalidated: [] })
    records.write.mockResolvedValueOnce({ counts: { write: 1 }, items: [], activities: [], changes: 1, next, revision: 4, head: 9 }).mockRejectedValueOnce(new Error('timeout'))
    api.getDraft.mockResolvedValue({ draft: { ...draft, revision_no: revision }, capabilities, legal_profile: legal, decision_schema: {} })
    groups.vm.$emit('period-records', 'apply', 'g', '602')
    await flushPromises()
    await w.get('[data-test=period-records-run]').trigger('click')
    await flushPromises()
    expect(w.getComponent({ name: 'J6PeriodRecordsPanel' }).props('draft')).toMatchObject({ revision_no: revision })
    expect(w.get('[data-test=period-records-reason]').text()).toBe('nonprofitTaxJ6.stale')
    expect(w.get('[data-test=period-records-rest]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test=period-records-count-write]').exists()).toBe(true)
  })

  it('a stopped apply shows the decisions of the reloaded draft', async () => {
    const w = render()
    await flushPromises()
    api.decisions.mockResolvedValue({ draft, rows: [{ source_id: 'line:1', payload: { title: 'business' } }], after: null })
    await w.get('[data-test=tab-decisions]').trigger('click')
    await flushPromises()
    records.plan.mockResolvedValue({ counts: { write: 2 }, items: [], activities: [], changes: 2, next: null, revision: 3, head: 9, posture: 'rules:narrow_vpp', check: 'token', invalidated: [] })
    records.write.mockResolvedValueOnce({ counts: { write: 1 }, items: [], activities: [], changes: 1, next: 500, revision: 4, head: 9 })
      .mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_period_records_changed', message: 'Syntetická změna' } } } })
    api.getDraft.mockResolvedValue({ draft: { ...draft, revision_no: 4 }, capabilities, legal_profile: legal, decision_schema: {} })
    await w.get('[data-test=period-records-apply]').trigger('click')
    await flushPromises()
    await w.get('[data-test=period-records-run]').trigger('click')
    await flushPromises()
    expect(w.findAll('[data-test=decision-row]')).toHaveLength(1)
    expect(w.get('[data-test=period-records-rest]').attributes('disabled')).toBeUndefined()
  })

  it('a change on another page holds the saved records until the overview is reloaded, the groups stay open', async () => {
    const w = render()
    const groups = await groupsMode(w)
    expect([groups.props('outdated'), w.find('[data-test=period-records-reason]').exists()]).toEqual([false, false])
    ;(w.vm as unknown as { markChanged: () => void }).markChanged()
    await flushPromises()
    expect(w.get('[data-test=period-records-apply]').attributes('disabled')).toBeDefined()
    expect(w.get('[data-test=period-records-reason]').text()).toBe('nonprofitTaxJ6.stale')
    expect([groups.props('outdated'), groups.props('editable')]).toEqual([true, true])
  })

  it('says why saving and applying is off while a group panel is open', async () => {
    const w = render()
    const groups = await groupsMode(w)
    groups.vm.$emit('open', true)
    await flushPromises()
    expect(w.get('[data-test=period-records-reason]').text()).toBe('nonprofitTaxPeriodRecords.groupOpen')
  })
})
