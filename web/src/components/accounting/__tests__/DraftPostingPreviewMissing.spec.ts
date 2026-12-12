import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick, reactive } from 'vue'

const m = vi.hoisted(() => ({ draftPostingPreview: vi.fn() }))

vi.mock('@/api/accounting', () => ({
  accountingApi: { draftPostingPreview: m.draftPostingPreview },
  postingErrorMessage: () => 'error',
}))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string, params?: Record<string, string>) => params ? `${key}|${Object.values(params).join('|')}` : key }),
}))
vi.mock('@/composables/useFormat', () => ({ formatMoney: (amount: number) => amount.toFixed(2) }))

import DraftPostingPreviewPanel from '../DraftPostingPreviewPanel.vue'

const supplier = reactive({ currentSupplierId: 1 })
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => supplier }))

beforeEach(() => {
  m.draftPostingPreview.mockReset()
  supplier.currentSupplierId = 1
})

const proposal = (amount: number) => ({
  balanced: true,
  already_posted: null,
  lines: [{ account_code: '518', side: 'debit', amount, account_name: 'Náklady' }],
})

describe('DraftPostingPreviewPanel: co chybí k náhledu', () => {
  it('nevyplněný doklad vyjmenuje chybějící údaje', () => {
    const wrapper = mount(DraftPostingPreviewPanel, {
      props: { source: 'purchase-invoices', docId: null, payload: null, missing: ['partner', 'number'] },
    })
    const text = wrapper.find('[data-test="draft-posting-missing"]').text()
    expect(text).toContain('accounting.editor_posting.missing')
    expect(text).toContain('accounting.editor_posting.missing_partner')
    expect(text).toContain('accounting.editor_posting.missing_number')
  })

  it('validační chyba serveru ukáže jeho text místo obecné věty', async () => {
    vi.useFakeTimers()
    m.draftPostingPreview.mockRejectedValue({ response: { status: 422, data: { error: { code: 'validation_failed', message: 'Chybí datum zdanitelného plnění.' } } } })
    const wrapper = mount(DraftPostingPreviewPanel, {
      props: { source: 'purchase-invoices', docId: null, payload: { items: [] } },
    })
    await vi.advanceTimersByTimeAsync(800)
    await flushPromises()
    expect(wrapper.find('[data-test="draft-posting-invalid"]').text()).toContain('Chybí datum zdanitelného plnění.')
    vi.useRealTimers()
  })
})

describe('DraftPostingPreviewPanel: platnost náhledu', () => {
  it.each(['datum', 'firma', 'druh dokladu'])('zneplatní předchozí náhled po změně: %s', async (changed) => {
    vi.useFakeTimers()
    let finishOld!: (result: ReturnType<typeof proposal>) => void
    m.draftPostingPreview.mockResolvedValueOnce(proposal(100))
      .mockImplementationOnce(() => new Promise(resolve => { finishOld = resolve }))
      .mockResolvedValueOnce(proposal(300))
    const wrapper = mount(DraftPostingPreviewPanel, {
      props: { source: 'purchase-invoices', docId: null, payload: { entry_date: '2027-01-01' } },
    })
    try {
      await vi.advanceTimersByTimeAsync(700)
      expect(wrapper.text()).toContain('100.00')
      await wrapper.get('[data-test="draft-posting-refresh"]').trigger('click')
      const pendingSignal = m.draftPostingPreview.mock.calls.at(-1)?.[3] as AbortSignal

      if (changed === 'datum') {
        await wrapper.setProps({ payload: { entry_date: '2027-02-01' } })
      } else if (changed === 'druh dokladu') {
        await wrapper.setProps({ source: 'invoices' })
      } else {
        supplier.currentSupplierId = 2
        await nextTick()
      }

      expect(pendingSignal.aborted).toBe(true)
      expect(wrapper.text()).not.toContain('100.00')
      expect(wrapper.emitted('loaded')?.at(-1)).toEqual([null])

      finishOld(proposal(200))
      await vi.advanceTimersByTimeAsync(699)
      expect(wrapper.text()).not.toContain('200.00')
      expect(wrapper.emitted('loaded')?.at(-1)).toEqual([null])
      expect(m.draftPostingPreview).toHaveBeenCalledTimes(2)

      await vi.advanceTimersByTimeAsync(1)
      expect(m.draftPostingPreview).toHaveBeenCalledTimes(3)
      expect(wrapper.text()).toContain('300.00')
      expect(wrapper.emitted('loaded')?.at(-1)).toEqual([proposal(300)])
    } finally {
      wrapper.unmount()
      vi.useRealTimers()
    }
  })
})

it('ukáže shodné číslo na obou řádcích dvojice v tabulce i na mobilu', async () => {
  vi.useFakeTimers()
  m.draftPostingPreview.mockResolvedValue({
    ...proposal(100),
    lines: [
      { account_code: '518', side: 'debit', amount: 100, account_name: 'Náklady', pair_no: 2 },
      { account_code: '321', side: 'credit', amount: 100, account_name: 'Dodavatelé', pair_no: 2 },
    ],
  })
  const wrapper = mount(DraftPostingPreviewPanel, {
    props: { source: 'purchase-invoices', docId: null, payload: { entry_date: '2027-01-01' } },
  })
  try {
    await vi.advanceTimersByTimeAsync(700)
    expect(wrapper.findAll('tbody tr:not(:last-child)').map(row => row.get('td').text())).toEqual(['2', '2'])
    expect(wrapper.get('tbody tr:last-child td').attributes('colspan')).toBe('3')
    expect(wrapper.findAll('ul li').filter(row => row.text().includes('accounting.pairs.pair_label|2'))).toHaveLength(2)
  } finally {
    wrapper.unmount()
    vi.useRealTimers()
  }
})
