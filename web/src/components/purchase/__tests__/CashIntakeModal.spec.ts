import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { CashIntakePreview, CashIntakeRequest, CashIntakeSettings } from '@/api/cashIntake'
import CashIntakeModal from '../CashIntakeModal.vue'
import Settings from '@/components/settings/CashIntakeSettings.vue'

const m = vi.hoisted(() => ({
  commercial: true,
  supplier: { currentSupplierId: 7, currentSupplier: { accounting_mode: 'double_entry' } },
  preview: vi.fn(), process: vi.fn(), confirm: vi.fn(), settings: vi.fn(), save: vi.fn(),
}))
vi.mock('@/api/cashIntake', () => ({ cashIntakeApi: m }))
vi.mock('@/api/cash', () => ({ cashApi: { listRegisters: async () => [
  { id: 8, currency_code: 'CZK', is_active: true, is_default: true, name: 'Main' },
  { id: 9, currency_code: 'CZK', is_active: true, name: 'Branch' },
  { id: 10, currency_code: 'EUR', is_active: true, name: 'Foreign' },
  { id: 11, currency_code: 'CZK', is_active: false, name: 'Inactive' },
] } }))
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: async () => [] } }))
vi.mock('@/stores/supplier', async () => {
  m.supplier = (await import('vue')).reactive(m.supplier)
  return { useSupplierStore: () => m.supplier }
})
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true, canRead: () => true, hasCommercialFeatures: m.commercial }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn() }) }))
vi.mock('@/composables/useConfirmDialog', () => ({ confirmDialog: m.confirm }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: (n: number) => String(n), formatDate: (d: string) => d }))
vi.mock('@/composables/useDimensions', () => ({ useDimensions: () => ({ enabled: { value: true }, canEdit: { value: true } }) }))
vi.mock('@/api/errors', () => ({ apiErrorMessage: (e: Error) => e.message }))
vi.mock('vue-i18n', async orig => ({ ...await orig<typeof import('vue-i18n')>(), useI18n: () => ({ t: (key: string, values?: object) => key + (values ? JSON.stringify(values) : '') }) }))

const defaults: CashIntakeSettings = {
  cash_register_id: 8, mode: 'auto', settle_invoices: true, suggest_accounts: true, suggest_dimensions: true, auto_issue: true,
}
function preview(req: CashIntakeRequest): CashIntakePreview {
  return {
    invoice_id: req.invoice_id, number: 'INV' + req.invoice_id, vendor: 'Supplier', amount: 25, total_czk: 25, currency: 'CZK',
    date: req.date ?? '2099-01-03', issue_date: '2099-01-03', kind: 'cash_receipt', duplicate: false,
    reason: null, blocked: null, expense_account_code: req.expense_account_code ?? '501', dimensions: req.dimensions ?? {},
    action: req.action === 'suggest' ? 'receipt' : req.action, cash_register_id: req.cash_register_id ?? null,
    token: 'token' + req.invoice_id, status: 'draft', has_original: true, auto_ready: true,
  }
}
async function open(invoiceIds: number[], source: 'settle' | 'import' | 'cash' = 'import', automatic = false) {
  const wrapper = mount(CashIntakeModal, {
    props: { invoiceIds, source, automatic },
    global: { stubs: {
      Modal: { template: '<div><slot /><slot name="footer" /></div>' }, RouterLink: { template: '<a><slot /></a>' },
      ExtractionReviewModal: true, ChartAccountSelect: true, DimensionFields: true, DateInput: true,
    } },
  })
  await flushPromises()
  return wrapper
}
type Wrapper = Awaited<ReturnType<typeof open>>
async function process(wrapper: Wrapper) {
  await wrapper.get('[data-test="process-cash"]').trigger('click')
  await flushPromises()
}
async function button(wrapper: Wrapper, label: string) {
  await wrapper.findAll('button').find(b => b.text() === 'cash_intake.' + label)!.trigger('click')
  await flushPromises()
}

beforeEach(() => {
  vi.resetAllMocks()
  m.supplier.currentSupplierId = 7
  m.commercial = true
  m.settings.mockResolvedValue({ ...defaults })
  m.preview.mockImplementation(preview)
  m.confirm.mockResolvedValue(true)
  m.process.mockResolvedValue({ status: 'issued', cash_document_id: 37 })
})

