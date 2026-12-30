import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const m = vi.hoisted(() => ({
  capabilities: vi.fn(),
  runs: vi.fn(),
  payrollSetupCheck: vi.fn(),
  setActivation: vi.fn(),
  isSuperadmin: { value: false },
  canConfigure: { value: true },
  query: {} as Record<string, string>,
}))

vi.mock('@/api/payroll', () => ({
  payrollApi: {
    capabilities: m.capabilities,
    runs: m.runs,
    payrollSetupCheck: m.payrollSetupCheck,
    setActivation: m.setActivation,
  },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    canWrite: (permission: string) => permission !== 'payroll.settings' || m.canConfigure.value,
    canRead: () => true,
    get isSuperadmin() { return m.isSuperadmin.value },
  }),
}))

vi.mock('vue-router', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-router')>()),
  useRoute: () => ({ name: 'payroll-dashboard', query: m.query }),
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({
    error: vi.fn(),
    success: vi.fn(),
    warning: vi.fn(),
  }),
}))

// `useFormat` (sdílené formátování) táhne @/i18n, které volá skutečné
// `createI18n` — továrna proto musí původní modul rozprostřít, ne nahradit.
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ locale: { value: 'cs' },
    t: (key: string) => key,
  }),
}))

import PayrollDashboard from '@/pages/payroll/PayrollDashboard.vue'

const routerLinkStub = {
  props: ['to'],
  template: '<a :data-to="JSON.stringify(to)"><slot /></a>',
}

const actionBarStub = {
  props: ['actions'],
  template: '<div data-test="action-bar"><span v-for="a in actions" :key="a.key" :data-action="a.key" v-show="a.show === undefined || a.show" @click="a.run && a.run()">{{ a.label }}</span></div>',
}

function mountDashboard() {
  return mount(PayrollDashboard, {
    global: {
      stubs: {
        RouterLink: routerLinkStub,
        ActionBar: actionBarStub,
        PayrollEmployeeCards: { props: ['period'], template: '<div data-test="employee-cards-stub" :data-period="period" />' },
        PayrollGuide: { template: '<div data-test="guide-stub" />' },
        PayrollSetupGuide: { template: '<div data-test="setup-guide-stub" />' },
        PayrollAnnualReportPanel: {
          props: ['initialYear'],
          template: '<div data-test="annual-report-panel-stub" :data-year="initialYear" />',
        },
        PayrollDimensionCostReportPanel: {
          props: ['initialYear'],
          template: '<div data-test="dimension-cost-report-panel-stub" />',
        },
        PayrollOperationalHealthPanel: {
          template: '<div data-test="operational-health-panel-stub" />',
        },
        PayrollDeadlinesPanel: {
          template: '<div data-test="deadlines-panel-stub" />',
        },
      },
    },
  })
}

