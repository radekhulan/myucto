import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import ProcurementTasks from '../ProcurementTasks.vue'

const mocks = vi.hoisted(() => ({ tasks: vi.fn(), document: vi.fn(), decide: vi.fn() }))

vi.mock('@/api/procurement', () => ({ procurementApi: mocks }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 7 }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: () => false }) }))
vi.mock('@/composables/useDemoMode', () => ({ useDemoMode: () => ({ blockDemoMutation: () => false }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn() }) }))
vi.mock('vue-i18n', async original => ({
  ...(await original<typeof import('vue-i18n')>()),
  useI18n: () => ({ t: (key: string) => key }),
}))

const row = { id: 8, document_id: 5, revision: 3, document_kind: 'order', number: 'OBJ-TEST', title: 'Testovací nákup' }
const document = {
  id: 5, revision: 3, status: 'pending', kind: 'order', title: row.title, number: row.number, currency: 'CZK',
  total_net: '1000.00', total_gross: '1210.00', vendor_name: 'Modelový dodavatel', requester_name: 'Modelový žadatel',
  document_date: '2026-12-01',
  lines: [{ id: 2, description: 'Servis zařízení', mode: 'amount', net_amount: '1000.00', gross_amount: '1210.00', dimension_ids: [2],
    dimensions: [{ id: 2, name: 'Servis', code: 'S', type_name: 'Středisko' }] }],
}

function render() {
  return mount(ProcurementTasks, { global: { stubs: { Modal: { template: '<div><slot /></div>' } } } })
}

describe('schvalování nákupů v Moje úkoly', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    mocks.tasks.mockResolvedValue({ data: [row] })
    mocks.document.mockResolvedValue(document)
    mocks.decide.mockResolvedValue({ ...document, status: 'approved' })
  })

  it('schvalovatel bez práva ke všeobecnému seznamu vidí svůj doklad a odešle rozhodnutí s revizí', async () => {
    const wrapper = render()
    await flushPromises()
    expect(mocks.tasks).toHaveBeenCalledWith({ limit: 11, offset: 0 })
    await wrapper.get('button').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Modelový dodavatel')
    expect(wrapper.text()).toContain('Středisko · S Servis')
    expect(wrapper.text()).toContain('Servis zařízení')
    const approve = wrapper.findAll('button').find(button => button.text() === 'procurement.decision.approve')
    mocks.tasks.mockResolvedValue({ data: [] })
    await approve?.trigger('click')
    await flushPromises()
    expect(mocks.decide).toHaveBeenCalledWith(5, { task_id: 8, revision: 3, decision: 'approve', comment: undefined })
    expect(wrapper.text()).toContain('procurement.tasks.empty')
    wrapper.unmount()
  })

  it('u změněné revize neumožní rozhodnout', async () => {
    const wrapper = render()
    mocks.document.mockResolvedValue({ ...document, revision: 4 })
    await flushPromises()
    await wrapper.get('button').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('procurement.tasks.changed')
    expect(wrapper.findAll('button').some(button => button.text() === 'procurement.decision.approve')).toBe(false)
    expect(mocks.decide).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('před vrácením vyžádá důvod a odešle jej spolu s rozhodnutím', async () => {
    const wrapper = render()
    await flushPromises()
    await wrapper.get('button').trigger('click')
    await flushPromises()
    const returnTask = wrapper.findAll('button').find(button => button.text() === 'procurement.decision.return')
    await returnTask?.trigger('click')
    expect(wrapper.text()).toContain('procurement.action.reason_required')
    expect(mocks.decide).not.toHaveBeenCalled()
    await wrapper.get('textarea').setValue('Upřesněte rozsah služby.')
    await returnTask?.trigger('click')
    await flushPromises()
    expect(mocks.decide).toHaveBeenCalledWith(5, { task_id: 8, revision: 3, decision: 'return', comment: 'Upřesněte rozsah služby.' })
    wrapper.unmount()
  })
})
