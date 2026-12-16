import type { RouteLocationRaw } from 'vue-router'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import type {
  PayrollJmhzProtocolRemediation,
  PayrollJmhzRemediationKind,
  PayrollJmhzXmlDryRunBlocker,
} from '@/api/payroll'
import { averageEarningsTarget } from './payrollRemediation'
import { payrollCodeKey } from './payrollServerMessage'

/**
 * Kam se nález měsíčního hlášení opravuje.
 *
 * Druh nápravy posílá server (`JmhzBlockerCatalog`) u každého nálezu, takže
 * UI už nemusí znát každý kód zvlášť. Dřív kód, který v překladech nebyl,
 * skončil „neznámou blokací" s odkazem na podporu, přestože server věděl,
 * kde se údaj doplňuje.
 */
export interface JmhzRemediationContext {
  /** `YYYY-MM` vykazovaného období, pokud je znám. */
  period?: string | null
  /** Vztah → osoba, aby šlo z nálezu na vztahu otevřít kartu osoby a naopak. */
  employments?: { id: number, employee_id: number }[]
}

const EMPLOYMENT_KINDS: PayrollJmhzRemediationKind[] = [
  'employment_terms',
  'employment_profile',
  'employment_identity',
  'registration',
  'absences',
  'averages',
  'time',
  'workplace',
  'deferred_income',
]

export function isDeclarationSignatureDateBlocker(blocker: PayrollJmhzXmlDryRunBlocker): boolean {
  return blocker.code === 'jmhz_2027_source_missing' && blocker.attribute_ids?.includes('10575') === true
}

export function declarationSignatureDatesBulkPath(blocker: PayrollJmhzXmlDryRunBlocker, back: string): string | null {
  const path = blocker.bulk_remediation_path
  if (!isDeclarationSignatureDateBlocker(blocker) || !path?.startsWith('/payroll/people?')) return null
  const params = new URLSearchParams(path.slice('/payroll/people?'.length))
  if (params.get('bulk') !== 'tax_declaration_signed_on') return null
  params.set('back', back)
  return `/payroll/people?${params.toString()}`
}

export function jmhzRemediationKind(blocker: PayrollJmhzXmlDryRunBlocker): PayrollJmhzRemediationKind {
  if (blocker.remediation?.kind) return blocker.remediation.kind
  switch (blocker.entity_type) {
    case 'employment': return 'employment_terms'
    case 'person':
    case 'employee': return 'employee_identity'
    case 'component': return 'components'
    case 'office': return 'office'
    case 'run':
    case 'revision': return 'runs'
    default: return 'retry'
  }
}

/**
 * Cíl prokliku. `null` = na nálezu není kam jít (znovu spustit test nebo
 * případ zpracovat ručně); UI pak ukáže jen krok.
 */
