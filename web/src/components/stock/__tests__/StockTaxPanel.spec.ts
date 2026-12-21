import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import StockTaxPanel from '../StockTaxPanel.vue'

const mocks = vi.hoisted(() => ({
  permittedToPost: true,
  documents: vi.fn(),
  document: vi.fn(),
  approve: vi.fn(),
  listAccounts: vi.fn(),
}))
vi.mock('@/api/stockTax', () => ({ stockTaxApi: mocks }))
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: mocks.listAccounts } }))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ isClientRole: false, canWrite: (key: string) => key !== 'accounting.journal.post' || mocks.permittedToPost }),
}))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 7 }) }))
vi.mock('@/composables/useDemoMode', () => ({ useDemoMode: () => ({ blockDemoMutation: () => false }) }))
vi.mock('vue-i18n', async (original) => ({
  ...await original<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key }),
}))

async function openAssessment() {
  const wrapper = mount(StockTaxPanel, {
    props: { initialDate: '2099-01-10' },
    global: {
      stubs: {
        LocalTabs: { template: '<div><slot /></div>' },
        RouterLink: true,
        DateInput: true,
        ChartAccountSelect: true,
        ConfirmDialog: true,
      },
    },
  })
  await flushPromises()
  await wrapper.findAll('button').find(button => button.text() === 'stock.tax.review')!.trigger('click')
  await flushPromises()
  return wrapper
}

describe('StockTaxPanel', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mocks.permittedToPost = true
    const document = { id: 8, purpose: 'shortage', doc_number: 'VY-1', doc_date: '2099-01-10', warehouse: 'Sklad' }
    mocks.documents.mockResolvedValue({ rows: [document], has_more: false })
    mocks.document.mockResolvedValue({
      ...document, accounting_revision: 3, status: 'posted', book_cost: '100.00', items: [], history: [], vat_candidates: [],
    })
    mocks.approve.mockResolvedValue({ id: 15 })
    mocks.listAccounts.mockResolvedValue([
      { id: 1, account_code: '549', account_type: 'expense', is_active: true, parent_id: null },
      { id: 2, account_code: '549.100', account_type: 'expense', is_active: true, parent_id: 1 },
      { id: 3, account_code: '549.200', account_type: 'expense', is_active: false, parent_id: 1 },
      { id: 4, account_code: '343.100', account_type: 'liability', is_active: true, parent_id: null },
    ])
  })

  it('nabídne platnou nákladovou analytiku a odešle jen výslovný výběr', async () => {
    const wrapper = await openAssessment()
    await wrapper.findAll('select').find(select => select.find('option[value="section77"]').exists())!.setValue('section77')
    const date = wrapper.findAllComponents({ name: 'DateInput' })
      .find(input => input.props('ariaLabel') === 'stock.tax.vat_on')!
    date.vm.$emit('update:modelValue', '2099-02-04')
    await flushPromises()
    expect(mocks.listAccounts).toHaveBeenLastCalledWith({ asOf: '2099-02-04', supplierId: 7 })
    const picker = wrapper.getComponent({ name: 'ChartAccountSelect' })
    expect(picker.props('accounts').map((account: { account_code: string }) => account.account_code)).toEqual(['549.100'])
    const form = wrapper.get('form.space-y-3')
    expect(form.get('button[type="submit"]').attributes('disabled')).toBeDefined()
    picker.vm.$emit('update:modelValue', '549.100')
    await flushPromises()
    expect(form.get('button[type="submit"]').attributes('disabled')).toBeUndefined()
    await form.trigger('submit')
    wrapper.getComponent({ name: 'ConfirmDialog' }).vm.$emit('confirm')
    await flushPromises()
    expect(mocks.approve).toHaveBeenCalledWith(7, 8, expect.objectContaining({
      vat_treatment: 'section77', vat_on: '2099-02-04', vat_expense_account: '549.100', accounting_revision: 3,
    }))
  })

  it('vyrovnání nenabízí uživateli bez práva účtovat', async () => {
    mocks.permittedToPost = false
    const wrapper = await openAssessment()
    expect(wrapper.find('option[value="section77"]').exists()).toBe(false)
    expect(wrapper.find('option[value="documented_loss"]').exists()).toBe(true)
    expect(mocks.listAccounts).not.toHaveBeenCalled()
  })
})
