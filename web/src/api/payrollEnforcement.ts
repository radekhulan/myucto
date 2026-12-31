import { api } from './client'

export type EnforcementCaseKind = 'enforcement' | 'voluntary_agreement'
// `ended_at_payer`: srážení u tohoto plátce skončilo se skončením pracovního poměru.
export type EnforcementCaseStatus =
  | 'received'
  | 'withhold_and_hold'
  | 'remit'
  | 'deferred_no_withholding'
  | 'deferred_hold'
  | 'paid'
  | 'stopped'
  | 'ended_at_payer'
// `release_to_administrator`: vydání depozita insolvenčnímu správci (schválené
// oddlužení / konkurs); `end_at_payer`: ukončení případu u plátce po skončení
// poměru (§ 295 odst. 2 o. s. ř.).
export type EnforcementCaseCommand =
  | 'mark_final'
  | 'authorize_remittance'
  | 'defer_no_withholding'
  | 'defer_hold'
  | 'resume_holding'
  | 'resume_remittance'
  | 'mark_paid'
  | 'stop'
  | 'release_to_administrator'
  | 'end_at_payer'
// Pořadí kopíruje § 280 odst. 2 o. s. ř.: nejprve výživné, poté úplata za
// postupované pohledávky výživného, poté postoupené výživné, poté náhradní
// výživné a teprve pak ostatní přednostní pohledávky.
export type EnforcementClaimCategory =
  | 'current_maintenance'
  | 'maintenance_arrears'
  | 'assigned_maintenance_consideration'
  | 'assigned_maintenance'
  | 'substitute_maintenance'
  | 'other_priority'
  | 'non_priority'
export const pensionEvidenceValues = ['unknown', 'none', 'verified'] as const
export type PensionEvidenceValue = typeof pensionEvidenceValues[number]

/**
 * Doložení důchodu, který od 1. 1. 2025 podmiňuje čtvrtinu na manžela/partnera.
 *
 * Nařízení vlády č. 441/2024 Sb. změnilo § 1 nař. vlády č. 595/2006 Sb.: manžel
 * ani partner povinného se do nezabavitelné částky NEZAPOČÍTÁVÁ automaticky.
 * Čtvrtina náleží, jen doloží-li povinný, že jemu NEBO manželovi/partnerovi byl
 * přiznán starobní, invalidní (2. nebo 3. stupně) nebo sirotčí důchod.
 * Vyživovaných dětí se změna netýká.
 *
 * `unknown` je jen stav STARŠÍCH záznamů, které vznikly dřív, než evidence
 * existovala — čtvrtina se nezapočítá a měsíc se srážkou spadne do ručního
 * posouzení. Uložit ho nelze; formulář nabízí jen zbylé dvě hodnoty.
 * Zrcadlí PHP enum `SpousePensionEvidence`.
 *
 * Nezaměňovat s {@link PensionEvidenceValue} — ta drží, zda je důchod vyplácen
 * povinnému kvůli výjimce z pravidla čtyř exekucí (§ 279 odst. 5 o. s. ř.).
 */
export type SpousePensionEvidence =
  | 'unknown'
  | 'not_documented'
  | 'documented'

/** Komu byl důchod přiznán — stačí jeden z manželů. */
export type SpousePensionHolder =
  | 'debtor'
  | 'spouse_partner'

/** Druh důchodu, který čtvrtinu zakládá. Jiný důchod ji nezaloží. */
export type SpousePensionKind =
  | 'old_age'
  | 'invalidity_second_degree'
  | 'invalidity_third_degree'
  | 'orphan'

/** Hodnoty nabízené ve formuláři — `unknown` se ZADAT nedá, jen zobrazit. */
export const spousePensionEvidenceOptions = ['documented', 'not_documented'] as const
export const spousePensionHolderOptions = ['debtor', 'spouse_partner'] as const
export const spousePensionKindOptions = [
  'old_age',
  'invalidity_second_degree',
  'invalidity_third_degree',
  'orphan',
] as const

