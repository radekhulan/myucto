import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { computed, defineComponent, nextTick } from 'vue'
import type { PayrollPeopleFilter, PayrollPersonListItem } from '@/api/payroll'

const m = vi.hoisted(() => ({
  peoplePage: vi.fn(),
  person: vi.fn(),
  createPerson: vi.fn(),
  createEmployment: vi.fn(),
  agreementTemplates: vi.fn(),
  toastSuccess: vi.fn(),
  toastError: vi.fn(),
  toastWarning: vi.fn(),
  routeQuery: {} as Record<string, string>,
  routerReplace: vi.fn(),
  // Otevření karty je od opravy historie `push` (zavření zůstalo `replace`),
  // takže mock musí umět obojí — jinak spadne watch na `expandedId`.
  routerPush: vi.fn(),
  deletePerson: vi.fn(),
  capabilities: vi.fn(),
  onboardingDefaults: vi.fn(),
  saveStatutoryEvidence: vi.fn(),
  employmentAgendaSummary: vi.fn(),
  runsPage: vi.fn(),
  declarationSignatureDates: vi.fn(),
  saveDeclarationSignatureDates: vi.fn(),
}))

vi.mock('vue-router', () => ({
  useRoute: () => ({ query: m.routeQuery }),
  useRouter: () => ({ replace: m.routerReplace, push: m.routerPush }),
  onBeforeRouteLeave: () => {},
  onBeforeRouteUpdate: () => {},
  RouterLink: {
    name: 'RouterLink',
    props: ['to'],
    template: '<a><slot /></a>',
  },
}))

vi.mock('@/api/payroll', () => ({
  payrollApi: {
    peoplePage: m.peoplePage,
    person: m.person,
    createPerson: m.createPerson,
    createEmployment: m.createEmployment,
    deletePerson: m.deletePerson,
    // Bez toho neexistovala jako funkce a `onMounted` házel TypeError JEŠTĚ před
    // `.catch()` — každý test skončil nezachycenou chybou v protokolu běhu.
    capabilities: m.capabilities,
    // Nabídka mzdových účtáren a výchozí pojišťovny pro nového zaměstnance.
    onboardingDefaults: m.onboardingDefaults,
    saveStatutoryEvidence: m.saveStatutoryEvidence,
    employmentAgendaSummary: m.employmentAgendaSummary,
    runsPage: m.runsPage,
    declarationSignatureDates: m.declarationSignatureDates,
    saveDeclarationSignatureDates: m.saveDeclarationSignatureDates,
  },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    canRead: () => true,
    canWrite: () => true,
  }),
}))

vi.mock('@/api/payrollAgreementTemplates', () => ({
  payrollAgreementTemplatesApi: { list: m.agreementTemplates },
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({
    success: m.toastSuccess,
    error: m.toastError,
    warning: m.toastWarning,
  }),
}))

// `useFormat` (sdílené formátování) táhne @/i18n, které volá skutečné
// `createI18n` — továrna proto musí původní modul rozprostřít, ne nahradit.
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ locale: { value: 'cs' },
    t: (key: string, params?: Record<string, unknown>) =>
      params ? `${key}:${JSON.stringify(params)}` : key,
  }),
}))

// `useTablePrefs` jde přes Pinii a API; v testu stačí prázdné výchozí předvolby.
vi.mock('@/composables/useUserPrefs', async () => {
  const { computed } = await import('vue')
  return {
    ensurePrefsLoaded: () => Promise.resolve(),
    getPagePrefs: () => computed(() => ({})),
    patchPagePrefs: () => {},
  }
})

import PeopleList from '@/pages/payroll/PeopleList.vue'
import { usePersonCardSaveSection } from '@/pages/payroll/personCardSave'
import { resetPayrollOffices } from '@/composables/usePayrollOffices'
import { resetDefaultHealthInsurerCode } from '@/composables/usePayrollDefaultInsurer'

/** Velikost stránky, se kterou obrazovka chodí na server. */
const PAGE_SIZE = 25

function person(
  id: number,
  fullName: string,
  isActive: boolean,
  needsSetup: boolean,
): PayrollPersonListItem {
  return {
    id,
    full_name: fullName,
    is_active: isActive,
    profile_status: needsSetup ? 'setup' : 'ready',
    legacy_taxpayer_type: 'employee',
    legacy_employment_type: 'hpp',
    employment_count: 0,
    relation_types: [],
    employment_refs: [],
    setup_gaps: needsSetup ? ['residence'] : [],
    needs_setup: needsSetup,
    /*
     * Server posílá mezery seřazené a s adresou místa, kde se údaj vyplňuje.
     * Náhrada je schválně věrná: obrazovka z nich kreslí značku i výčet na
     * kartě a nesmí si pořadí ani cíl domýšlet.
     */
    data_gaps: needsSetup
      ? [{
          key: 'residence' as const,
          severity: 'blocking' as const,
          panel: 'addresses',
          field: null,
        }]
      : [],
    data_gap_counts: { blocking: needsSetup ? 1 : 0, advisory: 0 },
    can_delete: true,
    delete_blocker: null,
    delete_cascade: { employments: 0, profile: 1 },
  }
}

interface PageParams {
  limit: number
  offset: number
  filter?: PayrollPeopleFilter
  q?: string
}

/**
 * Náhradní server: zužuje a stránkuje SÁM, přesně jak to dělá `GET /payroll/people`.
 * Kdyby obrazovka zužovala u sebe, testy s ním neprojdou — a přesně to je ta
 * chyba, kterou hlídají (hledání jen v načtené stránce).
 */
let roster: PayrollPersonListItem[] = []

function serveRoster(params: PageParams) {
  const filter = params.filter ?? 'all'
  const needle = (params.q ?? '').toLowerCase()
  const matched = roster.filter((item) => {
    const passesFilter = filter === 'all'
      || (filter === 'active' && item.is_active)
      || (filter === 'needs_setup' && item.needs_setup)
      || (filter === 'needs_data' && item.data_gaps.length > 0)
      || (String(filter) === 'tax_declaration_signed_on'
        && item.data_gaps.some(gap => String(gap.key) === 'tax_declaration_signed_on'))
      || (filter === 'blocking_data'
        && item.data_gaps.some(gap => gap.severity === 'blocking'))
      || (filter === 'dpp_hours_limit'
        && item.dpp_annual_hours != null && item.dpp_annual_hours.status !== 'ok')
    return passesFilter && (needle === '' || item.full_name.toLowerCase().includes(needle))
  })

  return Promise.resolve({
    items: matched.slice(params.offset, params.offset + params.limit),
    total: matched.length,
    limit: params.limit,
    offset: params.offset,
  })
}

/** Hledání je odložené — test musí počkat, než odklad doběhne. */
async function settleSearch() {
  await flushPromises()
  await vi.advanceTimersByTimeAsync(350)
  await flushPromises()
}

function mountPage(employmentCardStub: unknown = true, extraStubs = {}) {
  return mount(PeopleList, {
    global: {
      stubs: {
        ActionBar: {
          props: ['actions', 'moreLabel'],
          template: '<div data-test="person-actions"><span v-if="moreLabel" data-test="action-more-label">{{ moreLabel }}</span><button v-for="action in actions" v-show="action.show" :key="action.key" type="button" :data-test="`action-${action.key}`" :data-tier="action.tier" @click="action.run && action.run()">{{ action.label }}</button></div>',
        },
        RouterLink: {
          name: 'RouterLink',
          props: ['to'],
          template: '<a data-test="router-link"><slot /></a>',
        },
        EmploymentCard: employmentCardStub as never,
        PayrollPersonQuickEdit: {
          props: ['personId', 'canWrite'],
          template: '<div data-test="quick-edit-stub">{{ personId }}</div>',
        },
        PayrollPersonProfilePanel: true,
        PayrollPersonStatutoryEvidencePanel: true,
        ...extraStubs,
      },
    },
  })
}

afterEach(() => {
  vi.useRealTimers()
})

