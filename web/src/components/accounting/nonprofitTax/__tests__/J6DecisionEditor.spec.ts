import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import type { J6DecisionFactField, J6DecisionSchema, J6DecisionTitleFields, J6SourceRow } from '@/api/nonprofitTaxJ6Types'
import J6DecisionEditor from '../J6DecisionEditor.vue'
import J6ReceiptPicker from '../J6ReceiptPicker.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'

const mocks = vi.hoisted(() => ({ patchDecisions: vi.fn(), draftSource: vi.fn(), activities: vi.fn(), receiptCandidates: vi.fn() }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: mocks }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key, te: () => false, locale: ref('cs') }) }))
// Boční panel aplikace teleportuje obsah mimo komponentu; v testu stačí jeho sloty.
vi.mock('@/components/ui/Drawer.vue', () => ({ default: defineComponent({
  props: ['title', 'subtitle', 'widthClass'], emits: ['close'],
  setup: (_, { slots }) => () => h('div', { 'data-test': 'drawer' }, [slots.default?.(), slots.footer?.()]),
}) }))

const text = { required: true, allowed: true, type: 'text' as const }
const off = { required: false, allowed: false, type: 'text' as const }
const revenueTop = { evidence: text, legal_basis: off, cohort: { required: false, allowed: true, type: 'text' as const, control: 'cohort' as const },
  deductible_cents: { ...off, type: 'cents' as const }, final_regime: { ...off, type: 'enum' as const }, final_method: { ...off, type: 'enum' as const } }
const gift: J6DecisionTitleFields = { top: revenueTop, facts: [
  { key: 'claim_exemption', type: 'boolean', required: true },
  { key: 'qualifying_purpose', type: 'boolean', required: true, requires: { claim_exemption: true }, values: [true] },
  { key: 'election_evidence', type: 'text', required: true, requires: { claim_exemption: true } },
  { key: 'income_treatment', type: 'enum', required: true, requires: { claim_exemption: false }, values: ['nonbusiness_activity', 'separate_taxable_income'] },
  { key: 'income_attribution_evidence', type: 'text', required: true, requires: { claim_exemption: false } },
] }
const cost: J6DecisionTitleFields = { facts: [], top: { ...revenueTop, legal_basis: text, deductible_cents: { required: true, allowed: true, type: 'cents' } } }
const kindSchema = (titles: string[], fields: Record<string, J6DecisionTitleFields>) => ({ titles, title_fields: fields })
const schema = {
  revenue: kindSchema(['membership', 'gift'], { gift, membership: { top: revenueTop, facts: [{ key: 'qualifying_membership', type: 'boolean', required: true },
    { key: 'public_budget', type: 'boolean', required: false }] } }),
  fund_release: kindSchema([], {}), expense: kindSchema(['cost', 'excluded_cost'], { cost,
    excluded_cost: { facts: [], top: { ...cost.top, deductible_cents: { required: true, allowed: true, type: 'cents', values: [0] } } } }),
  receipt: kindSchema([], {}), fund_decrease: kindSchema([], {}),
  svj_owner: { ...kindSchema([], {}), by_legal_basis: {} },
} as J6DecisionSchema

function sourceRow(extra: Partial<J6SourceRow> = {}): J6SourceRow {
  return { id: 'line:5', account_code: '684100', date: '2026-03-01', kind: 'revenue', amount_cents: 120000, activity: null, activity_kind_id: 77,
    tax_regime: null, mandatory_non_deductible: false, neutral: false, axes: [], provenance: {}, origin: { line_id: 5, type: 'journal', id: null },
    source_type: 'journal', source_id: null, allocation: null, module_facts: [], ...extra } as J6SourceRow
}
const draft = { id: 11, revision_no: 4 }
function render(row: J6SourceRow | null = sourceRow(), payload: Record<string, unknown> | null = null, extra: Record<string, unknown> = {}) {
  return mount(J6DecisionEditor, { props: { supplierId: 22, periodId: 7, draft, schema, editable: true, busy: false, error: '',
    target: { source_id: row?.id ?? 'line:5', payload, view: row ? { row, entry: null, activityKind: null, decisionKind: { decision_kind: row.kind } } : null }, ...extra } as never })
}
const field = (wrapper: ReturnType<typeof render>, name: string) => wrapper.find(`[data-test="${name}"]`)

beforeEach(() => {
  vi.resetAllMocks()
  mocks.activities.mockResolvedValue({ rows: [{ activity_kind_id: '77', payload: { evidence: 'x', cohorts: { members: 'Member prices', public: 'List' } }, record_hash: 'h' }], after: null })
  mocks.patchDecisions.mockResolvedValue({ draft: { ...draft, revision_no: 5 } })
})

describe('J6DecisionEditor cost shared by price groups', () => {
  it('explains the split only for a cost of an activity with more price groups', async () => {
    const shown = async (row: J6SourceRow, title: string, cohorts: Record<string, string>) => {
      mocks.activities.mockResolvedValue({ rows: [{ activity_kind_id: '77', payload: { evidence: 'x', cohorts }, record_hash: 'h' }], after: null })
      const wrapper = render(row)
      await flushPromises()
      await field(wrapper, 'decision-title').setValue(title)
      return field(wrapper, 'decision-cohort-shared').exists()
    }
    const cost = sourceRow({ kind: 'expense', account_code: '518' })
    expect(await shown(cost, 'cost', { members: 'Member prices', public: 'List' })).toBe(true)
    expect(await shown(cost, 'cost', { members: 'Member prices' })).toBe(false)
    // Skupina, kterou činnost už nedokládá (nese ji jen uložené rozhodnutí), se nepočítá.
    mocks.activities.mockResolvedValue({ rows: [{ activity_kind_id: '77', payload: { evidence: 'x', cohorts: { members: 'Member prices' } }, record_hash: 'h' }], after: null })
    const removed = render(cost, { title: 'cost', evidence: 'Synthetic', cohort: 'public' })
    await flushPromises()
    expect(field(removed, 'decision-cohort-shared').exists()).toBe(false)
    expect(await shown(sourceRow(), 'membership', { members: 'Member prices', public: 'List' })).toBe(false)
  })
})

describe('J6DecisionEditor expense title hint', () => {
  it('follows the posture and is missing for a manual method and for revenue', () => {
    const shown = (header: unknown, kind: 'expense' | 'revenue' = 'expense') => {
      const wrapper = render(sourceRow({ kind }), null, { draft: { ...draft, header } })
      return field(wrapper, 'decision-title-hint').exists() ? field(wrapper, 'decision-title-hint').text() : null
    }
    expect(shown({ profile: { kind: 'narrow_vpp' } })).toBe('nonprofitTaxJ6.expenseTitleHint.narrow')
    for (const kind of ['broad_vpp', 'non_vpp', 'svj']) expect(shown({ profile: { kind } })).toBe('nonprofitTaxJ6.expenseTitleHint.other')
    expect(shown({ profile: { kind: 'documented' }, method: { kind: 'manual' } })).toBeNull()
    expect(shown({ profile: { kind: 'narrow_vpp' } }, 'revenue')).toBeNull()
  })
})

describe('J6DecisionEditor title suggested by account', () => {
  const target = (id: string, titleSuggested?: string, payload: Record<string, unknown> | null = null) => ({ source_id: id, payload,
    view: { row: sourceRow({ id }), entry: null, activityKind: null, decisionKind: { decision_kind: 'revenue' }, titleSuggested } })
  const open = (value: ReturnType<typeof target>) => render(sourceRow(), null, { target: value })
  const chosen = (wrapper: ReturnType<typeof render>) => (field(wrapper, 'decision-title').element as HTMLSelectElement).value
  const marked = (wrapper: ReturnType<typeof render>) => field(wrapper, 'decision-title-suggested').exists()

  it('prefills the title with a mark and saves nothing until the user confirms with facts and evidence', async () => {
    const wrapper = open(target('line:5', 'membership'))
    await flushPromises()
    expect([chosen(wrapper), marked(wrapper)]).toEqual(['membership', true])
    // Členský příspěvek mimo osvobození: skutečnosti návrh nevyplní a jejich chybění uložení zastaví.
    expect((field(wrapper, 'fact-qualifying_membership').element as HTMLSelectElement).value).toBe('')
    await field(wrapper, 'decision-save').trigger('click')
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
    wrapper.unmount()
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
  })

  it('requires explicit public funding confirmation for an operating grant suggested on 691', async () => {
    const grant: J6DecisionTitleFields = { top: revenueTop, facts: [{ key: 'public_budget', type: 'boolean', required: true, values: [true] }] }
    const revenue = kindSchema(['gift', 'public_operating_grant'], { gift, public_operating_grant: grant })
    const proposal = target('line:5', 'public_operating_grant')
    proposal.view.row = sourceRow({ account_code: '691' })
    const wrapper = render(proposal.view.row, null, { target: proposal, schema: { ...schema, revenue } })
    await flushPromises()
    expect([chosen(wrapper), marked(wrapper)]).toEqual(['public_operating_grant', true])
    await field(wrapper, 'decision-evidence').setValue('Synthetic grant')
    await field(wrapper, 'decision-cohort').setValue('members')
    expect((field(wrapper, 'fact-public_budget').element as HTMLSelectElement).value).toBe('')
    await field(wrapper, 'decision-save').trigger('click')
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
    await field(wrapper, 'fact-public_budget').setValue('true')
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(mocks.patchDecisions).toHaveBeenCalledTimes(1)
  })

  it('saves a confirmed suggestion exactly as the same title chosen by hand', async () => {
    const bodies: unknown[] = []
    for (const suggested of ['membership', undefined]) {
      const wrapper = open(target('line:5', suggested))
      await flushPromises()
      if (!suggested) await field(wrapper, 'decision-title').setValue('membership')
      await field(wrapper, 'fact-qualifying_membership').setValue('false')
      await field(wrapper, 'decision-evidence').setValue('Synthetic evidence')
      await field(wrapper, 'decision-cohort').setValue('members')
      await field(wrapper, 'decision-save').trigger('click')
      await flushPromises()
      bodies.push(mocks.patchDecisions.mock.lastCall![3])
    }
    expect(mocks.patchDecisions).toHaveBeenCalledTimes(2)
    expect(bodies[0]).toEqual(bodies[1])
  })

  it('drops the mark for good once the user changes the title', async () => {
    const wrapper = open(target('line:5', 'gift'))
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('membership')
    expect([chosen(wrapper), marked(wrapper)]).toEqual(['membership', false])
    await field(wrapper, 'decision-title').setValue('')
    await wrapper.setProps({ draft: { ...draft, revision_no: 5 }, schema: { ...schema } } as never)
    await flushPromises()
    expect([chosen(wrapper), marked(wrapper)]).toEqual(['', false])
    await field(wrapper, 'decision-title').setValue('gift')
    expect(marked(wrapper)).toBe(false)
  })

  it('never replaces a stored decision and never carries the suggestion to another row', async () => {
    const wrapper = open(target('line:5', 'gift'))
    await flushPromises()
    await wrapper.setProps({ target: target('line:6') } as never)
    expect([chosen(wrapper), marked(wrapper)]).toEqual(['', false])
    await wrapper.setProps({ target: target('line:7', 'gift', { title: 'membership', evidence: 'Synthetic' }) } as never)
    expect([chosen(wrapper), marked(wrapper)]).toEqual(['membership', false])
    // Uložené rozhodnutí bez titulu je pořád rozhodnutí.
    await wrapper.setProps({ target: target('line:8', 'gift', { evidence: 'Synthetic' }) } as never)
    expect([chosen(wrapper), marked(wrapper)]).toEqual(['', false])
  })

  it('ignores a title the posture does not offer', async () => {
    const wrapper = open(target('line:5', 'public_operating_grant'))
    await flushPromises()
    expect([chosen(wrapper), marked(wrapper)]).toEqual(['', false])
  })

  it('ignores a late answer for the previous row', async () => {
    let answer: (page: unknown) => void = () => undefined
    mocks.draftSource.mockReturnValueOnce(new Promise(resolve => { answer = resolve }))
    const wrapper = render(null)
    await flushPromises()
    await wrapper.setProps({ target: target('line:6') } as never)
    answer({ rows: [sourceRow()], after: null, decisions: {}, decision_kinds: { 'line:5': { decision_kind: 'revenue' } }, title_suggestions: { 'line:5': 'gift' } })
    await flushPromises()
    expect([chosen(wrapper), marked(wrapper)]).toEqual(['', false])
  })

  it('suggests nothing but the title, by the rules as well as by the manual method', async () => {
    const regime = { required: true, allowed: true, type: 'enum' as const }
    const manual = { ...schema, revenue: kindSchema(['gift'], { gift: { ...gift, top: { ...revenueTop, final_regime: { ...regime, values: ['exempt', 'taxable'] }, legal_basis: text } } }) }
    for (const posture of [schema, manual]) {
      const wrapper = render(sourceRow(), null, { target: target('line:5', 'gift'), schema: posture })
      await flushPromises()
      expect([chosen(wrapper), marked(wrapper)]).toEqual(['gift', true])
      const others = wrapper.findAll('select, input, textarea').filter(input => input.attributes('data-test') !== 'decision-title')
      expect(others.length).toBeGreaterThan(posture === manual ? 4 : 2)
      expect(others.map(input => (input.element as HTMLInputElement).value).filter(Boolean)).toEqual([])
    }
  })
})

