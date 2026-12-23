import { beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, reactive } from 'vue'

const m = vi.hoisted(() => ({ route: undefined as any, replace: vi.fn() }))
vi.mock('vue-router', () => ({ useRoute: () => m.route, useRouter: () => ({ replace: m.replace }) }))

import { useListQuery } from '../useListQuery'

describe('useListQuery', () => {
  let state: Record<string, string>
  const apply = vi.fn((query: Record<string, string>) => { state = { ...query } })
  const start = () => effectScope().run(() => useListQuery(() => state, apply))!

  beforeEach(() => {
    vi.clearAllMocks()
    state = {}
    m.route = reactive({ path: '/seznam', query: {} as Record<string, unknown> })
    m.replace.mockImplementation(async ({ query }) => { m.route.query = { ...query } })
  })

  it('zapíše filtry do adresy a po návratu je obnoví', async () => {
    const list = start()
    expect(list.restore()).toBe(false)
    state = { status: 'posted', page: '2' }
    list.sync()
    await nextTick()
    expect(m.route.query).toEqual({ status: 'posted', page: '2' })
    expect(apply).not.toHaveBeenCalled()
    list.sync()
    expect(m.replace).toHaveBeenCalledTimes(1)

    state = {}
    expect(start().restore()).toBe(true)
    expect(state).toEqual({ status: 'posted', page: '2' })
  })

  it('odkaz na tentýž seznam z nabídky použije jeho filtry', async () => {
    const list = start()
    list.restore()
    state = { status: 'posted' }
    list.sync()
    await nextTick()
    m.route.query = {}
    await nextTick()
    expect(apply).toHaveBeenCalledExactlyOnceWith({})
  })

  it('po odchodu na jinou stránku adresu ani filtry nemění', async () => {
    const list = start()
    list.restore()
    state = { status: 'posted' }
    m.route.path = '/seznam/7'
    m.route.query = { tab: 'x' }
    await nextTick()
    list.sync()
    expect(m.replace).not.toHaveBeenCalled()
    expect(apply).not.toHaveBeenCalled()
  })
})
