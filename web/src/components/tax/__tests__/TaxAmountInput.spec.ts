import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import TaxAmountInput from '../TaxAmountInput.vue'

describe('TaxAmountInput.vue', () => {
  it('odebrané pole s nečitelným textem zruší svoje označení, platné nic nehlásí', () => {
    for (const badInput of [true, false]) {
      const wrapper = mount(TaxAmountInput, { props: { modelValue: '' } })
      Object.defineProperty(wrapper.get('input').element, 'validity', { value: { badInput } })
      wrapper.unmount()
      expect(wrapper.emitted('unreadable')).toEqual(badInput ? [[false]] : undefined)
    }
  })
})
