import { describe, it, expect, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { reactive } from 'vue'

const i18n = vi.hoisted(() => ({ locale: null as unknown as { value: string } }))
vi.mock('vue-i18n', async (importOriginal) => {
  const { ref } = await import('vue')
  i18n.locale = ref('cs')
  return { ...await importOriginal<typeof import('vue-i18n')>(), useI18n: () => ({ t: (key: string) => key, locale: i18n.locale }) }
})

import TaxDateInput from '../TaxDateInput.vue'

describe('TaxDateInput.vue', () => {
  it('po přepnutí jazyka nechá nečitelný text i s chybou, platné datum přeformátuje', async () => {
    const unreadable = reactive(new Set<string>())
    const wrapper = mount(TaxDateInput, { props: { unreadable, modelValue: '2026-07-01' }, attachTo: document.body })
    const input = wrapper.get<HTMLInputElement>('input[type=text]')
    const czech = input.element.value
    await input.setValue('31. 2. 2026')
    await input.trigger('focusout')
    i18n.locale.value = 'en'
    await flushPromises()
    expect(input.element.value).toBe('31. 2. 2026')
    expect(wrapper.findAll('[data-testid=date-error]')).toHaveLength(1)
    expect(unreadable.size).toBe(1)
    expect(wrapper.emitted('update:modelValue')).toBeUndefined()

    i18n.locale.value = 'cs'
    await flushPromises()
    await input.setValue('1. 7. 2026')
    await input.trigger('blur')
    expect([input.element.value, unreadable.size]).toEqual([czech, 0])
    i18n.locale.value = 'en'
    await flushPromises()
    expect(input.element.value).not.toBe(czech)
    expect(unreadable.size).toBe(0)
  })
})
