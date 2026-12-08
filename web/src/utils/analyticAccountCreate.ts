// Založení analytiky přímo z výběru účtu (pravidla a šablony).
//
// Rodičem může být jen aktivní syntetika z nabídky pole: pole už dostává osnovu
// zúženou podle svých pravidel (např. bez saldokontních, daňových a peněžních
// účtů), takže analytika pod povolenou syntetikou smí do pole také.

import type { ChartAccount } from '@/api/accounting'

/** Sloupec `chart_of_accounts.account_code` je varchar(10). */
export const ACCOUNT_CODE_MAX = 10

/** Aktivní syntetiky z nabídky pole seřazené podle kódu. */
export function analyticParents(accounts: readonly ChartAccount[]): ChartAccount[] {
  return accounts
    .filter(a => a.is_synthetic && a.is_active)
    .sort((a, b) => a.account_code.localeCompare(b.account_code))
}

/**
 * Další volné číslo analytiky pod syntetikou. Řada po desítkách (518.010, 518.020)
 * pokračuje po desítkách, jinak po jedné; šířka čísla se drží existujících analytik.
 * Bez analytik začíná na 010. Vrací jen část za tečkou.
 */
export function suggestAnalyticSuffix(parentCode: string, accounts: readonly ChartAccount[]): string {
  const prefix = `${parentCode}.`
  const taken = new Set(accounts.map(a => a.account_code.toUpperCase()))
  const suffixes = accounts
    .map(a => a.account_code)
    .filter(code => code.startsWith(prefix))
    .map(code => code.slice(prefix.length))
    .filter(suffix => /^\d+$/.test(suffix))
  const width = suffixes.length > 0 ? Math.max(...suffixes.map(s => s.length)) : 3
  const numbers = suffixes.map(Number)
  const step = numbers.every(n => n % 10 === 0) ? 10 : 1
  const free = (n: number) => String(n).length <= width && !taken.has(`${prefix}${String(n).padStart(width, '0')}`.toUpperCase())
  // Za nejvyšším číslem; když už se do šířky nevejde (518.990 nedaňová), první volné místo
  // za některou z existujících analytik (518.100 → 518.110).
  const bases = numbers.length > 0 ? [Math.max(...numbers), ...[...numbers].sort((a, b) => a - b)] : [0]
  const next = bases.map(n => n + step).find(free)
  if (next === undefined) return ''
  const suffix = String(next).padStart(width, '0')
  return prefix.length + suffix.length > ACCOUNT_CODE_MAX ? '' : suffix
}

export interface AnalyticPrefill {
  parentCode: string
  /** Část čísla za tečkou; prázdná = navrhne se další volné číslo. */
  suffix: string
  name: string
}

/**
 * Předvyplnění dialogu z hledaného textu. Číslo (518, 518.0, 518.015) určí syntetiku
 * a případně i číslo analytiky, text bez čísla je název nového účtu. Jinak se vezme
 * syntetika navržená polem (např. podle druhu nákladu) a název z kontextu pole.
 */
export function prefillAnalytic(
  query: string,
  parents: readonly ChartAccount[],
  preferredParent?: string | null,
  fallbackName?: string | null,
): AnalyticPrefill {
  const text = query.trim()
  const codes = parents.map(p => p.account_code)
  const fallbackParent = preferredParent && codes.includes(preferredParent) ? preferredParent : codes[0] ?? ''
  const name = (fallbackName ?? '').trim()
  if (/^\d[0-9A-Za-z.]*$/.test(text)) {
    const parent = [...codes]
      .sort((a, b) => b.length - a.length)
      .find(code => text === code || text.startsWith(`${code}.`) || (/^\d+$/.test(text) && text.startsWith(code)))
    if (parent) {
      const suffix = text.slice(parent.length).replace(/^\./, '')
      // Rozepsané číslo (518.0) je ještě hledání, celé číslo analytiky (518.015) už návrh.
      return { parentCode: parent, suffix: /^[0-9A-Za-z]{3,}$/.test(suffix) ? suffix : '', name }
    }
    return { parentCode: fallbackParent, suffix: '', name }
  }
  return { parentCode: fallbackParent, suffix: '', name: text || name }
}
