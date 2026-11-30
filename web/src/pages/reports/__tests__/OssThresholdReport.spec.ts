import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, RouterLinkStub, shallowMount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { createPinia } from 'pinia'
import type { SupplierBrief } from '@/api/auth'
import type { OssThresholdAnnualProgress, OssThresholdItem, OssThresholdProgress } from '@/api/reports'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import OssThresholdCard from '@/components/reports/OssThresholdCard.vue'
import OssThresholdReview from '@/components/reports/OssThresholdReview.vue'
import OssThresholdReport from '../OssThresholdReport.vue'

const m = vi.hoisted(() => ({
  ossThreshold: vi.fn(),
  ossThresholdItems: vi.fn(),
  classifyOssThresholdItem: vi.fn(),
}))
vi.mock('@/api/reports', () => ({ reportsApi: m }))

function annual(year: number, patch: Partial<OssThresholdAnnualProgress> = {}): OssThresholdAnnualProgress {
  return {
    year, threshold_eur: 10000, total_eur: 0, pct: 0, exceeded: false, exceeded_on: null,
    near_threshold: false, by_country: [], unclassified_rows: 0, unconverted_rows: 0, warnings: [],
    ...patch,
  }
}

function progress(patch: Partial<OssThresholdProgress> = {}): OssThresholdProgress {
  return { ...annual(2026), previous_year: annual(2025), exceeded_in_either_year: false, ...patch }
}

const item: OssThresholdItem = {
  invoice_item_id: 11, invoice_id: 25, document_number: 'TEST-25', description: 'Testovací položka',
  tax_date: '2026-01-01', country: 'CZ', amount: 1000, currency: 'CZK',
  classification: null, destination_country: null, fingerprint: 'snapshot-11',
}

function context(canWrite = false) {
  const pinia = createPinia()
  const supplier = useSupplierStore(pinia)
  supplier.setAvailable([
    { id: 1, oss_enabled: false } as SupplierBrief,
    { id: 2, oss_enabled: true } as SupplierBrief,
  ], 1)
  supplier.setSupplier(1)
  useAuthStore(pinia).$patch({ permissions: { reports: canWrite ? 2 : 1 }, profileHydrated: true })
  return {
    supplier,
    plugins: [pinia, createI18n({
      legacy: false, locale: 'cs', messages: { cs: {} }, missingWarn: false, fallbackWarn: false,
    })],
  }
}

beforeEach(() => {
  vi.resetAllMocks()
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(new Date('2025-12-31T23:15:00Z'))
  m.ossThreshold.mockResolvedValue(progress())
  m.ossThresholdItems.mockResolvedValue({ items: [item], page: 1, per_page: 50, total: 1 })
  m.classifyOssThresholdItem.mockResolvedValue({ invoice_item_id: item.invoice_item_id, classification: 'tbe_service' })
})
afterEach(() => { vi.useRealTimers() })

describe('sledování prahu OSS', () => {
  it('bez OSS načte jediným dotazem pražský aktuální rok a zobrazí předchozí překročení i blížící se limit', async () => {
    m.ossThreshold.mockResolvedValue(progress({
      total_eur: 8200, pct: 82, near_threshold: true, unclassified_rows: 3,
      previous_year: annual(2025, { total_eur: 12000, pct: 120, exceeded: true, exceeded_on: '2025-11-15' }),
      exceeded_in_either_year: true,
    }))
    const wrapper = shallowMount(OssThresholdReport, {
      global: { plugins: context().plugins, stubs: { OssThresholdCard: false, RouterLink: RouterLinkStub } },
    })
    await flushPromises()
    expect(m.ossThreshold).toHaveBeenCalledExactlyOnceWith(2026)
    expect(wrapper.findAllComponents(OssThresholdCard).map(card => card.props('progress').year)).toEqual([2026, 2025])
    expect(wrapper.get('[data-test="oss-threshold-near"]').text()).toContain('threshold_near')
    expect(wrapper.get('[data-test="oss-threshold-unclassified"]').text()).toContain('threshold_unclassified')
    expect(wrapper.get('[data-test="oss-threshold-exceeded"]').text()).toContain('threshold_exceeded_on')
    expect(wrapper.get('[data-test="oss-threshold-legal-effect"]').text()).toContain('threshold_previous_effect')
    expect(wrapper.findComponent(RouterLinkStub).exists()).toBe(false)
    wrapper.unmount()
  })

  it('stará odpověď nepřepíše přehled nové firmy', async () => {
    let resolveOld!: (value: OssThresholdProgress) => void
    m.ossThreshold.mockImplementationOnce(() => new Promise(resolve => { resolveOld = resolve }))
    m.ossThreshold.mockResolvedValue(progress({ total_eur: 77 }))
    const { supplier, plugins } = context()
    const wrapper = shallowMount(OssThresholdReport, { global: { plugins, stubs: { RouterLink: RouterLinkStub } } })
    supplier.setSupplier(2)
    await flushPromises()
    expect(wrapper.getComponent(RouterLinkStub).props('to')).toEqual({ name: 'reports-oss' })
    resolveOld(progress({ total_eur: 999 }))
    await flushPromises()
    expect(wrapper.getComponent(OssThresholdCard).props('progress').total_eur).toBe(77)
    wrapper.unmount()
  })
})

