import { expect, it } from 'vitest'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'
import { restoreNames, restoreRecordLabel } from '../j6RestoreLabels'

const gone = { line_id: 1, account_code: '602100', date: '2026-04-02', kind: 'revenue' as const, amount_cents: 4500, activity_kind_id: null }

it('disambiguates identical journal lines across pages while keeping distinct labels concise', () => {
  const line = { entry_id: 9, date: '2026-04-02', document_no: 'SYN-1', description: null, partner: null, account_code: '602100', amount_cents: 4500 }
  const first = restoreNames({ lines: { 'line:7': line, 'line:8': { ...line, document_no: 'SYN-2' } } })
  const both = restoreNames({ lines: { 'line:10': line } }, first)
  const label = (id: number) => restoreRecordLabel((_, params) => 'řádek ' + params?.line, 'cs', { source_id: 'line:' + id }, both)
  expect(label(7)).toContain('řádek 7')
  expect(label(10)).toContain('řádek 10')
  expect(label(8)).not.toContain('řádek')
})

it.each([['cs', cs], ['en', en]] as const)('has its own text for every reversal, with and without the line in the sources (%s)', (locale, messages) => {
  // Klíč se skládá za běhu: chybějící text nebo jeho {row} musí spadnout tady, ne u uživatele.
  const t = (key: string, params: Record<string, unknown> = {}) => {
    const text = key.split('.').reduce<unknown>((node, part) => (node as Record<string, unknown> | undefined)?.[part], messages)
    if (typeof text !== 'string') throw new Error(key)
    return text.replace(/\{(\w+)\}/g, (_, name: string) => String(params[name]))
  }
  const label = (reversal: 'has_reversal' | 'reversal' | 'row_has_reversal' | 'row_reversal' | null, vanished: boolean) => restoreRecordLabel(t, locale,
    { pool_kind: 'expense', anchor: 'line:1', ...(vanished ? { vanished: { 'line:1': gone } } : {}) },
    restoreNames({ lines: { 'line:1': { entry_id: 1, date: '2026-04-02', document_no: 'SYN-1', description: null, partner: null, account_code: '602100', side: 'credit', amount_cents: 4500, reversal } } }))
  const plain = label(null, false)
  expect(plain).toMatch(/SYN-1$/)
  const suffixes = [false, true].flatMap(vanished => (['has_reversal', 'reversal', 'row_has_reversal', 'row_reversal'] as const).map(reversal => {
    const text = label(reversal, vanished)
    expect(text).toMatch(/SYN-1 \(.+\)$/)
    expect(/podkladech|source data/.test(text)).toBe(vanished)
    // Jen záznam z deníku: text netvrdí, že je zápis nebo řádek stornovaný (storno mohlo být samo stornované).
    expect(text).not.toMatch(/stornovan|been reversed/)
    return text.slice(text.indexOf('SYN-1'))
  }))
  expect(new Set(suffixes).size).toBe(8)
})
