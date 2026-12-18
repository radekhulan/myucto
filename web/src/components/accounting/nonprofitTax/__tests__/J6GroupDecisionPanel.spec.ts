import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref, type Component } from 'vue'
import type { J6DecisionSchema, J6DecisionTitleFields } from '@/api/nonprofitTaxJ6Types'
import J6GroupDecisionPanel from '../J6GroupDecisionPanel.vue'
import type { J6MergedGroup } from '../j6SourceGroups'

const mocks = vi.hoisted(() => ({ sourceGroupRows: vi.fn(), sourceGroupCheck: vi.fn(), patchDecisions: vi.fn(), getDraft: vi.fn(), draftSource: vi.fn() }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: mocks }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key, te: () => false, locale: ref('cs') }) }))
vi.mock('@/components/ui/Drawer.vue', () => ({ default: defineComponent({
  name: 'DrawerStub',
  props: ['title', 'subtitle', 'widthClass'], emits: ['close'],
  setup: (_, { slots }) => () => h('div', { 'data-test': 'drawer' }, [slots.default?.(), slots.footer?.()]),
}) }))

const text = { required: true, allowed: true, type: 'text' as const }
const off = { required: false, allowed: false, type: 'text' as const }
const top = { evidence: text, legal_basis: off, cohort: { required: false, allowed: true, type: 'text' as const, control: 'cohort' as const, required_when_declared: true },
  deductible_cents: { required: true, allowed: true, type: 'cents' as const }, final_regime: { ...off, type: 'enum' as const }, final_method: { ...off, type: 'enum' as const } }
const cost: J6DecisionTitleFields = { top, facts: [] }
const excluded: J6DecisionTitleFields = { top: { ...top, deductible_cents: { required: true, allowed: true, type: 'cents', values: [0] } }, facts: [] }
const interest: J6DecisionTitleFields = { top: { ...top, deductible_cents: { ...off, type: 'cents' } }, facts: [
  { key: 'gross_interest_cents', type: 'cents', required: true }, { key: 'withholding_cents', type: 'cents', required: true }] }
// Hrubý úrok a srážka jen při konečné srážkové dani: pole na řádek vyvolá až volba způsobu zdanění.
const withheld: J6DecisionTitleFields = { top: { ...top, deductible_cents: { ...off, type: 'cents' },
  final_method: { required: true, allowed: true, type: 'enum', values: ['return', 'final_withholding'] } }, facts: [
  { key: 'gross_interest_cents', type: 'cents', required: true, requires: { final_method: 'final_withholding' } }] }
const membership: J6DecisionTitleFields = { top: { ...top, deductible_cents: { ...off, type: 'cents' } }, facts: [{ key: 'qualifying_membership', type: 'boolean', required: true }] }
const kindSchema = (titles: string[], fields: Record<string, J6DecisionTitleFields>) => ({ titles, title_fields: fields })
const schema = {
  revenue: kindSchema(['membership', 'bank_interest', 'withheld_interest'], { membership, bank_interest: interest, withheld_interest: withheld }),
  expense: kindSchema(['cost', 'excluded_cost'], { cost, excluded_cost: excluded }),
  fund_release: kindSchema([], {}), receipt: kindSchema([], {}), fund_decrease: kindSchema([], {}), svj_owner: { ...kindSchema([], {}), by_legal_basis: {} },
} as J6DecisionSchema

function group(extra: Partial<J6MergedGroup> = {}): J6MergedGroup {
  return { key: 'expense|41|main|77|subject', branch: 'expense', account_id: 41, activity: 'main', activity_kind_id: 77, tax_regime: 'subject',
    account_code: '501000', rows: 3, amount_cents: -300, decided: 0, writable: 3, exceptions: {}, titles: {}, cohorts: {}, ...extra }
}
function render(extra: Record<string, unknown> = {}, stubs: Record<string, Component> = {}) {
  return mount(J6GroupDecisionPanel, { props: { supplierId: 22, periodId: 7, draft: { id: 11, revision_no: 4 }, schema, group: group(), declaredCohorts: [],
    label: '501000', editable: true, busy: false, ...extra } as never, global: { stubs } })
}
const find = (wrapper: ReturnType<typeof render>, name: string) => wrapper.find(`[data-test="${name}"]`)
async function fill(wrapper: ReturnType<typeof render>, title = 'cost') {
  await find(wrapper, 'group-title').setValue(title)
  await find(wrapper, 'decision-evidence').setValue('Synthetic evidence')
}
const decision = (id: string) => ({ source_id: id, payload: { title: 'cost', evidence: 'Synthetic evidence', deductible_cents: -100 } })

