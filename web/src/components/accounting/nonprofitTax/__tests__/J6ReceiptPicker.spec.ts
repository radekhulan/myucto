import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import J6ReceiptPicker from '../J6ReceiptPicker.vue'

const mocks = vi.hoisted(() => ({ receiptCandidates: vi.fn() }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: mocks }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, values?: Record<string, unknown>) => values ? `${key}:${JSON.stringify(values)}` : key, locale: ref('cs') }) }))

function candidate(line: number, extra: Record<string, unknown> = {}) {
  return { id: `line:${line}`, line_id: line, date: '2026-03-01', entry_id: 900 + line, document_no: `PD-${line}`, description: 'Synthetic gift',
    partner: null, account_id: 91, account_code: '911100', account_name: 'Fond darů', amount_cents: 50000, period_id: 6, fiscal_year: 2026,
    confirmed: true, from_profit: false, remaining_cents: 40000, ...extra }
}
function render(props: Record<string, unknown> = {}) {
  return mount(J6ReceiptPicker, { props: { supplierId: 22, periodId: 7, draftId: 11, draftRevision: 1, sourceId: 'line:5', title: 'gift', modelValue: '', label: 'Řádek', ...props } })
}
function options(wrapper: ReturnType<typeof render>) {
  return wrapper.findAll('[data-test="receipt-line"] option').map(option => [option.attributes('value'), option.text()])
}

beforeEach(() => { vi.resetAllMocks() })

describe('J6ReceiptPicker', () => {
  it('offers the server candidates by document, date, account and remaining amount and emits the line id', async () => {
    mocks.receiptCandidates.mockResolvedValueOnce({ rows: [candidate(40)], after: null })
    const wrapper = render()
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenCalledWith(22, 7, 11, 'line:5', 'gift', null)
    const [, first] = options(wrapper)
    expect(first![0]).toBe('40')
    expect(first![1]).toContain('PD-40 · Synthetic gift · ')
    expect(first![1]).toContain('911100 Fond darů')
    expect(first![1]).toContain('nonprofitTaxJ6.receiptPicker.remaining')
    expect(first![1]).not.toMatch(/line:|#40/)
    await wrapper.get('[data-test="receipt-line"]').setValue('40')
    expect(wrapper.emitted('update:modelValue')).toEqual([['40']])
  })

  it('asks without a title for another release title and reloads when the title becomes a gift', async () => {
    mocks.receiptCandidates.mockResolvedValue({ rows: [], after: null })
    const wrapper = render({ title: 'other_taxable' })
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', undefined, null)
    expect(wrapper.find('[data-test="receipt-line-empty"]').exists()).toBe(true)
    await wrapper.setProps({ title: 'gift' })
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', null)
  })

  it('keeps reading past empty pages and loads more on request', async () => {
    mocks.receiptCandidates
      .mockResolvedValueOnce({ rows: [], after: 'c1' })
      .mockResolvedValueOnce({ rows: [candidate(40)], after: 'c2' })
      .mockResolvedValueOnce({ rows: [candidate(41)], after: null })
    const wrapper = render()
    await flushPromises()
    expect(options(wrapper).map(([value]) => value)).toEqual(['', '40'])
    await wrapper.get('[data-test="receipt-line-more"]').trigger('click')
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', 'c2')
    expect(options(wrapper).map(([value]) => value)).toEqual(['', '40', '41'])
    expect(wrapper.find('[data-test="receipt-line-more"]').exists()).toBe(false)
  })

  it('reads further pages to find a stored line and flags a stored line the rules no longer offer', async () => {
    mocks.receiptCandidates
      .mockResolvedValueOnce({ rows: [candidate(40)], after: 'c1' })
      .mockResolvedValueOnce({ rows: [candidate(41)], after: null })
    const wrapper = render({ modelValue: '99' })
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenCalledTimes(2)
    expect(options(wrapper).at(-1)).toEqual(['99', 'nonprofitTaxJ6.receiptPicker.unlisted'])
    expect((wrapper.get('[data-test="receipt-line"]').element as HTMLSelectElement).value).toBe('99')
    expect(wrapper.find('[data-test="receipt-line-unlisted-hint"]').exists()).toBe(true)
  })

  it('reloads from the start when the draft revision changes (the cursor is bound to it)', async () => {
    mocks.receiptCandidates.mockResolvedValue({ rows: [candidate(40)], after: 'c1' })
    const wrapper = render()
    await flushPromises()
    await wrapper.setProps({ draftRevision: 2 })
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', null)
    expect(mocks.receiptCandidates).toHaveBeenCalledTimes(2)
  })

  it('marks an unconfirmed gift receipt and a profit allocation, and locks a module fund receipt', async () => {
    mocks.receiptCandidates.mockResolvedValueOnce({ rows: [candidate(40, { confirmed: false })], after: null })
    const gift = render({ modelValue: '40' })
    await flushPromises()
    expect(gift.find('[data-test="receipt-line-unconfirmed"]').exists()).toBe(true)
    mocks.receiptCandidates.mockResolvedValueOnce({ rows: [candidate(40, { from_profit: true })], after: null })
    const other = render({ modelValue: '40', title: 'other_taxable', locked: true })
    await flushPromises()
    expect(other.find('[data-test="receipt-line-unconfirmed"]').exists()).toBe(false)
    expect(other.find('[data-test="receipt-line-profit"]').exists()).toBe(true)
    expect((other.get('[data-test="receipt-line"]').element as HTMLSelectElement).disabled).toBe(true)
  })
})
