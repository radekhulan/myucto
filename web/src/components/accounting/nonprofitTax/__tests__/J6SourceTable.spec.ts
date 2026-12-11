import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { J6SourceRow } from '@/api/nonprofitTaxJ6Types'
import J6SourceTable from '../J6SourceTable.vue'

const api = vi.hoisted(() => ({ draftSource: vi.fn(), assessmentSource: vi.fn() }))
const route = vi.hoisted(() => ({ query: {} as Record<string, string> }))
const router = vi.hoisted(() => ({ replace: vi.fn(() => Promise.resolve()) }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: api }))
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: () => Promise.resolve([
  { id: 41, account_code: '602', name: 'Tržby z prodeje služeb', is_active: true, is_synthetic: false },
]) } }))
vi.mock('@/api/dimensions', () => ({ dimensionsApi: { overview: () => Promise.resolve({ enabled: true, group: null,
  types: [{ id: 5, system_key: 'activity_kind' }], values: [{ id: 77, type_id: 5, code: 'TAB', name: 'Tábor', is_active: true }] }) } }))
vi.mock('vue-router', () => ({ useRoute: () => route, useRouter: () => router }))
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
  route.query = {}
  api.draftSource.mockResolvedValue(page())
  api.assessmentSource.mockResolvedValue(page())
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
    route.query = { period: '7', j6_kind: 'expense', j6_decided: 'no', j6_activity: 'x' }
    const w = render()
    await flushPromises()
    expect(api.draftSource).toHaveBeenCalledWith(1, 7, 11, null, 100, { kind: 'expense', decided: 'no' })
    await w.get('[data-test=source-filter-activity]').setValue('77')
    await flushPromises()
    expect(router.replace).toHaveBeenLastCalledWith({ query: { period: '7', j6_kind: 'expense', j6_decided: 'no', j6_activity: '77' } })
    expect(api.draftSource).toHaveBeenLastCalledWith(1, 7, 11, null, 100, { kind: 'expense', activity_kind_id: 77, decided: 'no' })
    await w.get('[data-test=source-filter-account]').setValue('602')
    await flushPromises()
    expect(api.draftSource).toHaveBeenLastCalledWith(1, 7, 11, null, 100, { account_id: 41, kind: 'expense', activity_kind_id: 77, decided: 'no' })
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

  it('reads the confirmed assessment through the workspace route without the decision filter or URL', async () => {
    route.query = { j6_kind: 'expense', j6_decided: 'yes' }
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
})
