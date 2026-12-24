import { afterEach, describe, expect, it, vi } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'

vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ hasCommercialFeatures: true, canRead: () => true }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { stock_enabled: true } }) }))
import StockDescriptionField from '../StockDescriptionField.vue'

// Nabídka skladových karet v popisu řádku: stav skladu u každé karty (nula = varování)
// a Shift+Enter, který vždy zalomí řádek popisu místo výběru karty.

let wrapper: VueWrapper | null = null
afterEach(() => {
  wrapper?.unmount()
  wrapper = null
  document.body.innerHTML = ''
})

const options = [
  { value: 1, label: 'A-1 - Šroub', secondary: 'ks', badge: 'skladem 12 ks', badgeTone: 'neutral' as const },
  { value: 2, label: 'A-2 - Matice', secondary: 'ks', badge: 'skladem 0 ks', badgeTone: 'warning' as const },
  { value: 3, label: 'A-3 - Montáž', secondary: 'h' },
]

async function openMenu() {
  wrapper = mount(StockDescriptionField, {
    attachTo: document.body,
    props: { description: 'A-', stockItemId: null, stockEnabled: true, multiline: true, options },
  })
  await wrapper.find('textarea').trigger('focus')
  await nextTick()
  return wrapper
}

function optionButtons(): HTMLElement[] {
  return Array.from(document.body.querySelectorAll<HTMLElement>('[role="option"]'))
}

