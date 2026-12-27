import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref, type Component } from 'vue'
import type { J6DecisionSchema, J6DecisionTitleFields } from '@/api/nonprofitTaxJ6Types'
import J6GroupDecisionPanel from '../J6GroupDecisionPanel.vue'
import type { J6MergedGroup } from '../j6SourceGroups'

const mocks = vi.hoisted(() => ({ sourceGroupRows: vi.fn(), sourceGroupCheck: vi.fn(), patchDecisions: vi.fn(), getDraft: vi.fn(), draftSource: vi.fn() }))
// Součet dávky, který server vrací vždy; test, kterému na něm záleží, ho v odpovědi přepíše.
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: { ...mocks,
  sourceGroupCheck: async (...args: unknown[]) => ({ totals: { amount_cents: 0, deductible_cents: null }, ...await mocks.sourceGroupCheck(...args) }) } }))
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
// Úrok VPP s úzkým základem: údaje na řádek jen mimo nadační jistinu.
const endowment: J6DecisionTitleFields = { ...interest, facts: [{ key: 'foundation_endowment', type: 'boolean', required: true },
  ...interest.facts.map(field => ({ ...field, requires: { foundation_endowment: false } }))] }
// Úrok podle schématu serveru (NonprofitTaxDecisionSchema::collectionInterest): údaje na řádek, jen když úrok není z veřejné sbírky.
const collection = (requires: Record<string, boolean>): J6DecisionTitleFields => ({ ...interest, facts: [{ key: 'public_collection', type: 'boolean', required: false, requires },
  { key: 'public_collection_purpose', type: 'boolean', required: true, requires: { ...requires, public_collection: true }, values: [true] },
  ...interest.facts.map(field => ({ ...field, when: [{ requires: { ...requires, public_collection: null }, required: true },
    { requires: { ...requires, public_collection: false }, required: true }] }))] })
const membership: J6DecisionTitleFields = { top: { ...top, deductible_cents: { ...off, type: 'cents' } }, facts: [{ key: 'qualifying_membership', type: 'boolean', required: true }] }
const kindSchema = (titles: string[], fields: Record<string, J6DecisionTitleFields>) => ({ titles, title_fields: fields })
const schema = {
  revenue: kindSchema(['membership', 'bank_interest', 'withheld_interest', 'endowment_interest', 'svj_interest', 'narrow_interest'], { endowment_interest: endowment,
    svj_interest: collection({}), narrow_interest: collection({ foundation_endowment: false }), membership, bank_interest: interest, withheld_interest: withheld }),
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
  // Uznatelnou část volí vždy uživatel; u pevné nuly je volba zamčená.
  const full = find(wrapper, 'group-deductible-full')
  if (full.exists() && full.attributes('disabled') === undefined) await full.trigger('change')
}
const interestDecision = (id: string, gross: number, withheld: number) => ({ source_id: id, payload: { title: 'bank_interest', evidence: 'Synthetic evidence',
  facts: { gross_interest_cents: gross, withholding_cents: withheld } } })
const decision = (id: string) => ({ source_id: id, payload: { title: 'cost', evidence: 'Synthetic evidence', deductible_cents: -100 } })

