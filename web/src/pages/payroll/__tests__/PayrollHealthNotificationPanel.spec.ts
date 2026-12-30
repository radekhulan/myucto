import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const m = vi.hoisted(() => ({
  capability: vi.fn(),
  duties: vi.fn(),
  registerPeriod: vi.fn(),
  prepare: vi.fn(),
  enqueueIsds: vi.fn(),
  enqueueBulkIsds: vi.fn(),
  gatewayStart: vi.fn(),
  mobileKeyProfile: vi.fn(),
  startMobileKeyOutbox: vi.fn(),
  mobileKeyOutboxConfirm: vi.fn(),
  runs: vi.fn(),
  submissionDetail: vi.fn(),
  downloadSubmissionArtifact: vi.fn(),
  saveIsdsFormat: vi.fn(),
  prepareBulk: vi.fn(),
  downloadBulk: vi.fn(),
}))

vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 1 }) }))
vi.mock('@/api/isdsAccess', () => ({ isdsAccessApi: { choices: vi.fn().mockResolvedValue([]) } }))

vi.mock('@/api/dataBox', () => ({
  dataBoxApi: {
    gatewayStartPayroll: m.gatewayStart,
    mobileKeyProfile: m.mobileKeyProfile,
    startMobileKeyOutbox: m.startMobileKeyOutbox,
    mobileKeyOutboxConfirm: m.mobileKeyOutboxConfirm,
  },
}))

vi.mock('@/api/payrollHealthNotifications', () => ({
  payrollHealthNotificationApi: {
    capability: m.capability,
    saveIsdsFormat: m.saveIsdsFormat,
    duties: m.duties,
    registerPeriodObligations: m.registerPeriod,
    preparePaymentOverview: m.prepare,
    enqueuePaymentOverviewIsds: m.enqueueIsds,
    enqueueBulkNotificationIsds: m.enqueueBulkIsds,
    prepareBulkNotification: m.prepareBulk,
    downloadBulkNotification: m.downloadBulk,
  },
}))

vi.mock('@/api/payroll', () => ({
  payrollApi: {
    runs: m.runs,
    submissionDetail: m.submissionDetail,
    downloadSubmissionArtifact: m.downloadSubmissionArtifact,
  },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    canWrite: (permission: string) => permission === 'payroll.submissions',
    submissionTestEnvironmentAllowed: true,
  }),
}))

vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({
    t: (key: string, parameters?: Record<string, string | number>) =>
      parameters
        ? `${key} ${Object.values(parameters).join(' ')}`
        : key,
    locale: { value: 'cs' },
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

import PayrollHealthNotificationPanel
  from '@/pages/payroll/PayrollHealthNotificationPanel.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { routeLocationKey } from 'vue-router'
import { payrollWorkingPeriod } from '@/pages/payroll/payrollComponentsUi'

/**
 * Vybere hodnotu v `SearchableSelect` přes jeho model. Rozbalovací seznam se
 * tu neklikáme — testuje se panel, ne komponenta výběru, která má vlastní spec.
 */
function pick(
  wrapper: ReturnType<typeof mount>,
  testId: string,
  value: unknown,
): void {
  const target = wrapper.findAllComponents(SearchableSelect)
    .find(component => component.attributes('data-test') === testId) as
      { vm: { $emit: (event: string, payload: unknown) => void } } | undefined
  if (!target) {
    throw new Error(`SearchableSelect [data-test="${testId}"] nenalezen.`)
  }
  target.vm.$emit('update:modelValue', value)
}

const CHANNEL_111 = {
  insurer_code: '111',
  insurer_name: 'VZP ČR',
  kind: 'own_portal',
  data_box_id: 'i48ae3q',
  portal_url: null,
  isds_attachment_format: 'none',
  isds_attachment_rules: [],
  accepts_shared_data_message: false,
  automated_dispatch_documented: false,
  undocumented_reason_code: 'zp_portal_dispatch_unavailable',
  note: 'Formát přílohy PPZ pro ISDS není doložený.',
}

const CHANNEL_205 = {
  insurer_code: '205',
  insurer_name: 'ČPZP',
  kind: 'shared_portal',
  data_box_id: 'mk5ab8i',
  portal_url: 'https://portal.cpzp.cz',
  isds_attachment_format: 'xml',
  isds_attachment_rules: [{ from: '2026-01-01', to: null, format: 'xml' }],
  accepts_shared_data_message: true,
  automated_dispatch_documented: false,
  undocumented_reason_code: 'zp_portal_gateway_description_on_request',
  note: 'XML lze podat E-přepážkou nebo datovou schránkou.',
}

const CHANNEL_209 = {
  insurer_code: '209',
  insurer_name: 'ZP Škoda',
  kind: 'shared_portal',
  data_box_id: '5kpadkp',
  portal_url: 'https://portal.zpskoda.cz',
  isds_attachment_format: 'text_pdf',
  isds_attachment_rules: [{
    from: '2026-01-01',
    to: null,
    format: 'text_pdf',
  }],
  accepts_shared_data_message: false,
  automated_dispatch_documented: false,
  undocumented_reason_code: 'zp_shared_data_message_acceptance_unconfirmed',
  note: 'Datová schránka přijímá vytěžitelné PDF.',
}

const RULE = {
  kind: 'employment_start',
  label: 'Nástup zaměstnance do zaměstnání',
  employer_reports: true,
  effective_from: '1997-04-01',
  effective_to: null,
  act: 'zákon č. 48/1997 Sb.',
  section: '§ 10 zákona č. 48/1997 Sb.',
  source: '§ 10 zákona č. 48/1997 Sb.',
  source_status: 'statute_verified',
  verified_on: '2026-08-15',
  note: '',
}

function dutyItem(overrides: Record<string, unknown> = {}) {
  return {
    id: 'payroll_health_notification:9:employment_start:2026-06-03',
    obligation_id: null,
    employment_id: 9,
    employee_id: 4,
    full_name: 'Syntetická osoba',
    kind: 'employment_start',
    label: RULE.label,
    insurer_code: '111',
    occurred_on: '2026-06-03',
    reported_by_employer: true,
    rule: RULE,
    deadline: {
      earliest_submission_on: '2026-06-03',
      due_on: '2026-06-11',
      calendar_basis: 'calendar_days',
      ruleset_id: 'cz-health-insurance-notification-deadlines.v1',
      ruleset_hash: 'a'.repeat(64),
      source: '§ 10 zákona č. 48/1997 Sb.',
      source_status: 'statute_verified',
    },
    change_code: { documented: true, code: 'P', reason: null },
    channel: CHANNEL_111,
    dispatch: {
      supported: false,
      reason_code: 'zp_shared_data_message_acceptance_unconfirmed',
      reason: 'Automatické odeslání pojišťovně 111 není doložené.',
      channel: CHANNEL_111,
    },
    ...overrides,
  }
}

function dutyPage(overrides: Record<string, unknown> = {}) {
  return {
    period: '2026-06',
    environment: 'production',
    items: [dutyItem()],
    total: 1,
    limit: 50,
    offset: 0,
    summary: {
      total: 1,
      reported_by_employer: 1,
      reported_by_insured: 0,
      code_documented: 1,
      code_undocumented: 0,
      overdue: 0,
    },
    unresolved_employments: [],
    ...overrides,
  }
}

function setup() {
  m.capability.mockResolvedValue({
    schema_reference: 'payroll-health-submission-capability.v1',
    shared_data_message_since: '2026-01-01',
    documents: {},
    channels: { 111: CHANNEL_111, 205: CHANNEL_205, 209: CHANNEL_209 },
    automated_dispatch: {
      supported: false,
      reason_code: 'zp_portal_dispatch_unavailable',
    },
    isds_dispatch: {
      supported: true,
      requires_user_confirmation: true,
      automatic_inbox: false,
    },
    change_codes: {
      total: 25,
      narrowing_effective_from: '2026-01-01',
      mapping_from_duty_documented: [
        'employment_start',
        'employment_end',
        'maternity_leave_start',
        'parental_leave_start',
        'maternity_or_parental_leave_end',
      ],
    },
    duties: [RULE],
    verification_reference: 'private/Mzdy/21-ZP-PODANI-RESERSE.md',
  })
  m.duties.mockResolvedValue(dutyPage())
  m.registerPeriod.mockResolvedValue({
    items: [{
      duty_id: 'employment_start:9:2026-06-03',
      obligation_id: 71,
      created: true,
    }],
    total: 1,
    created: 1,
  })
  m.runs.mockResolvedValue([{
    id: 3,
    period_start: '2026-06-01',
    revision_id: 12,
    revision_no: 1,
    revision_status: 'approved',
  }])
  m.mobileKeyProfile.mockResolvedValue({
    saved: false,
    username: null,
    environment: 'production',
  })
  m.gatewayStart.mockResolvedValue({
    session_id: 1,
    app_token: 'token',
    redirect_url: 'https://www.datovka.gov.cz/as/login',
    login_guidance: 'Přihlaste se metodou, kterou nabízí ISDS.',
    login_policy_documented: true,
    expires_at: '2026-08-25 15:00:00',
    resumed: false,
  })
}

describe('PayrollHealthNotificationPanel', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    setup()
  })

  it('vypíše povinnost i s lhůtou a doloženým kódem změny', async () => {
    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()

    const rows = wrapper.findAll('[data-test="health-notification-row"]')
    expect(rows).toHaveLength(1)
    expect(rows[0].text()).toContain('Syntetická osoba')
    expect(rows[0].text()).toContain('P')
    // Q15-30: u termínu je vidět pramen lhůty (8 dnů vs. 20. den u dohod).
    expect(rows[0].get('[data-test="health-notification-deadline-source"]').text())
      .toBe('§ 10 zákona č. 48/1997 Sb.')
  })

  it('dva nástupy téže osoby rozliší druhem vztahu a osobním číslem, přestup vztah neuvádí', async () => {
    m.duties.mockResolvedValue(dutyPage({
      items: [
        dutyItem({ id: 'a', employment_code: 'ZAM-4', relation_type: 'employment' }),
        dutyItem({ id: 'b', employment_id: 10, employment_code: '2', relation_type: 'dpc' }),
        dutyItem({ id: 'c', kind: 'insurer_change', employment_code: 'ZAM-4', relation_type: 'employment' }),
      ],
      unresolved_employments: [{
        employment_id: 11, full_name: 'Syntetická osoba', employment_code: '3', relation_type: 'dpp',
        reason_code: 'zp_insurer_missing', reason: 'Chybí pojišťovna.',
      }],
    }))
    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()

    const rows = wrapper.findAll('[data-test="health-notification-row"]')
    expect(rows[0].get('[data-test="health-notification-employment"]').text())
      .toBe('payroll.people.relations.employment , payroll.common.personal_number_short ZAM-4')
    expect(rows[1].get('[data-test="health-notification-employment"]').text()).toContain('personal_number_short 2')
    expect(rows[1].get('[data-test="health-hoz-duty"]').attributes('aria-label')).toContain('relations.dpc')
    expect(rows[2].find('[data-test="health-notification-employment"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="health-notifications-unresolved"]').text()).toContain('personal_number_short 3')
  })

  it('oznámení z doby před MyÚčtem ukáže jako vyřízené předchozím programem, ne po lhůtě', async () => {
    m.duties.mockResolvedValue(dutyPage({
      items: [dutyItem({ handled_by_predecessor: true, deadline: { ...dutyItem().deadline, due_on: '2026-03-11' } })],
      summary: { ...dutyPage().summary, overdue: 0, handled_by_predecessor: 1 },
    }))
    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()

    const badge = wrapper.get('[data-test="health-notification-deadline"]')
    expect(badge.text()).toContain('payroll.health_notifications.deadline.predecessor')
    expect(badge.classes()).not.toContain('bg-danger-50')
    expect(wrapper.find('[data-test="health-notifications-summary-predecessor"]').exists()).toBe(true)
  })

  /**
   * Jádro zadání: omezení musí být vidět DŘÍV, než na ně uživatel narazí.
   * Panel s omezeními se proto vykresluje vždy, ne až po chybě.
   */
  it('řekne, co modul neumí, ještě než se na cokoli klikne', async () => {
    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()

    const limits = wrapper.find('[data-test="health-notifications-limits"]')
    expect(limits.exists()).toBe(true)
    expect(limits.text()).toContain('payroll.health_notifications.limits.no_transport')
    expect(limits.text()).toContain('payroll.health_notifications.limits.manual_delivery')
    // Tři nedoložené druhy povinnosti se vyjmenují, ne shrnou do „některé".
    expect(limits.text()).toContain('payroll.health_notifications.kind.insurer_change')
    expect(limits.text()).toContain('payroll.health_notifications.kind.employee_data_change')
    expect(limits.text()).toContain('payroll.health_notifications.kind.state_category_other')
  })

  it('formát přílohy nabídne jen tam, kde pojišťovna připouští víc možností, a volbu uloží', async () => {
    const channel = {
      ...CHANNEL_209,
      isds_attachment_format: 'text_pdf_and_xml',
      isds_attachment_default: 'text_pdf_and_xml',
      isds_attachment_options: ['text_pdf_and_xml', 'text_pdf', 'xml'],
    }
    m.capability.mockResolvedValue({
      ...await m.capability(),
      channels: { 205: { ...CHANNEL_205, isds_attachment_options: ['xml'] }, 209: channel },
    })
    m.saveIsdsFormat.mockResolvedValueOnce({ ...channel, isds_attachment_format: 'text_pdf' })
    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()

    const select = () => wrapper.findAllComponents(SearchableSelect)
      .find(component => component.attributes('data-test') === 'health-isds-format-209') as
        unknown as { props: (name: string) => unknown }
    expect(wrapper.find('[data-test="health-isds-format-205"]').exists()).toBe(false)
    expect(select().props('modelValue')).toBe('text_pdf_and_xml')
    expect(wrapper.get('[data-test="health-notifications-limits"]').text())
      .toContain('payroll.health_notifications.isds_both_supported')

    pick(wrapper, 'health-isds-format-209', 'text_pdf_and_xml')
    expect(m.saveIsdsFormat).not.toHaveBeenCalled()
    pick(wrapper, 'health-isds-format-209', 'text_pdf')
    await flushPromises()
    expect(m.saveIsdsFormat).toHaveBeenCalledExactlyOnceWith('209', 'text_pdf')
    expect(select().props('modelValue')).toBe('text_pdf')
    expect(wrapper.text()).toContain('payroll.health_notifications.isds_format.saved')

    m.saveIsdsFormat.mockRejectedValueOnce(new Error('Formát se nepodařilo uložit.'))
    pick(wrapper, 'health-isds-format-209', 'xml')
    await flushPromises()
    expect(select().props('modelValue')).toBe('text_pdf')
    expect(wrapper.text()).toContain('Formát se nepodařilo uložit.')
    expect(wrapper.text()).not.toContain('payroll.health_notifications.isds_format.saved')
  })

  it('u nedoloženého kódu ukáže konkrétní důvod, ne obecnou hlášku', async () => {
    m.duties.mockResolvedValue(dutyPage({
      items: [dutyItem({
        kind: 'insurer_change',
        change_code: {
          documented: false,
          code: null,
          reason: 'Přestup se hlásí každé pojišťovně jinak, bez směru kód neplyne.',
        },
      })],
    }))
    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()

    const badge = wrapper.find('[data-test="health-notification-code-undocumented"]')
    expect(badge.exists()).toBe(true)
    expect(badge.attributes('title')).toContain('bez směru kód neplyne')
  })

  /**
   * Přestup: odhláška u dosavadní pojišťovny (O) k poslednímu dni u ní
   * a přihláška u nové (P). Řádek musí říct, která z obou vět to je.
   */
  it('u přestupu pojmenuje odhlášku a přihlášku i s kódem', async () => {
    m.duties.mockResolvedValue(dutyPage({
      items: [
        dutyItem({
          id: 'payroll_health_notification:12:insurer_change:2026-07-01:outgoing',
          kind: 'insurer_change',
          insurer_direction: 'outgoing',
          reported_change_on: '2026-06-30',
          occurred_on: '2026-07-01',
          change_code: { documented: true, code: 'O', reason: null },
        }),
        dutyItem({
          id: 'payroll_health_notification:12:insurer_change:2026-07-01',
          kind: 'insurer_change',
          insurer_code: '205',
          insurer_direction: 'incoming',
          reported_change_on: '2026-07-01',
          occurred_on: '2026-07-01',
          change_code: { documented: true, code: 'P', reason: null },
        }),
      ],
    }))
    const wrapper = mount(PayrollHealthNotificationPanel, { global: { provide: {
      [routeLocationKey as symbol]: { query: { period: '2026-07', hoz: '1', employee: '4', kind: 'insurer_change' } },
    } } })
    await flushPromises()

    expect(m.duties).toHaveBeenCalledWith('2026-07', expect.objectContaining({
      employee_id: 4, insurer_code: null, kind: 'insurer_change',
    }))
    const directions = wrapper.findAll('[data-test="health-notification-direction"]')
      .map(node => node.text())
    expect(directions).toHaveLength(2)
    expect(directions[0]).toContain('insurer_direction.outgoing')
    expect(directions[1]).toContain('insurer_direction.incoming')
    expect(wrapper.find('[data-test="health-notification-code-undocumented"]').exists()).toBe(false)
  })

  /**
   * Selhání načtení nesmí vypadat jako prázdná agenda — u osmidenní lhůty je
   * to nejdražší možná lež.
   */
  it('na selhání načtení ukáže failed stav, ne prázdný', async () => {
    m.duties.mockRejectedValue(new Error('boom'))
    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()

    expect(wrapper.find('[data-test="health-notifications-failed"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="health-notifications-empty"]').exists()).toBe(false)
  })

  it('sdílené období ze záložky použije a jeho změnu pošle zpátky', async () => {
    const wrapper = mount(PayrollHealthNotificationPanel, { props: { period: '2026-10' } })
    await flushPromises()

    expect(m.duties.mock.calls[0]?.[0]).toBe('2026-10')
    await wrapper.find('[data-test="health-notifications-period"]').setValue('2026-11')
    expect(wrapper.emitted('update:period')?.at(-1)).toEqual(['2026-11'])
  })

  it('při selhání dalšího načtení nevynuluje už zobrazená data', async () => {
    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()
    expect(wrapper.findAll('[data-test="health-notification-row"]')).toHaveLength(1)

    m.duties.mockRejectedValue(new Error('boom'))
    await wrapper.find('[data-test="health-notifications-period"]').setValue('2026-07')
    await flushPromises()

    expect(wrapper.findAll('[data-test="health-notification-row"]')).toHaveLength(1)
    expect(wrapper.find('[data-test="health-notifications-stale"]').exists()).toBe(true)
  })

  it('filtr posílá na server a stránkuje se tam taky', async () => {
    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()

    await wrapper.find('[data-test="health-notifications-undocumented"]').setValue(true)
    await flushPromises()

    const lastCall = m.duties.mock.calls.at(-1)
    expect(lastCall?.[0]).toBe(payrollWorkingPeriod())
    expect(lastCall?.[1]).toMatchObject({
      undocumented_code_only: true,
      limit: 50,
      offset: 0,
    })
  })

  /**
   * Dlaždice počítají celý měsíc, tabulka pod nimi jen filtrovaný výběr.
   * Bez popisku by to vypadalo, že souhrn filtr ignoruje omylem.
   */
  it('při zapnutém filtru řekne, že dlaždice počítají celý měsíc', async () => {
    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()
    expect(wrapper.find('[data-test="health-notifications-summary-scope"]').exists())
      .toBe(false)

    await wrapper.find('[data-test="health-notifications-undocumented"]').setValue(true)
    await flushPromises()

    expect(wrapper.find('[data-test="health-notifications-summary-scope"]').exists())
      .toBe(true)
  })

  it('vztah bez pojišťovny pojmenuje místo vypuštění', async () => {
    m.duties.mockResolvedValue(dutyPage({
      unresolved_employments: [{
        employment_id: 11,
        full_name: 'Osoba bez pojišťovny',
        reason_code: 'zp_insurer_code_missing',
        reason: 'Zaměstnanec nemá evidovanou zdravotní pojišťovnu.',
      }],
    }))
    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()

    const box = wrapper.find('[data-test="health-notifications-unresolved"]')
    expect(box.exists()).toBe(true)
    expect(box.text()).toContain('Osoba bez pojišťovny')
  })

  /**
   * Soubor vzniká i u zablokovaného podání — a právě tam ho účetní potřebuje
   * vidět. Stahování se proto za `schema_validated` neschovává.
   */
  it('nabídne stažení XML i u blokující výhrady a ukáže její důvod', async () => {
    m.prepare.mockResolvedValue({
      submission_id: 55,
      obligation_id: 7,
      part_id: 8,
      artifact_id: 9,
      status: 'draft',
      row_version: 3,
      insurer_code: '111',
      period: '2026-06',
      agenda_code: 'PPZ_2026',
      supplier_id: 1,
      environment: 'production',
      revision_id: 12,
      artifact_sha256: 'b'.repeat(64),
      created: true,
      deadline: {
        earliest_submission_on: '2026-06-30',
        due_on: '2026-07-20',
        calendar_basis: 'calendar_days',
        ruleset_id: 'cz-health-insurance-notification-deadlines.v1',
        ruleset_hash: 'a'.repeat(64),
        source: '§ 25 odst. 3 zákona č. 592/1992 Sb.',
        source_status: 'statute_verified',
      },
      schema_validated: false,
      dispatch: {
        supported: false,
        reason_code: 'zp_shared_data_message_acceptance_unconfirmed',
        reason: 'Odeslání pojišťovně 111 není doložené.',
        channel: CHANNEL_111,
      },
    })
    m.submissionDetail.mockResolvedValue({
      submission: { id: 55 },
      parts: [],
      artifacts: [{ id: 9, mime_type: 'application/xml', byte_size: 512 }],
      issues: [],
      receipts: [],
    })

    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()

    // Revizi a pojišťovnu vybere uživatel; SearchableSelect je v testu
    // adresovaný přes svůj model, ne přes rozbalovací seznam.
    pick(wrapper, 'health-prepare-revision', 12)
    pick(wrapper, 'health-prepare-insurer', '111')
    await flushPromises()

    const prepareButton = wrapper.findAll('button')
      .find(button => button.text()
        .includes('payroll.health_notifications.prepare.action'))
    expect(prepareButton).toBeDefined()
    await prepareButton!.trigger('click')
    await flushPromises()

    expect(m.prepare).toHaveBeenCalledWith(12, '111', 'production')

    const result = wrapper.find('[data-test="health-prepare-result"]')
    expect(result.exists()).toBe(true)
    expect(result.text()).toContain('payroll.health_notifications.prepare.blocked')
    // Důvod nedostupnosti odeslání se ukazuje i u výsledku, ne jen nahoře.
    expect(result.text()).toContain('Odeslání pojišťovně 111 není doložené.')

    // Stažení JE k dispozici, přestože podání zůstalo v konceptu.
    const download = wrapper.find('[data-test="health-prepare-download"]')
    expect(download.exists()).toBe(true)
    await download.trigger('click')
    await flushPromises()

    expect(m.downloadSubmissionArtifact).toHaveBeenCalledWith(
      55,
      expect.objectContaining({ id: 9 }),
    )
  })

  it('u platné věty ohlásí platnost a lhůtu', async () => {
    m.prepare.mockResolvedValue({
      submission_id: 56,
      obligation_id: 7,
      part_id: 8,
      artifact_id: 10,
      status: 'ready',
      row_version: 4,
      insurer_code: '111',
      period: '2026-06',
      agenda_code: 'PPZ_2026',
      supplier_id: 1,
      environment: 'production',
      revision_id: 12,
      artifact_sha256: 'c'.repeat(64),
      created: true,
      deadline: {
        earliest_submission_on: '2026-06-30',
        due_on: '2026-07-20',
        calendar_basis: 'calendar_days',
        ruleset_id: 'cz-health-insurance-notification-deadlines.v1',
        ruleset_hash: 'a'.repeat(64),
        source: '§ 25 odst. 3 zákona č. 592/1992 Sb.',
        source_status: 'statute_verified',
      },
      schema_validated: true,
      dispatch: {
        supported: false,
        reason_code: 'zp_shared_data_message_acceptance_unconfirmed',
        reason: 'Odeslání pojišťovně 111 není doložené.',
        channel: CHANNEL_111,
      },
    })

    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()
    pick(wrapper, 'health-prepare-revision', 12)
    pick(wrapper, 'health-prepare-insurer', '111')
    await flushPromises()

    const prepareButton = wrapper.findAll('button')
      .find(button => button.text()
        .includes('payroll.health_notifications.prepare.action'))
    await prepareButton!.trigger('click')
    await flushPromises()

    const result = wrapper.find('[data-test="health-prepare-result"]')
    expect(result.text()).toContain('payroll.health_notifications.prepare.valid')
    // Platnost NEZNAMENÁ, že se odešle — přiznání zůstává i u zelené věty.
    expect(result.text()).toContain('Odeslání pojišťovně 111 není doložené.')
  })

  it('HOZ pouze výslovně synchronizuje do inboxu a netvrdí sestavení ani odeslání', async () => {
    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()

    expect(m.registerPeriod).not.toHaveBeenCalled()
    m.duties.mockResolvedValue(dutyPage({
      items: [dutyItem({ obligation_id: 71 })],
    }))
    const syncButton = wrapper.findAll('button').find(button =>
      button.text().includes('payroll.health_notifications.hoz_sync.action'),
    )
    expect(syncButton).toBeDefined()
    await syncButton!.trigger('click')
    await flushPromises()

    expect(m.registerPeriod).toHaveBeenCalledTimes(1)
    expect(m.registerPeriod).toHaveBeenCalledWith(payrollWorkingPeriod())
    const result = wrapper.get('[data-test="health-hoz-sync-result"]')
    expect(result.text()).toContain('payroll.health_notifications.hoz_sync.done')
    const row = wrapper.get('[data-test="health-notification-row"]')
    expect(row.text()).toContain(
      'payroll.health_notifications.state.obligation_registered',
    )
    expect(wrapper.get('[data-test="health-hoz-sync"]').text())
      .not.toContain('payroll.health_notifications.prepare.isds_ready')
  })

  it('po obnovení stránky načte evidovaný stav HOZ ze serveru', async () => {
    m.duties.mockResolvedValue(dutyPage({
      items: [dutyItem({ obligation_id: 71 })],
    }))

    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()

    expect(m.registerPeriod).not.toHaveBeenCalled()
    expect(wrapper.get('[data-test="health-notification-row"]').text()).toContain(
      'payroll.health_notifications.state.obligation_registered',
    )
  })

  // Ostré odeslání se ptá; dialog se teleportuje do <body>, ne do wrapperu.
  async function confirmProductionSend(): Promise<void> {
    const buttons = document.querySelectorAll<HTMLButtonElement>(
      '[data-test="production-send-confirm-yes"]',
    )
    const button = buttons[buttons.length - 1]
    expect(button).toBeDefined()
    button!.click()
    await flushPromises()
  }

  it('po přepnutí do testu neumí zařadit pozdní ostrý PPZ', async () => {
    let finish!: () => void
    const pending = new Promise<void>(resolve => { finish = resolve })
    m.prepare.mockImplementationOnce(async () => {
      await pending
      return { submission_id: 57, supplier_id: 1, environment: 'production', agenda_code: 'PPZ_2026', revision_id: 12, insurer_code: '205', schema_validated: true, status: 'ready',
        artifact_sha256: 'd'.repeat(64), deadline: { due_on: '2026-07-20' }, period: '2026-06', dispatch: { supported: false, channel: CHANNEL_205 } }
    })
    const wrapper = mount(PayrollHealthNotificationPanel, { props: { environment: 'production' } })
    await flushPromises()
    pick(wrapper, 'health-prepare-revision', 12)
    pick(wrapper, 'health-prepare-insurer', '205')
    await flushPromises()
    await wrapper.findAll('button').find(button => button.text()
      .includes('payroll.health_notifications.prepare.action'))!.trigger('click')
    expect(m.prepare).toHaveBeenCalledWith(12, '205', 'production')
    await wrapper.setProps({ environment: 'test' })
    await flushPromises()
    finish()
    await flushPromises()
    const enqueue = wrapper.find('[data-test="health-prepare-isds"]')
    if (enqueue.exists()) await enqueue.trigger('click')
    await flushPromises()
    expect(m.enqueueIsds).not.toHaveBeenCalled()
  })

  it('ponechá novější PPZ, když odpovědi přijdou v opačném pořadí', async () => {
    const result = {
      submission_id: 57, insurer_code: '205', supplier_id: 1, environment: 'production',
      agenda_code: 'PPZ_2026', revision_id: 12, period: '2026-06', status: 'ready', schema_validated: true,
      artifact_sha256: 'd'.repeat(64), deadline: { due_on: '2026-07-20' }, dispatch: { supported: false, channel: CHANNEL_205 },
    }
    let finish!: (value: typeof result) => void
    m.prepare.mockImplementationOnce(() => new Promise(resolve => { finish = resolve }))
      .mockResolvedValueOnce({ ...result, submission_id: 58, artifact_sha256: 'e'.repeat(64), insurer_code: '209' })
    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()
    const prepare = () => wrapper.findAll('button').find(button => button.text()
      .includes('payroll.health_notifications.prepare.action'))!.trigger('click')
    pick(wrapper, 'health-prepare-insurer', '205')
    await flushPromises()
    await prepare()
    pick(wrapper, 'health-prepare-insurer', '209')
    await flushPromises()
    await prepare()
    await flushPromises()
    finish(result)
    await flushPromises()
    expect(wrapper.get('[data-test="health-prepare-result"]').text()).toContain('eeeeeeeeeeeeeeee…')
    expect(wrapper.get('[data-test="health-prepare-result"]').text()).not.toContain('dddddddddddddddd…')
  })

  it('po změně revize během potvrzení původní PPZ nezařadí', async () => {
    m.prepare.mockResolvedValueOnce({
      submission_id: 57, insurer_code: '205', supplier_id: 1, environment: 'production',
      agenda_code: 'PPZ_2026', revision_id: 12, period: '2026-06', status: 'ready', schema_validated: true,
      artifact_sha256: 'd'.repeat(64), deadline: { due_on: '2026-07-20' }, dispatch: { supported: false, channel: CHANNEL_205 },
    })
    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()
    pick(wrapper, 'health-prepare-insurer', '205')
    await flushPromises()
    await wrapper.findAll('button').find(button => button.text()
      .includes('payroll.health_notifications.prepare.action'))!.trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="health-prepare-isds"]').trigger('click')
    pick(wrapper, 'health-prepare-revision', 13)
    await flushPromises()
    await confirmProductionSend()
    expect(m.enqueueIsds).not.toHaveBeenCalled()
  })

  it('po změně období zahodí opožděné připravené HOZ', async () => {
    m.duties.mockResolvedValue(dutyPage({ items: [dutyItem({ insurer_code: '205' })] }))
    let finish!: () => void
    m.prepareBulk.mockImplementationOnce(async () => {
      await new Promise<void>(resolve => { finish = resolve })
      return {
        submission_id: 61, insurer_code: '205', supplier_id: 1, environment: 'production',
        agenda_code: 'HOZ_2026', period: '2026-06', status: 'ready', schema_validated: true,
        artifact_sha256: 'd'.repeat(64), deadline: { due_on: '2026-07-20' }, dispatch: { supported: false, channel: CHANNEL_205 },
      }
    })
    const wrapper = mount(PayrollHealthNotificationPanel, { props: { period: '2026-06' } })
    await flushPromises()
    await wrapper.get('[data-test="health-hoz-duty"]').setValue(true)
    await wrapper.get('[data-test="health-prepare-bulk-action"]').trigger('click')
    expect(m.prepareBulk).toHaveBeenCalled()
    await wrapper.setProps({ period: '2026-07' })
    finish()
    await flushPromises()
    expect(wrapper.find('[data-test="health-prepare-bulk-result"]').exists()).toBe(false)
    expect(m.enqueueBulkIsds).not.toHaveBeenCalled()
  })

  it('platnou větu připraví do ISDS, ale netvrdí, že byla odeslána', async () => {
    m.prepare.mockResolvedValue({
      submission_id: 57,
      obligation_id: 7,
      part_id: 8,
      artifact_id: 11,
      status: 'ready',
      row_version: 4,
      insurer_code: '205',
      period: '2026-06',
      agenda_code: 'PPZ_2026',
      supplier_id: 1,
      environment: 'production',
      revision_id: 12,
      artifact_sha256: 'd'.repeat(64),
      created: true,
      deadline: {
        earliest_submission_on: '2026-06-30',
        due_on: '2026-07-20',
        calendar_basis: 'calendar_days',
        ruleset_id: 'cz-health-insurance-notification-deadlines.v1',
        ruleset_hash: 'a'.repeat(64),
        source: '§ 25 odst. 3 zákona č. 592/1992 Sb.',
        source_status: 'statute_verified',
      },
      schema_validated: true,
      dispatch: {
        supported: false,
        reason_code: 'zp_portal_gateway_description_on_request',
        reason: 'Automatické portálové API není doložené.',
        channel: CHANNEL_205,
      },
    })
  m.enqueueIsds.mockResolvedValue({
      outbox_id: 91,
      created: true,
      recipient: { box_id: 'mk5ab8i', name: 'ČPZP (205)' },
      subject: 'Přehled pojistného 2026-06 — zdravotní pojišťovna 205',
      attachment: {
        filename: 'mzdove-podani-57-11.xml',
        mime: 'application/xml',
        sha256: 'd'.repeat(64),
        bytes: 512,
        format: 'xml',
      },
      transport: {
        automatic: false,
        channel: 'manual_upload',
        reason: 'isds_gateway_unavailable',
      },
      outbox_url: '/admin/databox?tab=outbox',
    })

    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()
    pick(wrapper, 'health-prepare-revision', 12)
    pick(wrapper, 'health-prepare-insurer', '205')
    await flushPromises()

    const prepareButton = wrapper.findAll('button')
      .find(button => button.text()
        .includes('payroll.health_notifications.prepare.action'))
    await prepareButton!.trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-test="health-prepare-result"]').text())
      .toContain('payroll.submissions.overview.status.ready')

    const isdsButton = wrapper.get('[data-test="health-prepare-isds"]')
    expect(isdsButton.attributes('disabled')).toBeUndefined()
    await isdsButton.trigger('click')
    await flushPromises()
    expect(m.enqueueIsds).not.toHaveBeenCalled()
    await confirmProductionSend()

    expect(m.enqueueIsds).toHaveBeenCalledWith(57, '205', { supplier_id: 1, environment: 'production', agenda_code: 'PPZ_2026', revision_id: 12, period: '2026-06' })
    const result = wrapper.get('[data-test="health-prepare-isds-result"]')
    expect(result.text()).toContain('payroll.health_notifications.prepare.isds_ready')
    expect(result.text()).toContain('mk5ab8i')
    expect(result.text()).not.toContain('odesláno')
    expect(wrapper.get('[data-test="health-prepare-isds"]').attributes('disabled'))
      .toBeDefined()
    await wrapper.get('[data-test="health-prepare-isds"]').trigger('click')
    expect(m.enqueueIsds).toHaveBeenCalledTimes(1)
  })

  /**
   * `mobile_key` NENÍ totéž jako `manual_upload` — místo odkazu na frontu se
   * musí nabídnout rovnou tlačítko, protože podání jde poslat z aplikace.
   */
  it('u kanálu mobile_key nabídne rovnou odeslání z aplikace, ne jen odkaz do fronty', async () => {
    m.prepare.mockResolvedValue({
      submission_id: 57,
      obligation_id: 7,
      artifact_id: 11,
      status: 'ready',
      row_version: 4,
      insurer_code: '205',
      period: '2026-06',
      agenda_code: 'PPZ_2026',
      supplier_id: 1,
      environment: 'production',
      revision_id: 12,
      artifact_sha256: 'd'.repeat(64),
      created: true,
      deadline: {
        earliest_submission_on: '2026-06-30',
        due_on: '2026-07-20',
        calendar_basis: 'calendar_days',
        ruleset_id: 'cz-health-insurance-notification-deadlines.v1',
        ruleset_hash: 'a'.repeat(64),
        source: '§ 25 odst. 3 zákona č. 592/1992 Sb.',
        source_status: 'statute_verified',
      },
      schema_validated: true,
      dispatch: {
        supported: false,
        reason_code: 'zp_portal_gateway_description_on_request',
        reason: 'Automatické portálové API není doložené.',
        channel: CHANNEL_205,
      },
    })
    m.enqueueIsds.mockResolvedValue({
      outbox_id: 91,
      created: true,
      recipient: { box_id: 'mk5ab8i', name: 'ČPZP (205)' },
      subject: 'PPPZ 2026-06 — zdravotní pojišťovna 205',
      attachment: {
        filename: 'mzdove-podani-57-11.xml',
        mime: 'application/xml',
        sha256: 'd'.repeat(64),
        bytes: 512,
        format: 'xml',
      },
      transport: { automatic: false, channel: 'mobile_key', reason: null },
      outbox_url: '/admin/databox?tab=outbox',
    })
    m.startMobileKeyOutbox.mockResolvedValue({
      flow_token: 'flow-1',
      state: 1,
      description: 'Čeká se na potvrzení.',
      expires_at: '2026-08-25T15:00:00Z',
    })
    m.mobileKeyOutboxConfirm.mockResolvedValue({
      state: 2,
      description: 'Potvrzeno.',
      result: { row: { id: 91 }, dispatched: true },
    })

    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()
    pick(wrapper, 'health-prepare-revision', 12)
    pick(wrapper, 'health-prepare-insurer', '205')
    await flushPromises()
    const prepareButton = wrapper.findAll('button')
      .find(button => button.text()
        .includes('payroll.health_notifications.prepare.action'))
    await prepareButton!.trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="health-prepare-isds"]').trigger('click')
    await flushPromises()
    await confirmProductionSend()

    // Nabídne rovnou všechny cesty odeslání z aplikace, ne jen odkaz do fronty;
    // Mobilní klíč je předvybraný s otevřeným formulářem.
    const methods = wrapper.get('[data-test="health-prepare-isds-result"] [data-test="isds-send-methods"]')
    for (const method of ['mobile_key', 'password', 'sms']) {
      expect(methods.find(`[data-test="isds-send-method-${method}"]`).exists()).toBe(true)
    }
    const form = wrapper.get('[data-test="mobile-key-send-form"]')
    await form.find('input[type="text"]').setValue('jan.novak')
    await form.find('input[type="password"]').setValue('kod123')
    await wrapper.get('[data-test="mobile-key-send-request"]').trigger('click')
    await flushPromises()

    expect(m.startMobileKeyOutbox).toHaveBeenCalledWith(91, 'production', 'jan.novak', 'kod123', false)
    expect(wrapper.text()).toContain('databox.outbox.mobileKey.sent')
  })

  it('po zařazení PPZ zahájí dostupnou bránu a přesměruje až po potvrzení', async () => {
    const assign = vi.fn()
    Object.defineProperty(window, 'location', {
      configurable: true,
      value: { assign },
    })
    m.prepare.mockResolvedValue({
      submission_id: 57,
      obligation_id: 7,
      artifact_id: 11,
      status: 'ready',
      row_version: 4,
      insurer_code: '205',
      period: '2026-06',
      agenda_code: 'PPZ_2026',
      supplier_id: 1,
      environment: 'production',
      revision_id: 12,
      artifact_sha256: 'd'.repeat(64),
      created: true,
      deadline: {
        earliest_submission_on: '2026-06-30',
        due_on: '2026-07-20',
        calendar_basis: 'calendar_days',
        ruleset_id: 'cz-health-insurance-notification-deadlines.v1',
        ruleset_hash: 'a'.repeat(64),
        source: '§ 25 odst. 3 zákona č. 592/1992 Sb.',
        source_status: 'statute_verified',
      },
      schema_validated: true,
      dispatch: {
        supported: false,
        reason_code: 'zp_portal_gateway_description_on_request',
        reason: 'Automatické portálové API není doložené.',
        channel: CHANNEL_205,
      },
    })
    m.enqueueIsds.mockResolvedValue({
      outbox_id: 91,
      created: true,
      recipient: { box_id: 'mk5ab8i', name: 'ČPZP (205)' },
      subject: 'PPPZ 2026-06 — zdravotní pojišťovna 205',
      attachment: {
        filename: 'mzdove-podani-57-11.xml',
        mime: 'application/xml',
        sha256: 'd'.repeat(64),
        bytes: 512,
        format: 'xml',
      },
      transport: { automatic: true, channel: 'gateway', reason: null },
      outbox_url: '/admin/databox?tab=outbox',
    })

    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()
    pick(wrapper, 'health-prepare-revision', 12)
    pick(wrapper, 'health-prepare-insurer', '205')
    await flushPromises()
    const prepareButton = wrapper.findAll('button').find(button =>
      button.text().includes('payroll.health_notifications.prepare.action'),
    )
    await prepareButton!.trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="health-prepare-isds"]').trigger('click')
    await flushPromises()
    await confirmProductionSend()

    expect(m.gatewayStart).toHaveBeenCalledWith(91)
    expect(assign).not.toHaveBeenCalled()
    expect(wrapper.get('[data-test="health-prepare-isds-gateway"]').text())
      .toContain('Přihlaste se metodou, kterou nabízí ISDS.')
    await wrapper.get('[data-test="health-prepare-isds-continue"]').trigger('click')
    expect(assign).toHaveBeenCalledWith('https://www.datovka.gov.cz/as/login')
  })

  it('pro ZP Škoda stáhne a připraví do ISDS vytěžitelné PDF', async () => {
    m.prepare.mockResolvedValue({
      submission_id: 58,
      obligation_id: 7,
      part_id: 8,
      artifact_id: 12,
      pdf_artifact_id: 13,
      status: 'ready',
      row_version: 5,
      insurer_code: '209',
      period: '2026-06',
      agenda_code: 'PPZ_2026',
      supplier_id: 1,
      environment: 'production',
      revision_id: 12,
      artifact_sha256: 'e'.repeat(64),
      pdf_artifact_sha256: 'f'.repeat(64),
      created: true,
      deadline: {
        earliest_submission_on: '2026-06-30',
        due_on: '2026-07-20',
        calendar_basis: 'calendar_days',
        ruleset_id: 'cz-health-insurance-notification-deadlines.v1',
        ruleset_hash: 'a'.repeat(64),
        source: '§ 25 odst. 3 zákona č. 592/1992 Sb.',
        source_status: 'statute_verified',
      },
      schema_validated: true,
      dispatch: {
        supported: false,
        reason_code: 'zp_shared_data_message_acceptance_unconfirmed',
        reason: 'Automatické portálové API není doložené.',
        channel: CHANNEL_209,
      },
    })
    m.submissionDetail.mockResolvedValue({
      submission: { id: 58 },
      parts: [],
      artifacts: [
        { id: 12, mime_type: 'application/xml', byte_size: 512 },
        { id: 13, mime_type: 'application/pdf', byte_size: 1024 },
      ],
      issues: [],
      receipts: [],
    })

    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()
    pick(wrapper, 'health-prepare-revision', 12)
    pick(wrapper, 'health-prepare-insurer', '209')
    await flushPromises()

    const prepareButton = wrapper.findAll('button')
      .find(button => button.text()
        .includes('payroll.health_notifications.prepare.action'))
    await prepareButton!.trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="health-prepare-download-pdf"]').trigger('click')
    await flushPromises()

    expect(m.downloadSubmissionArtifact).toHaveBeenCalledWith(
      58,
      expect.objectContaining({ id: 13, mime_type: 'application/pdf' }),
    )
    expect(wrapper.get('[data-test="health-prepare-isds"]')
      .attributes('disabled')).toBeUndefined()
  })

  it('konkrétní důvod selhání sestavení se propíše na obrazovku', async () => {
    m.prepare.mockRejectedValue({
      response: {
        data: {
          error: {
            message: 'Součet pojistného obsahuje haléře, ale datová věta má celé koruny.',
          },
        },
      },
    })

    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()
    pick(wrapper, 'health-prepare-revision', 12)
    pick(wrapper, 'health-prepare-insurer', '111')
    await flushPromises()

    const prepareButton = wrapper.findAll('button')
      .find(button => button.text()
        .includes('payroll.health_notifications.prepare.action'))
    await prepareButton!.trigger('click')
    await flushPromises()

    const box = wrapper.find('[data-test="health-prepare-error"]')
    expect(box.exists()).toBe(true)
    expect(box.text()).toContain('haléře')
    expect(box.text()).not.toContain('payroll.health_notifications.prepare.failed')
  })

  /**
   * HOZ se sestavuje za období (z filtru nahoře) a pojišťovnu — na rozdíl od
   * PPZ nemá revizi. Stažení jde přímo přes `downloadBulkNotification`, ne
   * přes `submissionDetail` + `download-grant` jako u PPZ.
   */
  it('sestaví HOZ za období a pojišťovnu a nabídne stažení i u blokující výhrady', async () => {
    m.prepareBulk.mockResolvedValue({
      submission_id: 61,
      obligation_id: 9,
      part_id: 3,
      artifact_id: 14,
      status: 'draft',
      row_version: 2,
      insurer_code: '111',
      period: payrollWorkingPeriod(),
      agenda_code: 'HOZ_2026',
      supplier_id: 1,
      environment: 'production',
      artifact_sha256: 'a1'.repeat(32),
      changes_count: 3,
      created: true,
      deadline: {
        earliest_submission_on: '2026-06-03',
        due_on: '2026-06-11',
        calendar_basis: 'calendar_days',
        ruleset_id: 'cz-health-insurance-notification-deadlines.v1',
        ruleset_hash: 'a'.repeat(64),
        source: '§ 10 zákona č. 48/1997 Sb.',
        source_status: 'statute_verified',
      },
      schema_validated: false,
    })

    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()
    pick(wrapper, 'health-prepare-bulk-insurer', '111')
    await flushPromises()
    await wrapper.get('[data-test="health-hoz-duty"]').setValue(true)

    await wrapper.get('[data-test="health-prepare-bulk-action"]').trigger('click')
    await flushPromises()

    expect(m.prepareBulk).toHaveBeenCalledWith(payrollWorkingPeriod(), '111', 'production', false, [dutyItem().id], false)

    const result = wrapper.find('[data-test="health-prepare-bulk-result"]')
    expect(result.exists()).toBe(true)
    expect(result.text()).toContain('payroll.health_notifications.prepare_bulk.blocked')

    const artifact = { id: 14, mime_type: 'application/xml' }
    m.submissionDetail.mockResolvedValue({ artifacts: [artifact] })
    const download = wrapper.get('[data-test="health-prepare-bulk-download"]')
    await download.trigger('click')
    await flushPromises()

    expect(m.downloadSubmissionArtifact).toHaveBeenCalledWith(61, artifact)
    expect(m.downloadBulk).not.toHaveBeenCalled()
  })

  it('u platného HOZ ohlásí platnost a počet vět', async () => {
    m.prepareBulk.mockResolvedValue({
      submission_id: 62,
      obligation_id: 9,
      part_id: 3,
      artifact_id: 15,
      status: 'ready',
      row_version: 3,
      insurer_code: '205',
      period: payrollWorkingPeriod(),
      agenda_code: 'HOZ_2026',
      supplier_id: 1,
      environment: 'production',
      artifact_sha256: 'b2'.repeat(32),
      changes_count: 5,
      created: true,
      deadline: {
        earliest_submission_on: '2026-06-03',
        due_on: '2026-06-11',
        calendar_basis: 'calendar_days',
        ruleset_id: 'cz-health-insurance-notification-deadlines.v1',
        ruleset_hash: 'a'.repeat(64),
        source: '§ 10 zákona č. 48/1997 Sb.',
        source_status: 'statute_verified',
      },
      schema_validated: true,
    })

    m.duties.mockResolvedValue(dutyPage({ items: [dutyItem({ insurer_code: '205' })] }))
    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()
    pick(wrapper, 'health-prepare-bulk-insurer', '205')
    await flushPromises()
    await wrapper.get('[data-test="health-hoz-duty"]').setValue(true)
    await wrapper.get('[data-test="health-prepare-bulk-action"]').trigger('click')
    await flushPromises()

    const result = wrapper.get('[data-test="health-prepare-bulk-result"]')
    expect(result.text()).toContain('payroll.health_notifications.prepare_bulk.valid')
    expect(result.text()).toContain('5')
  })

  /**
   * Jádro rozšíření zadání: HOZ dřív šlo jen stáhnout, teď se dá u doložené
   * pojišťovny zařadit do ISDS stejnou cestou jako PPZ.
   */
  it('u platného HOZ nabídne zařazení do ISDS, ne jen stažení', async () => {
    m.prepareBulk.mockResolvedValue({
      submission_id: 62,
      obligation_id: 9,
      part_id: 3,
      artifact_id: 15,
      pdf_artifact_id: 16,
      status: 'ready',
      row_version: 3,
      insurer_code: '205',
      period: payrollWorkingPeriod(),
      agenda_code: 'HOZ_2026',
      supplier_id: 1,
      environment: 'production',
      artifact_sha256: 'b2'.repeat(32),
      pdf_artifact_sha256: 'c3'.repeat(32),
      changes_count: 5,
      created: true,
      deadline: {
        earliest_submission_on: '2026-06-03',
        due_on: '2026-06-11',
        calendar_basis: 'calendar_days',
        ruleset_id: 'cz-health-insurance-notification-deadlines.v1',
        ruleset_hash: 'a'.repeat(64),
        source: '§ 10 zákona č. 48/1997 Sb.',
        source_status: 'statute_verified',
      },
      schema_validated: true,
      dispatch: {
        supported: false,
        reason_code: 'zp_portal_gateway_description_on_request',
        reason: 'Automatické portálové API není doložené.',
        channel: CHANNEL_205,
      },
    })
    m.enqueueBulkIsds.mockResolvedValue({
      outbox_id: 92,
      created: true,
      recipient: { box_id: 'mk5ab8i', name: 'ČPZP (205)' },
      subject: 'HOZ 2026-06 — zdravotní pojišťovna 205',
      attachment: {
        filename: 'hoz-62-15.xml',
        mime: 'application/xml',
        sha256: 'b2'.repeat(32),
        bytes: 900,
        format: 'xml',
      },
      transport: { automatic: false, channel: 'manual_upload', reason: 'isds_transport_unavailable' },
      outbox_url: '/admin/databox?tab=outbox',
    })

    m.duties.mockResolvedValue(dutyPage({ items: [dutyItem({ insurer_code: '205' })] }))
    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()
    pick(wrapper, 'health-prepare-bulk-insurer', '205')
    await flushPromises()
    await wrapper.get('[data-test="health-hoz-duty"]').setValue(true)
    await wrapper.get('[data-test="health-prepare-bulk-action"]').trigger('click')
    await flushPromises()

    const isdsButton = wrapper.get('[data-test="health-prepare-bulk-isds"]')
    expect(isdsButton.attributes('disabled')).toBeUndefined()
    await isdsButton.trigger('click')
    await flushPromises()
    expect(m.enqueueBulkIsds).not.toHaveBeenCalled()
    await confirmProductionSend()

    expect(m.enqueueBulkIsds).toHaveBeenCalledWith(62, '205', { supplier_id: 1, environment: 'production', agenda_code: 'HOZ_2026', period: payrollWorkingPeriod() })
    const result = wrapper.get('[data-test="health-prepare-bulk-isds-result"]')
    expect(result.text()).toContain('payroll.health_notifications.prepare.isds_ready')
    expect(result.text()).toContain('mk5ab8i')
  })

  it('při chybějícím účtu HOZ vede do nastavení účtů institucí', async () => {
    m.prepareBulk.mockRejectedValueOnce({
      response: { data: { error: { code: 'zp_payer_account_missing', message: 'Chybí účet.' } } },
    })
    const wrapper = mount(PayrollHealthNotificationPanel, {
      global: { stubs: { RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' } } },
    })
    await flushPromises()
    pick(wrapper, 'health-prepare-bulk-insurer', '111')
    await flushPromises()
    await wrapper.get('[data-test="health-hoz-duty"]').setValue(true)
    await wrapper.get('[data-test="health-prepare-bulk-action"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="health-prepare-bulk-error"] a').attributes('href')).toBe('/payroll/settings?tab=institutions')
  })

  it('konkrétní důvod selhání sestavení HOZ se propíše na obrazovku', async () => {
    m.prepareBulk.mockRejectedValue({
      response: {
        data: {
          error: {
            message: 'Zaměstnanec (id 4) nemá evidované rodné číslo ani EČP.',
          },
        },
      },
    })

    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()
    pick(wrapper, 'health-prepare-bulk-insurer', '111')
    await flushPromises()
    await wrapper.get('[data-test="health-hoz-duty"]').setValue(true)
    await wrapper.get('[data-test="health-prepare-bulk-action"]').trigger('click')
    await flushPromises()

    const box = wrapper.find('[data-test="health-prepare-bulk-error"]')
    expect(box.exists()).toBe(true)
    expect(box.text()).toContain('rodné číslo ani EČP')
    expect(box.text()).not.toContain('payroll.health_notifications.prepare_bulk.failed')
  })

  it('po odeslaném HOZ s jiným číslem pojištěnce nabídne opravné HOZ (X + P)', async () => {
    m.prepareBulk.mockRejectedValueOnce({
      response: {
        data: {
          error: {
            code: 'zp_bulk_notification_correction_x_available',
            message: 'Pojišťovna už dostala hromadné oznámení s jiným číslem pojištěnce.',
          },
        },
      },
    })

    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()
    pick(wrapper, 'health-prepare-bulk-insurer', '111')
    await flushPromises()
    await wrapper.get('[data-test="health-hoz-duty"]').setValue(true)
    expect(wrapper.find('[data-test="health-prepare-bulk-correction"]').exists()).toBe(false)
    await wrapper.get('[data-test="health-prepare-bulk-action"]').trigger('click')
    await flushPromises()

    const correction = wrapper.get('[data-test="health-prepare-bulk-correction"]')
    await correction.trigger('click')
    await flushPromises()
    expect(m.prepareBulk).toHaveBeenLastCalledWith(payrollWorkingPeriod(), '111', 'production', true, [dutyItem().id], false)
  })

  it('nabídne výslovné potvrzení nejednoznačné adresy před sestavením', async () => {
    m.prepareBulk.mockRejectedValueOnce({
      response: { data: { error: {
        code: 'zp_bulk_notification_address_review_required',
        message: 'Číslo domu nelze bezpečně oddělit u těchto osob: Jana Nováková.',
      } } },
    })
    const wrapper = mount(PayrollHealthNotificationPanel)
    await flushPromises()
    pick(wrapper, 'health-prepare-bulk-insurer', '111')
    await flushPromises()
    await wrapper.get('[data-test="health-hoz-duty"]').setValue(true)
    await wrapper.get('[data-test="health-prepare-bulk-action"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-test="health-prepare-bulk-error"]').text()).toContain('Jana Nováková')
    await wrapper.get('[data-test="health-prepare-bulk-confirm-address"]').trigger('click')
    await flushPromises()
    expect(m.prepareBulk).toHaveBeenLastCalledWith(payrollWorkingPeriod(), '111', 'production', false, [dutyItem().id], true)
  })
})

