import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import cs from '../cs.json'
import en from '../en.json'

/**
 * Enumy z databáze, jejichž hodnoty UI zobrazuje přes i18n prefix (codeLabel a obdobné
 * helpery). Nová hodnota v migraci bez popisku by se v UI ukázala jako syrový kód, proto
 * test porovnává hodnoty ENUM z otisku schématu s klíči v obou jazycích.
 * Klíč: `tabulka.sloupec`, hodnota: jeden nebo více i18n prefixů.
 */
const ENUM_LABELS: Record<string, string[]> = {
  'stock_takes.status': ['stock.take_status'],
  'invoice_payments.source': ['invoice.payments.sources'],
  'bank_statements.source': ['invoice.payments.bank_sources'],
  'journal_entries.source_type': ['accounting.journal.source'],
  'accrual_entry_links.role': ['accruals.link_role'],
  'payroll_component_definitions.exemption_basis': ['payroll.components.exemption_basis'],
  'accounting_periods.status': ['accounting.periods.status', 'accounting.closing.status'],
  'assets.status': ['accounting.assets.status'],
  'internal_documents.status': ['internal_documents.status'],
  'other_items.status': ['other_items.status'],
  'payroll_runs.status': ['payroll.runs.status'],
  'purchase_invoices.status': ['purchase_invoice.status'],
  'sales_quotes.status': ['sales_quotes.status'],
  'payroll_absences.status': ['payroll_absence.status'],
  'gopay_movements.status': ['gopay.movement_status'],
  'pos_gastro_reservations.status': ['pos.reservations.status'],
  'purchase_invoice_approvals.status': ['purchase_approval.status'],
  'payroll_employments.status': ['payroll.people.employment_status'],
  'payroll_inputs.status': ['payroll.components.input_status'],
}

type Schema = { tables: Record<string, { columns: Record<string, string> }> }
const schema = JSON.parse(readFileSync(resolve(__dirname, '../../../../db/schema.snapshot.json'), 'utf8')) as Schema

function enumValues(column: string): string[] {
  const [table, col] = column.split('.')
  const definition = schema.tables[table]?.columns[col]
  if (!definition) throw new Error(`Sloupec ${column} v otisku schématu chybí`)
  const match = /^enum\((.*)\)/.exec(definition)
  if (!match) throw new Error(`Sloupec ${column} není ENUM: ${definition}`)
  return [...match[1].matchAll(/'((?:[^']|'')*)'/g)].map(m => m[1].replace(/''/g, "'"))
}

function lookup(messages: unknown, path: string): Record<string, unknown> | undefined {
  let node: unknown = messages
  for (const part of path.split('.')) {
    if (!node || typeof node !== 'object') return undefined
    node = (node as Record<string, unknown>)[part]
  }
  return node && typeof node === 'object' ? node as Record<string, unknown> : undefined
}

describe('pokrytí enumů z databáze popisky', () => {
  const cases = Object.entries(ENUM_LABELS).flatMap(([column, prefixes]) => prefixes.map(prefix => [column, prefix] as const))

  it.each(cases)('%s → %s', (column, prefix) => {
    const values = enumValues(column)
    expect(values.length).toBeGreaterThan(0)
    for (const [locale, messages] of [['cs', cs], ['en', en]] as const) {
      const labels = lookup(messages, prefix)
      expect(labels, `${locale}: ${prefix}`).toBeDefined()
      const missing = values.filter(value => typeof labels?.[value] !== 'string' || labels[value] === '')
      expect(missing, `${locale}: chybí ${prefix}.{${missing.join(',')}}`).toEqual([])
    }
  })
})
