import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  captureSsoFragment,
  isMobileAuthorizeReturn,
  mobileAppCallback,
  mobileAppTarget,
  mobileLoginTarget,
  parseSsoFragment,
  relaySsoStepUpPopup,
  rememberPendingStepUp,
  resetSsoState,
  ssoErrorCode,
  ssoStepUpPopupMessage,
  ssoLoginUrl,
  ssoRequiredLoginPath,
  ssoReturnPath,
  takeSsoNotice,
  takeSsoStepUpProof,
  takeSsoStepUpReturn,
} from '../oidc'

function fakeLocation(hash: string) {
  return { hash, pathname: '/profile/api-tokens', search: '?x=1' }
}

describe('okno ověření citlivé operace', () => {
  const nonce = 'a'.repeat(32)

  it('z návratové adresy sestaví zprávu s proofem, chybou nebo nic', () => {
    expect(ssoStepUpPopupMessage({ pathname: '/sso/step-up', search: `?n=${nonce}`, hash: '#sso_step_up=p1&sso_operation=api_token.create' }))
      .toEqual({ nonce, token: 'p1', operation: 'api_token.create' })
    expect(ssoStepUpPopupMessage({ pathname: '/sso/step-up', search: `?n=${nonce}`, hash: '#sso_error=sso_cancelled' }))
      .toEqual({ nonce, error: 'sso_cancelled' })
    expect(ssoStepUpPopupMessage({ pathname: '/sso/step-up', search: '?n=kratky', hash: '#sso_step_up=p1&sso_operation=x' })).toBeNull()
    expect(ssoStepUpPopupMessage({ pathname: '/profile', search: `?n=${nonce}`, hash: '#sso_step_up=p1&sso_operation=x' })).toBeNull()
  })

  it('v okně ověření pošle výsledek kanálem a smaže ho z adresy', async () => {
    const received: unknown[] = []
    const listener = new BroadcastChannel('myucto-sso-step-up')
    listener.onmessage = e => received.push(e.data)
    const replaceState = vi.fn()
    const handled = relaySsoStepUpPopup(
      { pathname: '/sso/step-up', search: `?n=${nonce}`, hash: '#sso_step_up=p1&sso_operation=api_token.create' },
      { state: null, replaceState },
    )
    await new Promise(resolve => setTimeout(resolve, 20))
    listener.close()
    expect(handled).toBe(true)
    expect(replaceState).toHaveBeenCalledWith(null, '', '/sso/step-up')
    expect(received).toEqual([{ nonce, token: 'p1', operation: 'api_token.create' }])
  })

  it('mimo okno ověření nic nedělá', () => {
    const replaceState = vi.fn()
    expect(relaySsoStepUpPopup({ pathname: '/profile/api-tokens', search: '', hash: '#sso_step_up=p1&sso_operation=x' }, { state: null, replaceState })).toBe(false)
    expect(replaceState).not.toHaveBeenCalled()
  })
})

