import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { AxiosError, type AxiosAdapter } from 'axios'
import { api } from '../client'

function licenseDenied(code: string): AxiosAdapter {
  return async config => {
    throw new AxiosError('payment required', 'ERR_BAD_REQUEST', config, null, {
      data: { error: { code } }, status: 402, statusText: 'Payment Required', headers: {}, config,
    })
  }
}

describe('MyEET company expiry response', () => {
  const originalLocation = window.location
  const replace = vi.fn()

  beforeEach(() => {
    replace.mockClear()
    Object.defineProperty(window, 'location', { configurable: true, value: { pathname: '/invoices', replace } })
  })
  afterEach(() => {
    Object.defineProperty(window, 'location', { configurable: true, value: originalLocation })
  })

  it('leaves the current view when company access expires', async () => {
    await expect(api.get('/invoices', { adapter: licenseDenied('myeet_license_expired') })).rejects.toBeInstanceOf(AxiosError)
    expect(replace).toHaveBeenCalledOnce()
    expect(replace).toHaveBeenCalledWith('/profile/subscription')
  })

  it('leaves read-only errors and native authorization in their existing flows', async () => {
    const readonly = vi.fn()
    window.addEventListener('myinvoice:myeet-readonly', readonly)
    try {
      await expect(api.post('/invoices', {}, { adapter: licenseDenied('myeet_license_readonly') })).rejects.toBeInstanceOf(AxiosError)
      await expect(api.get('/auth/mobile/authorize', { adapter: licenseDenied('myeet_license_expired') })).rejects.toBeInstanceOf(AxiosError)
    } finally {
      window.removeEventListener('myinvoice:myeet-readonly', readonly)
    }
    expect(replace).not.toHaveBeenCalled()
    // Zápis v ochranné lhůtě jen ohlásí, aby se ukázala cesta k úhradě; čtení zůstává.
    expect(readonly).toHaveBeenCalledOnce()
  })
})
