import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { reactive } from 'vue'

const m = vi.hoisted(() => ({
  candidates: vi.fn(),
  prepare: vi.fn(),
  defaults: vi.fn(),
  options: vi.fn(async (): Promise<unknown> => ({ education_levels: [{ code: 'M', label: 'Maturita' }] })),
  canWrite: vi.fn(() => true),
  supplier: { currentSupplierId: 1 },
  query: {} as Record<string, string>,
}))

vi.mock('vue-router', () => ({
  useRoute: () => ({ query: m.query }),
}))

vi.mock('@/api/payroll', () => ({
  payrollApi: {
    registrationA1Candidates: m.candidates,
    prepareRegistrationA1Batch: m.prepare,
    setRegistrationA1Defaults: m.defaults,
  },
}))

vi.mock('@/composables/usePayrollJmhzOptions', () => ({
  loadPayrollJmhzOptions: m.options,
}))

vi.mock('@/components/payroll/CzIscoPicker.vue', () => ({
  default: {
    props: ['modelValue'],
    emits: ['update:modelValue'],
    template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
  },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ canWrite: m.canWrite }),
}))

vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => m.supplier,
}))

vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({
    t: (key: string, params?: Record<string, unknown>) =>
      params ? `${key}:${JSON.stringify(params)}` : key,
    locale: { value: 'cs' },
  }),
}))

import PayrollRegistrationA1BatchPanel from '@/pages/payroll/PayrollRegistrationA1BatchPanel.vue'

function candidate(overrides: Record<string, unknown> = {}) {
  return {
    employment_id: 5,
    employee_id: 9,
    employee_name: 'Syntetická Osoba',
    code: 'OS-1',
    relation_type: 'employment',
    status: 'planned',
    start_date: '2026-11-16',
    end_date: null,
    profile_status: 'verified',
    complete: true,
    problems: [],
    after_pre_registration: false,
    deadline: { earliest_registration_on: '2026-10-17', due_on: '2026-11-16', derived: true, overdue: false },
    warnings: [],
    ...overrides,
  }
}

function mountPanel() {
  return mount(PayrollRegistrationA1BatchPanel, {
    props: { environment: 'test' },
    global: {
      stubs: {
        RouterLink: {
          props: ['to'],
          template: '<a :data-to="JSON.stringify(to)"><slot /></a>',
        },
        DateInput: {
          props: ['modelValue'],
          template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
        },
      },
    },
  })
}

