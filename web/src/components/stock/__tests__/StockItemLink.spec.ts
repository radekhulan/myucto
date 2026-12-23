import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'

const m = vi.hoisted(() => ({ stockRead: true, stockEnabled: true }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: (key: string) => key !== 'stock' || m.stockRead }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { stock_enabled: m.stockEnabled } }) }))

import StockItemLink from '../StockItemLink.vue'

const open = (itemId: number | null | undefined) => mount(StockItemLink, {
  props: { itemId },
  slots: { default: 'Hrnek' },
  global: { stubs: { RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' } } },
})

describe('StockItemLink', () => {
  beforeEach(() => { m.stockRead = true; m.stockEnabled = true })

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
})
