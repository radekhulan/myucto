import { describe, expect, it } from 'vitest'
import { frameShouldCaptureShortcut } from '@/workspace/frameShortcutFilter'

const globalShortcuts = new Set(['alt+2', 'alt+v', 'alt+w', 'alt+pageup', 'ctrl+k', 'alt+shift+1'])
const editableShortcuts = new Set(['alt+w', 'alt+pageup'])

function keydown(target: EventTarget, init: KeyboardEventInit): KeyboardEvent {
  const event = new KeyboardEvent('keydown', { bubbles: true, cancelable: true, ...init })
  Object.defineProperty(event, 'target', { value: target })
  // Testovací DOM hlásí AltGraph u každého Alt; skutečný prohlížeč jen u AltGr.
  Object.defineProperty(event, 'getModifierState', { value: () => false })
  return event
}

describe('frame shortcut filter', () => {
  const input = document.createElement('input')
  const body = document.body

  it('lets macOS Option+2 type @ in a field instead of opening a new purchase invoice', () => {
    const event = keydown(input, { key: '@', code: 'Digit2', altKey: true })
    expect(frameShouldCaptureShortcut(event, { globalShortcuts, editableShortcuts, apple: true })).toBe(false)
  })

  it('keeps Option+2 as a shortcut outside fields on macOS', () => {
    const event = keydown(body, { key: '@', code: 'Digit2', altKey: true })
    expect(frameShouldCaptureShortcut(event, { globalShortcuts, editableShortcuts, apple: true })).toBe(true)
  })

  it('does not take Option characters even for window shortcuts allowed in fields', () => {
    const typed = keydown(input, { key: '∑', code: 'KeyW', altKey: true })
    expect(frameShouldCaptureShortcut(typed, { globalShortcuts, editableShortcuts, apple: true })).toBe(false)
    const pane = keydown(input, { key: '⁄', code: 'Digit1', altKey: true, shiftKey: true })
    expect(frameShouldCaptureShortcut(pane, { globalShortcuts, editableShortcuts, apple: true })).toBe(false)
    const paging = keydown(input, { key: 'PageUp', code: 'PageUp', altKey: true })
    expect(frameShouldCaptureShortcut(paging, { globalShortcuts, editableShortcuts, apple: true })).toBe(true)
  })

  it('in a field only forwards shortcuts the host allowed there', () => {
    const create = keydown(input, { key: 'ě', code: 'Digit2', altKey: true })
    expect(frameShouldCaptureShortcut(create, { globalShortcuts, editableShortcuts, apple: false })).toBe(false)
    const switcher = keydown(input, { key: 'w', code: 'KeyW', altKey: true })
    expect(frameShouldCaptureShortcut(switcher, { globalShortcuts, editableShortcuts, apple: false })).toBe(true)
    const palette = keydown(input, { key: 'k', code: 'KeyK', ctrlKey: true })
    expect(frameShouldCaptureShortcut(palette, { globalShortcuts, editableShortcuts, apple: false })).toBe(true)
    const create2 = keydown(body, { key: 'ě', code: 'Digit2', altKey: true })
    expect(frameShouldCaptureShortcut(create2, { globalShortcuts, editableShortcuts, apple: false })).toBe(true)
  })

  it('ignores combinations the host does not handle', () => {
    const event = keydown(body, { key: 'x', code: 'KeyX', altKey: true })
    expect(frameShouldCaptureShortcut(event, { globalShortcuts, editableShortcuts, apple: false })).toBe(false)
  })
})