function mountReview(canWrite: boolean) {
  return shallowMount(OssThresholdReview, {
    props: { currentYear: 2026, previousYear: 2025 },
    global: {
      plugins: context(canWrite).plugins,
      stubs: {
        DialogActions: false,
        teleport: false,
        Modal: { template: '<section><slot /><slot name="footer" /></section>' },
        CountrySelect: {
          props: ['modelValue', 'additionalOptions'],
          emits: ['update:modelValue'],
          template: '<input data-test="oss-review-destination" :value="modelValue" :data-extra="additionalOptions.map(o => o.value).join()" @input="$emit(\'update:modelValue\', $event.target.value)" />',
        },
        RouterLink: RouterLinkStub,
      },
    },
  })
}

describe('posouzení položek pro práh OSS', () => {
  it('uživateli s právem číst zobrazí položku bez úprav a přepíná roky a filtry', async () => {
    const wrapper = mountReview(false)
    await flushPromises()
    expect(wrapper.text()).toContain('TEST-25')
    expect(wrapper.find('[data-test="oss-review-edit"]').exists()).toBe(false)
    expect(m.ossThresholdItems).toHaveBeenCalledExactlyOnceWith(2026, 1, 'unclassified', false)

    await wrapper.get('[data-test="oss-review-year"]').setValue('2025')
    await wrapper.get('[data-test="oss-review-status"]').setValue('all')
    await wrapper.get('input[type="checkbox"]').setValue(true)
    await flushPromises()
    expect(m.ossThresholdItems).toHaveBeenLastCalledWith(2025, 1, 'all', true)
    expect(m.classifyOssThresholdItem).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('uloží ručně určené TBE plnění s cílovým státem a otiskem a vyžádá nový součet', async () => {
    const wrapper = mountReview(true)
    await flushPromises()
    await wrapper.get('[data-test="oss-review-edit"]').trigger('click')
    await wrapper.get('[data-test="oss-review-classification"]').setValue('tbe_service')
    const save = wrapper.get('[data-action="save"]')
    expect(save.attributes('disabled')).toBeDefined()
    await wrapper.get('[data-test="oss-review-destination"]').setValue('SK')
    expect(save.attributes('disabled')).toBeUndefined()
    await save.trigger('click')
    await flushPromises()

    expect(m.classifyOssThresholdItem).toHaveBeenCalledExactlyOnceWith(11, {
      classification: 'tbe_service', destination_country: 'SK', fingerprint: item.fingerprint,
    })
    expect(wrapper.emitted('saved')).toHaveLength(1)
    expect(m.ossThresholdItems).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })

  it('při změně dokladu zabrání opakování starého rozhodnutí a nabídne obnovu řádků', async () => {
    m.classifyOssThresholdItem.mockRejectedValue({ response: {
      data: { error: { code: 'item_changed', message: 'Doklad se změnil.' } },
    } })
    const wrapper = mountReview(true)
    await flushPromises()
    await wrapper.get('[data-test="oss-review-edit"]').trigger('click')
    await wrapper.get('[data-test="oss-review-classification"]').setValue('excluded')
    await wrapper.get('[data-action="save"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[role="alert"]').text()).toBe('Doklad se změnil.')
    expect(wrapper.find('[data-action="save"]').exists()).toBe(false)
    await wrapper.get('[data-action="refresh"]').trigger('click')
    await flushPromises()
    expect(m.ossThresholdItems).toHaveBeenCalledTimes(2)
    expect(wrapper.emitted('saved')).toBeUndefined()
    wrapper.unmount()
  })

  it('nabídne Severní Irsko pouze pro zboží a při přepnutí na službu volbu zruší', async () => {
    const wrapper = mountReview(true)
    await flushPromises()
    await wrapper.get('[data-test="oss-review-edit"]').trigger('click')
    const classification = wrapper.get('[data-test="oss-review-classification"]')
    const save = wrapper.get('[data-action="save"]')
    await classification.setValue('distance_goods')
    const destination = wrapper.get<HTMLInputElement>('[data-test="oss-review-destination"]')
    expect(destination.attributes('data-extra')).toBe('XI')
    await destination.setValue('XI')
    expect(save.attributes('disabled')).toBeUndefined()

    await classification.setValue('tbe_service')
    expect(destination.attributes('data-extra')).toBe('')
    expect(destination.element.value).toBe('')
    expect(save.attributes('disabled')).toBeDefined()

    await classification.setValue('distance_goods')
    await destination.setValue('XI')
    await save.trigger('click')
    expect(m.classifyOssThresholdItem).toHaveBeenCalledExactlyOnceWith(11, {
      classification: 'distance_goods', destination_country: 'XI', fingerprint: item.fingerprint,
    })
    wrapper.unmount()
  })
})
