import { ref } from 'vue'
import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  // Parametry se vypíšou jen u textu postavení, ostatní testy porovnávají samotné klíče.
  useI18n: () => ({ locale: ref('cs-CZ'), t: (key: string, params?: Record<string, unknown>) =>
    key === 'checks.nonprofit_tax_findings.posture' ? `T:${key} ${JSON.stringify(params)}` : `T:${key}`,
    te: (key: string) => ['checks.nonprofit_tax_findings.assessment_legal_profile_conflict', 'checks.nonprofit_tax_findings.legal_profile_unavailable',
      'checks.nonprofit_tax_findings.assessment_prior_year_stale', 'checks.nonprofit_tax_findings.postures.narrow_vpp', 'checks.nonprofit_tax_findings.postures.broad_vpp'].includes(key) }),
}))
vi.mock('../../../api/closing', () => ({ closingApi: { checkFindings: vi.fn() } }))

import CheckFindings from '@/components/accounting/CheckFindings.vue'

function mountFor(checkKey: string) {
  return mount(CheckFindings, {
    props: {
      checkKey,
      label: 'K3',
      value: { kind: 'document', count: 1, findings: [{ doc_id: 5, doc_no: 'F1', amount: 100, issues: ['marked_paid_unposted'] }] },
    },
    global: { stubs: { RouterLink: { template: '<a><slot /></a>' }, Modal: { template: '<div><slot /></div>' } } },
  })
}

describe('CheckFindings — počet v řádku', () => {
  it('nový výsledek kontroly přebije dříve načtený detail', async () => {
    const { closingApi } = await import('../../../api/closing')
    vi.mocked(closingApi.checkFindings).mockResolvedValue({ key: 'x', severity: 'warning', ok: false, value: { count: 9, findings: [] } })
    const wrapper = mount(CheckFindings, {
      props: { checkKey: 'x', label: 'X', periodId: 3, value: { count: 9, findings: [{ doc_id: 1 }] } },
      global: { stubs: { RouterLink: { template: '<a><slot /></a>' }, Modal: { template: '<div><slot /></div>' } } },
    })
    await wrapper.find('button').trigger('click')
    await flushPromises()
    await wrapper.setProps({ value: { count: 0, findings: [] } })
    expect(wrapper.find('button').exists()).toBe(false)
  })
})

describe('CheckFindings — nález marked_paid_unposted', () => {
  it('u přijatých faktur má vlastní popisek bez GoPay', async () => {
    const wrapper = mountFor('paid_purchases_open_saldo')
    await wrapper.find('button').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('checks.issue.marked_paid_unposted_payable')
  })

  it('u vydaných faktur zůstává popisek s GoPay', async () => {
    const wrapper = mountFor('paid_invoices_open_saldo')
    await wrapper.find('button').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('checks.issue.marked_paid_unposted')
    expect(wrapper.text()).not.toContain('marked_paid_unposted_payable')
  })
})

describe('CheckFindings FX', () => {
  it('nedoložený zůstatek zůstane neznámý a ukáže přeložitelný důvod', async () => {
    const wrapper = mount(CheckFindings, {
      props: { checkKey: 'fx_open_items', label: 'FX', value: { kind: 'document', count: 1,
        findings: [{ doc_type: 'invoice', doc_id: 7, amount: null, currency: 'EUR', issues: ['fx_settlement_unproven'] }] } },
      global: { stubs: { RouterLink: { template: '<a><slot /></a>' }, Modal: { template: '<div><slot /></div>' } } },
    })
    await wrapper.find('button').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('checks.issue.fx_settlement_unproven')
    expect(wrapper.text()).not.toContain('0,00')
    expect(wrapper.text()).toContain('EUR')
  })
})

it.each([
  [{ applicable: false, complete: false }, 'not_applicable'],
  [{ applicable: true, complete: false }, 'pending'],
  [{ applicable: true, complete: true }, 'completed'],
])('shows deferred tax assessment state %j', (value, key) => {
  const wrapper = mount(CheckFindings, { props: { checkKey: 'deferred_tax_assessment', label: 'Deferred tax', value } })
  expect(wrapper.text()).toContain(`checks.value.${key}`)
})

