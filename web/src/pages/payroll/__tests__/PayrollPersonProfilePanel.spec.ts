import { appIsoDate } from '@/utils/date'
import { providePersonCardSave, type PersonCardSaveRegistry } from '@/pages/payroll/personCardSave'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type {
  PayrollPayoutRule,
  PayrollPayoutRulesResponse,
  PayrollPersonProfile,
} from '@/api/payroll'

const mocks = vi.hoisted(() => ({
  personProfile: vi.fn(),
  savePersonProfile: vi.fn(),
  verifyPersonAccount: vi.fn(),
  personPayoutRules: vi.fn(),
  createPersonPayoutRule: vi.fn(),
  updatePersonPayoutRule: vi.fn(),
  deactivatePersonPayoutRule: vi.fn(),
  applyPersonPayoutRuleDefaults: vi.fn(),
  revealPersonSensitive: vi.fn(),
  countries: vi.fn(),
  success: vi.fn(),
  error: vi.fn(),
}))

vi.mock('@/api/payroll', () => ({
  payrollApi: {
    personProfile: mocks.personProfile,
    savePersonProfile: mocks.savePersonProfile,
    verifyPersonAccount: mocks.verifyPersonAccount,
    personPayoutRules: mocks.personPayoutRules,
    createPersonPayoutRule: mocks.createPersonPayoutRule,
    updatePersonPayoutRule: mocks.updatePersonPayoutRule,
    deactivatePersonPayoutRule: mocks.deactivatePersonPayoutRule,
    applyPersonPayoutRuleDefaults: mocks.applyPersonPayoutRuleDefaults,
    revealPersonSensitive: mocks.revealPersonSensitive,
  },
}))

vi.mock('@/api/codebooks', () => ({
  codebooksApi: {
    countries: mocks.countries,
  },
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({
    success: mocks.success,
    error: mocks.error,
  }),
}))

vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({
    t: (key: string, params?: { items?: string }) => params?.items ? `${key}:${params.items}` : key,
    locale: { value: 'cs' },
  }),
}))

import PayrollPersonProfilePanel from '@/pages/payroll/PayrollPersonProfilePanel.vue'

function profile(): PayrollPersonProfile {
  return {
    employee_id: 17,
    full_name: 'Testovací Zaměstnanec',
    profile_status: 'setup',
    payout_method: 'bank',
  partner_settlement_account_code: null,
    cash_allocation_basis_points: 0,
    payout_effective_on: '2026-08-01',
    secure_delivery_channel: 'portal',
    row_version: 3,
    identity_history: [{
      id: 1,
      full_name: 'Testovací Zaměstnanec',
      first_name: 'Testovací',
      last_name: 'Zaměstnanec',
      title_prefix: null,
      title_suffix: null,
      birth_surname_masked: 'T•••••••',
      birth_date: null,
      birth_place: null,
      birth_country_code: null,
      citizenship_country_code: null,
      sex: null,
      effective_from: '2026-01-01',
      effective_to: null,
      row_version: 1,
    }],
    addresses: [{
      id: 2,
      address_type: 'residence',
      address_masked: 'P••••, CZ',
      effective_from: '2026-01-01',
      effective_to: null,
      row_version: 1,
    }],
    contacts: [{
      id: 3,
      contact_type: 'email',
      value_masked: 't•••@e••••••.cz',
      is_primary: true,
      is_active: true,
      row_version: 1,
    }],
    identifiers: [{
      id: 4,
      identifier_type: 'birth_number',
      value_masked: '••••••/••••',
      row_version: 1,
    }],
    accounts: [{
      id: 5,
      label: 'Výplata',
      bank_account_masked: '••••••0005/0100',
      allocation_basis_points: 10000,
      effective_from: '2026-01-01',
      effective_to: null,
      is_active: true,
      row_version: 4,
      verification_source: 'bank_document',
      verified_on: '2026-07-31',
      verified_by: 9,
    }],
    created_at: '2026-01-01 10:00:00',
    updated_at: '2026-08-01 10:00:00',
  }
}

function payoutRule(overrides: Partial<PayrollPayoutRule> = {}): PayrollPayoutRule {
  return {
    id: 11,
    supplier_id: 1,
    employee_id: 17,
    allocation_reference: 'payout-bank-a1b2c3d4e5f6',
    destination_kind: 'bank',
    destination_reference: 'account:5',
    allocation_kind: 'remainder',
    amount_minor: null,
    basis_points: null,
    priority_no: 100,
    is_active: true,
    destination_verified: true,
    row_version: 2,
    created_at: '2026-08-01 10:00:00',
    updated_at: '2026-08-01 10:00:00',
    ...overrides,
  }
}

