import { afterEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { defineComponent, h } from 'vue'

const platform = vi.hoisted(() => ({ apple: true }))
vi.mock('@/utils/clientPlatform', () => ({ isApplePlatform: () => platform.apple }))

import { shouldHandleShortcut } from '@/composables/useKeyboardShortcuts'
import { useHotkey } from '@/composables/useHotkey'

afterEach(() => {
  document.body.innerHTML = ''
  platform.apple = true
})

function keydown(target: EventTarget, init: KeyboardEventInit): KeyboardEvent {
  const event = new KeyboardEvent('keydown', { bubbles: true, cancelable: true, ...init })
  target.dispatchEvent(event)
  return event
}

function input(): HTMLInputElement {
  const element = document.createElement('input')
  document.body.append(element)
  return element
}

describe('shouldHandleShortcut', () => {
  it('v poli na Macu nikdy nevezme Option+písmeno nebo číslici, které píše znak (ani přepínání oken)', () => {
    const field = input()
    const optionTwo = new KeyboardEvent('keydown', { key: '@', code: 'Digit2', altKey: true })
    Object.defineProperty(optionTwo, 'target', { value: field })
    expect(shouldHandleShortcut(optionTwo, { apple: true })).toBe(false)
    const optionW = new KeyboardEvent('keydown', { key: '∑', code: 'KeyW', altKey: true })
    Object.defineProperty(optionW, 'target', { value: field })
    expect(shouldHandleShortcut(optionW, { apple: true, actionId: 'windows.switcher' })).toBe(false)
    const dead = new KeyboardEvent('keydown', { key: 'Dead', code: 'KeyU', altKey: true })
    expect(shouldHandleShortcut(dead, { apple: true, editable: true })).toBe(false)
  })

  it('mimo pole zkratku vezme i na Macu', () => {
    const optionW = new KeyboardEvent('keydown', { key: '∑', code: 'KeyW', altKey: true })
    Object.defineProperty(optionW, 'target', { value: document.body })
    expect(shouldHandleShortcut(optionW, { apple: true, actionId: 'windows.switcher' })).toBe(true)
  })

  it('v poli na Windows nechá přepínání oken a hledání, ostatní akce ne', () => {
    const altW = new KeyboardEvent('keydown', { key: 'w', code: 'KeyW', altKey: true })
    expect(shouldHandleShortcut(altW, { apple: false, editable: true, actionId: 'windows.switcher' })).toBe(true)
    expect(shouldHandleShortcut(altW, { apple: false, editable: true, actionId: 'nav:/invoices' })).toBe(false)
  })

  it('obyčejný znak v poli zkratkou není, Ctrl+S a Escape ano', () => {
    expect(shouldHandleShortcut(new KeyboardEvent('keydown', { key: 'a' }), { editable: true })).toBe(false)
    expect(shouldHandleShortcut(new KeyboardEvent('keydown', { key: 's', ctrlKey: true }), { editable: true })).toBe(true)
    expect(shouldHandleShortcut(new KeyboardEvent('keydown', { key: 'Escape' }), { editable: true })).toBe(true)
  })
})

describe('useHotkey v poli', () => {
  it('Option+2 v inputu na Macu nevolá handler ani preventDefault, mimo pole ano', () => {
    const handler = vi.fn((event: KeyboardEvent) => event.preventDefault())
    const wrapper = mount(defineComponent({ setup() { useHotkey('alt+@', handler); return () => h('div') } }), { attachTo: document.body })
    const field = input()
    const typed = keydown(field, { key: '@', code: 'Digit2', altKey: true })
    expect(handler).not.toHaveBeenCalled()
    expect(typed.defaultPrevented).toBe(false)
    const outside = keydown(document.body, { key: '@', code: 'Digit2', altKey: true })
    expect(handler).toHaveBeenCalledTimes(1)
    expect(outside.defaultPrevented).toBe(true)
    wrapper.unmount()
  })

  it('písmenná zkratka bez modifikátoru v poli nezasáhne', () => {
    const handler = vi.fn()
    const wrapper = mount(defineComponent({ setup() { useHotkey('j', handler); return () => h('div') } }), { attachTo: document.body })
    keydown(input(), { key: 'j' })
    expect(handler).not.toHaveBeenCalled()
    keydown(document.body, { key: 'j' })
    expect(handler).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })
})
