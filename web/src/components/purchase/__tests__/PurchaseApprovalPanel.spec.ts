import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { PurchaseInvoiceApprovals } from '@/api/purchaseApprovals'
import PurchaseApprovalPanel from '../PurchaseApprovalPanel.vue'

const mocks = vi.hoisted(() => ({ forInvoice: vi.fn() }))
vi.mock('@/api/purchaseApprovals', () => ({ purchaseApprovalsApi: { forInvoice: mocks.forInvoice } }))
vi.mock('vue-i18n', async importOriginal => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ t: (key: string) => key, te: () => true }),
}))

describe('Schvalování na přijatém dokladu', () => {
  it('nabídne ověření blokované cesty, přičemž čekající původní schválení je dál bez této akce', async () => {
    const legacy: PurchaseInvoiceApprovals = { required: true, requirements: [], data: [] }
    const blocked: PurchaseInvoiceApprovals = {
      ...legacy,
      workflow: {
        preview: null,
        runs: [{
          id: 1, round: 1, revision: 1, status: 'blocked', started_at: null, finished_at: null,
          groups: [], issues: [{ key: 'document', code: 'workflow_approver_unavailable' }],
        }],
      },
    }

    mocks.forInvoice.mockResolvedValue(legacy)
    const wrapper = mount(PurchaseApprovalPanel, { props: { invoiceId: 1, approvalStatus: 'pending', refreshKey: 0 } })
    await flushPromises()
    expect(wrapper.emitted('workflow-blocked')).toEqual([[false]])

    mocks.forInvoice.mockResolvedValue(blocked)
    await wrapper.setProps({ refreshKey: 1 })
    await flushPromises()
    expect(wrapper.emitted('workflow-blocked')).toEqual([[false], [true]])
    expect(wrapper.text()).toContain('purchase_approval.workflow.issues.workflow_approver_unavailable')
    expect(wrapper.find('[data-approval-status="blocked"]').exists()).toBe(true)
    wrapper.unmount()
  })
})
