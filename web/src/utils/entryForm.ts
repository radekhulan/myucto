import type { EntryForm, EntryFormHistoryRow } from '@/api/accounting'
import { postingPeriodErrorKey } from '@/api/errors'

/**
 * Forma účetního zápisu firmy k datu: řádek historie s nejvyšším `valid_from <= date`,
 * bez řádku `composite`. Stejné pravidlo jako EntryFormService::formAt na serveru
 * (rozhoduje datum zápisu, ne datum pořízení).
 */
export function entryFormAt(history: EntryFormHistoryRow[], date: string): EntryForm {
  let form: EntryForm = 'composite'
  let from = ''
  for (const row of history) {
    if (row.valid_from <= date && row.valid_from >= from) {
      form = row.entry_form
      from = row.valid_from
    }
  }
  return form
}

/** Má firma kdy koli jednoduchou formu (pak se mají ukazovat prvky dvojic)? */
export function hasAnySingle(history: EntryFormHistoryRow[]): boolean {
  return history.some(row => row.entry_form === 'single')
}

/** Kódy chyb jednoduchého zápisu a změny formy, které UI překládá (accounting.error.*). */
export const PAIR_ERROR_CODES = [
  'pair_missing_debit_account',
  'pair_missing_credit_account',
  'pair_same_account',
  'automatic_pairing_failed',
  'pair_amount_not_positive',
  'pair_unbalanced',
  'pair_incomplete',
  'pair_numbering',
  'pair_text_mismatch',
  'pair_in_composite_form',
  'single_unpaired',
  'pairing_required',
  'entry_form_requires_double_entry',
  'entry_form_unsupported_module',
  'entry_form_period_not_open',
  'entry_form_date_locked',
  'entry_form_newer_change_exists',
  'entry_form_unchanged',
  'invalid_entry_form_date',
  'not_implemented',
  'payroll_reversal_forbidden',
  'pair_not_found',
  'pair_already_reversed',
  'pair_renumber_blocked',
  'pair_unchanged',
  'conversion_in_progress',
  'accounting_not_double_entry',
] as const

export interface ApiErrorInfo {
  code: string
  message: string
  /** Číslo dvojice (1..n), na kterou chyba ukazuje (`error.pair_no`), jinak null. */
  pairNo: number | null
}

/**
 * Rozbalí chybu z axiosu: kód, text serveru a číslo dvojice. Server slévá kontext výjimky
 * přímo do objektu `error` (`error.pair_no`), pro jistotu se čte i vnořené `context`/`data`.
 */
export function apiErrorInfo(e: unknown): ApiErrorInfo {
  const err = (e as { response?: { data?: { error?: Record<string, unknown> } } })?.response?.data?.error
  const nested = [err?.context, err?.data].find(v => v && typeof v === 'object') as Record<string, unknown> | undefined
  const raw = err?.pair_no ?? nested?.pair_no
  const pairNo = typeof raw === 'number' && Number.isInteger(raw) && raw > 0 ? raw : null
  return {
    code: typeof err?.code === 'string' ? err.code : '',
    message: typeof err?.message === 'string' ? err.message : '',
    pairNo,
  }
}

/**
 * Srozumitelná věta pro chybu API: překlad `accounting.error.<kód>` pro kódy dvojic
 * a změny formy (u dvojice s číslem dvojice), jinak text serveru, jinak obecná chyba.
 * `allCodes` překládá i ostatní kódy `accounting.error.*` (ruční zápis to dělal vždy).
 */
export function apiErrorText(
  e: unknown,
  t: (key: string, params?: Record<string, unknown>) => string,
  allCodes = false,
): string {
  const info = apiErrorInfo(e)
  const known = (PAIR_ERROR_CODES as readonly string[]).includes(info.code)
  if (info.code && (known || allCodes)) {
    const key = postingPeriodErrorKey(info.code) ?? `accounting.error.${info.code}`
    const localized = t(key)
    if (localized && localized !== key) {
      return info.pairNo !== null && info.code.startsWith('pair_')
        ? `${t('accounting.pairs.pair_label', { n: info.pairNo })}: ${localized}`
        : localized
    }
  }
  return info.message || t('common.error')
}

/** Řádek složeného zápisu, ze kterého se skládají dvojice (a naopak). */
export interface PairableLine {
  account_code: string
  side: 'debit' | 'credit'
  amount: number | null
  is_red_storno?: boolean
}

