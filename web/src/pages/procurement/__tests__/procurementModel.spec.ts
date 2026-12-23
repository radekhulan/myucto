import { describe, expect, it } from 'vitest'
import { emptyLine, paymentDates, secureAttachment } from '../procurementModel'

describe('plán nákupní smlouvy', () => {
  it('zachová původní den v následujících měsících i po kratším únoru', () => {
    expect(paymentDates('2028-01-31', 4, 1)).toEqual([
      '2028-01-31', '2028-02-29', '2028-03-31', '2028-04-30',
    ])
  })

  it('odmítne neplatný den nebo necelý počet období', () => {
    expect(paymentDates('2027-02-29', 3, 1)).toEqual([])
    expect(paymentDates('2028-02-29', 1.5, 1)).toEqual([])
  })

  it('výchozí dimenze zkopíruje na položku, změna další položky se na ní neprojeví', () => {
    const defaults = [10, 20]
    const first = emptyLine(4, defaults)
    defaults[0] = 15
    const second = emptyLine(6, defaults)
    expect(first).toMatchObject({ requester_id: 4, dimension_ids: [10, 20] })
    expect(second).toMatchObject({ requester_id: 6, dimension_ids: [15, 20] })
  })

  it('použije pouze HTTPS přílohu bez přihlašovacích údajů', () => {
    expect(secureAttachment('https://files.example.test/purchase.pdf')).toBe('https://files.example.test/purchase.pdf')
    expect(secureAttachment('javascript:alert(1)')).toBeUndefined()
    expect(secureAttachment('https://user@files.example.test/purchase.pdf')).toBeUndefined()
  })
})
