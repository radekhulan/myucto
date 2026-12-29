import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const m = vi.hoisted(() => ({
  preview: vi.fn(),
  xmlUrl: vi.fn(
    (year: number, form: string, variant: string, discoveredOn?: string) =>
      `/payroll/reports/tax-statement?year=${year}&form=${form}&variant=${variant}`
      + (discoveredOn ? `&d_zjist=${discoveredOn}` : ''),
  ),
  download: vi.fn(),
  success: vi.fn(),
  error: vi.fn(),
  routeQuery: {} as Record<string, string>,
  replace: vi.fn(),
  canRead: vi.fn((permission: string) =>
    permission === 'payroll.reports' || permission === 'reports.export'),
}))

vi.mock('@/api/payroll', () => ({
  payrollApi: { taxStatementPreview: m.preview, taxStatementXmlUrl: m.xmlUrl },
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ canRead: m.canRead }),
}))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: m.success, error: m.error }),
}))
vi.mock('@/utils/downloadFile', () => ({ downloadApiFile: m.download }))
// Panel čte z adresy jen rok z prokliku hlídače termínů; plný router by sem
// přitáhl celý strom rout kvůli jedné hodnotě v dotazu.
vi.mock('vue-router', () => ({
  useRoute: () => ({ path: '/payroll', query: m.routeQuery }),
  useRouter: () => ({ replace: m.replace }),
  RouterLink: { props: ['to'], template: '<a><slot /></a>' },
}))
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ t: (key: string) => key, locale: { value: 'cs-CZ' } }),
}))

import PayrollTaxStatementPanel from '@/pages/payroll/PayrollTaxStatementPanel.vue'

function preview(overrides: Record<string, unknown> = {}) {
  return {
    year: 2025,
    statements: {
      dpzvd6: {
        form_code: 'dpzvd6',
        year: 2025,
        variant: 'B',
        months: [{
          month: 1,
          headcount: 4,
          advance_due: 48200,
          advance_withheld: 48200,
          prescribed: 0,
          annual_overpayment: 0,
          bonus_paid: 1260,
          adjustments: 1260,
          settled_amount: 46940,
          correction_difference: 0,
          remitted: 46940,
        }],
        total: {
          advance_due: 48200,
          advance_withheld: 48200,
          prescribed: 0,
          annual_overpayment: 0,
          bonus_paid: 1260,
          adjustments: 1260,
          settled_amount: 46940,
          correction_difference: 0,
          remitted: 46940,
        },
        annual_overpayment_total: 0,
        annual_bonus_top_up_total: 0,
        overpayment_payouts: [],
        workplaces: [{
          municipality_code: '554782',
          municipality_name: 'Hlavní město Praha',
          district_name: 'Hlavní město Praha',
          headcount: 4,
        }],
        non_resident_count: 0,
        warnings: ['Měsíce 2, 3 nemají schválený mzdový běh.'],
        ...(overrides.dpzvd6 as object ?? {}),
      },
      dpsvd2: {
        form_code: 'dpsvd2',
        year: 2025,
        variant: 'B',
        income_kind: '772',
        months: [],
        total: {
          tax_due_minor: 90000,
          tax_withheld_minor: 90000,
          due_with_return_minor: 0,
          declaration_linked_minor: 0,
          prescribed_minor: 0,
          settled_amount_minor: 90000,
          correction_difference_minor: 0,
          remitted_minor: 90000,
        },
        balance_minor: 0,
        warnings: [],
        ...(overrides.dpsvd2 as object ?? {}),
      },
    },
  }
}

