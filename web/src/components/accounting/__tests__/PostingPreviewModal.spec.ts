import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import PostingPreviewModal from '../PostingPreviewModal.vue'

const api = vi.hoisted(() => ({ postingPreview: vi.fn(), postPurchase: vi.fn(), postInvoice: vi.fn() }))
vi.mock('@/api/accounting', () => ({ accountingApi: api, postingErrorMessage: () => 'error' }))
vi.mock('@/api/expenseRules', () => ({ expenseRulesApi: {} }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: String }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ locale: { value: 'cs' }, t: (key: string) => key }) }))

afterEach(() => vi.resetAllMocks())

function open(source: 'purchase-invoices' | 'invoices') {
  api.postingPreview.mockImplementation(async (_source, _id, date = '2026-07-15') => ({
    entry_date: date, document_date: '2026-07-15', lines: [], balanced: true,
    ai_override: null, already_posted: null, rule_basis: null,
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
