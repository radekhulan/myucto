import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { nextTick, ref } from 'vue'
import StatementAccountsTable from '@/components/accounting/StatementAccountsTable.vue'
import type { StatementAccountsReport, StatementColumnAccount, StatementColumnLine, YearEndProfitBridge } from '@/api/accounting'

vi.mock('vue-i18n', () => ({
  useI18n: () => ({ locale: { value: 'cs' }, t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key }),
}))

vi.mock('@/composables/useFormat', () => ({
  formatDate: (v: string) => v,
}))

const m = vi.hoisted(() => ({ layout: null as unknown as { value: 'side' | 'stack' } }))
vi.mock('@/composables/useStatementLayout', () => ({ useStatementLayout: () => ({ layout: m.layout }) }))
beforeEach(() => { m.layout = ref('side') })
afterEach(() => { vi.unstubAllGlobals(); vi.restoreAllMocks() })

/** Šířka výkazu, kterou by v prohlížeči naměřil ResizeObserver. */
function useWidth(width: number) {
  let resize = () => {}
  const spy = vi.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockReturnValue(width)
  vi.stubGlobal('ResizeObserver', class { constructor(cb: () => void) { resize = cb } observe() {} disconnect() {} })
  return async (next: number) => { spy.mockReturnValue(next); resize(); await nextTick() }
}

const RouterLinkStub = {
  name: 'RouterLink',
  props: ['to'],
  template: '<a><slot /></a>',
}

function cell(patch: Partial<StatementColumnAccount>): StatementColumnAccount {
  return {
    kind: 'synthetic', account_id: 1, account_code: '000', name: 'Účet', account_type: 'asset', normal_side: 'debit',
    ps: 0, month: 0, ytd: 0, ks: 0, ps_unusual: false, ks_unusual: false, is_zero: false, ...patch,
  }
}

const amounts = (ks: number) => ({ ps: 0, month: 0, ytd: ks, ks })

const balanceLines: StatementColumnLine[] = [
  {
    kind: 'cells',
    left: { kind: 'class', class: '2', ps: 0, month: 0, ytd: 3000, ks: 3000 },
    right: { kind: 'class', class: '3', ps: 0, month: 0, ytd: 500, ks: 500 },
  },
  {
    kind: 'cells',
    left: cell({ account_id: 20, account_code: '221', name: 'Banka', ks: 3000, ytd: 3000 }),
    right: cell({ account_id: 40, account_code: '321', name: 'Dodavatelé', account_type: 'liability', normal_side: 'credit', ks: 500, ytd: 500 }),
  },
  {
    kind: 'cells',
    left: cell({ kind: 'analytic', account_id: 22, account_code: '221002', name: 'Kontokorent', ks: -2000, ytd: -2000, ks_unusual: true }),
    right: null,
  },
  { kind: 'total', key: 'balance', left: amounts(3000), right: amounts(500) },
  { kind: 'result', key: 'profit_row', amounts: amounts(2500) },
  { kind: 'total', key: 'balance_with_result', left: amounts(3000), right: amounts(3000) },
]

const profitLines = (profit: number): StatementColumnLine[] => [
  { kind: 'section', key: 'operating' },
  {
    kind: 'cells',
    left: cell({ account_id: 50, account_code: '518', name: 'Služby', account_type: 'expense', ks: 2000, ytd: 2000 }),
    right: cell({ account_id: 60, account_code: '602', name: 'Tržby', account_type: 'revenue', normal_side: 'credit', ks: 0, ytd: 0 }),
  },
  { kind: 'total', key: 'section', section: 'operating', left: amounts(2000), right: amounts(0) },
  { kind: 'section', key: 'financial' },
  {
    kind: 'cells',
    left: cell({ account_id: 70, account_code: '562', name: 'Úroky', account_type: 'expense', ks: 300, ytd: 300 }),
    right: cell({ account_id: 80, account_code: '662', name: 'Úroky', account_type: 'revenue', normal_side: 'credit', ks: 100, ytd: 100 }),
  },
  { kind: 'total', key: 'section', section: 'financial', left: amounts(300), right: amounts(100) },
  { kind: 'total', key: 'activities', left: amounts(2300), right: amounts(100) },
  { kind: 'result', key: 'operating_profit', amounts: amounts(-2000) },
  { kind: 'result', key: 'profit_row', amounts: amounts(profit) },
]

