import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { computed } from 'vue'
import type { CashBookItem } from '@/api/cash'

const m = vi.hoisted(() => ({
  currentSupplier: { accounting_mode: 'double_entry' },
  listRegisters: vi.fn(),
  getBook: vi.fn(),
  setFlag: vi.fn(),
  flags: {} as Record<string, boolean>,
}))

vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: m.currentSupplier }) }))
vi.mock('@/api/cash', () => ({
  cashApi: { listRegisters: m.listRegisters, getBook: m.getBook, bookPdfUrl: () => '/pdf' },
}))
vi.mock('@/api/accounting', () => ({ accountingApi: { listPeriods: () => Promise.resolve([]) } }))
vi.mock('@/api/cashErrors', () => ({ cashErrorMessage: () => 'error' }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn() }) }))
vi.mock('@/composables/useFormat', () => ({ formatDate: (v: string) => v, formatMoney: (v: number) => String(v) }))
vi.mock('@/composables/useUserPrefs', () => ({ ensurePrefsLoaded: vi.fn().mockResolvedValue(undefined) }))
vi.mock('@/composables/useTablePrefs', async () => {
  const { reactive: r } = await import('vue')
  m.flags = r(m.flags)
  return {
    useTablePrefs: (_k: string, columns: unknown[]) => ({
      columns,
      isVisible: (key: string) => ['date', 'number', 'income', 'expense', 'balance'].includes(key),
      densityClass: computed(() => ''),
      flag: (key: string, fallback = false) => m.flags[key] ?? fallback,
      setFlag: (key: string, value: boolean) => { m.setFlag(key, value); m.flags[key] = value },
    }),
  }
})
vi.mock('@/components/ui/buttonStyles', () => ({ ICONS: { download: 'M0 0' }, btnOutline: () => '' }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('vue-router', () => ({ RouterLink: { props: ['to'], template: '<a><slot /></a>' } }))
vi.mock('@/components/ui/ColumnPicker.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/components/ui/DensityToggle.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/components/ui/DateInput.vue', () => ({ default: { props: ['modelValue'], template: '<input />' } }))
vi.mock('@/components/ui/PaginationBar.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/components/ui/EmptyState.vue', () => ({ default: { props: ['title'], template: '<div>{{ title }}</div>' } }))

import CashBook from '@/pages/accounting/CashBook.vue'

function item(date: string, income: number | null, expense: number | null, balance: number): CashBookItem {
  return {
    date, document_no: `P-${date}`, doc_type: income != null ? 'in' : 'out', purpose: null, tax_date: null,
    partner_name: null, description: null, income, expense, balance, document_id: null, entry_id: 1,
  }
}

// Chronologicky: PS 1000, +100, +200, −50, +400. Zůstatek řádku počítá server vždy v tomhle pořadí.
const CHRONO = [
  item('2026-06-10', 100, null, 1100),
  item('2026-06-11', 200, null, 1300),
  item('2026-06-12', null, 50, 1250),
  item('2026-06-13', 400, null, 1650),
]

function bodyRows(w: ReturnType<typeof mount>): string[][] {
  return w.findAll('tbody tr').map(tr => tr.findAll('td').map(td => td.text()))
}

function report(items: CashBookItem[]) {
  return {
    register: {}, opening_balance: 1000, income_total: 700, expense_total: 50, closing_balance: 1650,
    balance_negative: false, total: 4, page: 1, per_page: 50, items,
  }
}

describe('CashBook: pořadí řádků', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.currentSupplier.accounting_mode = 'double_entry'
    for (const k of Object.keys(m.flags)) delete m.flags[k]
    m.listRegisters.mockResolvedValue([{ id: 7, name: 'Pokladna', account_code: '211', is_default: true }])
    m.getBook.mockImplementation((_id: number, p: { sort_dir?: string }) =>
      Promise.resolve(report(p.sort_dir === 'desc' ? [...CHRONO].reverse() : CHRONO)),
    )
  })

  it('nabídne mzdový účel jen v daňové evidenci', async () => {
    const books = mount(CashBook)
    await flushPromises()
    expect(books.find('option[value="payroll"]').exists()).toBe(false)
    m.currentSupplier.accounting_mode = 'tax_evidence'
    const evidence = mount(CashBook)
    await flushPromises()
    expect(evidence.get('option[value="payroll"]').text()).toBe('cash.purpose.payroll')
  })

  it('ve výchozím stavu řadí od nejstaršího a počáteční zůstatek je první řádek', async () => {
    const w = mount(CashBook)
    await flushPromises()

    expect(m.getBook).toHaveBeenCalledWith(7, expect.objectContaining({ sort_dir: undefined }))
    const rows = bodyRows(w)
    expect(rows[0]).toEqual(['cash.opening_balance', '1000'])
    expect(rows.slice(1).map(r => r[0])).toEqual(['2026-06-10', '2026-06-11', '2026-06-12', '2026-06-13'])
    expect(rows.slice(1).map(r => r.at(-1))).toEqual(['1100', '1300', '1250', '1650'])
    expect(w.find('button[aria-pressed]').attributes('aria-pressed')).toBe('false')
  })

  it('uložená volba načte knihu od nejnovějšího, zůstatek řádku zůstává chronologický a PS je dole', async () => {
    m.flags.newest_first = true
    const w = mount(CashBook)
    await flushPromises()

    expect(m.getBook).toHaveBeenCalledWith(7, expect.objectContaining({ sort_dir: 'desc', page: 1 }))
    const rows = bodyRows(w)
    expect(rows.at(-1)).toEqual(['cash.opening_balance', '1000'])
    expect(rows.slice(0, -1).map(r => r[0])).toEqual(['2026-06-13', '2026-06-12', '2026-06-11', '2026-06-10'])
    // Nahoře zůstatek po posledním pohybu = konečný zůstatek, dole po prvním.
    expect(rows.slice(0, -1).map(r => r.at(-1))).toEqual(['1650', '1250', '1300', '1100'])
    expect(w.find('button[aria-pressed]').attributes('aria-pressed')).toBe('true')
  })

  it('přepínač volbu uloží a knihu načte znovu od první stránky v novém pořadí', async () => {
    const w = mount(CashBook)
    await flushPromises()
    m.getBook.mockClear()

    await w.find('button[aria-pressed]').trigger('click')
    await flushPromises()

    expect(m.setFlag).toHaveBeenCalledWith('newest_first', true)
    expect(m.getBook).toHaveBeenCalledTimes(1)
    expect(m.getBook).toHaveBeenCalledWith(7, expect.objectContaining({ sort_dir: 'desc', page: 1 }))
    expect(bodyRows(w)[0][0]).toBe('2026-06-13')

    await w.find('button[aria-pressed]').trigger('click')
    await flushPromises()

    expect(m.setFlag).toHaveBeenLastCalledWith('newest_first', false)
    expect(m.getBook).toHaveBeenLastCalledWith(7, expect.objectContaining({ sort_dir: undefined }))
    expect(bodyRows(w)[0]).toEqual(['cash.opening_balance', '1000'])
  })

  it('po změně pořadí ignoruje starší odpověď, která dorazí později', async () => {
    const w = mount(CashBook)
    await flushPromises()

    let finishDescending!: (value: ReturnType<typeof report>) => void
    m.getBook.mockReturnValueOnce(new Promise<ReturnType<typeof report>>(resolve => {
      finishDescending = resolve
    }))
    const toggle = w.get('button[aria-pressed]')
    await toggle.trigger('click')
    await toggle.trigger('click')
    await flushPromises()

    finishDescending(report([...CHRONO].reverse()))
    await flushPromises()

    expect(toggle.attributes('aria-pressed')).toBe('false')
    expect(bodyRows(w)[0]).toEqual(['cash.opening_balance', '1000'])
    expect(bodyRows(w)[1][0]).toBe('2026-06-10')
  })
})