describe('J6DecisionEditor', () => {
  it('asks for withheld interest only until the public collection question is answered yes', async () => {
    const taxed = { when: [{ requires: { public_collection: null }, required: true }, { requires: { public_collection: false }, required: true }] }
    const interest: J6DecisionTitleFields = { top: revenueTop, facts: [
      { key: 'public_collection', type: 'boolean', required: false },
      { key: 'public_collection_purpose', type: 'boolean', required: true, requires: { public_collection: true }, values: [true] },
      { key: 'gross_interest_cents', type: 'cents', required: true, ...taxed },
    ] }
    const wrapper = render(sourceRow(), null, { schema: { ...schema, revenue: kindSchema(['bank_interest'], { bank_interest: interest }) } })
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('bank_interest')
    expect(field(wrapper, 'fact-gross_interest_cents').exists()).toBe(true)
    expect(field(wrapper, 'fact-public_collection_purpose').exists()).toBe(false)
    await field(wrapper, 'fact-public_collection').setValue('true')
    expect(field(wrapper, 'fact-gross_interest_cents').exists()).toBe(false)
    expect(field(wrapper, 'fact-public_collection_purpose').exists()).toBe(true)
    await field(wrapper, 'fact-public_collection').setValue('false')
    expect(field(wrapper, 'fact-gross_interest_cents').exists()).toBe(true)
  })

  it('shows a server rule error at the field it names and keeps the general box for errors without a shown field', async () => {
    const wrapper = render()
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('gift')
    await wrapper.setProps({ error: 'Synthetic rule error', errorField: { field: 'facts.claim_exemption', source_id: 'line:5' } } as never)
    await flushPromises()
    const select = field(wrapper, 'fact-claim_exemption')
    expect(select.attributes('aria-invalid')).toBe('true')
    expect(select.element.closest('label')!.textContent).toContain('Synthetic rule error')
    expect(field(wrapper, 'decision-error').exists()).toBe(false)
    // Úprava formuláře hlášku u pole smaže; obecný box se nevrátí, chyba patřila poli.
    await select.setValue('true')
    expect(field(wrapper, 'fact-claim_exemption').attributes('aria-invalid')).toBeUndefined()
    expect(wrapper.text()).not.toContain('Synthetic rule error')

    // Pole, které editor nezobrazuje, chyba jiného řádku nebo chyba bez řádku podkladu: obecný box, žádné pole označené.
    for (const errorField of [{ field: 'related_cents', source_id: 'line:5' }, { field: 'facts.claim_exemption', source_id: 'line:9' },
      { field: 'facts.claim_exemption', source_id: null }]) {
      await wrapper.setProps({ error: 'Other rule error ' + errorField.field + errorField.source_id, errorField } as never)
      await flushPromises()
      expect(field(wrapper, 'decision-error').text()).toBe('Other rule error ' + errorField.field + errorField.source_id)
      expect(wrapper.findAll('[aria-invalid="true"]')).toHaveLength(0)
    }
  })

  it('shows a server rule error of the preview at its field when the editor of that row opens afterwards', async () => {
    // Chyba vznikla v náhledu při zavřeném editoru; otevření editoru (naplnění uloženým rozhodnutím) ji neskryje.
    const wrapper = render(sourceRow(), { title: 'gift', evidence: 'Synthetic gift', facts: {} }, {
      error: 'Synthetic preview error', errorField: { field: 'facts.claim_exemption', source_id: 'line:5' } })
    await flushPromises()
    const select = field(wrapper, 'fact-claim_exemption')
    expect(select.attributes('aria-invalid')).toBe('true')
    expect(select.element.closest('label')!.textContent).toContain('Synthetic preview error')
    expect(field(wrapper, 'decision-error').exists()).toBe(false)
    // Úprava jiného pole hlášku u pole nechá, úprava tohoto pole ji smaže.
    await field(wrapper, 'decision-evidence').setValue('Synthetic gift changed')
    expect(field(wrapper, 'fact-claim_exemption').attributes('aria-invalid')).toBe('true')
    await field(wrapper, 'fact-claim_exemption').setValue('true')
    expect(field(wrapper, 'fact-claim_exemption').attributes('aria-invalid')).toBeUndefined()
    expect(wrapper.text()).not.toContain('Synthetic preview error')
    // Návrat na původní hodnotu starou chybu neobnoví (formulář se mezitím změnil).
    await field(wrapper, 'fact-claim_exemption').setValue('')
    await flushPromises()
    expect(wrapper.text()).not.toContain('Synthetic preview error')
  })

  it('offers the server titles as a choice instead of a free code field', async () => {
    const wrapper = render()
    await flushPromises()
    const options = field(wrapper, 'decision-title').findAll('option').map(option => option.attributes('value'))
    expect(options).toEqual(['', 'membership', 'gift'])
  })

  it('shows only the facts the chosen title and earlier answers require', async () => {
    const wrapper = render()
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('gift')
    expect(field(wrapper, 'fact-claim_exemption').exists()).toBe(true)
    expect(field(wrapper, 'fact-election_evidence').exists()).toBe(false)
    expect(field(wrapper, 'fact-income_treatment').exists()).toBe(false)
    await field(wrapper, 'fact-claim_exemption').setValue('true')
    expect(field(wrapper, 'fact-election_evidence').exists()).toBe(true)
    // Schéma připouští u zákonného účelu jen „ano“.
    expect(field(wrapper, 'fact-qualifying_purpose').findAll('option').map(option => option.attributes('value'))).toEqual(['', 'true'])
    await field(wrapper, 'fact-claim_exemption').setValue('false')
    expect(field(wrapper, 'fact-election_evidence').exists()).toBe(false)
    expect(field(wrapper, 'fact-income_treatment').exists()).toBe(true)
    // Nově zobrazený výběr ukazuje volbu „Vyberte“, ne prázdné pole bez textu.
    expect((field(wrapper, 'fact-income_treatment').element as HTMLSelectElement).selectedIndex).toBe(0)
  })

  it('stays open until its write ends, so the workspace gets the result', async () => {
    const wrapper = render()
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('gift')
    await field(wrapper, 'fact-claim_exemption').setValue('false')
    await field(wrapper, 'fact-income_treatment').setValue('separate_taxable_income')
    await field(wrapper, 'fact-income_attribution_evidence').setValue('Synthetic attribution')
    await field(wrapper, 'decision-evidence').setValue('Synthetic deed of gift')
    await field(wrapper, 'decision-cohort').setValue('members')
    let refuse!: (value: unknown) => void
    mocks.patchDecisions.mockImplementationOnce(() => new Promise((_, reject) => { refuse = reject }))
    await field(wrapper, 'decision-save').trigger('click')
    expect(field(wrapper, 'decision-close').attributes('disabled')).toBeDefined()
    // Zavření klávesou Esc nebo klepnutím mimo panel jde přes Drawer.
    wrapper.getComponent({ name: 'Drawer' }).vm.$emit('close')
    expect(wrapper.emitted('close')).toBeUndefined()
    refuse(new Error('timeout'))
    await flushPromises()
    expect(wrapper.emitted('busy')).toEqual([[true], [false]])
    expect(wrapper.emitted('failed')).toHaveLength(1)
    await field(wrapper, 'decision-close').trigger('click')
    expect(wrapper.emitted('close')).toHaveLength(1)
  })

  it('marks every missing required field instead of saving, then saves typed facts only for the active fields', async () => {
    const wrapper = render()
    await flushPromises()
    await field(wrapper, 'decision-save').trigger('click')
    expect(field(wrapper, 'decision-title').element.closest('label')!.textContent).toContain('nonprofitTaxJ6.decisionNeedsTitle')
    await field(wrapper, 'decision-title').setValue('gift')
    await field(wrapper, 'fact-claim_exemption').setValue('false')
    await field(wrapper, 'decision-save').trigger('click')
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
    for (const name of ['fact-income_treatment', 'fact-income_attribution_evidence', 'decision-evidence']) {
      expect(field(wrapper, name).attributes('aria-invalid'), name).toBe('true')
    }
    await field(wrapper, 'fact-income_treatment').setValue('separate_taxable_income')
    await field(wrapper, 'fact-income_attribution_evidence').setValue('Synthetic attribution')
    await field(wrapper, 'decision-evidence').setValue('Synthetic deed of gift')
    await field(wrapper, 'decision-cohort').setValue('members')
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(mocks.patchDecisions).toHaveBeenCalledWith(22, 7, 11, { expected_revision: 4, deletes: [], upserts: [{ source_id: 'line:5', payload: {
      title: 'gift', evidence: 'Synthetic deed of gift', cohort: 'members',
      facts: { claim_exemption: false, income_treatment: 'separate_taxable_income', income_attribution_evidence: 'Synthetic attribution' } } }] })
    expect(wrapper.emitted('saved')).toHaveLength(1)
    // Pole, která schéma titulu nenabízí, se neposílají ani prázdná: server by prázdný řetězec četl jako uvedenou hodnotu.
    expect(savedPayload()).not.toHaveProperty('final_regime')
    expect(savedPayload()).not.toHaveProperty('final_method')
  })

  it('says which required field is missing next to the field and clears the message once the field changes', async () => {
    const wrapper = render()
    await flushPromises()
    const note = (name: string) => field(wrapper, name).element.closest('label')!.querySelector('[data-test="field-note-error"]')?.textContent ?? ''
    await field(wrapper, 'decision-save').trigger('click')
    expect(note('decision-title')).toBe('nonprofitTaxJ6.decisionNeedsTitle')
    expect(field(wrapper, 'decision-title').attributes('aria-invalid')).toBe('true')
    await field(wrapper, 'decision-title').setValue('membership')
    expect(note('decision-title')).toBe('')
    expect(field(wrapper, 'decision-title').attributes('aria-invalid')).toBeUndefined()
    await field(wrapper, 'decision-save').trigger('click')
    for (const name of ['decision-evidence', 'fact-qualifying_membership']) {
      expect(note(name), name).toBe('nonprofitTaxJ6.fieldRequired')
      expect(field(wrapper, name).attributes('aria-invalid'), name).toBe('true')
    }
    // Nepovinné pole hlášku nedostane.
    expect(field(wrapper, 'decision-cohort').attributes('aria-invalid')).toBeUndefined()
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
    await field(wrapper, 'decision-evidence').setValue('Synthetic evidence')
    expect(note('decision-evidence')).toBe('')
    await field(wrapper, 'fact-qualifying_membership').setValue('true')
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(mocks.patchDecisions).toHaveBeenCalledTimes(1)
    // Zaneprázdnění se uvolní dřív, než plocha po uložení editor zavře.
    expect(wrapper.emitted('busy')).toEqual([[true], [false]])
    expect(wrapper.emitted('saved')).toHaveLength(1)
  })

  it('does not send an answer whose condition no longer holds', async () => {
    const wrapper = render()
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('gift')
    await field(wrapper, 'fact-claim_exemption').setValue('true')
    await field(wrapper, 'fact-election_evidence').setValue('Synthetic election')
    await field(wrapper, 'fact-claim_exemption').setValue('false')
    await field(wrapper, 'fact-income_treatment').setValue('nonbusiness_activity')
    await field(wrapper, 'fact-income_attribution_evidence').setValue('Synthetic attribution')
    await field(wrapper, 'decision-evidence').setValue('E')
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(mocks.patchDecisions.mock.calls[0]![3].upserts[0].payload.facts).toEqual({
      claim_exemption: false, income_treatment: 'nonbusiness_activity', income_attribution_evidence: 'Synthetic attribution' })
  })

  it('drops stored facts that the new title no longer reads', async () => {
    const wrapper = render(sourceRow(), { title: 'gift', evidence: 'E', facts: { claim_exemption: true, qualifying_purpose: true, election_evidence: 'X' } })
    await flushPromises()
    expect((field(wrapper, 'fact-election_evidence').element as HTMLTextAreaElement).value).toBe('X')
    await field(wrapper, 'decision-title').setValue('membership')
    await field(wrapper, 'fact-qualifying_membership').setValue('true')
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(mocks.patchDecisions.mock.calls[0]![3].upserts[0].payload.facts).toEqual({ qualifying_membership: true })
    // Nevyplněné nepovinné pole se neposílá (prázdná volba ano/ne by se jinak uložila jako „ne“).
    expect(field(wrapper, 'fact-public_budget').exists()).toBe(true)
  })

  it('requires the legal basis and deductible part of a cost and fixes it at zero where the schema allows only zero', async () => {
    const wrapper = render(sourceRow({ kind: 'expense', amount_cents: -50000 }))
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('cost')
    await field(wrapper, 'decision-evidence').setValue('Invoice')
    await field(wrapper, 'decision-save').trigger('click')
    expect(field(wrapper, 'decision-legal-basis').attributes('aria-invalid')).toBe('true')
    expect(field(wrapper, 'decision-deductible').attributes('aria-invalid')).toBe('true')
    await field(wrapper, 'decision-title').setValue('excluded_cost')
    expect((field(wrapper, 'decision-deductible').element as HTMLInputElement).readOnly).toBe(true)
    await field(wrapper, 'decision-legal-basis').setValue('§ 25')
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(mocks.patchDecisions.mock.calls[0]![3].upserts[0].payload).toMatchObject({ title: 'excluded_cost', deductible_cents: 0, legal_basis: '§ 25' })
  })

  it('takes the decision branch from the server, not from the row kind', async () => {
    const wrapper = mount(J6DecisionEditor, { props: { supplierId: 22, periodId: 7, draft, schema, editable: true, busy: false, error: '',
      target: { source_id: 'line:5', payload: null, view: { row: sourceRow(), entry: null, activityKind: null, decisionKind: { decision_kind: 'expense' } } } } as never })
    await flushPromises()
    expect(field(wrapper, 'decision-title').findAll('option').map(option => option.attributes('value'))).toEqual(['', 'cost', 'excluded_cost'])
  })

  it('offers only the title fixed by the legal basis of an owner payment and none for an unsupported basis', async () => {
    const svj = { ...schema, svj_owner: { titles: ['svj_service_payment', 'svj_management_payment'], by_legal_basis: {},
      title_fields: { svj_service_payment: { facts: [], top: revenueTop } } } } as J6DecisionSchema
    const view = (fixed: string | null) => ({ row: sourceRow(), entry: null, activityKind: null, decisionKind: { decision_kind: 'svj_owner' as const, decision_title_fixed: fixed } })
    const wrapper = mount(J6DecisionEditor, { props: { supplierId: 22, periodId: 7, draft, schema: svj, editable: true, busy: false, error: '',
      target: { source_id: 'line:5', payload: null, view: view('svj_service_payment') } } as never })
    await flushPromises()
    expect((field(wrapper, 'decision-title').element as HTMLSelectElement).value).toBe('svj_service_payment')
    expect(field(wrapper, 'decision-title').attributes('disabled')).toBeDefined()
    expect(field(wrapper, 'decision-svj-unassessable').exists()).toBe(false)
    // Podklad bez přípustného titulu i titul, který postavení konceptu nepřipouští (spolek s platbou z modulu nemovitostí):
    // řádek nejde posoudit, editor to vysvětlí a uložení zakáže.
    const limited = { ...svj, svj_owner: { ...svj.svj_owner, titles: ['svj_service_payment'] } } as J6DecisionSchema
    for (const [fixed, schemaFor] of [[null, svj], ['svj_management_payment', limited], ['svj_service_payment', { ...schema, svj_owner: { titles: [], by_legal_basis: {}, title_fields: {} } }]] as const) {
      await wrapper.setProps({ schema: schemaFor, target: { source_id: 'line:5', payload: null, view: view(fixed) } } as never)
      await flushPromises()
      expect(field(wrapper, 'decision-svj-unassessable').text(), String(fixed)).toBe('nonprofitTaxJ6.decisionSvjUnassessable')
      expect(field(wrapper, 'decision-title').exists(), String(fixed)).toBe(false)
      expect(field(wrapper, 'decision-save').attributes('disabled'), String(fixed)).toBeDefined()
      await field(wrapper, 'decision-save').trigger('click')
      await flushPromises()
      expect(mocks.patchDecisions).not.toHaveBeenCalled()
    }
  })

  it('asks for the taxpayer posture when the draft has no schema yet', async () => {
    const wrapper = render(sourceRow(), null, { schema: null })
    await flushPromises()
    expect(field(wrapper, 'decision-schema-missing').exists()).toBe(true)
    expect(field(wrapper, 'decision-title').exists()).toBe(false)
    expect(field(wrapper, 'decision-save').attributes('disabled')).toBeDefined()
  })

  it('waits with saving until the activities are loaded, because they decide whether a price group is required', async () => {
    let resolve: (value: unknown) => void = () => {}
    mocks.activities.mockReset()
    mocks.activities.mockReturnValueOnce(new Promise(done => { resolve = done }))
    const wrapper = render()
    await flushPromises()
    expect(field(wrapper, 'decision-save').attributes('disabled')).toBeDefined()
    resolve({ rows: [], after: null })
    await flushPromises()
    expect(field(wrapper, 'decision-save').attributes('disabled')).toBeUndefined()
  })

  it('loads a row outside the loaded source page before allowing save', async () => {
    let resolve: (value: unknown) => void = () => {}
    mocks.draftSource.mockReturnValueOnce(new Promise(done => { resolve = done }))
    const wrapper = render(null, { title: 'membership', evidence: 'E', facts: { qualifying_membership: true } })
    await flushPromises()
    expect(mocks.draftSource).toHaveBeenCalledWith(22, 7, 11, null, 1, { source_id: 'line:5' })
    expect(field(wrapper, 'decision-save').attributes('disabled')).toBeDefined()
    resolve({ rows: [sourceRow()], after: null, entries: {}, activity_kinds: {}, decision_kinds: { 'line:5': { decision_kind: 'revenue' } } })
    await flushPromises()
    expect((field(wrapper, 'decision-title').element as HTMLSelectElement).value).toBe('membership')
    expect(field(wrapper, 'decision-save').attributes('disabled')).toBeUndefined()
  })
})