function payoutRulesResponse(rules: PayrollPayoutRule[] = [payoutRule()]): PayrollPayoutRulesResponse {
  const hasActive = rules.some(rule => rule.is_active)

  return {
    rules,
    warnings: rules
      .filter(rule => rule.is_active && rule.destination_verified === false)
      .map(rule => ({
        code: 'unverified_destination' as const,
        rule_id: rule.id,
        account_id: 5,
        message: 'Výplatní účet zatím není ověřený.',
      })),
    proposal: {
      payout_method: 'bank',
      available: true,
      applicable: !hasActive,
      has_active_rules: hasActive,
      blocked_reason: hasActive
        ? 'Zaměstnanec už má vlastní výplatní pravidla — výchozí sada je nepřepisuje.'
        : null,
      rules: [{
        destination_kind: 'bank',
        destination_reference: 'account:5',
        allocation_kind: 'remainder',
        amount_minor: null,
        basis_points: null,
        priority_no: 100,
      }],
    },
  }
}

async function mountedPanel(canReadSensitive = false) {
  const wrapper = mount(PayrollPersonProfilePanel, {
    props: {
      personId: 17,
      canWrite: true,
      canReadSensitive,
    },
  })
  await flushPromises()
  return wrapper
}

/** Přepne způsob výplaty na zápočet přes samotnou komponentu výběru. */
async function selectPartnerSettlement(
  wrapper: Awaited<ReturnType<typeof mountedPanel>>,
): Promise<void> {
  const select = wrapper.findAllComponents({ name: 'SearchableSelect' })
    .find(component => component.attributes('data-test') === 'payout-method')
  if (select === undefined) throw new Error('Výběr způsobu výplaty nebyl nalezen.')
  select.vm.$emit('update:modelValue', 'partner_settlement')
  await flushPromises()
}

async function openPayout(wrapper: Awaited<ReturnType<typeof mountedPanel>>) {
  const button = wrapper.findAll('button').find(item =>
    item.text().includes('payroll.people.profile.tabs.payout'),
  )
  expect(button).toBeDefined()
  await button!.trigger('click')
}