describe('fragment návratu od poskytovatele identity', () => {
  afterEach(() => resetSsoState())

  it('rozpozná proof, propojení i chybu', () => {
    expect(parseSsoFragment('#sso_step_up=abc%2Bdef&sso_operation=api_token.create'))
      .toEqual({ kind: 'step_up', token: 'abc+def', operation: 'api_token.create' })
    expect(parseSsoFragment('#sso_linked=1')).toEqual({ kind: 'linked' })
    expect(parseSsoFragment('#sso_error=sso_cancelled')).toEqual({ kind: 'error', code: 'sso_cancelled' })
    expect(parseSsoFragment('#sso_step_up=abc')).toBeNull()
    expect(parseSsoFragment('#section-2')).toBeNull()
    expect(parseSsoFragment('')).toBeNull()
  })

  it('proof vydá jen pro operaci, kterou tento prohlížeč vyžádal, a jen jednou', () => {
    rememberPendingStepUp('api_token.create', '/profile/api-tokens?x=1', 1000)
    const history = { state: { k: 1 }, replaceState: vi.fn() }
    captureSsoFragment(fakeLocation('#sso_step_up=tok&sso_operation=api_token.create'), history, 2000)
    expect(history.replaceState).toHaveBeenCalledWith({ k: 1 }, '', '/profile/api-tokens?x=1')
    expect(takeSsoStepUpProof('oidc.link')).toBeNull()
    expect(takeSsoStepUpProof('api_token.create')).toBe('tok')
    expect(takeSsoStepUpProof('api_token.create')).toBeNull()
  })

  it('proof s kontextem dialogu vydá jen stejnému kontextu a vrátí upřesnění', () => {
    rememberPendingStepUp('epo.certificate', '/reports/submissions', 1000, 'tax-submissions:submit:12')
    captureSsoFragment(fakeLocation('#sso_step_up=tok&sso_operation=epo.certificate'), { state: null, replaceState: vi.fn() }, 2000)
    expect(takeSsoStepUpProof('epo.certificate')).toBeNull()
    expect(takeSsoStepUpReturn('epo.certificate', 'tax')).toBeNull()
    expect(takeSsoStepUpReturn('epo.certificate', 'payroll-signing')).toBeNull()
    expect(takeSsoStepUpReturn('epo.certificate', 'tax-submissions')).toEqual({ token: 'tok', detail: 'submit:12' })
    expect(takeSsoStepUpReturn('epo.certificate', 'tax-submissions')).toBeNull()
  })

  it('cizí nebo prošlý proof zahodí, fragment ale z adresy odstraní', () => {
    const history = { state: null, replaceState: vi.fn() }
    captureSsoFragment(fakeLocation('#sso_step_up=tok&sso_operation=api_token.create'), history, 2000)
    expect(history.replaceState).toHaveBeenCalledOnce()
    expect(takeSsoStepUpProof('api_token.create')).toBeNull()

    rememberPendingStepUp('api_token.create', '/', 0)
    captureSsoFragment(fakeLocation('#sso_step_up=tok&sso_operation=api_token.create'), history, 16 * 60 * 1000)
    expect(takeSsoStepUpProof('api_token.create')).toBeNull()
  })

  it('propojení a chybu vydá jako jednorázovou hlášku', () => {
    const history = { state: null, replaceState: vi.fn() }
    captureSsoFragment(fakeLocation('#sso_linked=1'), history)
    expect(takeSsoNotice()).toEqual({ kind: 'linked' })
    expect(takeSsoNotice()).toBeNull()
    captureSsoFragment(fakeLocation('#sso_error=sso_already_linked'), history)
    expect(takeSsoNotice()).toEqual({ kind: 'error', code: 'sso_already_linked' })
  })

  it('bez fragmentu adresu nemění', () => {
    const history = { state: null, replaceState: vi.fn() }
    expect(captureSsoFragment(fakeLocation('#top'), history)).toBeNull()
    expect(history.replaceState).not.toHaveBeenCalled()
  })
})

describe('adresy přihlášení', () => {
  it('návratová cesta je relativní, bez fragmentu a mimo API', () => {
    expect(ssoReturnPath('/invoices?x=1#a')).toBe('/invoices?x=1')
    expect(ssoReturnPath('//evil.example')).toBe('/')
    expect(ssoReturnPath('https://evil.example')).toBe('/')
    expect(ssoReturnPath('/api/auth/me')).toBe('/')
    expect(ssoReturnPath('/a\\b')).toBe('/')
    expect(ssoReturnPath(undefined, '/x')).toBe('/x')
  })

  it('sestaví zahájení přihlášení a přesměrování po odmítnutém sezení', () => {
    expect(ssoLoginUrl('entra', '/invoices?x=1')).toBe('/api/auth/oidc/entra/login?return_to=%2Finvoices%3Fx%3D1')
    expect(ssoRequiredLoginPath('entra', '/invoices')).toBe('/login?sso_required=entra&return_to=%2Finvoices')
    expect(ssoRequiredLoginPath(undefined, '/login?x=1')).toBe('/login?sso_required=entra')
  })

  it('neznámý kód chyby spadne na obecnou hlášku', () => {
    expect(ssoErrorCode('sso_cancelled')).toBe('sso_cancelled')
    expect(ssoErrorCode('<script>')).toBe('generic')
    expect(ssoErrorCode(undefined)).toBe('generic')
  })
})

