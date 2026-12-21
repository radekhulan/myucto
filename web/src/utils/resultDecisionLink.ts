import type { RouteLocationRaw } from 'vue-router'

/** Výsledek minulého roku je na 931: rozvahu 504, a tím ani přiznání, nejde sestavit. */
export const PENDING_RESULT_CODE = 'statement_result_pending_approval_unresolved'

/** Uzávěrka období s rovnou otevřenou kartou Rozhodnutí o výsledku hospodaření (PeriodClosing čte `decision`). */
export function resultDecisionLink(periodId: number): RouteLocationRaw {
  return { name: 'accounting-period-closing', params: { id: String(periodId) }, query: { decision: '1' } }
}