// Větve schématu zúčtování fondu, přijetí a úbytku fondu ve tvaru NonprofitTaxDecisionSchema::fields (úzký VPP, metoda pravidel).
const noCohort = { ...revenueTop, cohort: { ...revenueTop.cohort, allowed: false } }
const receiptRef = (required: boolean, requires?: Record<string, string>) =>
  ({ key: 'receipt', type: 'receipt' as const, required, control: 'receipt' as const, ...(requires ? { requires } : {}) })
// Výsledek ročního testu: nepovinný u neosvobozeného daru mimo majetek, povinný u storna daru na majetek.
const receiptRegime: J6DecisionFactField = { key: 'receipt.regime', type: 'enum', required: false, values: ['subject', 'out_of_scope'],
  when: [{ requires: { claim_exemption: false, asset_purpose: false }, required: false },
    { requires: { claim_exemption: false, asset_purpose: true, 'source.fund_release.prior_period_reversal': true }, required: true }] }
const fundSchema = {
  ...schema,
  fund_release: kindSchema(['other_taxable', 'gift'], {
    other_taxable: { top: noCohort, facts: [receiptRef(true, { 'source.fund_release.mode': 'manual' })] },
    gift: { top: noCohort, facts: [receiptRef(true), receiptRegime,
      { key: 'claim_exemption', type: 'boolean', required: true },
      { key: 'asset_purpose', type: 'boolean', required: true, requires: { claim_exemption: false } },
      { key: 'income_treatment', type: 'enum', required: false, requires: { claim_exemption: false, asset_purpose: true }, values: ['nonbusiness_activity', 'separate_taxable_income'] }] },
  }),
  receipt: kindSchema(['gift', 'not_income'], { gift, not_income: { top: noCohort, facts: [] } }),
  fund_decrease: kindSchema(['gift_given', 'gift_returned', 'other_use'], {
    gift_given: { top: noCohort, facts: [receiptRef(false)] },
    gift_returned: { top: noCohort, facts: [receiptRef(true)] },
    other_use: { top: noCohort, facts: [receiptRef(false)] },
  }),
} as J6DecisionSchema
// Ruční (doložená) metoda: konečný režim a způsob zdanění nabízí schéma podle větve řádku.
const regimes = { required: true, allowed: true, type: 'enum' as const, values: ['subject', 'exempt', 'out_of_scope'] }
const documented = (methods: string[]) => ({ ...noCohort, legal_basis: text, final_regime: regimes,
  final_method: { required: true, allowed: true, type: 'enum' as const, values: methods } })
