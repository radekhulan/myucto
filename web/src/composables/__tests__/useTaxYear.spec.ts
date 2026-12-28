import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick, type Ref } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useYearQuery, type YearQueryOptions } from '@/composables/useTaxYear'

vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ user: { id: 5 } }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 3 }) }))

async function setup(path: string, remember?: string, extra: Partial<YearQueryOptions> = {}) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/reports/vat-coefficient', component: { render: () => null } },
      { path: '/invoices', component: { render: () => null } },
    ],
  })
  await router.push(path)
  await router.isReady()
  let year!: Ref<number>
  const Page = defineComponent({ setup() { year = useYearQuery({ fallback: () => 2090, remember, ...extra }); return () => h('div') } })
  mount(Page, { global: { plugins: [router] } })
  await flushPromises()
  return { router, year: () => year }
}

describe('useYearQuery', () => {
  beforeEach(() => localStorage.clear())

  it('writes the selected year into the address so a window reload keeps it', async () => {
    const { router, year } = await setup('/reports/vat-coefficient')
    expect(year().value).toBe(2090)
    expect(router.currentRoute.value.query.year).toBe('2090')
    year().value = 2088
    await flushPromises()
    expect(router.currentRoute.value.query.year).toBe('2088')
    await router.push('/reports/vat-coefficient?year=2087')
    await flushPromises()
    expect(year().value).toBe(2087)
  })

  it('ignores other routes while the page stays alive in the background', async () => {
    const { router, year } = await setup('/reports/vat-coefficient?year=2088')
    await router.push('/invoices')
    await flushPromises()
    year().value = 2086
    await nextTick()
    await flushPromises()
    expect(router.currentRoute.value.fullPath).toBe('/invoices')
  })

  it('remembers the year per company only for a named group', async () => {
    const plain = await setup('/reports/vat-coefficient?year=2085')
    expect(plain.year().value).toBe(2085)
    expect(localStorage.length).toBe(0)
    const shared = await setup('/reports/vat-coefficient?year=2084', 'tax')
    expect(shared.year().value).toBe(2084)
    expect(localStorage.getItem('myinvoice.year.tax.5.3')).toBe('2084')
    const next = await setup('/reports/vat-coefficient', 'tax')
    expect(next.year().value).toBe(2084)
  })

  it('does not write a half-typed year into the address', async () => {
    const { router, year } = await setup('/reports/vat-coefficient?year=2088')
    year().value = 20
    await flushPromises()
    expect(router.currentRoute.value.query.year).toBe('2088')
    year().value = 2083
    await flushPromises()
    expect(router.currentRoute.value.query.year).toBe('2083')
  })

  it('panel with its own key writes only a chosen year and keeps other keys', async () => {
    const { router, year } = await setup('/reports/vat-coefficient?other=1', undefined, { queryKey: 'panelYear', writeDefault: false })
    expect(year().value).toBe(2090)
    expect(router.currentRoute.value.query).toEqual({ other: '1' })
    year().value = 2082
    await flushPromises()
    expect(router.currentRoute.value.query).toEqual({ other: '1', panelYear: '2082' })
    await router.push('/reports/vat-coefficient?other=1&panelYear=2081')
    await flushPromises()
    expect(year().value).toBe(2081)
  })

  it('druhé období téhož roku (20262) přijme jen stránka účetních období, ostatní vezmou jeho rok', async () => {
    const periods = await setup('/reports/vat-coefficient?year=20262', 'tax', { periods: true })
    expect(periods.year().value).toBe(20262)
    expect(localStorage.getItem('myinvoice.year.tax.5.3')).toBe('20262')
    expect((await setup('/reports/vat-coefficient', 'tax', { periods: true })).year().value).toBe(20262)
    expect((await setup('/reports/vat-coefficient', 'tax')).year().value).toBe(2026)
    expect((await setup('/reports/vat-coefficient?year=20262')).year().value).toBe(2090)
    expect((await setup('/reports/vat-coefficient?year=20261', undefined, { periods: true })).year().value).toBe(2090)
  })

  it('falls back to the default year outside the router', () => {
    let year!: Ref<number>
    const Page = defineComponent({ setup() { year = useYearQuery({ fallback: () => 2079 }); return () => h('div') } })
    mount(Page)
    expect(year.value).toBe(2079)
  })
})
