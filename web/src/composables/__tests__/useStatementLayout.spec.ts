import { beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, ref } from 'vue'

const m = vi.hoisted(() => ({ prefs: null as unknown as { value: Record<string, unknown> }, patch: vi.fn() }))
vi.mock('@/composables/useUserPrefs', () => ({
  ensurePrefsLoaded: () => Promise.resolve(),
  getPagePrefs: () => m.prefs,
  patchPagePrefs: m.patch,
}))
import { useStatementLayout } from '../useStatementLayout'

beforeEach(() => {
  m.prefs = ref<Record<string, unknown>>({})
  m.patch.mockReset().mockImplementation((_page: string, patch: Record<string, unknown>) => { m.prefs.value = { ...m.prefs.value, ...patch } })
})

describe('useStatementLayout', () => {
  it('výchozí je vedle sebe a volba se uloží ke společným preferencím výkazů, ostatní volby nechá', () => {
    m.prefs.value = { options: { other: 1 } }
    const { layout } = effectScope().run(() => useStatementLayout())!
    expect(layout.value).toBe('side')
    layout.value = 'stack'
    expect(m.patch).toHaveBeenCalledWith('financial_statements', { options: { other: 1, statement_layout: 'stack' } })
    expect(layout.value).toBe('stack')
  })

  it('neznámou uloženou hodnotu bere jako výchozí', () => {
    m.prefs.value = { options: { statement_layout: 'grid' } }
    expect(effectScope().run(() => useStatementLayout())!.layout.value).toBe('side')
  })
})
