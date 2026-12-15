import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import PostingPreviewModal from '../PostingPreviewModal.vue'
import type { PostingPreview } from '@/api/accounting'

const api = vi.hoisted(() => ({ postingPreview: vi.fn(), postPurchase: vi.fn(), postInvoice: vi.fn(), listAccounts: vi.fn() }))
vi.mock('@/api/accounting', () => ({ accountingApi: api, postingErrorMessage: () => 'error' }))
vi.mock('@/api/expenseRules', () => ({ expenseRulesApi: {} }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: String, formatDate: String }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ locale: { value: 'cs' }, t: (key: string) => key }) }))

afterEach(() => vi.resetAllMocks())

function open(source: 'purchase-invoices' | 'invoices', atDate?: (date: string) => Partial<PostingPreview>) {
  api.postingPreview.mockImplementation(async (_source, _id, date = '2026-07-15') => ({
    entry_date: date, document_date: '2026-07-15', lines: [], balanced: true,
    ai_override: null, already_posted: null, rule_basis: null,
    ...atDate?.(date),
  }))
  return mount(PostingPreviewModal, {
    props: { open: true, source, docId: 7 },
    global: { stubs: { Modal: { template: '<div><slot /></div>' } } },
  })
}

it('waits for the preview at the selected date and only posts that date', async () => {
  const wrapper = open('purchase-invoices')
  await flushPromises()
  const confirm = () => wrapper.findAll('button').find(b => b.text() === 'accounting.posting_preview.confirm')!
  const dateInput = wrapper.get('input[type="text"]')
  expect(confirm().attributes('disabled')).toBeUndefined()

  await dateInput.setValue('01. 11. 2026')
  expect(confirm().attributes('disabled')).toBeDefined()
  expect(api.postingPreview).toHaveBeenCalledTimes(1)

  await wrapper.get('form').trigger('submit')
  await flushPromises()
  expect(api.postingPreview).toHaveBeenLastCalledWith('purchase-invoices', 7, '2026-11-01', expect.any(AbortSignal))
  expect(confirm().attributes('disabled')).toBeUndefined()
  await confirm().trigger('click')
  await flushPromises()
  expect(api.postPurchase).toHaveBeenCalledExactlyOnceWith(7, { entry_date: '2026-11-01' })
  expect(wrapper.emitted('posted')).toHaveLength(1)
})

it('uses the original posting request for a sales invoice', async () => {
  const wrapper = open('invoices')
  await flushPromises()
  expect(wrapper.find('form').exists()).toBe(false)
  await wrapper.findAll('button').find(b => b.text() === 'accounting.posting_preview.confirm')!.trigger('click')
  await flushPromises()
  expect(api.postInvoice).toHaveBeenCalledExactlyOnceWith(7, undefined)
})

const pairedLines: PostingPreview['lines'] = [
  { pair_no: 1, account_code: '518', account_name: null, side: 'debit', amount: 100, cost_center: 'Služby', line_text: 'Doprava' },
  { pair_no: 1, account_code: '321', account_name: null, side: 'credit', amount: 100, cost_center: 'Dodavatelé', line_text: 'Doprava' },
  { pair_no: 2, account_code: '501', account_name: null, side: 'debit', amount: 100, cost_center: 'Sklad' },
  { pair_no: 2, account_code: '325', account_name: null, side: 'credit', amount: 100, cost_center: 'Jiné závazky' },
]

it('zachová dvě různé dvojice se stejnou částkou a nesmí odeslat vyrovnanou, ale rozbitou dvojici', async () => {
  api.listAccounts.mockResolvedValue(pairedLines.map(({ account_code }) => ({ account_code, is_active: true })))
  const wrapper = open('purchase-invoices', () => ({ entry_form: 'single', lines: pairedLines }))
  await flushPromises()
  expect(wrapper.findAll('[data-test="posting-preview-pair"]')).toHaveLength(4)
  await wrapper.findAll('button').find(b => b.text() === 'accounting.posting_preview.edit')!.trigger('click')
  await flushPromises()
  expect(api.listAccounts).toHaveBeenCalledExactlyOnceWith({ asOf: '2026-07-15' })
  const confirm = () => wrapper.findAll('button').find(b => b.text() === 'accounting.posting_preview.confirm')!
  const amounts = wrapper.findAll('input[aria-label="accounting.manual.amount"]')
  expect(wrapper.findAll('[data-test="posting-line-pair"]').map(input => (input.element as HTMLInputElement).value)).toEqual(['1', '1', '2', '2'])
  expect(wrapper.findAll('[data-test="posting-line-cost-center"]').map(input => (input.element as HTMLInputElement).value)).toEqual(['Služby', 'Dodavatelé', 'Sklad', 'Jiné závazky'])

  await amounts[0].setValue('150')
  await amounts[2].setValue('50')
  expect(wrapper.get('[data-test="posting-pair-problem"]').text()).toContain('accounting.error.pair_unbalanced')
  expect(confirm().attributes('disabled')).toBeDefined()
  expect(api.postPurchase).not.toHaveBeenCalled()

  await amounts[0].setValue('100')
  await amounts[2].setValue('100')
  const texts = wrapper.findAll('[data-test="posting-line-text"]')
  await texts[1].setValue('Přepravné')
  expect((texts[0].element as HTMLInputElement).value).toBe('Přepravné')
  await wrapper.findAll('[data-test="posting-line-cost-center"]')[0].setValue('Přeprava')
  await confirm().trigger('click')
  expect(api.postPurchase).toHaveBeenCalledExactlyOnceWith(7, {
    entry_date: '2026-07-15', description: undefined,
    lines: [
      { pair_no: 1, account_code: '518', side: 'debit', amount: 100, cost_center: 'Přeprava', line_text: 'Přepravné', is_red_storno: undefined },
      { pair_no: 1, account_code: '321', side: 'credit', amount: 100, cost_center: 'Dodavatelé', line_text: 'Přepravné', is_red_storno: undefined },
      { pair_no: 2, account_code: '501', side: 'debit', amount: 100, cost_center: 'Sklad', line_text: undefined, is_red_storno: undefined },
      { pair_no: 2, account_code: '325', side: 'credit', amount: 100, cost_center: 'Jiné závazky', line_text: undefined, is_red_storno: undefined },
    ],
  })
  wrapper.unmount()
})

