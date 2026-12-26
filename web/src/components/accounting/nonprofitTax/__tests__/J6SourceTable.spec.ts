import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { J6SourceRow } from '@/api/nonprofitTaxJ6Types'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import J6SourceTable from '../J6SourceTable.vue'

const api = vi.hoisted(() => ({ draftSource: vi.fn(), assessmentSource: vi.fn() }))
const state = vi.hoisted(() => ({ route: null as unknown as { name: string; query: Record<string, string> } }))
const accounts = vi.hoisted(() => ({ listAccounts: vi.fn() }))
const router = vi.hoisted(() => ({ replace: vi.fn(() => Promise.resolve()) }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: api }))
vi.mock('@/api/accounting', () => ({ accountingApi: accounts }))
/** SearchableSelect je generická komponenta: props('x') má v testu typ never, čte se proto přes objekt props(). */
function selectProps(component: { props: () => unknown }): Record<string, unknown> {
  return component.props() as Record<string, unknown>
}
const ACCOUNTS = [
  { id: 41, account_code: '602', name: 'Tržby z prodeje služeb', is_active: true, is_synthetic: false },
  { id: 42, account_code: '501', name: 'Spotřeba materiálu', is_active: true, is_synthetic: true },
  { id: 43, account_code: '911', name: 'Fondy', is_active: false, is_synthetic: false },
  { id: 44, account_code: '221', name: 'Bankovní účty', is_active: true, is_synthetic: false },
  { id: 45, account_code: '961', name: 'Počáteční účet rozvažný', is_active: true, is_synthetic: false },
]
vi.mock('@/api/dimensions', () => ({ dimensionsApi: { overview: () => Promise.resolve({ enabled: true, group: null,
  types: [{ id: 5, system_key: 'activity_kind' }], values: [{ id: 77, type_id: 5, code: 'TAB', name: 'Tábor', is_active: true }] }) } }))
vi.mock('vue-router', async () => {
  const { reactive } = await import('vue')
  state.route = reactive({ name: 'accounting-nonprofit-tax', query: {} as Record<string, string> })
  return { useRoute: () => state.route, useRouter: () => router }
})
vi.mock('vue-i18n', () => ({ useI18n: () => ({
  t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key,
  te: (key: string) => key.startsWith('nonprofitTax.regimes.') || key.startsWith('nonprofitTax.titles.'),
  locale: { value: 'cs' },
}) }))

