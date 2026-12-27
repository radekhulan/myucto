import type { J6ActivityKindRef, J6LineContext, J6PoolKind, J6RestoreContext, J6RestoreRowSummary } from '@/api/nonprofitTaxJ6Types'
import { activityKindLabel, dateLabel, money } from './j6Labels'
import { contextMap } from './j6SourceView'

type Translate = (key: string, params?: Record<string, unknown>) => string

/** Záznam náhledu obnovy nebo návrhu přenosu, který se pojmenuje: rozhodnutí, činnost, fond, nebo vazba. */
export interface RestoreRecord {
  source_id?: string
  row?: J6RestoreRowSummary | null
  activity_kind_id?: string
  pool_kind?: J6PoolKind
  anchor?: string
  cost_id?: string
  vanished?: Record<string, J6RestoreRowSummary>
}
export interface RestoreNames { lines: Record<string, J6LineContext>; kinds: Record<string, J6ActivityKindRef>; ambiguous: Set<string> }

/** Mapy stránky připojené k mapám už načtených stránek. */
export function restoreNames(page: J6RestoreContext, previous?: RestoreNames): RestoreNames {
  const lines = { ...previous?.lines, ...contextMap(page.lines) }
  const first = new Map<string, string>()
  const ambiguous = new Set<string>()
  for (const [id, line] of Object.entries(lines)) {
    const key = JSON.stringify([line.date, line.account_code, line.amount_cents, line.document_no, line.description])
    const seen = first.get(key)
    if (seen) {
      ambiguous.add(seen)
      ambiguous.add(id)
    } else first.set(key, id)
  }
  return { lines, ambiguous, kinds: { ...previous?.kinds, ...contextMap(page.activity_kinds) } }
}

/**
 * Řádek deníku: datum, účet a částka podle podkladů, bez nich podle deníku (se stranou MD/D), a doklad s popisem.
 * Řádek, který v deníku už není, to řekne i s číslem, aby šly rozlišit dva zaniklé řádky se stejnými údaji.
 */
function lineText(t: Translate, locale: string, id: string, summary: J6RestoreRowSummary | null | undefined, names: RestoreNames): string {
  const line = names.lines[id]
  const number = id.replace(/^line:/, '')
  const facts = (date: string | null, account: string | null | undefined, cents: number | null | undefined) =>
    [dateLabel(locale, date), account, typeof cents === 'number' ? money(locale, cents) : ''].filter(Boolean).join(' · ')
  const known = summary ? facts(summary.date, summary.account_code, summary.amount_cents) : ''
  if (!line) return known ? t('nonprofitTaxJ6.restore.vanishedKnown', { row: known, line: number }) : t('nonprofitTaxJ6.restore.vanishedLine', { line: number })
  const account = line.account_code && line.side ? line.account_code + ' ' + t('nonprofitTaxJ6.jointChange.sides.' + line.side) : line.account_code
  const label = names.ambiguous.has(id) ? t('nonprofitTaxJ6.source.lineLabel', { line: number }) : ''
  return [known || facts(line.date, account, line.amount_cents), line.document_no, line.description, label].filter(Boolean).join(' · ')
}

export function restoreRecordLabel(t: Translate, locale: string, record: RestoreRecord, names: RestoreNames): string {
  if (record.activity_kind_id) return activityKindLabel(t, names.kinds[record.activity_kind_id], record.activity_kind_id)
  // Kotva fondu a konec vazby: záznam o stornu v deníku a že řádek zůstal v deníku, ale ne v podkladech
  // (storno až v dalším roce ho v podkladech nechává). U rozhodnutí to říká třída a důvod.
  const line = (id: string) => {
    const text = lineText(t, locale, id, record.vanished?.[id], names)
    const reversal = names.lines[id]?.reversal
    const gone = record.vanished?.[id] && names.lines[id]
    if (reversal) return t(`nonprofitTaxJ6.restore.${gone ? 'entryVanished' : 'entry'}.${reversal}`, { row: text })
    return gone ? t('nonprofitTaxJ6.restore.vanishedSource', { row: text }) : text
  }
  if (record.anchor) return `${t('nonprofitTaxJ6.funding.poolKinds.' + record.pool_kind)} · ${line(record.anchor)}`
  if (record.cost_id) return `${line(record.source_id ?? '')} → ${line(record.cost_id)}`
  return record.source_id ? lineText(t, locale, record.source_id, record.row, names) : ''
}
