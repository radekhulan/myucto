import { describe, it, expect, beforeEach, vi, afterAll } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

const m = vi.hoisted(() => ({
  listPeriods: vi.fn(),
  updatePeriodStart: vi.fn(),
  updatePeriodBounds: vi.fn(),
  setPeriodStatus: vi.fn(),
  deletePeriod: vi.fn(),
  changePeriodYear: vi.fn(),
  undoPeriodYearChange: vi.fn(),
  toastError: vi.fn(),
  toastSuccess: vi.fn(),
  query: {} as Record<string, string>,
  startMonth: 1,
  settingsGet: vi.fn().mockResolvedValue({}),
  employeesGet: vi.fn().mockResolvedValue({ period_id: 2, starts_on: '2022-01-01', ends_on: '2022-12-31', value: null, source: 'none', period_value: null, supplier_value: null, suggestion: null, mismatch: false, warning: null }),
}))

vi.mock('@/api/accounting', () => ({
  accountingApi: { listPeriods: m.listPeriods, createPeriod: vi.fn(), updatePeriodStart: m.updatePeriodStart, updatePeriodBounds: m.updatePeriodBounds, deletePeriod: m.deletePeriod, changePeriodYear: m.changePeriodYear, undoPeriodYearChange: m.undoPeriodYearChange },
}))

vi.mock('@/api/closing', () => ({
  closingApi: { setPeriodStatus: m.setPeriodStatus },
  closingSettingsApi: { get: m.settingsGet, update: vi.fn() },
  averageEmployeesApi: { get: m.employeesGet, update: vi.fn() },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ canWrite: () => true, can: () => true }),
}))

vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ currentSupplier: { fiscal_year_start_month: m.startMonth } }),
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ error: m.toastError, warning: vi.fn(), success: m.toastSuccess }),
}))

vi.mock('@/composables/useFormat', () => ({ formatDate: (d: string) => d }))

vi.mock('@/composables/useHotkey', () => ({ useHotkey: vi.fn() }))

vi.mock('vue-router', () => ({
  RouterLink: { props: ['to'], template: '<a><slot /></a>' },
  useRoute: () => ({ query: m.query }),
}))

vi.mock('vue-i18n', () => ({
  useI18n: () => ({
    locale: { value: 'cs' },
    t: (key: string) => key,
    te: (key: string) => key.startsWith('accounting.periods.start_errors.') || key.startsWith('accounting.periods.delete_errors.') || key.startsWith('accounting.periods.year_change_errors.'),
  }),
}))

import { RouterLink } from 'vue-router'
import Periods from '@/pages/accounting/Periods.vue'

function period(id: number, status: string) {
  return {
    id,
    fiscal_year: 2020 + id,
    starts_on: `${2020 + id}-01-01`,
    ends_on: `${2020 + id}-12-31`,
    status,
    row_version: 1,
  }
}

beforeEach(() => { vi.setSystemTime(new Date('2026-11-15T12:00:00+01:00')) })
afterAll(() => { vi.useRealTimers() })

describe('Periods: schválení závěrky je konečné', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('u schváleného období nenabízí zrušení schválení, jen zámek s vysvětlením', async () => {
    m.listPeriods.mockResolvedValue([period(1, 'approved')])
    const wrapper = await mountPage()
    expect(wrapper.text()).not.toContain('accounting.closing.approve.revoke_button')
    expect(wrapper.text()).not.toContain('accounting.closing.approve.button')
    expect(wrapper.text()).not.toContain('accounting.closing.reopen.button')
    expect(wrapper.find('[title="accounting.closing.approve.locked_hint"]').exists()).toBe(true)
  })

  it('u uzavřeného období nabízí schválení a znovuotevření', async () => {
    m.listPeriods.mockResolvedValue([period(2, 'closed')])
    const wrapper = await mountPage()
    expect(wrapper.text()).toContain('accounting.closing.approve.button')
    expect(wrapper.text()).toContain('accounting.closing.reopen.button')
    expect(wrapper.text()).not.toContain('accounting.closing.approve.revoke_button')
  })

  it('po uplynutí lhůty nabízí schválení a vysvětlí nedostupné znovuotevření', async () => {
    m.listPeriods.mockResolvedValue([{ ...period(2, 'closed'), expired_reopen_deadline: '2023-12-31' }])
    const wrapper = await mountPage()
    expect(wrapper.text()).toContain('accounting.closing.approve.button')
    expect(wrapper.text()).toContain('accounting.closing.reopen.expired')
    expect(wrapper.text()).not.toContain('accounting.closing.reopen.button')
  })
})