/** Doložení důchodu, jak se posílá na server a čte zpátky. */
export interface SpousePensionEvidenceFields {
  quarter_pension_evidence: SpousePensionEvidence
  quarter_pension_holder: SpousePensionHolder | null
  quarter_pension_kind: SpousePensionKind | null
  quarter_pension_documented_on: string | null
}

/**
 * Proč měsíční exekuční evidence v daném měsíci platí — nebo proč se
 * nevyžadovala. Zrcadlí PHP enum `EnforcementEvidenceSource`:
 *
 *  • `declared` — příznak je v evidenci zapnutý;
 *  • `missing` — doložit bylo co a nikdo nic nedoložil (blokuje běh);
 *  • `not_applicable` — v tomto měsíci nebylo co dokládat;
 *  • `nothing_withheld` — nárok se uplatňuje, ale tento měsíc se nic nesráží.
 *    Kvůli exekuci se doklad neptá, jenže strop dobrovolné dohody o srážkách
 *    se podle § 148 odst. 2 zákoníku práce odvozuje z TÉŽE nezabavitelné
 *    částky, takže nedoložený nárok uzavře kapacitu dohod na nulu.
 */
export const enforcementEvidenceSources = [
  'declared',
  'missing',
  'not_applicable',
  'nothing_withheld',
] as const
export type EnforcementEvidenceSourceValue = typeof enforcementEvidenceSources[number]

export interface EnforcementEvidenceScope {
  claim_register: EnforcementEvidenceSourceValue
  dependants: EnforcementEvidenceSourceValue
  spouse: EnforcementEvidenceSourceValue
}

export interface EnforcementClaim {
  id: number
  case_id: number
  legal_basis: 'statutory' | 'voluntary_agreement'
  category: EnforcementClaimCategory
  outstanding_minor_units: number
  maintenance_weight_minor_units: number | null
  priority_date: string | null
  first_payer_delivered_on: string | null
  order_issued_on: string | null
  legal_title_verified: boolean
  order_or_notice_delivered: boolean
  priority_classification_verified: boolean
  agreement_verified: boolean
  due_monetary_claim_verified: boolean
  is_active: boolean
  row_version: number
  case_row_version?: number
}

export interface EnforcementEvent {
  id: number
  command_name: EnforcementCaseCommand
  from_status: EnforcementCaseStatus | null
  to_status: EnforcementCaseStatus
  reason: string | null
  decision_document_id?: number | null
  actor_user_id: number | null
  created_at: string
}

export interface EnforcementLedgerEntry {
  id: number
  claim_id: number | null
  month_result_id: number
  entry_kind: 'withheld' | 'held' | 'released_for_remittance' | 'remitted' | 'released_to_employee' | 'employer_fee' | 'adjustment' | 'released_to_administrator'
  amount_minor_units: number
  actor_user_id: number | null
  decision_event_id: number | null
  created_at: string
  period_start?: string
  /** Pohyb revize mzdy, kterou nahradila pozdější schválená oprava. Do zůstatků se nepočítá. */
  is_superseded?: boolean
}

export interface EnforcementCaseSummary {
  id: number
  employee_id: number
  full_name: string
  case_kind: EnforcementCaseKind
  status: EnforcementCaseStatus
  effective_from: string
  effective_to: string | null
  evidence_complete: boolean
  recipient_verified: boolean
  row_version: number
  claim_count: number
  outstanding_minor_units: number
  /** Jen v seznamu; detail nese totéž v `settlement`. */
  remaining_to_withhold_minor?: number
  created_at: string
  updated_at: string
}

export interface EnforcementCasesPage {
  cases: EnforcementCaseSummary[]
  total: number
  limit: number
  offset: number
}

export interface EnforcementSettlementClaim {
  claim_id: number
  category: EnforcementClaimCategory
  priority_date: string | null
  is_active: boolean
  original_minor: number
  outstanding_minor: number
  withheld_minor: number
  held_minor: number
  administrator_minor: number
  liability_minor: number
  settled_minor: number
  remaining_to_withhold_minor: number
  remaining_minor: number
}

