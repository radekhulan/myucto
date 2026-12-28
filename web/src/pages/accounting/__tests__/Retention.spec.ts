import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const { overview, holds } = vi.hoisted(() => ({ overview: vi.fn(), holds: vi.fn() }))

vi.mock('@/api/retention', () => ({ retentionApi: { overview, holds, placeHold: vi.fn(), releaseHold: vi.fn() } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: () => true, canWrite: () => true }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn(), success: vi.fn() }) }))
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ t: (k: string) => k, locale: { value: 'cs' } }),
}))

import Retention from '../Retention.vue'

const period = (year: number, start: string, end: string) => ({
  year, period_start: start, period_end: end, retain_until: `${year + 10}-12-31`, expired: false, on_hold: false, schedule: [],
})

describe('Retenční lhůty', () => {
  beforeEach(() => {
    overview.mockResolvedValue([
      period(2026, '2025-07-01', '2026-06-30'),
      period(2024, '2024-01-01', '2024-12-31'),
    ])
    holds.mockResolvedValue([{ id: 1, period_year: 2026, reason: 'tax_audit', description: 'Kontrola', placed_on: '2026-09-01', released_on: null }])
  })

  it('u hospodářského roku ukáže rozsah období, u kalendářního ne', async () => {
    const w = mount(Retention, { global: { stubs: { ActionBar: true, EmptyState: true } } })
    await flushPromises()
    const ranges = w.findAll('[data-test="period-range"]')
    expect(ranges).toHaveLength(1)
    expect(ranges[0].text().replace(/\s/g, ' ')).toBe('1. 7. 2025 - 30. 6. 2026')
    expect(w.text().replace(/\s/g, ' ').split('1. 7. 2025 - 30. 6. 2026')).toHaveLength(3)

    await w.findAll('button').find(b => b.text() === 'accounting.retention.hold_this_year')!.trigger('click')
    expect(w.findAll('option').map(o => o.text().replace(/\s/g, ' '))).toContain('2026 (1. 7. 2025 - 30. 6. 2026)')
  })
})