describe('PayrollDashboard monthly workspace', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.isSuperadmin.value = false
    m.canConfigure.value = true
    m.query = {}
    m.capabilities.mockResolvedValue({
      state: {
        supplier_id: 1,
        status: 'active',
        start_period: '2026-01',
        row_version: 1,
        activated_at: null,
        suspended_at: null,
        created_at: null,
        updated_at: null,
      },
      support_matrix: {
        version: '2026-08',
        supported_years: [2026],
        employment_types: [],
        features: [{
          key: 'monthly_payroll',
          status: 'supported',
          available: true,
          min_epic: 'MZ01',
        }],
      },
      company_capability: {
        production_ready: true,
        assessed_from: '2026-01-01',
        blockers: [],
      },
    })
    m.runs.mockResolvedValue([])
    m.payrollSetupCheck.mockResolvedValue({
      ready: true,
      effective_on: '2026-08-01',
      policy_id: 1,
      checks: [],
      blockers: [],
    })
  })

  it('dá běžné měsíční úkoly dopředu a diagnostiku běžnému uživateli vůbec neukáže', async () => {
    const wrapper = mountDashboard()
    await flushPromises()

    const workspace = wrapper.get('[data-test="monthly-workspace"]')
    const destinations = workspace.findAll('a').map(link => JSON.parse(link.attributes('data-to')!))
    const guide = JSON.parse(wrapper.get('header [data-test="monthly-workspace-guide"]').attributes('data-to')!)

    expect(guide).toEqual({ name: 'payroll-month-guide', query: { period: expect.stringMatching(/^\d{4}-\d{2}$/) } })
    expect(destinations).toContainEqual({ name: 'payroll-people' })
    for (const name of ['payroll-quick-inputs', 'payroll-runs', 'payroll-payments', 'payroll-documents']) {
      expect(destinations).toContainEqual({ name, query: guide.query })
    }
    // Matice podporovaných scénářů nese interní identifikátory epiců a verzi
    // support matrix. Zaměstnavateli neříká nic a budí dojem nehotového
    // produktu — proto ji vidí jen superadmin.
    expect(wrapper.find('[data-test="support-diagnostics"]').exists()).toBe(false)
  })

  it('zobrazuje v diagnostické matici jen skutečně dostupné funkce', async () => {
    m.isSuperadmin.value = true
    m.capabilities.mockResolvedValue({
      state: {
        supplier_id: 1,
        status: 'active',
        start_period: '2026-01',
        row_version: 1,
        activated_at: null,
        suspended_at: null,
        created_at: null,
        updated_at: null,
      },
      support_matrix: {
        version: '2026-08',
        supported_years: [2026],
        employment_types: [],
        features: [
          { key: 'ready_feature', status: 'supported', available: true, min_epic: 'MZ-01' },
          { key: 'planned_feature', status: 'not_supported', available: false, min_epic: 'MZ-99' },
        ],
      },
      company_capability: {
        production_ready: true,
        assessed_from: '2026-01-01',
        blockers: [],
      },
    })

    const wrapper = mountDashboard()
    await flushPromises()

    const diagnostics = wrapper.get('[data-test="support-diagnostics"]')
    expect(diagnostics.text()).toContain('payroll.features.ready_feature')
    expect(diagnostics.text()).not.toContain('payroll.features.planned_feature')
    expect(diagnostics.text()).not.toContain('payroll.capabilities.planned')
  })

  it('shows the guide and employee cards for the current period', async () => {
    const wrapper = mountDashboard()
    await flushPromises()

    expect(wrapper.find('[data-test="guide-stub"]').exists()).toBe(true)
    const cards = wrapper.get('[data-test="employee-cards-stub"]')
    expect(cards.attributes('data-period')).toMatch(/^\d{4}-\d{2}$/)
  })

  // Mzdy se zpracovávají zpětně: 1. října se dělá září, ne říjen bez běhu.
  it('pracuje se zpracovávaným (předchozím) měsícem, ne s dneškem', async () => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(new Date(2026, 9, 1, 9, 0))
    try {
      const wrapper = mountDashboard()
      await flushPromises()

      expect(m.runs).toHaveBeenCalledWith('2026-09')
      expect(m.payrollSetupCheck).toHaveBeenCalledWith('2026-09-01')
      expect(wrapper.get('[data-test="employee-cards-stub"]').attributes('data-period')).toBe('2026-09')
    } finally {
      vi.useRealTimers()
    }
  })

  it('neptá se na nastavení měsíce před začátkem mezd', async () => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(new Date(2026, 11, 30, 9, 0))
    const base = await m.capabilities()
    m.capabilities.mockResolvedValue({ ...base, state: { ...base.state, start_period: '2026-12' } })
    mountDashboard()
    await flushPromises()
    vi.useRealTimers()

    expect(m.payrollSetupCheck).toHaveBeenCalledWith('2026-12-01')
    expect(m.runs).toHaveBeenCalledWith('2026-12')
  })

  it('zůstává na rozpracovaném měsíci, který zná server', async () => {
    const base = await m.capabilities()
    m.capabilities.mockResolvedValue({ ...base, periods: { first_open: '2026-02', last_processed: '2026-01' } })
    mountDashboard()
    await flushPromises()

    expect(m.payrollSetupCheck).toHaveBeenCalledWith('2026-02-01')
  })

  it('v lednu nabídne roční panely za uplynulý rok', async () => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(new Date(2027, 0, 10, 9, 0))
    try {
      const wrapper = mountDashboard()
      await flushPromises()

      expect(m.runs).toHaveBeenCalledWith('2026-12')
      expect(wrapper.get('[data-test="annual-report-panel-stub"]').attributes('data-year')).toBe('2026')
    } finally {
      vi.useRealTimers()
    }
  })

  /**
   * Průvodce prvním nastavením mezd patří na přehled jen do prvního schváleného
   * běhu. Rozhoduje `capabilities.onboarding` — chybějící klíč znamená
   * nezobrazit, ať ho nedostane firma, která mzdy dávno jede.
   */
  it('shows the first-time setup guide only until payroll has settled data', async () => {
    const base = await m.capabilities()

    const withoutFlag = mountDashboard()
    await flushPromises()
    expect(withoutFlag.find('[data-test="setup-guide-stub"]').exists()).toBe(false)

    m.capabilities.mockResolvedValue({ ...base, onboarding: { has_settled_payroll: true } })
    const withData = mountDashboard()
    await flushPromises()
    expect(withData.find('[data-test="setup-guide-stub"]').exists()).toBe(false)

    m.capabilities.mockResolvedValue({ ...base, onboarding: { has_settled_payroll: false } })
    const fresh = mountDashboard()
    await flushPromises()
    expect(fresh.find('[data-test="setup-guide-stub"]').exists()).toBe(true)
    // Měsíční návod „Jak to funguje" zůstává vedle — jsou to dva různé průvodci.
    expect(fresh.find('[data-test="guide-stub"]').exists()).toBe(true)
  })

  it('během nastavení dovolí změnit první mzdové období i bez signálu z nového API', async () => {
    const base = await m.capabilities()
    const active = mountDashboard()
    await flushPromises()
    expect(active.get<HTMLElement>('[data-action="change-start"]').element.style.display).toBe('none')

    m.capabilities.mockResolvedValue({ ...base, state: { ...base.state, status: 'setup', start_period: '2026-11' } })
    m.setActivation.mockResolvedValue({ ...base.state, status: 'setup', start_period: '2026-10', row_version: 2 })
    const setup = mountDashboard()
    await flushPromises()
    expect(setup.find('[data-test="change-start"]').exists()).toBe(false)
    await setup.get('[data-action="change-start"]').trigger('click')
    expect(setup.get<HTMLInputElement>('[data-test="change-start-period"]').element.value).toBe('2026-11')
    await setup.get('[data-test="change-start-period"]').setValue('2026-10')
    await setup.get('[data-test="change-start-save"]').trigger('click')
    await flushPromises()

    expect(m.setActivation).toHaveBeenCalledWith({ enabled: true, start_period: '2026-10', row_version: 1 })
    expect(setup.find('[data-test="change-start"]').exists()).toBe(false)
  })

  it('u aktivních mezd s povoleným posunem přijme jen dřívější měsíc', async () => {
    const base = await m.capabilities()
    const state = { ...base.state, start_period: '2026-12' }
    m.capabilities.mockResolvedValue({
      ...base, state, onboarding: { has_settled_payroll: false, can_move_start_earlier: true },
    })
    m.setActivation.mockResolvedValue({ ...state, start_period: '2026-11', row_version: 2 })
    const wrapper = mountDashboard()
    await flushPromises()

    const action = wrapper.get<HTMLElement>('[data-action="change-start"]')
    expect(action.element.style.display).not.toBe('none')
    expect(wrapper.get<HTMLElement>('[data-action="disable-setup"]').element.style.display).toBe('none')
    await action.trigger('click')

    const period = wrapper.get<HTMLInputElement>('[data-test="change-start-period"]')
    const save = wrapper.get<HTMLButtonElement>('[data-test="change-start-save"]')
    expect(period.attributes('max')).toBe('2026-11')
    expect(period.element.value).toBe('2026-11')
    await period.setValue('2027-01')
    expect(save.element.disabled).toBe(true)
    await save.trigger('click')
    expect(m.setActivation).not.toHaveBeenCalled()

    await period.setValue('2026-11')
    await save.trigger('click')
    await flushPromises()
    expect(m.setActivation).toHaveBeenCalledExactlyOnceWith({ enabled: true, start_period: '2026-11', row_version: 1 })
    expect(wrapper.find('[data-test="change-start"]').exists()).toBe(false)
  })

  it('z odkazu z průvodce předvyplní měsíc jen pokud lze období měnit', async () => {
    const base = await m.capabilities()
    const state = { ...base.state, start_period: '2026-12' }
    m.query = { change_start: '2026-10' }
    m.capabilities.mockResolvedValue({
      ...base, state, onboarding: { has_settled_payroll: false, can_move_start_earlier: true },
    })
    const allowed = mountDashboard()
    await flushPromises()
    expect(allowed.get<HTMLInputElement>('[data-test="change-start-period"]').element.value).toBe('2026-10')

    m.capabilities.mockResolvedValue({
      ...base, state, onboarding: { has_settled_payroll: false, can_move_start_earlier: false },
    })
    const blocked = mountDashboard()
    await flushPromises()
    expect(blocked.get<HTMLElement>('[data-action="change-start"]').element.style.display).toBe('none')
    expect(blocked.find('[data-test="change-start"]').exists()).toBe(false)

    m.capabilities.mockResolvedValue({
      ...base, state, onboarding: { has_settled_payroll: false, can_move_start_earlier: true },
    })
    m.canConfigure.value = false
    const withoutPermission = mountDashboard()
    await flushPromises()
    expect(withoutPermission.get<HTMLElement>('[data-action="change-start"]').element.style.display).toBe('none')
    expect(withoutPermission.find('[data-test="change-start"]').exists()).toBe(false)
  })

  it('reports mixed run states across the current month', async () => {
    m.runs.mockResolvedValue([
      { id: 1, status: 'draft' },
      { id: 2, status: 'calculated' },
    ])
    const wrapper = mountDashboard()
    await flushPromises()

    expect(wrapper.get('[data-test="run-status"]').text())
      .toBe('payroll.dashboard.month.runs_mixed')
  })

  it('falls back to "no run" when the period has none', async () => {
    const wrapper = mountDashboard()
    await flushPromises()

    expect(wrapper.get('[data-test="run-status"]').text())
      .toBe('payroll.dashboard.month.run_missing')
  })

  it('surfaces setup blockers with a link to settings', async () => {
    m.payrollSetupCheck.mockResolvedValue({
      ready: false,
      effective_on: '2026-08-01',
      policy_id: null,
      checks: [
        { code: 'health_insurer_account', status: 'blocked', message: 'Chybí účet pojišťovny.' },
        { code: 'policy', status: 'ok', message: 'Politika je nastavena.' },
      ],
      blockers: ['health_insurer_account'],
    })
    const wrapper = mountDashboard()
    await flushPromises()

    const panel = wrapper.get('[data-test="setup-blockers"]')
    expect(panel.text()).toContain('Chybí účet pojišťovny.')
    expect(panel.text()).not.toContain('Politika je nastavena.')
    expect(panel.get('a').attributes('data-to')).toBe('{"name":"payroll-settings"}')
    // Neznámý kód nesmí zůstat bez prokliku — spadne na obecné nastavení.
    expect(panel.get('[data-test="setup-blocker-link-health_insurer_account"]').attributes('data-to'))
      .toBe('{"name":"payroll-settings"}')
  })

  /**
   * Hláška ze serveru říká, KAM jít („Mzdy → Podání → Certifikát"), ale
   * proklik tam dosud nevedl: nabízel se jediný odkaz na kořen nastavení
   * a zbytek si musel uživatel najít mezi šesti (resp. dvanácti) záložkami.
   */
  it('každý nesplněný krok vede rovnou na místo, kde se plní', async () => {
    m.payrollSetupCheck.mockResolvedValue({
      ready: false,
      effective_on: '2026-08-01',
      policy_id: null,
      checks: [
        { code: 'employer_settings', status: 'blocked', message: 'Chybí profil zaměstnavatele.' },
        { code: 'effective_policy', status: 'blocked', message: 'Chybí účinná politika.' },
        { code: 'jmhz_certificate', status: 'blocked', message: 'Chybí podpisový certifikát.' },
      ],
      blockers: ['employer_settings', 'effective_policy', 'jmhz_certificate'],
    })
    const wrapper = mountDashboard()
    await flushPromises()

    const target = (code: string) => JSON.parse(
      wrapper.get(`[data-test="setup-blocker-link-${code}"]`).attributes('data-to') ?? 'null',
    )

    expect(target('employer_settings')).toEqual({
      name: 'payroll-settings',
      query: { tab: 'employer' },
      hash: '#payroll-employer-offices',
    })
    expect(target('effective_policy')).toEqual({
      name: 'payroll-settings',
      query: { tab: 'policies' },
    })
    expect(target('jmhz_certificate')).toEqual({
      name: 'payroll-submissions-tab',
      params: { tab: 'certificate' },
    })
  })

  /**
   * Selhalo načtení stavu modulu: dřív zbyl jen nadpis a toast, který za pár
   * vteřin zmizel — stránka bez jediné akce ven.
   */
  it('z nenačteného přehledu vede tlačítko, ne jen mizící toast', async () => {
    m.capabilities.mockRejectedValueOnce(new Error('500'))
    const wrapper = mountDashboard()
    await flushPromises()

    expect(wrapper.get('[data-test="payroll-dashboard-failed"]').text())
      .toContain('payroll.load_failed')

    await wrapper.get('[data-test="payroll-dashboard-retry"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-test="payroll-dashboard-failed"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="monthly-workspace"]').exists()).toBe(true)
  })

  it('při chybě mzdové licence vyzve k objednání místo obecné chyby', async () => {
    m.capabilities.mockRejectedValueOnce({
      response: {
        data: {
          error: {
            code: 'license_payroll_feature_unavailable',
            message: 'Modul Mzdy vyžaduje aktivní mzdový doplněk.',
            buy_url: '/activation/purchase#payroll-addon',
          },
        },
      },
    })
    const wrapper = mountDashboard()
    await flushPromises()

    expect(wrapper.get('[data-test="payroll-license-required"]').text())
      .toContain('Modul Mzdy vyžaduje aktivní mzdový doplněk.')
    expect(wrapper.get('[data-test="payroll-license-buy"]').attributes('data-to'))
      .toBe('"/activation/purchase#payroll-addon"')
    expect(wrapper.find('[data-test="payroll-dashboard-failed"]').exists()).toBe(false)
  })

  it('keeps the overview usable when the optional month calls fail', async () => {
    m.runs.mockRejectedValue(new Error('403'))
    m.payrollSetupCheck.mockRejectedValue(new Error('403'))
    const wrapper = mountDashboard()
    await flushPromises()

    expect(wrapper.find('[data-test="monthly-workspace"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="setup-blockers"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="run-status"]').text()).toBe('payroll.dashboard.month.run_unknown')
  })

  it('staví hlídač zákonných termínů nad provozní přehled i nad dlaždice měsíce', async () => {
    const wrapper = mountDashboard()
    await flushPromises()

    const html = wrapper.html()
    const deadlines = html.indexOf('deadlines-panel-stub')
    const health = html.indexOf('operational-health-panel-stub')
    const workspace = html.indexOf('data-test="monthly-workspace"')
    expect(deadlines).toBeGreaterThan(-1)
    // Zmeskana lhuta je jedina vec na strance, kterou uz nejde napravit pozdeji.
    expect(deadlines).toBeLessThan(health)
    expect(deadlines).toBeLessThan(workspace)
    expect(workspace).toBeLessThan(health)
  })

})
