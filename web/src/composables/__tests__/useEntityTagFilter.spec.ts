import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises } from '@vue/test-utils'

const m = vi.hoisted(() => ({ tagsEnabled: true, clientRole: false, tagsById: vi.fn() }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ isClientRole: m.clientRole }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { tags_enabled: m.tagsEnabled } }) }))
vi.mock('@/api/entityTags', async (original) => ({
  ...(await original<typeof import('@/api/entityTags')>()),
  tagsById: m.tagsById,
}))

import { useEntityTagFilter } from '../useEntityTagFilter'

describe('useEntityTagFilter', () => {
  beforeEach(() => {
    m.tagsEnabled = true
    m.clientRole = false
    m.tagsById.mockReset().mockResolvedValue([{ id: 42, name: 'Servis', color: '#16a34a' }, { id: 7, name: 'VIP', color: '#dc2626' }])
  })

  it('obnoví filtr z URL nebo uloženého filtru i s názvy a barvami štítků', async () => {
    const tags = useEntityTagFilter('clients')
    tags.restore('7,42')
    expect(tags.active.value).toBe('7,42')
    await flushPromises()
    expect(m.tagsById).toHaveBeenCalledWith('clients', '7,42')
    expect(tags.selection.value).toEqual([{ id: 7, name: 'VIP', color: '#dc2626' }, { id: 42, name: 'Servis', color: '#16a34a' }])
    expect(tags.label.value).toBe('VIP, Servis')
  })

  it('neplatnou hodnotu zahodí a Bez štítku nedohledává', async () => {
    const tags = useEntityTagFilter('projects')
    tags.restore('1;DROP')
    expect(tags.active.value).toBeUndefined()
    tags.restore('none')
    expect(tags.active.value).toBe('none')
    await flushPromises()
    expect(m.tagsById).not.toHaveBeenCalled()
  })

  it('bez zapnutých štítků nebo pro klientskou roli filtr neposílá', () => {
    m.tagsEnabled = false
    const disabled = useEntityTagFilter('clients')
    disabled.restore('7')
    expect(disabled.active.value).toBeUndefined()

    m.tagsEnabled = true
    m.clientRole = true
    const client = useEntityTagFilter('clients')
    client.add({ id: 7, name: 'VIP' })
    expect(client.active.value).toBeUndefined()
  })

  it('kliknutý štítek přidá do průniku jen jednou', () => {
    const tags = useEntityTagFilter('sales-quotes')
    tags.add({ id: 7, name: 'VIP' })
    tags.add({ id: 42, name: 'Servis' })
    tags.add({ id: 7, name: 'VIP' })
    expect(tags.active.value).toBe('7,42')
    tags.clear()
    expect(tags.active.value).toBeUndefined()
  })
})
