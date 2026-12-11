import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import type { UnsettledAdvancesReport } from '@/api/unsettledAdvances'

const m = vi.hoisted(() => ({
  get: vi.fn(),
  exportFile: vi.fn(),
  query: {} as Record<string, string>,
  toastError: vi.fn(),
}))

vi.mock('@/api/unsettledAdvances', () => ({
  unsettledAdvancesApi: { get: m.get, exportFile: m.exportFile },
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: m.toastError, warning: vi.fn() }),
}))

vi.mock('@/composables/useFormat', () => ({
  formatMoney: (v: number, c = 'CZK') => `${v} ${c}`,
  formatDate: (v: string) => v,
}))

vi.mock('vue-i18n', () => ({
  useI18n: () => ({ locale: { value: 'cs' }, t: (key: string, p?: Record<string, unknown>) => (p ? `${key}:${JSON.stringify(p)}` : key) }),
}))

vi.mock('vue-router', () => ({
  RouterLink: { name: 'RouterLink', props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' },
  useRoute: () => ({ query: m.query }),
}))

vi.mock('@/components/ui/ClientSearchSelect.vue', () => ({
  default: { name: 'ClientSearchSelect', props: ['modelValue', 'role', 'placeholder'], template: '<div class="client-select" :data-role="role" />' },
}))
vi.mock('@/components/ui/DateInput.vue', () => ({
  default: { name: 'DateInput', props: ['modelValue'], emits: ['update:modelValue'], template: '<input class="date-input" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />' },
}))

import UnsettledAdvances from '@/pages/accounting/UnsettledAdvances.vue'

function report(overrides: Partial<UnsettledAdvancesReport> = {}): UnsettledAdvancesReport {
  return {
    side: 'issued',
    as_of: '2093-12-31',
    accounting_mode: 'double_entry',
    vat_payer: true,
    page: 1,
    per_page: 50,
    total: 1,
    items: [{
      id: 11, side: 'issued', number: 'ZF-1', internal_number: null, partner_id: 7, partner_name: 'Odběratel',
      payment_vs: '9001', issue_date: '2093-06-01', due_date: '2093-06-14', currency: 'CZK',
      amount: 1210, paid: 1210, paid_on: '2093-06-15', unpaid: 0,
      tax_documents: [{ id: 12, number: 'DD-1' }], finals: [{ id: 13, number: 'FV-1' }],
      drawn: 605, remaining: 605, remaining_base: 500, remaining_vat: 105, remaining_on_account: 500,
      remaining_czk: 500, age_days: 199, state: 'partially_drawn',
    }],
    totals: [{ currency: 'CZK', count: 1, amount: 1210, paid: 1210, unpaid: 0, drawn: 605, remaining: 605,
      remaining_base: 500, remaining_vat: 105, remaining_on_account: 500, remaining_czk: 500 }],
    reconciliation: { account_code: '324', balance: 600, documents_total_czk: 500, difference: 100, matches: false, fx_estimate: false, missing_rate_count: 0 },
    ...overrides,
  }
}

describe('UnsettledAdvances', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.query = {}
    m.get.mockResolvedValue(report())
    m.exportFile.mockResolvedValue(undefined)
  })

  it('načte vydané zálohy a ukáže řádek, součty i nesoulad s účtem 324', async () => {
    const w = mount(UnsettledAdvances)
    await flushPromises()

    expect(m.get).toHaveBeenCalledTimes(1)
    expect(m.get.mock.calls[0][0]).toMatchObject({ side: 'issued', include_unpaid: false, sort: 'issue_date', dir: 'asc', page: 1, per_page: 50 })
    const row = w.find('[data-testid="ua-row"]')
    expect(row.text()).toContain('ZF-1')
    expect(row.text()).toContain('DD-1')
    expect(row.text()).toContain('FV-1')
    expect(row.text()).toContain('unsettledAdvances.state.partially_drawn')
    expect(row.html()).toContain('invoice-detail')
    expect(row.html()).toContain('client_id')
    expect(w.find('[data-testid="ua-totals"]').text()).toContain('605 CZK')
    const recon = w.find('[data-testid="ua-reconciliation"]')
    expect(recon.text()).toContain('unsettledAdvances.reconciliation.mismatch')
    expect(recon.text()).toContain('100 CZK')
  })

  it('záložka přijatých záloh přepne stranu a partnera na dodavatele', async () => {
    const w = mount(UnsettledAdvances)
    await flushPromises()
    m.get.mockResolvedValue(report({ side: 'received', items: [], totals: [], reconciliation: null, total: 0 }))

    await w.find('[data-testid="ua-tab-received"]').trigger('click')
    await flushPromises()

    expect(m.get).toHaveBeenLastCalledWith(expect.objectContaining({ side: 'received', page: 1 }))
    expect(w.find('[data-testid="ua-tab-received"]').attributes('aria-selected')).toBe('true')
    expect(w.find('.client-select').attributes('data-role')).toBe('vendors')
    expect(w.text()).toContain('unsettledAdvances.empty')
    expect(w.find('[data-testid="ua-reconciliation"]').exists()).toBe(false)
  })

  it('přepínač neuhrazených a deep-link z saldokonta jdou do dotazu i exportu', async () => {
    m.query = { side: 'received', as_of: '2093-06-30' }
    const w = mount(UnsettledAdvances)
    await flushPromises()
    expect(m.get.mock.calls[0][0]).toMatchObject({ side: 'received', as_of: '2093-06-30' })

    await w.find('[data-testid="ua-include-unpaid"]').setValue(true)
    await flushPromises()
    expect(m.get).toHaveBeenLastCalledWith(expect.objectContaining({ include_unpaid: true }))

    await w.find('[data-testid="ua-export-xlsx"]').trigger('click')
    await flushPromises()
    expect(m.exportFile).toHaveBeenCalledWith(expect.objectContaining({ side: 'received', as_of: '2093-06-30', include_unpaid: true }), 'xlsx')
  })

  it('řazení podle zbytku začíná sestupně', async () => {
    const w = mount(UnsettledAdvances)
    await flushPromises()
    const th = w.findAll('th').find(el => el.text().includes('unsettledAdvances.col.remaining'))!
    await (th.find('button').exists() ? th.find('button') : th).trigger('click')
    await flushPromises()
    expect(m.get).toHaveBeenLastCalledWith(expect.objectContaining({ sort: 'remaining', dir: 'desc', page: 1 }))
  })
})
