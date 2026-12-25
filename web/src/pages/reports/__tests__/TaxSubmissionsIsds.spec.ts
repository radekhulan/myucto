import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import type { EpoAttempt, TaxIsdsDispatch, TaxSubmission } from '@/api/epoSubmissions'

const m = vi.hoisted(() => ({
  list: vi.fn(),
  takeSsoStepUpReturn: vi.fn(),
  checkHandoff: vi.fn(),
  supplierId: 1,
  credentials: vi.fn(),
  settings: vi.fn(),
  isdsInbox: vi.fn(),
  resolveIsdsNotSent: vi.fn(),
  gatewayStartTax: vi.fn(),
  navigateFullPage: vi.fn(),
  isClientRole: false,
  canWrite: true,
}))

vi.mock('@/components/submission/ExternalVatFilingDialog.vue', () => ({ default: { name: 'ExternalVatFilingDialog', render: () => null } }))
vi.mock('@/api/epoSubmissions', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/epoSubmissions')>()
  return {
    ...actual,
    epoSubmissionsApi: {
      list: m.list,
      checkHandoff: m.checkHandoff,
      credentials: m.credentials,
      settings: m.settings,
      isdsInbox: m.isdsInbox,
      resolveIsdsNotSent: m.resolveIsdsNotSent,
      xmlUrl: (id: number) => `/api/reports/submissions/${id}/xml`,
      pdfUrl: (id: number) => `/api/reports/submissions/${id}/pdf`,
      artifactDownloadUrl: (id: number) => `/api/documents/${id}`,
    },
  }
})

vi.mock('@/api/dataBox', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/dataBox')>()
  return { ...actual, dataBoxApi: { ...actual.dataBoxApi, gatewayStartTax: m.gatewayStartTax } }
})
vi.mock('@/workspace/fullPageNavigation', () => ({ navigateFullPage: m.navigateFullPage }))

vi.mock('@/security/oidc', async (importOriginal) => ({
  ...await importOriginal<typeof import('@/security/oidc')>(),
  takeSsoStepUpReturn: m.takeSsoStepUpReturn,
}))
vi.mock('@/api/auth', () => ({ authApi: {} }))
vi.mock('@/api/errors', () => ({ apiErrorMessage: (e: unknown) => String(e) }))
vi.mock('@/security/webauthn', () => ({
  getCredential: vi.fn(),
  isWebAuthnAvailable: () => false,
}))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn() }),
}))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({
    t: (key: string, params?: Record<string, unknown>) =>
      params ? `${key}|${JSON.stringify(params)}` : key,
    locale: { value: 'cs' },
  }),
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    user: { id: 1, totp_enabled: false, passkey_count: 0, mfa_methods: [] },
    isClientRole: m.isClientRole,
    canWrite: () => m.canWrite,
    canRead: () => true,
  }),
}))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ get currentSupplierId() { return m.supplierId } }),
}))

import TaxSubmissions from '@/pages/reports/TaxSubmissions.vue'
import { saveEpoHandoffLinks } from '@/utils/epoHandoffCache'

const NOW = new Date('2026-10-12T10:00:00Z')

function dispatch(state: TaxIsdsDispatch['dispatch_state']): TaxIsdsDispatch {
  return {
    id: 501,
    row_version: 1,
    not_sent_resolvable: false,
    gateway_resumable: false,
    gateway_user_id: null,
    dispatch_state: state,
    dispatch_mode: null,
    recipient_id: 5,
    recipient_box_id: 'abc1234',
    recipient_name: 'Finanční úřad pro Testovací kraj',
    subject: 'KH 2026-09',
    correlation_reference: 'MU-TAX-1',
    external_message_id: state === 'sent' ? '9000001' : null,
    sent_at: null,
    delivered_at: null,
    receipt_document_id: null,
    receipt_attached_at: null,
    last_error_code: null,
    last_error_message: null,
    created_at: NOW.toISOString(),
  }
}

