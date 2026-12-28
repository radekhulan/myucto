import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const m = vi.hoisted(() => ({ listPeriods: vi.fn(), relatedParties: vi.fn(), adjustments: vi.fn() }))
vi.mock('@/api/accounting', () => ({ accountingApi: { listPeriods: m.listPeriods } }))
vi.mock('@/api/reports', () => ({ reportsApi: { relatedParties: m.relatedParties, relatedPartyAdjustments: m.adjustments } }))
vi.mock('@/api/errors', () => ({ apiErrorMessage: (e: unknown) => String(e) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { accounting_mode: 'double_entry' } }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: () => true, canWrite: () => true }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn(), success: vi.fn() }) }))
vi.mock('@/composables/useYearOptions', async () => {
  const { computed } = await import('vue')
  return { useYearOptions: () => computed(() => [2026, 2025]) }
})
vi.mock('@/composables/useTaxYear', async () => {
  const { ref } = await import('vue')
  return { currentAppYear: () => 2025, useYearQuery: () => ref(2025) }
})
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key, locale: { value: 'cs' } }) }))

import RelatedParties from '../RelatedParties.vue'

async function requested(periods: () => Promise<unknown>) {
  m.listPeriods.mockImplementation(periods)
  const wrapper = mount(RelatedParties, { global: { stubs: { ActionBar: true, EmptyState: true, RouterLink: true } } })
  await flushPromises()
  return { range: m.relatedParties.mock.calls.at(-1), note: wrapper.find('[data-testid=related-parties-period]').exists() }
}

describe('RelatedParties.vue: období transakcí', () => {
  beforeEach(() => {
    m.relatedParties.mockReset().mockResolvedValue({ deviations: [], transactions: [] })
    m.adjustments.mockReset().mockResolvedValue({ rows: [], net_delta: 0 })
  })

  it('u hospodářského roku načte transakce účetního období, do kterého patří úprava § 23/7', async () => {
    expect(await requested(async () => [{ fiscal_year: 2025, starts_on: '2025-07-01', ends_on: '2026-06-30' }]))
      .toEqual({ range: ['2025-07-01', '2026-06-30'], note: true })
  })

  it('u kalendářního roku a bez podvojného účetnictví platí kalendářní rok', async () => {
    expect(await requested(async () => [{ fiscal_year: 2025, starts_on: '2025-01-01', ends_on: '2025-12-31' }]))
      .toEqual({ range: ['2025-01-01', '2025-12-31'], note: false })
    expect(await requested(async () => { throw new Error('tax_evidence') })).toEqual({ range: ['2025-01-01', '2025-12-31'], note: false })
  })
})