/** Dvojice MD/Dal bez dalších údajů, jak ji skládá {@link linesToPairs}. */
export interface PairDraft {
  debit_account_code: string
  credit_account_code: string
  amount: number
  is_red_storno?: boolean
}

const cents = (v: number | null | undefined): number => Math.round(Number(v || 0) * 100)

type ExplicitPairLine = PairableLine & { pair_no?: number | null; line_text?: string | null }

export function explicitPairProblem(lines: readonly ExplicitPairLine[]): { code: string; pairNo?: number } | null {
  if (!lines.length) return { code: 'pair_incomplete' }
  const grouped = new Map<number, ExplicitPairLine[]>()
  for (const line of lines) {
    const pairNo = Number(line.pair_no ?? 0)
    if (!pairNo) return { code: 'pair_incomplete' }
    if (!Number.isInteger(pairNo) || pairNo < 1 || pairNo > 65535) return { code: 'pair_numbering' }
    const rows = grouped.get(pairNo) ?? []
    rows.push(line)
    grouped.set(pairNo, rows)
  }
  for (let pairNo = 1; pairNo <= grouped.size; pairNo++) {
    const pair = grouped.get(pairNo)
    if (!pair) return { code: 'pair_numbering' }
    if (pair.length !== 2) return { code: 'pair_incomplete', pairNo }
    const [a, b] = pair
    if (a.side === b.side || cents(a.amount) !== cents(b.amount) || !!a.is_red_storno !== !!b.is_red_storno) {
      return { code: 'pair_unbalanced', pairNo }
    }
    if (cents(a.amount) <= 0) return { code: 'pair_amount_not_positive', pairNo }
    if (a.account_code.trim() && a.account_code.trim() === b.account_code.trim()) return { code: 'pair_same_account', pairNo }
    if (a.line_text?.trim() && b.line_text?.trim() && a.line_text.trim() !== b.line_text.trim()) {
      return { code: 'pair_text_mismatch', pairNo }
    }
  }
  return null
}

/**
 * Převede řádky složeného zápisu na dvojice tam, kde je párování jednoznačné:
 * jedna strana má jediný řádek (1 : N), nebo si částky odpovídají jedna ku jedné.
 * Jinak vrací null a uživatel dvojice zadá sám (server M : N nepáruje).
 */
export function linesToPairs(lines: PairableLine[]): PairDraft[] | null {
  return matchPairLines(lines)?.map(({ debit, credit, amount, is_red_storno }) => ({
    debit_account_code: debit.account_code,
    credit_account_code: credit.account_code,
    amount,
    ...(is_red_storno ? { is_red_storno: true } : {}),
  })) ?? null
}

type MatchedPair<T> = { debit: T; credit: T; amount: number; is_red_storno: boolean }

export function matchPairLines<T extends PairableLine>(lines: T[]): MatchedPair<T>[] | null {
  if (lines.length === 0) return null
  const red = !!lines[0].is_red_storno
  if (lines.some(l => !!l.is_red_storno !== red)) return null
  const debits = lines.filter(l => l.side === 'debit')
  const credits = lines.filter(l => l.side === 'credit')
  if (debits.length === 0 || credits.length === 0) return null
  const sum = (ls: T[]) => ls.reduce((s, l) => s + cents(l.amount), 0)
  if (sum(debits) !== sum(credits)) return null
  const make = (debit: T, credit: T, amount: number): MatchedPair<T> =>
    ({ debit, credit, amount, is_red_storno: red })
  if (debits.length === 1) return credits.map(c => make(debits[0], c, Number(c.amount)))
  if (credits.length === 1) return debits.map(d => make(d, credits[0], Number(d.amount)))
  const creditByAmount = new Map(credits.map(c => [cents(c.amount), c]))
  if (creditByAmount.size !== credits.length || debits.length !== credits.length) return null
  const matches: MatchedPair<T>[] = []
  for (const debit of debits) {
    const key = cents(debit.amount)
    const credit = creditByAmount.get(key)
    if (!credit) return null
    matches.push(make(debit, credit, Number(debit.amount)))
    creditByAmount.delete(key)
  }
  return matches
}

/** Dvojice zpět na řádky složeného zápisu (MD, pak Dal). */
export function pairsToLines(pairs: PairDraft[]): PairableLine[] {
  return pairs.flatMap(p => [
    { account_code: p.debit_account_code, side: 'debit' as const, amount: p.amount, is_red_storno: !!p.is_red_storno },
    { account_code: p.credit_account_code, side: 'credit' as const, amount: p.amount, is_red_storno: !!p.is_red_storno },
  ])
}
