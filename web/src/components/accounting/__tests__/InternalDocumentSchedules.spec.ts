import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const m = vi.hoisted(() => ({
  list: vi.fn(),
  candidates: vi.fn(),
  generate: vi.fn(),
  update: vi.fn(),
  dismissCandidate: vi.fn(),
  toastSuccess: vi.fn(),
  toastError: vi.fn(),
  canWrite: vi.fn(),
}))

vi.mock('@/api/internalDocuments', () => ({
  internalDocumentSchedulesApi: {
    list: m.list, candidates: m.candidates, generate: m.generate, update: m.update, dismissCandidate: m.dismissCandidate,
  },
}))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: m.canWrite }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.toastSuccess, error: m.toastError }) }))
vi.mock('@/composables/useFormat', () => ({ formatDate: (v: string) => v, formatMoney: (v: number) => `${v} Kč` }))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key}:${JSON.stringify(params)}` : key }),
}))

import InternalDocumentSchedules from '../InternalDocumentSchedules.vue'
import InternalDocumentScheduleModal from '../InternalDocumentScheduleModal.vue'

const stubs = { global: { stubs: { RouterLink: { template: '<a><slot /></a>' } } } }

function schedule(overrides: Record<string, unknown> = {}) {
  return {
    id: 3, name: 'Syntetické nájemné', frequency: 'monthly', day_of_month: 31, starts_on: '2099-01-01', ends_on: null,
    mode: 'post', status: 'active', finished: false, next_on: '2099-02-28', next_title: 'Nájem 02/2099',
    last_error: null, amount: 1500, occurrence_count: 1, source_document_id: null,
    template: { kind: 'other', title: 'Nájem 01/2099', lines: [] }, occurrences: [],
    ...overrides,
  }
}

function candidate() {
  return {
    signature: 'a'.repeat(40), label: 'Syntetické nájemné', run: 4, months: ['2099-01', '2099-02', '2099-03', '2099-04'],
    accounts: [{ account_code: '518000', side: 'debit' }, { account_code: '325000', side: 'credit' }],
    last_entry_id: 91, last_entry_date: '2099-04-30', last_amount: 1500, amount_varies: true,
  }
}

describe('InternalDocumentSchedules', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.canWrite.mockReturnValue(true)
  })

  it('opakování ukáže poslední den v měsíci, chybu posledního běhu a vytvoří splatné doklady', async () => {
    m.list.mockResolvedValue([schedule({ last_error: 'Období je uzavřené' })])
    m.generate.mockResolvedValue({ created_ids: [10, 11], posted_ids: [10, 11], errors: [] })
    const wrapper = shallowMount(InternalDocumentSchedules, { props: { view: 'recurring' }, ...stubs })
    await flushPromises()

    expect(wrapper.text()).toContain('internal_documents.schedules.every_monthly')
    expect(wrapper.text()).toContain('internal_documents.schedules.last_day')
    expect(wrapper.find('[data-test="schedule-error"]').text()).toContain('Období je uzavřené')

    await wrapper.find('[data-test="schedule-generate"]').trigger('click')
    await flushPromises()
    expect(m.generate).toHaveBeenCalledWith(3)
    expect(m.toastSuccess).toHaveBeenCalledWith('internal_documents.schedules.generated:{"count":2,"posted":2}')
    expect(wrapper.emitted('generated')).toHaveLength(1)
  })

  it('bez práva účtovat nenabídne vytvoření u plánu, který doklady rovnou účtuje', async () => {
    m.canWrite.mockImplementation((p: string) => p !== 'accounting.journal.post')
    m.list.mockResolvedValue([schedule(), schedule({ id: 4, mode: 'draft' })])
    const wrapper = shallowMount(InternalDocumentSchedules, { props: { view: 'recurring' }, ...stubs })
    await flushPromises()

    expect(wrapper.findAll('[data-test="schedule-row"]')).toHaveLength(2)
    expect(wrapper.findAll('[data-test="schedule-generate"]')).toHaveLength(1)
  })

  it('návrh z deníku ohlásí počet, otevře plán z návrhu a jde skrýt', async () => {
    m.candidates.mockResolvedValueOnce([candidate()]).mockResolvedValueOnce([])
    m.dismissCandidate.mockResolvedValue({})
    const wrapper = shallowMount(InternalDocumentSchedules, { props: { view: 'offers' }, ...stubs })
    await flushPromises()

    expect(wrapper.emitted('offers')![0]).toEqual([1])
    expect(wrapper.text()).toContain('internal_documents.schedules.side_debit 518000')
    expect(wrapper.text()).toContain('internal_documents.schedules.amount_varies')

    await wrapper.find('[data-test="offer-create"]').trigger('click')
    expect(wrapper.findComponent(InternalDocumentScheduleModal).props('candidate')).toMatchObject({ run: 4 })

    await wrapper.find('[data-test="offer-dismiss"]').trigger('click')
    await flushPromises()
    expect(m.dismissCandidate).toHaveBeenCalledWith('a'.repeat(40))
    expect(wrapper.emitted('offers')![1]).toEqual([0])
  })
})
