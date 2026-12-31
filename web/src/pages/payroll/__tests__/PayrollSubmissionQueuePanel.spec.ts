import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const m = vi.hoisted(() => ({
  submissionQueue: vi.fn(),
  dispatchSubmissionBatch: vi.fn(),
  detectPayrollChangesForCompany: vi.fn(),
  submissionDetail: vi.fn(),
  downloadSubmissionArtifact: vi.fn(),
  readSubmissionArtifactXml: vi.fn(),
  employmentJmhzEvidenceOptions: vi.fn(),
  previewEmploymentRegistration: vi.fn(),
  credentials: vi.fn(),
  withdrawUnsentSubmissionInQueue: vi.fn(),
}))

vi.mock('@/api/payroll', () => ({
  PAYROLL_QUEUE_BATCH_SIZE: 25,
  payrollApi: {
    submissionQueue: m.submissionQueue,
    dispatchSubmissionBatch: m.dispatchSubmissionBatch,
    detectPayrollChangesForCompany: m.detectPayrollChangesForCompany,
    submissionDetail: m.submissionDetail,
    downloadSubmissionArtifact: m.downloadSubmissionArtifact,
    readSubmissionArtifactXml: m.readSubmissionArtifactXml,
    employmentJmhzEvidenceOptions: m.employmentJmhzEvidenceOptions,
    previewEmploymentRegistration: m.previewEmploymentRegistration,
    withdrawUnsentSubmissionInQueue: m.withdrawUnsentSubmissionInQueue,
  },
}))

vi.mock('@/api/dataBox', () => ({
  dataBoxApi: { credentials: m.credentials, gatewayStartPayroll: vi.fn() },
}))

vi.mock('@/api/errors', () => ({
  apiErrorMessage: (_exception: unknown, fallback: string) => fallback,
}))

vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({
    t: (key: string, parameters?: Record<string, string | number>) =>
      parameters ? `${key} ${Object.values(parameters).join(' ')}` : key,
    te: () => true,
    locale: { value: 'cs' },
  }),
}))

import PayrollSubmissionQueuePanel from '@/pages/payroll/PayrollSubmissionQueuePanel.vue'

function item(overrides: Record<string, unknown> = {}): Record<string, unknown> {
  const entry = {
    submission_id: 1,
    submission_status: 'ready',
    submission_kind: 'regular',
    submission_channel: 'vrep_apep',
    created_at: '2026-08-01 10:00:00',
    corrects_submission_id: null,
    obligation_id: 1,
    agenda_code: 'PREZEC26',
    subject_type: 'employment',
    subject_reference: 'employment:1',
    subject_label: 'Testovací Zaměstnanec',
    period_start: '2026-07-01',
    period_end: '2026-07-31',
    obligation_kind: 'regular',
    obligation_status: 'open',
    earliest_submission_on: '2026-07-01',
    due_on: '2026-08-20',
    deadline: {
      phase: 'open',
      days_to_due: 10,
      is_action_required: true,
      is_overdue: false,
    },
    dispatch: {
      mode: 'vrep_registration',
      alternate_mode: null,
      default_mode: 'vrep_registration',
      modes: ['vrep_registration'],
      dispatchable: true,
      blocked_reason: null,
    },
    blocking_issue_count: 0,
    attempt: null,
    outbox: null,
    ...overrides,
  }
  return {
    ...entry,
    can_withdraw: ['JMHZ', 'JMHZ25', 'JMHZ27', 'PPZ_2026'].includes(String(entry.agenda_code))
      && entry.submission_kind === 'regular' && entry.submission_status === 'ready'
      && entry.attempt === null && entry.outbox === null,
    ...overrides,
  }
}

function queueResponse(items: Record<string, unknown>[]): Record<string, unknown> {
  return {
    environment: 'test',
    items,
    total: items.length,
    limit: 100,
    offset: 0,
    agenda_code: null,
    sort: 'due',
    agendas: [{ agenda_code: 'PREZEC26', count: items.length }],
    summary: {
      total: items.length,
      ready: items.filter(entry =>
        (entry.dispatch as { dispatchable: boolean }).dispatchable).length,
      waiting: 0,
      blocked: 0,
      overdue: 0,
    },
  }
}