describe('Periods: schválení blokované podklady kategorizace', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('nechá dialog otevřený s hláškou a odkazy na opravu', async () => {
    m.listPeriods.mockResolvedValue([period(2, 'closed')])
    m.setPeriodStatus.mockRejectedValueOnce({
      response: { status: 422, data: { error: { code: 'statement_notes_not_frozen', message: 'Kategorii nelze určit. Účty s rozdílem: 641.' } } },
    })
    const wrapper = await mountPage()
    await wrapper.findAll('button').find(b => b.text().includes('accounting.closing.approve.button'))!.trigger('click')
    await wrapper.findAll('button').find(b => b.text().includes('common.confirm'))!.trigger('click')
    await flushPromises()

    const panel = wrapper.get('[data-test="approve-blocked"]')
    expect(panel.text()).toContain('Účty s rozdílem: 641.')
    expect(panel.text()).toContain('accounting.closing.approve.fix_net_turnover')
    expect(panel.text()).toContain('accounting.closing.approve.fix_employees')
  })

  it('odmítnutí 409 s vlastním důvodem nevydává za souběžnou změnu období', async () => {
    m.listPeriods.mockResolvedValue([period(2, 'closed')])
    m.setPeriodStatus.mockRejectedValueOnce({
      response: { status: 409, data: { error: { code: 'deferred_tax_source_changed', message: 'Obnovte podklady odložené daně.' } } },
    })
    const wrapper = await mountPage()
    await wrapper.findAll('button').find(b => b.text().includes('accounting.closing.approve.button'))!.trigger('click')
    await wrapper.findAll('button').find(b => b.text().includes('common.confirm'))!.trigger('click')
    await flushPromises()

    expect(m.toastError).toHaveBeenCalledWith('Obnovte podklady odložené daně.')
  })
})

describe('Periods: začátek prvního období (#227)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('změnu začátku nabízí jen u prvního otevřeného období', async () => {
    m.listPeriods.mockResolvedValue([period(7, 'open'), period(6, 'open')])
    const wrapper = await mountPage()
    expect(wrapper.findAll('table button[aria-haspopup="menu"]')).toHaveLength(1)

    await wrapper.get('table button[aria-haspopup="menu"]').trigger('click')
    await wrapper.get('[data-action="period-change-start"]').trigger('click')
    expect((wrapper.get('[data-test="period-end-select"]').element as HTMLSelectElement).value).toBe('2026-12-31')
  })

  it('u uzavřeného prvního období změnu nenabízí', async () => {
    m.listPeriods.mockResolvedValue([period(6, 'closed'), period(7, 'open')])
    const wrapper = await mountPage()
    expect(wrapper.find('table button[aria-haspopup="menu"]').exists()).toBe(false)
  })

  it('pošle nový začátek s row_version a chybu serveru ukáže v dialogu', async () => {
    m.listPeriods.mockResolvedValue([period(6, 'open')])
    m.updatePeriodStart.mockRejectedValueOnce({
      response: { data: { error: { code: 'entries_before_start', entries_count: 2, first_entry_date: '2026-03-01' } } },
    })
    const wrapper = await mountPage()
    await wrapper.get('table button[aria-haspopup="menu"]').trigger('click')
    await wrapper.get('[data-action="period-change-start"]').trigger('click')
    await wrapper.get('[data-test="period-start-save"]').trigger('click')
    await flushPromises()

    expect(m.updatePeriodStart).toHaveBeenCalledWith(6, '2026-01-01', 1)
    expect(wrapper.get('[data-test="period-start-dialog"]').text()).toContain('accounting.periods.start_errors.entries_before_start')

    m.updatePeriodStart.mockResolvedValueOnce({})
    await wrapper.get('[data-test="period-start-save"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="period-start-dialog"]').exists()).toBe(false)
  })
})

