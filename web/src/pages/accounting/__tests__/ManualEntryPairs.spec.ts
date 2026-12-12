import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const m = vi.hoisted(() => ({
  getEntryForm: vi.fn(),
  getEntry: vi.fn(),
  warning: vi.fn(),
  createEntry: vi.fn(),
  push: vi.fn(),
  success: vi.fn(),
  query: {} as Record<string, string>,
  dims: false,
}))

vi.mock('vue-i18n', () => ({
  useI18n: () => ({
    t: (key: string, params?: Record<string, unknown>) =>
      key.startsWith('accounting.error.') ? `přeloženo ${key}` : params ? `${key}:${JSON.stringify(params)}` : key,
  }),
}))
vi.mock('vue-router', () => ({
  RouterLink: { name: 'RouterLink', props: ['to'], template: '<a><slot /></a>' },
  useRoute: () => ({ query: m.query }),
  useRouter: () => ({ push: m.push }),
}))
vi.mock('@/api/accounting', () => ({
  accountingApi: {
    listAccounts: vi.fn().mockResolvedValue([
      { id: 1, account_code: '221', name: 'Banka', is_active: true },
      { id: 2, account_code: '311', name: 'Odběratelé', is_active: true },
      { id: 3, account_code: '602', name: 'Tržby', is_active: true },
    ]),
    listCostCenters: vi.fn().mockResolvedValue([]),
    getEntryForm: m.getEntryForm,
    createEntry: m.createEntry,
    getEntry: m.getEntry,
  },
}))
vi.mock('@/api/closing', () => ({ transferApi: {} }))
vi.mock('@/api/documents', () => ({ documentsApi: {} }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.success, error: vi.fn(), warning: m.warning }) }))
vi.mock('@/composables/useDemoMode', () => ({ useDemoMode: () => ({ blockDemoMutation: () => false }) }))
vi.mock('@/composables/useUserPrefs', async () => {
  const { ref } = await import('vue')
  const prefs = ref<{ density?: 'comfortable' | 'compact' }>({})
  return {
    ensurePrefsLoaded: vi.fn().mockResolvedValue(undefined),
    getPagePrefs: () => prefs,
    patchPagePrefs: (_key: string, patch: typeof prefs.value) => { prefs.value = patch },
  }
})
vi.mock('@/composables/useFormat', () => ({ formatDate: (v: string) => v, formatMoney: (v: number) => String(v) }))
vi.mock('@/composables/useDimensions', () => ({ useDimensions: () => ({ enabled: { get value() { return m.dims } } }) }))
vi.mock('@/utils/date', () => ({ appIsoDate: () => '2027-03-15' }))
vi.mock('@/components/accounting/DocumentLinkPicker.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/components/dimensions/DimensionFields.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/components/ui/DateInput.vue', () => ({
  default: { props: ['modelValue'], emits: ['update:modelValue'], template: '<input data-test="date" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />' },
}))

import ManualEntry from '@/pages/accounting/ManualEntry.vue'

const single = { entry_form: 'single', history: [{ valid_from: '2027-01-01', entry_form: 'single', created_by: 1, created_at: '', note: null }] }
const composite = { entry_form: 'composite', history: [] }

function mountPage() {
  return mount(ManualEntry, { global: { stubs: { EmptyState: true } } })
}

async function fillPair(w: ReturnType<typeof mountPage>, debit: string, credit: string, amount: string) {
  const row = w.get('[data-pair-row="1"]')
  const inputs = row.findAll('input[type="text"]')
  await inputs[0].setValue(debit)
  await inputs[1].setValue(credit)
  await row.get('input[type="number"]').setValue(amount)
}

beforeEach(() => {
  vi.clearAllMocks()
  for (const k of Object.keys(m.query)) delete m.query[k]
  m.dims = false
  m.createEntry.mockResolvedValue({ id: 55, lines: [] })
})

