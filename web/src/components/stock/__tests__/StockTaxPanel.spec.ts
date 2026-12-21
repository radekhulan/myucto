import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import StockTaxPanel from '../StockTaxPanel.vue'

const mocks = vi.hoisted(() => ({
  permittedToPost: true,
  taxSection: undefined as string | undefined,
  documents: vi.fn(),
  document: vi.fn(),
  approve: vi.fn(),
  previewVat: vi.fn(),
  reviewVat: vi.fn(),
  listAccounts: vi.fn(),
}))
vi.mock('vue-router', () => ({ useRoute: () => ({ query: { tax_section: mocks.taxSection } }) }))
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

  it('u inventury nabízí jen nevyčerpané normy dané karty a trvá na protokolu', async () => {
    mocks.document.mockResolvedValue({
      id: 8, purpose: 'shortage', origin: 'inventory', doc_number: 'IN-1', doc_date: '2099-01-10', status: 'posted',
      warehouse: 'Sklad', accounting_revision: 3, book_cost: '100.00', items: [], history: [], vat_candidates: [],
      matching_norms: [{ id: 22, sku: 'TEST', remaining_qty: '2' }, { id: 23, sku: 'EMPTY', remaining_qty: '0' }],
    })
    const wrapper = await openAssessment()
    await wrapper.findAll('select').find(s => s.find('option[value="approved_norm"]').exists())!.setValue('approved_norm')
    expect(wrapper.text()).toContain('stock.tax.inventory_norm')
    expect(wrapper.text()).toContain('TEST')
    expect(wrapper.text()).not.toContain('EMPTY')
    expect(wrapper.find('fieldset').exists()).toBe(true)
  })

  it('odesílá čerpání normy samostatně pro každou kartu inventury', async () => {
    mocks.document.mockResolvedValueOnce({
      id: 8, purpose: 'shortage', origin: 'inventory', doc_number: 'IN-2', doc_date: '2099-01-10', status: 'posted',
      warehouse: 'Sklad', accounting_revision: 3, book_cost: '100.00', history: [], vat_candidates: [],
      items: [{ id: 100, stock_item_id: 1, qty: '5' }, { id: 200, stock_item_id: 2, qty: '4' }],
      matching_norms: [{ id: 11, stock_item_id: 1, sku: 'A', remaining_qty: '2' },
        { id: 22, stock_item_id: 2, sku: 'B', remaining_qty: '3' }],
    })
    const wrapper = await openAssessment()
    await wrapper.findAll('select').find(s => s.find('option[value="approved_norm"]').exists())!.setValue('approved_norm')
    const form = wrapper.get('form.space-y-3')
    expect(form.get('button[type="submit"]').attributes('disabled')).toBeDefined()
    await form.get('input[aria-label="stock.tax.norm_partial_qty A"]').setValue('1,5')
    await form.get('input[aria-label="stock.tax.norm_partial_qty B"]').setValue('3')
    await form.trigger('submit')
    wrapper.getComponent({ name: 'ConfirmDialog' }).vm.$emit('confirm')
    await flushPromises()
    expect(mocks.approve).toHaveBeenCalledWith(7, 8, expect.objectContaining({
      income_treatment: 'approved_norm', norm_allocations: [{ norm_id: 11, qty: '1.5' }, { norm_id: 22, qty: '3' }],
    }))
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
    const protocolDate = wrapper.findAllComponents({ name: 'DateInput' })
      .find(input => input.props('ariaLabel') === 'stock.tax.protocol_fields.performed_on')!
    protocolDate.vm.$emit('update:modelValue', '2099-01-10')
    await flushPromises()
    expect(form.get('button[type="submit"]').attributes('disabled')).toBeDefined()
    await form.findAll('label').find(label => label.text() === 'stock.tax.vat_date_reason')!
      .get('input').setValue('Vyhodnocení inventur obou skladů')
    expect(form.get('button[type="submit"]').attributes('disabled')).toBeUndefined()
    await form.trigger('submit')
    wrapper.getComponent({ name: 'ConfirmDialog' }).vm.$emit('confirm')
    await flushPromises()
    expect(mocks.approve).toHaveBeenCalledWith(7, 8, expect.objectContaining({
      vat_treatment: 'section77', vat_on: '2099-02-04', vat_expense_account: '549.100', accounting_revision: 3,
      vat_date_reason: 'Vyhodnocení inventur obou skladů',
    }))
  })

  it('předvyplní dohledané množství a zobrazí serverový náhled na řádku 45', async () => {
    mocks.document.mockResolvedValueOnce({
      id: 8, purpose: 'shortage', doc_number: 'VY-1', doc_date: '2099-01-10', status: 'posted', accounting_revision: 3,
      book_cost: '400.00', items: [{ id: 1, qty: '4.000' }], history: [], vat_candidates: [],
      vat_linked_sources: [{ source_id: 29, stock_item_id: 2, qty: '4.000' }],
    })
    mocks.previewVat.mockResolvedValueOnce({
      vat_on: '2099-02-04', vat_amount: '50.40',
      sources: [{ purchase_invoice_id: 18, purchase_invoice_item_id: 29, invoice_qty: '0.400', stock_qty: '4.000',
        claim_on: '2099-01-10', claimed_vat: '50.40', section76_provisional_percent: 60, section76_final_percent: null }],
    })
    const wrapper = await openAssessment()
    await wrapper.findAll('select').find(select => select.find('option[value="section77"]').exists())!.setValue('section77')
    const date = wrapper.findAllComponents({ name: 'DateInput' })
      .find(input => input.props('ariaLabel') === 'stock.tax.vat_on')!
    date.vm.$emit('update:modelValue', '2099-02-04')
    await flushPromises()
    expect((wrapper.get('input[readonly][inputmode=decimal]').element as HTMLInputElement).value).toBe('4')
    await wrapper.findAll('button').find(button => button.text() === 'stock.tax.vat_preview')!.trigger('click')
    await flushPromises()
    expect(mocks.previewVat).toHaveBeenCalledWith(7, 8, expect.objectContaining({
      vat_sources: [expect.objectContaining({ purchase_invoice_item_id: 29, stock_qty: '4', invoice_qty: undefined, claimed_vat: undefined })],
    }))
    expect(wrapper.text()).toContain('stock.tax.vat_preview_total')
    expect(wrapper.text()).toContain('stock.tax.vat_coefficient 60 %')
  })

  it('u daru odesílá ověřitelné údaje výstupního daňového dokladu', async () => {
    mocks.document.mockResolvedValueOnce({
      id: 8, purpose: 'donation', doc_number: 'VY-1', doc_date: '2099-01-10', status: 'posted', accounting_revision: 3,
      book_cost: '1000.00', items: [], history: [], vat_candidates: [], vat_payer: true,
    })
    const wrapper = await openAssessment()
    await wrapper.findAll('select').find(select => select.find('option[value="external_document"]').exists())!.setValue('external_document')
    await wrapper.findAll('label').find(label => label.text() === 'stock.tax.vat_document_id')!.get('input').setValue('42')
    await wrapper.findAll('label').find(label => label.text() === 'stock.tax.vat_document_amount')!.get('input').setValue('210,00')
    await wrapper.get('form.space-y-3').trigger('submit')
    wrapper.getComponent({ name: 'ConfirmDialog' }).vm.$emit('confirm')
    await flushPromises()
    expect(mocks.approve).toHaveBeenCalledWith(7, 8, expect.objectContaining({
      vat_treatment: 'external_document', vat_invoice_id: 42, vat_document_amount: '210.00', vat_document_on: '2099-01-10',
    }))
  })

  it('u podaného vyrovnání nabídne ověřit opravný zápis bez zrušení původního posouzení', async () => {
    mocks.document.mockResolvedValueOnce({
      id: 8, purpose: 'shortage', doc_number: 'VY-1', doc_date: '2099-01-10', status: 'posted', accounting_revision: 3,
      book_cost: '400.00', items: [], vat_candidates: [],
      history: [{ id: 20, vat_filed: true, vat_return_filed: true, vat_on: '2099-02-04', vat_amount: '84.00', income_treatment: 'nondeductible',
        vat_treatment: 'section77', proof: {}, recoveries: [], vat_sources: [], cancelled_at: null,
        vat_review: { id: 21, original_vat_on: '2099-02-04', reviewed_on: '2099-04-04', amount: '84.00', approved_at: null } }],
    })
    const wrapper = await openAssessment()
    expect(wrapper.text()).not.toContain('stock.tax.cancel_assessment')
    await wrapper.findAll('button').find(button => button.text() === 'stock.tax.vat_review_register')!.trigger('click')
    await wrapper.findAll('label').find(label => label.text() === 'stock.tax.vat_review_journal')!.get('input').setValue('67')
    const form = wrapper.get('form.space-y-3')
    expect(form.text()).toContain('stock.tax.vat_review_full_only')
    expect(form.get('button[type="submit"]').attributes('disabled')).toBeDefined()
    await form.trigger('submit')
    expect(wrapper.findComponent({ name: 'ConfirmDialog' }).exists()).toBe(false)
    await form.findAll('label').find(label => label.text() === 'stock.tax.vat_review_confirm_scope')!.get('input').setValue(true)
    expect(form.get('button[type="submit"]').attributes('disabled')).toBeDefined()
    await form.findAll('label').find(label => label.text() === 'stock.tax.vat_review_confirm_basis')!.get('input').setValue(true)
    expect(form.get('button[type="submit"]').attributes('disabled')).toBeUndefined()
    await form.trigger('submit')
    wrapper.getComponent({ name: 'ConfirmDialog' }).vm.$emit('confirm')
    await flushPromises()
    expect(mocks.reviewVat).toHaveBeenCalledWith(7, 20, expect.objectContaining({ journal_entry_id: 67 }))
  })

  it('vyrovnání nenabízí uživateli bez práva účtovat', async () => {
    mocks.permittedToPost = false
    const wrapper = await openAssessment()
    expect(wrapper.find('option[value="section77"]').exists()).toBe(false)
    expect(wrapper.find('option[value="documented_loss"]').exists()).toBe(true)
    expect(mocks.listAccounts).not.toHaveBeenCalled()
  })
})
