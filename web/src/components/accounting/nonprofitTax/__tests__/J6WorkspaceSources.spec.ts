import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { i18n } from '@/i18n'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'
import J6AssessmentWorkspace from '../J6AssessmentWorkspace.vue'

/** Hlavička podkladů, obnova po hromadném doplnění, náhled a průběh potvrzení se skutečnými texty (#402 krok 7). */
const api = vi.hoisted(() => ({
  periodSummary: vi.fn(), history: vi.fn(), currentDraft: vi.fn(), draftSource: vi.fn(), sourceFindings: vi.fn(), sourceFindingLines: vi.fn(), restorePreview: vi.fn(), restorePreviewPage: vi.fn(),
  preview: vi.fn(), previewPage: vi.fn(), confirm: vi.fn(), activities: vi.fn(), decisions: vi.fn(), patchDecisions: vi.fn(), sourceGroups: vi.fn(), openDraft: vi.fn(), resetDraft: vi.fn(), pinLegalProfile: vi.fn(), restore: vi.fn(), withdraw: vi.fn(), convert: vi.fn(), fundingPools: vi.fn(),
}))
const periodRecords = vi.hoisted(() => ({ list: vi.fn() }))
const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))
vi.mock('@/composables/useToast', () => ({ useToast: () => toast }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: api }))
vi.mock('@/api/nonprofitTaxPeriodRecords', () => ({ nonprofitTaxPeriodRecordsApi: periodRecords }))
vi.mock('@/api/nonprofitTaxPeriodFunding', () => ({ nonprofitTaxPeriodFundingApi: { missing: () => Promise.resolve({ count: 0, hash: null, rows: [], entries: [], next: null, head: 0 }) } }))
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: () => Promise.resolve([]) } }))
vi.mock('@/api/dimensions', () => ({ dimensionsApi: { overview: () => Promise.resolve({ enabled: true, group: null, types: [], values: [] }) } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true }) }))
vi.mock('vue-router', () => ({ useRoute: () => ({ query: {} }), useRouter: () => ({ replace: () => Promise.resolve() }) }))

const RouterLink = { props: ['to'], template: '<a><slot /></a>' }
const ActionBar = { props: ['actions'],
  template: '<div><button v-for="a in actions.filter((x) => x.show !== false)" :key="a.key" type="button" :data-action="a.key" :data-tier="a.tier" :data-reason="a.disabledReason" :disabled="a.disabled" @click="a.run()">{{ a.label }}</button></div>' }
const Bulk = { name: 'BulkStub', emits: ['applied', 'close', 'running'], template: '<div data-test="bulk-stub">Výsledek doplnění</div>' }
const period = { id: 7, fiscal_year: 2026, starts_on: '2026-01-01', ends_on: '2026-12-31' }
const source = (finding: number, hash = 'before', rows = 267) => ({ header: { period, ruleset: 'r' }, input_hash: hash, root_hash: 'r', row_count: rows, finding_count: finding, chunk_count: 1 })
const draft = (revision = 3) => ({ id: 11, supplier_id: 1, period_id: 7, revision_no: revision, source_manifest_id: 5, source_input_hash: 'a'.repeat(64),
  header: { profile: { kind: 'narrow_vpp', evidence: 'Synthetic statutes' } }, created_by: 1, created_at: '2026-12-01', updated_at: '2026-12-01' })
const legal = { state: 'manual', current: null, pinned: null, pinnable: false }
const mine = (stale: boolean, revision = 3) => ({ draft: draft(revision), legal_profile: legal, decision_schema: {}, actions: null,
  capabilities: { can_edit: true, can_preview: !stale, can_confirm: !stale, source_complete: true, source_stale: stale, reason_code: null } })
const findings = (lines: number, hash = 'before', rows = 267) => ({ source: source(lines * 4, hash, rows), line_count: lines,
  groups: lines ? [{ account_id: 1, account_code: '518', account_name: null, code: 'missing_activity_kind', line_count: lines }] : [] })

async function render(props: Record<string, unknown> = {}) {
  const w = mount(J6AssessmentWorkspace, { attachTo: document.body, props: { supplierId: 1, periodId: 7, canManage: true, reloadKey: 0, ...props },
    global: { plugins: [i18n], stubs: { RouterLink, ActionBar, J6BulkClassification: Bulk } } })
  await flushPromises()
  return w
}
type Wrapper = Awaited<ReturnType<typeof render>>
const state = (w: Wrapper) => w.get('[data-test=sources-state]').text().replace(/\s+/g, ' ')
async function classify(w: Wrapper) {
  await w.get('[data-test=source-findings-bulk]').trigger('click')
  w.getComponent({ name: 'BulkStub' }).vm.$emit('applied', {})
  await flushPromises()
}

beforeEach(() => {
  vi.resetAllMocks()
  const messages = { nonprofitTaxJ6: cs.nonprofitTaxJ6, nonprofitTax: cs.nonprofitTax }
  i18n.global.setLocaleMessage('cs', messages as never)
  i18n.global.setLocaleMessage('en', { nonprofitTaxJ6: en.nonprofitTaxJ6, nonprofitTax: en.nonprofitTax } as never)
  ;(i18n.global.locale as unknown as { value: string }).value = 'cs'
  api.periodSummary.mockResolvedValue({ source: source(8), latest: null })
  api.history.mockResolvedValue({ head: { assessment_id: null, revision_no: 0, status: null, legal_status: { kind: null, unprovable: false, conflict: null, manual: false } }, rows: [], after: null })
  api.currentDraft.mockResolvedValue(mine(false))
  api.draftSource.mockResolvedValue({ draft: draft(), rows: [], findings: [], after: null })
  api.sourceFindings.mockResolvedValue(findings(2))
  api.sourceFindingLines.mockResolvedValue({ rows: [], after: null })
  api.activities.mockResolvedValue({ rows: [], after: null })
  api.decisions.mockResolvedValue({ draft: draft(), rows: [], after: null })
  api.preview.mockResolvedValue({ summary: { assessed_result_cents: 0 }, preview_token: 'f'.repeat(64), preview_hash: 'b'.repeat(64), expires_in: 900 })
  api.previewPage.mockResolvedValue({ kind: 'result', rows: [], next_page: null })
  periodRecords.list.mockResolvedValue({ rows: [], next: null, head: 0 })
})

describe('J6 workspace source state', () => {
  it('reads the overview once and leaves the findings to the user', async () => {
    const w = await render()
    expect(state(w)).toBe('267 řádků, některé potřebují doplnit (8 zjištění)Zobrazit řádky')
    expect(api.periodSummary).toHaveBeenCalledTimes(1)
    expect(api.currentDraft).toHaveBeenCalledTimes(1)
    expect(api.sourceFindings).not.toHaveBeenCalled()
    expect(api.sourceFindingLines).not.toHaveBeenCalled()
    expect(api.preview).not.toHaveBeenCalled()
    w.unmount()
  })

  it('an open funding card follows records saved or cancelled in the period panel', async () => {
    api.fundingPools.mockResolvedValue({ draft: draft(), rows: [], after: null, period_states: {} })
    const w = await render()
    await w.get('[data-test=tab-pools]').trigger('click')
    await flushPromises()
    expect(api.fundingPools).toHaveBeenCalledTimes(1)
    const panel = w.getComponent({ name: 'J6PeriodRecordsPanel' })
    panel.vm.$emit('stored')
    await flushPromises()
    expect(api.fundingPools).toHaveBeenCalledTimes(2)
    panel.vm.$emit('cancelled')
    await flushPromises()
    expect(api.fundingPools).toHaveBeenCalledTimes(3)
    // Opačný směr: změna z karty zneplatní náhled a seznam uložených nahoře.
    const loaded = () => periodRecords.list.mock.calls.length
    await w.get('[data-test=period-records-list-toggle]').trigger('click')
    await flushPromises()
    const before = loaded()
    expect(before).toBeGreaterThan(0)
    w.getComponent({ name: 'J6FundingPanel' }).vm.$emit('stored')
    await flushPromises()
    expect(loaded()).toBe(before + 1)
    w.unmount()
  })

  it('shows complete sources without a finding count', async () => {
    api.periodSummary.mockResolvedValue({ source: source(0), latest: null })
    const w = await render()
    expect(state(w)).toBe('267 účetních řádkůPodklady jsou úplné')
    expect(w.find('[data-test=source-findings]').exists()).toBe(false)
    w.unmount()
  })

  it('counts lines, not findings, from one response once the lines are loaded', async () => {
    // Deník se od přehledu změnil: oba počty musí být ze stejné odpovědi (2 z 270), ne 2 z 267.
    api.sourceFindings.mockResolvedValue(findings(2, 'newer', 270))
    const w = await render()
    await w.get('[data-test=show-finding-rows]').trigger('click')
    await flushPromises()
    expect(state(w)).toBe('2 z 270 řádků potřebují doplnit')
    expect(api.sourceFindingLines).toHaveBeenCalledWith(1, 7, {}, null)
    w.unmount()
  })

  it('takes the row count of complete sources from the same response', async () => {
    api.sourceFindings.mockResolvedValue(findings(0, 'newer', 270))
    const w = await render()
    await w.get('[data-test=show-finding-rows]').trigger('click')
    // Tlačítko zmizí, fokus převezme panel zjištění.
    expect(document.activeElement).toBe(w.get('[data-test=source-findings]').element)
    await flushPromises()
    expect(state(w)).toBe('270 účetních řádkůPodklady jsou úplné')
    expect(w.get('[data-test=sources-state]').attributes('role')).toBe('status')
    w.unmount()
  })

  it.each([['cs', 1, '1 z 267 řádků potřebuje doplnit'], ['cs', 5, '5 z 267 řádků potřebuje doplnit'],
    ['en', 1, '1 of 267 rows needs completing'], ['en', 2, '2 of 267 rows need completing']] as const)('declines the counts (%s, %d)', async (locale, lines, text) => {
    ;(i18n.global.locale as unknown as { value: string }).value = locale
    api.sourceFindings.mockResolvedValue(findings(lines))
    const w = await render({ showFindings: true })
    expect(state(w)).toBe(text)
    w.unmount()
  })
})

