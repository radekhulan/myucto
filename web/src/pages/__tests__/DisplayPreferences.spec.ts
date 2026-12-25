import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { computed, reactive, ref } from 'vue'
import type { TablePrefs } from '@/api/preferences'

const m = vi.hoisted(() => ({
  pages: {} as Record<string, TablePrefs>,
  patchPagePrefs: vi.fn(),
  patchDisplayPrefs: vi.fn(),
  resetDisplayPrefs: vi.fn(() => Promise.resolve()),
}))

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key, locale: ref('cs') }) }))
vi.mock('@/composables/useUserPrefs', () => ({
  ensurePrefsLoaded: () => Promise.resolve(),
  getPagePrefs: (key: string) => computed(() => m.pages[key] ?? {}),
  patchPagePrefs: m.patchPagePrefs,
  patchDisplayPrefs: m.patchDisplayPrefs,
  resetDisplayPrefs: m.resetDisplayPrefs,
}))

import DisplayPreferences from '@/pages/DisplayPreferences.vue'
import { DOCUMENT_APPEARANCE_AGENDAS } from '@/composables/documentAppearancePreferences'
import { setLoadedDisplayPrefs } from '@/composables/useDisplayPrefs'

async function mountPage() {
  const wrapper = mount(DisplayPreferences)
  await flushPromises()
  await new Promise(resolve => setTimeout(resolve, 0))
  await flushPromises()
  return wrapper
}

function appearanceControl(field: 'work' | 'editor' | 'detail' | 'shared', pageKey: string): string {
  const [agenda] = DOCUMENT_APPEARANCE_AGENDAS.filter((row: Partial<Record<typeof field, string>>) => row[field] === pageKey)
  expect(agenda).toBeDefined()
  return `[data-test="document-appearance-${agenda!.key}-${field}"]`
}

