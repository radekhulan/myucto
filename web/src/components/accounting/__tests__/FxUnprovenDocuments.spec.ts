import { ref } from 'vue'
import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ locale: ref('cs-CZ'), t: (key: string) => `T:${key}` }),
}))
vi.mock('../../../api/closing', () => ({ closingApi: { fxDecide: vi.fn(), fxRevokeDecision: vi.fn() } }))
vi.mock('../../../composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn() }) }))

import FxUnprovenDocuments from '@/components/accounting/FxUnprovenDocuments.vue'
import type { FxUnprovenDocument } from '@/api/closing'

function doc(id: number, overrides: Partial<FxUnprovenDocument> = {}): FxUnprovenDocument {
  return {
    doc_type: 'invoice', doc_id: id, doc_no: `F${id}`, doc_date: '2098-06-15', partner_name: 'Synthetic', account_id: 7,
    account_code: '311', currency_code: 'EUR', line_foreign: '1000.00', document_currency: 'CZK', document_total: '24000.00',
    category: 'currency_mismatch', findings: ['document_currency_conflict'], reason: 'r', nominal: null, settled: null, difference: null,
    payments: [],
    ledger: { complete: true, original_foreign: '1000.00', original_czk: '24000.00', settled_foreign: '1000.00', settled_czk: '25000.00', remaining_foreign: '0.00', booked_czk: '-1000.00', rate_cnb: 26, effect: '1000.00' },
    decision: null, remedies: ['open_document', 'ledger', 'exclude'], ...overrides,
  }
}

function mountWith(documents: FxUnprovenDocument[], canDecide = true) {
  return mount(FxUnprovenDocuments, {
    props: { documents, periodId: 52, canDecide },
    global: { stubs: { RouterLink: { template: '<a><slot /></a>' }, Modal: { template: '<div><slot /><slot name="footer" /></div>' }, PaginationBar: true } },
  })
}

describe('FxUnprovenDocuments', () => {
  it('ukáže všechny doklady po stránkách a záložky podle skupin nálezu', () => {
    const documents = [...Array.from({ length: 30 }, (_, i) => doc(i + 1)), doc(99, { category: 'overpaid', document_currency: 'EUR', remedies: ['open_document', 'fix_payments'], ledger: { complete: false, finding: 'ledger_payment_other_account', reason: 'x' }, nominal: '1976.89', settled: '2010.64', difference: '33.75' })]
    const wrapper = mountWith(documents)
    expect(wrapper.findAll('[data-testid="fx-unproven-row"]')).toHaveLength(25)
    expect(wrapper.find('[data-testid="fx-unproven-tab-currency_mismatch"]').text()).toContain('30')
    expect(wrapper.find('[data-testid="fx-unproven-tab-overpaid"]').text()).toContain('1')
  })

  it('přeplatek nabízí opravu úhrad, ne rozhodnutí, a ukazuje čísla', async () => {
    const wrapper = mountWith([doc(99, { category: 'overpaid', document_currency: 'EUR', remedies: ['open_document', 'fix_payments'], ledger: { complete: false, finding: 'ledger_payment_other_account', reason: 'x' }, nominal: '1976.89', settled: '2010.64', difference: '33.75' })])
    const row = wrapper.find('[data-testid="fx-unproven-row"]')
    expect(row.find('[data-testid="fx-amount-numbers"]').exists()).toBe(true)
    expect(row.text()).toContain('T:accounting.closing.fx.unproven.fix_payments')
    expect(row.find('[data-testid="fx-row-ledger"]').exists()).toBe(false)
    expect(row.find('[data-testid="fx-row-exclude"]').exists()).toBe(false)
  })

  it('rozhodnutí bez odůvodnění neodešle a s ním pošle vybrané doklady', async () => {
    const { closingApi } = await import('../../../api/closing')
    vi.mocked(closingApi.fxDecide).mockResolvedValue({ created: 2, ids: [1, 2] })
    const wrapper = mountWith([doc(1), doc(2), doc(3, { remedies: ['open_document', 'exclude'], ledger: { complete: false, finding: 'ledger_payment_shared', reason: 'x' } })])
    await wrapper.find('[data-testid="fx-select-ledger"]').trigger('click')
    await wrapper.find('[data-testid="fx-decide-ledger"]').trigger('click')
    const confirm = wrapper.find('[data-testid="fx-decision-confirm"]')
    expect(confirm.attributes('disabled')).toBeDefined()
    await wrapper.find('[data-testid="fx-decision-reason"]').setValue('Doklady v EUR převzaté v Kč')
    await wrapper.find('[data-testid="fx-decision-confirm"]').trigger('click')
    await flushPromises()
    expect(closingApi.fxDecide).toHaveBeenCalledWith(52, 'ledger', 'Doklady v EUR převzaté v Kč', [
      { doc_type: 'invoice', doc_id: 1, account_id: 7, currency_code: 'EUR' },
      { doc_type: 'invoice', doc_id: 2, account_id: 7, currency_code: 'EUR' },
    ])
    expect(wrapper.emitted('changed')).toHaveLength(1)
  })

  it('bez práva uzávěrky nenabízí rozhodnutí', () => {
    const wrapper = mountWith([doc(1)], false)
    expect(wrapper.find('[data-testid="fx-row-ledger"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="fx-unproven-bulk"]').exists()).toBe(false)
  })
})