describe('J6 workspace counts of an ambiguous fund entry', () => {
  const ambiguous = (rows: number) => ({ ...findings(1, 'before', rows), line_count: 3,
    groups: [{ account_id: 9, account_code: '911', account_name: null, code: 'fund_entry_ambiguous', line_count: 2 }, ...findings(1).groups] })

  it('never shows more rows to complete than rows in total', async () => {
    // Řádky složeného zápisu fondu nejsou v row_count podkladů.
    api.sourceFindings.mockResolvedValue(ambiguous(2))
    const w = await render({ showFindings: true })
    expect(state(w)).toBe('3 z 4 řádků potřebují doplnit')
    w.unmount()
  })

  it.each([['cs', '1 řádek, potřebuje doplnit'], ['en', '1 row, needs completing']] as const)('names the only row (%s)', async (locale, text) => {
    ;(i18n.global.locale as unknown as { value: string }).value = locale
    // Jediným řádkem je řádek fondu, který v row_count není.
    api.sourceFindings.mockResolvedValue({ ...findings(1, 'before', 0),
      groups: [{ account_id: 9, account_code: '911', account_name: null, code: 'fund_entry_ambiguous', line_count: 1 }] })
    const w = await render({ showFindings: true })
    expect(state(w)).toBe(text)
    w.unmount()
  })

  it.each([['cs', 0, 'podklady potřebují doplnit (1 zjištění)'], ['cs', 1, '1 řádek, podklady potřebují doplnit (1 zjištění)'],
    ['en', 0, 'the sources need completing (1 finding)']] as const)('does not claim complete sources without a source row (%s, %d)', async (locale, rows, text) => {
    ;(i18n.global.locale as unknown as { value: string }).value = locale
    api.periodSummary.mockResolvedValue({ source: source(1, 'before', rows), latest: null })
    const w = await render()
    expect(state(w)).toContain(text)
    w.unmount()
  })
})

describe('J6 workspace after a bulk classification', () => {
  it('takes the header from the findings response, checks the draft against it and keeps the result until it is closed', async () => {
    const w = await render()
    api.sourceFindings.mockResolvedValue(findings(0, 'after'))
    api.currentDraft.mockResolvedValue(mine(true))
    await classify(w)
    expect(state(w)).toContain('Podklady jsou úplné')
    // Jediný průchod podklady: přehled se znovu nenačítá a koncept dostane nový otisk.
    expect(api.periodSummary).toHaveBeenCalledTimes(1)
    expect(api.sourceFindings).toHaveBeenCalledTimes(1)
    expect(api.sourceFindingLines).not.toHaveBeenCalled()
    expect(api.currentDraft).toHaveBeenCalledTimes(2)
    expect(api.currentDraft).toHaveBeenLastCalledWith(1, 7, 'after')
    expect(w.find('[data-test=source-stale]').exists()).toBe(true)
    expect(w.get('[data-action=restore]').attributes('data-tier')).toBe('primary')
    expect(w.find('[data-test=source-findings-changed]').exists()).toBe(false)
    expect(w.find('[data-test=bulk-stub]').exists()).toBe(true)
    w.getComponent({ name: 'BulkStub' }).vm.$emit('close')
    await flushPromises()
    expect(w.find('[data-test=source-findings]').exists()).toBe(false)
    w.unmount()
  })

  it('keeps the open tab and an unsaved posture evidence', async () => {
    const w = await render()
    await w.get('[data-test=tab-activities]').trigger('click')
    await w.get('[data-test=profile-evidence]').setValue('Rozepsané doložení')
    api.sourceFindings.mockResolvedValue(findings(1, 'after'))
    await classify(w)
    expect(w.get('[data-test=tab-activities]').attributes('aria-selected')).toBe('true')
    expect((w.get('[data-test=profile-evidence]').element as HTMLTextAreaElement).value).toBe('Rozepsané doložení')
    w.unmount()
  })

  it('reads the draft again when another action moved it meanwhile and ignores the older answer', async () => {
    const w = await render()
    let release!: (value: unknown) => void
    api.currentDraft.mockReset()
    api.currentDraft.mockImplementationOnce(() => new Promise(resolve => { release = resolve })).mockResolvedValue(mine(true, 4))
    api.sourceFindings.mockResolvedValue(findings(1, 'after'))
    await classify(w)
    await w.get('[data-test=tab-activities]').trigger('click')
    w.getComponent({ name: 'J6ActivitiesPanel' }).vm.$emit('changed', { ...mine(false, 4), capabilities: { ...mine(false).capabilities, source_stale: null } })
    await flushPromises()
    release(mine(true, 3))
    await flushPromises()
    expect(api.currentDraft).toHaveBeenCalledTimes(2)
    expect(w.text()).toContain('Revize 4')
    expect(w.find('[data-test=source-stale]').exists()).toBe(true)
    w.unmount()
  })

  it('ignores the draft of a period left meanwhile', async () => {
    const w = await render()
    let release!: (value: unknown) => void
    api.currentDraft.mockReset()
    api.currentDraft.mockImplementationOnce(() => new Promise(resolve => { release = resolve })).mockResolvedValue(mine(false, 9))
    api.sourceFindings.mockResolvedValue(findings(1, 'after'))
    await classify(w)
    api.periodSummary.mockResolvedValue({ source: source(0, 'other'), latest: null })
    await w.setProps({ periodId: 8, reloadKey: 1 })
    await flushPromises()
    release(mine(true, 3))
    await flushPromises()
    expect(w.text()).toContain('Revize 9')
    expect(w.find('[data-test=source-stale]').exists()).toBe(false)
    w.unmount()
  })

  it('drops a prepared preview only when the draft no longer matches the sources', async () => {
    const w = await render()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test=confirm]').exists()).toBe(true)
    api.sourceFindings.mockResolvedValue(findings(1, 'after'))
    api.currentDraft.mockResolvedValue(mine(true))
    await classify(w)
    expect(w.find('[data-test=confirm]').exists()).toBe(false)
    w.unmount()
  })
})