describe('PayrollTaxStatementPanel', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.routeQuery = {}
    m.preview.mockResolvedValue(preview())
  })

  it('při lednové srážce za prosinec nabízí v roce 2027 jen DPSVD2', async () => {
    const data = preview()
    m.preview.mockResolvedValueOnce({ year: 2027, statements: { ...data.statements, dpzvd6: null } })
    const wrapper = mount(PayrollTaxStatementPanel, { props: { initialYear: 2028 } })
    await flushPromises()
    expect(wrapper.find('[data-test="tax-statement-months"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="tax-statement-withholding-balance"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('payroll.tax_statement.transition')
  })

  it('opens the year the deadline watcher linked to, not its own default', async () => {
    // Hlídač termínů posílá rok nepodaného vyúčtování; bez něj by účetní
    // stáhla XML za jiné období, než na které klikla.
    m.routeQuery = { taxStatementYear: '2023' }
    mount(PayrollTaxStatementPanel, { props: { initialYear: 2026 } })
    await flushPromises()

    expect(m.preview).toHaveBeenCalledWith(2023, 'B')
  })

  it('ignores a nonsense year in the address', async () => {
    m.routeQuery = { taxStatementYear: 'letos' }
    mount(PayrollTaxStatementPanel, { props: { initialYear: 2026 } })
    await flushPromises()

    expect(m.preview).toHaveBeenCalledWith(2025, 'B')
  })

  it('writes a chosen year into its own address key, keeping keys of the other panels', async () => {
    m.routeQuery = { annualReportYear: '2024' }
    const wrapper = mount(PayrollTaxStatementPanel, { props: { initialYear: 2026 } })
    await flushPromises()
    // Samotné otevření přehledu adresu nemění.
    expect(m.replace).not.toHaveBeenCalled()

    await wrapper.get('[data-test="tax-statement-year"]').setValue('2022')
    await flushPromises()

    expect(m.preview).toHaveBeenLastCalledWith(2022, 'B')
    expect(m.replace).toHaveBeenCalledWith({ query: { annualReportYear: '2024', taxStatementYear: '2022' } })
  })

  it('defaults to the previous year, because the statement is filed after the year ends', async () => {
    const wrapper = mount(PayrollTaxStatementPanel, { props: { initialYear: 2026 } })
    await flushPromises()

    expect(m.preview).toHaveBeenCalledWith(2025, 'B')
    expect(wrapper.get('[data-test="payroll-tax-statement"]').text())
      .toContain('payroll.tax_statement.title')
    expect(wrapper.get('[data-test="tax-statement-workplaces"]').text())
      .toContain('Hlavní město Praha')
  })

  it('shows the warnings from both statements without duplicating them', async () => {
    m.preview.mockResolvedValue(preview({
      dpsvd2: { warnings: ['Měsíce 2, 3 nemají schválený mzdový běh.'] },
    }))
    const wrapper = mount(PayrollTaxStatementPanel, { props: { initialYear: 2026 } })
    await flushPromises()

    const warnings = wrapper.get('[data-test="tax-statement-warnings"]').findAll('li')
    expect(warnings).toHaveLength(1)
    expect(warnings[0]?.text()).toContain('nemají schválený mzdový běh')
  })

  it('reloads when the reported year changes', async () => {
    const wrapper = mount(PayrollTaxStatementPanel, { props: { initialYear: 2026 } })
    await flushPromises()

    await wrapper.get('[data-test="tax-statement-year"]').setValue('2024')
    await flushPromises()

    expect(m.preview).toHaveBeenLastCalledWith(2024, 'B')
  })

  it('asks for the discovery date only for a supplementary statement', async () => {
    const wrapper = mount(PayrollTaxStatementPanel, { props: { initialYear: 2026 } })
    await flushPromises()
    expect(wrapper.find('[data-test="tax-statement-discovered-on"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="tax-statement-additional-difference"]').exists()).toBe(false)

    await wrapper.get('[data-test="tax-statement-variant"]').setValue('D')
    await flushPromises()

    expect(wrapper.find('[data-test="tax-statement-discovered-on"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="tax-statement-additional-difference"]').exists()).toBe(true)
    expect(m.preview).toHaveBeenLastCalledWith(2025, 'D')
  })

  it('downloads each form separately, because they are two filings', async () => {
    const wrapper = mount(PayrollTaxStatementPanel, { props: { initialYear: 2026 } })
    await flushPromises()

    const buttons = wrapper.findAll('button')
    const dpz = buttons.find(button => button.text().includes('download_dpzvd6'))
    expect(dpz).toBeTruthy()
    await dpz?.trigger('click')
    await flushPromises()

    expect(m.xmlUrl).toHaveBeenCalledWith(2025, 'dpzvd6', 'B', undefined)
    expect(m.download).toHaveBeenCalledWith(
      '/payroll/reports/tax-statement?year=2025&form=dpzvd6&variant=B',
      'dpzvd6-2025.xml',
    )
    expect(m.success).toHaveBeenCalled()
  })

  it('shows missing taken-over months as a blocker and does not offer the download', async () => {
    m.preview.mockResolvedValue(preview({
      dpzvd6: {
        blockers: ['Za měsíce 1–9 chybí u 1 zaměstnanců převzaté úhrny.'],
        takeover_gaps: [{ employee_id: 5, employee_name: 'Syntetická osoba', missing_months: [1, 2, 3] }],
        taken_over_months: [1],
        months: [{ ...preview().statements.dpzvd6.months[0], taken_over: true }],
      },
    }))
    const wrapper = mount(PayrollTaxStatementPanel, { props: { initialYear: 2026 } })
    await flushPromises()

    expect(wrapper.get('[data-test="tax-statement-blockers"]').text())
      .toContain('chybí u 1 zaměstnanců převzaté úhrny')
    // U koho: proklik na kartu osoby, kde se počáteční stavy doplňují.
    expect(wrapper.find('[data-test="takeover-gap-link-5"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="tax-statement-taken-over"]').exists()).toBe(true)
    const dpz = wrapper.findAll('button').find(button => button.text().includes('download_dpzvd6'))
    await dpz?.trigger('click')
    await flushPromises()
    expect(m.download).not.toHaveBeenCalled()
  })

  const gap = { dpsvd2: { prior_withholding: { suggested_month: 1, month: null, amount_minor: null } } }

  it('doplní srážku ze mzdy vyplacené mimo aplikaci do náhledu i do XML srážkové daně', async () => {
    m.preview.mockResolvedValue(preview(gap))
    const wrapper = mount(PayrollTaxStatementPanel, { props: { initialYear: 2026 } })
    await flushPromises()

    expect(wrapper.get('[data-test="tax-statement-prior-apply"]').attributes('disabled')).toBeDefined()
    await wrapper.get('[data-test="tax-statement-prior-amount"]').setValue('450.5')
    await wrapper.get('[data-test="tax-statement-prior"]').trigger('submit')
    await flushPromises()
    const prior = { month: 1, amount_minor: 45050 }
    expect(m.preview).toHaveBeenLastCalledWith(2025, 'B', prior)

    for (const form of ['download_dpsvd2', 'download_dpzvd6']) {
      await wrapper.findAll('button').find(button => button.text().includes(form))?.trigger('click')
      await flushPromises()
    }
    expect(m.xmlUrl).toHaveBeenCalledWith(2025, 'dpsvd2', 'B', undefined, prior)
    expect(m.xmlUrl).toHaveBeenCalledWith(2025, 'dpzvd6', 'B', undefined)

    await wrapper.get('[data-test="tax-statement-prior-clear"]').trigger('click')
    await flushPromises()
    expect(m.preview).toHaveBeenLastCalledWith(2025, 'B')
  })

  it('dovolí potvrdit nulu a jiný rok začíná bez doplněné částky', async () => {
    m.preview.mockResolvedValue(preview(gap))
    const wrapper = mount(PayrollTaxStatementPanel, { props: { initialYear: 2026 } })
    await flushPromises()
    await wrapper.get('[data-test="tax-statement-prior-amount"]').setValue('0')
    await wrapper.get('[data-test="tax-statement-prior"]').trigger('submit')
    await flushPromises()
    expect(m.preview).toHaveBeenLastCalledWith(2025, 'B', { month: 1, amount_minor: 0 })

    m.preview.mockResolvedValue(preview())
    await wrapper.get('[data-test="tax-statement-year"]').setValue('2024')
    await flushPromises()
    expect(m.preview).toHaveBeenLastCalledWith(2024, 'B')
    expect(wrapper.find('[data-test="tax-statement-prior"]').exists()).toBe(false)
  })

  it('odmítnutý rok 2027 jde opravit doplněním prosincové srážky', async () => {
    m.preview.mockRejectedValueOnce({
      response: { data: { error: { message: 'Vyúčtování se nepodává.', prior_withholding_month: 1 } } },
    })
    const wrapper = mount(PayrollTaxStatementPanel, { props: { initialYear: 2028 } })
    await flushPromises()
    expect(wrapper.find('[data-test="tax-statement-error"]').exists()).toBe(true)

    await wrapper.get('[data-test="tax-statement-prior-amount"]').setValue('450')
    await wrapper.get('[data-test="tax-statement-prior"]').trigger('submit')
    await flushPromises()
    expect(m.preview).toHaveBeenLastCalledWith(2027, 'B', { month: 1, amount_minor: 45000 })
    expect(wrapper.find('[data-test="tax-statement-error"]').exists()).toBe(false)
  })

  it('reports a refused year instead of rendering an empty statement', async () => {
    m.preview.mockRejectedValue({
      response: { data: { error: { message: 'Za zvolený rok není žádný schválený mzdový běh.' } } },
    })
    const wrapper = mount(PayrollTaxStatementPanel, { props: { initialYear: 2026 } })
    await flushPromises()

    expect(wrapper.get('[data-test="tax-statement-error"]').text())
      .toContain('Za zvolený rok není žádný schválený mzdový běh.')
    expect(wrapper.find('[data-test="tax-statement-months"]').exists()).toBe(false)
  })

  /**
   * Bez práva na export zmizí obě tlačítka a zůstala prázdná lišta nad
   * tabulkou plnou čísel — účetní z toho četla, že XML nejde sestavit.
   */
  it('bez práva exportovat vysvětlí, proč tam žádné tlačítko není', async () => {
    m.canRead.mockImplementation((permission: string) => permission === 'payroll.reports')
    const wrapper = mount(PayrollTaxStatementPanel, { props: { initialYear: 2026 } })
    await flushPromises()

    expect(wrapper.get('[data-test="tax-statement-read-only"]').text())
      .toContain('payroll.tax_statement.export_not_allowed')
  })
})
