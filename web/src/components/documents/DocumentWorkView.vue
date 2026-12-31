<script setup lang="ts">
import { computed, inject, nextTick, onBeforeUnmount, onMounted, provide, ref, shallowRef, watch } from 'vue'
import { useEventListener, useResizeObserver } from '@vueuse/core'
import { useRoute, useRouter, type RouteLocationRaw, type Router } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useColumnDrag } from '@/composables/useColumnDrag'
import { documentWorkPageKey, visibleColumns } from '@/composables/useDocumentWorkColumns'
import type { TableColorsCtrl } from '@/composables/useTableColors'
import type { TablePrefsCtrl } from '@/composables/useTablePrefs'
import { getPagePrefs, patchPagePrefs } from '@/composables/useUserPrefs'
import { documentWorkId, documentWorkMode, documentWorkQuery, type DocumentWorkMode } from '@/composables/documentAppearancePreferences'
import { documentWorkEditorKey, type DocumentWorkEditorHost } from '@/composables/useDocumentWorkEditor'
import { createPaneRouter } from '@/router/createPaneRouter'
import { registerUnsavedChanges } from '@/workspace/unsavedChanges'
import { windowContextKey } from '@/workspace/windowContext'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import ColumnDragHandle from '@/components/ui/ColumnDragHandle.vue'
import ColumnPicker from '@/components/ui/ColumnPicker.vue'
import DocumentWorkRoute from './DocumentWorkRoute.vue'
import { isNumericWorkColumn, type DocumentWorkRow } from './documentWorkRows'

const props = defineProps<{
  page: string
  getRows: () => DocumentWorkRow[]
  /** Sloupce seznamu vedle formuláře ({@link useDocumentWorkColumns}). */
  columns: TablePrefsCtrl
  colors?: TableColorsCtrl
  routeNames?: string[]
  newTo?: RouteLocationRaw
  loading?: boolean
  preferredRowId?: number | null
  nextPage?: () => Promise<unknown>
  previousPage?: () => Promise<unknown>
}>()
const emit = defineEmits<{ saved: [id: number]; 'table-mode': [enabled: boolean] }>()
const { t } = useI18n()
const outerRoute = useRoute()
const outerRouter = useRouter()
const pageKey = documentWorkPageKey(props.page)
const stored = getPagePrefs(pageKey)
const fallbackMode = ref<DocumentWorkMode>()
const workLocation = computed(() => documentWorkQuery(outerRoute.query))
const mode = computed(() => workLocation.value.work_view ?? fallbackMode.value ?? documentWorkMode(stored.value.options?.mode))
watch(mode, value => emit('table-mode', value === 'table'), { immediate: true })
const rows = computed(() => mode.value === 'table' ? [] : props.getRows())
const shownColumns = computed(() => visibleColumns(props.columns))
const columnDrag = useColumnDrag(props.columns)
const documentRouter = shallowRef<Router>()
const generation = ref(0)
const current = ref<number | null>(null)
const currentIndex = computed(() => rows.value.findIndex(row => row.id === current.value))
const navigating = ref(false)
const editor = shallowRef<Parameters<DocumentWorkEditorHost['attach']>[0]>()
const loadedTo = shallowRef<RouteLocationRaw>()
const workArea = ref<HTMLElement>()
const workLayout = ref<HTMLElement>()
const list = ref<HTMLElement>()
const workAreaTop = ref(0)
const formPanel = ref<HTMLElement>()
const opening = ref(false)
let exitConfirmed = false
let approvedLocation: string | undefined
let savedTransition = false
let epoch = 0
let removeNavigationGuard: (() => void) | undefined

function measureWorkArea() {
  if (list.value && workLayout.value) workAreaTop.value = Math.ceil(workLayout.value.getBoundingClientRect().top)
}