describe('Periods: prodloužené první období (§ 3 odst. 2 ZoÚ)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.query = {}
  })

  const firstYear = () => ({
    ...period(6, 'open'),
    bounds_options: {
      fiscal_start_month: 1,
      prolong_last_months: 3,
      ends: [{ ends_on: '2026-12-31', fiscal_year: 2026, prolonged: false }],
    },
  })

  async function openDialog() {
    const wrapper = await mountPage()
    await wrapper.get('table button[aria-haspopup="menu"]').trigger('click')
    await wrapper.get('[data-action="period-change-start"]').trigger('click')
    return wrapper
  }

  function endValues(wrapper: Awaited<ReturnType<typeof mountPage>>): string[] {
    return wrapper.findAll('[data-test="period-end-select"] option').map(o => (o.element as HTMLOptionElement).value)
  }

  it('vznik v posledních třech měsících nabídne i konec následujícího roku a pošle hranice', async () => {
    m.listPeriods.mockResolvedValue([firstYear()])
    const wrapper = await openDialog()
    expect(endValues(wrapper)).toEqual(['2026-12-31'])
    expect(wrapper.find('[data-test="period-prolong-hint"]').exists()).toBe(false)

    ;(wrapper.vm as any).startDialog.starts_on = '2026-11-10'
    await flushPromises()
    expect(endValues(wrapper)).toEqual(['2026-12-31', '2027-12-31'])
    expect(wrapper.get('[data-test="period-prolong-hint"]').text()).toContain('accounting.periods.prolong_hint')

    await wrapper.get('[data-test="period-end-select"]').setValue('2027-12-31')
    expect(wrapper.get('[data-test="period-prolong-tax"]').text()).toContain('accounting.periods.prolong_tax_hint')
    m.updatePeriodBounds.mockResolvedValueOnce({})
    await wrapper.get('[data-test="period-start-save"]').trigger('click')
    await flushPromises()

    expect(m.updatePeriodBounds).toHaveBeenCalledWith(6, '2026-11-10', '2027-12-31', 1)
    expect(m.updatePeriodStart).not.toHaveBeenCalled()
  })

  it('začátek dřív než v posledních třech měsících prodloužený konec nenabízí', async () => {
    m.listPeriods.mockResolvedValue([firstYear()])
    const wrapper = await openDialog()
    ;(wrapper.vm as any).startDialog.starts_on = '2026-09-30'
    await flushPromises()
    expect(endValues(wrapper)).toEqual(['2026-12-31'])
  })

  it('zkrácení prodlouženého období zpět a chyba se zápisy po konci', async () => {
    m.listPeriods.mockResolvedValue([{ ...period(7, 'open'), starts_on: '2026-11-10', ends_on: '2027-12-31' }])
    m.updatePeriodBounds.mockRejectedValueOnce({
      response: { data: { error: { code: 'entries_after_end', entries_count: 1, last_entry_date: '2027-06-15' } } },
    })
    const wrapper = await openDialog()
    expect(endValues(wrapper)).toEqual(['2026-12-31', '2027-12-31'])
    await wrapper.get('[data-test="period-end-select"]').setValue('2026-12-31')
    await wrapper.get('[data-test="period-start-save"]').trigger('click')
    await flushPromises()

    expect(m.updatePeriodBounds).toHaveBeenCalledWith(7, '2026-11-10', '2026-12-31', 1)
    expect(wrapper.get('[data-test="period-start-dialog"]').text()).toContain('accounting.periods.start_errors.entries_after_end')
  })
})

