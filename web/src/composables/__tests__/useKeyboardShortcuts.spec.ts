import { describe, expect, it, vi } from 'vitest'
import {
  defaultShortcutFor,
  formatShortcut,
  normalizeShortcut,
  isEditableShortcutTarget,
  shortcutAllowedInEditable,
  shortcutFromEvent,
  shortcutProblem,
  shortcutTypesCharacter,
} from '@/composables/useKeyboardShortcuts'

describe('keyboard shortcut helpers', () => {
  it('normalizes modifier order and cmd alias', () => {
    expect(normalizeShortcut('Shift + Alt + A')).toBe('alt+shift+a')
    expect(normalizeShortcut('Cmd + K')).toBe('ctrl+k')
  })

  it('formats a shortcut for display', () => {
    expect(formatShortcut('alt+shift+a', false)).toBe('Alt + Shift + A')
    expect(formatShortcut('ctrl+k', true)).toBe('Cmd + K')
    expect(formatShortcut('alt+1', true)).toBe('Option + 1')
  })

  it('omits the risky direct-search default on Apple platforms', () => {
    expect(defaultShortcutFor('search.global', true)).toBe('')
    expect(defaultShortcutFor('search.global', false)).toBe('alt+q')
    expect(defaultShortcutFor('new:/invoices/new', true)).toBe('alt+1')
  })

  it('requires a safe modifier and rejects browser or fixed app shortcuts', () => {
    expect(shortcutProblem('a')).toBe('modifier_required')
    expect(shortcutProblem('shift+a')).toBe('modifier_required')
    expect(shortcutProblem('ctrl+n')).toBe('reserved')
    expect(shortcutProblem('ctrl+alt+2')).toBe('reserved')
    expect(shortcutProblem('shift+alt+3')).toBe('reserved')
    expect(shortcutProblem('alt+1')).toBeNull()
  })

  it('uses physical digit keys independently of the Czech keyboard character', () => {
    expect(shortcutFromEvent(new KeyboardEvent('keydown', {
      key: '+',
      code: 'Digit1',
      altKey: true,
    }))).toBe('alt+1')
    expect(shortcutFromEvent(new KeyboardEvent('keydown', {
      key: '1',
      code: 'Digit1',
      altKey: true,
      shiftKey: true,
    }))).toBe('alt+shift+1')
    expect(shortcutFromEvent(new KeyboardEvent('keydown', {
      key: 'ě',
      code: 'Digit2',
      altKey: true,
    }))).toBe('alt+2')
  })

  it('ignores AltGraph character input', () => {
    const event = new KeyboardEvent('keydown', {
      key: '\\',
      code: 'KeyQ',
      ctrlKey: true,
      altKey: true,
    })
    vi.spyOn(event, 'getModifierState').mockImplementation(modifier => modifier === 'AltGraph')
    expect(shortcutFromEvent(event)).toBe('')
  })

  it('uses the physical letter for macOS Option shortcuts', () => {
    expect(shortcutFromEvent(new KeyboardEvent('keydown', {
      key: 'œ',
      code: 'KeyQ',
      altKey: true,
    }))).toBe('alt+q')
  })

  it('treats macOS Option+key that types a character as text, not a shortcut', () => {
    const at = new KeyboardEvent('keydown', { key: '@', code: 'Digit2', altKey: true })
    expect(shortcutFromEvent(at)).toBe('alt+2')
    expect(shortcutTypesCharacter(at, true)).toBe(true)
    expect(shortcutTypesCharacter(new KeyboardEvent('keydown', { key: 'Dead', code: 'KeyN', altKey: true }), true)).toBe(true)
    expect(shortcutTypesCharacter(at, false)).toBe(false)
    expect(shortcutTypesCharacter(new KeyboardEvent('keydown', { key: 'PageUp', code: 'PageUp', altKey: true }), true)).toBe(false)
    expect(shortcutTypesCharacter(new KeyboardEvent('keydown', { key: 'k', code: 'KeyK', metaKey: true, altKey: true }), true)).toBe(false)
  })

  it('recognizes editable targets and the actions allowed in them', () => {
    expect(isEditableShortcutTarget(document.createElement('input'))).toBe(true)
    expect(isEditableShortcutTarget(document.createElement('textarea'))).toBe(true)
    expect(isEditableShortcutTarget(document.createElement('button'))).toBe(false)
    expect(isEditableShortcutTarget(null)).toBe(false)
    expect(shortcutAllowedInEditable('search.global')).toBe(true)
    expect(shortcutAllowedInEditable('windows.switcher')).toBe(true)
    expect(shortcutAllowedInEditable('new:/purchase-invoices/new')).toBe(false)
  })
})
