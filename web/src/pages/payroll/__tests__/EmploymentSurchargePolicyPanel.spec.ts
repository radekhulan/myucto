import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import {
  payrollApi,
  type PayrollEmploymentSurchargePolicies,
  type PayrollEmploymentSurchargePolicy,
} from '@/api/payroll'

vi.mock('@/api/payroll', () => ({
  payrollApi: {
    employmentSurchargePolicies: vi.fn(),
    createEmploymentSurchargePolicy: vi.fn(),
    updateEmploymentSurchargePolicy: vi.fn(),
    closeEmploymentSurchargePolicy: vi.fn(),
    moveEmploymentSurchargePolicyStart: vi.fn(),
  },
}))

const toastMocks = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))

vi.mock('@/composables/useToast', () => ({
  useToast: () => toastMocks,
}))

// Identita místo překladu: test kontroluje chování, ne texty. Původní modul se
// musí rozprostřít, jinak by se rozbily komponenty tahající skutečné createI18n.
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ locale: { value: 'cs' },
    t: (key: string, params?: Record<string, unknown>) =>
      params ? `${key}:${JSON.stringify(params)}` : key,
  }),
}))

import EmploymentSurchargePolicyPanel from '@/pages/payroll/EmploymentSurchargePolicyPanel.vue'

function kinds(): PayrollEmploymentSurchargePolicies['kinds'] {
  return [
    {
      kind: 'overtime',
      section: '§ 114',
      label: 'Přesčas',
      component_code: 'SUR_OT',
      basis: 'average_earning',
      statutory_rate_basis_points: 2500,
      allows_lower_agreed_rate: false,
      allows_compensatory_time_off: true,
      allows_quick_manual_entry: false,
    },
    {
      kind: 'holiday',
      section: '§ 115',
      label: 'Svátek',
      component_code: 'SUR_HOL',
      basis: 'average_earning',
      statutory_rate_basis_points: 10000,
      allows_lower_agreed_rate: false,
      allows_compensatory_time_off: true,
      allows_quick_manual_entry: true,
    },
    {
      kind: 'night',
      section: '§ 116',
      label: 'Noční práce',
      component_code: 'SUR_NIGHT',
      basis: 'average_earning',
      statutory_rate_basis_points: 1000,
      allows_lower_agreed_rate: true,
      allows_compensatory_time_off: false,
      allows_quick_manual_entry: true,
    },
    {
      kind: 'weekend',
      section: '§ 118',
      label: 'Sobota a neděle',
      component_code: 'SUR_WKND',
      basis: 'average_earning',
      statutory_rate_basis_points: 1000,
      allows_lower_agreed_rate: true,
      allows_compensatory_time_off: false,
      allows_quick_manual_entry: true,
    },
    {
      kind: 'difficult_environment',
      section: '§ 117',
      label: 'Ztížené prostředí',
      component_code: 'SUR_DIFF',
      basis: 'minimum_wage_hourly',
      statutory_rate_basis_points: 1000,
      allows_lower_agreed_rate: false,
      allows_compensatory_time_off: false,
      allows_quick_manual_entry: true,
    },
  ]
}

function response(
  policies: PayrollEmploymentSurchargePolicy[] = [],
): PayrollEmploymentSurchargePolicies {
  return {
    policies,
    statutory_default: {
      overtime_mode: 'surcharge',
      holiday_mode: 'compensatory_time_off',
      difficult_environment_factors: null,
    },
    kinds: kinds(),
    ruleset_id: 'cz-payroll-2026-synthetic',
  }
}

function policy(): PayrollEmploymentSurchargePolicy {
  return {
    id: 5,
    employment_id: 10,
    valid_from: '2026-01-01',
    valid_to: null,
    overtime_mode: 'surcharge',
    holiday_mode: 'surcharge',
    difficult_environment_factors: 2,
    overtime_rate_bp: 3000,
    holiday_rate_bp: 10000,
    night_rate_bp: null,
    weekend_rate_bp: null,
    difficult_environment_rate_bp: null,
    // Sjednání procentem — pevná částka za hodinu (migrace 1845) je prázdná.
    overtime_fixed_hourly_minor: null,
    holiday_fixed_hourly_minor: null,
    night_fixed_hourly_minor: null,
    weekend_fixed_hourly_minor: null,
    difficult_environment_fixed_hourly_minor: null,
    agreement_reference: 'KS čl. 12',
    note: null,
    row_version: 1,
  }
}