const manualSchema = {
  ...fundSchema,
  fund_release: kindSchema(['other_taxable'], { other_taxable: { top: documented(['return', 'final_withholding', 'none']), facts: [
    receiptRef(true, { 'source.fund_release.mode': 'manual' }),
    { key: 'gross_interest_cents', type: 'cents', required: true, requires: { final_method: 'final_withholding' } },
    { key: 'withholding_cents', type: 'cents', required: true, requires: { final_method: 'final_withholding' } }] } }),
  receipt: kindSchema(['gift', 'not_income'], { gift: { top: documented(['none', 'unbooked_addition', 'deferred']), facts: [
    { key: 'claim_exemption', type: 'boolean', required: true },
    { key: 'election_evidence', type: 'text', required: true, requires: { claim_exemption: true } },
    { key: 'income_treatment', type: 'enum', required: true, requires: { claim_exemption: false, final_regime: 'out_of_scope' }, values: ['nonbusiness_activity'] }] },
  not_income: { top: { ...documented(['none']), final_regime: { ...regimes, values: ['out_of_scope'] } }, facts: [] } }),
} as J6DecisionSchema

const capitalRelease = () => sourceRow({ id: 'line:1', account_code: '648', fund_release: { mode: 'capital', capital_source_id: 5, event_id: 9,
  operation: 'release', receipt_line_id: 40, cost_line_id: 41 } } as Partial<J6SourceRow>)
const manualRelease = (reversal: boolean, id = 'line:1') => sourceRow({ id, account_code: '648',
  fund_release: { mode: 'manual', fund_line_id: 77, prior_period_reversal: reversal } } as Partial<J6SourceRow>)
type Kind = 'revenue' | 'fund_release' | 'expense' | 'receipt' | 'fund_decrease'
function renderKind(kind: Kind, row: J6SourceRow | null, payload: Record<string, unknown> | null = null, extra: Record<string, unknown> = {}, sourceId?: string) {
  return mount(J6DecisionEditor, { props: { supplierId: 22, periodId: 7, draft, schema: fundSchema, editable: true, busy: false, error: '',
    target: { source_id: sourceId ?? row?.id ?? 'line:81', payload, view: row ? { row, entry: null, activityKind: null, decisionKind: { decision_kind: kind } } : null },
    ...extra } as never, attachTo: document.body })
}
function candidate(line: number, extra: Record<string, unknown> = {}) {
  return { id: `line:${line}`, line_id: line, date: '2026-03-01', entry_id: 900 + line, document_no: `PD-${line}`, description: 'Synthetic gift',
    partner: null, account_id: 91, account_code: '911100', account_name: 'Fond darů', amount_cents: 50000, period_id: 6, fiscal_year: 2026,
    confirmed: true, decided_in_draft: false, needs_treatment_evidence: false, receipt_title: 'gift', receipt_claim_exemption: false,
    from_profit: false, remaining_cents: 40000, ...extra }
}
function receiptSelect(wrapper: ReturnType<typeof mount>) {
  return wrapper.getComponent(J6ReceiptPicker).getComponent(SearchableSelect)
}
async function chooseReceipt(wrapper: ReturnType<typeof mount>, line: number) {
  await wrapper.get('[data-test="receipt-line"] input').trigger('focus')
  const option = wrapper.findAll('[data-test="receipt-line"] [role=option]').find(item => item.text().startsWith(`PD-${line} `))
  expect(option, `PD-${line}`).toBeDefined()
  await option!.trigger('click')
}
const savedPayload = (call = 0) => mocks.patchDecisions.mock.calls[call]![3].upserts[0].payload
const options = (wrapper: ReturnType<typeof mount>, name: string) => wrapper.get(`[data-test="${name}"]`).findAll('option').map(option => option.attributes('value'))
const note = (wrapper: ReturnType<typeof mount>, name: string) => wrapper.get(`[data-test="${name}"]`).element.closest('label')!.querySelector('[data-test="field-note-error"]')?.textContent ?? ''

describe('J6DecisionEditor deductible part', () => {
  it.each([
    [10000, '37,25', 3725],
    [-10000, '-37.25', -3725],
    [10000, '0', 0],
  ])('saves signed deductible cents for expense %s from %s', async (amount, input, expected) => {
    const wrapper = renderKind('expense', sourceRow({ kind: 'expense', amount_cents: amount }))
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('cost')
    await field(wrapper, 'decision-legal-basis').setValue('§ 24')
    await field(wrapper, 'decision-evidence').setValue('Synthetic invoice')
    await field(wrapper, 'decision-deductible').setValue(input)
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(savedPayload()).toMatchObject({ title: 'cost', deductible_cents: expected })
  })

  it('identifies the deductible field for blank, malformed, excessive and wrong-sign amounts', async () => {
    const wrapper = renderKind('expense', sourceRow({ kind: 'expense', amount_cents: 10000 }))
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('cost')
    await field(wrapper, 'decision-legal-basis').setValue('§ 24')
    await field(wrapper, 'decision-evidence').setValue('Synthetic invoice')
    for (const [value, error] of [['', 'deductibleRequired'], ['3,123', 'deductibleInvalid'], ['101', 'deductibleRange'], ['-10', 'deductibleRange']] as const) {
      await field(wrapper, 'decision-deductible').setValue(value)
      await field(wrapper, 'decision-save').trigger('click')
      expect(note(wrapper, 'decision-deductible'), value).toBe(`nonprofitTaxJ6.${error}`)
      expect(field(wrapper, 'decision-deductible').attributes('aria-invalid'), value).toBe('true')
    }
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
  })

  it.each([[true, 'cost'], [false, 'excluded_cost']])('saves explicit zero for an expense with mandatory exclusion %s and title %s', async (excluded, title) => {
    const wrapper = renderKind('expense', sourceRow({ kind: 'expense', amount_cents: 10000, mandatory_non_deductible: excluded }))
    await flushPromises()
    await field(wrapper, 'decision-title').setValue(title)
    await field(wrapper, 'decision-legal-basis').setValue('§ 25')
    await field(wrapper, 'decision-evidence').setValue('Synthetic invoice')
    const input = field(wrapper, 'decision-deductible').element as HTMLInputElement
    expect([input.readOnly, input.value]).toEqual([true, '0.00'])
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(savedPayload().deductible_cents).toBe(0)
  })
})

