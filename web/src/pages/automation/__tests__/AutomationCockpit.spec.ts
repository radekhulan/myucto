import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { reactive } from 'vue'

const m = vi.hoisted(() => ({ supplier: {} as any, automation: {} as any, route: {} as any, feed: vi.fn(), stats: vi.fn(), approve: vi.fn(), success: vi.fn() }))
vi.mock('@/api/automation', () => ({ automationApi: { feed: m.feed, stats: m.stats, approve: m.approve } }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => m.supplier }))
vi.mock('@/stores/automation', () => ({ useAutomationStore: () => m.automation }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => false, clearPermissions: vi.fn(), refresh: vi.fn() }) }))
vi.mock('vue-router', () => ({ useRoute: () => m.route, useRouter: () => ({ replace: vi.fn() }) }))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ locale: { value: 'cs' }, t: (key: string, params?: { md: string; d: string }) => key === 'automation.undo_toast' ? `${params?.md}/${params?.d}` : key }),
}))
vi.mock('@/api/autoPosting', () => ({ autoPostingApi: { getPolicy: async () => ({ rows: [] }) } }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.success, error: vi.fn() }) }))
vi.mock('@/composables/useHotkey', () => ({ useHotkey: () => {} }))
import AutomationCockpit from '../AutomationCockpit.vue'

describe('recommendations company context', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.feed.mockResolvedValue({ items: [], total: 0 })
    m.stats.mockResolvedValue({ auto_count: 0, approved_count: 0, rejected_count: 0, manual_bank_count: 0, saved_seconds: 0, top_reasons: [] })
    m.route = reactive({ query: {} })
    m.supplier = reactive({ currentSupplierId: 1, availableSuppliers: [
      { id: 1, accounting_mode: 'double_entry' }, { id: 2, accounting_mode: 'double_entry' },
    ], setSupplier: vi.fn() })
    m.automation = reactive({ scopeSupplierId: 'all', counts: null, refresh: vi.fn(), setScopeSupplier: vi.fn() })
  })

  it('hides the company selector and follows the global company, never the saved all-company scope', async () => {
    const wrapper = shallowMount(AutomationCockpit)
    await flushPromises()
    expect(wrapper.findAll('select')).toHaveLength(0)
    expect(wrapper.findComponent({ name: 'AutomationRecommendations' }).props('suppliers')).toEqual([1])
    m.supplier.currentSupplierId = 2
    await flushPromises()
    expect(wrapper.findComponent({ name: 'AutomationRecommendations' }).props('suppliers')).toEqual([2])
    wrapper.unmount()
  })

  it('does not let an old URL switch the global company on the recommendations tab', async () => {
    m.route.query.suppliers = '2'
    const wrapper = shallowMount(AutomationCockpit)
    await flushPromises()
    expect(m.supplier.setSupplier).not.toHaveBeenCalled()
    expect(wrapper.findComponent({ name: 'AutomationRecommendations' }).props('suppliers')).toEqual([1])
    wrapper.unmount()
  })

  it('passes an empty scope when the current company is not eligible instead of querying other companies', async () => {
    m.supplier.currentSupplierId = 0
    const wrapper = shallowMount(AutomationCockpit)
    await flushPromises()
    expect(wrapper.findComponent({ name: 'AutomationRecommendations' }).props('suppliers')).toEqual([])
    wrapper.unmount()
  })

  it.each(['auto', 'pending', 'needs_input', 'rules', 'checklist', 'history'])('keeps %s scoped to the global company and ignores URL overrides', async tab => {
    m.route.query = { tab, suppliers: '2' }
    const wrapper = shallowMount(AutomationCockpit)
    await flushPromises()
    expect(wrapper.text()).not.toContain('automation.filter_supplier')
    expect(wrapper.text()).not.toContain('automation.filter_all_suppliers')
    expect(m.supplier.setSupplier).not.toHaveBeenCalled()
    if (['auto', 'pending', 'needs_input'].includes(tab)) {
      expect(m.feed).toHaveBeenCalledWith(expect.objectContaining({ suppliers: '1' }))
      m.supplier.currentSupplierId = 2
      await flushPromises()
      expect(m.feed).toHaveBeenLastCalledWith(expect.objectContaining({ suppliers: '2' }))
    } else if (tab === 'history') {
      expect(wrapper.findComponent({ name: 'AutomationHistory' }).props('suppliers')).toEqual([1])
    } else if (tab === 'checklist') {
      expect(wrapper.findComponent({ name: 'AutomationChecklist' }).props('supplierId')).toBe(1)
    } else {
      const before = wrapper.findComponent({ name: 'AutomationRules' }).vm
      m.supplier.currentSupplierId = 2
      await flushPromises()
      expect(wrapper.findComponent({ name: 'AutomationRules' }).vm).not.toBe(before)
    }
    wrapper.unmount()
  })

  it('never sends an empty company scope to the feed or history API', async () => {
    m.supplier.currentSupplierId = 0
    m.route.query = { tab: 'pending' }
    const wrapper = shallowMount(AutomationCockpit)
    await flushPromises()
    expect(m.feed).not.toHaveBeenCalled()
    m.route.query.tab = 'history'
    await flushPromises()
    expect(wrapper.findComponent({ name: 'AutomationHistory' }).exists()).toBe(false)
    wrapper.unmount()
  })
})

