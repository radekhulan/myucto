import type { LocationQuery, LocationQueryRaw, RouteLocationResolved, Router } from 'vue-router'
import type { AccessLevel, PermissionKey } from '@/security/permissions'

interface PayrollTab {
  name: string
  label: string
  query?: LocationQueryRaw
  takeover?: boolean
  deductions?: boolean
}

export type PayrollAgenda = 'runs' | 'people' | 'time' | 'inputs' | 'outputs' | 'submissions' | 'settings'
export type PayrollMenuGroup = Exclude<PayrollAgenda, 'outputs'> | 'payments' | 'documents' | 'databox'

const TABS: Record<PayrollAgenda, PayrollTab[]> = {
  runs: [
    { name: 'payroll-runs', label: 'nav.payroll_runs' },
    { name: 'payroll-posting-reconciliation', label: 'nav.payroll_posting_reconciliation' },
    { name: 'payroll-posting-detail', label: 'nav.payroll_posting_detail' },
  ],
  people: [
    { name: 'payroll-people', label: 'nav.payroll_people' },
    { name: 'payroll-deduction-agreements', label: 'nav.payroll_deduction_agreements', deductions: true },
    { name: 'payroll-enforcement', label: 'nav.payroll_enforcement', deductions: true },
    { name: 'payroll-insolvency', label: 'nav.payroll_insolvency', deductions: true },
    { name: 'payroll-enforcement-cooperation', label: 'nav.payroll_enforcement_cooperation', deductions: true },
    { name: 'payroll-imports', label: 'nav.payroll_imports', query: { tab: 'registration' } },
  ],
  time: [
    { name: 'payroll-time', label: 'nav.payroll_time' },
    { name: 'payroll-absences', label: 'nav.payroll_absences' },
    { name: 'payroll-travel', label: 'nav.payroll_travel' },
    { name: 'payroll-imports', label: 'nav.payroll_import_attendance', query: { tab: 'attendance' } },
  ],
  inputs: [
    { name: 'payroll-quick-inputs', label: 'nav.payroll_quick_inputs' },
    { name: 'payroll-components', label: 'nav.payroll_components' },
    { name: 'payroll-benefit-baskets', label: 'nav.payroll_benefit_baskets' },
  ],
  outputs: [
    { name: 'payroll-payments', label: 'nav.payroll_payments' },
    { name: 'payroll-documents', label: 'nav.payroll_documents' },
    { name: 'payroll-annual-settlement', label: 'nav.payroll_annual_settlement' },
  ],
  submissions: [
    { name: 'payroll-submissions', label: 'nav.payroll_submissions' },
    { name: 'admin-databox', label: 'nav.databox', query: { payroll: '1' } },
    { name: 'admin-isds-gateway', label: 'nav.isds_gateway', query: { payroll: '1' } },
  ],
  settings: [
    { name: 'payroll-settings', label: 'nav.payroll_settings' },
    { name: 'payroll-imports', label: 'nav.payroll_takeover', takeover: true },
    { name: 'payroll-rulesets', label: 'nav.payroll_rulesets' },
    { name: 'payroll-retention', label: 'nav.payroll_retention' },
    { name: 'payroll-erasure', label: 'nav.payroll_erasure' },
  ],
}

const AGENDAS = Object.keys(TABS) as PayrollAgenda[]

const MENU = [
  { name: 'payroll-dashboard', label: 'nav.payroll_overview', icon: 'users' },
  { name: 'payroll-month-guide', label: 'nav.payroll_month_guide', icon: 'approvals' },
  { agenda: 'runs', label: 'nav.payroll_runs', icon: 'approvals' },
  { agenda: 'people', label: 'nav.payroll_people', icon: 'clients', block: 1 },
  { agenda: 'time', label: 'nav.payroll_time_and_absences', icon: 'log' },
  { agenda: 'inputs', label: 'nav.payroll_quick_inputs', icon: 'tag' },
  { agenda: 'outputs', tab: 'payroll-payments', label: 'nav.payroll_payments', icon: 'payment_orders', block: 2 },
  { agenda: 'outputs', tab: 'payroll-documents', label: 'nav.payroll_documents', icon: 'documents' },
  { agenda: 'submissions', tab: 'payroll-submissions', label: 'nav.payroll_submissions', icon: 'exports' },
  { agenda: 'submissions', tab: 'admin-databox', label: 'nav.databox', icon: 'documents' },
  { agenda: 'settings', label: 'nav.payroll_settings', icon: 'settings', block: 3 },
] as const

