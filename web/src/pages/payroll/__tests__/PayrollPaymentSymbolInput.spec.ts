import { mount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import PayrollPaymentSymbolInput from '../PayrollPaymentSymbolInput.vue'

vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string, params?: { period: string; value: string }) =>
    params ? `${params.period} → ${params.value}` : key }),
}))

afterEach(() => vi.useRealTimers())

it('přepočítá náhled a oznámí chybu, pokud nelze sestavit platný symbol', async () => {
  vi.useFakeTimers()
  vi.setSystemTime(new Date(2026, 10, 4))
  const wrapper = mount(PayrollPaymentSymbolInput, {
    props: { label: 'VS', disabled: false, inputClass: '', modelValue: '{YY}{MM}{0,6:OSC}', personalNumber: '123' },
  })
  expect(wrapper.text()).toContain('11/2026 → 2611000123')
  await wrapper.setProps({ personalNumber: null })
  expect(wrapper.text()).toContain('symbol_missing_number')
  await wrapper.setProps({ personalNumber: '1234567' })
  expect(wrapper.text()).toContain('symbol_too_long')
  await wrapper.setProps({ modelValue: '{unknown}' })
  expect(wrapper.text()).toContain('symbol_invalid')
  await wrapper.setProps({ modelValue: '00123', personalNumber: null })
  expect(wrapper.text()).toContain('11/2026 → 00123')
  await wrapper.setProps({ modelValue: '' })
  expect(wrapper.find('[aria-live]').exists()).toBe(false)
})