export function jmhzRemediationTarget(
  blocker: PayrollJmhzXmlDryRunBlocker,
  entityId: number | null,
  context: JmhzRemediationContext = {},
): RouteLocationRaw | null {
  const kind = jmhzRemediationKind(blocker)
  const field = blocker.remediation?.field ?? null
  const period = context.period ?? null
  const periodQuery = period ? { period } : {}
  const employments = context.employments ?? []
  let employmentId: number | null = null
  let employeeId: number | null = null
  if (entityId !== null) {
    if (blocker.entity_type === 'employment') {
      employmentId = entityId
      employeeId = employments.find(item => item.id === entityId)?.employee_id ?? null
    } else if (blocker.entity_type === 'person' || blocker.entity_type === 'employee') {
      employeeId = entityId
      const own = employments.filter(item => item.employee_id === entityId)
      employmentId = own.length === 1 ? own[0]!.id : null
    }
  }
  const scope = {
    ...(employeeId === null ? {} : { person: String(employeeId) }),
    ...(employmentId === null ? {} : { employment: String(employmentId) }),
  }
  if (EMPLOYMENT_KINDS.includes(kind) && employmentId === null && employeeId === null && entityId !== null) {
    return { name: 'payroll-people' }
  }
  switch (kind) {
    case 'employment_terms':
    case 'workplace':
      return { name: 'payroll-people', query: { ...scope, panel: 'employment_terms', ...(field ? { field } : {}) } }
    case 'employment_profile':
      return { name: 'payroll-people', query: { ...scope, panel: 'jmhz_profile' } }
    case 'employment_identity':
      return {
        name: 'payroll-people',
        query: {
          ...scope,
          panel: 'jmhz_identity',
          field: field ?? (blocker.code === 'jmhz_identity_id_ppv_missing'
            ? 'jmhz.employment_external_identifier'
            : 'jmhz.person_external_identifier'),
        },
      }
    case 'registration':
      return employmentId === null
        ? { name: 'payroll-people' }
        : { name: 'payroll-people', query: { ...scope, panel: 'registration' } }
    case 'employee_identity':
      return employeeId === null
        ? { name: 'payroll-people' }
        : { name: 'payroll-people', query: { person: String(employeeId), panel: 'registration_identity' } }
    case 'opening_balances':
      return employeeId === null
        ? { name: 'payroll-people' }
        : { name: 'payroll-people', query: { person: String(employeeId), panel: 'opening_balances' } }
    case 'statutory_evidence':
      return employeeId === null
        ? { name: 'payroll-people' }
        : { name: 'payroll-people', query: {
            person: String(employeeId), panel: 'statutory_evidence', ...(field ? { field } : {}),
          } }
    case 'dependants':
      return employeeId === null
        ? { name: 'payroll-people' }
        : { name: 'payroll-people', query: { person: String(employeeId), panel: 'dependants' } }
    case 'absences':
      return employmentId === null
        ? { name: 'payroll-absences', query: { tab: 'absences', ...periodQuery } }
        : { name: 'payroll-absences', query: { employment: String(employmentId), tab: 'absences', ...periodQuery } }
    case 'averages': {
      if (employmentId !== null && period) {
        return averageEarningsTarget(
          employmentId,
          Number(period.slice(0, 4)),
          Math.ceil(Number(period.slice(5, 7)) / 3),
        )
      }
      const quarterQuery = period
        ? { year: period.slice(0, 4), quarter: String(Math.ceil(Number(period.slice(5, 7)) / 3)) }
        : {}
      return employmentId === null
        ? { name: 'payroll-absences', query: { tab: 'averages', ...quarterQuery } }
        : { name: 'payroll-absences', query: { employment: String(employmentId), tab: 'averages', ...quarterQuery } }
    }
    case 'time':
      return employmentId === null
        ? { name: 'payroll-time', query: periodQuery }
        : { name: 'payroll-time', query: { employment: String(employmentId), ...periodQuery } }
    case 'runs':
      return { name: 'payroll-runs', query: periodQuery }
    case 'components':
      return {
        name: 'payroll-components',
        query: jmhzComponentQuery(blocker.code, blocker.entity_type === 'component' ? entityId : null),
      }
    case 'ordinary_evidence':
      return { name: 'payroll-submissions-tab', params: { tab: 'jmhz' }, query: periodQuery, hash: '#jmhz-ordinary-evidence' }
    case 'employer_annual':
      // Stejně jako server: rok hlášeného období, ne výchozí rok formuláře.
      return {
        name: 'payroll-settings',
        query: { tab: 'submissions', ...(period && /^\d{4}-/.test(period) ? { year: period.slice(0, 4) } : {}) },
        hash: '#jmhz-employer-annual-evidence',
      }
    case 'office':
      return { name: 'payroll-settings', query: { tab: 'employer' }, hash: '#payroll-employer-offices' }
    case 'annual_settlement': {
      // Leden a únor hlásí zúčtování MINULÉHO roku; stejně jako server
      // (`JmhzBlockerRemediationPath`) odkaz nese rok, osobu a u nerozhodnuté
      // žádosti zúžení na nerozhodnuté osoby.
      const year = period && /^\d{4}-/.test(period) ? { year: String(Number(period.slice(0, 4)) - 1) } : {}
      const state = ANNUAL_REQUEST_CODES.includes(blocker.code) ? { state: 'request_undecided' } : {}
      const person = employeeId === null ? {} : { person: String(employeeId) }
      return { name: 'payroll-annual-settlement', query: { ...year, ...state, ...person } }
    }
    case 'deferred_income':
      return { name: 'payroll-people', query: { ...scope, panel: 'deferred_income' } }
    case 'takeover':
      return { name: 'payroll-imports', query: { tab: 'reconciliation' } }
    case 'correction':
    case 'submission':
      return { name: 'payroll-submissions-tab', params: { tab: 'transport' } }
    case 'support':
      return '/admin/support'
    case 'retry':
    case 'manual':
    default:
      return null
  }
}

/** Nerozhodnutá žádost o roční zúčtování (JMHZ 10319). */
export const ANNUAL_REQUEST_CODES = [
  'jmhz_annual_request_source_missing',
  'jmhz_annual_request_status_unresolved',
]

