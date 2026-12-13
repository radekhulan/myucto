import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { computed, defineComponent, inject, onBeforeUnmount, ref } from 'vue'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import type { JournalEntryDetail } from '@/api/accounting'
import type { TablePrefs } from '@/api/preferences'
import { documentWorkEditorKey } from '@/composables/useDocumentWorkEditor'
import { windowContextKey } from '@/workspace/windowContext'
import Journal from '../Journal.vue'

const m = vi.hoisted(() => ({ listJournal: vi.fn(), getEntry: vi.fn() }))
const preferences = ref<Record<string, TablePrefs>>({})

vi.mock('@/api/accounting', () => ({
  accountingApi: {
    listJournal: m.listJournal, getEntry: m.getEntry,
    listPeriods: async () => [], listAccounts: async () => [],
    getEntryForm: async () => ({ entry_form: 'single', history: [] }),
  },
}))
vi.mock('@/composables/useDimensions', () => ({
  useDimensions: () => ({ enabled: ref(false), typeById: ref(new Map()), valueById: ref(new Map()), load: async () => [] }),
}))
vi.mock('@/composables/useUserPrefs', () => ({
  ensurePrefsLoaded: async () => undefined,
  getPagePrefs: (page: string) => computed(() => preferences.value[page] ?? {}),
  patchPagePrefs: (page: string, patch: TablePrefs) => {
    preferences.value = { ...preferences.value, [page]: { ...preferences.value[page], ...patch } }
  },
}))
vi.mock('@/composables/useSavedFilters', () => ({
  savedFilterTone: () => 'neutral',
  useSavedFilters: () => ({
    filters: ref([]), activeId: ref(null), clearActive: vi.fn(), apply: vi.fn(),
    applyDefaultIfAny: vi.fn().mockResolvedValue(false),
  }),
}))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true, canRead: () => true, isDemo: false }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { accounting_framework: 'cz_500' } }) }))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ locale: ref('cs'), t: (key: string) => key }),
}))

function entry(id: number): JournalEntryDetail {
  return {
    id, supplier_id: 1, period_id: 1, entry_date: '2026-03-02', document_date: null,
    document_no: `TEST-${id}`, description: 'Syntetický popis', source_type: 'manual', source_id: null,
    posted_at: '2026-03-02', posted_by: 1, reversed_by: null, row_version: 1,
    created_at: '2026-03-02', updated_at: '2026-03-02', lines: [],
  }
}

const EditableDetail = defineComponent({
  props: ['detail'],
  template: '<input v-model="draft" data-test="work-test-description">',
  setup() {
    const draft = ref('')
    const detach = inject(documentWorkEditorKey)?.attach({
      dirty: () => draft.value !== '', busy: () => false, ready: () => false,
      beginEdit: () => {}, save: null,
    })
    onBeforeUnmount(() => detach?.())
    return { draft }
  },
})

let wrapper: VueWrapper
let root: HTMLElement
async function setup(query: string) {
  const router = createRouter({ history: createMemoryHistory(), routes: [
    { path: '/accounting/journal', component: Journal },
    { path: '/profile/display', component: defineComponent(() => () => null) },
    { path: '/accounting/journal/new', component: defineComponent(() => () => null) },
  ] })
  await router.push('/accounting/journal' + query)
  root = document.createElement('div')
  document.body.appendChild(root)
  wrapper = mount(RouterView, {
    attachTo: root,
    global: {
      plugins: [router], provide: { [windowContextKey as symbol]: { root } },
      directives: { 'column-labels': {} },
      stubs: {
        FilterBar: { template: '<div><slot name="primary"/><slot name="actions"/></div>' },
        JournalEntryDetailPanel: EditableDetail,
        ActivationBanner: true, SavedFiltersMenu: true, TableColorsMenu: true,
        ColumnPicker: true, DensityToggle: true, EmptyState: true, DocumentListFilterFooter: true,
        WorkspaceTeleport: { template: '<slot/>' },
      },
    },
  })
  await flushPromises()
  return router
}
async function setMode(mode: 'table' | 'split' | 'form') {
  await wrapper.get('[data-test="document-list-view-menu"] button[aria-haspopup="menu"]').trigger('click')
  await wrapper.get(`[data-action="document-view-${mode}"]`).trigger('click')
  await flushPromises()
}

