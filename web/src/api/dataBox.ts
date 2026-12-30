import { api } from './client'
import type { IsdsDirectAccess, IsdsStoredAccess } from './isdsAccess'
import { downloadApiFile } from '@/utils/downloadFile'

/**
 * Datová schránka jako průřezový kanál podání.
 *
 * Není to mzdová odbočka: touhle cestou jde odeslat přiznání k DPH, kontrolní
 * i souhrnné hlášení, DPPO i přehledy zdravotním pojišťovnám.
 */

/** Doprava — co víme o cestě zprávy k příjemci. */
export type DispatchState =
  | 'ready'
  | 'sending'
  | 'send_uncertain'
  | 'sent'
  | 'delivered'
  | 'failed'
  | 'cancelled'

/**
 * Vyřízení — co o podání rozhodl ÚŘAD.
 *
 * ⚠️ Samostatná osa schválně. Datová schránka vrací doručenku, tedy důkaz
 * o DORUČENÍ, ne o zpracování; `acceptance_state` proto u ISDS podání zůstává
 * `unknown` i poté, co je `dispatch_state` `delivered`. Kdo obě osy v UI slije,
 * vyrobí podání, které se tváří jako přijaté, aniž o něm úřad rozhodl.
 */
export type AcceptanceState = 'unknown' | 'accepted' | 'rejected'

export type AcceptanceEvidence = 'epo_protocol' | 'agency_protocol_message' | 'manual_confirmation'

export type RecipientKind = 'tax_office' | 'cssz' | 'health_insurer' | 'other'

export type InboxClassification =
  | 'delivery_receipt'
  | 'cssz_protocol'
  | 'health_insurer_response'
  | 'tax_office_response'
  | 'unclassified'

export interface DataBoxCredential {
  id: number
  supplier_id: number
  environment: 'production' | 'test'
  channel: 'isds'
  label: string
  box_id: string
  auth_mode: 'certificate'
  /** Odkaz do sdíleného trezoru certifikátů; `null` = vlastní kopie v řádku. */
  credential_id: number | null
  credential_label: string | null
  credential_subject: string | null
  /** Odkaz vede do prázdna — certifikát někdo z trezoru smazal. */
  credential_missing: boolean
  /** U navázaného řádku přichází z trezoru, ne z kopie — proto jedna platnost. */
  certificate_fingerprint: string | null
  certificate_valid_to: string | null
  last_verified_at: string | null
  /** Legacy projekce; automatické vybírání není podporované a hodnota zůstává false. */
  inbox_polling_enabled: boolean
  inbox_polling_enabled_at: string | null
  inbox_polling_enabled_by: number | null
}

/**
 * Certifikát ze sdíleného trezoru, jak ho vidí nabídka. Pouze metadata —
 * soukromý klíč ani heslo se přes API nikdy nevrací.
 */
export interface SharedCertificateOption {
  id: number
  label: string
  subject: string | null
  fingerprint: string | null
  valid_from: string | null
  valid_to: string | null
  expired: boolean
  valid_now: boolean
}

export interface DataBoxArchiveFolder {
  id: number
  parent_id: number | null
  name: string
}

export interface DataBoxInboxStorageSetting {
  supplier_id: number
  channel: 'isds'
  environment: 'production' | 'test'
  base_folder_id: number
  row_version: number
  updated_by: number | null
  created_at: string
  updated_at: string
}

export interface DataBoxInboxStorageSettings {
  items: DataBoxInboxStorageSetting[]
  folders: DataBoxArchiveFolder[]
}

export interface SubmissionRecipient {
  id: number
  supplier_id: number | null
  code: string
  name: string
  business_id: string | null
  address: string | null
  kind: RecipientKind
  isds_box_id: string | null
  source_url: string | null
  source_note: string | null
  is_active: boolean
  is_system: boolean
  /** Číselník smí být prázdný — u finančních úřadů doklad nemáme a nehádáme. */
  has_box_id: boolean
  verified_in_isds_at: string | null
}

/**
 * Jak podání opustilo aplikaci.
 *
 * `manual` = odeslal ho člověk ze své vlastní datové schránky. Není to nouzový
 * režim: strojové napojení na ISDS nasazené není, takže tohle je dnes běžná
 * cesta a UI podle ní musí uživateli říct, co má udělat.
 */
export type DispatchMode = 'channel' | 'manual'

/**
 * Čím se doručenka spárovala s podáním.
 *
 * `correlation_reference` a `external_message_id` jsou PŘESNÉ identifikátory —
 * podle nich se páruje automaticky. `manual` znamená, že vazbu potvrdil člověk;
 * nic slabšího automat nepoužije, protože špatně přiřazená doručenka tvrdí něco
 * o podání, o kterém nic neví.
 */
export type ReceiptMatchedBy =
  | 'correlation_reference'
  | 'external_message_id'
  | 'manual'
  /** Doručenku si vyžádala aplikace z ISDS podle dmID odeslané zprávy. */
  | 'isds_download'

export interface OutboxSubmission {
  id: number
  environment: 'production' | 'test'
  channel: 'epo' | 'isds'
  dispatch_mode: DispatchMode
  agenda_code: string
  recipient_id: number | null
  recipient_box_id: string | null
  isds_sender_box_id?: string | null
  subject: string
  artifact_kind: 'payroll_submission' | 'tax_submission' | 'document'
  artifact_id: number
  artifact_filename: string
  /** Druhá příloha téže zprávy (XML k PDF u zdravotní pojišťovny). */
  companion_filename?: string | null
  payroll_can_verify_not_sent?: boolean
  dispatch_state: DispatchState
  acceptance_state: AcceptanceState
  acceptance_evidence_kind: AcceptanceEvidence | null
  acceptance_note: string | null
  correlation_reference: string
  external_message_id: string | null
  artifact_validation_status: 'passed' | 'failed' | 'skipped' | null
  recipient_box_verified_at: string | null
  receipt_document_id: number | null
  /**
   * ⚠️ Vždycky `unverified`, dokud CMS podpis doručenky sami neověříme.
   * UI to musí říct nahlas — poctivé „nevíme" je lepší než falešná jistota.
   */
  receipt_signature_status: 'unverified' | 'trusted'
  receipt_matched_by: ReceiptMatchedBy | null
  receipt_inbox_message_id: number | null
  receipt_attached_at: string | null
  confirmed_by: number | null
  confirmed_at: string | null
  sent_at: string | null
  delivered_at: string | null
  accepted_at: string | null
  rejected_at: string | null
  last_error_code: string | null
  last_error_message: string | null
  row_version: number
  created_at: string
  /** Úřad výsledek zpracování neposílá, povinnost splňuje samo dodání do schránky. */
  settles_on_delivery?: boolean
  /**
   * Smí zrušená zpráva zmizet nadobro? Server ji doplňuje JEN u zrušených
   * řádků — jinde je `undefined`, protože se tam mazat nedá vůbec.
   *
   * Rozhoduje server, ne UI: kdyby si podmínku odvozoval frontend, tlačítko
   * by se nabídlo i tam, kde by mazání skončilo chybou.
   */
  deletable?: boolean
  /** Zpráva neprošla odesílací branou a znovu ji poslat nejde, podává se novým zařazením. */
  resend_blocked?: boolean
  sent_at_required?: boolean
  /** Odpověď na dohledání: zpráva mezi odeslanými není, ale nedokazuje to, že neodešla. */
  lookup?: 'found' | 'not_found'
  /** Proč se mazat nesmí — překládá se přes `databox.outbox.deleteBlocked.*`. */
  delete_blocked_reason?: OutboxDeleteBlockedReason | null
  /**
   * Stav PODKLADU, ze kterého zpráva vznikla.
   *
   * Zrušením odchozí zprávy podání nezmizí — pořád čeká na odeslání. Tohle je
   * jediné místo, kde se to na téhle obrazovce dá říct.
   */
  source_obligation?: OutboxSourceObligation | null
}

