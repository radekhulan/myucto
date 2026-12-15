import { computed, shallowRef } from 'vue'
import { i18n } from '@/i18n'
import type { ActionVariant } from '@/components/ui/buttonStyles'

export interface ConfirmDialogRequest {
  title: string
  message: string
  confirmLabel: string
  cancelLabel?: string
  variant?: ActionVariant
}

interface PendingConfirm extends ConfirmDialogRequest {
  id: number
  resolve: (confirmed: boolean) => void
}

/**
 * Potvrzení ve stylu aplikace volané z kódu (správce oken, route guard), kde nejde
 * vykreslit ConfirmDialog přes v-if. Dialog vykresluje ConfirmDialogHost (App.vue
 * a každé okno pracovní plochy). Žádosti se řadí, dialog je vždy jen jeden.
 */
const queue = shallowRef<PendingConfirm[]>([])
let hosts = 0
let sequence = 0

export const currentConfirm = computed(() => queue.value[0] ?? null)

export function registerConfirmHost(): () => void {
  hosts++
  let registered = true
  return () => {
    if (!registered) return
    registered = false
    hosts--
  }
}

export function settleConfirm(confirmed: boolean): void {
  const [current, ...rest] = queue.value
  if (!current) return
  queue.value = rest
  current.resolve(confirmed)
}

export function confirmDialog(request: ConfirmDialogRequest): Promise<boolean> {
  // Bez vykresleného hostitele (test, stránka mimo aplikaci) zbývá nativní potvrzení.
  if (hosts <= 0) return Promise.resolve(window.confirm(request.message))
  return new Promise(resolve => {
    queue.value = [...queue.value, { ...request, id: ++sequence, resolve }]
  })
}

function translate(key: string, values?: Record<string, unknown>): string {
  return values ? i18n.global.t(key, values) : i18n.global.t(key)
}

/** Sdílené potvrzení zahození neuložených změn. */
export function confirmDiscardChanges(message?: string): Promise<boolean> {
  return confirmDialog({
    title: translate('common.unsaved.title'),
    message: message ?? translate('common.unsaved.message'),
    confirmLabel: translate('common.unsaved.discard'),
    cancelLabel: translate('common.unsaved.keep'),
    variant: 'danger',
  })
}

export function useConfirmDialog() {
  return { confirm: confirmDialog, confirmDiscardChanges }
}

/** Potvrzení zavření nebo obnovy oken pracovní plochy s neuloženými změnami; `true` = zahodit. */
export function confirmUnsavedWindows(titles: string[], action: 'close' | 'reload'): Promise<boolean> {
  const message = titles.length > 1
    ? translate('common.unsaved.close_many_message', { titles: titles.join(', ') })
    : translate(action === 'reload' ? 'common.unsaved.reload_message' : 'common.unsaved.close_message', { title: titles[0] ?? '' })
  return confirmDiscardChanges(message)
}