describe('J6DecisionEditor fund rows', () => {
  beforeEach(() => {
    mocks.receiptCandidates.mockResolvedValue({ rows: [candidate(40), candidate(77)], after: null })
  })

  it('keeps the source check of the open row while the receipt choice is hidden by another title', async () => {
    mocks.receiptCandidates.mockResolvedValueOnce({ rows: [candidate(40)], after: null, source_check: 'chk-1' })
    const wrapper = renderKind('fund_release', capitalRelease())
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('gift')
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:1', 'gift', {}, null, null)
    await field(wrapper, 'decision-title').setValue('other_taxable')
    await flushPromises()
    expect(field(wrapper, 'receipt-line').exists()).toBe(false)
    await field(wrapper, 'decision-title').setValue('gift')
    await flushPromises()
    // Návrat výběru v témže otevření převezme ověření podkladů (server otisk nepočítá znovu).
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:1', 'gift', {}, null, 'chk-1')
    expect(wrapper.getComponent(J6ReceiptPicker).props('sourceCheck')?.token).toBe('chk-1')
    // Nový objekt konceptu se stejnou revizí (přenačtení plochy) ověření nezahodí.
    await wrapper.setProps({ draft: { ...draft } } as never)
    await flushPromises()
    expect(wrapper.getComponent(J6ReceiptPicker).props('sourceCheck')?.token).toBe('chk-1')
    // Nové otevření řádku (nový cíl editoru) token zahodí: další načtení výběru ověřuje znovu.
    await wrapper.setProps({ target: { source_id: 'line:1', payload: { title: 'gift', evidence: 'Synthetic release' },
      view: { row: capitalRelease(), entry: null, activityKind: null, decisionKind: { decision_kind: 'fund_release' } } } } as never)
    await flushPromises()
    expect(wrapper.getComponent(J6ReceiptPicker).props('sourceCheck')?.token).toBeNull()
    wrapper.unmount()
  })

  it('takes the source check of a first offer still loading when the receipt choice was hidden meanwhile', async () => {
    let answer: (value: unknown) => void = () => undefined
    mocks.receiptCandidates.mockReturnValueOnce(new Promise(resolve => { answer = resolve }))
      .mockResolvedValue({ rows: [candidate(40)], after: null })
    const wrapper = renderKind('fund_release', capitalRelease())
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('gift')
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('other_taxable')
    await flushPromises()
    expect(field(wrapper, 'receipt-line').exists()).toBe(false)
    answer({ rows: [candidate(40)], after: null, source_check: 'chk-1' })
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('gift')
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenCalledTimes(2)
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:1', 'gift', {}, null, 'chk-1')
    wrapper.unmount()
  })

  it('links a capital fund release to its receipt line from the fund module and locks it', async () => {
    const wrapper = renderKind('fund_release', capitalRelease())
    await flushPromises()
    expect(field(wrapper, 'receipt-hint').exists()).toBe(true)
    await field(wrapper, 'decision-title').setValue('gift')
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenCalledWith(22, 7, 11, 'line:1', 'gift', {}, null, null)
    expect(wrapper.text()).toContain('nonprofitTaxJ6.receiptLine')
    const line = receiptSelect(wrapper).props() as Record<string, unknown>
    expect([line['modelValue'], line['disabled']]).toEqual(['40', true])
    // Konečný režim zúčtování daru určí pravidla z přijetí; editor ho nenabízí.
    expect(field(wrapper, 'decision-final_method').exists()).toBe(false)
    await field(wrapper, 'fact-claim_exemption').setValue('true')
    await field(wrapper, 'decision-evidence').setValue('Synthetic release')
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(savedPayload()).toMatchObject({ title: 'gift', facts: { claim_exemption: true, receipt: { line_id: 40 } } })
  })

  it('requires the fund line of a manual release for another title and sends no receipt-year test result for it', async () => {
    const wrapper = renderKind('fund_release', manualRelease(true))
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('other_taxable')
    await field(wrapper, 'decision-evidence').setValue('Synthetic release')
    await flushPromises()
    expect(wrapper.text()).toContain('nonprofitTaxJ6.fundLine')
    expect(field(wrapper, 'receipt-regime').exists()).toBe(false)
    expect(field(wrapper, 'receipt-evidence').exists()).toBe(false)
    await field(wrapper, 'decision-save').trigger('click')
    expect(wrapper.text()).toContain('nonprofitTaxJ6.fieldRequired')
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
    await chooseReceipt(wrapper, 40)
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(savedPayload().facts).toEqual({ receipt: { line_id: 40 } })
  })

  it('asks for the receipt-year test of a gift release and for the reversed year when an asset gift release from an earlier year is reversed', async () => {
    const wrapper = renderKind('fund_release', manualRelease(true))
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('gift')
    await flushPromises()
    await chooseReceipt(wrapper, 40)
    // Bez odpovědí schéma výsledek testu nenabízí.
    expect(field(wrapper, 'receipt-regime').exists()).toBe(false)
    // Storno daru mimo majetek: výsledek testu dál za rok přijetí, nepovinný.
    await field(wrapper, 'fact-claim_exemption').setValue('false')
    await field(wrapper, 'fact-asset_purpose').setValue('false')
    expect(wrapper.text()).toMatch(/nonprofitTaxJ6\.receiptRegime(?!Unstated|Subject|OutOfScope)/)
    expect(wrapper.text()).not.toContain('nonprofitTaxJ6.reversedReleaseRegime')
    // Storno daru na majetek: pole i volba „zdaněno“ mluví o roce stornovaného zúčtování a „zdaněno“ se posílá výslovně.
    await field(wrapper, 'fact-asset_purpose').setValue('true')
    // Nabídka řádků přijetí posoudí fakta rozhodnutí stejně jako potvrzení.
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:1', 'gift', { asset_purpose: true, claim_exemption: false }, null, null)
    // Povinný výběr: zástupná volba bez hodnoty, kterou nejde vybrat.
    expect(wrapper.get('[data-test="receipt-regime"] option[disabled]').attributes('value')).toBe('')
    expect(options(wrapper, 'receipt-regime')).toEqual(['', 'subject', 'out_of_scope'])
    expect(wrapper.text()).toMatch(/nonprofitTaxJ6\.reversedReleaseRegime(?!Subject)/)
    expect(wrapper.text()).toContain('nonprofitTaxJ6.reversedReleaseRegimeSubject')
    expect(wrapper.text()).not.toMatch(/nonprofitTaxJ6\.receiptRegime(?!OutOfScope)/)
    await field(wrapper, 'receipt-evidence').setValue('Synthetic taxed in release year')
    await field(wrapper, 'decision-evidence').setValue('Synthetic release')
    // Povinný výsledek bez hodnoty: chyba u pole, nic se neuloží.
    await field(wrapper, 'decision-save').trigger('click')
    expect(note(wrapper, 'receipt-regime')).toBe('nonprofitTaxJ6.fieldRequired')
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
    await field(wrapper, 'receipt-regime').setValue('subject')
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(savedPayload().facts).toEqual({ claim_exemption: false, asset_purpose: true,
      receipt: { line_id: 40, treatment_evidence: 'Synthetic taxed in release year', regime: 'subject' } })
    // Osvobozený dar: výsledek testu se neuvádí a dříve zvolené „zdaněno“ se neodešle skrytě.
    await field(wrapper, 'fact-claim_exemption').setValue('true')
    expect(field(wrapper, 'receipt-regime').exists()).toBe(false)
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(savedPayload(1).facts).toEqual({ claim_exemption: true, receipt: { line_id: 40, treatment_evidence: 'Synthetic taxed in release year' } })
  })

  it('maps the receipt paths of a server rule error to the receipt fields of the editor', async () => {
    const wrapper = renderKind('fund_release', manualRelease(true))
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('gift')
    await flushPromises()
    await chooseReceipt(wrapper, 40)
    await field(wrapper, 'fact-claim_exemption').setValue('false')
    await field(wrapper, 'fact-asset_purpose').setValue('true')
    await flushPromises()
    await wrapper.setProps({ error: 'Synthetic regime error', errorField: { field: 'facts.receipt.regime', source_id: 'line:1' } } as never)
    await flushPromises()
    expect(field(wrapper, 'receipt-regime').attributes('aria-invalid')).toBe('true')
    expect(note(wrapper, 'receipt-regime')).toBe('Synthetic regime error')
    await wrapper.setProps({ error: 'Synthetic treatment error', errorField: { field: 'facts.receipt.treatment_evidence', source_id: 'line:1' } } as never)
    await flushPromises()
    expect(field(wrapper, 'receipt-evidence').attributes('aria-invalid')).toBe('true')
    expect(field(wrapper, 'receipt-regime').attributes('aria-invalid')).toBeUndefined()
    await wrapper.setProps({ error: 'Synthetic line error', errorField: { field: 'facts.receipt.line_id', source_id: 'line:1' } } as never)
    await flushPromises()
    expect(wrapper.text()).toContain('Synthetic line error')
    expect(field(wrapper, 'decision-error').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows the same server error at its field again after another save, even as the same error object', async () => {
    const wrapper = renderKind('fund_release', manualRelease(true))
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('gift')
    await flushPromises()
    await chooseReceipt(wrapper, 40)
    await field(wrapper, 'fact-claim_exemption').setValue('false')
    await field(wrapper, 'fact-asset_purpose').setValue('true')
    await flushPromises()
    const errorField = { field: 'facts.receipt.regime', source_id: 'line:1' }
    await wrapper.setProps({ error: 'Synthetic regime error', errorField } as never)
    await flushPromises()
    await field(wrapper, 'receipt-regime').setValue('subject')
    await flushPromises()
    expect(note(wrapper, 'receipt-regime')).not.toBe('Synthetic regime error')
    // Zaneprázdnění plochy bez uložení z editoru skrytou chybu nevrátí.
    await wrapper.setProps({ busy: true } as never)
    await wrapper.setProps({ busy: false } as never)
    await flushPromises()
    expect(note(wrapper, 'receipt-regime')).not.toBe('Synthetic regime error')
    // Uložení s novou hodnotou vrátí tutéž chybu (týž objekt): ukáže se znovu u pole.
    mocks.patchDecisions.mockRejectedValue({ response: { status: 422, data: { error: { code: 'invalid', message: 'Synthetic regime error' } } } })
    await field(wrapper, 'receipt-evidence').setValue('Synthetic taxed in release year')
    await field(wrapper, 'decision-evidence').setValue('Synthetic release')
    await flushPromises()
    await field(wrapper, 'decision-save').trigger('click')
    expect(mocks.patchDecisions).toHaveBeenCalledTimes(1)
    await wrapper.setProps({ busy: true } as never)
    await flushPromises()
    await wrapper.setProps({ busy: false } as never)
    await flushPromises()
    expect(note(wrapper, 'receipt-regime')).toBe('Synthetic regime error')
    wrapper.unmount()
  })

  it('keeps a server error hidden once its field disappears after another answer changes and comes back', async () => {
    const wrapper = renderKind('fund_release', manualRelease(true))
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('gift')
    await flushPromises()
    await chooseReceipt(wrapper, 40)
    await field(wrapper, 'fact-claim_exemption').setValue('false')
    await field(wrapper, 'fact-asset_purpose').setValue('true')
    await flushPromises()
    await wrapper.setProps({ error: 'Synthetic regime error', errorField: { field: 'facts.receipt.regime', source_id: 'line:1' } } as never)
    await flushPromises()
    expect(note(wrapper, 'receipt-regime')).toBe('Synthetic regime error')
    // Jiný titul pole roku přijetí skryje: chyba nepatří k ničemu, co uživatel vidí, ani do obecného boxu.
    await field(wrapper, 'decision-title').setValue('other_taxable')
    await flushPromises()
    expect(field(wrapper, 'receipt-regime').exists()).toBe(false)
    expect(field(wrapper, 'decision-error').exists()).toBe(false)
    await field(wrapper, 'decision-title').setValue('gift')
    await flushPromises()
    await field(wrapper, 'fact-claim_exemption').setValue('false')
    await field(wrapper, 'fact-asset_purpose').setValue('true')
    await flushPromises()
    expect(field(wrapper, 'receipt-regime').exists()).toBe(true)
    expect(field(wrapper, 'receipt-regime').attributes('aria-invalid')).toBeUndefined()
    expect(wrapper.text()).not.toContain('Synthetic regime error')
    wrapper.unmount()
  })

  it('blocks saving a receipt link the offer refused over stale draft sources and passes the restore request on', async () => {
    const wrapper = renderKind('fund_release', manualRelease(true), null, { canRestore: true })
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('gift')
    await flushPromises()
    await chooseReceipt(wrapper, 40)
    await field(wrapper, 'fact-claim_exemption').setValue('true')
    await field(wrapper, 'decision-evidence').setValue('Synthetic release')
    await flushPromises()
    expect(field(wrapper, 'decision-save').attributes('disabled')).toBeUndefined()
    const picker = wrapper.getComponent(J6ReceiptPicker)
    expect(picker.props('canRestore')).toBe(true)
    picker.vm.$emit('update:listing', 'stale')
    await flushPromises()
    expect(field(wrapper, 'decision-save').attributes('disabled')).toBeDefined()
    await field(wrapper, 'decision-save').trigger('click')
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
    picker.vm.$emit('restore')
    expect(wrapper.emitted('restore')).toHaveLength(1)
    wrapper.unmount()
  })

  it.each(['nonprofit_tax_draft_source_stale', 'nonprofit_tax_draft_rules_changed'])('does not repeat the receipt offer refused for restore (%s) in the general error box but keeps the box for the same code from elsewhere', async stale => {
    const wrapper = renderKind('fund_release', manualRelease(true), null, { canRestore: true })
    await flushPromises()
    mocks.receiptCandidates.mockResolvedValue({ rows: [candidate(40)], after: null })
    await field(wrapper, 'decision-title').setValue('gift')
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    // Stejný kód z jiné akce (náhled) při platné nabídce přijetí: obecný box zůstává.
    await wrapper.setProps({ error: 'Synthetic stale sources', errorCode: stale } as never)
    expect(field(wrapper, 'receipt-line').exists()).toBe(true)
    expect(field(wrapper, 'decision-error').text()).toBe('Synthetic stale sources')
    await wrapper.setProps({ error: '', errorCode: null } as never)
    mocks.receiptCandidates.mockRejectedValue({ response: { status: 409, data: { error: { code: stale, message: 'Synthetic stale sources' } } } })
    await field(wrapper, 'fact-claim_exemption').setValue('true')
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    expect(wrapper.emitted('failed')!.length).toBeGreaterThan(0)
    await wrapper.setProps({ error: 'Synthetic stale sources', errorCode: stale } as never)
    expect(field(wrapper, 'receipt-line-stale').exists()).toBe(true)
    expect(field(wrapper, 'decision-error').exists()).toBe(false)
    expect(wrapper.text().split('Synthetic stale sources').length - 1).toBe(0)
    // Jiná chyba při zastaralé nabídce se v obecném boxu ukáže.
    await wrapper.setProps({ error: 'Synthetic other error', errorCode: 'invalid_input' } as never)
    expect(field(wrapper, 'decision-error').text()).toBe('Synthetic other error')
    wrapper.unmount()
  })

  it('shows the receipt-year test only where the schema offers it and never sends a hidden one', async () => {
    const wrapper = renderKind('fund_release', manualRelease(false))
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('gift')
    await chooseReceipt(wrapper, 40)
    await field(wrapper, 'fact-claim_exemption').setValue('false')
    await field(wrapper, 'fact-asset_purpose').setValue('false')
    expect(options(wrapper, 'receipt-regime')).toEqual(['', 'subject', 'out_of_scope'])
    expect(wrapper.find('[data-test="receipt-regime"] option[disabled]').exists()).toBe(false)
    await field(wrapper, 'receipt-regime').setValue('out_of_scope')
    // Dar na majetek mimo storno: pravidla výsledek testu nečtou, pole zmizí a uložená volba se neodešle.
    await field(wrapper, 'fact-asset_purpose').setValue('true')
    expect(field(wrapper, 'receipt-regime').exists()).toBe(false)
    await field(wrapper, 'decision-evidence').setValue('Synthetic release')
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(savedPayload().facts).toEqual({ claim_exemption: false, asset_purpose: true, receipt: { line_id: 40 } })
  })

  it('reloads the receipt offer with the stated receipt-year test result and without it once cleared', async () => {
    const wrapper = renderKind('fund_release', manualRelease(false))
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('gift')
    await field(wrapper, 'fact-claim_exemption').setValue('false')
    await field(wrapper, 'fact-asset_purpose').setValue('false')
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:1', 'gift', { claim_exemption: false, asset_purpose: false }, null, null)
    await field(wrapper, 'receipt-regime').setValue('out_of_scope')
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    // Nabídka se načte znovu od začátku (bez kurzoru) s uvedeným výsledkem testu.
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:1', 'gift',
      { claim_exemption: false, asset_purpose: false, receipt_regime: 'out_of_scope' }, null, null)
    await field(wrapper, 'receipt-regime').setValue('')
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:1', 'gift', { claim_exemption: false, asset_purpose: false }, null, null)
  })

  it('labels the blank receipt-year test result as not stated instead of claiming the gift was taxed', async () => {
    const wrapper = renderKind('fund_release', manualRelease(false))
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('gift')
    await field(wrapper, 'fact-claim_exemption').setValue('false')
    await field(wrapper, 'fact-asset_purpose').setValue('false')
    const blank = wrapper.get('[data-test="receipt-regime"] option[value=""]')
    // Ve stejném posouzení prázdná volba znamená převzetí výsledku testu, ne „zdanitelný“.
    expect(blank.text()).toBe('nonprofitTaxJ6.receiptRegimeUnstated')
  })

  it('narrows the receipt lines only by the answers the schema still shows', async () => {
    const wrapper = renderKind('fund_release', manualRelease(false))
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('gift')
    await field(wrapper, 'fact-claim_exemption').setValue('false')
    await field(wrapper, 'fact-asset_purpose').setValue('true')
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:1', 'gift', { claim_exemption: false, asset_purpose: true }, null, null)
    // Osvobozený dar: účel majetku se skryje a nabídka ho už nedostane.
    await field(wrapper, 'fact-claim_exemption').setValue('true')
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:1', 'gift', { claim_exemption: true }, null, null)
    // Jiný titul volbu osvobození nečte: nabídka nedostane ani starou odpověď.
    await field(wrapper, 'decision-title').setValue('other_taxable')
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:1', 'other_taxable', {}, null, null)
  })

  it('requires the treatment evidence of a gift release whose receipt line has no confirmed treatment', async () => {
    mocks.receiptCandidates.mockResolvedValue({ rows: [candidate(40, { needs_treatment_evidence: true, confirmed: false }), candidate(77)], after: null })
    const wrapper = renderKind('fund_release', capitalRelease())
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('gift')
    await field(wrapper, 'fact-claim_exemption').setValue('true')
    await field(wrapper, 'decision-evidence').setValue('Synthetic release')
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    expect(field(wrapper, 'receipt-line-unconfirmed').exists()).toBe(true)
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(note(wrapper, 'receipt-evidence')).toBe('nonprofitTaxJ6.fieldRequired')
    expect(field(wrapper, 'receipt-evidence').attributes('aria-invalid')).toBe('true')
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
    await field(wrapper, 'receipt-evidence').setValue('Synthetic taxed in receipt year')
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(savedPayload().facts.receipt).toEqual({ line_id: 40, treatment_evidence: 'Synthetic taxed in receipt year' })
  })

  it('assesses a fund decrease with its own hint and a receipt reference required only for a returned gift', async () => {
    const wrapper = renderKind('fund_decrease', sourceRow({ id: 'line:45', account_code: '911', kind: 'fund_decrease' as J6SourceRow['kind'] }))
    await flushPromises()
    expect(field(wrapper, 'fund-decrease-hint').exists()).toBe(true)
    expect(field(wrapper, 'receipt-hint').exists()).toBe(false)
    await field(wrapper, 'decision-title').setValue('other_use')
    await field(wrapper, 'decision-evidence').setValue('Synthetic use')
    expect(wrapper.text()).toContain('nonprofitTaxJ6.receiptLine')
    // Režim úbytku určují pravidla; konečný režim ani způsob se neuvádí.
    expect(field(wrapper, 'decision-final_method').exists()).toBe(false)
    expect(field(wrapper, 'decision-final_regime').exists()).toBe(false)
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(savedPayload()).toMatchObject({ title: 'other_use' })
    expect(savedPayload().facts).toEqual({})
    await field(wrapper, 'decision-title').setValue('gift_returned')
    await field(wrapper, 'decision-save').trigger('click')
    expect(wrapper.text()).toContain('nonprofitTaxJ6.fieldRequired')
    expect(mocks.patchDecisions).toHaveBeenCalledTimes(1)
    await flushPromises()
    await chooseReceipt(wrapper, 40)
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(mocks.patchDecisions.mock.calls[1]![3].upserts[0]).toEqual({ source_id: 'line:45',
      payload: expect.objectContaining({ title: 'gift_returned', facts: { receipt: { line_id: 40 } } }) })
  })

  it('offers no receipt line for a fund receipt and the final methods of its schema branch', async () => {
    const receipt = sourceRow({ id: 'line:40', account_code: '911', kind: 'receipt' as J6SourceRow['kind'] })
    const wrapper = renderKind('receipt', receipt, null, { schema: manualSchema })
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('gift')
    expect(field(wrapper, 'receipt-line').exists()).toBe(false)
    expect(options(wrapper, 'decision-final_method')).toEqual(['', 'none', 'unbooked_addition', 'deferred'])
    const release = renderKind('fund_release', manualRelease(false), null, { schema: manualSchema })
    await flushPromises()
    await field(release, 'decision-title').setValue('other_taxable')
    expect(options(release, 'decision-final_method')).toEqual(['', 'return', 'final_withholding', 'none'])
  })

  it('sends no final regime or method for a fund decrease and a capital gift release, even when the stored decision had them blank', async () => {
    const decrease = renderKind('fund_decrease', sourceRow({ id: 'line:45', account_code: '911', kind: 'fund_decrease' as J6SourceRow['kind'] }),
      { title: 'other_use', evidence: 'Synthetic use', final_regime: '', final_method: '', facts: {} })
    await flushPromises()
    await field(decrease, 'decision-save').trigger('click')
    await flushPromises()
    expect(savedPayload()).toEqual({ title: 'other_use', evidence: 'Synthetic use', facts: {} })
    const release = renderKind('fund_release', capitalRelease(), { title: 'gift', evidence: 'Synthetic release', final_regime: '', final_method: '',
      facts: { claim_exemption: true, receipt: { line_id: 40 } } })
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    await field(release, 'decision-save').trigger('click')
    await flushPromises()
    expect(savedPayload(1)).not.toHaveProperty('final_regime')
    expect(savedPayload(1)).not.toHaveProperty('final_method')
  })

  it('fills the only allowed final regime of a stored decision whose regime was saved blank', async () => {
    const receipt = sourceRow({ id: 'line:40', account_code: '911', kind: 'receipt' as J6SourceRow['kind'] })
    const wrapper = renderKind('receipt', receipt, { title: 'not_income', evidence: 'Stored evidence', legal_basis: '§ 18', final_regime: '', final_method: 'none' },
      { schema: manualSchema })
    await flushPromises()
    expect((field(wrapper, 'decision-final_regime').element as HTMLSelectElement).value).toBe('out_of_scope')
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(savedPayload()).toMatchObject({ final_regime: 'out_of_scope', final_method: 'none' })
  })

  it('does not save a stored receipt line the offer no longer lists, because its evidence duty is unknown', async () => {
    mocks.receiptCandidates.mockResolvedValue({ rows: [candidate(77)], after: null })
    const payload = { title: 'gift', evidence: 'Stored evidence', facts: { claim_exemption: true, receipt: { line_id: 40 } } }
    const wrapper = renderKind('fund_release', manualRelease(false, 'line:81'), payload)
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    expect(field(wrapper, 'receipt-line-unlisted-hint').exists()).toBe(true)
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('nonprofitTaxJ6.receiptUnlisted')
    await chooseReceipt(wrapper, 77)
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(savedPayload().facts.receipt).toEqual({ line_id: 77 })
  })

  it('offers only the final methods the schema allows for the chosen final regime', async () => {
    const byRegime = { subject: ['return', 'final_withholding'], exempt: ['none'], out_of_scope: ['none'] }
    const top = documented(['return', 'final_withholding', 'none'])
    const pairSchema = { ...manualSchema, fund_release: kindSchema(['other_taxable'], { other_taxable: { facts: [receiptRef(true, { 'source.fund_release.mode': 'manual' })],
      top: { ...top, final_method: { ...top.final_method, values_by: { final_regime: byRegime } } } } }) } as J6DecisionSchema
    const wrapper = renderKind('fund_release', manualRelease(false), null, { schema: pairSchema })
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('other_taxable')
    await flushPromises()
    // Bez konečného režimu se způsob nenabízí.
    expect(options(wrapper, 'decision-final_method')).toEqual([''])
    await field(wrapper, 'decision-final_regime').setValue('subject')
    expect(options(wrapper, 'decision-final_method')).toEqual(['', 'return', 'final_withholding'])
    await field(wrapper, 'decision-final_method').setValue('return')
    // Osvobozený výnos má jediný způsob: doplní se sám a nejde změnit.
    await field(wrapper, 'decision-final_regime').setValue('exempt')
    const method = field(wrapper, 'decision-final_method').element as HTMLSelectElement
    expect([method.value, method.disabled]).toEqual(['none', true])
    // Způsob, který nový režim nepřipouští, se vyprázdní a chybí jako povinný.
    await field(wrapper, 'decision-final_regime').setValue('subject')
    expect((field(wrapper, 'decision-final_method').element as HTMLSelectElement).value).toBe('')
    await field(wrapper, 'decision-legal-basis').setValue('§ 18')
    await field(wrapper, 'decision-evidence').setValue('Synthetic release')
    await chooseReceipt(wrapper, 40)
    await field(wrapper, 'decision-save').trigger('click')
    expect(note(wrapper, 'decision-final_method')).toBe('nonprofitTaxJ6.fieldRequired')
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
    await field(wrapper, 'decision-final_regime').setValue('out_of_scope')
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(savedPayload()).toMatchObject({ final_regime: 'out_of_scope', final_method: 'none' })
  })

  it('restores a stored receipt reference with documented treatment and keeps other facts flat', async () => {
    const payload = { title: 'gift', evidence: 'Stored evidence',
      facts: { claim_exemption: false, asset_purpose: false, receipt: { line_id: 40, treatment_evidence: 'Synthetic taxed in receipt year', regime: 'out_of_scope' } } }
    const wrapper = renderKind('fund_release', manualRelease(false, 'line:81'), payload)
    await flushPromises()
    // Nabídka řádků přijetí se po naplnění formuláře načte znovu podle fakt; do té doby uložení čeká.
    expect(field(wrapper, 'decision-save').attributes('disabled')).toBeDefined()
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    expect((field(wrapper, 'receipt-evidence').element as HTMLTextAreaElement).value).toBe('Synthetic taxed in receipt year')
    expect((field(wrapper, 'receipt-regime').element as HTMLSelectElement).value).toBe('out_of_scope')
    expect((receiptSelect(wrapper).props() as Record<string, unknown>)['modelValue']).toBe('40')
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(mocks.patchDecisions.mock.calls[0]![3].upserts[0]).toEqual({ source_id: 'line:81', payload })
  })
})

