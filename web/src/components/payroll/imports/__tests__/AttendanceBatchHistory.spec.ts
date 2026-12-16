import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import cs from '@/i18n/cs.json'

const m = vi.hoisted(() => ({
  batches: vi.fn(),
  detail: vi.fn(),
  download: vi.fn(),
}))

vi.mock('@/api/payrollImports', () => ({
  payrollImportsApi: { attendanceBatches: m.batches, attendanceBatch: m.detail, downloadAttendanceReport: m.download },
}))
vi.mock('@/api/payrollAttendanceApproval', () => ({
  payrollAttendanceApprovalApi: {},
}))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), warning: vi.fn(), error: vi.fn() }),
}))

import AttendanceBatchHistory from '../AttendanceBatchHistory.vue'

describe('AttendanceBatchHistory', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.batches.mockResolvedValue([{
      id: 2,
      period: '2026-03',
      created_at: '2026-04-02 10:00:00',
      created_by_name: null,
      files: [{ name: 'dochazka.xlsx' }],
    }])
  })

  it('načte uložený protokol dávky včetně výjimky a nabídne XLSX', async () => {
    m.detail.mockResolvedValue({ rows: [], report: {
      counts: { written: 2, skipped: 1, inputs_written: 3, approved: 1, errors: 1 },
      entries: [{ status: 'error', person: 'Syntetická osoba', source: 'podklady.csv!CSV!B2', message: 'Chybí schválený průměr.' }],
    } })
    m.download.mockResolvedValue(undefined)
    const i18n = createI18n({ legacy: false, locale: 'cs', messages: { cs } })
    const wrapper = mount(AttendanceBatchHistory, { props: { period: '2026-03' }, global: { plugins: [i18n] } })
    await flushPromises()
    await wrapper.get('button[aria-expanded]').trigger('click')
    await flushPromises()
    const report = wrapper.get('[data-testid="attendance-apply-report"]')
    expect(report.text()).toContain('Přeskočené osoby 1')
    expect(report.text()).toContain('Chybí schválený průměr.')
    expect(report.text()).toContain('podklady.csv!CSV!B2')
    await report.get('[data-testid="attendance-report-download"]').trigger('click')
    expect(m.download).toHaveBeenCalledWith(2)
    wrapper.unmount()
  })

  // Historie psala „Dávka č. 2 · 2026-03" a „Jen období 2026-03".
  it('píše období dávky jako MM/RRRR', async () => {
    const i18n = createI18n({ legacy: false, locale: 'cs', messages: { cs } })
    const wrapper = mount(AttendanceBatchHistory, {
      props: { period: '2026-03' },
      global: { plugins: [i18n], stubs: { AttendanceTimeApprovalResult: true } },
    })
    await flushPromises()

    expect(wrapper.text()).toContain('Dávka č. 2 · 03/2026')
    expect(wrapper.text()).toContain('Jen období 03/2026')
    expect(wrapper.text()).not.toContain('2026-03')
    wrapper.unmount()
  })
})
