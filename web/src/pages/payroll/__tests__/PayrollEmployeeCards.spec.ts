import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { ref } from 'vue'
import type {
  PayrollEmployeeCardMonth,
  PayrollInputStatus,
  PayrollQuickInputRef,
  PayrollQuickInputRow,
  PayrollQuickSurchargeKind,
  PayrollQuickSurchargeState,
} from '@/api/payroll'

const m = vi.hoisted(() => ({
  employeeCards: vi.fn(),
  canWrite: vi.fn(() => false),
}))

vi.mock('@/api/payroll', () => ({
  payrollApi: { employeeCards: m.employeeCards },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ canWrite: m.canWrite }),
}))

// `useFormat` (sdílené formátování) táhne @/i18n, které volá skutečné
// `createI18n` — továrna proto musí původní modul rozprostřít, ne nahradit.
vi.mock('vue-i18n', async (importOriginal) => {
  const original = await importOriginal<typeof import('vue-i18n')>()
  const { default: cs } = await import('@/i18n/cs.json')
  const { te } = original.createI18n({ legacy: false, locale: 'cs', messages: { cs } }).global
  return {
    ...original,
    useI18n: () => ({
      t: (key: string, params?: Record<string, unknown>) =>
        params ? `${key}:${JSON.stringify(params)}` : key,
      te,
      locale: ref('cs-CZ'),
    }),
  }
})

import PayrollEmployeeCards from '@/pages/payroll/PayrollEmployeeCards.vue'

/**
 * Výchozí stav zákonných příplatků: druh je dostupný, ale nic zadaného nemá.
 * Server ho posílá u každého řádku, takže fixtura ho posílat musí taky —
 * jinak by testy běžely nad tvarem, který v odpovědi nikdy nenastane.
 */
function surchargeStates(
  overrides: Partial<Record<PayrollQuickSurchargeKind, Partial<PayrollQuickSurchargeState>>> = {},
): Record<PayrollQuickSurchargeKind, PayrollQuickSurchargeState> {
  const sections: Record<PayrollQuickSurchargeKind, string> = {
    night: '§ 116',
    weekend: '§ 118',
    holiday: '§ 115',
    difficult_environment: '§ 117',
  }
  const kinds: PayrollQuickSurchargeKind[] = [
    'night', 'weekend', 'holiday', 'difficult_environment',
  ]
  return Object.fromEntries(kinds.map(kind => [kind, {
    kind,
    label: kind,
    section: sections[kind],
    component_code: `PRIPLATEK_${kind.toUpperCase()}`,
    basis: kind === 'difficult_environment' ? 'minimum_wage_hourly' : 'average_earning',
    basis_hourly_minor: 20_000,
    average_hourly_minor: 20_000,
    average_snapshot_id: 41,
    average_snapshot_version: 1,
    rate_basis_points: kind === 'holiday' ? 10_000 : 1_000,
    rate_is_agreed: false,
    requires_factors: kind === 'difficult_environment',
    default_factors: null,
    hours_milli: null,
    factors: null,
    amount_minor: 0,
    managed_amount_minor: 0,
    row_version: null,
    status: null,
    managed_elsewhere: false,
    from_attendance: false,
    conflict: false,
    available: true,
    entry_available: true,
    clear_only: false,
    unavailable_reason: null,
    ...overrides[kind],
  }])) as Record<PayrollQuickSurchargeKind, PayrollQuickSurchargeState>
}

function row(overrides: Partial<PayrollQuickInputRow> = {}): PayrollQuickInputRow {
  return {
    employee_id: 5,
    employment_id: 12,
    employment_row_version: 1,
    full_name: 'Alfa Aktivní',
    birth_number_masked: null,
    employment_code: 'SYNTH-HPP',
    relation_type: 'employment',
    effective_status: 'active',
    suspended_in_month: false,
    base_amount_minor: 4_500_000,
    base_managed_elsewhere: false,
    base_conflict: false,
    partial_month: false,
    base_requires_entry: false,
    overtime_mode: 'amount',
    overtime_hours_milli: null,
    overtime_amount_minor: 0,
    overtime_hourly_rate_minor: null,
    overtime_average_snapshot_id: null,
    overtime_average_snapshot_version: null,
    overtime_hours_available: true,
    overtime_hours_relation_supported: true,
    overtime_managed_elsewhere: false,
    overtime_conflict: false,
    bonus_amount_minor: 0,
    bonus_managed_elsewhere: false,
    bonus_conflict: false,
    other_amount_minor: 0,
    non_monetary_amount_minor: 0,
    excluded_from_gross_amount_minor: 0,
    gross_preview_minor: 4_500_000,
    inputs: { base: null, overtime: null, bonus: null },
    surcharges: surchargeStates(),
    surcharge_amount_minor: 0,
    blockers: [],
    ...overrides,
  }
}