describe('J6DecisionEditor row outside the loaded source page', () => {
  beforeEach(() => {
    mocks.receiptCandidates.mockResolvedValue({ rows: [candidate(40), candidate(77)], after: null })
  })
  const page = (rows: J6SourceRow[], after: string | null = null) => ({ rows, after, entries: {}, activity_kinds: {},
    decision_kinds: Object.fromEntries(rows.map(row => [row.id, { decision_kind: row.fund_release ? 'fund_release' : row.kind }])) })

  it('loads the source row of a decision and keeps its fund line for another title', async () => {
    const payload = { title: 'other_taxable', evidence: 'Stored evidence', facts: { receipt: { line_id: 77 } } }
    mocks.draftSource.mockResolvedValue(page([manualRelease(false, 'line:81')]))
    // Starší editor ukládal prázdný konečný režim a způsob; schéma titulu je nenabízí, takže se znovu neodešlou.
    const wrapper = renderKind('fund_release', null, { ...payload, final_regime: '', final_method: '' })
    await flushPromises()
    expect(mocks.draftSource).toHaveBeenCalledWith(22, 7, 11, null, 1, { source_id: 'line:81' })
    expect(mocks.receiptCandidates).toHaveBeenCalledWith(22, 7, 11, 'line:81', 'other_taxable', {}, null, null)
    expect(wrapper.text()).toContain('nonprofitTaxJ6.fundLine')
    expect((receiptSelect(wrapper).props() as Record<string, unknown>)['modelValue']).toBe('77')
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(mocks.patchDecisions.mock.calls[0]![3].upserts[0]).toEqual({ source_id: 'line:81', payload })
  })

  it('restores the stored deductible amount and checks its range against the loaded row', async () => {
    const payload = { title: 'cost', evidence: 'Stored evidence', legal_basis: '§ 24', deductible_cents: -150 }
    const expense = sourceRow({ id: 'line:81', kind: 'expense', amount_cents: -100 })
    mocks.draftSource.mockImplementation((_s: number, _p: number, _d: number, after: unknown) =>
      Promise.resolve(after === 'scan-on' ? page([expense]) : page([], 'scan-on')))
    const wrapper = renderKind('expense', null, payload)
    await flushPromises()
    // Prázdná stránka s kurzorem: hledání pokračuje, dokud řádek nenajde.
    expect(mocks.draftSource).toHaveBeenCalledWith(22, 7, 11, 'scan-on', 1, { source_id: 'line:81' })
    expect((field(wrapper, 'decision-deductible').element as HTMLInputElement).value).toBe('-1.50')
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
    expect(note(wrapper, 'decision-deductible')).toBe('nonprofitTaxJ6.deductibleRange')
  })

  it('keeps a server error at the receipt after the decision row is loaded and its fund module receipt preset', async () => {
    // Editor otevřený ze seznamu rozhodnutí (řádek mimo stránku): předvyplnění řádku přijetí po dočtení není úprava uživatele.
    mocks.draftSource.mockResolvedValue(page([capitalRelease()]))
    mocks.receiptCandidates.mockResolvedValue({ rows: [], after: null })
    const wrapper = renderKind('fund_release', null, { title: 'gift', evidence: 'Synthetic release', facts: { claim_exemption: false } },
      { error: 'Synthetic receipt error', errorField: { field: 'facts.receipt.line_id', source_id: 'line:1' } }, 'line:1')
    await flushPromises()
    expect((receiptSelect(wrapper).props() as Record<string, unknown>)['modelValue']).toBe('40')
    expect(wrapper.text()).toContain('Synthetic receipt error')
  })

  it('tells the decision row is missing from the draft source', async () => {
    mocks.draftSource.mockResolvedValue(page([]))
    const wrapper = renderKind('expense', null, { title: 'cost', evidence: 'Stored evidence', deductible_cents: -150 })
    await flushPromises()
    expect(field(wrapper, 'decision-source-missing').text()).toBe('nonprofitTaxJ6.decisionSourceMissing')
  })

  it('waits with saving until the row is loaded and keeps showing its stored fund line when the row is missing', async () => {
    const payload = { title: 'other_taxable', evidence: 'Stored evidence', facts: { receipt: { line_id: 77 } } }
    let finish: (value: unknown) => void = () => undefined
    mocks.draftSource.mockReturnValue(new Promise(resolve => { finish = resolve }))
    const wrapper = renderKind('fund_release', null, payload)
    await flushPromises()
    expect(field(wrapper, 'decision-source-loading').exists()).toBe(true)
    expect(field(wrapper, 'decision-save').attributes('disabled')).toBeDefined()
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
    finish(page([]))
    await flushPromises()
    expect(field(wrapper, 'decision-source-missing').exists()).toBe(true)
    expect(field(wrapper, 'receipt-line-stored').text()).toContain('nonprofitTaxJ6.source.lineLabel')
    // Bez řádku podkladu editor nepozná větev schématu: uložení zůstane zakázané, uložené rozhodnutí se nepřepíše.
    expect(field(wrapper, 'decision-save').attributes('disabled')).toBeDefined()
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
  })
})

