import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const m = vi.hoisted(() => ({ s78: vi.fn(), asset: vi.fn(), create: vi.fn(), ratio: vi.fn(), error: vi.fn(), success: vi.fn() }))
vi.mock('@/api/reports', () => ({ reportsApi: { s78: m.s78, s78Asset: m.asset, s78Create: m.create, s78Ratio: m.ratio, s78Delete: vi.fn() } }))
vi.mock('@/api/assets', () => ({ assetsApi: { list: vi.fn() } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.success, error: m.error }) }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: (n: number) => `${n} Kč`, formatDate: (d: string) => d }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/components/ui/Modal.vue', () => ({ default: { template: '<div><slot /><slot name="footer" /></div>' } }))
vi.mock('@/components/ui/SearchableSelect.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/components/ui/DateInput.vue', () => ({ default: { props: ['modelValue'], template: '<input :value="modelValue" />' } }))

import VatAssetAdjustments from '../VatAssetAdjustments.vue'

const row = { id: 4, label: 'Budova', asset_id: null, acquired_on: '2024-06-01', period_years: 10, original_vat: 200000, original_ratio_pct: 60,
  ratio_source: 'usage', current_ratio_pct: null, manual: false, amount: 0, applies: false, needs_input: true, reason: '' }
const overview = (over: object = {}) => ({ year: 2026, coefficient: 80, coefficient_error: null, rows: [row], total: 0, candidates: [], ...over })

describe('VatAssetAdjustments', () => {
  beforeEach(() => { vi.clearAllMocks() })

  it('nárok roku uloží a převezme přepočet ze serveru', async () => {
    m.s78.mockResolvedValue(overview())
    m.ratio.mockResolvedValue(overview({ total: 6000, rows: [{ ...row, current_ratio_pct: 90, needs_input: false, amount: 6000 }] }))
    const w = mount(VatAssetAdjustments, { props: { year: 2026 } })
    await flushPromises()
    await w.get('[data-test="s78-ratio"]').setValue('90')
    await flushPromises()
    expect(m.ratio).toHaveBeenCalledWith(4, 2026, 90)
    expect(w.get('[data-test="s78-total"]').text()).toBe('6000 Kč')
    await w.get('[data-test="s78-ratio"]').setValue('101')
    expect(m.ratio).toHaveBeenCalledTimes(1)
  })

  it('beze změny zadá původní odpočet', async () => {
    m.s78.mockResolvedValue(overview())
    m.ratio.mockResolvedValue(overview())
    const w = mount(VatAssetAdjustments, { props: { year: 2026 } })
    await flushPromises()
    await w.get('[data-test="s78-unchanged"]').trigger('click')
    expect(m.ratio).toHaveBeenCalledWith(4, 2026, 60)
  })

  it('chybějící kartu předvyplní a po chybě nezaloží uložený řádek znovu', async () => {
    m.s78.mockResolvedValue(overview({ rows: [], candidates: [{ id: 9, name: 'Linka', inventory_number: 'S-1', acquired_on: '2024-06-01' }] }))
    const item = { label: 'Linka', acquired_on: '2024-06-01', period_years: 5, input_vat: 210000, original_ratio_pct: null }
    m.asset.mockResolvedValue([item, { ...item, label: 'Zhodnocení' }])
    m.create.mockResolvedValueOnce({ id: 1 }).mockRejectedValueOnce(new Error('x')).mockResolvedValue({ id: 2 })
    const w = mount(VatAssetAdjustments, { props: { year: 2026 } })
    await flushPromises()
    await w.get('[data-test="s78-candidates"] button').trigger('click')
    await flushPromises()
    expect(w.get('[data-test="s78-save"]').attributes('disabled')).toBeDefined()
    for (const input of w.findAll('[data-test="s78-original"]')) await input.setValue('60')
    await w.get('[data-test="s78-save"]').trigger('click')
    await flushPromises()
    expect(w.findAll('[data-test="s78-draft"]')).toHaveLength(1)
    await w.get('[data-test="s78-save"]').trigger('click')
    await flushPromises()
    expect(m.create.mock.calls.map(c => [c[0].label, c[0].ratio_source, c[0].asset_id])).toEqual([['Linka', 'coefficient', 9], ['Zhodnocení', 'coefficient', 9], ['Zhodnocení', 'coefficient', 9]])
  })
})
