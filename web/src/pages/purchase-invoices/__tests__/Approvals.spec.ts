import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import type { PurchaseApprovalRow } from '@/api/purchaseApprovals'

const m = vi.hoisted(() => ({
  list: vi.fn(),
  count: vi.fn(),
  countSummary: vi.fn(),
  workQueue: vi.fn(),
  discussion: vi.fn(),
  changeDiscussion: vi.fn(),
  recurringReview: vi.fn(),
  handoff: vi.fn(),
  switchTo: vi.fn(),
  orderList: vi.fn(),
  clientRequests: vi.fn(),
  messageWorkload: vi.fn(),
  decide: vi.fn(),
  remind: vi.fn(),
  toastSuccess: vi.fn(),
  toastError: vi.fn(),
  accountant: false,
  personalAccess: true,
  stockAccess: false,
  routeQuery: {} as Record<string, string>,
}))

vi.mock('@/api/purchaseApprovals', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/api/purchaseApprovals')>()),
  purchaseApprovalsApi: {
    list: m.list, count: m.count, countSummary: m.countSummary, workQueue: m.workQueue, decide: m.decide, remind: m.remind,
    discussion: m.discussion, changeDiscussion: m.changeDiscussion, recurringReview: m.recurringReview, handoff: m.handoff,
  },
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    user: { id: 7 },
    canRead: (key: string) => key === 'purchase_invoices.approve' ? m.personalAccess : key === 'stock' ? m.stockAccess : true,
    canWrite: (key: string) => key === 'purchase_invoices' ? m.accountant : true,
  }),
}))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({
  hasMultiple: true, currentSupplierId: 1,
  currentSupplier: { stock_enabled: true },
  availableSuppliers: [{ id: 1, company_name: 'Firma Alfa' }, { id: 2, company_name: 'Firma Beta' }, { id: 3, company_name: 'Firma Gama' }],
}) }))
vi.mock('@/composables/useSupplierSwitch', () => ({ useSupplierSwitch: () => ({ switching: false, switchTo: m.switchTo }) }))
vi.mock('@/api/documentRequests', () => ({ documentRequestsApi: { list: m.clientRequests } }))
vi.mock('@/api/purchaseOrders', () => ({ purchaseOrdersApi: { list: m.orderList } }))
vi.mock('@/api/companyMessageWorkload', () => ({
  fetchCompanyMessageWorkload: m.messageWorkload, companyMessageWorkloadPath: (filter: string) => '/documents/messages?workflow=' + filter,
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.toastSuccess, error: m.toastError }) }))
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ t: (key: string) => key, te: () => true, locale: { value: 'cs' } }),
}))
vi.mock('vue-router', () => ({
  RouterLink: { name: 'RouterLink', props: ['to'], template: '<a><slot /></a>' },
  useRoute: () => ({ query: m.routeQuery }),
}))

import Approvals from '@/pages/purchase-invoices/Approvals.vue'
import PurchaseApprovalDiscussion from '@/components/purchase/PurchaseApprovalDiscussion.vue'
import RecurringPurchaseReview from '@/components/purchase/RecurringPurchaseReview.vue'
import ApprovalCompanyOverview from '@/components/purchase/ApprovalCompanyOverview.vue'
import ApprovalOtherWork from '@/components/purchase/ApprovalOtherWork.vue'

function row(id: number, approverId: number, status: PurchaseApprovalRow['status'] = 'pending'): PurchaseApprovalRow {
  return {
    id, purchase_invoice_id: 100 + id, round: 1, status, amount_czk: 1000,
    dimension_value: { id: 5, code: 'PROVOZ', name: 'Provoz', type_name: 'Středisko' },
    approver: { id: approverId, name: 'Jana Syntetická', email: 'jana@example.test' },
    requested_at: '2026-09-01', decided_at: null, decided_via: null, comment: null,
    invoice: {
      id: 100 + id, document_number: `FP${id}`, supplier_name: 'Dodavatel s.r.o.', issue_date: '2026-09-01', due_date: '2026-09-15',
      total_without_vat: 1000, total_with_vat: 1210, currency: 'CZK', has_pdf: true, status: 'draft', approval_status: 'pending',
    },
  }
}