describe('needs input grouped by reason', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.feed.mockResolvedValue({ items: [], total: 0, reason_counts: { period_closed: 4, no_rule: 2 } })
    m.stats.mockResolvedValue({ auto_count: 0, approved_count: 0, rejected_count: 0, manual_bank_count: 0, saved_seconds: 0, top_reasons: [] })
    m.route = reactive({ query: { tab: 'needs_input' } })
    m.supplier = reactive({ currentSupplierId: 1, availableSuppliers: [{ id: 1, accounting_mode: 'double_entry' }], setSupplier: vi.fn() })
    m.automation = reactive({ scopeSupplierId: 'all', counts: null, refresh: vi.fn(), setScopeSupplier: vi.fn() })
  })

  it('shows reason tabs, filters the feed by the chosen reason and offers the fix for the whole group', async () => {
    const wrapper = shallowMount(AutomationCockpit, { global: { stubs: { RouterLink: { props: ['to'], template: '<a :data-path="to.path"><slot /></a>' } } } })
    await flushPromises()
    const tabs = wrapper.get('[data-test="needs-input-reasons"]').findAll('[role="tab"]')
    expect(tabs).toHaveLength(3)
    expect(tabs[1].text()).toContain('4')
    expect(wrapper.find('[data-test="reason-group-action"]').exists()).toBe(false)
    await tabs[1].trigger('click')
    await flushPromises()
    expect(m.feed).toHaveBeenLastCalledWith(expect.objectContaining({ reason: 'period_closed' }))
    const action = wrapper.get('[data-test="reason-group-action"]')
    expect(action.find('a').attributes('data-path')).toBe('/accounting/periods')
    await wrapper.get('[data-test="needs-input-reasons"]').findAll('[role="tab"]')[0].trigger('click')
    await flushPromises()
    expect(m.feed).toHaveBeenLastCalledWith(expect.objectContaining({ reason: undefined }))
    wrapper.unmount()
  })

  it('keeps filters collapsed on mobile until the toggle opens them', async () => {
    const wrapper = shallowMount(AutomationCockpit)
    await flushPromises()
    const panel = () => wrapper.get('[data-test="cockpit-filters"]')
    expect(panel().classes()).toContain('hidden')
    await wrapper.get('[data-test="cockpit-filters-toggle"]').trigger('click')
    expect(panel().classes()).not.toContain('hidden')
    expect(wrapper.get('[data-test="cockpit-filters-toggle"]').attributes('aria-expanded')).toBe('true')
    wrapper.unmount()
  })
})

it('confirms the accounts posted to the journal after changing the proposed analytic account', async () => {
  const proposal = { id: 'bank:8', supplier_id: 1, amount: 800, debit_account_code: '336', credit_account_code: '221.100' }
  const override = { debit_account_code: '336.200', credit_account_code: '221.100' }
  m.route = reactive({ query: { tab: 'pending' } })
  m.feed.mockResolvedValue({ items: [proposal], total: 1 })
  m.approve.mockResolvedValue({ debit_account_codes: ['336.200'], credit_account_codes: ['221.100'], rule_progress: null })
  const wrapper = shallowMount(AutomationCockpit)
  await flushPromises()
  wrapper.findComponent({ name: 'FeedTable' }).vm.$emit('approve', proposal, override)
  await flushPromises()
  expect(m.approve).toHaveBeenCalledWith(proposal, override)
  expect(m.success).toHaveBeenLastCalledWith('336.200/221.100', expect.objectContaining({ handler: expect.any(Function) }))
  wrapper.unmount()
})
