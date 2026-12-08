import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { AxiosError, type AxiosAdapter, type InternalAxiosRequestConfig } from 'axios'
import { api, rateLimitRetryDelay, setRateLimitMessage } from '../client'

function limited(config: InternalAxiosRequestConfig, headers: Record<string, string> = {}): never {
  throw new AxiosError('limited', 'ERR_BAD_REQUEST', config, null, {
    data: '{"error":{"code":"rate_limited","message":"Příliš mnoho pokusů. Zkus to později."}}',
    status: 429,
    statusText: 'Too Many Requests',
    headers,
    config,
  })
}

describe('429 rate_limited', () => {
  const notice = vi.fn()
  beforeEach(() => {
    vi.useFakeTimers()
    setRateLimitMessage(() => 'Příliš mnoho požadavků, zkuste to za chvíli.')
    window.addEventListener('myucto:rate-limited', notice)
  })
  afterEach(() => {
    vi.useRealTimers()
    window.removeEventListener('myucto:rate-limited', notice)
    notice.mockClear()
  })

  it('GET po Retry-After jednou zopakuje a uživatele nevyruší', async () => {
    let calls = 0
    const adapter: AxiosAdapter = async config => {
      calls++
      if (calls === 1) limited(config, { 'retry-after': '2' })
      return { data: { ok: true }, status: 200, statusText: 'OK', headers: {}, config }
    }
    const pending = api.get('/bank-statements', { adapter })
    await vi.advanceTimersByTimeAsync(1999)
    expect(calls).toBe(1)
    await vi.advanceTimersByTimeAsync(1)
    await expect(pending).resolves.toMatchObject({ data: { ok: true } })
    expect(calls).toBe(2)
    expect(notice).not.toHaveBeenCalled()
  })

  it('druhé 429 už neopakuje a místo syrové odpovědi ohlásí srozumitelnou hlášku', async () => {
    let calls = 0
    const adapter: AxiosAdapter = async config => { calls++; return limited(config) }
    const pending = api.get('/auth/me', { adapter })
    const assertion = expect(pending).rejects.toMatchObject({
      response: { status: 429, data: { error: { code: 'rate_limited', message: 'Příliš mnoho požadavků, zkuste to za chvíli.' } } },
    })
    await vi.advanceTimersByTimeAsync(1500)
    await assertion
    expect(calls).toBe(2)
    expect(notice).toHaveBeenCalledTimes(1)
  })

  it.each(['post', 'put', 'patch', 'delete'] as const)('zápis %s neopakuje', async method => {
    let calls = 0
    const adapter: AxiosAdapter = async config => { calls++; return limited(config) }
    await expect(api.request({ method, url: '/bank-statements/1/match', adapter })).rejects.toBeInstanceOf(AxiosError)
    await vi.advanceTimersByTimeAsync(20_000)
    expect(calls).toBe(1)
    expect(notice).toHaveBeenCalledTimes(1)
  })

  it('prodleva podle Retry-After má strop a bez hlavičky krátký výchozí čas', () => {
    expect(rateLimitRetryDelay('3')).toBe(3000)
    expect(rateLimitRetryDelay('600')).toBe(10_000)
    expect(rateLimitRetryDelay(undefined)).toBe(1500)
    expect(rateLimitRetryDelay('nesmysl')).toBe(1500)
  })
})
