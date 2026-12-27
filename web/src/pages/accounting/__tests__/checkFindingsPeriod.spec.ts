import { expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const check = { key: 'nonprofit_tax_assessment', severity: 'warning', ok: false, value: { count: 1, findings: [{ code: 'x' }] } }
const period = { id: 7, fiscal_year: 2025, starts_on: '2025-01-01', ends_on: '2025-12-31', status: 'closing', row_version: 1 }
const closing = {
  step_order: ['precheck', 'close_books', 'open_next'], period, stock_step_required: false, depreciation_step_required: false, can_close: true,
  steps: [{ step_key: 'precheck', status: 'done', payload: { checks: [check] }, note: null, done_at: null, done_by: 1 }],
}
const m = vi.hoisted(() => ({ query: {} as Record<string, string>, monthly: vi.fn(), listPeriods: vi.fn() }))

vi.mock('@/api/closing', () => ({
  closingApi: { state: () => Promise.resolve(closing), monthlyCheck: m.monthly },
  periodLockApi: { get: () => Promise.resolve({ locked_until: null }) },
}))
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: () => Promise.resolve([]), listPeriods: m.listPeriods } }))
vi.mock('vue-i18n', async original => ({ ...(await original<object>()), useI18n: () => ({ locale: { value: 'cs' }, t: (key: string) => key, te: () => false, tm: () => [], rt: String }) }))
vi.mock('vue-router', () => ({ useRoute: () => ({ params: { id: '7' }, query: m.query }), useRouter: () => ({ push: vi.fn(), replace: vi.fn() }), RouterLink: { template: '<a><slot /></a>' } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ can: () => true, canWrite: () => true, canRead: () => false }) }))
vi.mock('@/components/accounting/CheckFindings.vue', () => ({ default: { name: 'CheckFindings', props: ['checkKey', 'periodId'], template: '<i />' } }))

import MonthlyCheck from '@/pages/accounting/MonthlyCheck.vue'
import PeriodClosing from '@/pages/accounting/PeriodClosing.vue'

it.each([['uzávěrka', PeriodClosing], ['průběžná kontrola', MonthlyCheck]] as const)('%s předá kontrole období, aby odkaz na daňové posouzení vedl do správného roku', async (_name, page) => {
  m.listPeriods.mockResolvedValue([period])
  m.monthly.mockResolvedValue({ period, range_from: '2025-01-01', range_to: '2025-01-31', checks: [check] })
  const w = mount(page as typeof MonthlyCheck)
  await flushPromises()
  if (!w.findComponent({ name: 'CheckFindings' }).exists()) await w.findAll('button').find(button => button.text().includes('steps.precheck.title'))?.trigger('click')
  await flushPromises()
  expect(w.getComponent({ name: 'CheckFindings' }).props()).toMatchObject({ checkKey: 'nonprofit_tax_assessment', periodId: 7 })
  w.unmount()
})

it('otevře uzavřené období, rozsah a konkrétní kontrolu z odkazu ověřeného podkladu', async () => {
  const closed = { ...period, id: 8, status: 'closed' }
  m.listPeriods.mockResolvedValue([closed, { ...period, fiscal_year: 2026, status: 'open' }])
  m.query = { period_id: '8', date_from: '2025-10-01', date_to: '2025-10-31', check: check.key }
  m.monthly.mockResolvedValue({ period: closed, range_from: m.query.date_from, range_to: m.query.date_to, checks: [check] })
  const w = mount(MonthlyCheck)
  await flushPromises()
  expect(m.monthly).toHaveBeenLastCalledWith(8, '2025-10-01', '2025-10-31')
  expect(w.get(`#monthly-check-${check.key}`).classes()).toContain('bg-primary-50')
  w.unmount()
  m.query = {}
})
