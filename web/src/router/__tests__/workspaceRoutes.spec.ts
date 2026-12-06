import { describe, expect, it } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import type { RouteRecordRaw } from 'vue-router'
import { applyAuthorizationMeta, router } from '@/router'
import { createWorkspaceRoutes } from '@/router/workspaceRoutes'
import { useAuthStore } from '@/stores/auth'

function routeShape(routes: ReturnType<typeof createWorkspaceRoutes>) {
  return routes.map(route => ({
    path: route.path,
    name: route.name,
    meta: route.meta,
    redirect: Boolean(route.redirect),
    props: route.props,
    component: String(route.component),
  }))
}

describe('workspace route factory', () => {
  it('vrací čerstvé pole a čerstvé route záznamy', () => {
    const first = createWorkspaceRoutes()
    const second = createWorkspaceRoutes()

    expect(first).not.toBe(second)
    expect(first).not.toContainEqual(undefined)
    expect(first.length).toBeGreaterThan(100)
    expect(first[0]).not.toBe(second[0])

    first.splice(0, 1)
    expect(second.length).toBeGreaterThan(100)
  })

  it('udržuje stabilní routovou paritu mezi instancemi factory', () => {
    const first = createWorkspaceRoutes()
    const second = createWorkspaceRoutes()

    expect(routeShape(first)).toEqual(routeShape(second))
    expect(new Set(first.map(route => route.name)).size).toBe(first.length)
  })

  it('přesměruje kartu osoby na správný vztah a pole se zachováním povelu', () => {
    const alias = createWorkspaceRoutes().find(route => route.name === 'payroll-person')
    if (typeof alias?.redirect !== 'function') throw new Error('Chybí přesměrování karty osoby')
    const location = router.resolve('/payroll/people/12?person=99&employment=44&panel=jmhz_profile&field=jmhz_deep_mining_work_applies')

    expect(alias.redirect(location, router.currentRoute.value)).toEqual({
      name: 'payroll-people',
      query: { person: '12', employment: '44', panel: 'jmhz_profile', field: 'jmhz_deep_mining_work_applies' },
    })
  })

  it('obsahuje reprezentativní list/detail/editor a bezpečnostní metadata', () => {
    const routes = createWorkspaceRoutes()
    const byName = new Map(routes.map(route => [route.name, route]))

    expect(byName.get('purchase-invoices')?.path).toBe('purchase-invoices')
    expect(byName.get('purchase-invoice-detail')?.path).toBe('purchase-invoices/:id(\\d+)')
    expect(byName.get('purchase-invoice-edit')?.meta).toMatchObject({ requiresSupplier: true })
    expect(byName.get('accounting-journal')?.meta).toMatchObject({ requiresDoubleEntry: true })
    // Majetek a daňové odpisy vede i daňová evidence (§ 7b ZDP).
    // Úplnost dokladů (§ 7b odst. 1 ZDP) také.
    for (const name of ['accounting-assets', 'accounting-asset-new', 'accounting-asset-detail', 'accounting-asset-edit', 'accounting-document-completeness', 'accounting-small-assets', 'accounting-dimension-profit', 'dimension-stats']) {
      expect(byName.get(name)?.meta).toMatchObject({ requiresAccountingMode: true })
      expect(byName.get(name)?.meta?.requiresDoubleEntry).toBeUndefined()
    }
    expect(byName.get('accounting-setup-assistant')).toMatchObject({
      path: 'accounting/setup-assistant',
      meta: { requiresDoubleEntry: true, requiresSupplier: true },
    })
  })

  it('má po aplikaci guard metadat permission paritu s globálním routerem', () => {
    const paneRecords: RouteRecordRaw[] = [{
      path: '/',
      meta: { requiresAuth: true },
      children: createWorkspaceRoutes(),
    }]
    applyAuthorizationMeta(paneRecords)
    const paneRoutes = paneRecords[0]!.children ?? []

    for (const name of ['purchase-invoices', 'purchase-invoice-edit', 'accounting-journal', 'payroll-runs', 'group-stats']) {
      const globalMeta = router.getRoutes().find(route => route.name === name)?.meta
      const paneMeta = paneRoutes.find(route => route.name === name)?.meta
      expect(paneMeta, name).toEqual(globalMeta)
    }
    expect(paneRoutes.find(route => route.name === 'group-stats')?.meta).toMatchObject({
      permission: 'dashboard.portfolio', access: 'read', commercialOnly: true,
    })
  })

  it('pouští registr SVJ s právem property READ bez podmínky na účetní režim nebo právní formu', () => {
    const records: RouteRecordRaw[] = [{ path: '/', meta: { requiresAuth: true }, children: createWorkspaceRoutes() }]
    applyAuthorizationMeta(records)
    const route = (records[0]!.children ?? []).find(item => item.name === 'property-registry')!

    expect(route.path).toBe('property/registry')
    expect(route.meta).toMatchObject({ permission: 'property', access: 'read', requiresSupplier: true, commercialOnly: true })
    for (const item of (records[0]!.children ?? []).filter(child => String(child.name).startsWith('property-'))) {
      expect(item.meta?.commercialOnly, String(item.name)).toBe(true)
    }
    for (const gate of ['requiresDoubleEntry', 'requiresAccountingMode', 'requiresTaxEvidence', 'requiresVat', 'adminPlusOnly', 'superadminOnly']) {
      expect(route.meta?.[gate], gate).toBeUndefined()
    }
  })

  it('vyžaduje komerční licenci ve všech stránkách nabídek', () => {
    const routes = createWorkspaceRoutes()
    applyAuthorizationMeta(routes, true)
    for (const name of ['sales-quotes', 'sales-quote-new', 'sales-quote-detail']) {
      expect(routes.find(route => route.name === name)?.meta, name).toMatchObject({ commercialOnly: true })
      expect(router.getRoutes().find(route => route.name === name)?.meta, name).toMatchObject({ commercialOnly: true })
    }
  })

  it('otevře práh OSS s právem číst výkazy i mimo aktivní režim OSS', () => {
    const routes = createWorkspaceRoutes()
    applyAuthorizationMeta(routes, true)
    for (const records of [routes, router.getRoutes()]) {
      const threshold = records.find(route => route.name === 'reports-oss-threshold')
      const filing = records.find(route => route.name === 'reports-oss')
      expect(threshold?.meta).toMatchObject({ permission: 'reports', access: 'read', requiresSupplier: true, commercialOnly: true })
      expect(threshold?.meta?.requiresOss).toBeUndefined()
      expect(filing?.meta?.requiresOss).toBe(true)
    }
  })

  it('řídí importy a firemní číselníky jejich skutečnými oprávněními', () => {
    const records: RouteRecordRaw[] = [{
      path: '/',
      meta: { requiresAuth: true },
      children: createWorkspaceRoutes(),
    }]
    applyAuthorizationMeta(records)
    const byName = new Map((records[0]!.children ?? []).map(route => [route.name, route]))

    expect(byName.get('invoices-import')?.meta).toMatchObject({ permission: 'invoices', access: 'read' })
    expect(byName.get('purchase-invoices-import')?.meta).toMatchObject({
      permission: 'purchase_invoices',
      access: 'read',
    })

    setActivePinia(createPinia())
    const auth = useAuthStore()
    auth.$patch({
      user: { role: { type: 'staff' } } as never,
      permissions: { 'utilities.import': 2 },
    })
    const issuedGuard = byName.get('invoices-import')?.beforeEnter as () => unknown
    const purchaseGuard = byName.get('purchase-invoices-import')?.beforeEnter as () => unknown
    expect(issuedGuard()).toBe(true)
    expect(purchaseGuard()).toBe(true)

    auth.permissions = {}
    expect(issuedGuard()).toEqual({ path: '/invoices/export' })
    expect(purchaseGuard()).toEqual({ path: '/purchase-invoices/export' })

    auth.$patch({
      user: { role: { type: 'client' } } as never,
      permissions: { 'utilities.import': 2 },
    })
    expect(issuedGuard()).toEqual({ path: '/invoices/export' })
    expect(purchaseGuard()).toEqual({ path: '/purchase-invoices/export' })
    expect(byName.get('admin-codebooks')?.meta).toMatchObject({
      permission: 'settings.company',
      access: 'read',
    })
    expect(byName.get('admin-codebooks')?.meta?.superadminOnly).not.toBe(true)
    expect(byName.get('admin-support')?.meta).toMatchObject({
      permission: 'profile',
      access: 'read',
    })
    expect(byName.get('admin-support')?.meta?.superadminOnly).not.toBe(true)
    expect(byName.get('admin-bank-rule-templates')?.meta).toMatchObject({
      permission: 'bank.rules',
      access: 'read',
      requiresDoubleEntry: true,
    })
    expect(byName.get('admin-bank-rule-templates')?.meta?.superadminOnly).not.toBe(true)
    expect(byName.get('admin-suppliers')?.meta).toMatchObject({ adminPlusOnly: true })
    expect(byName.get('admin-suppliers')?.meta?.superadminOnly).not.toBe(true)
    expect(byName.get('admin-work-report-billing-templates')?.meta).toMatchObject({ permission: 'price_list', access: 'read', requiresSupplier: true })
    expect(byName.get('admin-work-report-billing-templates')?.meta?.requiresNoStock).not.toBe(true)
    expect(byName.get('admin-work-report-billing-templates')?.meta?.companyAdminOnly).not.toBe(true)
    expect(byName.get('admin-work-report-billing-templates')?.meta?.superadminOnly).not.toBe(true)
    for (const name of ['admin-price-list', 'admin-price-list-view', 'admin-price-list-new', 'admin-price-list-edit']) {
      expect(byName.get(name)?.meta).toMatchObject({
        permission: 'price_list',
        access: ['admin-price-list-new', 'admin-price-list-edit'].includes(name) ? 'write' : 'read',
        requiresNoStock: true,
      })
      expect(byName.get(name)?.meta?.superadminOnly).not.toBe(true)
      expect(byName.get(name)?.meta?.companyAdminOnly).not.toBe(true)
    }
  })
})