export interface EnforcementSettlement {
  claims: EnforcementSettlementClaim[]
  withheld_minor: number
  held_minor: number
  administrator_minor: number
  liability_minor: number
  settled_minor: number
  original_minor: number
  outstanding_minor: number
  remaining_to_withhold_minor: number
  remaining_minor: number
}

export interface EnforcementCaseDetail extends EnforcementCaseSummary {
  recipient_institution_id: number | null
  claims: EnforcementClaim[]
  events: EnforcementEvent[]
  ledger: EnforcementLedgerEntry[]
  settlement: EnforcementSettlement
}

export interface EnforcementClaimPayload {
  legal_basis: 'statutory' | 'voluntary_agreement'
  category: EnforcementClaimCategory
  outstanding_minor_units: number
  maintenance_weight_minor_units: number | null
  priority_date?: string | null
  first_payer_delivered_on?: string | null
  order_issued_on: string | null
  legal_title_verified: boolean
  order_or_notice_delivered: boolean
  priority_classification_verified: boolean
  agreement_verified: boolean
  due_monetary_claim_verified: boolean
  same_order_as_claim_id?: number | null
}

export interface EnforcementCaseParty {
  id: number
  party_role: 'court' | 'executor' | 'beneficiary'
  revision_no: number
  effective_from: string
  party_name: string
  party_reference: string | null
  source_document_id: number
  created_at: string
}

export interface EnforcementClaimBreakdown {
  id: number
  revision_no: number
  principal_minor_units: number
  interest_minor_units: number
  costs_minor_units: number
  maintenance_minor_units: number
  total_minor_units: number
  source_document_id: number
  change_reason: string | null
  created_at: string
}

export interface EnforcementRecipientInstruction {
  id: number
  revision_no: number
  effective_from: string
  recipient_party_id: number
  party_role: 'executor' | 'beneficiary'
  party_name: string
  payment_account_id: number
  source_document_id: number
  change_reason: string | null
  created_at: string
}

export interface EnforcementMonthEvidence {
  id: number | null
  employee_id: number
  period_start: string
  claim_register_evidence_complete: boolean
  dependants_evidence_complete: boolean
  spouse_evidence_complete: boolean
  pension_evidence: PensionEvidenceValue
  has_multiple_payers: boolean
  protected_amount_override_minor_units: number | null
  protected_amount_override_verified: boolean
  insolvency_mode: 'none' | 'alert_only' | 'approved_standard' | 'court_determined_amount'
  insolvency_decision_verified: boolean
  insolvency_recipient_verified: boolean
  insolvency_payment_instruction_id: number | null
  insolvency_employment_id: number | null
  insolvency_institution_account_id: number | null
  insolvency_decision_document_id: number | null
  insolvency_payment_instruction_hash: string | null
  court_determined_amount_minor_units: number | null
  row_version: number | null
}

export interface InsolvencyEmploymentOption {
  id: number
  code: string
  relation_type: string
  status: 'active' | 'ended'
  start_date: string | null
  actual_start_date: string | null
  end_date: string | null
}

export interface InsolvencyRecipientAccountOption {
  id: number
  institution_id: number
  institution_code: string
  institution_name: string
  bank_account_masked: string
  currency_code: 'CZK'
  variable_symbol: string | null
  specific_symbol: string | null
  constant_symbol: string | null
  valid_from: string
  valid_to: string | null
  source_kind: string
  source_reference: string
  verified_on: string
  row_version: number
}

export interface InsolvencyOptions {
  employments: InsolvencyEmploymentOption[]
  recipient_accounts: InsolvencyRecipientAccountOption[]
}

export interface EnforcementDependant extends SpousePensionEvidenceFields {
  id: number
  employee_id: number
  dependant_kind: 'dependant' | 'spouse_partner'
  valid_from: string
  valid_to: string | null
  eligibility_verified: boolean
  excluded_for_maintenance: boolean
  row_version: number
}

/**
 * Nová vyživovaná osoba. Pole doložení důchodu jsou nepovinná a u dítěte
 * nemají význam — server je u `dependant` ignoruje. U manžela/partnera
 * chybějící `quarter_pension_evidence` znamená `unknown`, tedy záznam, který
 * shodí měsíc se srážkou do ručního posouzení; formulář ho proto vždy posílá.
 */
