import { describe, it, expect, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { TaxLossCard } from '@/api/taxReturn'

const m = vi.hoisted(() => ({ remove: vi.fn(), save: vi.fn() }))
vi.mock('@/api/taxReturn', () => ({ taxReturnApi: { deleteOpeningLoss: m.remove, saveOpeningLoss: m.save } }))
vi.mock('vue-i18n', async (importOriginal) => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key, te: () => false, locale: { value: 'cs' } }),
}))

import TaxLossLedger from '../TaxLossLedger.vue'

describe('TaxLossLedger.vue', () => {
  // Při rozepsaném přiznání stránka kartu po smazání nezakládá znovu, uložení by smazanou ztrátu vrátilo.
  it('smazání ztráty zavře její rozepsanou úpravu, úpravu jiné ztráty nechá', async () => {
    const loss = (origin_year: number) => ({ origin_year, amount: 100, applied: 0, remaining: 100, expires_year: origin_year + 5, applicable: true, editable: true })
    const card = { losses: [loss(2022), loss(2023)], available_total: 200, suggested: 0, carry_years: 5 } as unknown as TaxLossCard
    m.remove.mockResolvedValue(card)
    vi.stubGlobal('confirm', () => true)
    try {
      const wrapper = mount(TaxLossLedger, { props: { card, type: 'po', year: 2025, disabled: false } })
      await wrapper.findAll('[data-testid=tax-loss-edit]')[0]!.trigger('click')
      for (const [index, open] of [[1, true], [0, false]] as const) {
        await wrapper.findAll('[data-testid=tax-loss-delete]')[index]!.trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-testid=tax-loss-form]').exists()).toBe(open)
      }
      expect(wrapper.emitted('saved')).toHaveLength(2)
    } finally { vi.unstubAllGlobals() }
  })
  it.each([['2025-07-01', '2022-07-01', '2023-06-30'], ['2025-01-01', '2022-01-01', '2022-12-31'], ['2025-03-10', '2022-01-01', '2022-12-31']])(
    'období vzniku nabídne ve tvaru přiznávaného roku (%s)', async (periodStart, starts_on, ends_on) => {
      const card = { losses: [], available_total: 0, suggested: 0, carry_years: 5 } as unknown as TaxLossCard
      m.save.mockReset().mockResolvedValue(card)
      const wrapper = mount(TaxLossLedger, { props: { card, type: 'po', year: 2025, disabled: false, periodStart } })
      await wrapper.get('[data-testid=tax-loss-add]').trigger('click')
      await wrapper.get('input[type=number]').setValue(2022)
      await wrapper.get('[data-testid=tax-loss-form]').trigger('submit')
      expect(m.save.mock.calls[0]).toEqual(['po', 2025, 2022, expect.objectContaining({ starts_on, ends_on })])
    })
  it('jen jedno vyplněné datum nedoplní kalendářním rokem', async () => {
    const card = { losses: [], available_total: 0, suggested: 0, carry_years: 5 } as unknown as TaxLossCard
    m.save.mockReset().mockResolvedValue(card)
    const wrapper = mount(TaxLossLedger, { props: { card, type: 'po', year: 2025, disabled: false, periodStart: '2025-07-01' } })
    await wrapper.get('[data-testid=tax-loss-add]').trigger('click')
    await wrapper.findAll('input[type=date]')[1]!.setValue('')
    await wrapper.get('[data-testid=tax-loss-form]').trigger('submit')
    expect(m.save.mock.calls[0]).toEqual(['po', 2025, 2024, expect.objectContaining({ starts_on: '2024-07-01', ends_on: null })])
  })
})
