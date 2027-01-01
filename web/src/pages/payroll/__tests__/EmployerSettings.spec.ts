import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type {
  PayrollAccountOption,
  PayrollEmployerAccounts,
  PayrollEmployerSettings,
} from '@/api/payroll'

const m = vi.hoisted(() => ({
  employerSettings: vi.fn(),
  saveEmployerSettings: vi.fn(),
  officeRegistrations: vi.fn(),
  createOfficeRegistration: vi.fn(),
  accountOptions: vi.fn(),
  institutionAccounts: vi.fn(),
  createInstitutionAccount: vi.fn(),
  updateInstitutionAccount: vi.fn(),
  employerPolicies: vi.fn(),
  payrollSetupCheck: vi.fn(),
  createEmployerPolicy: vi.fn(),
  updateEmployerPolicy: vi.fn(),
  regzelProfile: vi.fn(),
  saveRegzelProfile: vi.fn(),
  jmhzEmployerAnnualEvidence: vi.fn(),
  saveJmhzEmployerAnnualEvidence: vi.fn(),
  toastSuccess: vi.fn(),
  toastError: vi.fn(),
  routeQuery: {} as Record<string, string>,
}))

vi.mock('vue-router', () => ({
  useRoute: () => ({ query: m.routeQuery, hash: '' }),
}))

vi.mock('@/api/payroll', () => ({
  payrollApi: {
    employerSettings: m.employerSettings,
    saveEmployerSettings: m.saveEmployerSettings,
    officeRegistrations: m.officeRegistrations,
    createOfficeRegistration: m.createOfficeRegistration,
    accountOptions: m.accountOptions,
    institutionAccounts: m.institutionAccounts,
    createInstitutionAccount: m.createInstitutionAccount,
    updateInstitutionAccount: m.updateInstitutionAccount,
    employerPolicies: m.employerPolicies,
    payrollSetupCheck: m.payrollSetupCheck,
    createEmployerPolicy: m.createEmployerPolicy,
    updateEmployerPolicy: m.updateEmployerPolicy,
    regzelProfile: m.regzelProfile,
    saveRegzelProfile: m.saveRegzelProfile,
    jmhzEmployerAnnualEvidence: m.jmhzEmployerAnnualEvidence,
    saveJmhzEmployerAnnualEvidence: m.saveJmhzEmployerAnnualEvidence,
  },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ canWrite: () => true }),
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: m.toastSuccess, error: m.toastError }),
}))

// `useTablePrefs` táhne @/i18n, které volá skutečné `createI18n` — továrna
// proto musí původní modul rozprostřít, ne nahradit.
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({
    t: (key: string, params?: Record<string, unknown>) =>
      params ? `${key}:${JSON.stringify(params)}` : key,
    locale: { value: 'cs-CZ' },
  }),
}))

// `useTablePrefs` jde přes Pinii a API; v testu stačí prázdné výchozí předvolby.
vi.mock('@/composables/useUserPrefs', async () => {
  const { computed } = await import('vue')
  return {
    ensurePrefsLoaded: () => Promise.resolve(),
    getPagePrefs: () => computed(() => ({})),
    patchPagePrefs: () => {},
  }
})

import EmployerSettings from '@/pages/payroll/EmployerSettings.vue'

const defaultAccounts: PayrollEmployerAccounts = {
  employment_gross_debit: '521',
  employment_gross_credit: '331',
  partner_gross_debit: '522',
  partner_gross_credit: '366',
  statutory_gross_debit: '523',
  statutory_gross_credit: '366',
  employer_insurance_debit: '524',
  social_insurance_credit: '336',
  health_insurance_credit: '336',
  employee_social_insurance_credit: '',
  employee_health_insurance_credit: '',
  partner_social_insurance_credit: '',
  partner_health_insurance_credit: '',
  employer_social_insurance_credit: '',
  employer_health_insurance_credit: '',
  employer_social_insurance_debit: '',
  employer_health_insurance_debit: '',
  income_tax_credit: '342',
  withholding_tax_credit: '342',
  other_deductions_credit: '379',
  enforcement_deductions_credit: '379',
  enforcement_fee_revenue_credit: '648',
  statutory_nonpartner_gross_credit: '331',
  partner_settlement_credit: '365',
  risky_savings_debit: '527',
  risky_savings_credit: '379',
  employee_receivable_debit: '335',
  non_deductible_benefit_debit: '528',
  travel_expense_debit: '512',
  accident_insurance_debit: '548',
  accident_insurance_credit: '379',
}

function chartAccount(
  account_code: string,
  account_type: PayrollAccountOption['account_type'],
  is_active = true,
  name = `Účet ${account_code}`,
): PayrollAccountOption {
  return {
    id: Number(account_code.replace(/\D/g, '')) || 1,
    account_code,
    name,
    account_type,
    is_synthetic: account_code.length === 3,
    parent_id: null,
    is_active,
  }
}