export type OutboxDeleteBlockedReason =
  | 'state'
  | 'sent'
  | 'receipt'
  | 'decided'
  | 'attempt'
  | 'gateway'
  | 'linked'

export interface OutboxSourceObligation {
  kind: 'payroll_submission' | 'tax_submission'
  status: string
  /** true = podání pořád čeká na odeslání, povinnost tedy není splněná. */
  pending: boolean
  agenda_code: string | null
  period: string | null
}

export interface OutboxAttempt {
  id: number
  attempt_no: number
  outcome: 'in_flight' | 'sent' | 'uncertain' | 'rejected' | 'failed'
  external_message_id: string | null
  error_code: string | null
  error_message: string | null
  started_at: string
  finished_at: string | null
}

export interface InboxMessage {
  id: number
  external_message_id: string
  sender_box_id: string | null
  sender_name: string | null
  subject: string | null
  sender_ident: string | null
  classification: InboxClassification
  matched_outbox_id: number | null
  /** Podání, ke kterému zpráva patří; vrací jen seznam příchozích zpráv. */
  matched_outbox_subject?: string | null
  matched_outbox_artifact_kind?: string | null
  matched_outbox_artifact_id?: number | null
  matched_payroll_submission_id?: number | null
  matched_payroll_period_start?: string | null
  document_id: number | null
  signature_status: 'unverified' | 'trusted'
  delivered_at: string | null
  accepted_at: string | null
  fetched_at: string
  hidden_at: string | null
  hidden_by: number | null
  local_content_state: 'available' | 'purging' | 'purged'
  local_content_purged_at: string | null
  local_content_purged_by: number | null
  lifecycle_row_version: number
  /** Rozhodný den doručení a čím je podložený — viz {@link DeliveryBasis}. */
  delivery_basis?: DeliveryBasis
  delivered_on?: string | null
  fiction_statutory_on?: string | null
  fiction_due_on?: string | null
  fiction_days?: number | null
  fiction_days_source?: 'ruleset' | 'statute' | null
  sender_is_public_authority?: boolean | null
  delivery_resolved_at?: string | null
  delivery_note?: string | null
  /** Kategorie zprávy (migrace 1982); starší instalace pole nevrací. */
  category_id?: number | null
  category_source?: 'auto' | 'rule' | 'manual' | null
  category_code?: InboxCategoryCode | null
  category_name?: string | null
  direction?: 'received' | 'sent' | null
  read_at?: string | null
  read_by?: number | null
  attachment_count?: number
  sender_ref_number?: string | null
  recipient_ref_number?: string | null
  recipient_ident?: string | null
}

export type InboxCategoryCode =
  | 'tax_office'
  | 'social_security'
  | 'health_insurance'
  | 'courts_enforcement'
  | 'public_authority'
  | 'business_partners'
  | 'isds_system'
  | 'own_submissions'
  | 'other'

export interface InboxCategory {
  id: number
  /** Systémová kategorie; `null` = vlastní kategorie uživatele. */
  code: InboxCategoryCode | null
  /** Vlastní název; `null` = výchozí překlad podle `code`. */
  name: string | null
  sort_order: number
  is_system: boolean
}

export type InboxRuleField = 'sender_box' | 'sender_name' | 'subject'

export interface InboxCategoryRule {
  id: number
  category_id: number
  match_field: InboxRuleField
  pattern: string
  origin: 'auto' | 'user'
  created_by: number | null
  created_at: string
}

export interface InboxCategoryOverview {
  categories: InboxCategory[]
  rules: InboxCategoryRule[]
}

export interface InboxBrowseParams {
  visibility?: 'active' | 'hidden' | 'all'
  q?: string
  category?: number
  sender?: string
  classification?: InboxClassification
  direction?: 'received' | 'sent'
  read?: 'read' | 'unread'
  attachments?: '1'
  sort?: 'delivered' | 'sender' | 'subject' | 'category'
  order?: 'asc' | 'desc'
  year?: number
  month?: number
  limit?: number
  offset?: number
}

export interface InboxBrowseResult {
  items: InboxMessage[]
  total: number
  years?: number[]
  limit: number
  offset: number
  state: InboxPollState | null
  /** Bez migrace 1982 server kategorie ani počty nevrací. */
  categories?: InboxCategory[]
  facets?: {
    categories: Array<{ category_id: number | null; count: number; unread: number }>
    directions: { received: number; sent: number }
    classifications: Partial<Record<InboxClassification, number>>
    unread: number
  }
  senders?: Array<{ box_id: string; name: string | null; count: number }>
}

/**
 * Čím je doručení podložené (§ 17 odst. 3 a 4 zák. 300/2008 Sb.).
 *
 * `pending` a `unknown` doručení NETVRDÍ — a nejsou totéž: `pending` znamená
 * „lhůta fikce běží", `unknown` znamená „nevíme". Ani jedno není „v pořádku".
 */
export type DeliveryBasis = 'login' | 'fiction' | 'login_or_fiction' | 'pending' | 'unknown'

