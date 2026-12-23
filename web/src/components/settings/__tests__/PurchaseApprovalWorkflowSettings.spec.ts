import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { PurchaseApprovalWorkflowSettings as Settings, PurchaseApprovalWorkflowInput } from '@/api/purchaseApprovalWorkflow'
import PurchaseApprovalWorkflowSettings from '../PurchaseApprovalWorkflowSettings.vue'

const mocks = vi.hoisted(() => ({ get: vi.fn(), save: vi.fn(), simulate: vi.fn(), success: vi.fn(), refreshCount: vi.fn(), canWrite: true, getProcurement: vi.fn(), saveProcurement: vi.fn() }))

vi.mock('@/api/purchaseApprovalWorkflow', () => ({
  purchaseApprovalWorkflowApi: { get: mocks.get, save: mocks.save, simulate: mocks.simulate },
}))
vi.mock('@/api/procurement', () => ({ procurementApi: { settings: mocks.getProcurement, saveSettings: mocks.saveProcurement } }))
vi.mock('@/api/errors', () => ({
  apiErrorCode: () => '',
  apiErrorMessage: (error: Error) => error.message,
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ isClientRole: false, canRead: () => true, canWrite: () => mocks.canWrite }),
}))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 1 }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: mocks.success }) }))
vi.mock('@/composables/usePurchaseApprovalCount', () => ({
  usePurchaseApprovalCount: () => ({ refresh: mocks.refreshCount }),
}))
vi.mock('@/composables/useDemoMode', () => ({ useDemoMode: () => ({ blockDemoMutation: () => false }) }))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key, te: () => true }),
}))

const procurement = {
  managed: true, can_manage: true, enabled: false, contracts_enabled: false, budget_enabled: false,
  forecast_enabled: false, alerts_enabled: false, ai_enabled: false, short_approval: false,
  qty_tolerance: 0, price_tolerance: 0, revision: 5,
}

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
    mocks.getProcurement.mockResolvedValue(structuredClone(procurement))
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
  it('simuluje neuložený návrh a přechod do aktivního režimu vyžaduje samostatné potvrzení', async () => {
    const fallback = [{ name: 'Tým', mode: 'any' as const, approvers: [{ kind: 'group' as const, id: 1 }] }]
    mocks.get.mockResolvedValue({ ...structuredClone(settings), managed: false, fallback_steps: fallback })
    mocks.simulate.mockResolvedValue({ results: [] })
    const wrapper = mount(PurchaseApprovalWorkflowSettings, {
      global: { stubs: { PurchaseIntakeAiSettings: true, ConfirmDialog: { template: `<button data-test="confirm" @click="$emit('confirm')" />` } } },
    })
    await flushPromises()
    const findButton = (text: string) => {
      const match = wrapper.findAll('button').find(button => button.text() === text)
      if (!match) throw new Error(text)
      return match
    }
    await findButton('flow_setup.prepare').trigger('click')
    await findButton('flow_setup.tab_simulate').trigger('click')
    await findButton('flow_setup.simulate').trigger('click')
    await flushPromises()
    expect(mocks.simulate).toHaveBeenCalledWith(
      expect.objectContaining({ managed: true, revision: 3, fallback_steps: fallback }),
      { model: expect.objectContaining({ document_kind: 'invoice', total_without_vat: 0, currency: 'CZK' }) },
    )
    expect(mocks.save).not.toHaveBeenCalled()
    await wrapper.get('form').trigger('submit')
    expect(mocks.save).not.toHaveBeenCalled()
    await wrapper.get('[data-test="confirm"]').trigger('click')
    await flushPromises()
    expect(mocks.save).toHaveBeenCalledWith(expect.objectContaining({ managed: true, revision: 3, fallback_steps: fallback }))
    wrapper.unmount()
  })

  it('při neaktivním režimu neukládá rozpracovaný návrh při zrušení přípravy', async () => {
    const wrapper = mount(PurchaseApprovalWorkflowSettings)
    await flushPromises()
    await wrapper.findAll('button').find(button => button.text() === 'flow_setup.prepare')?.trigger('click')
    await wrapper.findAll('button').find(button => button.text() === 'flow_setup.cancel_preparation')?.trigger('click')
    expect(wrapper.find('[role="tablist"]').exists()).toBe(false)
    expect(wrapper.get<HTMLInputElement>('input[type=checkbox]').element.checked).toBe(true)
    expect(mocks.save).not.toHaveBeenCalled()
    expect(mocks.getProcurement).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('přepínače nákupu ukládá v aktivním Flow s aktuální revizí', async () => {
    mocks.get.mockResolvedValue({ ...structuredClone(settings), managed: true })
    mocks.saveProcurement.mockResolvedValue({ ...procurement, enabled: true, contracts_enabled: true, revision: 6 })
    const wrapper = mount(PurchaseApprovalWorkflowSettings, { global: { stubs: { PurchaseIntakeAiSettings: true } } })
    await flushPromises()
    const pane = wrapper.get('[data-test="procurement-settings"]')
    await pane.get('input[type="checkbox"]').setValue(true)
    const contracts = pane.findAll('label').find(label => label.text() === 'procurement.settings.contracts_enabled')
    expect(contracts).toBeDefined()
    await contracts?.get('input').setValue(true)
    await pane.get('form').trigger('submit')
    await flushPromises()
    expect(mocks.saveProcurement).toHaveBeenCalledWith(expect.objectContaining({ enabled: true, contracts_enabled: true, revision: 5 }))
    expect(mocks.save).not.toHaveBeenCalled()
    expect(mocks.refreshCount).toHaveBeenCalledWith(true)
    wrapper.unmount()
  })

})
