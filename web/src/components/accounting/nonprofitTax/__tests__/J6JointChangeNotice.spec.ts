import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { J6JointChange } from '@/api/nonprofitTaxJ6Types'
import J6AssessmentWorkspace from '../J6AssessmentWorkspace.vue'
import J6JointChangeNotice from '../J6JointChangeNotice.vue'

const api = vi.hoisted(() => ({
  periodSummary: vi.fn(), history: vi.fn(), currentDraft: vi.fn(), draftSource: vi.fn(),
  openDraft: vi.fn(), resetDraft: vi.fn(), pinLegalProfile: vi.fn(), preview: vi.fn(),
  restorePreview: vi.fn(), restorePreviewPage: vi.fn(), restore: vi.fn(), proposals: vi.fn(), resolveProposals: vi.fn(),
}))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: api }))
vi.mock('@/api/nonprofitTaxPeriodFunding', () => ({ nonprofitTaxPeriodFundingApi: { missing: () => Promise.resolve({ count: 0, hash: null, rows: [], entries: [], next: null, head: 0 }) } }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: () => Promise.resolve([]) } }))
vi.mock('@/api/dimensions', () => ({ dimensionsApi: { overview: () => Promise.resolve({ enabled: true, group: null, types: [], values: [] }) } }))
vi.mock('vue-router', () => ({ useRoute: () => ({ query: {} }), useRouter: () => ({ replace: () => Promise.resolve() }),
  RouterLink: { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' } }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key,
  te: () => false, locale: { value: 'cs' } }) }))

const RouterLink = { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' }
const ActionBar = { props: ['actions'], template: '<div />' }

const joint: J6JointChange = {
  reason: 'account', remedy: 'rebook', role: 'source', batch_id: 41, allocation_date: '2026-06-30', allocation_reason: 'Synthetic allocation',
  cancellation_date: '2027-01-05', line_id: 501, line_ids: [501], entry_id: 77, entry_date: '2026-06-01', document_label: 'SYN-2026-1',
  expected: { account_code: '518', side: 'debit', amount: '100.00' }, actual: { account_code: '501', side: 'debit', amount: '100.00' },
}

describe('J6 joint allocation change notice', () => {
  it('names the allocation and source entry and links the entry, the allocation and the repost back', () => {
    const w = mount(J6JointChangeNotice, { props: { joint }, global: { stubs: { RouterLink } } })
    expect(w.text()).toContain('"reason":"Synthetic allocation"')
    expect(w.text()).toContain('nonprofitTaxJ6.jointChange.cancelled')
    expect(w.text()).toContain('"label":"SYN-2026-1"')
    expect(w.text()).toContain('"account":"518"')
    expect(w.text()).toContain('"account":"501"')
    expect(JSON.parse(w.get('[data-test=joint-change-entry]').attributes('data-to')!)).toEqual({ name: 'accounting-journal', query: { entry_id: '77' } })
    expect(JSON.parse(w.get('[data-test=joint-change-allocation]').attributes('data-to')!)).toEqual({ name: 'accounting-joint-allocations', query: { batch: '41' } })
    expect(JSON.parse(w.get('[data-test=joint-change-rebook]').attributes('data-to')!)).toEqual({ name: 'accounting-journal-rebook',
      query: { from_account: '501', to_account: '518', date_from: '2026-06-01', date_to: '2026-06-01' } })
  })

  it('offers no repost when the line cannot be restored and no entry link when the entry is gone', () => {
    const w = mount(J6JointChangeNotice, { props: { joint: { ...joint, reason: 'missing', remedy: 'support', entry_id: null, actual: null } },
      global: { stubs: { RouterLink } } })
    expect(w.find('[data-test=joint-change-rebook]').exists()).toBe(false)
    expect(w.find('[data-test=joint-change-entry]').exists()).toBe(false)
    expect(w.find('[data-test=joint-change-allocation]').exists()).toBe(true)
    expect(w.text()).toContain('nonprofitTaxJ6.jointChange.missing')
  })
})

describe('J6 workspace with a changed joint allocation source', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    api.history.mockResolvedValue({ head: { assessment_id: null, revision_no: 0, status: null, legal_status: { kind: null, unprovable: false, conflict: null, manual: false } }, rows: [], after: null })
    api.currentDraft.mockResolvedValue({ draft: null, capabilities: null, legal_profile: null })
  })

  it('shows the remedy in the user language and the allocation with links instead of the server text', async () => {
    api.periodSummary.mockRejectedValue({ response: { status: 409, data: { error: { code: 'nonprofit_tax_joint_changed', message: 'Serverová hláška', joint } } } })
    const w = mount(J6AssessmentWorkspace, { props: { supplierId: 1, periodId: 7, canManage: true, reloadKey: 0 },
      global: { stubs: { RouterLink, ActionBar, J6SourceFindings: true } } })
    await flushPromises()
    expect(w.get('[role=alert]').text()).toBe('nonprofitTaxJ6.jointChange.rebookIntro')
    expect(w.find('[data-test=joint-change]').exists()).toBe(true)
    expect(w.find('[data-test=joint-change-rebook]').exists()).toBe(true)
  })

  it('keeps the server message for a joint change without details', async () => {
    api.periodSummary.mockRejectedValue({ response: { status: 409, data: { error: { code: 'nonprofit_tax_joint_changed', message: 'Serverová hláška' } } } })
    const w = mount(J6AssessmentWorkspace, { props: { supplierId: 1, periodId: 7, canManage: true, reloadKey: 0 },
      global: { stubs: { RouterLink, ActionBar, J6SourceFindings: true } } })
    await flushPromises()
    expect(w.get('[role=alert]').text()).toBe('Serverová hláška')
    expect(w.find('[data-test=joint-change]').exists()).toBe(false)
  })
})