describe('PayrollHealthNotificationPanel — oznámení přímo z karty zaměstnance', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    setup()
    m.prepareBulk.mockResolvedValue({
      submission_id: 61,
      obligation_id: 9,
      part_id: 3,
      artifact_id: 14,
      status: 'draft',
      row_version: 2,
      insurer_code: '111',
      period: '2026-10',
      agenda_code: 'HOZ_2026',
      supplier_id: 1,
      environment: 'production',
      artifact_sha256: 'a1'.repeat(32),
      changes_count: 1,
      created: true,
      deadline: { earliest_submission_on: '2026-10-01', due_on: '2026-10-09', calendar_basis: 'calendar_days', ruleset_id: 'cz-health-insurance-notification-deadlines.v1', ruleset_hash: 'a'.repeat(64), source: 'synthetic', source_status: 'statute_verified' },
      schema_validated: false,
    })
  })

  function mountWithQuery(query: Record<string, string>) {
    return mount(PayrollHealthNotificationPanel, {
      global: { provide: { [routeLocationKey as symbol]: { query } } },
    })
  }

  it('z karty vztahu předvybere jeho přihlášku a čeká na potvrzení výběru', async () => {
    const wrapper = mountWithQuery({ period: '2026-10', insurer: '111', hoz: '1', employment: '9', kind: 'employment_start' })
    await flushPromises()

    expect(m.registerPeriod).not.toHaveBeenCalled()
    expect(m.prepareBulk).not.toHaveBeenCalled()
    expect(m.duties).toHaveBeenLastCalledWith('2026-10', expect.objectContaining({ insurer_code: '111', employment_id: 9, kind: 'employment_start' }))
    expect((wrapper.get('[data-test="health-hoz-duty"]').element as HTMLInputElement).checked).toBe(true)
    await wrapper.get('[data-test="health-prepare-bulk-action"]').trigger('click')
    await flushPromises()
    expect(m.prepareBulk).toHaveBeenCalledWith('2026-10', '111', 'production', false, [dutyItem().id], false)
  })

  it('pošle jen vybranou odhlášku a v testovacím prostředí', async () => {
    const departure = dutyItem({ id: 'payroll_health_notification:10:employment_end:2026-06-30', change_code: { documented: true, code: 'O' } })
    m.duties.mockResolvedValue(dutyPage({ items: [dutyItem(), departure] }))
    const wrapper = mount(PayrollHealthNotificationPanel, {
      props: { environment: 'test' },
      global: { provide: { [routeLocationKey as symbol]: { query: { period: '2026-10', insurer: '111' } } } },
    })
    await flushPromises()
    const submit = wrapper.get('[data-test="health-prepare-bulk-action"]')
    expect(submit.attributes()).toHaveProperty('disabled')
    await wrapper.get('[data-test="health-hoz-select-deregistration"]').trigger('click')
    await flushPromises()
    await submit.trigger('click')
    await flushPromises()

    expect(m.prepareBulk).toHaveBeenCalledWith('2026-10', '111', 'test', false, [departure.id], false)
  })

  it('bez hoz=1 pojišťovnu jen předvybere a nic nesestavuje', async () => {
    mountWithQuery({ period: '2026-10', insurer: '111' })
    await flushPromises()

    expect(m.registerPeriod).not.toHaveBeenCalled()
    expect(m.prepareBulk).not.toHaveBeenCalled()
    expect(m.duties).toHaveBeenLastCalledWith('2026-10', expect.objectContaining({ insurer_code: '111' }))
  })
})
