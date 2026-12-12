import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { defineComponent, h, nextTick, ref } from 'vue'
import { useTabList } from '@/composables/useTabList'

const TABS = ['first', 'second', 'third'] as const
type Tab = typeof TABS[number]

const Host = defineComponent({
  setup() {
    const active = ref<Tab>('first')
    const tabs = useTabList('demo', () => TABS, () => active.value, tab => { active.value = tab })
    return () => h('div', [
      h('div', { role: 'tablist', onKeydown: tabs.onKeydown }, TABS.map(key => h('button', { ...tabs.tab(key), 'data-test': key }, key))),
      h('div', { ...tabs.panel(active.value), 'data-test': 'panel' }, active.value),
    ])
  },
})

describe('useTabList', () => {
  it('links tabs with their panels and moves the selection and focus with arrow, Home and End keys', async () => {
    const wrapper = mount(Host, { attachTo: document.body })
    const first = wrapper.get('[data-test="first"]')
    const panel = wrapper.get('[data-test="panel"]')
    expect(first.attributes()).toMatchObject({ role: 'tab', 'aria-selected': 'true', tabindex: '0', 'aria-controls': panel.attributes('id') })
    expect(panel.attributes('aria-labelledby')).toBe(first.attributes('id'))
    expect(wrapper.get('[data-test="second"]').attributes('tabindex')).toBe('-1')

    await first.trigger('keydown', { key: 'ArrowLeft' })
    await nextTick()
    expect(wrapper.get('[data-test="panel"]').text()).toBe('third')
    expect(document.activeElement).toBe(wrapper.get('[data-test="third"]').element)
    await wrapper.get('[data-test="third"]').trigger('keydown', { key: 'Home' })
    await nextTick()
    expect(wrapper.get('[data-test="panel"]').text()).toBe('first')
    await wrapper.get('[data-test="first"]').trigger('keydown', { key: 'End' })
    await nextTick()
    expect(wrapper.get('[data-test="panel"]').text()).toBe('third')
    wrapper.unmount()
  })
})
