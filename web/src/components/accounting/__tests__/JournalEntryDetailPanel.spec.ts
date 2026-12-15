import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import JournalEntryDetailPanel from '../JournalEntryDetailPanel.vue'
import type { JournalEntryDetail } from '@/api/accounting'

vi.mock('@/composables/useFormat', () => ({ formatDate: (v: string) => v, formatMoney: (v: number) => String(v) }))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string) => key }),
}))

const stub = (name: string) => ({ name, template: `<div data-test="${name}" />` })
const stubs = {
  JournalLinesTable: stub('lines-table'),
  JournalLineDimensionsEditor: true,
  JournalRelatedPanel: true,
  OtherItemSourceContext: true,
  InternalDocumentJournalContext: true,
  WhyPanel: true,
  CollapsibleSection: true,
  RepostModal: true,
  WorkspaceTeleport: true,
  RouterLink: true,
  LinkedDocumentsPanel: { name: 'LinkedDocumentsPanel', props: ['entityType', 'entityId'], template: '<div data-test="source-docs" />' },
}

function detail(extra: Partial<JournalEntryDetail> = {}): JournalEntryDetail {
  return {
    id: 5, supplier_id: 1, period_id: 1, entry_date: '2026-01-02', document_date: null, document_no: null, description: null,
    source_type: 'manual', source_id: null, posted_at: '2026-01-02', posted_by: 1, reversed_by: null, row_version: 1,
    created_at: '2026-01-02', updated_at: '2026-01-02', lines: [],
    ...extra,
  } as JournalEntryDetail
}

function mountPanel(d: JournalEntryDetail, canWrite = false) {
  return mount(JournalEntryDetailPanel, {
    props: { detail: d, relatedKey: 0, canWrite, canDelete: false, canDeletePair: false, dateFrom: '', dateTo: '' },
    global: { stubs },
  })
}

describe('JournalEntryDetailPanel', () => {
  it('složený zápis ukáže tabulku řádků', () => {
    const w = mountPanel(detail())
    expect(w.find('[data-test="lines-table"]').exists()).toBe(true)
    w.unmount()
  })

  it('zápis po dvojicích tabulku řádků neduplikuje', () => {
    const w = mountPanel(detail({
      pairs: [{ pair_no: 1, debit_line_id: 1, credit_line_id: 2, debit_account_code: '311', credit_account_code: '602', amount: 100 }],
    }))
    expect(w.find('[data-test="lines-table"]').exists()).toBe(false)
    w.unmount()
  })

  it('ruční zápis jde stornovat', () => {
    const w = mountPanel(detail(), true)
    expect(w.findAll('button').some(b => b.text().includes('accounting.journal.reverse'))).toBe(true)
    w.unmount()
  })

  it.each([
    ['closing', 12],
    ['closing', null],
    ['opening', 13],
  ])('zápis zdroje %s (source_id %s) storno nenabízí, vrací ho průvodce uzávěrkou', (source, sourceId) => {
    const w = mountPanel(detail({ source_type: source, source_id: sourceId }), true)
    expect(w.findAll('button').some(b => b.text().includes('accounting.journal.reverse'))).toBe(false)
    w.unmount()
  })

  it('převzaté otevření z migrace (bez source_id) jde stornovat', () => {
    const w = mountPanel(detail({ source_type: 'opening', source_id: null }), true)
    expect(w.findAll('button').some(b => b.text().includes('accounting.journal.reverse'))).toBe(true)
    w.unmount()
  })

  it.each([
    ['invoice', 'invoice'],
    ['bank', 'bank_transaction'],
    ['other_item', 'other_item'],
  ])('zápis zdroje %s ukáže přílohy zdrojového dokladu %s', (source, entityType) => {
    const w = mount(JournalEntryDetailPanel, {
      props: { detail: detail({ source_type: source, source_id: 44 }), relatedKey: 0, canWrite: false, canDelete: false, canDeletePair: false, dateFrom: '', dateTo: '' },
      global: { stubs: { ...stubs, CollapsibleSection: { template: '<div><slot /></div>' }, JournalEntryExtras: true } },
    })
    const panel = w.findAllComponents({ name: 'LinkedDocumentsPanel' }).find(p => p.props('entityType') !== 'journal_entry')
    expect(panel?.exists()).toBe(true)
    if (!panel) return
    expect(panel.props('entityType')).toBe(entityType)
    expect(panel.props('entityId')).toBe(44)
    w.unmount()
  })
})
