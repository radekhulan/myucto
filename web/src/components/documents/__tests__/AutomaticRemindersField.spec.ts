import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import AutomaticRemindersField from '../AutomaticRemindersField.vue'

const supplier = vi.hoisted(() => ({ auto_send_reminders: true }))
const auth = vi.hoisted(() => ({ allowed: true, canWrite: () => auth.allowed }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: supplier }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => auth }))
vi.mock('vue-router', () => ({ RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' } }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

const render = (props: { context: 'client' | 'invoice'; modelValue: boolean; clientDisabled?: boolean }) =>
  mount(AutomaticRemindersField, { props })

describe('Automatické upomínky', () => {
  beforeEach(() => { supplier.auto_send_reminders = true; auth.allowed = true })

  it.each(['client', 'invoice'] as const)('zapnuté upomínky nevysvětluje, vypnutou volbu ano (%s)', async context => {
    const wrapper = render({ context, modelValue: true })
    expect(wrapper.find('input').exists()).toBe(true)
    expect(wrapper.find('[data-test="reminders-note"]').exists()).toBe(false)
    await wrapper.setProps({ modelValue: false })
    expect(wrapper.get('[data-test="reminders-note"]').text()).toBe(`${context}.auto_send_reminders_hint`)
  })

  it('při vypnutí ve firmě vysvětlí stav a ponechá volbu klienta upravitelnou', async () => {
    supplier.auto_send_reminders = false
    const wrapper = render({ context: 'client', modelValue: true })
    expect(wrapper.text()).toContain('settings.reminders_disabled_for_company')
    expect(wrapper.get('a').attributes('href')).toBe('/admin/settings')
    const checkbox = wrapper.get<HTMLInputElement>('input')
    expect(checkbox.element.checked).toBe(true)
    await checkbox.setValue(false)
    expect(wrapper.emitted('update:modelValue')).toEqual([[false]])
  })

  it('na faktuře místo přepínače vysvětlí vypnutí ve firmě, odkaz jen s oprávněním', () => {
    supplier.auto_send_reminders = false
    auth.allowed = false
    const wrapper = render({ context: 'invoice', modelValue: true })
    expect(wrapper.text()).toContain('settings.reminders_disabled_for_company')
    expect(wrapper.find('input').exists()).toBe(false)
    expect(wrapper.find('a').exists()).toBe(false)
  })

  it('při změně klienta obnoví přepínač faktury bez změny uložené volby', async () => {
    const wrapper = render({ context: 'invoice', modelValue: false, clientDisabled: true })
    expect(wrapper.text()).toContain('invoice.reminders_disabled_for_client')
    expect(wrapper.find('input').exists()).toBe(false)
    await wrapper.setProps({ clientDisabled: false })
    expect(wrapper.get<HTMLInputElement>('input').element.checked).toBe(false)
    expect(wrapper.emitted('update:modelValue')).toBeUndefined()
  })
})