describe('PeopleList toolbar and shared employee creation', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    // Nabídka účtáren i výchozí pojišťovna se drží v paměti modulu na celý běh.
    resetPayrollOffices()
    resetDefaultHealthInsurerCode()
    for (const key of Object.keys(m.routeQuery)) delete m.routeQuery[key]
    roster = [
      person(1, 'Alfa Aktivní', true, false),
      person(2, 'Beta Neaktivní', false, false),
      person(3, 'Gama K doplnění', true, true),
    ]
    m.peoplePage.mockImplementation(serveRoster)
    m.person.mockResolvedValue({
      ...person(4, 'Delta Nová', true, true),
      employments: [],
    })
    m.createPerson.mockResolvedValue({
      id: 4,
      full_name: 'Delta Nová',
      employments: [{
        id: 44,
        employee_id: 4,
        relation_type: 'employment',
      }],
    })
    m.createEmployment.mockResolvedValue({
      employment: {
        id: 44,
        employee_id: 4,
        relation_type: 'employment',
      },
      warnings: [],
    })
    m.agreementTemplates.mockResolvedValue([])
    m.capabilities.mockResolvedValue({ state: { start_period: '2026-01-01' } })
    m.onboardingDefaults.mockResolvedValue({ offices: [], default_health_insurer_code: null })
    m.saveStatutoryEvidence.mockResolvedValue({})
    m.employmentAgendaSummary.mockResolvedValue({
      employment_id: 44,
      employee_id: 4,
      agendas: [],
    })
  })

  /*
   * Selhání načtení a prázdná agenda jsou dva různé stavy, které tahle
   * obrazovka dřív kreslila stejně — „Zatím tu nikdo není" po výpadku sítě.
   */
  it('offers a retry instead of an empty state when the people fail to load', async () => {
    m.peoplePage.mockRejectedValue(new Error('network'))

    const wrapper = mountPage()
    await flushPromises()

    expect(wrapper.find('[data-test="load-failed"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('payroll.people.load_failed_hint')
    expect(wrapper.text()).not.toContain('payroll.people.empty_title')

    roster = []
    m.peoplePage.mockImplementation(serveRoster)
    await wrapper.get('[data-test="load-failed"] [data-test="empty-state-cta"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-test="load-failed"]').exists()).toBe(false)
  })

  it('shows the empty state when the company genuinely has nobody', async () => {
    roster = []

    const wrapper = mountPage()
    await flushPromises()

    expect(wrapper.find('[data-test="load-failed"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('payroll.people.empty_title')
    expect(wrapper.text()).not.toContain('payroll.people.load_failed_hint')
  })

  /*
   * Šest tlačítek vedle hledání a filtru zabralo celou šířku řádku a filtr
   * (pevných 14rem) přetekl přes hledání i první tlačítko. Hledání s filtrem
   * si drží minimální šířku, tlačítka se zalomí.
   */
  it('nedovolí tlačítkům stlačit hledání a filtr pod jejich šířku', async () => {
    const wrapper = mountPage()
    await flushPromises()

    expect(wrapper.get('[data-test="people-toolbar-filters"]').classes()).toContain('lg:min-w-[30rem]')
    const buttons = wrapper.get('[data-test="quick-inputs-link"]').element.parentElement!
    expect(buttons.classList.contains('flex-wrap')).toBe(true)
    expect(buttons.classList.contains('min-w-0')).toBe(true)
  })

  /*
   * Agentura s DPP dohání v listopadu únor. Dialog výchozích zákonných údajů
   * otevřený ze Zaměstnanců předvyplnil říjen; kdo jen potvrdil, zapsal údaje
   * od října a únor zůstal blokovaný. Platí nejstarší neschválený běh.
   */
  it('hromadné doplnění zákonných údajů předvyplní měsíc nejstaršího neschváleného běhu', async () => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(new Date('2026-11-11T12:00:00'))
    m.runsPage.mockResolvedValue({
      runs: [
        { id: 3, period_start: '2026-03-01', status: 'draft' },
        { id: 2, period_start: '2026-02-01', status: 'calculated' },
        { id: 1, period_start: '2026-01-01', status: 'approved' },
      ],
    })
    const wrapper = mount(PeopleList, {
      global: {
        stubs: {
          ActionBar: {
            props: ['actions'],
            template: '<div><button v-for="action in actions" :key="action.key" type="button" :data-test="`action-${action.key}`" @click="action.run && action.run()">{{ action.label }}</button></div>',
          },
          RouterLink: true,
          EmploymentCard: true,
          PayrollPersonQuickEdit: true,
          PayrollPersonProfilePanel: true,
          PayrollPersonStatutoryEvidencePanel: true,
          PayrollStatutoryBulkDefaultsDialog: {
            props: ['effectiveOn'],
            template: '<div data-test="statutory-bulk-dialog">{{ effectiveOn }}</div>',
          },
        },
      },
    })
    await flushPromises()
    await wrapper.get('[data-test="action-statutory-bulk"]').trigger('click')
    await flushPromises()

    expect(m.runsPage).toHaveBeenCalledWith(undefined, { limit: 50 })
    expect(wrapper.get('[data-test="statutory-bulk-dialog"]').text()).toBe('2026-02-01')
    wrapper.unmount()
  })

  it('doplní data z již podepsaných prohlášení až po potvrzení vybraného záznamu', async () => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(new Date('2027-03-10T12:00:00'))
    m.routeQuery.filter = 'tax_declaration_signed_on'
    m.routeQuery.period = '2027-01'
    roster[0]!.data_gaps = [{
      key: 'tax_declaration_signed_on',
      severity: 'blocking', panel: 'statutory_evidence', field: 'statutory.tax_declarations',
    } as PayrollPersonListItem['data_gaps'][number]]
    m.declarationSignatureDates.mockResolvedValueOnce({
      items: [{
        id: 8, employee_id: 1, full_name: 'Alfa Aktivní', employee_number: '001',
        effective_from: '2027-01-01', effective_to: null,
        row_version: 3, suggested_signed_on: '2027-01-01',
      }],
      total: 1, next_after_id: null,
    }).mockResolvedValue({ items: [], total: 0, next_after_id: null })
    m.saveDeclarationSignatureDates.mockImplementation(async () => {
      roster[0]!.data_gaps = []
      return { updated: 1 }
    })
    const wrapper = mountPage(true, { teleport: true })
    await flushPromises()
    expect(m.peoplePage).toHaveBeenCalledWith(expect.objectContaining({ filter: 'tax_declaration_signed_on' }))
    const action = wrapper.get('[data-test="action-declaration-signature-dates"]')
    expect(action.isVisible()).toBe(true)
    await action.trigger('click')
    await flushPromises()

    const signatureDate = () => wrapper.get<HTMLInputElement>('[data-test="declaration-signature-date-8"]')
    const submit = () => wrapper.get<HTMLButtonElement>('[data-test="declaration-signature-dates-submit"]')
    expect(signatureDate().element.value).toBe('01. 01. 2027')
    expect(wrapper.text()).toContain('001')
    expect(submit().element.disabled).toBe(true)
    const checkbox = wrapper.get<HTMLInputElement>('[data-test="declaration-signature-select-8"]')
    await checkbox.setValue(true)
    expect(checkbox.element.checked).toBe(true)
    expect(submit().text()).toContain('"count":1')
    await signatureDate().setValue('02. 02. 2027')
    await signatureDate().trigger('blur')
    expect(signatureDate().element.value).toBe('02. 02. 2027')
    await wrapper.get<HTMLInputElement>('[data-test="declaration-signature-confirm"]').setValue(true)
    expect(submit().element.disabled).toBe(true)
    await wrapper.get<HTMLInputElement>('[data-test="declaration-signature-late-8"]').setValue(true)
    expect(submit().element.disabled).toBe(false)
    await wrapper.get('form[data-test="declaration-signature-dates-dialog"]').trigger('submit')
    await flushPromises()

    expect(m.saveDeclarationSignatureDates).toHaveBeenCalledWith([{
      id: 8, row_version: 3, signed_on: '2027-02-02', acknowledge_late_signature: true,
    }])
    expect(m.peoplePage).toHaveBeenCalledTimes(3)
    expect(wrapper.get('[data-test="action-declaration-signature-dates"]').attributes('style')).toContain('display: none')
    wrapper.unmount()
  })

  it('hromadné úpravy schová do Další funkce a na liště nechá měsíční zadání', async () => {
    const wrapper = mountPage()
    await flushPromises()

    expect(wrapper.find('[data-test="quick-inputs-link"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="action-more-label"]').exists()).toBe(true)
    for (const key of ['statutory-bulk', 'payout-defaults-bulk', 'declaration-sign-bulk', 'health-insurer-bulk', 'workplace-bulk', 'terms-bulk', 'bulk-closure']) {
      expect(wrapper.get(`[data-test="action-${key}"]`).attributes('data-tier')).toBe('overflow')
    }
  })

  /**
   * Kontrola před během posílá nález „chybí zákonné údaje" na
   * `?filter=blocking_data`. Stránka parametr nečetla a otevřela aktivní
   * zaměstnance, mezi kterými lidi s chybějícími údaji musela účetní hledat.
   */
  it('otevře seznam zúžený filtrem z odkazu nálezu', async () => {
    m.routeQuery.filter = 'blocking_data'
    mountPage()
    await flushPromises()

    expect(m.peoplePage).toHaveBeenLastCalledWith(expect.objectContaining({ filter: 'blocking_data' }))
    expect(m.peoplePage).not.toHaveBeenCalledWith(expect.objectContaining({ filter: 'active' }))
  })

  /*
   * U 150 nálezů kontroly před během bylo dosažitelných jen 25. Odkaz nálezu
   * teď otevře seznam zúžený na všechny jeho osoby; kód, období a datum výplaty
   * jdou na server, který osoby vybere týmž pravidlem jako nález.
   */
  it('odkaz z nálezu kontroly před během zúží seznam na osoby nálezu a nabídne cestu zpět', async () => {
    Object.assign(m.routeQuery, {
      filter: 'run_finding',
      finding: 'time_month_missing',
      period: '2026-10',
      payment_date: '2026-11-10',
    })
    const wrapper = mountPage()
    await flushPromises()

    expect(m.peoplePage).toHaveBeenCalledWith(expect.objectContaining({
      filter: 'run_finding',
      finding: 'time_month_missing',
      period: '2026-10',
      payment_date: '2026-11-10',
    }))
    const banner = wrapper.get('[data-test="people-run-finding"]')
    expect(banner.text()).toContain('payroll.people.run_finding.hint')

    await banner.get('[data-test="people-run-finding-clear"]').trigger('click')
    await flushPromises()

    expect(m.peoplePage).toHaveBeenLastCalledWith(expect.objectContaining({ filter: 'active' }))
    expect(m.peoplePage).not.toHaveBeenLastCalledWith(expect.objectContaining({ finding: 'time_month_missing' }))
    expect(wrapper.find('[data-test="people-run-finding"]').exists()).toBe(false)
  })

  it('zúžení na nález bez kódu nebo období se neuplatní', async () => {
    m.routeQuery.filter = 'run_finding'
    const wrapper = mountPage()
    await flushPromises()

    expect(m.peoplePage).toHaveBeenLastCalledWith(expect.objectContaining({ filter: 'active' }))
    expect(wrapper.find('[data-test="people-run-finding"]').exists()).toBe(false)
  })

  /*
   * Zúžení nesmí zůstat v prohlížeči: kdyby hledal jen v načtené stránce,
   * o člověku ze třetí stránky by obrazovka tvrdila, že neexistuje.
   */
  it('sends the search term and the filter to the server instead of narrowing the page', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
    const wrapper = mountPage()
    await flushPromises()

    expect(m.peoplePage).toHaveBeenLastCalledWith({
      limit: PAGE_SIZE,
      offset: 0,
      filter: 'active',
      q: '',
    })
    expect(wrapper.text()).toContain('Alfa Aktivní')
    expect(wrapper.text()).toContain('Gama K doplnění')
    expect(wrapper.text()).not.toContain('Beta Neaktivní')

    const callsBeforeTyping = m.peoplePage.mock.calls.length
    await wrapper.get('[data-test="people-search"]').setValue('Gama')
    // Na každé písmeno požadavek nejde — odklad ho musí spojit do jednoho.
    expect(m.peoplePage.mock.calls.length).toBe(callsBeforeTyping)

    await settleSearch()
    expect(m.peoplePage).toHaveBeenLastCalledWith({
      limit: PAGE_SIZE,
      offset: 0,
      filter: 'active',
      q: 'Gama',
    })
    expect(wrapper.text()).toContain('Gama K doplnění')
    expect(wrapper.text()).not.toContain('Alfa Aktivní')

    await wrapper.get('[data-test="people-search"]').setValue('')
    await settleSearch()

    const filter = wrapper.get('[data-test="people-filter"]')
    await filter.get('input').trigger('focus')
    const allOption = filter.findAll('[role="option"]')
      .find(option => option.text() === 'payroll.people.filters.all')
    expect(allOption).toBeDefined()
    await allOption!.trigger('click')
    await flushPromises()
    expect(m.peoplePage).toHaveBeenLastCalledWith(expect.objectContaining({ filter: 'all' }))
    expect(wrapper.text()).toContain('Beta Neaktivní')

    await filter.get('input').trigger('focus')
    const needsDataOption = filter.findAll('[role="option"]')
      .find(option => option.text() === 'payroll.people.filters.needs_data')
    expect(needsDataOption).toBeDefined()
    await needsDataOption!.trigger('click')
    await flushPromises()
    expect(m.peoplePage).toHaveBeenLastCalledWith(expect.objectContaining({ filter: 'needs_data' }))
    expect(wrapper.text()).toContain('Gama K doplnění')
    expect(wrapper.text()).not.toContain('Alfa Aktivní')
    expect(wrapper.text()).not.toContain('Beta Neaktivní')
    expect(wrapper.get('[data-test="quick-inputs-link"]').classes())
      .toContain('border')
  })

  /*
   * Stovky brigádníků na DPP: seznam ukazuje roční hodiny proti limitu 300 h
   * a filtr „u limitu" zužuje na serveru, aby šlo projít všechny najednou.
   */
  it('shows DPP annual hours badges and narrows to people near the limit on the server', async () => {
    const dppHours = (totalHours: number, status: 'ok' | 'approaching' | 'exceeded') => ({
      year: 2026,
      total_minutes: totalHours * 60,
      takeover_minutes: 0,
      limit_minutes: 300 * 60,
      warning_minutes: 240 * 60,
      remaining_minutes: Math.max(0, 300 - totalHours) * 60,
      status,
    })
    roster = [
      { ...person(11, 'Hosteska Pod limitem', true, false), relation_types: ['dpp'], dpp_annual_hours: dppHours(120, 'ok') },
      { ...person(12, 'Hosteska U limitu', true, false), relation_types: ['dpp'], dpp_annual_hours: dppHours(250, 'approaching') },
      { ...person(13, 'Hosteska Přes limit', true, false), relation_types: ['dpp'], dpp_annual_hours: dppHours(310, 'exceeded') },
      { ...person(14, 'Kmenový Zaměstnanec', true, false), relation_types: ['employment'], dpp_annual_hours: null },
    ]

    const wrapper = mountPage()
    await flushPromises()

    const ok = wrapper.get('[data-test="person-dpp-hours-11"]')
    expect(ok.attributes('data-status')).toBe('ok')
    expect(ok.text()).toContain('"hours":"120"')
    expect(ok.attributes('title')).toContain('payroll.people.dpp_hours.title_ok')
    expect(ok.attributes('title')).toContain('"remaining":"180"')
    expect(ok.classes()).toContain('bg-neutral-100')
    const approaching = wrapper.get('[data-test="person-dpp-hours-12"]')
    expect(approaching.attributes('data-status')).toBe('approaching')
    expect(approaching.classes()).toContain('bg-warning-50')
    expect(approaching.attributes('title')).toContain('"remaining":"50"')
    const exceeded = wrapper.get('[data-test="person-dpp-hours-13"]')
    expect(exceeded.attributes('data-status')).toBe('exceeded')
    expect(exceeded.classes()).toContain('bg-danger-50')
    expect(wrapper.find('[data-test="person-dpp-hours-14"]').exists()).toBe(false)

    const filter = wrapper.get('[data-test="people-filter"]')
    await filter.get('input').trigger('focus')
    const limitOption = filter.findAll('[role="option"]')
      .find(option => option.text() === 'payroll.people.filters.dpp_hours_limit')
    expect(limitOption).toBeDefined()
    await limitOption!.trigger('click')
    await flushPromises()

    expect(m.peoplePage).toHaveBeenLastCalledWith(expect.objectContaining({ filter: 'dpp_hours_limit' }))
    expect(wrapper.text()).toContain('Hosteska U limitu')
    expect(wrapper.text()).toContain('Hosteska Přes limit')
    expect(wrapper.text()).not.toContain('Hosteska Pod limitem')
    expect(wrapper.text()).not.toContain('Kmenový Zaměstnanec')
  })

  /*
   * Seznam osob je stránkovaný, takže musí mít čím listovat — a další stránku
   * si musí vyžádat na serveru, ne ukrojit z toho, co má načtené.
   */
  it('renders the shared pagination bar and asks the server for the next page', async () => {
    m.peoplePage.mockImplementation((params: PageParams) => Promise.resolve({
      items: [person(1, 'Alfa Aktivní', true, false)],
      total: 60,
      limit: params.limit,
      offset: params.offset,
    }))

    const wrapper = mountPage()
    await flushPromises()

    const pager = wrapper.get('[data-testid="payroll-people-pagination"]')
    expect(pager.text()).toContain('1 / 3')

    await pager.findAll('button')[1]!.trigger('click')
    await flushPromises()

    expect(m.peoplePage).toHaveBeenLastCalledWith(expect.objectContaining({
      limit: PAGE_SIZE,
      offset: PAGE_SIZE,
    }))
  })

  it('names the next setup step and gives each employee a matching CTA', async () => {
    const wrapper = mountPage()
    await flushPromises()

    const incompleteRows = wrapper.findAll('[data-test="person-next-step-3"]')
    expect(incompleteRows.length).toBeGreaterThan(0)
    expect(incompleteRows[0]!.text())
      .toContain('payroll.people.next_step.residence')

    const incompleteActions = wrapper.findAll('[data-test="edit-employee-3"]')
    expect(incompleteActions.length).toBeGreaterThan(0)
    expect(incompleteActions[0]!.text())
      .toContain('payroll.people.next_step.action.residence')

    const readyActions = wrapper.findAll('[data-test="edit-employee-1"]')
    expect(readyActions.length).toBeGreaterThan(0)
    expect(readyActions[0]!.text())
      .toContain('payroll.people.next_step.action.ready')
  })

  it('UI-24: after saving the statutory evidence refreshes the data-gap banners', async () => {
    m.person.mockResolvedValue({
      ...person(1, 'Alfa Aktivní', true, false),
      employments: [],
    })
    const wrapper = mountPage()
    await flushPromises()
    await wrapper.get('[data-test="edit-employee-1"]').trigger('click')
    await flushPromises()
    const callsBefore = m.person.mock.calls.length

    wrapper.findComponent({ name: 'PayrollPersonStatutoryEvidencePanel' }).vm.$emit('saved')
    await flushPromises()

    expect(m.person.mock.calls.length).toBe(callsBefore + 1)
    expect(m.person).toHaveBeenLastCalledWith(1)
  })

  it('po uložení zákonné evidence převezme do vztahu prohlášení k dani i splněné povinnosti', async () => {
    const relation = {
      id: 11,
      tax_declaration: null as unknown,
      checklist: [{ id: 1, item_key: 'tax_declaration', status: 'pending', effective_status: 'pending', row_version: 1 }],
    }
    const response = (employment: unknown) => ({
      ...person(1, 'Alfa Aktivní', true, false),
      employments: [employment],
    })
    m.person.mockResolvedValue(response(relation))
    const wrapper = mountPage()
    await flushPromises()
    await wrapper.get('[data-test="edit-employee-1"]').trigger('click')
    await flushPromises()
    const shown = () => wrapper.findComponent({ name: 'EmploymentCard' }).props('employment')
    const before = shown()

    m.person.mockResolvedValue(response({
      ...relation,
      tax_declaration: { status: 'signed' },
      checklist: [{ ...relation.checklist[0], effective_status: 'completed', effective_reason: 'evidence' }],
    }))
    wrapper.findComponent({ name: 'PayrollPersonStatutoryEvidencePanel' }).vm.$emit('saved')
    await flushPromises()

    expect(shown()).toBe(before)
    expect(shown().tax_declaration).toEqual({ status: 'signed' })
    expect(shown().checklist[0].effective_status).toBe('completed')
  })

  it('opens the reading summary first and keeps advanced editors collapsed', async () => {
    m.person.mockResolvedValue({
      ...person(1, 'Alfa Aktivní', true, false),
      employments: [],
    })
    const wrapper = mountPage()
    await flushPromises()

    await wrapper.get('[data-test="edit-employee-1"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-test="selected-person-editor"]').exists()).toBe(true)
    expect(wrapper.get('[data-test="quick-edit-stub"]').text()).toBe('1')
    expect(wrapper.get('[data-test="advanced-person-profile"]').attributes('open')).toBeUndefined()
  })

  /**
   * Účtárnu má smysl nabízet jen firmě, která jich má víc. S jedinou účtárnou by
   * to bylo pole s jednou možností, kterou stejně dosadí server z výchozí
   * účtárny zaměstnavatele.
   */
  it.each([
    [1, false],
    [2, true],
  ])('nabídne u nového vztahu výběr účtárny až od druhé účtárny (%i)', async (count, visible) => {
    m.person.mockResolvedValue({
      ...person(1, 'Alfa Aktivní', true, false),
      employments: [],
    })
    m.onboardingDefaults.mockResolvedValue({
      offices: Array.from({ length: count }, (_, index) => ({
        id: index + 1,
        code: `O${index + 1}`,
        name: `Účtárna ${index + 1}`,
        social_security_variable_symbol: null,
        is_active: true,
        row_version: 1,
      })),
    })
    const wrapper = mountPage()
    await flushPromises()

    await wrapper.get('[data-test="edit-employee-1"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="action-add-employment"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-test="new-employment-office"]').exists()).toBe(visible)
  })

  /**
   * Zakládání osoby vyžaduje jen jméno, druh vztahu a datum nástupu — a formulář
   * to teď říká rovnou, místo aby to uživatel zkoušel podle chybových hlášek.
   * Jméno jsou dvě pole, protože historická identita chce křestní a příjmení
   * zvlášť; celé jméno se z nich složí, takže třetí pole nepřibylo.
   */
  it('nový hodinový vztah odešle s podkladem a bez měsíční mzdy', async () => {
    m.person.mockResolvedValue({ ...person(1, 'Alfa Aktivní', true, false), employments: [] })
    const wrapper = mountPage()
    await flushPromises()
    await wrapper.get('[data-test="edit-employee-1"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="action-add-employment"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="new-employment-remuneration-type"]').setValue('hourly')
    await wrapper.get('[data-test="new-employment-hourly-rate"]').setValue('180,50')
    await wrapper.get('[data-test="new-employment-remuneration-basis"]').setValue('')
    await wrapper.get('[data-test="new-employment-form"]').trigger('submit')
    expect(m.createEmployment).not.toHaveBeenCalled()
    expect(wrapper.get('[data-test="new-employment-form"]').text()).toContain('payroll.people.remuneration.basis_required')
    const basis = wrapper.get('[data-test="new-employment-remuneration-basis"]')
    expect(basis.classes()).toContain('border-danger-500')
    expect(basis.element.parentElement?.querySelector('[data-test="field-note-error"]')?.textContent).toContain('payroll.people.remuneration.basis_required')
    await wrapper.get('[data-test="new-employment-remuneration-basis"]').setValue('Syntetická dohoda')
    await wrapper.get('[data-test="new-employment-remuneration-basis-kind"]').setValue('agreement')
    await wrapper.get('[data-test="new-employment-form"]').trigger('submit')
    expect(m.createEmployment).toHaveBeenCalledWith(1, expect.objectContaining({ monthly_gross_minor: null, terms: expect.objectContaining({ remuneration_type: 'hourly', hourly_rate_minor: 18050, remuneration_basis: 'Syntetická dohoda' }) }))
  })

  it('uchová výslovně nulovou měsíční odměnu ze šablony další dohody', async () => {
    m.agreementTemplates.mockResolvedValue([{
      id: 8, row_version: 1, name: 'Syntetická DPČ', active: true, relation_type: 'dpc',
      remuneration_type: 'monthly', hourly_rate_minor: null, monthly_gross_minor: 0,
      weekly_hours: '4.00', work_place: null, regular_workplace: null,
    }])
    const wrapper = mountPage()
    await flushPromises()
    await wrapper.get('[data-test="edit-employee-1"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="action-add-employment"]').trigger('click')
    const relation = wrapper.get('[data-test="new-employment-relation"]')
    await relation.get('input').trigger('focus')
    await relation.findAll('[role="option"]').find(option => option.text() === 'payroll.people.relations.dpc')!.trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="agreement-template-select"]').setValue('8')
    await wrapper.get('[data-test="agreement-template-apply"]').trigger('click')
    await wrapper.get('[data-test="new-employment-form"]').trigger('submit')

    expect(m.createEmployment).toHaveBeenCalledWith(1, expect.objectContaining({
      relation_type: 'dpc', monthly_gross_minor: 0,
      terms: expect.objectContaining({ remuneration_type: 'monthly', weekly_hours: '4.00' }),
    }))
  })

  it('další dohodě ponechá výchozí rozsah prázdný a odešle sjednaný nástup jako účinnost', async () => {
    const wrapper = mountPage()
    await flushPromises()
    await wrapper.get('[data-test="edit-employee-1"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="action-add-employment"]').trigger('click')
    const relation = wrapper.get('[data-test="new-employment-relation"]')
    await relation.get('input').trigger('focus')
    await relation.findAll('[role="option"]').find(option => option.text() === 'payroll.people.relations.dpc')!.trigger('click')
    const weeklyHours = wrapper.get<HTMLInputElement>('[data-test="new-employment-weekly-hours"]')
    expect(weeklyHours.element.value).toBe('')
    await weeklyHours.setValue('10,50')
    await wrapper.get('[data-test="new-employment-planned-start"]').setValue('2026-10-01')
    await wrapper.get('[data-test="new-employment-fixed-end"]').setValue('2026-12-31')
    await wrapper.get('[data-test="new-employment-form"]').trigger('submit')
    expect(m.createEmployment).toHaveBeenCalledWith(1, expect.objectContaining({ relation_type: 'dpc', terms: expect.objectContaining({
      planned_start_on: '2026-10-01', effective_from: '2026-10-01', fixed_term_end_on: '2026-12-31', weekly_hours: '10.50',
    }) }))
    expect(m.createEmployment.mock.calls[0]?.[1].terms).not.toHaveProperty('workload_basis_points')
  })

  it('u nového hodinového pracovního poměru předvyplní mzdový výměr od nástupu', async () => {
    m.person.mockResolvedValue({ ...person(1, 'Alfa Aktivní', true, false), employments: [] })
    const wrapper = mountPage()
    await flushPromises()
    await wrapper.get('[data-test="edit-employee-1"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="action-add-employment"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="new-employment-remuneration-type"]').setValue('hourly')
    await flushPromises()
    expect((wrapper.get('[data-test="new-employment-remuneration-basis-kind"]').element as HTMLSelectElement).value).toBe('wage_statement')
    expect((wrapper.get('[data-test="new-employment-remuneration-basis"]').element as HTMLInputElement).value)
      .toContain('payroll.people.remuneration.basis_default_wage_statement')
  })

  it('serverovou chybu s details.field ukáže u pole nového vztahu', async () => {
    m.person.mockResolvedValue({ ...person(1, 'Alfa Aktivní', true, false), employments: [] })
    m.createEmployment.mockRejectedValueOnce({ response: { status: 422, data: { error: {
      code: 'validation_failed', message: 'Sazba je pod minimem.', details: { field: 'hourly_rate_minor' },
    } } } })
    const wrapper = mountPage()
    await flushPromises()
    await wrapper.get('[data-test="edit-employee-1"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="action-add-employment"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="new-employment-remuneration-type"]').setValue('hourly')
    await wrapper.get('[data-test="new-employment-hourly-rate"]').setValue('50')
    await flushPromises()
    await wrapper.get('[data-test="new-employment-form"]').trigger('submit')
    await flushPromises()
    const rate = wrapper.get('[data-test="new-employment-hourly-rate"]')
    expect(rate.classes()).toContain('border-danger-500')
    expect(rate.element.parentElement?.querySelector('[data-test="field-note-error"]')?.textContent).toContain('Sazba je pod minimem.')
  })

  it('varování z uložení nového vztahu ohlásí, že vztah vznikl', async () => {
    m.person.mockResolvedValue({ ...person(1, 'Alfa Aktivní', true, false), employments: [] })
    m.createEmployment.mockResolvedValueOnce({
      employment: { id: 44, employee_id: 1, relation_type: 'employment' },
      warnings: [{ field: 'work_place', code: 'codebook_mismatch', message: 'Místo výkonu práce neodpovídá CISOB.' }],
    })
    const wrapper = mountPage()
    await flushPromises()
    await wrapper.get('[data-test="edit-employee-1"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="action-add-employment"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="new-employment-form"]').trigger('submit')
    await flushPromises()
    expect(m.toastWarning).toHaveBeenCalledWith(expect.stringContaining('Místo výkonu práce neodpovídá CISOB.'))
  })

  it('další DPP vedle otevřené dohody nabídne použít otevřenou a odešle volbu', async () => {
    m.person.mockResolvedValue({ ...person(1, 'Alfa Aktivní', true, false), employments: [] })
    m.createEmployment
      .mockRejectedValueOnce({ response: { status: 409, data: { error: {
        code: 'open_agreement_exists', message: 'Osoba už má otevřenou dohodu.',
        open_agreements: [{
          employment_id: 77, employee_id: 1, employee_name: 'Alfa Aktivní', code: 'DPP-1', status: 'active',
          start_date: '2026-06-01', end_date: '2026-06-30', reusable: true, extend_to: '2026-09-30',
        }],
      } } } })
      .mockResolvedValueOnce({ employment: { id: 77, employee_id: 1, relation_type: 'dpp', code: 'DPP-1' }, warnings: [], reused: true, extended_to: '2026-09-30' })
    const wrapper = mountPage()
    await flushPromises()
    await wrapper.get('[data-test="edit-employee-1"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="action-add-employment"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="new-employment-form"]').trigger('submit')
    await flushPromises()
    expect(m.toastError).not.toHaveBeenCalled()
    expect(wrapper.get('[data-test="new-employment-open-agreement"]').text()).toContain('payroll.people.open_agreement.guidance')
    expect(wrapper.find('[data-test="new-employment-confirm-new"]').exists()).toBe(true)
    await wrapper.get('[data-test="new-employment-reuse-77"]').trigger('click')
    await flushPromises()
    expect(m.createEmployment).toHaveBeenLastCalledWith(1, expect.objectContaining({ use_open_agreement: 77 }))
    expect(m.toastSuccess).toHaveBeenCalledWith(expect.stringContaining('payroll.people.open_agreement.reused_extended'))
    expect(wrapper.find('[data-test="new-employment-form"]').exists()).toBe(false)
  })

  it('podklad sjednání nabízí jen u hodinového režimu nového vztahu', async () => {
    m.person.mockResolvedValue({ ...person(1, 'Alfa Aktivní', true, false), employments: [] })
    const wrapper = mountPage()
    await flushPromises()
    await wrapper.get('[data-test="edit-employee-1"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="action-add-employment"]').trigger('click')
    await flushPromises()
    for (const mode of ['', 'monthly']) {
      await wrapper.get('[data-test="new-employment-remuneration-type"]').setValue(mode)
      expect(wrapper.find('[data-test="new-employment-remuneration-basis"]').exists()).toBe(false)
      expect(wrapper.find('[data-test="new-employment-remuneration-basis-kind"]').exists()).toBe(false)
    }
    await wrapper.get('[data-test="new-employment-remuneration-type"]').setValue('hourly')
    expect(wrapper.find('[data-test="new-employment-remuneration-basis"]').exists()).toBe(true)
  })

  async function newEmployeeAgreement(relationType: 'dpp' | 'dpc') {
    const wrapper = mountPage()
    await flushPromises()
    await wrapper.get('[data-test="add-employee"]').trigger('click')
    const relation = wrapper.get('[data-test="new-employee-relation"]')
    await relation.get('input').trigger('focus')
    await relation.findAll('[role="option"]').find(option => option.text() === `payroll.people.relations.${relationType}`)!.trigger('click')
    await wrapper.get('[data-test="new-employee-first-name"]').setValue('Testovací')
    await wrapper.get('[data-test="new-employee-last-name"]').setValue('Dohodářka')
    return wrapper
  }

  it('novou dohodu založí bez šablony i bez odhadu týdenní doby', async () => {
    const wrapper = await newEmployeeAgreement('dpp')
    expect(wrapper.get<HTMLInputElement>('[data-test="new-employee-agreement-hours"]').element.value).toBe('')
    await wrapper.get('[data-test="new-employee-planned-start"]').setValue('2026-10-01')
    await wrapper.get('[data-test="new-employee-fixed-end"]').setValue('2026-12-31')
    await wrapper.get('[data-test="new-employee-form"]').trigger('submit')
    expect(m.createPerson).toHaveBeenCalledWith(expect.objectContaining({
      relation_type: 'dpp', weekly_hours: null, monthly_gross: null, fixed_term_end_on: '2026-12-31',
    }))
    expect(m.createPerson.mock.calls[0]?.[0]).not.toHaveProperty('remuneration_type')
  })

  it('hodinovou DPČ založí v jednom kroku bez šablony', async () => {
    const wrapper = await newEmployeeAgreement('dpc')
    await wrapper.get('[data-test="new-employee-agreement-mode"]').setValue('hourly')
    await wrapper.get('[data-test="new-employee-agreement-amount"]').setValue('350,25')
    await wrapper.get('[data-test="new-employee-form"]').trigger('submit')
    expect(m.createPerson).not.toHaveBeenCalled()
    expect(wrapper.get('[data-test="new-employee-error"]').text()).toContain('basis_required')
    await wrapper.get('[data-test="new-employee-agreement-basis"]').setValue('Dohoda DPČ č. 12')
    await wrapper.get('[data-test="new-employee-form"]').trigger('submit')
    expect(m.createPerson).toHaveBeenCalledWith(expect.objectContaining({
      relation_type: 'dpc', remuneration_type: 'hourly', hourly_rate_minor: 35025, weekly_hours: null,
      remuneration_basis_kind: 'agreement', remuneration_basis: 'Dohoda DPČ č. 12', monthly_gross: null, monthly_gross_minor: null,
    }))
  })

  it('šablonu s nulovou měsíční odměnou lze použít i pro první dohodu osoby', async () => {
    m.agreementTemplates.mockResolvedValue([{
      id: 8, row_version: 1, name: 'Syntetická DPP', active: true, relation_type: 'dpp',
      remuneration_type: 'monthly', hourly_rate_minor: null, monthly_gross_minor: 0,
      weekly_hours: null, work_place: null, regular_workplace: null,
    }])
    const wrapper = await newEmployeeAgreement('dpp')
    await flushPromises()
    await wrapper.get('[data-test="agreement-template-select"]').setValue('8')
    await wrapper.get('[data-test="agreement-template-apply"]').trigger('click')
    await wrapper.get('[data-test="new-employee-form"]').trigger('submit')
    expect(m.createPerson).toHaveBeenCalledWith(expect.objectContaining({
      relation_type: 'dpp', remuneration_type: 'monthly', monthly_gross: null, monthly_gross_minor: 0, weekly_hours: null,
    }))
  })

  it('při uložení a přidání další osoby ponechá šablonu a datum, údaje konkrétní osoby vymaže', async () => {
    m.agreementTemplates.mockResolvedValue([{
      id: 8, row_version: 1, name: 'Syntetická DPP', active: true, relation_type: 'dpp',
      remuneration_type: 'hourly', hourly_rate_minor: 35000, monthly_gross_minor: null,
      weekly_hours: '10.00', work_place: 'Ostrava', regular_workplace: null,
    }])
    const wrapper = await newEmployeeAgreement('dpp')
    await flushPromises()
    await wrapper.get('[data-test="agreement-template-select"]').setValue('8')
    await wrapper.get('[data-test="agreement-template-apply"]').trigger('click')
    const input = (id: string) => wrapper.get<HTMLInputElement>(`[data-test="${id}"]`)
    await input('new-employee-planned-start').setValue('2026-10-01')
    await input('new-employee-fixed-end').setValue('2026-12-31')
    await input('new-employee-code').setValue('DPP1042')
    await input('new-employee-birth-surname').setValue('Dřívější')
    await input('new-employee-agreement-basis').setValue('Dohoda č. 12')
    await input('new-employee-agreement-amount').setValue('380')

    wrapper.get('[data-test="new-employee-form"]').element.dispatchEvent(new SubmitEvent('submit', {
      bubbles: true,
      cancelable: true,
      submitter: wrapper.get<HTMLButtonElement>('[data-test="new-employee-save-next"]').element,
    }))
    await flushPromises()
    expect(m.createPerson).toHaveBeenCalledTimes(1)
    expect(m.createPerson).toHaveBeenCalledWith(expect.objectContaining({
      relation_type: 'dpp', hourly_rate_minor: 38000, employment_code: 'DPP1042',
      planned_start_on: '2026-10-01', fixed_term_end_on: '2026-12-31',
      remuneration_basis: 'Dohoda č. 12', birth_surname: 'Dřívější',
    }))
    for (const id of ['first-name', 'last-name', 'birth-surname', 'code', 'fixed-end', 'agreement-basis']) {
      expect(input(`new-employee-${id}`).element.value).toBe('')
    }
    expect(input('new-employee-planned-start').element.value).toBe('01. 10. 2026')
    expect(input('new-employee-agreement-amount').element.value).toBe('350.00')
    expect(input('new-employee-agreement-hours').element.value).toBe('10.00')
  })

  it('u zakládání osoby značí hvězdičkou jen povinná pole', async () => {
    const wrapper = mountPage()
    await flushPromises()
    await wrapper.get('[data-test="add-employee"]').trigger('click')
    await nextTick()

    const form = wrapper.get('[data-test="new-employee-form"]')
    expect(form.findAll('[data-test="required-mark"]')).toHaveLength(4)
    expect(wrapper.get('[data-test="new-employee-required-hint"]').text())
      .toContain('payroll.people.create.required_hint')
    expect(form.get('[data-test="new-employee-birth-number"]').attributes('required'))
      .toBeUndefined()
  })

  /**
   * „Přidat zaměstnance" je i uvnitř prázdného stavu dole, takže kdo klikl tam,
   * zůstal odscrollovaný u seznamu a formulář nahoře vůbec neviděl. Formulář
   * proto seznam schová — stejně jako editace osoby.
   */
  it('při zakládání zaměstnance schová seznam i toolbar', async () => {
    const wrapper = mountPage()
    await flushPromises()
    expect(wrapper.find('[data-test="people-list"]').exists()).toBe(true)

    await wrapper.get('[data-test="add-employee"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-test="new-employee-form"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="people-list"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="people-search"]').exists()).toBe(false)

    await wrapper.get('[data-test="new-employee-form"]').get('button').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="people-list"]').exists()).toBe(true)
  })

  /**
   * Detaily (rodné číslo, nástup, úvazek, účtárna, pojišťovna) patří do TÉHOŽ
   * formuláře — dřív se úvazek dosazoval natvrdo na 40 hodin a pojišťovnu bylo
   * nutné doplnit až v zákonné evidenci na kartě.
   */
  it('založí zaměstnance i s úvazkem, účtárnou a zdravotní pojišťovnou najednou', async () => {
    m.onboardingDefaults.mockResolvedValue({
      default_health_insurer_code: '111',
      offices: [
        { id: 1, code: 'O1', name: 'Praha', social_security_variable_symbol: null, is_active: true, row_version: 1 },
        { id: 2, code: 'O2', name: 'Brno', social_security_variable_symbol: null, is_active: true, row_version: 1 },
      ],
    })
    const wrapper = mountPage()
    await flushPromises()
    await wrapper.get('[data-test="add-employee"]').trigger('click')
    await flushPromises()

    // Výchozí pojišťovna zaměstnavatele se předvyplní.
    expect((wrapper.get('[data-test="new-employee-insurer"]').element as HTMLSelectElement).value)
      .toBe('111')
    await wrapper.get('[data-test="new-employee-first-name"]').setValue('Delta')
    await wrapper.get('[data-test="new-employee-last-name"]').setValue('Nová')
    await wrapper.get('[data-test="new-employee-planned-start"]').setValue('2026-09-01')
    await wrapper.get('[data-test="new-employee-weekly-hours"]').setValue('20.00')
    wrapper.findAllComponents({ name: 'SearchableSelect' })
      .find(component => component.attributes('data-test') === 'new-employee-office')!
      .vm.$emit('update:modelValue', 2)
    await wrapper.get('[data-test="new-employee-form"]').trigger('submit')
    await flushPromises()

    // Pojišťovna je zákonná evidence osoby, ne sloupec karty — jde ale TÝMŽ
    // požadavkem, aby ji nemohl minout zaměstnanec založený druhým voláním.
    expect(m.createPerson).toHaveBeenCalledWith(expect.objectContaining({
      weekly_hours: '20.00',
      office_id: 2,
      planned_start_on: '2026-09-01',
      health_insurer_code: '111',
    }))
    expect(m.saveStatutoryEvidence).not.toHaveBeenCalled()
  })

  /**
   * UI-3 + UI-10: datum narození se doplní z rodného čísla (jen do prázdného
   * pole) a rodné příjmení jde s příjmením, dokud ho uživatel nepřepíše.
   */
  it('doplní datum narození z rodného čísla a rodné příjmení z příjmení', async () => {
    const wrapper = mountPage()
    await flushPromises()
    await wrapper.get('[data-test="add-employee"]').trigger('click')
    await flushPromises()

    await wrapper.get('[data-test="new-employee-first-name"]').setValue('Jana')
    await wrapper.get('[data-test="new-employee-last-name"]').setValue('Nová')
    expect((wrapper.get('[data-test="new-employee-birth-surname"]').element as HTMLInputElement).value)
      .toBe('Nová')
    await wrapper.get('[data-test="new-employee-birth-number"]').setValue('915203/1234')
    await flushPromises()
    expect(wrapper.find('[data-test="new-employee-birth-date-derived"]').exists()).toBe(true)

    await wrapper.get('[data-test="new-employee-birth-surname"]').setValue('Stará')
    await wrapper.get('[data-test="new-employee-last-name"]').setValue('Nováková')
    await wrapper.get('[data-test="new-employee-form"]').trigger('submit')
    await flushPromises()

    expect(m.createPerson).toHaveBeenCalledWith(expect.objectContaining({
      last_name: 'Nováková',
      birth_surname: 'Stará',
      birth_date: '1991-02-03',
      birth_number: '915203/1234',
    }))
  })

  it('pošle zadané osobní číslo a neplatný tvar odmítne ještě v prohlížeči', async () => {
    const wrapper = mountPage()
    await flushPromises()
    await wrapper.get('[data-test="add-employee"]').trigger('click')
    await flushPromises()

    await wrapper.get('[data-test="new-employee-first-name"]').setValue('Delta')
    await wrapper.get('[data-test="new-employee-last-name"]').setValue('Nová')
    await wrapper.get('[data-test="new-employee-code"]').setValue('ZAM 1')
    expect(wrapper.find('[data-test="new-employee-code-error"]').text())
      .toContain('payroll.common.personal_number_invalid')
    await wrapper.get('[data-test="new-employee-form"]').trigger('submit')
    await flushPromises()
    expect(m.createPerson).not.toHaveBeenCalled()
    expect(m.toastError).toHaveBeenCalledWith('payroll.common.personal_number_invalid')

    await wrapper.get('[data-test="new-employee-code"]').setValue(' 1042/A ')
    expect(wrapper.find('[data-test="new-employee-code-error"]').exists()).toBe(false)
    await wrapper.get('[data-test="new-employee-form"]').trigger('submit')
    await flushPromises()
    expect(m.createPerson).toHaveBeenCalledWith(expect.objectContaining({
      employment_code: '1042/A',
    }))
  })

  it('names the edited person in the header even without a structured name', async () => {
    // Osoba „test" má vyplněné jen zobrazované jméno — strukturované pole je
    // prázdné a formulář by bez hlavičky vypadal anonymně.
    m.person.mockResolvedValue({
      ...person(1, 'test', true, true),
      employment_count: 2,
      employments: [],
    })
    const wrapper = mountPage()
    await flushPromises()

    await wrapper.get('[data-test="edit-employee-1"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-test="person-header-name"]').text()).toBe('test')
    expect(wrapper.get('[data-test="person-breadcrumbs"]').text()).toContain('test')
    expect(wrapper.getComponent({ name: 'RouterLink' }).props('to'))
      .toEqual({ name: 'payroll-dashboard' })
    expect(wrapper.get('[data-test="person-header-employments"]').text())
      .toContain('payroll.people.header_employments')
    /*
     * Karta musí sama říct, CO chybí — na to si uživatel stěžoval. Souhrn
     * jmenuje údaj lidským názvem a nabízí tlačítko, které na něj doskočí.
     */
    expect(wrapper.find('[data-test="person-data-gap-summary"]').exists()).toBe(true)
    expect(wrapper.get('[data-test="person-data-gap-blocking"]').text())
      .toContain('payroll.people.data_gap.residence')
    expect(wrapper.find('[data-test="person-data-gap-open-residence"]').exists())
      .toBe(true)
  })

  it('hides the list while editing so no other person stays in view', async () => {
    m.person.mockResolvedValue({
      ...person(1, 'Alfa Aktivní', true, false),
      employments: [],
    })
    const wrapper = mountPage()
    await flushPromises()
    expect(wrapper.text()).toContain('Gama K doplnění')

    await wrapper.get('[data-test="edit-employee-1"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-test="people-list"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Gama K doplnění')
    expect(wrapper.get('[data-test="person-header-name"]').text()).toBe('Alfa Aktivní')
  })

  it('returns to the list from the breadcrumb and keeps the search and filter', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
    m.person.mockResolvedValue({
      ...person(3, 'Gama K doplnění', true, true),
      employments: [],
    })
    const wrapper = mountPage()
    await flushPromises()

    const filter = wrapper.get('[data-test="people-filter"]')
    await filter.get('input').trigger('focus')
    const allOption = filter.findAll('[role="option"]')
      .find(option => option.text() === 'payroll.people.filters.all')
    await allOption!.trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="people-search"]').setValue('Gama')
    await settleSearch()

    await wrapper.get('[data-test="edit-employee-3"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="people-list"]').exists()).toBe(false)

    await wrapper.get('[data-test="breadcrumb-people"]').trigger('click')
    await nextTick()

    expect(wrapper.find('[data-test="people-list"]').exists()).toBe(true)
    // Návrat, který resetuje filtr, je horší než žádný.
    expect((wrapper.get('[data-test="people-search"]').element as HTMLInputElement).value)
      .toBe('Gama')
    expect(wrapper.text()).toContain('Gama K doplnění')
    expect(wrapper.text()).not.toContain('Alfa Aktivní')
  })

  it('names what disappears before deleting the person and drops them from the list', async () => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
    m.deletePerson.mockResolvedValue({})
    m.person.mockResolvedValue({
      ...person(1, 'Alfa Aktivní', true, false),
      employments: [],
    })
    const wrapper = mountPage()
    await flushPromises()
    await wrapper.get('[data-test="edit-employee-1"]').trigger('click')
    await flushPromises()

    await wrapper.get('[data-test="action-delete-person"]').trigger('click')
    await flushPromises()

    // Dialog musí předem říct, že kaskáda odklidí i vztahy osoby.
    expect(confirm).toHaveBeenCalledWith(
      expect.stringContaining('payroll.people.delete.person_confirm'),
    )
    expect(confirm.mock.calls[0]![0]).toContain('person_cascade.profile')
    expect(m.deletePerson).toHaveBeenCalledWith(1)
    expect(wrapper.find('[data-test="people-list"]').exists()).toBe(true)
    expect(wrapper.text()).not.toContain('Alfa Aktivní')
    confirm.mockRestore()
  })

  it('explains why a person cannot be deleted instead of hiding the reason', async () => {
    roster = [{
      ...person(1, 'Alfa Aktivní', true, false),
      can_delete: false,
      delete_blocker: {
        code: 'payroll_employee_in_run',
        message: 'Zaměstnanec je zahrnutý v revizi mzdového běhu.',
        employment_id: null,
        employment_code: null,
      },
    }]
    m.person.mockResolvedValue({
      ...person(1, 'Alfa Aktivní', true, false),
      employments: [],
    })
    const wrapper = mountPage()
    await flushPromises()
    await wrapper.get('[data-test="edit-employee-1"]').trigger('click')
    await flushPromises()

    // Trvalý banner nad kartou zabíral nejlepší místo stránky vysvětlením něčeho,
    // co uživatel zrovna nedělá — akce se proto nabízí a důvod přijde na kliknutí.
    expect(wrapper.find('[data-test="person-delete-blocker"]').exists()).toBe(false)
    await wrapper.get('[data-test="action-delete-person"]').trigger('click')
    expect(m.toastError)
      .toHaveBeenCalledWith('Zaměstnanec je zahrnutý v revizi mzdového běhu.')
  })

  it('creates the shared accounting employee, reloads payroll people and opens next-step detail', async () => {
    roster = []
    m.createPerson.mockImplementation(() => {
      roster = [person(4, 'Delta Nová', true, true)]
      return Promise.resolve({
        id: 4,
        full_name: 'Delta Nová',
        employments: [{ id: 44, employee_id: 4, relation_type: 'employment' }],
      })
    })
    const wrapper = mountPage()
    await flushPromises()

    await wrapper.get('[data-test="add-employee"]').trigger('click')
    expect(wrapper.find('[data-test="new-employee-relation"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="new-employee-planned-start"]').exists()).toBe(true)
    const relation = wrapper.get('[data-test="new-employee-relation"]')
    await relation.get('input').trigger('focus')
    expect(relation.findAll('[role="option"]').map(option => option.text())).toEqual([
      'payroll.people.relations.employment',
      'payroll.people.relations.small_scale_employment',
      'payroll.people.relations.dpp',
      'payroll.people.relations.dpc',
      'payroll.people.relations.partner_dependent',
      'payroll.people.relations.statutory_body',
    ])
    await wrapper.get('[data-test="new-employee-first-name"]').setValue(' Delta ')
    await wrapper.get('[data-test="new-employee-last-name"]').setValue(' Nová ')
    await wrapper.get('[data-test="new-employee-birth-number"]').setValue('0001010009')
    await wrapper.get('[data-test="new-employee-form"]').trigger('submit')
    await flushPromises()

    expect(m.createPerson).toHaveBeenCalledWith({
      // Celé jméno vzniklo spojením zadaných částí, ne opisem třetího pole.
      full_name: 'Delta Nová',
      first_name: 'Delta',
      last_name: 'Nová',
      // Rodné příjmení se předvyplní příjmením, datum narození z rodného čísla.
      birth_surname: 'Nová',
      birth_date: '2000-01-01',
      birth_number: '0001010009',
      relation_type: 'employment',
      planned_start_on: expect.stringMatching(/^\d{4}-\d{2}-\d{2}$/),
      // Nevyplněné osobní číslo přidělí server, klient pošle null.
      employment_code: null,
      monthly_gross: null,
      office_id: null,
      // Úvazek jde nově rovnou ze zakládacího formuláře, ne až z nové verze podmínek.
      weekly_hours: '40.00',
      health_insurer_code: null,
      // Tři otázky pro ČSSZ jdou rovnou ze zakládacího formuláře s předvybraným
      // „ne" — jinak by je účetní potkala až u zmrazení měsíčního hlášení.
      jmhz_apz_contribution_status: 'no',
      jmhz_apz_instrument_code: null,
      jmhz_functional_benefits_status: 'no',
      jmhz_temporary_assignment_status: 'no',
    })
    // Nová osoba musí být vidět i tehdy, když ji předchozí zúžení schovalo.
    expect(m.peoplePage).toHaveBeenLastCalledWith({
      limit: PAGE_SIZE,
      offset: 0,
      filter: 'all',
      q: '',
    })
    expect(m.createEmployment).not.toHaveBeenCalled()
    expect(m.person).not.toHaveBeenCalled()
    expect(wrapper.get('[data-test="employee-created-next"]').text())
      .toContain('payroll.people.create.next_steps')
    expect(wrapper.text()).not.toContain('0001010009')
    expect(wrapper.find('[data-test="new-employee-form"]').exists()).toBe(false)
    expect(m.toastSuccess).toHaveBeenCalledWith(
      'payroll.people.create.created',
    )
  })

  it('reports an exact atomic creation error without reloading a partial person', async () => {
    roster = []
    m.createPerson.mockRejectedValue({
      response: {
        data: {
          error: {
            message: 'Zaměstnance a pracovní vztah nelze založit.',
            fields: {
              planned_start_on: ['Datum nástupu je mimo povolené období; nic nebylo uloženo.'],
            },
          },
        },
      },
    })
    const wrapper = mountPage()
    await flushPromises()
    const callsBeforeSubmit = m.peoplePage.mock.calls.length

    await wrapper.get('[data-test="add-employee"]').trigger('click')
    await wrapper.get('[data-test="new-employee-first-name"]').setValue('Delta')
    await wrapper.get('[data-test="new-employee-last-name"]').setValue('Nová')
    await wrapper.get('[data-test="new-employee-form"]').trigger('submit')
    await flushPromises()

    expect(m.createPerson).toHaveBeenCalledOnce()
    expect(m.createEmployment).not.toHaveBeenCalled()
    expect(wrapper.find('[data-test="new-employee-form"]').exists()).toBe(true)
    expect(wrapper.get('[data-test="new-employee-error"]').text())
      .toContain('nic nebylo uloženo')
    expect(m.peoplePage.mock.calls.length).toBe(callsBeforeSubmit)
  })

  it('shows the exact backend validation message', async () => {
    roster = []
    m.createPerson.mockRejectedValue({
      response: {
        data: {
          error: {
            message: 'Zaměstnanec již existuje.',
            fields: {
              full_name: ['Použijte existujícího zaměstnance.'],
            },
          },
        },
      },
    })
    const wrapper = mountPage()
    await flushPromises()

    await wrapper.get('[data-test="add-employee"]').trigger('click')
    await wrapper.get('[data-test="new-employee-first-name"]').setValue('Duplicitní')
    await wrapper.get('[data-test="new-employee-last-name"]').setValue('Osoba')
    await wrapper.get('[data-test="new-employee-form"]').trigger('submit')
    await flushPromises()

    expect(m.toastError).toHaveBeenCalledWith(
      'Zaměstnanec již existuje.: Použijte existujícího zaměstnance.',
    )
    expect(wrapper.get('[data-test="new-employee-error"]').text())
      .toContain('Použijte existujícího zaměstnance.')
  })

  /*
   * Bez křestního jména a příjmení hlásí měsíční JMHZ „Historická identita
   * nemá explicitní jméno a příjmení" a účetní je musí doplnit ručně na kartě
   * osoby. Zakládací formulář je proto vybírá ZVLÁŠŤ a bez obou neodešle nic —
   * dřív posílal jen celé jméno a obě části zůstaly v identitě prázdné.
   */
  it('sends the separately entered first and last name into the seeded identity', async () => {
    roster = []
    m.createPerson.mockImplementation(() => {
      roster = [person(5, 'Jan Novák', true, true)]
      return Promise.resolve({
        id: 5,
        full_name: 'Jan Novák',
        employments: [{ id: 55, employee_id: 5, relation_type: 'employment' }],
      })
    })
    const wrapper = mountPage()
    await flushPromises()
    await wrapper.get('[data-test="add-employee"]').trigger('click')

    // Samotné příjmení osobu nezaloží — server by dostal identitu bez jména.
    await wrapper.get('[data-test="new-employee-last-name"]').setValue('Novák')
    await wrapper.get('[data-test="new-employee-form"]').trigger('submit')
    await flushPromises()
    expect(m.createPerson).not.toHaveBeenCalled()
    expect(m.toastError).toHaveBeenCalledWith('payroll.people.create.name_required')

    await wrapper.get('[data-test="new-employee-first-name"]').setValue('Jan')
    expect(wrapper.get('[data-test="new-employee-full-name-preview"]').text())
      .toContain('payroll.people.create.full_name_preview')
    await wrapper.get('[data-test="new-employee-form"]').trigger('submit')
    await flushPromises()

    expect(m.createPerson).toHaveBeenCalledWith(expect.objectContaining({
      full_name: 'Jan Novák',
      first_name: 'Jan',
      last_name: 'Novák',
    }))
  })

  /*
   * Deep-link musí fungovat i na osobu, která na načtené stránce není —
   * neaktivní člověk ve výchozím filtru chybí a listovat kvůli odkazu celý
   * seznam by stálo tolik požadavků, kolik má firma stránek.
   */
  it('proklik z kontroly běhu otevře hromadnou opravu na období běhu', async () => {
    m.routeQuery.bulk = 'workplace'
    m.routeQuery.period = '2026-02'
    const wrapper = mount(PeopleList, {
      global: {
        stubs: {
          ActionBar: true,
          RouterLink: true,
          EmploymentCard: true,
          PayrollPersonQuickEdit: true,
          PayrollPersonProfilePanel: true,
          PayrollPersonStatutoryEvidencePanel: true,
          PayrollWorkplaceBulkFillDialog: {
            props: ['periodStart', 'employmentIds'],
            template: '<div data-test="workplace-bulk-stub">{{ periodStart }}</div>',
          },
          PayrollBulkClosureDialog: { template: '<div data-test="closure-bulk-stub" />' },
        },
      },
    })
    await flushPromises()

    expect(wrapper.get('[data-test="workplace-bulk-stub"]').text()).toBe('2026-02-01')
    expect(wrapper.find('[data-test="closure-bulk-stub"]').exists()).toBe(false)
    wrapper.unmount()
  })

  /*
   * „Zavřít" v dialogu Ukončit skončené dohody otevřeném z běhu vedlo na seznam
   * zaměstnanců. S `back` se po zavření vrací tam, odkud proklik přišel.
   */
  it('zavření hromadného dialogu z běhu vrátí zpět do běhu', async () => {
    m.routeQuery.bulk = 'closure'
    m.routeQuery.period = '2026-02'
    m.routeQuery.back = '/payroll/runs?period=2026-02'
    const stubs = {
      ActionBar: true,
      RouterLink: true,
      EmploymentCard: true,
      PayrollPersonQuickEdit: true,
      PayrollPersonProfilePanel: true,
      PayrollPersonStatutoryEvidencePanel: true,
      PayrollBulkClosureDialog: {
        emits: ['close'],
        template: '<button type="button" data-test="closure-bulk-close" @click="$emit(\'close\')" />',
      },
    }
    const wrapper = mount(PeopleList, { global: { stubs } })
    await flushPromises()
    await wrapper.get('[data-test="closure-bulk-close"]').trigger('click')
    await flushPromises()

    expect(m.routerPush).toHaveBeenCalledWith('/payroll/runs?period=2026-02')
    expect(m.routerReplace).not.toHaveBeenCalledWith(expect.objectContaining({ query: expect.anything() }))
    wrapper.unmount()

    // Cizí adresa v `back` se nepoužije; bez návratu se jen uklidí povel z adresy.
    m.routerPush.mockClear()
    m.routeQuery.back = 'https://example.invalid/'
    const external = mount(PeopleList, { global: { stubs } })
    await flushPromises()
    await external.get('[data-test="closure-bulk-close"]').trigger('click')
    await flushPromises()
    expect(m.routerPush).not.toHaveBeenCalled()
    expect(m.routerReplace).toHaveBeenCalledWith({ query: { period: '2026-02' } })
    external.unmount()
  })

  it('proklik z kontroly běhu předá hromadnému prohlášení období běhu', async () => {
    m.routeQuery.bulk = 'declaration_signed'
    m.routeQuery.period = '2027-02'
    m.routeQuery.employees = '7,9'
    const wrapper = mount(PeopleList, {
      global: {
        stubs: {
          ActionBar: true,
          RouterLink: true,
          EmploymentCard: true,
          PayrollPersonQuickEdit: true,
          PayrollPersonProfilePanel: true,
          PayrollPersonStatutoryEvidencePanel: true,
          PayrollDeclarationSignBulkDialog: {
            props: ['employeeIds', 'period'],
            template: '<div data-test="declaration-sign-stub">{{ period }} {{ employeeIds.join(",") }}</div>',
          },
        },
      },
    })
    await flushPromises()

    expect(wrapper.get('[data-test="declaration-sign-stub"]').text()).toBe('2027-02 7,9')
    wrapper.unmount()
  })

  it('proklik z kontroly běhu otevře hromadná výplatní pravidla pro osoby nálezu', async () => {
    m.routeQuery.bulk = 'payout_defaults'
    m.routeQuery.employees = '7,9'
    const wrapper = mount(PeopleList, {
      global: {
        stubs: {
          ActionBar: true,
          RouterLink: true,
          EmploymentCard: true,
          PayrollPersonQuickEdit: true,
          PayrollPersonProfilePanel: true,
          PayrollPersonStatutoryEvidencePanel: true,
          PayrollPayoutDefaultsBulkDialog: {
            props: ['employeeIds'],
            template: '<div data-test="payout-bulk-stub">{{ employeeIds.join(",") }}</div>',
          },
        },
      },
    })
    await flushPromises()

    expect(wrapper.get('[data-test="payout-bulk-stub"]').text()).toBe('7,9')
    wrapper.unmount()
  })

  it('Další funkce otevřou výplatní pravidla pro všechny osoby bez pravidla', async () => {
    const wrapper = mount(PeopleList, {
      global: {
        stubs: {
          ActionBar: {
            props: ['actions'],
            template: '<div><button v-for="action in actions" :key="action.key" type="button" :data-test="`action-${action.key}`" @click="action.run && action.run()">{{ action.label }}</button></div>',
          },
          RouterLink: true,
          EmploymentCard: true,
          PayrollPersonQuickEdit: true,
          PayrollPersonProfilePanel: true,
          PayrollPersonStatutoryEvidencePanel: true,
          PayrollPayoutDefaultsBulkDialog: {
            props: ['employeeIds'],
            template: '<div data-test="payout-bulk-stub">{{ employeeIds === null ? "all" : employeeIds.join(",") }}</div>',
          },
        },
      },
    })
    await flushPromises()
    expect(wrapper.find('[data-test="payout-bulk-stub"]').exists()).toBe(false)
    await wrapper.get('[data-test="action-payout-defaults-bulk"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-test="payout-bulk-stub"]').text()).toBe('all')
    wrapper.unmount()
  })

  it('opens a person missing from the page by fetching that single detail', async () => {
    m.routeQuery.person = '2'
    m.person.mockResolvedValue({
      ...person(2, 'Beta Neaktivní', false, false),
      employments: [],
    })
    const wrapper = mountPage()
    await flushPromises()

    expect(m.person).toHaveBeenCalledWith(2)
    expect(m.peoplePage).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[data-test="selected-person-editor"]').exists()).toBe(true)
    expect(wrapper.get('[data-test="person-header-name"]').text()).toBe('Beta Neaktivní')
  })

  it('opens the employee card from an employment deep-link', async () => {
    m.routeQuery.employment = '44'
    m.person.mockResolvedValue({
      ...person(4, 'Delta Nová', true, true),
      employments: [],
    })
    const wrapper = mountPage()
    await flushPromises()

    expect(m.employmentAgendaSummary).toHaveBeenCalledWith(44)
    expect(m.person).toHaveBeenCalledWith(4)
    expect(wrapper.find('[data-test="selected-person-editor"]').exists()).toBe(true)
    expect(wrapper.get('[data-test="person-header-name"]').text()).toBe('Delta Nová')
  })

  it.each([['bez osoby', null], ['s osobou', '4']])('odkaz na vztah bez sekce (%s) doskočí na jeho kartu', async (_label, personId) => {
    m.routeQuery.employment = '44'
    if (personId !== null) m.routeQuery.person = personId
    const focus = vi.fn()
    m.person.mockResolvedValue({
      ...person(4, 'Delta Nová', true, true),
      employments: [{ id: 43 }, { id: 44 }],
    })
    const wrapper = mountPage(defineComponent({
      props: ['employment'],
      setup(props, { expose }) {
        expose({ employmentId: computed(() => props.employment.id), focusCard: () => focus(props.employment.id), focusSection: vi.fn() })
        return () => null
      },
    }))
    await flushPromises()
    expect(focus).toHaveBeenCalledExactlyOnceWith(44)

    // Úklid jiného povelu z adresy kartu vztahu znovu nehledá.
    m.routeQuery.field = 'first_name'
    await flushPromises()
    expect(focus).toHaveBeenCalledOnce()
    wrapper.unmount()
  })

  it.each(['jmhz_profile', 'exit_documents'])('směruje panel %s do přesně vybraného vztahu, nikoli do první karty osoby', async panel => {
    m.routeQuery.employment = '44'
    m.routeQuery.panel = panel
    m.routeQuery.field = 'jmhz_deep_mining_work_applies'
    const focus = vi.fn()
    m.person.mockResolvedValue({
      ...person(4, 'Delta Nová', true, true),
      employments: [{ id: 43 }, { id: 44 }],
    })
    const wrapper = mountPage(defineComponent({
      props: ['employment'],
      setup(props, { expose }) {
        expose({ employmentId: computed(() => props.employment.id), focusSection: (panel: string, field: string) => focus(props.employment.id, panel, field) })
        return () => null
      },
    }))
    await flushPromises()
    expect(focus).toHaveBeenCalledExactlyOnceWith(44, panel, 'jmhz_deep_mining_work_applies')
    expect(m.routerReplace).toHaveBeenCalledWith({ query: { employment: '44' } })
    expect(wrapper.get('[data-test="advanced-person-profile"]').attributes('open')).toBeUndefined()
    wrapper.unmount()
  })

  /*
   * Blokace „chybí počáteční roční úhrny" vede na Počáteční stavy. Ty karta
   * vztahu kreslí jen u hlavního vztahu a jen se známým začátkem vedení mezd,
   * takže doskok musí počkat na capabilities a vybrat hlavní vztah.
   */
  it('doskočí na počáteční stavy hlavního vztahu až se známým začátkem mezd', async () => {
    m.routeQuery.person = '4'
    m.routeQuery.panel = 'opening_balances'
    const focus = vi.fn()
    m.person.mockResolvedValue({
      ...person(4, 'Delta Nová', true, true),
      employments: [{ id: 43, is_primary: false }, { id: 44, is_primary: true }],
    })
    const wrapper = mountPage(defineComponent({
      props: ['employment', 'payrollStartPeriod'],
      setup(props, { expose }) {
        expose({
          employmentId: computed(() => props.employment.id),
          isPrimary: computed(() => props.employment.is_primary === true),
          holdsOpeningBalances: computed(() => props.employment.is_primary === true && props.payrollStartPeriod !== null),
          focusSection: (panel: string) => focus(props.employment.id, panel, props.payrollStartPeriod),
        })
        return () => null
      },
    }))
    await flushPromises()

    expect(focus).toHaveBeenCalledExactlyOnceWith(44, 'opening_balances', '2026-01-01')
    wrapper.unmount()
  })

  it('prefers an explicit person deep-link over an accompanying employment id', async () => {
    m.routeQuery.person = '2'
    m.routeQuery.employment = '44'
    m.person.mockResolvedValue({
      ...person(2, 'Beta Neaktivní', false, false),
      employments: [],
    })
    const wrapper = mountPage()
    await flushPromises()

    expect(m.employmentAgendaSummary).not.toHaveBeenCalled()
    expect(m.person).toHaveBeenCalledWith(2)
    expect(wrapper.get('[data-test="person-header-name"]').text()).toBe('Beta Neaktivní')
  })

  it.each(['0', '-1', 'not-an-id'])(
    'ignores invalid employment deep-link %s without fetching a detail',
    async (employment) => {
      m.routeQuery.employment = employment
      const wrapper = mountPage()
      await flushPromises()

      expect(m.employmentAgendaSummary).not.toHaveBeenCalled()
      expect(m.person).not.toHaveBeenCalled()
      expect(wrapper.find('[data-test="selected-person-editor"]').exists()).toBe(false)
    },
  )

  it('keeps a missing employment deep-link silent and closed', async () => {
    m.routeQuery.employment = '404'
    m.employmentAgendaSummary.mockRejectedValue(new Error('not found'))
    const wrapper = mountPage()
    await flushPromises()

    expect(m.person).not.toHaveBeenCalled()
    expect(wrapper.find('[data-test="selected-person-editor"]').exists()).toBe(false)
    expect(m.toastError).not.toHaveBeenCalled()
  })

  it('ignores an unknown person id in the query', async () => {
    m.routeQuery.person = '999'
    m.person.mockRejectedValue(new Error('not found'))
    const wrapper = mountPage()
    await flushPromises()

    expect(wrapper.find('[data-test="selected-person-editor"]').exists()).toBe(false)
    expect(m.toastError).not.toHaveBeenCalled()
  })

  /**
   * UX-1: karta měla až osm samostatných Uložit a neuložená sekce při
   * přepnutí tiše zmizela. Sekce se hlásí ke společné liště dole.
   */
  it('jedno společné Uložit dole jmenuje rozdělané sekce a uloží je; zavření se zeptá', async () => {
    m.person.mockResolvedValue({ ...person(1, 'test', true, true), employments: [] })
    const save = vi.fn(async () => true)
    const DirtySection = defineComponent({
      props: ['personId', 'canWrite'],
      setup() {
        const state = { dirty: true }
        usePersonCardSaveSection({
          label: () => 'Běžné údaje',
          dirty: () => state.dirty,
          save: async () => { state.dirty = false; return save() },
          discard: () => { state.dirty = false },
        })
        return () => null
      },
    })
    const wrapper = mount(PeopleList, {
      global: {
        stubs: {
          ActionBar: true,
          RouterLink: { name: 'RouterLink', props: ['to'], template: '<a><slot /></a>' },
          EmploymentCard: true,
          PayrollPersonQuickEdit: DirtySection,
          PayrollPersonProfilePanel: true,
          PayrollPersonStatutoryEvidencePanel: true,
        },
      },
    })
    await flushPromises()
    await wrapper.get('[data-test="edit-employee-1"]').trigger('click')
    await flushPromises()

    const bar = wrapper.get('[data-test="person-card-save-bar"]')
    expect(bar.get('[data-test="person-card-save-sections"]').text()).toBe('Běžné údaje')

    const confirmSpy = vi.spyOn(window, 'confirm').mockReturnValue(false)
    await wrapper.get('[data-test="back-to-people"]').trigger('click')
    expect(confirmSpy).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[data-test="selected-person-editor"]').exists()).toBe(true)
    confirmSpy.mockRestore()

    await bar.get('[data-test="person-card-save"]').trigger('click')
    await flushPromises()
    expect(save).toHaveBeenCalledTimes(1)
  })

  it.each([
    ['Na kartě chybí: hlavní kontakt.', 'Na kartě chybí: hlavní kontakt.'],
    ['Vyplňte telefon', 'Vyplňte telefon.'],
    ['', null],
  ])('hláška o zastaveném uložení řekne důvod sekce (%s)', async (problem, reason) => {
    m.person.mockResolvedValue({ ...person(1, 'test', true, true), employments: [] })
    const FailingSection = defineComponent({
      props: ['personId', 'canWrite'],
      setup() {
        usePersonCardSaveSection({
          label: () => 'Osobní údaje',
          dirty: () => true,
          save: async () => false,
          discard: () => {},
          problem: () => problem,
        })
        return () => null
      },
    })
    const wrapper = mount(PeopleList, {
      global: {
        stubs: {
          ActionBar: true,
          RouterLink: { name: 'RouterLink', props: ['to'], template: '<a><slot /></a>' },
          EmploymentCard: true,
          PayrollPersonQuickEdit: FailingSection,
          PayrollPersonProfilePanel: true,
          PayrollPersonStatutoryEvidencePanel: true,
        },
      },
    })
    await flushPromises()
    await wrapper.get('[data-test="edit-employee-1"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="person-card-save"]').trigger('click')
    await flushPromises()

    expect(m.toastError).toHaveBeenCalledTimes(1)
    expect(m.toastError).toHaveBeenCalledWith(reason === null
      ? `payroll.people.card_save.stopped:${JSON.stringify({ section: 'Osobní údaje' })}`
      : `payroll.people.card_save.stopped_reason:${JSON.stringify({ section: 'Osobní údaje', reason })}`)
  })
})
