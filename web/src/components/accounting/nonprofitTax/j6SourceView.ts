import type { LocationQuery, LocationQueryRaw } from 'vue-router'
import type { J6ActivityKindRef, J6DecisionKindRef, J6SourceEntryContext, J6SourceFilter, J6SourceRow, J6TaxDecision } from '@/api/nonprofitTaxJ6Types'

/** Řádek podkladu s kontextem stránky, jak ho plocha ukazuje a předává výběrům (fond, vazba, rozhodnutí). */
export interface J6SourceView {
  row: J6SourceRow
  /** Kontext zápisu podle současného deníku; null = zápis od snímku v deníku není. */
  entry: J6SourceEntryContext | null
  activityKind: J6ActivityKindRef | null
  /** Rozhodnutí konceptu k řádku; undefined = stránka rozhodnutí nenese (zmrazený podklad). */
  decision?: J6TaxDecision | null
  /** Větev schématu rozhodnutí podle serveru; undefined = stránka ji nenese. */
  decisionKind?: J6DecisionKindRef
  /** Návrh právního titulu podle účtu řádku; undefined = bez návrhu. */
  titleSuggested?: string
}

const SOURCE_KINDS: J6SourceRow['kind'][] = ['revenue', 'expense', 'receipt', 'fund_decrease']
/** Klíče filtrů podkladů v URL; předpona je odliší od ostatních parametrů stránky (období, zjištění). */
/** Tvar klíče z J6SourceGroupKey::encode (větev|účet|činnost|druh činnosti|režim); obsah ověří server. */
export const GROUP_KEY = /^([a-z_]{1,32}(?::zero)?)\|([1-9][0-9]{0,18})\|([a-z_]{0,32})\|([1-9][0-9]{0,18})?\|([a-z_]{0,32})$/
export const SOURCE_FILTER_QUERY = { account_id: 'j6_account', kind: 'j6_kind', activity_kind_id: 'j6_activity', decided: 'j6_decided', group: 'j6_group' } as const

/** PHP vrací prázdnou mapu jako prázdné pole. */
export function contextMap<T>(value: Record<string, T> | [] | undefined | null): Record<string, T> {
  return value && !Array.isArray(value) ? value : {}
}

export function sourceViews(page: {
  rows: J6SourceRow[]
  entries?: Record<string, J6SourceEntryContext> | []
  activity_kinds?: Record<string, J6ActivityKindRef> | []
  decisions?: Record<string, J6TaxDecision> | []
  decision_kinds?: Record<string, J6DecisionKindRef> | []
  title_suggestions?: Record<string, string> | []
}): J6SourceView[] {
  const decisionKinds = contextMap(page.decision_kinds)
  const suggestions = contextMap(page.title_suggestions)
  const entries = contextMap(page.entries)
  const kinds = contextMap(page.activity_kinds)
  const decisions = page.decisions === undefined ? null : contextMap(page.decisions)
  return page.rows.map(row => ({
    row,
    entry: entries[String(row.entry_id)] ?? null,
    activityKind: row.activity_kind_id !== null ? kinds[String(row.activity_kind_id)] ?? null : null,
    ...(decisions ? { decision: decisions[row.id] ?? null } : {}),
    ...(decisionKinds[row.id] ? { decisionKind: decisionKinds[row.id] } : {}),
    ...(suggestions[row.id] ? { titleSuggested: suggestions[row.id] } : {}),
  }))
}

function single(value: LocationQuery[string] | undefined): string | null {
  const first = Array.isArray(value) ? value[0] : value
  return typeof first === 'string' && first !== '' ? first : null
}
function positiveId(value: string | null): number | undefined {
  return value !== null && /^[1-9][0-9]{0,14}$/.test(value) ? Number(value) : undefined
}

/** Filtr podkladů z URL; neplatné hodnoty se tiše vynechají (server by je odmítl). */
export function sourceFilterFromQuery(query: LocationQuery, allowDecided: boolean): J6SourceFilter {
  const filter: J6SourceFilter = {}
  const account = positiveId(single(query[SOURCE_FILTER_QUERY.account_id]))
  if (account) filter.account_id = account
  const kind = single(query[SOURCE_FILTER_QUERY.kind])
  if (kind && (SOURCE_KINDS as string[]).includes(kind)) filter.kind = kind as J6SourceRow['kind']
  const activity = positiveId(single(query[SOURCE_FILTER_QUERY.activity_kind_id]))
  if (activity) filter.activity_kind_id = activity
  const decided = single(query[SOURCE_FILTER_QUERY.decided])
  if (allowDecided && (decided === 'yes' || decided === 'no')) filter.decided = decided
  const group = single(query[SOURCE_FILTER_QUERY.group])
  if (group && GROUP_KEY.test(group)) filter.group = group
  return filter
}

/** URL s filtrem podkladů; ostatní parametry stránky zůstanou. */
export function sourceFilterToQuery(query: LocationQuery, filter: J6SourceFilter): LocationQueryRaw {
  const next: LocationQueryRaw = { ...query }
  for (const key of Object.keys(SOURCE_FILTER_QUERY) as (keyof typeof SOURCE_FILTER_QUERY)[]) {
    const value = filter[key]
    if (value === undefined || value === null) delete next[SOURCE_FILTER_QUERY[key]]
    else next[SOURCE_FILTER_QUERY[key]] = String(value)
  }
  return next
}

export function sameSourceFilter(a: J6SourceFilter, b: J6SourceFilter): boolean {
  return (Object.keys(SOURCE_FILTER_QUERY) as (keyof typeof SOURCE_FILTER_QUERY)[]).every(key => (a[key] ?? null) === (b[key] ?? null))
}
