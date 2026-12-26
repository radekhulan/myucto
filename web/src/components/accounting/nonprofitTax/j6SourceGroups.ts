import type { J6Capabilities, J6DecisionKind, J6DecisionTitleFields, J6SourceFilter, J6SourceGroup, J6SourceGroupException, J6SourceGroupPage } from '@/api/nonprofitTaxJ6Types'
import { contextMap, GROUP_KEY } from './j6SourceView'

/** Skupina sečtená ze všech částí souhrnu: mapy jako objekty (PHP posílá prázdnou mapu jako pole). */
export interface J6MergedGroup extends Omit<J6SourceGroup, 'exceptions' | 'titles' | 'cohorts'> {
  exceptions: Partial<Record<J6SourceGroupException, number>>
  titles: Record<string, number>
  cohorts: Record<string, number>
}
export interface J6MergedGroups { groups: Map<string, J6MergedGroup>; declaredCohorts: Record<string, string[]> }

/** Větve, které se rozhodují jen po řádku (J6SourceGroupKey::ROW_ONLY_BRANCHES): skupina je jen přehled. */
export const ROW_ONLY_BRANCHES: ReadonlySet<string> = new Set(['fund_release', 'svj_owner', 'receipt', 'fund_decrease', 'unknown'])
/** Větve klíče skupiny v pořadí filtru (J6SourceGroupKey::BRANCHES). */
export const GROUP_BRANCHES = ['revenue', 'expense', 'expense:zero', 'fund_release', 'svj_owner', 'receipt', 'fund_decrease', 'unknown'] as const
/** Fakta, která patří jednomu řádku (J6GroupTemplateCheck::PER_ROW_FACTS): šablona skupiny je nenabízí, doplní je server podle volby. */
export const PER_ROW_FACTS: ReadonlySet<string> = new Set(['gross_interest_cents', 'withholding_cents'])
/** Co řádky skupiny jsou, je-li úrok a daň na samostatných řádcích (J6GroupTemplateCheck::INTEREST). */
export const INTEREST_CHOICES = ['gross', 'withheld'] as const
export type J6InterestChoice = typeof INTEREST_CHOICES[number]

/**
 * Chce titul hrubý úrok a sraženou daň? Čistý úrok v jedné částce se pak rozhoduje po řádcích. Podmínky nese `requires`
 * i alternativy `when`. Údaj, který vyvolá až zvolený způsob zdanění ruční metody (`final_method`), titul neoznačí.
 */
export function netInterestTitle(fields: J6DecisionTitleFields | null): boolean {
  return (fields?.facts ?? []).filter(field => PER_ROW_FACTS.has(field.key))
    .some(field => (field.when ?? [{ required: field.required, requires: {} }])
      .some(option => option.required && !('final_method' in { ...field.requires, ...option.requires })))
}

export function emptyGroups(): J6MergedGroups {
  return { groups: new Map(), declaredCohorts: {} }
}

function add(target: Record<string, number>, source: Record<string, number> | []) {
  for (const [key, count] of Object.entries(contextMap(source))) target[key] = (target[key] ?? 0) + count
}

/**
 * Přičte část souhrnu: počty a částky se podle klíče skupiny sčítají, nic se nepočítá z řádků. Skupina, jejíž řádky
 * leží ve více částech, přijde v každé z nich se součty své části. Návrh titulu platí, jen když ho má každá část: část
 * s řádkem rozhodnutým k období ho nemá.
 */
export function mergeGroupPage(merged: J6MergedGroups, page: Pick<J6SourceGroupPage, 'groups' | 'declared_cohorts'>): J6MergedGroups {
  for (const group of page.groups) {
    let target = merged.groups.get(group.key)
    if (!target) {
      target = { ...group, rows: 0, amount_cents: 0, decided: 0, writable: 0, exceptions: {}, titles: {}, cohorts: {} }
      merged.groups.set(group.key, target)
    }
    if (group.title_suggested !== target.title_suggested) target.title_suggested = null
    target.rows += group.rows
    target.amount_cents += group.amount_cents
    target.decided += group.decided
    target.writable += group.writable
    add(target.exceptions as Record<string, number>, group.exceptions as Record<string, number> | [])
    add(target.titles, group.titles)
    add(target.cohorts, group.cohorts)
  }
  for (const [kind, cohorts] of Object.entries(contextMap(page.declared_cohorts))) merged.declaredCohorts[kind] = cohorts
  return merged
}

export function exceptionCount(group: J6MergedGroup): number {
  return Object.values(group.exceptions).reduce((sum, count) => sum + (count ?? 0), 0)
}