it.each([
  ['filing_required', 'other_taxable_income', true],
  ['filing_not_required', 'only_exempt_or_withheld_income', true],
  ['unassessed', 'assessment_incomplete', false],
])('ukáže předkontrolu SVJ %s', (status, reason, complete) => {
  const value = { applicable: true, complete, findings: [], svj_precheck: { status, reason, legal_basis: 'zdp_38mb_b', taxable_source_count: 2 } }
  const wrapper = mount(CheckFindings, { props: { checkKey: 'nonprofit_tax_assessment', label: 'Tax', value } })
  const text = wrapper.get('[data-test="svj-precheck"]').text()
  expect(text).toContain(`checks.svj_precheck.status.${status}`)
  expect(text).toContain(`checks.svj_precheck.reason.${reason}`)
  expect(wrapper.text()).toContain(complete ? 'checks.value.completed' : 'checks.value.pending')
})

it('neukáže předkontrolu SVJ u jiného poplatníka 504', () => {
  const wrapper = mount(CheckFindings, { props: { checkKey: 'nonprofit_tax_assessment', label: 'Tax', value: { applicable: true, complete: true, findings: [] } } })
  expect(wrapper.find('[data-test="svj-precheck"]').exists()).toBe(false)
})

it('ukáže upozornění posouzení J6 bez blokace (uzamčené období podle pravidel bez fondu)', () => {
  const value = { applicable: true, complete: true, findings: [], warnings: [{ code: 'fund_rules_outdated' }] }
  const wrapper = mount(CheckFindings, { props: { checkKey: 'nonprofit_tax_assessment', label: 'Tax', value } })
  expect(wrapper.get('[data-test="j6-warning"]').text()).toContain('checks.nonprofit_tax_warning.fund_rules_outdated')
  expect(wrapper.text()).toContain('checks.value.completed')
  const plain = mount(CheckFindings, { props: { checkKey: 'nonprofit_tax_assessment', label: 'Tax', value: { applicable: true, complete: true, findings: [], warnings: [] } } })
  expect(plain.find('[data-test="j6-warning"]').exists()).toBe(false)
})

