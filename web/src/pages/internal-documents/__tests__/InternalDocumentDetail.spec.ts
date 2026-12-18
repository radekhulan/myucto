import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const m = vi.hoisted(() => ({
  get: vi.fn(),
  repostPlan: vi.fn(),
  updateText: vi.fn(),
  removePosted: vi.fn(),
  push: vi.fn(),
  mode: 'double_entry',
  commercial: true,
  accountingRead: true,
}))

vi.mock('@/api/internalDocuments', () => ({
  internalDocumentsApi: { get: m.get, updateText: m.updateText, removePosted: m.removePosted },
}))
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: vi.fn().mockResolvedValue([]), repostPlan: m.repostPlan, accountingDocumentPdfUrl: vi.fn((source: string, id: number) => `/pdf/${source}/${id}`) } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true, canRead: (p: string) => p === 'accounting' && m.accountingRead, get hasCommercialFeatures() { return m.commercial } }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ get currentSupplier() { return { accounting_mode: m.mode } } }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn(), success: vi.fn() }) }))
vi.mock('@/composables/useDemoMode', () => ({ useDemoMode: () => ({ blockDemoMutation: () => false }) }))
vi.mock('@/composables/useFormat', () => ({ formatDate: (v: string) => v, formatMoney: (v: number) => `${v} Kč` }))
vi.mock('vue-router', () => ({
  useRoute: () => ({ params: { id: '7' } }),
  useRouter: () => ({ push: m.push }),
  RouterLink: { template: '<a><slot /></a>' },
}))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key}:${JSON.stringify(params)}` : key }),
}))

import InternalDocumentDetail from '../InternalDocumentDetail.vue'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import InternalDocumentScheduleModal from '@/components/accounting/InternalDocumentScheduleModal.vue'
import RepostModal from '@/components/accounting/RepostModal.vue'
import JournalEntryHistory from '@/components/accounting/JournalEntryHistory.vue'

const ModalStub = { template: '<div><slot /><slot name="footer" /></div>' }

function doc(overrides: Record<string, unknown> = {}) {
  return {
    id: 7, kind: 'offset', title: 'Syntetický zápočet', document_date: '2099-03-30', entry_date: '2099-03-31',
    partner_id: null, partner_name: null, amount: 1500, note: 'Původní', status: 'posted', origin: 'draft',
    document_no: 'ID-2099-0001', journal_entry_id: 55, reversal_entry_id: null, reversal_reason: null,
    posted_at: '2099-03-31', reversed_at: null, lines: [], document_links: [],
    posted_deletion: { allowed: true, needs_ack: false, code: null, message: null },
    ...overrides,
  }
}

function actions(wrapper: ReturnType<typeof shallowMount>): ActionItem[] {
  return wrapper.findComponent(ActionBar).props('actions') as ActionItem[]
}

describe('InternalDocumentDetail', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.get.mockResolvedValue(doc())
    m.repostPlan.mockReset().mockResolvedValue(null)
    m.mode = 'double_entry'
    m.commercial = true
    m.accountingRead = true
  })

  it('účetní doklad (PDF) nabídne u zaúčtovaného i stornovaného dokladu, u konceptu ne', async () => {
    for (const [status, shown] of [['posted', true], ['reversed', true], ['draft', false]] as const) {
      m.get.mockResolvedValue(doc({ status }))
      const wrapper = shallowMount(InternalDocumentDetail, { global: { stubs: { Modal: ModalStub } } })
      await flushPromises()
      const item = actions(wrapper).find(a => a.key === 'accounting_document')!
      expect(item.show, status).toBe(shown)
      expect(item.href).toBe('/pdf/internal-documents/7')
      expect(item.tier).toBe('overflow')
    }
    for (const [setup, label] of [
      [() => { m.mode = 'tax_evidence' }, 'daňová evidence'],
      [() => { m.commercial = false }, 'bez licence'],
      [() => { m.accountingRead = false }, 'bez práva číst účetnictví'],
    ] as const) {
      m.mode = 'double_entry'; m.commercial = true; m.accountingRead = true
      setup()
      m.get.mockResolvedValue(doc({ status: 'posted' }))
      const wrapper = shallowMount(InternalDocumentDetail, { global: { stubs: { Modal: ModalStub } } })
      await flushPromises()
      expect(actions(wrapper).find(a => a.key === 'accounting_document')!.show, label).toBe(false)
    }
  })

  it('otevře přeúčtování na místě a ukáže historii původního zápisu', async () => {
    m.get.mockResolvedValue(doc({ kind: 'reclassification' }))
    m.repostPlan.mockResolvedValue({ strategy: 'replace' })
    const wrapper = shallowMount(InternalDocumentDetail)
    await flushPromises()
    expect(m.repostPlan).toHaveBeenCalledWith('internal-documents', 7)
    expect(wrapper.findComponent(JournalEntryHistory).props('entryId')).toBe(55)
    const item = actions(wrapper).find(a => a.key === 'repost')!
    expect(item.show).toBe(true)
    item.run!()
    await flushPromises()
    expect(wrapper.findComponent(RepostModal).props()).toMatchObject({ source: 'internal-documents', docId: 7 })
    wrapper.findComponent(RepostModal).vm.$emit('reposted')
    await flushPromises()
    expect(m.get).toHaveBeenCalledTimes(2)
  })

  it('v zamčeném období zobrazí důvod a otevře storno', async () => {
    m.repostPlan.mockResolvedValue({ strategy: 'blocked', reason_code: 'date_locked' })
    const wrapper = shallowMount(InternalDocumentDetail, { global: { stubs: { Modal: ModalStub } } })
    await flushPromises()
    expect(actions(wrapper).find(a => a.key === 'repost')?.show).toBe(false)
    expect(wrapper.text()).toContain('accounting.repost.in_place_reasons.date_locked')
    await wrapper.findAll('button').find(b => b.text() === 'accounting.repost.use_storno')!.trigger('click')
    expect(wrapper.findComponent(RepostModal).exists()).toBe(false)
    expect(wrapper.text()).toContain('internal_documents.reverse')
  })

  it('u zaúčtovaného dokladu uloží jen změněnou poznámku a popis', async () => {
    m.updateText.mockResolvedValue(doc({ note: 'Nová', title: 'Nový popis' }))
    const wrapper = shallowMount(InternalDocumentDetail, { global: { stubs: { Modal: ModalStub } } })
    await flushPromises()
    actions(wrapper).find(a => a.key === 'edit_text')!.run!()
    await flushPromises()
    await wrapper.get('[data-test="text-note"]').setValue('Nová')
    await wrapper.get('[data-test="text-title"]').setValue('Nový popis')
    await wrapper.get('form#internal-document-text').trigger('submit')
    await flushPromises()
    expect(m.updateText).toHaveBeenCalledWith(7, { note: 'Nová', title: 'Nový popis' })
  })

  it('u stornovaného dokladu nabídne jen poznámku a smazání se zápisem ne', async () => {
    m.get.mockResolvedValue(doc({ status: 'reversed', reversal_entry_id: 56, posted_deletion: undefined }))
    m.updateText.mockResolvedValue(doc({ status: 'reversed', note: 'Proč storno' }))
    const wrapper = shallowMount(InternalDocumentDetail, { global: { stubs: { Modal: ModalStub } } })
    await flushPromises()
    expect(actions(wrapper).find(a => a.key === 'delete_posted')!.show).toBe(false)
    actions(wrapper).find(a => a.key === 'edit_text')!.run!()
    await flushPromises()
    expect(wrapper.find('[data-test="text-title"]').exists()).toBe(false)
    await wrapper.get('[data-test="text-note"]').setValue('Proč storno')
    await wrapper.get('form#internal-document-text').trigger('submit')
    await flushPromises()
    expect(m.updateText).toHaveBeenCalledWith(7, { note: 'Proč storno' })
  })

  it('smazání se zápisem zakáže s důvodem serveru a jinak smaže a vrátí na seznam', async () => {
    m.get.mockResolvedValue(doc({ posted_deletion: { allowed: false, needs_ack: false, code: 'entry_paired', message: 'Spárováno.' } }))
    let wrapper = shallowMount(InternalDocumentDetail, { global: { stubs: { Modal: ModalStub } } })
    await flushPromises()
    const blocked = actions(wrapper).find(a => a.key === 'delete_posted')!
    expect(blocked.disabled).toBe(true)
    expect(blocked.disabledReason).toBe('internal_documents.delete_posted_blocked:{"reason":"Spárováno."}')
    expect(actions(wrapper).find(a => a.key === 'reverse')!.show).toBe(true)

    m.get.mockResolvedValue(doc())
    m.removePosted.mockResolvedValue({ deleted: true, journal_entry_id: 55, number_released: false })
    wrapper = shallowMount(InternalDocumentDetail, { global: { stubs: { Modal: ModalStub } } })
    await flushPromises()
    actions(wrapper).find(a => a.key === 'delete_posted')!.run!()
    await flushPromises()
    await wrapper.get('[data-test="delete-posted-confirm"]').trigger('click')
    await flushPromises()
    expect(m.removePosted).toHaveBeenCalledWith(7, false)
    expect(m.push).toHaveBeenCalledWith({ name: 'accounting-internal-documents' })
  })
  it('Opakovat nabídne jen doklad s kontací a otevře plán se šablonou z dokladu', async () => {
    const empty = shallowMount(InternalDocumentDetail, { global: { stubs: { Modal: ModalStub } } })
    await flushPromises()
    expect(actions(empty).find(a => a.key === 'repeat')!.show).toBe(false)

    m.get.mockResolvedValue(doc({ lines: [
      { account_code: '518000', side: 'debit', amount: 1500 },
      { account_code: '325000', side: 'credit', amount: 1500 },
    ] }))
    const wrapper = shallowMount(InternalDocumentDetail, { global: { stubs: { Modal: ModalStub } } })
    await flushPromises()
    const repeat = actions(wrapper).find(a => a.key === 'repeat')!
    expect(repeat.show).toBe(true)
    expect(wrapper.findComponent(InternalDocumentScheduleModal).exists()).toBe(false)
    repeat.run!()
    await flushPromises()
    expect(wrapper.findComponent(InternalDocumentScheduleModal).props('source'))
      .toEqual({ id: 7, title: 'Syntetický zápočet', document_date: '2099-03-30' })

    wrapper.findComponent(InternalDocumentScheduleModal).vm.$emit('saved')
    await flushPromises()
    expect(m.push).toHaveBeenCalledWith({ name: 'accounting-internal-documents', query: { tab: 'recurring' } })
  })
})
