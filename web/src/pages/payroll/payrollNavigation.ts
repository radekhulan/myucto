import type { LocationQuery, LocationQueryRaw, RouteLocationResolved, Router } from 'vue-router'
import type { ActionIcon } from '@/components/ui/buttonStyles'
import type { AccessLevel, PermissionKey } from '@/security/permissions'

interface PayrollTab {
  name: string
  label: string
  icon: ActionIcon
  query?: LocationQueryRaw
  takeover?: boolean
  deductions?: boolean
}

export type PayrollAgenda = 'runs' | 'people' | 'time' | 'inputs' | 'outputs' | 'submissions' | 'settings'
export type PayrollMenuGroup = Exclude<PayrollAgenda, 'outputs'> | 'absences' | 'components' | 'payments' | 'documents' | 'databox'

const TABS: Record<PayrollAgenda, PayrollTab[]> = {
  runs: [
    { name: 'payroll-runs', label: 'nav.payroll_runs', icon: 'clipboardCheck' },
    { name: 'payroll-posting-reconciliation', label: 'nav.payroll_posting_reconciliation', icon: 'checkCircle' },
    { name: 'payroll-posting-detail', label: 'nav.payroll_posting_detail', icon: 'book' },
  ],
  people: [
    { name: 'payroll-people', label: 'nav.payroll_people', icon: 'user' },
    { name: 'payroll-deduction-agreements', label: 'nav.payroll_deduction_agreements', icon: 'edit', deductions: true },
    { name: 'payroll-enforcement', label: 'nav.payroll_enforcement', icon: 'coin', deductions: true },
    { name: 'payroll-insolvency', label: 'nav.payroll_insolvency', icon: 'bell', deductions: true },
    { name: 'payroll-enforcement-cooperation', label: 'nav.payroll_enforcement_cooperation', icon: 'send', deductions: true },
    { name: 'payroll-imports', label: 'nav.payroll_imports', icon: 'download', query: { tab: 'agreements' } },
  ],
  time: [
    { name: 'payroll-time', label: 'nav.payroll_time', icon: 'clock' },
    { name: 'payroll-absences', label: 'nav.payroll_absences', icon: 'calendar' },
    { name: 'payroll-travel', label: 'nav.payroll_travel', icon: 'car' },
    { name: 'payroll-imports', label: 'nav.payroll_import_attendance', icon: 'download', query: { tab: 'attendance' } },
  ],
  inputs: [
    { name: 'payroll-quick-inputs', label: 'nav.payroll_quick_inputs', icon: 'table' },
    { name: 'payroll-components', label: 'nav.payroll_components', icon: 'box' },
    { name: 'payroll-benefit-baskets', label: 'nav.payroll_benefit_baskets', icon: 'tag' },
  ],
  outputs: [
    { name: 'payroll-payments', label: 'nav.payroll_payments', icon: 'coin' },
    { name: 'payroll-documents', label: 'nav.payroll_documents', icon: 'doc' },
    { name: 'payroll-annual-settlement', label: 'nav.payroll_annual_settlement', icon: 'clipboardCheck' },
  ],
  submissions: [
    { name: 'payroll-submissions', label: 'nav.payroll_submissions', icon: 'paperPlane' },
    { name: 'payroll-imports', label: 'nav.payroll_import_submissions', icon: 'download', query: { tab: 'registration' } },
    { name: 'admin-databox', label: 'nav.databox', icon: 'inbox', query: { payroll: '1' } },
    { name: 'admin-isds-gateway', label: 'nav.isds_gateway', icon: 'link', query: { payroll: '1' } },
  ],
  settings: [
    { name: 'payroll-settings', label: 'nav.payroll_settings', icon: 'settings' },
    { name: 'payroll-imports', label: 'nav.payroll_takeover', icon: 'swap', takeover: true },
    { name: 'payroll-rulesets', label: 'nav.payroll_rulesets', icon: 'book' },
    { name: 'payroll-retention', label: 'nav.payroll_retention', icon: 'archive' },
    { name: 'payroll-erasure', label: 'nav.payroll_erasure', icon: 'trash' },
  ],
}

const AGENDAS = Object.keys(TABS) as PayrollAgenda[]

const MENU = [
  { name: 'payroll-dashboard', label: 'nav.payroll_overview', icon: 'users' },
  { name: 'payroll-month-guide', label: 'nav.payroll_month_guide', icon: 'approvals' },
  { agenda: 'runs', label: 'nav.payroll_runs', icon: 'approvals' },
  { agenda: 'people', label: 'nav.payroll_people', icon: 'clients', block: 1 },
  { agenda: 'time', tab: 'payroll-time', label: 'nav.payroll_time', icon: 'log' },
  { agenda: 'time', tab: 'payroll-absences', label: 'nav.payroll_absences', icon: 'calendar' },
  { agenda: 'inputs', tab: 'payroll-quick-inputs', label: 'nav.payroll_quick_inputs', icon: 'tag' },
  { agenda: 'inputs', tab: 'payroll-components', label: 'nav.payroll_components', icon: 'codebooks' },
  { agenda: 'outputs', tab: 'payroll-payments', label: 'nav.payroll_payments', icon: 'payment_orders', block: 2 },
  { agenda: 'outputs', tab: 'payroll-documents', label: 'nav.payroll_documents', icon: 'documents' },
  { agenda: 'submissions', tab: 'payroll-submissions', fallbackTab: 'payroll-imports', label: 'nav.payroll_submissions', icon: 'exports' },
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
    if (tab === 'agreements' || tab === 'pohoda_oic') return 'people'
    return 'submissions'
  }
  if ((name === 'admin-databox' || name === 'admin-isds-gateway') && query.payroll !== '1') return undefined
  return AGENDAS.find(agenda => TABS[agenda].some(tab => tab.name === name))
}

export function payrollMenuGroupForRoute(name: unknown, query: LocationQuery): PayrollMenuGroup | undefined {
  const agenda = payrollAgendaForRoute(name, query)
  if (agenda === 'time' && name === 'payroll-absences') return 'absences'
  if (agenda === 'inputs' && name !== 'payroll-quick-inputs') return 'components'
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
        ...(agenda === 'submissions' && tab.name !== 'payroll-imports' && query.environment === 'test' ? { environment: 'test' } : {}),
        ...(tab.takeover ? { tab: canReadReports ? 'takeover' : 'posting_map' } : {}),
        ...tab.query,
      },
    })
    return payrollNavigationAllowed(to, context) ? [{ ...tab, to }] : []
  })
}

export function payrollMenuItems(router: Router, context: PayrollNavigationContext) {
  if (!context.payrollEnabled) return []

  let block = 0
  let lastVisibleBlock: number | undefined
  return MENU.flatMap(item => {
    if ('block' in item && item.block !== undefined) block = item.block
    const route = 'name' in item
      ? router.resolve({ name: item.name })
      : payrollAgendaTabs(item.agenda, router, context).find(tab =>
          !('tab' in item) || item.tab === tab.name || ('fallbackTab' in item && item.fallbackTab === tab.name),
        )?.to
    if (!route || !payrollNavigationAllowed(route, context)) return []
    const dividerBefore = lastVisibleBlock !== undefined && block !== lastVisibleBlock
    lastVisibleBlock = block
    const group = payrollMenuGroupForRoute(route.name, route.query)
    return [{ to: route.fullPath, label: item.label, icon: item.icon, group, dividerBefore }]
  })
}
