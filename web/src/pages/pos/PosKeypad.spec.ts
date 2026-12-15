import { mount } from '@vue/test-utils'
import { defineComponent, h, nextTick, ref } from 'vue'
import { createI18n } from 'vue-i18n'
import { describe, expect, it } from 'vitest'
import PosKeypad from './PosKeypad.vue'
import { moneyInput } from './posModel'

function keypad(initial = '') {
  const value = ref(initial)
  const disabled = ref(false)
  const submissions: string[] = []
  const i18n = createI18n({
    legacy: false,
    locale: 'cs',
    messages: { cs: { pos: { keypad: {
      amount: 'Částka', clear: 'Vymazat', backspace: 'Smazat poslední číslici',
      decimal: 'Desetinná čárka', add: 'Přičíst', equals: 'Sečíst',
    } } } },
  })
  const wrapper = mount(defineComponent({
    setup: () => () => h(PosKeypad, {
      modelValue: value.value,
      disabled: disabled.value,
      'onUpdate:modelValue': (amount: string) => { value.value = amount },
      onSubmit: amount => submissions.push(amount),
    }),
  }), { global: { plugins: [i18n] } })
  return {
    value, disabled, submissions,
    display: wrapper.get<HTMLInputElement>('[data-pos-keypad-input]'),
    async press(...keys: string[]) {
      for (const key of keys) {
        await wrapper.get(`[data-keypad-key="${key}"]`).trigger('click')
      }
    },
  }
}

describe('PosKeypad', () => {
  it('přijímá dvě desetinná místa, dvojitou nulu, opravu a vynulování', async () => {
    const { display, press, value } = keypad()
    await press('2', '00', ',')
    expect(display.element.value).toBe('200,')
    expect(moneyInput(value.value)).toBe(20_000)
    await press('5', '7', '8')
    expect(display.element.value).toBe('200,57')
    expect(moneyInput(value.value)).toBe(20_057)
    await press('backspace')
    expect(moneyInput(value.value)).toBe(20_050)
    await press('clear')
    expect(display.element.value).toBe('0')
    expect(value.value).toBe('')
  })

  it('do modelu dává průběžný součet přesně v haléřích i před stiskem rovná se', async () => {
    const { display, press, value } = keypad('0,1')
    await press('add', ',', '2')
    expect(moneyInput(value.value)).toBe(30)
    expect(display.element.value).toBe('0,3')
    await press('equals', 'add', '2', '00', 'equals')
    expect(moneyInput(value.value)).toBe(20_030)
  })

  it('součet nepřeteče a externí částka začne nový výpočet', async () => {
    const { press, value } = keypad('99999999,99')
    await press('add', '9')
    expect(moneyInput(value.value)).toBe(9_999_999_999)
    value.value = '10'
    await nextTick()
    await press('add', '2', 'equals')
    expect(moneyInput(value.value)).toBe(1_200)
  })

  it('fyzickou klávesnicí zadá i odešle částku a zablokovaný stav nemění hodnotu', async () => {
    const { display, disabled, press, submissions, value } = keypad()
    for (const key of ['1', '.', '2', '+', ',', '8', 'Enter']) {
      await display.trigger('keydown', { key })
    }
    expect(value.value).toBe('2')
    expect(submissions).toEqual(['2'])

    disabled.value = true
    await nextTick()
    await press('clear')
    await display.trigger('keydown', { key: 'Enter' })
    expect(value.value).toBe('2')
    expect(submissions).toEqual(['2'])
  })
})
