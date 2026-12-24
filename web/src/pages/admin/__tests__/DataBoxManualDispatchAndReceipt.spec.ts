import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import type { DataBoxCredential, InboxMessage, OutboxSubmission } from '@/api/dataBox'

/**
 * Ruční cesta: aplikace podání připraví, člověk ho odešle ze své datové
 * schránky a přinese zpátky doručenku.
 *
 * Co tenhle test hlídá:
 *   1. u připraveného podání je vidět KONKRÉTNÍ postup, ne obecná nápověda,
 *   2. spisová značka je v postupu vidět — bez ní se doručenka nespáruje sama,
 *   3. připojená doručenka se NIKDY netváří jako ověřená,
 *   4. nespárovaná doručenka je vidět a nabízí kandidáty místo prázdna.
 */

const m = vi.hoisted(() => ({
  credentials: vi.fn(),
  recipients: vi.fn(),
  outbox: vi.fn(),
  inbox: vi.fn(),
  mobileKeyProfile: vi.fn(),
  unmatchedReceipts: vi.fn(),
  receiptCandidates: vi.fn(),
  matchReceipt: vi.fn(),
  markSentManually: vi.fn(),
  downloadReceiptsBatch: vi.fn(),
  downloadReceiptsBatchWithPassword: vi.fn(),
  choices: vi.fn().mockResolvedValue([]),
  toastSuccess: vi.fn(),
  toastError: vi.fn(),
  toastInfo: vi.fn(),
}))

vi.mock('@/api/dataBox', () => ({
  dataBoxApi: {
    credentials: m.credentials,
    recipients: m.recipients,
    outbox: m.outbox,
    browseInbox: m.inbox,
    mobileKeyProfile: m.mobileKeyProfile,
    unmatchedReceipts: m.unmatchedReceipts,
    receiptCandidates: m.receiptCandidates,
    matchReceipt: m.matchReceipt,
    markSentManually: m.markSentManually,
    downloadReceiptsBatch: m.downloadReceiptsBatch,
    downloadReceiptsBatchWithPassword: m.downloadReceiptsBatchWithPassword,
  },
}))

vi.mock('@/api/isdsAccess', () => ({ isdsAccessApi: { choices: m.choices } }))

vi.mock('vue-router', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-router')>()),
  useRoute: () => ({ query: {} }),
  useRouter: () => ({ replace: vi.fn() }),
}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ locale: { value: 'cs' }, t: (key: string) => key }) }))
vi.mock('@/composables/useFormat', () => ({ formatUtcDateTime: (value: string) => value }))
vi.mock('@/api/errors', () => ({ apiErrorMessage: (e: unknown) => String(e) }))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: m.toastSuccess, error: m.toastError, info: m.toastInfo }),
}))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ currentSupplier: { company_name: 'Testovací firma' } }),
}))

vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: () => false, submissionTestEnvironmentAllowed: false }) }))

import DataBox from '../DataBox.vue'

const credential: DataBoxCredential = {
  id: 1,
  supplier_id: 1,
  environment: 'production',
  channel: 'isds',
  label: 'Naše schránka',
  box_id: 'abcdefg',
  auth_mode: 'certificate',
  credential_id: null,
  credential_label: null,
  credential_subject: null,
  credential_missing: false,
  certificate_fingerprint: null,
  certificate_valid_to: null,
  last_verified_at: null,
  inbox_polling_enabled: false,
  inbox_polling_enabled_at: null,
  inbox_polling_enabled_by: null,
}

function submission(overrides: Partial<OutboxSubmission> = {}): OutboxSubmission {
  return {
    id: 10,
    environment: 'production',
    channel: 'isds',
    dispatch_mode: 'channel',
    agenda_code: 'DPHDP3',
    recipient_id: 1,
    recipient_box_id: 'zzzzzzz',
    subject: 'Přiznání k DPH',
    artifact_kind: 'tax_submission',
    artifact_id: 5,
    artifact_filename: 'dphdp3.xml',
    dispatch_state: 'ready',
    acceptance_state: 'unknown',
    acceptance_evidence_kind: null,
    acceptance_note: null,
    correlation_reference: 'DPHDP3-20260815-ABCDEF',
    external_message_id: null,
    artifact_validation_status: null,
    recipient_box_verified_at: null,
    receipt_document_id: null,
    receipt_signature_status: 'unverified',
    receipt_matched_by: null,
    receipt_inbox_message_id: null,
    receipt_attached_at: null,
    confirmed_by: null,
    confirmed_at: null,
    sent_at: null,
    delivered_at: null,
    accepted_at: null,
    rejected_at: null,
    last_error_code: null,
    last_error_message: null,
    row_version: 1,
    created_at: '2026-08-15 08:00:00',
    ...overrides,
  }
}

