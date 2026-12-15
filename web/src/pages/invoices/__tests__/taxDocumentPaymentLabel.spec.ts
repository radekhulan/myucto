import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

/**
 * Daňový doklad k přijaté platbě: detail faktury a PDF musí v součtu nazvat odečtenou
 * platbu stejně. PDF stávajících dokladů se nemění, detail přebírá jeho text.
 */
const twig = readFileSync(resolve(process.cwd(), '../api/templates/invoice/invoice.twig'), 'utf8')
const detail = readFileSync(resolve(process.cwd(), 'src/pages/invoices/InvoiceDetail.vue'), 'utf8')
const cs = JSON.parse(readFileSync(resolve(process.cwd(), 'src/i18n/cs.json'), 'utf8'))
const en = JSON.parse(readFileSync(resolve(process.cwd(), 'src/i18n/en.json'), 'utf8'))

describe('popisek přijaté platby na daňovém dokladu', () => {
  it('detail používá stejný text jako PDF (cs i en)', () => {
    const pdf = twig.match(/invoice\.invoice_type == 'tax_document' %\}[\s\S]*?t\('([^']+)', '([^']+)'\)/)
    expect(pdf, 'popisek v invoice.twig').not.toBeNull()
    expect(detail).toContain("invoice.invoice_type === 'tax_document' ? t('invoice.totals.payment_received')")
    expect(cs.invoice.totals.payment_received).toBe(pdf![1])
    expect(en.invoice.totals.payment_received).toBe(pdf![2])
  })
})