describe('CheckFindings - ostatní položky', () => {
  it.each(['other_item_installments_overdue', 'other_item_vat_counter_account'])('nález %s odkazuje na detail položky', async checkKey => {
    const wrapper = mount(CheckFindings, {
      props: { checkKey, label: 'OI', value: { kind: 'document', count: 1,
        findings: [{ doc_type: 'other_item', doc_id: 42, doc_no: 'OP1', amount: 500 }] } },
      global: { stubs: {
        RouterLink: { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' },
        Modal: { template: '<div><slot /></div>' },
      } },
    })
    await wrapper.find('button').trigger('click')
    await flushPromises()
    expect(wrapper.find('a[data-to]').attributes('data-to')).toBe('{"name":"other-item-detail","params":{"id":42}}')
  })
})

it('nedokončené daňové posouzení vede odkazem na stránku svého období', () => {
  const link = (value: Record<string, unknown>, periodId: number | null = 7) => mount(CheckFindings, {
    props: { checkKey: 'nonprofit_tax_assessment', label: 'Tax', value, periodId },
    global: { stubs: { RouterLink: { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' } } },
  }).find('[data-test="nonprofit-tax-link"]')
  const open = { applicable: true, complete: false, findings: [{ code: 'assessment_missing' }] }
  expect(JSON.parse(link(open).attributes('data-to')!)).toEqual({ name: 'accounting-nonprofit-tax', params: { id: '7' } })
  // Odmítnutou revizi odkaz pojmenuje, stránka posouzení ji sama nepozná.
  const refused = { ...open, assessment_id: 9, findings: [{ code: 'assessment_prior_year_stale' }] }
  expect(JSON.parse(link(refused).attributes('data-to')!).query).toEqual({ rejected_assessment: '9' })
  expect(JSON.parse(link({ ...refused, findings: [{ code: 'sources_incomplete' }] }).attributes('data-to')!).query).toBeUndefined()
  expect(link({ ...open, complete: true }).exists()).toBe(false)
  expect(link({ ...open, applicable: false }).exists()).toBe(false)
  expect(link(open, null).exists()).toBe(false)
})

it('kontrolu, která selhala, popíše přeloženým důvodem místo syrového kódu', () => {
  const wrapper = mount(CheckFindings, { props: { checkKey: 'vat_clearing_stale', label: 'DPH', value: { reason: 'check_failed' } } })
  expect(wrapper.text()).toContain('T:checks.field.reason')
  expect(wrapper.text()).toContain('T:checks.value.check_failed')
})

describe('CheckFindings: vyrovnání DPH', () => {
  it('nález zúčtování DPH otevře tentýž náhled vyrovnání jako dialog podání mimo MyÚčto', async () => {
    const wrapper = mount(CheckFindings, {
      props: { checkKey: 'vat_clearing_stale', label: 'DPH', value: { kind: 'document', count: 1, findings: [{
        doc_type: 'journal_entry', doc_no: '07/2091', amount: 4200, note: 'Přiznání je podané',
        detail: { review: { year: 2091, month: 7, period_type: 'monthly', from: '2091-07', to: '2091-07', recommendation: 'post' } },
      }] } },
      global: { stubs: {
        RouterLink: { template: '<a><slot /></a>' }, Modal: { template: '<div><slot /></div>' },
        VatClearingReviewModal: { name: 'VatClearingReviewModal', props: ['range'], template: '<div data-testid="review-modal" />' },
      } },
    })
    await wrapper.find('button').trigger('click')
    await flushPromises()
    await wrapper.find('[data-testid="vat-clearing-review-open"]').trigger('click')

    const modal = wrapper.findComponent({ name: 'VatClearingReviewModal' })
    expect(modal.exists()).toBe(true)
    expect(modal.props('range')).toEqual({ periodicity: 'monthly', from: '2091-07', to: '2091-07' })
  })

  it('nález bez období ani jiná kontrola tlačítko vyrovnání nemají', async () => {
    const wrapper = mount(CheckFindings, {
      props: { checkKey: 'unposted_invoices', label: 'X', value: { kind: 'document', count: 1, findings: [{
        doc_no: 'F1', detail: { review: { period_type: 'monthly', from: '2091-07', to: '2091-07' } },
      }] } },
      global: { stubs: { RouterLink: { template: '<a><slot /></a>' }, Modal: { template: '<div><slot /></div>' } } },
    })
    await wrapper.find('button').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="vat-clearing-review-open"]').exists()).toBe(false)
  })
})

it('ukáže důvody nedokončeného daňového posouzení J6 včetně změny postavení', () => {
  const value = { applicable: true, complete: false, findings: [{ code: 'assessment_legal_profile_conflict', asserted: 'narrow_vpp', expected: 'broad_vpp' }, { code: 'future_code' }] }
  const wrapper = mount(CheckFindings, { props: { checkKey: 'nonprofit_tax_assessment', label: 'Tax', value } })
  // uzávěrka řekne, které postavení posouzení s kterým postavením profilu nesouhlasí.
  expect(wrapper.get('[data-test="nonprofit-tax-findings"]').text()).toBe('· T:checks.nonprofit_tax_findings.assessment_legal_profile_conflict'
    + ' (T:checks.nonprofit_tax_findings.posture {"asserted":"T:checks.nonprofit_tax_findings.postures.narrow_vpp","expected":"T:checks.nonprofit_tax_findings.postures.broad_vpp"}), future_code')
})

it('u změněného dřívějšího roku vypíše roky a zápisy zdroje, ze kterého posouzení čerpá', () => {
  const value = { applicable: true, complete: false, findings: [{ code: 'assessment_prior_year_stale', prior_years: [
    { period_id: 1, starts_on: '2024-01-01', ends_on: '2024-12-31', entry_ids: [11, 12], source_count: 3 },
    { period_id: 2, starts_on: '2025-01-01', ends_on: '2025-12-31', entry_ids: [], source_count: 0 }] }] }
  const wrapper = mount(CheckFindings, { props: { checkKey: 'nonprofit_tax_assessment', label: 'Tax', value } })
  const day = (d: string) => new Date(d + 'T00:00:00').toLocaleDateString('cs-CZ')
  expect(wrapper.get('[data-test="nonprofit-tax-findings"]').text()).toBe('· T:checks.nonprofit_tax_findings.assessment_prior_year_stale: '
    + `${day('2024-01-01')}–${day('2024-12-31')} (#11, #12, …); ${day('2025-01-01')}–${day('2025-12-31')}`)
})

it('u dvou zdrojů z jednoho zápisu nenaznačuje další skryté zápisy', () => {
  const value = { applicable: true, complete: false, findings: [{ code: 'assessment_prior_year_stale', prior_years: [
    { period_id: 1, starts_on: '2024-01-01', ends_on: '2024-12-31', entry_ids: [11], source_count: 2, entry_count: 1 }] }] }
  const wrapper = mount(CheckFindings, { props: { checkKey: 'nonprofit_tax_assessment', label: 'Tax', value } })
  expect(wrapper.get('[data-test="nonprofit-tax-findings"]').text()).toContain('(#11)')
})

it('u ručního posouzení bez druhu organizace a nedoložitelného profilu ukáže, proč', () => {
  const value = { applicable: true, complete: false, findings: [{ code: 'assessment_legal_profile_conflict', asserted: null, expected: 'svj' },
    { code: 'legal_profile_unavailable', message: 'Revize profilu nejde ověřit.' }] }
  const wrapper = mount(CheckFindings, { props: { checkKey: 'nonprofit_tax_assessment', label: 'Tax', value } })
  const text = wrapper.get('[data-test="nonprofit-tax-findings"]').text()
  expect(text).toContain('"asserted":"T:checks.nonprofit_tax_findings.postureManual","expected":"svj"')
  // Přeložený kód má přednost; česká hláška serveru by se v anglickém UI míchala s překladem.
  expect(text).toContain('T:checks.nonprofit_tax_findings.legal_profile_unavailable')
  expect(text).not.toContain('Revize profilu nejde ověřit.')
})

describe('CheckFindings: proaktivní kontroly po převodu', () => {
  it('zůstatek zúčtovacího účtu z dřívějška vede na výpis účtu a nálezy nesou parametry', async () => {
    const tSpy = vi.fn((key: string, params?: Record<string, unknown>) => params ? `T:${key}:${JSON.stringify(params)}` : `T:${key}`)
    const i18n = await import('vue-i18n')
    vi.spyOn(i18n, 'useI18n').mockReturnValue({ locale: ref('cs-CZ'), t: tSpy } as never)
    const wrapper = mount(CheckFindings, {
      props: { checkKey: 'clearing_accounts_breakdown', label: 'K', value: { kind: 'document', count: 2, findings: [
        { doc_type: 'account', doc_id: 17, doc_no: '261', amount: 500, issues: ['clearing_before_period'],
          detail: { clearing_before_period: { account: '261' } } },
        { doc_type: 'journal_entry', doc_id: 8, amount: 2.5, issues: ['clearing_difference'],
          detail: { clearing_difference: { account: '261', first_entry_id: 8, first_amount: 100, second_amount: -97.5 } } },
      ] } },
      global: { stubs: {
        RouterLink: { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' },
        Modal: { template: '<div><slot /></div>' },
      } },
    })
    await wrapper.find('button').trigger('click')
    await flushPromises()
    const links = wrapper.findAll('a[data-to]').map(a => JSON.parse(a.attributes('data-to')!))
    expect(links[0]).toMatchObject({ name: 'accounting-account-statement' })
    expect(JSON.stringify(links[0])).toContain('17')
    expect(tSpy).toHaveBeenCalledWith('checks.issue.clearing_before_period', expect.objectContaining({ account: '261' }))
    const diff = tSpy.mock.calls.find(c => c[0] === 'checks.issue.clearing_difference')!
    expect(diff[1]).toMatchObject({ account: '261' })
    expect(String(diff[1]!.first_amount)).toContain('100')
    expect(typeof diff[1]!.first_amount).toBe('string')
  })
})