describe('Předvolby zobrazení', () => {
  beforeEach(() => {
    setLoadedDisplayPrefs({})
    m.pages = reactive({})
    m.patchPagePrefs.mockReset().mockImplementation((key: string, patch: TablePrefs) => {
      m.pages[key] = { ...m.pages[key], ...patch }
    })
    m.patchDisplayPrefs.mockReset()
    m.resetDisplayPrefs.mockClear()
  })

  it('ukáže výchozí nastavení všech předvoleb', async () => {
    const wrapper = await mountPage()
    expect(wrapper.get('[data-test="display-prefs-posting_open"]').attributes('aria-checked')).toBe('false')
    expect(wrapper.get('[data-test="display-prefs-dimensions_open"]').attributes('aria-checked')).toBe('false')
    expect(wrapper.get('[data-test="display-prefs-preview_open"]').attributes('aria-checked')).toBe('true')
    expect(wrapper.get('[data-test="display-prefs-statement_hide_zero"]').attributes('aria-checked')).toBe('true')
    expect(wrapper.get('[data-test="display-prefs-statement_analytics"]').attributes('aria-checked')).toBe('true')
    expect(wrapper.get('[data-test="display-prefs-statement_accrual_spread"]').attributes('aria-checked')).toBe('true')
    expect(wrapper.get('[data-test="display-prefs-statement_inventory_valuation"]').attributes('aria-checked')).toBe('true')
    expect(wrapper.get('[data-test="display-prefs-estimate_open"]').attributes('aria-checked')).toBe('true')
    const placement = wrapper.get('[data-test="display-prefs-preview_placement"]')
    expect(placement.find('[aria-checked="true"]').text()).toBe('display_prefs.preview_placement_side')
    const unit = wrapper.get('[data-test="display-prefs-statement_unit"]')
    expect(unit.find('[aria-checked="true"]').text()).toBe('reports.unit_czk')
    expect(wrapper.get('[data-test="display-prefs-reset"]').attributes('disabled')).toBeDefined()
  })

  it('napojí pracovní zobrazení a vzhled na nastavení stejné agendy', async () => {
    m.pages['document-work.invoices'] = { options: { mode: 'form', previewWidth: 42 }, hidden: ['status'] }
    m.pages['document-density.sales-detail'] = { density: 'compact' }
    const wrapper = await mountPage()
    const work = wrapper.get<HTMLSelectElement>(appearanceControl('work', 'invoices'))
    const editor = wrapper.get<HTMLSelectElement>(appearanceControl('editor', 'sales-editor'))
    const detail = wrapper.get<HTMLSelectElement>(appearanceControl('detail', 'sales-detail'))
    expect(work.element.value).toBe('form')
    expect(editor.element.value).toBe('comfortable')
    expect(detail.element.value).toBe('compact')

    await work.setValue('split')
    await editor.setValue('compact')
    expect(m.patchPagePrefs).toHaveBeenNthCalledWith(1, 'document-work.invoices', { options: { mode: 'split', previewWidth: 42 } })
    expect(m.patchPagePrefs).toHaveBeenNthCalledWith(2, 'document-density.sales-editor', { density: 'compact' })
    expect(m.pages['document-work.invoices']?.hidden).toEqual(['status'])
    expect(detail.element.value).toBe('compact')
    expect(m.patchDisplayPrefs).not.toHaveBeenCalled()
  })

  it('obnoví jen výchozí režim a hustotu dokladů, včetně společné volby skladové karty', async () => {
    m.pages['document-work.invoices'] = { options: { mode: 'form', previewWidth: 42 }, hidden: ['status'] }
    m.pages['document-density.stock-item'] = { density: 'compact', options: { previewWidth: 35 } }
    m.pages.invoices = { density: 'compact', options: { mode: 'table' } }
    const wrapper = await mountPage()
    const stockSelector = appearanceControl('shared', 'stock-item')
    expect(wrapper.findAll(stockSelector)).toHaveLength(1)
    const stock = wrapper.get<HTMLSelectElement>(stockSelector)
    expect(stock.element.value).toBe('compact')

    await wrapper.get('[data-test="document-appearance-reset"]').trigger('click')

    expect(m.pages['document-work.invoices']).toEqual({ options: { previewWidth: 42 }, hidden: ['status'] })
    expect(m.pages['document-density.stock-item']).toEqual({ density: undefined, options: { previewWidth: 35 } })
    expect(m.pages.invoices).toEqual({ density: 'compact', options: { mode: 'table' } })
    expect(stock.element.value).toBe('comfortable')
    expect(wrapper.get('[data-test="document-appearance-reset"]').attributes('disabled')).toBeDefined()
    expect(m.resetDisplayPrefs).not.toHaveBeenCalled()
  })

  it.each(['invoice', 'proforma', 'credit_note'])('potvrzení vystavení %s se přeskočí až po zapnutí volby', async type => {
    const wrapper = await mountPage()
    const key = 'skip_issue_' + type
    const toggle = wrapper.get('[data-test="display-prefs-' + key + '"]')
    expect(toggle.attributes('aria-checked')).toBe('false')
    await toggle.trigger('click')
    expect(m.patchDisplayPrefs).toHaveBeenCalledWith({ [key]: true })
  })

  it('přepínač rozbalení Zaúčtování a Dimenzí uloží předvolbu', async () => {
    const wrapper = await mountPage()
    await wrapper.get('[data-test="display-prefs-posting_open"]').trigger('click')
    await wrapper.get('[data-test="display-prefs-dimensions_open"]').trigger('click')
    expect(m.patchDisplayPrefs).toHaveBeenNthCalledWith(1, { posting_open: true })
    expect(m.patchDisplayPrefs).toHaveBeenNthCalledWith(2, { dimensions_open: true })
    // Volby detailu se zapamatovaného stavu náhledu v agendách nedotknou.
    expect(m.patchPagePrefs).not.toHaveBeenCalled()
  })

  it('jednotky výkazu se volí záložkami', async () => {
    const wrapper = await mountPage()
    const thousands = wrapper.get('[data-test="display-prefs-statement_unit"]').findAll('button')[1]
    await thousands.trigger('click')
    expect(m.patchDisplayPrefs).toHaveBeenCalledWith({ statement_unit: 'thousands' })
  })

  it('změna náhledu zahodí stav, který si zapamatovaly agendy, ostatní volby stránek nechá', async () => {
    m.pages = {
      purchase_invoices: { flags: { preview_open: false, inbox_preview_open: true }, options: { preview_placement: 'below', preview_width: 40 } },
      invoices: { flags: { preview_open: true } },
    }
    const wrapper = await mountPage()
    await wrapper.get('[data-test="display-prefs-preview_open"]').trigger('click')
    expect(m.patchDisplayPrefs).toHaveBeenCalledWith({ preview_open: false })
    expect(m.patchPagePrefs).toHaveBeenCalledWith('purchase_invoices', { flags: { inbox_preview_open: true } })
    expect(m.patchPagePrefs).toHaveBeenCalledWith('invoices', { flags: {} })
    expect(m.patchPagePrefs).toHaveBeenCalledTimes(2)

    m.patchPagePrefs.mockReset()
    await wrapper.get('[data-test="display-prefs-preview_placement"]').findAll('button')[1].trigger('click')
    expect(m.patchDisplayPrefs).toHaveBeenLastCalledWith({ preview_placement: 'below' })
    expect(m.patchPagePrefs).toHaveBeenCalledWith('purchase_invoices', { options: { preview_width: 40 } })
    expect(m.patchPagePrefs).toHaveBeenCalledTimes(1)
  })

  it('uložená předvolba je vidět a jde vrátit na výchozí', async () => {
    setLoadedDisplayPrefs({ posting_open: true, statement_unit: 'thousands' })
    m.pages['document-work.purchase-invoices'] = { options: { mode: 'split' } }
    const wrapper = await mountPage()
    expect(wrapper.get('[data-test="display-prefs-posting_open"]').attributes('aria-checked')).toBe('true')
    const reset = wrapper.get('[data-test="display-prefs-reset"]')
    expect(reset.attributes('disabled')).toBeUndefined()
    await reset.trigger('click')
    expect(m.resetDisplayPrefs).toHaveBeenCalled()
    expect(wrapper.get<HTMLSelectElement>(appearanceControl('work', 'purchase-invoices')).element.value).toBe('table')
  })
})
