import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const m = vi.hoisted(() => ({
  relabel: vi.fn(),
  permissions: new Set<string>(),
  toastSuccess: vi.fn(),
  toastError: vi.fn(),
}))

vi.mock('@/api/closing', () => ({ closingApi: { relabelTakenOverClosing: m.relabel } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: (key: string) => m.permissions.has(key) }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.toastSuccess, error: m.toastError }) }))
vi.mock('@/composables/useFormat', () => ({ formatDate: (v: string) => v, formatMoney: (v: number) => `${v} Kč` }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

import ClosingEntriesMisclassified from '../ClosingEntriesMisclassified.vue'

const RouterLink = { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' }
const Modal = { props: ['title'], template: '<div data-test="modal"><slot /><slot name="footer" /></div>' }

/** Hodnota kontroly DPPO: syntetický ruční uzávěrkový zápis převádějící výsledkové účty. */
const dppoValue = {
  period_id: 9, count: 1, transfers_pl: 1, amount: 20000, relabel_ids: [41],
  items: [{ doc_type: 'journal_entry', doc_id: 41, doc_no: 'ZAV0001', doc_date: '2099-12-31', note: 'Převod nákladů a výnosů', amount: 20000, transfers_pl: true, relabelable: true }],
}

function mountIt(props: Record<string, unknown>) {
  return mount(ClosingEntriesMisclassified, { props: props as never, global: { stubs: { RouterLink, Modal } } })
}

describe('ClosingEntriesMisclassified', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.permissions = new Set(['accounting.periods.close'])
  })

  it('vypíše zápisy s odkazem do deníku a přeznačí je až s důvodem', async () => {
    m.relabel.mockResolvedValue({ period_id: 9, entry_ids: [41], revert: false })
    const wrapper = mountIt({ value: dppoValue, ok: false })

    const link = wrapper.get('[data-test="closing-misclassified-entries"] a')
    expect(JSON.parse(link.attributes('data-to')!)).toEqual({ name: 'accounting-journal', query: { entry_id: 41 } })
    expect(link.text()).toContain('ZAV0001')

    await wrapper.get('[data-test="closing-misclassified-relabel"]').trigger('click')
    const confirm = wrapper.get('[data-test="closing-misclassified-confirm"]')
    expect((confirm.element as HTMLButtonElement).disabled).toBe(true)
    await wrapper.get('[data-test="closing-misclassified-reason"]').setValue('Uzávěrka z původního programu')
    await confirm.trigger('click')
    await flushPromises()

    expect(m.relabel).toHaveBeenCalledWith(9, [41], 'Uzávěrka z původního programu')
    expect(wrapper.emitted('changed')).toHaveLength(1)
    expect(m.toastSuccess).toHaveBeenCalled()
  })

  it('v uzávěrce bere zápisy z normalizovaných nálezů a seznam nechává popupu', () => {
    const { items, ...rest } = dppoValue
    const wrapper = mountIt({ value: { ...rest, findings: items }, ok: false, hideList: true })
    expect(wrapper.find('[data-test="closing-misclassified-entries"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="closing-misclassified-relabel"]').exists()).toBe(true)
  })

  it('bez práva uzavírat období nebo bez přeznačitelných zápisů akci nenabídne', () => {
    m.permissions = new Set()
    expect(mountIt({ value: dppoValue, ok: false }).find('[data-test="closing-misclassified-relabel"]').exists()).toBe(false)
    m.permissions = new Set(['accounting.periods.close'])
    expect(mountIt({ value: { ...dppoValue, relabel_ids: [] }, ok: false }).find('[data-test="closing-misclassified-relabel"]').exists()).toBe(false)
  })

  it('opačným směrem vrátí přeznačené zápisy na ruční', async () => {
    m.relabel.mockResolvedValue({ period_id: 9, entry_ids: [41], revert: true })
    const wrapper = mountIt({ value: { period_id: 9, relabel_ids: [41] }, ok: false, hideList: true, revert: true })
    expect(wrapper.text()).toContain('accounting.closing.taken_over_relabel.revert_hint')
    await wrapper.get('[data-test="closing-misclassified-relabel"]').trigger('click')
    await wrapper.get('[data-test="closing-misclassified-reason"]').setValue('Přeznačeno omylem')
    await wrapper.get('[data-test="closing-misclassified-confirm"]').trigger('click')
    await flushPromises()
    expect(m.relabel).toHaveBeenCalledWith(9, [41], 'Přeznačeno omylem', true)
    expect(wrapper.emitted('changed')).toHaveLength(1)
  })

  it('splněná kontrola nevykreslí nic', () => {
    expect(mountIt({ value: { ...dppoValue, items: [], relabel_ids: [] }, ok: true }).find('[data-test="closing-misclassified"]').exists()).toBe(false)
  })
})