describe('návrat do mobilní aplikace', () => {
  const state = 'a'.repeat(64)
  const authorize = (params: Record<string, string>) => `/api/auth/mobile/authorize?${new URLSearchParams({
    provider: 'google', state, code_challenge: 'c'.repeat(43), redirect_uri: 'myucto://oauth/callback', ...params,
  })}`
  const continuePath = (target: string) => `/oauth/continue?${new URLSearchParams({ target })}`
  const mobile = continuePath(authorize({}))

  it('pozná návrat jen s povolenou adresou aplikace a platným state', () => {
    expect(mobileAppTarget(mobile)).toEqual({ redirect_uri: 'myucto://oauth/callback', state })
    expect(mobileAppTarget(continuePath(authorize({ redirect_uri: 'myucto-dev://oauth/callback' }))))
      .toEqual({ redirect_uri: 'myucto-dev://oauth/callback', state })
    for (const path of [
      null, '', '/', '/invoices', '/oauth/continue', continuePath('/oauth/authorize?state=x'),
      continuePath(authorize({ state: 'abc' })), continuePath(authorize({ state: state.toUpperCase() })),
      continuePath(authorize({ redirect_uri: 'https://example.test/callback' })),
      continuePath(`https://example.test${authorize({})}`), `/oauth/continue/x?target=${encodeURIComponent(authorize({}))}`,
      `//example.test${mobile}`, `${mobile}#x`, `${mobile}&x=${'a'.repeat(600)}`,
    ]) {
      expect(isMobileAuthorizeReturn(path), String(path)).toBe(false)
    }
  })

  it('po přihlášení přeskočí nabídku MFA a vynucené nastavení vrátí do aplikace', () => {
    expect(mobileLoginTarget(mobile, false)).toBe(mobile)
    const setup = mobileLoginTarget(mobile, true)
    expect(setup?.startsWith('/setup-mfa?')).toBe(true)
    expect(new URLSearchParams(setup?.split('?')[1]).get('return_to')).toBe(mobile)
    expect(mobileLoginTarget('/invoices', false)).toBeNull()
    expect(mobileLoginTarget('/invoices', true)).toBeNull()
  })

  it('do aplikace pustí jen odpověď pro stejnou adresu a state s kódem nebo chybou', () => {
    const target = { redirect_uri: 'myucto://oauth/callback', state }
    const code = 'b'.repeat(64)
    expect(mobileAppCallback(`myucto://oauth/callback?state=${state}&code=${code}`, target)).not.toBeNull()
    expect(mobileAppCallback(`myucto://oauth/callback?state=${state}&error=account_not_found`, target)).not.toBeNull()
    for (const location of [
      undefined, 'nesmysl', `myucto-dev://oauth/callback?state=${state}&code=${code}`,
      `https://oauth/callback?state=${state}&code=${code}`, `myucto://oauth/callback?state=${'b'.repeat(64)}&code=${code}`,
      `myucto://oauth/callback?state=${state}`, `myucto://oauth/callback?state=${state}&code=${code}&error=x`,
      `myucto://oauth/callback?state=${state}&code=short`, `myucto://oauth/callback?state=${state}&error=<x>`,
      `myucto://user:pw@oauth/callback?state=${state}&code=${code}`, `myucto://oauth/callback?state=${state}&code=${code}#x`,
    ]) {
      expect(mobileAppCallback(location, target), String(location)).toBeNull()
    }
    expect(mobileAppCallback(`https://example.test/?state=${state}&code=${code}`, { redirect_uri: 'https://example.test/', state })).toBeNull()
  })
})
