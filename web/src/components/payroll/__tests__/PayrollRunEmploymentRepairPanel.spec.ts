import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import type { PayrollRun } from '@/api/payroll'
import PayrollRunEmploymentRepairPanel from '@/components/payroll/PayrollRunEmploymentRepairPanel.vue'

const mocks = vi.hoisted(() => ({
  repairRunEmployment: vi.fn(),
  runEmploymentRepair: vi.fn(),
  canWrite: vi.fn(() => true),
}))

vi.mock('@/api/payroll', () => ({ payrollApi: mocks }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: mocks.canWrite }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn() }) }))
vi.mock('vue-i18n', async importOriginal => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ t: (key: string) => key }),
}))

describe('PayrollRunEmploymentRepairPanel', () => {
  it('potvrdí důvod a odešle jen upravenou částku vztahu s jejími verzemi', async () => {
    const run = { id: 5, row_version: 7, employment_repair: null } as PayrollRun
    mocks.repairRunEmployment.mockResolvedValueOnce({
      run: { id: 5, row_version: 8 },
      repair: { employment_id: 23, inputs: [
        { id: 73, component_name: 'Syntetická odměna', amount_minor: 10_000, row_version: 4 },
        { id: 74, component_name: 'Syntetický doplatek', amount_minor: 20_000, row_version: 3 },
      ] },
    }).mockResolvedValueOnce({ run: { id: 5, row_version: 9 }, repair: null })
    const wrapper = mount(PayrollRunEmploymentRepairPanel, {
      props: { run, target: { employmentId: 23, label: 'Syntetická osoba' } },
      global: { stubs: { Drawer: { template: '<div><slot /></div>' } } },
    })

    await wrapper.get('[data-testid="payroll-run-repair-reason"]').setValue('Syntetický důvod')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(mocks.repairRunEmployment).toHaveBeenNthCalledWith(1, 5, 'release', {
      row_version: 7, employment_id: 23, reason: 'Syntetický důvod',
    })

    await wrapper.get('[data-testid="payroll-run-repair-amount-73"]').setValue('127,50')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(mocks.repairRunEmployment).toHaveBeenNthCalledWith(2, 5, 'recalculate', {
      row_version: 8,
      inputs: [{ id: 73, row_version: 4, amount_minor: 12_750 }],
    })
    expect(wrapper.emitted('changed')).toHaveLength(2)
    wrapper.unmount()
  })
})
