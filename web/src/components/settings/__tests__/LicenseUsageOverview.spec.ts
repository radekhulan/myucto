import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const m = vi.hoisted(() => ({ licenseUsage: vi.fn() }))
vi.mock('@/api/admin', () => ({ adminApi: m }))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key}:${JSON.stringify(params)}` : key }),
}))
import LicenseUsageOverview from '../LicenseUsageOverview.vue'

const base = {
  active_users: 7,
  seats: 5,
  read_only: 2,
  payroll: { users: 1, employees: 12 },
  accounting_office: false,
  seat_split: null,
}

const user = (id: number, companies: number) => ({
  id, name: `Synthetic user ${id}`, email: `user${id}@example.test`,
  role: { id: 2, name: 'Účetní', type: 'staff' }, companies,
})

describe('Přehled licence', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('zobrazí počty míst, čtenářů a Mezd bez rozdělení mimo účetní kancelář', async () => {
    m.licenseUsage.mockResolvedValue(base)
    const wrapper = mount(LicenseUsageOverview)
    await flushPromises()
    expect(wrapper.get('[data-licence-tile="seats"]').text()).toContain('5')
    expect(wrapper.get('[data-licence-tile="read_only"]').text()).toContain('2')
    expect(wrapper.get('[data-licence-tile="payroll_users"]').text()).toContain('1')
    expect(wrapper.get('[data-licence-tile="payroll_employees"]').text()).toContain('12')
    expect(wrapper.text()).toContain('users.licence.active_users:{"n":7}')
    expect(wrapper.find('[data-licence-bucket]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('u účetní kanceláře rozdělí místa na uživatele jedné firmy a kancelář', async () => {
    m.licenseUsage.mockResolvedValue({
      ...base,
      accounting_office: true,
      seat_split: {
        single_company: { count: 2, users: [user(11, 1), user(12, 1)] },
        office: { count: 3, users: [user(21, 4), user(22, 2), user(23, 0)] },
      },
    })
    const wrapper = mount(LicenseUsageOverview)
    await flushPromises()
    const single = wrapper.get('[data-licence-bucket="single_company"]')
    const office = wrapper.get('[data-licence-bucket="office"]')
    expect(single.get('[data-licence-bucket-count]').text()).toBe('2')
    expect(office.get('[data-licence-bucket-count]').text()).toBe('3')
    expect(single.findAll('[data-licence-user]')).toHaveLength(2)
    expect(office.findAll('[data-licence-user]')).toHaveLength(3)
    expect(office.get('[data-licence-user="21"]').text()).toContain('user21@example.test')
    expect(office.get('[data-licence-user="21"]').text()).toContain('users.licence.companies:{"n":4}')
    expect(office.get('[data-licence-user="21"]').text()).toContain('Účetní')
    wrapper.unmount()
  })

  it('chybu načtení oznámí a obnovení načte přehled znovu', async () => {
    m.licenseUsage.mockRejectedValueOnce(new Error('network')).mockResolvedValueOnce(base)
    const wrapper = mount(LicenseUsageOverview)
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toBe('users.licence.load_failed')
    await wrapper.get('[data-licence-refresh]').trigger('click')
    await flushPromises()
    expect(m.licenseUsage).toHaveBeenCalledTimes(2)
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    expect(wrapper.get('[data-licence-tile="seats"]').text()).toContain('5')
    wrapper.unmount()
  })
})
