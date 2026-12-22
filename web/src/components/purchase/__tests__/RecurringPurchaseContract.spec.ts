import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { RecurringPurchaseContract as ContractResult } from '@/api/purchaseRecurringContracts'
import RecurringPurchaseContract from '../RecurringPurchaseContract.vue'

const mocks = vi.hoisted(() => ({ get: vi.fn(), exception: vi.fn() }))

vi.mock('@/api/purchaseRecurringContracts', () => ({ purchaseRecurringContractsApi: mocks }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 1 }) }))
vi.mock('@/composables/useDemoMode', () => ({ useDemoMode: () => ({ blockDemoMutation: () => false }) }))
vi.mock('@/composables/useFormat', () => ({
  formatDate: (value: string) => value, formatMoney: (value: number) => value,
  formatDateTime: (value: string) => value, formatUtcDateTime: (value: string) => value,
}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

const policy = {
  id: 8, revision: 1, active: true, name: 'Služby', contract_reference: 'SVC-42', period_unit: 'month' as const,
  valid_from: '2026-01-01', valid_to: null, amount_min: null, amount_max: null, period_limit: '100.00',
  prevent_duplicates: true, expected_account: '1000000005/0100',
}
const review: ContractResult = {
  currency: 'CZK', issue_date: '2026-12-01', invoice_status: 'draft', current_account: '1000000006/0100', can_manage: false,
  policies: [policy], selected_policy: policy, assignment: {
    policy_id: 8, period_start: '2026-12-01', exception_reason: null, exception_at: null,
  },
  check: {
    period_start: '2026-12-01', period_end_exclusive: '2027-01-01', invoice_amount: 80, period_total: 160, document_count: 2,
    issues: ['period_limit_exceeded', 'account_changed'], possible_duplicates: [], status: 'review', fingerprint: 'a'.repeat(64), exception_active: false,
  },
  history: [],
}

describe('Smluvní kontrola výdajů', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mocks.get.mockResolvedValue(structuredClone(review))
  })

  it('zobrazí nález bez možnosti změny pro uživatele s právem čtení', async () => {
    const wrapper = mount(RecurringPurchaseContract, { props: { invoiceId: 21 } })
    await wrapper.get('button').trigger('click')
    await flushPromises()
    expect(mocks.get).toHaveBeenCalledWith(21)
    expect(wrapper.text()).toContain('flow_contract.issue_period_limit_exceeded')
    expect(wrapper.text()).toContain('flow_contract.issue_account_changed')
    expect(wrapper.text()).not.toContain('flow_contract.exception')
    expect(wrapper.find('fieldset').exists()).toBe(false)
  })

  it('výjimku odešle s důvodem a s otiskem aktuální kontroly', async () => {
    mocks.get.mockResolvedValue({ ...structuredClone(review), can_manage: true })
    mocks.exception.mockResolvedValue({ ...structuredClone(review), can_manage: true })
    const wrapper = mount(RecurringPurchaseContract, { props: { invoiceId: 21 } })
    await wrapper.get('button').trigger('click')
    await flushPromises()
    const exception = wrapper.findAll('button').find(button => button.text() === 'flow_contract.exception')
    expect(exception).toBeDefined()
    await exception?.trigger('click')
    await wrapper.get('form').trigger('submit')
    expect(mocks.exception).not.toHaveBeenCalled()
    await wrapper.get('textarea').setValue('Příloha potvrzuje mimořádný tarif.')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(mocks.exception).toHaveBeenCalledWith(21, 'a'.repeat(64), 'Příloha potvrzuje mimořádný tarif.')
  })
})
