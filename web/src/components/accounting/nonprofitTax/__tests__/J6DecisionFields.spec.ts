import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { describe, expect, it } from 'vitest'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'
import J6DecisionFields from '../J6DecisionFields.vue'

describe('J6DecisionFields', () => {
  it.each([['cs', cs, 'na tomto řádku'], ['en', en, 'on this row']] as const)('explains in %s that gross interest and withheld tax belong to the row', (locale, messages, scope) => {
    const i18n = createI18n({ legacy: false, locale, messages: { [locale]: messages } as never })
    const wrapper = mount(J6DecisionFields, { global: { plugins: [i18n] }, props: { values: {}, legalBasis: null, finalRegime: null, finalMethod: null, editable: true,
      problem: () => '', options: () => [], facts: [{ key: 'domestic_bank_account', type: 'boolean', required: true },
        { key: 'gross_interest_cents', type: 'cents', required: true }, { key: 'withholding_cents', type: 'cents', required: true }] } })
    for (const key of ['gross_interest_cents', 'withholding_cents'] as const) {
      const input = wrapper.get(`[data-test="fact-${key}"]`)
      expect(input.element.closest('label')!.textContent).toContain(scope)
      expect(wrapper.get(`[id="${input.attributes('aria-describedby')}"]`).text()).toBe(messages.nonprofitTaxJ6.factHints[key])
    }
    expect(wrapper.get('[data-test="fact-domestic_bank_account"]').attributes('aria-describedby')).toBeUndefined()
  })
})