/** Které písmeno § 74 odst. 1 daňového řádu výzva uvádí. */
export type DefectGround =
  | 'a_not_processable'
  | 'b_no_effects'
  | 'c_wrong_way'
  | 'd_wrong_format'
  | 'unknown'

/**
 * Následek neodstranění vady. Neúčinnost hrozí JEN u písmen a) a b)
 * (§ 74 odst. 4 DŘ) — u c) a d) podání nezaniká, ale hrozí pokuta podle
 * § 247a DŘ. `unknown` znamená, že to z evidence nejde určit.
 */
export type DefectConsequence = 'ineffective' | 'no_ineffectiveness' | 'unknown'

export type DefectNoticeStatus =
  | 'unknown'
  | 'open'
  | 'answered_in_time'
  | 'answered_late'
  | 'missed'
  | 'withdrawn'

export type DefectNoticeOutcome = 'unknown' | 'cured' | 'ineffective' | 'penalty_risk'

/** Vyhodnocení výzvy — co z ní právě teď plyne. */
export interface DefectNoticeAssessment {
  status: DefectNoticeStatus
  consequence: DefectConsequence
  outcome: DefectNoticeOutcome
  respond_by_on: string | null
  respond_by_source: 'stated_in_notice' | 'derived_from_days' | 'unknown'
  respond_by_shifted: boolean
  days_left: number | null
  sentence: string
  suspiciously_short_period: boolean
  needs_attention: boolean
}

/** Výzva k odstranění vad podání podle § 74 daňového řádu. */
export interface DefectNotice {
  id: number
  environment: 'production' | 'test'
  outbox_id: number | null
  inbox_message_id: number | null
  notice_reference: string | null
  authority_kind: RecipientKind
  defect_ground: DefectGround
  consequence: DefectConsequence
  delivered_on: string | null
  respond_by_on: string | null
  respond_by_source: 'stated_in_notice' | 'derived_from_days' | 'unknown'
  stated_period_days: number | null
  respond_by_shifted: boolean
  status: DefectNoticeStatus
  responded_on: string | null
  response_outbox_id: number | null
  outcome: DefectNoticeOutcome
  note: string | null
  row_version: number
  created_at: string
  assessment: DefectNoticeAssessment
}

/** Vstup pro založení výzvy. Lhůtu aplikace nedopočítává — musí přijít odsud. */
export interface DefectNoticeInput {
  environment: string
  outbox_id?: number | null
  inbox_message_id?: number | null
  notice_reference?: string | null
  authority_kind?: RecipientKind
  defect_ground?: DefectGround
  delivered_on?: string | null
  respond_by_on?: string | null
  stated_period_days?: number | null
  note?: string | null
}

/**
 * Stav dotazování schránky.
 *
 * `last_attempt_at` a `last_ok_at` jsou zvlášť schválně: bez toho by „žádné
 * nové zprávy" a „na schránku se nedovoláme" vypadaly v UI stejně.
 */
export interface InboxPollState {
  last_attempt_at: string | null
  last_ok_at: string | null
  last_ok_count: number | null
  consecutive_failures: number
  last_error_code: string | null
  last_error_message: string | null
}

/** Jedno podání, ke kterému by nahraná doručenka mohla patřit. */
export interface ReceiptCandidate {
  id: number
  subject: string
  agenda_code: string
  recipient_box_id: string | null
  dispatch_state: DispatchState
  correlation_reference: string
  created_at: string
  /** Které signály sedí: `recipient_box`, `subject`, `period`. Ne důkaz, nápověda. */
  reasons: string[]
}

/**
 * Výsledek nahrání doručenky.
 *
 * `status` je celý smysl téhle odpovědi:
 *   - `matched`            — spárováno přes přesný identifikátor, stav se posunul,
 *   - `candidates`         — nabízíme podání, ale ROZHODUJE ČLOVĚK; nic se nezměnilo,
 *   - `unmatched`          — nemáme co nabídnout, doručenka leží v nezařazených,
 *   - `already_processed`  — tuhle doručenku už máme, druhý průchod nic nedělá.
 */
export interface ReceiptUploadResult {
  /** `not_available` = ISDS dodejku zatím nemá; není to chyba, jen se čeká. */
  status: 'matched' | 'candidates' | 'unmatched' | 'already_processed' | 'not_available'
  message: string
  reason: string
  /** `null` u `not_available` — žádná zpráva nevznikla, není co evidovat. */
  inbox_message_id: number | null
  document_id: number | null
  outbox_id: number | null
  matched_by: ReceiptMatchedBy | null
  candidates: ReceiptCandidate[]
  submission: OutboxSubmission | null
  delivery_recorded?: boolean
  validation?: { status: string; checked: boolean; errors: string[] } | null
  receipt: {
    message_id: string
    sender_box_id: string | null
    sender_name: string | null
    recipient_box_id: string | null
    recipient_name: string | null
    sender_ident: string | null
    subject: string | null
    sent_at: string | null
    delivered_at: string | null
    signature_status: 'unverified' | 'trusted'
  }
}

/**
 * Registrace odesílací brány ISDS — provozovatelská, ne zákaznická.
 *
 * Certifikát platí provozovatel a je jeden pro celou službu, takže tenhle
 * výpis vidí jen účet s právem na `settings.signing`. Zákazník k odesílání
 * přes bránu nenastavuje nic.
 */
export interface IsdsGatewayRegistration {
  id: number
  environment: 'production' | 'test'
  ats_id: string
  label: string
  return_url: string
  error_url: string | null
  concept_ttl_seconds: number
  portal_host: string
  service_host: string
  user_login_policy: 'unknown' | 'password_required' | 'portal_sso_or_password'
  certificate_fingerprint: string | null
  certificate_valid_to: string | null
  is_active: boolean
}

/**
 * Výchozí hostitelé prostředí ISDS — jen předvolby formuláře.
 *
 * Závazná je hodnota uložená v registraci: staré domény `mojedatovaschranka.cz`
 * poběží podle Provozního řádu souběžně minimálně do 31. 12. 2027.
 */
export interface IsdsGatewayHosts {
  portal: string
  service: string
}

export interface IsdsGatewaySettings {
  items: IsdsGatewayRegistration[]
  default_hosts: Record<'production' | 'test', IsdsGatewayHosts>
}

/**
 * Vstup pro uložení registrace.
 *
 * Certifikát je PKCS#12 **včetně soukromého klíče** — používá se jako klientský
 * certifikát TLS. Heslo k němu se posílá jen sem a zpátky se nikdy nevrací;
 * proto je to `File` + `string`, ne pole, které by šlo předvyplnit.
 */
