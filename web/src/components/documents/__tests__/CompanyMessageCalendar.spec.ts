import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import CompanyMessageCalendar from '../CompanyMessageCalendar.vue'
import type { CompanyMessageDeadlineCalendar } from '@/api/companyMessages'

const { deadlines } = vi.hoisted(() => ({ deadlines: vi.fn() }))

vi.mock('@/api/companyMessages', () => ({ companyMessagesPath: '/documents/messages', companyMessagesApi: { deadlines } }))
vi.mock('vue-i18n', async () => ({
  useI18n: () => ({ locale: { value: 'cs' }, t: (key: string) => key }),
}))

const calendarData: CompanyMessageDeadlineCalendar = {
  month: '2026-12',
  today: '2026-12-04',
  previous_month: null,
  next_month: '2027-02',
  items: [
    { id: 1, title: 'Starší dotaz', due_on: '2026-12-02' },
    { id: 2, title: 'Rozpis účetní', due_on: '2026-12-07' },
    { id: 3, title: 'Podklady klienta', due_on: '2026-12-07' },
  ],
}
const empty: CompanyMessageDeadlineCalendar = { ...calendarData, month: null, next_month: null, items: [] }

function mountCalendar() {
  return mount(CompanyMessageCalendar, {
    props: { supplierId: 1, refreshKey: 0, disabled: false },
    global: { stubs: { RouterLink: RouterLinkStub } },
  })
}

describe('CompanyMessageCalendar', () => {
  beforeEach(() => { deadlines.mockReset() })

  it('nabídne témata u vybraného dne a odliší prošlý termín', async () => {
    deadlines.mockResolvedValue(calendarData)
    const wrapper = mountCalendar()
    await flushPromises()

    const day = wrapper.get('button[aria-label*="workflow_overdue"]')
    expect(day.text()).toBe('2')
    expect(wrapper.findAllComponents(RouterLinkStub).map(link => link.props('to'))).toEqual([
      { path: '/documents/messages', query: { topic: 2 } },
      { path: '/documents/messages', query: { topic: 3 } },
    ])
    await day.trigger('click')
    expect(wrapper.getComponent(RouterLinkStub).text()).toBe('Starší dotaz')
    expect(wrapper.getComponent(RouterLinkStub).props('to')).toEqual({ path: '/documents/messages', query: { topic: 1 } })
    wrapper.unmount()
  })

  it('přepne na nejbližší další měsíc a stejný měsíc obnoví', async () => {
    deadlines.mockResolvedValueOnce(calendarData).mockResolvedValue({
      ...calendarData,
      month: '2027-02', previous_month: '2026-12', next_month: null,
      items: [{ id: 4, title: 'Únorový termín', due_on: '2027-02-14' }],
    })
    const wrapper = mountCalendar()
    await flushPromises()
    await wrapper.get('button[aria-label="company_messages.calendar.next"]').trigger('click')
    await flushPromises()

    expect(deadlines).toHaveBeenLastCalledWith('2027-02')
    expect(wrapper.text()).toContain('únor 2027')
    expect(wrapper.getComponent(RouterLinkStub).text()).toBe('Únorový termín')
    await wrapper.setProps({ refreshKey: 1 })
    await flushPromises()
    expect(deadlines).toHaveBeenCalledTimes(3)
    expect(deadlines).toHaveBeenLastCalledWith('2027-02')
    wrapper.unmount()
  })

  it('při přepnutí firmy skryje kalendář i výsledek starého požadavku', async () => {
    let finishPrevious: (result: CompanyMessageDeadlineCalendar) => void = () => undefined
    deadlines.mockImplementationOnce(() => new Promise(resolve => { finishPrevious = resolve })).mockResolvedValue(empty)
    const wrapper = mountCalendar()
    await wrapper.setProps({ supplierId: 2 })
    await flushPromises()
    finishPrevious(calendarData)
    await flushPromises()

    expect(wrapper.find('section').exists()).toBe(false)
    wrapper.unmount()
  })
})