beforeEach(() => {
  vi.clearAllMocks()
  preferences.value = {}
  m.listJournal.mockImplementation(async ({ page, entry_id }: { page: number; entry_id?: number }) => ({
    items: entry_id ? [entry(entry_id)] : page === 2 ? [entry(12)] : [entry(10), entry(11)],
    total: entry_id ? 1 : 3, page, per_page: 2,
  }))
  m.getEntry.mockImplementation(async (id: number) => entry(id))
})
afterEach(() => {
  wrapper?.unmount()
  root?.remove()
  vi.restoreAllMocks()
})

it('preserves filters across views, loads the next journal page and keeps history by entry', async () => {
  const router = await setup('?posted=posted')
  expect(wrapper.find('[data-journal-entry="10"]').exists()).toBe(true)
  expect(wrapper.find('[data-test="journal-work-entry"]').exists()).toBe(false)
  await setMode('split')
  expect(router.currentRoute.value.query).toEqual({ posted: 'posted', work_view: 'split', work_document: '10' })
  expect(wrapper.get('[data-test="journal-work-entry"]').attributes('data-entry-id')).toBe('10')
  await wrapper.get('[data-work-row="11"]').trigger('click')
  await flushPromises()
  await wrapper.get('button[aria-label="common.document_work.next"]').trigger('click')
  await flushPromises()
  expect(m.listJournal).toHaveBeenLastCalledWith(expect.objectContaining({ page: 2, posted: true }))
  expect(wrapper.get('[data-test="journal-work-entry"]').attributes('data-entry-id')).toBe('12')
  await setMode('form')
  expect(wrapper.find('[data-work-row]').exists()).toBe(false)
  expect(router.currentRoute.value.query).toEqual({ posted: 'posted', work_view: 'form', work_document: '12' })
  expect(m.listJournal).toHaveBeenCalledTimes(2)
  expect(preferences.value['document-work.journal']?.options?.mode).toBe('form')
  router.back()
  await flushPromises()
  expect(wrapper.get('[data-work-row="12"]').attributes('aria-current')).toBe('true')
  await setMode('table')
  expect(wrapper.find('[data-journal-entry="12"]').exists()).toBe(true)
  expect(router.currentRoute.value.query).toEqual({ posted: 'posted', work_view: 'table' })
})

it('opens an unlisted entry, preserves its draft on layout change and guards selection', async () => {
  const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
  const router = await setup('?q=Test&work_view=split&work_document=99')
  expect(m.getEntry).toHaveBeenCalledWith(99)
  await wrapper.get('[data-test="work-test-description"]').setValue('Rozepsaná změna')
  await setMode('form')
  expect(wrapper.get<HTMLInputElement>('[data-test="work-test-description"]').element.value).toBe('Rozepsaná změna')
  await setMode('split')
  await wrapper.get('[data-work-row="11"]').trigger('click')
  await flushPromises()
  expect(confirm).toHaveBeenCalledWith('common.document_work.discard')
  expect(router.currentRoute.value.query.work_document).toBe('99')
  expect(wrapper.get<HTMLInputElement>('[data-test="work-test-description"]').element.value).toBe('Rozepsaná změna')
  confirm.mockReturnValue(true)
  await wrapper.get('[data-work-row="11"]').trigger('click')
  await flushPromises()
  expect(wrapper.get('[data-test="journal-work-entry"]').attributes('data-entry-id')).toBe('11')
  await wrapper.get('input[aria-label="accounting.journal.filter_q"]').setValue('Upravený filtr')
  await wrapper.get('input[aria-label="accounting.journal.filter_q"]').trigger('keyup.enter')
  await flushPromises()
  expect(router.currentRoute.value.query).toEqual({ q: 'Upravený filtr', work_view: 'split', work_document: '11' })
})