describe('Periods: smazání omylem vzniklého období', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.query = {}
  })

  it('akci Smazat nabízí jen u období, které server označil jako smazatelné', async () => {
    m.listPeriods.mockResolvedValue([{ ...period(6, 'open'), created_reason: 'setup' }, { ...period(-4, 'open'), created_reason: 'posting', deletable: true }])
    const wrapper = await mountPage()
    const buttons = wrapper.findAll('[data-test="period-delete"]')
    expect(buttons).toHaveLength(1)
    expect(buttons[0].element.closest('tr')!.textContent).toContain('2016')
  })

  it('po potvrzení smaže období s row_version a načte seznam znovu', async () => {
    m.listPeriods.mockResolvedValue([{ ...period(-4, 'open'), row_version: 3, deletable: true }])
    m.deletePeriod.mockResolvedValueOnce({ deleted: true, id: -4 })
    const wrapper = await mountPage()
    await wrapper.get('[data-test="period-delete"]').trigger('click')
    expect(m.deletePeriod).not.toHaveBeenCalled()
    expect(wrapper.get('[data-test="confirm-message"]').text()).toBe('accounting.periods.delete_text')

    await wrapper.get('[data-test="confirm-ok"]').trigger('click')
    await flushPromises()

    expect(m.deletePeriod).toHaveBeenCalledWith(-4, 3)
    expect(m.toastSuccess).toHaveBeenCalledWith('accounting.periods.deleted')
    expect(m.listPeriods).toHaveBeenCalledTimes(2)
    expect(wrapper.find('[data-test="confirm-message"]').exists()).toBe(false)
  })

  it('odmítnutí serverem ukáže přeloženou hlášku', async () => {
    m.listPeriods.mockResolvedValue([{ ...period(-4, 'open'), deletable: true }])
    m.deletePeriod.mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'period_has_entries', entries_count: 1 } } } })
    const wrapper = await mountPage()
    await wrapper.get('[data-test="period-delete"]').trigger('click')
    await wrapper.get('[data-test="confirm-ok"]').trigger('click')
    await flushPromises()

    expect(m.toastError).toHaveBeenCalledWith('accounting.periods.delete_errors.period_has_entries')
  })

  it('zrušení dialogu nic nemaže', async () => {
    m.listPeriods.mockResolvedValue([{ ...period(-4, 'open'), deletable: true }])
    const wrapper = await mountPage()
    await wrapper.get('[data-test="period-delete"]').trigger('click')
    await wrapper.get('[data-test="confirm-cancel"]').trigger('click')
    await flushPromises()
    expect(m.deletePeriod).not.toHaveBeenCalled()
  })

  it('zvýrazní rok z prokliku nálezu uzávěrky', async () => {
    m.query = { fiscal_year: '2016' }
    m.listPeriods.mockResolvedValue([period(6, 'open'), { ...period(-4, 'open'), deletable: true }])
    const wrapper = await mountPage()
    const highlighted = wrapper.findAll('tr.bg-warning-50')
    expect(highlighted).toHaveLength(1)
    expect(highlighted[0].text()).toContain('2016')
  })
})

describe('Periods: proklik k počtu zaměstnanců', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('otevře nastavení uzávěrky s obdobím z prokliku', async () => {
    m.query = { settings: 'employees', period_id: '2' }
    m.listPeriods.mockResolvedValue([period(1, 'closed'), period(2, 'open')])
    const wrapper = await mountPage()
    expect(m.settingsGet).toHaveBeenCalled()
    expect(m.employeesGet).toHaveBeenCalledWith(2)
    expect(wrapper.find('[data-test="average-employees-panel"]').exists()).toBe(true)
    m.query = {}
  })
})