// Na HTMLElement, ne na Element: jiné specy téhož workeru (vmThreads) tam mají vlastní scrollIntoView,
// který by mock na Element zastínil (stejně jako v J6WorkspaceTables.spec.ts).
const originalScroll = Object.getOwnPropertyDescriptor(HTMLElement.prototype, 'scrollIntoView')
function mockScroll(scroll: (this: HTMLElement) => void): void {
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

describe('J6GroupDecisionPanel cost shared by price groups', () => {
  it('explains the split only for a cost group with more price groups', async () => {
    const shown = async (extra: Record<string, unknown>, title: string) => {
      const wrapper = render(extra)
      await find(wrapper, 'group-title').setValue(title)
      return find(wrapper, 'group-cohort-shared').exists()
    }
    expect(await shown({ declaredCohorts: ['members', 'public'] }, 'cost')).toBe(true)
    expect(await shown({ declaredCohorts: ['members'] }, 'cost')).toBe(false)
    expect(await shown({ declaredCohorts: ['members', 'public'], group: group({ branch: 'revenue', key: 'revenue|60|main|77|subject' }) }, 'membership')).toBe(false)
  })
})

describe('J6GroupDecisionPanel title suggested by account', () => {
  const revenue = (extra: Record<string, unknown> = {}) => group({ branch: 'revenue', key: 'revenue|60|main|77|subject', ...extra })
  const chosen = (wrapper: ReturnType<typeof render>) => (find(wrapper, 'group-title').element as HTMLSelectElement).value

  it('prefills the title with a mark but checks nothing without evidence and facts', async () => {
    const wrapper = render({ group: revenue({ title_suggested: 'membership' }) })
    expect(chosen(wrapper)).toBe('membership')
    expect(find(wrapper, 'group-title-suggested').exists()).toBe(true)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(mocks.sourceGroupCheck).not.toHaveBeenCalled()
    wrapper.unmount()
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
  })

  it('checks and writes a confirmed suggestion exactly as the same title chosen by hand', async () => {
    const calls: unknown[] = []
    for (const title_suggested of ['membership', null]) {
      const wrapper = render({ group: revenue({ title_suggested }) })
      if (!title_suggested) await find(wrapper, 'group-title').setValue('membership')
      await find(wrapper, 'decision-evidence').setValue('Synthetic evidence')
      await find(wrapper, 'fact-qualifying_membership').setValue('true')
      await find(wrapper, 'group-check').trigger('click')
      await flushPromises()
      await find(wrapper, 'group-write').trigger('click')
      await flushPromises()
      calls.push([mocks.sourceGroupCheck.mock.lastCall![3], mocks.patchDecisions.mock.lastCall![3]])
    }
    expect([mocks.sourceGroupCheck, mocks.patchDecisions].map(mock => mock.mock.calls.length)).toEqual([2, 2])
    expect(calls[0]).toEqual(calls[1])
  })

  it('drops the mark for good once the user changes the title, even when the group is loaded again', async () => {
    const wrapper = render({ group: revenue({ title_suggested: 'membership' }) })
    await find(wrapper, 'group-title').setValue('')
    expect(find(wrapper, 'group-title-suggested').exists()).toBe(false)
    await wrapper.setProps({ group: revenue({ title_suggested: 'membership', decided: 1 }) } as never)
    expect(chosen(wrapper)).toBe('')
  })

  it('takes no suggestion which comes only after the panel was opened', async () => {
    const wrapper = render({ group: revenue({ title_suggested: null }) })
    await wrapper.setProps({ group: revenue({ title_suggested: 'membership' }) } as never)
    expect([chosen(wrapper), find(wrapper, 'group-title-suggested').exists()]).toEqual(['', false])
  })

  it('suggests nothing when a row of the group is already decided with another title', () => {
    const other = render({ group: revenue({ title_suggested: 'membership', decided: 1, titles: { membership: 2, public_operating_grant: 1 } }) })
    expect([chosen(other), find(other, 'group-title-suggested').exists()]).toEqual(['', false])
    const same = render({ group: revenue({ title_suggested: 'membership', decided: 2, titles: { membership: 2 } }) })
    expect(chosen(same)).toBe('membership')
  })

  it('suggests nothing without a suggestion or with a title the posture does not offer', () => {
    for (const title_suggested of [null, undefined, 'not_offered']) {
      const wrapper = render({ group: revenue({ title_suggested }) })
      expect(chosen(wrapper)).toBe('')
      expect(find(wrapper, 'group-title-suggested').exists()).toBe(false)
    }
  })
})

describe('J6GroupDecisionPanel expense title hint', () => {
  const HINT = 'nonprofitTaxJ6.expenseTitleHint.'
  const hint = (header: unknown, extra: Record<string, unknown> = {}) => {
    const wrapper = render({ draft: { id: 11, revision_no: 4, header }, ...extra })
    return find(wrapper, 'group-title-hint').exists() ? find(wrapper, 'group-title-hint').text().split(' ')[0] : null
  }

  it('follows the posture of the draft and is not shown for a manual method or a revenue group', () => {
    expect(hint({ profile: { kind: 'narrow_vpp' } })).toBe(HINT + 'narrow')
    for (const kind of ['broad_vpp', 'non_vpp', 'svj']) expect(hint({ profile: { kind } })).toBe(HINT + 'other')
    expect(hint({ profile: { kind: 'documented' }, method: { kind: 'manual' } })).toBeNull()
    expect(hint({ profile: { kind: 'narrow_vpp' } }, { group: group({ branch: 'revenue', key: 'revenue|60|main|77|subject' }) })).toBeNull()
  })

  it('only informs: no title is chosen or blocked', async () => {
    const wrapper = render({ draft: { id: 11, revision_no: 4, header: { profile: { kind: 'narrow_vpp' } } } })
    expect((find(wrapper, 'group-title').element as HTMLSelectElement).value).toBe('')
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-write').attributes('disabled')).toBeUndefined()
  })
})

describe('J6GroupDecisionPanel deductible choice and impact', () => {
  const checkedState = (wrapper: ReturnType<typeof render>) => ['full', 'none'].map(name => (find(wrapper, 'group-deductible-' + name).element as HTMLInputElement).checked)

  it('has no preselected deductible part and neither checks nor writes until it is chosen', async () => {
    const wrapper = render()
    await find(wrapper, 'group-title').setValue('cost')
    await find(wrapper, 'decision-evidence').setValue('Synthetic evidence')
    expect(checkedState(wrapper)).toEqual([false, false])
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(mocks.sourceGroupRows).not.toHaveBeenCalled()
    expect(mocks.sourceGroupCheck).not.toHaveBeenCalled()
    expect(find(wrapper, 'group-write').exists()).toBe(false)
    expect(find(wrapper, 'group-deductible-full').attributes('aria-invalid')).toBe('true')
    expect(wrapper.text()).toContain('nonprofitTaxJ6.fieldRequired')
    await find(wrapper, 'group-deductible-full').trigger('change')
    expect(find(wrapper, 'group-deductible-full').attributes('aria-invalid')).toBeUndefined()
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(mocks.sourceGroupCheck).toHaveBeenCalledTimes(1)
  })

  it('preselects nothing even when the title comes suggested', () => {
    const wrapper = render({ group: group({ title_suggested: 'cost' }) })
    expect((find(wrapper, 'group-title').element as HTMLSelectElement).value).toBe('cost')
    expect(checkedState(wrapper)).toEqual([false, false])
  })

  it('forgets the choice when the title changes, also over a title with a fixed zero', async () => {
    const wrapper = render()
    await fill(wrapper)
    expect(checkedState(wrapper)).toEqual([true, false])
    await find(wrapper, 'group-title').setValue('excluded_cost')
    expect(checkedState(wrapper)).toEqual([false, true])
    await find(wrapper, 'group-title').setValue('cost')
    expect(checkedState(wrapper)).toEqual([false, false])
  })

  it('shows the server totals of the rows to be written, negative ones included, and drops them with the check', async () => {
    mocks.sourceGroupCheck.mockResolvedValue({ revision: 4, checked: 2, refused: 0, errors: [], decisions: [decision('line:1'), decision('line:2')],
      totals: { amount_cents: -25050, deductible_cents: -20000 } })
    const wrapper = render()
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    const shown = find(wrapper, 'group-check-impact').text().replace(/\s/g, '')
    expect(shown).toContain('-250,50')
    expect(shown).toContain('-200,00')
    expect(shown).toContain('-50,50')
    await find(wrapper, 'decision-evidence').setValue('Other synthetic evidence')
    expect(find(wrapper, 'group-check-impact').exists()).toBe(false)
  })

  it('shows no totals while a row is refused and counts them again after the refused rows are removed', async () => {
    mocks.sourceGroupCheck.mockResolvedValueOnce({ revision: 4, checked: 2, refused: 1, errors: [], decisions: [decision('line:1')], lines: {}, totals: { amount_cents: 700, deductible_cents: 700 } })
      .mockResolvedValueOnce({ revision: 4, checked: 1, refused: 0, errors: [], decisions: [decision('line:1')], lines: {}, totals: { amount_cents: 12300, deductible_cents: 0 } })
    mockScroll(vi.fn())
    const wrapper = render()
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-check-impact').exists()).toBe(false)
    await find(wrapper, 'group-exclude-refused').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-check-impact').text()).toContain('123,00')
  })

  it('shows only the total for revenue', async () => {
    mocks.sourceGroupCheck.mockResolvedValue({ revision: 4, checked: 2, refused: 0, errors: [], decisions: [decision('line:1')], totals: { amount_cents: 5000, deductible_cents: null } })
    const wrapper = render({ group: group({ branch: 'revenue', key: 'revenue|60|main|77|subject' }) })
    await fill(wrapper, 'membership')
    await find(wrapper, 'fact-qualifying_membership').setValue('true')
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-check-impact').text()).toContain('nonprofitTaxJ6.groups.impactAmount')
    expect(find(wrapper, 'group-check-impact').text()).not.toContain('nonprofitTaxJ6.groups.impactDeductible')
  })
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

  it('offers no per-row amounts: the title needs to know what the selected rows are', async () => {
    const wrapper = render({ group: group({ branch: 'revenue', key: 'revenue|60|main|77|subject' }) })
    await fill(wrapper, 'bank_interest')
    expect(find(wrapper, 'fact-gross_interest_cents').exists()).toBe(false)
    expect(find(wrapper, 'fact-withholding_cents').exists()).toBe(false)
    // Bez volby se nic neověří a chyba je u volby.
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(mocks.sourceGroupRows).not.toHaveBeenCalled()
    expect(find(wrapper, 'group-interest-gross').attributes('aria-invalid')).toBe('true')
    expect(find(wrapper, 'group-per-row').text()).toContain('nonprofitTaxJ6.fieldRequired')

    for (const choice of ['gross', 'withheld']) {
      await find(wrapper, 'group-interest-' + choice).setValue(true)
      await find(wrapper, 'group-check').trigger('click')
      await flushPromises()
      const request = mocks.sourceGroupCheck.mock.calls.at(-1)![3]
      expect(request.interest).toBe(choice)
      expect(request.template.facts).toEqual({})
    }
    // Titul bez údaje na řádek volbu neposílá, i když ji uživatel předtím zvolil.
    await find(wrapper, 'group-title').setValue('membership')
    await find(wrapper, 'fact-qualifying_membership').setValue('true')
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(mocks.sourceGroupCheck.mock.calls.at(-1)![3]).not.toHaveProperty('interest')
  })

  it('names the rows with the opposite sign and writes them only after a confirmation', async () => {
    mocks.sourceGroupCheck.mockResolvedValue({ revision: 4, checked: 2, refused: 0, errors: [], decisions: [interestDecision('line:1', 10000, 0), interestDecision('line:2', -10000, 0)], opposite_sign: ['line:2'],
      lines: { 'line:2': { entry_id: 9, date: '2026-03-02', document_no: 'SYN-DOC-2', description: null, partner: 'Synthetic bank' } } })
    mockScroll(vi.fn())
    const wrapper = render({ group: group({ branch: 'revenue', key: 'revenue|60|main|77|subject' }) })
    await fill(wrapper, 'bank_interest')
    await find(wrapper, 'group-interest-gross').setValue(true)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-opposite').text()).toContain('nonprofitTaxJ6.groups.oppositeGross {"count":1}')
    expect(find(wrapper, 'group-opposite').text()).toContain('SYN-DOC-2')
    expect(find(wrapper, 'group-opposite').text().replace(/\s/g, '')).toContain('-100,00Kč')
    expect(find(wrapper, 'group-write').attributes('disabled')).toBeDefined()
    await find(wrapper, 'group-opposite-confirm').setValue(true)
    expect(find(wrapper, 'group-write').attributes('disabled')).toBeUndefined()

    // Jiná volba je jiná šablona: ověření i potvrzení padá.
    await find(wrapper, 'group-interest-withheld').setValue(true)
    expect(find(wrapper, 'group-write').exists()).toBe(false)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-opposite').text()).toContain('nonprofitTaxJ6.groups.oppositeWithheld {"count":1}')
    expect((find(wrapper, 'group-opposite-confirm').element as HTMLInputElement).checked).toBe(false)
    expect(find(wrapper, 'group-write').attributes('disabled')).toBeDefined()

    await find(wrapper, 'group-opposite-confirm').setValue(true)
    await find(wrapper, 'group-write').trigger('click')
    await flushPromises()
    expect(mocks.patchDecisions.mock.calls[0]![3].upserts).toEqual([interestDecision('line:1', 10000, 0), interestDecision('line:2', -10000, 0)])
  })

  it('removes only the marked opposite rows: a tax row goes, a reversal of interest stays', async () => {
    const rows = [interestDecision('line:1', 10000, 0), interestDecision('line:2', -10000, 0), interestDecision('line:3', -1900, 0)]
    mocks.sourceGroupRows.mockResolvedValue({ revision: 4, rows: rows.map(row => ({ source_id: row.source_id, decision_hash: null, exception: null })), after: null })
    mocks.sourceGroupCheck.mockResolvedValueOnce({ revision: 4, checked: 3, refused: 0, errors: [], decisions: rows, opposite_sign: ['line:2', 'line:3'], lines: {} })
      .mockResolvedValueOnce({ revision: 4, checked: 2, refused: 0, errors: [], decisions: rows.slice(0, 2), opposite_sign: ['line:2'], lines: {} })
    mockScroll(vi.fn())
    const wrapper = render({ group: group({ branch: 'revenue', key: 'revenue|60|main|77|subject' }) })
    await fill(wrapper, 'bank_interest')
    await find(wrapper, 'group-interest-gross').setValue(true)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-opposite-exclude').attributes('disabled')).toBeDefined()
    await wrapper.findAll('[data-test="group-opposite-row"]')[1]!.setValue(true)
    // Označený řádek se nezapíše omylem spolu s potvrzením ostatních.
    await find(wrapper, 'group-opposite-confirm').setValue(true)
    expect(find(wrapper, 'group-write').attributes('disabled')).toBeDefined()
    await find(wrapper, 'group-opposite-exclude').trigger('click')
    await flushPromises()
    expect(mocks.sourceGroupCheck.mock.calls.at(-1)![3]).toMatchObject({ source_ids: ['line:1', 'line:2'], interest: 'gross' })
    expect(find(wrapper, 'group-opposite').text()).toContain('{"count":1}')
    expect(find(wrapper, 'group-write').attributes('disabled')).toBeDefined()
    await find(wrapper, 'group-opposite-confirm').setValue(true)
    await find(wrapper, 'group-write').trigger('click')
    await flushPromises()
    expect(mocks.patchDecisions.mock.calls[0]![3].upserts).toEqual(rows.slice(0, 2))
    expect(wrapper.emitted('written')!.at(-1)!.slice(1)).toEqual([true, 1])
  })

  it('keeps the marks of opposite rows when the refused rows are removed', async () => {
    const tax = interestDecision('line:2', -1900, 0)
    mocks.sourceGroupRows.mockResolvedValue({ revision: 4, rows: ['line:1', 'line:2'].map(id => ({ source_id: id, decision_hash: null, exception: null })), after: null })
    mocks.sourceGroupCheck.mockResolvedValueOnce({ revision: 4, checked: 2, refused: 1, errors: [{ source_id: 'line:1', code: 'x', field: null, message: 'x' }], decisions: [tax], opposite_sign: ['line:2'], lines: {} })
      .mockRejectedValueOnce(new Error('network'))
      .mockResolvedValueOnce({ revision: 4, checked: 1, refused: 0, errors: [], decisions: [tax], opposite_sign: ['line:2'], lines: {} })
    mockScroll(vi.fn())
    const wrapper = render({ group: group({ branch: 'revenue', key: 'revenue|60|main|77|subject' }) })
    await fill(wrapper, 'bank_interest')
    await find(wrapper, 'group-interest-gross').setValue(true)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    await find(wrapper, 'group-opposite-row').setValue(true)
    mocks.getDraft.mockResolvedValue({ draft: { id: 11, revision_no: 4 }, capabilities: {} })
    await find(wrapper, 'group-exclude-refused').trigger('click')
    await flushPromises()
    // Ověření spadlo na síti: Pokračovat označení nezahodí.
    await find(wrapper, 'group-resume').trigger('click')
    await flushPromises()
    expect((find(wrapper, 'group-opposite-row').element as HTMLInputElement).checked).toBe(true)
    expect(find(wrapper, 'group-write').attributes('disabled')).toBeDefined()
  })

  it('asks for the confirmation of opposite rows again when it continues after a conflict', async () => {
    const reversal = interestDecision('line:2', -10000, 0)
    mocks.sourceGroupCheck.mockResolvedValue({ revision: 4, checked: 1, refused: 0, errors: [], decisions: [reversal], opposite_sign: ['line:2'], lines: {} })
    mocks.patchDecisions.mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_changed' } } } })
    mocks.getDraft.mockResolvedValue({ draft: { id: 11, revision_no: 9 }, capabilities: {} })
    mockScroll(vi.fn())
    const wrapper = render({ group: group({ branch: 'revenue', key: 'revenue|60|main|77|subject' }) })
    await fill(wrapper, 'bank_interest')
    await find(wrapper, 'group-interest-gross').setValue(true)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    await find(wrapper, 'group-opposite-confirm').setValue(true)
    await find(wrapper, 'group-write').trigger('click')
    await flushPromises()
    mocks.sourceGroupRows.mockResolvedValue({ revision: 9, rows: [{ source_id: 'line:2', decision_hash: null, exception: null }], after: null })
    await find(wrapper, 'group-resume').trigger('click')
    await flushPromises()
    expect(mocks.sourceGroupCheck.mock.calls.at(-1)![3]).toMatchObject({ revision: 9, interest: 'gross' })
    expect((find(wrapper, 'group-opposite-confirm').element as HTMLInputElement).checked).toBe(false)
    expect(find(wrapper, 'group-write').attributes('disabled')).toBeDefined()
  })

  it('collects the opposite rows of every batch', async () => {
    mocks.sourceGroupRows.mockResolvedValueOnce({ revision: 4, rows: [{ source_id: 'line:1', decision_hash: null, exception: null }], after: 'c1' })
      .mockResolvedValueOnce({ revision: 4, rows: [{ source_id: 'line:2', decision_hash: null, exception: null }], after: null })
    mocks.sourceGroupCheck.mockResolvedValueOnce({ revision: 4, checked: 1, refused: 0, errors: [], decisions: [interestDecision('line:1', -100, 0)], opposite_sign: ['line:1'], lines: {} })
      .mockResolvedValueOnce({ revision: 4, checked: 1, refused: 0, errors: [], decisions: [interestDecision('line:2', -200, 0)], opposite_sign: ['line:2'], lines: {} })
    mockScroll(vi.fn())
    const wrapper = render({ group: group({ branch: 'revenue', key: 'revenue|60|main|77|subject' }) })
    await fill(wrapper, 'bank_interest')
    await find(wrapper, 'group-interest-gross').setValue(true)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-opposite').text()).toContain('{"count":2}')
    expect(wrapper.findAll('[data-test="group-opposite-row"]')).toHaveLength(2)
  })

  it('lists every opposite row, not only the first twenty, and scrolls to them', async () => {
    const rows = Array.from({ length: 25 }, (_, index) => interestDecision(`line:${index + 1}`, -1900 - index, 0))
    mocks.sourceGroupRows.mockResolvedValue({ revision: 4, rows: rows.map(row => ({ source_id: row.source_id, decision_hash: null, exception: null })), after: null })
    mocks.sourceGroupCheck.mockResolvedValueOnce({ revision: 4, checked: 25, refused: 0, errors: [], decisions: rows, opposite_sign: rows.map(row => row.source_id), lines: {} })
    const scrolled: (string | undefined)[] = []
    mockScroll(function (this: HTMLElement) { scrolled.push(this.dataset.test) })
    const wrapper = render({ group: group({ branch: 'revenue', key: 'revenue|60|main|77|subject' }) })
    await fill(wrapper, 'bank_interest')
    await find(wrapper, 'group-interest-gross').setValue(true)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(wrapper.findAll('[data-test="group-opposite-row"]')).toHaveLength(25)
    expect(find(wrapper, 'group-opposite').text().replace(/\s/g, '')).toContain('-19,24Kč')
    expect(scrolled.at(-1)).toBe('group-opposite')
    expect(find(wrapper, 'group-gross-reminder').exists()).toBe(true)
    expect(find(wrapper, 'group-opposite-blocked').text()).toBe('nonprofitTaxJ6.groups.oppositeBlocked')

    // Vyřazení všech řádků: panel řekne, co dál, a zápis nenabídne.
    await find(wrapper, 'group-opposite-mark-all').trigger('click')
    expect(find(wrapper, 'group-opposite-blocked').text()).toBe('nonprofitTaxJ6.groups.oppositeBlockedMarked')
    await find(wrapper, 'group-opposite-exclude').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-check-result').classes()).not.toContain('border-success-300')
    expect(find(wrapper, 'group-nothing-left').text()).toBe('nonprofitTaxJ6.groups.nothingLeftInterest')
    expect(find(wrapper, 'group-write').attributes('disabled')).toBeDefined()
  })

  it('keeps the choice that brought per-row fields so it can be taken back', async () => {
    const wrapper = render({ group: group({ branch: 'revenue', key: 'revenue|60|main|77|subject' }) })
    await find(wrapper, 'group-title').setValue('withheld_interest')
    await find(wrapper, 'decision-evidence').setValue('Synthetic evidence')
    await find(wrapper, 'decision-final_method').setValue('final_withholding')
    expect(find(wrapper, 'group-per-row').exists()).toBe(true)
    expect(find(wrapper, 'fact-gross_interest_cents').exists()).toBe(false)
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

  it.each(['period', 'unmount', 'both'] as const)('tells that the write left meanwhile did not finish (%s)', async (leave) => {
    const report = vi.fn()
    const leaveReport = vi.fn(() => report)
    const wrapper = render({ leaveReport })
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    let refuse!: (value: unknown) => void
    mocks.patchDecisions.mockImplementationOnce(() => new Promise((_, reject) => { refuse = reject }))
    expect(leaveReport).not.toHaveBeenCalled()
    await find(wrapper, 'group-write').trigger('click')
    // Období hlášky se bere na začátku zápisu, ne až po odchodu.
    expect(leaveReport).toHaveBeenCalledTimes(1)
    if (leave !== 'unmount') await wrapper.setProps({ periodId: 8 } as never)
    if (leave !== 'period') wrapper.unmount()
    refuse(new Error('timeout'))
    await flushPromises()
    // Příčina zůstane: po výpadku spojení server dávku mohl zapsat.
    expect(report.mock.calls).toEqual([['nonprofitTaxJ6.groups.leftUnfinished {"group":"501000","written":0,"total":2} timeout']])
    expect(wrapper.emitted('written')).toBeUndefined()
    expect(wrapper.emitted('failed')).toBeUndefined()
    expect(mocks.getDraft).not.toHaveBeenCalled()
  })

  it('does not report a write that finished after leaving the page', async () => {
    const report = vi.fn()
    const wrapper = render({ leaveReport: () => report })
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    let accept!: (value: unknown) => void
    mocks.patchDecisions.mockImplementationOnce(() => new Promise(resolve => { accept = resolve }))
    await find(wrapper, 'group-write').trigger('click')
    wrapper.unmount()
    accept({ draft: { id: 11, revision_no: 5 } })
    await flushPromises()
    expect(report).not.toHaveBeenCalled()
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

  it('says already in the title list that net interest is decided row by row', async () => {
    const wrapper = render({ group: group({ branch: 'revenue', key: 'revenue|60|main|77|subject' }) })
    const label = (code: string) => find(wrapper, 'group-title').get(`option[value="${code}"]`).text()
    expect(label('bank_interest')).toBe('nonprofitTaxJ6.groups.titleNetPerRow {"title":"bank_interest"}')
    expect(label('endowment_interest')).toBe('nonprofitTaxJ6.groups.titleNetPerRow {"title":"endowment_interest"}')
    // Podmínky pole nese i `when`, ne jen `requires`.
    expect(label('svj_interest')).toBe('nonprofitTaxJ6.groups.titleNetPerRow {"title":"svj_interest"}')
    expect(label('narrow_interest')).toBe('nonprofitTaxJ6.groups.titleNetPerRow {"title":"narrow_interest"}')
    expect(label('membership')).toBe('membership')
    // Údaj na řádek vyvolá až zvolený způsob zdanění: s jiným způsobem skupinu rozhodnout jde.
    expect(label('withheld_interest')).toBe('withheld_interest')
  })

  it('moves to the first missing field when the template cannot be checked yet', async () => {
    const scroll = vi.fn()
    mockScroll(scroll)
    const wrapper = mount(J6GroupDecisionPanel, { attachTo: document.body, props: { supplierId: 22, periodId: 7, draft: { id: 11, revision_no: 4 }, schema,
      group: group({ branch: 'revenue', key: 'revenue|60|main|77|subject' }), declaredCohorts: [], label: '602000', editable: true, busy: false } as never })
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(document.activeElement).toBe(find(wrapper, 'group-title').element)
    await find(wrapper, 'group-title').setValue('membership')
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(document.activeElement).toBe(find(wrapper, 'fact-qualifying_membership').element)
    await find(wrapper, 'fact-qualifying_membership').setValue('true')
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(document.activeElement).toBe(find(wrapper, 'decision-evidence').element)
    expect(scroll).toHaveBeenCalledTimes(3)
    expect(mocks.sourceGroupCheck).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('does not offer documenting for a group without an activity type', async () => {
    mocks.sourceGroupCheck.mockResolvedValue({ revision: 4, checked: 2, refused: 2, decisions: [],
      errors: [{ source_id: 'line:1', code: 'nonprofit_tax_facts_incomplete', message: 'Synthetic refusal', field: 'activity_kind_id' }] })
    const wrapper = render({ group: group({ activity_kind_id: null, key: 'expense|41|main||subject' }) })
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-check-error').exists()).toBe(true)
    expect(find(wrapper, 'group-declare-activity').exists()).toBe(false)
  })

  it('names an undocumented activity type in words and leads to documenting it', async () => {
    const refusal = (field: string) => ({ revision: 4, checked: 2, refused: 2, decisions: [],
      errors: [{ source_id: 'line:1', code: 'nonprofit_tax_facts_incomplete', message: 'Synthetic refusal', field }] })
    mocks.sourceGroupCheck.mockResolvedValueOnce(refusal('evidence')).mockResolvedValueOnce(refusal('activity_kind_id'))
    const wrapper = render()
    await fill(wrapper)
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    expect(find(wrapper, 'group-declare-activity').exists()).toBe(false)
    await find(wrapper, 'decision-evidence').setValue('Other synthetic evidence')
    await find(wrapper, 'group-check').trigger('click')
    await flushPromises()
    const error = find(wrapper, 'group-check-error').text()
    expect(error).toContain('nonprofitTaxJ6.activityKind')
    expect(error).not.toContain('activity_kind_id')
    await find(wrapper, 'group-declare-activity').trigger('click')
    expect(wrapper.emitted('declare-activity')).toHaveLength(1)
  })
})
