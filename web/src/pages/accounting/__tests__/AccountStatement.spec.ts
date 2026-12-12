import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { reactive } from 'vue'

const m = vi.hoisted(() => ({
  getAccountStatement: vi.fn(),
  getAccountInventory: vi.fn(),
  getOpenItems: vi.fn(),
  exportReport: vi.fn(),
  replace: vi.fn(),
  query: {} as Record<string, string>,
}))

vi.mock('@/api/accounting', () => ({
  accountingApi: {
    getAccountStatement: m.getAccountStatement,
    getAccountInventory: m.getAccountInventory,
    getOpenItems: m.getOpenItems,
    exportReport: m.exportReport,
  },
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn() }) }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: (v: number) => String(v), formatDate: (v: string) => v }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true }) }))
vi.mock('@/composables/useDimensions', () => ({
  useDimensions: () => ({
    enabled: { value: true },
    types: { value: [{ id: 1, name: 'Středisko', is_active: true }] },
    valueById: { value: new Map([[9, { type_id: 1 }], [10, { type_id: 1 }]]) },
    valueLabel: (id: number) => id === 9 ? 'A Výroba' : 'B Servis',
    load: () => Promise.resolve(),
  }),
}))
vi.mock('@/components/accounting/JournalSourceDrawer.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/utils/journalSourceLink', () => ({ journalSourceLink: () => null, journalEntryLink: () => ({ name: 'x' }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ locale: { value: 'cs' }, t: (key: string) => key }) }))
vi.mock('vue-router', () => ({
  RouterLink: { name: 'RouterLink', props: ['to'], template: '<a><slot /></a>' },
  useRoute: () => reactive({ params: { accountId: '7' }, query: m.query }),
  useRouter: () => ({ replace: m.replace }),
}))

import AccountStatement from '@/pages/accounting/AccountStatement.vue'

function statement(patch: Record<string, unknown> = {}) {
  return {
    account: { id: 7, code: '321', name: 'Dodavatelé', type: 'liability', normal_side: 'credit', balance_sign: -1 },
    opening_balance: -800, opening_balance_signed: 800, opening_balance_unusual: false,
    closing_balance: 100, closing_balance_signed: -100, closing_balance_unusual: true,
    items: [{
      entry_id: 1, entry_date: '2099-03-01', document_no: 'D1', description: 'Úhrada', source_type: 'manual', source_id: null,
      side: 'debit', amount: 900, balance: 100, balance_signed: -100, balance_unusual: true,
      account_id: 7, account_code: '321', account_name: 'Dodavatelé', line_id: 1, line_no: 1, counter_accounts: '221',
      partner: null, variable_symbol: null, currency: 'CZK', amount_foreign: null, pairing_id: null,
    }],
    total: 1, page: 1, per_page: 50, turnover_md: 900, turnover_d: 0,
    counter_totals: [
      { account_id: 21, account_code: '221', name: 'Banka', parent_id: null, md: 600, d: 0 },
      { account_id: 11, account_code: '211', name: 'Pokladna', parent_id: null, md: 300, d: 0 },
    ],
    counter_filter: null,
    ...patch,
  }
}

function mountPage() {
  return mount(AccountStatement, { global: { stubs: { DateInput: true, EmptyState: true, DimensionPicker: true } } })
}