const IsdsBatchStub = {
  name: 'IsdsBatchSendMethods',
  props: { outboxIds: Array, environment: String, transport: Object, gatewayStart: Function },
  emits: ['sent'],
  template: '<div data-test="isds-batch-stub" />',
}

function jmhzItem(dispatch: Record<string, unknown>): Record<string, unknown> {
  return item({
    submission_id: 5,
    agenda_code: 'JMHZ25',
    dispatch: {
      mode: 'vrep_jmhz',
      alternate_mode: 'isds_payroll',
      dispatchable: true,
      blocked_reason: null,
      ...dispatch,
    },
  })
}

function mountPanel(targetSubmission?: number) {
  return mount(PayrollSubmissionQueuePanel, {
    props: { environment: 'test', targetSubmission },
    global: {
      stubs: {
        IsdsBatchSendMethods: IsdsBatchStub,
        EnvironmentSwitch: true,
        PaginationBar: true,
        EmptyState: true,
        Modal: { template: '<div><slot /></div>' },
        RouterLink: { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' },
      },
    },
  })
}

describe('PayrollSubmissionQueuePanel', () => {
  it('otevře jedno podání a po návratu zruší filtr', async () => {
    const wrapper = mountPanel(1)
    await flushPromises()
    expect(m.submissionQueue).toHaveBeenCalledWith('test', expect.objectContaining({ submission_id: 1, offset: 0 }))
    expect(wrapper.text()).not.toContain('queue.summary_total')
    await wrapper.get('[data-test="queue-clear-target"]').trigger('click')
    expect(wrapper.emitted('clear-target')).toHaveLength(1)
    await wrapper.setProps({ targetSubmission: undefined })
    await flushPromises()
    expect(m.submissionQueue.mock.calls.at(-1)?.[1]).not.toHaveProperty('submission_id')
    expect(wrapper.find('[data-test="queue-filter-agenda"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('queue.summary_total')
  })

  beforeEach(() => {
    vi.clearAllMocks()
    m.submissionQueue.mockResolvedValue(queueResponse([item()]))
    m.dispatchSubmissionBatch.mockResolvedValue({
      environment: 'test',
      results: [{ ok: true, submission_id: 1, dispatched: true, message: 'hotovo' }],
      summary: { requested: 1, sent: 1, failed: 0 },
    })
  })

  /**
   * Bez podpisového certifikátu fronta posílala JMHZ přes VREP a padala na
   * „není zvolený podpisový certifikát". Teď odejde datovkou a hned nabídne
   * výběr způsobu přihlášení k datové schránce.
   */
  it('JMHZ bez certifikátu pošle datovkou a nabídne způsoby přihlášení', async () => {
    m.submissionQueue.mockResolvedValue(queueResponse([
      jmhzItem({ default_mode: 'isds_payroll', modes: ['isds_payroll'] }),
    ]))
    m.dispatchSubmissionBatch.mockResolvedValue({
      environment: 'test',
      results: [{
        ok: true,
        submission_id: 5,
        dispatched: true,
        message: 'zařazeno',
        mode: 'isds_payroll',
        outbox: {
          id: 900,
          created: true,
          recipient: null,
          subject: 'JMHZ',
          transport: { automatic: false, channel: 'manual_upload', reason: null },
        },
      }],
      summary: { requested: 1, sent: 1, failed: 0 },
    })
    const wrapper = mountPanel()
    await flushPromises()

    expect(wrapper.get('[data-test="dispatch-mode-fallback"]').text()).toContain('payroll.dispatch_mode.fallback')
    expect(wrapper.find('[data-test="dispatch-mode-select"]').exists()).toBe(false)
    await wrapper.get('[data-test="queue-send"]').trigger('click')
    await flushPromises()

    expect(m.dispatchSubmissionBatch).toHaveBeenCalledWith('test', [
      { submission_id: 5, idempotency_key: expect.any(String), mode: 'isds_payroll' },
    ])
    expect(wrapper.find('[data-test="queue-isds-pending"]').exists()).toBe(true)
    expect(wrapper.getComponent(IsdsBatchStub).props('outboxIds')).toEqual([900])
  })

  it('se zvoleným certifikátem nabídne VREP i datovku a pošle zvolený kanál', async () => {
    m.submissionQueue.mockResolvedValue(queueResponse([
      jmhzItem({ default_mode: 'vrep_jmhz', modes: ['vrep_jmhz', 'isds_payroll'] }),
    ]))
    const wrapper = mountPanel()
    await flushPromises()

    const select = wrapper.get('[data-test="dispatch-mode-select"]')
    expect((select.element as HTMLSelectElement).value).toBe('vrep_jmhz')
    await select.setValue('isds_payroll')
    await wrapper.get('[data-test="queue-send"]').trigger('click')
    await flushPromises()

    expect(m.dispatchSubmissionBatch).toHaveBeenCalledWith('test', [
      { submission_id: 5, idempotency_key: expect.any(String), mode: 'isds_payroll' },
    ])
  })

  it('zprávu čekající v odchozí frontě datovky dá dokončit přímo z řádku', async () => {
    m.submissionQueue.mockResolvedValue(queueResponse([
      jmhzItem({
        default_mode: 'isds_payroll',
        modes: ['isds_payroll'],
        dispatchable: false,
        blocked_reason: 'Podání už čeká v odchozí frontě datové schránky.',
      }),
    ].map(entry => ({ ...entry, outbox: { id: 901, dispatch_state: 'ready', acceptance_state: 'none', correlation_reference: null } }))))
    const wrapper = mountPanel()
    await flushPromises()

    await wrapper.get('[data-test="queue-isds-continue"]').trigger('click')
    await flushPromises()

    expect(wrapper.getComponent(IsdsBatchStub).props('outboxIds')).toEqual([901])
  })

  /** Q15-28: přihláška agendou REGZEC se nesmí tvářit jako změna v registraci. */
  it('u registrace ukáže akci a den události místo měsíce, kdy jde podat', async () => {
    m.submissionQueue.mockResolvedValue(queueResponse([
      item({
        agenda_code: 'REGZEC25',
        registration_action: 'A1',
        period_start: '2026-08-24',
        period_end: '2026-09-01',
      }),
    ]))
    const wrapper = mountPanel()
    await flushPromises()

    expect(wrapper.get('[data-test="queue-registration-action"]').text())
      .toContain('payroll.submissions.queue.registration_action.A1')
    expect(wrapper.text()).not.toContain('2026-08')
  })

  it('jméno vede na kartu zaměstnance a řádek ukáže soubory podání ke stažení', async () => {
    m.submissionQueue.mockResolvedValue(queueResponse([
      item({ submission_id: 5, subject_employee_id: 42 }),
    ]))
    const artifact = { id: 9, artifact_kind: 'request_xml', mime_type: 'application/xml', byte_size: 1200 }
    m.submissionDetail.mockResolvedValue({
      submission: { id: 5, environment: 'test' },
      artifacts: [artifact],
      issues: [],
    })
    const wrapper = mountPanel()
    await flushPromises()

    const link = wrapper.get('[data-test="queue-subject-link"]')
    expect(link.text()).toContain('Testovací Zaměstnanec')
    expect(link.attributes('data-to')).toContain('"person":"42"')

    await wrapper.get('[data-test="queue-detail-toggle"]').trigger('click')
    await flushPromises()
    expect(m.submissionDetail).toHaveBeenCalledWith(5)
    await wrapper.get('[data-test="queue-artifact-download"]').trigger('click')
    await flushPromises()
    expect(m.downloadSubmissionArtifact).toHaveBeenCalledWith(5, artifact)
  })

  it('nabídne neodeslanou REGZEC A1 ke zrušení a otevře kontrolu jejího archivovaného XML', async () => {
    const xml = (name: string) => '<REGZEC xmlns="http://schemas.cssz.cz/REGZEC/2027" version="1.5"><employees>'
      + '<employee act="1" dat="2026-12-28"><client><birth nam="' + name + '"/></client>'
      + '<insh cnr="111"/></employee></employees></REGZEC>'
    m.submissionQueue.mockResolvedValue(queueResponse([
      item({ submission_id: 7, agenda_code: 'REGZEC25', registration_action: 'A1', can_withdraw: true }),
      item({ submission_id: 8, agenda_code: 'REGZEC25', registration_action: 'A2', can_withdraw: false }),
      item({ submission_id: 9, agenda_code: 'REGZEC25', registration_action: 'A1', can_withdraw: false }),
    ]))
    m.submissionDetail.mockResolvedValue({
      submission: { id: 7, environment: 'test', status: 'ready', subject_reference: 'payroll_employment:42' },
      artifacts: [{ id: 9, artifact_kind: 'outbound_xml', mime_type: 'application/xml' }],
    })
    m.readSubmissionArtifactXml.mockResolvedValue(xml('Původní'))
    m.previewEmploymentRegistration.mockResolvedValue({ xml: xml('Opravená') })
    m.employmentJmhzEvidenceOptions.mockResolvedValue(null)
    const wrapper = mountPanel()
    await flushPromises()
    expect(wrapper.findAll('[data-test="queue-withdraw"]')).toHaveLength(1)
    await wrapper.findAll('[data-test="queue-detail-toggle"]')[0]!.trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="queue-regzec-preview"]').trigger('click')
    await flushPromises()
    expect(m.readSubmissionArtifactXml).toHaveBeenCalledWith(7, 9)
    expect(wrapper.text()).toContain('Původní')
    expect(wrapper.text()).toContain('111 · Všeobecná zdravotní pojišťovna ČR')
    expect(wrapper.text()).toContain('REGZEC27 1.5')
    expect(m.previewEmploymentRegistration).not.toHaveBeenCalled()
    await wrapper.get('[data-action="regzec-compare"]').trigger('click')
    await flushPromises()
    expect(m.previewEmploymentRegistration).toHaveBeenCalledWith(42, 'test', null, 'full')
    expect(wrapper.get('[data-test="regzec-field-changed"]').text()).toContain('Opravená')
    expect(wrapper.get('[data-test="regzec-field-changed"]').get('[data-test="regzec-frozen-value"]').text()).toBe('Původní')
    expect(m.dispatchSubmissionBatch).not.toHaveBeenCalled()
    expect(m.withdrawUnsentSubmissionInQueue).not.toHaveBeenCalled()
  })

  /**
   * Podání „možná doručeno" nejde odeslat, a fronta u něj proto musí říct
   * celý postup: co se stalo, kde protokol hledat (proklik na Stav odeslání
   * a do datové schránky) a jak opakování vědomě potvrdit.
   */
  it('u podání „možná doručeno" ukáže postup a proklik na načtení protokolu', async () => {
    m.submissionQueue.mockResolvedValue(queueResponse([
      item({
        submission_id: 3,
        agenda_code: 'JMHZ25',
        dispatch: {
          mode: 'vrep_jmhz',
          alternate_mode: null,
          dispatchable: false,
          blocked_reason: 'Podání možná doručeno: požadavek odešel, ale odpověď ČSSZ nedorazila.',
        },
        attempt: {
          id: 9,
          attempt_no: 1,
          status: 'possibly_delivered',
          channel: 'vrep_apep',
          error_code: 'jmhz_vrep_response_lost',
          error_message: 'Odpověď nedorazila.',
          sent_at: null,
          correlation_reference: null,
        },
      }),
    ]))
    const wrapper = mount(PayrollSubmissionQueuePanel, {
      props: { environment: 'test' },
      global: {
        stubs: {
          EnvironmentSwitch: true,
          PaginationBar: true,
          EmptyState: true,
          RouterLink: { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' },
        },
      },
    })
    await flushPromises()

    const notice = wrapper.get('[data-test="possibly-delivered-3"]')
    expect(notice.text()).toContain('payroll.transport_delivery.possibly_where')
    expect(notice.get('[data-test="possibly-delivered-import-link-3"]').attributes('data-to'))
      .toContain('"tab":"transport"')
    expect(notice.find('[data-test="possibly-delivered-confirm-open-3"]').exists()).toBe(true)
  })

  /**
   * Položka, kterou odeslat nejde, se z fronty NESMÍ ztratit — musí být vidět
   * i s důvodem. Mlčky vynechaná položka je horší než položka s důvodem.
   */
  it('ukáže i to, co odeslat nejde, a napíše proč', async () => {
    m.submissionQueue.mockResolvedValue(queueResponse([
      item({
        submission_id: 2,
        agenda_code: 'ELDP',
        dispatch: {
          mode: 'none',
          alternate_mode: null,
          dispatchable: false,
          blocked_reason: 'Evidenční list aplikace neodesílá.',
        },
      }),
    ]))
    const wrapper = mountPanel()
    await flushPromises()

    expect(wrapper.findAll('[data-test="queue-row"]')).toHaveLength(1)
    expect(wrapper.get('[data-test="queue-blocked-reason"]').text())
      .toContain('Evidenční list aplikace neodesílá.')
    // Vybrat ani odeslat to nejde.
    expect(wrapper.get('[data-test="queue-select-row"]').attributes('disabled'))
      .toBeDefined()
    expect(wrapper.get('[data-test="queue-send"]').attributes('disabled'))
      .toBeDefined()
  })

  /**
   * Zmrazené, ale neodeslané řádné měsíční hlášení jde po opravě mzdy zrušit
   * a připravit znovu. Bez tlačítka musela účetní odeslat hlášení se starými
   * částkami a hned po přijetí poslat opravné.
   */
  it('u připraveného neodeslaného měsíčního hlášení nabídne Zrušit přípravu', async () => {
    m.submissionQueue.mockResolvedValue(queueResponse([
      item({ submission_id: 7, submission_row_version: 4, agenda_code: 'JMHZ25' }),
    ]))
    m.withdrawUnsentSubmissionInQueue.mockResolvedValue({
      submission: { id: 7, status: 'cancelled_in_time', row_version: 5 },
    })
    const prompt = vi.spyOn(window, 'prompt').mockReturnValue('  Oprava mzdy po zmrazení.  ')
    const wrapper = mountPanel()
    await flushPromises()

    await wrapper.get('[data-test="queue-withdraw"]').trigger('click')
    await flushPromises()

    expect(prompt).toHaveBeenCalledWith('payroll.submissions.queue.withdraw_prompt', '')
    expect(m.withdrawUnsentSubmissionInQueue).toHaveBeenCalledWith('test', 7, 4, 'Oprava mzdy po zmrazení.')
    // Po zrušení se fronta načte znovu.
    expect(m.submissionQueue).toHaveBeenCalledTimes(2)
    prompt.mockRestore()
  })

  /** Audit #17: zrušení přípravy i pro ročník 2027 a přehled o platbě pojistného. */
  it('Zrušit přípravu nabídne i u JMHZ27 a přehledu ZP', async () => {
    m.submissionQueue.mockResolvedValue(queueResponse([
      item({ submission_id: 7, agenda_code: 'JMHZ27' }),
      item({ submission_id: 8, agenda_code: 'PPZ_2026' }),
    ]))
    const wrapper = mountPanel()
    await flushPromises()

    expect(wrapper.findAll('[data-test="queue-withdraw"]')).toHaveLength(2)
  })

  it('zrušení přípravy bez důvodu nic neodešle a jiným podáním se nenabízí', async () => {
    m.submissionQueue.mockResolvedValue(queueResponse([
      item({ submission_id: 7, submission_row_version: 4, agenda_code: 'JMHZ25' }),
      // Registrace, opravné hlášení, odeslané hlášení a hlášení s pokusem.
      item({ submission_id: 8, agenda_code: 'PREZEC26' }),
      item({ submission_id: 9, agenda_code: 'JMHZ25', submission_kind: 'correction' }),
      item({ submission_id: 10, agenda_code: 'JMHZ25', submission_status: 'submitted' }),
      item({ submission_id: 11, agenda_code: 'JMHZ25', attempt: { id: 3, status: 'failed', error_message: null } }),
    ]))
    const prompt = vi.spyOn(window, 'prompt').mockReturnValue('   ')
    const wrapper = mountPanel()
    await flushPromises()

    expect(wrapper.findAll('[data-test="queue-withdraw"]')).toHaveLength(1)
    await wrapper.get('[data-test="queue-withdraw"]').trigger('click')
    await flushPromises()

    expect(m.withdrawUnsentSubmissionInQueue).not.toHaveBeenCalled()
    prompt.mockRestore()
  })

  it('vybere vše, co lze odeslat, a pošle to jedním úkonem', async () => {
    m.submissionQueue.mockResolvedValue(queueResponse([
      item({ submission_id: 1 }),
      item({ submission_id: 2 }),
      item({
        submission_id: 3,
        dispatch: {
          mode: 'none',
          alternate_mode: null,
          dispatchable: false,
          blocked_reason: 'Nelze.',
        },
      }),
    ]))
    const wrapper = mountPanel()
    await flushPromises()

    await wrapper.get('[data-test="queue-select-all"]').trigger('change')
    await wrapper.get('[data-test="queue-send-selected"]').trigger('click')
    await flushPromises()

    expect(m.dispatchSubmissionBatch).toHaveBeenCalledTimes(1)
    const [, items] = m.dispatchSubmissionBatch.mock.calls[0]
    // Zablokovaná položka se do dávky nedostane.
    expect(items.map((entry: { submission_id: number }) => entry.submission_id))
      .toEqual([1, 2])
    // Každá položka nese VLASTNÍ idempotenční klíč — sdílený by druhou
    // položku transportu ukázal jako opakování první.
    const keys = items.map((entry: { idempotency_key: string }) => entry.idempotency_key)
    expect(new Set(keys).size).toBe(2)
  })

  /**
   * Sto podání se posílá po porcích, aby žádný požadavek neběžel minuty
   * a nespadl na timeoutu.
   */
  it('rozdělí velkou dávku na porce po 25', async () => {
    const many = Array.from({ length: 60 }, (_, index) => item({ submission_id: index + 1 }))
    m.submissionQueue.mockResolvedValue(queueResponse(many))
    m.dispatchSubmissionBatch.mockImplementation(
      (_environment: string, batch: { submission_id: number }[]) => Promise.resolve({
        environment: 'test',
        results: batch.map(entry => ({
          ok: true,
          submission_id: entry.submission_id,
          dispatched: true,
          message: 'hotovo',
        })),
        summary: { requested: batch.length, sent: batch.length, failed: 0 },
      }),
    )
    const wrapper = mountPanel()
    await flushPromises()

    await wrapper.get('[data-test="queue-select-all"]').trigger('change')
    await wrapper.get('[data-test="queue-send-selected"]').trigger('click')
    await flushPromises()

    expect(m.dispatchSubmissionBatch).toHaveBeenCalledTimes(3)
    const sizes = m.dispatchSubmissionBatch.mock.calls.map(call => call[1].length)
    expect(sizes).toEqual([25, 25, 10])
    expect(wrapper.get('[data-test="queue-batch-result"]').text())
      .toContain('payroll.submissions.queue.batch_summary 60 0')
  })

  /**
   * JEDNA CHYBA NESMÍ SHODIT DÁVKU: spadlá porce se započítá jako neúspěch
   * a zbytek se pošle dál.
   */
  it('pokračuje v dávce, i když jedna porce spadne', async () => {
    const many = Array.from({ length: 50 }, (_, index) => item({ submission_id: index + 1 }))
    m.submissionQueue.mockResolvedValue(queueResponse(many))
    m.dispatchSubmissionBatch
      .mockRejectedValueOnce(new Error('sit spadla'))
      .mockImplementationOnce(
        (_environment: string, batch: { submission_id: number }[]) => Promise.resolve({
          environment: 'test',
          results: batch.map(entry => ({
            ok: true,
            submission_id: entry.submission_id,
            dispatched: true,
            message: 'hotovo',
          })),
          summary: { requested: batch.length, sent: batch.length, failed: 0 },
        }),
      )
    const wrapper = mountPanel()
    await flushPromises()

    await wrapper.get('[data-test="queue-select-all"]').trigger('change')
    await wrapper.get('[data-test="queue-send-selected"]').trigger('click')
    await flushPromises()

    // Druhá porce se poslala i po pádu první.
    expect(m.dispatchSubmissionBatch).toHaveBeenCalledTimes(2)
    const result = wrapper.get('[data-test="queue-batch-result"]').text()
    expect(result).toContain('payroll.submissions.queue.batch_summary 25 25')
  })

  it('vypíše jmenovitě, co v dávce selhalo', async () => {
    m.dispatchSubmissionBatch.mockResolvedValue({
      environment: 'test',
      results: [{
        ok: false,
        submission_id: 1,
        dispatched: false,
        message: 'Podání nemá uloženou zmrazenou datovou větu.',
      }],
      summary: { requested: 1, sent: 0, failed: 1 },
    })
    const wrapper = mountPanel()
    await flushPromises()

    await wrapper.get('[data-test="queue-send"]').trigger('click')
    await flushPromises()

    const result = wrapper.get('[data-test="queue-batch-result"]').text()
    expect(result).toContain('#1')
    expect(result).toContain('Podání nemá uloženou zmrazenou datovou větu.')
  })

  it('po změně prostředí nepřenese výsledek předchozí kontroly', async () => {
    let finish!: () => void
    m.detectPayrollChangesForCompany.mockImplementationOnce(() => new Promise(resolve => {
      finish = () => resolve({ scanned: 4, changed: 1, has_more: false })
    }))
    const wrapper = mountPanel()
    await flushPromises()
    await wrapper.get('[data-test="queue-detect-changes"]').trigger('click')
    await wrapper.setProps({ environment: 'production' })
    await flushPromises()
    finish()
    await flushPromises()
    expect(wrapper.find('[data-test="queue-sweep-result"]').exists()).toBe(false)
    expect(m.submissionQueue).toHaveBeenCalledTimes(2)
  })

  it('při opuštění fronty už nespustí další část dávky', async () => {
    const many = Array.from({ length: 26 }, (_, index) => item({ submission_id: index + 1 }))
    m.submissionQueue.mockResolvedValue(queueResponse(many))
    let finish!: () => void
    m.dispatchSubmissionBatch.mockImplementationOnce(() => new Promise(resolve => {
      finish = () => resolve({ results: [], summary: { sent: 25, failed: 0 } })
    }))
    const wrapper = mountPanel()
    await flushPromises()
    await wrapper.get('[data-test="queue-select-all"]').trigger('change')
    await wrapper.get('[data-test="queue-send-selected"]').trigger('click')
    await flushPromises()
    wrapper.unmount()
    finish()
    await flushPromises()
    expect(m.dispatchSubmissionBatch).toHaveBeenCalledTimes(1)
    expect(m.submissionQueue).toHaveBeenCalledTimes(1)
  })

  it('spustí kontrolu změn za celou firmu a řekne výsledek', async () => {
    m.detectPayrollChangesForCompany.mockResolvedValue({
      environment: 'test',
      scanned: 120,
      changed: 4,
      skipped: 0,
      created: 4,
      has_more: false,
    })
    const wrapper = mountPanel()
    await flushPromises()

    await wrapper.get('[data-test="queue-detect-changes"]').trigger('click')
    await flushPromises()

    expect(m.detectPayrollChangesForCompany).toHaveBeenCalledWith('test')
    expect(wrapper.get('[data-test="queue-sweep-result"]').text())
      .toContain('payroll.submissions.queue.sweep_done 120 4')
    // Po detekci se fronta načte znovu — nové povinnosti musí být hned vidět.
    expect(m.submissionQueue).toHaveBeenCalledTimes(2)
  })
})
