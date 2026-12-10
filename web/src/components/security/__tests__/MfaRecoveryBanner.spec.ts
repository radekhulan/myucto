import { beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick, reactive } from 'vue'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { createMemoryHistory, createRouter } from 'vue-router'
import { i18nMessages } from '../../../../tests/locales'

/**
 * Po přihlášení záložním kódem musí aplikace uživatele dovést k obnově faktoru.
 * Vzniklo z provozu: uživatel s nefunkčním přístupovým klíčem se týdny přihlašoval
 * záložními kódy, protože cestu k novému klíči v profilu neobjevil.
 */
const store = vi.hoisted(() => ({ state: null as any }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => store.state }))
vi.mock('@/security/webauthn', () => ({ isWebAuthnAvailable: () => true }))
import MfaRecoveryBanner from '../MfaRecoveryBanner.vue'

function czechPluralIndex(choice: number, choicesLength: number): number {
  const count = Math.abs(Math.trunc(choice))
  const index = count === 0 ? 0 : count === 1 ? 1 : count < 5 ? 2 : 3
  return Math.min(index, Math.max(choicesLength - 1, 0))
}

function authState(overrides: Record<string, unknown> = {}) {
  return reactive({
    user: { id: 7, totp_enabled: false, recovery_codes_remaining: 4 },
    isInstanceAdmin: false,
    allowedMfaMethods: ['passkey', 'totp'],
    recoveryLoginPending: false,
    recoveryCodesLow: false,
    ...overrides,
  })
}

async function mountBanner() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: { template: '<div />' } },
      { path: '/profile/password', component: { template: '<div />' } },
    ],
  })
  await router.push('/')
  await router.isReady()
  const i18n = createI18n({
    legacy: false,
    locale: 'cs',
    messages: { cs: i18nMessages.cs },
    pluralRules: { cs: czechPluralIndex },
  })
  const wrapper = mount(MfaRecoveryBanner, { global: { plugins: [router, i18n] } })
  await nextTick()
  return wrapper
}

beforeEach(() => {
  sessionStorage.clear()
})

describe('MfaRecoveryBanner', () => {
  it('po přihlášení záložním kódem nabídne nový klíč, TOTP i novou sadu a nejde zavřít', async () => {
    store.state = authState({ recoveryLoginPending: true, user: { id: 7, totp_enabled: false, recovery_codes_remaining: 5 } })
    const wrapper = await mountBanner()

    const banner = wrapper.get('[data-mfa-recovery-banner="recovery"]')
    expect(banner.text()).toContain('Přihlásili jste se záložním kódem.')
    expect(banner.text()).toContain('Zbývá vám 5 záložních kódů.')
    expect(banner.text()).toContain('zřejmě nefunguje')
    expect(wrapper.get('[data-test="mfa-recovery-add-passkey"]').attributes('href')).toBe('/profile/password?tab=passkeys')
    expect(wrapper.get('[data-test="mfa-recovery-enable-totp"]').attributes('href')).toBe('/profile/password?tab=totp')
    expect(wrapper.get('[data-test="mfa-recovery-regenerate"]').attributes('href')).toBe('/profile/password?tab=passkeys#recovery-codes')
    expect(wrapper.find('[data-test="mfa-recovery-step-up-hint"]').exists()).toBe(true)
    expect(wrapper.find('button').exists()).toBe(false)
  })

  it('bez dalšího kódu ukáže cestu přes reset správcem', async () => {
    store.state = authState({ recoveryLoginPending: true, user: { id: 7, totp_enabled: false, recovery_codes_remaining: 0 } })
    const wrapper = await mountBanner()

    expect(wrapper.text()).toContain('Další záložní kód už nemáte.')
    expect(wrapper.get('[data-test="mfa-recovery-no-codes"]').text()).toContain('reset dvoufázového ověření')
    expect(wrapper.find('[data-test="mfa-recovery-step-up-hint"]').exists()).toBe(false)
  })

  it('TOTP nenabízí, když už je zapnuté nebo ho politika nepovoluje', async () => {
    store.state = authState({ recoveryLoginPending: true, allowedMfaMethods: ['passkey'] })
    const wrapper = await mountBanner()

    expect(wrapper.find('[data-test="mfa-recovery-enable-totp"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="mfa-recovery-add-passkey"]').exists()).toBe(true)
  })

  it('po obnově faktoru zmizí a při docházející sadě zůstane jen mírné varování', async () => {
    store.state = authState({ recoveryLoginPending: false, recoveryCodesLow: true, user: { id: 7, totp_enabled: true, recovery_codes_remaining: 2 } })
    const wrapper = await mountBanner()

    expect(wrapper.find('[data-mfa-recovery-banner="recovery"]').exists()).toBe(false)
    expect(wrapper.get('[data-mfa-recovery-banner="low"]').text()).toContain('Zbývají vám jen 2 záložní kódy.')
  })

  it('varování na docházející sadu jde skrýt a vrátí se, když kód ubyde', async () => {
    store.state = authState({ recoveryCodesLow: true, user: { id: 7, totp_enabled: true, recovery_codes_remaining: 3 } })
    const wrapper = await mountBanner()

    await wrapper.get('[data-test="mfa-recovery-low-dismiss"]').trigger('click')
    expect(wrapper.find('[data-mfa-recovery-banner="low"]').exists()).toBe(false)

    store.state.user.recovery_codes_remaining = 2
    await nextTick()
    expect(wrapper.find('[data-mfa-recovery-banner="low"]').exists()).toBe(true)
  })

  it('účtu s dostatkem kódů ani technickému správci nic neukazuje', async () => {
    store.state = authState()
    expect((await mountBanner()).html()).not.toContain('data-mfa-recovery-banner')

    store.state = authState({ isInstanceAdmin: true, recoveryLoginPending: true })
    expect((await mountBanner()).html()).not.toContain('data-mfa-recovery-banner')
  })
})
