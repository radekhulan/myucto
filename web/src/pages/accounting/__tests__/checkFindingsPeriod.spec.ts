import { expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const check = { key: 'nonprofit_tax_assessment', severity: 'warning', ok: false, value: { count: 1, findings: [{ code: 'x' }] } }
const period = { id: 7, fiscal_year: 2025, starts_on: '2025-01-01', ends_on: '2025-12-31', status: 'closing', row_version: 1 }
const closing = {
  step_order: ['precheck', 'close_books', 'open_next'], period, stock_step_required: false, depreciation_step_required: false, can_close: true,
  steps: [{ step_key: 'precheck', status: 'done', payload: { checks: [check] }, note: null, done_at: null, done_by: 1 }],
}

vi.mock('@/api/closing', () => ({
  closingApi: { state: () => Promise.resolve(closing), monthlyCheck: () => Promise.resolve({ period, range_from: '2025-01-01', range_to: '2025-01-31', checks: [check] }) },
  periodLockApi: { get: () => Promise.resolve({ locked_until: null }) },
}))
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: () => Promise.resolve([]), listPeriods: () => Promise.resolve([period]) } }))
vi.mock('vue-i18n', async original => ({ ...(await original<object>()), useI18n: () => ({ locale: { value: 'cs' }, t: (key: string) => key, te: () => false, tm: () => [], rt: String }) }))
vi.mock('vue-router', () => ({ useRoute: () => ({ params: { id: '7' }, query: {} }), useRouter: () => ({ push: vi.fn(), replace: vi.fn() }), RouterLink: { template: '<a><slot /></a>' } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ can: () => true, canWrite: () => true, canRead: () => false }) }))
vi.mock('@/components/accounting/CheckFindings.vue', () => ({ default: { name: 'CheckFindings', props: ['checkKey', 'periodId'], template: '<i />' } }))

import MonthlyCheck from '@/pages/accounting/MonthlyCheck.vue'
import PeriodClosing from '@/pages/accounting/PeriodClosing.vue'

it.each([['uzávěrka', PeriodClosing], ['průběžná kontrola', MonthlyCheck]] as const)('%s předá kontrole období, aby odkaz na daňové posouzení vedl do správného roku', async (_name, page) => {
  const w = mount(page as typeof MonthlyCheck)
  await flushPromises()
  if (!w.findComponent({ name: 'CheckFindings' }).exists()) await w.findAll('button').find(button => button.text().includes('steps.precheck.title'))?.trigger('click')
  await flushPromises()
  expect(w.getComponent({ name: 'CheckFindings' }).props()).toMatchObject({ checkKey: 'nonprofit_tax_assessment', periodId: 7 })
  w.unmount()
})
