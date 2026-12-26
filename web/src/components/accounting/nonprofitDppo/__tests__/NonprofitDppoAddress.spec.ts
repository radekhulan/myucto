import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { ref } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import View from '@/views/NonprofitDppoView.vue'

// Adresa a výběr období společně: skutečný router, obrazovka i pracovní plocha.
const api = vi.hoisted(() => ({ periods: vi.fn(), profile: vi.fn(), savings: vi.fn(), acceptance: vi.fn() }))
vi.mock('@/api/nonprofitDppo', () => ({ nonprofitDppoApi: api }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: String, formatMoneyWhole: String, formatDate: String }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key, locale: ref('cs') }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ user: { id: 1 }, csrfToken: 'synthetic-csrf', can: () => true }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 1 }) }))
const period = (id: number, year: number) => ({ id, supplier_id: 1, fiscal_year: year, starts_on: `${year}-01-01`, ends_on: `${year}-12-31`, status: 'open', closed_at: null, created_at: '' })
afterEach(() => { vi.useRealTimers() })
beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-03-01T12:00:00Z') })
  vi.resetAllMocks()
  api.periods.mockResolvedValue([period(7, 2026), period(8, 2025)])
  api.profile.mockImplementation((_supplier: number, id: number) => Promise.resolve({ period: period(id, id === 7 ? 2026 : 2025), latest: null, kinds: [], entity_types: [], capabilities: { can_confirm: true, native_dppo: false, filing_ready: false, preparation_findings: [] } }))
  api.savings.mockResolvedValue({ capabilities: { can_confirm: true }, sources: [] })
  api.acceptance.mockResolvedValue(null)
})

it('keeps the notice of a missing year in step with the address, back button included', async () => {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/dppo', name: 'accounting-nonprofit-dppo', component: View }] })
  await router.push('/dppo?period=7')
  const w = mount(View, { global: { plugins: [router], stubs: { ActionBar: true, DateInput: true } } }); await flushPromises()
  const notice = () => w.find('[data-test=missing-year]').exists()
  expect(notice()).toBe(false)
  await router.push('/dppo?year=2019'); await flushPromises()
  expect(notice()).toBe(true)
  router.back(); await flushPromises()
  expect(router.currentRoute.value.query).toEqual({ period: '7' })
  expect(notice()).toBe(false)
  w.unmount()
  // První otevření: výběr se do adresy zapíše sám a upozornění nesmí zrušit.
  await router.push('/dppo?year=2019')
  const first = mount(View, { global: { plugins: [router], stubs: { ActionBar: true, DateInput: true } } }); await flushPromises()
  // Rok bez období: platí výchozí období, tedy poslední ukončené (2025).
  expect(router.currentRoute.value.query).toEqual({ period: '8' })
  expect(first.find('[data-test=missing-year]').exists()).toBe(true)
  first.unmount()
})

it('settles the year of a repeated income tax link on its period without looping', async () => {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/dppo', name: 'accounting-nonprofit-dppo', component: View }] })
  const replace = vi.spyOn(router, 'replace')
  await router.push('/dppo?year=2025')
  const w = mount(View, { global: { plugins: [router], stubs: { ActionBar: true, DateInput: true } } }); await flushPromises()
  expect(router.currentRoute.value.query).toEqual({ period: '8' })
  await w.get('[data-field=period]').setValue('7'); await flushPromises()
  expect(router.currentRoute.value.query).toEqual({ period: '7' })
  await router.push('/dppo?year=2025'); await flushPromises()
  expect(router.currentRoute.value.query).toEqual({ period: '8' })
  expect(api.profile.mock.calls).toEqual([[1, 8], [1, 7], [1, 8]])
  expect(replace).toHaveBeenCalledTimes(3)
  w.unmount()
})
