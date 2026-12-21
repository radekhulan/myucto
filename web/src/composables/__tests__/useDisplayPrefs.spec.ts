import { afterEach, describe, expect, it, vi } from 'vitest'
import { DISPLAY_DEFAULTS, initialStatementView, resolveDisplayPrefs, setLoadedDisplayPrefs } from '@/composables/useDisplayPrefs'

vi.mock('@/composables/useUserPrefs', () => ({ ensurePrefsLoaded: async () => undefined }))

describe('resolveDisplayPrefs', () => {
  it('bez uložených předvoleb vrací výchozí nastavení aplikace', () => {
    expect(resolveDisplayPrefs(null)).toEqual(DISPLAY_DEFAULTS)
    expect(DISPLAY_DEFAULTS).toMatchObject({
      posting_open: false, dimensions_open: false, preview_open: true, preview_placement: 'side',
      statement_hide_zero: true, statement_analytics: true, statement_unit: 'czk', statement_view: 'statement', estimate_open: true,
      statement_accrual_spread: true, statement_inventory_valuation: true,
    })
  })

  it('převezme platné hodnoty a neplatné zahodí', () => {
    const resolved = resolveDisplayPrefs({
      posting_open: true,
      dimensions_open: 'ano' as unknown as boolean,
      preview_placement: 'top' as unknown as 'side',
      statement_unit: 'thousands',
      preview_open: false,
      statement_accrual_spread: false,
      estimate_open: false,
    })
    expect(resolved.posting_open).toBe(true)
    expect(resolved.dimensions_open).toBe(false)
    expect(resolved.preview_placement).toBe('side')
    expect(resolved.statement_unit).toBe('thousands')
    expect(resolved.preview_open).toBe(false)
    expect(resolved.statement_accrual_spread).toBe(false)
    expect(resolved.estimate_open).toBe(false)
  })
})

describe('initialStatementView', () => {
  afterEach(() => setLoadedDisplayPrefs(null))

  it('bez předvolby otevře výkaz, s předvolbou záložku po účtech', async () => {
    expect(await initialStatementView({})).toBe('statement')
    setLoadedDisplayPrefs({ statement_view: 'accounts' })
    expect(await initialStatementView({})).toBe('accounts')
    setLoadedDisplayPrefs({ statement_view: 'jinak' as 'accounts' })
    expect(await initialStatementView({})).toBe('statement')
  })

  it('adresa má před předvolbou přednost', async () => {
    setLoadedDisplayPrefs({ statement_view: 'accounts' })
    expect(await initialStatementView({ view: 'statement' })).toBe('statement')
    expect(await initialStatementView({ scope: 'micro' })).toBe('statement')
    setLoadedDisplayPrefs({ statement_view: 'statement' })
    expect(await initialStatementView({ view: 'accounts' })).toBe('accounts')
  })
})
