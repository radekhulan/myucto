import { ref, watch } from 'vue'
import type { AdvanceRebuildFailure } from '@/api/taxReturn'

const PREFIX = 'myinvoice.tax.advance-rebuild.'

/**
 * Nepřepočtené roky záloh podle firmy a typu přiznání. Drží se i po obnovení stránky: server je vrátí jen jednou,
 * v odpovědi na změnu rozhodnutí. `scope` určuje firmu a typ.
 */
export function useAdvanceRebuildFailures(scope: () => string) {
  const failures = ref<AdvanceRebuildFailure[]>([])

  function read(key: string): AdvanceRebuildFailure[] {
    try {
      const stored: unknown = JSON.parse(sessionStorage.getItem(PREFIX + key) ?? '[]')
      return Array.isArray(stored) ? stored : []
    } catch { return [] }
  }
  function store(key: string, list: AdvanceRebuildFailure[]) {
    if (key === scope()) failures.value = list
    try {
      if (list.length) sessionStorage.setItem(PREFIX + key, JSON.stringify(list))
      else sessionStorage.removeItem(PREFIX + key)
    } catch { /* bez úložiště upozornění vydrží do zavření stránky */ }
  }
  watch(scope, key => { failures.value = read(key) }, { immediate: true })

  /** Výsledek přepočtu: přepočtené roky zmizí, nové neúspěchy přibudou. `key` je firma a typ, pro které akce začala. */
  function record(key: string, recalculated: number[] = [], failed: AdvanceRebuildFailure[] = []) {
    const settled = new Set([...recalculated, ...failed.map(item => item.year)])
    const current = key === scope() ? failures.value : read(key)
    store(key, [...current.filter(item => !settled.has(item.year)), ...failed].sort((a, b) => a.year - b.year))
  }
  return { failures, record }
}
