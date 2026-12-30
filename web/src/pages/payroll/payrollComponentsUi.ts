import type {
  PayrollInputImportIssue,
  PayrollInputImportPreview,
  PayrollInputStatus,
} from '@/api/payroll'
import type { PayrollAbsenceEmployment } from '@/api/payrollAbsences'

export interface PayrollImportFingerprintSource {
  period: string
  format: 'csv' | 'xlsx'
  source_name: string
  content_base64: string
}

export interface PayrollEmploymentOption {
  employee_id: number
  employment_id: number
  full_name: string
  code: string
  relation_type: string
  status: string
  start_date: string | null
  end_date: string | null
}

/**
 * Platí vztah v měsíci vstupu? `ended` = skončil před měsícem,
 * `not_started` = začne až po něm. Stejné pravidlo hlídá náhled dopadu
 * na serveru (`PayrollInputPreviewService::employmentPeriodWarning`);
 * tady jde o okamžité varování při výběru vztahu.
 */
export function payrollEmploymentPeriodFit(
  option: Pick<PayrollEmploymentOption, 'start_date' | 'end_date'>,
  period: string,
): 'ok' | 'ended' | 'not_started' {
  if (!/^\d{4}-\d{2}$/.test(period)) return 'ok'
  const first = `${period}-01`
  const last = `${period}-31`
  if (option.end_date && option.end_date < first) return 'ended'
  if (option.start_date && option.start_date > last) return 'not_started'
  return 'ok'
}

/**
 * Smí se mzdový vstup ještě opravit?
 *
 * Kdo smí schvalovat, ukládá rovnou schválené vstupy — a musel by si tím první
 * uloženou částkou zabetonovat vlastní řádek, kdyby schválené pole zůstalo
 * zamčené. Dokud vstup nepohltil mzdový běh (`locked`), jde ho opravit; server
 * ho na tu dobu vrátí do konceptu a schválí znovu. Bez práva schvalovat platí
 * původní pravidlo: upravit jde jen koncept.
 *
 * Pravidlo žije tady, protože ho potřebují DVĚ obrazovky — rychlé vstupy (kde
 * se edituje) a karty zaměstnanců na přehledu (kde se jen říká, jestli je
 * částka ještě otevřená). Když si každá držela vlastní kopii, tvrdily o téže
 * částce dvě různé věci.
 */
export function payrollInputEditable(
  status: PayrollInputStatus | null | undefined,
  canApprove: boolean,
): boolean {
  if (status === null || status === undefined || status === 'draft') return true

  return status === 'approved' && canApprove
}

