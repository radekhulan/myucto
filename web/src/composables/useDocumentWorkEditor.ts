import { inject, onBeforeUnmount, watch, type InjectionKey } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import { useUnsavedGuard, type UnsavedGuard } from '@/composables/useUnsavedGuard'

interface DocumentWorkEditor {
  dirty: () => boolean
  busy: () => boolean
  ready: () => boolean
  beginEdit: () => void
  save: (() => void) | null
}

export interface DocumentWorkEditorHost {
  attach: (editor: DocumentWorkEditor) => () => void
  afterSave: (id: number, andNew: boolean) => void
}

export const documentWorkEditorKey: InjectionKey<DocumentWorkEditorHost> = Symbol('document-work-editor')
export const documentWorkLinks = new WeakMap<Element, (to: RouteLocationRaw) => void>()

export function useDocumentWorkEditor(options: {
  ready: () => boolean
  state: () => unknown
  busy: () => boolean
  saveAndNew?: () => Promise<void>
  /** Mimo pracovní zobrazení hlídat neuložené změny (výchozí). */
  standaloneGuard?: boolean
}) {
  const host = inject(documentWorkEditorKey, null)
  let baseline: string | null = null
  let savingFromHost = false
  const snapshot = () => JSON.stringify(options.state())

  if (host) {
    const detach = host.attach({
      dirty: () => baseline !== null && baseline !== snapshot(),
      busy: options.busy,
      ready: options.ready,
      beginEdit: () => {
        if (baseline === null && options.ready()) baseline = snapshot()
      },
      save: options.saveAndNew ? () => {
        if (!options.ready() || options.busy() || savingFromHost) return
        savingFromHost = true
        Promise.resolve(options.saveAndNew?.()).finally(() => { savingFromHost = false })
      } : null,
    })
    onBeforeUnmount(detach)
    watch(options.ready, ready => { if (!ready) baseline = null })
  }
  // Samostatně otevřený editor chrání rozepsanou práci sám; v pracovním zobrazení to dělá hostitel.
  const guard: UnsavedGuard | null = host || options.standaloneGuard === false ? null : useUnsavedGuard({ state: options.state, ready: options.ready })

  return {
    get active() { return host !== null },
    /** Další odchod (po smazání, po uložení mimo `saved`) se už neptá na neuložené změny. */
    allowLeave(): void { guard?.allowLeave() },
    /** Uložený stav bez přechodu na detail (koncept uložený, zaúčtování selhalo). */
    markSaved(): void {
      guard?.markSaved()
      baseline = null
    },
    saved(id: number, allowNew = true): boolean {
      guard?.markSaved()
      if (!host) return false
      baseline = null
      host.afterSave(id, savingFromHost && allowNew)
      return savingFromHost && allowNew
    },
  }
}
