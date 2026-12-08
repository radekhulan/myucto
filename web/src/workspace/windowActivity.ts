import { computed, getCurrentInstance, inject, ref, type ComputedRef } from 'vue'
import { windowContextKey } from './windowContext'

/**
 * Aktivita okna pracovní plochy pro kód mimo komponenty (store, moduly).
 *
 * Okno v iframe ji nastavuje podle zprávy shellu. Zaparkované okno ani okno
 * v neaktivním panelu nemá pollovat: stránka je pro prohlížeč pořád „visible",
 * takže `document.visibilityState` samo nestačí.
 */
export const windowActive = ref(true)

export function setWindowActive(active: boolean): void {
  if (windowActive.value !== active) windowActive.value = active
}

/** Aktivita okna v komponentě: okno v iframe i vložené okno se samostatným kontextem. */
export function useWindowActive(): ComputedRef<boolean> {
  const context = getCurrentInstance() ? inject(windowContextKey, null) : null
  return computed(() => windowActive.value && (context ? context.active.value : true))
}
