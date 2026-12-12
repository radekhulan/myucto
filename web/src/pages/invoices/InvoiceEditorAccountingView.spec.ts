import { flushPromises, shallowMount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createPinia, setActivePinia } from 'pinia'
import { useAuthStore } from '@/stores/auth'
import { accessLevelValue } from '@/security/permissions'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, nextTick, ref } from 'vue'

const m = vi.hoisted(() => ({ release: null as null | (() => void), loading: null as Promise<void> | null }))

vi.mock('@/composables/useUserPrefs', () => ({
  ensurePrefsLoaded: () => m.release && m.loading ? m.loading
    : (m.loading = new Promise<void>(resolve => { m.release = resolve })),
  getPagePrefs: () => ref({}),
  patchDisplayPrefs: vi.fn(),
}))
vi.mock('@/api/codebooks', () => ({
  codebooksApi: {
    vatRates: () => new Promise(() => {}),
    currencies: vi.fn(),
    units: vi.fn(),
  },
}))
vi.mock('@/api/vatClassifications', () => ({ vatClassificationsApi: { list: vi.fn() } }))
vi.mock('@/api/revenueCategories', () => ({ revenueCategoriesApi: { list: vi.fn() } }))
vi.mock('@/composables/useResultAccounts', () => ({
  useResultAccounts: () => ({
    available: computed(() => true),
    issuedItemAccounts: ref([]),
    load: () => Promise.resolve(),
  }),
}))

import { useSupplierStore } from '@/stores/supplier'
import { setLoadedDisplayPrefs } from '@/composables/useDisplayPrefs'
import InvoiceEditor from './InvoiceEditor.vue'

async function mountEditor() {
  const pinia = createPinia()
  setActivePinia(pinia)
  useAuthStore().$patch({ permissions: { accounting: accessLevelValue.write } })
  const store = useSupplierStore()
  store.availableSuppliers = [{ id: 1, accounting_mode: 'double_entry' } as never]
  store.currentSupplierId = 1
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/invoices/new', component: InvoiceEditor }],
  })
  await router.push('/invoices/new')
  await router.isReady()
  const wrapper = shallowMount(InvoiceEditor, {
    global: {
      plugins: [router, pinia, createI18n({ legacy: false, locale: 'cs', messages: { cs: {} }, missingWarn: false, fallbackWarn: false })],
      directives: { math: {} },
    },
  })
  const vm = wrapper.vm as unknown as {
    loaded: boolean
    form: { items: Array<Record<string, unknown>> }
    addItem: () => void
  }
  vm.loaded = true
  return { wrapper, vm }
}

const tick = () => new Promise(resolve => setTimeout(resolve, 0))
async function arrive(prefs: Record<string, unknown>) {
  await tick()
  setLoadedDisplayPrefs(prefs)
  m.release?.()
  m.release = null
  await flushPromises()
  await tick()
  await flushPromises()
}

const item = (extra: Record<string, unknown> = {}) => ({ description: 'Licence', quantity: 1, unit: 'ks', unit_price_without_vat: 100, vat_rate_id: 0, ...extra })
const textItem = () => ({ description: 'Poznámka', quantity: 0, unit: '', unit_price_without_vat: 0, vat_rate_id: null, item_kind: 'text' })
const opened = (wrapper: ReturnType<typeof shallowMount>) => wrapper.findAll('[data-test="invoice-item-details-row"]').length

