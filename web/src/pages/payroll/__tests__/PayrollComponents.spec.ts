import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { reactive, ref, type ComponentPublicInstance } from 'vue'
type SelectInstance = ComponentPublicInstance<{ modelValue: unknown }>

vi.mock('@/components/workspace/WorkspaceTeleport.vue', () => ({ default: { template: '<div><slot /></div>' } }))

const m = vi.hoisted(() => ({
  approveInputsBatch: vi.fn(),
  roundInputsWholeCrowns: vi.fn(),
  exportInputs: vi.fn(),
  routeQuery: {} as Record<string, string | string[]>,
  routerReplace: vi.fn(),
  components: vi.fn(),
  componentCatalog: vi.fn(),
  minimumRules: { non_monetary: 'excluded', codes: {} as Record<string, string>, kinds: { bonus: 'included', base_wage: 'included' } as Record<string, string>, fallback: 'manual_review' },
  recurringComponents: vi.fn(),
  inputs: vi.fn(),
  people: vi.fn(),
  person: vi.fn(),
  absenceContext: vi.fn(),
  accountOptions: vi.fn(),
  componentJmhzTargets: vi.fn(),
  componentJmhzMappings: vi.fn(),
  saveComponentJmhzMapping: vi.fn(),
  removeComponentJmhzMapping: vi.fn(),
  deleteComponent: vi.fn(),
  deleteRecurringComponent: vi.fn(),
  createComponent: vi.fn(),
  updateComponent: vi.fn(),
  createRecurringComponent: vi.fn(),
  createInput: vi.fn(),
  previewInput: vi.fn(),
  reverseMealInputsBatch: vi.fn(),
  previewInputImport: vi.fn(),
  applyInputImport: vi.fn(),
  riskySavings: vi.fn(),
  institutionAccounts: vi.fn(),
  canWrite: vi.fn(),
  toastSuccess: vi.fn(),
  toastError: vi.fn(),
  slugify: vi.fn(),
}))

// Stránka čte předvýběr z adresy (odkaz z karty zaměstnance), takže potřebuje
// router. Originál se rozprostře, ať zůstanou i ostatní exporty (RouterLink).
vi.mock('vue-router', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-router')>()),
  useRoute: () => ({ query: m.routeQuery }),
  useRouter: () => ({ replace: m.routerReplace }),
}))

vi.mock('@/api/payroll', () => ({
  payrollApi: {
    components: m.components,
    componentCatalog: m.componentCatalog,
    recurringComponents: m.recurringComponents,
    inputs: m.inputs,
    people: m.people,
    person: m.person,
    accountOptions: m.accountOptions,
    componentJmhzTargets: m.componentJmhzTargets,
    componentJmhzMappings: m.componentJmhzMappings,
    saveComponentJmhzMapping: m.saveComponentJmhzMapping,
    removeComponentJmhzMapping: m.removeComponentJmhzMapping,
    deleteComponent: m.deleteComponent,
    previewInputImport: m.previewInputImport,
    applyInputImport: m.applyInputImport,
    createComponent: m.createComponent,
    updateComponent: m.updateComponent,
    createRecurringComponent: m.createRecurringComponent,
    updateRecurringComponent: vi.fn(),
    deleteRecurringComponent: m.deleteRecurringComponent,
    materializeRecurringComponents: vi.fn(),
    previewInput: m.previewInput,
    reverseMealInputsBatch: m.reverseMealInputsBatch,
    createInput: m.createInput,
    updateInput: vi.fn(),
    approveInput: vi.fn(),
    approveInputsBatch: m.approveInputsBatch,
    roundInputsWholeCrowns: m.roundInputsWholeCrowns,
    exportInputs: m.exportInputs,
    riskySavings: m.riskySavings,
    institutionAccounts: m.institutionAccounts,
  },
}))

vi.mock('@/api/payrollAbsences', () => ({
  payrollAbsenceApi: {
    context: m.absenceContext,
  },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ canWrite: m.canWrite }),
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: m.toastSuccess, error: m.toastError }),
}))

vi.mock('@/api/slug', () => ({
  slugify: m.slugify,
}))

// `useFormat` (sdílené formátování) táhne @/i18n, které volá skutečné
// `createI18n` — továrna proto musí původní modul rozprostřít, ne nahradit.
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({
    t: (key: string, params?: Record<string, unknown>) => key === 'payroll.components.inputs.meal_entitlement_summary' ? `${key}:${JSON.stringify(params)}` : key,
    locale: ref('cs-CZ'),
  }),
}))

// Preference tabulek jdou přes Pinii a API; v testu stačí prázdné výchozí.
vi.mock('@/composables/useUserPrefs', async () => {
  const { computed } = await import('vue')
  return {
    ensurePrefsLoaded: () => Promise.resolve(),
    getPagePrefs: () => computed(() => ({})),
    patchPagePrefs: () => {},
  }
})

import PayrollComponents from '@/pages/payroll/PayrollComponents.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'

async function openMinimumCatalogEditor(existing = false) {
  const wrapper = mount(PayrollComponents)
  await flushPromises()
  await wrapper.findAll('button').find(button => button.text() === 'payroll.components.tabs.catalog')!.trigger('click')
  await flushPromises()
  await wrapper.findAll('button').find(button => button.text() === (existing ? 'common.edit' : 'payroll.components.catalog.add'))!.trigger('click')
  await flushPromises()
  return wrapper
}

