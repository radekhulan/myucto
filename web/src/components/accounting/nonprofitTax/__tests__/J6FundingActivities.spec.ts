import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { J6Draft, J6SourceRow } from '@/api/nonprofitTaxJ6Types'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import J6ActivitiesPanel from '../J6ActivitiesPanel.vue'
import J6FundingPanel from '../J6FundingPanel.vue'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'

const api = vi.hoisted(() => ({
  draftSource: vi.fn(), assessmentSource: vi.fn(), history: vi.fn(), fundingPools: vi.fn(), fundingLinks: vi.fn(), fundingMembers: vi.fn(), activities: vi.fn(),
  patchFundingPools: vi.fn(), patchFundingLinks: vi.fn(), patchFundingMembers: vi.fn(), patchActivities: vi.fn(),
}))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: api }))
const takeover = vi.hoisted(() => ({ overview: vi.fn(), plan: vi.fn(), write: vi.fn() }))
vi.mock('@/api/nonprofitFundingWork', () => ({ fundingWorkApi: takeover }))
vi.mock('@/api/nonprofitTaxFundingTakeover', () => ({ nonprofitTaxFundingTakeoverApi: takeover }))
vi.mock('@/api/nonprofitTaxPeriodFunding', () => ({ nonprofitTaxPeriodFundingApi: { missing: () => Promise.resolve({ count: 0, hash: null, rows: [], entries: [], next: null, head: 0 }) } }))
const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn(), info: vi.fn() }))
vi.mock('@/composables/useToast', () => ({ useToast: () => toast }))
const PERIODS = [
  { id: 7, fiscal_year: 2026, starts_on: '2026-01-01', ends_on: '2026-12-31' },
  { id: 6, fiscal_year: 2025, starts_on: '2025-01-01', ends_on: '2025-12-31' },
  { id: 5, fiscal_year: 2024, starts_on: '2024-01-01', ends_on: '2024-12-31' },
  { id: 8, fiscal_year: 2027, starts_on: '2027-01-01', ends_on: '2027-12-31' },
]
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: () => Promise.resolve([]), listPeriods: () => Promise.resolve(PERIODS) } }))
vi.mock('@/api/dimensions', () => ({ dimensionsApi: { overview: () => Promise.resolve({ enabled: true, group: null,
  types: [{ id: 5, system_key: 'activity_kind' }, { id: 6, system_key: 'activity' }],
  values: [{ id: 77, type_id: 5, code: 'TAB', name: 'Tábor', is_active: true }, { id: 78, type_id: 5, code: 'OLD', name: 'Zrušený', is_active: false },
    { id: 79, type_id: 5, code: 'KLB', name: 'Klub', is_active: true },
    { id: 90, type_id: 6, code: 'HL', name: 'Hlavní', is_active: true }] }) } }))