function report(profit: number): StatementAccountsReport {
  return {
    version_code: 'test',
    as_of: '2099-06-30',
    entity: { name: 'Test', ico: null, address: null, legal_form: null, prepared_at: '2099-07-01 10:00' },
    period: { id: 1, fiscal_year: 2099, starts_on: '2099-01-01', ends_on: '2099-12-31' },
    closed: false,
    balance: { classes: [], md: 5000, d: 2000, profit },
    profit_loss: { sections: [], operating_profit: -2000, financial_profit: 0, profit_before_tax: -2000, profit_after_tax: -2000, profit },
    checks: { profit_balance: profit, profit_loss: profit, profit_matches: true, technical_residual: 0, unassigned_count: 0 },
    columns: {
      as_of: '2099-06-30', month_from: '2099-06-01', ytd_from: '2099-01-01', hide_zero: true, analytics: true,
      balance: { lines: balanceLines, left_total: amounts(3000), right_total: amounts(500), result: amounts(2500) },
      profit_loss: { lines: profitLines(profit), left_total: amounts(2000), right_total: amounts(0), result: amounts(profit) },
    },
  }
}

function mountTable(part: 'balance' | 'profit_loss', profit = -2000, patch: Partial<StatementAccountsReport> = {}, bridge: YearEndProfitBridge | null = null) {
  return mount(StatementAccountsTable, {
    props: { report: { ...report(profit), ...patch }, part, format: (v: number | null | undefined) => String(v), hideZero: true, showAnalytics: true, bridge },
    global: { stubs: { RouterLink: RouterLinkStub } },
  })
}

const mismatch = { profit_balance: 500, profit_loss: -2000, profit_matches: false, technical_residual: 0, unassigned_count: 0 }