describe('InvoiceEditor účetní pohled', () => {
  beforeEach(() => {
    setLoadedDisplayPrefs({})
    m.release = null
  })

  it('bez předvolby jsou položky zabalené, s předvolbou rozbalené', async () => {
    const closed = await mountEditor()
    await arrive({})
    closed.vm.form.items = [item(), item({ description: 'Servis' })]
    await nextTick()
    expect(opened(closed.wrapper)).toBe(0)
    expect(closed.wrapper.get('[data-test="accounting-view-toggle"]').attributes('aria-pressed')).toBe('false')
    closed.wrapper.unmount()

    const open = await mountEditor()
    await arrive({ posting_open: true })
    open.vm.form.items = [item(), item({ description: 'Servis' })]
    await nextTick()
    expect(opened(open.wrapper)).toBe(2)
    expect(open.wrapper.get('[data-test="accounting-view-toggle"]').attributes('aria-pressed')).toBe('true')
    open.wrapper.unmount()
  })

  it('bez práva zápisu do účetnictví není přepínač vidět a editor zůstane v jednoduchém pohledu', async () => {
    const { wrapper, vm } = await mountEditor()
    useAuthStore().permissions = { invoices: accessLevelValue.write }
    await arrive({ posting_open: true })
    vm.form.items = [item({ accrual_from: '2026-01-01', accrual_to: '2026-12-31' }), item({ description: 'Servis' })]
    await nextTick()
    expect(wrapper.find('[data-test="accounting-view-toggle"]').exists()).toBe(false)
    expect(wrapper.findAll('[data-test="invoice-item-accounting-row"]')).toHaveLength(0)
    expect(opened(wrapper)).toBe(0)
    const badge = wrapper.get('[data-test="item-accrual-badge"]')
    expect(badge.attributes('disabled')).toBeDefined()
    wrapper.unmount()
  })

  it('pozdě načtená předvolba rozbalí už zobrazené položky', async () => {
    const { wrapper, vm } = await mountEditor()
    vm.form.items = [item(), item({ description: 'Servis' })]
    await nextTick()
    expect(opened(wrapper)).toBe(0)
    await arrive({ posting_open: true })
    expect(opened(wrapper)).toBe(2)
    wrapper.unmount()
  })

  it('přepínač rozbalí a zabalí všechny položky, šipka dál funguje', async () => {
    const { wrapper, vm } = await mountEditor()
    await arrive({})
    vm.form.items = [item(), item({ description: 'Servis' })]
    await nextTick()
    const toggle = wrapper.get('[data-test="accounting-view-toggle"]')
    await toggle.trigger('click')
    expect(opened(wrapper)).toBe(2)
    expect(toggle.attributes('aria-pressed')).toBe('true')

    await wrapper.findAll('[data-test="item-details-toggle"]')[0].trigger('click')
    expect(opened(wrapper)).toBe(1)

    await toggle.trigger('click')
    expect(opened(wrapper)).toBe(0)
    expect(toggle.attributes('aria-pressed')).toBe('false')
    wrapper.unmount()
  })

  it('v účetním pohledu se rozbalí i nově přidaná položka, textová ne', async () => {
    const { wrapper, vm } = await mountEditor()
    await arrive({ posting_open: true })
    vm.form.items = [item()]
    await nextTick()
    expect(opened(wrapper)).toBe(1)
    vm.form.items.push(item({ description: 'Další' }), textItem())
    await nextTick()
    expect(opened(wrapper)).toBe(2)
    wrapper.unmount()
  })

  it('výchozí účet položky ukáže účet z náhledu zápisu', async () => {
    const { wrapper, vm } = await mountEditor()
    await arrive({ posting_open: true })
    vm.form.items = [item(), item({ description: 'Servis' })]
    await nextTick()
    const editor = vm as unknown as {
      editorPosting: {
        accounts: { value: unknown[] }
        setItemDefaults: (p: unknown) => void
      }
    }
    const placeholders = () => wrapper.findAll('[data-test="item-account-column"]')
      .map(l => l.findComponent({ name: 'ChartAccountSelect' }).props('placeholder'))
    expect(placeholders()).toEqual(['invoice.item_account.placeholder', 'invoice.item_account.placeholder'])

    editor.editorPosting.accounts.value = [{ id: 1, account_code: '602', name: 'Tržby z prodeje služeb' }]
    editor.editorPosting.setItemDefaults({ item_defaults: [{ order_index: 1, account_code: '602' }] })
    await nextTick()
    expect(placeholders()).toEqual(['invoice.item_account.placeholder', 'invoice.item_account.placeholder_resolved'])
    wrapper.unmount()
  })

  it('účetní pohled přesune účet z podrobností do podřádku pod položkou, sloupec Účet nepřidá', async () => {
    const { wrapper, vm } = await mountEditor()
    await arrive({})
    vm.form.items = [item(), item({ description: 'Servis' }), textItem()]
    await nextTick()
    expect(wrapper.findAll('[data-test="item-account-column"]')).toHaveLength(0)
    expect(wrapper.findAll('[data-test="invoice-item-accounting-row"]')).toHaveLength(0)
    const headers = () => wrapper.findAll('th').map(th => th.text())
    const headerCount = headers().length

    await wrapper.get('[data-test="accounting-view-toggle"]').trigger('click')
    expect(headers()).not.toContain('invoice.items_table.account')
    expect(headers()).toHaveLength(headerCount)
    const rows = wrapper.findAll('[data-test="invoice-item-accounting-row"]')
    expect(rows).toHaveLength(2)
    expect(rows[0].find('[data-test="item-account-column"]').exists()).toBe(true)
    expect(rows[0].find('.justify-end').exists()).toBe(true)
    // Podrobnosti (členění DPH) jsou ve stejném podřádku, ne v dalším řádku tabulky.
    expect(rows[0].find('[data-test="invoice-item-details-row"]').exists()).toBe(true)
    expect(rows[0].find('[data-test="invoice-item-vat-classification"]').exists()).toBe(true)
    expect(wrapper.findAll('tbody tr').length).toBe(5)
    expect(wrapper.findAll('[data-test="item-account-column"]')).toHaveLength(2)
    expect(wrapper.findAll('[data-test="invoice-item-details-row"]')).toHaveLength(2)
    expect(wrapper.find('[data-test="invoice-item-account"]').exists()).toBe(false)
    expect(wrapper.findAll('[data-test="invoice-item-vat-classification"]')).toHaveLength(2)
    wrapper.unmount()
  })

  it('přepínač účetního pohledu je tlačítko s ikonou a zvýrazněným zapnutým stavem', async () => {
    const { wrapper, vm } = await mountEditor()
    await arrive({})
    vm.form.items = [item()]
    await nextTick()
    const toggle = wrapper.get('[data-test="accounting-view-toggle"]')
    expect(toggle.find('svg').exists()).toBe(true)
    expect(toggle.classes()).toContain('h-8!')
    expect(toggle.classes()).toContain('border-neutral-300')
    await toggle.trigger('click')
    expect(toggle.attributes('aria-pressed')).toBe('true')
    expect(toggle.classes()).toContain('bg-primary-50')
    expect(wrapper.find('[data-test="accrual-toggle"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('časové rozlišení je jen v účetním pohledu, mimo něj má položka příznak, který pohled zapne', async () => {
    const { wrapper, vm } = await mountEditor()
    await arrive({})
    vm.form.items = [item({ accrual_from: '2026-01-01', accrual_to: '2026-12-31' }), item({ description: 'Servis' })]
    await nextTick()
    expect(wrapper.findAllComponents({ name: 'ItemAccrualFields' })).toHaveLength(0)
    const badges = wrapper.findAll('[data-test="item-accrual-badge"]')
    expect(badges).toHaveLength(1)
    expect(badges[0].text()).toBe('accrual_period.flag')
    expect(badges[0].attributes('title')).toBe('accrual_period.flag_title')

    await badges[0].trigger('click')
    expect(wrapper.get('[data-test="accounting-view-toggle"]').attributes('aria-pressed')).toBe('true')
    expect(wrapper.findAll('[data-test="item-accrual-badge"]')).toHaveLength(0)
    const rows = wrapper.findAll('[data-test="invoice-item-accounting-row"]')
    expect(rows).toHaveLength(2)
    const fields = rows[0].findComponent({ name: 'ItemAccrualFields' })
    expect(fields.exists()).toBe(true)
    expect(fields.props('inline')).toBe(true)
    expect(fields.props('from')).toBe('2026-01-01')
    wrapper.unmount()
  })
})
