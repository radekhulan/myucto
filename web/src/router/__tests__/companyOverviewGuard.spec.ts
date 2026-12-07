import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import type { RouteLocationNormalized } from 'vue-router'

vi.mock('@/i18n', () => ({ ensureNamespaces: vi.fn().mockResolvedValue(undefined), namespacesForRoute: () => [] }))
vi.mock('../supplierDeepLink', () => ({ switchSupplierForDeepLink: vi.fn().mockResolvedValue(false) }))

import { router, authorizationGuard } from '../index'
import { useAuthStore } from '@/stores/auth'
import { useSessionSecurityStore } from '@/stores/sessionSecurity'
import { useSupplierStore } from '@/stores/supplier'

function signIn(type: 'staff' | 'client', permissions: Record<string, number>) {
  const auth = useAuthStore()
  auth.setupStatus = { needs_setup: false } as never
  auth.user = {
    id: 1, email: 'prehled@example.test', name: 'Synthetic User',
    role: { id: 9, name: 'Obchod', type, system_key: null },
    is_superadmin: false, is_instance_admin: false,
  } as never
  auth.permissions = permissions
  useSessionSecurityStore().state = { session_state: 'active' } as never
  useSupplierStore().setAvailable([{ id: 7 }] as never, 7)
  return auth
}
const resolve = (path: string) => router.resolve(path) as unknown as RouteLocationNormalized

describe('Přehled firmy (/portal)', () => {
  beforeEach(() => { setActivePinia(createPinia()); sessionStorage.clear() })

  it('interní role bez práva Přehled ho neotevře ani přímou adresou, i když má profile', async () => {
    signIn('staff', { profile: 2, invoices: 2 })
    expect(await authorizationGuard(resolve('/portal'))).toEqual({ name: 'invoices' })
  })

  it('interní role s právem Přehled ho otevře', async () => {
    signIn('staff', { profile: 2, dashboard: 1 })
    expect(await authorizationGuard(resolve('/portal'))).toBe(true)
  })

  it('klient ho má dál přes profile bez práva Přehled', async () => {
    signIn('client', { profile: 1 })
    expect(await authorizationGuard(resolve('/portal'))).toBe(true)
  })

  it('na vlastní doméně klienta zůstává vstupní stránkou i interní roli (bez smyčky přes home)', async () => {
    const auth = signIn('staff', { profile: 2 })
    auth.domainContext = {
      mode: 'custom', hostname: 'portal.example.test', origin: 'https://portal.example.test',
      locked: true, supplier_id: 7, purpose: 'portal', canonical_base_url: 'https://ucto.example.test',
    } as never
    expect(await authorizationGuard(resolve('/portal'))).toBe(true)
  })
})