const stubs = { Modal: { template: '<div><slot /><slot name="footer" /></div>' } }

describe('Approvals.vue', () => {
  beforeEach(() => {
    for (const fn of [
      m.list, m.count, m.countSummary, m.workQueue, m.decide, m.remind, m.discussion, m.changeDiscussion, m.recurringReview,
      m.handoff, m.switchTo, m.orderList, m.clientRequests, m.messageWorkload, m.toastSuccess, m.toastError,
    ]) fn.mockReset()
    m.accountant = false
    m.personalAccess = true
    m.stockAccess = false
    m.routeQuery = {}
    m.count.mockResolvedValue(0)
    m.countSummary.mockResolvedValue({ pending: 0, workflow_enabled: false })
    m.list.mockResolvedValue({ data: [row(1, 7), row(2, 99)], meta: { total: 2, page: 1, pages: 1 } })
    m.workQueue.mockResolvedValue({
      data: [{
        id: 21, document_number: 'FP021', supplier_name: 'Nový dodavatel', case_status: 'blocked',
        document_kind: 'invoice', total_with_vat: 1210, total_without_vat: 1000, currency: 'CZK',
        issues: [{ code: 'workflow_no_matching_rule' }], tasks: [],
        due_date: '2026-09-01', since: '2026-08-28', overdue: true, age_days: 4,
      }],
      meta: { total: 1, page: 1, pages: 1 }, insights: null,
    })
  })

  it('schvalovateli ukáže akce jen u jeho dokladů a načte scope=mine', async () => {
    const wrapper = mount(Approvals, { global: { stubs } })
    await flushPromises()
    expect(m.list).toHaveBeenCalledWith({ status: 'pending', scope: 'mine', page: 1 })
    expect(wrapper.find('[data-test="approval-row-1"] [data-test="approval-approve"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="approval-row-2"] [data-test="approval-approve"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="approvals-scope"]').exists()).toBe(false)
  })

  it('účetní bez schvalovacího práva otevře výjimky a filtruje i doklad bez žádosti', async () => {
    m.accountant = true
    m.personalAccess = false
    m.countSummary.mockResolvedValue({ pending: 0, workflow_enabled: true, managed_enabled: true, can_work_queue: true })
    const wrapper = mount(Approvals, { global: { stubs } })
    await flushPromises()
    expect(m.list).not.toHaveBeenCalled()
    expect(wrapper.find('[data-test="approvals-tab-pending"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="work-queue-case-21"]').text()).toContain('FP021')
    await wrapper.get('[data-test="work-queue-dimensions"]').setValue('without')
    await flushPromises()
    expect(m.workQueue).toHaveBeenLastCalledWith(expect.objectContaining({ state: 'intervention', dimensions: 'without', page: 1 }))
  })

  it('řízený režim ukáže schvalovateli jen osobní úkol a na mobilu obě částky i splatnost', async () => {
    m.countSummary.mockResolvedValue({ pending: 1, workflow_enabled: true, managed_enabled: true, can_work_queue: false })
    const wrapper = mount(Approvals, { global: { stubs } })
    await flushPromises()
    expect(wrapper.find('[data-test="approvals-tab-intervention"]').exists()).toBe(false)
    const card = wrapper.get('[data-test="approval-card-1"]')
    expect(card.text()).toContain('flow_inbox.approval_base')
    expect(card.text()).toContain('flow_inbox.gross_amount')
    expect(card.text()).toContain('flow_inbox.due_on')
    expect(card.get('[data-test="approval-card-approve"]').text()).toBe('flow_inbox.approve_share')
  })

  it('předání nastavenému zástupu vyžádá důvod a znovu načte frontu', async () => {
    m.accountant = true
    m.countSummary.mockResolvedValue({ pending: 0, workflow_enabled: true, managed_enabled: true, can_work_queue: true })
    m.workQueue.mockResolvedValue({
      data: [{
        id: 21, document_number: 'FP021', supplier_name: 'Nový dodavatel', case_status: 'waiting',
        document_kind: 'invoice', total_with_vat: 1210, total_without_vat: 1000, currency: 'CZK', issues: [],
        due_date: '2026-09-01', since: '2026-08-28', overdue: true, age_days: 4,
        tasks: [{ id: 123, user_id: 7, name: 'Jana', step: 'Finance', supports_handoff: true }],
      }],
      meta: { total: 1, page: 1, pages: 1 }, insights: null,
    })
    m.handoff.mockResolvedValue({ id: 124, previous_user_id: 7, user_id: 8 })
    const wrapper = mount(Approvals, { global: { stubs } })
    await flushPromises()
    await wrapper.get('[data-test="approvals-tab-waiting"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="work-queue-handoff"]').trigger('click')
    expect(wrapper.get('[data-test="work-queue-handoff-confirm"]').attributes('disabled')).toBeDefined()
    await wrapper.get('[data-test="work-queue-handoff-reason"]').setValue('Dovolená')
    await wrapper.get('[data-test="work-queue-handoff-form"]').trigger('submit')
    await flushPromises()
    expect(m.handoff).toHaveBeenCalledWith(123, 'Dovolená')
    expect(m.workQueue).toHaveBeenCalledTimes(2)
  })

  it('schvalovatel pošle interní otázku bez výběru adresáta, účetní ji vidí ve své frontě', async () => {
    const empty = { data: [], can_ask: true, assignees: [], next_before: null }
    m.discussion.mockResolvedValue(empty)
    m.changeDiscussion.mockResolvedValue({
      ...empty, data: [{ id: 2, asked_by: 'Jana', question: 'Kde je dodací list?', target_accounting: true }],
    })
    const wrapper = mount(PurchaseApprovalDiscussion, { props: { invoiceId: 321 } })
    await flushPromises()
    await wrapper.get('[data-test="discussion-ask"]').trigger('click')
    await wrapper.get('[data-test="discussion-question"]').setValue('Kde je dodací list?')
    await wrapper.get('[data-test="discussion-ask-form"]').trigger('submit')
    await flushPromises()
    expect(m.changeDiscussion).toHaveBeenCalledWith(321, { action: 'ask', message: 'Kde je dodací list?', assignee_id: undefined })
    expect(wrapper.text()).toContain('Kde je dodací list?')
  })

  it('kontrola opakovaného výdaje načte zdrojové doklady a odešle limit jen jako GET parametr', async () => {
    m.recurringReview.mockResolvedValue({
      currency: 'CZK', period_start: '2026-09-01', period_total: 2420, other_period_documents: 1,
      payment_account_changed: true, over_limit: true, limit: 2000, possible_duplicates: [
        { id: 116, document_number: 'FP116', issue_date: '2026-09-05', total_with_vat: 1210 },
      ],
      split_signal: {
        rule_id: 1, rule_name: 'Nad 1 000 Kč', threshold_czk: 1000, combined_base_czk: 1900,
        related: [{ id: 117, document_number: 'FP117', issue_date: '2026-09-06', total_without_vat: 950 }],
      },
    })
    const wrapper = mount(RecurringPurchaseReview, { props: { invoiceId: 321 } })
    await wrapper.get('button').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('FP116')
    expect(wrapper.text()).toContain('FP117')
    expect(wrapper.text()).toContain('flow_inbox.recurring.account_changed')
    await wrapper.get('input').setValue('2000')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(m.recurringReview).toHaveBeenLastCalledWith(321, '2000')
  })

  it('přehled firem zobrazí údaje jen pro scope potvrzený serverem a přepne přes společnou službu', async () => {
    m.countSummary.mockImplementation(async (id: number) => ({
      supplier_id: id === 3 ? 2 : id, pending: id, workflow_enabled: true, managed_enabled: true,
    }))
    const wrapper = mount(ApprovalCompanyOverview)
    await flushPromises()
    expect(wrapper.text()).toContain('Firma Alfa')
    expect(wrapper.text()).toContain('Firma Beta')
    expect(wrapper.text()).not.toContain('Firma Gama')
    await wrapper.findAll('button')[1]?.trigger('click')
    expect(m.switchTo).toHaveBeenCalledWith(2, '/purchase-approvals')
  })

  it('výslovný výběr klientské žádosti odesílá jen její ID mimo interní text', async () => {
    const empty = { data: [], can_ask: true, assignees: [], next_before: null, can_link_client_requests: true, client_requests: [] }
    const clientRequest = { id: 12, description: 'Nahrajte dodací list', status: 'requested' }
    m.discussion.mockResolvedValue(empty)
    m.clientRequests.mockResolvedValue([clientRequest])
    m.changeDiscussion.mockResolvedValue({ ...empty, client_requests: [clientRequest] })
    const wrapper = mount(PurchaseApprovalDiscussion, { props: { invoiceId: 321 } })
    await flushPromises()
    expect(m.clientRequests).not.toHaveBeenCalled()
    await wrapper.get('[data-test="discussion-link-client-request"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="discussion-client-request"]').setValue('12')
    await wrapper.get('[data-test="discussion-link-client-form"]').trigger('submit')
    await flushPromises()
    expect(m.changeDiscussion).toHaveBeenCalledWith(321, { action: 'link_client_request', document_request_id: 12 })
    expect(wrapper.text()).toContain('Nahrajte dodací list')
  })

  it('odkaz interního upozornění otevře příslušný dotaz až po ověření oběhu', async () => {
    m.routeQuery = { question_invoice: '321' }
    m.countSummary.mockResolvedValue({ pending: 0, workflow_enabled: true, managed_enabled: true, can_work_queue: false })
    m.discussion.mockResolvedValue({ data: [], can_ask: false, assignees: [], next_before: null })
    const wrapper = mount(Approvals, { global: { stubs } })
    await flushPromises()
    expect(m.discussion).toHaveBeenCalledWith(321, undefined)
    expect(wrapper.find('[data-test="workflow-discussion"]').exists()).toBe(true)
  })

  it('další agendy načítá podle existujících práv a zobrazí jen skutečně čekající objednávky', async () => {
    m.clientRequests.mockResolvedValue([{ id: 22, description: 'Potvrzení od klienta' }])
    m.messageWorkload.mockResolvedValue({ action_required: 1 })
    m.orderList.mockResolvedValue({ total: 1, items: [
      { id: 15, order_number: 'OBJ15', vendor_name: 'Dodavatel', approval_status: 'pending' },
      { id: 16, order_number: 'OBJ16', vendor_name: 'Dodavatel', approval_status: 'approved' },
    ] })
    const denied = mount(ApprovalOtherWork)
    await flushPromises()
    expect(denied.text()).toContain('Potvrzení od klienta')
    expect(m.orderList).not.toHaveBeenCalled()
    m.stockAccess = true
    const allowed = mount(ApprovalOtherWork)
    await flushPromises()
    expect(m.orderList).toHaveBeenCalledWith({ approval_pending: true, limit: 8, state: 'draft' })
    expect(allowed.text()).toContain('OBJ15')
    expect(allowed.text()).not.toContain('OBJ16')
  })

  it('účetní má přepínač Moje / Vše a tlačítko Připomenout', async () => {
    m.accountant = true
    const wrapper = mount(Approvals, { global: { stubs } })
    await flushPromises()
    expect(wrapper.find('[data-test="approvals-scope"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="approval-row-2"] [data-test="approval-remind"]').exists()).toBe(true)
    await wrapper.get('[data-test="approvals-scope-all"]').trigger('click')
    await flushPromises()
    expect(m.list).toHaveBeenLastCalledWith({ status: 'pending', scope: 'all', page: 1 })
  })

  it('schválení volá decide(approve) a přenačte seznam', async () => {
    m.decide.mockResolvedValue({ ...row(1, 7, 'approved'), invoice_approval_status: 'pending' })
    const wrapper = mount(Approvals, { global: { stubs } })
    await flushPromises()
    await wrapper.get('[data-test="approval-row-1"] [data-test="approval-approve"]').trigger('click')
    await flushPromises()
    expect(m.decide).toHaveBeenCalledWith(1, { decision: 'approve' })
    expect(m.toastSuccess).toHaveBeenCalledWith('purchase_approval.toast.approved')
    expect(m.list).toHaveBeenCalledTimes(2)
  })

  it('zamítnutí bez důvodu nic neodešle, s důvodem pošle comment', async () => {
    m.decide.mockResolvedValue({ ...row(1, 7, 'rejected'), invoice_approval_status: 'rejected' })
    const wrapper = mount(Approvals, { global: { stubs } })
    await flushPromises()
    await wrapper.get('[data-test="approval-row-1"] [data-test="approval-reject"]').trigger('click')
    await wrapper.get('[data-test="approval-reject-confirm"]').trigger('click')
    await flushPromises()
    expect(m.decide).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('purchase_approval.reject_dialog.reason_required')

    await wrapper.get('[data-test="approval-reject-reason"]').setValue('Špatné středisko')
    await wrapper.get('[data-test="approval-reject-confirm"]').trigger('click')
    await flushPromises()
    expect(m.decide).toHaveBeenCalledWith(1, { decision: 'reject', comment: 'Špatné středisko' })
    expect(m.toastSuccess).toHaveBeenCalledWith('purchase_approval.toast.rejected')
  })

  it('vrátí doklad z aktivního kroku k doplnění pouze s důvodem', async () => {
    const workflowRow: PurchaseApprovalRow = {
      ...row(1, 7), dimension_value: null,
      workflow_step: { name: 'Kontrola financí', stage: 1, mode: 'any' },
    }
    m.list.mockResolvedValue({
      data: [workflowRow, row(2, 7)], meta: { total: 2, page: 1, pages: 1 },
    })
    m.decide.mockResolvedValue({ ...workflowRow, status: 'returned', invoice_approval_status: 'rejected' })
    const wrapper = mount(Approvals, { global: { stubs } })
    await flushPromises()

    expect(wrapper.get('[data-test="approval-row-1"]').text()).toContain('Kontrola financí')
    expect(wrapper.get('[data-test="approval-row-2"]').find('[data-test="approval-return"]').exists()).toBe(false)
    await wrapper.get('[data-test="approval-row-1"] [data-test="approval-return"]').trigger('click')
    await wrapper.get('[data-test="approval-reject-confirm"]').trigger('click')
    expect(m.decide).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('purchase_approval.workflow.return_reason_required')

    await wrapper.get('[data-test="approval-reject-reason"]').setValue('Doplňte objednávku.')
    await wrapper.get('[data-test="approval-reject-confirm"]').trigger('click')
    await flushPromises()
    expect(m.decide).toHaveBeenCalledWith(1, { decision: 'return', comment: 'Doplňte objednávku.' })
    expect(m.toastSuccess).toHaveBeenCalledWith('purchase_approval.workflow.returned_toast')
  })

  it('karta na telefonu nabízí Schválit a Zamítnout jako první velká tlačítka', async () => {
    m.decide.mockResolvedValue({ ...row(1, 7, 'approved'), invoice_approval_status: 'approved' })
    const wrapper = mount(Approvals, { global: { stubs } })
    await flushPromises()
    const actions = wrapper.get('[data-test="approval-card-1"] [data-test="approval-card-actions"]')
    expect(actions.classes()).toEqual(expect.arrayContaining(['max-md:grid', 'max-md:grid-cols-2', 'max-md:[&>*]:h-10']))
    const approve = actions.get('[data-test="approval-card-approve"]')
    expect(approve.classes()).toContain('max-md:order-1')
    expect(actions.get('[data-test="approval-card-reject"]').classes()).toContain('max-md:order-2')
    expect(wrapper.find('[data-test="approval-card-2"] [data-test="approval-card-approve"]').exists()).toBe(false)
    await approve.trigger('click')
    await flushPromises()
    expect(m.decide).toHaveBeenCalledWith(1, { decision: 'approve' })
    await wrapper.get('[data-test="approval-card-1"] [data-test="approval-card-reject"]').trigger('click')
    expect(wrapper.find('[data-test="approval-reject-dialog"]').exists()).toBe(true)
  })

  it('filtry drží na telefonu v jednom řádku, přepínač rozsahu s ikonou i popiskem', async () => {
    m.accountant = true
    const wrapper = mount(Approvals, { global: { stubs } })
    await flushPromises()
    expect(wrapper.get('[data-test="approvals-filters"]').classes()).toContain('max-md:flex-nowrap')
    const all = wrapper.get('[data-test="approvals-scope-all"]')
    expect(all.classes()).toContain('max-md:h-10')
    expect(all.attributes('title')).toBe('purchase_approval.scope.all')
    expect(all.get('span').classes()).not.toContain('max-md:sr-only')
    expect(all.get('span').text()).toBe('purchase_approval.scope.all')
  })
})