function chartAccounts(): PayrollAccountOption[] {
  return [
    ...['512', '521', '522', '523', '524', '527', '528', '548'].map(code => chartAccount(code, 'expense')),
    ...['331', '336', '342', '365', '366', '379'].map(code => chartAccount(code, 'liability')),
    // 335 je jediný AKTIVNÍ účet v sadě — přeplatek čisté mzdy je pohledávka
    // za zaměstnancem, ne závazek.
    chartAccount('335', 'asset'),
    // Výnos z paušálu plátce mzdy (§ 270 odst. 2 o. s. ř.).
    chartAccount('648', 'revenue', true, 'Ostatní provozní výnosy'),
    // Analytiky pojistného z migrace 1618. Firma je mít nemusí (pak platí
    // syntetika 336), ale výběr je musí zvládnout — proto jsou v nabídce.
    chartAccount('336.100', 'liability', true, 'Závazek vůči ČSSZ'),
    chartAccount('336.200', 'liability', true, 'Závazek vůči zdravotním pojišťovnám'),
    chartAccount('521001', 'expense', true, 'Analytická mzda'),
    chartAccount('521999', 'expense', false, 'Neaktivní mzda'),
  ]
}

function settings(accounts: PayrollEmployerAccounts = defaultAccounts): PayrollEmployerSettings {
  return {
    supplier_id: 1,
    row_version: 3,
    employer_registration_number: '12345678',
    social_security_office_code: '110',
    default_health_insurer_code: '111',
    payroll_contact_name: 'Testovací účetní',
    payroll_contact_email: 'payroll@example.test',
    payroll_contact_phone: '+420 000 000 000',
    wage_rounding: 'ceil',
    default_office_code: 'MAIN',
    accounts,
    offices: [{
      id: 1,
      code: 'MAIN',
      name: 'Hlavní účtárna',
      social_security_variable_symbol: '0012345678',
      test_social_security_variable_symbol: null,
      is_active: true,
      row_version: 1,
    }],
    created_at: '',
    updated_at: '',
  }
}

async function mountPage(value = settings()) {
  m.employerSettings.mockResolvedValue(value)
  m.accountOptions.mockResolvedValue(chartAccounts())
  m.institutionAccounts.mockResolvedValue([])
  m.employerPolicies.mockResolvedValue({ items: [], total: 0 })
  m.payrollSetupCheck.mockResolvedValue({
    ready: false,
    effective_on: '2026-08-04',
    policy_id: null,
    checks: [],
    blockers: ['effective_policy'],
  })
  m.regzelProfile.mockResolvedValue({
    profile: null,
    suggested_tax_office_workplace_code: null,
  })
  m.jmhzEmployerAnnualEvidence.mockResolvedValue({
    evidence: null,
    offices: [],
    collective_agreement_types: [],
    ownership_forms: [],
    suggestion: {
      average_headcount_hundredths: 0, employees: 0, other_relations: 0, headcount_reported: false, previous_year: null,
    },
  })
  m.saveEmployerSettings.mockResolvedValue(value)
  m.officeRegistrations.mockResolvedValue([])
  m.createOfficeRegistration.mockResolvedValue({
    id: 22,
    office_id: 1,
    effective_from: '2026-09-01',
    social_security_variable_symbol: '0012345678',
    source_reference: 'synthetic-approved-source',
    created_by: 1,
    created_at: '2026-08-27 12:00:00',
  })
  const wrapper = mount(EmployerSettings, { attachTo: document.body })
  await flushPromises()
  return wrapper
}

function csszVsError(details: Record<string, string>) {
  return {
    isAxiosError: true,
    response: {
      status: 422,
      data: {
        error: {
          code: 'payroll_office_variable_symbol_invalid',
          message: 'Variabilní symbol ČSSZ není platný.',
          reason: 'nesouhlasí kontrolní číslice',
          ...details,
        },
      },
    },
  }
}

async function openAccounting(wrapper: Awaited<ReturnType<typeof mountPage>>) {
  await wrapper.findAll('[role="tab"]')[2]!.trigger('click')
}