describe('Kontrola pokladny', () => {
  it('při úhradě vyřadí duplicity a nehotovostní platby, zachová původní částku i celkový CZK a doklad pro schválení', async () => {
    m.preview.mockImplementation((req: CashIntakeRequest) => ({
      ...preview(req), duplicate: req.invoice_id === 2, kind: ['', 'cash_invoice', 'cash_receipt', 'card', 'bank', 'refund', 'employee'][req.invoice_id],
      currency: 'EUR', total_czk: 605.75,
    }))
    m.process.mockResolvedValue({ status: 'approval', cash_document_id: null })
    const w = await open([1, 2, 3, 4, 5, 6, 1], 'settle')
    expect(w.findAll('[data-invoice]')).toHaveLength(6)
    expect(w.get('[data-invoice="1"]').text()).toContain('cash_intake.fx')
    expect(w.text()).toContain('"total":"605.75"')
    await w.findAll('[role="tab"]').find(b => b.text().startsWith('cash_intake.tab_check'))!.trigger('click')
    expect(w.findAll('[data-invoice]').map(r => r.attributes('data-invoice'))).toEqual(['5', '6'])
    expect(m.process).not.toHaveBeenCalled()
    await process(w)
    expect(m.process).toHaveBeenCalledTimes(1)
    expect(m.process).toHaveBeenCalledWith({ invoice_id: 1, action: 'settle', issue: true, cash_register_id: 8, token: 'token1' })
    expect(w.text()).toContain('cash_intake.result_approval')
    w.unmount()
  })

  it('před uložením konceptu přepočte změněnou pokladnu, účet i dimenze', async () => {
    const w = await open([1], 'cash')
    expect(w.get('[data-test="cash-register"]').findAll('option')).toHaveLength(2)
    await w.get('[data-test="cash-register"]').setValue('9')
    await w.get('[data-test="receipt-issue"]').setValue('false')
    await w.findAll('button').find(b => b.text().startsWith('cash_intake.coding'))!.trigger('click')
    w.getComponent({ name: 'ChartAccountSelect' }).vm.$emit('update:modelValue', '501.002')
    w.getComponent({ name: 'DimensionFields' }).vm.$emit('update:modelValue', { 2: 3, 4: null })
    await process(w)
    expect(m.process).not.toHaveBeenCalled()
    await button(w, 'refresh')
    await process(w)
    expect(w.emitted('converted')).toEqual([[1, 37]])
    expect(m.process).toHaveBeenCalledWith({
      invoice_id: 1, from_cash: true, action: 'receipt', issue: false, cash_register_id: 9,
      token: 'token1', expense_account_code: '501.002', dimensions: { 2: 3 },
    })
    w.unmount()
  })

  it('zachová úspěšné VPD, po chybě tokenu vyžádá nový náhled a výběr', async () => {
    m.process.mockRejectedValueOnce(new Error('Stale token'))
    const w = await open([1, 2])
    await process(w)
    expect(w.text()).toContain('Stale token')
    expect(w.text()).toContain('cash_intake.result_issued')
    expect(m.process).toHaveBeenCalledTimes(2)
    m.preview.mockImplementation((req: CashIntakeRequest) => ({ ...preview(req), token: 'fresh' }))
    await button(w, 'retry')
    expect(m.preview).toHaveBeenCalledTimes(3)
    await w.get('[data-invoice="1"] input').setValue(true)
    await process(w)
    expect(m.process).toHaveBeenCalledTimes(3)
    expect(m.process).toHaveBeenLastCalledWith(expect.objectContaining({ invoice_id: 1, token: 'fresh' }))
    w.unmount()
  })

  it('v automatickém režimu vydá jen bezpečné doklady a nezopakuje je po ručním potvrzení', async () => {
    m.preview.mockImplementation((req: CashIntakeRequest) => ({
      ...preview(req), auto_ready: req.invoice_id !== 2, blocked: req.invoice_id === 3 ? 'Kontrola' : null,
      kind: req.invoice_id === 4 ? 'unknown' : req.invoice_id === 5 ? 'cash_invoice' : 'cash_receipt',
      action: req.invoice_id === 5 ? 'settle' : 'receipt',
    }))
    const w = await open([1, 2, 3, 4, 5], 'import', true)
    expect(m.confirm).not.toHaveBeenCalled()
    expect(m.process).toHaveBeenCalledTimes(1)
    expect(m.process).toHaveBeenCalledWith(expect.objectContaining({ invoice_id: 1, automatic: true }))
    await process(w)
    expect(m.process.mock.calls.map(([r]) => r.invoice_id)).toEqual([1, 2, 4, 5])
    w.unmount()
  })

  it('po skončení licence ponechá i jistou účtenku k ručnímu schválení', async () => {
    m.commercial = false
    const w = await open([1], 'import', true)
    expect(m.process).not.toHaveBeenCalled()
    await process(w)
    expect(m.confirm).toHaveBeenCalledTimes(1)
    expect(m.process.mock.calls[0][0].automatic).toBeUndefined()
    w.unmount()
  })

  it('po změně firmy za běhu dávky neodešle další doklad', async () => {
    const w = await open([1, 2])
    m.process.mockImplementationOnce(async () => {
      m.supplier.currentSupplierId = 12
      return { status: 'issued', cash_document_id: 5 }
    })
    await process(w)
    expect(w.emitted('close')).toHaveLength(1)
    expect(m.process).toHaveBeenCalledTimes(1)
    w.unmount()
  })

  it('v nastavení vyžaduje pro automatiku režim auto a platnou pokladnu', async () => {
    m.settings.mockResolvedValue({ ...defaults, mode: 'invoice', cash_register_id: null, auto_issue: false })
    m.save.mockImplementation(async v => v)
    const w = mount(Settings, { props: { supplierId: 7 } })
    await flushPromises()
    const checkbox = w.findAll('input[type="checkbox"]').at(-1)!
    expect(checkbox.attributes('disabled')).toBeDefined()
    await w.findAll('select')[0].setValue('auto')
    expect(checkbox.attributes('disabled')).toBeDefined()
    await w.findAll('select')[1].setValue('8')
    await checkbox.setValue(true)
    await w.get('button').trigger('click')
    expect(m.save).toHaveBeenCalledWith(defaults)
    w.unmount()
  })
})
