import { afterEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick, ref } from 'vue'
import { mount } from '@vue/test-utils'
import { i18n } from '@/i18n'
import { selectionTotals, useSelectedRowSnapshots } from '@/utils/selectionTotals'

const phone = ref(false)
vi.mock('@/composables/useIsPhone', () => ({ useIsPhone: () => phone, installPhoneViewport: () => {} }))

const { default: BulkActionBar } = await import('@/components/ui/BulkActionBar.vue')
const { default: BulkSelectionTotals } = await import('@/components/ui/BulkSelectionTotals.vue')

afterEach(() => {
  document.body.innerHTML = ''
  phone.value = false
})

describe('součet výběru', () => {
  it('sčítá za měnu v haléřích bez chyby plovoucí čárky a vynechá řádky bez částky', () => {
    const rows = [
      ...Array.from({ length: 10 }, () => ({ currency: 'CZK', without_vat: 0.1, with_vat: 0.12 })),
      { currency: 'EUR', without_vat: -5, with_vat: -6.05 },
      null,
    ]
    expect(selectionTotals(rows, row => row)).toEqual([
      { currency: 'CZK', without_vat: 1, with_vat: 1.2 },
      { currency: 'EUR', without_vat: -5, with_vat: -6.05 },
    ])
  })

  it('drží snímek vybraného řádku, i když už není načtený, a zahodí odznačený', async () => {
    const selected = ref<number[]>([1, 2])
    const loaded = ref([{ id: 1, v: 'a' }, { id: 2, v: 'b' }])
    const rows = useSelectedRowSnapshots(selected, () => loaded.value)
    expect(rows.value.map(r => r.v)).toEqual(['a', 'b'])
    loaded.value = [{ id: 2, v: 'b2' }]
    await nextTick()
    expect(rows.value.map(r => r.v)).toEqual(['a', 'b2'])
    selected.value.splice(0, 1)
    await nextTick()
    expect(rows.value.map(r => r.v)).toEqual(['b2'])
  })
})

describe('BulkActionBar se slotem summary', () => {
  const totals = [{ currency: 'CZK', without_vat: 1000, with_vat: 1210 }]
  const slots = {
    default: '<button type="button">Zaplaceno</button>',
    summary: () => h(BulkSelectionTotals, { totals }),
  }

  it('na desktopu ukáže součet hned za počtem vybraných', () => {
    const wrapper = mount(BulkActionBar, { props: { count: 2 }, slots, global: { plugins: [i18n] }, attachTo: document.body })
    const summary = document.querySelector('[data-test="bulk-bar-summary"]')!
    expect(summary.querySelectorAll('[data-test="bulk-selection-total"]')).toHaveLength(1)
    expect(summary.textContent).toContain('common.bulk_total_without_vat')
    expect(summary.textContent).toContain('common.bulk_total_with_vat')
    wrapper.unmount()
  })

  it('na telefonu je součet v záhlaví nabídky zespodu', async () => {
    phone.value = true
    const wrapper = mount(BulkActionBar, { props: { count: 2 }, slots, global: { plugins: [i18n] }, attachTo: document.body })
    ;(document.querySelector('[data-test="bulk-bar-actions"]') as HTMLButtonElement).click()
    await nextTick()
    expect(document.querySelector('[data-test="bulk-bar-sheet"] [data-test="bulk-selection-total"]')).not.toBeNull()
    wrapper.unmount()
  })

  it('bez slotu se lišta nemění', () => {
    const wrapper = mount(BulkActionBar, { props: { count: 2 }, slots: { default: slots.default }, global: { plugins: [i18n] }, attachTo: document.body })
    expect(document.querySelector('[data-test="bulk-bar-summary"]')).toBeNull()
    wrapper.unmount()
  })
})