describe('PayrollComponents', () => {
  afterEach(() => {
    vi.useRealTimers()
  })

  beforeEach(() => {
    vi.clearAllMocks()
    // Stránka se otevírá na aktuálním měsíci, takže bez zafixovaných hodin
    // testy s konkrétním obdobím přestanou platit prvního dalšího měsíce.
    vi.useFakeTimers({ shouldAdvanceTime: true })
    vi.setSystemTime(new Date(2026, 7, 12, 9, 0, 0))
    // Zúžení z adresy si nese jen ten test, který ho zadá — jinak by přeteklo
    // do dalších a ty by měřily něco jiného, než co mají v názvu.
    m.routeQuery = {}
    m.canWrite.mockReturnValue(true)
    // PayrollRiskySavingsPanel se načte po otevření vlastní záložky.
    m.riskySavings.mockResolvedValue({
      items: [],
      minimum_shift_eighths: 24,
      rate_basis_points: 400,
    })
    m.institutionAccounts.mockResolvedValue([])
    m.minimumRules = { non_monetary: 'excluded', codes: {}, kinds: { bonus: 'included', base_wage: 'included' }, fallback: 'manual_review' }
    m.componentCatalog.mockImplementation(async () => ({ components: await m.components(), minimum_wage_classification: m.minimumRules }))
    m.components.mockResolvedValue([{
      id: 5,
      supplier_id: 1,
      code: 'SYN_BONUS',
      name: 'Syntetická odměna',
      component_kind: 'bonus',
      value_kind: 'monetary',
      frequency_kind: 'one_off',
      tax_treatment: 'included',
      social_participation_treatment: 'included',
      social_treatment: 'included',
      health_participation_treatment: 'included',
      health_treatment: 'included',
      average_earning_treatment: 'included',
      enforcement_treatment: 'included',
      jmhz_treatment: 'included',
      statistics_treatment: 'included',
      accounting_debit_code: null,
      accounting_credit_code: null,
      annual_limit_minor: null,
      exemption_basket: null,
      valid_from: '2026-01-01',
      valid_to: null,
      is_active: true,
      row_version: 1,
      created_at: '2026-01-01 00:00:00',
      updated_at: '2026-01-01 00:00:00',
    }])
    m.recurringComponents.mockResolvedValue({
      recurring_components: [],
      total: 0,
      limit: 25,
      offset: 0,
    })
    // Seznam ručních vstupů se stránkuje na serveru — klient dostává stránku
    // plus celkový počet.
    m.inputs.mockResolvedValue({ total: 1, items: [{
      id: 9,
      supplier_id: 1,
      employee_id: 8,
      employee_name: 'Syntetická osoba',
      employment_id: 12,
      employment_code: 'SYN-HPP',
      relation_type: 'employment',
      component_id: 5,
      component_code: 'SYN_BONUS',
      component_name: 'Syntetická odměna',
      component_kind: 'bonus',
      value_kind: 'monetary',
      period_start: '2026-06-01',
      source_period_start: null,
      amount_minor: 25000,
      quantity_milliunits: null,
      source_kind: 'manual',
      external_id: 'synthetic-1',
      import_id: null,
      status: 'draft',
      component_snapshot_json: null,
      row_version: 1,
      created_by: 1,
      approved_by: null,
      approved_at: null,
      created_at: '2026-06-01 00:00:00',
      updated_at: '2026-06-01 00:00:00',
    }] })
    m.absenceContext.mockResolvedValue([{
      id: 12,
      employee_id: 8,
      code: 'SYN-HPP',
      relation_type: 'employment',
      status: 'active',
      full_name: 'Syntetická osoba',
    }])
    m.accountOptions.mockResolvedValue([
      {
        id: 1,
        account_code: '521',
        name: 'Mzdové náklady',
        account_type: 'expense',
        is_synthetic: false,
        parent_id: null,
        is_active: true,
      },
      {
        id: 2,
        account_code: '331',
        name: 'Zaměstnanci',
        account_type: 'liability',
        is_synthetic: false,
        parent_id: null,
        is_active: true,
      },
    ])
    m.componentJmhzTargets.mockResolvedValue({
      package_key: 'synthetic-package',
      manifest_sha256: 'a'.repeat(64),
      topology_hash: 'b'.repeat(64),
      targets: [{
        attribute_id: '10330',
        name: 'Pravidelné prémie a odměny',
        xsd_mapping: 'mzda.mzdaRozpad.odmenyPravidelne',
        data_type: 'číslo',
        monthly_marker: 'x',
        parent_attribute_id: '10328',
        ancestor_attribute_ids: ['10328'],
        aggregation_role: 'detail',
        aggregation_scope: 'employment',
      }],
    })
    m.componentJmhzMappings.mockResolvedValue([{
      component_id: 5,
      jmhz_treatment: 'included',
      status: 'missing',
      mapping: null,
    }])
    m.saveComponentJmhzMapping.mockResolvedValue({
      component_id: 5,
      jmhz_treatment: 'included',
      status: 'configured',
      mapping: {
        id: 1,
        component_definition_id: 5,
        package_key: 'synthetic-package',
        spec_manifest_sha256: 'a'.repeat(64),
        target_attribute_id: '10330',
        target_attribute_name: 'Pravidelné prémie a odměny',
        target_xsd_mapping: 'mzda.mzdaRozpad.odmenyPravidelne',
        is_active: true,
        disabled_at: null,
        row_version: 1,
        parent_attribute_id: '10328',
        ancestor_attribute_ids: ['10328'],
        aggregation_role: 'detail',
        aggregation_scope: 'employment',
        topology_hash: 'b'.repeat(64),
        is_current_package: true,
      },
    })
    m.removeComponentJmhzMapping.mockResolvedValue(undefined)
    m.deleteComponent.mockResolvedValue({ jmhz_mapping: 0 })
    m.deleteRecurringComponent.mockResolvedValue({})
    m.previewInputImport.mockResolvedValue({
      format: 'csv',
      source_name: 'synthetic.csv',
      period: '2026-06',
      content_hash: 'synthetic-hash',
      row_count: 1,
      accepted_count: 1,
      rejected_count: 0,
      duplicate_count: 0,
      rows: [],
      errors: [],
      duplicates: [],
    })
    m.applyInputImport.mockResolvedValue({
      id: 20,
      status: 'accepted',
      accepted_count: 1,
      rejected_count: 0,
      duplicate_count: 0,
      replayed: false,
      rows: [],
    })
    m.slugify.mockResolvedValue('ceska-odmena')
    m.createRecurringComponent.mockResolvedValue({})
    m.createComponent.mockResolvedValue({})
    m.updateComponent.mockResolvedValue({})
    m.createInput.mockResolvedValue({})
    m.previewInput.mockResolvedValue({
      support_status: 'supported',
      blocker: null,
      annual_limit_exceeded: false,
      annual_limit_minor: null,
      annual_used_minor: null,
      annual_after_minor: null,
      exemption_basket: null,
    })
  })

  it('keeps hazardous-work savings out of the monthly-input workflow', async () => {
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    expect(wrapper.text()).not.toContain('payroll.risky_savings.title')
    expect(m.riskySavings).not.toHaveBeenCalled()

    const riskyTab = wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.risky_savings')
    await riskyTab!.trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('payroll.risky_savings.title')
    // Hodiny jsou zafixované na 12. 8. 2026; obrazovka se otevírá na
    // zpracovávaném měsíci, tedy na červenci.
    expect(m.riskySavings).toHaveBeenCalledWith('2026-07')
  })

  it('uses at most three backend requests while mounting the default inputs tab', async () => {
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    const requestCount = [
      m.components,
      m.recurringComponents,
      m.inputs,
      m.absenceContext,
      m.accountOptions,
      m.componentJmhzTargets,
      m.componentJmhzMappings,
    ].reduce((total, request) => total + request.mock.calls.length, 0)

    expect(requestCount).toBeLessThanOrEqual(3)
    wrapper.unmount()
  })

  /**
   * Zúžení z karty zaměstnance musí jít na server u OBOU seznamů — opakovaných
   * složek i mzdových vstupů. Vstupy dřív zužoval prohlížeč nad načtenou
   * stránkou, takže vztah z jiné strany se tiše neprojevil.
   */
  it('sends the narrowing to the server for both recurring components and inputs', async () => {
    m.routeQuery = { employment: '12' }
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.recurring')!
      .trigger('click')
    await flushPromises()

    expect(m.recurringComponents).toHaveBeenLastCalledWith(12, { limit: 25, offset: 0 })
    expect(m.inputs).toHaveBeenLastCalledWith(
      expect.any(String),
      { limit: 100, offset: 0 },
      12,
      {},
      null,
    )
    wrapper.unmount()
  })

  /**
   * Listování stránkami zúžení neztrácí — jinak se po prvním kliknutí na pager
   * seznam tiše rozšířil zpátky na celou firmu.
   */
  it('keeps the narrowing while paging', async () => {
    m.routeQuery = { employment: '12' }
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    const vm = wrapper.vm as unknown as {
      goToRecurringPage: (page: number) => void
      goToInputsPage: (page: number) => void
    }

    vm.goToRecurringPage(2)
    vm.goToInputsPage(2)
    await flushPromises()

    expect(m.recurringComponents).toHaveBeenLastCalledWith(12, { limit: 25, offset: 25 })
    expect(m.inputs).toHaveBeenLastCalledWith(
      expect.any(String),
      { limit: 100, offset: 100 },
      12,
      {},
      null,
    )
    wrapper.unmount()
  })

  /**
   * Prázdné zúžení se pojmenuje větou, ne tichou prázdnou tabulkou — ale
   * u ZNÁMÉHO vztahu bez obviňování odkazu. Vztah 12 je v nabídce, takže
   * „odkaz zestaral, vztah k firmě nepatří" by o něm lhalo.
   */
  it('names an empty narrowing without blaming the link when the relation is known', async () => {
    m.routeQuery = { employment: '12' }
    m.inputs.mockResolvedValue({ total: 0, items: [] })
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    const notice = wrapper.find('[data-test="payroll-focus-notice"]')
    expect(notice.exists()).toBe(true)
    expect(notice.text()).toContain('payroll.agendas.focus.empty_named')
    expect(notice.text()).not.toContain('payroll.agendas.focus.missing')
    wrapper.unmount()
  })

  /** Vztah, který nikde není, je opravdu slepý odkaz — ten se pojmenovat musí. */
  it('still reports a narrowing to an unknown relation as a blind link', async () => {
    m.routeQuery = { employment: '999' }
    m.inputs.mockResolvedValue({ total: 0, items: [] })
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    expect(wrapper.get('[data-test="payroll-focus-notice"]').text())
      .toContain('payroll.agendas.focus.missing')
    wrapper.unmount()
  })

  /**
   * Nabídka vztahů (`/payroll/time/context`) vynechává archivované a
   * nenastoupivší vztahy, takže odkaz z karty zaměstnance na takový vztah v ní
   * není. Předpisy přesto existují a server je vrací — seznam je musí vypsat
   * a lišta nesmí tvrdit, že odkaz zestaral.
   */
  it('lists recurring assignments of a relation missing from the offer without calling the link stale', async () => {
    m.routeQuery = { employment: '48', tab: 'recurring' }
    m.recurringComponents.mockResolvedValue({
      recurring_components: [{
        id: 77,
        employee_id: 40,
        employment_id: 48,
        employee_name: 'Syntetická Archivní',
        employment_code: 'SYN-ARCH',
        component_id: 5,
        component_name: 'Syntetická odměna',
        component_code: 'SYN_BONUS',
        calculation_kind: 'fixed_amount',
        amount_minor: 25000,
        rate_basis_points: null,
        valid_from: '2024-01-01',
        valid_to: '2025-12-31',
        allocation_rule: 'full_month',
        maximum_amount_minor: null,
        note: null,
        is_active: true,
        row_version: 1,
      }],
      total: 1,
      limit: 25,
      offset: 0,
    })
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    const notice = wrapper.get('[data-test="payroll-focus-notice"]')
    expect(notice.text()).toContain('payroll.agendas.focus.title')
    expect(notice.text()).not.toContain('payroll.agendas.focus.missing')
    expect(wrapper.get('[data-layout="desktop"]').text()).toContain('SYN-ARCH')
    // Předpis skončil loni — v celé historii se nesmí tvářit jako platný.
    expect(wrapper.get('[data-layout="desktop"]').find('[data-state]').attributes('data-state'))
      .toBe('expired')
    expect(wrapper.find('[data-testid="payroll-recurring-all-periods"]').exists()).toBe(true)
    // Server předpisy podle období nefiltruje, takže přepínač rozsahu by tu
    // byl ovládací prvek, který nic nedělá.
    expect(wrapper.find('[data-test="payroll-scope-picker"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('scopes the embedded recurring editor to the selected relationship and month', async () => {
    m.routeQuery = { employment: '999', tab: 'inputs', period: '2026-10' }
    m.components.mockResolvedValue([{ id: 5, name: 'Syntetický pravidelný předpis', is_active: true, frequency_kind: 'regular' }])
    const wrapper = mount(PayrollComponents, {
      props: { inlineRecurring: { employmentId: 12, period: '2027-01', formId: 'recurring-form' } },
    })
    await flushPromises()
    expect(m.recurringComponents).toHaveBeenCalledWith(12, { limit: 25, offset: 0 })
    expect(m.inputs).not.toHaveBeenCalled()
    await wrapper.get('[data-test="payroll-recurring-list"]').findAll('button')
      .find(button => button.text() === 'payroll.components.recurring.add')!.trigger('click')

    const form = wrapper.get('[data-test="payroll-recurring-editor"]')
    expect(form.attributes('id')).toBe('recurring-form')
    expect(form.find('[data-test="payroll-recurring-person"]').exists()).toBe(false)
    expect(form.find('[data-test="payroll-recurring-employment"]').exists()).toBe(false)
    await form.get('input[inputmode="decimal"]').setValue('150')
    expect(wrapper.vm.dirty).toBe(true)
    await form.trigger('submit')
    await flushPromises()
    expect(m.createRecurringComponent).toHaveBeenCalledWith(expect.objectContaining({
      employment_id: 12, component_id: 5, amount_minor: 15000, valid_from: '2027-01-01',
    }))
    expect(wrapper.emitted('recurringChanged')).toHaveLength(1)
    expect(wrapper.vm.dirty).toBe(false)
    wrapper.unmount()
  })

  /**
   * Rozsah se nabízí jen při zúžení na jeden vztah a mění DOTAZ, ne jen pohled:
   * server dostane `period_to`, jinak by přepínač jen přebarvil tlačítko.
   */
  it('sends the month range to the server and to the export while narrowed to one relation', async () => {
    m.routeQuery = { employment: '12', period: '2026-06', scope: 'year' }
    const page = await m.inputs()
    m.inputs.mockResolvedValue({
      ...page,
      summary: { total: 3, draft_total: 0, amount_total_minor: 25000, draft_amount_total_minor: 0 },
    })
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    expect(wrapper.find('[data-test="payroll-scope-picker"]').exists()).toBe(true)
    expect(m.inputs).toHaveBeenLastCalledWith(
      '2026-01',
      { limit: 100, offset: 0 },
      12,
      {},
      null,
      '2026-12',
    )

    await wrapper.get('[data-testid="payroll-inputs-export-xlsx"]').trigger('click')
    await flushPromises()
    expect(m.exportInputs).toHaveBeenLastCalledWith('xlsx', '2026-01', 12, { period_to: '2026-12' })

    // Zpátky na měsíc: dotaz je zase jednoměsíční, bez `period_to`.
    await wrapper.get('[data-test="payroll-scope-month"]').trigger('click')
    await flushPromises()
    expect(m.inputs).toHaveBeenLastCalledWith(
      '2026-06',
      { limit: 100, offset: 0 },
      12,
      {},
      null,
    )
    wrapper.unmount()
  })

  /**
   * Meze rozsahu „vše" jsou technický sentinel (1990-01…2099-12; server období
   * vyžaduje vždy). Do textu na obrazovce se nesmí dostat — „leden 1990 –
   * prosinec 2099" uživateli neřekne nic a vypadá jako rozbitá data.
   */
  it('never shows the sentinel bounds of the whole-history range', async () => {
    m.routeQuery = { employment: '12', period: '2026-06', scope: 'all' }
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    const vm = wrapper.vm as unknown as { listPeriodLabel: string }

    expect(vm.listPeriodLabel).toBe('payroll.agendas.scope.all_periods')
    expect(wrapper.text()).not.toContain('1990')
    expect(wrapper.text()).not.toContain('2099')

    // Rok je konkrétní rozpětí, to se vypsat má.
    await wrapper.get('[data-test="payroll-scope-year"]').trigger('click')
    await flushPromises()
    expect(vm.listPeriodLabel).toBe('leden 2026 – prosinec 2026')

    // A měsíční pohled ukazuje dál jen vybraný měsíc.
    await wrapper.get('[data-test="payroll-scope-month"]').trigger('click')
    await flushPromises()
    expect(vm.listPeriodLabel).toBe('červen 2026')
    wrapper.unmount()
  })

  /**
   * V rozsahu je na obrazovce osm měsíců pod sebou. Bez sloupce s obdobím
   * nejde poznat, který řádek patří kam — desítky řádků téže složky se liší
   * jen částkou. V měsíčním pohledu by sloupec jen opakoval hlavičku.
   */
  it('shows the period column only over a range', async () => {
    const base = (await m.inputs()).items[0]
    m.inputs.mockReset()
    m.inputs.mockResolvedValue({
      total: 2,
      items: [
        { ...base, id: 31, period_start: '2026-06-01', amount_minor: 25000 },
        { ...base, id: 32, period_start: '2026-02-01', amount_minor: 27000 },
      ],
    })
    m.routeQuery = { employment: '12', period: '2026-06', scope: 'year' }
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    const desktop = wrapper.get('[data-layout="desktop"]')
    expect(desktop.text()).toContain('payroll.components.fields.period')
    expect(wrapper.get('[data-testid="payroll-input-period-31"]').text()).toBe('červen 2026')
    expect(wrapper.get('[data-testid="payroll-input-period-32"]').text()).toBe('únor 2026')
    expect(wrapper.get('[data-layout="mobile"]').text()).toContain('únor 2026')

    await wrapper.get('[data-test="payroll-scope-month"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="payroll-input-period-31"]').exists()).toBe(false)
    wrapper.unmount()
  })

  /** Bez zúžení se rozsah nenabízí — nad celou firmou by „Vše" byl výpis roků všech lidí. */
  it('does not offer the range without a narrowing', async () => {
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    expect(wrapper.find('[data-test="payroll-scope-picker"]').exists()).toBe(false)
    wrapper.unmount()
  })

  /**
   * Hromadné akce server nad rozsahem odmítá (422) schválně — jedou nad jedním
   * obdobím. Tlačítko se proto nad rozsahem nenabízí vůbec a místo něj je
   * věta, proč tam není.
   */
  it('hides the bulk actions over a range and says why', async () => {
    m.routeQuery = { employment: '12', period: '2026-06', scope: 'all' }
    const page = await m.inputs()
    m.inputs.mockResolvedValue({
      ...page,
      summary: { total: 12, draft_total: 4, amount_total_minor: 25000, draft_amount_total_minor: 25000 },
    })
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    expect(wrapper.find('[data-testid="payroll-inputs-approve-all"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="payroll-inputs-cancel-matching"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="payroll-inputs-select-page"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="payroll-inputs-batch-range-note"]').text())
      .toContain('payroll.components.inputs.batch_range_blocked')

    // Po návratu na měsíc jsou hromadné akce zpátky.
    await wrapper.get('[data-test="payroll-scope-month"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="payroll-inputs-approve-all"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="payroll-inputs-batch-range-note"]').exists()).toBe(false)
    wrapper.unmount()
  })

  /**
   * Kontrola běhu `inputs_not_whole_crowns` vede sem: jedním kliknutím se
   * haléřové vstupy období (zúžené na vztah z odkazu) zaokrouhlí nahoru
   * a co server nezměnil, zůstane pod lištou s důvodem.
   */
  it('does not round inputs when the confirmation dialog is cancelled', async () => {
    m.routeQuery = { employment: '12', period: '2026-05' }
    m.roundInputsWholeCrowns.mockResolvedValueOnce({
      preview_hash: 'abc',
      rounded: [{ id: 9, employee_name: 'Syntetická osoba', component_name: 'Provize', from_minor: 123450, to_minor: 123500 }],
      skipped: [],
    })
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    await wrapper.get('[data-testid="payroll-inputs-round-whole-crowns"]').trigger('click')
    await flushPromises()
    wrapper.findComponent(ConfirmDialog).vm.$emit('cancel')
    await flushPromises()

    expect(wrapper.findComponent(ConfirmDialog).exists()).toBe(false)
    expect(m.roundInputsWholeCrowns).toHaveBeenCalledTimes(1)
    expect(m.roundInputsWholeCrowns).toHaveBeenCalledWith(expect.objectContaining({ dry_run: true }))
    wrapper.unmount()
  })

  it('rounds inputs of the period up to whole crowns and lists what stayed', async () => {
    m.routeQuery = { employment: '12', period: '2026-05' }
    const confirm = vi.spyOn(window, 'confirm')
    m.roundInputsWholeCrowns.mockResolvedValue({
      preview_hash: 'abc',
      rounded: [{ id: 9, employee_name: 'Syntetická osoba', component_name: 'Provize', from_minor: 123450, to_minor: 123500 }],
      skipped: [{ id: 10, employee_name: 'Syntetická osoba', component_name: 'Provize', amount_minor: 50050, reason: 'Uzamčeno během.' }],
    })
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    await wrapper.get('[data-testid="payroll-inputs-round-whole-crowns"]').trigger('click')
    await flushPromises()
    expect(m.roundInputsWholeCrowns).toHaveBeenCalledWith({ period: '2026-05', filter: { employment_id: 12 }, dry_run: true })
    const dialog = wrapper.findComponent(ConfirmDialog)
    expect(dialog.exists()).toBe(true)
    dialog.vm.$emit('confirm')
    await flushPromises()

    expect(confirm).not.toHaveBeenCalled()
    expect(wrapper.findComponent(ConfirmDialog).exists()).toBe(false)
    expect(m.roundInputsWholeCrowns).toHaveBeenLastCalledWith({ period: '2026-05', filter: { employment_id: 12 }, preview_hash: 'abc' })
    expect(wrapper.get('[data-testid="payroll-inputs-batch-failures"]').text())
      .toContain('Syntetická osoba · Provize: Uzamčeno během.')
    expect(m.toastSuccess).toHaveBeenCalledWith('payroll.components.inputs.round_whole_crowns_done')
    confirm.mockRestore()
    wrapper.unmount()
  })

  /*
   * Schvalovat 500 vstupů po jednom je zhruba tisíc kliknutí. Hromadné
   * schválení bere celé období, ne jen zobrazenou stránku — blokátor běhu
   * drží měsíc, ne stránka.
   */
  it('approves every draft input of the period in one request', async () => {
    m.approveInputsBatch.mockResolvedValue({ approved: [9], skipped: [], failed: [] })
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    const button = wrapper.get('[data-testid="payroll-inputs-approve-all"]')
    expect(button.text()).toContain('payroll.components.inputs.approve_matching')
    await button.trigger('click')
    await flushPromises()

    expect(m.approveInputsBatch).toHaveBeenCalledWith({
      period: expect.any(String),
      filter: {},
      after_id: 0,
    })
    expect(m.toastSuccess).toHaveBeenCalledWith('payroll.components.inputs.approve_all_done')
    wrapper.unmount()
  })

  /**
   * „Schválit" počítalo koncepty ze zobrazené stránky: na straně bez konceptu
   * tlačítko zmizelo, i když měsíc držel stovky konceptů. Rozhoduje souhrn
   * serveru za celý filtr.
   */
  it('offers the bulk approval from the whole-filter summary, not from the page', async () => {
    const approvedRow = {
      ...(await m.inputs()).items[0],
      status: 'approved',
    }
    m.inputs.mockReset()
    m.inputs.mockResolvedValue({
      total: 480,
      items: [approvedRow],
      summary: { total: 480, draft_total: 312, amount_total_minor: 1_000_000, draft_amount_total_minor: 600_000 },
      groups: null,
      group_total: null,
      facets: { components: [], imports: [] },
    })
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    const summary = wrapper.get('[data-testid="payroll-inputs-summary"]')
    expect(summary.text()).toContain('payroll.components.inputs.summary')
    expect(wrapper.find('[data-testid="payroll-inputs-approve-all"]').exists()).toBe(true)
    wrapper.unmount()
  })

  /** Filtr z adresy jde na server a hromadná akce dostane TENTÝŽ výřez. */
  it('reads the filter from the URL and approves exactly the filtered drafts', async () => {
    m.routeQuery = { tab: 'inputs', period: '2026-06', status: 'draft', q: 'Novák', import: '7' }
    m.approveInputsBatch.mockResolvedValue({
      approved: [9],
      skipped: [],
      failed: [],
      remaining: 0,
      complete: true,
      next_after_id: 9,
    })
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    expect(m.inputs).toHaveBeenLastCalledWith(
      '2026-06',
      { limit: 100, offset: 0 },
      undefined,
      { q: 'Novák', status: 'draft', import_id: 7 },
      null,
    )
    await wrapper.get('[data-testid="payroll-inputs-approve-all"]').trigger('click')
    await flushPromises()
    expect(m.approveInputsBatch).toHaveBeenCalledWith({
      period: '2026-06',
      filter: { q: 'Novák', status: 'draft', import_id: 7 },
      after_id: 0,
    })
    wrapper.unmount()
  })

  /** Export dostane tentýž filtr i zúžení na vztah jako výpis, ne jen stránku. */
  it('exports the whole current filter and blocks another export meanwhile', async () => {
    m.routeQuery = { tab: 'inputs', period: '2026-06', status: 'draft', q: 'Novák', employment: '12' }
    const page = await m.inputs()
    m.inputs.mockResolvedValue({
      ...page,
      summary: { total: 480, draft_total: 1, amount_total_minor: 25000, draft_amount_total_minor: 25000 },
    })
    let finish: () => void = () => {}
    m.exportInputs.mockImplementationOnce(() => new Promise<void>((resolve) => { finish = resolve }))
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    await wrapper.get('[data-testid="payroll-inputs-export-xlsx"]').trigger('click')
    expect(m.exportInputs).toHaveBeenCalledWith('xlsx', '2026-06', 12, { q: 'Novák', status: 'draft' })
    expect(wrapper.get('[data-testid="payroll-inputs-export-pdf"]').attributes('disabled')).toBeDefined()
    finish()
    await flushPromises()
    expect(wrapper.get('[data-testid="payroll-inputs-export-pdf"]').attributes('disabled')).toBeUndefined()

    m.exportInputs.mockRejectedValueOnce(new Error('export_too_large'))
    await wrapper.get('[data-testid="payroll-inputs-export-pdf"]').trigger('click')
    await flushPromises()
    expect(m.exportInputs).toHaveBeenLastCalledWith('pdf', '2026-06', 12, { q: 'Novák', status: 'draft' })
    expect(m.toastError).toHaveBeenCalled()
    wrapper.unmount()
  })

  /** Export vstupů je v hlavičce na každé záložce, ne jen v souhrnu vstupů. */
  it('offers the input export from the page header and switches to the inputs tab', async () => {
    m.routeQuery = { tab: 'catalog', period: '2026-06' }
    const page = await m.inputs()
    m.inputs.mockResolvedValue({
      ...page,
      summary: { total: 480, draft_total: 0, amount_total_minor: 25000, draft_amount_total_minor: 0 },
    })
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    expect(wrapper.find('[data-testid="payroll-inputs-summary"]').exists()).toBe(false)

    await wrapper.get('[data-testid="payroll-header-export"]').trigger('click')
    await wrapper.get('[data-testid="payroll-header-export-pdf"]').trigger('click')
    await flushPromises()

    expect(m.exportInputs).toHaveBeenCalledWith('pdf', '2026-06', undefined, {})
    expect(wrapper.find('[data-testid="payroll-header-export-menu"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="payroll-inputs-summary"]').exists()).toBe(true)
    wrapper.unmount()
  })

  /** Neschválené vstupy zůstanou na obrazovce seskupené po důvodu, ne jen první v toastu. */
  it('keeps grouped failure reasons of a bulk approval on screen', async () => {
    m.approveInputsBatch.mockResolvedValue({
      approved: [],
      skipped: [],
      failed: [
        { id: 9, code: 'benefit_limit_exceeded', message: 'Limit benefitu.' },
        { id: 10, code: 'benefit_limit_exceeded', message: 'Limit benefitu.' },
      ],
      remaining: 2,
      complete: true,
      next_after_id: 10,
    })
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    await wrapper.get('[data-testid="payroll-inputs-approve-all"]').trigger('click')
    await flushPromises()

    const failures = wrapper.get('[data-testid="payroll-inputs-batch-failures"]')
    expect(failures.findAll('li')).toHaveLength(1)
    expect(failures.text()).toContain('payroll.components.inputs.batch_failed_row')
    wrapper.unmount()
  })

  /** Koncept z importu jde opravit; schválený importovaný ne. */
  it('offers editing for imported drafts but not for approved imported inputs', async () => {
    const base = (await m.inputs()).items[0]
    m.inputs.mockReset()
    m.inputs.mockResolvedValue({
      total: 2,
      items: [
        { ...base, id: 21, source_kind: 'import', import_id: 3, status: 'draft' },
        { ...base, id: 22, source_kind: 'import', import_id: 3, status: 'approved' },
      ],
    })
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    const rows = wrapper.get('[data-layout="desktop"]').findAll('tbody tr')
    expect(rows[0].find('[data-testid="payroll-input-edit"]').exists()).toBe(true)
    expect(rows[1].find('[data-testid="payroll-input-edit"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('otevře editor vstupu v bočním panelu a neposune seznam', async () => {
    const scrollIntoView = vi.fn()
    const original = HTMLElement.prototype.scrollIntoView
    HTMLElement.prototype.scrollIntoView = scrollIntoView
    try {
      const wrapper = mount(PayrollComponents)
      await flushPromises()

      await wrapper.get('[data-layout="desktop"]').get('[data-testid="payroll-input-edit"]').trigger('click')
      await flushPromises()

      expect(wrapper.get('[role="dialog"]').find('[data-testid="payroll-input-editor"]').exists()).toBe(true)
      expect(scrollIntoView).not.toHaveBeenCalled()
      wrapper.unmount()
    } finally {
      HTMLElement.prototype.scrollIntoView = original
    }
  })

  it('renders matching desktop tables and mobile cards from one API contract', async () => {
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    expect(wrapper.get('[data-layout="desktop"]').text()).toContain('Syntetická osoba')
    expect(wrapper.get('[data-layout="mobile"]').text()).toContain('Syntetická osoba')
    expect(wrapper.get('[data-layout="mobile"]').text()).toContain('SYN_BONUS')
    wrapper.unmount()
  })

  // Nabídka vztahů se dřív skládala ze seznamu osob a detailu KAŽDÉ z nich —
  // u padesáti zaměstnanců padesát jedna požadavků při každém otevření stránky.
  // Počet požadavků na nabídku nesmí růst s počtem lidí, ať jich přijde kolik chce.
  it('builds the relation offer from one bulk call, not one request per employee', async () => {
    m.absenceContext.mockResolvedValue(Array.from({ length: 50 }, (_unused, index) => ({
      id: 100 + index,
      employee_id: 200 + index,
      code: `SYN-${index}`,
      relation_type: 'employment',
      status: 'active',
      full_name: `Syntetická osoba ${index}`,
    })))

    const wrapper = mount(PayrollComponents)
    await flushPromises()

    expect(m.absenceContext).toHaveBeenCalledTimes(1)
    expect(m.people).not.toHaveBeenCalled()
    expect(m.person).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('keeps apply disabled until the exact file has a successful dry-run', async () => {
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    const importTab = wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.import')
    await importTab!.trigger('click')

    const fileInput = wrapper.get('[data-testid="payroll-import-file"]')
    const file = new File([
      'employment_id;employment_code;component_code;amount_minor;external_id\n'
      + '12;SYN-HPP;SYN_BONUS;25000;synthetic-1',
    ], 'synthetic.csv', { type: 'text/csv' })
    Object.defineProperty(fileInput.element, 'files', { value: [file], configurable: true })
    await fileInput.trigger('change')
    await vi.waitFor(() => {
      const previewButton = wrapper.findAll('button')
        .find(button => button.text() === 'payroll.components.import.preview')
      expect(previewButton!.attributes('disabled')).toBeUndefined()
    })

    const apply = wrapper.get('[data-testid="payroll-import-apply"]')
    expect(apply.attributes('disabled')).toBeDefined()
    await apply.trigger('click')
    expect(m.applyInputImport).not.toHaveBeenCalled()

    const preview = wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.import.preview')
    await preview!.trigger('click')
    await flushPromises()
    expect(m.previewInputImport).toHaveBeenCalledTimes(1)
    const enabledApply = wrapper.get('[data-testid="payroll-import-apply"]')
    expect(enabledApply.attributes('disabled')).toBeUndefined()

    await enabledApply.trigger('click')
    await flushPromises()
    expect(m.applyInputImport).toHaveBeenCalledTimes(1)
    expect(m.applyInputImport.mock.calls[0][0]).toMatchObject({
      format: 'csv',
      source_name: 'synthetic.csv',
    })
    expect(m.applyInputImport.mock.calls[0][0].content_base64).not.toBe('')
    wrapper.unmount()
  })

  it('does not expose import controls without payroll input write permission', async () => {
    m.canWrite.mockImplementation((permission: string) => permission !== 'payroll.inputs.write')
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    const importTab = wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.import')
    await importTab!.trigger('click')

    expect(wrapper.find('[data-testid="payroll-import-file"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="payroll-import-apply"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('accepts a supported file dropped into the import zone', async () => {
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    const importTab = wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.import')
    await importTab!.trigger('click')

    const file = new File([
      'employment_id;component_code;amount_minor\n12;SYN_BONUS;25000',
    ], 'synthetic.xlsx', {
      type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    })
    await wrapper.get('[data-testid="payroll-import-dropzone"]').trigger('drop', {
      dataTransfer: { files: [file] },
    })

    await vi.waitFor(() => {
      expect(wrapper.get('[data-testid="payroll-import-selected"]').attributes('title')).toBe('synthetic.xlsx')
      const previewButton = wrapper.findAll('button')
        .find(button => button.text() === 'payroll.components.import.preview')
      expect(previewButton!.attributes('disabled')).toBeUndefined()
    })

    const unsupported = new File(['unsupported'], 'synthetic.txt', { type: 'text/plain' })
    await wrapper.get('[data-testid="payroll-import-dropzone"]').trigger('drop', {
      dataTransfer: { files: [unsupported] },
    })
    expect(wrapper.find('[data-testid="payroll-import-selected"]').exists()).toBe(false)
    const previewButton = wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.import.preview')
    expect(previewButton!.attributes('disabled')).toBeDefined()
    wrapper.unmount()
  })

  it('requires a reason for explicit eligibility of an ambiguous component', async () => {
    const wrapper = await openMinimumCatalogEditor()
    await wrapper.get('[data-testid="payroll-component-name"]').setValue('Syntetická vlastní prémie')
    await wrapper.get('[data-testid="payroll-component-code"]').setValue('SYN_CUSTOM_MIN')
    wrapper.getComponent<SelectInstance>('[data-testid="payroll-component-kind"]').vm.$emit('update:modelValue', 'premium')
    await flushPromises()
    wrapper.getComponent<SelectInstance>('[data-testid="payroll-component-minimum-treatment"]').vm.$emit('update:modelValue', 'included')
    await flushPromises()
    await wrapper.findAll('button').find(button => button.text() === 'common.save')!.trigger('click')
    expect(m.createComponent).not.toHaveBeenCalled()
    await wrapper.get('[data-testid="payroll-component-minimum-reason"]').setValue('Syntetické posouzení odměny za běžnou práci')
    await wrapper.findAll('button').find(button => button.text() === 'common.save')!.trigger('click'); await flushPromises()
    expect(m.createComponent).toHaveBeenCalledWith(expect.objectContaining({ minimum_wage_treatment: 'included', minimum_wage_reason: 'Syntetické posouzení odměny za běžnou práci' }))
    expect(m.createComponent.mock.calls[0][0]).not.toHaveProperty('effective_minimum_wage_treatment')
    expect(m.createComponent.mock.calls[0][0]).not.toHaveProperty('minimum_wage_treatment_editable')
    wrapper.unmount()
  })

  it('keeps unspecified custom eligibility null instead of inferring it from tax treatment', async () => {
    const wrapper = await openMinimumCatalogEditor()
    await wrapper.get('[data-testid="payroll-component-name"]').setValue('Syntetická neurčená prémie')
    await wrapper.get('[data-testid="payroll-component-code"]').setValue('SYN_UNKNOWN_MIN')
    wrapper.getComponent<SelectInstance>('[data-testid="payroll-component-kind"]').vm.$emit('update:modelValue', 'premium'); await flushPromises()
    expect(wrapper.getComponent<SelectInstance>('[data-testid="payroll-component-minimum-treatment"]').props('modelValue')).toBeNull()
    await wrapper.findAll('button').find(button => button.text() === 'common.save')!.trigger('click'); await flushPromises()
    expect(m.createComponent).toHaveBeenCalledWith(expect.objectContaining({ tax_treatment: 'included', minimum_wage_treatment: null, minimum_wage_reason: null }))
    wrapper.unmount()
  })

  it('uses server code and non-monetary precedence without permitting statutory overrides', async () => {
    m.minimumRules.codes = { SYN_CODE_MIN: 'excluded' }
    const wrapper = await openMinimumCatalogEditor()
    await wrapper.get('[data-testid="payroll-component-name"]').setValue('Syntetická složka')
    await wrapper.get('[data-testid="payroll-component-code"]').setValue('SYN_CODE_MIN')
    expect(wrapper.find('[data-testid="payroll-component-minimum-treatment"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="payroll-component-minimum-effective"]').text()).toContain('inclusion.excluded')
    await wrapper.get('[data-testid="payroll-component-code"]').setValue('SYN_UNRESOLVED')
    wrapper.getComponent<SelectInstance>('[data-testid="payroll-component-kind"]').vm.$emit('update:modelValue', 'premium'); await flushPromises()
    expect(wrapper.find('[data-testid="payroll-component-minimum-treatment"]').exists()).toBe(true)
    wrapper.getComponent<SelectInstance>('[data-testid="payroll-component-minimum-treatment"]').vm.$emit('update:modelValue', 'included'); await flushPromises()
    await wrapper.get('[data-testid="payroll-component-minimum-reason"]').setValue('Syntetické původní posouzení')
    wrapper.getComponent<SelectInstance>('[data-testid="payroll-component-value-kind"]').vm.$emit('update:modelValue', 'non_monetary'); await flushPromises()
    expect(wrapper.find('[data-testid="payroll-component-minimum-treatment"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="payroll-component-minimum-effective"]').text()).toContain('inclusion.excluded')
    wrapper.getComponent<SelectInstance>('[data-testid="payroll-component-value-kind"]').vm.$emit('update:modelValue', 'monetary'); await flushPromises()
    expect(wrapper.getComponent<SelectInstance>('[data-testid="payroll-component-minimum-treatment"]').props('modelValue')).toBeNull()
    expect((wrapper.get('[data-testid="payroll-component-minimum-reason"]').element as HTMLTextAreaElement).value).toBe('')
    wrapper.unmount()
  })

  it('honours an immutable server row and omits resolver fields from updates', async () => {
    const rows = await m.components()
    m.components.mockResolvedValue([{ ...rows[0], minimum_wage_treatment: null, effective_minimum_wage_treatment: 'excluded', minimum_wage_treatment_editable: false }])
    const wrapper = await openMinimumCatalogEditor(true)
    expect(wrapper.find('[data-testid="payroll-component-minimum-treatment"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="payroll-component-minimum-effective"]').text()).toContain('inclusion.excluded')
    await wrapper.findAll('button').find(button => button.text() === 'common.save')!.trigger('click'); await flushPromises()
    expect(m.updateComponent).toHaveBeenCalled()
    const payload = m.updateComponent.mock.calls[0][2]
    expect(payload).not.toHaveProperty('minimum_wage_treatment')
    expect(payload).not.toHaveProperty('minimum_wage_reason')
    expect(payload).not.toHaveProperty('effective_minimum_wage_treatment')
    wrapper.unmount()
  })

  it('creates the code from the name until the user edits it manually', async () => {
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    const catalogTab = wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.catalog')
    await catalogTab!.trigger('click')
    await flushPromises()
    const addButton = wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.catalog.add')
    await addButton!.trigger('click')

    // Číselník mezd vyžaduje verzálkový kód (`^[A-Z0-9][A-Z0-9._-]{0,63}$`),
    // proto se odvozuje klientsky a synchronně — bez serverového /api/slug.
    await wrapper.get('[data-testid="payroll-component-name"]').setValue('Česká odměna')
    await flushPromises()

    expect(m.slugify).not.toHaveBeenCalled()
    const codeInput = wrapper.get('[data-testid="payroll-component-code"]')
    expect((codeInput.element as HTMLInputElement).value).toBe('CESKA_ODMENA')

    await codeInput.setValue('VLASTNI_KOD')
    await wrapper.get('[data-testid="payroll-component-name"]').setValue('Jiný název')
    await flushPromises()

    expect((codeInput.element as HTMLInputElement).value).toBe('VLASTNI_KOD')
    wrapper.unmount()
  })

  it('při kolizi s existující složkou přidá k odvozenému kódu suffix', async () => {
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.catalog')!
      .trigger('click')
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.catalog.add')!
      .trigger('click')

    // V katalogu už existuje složka s kódem SYN_BONUS — tenhle název na něj
    // slugifikuje, takže se musí odlišit suffixem, ne spadnout na serveru.
    await wrapper.get('[data-testid="payroll-component-name"]').setValue('Syn bonus')
    await flushPromises()

    const codeInput = wrapper.get('[data-testid="payroll-component-code"]')
    expect((codeInput.element as HTMLInputElement).value).toBe('SYN_BONUS_2')
    wrapper.unmount()
  })

  it('uses searchable selectors including account suggestions in the catalogue editor', async () => {
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    expect(m.accountOptions).not.toHaveBeenCalled()

    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.catalog')!
      .trigger('click')
    await flushPromises()
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.catalog.add')!
      .trigger('click')
    await flushPromises()
    expect(m.accountOptions).toHaveBeenCalledTimes(1)

    const editor = wrapper.get('[data-testid="payroll-component-editor"]')
    expect(editor.find('select').exists()).toBe(false)
    expect(editor.findAll('[role="combobox"]').length).toBe(15)

    const debit = editor.get('[data-testid="payroll-component-debit"]')
    await debit.get('input').trigger('focus')
    expect(wrapper.text()).toContain('Mzdové náklady')
    const credit = editor.get('[data-testid="payroll-component-credit"]')
    await credit.get('input').trigger('focus')
    expect(wrapper.text()).toContain('Zaměstnanci')
    wrapper.unmount()
  })

  it('configures an explicit JMHZ target for an included component', async () => {
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.catalog')!
      .trigger('click')
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.jmhz.configure')!
      .trigger('click')

    const editor = wrapper.get('[data-testid="payroll-jmhz-mapping-editor"]')
    await editor.get('[role="combobox"]').trigger('focus')
    await wrapper.findAll('[role="option"]')
      .find(option => option.text().includes('10330'))!
      .trigger('click')
    await editor.findAll('button').find(button => button.text() === 'common.save')!.trigger('click')
    await flushPromises()

    expect(m.saveComponentJmhzMapping).toHaveBeenCalledWith(5, '10330', null)
    expect(m.toastSuccess).toHaveBeenCalledWith('payroll.components.jmhz.saved')
    wrapper.unmount()
  })

  it('posune editor mapování JMHZ i úpravy složky do zorného pole nad dlouhým katalogem', async () => {
    const scrollIntoView = vi.fn()
    const original = HTMLElement.prototype.scrollIntoView
    HTMLElement.prototype.scrollIntoView = scrollIntoView
    try {
      const wrapper = mount(PayrollComponents)
      await flushPromises()
      await wrapper.findAll('button')
        .find(button => button.text() === 'payroll.components.tabs.catalog')!
        .trigger('click')
      await flushPromises()

      await wrapper.findAll('button')
        .find(button => button.text() === 'payroll.components.jmhz.configure')!
        .trigger('click')
      await flushPromises()
      const jmhzEditor = wrapper.get('[data-testid="payroll-jmhz-mapping-editor"]')
      expect(scrollIntoView).toHaveBeenCalledTimes(1)
      expect(scrollIntoView.mock.contexts[0]).toBe(jmhzEditor.element)
      expect(scrollIntoView).toHaveBeenLastCalledWith({ behavior: 'smooth', block: 'start' })

      await wrapper.findAll('button')
        .find(button => button.text() === 'common.edit')!
        .trigger('click')
      await flushPromises()
      const componentEditor = wrapper.get('[data-testid="payroll-component-editor"]')
      expect(scrollIntoView).toHaveBeenCalledTimes(2)
      expect(scrollIntoView.mock.contexts[1]).toBe(componentEditor.element)
      wrapper.unmount()
    } finally {
      HTMLElement.prototype.scrollIntoView = original
    }
  })

  it('smaže dosud nepoužitou mzdovou složku po potvrzení', async () => {
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.catalog')!
      .trigger('click')
    await flushPromises()

    await wrapper.findAll('[data-testid="payroll-component-delete"]')[0].trigger('click')
    await flushPromises()

    expect(m.deleteComponent).toHaveBeenCalledWith(5, 1)
    expect(m.toastSuccess).toHaveBeenCalledWith('payroll.components.catalog.deleted')
    expect(wrapper.text()).not.toContain('Syntetická odměna')
    wrapper.unmount()
  })

  it('smaže předpis jen přes bezpečný backendový guard', async () => {
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    m.recurringComponents
      .mockResolvedValueOnce({
        recurring_components: [{
          id: 31,
          employee_id: 8,
          employment_id: 12,
          employee_name: 'Syntetická osoba',
          employment_code: 'SYN-HPP',
          component_id: 5,
          component_name: 'Syntetická odměna',
          component_code: 'SYN_BONUS',
          calculation_kind: 'fixed_amount',
          amount_minor: 25000,
          rate_basis_points: null,
          valid_from: '2026-01-01',
          valid_to: null,
          allocation_rule: 'full_month',
          maximum_amount_minor: null,
          note: null,
          is_active: true,
          row_version: 2,
        }],
        total: 1,
        limit: 25,
        offset: 0,
      })
      .mockResolvedValueOnce({
        recurring_components: [],
        total: 0,
        limit: 25,
        offset: 0,
      })
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.recurring')!
      .trigger('click')
    await flushPromises()

    await wrapper.findAll('[data-testid="payroll-recurring-delete"]')[0].trigger('click')
    await flushPromises()

    expect(m.deleteRecurringComponent).toHaveBeenCalledWith(31, 2)
    expect(m.toastSuccess).toHaveBeenCalledWith('payroll.components.recurring.deleted')
    wrapper.unmount()
  })

  /**
   * Odstupné jde jen do úhrnu příjmu 10286, do rozpadu mzdy nepatří. Štítek
   * „Chybí mapování" by účetní nutil zařadit ho tam, kam nepatří.
   */
  it('složku mimo rozpad mzdy neoznačí jako chybějící zařazení', async () => {
    m.componentJmhzMappings.mockResolvedValue([{
      component_id: 5,
      jmhz_treatment: 'included',
      status: 'outside_breakdown',
      mapping: null,
    }])
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.catalog')!
      .trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('payroll.components.jmhz.status.outside_breakdown')
    expect(wrapper.text()).not.toContain('payroll.components.jmhz.status.missing')
    wrapper.unmount()
  })

  it('výběr jediné složky ve filtru zůstane ve vstupech', async () => {
    m.routeQuery = reactive<Record<string, string>>({ tab: 'inputs' })
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    m.routeQuery.component = '5'
    await flushPromises()
    expect(wrapper.find('[data-testid="payroll-inputs-filter-component"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('vybere osobu myší podle čísla kteréhokoli z jejích vztahů', async () => {
    m.absenceContext.mockResolvedValue([
      { id: 12, employee_id: 8, code: 'SYN-HPP', full_name: 'První', relation_type: 'employment', status: 'active' },
      { id: 13, employee_id: 8, code: 'SYN-DPP', full_name: 'První', relation_type: 'dpp', status: 'active' },
      { id: 14, employee_id: 9, code: 'SYN-002', full_name: 'Druhá', relation_type: 'dpp', status: 'active' },
    ])
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    const field = wrapper.get('[data-test="payroll-inputs-filter-employee"] input')
    await field.trigger('focus')
    await field.setValue('syn-hpp')
    await vi.waitFor(() => expect(wrapper.findAll('[role="option"]')).toHaveLength(1))
    const option = wrapper.get('[role="option"]')
    expect(option.text()).toContain('SYN-DPP')
    await option.trigger('click')
    expect(m.routerReplace).toHaveBeenCalledWith({ query: expect.objectContaining({ employee: '8' }) })
    wrapper.unmount()
  })

  it('odkaz z blokace otevře zařazení konkrétní složky do JMHZ v číselníku', async () => {
    m.routeQuery = { tab: 'catalog', component: '5', panel: 'jmhz' }
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    const editor = wrapper.find('[data-testid="payroll-jmhz-mapping-editor"]')
    expect(editor.exists()).toBe(true)
    expect(editor.text()).toContain('Syntetická odměna')
    wrapper.unmount()
  })

  /**
   * Souhrnný nález „složky nemají zařazení do JMHZ" vede na `?jmhz=missing`.
   * Stránka parametr nečetla a otevřela celý číselník, takže účetní hledala
   * nezařazené složky mezi všemi.
   */
  it('souhrnný odkaz z blokace vyfiltruje číselník na složky s tímtéž problémem', async () => {
    const [base] = await m.components() as Array<Record<string, unknown>>
    m.components.mockResolvedValue([
      base,
      { ...base, id: 6, code: 'SYN_OK', name: 'Syntetická mzda zařazená' },
      { ...base, id: 7, code: 'SYN_REVIEW', name: 'Syntetická složka ke kontrole', jmhz_treatment: 'manual_review' },
    ])
    m.componentJmhzMappings.mockResolvedValue([
      { component_id: 5, jmhz_treatment: 'included', status: 'missing', mapping: null },
      { component_id: 6, jmhz_treatment: 'included', status: 'configured', mapping: null },
      { component_id: 7, jmhz_treatment: 'manual_review', status: 'manual_review', mapping: null },
    ])
    m.routeQuery = { tab: 'catalog', jmhz: 'missing' }
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    expect(wrapper.text()).toContain('SYN_BONUS')
    expect(wrapper.text()).not.toContain('SYN_OK')
    expect(wrapper.text()).not.toContain('SYN_REVIEW')
    expect(wrapper.find('[data-testid="payroll-component-jmhz-filter"]').text())
      .toContain('payroll.components.jmhz_filter.missing')

    await wrapper.get('[data-testid="payroll-component-jmhz-filter-clear"]').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('SYN_OK')
    wrapper.unmount()
  })

  it('keeps the payroll catalogue usable when JMHZ configuration cannot load', async () => {
    m.componentJmhzTargets.mockRejectedValue(new Error('synthetic JMHZ failure'))
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.catalog')!
      .trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('Syntetická odměna')
    expect(m.toastError).toHaveBeenCalledWith('synthetic JMHZ failure')
    wrapper.unmount()
  })

  it('does not keep the payroll page loading while JMHZ configuration is pending', async () => {
    m.componentJmhzTargets.mockReturnValue(new Promise(() => undefined))
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.catalog')!
      .trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('Syntetická odměna')
    expect(wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.jmhz.configure')!
      .attributes('disabled')).toBeDefined()
    wrapper.unmount()
  })

  it('converts percentages and ordinary quantities to API integer units', async () => {
    const regularComponent = {
      id: 6,
      supplier_id: 1,
      code: 'PRAVIDELNA',
      name: 'Pravidelná složka',
      component_kind: 'bonus',
      value_kind: 'monetary',
      frequency_kind: 'regular',
      tax_treatment: 'included',
      social_participation_treatment: 'included',
      social_treatment: 'included',
      health_participation_treatment: 'included',
      health_treatment: 'included',
      average_earning_treatment: 'included',
      enforcement_treatment: 'included',
      jmhz_treatment: 'included',
      statistics_treatment: 'included',
      accounting_debit_code: null,
      accounting_credit_code: null,
      annual_limit_minor: null,
      valid_from: '2026-01-01',
      valid_to: null,
      is_active: true,
      row_version: 1,
      created_at: '2026-01-01 00:00:00',
      updated_at: '2026-01-01 00:00:00',
    }
    m.components.mockResolvedValue([
      regularComponent,
      {
        ...regularComponent,
        id: 7,
        code: 'JEDNORAZOVA',
        name: 'Jednorázová složka',
        frequency_kind: 'one_off',
      },
    ])
    const wrapper = mount(PayrollComponents)
    await flushPromises()

    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.recurring')!
      .trigger('click')
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.recurring.add')!
      .trigger('click')
    const calculation = wrapper.get('[data-testid="payroll-recurring-calculation"]')
    await calculation.get('input').trigger('focus')
    await wrapper.findAll('[role="option"]')
      .find(option => option.text() === 'payroll.components.calculation.employment_gross_basis_points')!
      .trigger('click')
    await wrapper.get('[data-testid="payroll-recurring-rate"]').setValue('12.5')
    await wrapper.get('[data-test="payroll-recurring-editor"]').trigger('submit')
    await flushPromises()
    expect(m.createRecurringComponent).toHaveBeenCalledWith(expect.objectContaining({
      rate_basis_points: 1250,
    }))

    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.inputs')!
      .trigger('click')
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.inputs.add')!
      .trigger('click')
    await wrapper.get('[data-testid="payroll-input-amount"]').setValue('250')
    await wrapper.get('[data-testid="payroll-input-quantity"]').setValue('1.75')
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.inputs.preview')!
      .trigger('click')
    await flushPromises()
    expect(m.previewInput).toHaveBeenCalledWith(expect.objectContaining({
      quantity_milliunits: 1750,
    }))
    wrapper.unmount()
  })

  it('filters monthly input employments by the selected employee', async () => {
    m.absenceContext.mockResolvedValue([
      {
        id: 12,
        employee_id: 8,
        code: 'SYN-HPP',
        relation_type: 'employment',
        status: 'active',
        full_name: 'Syntetická osoba',
      },
      {
        id: 13,
        employee_id: 9,
        code: 'SYN-DPP',
        relation_type: 'work_performance_agreement',
        status: 'active',
        full_name: 'Druhá osoba',
      },
    ])

    const wrapper = mount(PayrollComponents)
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.inputs.add')!
      .trigger('click')

    await wrapper.get('[data-test="payroll-input-person"] input').trigger('focus')
    await wrapper.findAll('[role="option"]')
      .find(option => option.text().includes('Druhá osoba'))!
      .trigger('click')
    await wrapper.get('[data-test="payroll-input-employment"] input').trigger('focus')

    const relationships = wrapper.findAll('[role="option"]').map(option => option.text())
    expect(relationships.some(label => label.includes('SYN-DPP'))).toBe(true)
    expect(relationships.some(label => label.includes('SYN-HPP'))).toBe(false)
    wrapper.unmount()
  })

  // Roční koš osvobození je bez náhledu past: účetní zjistí překročení až
  // tehdy, když z prosincového benefitu vyskočí daň a pojistné. Náhled proto
  // musí ukázat vyčerpání koše i rozpad na osvobozenou a zdanitelnou část.
  it('shows how much of the statutory benefit basket is used and what is taxable', async () => {
    m.previewInput.mockResolvedValue({
      support_status: 'supported',
      blocker: null,
      annual_limit_exceeded: false,
      annual_limit_minor: null,
      annual_used_minor: null,
      annual_after_minor: null,
      exemption_basket: {
        basket: 'non_cash_leisure',
        statute: '§ 6 odst. 9 písm. d) bod 2 ZDP',
        limit_minor: 2448350,
        used_before_minor: 1900000,
        used_after_minor: 2900000,
        remaining_minor: 0,
        exempt_minor: 548350,
        taxable_minor: 451650,
        limit_exceeded: true,
      },
    })

    const wrapper = mount(PayrollComponents)
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.inputs')!
      .trigger('click')
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.inputs.add')!
      .trigger('click')
    await wrapper.get('[data-testid="payroll-input-amount"]').setValue('10000')
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.inputs.preview')!
      .trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="payroll-input-basket"]').text())
      .toContain('payroll.components.inputs.basket_usage')
    expect(wrapper.get('[data-testid="payroll-input-preview"]').classes()).toContain('bg-warning-50')
    expect(wrapper.get('[data-testid="payroll-input-basket-over"]').text())
      .toContain('payroll.components.inputs.basket_over_limit')
    wrapper.unmount()
  })

  it('reverses selected approved meal contributions with one reason', async () => {
    const initial = await m.inputs()
    const base = initial.items[0]
    m.inputs.mockClear().mockResolvedValue({
      total: 3,
      items: [
        { ...base, id: 9, status: 'approved', benefit_basket: 'meal_per_shift', row_version: 3 },
        { ...base, id: 10, status: 'approved', benefit_basket: 'meal_per_shift', row_version: 4 },
        { ...base, id: 11, status: 'locked', benefit_basket: 'meal_per_shift' },
      ],
    })
    m.reverseMealInputsBatch.mockResolvedValue({ reversed: [9, 10], failed: [] })
    const prompt = vi.spyOn(window, 'prompt').mockReturnValue('Syntetická oprava')
    const wrapper = mount(PayrollComponents, { global: { stubs: { RouterLink: true } } })
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.inputs')!.trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="payroll-input-select-11"]').exists()).toBe(false)
    await wrapper.get('[data-testid="payroll-input-select-9"]').setValue(true)
    await wrapper.get('[data-testid="payroll-input-select-10"]').setValue(true)
    await wrapper.get('[data-testid="payroll-inputs-reverse-meals"]').trigger('click')
    await flushPromises()
    expect(prompt).toHaveBeenCalledTimes(1)
    expect(m.reverseMealInputsBatch).toHaveBeenCalledWith([
      { id: 9, row_version: 3 },
      { id: 10, row_version: 4 },
    ], 'Syntetická oprava')
    prompt.mockRestore()
    wrapper.unmount()
  })

  it('offers the regular meal contribution as a manual monthly input', async () => {
    m.components.mockResolvedValue([{
      id: 21,
      code: 'PRISPEVEK_STRAVOVANI',
      name: 'Syntetický příspěvek na stravování',
      is_active: true,
      component_kind: 'benefit_meal',
      frequency_kind: 'regular',
      exemption_basket: 'meal_per_shift',
    }])
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.inputs.add')!.trigger('click')
    await wrapper.get('[data-testid="payroll-input-amount"]').setValue('150')
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.inputs.preview')!.trigger('click')
    await flushPromises()
    expect(m.previewInput).toHaveBeenCalledWith(expect.objectContaining({ component_id: 21 }))
    wrapper.unmount()
  })

  it('shows the meal entitlement counts and mixed evidence basis', async () => {
    m.previewInput.mockResolvedValue({
      support_status: 'supported',
      blocker: null,
      annual_limit_exceeded: false,
      annual_limit_minor: null,
      annual_used_minor: 0,
      annual_after_minor: 30000,
      exemption_basket: {
        basket: 'meal_per_shift',
        statute: '§ 6 odst. 9 písm. b) ZDP',
        shift_entitlements: 3,
        limit_minor: 38850,
        used_before_minor: 0,
        used_after_minor: 30000,
        remaining_minor: 8850,
        exempt_minor: 30000,
        taxable_minor: 0,
        limit_exceeded: false,
        allocation: {
          mode: 'uniform_per_entitlement',
          entitlement_count: 3,
          amount_per_entitlement_minor: 10000,
          limit_per_entitlement_minor: 12950,
          exempt_per_entitlement_minor: 10000,
          taxable_per_entitlement_minor: 0,
        },
        entitlement: {
          period_start: '2026-06-01',
          basis: 'mixed',
          qualifying_count: 2,
          second_contribution_count: 1,
          count: 3,
          complete: true,
          missing: [],
        },
      },
    })

    const wrapper = mount(PayrollComponents)
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.inputs')!
      .trigger('click')
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.inputs.add')!
      .trigger('click')
    await wrapper.get('[data-testid="payroll-input-amount"]').setValue('300')
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.inputs.preview')!
      .trigger('click')
    await flushPromises()

    const entitlement = wrapper.get('[data-testid="payroll-input-meal-entitlement"]')
    expect(entitlement.text()).toContain('payroll.components.inputs.meal_entitlement_summary')
    expect(entitlement.attributes('data-basis')).toBe('mixed')
    expect(entitlement.text()).toContain('payroll.components.inputs.meal_evidence_complete')
    expect(wrapper.get('[data-testid="payroll-input-meal-allocation"]').text())
      .toContain('payroll.components.inputs.meal_allocation_uniform')
    wrapper.unmount()
  })

  it('u ručního zdroje stravenek zobrazí neznámé počty a neposkládá limit z falešných nul', async () => {
    m.previewInput.mockResolvedValue({ support_status: 'manual_review', blocker: 'manual_work_source_requires_review', annual_limit_exceeded: false, annual_limit_minor: null, annual_used_minor: 0, annual_after_minor: 10000, exemption_basket: null, meal_entitlement: { period_start: '2026-06-01', basis: 'shift', qualifying_count: null, second_contribution_count: null, count: null, complete: false, missing: ['manual_work_source_requires_review'] } })
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    await wrapper.findAll('button').find(button => button.text() === 'payroll.components.tabs.inputs')!.trigger('click')
    await wrapper.findAll('button').find(button => button.text() === 'payroll.components.inputs.add')!.trigger('click')
    await wrapper.get('[data-testid="payroll-input-amount"]').setValue('100')
    await wrapper.findAll('button').find(button => button.text() === 'payroll.components.inputs.preview')!.trigger('click')
    await flushPromises()
    const entitlement = wrapper.get('[data-testid="payroll-input-meal-entitlement"]')
    expect(entitlement.text()).toContain('payroll.components.inputs.meal_missing.manual_work_source_requires_review')
    expect(entitlement.text()).toContain('"count":"payroll.worked_hours.unknown"')
    expect(entitlement.text()).toContain('"qualifying":"payroll.worked_hours.unknown"')
    expect(entitlement.text()).toContain('"second":"payroll.worked_hours.unknown"')
    expect(wrapper.find('[data-testid="payroll-input-meal-allocation"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('warns with a translated reason when meal evidence is incomplete', async () => {
    m.previewInput.mockResolvedValue({
      support_status: 'manual_review',
      blocker: 'Chybí úplný podklad: calendar_day_break_allocation_missing.',
      annual_limit_exceeded: false,
      annual_limit_minor: null,
      annual_used_minor: 0,
      annual_after_minor: 10000,
      exemption_basket: null,
      meal_entitlement: {
        period_start: '2026-06-01',
        basis: 'calendar_day',
        qualifying_count: 0,
        second_contribution_count: 0,
        count: 0,
        complete: false,
        missing: [
          'attendance_month_open',
          'calendar_day_break_allocation_missing',
        ],
      },
    })

    const wrapper = mount(PayrollComponents)
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.inputs')!
      .trigger('click')
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.inputs.add')!
      .trigger('click')
    await wrapper.get('[data-testid="payroll-input-amount"]').setValue('100')
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.inputs.preview')!
      .trigger('click')
    await flushPromises()

    const entitlement = wrapper.get('[data-testid="payroll-input-meal-entitlement"]')
    expect(entitlement.text()).toContain('payroll.components.inputs.meal_evidence_incomplete')
    expect(entitlement.text()).toContain(
      'payroll.components.inputs.meal_missing.attendance_month_open',
    )
    expect(entitlement.text()).toContain(
      'payroll.components.inputs.meal_missing.calendar_day_break_allocation_missing',
    )
    expect(wrapper.get('[data-testid="payroll-input-preview"]').classes())
      .toContain('border-warning-500/40')
    wrapper.unmount()
  })

  it('shows the exact API validation error inside the active editor', async () => {
    m.createComponent.mockRejectedValue({
      response: {
        data: {
          error: {
            message: 'Složku nelze uložit.',
            fields: {
              accounting_debit_code: ['Účet 521 není aktivní.'],
            },
          },
        },
      },
    })
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.catalog')!
      .trigger('click')
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.catalog.add')!
      .trigger('click')
    await wrapper.get('[data-testid="payroll-component-name"]').setValue('Syntetická složka')
    await wrapper.get('[data-testid="payroll-component-code"]').setValue('SYN_SLOZKA')
    await wrapper.findAll('button').find(button => button.text() === 'common.save')!.trigger('click')
    await flushPromises()

    expect(m.createComponent).toHaveBeenCalledTimes(1)
    expect(wrapper.get('[role="alert"]').text())
      .toBe('Složku nelze uložit.: Účet 521 není aktivní.')
    expect(m.toastError).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  /*
   * Editor katalogu má přes dvacet polí ve čtyřech sloupcích. „Zkontrolujte
   * povinná pole" znamenalo projít je všechna očima; pojmenované pole je
   * jedno hledání.
   */
  it('u nevyplněného pole ho pojmenuje, místo obecného zkontrolujte povinná pole', async () => {
    const wrapper = mount(PayrollComponents)
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.tabs.catalog')!
      .trigger('click')
    await flushPromises()
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.components.catalog.add')!
      .trigger('click')
    await wrapper.get('[data-testid="payroll-component-code"]').setValue('SYN_SLOZKA')
    await wrapper.findAll('button').find(button => button.text() === 'common.save')!.trigger('click')
    await flushPromises()

    expect(m.createComponent).not.toHaveBeenCalled()
    // `t` je v testu identita, takže se hláška pozná podle klíče: pojmenovaná
    // varianta místo obecné „zkontrolujte povinná pole".
    expect(wrapper.get('[role="alert"]').text())
      .toBe('payroll.components.validation_field')
    wrapper.unmount()
  })
})
