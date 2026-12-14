import { flushPromises, shallowMount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createPinia } from 'pinia'
import { ref } from 'vue'
import { describe, expect, it, vi } from 'vitest'
import type { SupplierBrief } from '@/api/auth'
import { invoicesApi, type Invoice, type InvoiceItem, type InvoicePayload } from '@/api/invoices'
import type { TablePrefs } from '@/api/preferences'
import DateInput from '@/components/ui/DateInput.vue'
import DensityToggle from '@/components/ui/DensityToggle.vue'
import { useSupplierStore } from '@/stores/supplier'
import { btnIconSm } from '@/components/ui/buttonStyles'

const tablePrefs = ref<Record<string, TablePrefs>>({})
vi.mock('@/composables/useUserPrefs', async importOriginal => {
  const { computed } = await import('vue')
  const actual = await importOriginal<typeof import('@/composables/useUserPrefs')>()
  return {
    ...actual,
    ensurePrefsLoaded: async () => undefined,
    getPagePrefs: (page: string) => computed(() => tablePrefs.value[page] ?? {}),
    patchPagePrefs: (page: string, patch: TablePrefs) => {
      tablePrefs.value = { ...tablePrefs.value, [page]: { ...tablePrefs.value[page], ...patch } }
    },
  }
})

vi.mock('@/api/codebooks', () => ({
  codebooksApi: {
    vatRates: vi.fn().mockResolvedValue([]),
    currencies: vi.fn().mockResolvedValue([{ id: 1, code: 'CZK', is_default: true }]),
    units: vi.fn().mockResolvedValue([]),
  },
}))
vi.mock('@/api/vatClassifications', () => ({ vatClassificationsApi: { list: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/revenueCategories', () => ({ revenueCategoriesApi: { list: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/priceList', () => ({ priceListApi: { list: vi.fn().mockResolvedValue({ data: [] }) } }))
vi.mock('@/api/cash', () => ({ cashApi: { listRegisters: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/invoices', async importOriginal => {
  const actual = await importOriginal<typeof import('@/api/invoices')>()
  return {
    ...actual,
    invoicesApi: {
      ...actual.invoicesApi,
      get: vi.fn(),
      getWorkReport: vi.fn().mockResolvedValue(null),
      listAttachments: vi.fn().mockResolvedValue([]),
      previewVarsymbol: vi.fn().mockResolvedValue({ varsymbol: '123', has_template: true }),
    },
  }
})

import InvoiceEditor from './InvoiceEditor.vue'

interface EditorVm {
  form: { invoice_type: string; due_date: string; items: Array<Record<string, unknown>> }
  retention: { enabled: boolean; mode: 'percent' | 'amount'; percent: number | null; amount: number | null; due_date: string; note: string }
  retentionPreview: number
  retentionAmountNow: number
  retentionClientErr: Record<string, string>
  computed_totals: { with_vat: number; amount_to_pay: number }
  buildPayload: (items: InvoiceItem[]) => InvoicePayload
}

const syntheticInvoice = (extra: Partial<Invoice> = {}): Invoice => ({
  id: 41,
  status: 'draft',
  invoice_type: 'invoice',
  issue_date: '2026-11-01',
  tax_date: '2026-11-01',
  due_date: '2026-11-15',
  currency: 'CZK',
  currency_id: 1,
  client_id: null,
  advance_paid_amount: 0,
  reverse_charge: false,
  is_simplified: false,
  language: 'cs',
  items: [{ id: 1, description: 'Stavební práce', quantity: 1, unit: 'ks', unit_price_without_vat: 10000, vat_rate_id: null, item_kind: 'standard' }],
  ...extra,
} as unknown as Invoice)

async function mountEditor(invoice?: Invoice, density?: TablePrefs['density'], supplier: Partial<SupplierBrief> = {}) {
  tablePrefs.value = density ? { 'document-density.sales-editor': { density } } : {}
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/invoices/new', component: InvoiceEditor },
      { path: '/invoices/:id/edit', component: InvoiceEditor },
    ],
  })
  if (invoice) vi.mocked(invoicesApi.get).mockResolvedValue(invoice)
  await router.push(invoice ? `/invoices/${invoice.id}/edit` : '/invoices/new')
  const pinia = createPinia()
  useSupplierStore(pinia).setAvailable([{ id: 1, is_vat_payer: false, ...supplier } as SupplierBrief], 1)
  const i18n = createI18n({ legacy: false, locale: 'cs', missingWarn: false, fallbackWarn: false, messages: { cs: {} } })
  const wrapper = shallowMount(InvoiceEditor, {
    global: {
      plugins: [router, pinia, i18n],
      directives: { math: {} },
      stubs: { Teleport: false, RowActionsMenu: false, WorkspaceTeleport: { template: '<slot />' } },
    },
  })
  await flushPromises()
  const vm = wrapper.vm as unknown as EditorVm
  return { wrapper, vm }
}

async function openRetention(wrapper: Awaited<ReturnType<typeof mountEditor>>['wrapper']) {
  await wrapper.get('[data-test="doc-options-more"] button').trigger('click')
  await wrapper.get('[data-action="retention"]').trigger('click')
}

function setTotal(vm: EditorVm, amount: number) {
  vm.form.items = [{ description: 'Stavební práce', quantity: 1, unit: 'ks', unit_price_without_vat: amount, vat_rate_id: null }]
}

describe('Pozastávka v editoru faktury', () => {
  it('bez pozastávky sekci nevykreslí, volba v dalších volbách dokladu existuje a payload ji neobsahuje', async () => {
    const { wrapper, vm } = await mountEditor()
    setTotal(vm, 1000)
    await flushPromises()
    expect(wrapper.find('[data-test="retention-option"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="doc-options-more"]').exists()).toBe(true)
    await openRetention(wrapper)
    expect(wrapper.find('[data-test="retention-toggle"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="retention-section"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="summary-retention"]').exists()).toBe(false)
    const payload = vm.buildPayload(vm.form.items as unknown as InvoiceItem[])
    expect(Object.keys(payload).filter(k => k.startsWith('retention_'))).toEqual([])
    wrapper.unmount()
  })

  it('zapnutí volbou zobrazí sekci, přepíná % a částku a počítá K úhradě nyní', async () => {
    const { wrapper, vm } = await mountEditor()
    setTotal(vm, 10000)
    await openRetention(wrapper)
    await wrapper.get('[data-test="retention-toggle"]').setValue(true)
    expect(wrapper.find('[data-test="retention-section"]').exists()).toBe(true)

    await wrapper.get('[data-test="retention-percent"]').setValue('5')
    expect(vm.retentionPreview).toBe(500)
    expect(vm.retentionAmountNow).toBe(9500)
    expect(wrapper.get('[data-test="retention-preview"]').text()).toMatch(/500/)
    expect(wrapper.get('[data-test="retention-amount-now"]').text()).toMatch(/9\s500/)
    expect(wrapper.find('[data-test="summary-retention"]').exists()).toBe(true)

    await wrapper.get('[data-test="retention-mode-amount"]').trigger('click')
    expect(vm.retention.mode).toBe('amount')
    expect(wrapper.find('[data-test="retention-percent"]').exists()).toBe(false)
    expect(vm.retention.amount).toBe(500)
    await wrapper.get('[data-test="retention-amount"]').setValue('1200')
    expect(vm.retentionAmountNow).toBe(8800)

    await wrapper.get('[data-test="retention-mode-percent"]').trigger('click')
    expect(vm.retention.percent).toBe(12)
    wrapper.unmount()
  })

  it('validuje rozsah částky a datum pozastávky proti splatnosti', async () => {
    const { wrapper, vm } = await mountEditor()
    setTotal(vm, 1000)
    vm.retention.enabled = true
    vm.retention.percent = 100
    expect(vm.retentionClientErr.retention_percent).toBe('invoice.retention.error_percent')
    vm.retention.mode = 'amount'
    vm.retention.amount = 1000
    expect(vm.retentionClientErr.retention_amount).toBe('invoice.retention.error_amount')
    vm.retention.amount = 100
    vm.form.due_date = '2026-11-15'
    vm.retention.due_date = '2026-11-14'
    expect(vm.retentionClientErr.retention_due_date).toBe('invoice.retention.error_due_date')
    vm.retention.due_date = '2027-05-15'
    expect(vm.retentionClientErr).toEqual({})
    wrapper.unmount()
  })

  it('payload uložení nese pole pozastávky', async () => {
    const { wrapper, vm } = await mountEditor()
    setTotal(vm, 20000)
    Object.assign(vm.retention, { enabled: true, mode: 'percent', percent: 10, due_date: '2027-06-30', note: ' Do předání stavby ' })
    const payload = vm.buildPayload(vm.form.items as unknown as InvoiceItem[])
    expect(payload).toMatchObject({
      retention_mode: 'percent',
      retention_percent: 10,
      retention_amount: 2000,
      retention_due_date: '2027-06-30',
      retention_note: 'Do předání stavby',
    })
    vm.form.invoice_type = 'proforma'
    const proforma = vm.buildPayload(vm.form.items as unknown as InvoiceItem[])
    expect(Object.keys(proforma).filter(k => k.startsWith('retention_'))).toEqual([])
    wrapper.unmount()
  })

  it('doklad s pozastávkou sekci zobrazí a odebrání pošle retention_mode null', async () => {
    const { wrapper, vm } = await mountEditor(syntheticInvoice({
      retention_mode: 'amount',
      retention_percent: null,
      retention_amount: 1500,
      retention_due_date: null,
      retention_note: 'Dle smlouvy',
    }))
    expect(vm.retention).toMatchObject({ enabled: true, mode: 'amount', amount: 1500, due_date: '', note: 'Dle smlouvy' })
    expect(wrapper.find('[data-test="retention-section"]').exists()).toBe(true)
    expect(vm.buildPayload(vm.form.items as unknown as InvoiceItem[])).toMatchObject({ retention_mode: 'amount', retention_amount: 1500, retention_due_date: null })

    await wrapper.get('[data-test="retention-toggle"]').setValue(false)
    expect(wrapper.find('[data-test="retention-section"]').exists()).toBe(false)
    const payload = vm.buildPayload(vm.form.items as unknown as InvoiceItem[])
    expect(payload.retention_mode).toBeNull()
    expect(Object.keys(payload).filter(k => k.startsWith('retention_'))).toEqual(['retention_mode'])
    wrapper.unmount()
  })

  it('změna typu na dobropis sekci schová a uloženou pozastávku zruší', async () => {
    const { wrapper, vm } = await mountEditor(syntheticInvoice({
      retention_mode: 'percent', retention_percent: 5, retention_amount: 500, retention_due_date: '2027-01-31', retention_note: null,
    }))
    vm.form.invoice_type = 'credit_note'
    await flushPromises()
    expect(wrapper.find('[data-test="retention-option"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="doc-options-more"]').exists()).toBe(false)
    expect(vm.buildPayload(vm.form.items as unknown as InvoiceItem[]).retention_mode).toBeNull()
    wrapper.unmount()
  })
})

describe('Datumy v editoru faktury', () => {
  it('přepne krátké popisky při zhuštění a ponechá vazby na stejná datumová pole', async () => {
    const { wrapper } = await mountEditor()
    const dates = wrapper.get('[data-invoice-compact-dates]')
    const fields = dates.findAll('[data-invoice-compact-date]')
    expect(fields.map(field => field.get('label').text())).toEqual([
      'invoice.issue_date *', 'invoice.tax_date *', 'invoice.due_date *',
    ])
    const inputs = dates.findAllComponents(DateInput).map((input: { element: Element }) => input.element)
    wrapper.getComponent(DensityToggle).props('ctrl').setDensity('compact')
    await flushPromises()
    expect(dates.findAll('[data-invoice-compact-date]').map(field => field.get('label').text())).toEqual([
      'common.document_dates.issue *', 'common.document_dates.tax *', 'common.document_dates.due *',
    ])
    expect(dates.findAllComponents(DateInput).map((input: { element: Element }) => input.element)).toEqual(inputs)
    for (const field of fields) {
      expect(field.get('label').attributes('for')).toBe(field.getComponent(DateInput).props('inputId'))
    }
    wrapper.unmount()
  })

  it('v proformě ponechá jen vystavení a splatnost a vysvětlení DUZP', async () => {
    const { wrapper } = await mountEditor(syntheticInvoice({ invoice_type: 'proforma' }))
    wrapper.getComponent(DensityToggle).props('ctrl').setDensity('compact')
    await flushPromises()
    const dates = wrapper.get('[data-invoice-compact-dates]')
    expect(dates.findAll('[data-invoice-compact-date]')).toHaveLength(2)
    expect(dates.get('[data-invoice-compact-date-note]').text()).toBe('invoice.proforma_no_tax_point')
    wrapper.unmount()
  })
})

describe('Úhrada v editoru faktury', () => {
  it('přesune způsob úhrady, pokladnu a zaokrouhlení ve stejném formuláři a zachová zadané hodnoty', async () => {
    const { wrapper } = await mountEditor()
    const changeDensity = wrapper.getComponent(DensityToggle).props('ctrl').setDensity
    const settings = wrapper.get('[data-test="invoice-payment-settings"]')
    const payment = wrapper.get<HTMLSelectElement>('select[id$="-payment-method"]')
    const rounding = wrapper.get<HTMLSelectElement>('select[id$="-rounding"]')
    await payment.setValue('cash')
    const cashRegister = wrapper.get<HTMLSelectElement>('select[id$="-cash-register"]')
    await rounding.setValue('whole_czk')
    const original = [payment.element, cashRegister.element, rounding.element]
    expect(settings.findAll('select')).toHaveLength(0)

    changeDensity('compact')
    await flushPromises()
    const compactControls = settings.findAll<HTMLSelectElement>('select').map(control => control.element)
    expect(compactControls).toHaveLength(original.length)
    compactControls.forEach((element, index) => {
      expect(element).toBe(original[index])
      expect(element.form).toBe(wrapper.get('form').element)
    })
    expect(payment.element.value).toBe('cash')
    expect(rounding.element.value).toBe('whole_czk')

    changeDensity('comfortable')
    await flushPromises()
    expect(settings.findAll('select')).toHaveLength(0)
    expect(wrapper.get('select[id$="-payment-method"]').element).toBe(payment.element)
    expect(wrapper.get('select[id$="-rounding"]').element).toBe(rounding.element)
    expect(payment.element.value).toBe('cash')
    expect(rounding.element.value).toBe('whole_czk')
    wrapper.unmount()
  })

  it('načte uložený kompaktní vzhled i podmínky úhrady pro proformu bez volby zaokrouhlení', async () => {
    const { wrapper, vm } = await mountEditor(syntheticInvoice({
      invoice_type: 'proforma', payment_method: 'card', rounding_mode: 'whole_czk_advance',
      items: [{ id: 1, description: 'Záloha', quantity: 1, unit: 'ks', unit_price_without_vat: 9.7, vat_rate_id: null, item_kind: 'standard' }],
    } as unknown as Partial<Invoice>), 'compact')
    const settings = wrapper.get('[data-test="invoice-payment-settings"]')
    expect(settings.get<HTMLSelectElement>('select[id$="-payment-method"]').element.value).toBe('card')
    expect(settings.find('select[id$="-cash-register"]').exists()).toBe(false)
    expect(wrapper.find('select[id$="-rounding"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('invoice.rounding.proforma_hint')
    expect(vm.computed_totals.amount_to_pay).toBe(10)
    expect(vm.buildPayload(vm.form.items as unknown as InvoiceItem[]).rounding_mode).toBe('whole_czk_advance')
    wrapper.unmount()
  })

  it.each([
    { name: 'nová faktura s výchozím zaokrouhlením firmy', invoice: undefined },
    { name: 'kopie, dobropis nebo faktura ze zálohy s převzatým režimem', invoice: 'loaded' },
  ])('$name: select zobrazí zálohový režim a uložení ho nezmění', async ({ invoice }) => {
    const { wrapper, vm } = await mountEditor(
      invoice ? syntheticInvoice({ rounding_mode: 'whole_czk_advance' } as Partial<Invoice>) : undefined,
      undefined,
      invoice ? {} : { default_rounding_mode: 'whole_czk_advance' } as Partial<SupplierBrief>,
    )
    const rounding = wrapper.get<HTMLSelectElement>('select[id$="-rounding"]')
    expect(rounding.findAll('option').map(o => o.element.value)).toEqual(['auto', 'none', 'whole_czk', 'whole_czk_card', 'whole_czk_advance'])
    expect(rounding.element.value).toBe('whole_czk_advance')
    expect(rounding.get('option[value="whole_czk_advance"]').text()).toBe('invoice.rounding.whole_czk_advance_company')
    expect(vm.buildPayload(vm.form.items as unknown as InvoiceItem[]).rounding_mode).toBe('whole_czk_advance')
    await rounding.setValue('whole_czk')
    expect(rounding.find('option[value="whole_czk_advance"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('bez zálohového režimu firmy ani dokladu ho select u faktury nenabízí', async () => {
    const { wrapper } = await mountEditor(undefined, undefined, { default_rounding_mode: 'whole_czk_card' } as Partial<SupplierBrief>)
    const rounding = wrapper.get<HTMLSelectElement>('select[id$="-rounding"]')
    expect(rounding.findAll('option').map(o => o.element.value)).toEqual(['auto', 'none', 'whole_czk', 'whole_czk_card'])
    expect(rounding.element.value).toBe('whole_czk_card')
    wrapper.unmount()
  })
})

describe('Sloupec akcí položek', () => {
  it('přilepená buňka dědí zvýraznění řádku a smazání má sdílený styl tlačítka', async () => {
    const { wrapper, vm } = await mountEditor()
    vm.form.items = [
      { description: 'Běžná položka', quantity: 1, unit: 'ks', unit_price_without_vat: 100, vat_rate_id: null },
      { description: 'Záporná položka', quantity: -1, unit: 'ks', unit_price_without_vat: -100, vat_rate_id: null },
    ]
    await flushPromises()
    const cells = wrapper.findAll('[data-test="item-actions-cell"]')
    expect(cells).toHaveLength(2)
    expect(cells[0]!.classes()).toContain('bg-surface')
    expect(cells[1]!.classes()).toContain('bg-danger-50')
    expect(cells[1]!.classes()).not.toContain('bg-surface')
    for (const button of wrapper.findAll('[data-test="item-remove"]')) {
      expect(button.attributes('class')).toBe(btnIconSm('danger'))
    }
    wrapper.unmount()
  })
})
