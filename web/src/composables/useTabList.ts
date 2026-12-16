import { nextTick, useId } from 'vue'

/**
 * Přístupné záložky (vzor MembershipWorkspace, GroupStats, plochy J6): záložka odkazuje na svůj panel (`aria-controls`),
 * panel na záložku (`aria-labelledby`), do seznamu se vstupuje jen aktivní záložkou (roving `tabindex`) a šipky
 * vlevo/vpravo, Home a End přepnou a zaměří sousední, první a poslední záložku. Id jsou unikátní i při více panelech
 * stránky otevřených najednou.
 */
export function useTabList<T extends string>(name: string, tabs: () => readonly T[], active: () => T, select: (tab: T) => void) {
  const prefix = `${useId()}-${name}`
  const tabId = (tab: T) => `${prefix}-tab-${tab}`
  const panelId = (tab: T) => `${prefix}-panel-${tab}`

  function tab(key: T) {
    const selected = active() === key
    return { id: tabId(key), role: 'tab', 'aria-selected': selected, 'aria-controls': panelId(key), tabindex: selected ? 0 : -1 }
  }
  function panel(key: T) {
    return { id: panelId(key), role: 'tabpanel', 'aria-labelledby': tabId(key) }
  }
  function onKeydown(event: KeyboardEvent) {
    const list = tabs()
    const index = list.indexOf(active())
    const target = event.key === 'ArrowRight' ? list[(index + 1) % list.length]
      : event.key === 'ArrowLeft' ? list[(index + list.length - 1) % list.length]
        : event.key === 'Home' ? list[0]
          : event.key === 'End' ? list[list.length - 1] : undefined
    if (target === undefined) return
    event.preventDefault()
    const host = (event.currentTarget as HTMLElement | null)?.closest('[role="tablist"]')
    select(target)
    void nextTick(() => host?.querySelector<HTMLElement>(`[id="${tabId(target)}"]`)?.focus())
  }
  return { tab, panel, onKeydown }
}
