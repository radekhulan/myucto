import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { reactive } from 'vue'

const m = vi.hoisted(() => ({
  candidates: vi.fn(),
  complete: vi.fn(),
  canWrite: vi.fn(() => true),
  supplier: { currentSupplierId: 1 },
}))

vi.mock('@/api/payroll', () => ({
  payrollApi: {
    registrationCompletionCandidates: m.candidates,
    completeRegistrationProfiles: m.complete,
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

import PayrollRegistrationCompletionPanel from '@/pages/payroll/PayrollRegistrationCompletionPanel.vue'

function candidate(overrides: Record<string, unknown> = {}) {
  return {
    employment_id: 5,
    employee_id: 9,
    employee_name: 'Syntetická Osoba',
    code: 'OS-1',
    relation_type: 'employment',
    status: 'active',
    start_date: '2026-02-15',
    end_date: null,
    profile_status: 'verified',
    profile_effective_on: '2026-02-15',
    completion_event_id: null,
    completion_effective_on: null,
    completion_submission_id: null,
    completion_submission_status: null,
    ...overrides,
  }
}

function mountPanel() {
  return mount(PayrollRegistrationCompletionPanel, {
    props: { environment: 'test' },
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

describe('PayrollRegistrationCompletionPanel', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.supplier = reactive({ currentSupplierId: 1 })
    m.canWrite.mockReturnValue(true)
    m.candidates.mockResolvedValue({
      today: '2026-09-26',
      items: [
        candidate(),
        candidate({
          employment_id: 6,
          employee_name: 'Bez Profilu',
          profile_status: null,
          end_date: '2026-06-30',
        }),
      ],
    })
  })

  it('lets only relationships with a verified A1 profile be selected and links the rest to the profile', async () => {
    const wrapper = mountPanel()
    await flushPromises()

    expect(m.candidates).toHaveBeenCalledWith('test')
    const ready = wrapper.get('[data-test="registration-completion-select-5"]').element as HTMLInputElement
    const missing = wrapper.get('[data-test="registration-completion-select-6"]').element as HTMLInputElement
    expect(ready.disabled).toBe(false)
    expect(missing.disabled).toBe(true)
    expect(wrapper.get('[data-test="registration-completion-profile-6"]').text())
      .toContain('payroll.registrationCompletion.profile.missing')
    expect(JSON.parse(wrapper.get('[data-test="registration-completion-open-6"]').attributes('data-to') ?? '{}'))
      .toEqual({
        name: 'payroll-people',
        query: { person: '9', employment: '6', panel: 'registration', environment: 'test' },
      })
  })

  it('submits the selected relationships with the chosen scope and shows per-row failures', async () => {
    m.complete.mockResolvedValue({
      effective_on: '2026-09-26',
      completion: 'minimal',
      results: [{
        employment_id: 5,
        status: 'failed',
        event_id: null,
        submission_id: null,
        created: false,
        code: 'registration_a3_completion_profile_incomplete',
        message: 'Profil registrace (A1) není úplný.',
      }],
    })
    const wrapper = mountPanel()
    await flushPromises()

    const submit = wrapper.get('[data-test="registration-completion-submit"]')
    expect(submit.attributes('disabled')).toBeDefined()
    await wrapper.get('[data-test="registration-completion-select-5"]').setValue(true)
    await wrapper.get('[data-test="registration-completion-mode"]').setValue('minimal')
    await submit.trigger('click')
    await flushPromises()

    expect(m.complete).toHaveBeenCalledWith({
      environment: 'test',
      employment_ids: [5],
      completion: 'minimal',
      effective_on: '2026-09-26',
    })
    expect(wrapper.get('[data-test="registration-completion-failure-5"]').text())
      .toContain('Profil registrace (A1) není úplný.')
    expect(wrapper.get('[data-test="registration-completion-success"]').text())
      .toContain('"failed":1')
    expect(wrapper.get('[data-test="registration-completion-success"]').attributes('role')).toBe('alert')
    expect(wrapper.find('[data-test="registration-completion-queue-link"]').exists()).toBe(false)
  })

  it('pojmenuje každý stav podání z databázového výčtu, neznámý jako jiný stav', async () => {
    const statuses = [
      'draft', 'validated', 'prepared', 'ready', 'submitted', 'processing', 'accepted',
      'partially_accepted', 'rejected', 'waiting_for_identity', 'correction_required',
      'superseded', 'cancelled_in_time',
    ]
    m.candidates.mockResolvedValue({
      today: '2026-09-26',
      items: [...statuses, 'future_status'].map((status, index) => candidate({
        employment_id: 100 + index,
        completion_submission_id: 200 + index,
        completion_submission_status: status,
      })),
    })
    const wrapper = mountPanel()
    await flushPromises()
    await wrapper.get('[data-test="registration-completion-show-all"]').setValue(true)
    await flushPromises()

    const text = wrapper.text()
    for (const status of statuses) {
      expect(text).toContain(`payroll.registrationCompletion.state.${status}`)
    }
    expect(text).not.toContain('payroll.registrationCompletion.state.future_status')
    expect(text.split('payroll.registrationCompletion.state.other')).toHaveLength(2)
  })

  it('neukryje připravené dohlášení a navede do fronty ve stejném prostředí', async () => {
    m.candidates.mockResolvedValue({
      today: '2026-09-26',
      items: [
        candidate({ completion_submission_id: 61, completion_submission_status: 'ready' }),
        candidate({ employment_id: 6, completion_submission_id: 62, completion_submission_status: 'submitted' }),
      ],
    })
    const wrapper = mountPanel()
    await flushPromises()

    expect((wrapper.get('[data-test="registration-completion-select-5"]').element as HTMLInputElement).disabled)
      .toBe(true)
    expect(JSON.parse(wrapper.get('[data-test="registration-completion-ready-queue-5"]').attributes('data-to')!))
      .toEqual({ name: 'payroll-submissions-tab', params: { tab: 'queue' }, query: { environment: 'test' } })
    expect(wrapper.find('[data-test="registration-completion-select-6"]').exists()).toBe(false)
  })

  it('při návratu k nevyřízeným vynechá skryté vztahy předchozího programu', async () => {
    m.candidates.mockResolvedValue({
      today: '2026-12-29',
      items: [candidate(), candidate({ employment_id: 6, predecessor_reason: 'registration' })],
    })
    m.complete.mockResolvedValue({ results: [{ employment_id: 5, status: 'prepared' }] })
    const wrapper = mountPanel()
    await flushPromises()
    const toggle = wrapper.get('[data-test="registration-completion-show-all"]')
    await toggle.setValue(true)
    await wrapper.get('[data-test="registration-completion-select-all"]').setValue(true)
    await toggle.setValue(false)
    await wrapper.get('[data-test="registration-completion-submit"]').trigger('click')
    expect(m.complete).toHaveBeenCalledWith(expect.objectContaining({ employment_ids: [5] }))
  })

  it('při přepnutí firmy zahodí pozdní odpověď předchozí firmy', async () => {
    let finish!: (value: unknown) => void
    m.candidates.mockReturnValueOnce(new Promise(resolve => { finish = resolve }))
    const wrapper = mountPanel()
    m.supplier.currentSupplierId = 2
    await flushPromises()
    finish({ today: '2026-12-29', items: [candidate({ employment_id: 77 })] })
    await flushPromises()
    expect(wrapper.find('[data-test="registration-completion-row-77"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="registration-completion-row-5"]').exists()).toBe(true)
  })

  it('připraví i více než 200 vztahů po částech, po validaci zůstanou vybrané jen chybné', async () => {
    const items = Array.from({ length: 203 }, (_, index) => candidate({ employment_id: index + 1 }))
    m.candidates.mockResolvedValue({ today: '2026-12-29', items })
    m.complete.mockImplementation(({ employment_ids }: { employment_ids: number[] }) => ({
      results: employment_ids.map(id => ({ employment_id: id, status: id === 202 ? 'failed' : 'prepared' })),
    }))
    const wrapper = mountPanel()
    await flushPromises()
    await wrapper.get('[data-test="registration-completion-select-all"]').setValue(true)
    await wrapper.get('[data-test="registration-completion-submit"]').trigger('click')
    await flushPromises()
    expect(m.complete.mock.calls.map(([payload]) => payload.employment_ids.length)).toEqual([200, 3])
    expect(wrapper.get('[data-test="registration-completion-success"]').text()).toContain('"prepared":202')
    await wrapper.get('[data-test="registration-completion-submit"]').trigger('click')
    expect(m.complete).toHaveBeenLastCalledWith(expect.objectContaining({ employment_ids: [202] }))
  })

  it('převzatá firma: dohlášení vyřízená předchozím programem skryje, na přepnutí je ukáže s odkazem na podání', async () => {
    m.candidates.mockResolvedValue({
      today: '2026-09-26',
      items: [
        candidate({
          employment_id: 7,
          profile_status: null,
          predecessor_reason: 'registration',
          predecessor_submission_id: 122,
          predecessor_submitted_at: '2026-04-29 07:41:28',
          predecessor_action: 'A3',
          predecessor_program: 'PAMICA',
        }),
        candidate({ employment_id: 8, profile_status: null, predecessor_reason: 'deadline' }),
        candidate({ employment_id: 9, profile_status: null }),
      ],
    })
    const wrapper = mountPanel()
    await flushPromises()

    expect(wrapper.find('[data-test="registration-completion-row-7"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="registration-completion-row-8"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="registration-completion-row-9"]').exists()).toBe(true)
    expect(wrapper.get('[data-test="registration-completion-filter"]').text()).toContain('"pending":1')

    await wrapper.get('[data-test="registration-completion-show-all"]').setValue(true)
    expect(wrapper.get('[data-test="registration-completion-predecessor-7"]').text())
      .toContain('payroll.registrationCompletion.predecessor.badge')
    expect(JSON.parse(wrapper.get('[data-test="registration-completion-predecessor-link-7"]').attributes('data-to') ?? '{}'))
      .toEqual({
        name: 'payroll-submissions-tab',
        params: { tab: 'jmhz' },
        query: { external: '122' },
        hash: '#external-submissions',
      })
    expect(wrapper.get('[data-test="registration-completion-predecessor-8"]').text())
      .toContain('payroll.registrationCompletion.predecessor.deadline')
    expect(wrapper.find('[data-test="registration-completion-predecessor-9"]').exists()).toBe(false)
  })

  it('když nic nechybí, řekne to a nechá ukázat všechny vztahy', async () => {
    m.candidates.mockResolvedValue({
      today: '2026-09-26',
      items: [candidate({ predecessor_reason: 'deadline' })],
    })
    const wrapper = mountPanel()
    await flushPromises()

    expect(wrapper.find('[data-test="registration-completion-nothing-pending"]').exists()).toBe(true)
    await wrapper.get('[data-test="registration-completion-show-all"]').setValue(true)
    const select = wrapper.get('[data-test="registration-completion-select-5"]').element as HTMLInputElement
    expect(select.disabled).toBe(false)
  })
})
