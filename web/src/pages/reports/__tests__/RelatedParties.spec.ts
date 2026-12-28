import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const m = vi.hoisted(() => ({ create: vi.fn(), overview: vi.fn(), adjustments: vi.fn() }))

vi.mock('@/api/reports', () => ({
  reportsApi: { relatedParties: m.overview, relatedPartyAdjustments: m.adjustments, createRelatedPartyAdjustment: m.create, deleteRelatedPartyAdjustment: vi.fn() },
}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ locale: { value: 'cs' }, t: (key: string) => key }) }))
vi.mock('vue-router', () => ({ RouterLink: { template: '<a><slot /></a>' } }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { accounting_mode: 'tax_evidence' } }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true, can: () => true, canRead: () => true }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() }) }))
vi.mock('@/composables/useYearOptions', () => ({ useYearOptions: () => ({ value: [2026] }) }))
vi.mock('@/composables/useTaxYear', async () => {
  const { ref } = await import('vue')
  return { currentAppYear: () => 2026, useYearQuery: () => ref(2026) }
})
vi.mock('@/components/ui/ActionBar.vue', () => ({
  default: { props: ['actions'], template: '<div><button v-for="a in actions" :key="a.key" :data-action="a.key" @click="a.onSelect?.() ?? a.onClick?.()" /></div>' },
}))

import RelatedParties from '@/pages/reports/RelatedParties.vue'

describe('RelatedParties.vue - úprava základu daně', () => {
  beforeEach(() => {
    m.create.mockReset().mockResolvedValue({ id: 1 })
    m.overview.mockResolvedValue({ transactions: [], deviations: [], related_clients: [], parties: [] })
    m.adjustments.mockResolvedValue({ rows: [], total_increase: 0, total_decrease: 0, net_delta: 0 })
  })

  async function openForm() {
    const wrapper = mount(RelatedParties)
    await flushPromises()
    ;(wrapper.vm as unknown as { openForm: () => void }).openForm()
    await flushPromises()
    return wrapper
  }
  const save = async (wrapper: ReturnType<typeof mount>) => {
    await wrapper.findAll('button').find(b => b.text() === 'common.save')!.trigger('click')
    await flushPromises()
  }

  it('nečitelnou částku označí u pole a neodešle', async () => {
    const wrapper = await openForm()
    await wrapper.get('textarea').setValue('Rozdíl nedoložen')
    const field = wrapper.get('[data-testid="adjustment-amount"]')
    Object.defineProperty(field.element, 'validity', { configurable: true, value: { badInput: true } })
    await field.setValue('')
    await save(wrapper)
    expect(m.create).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('reports.relatedParties.amount_not_number')
  })

  it('pole odmítnuté serverem označí', async () => {
    m.create.mockRejectedValue({ response: { status: 422, data: { error: { code: 'validation_failed', message: 'x', fields: { reason: ['Text je dlouhý.'] } } } } })
    const wrapper = await openForm()
    await wrapper.get('[data-testid="adjustment-amount"]').setValue('12000')
    await wrapper.get('textarea').setValue('Rozdíl nedoložen')
    await save(wrapper)
    expect(m.create).toHaveBeenCalled()
    expect(wrapper.get('[data-testid="adjustment-reason-error"]').text()).toBe('Text je dlouhý.')
  })
})
