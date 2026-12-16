import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { mount } from '@vue/test-utils'
import { i18n } from '@/i18n'
import SearchInput from '../SearchInput.vue'

function mountWithModel(initial: string) {
  const value = ref(initial)
  const outerKeydown = vi.fn()
  const wrapper = mount(defineComponent({
    setup: () => () => h('div', { onKeydown: outerKeydown }, [
      h(SearchInput, { modelValue: value.value, 'onUpdate:modelValue': (v: string) => { value.value = v }, placeholder: 'Hledat' }),
    ]),
  }), { global: { plugins: [i18n] }, attachTo: document.body })
  return { wrapper, value, outerKeydown }
}

describe('SearchInput', () => {
  it('vlastní křížek vymaže text a je vidět jen s textem; nativní křížek je skrytý', async () => {
    const { wrapper, value } = mountWithModel('synthetic')
    const input = wrapper.get('[data-test="search-input"]')
    expect(input.classes()).toContain('[&::-webkit-search-cancel-button]:appearance-none')
    expect(input.attributes('placeholder')).toBe('Hledat')
    await wrapper.get('[data-test="search-clear"]').trigger('click')
    expect(value.value).toBe('')
    expect(wrapper.find('[data-test="search-clear"]').exists()).toBe(false)
    expect(document.activeElement).toBe(input.element)
    wrapper.unmount()
  })

  it('Esc vymaže text a dál se nešíří; v prázdném poli Esc propustí (např. zrušení výběru)', async () => {
    const { wrapper, value, outerKeydown } = mountWithModel('synthetic')
    const input = wrapper.get('[data-test="search-input"]')
    await input.trigger('keydown', { key: 'Escape' })
    expect(value.value).toBe('')
    expect(outerKeydown).not.toHaveBeenCalled()
    await input.trigger('keydown', { key: 'Escape' })
    expect(outerKeydown).toHaveBeenCalledOnce()
    wrapper.unmount()
  })
})
