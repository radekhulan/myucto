import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const m = vi.hoisted(() => ({
  submissionOverview: vi.fn(),
  runs: vi.fn(),
  jmhzPvpojOffices: vi.fn(),
  jmhzPvpojPreview: vi.fn(),
  healthPaymentOverviews: vi.fn(),
  submissionDetail: vi.fn(),
  downloadSubmissionArtifact: vi.fn(),
  settleSubmission: vi.fn(),
  prepareHealthOverview: vi.fn(),
  enqueueHealthIsds: vi.fn(),
  gatewayStartPayroll: vi.fn(),
  mobileKeyProfile: vi.fn(),
  startMobileKeyOutbox: vi.fn(),
  mobileKeyOutboxConfirm: vi.fn(),
  startMobileKeyOutboxBatch: vi.fn(),
  mobileKeyOutboxConfirmBatch: vi.fn(),
}))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 1 }) }))
vi.mock('@/api/isdsAccess', () => ({ isdsAccessApi: { choices: vi.fn().mockResolvedValue([]) } }))

vi.mock('@/api/payrollHealthNotifications', () => ({
  payrollHealthNotificationApi: {
    preparePaymentOverview: m.prepareHealthOverview,
    enqueuePaymentOverviewIsds: m.enqueueHealthIsds,
  },
}))
vi.mock('@/api/dataBox', () => ({
  dataBoxApi: {
    gatewayStartPayroll: m.gatewayStartPayroll,
    mobileKeyProfile: m.mobileKeyProfile,
    startMobileKeyOutbox: m.startMobileKeyOutbox,
    mobileKeyOutboxConfirm: m.mobileKeyOutboxConfirm,
    startMobileKeyOutboxBatch: m.startMobileKeyOutboxBatch,
    mobileKeyOutboxConfirmBatch: m.mobileKeyOutboxConfirmBatch,
  },
}))

