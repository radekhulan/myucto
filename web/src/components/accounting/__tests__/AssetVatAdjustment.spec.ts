import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const m = vi.hoisted(() => ({ get: vi.fn(), save: vi.fn(), success: vi.fn(), error: vi.fn() }))
vi.mock('@/api/assets', () => ({ assetsApi: { vatAdjustment: m.get, saveVatAdjustment: m.save } }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.success, error: m.error }) }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: (n: number) => `${n} Kč` }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, values?: object) => values ? `${key}:${JSON.stringify(values)}` : key }) }))
vi.mock('@/components/ui/DateInput.vue', () => ({ default: { props: ['modelValue'], template: '<input :value="modelValue" />' } }))

import AssetVatAdjustment from '../AssetVatAdjustment.vue'

const item = { kind: 'asset', label: 'Budova', acquired_on: '2022-06-01', period_years: 10, input_vat: null, original_ratio_pct: 100, remaining_years: 5, amount: null }

describe('AssetVatAdjustment', () => {
  beforeEach(() => { vi.clearAllMocks() })

  it('chybějící údaje doplní uživatel a uloží se jen vstupy, částku vrátí server', async () => {
    m.get.mockResolvedValue({ state: 'needs_input', sale_date: '2027-03-15', supply_ratio_pct: 0, total: 0, items: [item] })
    m.save.mockResolvedValue({ state: 'saved', sale_date: '2027-03-15', supply_ratio_pct: 0, total: -1050000, items: [{ ...item, input_vat: 2100000, amount: -1050000 }] })
    const w = mount(AssetVatAdjustment, { props: { assetId: 7, canWrite: true } })
    await flushPromises()
    await w.get('[data-test="vat-adjustment-toggle"]').trigger('click')
    expect(w.get('[data-test="vat-adjustment-save"]').attributes('disabled')).toBeDefined()
    await w.get('[data-test="vat-adjustment-input"]').setValue('2100000')
    await w.get('[data-test="vat-adjustment-save"]').trigger('click')
    await flushPromises()
    expect(m.save).toHaveBeenCalledWith(7, { supply_ratio_pct: 0, items: [{ kind: 'asset', label: 'Budova', acquired_on: '2022-06-01', period_years: 10, input_vat: 2100000, original_ratio_pct: 100 }] })
    expect(w.text()).toContain('-1050000 Kč')
  })

  it('u neplátce nebo neprodané karty se nezobrazí', async () => {
    m.get.mockResolvedValue({ state: 'not_applicable', sale_date: null, supply_ratio_pct: null, total: 0, items: [] })
    const w = mount(AssetVatAdjustment, { props: { assetId: 7, canWrite: true } })
    await flushPromises()
    expect(w.find('[data-test="asset-vat-adjustment"]').exists()).toBe(false)
  })
})
