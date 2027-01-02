import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import J6BulkClassification from '../J6BulkClassification.vue'

const api = vi.hoisted(() => ({ classificationPreview: vi.fn(), classificationApply: vi.fn() }))
const dims = vi.hoisted(() => ({ overview: vi.fn(), createValue: vi.fn() }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: api }))
vi.mock('@/api/dimensions', () => ({ dimensionsApi: dims }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key, locale: { value: 'cs' } }) }))

const RouterLink = { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' }
const ClientSearchSelect = { props: ['modelValue'], template: '<div />' }
const type = (id: number, key: string) => ({ id, system_key: key, supplier_id: 1, supplier_group_id: null, level: 'company', code: key, name: key, kind: 'custom', is_active: true, show_on_documents: true, sort_order: 0 })
const value = (id: number, typeId: number, name: string, semantic: string | null = null) => ({ id, type_id: typeId, semantic_key: semantic, name, code: name, is_active: true })
const overview = (kinds = true) => ({ enabled: true, group: null, types: [type(2, 'activity'), type(3, 'activity_kind'), type(4, 'tax_regime')],
  values: [value(10, 2, 'Main', 'main'), value(11, 2, 'Economic', 'economic'), value(20, 4, 'Subject', 'subject'), ...(kinds ? [value(30, 3, 'Culture')] : [])] })
const counts = { set: 3, replace: 0, document: 1, from_rule: 0, derived: 0, kept: 0 }
const preview = (over: Record<string, unknown> = {}) => ({ line_count: 3, assignment_count: 7, untouched_lines: 0,
  by_axis: { activity: counts, activity_kind: counts, tax_regime: counts }, accounts: [{ account_code: '602', line_count: 3, amount_cents: 30000 }],
  plan_hash: 'a'.repeat(64), blocked: null, rules_available: false, ...over })

function render(account: string | null = '602') {
  return mount(J6BulkClassification, { props: { supplierId: 1, periodId: 7, account }, global: { stubs: { RouterLink, ClientSearchSelect } } })
}

beforeEach(() => {
  vi.resetAllMocks()
  dims.overview.mockResolvedValue(overview())
  api.classificationPreview.mockResolvedValue(preview())
  api.classificationApply.mockResolvedValue({ batch_id: 5, line_count: 3, changed_lines: 3, documented_assignments: 1, skipped_entries: 0, skipped_lines: 0, skipped: [] })
})

describe('J6 bulk classification', () => {
  it('previews the filter with chosen values and applies only after reason and explicit confirmation', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-test=bulk-value-activity_kind]').setValue('30')
    await w.get('[data-test=bulk-value-tax_regime]').setValue('20')
    await w.get('[data-test=bulk-source-invoice]').setValue(true)
    await w.get('[data-test=bulk-preview]').trigger('click')
    await flushPromises()
    expect(api.classificationPreview).toHaveBeenCalledWith(1, 7, {
      filter: { accounts: ['602'], source_types: ['invoice'], partner_id: null, date_from: null, date_to: null },
      values: { activity: null, activity_kind: 30, tax_regime: 20 }, apply_rules: true, mode: 'values', suggest_regime: true, keep_existing: true,
    })
    expect(w.get('[data-test=bulk-preview-total]').text()).toContain('"lines":3')
    const apply = w.get('[data-test=bulk-apply]')
    expect(apply.attributes('disabled')).toBeDefined()
    await w.get('[data-test=bulk-reason]').setValue('Synthetic reason')
    expect(w.get('[data-test=bulk-apply]').attributes('disabled')).toBeDefined()
    await w.get('[data-test=bulk-confirm]').setValue(true)
    await w.get('[data-test=bulk-apply]').trigger('click')
    await flushPromises()
    expect(api.classificationApply).toHaveBeenCalledWith(1, 7, expect.objectContaining({ plan_hash: 'a'.repeat(64), reason: 'Synthetic reason', confirm: true,
      values: { activity: null, activity_kind: 30, tax_regime: 20 } }))
    expect(w.get('[data-test=bulk-result]').text()).toContain('"changed":3')
    expect(w.emitted('applied')).toHaveLength(1)
  })

  it('maps the activity kind from a cost centre and creates only the kinds that are missing', async () => {
    const base = overview()
    dims.overview.mockResolvedValue({ ...base, types: [...base.types, { ...type(9, ''), system_key: null, name: 'Cost centre' }],
      values: [...base.values, value(90, 9, 'culture'), value(91, 9, 'Camp')] })
    dims.createValue.mockResolvedValue(value(31, 3, 'Camp'))
    const w = render()
    await flushPromises()
    await w.get('[data-test=bulk-kind-type]').setValue('9')
    await w.get('[data-test=bulk-kind-from-create]').trigger('click')
    await flushPromises()
    expect(dims.createValue).toHaveBeenCalledTimes(1)
    expect(dims.createValue).toHaveBeenCalledWith(3, { code: 'Camp', name: 'Camp' })
    expect(w.find('[data-test=bulk-kind-from-create]').exists()).toBe(false)
    await w.get('[data-test=bulk-preview]').trigger('click')
    await flushPromises()
    expect(api.classificationPreview).toHaveBeenCalledWith(1, 7, expect.objectContaining({ kind_from: { 90: 30, 91: 31 }, suggest_regime: true, keep_existing: true }))
  })

  it('explains a preview that would not complete any line', async () => {
    api.classificationPreview.mockResolvedValue(preview({ line_count: 0, untouched_lines: 2 }))
    const w = render()
    await flushPromises()
    await w.get('[data-test=bulk-value-activity_kind]').setValue('30')
    expect(w.find('[data-test=bulk-nothing]').exists()).toBe(false)
    await w.get('[data-test=bulk-preview]').trigger('click')
    await flushPromises()
    expect(w.get('[data-test=bulk-nothing]').text()).toBe('nonprofitTaxJ6.bulk.nothing')
    expect(w.find('[data-test=bulk-apply]').exists()).toBe(false)
  })

  it('cannot be closed while the decision is being written', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-test=bulk-value-tax_regime]').setValue('20')
    await w.get('[data-test=bulk-preview]').trigger('click')
    await flushPromises()
    await w.get('[data-test=bulk-reason]').setValue('Synthetic reason')
    await w.get('[data-test=bulk-confirm]').setValue(true)
    let refuse!: (value: unknown) => void
    api.classificationApply.mockImplementationOnce(() => new Promise((_, reject) => { refuse = reject }))
    await w.get('[data-test=bulk-apply]').trigger('click')
    expect(w.get('[data-test=bulk-close]').attributes('disabled')).toBeDefined()
    expect(w.emitted('running')).toEqual([[true]])
    refuse(new Error('timeout'))
    await flushPromises()
    expect(w.get('[data-test=bulk-close]').attributes('disabled')).toBeUndefined()
    expect(w.emitted('running')).toEqual([[true], [false]])
  })

  it.each([[undefined, 1], [504, 1], [409, 0]] as const)('reports an unknown result of the write (status %s)', async (status, count) => {
    api.classificationApply.mockRejectedValue(status ? { response: { status, data: {} } } : new Error('Network Error'))
    const w = render()
    await flushPromises()
    await w.get('[data-test=bulk-value-tax_regime]').setValue('20')
    await w.get('[data-test=bulk-preview]').trigger('click')
    await flushPromises()
    await w.get('[data-test=bulk-reason]').setValue('Synthetic reason')
    await w.get('[data-test=bulk-confirm]').setValue(true)
    await w.get('[data-test=bulk-apply]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test=bulk-error]').exists()).toBe(true)
    expect(w.emitted('uncertain') ?? []).toHaveLength(count)
    expect(w.emitted('applied')).toBeUndefined()
  })

  it('marks the preview stale when the filter changes and does not offer applying it', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-test=bulk-preview]').trigger('click')
    await flushPromises()
    await w.get('[data-test=bulk-accounts]').setValue('518')
    expect(w.find('[data-test=bulk-preview-stale]').exists()).toBe(true)
    expect(w.find('[data-test=bulk-apply]').exists()).toBe(false)
  })

  it('shows why a closed period blocks the decision and links to the closing', async () => {
    api.classificationPreview.mockResolvedValue(preview({ blocked: { code: 'period_not_open', message: 'Synthetic closed' } }))
    const w = render()
    await flushPromises()
    await w.get('[data-test=bulk-preview]').trigger('click')
    await flushPromises()
    expect(w.get('[data-test=bulk-blocked]').text()).toContain('Synthetic closed')
    expect(w.get('[data-test=bulk-blocked] a').attributes('data-to')).toContain('accounting-period-closing')
    expect(w.find('[data-test=bulk-apply]').exists()).toBe(false)
  })

  it('offers creating the first activity kind when the company has none', async () => {
    dims.overview.mockResolvedValue(overview(false))
    dims.createValue.mockResolvedValue(value(31, 3, 'New kind'))
    const w = render(null)
    await flushPromises()
    expect(w.find('[data-test=bulk-kind-missing]').exists()).toBe(true)
    await w.get('[data-test=bulk-kind-code]').setValue('NEW')
    await w.get('[data-test=bulk-kind-name]').setValue('New kind')
    await w.get('[data-test=bulk-kind-create]').trigger('click')
    await flushPromises()
    expect(dims.createValue).toHaveBeenCalledWith(3, { code: 'NEW', name: 'New kind' })
    expect((w.get('[data-test=bulk-value-activity_kind]').element as HTMLSelectElement).value).toBe('31')
    expect(w.find('[data-test=bulk-kind-missing]').exists()).toBe(false)
  })

  it('lists skipped entries with a link to fix them', async () => {
    api.classificationApply.mockResolvedValue({ batch_id: 6, line_count: 3, changed_lines: 2, documented_assignments: 0, skipped_entries: 1, skipped_lines: 1,
      skipped: [{ entry_id: 99, lines: 1, code: 'dimension_required', message: 'Synthetic required' }] })
    const w = render()
    await flushPromises()
    await w.get('[data-test=bulk-value-activity_kind]').setValue('30')
    await w.get('[data-test=bulk-preview]').trigger('click')
    await flushPromises()
    await w.get('[data-test=bulk-reason]').setValue('x')
    await w.get('[data-test=bulk-confirm]').setValue(true)
    await w.get('[data-test=bulk-apply]').trigger('click')
    await flushPromises()
    expect(w.get('[data-test=bulk-skipped]').text()).toContain('"lines":1')
    expect(w.get('[data-test=bulk-result]').text()).toContain('Synthetic required')
  })

  it('derive mode sends only the mode, hides chosen values and shows derived counts', async () => {
    api.classificationPreview.mockResolvedValue(preview({ by_axis: { activity: { ...counts, derived: 3 }, activity_kind: counts, tax_regime: counts } }))
    const w = render(null)
    await flushPromises()
    await w.get('[data-test=bulk-mode-derive]').trigger('click')
    expect(w.get('[data-test=bulk-mode-derive]').attributes('aria-selected')).toBe('true')
    expect(w.find('[data-test=bulk-value-activity]').exists()).toBe(false)
    expect(w.get('[data-test=bulk-derive-help] a').attributes('data-to')).toContain('company-dimensions')
    await w.get('[data-test=bulk-preview]').trigger('click')
    await flushPromises()
    expect(api.classificationPreview).toHaveBeenCalledWith(1, 7, expect.objectContaining({ values: {}, apply_rules: false, mode: 'derive' }))
    const cells = w.get('[data-test=bulk-axis-activity]').findAll('td').map(td => td.text())
    expect(cells).toEqual(['nonprofitTaxJ6.bulk.axis.activity', '3', '0', '1', '0', '3', '0'])
  })
  it('sends typed dates in the application format and stops on a date that does not exist', async () => {
    const w = mount(J6BulkClassification, { props: { supplierId: 1, periodId: 7, account: '602' }, global: { stubs: { RouterLink, ClientSearchSelect } }, attachTo: document.body })
    await flushPromises()
    // Bez společného stylu pole nemělo rámeček a vypadalo jako text.
    for (const field of ['bulk-accounts', 'bulk-date-from', 'bulk-value-activity']) expect(w.get(`[data-test=${field}]`).classes(), field).toContain('border')
    const from = w.get('[data-test=bulk-date-from]')
    await from.setValue('01.02.2026'); await w.get('[data-test=bulk-date-to]').setValue('28.02.2026')
    await w.get('[data-test=bulk-preview]').trigger('click'); await flushPromises()
    expect(api.classificationPreview.mock.calls[0]![2].filter).toMatchObject({ date_from: '2026-02-01', date_to: '2026-02-28' })
    await from.setValue('31.02.2026')
    await w.get('[data-test=bulk-preview]').trigger('click'); await flushPromises()
    expect(api.classificationPreview).toHaveBeenCalledTimes(1)
    w.unmount()
  })
})
