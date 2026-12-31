import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const m = vi.hoisted(() => ({ duties: vi.fn(), prepareBulk: vi.fn(), canWrite: true }))

vi.mock('@/api/payrollHealthNotifications', () => ({
  payrollHealthNotificationApi: { duties: m.duties, prepareBulkNotification: m.prepareBulk },
}))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => m.canWrite }) }))
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({
    t: (key: string, parameters?: Record<string, string | number>) =>
      parameters ? `${key} ${Object.values(parameters).join(' ')}` : key,
    te: () => false,
    locale: { value: 'cs' },
  }),
}))

import PayrollHealthMissingNoticesCard from '../PayrollHealthMissingNoticesCard.vue'

function duty(id: string, insurer: string, overrides: Record<string, unknown> = {}) {
  return {
    id,
    employee_id: 7,
    full_name: `Osoba ${id}`,
    label: 'Nástup',
    kind: 'employment_start',
    insurer_code: insurer,
    occurred_on: '2020-12-01',
    reported_by_employer: true,
    deadline: { due_on: '2020-12-09' },
    change_code: { documented: true, code: 'P', reason: null },
    channel: { insurer_code: insurer, insurer_name: `Pojišťovna ${insurer}` },
    notification_status: null,
    ...overrides,
  }
}

function page(items: unknown[], overrides: Record<string, unknown> = {}) {
  return { items, total: items.length, unresolved_employments: [], ...overrides }
}

async function render() {
  const wrapper = mount(PayrollHealthMissingNoticesCard, {
    props: { period: '2020-12', environment: 'test' },
    global: { stubs: { RouterLink: { props: ['to'], template: '<a :data-person="to.query?.person" :data-to="to"><slot /></a>' } } },
  })
  await flushPromises()
  return wrapper
}

describe('PayrollHealthMissingNoticesCard', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.canWrite = true
  })

  it('ukáže chybějící oznámení po pojišťovnách a připraví je všem najednou', async () => {
    m.duties.mockResolvedValueOnce(page([
      duty('a', '207'),
      duty('b', '111'),
      duty('c', '111', { deadline: { due_on: '2999-01-01' } }),
      duty('d', '111', { notification_status: 'accepted' }),
      duty('e', '111', { handled_by_predecessor: true }),
    ])).mockResolvedValue(page([duty('a', '207', { notification_status: 'prepared' })]))
    m.prepareBulk.mockResolvedValue({})
    const wrapper = await render()

    expect(wrapper.get('[data-test="health-missing-summary"]').text()).toContain('missing.summary 3')
    expect(wrapper.get('[data-test="health-missing-summary"]').text()).toContain('missing.overdue 2')
    expect(wrapper.get('[data-test="health-missing-insurer-111"]').text()).not.toContain('Osoba d')

    expect(wrapper.get('[data-test="health-missing-insurer-207"] a').attributes('data-person')).toBe('7')

    await wrapper.get('[data-test="health-missing-prepare"]').trigger('click')
    await flushPromises()

    expect(m.prepareBulk.mock.calls).toEqual([
      ['2020-12', '111', 'test', false, ['b', 'c']],
      ['2020-12', '207', 'test', false, ['a']],
    ])
    expect(wrapper.emitted('prepared')).toHaveLength(1)
    expect(wrapper.get('[data-test="health-missing-waiting"]').text()).toContain('missing.waiting 1')
  })

  it('chyba u jedné pojišťovny nezastaví ostatní a zůstane vypsaná', async () => {
    m.duties.mockResolvedValue(page([duty('a', '111'), duty('b', '207')]))
    m.prepareBulk.mockRejectedValueOnce({
      isAxiosError: true,
      response: { data: { error: { code: 'zp_payer_number_missing', message: 'Chybí číslo plátce.' } } },
    }).mockResolvedValueOnce({})
    const wrapper = await render()
    await wrapper.get('[data-test="health-missing-prepare"]').trigger('click')
    await flushPromises()

    expect(m.prepareBulk).toHaveBeenCalledTimes(2)
    expect(wrapper.get('[data-test="health-missing-failures"]').text()).toContain('Pojišťovna 111')
    expect(wrapper.get('[data-test="health-missing-failures"] a').attributes('data-to')).toBe('/payroll/settings?tab=institutions')
  })

  it('načte všechny stránky a bez práva zápisu nenabídne přípravu', async () => {
    m.canWrite = false
    m.duties
      .mockResolvedValueOnce(page([duty('a', '111')], { total: 2 }))
      .mockResolvedValueOnce(page([duty('b', '111')], { total: 2 }))
    const wrapper = await render()

    expect(m.duties).toHaveBeenLastCalledWith('2020-12', expect.objectContaining({ offset: 1 }))
    expect(wrapper.text()).toContain('Osoba b')
    expect(wrapper.find('[data-test="health-missing-prepare"]').exists()).toBe(false)
  })

  it('kód bez doložení do hromadné přípravy nepustí a bez povinností se karta neukáže', async () => {
    m.duties.mockResolvedValueOnce(page([
      duty('a', '111', { change_code: { documented: false, code: null, reason: 'x' } }),
    ]))
    const wrapper = await render()
    expect(wrapper.text()).toContain('missing.manual')
    expect(wrapper.find('[data-test="health-missing-prepare"]').exists()).toBe(false)

    m.duties.mockResolvedValueOnce(page([]))
    await wrapper.setProps({ period: '2021-01' })
    await flushPromises()
    expect(wrapper.find('[data-test="health-missing-notices"]').exists()).toBe(false)
  })
})