const LIST_WIDTH = 'list_width'
const LIST_DEFAULT_PERCENT = 34
const LIST_MIN_PX = 192
const FORM_MIN_PX = 480
const HANDLE_PX = 16
const LIST_STEP_PERCENT = 2
const LIST_LARGE_STEP_PERCENT = 10
const dragPercent = ref<number>()
const listPercent = computed(() => {
  const saved = Number(stored.value.options?.[LIST_WIDTH])
  return dragPercent.value ?? (saved > 0 && saved < 100 ? saved : LIST_DEFAULT_PERCENT)
})

function clampListPercent(percent: number): number {
  const total = workLayout.value?.getBoundingClientRect().width ?? 0
  if (total <= 0) return percent
  const max = Math.max(LIST_MIN_PX, total - FORM_MIN_PX - HANDLE_PX)
  return Math.round(Math.min(max, Math.max(LIST_MIN_PX, total * percent / 100)) / total * 1000) / 10
}
function saveListWidth(percent: number | undefined) {
  patchPagePrefs(pageKey, { options: { ...stored.value.options, [LIST_WIDTH]: percent ?? null } })
}
function onResizeStart(event: PointerEvent) {
  if (event.button !== 0) return
  ;(event.currentTarget as HTMLElement).setPointerCapture?.(event.pointerId)
  dragPercent.value = clampListPercent(listPercent.value)
}
function onResizeMove(event: PointerEvent) {
  const box = dragPercent.value === undefined ? undefined : workLayout.value?.getBoundingClientRect()
  if (box?.width) dragPercent.value = clampListPercent((event.clientX - box.left - HANDLE_PX / 2) / box.width * 100)
}
function onResizeEnd() {
  if (dragPercent.value !== undefined) saveListWidth(dragPercent.value)
  dragPercent.value = undefined
}
function onResizeKey(event: KeyboardEvent) {
  const step = event.shiftKey ? LIST_LARGE_STEP_PERCENT : LIST_STEP_PERCENT
  if (event.key === 'ArrowLeft') saveListWidth(clampListPercent(clampListPercent(listPercent.value) - step))
  else if (event.key === 'ArrowRight') saveListWidth(clampListPercent(clampListPercent(listPercent.value) + step))
  else if (event.key === 'Enter') saveListWidth(undefined)
  else return
  event.preventDefault()
}

useResizeObserver(() => workArea.value?.parentElement, measureWorkArea)
useEventListener('resize', measureWorkArea)
useEventListener('scroll', measureWorkArea, { passive: true })
watch(list, measureWorkArea, { flush: 'post' })

watch([list, current], ([scrollArea, id]) => {
  if (!scrollArea || id === null) return
  const button = scrollArea.querySelector<HTMLElement>(`[data-work-row="${id}"]`)
  if (!button) return
  // Po Zpět/Vpřed se mění zvýrazněný záznam bez kliknutí; fokus v seznamu ho musí následovat.
  const focused = document.activeElement
  if (focused !== button && focused instanceof HTMLElement && focused.matches('[data-work-row]') && scrollArea.contains(focused)) {
    button.focus({ preventScroll: true })
  }
  const row = (button.closest('tr') ?? button).getBoundingClientRect()
  const bounds = scrollArea.getBoundingClientRect()
  const top = bounds.top + (scrollArea.querySelector('thead')?.getBoundingClientRect().height ?? 0)
  if (row.top < top) scrollArea.scrollTop += row.top - top
  else if (row.bottom > bounds.bottom) scrollArea.scrollTop += row.bottom - bounds.bottom
}, { flush: 'post' })

function canLeave(): boolean {
  if (editor.value?.busy()) return false
  return !editor.value?.dirty() || window.confirm(t('common.document_work.discard'))
}

// Zavření nebo obnova okna pracovní plochy se na rozepsaný doklad zeptá stejně jako odchod.
const unregisterUnsaved = registerUnsavedChanges(() => editor.value?.dirty() === true, inject(windowContextKey, null)?.root ?? null)

function protectPageClose(event: BeforeUnloadEvent): void {
  if (!editor.value?.dirty() && !editor.value?.busy()) return
  event.preventDefault()
  event.returnValue = ''
}

