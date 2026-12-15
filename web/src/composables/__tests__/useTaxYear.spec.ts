import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick, type Ref } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useYearQuery } from '@/composables/useTaxYear'

vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ user: { id: 5 } }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 3 }) }))

async function setup(path: string, remember?: string) {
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
  const Page = defineComponent({ setup() { year = useYearQuery({ fallback: () => 2090, remember }); return () => h('div') } })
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
})