// Na HTMLElement, ne na Element: jiné specy téhož workeru (vmThreads) tam mají vlastní scrollIntoView,
// který by mock na Element zastínil (stejně jako v J6WorkspaceTables.spec.ts).
const originalScroll = Object.getOwnPropertyDescriptor(HTMLElement.prototype, 'scrollIntoView')
function mockScroll(scroll: () => void): void {
  Object.defineProperty(HTMLElement.prototype, 'scrollIntoView', { value: scroll, configurable: true, writable: true })
}
afterEach(() => {
  if (originalScroll) Object.defineProperty(HTMLElement.prototype, 'scrollIntoView', originalScroll)
  else delete (HTMLElement.prototype as { scrollIntoView?: unknown }).scrollIntoView
})

beforeEach(() => {
  vi.resetAllMocks()
  mocks.sourceGroupRows.mockResolvedValue({ revision: 4, rows: [{ source_id: 'line:1', decision_hash: null, exception: null },
    { source_id: 'line:2', decision_hash: null, exception: null }], after: null })
  mocks.sourceGroupCheck.mockResolvedValue({ revision: 4, checked: 2, refused: 0, errors: [], decisions: [decision('line:1'), decision('line:2')] })
  mocks.patchDecisions.mockResolvedValue({ draft: { id: 11, revision_no: 5 } })
})