const RouterLink = { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' }
function row(over: Partial<J6SourceRow> = {}): J6SourceRow {
  return { id: 'line:1', line_id: 1, entry_id: 2, line_no: 1, account_id: 41, account_code: '602', date: '2026-03-04', kind: 'revenue',
    amount_cents: 123456, activity: 'main', activity_kind_id: 77, tax_regime: 'subject', mandatory_non_deductible: false, neutral: false,
    axes: { activity_kind: { value_id: 77, code: 'TAB', name: 'Tábor' } }, provenance: {}, origin: { line_id: 1, type: 'journal', id: 2 },
    source_type: 'invoice', source_id: 9, allocation: null, module_facts: [], ...over }
}
function page(over: Record<string, unknown> = {}) {
  return { draft: {}, rows: [row()], findings: [], after: null,
    entries: { 2: { document_no: 'FV-2026-001', description: 'Synthetic camp fee', partner: 'Synthetic Parent', source_type: 'invoice', source_id: 9 } },
    activity_kinds: { 77: { code: 'TAB', name: 'Tábor' } }, decisions: [], ...over }
}
function render(props: Record<string, unknown> = { draftId: 11, editable: true }) {
  return mount(J6SourceTable, { props: { supplierId: 1, periodId: 7, ...props }, global: { stubs: { RouterLink } } })
}

beforeEach(() => {
  vi.resetAllMocks()
  router.replace.mockImplementation(() => Promise.resolve())
  state.route.query = {}
  api.draftSource.mockResolvedValue(page())
  api.assessmentSource.mockResolvedValue(page())
  accounts.listAccounts.mockResolvedValue(ACCOUNTS)
  state.route.name = 'accounting-nonprofit-tax'
})

describe('J6 source table', () => {
  it('shows the document, description, counterparty, activity type and amount in CZK instead of identifiers', async () => {
    const w = render()
    await flushPromises()
    const text = w.get('[data-test=source-row]').text()
    expect(text).toContain('FV-2026-001')
    expect(text).toContain('Synthetic camp fee')
    expect(text).toContain('Synthetic Parent')
    expect(text).toContain('TAB – Tábor')
    expect(text).toContain('nonprofitTaxJ6.source.kinds.revenue')
    expect(text).toContain('nonprofitTax.regimes.subject')
    expect(text).toMatch(/1\s?234,56\s?Kč/)
    expect(text).not.toContain('line:1')
    expect(w.get('[data-test=source-document-link]').attributes('data-to')).toBe(JSON.stringify({ name: 'invoice-detail', params: { id: 9 } }))
    expect(w.text()).toContain('nonprofitTaxJ6.source.liveContext')
  })

  it('names the activity type of a fund receipt without axes and marks an entry missing from the journal', async () => {
    api.draftSource.mockResolvedValue(page({ rows: [row({ kind: 'receipt', axes: [], activity: null, entry_id: 3 })] }))
    const w = render()
    await flushPromises()
    const text = w.get('[data-test=source-row]').text()
    expect(text).toContain('TAB – Tábor')
    expect(text).toContain('nonprofitTaxJ6.source.entryMissing')
    expect(w.get('[data-test=source-document-link]').attributes('data-to')).toBe(JSON.stringify({ name: 'accounting-journal', query: { entry_id: '3' } }))
  })

  it('shows the decision state of the line from the page decisions', async () => {
    api.draftSource.mockResolvedValue(page({ rows: [row(), row({ id: 'line:5', line_id: 5 })], decisions: { 'line:1': { title: 'business', evidence: 'x', final_regime: 'subject' } } }))
    const w = render()
    await flushPromises()
    const states = w.findAll('[data-test=source-decision]').map(item => item.text())
    expect(states).toEqual(['nonprofitTax.titles.business · nonprofitTax.regimes.subject', 'nonprofitTaxJ6.source.notDecided'])
  })

  it('takes the filter from the URL, sends it to the server and writes a changed filter back to the URL', async () => {
    state.route.query = { period: '7', j6_kind: 'expense', j6_decided: 'no', j6_activity: 'x' }
    const w = render()
    await flushPromises()
    expect(api.draftSource).toHaveBeenCalledWith(1, 7, 11, null, 100, { kind: 'expense', decided: 'no' })
    await w.get('[data-test=source-filter-activity]').setValue('77')
    await flushPromises()
    expect(router.replace).toHaveBeenLastCalledWith({ query: { period: '7', j6_kind: 'expense', j6_decided: 'no', j6_activity: '77' } })
    expect(api.draftSource).toHaveBeenLastCalledWith(1, 7, 11, null, 100, { kind: 'expense', activity_kind_id: 77, decided: 'no' })
    // Účet se vybírá v našeptávači (SearchableSelect): hledání podle čísla i názvu, pak klik na položku.
    const account = w.get('[data-test=source-filter-account] input')
    await account.trigger('focus')
    await account.setValue('602')
    const options = w.findAll('[data-test=source-filter-account] [role=option]')
    expect(options.map(option => option.text())).toHaveLength(1)
    await options[0]!.trigger('click')
    await flushPromises()
    expect(api.draftSource).toHaveBeenLastCalledWith(1, 7, 11, null, 100, { account_id: 41, kind: 'expense', activity_kind_id: 77, decided: 'no' })
    // Zrušení výběru účtu filtr účtu zruší.
    w.getComponent(SearchableSelect).vm.$emit('update:modelValue', null)
    await flushPromises()
    expect(api.draftSource).toHaveBeenLastCalledWith(1, 7, 11, null, 100, { kind: 'expense', activity_kind_id: 77, decided: 'no' })
  })

  it('takes the group filter of „Show rows“ from the URL, shows it as a chip and drops it with the chip', async () => {
    state.route.query = { j6_group: 'revenue|41|main||subject' }
    const w = render()
    await flushPromises()
    expect(api.draftSource).toHaveBeenCalledWith(1, 7, 11, null, 100, { group: 'revenue|41|main||subject' })
    expect(w.text()).toContain('nonprofitTaxJ6.groups.groupFilter')
    expect(w.text()).toContain('revenue · 602')
    // Skupiny téhož účtu s jiným daňovým režimem se v čipu liší.
    const chip = (w.getComponent({ name: 'FilterBar' }).props('chips') as { key: string; value: string }[]).find(item => item.key === 'group')
    expect(chip?.value).toBe('revenue · 602 · main · nonprofitTax.regimes.subject')
    // Další filtr skupinu zúží, filtr skupiny zůstane.
    await w.get('[data-test=source-filter-kind]').setValue('revenue')
    await flushPromises()
    expect(api.draftSource).toHaveBeenLastCalledWith(1, 7, 11, null, 100, { kind: 'revenue', group: 'revenue|41|main||subject' })
    w.getComponent({ name: 'FilterBar' }).vm.$emit('clear', 'group')
    await flushPromises()
    expect(api.draftSource).toHaveBeenLastCalledWith(1, 7, 11, null, 100, { kind: 'revenue' })
    // Neplatný tvar klíče z URL se nepoužije.
    state.route.query = { j6_group: 'revenue|0|main||' }
    render()
    await flushPromises()
    expect(api.draftSource).toHaveBeenLastCalledWith(1, 7, 11, null, 100, {})
  })

  it('continues an empty filtered page with the server cursor and restarts paging when the filter changes', async () => {
    api.draftSource.mockResolvedValueOnce(page({ rows: [], after: 'scan-1' })).mockResolvedValueOnce(page({ after: null }))
    const w = render()
    await flushPromises()
    expect(w.text()).toContain('nonprofitTaxJ6.source.continueSearch')
    await w.get('[data-test=source-next]').trigger('click')
    await flushPromises()
    expect(api.draftSource).toHaveBeenLastCalledWith(1, 7, 11, 'scan-1', 100, {})
    await w.get('[data-test=source-filter-kind]').setValue('revenue')
    await flushPromises()
    expect(api.draftSource).toHaveBeenLastCalledWith(1, 7, 11, null, 100, { kind: 'revenue' })
  })

  it('reloads the page being loaded, not the one shown before it', async () => {
    api.draftSource.mockResolvedValueOnce(page({ after: 'page-2' })).mockReturnValueOnce(new Promise(() => undefined)).mockResolvedValueOnce(page({ after: null }))
    const w = render()
    await flushPromises()
    await w.get('[data-test=source-next]').trigger('click')
    await (w.vm as unknown as { reload: () => Promise<void> }).reload()
    expect(api.draftSource.mock.calls.map(call => call[3])).toEqual([null, 'page-2', 'page-2'])
    expect(w.get('[data-test=source-previous]').attributes('disabled')).toBeUndefined()
  })

  it('reloads the shown page when the page being loaded failed', async () => {
    api.draftSource.mockResolvedValueOnce(page({ after: 'page-2' })).mockRejectedValueOnce(new Error('Synthetic')).mockResolvedValueOnce(page({ after: 'page-2' }))
    const w = render()
    await flushPromises()
    await w.get('[data-test=source-next]').trigger('click')
    await flushPromises()
    await (w.vm as unknown as { reload: () => Promise<void> }).reload()
    expect(api.draftSource.mock.calls.map(call => call[3])).toEqual([null, 'page-2', null])
  })

  it('keeps the page and the history when going back failed', async () => {
    api.draftSource.mockResolvedValueOnce(page({ after: 'page-2' })).mockResolvedValueOnce(page({ after: null })).mockRejectedValueOnce(new Error('Synthetic')).mockResolvedValue(page({ after: null }))
    const w = render()
    await flushPromises()
    await w.get('[data-test=source-next]').trigger('click')
    await flushPromises()
    await w.get('[data-test=source-previous]').trigger('click')
    await flushPromises()
    expect(w.get('[data-test=source-previous]').attributes('disabled')).toBeUndefined()
    await (w.vm as unknown as { reload: () => Promise<void> }).reload()
    await w.get('[data-test=source-previous]').trigger('click')
    await flushPromises()
    expect(api.draftSource.mock.calls.map(call => call[3])).toEqual([null, 'page-2', null, 'page-2', null])
    expect(w.get('[data-test=source-previous]').attributes('disabled')).toBeDefined()
  })

  it('reloads the first page of the new filter when its page being loaded failed', async () => {
    api.draftSource.mockResolvedValueOnce(page({ after: 'page-2' })).mockResolvedValueOnce(page({ after: 'page-3' })).mockRejectedValueOnce(new Error('Synthetic')).mockResolvedValueOnce(page({ after: null }))
    const w = render()
    await flushPromises()
    await w.get('[data-test=source-next]').trigger('click')
    await flushPromises()
    await w.get('[data-test=source-filter-kind]').setValue('revenue')
    await flushPromises()
    // Kurzory dřívějšího filtru by server odmítl.
    expect(['source-next', 'source-previous'].map(name => w.get(`[data-test=${name}]`).attributes('disabled') !== undefined)).toEqual([true, true])
    await (w.vm as unknown as { reload: () => Promise<void> }).reload()
    expect(api.draftSource).toHaveBeenLastCalledWith(1, 7, 11, null, 100, { kind: 'revenue' })
  })

  it('reads the confirmed assessment through the workspace route without the decision filter or URL', async () => {
    state.route.query = { j6_kind: 'expense', j6_decided: 'yes' }
    const w = render({ assessmentId: 13 })
    await flushPromises()
    expect(api.assessmentSource).toHaveBeenCalledWith(1, 7, 13, null, 100, {})
    expect(w.find('[data-test=source-filter-decided]').exists()).toBe(false)
    expect(w.findAll('button').some(button => button.text() === 'nonprofitTaxJ6.assess')).toBe(false)
    await w.get('[data-test=source-filter-kind]').setValue('revenue')
    await flushPromises()
    expect(router.replace).not.toHaveBeenCalled()
  })

  it('offers choosing only lines of the requested kind while picking', async () => {
    api.draftSource.mockResolvedValue(page({ rows: [row(), row({ id: 'line:5', line_id: 5, kind: 'expense' })] }))
    const w = render({ draftId: 11, editable: true, urlSync: false, pick: { label: 'cost', kind: 'expense' } })
    await flushPromises()
    const buttons = w.findAll('tr [data-test=source-pick-row]')
    expect(buttons.map(button => button.attributes('disabled') !== undefined)).toEqual([true, false])
    await buttons[1]!.trigger('click')
    expect((w.emitted('pick')![0]![0] as { row: J6SourceRow }).row.id).toBe('line:5')
  })

  it('offers accounts valid at the period end, including synthetic and since retired result and fund accounts', async () => {
    const w = render({ draftId: 11, editable: true, asOf: '2026-12-31' })
    await flushPromises()
    expect(accounts.listAccounts).toHaveBeenCalledWith({ asOf: '2026-12-31', supplierId: 1 })
    const options = (selectProps(w.getComponent(SearchableSelect))['options'] as { value: string }[]).map(option => option.value)
    expect(options).toEqual(['501', '602', '911'])
  })

  it('ignores query changes of another route while kept alive in the background', async () => {
    render()
    await flushPromises()
    api.draftSource.mockClear()
    state.route.name = 'invoice-detail'
    state.route.query = { j6_kind: 'expense' }
    await flushPromises()
    expect(api.draftSource).not.toHaveBeenCalled()
    state.route.name = 'accounting-nonprofit-tax'
    state.route.query = { j6_kind: 'revenue' }
    await flushPromises()
    expect(api.draftSource).toHaveBeenLastCalledWith(1, 7, 11, null, 100, { kind: 'revenue' })
  })

  it('shows the fund warnings on the mobile card as in the table', async () => {
    api.draftSource.mockResolvedValue(page({ rows: [row({ kind: 'expense', fund_release: { mode: 'capital', receipt_line_id: 9, receipt_carried: true } } as never)] }))
    const w = render()
    await flushPromises()
    expect(w.get('[data-test=source-card] [data-test=fund-release-carried]').text()).toBe('nonprofitTaxJ6.fundReleaseCarried')
  })

  it('starts picking on the kind of line the target accepts', async () => {
    render({ draftId: 11, editable: true, urlSync: false, pick: { label: 'cost', kind: 'expense' } })
    await flushPromises()
    expect(api.draftSource).toHaveBeenCalledWith(1, 7, 11, null, 100, { kind: 'expense' })
  })

  it('keeps the rows of the latest filter when an older page arrives late', async () => {
    let release: (value: unknown) => void = () => undefined
    api.draftSource.mockImplementationOnce(() => new Promise(resolve => { release = resolve }))
      .mockResolvedValueOnce(page({ rows: [row({ id: 'line:5', line_id: 5, kind: 'expense' })] }))
    const w = render()
    await flushPromises()
    await w.get('[data-test=source-filter-kind]').setValue('expense')
    await flushPromises()
    release(page())
    await flushPromises()
    expect(w.findAll('[data-test=source-row]')).toHaveLength(1)
    expect(w.get('[data-test=source-row]').text()).toContain('nonprofitTaxJ6.source.kinds.expense')
  })

  it('lists a finding of a line that is not on the page above the table, once, and keeps row findings on their rows', async () => {
    api.draftSource.mockResolvedValue(page({ findings: [{ line_id: 1, code: 'missing_activity' }, { line_id: 912, code: 'fund_entry_ambiguous' }] }))
    const w = render()
    await flushPromises()
    const block = w.get('[data-test=source-page-findings]')
    expect(block.findAll('li')).toHaveLength(1)
    expect(block.text()).toContain('nonprofitTax.findings.fund_entry_ambiguous')
    expect(block.text()).toContain('{"line":912}')
    expect(w.get('[data-test=source-row]').text()).toContain('nonprofitTax.findings.missing_activity')
  })
})
