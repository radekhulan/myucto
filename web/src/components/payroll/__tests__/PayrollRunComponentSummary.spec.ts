import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import PayrollRunComponentSummary from '../PayrollRunComponentSummary.vue'

const mock = vi.hoisted(() => ({ load: vi.fn(), download: vi.fn() }))
vi.mock('@/api/payrollRunComponentSummary', () => ({ payrollRunComponentSummaryApi: mock }))
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ t: (key: string) => key }),
}))

describe('PayrollRunComponentSummary', () => {
  it('načte souhrn spočítané revize po otevření a stejný běh vyexportuje', async () => {
    mock.load.mockResolvedValue({
      has_result: true, run_id: 15, revision_id: 42, revision_no: 2, revision_status: 'calculated', period_start: '2026-06-01',
      items: [{ code: 'SYN_MZDA', name: 'Syntetická složka', employee_count: 2, input_count: 2, amount_minor: 42_000 }], total_minor: 42_000,
    })
    mock.download.mockResolvedValue(undefined)
    const wrapper = mount(PayrollRunComponentSummary, { props: { runId: 15, refreshKey: 3 }, global: { stubs: { Modal: { template: '<div><slot /></div>' } } } })
    expect(mock.load).not.toHaveBeenCalled()
    await wrapper.get('[data-testid="payroll-run-15-component-summary"]').trigger('click')
    await flushPromises()
    expect(mock.load).toHaveBeenLastCalledWith(15)
    expect(wrapper.get('[data-testid="run-component-summary-table"]').text()).toContain('Syntetická složka')
    await wrapper.get('[data-testid="run-component-summary-download"]').trigger('click')
    expect(mock.download).toHaveBeenCalledWith(15, 2)
    await wrapper.setProps({ refreshKey: 4 })
    await flushPromises()
    expect(mock.load).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })
})
