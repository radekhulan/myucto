import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { AiInternalDocument } from '@/api/aiAssistant'

const m = vi.hoisted(() => ({ preview: vi.fn(), apply: vi.fn(), canWrite: vi.fn() }))
vi.mock('@/api/aiAssistantProposals', () => ({ aiAssistantProposalsApi: { preview: m.preview, apply: m.apply } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: m.canWrite }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn() }) }))
vi.mock('@/composables/useDemoMode', () => ({ useDemoMode: () => ({ blockDemoMutation: () => false }) }))
vi.mock('@/composables/useFormat', () => ({
  formatDate: (value: string) => value,
  formatMoney: (value: number) => String(value),
}))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string) => key }),
}))

import AiInternalDocumentProposal from '../AiInternalDocumentProposal.vue'

const stubs = { RouterLink: { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' } }

function proposal(changes: Partial<AiInternalDocument> = {}): AiInternalDocument {
  return {
    kind: 'reclassification', title: 'Přeúčtování 518 na 501', document_date: '2099-09-30', entry_date: '2099-09-30',
    partner_id: null, partner_name: null, partner_ico: null, note: null,
    lines: [
      { account_code: '501', account_name: 'Spotřeba materiálu', side: 'debit', amount: 5000, dimensions: { 3: 7 }, dimension_labels: ['Zakázka: Stavba'] },
      { account_code: '518', account_name: 'Ostatní služby', side: 'credit', amount: 5000, dimensions: [], dimension_labels: [] },
    ],
    total_debit: 5000, total_credit: 5000, balanced: true, unknown_accounts: [], problems: [], postable: true,
    ...changes,
  }
}

describe('AiInternalDocumentProposal', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.canWrite.mockReturnValue(true)
    m.preview.mockResolvedValue({ revision: 'revision', target_id: null, attachment_count: 1 })
    m.apply.mockResolvedValue({ target_id: 77, mode: 'post', pending_attachment_ids: [], dimension_warnings: [] })
    vi.spyOn(window, 'confirm').mockReturnValue(true)
  })

  it('potvrdí uloženou revizi interního dokladu', async () => {
    const wrapper = mount(AiInternalDocumentProposal, { props: { doc: proposal(), messageId: 11, proposalIndex: 2 }, global: { stubs } })
    await wrapper.get('[data-test="ai-internal-document-post"]').trigger('click')
    await flushPromises()

    const reference = { messageId: 11, index: 2, kind: 'internal_document' }
    expect(m.preview).toHaveBeenCalledExactlyOnceWith(reference)
    expect(m.apply).toHaveBeenCalledExactlyOnceWith(reference, 'revision', 'post')
    expect(wrapper.emitted('created')).toEqual([[77]])
    expect(wrapper.get('[data-test="ai-internal-document-open"]').attributes('data-to')).toContain('accounting-internal-document-detail')
  })

  it('bez práva zaúčtovat nabídne jen koncept', async () => {
    m.canWrite.mockImplementation((perm: string) => perm !== 'accounting.journal.post')
    const wrapper = mount(AiInternalDocumentProposal, { props: { doc: proposal(), messageId: 11, proposalIndex: 2 }, global: { stubs } })
    expect(wrapper.find('[data-test="ai-internal-document-post"]').exists()).toBe(false)
    await wrapper.get('[data-test="ai-internal-document-draft"]').trigger('click')
    await flushPromises()
    expect(m.apply).toHaveBeenCalledExactlyOnceWith({ messageId: 11, index: 2, kind: 'internal_document' }, 'revision', 'draft')
  })

  it('nálezy serverové kontroly i chybějící právo založení zablokují', async () => {
    const blocked = mount(AiInternalDocumentProposal, {
      props: { messageId: 11, proposalIndex: 2, doc: proposal({ postable: false, problems: ['Strany MD a D se neshodují.'] }) }, global: { stubs },
    })
    expect(blocked.get('[data-test="ai-internal-document-problems"]').text()).toContain('Strany MD a D se neshodují.')
    expect(blocked.get('[data-test="ai-internal-document-draft"]').attributes('disabled')).toBeDefined()

    m.canWrite.mockReturnValue(false)
    const noRight = mount(AiInternalDocumentProposal, { props: { doc: proposal(), messageId: 11, proposalIndex: 2 }, global: { stubs } })
    expect(noRight.get('[data-test="ai-internal-document-draft"]').attributes('disabled')).toBeDefined()
    expect(noRight.text()).toContain('accounting.ai_assistant.internal_document.no_permission')
    await noRight.get('[data-test="ai-internal-document-draft"]').trigger('click')
    expect(m.apply).not.toHaveBeenCalled()
  })

  it('použitý návrh z historie ukáže odkaz na doklad', () => {
    const wrapper = mount(AiInternalDocumentProposal, { props: { doc: proposal(), appliedId: 55 }, global: { stubs } })
    expect(wrapper.find('[data-test="ai-internal-document-draft"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="ai-internal-document-open"]').attributes('data-to')).toContain('55')
  })
})
