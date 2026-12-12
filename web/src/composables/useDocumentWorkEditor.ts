import { inject, onBeforeUnmount, watch, type InjectionKey } from 'vue'
import type { RouteLocationRaw } from 'vue-router'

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

  return {
    get active() { return host !== null },
    saved(id: number, allowNew = true): boolean {
      if (!host) return false
      baseline = null
      host.afterSave(id, savingFromHost && allowNew)
      return savingFromHost && allowNew
    },
  }
}