function submission(overrides: Partial<TaxSubmission> = {}): TaxSubmission {
  return {
    id: 1103,
    form_code: 'dphkh1',
    period_year: 2026,
    period_month: 9,
    period_quarter: null,
    xml_size_bytes: 2048,
    xml_sha256: 'e43f2c6559baab9e',
    validation_status: 'passed',
    validation_errors: [],
    status: 'downloaded',
    submitted_at: null,
    submission_ref: null,
    summary: null,
    generated_at: NOW.toISOString(),
    notes: null,
    attempts: [],
    artifacts: [],
    deletable: true,
    delete_blocker: null,
    delete_needs_acknowledgement: false,
    isds_dispatch: null,
    ...overrides,
  } as TaxSubmission
}

async function mountWith(item: TaxSubmission, scope: 'tax' | 'payroll' = 'tax') {
  m.list.mockResolvedValue({
    data: [item],
    meta: {
      total: 1,
      limit: 50,
      offset: 0,
      stats: { total: 1, waiting: 0, submitted: 0, problems: 0 },
      form_codes: [item.form_code],
    },
  })
  const wrapper = mount(TaxSubmissions, {
    props: { scope },
    global: { stubs: { RouterLink: { template: '<a><slot /></a>' } } },
  })
  await flushPromises()
  const vm = wrapper.vm as unknown as {
    canSendIsds: (item: TaxSubmission) => boolean
    canHandoff: (item: TaxSubmission) => boolean
    canOfferDirectActions: (item: TaxSubmission) => boolean
    isdsSendLabel: (item: TaxSubmission) => string
    isdsStateLabel: (item: TaxIsdsDispatch) => string
    isdsStateClass: (item: TaxIsdsDispatch) => string
  }
  return { wrapper, vm }
}

