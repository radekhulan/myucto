import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import type { RouteLocationNormalized } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useSessionSecurityStore } from '@/stores/sessionSecurity'
import { useSupplierStore } from '@/stores/supplier'
import { authorizationGuard, router } from '../index'

vi.mock('@/i18n', () => ({ ensureNamespaces: vi.fn().mockResolvedValue(undefined), namespacesForRoute: () => [] }))

const guard = (path: string) => authorizationGuard(router.resolve(path) as unknown as RouteLocationNormalized, undefined, { allowGlobalSideEffects: false })

describe('MyEET subscription notice', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    localStorage.clear()
    const auth = useAuthStore()
    auth.setupStatus = { needs_setup: false } as never
    auth.user = { id: 8, role: { type: 'staff' }, is_superadmin: false } as never
    auth.myeetCompanyBlocked = true
    useSessionSecurityStore().state = { session_state: 'active' } as never
  })

  it('shows the notice on a bookmarked agenda for a blocked account with no eligible company', async () => {
    expect(await guard('/invoices/42')).toEqual({ name: 'profile-subscription' })
    expect(await guard('/profile/subscription')).toBe(true)
    expect(await guard('/profile/password')).toBe(true)
    expect(await guard('/profile/display')).toBe(true)
  })

  it('keeps tokens and MCP connections reachable so a blocked company can revoke them', async () => {
    expect(await guard('/profile/api-tokens')).toBe(true)
    expect(await guard('/profile/mcp-server')).toBe(true)
  })

  it('keeps agendas of a usable company available', async () => {
    useAuthStore().permissions = { dashboard: 1, invoices: 1 }
    useSupplierStore().setAvailable([{ id: 12, company_name: 'Synthetic firm' } as never], 12)
    expect(await guard('/invoices/42')).toBe(true)
  })

  it('keeps active accounts and ordinary installations out of the notice', async () => {
    useAuthStore().myeetCompanyBlocked = false
    expect(await guard('/profile/subscription')).toEqual({ name: 'home' })
  })

  it('preserves required MFA', async () => {
    useAuthStore().user!.must_setup_mfa = true
    expect(await guard('/profile/subscription')).toEqual({ name: 'setup-mfa' })
  })
})