vi.mock('@/api/payroll', () => ({
  payrollApi: {
    submissionOverview: m.submissionOverview,
    runs: m.runs,
    jmhzPvpojOffices: m.jmhzPvpojOffices,
    jmhzPvpojPreview: m.jmhzPvpojPreview,
    healthPaymentOverviews: m.healthPaymentOverviews,
    submissionDetail: m.submissionDetail,
    downloadSubmissionArtifact: m.downloadSubmissionArtifact,
    settleSubmission: m.settleSubmission,
  },
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ canWrite: () => true }),
}))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn() }),
}))
// `useFormat` (sdílené formátování) táhne @/i18n, které volá skutečné
// `createI18n` — továrna proto musí původní modul rozprostřít, ne nahradit.
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({
    t: (key: string) => key,
    te: () => true,
    locale: { value: 'cs' },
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

import PayrollSubmissionOverviewPanel from '@/pages/payroll/PayrollSubmissionOverviewPanel.vue'

/**
 * Regrese: období se odvozovalo přes `new Date().toISOString().slice(0, 7)`.
 * `toISOString()` je UTC, takže v pásmu s kladným posunem (CET/CEST) vracelo
 * mezi půlnocí a ránem prvního dne v měsíci ještě měsíc PŘEDCHOZÍ — účetní
 * ráno prvního otevřela podání a viděla období, které už uzavřela.
 */
describe('PayrollSubmissionOverviewPanel — odvození období', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.submissionOverview.mockResolvedValue({
      items: [],
      total: 0,
      deadline_summary: {
        not_open: 0,
        open: 0,
        due_soon: 0,
        due_today: 0,
        overdue: 0,
        awaiting_result: 0,
        fulfilled: 0,
        action_required: 0,
        cancelled: 0,
      },
    })
    m.runs.mockResolvedValue([])
    m.jmhzPvpojOffices.mockResolvedValue([])
    m.mobileKeyProfile.mockResolvedValue({ saved: false, username: null, environment: 'production' })
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('vrátí ve 00:30 prvního dne v měsíci zpracovávaný měsíc podle místního času', async () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date(2026, 7, 1, 0, 30))

    const wrapper = mount(PayrollSubmissionOverviewPanel, {
      props: { mode: 'jmhz' },
      // Podřízené panely mají vlastní testy; tady jen zavazí.
      global: { stubs: { PayrollJmhzOrdinaryEvidencePanel: true, PayrollJmhzXmlDryRunPanel: true, PayrollJmhzDispatchPanel: true } },
    })
    await flushPromises()

    const period = wrapper.get('[data-test="submission-overview-period"]')
      .element as HTMLInputElement
    // Zpracovává se předchozí měsíc; hlídá se, že se počítá z MÍSTNÍHO data.
    // V UTC je v tu chvíli ještě 31. 7., což by posunulo období o měsíc zpět.
    expect(period.value).toBe('2026-07')
    expect(period.value).not.toBe('2026-06')
  })

  it('drží místní datum i o půlnoci na Nový rok', async () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date(2027, 0, 1, 0, 5))

    const wrapper = mount(PayrollSubmissionOverviewPanel, {
      props: { mode: 'jmhz' },
      // Podřízené panely mají vlastní testy; tady jen zavazí.
      global: { stubs: { PayrollJmhzOrdinaryEvidencePanel: true, PayrollJmhzXmlDryRunPanel: true, PayrollJmhzDispatchPanel: true } },
    })
    await flushPromises()

    const period = wrapper.get('[data-test="submission-overview-period"]')
      .element as HTMLInputElement
    expect(period.value).toBe('2026-12')
  })

  it.each([
    ['dnešní příprava', undefined, 'text_pdf', [81]],
    ['odeslaný přehled po změně formátu', 'text_pdf', 'xml', [81]],
    ['PDF i XML v jedné zprávě', 'text_pdf_and_xml', 'text_pdf', [81, 80]],
  ])('pro VZP připraví a stáhne úřední přílohy místo interního JSON (%s)', async (_label, attachmentFormat, currentFormat, expected) => {
    m.runs.mockResolvedValue([{
      revision_status: 'approved',
      revision_id: 12,
    }])
    m.healthPaymentOverviews.mockResolvedValue({
      items: [{
        schema_reference: 'payroll-health-payment-overview.v1',
        document_kind: 'internal_health_payment_overview',
        official_submission: { supported: false, reason_code: 'internal' },
        supplier_id: 1,
        run_id: 1,
        revision_id: 12,
        revision_no: 3,
        period: '2026-08',
        currency_code: 'CZK',
        insurer: { code: '111' },
        source: { statutory_result_id: 1, statutory_result_hash: 'a', ruleset_id: 'r', ruleset_hash: 'h' },
        totals: {
          person_count: 2,
          assessment_base_minor_units: 5700000,
          employee_contribution_minor_units: 256500,
          employer_contribution_minor_units: 756000,
          total_contribution_minor_units: 1012500,
        },
        people: [],
        sha256: 'old-json',
        filename: 'internal.json',
      }],
    })
    m.prepareHealthOverview.mockResolvedValue({
      attachment_format: attachmentFormat,
      submission_id: 57,
      obligation_id: 70,
      artifact_id: 80,
      pdf_artifact_id: 81,
      status: 'ready',
      row_version: 4,
      insurer_code: '111',
      period: '2026-08',
      agenda_code: 'PPZ_2026',
      supplier_id: 1,
      environment: 'production',
      revision_id: 12,
      artifact_sha256: 'xml',
      pdf_artifact_sha256: 'pdf',
      created: true,
      deadline: {},
      schema_validated: true,
      dispatch: {
        supported: false,
        reason_code: 'zp_portal_dispatch_unavailable',
        reason: 'Ruční potvrzení.',
        channel: { insurer_code: '111', isds_attachment_format: currentFormat },
      },
    })
    const pdfArtifact = { id: 81, mime_type: 'application/pdf' }
    const xmlArtifact = { id: 80, mime_type: 'application/xml' }
    m.submissionDetail.mockResolvedValue({ submission: { id: 57 }, artifacts: [xmlArtifact, pdfArtifact] })

    const wrapper = mount(PayrollSubmissionOverviewPanel, { props: { mode: 'health' } })
    await flushPromises()
    await wrapper.get('[data-test="health-overview-download"]').trigger('click')
    await flushPromises()

    expect(m.prepareHealthOverview).toHaveBeenCalledWith(12, '111', 'production')
    expect(m.downloadSubmissionArtifact.mock.calls.map(([submission, artifact]) => [submission, artifact.id]))
      .toEqual(expected.map(id => [57, id]))
  })

  /*
   * Chybějící číslo plátce / platební účet pojišťovny: hláška říkala jen
   * „Založte ho v Mzdy, Nastavení zaměstnavatele…“. Pod ní musí být proklik
   * přímo do záložky Platební účty institucí.
   */
  it('chyba přípravy přehledu ZP nese proklik na platební účty institucí', async () => {
    m.runs.mockResolvedValue([{ revision_status: 'approved', revision_id: 12 }])
    m.healthPaymentOverviews.mockResolvedValue({
      items: [{
        schema_reference: 'payroll-health-payment-overview.v1',
        document_kind: 'internal_health_payment_overview',
        official_submission: { supported: false, reason_code: 'internal' },
        supplier_id: 1,
        run_id: 1,
        revision_id: 12,
        revision_no: 1,
        period: '2026-03',
        currency_code: 'CZK',
        insurer: { code: '207' },
        source: { statutory_result_id: 1, statutory_result_hash: 'a', ruleset_id: 'r', ruleset_hash: 'h' },
        totals: {
          person_count: 1,
          assessment_base_minor_units: 3000000,
          employee_contribution_minor_units: 135000,
          employer_contribution_minor_units: 270000,
          total_contribution_minor_units: 405000,
        },
        people: [],
        sha256: 'x',
        filename: 'internal.json',
      }],
    })
    m.prepareHealthOverview.mockRejectedValue(Object.assign(new Error('fail'), {
      response: { data: { error: { code: 'zp_payer_account_missing', message: 'Firma nemá platební účet pojišťovny.' } } },
    }))

    const wrapper = mount(PayrollSubmissionOverviewPanel, {
      props: { mode: 'health' },
      global: { stubs: { RouterLink: { props: ['to'], template: '<a :data-to="to"><slot /></a>' } } },
    })
    await flushPromises()
    await wrapper.get('[data-test="health-overview-download"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-test="health-overview-error"]').text()).toContain('platební účet')
    expect(wrapper.get('[data-test="health-overview-error-remediation"]').attributes('data-to'))
      .toBe('/payroll/settings?tab=institutions')
  })

  /**
   * Kanál `mobile_key` musí nabídnout tlačítko rovnou na kartě — ne jen
   * přesměrovat do odchozí fronty, kde by účetní musela hledat, co dál.
   */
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

  it('u kanálu mobile_key nabídne odeslání rovnou na kartě přehledu', async () => {
    m.runs.mockResolvedValue([{ revision_status: 'approved', revision_id: 12 }])
    m.healthPaymentOverviews.mockResolvedValue({
      items: [{
        schema_reference: 'payroll-health-payment-overview.v1',
        document_kind: 'internal_health_payment_overview',
        official_submission: { supported: false, reason_code: 'internal' },
        supplier_id: 1,
        run_id: 1,
        revision_id: 12,
        revision_no: 3,
        period: '2026-08',
        currency_code: 'CZK',
        insurer: { code: '205' },
        source: { statutory_result_id: 1, statutory_result_hash: 'a', ruleset_id: 'r', ruleset_hash: 'h' },
        totals: {
          person_count: 2,
          assessment_base_minor_units: 5700000,
          employee_contribution_minor_units: 256500,
          employer_contribution_minor_units: 756000,
          total_contribution_minor_units: 1012500,
        },
        people: [],
        sha256: 'xml-sha',
        filename: 'ppz.xml',
      }],
    })
    m.prepareHealthOverview.mockResolvedValue({
      submission_id: 57,
      obligation_id: 70,
      artifact_id: 80,
      status: 'ready',
      row_version: 4,
      insurer_code: '205',
      period: '2026-08',
      agenda_code: 'PPZ_2026',
      supplier_id: 1,
      environment: 'production',
      revision_id: 12,
      artifact_sha256: 'xml',
      created: true,
      deadline: {},
      schema_validated: true,
      dispatch: {
        supported: false,
        reason_code: 'zp_portal_gateway_description_on_request',
        reason: 'Ruční potvrzení.',
        channel: { insurer_code: '205', isds_attachment_format: 'xml' },
      },
    })
    m.enqueueHealthIsds.mockResolvedValue({
      outbox_id: 91,
      created: true,
      recipient: { box_id: 'mk5ab8i', name: 'ČPZP (205)' },
      subject: 'PPPZ 2026-08 — zdravotní pojišťovna 205',
      attachment: { filename: 'ppz.xml', mime: 'application/xml', sha256: 'xml', bytes: 500, format: 'xml' },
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

    const wrapper = mount(PayrollSubmissionOverviewPanel, { props: { mode: 'health' } })
    await flushPromises()
    await wrapper.get('[data-test="health-overview-send-isds"]').trigger('click')
    await flushPromises()
    await confirmProductionSend()

    // Cesty odeslání se nabídnou přímo na kartě, žádné přesměrování;
    // Mobilní klíč je předvybraný s otevřeným formulářem.
    expect(wrapper.find('[data-test="health-overview-send-isds"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="isds-send-method-sms"]').exists()).toBe(true)
    const form = wrapper.get('[data-test="mobile-key-send-form"]')
    await form.find('input[type="text"]').setValue('jan.novak')
    await form.find('input[type="password"]').setValue('kod123')
    await wrapper.get('[data-test="mobile-key-send-request"]').trigger('click')
    await flushPromises()

    expect(m.startMobileKeyOutbox).toHaveBeenCalledWith(91, 'production', 'jan.novak', 'kod123', false)
    expect(wrapper.get('[data-test="health-overview-mobile-key-sent"]').text())
      .toContain('databox.outbox.mobileKey.sent')
  })

  /**
   * Podaná pojišťovna už nenabízí „Podat datovkou" (druhé podání = duplicita)
   * a nezaplacené pojistné před splatností jen čeká, nesvítí jako chyba.
   */
  it('seznam podání pojišťovnám je sbalený, u ostatních agend zůstává otevřený', async () => {
    const health = mount(PayrollSubmissionOverviewPanel, { props: { mode: 'health' } })
    await flushPromises()
    const list = health.get('[data-test="submission-list"]')
    expect(list.element.tagName).toBe('DETAILS')
    expect(list.attributes('open')).toBeUndefined()
    expect(list.find('[data-test="submission-summary-total"]').exists()).toBe(true)
    health.unmount()

    const other = mount(PayrollSubmissionOverviewPanel, { props: { mode: 'other' } })
    await flushPromises()
    expect(other.get('[data-test="submission-list"]').element.tagName).toBe('DIV')
    expect(other.find('[data-test="submission-list-toggle"]').exists()).toBe(false)
    other.unmount()
  })

  it('u podané pojišťovny ukáže Podáno a stav úhrady podle splatnosti', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    vi.setSystemTime(new Date(2026, 9, 1, 9, 0, 0))
    m.runs.mockResolvedValue([{ revision_status: 'approved', revision_id: 12 }])
    m.submissionOverview.mockResolvedValue({
      items: [{
        id: 5,
        environment: 'production',
        agenda_code: 'PPZ_2026',
        agenda_group: 'health',
        subject_type: 'payroll_run',
        subject_reference: 'payroll_run:1:111',
        subject_label: 'VZP (111)',
        period_start: '2026-09-01',
        period_end: '2026-09-30',
        obligation_kind: 'regular',
        preferred_channel: 'health_portal',
        status: 'fulfilled',
        row_version: 2,
        earliest_submission_on: '2026-10-01',
        due_on: '2026-10-20',
        calendar_basis: 'calendar_days',
        deadline: { phase: 'fulfilled', days_to_due: 19, is_overdue: false },
        settlement: null,
        latest_submission: { id: 9, status: 'submitted', submitted_at: '2026-09-15 10:00:00' },
      }],
      total: 1,
      deadline_summary: {
        not_open: 0, open: 0, due_soon: 0, due_today: 0, overdue: 0,
        awaiting_result: 0, fulfilled: 1, action_required: 0, cancelled: 0,
      },
    })
    m.healthPaymentOverviews.mockResolvedValue({
      items: [{
        run_id: 1,
        revision_id: 12,
        revision_no: 3,
        period: '2026-09',
        insurer: { code: '111' },
        totals: { person_count: 2, assessment_base_minor_units: 1, total_contribution_minor_units: 302400 },
        payment_reconciliation: {
          liability_ids: [1], expected_minor: 302400, liability_minor: 302400,
          liability_difference_minor: 0, bank_settled_minor: 0,
          outgoing_remaining_minor: 302400, incoming_remaining_minor: 0,
          bank_remaining_minor: 302400, state: 'open', closing_blocked: true,
          blockers: ['bank_unsettled'], due_on: '2026-10-20',
        },
      }],
    })

    const wrapper = mount(PayrollSubmissionOverviewPanel, { props: { mode: 'health' } })
    await flushPromises()

    expect(wrapper.find('[data-test="health-overview-send-isds"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="health-overview-filed"]').text()).toContain('health_filed_on')
    expect(wrapper.find('[data-test="health-overview-download"]').exists()).toBe(true)
    const payment = wrapper.get('[data-test="health-payment-status"]')
    expect(payment.text()).toContain('health_payment_awaiting')
    expect(payment.text()).not.toContain('health_payment_blocked')
  })

  /**
   * Jedno potvrzení v mobilu pro víc vybraných přehledů — bez toho by účetní
   * musela potvrzovat zvlášť pro každou pojišťovnu.
   */
  it.each([false, true])('hromadné odeslání PPZ s přepnutím období při potvrzení: %s', async (switchPeriod) => {
    m.runs.mockResolvedValue([{ revision_status: 'approved', revision_id: 12 }])
    const overviewFixture = (insurer: string) => ({
      schema_reference: 'payroll-health-payment-overview.v1',
      document_kind: 'internal_health_payment_overview',
      official_submission: { supported: false, reason_code: 'internal' },
      supplier_id: 1,
      run_id: 1,
      revision_id: 12,
      revision_no: 3,
      period: '2026-08',
      currency_code: 'CZK',
      insurer: { code: insurer },
      source: { statutory_result_id: 1, statutory_result_hash: 'a', ruleset_id: 'r', ruleset_hash: 'h' },
      totals: {
        person_count: 2,
        assessment_base_minor_units: 5700000,
        employee_contribution_minor_units: 256500,
        employer_contribution_minor_units: 756000,
        total_contribution_minor_units: 1012500,
      },
      people: [],
      sha256: `xml-sha-${insurer}`,
      filename: 'ppz.xml',
    })
    m.healthPaymentOverviews.mockResolvedValue({
      items: [overviewFixture('205'), overviewFixture('207')],
    })
    m.prepareHealthOverview.mockImplementation((_revisionId: number, insurerCode: string) => Promise.resolve({
      submission_id: insurerCode === '205' ? 57 : 58,
      obligation_id: 70,
      artifact_id: 80,
      status: 'ready',
      row_version: 4,
      insurer_code: insurerCode,
      period: '2026-08',
      agenda_code: 'PPZ_2026',
      supplier_id: 1,
      environment: 'production',
      revision_id: 12,
      artifact_sha256: 'xml',
      created: true,
      deadline: {},
      schema_validated: true,
      dispatch: {
        supported: false,
        reason_code: 'zp_portal_gateway_description_on_request',
        reason: 'Ruční potvrzení.',
        channel: { insurer_code: insurerCode, isds_attachment_format: 'xml' },
      },
    }))
    m.enqueueHealthIsds.mockImplementation((submissionId: number, insurerCode: string) => Promise.resolve({
      outbox_id: submissionId + 1000,
      created: true,
      recipient: { box_id: 'mk5ab8i', name: `Pojišťovna (${insurerCode})` },
      subject: `PPPZ 2026-08 — zdravotní pojišťovna ${insurerCode}`,
      attachment: { filename: 'ppz.xml', mime: 'application/xml', sha256: 'xml', bytes: 500, format: 'xml' },
      transport: { automatic: false, channel: 'mobile_key', reason: null },
      outbox_url: '/admin/databox?tab=outbox',
    }))
    m.startMobileKeyOutboxBatch.mockResolvedValue({
      flow_token: 'batch-flow-1',
      state: 1,
      description: 'Čeká se na potvrzení.',
      expires_at: '2026-08-25T15:00:00Z',
    })
    m.mobileKeyOutboxConfirmBatch.mockResolvedValue({
      state: 2,
      description: 'Potvrzeno.',
      results: [
        { id: 1057, dispatched: true, row: { id: 1057 }, error_code: null, error_message: null },
        { id: 1058, dispatched: true, row: { id: 1058 }, error_code: null, error_message: null },
      ],
    })

    const wrapper = mount(PayrollSubmissionOverviewPanel, { props: { mode: 'health' } })
    await flushPromises()

    const checkboxes = wrapper.findAll('[data-test="health-overview-select"]')
    expect(checkboxes).toHaveLength(2)
    await checkboxes[0]!.setValue(true)
    await checkboxes[1]!.setValue(true)
    expect(wrapper.get('[data-test="health-batch-toolbar"]').text())
      .toContain('payroll.submissions.overview.mobile_key_batch.selected')

    await wrapper.get('[data-test="health-batch-send"]').trigger('click')
    await flushPromises()
    expect(m.enqueueHealthIsds).not.toHaveBeenCalled()
    if (switchPeriod) {
      await wrapper.setProps({ period: '2026-09' })
      await flushPromises()
    }
    await confirmProductionSend()
    if (switchPeriod) {
      expect(m.prepareHealthOverview).not.toHaveBeenCalled()
      expect(m.enqueueHealthIsds).not.toHaveBeenCalled()
      return
    }

    expect(m.enqueueHealthIsds).toHaveBeenCalledTimes(2)
    expect(m.enqueueHealthIsds).toHaveBeenCalledWith(57, '205', { supplier_id: 1, environment: 'production', agenda_code: 'PPZ_2026', period: '2026-08', revision_id: 12 })
    expect(m.enqueueHealthIsds).toHaveBeenCalledWith(58, '207', { supplier_id: 1, environment: 'production', agenda_code: 'PPZ_2026', period: '2026-08', revision_id: 12 })
    // Dávka nabízí stejné způsoby jako jedna karta, ne jen Mobilní klíč.
    for (const method of ['mobile_key', 'password', 'sms', 'certificate']) {
      expect(wrapper.find(`[data-test="isds-batch-method-${method}"]`).exists()).toBe(true)
    }

    const batchButton = wrapper.get('[data-test="mobile-key-batch-send-action"]')
    await batchButton.trigger('click')
    await flushPromises()
    const form = wrapper.get('[data-test="mobile-key-batch-send-form"]')
    await form.find('input[type="text"]').setValue('jan.novak')
    await form.find('input[type="password"]').setValue('kod123')
    await wrapper.get('[data-test="mobile-key-batch-send-request"]').trigger('click')
    await flushPromises()

    expect(m.mobileKeyOutboxConfirmBatch).toHaveBeenCalledWith([1057, 1058], 'batch-flow-1', 'production')
    expect(wrapper.get('[data-test="health-batch-sent-result"]').text())
      .toContain('payroll.submissions.overview.mobile_key_batch.sent_summary')
  })

  it.each([false, true])('ukáže detail po otevření odkazem (%s) i tlačítkem a oddělí technický kód', async (fromLink) => {
    m.submissionOverview.mockResolvedValue({
      items: [{
        id: 7,
        environment: 'test',
        agenda_code: 'SYNTH',
        agenda_group: 'other',
        subject_type: 'employer',
        subject_reference: 'Syntetický zaměstnavatel',
        period_start: '2026-08-01',
        period_end: '2026-08-31',
        obligation_kind: 'monthly',
        preferred_channel: 'isds',
        status: 'manual_review',
        row_version: 1,
        earliest_submission_on: '2026-08-01',
        due_on: '2026-09-20',
        calendar_basis: 'calendar_days',
        deadline: {
          phase: 'action_required',
          days_to_due: 25,
          is_action_required: true,
          is_overdue: false,
        },
        latest_submission: {
          id: 56,
          status: 'correction_required',
          submission_kind: 'correction',
          channel: 'isds',
          submitted_at: null,
          decided_at: null,
        },
      }],
      total: 1,
      deadline_summary: {
        not_open: 0,
        open: 0,
        due_soon: 0,
        due_today: 0,
        overdue: 0,
        awaiting_result: 0,
        fulfilled: 0,
        action_required: 1,
        cancelled: 0,
      },
    })
    m.submissionDetail.mockResolvedValue({
      submission: {
        id: 56,
        environment: 'test',
        obligation_id: 7,
        agenda_code: 'SYNTH',
        subject_type: 'employer',
        subject_reference: 'Syntetický zaměstnavatel',
        period_start: '2026-08-01',
        period_end: '2026-08-31',
        submission_kind: 'correction',
        channel: 'isds',
        status: 'correction_required',
        row_version: 1,
        source_revision_id: 10,
        corrects_submission_id: 55,
        correlation_reference: null,
        submitted_at: null,
        decided_at: null,
        created_at: '2026-08-26 09:00:00',
        updated_at: '2026-08-26 09:00:00',
      },
      parts: [],
      artifacts: [{
        id: 9,
        part_id: null,
        artifact_kind: 'outbound_xml',
        direction: 'outbound',
        mime_type: 'application/xml',
        byte_size: 128,
        xsd_version: '1.0',
        catalog_version: null,
        channel: 'isds',
        created_at: '2026-08-26 09:00:00',
      }],
      issues: [{
        id: 11,
        part_id: null,
        severity: 'blocker',
        validation_stage: 'xsd',
        issue_code: 'zp_xsd_validation_failed',
        entity_type: null,
        entity_reference: null,
        is_resolved: false,
        row_version: 1,
        resolved_at: null,
        created_at: '2026-08-26 09:00:00',
        updated_at: '2026-08-26 09:00:00',
      }],
      receipts: [{
        id: 12,
        part_id: null,
        artifact_id: 9,
        receipt_reference: 'SYNTH-RECEIPT',
        correlation_reference: null,
        protocol_code: 'SYNTH-PROTOCOL',
        remote_status: 'correction_required',
        verification_status: 'unverified',
        received_at: '2026-08-26 09:01:00',
        created_at: '2026-08-26 09:01:00',
      }],
    })

    const wrapper = mount(PayrollSubmissionOverviewPanel, {
      props: { mode: 'other', submissionId: fromLink ? 56 : null },
    })
    await flushPromises()
    if (!fromLink) {
      await wrapper.findAll('[data-test="submission-detail-open"]')[0]!.trigger('click')
      await flushPromises()
    }
    expect(wrapper.find('[data-test="submission-detail"]').exists()).toBe(true)

    await wrapper.findAll('[data-test="submission-detail-open"]')[0]!.trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="submission-detail"]').exists()).toBe(false)
    expect(wrapper.emitted('close-submission')).toHaveLength(1)
    await wrapper.setProps({ submissionId: null })
    await wrapper.setProps({ submissionId: 56 })
    await flushPromises()
    expect(m.submissionDetail).toHaveBeenLastCalledWith(56)

    const detail = wrapper.get('[data-test="submission-detail"]')
    expect(detail.text()).toContain('payroll.submissions.overview.submission_kind.correction')
    expect(detail.text()).toContain('payroll.submissions.overview.artifact_kind.outbound_xml')
    expect(detail.text()).toContain('payroll.submissions.overview.issue_severity.blocker')
    expect(detail.text()).toContain('payroll.submissions.overview.validation_stage.xsd')
    expect(detail.text()).toContain('payroll.submissions.overview.verification_status.unverified')
    expect(detail.text()).toContain('payroll.submissions.overview.status.correction_required')
    expect(detail.get('[data-test="submission-issue-message"]').text())
      .toBe('payroll.submissions.overview.issue_message.zp_xsd_validation_failed')
    expect(detail.get('[data-test="submission-issue-remediation"]').text())
      .toBe('payroll.submissions.overview.issue_remediation.xsd')
    expect(detail.get('[data-test="submission-issue-technical"]').text())
      .toContain('zp_xsd_validation_failed')
    // Časy a období v lidském tvaru, ne v ISO ze serveru.
    expect(detail.text()).toContain('26. 08. 2026 09:00')
    expect(detail.text()).not.toContain('2026-08-26 09:00:00')
    expect(detail.text()).toContain('01. 08. 2026')
  })

  /**
   * Povinnost bez připraveného podání byla slepá ulička: řádek hlásil blížící
   * se lhůtu a ve sloupci akcí měl pomlčku. Musí z něj vést cesta k tomu, kde
   * se úkon reálně dělá.
   */
  it('u povinnosti bez podání nabídne cestu dál, ne pomlčku', async () => {
    m.submissionOverview.mockResolvedValue({
      items: [{
        id: 7,
        environment: 'test',
        agenda_code: 'SYNTH',
        agenda_group: 'other',
        subject_type: 'employer',
        subject_reference: 'Syntetický zaměstnavatel',
        subject_label: 'Syntetický zaměstnavatel',
        period_start: '2026-08-01',
        period_end: '2026-08-31',
        obligation_kind: 'monthly',
        preferred_channel: 'isds',
        status: 'open',
        row_version: 1,
        earliest_submission_on: '2026-08-01',
        due_on: '2026-09-20',
        calendar_basis: 'calendar_days',
        deadline: {
          phase: 'due_soon',
          days_to_due: 5,
          is_action_required: false,
          is_overdue: false,
        },
        latest_submission: null,
      }],
      total: 1,
      deadline_summary: {
        not_open: 0,
        open: 0,
        due_soon: 1,
        due_today: 0,
        overdue: 0,
        awaiting_result: 0,
        fulfilled: 0,
        action_required: 0,
        cancelled: 0,
      },
    })

    const wrapper = mount(PayrollSubmissionOverviewPanel, { props: { mode: 'other' } })
    await flushPromises()

    expect(wrapper.findAll('[data-test="submission-not-prepared"]').length).toBeGreaterThan(0)
    expect(wrapper.get('[data-test="submission-not-prepared"]').text())
      .toContain('payroll.submissions.overview.not_prepared_action')
    expect(wrapper.find('[data-test="submission-bulk-external-hint"]').exists()).toBe(false)
  })

  /*
   * Měsíční přehled nad panelem hlásil únor „Nepřipraveno", souhrn panelu
   * „Celkem 0": povinnost bez řádku v evidenci se do souhrnu nepočítala.
   */
  it('souhrn započítá i povinnost období, která ještě není připravená', async () => {
    const empty = {
      not_open: 0, open: 0, due_soon: 0, due_today: 0, overdue: 0,
      awaiting_result: 0, fulfilled: 0, action_required: 0, cancelled: 0,
    }
    m.submissionOverview.mockResolvedValue({
      items: [],
      total: 0,
      deadline_summary: empty,
      unprepared_deadline_summary: { ...empty, overdue: 1 },
    })

    const wrapper = mount(PayrollSubmissionOverviewPanel, { props: { mode: 'jmhz' } })
    await flushPromises()

    expect(wrapper.get('[data-test="submission-summary-total"]').text()).toBe('1')
    expect(wrapper.get('[data-test="submission-summary-attention"]').text()).toBe('1')
    expect(wrapper.get('[data-test="submission-summary-open"]').text()).toBe('0')
  })

  it('u desítek povinností po termínu bez podání odkáže na hromadné vyřízení v Zákonných termínech', async () => {
    const overdue = (id: number) => ({
      id,
      environment: 'production',
      agenda_code: 'SYNTH',
      agenda_group: 'other',
      subject_type: 'employment',
      subject_reference: `employment:${id}`,
      subject_label: `Syntetická dohoda ${id}`,
      period_start: '2026-02-01',
      period_end: '2026-02-28',
      obligation_kind: 'event',
      preferred_channel: 'isds',
      status: 'open',
      row_version: 1,
      earliest_submission_on: '2026-02-01',
      due_on: '2026-02-08',
      calendar_basis: 'calendar_days',
      deadline: { phase: 'overdue', days_to_due: -277, is_action_required: true, is_overdue: true },
      latest_submission: null,
    })
    m.submissionOverview.mockResolvedValue({
      items: [overdue(1), overdue(2)],
      total: 106,
      deadline_summary: {
        not_open: 0, open: 0, due_soon: 0, due_today: 0, overdue: 106,
        awaiting_result: 0, fulfilled: 0, action_required: 0, cancelled: 0,
      },
    })

    const wrapper = mount(PayrollSubmissionOverviewPanel, { props: { mode: 'other' } })
    await flushPromises()

    const hint = wrapper.get('[data-test="submission-bulk-external-hint"]')
    expect(hint.text()).toContain('payroll.submissions.overview.bulk_external_hint')
    expect(hint.find('[data-test="submission-bulk-external-link"]').exists()).toBe(true)
  })

  it('povinnost po termínu pozná i podle is_overdue, když fáze chybí', async () => {
    const overdue = (id: number) => ({
      id,
      environment: 'production',
      agenda_code: 'SYNTH',
      agenda_group: 'other',
      subject_type: 'employment',
      subject_reference: `employment:${id}`,
      subject_label: `Syntetická dohoda ${id}`,
      period_start: '2026-02-01',
      period_end: '2026-02-28',
      obligation_kind: 'event',
      preferred_channel: 'isds',
      status: 'open',
      row_version: 1,
      earliest_submission_on: '2026-02-01',
      due_on: '2026-02-08',
      calendar_basis: 'calendar_days',
      deadline: { days_to_due: -277, is_action_required: true, is_overdue: true },
      latest_submission: null,
    })
    m.submissionOverview.mockResolvedValue({
      items: [overdue(1), overdue(2), overdue(3)],
      total: 3,
      deadline_summary: {
        not_open: 0, open: 0, due_soon: 0, due_today: 0, overdue: 0,
        awaiting_result: 0, fulfilled: 0, action_required: 3, cancelled: 0,
      },
    })

    const wrapper = mount(PayrollSubmissionOverviewPanel, { props: { mode: 'other' } })
    await flushPromises()

    expect(wrapper.find('[data-test="submission-bulk-external-hint"]').exists()).toBe(true)
  })
})