// Kontrakt schématu kola 5: kohorta povinná podle doložených skupin činnosti (i u zúčtování fondu), nulová uznatelná část
// daná řádkem (`deductible_fixed_zero`) nebo zvoleným konečným režimem ruční metody (`zero_when`).
describe('J6DecisionEditor cohort and fixed zero from the schema', () => {
  const declaredCohort = { required: false, allowed: true, type: 'text' as const, control: 'cohort' as const, required_when_declared: true }
  const cohortSchema = { ...fundSchema, fund_release: kindSchema(['gift'], { gift: { top: { ...noCohort, cohort: declaredCohort },
    facts: [receiptRef(true), { key: 'claim_exemption', type: 'boolean', required: true }] } }) } as J6DecisionSchema
  const zeroWhen = { final_regime: ['exempt', 'out_of_scope'] }
  const zeroSchema = { ...fundSchema, expense: kindSchema(['cost'], { cost: { facts: [], top: { ...documented(['return']),
    deductible_cents: { required: true, allowed: true, type: 'cents' as const, zero_when: zeroWhen } } } }) } as J6DecisionSchema
  function mountWith(kindRef: Record<string, unknown>, row: J6SourceRow, schemaFor: J6DecisionSchema) {
    return mount(J6DecisionEditor, { props: { supplierId: 22, periodId: 7, draft, schema: schemaFor, editable: true, busy: false, error: '',
      target: { source_id: row.id, payload: null, view: { row, entry: null, activityKind: null, decisionKind: kindRef } } } as never, attachTo: document.body })
  }
  async function fillGiftRelease(wrapper: ReturnType<typeof mountWith>) {
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('gift')
    await field(wrapper, 'fact-claim_exemption').setValue('true')
    await field(wrapper, 'decision-evidence').setValue('Synthetic release')
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
  }

  it('requires a cohort of a fund release whose activity declares cohorts', async () => {
    mocks.receiptCandidates.mockResolvedValue({ rows: [candidate(40)], after: null })
    const wrapper = mountWith({ decision_kind: 'fund_release' }, capitalRelease(), cohortSchema)
    await fillGiftRelease(wrapper)
    const label = field(wrapper, 'decision-cohort').element.closest('label')!
    expect(label.querySelector('span')!.children.length, 'required mark').toBe(1)
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(note(wrapper, 'decision-cohort')).toBe('nonprofitTaxJ6.fieldRequired')
    expect(field(wrapper, 'decision-cohort').attributes('aria-invalid')).toBe('true')
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
    await field(wrapper, 'decision-cohort').setValue('members')
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(savedPayload()).toMatchObject({ title: 'gift', cohort: 'members' })
  })

  it('leaves out the cohort of a fund release whose activity declares none, even a stored one', async () => {
    mocks.activities.mockResolvedValue({ rows: [{ activity_kind_id: '77', payload: { evidence: 'x' }, record_hash: 'h' }], after: null })
    mocks.receiptCandidates.mockResolvedValue({ rows: [candidate(40)], after: null })
    const row = capitalRelease()
    const wrapper = mount(J6DecisionEditor, { props: { supplierId: 22, periodId: 7, draft, schema: cohortSchema, editable: true, busy: false, error: '',
      target: { source_id: row.id, payload: { title: 'gift', evidence: 'Synthetic release', cohort: 'retired', facts: { claim_exemption: true, receipt: { line_id: 40 } } },
        view: { row, entry: null, activityKind: null, decisionKind: { decision_kind: 'fund_release' } } } } as never, attachTo: document.body })
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(note(wrapper, 'decision-cohort')).toBe('')
    expect(savedPayload()).not.toHaveProperty('cohort')
  })

  it('locks the deductible part of an expense at zero when its row says so', async () => {
    const wrapper = mountWith({ decision_kind: 'expense', deductible_fixed_zero: true }, sourceRow({ kind: 'expense', amount_cents: 10000 }), fundSchema)
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('cost')
    await field(wrapper, 'decision-legal-basis').setValue('§ 18 odst. 2 písm. f)')
    await field(wrapper, 'decision-evidence').setValue('Synthetic owner payment')
    const input = field(wrapper, 'decision-deductible').element as HTMLInputElement
    expect([input.readOnly, input.value]).toEqual([true, '0.00'])
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(savedPayload().deductible_cents).toBe(0)
  })

  it.each([['exempt', true], ['out_of_scope', true], ['subject', false]])('locks the deductible part of a manual expense at zero for regime %s: %s', async (regime, zero) => {
    const wrapper = mountWith({ decision_kind: 'expense', deductible_fixed_zero: false }, sourceRow({ kind: 'expense', amount_cents: 10000 }), zeroSchema)
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('cost')
    await field(wrapper, 'decision-legal-basis').setValue('§ 24')
    await field(wrapper, 'decision-evidence').setValue('Synthetic invoice')
    await field(wrapper, 'decision-final_method').setValue('return')
    await field(wrapper, 'decision-deductible').setValue('37')
    await field(wrapper, 'decision-final_regime').setValue(regime)
    const input = field(wrapper, 'decision-deductible').element as HTMLInputElement
    expect([input.readOnly, input.value]).toEqual(zero ? [true, '0.00'] : [false, '37'])
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(savedPayload()).toMatchObject({ final_regime: regime, deductible_cents: zero ? 0 : 3700 })
  })
})

