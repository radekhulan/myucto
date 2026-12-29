import { getCurrentInstance, nextTick, onBeforeUnmount, onMounted, onUnmounted, type ComputedRef, type Ref } from 'vue'
import { isTopModal } from './modalStack'

const TABBABLE = [
  'a[href]', 'button:not(:disabled)', 'input:not(:disabled):not([type="hidden"])', 'select:not(:disabled)',
  'textarea:not(:disabled)', 'summary', 'iframe', '[contenteditable="true"]', '[tabindex]',
].join(',')

function isVisible(el: HTMLElement): boolean {
  if (el.closest('[hidden], [inert]')) return false
  // jsdom `checkVisibility` nemá; v prohlížeči vynechá i prvky schované přes v-show a třídy.
  return typeof el.checkVisibility !== 'function' || el.checkVisibility()
}

function tabbables(root: HTMLElement): HTMLElement[] {
  const found = Array.from(root.querySelectorAll<HTMLElement>(TABBABLE))
    .filter(el => el.tabIndex >= 0 && isVisible(el))
  // Ze skupiny přepínačů se Tabem prochází jen vybraný.
  const checked = new Set(found
    .filter((el): el is HTMLInputElement => el instanceof HTMLInputElement && el.type === 'radio' && el.checked)
    .map(el => el.name))
  return found.filter(el => !(el instanceof HTMLInputElement && el.type === 'radio' && !el.checked && checked.has(el.name)))
}

function focusIsNowhere(): boolean {
  return document.activeElement === null || document.activeElement === document.body
}

/**
 * Fokus otevřeného okna (Modal a Drawer): po otevření dovnitř, Tab dokola uvnitř, po zavření zpět.
 *
 * Po otevření se zaostří samo okno, ne první pole: výběry se fokusem rozbalují. Fokus, který si už
 * vzal obsah, ani `autofocus` se nepřebíjí. Tab hlídá jen nejvrchnější okno svého panelu a jen fokus,
 * který je uvnitř nebo nikde: vedlejší náhled dokladu, druhý panel i překryvné nabídky zůstanou použitelné.
 */
export function useDialogFocus(root: Ref<HTMLElement | null>, stackId: symbol, active: ComputedRef<boolean>): void {
  const opener = document.activeElement instanceof HTMLElement ? document.activeElement : null
  let returnFocus = false

  function onTab(event: KeyboardEvent): void {
    const el = root.value
    if (event.key !== 'Tab' || event.defaultPrevented || !el || !active.value || !isTopModal(stackId)) return
    const current = document.activeElement
    const inside = current !== null && el.contains(current)
    if (!inside && !focusIsNowhere()) return
    const items = tabbables(el)
    const first = items[0], last = items[items.length - 1]
    if (!first || !last) {
      event.preventDefault()
      el.focus({ preventScroll: true })
      return
    }
    const atEdge = !inside || current === el || current === (event.shiftKey ? first : last)
    if (!atEdge) return
    event.preventDefault()
    ;(event.shiftKey ? last : first).focus()
  }

  onMounted(async () => {
    document.addEventListener('keydown', onTab)
    await nextTick()
    const el = root.value
    if (!el || !active.value || !isTopModal(stackId) || el.contains(document.activeElement)) return
    const wanted = el.querySelector<HTMLElement>('[autofocus]')
    ;(wanted && isVisible(wanted) ? wanted : el).focus({ preventScroll: true })
  })
  onBeforeUnmount(() => {
    document.removeEventListener('keydown', onTab)
    returnFocus = active.value && (focusIsNowhere() || root.value?.contains(document.activeElement) === true)
  })
  onUnmounted(async () => {
    if (!returnFocus) return
    await nextTick()
    // Rozbalovací výběr se fokusem otevírá: po založení záznamu z něj by nabídka znovu vyskočila.
    if (!opener?.isConnected || !focusIsNowhere() || opener.getAttribute('role') === 'combobox') return
    opener.focus({ preventScroll: true })
  })
}

/** Popisek křížku. Okno se vykresluje i mimo aplikaci s překlady, proto ne `useI18n`, který by tam vyhodil chybu. */
export function useCloseLabel(): () => string {
  const translate = getCurrentInstance()?.appContext.config.globalProperties.$t as ((key: string) => string) | undefined
  return () => translate?.('common.close') ?? 'common.close'
}