export interface IsdsGatewayRegistrationInput {
  environment: 'production' | 'test'
  ats_id: string
  label: string
  return_url: string
  error_url: string | null
  concept_ttl_seconds: number
  portal_host: string
  service_host: string
  user_login_policy: IsdsGatewayRegistration['user_login_policy']
  certificate: File
  certificate_password: string
}

/** Odpověď na zahájení odeslání — kam poslat prohlížeč a co uživateli říct. */
export interface GatewayStart {
  session_id: number
  app_token: string
  redirect_url: string
  /** Text PŘED přesměrováním. Nikdy netvrdí víc, než je doloženo. */
  login_guidance: string
  login_policy_documented: boolean
  expires_at: string
  /** Uživatel se vrací do relace, kterou už má rozpracovanou (dvojí kliknutí). */
  resumed: boolean
}

/** Výsledek opakovaného zpracování jedné už stažené zprávy. */
export interface InboxReprocessResult {
  message_id: number
  classification: InboxClassification
  matched_outbox_id: number | null
  /** Zpráva se teprve teď navázala na podání. */
  linked: boolean
  status: 'processed' | 'manual_review' | 'not_applicable'
  code: string | null
  submission_id: number | null
  receipt_id: number | null
  remote_status: string | null
}

export interface InboxPollResult {
  fetched: number
  stored: number
  skipped: number
  failed: number
  unclassified: number
  error?: string | null
  /** Doručenky odeslaných zpráv stažené ve stejné relaci; `null`, když se nestáhly. */
  receipts?: { attached: number; pending: number; failed: number } | null
}

export interface MobileKeyInboxStart {
  flow_token: string
  state: number
  description: string
  expires_at: string
}

/**
 * Odeslání datovkou v relaci potvrzené Mobilním klíčem. Stav a odeslání jsou
 * jedno volání schválně — potvrzení relace se dá vyzvednout jen jednou, takže
 * kdyby se stav zjišťoval zvlášť, relace by se spotřebovala a odeslat už by
 * v ní nešlo.
 */
export interface MobileKeyOutboxConfirm {
  state: number
  description: string
  result: { row: OutboxSubmission; dispatched: boolean } | null
}

export interface MobileKeyInboxStatus {
  state: number
  description: string
  result: InboxPollResult | null
}

/** Výsledek JEDNOHO podání uvnitř dávkového odeslání — pád jednoho neschová ostatní. */
export interface MobileKeyBatchItemResult {
  id: number
  dispatched: boolean
  row: OutboxSubmission | null
  error_code: string | null
  error_message: string | null
}

/**
 * Dávkové odeslání: JEDNO potvrzení Mobilního klíče pošle víc podání za sebou
 * (typicky ČSSZ + víc zdravotních pojišťoven za týž měsíc). `results` je
 * `null`, dokud relaci člověk v mobilu nepotvrdí — do té doby se nic
 * neodeslalo.
 */
export interface MobileKeyOutboxConfirmBatch {
  state: number
  description: string
  results: MobileKeyBatchItemResult[] | null
  /**
   * Relace ponechaná po odeslání k dotažení doručenek (5 minut). `null` =
   * nic neodešlo nebo relaci ponechat nešlo — doručenky se pak načtou ručně.
   */
  receipt_session?: MobileKeyReceiptSession | null
}

export interface MobileKeyReceiptSession {
  session_token: string
  expires_at: string
}

/** Dotažení doručenek v ponechané relaci; `session_open` = má smysl zkusit znovu. */
export interface ReceiptSessionResult extends ReceiptBatchResult {
  session_open: boolean
}

/**
 * Výsledek hromadného stažení dodejek.
 *
 * Tři počty schválně: `attached` je připojeno, `pending` znamená, že ISDS
 * dodejku ještě nemá (zpráva nebyla doručena) a `failed`, že se nepodařilo
 * zeptat. Sloučit poslední dvě by z čekání udělalo poruchu a naopak.
 */
export interface ReceiptBatchResult {
  attached: number
  pending: number
  failed: number
  items: {
    outbox_id: number
    subject: string | null
    status: string
    message: string
  }[]
}

export interface IsdsMobileCredentialProfile {
  id?: number
  saved: boolean
  username: string | null
  environment: 'production' | 'test'
}

export interface SmsInboxStart {
  flow_token: string
  description: string
  expires_at: string
}

export interface IsdsGatewayCapability {
  environment: 'production' | 'test'
  available: boolean
}

/**
 * Stav relace po návratu z ISDS.
 *
 * `awaiting_approval` = koncept leží v datové schránce a čeká na schválení.
 * `uncertain` = NEVÍME, jestli zpráva odešla; podání se nesmí odeslat znovu,
 * dokud si to uživatel neověří v odeslaných zprávách své schránky.
 */
export type GatewaySessionState =
  | 'awaiting_login'
  | 'awaiting_approval'
  | 'approved'
  | 'rejected'
  | 'failed'
  | 'uncertain'
  | 'expired'

export interface GatewayComplete {
  state: GatewaySessionState
  outbox_id: number
  /** Kam poslat prohlížeč dál (schvalovací obrazovka konceptu), nebo `null`. */
  redirect_url: string | null
  external_message_id: string | null
  message: string
}

