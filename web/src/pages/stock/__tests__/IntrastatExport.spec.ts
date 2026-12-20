import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const m = vi.hoisted(() => ({
  preview: vi.fn(),
  exportCsv: vi.fn(),
  threshold: vi.fn(),
  success: vi.fn(),
}))

vi.mock('@/api/stock', () => ({
  stockApi: {
    previewIntrastat: m.preview,
    exportIntrastat: m.exportCsv,
    intrastatThreshold: m.threshold,
  },
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.success }) }))
vi.mock('@/api/errors', () => ({ apiErrorMessage: (_error: unknown, fallback: string) => fallback }))
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => (params ? `${key} ${JSON.stringify(params)}` : key) }),
}))

import IntrastatExport from '../IntrastatExport.vue'

const row = {
  row_number: 1,
  source_document: { id: 17, number: 'VYD-2026-001', date: '2026-08-05', line_id: 9, type: 'issue' },
  partner_name: 'Example GmbH',
  cn8_code: '27101981',
  country_of_origin: 'DE',
  partner_country: 'DE',
  partner_vat_id: 'DE123456789',
  description: 'Synthetic oil',
  quantity: '3.000',
  net_mass_kg: '12.000',
  supplementary_unit: 'PCE',
  supplementary_quantity: '3.000',
  invoiced_value: 25000,
  issues: [],
}

function response(errorCount = 0) {
  return {
    summary: { row_count: 1, error_count: errorCount, warning_count: 0, total_net_mass_kg: '12.000', total_invoiced_value: 25000 },
    rows: errorCount ? [{ ...row, issues: [{ severity: 'error', code: 'missing_cn8', message: 'Missing CN8' }] }] : [row],
    issues: errorCount ? [{ severity: 'error', code: 'missing_cn8', message: 'Missing CN8', row_number: 1 }] : [],
  }
}

function thresholdStatus(direction: 'arrival' | 'dispatch', over: Record<string, unknown> = {}) {
  return {
    year: 2027,
    direction,
    reporting_threshold_czk: 15000000,
    simplified_limit_czk: 30000000,
    source: 'NV č. 333/2021 Sb.',
    total_czk: 4000000,
    months: [],
    reached_month: null,
    obligation: 'none',
    obligation_from_month: null,
    previous_year: { year: 2026, total_czk: 0, reporting_threshold_czk: 15000000, reached_month: null },
    simplified: { possible: false, reasons: [], filing_period: null, full_reporting_from_month: null, excluded_goods: [] },
    incomplete_rows: 0,
    warnings: [],
    ...over,
  }
}

function deferred<T>() {
  let resolve!: (value: T) => void
  const promise = new Promise<T>((resolver) => {
    resolve = resolver
  })
  return { promise, resolve }
}

describe('Intrastat export', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.preview.mockResolvedValue(response())
    m.exportCsv.mockResolvedValue(undefined)
    m.threshold.mockResolvedValue({ year: 2026, arrival: thresholdStatus('arrival'), dispatch: thresholdStatus('dispatch') })
  })

  const mountPage = () => mount(IntrastatExport, {
    global: { stubs: { RouterLink: { template: '<a><slot /></a>' } } },
  })

  it('posílá společné parametry do náhledu i CSV exportu a nabízí InstatEvo', async () => {
    const wrapper = mountPage()
    await wrapper.get('[data-test="intrastat-period"]').setValue('2026-08')
    await wrapper.get('[data-test="intrastat-direction"]').setValue('arrival')
    await wrapper.get('[data-test="intrastat-statistical-code"]').setValue('50')

    await wrapper.findAll('button').find(button => button.text() === 'stock.intrastat.preview')!.trigger('click')
    await flushPromises()

    const expected = expect.objectContaining({
      period: '2026-08',
      direction: 'arrival',
      transaction_code: '11',
      transport_mode: '3',
      delivery_terms: 'K',
      record_type: 'ST',
      statistical_code: '50',
    })
    expect(m.preview).toHaveBeenCalledWith(expected)

    await wrapper.findAll('button').find(button => button.text() === 'stock.intrastat.download_csv')!.trigger('click')
    await flushPromises()
    expect(m.exportCsv).toHaveBeenCalledWith(expected)
    expect(m.success).toHaveBeenCalledWith('stock.intrastat.export_ready')

    const instatEvo = wrapper.get('a[href="https://instatevo.celnisprava.gov.cz/"]')
    expect(instatEvo.attributes('target')).toBe('_blank')
    expect(instatEvo.attributes('rel')).toContain('noopener')
  })

  it('při chybách v náhledu zablokuje stažení CSV', async () => {
    m.preview.mockResolvedValue(response(1))
    const wrapper = mountPage()
    await wrapper.findAll('button').find(button => button.text() === 'stock.intrastat.preview')!.trigger('click')
    await flushPromises()

    const download = wrapper.findAll('button').find(button => button.text() === 'stock.intrastat.download_csv')!
    expect(download.attributes('disabled')).toBeDefined()
    expect(wrapper.text()).toContain('Missing CN8')
    await download.trigger('click')
    expect(m.exportCsv).not.toHaveBeenCalled()
  })

  it('zahodí náhled, pokud se během jeho načítání změní parametry', async () => {
    const pending = deferred<ReturnType<typeof response>>()
    m.preview.mockReturnValueOnce(pending.promise)
    const wrapper = mountPage()

    await wrapper.findAll('button').find(button => button.text() === 'stock.intrastat.preview')!.trigger('click')
    await wrapper.get('[data-test="intrastat-direction"]').setValue('arrival')
    pending.resolve(response())
    await flushPromises()

    expect(wrapper.text()).not.toContain('VYD-2026-001')
    expect(wrapper.findAll('button').some(button => button.text() === 'stock.intrastat.download_csv')).toBe(false)
    expect(m.exportCsv).not.toHaveBeenCalled()
  })

  it('načte stav prahu pro rok zvoleného období a ukáže zjednodušené hlášení', async () => {
    m.threshold.mockResolvedValue({
      year: 2027,
      arrival: thresholdStatus('arrival'),
      dispatch: thresholdStatus('dispatch', {
        total_czk: 16000000,
        reached_month: 5,
        obligation: 'from_month',
        obligation_from_month: 5,
        simplified: { possible: true, reasons: [], filing_period: '2027-05', full_reporting_from_month: 10, excluded_goods: [] },
        warnings: [{ code: 'threshold_incomplete_rows', message: 'Synthetic warning' }],
      }),
    })
    const wrapper = mountPage()
    await wrapper.get('[data-test="intrastat-period"]').setValue('2027-06')
    await flushPromises()

    expect(m.threshold).toHaveBeenLastCalledWith(2027)
    const dispatch = wrapper.get('[data-test="intrastat-threshold-dispatch"]').text()
    expect(dispatch).toContain('stock.intrastat.threshold.status_from_month {"month":"05/2027"}')
    expect(dispatch).toContain('stock.intrastat.threshold.simplified_possible {"period":"2027-05"}')
    expect(dispatch).toContain('stock.intrastat.threshold.simplified_until {"month":"10/2027"}')
    expect(dispatch).toContain('Synthetic warning')
    expect(wrapper.get('[data-test="intrastat-threshold-arrival"]').text()).toContain('stock.intrastat.threshold.status_none')
    expect(wrapper.find('[data-test="intrastat-simplified-arrival"]').exists()).toBe(false)

    await wrapper.get('[data-test="intrastat-period"]').setValue('2027-07')
    await flushPromises()
    expect(m.threshold).toHaveBeenCalledTimes(2)
  })
})