describe('StockDescriptionField', () => {
  it('kód připojené karty vede na kartu v nové záložce a rozepsaný řádek nechá být', async () => {
    wrapper = mount(StockDescriptionField, {
      props: { description: 'Šroub', stockItemId: 1, stockEnabled: true, selectedOption: { value: 1, label: 'A-1 - Šroub' } },
      global: { stubs: { RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' } } },
    })
    const link = wrapper.get('a')
    expect(link.attributes()).toMatchObject({ href: '/stock/items/1', target: '_blank' })
    expect(link.text()).toContain('A-1')
    await link.trigger('click')
    expect(wrapper.emitted('open-item')).toHaveLength(1)
    expect(wrapper.emitted('select')).toBeUndefined()
  })

  it('ukáže u karty stav skladu a nulový stav zvýrazní jako varování', async () => {
    await openMenu()
    const [first, second, third] = optionButtons()
    const ok = first.querySelector('[data-test="stock-option-badge"]')!
    const zero = second.querySelector('[data-test="stock-option-badge"]')!
    expect(ok.textContent).toContain('skladem 12 ks')
    expect(ok.className).not.toContain('warning')
    expect(zero.textContent).toContain('skladem 0 ks')
    expect(zero.className).toContain('warning')
    expect(third.querySelector('[data-test="stock-option-badge"]')).toBeNull()
  })

  it('Enter vybere zvýrazněnou kartu, Shift+Enter ji nevybere a nechá zalomení řádku', async () => {
    const w = await openMenu()
    const textarea = w.find('textarea')

    const shiftEnter = new KeyboardEvent('keydown', { key: 'Enter', shiftKey: true, cancelable: true, bubbles: true })
    textarea.element.dispatchEvent(shiftEnter)
    await nextTick()
    expect(shiftEnter.defaultPrevented).toBe(false)
    expect(w.emitted('select')).toBeUndefined()

    const enter = new KeyboardEvent('keydown', { key: 'Enter', cancelable: true, bubbles: true })
    textarea.element.dispatchEvent(enter)
    await nextTick()
    expect(enter.defaultPrevented).toBe(true)
    expect(w.emitted('select')).toEqual([[1]])
  })
})

// Našeptávač dříve použitých popisů (volba firmy): bez volby pole beze změny, s volbou
// nabídne popisy za skladovými kartami a Enter je vezme jen po výběru šipkou.
describe('StockDescriptionField – dříve použité popisy', () => {
  const texts = ['Servis kotle, roční prohlídka', 'Servis tepelného čerpadla']

  function key(el: Element, name: string) {
    const event = new KeyboardEvent('keydown', { key: name, cancelable: true, bubbles: true })
    el.dispatchEvent(event)
    return event
  }

  it('bez volby nic nenačítá a šipka ani Enter se nezachytí', async () => {
    vi.useFakeTimers()
    try {
      wrapper = mount(StockDescriptionField, {
        attachTo: document.body,
        props: { description: '', stockItemId: null, multiline: true, textSuggestions: texts },
      })
      const textarea = wrapper.find('textarea')
      await textarea.setValue('Servis')
      vi.advanceTimersByTime(1000)
      await nextTick()
      expect(wrapper.emitted('suggest')).toBeUndefined()
      expect(document.body.querySelector('[role="listbox"]')).toBeNull()
      expect(key(textarea.element, 'ArrowDown').defaultPrevented).toBe(false)
      expect(key(textarea.element, 'Enter').defaultPrevented).toBe(false)
    } finally {
      vi.useRealTimers()
    }
  })

  it('bez skladu nabídne popisy, Enter bez výběru zalomí řádek a šipka s Enterem popis vyplní', async () => {
    vi.useFakeTimers()
    try {
      wrapper = mount(StockDescriptionField, {
        attachTo: document.body,
        props: { description: '', stockItemId: null, multiline: true, textSuggest: true, textSuggestionsLabel: 'Dříve použité' },
      })
      const textarea = wrapper.find('textarea')
      await textarea.setValue('S')
      vi.advanceTimersByTime(400)
      expect(wrapper.emitted('suggest')).toBeUndefined()
      await textarea.setValue('Servis')
      vi.advanceTimersByTime(400)
      expect(wrapper.emitted('suggest')).toEqual([['Servis']])

      await wrapper.setProps({ description: 'Servis', textSuggestions: texts })
      const items = Array.from(document.body.querySelectorAll<HTMLElement>('[data-test="description-suggestion"]'))
      expect(items.map(el => el.textContent?.trim())).toEqual(texts)
      expect(document.body.textContent).toContain('Dříve použité')

      expect(key(textarea.element, 'Enter').defaultPrevented).toBe(false)
      expect(wrapper.emitted('update:description')?.at(-1)).toEqual(['Servis'])

      expect(key(textarea.element, 'ArrowDown').defaultPrevented).toBe(true)
      expect(key(textarea.element, 'ArrowDown').defaultPrevented).toBe(true)
      await nextTick()
      expect(key(textarea.element, 'Enter').defaultPrevented).toBe(true)
      expect(wrapper.emitted('update:description')?.at(-1)).toEqual([texts[1]])
      expect(wrapper.emitted('select')).toBeUndefined()
    } finally {
      vi.useRealTimers()
    }
  })

  it('se skladem zůstanou karty první a Enter na kartě vybere kartu', async () => {
    wrapper = mount(StockDescriptionField, {
      attachTo: document.body,
      props: { description: 'Se', stockItemId: null, stockEnabled: true, multiline: true, options, textSuggest: true, textSuggestions: texts },
    })
    const textarea = wrapper.find('textarea')
    await textarea.trigger('focus')
    await nextTick()
    const labels = optionButtons().map(el => el.textContent?.trim() ?? '')
    expect(labels.slice(0, 3).every((label, i) => label.includes(options[i].label))).toBe(true)
    expect(labels.slice(3)).toEqual(texts)

    expect(key(textarea.element, 'Enter').defaultPrevented).toBe(true)
    expect(wrapper.emitted('select')).toEqual([[1]])
    expect(wrapper.emitted('update:description')).toBeUndefined()
  })

  it('se skladem šipkou za kartami vybere dříve použitý popis', async () => {
    wrapper = mount(StockDescriptionField, {
      attachTo: document.body,
      props: { description: 'Se', stockItemId: null, stockEnabled: true, multiline: true, options, textSuggest: true, textSuggestions: texts },
    })
    const textarea = wrapper.find('textarea')
    await textarea.trigger('focus')
    await nextTick()
    for (let i = 0; i < 3; i++) key(textarea.element, 'ArrowDown')
    await nextTick()
    expect(key(textarea.element, 'Enter').defaultPrevented).toBe(true)
    expect(wrapper.emitted('update:description')).toEqual([[texts[0]]])
    expect(wrapper.emitted('select')).toBeUndefined()
  })
})
