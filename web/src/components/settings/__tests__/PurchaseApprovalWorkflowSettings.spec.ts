import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { PurchaseApprovalWorkflowSettings as Settings, PurchaseApprovalWorkflowInput } from '@/api/purchaseApprovalWorkflow'
import PurchaseApprovalWorkflowSettings from '../PurchaseApprovalWorkflowSettings.vue'

const mocks = vi.hoisted(() => ({ get: vi.fn(), save: vi.fn(), success: vi.fn(), refreshCount: vi.fn(), canWrite: true }))

vi.mock('@/api/purchaseApprovalWorkflow', () => ({
  purchaseApprovalWorkflowApi: { get: mocks.get, save: mocks.save },
}))
vi.mock('@/api/errors', () => ({
  apiErrorCode: () => '',
  apiErrorMessage: (error: Error) => error.message,
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ isClientRole: false, canWrite: () => mocks.canWrite }),
}))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 1 }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: mocks.success }) }))
vi.mock('@/composables/usePurchaseApprovalCount', () => ({
  usePurchaseApprovalCount: () => ({ refresh: mocks.refreshCount }),
}))
vi.mock('@/composables/useDemoMode', () => ({ useDemoMode: () => ({ blockDemoMutation: () => false }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

const settings: Settings = {
  enabled: true,
  revision: 3,
  users: [{ id: 7, name: 'Jana' }, { id: 8, name: 'Petr' }],
  dimension_values: [{ id: 5, name: 'Provoz', code: 'PROV', type_name: 'Středisko' }],
  document_kinds: ['invoice'],
  groups: [{ id: 1, name: 'Finance', user_ids: [7, 8] }],
  delegations: [{ user_id: 7, delegate_user_id: 8, from: '2026-12-01', to: '2026-12-15' }],
  rules: [
    { id: 1, name: 'Základní kontrola', dimension_value_id: null, document_kind: null, min_amount_czk: null,
      steps: [{ name: 'Vedoucí', mode: 'all', approvers: [{ kind: 'user', id: 7 }] }] },
    { id: 2, name: 'Velké faktury', dimension_value_id: null, document_kind: 'invoice', min_amount_czk: 100000,
      steps: [{ name: 'Finance', mode: 'any', approvers: [{ kind: 'group', id: 1 }] }] },
  ],
}

describe('Schvalovací cesty', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mocks.canWrite = true
    mocks.get.mockResolvedValue(structuredClone(settings))
    mocks.save.mockImplementation(async (input: PurchaseApprovalWorkflowInput) => ({
      ...structuredClone(settings), ...input, revision: input.revision + 1,
    }))
  })

  it('uloží změněné pořadí pravidel, skupinu a období zástupu s očekávanou revizí', async () => {
    const wrapper = mount(PurchaseApprovalWorkflowSettings)
    await flushPromises()
    const moveUp = wrapper.findAll('button').filter(button => button.text() === 'purchase_approval.workflow.move_up')
    const moveHigherPriority = moveUp[1]
    expect(moveHigherPriority).toBeDefined()
    await moveHigherPriority?.trigger('click')
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(mocks.save).toHaveBeenCalledWith({
      enabled: true,
      revision: 3,
      rules: [settings.rules[1], settings.rules[0]],
      groups: settings.groups,
      delegations: settings.delegations,
    })
    expect(mocks.success).toHaveBeenCalledWith('purchase_approval.workflow.saved')
    expect(mocks.refreshCount).toHaveBeenCalledOnce()
    wrapper.unmount()
  })

  it('zastaví uložení prázdného nového kroku a ukáže, co doplnit', async () => {
    const wrapper = mount(PurchaseApprovalWorkflowSettings)
    await flushPromises()
    const addRule = wrapper.findAll('button').find(button => button.text() === 'purchase_approval.workflow.add_rule')
    expect(addRule).toBeDefined()
    await addRule?.trigger('click')
    await wrapper.get('form').trigger('submit')

    expect(mocks.save).not.toHaveBeenCalled()
    expect(wrapper.get('[role="alert"]').text()).toBe('purchase_approval.workflow.invalid_rule')
    wrapper.unmount()
  })
})