function receipt(overrides: Partial<InboxMessage> = {}): InboxMessage {
  return {
    id: 77,
    external_message_id: '9900001',
    sender_box_id: 'abcdefg',
    sender_name: 'Naše firma',
    subject: 'Přiznání k DPH',
    sender_ident: null,
    classification: 'delivery_receipt',
    matched_outbox_id: null,
    document_id: 500,
    signature_status: 'unverified',
    delivered_at: '2026-08-15 10:00:00',
    accepted_at: null,
    fetched_at: '2026-08-15 10:05:00',
    hidden_at: null,
    hidden_by: null,
    local_content_state: 'available',
    local_content_purged_at: null,
    local_content_purged_by: null,
    lifecycle_row_version: 1,
    ...overrides,
  }
}

async function mountWith(
  rows: OutboxSubmission[],
  unmatched: InboxMessage[] = [],
  mobileProfile: { saved: boolean; username: string | null; environment: string } = {
    saved: false,
    username: null,
    environment: 'production',
  },
) {
  m.credentials.mockResolvedValue([credential])
  m.recipients.mockResolvedValue([])
  m.outbox.mockResolvedValue({ items: rows, total: rows.length })
  m.inbox.mockResolvedValue({ items: [], state: null })
  m.unmatchedReceipts.mockResolvedValue(unmatched)
  m.mobileKeyProfile.mockResolvedValue(mobileProfile)

  const wrapper = mount(DataBox, { global: { stubs: { EmptyState: true } } })
  await flushPromises()
  await wrapper.findAll('nav button')[1].trigger('click')
  return wrapper
}

