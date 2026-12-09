import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

/**
 * Mobilní autorizace v prohlížeči: úspěch i chyby, se kterými uživatel v prohlížeči
 * nic neudělá, končí v aplikaci. Adresa návratu se přijme jen pro adresu aplikace
 * a `state` z požadavku.
 */
const m = vi.hoisted(() => ({
  get: vi.fn(),
  post: vi.fn(),
  replace: vi.fn(),
  assign: vi.fn(),
  query: {} as Record<string, unknown>,
}))

vi.mock('@/api/client', () => ({ api: { get: m.get, post: m.post } }))
vi.mock('@/api/auth', () => ({ authApi: {} }))
vi.mock('@/security/webauthn', () => ({
  getCredential: vi.fn(),
  isWebAuthnAvailable: () => false,
  webAuthnErrorKey: () => null,
}))
vi.mock('vue-router', () => ({
  useRoute: () => ({ query: m.query }),
  useRouter: () => ({ replace: m.replace }),
}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

import McpOAuthContinue from '../McpOAuthContinue.vue'

const STATE = 'a'.repeat(64)
const CODE = 'b'.repeat(64)
const REDIRECT = 'myucto://oauth/callback'
const originalLocation = window.location

function target(params: Record<string, string> = {}): string {
  return `/api/auth/mobile/authorize?${new URLSearchParams({
    provider: 'google', state: STATE, code_challenge: 'c'.repeat(43), redirect_uri: REDIRECT, ...params,
  })}`
}

function failure(status: number, code: string, redirectUrl?: string) {
  return { response: { status, data: { error: { code, message: `server:${code}`, ...(redirectUrl ? { redirect_url: redirectUrl } : {}) } } } }
}

beforeEach(() => {
  vi.clearAllMocks()
  m.query = { target: target() }
  Object.defineProperty(window, 'location', {
    value: { ...originalLocation, assign: m.assign, replace: vi.fn() },
    configurable: true,
    writable: true,
  })
})

afterEach(() => {
  Object.defineProperty(window, 'location', { value: originalLocation, configurable: true, writable: true })
})

describe('McpOAuthContinue: návrat do mobilní aplikace', () => {
  it('chybu s adresou návratu pošle do aplikace a nechá tlačítko Zpět do aplikace', async () => {
    const location = `${REDIRECT}?state=${STATE}&error=myeet_license_expired`
    m.get.mockRejectedValueOnce(failure(402, 'myeet_license_expired', location))
    const wrapper = mount(McpOAuthContinue)
    await flushPromises()

    expect(m.assign).toHaveBeenCalledWith(location)
    expect(wrapper.get('[role="alert"]').text()).toBe('server:myeet_license_expired')
    const link = wrapper.get('a')
    expect(link.attributes('href')).toBe(location)
    expect(link.text()).toBe('mobile_authorize.back_to_app')
  })

  it.each([
    ['cizí state', `${REDIRECT}?state=${'f'.repeat(64)}&error=mobile_company_unavailable`],
    ['cizí adresa', `https://example.test/cb?state=${STATE}&error=mobile_company_unavailable`],
    ['jiná aplikace', `myucto-dev://oauth/callback?state=${STATE}&error=mobile_company_unavailable`],
    ['kód místo chyby bez kódu', `${REDIRECT}?state=${STATE}`],
  ])('adresu návratu z chyby nepřijme: %s', async (_case, location) => {
    m.get.mockRejectedValueOnce(failure(403, 'mobile_company_unavailable', location))
    const wrapper = mount(McpOAuthContinue)
    await flushPromises()

    expect(m.assign).not.toHaveBeenCalled()
    expect(wrapper.find('a').exists()).toBe(false)
    expect(wrapper.get('[role="alert"]').text()).toBe('mobile_authorize.failed')
  })

  it('úspěch po výběru firmy otevře aplikaci s kódem', async () => {
    m.get.mockResolvedValueOnce({ data: { email: 'user@example.test', companies: [{ id: 7, name: 'Firma' }] } })
    m.post.mockResolvedValueOnce({ data: { redirect_url: `${REDIRECT}?state=${STATE}&code=${CODE}` } })
    const wrapper = mount(McpOAuthContinue)
    await flushPromises()
    await wrapper.get('button').trigger('click')
    await flushPromises()

    expect(m.post).toHaveBeenCalledWith('/auth/mobile/authorize', expect.objectContaining({ supplier_id: 7, state: STATE }), expect.anything())
    expect(m.assign).toHaveBeenCalledWith(`${REDIRECT}?state=${STATE}&code=${CODE}`)
    expect(wrapper.get('a').text()).toBe('mobile_authorize.open_app')
  })

  it('úspěšná odpověď s chybou místo kódu aplikaci neotevře', async () => {
    m.get.mockResolvedValueOnce({ data: { email: 'user@example.test', companies: [{ id: 7, name: 'Firma' }] } })
    m.post.mockResolvedValueOnce({ data: { redirect_url: `${REDIRECT}?state=${STATE}&error=step_up_required` } })
    const wrapper = mount(McpOAuthContinue)
    await flushPromises()
    await wrapper.get('button').trigger('click')
    await flushPromises()

    expect(m.assign).not.toHaveBeenCalled()
    expect(wrapper.get('[role="alert"]').text()).toBe('mobile_authorize.failed')
  })
})
