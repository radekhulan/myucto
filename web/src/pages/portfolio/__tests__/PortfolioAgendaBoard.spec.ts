import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import type { AgendaBoard, AgendaPayment, AgendaPeriod, CompanyAgenda } from '@/api/portfolioAgendas'
import PortfolioAgendaBoard from '../PortfolioAgendaBoard.vue'
import { cellTone, matchesFilter, outstanding } from '../agendaState'

const overview = vi.hoisted(() => vi.fn())
const autoSetup = vi.hoisted(() => vi.fn())
vi.mock('@/api/portfolioAgendas', () => ({ portfolioAgendasApi: { overview, autoSetup } }))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key, locale: { value: 'cs' } }),
}))

function agenda(completed = false, extra: Partial<AgendaPeriod> = {}): CompanyAgenda {
  const period: AgendaPeriod = {
    start: '2026-01-01', end: '2026-12-31', cadence: 'yearly', completed,
    manual_status: null, deadline_override: null, deadline_reason: null, note: null, row_version: 0,
    source_status: null, source_at: null, source_count: null, source_link: null, agenda_link: null, payment: null, default_reason: null,
    attention: null, computed_deadline: null, deadline: null, days_until_deadline: null, ...extra,
  }
  return { periods: [period], rule: null, total: 1, completed: completed ? 1 : 0 }
}

function payment(status: AgendaPayment['status'], paid = 0): AgendaPayment {
  return { status, amount: 1000, paid_amount: paid, due_on: '2026-11-25', paid_at: null, ordered_at: null, link: `/uhrada-${status}` }
}

async function open(query: Record<string, string> = {}) {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/portfolio', component: PortfolioAgendaBoard }] })
  await router.push({ path: '/portfolio', query: { view: 'agendas', agendaYear: '2026', agendaMonth: '12', ...query } })
  const board = mount(PortfolioAgendaBoard, { global: { plugins: [router] } })
  await flushPromises()
  return { board, router, rows: () => board.findAll('tbody [data-agenda-company]').map(row => row.attributes('data-agenda-company')) }
}