onMounted(() => {
  window.addEventListener('beforeunload', protectPageClose)
  removeNavigationGuard = outerRouter.beforeEach?.((to, from) =>
    to.fullPath === approvedLocation || (
      to.path === from.path && to.query.tab === from.query.tab
      && documentWorkQuery(to.query).work_document === documentWorkQuery(from.query).work_document
      && (documentWorkQuery(to.query).work_view !== 'table' || documentWorkQuery(from.query).work_view === 'table')
    ) || canLeave())
})
onBeforeUnmount(() => {
  epoch++
  unregisterUnsaved()
  removeNavigationGuard?.()
  window.removeEventListener('beforeunload', protectPageClose)
})

function clearSelection() {
  epoch++
  current.value = null
  loadedTo.value = undefined
  documentRouter.value = undefined
}

async function navigateWork(view: DocumentWorkMode, document?: string, options: { replace?: boolean; confirmed?: boolean } = {}) {
  const query = { ...outerRoute.query, work_view: view, work_document: document }
  const target = { path: outerRoute.path, query, hash: outerRoute.hash }
  const fullPath = outerRouter.resolve(target).fullPath
  if (fullPath === outerRoute.fullPath) return true
  if (options.confirmed) approvedLocation = fullPath
  try {
    const failure = await (options.replace ? outerRouter.replace(target) : outerRouter.push(target))
    return !failure
  } finally {
    if (approvedLocation === fullPath) approvedLocation = undefined
  }
}

function rowLocation(row: DocumentWorkRow): string {
  return row.to ? outerRouter.resolve(row.to).fullPath : String(row.id)
}

async function changeMode(next: DocumentWorkMode, confirmed = false) {
  if (mode.value === next || navigating.value || opening.value) return
  fallbackMode.value ??= documentWorkMode(stored.value.options?.mode)
  let document = workLocation.value.work_document
  if (next !== 'table' && !document) {
    const available = props.getRows()
    const row = available.find(item => item.id === props.preferredRowId) ?? available[0]
    if (row) document = rowLocation(row)
  }
  if (await navigateWork(next, next === 'table' ? undefined : document, { confirmed })) {
    patchPagePrefs(pageKey, { options: { ...stored.value.options, mode: next } })
  }
}

defineExpose({ changeMode, mode })

async function getRouter(): Promise<Router> {
  if (documentRouter.value) return documentRouter.value
  const { applyAuthorizationMeta, authorizationGuard } = await import('@/router')
  const router = createPaneRouter({
    prepareRoutes: applyAuthorizationMeta,
    guard: async (to, from) => {
      if (!exitConfirmed && !savedTransition && !canLeave()) return false
      if (!props.routeNames?.includes(String(to.name))) {
        if (to.path === outerRoute.path) {
          const id = Number(to.query.document_id)
          if (Number.isSafeInteger(id) && id > 0) void navigateWork(mode.value, String(id), { confirmed: true, replace: savedTransition })
          else void changeMode('table', true)
        } else void leaveTo(to.fullPath)
        return false
      }
      return authorizationGuard(to, from, { allowGlobalSideEffects: false, onGlobalNavigation: route => { void leaveTo(route) } })
    },
    onGlobalNavigation: to => { void leaveTo(to) },
  })
  router.afterEach((to, _, failure) => {
    if (failure || opening.value) return
    const id = Number(to.params.id)
    current.value = id > 0 ? id : null
    void navigateWork(mode.value, to.fullPath, { confirmed: true, replace: savedTransition })
  })
  documentRouter.value = router
  return router
}

async function leaveTo(to: RouteLocationRaw) {
  if (!exitConfirmed && !savedTransition && !canLeave()) return
  const previous = exitConfirmed
  exitConfirmed = true
  try { await outerRouter.push(to) } finally { exitConfirmed = previous }
}

async function open(to: RouteLocationRaw, id: number | null): Promise<boolean> {
  const at = epoch
  opening.value = true
  const previous = exitConfirmed
  exitConfirmed = true
  try {
    const router = await getRouter()
    if (at !== epoch) return false
    const target = router.resolve(to)
    if (!props.routeNames?.includes(String(target.name))) return false
    if (target.fullPath === router.currentRoute.value.fullPath) {
      if (id !== null) return true
      generation.value++
      current.value = null
      return true
    }
    const failure = await router.replace(to)
    if (failure || at !== epoch) return false
    loadedTo.value = to
    generation.value++
    current.value = id
    return true
  } finally {
    opening.value = false
    exitConfirmed = previous
  }
}

