import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import AutomaticRemindersField from '../AutomaticRemindersField.vue'

const supplier = vi.hoisted(() => ({ auto_send_reminders: true }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: supplier }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

describe('Automatické upomínky', () => {
  it('při vypnutí ve firmě vysvětlí stav a ponechá volbu klienta upravitelnou', async () => {
    supplier.auto_send_reminders = false
    const wrapper = mount(AutomaticRemindersField, { props: { context: 'client', modelValue: true } })
    expect(wrapper.text()).toContain('settings.reminders_disabled_for_company')
    const checkbox = wrapper.get<HTMLInputElement>('input')
    expect(checkbox.element.checked).toBe(true)
    await checkbox.setValue(false)
    expect(wrapper.emitted('update:modelValue')).toEqual([[false]])
  })

  it('na faktuře místo přepínače vysvětlí vypnutí ve firmě', () => {
    supplier.auto_send_reminders = false
    const wrapper = mount(AutomaticRemindersField, { props: { context: 'invoice', modelValue: true } })
    expect(wrapper.text()).toContain('settings.reminders_disabled_for_company')
    expect(wrapper.find('input').exists()).toBe(false)
  })

  it('při změně klienta obnoví přepínač faktury bez změny uložené volby', async () => {
    supplier.auto_send_reminders = true
    const wrapper = mount(AutomaticRemindersField, { props: { context: 'invoice', modelValue: false, clientDisabled: true } })
    expect(wrapper.text()).toContain('invoice.reminders_disabled_for_client')
    expect(wrapper.find('input').exists()).toBe(false)
    await wrapper.setProps({ clientDisabled: false })
    expect(wrapper.get<HTMLInputElement>('input').element.checked).toBe(false)
    expect(wrapper.text()).toContain('invoice.auto_send_reminders_hint')
    expect(wrapper.emitted('update:modelValue')).toBeUndefined()
  })
})
