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
  write_tokens: { counted: false, tokens: 0, seats: 0, payroll_users: 0, companies: [], multi: [] },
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

  it('u licence s počtem uživatelů ukáže obsazená místa proti zaplaceným', async () => {
    m.licenseUsage.mockResolvedValue({ ...base, seats: 6, seats_licensed: 5 })
    const wrapper = mount(LicenseUsageOverview)
    await flushPromises()
    const value = wrapper.get('[data-licence-tile="seats"] dd')
    expect(value.text()).toBe('users.licence.seats_of:{"active":6,"licensed":5}')
    expect(value.classes()).toContain('text-danger-700')
    wrapper.unmount()
  })

  it('u účetní kanceláře rozdělí místa na uživatele jedné firmy a kancelář', async () => {
    m.licenseUsage.mockResolvedValue({
      ...base,
      accounting_office: true,
      seat_split: {
        single_company: { count: 2, tokens: 0, users: [user(11, 1), user(12, 1)] },
        office: { count: 3, tokens: 0, users: [user(21, 4), user(22, 2), user(23, 0)] },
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

  it('tokeny se zápisem ukáže po firmách a pro více firem i s příznakem Mezd', async () => {
    m.licenseUsage.mockResolvedValue({
      ...base,
      accounting_office: true,
      seat_split: {
        single_company: { count: 4, tokens: 2, users: [user(11, 1), user(12, 1)] },
        office: { count: 1, tokens: 1, users: [] },
      },
      write_tokens: {
        counted: true, tokens: 4, seats: 3, payroll_users: 1,
        companies: [{ supplier_id: 1, supplier_name: 'Synthetic A', tokens: 2, payroll: true }, { supplier_id: 2, supplier_name: 'Synthetic B', tokens: 1, payroll: false }],
        multi: [{ kind: 'api', id: 9, name: 'Synthetic client', user_name: 'Synthetic user', user_email: 'u@example.test', companies: 0, payroll: false }],
      },
    })
    const wrapper = mount(LicenseUsageOverview)
    await flushPromises()
    expect(wrapper.get('[data-licence-tile="write_tokens"]').text()).toContain('3')
    const section = wrapper.get('[data-licence-write-tokens]')
    expect(section.text()).toContain('users.licence.write_tokens_counted')
    expect(section.text()).toContain('users.licence.write_tokens_multi')
    expect(section.get('[data-licence-token-company="1"]').text()).toContain('users.licence.write_tokens_payroll')
    expect(section.get('[data-licence-token-company="2"]').text()).not.toContain('users.licence.write_tokens_payroll')
    expect(section.get('[data-licence-token-multi="9"]').text()).toContain('users.licence.write_tokens_all_companies')
    expect(wrapper.get('[data-licence-bucket="single_company"] [data-licence-bucket-tokens]').text()).toContain('{"n":2}')
    wrapper.unmount()
  })

  it('při vypnutém parametru ukáže nulu obsazených míst a skutečný počet tokenů', async () => {
    m.licenseUsage.mockResolvedValue({ ...base, write_tokens: {
      ...base.write_tokens, seats: 1, tokens: 2,
      companies: [{ supplier_id: 1, supplier_name: 'A', tokens: 2, payroll: false }],
    } })
    const wrapper = mount(LicenseUsageOverview)
    await flushPromises()
    expect(wrapper.get('[data-licence-tile="write_tokens"] dd').text()).toBe('0')
    expect(wrapper.get('[data-licence-write-tokens]').text()).toContain('users.licence.write_tokens_total:{"n":2}')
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
