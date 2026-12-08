import { computed, getCurrentInstance, inject, ref, type ComputedRef } from 'vue'
import { windowContextKey } from './windowContext'

/**
 * Viditelnost okna pracovní plochy pro kód mimo komponenty (store, moduly).
 *
 * Okno v iframe ji nastavuje podle panelu, který mu shell posílá protokolem
 * rámců. Okno vidět v některém panelu, i neaktivním při rozdělené obrazovce,
 * dál polluje. Skrytá záložka (okno bez panelu) ne: stránka je pro prohlížeč
 * pořád „visible", takže `document.visibilityState` samo nestačí.
 */
export const windowVisible = ref(true)

export function setWindowVisible(visible: boolean): void {
  if (windowVisible.value !== visible) windowVisible.value = visible
}

/** Viditelnost okna v komponentě: okno v iframe i vložené okno se samostatným kontextem. */
export function useWindowVisible(): ComputedRef<boolean> {
  const context = getCurrentInstance() ? inject(windowContextKey, null) : null
  return computed(() => windowVisible.value && (context ? (context.visible ?? context.active).value : true))
}
