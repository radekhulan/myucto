import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { i18n } from '@/i18n'
import cs from '@/i18n/cs.json'
import DocumentListFilterPanel from '../DocumentListFilterPanel.vue'
import { useDocumentListFilters, validDocumentFilterRule, type DocumentListAgenda, type DocumentListFilterController } from '@/composables/useDocumentListFilters'

const access = vi.hoisted(() => ({ client: false, accounting: true, mode: 'double_entry', dimensions: true }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({
  user: { id: 1 }, get isClientRole() { return access.client }, hasCommercialFeatures: true, canRead: () => access.accounting,
}) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({
  currentSupplierId: 1, get currentSupplier() { return { accounting_mode: access.mode, dimensions_enabled: access.dimensions } },
}) }))

let controller: DocumentListFilterController
function panel(agenda: DocumentListAgenda, fetchInsights = vi.fn().mockResolvedValue({ options: [] })) {
  const wrapper = mount(defineComponent({
    setup() {
      controller = useDocumentListFilters(agenda)
      return () => h(DocumentListFilterPanel, { controller, fetchInsights })
    },
  }), { global: { plugins: [i18n], stubs: { Modal: { template: '<div><slot /><slot name="footer" /></div>' }, DimensionReportFilters: true } } })
  return { wrapper, fetchInsights }
}

describe('Pokročilé filtry', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    i18n.global.setLocaleMessage('cs', cs as never)
    ;(i18n.global.locale as unknown as ReturnType<typeof ref<string>>).value = 'cs'
    Object.assign(access, { client: false, accounting: true, mode: 'double_entry', dimensions: true })
  })

  it('nabízí účty a dimenze ve všech agendách jen s účetnictvím a oprávněním', () => {
    for (const agenda of ['issued', 'purchase', 'cash', 'internal', 'bank', 'journal'] as const) {
      Object.assign(access, { client: false, accounting: true, mode: 'double_entry', dimensions: true })
      panel(agenda)
      expect(controller.fields).toEqual(expect.arrayContaining(['debit_account', 'credit_account', 'dimension']))
    }
    access.dimensions = false
    panel('issued')
    expect(controller.fields).toContain('debit_account')
    expect(controller.fields).not.toContain('dimension')
    access.mode = 'tax_evidence'
    panel('issued')
    expect(controller.fields).not.toContain('debit_account')
    Object.assign(access, { mode: 'double_entry', client: true })
    panel('issued')
    expect(controller.fields).not.toContain('credit_account')
    expect(controller.fields).toContain('partner')
  })

  it('každý sloupec má popisek a právě jednu skupinu v nabídce', async () => {
    for (const agenda of ['issued', 'purchase', 'cash', 'internal', 'bank', 'journal'] as const) {
      const { wrapper } = panel(agenda)
      controller.openEditor()
      await flushPromises()
      const options = wrapper.findAll('optgroup option')
      expect(options.map(option => option.attributes('value')).sort()).toEqual([...controller.fields].sort())
      for (const option of options) expect(option.text()).not.toContain('document_list_filter')
      for (const group of wrapper.findAll('optgroup')) expect(group.attributes('label')).not.toContain('document_list_filter')
    }
  })

  it('účet MD předvolí „začíná na" a podmínku použije', async () => {
    const { wrapper } = panel('purchase')
    controller.openEditor('debit_account')
    await flushPromises()
    await wrapper.find('input[type="text"]').setValue('518')
    await wrapper.find('form').trigger('submit')
    expect(controller.group.value.rules).toEqual([{ field: 'debit_account', op: 'starts', value: '518' }])
    expect(wrapper.text()).toContain('Účet MD začíná na 518')
  })

  it('číselníkové pole vybírá z názvů a ukládá kód', async () => {
    const { wrapper, fetchInsights } = panel('bank')
    controller.openEditor('direction')
    await flushPromises()
    const choice = wrapper.find('[data-test="document-filter-choice"]')
    expect(choice.findAll('option').map(option => option.text())).toEqual(['Vyberte hodnotu', 'Příjem', 'Výdej'])
    await choice.setValue('out')
    await wrapper.find('form').trigger('submit')
    expect(controller.group.value.rules).toEqual([{ field: 'direction', op: 'eq', value: 'out' }])
    expect(wrapper.text()).toContain('Příjem / výdej rovná se Výdej')

    controller.apply({ join: 'and', rules: [{ field: 'status', op: 'in', values: ['manual'] }] })
    controller.openEditor('status')
    await flushPromises()
    expect(wrapper.find('[data-test="document-filter-options"]').text()).toContain('Nespárováno')
    expect(fetchInsights).not.toHaveBeenCalled()
  })

  it('dohledávaná pole nejde porovnat s jiným sloupcem', () => {
    expect(validDocumentFilterRule({ field: 'number', op: 'eq', compareField: 'debit_account' }, 'issued')).toBe(false)
    expect(validDocumentFilterRule({ field: 'due', op: 'gt', compareField: 'issued' }, 'journal')).toBe(false)
    expect(validDocumentFilterRule({ field: 'due', op: 'gt', compareField: 'issued' }, 'issued')).toBe(true)
    expect(validDocumentFilterRule({ field: 'dimension', op: 'not_contains', value: 'Středisko:' }, 'issued')).toBe(true)
  })
})
