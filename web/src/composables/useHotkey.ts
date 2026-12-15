import { onBeforeUnmount, onMounted } from 'vue'
import { usePaneActivity } from '@/workspace/paneActivity'
import { shouldHandleShortcut } from '@/composables/useKeyboardShortcuts'

/**
 * Globální keyboard shortcuts.
 *  `ctrl` je primární platformní modifikátor: Ctrl na Windows/Linuxu,
 *  Cmd na macOS. combo: "ctrl+s" | "esc" | "/"
 *  handler dostane KeyboardEvent — může zavolat preventDefault.
 */
export function useHotkey(combo: string, handler: (e: KeyboardEvent) => void) {
  const paneActive = usePaneActivity()
  const parts = combo.toLowerCase().split('+').map(s => s.trim())
  const key = parts.pop() ?? ''
  const ctrl = parts.includes('ctrl') || parts.includes('cmd')
  const shift = parts.includes('shift')
  const alt = parts.includes('alt')

  function onKey(e: KeyboardEvent) {
    if (!paneActive.value) return
    if (e.key.toLowerCase() !== key) return
    // Escape, který už spotřebovalo horní okno (Modal, Drawer, nabídka), nezavírá to pod ním.
    if (key === 'escape' && e.defaultPrevented) return
    if (ctrl !== (e.ctrlKey || e.metaKey)) return
    if (shift !== e.shiftKey) return
    if (alt !== e.altKey) return
    // V poli zkratka nebere stisk, který píše znak (písmeno bez modifikátoru, Option+znak na Macu).
    if (!shouldHandleShortcut(e)) return
    handler(e)
  }

  onMounted(() => window.addEventListener('keydown', onKey))
  onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
}
