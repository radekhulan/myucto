import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { AssetDetail } from '@/api/assets'
import AssetEditor from '../AssetEditor.vue'

const m = vi.hoisted(() => ({
  previewRevision: vi.fn(), revise: vi.fn(), assetWrite: true, depreciationLevel: 2, get: vi.fn(), plan: vi.fn(), update: vi.fn(), create: vi.fn(), putIntoUse: vi.fn(), revertPutIntoUse: vi.fn(),
  push: vi.fn(), error: vi.fn(), success: vi.fn(), warning: vi.fn(),
  mode: 'double_entry', loadDimensions: vi.fn(), saveDimensions: vi.fn(),
}))
vi.mock('@/api/assets', () => ({ assetsApi: { previewRevision: m.previewRevision, revise: m.revise, get: m.get, plan: m.plan, update: m.update, create: m.create, putIntoUse: m.putIntoUse, revertPutIntoUse: m.revertPutIntoUse } }))
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: async () => [] } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: (permission: string) => permission === 'assets.write' ? m.assetWrite : permission === 'assets.depreciation' ? m.depreciationLevel >= 2 : true }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { accounting_mode: m.mode } }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: m.error, success: m.success, warning: m.warning }) }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: (value: unknown) => String(value), formatDate: (value: unknown) => String(value), formatMonth: (value: unknown) => String(value), formatDateTime: (value: unknown) => String(value), formatMoneyMinor: (value: unknown) => `minor:${value}` }))
vi.mock('@/composables/useDocumentDimensions', async () => {
  const { ref } = await import('vue')
  return { useDocumentDimensions: () => ({ enabled: ref(false), header: ref({}), canEdit: ref(true), hasAutoFilled: ref(false), load: m.loadDimensions, save: m.saveDimensions, watchDefaults: vi.fn() }) }
})
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, values?: object) => values ? `${key}:${JSON.stringify(values)}` : key }) }))
vi.mock('vue-router', () => ({ useRoute: () => ({ params: { id: '9' }, query: {} }), useRouter: () => ({ push: m.push }) }))

function asset(overrides: Partial<AssetDetail> = {}): AssetDetail {
  return {
    id: 9, supplier_id: 1, inventory_number: 'SYNTHETIC-9', name: 'Synthetic vehicle', description: null,
    kind: 'tangible', asset_account_code: '022', accumulated_account_code: '082', acquisition_account_code: '042',
    purchase_invoice_id: null, purchase_invoice_item_id: null, input_price: 1000, acquisition_date: '2030-03-01',
    put_into_use_date: '2030-03-01', disposal_date: null, disposal_type: null, disposal_price: null,
    status: 'in_use', tax_method: 'extraordinary', tax_group: null, tax_first_year_increase: 'none', is_first_owner: true,
    is_m1_vehicle: false, m1_limit_exception: false, is_zero_emission: true, opening_tax_years: 0, opening_tax_amount: 0,
    opening_acc_months: 0, opening_acc_amount: 0, acc_useful_life_months: 24, acc_method: 'straight_line', acc_residual_value: 0,
    created_at: '2030-01-01', updated_at: '2030-01-01', imported_depreciation_plan: null,
    locked: { tax_params: true, acquisition: true }, ...overrides,
  }
}
const stubs = {
  RouterLink: { props: ['to'], template: '<a><slot /></a>' },
  SearchableSelect: { props: ['disabled', 'modelValue'], template: '<input :disabled="disabled" :value="modelValue" />' },
  DateInput: { props: ['disabled', 'modelValue'], template: '<input type="date" :disabled="disabled" :value="modelValue" />' },
  DimensionFields: true, DocumentDimensionsPanel: true,
}
async function editor() { const wrapper = mount(AssetEditor, { global: { stubs } }); await flushPromises(); return wrapper }

beforeEach(() => {
  vi.resetAllMocks()
  m.mode = 'double_entry'
  m.assetWrite = true
  m.update.mockResolvedValue({ asset: asset(), warnings: [] })
})

describe('Asset card fields for DPPO table B', () => {
  it('lets a locked extraordinary card without group pick group 1 or 2', async () => {
    m.get.mockResolvedValue(asset())
    const wrapper = await editor()
    const select = wrapper.get('[data-testid="asset-tax-group"]')
    expect((select.element as HTMLSelectElement).disabled).toBe(false)
    expect(select.findAll('option').map(o => o.element.value)).toEqual(['1', '2'])
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(m.update).toHaveBeenCalledWith(9, expect.objectContaining({ tax_group: 2 }))
  })

  it('keeps the group locked once the card has one', async () => {
    m.get.mockResolvedValue(asset({ tax_group: 2 }))
    const wrapper = await editor()
    expect((wrapper.get('[data-testid="asset-tax-group"]').element as HTMLSelectElement).disabled).toBe(true)
  })

  it('sends the solar flag of a tangible card', async () => {
    m.get.mockResolvedValue(asset({ tax_method: 'none', is_zero_emission: false, is_first_owner: false }))
    const wrapper = await editor()
    await wrapper.get('[data-testid="asset-solar-30b"]').setValue(true)
    await wrapper.get('[data-testid="asset-tax-group"]').setValue('4')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(m.update).toHaveBeenCalledWith(9, expect.objectContaining({ is_solar_30b: true, tax_group: 4 }))
  })
})
