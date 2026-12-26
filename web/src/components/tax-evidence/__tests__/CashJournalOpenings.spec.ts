import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import type { OpeningReport, OpeningEntry } from '@/api/cashJournalOpenings'
import CashJournalOpenings from '../CashJournalOpenings.vue'

const m = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn() },
  toast: { success: vi.fn(), error: vi.fn() },
  write: true, download: vi.fn(), confirm: vi.fn(), discard: vi.fn(), tenant: '1',
}))
vi.mock('@/api/client', () => ({ api: m.api }))
vi.mock('@/utils/downloadFile', () => ({ downloadApiFile: m.download }))
vi.mock('@/composables/useToast', () => ({ useToast: () => m.toast }))
vi.mock('@/composables/useConfirmDialog', () => ({ confirmDialog: m.confirm, confirmDiscardChanges: m.discard }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: (section: string) => section === 'tax_evidence' && m.write }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { id: 1 } }) }))
vi.mock('@/workspace/supplierContext', () => ({ requestSupplierId: () => m.tenant }))
vi.mock('@/composables/useFormat', () => ({
  formatDate: String, formatDateTime: String,
  formatMoney: (n: number, currency = 'CZK') => String(n) + ' ' + currency,
}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({
  locale: { value: 'cs' }, t: (key: string, values?: object) => key + (values ? JSON.stringify(values) : ''),
}) }))

const url = '/tax-evidence/cash-journal/openings'
const date = '2026-01-01'
const cash = { instrument: 'cash', account_key: 'cash:1', currency: 'CZK', label: 'SYNTH CASH' } as const
const bank = { instrument: 'bank', account_key: 'bank:2', currency: 'EUR', label: '1000000005/0100' } as const
const existing: OpeningEntry = {
  ...cash, id: 12, effective_on: date, amount: 20, amount_czk: 20, note: 'test',
  active: true, cancelled: false, proof_name: 'test.pdf', created_at: '2026-01-28 15:00:00', created_by: 2,
}

async function setup(overrides: Partial<OpeningReport> = {}) {
  const data: OpeningReport = {
    effective_on: date, revision: 3, locked: false, history: [], prior_closing: { cash: 10, bank: 100 },
    accounts: [
      { ...cash, previous_czk: 10, statement_amount: null, statement_date: null },
      { ...bank, previous_czk: 100, statement_amount: 0, statement_date: '2025-12-31' },
    ],
    ...overrides,
  }
  m.api.get.mockResolvedValue({ data })
  const router = createRouter({ history: createMemoryHistory(), routes: [
    { path: '/journal', component: CashJournalOpenings, props: { initialDate: date } },
  ] })
  await router.push('/journal?tab=opening-balances')
  const wrapper = mount(RouterView, { global: { plugins: [router] } })
  await flushPromises()
  expect(m.api.get).toHaveBeenCalledWith(url, { params: { effective_on: date } })
  return { wrapper, router }
}

const review = '[data-test=review]'
const save = '[data-test=save]'
const amount = '[data-test=opening-amount]'
const czk = '[data-test=opening-czk]'
function submitted() {
  const [path, form] = m.api.post.mock.calls.at(-1)! as [string, FormData]
  expect(path).toBe(url)
  expect(m.api.post.mock.calls.at(-1)?.[2].headers['Content-Type']).toBe('multipart/form-data')
  expect(form.get('revision')).toBe('3')
  expect(form.get('effective_on')).toBe(date)
  return { form, rows: JSON.parse(String(form.get('rows'))) }
}

async function upload(wrapper: Awaited<ReturnType<typeof setup>>['wrapper'], ext: string) {
  const input = wrapper.findAll('input[type=file]').filter(el => el.attributes('accept')?.includes(ext)).at(-1)!
  Object.defineProperty(input.element, 'files', { value: [new File(['test'], 'sample.' + ext)], configurable: true })
  await input.trigger('change')
  await flushPromises()
}

beforeEach(() => {
  vi.resetAllMocks()
  m.write = true
  m.tenant = '1'
  m.api.post.mockResolvedValue({ data: { saved: 1 } })
})