describe('J6 workspace bulk classification races and failures', () => {
  const hold = <T,>() => { let release!: (value: T) => void; const promise = new Promise<T>(resolve => { release = resolve }); return { promise, release } }
  const overview = (finding: number, hash: string) => ({ source: source(finding, hash), latest: null })

  it('does not let an overview started before the classification overwrite the newer header', async () => {
    const w = await render()
    await w.get('[data-test=source-findings-bulk]').trigger('click')
    const old = hold<unknown>()
    api.periodSummary.mockReset()
    api.periodSummary.mockImplementationOnce(() => old.promise).mockResolvedValue(overview(4, 'after'))
    await w.setProps({ reloadKey: 1 })
    api.sourceFindings.mockResolvedValue(findings(1, 'after'))
    api.currentDraft.mockResolvedValue(mine(true))
    w.getComponent({ name: 'BulkStub' }).vm.$emit('applied', {})
    await flushPromises()
    old.release(overview(8, 'before'))
    await flushPromises()
    expect(state(w)).toContain('1 z 267 řádků potřebuje doplnit')
    expect(api.currentDraft).toHaveBeenLastCalledWith(1, 7, 'after')
    expect(w.find('[data-test=source-stale]').exists()).toBe(true)
    expect(w.find('[data-test=bulk-stub]').exists()).toBe(true)
    w.unmount()
  })

  it('does not carry the result over to another period', async () => {
    const w = await render()
    await w.get('[data-test=source-findings-bulk]').trigger('click')
    const bulk = w.getComponent({ name: 'BulkStub' })
    api.periodSummary.mockResolvedValue(overview(8, 'other'))
    await w.setProps({ periodId: 8, reloadKey: 1 })
    bulk.vm.$emit('applied', {})
    await flushPromises()
    expect(w.find('[data-test=bulk-stub]').exists()).toBe(false)
    expect(api.sourceFindings).not.toHaveBeenCalled()
    w.unmount()
  })

  it('withdraws the preview when the draft cannot be checked against the new sources', async () => {
    const w = await render()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    api.sourceFindings.mockResolvedValue(findings(1, 'after'))
    api.currentDraft.mockRejectedValue(new Error('timeout'))
    await classify(w)
    expect(w.find('[data-test=confirm]').exists()).toBe(false)
    expect(w.get('[data-test=draft-unverified]').attributes('role')).toBe('alert')
    // Box Postup o neověřeném konceptu nic netvrdí.
    expect(w.emitted('progress')!.at(-1)![0]).toMatchObject({ draft: null, groups: { state: 'none' } })
    w.unmount()
  })

  it('keeps the result and drops the old counts when the overview is reloaded over other sources', async () => {
    const w = await render()
    api.sourceFindings.mockRejectedValueOnce(new Error('timeout'))
    await classify(w)
    api.periodSummary.mockResolvedValue(overview(0, 'after'))
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    expect(w.find('[data-test=bulk-stub]').exists()).toBe(true)
    expect(state(w)).toContain('Podklady jsou úplné')
    expect(w.find('[role=alert]').exists()).toBe(false)
    w.unmount()
  })

  it.each([['changed', () => mine(true, 4)], ['deleted', () => ({ draft: null, capabilities: null, legal_profile: legal, decision_schema: null, actions: null })]] as const)(
    'asks for a reload instead of silently adopting a draft %s in another window', async (_name, answer) => {
      const w = await render()
      await w.get('[data-test=profile-evidence]').setValue('Rozepsané doložení')
      api.sourceFindings.mockResolvedValue(findings(1, 'after'))
      api.currentDraft.mockResolvedValue(answer())
      await classify(w)
      // Nová revize by otevřený editor pustila přepsat cizí rozhodnutí; formulář zůstává rozepsaný.
      expect(w.text()).toContain('Koncept nebo stránka se mezitím změnily.')
      expect(w.text()).not.toContain('Revize 4')
      expect(w.get('[role=alert]').text()).toBe(cs.nonprofitTaxJ6.errors.nonprofit_tax_draft_changed)
      expect((w.get('[data-test=profile-evidence]').element as HTMLTextAreaElement).value).toBe('Rozepsané doložení')
      expect(w.find('[data-test=bulk-stub]').exists()).toBe(true)
      w.unmount()
    })

  it('keeps the changed sources when an own write overtakes the draft check', async () => {
    const w = await render()
    await w.get('[data-test=tab-activities]').trigger('click')
    const panel = w.getComponent({ name: 'J6ActivitiesPanel' })
    panel.vm.$emit('busy', true)
    api.sourceFindings.mockResolvedValue(findings(1, 'after'))
    // Server zápis potvrdil dřív, než koncept přečetl; odpověď zápisu dorazí až potom a podklady neposuzuje.
    api.currentDraft.mockResolvedValue(mine(true, 4))
    await classify(w)
    expect(w.text()).not.toContain('Koncept nebo stránka se mezitím změnily.')
    panel.vm.$emit('changed', { ...mine(false, 4), capabilities: { ...mine(false).capabilities, source_stale: null } })
    panel.vm.$emit('busy', false)
    await flushPromises()
    expect(w.text()).toContain('Revize 4')
    expect(w.find('[data-test=source-stale]').exists()).toBe(true)
    w.unmount()
  })

  it('checks the draft again after an own write when the check failed meanwhile', async () => {
    const w = await render()
    await w.get('[data-test=tab-activities]').trigger('click')
    const panel = w.getComponent({ name: 'J6ActivitiesPanel' })
    panel.vm.$emit('busy', true)
    api.sourceFindings.mockResolvedValue(findings(1, 'after'))
    api.currentDraft.mockRejectedValueOnce(new Error('timeout')).mockResolvedValue(mine(true, 4))
    await classify(w)
    expect(w.find('[data-test=draft-unverified]').exists()).toBe(true)
    // Odpověď zápisu podklady neposuzuje: bez nového ověření by koncept vypadal aktuálně.
    panel.vm.$emit('changed', { ...mine(false, 4), capabilities: { ...mine(false).capabilities, source_stale: null } })
    panel.vm.$emit('busy', false)
    await flushPromises()
    expect(w.find('[data-test=source-stale]').exists()).toBe(true)
    expect(api.currentDraft).toHaveBeenCalledTimes(3)
    // Ověřeno: další akce už server znovu nevolá.
    panel.vm.$emit('busy', true)
    await flushPromises()
    panel.vm.$emit('busy', false)
    await flushPromises()
    expect(api.currentDraft).toHaveBeenCalledTimes(3)
    w.unmount()
  })

  it('keeps saying that the draft is unverified next to the error of another action until a check succeeds', async () => {
    const w = await render()
    api.sourceFindings.mockResolvedValue(findings(1, 'after'))
    api.currentDraft.mockRejectedValue(new Error('timeout'))
    await classify(w)
    api.preview.mockRejectedValue({ response: { status: 422, data: { error: { code: 'nonprofit_tax_review_required' } } } })
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(api.currentDraft).toHaveBeenCalledTimes(3)
    expect(w.text()).toContain(cs.nonprofitTaxJ6.errors.nonprofit_tax_review_required)
    expect(w.find('[data-test=draft-unverified]').exists()).toBe(true)
    // Akce, která plochu nezaneprázdní (historie), smaže jen společnou chybu.
    await w.get('[data-test=tab-history]').trigger('click')
    w.getComponent({ name: 'J6HistoryPanel' }).vm.$emit('started')
    await flushPromises()
    expect(w.find('[data-test=draft-unverified]').exists()).toBe(true)
    const answer = hold<unknown>()
    api.currentDraft.mockClear()
    api.currentDraft.mockImplementation(() => answer.promise)
    await w.get('[data-test=draft-verify]').trigger('click')
    expect(w.get('[data-test=draft-verify]').attributes('disabled')).toBeDefined()
    answer.release(mine(true))
    await flushPromises()
    expect(api.currentDraft).toHaveBeenCalledTimes(1)
    expect(w.find('[data-test=draft-unverified]').exists()).toBe(false)
    expect(w.find('[data-test=source-stale]').exists()).toBe(true)
    w.unmount()
  })

  it('keeps a preview made after a failed check: the server has just checked the sources', async () => {
    const w = await render()
    api.sourceFindings.mockResolvedValue(findings(1, 'after'))
    api.currentDraft.mockRejectedValue(new Error('timeout'))
    await classify(w)
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test=confirm]').exists()).toBe(true)
    expect(w.find('[data-test=draft-unverified]').exists()).toBe(false)
    expect(api.currentDraft).toHaveBeenCalledTimes(2)
    w.unmount()
  })

  it('still checks the draft when the sources were completed while the preview was being made', async () => {
    const w = await render()
    const pending = hold<unknown>()
    api.preview.mockImplementationOnce(() => pending.promise)
    await w.get('[data-action=preview]').trigger('click')
    api.sourceFindings.mockResolvedValue(findings(1, 'after'))
    api.currentDraft.mockRejectedValueOnce(new Error('timeout')).mockResolvedValue(mine(true))
    await classify(w)
    // Náhled vznikl nad podklady před doplněním.
    pending.release({ summary: { assessed_result_cents: 0 }, preview_token: 'f'.repeat(64), preview_hash: 'b'.repeat(64), expires_in: 900 })
    await flushPromises()
    expect(api.currentDraft).toHaveBeenCalledTimes(3)
    expect(w.find('[data-test=source-stale]').exists()).toBe(true)
    expect(w.find('[data-test=confirm]').exists()).toBe(false)
    w.unmount()
  })

  it('does not show a preview of the sources completed meanwhile when the draft check succeeds at once', async () => {
    const w = await render()
    const pending = hold<unknown>()
    api.preview.mockImplementationOnce(() => pending.promise)
    await w.get('[data-action=preview]').trigger('click')
    api.sourceFindings.mockResolvedValue(findings(1, 'after'))
    api.currentDraft.mockResolvedValue(mine(true))
    await classify(w)
    pending.release({ summary: { assessed_result_cents: 0 }, preview_token: 'f'.repeat(64), preview_hash: 'b'.repeat(64), expires_in: 900 })
    await flushPromises()
    expect(w.find('[data-test=source-stale]').exists()).toBe(true)
    expect(api.previewPage).not.toHaveBeenCalled()
    expect(w.find('[data-test=j6-summary]').exists()).toBe(false)
    w.unmount()
  })

  const decided = (id: string) => ({ draft: draft(), rows: [{ source_id: id, payload: { title: 'other', evidence: 'Synthetic ' + id } }], after: null })
  async function deleting(w: Wrapper) {
    api.decisions.mockResolvedValue(decided('line:1'))
    await w.get('[data-test=tab-decisions]').trigger('click')
    await flushPromises()
    const pending = hold<unknown>()
    api.patchDecisions.mockImplementationOnce(() => pending.promise)
    await w.get('[data-test=decision-row] button:last-of-type').trigger('click')
    expect(api.patchDecisions).toHaveBeenCalledTimes(1)
    return pending
  }

  it('drops the late answer of a decision deleted in the previous period', async () => {
    const w = await render()
    const pending = await deleting(w)
    api.decisions.mockClear()
    // Nové období koncept nemá: cizí by zůstal na ploše.
    api.currentDraft.mockResolvedValue({ draft: null, legal_profile: legal, decision_schema: {}, actions: null, capabilities: null })
    await w.setProps({ periodId: 8, reloadKey: 1 })
    await flushPromises()
    pending.release(mine(false, 4))
    await flushPromises()
    expect(api.decisions).not.toHaveBeenCalled()
    expect(w.text()).not.toContain('Revize 4')
    expect(w.find('[data-test=tab-decisions]').exists()).toBe(false)
    w.unmount()
  })

  it('reads the overview again when it was loaded during the write, and fills the open decisions', async () => {
    const w = await render()
    const pending = await deleting(w)
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    // Seznam otevřené záložky se po novém načtení přehledu nesmí tvářit prázdně.
    expect(w.findAll('[data-test=decision-row]')).toHaveLength(1)
    api.currentDraft.mockResolvedValue(mine(false, 4))
    api.decisions.mockResolvedValue({ draft: draft(4), rows: [], after: null })
    pending.release(mine(false, 4))
    await flushPromises()
    expect(api.periodSummary).toHaveBeenCalledTimes(3)
    expect(w.text()).toContain('Revize 4')
    expect(w.find('[data-test=decisions-empty]').exists()).toBe(true)
    w.unmount()
  })

  it('tells the failure of a write left behind in the previous period by a toast only', async () => {
    const w = await render()
    api.decisions.mockResolvedValue(decided('line:1'))
    await w.get('[data-test=tab-decisions]').trigger('click')
    await flushPromises()
    let refuse!: (value: unknown) => void
    api.patchDecisions.mockImplementationOnce(() => new Promise((_, reject) => { refuse = reject }))
    await w.get('[data-test=decision-row] button:last-of-type').trigger('click')
    await w.setProps({ periodId: 8, reloadKey: 1 })
    await flushPromises()
    refuse({ response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_changed' } } } })
    await flushPromises()
    expect(toast.error).toHaveBeenCalledWith('Období 2026: ' + cs.nonprofitTaxJ6.errors.nonprofit_tax_draft_changed)
    expect(w.find('[role=alert]').exists()).toBe(false)
    expect(w.text()).not.toContain(cs.nonprofitTaxJ6.stale)
    w.unmount()
  })

  const oneGroup = { revision: 3, declared_cohorts: [], after: null, groups: [{ key: 'expense|41|main|77|subject', branch: 'expense', account_id: 41,
      activity: 'main', activity_kind_id: 77, tax_regime: 'subject', account_code: '501000', rows: 2, amount_cents: -200, decided: 0, writable: 2, exceptions: [], titles: [], cohorts: [] }] }

  it('does not let the late list of decisions bring a deleted row back', async () => {
    const w = await render()
    const older = hold<unknown>()
    api.decisions.mockImplementationOnce(() => older.promise)
    await w.get('[data-test=tab-decisions]').trigger('click')
    // Načítaný seznam se netváří jako prázdný.
    expect(w.find('[data-test=decisions-empty]').exists()).toBe(false)
    await w.get('[data-test=tab-decisions]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test=decisions-empty]').exists()).toBe(true)
    older.release(decided('line:1'))
    await flushPromises()
    expect(w.findAll('[data-test=decision-row]')).toHaveLength(0)
    w.unmount()
  })

  it('keeps the decisions listed after the profile revision is pinned', async () => {
    const pinnable = { ...legal, state: 'unpinned_same_kind', current: { revision_no: 2, kind: 'narrow_vpp' }, pinnable: true }
    api.currentDraft.mockResolvedValue({ ...mine(false), legal_profile: pinnable })
    const w = await render()
    api.decisions.mockResolvedValue(decided('line:1'))
    await w.get('[data-test=tab-decisions]').trigger('click')
    await flushPromises()
    api.pinLegalProfile.mockResolvedValue({ ...mine(false, 4), legal_profile: pinnable })
    await w.get('[data-test=legal-profile-pin]').trigger('click')
    await flushPromises()
    expect(w.text()).toContain('Revize 4')
    expect(w.findAll('[data-test=decision-row]')).toHaveLength(1)
    w.unmount()
  })

  it.each(['preview', 'confirm', 'open'] as const)('drops the late answer of another period (%s)', async (kind) => {
    const none = { draft: null, legal_profile: legal, decision_schema: {}, actions: null, capabilities: null }
    if (kind === 'open') api.currentDraft.mockResolvedValue(none)
    const w = await render()
    const pending = hold<unknown>()
    const call = kind === 'open' ? api.openDraft : api[kind]
    if (kind === 'open') {
      await w.get('[data-test=profile-kind]').setValue('narrow_vpp')
      await w.get('[data-test=profile-evidence]').setValue('Synthetic statutes')
    }
    if (kind === 'confirm') {
      await w.get('[data-action=preview]').trigger('click')
      await flushPromises()
      await w.get('[data-test=confirm-reason]').setValue('Synthetic reason')
      await w.get('[data-test=confirm-ack]').setValue(true)
    }
    call.mockImplementationOnce(() => pending.promise)
    await w.get(kind === 'confirm' ? '[data-test=confirm]' : `[data-action=${kind}]`).trigger('click')
    expect(call).toHaveBeenCalledTimes(1)
    api.previewPage.mockClear()
    api.currentDraft.mockResolvedValue(kind === 'open' ? none : mine(false, 9))
    await w.setProps({ periodId: 8, reloadKey: 1 })
    await flushPromises()
    pending.release(kind === 'preview' ? { summary: { assessed_result_cents: 0 }, preview_token: 'f'.repeat(64), preview_hash: 'b'.repeat(64), expires_in: 900 } : mine(false, 4))
    await flushPromises()
    expect(api.periodSummary).toHaveBeenCalledTimes(2)
    expect(api.previewPage).not.toHaveBeenCalled()
    expect(w.text()).not.toContain('Revize 4')
    expect(w.text().includes('Revize 9')).toBe(kind !== 'open')
    expect(w.get('[data-action=refresh]').attributes('disabled')).toBeUndefined()
    w.unmount()
  })

  it('reads the period again when a write of its first visit ends after a return to it', async () => {
    const w = await render()
    const pending = await deleting(w)
    await w.setProps({ periodId: 8, reloadKey: 1 })
    await flushPromises()
    await w.setProps({ periodId: 7, reloadKey: 2 })
    await flushPromises()
    api.currentDraft.mockResolvedValue(mine(false, 4))
    pending.release(mine(false, 4))
    await flushPromises()
    expect(api.periodSummary.mock.calls.map(call => call[1])).toEqual([7, 8, 7, 7])
    expect(w.text()).toContain('Revize 4')
    w.unmount()
  })

  it('keeps a preview finished after a return to the page and says when it had to be dropped', async () => {
    const w = await render()
    const first = hold<unknown>()
    const receipt = { summary: { assessed_result_cents: 0 }, preview_token: 'f'.repeat(64), preview_hash: 'b'.repeat(64), expires_in: 900 }
    api.preview.mockImplementationOnce(() => first.promise)
    await w.get('[data-action=preview]').trigger('click')
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    first.release(receipt)
    await flushPromises()
    expect(w.find('[data-test=confirm]').exists()).toBe(true)
    const second = hold<unknown>()
    api.preview.mockImplementationOnce(() => second.promise)
    await w.get('[data-action=preview]').trigger('click')
    // Doplněné podklady, jejichž ověření ještě běží: náhled se neukáže ani na chvíli.
    api.sourceFindings.mockResolvedValue(findings(1, 'after'))
    api.currentDraft.mockImplementation(() => new Promise(() => {}))
    await classify(w)
    second.release(receipt)
    await flushPromises()
    expect(w.get('[role=alert]').text()).toBe(cs.nonprofitTaxJ6.previewDropped)
    expect(api.previewPage).toHaveBeenCalledTimes(1)
    w.unmount()
  })

  it.each([true, false])('waits with the reload for a running restore of the draft (success %s)', async (success) => {
    api.currentDraft.mockResolvedValue(mine(true))
    api.restorePreview.mockResolvedValue({ preview_token: 'c'.repeat(64), plan_hash: 'b'.repeat(64), posture_changed: false, source_changed: true, expires_in: 900,
      counts: { carried: 1, carried_result_changed: 0, review: 0, invalid: 0, changed: 0, vanished: 0, unverified: 0, new: 0, proposals: 0 },
      target: { profile: { kind: 'narrow_vpp', evidence: 'Synthetic statutes' }, legal_profile: null, method: false } })
    const w = await render()
    await w.get('[data-action=restore]').trigger('click')
    await flushPromises()
    await w.get('[data-test=restore-preview]').trigger('click')
    await flushPromises()
    let settle!: (ok: boolean) => void
    api.restore.mockImplementationOnce(() => new Promise((resolve, reject) => { settle = ok => ok ? resolve(mine(false, 4)) : reject(new Error('timeout')) }))
    await w.get('[data-test=restore-apply]').trigger('click')
    w.getComponent({ name: 'J6DraftRestorePanel' }).getComponent({ name: 'ConfirmDialog' }).vm.$emit('confirm')
    await flushPromises()
    expect(api.restore).toHaveBeenCalledTimes(1)
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    expect(api.periodSummary).toHaveBeenCalledTimes(1)
    api.currentDraft.mockResolvedValue(mine(false, 4))
    settle(success)
    await flushPromises()
    expect(api.periodSummary).toHaveBeenCalledTimes(success ? 2 : 1)
    expect(w.text().includes('Revize 4')).toBe(success)
    expect(w.find('[data-test=overview-held]').exists()).toBe(!success)
    if (!success) expect(w.get('[role=alert]').text()).toBe('timeout')
    w.unmount()
  })

  const confirmed = { id: 31, revision_no: 1, status: 'confirmed', storage_version: 'paged_v2', created_at: '2026-12-01', source_input_hash: 'a'.repeat(64) }
  it.each([[true, 'withdraw'], [false, 'withdraw'], [true, 'convert'], [false, 'convert']] as const)('waits with the reload for a running change of the history (success %s, %s)', async (success, kind) => {
    api.history.mockResolvedValue({ head: { assessment_id: 31, revision_no: 1, status: 'confirmed', legal_status: { kind: null, unprovable: false, conflict: false, manual: false } },
      rows: [{ ...confirmed, storage_version: kind === 'withdraw' ? 'paged_v2' : 'legacy_v1' }], after: null })
    const w = await render()
    await w.get('[data-test=tab-history]').trigger('click')
    await w.get(`[data-test=${kind}]`).trigger('click')
    await w.get('[data-test=history-reason]').setValue('Synthetic reason')
    await w.get('[data-test=history-ack]').setValue(true)
    let settle!: (ok: boolean) => void
    api[kind].mockImplementationOnce(() => new Promise((resolve, reject) => { settle = ok => ok ? resolve({}) : reject(new Error('timeout')) }))
    await w.get('[data-test=history-confirm]').trigger('click')
    expect(api[kind]).toHaveBeenCalledTimes(1)
    // Jiná akce by panel odpojila a výsledek by se ztratil.
    expect(w.get('[data-action=preview]').attributes('disabled')).toBeDefined()
    expect(w.get('[data-action=refresh]').attributes('data-reason')).toBe(cs.nonprofitTaxJ6.refreshAfterWrite)
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    expect(api.periodSummary).toHaveBeenCalledTimes(1)
    settle(success)
    await flushPromises()
    // Výsledek i odložené načtení dohromady jen jednou.
    expect(api.periodSummary).toHaveBeenCalledTimes(success ? 2 : 1)
    if (success) expect(toast.success).toHaveBeenCalledTimes(1)
    else expect(w.get('[role=alert]').text()).toBe('timeout')
    expect(w.get('[data-action=refresh]').attributes('disabled')).toBeUndefined()
    w.unmount()
  })

  it.each(['decisions', 'patchDecisions'] as const)('does not call the decisions empty when the draft was changed elsewhere (%s)', async (call) => {
    const w = await render()
    api.decisions.mockResolvedValue(decided('line:1'))
    if (call === 'patchDecisions') {
      await w.get('[data-test=tab-decisions]').trigger('click')
      await flushPromises()
    }
    api[call].mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_changed' } } } })
    await w.get(call === 'decisions' ? '[data-test=tab-decisions]' : '[data-test=decision-row] button:last-of-type').trigger('click')
    await flushPromises()
    expect(w.text()).toContain(cs.nonprofitTaxJ6.stale)
    expect(w.find('[data-test=decisions-empty]').exists()).toBe(false)
    w.unmount()
  })

  it('does not lock the newer draft by the refusal of a preview of the older one', async () => {
    const w = await render()
    let refuse!: (value: unknown) => void
    api.preview.mockImplementationOnce(() => new Promise((_, reject) => { refuse = reject }))
    await w.get('[data-action=preview]').trigger('click')
    api.currentDraft.mockResolvedValue(mine(false, 4))
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    refuse({ response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_changed' } } } })
    await flushPromises()
    expect(w.text()).not.toContain(cs.nonprofitTaxJ6.stale)
    expect(w.get('[role=alert]').text()).toBe(cs.nonprofitTaxJ6.previewDropped)
    w.unmount()
  })

  it('does not jump to an empty preview when the reload ended with another error', async () => {
    const w = await render()
    await w.get('[data-test=tab-decisions]').trigger('click')
    await flushPromises()
    const page = hold<unknown>()
    api.previewPage.mockImplementationOnce(() => page.promise)
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    api.decisions.mockRejectedValueOnce(new Error('timeout'))
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    page.release({ kind: 'result', rows: [], next_page: null })
    await flushPromises()
    expect(w.get('[data-test=tab-decisions]').attributes('aria-selected')).toBe('true')
    expect(w.get('[role=alert]').text()).toBe('timeout')
    w.unmount()
  })

  it('keeps the actions locked during a withdrawal when the restore panel is closed', async () => {
    api.currentDraft.mockResolvedValue(mine(true))
    const w = await render()
    await w.get('[data-action=restore]').trigger('click')
    await w.get('[data-test=tab-history]').trigger('click')
    await flushPromises()
    const history = w.getComponent({ name: 'J6HistoryPanel' })
    const restore = w.getComponent({ name: 'J6DraftRestorePanel' })
    history.vm.$emit('writing', true)
    await w.vm.$nextTick()
    // Otevřený panel obnovy mezitím dočte náhled a zavře se.
    for (const step of [['busy', true], ['busy', false], ['writing', false], ['close']] as const) restore.vm.$emit(...(step as unknown as [string, boolean]))
    await flushPromises()
    expect(w.getComponent({ name: 'J6HistoryPanel' }).props('busy')).toBe(true)
    expect(w.get('[data-action=refresh]').attributes('disabled')).toBeDefined()
    history.vm.$emit('writing', false)
    await flushPromises()
    expect(w.getComponent({ name: 'J6HistoryPanel' }).props('busy')).toBe(false)
    expect(w.get('[data-action=refresh]').attributes('disabled')).toBeUndefined()
    w.unmount()
  })

  it.each([7, 8])('does not jump to an empty preview when its page arrives after a reload (period %d)', async (period) => {
    const w = await render()
    const page = hold<unknown>()
    api.previewPage.mockImplementationOnce(() => page.promise)
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    await w.setProps({ periodId: period, reloadKey: 1 })
    await flushPromises()
    page.release({ kind: 'result', rows: [], next_page: null })
    await flushPromises()
    expect(w.get('[data-test=tab-preview]').attributes('aria-selected')).toBe('false')
    expect(w.find('[role=alert]').exists()).toBe(period === 7)
    w.unmount()
  })

  it('reports an unfinished group write under the period and company it belongs to', async () => {
    api.sourceGroups.mockResolvedValue(oneGroup)
    const w = await render()
    await w.get('[data-test=source-mode-groups]').trigger('click')
    await flushPromises()
    await w.get('[data-test=group-decide]').trigger('click')
    const panel = w.getComponent({ name: 'J6GroupDecisionPanel' })
    const report = (panel.props('leaveReport') as () => (message: string) => void)()
    panel.vm.$emit('running', true)
    await w.setProps({ supplierId: 2, periodId: 9, reloadKey: 1 })
    panel.vm.$emit('running', false)
    await flushPromises()
    expect(api.periodSummary).toHaveBeenLastCalledWith(2, 9)
    // Hláška projde i po odchodu ze stránky a drží období, ve kterém zápis začal.
    w.unmount()
    report('Synthetic message')
    expect(toast.error).toHaveBeenCalledWith('Předchozí firma, období 2026: Synthetic message')
  })

  it('keeps the row editor with its error when the write is refused during a postponed reload', async () => {
    const w = await render()
    w.getComponent({ name: 'J6SourceTable' }).vm.$emit('assess', { row: { id: 'line:1', activity_kind_id: null }, decision: null, entry: null })
    await flushPromises()
    const editor = w.getComponent({ name: 'J6DecisionEditor' })
    editor.vm.$emit('busy', true)
    await w.setProps({ reloadKey: 1 })
    // Editor uvolní plochu dřív, než předá chybu.
    editor.vm.$emit('busy', false)
    editor.vm.$emit('failed', new Error('timeout'))
    await flushPromises()
    expect(w.findComponent({ name: 'J6DecisionEditor' }).exists()).toBe(true)
    expect(api.periodSummary).toHaveBeenCalledTimes(1)
    expect(w.find('[data-test=overview-held]').exists()).toBe(true)
    w.unmount()
  })

  it('still reads the overview after leaving an open group for the activities', async () => {
    api.sourceGroups.mockResolvedValue(oneGroup)
    const w = await render()
    await w.get('[data-test=source-mode-groups]').trigger('click')
    await flushPromises()
    await w.get('[data-test=group-decide]').trigger('click')
    expect(w.get('[data-action=refresh]').attributes('data-reason')).toBe(cs.nonprofitTaxJ6.refreshAfterGroup)
    w.getComponent({ name: 'J6GroupDecisionPanel' }).vm.$emit('declare-activity')
    await flushPromises()
    expect(w.get('[data-test=tab-activities]').attributes('aria-selected')).toBe('true')
    expect(w.get('[data-action=refresh]').attributes('disabled')).toBeUndefined()
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    expect(api.periodSummary).toHaveBeenCalledTimes(2)
    w.unmount()
  })

  it('leaves the reload of a page changed elsewhere to its notice, but reads another period at once', async () => {
    api.sourceGroups.mockResolvedValue(oneGroup)
    const w = await render()
    await w.get('[data-test=source-mode-groups]').trigger('click')
    await flushPromises()
    await w.get('[data-test=group-decide]').trigger('click')
    await w.setProps({ reloadKey: 1 })
    w.getComponent({ name: 'J6GroupDecisionPanel' }).vm.$emit('failed', { response: { status: 404, data: { error: { code: 'nonprofit_tax_draft_not_found' } } } })
    await flushPromises()
    expect(w.text()).toContain(cs.nonprofitTaxJ6.stale)
    expect(api.periodSummary).toHaveBeenCalledTimes(1)
    await w.get('[data-action=refresh]').trigger('click')
    await flushPromises()
    expect(api.periodSummary).toHaveBeenCalledTimes(2)
    await w.get('[data-test=group-decide]').trigger('click')
    await w.setProps({ periodId: 8, reloadKey: 2 })
    await flushPromises()
    expect(api.periodSummary).toHaveBeenLastCalledWith(1, 8)
    w.unmount()
  })

  it('keeps the group panel after a stopped write and reads the overview once it is closed', async () => {
    api.sourceGroups.mockResolvedValue(oneGroup)
    const w = await render()
    await w.get('[data-test=source-mode-groups]').trigger('click')
    await flushPromises()
    await w.get('[data-test=group-decide]').trigger('click')
    const panel = () => w.findComponent({ name: 'J6GroupDecisionPanel' })
    panel().vm.$emit('running', true)
    await w.setProps({ reloadKey: 1 })
    // Zastavený zápis svou hlášku i šablonu drží v panelu.
    panel().vm.$emit('running', false)
    await flushPromises()
    expect(panel().exists()).toBe(true)
    expect(api.periodSummary).toHaveBeenCalledTimes(1)
    panel().vm.$emit('close')
    await flushPromises()
    expect(panel().exists()).toBe(false)
    expect(api.periodSummary).toHaveBeenCalledTimes(2)
    w.unmount()
  })

  it('checks the draft against the completed sources also after a refused write that postponed the reload', async () => {
    const w = await render()
    await w.get('[data-test=tab-activities]').trigger('click')
    const panel = w.getComponent({ name: 'J6ActivitiesPanel' })
    api.sourceFindings.mockResolvedValue(findings(1, 'after'))
    // Ověření běží se zápisem panelu: revize se liší, rozhodne až konec zápisu.
    api.currentDraft.mockResolvedValueOnce(mine(true, 4)).mockResolvedValue(mine(true))
    panel.vm.$emit('busy', true)
    await classify(w)
    await w.setProps({ reloadKey: 1 })
    panel.vm.$emit('failed', { response: { status: 422, data: { error: { code: 'nonprofit_tax_review_required' } } } })
    panel.vm.$emit('busy', false)
    await flushPromises()
    expect(api.currentDraft).toHaveBeenCalledTimes(3)
    expect(w.find('[data-test=source-stale]').exists()).toBe(true)
    expect(w.findComponent({ name: 'J6ActivitiesPanel' }).exists()).toBe(true)
    w.unmount()
  })

  it('keeps the refused form and its error instead of the postponed reload', async () => {
    const w = await render()
    await w.get('[data-test=tab-activities]').trigger('click')
    const panel = w.getComponent({ name: 'J6ActivitiesPanel' })
    panel.vm.$emit('busy', true)
    await w.setProps({ reloadKey: 1 })
    panel.vm.$emit('failed', { response: { status: 422, data: { error: { code: 'nonprofit_tax_review_required' } } } })
    panel.vm.$emit('busy', false)
    await flushPromises()
    expect(w.get('[role=alert]').text()).toBe(cs.nonprofitTaxJ6.errors.nonprofit_tax_review_required)
    expect(w.findComponent({ name: 'J6ActivitiesPanel' }).exists()).toBe(true)
    expect(api.periodSummary).toHaveBeenCalledTimes(1)
    // Přehled se nenačetl: plocha to řekne a úspěšný zápis ho dožene.
    expect(w.get('[data-test=overview-held]').text()).toBe(cs.nonprofitTaxJ6.overviewHeld)
    panel.vm.$emit('busy', true)
    panel.vm.$emit('changed', mine(false, 4))
    panel.vm.$emit('busy', false)
    await flushPromises()
    expect(api.periodSummary).toHaveBeenCalledTimes(2)
    expect(w.find('[data-test=overview-held]').exists()).toBe(false)
    // Do jiného období se přehled načte i po chybě.
    toast.error.mockClear()
    const next = w.getComponent({ name: 'J6ActivitiesPanel' })
    next.vm.$emit('busy', true)
    await w.setProps({ periodId: 8, reloadKey: 2 })
    next.vm.$emit('failed', new Error('timeout'))
    next.vm.$emit('busy', false)
    await flushPromises()
    expect(api.periodSummary).toHaveBeenLastCalledWith(1, 8)
    expect(w.find('[role=alert]').exists()).toBe(false)
    expect(toast.error).toHaveBeenCalledWith('Období 2026: timeout')
    w.unmount()
  })

  it('does not ask for the decisions of the next period with the draft of the previous one', async () => {
    const w = await render()
    w.getComponent({ name: 'J6SourceTable' }).vm.$emit('assess', { row: { id: 'line:1', activity_kind_id: null }, decision: null, entry: null })
    await w.get('[data-test=tab-decisions]').trigger('click')
    await flushPromises()
    api.decisions.mockClear()
    const editor = w.getComponent({ name: 'J6DecisionEditor' })
    api.currentDraft.mockResolvedValue({ ...mine(false), draft: { ...draft(), id: 12, period_id: 8 } })
    editor.vm.$emit('busy', true)
    await w.setProps({ periodId: 8, reloadKey: 1 })
    editor.vm.$emit('busy', false)
    editor.vm.$emit('saved', mine(false, 4))
    await flushPromises()
    expect(api.decisions).not.toHaveBeenCalledWith(1, 8, 11, null, expect.anything())
    expect(api.decisions).toHaveBeenCalledWith(1, 8, 12, null, expect.anything())
    expect(api.periodSummary).toHaveBeenLastCalledWith(1, 8)
    w.unmount()
  })

  it('keeps the panel until its write ends, so neither the result nor the error is lost', async () => {
    const w = await render()
    await w.get('[data-test=tab-activities]').trigger('click')
    const panel = w.getComponent({ name: 'J6ActivitiesPanel' })
    panel.vm.$emit('busy', true)
    await w.get('[data-test=tab-source]').trigger('click')
    expect(w.get('[data-test=tab-activities]').attributes('aria-selected')).toBe('true')
    expect(w.get('[data-action=refresh]').attributes('disabled')).toBeDefined()
    // Návrat do záložky (KeepAlive) přehled načte až po zápisu.
    await w.setProps({ reloadKey: 1 })
    await flushPromises()
    expect(api.periodSummary).toHaveBeenCalledTimes(1)
    panel.vm.$emit('changed', mine(false, 4))
    api.currentDraft.mockResolvedValue(mine(false, 4))
    panel.vm.$emit('busy', false)
    await flushPromises()
    // Odložené načtení proběhne jednou a už nad uloženou revizí.
    expect(api.periodSummary).toHaveBeenCalledTimes(2)
    expect(api.currentDraft).toHaveBeenCalledTimes(2)
    expect(w.text()).toContain('Revize 4')
    await w.get('[data-test=tab-source]').trigger('click')
    expect(w.get('[data-test=tab-source]').attributes('aria-selected')).toBe('true')
    w.unmount()
  })

  it('replaces the leftovers of an older error with the notice and offers the reload as the main step', async () => {
    api.draftSource.mockImplementation((_s, _p, _d, _after, _l, filter) => Promise.resolve({ draft: draft(), findings: [], after: null,
      rows: filter?.source_id ? [{ id: 'line:1', activity_kind_id: 77 }] : [] }))
    api.preview.mockRejectedValue({ response: { status: 422, data: { error: { code: 'nonprofit_tax_facts_incomplete', field: 'activity_kind_id', source_id: 'line:1',
      message: 'Druh činnosti řádku nemá v konceptu doložení.' } } } })
    const w = await render()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test=error-declare-activity]').exists()).toBe(true)
    api.sourceFindings.mockResolvedValue(findings(1, 'after'))
    api.currentDraft.mockResolvedValue(mine(false, 4))
    await classify(w)
    expect(w.get('[role=alert]').text()).toBe(cs.nonprofitTaxJ6.errors.nonprofit_tax_draft_changed)
    expect(w.find('[data-test=error-declare-activity]').exists()).toBe(false)
    expect(w.get('[data-action=refresh]').attributes('data-tier')).toBe('primary')
    expect(w.get('[data-action=preview]').attributes('data-tier')).toBe('secondary')
    w.unmount()
  })

  it('reports a foreign change also when the own write failed', async () => {
    const w = await render()
    await w.get('[data-test=tab-activities]').trigger('click')
    const panel = w.getComponent({ name: 'J6ActivitiesPanel' })
    panel.vm.$emit('busy', true)
    api.sourceFindings.mockResolvedValue(findings(1, 'after'))
    api.currentDraft.mockResolvedValue(mine(true, 4))
    await classify(w)
    panel.vm.$emit('failed', new Error('timeout'))
    panel.vm.$emit('busy', false)
    await flushPromises()
    expect(w.get('[role=alert]').text()).toBe(cs.nonprofitTaxJ6.errors.nonprofit_tax_draft_changed)
    expect(w.text()).not.toContain('Revize 4')
    w.unmount()
  })

  it('forgets a pending check when another period is opened', async () => {
    const w = await render()
    const pending = hold<unknown>()
    api.preview.mockImplementationOnce(() => pending.promise)
    await w.get('[data-action=preview]').trigger('click')
    api.sourceFindings.mockResolvedValue(findings(1, 'after'))
    api.currentDraft.mockResolvedValue(mine(true, 4))
    await classify(w)
    // Přehled období 8 selže, hlavička období 7 proto zůstane.
    api.periodSummary.mockRejectedValue(new Error('timeout'))
    await w.setProps({ periodId: 8, reloadKey: 1 })
    await flushPromises()
    pending.release(Promise.reject(new Error('timeout')))
    await flushPromises()
    expect(api.currentDraft).not.toHaveBeenCalledWith(1, 8, 'after')
    expect(w.text()).not.toContain('Revize 4')
    w.unmount()
  })

  it('does not overwrite the typed posture by a draft opened in another window', async () => {
    api.currentDraft.mockResolvedValue({ draft: null, capabilities: null, legal_profile: legal, decision_schema: null, actions: null })
    const w = await render()
    await w.get('[data-test=profile-evidence]').setValue('Rozepsané doložení')
    api.sourceFindings.mockResolvedValue(findings(1, 'after'))
    api.currentDraft.mockResolvedValue(mine(false))
    await classify(w)
    expect((w.get('[data-test=profile-evidence]').element as HTMLTextAreaElement).value).toBe('Rozepsané doložení')
    expect(w.get('[role=alert]').text()).toBe(cs.nonprofitTaxJ6.errors.nonprofit_tax_draft_changed)
    expect(w.get('[data-action=refresh]').attributes('data-tier')).toBe('primary')
    expect(w.get('[data-action=open]').attributes('data-tier')).toBe('secondary')
    expect(w.get('[data-action=open]').attributes('disabled')).toBeDefined()
    w.unmount()
  })

  it('does not show the counts of the next period under the header of the previous one', async () => {
    const w = await render({ showFindings: true })
    expect(state(w)).toContain('2 z 267')
    const next = hold<unknown>()
    api.periodSummary.mockImplementationOnce(() => next.promise)
    api.sourceFindings.mockResolvedValue(findings(5, 'other', 90))
    await w.setProps({ periodId: 8, reloadKey: 1 })
    await flushPromises()
    expect(state(w)).not.toContain('90')
    next.release({ source: { ...source(20, 'other', 90), header: { period: { ...period, id: 8 }, ruleset: 'r' } }, latest: null })
    await flushPromises()
    expect(state(w)).toContain('5 z 90')
    w.unmount()
  })

  it('makes the restore the main action only once the posture form is filled in and says what is missing', async () => {
    const stale = mine(true)
    api.currentDraft.mockResolvedValue(stale)
    const w = await render()
    expect(w.get('[data-action=restore]').attributes('data-tier')).toBe('primary')
    await w.get('[data-test=profile-evidence]').setValue('')
    const restore = w.get('[data-action=restore]')
    expect(restore.attributes('data-tier')).toBe('secondary')
    expect(restore.attributes('data-reason')).toContain('Vyplňte postavení a jeho doložení')
    w.unmount()
  })

  it('postpones the draft check while a group write runs', async () => {
    const w = await render()
    await w.get('[data-test=source-mode-groups]').trigger('click')
    const groups = w.getComponent({ name: 'J6SourceGroups' })
    groups.vm.$emit('running', true)
    api.sourceFindings.mockResolvedValue(findings(1, 'after'))
    await classify(w)
    expect(api.currentDraft).toHaveBeenCalledTimes(1)
    api.periodSummary.mockResolvedValue(overview(4, 'after'))
    groups.vm.$emit('running', false)
    await flushPromises()
    expect(api.currentDraft).toHaveBeenLastCalledWith(1, 7, 'after')
    w.unmount()
  })

  it('shows the reader fields that cannot be edited', async () => {
    const w = await render({ canManage: false })
    for (const field of ['profile-kind', 'profile-evidence', 'manual-method']) expect(w.get(`[data-test=${field}]`).attributes('disabled'), field).toBeDefined()
    w.unmount()
  })
  it('moves to the preview after preparing it', async () => {
    const w = await render(), here = vi.spyOn(document, 'hasFocus').mockReturnValue(false)
    // Uživatel mezitím píše v jiném panelu: klávesnici mu náhled nevezme.
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(document.activeElement).not.toBe(w.get('[data-test=tab-preview]').element)
    here.mockReturnValue(true)
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(document.activeElement).toBe(w.get('[data-test=tab-preview]').element)
    here.mockRestore()
    w.unmount()
  })
  it('refreshes only the header for a reader', async () => {
    const w = await render({ canManage: false })
    api.sourceFindings.mockResolvedValue(findings(1, 'after'))
    await classify(w)
    expect(state(w)).toContain('1 z 267 řádků potřebuje doplnit')
    expect(api.currentDraft).not.toHaveBeenCalled()
    w.unmount()
  })
})

describe('J6 workspace preview and confirmation', () => {
  it('names the step under the restore preview by what it does, apart from the button that opens the panel', async () => {
    api.currentDraft.mockResolvedValue(mine(true))
    api.restorePreview.mockResolvedValue({ preview_token: 'c'.repeat(64), plan_hash: 'b'.repeat(64), posture_changed: false, source_changed: true, expires_in: 900,
      counts: { carried: 1, carried_result_changed: 0, review: 0, invalid: 0, changed: 0, vanished: 0, unverified: 0, new: 0, proposals: 0 },
      target: { profile: { kind: 'narrow_vpp', evidence: 'Synthetic statutes' }, legal_profile: null, method: false } })
    api.restorePreviewPage.mockResolvedValue({ kind: 'carried', rows: [], next_page: null })
    const w = await render()
    expect(w.get('[data-action=restore]').text()).toBe('Obnovit koncept')
    await w.get('[data-action=restore]').trigger('click')
    await flushPromises()
    await w.get('[data-test=restore-preview]').trigger('click')
    await flushPromises()
    expect(w.get('[data-test=restore-apply]').text()).toBe('Převzít a obnovit')
    w.unmount()
  })

  it('says that the preview does not survive a reload and prepares it from the tab', async () => {
    const w = await render()
    await w.get('[data-test=tab-preview]').trigger('click')
    expect(w.get('[data-test=no-preview]').text()).toContain('Náhled se po obnovení stránky nezachová, připravte ho znovu.')
    await w.get('[data-test=preview-again]').trigger('click')
    await flushPromises()
    expect(api.preview).toHaveBeenCalledWith(1, 7, 11, 3)
    expect(w.find('[data-test=no-preview]').exists()).toBe(false)
    w.unmount()
  })

  it('shows why the server refused the preview even without a row', async () => {
    const w = await render()
    api.preview.mockRejectedValueOnce({ response: { status: 422, data: { error: { code: 'nonprofit_tax_review_required', message: 'Synthetic earlier year reason' } } } })
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.get('[role=alert]').text()).toContain('Synthetic earlier year reason')
    w.unmount()
  })

  it('identifies the unlinked refund and shows its remedy instead of a generic review error', async () => {
    const w = await render()
    const message = 'Vratku přidejte do fondu s původním řádkem.'
    api.preview.mockRejectedValueOnce({ response: { status: 422, data: { error: { code: 'nonprofit_tax_review_required', message, source_id: 'line:42',
      lines: { 'line:42': { entry_id: 9, date: '2026-05-31', document_no: 'SYN-7', description: 'Syntetická vratka', partner: null } } } } } })
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    const alert = w.get('[role=alert]').text()
    expect(alert).toContain(message + ' Týká se řádku: SYN-7 · Syntetická vratka · ')
    expect(alert).not.toContain('42')
    w.unmount()
  })

  it('requires a new preview and acknowledgement after an earlier funding revision changes', async () => {
    const w = await render()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    await w.get('[data-test=confirm-reason]').setValue('Synthetic review')
    await w.get('[data-test=confirm-ack]').setValue(true)
    api.confirm.mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_preview_changed' } } } })
    await w.get('[data-test=confirm]').trigger('click')
    await flushPromises()
    expect(api.confirm).toHaveBeenCalledWith(1, 7, 11, expect.objectContaining({ expected_preview_hash: 'b'.repeat(64) }))
    expect(w.get('[role=alert]').text()).toContain(cs.nonprofitTaxJ6.errors.nonprofit_tax_preview_changed)
    expect(w.find('[data-test=confirm]').exists()).toBe(false)
    api.preview.mockResolvedValueOnce({ summary: { assessed_result_cents: 7000 }, preview_token: 'a'.repeat(64), preview_hash: 'c'.repeat(64), expires_in: 900 })
    await w.get('[data-test=preview-again]').trigger('click')
    await flushPromises()
    expect(w.get('[data-test=confirm]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test=confirm-retry]').exists()).toBe(false)
    await w.get('[data-test=confirm-ack]').setValue(true)
    await w.get('[data-test=confirm]').trigger('click')
    await flushPromises()
    expect(api.confirm).toHaveBeenLastCalledWith(1, 7, 11, expect.objectContaining({ expected_preview_hash: 'c'.repeat(64) }))
    w.unmount()
  })

  it('saved funding the draft does not use has to be accepted for the listed state before confirming', async () => {
    const unused = (hash: string) => ({ count: 1, hash, next: null, head: 9, entries: [], rows: [{ record_kind: 'link', record_key: 'line:1|line:2', reason: 'missing', reasons: [], reason_count: 0,
      saved: { id: 5, record_kind: 'link', record_key: 'line:1|line:2', version_no: 1, state: 'active', payload: { amount_cents: 6000000, evidence: 'Synthetic' }, row: { pools: [], deductible_cents: null, released_cents: 0 }, note: null, author: 'A', created_at: '2026-12-24 10:00:00', posture_key: 'rules:non_vpp' } }] })
    const receipt = (hash: string) => ({ summary: { assessed_result_cents: 0 }, preview_token: hash.repeat(64), preview_hash: 'b'.repeat(64), expires_in: 900, missing_funding: unused(hash) })
    api.preview.mockResolvedValueOnce(receipt('d'))
    const w = await render()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.findAll('[data-test=period-funding-item]')).toHaveLength(1)
    await w.get('[data-test=confirm-reason]').setValue('Synthetic review')
    await w.get('[data-test=confirm-ack]').setValue(true)
    expect(w.get('[data-test=confirm]').attributes('disabled')).toBeDefined()
    await w.get('[data-test=confirm-unused]').setValue(true)
    api.confirm.mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_period_funding_unused', message: 'x' } } } })
    await w.get('[data-test=confirm]').trigger('click')
    await flushPromises()
    expect(api.confirm).toHaveBeenLastCalledWith(1, 7, 11, expect.objectContaining({ missing_funding_hash: 'd' }))
    // Jiný seznam: souhlas se dává znovu nad novým náhledem.
    expect(w.find('[data-test=confirm]').exists()).toBe(false)
    api.preview.mockResolvedValueOnce(receipt('e'))
    await w.get('[data-test=preview-again]').trigger('click')
    await flushPromises()
    expect((w.get('[data-test=confirm-unused]').element as HTMLInputElement).checked).toBe(false)
    // Uložený záznam zrušil někdo v panelu období: odsouhlasit starý seznam už nejde.
    w.getComponent({ name: 'J6PeriodRecordsPanel' }).vm.$emit('cancelled')
    await flushPromises()
    expect(w.find('[data-test=confirm]').exists()).toBe(false)
    expect(w.find('[data-test=preview-again]').exists()).toBe(true)
    w.unmount()
  })

  it('announces a running confirmation until the server answers, also when it refuses', async () => {
    const w = await render()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    await w.get('[data-test=confirm-reason]').setValue('Synthetic review')
    await w.get('[data-test=confirm-ack]').setValue(true)
    let refuse!: (value: unknown) => void
    api.confirm.mockImplementationOnce(() => new Promise((_, reject) => { refuse = reject }))
    expect(w.find('[data-test=confirm-running]').exists()).toBe(false)
    await w.get('[data-test=confirm]').trigger('click')
    const running = w.get('[data-test=confirm-running]')
    expect(running.attributes('role')).toBe('status')
    expect(running.text()).toBe('Potvrzuje se posouzení, může to trvat desítky sekund.')
    refuse({ response: { status: 422, data: { error: { code: 'nonprofit_tax_review_required' } } } })
    await flushPromises()
    expect(w.find('[data-test=confirm-running]').exists()).toBe(false)
    w.unmount()
  })

  it('leads from a refused preview to documenting the activity type', async () => {
    api.draftSource.mockImplementation((_s, _p, _d, after, _l, filter) => Promise.resolve(!filter?.source_id || !after
      ? { draft: draft(), rows: [], findings: [], after: filter?.source_id ? 'part-1' : null }
      : { draft: draft(), rows: [{ id: 'line:1', activity_kind_id: 77 }], findings: [], after: null }))
    api.preview.mockRejectedValue({ response: { status: 422, data: { error: { code: 'nonprofit_tax_facts_incomplete', field: 'activity_kind_id', source_id: 'line:1',
      message: 'Druh činnosti řádku nemá v konceptu doložení.' } } } })
    const w = await render()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.get('[role=alert]').text()).not.toContain('activity_kind_id')
    await w.get('[data-test=error-declare-activity]').trigger('click')
    expect(w.get('[data-test=tab-activities]').attributes('aria-selected')).toBe('true')
    // Záložky jsou pod hlavičkou: stránka na ně doputuje i s fokusem.
    await flushPromises()
    expect(document.activeElement).toBe(w.get('[data-test=tab-activities]').element)
    w.unmount()
  })

  it('does not send a row without any activity type to the activities', async () => {
    api.draftSource.mockResolvedValue({ draft: draft(), rows: [{ id: 'line:1', activity_kind_id: null }], findings: [], after: null })
    api.preview.mockRejectedValue({ response: { status: 422, data: { error: { code: 'nonprofit_tax_facts_incomplete', field: 'activity_kind_id', source_id: 'line:1',
      message: 'Dar přijatý na fond musí mít na řádku fondu druh činnosti.' } } } })
    const w = await render()
    await w.get('[data-test=tab-activities]').trigger('click')
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(api.draftSource).toHaveBeenLastCalledWith(1, 7, 11, null, 100, { source_id: 'line:1' })
    expect(w.find('[role=alert]').exists()).toBe(true)
    expect(w.find('[data-test=error-declare-activity]').exists()).toBe(false)
    w.unmount()
  })
})