export type J6GroupState = 'decided' | 'partial' | 'open' | 'rowOnly'
/** Stav skupiny pro odznak: vše rozhodnuto, částečně, nic, nebo skupina rozhodovaná jen po řádku. */
export function groupState(group: J6MergedGroup): J6GroupState {
  if (group.decided >= group.rows) return 'decided'
  if (ROW_ONLY_BRANCHES.has(group.branch)) return 'rowOnly'
  return group.decided > 0 ? 'partial' : 'open'
}

/** Větev schématu rozhodnutí pro skupinu (`expense:zero` = náklad); skupiny po řádku žádnou nemají. */
export function groupDecisionKind(group: Pick<J6SourceGroup, 'branch'>): J6DecisionKind | null {
  if (group.branch === 'revenue') return 'revenue'
  if (group.branch === 'expense' || group.branch === 'expense:zero') return 'expense'
  return null
}

/** Nejčastější hodnoty mapy (titulů, kohort) sestupně; zbytek sečtený jako `other`. */
export function topCounts(map: Record<string, number>, limit = 5): { items: [string, number][]; other: number } {
  const sorted = Object.entries(map).sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0]))
  return { items: sorted.slice(0, limit), other: sorted.slice(limit).reduce((sum, [, count]) => sum + count, 0) }
}

export type J6GroupBlock = 'readOnly' | 'sourceIncomplete' | 'proposals' | 'sourceStale' | 'rulesChanged' | 'sourceNotCaptured' | 'noSchema' | 'profileConflict' | 'notAllowed'
/**
 * Proč skupinový zápis nejde (null = jde): jen u úplného podkladu bez čekajících návrhů obnovy, nad aktuálním snímkem
 * a pravidly, s právem úprav a se zvoleným postavením (schéma rozhodnutí). Rozpor s potvrzeným profilem (příznak
 * `actions.group`) je `profileConflict` s nabídkou obnovy, i u konceptu bez schématu (obnova převezme postavení profilu).
 * Ostatní důvody serveru (např. uzamčené období) jsou `notAllowed` s důvodem ze serveru;
 * `rules_unchecked` po úpravě konceptu blokaci nedělá (stav pravidel zná plocha z posledního načtení).
 */
export function groupBlock(capabilities: J6Capabilities | null | undefined, editable: boolean, hasSchema: boolean): J6GroupBlock | null {
  if (!editable || !capabilities?.can_edit) return 'readOnly'
  if (capabilities.reason_code === 'nonprofit_tax_draft_rules_changed') return 'rulesChanged'
  // Koncept bez neměnného snímku podkladu (založený před jeho zachycením) nemá zjištění, jen obnovu.
  if (capabilities.reason_code === 'nonprofit_tax_draft_source_not_captured') return 'sourceNotCaptured'
  if (capabilities.source_stale === true) return 'sourceStale'
  if (!capabilities.source_complete) return 'sourceIncomplete'
  if ((capabilities.pending_proposals ?? 0) > 0) return 'proposals'
  const group = capabilities.actions?.group
  // Rozpor s potvrzeným profilem napraví obnova konceptu (převezme aktuální postavení).
  if (group && !group.allowed && group.code === 'nonprofit_tax_legal_profile_conflict') return 'profileConflict'
  if (!hasSchema) return 'noSchema'
  if (group && !group.allowed && group.code !== 'nonprofit_tax_draft_rules_unchecked') return 'notAllowed'
  return null
}

/**
 * Filtr tabulky podkladu pro „Zobrazit řádky“: klíč skupiny, který server vyhodnotí stejně jako souhrn (jen řádky skupiny,
 * bez analytik a sousedních skupin téhož účtu). Skupina řádků se zjištěním může nést osu mimo číselník (klíč, který filtr
 * nepřijme); pak tabulka ukáže řádky účtu s viditelným čipem účtu, ne tiše celý podklad.
 */
export function groupSourceFilter(group: Pick<J6SourceGroup, 'key' | 'account_id'>): J6SourceFilter {
  return GROUP_KEY.test(group.key) ? { group: group.key } : { account_id: group.account_id }
}

/** Části klíče skupiny pro čip filtru (větev, účet, činnost, druh činnosti, daňový režim); neznámý tvar = null. */
export function parseGroupKey(key: string): { branch: string; account_id: number; activity: string | null; activity_kind_id: number | null; tax_regime: string | null } | null {
  const match = GROUP_KEY.exec(key)
  if (!match) return null
  return { branch: match[1]!, account_id: Number(match[2]), activity: match[3] || null, activity_kind_id: match[4] ? Number(match[4]) : null, tax_regime: match[5] || null }
}
