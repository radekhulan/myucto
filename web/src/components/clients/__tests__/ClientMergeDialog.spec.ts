import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

/** Sloučení duplicitních karet: výběr karty, která zůstane, náhled po kartách, překážky a potvrzení. */
const m = vi.hoisted(() => ({ mergePreview: vi.fn(), merge: vi.fn(), success: vi.fn() }))

vi.mock('@/api/clients', () => ({ clientsApi: { mergePreview: m.mergePreview, merge: m.merge } }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.success, info: vi.fn(), error: vi.fn() }) }))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({
    t: (key: string, params?: Record<string, unknown>) => (params ? `${key} ${JSON.stringify(params)}` : key),
    te: (key: string) => key.startsWith('client.merge.issue.') || key === 'client.merge.table.invoices',
  }),
}))
vi.mock('@/components/ui/Modal.vue', () => ({ default: { template: '<div data-test="modal"><slot /><slot name="footer" /></div>' } }))
vi.mock('@/components/ui/ClientSearchSelect.vue', () => ({ default: { template: '<div data-test="client-search" />' } }))
vi.mock('@/components/ui/DialogActions.vue', () => ({
  default: {
    props: ['actions'],
    template: '<div><button v-for="a in actions.filter(x => x.show === undefined || x.show)" :key="a.key" :data-action="a.key" :disabled="a.disabled" @click="a.run && a.run()">{{ a.label }}</button></div>',
  },
}))

import ClientMergeDialog from '../ClientMergeDialog.vue'

const cards = [
  { id: 1, company_name: 'Firma s.r.o.', ic: '01234567', dic: null, archived: false },
  { id: 2, company_name: 'Firma, s.r.o.', ic: '1234567', dic: null, archived: true },
]

const plan = (sourceId: number, targetId: number, conflicts: Array<{ code: string; message: string; params?: Record<string, string | number> }> = []) => ({
  source: { id: sourceId, company_name: `#${sourceId}`, ic: null, dic: null, archived: false },
  target: { id: targetId, company_name: `#${targetId}`, ic: null, dic: null, archived: false },
  references: [{ table: 'invoices', column: 'client_id', rows: 3, merged: 0, discarded: 0, mode: 'move' }],
  total: 3,
  fill: { phone: '+420 777 000 111' },
  conflicts,
  warnings: [],
  can_merge: conflicts.length === 0,
})

describe('ClientMergeDialog', () => {
  beforeEach(() => { vi.clearAllMocks() })

  it('aktivní karta zůstává, archivovaná se do ní sloučí po potvrzení náhledu', async () => {
    m.mergePreview.mockImplementation((target: number, source: number) => Promise.resolve(plan(source, target)))
    m.merge.mockResolvedValue({ ok: true, target_id: 1, source_id: 2, total: 3 })
    const w = mount(ClientMergeDialog, { props: { cards } })
    await flushPromises()

    expect(m.mergePreview).toHaveBeenCalledWith(1, 2)
    const preview = w.get('[data-test="client-merge-plan"]')
    expect(preview.text()).toContain('client.merge.table.invoices')
    expect(preview.text()).toContain('3')
    await w.get('[data-action="merge"]').trigger('click')
    await flushPromises()
    expect(m.merge).toHaveBeenCalledWith(1, 2)
    expect(w.emitted('merged')?.[0]).toEqual([1])
  })

  it('změna karty, která zůstane, přepočte náhled opačným směrem', async () => {
    m.mergePreview.mockImplementation((target: number, source: number) => Promise.resolve(plan(source, target)))
    const w = mount(ClientMergeDialog, { props: { cards } })
    await flushPromises()
    await w.get('[data-test="client-merge-target-2"]').setValue(true)
    await flushPromises()
    expect(m.mergePreview).toHaveBeenLastCalledWith(2, 1)
  })

  it('překážka v náhledu: zobrazí ji a sloučení nepustí', async () => {
    m.mergePreview.mockResolvedValue(plan(2, 1, [{ code: 'duplicate_document', message: 'dup', params: { count: 1 } }]))
    const w = mount(ClientMergeDialog, { props: { cards } })
    await flushPromises()
    expect(w.get('[data-test="client-merge-conflicts"]').text()).toContain('client.merge.issue.duplicate_document')
    expect(w.get('[data-action="merge"]').attributes('disabled')).toBeDefined()
    expect(m.merge).not.toHaveBeenCalled()
  })

  it('z detailu karty: bez druhé karty jen vyhledání, žádný náhled', async () => {
    const w = mount(ClientMergeDialog, { props: { cards: [cards[0]], searchable: true } })
    await flushPromises()
    expect(w.find('[data-test="client-search"]').exists()).toBe(true)
    expect(m.mergePreview).not.toHaveBeenCalled()
    expect(w.get('[data-action="merge"]').attributes('disabled')).toBeDefined()
  })
})
