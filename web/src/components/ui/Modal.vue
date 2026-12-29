<script setup lang="ts">
import { computed, inject, onMounted, onBeforeUnmount, ref, useId, watch } from 'vue'
import { usePaneActivity, usePaneId } from '@/workspace/paneActivity'
import { lockBodyScroll, unlockBodyScroll } from '@/utils/bodyScrollLock'
import WorkspaceTeleport from '@/components/workspace/WorkspaceTeleport.vue'
import { closesOnEscape, pushModal, removeModal } from './modalStack'
import { useCloseLabel, useDialogFocus } from './dialogFocus'
import { provideModalFooter } from './modalFooter'
import { confirmDiscardChanges } from '@/composables/useConfirmDialog'
import { registerUnsavedChanges } from '@/workspace/unsavedChanges'
import { windowContextKey } from '@/workspace/windowContext'

/**
 * Generic modal — backdrop, ESC close, click-outside close, sticky header/footer.
 * Tělo se scrolluje, hlavička a volitelná patička zůstávají. Šířka přes
 * `widthClass` (Tailwind utility).
 */
const props = withDefaults(defineProps<{
  title: string
  widthClass?: string
  /** Rozepsaný formulář: zavření křížkem, Escapem a podkladem se nejdřív zeptá. */
  dirty?: boolean
}>(), {
  widthClass: 'max-w-3xl',
  dirty: false,
})

const emit = defineEmits<{
  (e: 'close'): void
}>()
const paneActive = usePaneActivity()
/** Čtečka obrazovky ohlásí dialog jeho nadpisem (aria-labelledby). */
const titleId = useId()
const paneId = usePaneId()
let scrollLocked = false
/** Pořadí otevřených oken: Escape zavírá jen to nejvrchnější (okno kontaktu nad oknem člena). */
const stackId = Symbol('modal')
/** Patička i pro tlačítka formuláře uvnitř okna (DialogActions), nejen pro slot #footer. */
const footer = provideModalFooter()
// Zařazení do pořadí oken už při vytvoření: setup rodiče běží před vnořeným oknem, onMounted naopak.
pushModal(stackId, () => paneId.value, () => paneActive.value)
const dialog = ref<HTMLElement | null>(null)
useDialogFocus(dialog, stackId, paneActive)
const closeLabel = useCloseLabel()
function setFooter(el: unknown) { footer.target.value = el instanceof HTMLElement ? el : null }

/**
 * Zavření křížkem, Escapem nebo podkladem. S rozepsaným formulářem (`dirty`) se nejdřív zeptá.
 * Podklad zavírá jen klik, který na něm i začal: tažení výběru textu z pole, puštěné nad
 * podkladem, okno nezavře.
 */
let confirming = false
async function requestClose(): Promise<void> {
  if (confirming) return
  if (props.dirty) {
    confirming = true
    try {
      if (!await confirmDiscardChanges()) return
    } finally { confirming = false }
  }
  emit('close')
}
let pressedOnBackdrop = false
function onBackdropDown(event: MouseEvent): void {
  pressedOnBackdrop = event.target === event.currentTarget
}
function onBackdropClick(event: MouseEvent): void {
  const close = pressedOnBackdrop && event.target === event.currentTarget
  pressedOnBackdrop = false
  if (close) void requestClose()
}
const windowContext = inject(windowContextKey, null)
const unregisterUnsaved = registerUnsavedChanges(() => props.dirty === true, windowContext?.root ?? null)

/**
 * Otevřený náhled originálu vedle formuláře (DocumentPreviewSplit) modál nezakrývá: backdrop
 * končí na jeho levé hraně a dialog se centruje do zbylé části, aby šel doklad
 * při potvrzování vizuálně kontrolovat.
 */
const previewInset = ref(0)
function measurePreview(): void {
  const preview = document.querySelector<HTMLElement>('[data-side-preview]')
  const rect = preview?.getBoundingClientRect()
  previewInset.value = rect && rect.width > 0 ? Math.max(0, window.innerWidth - rect.left) : 0
}
const backdropStyle = computed(() => previewInset.value > 0 ? { right: `${previewInset.value}px` } : undefined)

function syncBodyScrollLock(active: boolean): void {
  if (active && !scrollLocked) {
    lockBodyScroll()
    scrollLocked = true
  } else if (!active && scrollLocked) {
    unlockBodyScroll()
    scrollLocked = false
  }
}

function onKey(e: KeyboardEvent) {
  if (!paneActive.value || e.key !== 'Escape' || !closesOnEscape(stackId, e)) return
  // Escape spotřebovalo toto okno: okno pod ním (i ručně psané přes useHotkey) se nezavře.
  e.preventDefault()
  void requestClose()
}

onMounted(() => {
  document.addEventListener('keydown', onKey)
  window.addEventListener('resize', measurePreview)
  measurePreview()
  syncBodyScrollLock(paneActive.value)
})
onBeforeUnmount(() => {
  removeModal(stackId)
  unregisterUnsaved()
  document.removeEventListener('keydown', onKey)
  window.removeEventListener('resize', measurePreview)
  syncBodyScrollLock(false)
})
watch(paneActive, syncBodyScrollLock)

void props
</script>

<template>
  <WorkspaceTeleport>
    <!--
      Backdrop rozostřuje pozadí a je o odstín hlubší: modál je modální, obsah
      pod ním má ustoupit. Panel přijíždí spring křivkou (.rise-in) — naskočení
      bez pohybu působí jako překreslení stránky, ne jako otevření dialogu.
    -->
    <div v-show="paneActive" ref="dialog" tabindex="-1" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-neutral-900/45 backdrop-blur-[3px] focus:outline-none"
      role="dialog" aria-modal="true" :aria-labelledby="titleId" :aria-hidden="paneActive ? undefined : true" :data-workspace-pane="paneId ?? undefined"
      :style="backdropStyle" @mousedown="onBackdropDown" @click="onBackdropClick">
      <div class="rise-in flex max-h-[calc(100dvh-2rem)] w-full flex-col overflow-hidden rounded-xl bg-surface-raised shadow-2xl ring-1 ring-neutral-200" :class="widthClass">
        <header class="px-5 py-3.5 border-b border-neutral-200 flex items-center justify-between shrink-0">
          <h2 :id="titleId" class="text-lg font-semibold">{{ title }}</h2>
          <button type="button" @click="requestClose()" :aria-label="closeLabel()"
            class="cursor-pointer w-8 h-8 inline-flex items-center justify-center rounded-md text-neutral-500 hover:bg-neutral-100 hover:text-neutral-900">
            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
              <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
            </svg>
          </button>
        </header>
        <div class="min-h-0 flex-1 overflow-y-auto p-5">
          <slot />
        </div>
        <footer v-show="$slots.footer || footer.claims.value > 0" :ref="setFooter" class="shrink-0 border-t border-neutral-200 px-5 py-4">
          <slot name="footer" />
        </footer>
      </div>
    </div>
  </WorkspaceTeleport>
</template>