export interface EnforcementDependantPayload extends Partial<SpousePensionEvidenceFields> {
  dependant_kind: 'dependant' | 'spouse_partner'
  valid_from: string
  valid_to: string | null
  eligibility_verified: boolean
  excluded_for_maintenance: boolean
}

export interface XmlzamCandidate {
  inbox_message_id: number
  document_id: number
  document_file_id: number
  external_message_id: string
  sender_box_id: string | null
  sender_name: string | null
  subject: string | null
  delivered_at: string | null
  fetched_at: string
  original_name: string
  mime_type: string
  size_bytes: number
  sha256: string
}

export interface XmlzamRequestDetail {
  id: number
  environment: string
  request_identifier: string
  case_reference: string
  issued_on: string
  requested_scopes: string[]
  executor_box_id: string
  employee: { id: number; full_name: string; is_active: boolean }
  source: {
    inbox_message_id: number
    document_id: number
    document_file_id: number
    sha256: string
  }
  recipient_match_status: 'matched' | 'missing' | 'ambiguous'
  recipient: {
    id: number
    code: string
    name: string
    kind: string
    isds_box_id: string
  } | null
  imported_at: string
}

export interface XmlzamResponsePreview {
  request_id: number
  case_id: number
  response_identifier: string
  includes_wages: boolean
  source_manifest: Array<{
    period: string
    revision_id: number
    revision_no: number
    input_hash: string
    result_hash: string
    enforcement_input_hash: string
  }>
  xml: string
  xml_sha256: string
  priority?: number
  shared_priority?: boolean
  employment?: { active: boolean; start: string | null; end: string | null }
  wages?: Array<{
    period: string
    gross_minor: number
    withheld_minor: number
    dependants: number
  }>
}

/** Způsob odeslání oznámení soudu / exekutorovi. Zrcadlí sloupec `sent_channel`. */
export type EnforcementTerminationNoticeChannel = 'isds' | 'post' | 'personal' | 'other'

/** Oznámení o skončení poměru povinného (§ 295 odst. 2 o. s. ř.). */
export interface EnforcementTerminationNotice {
  id: number
  case_id: number
  employee_id: number
  employment_id: number | null
  revision_no: number
  employment_ended_on: string
  due_on: string
  new_payer_name: string | null
  new_payer_reference: string | null
  snapshot_hash: string
  sent_on: string | null
  sent_channel: EnforcementTerminationNoticeChannel | null
  outbox_id: number | null
  created_at: string
}

export interface EnforcementTerminationNoticePreview {
  due_on: string
  employment: { ended_on: string }
  authority: { role: 'court' | 'executor', name: string, reference: string | null }
  totals: {
    withheld_minor: number
    paid_out_minor: number
    held_minor: number
    administrator_minor: number
    remaining_minor: number
  }
}

export interface EnforcementTerminationNoticeOverview {
  notices: EnforcementTerminationNotice[]
  preview: EnforcementTerminationNoticePreview | null
  blocked_reason: string | null
}

export type EnforcementBulkMissing = 'claims' | 'order_issued_on' | 'priority_date' | 'legal_parties'

export interface EnforcementBulkReadiness {
  case_id: number
  row_version: number
  employee_id: number
  employee_name: string
  case_key: string
  effective_from: string
  claim_count: number
  missing: EnforcementBulkMissing[]
  legal_message: string | null
  decision_document_id: number | null
}

export interface EnforcementBulkResult {
  case_id: number
  status: 'activated' | 'failed'
  message: string | null
}