describe('PortfolioAgendaBoard', () => {
  beforeEach(() => {
    overview.mockResolvedValue({
      catalog: [{ code: 'personal_tax', cadences: ['yearly'] }, { code: 'corporate_tax', cadences: ['yearly'] }],
      companies: [
        { id: 1, name: 'Fyzická osoba', ic: '12345678', can_edit: true, agendas: { personal_tax: agenda() } },
        { id: 2, name: 'Příklad s.r.o.', ic: '87654321', can_edit: true, agendas: { corporate_tax: agenda(true) } },
        { id: 3, name: 'Firma bez období', ic: null, can_edit: true, agendas: { personal_tax: { periods: [], total: 0, completed: 0, rule: null } } },
      ],
      month: 12, year: 2026, today: '2026-12-12',
    } satisfies AgendaBoard)
  })

  it('omezuje výsledek na firmy s danou agendou a zachová výběr v adrese', async () => {
    const { board, router, rows } = await open()
    expect(rows()).toEqual(['1', '2'])

    await board.get('[data-test="agenda-filter-code"]').setValue('personal_tax')
    await flushPromises()
    expect(rows()).toEqual(['1'])
    expect(router.currentRoute.value.query).toMatchObject({ agendaCode: 'personal_tax', agendaMonth: '12' })

    await board.get('[data-test="agenda-search"]').setValue('87654321')
    expect(rows()).toEqual([])
    expect(board.get('[data-test="agenda-filter-code"]').element).toHaveProperty('value', 'personal_tax')
  })

  it('odvodí dostupné agendy z hledání a respektuje stav uložený v adrese', async () => {
    const { board, router, rows } = await open({ agendaStatus: 'open' })
    expect(rows()).toEqual(['1'])

    await board.findAll('[role="tab"]').find(tab => tab.text().includes('filters.all'))!.trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.agendaStatus).toBeUndefined()
    await board.get('[data-test="agenda-search"]').setValue('87654321')
    expect(rows()).toEqual(['2'])
    expect(board.findAll('[data-test="agenda-filter-code"] option').map(option => option.attributes('value'))).toEqual(['', 'corporate_tax'])
  })

  it('filtruje nezaplacené, sečte je, seřadí podle naléhavosti a proklikne přímo do firmy', async () => {
    overview.mockResolvedValueOnce({
      catalog: [{ code: 'vat', cadences: ['monthly'] }, { code: 'closing', cadences: ['yearly'] }],
      companies: [
        { id: 1, name: 'A', ic: null, can_edit: true, agendas: { vat: agenda(true, { payment: payment('paid', 1000) }), closing: agenda() } },
        { id: 2, name: 'B', ic: null, can_edit: true, agendas: { vat: agenda(true, { payment: payment('unpaid', 400), agenda_link: '/reports/dph?year=2026' }) } },
        { id: 3, name: 'C', ic: null, can_edit: true, agendas: { vat: agenda(false, { payment: payment('unverified') }) } },
      ],
      month: 12, year: 2026, today: '2026-12-12',
    } satisfies AgendaBoard)
    const { board, router, rows } = await open({ agendaSort: 'urgency' })
    expect(rows()).toEqual(['2', '3', '1'])
    const tab = (key: string) => board.findAll('[role="tab"]').find(item => item.text().includes(`filters.${key} `))!
    expect(tab('unpaid').text()).toContain('(1)')
    expect(tab('to_pay').text()).toContain('(1)')

    await tab('unpaid').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.agendaStatus).toBe('unpaid')
    expect(rows()).toEqual(['2'])
    expect(board.findAll('thead th')).toHaveLength(2)
    expect(board.get('[data-test="agenda-payment-total"]').text()).toContain('600')
    expect(board.get('tbody [data-agenda-tone]').attributes('data-agenda-tone')).toBe('danger')

    await board.get('tbody [data-agenda-payment]').trigger('click')
    await board.get('tbody [data-agenda-open]').trigger('click')
    await board.get('tbody th button').trigger('click')
    expect(board.emitted('open')).toEqual([[2, '/uhrada-unpaid'], [2, '/reports/dph?year=2026'], [2, '/']])
  })

  it('barvu určuje naléhavější ze stavu a úhrady', () => {
    const period = (completed: boolean, extra: Partial<AgendaPeriod> = {}) => agenda(completed, extra).periods[0]!
    expect(cellTone(period(true))).toBe('success')
    expect(cellTone(period(true, { payment: payment('unpaid') }))).toBe('danger')
    expect(cellTone(period(true, { payment: payment('ordered') }))).toBe('primary')
    expect(cellTone(period(false, { payment: payment('paid') }))).toBe('neutral')
    expect(cellTone(period(false, { attention: 'overdue', payment: payment('to_pay') }))).toBe('danger')
    expect(cellTone(period(false, { attention: 'upcoming' }))).toBe('warning')
    expect(cellTone(period(false, { manual_status: 'waiting' }))).toBe('accent')
    expect(cellTone(period(false, { source_status: 'generated' }))).toBe('primary')
    expect(cellTone(period(false, { source_status: 'rejected' }))).toBe('danger')
    expect(matchesFilter(period(true, { payment: payment('unpaid') }), 'attention')).toBe(true)
    expect(outstanding(period(true, { payment: payment('refund') }))).toBe(0)
  })

  it('v ročním pohledu otevře vybrané období z barevného pruhu', async () => {
    const year = agenda()
    year.periods.push({ ...year.periods[0]!, start: '2026-02-01', attention: 'overdue' })
    year.total = 2
    overview.mockResolvedValueOnce({ catalog: [{ code: 'vat', cadences: ['monthly'] }], companies: [{ id: 1, name: 'A', ic: null, can_edit: true, agendas: { vat: year } }], month: null, year: 2026, today: '2026-12-12' } satisfies AgendaBoard)
    const { board } = await open({ agendaRange: 'year' })
    expect(board.findAll('tbody [data-agenda-segment]')).toHaveLength(2)
    await board.get('tbody [data-agenda-segment="2026-02-01"]').trigger('click')
    expect(board.findComponent({ name: 'PortfolioAgendaPeriodDialog' }).props('period').start).toBe('2026-02-01')
    board.unmount()
  })

  it('nabídne automatické nastavení jen s právem úprav a po uložení obnoví přehled', async () => {
    autoSetup.mockResolvedValue({ year: 2026, dry_run: true, proposals: [], companies: 0, rules: 0, skipped: [] })
    const { board } = await open()
    expect(overview).toHaveBeenCalledTimes(1)
    await board.get('[data-test="agenda-auto-setup"]').trigger('click')
    await flushPromises()
    expect(autoSetup).toHaveBeenCalledWith(2026, true)
    board.findComponent({ name: 'PortfolioAgendaAutoSetup' }).vm.$emit('saved', { year: 2026, dry_run: false, proposals: [], companies: 1, rules: 2, skipped: [] })
    await flushPromises()
    expect(overview).toHaveBeenCalledTimes(2)
    expect(board.findComponent({ name: 'PortfolioAgendaAutoSetup' }).exists()).toBe(false)
    board.unmount()

    overview.mockResolvedValueOnce({ catalog: [], companies: [{ id: 1, name: 'Jen čtení', ic: null, can_edit: false, agendas: {} }], month: 12, year: 2026, today: '2026-12-12' })
    const readonly = await open()
    expect(readonly.board.find('[data-test="agenda-auto-setup"]').exists()).toBe(false)
    readonly.board.unmount()
  })
})