describe('J6GroupDecisionPanel', () => {
  it('sends the template without a deductible amount and writes exactly the decisions the check returned', async () => {
    const wrapper = render()
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()

    expect(mocks.sourceGroupCheck.mock.calls[0]![3]).toEqual({ revision: 4, group: 'expense|41|main|77|subject',
      template: { title: 'cost', evidence: 'Synthetic evidence', facts: {} }, deductible: 'full', source_ids: ['line:1', 'line:2'] })
    expect(find(wrapper, 'group-check-counts').text()).toContain('"writable":2')
    await find(wrapper, 'group-write').trigger('click')
    await flushPromises()

    expect(mocks.patchDecisions.mock.calls[0]![3]).toEqual({ expected_revision: 4, upserts: [decision('line:1'), decision('line:2')], deletes: [] })
    expect(wrapper.emitted('written')).toEqual([[{ draft: { id: 11, revision_no: 5 } }, true, 0]])
  })

  it('sends the zero choice for the deductible part when chosen', async () => {
    const wrapper = render()
    await fill(wrapper)
    await find(wrapper, 'group-deductible-none').trigger('change')
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(mocks.sourceGroupCheck.mock.calls[0]![3].deductible).toBe('none')
  })

  it('locks the deductible part at zero for a mandatorily non-deductible group and for a title allowing only zero', async () => {
    const wrapper = render({ group: group({ branch: 'expense:zero', key: 'expense:zero|41|main|77|subject' }) })
    await fill(wrapper)
    expect(find(wrapper, 'group-deductible-locked').exists()).toBe(true)
    expect((find(wrapper, 'group-deductible-none').element as HTMLInputElement).checked).toBe(true)
    expect(find(wrapper, 'group-deductible-full').attributes('disabled')).toBeDefined()
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(mocks.sourceGroupCheck.mock.calls[0]![3].deductible).toBe('none')

    const titled = render()
    await fill(titled, 'excluded_cost')
    expect(find(titled, 'group-deductible-locked').exists()).toBe(true)
    await find(titled, 'group-check').trigger('click')
    await flushPromises()
    expect(mocks.sourceGroupCheck.mock.calls[1]![3].deductible).toBe('none')
  })

  it('sends no deductible choice for a revenue group', async () => {
    const wrapper = render({ group: group({ branch: 'revenue', key: 'revenue|60|main|77|subject' }) })
    await find(wrapper, 'group-title').setValue('membership')
    await find(wrapper, 'fact-qualifying_membership').setValue('true')
    await find(wrapper, 'decision-evidence').setValue('Synthetic evidence')
    expect(find(wrapper, 'group-deductible-full').exists()).toBe(false)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(mocks.sourceGroupCheck.mock.calls[0]![3]).toMatchObject({ deductible: null, template: { title: 'membership', facts: { qualifying_membership: true } } })
  })

  it('offers no per-row fields: a title that needs them cannot be checked for the group', async () => {
    const wrapper = render({ group: group({ branch: 'revenue', key: 'revenue|60|main|77|subject' }) })
    await find(wrapper, 'group-title').setValue('bank_interest')
    expect(find(wrapper, 'group-per-row').exists()).toBe(true)
    expect(find(wrapper, 'fact-gross_interest_cents').exists()).toBe(false)
    expect(find(wrapper, 'fact-withholding_cents').exists()).toBe(false)
    expect(find(wrapper, 'group-check').attributes('disabled')).toBeDefined()
  })

  it('keeps the choice that brought per-row fields so it can be taken back', async () => {
    const wrapper = render({ group: group({ branch: 'revenue', key: 'revenue|60|main|77|subject' }) })
    await find(wrapper, 'group-title').setValue('withheld_interest')
    await find(wrapper, 'decision-evidence').setValue('Synthetic evidence')
    await find(wrapper, 'decision-final_method').setValue('final_withholding')
    expect(find(wrapper, 'group-per-row').exists()).toBe(true)
    expect(find(wrapper, 'fact-gross_interest_cents').exists()).toBe(false)
    expect(find(wrapper, 'group-check').attributes('disabled')).toBeDefined()
    expect((find(wrapper, 'decision-evidence').element as HTMLInputElement).value).toBe('Synthetic evidence')
    await find(wrapper, 'decision-final_method').setValue('return')
    expect(find(wrapper, 'group-per-row').exists()).toBe(false)
    expect(find(wrapper, 'group-check').attributes('disabled')).toBeUndefined()
  })

  it('requires one of the declared cohorts of the activity before the check', async () => {
    const wrapper = render({ declaredCohorts: ['members', 'public'] })
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(mocks.sourceGroupRows).not.toHaveBeenCalled()
    expect(find(wrapper, 'group-cohort').attributes('aria-invalid')).toBe('true')
    await find(wrapper, 'group-cohort').setValue('members')
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(mocks.sourceGroupCheck.mock.calls[0]![3].template.cohort).toBe('members')
  })

  it('shows refused rows with their field and forbids writing', async () => {
    mocks.sourceGroupCheck.mockResolvedValue({ revision: 4, checked: 2, refused: 1,
      errors: [{ source_id: 'line:2', code: 'nonprofit_tax_facts_incomplete', field: 'title', message: 'Synthetic refusal' }], decisions: [decision('line:1')],
      lines: { 'line:2': { entry_id: 9, date: '2026-03-02', document_no: 'SYN-DOC-2', description: null, partner: 'Synthetic partner' } } })
    const scroll = vi.fn()
    mockScroll(scroll)
    const wrapper = render()
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    // Výsledek ověření se posune do viditelné části panelu.
    expect(scroll.mock.contexts).toEqual([find(wrapper, 'group-check-result').element])
    expect(find(wrapper, 'group-check-error').text()).toContain('Synthetic refusal')
    expect(find(wrapper, 'group-check-error').text()).toContain('nonprofitTaxJ6.titleField')
    // Odmítnutý řádek s dokladem a protistranou, ne s interním id řádku deníku.
    expect(find(wrapper, 'group-check-error').text()).toContain('SYN-DOC-2')
    expect(find(wrapper, 'group-write').attributes('disabled')).toBeDefined()
  })

  it('removes the refused rows from the check without touching the selection and lets the accepted rows be written', async () => {
    mocks.sourceGroupCheck.mockResolvedValueOnce({ revision: 4, checked: 2, refused: 1,
      errors: [{ source_id: 'line:2', code: 'nonprofit_tax_facts_incomplete', field: 'title', message: 'Synthetic refusal' }], decisions: [decision('line:1')], lines: {} })
      .mockResolvedValueOnce({ revision: 4, checked: 1, refused: 0, errors: [], decisions: [decision('line:1')], lines: {} })
    mockScroll(vi.fn())
    const wrapper = render()
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-exclude-refused').text()).toContain('{"count":1}')
    await find(wrapper, 'group-exclude-refused').trigger('click')
    await flushPromises()
    expect(mocks.sourceGroupCheck.mock.calls[1]![3]).toMatchObject({ revision: 4, source_ids: ['line:1'] })
    expect(find(wrapper, 'group-check-excluded').text()).toContain('{"count":1}')
    expect(find(wrapper, 'group-selection').text()).toContain('nonprofitTaxJ6.groups.allRows')
    expect(find(wrapper, 'group-exclude-refused').exists()).toBe(false)
    expect(find(wrapper, 'group-write').attributes('disabled')).toBeUndefined()
    // Po zápisu plocha řekne, že vyřazený řádek zbývá rozhodnout po řádku.
    await find(wrapper, 'group-write').trigger('click')
    await flushPromises()
    expect(wrapper.emitted('written')!.at(-1)!.slice(1)).toEqual([true, 1])
  })

  it('removes every refused row, also the ones beyond the error sample the server returns', async () => {
    // Server vrací jen ukázku chyb (nejvýš 20 na dávku): tady žádnou, odmítnutý je přesto line:2.
    mocks.sourceGroupCheck.mockResolvedValueOnce({ revision: 4, checked: 2, refused: 1, errors: [], decisions: [decision('line:1')], lines: {} })
      .mockResolvedValueOnce({ revision: 4, checked: 1, refused: 0, errors: [], decisions: [decision('line:1')], lines: {} })
    mockScroll(vi.fn())
    const wrapper = render()
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    await find(wrapper, 'group-exclude-refused').trigger('click')
    await flushPromises()
    expect(mocks.sourceGroupCheck.mock.calls[1]![3]).toMatchObject({ source_ids: ['line:1'] })
    expect(find(wrapper, 'group-check-excluded').text()).toContain('{"count":1}')
    expect(find(wrapper, 'group-write').attributes('disabled')).toBeUndefined()
  })

  it('cancels the removal of refused rows when the template or the selection changes', async () => {
    mocks.sourceGroupCheck.mockResolvedValue({ revision: 4, checked: 2, refused: 1,
      errors: [{ source_id: 'line:2', code: 'nonprofit_tax_facts_incomplete', field: 'title', message: 'Synthetic refusal' }], decisions: [decision('line:1')], lines: {} })
    mockScroll(vi.fn())
    const wrapper = render({}, { J6GroupRowPicker: { name: 'J6GroupRowPicker', template: '<div />', emits: ['done', 'cancel', 'failed'] } })
    await fill(wrapper)
    await find(wrapper, 'group-pick').trigger('click')
    wrapper.getComponent({ name: 'J6GroupRowPicker' }).vm.$emit('done', new Set(['line:1', 'line:2']))
    await flushPromises()
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    await find(wrapper, 'group-exclude-refused').trigger('click')
    await flushPromises()
    // Ruční výběr zůstane ručním výběrem dvou řádků, vyřazení platí jen pro toto ověření.
    expect(find(wrapper, 'group-selection').text()).toContain('{"count":2}')
    expect(mocks.sourceGroupCheck.mock.calls.at(-1)![3]).toMatchObject({ source_ids: ['line:1'] })
    // Jiná šablona může vyřazený řádek přijmout: další ověření ho znovu zahrne.
    await find(wrapper, 'decision-evidence').setValue('Other synthetic evidence')
    expect(find(wrapper, 'group-check-result').exists()).toBe(false)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(mocks.sourceGroupCheck.mock.calls.at(-1)![3]).toMatchObject({ source_ids: ['line:1', 'line:2'] })
    // Stejně tak změna výběru (Vybrat všechny).
    await find(wrapper, 'group-exclude-refused').trigger('click')
    await flushPromises()
    await find(wrapper, 'group-select-all').trigger('click')
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(mocks.sourceGroupCheck.mock.calls.at(-1)![3]).toMatchObject({ source_ids: ['line:1', 'line:2'] })
  })

  it('drops the previous check when the template changes', async () => {
    const wrapper = render()
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-write').exists()).toBe(true)
    await find(wrapper, 'decision-evidence').setValue('Other synthetic evidence')
    await flushPromises()
    expect(find(wrapper, 'group-write').exists()).toBe(false)
    expect(find(wrapper, 'group-check-result').exists()).toBe(false)
  })

  it('after a conflict reloads the draft and checks again only the undecided rows from the new revision', async () => {
    mocks.sourceGroupRows
      .mockResolvedValueOnce({ revision: 4, rows: [{ source_id: 'line:1', decision_hash: null, exception: null }], after: 'c1' })
      .mockResolvedValueOnce({ revision: 4, rows: [{ source_id: 'line:2', decision_hash: null, exception: null }], after: null })
    mocks.sourceGroupCheck
      .mockResolvedValueOnce({ revision: 4, checked: 1, refused: 0, errors: [], decisions: [decision('line:1')] })
      .mockResolvedValueOnce({ revision: 4, checked: 1, refused: 0, errors: [], decisions: [decision('line:2')] })
    mocks.patchDecisions.mockResolvedValueOnce({ draft: { id: 11, revision_no: 5 } })
      .mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_changed' } } } })
    mocks.getDraft.mockResolvedValue({ draft: { id: 11, revision_no: 9 }, capabilities: {} })
    const wrapper = render()
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    await find(wrapper, 'group-write').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-error').text()).toBe('nonprofitTaxJ6.groups.conflict')
    // První dávka je zapsaná: plocha převezme koncept, panel zůstane otevřený.
    expect(wrapper.emitted('written')).toEqual([[{ draft: { id: 11, revision_no: 5 } }, false, 0]])
    expect(find(wrapper, 'group-progress').text()).toContain('"done":1,"total":2')
    // Plocha převezme aktuální koncept hned po konfliktu, i když uživatel panel zavře bez pokračování.
    expect(wrapper.emitted('changed')).toEqual([[{ draft: { id: 11, revision_no: 9 }, capabilities: {} }]])

    mocks.sourceGroupRows.mockResolvedValue({ revision: 9, rows: [{ source_id: 'line:2', decision_hash: null, exception: null }], after: null })
    mocks.sourceGroupCheck.mockResolvedValue({ revision: 9, checked: 1, refused: 0, errors: [], decisions: [decision('line:2')] })
    await find(wrapper, 'group-resume').trigger('click')
    await flushPromises()
    expect(wrapper.emitted('changed')).toHaveLength(2)
    expect(mocks.sourceGroupRows.mock.calls.at(-1)![4]).toBe(true)
    expect(mocks.sourceGroupCheck.mock.calls.at(-1)![3]).toMatchObject({ revision: 9, source_ids: ['line:2'] })
    expect(find(wrapper, 'group-write').exists()).toBe(true)
  })

  it('keeps the removed refused rows out of the check when writing resumes after a conflict', async () => {
    mocks.sourceGroupCheck.mockResolvedValueOnce({ revision: 4, checked: 2, refused: 1,
      errors: [{ source_id: 'line:2', code: 'nonprofit_tax_facts_incomplete', field: 'title', message: 'Synthetic refusal' }], decisions: [decision('line:1')], lines: {} })
      .mockResolvedValue({ revision: 4, checked: 1, refused: 0, errors: [], decisions: [decision('line:1')], lines: {} })
    mocks.patchDecisions.mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_changed' } } } })
    mocks.getDraft.mockResolvedValue({ draft: { id: 11, revision_no: 4 }, capabilities: {} })
    mockScroll(vi.fn())
    const wrapper = render()
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    await find(wrapper, 'group-exclude-refused').trigger('click')
    await flushPromises()
    await find(wrapper, 'group-write').trigger('click')
    await flushPromises()
    await find(wrapper, 'group-resume').trigger('click')
    await flushPromises()
    expect(mocks.sourceGroupCheck.mock.calls.at(-1)![3]).toMatchObject({ source_ids: ['line:1'] })
    expect(find(wrapper, 'group-check-excluded').text()).toContain('{"count":1}')
  })

  it('drops the conflict message when the template changes after a stopped write', async () => {
    mocks.patchDecisions.mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_changed' } } } })
    mocks.getDraft.mockResolvedValue({ draft: { id: 11, revision_no: 9 }, capabilities: {} })
    const wrapper = render()
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    await find(wrapper, 'group-write').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-error').text()).toBe('nonprofitTaxJ6.groups.conflict')
    await find(wrapper, 'decision-evidence').setValue('Other synthetic evidence')
    expect(find(wrapper, 'group-error').exists()).toBe(false)
    expect(find(wrapper, 'group-resume').exists()).toBe(false)
  })

  it('says when the conflict came from a draft restored over a new source snapshot', async () => {
    mocks.patchDecisions.mockRejectedValue({ response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_changed' } } } })
    const wrapper = render({ draft: { id: 11, revision_no: 4, source_input_hash: 'snapshot-a' } })
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    // Obnova konceptu v jiné záložce: nový snímek podkladů, pokračování ověří jiné řádky (stejný snímek = obecný konflikt, test výše).
    mocks.getDraft.mockResolvedValueOnce({ draft: { id: 11, revision_no: 6, source_input_hash: 'snapshot-b' }, capabilities: {} })
    await find(wrapper, 'group-write').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-error').text()).toBe('nonprofitTaxJ6.groups.conflictSnapshot')
  })

  it('compares the snapshot of the check, not the one the page adopted before the write', async () => {
    mocks.patchDecisions.mockRejectedValue({ response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_changed' } } } })
    const wrapper = render({ draft: { id: 11, revision_no: 4, source_input_hash: 'snapshot-a' } })
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    // Plocha mezi ověřením a zápisem převezme obnovený koncept: otisk z doby ověření zůstává ten, který uživatel viděl.
    await wrapper.setProps({ draft: { id: 11, revision_no: 6, source_input_hash: 'snapshot-b' } } as never)
    mocks.getDraft.mockResolvedValueOnce({ draft: { id: 11, revision_no: 6, source_input_hash: 'snapshot-b' }, capabilities: {} })
    await find(wrapper, 'group-write').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-error').text()).toBe('nonprofitTaxJ6.groups.conflictSnapshot')
  })

  it('keeps the conflict message and the resume offer when the adopted schema adds a field', async () => {
    mocks.patchDecisions.mockRejectedValue({ response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_changed' } } } })
    mocks.getDraft.mockResolvedValue({ draft: { id: 11, revision_no: 5 }, capabilities: {} })
    const wrapper = render()
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    await find(wrapper, 'group-write').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-error').text()).toBe('nonprofitTaxJ6.groups.conflict')
    // Obnova s jiným postavením: nové schéma doplní pole šablony bez zásahu uživatele.
    const extra: J6DecisionTitleFields = { top, facts: [{ key: 'qualifying_membership', type: 'boolean', required: false }] }
    await wrapper.setProps({ schema: { ...schema, expense: kindSchema(['cost', 'excluded_cost'], { cost: extra, excluded_cost: excluded }) } } as never)
    await flushPromises()
    expect(find(wrapper, 'group-error').text()).toBe('nonprofitTaxJ6.groups.conflict')
    expect(find(wrapper, 'group-resume').exists()).toBe(true)
  })

  it('drops the conflict message when the selection goes back to the whole group after a stopped write', async () => {
    mocks.sourceGroupCheck.mockResolvedValue({ revision: 4, checked: 1, refused: 0, errors: [], decisions: [decision('line:1')], lines: {} })
    mocks.patchDecisions.mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_changed' } } } })
    mocks.getDraft.mockResolvedValue({ draft: { id: 11, revision_no: 5 }, capabilities: {} })
    const wrapper = render({}, { J6GroupRowPicker: { name: 'J6GroupRowPicker', template: '<div />', emits: ['done', 'cancel', 'failed'] } })
    await fill(wrapper)
    await find(wrapper, 'group-pick').trigger('click')
    wrapper.getComponent({ name: 'J6GroupRowPicker' }).vm.$emit('done', new Set(['line:1']))
    await flushPromises()
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    await find(wrapper, 'group-write').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-resume').exists()).toBe(true)
    await find(wrapper, 'group-select-all').trigger('click')
    expect(find(wrapper, 'group-error').exists()).toBe(false)
    expect(find(wrapper, 'group-resume').exists()).toBe(false)
  })

  it('reloads the draft when a group-mode condition refuses the check, so the page can block the groups', async () => {
    mocks.sourceGroupCheck.mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_period_locked', message: 'Synthetic lock.' } } } })
    mocks.getDraft.mockResolvedValue({ draft: { id: 11, revision_no: 4 }, capabilities: {} })
    const wrapper = render()
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(mocks.getDraft).toHaveBeenCalled()
    expect(wrapper.emitted('changed')).toEqual([[{ draft: { id: 11, revision_no: 4 }, capabilities: {} }]])
    expect(find(wrapper, 'group-error').text()).not.toBe('nonprofitTaxJ6.groups.conflict')
  })

  it('keeps naming the new snapshot when also the check on resume ends in a conflict', async () => {
    mocks.patchDecisions.mockRejectedValue({ response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_changed' } } } })
    const wrapper = render({ draft: { id: 11, revision_no: 4, source_input_hash: 'snapshot-a' } })
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    mocks.getDraft.mockResolvedValue({ draft: { id: 11, revision_no: 6, source_input_hash: 'snapshot-b' }, capabilities: {} })
    await find(wrapper, 'group-write').trigger('click')
    await flushPromises()
    // Pokračování nad B selže dalším souběžným konfliktem: uživatel nad B nic neověřil, platí dál snímek A.
    mocks.sourceGroupCheck.mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_changed' } } } })
    await find(wrapper, 'group-resume').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-error').text()).toBe('nonprofitTaxJ6.groups.conflictSnapshot')
  })

  it('asks for a new check when the adopted schema fills its only allowed value (a different template)', async () => {
    mocks.patchDecisions.mockRejectedValue({ response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_changed' } } } })
    mocks.getDraft.mockResolvedValue({ draft: { id: 11, revision_no: 5 }, capabilities: {} })
    const wrapper = render()
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    await find(wrapper, 'group-write').trigger('click')
    await flushPromises()
    // Nové postavení připouští jediný způsob zdanění: panel ho doplní sám, šablona je jiná a ověří se znovu.
    const single: J6DecisionTitleFields = { top: { ...top, final_method: { required: true, allowed: true, type: 'enum', values: ['return'] } }, facts: [] }
    await wrapper.setProps({ schema: { ...schema, expense: kindSchema(['cost', 'excluded_cost'], { cost: single, excluded_cost: excluded }) } } as never)
    await flushPromises()
    expect(find(wrapper, 'group-error').exists()).toBe(false)
    expect(find(wrapper, 'group-resume').exists()).toBe(false)
    expect(find(wrapper, 'group-check').attributes('disabled')).toBeUndefined()
  })

  it('fills the only title of a kind on open', () => {
    const wrapper = render({ schema: { ...schema, expense: kindSchema(['cost'], { cost }) } })
    expect((find(wrapper, 'group-title').element as HTMLSelectElement).value).toBe('cost')
    expect(find(wrapper, 'group-title').attributes('disabled')).toBeDefined()
  })

  it('does not offer to write a check whose template changed while it ran', async () => {
    let release: (value: unknown) => void = () => undefined
    mocks.sourceGroupCheck.mockReturnValueOnce(new Promise(resolve => { release = resolve }))
    const wrapper = render()
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    // Během ověření převezme panel schéma s jedinou volbou způsobu zdanění: formulář ukazuje jinou šablonu, než se ověřuje.
    const single: J6DecisionTitleFields = { top: { ...top, final_method: { required: true, allowed: true, type: 'enum', values: ['return'] } }, facts: [] }
    await wrapper.setProps({ schema: { ...schema, expense: kindSchema(['cost', 'excluded_cost'], { cost: single, excluded_cost: excluded }) } } as never)
    release({ revision: 4, checked: 3, refused: 0, errors: [], decisions: [decision('line:1'), decision('line:2'), decision('line:3')], lines: {} })
    await flushPromises()
    expect(find(wrapper, 'group-write').exists() && find(wrapper, 'group-write').attributes('disabled') === undefined).toBe(false)
    // Cesta ven: výsledek cizí šablony zmizí a panel nabídne nové ověření (ani vyřazení odmítnutých nad cizím výsledkem).
    expect(find(wrapper, 'group-check-result').exists()).toBe(false)
    expect(find(wrapper, 'group-check').attributes('disabled')).toBeUndefined()
  })

  it('asks for a new check when the adopted schema locks the deductible part at zero', async () => {
    const wrapper = render()
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-write').attributes('disabled')).toBeUndefined()
    await wrapper.setProps({ schema: { ...schema, expense: kindSchema(['cost', 'excluded_cost'], { cost: excluded, excluded_cost: excluded }) } } as never)
    await flushPromises()
    expect(find(wrapper, 'group-write').exists() && find(wrapper, 'group-write').attributes('disabled') === undefined).toBe(false)
  })

  it('compares a conflict of a changed template with the current snapshot, not the one of the former template', async () => {
    mocks.patchDecisions.mockRejectedValue({ response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_changed' } } } })
    const wrapper = render({ draft: { id: 11, revision_no: 4, source_input_hash: 'snapshot-a' } })
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    await wrapper.setProps({ draft: { id: 11, revision_no: 5, source_input_hash: 'snapshot-b' } } as never)
    await find(wrapper, 'decision-evidence').setValue('Other synthetic evidence')
    mocks.sourceGroupCheck.mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_changed' } } } })
    mocks.getDraft.mockResolvedValueOnce({ draft: { id: 11, revision_no: 6, source_input_hash: 'snapshot-b' }, capabilities: {} })
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-error').text()).toBe('nonprofitTaxJ6.groups.conflict')
  })

  it('hands a draft deleted meanwhile over to the page', async () => {
    const gone = { response: { status: 404, data: { error: { code: 'nonprofit_tax_draft_not_found' } } } }
    mocks.sourceGroupCheck.mockRejectedValueOnce(gone)
    const wrapper = render()
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(wrapper.emitted('failed')).toEqual([[gone]])
  })

  it('forgets the snapshot of a check thrown away because the template changed while it ran', async () => {
    let release: (value: unknown) => void = () => undefined
    mocks.sourceGroupCheck.mockReturnValueOnce(new Promise(resolve => { release = resolve }))
    const wrapper = render({ draft: { id: 11, revision_no: 4, source_input_hash: 'snapshot-a' } })
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    const single: J6DecisionTitleFields = { top: { ...top, final_method: { required: true, allowed: true, type: 'enum', values: ['return'] } }, facts: [] }
    await wrapper.setProps({ draft: { id: 11, revision_no: 5, source_input_hash: 'snapshot-b' },
      schema: { ...schema, expense: kindSchema(['cost', 'excluded_cost'], { cost: single, excluded_cost: excluded }) } } as never)
    release({ revision: 4, checked: 3, refused: 0, errors: [], decisions: [decision('line:1')], lines: {} })
    await flushPromises()
    mocks.sourceGroupCheck.mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_changed' } } } })
    mocks.getDraft.mockResolvedValueOnce({ draft: { id: 11, revision_no: 6, source_input_hash: 'snapshot-b' }, capabilities: {} })
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-error').text()).toBe('nonprofitTaxJ6.groups.conflict')
  })

  it('asks for a new check when the declared cohorts or a new required field change the sent template', async () => {
    const wrapper = render({ declaredCohorts: ['members'] })
    await fill(wrapper)
    await find(wrapper, 'group-cohort').setValue('members')
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-write').attributes('disabled')).toBeUndefined()
    await wrapper.setProps({ declaredCohorts: [] } as never)
    expect(find(wrapper, 'group-write').exists() && find(wrapper, 'group-write').attributes('disabled') === undefined).toBe(false)

    const other = render()
    await fill(other)
    await find(other, 'group-check').trigger('click')
    await flushPromises()
    const required: J6DecisionTitleFields = { top, facts: [{ key: 'qualifying_membership', type: 'boolean', required: true }] }
    await other.setProps({ schema: { ...schema, expense: kindSchema(['cost', 'excluded_cost'], { cost: required, excluded_cost: excluded }) } } as never)
    await flushPromises()
    expect(find(other, 'group-write').exists() && find(other, 'group-write').attributes('disabled') === undefined).toBe(false)
  })

  it('cannot be closed while the rows are being written, only stopped', async () => {
    let release: (value: unknown) => void = () => undefined
    mocks.patchDecisions.mockReturnValueOnce(new Promise(resolve => { release = resolve }))
    const wrapper = render()
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    await find(wrapper, 'group-write').trigger('click')
    await flushPromises()
    // Esc, křížek nebo podklad zavírá přes událost Draweru.
    wrapper.findComponent({ name: 'DrawerStub' }).vm.$emit('close')
    expect(wrapper.emitted('close')).toBeUndefined()
    release({ draft: { id: 11, revision_no: 5 } })
    await flushPromises()
    expect(wrapper.emitted('written')).toEqual([[{ draft: { id: 11, revision_no: 5 } }, true, 0]])
    wrapper.findComponent({ name: 'DrawerStub' }).vm.$emit('close')
    expect(wrapper.emitted('close')).toHaveLength(1)
  })

  it('reports a stale source to the workspace', async () => {
    const stale = { response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_source_stale' } } } }
    mocks.sourceGroupRows.mockRejectedValue(stale)
    const wrapper = render()
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(wrapper.emitted('failed')).toEqual([[stale]])
  })
})
