import { isEditableShortcutTarget, shortcutFromEvent, shortcutTypesCharacter } from '@/composables/useKeyboardShortcuts'
import { isApplePlatform } from '@/utils/clientPlatform'
import { paneCountFromShortcut, panelIndexFromShortcut } from './panelShortcuts'

export interface FrameShortcutContext {
  /** Všechny kombinace, které obsluhuje hlavní stránka. */
  globalShortcuts: ReadonlySet<string>
  /** Podmnožina, která platí i s kurzorem v poli (hledání, přepínání oken). */
  editableShortcuts: ReadonlySet<string>
  apple?: boolean
}

/**
 * Rozhodne, zda okno stisk spolkne a pošle hlavní stránce. V poli smí zkratka
 * vzít stisk jen tehdy, když ji hostitel výslovně povolil, jinak by zablokovala
 * psaní (Option+2 = @ na české klávesnici Macu).
 */
export function frameShouldCaptureShortcut(event: KeyboardEvent, context: FrameShortcutContext): boolean {
  const apple = context.apple ?? isApplePlatform()
  const editable = isEditableShortcutTarget(event.target)
  if (editable && shortcutTypesCharacter(event, apple)) return false
  const shortcut = shortcutFromEvent(event)
  if (!shortcut) return false
  if (panelIndexFromShortcut(event, apple) !== null || paneCountFromShortcut(event) !== null) return true
  if (shortcut === 'ctrl+k') return true
  if (!context.globalShortcuts.has(shortcut)) return false
  return !editable || context.editableShortcuts.has(shortcut)
}
