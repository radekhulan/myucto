import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import type { AgendaBoard, AgendaPeriod, CompanyAgenda } from '@/api/portfolioAgendas'
import PortfolioAgendaBoard from '../PortfolioAgendaBoard.vue'

const overview = vi.hoisted(() => vi.fn())
const autoSetup = vi.hoisted(() => vi.fn())
vi.mock('@/api/portfolioAgendas', () => ({ portfolioAgendasApi: { overview, autoSetup } }))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key, locale: { value: 'cs' } }),
}))

function agenda(completed = false): CompanyAgenda {
  const period: AgendaPeriod = {
    start: '2026-01-01', end: '2026-12-31', cadence: 'yearly', completed,
    manual_status: null, deadline_override: null, deadline_reason: null, note: null, row_version: 0,
    source_status: null, source_at: null, source_count: null, source_link: null, default_reason: null,
    attention: null, computed_deadline: null, deadline: null, days_until_deadline: null,
  }
  return { periods: [period], rule: null, total: 1, completed: completed ? 1 : 0 }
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

    await board.get('[data-test="agenda-filter-status"]').setValue('all')
    await flushPromises()
    expect(router.currentRoute.value.query.agendaStatus).toBeUndefined()
    await board.get('[data-test="agenda-search"]').setValue('87654321')
    expect(rows()).toEqual(['2'])
    expect(board.findAll('[data-test="agenda-filter-code"] option').map(option => option.attributes('value'))).toEqual(['', 'corporate_tax'])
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
