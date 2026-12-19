import { beforeEach, describe, expect, it, vi } from 'vitest'

const m = vi.hoisted(() => ({
  enabled: false as boolean | undefined,
  clientRole: false,
  itemDescriptions: vi.fn(),
}))

vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ get isClientRole() { return m.clientRole } }) }))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ get currentSupplier() { return { id: 1, invoice_item_description_suggest: m.enabled } } }),
}))
vi.mock('@/api/invoices', () => ({ invoicesApi: { itemDescriptions: m.itemDescriptions } }))

import { useItemDescriptionSuggestions } from '../useItemDescriptionSuggestions'

describe('useItemDescriptionSuggestions', () => {
  beforeEach(() => {
    m.enabled = false
    m.clientRole = false
    m.itemDescriptions.mockReset()
  })

  it('bez volby firmy je vypnutý a nic nenačítá', async () => {
    m.enabled = undefined
    const s = useItemDescriptionSuggestions()
    expect(s.enabled.value).toBe(false)
    await s.suggest(0, 'servis')
    expect(m.itemDescriptions).not.toHaveBeenCalled()
    expect(s.suggestions[0]).toBeUndefined()
  })

  it('klientská role popisy firmy nenačítá ani se zapnutou volbou', async () => {
    m.enabled = true
    m.clientRole = true
    const s = useItemDescriptionSuggestions()
    expect(s.enabled.value).toBe(false)
    await s.suggest(0, 'servis')
    expect(m.itemDescriptions).not.toHaveBeenCalled()
  })

  it('se zapnutou volbou drží výsledky po řádcích a starší dotaz řádku zahodí', async () => {
    m.enabled = true
    let resolveOld!: (value: string[]) => void
    m.itemDescriptions
      .mockImplementationOnce(() => new Promise<string[]>(resolve => { resolveOld = resolve }))
      .mockResolvedValueOnce(['Servis kotle'])
      .mockResolvedValueOnce(['Doprava'])
    const s = useItemDescriptionSuggestions()
    expect(s.enabled.value).toBe(true)

    const old = s.suggest(0, 'se')
    await s.suggest(0, 'servis')
    await s.suggest(1, 'dop')
    resolveOld(['Starý výsledek'])
    await old

    expect(m.itemDescriptions).toHaveBeenNthCalledWith(1, 'se', 8, expect.any(AbortSignal))
    expect(m.itemDescriptions.mock.calls[0]![2].aborted).toBe(true)
    expect(s.suggestions[0]).toEqual(['Servis kotle'])
    expect(s.suggestions[1]).toEqual(['Doprava'])
  })
})
