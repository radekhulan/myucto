import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'

vi.mock('@/i18n', () => ({ ensureNamespaces: vi.fn().mockResolvedValue(undefined), namespacesForRoute: () => [] }))
vi.mock('../supplierDeepLink', () => ({ switchSupplierForDeepLink: vi.fn().mockResolvedValue(false) }))

import { authorizationGuard, router } from '../index'
import { useAuthStore } from '@/stores/auth'
import { useSessionSecurityStore } from '@/stores/sessionSecurity'
import { useSupplierStore } from '@/stores/supplier'

function signIn(type: 'staff' | 'client') {
  const auth = useAuthStore()
  auth.setupStatus = { needs_setup: false } as never
  auth.user = {
    id: 8, email: 'pos-kitchen@example.invalid', name: 'Syntetická kuchyně',
    role: { type },
    is_superadmin: false,
  } as never
  useSessionSecurityStore().state = { session_state: 'active' } as never
  useSupplierStore().setAvailable([{ id: 7, company_name: 'Syntetická firma' }] as never, 7)
  return auth
}

const kitchen = () => router.resolve('/pos?gastro=kitchen') as never

describe('Přístup do kuchyně z prodejní pokladny', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    sessionStorage.clear()
  })

  it('povolí samostatnou kuchyni obsluze bez oprávnění k prodeji', async () => {
    const auth = signIn('staff')
    auth.permissions = { 'pos.kitchen': 1 }
    expect(auth.canWrite('invoices.create')).toBe(false)
    await expect(authorizationGuard(kitchen())).resolves.toBe(true)
  })

  it('neumožní klientskému profilu přístup ani při stejném přiděleném oprávnění', async () => {
    const auth = signIn('client')
    auth.permissions = { 'pos.kitchen': 2 }
    await expect(authorizationGuard(kitchen())).resolves.not.toBe(true)
  })
})