async function mountPanel(canWrite = true) {
  const wrapper = mount(EmploymentSurchargePolicyPanel, {
    props: { employmentId: 10, canWrite },
  })
  await flushPromises()
  return wrapper
}

beforeEach(() => {
  vi.clearAllMocks()
  vi.mocked(payrollApi.employmentSurchargePolicies).mockResolvedValue(response())
  vi.mocked(payrollApi.createEmploymentSurchargePolicy).mockResolvedValue(policy())
  vi.mocked(payrollApi.updateEmploymentSurchargePolicy)
    .mockResolvedValue({ ...policy(), row_version: 2 })
  vi.mocked(payrollApi.closeEmploymentSurchargePolicy)
    .mockResolvedValue({ ...policy(), valid_to: '2026-06-30', row_version: 3 })
})

describe('EmploymentSurchargePolicyPanel', () => {
  it('ukáže zákonný výchozí stav, když zásada neexistuje — u svátku náhradní volno', async () => {
    const wrapper = await mountPanel()

    expect(wrapper.find('[data-test="surcharge-policy-empty"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="surcharge-policy-current"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="surcharge-policy-statutory-holiday"]').text())
      .toBe('payroll.people.surcharge_policy.modes.compensatory_time_off')
    expect(wrapper.find('[data-test="surcharge-policy-statutory-overtime"]').text())
      .toBe('payroll.people.surcharge_policy.modes.surcharge')
  })

  it('u svátku nenabízí režim „zahrnuto ve mzdě“', async () => {
    const wrapper = await mountPanel()
    await wrapper.find('[data-test="surcharge-policy-add"]').trigger('click')

    const holidayOptions = wrapper.find('[data-test="surcharge-policy-holiday-mode"]')
      .findAll('option')
      .map(option => option.attributes('value'))
    expect(holidayOptions).toEqual(['compensatory_time_off', 'surcharge'])

    const overtimeOptions = wrapper.find('[data-test="surcharge-policy-overtime-mode"]')
      .findAll('option')
      .map(option => option.attributes('value'))
    expect(overtimeOptions).toContain('included_in_wage')
  })

  it('posílá sazby převedené z procent na bázové body', async () => {
    const wrapper = await mountPanel()
    await wrapper.find('[data-test="surcharge-policy-add"]').trigger('click')

    await wrapper.find('[data-test="surcharge-policy-valid-from"]').setValue('2026-03-01')
    await wrapper.find('[data-test="surcharge-policy-rate-overtime"]').setValue('30')
    await wrapper.find('[data-test="surcharge-policy-rate-night"]').setValue('12.5')
    await wrapper.find('[data-test="surcharge-policy-factors"]').setValue('3')
    await wrapper.find('[data-test="surcharge-policy-holiday-mode"]').setValue('surcharge')
    await wrapper.find('[data-test="surcharge-policy-form"]').trigger('submit')
    await flushPromises()

    expect(payrollApi.createEmploymentSurchargePolicy).toHaveBeenCalledWith(10, expect.objectContaining({
      valid_from: '2026-03-01',
      overtime_mode: 'surcharge',
      holiday_mode: 'surcharge',
      difficult_environment_factors: 3,
      overtime_rate_bp: 3000,
      night_rate_bp: 1250,
      holiday_rate_bp: null,
      weekend_rate_bp: null,
      difficult_environment_rate_bp: null,
    }))
    expect(toastMocks.success).toHaveBeenCalled()
  })

  it('upozorní na podlezení kogentní podlahy, ale zápis nechá rozhodnout server', async () => {
    vi.mocked(payrollApi.createEmploymentSurchargePolicy).mockRejectedValue({
      isAxiosError: true,
      response: {
        status: 422,
        data: {
          error: {
            code: 'validation_failed',
            message: 'Sjednaná sazba příplatku § 115 nesmí být nižší než zákonné minimum 1.',
          },
        },
      },
    })

    const wrapper = await mountPanel()
    await wrapper.find('[data-test="surcharge-policy-add"]').trigger('click')
    await wrapper.find('[data-test="surcharge-policy-rate-holiday"]').setValue('50')

    // Klient varuje hned, ale tlačítko Uložit neblokuje — autorita je server.
    const warning = wrapper.find('[data-test="surcharge-policy-below-statutory"]')
    expect(warning.exists()).toBe(true)
    expect(warning.text()).toContain('payroll.people.surcharge_policy.kinds.holiday')
    expect(
      wrapper.find('[data-test="surcharge-policy-save"]').attributes('disabled'),
    ).toBeUndefined()

    await wrapper.find('[data-test="surcharge-policy-form"]').trigger('submit')
    await flushPromises()

    expect(payrollApi.createEmploymentSurchargePolicy).toHaveBeenCalled()
    expect(wrapper.find('[data-test="surcharge-policy-error"]').text())
      .toContain('nesmí být nižší než zákonné minimum')
  })

  it('vypíše platnou zásadu i zákonný výchozí stav vedle sebe', async () => {
    vi.mocked(payrollApi.employmentSurchargePolicies).mockResolvedValue(response([policy()]))

    const wrapper = await mountPanel()

    expect(wrapper.find('[data-test="surcharge-policy-current"]').text()).toContain('01. 01. 2026')
    expect(wrapper.find('[data-test="surcharge-policy-statutory"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="surcharge-policy-empty"]').exists()).toBe(false)
  })

  /*
   * Hranice mezi opravou a přepisem historie. Panel dosud uměl jen zakládat,
   * takže překlep v sazbě se „opravoval" novou verzí od dalšího dne a v historii
   * po sobě nechal den se sazbou, kterou nikdo nesjednal.
   */
  it('opraví otevřenou verzi s optimistickým zámkem a účinnost nechá být', async () => {
    vi.mocked(payrollApi.employmentSurchargePolicies).mockResolvedValue(response([policy()]))
    const wrapper = await mountPanel()

    await wrapper.find('[data-test="surcharge-policy-edit"]').trigger('click')
    const validFrom = wrapper.get('[data-test="surcharge-policy-valid-from"]')
    expect((validFrom.element as HTMLInputElement).value).toBe('01. 01. 2026')

    await wrapper.find('[data-test="surcharge-policy-rate-overtime"]').setValue('35')
    await wrapper.find('[data-test="surcharge-policy-form"]').trigger('submit')
    await flushPromises()

    expect(payrollApi.updateEmploymentSurchargePolicy).toHaveBeenCalledWith(
      10,
      5,
      expect.objectContaining({ overtime_rate_bp: 3500, row_version: 1 }),
    )
    // Účinnost se opravou neposílá — je to hranice proti předchozí verzi.
    expect(vi.mocked(payrollApi.updateEmploymentSurchargePolicy).mock.calls[0][2])
      .not.toHaveProperty('valid_from')
    expect(payrollApi.createEmploymentSurchargePolicy).not.toHaveBeenCalled()
    expect(payrollApi.closeEmploymentSurchargePolicy).not.toHaveBeenCalled()
    expect(payrollApi.moveEmploymentSurchargePolicyStart).not.toHaveBeenCalled()
  })

  it('posunutý začátek otevřené verze pošle zvlášť a opravu s verzí z odpovědi', async () => {
    vi.mocked(payrollApi.employmentSurchargePolicies).mockResolvedValue(response([{ ...policy(), valid_from: '2026-04-01' }]))
    vi.mocked(payrollApi.moveEmploymentSurchargePolicyStart)
      .mockResolvedValue({ ...policy(), valid_from: '2026-04-15', row_version: 2 })
    const wrapper = await mountPanel()

    await wrapper.find('[data-test="surcharge-policy-edit"]').trigger('click')
    await wrapper.find('[data-test="surcharge-policy-valid-from"]').setValue('2026-04-15')
    await wrapper.find('[data-test="surcharge-policy-form"]').trigger('submit')
    await flushPromises()

    expect(payrollApi.moveEmploymentSurchargePolicyStart).toHaveBeenCalledWith(10, 5, { valid_from: '2026-04-15', row_version: 1 })
    expect(payrollApi.updateEmploymentSurchargePolicy).toHaveBeenCalledWith(10, 5, expect.objectContaining({ row_version: 2 }))
  })

  it('u starší verze posune začátek a chybu serveru ukáže u ní', async () => {
    const older = { ...policy(), id: 4, valid_from: '2026-01-01', valid_to: '2026-03-31', row_version: 3 }
    const current = { ...policy(), valid_from: '2026-04-01' }
    vi.mocked(payrollApi.employmentSurchargePolicies).mockResolvedValue(response([current, older]))
    vi.mocked(payrollApi.moveEmploymentSurchargePolicyStart).mockRejectedValueOnce({
      isAxiosError: true,
      response: { status: 409, data: { error: { code: 'surcharge_policy_history_locked', message: 'Mzdový běh za 02/2026 už podle ní počítal.' } } },
    })
    const wrapper = await mountPanel()

    await wrapper.get('[data-test="surcharge-policy-move-4"]').trigger('click')
    await wrapper.get('[data-test="surcharge-policy-move-date"]').setValue('2026-02-01')
    await wrapper.get('[data-test="surcharge-policy-move-save"]').trigger('click')
    await flushPromises()

    expect(payrollApi.moveEmploymentSurchargePolicyStart).toHaveBeenCalledWith(10, 4, { valid_from: '2026-02-01', row_version: 3 })
    expect(wrapper.get('[data-test="surcharge-policy-move-error"]').text()).toContain('02/2026')

    vi.mocked(payrollApi.moveEmploymentSurchargePolicyStart).mockResolvedValueOnce({ ...older, valid_from: '2026-02-15' })
    await wrapper.get('[data-test="surcharge-policy-move-date"]').setValue('2026-02-15')
    await wrapper.get('[data-test="surcharge-policy-move-save"]').trigger('click')
    await flushPromises()

    expect(toastMocks.success).toHaveBeenCalledWith('payroll.people.surcharge_policy.start_moved')
    expect(wrapper.find('[data-test="surcharge-policy-move-form-4"]').exists()).toBe(false)
  })

  it('ukončí platnost jedním Uložit a použije verzi z odpovědi opravy', async () => {
    vi.mocked(payrollApi.employmentSurchargePolicies).mockResolvedValue(response([policy()]))
    const wrapper = await mountPanel()

    await wrapper.find('[data-test="surcharge-policy-edit"]').trigger('click')
    await wrapper.find('[data-test="surcharge-policy-valid-to"]').setValue('2026-06-30')
    await wrapper.find('[data-test="surcharge-policy-form"]').trigger('submit')
    await flushPromises()

    expect(payrollApi.closeEmploymentSurchargePolicy).toHaveBeenCalledWith(10, 5, {
      valid_to: '2026-06-30',
      row_version: 2,
    })
  })

  it('konec platnosti před začátkem zablokuje ještě před odesláním', async () => {
    vi.mocked(payrollApi.employmentSurchargePolicies).mockResolvedValue(response([policy()]))
    const wrapper = await mountPanel()

    await wrapper.find('[data-test="surcharge-policy-edit"]').trigger('click')
    await wrapper.find('[data-test="surcharge-policy-valid-to"]').setValue('2025-12-31')

    const save = wrapper.get('[data-test="surcharge-policy-save"]')
    expect(save.attributes('disabled')).toBeDefined()
    expect(save.attributes('title')).toContain('payroll.people.surcharge_policy.valid_to_invalid')
    await wrapper.find('[data-test="surcharge-policy-form"]').trigger('submit')
    await flushPromises()
    expect(payrollApi.updateEmploymentSurchargePolicy).not.toHaveBeenCalled()
  })

  it('bez otevřené verze opravu vůbec nenabídne a řekne proč', async () => {
    vi.mocked(payrollApi.employmentSurchargePolicies)
      .mockResolvedValue(response([{ ...policy(), valid_to: '2026-05-31' }]))
    const wrapper = await mountPanel()

    const edit = wrapper.get('[data-test="surcharge-policy-edit"]')
    expect(edit.attributes('disabled')).toBeDefined()
    expect(edit.attributes('title'))
      .toContain('payroll.people.surcharge_policy.edit_blocked_no_open')
  })

  it('odmítnutí kvůli historii i konflikt verze vysvětlí a přenačte stav', async () => {
    vi.mocked(payrollApi.employmentSurchargePolicies).mockResolvedValue(response([policy()]))
    vi.mocked(payrollApi.updateEmploymentSurchargePolicy).mockRejectedValue({
      isAxiosError: true,
      response: {
        status: 409,
        data: { error: { code: 'surcharge_policy_history_locked', message: 'nelze' } },
      },
    })
    const wrapper = await mountPanel()

    await wrapper.find('[data-test="surcharge-policy-edit"]').trigger('click')
    await wrapper.find('[data-test="surcharge-policy-form"]').trigger('submit')
    await flushPromises()

    expect(wrapper.find('[data-test="surcharge-policy-error"]').text())
      .toContain('payroll.people.surcharge_policy.history_locked_error')
    expect(payrollApi.employmentSurchargePolicies).toHaveBeenCalledTimes(2)
  })

  it('sjednaná odměna za pohotovost jde v bázových bodech, pod 10 % se neuloží', async () => {
    vi.mocked(payrollApi.employmentSurchargePolicies).mockResolvedValue({
      ...response(),
      standby: { section: '§ 140', component_code: 'ODMENA_POHOTOVOST', statutory_rate_basis_points: 1000 },
    })
    const wrapper = await mountPanel()
    await wrapper.find('[data-test="surcharge-policy-add"]').trigger('click')

    await wrapper.find('[data-test="surcharge-policy-standby-rate"]').setValue('5')
    const save = wrapper.get('[data-test="surcharge-policy-save"]')
    expect(save.attributes('disabled')).toBeDefined()
    expect(save.attributes('title')).toContain('payroll.people.surcharge_policy.standby.invalid')
    await wrapper.find('[data-test="surcharge-policy-form"]').trigger('submit')
    await flushPromises()
    expect(payrollApi.createEmploymentSurchargePolicy).not.toHaveBeenCalled()
    expect(wrapper.find('[data-test="surcharge-policy-standby-invalid"]').exists()).toBe(true)

    await wrapper.find('[data-test="surcharge-policy-standby-rate"]').setValue('15')
    await wrapper.find('[data-test="surcharge-policy-form"]').trigger('submit')
    await flushPromises()
    expect(payrollApi.createEmploymentSurchargePolicy).toHaveBeenCalledWith(10, expect.objectContaining({
      standby_rate_bp: 1500,
    }))
  })

  it('prázdná odměna za pohotovost znamená zákonné minimum a posílá se jako null', async () => {
    const wrapper = await mountPanel()
    await wrapper.find('[data-test="surcharge-policy-add"]').trigger('click')
    await wrapper.find('[data-test="surcharge-policy-form"]').trigger('submit')
    await flushPromises()
    expect(payrollApi.createEmploymentSurchargePolicy).toHaveBeenCalledWith(10, expect.objectContaining({
      standby_rate_bp: null,
    }))
  })

  it('bez práva zápisu je přidání zašedlé a důvod je vidět', async () => {
    const wrapper = await mountPanel(false)

    expect(wrapper.find('[data-test="surcharge-policy-add"]').attributes('disabled')).toBeDefined()
    expect(wrapper.text()).toContain('payroll.people.surcharge_policy.no_permission')
  })
})