describe('Periods: nové období', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('změna účetního roku posune začátek i konec', async () => {
    m.listPeriods.mockResolvedValue([period(5, 'closed')])
    const wrapper = await mountPage()
    await wrapper.findAll('button').find(b => b.text().includes('accounting.periods.new'))!.trigger('click')
    const dates = () => wrapper.findAllComponents({ name: 'DateInput' }).map(c => c.props('modelValue'))
    expect(dates()).toEqual(['2026-01-01', '2026-12-31'])
    await wrapper.get('input[type="number"]').setValue('2027')
    await flushPromises()
    expect(dates()).toEqual(['2027-01-01', '2027-12-31'])
    await wrapper.get('input[type="number"]').setValue('202')
    await flushPromises()
    expect(dates()).toEqual(['2027-01-01', '2027-12-31'])
  })

  it('po přechodném období nabídne kalendářní rok, i když v nastavení zůstal hospodářský', async () => {
    m.startMonth = 7
    try {
      m.listPeriods.mockResolvedValue([
        { ...period(5, 'open'), starts_on: '2025-07-01', ends_on: '2025-12-31' },
        { ...period(4, 'closed'), starts_on: '2024-07-01', ends_on: '2025-06-30' },
      ])
      const wrapper = await mountPage()
      await wrapper.findAll('button').find(b => b.text().includes('accounting.periods.new'))!.trigger('click')
      await wrapper.get('input[type="number"]').setValue('2026')
      const dates = wrapper.findAllComponents({ name: 'DateInput' })
      await dates[0]!.vm.$emit('update:modelValue', '2026-01-02')
      await flushPromises()
      expect((wrapper.get('input[type="number"]').element as HTMLInputElement).value).toBe('2026')
      await dates[0]!.vm.$emit('update:modelValue', '2027-01-01')
      await flushPromises()
      expect((wrapper.get('input[type="number"]').element as HTMLInputElement).value).toBe('2027')
    } finally { m.startMonth = 1 }
  })
})