describe('cash journal opening balances', () => {
  it('uses the zero statement suggestion and requires matching CZK signs, then only posts edited rows and reindexes proofs', async () => {
    const { wrapper } = await setup({ history: [existing] })
    expect(wrapper.get(review).attributes('disabled')).toBeDefined()
    await wrapper.findAll('button').find(b => b.text().includes('use_statement'))!.trigger('click')
    const foreign = wrapper.findAll(amount)[1]!
    expect((foreign.element as HTMLInputElement).value).toBe('0')
    expect(wrapper.get(review).attributes('disabled')).toBeDefined()
    await wrapper.get(czk).setValue('0')
    expect(wrapper.get(review).attributes('disabled')).toBeUndefined()
    await foreign.setValue('-100,25')
    await wrapper.get(czk).setValue('2510')
    expect(wrapper.get(review).attributes('disabled')).toBeDefined()
    await wrapper.get(czk).setValue('-2 510,01')
    await upload(wrapper, 'pdf')
    expect(wrapper.text()).toContain('discrepancy')
    await wrapper.get(review).trigger('click')
    expect(m.api.post).not.toHaveBeenCalled()
    expect(wrapper.findAll('[data-test=opening-row]')).toHaveLength(1)
    expect(wrapper.text()).not.toContain(cash.label)
    expect(wrapper.text()).toContain('sample.pdf')
    expect(wrapper.text()).toContain('-2610.01 CZK')
    expect(wrapper.text()).toContain('mismatch')
    await wrapper.get(save).trigger('click')
    await flushPromises()
    const { form, rows } = submitted()
    expect(rows).toEqual([{ account_key: bank.account_key, amount: '-100.25', amount_czk: '-2510.01', note: '' }])
    expect((form.get('proof_0') as File).name).toBe('sample.pdf')
    expect(form.get('proof_count')).toBe('1')
    expect(form.has('proof_1')).toBe(false)
    expect(m.api.get).toHaveBeenCalledTimes(2)
    expect(m.toast.success).toHaveBeenCalledOnce()
  })

  it('distinguishes blank, explicit zero and cancellation, and preserves review data after a conflict', async () => {
    const { wrapper } = await setup({ history: [existing] })
    await wrapper.get(amount).setValue('')
    expect(wrapper.get(review).attributes('disabled')).toBeDefined()
    await wrapper.get(amount).setValue('0')
    await wrapper.get(review).trigger('click')
    expect(wrapper.text()).toContain('20 CZK → 0 CZK')
    await wrapper.get('[data-test=back]').trigger('click')
    await wrapper.get('[data-test=cancel-opening]').trigger('click')
    await wrapper.get(review).trigger('click')
    expect(wrapper.text()).toContain('20 CZK → 10 CZK')
    expect(wrapper.text()).not.toContain('mismatch')
    m.api.post.mockRejectedValueOnce({ response: { status: 409 } })
    await wrapper.get(save).trigger('click')
    await flushPromises()
    expect(submitted().rows).toEqual([{ account_key: cash.account_key, cancel: true }])
    expect(wrapper.get('[role=alert]').text()).toContain('conflict')
    expect(wrapper.get(save).attributes('disabled')).toBeDefined()
    expect(m.toast.success).not.toHaveBeenCalled()
  })

  it('imports only into the form, requires overwrite consent and handles missing CZK values', async () => {
    const { wrapper } = await setup({ history: [existing] })
    m.api.post.mockResolvedValue({ data: { rows: [
      { account_key: cash.account_key, amount: '0.00', amount_czk: '0.00' },
      { account_key: bank.account_key, amount: '10.99', amount_czk: null },
    ] } })
    m.confirm.mockResolvedValueOnce(false).mockResolvedValueOnce(true)
    await upload(wrapper, 'csv')
    expect((wrapper.get(amount).element as HTMLInputElement).value).toBe('20')
    expect(m.api.post.mock.calls[0]?.[0]).toBe(url + '/import')
    expect(m.api.post.mock.calls[0]?.[2].headers['Content-Type']).toBe('multipart/form-data')
    expect(m.api.post.mock.calls[0]?.[1].get('effective_on')).toBe(date)
    await upload(wrapper, 'xlsx')
    expect(wrapper.get(review).attributes('disabled')).toBeDefined()
    await wrapper.get(czk).setValue('270.01')
    await wrapper.get(review).trigger('click')
    expect(m.api.post).toHaveBeenCalledTimes(2)
    await wrapper.get(save).trigger('click')
    expect(submitted().rows).toEqual([
      { account_key: cash.account_key, amount: '0.00', amount_czk: '0.00', note: 'test' },
      { account_key: bank.account_key, amount: '10.99', amount_czk: '270.01', note: '' },
    ])
  })

  it.each([{ locked: true, write: true }, { locked: false, write: false }])('shows history and proof for read only $write / locked $locked', async ({ locked, write }) => {
    m.write = write
    const { wrapper } = await setup({ locked, history: [existing] })
    expect(wrapper.find(review).exists()).toBe(false)
    expect(wrapper.find(amount).exists()).toBe(false)
    expect(wrapper.find('input[type=file]').exists()).toBe(false)
    expect(wrapper.text()).toContain('test')
    await wrapper.get('button[title="test.pdf"]').trigger('click')
    expect(m.download).toHaveBeenCalledWith(url + '/12/proof', 'test.pdf')
    expect(m.api.post).not.toHaveBeenCalled()
  })

  it('protects unsaved changes on tab switch and prevents saving stale data for another company', async () => {
    const { wrapper, router } = await setup()
    await wrapper.get(amount).setValue('456')
    m.discard.mockResolvedValue(false)
    await router.replace('/journal')
    expect(router.currentRoute.value.query.tab).toBe('opening-balances')
    await wrapper.get(review).trigger('click')
    m.tenant = '2'
    await wrapper.get(save).trigger('click')
    expect(m.api.post).not.toHaveBeenCalled()
  })

  it('does not resubmit unchanged balances or amounts with too many decimals or digits', async () => {
    const { wrapper } = await setup({ history: [existing] })
    for (const value of ['20,0', '20.00', '1e5', '20.001', '1000000000000', '20-,00', '1.00 000', '9 99 000']) {
      await wrapper.get(amount).setValue(value)
      expect(wrapper.get(review).attributes('disabled')).toBeDefined()
    }
    await wrapper.get(amount).setValue('999999999999,99')
    expect(wrapper.get(review).attributes('disabled')).toBeUndefined()
  })

  it('only prefills the active revision at the selected date and lets users remove its proof explicitly', async () => {
    const { wrapper } = await setup({ history: [
      { ...existing, id: 15, effective_on: '2026-03-01', amount: 40 },
      { ...existing, id: 14, amount: 30, cancelled: true, active: false },
      existing, { ...existing, id: 11, amount: 10, active: false },
    ] })
    expect((wrapper.get(amount).element as HTMLInputElement).value).toBe('20')
    await wrapper.findAll('button').find(b => b.text() === 'common.remove')!.trigger('click')
    await wrapper.get(review).trigger('click')
    expect(wrapper.text()).toContain('removed')
    await wrapper.get(save).trigger('click')
    expect(submitted().rows).toEqual([{ account_key: cash.account_key, amount: '20.00', amount_czk: '20.00', note: 'test', remove_proof: true }])
    expect(submitted().form.get('proof_count')).toBe('0')
  })

  it('does not save against the previous date when the newly typed date is invalid', async () => {
    const { wrapper } = await setup()
    await wrapper.get(amount).setValue('0')
    const dateField = wrapper.get('input[type=text]')
    await dateField.trigger('focus')
    await dateField.setValue('31.02.2026')
    await dateField.trigger('blur')
    expect(wrapper.get(review).attributes('disabled')).toBeDefined()
    expect(m.api.post).not.toHaveBeenCalled()
  })

  it('keeps form data intact if an imported row no longer matches an account', async () => {
    const { wrapper } = await setup()
    await wrapper.get(amount).setValue('10')
    m.api.post.mockResolvedValueOnce({ data: { rows: [
      { account_key: cash.account_key, amount: '111' }, { account_key: 'unknown', amount: '222' },
    ] } })
    await upload(wrapper, 'xlsx')
    expect(wrapper.get('[role=alert]').text()).toContain('account_error')
    expect((wrapper.get(amount).element as HTMLInputElement).value).toBe('10')
    expect(m.confirm).not.toHaveBeenCalled()
  })
})