vi.mock('vue-router', () => ({ useRoute: () => ({ query: {} }), useRouter: () => ({ replace: vi.fn() }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({
  t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key, te: () => false, locale: { value: 'cs' },
}) }))

const RouterLink = { props: ['to'], template: '<a><slot /></a>' }
const draft: J6Draft = { id: 11, supplier_id: 1, period_id: 7, revision_no: 3, source_manifest_id: 5, source_input_hash: 'a'.repeat(64),
  header: { profile: { kind: 'narrow_vpp', evidence: 'Synthetic statutes' } }, created_by: 1, created_at: '2026-12-01', updated_at: '2026-12-01' }
const envelope = { draft: { ...draft, revision_no: 4 }, capabilities: { can_edit: true, can_preview: true, can_confirm: true, source_complete: true, reason_code: null },
  legal_profile: { state: null, current: null, pinned: null, pinnable: false } }
function row(id: number, kind: J6SourceRow['kind']): J6SourceRow {
  return { id: 'line:' + id, line_id: id, entry_id: 100 + id, line_no: 1, account_id: 1, account_code: kind === 'revenue' ? '691' : '518', date: '2026-05-01',
    kind, amount_cents: 50000, activity: 'main', activity_kind_id: 77, tax_regime: 'subject', mandatory_non_deductible: false, neutral: false,
    axes: [], provenance: {}, origin: { line_id: id, type: 'journal', id: 100 + id }, source_type: 'journal', source_id: null, allocation: null, module_facts: [] }
}
const sourcePage = { draft, rows: [row(1, 'revenue'), row(2, 'expense')], findings: [], after: null, decisions: [], activity_kinds: [],
  entries: { 101: { document_no: 'DOT-2026-1', description: 'Synthetic grant', partner: null }, 102: { document_no: 'PF-2026-7', description: 'Synthetic tents', partner: null } } }

function funding(section: 'pools' | 'links') {
  return mount(J6FundingPanel, { props: { supplierId: 1, periodId: 7, draft, editable: true, busy: false, section }, global: { stubs: { RouterLink } } })
}
/** SearchableSelect je generická komponenta: props('x') má v testu typ never, čte se proto přes objekt props(). */
function selectProps(component: { props: () => unknown }): Record<string, unknown> {
  return component.props() as Record<string, unknown>
}
/** Druh činnosti se vybírá ve sdíleném SearchableSelect: otevřít nabídku a kliknout na položku. */
async function chooseKind(w: ReturnType<typeof mount>, label: string) {
  await w.get('[data-test=activity-kind] input').trigger('focus')
  const option = w.findAll('[data-test=activity-kind] [role=option]').find(item => item.text() === label)
  expect(option, label).toBeDefined()
  await option!.trigger('click')
}
async function pick(w: ReturnType<typeof funding>, button: string, index: number) {
  await w.get(`[data-test=${button}]`).trigger('click')
  await flushPromises()
  await w.findAll('tr [data-test=source-pick-row]')[index]!.trigger('click')
  await flushPromises()
}

beforeEach(() => {
  vi.resetAllMocks()
  takeover.overview.mockResolvedValue({ sources: [] })
  api.draftSource.mockResolvedValue(sourcePage)
  api.fundingPools.mockResolvedValue({ draft, rows: [], after: null })
  api.fundingLinks.mockResolvedValue({ draft, rows: [], after: null })
  api.fundingMembers.mockResolvedValue({ draft, rows: [], after: null })
  api.activities.mockResolvedValue({ draft, rows: [], after: null })
  for (const patch of [api.patchFundingPools, api.patchFundingLinks, api.patchFundingMembers, api.patchActivities]) patch.mockResolvedValue(envelope)
})

describe('J6 funding and activities without typed identifiers', () => {
  it.each([['draft', { draft: { ...draft, id: 12, revision_no: 1 } }, [1, 7, 12, 1]], ['period', { periodId: 6, draft: { ...draft, revision_no: 1 } }, [1, 6, 11, 1]]] as const)('starts the takeover anew for another %s', async (_, props, expected) => {
    takeover.overview.mockResolvedValue({ sources: [{ id: 5, title: 'Synthetic grant', contract_ref: null, provider_label: 'Synthetic city', status: 'active' }] })
    const link = { key: 'line:1|line:2', state: 'new', choice: null, claimed_cents: 100, cents: 100, draft_cents: null, final_cents: 100, deductible: null }
    takeover.plan.mockResolvedValue({ sources: [{ id: 5, title: 'Synthetic grant', contract_ref: null, state: 'ready', received_cents: 100, eligible_cents: 100, cents: 100, final_cents: 100, unused_cents: 0, blocks: [], notices: [], skipped: [], affects_base: false, unlinked: [], joined: false, unpooled: false, outside: [], links: [link] }], pools: [], corrections: { count: 0, rows: [] }, entries: {}, hash: 'h', revision: 3 })
    takeover.write.mockResolvedValue({ revision: 9, written: 1, removed: 0, pools: 0 })
    const w = funding('links'); await flushPromises()
    await w.get('[data-test=takeover-open-card]').trigger('click'); await flushPromises()
    await w.get('[data-test=takeover-plan]').trigger('click'); await flushPromises()
    // Zápis projde, načtení konceptu ne: karta zůstane otevřená a pamatuje si zapsanou revizi.
    await w.get('[data-test=takeover-run]').trigger('click'); await flushPromises()
    expect(takeover.write).toHaveBeenCalledTimes(1)
    await w.setProps(props as never); await flushPromises()
    await w.get('[data-test=takeover-plan]').trigger('click'); await flushPromises()
    const [supplier, period, id, body] = takeover.plan.mock.lastCall!
    expect([supplier, period, id, body.revision]).toEqual(expected)
    expect(takeover.overview).toHaveBeenLastCalledWith(1, expected[1])
  })

  it('offers the takeover from the drawdown on both tabs and only in an editable draft', async () => {
    for (const section of ['pools', 'links'] as const) {
      const w = funding(section)
      await flushPromises()
      expect(w.find('[data-test=funding-takeover]').exists()).toBe(false)
      await w.get('[data-test=takeover-open-card]').trigger('click')
      expect(w.find('[data-test=funding-takeover]').exists()).toBe(true)
      await w.get('[data-test=takeover-close]').trigger('click')
      expect(w.find('[data-test=funding-takeover]').exists()).toBe(false)
      await w.setProps({ editable: false })
      expect(w.find('[data-test=takeover-open-card]').exists()).toBe(false)
    }
  })

  it('chooses the fund anchor from the source table and sends the prior period adjustment in cents', async () => {
    const w = funding('pools')
    await flushPromises()
    expect(w.findAll('input:not([type=checkbox])').length).toBe(0)
    await pick(w, 'pick-anchor', 0)
    expect(w.get('[data-test=pool-anchor]').text()).toContain('DOT-2026-1')
    expect(w.get('[data-test=pool-anchor]').text()).not.toContain('line:1')
    await w.get('[data-test=pool-evidence]').setValue('Synthetic grant contract')
    await w.get('[data-test=pool-review]').setValue(true)
    await w.get('[data-test=pool-adjustment]').setValue('-1250,50')
    await w.get('[data-test=pool-save]').trigger('click')
    await flushPromises()
    expect(api.patchFundingPools).toHaveBeenCalledWith(1, 7, 11, { expected_revision: 3, deletes: [], upserts: [{ pool_kind: 'revenue', anchor: 'line:1',
      payload: { evidence: 'Synthetic grant contract', prior_period_review: { evidence: '', legal_basis: '', adjustment_cents: -125050 } } }] })
    expect(w.emitted('changed')![0]![0]).toEqual(envelope)
    expect(toast.success).toHaveBeenCalledWith('nonprofitTaxJ6.funding.poolSaved')
  })

  it('offers only cost lines for the expense fund anchor', async () => {
    const w = funding('pools')
    await flushPromises()
    await w.get('[data-test=pool-kind]').setValue('expense')
    await w.get('[data-test=pick-anchor]').trigger('click')
    await flushPromises()
    expect(w.findAll('tr [data-test=source-pick-row]').map(button => button.attributes('disabled') !== undefined)).toEqual([true, false])
  })

  it('warns that a corrections-only fund is not verified once a negative cost line is the anchor', async () => {
    const correction = { ...row(3, 'expense'), amount_cents: -30000 }
    api.draftSource.mockResolvedValue({ ...sourcePage, rows: [...sourcePage.rows, correction] })
    const w = funding('pools')
    await flushPromises()
    expect(w.find('[data-test=expense-pool-notes]').exists()).toBe(false)
    await w.get('[data-test=pool-kind]').setValue('expense')
    expect(w.get('[data-test=expense-pool-notes]').text()).toContain('nonprofitTaxJ6.funding.expensePoolHint')
    expect(w.find('[data-test=corrections-pool-warning]').exists()).toBe(false)
    await pick(w, 'pick-anchor', 1)
    expect(w.find('[data-test=corrections-pool-warning]').exists()).toBe(false)
    await pick(w, 'pick-anchor', 2)
    expect(w.get('[data-test=corrections-pool-warning]').text()).toBe('nonprofitTaxJ6.funding.correctionsPoolWarning')
  })

  it('adds a fund member chosen from the sources', async () => {
    api.fundingPools.mockResolvedValue({ draft, rows: [{ pool_kind: 'revenue', anchor: 'line:1', payload: { evidence: 'x' }, record_hash: 'h' }], after: null })
    const w = funding('pools')
    await flushPromises()
    await w.get('[data-test=pool-members]').trigger('click')
    await flushPromises()
    await pick(w, 'pick-member', 0)
    expect(api.patchFundingMembers).toHaveBeenCalledWith(1, 7, 11, 'revenue', 'line:1', { expected_revision: 3, upserts: ['line:1'], deletes: [] })
    expect(toast.success).toHaveBeenCalledWith('nonprofitTaxJ6.funding.memberAdded')
  })

  it('keeps the preview when reselecting a member leaves the revision unchanged', async () => {
    api.fundingPools.mockResolvedValue({ draft, rows: [{ pool_kind: 'revenue', anchor: 'line:1', payload: { evidence: 'x' }, record_hash: 'h' }], after: null })
    api.patchFundingMembers.mockResolvedValueOnce({ ...envelope, draft })
    const w = funding('pools')
    await flushPromises()
    await w.get('[data-test=pool-members]').trigger('click')
    await flushPromises()
    await pick(w, 'pick-member', 0)
    expect(w.emitted('changed')).toBeUndefined()
    expect(toast.info).toHaveBeenCalledWith('nonprofitTaxJ6.funding.membersUnchanged')
  })

  it('marks the anchor among the members and leaves it without a remove button', async () => {
    const pool = { pool_kind: 'revenue' as const, anchor: 'line:1', payload: { evidence: 'Synthetic grant' }, record_hash: 'h' }
    api.fundingPools.mockResolvedValue({ draft, rows: [pool], after: null })
    api.fundingMembers.mockResolvedValue({ draft, rows: [{ member_id: 'line:1' }], after: null })
    const w = funding('pools')
    await flushPromises()
    await w.get('[data-test=pool-members]').trigger('click')
    await flushPromises()
    expect(w.get('[data-test=member-anchor]').text()).toBe('nonprofitTaxJ6.anchor')
    expect(w.find('[data-test=member-remove]').exists()).toBe(false)
    expect(w.find('[data-test=members-empty]').exists()).toBe(true)
    api.fundingMembers.mockResolvedValue({ draft, rows: [{ member_id: 'line:1' }, { member_id: 'line:2' }], after: null })
    await w.setProps({ draft: { ...draft, revision_no: 4 } })
    await flushPromises()
    expect(w.findAll('[data-test=member-remove]')).toHaveLength(1)
    expect(w.find('[data-test=members-empty]').exists()).toBe(false)
  })

  it('links a revenue to a cost chosen from the sources with amounts in CZK', async () => {
    const w = funding('links')
    await flushPromises()
    expect(w.findAll('[data-test=link-amount], [data-test=link-deductible]').length).toBe(2)
    await pick(w, 'pick-source', 0)
    await pick(w, 'pick-cost', 1)
    expect(w.get('[data-test=link-source]').text()).toContain('DOT-2026-1')
    expect(w.get('[data-test=link-cost]').text()).toContain('PF-2026-7')
    await w.get('[data-test=link-amount]').setValue('300,25')
    await w.get('[data-test=link-evidence]').setValue('Synthetic grant settlement')
    await w.get('[data-test=link-save]').trigger('click')
    await flushPromises()
    expect(api.patchFundingLinks).toHaveBeenCalledWith(1, 7, 11, { expected_revision: 3, deletes: [], upserts: [{ source_id: 'line:1', cost_id: 'line:2',
      payload: { amount_cents: 30025, evidence: 'Synthetic grant settlement' } }] })
    expect(toast.success).toHaveBeenCalledWith('nonprofitTaxJ6.funding.linkSaved')
  })

  /** Vazba uložená v konceptu; undefined = uznatelná část čerpání není zadaná. */
  const link = (deductible?: number) => ({ source_id: 'line:1', cost_id: 'line:2', record_hash: 'h',
    payload: { amount_cents: 300000, evidence: 'Synthetic grant settlement', ...(deductible === undefined ? {} : { deductible_funded_cents: deductible }) } })
  const sent = () => api.patchFundingLinks.mock.calls.at(-1)![3].upserts[0]

  it.each([['0', 0], ['3000', 300000]])('sends the entered deductible part %s of the drawdown', async (text, cents) => {
    const w = funding('links')
    await flushPromises()
    await pick(w, 'pick-source', 0)
    await pick(w, 'pick-cost', 1)
    await w.get('[data-test=link-amount]').setValue('3000')
    await w.get('[data-test=link-deductible]').setValue(text)
    await w.get('[data-test=link-evidence]').setValue('Synthetic grant settlement')
    await w.get('[data-test=link-save]').trigger('click')
    await flushPromises()
    expect(sent()).toEqual({ source_id: 'line:1', cost_id: 'line:2', payload: link(cents).payload })
  })

  it('refuses an invalid deductible part instead of leaving it out', async () => {
    const w = funding('links')
    await flushPromises()
    await pick(w, 'pick-source', 0)
    await pick(w, 'pick-cost', 1)
    await w.get('[data-test=link-amount]').setValue('3000')
    await w.get('[data-test=link-deductible]').setValue('abc')
    await w.get('[data-test=link-evidence]').setValue('Synthetic grant settlement')
    await w.get('[data-test=link-save]').trigger('click')
    expect(w.get('[role=alert]').text()).toBe('nonprofitTaxJ6.funding.amountInvalid')
    expect(w.get('[data-test=link-deductible]').attributes('aria-invalid')).toBe('true')
    expect(w.get('[data-test=link-deductible]').attributes('aria-describedby')!.split(' ')).toHaveLength(2)
    expect(w.get('[data-test=link-amount]').attributes('aria-invalid')).toBeUndefined()
    expect(api.patchFundingLinks).not.toHaveBeenCalled()
  })

  it('keeps the identity of the edited link until the edit is cancelled', async () => {
    api.fundingLinks.mockResolvedValue({ draft, rows: [link(0)], after: null })
    const w = funding('links')
    await flushPromises()
    await w.get('[data-test=link-edit]').trigger('click')
    expect(w.get('[data-test=pick-source]').attributes('disabled')).toBeDefined()
    expect(w.get('[data-test=pick-cost]').attributes('disabled')).toBeDefined()
    await w.get('[data-test=link-cancel]').trigger('click')
    expect(w.get('[data-test=pick-source]').attributes('disabled')).toBeUndefined()
    expect(w.get('[data-test=link-save]').attributes('disabled')).toBeDefined()
    expect(api.patchFundingLinks).not.toHaveBeenCalled()
  })

  it('does not accidentally restore a removed link when reloading fails', async () => {
    api.fundingLinks.mockResolvedValueOnce({ draft, rows: [link(0)], after: null }).mockRejectedValue(new Error('synthetic'))
    const w = funding('links')
    await flushPromises()
    await w.get('[data-test=link-edit]').trigger('click')
    await w.findAll('[data-test=link-row] button').at(-1)!.trigger('click')
    await flushPromises()
    expect(api.patchFundingLinks.mock.calls.at(-1)![3].deletes).toEqual([{ source_id: 'line:1', cost_id: 'line:2' }])
    await w.setProps({ draft: { ...draft, revision_no: draft.revision_no + 1 } })
    await flushPromises()
    expect(w.get('[data-test=link-save]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test=link-edit]').exists()).toBe(false)
    expect(api.patchFundingLinks).toHaveBeenCalledTimes(1)
  })

  it('explains the deductible part and tells a missing one from zero in the list', async () => {
    api.fundingLinks.mockResolvedValue({ draft, rows: [link(), { ...link(0), cost_id: 'line:3' }], after: null })
    const w = funding('links')
    await flushPromises()
    const hint = w.get('[data-test=link-deductible-hint]')
    expect(hint.text()).toBe('nonprofitTaxJ6.funding.deductibleHint')
    expect(w.get('[data-test=link-deductible]').attributes('aria-describedby')).toBe(hint.attributes('id'))
    expect(hint.element.closest('label')).toBeNull()
    const rows = w.findAll('[data-test=link-row-deductible]').map(row => row.text())
    expect(rows[0]).toBe('nonprofitTaxJ6.funding.deductibleMissing')
    expect(rows[1]).toMatch(/^nonprofitTaxJ6\.funding\.deductibleStated .*0,00\sKč/)
    for (const messages of [cs, en]) {
      expect(messages.nonprofitTaxJ6.funding.deductibleStated).toContain('{amount}')
      expect(messages.nonprofitTaxJ6.funding.deductibleMissing).not.toContain('0')
    }
  })

  it.each([
    ['a value cleared', 300000, '3000.00', '', undefined],
    ['zero changed to a value', 0, '0.00', '1000', 100000],
    ['a missing value entered as zero', undefined, '', '0', 0],
  ])('edits a saved link: %s', async (_, saved, shown, typed, expected) => {
    api.fundingLinks.mockResolvedValue({ draft, rows: [link(saved)], after: null })
    const w = funding('links')
    await flushPromises()
    await w.get('[data-test=link-edit]').trigger('click')
    const field = w.get<HTMLInputElement>('[data-test=link-deductible]')
    expect(field.element.value).toBe(shown)
    expect(w.get<HTMLTextAreaElement>('[data-test=link-evidence]').element.value).toBe('Synthetic grant settlement')
    await field.setValue(typed)
    await w.get('[data-test=link-save]').trigger('click')
    await flushPromises()
    expect(sent()).toEqual({ source_id: 'line:1', cost_id: 'line:2', payload: link(expected).payload })
    expect('deductible_funded_cents' in sent().payload).toBe(expected !== undefined)
  })

  it('shows and edits a null deductible part as a missing one', async () => {
    api.fundingLinks.mockResolvedValue({ draft, rows: [{ ...link(), payload: { ...link().payload, deductible_funded_cents: null } }], after: null })
    const w = funding('links')
    await flushPromises()
    expect(w.get('[data-test=link-row-deductible]').text()).toBe('nonprofitTaxJ6.funding.deductibleMissing')
    await w.get('[data-test=link-edit]').trigger('click')
    await w.get('[data-test=link-save]').trigger('click')
    await flushPromises()
    expect(sent().payload).toEqual(link().payload)
  })

  it('locks the edit of a link like its saving', async () => {
    api.fundingLinks.mockResolvedValue({ draft, rows: [link(0)], after: null })
    const w = funding('links')
    await flushPromises()
    const disabled = () => w.get('[data-test=link-edit]').attributes('disabled') !== undefined
    expect(disabled()).toBe(false)
    await w.setProps({ busy: true })
    expect(disabled()).toBe(true)
    await w.setProps({ busy: false, editable: false })
    expect(disabled()).toBe(true)
  })

  it('refuses an amount that is not CZK with at most two decimals', async () => {
    const w = funding('links')
    await flushPromises()
    await pick(w, 'pick-source', 0)
    await pick(w, 'pick-cost', 1)
    await w.get('[data-test=link-amount]').setValue('300,255')
    await w.get('[data-test=link-evidence]').setValue('Synthetic')
    await w.get('[data-test=link-save]').trigger('click')
    const note = w.get('[role=alert]')
    expect(note.text()).toBe('nonprofitTaxJ6.funding.amountInvalid')
    // Chyba je sdílená poznámka pod polem (FieldNote) a pole na ni odkazuje.
    expect(note.attributes('data-test')).toBe('amount-error')
    expect(note.classes()).toContain('text-danger-600')
    expect(w.get('[data-test=link-amount]').attributes('aria-describedby')).toBe(note.attributes('id'))
    expect(w.get('[data-test=link-amount]').attributes('aria-invalid')).toBe('true')
    expect(api.patchFundingLinks).not.toHaveBeenCalled()
    expect(toast.success).not.toHaveBeenCalled()
  })

  it('keeps the amount error of a link out of the fund form and gives each form its own error id', async () => {
    const w = funding('links')
    await flushPromises()
    await pick(w, 'pick-source', 0)
    await pick(w, 'pick-cost', 1)
    await w.get('[data-test=link-amount]').setValue('300,255')
    await w.get('[data-test=link-evidence]').setValue('Synthetic')
    await w.get('[data-test=link-save]').trigger('click')
    const linkId = w.get('[data-test=amount-error]').attributes('id')
    expect(linkId).toBeTruthy()
    await w.setProps({ section: 'pools' })
    await flushPromises()
    await pick(w, 'pick-anchor', 0)
    await w.get('[data-test=pool-evidence]').setValue('Synthetic grant contract')
    await w.get('[data-test=pool-review]').setValue(true)
    // Chyba vazby se u fondu neukáže ani na ni pole fondu neodkazuje.
    expect(w.find('[data-test=amount-error]').exists()).toBe(false)
    expect(w.get('[data-test=pool-adjustment]').attributes('aria-invalid')).toBeUndefined()
    await w.get('[data-test=pool-adjustment]').setValue('1,234')
    await w.get('[data-test=pool-save]').trigger('click')
    const poolId = w.get('[data-test=amount-error]').attributes('id')
    expect(poolId).toBeTruthy()
    expect(poolId).not.toBe(linkId)
    expect(w.get('[data-test=pool-adjustment]').attributes('aria-describedby')).toBe(poolId)
    // Zpět u vazby: její vlastní chyba zůstala u ní.
    await w.setProps({ section: 'links' })
    await flushPromises()
    expect(w.get('[data-test=amount-error]').attributes('id')).toBe(linkId)
    expect(api.patchFundingLinks).not.toHaveBeenCalled()
    expect(api.patchFundingPools).not.toHaveBeenCalled()
  })

  it('documents an activity type chosen from the active dimension values and names a retired one', async () => {
    api.activities.mockResolvedValue({ draft, rows: [{ activity_kind_id: '78', payload: { evidence: 'old', cohorts: { members: 'list' } }, record_hash: 'h' }], after: null })
    const w = mount(J6ActivitiesPanel, { props: { supplierId: 1, periodId: 7, draft, editable: true, busy: false } })
    await flushPromises()
    const options = (selectProps(w.getComponent(SearchableSelect))['options'] as { label: string }[]).map(option => option.label)
    expect(options).toEqual(['TAB – Tábor', 'KLB – Klub'])
    expect(w.get('[data-test=activity-kind-hint]').text()).toBe('nonprofitTaxJ6.activities.kindHint nonprofitTaxJ6.activities.kindHintTest')
    // Bez ročního testu (jiné postavení, ruční metoda) nápověda o testu nemluví.
    for (const header of [{ profile: { kind: 'broad_vpp', evidence: 'x' } }, { profile: { kind: 'documented', evidence: 'x' }, method: { kind: 'manual' } }]) {
      await w.setProps({ draft: { ...draft, header } as never })
      expect(w.get('[data-test=activity-kind-hint]').text()).toBe('nonprofitTaxJ6.activities.kindHint')
    }
    expect(w.get('[data-test=activity-row]').text()).toContain('OLD – Zrušený')
    await chooseKind(w, 'TAB – Tábor')
    await w.get('[data-test=activity-evidence]').setValue('Synthetic camp programme')
    await w.get('[data-test=activity-cohort-add]').trigger('click')
    await w.get('[data-test=activity-cohort]').setValue('members')
    expect(w.get('[data-test=activity-cohort-problem]').text()).toBe('nonprofitTaxJ6.activities.cohortEvidenceMissing')
    await w.get('[data-test=activity-cohort-evidence]').setValue('Synthetic member prices')
    await w.get('[data-test=activity-save]').trigger('click')
    await flushPromises()
    expect(api.patchActivities).toHaveBeenCalledWith(1, 7, 11, { expected_revision: 3, deletes: [],
      upserts: [{ activity_kind_id: '77', payload: { evidence: 'Synthetic camp programme', cohorts: { members: 'Synthetic member prices' } } }] })
    expect(toast.success).toHaveBeenCalledWith('nonprofitTaxJ6.activities.saved')
  })
  it('describes a saved fund by the journal context the server sends, without picking it again', async () => {
    api.fundingPools.mockResolvedValue({ draft, after: null, rows: [{ pool_kind: 'revenue', anchor: 'line:1', payload: { evidence: 'x' }, record_hash: 'h' }],
      lines: { 'line:1': { entry_id: 101, date: '2026-05-01', document_no: 'DOT-2026-1', description: 'Synthetic grant', partner: null } } })
    const w = funding('pools')
    await flushPromises()
    const text = w.get('[data-test=pool-row]').text()
    expect(text).toContain('DOT-2026-1 · Synthetic grant')
    expect(text).not.toContain('nonprofitTaxJ6.source.lineLabel')
  })

  it('picks a revenue line of an earlier period from its confirmed assessment, never the cost of a link', async () => {
    api.history.mockImplementation((_s: number, period: number) => Promise.resolve(period === 6
      ? { head: { assessment_id: 41, revision_no: 1, status: 'confirmed', legal_status: { kind: null, unprovable: false, conflict: false, manual: false } }, rows: [], after: null }
      : { head: { assessment_id: null, revision_no: 0, status: null, legal_status: { kind: null, unprovable: false, conflict: null, manual: false } }, rows: [], after: null }))
    api.assessmentSource.mockResolvedValue({ ...sourcePage, rows: [{ ...sourcePage.rows[0], id: 'line:4711' }] })
    const w = funding('links')
    await flushPromises()
    await w.get('[data-test=pick-source]').trigger('click')
    await flushPromises()
    expect(w.findAll('[data-test=pick-period] option').map(o => o.text())).toEqual(['nonprofitTaxJ6.funding.thisPeriod', '2025', '2024'])
    await w.get('[data-test=pick-period]').setValue('5')
    await flushPromises()
    expect(w.find('[data-test=pick-prior-missing]').exists()).toBe(true)
    expect(api.assessmentSource).not.toHaveBeenCalled()
    await w.get('[data-test=pick-period]').setValue('6')
    await flushPromises()
    expect(api.history.mock.calls.at(-1)!.slice(0, 2)).toEqual([1, 6])
    expect(api.assessmentSource.mock.calls[0]!.slice(0, 3)).toEqual([1, 6, 41])
    // Loňský příjem mohl jít přes fond (druh přijetí): výběr z dřívějšího období druh nepředvyplní.
    expect(api.assessmentSource.mock.calls[0]![5]).toEqual({})
    await w.findAll('tr [data-test=source-pick-row]')[0]!.trigger('click')
    await flushPromises()
    expect(w.get('[data-test=link-source]').text()).not.toContain('lineLabel')
    await w.get('[data-test=pick-cost]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test=pick-period]').exists()).toBe(false)
    await w.findAll('tr [data-test=source-pick-row]')[1]!.trigger('click')
    await flushPromises()
    await w.get('[data-test=link-amount]').setValue('10')
    await w.get('[data-test=link-evidence]').setValue('Synthetic multi-year grant')
    await w.get('[data-test=link-save]').trigger('click')
    await flushPromises()
    expect(api.patchFundingLinks.mock.calls[0]![3].upserts[0]).toMatchObject({ source_id: 'line:4711', cost_id: 'line:2' })
  })

  it('offers an earlier period for a revenue fund anchor but not for an expense fund anchor', async () => {
    const revenue = funding('pools')
    await flushPromises()
    await revenue.get('[data-test=pick-anchor]').trigger('click')
    await flushPromises()
    expect(revenue.find('[data-test=pick-period]').exists()).toBe(true)
    const w = funding('pools')
    await flushPromises()
    await w.get('[data-test=pool-kind]').setValue('expense')
    await w.get('[data-test=pick-anchor]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test=pick-period]').exists()).toBe(false)
  })

  it('closes the member list of a deleted fund instead of reloading a fund that no longer exists', async () => {
    api.fundingPools.mockResolvedValue({ draft, rows: [{ pool_kind: 'revenue', anchor: 'line:1', payload: { evidence: 'x' }, record_hash: 'h' }], after: null })
    const w = funding('pools')
    await flushPromises()
    await w.get('[data-test=pool-members]').trigger('click')
    await flushPromises()
    await w.get('[data-test=pool-delete]').trigger('click')
    await flushPromises()
    api.fundingMembers.mockClear()
    await w.setProps({ draft: { ...draft, revision_no: 4 } })
    await flushPromises()
    expect(api.fundingMembers).not.toHaveBeenCalled()
    expect(w.find('[data-test=pool-member-list]').exists()).toBe(false)
    expect(w.emitted('failed')).toBeUndefined()
  })

  it('keeps every price group of an activity when only its evidence is edited', async () => {
    api.activities.mockResolvedValue({ draft, after: null,
      rows: [{ activity_kind_id: '77', payload: { evidence: 'old', cohorts: { members: 'Member prices', public: 'Public prices' } }, record_hash: 'h' }] })
    const w = mount(J6ActivitiesPanel, { props: { supplierId: 1, periodId: 7, draft, editable: true, busy: false } })
    await flushPromises()
    await w.get('[data-test=activity-row]').findAll('button')[0]!.trigger('click')
    await w.get('[data-test=activity-evidence]').setValue('Synthetic camp programme 2026')
    await w.get('[data-test=activity-save]').trigger('click')
    await flushPromises()
    expect(api.patchActivities.mock.calls[0]![3].upserts[0].payload).toEqual({ evidence: 'Synthetic camp programme 2026',
      cohorts: { members: 'Member prices', public: 'Public prices' } })
  })

  it('loads the stored price groups when an already documented activity is chosen in the select', async () => {
    api.activities.mockResolvedValue({ draft, after: null,
      rows: [{ activity_kind_id: '77', payload: { evidence: 'old', cohorts: { members: 'Member prices' } }, record_hash: 'h' }] })
    const w = mount(J6ActivitiesPanel, { props: { supplierId: 1, periodId: 7, draft, editable: true, busy: false } })
    await flushPromises()
    await chooseKind(w, 'TAB – Tábor')
    expect(w.findAll('[data-test=activity-cohort]').map(input => (input.element as HTMLInputElement).value)).toEqual(['members'])
    await w.get('[data-test=activity-cohort-add]').trigger('click')
    await w.findAll('[data-test=activity-cohort]')[1]!.setValue('public')
    await w.findAll('[data-test=activity-cohort-evidence]')[1]!.setValue('Public prices')
    await w.get('[data-test=activity-save]').trigger('click')
    await flushPromises()
    expect(api.patchActivities.mock.calls[0]![3].upserts[0].payload.cohorts).toEqual({ members: 'Member prices', public: 'Public prices' })
  })

  it('loads every page of stored activities, so a kind stored on a later page opens with its groups', async () => {
    api.activities
      .mockResolvedValueOnce({ draft, after: 'p2', rows: [{ activity_kind_id: '78', payload: { evidence: 'first' }, record_hash: 'h1' }] })
      .mockResolvedValueOnce({ draft, after: null, rows: [{ activity_kind_id: '77', payload: { evidence: 'second', cohorts: { members: 'Member prices' } }, record_hash: 'h2' }] })
    const w = mount(J6ActivitiesPanel, { props: { supplierId: 1, periodId: 7, draft, editable: true, busy: false } })
    await flushPromises()
    expect(api.activities.mock.calls.map(call => [call[3], call[4]])).toEqual([[null, 100], ['p2', 100]])
    await chooseKind(w, 'TAB – Tábor')
    expect((w.get('[data-test=activity-evidence]').element as HTMLTextAreaElement).value).toBe('second')
    expect(w.findAll('[data-test=activity-cohort]').map(input => (input.element as HTMLInputElement).value)).toEqual(['members'])
  })

  it('does not carry the evidence and groups of a documented activity over to a newly chosen one', async () => {
    api.activities.mockResolvedValue({ draft, after: null,
      rows: [{ activity_kind_id: '77', payload: { evidence: 'old', cohorts: { members: 'Member prices' } }, record_hash: 'h' }] })
    const w = mount(J6ActivitiesPanel, { props: { supplierId: 1, periodId: 7, draft, editable: true, busy: false } })
    await flushPromises()
    // Strop stránky API a serveru je 100 (větší limit odmítne klient i server).
    expect(api.activities.mock.calls[0]![4]).toBe(100)
    await chooseKind(w, 'TAB – Tábor')
    await chooseKind(w, 'KLB – Klub')
    expect((w.get('[data-test=activity-evidence]').element as HTMLTextAreaElement).value).toBe('')
    expect(w.findAll('[data-test=activity-cohort]')).toHaveLength(0)
  })

  it('does not carry unsaved groups of one activity over to another, but keeps text written before any kind was chosen', async () => {
    const w = mount(J6ActivitiesPanel, { props: { supplierId: 1, periodId: 7, draft, editable: true, busy: false } })
    await flushPromises()
    await w.get('[data-test=activity-evidence]').setValue('Written first')
    await chooseKind(w, 'TAB – Tábor')
    expect((w.get('[data-test=activity-evidence]').element as HTMLTextAreaElement).value).toBe('Written first')
    await w.get('[data-test=activity-cohort-add]').trigger('click')
    await w.get('[data-test=activity-cohort]').setValue('members')
    await chooseKind(w, 'KLB – Klub')
    expect((w.get('[data-test=activity-evidence]').element as HTMLTextAreaElement).value).toBe('')
    expect(w.findAll('[data-test=activity-cohort]')).toHaveLength(0)
  })

  it('refuses to save a price group without a key or two groups with the same key', async () => {
    const w = mount(J6ActivitiesPanel, { props: { supplierId: 1, periodId: 7, draft, editable: true, busy: false } })
    await flushPromises()
    await chooseKind(w, 'TAB – Tábor')
    await w.get('[data-test=activity-evidence]').setValue('Synthetic camp programme')
    await w.get('[data-test=activity-cohort-add]').trigger('click')
    await w.get('[data-test=activity-cohort-evidence]').setValue('Prices without a key')
    const problem = w.get('[data-test=activity-cohort-problem]')
    expect(problem.text()).toBe('nonprofitTaxJ6.activities.cohortKeyMissing')
    expect(w.get('[data-test=activity-cohort]').attributes('aria-describedby')).toBe(problem.attributes('id'))
    await w.get('[data-test=activity-cohort]').setValue('members')
    await w.get('[data-test=activity-cohort-add]').trigger('click')
    await w.findAll('[data-test=activity-cohort]')[1]!.setValue('members')
    expect(w.get('[data-test=activity-cohort-problem]').text()).toBe('nonprofitTaxJ6.activities.cohortKeyDuplicate')
    expect(w.get('[data-test=activity-save]').attributes('disabled')).toBeDefined()
    await w.get('[data-test=activity-save]').trigger('click')
    await flushPromises()
    expect(api.patchActivities).not.toHaveBeenCalled()
  })
})
