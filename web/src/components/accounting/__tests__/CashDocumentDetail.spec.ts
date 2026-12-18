import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { CashDocument } from '@/api/cash'
import { stubSplitWidth } from '@/components/documents/__tests__/previewSplitTestUtils'

const m = vi.hoisted(() => ({
  canRead: vi.fn(),
  canWrite: vi.fn(),
  repostPlan: vi.fn(),
  prefs: { value: {} as { flags?: Record<string, boolean> } },
  patchPagePrefs: vi.fn(),
}))

vi.mock('@/api/accounting', () => ({ accountingApi: { repostPlan: m.repostPlan } }))

vi.mock('@/composables/useUserPrefs', () => ({
  ensurePrefsLoaded: () => Promise.resolve(),
  getPagePrefs: () => m.prefs,
  patchPagePrefs: m.patchPagePrefs,
}))

// Dimenze (Firma → Dimenze) jsou u firmy vypnuté — jejich komponenty se nevykreslí.
vi.mock('@/composables/useDimensions', () => ({
  useDimensions: () => ({
    enabled: { value: false }, canEdit: { value: false }, loading: { value: false },
    types: { value: [] }, values: { value: [] }, documentTypes: { value: [] },
    valueById: { value: new Map() }, typeById: { value: new Map() },
    load: () => Promise.resolve(), reload: () => Promise.resolve(),
    options: () => [], treeOf: () => [], pathOf: () => [], labelOf: () => '', valueLabel: () => '',
  }),
}))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { payroll_enabled: true } }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: m.canRead, canWrite: m.canWrite }) }))
vi.mock('@/components/documents/AttachmentCheckBadge.vue', () => ({
  default: {
    name: 'AttachmentCheckBadge',
    props: { entityType: String, entityId: Number, canAcknowledge: Boolean },
    template: '<span />',
  },
}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('vue-router', () => ({
  RouterLink: { name: 'RouterLink', props: ['to'], template: '<a><slot /></a>' },
}))
vi.mock('@/composables/useFormat', () => ({ formatDate: (v: string) => v, formatMoney: (v: number) => String(v) }))
vi.mock('@/components/documents/LinkedDocumentsPanel.vue', () => ({
  default: {
    name: 'LinkedDocumentsPanel',
    props: { entityType: String, entityId: Number, uploadable: Boolean, title: String },
    template: '<div />',
  },
}))

import CashDocumentDetail from '@/components/accounting/CashDocumentDetail.vue'

function doc(overrides: Partial<CashDocument> = {}): CashDocument {
  return {
    id: 42, supplier_id: 1, register_id: 1, doc_type: 'out', purpose: 'other', doc_number: 'VPD-2093-0001',
    issue_date: '2093-03-01', tax_date: null, partner_name: null, partner_ic: null, partner_dic: null,
    description: 'Poštovné', total_amount: 250, currency_code: 'CZK', vat_mode: 'none', vat_lines: [],
    invoice_id: null, purchase_invoice_id: null, rule_key: null, counter_account_code: null,
    status: 'posted', journal_entry_id: null, reversal_entry_id: null, created_by: null, created_at: '2093-03-01',
    ...overrides,
  } as CashDocument
}

describe('CashDocumentDetail — přílohy', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.canRead.mockReturnValue(true)
    m.canWrite.mockReturnValue(true)
  })

  it('u pokladního dokladu v podaném období nabídne storno s důvodem', async () => {
    m.repostPlan.mockResolvedValueOnce({ strategy: 'blocked', reason_code: 'repost_vat_filed' })
    const document = doc({ journal_entry_id: 50 })
    const wrapper = mount(CashDocumentDetail, { props: { doc: document, purposeLabel: (p: string) => p } })
    await flushPromises()
    expect(m.repostPlan).toHaveBeenCalledWith('cash-documents', 42)
    expect(wrapper.text()).toContain('accounting.repost.in_place_reasons.repost_vat_filed')
    expect(wrapper.text()).not.toContain('accounting.repost.action')
    await wrapper.findAll('button').find(b => b.text() === 'accounting.repost.use_storno')!.trigger('click')
    expect(wrapper.emitted('reverse')).toEqual([[document]])
  })

  it('nabídne přechod na mzdové platby z výplaty mzdy', () => {
    const wrapper = mount(CashDocumentDetail, { props: { doc: doc({ purpose: 'payroll' }), purposeLabel: (p: string) => p } })
    expect(wrapper.findComponent({ name: 'RouterLink' }).props('to')).toEqual({ name: 'payroll-payments' })
    expect(m.canRead).toHaveBeenCalledWith('payroll.payments')
  })

  it('ukáže odznak porovnání s vytěženou přílohou tohoto dokladu', () => {
    m.canWrite.mockReturnValue(false)
    const wrapper = mount(CashDocumentDetail, { props: { doc: doc(), purposeLabel: (p: string) => p } })

    const badge = wrapper.findComponent({ name: 'AttachmentCheckBadge' })
    expect(badge.exists()).toBe(true)
    expect(badge.props('entityType')).toBe('cash_document')
    expect(badge.props('entityId')).toBe(42)
    expect(badge.props('canAcknowledge')).toBe(false)
    expect(m.canWrite).toHaveBeenCalledWith('cash.document.write')
  })

  it('ukáže sekci Přílohy navázanou na tento pokladní doklad s nahráváním', () => {
    const wrapper = mount(CashDocumentDetail, { props: { doc: doc(), purposeLabel: (p: string) => p } })

    const panel = wrapper.findComponent({ name: 'LinkedDocumentsPanel' })
    expect(panel.exists()).toBe(true)
    expect(panel.props('entityType')).toBe('cash_document')
    expect(panel.props('entityId')).toBe(42)
    expect(panel.props('uploadable')).toBe(true)
    expect(panel.props('title')).toBe('linked_documents.title')
    expect(m.canRead).toHaveBeenCalledWith('documents')
  })

  it('bez práva na Dokumenty sekci nezobrazí', () => {
    m.canRead.mockReturnValue(false)
    const wrapper = mount(CashDocumentDetail, { props: { doc: doc(), purposeLabel: (p: string) => p } })
    expect(wrapper.findComponent({ name: 'LinkedDocumentsPanel' }).exists()).toBe(false)
  })

  it('klik v sekci nezavře rozbalenou kartu (neprobublá)', async () => {
    const outer = vi.fn()
    const wrapper = mount({
      components: { CashDocumentDetail },
      setup: () => ({ outer, d: doc(), label: (p: string) => p }),
      template: '<div @click="outer"><CashDocumentDetail :doc="d" :purpose-label="label" /></div>',
    })
    await wrapper.find('[data-testid="cash-attachments"]').trigger('click')
    expect(outer).not.toHaveBeenCalled()
  })
})

