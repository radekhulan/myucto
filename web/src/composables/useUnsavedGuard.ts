import { computed, getCurrentInstance, inject, nextTick, onBeforeUnmount, onMounted, shallowRef, toValue, watch, type ComputedRef, type MaybeRefOrGetter } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate } from 'vue-router'
import { windowContextKey } from '@/workspace/windowContext'
import { registerUnsavedChanges } from '@/workspace/unsavedChanges'
import { confirmDiscardChanges } from '@/composables/useConfirmDialog'

/**
 * Zdroj rozepsané práce: buď přímo příznak (ref, getter), nebo stav formuláře.
 * U stavu se výchozí podoba zapamatuje při první interakci uživatele s hotovým
 * formulářem, takže doplnění výchozích hodnot po načtení změnu nevyvolá.
 */
export type UnsavedSource = MaybeRefOrGetter<boolean> | {
  state: () => unknown
  ready: () => boolean
}

export interface UnsavedGuard {
  /** Drží stránka neuložené změny? */
  isDirty: () => boolean
  /** Po uložení: současný stav je nový výchozí, odchod se už neptá. */
  markSaved: () => void
  /** Další odchod ze stránky projde bez dotazu (po smazání, po uložení s přesměrováním). */
  allowLeave: () => void
  /** Zeptá se jako při odchodu; `true` = pokračovat. */
  confirmLeave: () => Promise<boolean>
}

const INTERACTION_EVENTS = ['focusin', 'pointerdown', 'keydown', 'input', 'change', 'drop'] as const

function isStateSource(source: UnsavedSource): source is { state: () => unknown, ready: () => boolean } {
  return typeof source === 'object' && source !== null && 'state' in source && typeof source.state === 'function'
}

/**
 * Ochrana neuložené práce v editoru: dotaz při odchodu na jinou stránku, při zavření
 * nebo obnově karty prohlížeče a při zavření nebo obnově okna pracovní plochy.
 * Dotaz používá sdílený dialog aplikace (`confirmDiscardChanges`).
 */
export function useUnsavedGuard(source: UnsavedSource, options: { message?: () => string } = {}): UnsavedGuard {
  const context = inject(windowContextKey, null)
  let baseline: string | null = null
  let released = false

  const stateSource = isStateSource(source) ? source : null
  const snapshot = () => {
    try { return JSON.stringify(stateSource!.state()) ?? '' } catch { return '' }
  }

  function isDirty(): boolean {
    if (released) return false
    if (!stateSource) return toValue(source as MaybeRefOrGetter<boolean>) === true
    return baseline !== null && snapshot() !== baseline
  }

  function begin(): void {
    if (!stateSource || baseline !== null || released || !stateSource.ready()) return
    baseline = snapshot()
  }

  function markSaved(): void {
    released = false
    // Výchozí stav se vezme až při další interakci: odpověď serveru po uložení ho ještě mění.
    baseline = null
  }

  function allowLeave(): void {
    released = true
  }

  async function confirmLeave(): Promise<boolean> {
    if (!isDirty()) return true
    return await confirmDiscardChanges(options.message?.())
  }

  function onBeforeUnload(event: BeforeUnloadEvent): void {
    if (!isDirty()) return
    event.preventDefault()
    event.returnValue = ''
  }

  const unregister = registerUnsavedChanges(isDirty, context?.root ?? null)

  if (getCurrentInstance()) {
    // Komponenta bez routeru (vložené použití, testy s náhradou vue-router) route guard nemá,
    // evidence pro okna a beforeunload ji chrání dál.
    try {
      onBeforeRouteLeave(() => confirmLeave())
      // Stejná komponenta pro jiný záznam (edit/1 → edit/2) je jiná stránka; změna dotazu (záložka) ne.
      onBeforeRouteUpdate((to, from) => to.path === from.path || confirmLeave().then(confirmed => {
        if (confirmed) markSaved()
        return confirmed
      }))
    } catch { /* bez routeru */ }
    onMounted(() => {
      window.addEventListener('beforeunload', onBeforeUnload)
      if (stateSource) for (const type of INTERACTION_EVENTS) document.addEventListener(type, begin, true)
    })
    onBeforeUnmount(() => {
      unregister()
      window.removeEventListener('beforeunload', onBeforeUnload)
      for (const type of INTERACTION_EVENTS) document.removeEventListener(type, begin, true)
    })
  }

  return { isDirty, markSaved, allowLeave, confirmLeave }
}

/**
 * Příznak rozepsaného formuláře v dialogu (Modal/Drawer `dirty`): výchozí stav se zapamatuje,
 * jakmile je formulář připravený (načtený), a porovnává se s ním. Pro malé formuláře dialogů.
 */
export function useFormBaseline(state: () => unknown, ready: () => boolean = () => true): { dirty: ComputedRef<boolean>, reset: () => void } {
  const baseline = shallowRef<string | null>(null)
  const serialize = () => JSON.stringify(state()) ?? ''
  watch(ready, isReady => {
    if (!isReady) { baseline.value = null; return }
    void nextTick(() => { if (ready() && baseline.value === null) baseline.value = serialize() })
  }, { immediate: true })
  return {
    dirty: computed(() => baseline.value !== null && ready() && serialize() !== baseline.value),
    reset: () => { baseline.value = ready() ? serialize() : null },
  }
}