describe('StatementAccountsTable', () => {
  it('rozdělí aktiva a pasiva na dvě strany s počtem účtů a konečným stavem', () => {
    const wrapper = mountTable('balance')
    expect(wrapper.get('[data-test="accounts-side-left"]').text()).toBe('accounting.statement_accounts.side_assets')
    expect(wrapper.get('[data-test="accounts-side-right"]').text()).toBe('accounting.statement_accounts.side_liabilities')
    const left = wrapper.get('[data-test="accounts-card-left"]')
    const right = wrapper.get('[data-test="accounts-card-right"]')
    expect(left.findAll('[data-test="accounts-line"]').map(r => r.text())).toEqual([expect.stringContaining('221'), expect.stringContaining('221002')])
    expect(right.findAll('[data-test="accounts-line"]')).toHaveLength(1)
    expect(left.get('[data-test="accounts-count-left"]').text()).toContain('{"count":2}')
    expect(left.get('[data-test="accounts-side-total-left"]').text()).toBe('3000')
    expect(right.get('[data-test="accounts-side-total-right"]').text()).toBe('3000')
    expect(left.get('[data-test="accounts-class"]').text()).toContain('class_2')
  })

  it('pasiva uzavře výsledkem hospodaření a součtem s ním', () => {
    const foot = mountTable('balance').get('[data-test="accounts-card-right"] .statement-foot').findAll('tr')
    expect(foot.map(r => r.findAll('td').map(td => td.text()))).toEqual([
      ['accounting.statement_accounts.total_liabilities', '0', '0', '500', '500'],
      ['accounting.statement_accounts.profit_row_as_of {"date":"2099-06-30"} (accounting.statement_accounts.profit)', '0', '0', '2500', '2500'],
      ['accounting.statement_accounts.total_liabilities_result', '0', '0', '3000', '3000'],
    ])
  })

  it('výsledovku člení na obou stranách po činnostech s vlastními součty', () => {
    const wrapper = mountTable('profit_loss')
    for (const [side, name, operating, final] of [['left', 'expenses', '2000', '2000'], ['right', 'revenues', '0', '0']] as const) {
      const card = wrapper.get(`[data-test="accounts-card-${side}"]`)
      expect(card.get(`[data-test="accounts-side-${side}"]`).text()).toBe(`accounting.statement_accounts.side_${name}`)
      expect(card.findAll('[data-test="accounts-section"]').map(r => r.text().replace('▾', ''))).toEqual([
        'accounting.statement_accounts.section_operating', 'accounting.statement_accounts.section_financial',
      ])
      const totals = card.findAll('[data-test="accounts-total"]')
      expect(totals[0]!.findAll('td').map(td => td.text())).toEqual([`accounting.statement_accounts.total_${name}_operating`, '0', '0', operating, operating])
      expect(card.get('[data-test="accounts-total-final"]').findAll('td').at(-1)!.text()).toBe(final)
    }
    const result = wrapper.get('[data-test="accounts-card-result"]')
    expect(result.findAll('tbody tr').map(r => r.findAll('td')[0]!.text())).toEqual([
      'accounting.statement_accounts.operating_profit', expect.stringContaining('profit_row_as_of'),
    ])
  })

  it('mezisoučet činností a daň ukáže jen straně, která účty daně má', () => {
    expect(mountTable('profit_loss').find('[data-test="accounts-total-activities"]').exists()).toBe(false)
    const lines: StatementColumnLine[] = [
      ...profitLines(-2050).slice(0, 7),
      { kind: 'section', key: 'tax' },
      { kind: 'cells', left: cell({ account_id: 90, account_code: '591', name: 'Daň', account_type: 'expense', ks: 50, ytd: 50 }), right: null },
      { kind: 'total', key: 'section', section: 'tax', left: amounts(50), right: amounts(0) },
      { kind: 'result', key: 'profit_row', amounts: amounts(-2250) },
    ]
    const base = report(-2250)
    const w = mountTable('profit_loss', -2250, { columns: { ...base.columns!, profit_loss: { ...base.columns!.profit_loss, lines } } })
    const left = w.get('[data-test="accounts-card-left"]')
    expect(left.get('[data-test="accounts-total-activities"]').findAll('td').map(td => td.text()))
      .toEqual(['accounting.statement_accounts.total_expenses_all', '0', '0', '2300', '2300'])
    expect(left.text()).toContain('accounting.statement_accounts.section_tax')
    expect(left.get('[data-test="accounts-total-final"]').text()).toContain('total_expenses_with_tax')
    const right = w.get('[data-test="accounts-card-right"]')
    expect(right.find('[data-test="accounts-total-activities"]').exists()).toBe(false)
    expect(right.text()).not.toContain('section_tax')
    // Úseky obou stran zůstávají spárované, aby vedle sebe lícovaly.
    expect(right.findAll('tbody')).toHaveLength(left.findAll('tbody').length)
  })

  it('rozložení přepne uživatel a zapamatuje se', async () => {
    const w = mountTable('balance')
    expect(w.get('[data-test="accounts-sides"]').attributes('data-layout')).toBe('side')
    expect(w.get('[data-test="accounts-layout-side"]').attributes('aria-pressed')).toBe('true')
    await w.get('[data-test="accounts-layout-stack"]').trigger('click')
    expect(m.layout.value).toBe('stack')
    expect(w.get('[data-test="accounts-sides"]').attributes('data-layout')).toBe('stack')
    expect(w.find('[data-test="accounts-layout-forced"]').exists()).toBe(false)
  })

  it('v úzkém panelu složí strany pod sebe a řekne proč, na mobilu zhustí řádky', async () => {
    const resize = useWidth(1600)
    const w = mountTable('balance')
    await nextTick()
    const view = () => ({
      layout: w.get('[data-test="accounts-sides"]').attributes('data-layout'),
      compact: w.get('[data-test="accounts-card-left"]').classes('compact'),
      dense: w.get('[data-test="accounts-card-left"]').classes('dense'),
      forced: w.find('[data-test="accounts-layout-forced"]').exists(),
    })
    expect(view()).toEqual({ layout: 'side', compact: false, dense: false, forced: false })
    await resize(1040)
    expect(view()).toEqual({ layout: 'side', compact: false, dense: true, forced: false })
    await resize(800)
    expect(view()).toEqual({ layout: 'stack', compact: false, dense: false, forced: true })
    await resize(350)
    expect(view()).toEqual({ layout: 'stack', compact: true, dense: false, forced: true })
    expect(w.get('[data-test="amount-221-ytd"]').text()).toContain('accounting.statement_accounts.col_ytd')
    expect(m.layout.value).toBe('side')
  })

  it('sbalí analytiky, třídu i činnost a součty nechá', async () => {
    const w = mountTable('balance')
    const lines = () => w.get('[data-test="accounts-card-left"]').findAll('[data-test="accounts-line"]').length
    const account = w.get('[data-test="accounts-toggle-221"]')
    expect(account.attributes('aria-expanded')).toBe('true')
    await account.trigger('click')
    expect(account.attributes('aria-expanded')).toBe('false')
    expect(lines()).toBe(1)
    expect(w.find('[data-test="accounts-toggle-321"]').exists()).toBe(false)
    await w.get('[data-test="accounts-toggle-class-2"]').trigger('click')
    expect(lines()).toBe(0)
    expect(w.get('[data-test="accounts-class"]').text()).toContain('3000')
    await w.get('[data-test="accounts-toggle-class-2"]').trigger('click')
    expect(lines()).toBe(1)
    expect(w.get('[data-test="accounts-count-left"]').text()).toContain('{"count":2}')

    const p = mountTable('profit_loss').get('[data-test="accounts-card-left"]')
    await p.get('[data-test="accounts-toggle-operating"]').trigger('click')
    expect(p.findAll('[data-test="accounts-line"]').map(r => r.text())).toEqual([expect.stringContaining('562')])
    expect(p.findAll('[data-test="accounts-total"]')).toHaveLength(2)
  })

  it('bilanci posuzuje podle výsledkových účtů, ne podle dopočteného řádku', () => {
    const checks = (profit_loss: number) => ({ profit_balance: 2500, profit_loss, profit_matches: profit_loss === 2500, technical_residual: 0, unassigned_count: 0 })
    const ok = mountTable('balance', 2500, { checks: checks(2500) })
    expect(ok.get('[data-test="accounts-balance-badge"]').text()).toContain('balance_ok')
    expect(ok.get('[data-test="accounts-balance-difference"]').text()).toBe('0')
    const off = mountTable('balance', 2500, { checks: checks(2400.5) })
    expect(off.get('[data-test="accounts-balance-badge"]').text()).toContain('balance_off')
    expect(off.get('[data-test="accounts-balance-badge"]').classes()).toContain('bg-danger-50')
    expect(off.get('[data-test="accounts-balance-difference"]').text()).toBe('99.5')
    expect(off.get('[data-test="accounts-balance-check"]').text()).toContain('2900.5')
    const dim = mountTable('balance', 2500, { checks: checks(2400.5), dimension: { type_id: 1, value_id: 1, value_ids: [1] } })
    expect(dim.get('[data-test="accounts-balance-badge"]').classes()).toContain('bg-warning-50')
    expect(mountTable('profit_loss').find('[data-test="accounts-balance-check"]').exists()).toBe(false)
  })

  it('na nezařazené účty upozorní jen u výsledovky', () => {
    const checks = { profit_balance: 0, profit_loss: 0, profit_matches: true, technical_residual: 0, unassigned_count: 2 }
    expect(mountTable('profit_loss', 0, { checks }).get('[data-test="accounts-unassigned"]').text()).toContain('{"count":2}')
    expect(mountTable('balance', 0, { checks }).find('[data-test="accounts-unassigned"]').exists()).toBe(false)
  })

  it('jednotku píše jen v hlavičce strany, v buňkách ji vynechá', () => {
    const w = mount(StatementAccountsTable, {
      props: { report: report(2500), part: 'balance', format: (v: number | null | undefined) => `${v}\u00a0Kč`, hideZero: true, showAnalytics: true },
      global: { stubs: { RouterLink: RouterLinkStub } },
    })
    expect(w.get('[data-test="accounts-side-total-left"]').text()).toBe('3000\u00a0Kč')
    expect(w.get('[data-test="amount-221-ks"]').text()).toBe('3000')
  })

  it('má sloupce počáteční stav, obrat měsíce, obrat od začátku období a konečný stav', () => {
    const headers = mountTable('balance').get('[data-test="accounts-card-left"]').findAll('thead th').map(th => th.text())
    expect(headers).toEqual(['col_account', 'col_name', 'col_ps', 'col_month {"month":"06/2099"}', 'col_ytd {"date":"2099-01-01"}', 'col_ks']
      .map(k => `accounting.statement_accounts.${k}`))
  })

  it('datum v hlavičce obratu drží pohromadě a bez úvodních nul', () => {
    const base = report(2500)
    const w = mountTable('balance', 2500, { columns: { ...base.columns!, ytd_from: '01. 01. 2099' } })
    expect(w.get('[data-test="accounts-card-left"]').findAll('thead th')[4]!.text()).toContain('1.\u00a01.\u00a02099')
    expect(w.text()).not.toContain('01.\u00a0')
  })

  it('úsek bez nadpisu nedoplňuje řádkem o prázdných účtech', () => {
    const base = report(-2050)
    const lines: StatementColumnLine[] = [...profitLines(-2050).slice(0, 7), { kind: 'section', key: 'tax' },
      { kind: 'cells', left: cell({ account_id: 90, account_code: '591', ks: 50 }), right: null }]
    const w = mountTable('profit_loss', -2050, { columns: { ...base.columns!, profit_loss: { ...base.columns!.profit_loss, lines } } })
    expect(w.find('[data-test="accounts-total-activities"]').exists()).toBe(true)
    expect(w.text()).not.toContain('no_accounts')
  })

  it('obarví červeně jen neobvyklou stranu', () => {
    const wrapper = mountTable('balance')
    expect(wrapper.get('[data-test="amount-221002-ks"]').classes()).toContain('text-danger-600')
    expect(wrapper.get('[data-test="amount-221002-ks"]').text()).toBe('-2000')
    expect(wrapper.get('[data-test="amount-221-ks"]').classes()).not.toContain('text-danger-600')
  })

  it('odkazuje ze syntetiky i analytiky na inventuru účtu k rozvahovému dni', () => {
    const links = mountTable('balance').findAllComponents(RouterLinkStub)
    expect(links.map(l => l.props('to').params.accountId)).toEqual([20, 22, 40])
    expect(links[0].props('to')).toEqual({
      name: 'accounting-account-statement',
      params: { accountId: 20 },
      query: { from: '2099-01-01', to: '2099-06-30', mode: 'inventory' },
    })
  })

  it('přepínače skrytí nulových účtů a analytik předá stránce', async () => {
    const wrapper = mountTable('balance')
    await wrapper.get('[data-test="accounts-zero-toggle"]').setValue(false)
    await wrapper.get('[data-test="accounts-analytics-toggle"]').setValue(false)
    expect(wrapper.emitted('update:hideZero')).toEqual([[false]])
    expect(wrapper.emitted('update:showAnalytics')).toEqual([[false]])
  })

  it('zvýrazní výsledek hospodaření podle znaménka', () => {
    const loss = mountTable('profit_loss').get('[data-test="accounts-profit-row"]')
    expect(loss.classes()).toContain('bg-danger-50')
    expect(loss.text()).toContain('accounting.statement_accounts.loss')
    const gain = mountTable('profit_loss', 1500).get('[data-test="accounts-profit-row"]')
    expect(gain.classes()).toContain('bg-success-50')
    expect(gain.text()).toContain('1500')
  })

  it('poznámku o účtech 702 a 710 ukáže jen u uzavřeného roku ke konci období', () => {
    expect(mountTable('balance', -2000, { closed: true }).find('[data-test="accounts-closed-note"]').exists()).toBe(false)
    expect(mountTable('balance', -2000, { closed: true, as_of: '2099-12-31' }).find('[data-test="accounts-closed-note"]').exists()).toBe(true)
  })

  it('nesoulad výsledku při filtru dimenze hlásí jako upozornění, ne chybu', () => {
    const plain = mountTable('balance', -2000, { checks: mismatch })
    expect(plain.find('[data-test="accounts-profit-mismatch"]').exists()).toBe(true)
    const dim = mountTable('balance', -2000, { checks: mismatch, dimension: { type_id: 1, value_id: 1, value_ids: [1] } })
    expect(dim.find('[data-test="accounts-profit-mismatch"]').exists()).toBe(false)
    expect(dim.find('[data-test="accounts-profit-mismatch-dimension"]').exists()).toBe(true)
  })

  it('účty s úpravou průběžného rozlišení označí značkou, podbarví obraty a KS a vysvětlí pod tabulkou', () => {
    const lines: StatementColumnLine[] = [
      { kind: 'section', key: 'operating' },
      {
        kind: 'cells',
        left: cell({ account_id: 50, account_code: '551', name: 'Odpisy', account_type: 'expense', month: 400, ytd: 2400, ks: 2400, spread: 2400 }),
        right: cell({ account_id: 60, account_code: '602', name: 'Tržby', account_type: 'revenue', normal_side: 'credit', ks: 5000, ytd: 5000 }),
      },
      {
        kind: 'cells',
        left: null,
        right: cell({ kind: 'analytic', account_id: 61, account_code: '602100', name: 'Předplatné', account_type: 'revenue', normal_side: 'credit', ks: -900, ytd: -900, spread: -900 }),
      },
      { kind: 'result', key: 'profit_row', amounts: amounts(1700) },
    ]
    const base = report(1700)
    const w = mountTable('profit_loss', 1700, { columns: { ...base.columns!, profit_loss: { ...base.columns!.profit_loss, lines } } })

    const mark = w.get('[data-test="spread-mark-551"]')
    expect(mark.attributes('title')).toContain('accounting.statement_accounts.spread_mark')
    expect(mark.attributes('title')).toContain('2400')
    expect(w.find('[data-test="spread-mark-602100"]').exists()).toBe(true)
    expect(w.find('[data-test="spread-mark-602"]').exists()).toBe(false)
    for (const k of ['month', 'ytd', 'ks']) {
      expect(w.get(`[data-test="amount-551-${k}"]`).classes()).toContain('bg-warning-50')
      expect(w.get(`[data-test="amount-602100-${k}"]`).classes()).toContain('bg-warning-50')
    }
    expect(w.get('[data-test="amount-551-ps"]').classes()).not.toContain('bg-warning-50')
    expect(w.get('[data-test="amount-602-ks"]').classes()).not.toContain('bg-warning-50')
    expect(w.get('[data-test="accounts-spread-note"]').text()).toBe('accounting.statement_accounts.spread_note')
  })

  it('bez úprav průběžného rozlišení značky ani poznámku neukáže', () => {
    const w = mountTable('balance')
    expect(w.find('[data-test^="spread-mark-"]').exists()).toBe(false)
    expect(w.find('[data-test="accounts-spread-note"]').exists()).toBe(false)
  })

  it('výsledek hospodaření popíše k datu výkazu a s můstkem doplní zápisy s pozdějším datem', () => {
    const bridge: YearEndProfitBridge = { as_of: '2099-06-30', ends_on: '2099-12-31', vh_as_of: -2000, vh_posted: 1000.5, groups: [{ key: 'deferred_revenue', amount: 3000.5 }] }
    for (const part of ['profit_loss', 'balance'] as const) {
      const w = mountTable(part, -2000, {}, bridge)
      const profit = w.get('[data-test="accounts-profit-row"]')
      expect(profit.text()).toContain('accounting.statement_accounts.profit_row_as_of {"date":"2099-06-30"}')
      const later = w.get('[data-test="accounts-profit-later"]')
      expect(later.text()).toContain('accounting.statement_accounts.profit_later_posted {"date":"2099-06-30"}')
      expect(later.findAll('td').at(-1)!.text()).toBe('3000.5')
      const period = w.get('[data-test="accounts-profit-period"]')
      expect(period.text()).toContain('accounting.statement_accounts.profit_period {"date":"2099-12-31"}')
      expect(period.findAll('td').at(-1)!.text()).toBe(part === 'balance' ? '5500.5' : '1000.5')
      expect(period.classes()).toContain('bg-success-50')
    }
  })

  it('bez můstku nebo bez zápisů s pozdějším datem zůstane jen výsledek k datu výkazu', () => {
    const none = mountTable('profit_loss')
    expect(none.get('[data-test="accounts-profit-row"]').text()).toContain('profit_row_as_of')
    expect(none.find('[data-test="accounts-profit-later"]').exists()).toBe(false)
    const same = mountTable('profit_loss', -2000, {}, { as_of: '2099-06-30', ends_on: '2099-12-31', vh_as_of: -2000, vh_posted: -2000, groups: [] })
    expect(same.find('[data-test="accounts-profit-later"]').exists()).toBe(false)
    expect(same.find('[data-test="accounts-profit-period"]').exists()).toBe(false)
  })
})