describe('CashDocumentDetail — náhled originálu', () => {
  const pdf = { id: 7, title: 'uctenka.pdf', doc_type: 'pdf' }

  beforeEach(() => {
    vi.clearAllMocks()
    m.canRead.mockReturnValue(true)
    m.canWrite.mockReturnValue(true)
    m.prefs = { value: {} }
  })
  afterEach(() => { vi.restoreAllMocks() })

  async function mountWithDocs(docs: Array<Record<string, unknown>>) {
    const outer = vi.fn()
    const wrapper = mount({
      components: { CashDocumentDetail },
      setup: () => ({ outer, d: doc(), label: (p: string) => p }),
      template: '<div @click="outer"><CashDocumentDetail :doc="d" :purpose-label="label" /></div>',
    })
    await flushPromises()
    wrapper.findComponent({ name: 'LinkedDocumentsPanel' }).vm.$emit('docs', docs)
    await flushPromises()
    return { wrapper, outer }
  }

  it('bez zobrazitelné přílohy přepínač nenabízí', async () => {
    stubSplitWidth(976)
    const { wrapper } = await mountWithDocs([{ id: 8, title: 'smlouva.docx', doc_type: 'docx' }])
    expect(wrapper.find('[data-test="cash-preview-toggle"]').exists()).toBe(false)
  })

  it('otevře přílohu vedle detailu a ruční zavření uloží do agendy pokladny', async () => {
    stubSplitWidth(976)
    const { wrapper } = await mountWithDocs([{ id: 8, title: 'smlouva.docx', doc_type: 'docx' }, pdf])

    expect(wrapper.find('[data-test="document-preview-splitter"]').exists()).toBe(true)
    expect(wrapper.get('iframe').attributes('src')).toContain('/documents/7/preview')

    await wrapper.get('[data-test="cash-preview-toggle"]').trigger('click')
    expect(wrapper.find('iframe').exists()).toBe(false)
    expect(m.patchPagePrefs).toHaveBeenCalledWith('cash_documents', { flags: { preview_open: false } })
  })

  it('v úzké mobilní kartě je náhled pod detailem a klik v něm kartu nezavře', async () => {
    stubSplitWidth(360)
    m.prefs = { value: { flags: { preview_open: true } } }
    const { wrapper, outer } = await mountWithDocs([pdf])

    expect(wrapper.find('[data-test="document-preview-splitter"]').exists()).toBe(false)
    expect(wrapper.findAll('iframe')).toHaveLength(1)
    await wrapper.get('[data-test="document-side-preview"]').trigger('click')
    expect(outer).not.toHaveBeenCalled()
  })
})