/**
 * Přehled o platbě pojistného zdravotní pojišťovně odejde datovkou a tím to
 * končí: pojišťovna neodpovídá ničím, co by šlo strojově přečíst. Řádek proto
 * zůstával navždy „čeká na výsledek podání" a účetní neměla jak měsíc uzavřít.
 */
describe('PayrollSubmissionOverviewPanel — ruční uzavření podání', () => {
  const EMPTY_PHASES = {
    not_open: 0,
    open: 0,
    due_soon: 0,
    due_today: 0,
    overdue: 0,
    awaiting_result: 0,
    fulfilled: 0,
    action_required: 0,
    cancelled: 0,
  }

  function overviewWith(settlement: Record<string, unknown>) {
    return {
      items: [{
        id: 2,
        environment: 'production',
        agenda_code: 'PPZ_2026',
        agenda_group: 'health',
        subject_type: 'insurer',
        subject_reference: 'payroll_run:1:111',
        subject_label: 'VZP (111)',
        period_start: '2026-08-01',
        period_end: '2026-08-31',
        obligation_kind: 'monthly',
        preferred_channel: 'health_portal',
        status: 'submitted',
        row_version: 7,
        earliest_submission_on: '2026-09-01',
        due_on: '2026-09-21',
        calendar_basis: 'business',
        deadline: {
          phase: 'awaiting_result',
          days_to_due: 17,
          is_action_required: false,
          is_overdue: false,
        },
        latest_submission: {
          id: 2,
          status: 'submitted',
          row_version: 3,
          submission_kind: 'regular',
          channel: 'health_portal',
          submitted_at: '2026-09-04T10:28:10Z',
          decided_at: null,
        },
        settlement,
      }],
      total: 1,
      deadline_summary: { ...EMPTY_PHASES, awaiting_result: 1 },
    }
  }

  beforeEach(() => {
    vi.clearAllMocks()
    m.runs.mockResolvedValue([])
    m.jmhzPvpojOffices.mockResolvedValue([])
    m.healthPaymentOverviews.mockResolvedValue({ items: [] })
    m.mobileKeyProfile.mockResolvedValue({ saved: false, username: null, environment: 'production' })
  })

  it('nabídne uzavření a pošle ho i s poznámkou', async () => {
    m.submissionOverview.mockResolvedValue(overviewWith({
      authority_reports_result: false,
      can_settle: true,
      delivery_proof: 'delivered',
    }))
    m.settleSubmission.mockResolvedValue({
      environment: 'production',
      obligation: { id: 2, status: 'fulfilled', row_version: 8 },
      submission: { id: 2, status: 'submitted' },
      outbox_id: 2,
      delivery_proof: 'delivered',
    })
    const prompt = vi.spyOn(window, 'prompt').mockReturnValue('  Doručenka z 4. 9.  ')

    const wrapper = mount(PayrollSubmissionOverviewPanel, { props: { mode: 'health' } })
    await flushPromises()

    // Štítek „čeká na výsledek" musí doprovodit věta, že se nečeká na nic.
    expect(wrapper.find('[data-test="submission-no-authority-result"]').exists()).toBe(true)

    await wrapper.get('[data-test="submission-settle"]').trigger('click')
    await flushPromises()

    // Poznámka se ořízne, ale nezahodí — je to jediná stopa, proč se uzavřelo.
    // Verze POVINNOSTI (7), ne podání (3) - uzavírá se povinnost.
    expect(m.settleSubmission).toHaveBeenCalledWith('production', 2, 7, 'Doručenka z 4. 9.')
    // Po uzavření se přehled načte znovu, aby řádek ukázal nový stav.
    expect(m.submissionOverview).toHaveBeenCalledTimes(2)
    prompt.mockRestore()
  })

  it('bez poznámky neodešle nic', async () => {
    m.submissionOverview.mockResolvedValue(overviewWith({
      authority_reports_result: false,
      can_settle: true,
      delivery_proof: 'delivered',
    }))
    const prompt = vi.spyOn(window, 'prompt').mockReturnValue('   ')

    const wrapper = mount(PayrollSubmissionOverviewPanel, { props: { mode: 'health' } })
    await flushPromises()
    await wrapper.get('[data-test="submission-settle"]').trigger('click')
    await flushPromises()

    expect(m.settleSubmission).not.toHaveBeenCalled()
    prompt.mockRestore()
  })

  /**
   * U agend, kde protokol od úřadu dorazí (JMHZ, registrace), se tlačítko
   * nesmí objevit vůbec — jinak by účetní odklikla měsíc, o kterém ČSSZ
   * teprve rozhoduje.
   */
  it('u agendy s odpovědí úřadu tlačítko ani nápovědu neukáže', async () => {
    m.submissionOverview.mockResolvedValue(overviewWith({
      authority_reports_result: true,
      can_settle: false,
      delivery_proof: null,
    }))

    const wrapper = mount(PayrollSubmissionOverviewPanel, { props: { mode: 'health' } })
    await flushPromises()

    expect(wrapper.find('[data-test="submission-settle"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="submission-no-authority-result"]').exists()).toBe(false)
  })

  /** Starší odpověď bez pole `settlement` nesmí panel shodit. */
  it('přežije odpověď bez informace o uzavření', async () => {
    const response = overviewWith({})
    delete (response.items[0] as Record<string, unknown>).settlement
    m.submissionOverview.mockResolvedValue(response)

    const wrapper = mount(PayrollSubmissionOverviewPanel, { props: { mode: 'health' } })
    await flushPromises()

    expect(wrapper.find('[data-test="submission-settle"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="submission-deadline-phase"]').exists()).toBe(true)
  })
})