describe('DataBox — ruční odeslání a doručenka', () => {
  it('u připraveného podání ukáže konkrétní postup i se spisovou značkou', async () => {
    const wrapper = await mountWith([submission()])

    const text = wrapper.text()
    expect(text).toContain('databox.manual.title')
    expect(text).toContain('databox.manual.step4')
    // První krok říká „stáhněte si podklad" a ten podklad musí jít stáhnout
    // rovnou odsud — jinak by ho účetní hledala v dokumentech a mohla
    // přiložit jiný soubor, než na který zní spisová značka.
    const podklad = wrapper.find('[data-test="outbox-artifact-download-step"]')
    expect(podklad.exists()).toBe(true)
    expect(podklad.text()).toContain('dphdp3.xml')
    // Bez značky se doručenka nespáruje sama — musí být vidět, ne schovaná.
    expect(text).toContain('DPHDP3-20260815-ABCDEF')
  })

  it('nabídne „označit jako odesláno“ i nahrání doručenky', async () => {
    const wrapper = await mountWith([submission()])

    const text = wrapper.text()
    expect(text).toContain('databox.outbox.markSent')
    expect(text).toContain('databox.outbox.uploadReceipt')
  })

  it('po klepnutí na „označit jako odesláno“ si vyžádá ID zprávy', async () => {
    const wrapper = await mountWith([submission()])
    const button = wrapper.findAll('button').find(b => b.text().includes('databox.outbox.markSent'))
    await button!.trigger('click')

    expect(wrapper.text()).toContain('databox.outbox.messageIdLabel')
    expect(wrapper.text()).toContain('databox.outbox.messageIdHint')
  })

  it.each([
    [true, 'databox.outbox.provenValidationFailed'],
    [false, 'databox.outbox.validationFailed'],
  ])('po zápisu čísla zprávy s vadným podkladem u uzavřeného přiznání (%s) neradí podat ho znovu', async (closed, message) => {
    const row = submission({ dispatch_state: 'failed', resend_blocked: closed })
    const wrapper = await mountWith([row])
    m.outbox.mockResolvedValue({ items: [{ ...row, dispatch_state: closed ? 'failed' : 'sent', external_message_id: 'DM-1' }], total: 1 })
    m.markSentManually.mockResolvedValue({ row, recorded: true, validation: { status: 'failed', checked: true, errors: [] } })
    m.toastError.mockClear()
    const vm = wrapper.vm as any
    vm.markSentMessageId = 'DM-1'
    await vm.submitMarkSent(row)
    expect(m.markSentManually).toHaveBeenCalledWith(row.id, 'DM-1')
    expect(m.toastError.mock.calls).toEqual([[message]])
  })

  it('u připojené doručenky říká nahlas, že podpis neověřuje', async () => {
    const wrapper = await mountWith([
      submission({
        dispatch_state: 'delivered',
        dispatch_mode: 'manual',
        external_message_id: '9900001',
        sent_at: '2026-08-15 09:00:00',
        delivered_at: '2026-08-15 10:00:00',
        receipt_document_id: 500,
        receipt_matched_by: 'correlation_reference',
        receipt_attached_at: '2026-08-15 10:05:00',
        artifact_validation_status: 'skipped',
      }),
    ])

    const text = wrapper.text()
    expect(text).toContain('databox.outbox.receiptAttached')
    expect(text).toContain('databox.outbox.receiptUnverified')
    // A pořád platí: doručeno není vyřízeno.
    expect(text).toContain('databox.acceptance.unknown')
    expect(text).not.toContain('databox.acceptance.accepted')
  })

  it('nespárovanou doručenku ukáže a nabídne k ní kandidáty', async () => {
    m.receiptCandidates.mockResolvedValue([
      {
        id: 10,
        subject: 'Přiznání k DPH',
        agenda_code: 'DPHDP3',
        recipient_box_id: 'zzzzzzz',
        dispatch_state: 'sent',
        correlation_reference: 'DPHDP3-20260815-ABCDEF',
        created_at: '2026-08-15 08:00:00',
        reasons: ['recipient_box'],
      },
    ])
    const wrapper = await mountWith([submission()], [receipt()])

    expect(wrapper.text()).toContain('databox.receipts.title')
    expect(wrapper.text()).toContain('9900001')

    const button = wrapper.findAll('button').find(b => b.text().includes('databox.receipts.showCandidates'))
    await button!.trigger('click')
    await flushPromises()

    expect(m.receiptCandidates).toHaveBeenCalledWith(77)
    expect(wrapper.text()).toContain('databox.receipts.assign')
    expect(wrapper.text()).toContain('databox.receipts.reasons.recipient_box')
  })

  /**
   * Zdravotní pojišťovna na podání nikdy neodpoví — dodejka je jediný důkaz,
   * který kdy vznikne. `dmID` aplikace zná, takže si o ni umí říct sama a
   * účetní nemusí exportovat ZFO z portálu datovky.
   *
   * Stahuje se HROMADNĚ z jednoho místa dole: přihlášení do schránky je
   * potvrzení v mobilu a dělat ho zvlášť u každé zprávy znamená, že to účetní
   * po uzávěrce přestane dělat.
   */
  it('nabídne hromadné stažení doručenek, když je co stahovat', async () => {
    m.downloadReceiptsBatch.mockResolvedValue({
      attached: 1,
      pending: 0,
      failed: 0,
      items: [{
        outbox_id: 10,
        subject: 'Přiznání k DPH',
        status: 'matched',
        message: 'Doručenka je připojená k podání.',
      }],
    })
    const wrapper = await mountWith([
      submission({
        dispatch_state: 'sent',
        dispatch_mode: 'manual',
        external_message_id: '9900001',
        sent_at: '2026-08-15 09:00:00',
        artifact_validation_status: 'skipped',
      }),
    ])

    const block = wrapper.find('[data-test="outbox-receipts-batch"]')
    expect(block.exists()).toBe(true)
    expect(block.text()).toContain('databox.outbox.receiptsBatch.waiting')
    // Všechny čtyři cesty přihlášení, ne jenom Mobilní klíč.
    for (const method of ['mobile_key', 'password', 'sms', 'certificate']) {
      expect(block.text()).toContain(`databox.inbox.auth.${method}.title`)
    }

    // Firma má uložený certifikát, takže tahle cesta jde spustit rovnou.
    await block.findAll('input[type="radio"]')[3].setValue()
    await wrapper.get('[data-test="outbox-receipts-batch-submit"]').trigger('click')
    await flushPromises()

    expect(m.downloadReceiptsBatch).toHaveBeenCalledWith('production')
    const result = wrapper.find('[data-test="outbox-receipts-batch-result"]')
    expect(result.exists()).toBe(true)
    expect(result.text()).toContain('Doručenka je připojená k podání.')
    // Ruční nahrání u řádku zůstává vedle jako záloha, ne náhrada.
    expect(wrapper.text()).toContain('databox.outbox.uploadReceipt')
  })

  it('doručenky stáhne uloženým přístupem až po potvrzení účtu', async () => {
    m.choices.mockResolvedValueOnce([{ id: 83, label: 'Kancelář', box_id: 'abcdefg', scope: 'shared', method: 'password' }])
    m.downloadReceiptsBatchWithPassword.mockResolvedValue({ attached: 0, pending: 1, failed: 0, items: [] })
    const wrapper = await mountWith([
      submission({ dispatch_state: 'sent', external_message_id: '9900001', sent_at: '2026-08-15 09:00:00' }),
    ])
    await flushPromises()

    const block = wrapper.get('[data-test="outbox-receipts-batch"]')
    await block.get('input[type="radio"][value="saved"]').setValue(true)
    await block.get('[data-test="isds-saved-access-select"]').setValue('83')
    const submit = block.get('[data-test="outbox-receipts-batch-submit"]')
    expect(submit.attributes('disabled')).toBeDefined()
    await block.get('[data-test="isds-saved-access-confirm"]').setValue(true)
    await submit.trigger('click')
    await flushPromises()

    expect(m.choices).toHaveBeenCalledWith('production', 'receipts')
    expect(m.downloadReceiptsBatchWithPassword).toHaveBeenCalledWith('production', { access_id: 83, authorized: true })
  })

  /**
   * Uložený přístup do schránky je jeden na firmu, uživatele a prostředí.
   * Nechat pole prázdné jen v dávce doručenek vypadá, že tam uložený přístup
   * neplatí, a účetní ho opisuje znovu.
   */
  it('předvyplní uložené uživatelské jméno i v dávce doručenek', async () => {
    const wrapper = await mountWith(
      [submission({
        dispatch_state: 'sent',
        external_message_id: '1752953337',
        sent_at: '2026-08-15 09:00:00',
      })],
      [],
      { saved: true, username: 'vpte4i', environment: 'production' },
    )

    const block = wrapper.get('[data-test="outbox-receipts-batch"]')
    const username = block.get('[data-test="outbox-receipts-batch-username"]')
    expect((username.element as HTMLInputElement).value).toBe('vpte4i')
    // Že se uložený přístup opravdu použije, říká i věta pod polem. Její text
    // se tu neověřuje: `t` je v testu nahrazené a interpolaci nedělá, takže by
    // se kontroloval překlad, ne chování.
    expect(block.find('[data-test="outbox-receipts-batch-saved-credential"]').exists())
      .toBe(true)
  })

  /** Bez `dmID` není ISDS na co se zeptat — blok se nesmí nabízet. */
  it('bez ID odeslané zprávy hromadné stažení nenabídne', async () => {
    const wrapper = await mountWith([submission({ dispatch_state: 'sent' })])

    expect(wrapper.find('[data-test="outbox-receipts-batch"]').exists()).toBe(false)
  })

  /** Zpráva, která doručenku už má, do dávky nepatří — a blok pak nemá co dělat. */
  it('u zprávy s doručenkou hromadné stažení nenabídne', async () => {
    const wrapper = await mountWith([
      submission({
        dispatch_state: 'delivered',
        external_message_id: '9900001',
        sent_at: '2026-08-15 09:00:00',
        receipt_document_id: 500,
      }),
    ])

    expect(wrapper.find('[data-test="outbox-receipts-batch"]').exists()).toBe(false)
  })

  it('u ručně odeslaného podání bez doručenky řekne, že se na ni čeká', async () => {
    const wrapper = await mountWith([
      submission({
        dispatch_state: 'sent',
        dispatch_mode: 'manual',
        external_message_id: '9900001',
        sent_at: '2026-08-15 09:00:00',
        artifact_validation_status: 'skipped',
      }),
    ])

    expect(wrapper.text()).toContain('databox.outbox.manualDispatch')
    expect(wrapper.text()).toContain('databox.outbox.uploadReceipt')
  })
})