export const dataBoxApi = {
  credentials: () =>
    api.get<{ items: DataBoxCredential[] }>('/settings/databox').then(r => r.data.items),

  saveCredential: (data: FormData) =>
    api.post<DataBoxCredential>('/settings/databox', data, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }).then(r => r.data),

  sharedCertificates: () =>
    api.get<{ items: SharedCertificateOption[] }>('/settings/databox/certificates')
      .then(r => r.data.items),

  deleteCredential: (environment: string) =>
    api.delete(`/settings/databox/${environment}`).then(r => r.data),

  mobileKeyProfile: (environment: 'production' | 'test') =>
    api.get<IsdsMobileCredentialProfile>('/settings/databox/mobile-key', {
      params: { environment },
    }).then(r => r.data),

  saveMobileKeyProfile: (environment: 'production' | 'test', username: string, communicationCode: string) =>
    api.post<IsdsMobileCredentialProfile>('/settings/databox/mobile-key', {
      environment,
      username,
      communication_code: communicationCode,
    }).then(r => r.data),

  deleteMobileKeyProfile: (environment: 'production' | 'test') =>
    api.delete<{ deleted: boolean }>(`/settings/databox/mobile-key/${environment}`).then(r => r.data),

  inboxStorage: () =>
    api.get<DataBoxInboxStorageSettings>('/settings/databox/inbox-storage').then(r => r.data),

  saveInboxStorage: (
    environment: 'production' | 'test',
    baseFolderId: number | null,
    rowVersion: number,
  ) => api.put<{ item: DataBoxInboxStorageSetting | null }>(
    `/settings/databox/inbox-storage/${environment}`,
    { base_folder_id: baseFolderId, row_version: rowVersion },
  ).then(r => r.data.item),

  recipients: (kind?: RecipientKind) =>
    api.get<{ items: SubmissionRecipient[] }>('/submissions/recipients', {
      params: kind ? { kind } : undefined,
    }).then(r => r.data.items),

  saveRecipient: (data: Partial<SubmissionRecipient>) =>
    api.post<{ id: number }>('/submissions/recipients', data).then(r => r.data),

  deleteRecipient: (id: number) =>
    api.delete(`/submissions/recipients/${id}`).then(r => r.data),

  /**
   * Stránka odchozí fronty. Dřív se vracelo prvních 100 řádků bez celkového
   * počtu, takže po pár měsících provozu starší podání z přehledu tiše zmizela.
   */
  outbox: (
    environment: string,
    limit?: number,
    offset?: number,
    year?: number | null,
    month?: number | null,
  ) =>
    api.get<{ items: OutboxSubmission[]; total?: number; years?: number[] }>('/submissions/outbox', {
      params: { environment, limit, offset, year: year ?? undefined, month: month ?? undefined },
    }).then(r => ({
      items: r.data.items,
      total: r.data.total ?? r.data.items.length,
      years: r.data.years ?? [],
    })),

  attempts: (id: number) =>
    api.get<{ items: OutboxAttempt[] }>(`/submissions/outbox/${id}/attempts`).then(r => r.data.items),

  /**
   * Stáhne přesně ten soubor, který podání odesílá. U ruční cesty datovkou ho
   * člověk přikládá do zprávy sám, takže musí být po ruce přímo u podání —
   * ne dohledávaný v dokumentech, kde se dá snadno sáhnout po jiném měsíci.
   */
  downloadArtifact: (id: number, filename: string, companion = false) =>
    downloadApiFile(`/submissions/outbox/${id}/artifact${companion ? '?companion=1' : ''}`, filename),

  confirm: (id: number, environment: string) =>
    api.post<{ row: OutboxSubmission; dispatched: boolean }>(
      `/submissions/outbox/${id}/confirm`,
      { environment },
    ).then(r => r.data),

  /** Odeslání jednorázovými údaji nebo výslovně potvrzeným uloženým přístupem. */
  passwordSend: (id: number, environment: string, access: IsdsDirectAccess) =>
    api.post<{ result: { row: OutboxSubmission; dispatched: boolean } }>(
      `/submissions/outbox/${id}/password-send`,
      { environment, ...access },
    ).then(r => r.data.result),

  /** Odeslání systémovým certifikátem; `authorized` je vědomé potvrzení uživatele. */
  certificateSend: (id: number, environment: string) =>
    api.post<{ result: { row: OutboxSubmission; dispatched: boolean } }>(
      `/submissions/outbox/${id}/certificate-send`,
      { environment, authorized: true },
    ).then(r => r.data.result),

  /** Vyžádá SMS kód k odeslání; heslo přežije do druhého kroku jen v krátkém šifrovaném flow. */
  smsSendStart: (id: number, environment: string, username: string, password: string) =>
    api.post<SmsInboxStart>(`/submissions/outbox/${id}/sms/start`, {
      environment,
      username,
      password,
    }).then(r => r.data),

  /** Ověří SMS kód a v téže relaci podání odešle. */
  smsSendComplete: (id: number, environment: string, flowToken: string, smsCode: string) =>
    api.post<{ result: { row: OutboxSubmission; dispatched: boolean } }>(
      `/submissions/outbox/${id}/sms/complete`,
      { environment, flow_token: flowToken, sms_code: smsCode },
    ).then(r => r.data.result),

  resolve: (id: number, environment: string, access?: IsdsStoredAccess) =>
    api.post<OutboxSubmission>(`/submissions/outbox/${id}/resolve`, { environment, ...access }).then(r => r.data),

  verifyPayrollNotSent: (id: number, environment: string, rowVersion: number, note: string) =>
    api.post<OutboxSubmission>(`/submissions/outbox/${id}/resolve`, {
      environment,
      row_version: rowVersion,
      verified_not_sent: true,
      note,
    }).then(r => r.data),

  cancel: (id: number) =>
    api.post<OutboxSubmission>(`/submissions/outbox/${id}/cancel`, {}).then(r => r.data),

  /**
   * Trvale smaže ZRUŠENOU odchozí zprávu, která nikdy neopustila aplikaci.
   *
   * Maže se zpráva, ne podání: povinnost zůstává nesplněná a mzdová fronta ji
   * zase nabídne k zařazení. Doklad o skutečně podaném podání server odmítne.
   */
  remove: (id: number) =>
    api.delete<{ deleted: boolean }>(`/submissions/outbox/${id}`).then(r => r.data),

  // ── Odesílací brána ISDS ───────────────────────────────────────────────────

  /**
   * Registrace brány. Bez práva `settings.signing` vrátí 403 — volající to
   * musí umět přejít mlčky: nepřítomnost výpisu znamená „nevím", ne „není".
   */
  gatewayRegistrations: () =>
    api.get<{ items: IsdsGatewayRegistration[] }>('/settings/isds-gateway').then(r => r.data.items),

  /** Totéž co {@link gatewayRegistrations}, ale i s předvolbami hostitelů pro formulář. */
  gatewaySettings: () =>
    api.get<IsdsGatewaySettings>('/settings/isds-gateway').then(r => r.data),

  /**
   * Uloží registraci brány. Multipart, protože jde o soubor PKCS#12.
   *
   * ⚠️ Po uložení je registrace VŽDY vypnutá — zapíná se zvlášť přes
   * {@link setGatewayActive}, až když ji provozovatel ověří pokusem.
   */
  saveGatewayRegistration: (input: IsdsGatewayRegistrationInput) =>
    api.post<IsdsGatewayRegistration>('/settings/isds-gateway', gatewayForm(input), {
      headers: { 'Content-Type': 'multipart/form-data' },
    }).then(r => r.data),

  /** Zapnutí/vypnutí registrace. Zapnout nejde neexistující ani prošlou. */
  setGatewayActive: (environment: string, active: boolean) =>
    api.post<{ environment: string; active: boolean }>('/settings/isds-gateway/active', {
      environment,
      active,
    }).then(r => r.data),

  deleteGatewayRegistration: (environment: string) =>
    api.delete<{ deleted: boolean }>(`/settings/isds-gateway/${environment}`).then(r => r.data),

  /**
   * Zahájí odeslání přes bránu. Server sám nepřesměrovává — vrátí adresu,
   * aby šlo uživateli nejdřív ukázat, co ho v datové schránce čeká.
   */
  gatewayStart: (id: number) =>
    api.post<GatewayStart>(`/submissions/outbox/${id}/gateway`, {}).then(r => r.data),

  gatewayStartPayroll: (id: number) =>
    api.post<GatewayStart>(`/payroll/submissions/isds-gateway/outbox/${id}`, {}).then(r => r.data),

  /** Brána pro daňové podání zařazené z Daně → Podání (oprávnění reports.submit). */
  gatewayStartTax: (id: number) =>
    api.post<GatewayStart>(`/reports/submissions/isds-gateway/outbox/${id}`, {}).then(r => r.data),

  gatewayCapabilities: () =>
    api.get<{ items: IsdsGatewayCapability[] }>('/submissions/gateway/capability')
      .then(r => r.data.items),

  /**
   * Návrat z ISDS. Volá se pro OBĚ přesměrování — o tom, která fáze to je,
   * rozhoduje stav relace na serveru, ne parametr z prohlížeče.
   */
  gatewayComplete: (appToken: string, sessionId: string) =>
    api.post<GatewayComplete>('/submissions/gateway/callback', {
      app_token: appToken,
      session_id: sessionId,
    }).then(r => r.data),

  gatewayCompletePayroll: (appToken: string, sessionId: string) =>
    api.post<GatewayComplete>('/payroll/submissions/isds-gateway/callback', {
      app_token: appToken,
      session_id: sessionId,
    }).then(r => r.data),

  gatewayCompleteTax: (appToken: string, sessionId: string) =>
    api.post<GatewayComplete>('/reports/submissions/isds-gateway/callback', {
      app_token: appToken,
      session_id: sessionId,
    }).then(r => r.data),

  /**
   * Příchozí zprávy od nejnověji doručené, po stránkách. Řadí se podle
   * rozhodného doručení, ne podle pořadí stažení — jinak seznam vypadá
   * zpřeházeně pokaždé, když jedno vyzvednutí dotáhne i starší zprávu.
   */
  inbox: (
    environment: string,
    classification?: InboxClassification,
    visibility: 'active' | 'hidden' | 'all' = 'active',
    limit?: number,
    offset?: number,
    year?: number | null,
    month?: number | null,
  ) =>
    api.get<{
      items: InboxMessage[]
      total: number
      years?: number[]
      limit: number
      offset: number
      state: InboxPollState | null
    }>('/submissions/inbox', {
      params: {
        environment,
        classification,
        visibility,
        limit,
        offset,
        year: year ?? undefined,
        month: month ?? undefined,
      },
    }).then(r => r.data),

  /**
   * Příchozí zprávy s kategoriemi, filtry, hledáním a řazením. Starší server
   * nové parametry ignoruje a vrátí jen `items`/`total` bez počtů.
   */
  browseInbox: (environment: string, params: InboxBrowseParams) =>
    api.get<InboxBrowseResult>('/submissions/inbox', {
      params: { environment, ...params },
    }).then(r => r.data),

  inboxCategories: () =>
    api.get<InboxCategoryOverview>('/submissions/inbox/categories').then(r => r.data),

  createInboxCategory: (name: string) =>
    api.post<InboxCategoryOverview>('/submissions/inbox/categories', { name }).then(r => r.data),

  /** `name: null` vrátí systémové kategorii výchozí název. */
  renameInboxCategory: (id: number, name: string | null) =>
    api.put<InboxCategoryOverview>(`/submissions/inbox/categories/${id}`, { name }).then(r => r.data),

  deleteInboxCategory: (id: number) =>
    api.delete<InboxCategoryOverview>(`/submissions/inbox/categories/${id}`).then(r => r.data),

  createInboxRule: (categoryId: number, matchField: InboxRuleField, pattern: string) =>
    api.post<InboxCategoryOverview>('/submissions/inbox/category-rules', {
      category_id: categoryId,
      match_field: matchField,
      pattern,
    }).then(r => r.data),

  updateInboxRule: (id: number, categoryId: number) =>
    api.put<InboxCategoryOverview>(`/submissions/inbox/category-rules/${id}`, { category_id: categoryId })
      .then(r => r.data),

  deleteInboxRule: (id: number) =>
    api.delete<InboxCategoryOverview>(`/submissions/inbox/category-rules/${id}`).then(r => r.data),

  /** Ruční přeřazení; `applyToSender` založí pravidlo pro schránku odesílatele. */
  assignInboxCategory: (id: number, categoryId: number, applyToSender: boolean) =>
    api.post<{ item: InboxMessage }>(`/submissions/inbox/${id}/category`, {
      category_id: categoryId,
      apply_to_sender: applyToSender,
    }).then(r => r.data.item),

  markAllInboxRead: (params: Record<string, unknown>) =>
    api.post<{ updated: number }>('/submissions/inbox/read-all', null, { params }).then(r => r.data.updated),
  markInboxRead: (id: number, read: boolean) =>
    api.post<{ item: InboxMessage }>(`/submissions/inbox/${id}/read`, { read }).then(r => r.data.item),

  /**
   * Zpracovat uloženou zprávu znovu. Nesahá na síť — pracuje s originálem,
   * který je v aplikaci uložený, takže se kvůli tomu nemusí znovu vybírat
   * schránka (což je právní úkon).
   */
  reprocessInboxMessage: (id: number, environment: string) =>
    api.post<{ result: InboxReprocessResult; item: InboxMessage }>(
      `/submissions/inbox/${id}/reprocess`,
      { environment },
    ).then(r => r.data),

  hideInboxMessage: (id: number, rowVersion: number) =>
    api.post<{ item: InboxMessage }>(`/submissions/inbox/${id}/hide`, {
      row_version: rowVersion,
    }).then(r => r.data.item),

  restoreInboxMessage: (id: number, rowVersion: number) =>
    api.post<{ item: InboxMessage }>(`/submissions/inbox/${id}/restore`, {
      row_version: rowVersion,
    }).then(r => r.data.item),

  purgeInboxLocalContent: (id: number, rowVersion: number) =>
    api.delete<{ item: InboxMessage }>(`/submissions/inbox/${id}/local-content`, {
      data: { row_version: rowVersion, acknowledged: true },
    }).then(r => r.data.item),

  pollInbox: (environment: string) =>
    api.post<InboxPollResult>(
      '/submissions/inbox/poll',
      { environment, acknowledged: true },
    ).then(r => r.data),

  pollInboxWithPassword: (environment: string, access: IsdsDirectAccess) =>
    api.post<InboxPollResult>('/submissions/inbox/poll/password', {
      environment,
      ...access,
      acknowledged: true,
    }).then(r => r.data),

  startMobileKeyInbox: (environment: string, username: string, communicationCode: string, useSaved = false) =>
    api.post<MobileKeyInboxStart>('/submissions/inbox/mobile-key/start', {
      environment,
      username,
      communication_code: communicationCode,
      use_saved_credentials: useSaved,
      acknowledged: true,
    }).then(r => r.data),

  mobileKeyInboxStatus: (flowToken: string, environment: string) =>
    api.post<MobileKeyInboxStatus>('/submissions/inbox/mobile-key/status', {
      flow_token: flowToken,
      environment,
    }).then(r => r.data),

  startMobileKeyOutbox: (id: number, environment: string, username: string, communicationCode: string, useSaved = false) =>
    api.post<MobileKeyInboxStart>(`/submissions/outbox/${id}/mobile-key/start`, {
      environment,
      username,
      communication_code: communicationCode,
      use_saved_credentials: useSaved,
    }).then(r => r.data),

  mobileKeyOutboxConfirm: (id: number, flowToken: string, environment: string) =>
    api.post<MobileKeyOutboxConfirm>(`/submissions/outbox/${id}/mobile-key/confirm`, {
      flow_token: flowToken,
      environment,
    }).then(r => r.data),

  /**
   * Zahájí přihlášení pro DÁVKOVÉ odeslání — stejné jako {@link startMobileKeyOutbox},
   * jen bez vazby na jedno konkrétní podání (přihlášení k ISDS na jednom podání
   * nezávisí, viz backend).
   */
  startMobileKeyOutboxBatch: (environment: string, username: string, communicationCode: string, useSaved = false) =>
    api.post<MobileKeyInboxStart>('/submissions/outbox/mobile-key/start-batch', {
      environment,
      username,
      communication_code: communicationCode,
      use_saved_credentials: useSaved,
    }).then(r => r.data),

  /** Potvrdí relaci a odešle v ní VŠECHNA vybraná podání — jedno potvrzení v mobilu, víc zpráv. */
  mobileKeyOutboxConfirmBatch: (outboxIds: number[], flowToken: string, environment: string) =>
    api.post<MobileKeyOutboxConfirmBatch>('/submissions/outbox/mobile-key/confirm-batch', {
      outbox_ids: outboxIds,
      flow_token: flowToken,
      environment,
    }).then(r => r.data),

  /** Dávka jménem a heslem: jedno zadání údajů pro všechna vybraná podání. */
  passwordSendBatch: (outboxIds: number[], environment: string, access: IsdsDirectAccess) =>
    api.post<{ results: MobileKeyBatchItemResult[] }>('/submissions/outbox/password-send-batch', {
      outbox_ids: outboxIds,
      environment,
      ...access,
    }).then(r => r.data.results),

  /** Dávka systémovým certifikátem; `authorized` je vědomé potvrzení za celou dávku. */
  certificateSendBatch: (outboxIds: number[], environment: string) =>
    api.post<{ results: MobileKeyBatchItemResult[] }>('/submissions/outbox/certificate-send-batch', {
      outbox_ids: outboxIds,
      environment,
      authorized: true,
    }).then(r => r.data.results),

  /** SMS kód pro dávku; přihlášení není vázané na jedno podání. */
  smsSendStartBatch: (environment: string, username: string, password: string) =>
    api.post<SmsInboxStart>('/submissions/outbox/sms/start-batch', {
      environment,
      username,
      password,
    }).then(r => r.data),

  /** Ověří SMS kód a v jedné relaci odešle všechna vybraná podání. */
  smsSendCompleteBatch: (outboxIds: number[], environment: string, flowToken: string, smsCode: string) =>
    api.post<{ results: MobileKeyBatchItemResult[] }>('/submissions/outbox/sms/complete-batch', {
      outbox_ids: outboxIds,
      environment,
      flow_token: flowToken,
      sms_code: smsCode,
    }).then(r => r.data.results),

  /**
   * Dodejky ke VŠEM odeslaným zprávám, které je ještě nemají, v jednom
   * přihlášení certifikátem.
   */
  downloadReceiptsBatch: (environment: string) =>
    api.post<ReceiptBatchResult>('/submissions/outbox/receipts/download', {
      environment,
    }).then(r => r.data),

  /** Totéž v relaci potvrzené Mobilním klíčem — jedno potvrzení, všechny dodejky. */
  downloadReceiptsBatchWithMobileKey: (flowToken: string, environment: string) =>
    api.post<{ state: number; description: string; result: ReceiptBatchResult | null }>(
      '/submissions/outbox/receipts/download/mobile-key/confirm',
      { flow_token: flowToken, environment },
    ).then(r => r.data),

  /** Dávka v relaci otevřené jménem a heslem; údaje se nikam neukládají. */
  /**
   * Doručenky odeslaných zpráv v relaci Mobilního klíče, kterou uživatel
   * potvrdil při odeslání. Novou relaci nikdy nezakládá; `finish` ji ukončí.
   */
  downloadReceiptsInMobileKeySession: (sessionToken: string, environment: string, finish = false) =>
    api.post<ReceiptSessionResult>('/submissions/outbox/receipts/download/mobile-key/session', {
      session_token: sessionToken,
      environment,
      finish,
    }).then(r => r.data),
  downloadReceiptsBatchWithPassword: (environment: string, access: IsdsDirectAccess) =>
    api.post<ReceiptBatchResult>('/submissions/outbox/receipts/download/password', {
      environment,
      ...access,
    }).then(r => r.data),

  /** Vyžádá SMS kód pro dávkové stažení dodejek. */
  startReceiptsBatchSms: (environment: string, username: string, password: string) =>
    api.post<SmsInboxStart>('/submissions/outbox/receipts/download/sms/start', {
      environment,
      username,
      password,
    }).then(r => r.data),

  /** Ověří SMS kód a v téže relaci stáhne všechny čekající dodejky. */
  completeReceiptsBatchSms: (environment: string, flowToken: string, smsCode: string) =>
    api.post<ReceiptBatchResult>('/submissions/outbox/receipts/download/sms/complete', {
      environment,
      flow_token: flowToken,
      sms_code: smsCode,
    }).then(r => r.data),

  startSmsInbox: (environment: string, username: string, password: string) =>
    api.post<SmsInboxStart>('/submissions/inbox/sms/start', {
      environment,
      username,
      password,
      acknowledged: true,
    }).then(r => r.data),

  completeSmsInbox: (flowToken: string, smsCode: string, environment: string) =>
    api.post<InboxPollResult>('/submissions/inbox/sms/complete', {
      flow_token: flowToken,
      sms_code: smsCode,
      environment,
    }).then(r => r.data),

  classify: (
    id: number,
    classification: InboxClassification,
    outboxId: number | null,
    rowVersion: number,
  ) => api.post(`/submissions/inbox/${id}/classify`, {
    classification,
    outbox_id: outboxId,
    row_version: rowVersion,
  }).then(r => r.data),

  /**
   * „Odeslal jsem to ručně." ID zprávy není formalita — je to přesný
   * identifikátor, podle kterého se doručenka spáruje sama, i kdyby v ní naše
   * spisová značka nebyla.
   */
  markSentManually: (id: number, externalMessageId: string, sentAt?: string) =>
    api.post<{ row: OutboxSubmission; recorded: boolean; validation: { status: string; checked: boolean; errors: string[] } }>(
      `/submissions/outbox/${id}/mark-sent`,
      { external_message_id: externalMessageId, sent_at: sentAt },
    ).then(r => r.data),

  /** Nahrání doručenky přímo u podání — vazbu určuje uživatel. */
  uploadReceiptFor: (id: number, environment: string, file: File) =>
    api.post<ReceiptUploadResult>(`/submissions/outbox/${id}/receipt`, receiptForm(environment, file), {
      headers: { 'Content-Type': 'multipart/form-data' },
    }).then(r => r.data),

  /** Nahrání doručenky bez určeného podání — párování hledá aplikace. */
  uploadReceipt: (environment: string, file: File) =>
    api.post<ReceiptUploadResult>('/submissions/receipts', receiptForm(environment, file), {
      headers: { 'Content-Type': 'multipart/form-data' },
    }).then(r => r.data),

  /**
   * Vyžádá dodejku k odeslané zprávě přímo z ISDS pod uloženým pověřením firmy.
   * Není to vyzvednutí schránky — ptáme se na NAŠI odeslanou zprávu, takže se
   * tím nic nedoručuje a žádná lhůta nezačíná běžet.
   */
  downloadReceipt: (id: number, environment: string, access?: IsdsStoredAccess) =>
    api.post<ReceiptUploadResult>(
      `/submissions/outbox/${id}/receipt/download`,
      { environment, ...access },
    ).then(r => r.data),

  /** Totéž v relaci potvrzené Mobilním klíčem; zahajuje ji `startMobileKeyOutbox`. */
  downloadReceiptWithMobileKey: (id: number, flowToken: string, environment: string) =>
    api.post<{ state: number; description: string; result: ReceiptUploadResult | null }>(
      `/submissions/outbox/${id}/receipt/download/mobile-key/confirm`,
      { flow_token: flowToken, environment },
    ).then(r => r.data),

  unmatchedReceipts: (environment: string) =>
    api.get<{ items: InboxMessage[] }>('/submissions/receipts/unmatched', {
      params: { environment },
    }).then(r => r.data.items),

  receiptCandidates: (inboxMessageId: number) =>
    api.get<{ items: ReceiptCandidate[] }>(`/submissions/receipts/${inboxMessageId}/candidates`)
      .then(r => r.data.items),

  matchReceipt: (inboxMessageId: number, outboxId: number) =>
    api.post<ReceiptUploadResult>(`/submissions/receipts/${inboxMessageId}/match`, { outbox_id: outboxId })
      .then(r => r.data),

  /**
   * Přepočet rozhodného dne doručení. Nesahá na síť ani na schránku — jen
   * znovu posoudí už stažené zprávy. Běžící lhůta fikce se totiž mění pouhým
   * během času a bez přepočtu by zpráva zůstala navěky v „lhůta běží".
   */
  refreshDelivery: (environment: string) =>
    api.post<{ checked: number; changed: number; delivered_by_fiction: number }>(
      '/submissions/inbox/delivery/refresh',
      { environment },
    ).then(r => r.data),

  /**
   * Výzvy k odstranění vad. `notice` v odpovědi je důležité: prázdný seznam
   * znamená „žádná zaevidovaná", ne „žádná nepřišla" — aplikace výzvy
   * z datové schránky sama nerozpoznává.
   */
  defectNotices: (environment: string, openOnly = false) =>
    api.get<{ supported: boolean; items: DefectNotice[]; notice: string }>('/submissions/defect-notices', {
      params: { environment, open: openOnly ? '1' : undefined },
    }).then(r => r.data),

  createDefectNotice: (data: DefectNoticeInput) =>
    api.post<DefectNotice & { created: boolean }>('/submissions/defect-notices', data).then(r => r.data),

  amendDefectNotice: (id: number, rowVersion: number, data: Partial<DefectNoticeInput> & { withdrawn?: boolean }) =>
    api.patch<DefectNotice>(`/submissions/defect-notices/${id}`, { ...data, row_version: rowVersion })
      .then(r => r.data),

  answerDefectNotice: (id: number, rowVersion: number, respondedOn: string, responseOutboxId?: number | null) =>
    api.post<DefectNotice>(`/submissions/defect-notices/${id}/response`, {
      row_version: rowVersion,
      responded_on: respondedOn,
      response_outbox_id: responseOutboxId ?? null,
    }).then(r => r.data),
}

function gatewayForm(input: IsdsGatewayRegistrationInput): FormData {
  const form = new FormData()
  form.append('environment', input.environment)
  form.append('ats_id', input.ats_id)
  form.append('label', input.label)
  form.append('return_url', input.return_url)
  form.append('error_url', input.error_url ?? '')
  form.append('concept_ttl_seconds', String(input.concept_ttl_seconds))
  form.append('portal_host', input.portal_host)
  form.append('service_host', input.service_host)
  form.append('user_login_policy', input.user_login_policy)
  form.append('certificate', input.certificate)
  form.append('certificate_password', input.certificate_password)
  return form
}

function receiptForm(environment: string, file: File): FormData {
  const form = new FormData()
  form.append('environment', environment)
  form.append('receipt', file)
  return form
}
