import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { reactive } from 'vue'

const m = vi.hoisted(() => ({
  store: {} as any, canWrite: vi.fn(() => true), startJob: vi.fn(), getJob: vi.fn(), safeAuto: vi.fn(), enableSafeAuto: vi.fn(),
}))
vi.mock('@/api/automationRecommendations', () => ({ automationRecommendationsApi: { startJob: m.startJob, getJob: m.getJob } }))
vi.mock('@/api/automation', () => ({ automationApi: { safeAuto: m.safeAuto, enableSafeAuto: m.enableSafeAuto } }))
vi.mock('@/stores/automation', () => ({ useAutomationStore: () => m.store }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: m.canWrite }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('vue-i18n', async importOriginal => ({ ...await importOriginal<typeof import('vue-i18n')>(), useI18n: () => ({ t: (key: string) => key, d: () => 'date' }) }))
import UnevaluatedPanel from '../UnevaluatedPanel.vue'
import SafeAutoBox from '../SafeAutoBox.vue'

const stubs = { RouterLink: { props: ['to'], template: '<a><slot /></a>' } }

describe('UnevaluatedPanel', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.store = reactive({ counts: { per_supplier: [{ supplier_id: 7, unevaluated: 12, unevaluated_oldest: '2026-01-05' }] }, refresh: vi.fn() })
  })

  it('stays hidden when every movement has a proposal', async () => {
    m.store.counts.per_supplier[0].unevaluated = 0
    const wrapper = mount(UnevaluatedPanel, { props: { supplierId: 7 }, global: { stubs } })
    expect(wrapper.find('[data-test="unevaluated-panel"]').exists()).toBe(false)
  })

  it('evaluates the movements through the background job and refreshes the counts', async () => {
    m.startJob.mockResolvedValue({ status: 'queued' })
    m.getJob.mockResolvedValue({ status: 'completed' })
    const wrapper = mount(UnevaluatedPanel, { props: { supplierId: 7 }, global: { stubs } })
    await wrapper.get('[data-test="unevaluated-evaluate"]').trigger('click')
    await flushPromises()
    expect(m.startJob).toHaveBeenCalledWith(7, true)
    expect(m.store.refresh).toHaveBeenCalled()
    expect(wrapper.emitted('evaluated')).toHaveLength(1)
  })
})

describe('SafeAutoBox', () => {
  beforeEach(() => { vi.clearAllMocks() })

  const candidate = (over: Record<string, unknown> = {}) => ({
    rule_id: 3, name: 'Poplatky', category: 'bank.fee', debit_account_code: '568', credit_account_code: '221', hit_count: 9, policy_level: 'auto', can_enable: true, ...over,
  })

  it('switches a safe rule to automatic mode with one click', async () => {
    m.safeAuto.mockResolvedValueOnce([candidate()]).mockResolvedValueOnce([])
    m.enableSafeAuto.mockResolvedValue({})
    const wrapper = mount(SafeAutoBox)
    await flushPromises()
    await wrapper.get('[data-test="safe-auto-enable"]').trigger('click')
    await flushPromises()
    expect(m.enableSafeAuto).toHaveBeenCalledWith(3)
    expect(wrapper.emitted('changed')).toHaveLength(1)
    expect(wrapper.find('[data-test="safe-auto-box"]').exists()).toBe(false)
  })

  it('explains the company policy instead of offering the switch when automation is not allowed', async () => {
    m.safeAuto.mockResolvedValue([candidate({ can_enable: false, policy_level: 'suggest' })])
    const wrapper = mount(SafeAutoBox)
    await flushPromises()
    expect(wrapper.find('[data-test="safe-auto-enable"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('automation.safe_auto.policy_blocks')
  })
})
