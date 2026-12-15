import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { createI18n } from 'vue-i18n'
import PosStaffCashTip from './PosStaffCashTip.vue'

const i18n = createI18n({
  legacy: false,
  locale: 'cs',
  messages: {
    cs: { pos: { staff_cash_tip: { add: 'Přidat spropitné obsluze', label: 'Spropitné obsluze', hint: 'Mimo pokladnu', invalid: 'Neplatná částka' } } },
  },
})

describe('Spropitné přímo obsluze', () => {
  it('nabídne volitelné pole a předává zadanou částku formuláři', async () => {
    const wrapper = mount(PosStaffCashTip, { global: { plugins: [i18n] } })
    expect(wrapper.find('input').exists()).toBe(false)
    await wrapper.get('button').trigger('click')
    const input = wrapper.get('input')
    expect(input.attributes('inputmode')).toBe('decimal')
    expect(wrapper.get('label').attributes('for')).toBe(input.attributes('id'))
    await input.setValue('17,50')
    expect(wrapper.emitted('update:modelValue')).toEqual([['17,50']])
  })

  it('rozpozná zobrazenou neplatnou částku a zablokuje úpravy při zpracování platby', async () => {
    const wrapper = mount(PosStaffCashTip, {
      global: { plugins: [i18n] },
      props: { modelValue: '17,500', disabled: true },
    })
    const input = wrapper.get('input')
    expect(input.attributes('disabled')).toBeDefined()
    expect(input.attributes('aria-invalid')).toBe('true')
    expect(wrapper.text()).toContain('Neplatná částka')
    await wrapper.setProps({ modelValue: '17,50' })
    expect(input.attributes('aria-invalid')).toBe('false')
    expect(wrapper.text()).not.toContain('Neplatná částka')
  })
})