async function select(row: DocumentWorkRow, focus = false, skipConfirm = false, replace = false): Promise<boolean> {
  if (rowLocation(row) === workLocation.value.work_document) return false
  if (!await navigateWork(mode.value, rowLocation(row), { replace, confirmed: skipConfirm })) return false
  if (focus) {
    await nextTick()
    list.value?.querySelector<HTMLButtonElement>(`[data-work-row="${row.id}"]`)?.focus({ preventScroll: true })
  }
  return true
}

async function move(step: -1 | 1, focus = false) {
  if (navigating.value) return
  navigating.value = true
  try {
    const index = currentIndex.value
    const destination = index < 0 && step === 1 ? 0 : index + step
    const row = rows.value[destination]
    if (row) { await select(row, focus); return }
    if (!canLeave()) return
    const action = step === 1 ? props.nextPage : props.previousPage
    if (!action) return
    await action()
    const next = rows.value[destination] ?? (step === 1 ? rows.value[0] : rows.value.at(-1))
    if (next) await select(next, focus, true)
  } finally { navigating.value = false }
}

async function create() {
  if (!props.newTo || opening.value) return
  const target = outerRouter.resolve(props.newTo).fullPath
  if (workLocation.value.work_document === target) {
    if (canLeave()) await open(target, null)
  } else await navigateWork(mode.value, target)
}

function saveAndNew() {
  const form = formPanel.value?.querySelector('form')
  if (!form || form.reportValidity()) editor.value?.save?.()
}

function beginEdit(event: Event) {
  if (event.type !== 'click' || (event.target instanceof Element
    && event.target.closest('button, input, select, textarea, [role="option"], [contenteditable]'))) {
    editor.value?.beginEdit()
  }
}

provide(documentWorkEditorKey, {
  attach(next) {
    editor.value = next
    return () => { if (editor.value === next) editor.value = undefined }
  },
  afterSave(id, andNew) {
    current.value = id
    emit('saved', id)
    savedTransition = true
    if (andNew && props.newTo) {
      const target = outerRouter.resolve(props.newTo).fullPath
      if (workLocation.value.work_document === target) void open(target, null)
      else void navigateWork(mode.value, target, { confirmed: true })
    }
    void nextTick(() => { savedTransition = false })
  },
})

async function restoreDocument(document: string) {
  if (opening.value) return
  let requested: string | undefined = document
  while (requested && mode.value !== 'table') {
    if (!requested.startsWith('/') || requested.startsWith('//')) {
      if (loadedTo.value) clearSelection()
      current.value = documentWorkId(outerRoute.query)
      return
    }
    if (documentRouter.value?.currentRoute.value.fullPath === requested) return
    const destination = outerRouter.resolve(requested)
    if (!props.routeNames?.includes(String(destination.name))) { clearSelection(); return }
    const id = Number(destination.params.id)
    const opened = await open(requested, id > 0 ? id : null)
    const latest: string | undefined = workLocation.value.work_document
    if (latest === requested) {
      if (!opened) clearSelection()
      else {
        const resolved = documentRouter.value?.currentRoute.value.fullPath
        if (resolved && resolved !== requested) await navigateWork(mode.value, resolved, { replace: true, confirmed: true })
      }
      return
    }
    requested = latest
  }
}

let handledPreferredRow = workLocation.value.work_document ? props.preferredRowId : undefined
watch([mode, () => workLocation.value.work_document, rows, () => props.loading, () => props.preferredRowId],
  async ([view, document, rows, loading, preferred]) => {
    if (view === 'table') {
      if (current.value !== null || documentRouter.value) clearSelection()
      handledPreferredRow = undefined
      return
    }
    if (preferred != null && preferred !== handledPreferredRow && !loading) {
      const row = rows.find(item => item.id === preferred)
      if (row) {
        handledPreferredRow = preferred
        if (rowLocation(row) !== document) { await select(row, false, false, true); return }
      }
    }
    if (document !== undefined) { await restoreDocument(document); return }
    if (loading) return
    const first = rows[0]
    if (first) await select(first, false, true, true)
  }, { immediate: true, flush: 'post' })