export const payrollEnforcementApi = {
  /** Případy čekající na ověření a co jim chybí pro hromadné zahájení srážek. */
  bulkReadiness: () =>
    api.get<{ items: EnforcementBulkReadiness[] }>('/payroll/enforcement/bulk-activation')
      .then(response => response.data.items),
  bulkActivate: (items: Array<{ case_id: number, row_version: number }>) =>
    api.post<{ results: EnforcementBulkResult[] }>('/payroll/enforcement/bulk-activation', {
      items,
      confirm_verified: true,
    }).then(response => response.data.results),
  /**
   * Stránka seznamu případů. Filtr i stránkování drží server — bez `limit` se
   * neposílá „všechno", ale serverový strop, a o zbytku by výpis mlčel.
   */
  casesPage: (params?: {
    employee_id?: number
    status?: EnforcementCaseStatus
    limit?: number
    offset?: number
  }) =>
    api.get<EnforcementCasesPage>('/payroll/enforcement/cases', { params })
      .then(response => response.data),
  detail: (id: number) =>
    api.get<{ case: EnforcementCaseDetail }>(`/payroll/enforcement/cases/${id}`)
      .then(response => response.data.case),
  create: (payload: {
    employee_id: number
    case_kind: EnforcementCaseKind
    effective_from: string
  }) =>
    api.post<{ case: EnforcementCaseDetail }>('/payroll/enforcement/cases', payload)
      .then(response => response.data.case),
  deleteCase: (caseId: number, rowVersion: number) =>
    api.delete<{ deleted: true; id: number }>(`/payroll/enforcement/cases/${caseId}`, {
      data: { row_version: rowVersion },
    }).then(response => response.data),
  addClaim: (caseId: number, payload: EnforcementClaimPayload) =>
    api.post<{ claim: EnforcementClaim }>(
      `/payroll/enforcement/cases/${caseId}/claims`,
      payload,
    ).then(response => response.data.claim),
  updateClaim: (
    caseId: number,
    claimId: number,
    payload: EnforcementClaimPayload & { row_version: number },
  ) =>
    api.put<{ claim: EnforcementClaim }>(
      `/payroll/enforcement/cases/${caseId}/claims/${claimId}`,
      payload,
    ).then(response => response.data.claim),
  deleteClaim: (caseId: number, claimId: number, rowVersion: number) =>
    api.delete<{
      deleted: true
      id: number
      case_id: number
      case_row_version: number
    }>(`/payroll/enforcement/cases/${caseId}/claims/${claimId}`, {
      data: { row_version: rowVersion },
    }).then(response => response.data),
  parties: (caseId: number) =>
    api.get<{ items: EnforcementCaseParty[] }>(
      `/payroll/enforcement/cases/${caseId}/parties`,
    ).then(response => response.data.items),
  appendParty: (caseId: number, payload: {
    party_role: EnforcementCaseParty['party_role']
    effective_from: string
    party_name: string
    party_reference?: string | null
    source_document_id: number
  }) =>
    api.post<{ party: EnforcementCaseParty }>(
      `/payroll/enforcement/cases/${caseId}/parties`,
      payload,
    ).then(response => response.data.party),
  claimBreakdowns: (caseId: number, claimId: number) =>
    api.get<{ items: EnforcementClaimBreakdown[] }>(
      `/payroll/enforcement/cases/${caseId}/claims/${claimId}/breakdowns`,
    ).then(response => response.data.items),
  appendClaimBreakdown: (caseId: number, claimId: number, payload: {
    principal_minor_units: number
    interest_minor_units: number
    costs_minor_units: number
    maintenance_minor_units: number
    source_document_id: number
    change_reason?: string | null
  }) =>
    api.post<{ breakdown: EnforcementClaimBreakdown }>(
      `/payroll/enforcement/cases/${caseId}/claims/${claimId}/breakdowns`,
      payload,
    ).then(response => response.data.breakdown),
  recipientInstructions: (caseId: number) =>
    api.get<{ items: EnforcementRecipientInstruction[] }>(
      `/payroll/enforcement/cases/${caseId}/recipient-instructions`,
    ).then(response => response.data.items),
  appendRecipientInstruction: (caseId: number, payload: {
    effective_from: string
    recipient_party_id: number
    payment_account_id: number
    source_document_id: number
    change_reason?: string | null
  }) =>
    api.post<{ instruction: EnforcementRecipientInstruction }>(
      `/payroll/enforcement/cases/${caseId}/recipient-instructions`,
      payload,
    ).then(response => response.data.instruction),
  updateEvidence: (
    caseId: number,
    payload: {
      evidence_complete: boolean
      recipient_verified: boolean
      row_version: number
      recipient_institution_id?: number | null
      // Oprava data účinnosti případu. Server ji přijme jen dokud je případ
      // ve stavu „přijato“, tedy dokud nevstoupil do žádného výpočtu.
      effective_from?: string
    },
  ) =>
    api.put<{ case: EnforcementCaseDetail }>(
      `/payroll/enforcement/cases/${caseId}/evidence`,
      payload,
    ).then(response => response.data.case),
  transition: (
    caseId: number,
    command: EnforcementCaseCommand,
    payload: {
      row_version: number
      reason?: string | null
      decision_document_id?: number | null
      // Jen u `release_to_administrator`: účet insolvenčního správce z katalogu.
      administrator_account_id?: number | null
    },
  ) =>
    api.post<{ case: EnforcementCaseDetail }>(
      `/payroll/enforcement/cases/${caseId}/commands/${command}`,
      payload,
    ).then(response => response.data.case),
  terminationNotices: (caseId: number) =>
    api.get<EnforcementTerminationNoticeOverview>(
      `/payroll/enforcement/cases/${caseId}/termination-notices`,
    ).then(response => response.data),
  generateTerminationNotice: (caseId: number, payload: {
    new_payer_name?: string | null
    new_payer_reference?: string | null
  }) =>
    api.post<EnforcementTerminationNotice>(
      `/payroll/enforcement/cases/${caseId}/termination-notices`,
      payload,
    ).then(response => response.data),
  markTerminationNoticeSent: (noticeId: number, payload: {
    sent_on: string
    channel: EnforcementTerminationNoticeChannel
  }) =>
    api.post<EnforcementTerminationNotice>(
      `/payroll/enforcement/termination-notices/${noticeId}/sent`,
      payload,
    ).then(response => response.data),
  enqueueTerminationNotice: (noticeId: number, recipientId: number, environment = 'production') =>
    api.post<{ outbox_id: number, created: boolean }>(
      `/payroll/enforcement/termination-notices/${noticeId}/isds`,
      { recipient_id: recipientId, environment },
    ).then(response => response.data),
  downloadTerminationNotice: async (noticeId: number): Promise<void> => {
    const response = await api.get<Blob>(
      `/payroll/enforcement/termination-notices/${noticeId}/pdf`,
      { responseType: 'blob' },
    )
    const objectUrl = URL.createObjectURL(response.data)
    try {
      const anchor = document.createElement('a')
      anchor.href = objectUrl
      anchor.download = `oznameni-skonceni-pomeru-${noticeId}.pdf`
      anchor.click()
    } finally {
      URL.revokeObjectURL(objectUrl)
    }
  },
  monthEvidence: (employeeId: number, period: string) =>
    api.get<{ evidence: EnforcementMonthEvidence }>(
      `/payroll/enforcement/people/${employeeId}/month/${period}/evidence`,
    ).then(response => response.data.evidence),
  saveMonthEvidence: (
    employeeId: number,
    period: string,
    payload: Omit<EnforcementMonthEvidence, 'id' | 'employee_id' | 'period_start'>,
  ) =>
    api.put<{ evidence: EnforcementMonthEvidence }>(
      `/payroll/enforcement/people/${employeeId}/month/${period}/evidence`,
      payload,
    ).then(response => response.data.evidence),
  insolvencyOptions: (employeeId: number, period: string) =>
    api.get<InsolvencyOptions>(
      `/payroll/insolvency/people/${employeeId}/month/${period}/options`,
    ).then(response => response.data),
  insolvencyEvidence: (employeeId: number, period: string) =>
    api.get<{ evidence: EnforcementMonthEvidence }>(
      `/payroll/insolvency/people/${employeeId}/month/${period}/evidence`,
    ).then(response => response.data.evidence),
  saveInsolvencyEvidence: (
    employeeId: number,
    period: string,
    payload: Omit<EnforcementMonthEvidence, 'id' | 'employee_id' | 'period_start'>,
  ) =>
    api.put<{ evidence: EnforcementMonthEvidence }>(
      `/payroll/insolvency/people/${employeeId}/month/${period}/evidence`,
      payload,
    ).then(response => response.data.evidence),
  cancelInsolvency: (employeeId: number, period: string, rowVersion: number) =>
    api.post<{ evidence: EnforcementMonthEvidence }>(
      `/payroll/insolvency/people/${employeeId}/month/${period}/commands/cancel`,
      { row_version: rowVersion },
    ).then(response => response.data.evidence),
  dependants: (employeeId: number) =>
    api.get<{ dependants: EnforcementDependant[] }>(
      `/payroll/enforcement/people/${employeeId}/dependants`,
    ).then(response => response.data.dependants),
  addDependant: (
    employeeId: number,
    payload: EnforcementDependantPayload,
  ) =>
    api.post<{ dependant: EnforcementDependant }>(
      `/payroll/enforcement/people/${employeeId}/dependants`,
      payload,
    ).then(response => response.data.dependant),
  /*
   * Oprava a smazání vyživované osoby. Nezabavitelnou částku řídí `valid_from`,
   * takže špatná platnost znamená sraženou částku proti zákonu — a dokud tyhle
   * dvě cesty nebyly, nešlo to napravit vůbec. Server je odmítne, jakmile podle
   * záznamu proběhl měsíční výpočet; v odpovědi pak nese `frozen_period`.
   */
  updateDependant: (
    employeeId: number,
    dependantId: number,
    payload: EnforcementDependantPayload & { row_version: number },
  ) =>
    api.put<{ dependant: EnforcementDependant }>(
      `/payroll/enforcement/people/${employeeId}/dependants/${dependantId}`,
      payload,
    ).then(response => response.data.dependant),
  deleteDependant: (
    employeeId: number,
    dependantId: number,
    rowVersion: number,
  ) =>
    api.delete<{ deleted: boolean, id: number }>(
      `/payroll/enforcement/people/${employeeId}/dependants/${dependantId}`,
      { data: { row_version: rowVersion } },
    ).then(response => response.data),
  cooperationCandidates: (environment: string) =>
    api.get<{ candidates: XmlzamCandidate[] }>(
      '/payroll/enforcement/cooperation/candidates',
      { params: { environment } },
    ).then(response => response.data.candidates),
  importCooperationRequest: (
    environment: string,
    inboxMessageId: number,
    documentFileId: number,
  ) => api.post<{
    request: { id: number; employee_id: number; created: boolean; request_identifier: string }
  }>('/payroll/enforcement/cooperation/requests/import', {
    environment,
    inbox_message_id: inboxMessageId,
    document_file_id: documentFileId,
  }).then(response => response.data.request),
  cooperationRequestDetail: (requestId: number, environment: string) =>
    api.get<{ request: XmlzamRequestDetail }>(
      `/payroll/enforcement/cooperation/requests/${requestId}`,
      { params: { environment } },
    ).then(response => response.data.request),
  previewCooperationResponse: (
    requestId: number,
    environment: string,
    caseId: number,
    periods: string[],
  ) => api.post<{ preview: XmlzamResponsePreview }>(
    `/payroll/enforcement/cooperation/requests/${requestId}/preview`,
    { environment, case_id: caseId, periods },
  ).then(response => response.data.preview),
  freezeCooperationResponse: (
    requestId: number,
    environment: string,
    caseId: number,
    periods: string[],
    idempotencyKey: string,
  ) => api.post<{ response: { id: number; created: boolean; xml_sha256: string } }>(
    `/payroll/enforcement/cooperation/requests/${requestId}/responses`,
    { environment, case_id: caseId, periods, idempotency_key: idempotencyKey },
  ).then(response => response.data.response),
  enqueueCooperationResponse: (responseId: number, environment: string, recipientId: number) =>
    api.post<{ dispatch: { outbox_id: number; created: boolean; dispatch_id: number } }>(
      `/payroll/enforcement/cooperation/responses/${responseId}/enqueue`,
      { environment, recipient_id: recipientId },
    ).then(response => response.data.dispatch),
}