describe('Periods: změna účetního roku a likvidace', () => {
  beforeEach(() => { vi.clearAllMocks(); m.query = {}; m.startMonth = 1 })
  const allowed = { role: null, can_change_year: true, can_liquidate: true, can_undo: false }

  it('akce ukáže jen tam, kde je server dovolí, a období označí 2026/2 s jeho úlohou', async () => {
    m.listPeriods.mockResolvedValue([
      { ...period(6, 'open'), ends_on: '2026-06-30', year_change: { role: 'before_year_change', can_change_year: false, can_liquidate: false, can_undo: true } },
      { ...period(7, 'open'), fiscal_year: 20262, starts_on: '2026-07-01', ends_on: '2027-06-30', year_change: allowed },
    ])
    const wrapper = await mountPage()
    expect(wrapper.text()).toContain('2026/2')
    expect(wrapper.text()).not.toContain('20262')
    expect(wrapper.get('[data-test="period-role"]').text()).toBe('accounting.periods.role.before_year_change')
    expect(wrapper.find('[data-action="period-year_change"]').exists()).toBe(false)
    const menus = wrapper.findAll('table button[aria-haspopup="menu"]')
    expect(menus).toHaveLength(2)
    await menus[0].trigger('click')
    expect(wrapper.find('[data-action="period-undo"]').exists()).toBe(true)
    await menus[0].trigger('click')
    await menus[1].trigger('click')
    expect(wrapper.find('[data-action="period-undo"]').exists()).toBe(false)
    expect(wrapper.find('[data-action="period-year_change"]').exists()).toBe(true)
    expect(wrapper.find('[data-action="period-liquidation"]').exists()).toBe(true)
  })

  it('změna pošle vybraný konec období, náhled ukáže navazující rok', async () => {
    m.listPeriods.mockResolvedValue([{ ...period(6, 'open'), year_change: allowed }])
    m.changePeriodYear.mockResolvedValue({ moved_entries: 3 })
    const wrapper = await mountPage()
    await wrapper.get('table button[aria-haspopup="menu"]').trigger('click')
    await wrapper.get('[data-action="period-year_change"]').trigger('click')
    expect(wrapper.get('[data-test="period-year-save"]').attributes('disabled')).toBeDefined()
    await wrapper.get('[data-test="period-year-end"]').setValue('2027-06-30')
    expect(wrapper.get('[data-test="period-year-preview"]').text()).toContain('accounting.periods.year_change.long_period')
    await wrapper.get('[data-test="period-year-end"]').setValue('2026-06-30')
    expect(wrapper.get('[data-test="period-year-preview"]').text()).not.toContain('long_period')
    await wrapper.get('[data-test="period-year-save"]').trigger('click')
    await flushPromises()
    expect(m.changePeriodYear).toHaveBeenCalledWith(6, { kind: 'year_change', ends_on: '2026-06-30', row_version: 1 })
    expect(wrapper.find('[data-test="period-year-dialog"]').exists()).toBe(false)
    expect(m.listPeriods).toHaveBeenCalledTimes(2)
  })

  it('likvidace pošle den vstupu, vrácení jen verzi období', async () => {
    m.listPeriods.mockResolvedValue([{ ...period(6, 'open'), year_change: { ...allowed, role: 'before_liquidation', can_undo: true } }])
    m.changePeriodYear.mockResolvedValue({ moved_entries: 0 })
    m.undoPeriodYearChange.mockResolvedValue({ moved_entries: 0 })
    const wrapper = await mountPage()
    await wrapper.get('table button[aria-haspopup="menu"]').trigger('click')
    await wrapper.get('[data-action="period-liquidation"]').trigger('click')
    const { default: DateInput } = await import('@/components/ui/DateInput.vue')
    await wrapper.get('[data-test="period-year-dialog"]').getComponent(DateInput).vm.$emit('update:modelValue', '2026-04-15')
    await wrapper.get('[data-test="period-year-save"]').trigger('click')
    await flushPromises()
    expect(m.changePeriodYear).toHaveBeenCalledWith(6, { kind: 'liquidation', entered_on: '2026-04-15', row_version: 1 })
    await wrapper.get('table button[aria-haspopup="menu"]').trigger('click')
    await wrapper.get('[data-action="period-undo"]').trigger('click')
    expect(wrapper.get('[data-test="period-year-dialog"]').text()).toContain('undo_liquidation')
    await wrapper.get('[data-test="period-year-save"]').trigger('click')
    await flushPromises()
    expect(m.undoPeriodYearChange).toHaveBeenCalledWith(6, 1)
  })

  it.each(['closing_entries_exist', 'period_has_dependent_rows', 'period_not_open', 'period_label_data_exists', 'period_stock_method_start_locked'])(
    'odmítnutí %s nechá dialog otevřený a nabídne cestu k opravě', async code => {
      m.listPeriods.mockResolvedValue([{ ...period(6, 'open'), year_change: { ...allowed, can_undo: true } }])
      m.undoPeriodYearChange.mockRejectedValue({ response: { status: 409, data: { error: { code, message: 'x' } } } })
      const wrapper = await mountPage()
      await wrapper.get('table button[aria-haspopup="menu"]').trigger('click')
      await wrapper.get('[data-action="period-undo"]').trigger('click')
      await wrapper.get('[data-test="period-year-save"]').trigger('click')
      await flushPromises()
      expect(wrapper.get('[data-test="period-year-error"]').text()).toContain(`accounting.periods.year_change_errors.${code}`)
      expect(wrapper.find('[data-test="period-year-fix"]').exists()).toBe(true)
    })

  it.each([
    ['period_label_data_exists', { name: 'reports-income-tax', query: { type: 'po', year: '20262' } }],
    ['closing_entries_exist', '/accounting/periods/7/closing'],
  ])('vrácení zablokované navazujícím obdobím (%s) vede na něj, ne na období před změnou', async (code, target) => {
    m.listPeriods.mockResolvedValue([{ ...period(6, 'open'), year_change: { ...allowed, can_undo: true } }])
    m.undoPeriodYearChange.mockRejectedValue({ response: { status: 409, data: { error: { code, message: 'x', period_id: 7, fiscal_year: 20262 } } } })
    const wrapper = await mountPage()
    await wrapper.get('table button[aria-haspopup="menu"]').trigger('click')
    await wrapper.get('[data-action="period-undo"]').trigger('click')
    await wrapper.get('[data-test="period-year-save"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="period-year-blocked"]').text()).toContain('blocked_by')
    expect(wrapper.findAllComponents(RouterLink).find(link => link.attributes('data-test') === 'period-year-fix')?.props('to')).toEqual(target)
  })
})

async function mountPage() {
  const wrapper = mount(Periods, {
    props: { embedded: true },
    global: { stubs: { teleport: true, Modal: { props: ['title'], template: '<div><slot /><slot name="footer" /></div>' } } },
  })
  await flushPromises()
  return wrapper
}