export function localPayrollPeriod(date = new Date()): string {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`
}

/**
 * Mzdový měsíc, na kterém se právě pracuje — tedy PŘEDCHOZÍ.
 *
 * Mzda se zpracovává až po skončení měsíce: v září se dělá srpen, výplata jde
 * do poloviny září, podání a odvody do 20. září. Otevírat mzdové obrazovky na
 * dnešním měsíci proto znamenalo pokaždé prázdno a ruční přepnutí o měsíc zpět
 * — u každého seznamu, každého podání a každého exportu zvlášť. Pár kroků do
 * měsíce se navíc dá zadat do špatného období, aniž si toho kdokoli všimne.
 *
 * Neplatí to všude: kde jde o dnešek (co je právě teď rozpracované, kdy se co
 * naposledy stalo), zůstává {@link localPayrollPeriod}.
 */
export function previousPayrollPeriod(date = new Date()): string {
  return localPayrollPeriod(new Date(date.getFullYear(), date.getMonth() - 1, 1))
}

let knownStartPeriod: string | null = null

/** Začátek vedení mezd aktuální firmy; plní ho strážce mzdových stránek. */
export function setPayrollStartPeriod(period: string | null): void {
  knownStartPeriod = period
}

/**
 * Měsíc před začátkem vedení mezd se nenabízí: dialogy a panely na něm hlásily,
 * že není co zpracovat, přestože firma už má zaměstnance.
 */
export function payrollWorkingPeriod(date = new Date()): string {
  const previous = previousPayrollPeriod(date)

  return knownStartPeriod !== null && knownStartPeriod > previous ? knownStartPeriod : previous
}

/**
 * Období z URL, když je v ní platné; jinak zpracovávaný mzdový měsíc.
 *
 * Účetní se na mzdy dívá zpětně — v září zpracovává srpen. Stránka, která
 * zahodí období, ze kterého na ni uživatel přišel, a otevře se na dnešním
 * měsíci, ho tiše přepne do jiného období, než ve kterém pracuje; zadané
 * částky pak sedí na špatný měsíc.
 */
export function payrollQueryPeriod(
  query: Record<string, unknown>,
  fallback = payrollWorkingPeriod(),
): string {
  const raw = query.period
  const value = Array.isArray(raw) ? raw[0] : raw

  return typeof value === 'string' && /^\d{4}-(0[1-9]|1[0-2])$/.test(value)
    ? value
    : fallback
}

export function payrollImportFingerprint(source: PayrollImportFingerprintSource): string {
  return JSON.stringify([
    source.period,
    source.format,
    source.source_name,
    source.content_base64,
  ])
}

export function canApplyPayrollImport(
  preview: PayrollInputImportPreview | null,
  previewFingerprint: string | null,
  currentFingerprint: string,
): boolean {
  return preview !== null
    && preview.accepted_count > 0
    && previewFingerprint !== null
    && previewFingerprint === currentFingerprint
}

export function payrollImportIssues(
  preview: PayrollInputImportPreview | null,
): Array<PayrollInputImportIssue & { kind: 'error' | 'duplicate' }> {
  if (preview === null) return []
  return [
    ...preview.errors.map(issue => ({ ...issue, kind: 'error' as const })),
    ...preview.duplicates.map(issue => ({ ...issue, kind: 'duplicate' as const })),
  ].sort((left, right) => left.row_number - right.row_number)
}

/**
 * Vztahy, na které lze v daném měsíci zadat mzdový vstup.
 *
 * Archivovaný vztah a vztah, do kterého nikdo nenastoupil, se nenabízejí —
 * server je odmítne stejně (PayrollInputRepository::assertValidReferences).
 */
export const PAYROLL_INPUT_EXCLUDED_STATUSES = ['archived', 'no_show']

/**
 * Nabídka vztahů z JEDNOHO hromadného výpisu (`GET /payroll/time/context`).
 *
 * Dřív se stavěla ze seznamu osob a detailu KAŽDÉ z nich — jeden HTTP požadavek na
 * zaměstnance, a každý vracel celou historii vztahů (podmínky, checklist, timeline),
 * z níž stránka četla čtyři pole. Hromadný výpis to zvládne jedním dotazem a
 * archivované ani nenastoupivší vztahy vůbec nevrací; filtr statusů se tady přesto
 * opakuje, protože ten výpis primárně slouží absencím a jeho podmínka se může změnit
 * bez ohledu na to, co smí do mzdového vstupu.
 */
export function payrollEmploymentOptionsFromContext(
  employments: PayrollAbsenceEmployment[],
): PayrollEmploymentOption[] {
  return employments
    .map(employment => ({
      employee_id: employment.employee_id,
      employment_id: employment.id,
      full_name: employment.full_name,
      code: employment.code,
      relation_type: employment.relation_type,
      status: employment.status,
      start_date: employment.start_date ?? null,
      end_date: employment.end_date ?? null,
    }))
    .filter(option => !PAYROLL_INPUT_EXCLUDED_STATUSES.includes(option.status))
    // Řazení drží klient: české řazení podle jména se v collation serveru
    // a v `localeCompare` liší.
    .sort((left, right) =>
      left.full_name.localeCompare(right.full_name, 'cs')
      || left.code.localeCompare(right.code, 'cs'))
}

export function parsePayrollAmountToMinor(value: string): number | null {
  const normalized = value.trim().replace(/\s/g, '').replace(',', '.')
  const match = /^(-?)(\d+)(?:\.(\d{1,2}))?$/.exec(normalized)
  if (!match) return null
  const whole = Number(match[2])
  const fraction = Number((match[3] ?? '').padEnd(2, '0'))
  if (!Number.isSafeInteger(whole)) return null
  const minor = whole * 100 + fraction
  if (!Number.isSafeInteger(minor)) return null
  return match[1] === '-' ? -minor : minor
}

/**
 * Nezáporná částka z formulářového pole: `null` = prázdné pole, `NaN` = napsaný
 * text částkou není. Prázdno a chyba se nesmí slít, jinak se překlep uloží jako
 * „nevyplněno".
 */
export function parsePayrollAmountField(value: string | number | null | undefined): number | null {
  const text = String(value ?? '').trim()
  if (text === '') return null
  const minor = parsePayrollAmountToMinor(text)
  return minor === null || minor < 0 ? Number.NaN : minor
}

export function isInvalidPayrollAmount(value: string | number | null | undefined): boolean {
  return Number.isNaN(parsePayrollAmountField(value))
}

export function parsePayrollHoursToMilli(value: string): number | null {
  const normalized = value.replace(/\s/g, '').replace(',', '.')
  const match = /^(\d+)(?:\.(\d{1,3}))?$/.exec(normalized)
  if (!match) return null
  const whole = Number(match[1])
  const fraction = Number((match[2] ?? '').padEnd(3, '0'))
  if (!Number.isSafeInteger(whole)) return null
  const milli = whole * 1000 + fraction
  return Number.isSafeInteger(milli) ? milli : null
}

export function payrollMinorToInput(value: number | null): string {
  if (value === null) return ''
  const sign = value < 0 ? '-' : ''
  const absolute = Math.abs(value)
  return `${sign}${Math.floor(absolute / 100)},${String(absolute % 100).padStart(2, '0')}`
}

export function monthStart(period: string): string {
  return /^\d{4}-\d{2}$/.test(period) ? `${period}-01` : ''
}
