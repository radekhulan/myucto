import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { PayrollDependantsResponse } from '@/api/payroll'

const mocks = vi.hoisted(() => ({
  personDependants: vi.fn(),
  createPersonDependant: vi.fn(),
  savePersonDependant: vi.fn(),
  createPersonDependantClaim: vi.fn(),
  savePersonDependantClaim: vi.fn(),
  success: vi.fn(),
  error: vi.fn(),
}))

vi.mock('@/api/payroll', () => ({
  payrollApi: {
    personDependants: mocks.personDependants,
    createPersonDependant: mocks.createPersonDependant,
    savePersonDependant: mocks.savePersonDependant,
    createPersonDependantClaim: mocks.createPersonDependantClaim,
    savePersonDependantClaim: mocks.savePersonDependantClaim,
  },
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: mocks.success, error: mocks.error }),
}))

// `useTablePrefs` táhne @/i18n, které volá skutečné `createI18n` — továrna
// proto musí původní modul rozprostřít, ne nahradit.
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({
    t: (key: string) => key,
    locale: { value: 'cs' },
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

import PayrollPersonDependantsPanel from '@/pages/payroll/PayrollPersonDependantsPanel.vue'

function response(overrides: Partial<PayrollDependantsResponse> = {}): PayrollDependantsResponse {
  return {
    employee_id: 21,
    effective_on: '2026-06-01',
    frozen_through: null,
    dependants: [{
      id: 7,
      relation: 'child_own',
      full_name: 'Syntetické Dítě',
      given_name: 'Syntetické',
      family_name: 'Dítě',
      birth_date: '2015-02-02',
      birth_number_masked: '••••••0003',
      has_birth_number: true,
      ztp_p: false,
      student: false,
      existence_from: '2015-02-02',
      existence_to: null,
      note: null,
      can_claim_monthly: true,
      row_version: 1,
      claims: [{
        id: 91,
        child_reference: 'dependant-7',
        child_order: 1,
        credit_status: 'claimed',
        claim_reason: 'own_household',
        ztp_p: false,
        evidence_status: 'unverified',
        evidence_reference: null,
        shared_household_confirmed: false,
        other_claimant_excluded: false,
        other_household_caregiver_status: 'unknown',
        other_caregiver_given_name: null,
        other_caregiver_family_name: null,
        other_caregiver_birth_date: null,
        other_caregiver_birth_number_masked: null,
        effective_from: '2026-01-01',
        effective_to: null,
        superseded_by_id: null,
        is_frozen: false,
        blockers: ['evidence_unverified', 'shared_household_unconfirmed'],
        credit: {
          status: 'calculated',
          rate_key: 'credit.child.first.monthly',
          monthly_credit_minor_units: 126_700,
          manual_review_reason: null,
        },
        row_version: 2,
      }],
    }],
    ...overrides,
  }
}

function mountPanel(canWrite = true, props: { employmentStartsOn?: string } = {}) {
  return mount(PayrollPersonDependantsPanel, {
    props: { personId: 21, canWrite, ...props },
    global: { stubs: { ActionBar: true, SearchableSelect: true } },
  })
}

/** ActionBar, jehož tlačítka opravdu volají `run` — jinak se editor neotevře. */
function mountWithActions() {
  return mount(PayrollPersonDependantsPanel, {
    props: { personId: 21, canWrite: true },
    global: {
      stubs: {
        SearchableSelect: true,
        ActionBar: {
          props: ['actions'],
          template: '<div><button v-for="a in actions" :key="a.key"'
            + ' :data-test="a.key" type="button" @click="a.run()" /></div>',
        },
      },
    },
  })
}

describe('PayrollPersonDependantsPanel', () => {
  it('posune úpravu nároku do zobrazení i při přepnutí otevřeného editoru', async () => {
    const wrapper = mountPanel()
    await flushPromises()
    const original = HTMLElement.prototype.scrollIntoView
    const scrollIntoView = vi.fn()
    HTMLElement.prototype.scrollIntoView = scrollIntoView
    try {
      await wrapper.find('tbody [aria-expanded]').trigger('click')
      await wrapper.get('[data-test="edit-dependant-7"]').trigger('click')
      await flushPromises()
      expect(scrollIntoView).toHaveBeenCalledTimes(1)
      await wrapper.findAll('tbody button')
        .find(button => button.text() === 'payroll.people.dependants.edit_claim')!.trigger('click')
      await flushPromises()
      expect(scrollIntoView).toHaveBeenCalledTimes(2)
      expect((scrollIntoView.mock.contexts[1] as HTMLElement).getAttribute('data-test')).toBe('dependant-editor')
      expect(scrollIntoView).toHaveBeenLastCalledWith({ behavior: 'smooth', block: 'start' })
    } finally {
      HTMLElement.prototype.scrollIntoView = original
      wrapper.unmount()
    }
  })

  beforeEach(() => {
    vi.clearAllMocks()
    mocks.personDependants.mockResolvedValue(response())
  })

  it('shows the masked birth number and never a plaintext one', async () => {
    const wrapper = mountPanel()
    await flushPromises()

    expect(wrapper.text()).toContain('••••••0003')
    expect(wrapper.text()).not.toContain('150202/0003')
  })

  it('renders both the desktop table and the mobile cards', async () => {
    const wrapper = mountPanel()
    await flushPromises()

    expect(wrapper.find('[data-layout="desktop"] table').exists()).toBe(true)
    expect(wrapper.find('[data-layout="mobile"]').exists()).toBe(true)
  })

  it('explains why a claim cannot be applied', async () => {
    const wrapper = mountPanel()
    await flushPromises()

    await wrapper.find('tbody [aria-expanded]').trigger('click')

    const blockers = wrapper.find('[data-test="claim-blockers-91"]')
    expect(blockers.exists()).toBe(true)
    expect(blockers.text()).toContain('payroll.people.dependants.blockers.evidence_unverified')
    expect(blockers.text()).toContain(
      'payroll.people.dependants.blockers.shared_household_unconfirmed',
    )
  })

  /**
   * Otázka „vyživuje tytéž děti i jiná osoba" je označená jako povinná, ale
   * „Zatím nerozhodnuto" uložit jde. Formulář i seznam nároků proto říkají,
   * že do rozhodnutí se měsíční hlášení nesestaví; uložení to nebrání.
   */
  it('u nerozhodnuté otázky k dětem upozorní, že hlášení nepůjde sestavit, a nechá uložit', async () => {
    mocks.createPersonDependantClaim.mockResolvedValue(response())
    const wrapper = mountPanel()
    await flushPromises()
    await wrapper.find('tbody [aria-expanded]').trigger('click')

    expect(wrapper.get('[data-test="claim-caregiver-undecided-91"]').text())
      .toContain('payroll.people.dependants.form.other_household_caregiver_undecided')

    await wrapper.find('[data-test="add-claim-7"]').trigger('click')
    expect(wrapper.get('[data-test="claim-caregiver-undecided"]').text())
      .toContain('payroll.people.dependants.form.other_household_caregiver_undecided')
    await wrapper.find('[data-test="claim-effective-from"]').setValue('2026-01-01')
    await wrapper.find('[data-test="dependant-editor"]').trigger('submit')
    await flushPromises()

    expect(mocks.createPersonDependantClaim).toHaveBeenCalledWith(21, 7, expect.objectContaining({
      other_household_caregiver_status: 'unknown',
    }))
  })

  it('saves a new claim through a single save button', async () => {
    mocks.createPersonDependantClaim.mockResolvedValue(response())
    const wrapper = mountPanel()
    await flushPromises()
    await wrapper.find('tbody [aria-expanded]').trigger('click')
    await wrapper.find('[data-test="add-claim-7"]').trigger('click')

    const editor = wrapper.find('[data-test="dependant-editor"]')
    expect(editor.exists()).toBe(true)
    expect(editor.findAll('[data-test="save-dependant"]')).toHaveLength(1)

    await wrapper.find('[data-test="claim-evidence-reference"]').setValue('document:birth')
    await wrapper.find('[data-test="claim-effective-from"]').setValue('2026-01-01')
    await editor.trigger('submit')
    await flushPromises()

    expect(mocks.createPersonDependantClaim).toHaveBeenCalledWith(21, 7, expect.objectContaining({
      evidence_reference: 'document:birth',
      effective_from: '2026-01-01',
    }))
    expect(mocks.success).toHaveBeenCalled()
  })

  it('uloží ověřený nárok i bez odkazu na doklad', async () => {
    mocks.createPersonDependantClaim.mockResolvedValue(response())
    const wrapper = mountPanel()
    await flushPromises()
    await wrapper.find('tbody [aria-expanded]').trigger('click')
    await wrapper.find('[data-test="add-claim-7"]').trigger('click')
    await wrapper.find('[data-test="claim-effective-from"]').setValue('2026-01-01')
    await wrapper.find('[data-test="dependant-editor"]').trigger('submit')
    await flushPromises()

    expect(mocks.createPersonDependantClaim).toHaveBeenCalledWith(21, 7, expect.objectContaining({
      evidence_status: 'verified',
      evidence_reference: null,
    }))
  })

  it('u nové vyživované osoby předvyplní „vyživovaná od" datem narození', async () => {
    mocks.createPersonDependant.mockResolvedValue(response())
    const wrapper = mountWithActions()
    await flushPromises()
    await wrapper.find('[data-test="add-dependant"]').trigger('click')

    const dates = wrapper.findAll('[data-test="dependant-editor"] input[type="date"]')
    await dates[0].setValue('2020-03-14')
    await wrapper.find('[data-test="dependant-full-name"]').setValue('Adam Testovací')
    await wrapper.find('[data-test="dependant-editor"]').trigger('submit')
    await flushPromises()

    expect(mocks.createPersonDependant).toHaveBeenCalledWith(21, expect.objectContaining({
      birth_date: '2020-03-14',
      existence_from: '2020-03-14',
    }))
  })

  it('předvyplněné „vyživovaná od" nepřebije to, co uživatel zadal sám', async () => {
    mocks.createPersonDependant.mockResolvedValue(response())
    const wrapper = mountWithActions()
    await flushPromises()
    await wrapper.find('[data-test="add-dependant"]').trigger('click')

    const dates = wrapper.findAll('[data-test="dependant-editor"] input[type="date"]')
    await dates[1].setValue('2024-09-01')
    await dates[0].setValue('2020-03-14')
    await wrapper.find('[data-test="dependant-full-name"]').setValue('Adam Testovací')
    await wrapper.find('[data-test="dependant-editor"]').trigger('submit')
    await flushPromises()

    expect(mocks.createPersonDependant).toHaveBeenCalledWith(21, expect.objectContaining({
      existence_from: '2024-09-01',
    }))
  })

  it('u nového držitele ZTP/P vyžaduje den přiznání průkazu a pošle ho', async () => {
    mocks.createPersonDependant.mockResolvedValue(response())
    const wrapper = mountWithActions()
    await flushPromises()
    await wrapper.find('[data-test="add-dependant"]').trigger('click')

    const dates = wrapper.findAll('[data-test="dependant-editor"] input[type="date"]')
    await dates[0].setValue('2019-02-02')
    await wrapper.find('[data-test="dependant-full-name"]').setValue('Adam Testovací')
    expect(wrapper.find('[data-test="dependant-ztp-p-granted"]').exists()).toBe(false)
    await wrapper.find('[data-test="dependant-ztp-p"]').setValue(true)
    expect(wrapper.find('[data-test="dependant-ztp-p-granted-missing"]').exists()).toBe(true)

    await wrapper.find('[data-test="dependant-editor"]').trigger('submit')
    await flushPromises()
    expect(mocks.createPersonDependant).not.toHaveBeenCalled()
    expect(wrapper.find('[data-test="dependant-error"]').text())
      .toContain('payroll.people.dependants.ztp_p_grant.required')

    await wrapper.find('[data-test="dependant-ztp-p-granted-on"]').setValue('2026-05-12')
    await wrapper.find('[data-test="dependant-editor"]').trigger('submit')
    await flushPromises()
    expect(mocks.createPersonDependant).toHaveBeenCalledWith(21, expect.objectContaining({
      ztp_p: true,
      ztp_p_granted_on: '2026-05-12',
    }))
  })

  it('u nároku se ZTP/P před měsícem přiznání předem řekne, že se nárok rozdělí', async () => {
    const base = response()
    mocks.personDependants.mockResolvedValue(response({
      dependants: [{
        ...base.dependants[0],
        ztp_p: true,
        ztp_p_granted_on: '2026-05-12',
        ztp_p_double_from: '2026-06-01',
        claims: [],
      }],
    }))
    const wrapper = mountPanel()
    await flushPromises()
    await wrapper.find('tbody [aria-expanded]').trigger('click')
    await wrapper.find('[data-test="add-claim-7"]').trigger('click')
    await wrapper.find('[data-test="claim-effective-from"]').setValue('2026-01-01')

    expect(wrapper.find('[data-test="claim-ztp-p-split"]').exists()).toBe(true)
    await wrapper.find('[data-test="claim-effective-from"]').setValue('2026-06-01')
    expect(wrapper.find('[data-test="claim-ztp-p-split"]').exists()).toBe(false)
  })

  it('surfaces the API validation message instead of a generic failure', async () => {
    mocks.createPersonDependantClaim.mockRejectedValue({
      response: { data: { error: { code: 'validation_failed', message: 'Pořadí dítěte 1 už je obsazené.' } } },
    })
    const wrapper = mountPanel()
    await flushPromises()
    await wrapper.find('tbody [aria-expanded]').trigger('click')
    await wrapper.find('[data-test="add-claim-7"]').trigger('click')
    await wrapper.find('[data-test="dependant-editor"]').trigger('submit')
    await flushPromises()

    expect(wrapper.find('[data-test="dependant-error"]').text())
      .toContain('Pořadí dítěte 1 už je obsazené.')
  })

  it('dítě „N" skryje tvrzení, že nikdo jiný neuplatňuje, a pošle jinou osobu', async () => {
    mocks.createPersonDependantClaim.mockResolvedValue(response())
    const wrapper = mountPanel()
    await flushPromises()
    await wrapper.find('tbody [aria-expanded]').trigger('click')
    await wrapper.find('[data-test="add-claim-7"]').trigger('click')

    expect(wrapper.find('[data-test="claim-other-claimant-excluded"]').exists()).toBe(true)
    await wrapper.find('[data-test="claim-credit-status-claimed_by_other"]').trigger('change')

    expect(wrapper.find('[data-test="claim-other-claimant-excluded"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="claim-other-caregiver-required"]').exists()).toBe(true)
    await wrapper.find('[data-test="claim-caregiver-given-name"]').setValue('Petr')
    await wrapper.find('[data-test="claim-caregiver-family-name"]').setValue('Novák')
    await wrapper.find('[data-test="claim-caregiver-birth-date"]').setValue('1990-04-11')
    await wrapper.find('[data-test="claim-caregiver-birth-number"]').setValue(' 900411/0006 ')
    await wrapper.find('[data-test="claim-effective-from"]').setValue('2026-01-01')
    await wrapper.find('[data-test="dependant-editor"]').trigger('submit')
    await flushPromises()

    expect(mocks.createPersonDependantClaim).toHaveBeenCalledWith(21, 7, expect.objectContaining({
      credit_status: 'claimed_by_other',
      other_claimant_excluded: false,
      shared_household_confirmed: true,
      other_household_caregiver_status: 'present',
      other_caregiver_given_name: 'Petr',
      other_caregiver_family_name: 'Novák',
      other_caregiver_birth_date: '1990-04-11',
      other_caregiver_birth_number: '900411/0006',
      ztp_p: false,
    }))
  })

  it('u nároku „N" ukáže, že zvýhodnění uplatňuje jiná osoba', async () => {
    const base = response()
    base.dependants[0].claims[0] = {
      ...base.dependants[0].claims[0],
      credit_status: 'claimed_by_other',
      blockers: [],
    }
    mocks.personDependants.mockResolvedValue(base)
    const wrapper = mountPanel()
    await flushPromises()
    await wrapper.find('tbody [aria-expanded]').trigger('click')

    const claim = wrapper.find('[data-test="claim-91"]')
    expect(claim.text()).toContain('payroll.people.dependants.order_claimed_by_other')
    expect(claim.text()).toContain('payroll.people.dependants.credit_claimed_by_other')
  })

  describe('měsíc události podle § 35c odst. 10 ZDP', () => {
    function withChild(overrides: Partial<PayrollDependantsResponse['dependants'][number]>) {
      const base = response()
      base.dependants[0] = { ...base.dependants[0], ...overrides, claims: [] }
      mocks.personDependants.mockResolvedValue(base)
    }

    async function openNewClaim(props: { employmentStartsOn?: string } = {}) {
      mocks.createPersonDependantClaim.mockResolvedValue(response())
      const wrapper = mountPanel(true, props)
      await flushPromises()
      await wrapper.find('tbody [aria-expanded]').trigger('click')
      await wrapper.find('[data-test="add-claim-7"]').trigger('click')
      return wrapper
    }

    it('nárok u dřív narozeného dítěte předvyplní od měsíce nástupu a dítě bez nároku označí', async () => {
      withChild({ birth_date: '2015-05-12', existence_from: '2015-05-12' })
      const wrapper = await openNewClaim({ employmentStartsOn: '2026-12-14' })

      expect(wrapper.find('[data-test="no-claim-7"]').exists()).toBe(true)
      expect((wrapper.find('[data-test="claim-effective-from"]').element as HTMLInputElement).value)
        .toBe('01. 12. 2026')
    })

    it('dítě narozené 15. 5. má nárok předvyplněný od května', async () => {
      withChild({ birth_date: '2026-05-15', existence_from: '2026-05-15' })
      const wrapper = await openNewClaim()

      expect((wrapper.find('[data-test="claim-effective-from"]').element as HTMLInputElement).value)
        .toBe('01. 05. 2026')
      expect(wrapper.find('[data-test="claim-from-too-early"]').exists()).toBe(false)
      expect(wrapper.find('[data-test="claim-from-hint"]').exists()).toBe(true)

      await wrapper.find('[data-test="dependant-editor"]').trigger('submit')
      await flushPromises()
      expect(mocks.createPersonDependantClaim).toHaveBeenCalledWith(21, 7, expect.objectContaining({
        effective_from: '2026-05-01',
      }))
    })

    it('osvojené dítě dostane důvod osvojení a nárok od měsíce osvojení', async () => {
      withChild({ relation: 'child_adopted', existence_from: '2026-05-15' })
      const wrapper = await openNewClaim()

      expect((wrapper.find('[data-test="claim-effective-from"]').element as HTMLInputElement).value)
        .toBe('01. 05. 2026')
      await wrapper.find('[data-test="dependant-editor"]').trigger('submit')
      await flushPromises()
      expect(mocks.createPersonDependantClaim).toHaveBeenCalledWith(21, 7, expect.objectContaining({
        claim_reason: 'adoption',
        effective_from: '2026-05-01',
      }))
    })

    it('přestěhování v průběhu měsíce bez události začíná až dalším měsícem', async () => {
      withChild({ relation: 'child_of_spouse', existence_from: '2026-05-15' })
      const wrapper = await openNewClaim()

      expect((wrapper.find('[data-test="claim-effective-from"]').element as HTMLInputElement).value)
        .toBe('01. 06. 2026')
      await wrapper.find('[data-test="claim-effective-from"]').setValue('2026-05-01')
      expect(wrapper.find('[data-test="claim-from-too-early"]').exists()).toBe(true)
    })

    it('konec studia 15. 6. předvyplní konec nároku koncem června', async () => {
      withChild({ birth_date: '2004-03-03', existence_from: '2004-03-03', existence_to: '2026-06-15' })
      const wrapper = await openNewClaim()

      expect((wrapper.find('[data-test="claim-effective-to"]').element as HTMLInputElement).value)
        .toBe('30. 06. 2026')
      expect(wrapper.find('[data-test="claim-to-too-late"]').exists()).toBe(false)
      await wrapper.find('[data-test="claim-effective-to"]').setValue('2026-07-31')
      expect(wrapper.find('[data-test="claim-to-too-late"]').exists()).toBe(true)
    })
  })

  it('hides write actions without permission', async () => {
    const wrapper = mountPanel(false)
    await flushPromises()
    await wrapper.find('tbody [aria-expanded]').trigger('click')

    expect(wrapper.find('[data-test="add-claim-7"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="edit-dependant-7"]').exists()).toBe(false)
  })
})
