import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const m = vi.hoisted(() => ({ search: vi.fn() }))

vi.mock('@/api/ruian', () => ({ searchRuianAddresses: m.search }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

import RuianAddressSelect from '../RuianAddressSelect.vue'

describe('RuianAddressSelect', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    m.search.mockReset()
  })
  afterEach(() => vi.useRealTimers())

  it('napsanou adresu hledá v ČÚZK a vybrané místo uloží kódem', async () => {
    m.search.mockResolvedValue([{ code: '21699984', address: 'Karlova 1, Staré Město, 11000 Praha 1' }])
    const w = mount(RuianAddressSelect, { props: { modelValue: '' }, attachTo: document.body })
    const input = w.get('input')
    await input.trigger('focus')
    await input.setValue('Karlova 1 Praha')
    await vi.advanceTimersByTimeAsync(300)
    await flushPromises()

    expect(m.search).toHaveBeenCalledWith('Karlova 1 Praha', expect.any(AbortSignal))
    const option = document.body.querySelector('[role="option"]') as HTMLElement
    expect(option.textContent).toContain('Karlova 1')
    option.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }))
    option.click()
    await flushPromises()

    expect(w.emitted('update:modelValue')?.at(-1)).toEqual(['21699984'])
    w.unmount()
  })

  it('číslo bere jako ruční kód a ČÚZK se neptá', async () => {
    const w = mount(RuianAddressSelect, { props: { modelValue: '' }, attachTo: document.body })
    const input = w.get('input')
    await input.trigger('focus')
    await input.setValue('21699984')
    await vi.advanceTimersByTimeAsync(300)
    await input.trigger('blur')
    await flushPromises()

    expect(m.search).not.toHaveBeenCalled()
    expect(w.emitted('update:modelValue')?.at(-1)).toEqual(['21699984'])
    w.unmount()
  })
})
