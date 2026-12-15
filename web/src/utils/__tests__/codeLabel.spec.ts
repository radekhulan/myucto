import { describe, expect, it } from 'vitest'
import { codeLabel, journalSourceLabel } from '../codeLabel'

const messages: Record<string, string> = {
  'stock.take_status.preparing': 'Připravuje se',
  'accounting.journal.source.partner_share': 'Převod podílu společníkům',
}
const t = (key: string) => messages[key] ?? key

describe('codeLabel', () => {
  it('vrátí popisek z i18n klíče prefix.kód', () => {
    expect(codeLabel(t, 'stock.take_status', 'preparing')).toBe('Připravuje se')
    expect(journalSourceLabel(t, 'partner_share')).toBe('Převod podílu společníkům')
  })

  it('bez překladu vrátí syrový kód a prázdnou hodnotu nechá prázdnou', () => {
    expect(codeLabel(t, 'stock.take_status', 'unknown')).toBe('unknown')
    expect(codeLabel(t, 'stock.take_status', null)).toBe('')
    expect(journalSourceLabel(t, undefined)).toBe('')
  })
})
