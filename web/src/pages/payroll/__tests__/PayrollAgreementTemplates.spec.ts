import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { PayrollAgreementTemplate } from '@/api/payrollAgreementTemplates'
import PayrollAgreementTemplatePicker from '../PayrollAgreementTemplatePicker.vue'
import PayrollAgreementTemplateSettings from '../PayrollAgreementTemplateSettings.vue'

const api = vi.hoisted(() => ({ list: vi.fn(), create: vi.fn(), update: vi.fn() }))
vi.mock('@/api/payrollAgreementTemplates', () => ({ payrollAgreementTemplatesApi: api }))
vi.mock('vue-i18n', async (importOriginal) => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key }),
}))

const hourly: PayrollAgreementTemplate = {
  id: 21, row_version: 3, name: 'Sklad DPP', active: true,
  relation_type: 'dpp', remuneration_type: 'hourly', hourly_rate_minor: 35025,
  monthly_gross_minor: null, weekly_hours: '12.50', work_place: 'Brno', regular_workplace: null,
}

describe('Company agreement templates', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    api.list.mockResolvedValue([
      hourly,
      { ...hourly, id: 22, name: 'Staré DPP', active: false },
      { ...hourly, id: 23, name: 'Pomoc DPČ', relation_type: 'dpc' },
    ])
  })

  it('only previews matching active templates and copies the selected snapshot after confirmation', async () => {
    const wrapper = mount(PayrollAgreementTemplatePicker, {
      props: { relationType: 'dpp' },
      global: { stubs: { RouterLink: true } },
    })
    await flushPromises()
    const select = wrapper.get('[data-test="agreement-template-select"]')
    expect(select.text()).toContain('Sklad DPP')
    expect(select.text()).not.toContain('Staré DPP')
    expect(select.text()).not.toContain('Pomoc DPČ')

    await select.setValue('21')
    expect(wrapper.get('[data-test="agreement-template-preview"]').text()).toContain('Brno')
    expect(wrapper.emitted('apply')).toBeUndefined()
    await wrapper.get('[data-test="agreement-template-apply"]').trigger('click')
    const snapshot = wrapper.emitted('apply')?.[0]?.[0]
    expect(snapshot).toEqual(hourly)
    expect(snapshot).not.toBe(hourly)
    expect(api.update).not.toHaveBeenCalled()
    await wrapper.setProps({ relationType: 'dpc' })
    expect(wrapper.get('[data-test="agreement-template-apply"]').attributes('disabled')).toBeDefined()
  })

  it('saves an exact amount and deactivates an existing template with its row version', async () => {
    api.update.mockResolvedValue({ ...hourly, active: false, hourly_rate_minor: 41275, row_version: 4 })
    const wrapper = mount(PayrollAgreementTemplateSettings, { props: { canWrite: true } })
    await flushPromises()
    await wrapper.get('[data-test="agreement-template-edit-21"]').trigger('click')
    await wrapper.get('[data-test="agreement-template-amount"]').setValue('412,75')
    await wrapper.get('[data-test="agreement-template-active"]').setValue(false)
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(api.update).toHaveBeenCalledWith(21, expect.objectContaining({
      row_version: 3, active: false, hourly_rate_minor: 41275, monthly_gross_minor: null,
    }))
    expect(wrapper.get('[data-test="agreement-template-21"]').text()).toContain('inactive')
  })

  it('displays a server validation error at the corresponding field', async () => {
    api.create.mockRejectedValue({
      response: { data: { error: { message: 'Tento název už firma používá.', details: { field: 'name' } } } },
    })
    const wrapper = mount(PayrollAgreementTemplateSettings, { props: { canWrite: true } })
    await flushPromises()
    await wrapper.get('[data-test="agreement-template-create"]').trigger('click')
    await wrapper.get('[data-test="agreement-template-name"]').setValue('Sklad DPP')
    await wrapper.get('[data-test="agreement-template-amount"]').setValue('300')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.get('[data-test="agreement-template-name"]').attributes('aria-invalid')).toBe('true')
    expect(wrapper.get('[data-test="agreement-template-name"]').element.closest('label')?.textContent)
      .toContain('Tento název už firma používá.')
  })
})
