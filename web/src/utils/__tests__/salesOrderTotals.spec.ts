import { describe, expect, it } from 'vitest'
import { orderLineTotals } from '../salesOrderTotals'

describe('orderLineTotals', () => {
  it('matches the server for net and gross prices, discounts and negative lines', () => {
    expect(orderLineTotals('1.000', '77.530000', '0', 21, false)).toEqual({ net: 77.53, gross: 93.81 })
    expect(orderLineTotals('3', '99.99', '10', 21, true)).toEqual({ net: 223.12, gross: 269.97 })
    expect(orderLineTotals('1', '2.675', '0', 0, false)).toEqual({ net: 2.68, gross: 2.68 })
    expect(orderLineTotals('8.257', '1423.963', '10', 12, true)).toEqual({ net: 9448.12, gross: 10581.9 })
    expect(orderLineTotals('1', '-10.005', '0', 0, false)).toEqual({ net: -10.01, gross: -10.01 })
  })

  it('counts an unfinished number as zero', () => {
    expect(orderLineTotals('1,', '100', '0', 21, false)).toEqual({ net: 0, gross: 0 })
  })
})
