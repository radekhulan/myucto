import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import InventoryValuationNote from '../InventoryValuationNote.vue'
import InventoryValuationToggle from '../InventoryValuationToggle.vue'
import type { StatementInventoryValuation } from '@/api/accounting'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'
import { setLoadedDisplayPrefs } from '@/composables/useDisplayPrefs'
import { useInventoryValuation } from '@/composables/useInventoryValuation'

const stored = vi.hoisted(() => ({ flags: {} as Record<string, boolean> }))
vi.mock('@/composables/useUserPrefs', () => ({ ensurePrefsLoaded: () => Promise.resolve() }))
vi.mock('@/composables/useTablePrefs', () => ({
  useTablePrefs: () => ({
    flag: (key: string, fallback = false) => stored.flags[key] ?? fallback,
    setFlag: (key: string, value: boolean) => { stored.flags[key] = value },
  }),
}))

const i18n = createI18n({ legacy: false, locale: 'cs', messages: { cs, en } })
const format = (value: number) => `${value.toFixed(2)} Kč`
const applied: StatementInventoryValuation = {
  offered: true, requested: true, applied: true, status: 'applied', reason: null,
  closing: { material: 0, goods: 900, product: 0 }, booked: { material: 0, goods: 0, product: 0 },
  shortage: 100, surplus: 0, vh_effect: 900,
}

describe('průběžné ocenění zásob ve výkazech', () => {
  it('poznámka uvádí stav zásob, manka a dopad do výsledku hospodaření', () => {
    const wrapper = mount(InventoryValuationNote, { props: { valuation: applied, format }, global: { plugins: [i18n] } })
    const text = wrapper.get('[data-test="inventory-valuation-note"]').text()
    expect(text).toContain('zboží 900.00 Kč')
    expect(text).toContain('není zaúčtovaná v deníku')
    expect(wrapper.get('[data-test="inventory-valuation-differences"]').text()).toContain('100.00 Kč')
    expect(wrapper.get('[data-test="inventory-valuation-vh-effect"]').text()).toContain('mění o 900.00 Kč')
  })

  it('nedostupné ocenění hlásí místo tiché nuly', () => {
    const wrapper = mount(InventoryValuationNote, {
      props: { valuation: { ...applied, applied: false, status: 'unavailable', reason: 'stock_import_running' }, format },
      global: { plugins: [i18n] },
    })
    expect(wrapper.find('[data-test="inventory-valuation-note"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="inventory-valuation-unavailable"]').text()).toContain('převzetí skladové historie')
  })

  it('provedený krok Zásoby výkaz neupravuje a vypnutá volba nic neukazuje', () => {
    const posted = mount(InventoryValuationNote, {
      props: { valuation: { ...applied, applied: false, status: 'posted' }, format }, global: { plugins: [i18n] },
    })
    expect(posted.get('[data-test="inventory-valuation-skipped"]').text()).toContain('už proběhl')
    const off = mount(InventoryValuationNote, {
      props: { valuation: { offered: true, requested: false, applied: false, status: 'off', reason: null }, format }, global: { plugins: [i18n] },
    })
    expect(off.text()).toBe('')
  })

  it('přepínač emituje nový stav', async () => {
    const wrapper = mount(InventoryValuationToggle, { props: { modelValue: false }, global: { plugins: [i18n] } })
    await wrapper.get('input').setValue(true)
    expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([true])
  })
})

describe('useInventoryValuation', () => {
  beforeEach(() => {
    stored.flags = {}
    setLoadedDisplayPrefs({})
  })

  it('bez předvolby je vypnuté, předvolba zobrazení ho zapne a přepnutí na výkazu má přednost', async () => {
    const pref = useInventoryValuation()
    await pref.restore()
    expect(pref.param()).toEqual({})

    setLoadedDisplayPrefs({ statement_inventory_valuation: true })
    await pref.restore()
    expect(pref.param()).toEqual({ inventory_valuation: 1 })

    pref.set(false)
    await pref.restore()
    expect(pref.enabled.value).toBe(false)
    expect(stored.flags.inventory_valuation).toBe(false)
  })
})
