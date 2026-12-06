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
    id: 1, email: 'uvod@example.test', name: 'Synthetic User',
    role: { id: 9, name: 'Obchod', type, system_key: null },
    is_superadmin: false, is_instance_admin: false,
  } as never
  auth.permissions = permissions
  useSessionSecurityStore().state = { session_state: 'active' } as never
  // Firma bez skladu, účetnictví a mezd: úvodní stránka nesmí záviset na modulech.
  useSupplierStore().setAvailable([{ id: 7, accounting_mode: null, stock_enabled: false, payroll_enabled: false }] as never, 7)
  return auth
}
const resolve = (path: string) => router.resolve(path) as unknown as RouteLocationNormalized

describe('úvodní stránka interní role bez práva Přehled', () => {
  beforeEach(() => { localStorage.clear(); sessionStorage.clear(); setActivePinia(createPinia()) })

  it('po přihlášení (/) dostane první agendu, kterou smí číst, a ta ho pustí', async () => {
    signIn('staff', { profile: 2, invoices: 2, purchase_invoices: 2, stock: 2 })
    expect(await authorizationGuard(resolve('/'))).toEqual({ name: 'invoices' })
    expect(await authorizationGuard(resolve('/invoices'))).toBe(true)
  })

  it.each(['/stats', '/purchase-stats', '/crm', '/portal', '/reports/dph', '/new-tab'])(
    'odepřená adresa %s vede rovnou na tutéž stránku', async (path) => {
      signIn('staff', { profile: 2, invoices: 2 })
      expect(await authorizationGuard(resolve(path))).toEqual({ name: 'invoices' })
    })

  it('modul, který firma nemá, vede přes přehled na tutéž stránku bez smyčky', async () => {
    signIn('staff', { profile: 2, invoices: 2, stock: 2 })
    expect(await authorizationGuard(resolve('/stock/items'))).toEqual({ name: 'home' })
    expect(await authorizationGuard(resolve('/'))).toEqual({ name: 'invoices' })
  })

  it.each([
    [{ purchase_invoices: 1, bank: 1, documents: 1 }, 'purchase-invoices', '/purchase-invoices'],
    [{ bank: 1, documents: 1 }, 'bank-statements', '/bank'],
    [{ documents: 1 }, 'documents', '/documents'],
  ])('pořadí podle menu: %o vede na %s', async (permissions, name, path) => {
    signIn('staff', { profile: 2, ...permissions })
    expect(await authorizationGuard(resolve('/'))).toEqual({ name })
    expect(await authorizationGuard(resolve(path))).toBe(true)
  })

  it('bez jediné takové agendy zůstane na přehledu jako dřív (bez smyčky)', async () => {
    signIn('staff', { profile: 2 })
    expect(await authorizationGuard(resolve('/'))).toBe(true)
    expect(await authorizationGuard(resolve('/stats'))).toEqual({ name: 'home' })
  })

  it('bez dostupné firmy ponechá na přehledu výzvu k založení nebo zpřístupnění firmy', async () => {
    signIn('staff', { profile: 2, invoices: 2 })
    useSupplierStore().setAvailable([], 0)
    expect(await authorizationGuard(resolve('/'))).toBe(true)
    expect(await authorizationGuard(resolve('/stats'))).toEqual({ name: 'home' })
  })

  it('s právem Přehled se nic nemění', async () => {
    signIn('staff', { profile: 2, dashboard: 1, invoices: 2 })
    expect(await authorizationGuard(resolve('/'))).toBe(true)
    expect(await authorizationGuard(resolve('/reports/dph'))).toEqual({ name: 'home' })
  })

  it('na vlastní doméně klienta vede odepřená stránka dál přes home na /portal', async () => {
    const auth = signIn('staff', { profile: 2, invoices: 2 })
    auth.domainContext = {
      mode: 'custom', hostname: 'portal.example.test', origin: 'https://portal.example.test',
      locked: true, supplier_id: 7, purpose: 'portal', canonical_base_url: 'https://ucto.example.test',
    } as never
    expect(await authorizationGuard(resolve('/bank'))).toEqual({ name: 'home' })
    expect(await authorizationGuard(resolve('/'))).toEqual({ path: '/portal' })
  })

  it('klientská role dál končí na Přehledu firmy', async () => {
    signIn('client', { profile: 1, invoices: 2 })
    expect(await authorizationGuard(resolve('/'))).toEqual({ name: 'portal' })
    expect(await authorizationGuard(resolve('/stats'))).toEqual({ name: 'portal' })
  })
})
