import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const m = vi.hoisted(() => ({ options: vi.fn() }))

vi.mock('@/api/numberSeries', () => ({ numberSeriesApi: { options: m.options } }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

import NumberSeriesSelect from '../NumberSeriesSelect.vue'

function option(id: number, prefix: string) {
  return { id, name: prefix, label: '', storage: 'native', prefix, template: '{PREFIX}{YY}{CCCC}', next_preview: `${prefix}260001`, valid_to: null }
}

function options(userDefault: number | null) {
  return { kind: 'invoice', multiple: true, default_id: userDefault ?? 1, user_default_id: userDefault, series: [option(1, 'FA'), option(2, 'MB')] }
}

describe('NumberSeriesSelect', () => {
  beforeEach(() => vi.clearAllMocks())

  it('výchozí řadu uživatele zapíše do dokladu výslovně, ať náhled i vystavení jdou touž řadou', async () => {
    m.options.mockResolvedValue(options(2))
    const wrapper = mount(NumberSeriesSelect, { props: { scope: { module: 'invoices', type: 'invoice' }, modelValue: undefined } })
    await flushPromises()
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([2])
  })

  it('bez vlastní výchozí řady nechá doklad bez volby (výchozí řada druhu)', async () => {
    m.options.mockResolvedValue(options(null))
    const wrapper = mount(NumberSeriesSelect, { props: { scope: { module: 'invoices', type: 'invoice' }, modelValue: undefined } })
    await flushPromises()
    expect(wrapper.emitted('update:modelValue')).toBeUndefined()
  })

  it('výslovnou volbu nepřepíše a vypnutá předvolba vrátí jen řadu, kterou zapsala sama', async () => {
    m.options.mockResolvedValue(options(2))
    const chosen = mount(NumberSeriesSelect, { props: { scope: { module: 'invoices', type: 'invoice' }, modelValue: 1 } })
    await flushPromises()
    expect(chosen.emitted('update:modelValue')).toBeUndefined()

    const wrapper = mount(NumberSeriesSelect, { props: { scope: { module: 'invoices', type: 'invoice' }, modelValue: undefined } })
    await flushPromises()
    await wrapper.setProps({ modelValue: 2 })
    await wrapper.setProps({ applyUserDefault: false })
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([null])
  })
})
