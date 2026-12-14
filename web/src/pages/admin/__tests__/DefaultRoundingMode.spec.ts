import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

/**
 * Zaokrouhlení nových faktur (`default_rounding_mode`) nabízí všechny režimy
 * InvoiceRounding::MODES. Editor nabízí `whole_czk_advance` jen podmíněně, když ho doklad
 * už má z výchozího nastavení firmy (zálohy se zaokrouhlují jen volbou firmy).
 * Výpočet hlídá PHPUnit a náhled InvoiceEditorRounding.spec.ts, tady jen formuláře a texty.
 */
const settings = readFileSync(resolve(process.cwd(), 'src/pages/admin/Settings.vue'), 'utf8')
const editor = readFileSync(resolve(process.cwd(), 'src/pages/invoices/InvoiceEditor.vue'), 'utf8')
const invoicesApi = readFileSync(resolve(process.cwd(), 'src/api/invoices.ts'), 'utf8')
const cs = JSON.parse(readFileSync(resolve(process.cwd(), 'src/i18n/cs.json'), 'utf8'))
const en = JSON.parse(readFileSync(resolve(process.cwd(), 'src/i18n/en.json'), 'utf8'))

const MODES = ['auto', 'none', 'whole_czk', 'whole_czk_card', 'whole_czk_advance']

function options(source: string, model: string): string[] {
  const start = source.indexOf(`v-model="${model}"`)
  const select = source.slice(start, source.indexOf('</select>', start))
  return [...select.matchAll(/<option value="([a-z_]+)">/g)].map(m => m[1])
}

function conditionalOptions(source: string, model: string): string[] {
  const start = source.indexOf(`v-model="${model}"`)
  const select = source.slice(start, source.indexOf('</select>', start))
  return [...select.matchAll(/<option v-if="[^"]+" value="([a-z_]+)">/g)].map(m => m[1])
}

describe('režimy zaokrouhlení faktury', () => {
  it('nastavení firmy nabízí všechny režimy, editor zálohový režim jen podmíněně', () => {
    expect(options(settings, 'supplier.default_rounding_mode')).toEqual(MODES)
    expect(options(editor, 'form.rounding_mode')).toEqual(MODES.filter(m => m !== 'whole_czk_advance'))
    expect(conditionalOptions(editor, 'form.rounding_mode')).toEqual(['whole_czk_advance'])
    expect(invoicesApi).toContain("export type InvoiceRoundingMode = 'auto' | 'none' | 'whole_czk' | 'whole_czk_card' | 'whole_czk_advance'")
  })

  it('nový režim má český i anglický popisek, stávající popisky zůstávají', () => {
    expect(cs.invoice.rounding.whole_czk_card).toBe('Na celé Kč včetně karty')
    expect(en.invoice.rounding.whole_czk_card).toBe('Whole CZK incl. card')
    expect(cs.invoice.rounding.whole_czk).toBe('Na celé Kč')
    expect(en.invoice.rounding.whole_czk).toBe('To whole CZK')
    for (const dict of [cs, en]) {
      expect(dict.invoice.rounding.card_not_rounded).toContain(dict.invoice.rounding.whole_czk_card)
      expect(dict.invoice.rounding.whole_czk_advance_company).toContain(dict.invoice.rounding.whole_czk_advance)
      expect(dict.invoice.rounding.proforma_hint).toBeUndefined()
    }
  })
})
