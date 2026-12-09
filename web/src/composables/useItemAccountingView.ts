import { watch, type Ref } from 'vue'
import { useDisplayDefault } from '@/composables/useDisplayPrefs'

export function useItemAccountingView<T extends object>(
  items: () => T[],
  open: Set<T>,
  eligible: (item: T) => boolean = () => true,
): { accountingView: Ref<boolean>, toggleAccountingView: () => void } {
  const accountingView = useDisplayDefault('posting_open')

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
    toggleAccountingView: () => { accountingView.value = !accountingView.value },
  }
}