describe('J6DecisionEditor activities and final regime', () => {
  it('blocks saving after the activities fail to load and keeps the stored cohort once a retry succeeds', async () => {
    const activities = { rows: [{ activity_kind_id: '77', payload: { evidence: 'x', cohorts: { members: 'Member prices' } }, record_hash: 'h' }], after: null }
    mocks.activities.mockReset()
    mocks.activities.mockRejectedValueOnce(new Error('network')).mockResolvedValueOnce(activities)
    const wrapper = render(sourceRow(), { title: 'membership', evidence: 'Stored evidence', cohort: 'members', facts: { qualifying_membership: true } })
    await flushPromises()
    expect(wrapper.emitted('failed')).toHaveLength(1)
    expect(field(wrapper, 'decision-activities-failed').text()).toContain('nonprofitTaxJ6.decisionActivitiesFailed')
    // Bez činností nejde poznat povinnost skupiny: uložení by uloženou skupinu tiše vypustilo.
    expect(field(wrapper, 'decision-save').attributes('disabled')).toBeDefined()
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
    await field(wrapper, 'decision-activities-retry').trigger('click')
    await flushPromises()
    expect(field(wrapper, 'decision-activities-failed').exists()).toBe(false)
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(savedPayload()).toMatchObject({ title: 'membership', cohort: 'members' })
  })

  it('offers the final regime of a documented gift by the exemption choice, fills the only one and clears a disallowed one', async () => {
    const top = documented(['none', 'unbooked_addition', 'deferred'])
    const byMethod = { subject: ['unbooked_addition', 'deferred'], exempt: ['none'], out_of_scope: ['none'] }
    const giftSchema = { ...manualSchema, receipt: kindSchema(['gift'], { gift: { facts: [{ key: 'claim_exemption', type: 'boolean', required: true }],
      top: { ...top, final_regime: { ...top.final_regime, values_by: { claim_exemption: { true: ['exempt'], false: ['subject', 'out_of_scope'] } } },
        final_method: { ...top.final_method, values_by: { final_regime: byMethod } } } } }) } as J6DecisionSchema
    const receipt = sourceRow({ id: 'line:40', account_code: '911', kind: 'receipt' as J6SourceRow['kind'] })
    const wrapper = renderKind('receipt', receipt, null, { schema: giftSchema })
    await flushPromises()
    await field(wrapper, 'decision-title').setValue('gift')
    // Bez volby osvobození se konečný režim nenabízí.
    expect(options(wrapper, 'decision-final_regime')).toEqual([''])
    await field(wrapper, 'fact-claim_exemption').setValue('false')
    expect(options(wrapper, 'decision-final_regime')).toEqual(['', 'subject', 'out_of_scope'])
    await field(wrapper, 'decision-final_regime').setValue('subject')
    await field(wrapper, 'decision-final_method').setValue('deferred')
    // Osvobozený dar má jediný režim i způsob: doplní se samy a nejdou změnit.
    await field(wrapper, 'fact-claim_exemption').setValue('true')
    const regime = field(wrapper, 'decision-final_regime').element as HTMLSelectElement
    const method = field(wrapper, 'decision-final_method').element as HTMLSelectElement
    expect([regime.value, regime.disabled, method.value]).toEqual(['exempt', true, 'none'])
    // Režim, který volba bez osvobození nepřipouští, se vyprázdní a chybí jako povinný.
    await field(wrapper, 'fact-claim_exemption').setValue('false')
    expect([regime.value, method.value]).toEqual(['', ''])
    await field(wrapper, 'decision-legal-basis').setValue('§ 18')
    await field(wrapper, 'decision-evidence').setValue('Synthetic deed of gift')
    await field(wrapper, 'decision-save').trigger('click')
    expect(note(wrapper, 'decision-final_regime')).toBe('nonprofitTaxJ6.fieldRequired')
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
    await field(wrapper, 'fact-claim_exemption').setValue('true')
    await field(wrapper, 'decision-save').trigger('click')
    await flushPromises()
    expect(savedPayload()).toMatchObject({ final_regime: 'exempt', final_method: 'none', facts: { claim_exemption: true } })
  })
})
