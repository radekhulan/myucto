import { computed, shallowRef } from 'vue'
import type { ActionVariant } from '@/components/ui/buttonStyles'

export interface ConfirmDialogRequest {
  title: string
  message: string
  confirmLabel: string
  cancelLabel?: string
  variant?: ActionVariant
}

export interface PromptDialogRequest extends ConfirmDialogRequest {
  inputLabel: string
  inputValue?: string
  maxLength?: number
}

interface PendingConfirm extends ConfirmDialogRequest {
  id: number
  input?: { label: string; value: string; maxLength?: number }
  resolve: (confirmed: boolean, text: string) => void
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

export function settleConfirm(confirmed: boolean, text = ''): void {
  const [current, ...rest] = queue.value
  if (!current) return
  queue.value = rest
  current.resolve(confirmed, text)
}

export function confirmDialog(request: ConfirmDialogRequest): Promise<boolean> {
  // Bez vykresleného hostitele (test, stránka mimo aplikaci) zbývá nativní potvrzení.
  if (hosts <= 0) return Promise.resolve(window.confirm(request.message))
  return new Promise(resolve => {
    queue.value = [...queue.value, { ...request, id: ++sequence, resolve }]
  })
}

/** Potvrzení s povinným textem (důvod, poznámka). Vrací oříznutý text, při zrušení `null`. */
export function promptDialog({ inputLabel, inputValue = '', maxLength, ...request }: PromptDialogRequest): Promise<string | null> {
  const result = (text: string | null) => text?.trim() || null
  if (hosts <= 0) return Promise.resolve(result(window.prompt(request.message, inputValue)))
  return new Promise(resolve => {
    queue.value = [...queue.value, {
      ...request,
      id: ++sequence,
      input: { label: inputLabel, value: inputValue, maxLength },
      resolve: (confirmed, text) => resolve(confirmed ? result(text) : null),
    }]
  })
}

/** Překlady až při potřebě: statický import `@/i18n` by stáhl celé vue-i18n do každého editoru i jeho testů. */
async function translate(key: string, values?: Record<string, unknown>): Promise<string> {
  const { i18n } = await import('@/i18n')
  return values ? i18n.global.t(key, values) : i18n.global.t(key)
}

/** Sdílené potvrzení zahození neuložených změn. */
export async function confirmDiscardChanges(message?: string): Promise<boolean> {
  return await confirmDialog({
    title: await translate('common.unsaved.title'),
    message: message ?? await translate('common.unsaved.message'),
    confirmLabel: await translate('common.unsaved.discard'),
    cancelLabel: await translate('common.unsaved.keep'),
    variant: 'danger',
  })
}

export function useConfirmDialog() {
  return { confirm: confirmDialog, prompt: promptDialog, confirmDiscardChanges }
}

/** Potvrzení zavření nebo obnovy oken pracovní plochy s neuloženými změnami; `true` = zahodit. */
export async function confirmUnsavedWindows(titles: string[], action: 'close' | 'reload'): Promise<boolean> {
  const message = titles.length > 1
    ? await translate('common.unsaved.close_many_message', { titles: titles.join(', ') })
    : await translate(action === 'reload' ? 'common.unsaved.reload_message' : 'common.unsaved.close_message', { title: titles[0] ?? '' })
  return confirmDiscardChanges(message)
}