it('po přepočtu data zobrazí formu z nového serverového náhledu', async () => {
  const wrapper = open('purchase-invoices', date => date === '2026-07-15'
    ? { entry_form: 'single', lines: pairedLines }
    : { entry_form: 'composite', lines: pairedLines.map(({ pair_no: _pair, ...line }) => line) })
  await flushPromises()
  expect(wrapper.findAll('[data-test="posting-preview-pair"]')).toHaveLength(4)
  await wrapper.get('input[type="text"]').setValue('01. 11. 2026')
  await wrapper.get('form').trigger('submit')
  await flushPromises()
  expect(wrapper.findAll('[data-test="posting-preview-pair"]')).toHaveLength(0)
  expect(wrapper.text()).toContain('Služby')
  wrapper.unmount()
})

it('zobrazí výsledné dvojice a při editaci odešle nerozdělené řádky pro dimenze', async () => {
  const editableLines: PostingPreview['lines'] = [
    { account_code: '518', account_name: null, side: 'debit', amount: 200 },
    { account_code: '321', account_name: null, side: 'credit', amount: 200 },
  ]
  api.listAccounts.mockResolvedValue(editableLines.map(({ account_code }) => ({ account_code, is_active: true })))
  const wrapper = open('purchase-invoices', () => ({ entry_form: 'single', lines: pairedLines, editable_lines: editableLines }))
  await flushPromises()
  expect(wrapper.findAll('[data-test="posting-preview-pair"]')).toHaveLength(4)
  expect(wrapper.find('[data-test="posting-source-editing"]').exists()).toBe(false)
  await wrapper.findAll('button').find(b => b.text() === 'accounting.posting_preview.edit')!.trigger('click')
  await flushPromises()
  expect(wrapper.get('[data-test="posting-source-editing"]').text()).toContain('accounting.posting_preview.edit_source_before_routing')
  expect(wrapper.findAll('[data-test="posting-line-pair"]')).toHaveLength(0)
  expect(wrapper.find('[data-test="posting-pair-problem"]').exists()).toBe(false)
  await wrapper.findAll('[data-test="posting-line-text"]')[0].setValue('Upravený text')
  await wrapper.findAll('button').find(b => b.text() === 'accounting.posting_preview.confirm')!.trigger('click')
  expect(api.postPurchase).toHaveBeenCalledExactlyOnceWith(7, {
    entry_date: '2026-07-15', description: undefined,
    lines: [
      { account_code: '518', side: 'debit', amount: 200, line_text: 'Upravený text', pair_no: undefined, cost_center: undefined, is_red_storno: undefined },
      { account_code: '321', side: 'credit', amount: 200, line_text: undefined, pair_no: undefined, cost_center: undefined, is_red_storno: undefined },
    ],
  })
  wrapper.unmount()
})

it('varuje před zápisem na syntetiku s analytikami a odkáže na Předkontace', async () => {
  const wrapper = open('purchase-invoices', () => ({ lines: pairedLines, synthetic_with_analytics: ['518'] }))
  await flushPromises()
  const warning = wrapper.get('[data-test="posting-preview-synthetic-analytics"]')
  expect(warning.text()).toContain('accounting.posting_preview.synthetic_with_analytics')
  expect(warning.text()).toContain('accounting.posting_preview.open_posting_rules')
  wrapper.unmount()
})

it('bez syntetik s analytikami varování neukáže', async () => {
  const wrapper = open('purchase-invoices', () => ({ lines: pairedLines, synthetic_with_analytics: [] }))
  await flushPromises()
  expect(wrapper.find('[data-test="posting-preview-synthetic-analytics"]').exists()).toBe(false)
  wrapper.unmount()
})

it('upozorní, že zápis ke dni přijetí padne do jiného měsíce než DPH', async () => {
  const wrapper = open('purchase-invoices', () => ({
    lines: pairedLines,
    vat_period_mismatch: { entry_date: '2026-04-03', vat_date: '2026-03-28' },
  }))
  await flushPromises()
  const warning = wrapper.get('[data-test="posting-preview-vat-period-mismatch"]')
  expect(warning.text()).toContain('accounting.posting_preview.vat_period_mismatch')
  wrapper.unmount()
})

it('bez rozdílu měsíce zápisu a DPH upozornění neukáže', async () => {
  const wrapper = open('purchase-invoices', () => ({ lines: pairedLines, vat_period_mismatch: null }))
  await flushPromises()
  expect(wrapper.find('[data-test="posting-preview-vat-period-mismatch"]').exists()).toBe(false)
  wrapper.unmount()
})