describe('TaxSubmissions.vue — odeslání datovou schránkou', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.setSystemTime(NOW)
    m.isClientRole = false
    m.canWrite = true
    m.isdsInbox.mockReset().mockResolvedValue([])
    m.list.mockReset()
    m.takeSsoStepUpReturn.mockReset().mockReturnValue(null)
    m.checkHandoff.mockReset().mockResolvedValue({ ready: true })
    m.resolveIsdsNotSent.mockReset().mockResolvedValue({})
    m.supplierId = 1
    m.credentials.mockReset()
    m.settings.mockReset()
    m.credentials.mockResolvedValue([])
    m.settings.mockResolvedValue({ epo_environment: 'production' })
  })

  afterEach(() => {
    localStorage.clear()
    vi.restoreAllMocks()
    vi.useRealTimers()
  })

  it('nejistou zprávu s přiznáním k dani z příjmů uzavře interní role s poznámkou a ověřením', async () => {
    m.resolveIsdsNotSent.mockReset().mockResolvedValue({})
    const uncertain = { ...dispatch('send_uncertain'), id: 77, row_version: 5, not_sent_resolvable: true }
    const item = submission({ form_code: 'dppdp9', isds_dispatch: uncertain })
    const { wrapper } = await mountWith(item)
    const vm = wrapper.vm as any
    vm.toggleDetail(item)
    await flushPromises()
    const action = vm.submissionActions.find((a: { key: string }) => a.key === 'isds_not_sent')
    expect(action.show).toBe(true)
    action.run()
    await flushPromises()
    const confirm = () => wrapper.findAll('button').find(b => b.text() === 'reports.submissions.isds.not_sent_confirm')!
    vm.recoveryPassword = 'heslo'
    vm.recoveryNote = 'V odeslaných zprávách není.'
    await flushPromises()
    expect(confirm().attributes('disabled')).toBeDefined()
    vm.recoveryVerified = true
    await flushPromises()
    await confirm().trigger('click')
    await flushPromises()
    expect(m.resolveIsdsNotSent).toHaveBeenCalledWith(
      item.id, expect.objectContaining({ id: 77, row_version: 5 }), 'V odeslaných zprávách není.', expect.anything(),
    )
    expect(vm.recoveryModalOpen).toBe(false)
  })

  function uncertainReturn() {
    return submission({
      form_code: 'dppdp9',
      isds_dispatch: {
        ...dispatch('send_uncertain'), id: 77, row_version: 5, not_sent_resolvable: true,
        confirmed_at: '2026-10-10T09:10:11Z',
      },
    })
  }

  it.each([[78, 5], [77, 6]])('po konfliktu nepřenese souhlas na zprávu %i verze %i', async (id, row_version) => {
    const item = uncertainReturn()
    const { wrapper } = await mountWith(item)
    const vm = wrapper.vm as any
    vm.openIsdsResolution(item)
    await flushPromises()
    const detail = wrapper.get('[data-test="isds-recovery-identity"]')
    expect(detail.text()).toContain('MU-TAX-1')
    expect(detail.text()).toContain('abc1234')
    expect(detail.text()).toContain(vm.formatDate(item.isds_dispatch!.confirmed_at))
    vm.recoveryPassword = 'heslo'
    vm.recoveryTotpCode = '111111'
    vm.recoveryNote = 'Ověřeno pouze u zprávy č. 77'
    vm.recoveryVerified = true
    const fresh = submission({ ...item, isds_dispatch: { ...item.isds_dispatch!, id, row_version } })
    m.list.mockResolvedValueOnce({ data: [fresh], meta: { total: 1, stats: { total: 1, waiting: 0, submitted: 0, problems: 0 }, form_codes: [fresh.form_code] } })
    m.resolveIsdsNotSent.mockRejectedValueOnce({ response: { status: 409 } })
    await vm.confirmRecovery()
    await flushPromises()
    expect(m.resolveIsdsNotSent).toHaveBeenCalledWith(item.id, expect.objectContaining({ id: 77, row_version: 5 }), expect.anything(), expect.anything())
    expect(vm.recoveryModalOpen).toBe(false)
    expect(vm.recoveryDispatch).toBeNull()
    expect(vm.recoveryVerified).toBe(false)
    expect([vm.recoveryNote, vm.recoveryPassword, vm.recoveryTotpCode, vm.recoveryPasskeyToken]).toEqual(['', '', '', ''])
    vm.openIsdsResolution(fresh)
    await vm.confirmRecovery()
    expect(m.resolveIsdsNotSent).toHaveBeenCalledTimes(1)
  })

  it('po změně firmy nenechá potvrdit ani stejně číslovanou zprávu', async () => {
    const item = uncertainReturn()
    const { wrapper } = await mountWith(item)
    const vm = wrapper.vm as any
    vm.openIsdsResolution(item)
    vm.recoveryNote = 'Původní firma'
    vm.recoveryPassword = 'heslo'
    vm.recoveryVerified = true
    m.supplierId = 2
    await vm.confirmRecovery()
    expect(m.resolveIsdsNotSent).not.toHaveBeenCalled()
    expect(vm.recoveryModalOpen).toBe(false)
  })

  it('po návratu z SSO vyhledá původní přiznání mimo první stránku a obnoví pouze ověření', async () => {
    const item = uncertainReturn()
    m.takeSsoStepUpReturn.mockReturnValueOnce({ detail: 'recovery:isds_not_sent:1:1:77:5:1103', token: 'synthetic' })
    const { wrapper } = await mountWith(item)
    const vm = wrapper.vm as any
    expect(m.list).toHaveBeenCalledWith(expect.objectContaining({ submission_id: item.id, offset: 0 }))
    expect(vm.recoveryModalOpen).toBe(true)
    expect(vm.recoverySsoContext).toBe('tax-submissions:recovery:isds_not_sent:1:1:77:5:1103')
    expect(vm.recoveryPasskeyToken).toBe('synthetic')
    expect(vm.recoveryVerified).toBe(false)
    expect(vm.recoveryNote).toBe('')
    vm.recoveryModalOpen = false
    await flushPromises()
    expect(vm.recoveryPasskeyToken).toBe('')
    expect(vm.ssoProof).toBe('')
  })

  it.each(['1:1:77:6:1103', '1:1:78:5:1103', '2:1:77:5:1103', '1:2:77:5:1103', '1103'])(
    'nepoužije ověření SSO pro jinou či neurčenou zprávu %s', async context => {
      m.takeSsoStepUpReturn.mockReturnValueOnce({ detail: 'recovery:isds_not_sent:' + context, token: 'synthetic' })
      const { wrapper } = await mountWith(uncertainReturn())
      const vm = wrapper.vm as any
      expect(vm.recoveryModalOpen).toBe(false)
      expect(vm.recoveryPasskeyToken).toBe('')
    },
  )

  it.each(['ready', 'sent', 'send_uncertain', 'failed', 'cancelled', 'delivered', 'sending'] as const)(
    'i při stavu %s je dostupné XML a ruční načtení na portálu', async state => {
      m.canWrite = false
      const item = submission({ form_code: 'dpfdp7', validation_status: 'failed', isds_dispatch: dispatch(state) })
      const { wrapper } = await mountWith(item)
      expect(wrapper.get('[data-test="income-tax-xml-1103"]').attributes('href')).toBe('/api/reports/submissions/1103/xml')
      const vm = wrapper.vm as any
      vm.toggleDetail(item)
      await flushPromises()
      expect(wrapper.get('[data-test="income-tax-xml"]').attributes('href')).toBe('/api/reports/submissions/1103/xml')
      expect(wrapper.get('[data-test="income-tax-portal"]').attributes('href')).toMatch(/^https:\/\/adisspr\.mfcr\.cz\/.+nacteni_souboru\.faces$/)
    },
  )

  it('při doručence bez času odkáže na konkrétní odchozí zprávu a nenabízí opakované odeslání', async () => {
    const item = submission({ form_code: 'dppd10', isds_dispatch: {
      ...dispatch('cancelled'), sent_at_required: true, external_message_id: 'DM-12',
    } })
    const { wrapper, vm } = await mountWith(item)
    const page = wrapper.vm as any
    page.toggleDetail(item)
    await flushPromises()
    expect(vm.canSendIsds(item)).toBe(false)
    expect(vm.canHandoff(item)).toBe(false)
    expect(wrapper.get('[data-test="isds-missing-time"]').text()).toContain('reports.submissions.isds.sent_at_missing')
    expect(page.isdsOutboxLink(item.isds_dispatch)).toBe('/admin/databox?tab=outbox&outbox=501&income_tax=1')
  })

  it('uzavření zprávy určuje server a klient ani čtenář ho nedostane', async () => {
    const open = submission({ form_code: 'dppdp9', isds_dispatch: { ...dispatch('sending'), not_sent_resolvable: true } })
    const can = async (item: TaxSubmission) => ((await mountWith(item)).vm as any).canResolveIsdsDispatch(item) as boolean
    expect(await can(open)).toBe(true)
    expect(await can(submission({ form_code: 'dppdp9', isds_dispatch: dispatch('send_uncertain') }))).toBe(false)
    m.canWrite = false
    expect(await can(open)).toBe(false)
    m.canWrite = true
    m.isClientRole = true
    expect(await can(open)).toBe(false)
  })

  it('zpráva čekající na schválení nabídne návrat do datové schránky místo nového odeslání', async () => {
    m.gatewayStartTax.mockReset().mockResolvedValue({ redirect_url: 'https://datovka.example.test/koncept' })
    const item = submission({ form_code: 'dppdp9', isds_dispatch: { ...dispatch('sending'), id: 77, gateway_resumable: true, gateway_user_id: 1 } })
    const { wrapper, vm } = await mountWith(item)
    expect(vm.canSendIsds(item)).toBe(false)
    ;(wrapper.vm as any).toggleDetail(item)
    await flushPromises()
    const action = (wrapper.vm as any).submissionActions.find((a: { key: string }) => a.key === 'isds_resume')
    expect(action.show).toBe(true)
    await action.run()
    expect(m.gatewayStartTax).toHaveBeenCalledWith(77)
    expect(m.navigateFullPage).toHaveBeenCalledWith('https://datovka.example.test/koncept')

    item.isds_dispatch!.gateway_user_id = 2
    const other = (await mountWith(item)).wrapper
    ;(other.vm as any).toggleDetail(item)
    await flushPromises()
    expect((other.vm as any).submissionActions.find((a: { key: string }) => a.key === 'isds_resume').show).toBe(false)
  })

  it.each([false, true])('klient s právem odesílání %s nenačítá interní zprávy FÚ', async canWrite => {
    m.isClientRole = true
    m.canWrite = canWrite
    const item = submission({ isds_dispatch: dispatch('sent') })
    const { wrapper } = await mountWith(item)
    ;(wrapper.vm as any).toggleDetail(item)
    await flushPromises()
    expect(m.isdsInbox).not.toHaveBeenCalled()
    expect(wrapper.text()).not.toContain('reports.submissions.isds.inbox_title')
    expect(wrapper.text()).not.toContain('reports.submissions.isds.open_outbox')
  })

  it('uzavřenou zprávu s doloženým číslem neukazuje jako selhání', async () => {
    const proven = { ...dispatch('failed'), external_message_id: 'DM-1' }
    const { vm } = await mountWith(submission({ form_code: 'dppdp9', status: 'submitted', isds_dispatch: proven }))
    expect(vm.isdsStateLabel(proven)).toContain('state_proven')
    expect(vm.isdsStateClass(proven)).toContain('success')
    const failed = { ...dispatch('failed'), external_message_id: null }
    expect(vm.isdsStateLabel(failed)).toContain('state_failed')
    expect(vm.isdsStateClass(failed)).toContain('danger')
  })

  it.each(['failed', 'cancelled'] as const)('přiznání s doloženým odesláním (%s) znovu odeslat nenabízí, bez dokladu ano', async (state) => {
    m.credentials.mockResolvedValue([{ id: 7, label: 'Podpis', enabled_for_supplier: true, valid_now: true }])
    const proven = submission({ form_code: 'dppdp9', isds_dispatch: { ...dispatch(state), external_message_id: 'DM-1' } })
    const { wrapper, vm } = await mountWith(proven)
    expect(vm.canSendIsds(proven)).toBe(false)
    expect(vm.canHandoff(proven)).toBe(false)
    expect(vm.canOfferDirectActions(proven)).toBe(false)
    expect(wrapper.find('[data-test="isds-send-1103"]').exists()).toBe(false)

    const unproven = submission({ form_code: 'dppdp9', isds_dispatch: { ...dispatch(state), last_error_message: 'Chyba spojení' } })
    const open = await mountWith(unproven)
    expect(open.vm.canSendIsds(unproven)).toBe(true)
    expect(open.vm.canHandoff(unproven)).toBe(true)
    expect(open.vm.canOfferDirectActions(unproven)).toBe(true)
    expect(open.wrapper.find('[data-test="isds-send-1103"]').exists()).toBe(true)
    if (state === 'failed') expect(open.wrapper.text()).toContain('Chyba spojení')
  })

  function cachedHandoff(form_code: string, external_message_id: string | null = null, consumed = false) {
    const expiresAt = new Date(NOW.getTime() + 600_000).toISOString()
    const url = 'https://adisspr.mfcr.cz/dpr/idpr_epo/epo2/formular?x=synthetic'
    const attempt: EpoAttempt = {
      id: 25, channel: 'epo_assisted', status: 'awaiting_confirmation', epo_environment: 'production',
      requested_at: NOW.toISOString(), updated_at: NOW.toISOString(), handoff_expires_at: expiresAt,
      request_sha256: 'a'.repeat(64), signing_credential_id: null, signing_fingerprint: null, response_http_status: null,
      test_passed: null, test_messages: [], tested_at: null, error_code: null, error_message: null, requested_by: 1,
      submitted_at: null, remote_submission_ref: null, remote_status: null, last_status_at: null, confirmed_at: null,
      poll_count: 0, next_poll_at: null, status_query_available: false, refresh_available: false, confirmation_recovery_available: false,
      resolution_code: null, resolution_note: null, resolved_by: null, resolved_at: null,
    }
    const item = submission({
      form_code, isds_dispatch: { ...dispatch('failed'), external_message_id },
      xml_sha256: attempt.request_sha256, attempts: [attempt],
    })
    saveEpoHandoffLinks(localStorage, 1, 1, { [item.id]: {
      url, expiresAt, attemptId: attempt.id, xmlSha256: item.xml_sha256,
      ...(consumed ? { consumedAt: NOW.toISOString() } : {}),
    } })
    return { item, url }
  }

  it.each([
    ['dppdp9', 'DM-1', false, false], ['dppd10', 'DM-1', false, false], ['dpfdp5', 'DM-1', false, false], ['dpfdp7', 'DM-1', false, false],
    ['dppdp9', null, true, false], ['dphkh1', 'DM-1', true, false],
    ['dppdp9', 'DM-1', false, true], ['dppdp9', null, false, true],
  ] as const)('uložený odkaz do EPO: %s, číslo zprávy %s, nabídnout %s, už otevřený %s', async (form_code, external_message_id, offered, consumed) => {
    m.credentials.mockResolvedValue([{ id: 7, label: 'Podpis', enabled_for_supplier: true, valid_now: true }])
    const { item } = cachedHandoff(form_code, external_message_id, consumed)
    const open = vi.spyOn(window, 'open').mockReturnValue(null)
    try {
      const { wrapper } = await mountWith(item)
      const vm = wrapper.vm as any
      vm.toggleDetail(item)
      await flushPromises()
      const shown = (vm.submissionActions as Array<{ key: string; show?: boolean }>).filter(a => a.show !== false).map(a => a.key)
      const send = ['submit_direct', 'run_test', 'continue_epo', 'handoff', 'isds_send']
      if (offered) expect(shown).toContain('continue_epo')
      else if (external_message_id) expect(shown.filter(key => send.includes(key))).toEqual([])
      expect(wrapper.text().includes('reports.submissions.continue_epo')).toBe(offered)
      expect(vm.handoffLinks[item.id]?.attemptId).toBe(25)
      expect(wrapper.text().includes('reports.submissions.handoff_stale_title')).toBe(consumed && external_message_id === null)
      await vm.openPendingHandoff(item)
      expect(m.checkHandoff).toHaveBeenCalledTimes(offered && form_code !== 'dphkh1' ? 1 : 0)
      if (offered && form_code !== 'dphkh1') expect(vm.handoffLinks[item.id]?.consumedAt).toBeUndefined()
      expect(open).toHaveBeenCalledTimes(offered ? 1 : 0)
    } finally {
      open.mockRestore()
      localStorage.clear()
    }
  })

  it.each(['ready', 'rejected', 'offline', 'expired', 'changed'] as const)('před obnovením EPO ověří i ostatní kopie XML na serveru (%s)', async state => {
    const { item, url } = cachedHandoff('dpfdp5')
    const popup = { close: vi.fn(), location: { replace: vi.fn() } }
    const open = vi.spyOn(window, 'open').mockReturnValue(popup as unknown as Window)
    if (state === 'rejected') m.checkHandoff.mockRejectedValueOnce({ response: { status: 409 } })
    if (state === 'offline') m.checkHandoff.mockRejectedValueOnce(new Error('offline'))
    const { wrapper } = await mountWith(item)
    const vm = wrapper.vm as any
    const navigation = vm.openPendingHandoff(item)
    if (state === 'changed') m.supplierId = 2
    if (state === 'expired') vi.setSystemTime(new Date(NOW.getTime() + 600_001))
    await vm.openPendingHandoff(item)
    await navigation
    expect(m.checkHandoff).toHaveBeenCalledTimes(1)
    expect(m.checkHandoff).toHaveBeenCalledWith(item.id, 25)
    expect(open).toHaveBeenCalledWith('', '_blank')
    if (state === 'ready') {
      expect(popup.location.replace).toHaveBeenCalledWith(url)
      expect(vm.handoffLinks[item.id].consumedAt).toBeTruthy()
    } else {
      expect(popup.location.replace).not.toHaveBeenCalled()
      expect(popup.close).toHaveBeenCalledOnce()
      expect(vm.handoffLinks[item.id].consumedAt).toBeFalsy()
    }
  })

  it('interní čtenář nadále vidí zprávy FÚ', async () => {
    m.canWrite = false
    const item = submission({ isds_dispatch: dispatch('sent') })
    const { wrapper } = await mountWith(item)
    ;(wrapper.vm as any).toggleDetail(item)
    await flushPromises()
    expect(m.isdsInbox).toHaveBeenCalledWith(item.id)
    expect(wrapper.text()).toContain('reports.submissions.isds.inbox_title')
  })

  it('nabídne datovku vedle EPO u podporovaného výkazu', async () => {
    const item = submission()
    const { wrapper, vm } = await mountWith(item)

    expect(vm.canSendIsds(item)).toBe(true)
    expect(vm.canHandoff(item)).toBe(true)
    expect(wrapper.find('[data-test="isds-send-1103"]').text()).toContain('reports.submissions.isds.send')
  })

  it('zprávu ve frontě nabídne dokončit a EPO schová', async () => {
    const item = submission({ isds_dispatch: dispatch('ready') })
    const { wrapper, vm } = await mountWith(item)

    expect(vm.canSendIsds(item)).toBe(true)
    expect(vm.isdsSendLabel(item)).toBe('reports.submissions.isds.finish_send')
    expect(vm.canHandoff(item)).toBe(false)
    expect(vm.canOfferDirectActions(item)).toBe(false)
    expect(wrapper.find('[data-test="isds-state-1103"]').text()).toContain('reports.submissions.isds.state_ready')
  })

  it('odeslanou zprávu znovu neposílá a ukáže její ID', async () => {
    const item = submission({ isds_dispatch: dispatch('sent') })
    const { wrapper, vm } = await mountWith(item)

    expect(vm.canSendIsds(item)).toBe(false)
    expect(vm.canHandoff(item)).toBe(false)
    expect(wrapper.find('[data-test="isds-send-1103"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="isds-state-1103"]').text()).toContain('9000001')
  })

  it('po zrušené zprávě je EPO zase volné', async () => {
    const item = submission({ isds_dispatch: dispatch('cancelled') })
    const { vm } = await mountWith(item)

    expect(vm.canHandoff(item)).toBe(true)
    expect(vm.canSendIsds(item)).toBe(true)
  })

  it('kontrola v EPO neblokuje datovku, nejisté odeslání ano', async () => {
    const { vm } = await mountWith(submission())
    const assisted = {
      id: 9,
      channel: 'epo_assisted',
      status: 'awaiting_confirmation',
      epo_environment: 'production',
      requested_at: NOW.toISOString(),
      updated_at: NOW.toISOString(),
      handoff_expires_at: new Date(NOW.getTime() + 10 * 60_000).toISOString(),
    } as EpoAttempt

    expect(vm.canSendIsds(submission({ form_code: 'ossei1' }))).toBe(false)
    expect(vm.canSendIsds(submission({ validation_status: 'failed' }))).toBe(false)
    expect(vm.canSendIsds(submission({ status: 'submitted' }))).toBe(false)
    expect(vm.canSendIsds(submission({ attempts: [assisted] }))).toBe(true)
    expect(vm.canSendIsds(submission({ form_code: 'dppdp9', attempts: [assisted] }))).toBe(true)
    expect(vm.canSendIsds(submission({ attempts: [assisted, { ...assisted, id: 8, channel: 'epo_direct', status: 'uncertain' }] }))).toBe(false)
  })

  it('mzdová vyúčtování datovkou nikdy', async () => {
    const item = submission({ form_code: 'dpzvd6' })
    const { vm } = await mountWith(item, 'payroll')

    expect(vm.canSendIsds(item)).toBe(false)
    expect(vm.canSendIsds(submission())).toBe(false)
  })
})
