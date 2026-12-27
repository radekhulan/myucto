import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { reactive } from 'vue'
import AiProposalBatchReview from '../AiProposalBatchReview.vue'
import type { AiInternalDocument, AiOtherItem } from '@/api/aiAssistant'
import type { AiProposalReference, AiProposalStatus } from '@/api/aiAssistantProposals'

const mocks = vi.hoisted(() => ({ preview: vi.fn(), apply: vi.fn(), confirm: vi.fn(), canWrite: vi.fn(), demo: vi.fn() }))
const supplier = reactive({ currentSupplierId: 1 })
vi.mock('@/api/aiAssistantProposals', () => ({ aiAssistantProposalsApi: { preview: mocks.preview, apply: mocks.apply } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ user: { id: 8 }, canWrite: mocks.canWrite }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => supplier }))
vi.mock('@/composables/useConfirmDialog', () => ({ confirmDialog: mocks.confirm }))
vi.mock('@/composables/useDemoMode', () => ({ useDemoMode: () => ({ blockDemoMutation: mocks.demo }) }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: (value: number) => String(value), formatDate: (value: string) => value }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

const internal = (title: string, extra?: Partial<AiInternalDocument>): AiInternalDocument => ({
  kind: 'other', title, document_date: '2099-01-03', entry_date: '2099-01-03', partner_id: null,
  partner_name: null, partner_ico: null, note: null, balanced: true, unknown_accounts: [], problems: [], postable: true,
  lines: [
    { account_code: '501', account_name: null, side: 'debit', amount: 25, dimensions: [], dimension_labels: [] },
    { account_code: '321', account_name: null, side: 'credit', amount: 25, dimensions: [], dimension_labels: [] },
  ],
  total_debit: 25, total_credit: 25, ...extra,
})
const other = (title: string, extra?: Partial<AiOtherItem>): AiOtherItem => ({
  title, kind: 'other', side: 'payable', partner_id: null, partner_name: null, partner_ico: null, amount: 10, currency: 'CZK',
  issued_on: '2099-01-03', due_on: '2099-02-28', variable_symbol: null, account_code: '325', account_name: null,
  counter_account_code: '502', counter_account_name: null, note: null, installments: [], installments_valid: true,
  unknown_accounts: [], ...extra,
})
const status = (ref: AiProposalReference, extra?: Partial<AiProposalStatus>): AiProposalStatus => ({
  proposal_id: `${ref.messageId}/${ref.kind}/${ref.index}`, revision: `${ref.kind}-${ref.index}`,
  target_kind: ref.kind, target_id: null, mode: null, source_blocked: false, attachment_count: 0,
  pending_attachment_ids: [], dimension_warnings: [], posting_problem: null, ...extra,
})
const options = { global: { stubs: { RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' } } } }
const reference = (index: number, kind: AiProposalReference['kind'] = 'internal_document'): AiProposalReference => ({ messageId: 44, kind, index })

beforeEach(() => {
  vi.resetAllMocks()
  supplier.currentSupplierId = 1
  mocks.canWrite.mockReturnValue(true)
  mocks.preview.mockImplementation(async ref => status(ref))
  mocks.apply.mockImplementation(async ref => status(ref, { target_id: 300 + ref.index, mode: 'draft' }))
  mocks.confirm.mockResolvedValue(true)
  mocks.demo.mockReturnValue(false)
})

describe('Společná kontrola konceptů AI', () => {
  it('nejdřív načte revize, ponechá volbu prázdnou a zapíše jen potvrzené koncepty', async () => {
    const w = mount(AiProposalBatchReview, { ...options, props: {
      internalDocuments: [internal('Návrh A'), internal('Návrh B'), internal('Návrh bez podkladu', { postable: false, problems: ['Chybí účet'] })],
      otherItems: [other('Jiný jednotlivý návrh')], messageId: 44, sourceBlocked: false,
    } })
    expect(mocks.preview).not.toHaveBeenCalled()
    await w.get('[data-test="ai-draft-review"]').trigger('click')
    await flushPromises()
    expect(mocks.preview.mock.calls.flat()).toEqual([reference(0), reference(1)])
    const choices = w.findAll('input[type="checkbox"]')
    expect(choices.map(choice => (choice.element as HTMLInputElement).checked)).toEqual([false, false, false])
    expect(choices[2]?.attributes('disabled')).toBeDefined()
    expect(w.text()).toContain('Chybí účet')
    await choices[1]!.setValue(true)
    mocks.confirm.mockResolvedValueOnce(false)
    await w.get('[data-test="ai-draft-save"]').trigger('click')
    await flushPromises()
    expect(mocks.apply).not.toHaveBeenCalled()
    await w.get('[data-test="ai-draft-save"]').trigger('click')
    await flushPromises()
    expect(mocks.apply.mock.calls).toEqual([[reference(1), 'internal_document-1', 'draft']])
    expect(w.emitted('applied')).toEqual([['internal_document', 1, 301]])
    expect(w.get('a').attributes('href')).toBe('/accounting/internal-documents/301')
    w.unmount()
  })

  it('zobrazí částečný výsledek, uchová id konceptu a po přerušení nejprve ověří serverový stav', async () => {
    const w = mount(AiProposalBatchReview, { ...options, props: {
      internalDocuments: [], otherItems: [other('První doklad'), other('Druhý doklad')], messageId: 44, sourceBlocked: false,
    } })
    const first = reference(0, 'other_item')
    const second = reference(1, 'other_item')
    mocks.apply.mockResolvedValueOnce(status(first, { target_id: 301, mode: 'draft', pending_attachment_ids: [43] }))
    mocks.apply.mockRejectedValueOnce(new Error('Connection interrupted'))
    await w.get('[data-test="ai-draft-review"]').trigger('click')
    await flushPromises()
    for (const choice of w.findAll('input')) await choice.setValue(true)
    await w.get('[data-test="ai-draft-save"]').trigger('click')
    await flushPromises()
    expect(mocks.apply.mock.calls).toEqual([[first, 'other_item-0', 'draft'], [second, 'other_item-1', 'draft']])
    expect(w.text()).toContain('accounting.ai_assistant.apply.attachment_pending')
    expect(w.text()).toContain('accounting.ai_assistant.batch.failed')
    expect(w.emitted('applied')).toEqual([['other_item', 0, 301]])
    mocks.preview.mockResolvedValueOnce(status(second, { target_id: 302, mode: 'draft' }))
    await w.get('[data-test="ai-draft-refresh"]').trigger('click')
    await flushPromises()
    expect(mocks.preview).toHaveBeenLastCalledWith(second)
    expect(w.emitted('applied')).toEqual([['other_item', 0, 301], ['other_item', 1, 302]])
    expect(mocks.apply).toHaveBeenCalledTimes(2)
    w.unmount()
  })

  it('blokuje shodné návrhy, změny ze zdrojového dokladu i přílohy bez práva připojení', async () => {
    mocks.canWrite.mockImplementation(key => key !== 'documents.move')
    mocks.preview.mockImplementation(async ref => status(ref, ref.index === 2 ? { attachment_count: 1 } : { source_blocked: true }))
    const w = mount(AiProposalBatchReview, { ...options, props: {
      internalDocuments: [], otherItems: [other('Duplikát'), other('Duplikát'), other('S přílohou'), other('Má zdroj')], messageId: 44, sourceBlocked: false,
    } })
    await w.get('[data-test="ai-draft-review"]').trigger('click')
    await flushPromises()
    expect(mocks.preview.mock.calls.flat()).toEqual([reference(2, 'other_item'), reference(3, 'other_item')])
    expect(w.findAll('input:disabled')).toHaveLength(4)
    expect(w.text()).toContain('accounting.ai_assistant.batch.duplicate')
    expect(w.text()).toContain('accounting.ai_assistant.batch.attachment_permission')
    expect(w.text()).toContain('accounting.ai_assistant.apply.source_blocked')
    w.unmount()
  })

  it('v demu neotevře potvrzení a po změně firmy nespustí další zápis', async () => {
    const w = mount(AiProposalBatchReview, { ...options, props: {
      internalDocuments: [internal('Doklad A'), internal('Doklad B')], otherItems: [], messageId: 44, sourceBlocked: false,
    } })
    await w.get('[data-test="ai-draft-review"]').trigger('click')
    await flushPromises()
    for (const choice of w.findAll('input')) await choice.setValue(true)
    mocks.demo.mockReturnValueOnce(true)
    await w.get('[data-test="ai-draft-save"]').trigger('click')
    expect(mocks.confirm).not.toHaveBeenCalled()
    let complete!: (result: AiProposalStatus) => void
    mocks.apply.mockImplementationOnce(() => new Promise<AiProposalStatus>(resolve => { complete = resolve }))
    await w.get('[data-test="ai-draft-save"]').trigger('click')
    await flushPromises()
    expect(mocks.apply).toHaveBeenCalledTimes(1)
    supplier.currentSupplierId = 2
    complete(status(reference(0), { target_id: 311, mode: 'draft' }))
    await flushPromises()
    expect(mocks.apply).toHaveBeenCalledTimes(1)
    expect(w.emitted('applied')).toBeUndefined()
    expect(w.findAll('input')).toHaveLength(0)
    w.unmount()
  })
})