describe('ManualEntry: jednoduchý zápis po dvojicích', () => {
  it('firma se složenou formou vidí řádky jako dnes a žádné dvojice', async () => {
    m.getEntryForm.mockResolvedValue(composite)
    const w = mountPage()
    await flushPromises()
    expect(w.find('[data-test="manual-pairs"]').exists()).toBe(false)
    expect(w.text()).toContain('accounting.manual.add_line')
    w.unmount()
  })

  it('firma s jednoduchou formou zadává dvojice a posílá je v poli pairs', async () => {
    m.getEntryForm.mockResolvedValue(single)
    const w = mountPage()
    await flushPromises()
    expect(w.find('[data-test="manual-pairs"]').exists()).toBe(true)
    expect(w.text()).not.toContain('accounting.manual.add_line')

    await fillPair(w, '221', '311', '1250.5')
    const density = w.get('[data-test="document-density-toggle"] button')
    const amount = w.get('[data-pair-row="1"] input[type="number"]')
    await density.trigger('click')
    expect(w.get('[data-test="journal-manual-entry"]').attributes('data-document-density')).toBe('compact')
    expect(w.get('[data-pair-row="1"] input[type="number"]').element).toBe(amount.element)
    expect((amount.element as HTMLInputElement).value).toBe('1250.5')
    await density.trigger('click')
    await flushPromises()
    const post = w.findAll('button').find(b => b.text().includes('accounting.manual.post'))!
    await post.trigger('click')
    await flushPromises()

    expect(m.createEntry).toHaveBeenCalledTimes(1)
    const body = m.createEntry.mock.calls[0][0]
    expect(body.lines).toBeUndefined()
    expect(body.pairs).toEqual([{ debit_account_code: '221', credit_account_code: '311', amount: 1250.5, is_red_storno: false }])
    expect(m.push).toHaveBeenCalledWith('/accounting/journal')
    w.unmount()
  })

  it('přepnutí data mezi formami drží středisko a text rozepsané dvojice', async () => {
    m.getEntryForm.mockResolvedValue(single)
    const w = mountPage()
    await flushPromises()
    await fillPair(w, '501', '311', '1250.5')
    await w.get('input[aria-label="accounting.manual.cost_center"]').setValue('PROVOZ')
    await w.get('input[aria-label="accounting.pairs.col_text"]').setValue('Spotřební materiál')
    const date = w.get('[data-test="date"]')
    await date.setValue('')
    expect(w.find('[data-pair-row="1"]').exists()).toBe(true)
    await date.setValue('2026-12-30')
    const rows = w.get('[data-test="manual-lines"]')
    expect(rows.findAll('input[placeholder="accounting.manual.cost_center"]').map(f => (f.element as HTMLInputElement).value))
      .toEqual(['PROVOZ', ''])
    expect(rows.findAll('input[aria-label="accounting.pairs.col_text"]').map(f => (f.element as HTMLInputElement).value))
      .toEqual(['Spotřební materiál', 'Spotřební materiál'])
    await date.setValue('2027-01-03')
    expect((w.get('input[aria-label="accounting.manual.cost_center"]').element as HTMLInputElement).value).toBe('PROVOZ')
    expect((w.get('input[aria-label="accounting.pairs.col_text"]').element as HTMLInputElement).value).toBe('Spotřební materiál')
    w.unmount()
  })

  it('při nejednoznačném převodu zachová řádky i původní datum', async () => {
    m.getEntryForm.mockResolvedValue(single)
    const w = mountPage()
    await flushPromises()
    const date = w.get('[data-test="date"]')
    await date.setValue('2026-12-30')
    const rows = w.get('[data-test="manual-lines"]')
    const amounts = rows.findAll('input[type="number"]')
    await amounts[0].setValue('200')
    await amounts[1].setValue('300')
    await date.setValue('2027-01-03')
    await flushPromises()
    expect((date.element as HTMLInputElement).value).toBe('2026-12-30')
    expect((amounts[1].element as HTMLInputElement).value).toBe('300')
    expect(m.warning).toHaveBeenCalledWith('accounting.pairs.manual.date_conversion_conflict')
    w.unmount()
  })

  it('kopie dvojice použije analytiku výsledkového účtu a zachová rozpad dimenze', async () => {
    m.dims = true
    m.query.copy_from = '23'
    m.getEntryForm.mockResolvedValue(single)
    m.getEntry.mockResolvedValue({
      lines: [
        { id: 44, account_code: '221', side: 'debit', amount: 25, dimensions: {} },
        { id: 45, account_code: '602', side: 'credit', amount: 25, line_text: 'Výnos', dimensions: { 3: 11 },
          dimension_splits: { 6: [{ value_id: 7, share: 100 }] } },
      ],
      pairs: [{ debit_line_id: 44, credit_line_id: 45, debit_account_code: '221', credit_account_code: '602', amount: 25, line_text: 'Výnos' }],
    })
    const w = mountPage()
    await flushPromises()
    await w.findAll('button').find(b => b.text().includes('accounting.manual.post'))!.trigger('click')
    await flushPromises()
    expect(m.createEntry.mock.calls[0][0]).toMatchObject({
      pairs: [{ debit_account_code: '221', credit_account_code: '602', amount: 25, line_text: 'Výnos',
        dimensions: { 3: 11 }, dimension_splits: { 6: [{ value_id: 7, share: 100 }] } }],
    })
    w.unmount()
  })

  it('středisko je jedno pole: firma bez dimenzí má textové, s dimenzemi jen dimenzní výběr', async () => {
    m.getEntryForm.mockResolvedValue(single)
    const plain = mountPage()
    await flushPromises()
    expect(plain.find('[data-pair-row="1"] input[aria-label="accounting.manual.cost_center"]').exists()).toBe(true)
    plain.unmount()

    m.dims = true
    const withDims = mountPage()
    await flushPromises()
    expect(withDims.find('[data-pair-row="1"] input[aria-label="accounting.manual.cost_center"]').exists()).toBe(false)
    withDims.unmount()
  })

  it('dvojici se stejnými účty klient nepustí na server', async () => {
    m.getEntryForm.mockResolvedValue(single)
    const w = mountPage()
    await flushPromises()
    await fillPair(w, '221', '221', '10')
    await flushPromises()
    const post = w.findAll('button').find(b => b.text().includes('accounting.manual.post'))!
    expect((post.element as HTMLButtonElement).disabled).toBe(true)
    expect(w.get('[data-test="pair-error"]').text()).toContain('accounting.error.pair_same_account')
    w.unmount()
  })

  it('chyba pair_* ze serveru se ukáže u dvojice, ke které patří', async () => {
    m.getEntryForm.mockResolvedValue(single)
    m.createEntry.mockRejectedValue({ response: { data: { error: { code: 'pair_amount_not_positive', message: 'x', pair_no: 1 } } } })
    const w = mountPage()
    await flushPromises()
    await fillPair(w, '221', '311', '10')
    await flushPromises()
    await w.findAll('button').find(b => b.text().includes('accounting.manual.post'))!.trigger('click')
    await flushPromises()
    const err = w.get('[data-test="pair-error"]').text()
    expect(err).toContain('přeloženo accounting.error.pair_amount_not_positive')
    expect(m.push).not.toHaveBeenCalled()
    w.unmount()
  })
})