/**
 * Hromadné „nepožádal" na stránce Roční zúčtování pro osoby jednoho hlášení.
 *
 * Hlášení za leden a únor se ptá na zúčtování MINULÉHO roku. Seznam se zúží
 * na nerozhodnuté a na osoby hlášení (`employees`); bez toho stránka ukázala
 * všechny nerozhodnuté osoby roku, i ty, které v měsíci nepracovaly.
 * `preselect` je vybere všechny, potvrzuje se až dialogem na stránce.
 */
export function annualSettlementRequestTarget(
  period: string | null | undefined,
  employeeIds: number[] = [],
  preselect = true,
  returnTo: string | null = null,
): RouteLocationRaw {
  const year = period && /^\d{4}-/.test(period) ? { year: String(Number(period.slice(0, 4)) - 1) } : {}
  const ids = [...new Set(employeeIds.filter(id => Number.isInteger(id) && id > 0))]
  return {
    name: 'payroll-annual-settlement',
    query: {
      ...year,
      state: 'request_undecided',
      ...(ids.length > 0 ? { employees: ids.join(',') } : {}),
      ...(preselect ? { select: 'all' } : {}),
      ...(returnTo ? { return: returnTo } : {}),
    },
  }
}

/**
 * Proklik na číselník složek, stejně jako `JmhzBlockerRemediationPath::componentPath()`
 * na serveru: jednotlivá složka otevře svoje zařazení do JMHZ, souhrnný nález
 * číselník vyfiltrovaný na složky s tímtéž problémem.
 */
export function jmhzComponentQuery(code: string, componentId: number | null): Record<string, string> {
  if (componentId !== null) return { tab: 'catalog', component: String(componentId), panel: 'jmhz' }
  // Neověřené zařazení odměny je zařazení, ne chybějící stav — filtr ho nemá.
  if (code === 'component_jmhz_bonus_regularity_unverified') return { tab: 'catalog' }
  const jmhz = code === 'component_jmhz_manual_review'
    ? 'manual_review'
    : code === 'component_jmhz_treatment_invalid' ? 'invalid' : 'missing'
  return { tab: 'catalog', jmhz }
}

/**
 * Cíl prokliku u chyby z protokolu ČSSZ. Protokol zná jen IK MPSV a ID PPV,
 * ne naše ID vztahu, takže karta konkrétního zaměstnance se neotevře: vede
 * se na agendu, kde se náprava dělá (identifikátory hledá účetní podle
 * údajů z protokolu, které se u chyby ukazují).
 */
export function jmhzProtocolRemediationTarget(
  remediation: PayrollJmhzProtocolRemediation,
): RouteLocationRaw | null {
  return jmhzRemediationTarget(
    {
      code: remediation.code,
      entity_type: 'protocol',
      entity_id: null,
      attribute_ids: [],
      remediation: { kind: remediation.kind, field: remediation.field },
    },
    null,
  )
}

/**
 * Chyba serveru v jazyce uživatele.
 *
 * Server píše důvody česky (a v češtině jsou podrobnější, jmenují dotčené
 * a krok). V jiném jazyce by účetní dostala českou větu, proto se tam
 * sáhne po překladu kódu chyby, když ho katalog zná.
 */
export function jmhzErrorMessage(
  t: (key: string) => string,
  te: (key: string) => boolean,
  locale: string,
  error: unknown,
  fallbackKey: string,
): string {
  const key = locale !== 'cs' ? payrollCodeKey(te, apiErrorCode(error)) : null
  if (key !== null) return t(key)

  return apiErrorMessage(error, t(fallbackKey))
}

/**
 * Popisek kódu: nejdřív katalog kódů, pak starší blok, pak věta serveru.
 *
 * Výjimka: když server označí svůj důvod za přesnější než obecný popisek
 * kódu (`reason_specific`, např. PROČ je variabilní symbol neplatný nebo
 * KTERÝ údaj hlášení 2027 chybí), ukáže se v češtině věta serveru. Obecný
 * popisek kódu by přesný důvod zahodil.
 */
export function jmhzBlockerLabel(
  t: (key: string) => string,
  te: (key: string) => boolean,
  blocker: PayrollJmhzXmlDryRunBlocker,
  locale?: string,
): string {
  if (locale === 'cs' && blocker.reason_specific && blocker.reason) return blocker.reason
  if (isDeclarationSignatureDateBlocker(blocker)) return t('payroll.declaration_signature_dates.jmhz_required')
  const catalog = `payroll.jmhz_gate.codes.${blocker.code}`
  if (te(catalog)) return t(catalog)
  const legacy = `payroll.submissions.overview.jmhz_dry_run_blockers.${blocker.code}`
  if (te(legacy)) return t(legacy)
  if (blocker.reason) return blocker.reason
  return t('payroll.jmhz_gate.unlabelled')
}
