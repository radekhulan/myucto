import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import type { AiOtherItem } from '@/api/aiAssistant'

const m = vi.hoisted(() => ({ preview: vi.fn(), apply: vi.fn() }))
vi.mock('@/api/aiAssistantProposals', () => ({ aiAssistantProposalsApi: { preview: m.preview, apply: m.apply } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn() }) }))
vi.mock('@/composables/useDemoMode', () => ({ useDemoMode: () => ({ blockDemoMutation: () => false }) }))
vi.mock('@/composables/useFormat', () => ({
  formatDate: (value: string) => value,
  formatMoney: (value: number, currency: string) => `${value} ${currency}`,
}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

import AiOtherItemProposal from '../AiOtherItemProposal.vue'

it('keeps the original and converted amounts and applies the saved revision only after confirmation', async () => {
  m.preview.mockResolvedValue({ revision: 'revision', target_id: null, attachment_count: 1 })
  m.apply.mockResolvedValue({ target_id: 77, mode: 'draft', pending_attachment_ids: [], dimension_warnings: [] })
  const confirm = vi.spyOn(window, 'confirm')
  const item: AiOtherItem = {
    side: 'payable', kind: 'loan', title: 'Syntetický EUR úvěr', amount: 100, currency: 'EUR',
    exchange_rate: 25.2, amount_czk: 2520, issued_on: '2098-02-01', due_on: '2098-04-01',
    partner_id: null, partner_ico: null, partner_name: null, variable_symbol: null, account_code: null,
    account_name: null, counter_account_code: null, counter_account_name: null, note: null, unknown_accounts: [],
    installments_valid: true, installments: [
      { due_on: '2098-03-01', amount: 61, principal_amount: 60, interest_amount: 1, fee_amount: 0 },
      { due_on: '2098-04-01', amount: 42, principal_amount: 40, interest_amount: 1, fee_amount: 1 },
    ],
  }
  const wrapper = mount(AiOtherItemProposal, { props: { item, messageId: 9, proposalIndex: 0 }, global: { stubs: ['RouterLink'] } })
  expect(wrapper.text()).toContain('100 EUR')
  expect(wrapper.text()).toContain('2520 CZK')
  expect(wrapper.text()).toContain('other_items.loan_plan.principal')

  confirm.mockReturnValueOnce(false)
  await wrapper.get('[data-test="ai-other-item-create"]').trigger('click')
  await flushPromises()
  expect(m.apply).not.toHaveBeenCalled()

  confirm.mockReturnValueOnce(true)
  await wrapper.get('[data-test="ai-other-item-create"]').trigger('click')
  await flushPromises()
  expect(m.apply).toHaveBeenCalledExactlyOnceWith({ messageId: 9, index: 0, kind: 'other_item' }, 'revision', 'draft')
  expect(wrapper.emitted('created')).toEqual([[77]])
  wrapper.unmount()
  confirm.mockRestore()
})
