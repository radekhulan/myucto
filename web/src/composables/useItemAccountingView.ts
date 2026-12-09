import { computed, watch, type Ref } from 'vue'
import { useDisplayDefault } from '@/composables/useDisplayPrefs'
import { useAuthStore } from '@/stores/auth'

/**
 * Účetní pohled (účet, druh, předkontace a časové rozlišení položek) je jen pro toho, kdo smí
 * zapisovat do účetnictví. Ostatní vidí vždy jednoduchý pohled a přepínač se jim nenabízí.
 */
export function canUseAccountingView(): boolean {
  const auth = useAuthStore()
  return !auth.isClientRole && (auth.canWrite('accounting') || auth.canWrite('accounting.journal.write')
    || auth.canWrite('accounting.journal.post'))
}

export function useItemAccountingView<T extends object>(
  items: () => T[],
  open: Set<T>,
  eligible: (item: T) => boolean = () => true,
): { accountingView: Ref<boolean>, accountingViewAllowed: Ref<boolean>, toggleAccountingView: () => void } {
  const preference = useDisplayDefault('posting_open')
  const accountingViewAllowed = computed(() => canUseAccountingView())
  const accountingView = computed<boolean>({
    get: () => accountingViewAllowed.value && preference.value,
    set: (on) => { preference.value = on },
  })

  function expand(list: T[]) {
    for (const it of list) if (eligible(it)) open.add(it)
  }

  if (accountingView.value) expand(items())

  watch(accountingView, (on) => {
    if (on) expand(items())
    else open.clear()
  })

  watch(() => items().slice(), (next, prev) => {
    if (!accountingView.value) return
    const known = new Set(prev)
    expand(next.filter(it => !known.has(it)))
  })

  return {
    accountingView,
    accountingViewAllowed,
    toggleAccountingView: () => {
      if (accountingViewAllowed.value) accountingView.value = !accountingView.value
    },
  }
}
