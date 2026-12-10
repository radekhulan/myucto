import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

/**
 * Klíč žije jen tam, kde vznikl. Uživatel sdíleného účtu z více počítačů se pak
 * přihlašuje záložními kódy a nefunkční klíč v seznamu nepozná. Stránka mu to
 * řekne: vysvětlí vazbu klíče na zařízení a klíč dlouho nepoužitý při
 * přihlašování kódy označí jako zřejmě nefunkční.
 */
const m = vi.hoisted(() => ({
  load: vi.fn(), recoveryCodeStatus: vi.fn(), refresh: vi.fn(), securityRefresh: vi.fn(),
  auth: { allowedMfaMethods: ['passkey', 'totp'], requireMfa: false, user: { totp_enabled: false, auth_method: 'password' } as Record<string, unknown>, recoveryLoginPending: false } as Record<string, unknown>,
}))
vi.mock('@/api/auth', () => ({ authApi: {
  passkeys: m.load,
  recoveryCodeStatus: m.recoveryCodeStatus,
} }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ ...m.auth, refresh: m.refresh }) }))
vi.mock('@/stores/sessionSecurity', () => ({ useSessionSecurityStore: () => ({ refresh: m.securityRefresh }) }))
vi.mock('@/security/domainLogin', () => ({
  canonicalDomainLoginSessionCsrf: () => null, advanceCanonicalDomainLoginSession: vi.fn(),
}))
vi.mock('@/security/webauthn', () => ({
  isWebAuthnAvailable: () => true, createCredential: vi.fn(), getCredential: vi.fn(),
  webAuthnErrorKey: () => null,
}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key }) }))
vi.mock('@/components/security/RecoveryCodes.vue', () => ({ default: { template: '<div />' } }))
import Passkeys from '../Passkeys.vue'

function utcDaysAgo(days: number): string {
  return new Date(Date.now() - days * 86_400_000).toISOString().replace('T', ' ').replace('Z', '').slice(0, 26)
}

const oldKey = { id: 5, label: 'Windows Hello', transports: [], created_at: utcDaysAgo(60), last_used_at: utcDaysAgo(25) }
const freshKey = { id: 6, label: 'Mac', transports: [], created_at: utcDaysAgo(40), last_used_at: utcDaysAgo(2) }

beforeEach(() => {
  vi.clearAllMocks()
  m.auth.user = { totp_enabled: false, auth_method: 'password' }
  m.auth.recoveryLoginPending = false
  m.load.mockResolvedValue([oldKey, freshKey])
  m.refresh.mockResolvedValue(true)
})

describe('Přístupové klíče — navedení po přihlašování záložními kódy', () => {
  it('vysvětlí, že klíč patří zařízení, a poradí u sdíleného účtu', async () => {
    m.recoveryCodeStatus.mockResolvedValue({ remaining: 8, recent_recovery_logins: { count: 0, last_at: null } })
    const wrapper = mount(Passkeys)
    await flushPromises()

    const hint = wrapper.get('[data-test="passkey-device-hint"]').text()
    expect(hint).toContain('passkeys.device_bound_hint')
    expect(hint).toContain('passkeys.shared_account_hint')
    wrapper.unmount()
  })

  it('bez přihlášení záložním kódem žádný klíč neoznačí', async () => {
    m.recoveryCodeStatus.mockResolvedValue({ remaining: 8, recent_recovery_logins: { count: 0, last_at: null }, stale_passkey_days: 14 })
    const wrapper = mount(Passkeys)
    await flushPromises()

    expect(wrapper.findAll('[data-test="passkey-stale"]')).toHaveLength(0)
    wrapper.unmount()
  })

  it('při nedávných přihlášeních kódem označí jen klíč nepoužitý přes 14 dní', async () => {
    m.recoveryCodeStatus.mockResolvedValue({ remaining: 5, recent_recovery_logins: { count: 3, last_at: '2026-01-15T08:00:00Z' }, stale_passkey_days: 14 })
    const wrapper = mount(Passkeys)
    await flushPromises()

    const stale = wrapper.findAll('[data-test="passkey-stale"]')
    expect(stale).toHaveLength(1)
    expect(stale[0].text()).toContain('passkeys.stale_hint')
    expect(stale[0].text()).toContain(oldKey.last_used_at.slice(0, 10))
    wrapper.unmount()
  })

  it('v session ze záložního kódu rovnou nabídne potvrzení dalším kódem', async () => {
    m.auth.user = { totp_enabled: false, auth_method: 'recovery' }
    m.auth.recoveryLoginPending = true
    m.recoveryCodeStatus.mockResolvedValue({ remaining: 4, recent_recovery_logins: { count: 1, last_at: null }, stale_passkey_days: 14 })
    const wrapper = mount(Passkeys)
    await flushPromises()

    expect(wrapper.find('[data-test="passkey-recovery-code"]').exists()).toBe(true)
    expect(wrapper.get('[data-test="passkey-recovery-login-code-used"]').text()).toContain('"remaining":4')
    wrapper.unmount()
  })

  it('bez zbývajícího kódu potvrzení kódem nenabízí', async () => {
    m.auth.user = { totp_enabled: false, auth_method: 'recovery' }
    m.auth.recoveryLoginPending = true
    m.recoveryCodeStatus.mockResolvedValue({ remaining: 0, recent_recovery_logins: { count: 1, last_at: null } })
    const wrapper = mount(Passkeys)
    await flushPromises()

    expect(wrapper.find('[data-test="passkey-recovery-code"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="passkey-toggle-recovery"]').exists()).toBe(false)
    wrapper.unmount()
  })
})