/** Odkaz na uložený mzdový vstup — karta z něj čte jen stav. */
function inputRef(status: PayrollInputStatus): PayrollQuickInputRef {
  return {
    id: 1,
    amount_minor: 4_500_000,
    quantity_milliunits: null,
    source_kind: 'manual',
    status,
    row_version: 1,
    source_snapshot: null,
  }
}

function cardMonth(
  items: PayrollQuickInputRow[],
  overrides: Partial<PayrollEmployeeCardMonth> = {},
): PayrollEmployeeCardMonth {
  return {
    period: '2026-08',
    items: items.map(item => ({ ...item, absences: [] })),
    total: items.length,
    company_headcount: items.length,
    summary: {
      people: new Set(items.map(item => item.employee_id)).size,
      gross_preview_minor: items.reduce((sum, item) => sum + item.gross_preview_minor, 0),
      away: 0,
      attention: 0,
    },
    ...overrides,
  }
}

function mountCards(period = '2026-08') {
  return mount(PayrollEmployeeCards, {
    props: { period },
    global: {
      stubs: {
        RouterLink: {
          props: ['to'],
          template: '<a :data-to="JSON.stringify(to)"><slot /></a>',
        },
      },
    },
  })
}

describe('PayrollEmployeeCards', () => {
  it('přeloží hodinové blokace a neznámou blokaci popíše neutrálně', async () => {
    m.employeeCards.mockResolvedValue(cardMonth([row({ blockers: [
      'base_conflict', 'hourly_time_missing', 'hourly_minimum_time_missing', 'unknown_blocker',
    ] })]))
    const wrapper = mountCards()
    await flushPromises()

    expect(wrapper.text()).toContain('payroll.quick_inputs.blockers.base_conflict')
    expect(wrapper.text()).toContain('payroll.hourly_preview.blockers.hourly_time_missing')
    expect(wrapper.text()).toContain('payroll.hourly_preview.blockers.hourly_minimum_time_missing')
    expect(wrapper.text()).toContain('payroll.quick_inputs.blocker_unknown')
    expect(wrapper.text()).not.toContain('payroll.quick_inputs.blockers.hourly_')
    expect(wrapper.text()).not.toContain('unknown_blocker')
    wrapper.unmount()
  })

  beforeEach(() => {
    vi.clearAllMocks()
    m.canWrite.mockReturnValue(false)
    m.employeeCards.mockResolvedValue(cardMonth([row()]))
  })

  it('u 501 vztahů vykreslí nejvýš stránku 25 a použije celofiremní souhrn', async () => {
    const page = Array.from({ length: 25 }, (_, index) => row({
      employee_id: index + 1,
      employment_id: index + 1,
      full_name: `Zaměstnanec ${String(index + 1).padStart(3, '0')}`,
    }))
    m.employeeCards.mockResolvedValue(cardMonth(page, {
      total: 501,
      company_headcount: 501,
      summary: {
        people: 501,
        gross_preview_minor: 2_254_500_000,
        away: 17,
        attention: 9,
      },
    }))

    const wrapper = mountCards()
    await flushPromises()

    expect(wrapper.findAll('[data-test^="employee-card-"]')).toHaveLength(25)
    expect(wrapper.get('[data-test="employee-count"]').text()).toBe('501')
    expect(wrapper.text()).toContain('1 / 21')
    expect(m.employeeCards).toHaveBeenCalledWith(
      '2026-08',
      { limit: 25, offset: 0 },
      { search: '', status: 'active' },
    )

    const next = wrapper.findAll('button').find(button => button.text().includes('common.next'))
    expect(next).toBeDefined()
    await next!.trigger('click')
    await flushPromises()
    expect(m.employeeCards).toHaveBeenLastCalledWith(
      '2026-08',
      { limit: 25, offset: 25 },
      { search: '', status: 'active' },
    )
  })

  it('shows name, employment type, status and pay on one scannable card', async () => {
    const wrapper = mountCards()
    await flushPromises()

    const card = wrapper.get('[data-test="employee-card-12"]')
    expect(card.text()).toContain('Alfa Aktivní')
    expect(card.text()).toContain('payroll.people.relations.employment')
    expect(card.text()).toContain('SYNTH-HPP')
    expect(card.text()).toContain('payroll.people.employment_status.active')
    expect(wrapper.get('[data-test="employee-gross-12"]').text()).toContain('45')
  })

  it('žádá jen serverovou stránku 25 karet, ne celý měsíc ani osobní volání', async () => {
    mountCards('2026-02')
    await flushPromises()

    expect(m.employeeCards).toHaveBeenCalledTimes(1)
    expect(m.employeeCards).toHaveBeenCalledWith(
      '2026-02',
      { limit: 25, offset: 0 },
      { search: '', status: 'active' },
    )
  })

  it('links the quick actions to the existing absence flow with the person preselected', async () => {
    const wrapper = mountCards()
    await flushPromises()

    expect(wrapper.get('[data-test="employee-vacation-12"]').attributes('data-to'))
      .toBe('{"name":"payroll-absences","query":{"employment":"12","period":"2026-08","type":"vacation"}}')
    expect(wrapper.get('[data-test="employee-absence-12"]').attributes('data-to'))
      .toBe('{"name":"payroll-absences","query":{"employment":"12","period":"2026-08"}}')
    expect(wrapper.get('[data-test="employee-detail-12"]').attributes('data-to'))
      .toBe('{"name":"payroll-people","query":{"person":"5"}}')
  })

  it('marks who is away this month from approved and requested absences', async () => {
    m.employeeCards.mockResolvedValue(cardMonth([row()], {
      items: [{
        ...row(),
        absences: [
          { id: 1, employment_id: 12, absence_type: 'vacation', date_from: '2026-08-05', date_to: '2026-08-09', status: 'approved' },
        ],
      }],
      summary: { people: 1, gross_preview_minor: 4_500_000, away: 1, attention: 0 },
    }))
    const wrapper = mountCards()
    await flushPromises()

    const card = wrapper.get('[data-test="employee-card-12"]')
    expect(card.text()).toContain('payroll_absence.types.vacation 5. 8. – 9. 8.')
    expect(card.text()).not.toContain('payroll_absence.types.dpn')
  })

  it('filters to people who need attention and renders their blockers', async () => {
    const attention = row({
          employee_id: 6,
          employment_id: 13,
          full_name: 'Beta Rozpracovaná',
          employment_code: 'SYNTH-DPC',
          base_requires_entry: true,
          blockers: ['partial_month_base_required'],
        })
    m.employeeCards
      .mockResolvedValueOnce(cardMonth([row(), attention], {
        summary: { people: 2, gross_preview_minor: 9_000_000, away: 0, attention: 1 },
      }))
      .mockResolvedValueOnce(cardMonth([attention], {
        summary: { people: 2, gross_preview_minor: 9_000_000, away: 0, attention: 1 },
      }))
    const wrapper = mountCards()
    await flushPromises()

    expect(wrapper.get('[data-test="employee-card-13"]').text())
      .toContain('payroll.quick_inputs.blockers.partial_month_base_required')
    expect(wrapper.get('[data-test="employee-gross-13"]').text())
      .toBe('payroll.employee_cards.base_missing')

    await wrapper.get('[data-test="employee-filter-attention"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="employee-card-13"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="employee-card-12"]').exists()).toBe(false)
    expect(m.employeeCards).toHaveBeenLastCalledWith(
      '2026-08',
      { limit: 25, offset: 0 },
      { search: '', status: 'attention' },
    )
  })

  it('hledá jméno a kód na serveru, ne jen v aktuální stránce', async () => {
    vi.useFakeTimers()
    m.employeeCards.mockResolvedValue(cardMonth([row()]))
    const wrapper = mountCards()
    await flushPromises()

    await wrapper.get('[data-test="employee-search"]').setValue('dpc')
    await vi.advanceTimersByTimeAsync(250)
    await flushPromises()
    expect(m.employeeCards).toHaveBeenLastCalledWith(
      '2026-08',
      { limit: 25, offset: 0 },
      { search: 'dpc', status: 'active' },
    )
    vi.useRealTimers()
  })

  /**
   * Přehled tvrdil „Zatím žádný zaměstnanec" i firmě, která zaměstnance má —
   * jen jim vztah nikdo nezahájil nebo už skončil. Prázdný stav proto musí
   * rozlišit „nikoho nemáte" od „nikdo tenhle měsíc neběží".
   */
  it('rozliší firmu bez lidí od firmy, které nikdo v tomhle měsíci neběží', async () => {
    m.employeeCards.mockResolvedValue(cardMonth([], { company_headcount: 0 }))
    const nobody = mountCards()
    await flushPromises()
    expect(nobody.get('[data-test="employee-cards-empty"]').text())
      .toContain('payroll.employee_cards.empty_title')

    m.employeeCards.mockResolvedValue(cardMonth([], { company_headcount: 1 }))
    const idle = mountCards()
    await flushPromises()
    const text = idle.get('[data-test="employee-cards-empty"]').text()
    expect(text).toContain('payroll.employee_cards.none_active_title')
    expect(text).not.toContain('payroll.employee_cards.empty_title')
  })

  it('explains the failure instead of showing an empty list', async () => {
    m.employeeCards.mockRejectedValue(new Error('500'))
    const wrapper = mountCards()
    await flushPromises()

    expect(wrapper.get('[data-test="employee-cards-failed"]').text())
      .toContain('payroll.employee_cards.load_failed')
  })

  /**
   * Věta „nepodařilo se načíst" bez tlačítka je slepá ulička — jediná cesta
   * ven byla obnovit celou stránku.
   */
  it('z nenačtených karet vede cesta ven, ne jen hláška', async () => {
    m.employeeCards.mockRejectedValue(new Error('500'))
    const wrapper = mountCards()
    await flushPromises()

    m.employeeCards.mockResolvedValue(cardMonth([row({ employment_id: 1 })]))
    await wrapper.get('[data-test="employee-cards-retry"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-test="employee-cards-failed"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="employee-card-1"]').exists()).toBe(true)
  })

  /**
   * Prázdný VÝSLEDEK není prázdná agenda: lidé tu jsou, jen je schoval filtr.
   * Bez tlačítka „zrušit filtr" se z něj nedalo vrátit jinak než ručním
   * mazáním hledaného výrazu a klikáním zpět na výchozí filtr.
   */
  it('prázdný výsledek filtru nabídne filtr zrušit', async () => {
    m.employeeCards.mockResolvedValue(cardMonth([], { total: 0, summary: { people: 3, gross_preview_minor: 0, away: 0, attention: 0 } }))
    const wrapper = mountCards()
    await flushPromises()

    // Výchozí filtr nic neschovává — nabízet jeho zrušení by mátlo.
    expect(wrapper.find('[data-test="employee-cards-clear-filters"]').exists()).toBe(false)

    await wrapper.get('[data-test="employee-filter-away"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="employee-cards-clear-filters"]').exists()).toBe(true)

    m.employeeCards.mockResolvedValue(cardMonth([row({ employment_id: 1 })]))
    await wrapper.get('[data-test="employee-cards-clear-filters"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-test="employee-card-1"]').exists()).toBe(true)
  })

  it('o konceptu i o prázdném měsíci mlčí — štítek stavu by byl jen šum', async () => {
    m.employeeCards.mockResolvedValue(cardMonth([
      row({ employment_id: 1, inputs: { base: null, overtime: null, bonus: null } }),
      row({
        employment_id: 2,
        inputs: { base: inputRef('draft'), overtime: null, bonus: null },
      }),
    ]))

    const wrapper = mountCards()
    await flushPromises()

    expect(wrapper.find('[data-test="employee-base-state-1"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="employee-base-state-2"]').exists()).toBe(false)
  })

  it('schválená částka není zamčená pro toho, kdo ji schvalovat smí', async () => {
    m.canWrite.mockImplementation(((permission: string) => permission === 'payroll.approve') as never)
    m.employeeCards.mockResolvedValue(cardMonth([
      row({ employment_id: 12, inputs: { base: inputRef('approved'), overtime: null, bonus: null } }),
    ]))

    const wrapper = mountCards()
    await flushPromises()

    const badge = wrapper.get('[data-test="employee-base-state-12"]')
    expect(badge.text()).toBe('payroll.employee_cards.base_state.approved_open')
    expect(badge.classes()).toEqual(expect.arrayContaining(['bg-success-50']))
  })

  it('bez práva schvalovat je táž částka označená jako uzavřená', async () => {
    m.employeeCards.mockResolvedValue(cardMonth([
      row({ employment_id: 12, inputs: { base: inputRef('approved'), overtime: null, bonus: null } }),
    ]))

    const wrapper = mountCards()
    await flushPromises()

    expect(wrapper.get('[data-test="employee-base-state-12"]').text())
      .toBe('payroll.employee_cards.base_state.approved_closed')
  })

  it('vstup pohlcený mzdovým během je zamčený i pro schvalovatele', async () => {
    m.canWrite.mockReturnValue(true)
    m.employeeCards.mockResolvedValue(cardMonth([
      row({ employment_id: 12, inputs: { base: inputRef('locked'), overtime: null, bonus: null } }),
    ]))

    const wrapper = mountCards()
    await flushPromises()

    const badge = wrapper.get('[data-test="employee-base-state-12"]')
    expect(badge.text()).toBe('payroll.employee_cards.base_state.locked')
    expect(badge.classes()).toEqual(expect.arrayContaining(['bg-neutral-100']))
  })

})