describe('PayrollPersonProfilePanel', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mocks.personProfile.mockResolvedValue(profile())
    mocks.savePersonProfile.mockResolvedValue(profile())
    mocks.countries.mockResolvedValue([{
      id: 1,
      iso2: 'CZ',
      iso3: 'CZE',
      name_cs: 'Česko',
      name_en: 'Czechia',
      is_eu: true,
    }])
    mocks.verifyPersonAccount.mockResolvedValue({
      ...profile().accounts[0],
      verification_source: 'user_verified',
      verified_on: '2026-08-04',
      row_version: 5,
    })
    mocks.personPayoutRules.mockResolvedValue(payoutRulesResponse())
    mocks.createPersonPayoutRule.mockResolvedValue(payoutRule())
    mocks.updatePersonPayoutRule.mockResolvedValue({ ...payoutRule(), row_version: 3 })
    mocks.deactivatePersonPayoutRule.mockResolvedValue({
      ...payoutRule(),
      is_active: false,
      row_version: 3,
    })
    mocks.applyPersonPayoutRuleDefaults.mockResolvedValue(payoutRulesResponse())
    mocks.revealPersonSensitive.mockResolvedValue({
      employee_id: 17,
      identifiers: [{ id: 4, identifier_type: 'birth_number', value: '9001011234' }],
      contacts: [{ id: 3, contact_type: 'email', value: 'test@example.cz' }],
      accounts: [{ id: 5, label: 'Výplata', bank_account: '1000000005/0100' }],
      dependants: [],
      addresses: [],
    })
  })

  it('hotově → na účet: nový účet, pravidlo i ověření jedním uložením', async () => {
    mocks.personProfile.mockResolvedValue({
      ...profile(),
      payout_method: 'cash',
      cash_allocation_basis_points: 10000,
      accounts: [],
    })
    mocks.personPayoutRules.mockResolvedValue(payoutRulesResponse([
      payoutRule({ destination_kind: 'cash', destination_reference: null, destination_verified: null }),
    ]))
    const created = { ...profile().accounts[0], id: 9, verification_source: null, verified_on: null, verified_by: null, row_version: 1 }
    mocks.savePersonProfile.mockResolvedValue({ ...profile(), accounts: [created] })
    mocks.verifyPersonAccount.mockResolvedValue({ ...created, verification_source: 'employee_confirmation', verified_on: '2026-09-26', row_version: 2 })
    mocks.updatePersonPayoutRule.mockResolvedValue({ rule: { ...payoutRule(), destination_reference: 'account:9', row_version: 3 } })
    const wrapper = await mountedPanel()
    await openPayout(wrapper)

    const addAccount = wrapper.findAll('button').find(item =>
      item.text().includes('payroll.people.profile.add_account'))
    await addAccount!.trigger('click')
    await wrapper.get('[data-test="bank-account-plaintext"]').setValue('1000000005/0100')
    await wrapper.get('[data-test="verify-on-save"]').setValue(true)
    const method = wrapper.findAllComponents({ name: 'SearchableSelect' })
      .find(component => component.attributes('data-test') === 'payout-method')
    method!.vm.$emit('update:modelValue', 'bank')
    await flushPromises()

    expect(wrapper.get<HTMLInputElement>('[data-test="cash-allocation"]').element.value).toBe('0')
    expect(wrapper.get<HTMLInputElement>('[data-test="account-allocation"]').element.value).toBe('100')

    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(mocks.savePersonProfile).toHaveBeenCalledWith(17, expect.objectContaining({
      payout_method: 'bank',
      cash_allocation_basis_points: 0,
    }))
    expect(mocks.verifyPersonAccount).toHaveBeenCalledWith(17, 9, expect.objectContaining({ row_version: 1 }))
    expect(mocks.updatePersonPayoutRule).toHaveBeenCalledWith(17, 11, expect.objectContaining({
      destination_kind: 'bank',
      destination_reference: 'account:9',
    }))
    expect(mocks.error).not.toHaveBeenCalled()
  })

  it('po neúspěšné kontrole hotové karty zachová rozepsanou adresu a nabídne opravu nebo koncept', async () => {
    mocks.personProfile.mockResolvedValue({ ...profile(), profile_status: 'ready' })
    mocks.savePersonProfile.mockRejectedValueOnce({
      isAxiosError: true,
      response: { data: { error: { profile_missing_sections: ['contacts'] } } },
    })
    const wrapper = await mountedPanel()
    const street = wrapper.get('[data-panel-anchor="addresses"]').findAll('label')
      .find(label => label.text().includes('payroll.people.profile.street'))!.get('input')
    await street.setValue('Zkušební 12')
    await wrapper.get('[data-test="save-profile"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-test="profile-missing-sections"]').text())
      .toContain('payroll.people.profile.ready_check_contact')
    expect((street.element as HTMLInputElement).value).toBe('Zkušební 12')
    await wrapper.get('[data-test="save-profile-incomplete"]').trigger('click')
    await flushPromises()
    expect(mocks.savePersonProfile).toHaveBeenLastCalledWith(17, expect.objectContaining({
      profile_status: 'setup',
      addresses: [expect.objectContaining({ street_line: 'Zkušební 12' })],
    }))
  })

  it('zobrazuje pouze maskované citlivé hodnoty', async () => {
    const wrapper = await mountedPanel()

    expect(wrapper.text()).toContain('T•••••••')
    expect(wrapper.text()).toContain('P••••, CZ')
    expect(wrapper.text()).not.toContain('1000000005/0100')

    await openPayout(wrapper)
    expect(wrapper.text()).toContain('••••••0005/0100')
    expect(wrapper.get<HTMLInputElement>('[data-test="bank-account-plaintext"]').element.value).toBe('')
  })

  it('otevře výplatu z přehledu osoby bez založení účtu nebo odkrytí údajů', async () => {
    const wrapper = await mountedPanel()

    await wrapper.vm.focusPayout()
    expect(wrapper.get('[data-test="profile-account-value"]').text()).toBe('••••••0005/0100')
    expect(wrapper.findAll('[data-test="profile-account-value"]')).toHaveLength(1)
    expect(mocks.revealPersonSensitive).not.toHaveBeenCalled()
    expect(mocks.savePersonProfile).not.toHaveBeenCalled()
  })

  /**
   * Celé číslo účtu se dřív nedalo přečíst jinak než přepsáním — tedy změnou
   * toho, co si uživatel jen chtěl ověřit.
   */
  it('odkryje po kliknutí na Zobrazit plné číslo účtu', async () => {
    const wrapper = await mountedPanel(true)
    await openPayout(wrapper)
    expect(wrapper.get('[data-test="profile-account-value"]').text()).toBe('••••••0005/0100')

    await wrapper.get('[data-test="profile-account-reveal"]').trigger('click')
    await flushPromises()

    expect(mocks.revealPersonSensitive).toHaveBeenCalledWith(17)
    expect(wrapper.get('[data-test="profile-account-value"]').text()).toBe('1000000005/0100')

    await wrapper.get('[data-test="profile-account-reveal"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-test="profile-account-value"]').text()).toBe('••••••0005/0100')
  })

  /**
   * UI-7: štítek sekce „Údaje pro registraci zaměstnance" bere stav ze
   * serverového seznamu (tatáž kontrola jako příprava registrace). Dřív stačil
   * vyplněný titul a svítilo „Doplněno", přestože chybělo občanství.
   */
  it('štítek registračních údajů říká, co chybí, a po doplnění se přepne', async () => {
    const value = profile()
    value.identity_history[0]!.title_prefix = 'Ing.'
    value.identity_history[0]!.registration_missing = ['identity.citizenship_country_code']
    mocks.personProfile.mockResolvedValue(value)
    const wrapper = await mountedPanel()

    const status = wrapper.get('[data-test="registration-identity-status"]')
    expect(status.text()).toBe('payroll.people.profile.registration_identity_missing')

    const citizenship = wrapper
      .get('[data-test="identity-citizenship-country"]')
      .get('input[role="combobox"]')
    await citizenship.setValue('Česko')
    await citizenship.trigger('keydown', { key: 'Enter' })
    await flushPromises()

    expect(wrapper.get('[data-test="registration-identity-status"]').text())
      .toBe('payroll.people.profile.registration_identity_filled')
  })

  it('odkaz na číslo pojištěnce založí vlastní řádek a nenechá přepsat EČP', async () => {
    const value = profile()
    value.identifiers[0]!.identifier_type = 'ecp'
    mocks.personProfile.mockResolvedValue(value)
    const wrapper = await mountedPanel()

    await wrapper.vm.focusSection('identifiers', 'identifier.health_insurance_number')
    await wrapper.vm.focusSection('identifiers', 'identifier.health_insurance_number')
    const inputs = wrapper.findAll('[data-a1-field="identifier.health_insurance_number"]')
    expect(inputs).toHaveLength(1)
    await inputs[0]!.setValue('7505041237')

    mocks.savePersonProfile.mockResolvedValue(profile())
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(mocks.savePersonProfile.mock.calls[0]![1].identifiers).toEqual(expect.arrayContaining([
      expect.objectContaining({ identifier_type: 'health_insurance_number', value: '7505041237' }),
      expect.not.objectContaining({ value: '7505041237' }),
    ]))
  })

  /**
   * UI-10: bez uloženého rodného příjmení se pole jmenuje „Rodné příjmení"
   * (ne „Nové rodné příjmení") a nabídne příjmení; s ním jde, dokud ho
   * uživatel nepřepíše.
   */
  it('rodné příjmení se předvyplní příjmením a jde s ním', async () => {
    const value = profile()
    value.identity_history[0]!.birth_surname_masked = null
    mocks.personProfile.mockResolvedValue(value)
    const wrapper = await mountedPanel()

    const birthSurname = wrapper.get('[data-test="identity-birth-surname"]')
    expect((birthSurname.element as HTMLInputElement).value).toBe('Zaměstnanec')
    expect(birthSurname.element.closest('label')!.textContent)
      .toContain('payroll.people.profile.birth_surname')
    expect(wrapper.find('[data-test="identity-birth-surname-prefilled"]').exists()).toBe(true)

    const lastName = wrapper.get('[data-a1-field="identity.last_name"]')
    await lastName.setValue('Nováková')
    expect((birthSurname.element as HTMLInputElement).value).toBe('Nováková')

    await birthSurname.setValue('Dvořáková')
    await lastName.setValue('Svobodová')
    expect((birthSurname.element as HTMLInputElement).value).toBe('Dvořáková')

    mocks.savePersonProfile.mockResolvedValue(profile())
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(mocks.savePersonProfile.mock.calls[0]![1].identity_history[0].birth_surname)
      .toBe('Dvořáková')
  })

  it('společnému uložení řekne, že na kartě chybí kontakt, a doskočí na upozornění', async () => {
    mocks.personProfile.mockResolvedValue({ ...profile(), profile_status: 'ready' })
    mocks.savePersonProfile.mockRejectedValueOnce({
      isAxiosError: true,
      response: { data: { error: { profile_missing_sections: ['contacts'] } } },
    })
    const reasons: Array<string | undefined> = []
    let registry!: PersonCardSaveRegistry
    const wrapper = mount({
      components: { PayrollPersonProfilePanel },
      setup() {
        registry = providePersonCardSave({ onStopped: section => reasons.push(section.problem?.()) })
      },
      template: '<PayrollPersonProfilePanel :person-id="17" can-write />',
    }, { global: { stubs: { RouterLink: { template: '<a><slot /></a>' } } } })
    await flushPromises()
    const scrolled: Element[] = []
    // Atrapu z jiného souboru může ve sdíleném vlákně nést přímo HTMLElement a tu na Elementu by zastínila.
    const original = HTMLElement.prototype.scrollIntoView
    HTMLElement.prototype.scrollIntoView = function scrollIntoView(this: HTMLElement) { scrolled.push(this) }
    try {
      await wrapper.get('[data-panel-anchor="addresses"]').findAll('label')
        .find(label => label.text().includes('payroll.people.profile.street'))!.get('input').setValue('Zkušební 12')
      expect(await registry.saveAll()).toBe(false)
      await flushPromises()
    } finally {
      HTMLElement.prototype.scrollIntoView = original
    }

    expect(reasons).toEqual(['payroll.people.profile.ready_missing:payroll.people.profile.ready_missing_contact'])
    expect(scrolled).toEqual([wrapper.get('[data-test="profile-missing-sections"]').element])
  })

  /** Předvyplněné pole vypadalo uložené: štítek hlásil doplněno a Uložit se nenabídlo. */
  it('návrh rodného příjmení přizná jako neuložený a po přijetí nabídne uložení', async () => {
    const value = profile()
    value.identity_history[0]!.birth_surname_masked = null
    value.identity_history[0]!.registration_missing = ['identity.birth_surname']
    mocks.personProfile.mockResolvedValue(value)
    let registry!: PersonCardSaveRegistry
    const wrapper = mount({
      components: { PayrollPersonProfilePanel },
      setup() { registry = providePersonCardSave() },
      template: '<PayrollPersonProfilePanel :person-id="17" can-write />',
    }, { global: { stubs: { RouterLink: { template: '<a><slot /></a>' } } } })
    await flushPromises()

    expect(wrapper.get('[data-test="registration-identity-status"]').text())
      .toBe('payroll.people.profile.registration_identity_missing')
    expect(wrapper.get('[data-test="identity-birth-surname-prefilled"]').text())
      .toBe('payroll.people.profile.birth_surname_suggestion_hint')
    expect(registry.hasChanges.value).toBe(false)

    await wrapper.get('[data-test="identity-birth-surname-accept"]').trigger('click')
    expect(registry.hasChanges.value).toBe(true)
    expect(wrapper.find('[data-test="identity-birth-surname-accept"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="registration-identity-status"]').text())
      .toBe('payroll.people.profile.registration_identity_filled')
  })

  it('bez oprávnění na citlivé údaje tlačítko Zobrazit nenabídne', async () => {
    const wrapper = await mountedPanel()
    await openPayout(wrapper)

    expect(wrapper.find('[data-test="profile-account-reveal"]').exists()).toBe(false)
  })

  it('nezobrazuje uživateli technickou row_version', async () => {
    const wrapper = await mountedPanel()

    expect(wrapper.text()).not.toContain('payroll.people.profile.version')
  })

  it('používá pro všechny adresy společný číselník států', async () => {
    const wrapper = await mountedPanel()

    expect(wrapper.find('[data-test="profile-country-code"] input').exists()).toBe(true)
  })

  /**
   * Profil REGZEC A1 odkazuje na místa, kde se chybějící údaj zadává. Obě
   * sekce žijí na záložce Identita, takže bez přepnutí by odkaz doskočil na
   * prázdno — a bez kotev by neměl kam.
   */
  it('umí zaostřit na sekce, na které odkazuje profil REGZEC A1', async () => {
    const wrapper = await mountedPanel()
    await openPayout(wrapper)
    expect(wrapper.find('[data-panel-anchor="addresses"]').exists()).toBe(false)

    wrapper.vm.focusSection('addresses')
    await flushPromises()

    expect(wrapper.find('[data-panel-anchor="addresses"]').exists()).toBe(true)
    expect(wrapper.find('[data-panel-anchor="registration_identity"]').exists()).toBe(true)
    expect(
      wrapper.get('[data-panel-anchor="registration_identity"]')
        .find('[data-test="registration-identity-details"]').exists(),
    ).toBe(true)
  })

  /**
   * Nejčastější stěžovaná díra: hláška z A1 tvrdí „státní občanství doplňte
   * tady", jenže Historie jména je SEZNAM a osoba nemá ani jeden záznam.
   * Sekce je pak prázdná — nadpis a tlačítko Přidat — a účetní hlásí, že to
   * pole „nikde není". Doskok proto řádek založí, ať je co vyplnit.
   */
  it('založí řádek historie jména, když se skáče na občanství a žádný není', async () => {
    mocks.personProfile.mockResolvedValue({ ...profile(), identity_history: [] })
    const wrapper = await mountedPanel()
    await openPayout(wrapper)
    // Prázdná sekce: jen nadpis a tlačítko Přidat, žádný řádek k vyplnění.
    expect(wrapper.findAll('[data-test="registration-identity-details"]')).toHaveLength(0)
    expect(
      wrapper.find('[data-a1-field="identity.citizenship_country_code"]').exists(),
    ).toBe(false)

    await wrapper.vm.focusSection('registration_identity', 'identity.citizenship_country_code')
    await flushPromises()

    expect(
      wrapper.find('[data-a1-field="identity.citizenship_country_code"]').exists(),
    ).toBe(true)
  })

  it('zpřístupní registrační identitu v rozbalitelné části a odešle ji s historií', async () => {
    const loaded = profile()
    Object.assign(loaded.identity_history[0], {
      title_prefix: 'Ing.',
      title_suffix: 'Ph.D.',
      birth_date: '1990-02-03',
      birth_place: 'Brno',
      birth_country_code: 'CZ',
      citizenship_country_code: 'SK',
      sex: 'female',
    })
    mocks.personProfile.mockResolvedValue(loaded)

    const wrapper = await mountedPanel()

    expect(wrapper.find('[data-test="registration-identity-details"]').exists()).toBe(true)
    // DateInput zobrazuje datum v jazyce aplikace; ISO se ověřuje na payloadu níže.
    expect(wrapper.get<HTMLInputElement>('[data-test="identity-birth-date"]').element.value)
      .toBe('03. 02. 1990')
    expect(wrapper.find('[data-test="identity-birth-country"] input').exists()).toBe(true)
    expect(wrapper.find('[data-test="identity-citizenship-country"] input').exists()).toBe(true)

    await wrapper.get('[data-test="save-profile"]').trigger('click')
    await flushPromises()

    expect(mocks.savePersonProfile).toHaveBeenCalledWith(17, expect.objectContaining({
      identity_history: [expect.objectContaining({
        title_prefix: 'Ing.',
        title_suffix: 'Ph.D.',
        birth_date: '1990-02-03',
        birth_place: 'Brno',
        birth_country_code: 'CZ',
        citizenship_country_code: 'SK',
        sex: 'female',
      })],
    }))
  })

  /**
   * Plné tlačítko je na kartě právě JEDNO — to ukládající.
   *
   * Dřív měly „Přidat jméno" i „Uložit" stejnou plnou barvu a stály nad
   * sebou. Uživatel z toho nepoznal, co která akce dělá a co vlastně
   * „Uložit" ukládá: „velmi matoucí, že Uložit k té historii je až nahoře
   * a pak jsou dva další modré buttony". Přidávání je proto obrysové.
   */
  it('nechá plné primární tlačítko jen ukládání, přidávání je obrysové', async () => {
    const wrapper = await mountedPanel()
    const addIdentity = wrapper.findAll('button').find(button =>
      button.text().includes('payroll.people.profile.add_identity'),
    )

    expect(addIdentity).toBeDefined()
    expect(addIdentity!.classes()).not.toContain('bg-primary-600')

    const save = wrapper.get('[data-test="save-profile"]')
    expect(save.classes()).toContain('bg-primary-600')
    expect(save.classes()).toContain('text-white')

    const filled = wrapper.findAll('button')
      .filter(button => button.classes().includes('bg-primary-600'))
    expect(filled).toHaveLength(1)
  })

  /**
   * U zápočtu se čistá mzda nevyplácí, jen přeúčtuje. Server proto vyžaduje
   * nulový podíl hotovosti — formulář v něm ale nechával výchozích 10000
   * a uložení padalo na „rozdělení není přesně 100 %". Z hlášky přitom nešlo
   * poznat, že se má podíl naopak vynulovat.
   */
  it('u zápočtu vynuluje podíl hotovosti a nenabízí ho k vyplnění', async () => {
    const wrapper = await mountedPanel()
    await openPayout(wrapper)
    // Než se přepne způsob výplaty, pole na podíl hotovosti existuje.
    expect(wrapper.find('[data-test="cash-allocation"]').exists()).toBe(true)

    await selectPartnerSettlement(wrapper)

    // Není co rozdělovat, takže se pole nenabízí a místo něj stojí důvod.
    expect(wrapper.find('[data-test="cash-allocation"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('payroll.people.profile.cash_allocation_settlement')
  })

  it('po změně způsobu výplaty platí nové rozdělení ode dneška, návrat obnoví uložené datum', async () => {
    const wrapper = await mountedPanel()
    await openPayout(wrapper)
    const select = wrapper.findAllComponents({ name: 'SearchableSelect' })
      .find(component => component.attributes('data-test') === 'payout-method')!
    const original = select.props('modelValue')
    const date = () => wrapper.findAllComponents({ name: 'DateInput' })
      .find(component => component.element.closest('label')?.textContent?.includes('payout_effective_on'))!
      .props('modelValue')
    const stored = date()
    expect(stored).not.toBe(appIsoDate())

    select.vm.$emit('update:modelValue', original === 'cash' ? 'bank' : 'cash')
    await flushPromises()
    expect(date()).toBe(appIsoDate())

    select.vm.$emit('update:modelValue', original)
    await flushPromises()
    expect(date()).toBe(stored)
  })

  /** Účet zápočtu se opisoval ručně; osnovu má nabídnout aplikace. */
  it('nabízí účet zápočtu z účtové osnovy', async () => {
    const wrapper = await mountedPanel()
    await openPayout(wrapper)
    await selectPartnerSettlement(wrapper)

    const input = wrapper.get('[data-test="partner-settlement-account"]')
    const listId = input.attributes('list')
    expect(listId).toBeTruthy()
    expect(wrapper.find(`datalist#${listId}`).exists()).toBe(true)
  })

  it('pošle nový plaintext jen v PUT payloadu a po uložení input vyčistí', async () => {
    const wrapper = await mountedPanel()
    await openPayout(wrapper)
    const input = wrapper.get<HTMLInputElement>('[data-test="bank-account-plaintext"]')
    await input.setValue('1000000005/0100')

    await wrapper.get('[data-test="save-profile"]').trigger('click')
    await flushPromises()

    expect(mocks.savePersonProfile).toHaveBeenCalledWith(
      17,
      expect.objectContaining({
        row_version: 3,
        identity_history: [expect.objectContaining({
          id: 1,
          full_name: 'Testovací Zaměstnanec',
          first_name: 'Testovací',
          last_name: 'Zaměstnanec',
        })],
        accounts: [expect.objectContaining({
          id: 5,
          bank_account: '1000000005/0100',
        })],
      }),
    )
    expect(wrapper.get<HTMLInputElement>('[data-test="bank-account-plaintext"]').element.value).toBe('')
  })

  it('ověření účtu používá jeho expected row_version', async () => {
    const wrapper = await mountedPanel()
    await openPayout(wrapper)

    await wrapper.get('[data-test="verify-account"]').trigger('click')
    await flushPromises()

    expect(mocks.verifyPersonAccount).toHaveBeenCalledWith(17, 5, {
      verification_source: 'bank_document',
      verified_on: '2026-07-31',
      row_version: 4,
    })
    expect(wrapper.text()).toContain('payroll.people.profile.verified_summary')
  })

  it('neumožní ověřit účet s dosud neuloženou změnou', async () => {
    const wrapper = await mountedPanel()
    await openPayout(wrapper)
    await wrapper
      .get<HTMLInputElement>('[data-test="bank-account-plaintext"]')
      .setValue('1000000005/0100')

    const verify = wrapper.get<HTMLButtonElement>(
      '[data-test="verify-account"]',
    )
    expect(verify.element.disabled).toBe(true)
    await verify.trigger('click')

    expect(mocks.verifyPersonAccount).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain(
      'payroll.people.profile.save_before_verify',
    )
  })

  it('varuje, že bez výplatního pravidla nejde vyplatit mzdu', async () => {
    mocks.personPayoutRules.mockResolvedValue(payoutRulesResponse([]))
    const wrapper = await mountedPanel()
    await openPayout(wrapper)

    expect(wrapper.find('[data-test="payout-rules-missing"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('payroll.people.profile.payout_rules.missing_title')
  })

  it('s aktivním pravidlem varování neukazuje a nabídku výchozího pravidla schová', async () => {
    const wrapper = await mountedPanel()
    await openPayout(wrapper)

    expect(wrapper.find('[data-test="payout-rules-missing"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="apply-payout-defaults"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="payout-defaults-blocked"]').text()).toContain(
      'výchozí sada je nepřepisuje',
    )
  })

  it('nabídne výchozí pravidlo jen když je použitelné', async () => {
    mocks.personPayoutRules.mockResolvedValue(payoutRulesResponse([]))
    const wrapper = await mountedPanel()
    await openPayout(wrapper)

    await wrapper.get('[data-test="apply-payout-defaults"]').trigger('click')
    await flushPromises()

    expect(mocks.applyPersonPayoutRuleDefaults).toHaveBeenCalledWith(17)
  })

  it('výchozí pravidlo nenabízí nad neuloženou kartou, ale řekne proč', async () => {
    mocks.personPayoutRules.mockResolvedValue(payoutRulesResponse([]))
    const wrapper = await mountedPanel()
    await openPayout(wrapper)

    await wrapper.get('[data-test="cash-allocation"]').setValue('25')
    await flushPromises()

    const apply = wrapper.get<HTMLButtonElement>('[data-test="apply-payout-defaults"]')
    expect(apply.element.disabled).toBe(true)
    expect(wrapper.find('[data-test="payout-defaults-save-first"]').exists()).toBe(true)
    await apply.trigger('click')
    expect(mocks.applyPersonPayoutRuleDefaults).not.toHaveBeenCalled()
  })

  it('nedává pravidlům vlastní Uložit — ukládá se jedním tlačítkem panelu', async () => {
    const wrapper = await mountedPanel()
    await openPayout(wrapper)

    const ruleButtons = wrapper.findAll('[data-test="payout-rules"] button')
    expect(ruleButtons.length).toBeGreaterThan(0)
    expect(ruleButtons.some(button => button.text().includes('common.save'))).toBe(false)
    expect(wrapper.findAll('[data-test="save-profile"]')).toHaveLength(1)
  })

  it('deaktivaci pravidla odešle až společné Uložit', async () => {
    const wrapper = await mountedPanel()
    await openPayout(wrapper)

    await wrapper.get('[data-test="deactivate-payout-rule"]').trigger('click')
    expect(mocks.deactivatePersonPayoutRule).not.toHaveBeenCalled()
    expect(wrapper.find('[data-test="payout-rule-pending-deactivation"]').exists()).toBe(true)

    await wrapper.get('[data-test="save-profile"]').trigger('click')
    await flushPromises()

    expect(mocks.deactivatePersonPayoutRule).toHaveBeenCalledWith(17, 11, 2)
    expect(mocks.updatePersonPayoutRule).not.toHaveBeenCalled()
  })

  it('u pravidla na neověřený účet vysvětlí důsledek a nabídne ověření', async () => {
    mocks.personPayoutRules.mockResolvedValue(
      payoutRulesResponse([payoutRule({ destination_verified: false })]),
    )
    const wrapper = await mountedPanel()
    await openPayout(wrapper)

    const warning = wrapper.get('[data-test="payout-rule-unverified"]')
    expect(warning.text()).toContain('payroll.people.profile.payout_rules.unverified_account')
    expect(wrapper.find('[data-test="payout-rule-verify-account"]').exists()).toBe(true)
  })

  it('ověřený i nebankovní cíl varování neukazuje', async () => {
    for (const rule of [
      payoutRule({ destination_verified: true }),
      payoutRule({
        destination_kind: 'cash',
        destination_reference: null,
        destination_verified: null,
      }),
      payoutRule({
        destination_kind: 'partner_settlement',
        destination_reference: '365.100',
        destination_verified: null,
      }),
      // Vypnuté pravidlo do výplaty nevstupuje, takže ho neověřený účet nepálí.
      payoutRule({ destination_verified: false, is_active: false }),
    ]) {
      mocks.personPayoutRules.mockResolvedValue(payoutRulesResponse([rule]))
      const wrapper = await mountedPanel()
      await openPayout(wrapper)

      expect(wrapper.find('[data-test="payout-rule-unverified"]').exists()).toBe(false)
    }
  })

  it('proklik z varování zaostří na ověření příslušného účtu', async () => {
    mocks.personPayoutRules.mockResolvedValue(
      payoutRulesResponse([payoutRule({ destination_verified: false })]),
    )
    const wrapper = await mountedPanel()
    await openPayout(wrapper)

    const card = document.createElement('div')
    card.id = 'payout-account-5'
    const verifyButton = document.createElement('button')
    verifyButton.dataset.test = 'verify-account'
    card.appendChild(verifyButton)
    document.body.appendChild(card)
    card.scrollIntoView = vi.fn()

    await wrapper.get('[data-test="payout-rule-verify-account"]').trigger('click')

    expect(card.scrollIntoView).toHaveBeenCalled()
    expect(document.activeElement).toBe(verifyButton)
    card.remove()
  })

  it('nové pravidlo pošle až po uložení karty a v haléřích', async () => {
    const wrapper = await mountedPanel()
    await openPayout(wrapper)

    await wrapper.get('[data-test="add-payout-rule"]').trigger('click')
    const rows = wrapper.findAll('[data-test="payout-rule"]')
    expect(rows).toHaveLength(2)

    await wrapper.get('[data-test="save-profile"]').trigger('click')
    await flushPromises()

    expect(mocks.createPersonPayoutRule).toHaveBeenCalledWith(17, expect.objectContaining({
      destination_kind: 'bank',
      destination_reference: 'account:5',
      allocation_kind: 'remainder',
      amount_minor: null,
      basis_points: null,
      priority_no: 110,
      is_active: true,
    }))
  })

  it.each([
    [409, 'Profil mezitím změnil jiný uživatel.'],
    [422, 'Datum ověření není platné.'],
  ])('zobrazí konkrétní chybu API pro stav %i', async (status, message) => {
    mocks.verifyPersonAccount.mockRejectedValueOnce({
      response: {
        status,
        data: { error: { code: 'validation_failed', message } },
      },
    })
    const wrapper = await mountedPanel()
    await openPayout(wrapper)

    await wrapper.get('[data-test="verify-account"]').trigger('click')
    await flushPromises()

    expect(mocks.error).toHaveBeenCalledWith(message)
  })
})