interface PayrollNavigationContext {
  can: (permission: PermissionKey, level: AccessLevel) => boolean
  isSuperadmin: boolean
  payrollEnabled: boolean
}

export function payrollAgendaForRoute(name: unknown, query: LocationQuery): PayrollAgenda | undefined {
  if (name === 'payroll-submissions-tab') return 'submissions'
  if (name === 'payroll-imports') {
    const tab = Array.isArray(query.tab) ? query.tab[0] : query.tab
    if (tab === 'takeover' || tab === 'reconciliation' || tab === 'posting_map') return 'settings'
    if (tab === 'attendance' || tab === 'mapping') return 'time'
    return 'people'
  }
  if ((name === 'admin-databox' || name === 'admin-isds-gateway') && query.payroll !== '1') return undefined
  return AGENDAS.find(agenda => TABS[agenda].some(tab => tab.name === name))
}

export function payrollMenuGroupForRoute(name: unknown, query: LocationQuery): PayrollMenuGroup | undefined {
  const agenda = payrollAgendaForRoute(name, query)
  if (agenda === 'outputs') return name === 'payroll-payments' ? 'payments' : 'documents'
  if (agenda === 'submissions' && name === 'admin-databox') return 'databox'
  return agenda
}

export function payrollNavigationAllowed(route: RouteLocationResolved, context: PayrollNavigationContext): boolean {
  const { meta } = route
  if (meta.requiresPayroll && !context.payrollEnabled) return false
  if (meta.additionalPermissions?.some(permission => !context.can(permission, 'read'))) return false
  if (meta.superadminOnly) return context.isSuperadmin
  if (meta.permissionAny) return meta.permissionAny.some(permission => context.can(permission, meta.access ?? 'read'))
  return !!meta.permission && context.can(meta.permission, meta.access ?? 'read')
}

export function payrollAgendaTabs(agenda: PayrollAgenda, router: Router, context: PayrollNavigationContext, query: LocationQuery = {}) {
  const period = typeof query.period === 'string' && /^\d{4}-(0[1-9]|1[0-2])$/.test(query.period) ? query.period : undefined
  return TABS[agenda].flatMap(tab => {
    const canReadReports = tab.takeover && context.can('payroll.reports', 'read')
    if (tab.takeover && !canReadReports && !context.can('payroll.settings', 'read')) return []
    if (tab.name === 'payroll-imports' && !tab.takeover && !context.can('payroll.inputs.write', 'read')) return []
    const to = router.resolve({
      name: tab.name,
      query: {
        ...(period ? { period } : {}),
        ...(agenda === 'outputs' && typeof query.year === 'string' ? { year: query.year } : {}),
        ...(agenda === 'submissions' && query.environment === 'test' ? { environment: 'test' } : {}),
        ...(tab.takeover ? { tab: canReadReports ? 'takeover' : 'posting_map' } : {}),
        ...tab.query,
      },
    })
    return payrollNavigationAllowed(to, context) ? [{ ...tab, to }] : []
  })
}

export function payrollMenuItems(router: Router, context: PayrollNavigationContext) {
  let block = 0
  let lastVisibleBlock: number | undefined
  return MENU.flatMap(item => {
    if ('block' in item && item.block !== undefined) block = item.block
    const agenda = 'agenda' in item ? item.agenda : undefined
    if (!context.payrollEnabled && agenda !== 'settings') return []
    const route = 'name' in item
      ? router.resolve({ name: item.name })
      : payrollAgendaTabs(item.agenda, router, context).find(tab => !('tab' in item) || item.tab === tab.name)?.to
    if (!route || !payrollNavigationAllowed(route, context)) return []
    const dividerBefore = lastVisibleBlock !== undefined && block !== lastVisibleBlock
    lastVisibleBlock = block
    const group = payrollMenuGroupForRoute(route.name, route.query)
    return [{ to: route.fullPath, label: item.label, icon: item.icon, group, dividerBefore }]
  })
}
