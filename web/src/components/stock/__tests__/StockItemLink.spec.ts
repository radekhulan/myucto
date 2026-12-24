import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'

const m = vi.hoisted(() => ({ stockRead: true, stockEnabled: true, hasCommercialFeatures: true, stockModuleDisabled: false }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ ...m, canRead: (key: string) => key !== 'stock' || m.stockRead }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { stock_enabled: m.stockEnabled } }) }))

import StockItemLink from '../StockItemLink.vue'

const open = (itemId: number | null | undefined, props = {}) => mount(StockItemLink, {
  props: { itemId, ...props },
  slots: { default: 'Hrnek' },
  global: { stubs: { RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' } } },
})

describe('StockItemLink', () => {
  beforeEach(() => { m.stockRead = true; m.stockEnabled = true; m.hasCommercialFeatures = true; m.stockModuleDisabled = false })

  it('respektuje dostupnost modulu na instanci', () => {
    m.stockModuleDisabled = true
    expect(open(7).find('a').exists()).toBe(false)
    m.stockModuleDisabled = false
    m.hasCommercialFeatures = false
    expect(open(7).find('a').exists()).toBe(false)
  })

  it('vede z řádku dokladu na skladovou kartu', () => {
    const wrapper = open(7)
    expect(wrapper.get('a').attributes('href')).toBe('/stock/items/7')
    expect(wrapper.text()).toBe('Hrnek')
  })

  it.each([
    ['řádek bez karty', null, true, true],
    ['uživatel bez práva ke skladu', 7, false, true],
    ['firma s vypnutým skladem', 7, true, false],
  ] as const)('%s zůstane obyčejným textem', (_name, itemId, stockRead, stockEnabled) => {
    Object.assign(m, { stockRead, stockEnabled })
    const wrapper = open(itemId)
    expect(wrapper.find('a').exists()).toBe(false)
    expect(wrapper.text()).toBe('Hrnek')
  })

  it('z rozepsaného dokladu otevře kartu v nové záložce a ohlásí to editoru', async () => {
    const wrapper = open(7, { newTab: true })
    expect(wrapper.get('a').attributes('target')).toBe('_blank')
    await wrapper.get('a').trigger('click')
    await wrapper.get('a').trigger('auxclick')
    expect(wrapper.emitted('open')).toHaveLength(2)
    expect(open(7).get('a').attributes('target')).toBeUndefined()
  })

  it('samostatný odkaz bez karty nenechá po sobě text', () => {
    expect(open(null, { linkOnly: true }).text()).toBe('')
  })
})
