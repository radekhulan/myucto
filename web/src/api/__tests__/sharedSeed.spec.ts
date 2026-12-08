import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { AxiosAdapter } from 'axios'
import {
  forgetSharedResource, forgetSharedResponses, primeSharedSeed, recordSharedResponse, sharedSeedFor, takeSharedSeed,
} from '../sharedSeed'

describe('sdílené zázemí oken (hlavní stránka)', () => {
  beforeEach(() => forgetSharedResponses())

  it('předá jen čerstvé odpovědi téže firmy a jen známé adresy', () => {
    recordSharedResponse('/auth/me', 7, { user: { id: 1 } }, 1_000)
    recordSharedResponse('/user/preferences', 7, { 'table.bank': {} }, 1_000)
    recordSharedResponse('/auth/session/status', 7, { session_state: 'active' }, 1_000)
    recordSharedResponse('/bank-statements', 7, [], 1_000)
    recordSharedResponse('/user/filters', 8, [], 1_000)

    expect(sharedSeedFor(7, 2_000)).toEqual({
      '/auth/me': { user: { id: 1 } },
      '/user/preferences': { 'table.bank': {} },
      '/auth/session/status': { session_state: 'active' },
    })
    // Stav relace stárne rychleji než profil uživatele.
    expect(sharedSeedFor(7, 1_000 + 60_000)).toEqual({ '/auth/me': { user: { id: 1 } }, '/user/preferences': { 'table.bank': {} } })
    expect(sharedSeedFor(7, 1_000 + 600_000)).toBeUndefined()
    expect(sharedSeedFor(9, 2_000)).toBeUndefined()
    expect(sharedSeedFor(0, 2_000)).toBeUndefined()
  })

  it('zápis do agendy zapomene její zapamatované odpovědi', () => {
    recordSharedResponse('/user/preferences', 7, {}, 1_000)
    recordSharedResponse('/user/favorites', 7, [], 1_000)
    recordSharedResponse('/auth/me', 7, {}, 1_000)
    forgetSharedResource('user')
    expect(Object.keys(sharedSeedFor(7, 2_000) ?? {})).toEqual(['/auth/me'])
  })
})

describe('sdílené zázemí v okně pracovní plochy', () => {
  beforeEach(async () => {
    vi.resetModules()
    const { installWindowSupplierScope } = await import('@/workspace/supplierContext')
    installWindowSupplierScope({ windowId: 'window-3', supplierId: 7 })
  })

  it('okno převezme zázemí z protokolu a dané endpointy nevolá, další GET už jde na API', async () => {
    const { api } = await import('../client')
    const seed = await import('../sharedSeed')
    seed.primeSharedSeed({ '/auth/me': { user: { id: 1 } }, '/user/favorites': [{ id: 2 }], '/bank-statements': ['podvrh'] })
    const network = vi.fn<AxiosAdapter>(async config => ({ data: { fromApi: config.url }, status: 200, statusText: 'OK', headers: {}, config }))

    await expect(api.get('/auth/me', { adapter: network })).resolves.toMatchObject({ data: { user: { id: 1 } } })
    await expect(api.get('/user/favorites', { adapter: network })).resolves.toMatchObject({ data: [{ id: 2 }] })
    expect(network).not.toHaveBeenCalled()

    await expect(api.get('/auth/me', { adapter: network })).resolves.toMatchObject({ data: { fromApi: '/auth/me' } })
    await expect(api.get('/bank-statements', { adapter: network })).resolves.toMatchObject({ data: { fromApi: '/bank-statements' } })
    expect(network).toHaveBeenCalledTimes(2)
  })

  it('bez zázemí z protokolu (fallback) okno načte vše samo', async () => {
    const { api } = await import('../client')
    const seed = await import('../sharedSeed')
    seed.primeSharedSeed(undefined)
    const network = vi.fn<AxiosAdapter>(async config => ({ data: { fromApi: true }, status: 200, statusText: 'OK', headers: {}, config }))
    for (const url of ['/auth/me', '/auth/domain-context', '/auth/setup-status', '/user/preferences']) {
      await expect(api.get(url, { adapter: network })).resolves.toMatchObject({ data: { fromApi: true } })
    }
    expect(network).toHaveBeenCalledTimes(4)
  })

  it('GET s parametry ani zápis zázemí nespotřebují', async () => {
    const { api } = await import('../client')
    const seed = await import('../sharedSeed')
    seed.primeSharedSeed({ '/user/preferences': { all: true } })
    const network = vi.fn<AxiosAdapter>(async config => ({ data: { fromApi: true }, status: 200, statusText: 'OK', headers: {}, config }))
    await api.get('/user/preferences', { params: { keys: 'table.bank' }, adapter: network })
    expect(network).toHaveBeenCalledTimes(1)
    expect(seed.takeSharedSeed('/user/preferences')).toEqual({ data: { all: true } })
  })
})

describe('primeSharedSeed', () => {
  it('ignoruje neplatné zázemí', () => {
    primeSharedSeed(['/auth/me'])
    expect(takeSharedSeed('/auth/me')).toBeNull()
    primeSharedSeed({ '/auth/me': null })
    expect(takeSharedSeed('/auth/me')).toBeNull()
  })
})
