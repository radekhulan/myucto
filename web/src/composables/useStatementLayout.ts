import { computed } from 'vue'
import { useTablePrefs } from '@/composables/useTablePrefs'

export type StatementLayout = 'side' | 'stack'

/**
 * Rozložení výkazů po účtech: strany vedle sebe, nebo pod sebou. Pamatuje se v preferencích
 * uživatele stejně jako ostatní volby výkazů a sdílí ho rozvaha i výsledovka; řídí se jím i PDF.
 */
export function useStatementLayout() {
  const prefs = useTablePrefs('financial_statements', [])
  const layout = computed<StatementLayout>({
    get: () => (prefs.option<unknown>('statement_layout', 'side') === 'stack' ? 'stack' : 'side'),
    set: value => prefs.setOption('statement_layout', value),
  })
  return { layout }
}