function onListKey(event: KeyboardEvent) {
  if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return
  if (!(event.target instanceof Element) || !event.target.closest('[data-work-row]')) return
  if (event.key !== 'ArrowUp' && event.key !== 'ArrowDown') return
  event.preventDefault()
  void move(event.key === 'ArrowUp' ? -1 : 1, true)
}
</script>

<template>
  <div ref="workArea" class="document-work-view min-w-0" data-test="document-work-view"
    :style="{ '--document-work-top': `${workAreaTop}px`, '--document-work-list-width': `${listPercent}%` }">
    <div v-if="mode !== 'table'" ref="workLayout" class="document-work-layout" :class="{ 'document-work-layout--split': mode === 'split' }">
      <nav v-if="mode === 'split'" class="document-work-list flex min-w-0 flex-col overflow-hidden rounded-lg border border-neutral-200 bg-surface"
        :aria-label="t('common.document_work.nav')" @keydown="onListKey">
        <div ref="list" class="min-h-0 overflow-auto overscroll-contain scrollbar-slim" data-test="document-work-scroll">
          <p v-if="loading && !rows.length" class="p-3 text-sm text-neutral-500" role="status">{{ t('common.loading') }}</p>
          <p v-else-if="!rows.length" class="p-3 text-sm text-neutral-500">{{ t('common.document_work.empty') }}</p>
          <table v-else v-column-labels="columns" class="table-sticky-first w-max min-w-full text-xs">
            <thead class="sticky top-0 z-10 bg-neutral-50 text-neutral-500">
              <tr>
                <th v-for="column in shownColumns" :key="column.key" scope="col" class="whitespace-nowrap px-2.5 py-1.5 font-medium"
                  :class="isNumericWorkColumn(column.key) ? 'text-right' : 'text-left'" v-bind="columnDrag.headerAttrs(column.key)">
                  <ColumnDragHandle /> {{ t(column.labelKey) }}
                </th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-200">
              <tr v-for="row in rows" :key="row.id" class="cursor-pointer" :data-row-active="current === row.id"
                :class="current === row.id ? 'bg-primary-50 text-primary-800' : 'hover:bg-neutral-50'"
                @click="!navigating && !opening && select(row)">
                <td v-for="(column, index) in shownColumns" :key="column.key" class="max-w-64 truncate whitespace-nowrap px-2.5 py-2"
                  :class="isNumericWorkColumn(column.key) ? 'text-right tabular-nums' : ''" :title="row.cell(column.key) || undefined"
                  :data-custom-color="!!colors?.color(column.key)" :style="colors?.cellStyle(column.key)">
                  <button v-if="index === 0" type="button" class="max-w-full cursor-pointer truncate text-left font-semibold focus-visible:outline-primary-600"
                    :aria-current="current === row.id ? 'true' : undefined" :data-work-row="row.id" :aria-disabled="navigating || opening">
                    {{ row.cell(column.key) || '–' }}
                  </button>
                  <template v-else>{{ row.cell(column.key) || '–' }}</template>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-if="previousPage || nextPage" class="flex shrink-0 flex-wrap gap-1 border-t border-neutral-200 p-2"
          data-test="document-work-pagination">
          <button v-if="previousPage" type="button" :class="btnOutlineSm()" @click="move(-1)" :disabled="navigating || opening">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
            {{ t('common.document_work.previous') }}
          </button>
          <button v-if="nextPage" type="button" :class="btnOutlineSm()" @click="move(1)" :disabled="navigating || opening">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
            {{ t('common.document_work.next') }}
          </button>
        </div>
      </nav>
      <div v-if="mode === 'split'" role="separator" tabindex="0" aria-orientation="vertical"
        class="document-work-splitter group cursor-col-resize touch-none select-none items-center justify-center rounded focus-visible:outline-2 focus-visible:outline-primary-500"
        :aria-label="t('common.document_work.resize')" :title="t('common.preview_resize_hint')"
        :aria-valuenow="Math.round(listPercent)" aria-valuemin="0" aria-valuemax="100" data-test="document-work-splitter"
        @pointerdown="onResizeStart" @pointermove="onResizeMove" @pointerup="onResizeEnd" @pointercancel="dragPercent = undefined"
        @keydown="onResizeKey" @dblclick="saveListWidth(undefined)">
        <span class="h-12 w-1 rounded-full group-hover:bg-primary-500" :class="dragPercent === undefined ? 'bg-neutral-300' : 'bg-primary-500'"></span>
      </div>
      <section class="min-w-0" :aria-label="t('common.document_work.form')"
        :class="loadedTo ? '' : 'rounded-lg border border-neutral-200 bg-surface p-3'">
        <div v-if="rows.length || newTo" class="mb-3 flex min-w-0 flex-wrap items-center justify-end gap-2 border-b border-neutral-200 pb-3 print:hidden">
          <ColumnPicker v-if="mode === 'split'" :ctrl="columns" reorderable reset-label-key="common.document_work.columns_like_table" />
          <button type="button" :class="btnOutlineSm()" :aria-label="t('common.document_work.previous')"
            :title="t('common.document_work.previous')" :disabled="navigating || opening || (currentIndex <= 0 && !previousPage)"
            @click="move(-1)">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
          </button>
          <button type="button" :class="btnOutlineSm()" :aria-label="t('common.document_work.next')"
            :title="t('common.document_work.next')" :disabled="navigating || opening || (currentIndex >= rows.length - 1 && !nextPage)"
            @click="move(1)">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
          </button>
          <button v-if="newTo" type="button" :class="btnOutlineSm('primary')" :disabled="opening || editor?.busy()" @click="create">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
            {{ t('common.document_work.new') }}
          </button>
          <button v-if="newTo && editor?.save" type="button" :class="btnOutlineSm('success')"
            :disabled="opening || !editor.ready() || editor.busy()" data-test="document-work-save-and-new" @click="saveAndNew">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
            {{ t('common.document_work.save_new') }}
          </button>
        </div>
        <div ref="formPanel" class="min-w-0"
          @click.capture="beginEdit" @input.capture="beginEdit" @change.capture="beginEdit" @drop.capture="beginEdit">
          <DocumentWorkRoute v-if="loadedTo && documentRouter" :router="documentRouter" :generation="generation" />
          <slot v-else-if="current !== null" name="form" :id="current" />
          <p v-else class="text-sm text-neutral-500" role="status">
            {{ t(opening || loading ? 'common.loading' : 'common.document_work.empty_form') }}
          </p>
        </div>
      </section>
    </div>
  </div>
</template>

<style scoped>
.document-work-view { container-type: inline-size; container-name: document-work; }
.document-work-layout { display: grid; min-width: 0; gap: 1rem; }
.document-work-list { max-block-size: max(12rem, min(45dvh, 24rem)); }
.document-work-splitter { display: none; }
@container document-work (min-width: 58rem) {
  .document-work-layout--split {
    grid-template-columns: clamp(12rem, var(--document-work-list-width), calc(100% - 31rem)) 1rem minmax(0, 1fr);
    column-gap: 0;
    align-items: start;
  }
  .document-work-splitter { display: flex; align-self: stretch; }
  .document-work-list {
    --document-work-inset: 0.75rem;
    --document-work-sticky-top: calc(var(--app-header-height, 0px) + var(--instance-alert-h, 0px) + var(--document-work-inset));
    position: sticky;
    inset-block-start: var(--document-work-sticky-top);
    max-block-size: max(6rem, calc(
      100dvh - max(var(--document-work-top), var(--document-work-sticky-top))
      - var(--app-footer-height, 0px) - var(--document-work-inset)
    ));
  }
}
</style>