describe('PayrollRegistrationA1BatchPanel', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.supplier = reactive({ currentSupplierId: 1 })
    m.query = {}
    m.canWrite.mockReturnValue(true)
    m.candidates.mockResolvedValue({
      from: '2026-11-01',
      to: '2026-12-31',
      today: '2026-11-11',
      items: [
        candidate(),
        candidate({
          employment_id: 6,
          employee_name: 'Neúplný Profil',
          relation_type: 'dpp',
          profile_status: 'draft',
          complete: false,
          problems: [{ field: 'employment.profession_code', code: 'missing', message: 'Profese chybí.' }],
          deadline: { earliest_registration_on: '2026-10-01', due_on: '2026-11-02', derived: true, overdue: true },
          warnings: [{ code: 'duplicate_dpp', employment_id: 4, employment_code: 'DPP-1', message: 'x' }],
        }),
      ],
    })
  })

  it('offers only complete profiles and shows what is missing, the deadline and the duplicate warning', async () => {
    const wrapper = mountPanel()
    await flushPromises()

    expect(m.candidates).toHaveBeenCalledWith('test', {})
    const ready = wrapper.get('[data-test="registration-a1-select-5"]').element as HTMLInputElement
    const draft = wrapper.get('[data-test="registration-a1-select-6"]').element as HTMLInputElement
    expect(ready.disabled).toBe(false)
    expect(draft.disabled).toBe(true)
    expect(wrapper.get('[data-test="registration-a1-problems-6"]').text()).toContain('Profese chybí.')
    expect(wrapper.get('[data-test="registration-a1-deadline-6"]').text())
      .toContain('payroll.registrationA1.deadline.overdue')
    expect(wrapper.get('[data-test="registration-a1-warning-6"]').text())
      .toContain('payroll.registrationA1.warning.duplicate_dpp')
    expect(JSON.parse(wrapper.get('[data-test="registration-a1-open-6"]').attributes('data-to') ?? '{}'))
      .toEqual({
        name: 'payroll-people',
        query: { person: '9', employment: '6', panel: 'registration', environment: 'test' },
      })
  })

  it('prepares the selected relationships and reports each result', async () => {
    m.prepare.mockResolvedValue({
      results: [{
        employment_id: 5,
        status: 'prepared',
        submission_id: 77,
        agenda_code: 'REGZEC25',
        created: true,
        code: null,
        message: null,
      }],
    })
    const wrapper = mountPanel()
    await flushPromises()

    await wrapper.get('[data-test="registration-a1-select-5"]').setValue(true)
    await wrapper.get('[data-test="registration-a1-submit"]').trigger('click')
    await flushPromises()

    expect(m.prepare).toHaveBeenCalledWith({ environment: 'test', employment_ids: [5] })
    expect(JSON.parse(wrapper.get('[data-test="registration-a1-queue-link"]').attributes('data-to')!))
      .toMatchObject({ params: { tab: 'queue' }, query: { environment: 'test' } })
    expect(wrapper.get('[data-test="registration-a1-result-5"]').text())
      .toContain('payroll.registrationA1.result.prepared')
    expect(m.candidates).toHaveBeenCalledTimes(2)
  })

  /*
   * Nástup 1. 1. 2027 viděný 11. 11. 2026: přihlášku jde podat nejdřív osm
   * dnů před nástupem. Řádek řekne od kdy a k přípravě se zatím nenabídne.
   */
  it('u budoucího nástupu řekne, od kdy půjde přihlášku podat, a zatím ji nenabídne', async () => {
    m.candidates.mockResolvedValue({
      from: '2026-11-01',
      to: '2027-01-31',
      today: '2026-11-11',
      items: [
        candidate({
          employment_id: 7,
          start_date: '2027-01-01',
          deadline: {
            earliest_registration_on: '2026-12-24',
            due_on: '2027-01-01',
            derived: true,
            overdue: false,
            too_early: true,
          },
        }),
      ],
    })
    const wrapper = mountPanel()
    await flushPromises()

    const deadline = wrapper.get('[data-test="registration-a1-deadline-7"]').text()
    expect(deadline).toContain('payroll.registrationA1.deadline.from')
    expect(deadline).toContain('24. 12. 2026')
    expect(deadline).toContain('01. 01. 2027')
    expect((wrapper.get('[data-test="registration-a1-select-7"]').element as HTMLInputElement).disabled)
      .toBe(true)
    expect((wrapper.get('[data-test="registration-a1-select-all"]').element as HTMLInputElement).disabled)
      .toBe(true)
  })

  it('explains a draft profile that has nothing left to complete', async () => {
    m.candidates.mockResolvedValue({
      from: '2026-11-01',
      to: '2026-12-31',
      today: '2026-11-11',
      items: [candidate(), candidate({ employment_id: 6, profile_status: 'draft', complete: false })],
    })
    const wrapper = mountPanel()
    await flushPromises()
    expect(wrapper.get('[data-test="registration-a1-unsaved-6"]').text())
      .toBe('payroll.registrationA1.draft_ready_to_save')
    expect(wrapper.find('[data-test="registration-a1-unsaved-5"]').exists()).toBe(false)
  })

  it('sets shared A1 defaults for incomplete profiles in the period and reloads the list', async () => {
    m.defaults.mockResolvedValue({
      results: [{ employment_id: 6, status: 'verified', changed: ['employment.position_name'], message: null, problems: [] }],
      counts: { verified: 1, draft: 0, skipped: 0, failed: 0 },
    })
    const wrapper = mountPanel()
    await flushPromises()

    expect(wrapper.get('[data-test="registration-a1-defaults"]').text()).toContain('"count":1')
    await wrapper.get('[data-test="registration-a1-defaults-toggle"]').trigger('click')
    await wrapper.get('[data-test="registration-a1-defaults-position"]').setValue('Promotér')
    await wrapper.get('[data-test="registration-a1-defaults-apply"]').trigger('submit')
    await flushPromises()

    expect(m.defaults).toHaveBeenCalledWith({
      employment_ids: [6],
      defaults: {
        work_mode_code: '1',
        continuous_operation: false,
        workplace_city: null,
        position_name: 'Promotér',
        leadership: false,
        profession_code: null,
        highest_education_code: null,
      },
      overwrite: false,
      split_house_number: true,
    })
    expect(m.candidates).toHaveBeenCalledTimes(2)
    expect(wrapper.get('[data-test="registration-a1-defaults-result"]').text()).toContain('"verified":1')
  })

  it('nastaví profesi a vzdělání jen vybraným lidem', async () => {
    m.candidates.mockResolvedValue({
      from: '2026-12-01',
      to: '2027-01-31',
      items: [6, 7, 8].map(id => candidate({ employment_id: id, profile_status: 'draft', complete: false })),
    })
    m.defaults.mockResolvedValue({ results: [], counts: { verified: 2, draft: 0, skipped: 0, failed: 0 } })
    const wrapper = mountPanel()
    await flushPromises()
    await wrapper.get('[data-test="registration-a1-defaults-toggle"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="registration-a1-defaults-profession"]').setValue('41100')
    await wrapper.get('[data-test="registration-a1-defaults-education"]').setValue('M')
    await wrapper.get('[data-test="registration-a1-defaults-target-7"]').setValue(false)
    await wrapper.get('[data-test="registration-a1-defaults-apply"]').trigger('submit')
    await flushPromises()

    expect(m.defaults).toHaveBeenCalledWith(expect.objectContaining({
      employment_ids: [6, 8],
      defaults: expect.objectContaining({ profession_code: '41100', highest_education_code: 'M' }),
    }))

    await wrapper.get('[data-test="registration-a1-defaults-targets-all"]').setValue(true)
    await wrapper.get('[data-test="registration-a1-defaults-targets-all"]').setValue(false)
    expect(wrapper.get('[data-test="registration-a1-defaults-apply"]').attributes('disabled')).toBeDefined()
  })

  it('výpadek číselníku vzdělání řekne ve formuláři', async () => {
    m.options.mockResolvedValueOnce(null)
    const wrapper = mountPanel()
    await flushPromises()
    await wrapper.get('[data-test="registration-a1-defaults-toggle"]').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('payroll.registrationA1.defaults.education_failed')
  })

  it('rozdělí 201 vztahů 200 lidí a po výpadku zopakuje pouze zbývající nebo vadné vztahy', async () => {
    const items = Array.from({ length: 201 }, (_, index) => candidate({
      employment_id: index + 1, employee_id: Math.min(200, index + 1), code: 'PP-' + (index + 1),
    }))
    const scope = { from: '2026-12-01', to: '2027-01-31' }
    m.candidates.mockResolvedValueOnce({ ...scope, items })
      .mockResolvedValue({ ...scope, items: items.filter(item => [2, 201].includes(item.employment_id)) })
    m.prepare.mockImplementationOnce(({ employment_ids }: { employment_ids: number[] }) => ({
      results: employment_ids.map(id => ({
        employment_id: id, status: id === 2 ? 'skipped' : 'prepared', code: null, message: 'Doplňte profesi.',
      })),
    })).mockRejectedValueOnce(new Error('timeout'))
    const wrapper = mountPanel()
    await flushPromises()
    await wrapper.get('[data-test="registration-a1-select-all"]').setValue(true)
    await wrapper.get('[data-test="registration-a1-submit"]').trigger('click')
    await flushPromises()
    expect(m.prepare.mock.calls.map(([payload]) => payload.employment_ids.length)).toEqual([200, 1])
    expect(wrapper.get('[data-test="registration-a1-error"]').text()).not.toBe('')
    expect(wrapper.get('[data-test="registration-a1-result-2"]').text()).toContain('Doplňte profesi.')
    expect(wrapper.get('[data-test="registration-a1-result-200"]').text()).toContain('PP-200')
    m.prepare.mockResolvedValueOnce({ results: [2, 201].map(id => ({ employment_id: id, status: 'prepared' })) })
    await wrapper.get('[data-test="registration-a1-submit"]').trigger('click')
    await flushPromises()
    expect(m.prepare).toHaveBeenLastCalledWith({ environment: 'test', employment_ids: [2, 201] })
  })

  it('po změně firmy zruší navazující dávky a nepřenese údaje z rozpracovaného formuláře', async () => {
    let finish!: (value: unknown) => void
    const items = Array.from({ length: 201 }, (_, i) => candidate({
      employment_id: i + 1, profile_status: 'draft', complete: false,
    }))
    m.candidates.mockResolvedValueOnce({ from: '2026-12-01', to: '2027-01-31', items })
    m.defaults.mockReturnValueOnce(new Promise(resolve => { finish = resolve }))
    const wrapper = mountPanel()
    await flushPromises()
    await wrapper.get('[data-test="registration-a1-defaults-toggle"]').trigger('click')
    await wrapper.get('[data-test="registration-a1-defaults-position"]').setValue('Původní firma')
    await wrapper.get('[data-test="registration-a1-defaults-apply"]').trigger('submit')
    m.supplier.currentSupplierId = 2
    await flushPromises()
    finish({
      results: items.slice(0, 200).map(({ employment_id }) => ({ employment_id, status: 'verified' })),
      counts: { verified: 200 },
    })
    await flushPromises()
    expect(m.defaults).toHaveBeenCalledTimes(1)
    expect(m.candidates).toHaveBeenCalledTimes(2)
    expect(wrapper.find('[data-test="registration-a1-defaults-result"]').exists()).toBe(false)
    await wrapper.get('[data-test="registration-a1-defaults-toggle"]').trigger('click')
    expect((wrapper.get('[data-test="registration-a1-defaults-position"]').element as HTMLInputElement).value).toBe('')
  })

  it('po selhání načtení nového prostředí nedovolí použití profilů z předchozího prostředí', async () => {
    const wrapper = mountPanel()
    await flushPromises()
    m.candidates.mockRejectedValueOnce(new Error('timeout'))
    await wrapper.setProps({ environment: 'production' })
    await flushPromises()
    expect(wrapper.find('[data-test="registration-a1-row-5"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="registration-a1-defaults"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="registration-a1-empty"]').exists()).toBe(false)
  })

  it('po změně zadaného období nepracuje s původním výběrem před obnovením seznamu', async () => {
    const wrapper = mountPanel()
    await flushPromises()
    await wrapper.get('[data-test="registration-a1-select-5"]').setValue(true)
    await wrapper.get('[data-test="registration-a1-to"]').setValue('2027-01-31')
    expect(wrapper.get('[data-test="registration-a1-submit"]').attributes('disabled')).toBeDefined()
    expect(wrapper.find('[data-test="registration-a1-defaults"]').exists()).toBe(false)
    await wrapper.get('[data-test="registration-a1-reload"]').trigger('click')
    await flushPromises()
    expect(m.candidates).toHaveBeenLastCalledWith('test', { from: '2026-11-01', to: '2027-01-31' })
  })

  it('neoznačí prázdnou odpověď za úspěch a po obnovení zachová nedoložený vztah', async () => {
    m.prepare.mockResolvedValueOnce({ results: [] })
    const wrapper = mountPanel()
    await flushPromises()
    await wrapper.get('[data-test="registration-a1-select-5"]').setValue(true)
    await wrapper.get('[data-test="registration-a1-submit"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="registration-a1-success"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="registration-a1-error"]').text()).toContain('payroll.registrationA1.submit_failed')
    expect(wrapper.get('[data-test="registration-a1-submit"]').attributes('disabled')).toBeUndefined()
  })

  it('hides shared A1 defaults without write permission', async () => {
    m.canWrite.mockReturnValue(false)
    const wrapper = mountPanel()
    await flushPromises()
    expect(wrapper.find('[data-test="registration-a1-defaults"]').exists()).toBe(false)
  })

  it('opens on the period from the link (period=YYYY-MM)', async () => {
    m.query = { period: '2026-02' }
    mountPanel()
    await flushPromises()
    expect(m.candidates).toHaveBeenCalledWith('test', { from: '2026-02-01', to: '2026-02-28' })
  })

  it('prefers explicit from and to in the link and ignores malformed values', async () => {
    m.query = { from: '2026-12-01', to: 'konec', period: '2026-11' }
    mountPanel()
    await flushPromises()
    expect(m.candidates).toHaveBeenCalledWith('test', { from: '2026-12-01', to: '2026-11-30' })
  })
})
