import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'

vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({
    t: (key: string, parameters?: Record<string, string | number>) =>
      parameters ? `${key} ${Object.values(parameters).join(' ')}` : key,
    locale: { value: 'cs' },
  }),
}))

import TakeoverAccountingCheckSection from '@/components/payroll/takeover/TakeoverAccountingCheckSection.vue'
import type { PayrollTakeoverAccountingCell } from '@/api/payrollMigrationReconciliation'

function cell(reference: number, accounting: number): PayrollTakeoverAccountingCell {
  const difference = reference - accounting
  const matches = Math.abs(difference) <= 100
  return {
    reference_minor: reference,
    accounting_minor: accounting,
    difference_minor: difference,
    status: matches ? 'match' : 'differs',
    hint: matches ? null : accounting === 0 ? 'not_posted' : accounting > reference ? 'accounting_higher' : 'accounting_lower',
  }
}

describe('TakeoverAccountingCheckSection', () => {
  it('ukáže stav měsíce, účty a vysvětlení rozdílu', () => {
    const wrapper = mount(TakeoverAccountingCheckSection, {
      props: {
        check: {
          metrics: [
            { metric: 'gross_employment', accounts: ['521'], side: 'debit' },
            { metric: 'insurance_payable', accounts: ['336'], side: 'credit' },
          ],
          months: [
            { period: '2026-01', status: 'match', metrics: { gross_employment: cell(5_000_000, 5_000_000), insurance_payable: cell(2_270_000, 2_270_000) } },
            { period: '2026-02', status: 'differs', metrics: { gross_employment: cell(5_200_000, 6_000_000), insurance_payable: cell(2_000_000, 2_000_000) } },
            { period: '2026-03', status: 'not_posted', metrics: { gross_employment: cell(3_000_000, 0), insurance_payable: cell(1_000_000, 0) } },
          ],
          totals: { gross_employment: cell(13_200_000, 11_000_000), insurance_payable: cell(5_270_000, 4_270_000) },
          tolerance_minor: 100,
        },
      },
    })

    expect(wrapper.find('[data-test="takeover-accounting-status-2026-01"]').text())
      .toBe('payroll.migration_reconciliation.accounting.status.match')
    expect(wrapper.find('[data-test="takeover-accounting-status-2026-03"]').text())
      .toBe('payroll.migration_reconciliation.accounting.status.not_posted')
    const february = wrapper.find('[data-test="takeover-accounting-2026-02-gross_employment"]').text()
    expect(february).toContain('payroll.migration_reconciliation.accounting.side_debit 521')
    expect(february).toContain('payroll.migration_reconciliation.accounting.explain.gross_higher')
    expect(wrapper.find('[data-test="takeover-accounting-2026-03-insurance_payable"]').text())
      .toContain('payroll.migration_reconciliation.accounting.explain.not_posted')
  })
})
