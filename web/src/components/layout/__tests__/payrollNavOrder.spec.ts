import { describe, expect, it, vi } from 'vitest'
import { payrollAgendaForRoute, payrollAgendaTabs, payrollMenuGroupForRoute, payrollMenuItems } from '@/pages/payroll/payrollNavigation'
import type { PermissionKey } from '@/security/permissions'

vi.mock('@/i18n', () => ({ ensureNamespaces: vi.fn(), namespacesForRoute: () => [] }))

import { router } from '@/router'

const admin = { can: () => true, isSuperadmin: true, payrollEnabled: true }

function role(...rights: PermissionKey[]) {
  return { ...admin, isSuperadmin: false, can: (key: PermissionKey) => rights.includes(key) }
}

describe('mzdové menu', () => {
  it('nabídne třináct položek se samostatným blokem nastavení', () => {
    const items = payrollMenuItems(router, admin)
    expect(items.map(item => item.to)).toEqual([
      '/payroll', '/payroll/month-guide', '/payroll/runs',
      '/payroll/people', '/payroll/time', '/payroll/absences', '/payroll/quick-inputs', '/payroll/components',
      '/payroll/payments', '/payroll/documents', '/payroll/submissions', '/admin/databox?payroll=1', '/payroll/settings',
    ])
    expect(items.slice(4, 8).map(item => item.label)).toEqual([
      'nav.payroll_time', 'nav.payroll_absences', 'nav.payroll_quick_inputs', 'nav.payroll_components',
    ])
    expect(items.filter(item => item.dividerBefore).map(item => item.to)).toEqual(['/payroll/people', '/payroll/payments', '/payroll/settings'])
  })

  it('dá omezeným rolím vstup na první povolenou záložku bez osiřelé čáry', () => {
    const restricted = role('payroll.documents', 'payroll.retention')
    expect(payrollMenuItems(router, restricted).map(({ to, dividerBefore }) => [to, dividerBefore])).toEqual([
      ['/payroll/documents', false], ['/payroll/retention', true],
    ])
    expect(payrollMenuItems(router, role('payroll.retention')).map(item => item.dividerBefore)).toEqual([false])
    expect(payrollMenuItems(router, role('payroll.enforcement.cooperation')).map(item => item.to))
      .toEqual(['/payroll/enforcement/cooperation'])
    expect(payrollAgendaTabs('people', router, role('payroll.insolvency'))).toEqual([])
  })

  it('zachová samostatná práva k legislativě, retenci a výmazu', () => {
    const limited = role('payroll.rulesets', 'payroll.retention')
    expect(payrollAgendaTabs('settings', router, limited).map(tab => tab.to.name))
      .toEqual(['payroll-rulesets', 'payroll-retention'])
    expect(payrollAgendaTabs('settings', router, { ...limited, payrollEnabled: false }).map(tab => tab.to.name))
      .toEqual(['payroll-rulesets'])
  })

  it('nabídku Mzdy zobrazí jen pro firmu se zapnutými mzdami', () => {
    expect(payrollMenuItems(router, { ...admin, payrollEnabled: false })).toEqual([])
    expect(payrollMenuItems(router, admin).map(item => item.to)).toContain('/payroll/settings')
  })

  it('přenese měsíc v kontrolách a určí skupinu starých odkazů', () => {
    const tabs = payrollAgendaTabs('runs', router, admin, { period: '2026-11', run: '42' })
    expect(tabs.map(tab => tab.to.fullPath)).toEqual([
      '/payroll/runs?period=2026-11', '/payroll/posting-reconciliation?period=2026-11', '/payroll/posting-detail?period=2026-11',
    ])
    expect(payrollAgendaForRoute('payroll-imports', { tab: 'attendance' })).toBe('time')
    expect(payrollAgendaForRoute('payroll-imports', { tab: 'posting_map' })).toBe('settings')
    expect(payrollAgendaForRoute('admin-databox', {})).toBeUndefined()
    expect(payrollAgendaForRoute('admin-databox', { payroll: '1' })).toBe('submissions')
  })

  it('zvýrazní jednu odpovídající položku pro platby, dokumenty, podání a schránku', () => {
    const items = payrollMenuItems(router, admin)
    const active = (name: string, query = {}) =>
      items.filter(item => item.group === payrollMenuGroupForRoute(name, query)).map(item => item.to)
    expect(active('payroll-payments')).toEqual(['/payroll/payments'])
    expect(active('payroll-documents')).toEqual(['/payroll/documents'])
    expect(active('payroll-annual-settlement')).toEqual(['/payroll/documents'])
    expect(active('payroll-submissions-tab', { period: '2026-11' })).toEqual(['/payroll/submissions'])
    expect(active('admin-databox', { payroll: '1', box: 'outbox' })).toEqual(['/admin/databox?payroll=1'])
    expect(payrollMenuGroupForRoute('admin-databox', {})).toBeUndefined()
  })

  it('oddělí v menu absenci od docházky a mzdové složky od rychlého vstupu', () => {
    const items = payrollMenuItems(router, role('payroll'))
    const relevant = items.filter(item => ['time', 'absences', 'inputs', 'components'].includes(item.group ?? ''))
    expect(relevant.map(item => [item.to, item.group, item.dividerBefore])).toEqual([
      ['/payroll/time', 'time', false],
      ['/payroll/absences', 'absences', false],
      ['/payroll/quick-inputs', 'inputs', false],
      ['/payroll/components', 'components', false],
    ])
    expect(payrollMenuGroupForRoute('payroll-travel', {})).toBe('time')
    expect(payrollMenuGroupForRoute('payroll-imports', { tab: 'attendance' })).toBe('time')
    expect(payrollMenuGroupForRoute('payroll-benefit-baskets', {})).toBe('components')
    expect(payrollAgendaForRoute('payroll-absences', {})).toBe('time')
    expect(payrollAgendaForRoute('payroll-components', {})).toBe('inputs')
  })

  it('nabídne import podání ČSSZ pod podáními i roli s přístupem pouze k importům', () => {
    const importPath = '/payroll/imports?tab=registration'
    const importer = role('payroll', 'payroll.inputs.write')
    expect(payrollAgendaTabs('submissions', router, importer, { environment: 'test' }).map(tab => tab.to.fullPath))
      .toEqual([importPath])
    expect(payrollMenuItems(router, importer).find(item => item.group === 'submissions')?.to).toBe(importPath)
    expect(payrollAgendaTabs('people', router, importer).find(tab => tab.name === 'payroll-imports')?.to.query)
      .toEqual({ tab: 'agreements' })
    expect(payrollAgendaForRoute('payroll-imports', { tab: 'pohoda_oic' })).toBe('people')
    expect(payrollAgendaForRoute('payroll-imports', { tab: 'registrations' })).toBe('submissions')
    expect(payrollAgendaForRoute('payroll-imports', { tab: 'registration' })).toBe('submissions')
  })

  it('nabídne schránku s právem zápisu a bránu jen superadminovi', () => {
    const readOnly = { ...role('payroll.submissions'), can: (key: PermissionKey, level: string) =>
      key === 'payroll.submissions' || (key === 'settings.signing' && level === 'read') }
    expect(payrollAgendaTabs('submissions', router, readOnly).map(tab => tab.to.name)).toEqual(['payroll-submissions'])
    expect(payrollMenuItems(router, readOnly).map(item => item.to)).toEqual(['/payroll/submissions'])
    expect(payrollMenuItems(router, role('settings.signing')).map(item => item.to)).toEqual(['/admin/databox?payroll=1'])
    expect(payrollMenuItems(router, { ...role('settings.signing'), payrollEnabled: false })).toEqual([])
    expect(payrollAgendaTabs('submissions', router, role('payroll.submissions', 'settings.signing')).map(tab => tab.to.name))
      .toEqual(['payroll-submissions', 'admin-databox'])
    expect(payrollAgendaTabs('submissions', router, admin).map(tab => tab.to.name))
      .toEqual(['payroll-submissions', 'payroll-imports', 'admin-databox', 'admin-isds-gateway'])
  })
})
