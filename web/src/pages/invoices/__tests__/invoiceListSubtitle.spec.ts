import { describe, expect, it } from 'vitest'
import { invoiceListSubtitle } from '../invoiceListSubtitle'

// Sloupec „Klient · Zakázka" (#522): popis faktury má přednost, jinak zakázka jako dosud.
describe('invoiceListSubtitle', () => {
  it('bez popisu ukáže zakázku jako dosud', () => {
    expect(invoiceListSubtitle({ project_name: 'Správa webu 2026' })).toEqual({ kind: 'project', text: 'Správa webu 2026' })
    expect(invoiceListSubtitle({ invoice_description: '  ', project_name: 'Správa webu 2026' })).toEqual({ kind: 'project', text: 'Správa webu 2026' })
  })

  it('popis má přednost před zakázkou', () => {
    expect(invoiceListSubtitle({ invoice_description: 'Hosting leden 2026', project_name: 'Správa webu 2026' }))
      .toEqual({ kind: 'description', text: 'Hosting leden 2026' })
  })

  it('bez popisu i zakázky nic', () => {
    expect(invoiceListSubtitle({})).toBeNull()
    expect(invoiceListSubtitle({ invoice_description: null, project_name: null })).toBeNull()
  })
})