describe('EmployerSettings — účtová osnova', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.routeQuery = {}
    document.body.innerHTML = ''
  })

  it('v daňové evidenci uloží zaměstnavatele bez účtové osnovy i po příchodu na účetní záložku', async () => {
    m.routeQuery = { tab: 'accounting' }
    const wrapper = await mountPage({ ...settings(), posting_accounts_required: false })

    expect(m.accountOptions).not.toHaveBeenCalled()
    expect(wrapper.findAll('[role="tab"]').map(tab => tab.text())).not.toContain('payroll.employer.tabs.accounting')
    expect(wrapper.get('[role="tab"][aria-selected="true"]').text()).toBe('payroll.employer.tabs.employer')

    const save = wrapper.findAll('button').find(button => button.text() === 'common.save')
    await save!.trigger('click')
    await flushPromises()
    expect(m.saveEmployerSettings).toHaveBeenCalledOnce()
    expect(m.saveEmployerSettings.mock.calls[0][0]).not.toHaveProperty('accounts')
    expect(m.saveEmployerSettings.mock.calls[0][0]).not.toHaveProperty('posting_granularity')
    wrapper.unmount()
  })

  it('uloží VS pouze přes dialog účinné registrace, ne přes bulk nastavení', async () => {
    const wrapper = await mountPage()
    const open = wrapper.findAll('button').find(button => button.text().includes('manage_registration'))
    await open!.trigger('click')
    await flushPromises()
    const variableSymbol = document.querySelector<HTMLInputElement>('[data-registration-vs]')!
    variableSymbol.value = '0012345678'
    variableSymbol.dispatchEvent(new Event('input', { bubbles: true }))
    const source = document.querySelector<HTMLInputElement>('[data-registration-source]')!
    source.value = 'synthetic-approved-source'
    source.dispatchEvent(new Event('input', { bubbles: true }))
    await flushPromises()
    const save = Array.from(document.querySelectorAll('[role="dialog"] button'))
      .find(button => button.textContent === 'common.save') as HTMLButtonElement
    await save.click()
    await flushPromises()
    expect(m.createOfficeRegistration).toHaveBeenCalledWith(1, expect.objectContaining({
      social_security_variable_symbol: '0012345678',
      source_reference: 'synthetic-approved-source',
    }))
    // Po uložení se dialog zavře sám; dřív zůstal otevřený s prázdným formulářem.
    expect(document.querySelector('[data-registration-vs]')).toBeNull()
    wrapper.unmount()
  })

  /**
   * Zdroj registrace (odkaz na výměr) je naše poznámka do evidence, ne
   * požadavek ČSSZ — a přesto kvůli němu nešel uložit variabilní symbol
   * opsaný z papíru na stole. VS povinný zůstává: přiděluje ho ČSSZ a jde na
   * každý platební příkaz.
   */
  it('uloží registraci i bez zdroje, ale bez desetimístného VS ne', async () => {
    const wrapper = await mountPage()
    const open = wrapper.findAll('button').find(button => button.text().includes('manage_registration'))
    await open!.trigger('click')
    await flushPromises()

    const save = () => Array.from(document.querySelectorAll('[role="dialog"] button'))
      .find(button => button.textContent === 'common.save') as HTMLButtonElement

    // Neúplný VS: tlačítko zašedlé A pod polem stojí věta proč.
    const variableSymbol = document.querySelector<HTMLInputElement>('[data-registration-vs]')!
    variableSymbol.value = '12345'
    variableSymbol.dispatchEvent(new Event('input', { bubbles: true }))
    await flushPromises()
    expect(save().disabled).toBe(true)
    expect(document.querySelector('[data-registration-vs-error]')?.textContent)
      .toBe('payroll.employer.validation.registration_variable_symbol')

    variableSymbol.value = '0012345678'
    variableSymbol.dispatchEvent(new Event('input', { bubbles: true }))
    await flushPromises()
    expect(save().disabled).toBe(false)

    await save().click()
    await flushPromises()
    expect(m.createOfficeRegistration).toHaveBeenCalledWith(1, expect.objectContaining({
      social_security_variable_symbol: '0012345678',
      source_reference: '',
    }))
    wrapper.unmount()
  })

  it('otevře záložku podání podle query vedlejšího routeru', async () => {
    m.routeQuery = { tab: 'submissions' }

    const wrapper = await mountPage()

    expect(wrapper.findAll('[role="tab"]')[5]!.attributes('aria-selected')).toBe('true')
    expect(wrapper.text()).toContain('payroll.regzel.profile.title')
    wrapper.unmount()
  })

  /**
   * Průvodce prvním nastavením posílá jednotlivé kroky na konkrétní záložku.
   * Dokud `?tab=` platilo jen pro `submissions`, spadly „Platební účty
   * institucí", „Předkontace mezd" i „Mzdová politika" na úvodní záložku a
   * průvodce vypadal, že kliká pořád na totéž.
   */
  it.each([
    ['institutions', 1],
    ['accounting', 2],
    ['policies', 3],
    ['dimensions', 4],
  ])('otevře záložku %s podle query', async (tab, index) => {
    m.routeQuery = { tab }

    const wrapper = await mountPage()

    expect(wrapper.findAll('[role="tab"]')[index]!.attributes('aria-selected')).toBe('true')
    wrapper.unmount()
  })

  it('neznámou záložku z query ignoruje a zůstane na výchozí', async () => {
    m.routeQuery = { tab: 'neexistuje' }

    const wrapper = await mountPage()

    expect(wrapper.findAll('[role="tab"]')[0]!.attributes('aria-selected')).toBe('true')
    wrapper.unmount()
  })

  it('načte i neaktivní účty pro validaci a nabízí jen aktivní účet správného typu', async () => {
    const wrapper = await mountPage()
    await openAccounting(wrapper)

    expect(m.accountOptions).toHaveBeenCalledOnce()
    const picker = wrapper.findAll('[data-account-key="employment_gross_debit"]')[0]
    const input = picker.find('input[role="combobox"]')
    await input.trigger('focus')

    const optionTexts = Array.from(document.querySelectorAll<HTMLElement>('[role="option"]'))
      .map(option => option.textContent ?? '')
    expect(optionTexts.some(text => text.startsWith('521Účet 521'))).toBe(true)
    expect(optionTexts).toContain('521001Analytická mzda')
    expect(optionTexts).not.toContain('331')
    expect(optionTexts).not.toContain('521999Neaktivní mzda')

    wrapper.unmount()
  })

  it('umožní rozbalit podrobné účty pojistného a uložit jen vybranou analytiku', async () => {
    const wrapper = await mountPage()
    await openAccounting(wrapper)
    const details = wrapper.get('details[data-insurance-accounts]')
    expect(details.attributes('open')).toBeUndefined()
    expect(details.findAll('[data-account-key]')).toHaveLength(8)
    await details.get('summary').trigger('click')

    const picker = details.get('[data-account-key="employee_social_insurance_credit"]')
    expect(picker.text()).toContain('336')
    const input = picker.get('input[role="combobox"]')
    await input.trigger('focus')
    await input.setValue('336.100')
    await input.trigger('keydown', { key: 'ArrowDown' })
    await input.trigger('keydown', { key: 'Enter' })

    const save = wrapper.findAll('button').find(button => button.text() === 'common.save')
    await save!.trigger('click')
    await flushPromises()
    expect(m.saveEmployerSettings.mock.calls[0][0].accounts).toEqual({
      ...defaultAccounts,
      employee_social_insurance_credit: '336.100',
    })
    wrapper.unmount()
  })

  it('zobrazí uloženou předkontaci pojistného a po vymazání ukáže společný účet', async () => {
    const wrapper = await mountPage(settings({ ...defaultAccounts, employer_health_insurance_debit: '524' }))
    await openAccounting(wrapper)
    const details = wrapper.get('details[data-insurance-accounts]')
    expect(details.attributes('open')).toBeDefined()
    const picker = details.get('[data-account-key="employer_health_insurance_debit"]')
    await picker.get('button').trigger('click')
    expect(picker.text()).toContain('payroll.employer.insurance_inherited')
    expect(picker.text()).toContain('524')

    const save = wrapper.findAll('button').find(button => button.text() === 'common.save')
    await save!.trigger('click')
    await flushPromises()
    expect(m.saveEmployerSettings.mock.calls[0][0].accounts.employer_health_insurance_debit).toBe('')
    wrapper.unmount()
  })

  it('typově chybný účet označí a neodešle', async () => {
    const invalid = settings({ ...defaultAccounts, employment_gross_debit: '331' })
    const wrapper = await mountPage(invalid)
    await openAccounting(wrapper)

    const picker = wrapper.findAll('[data-account-key="employment_gross_debit"]')[0]
    expect(picker.find('input').attributes('aria-invalid')).toBe('true')
    expect(picker.text()).toContain('payroll.employer.validation.account_wrong_type')

    const save = wrapper.findAll('button').find(button => button.text() === 'common.save')
    await save!.trigger('click')
    expect(m.saveEmployerSettings).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('payroll.employer.validation.accounts')

    wrapper.unmount()
  })

  it('umožní účet vyhledat klávesnicí a pošle jeho kód', async () => {
    const wrapper = await mountPage()
    await openAccounting(wrapper)
    const picker = wrapper.findAll('[data-account-key="employment_gross_debit"]')[0]
    const input = picker.find('input[role="combobox"]')

    await input.trigger('focus')
    await input.setValue('Analytická')
    await input.trigger('keydown', { key: 'ArrowDown' })
    await input.trigger('keydown', { key: 'Enter' })
    expect((input.element as HTMLInputElement).value).toBe('521001')

    const save = wrapper.findAll('button').find(button => button.text() === 'common.save')
    await save!.trigger('click')
    await flushPromises()

    expect(m.saveEmployerSettings).toHaveBeenCalledTimes(1)
    expect(m.saveEmployerSettings.mock.calls[0][0].accounts.employment_gross_debit).toBe('521001')

    wrapper.unmount()
  })

  /*
   * Backend zná 18 předkontací; obrazovka jich do migrace 1614/1618 uměla 12.
   * Chybějící pole se navenek NEPROJEVÍ — uložení projde, protože validátor
   * chybějící klíč doplní výchozím účtem. Účetní si ale předkontaci nenastaví
   * a nikdy se nedozví, že podle ní modul účtuje.
   */
  it('nabízí všechny doplněné předkontace a pošle je zpět', async () => {
    const accounts = [
      ['risky_savings_debit', '527'],
      ['risky_savings_credit', '379'],
      ['employee_receivable_debit', '335'],
      ['non_deductible_benefit_debit', '528'],
      ['travel_expense_debit', '512'],
      // Zákonné pojištění odpovědnosti — předpis vzniká se čtvrtletním závazkem.
      ['accident_insurance_debit', '548'],
      ['accident_insurance_credit', '379'],
      // Ú-13: srážková daň má vlastní předkontaci; firma založená dřív ji má
      // srovnanou na účet zálohové daně, takže se pošle zpátky 342.
      ['withholding_tax_credit', '342'],
      // Výnos z paušálu plátce mzdy (§ 270 odst. 2 o. s. ř.) — jediný výnosový klíč.
      ['enforcement_fee_revenue_credit', '648'],
    ] as const
    const wrapper = await mountPage()
    await openAccounting(wrapper)

    for (const [key] of accounts) {
      const picker = wrapper.findAll(`[data-account-key="${key}"]`)[0]
      expect(picker, key).toBeTruthy()
      expect(picker.find('input').attributes('aria-invalid'), key).not.toBe('true')
    }

    const save = wrapper.findAll('button').find(button => button.text() === 'common.save')
    await save!.trigger('click')
    await flushPromises()

    expect(m.saveEmployerSettings).toHaveBeenCalledTimes(1)
    for (const [key, code] of accounts) {
      expect(m.saveEmployerSettings.mock.calls[0][0].accounts[key], key).toBe(code)
    }
    wrapper.unmount()
  })

  /*
   * Výnos z paušálu plátce mzdy je nepovinný: firma bez výnosového účtu
   * v osnově ho nechá prázdný a nastavení mezd musí jít uložit.
   */
  it('nenastavený výnos z paušálu plátce mzdy neblokuje uložení a řekne, co to znamená', async () => {
    const wrapper = await mountPage(settings({ ...defaultAccounts, enforcement_fee_revenue_credit: '' }))
    await openAccounting(wrapper)

    const picker = wrapper.findAll('[data-account-key="enforcement_fee_revenue_credit"]')[0]
    expect(picker.find('input').attributes('aria-invalid')).not.toBe('true')
    expect(picker.text()).toContain('payroll.employer.account_not_set')

    const save = wrapper.findAll('button').find(button => button.text() === 'common.save')
    await save!.trigger('click')
    await flushPromises()

    expect(m.saveEmployerSettings).toHaveBeenCalledTimes(1)
    expect(m.saveEmployerSettings.mock.calls[0][0].accounts.enforcement_fee_revenue_credit).toBe('')
    wrapper.unmount()
  })

  it('výnos z paušálu nabízí jen výnosové účty', async () => {
    const wrapper = await mountPage(settings({ ...defaultAccounts, enforcement_fee_revenue_credit: '379' }))
    await openAccounting(wrapper)

    const picker = wrapper.findAll('[data-account-key="enforcement_fee_revenue_credit"]')[0]
    expect(picker.find('input').attributes('aria-invalid')).toBe('true')
    expect(picker.text()).toContain('payroll.employer.validation.account_wrong_type')
    wrapper.unmount()
  })

  /*
   * Nové předkontace přibyly do sady, o které se účetní nikde nedočte — proto
   * má každá z nich pod názvem větu, co na ten účet patří a proč.
   */
  it('vysvětluje u nových předkontací, k čemu účet je', async () => {
    const wrapper = await mountPage()
    await openAccounting(wrapper)

    for (const row of ['risky_savings', 'employee_receivable',
      'non_deductible_benefit', 'travel_expense', 'withholding_tax', 'enforcement_fee_revenue']) {
      expect(wrapper.find(`[data-account-row-hint="${row}"]`).text())
        .toBe(`payroll.employer.accounting_row_hint.${row}`)
    }
    // Kontace, které tam jsou odjakživa, větu nedostaly — nemá být šum u všeho.
    expect(wrapper.find('[data-account-row-hint="employment_gross"]').exists()).toBe(false)
    wrapper.unmount()
  })

  /*
   * Migrace 1618 dala nové firmě analytiky 336.100 / 336.200, starší firma má
   * dál syntetiku 336. Obrazovka musí zvládnout obojí — kratší regex {0,7}
   * a chybějící analytika v nabídce by účetní zamkly nastavení mezd.
   */
  it.each(['336', '336.100'])('bere uložený účet pojistného ve tvaru %s', async (code) => {
    const wrapper = await mountPage(settings({
      ...defaultAccounts,
      social_insurance_credit: code,
    }))
    await openAccounting(wrapper)

    const picker = wrapper.findAll('[data-account-key="social_insurance_credit"]')[0]
    expect(picker.find('input').attributes('aria-invalid')).not.toBe('true')

    const save = wrapper.findAll('button').find(button => button.text() === 'common.save')
    await save!.trigger('click')
    await flushPromises()

    expect(m.saveEmployerSettings.mock.calls[0][0].accounts.social_insurance_credit).toBe(code)
    wrapper.unmount()
  })

  it('při více našeptávačích propojí každý combobox s vlastním listboxem', async () => {
    const wrapper = await mountPage()
    await openAccounting(wrapper)
    const inputs = wrapper.findAll('input[role="combobox"]')

    await inputs[0].trigger('focus')
    await inputs[1].trigger('focus')

    expect(inputs[0].attributes('aria-controls')).toBeTruthy()
    expect(inputs[1].attributes('aria-controls')).toBeTruthy()
    expect(inputs[0].attributes('aria-controls')).not.toBe(inputs[1].attributes('aria-controls'))

    wrapper.unmount()
  })

  it('hromadné nastavení neposílá živý VS mimo účinnou historii', async () => {
    const wrapper = await mountPage()
    expect(wrapper.findAll('[data-office-social-vs]')).toHaveLength(0)
    const save = wrapper.findAll('button').find(button => button.text() === 'common.save')
    await save!.trigger('click')
    await flushPromises()

    expect(m.saveEmployerSettings).toHaveBeenCalledTimes(1)
    expect(m.saveEmployerSettings.mock.calls[0][0].offices[0]).toMatchObject({
      code: 'MAIN',
      social_security_variable_symbol: null,
    })
    expect(m.saveEmployerSettings.mock.calls[0][0]).not.toHaveProperty('health_insurance_payer_number')

    wrapper.unmount()
  })

  it('N-2: testovací VS ČSSZ je editovatelný a pošle se hromadně na rozdíl od ostrého', async () => {
    const wrapper = await mountPage()
    const testVsInput = wrapper.get('[data-office-test-vs]')
    await testVsInput.setValue('9988776655')

    const save = wrapper.findAll('button').find(button => button.text() === 'common.save')
    await save!.trigger('click')
    await flushPromises()

    expect(m.saveEmployerSettings).toHaveBeenCalledTimes(1)
    expect(m.saveEmployerSettings.mock.calls[0][0].offices[0]).toMatchObject({
      code: 'MAIN',
      social_security_variable_symbol: null,
      test_social_security_variable_symbol: '9988776655',
    })

    wrapper.unmount()
  })

  it('chybu kontroly ČSSZ u testovacího VS ukáže u pole dané účtárny', async () => {
    const wrapper = await mountPage()
    m.saveEmployerSettings.mockRejectedValueOnce(csszVsError({ office_code: 'MAIN', field: 'test_social_security_variable_symbol' }))
    await wrapper.get('[data-office-test-vs]').setValue('1112223334')
    const save = wrapper.findAll('button').find(button => button.text() === 'common.save')
    await save!.trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-office-test-vs-error]').text())
      .toBe('payroll.employer.validation.cssz_variable_symbol_invalid:{"reason":"nesouhlasí kontrolní číslice"}')
    expect(wrapper.get('[data-office-test-vs]').attributes('aria-invalid')).toBe('true')

    await wrapper.get('[data-office-test-vs]').setValue('1112223332')
    expect(wrapper.find('[data-office-test-vs-error]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('chybu kontroly ČSSZ u nové registrace ukáže pod VS v dialogu', async () => {
    const wrapper = await mountPage()
    m.createOfficeRegistration.mockRejectedValueOnce(csszVsError({ field: 'social_security_variable_symbol' }))
    const open = wrapper.findAll('button').find(button => button.text().includes('manage_registration'))
    await open!.trigger('click')
    await flushPromises()
    const variableSymbol = document.querySelector<HTMLInputElement>('[data-registration-vs]')!
    variableSymbol.value = '1101234560'
    variableSymbol.dispatchEvent(new Event('input', { bubbles: true }))
    await flushPromises()
    const save = Array.from(document.querySelectorAll('[role="dialog"] button'))
      .find(button => button.textContent === 'common.save') as HTMLButtonElement
    await save.click()
    await flushPromises()

    expect(document.querySelector('[data-registration-vs-server-error]')?.textContent)
      .toBe('payroll.employer.validation.cssz_variable_symbol_invalid:{"reason":"nesouhlasí kontrolní číslice"}')
    expect(m.toastError).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('legacy neplatný VS neblokuje opravu jiného nastavení a neposílá se zpět', async () => {
    const legacy = settings()
    legacy.offices[0]!.social_security_variable_symbol = 'VS-42'
    const wrapper = await mountPage(legacy)
    const save = wrapper.findAll('button').find(button => button.text() === 'common.save')
    await save!.trigger('click')
    await flushPromises()

    expect(m.saveEmployerSettings).toHaveBeenCalledTimes(1)
    expect(m.saveEmployerSettings.mock.calls[0][0].offices[0].social_security_variable_symbol).toBeNull()

    wrapper.unmount()
  })

  it('nabízí zdravotní pojišťovny z číselníku místo volného textu', async () => {
    const wrapper = await mountPage()
    const picker = wrapper.get('[data-test="default-health-insurer"]')
    const input = picker.get('input[role="combobox"]')
    expect((input.element as HTMLInputElement).value).toContain('111')

    await input.trigger('focus')
    const optionTexts = Array.from(document.querySelectorAll<HTMLElement>('[role="option"]'))
      .map(option => option.textContent ?? '')
    expect(optionTexts).toHaveLength(7)
    expect(optionTexts.some(text => text.includes('213'))).toBe(true)
    expect(optionTexts.some(text => text.includes('999'))).toBe(false)

    wrapper.unmount()
  })

  it('pošle kód pojišťovny vybraný ze seznamu', async () => {
    const wrapper = await mountPage()
    const input = wrapper.get('[data-test="default-health-insurer"]').get('input[role="combobox"]')

    await input.trigger('focus')
    await input.setValue('205')
    await input.trigger('keydown', { key: 'Enter' })

    const save = wrapper.findAll('button').find(button => button.text() === 'common.save')
    await save!.trigger('click')
    await flushPromises()

    expect(m.saveEmployerSettings).toHaveBeenCalledTimes(1)
    expect(m.saveEmployerSettings.mock.calls[0][0].default_health_insurer_code).toBe('205')

    wrapper.unmount()
  })

  it('neuloží pojišťovnu mimo číselník', async () => {
    const wrapper = await mountPage({ ...settings(), default_health_insurer_code: '999' })

    const save = wrapper.findAll('button').find(button => button.text() === 'common.save')
    await save!.trigger('click')

    expect(m.saveEmployerSettings).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('payroll.employer.validation.default_health_insurer_code')

    wrapper.unmount()
  })

  it('prázdná pojišťovna je platná a odejde jako null', async () => {
    const wrapper = await mountPage({ ...settings(), default_health_insurer_code: null })

    const save = wrapper.findAll('button').find(button => button.text() === 'common.save')
    await save!.trigger('click')
    await flushPromises()

    expect(m.saveEmployerSettings).toHaveBeenCalledTimes(1)
    expect(m.saveEmployerSettings.mock.calls[0][0].default_health_insurer_code).toBeNull()

    wrapper.unmount()
  })

  it('pustí trojmístný kód OSSZ a nabízí jen tři znaky', async () => {
    const wrapper = await mountPage()
    const field = wrapper.get('[data-test="social-security-office-code"]')
    expect(field.attributes('maxlength')).toBe('3')
    expect(field.attributes('inputmode')).toBe('numeric')

    await field.setValue('115')
    const save = wrapper.findAll('button').find(button => button.text() === 'common.save')
    await save!.trigger('click')
    await flushPromises()

    expect(m.saveEmployerSettings).toHaveBeenCalledTimes(1)
    expect(m.saveEmployerSettings.mock.calls[0][0].social_security_office_code).toBe('115')

    wrapper.unmount()
  })

  it('neuloží kód OSSZ jiného tvaru než tří číslic a řekne, jak má vypadat', async () => {
    const wrapper = await mountPage()

    for (const invalid of ['1', '1105', 'PSSZ', '11a']) {
      m.saveEmployerSettings.mockClear()
      await wrapper.get('[data-test="social-security-office-code"]').setValue(invalid)
      const save = wrapper.findAll('button').find(button => button.text() === 'common.save')
      await save!.trigger('click')
      await flushPromises()

      expect(m.saveEmployerSettings).not.toHaveBeenCalled()
      expect(wrapper.text()).toContain('payroll.employer.validation.social_security_office_code')
    }

    wrapper.unmount()
  })

  it('prázdný kód OSSZ zůstává platný a odejde jako null', async () => {
    const wrapper = await mountPage({ ...settings(), social_security_office_code: null })

    const save = wrapper.findAll('button').find(button => button.text() === 'common.save')
    await save!.trigger('click')
    await flushPromises()

    expect(m.saveEmployerSettings).toHaveBeenCalledTimes(1)
    expect(m.saveEmployerSettings.mock.calls[0][0].social_security_office_code).toBeNull()

    wrapper.unmount()
  })

  it('používá standardní záložky a neukazuje globální uložení u vlastních formulářů', async () => {
    const wrapper = await mountPage()
    const tabs = wrapper.findAll('[role="tab"]')

    // Šestá záložka je Dimenze (MZ-03-W05, střediska/zakázky/činnosti),
    // Po dosavadních sekcích následují šablony dohod.
    expect(tabs).toHaveLength(8)
    expect(tabs[7].text()).toContain('payroll.employer.tabs.agreement_templates')
    expect(tabs[0].attributes('aria-selected')).toBe('true')
    expect(wrapper.text()).toContain('payroll.employer.registration_title')
    expect(wrapper.text()).not.toContain('payroll.employer.health_accounts.title')

    await tabs[1].trigger('click')
    await flushPromises()
    expect(tabs[1].attributes('aria-selected')).toBe('true')
    expect(wrapper.text()).toContain('payroll.employer.health_accounts.title')
    expect(wrapper.findAll('button').some(button => button.text() === 'common.save')).toBe(false)

    await tabs[2].trigger('click')
    expect(wrapper.text()).toContain('payroll.employer.accounting_title')
    expect(wrapper.findAll('button').some(button => button.text() === 'common.save')).toBe(true)

    await tabs[3].trigger('click')
    await flushPromises()
    expect(m.employerPolicies).toHaveBeenCalledOnce()
    expect(wrapper.text()).toContain('payroll.employer.policies.title')
    expect(wrapper.findAll('button').filter(button => button.text() === 'common.save')).toHaveLength(1)

    // Pořadí záložek: employer, institutions, accounting, policies, dimensions, submissions.
    await tabs[4].trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('payroll.employer.dimensions.title')

    await tabs[5].trigger('click')
    await flushPromises()
    expect(m.regzelProfile).toHaveBeenCalledOnce()
    expect(wrapper.text()).toContain('payroll.regzel.profile.title')

    wrapper.unmount()
  })

  it('odvodí kód nové účtárny z názvu, dokud do něj uživatel nesáhne', async () => {
    const wrapper = await mountPage()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.employer.add_office')!
      .trigger('click')

    // Index 1 = nově přidaný řádek (index 0 je načtená účtárna MAIN).
    const names = wrapper.findAll('[data-office-name]')
    const codes = wrapper.findAll('[data-office-code]')
    await names[1].setValue('Účtárna Brno')

    expect((codes[1].element as HTMLInputElement).value).toBe('UCTARNA_BRNO')

    // Ruční zásah do kódu auto-generování vypne.
    await codes[1].setValue('BRNO2')
    await names[1].setValue('Účtárna Ostrava')
    expect((codes[1].element as HTMLInputElement).value).toBe('BRNO2')

    wrapper.unmount()
  })

  it('první účtárna se při psaní názvu sama stane výchozí a další ji nepřevezme', async () => {
    const wrapper = await mountPage()
    const vm = wrapper.vm as unknown as { $: { setupState: { form: { default_office_code: string } } } }
    const form = vm.$.setupState.form
    form.default_office_code = ''
    const add = wrapper.findAll('button').find(button => button.text() === 'payroll.employer.add_office')!
    await add.trigger('click')
    await wrapper.findAll('[data-office-name]')[1].setValue('Hl')
    await wrapper.findAll('[data-office-name]')[1].setValue('Hlavní')
    expect(form.default_office_code).toBe('HLAVNI')

    await add.trigger('click')
    await wrapper.findAll('[data-office-name]')[2].setValue('Brno')
    expect(form.default_office_code).toBe('HLAVNI')
    wrapper.unmount()
  })

  it('kód nové účtárny odliší suffixem, když se trefí do existujícího', async () => {
    const wrapper = await mountPage()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.employer.add_office')!
      .trigger('click')

    // Účtárna MAIN už existuje — kolizi musí vyřešit UI, ne až server.
    await wrapper.findAll('[data-office-name]')[1].setValue('Main')
    expect((wrapper.findAll('[data-office-code]')[1].element as HTMLInputElement).value)
      .toBe('MAIN_2')

    wrapper.unmount()
  })

  it('kód existující účtárny se přepisem názvu nemění', async () => {
    const wrapper = await mountPage()
    const names = wrapper.findAll('[data-office-name]')
    const codes = wrapper.findAll('[data-office-code]')

    await names[0].setValue('Přejmenovaná účtárna')

    expect((codes[0].element as HTMLInputElement).value).toBe('MAIN')

    wrapper.unmount()
  })
})
