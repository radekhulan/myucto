import { mount, flushPromises } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const m = vi.hoisted(() => ({
  source: vi.fn(),
  commercial: true,
  mode: 'double_entry',
  noRead: [] as string[],
}))
vi.mock('@/api/accounting', () => ({
  accountingApi: {
    getJournalSource: m.source,
    accountingDocumentPdfUrl: (source: string, id: number) => `/api/accounting/journal/for-document/${source}/${id}/accounting-document.pdf`,
  },
}))
vi.mock('@/api/purchaseInvoices', () => ({ purchaseInvoicesApi: { preview: vi.fn() } }))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ canRead: (key: string) => !m.noRead.includes(key), get hasCommercialFeatures() { return m.commercial } }),
}))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ get currentSupplier() { return { accounting_mode: m.mode } } }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn() }) }))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key }),
}))
import JournalSourceDrawer from '../JournalSourceDrawer.vue'

const base = {
  entry_id: 20, source_type: 'purchase_invoice', source_id: 10, available: true,
  title: 'Synthetic preview', subtitle: null, status: null, currency: 'CZK', fields: [], blocks: [], route: null,
  actions: [
    { key: 'open_detail', permission: 'purchase_invoices', route: { name: 'purchase-invoice-detail', params: { id: 10 } } },
    { key: 'open_original', permission: 'purchase_invoices', href: '/api/purchase-invoices/10/pdf' },
  ],
}
const stubs = {
  Drawer: { template: '<div><slot /></div>' }, ActionBar: { name: 'ActionBar', props: ['actions'], template: '<div />' },
  SourceBlockRenderer: true, JournalRelatedPanel: true, LinkedDocumentsPanel: true,
}

async function actionsFor(summary: Record<string, unknown>) {
  m.source.mockResolvedValue({ ...base, ...summary })
  const wrapper = mount(JournalSourceDrawer, { props: { entryId: 20 }, global: { stubs } })
  await flushPromises()
  const bar = wrapper.findComponent({ name: 'ActionBar' })
  const actions = bar.exists() ? (bar.props('actions') as Array<{ key: string; href?: string; tier: string }>) : []
  wrapper.unmount()
  return actions
}

beforeEach(() => {
  m.source.mockReset()
  m.commercial = true
  m.mode = 'double_entry'
  m.noRead = []
})

describe('JournalSourceDrawer – účetní doklad (PDF)', () => {
  it.each([
    ['purchase_invoice', 'purchase-invoices'],
    ['cash', 'cash-documents'],
    ['other_item', 'other-items'],
  ])('nabídne účetní doklad u %s vedle detailu a originálu', async (type, source) => {
    const actions = await actionsFor({ source_type: type, source_id: 7 })
    expect(actions.map(a => a.key)).toEqual(['open_detail', 'open_original', 'accounting_document'])
    const doc = actions[2]
    expect(doc.href).toBe(`/api/accounting/journal/for-document/${source}/7/accounting-document.pdf`)
    expect(doc.tier).toBe('secondary')
  })

  it('u typu bez účetního dokladu (vydaná faktura, banka) akci nepřidá', async () => {
    expect((await actionsFor({ source_type: 'invoice' })).map(a => a.key)).not.toContain('accounting_document')
    expect((await actionsFor({ source_type: 'bank' })).map(a => a.key)).not.toContain('accounting_document')
  })

  it('bez dostupného náhledu nebo zdroje akci nepřidá', async () => {
    expect((await actionsFor({ available: false })).map(a => a.key)).not.toContain('accounting_document')
    expect((await actionsFor({ source_id: null })).map(a => a.key)).not.toContain('accounting_document')
  })

  it('řídí se stejnými podmínkami jako server: licence, právo účetnictví i modulu a podvojné účetnictví', async () => {
    m.commercial = false
    expect((await actionsFor({})).map(a => a.key)).not.toContain('accounting_document')
    m.commercial = true
    m.noRead = ['accounting']
    expect((await actionsFor({})).map(a => a.key)).not.toContain('accounting_document')
    m.noRead = ['cash']
    expect((await actionsFor({ source_type: 'cash', actions: [] })).map(a => a.key)).not.toContain('accounting_document')
    m.noRead = []
    m.mode = 'tax_evidence'
    expect((await actionsFor({})).map(a => a.key)).not.toContain('accounting_document')
  })

  it('bez jiných akcí je účetní doklad hlavní akcí', async () => {
    const actions = await actionsFor({ actions: [] })
    expect(actions).toHaveLength(1)
    expect(actions[0]).toMatchObject({ key: 'accounting_document', tier: 'primary' })
  })
})