describe('AccountStatement.vue', () => {
  beforeEach(() => {
    for (const fn of [m.getAccountStatement, m.getAccountInventory, m.getOpenItems, m.replace, m.exportReport]) fn.mockReset()
    for (const k of Object.keys(m.query)) delete m.query[k]
    m.getAccountStatement.mockResolvedValue(statement())
  })

  it('ukazuje zůstatek se znaménkem podle typu účtu a neobvyklou stranu červeně', async () => {
    const wrapper = mountPage()
    await flushPromises()

    expect(wrapper.get('[data-testid="opening-amount"]').text()).toBe('800')
    const closing = wrapper.get('[data-testid="closing-amount"]')
    expect(closing.text()).toBe('-100')
    expect(closing.classes()).toContain('text-danger-600')
  })

  it('sečte součty podle protiúčtu a kliknutím na řádek opis vyfiltruje', async () => {
    const wrapper = mountPage()
    await flushPromises()

    expect(wrapper.get('[data-testid="counter-totals"]').text()).toContain('900')
    await wrapper.findAll('[data-testid="counter-row"]')[0].trigger('click')
    await flushPromises()

    expect(m.getAccountStatement.mock.calls.at(-1)?.[1].counter_account_id).toBe(21)
    expect(m.replace.mock.calls.at(-1)?.[0].query.counter).toBe('21')
  })

  it('u řádku s dvojicí ukáže jediný protiúčet a označí rozložený starší zápis i M : N', async () => {
    const base = statement().items[0]
    m.getAccountStatement.mockResolvedValue(statement({
      items: [
        { ...base, line_id: 1, counter_accounts: '221', pair_no: 1, counter_account_id: 21 },
        { ...base, line_id: 2, counter_accounts: '602', pair_status: 'derived' },
        { ...base, line_id: 3, counter_accounts: '501, 502', pair_status: 'composite_mn' },
      ],
      total: 3,
    }))
    const wrapper = mountPage()
    await flushPromises()

    const cells = wrapper.findAll('[data-test="counter-cell"]')
    expect(cells.map(c => c.text())).toEqual([
      '221',
      '602accounting.pairs.statement.derived',
      '501, 502accounting.pairs.badge_mn',
    ])
    expect(cells[0].find('span').exists()).toBe(false)
  })

  it('filtr z výběru a jeho zrušení', async () => {
    const wrapper = mountPage()
    await flushPromises()

    await wrapper.get('[data-testid="counter-filter"]').setValue('11')
    await flushPromises()
    expect(m.getAccountStatement.mock.calls.at(-1)?.[1].counter_account_id).toBe(11)

    await wrapper.get('[data-testid="counter-filter"]').setValue('')
    await flushPromises()
    expect(m.getAccountStatement.mock.calls.at(-1)?.[1]).not.toHaveProperty('counter_account_id')
  })

  it('export nese protiúčet i technický kontext rozbaleného měsíce knihy', async () => {
    Object.assign(m.query, { counter: '21', opening_date: '2026-01-01', include_analytics: '0', client: 'Kupující', item: 'Konzultace' })
    m.exportReport.mockResolvedValue({ data: new Blob() })
    URL.createObjectURL = vi.fn(() => 'blob:x')
    URL.revokeObjectURL = vi.fn()
    const wrapper = mountPage()
    await flushPromises()

    const exportButton = wrapper.findAll('button').find(b => b.text() === 'accounting.account_statement.export_xlsx')!
    expect(exportButton.attributes('disabled')).toBeUndefined()
    await exportButton.trigger('click')
    await flushPromises()

    expect(m.exportReport.mock.calls[0][1]).toMatchObject({
      counter_account_id: 21, opening_date: '2026-01-01', include_analytics: 0, client: 'Kupující', item: 'Konzultace',
    })
  })

  it('sdíleným filtrem vybere více hodnot a vypne podřízené hodnoty', async () => {
    const wrapper = mountPage()
    await flushPromises()
    const filter = wrapper.get('[data-test="dimension-report-filters"]')
    await filter.get('select').setValue('1')
    filter.findComponent({ name: 'DimensionPicker' }).vm.$emit('update:modelValue', 9)
    await flushPromises()
    await filter.get('[data-test="dimension-report-filters-add"]').trigger('click')
    await filter.findAll('select')[1].setValue('1')
    filter.findAllComponents({ name: 'DimensionPicker' })[1].vm.$emit('update:modelValue', 10)
    await flushPromises()
    await filter.get('input[type="checkbox"]').setValue(false)
    await flushPromises()
    expect(m.getAccountStatement).toHaveBeenLastCalledWith(7, expect.objectContaining({ dimension_value_id: '9,10', dimension_descendants: 0, page: 1 }))
    expect(m.replace).toHaveBeenLastCalledWith({ query: expect.objectContaining({ dimension_value_id: '9,10', dimension_descendants: '0' }) })
  })

  it('rozpad ukáže součet a varování, hodnota nastaví přesný filtr a export zachová obě volby', async () => {
    const totals = { opening_balance_signed: 800, turnover_md: 900, turnover_d: 0, closing_balance_signed: -100 }
    m.getAccountStatement.mockImplementation(async (_id, params) => statement(params.group_by_dimension_type ? {
      dimension_breakdown: {
        type_id: 1, type_name: 'Středisko', matches: false, totals,
        rows: [
          { value_id: 9, code: 'A', name: 'Výroba', ...totals },
          { value_id: null, code: null, name: null, opening_balance_signed: 0, turnover_md: 0, turnover_d: 0, closing_balance_signed: 0 },
        ],
      },
    } : {}))
    m.query.counter = '21'
    m.exportReport.mockResolvedValue({ data: new Blob() })
    URL.createObjectURL = vi.fn(() => 'blob:x')
    URL.revokeObjectURL = vi.fn()
    const wrapper = mountPage()
    await flushPromises()
    await wrapper.get('[data-testid="group-by-dimension"]').setValue('1')
    await flushPromises()

    expect(m.getAccountStatement).toHaveBeenLastCalledWith(7, expect.objectContaining({ group_by_dimension_type: 1 }))
    const breakdown = wrapper.get('[data-testid="dimension-breakdown"]')
    expect(breakdown.get('tfoot').text()).toContain('900')
    expect(breakdown.get('[role="alert"]').text()).toBe('accounting.account_statement.dimension_breakdown_mismatch')
    const rows = breakdown.findAll('tbody tr')
    expect(rows[1].text()).toContain('accounting.account_statement.dimension_unassigned')
    expect(rows[1].find('button').exists()).toBe(false)
    await rows[0].get('button').trigger('click')
    await flushPromises()

    const params = m.getAccountStatement.mock.calls.at(-1)?.[1]
    expect(params).toMatchObject({ group_by_dimension_type: 1, dimension_value_id: '9', dimension_descendants: 0 })
    expect(params).not.toHaveProperty('counter_account_id')
    await wrapper.findAll('button').find(b => b.text() === 'accounting.account_statement.export_xlsx')!.trigger('click')
    await flushPromises()
    expect(m.exportReport).toHaveBeenCalledWith('/accounting/reports/account-statement/7/export', expect.objectContaining({
      format: 'xlsx', group_by_dimension_type: 1, dimension_value_id: '9', dimension_descendants: 0,
    }))
  })

  it('pomalejší odpověď na původní rozpad nepřepíše novější výpis', async () => {
    let completeGrouped!: (result: ReturnType<typeof statement>) => void
    const grouped = new Promise<ReturnType<typeof statement>>(resolve => { completeGrouped = resolve })
    m.getAccountStatement.mockResolvedValueOnce(statement()).mockReturnValueOnce(grouped).mockResolvedValueOnce(statement())
    const wrapper = mountPage()
    await flushPromises()
    const select = wrapper.get('[data-testid="group-by-dimension"]')
    await select.setValue('1')
    await select.setValue('')
    await flushPromises()
    completeGrouped(statement({ opening_balance_signed: 500 }))
    await flushPromises()
    expect(wrapper.get('[data-testid="opening-amount"]').text()).toBe('800')
  })

  it('proklik z měsíce hlavní knihy zúží opis jejími filtry a ukáže je jako štítky', async () => {
    Object.assign(m.query, {
      from: '2026-09-10', to: '2026-09-30', vendor: 'Dodavatel A', dimension_value_id: '9', dimension_descendants: '1',
      after_closing: '1', opening_date: '2026-09-10', include_analytics: '0', counter: '21',
    })
    m.getAccountStatement.mockResolvedValue(statement({
      counter_totals: null,
      dimension: { type_id: 1, value_id: 9, value_ids: [9], label: 'Středisko Praha' },
    }))
    const wrapper = mountPage()
    await flushPromises()

    const params = m.getAccountStatement.mock.calls[0][1]
    expect(params).toMatchObject({
      from: '2026-09-10', to: '2026-09-30', vendor: 'Dodavatel A', dimension_value_id: '9', dimension_descendants: 1,
      after_closing: 1, opening_date: '2026-09-10', include_analytics: 0,
    })
    // Protiúčet s filtry knihy API odmítne — filtr se nepošle ani nenabídne.
    expect(params).not.toHaveProperty('counter_account_id')
    expect(wrapper.find('[data-testid="counter-filter"]').exists()).toBe(false)

    const chips = wrapper.findAll('[data-testid="ledger-scope-chip"]').map(c => c.text())
    expect(chips).toEqual([
      'accounting.general_ledger.filter_vendor: Dodavatel A',
      'accounting.general_ledger.export_dimension: Středisko Praha',
      'accounting.reports.after_closing',
      'accounting.account_statement.scope_own_only',
    ])
    const exportBtn = wrapper.findAll('button').find(b => b.text() === 'accounting.account_statement.export_pdf')!
    expect(exportBtn.attributes('disabled')).toBeDefined()
  })

  it('odebraný štítek zmizí z dotazu i z adresy, zrušení všech vrátí celý opis', async () => {
    Object.assign(m.query, { from: '2026-09-01', to: '2026-09-30', client: 'Odběratel B', after_closing: '1', opening_date: '2026-09-01' })
    const wrapper = mountPage()
    await flushPromises()

    await wrapper.findAll('[data-testid="ledger-scope-chip"] button')[0].trigger('click')
    await flushPromises()
    let params = m.getAccountStatement.mock.calls.at(-1)?.[1]
    expect(params).not.toHaveProperty('client')
    expect(params).toMatchObject({ after_closing: 1, opening_date: '2026-09-01' })
    expect(m.replace.mock.calls.at(-1)?.[0].query).toMatchObject({ after_closing: '1', from: '2026-09-01' })
    expect(m.replace.mock.calls.at(-1)?.[0].query).not.toHaveProperty('client')

    await wrapper.get('[data-testid="ledger-scope-clear"]').trigger('click')
    await flushPromises()
    params = m.getAccountStatement.mock.calls.at(-1)?.[1]
    expect(params).not.toHaveProperty('after_closing')
    expect(params).not.toHaveProperty('opening_date')
    expect(wrapper.find('[data-testid="ledger-scope"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="counter-filter"]').exists()).toBe(true)
  })

  it('proklik z výkazů otevře inventuru účtu s řádky analytik', async () => {
    m.query.mode = 'inventory'
    m.query.to = '2099-06-30'
    m.getAccountInventory.mockResolvedValue({
      account: { id: 7, code: '321', name: 'Dodavatelé', type: 'liability', normal_side: 'credit' },
      inventoriable: true,
      period: { id: 5, fiscal_year: 2099, starts_on: '2099-01-01', ends_on: '2099-12-31' },
      as_of: '2099-12-31',
      inventory: { status: 'in_progress', completed: false, responsible_person: 'Jana' },
      rows: [{ account_id: 71, account_code: '321001', name: 'Analytika', book_display: 1000, counted_display: 900, difference_display: -100, resolved: true, documentation_hint: 'Saldokonto', item_note: 'Dobropis' }],
    })
    const wrapper = mountPage()
    await flushPromises()

    expect(m.getAccountInventory).toHaveBeenCalledWith(7, '2099-06-30')
    const box = wrapper.get('[data-testid="account-inventory"]')
    expect(box.text()).toContain('321001')
    expect(box.text()).toContain('-100')
    expect(box.text()).toContain('Dobropis')
    const protocolLink = wrapper.findAllComponents({ name: 'RouterLink' })
      .find((link) => link.attributes('data-testid') === 'inventory-protocol-link')
    expect(protocolLink?.props('to')).toEqual({
      name: 'accounting-balance-inventory', query: { period_id: 5, account: 7 },
    })
  })

  it('výsledkový účet se neinventarizuje, ale proklik neskončí chybou', async () => {
    m.query.mode = 'inventory'
    m.getAccountInventory.mockResolvedValue({
      account: { id: 7, code: '518', name: 'Služby', type: 'expense', normal_side: 'debit' },
      inventoriable: false, period: null, as_of: null, inventory: null, rows: [],
    })
    const wrapper = mountPage()
    await flushPromises()

    expect(wrapper.find('[data-testid="inventory-not-applicable"]').exists()).toBe(true)
  })
})
