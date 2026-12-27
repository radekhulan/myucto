import { api } from './client'
import { useSupplierStore } from '@/stores/supplier'
import { requestSupplierId } from '@/workspace/supplierContext'
import type {
  J6ActivityRow, J6AssessmentCompletion, J6AssessmentHistoryPage, J6AssessmentSummary, J6ConfirmRequest,
  J6ConvertRequest, J6CurrentDraft, J6CurrentSourceHeader, J6DecisionRow, J6DocumentFormat, J6PeriodSummary, J6WithdrawRequest, J6DraftCollectionPage, J6DraftEnvelope, J6DraftOpenRequest,
  J6DraftResetRequest, J6DraftSourcePage, J6SourceFilter, J6AssessmentSourcePage, J6PinLegalProfileRequest, J6FrozenCalculationPage, J6FrozenKind, J6FrozenSourcePage,
  J6LinkRow, J6MemberRow, J6PatchRequest, J6PoolKind, J6PoolRow, J6PreviewKind, J6PreviewPage,
  J6PreviewReceipt, J6ReceiptCandidateFacts, J6ReceiptCandidatePage, J6SourceGroupCheck, J6SourceGroupCheckRequest, J6SourceGroupPage, J6SourceGroupRowPage, J6ClassificationBatch, J6ClassificationPreview, J6ClassificationRequest, J6ClassificationResult, J6SourceFindingFilter, J6SourceFindingPage, J6SourceFindingSummary,
  J6TaxActivity, J6TaxDecision, J6TaxFundingLink, J6TaxPool, J6Proposal, J6ResolveProposalsRequest, J6RestoreContext, J6RestoreKind, J6RestorePage, J6RestorePreview, J6RestorePreviewRequest, J6RestoreRequest,
} from './nonprofitTaxJ6Types'

const PAGE_LIMIT = 100
const MAX_BATCH = 500
const collectionNames = ['decisions', 'activities', 'funding-pools', 'funding-links'] as const
type CollectionName = typeof collectionNames[number]

export function options(supplier: number) {
  const requested = requestSupplierId()
  const store = useSupplierStore()
  if (!Number.isSafeInteger(supplier) || supplier <= 0 || (requested !== null ? Number(requested) !== supplier : !store.domainLocked || store.currentSupplierId !== supplier)) {
    throw new Error('nonprofitTaxJ6.supplierChanged')
  }
  return { headers: { 'X-Supplier-Id': String(supplier) } }
}
function bounded(limit = PAGE_LIMIT) {
  if (!Number.isSafeInteger(limit) || limit < 1 || limit > PAGE_LIMIT) throw new Error('nonprofitTaxJ6.pageLimit')
  return limit
}
function batch<T, D>(body: J6PatchRequest<T, D>) {
  if (!Number.isSafeInteger(body.expected_revision) || body.expected_revision <= 0 || body.upserts.length + body.deletes.length > MAX_BATCH) {
    throw new Error('nonprofitTaxJ6.batchLimit')
  }
  return body
}
function base(period: number) { return `/accounting/periods/${period}/nonprofit-tax` }
function draft(period: number, id: number) { return `${base(period)}/drafts/${id}` }
function params(after: string | null | undefined, limit: number) { return { ...(after ? { after } : {}), limit: bounded(limit) } }
function getCollection<T>(supplier: number, period: number, id: number, name: CollectionName, after?: string | null, limit = PAGE_LIMIT) {
  return api.get<J6DraftCollectionPage<T>>(`${draft(period, id)}/${name}`, { ...options(supplier), params: params(after, limit) }).then(r => r.data)
}
function patchCollection<T, D>(supplier: number, period: number, id: number, name: CollectionName, body: J6PatchRequest<T, D>) {
  return api.patch<J6DraftEnvelope>(`${draft(period, id)}/${name}`, batch(body), options(supplier)).then(r => r.data)
}
function segment(value: string) { return encodeURIComponent(value) }
/** Jen zadané filtry: bez filtru server vrací stránky i kurzory beze změny. */
function sourceFilter(filter: J6SourceFilter): Record<string, string> {
  const out: Record<string, string> = {}
  if (filter.account_id) out.account_id = String(filter.account_id)
  if (filter.kind) out.kind = filter.kind
  if (filter.activity_kind_id) out.activity_kind_id = String(filter.activity_kind_id)
  if (filter.decided) out.decided = filter.decided
  if (filter.source_id) out.source_id = filter.source_id
  if (filter.group) out.group = filter.group
  return out
}

export const nonprofitTaxJ6Api = {
  currentSource: (supplier: number, period: number) => api.get<J6CurrentSourceHeader>(`${base(period)}/source`, options(supplier)).then(r => r.data),
  openDraft: (supplier: number, period: number, body: J6DraftOpenRequest) => api.post<J6DraftEnvelope>(`${base(period)}/draft`, body, options(supplier)).then(r => r.data),
  getDraft: (supplier: number, period: number, id: number) => api.get<J6DraftEnvelope>(draft(period, id), options(supplier)).then(r => r.data),
  resetDraft: (supplier: number, period: number, id: number, body: J6DraftResetRequest) => api.post<J6DraftEnvelope>(`${draft(period, id)}/reset`, body, options(supplier)).then(r => r.data),
  pinLegalProfile: (supplier: number, period: number, id: number, body: J6PinLegalProfileRequest) => api.post<J6DraftEnvelope>(`${draft(period, id)}/legal-profile`, body, options(supplier)).then(r => r.data),
  restorePreview: (supplier: number, period: number, id: number, body: J6RestorePreviewRequest) => api.post<J6RestorePreview>(`${draft(period, id)}/restore-preview`, body, options(supplier)).then(r => r.data),
  restorePreviewPage: (supplier: number, period: number, id: number, token: string, kind: J6RestoreKind, page = 0) => api.get<J6RestorePage>(`${draft(period, id)}/restore-previews/${segment(token)}/${kind}`, { ...options(supplier), params: { page } }).then(r => r.data),
  restore: (supplier: number, period: number, id: number, body: J6RestoreRequest) => api.post<J6DraftEnvelope>(`${draft(period, id)}/restore`, body, options(supplier)).then(r => r.data),
  proposals: (supplier: number, period: number, id: number, after?: string | null, limit = PAGE_LIMIT) => api.get<J6DraftCollectionPage<J6Proposal> & J6RestoreContext>(`${draft(period, id)}/proposals`, { ...options(supplier), params: params(after, limit) }).then(r => r.data),
  resolveProposals: (supplier: number, period: number, id: number, body: J6ResolveProposalsRequest) => {
    if (!Number.isSafeInteger(body.expected_revision) || body.expected_revision <= 0 || body.apply.length + body.dismiss.length > MAX_BATCH) throw new Error('nonprofitTaxJ6.batchLimit')
    return api.post<J6DraftEnvelope>(`${draft(period, id)}/proposals/resolve`, body, options(supplier)).then(r => r.data)
  },
  draftSource: (supplier: number, period: number, id: number, after?: string | null, limit = PAGE_LIMIT, filter: J6SourceFilter = {}) => api.get<J6DraftSourcePage>(`${draft(period, id)}/source`, { ...options(supplier), params: { ...sourceFilter(filter), ...params(after, limit) } }).then(r => r.data),
  /** Částečný souhrn skupin podkladu konceptu (nejvýš 40 chunků snímku na volání); části sčítá klient podle klíče skupiny. */
  sourceGroups: (supplier: number, period: number, id: number, after?: string | null) => api.get<J6SourceGroupPage>(`${draft(period, id)}/source-groups`, { ...options(supplier), params: after ? { after } : {} }).then(r => r.data),
  /** Řádky jedné skupiny po nejvýše 500 (= dávka zápisu); `undecided` jen nerozhodnuté. */
  sourceGroupRows: (supplier: number, period: number, id: number, group: string, undecided: boolean, after?: string | null) => api.get<J6SourceGroupRowPage>(`${draft(period, id)}/source-groups/rows`, { ...options(supplier), params: { group, ...(undecided ? { undecided: '1' } : {}), ...(after ? { after } : {}) } }).then(r => r.data),
  /** Ověření šablony rozhodnutí skupiny nad jednou stránkou seznamu skupiny (nejvýš 500 řádků); nic nezapisuje. */
  sourceGroupCheck: (supplier: number, period: number, id: number, body: J6SourceGroupCheckRequest) => {
    if (!Number.isSafeInteger(body.revision) || body.revision <= 0 || body.source_ids.length === 0 || body.source_ids.length > MAX_BATCH) throw new Error('nonprofitTaxJ6.batchLimit')
    return api.post<J6SourceGroupCheck>(`${draft(period, id)}/source-groups/check`, body, options(supplier)).then(r => r.data)
  },
  /** Podklad potvrzeného posouzení s kontextem dokladů (interní routa plochy; veřejná `frozenSource` zůstává). */
  /**
   * Řádky přijetí, které smí odkazovat rozhodnutí k řádku podkladu `sourceId`; `title` = titul rozhodnutí (`gift` zapne kontroly daru).
   * `sourceCheck` = token `source_check` z předchozí odpovědi téhož řádku: server podklady znovu neověřuje, dokud token platí.
   */
  receiptCandidates: (supplier: number, period: number, id: number, sourceId: string, title?: string, facts: J6ReceiptCandidateFacts = {}, after?: string | null, sourceCheck?: string | null, limit = PAGE_LIMIT) => api.get<J6ReceiptCandidatePage>(`${draft(period, id)}/receipt-candidates`, { ...options(supplier), params: {
    source_id: sourceId, ...(title ? { title } : {}),
    ...(facts.claim_exemption !== undefined ? { claim_exemption: String(facts.claim_exemption) } : {}),
    ...(facts.asset_purpose !== undefined ? { asset_purpose: String(facts.asset_purpose) } : {}),
    ...(facts.receipt_regime ? { receipt_regime: facts.receipt_regime } : {}),
    ...(sourceCheck ? { source_check: sourceCheck } : {}),
    ...params(after, limit) } }).then(r => r.data),
  assessmentSource: (supplier: number, period: number, id: number, after?: string | null, limit = PAGE_LIMIT, filter: Omit<J6SourceFilter, 'decided'> = {}) => api.get<J6AssessmentSourcePage>(`${base(period)}/assessments/${id}/source`, { ...options(supplier), params: { ...sourceFilter(filter), ...params(after, limit) } }).then(r => r.data),
  decisions: (supplier: number, period: number, id: number, after?: string | null, limit = PAGE_LIMIT) => getCollection<J6DecisionRow>(supplier, period, id, 'decisions', after, limit),
  activities: (supplier: number, period: number, id: number, after?: string | null, limit = PAGE_LIMIT) => getCollection<J6ActivityRow>(supplier, period, id, 'activities', after, limit),
  fundingPools: (supplier: number, period: number, id: number, after?: string | null, limit = PAGE_LIMIT) => getCollection<J6PoolRow>(supplier, period, id, 'funding-pools', after, limit),
  fundingLinks: (supplier: number, period: number, id: number, after?: string | null, limit = PAGE_LIMIT) => getCollection<J6LinkRow>(supplier, period, id, 'funding-links', after, limit),
  fundingMembers: (supplier: number, period: number, id: number, kind: J6PoolKind, anchor: string, after?: string | null, limit = PAGE_LIMIT) => api.get<J6DraftCollectionPage<J6MemberRow>>(`${draft(period, id)}/funding-pools/${kind}/${segment(anchor)}/members`, { ...options(supplier), params: params(after, limit) }).then(r => r.data),
  patchDecisions: (supplier: number, period: number, id: number, body: J6PatchRequest<{ source_id: string; payload: J6TaxDecision }, { source_id: string }>) => patchCollection(supplier, period, id, 'decisions', body),
  patchActivities: (supplier: number, period: number, id: number, body: J6PatchRequest<{ activity_kind_id: string; payload: J6TaxActivity }, { activity_kind_id: string }>) => patchCollection(supplier, period, id, 'activities', body),
  patchFundingPools: (supplier: number, period: number, id: number, body: J6PatchRequest<{ pool_kind: J6PoolKind; anchor: string; payload: J6TaxPool }, { pool_kind: J6PoolKind; anchor: string }>) => patchCollection(supplier, period, id, 'funding-pools', body),
  patchFundingLinks: (supplier: number, period: number, id: number, body: J6PatchRequest<{ source_id: string; cost_id: string; payload: J6TaxFundingLink }, { source_id: string; cost_id: string }>) => patchCollection(supplier, period, id, 'funding-links', body),
  patchFundingMembers: (supplier: number, period: number, id: number, kind: J6PoolKind, anchor: string, body: J6PatchRequest<string, string>) => api.patch<J6DraftEnvelope>(`${draft(period, id)}/funding-pools/${kind}/${segment(anchor)}/members`, batch(body), options(supplier)).then(r => r.data),
  preview: (supplier: number, period: number, id: number, expectedRevision: number) => api.post<J6PreviewReceipt>(`${draft(period, id)}/preview`, { expected_revision: expectedRevision }, options(supplier)).then(r => r.data),
  previewPage: (supplier: number, period: number, id: number, token: string, kind: J6PreviewKind, page = 0) => api.get<J6PreviewPage>(`${draft(period, id)}/previews/${token}/${kind}`, { ...options(supplier), params: { page } }).then(r => r.data),
  confirm: (supplier: number, period: number, id: number, body: J6ConfirmRequest) => api.post<J6AssessmentCompletion>(`${draft(period, id)}/confirm`, body, options(supplier)).then(r => r.data),
  history: (supplier: number, period: number, after?: string | null, limit = PAGE_LIMIT) => api.get<J6AssessmentHistoryPage>(`${base(period)}/history`, { ...options(supplier), params: params(after, limit) }).then(r => r.data),
  assessment: (supplier: number, id: number) => api.get<J6AssessmentSummary>(`/accounting/nonprofit-tax-assessments/${id}`, options(supplier)).then(r => r.data),
  frozenSource: (supplier: number, id: number, after?: string | null, limit = PAGE_LIMIT) => api.get<J6FrozenSourcePage>(`/accounting/nonprofit-tax-assessments/${id}/source`, { ...options(supplier), params: params(after, limit) }).then(r => r.data),
  frozenPage: (supplier: number, id: number, kind: J6FrozenKind, after?: string | null, limit = PAGE_LIMIT) => api.get<J6FrozenCalculationPage>(`/accounting/nonprofit-tax-assessments/${id}/${kind}`, { ...options(supplier), params: params(after, limit) }).then(r => r.data),
  export: (supplier: number, id: number) => api.get(`/accounting/nonprofit-tax-assessments/${id}/export`, { ...options(supplier), responseType: 'blob' }),
  document: (supplier: number, id: number, format: J6DocumentFormat) => api.get(`/accounting/nonprofit-tax-assessments/${id}/summary.${format}`, { ...options(supplier), responseType: 'blob' }),
  periodSummary: (supplier: number, period: number) => api.get<J6PeriodSummary>(`${base(period)}/summary`, options(supplier)).then(r => r.data),
  sourceFindings: (supplier: number, period: number) => api.get<J6SourceFindingSummary>(`${base(period)}/source-findings`, options(supplier)).then(r => r.data),
  sourceFindingLines: (supplier: number, period: number, filter: J6SourceFindingFilter, after?: string | null, limit = 50) => api.get<J6SourceFindingPage>(`${base(period)}/source-findings/lines`, { ...options(supplier), params: { ...(filter.code ? { code: filter.code } : {}), ...(filter.account ? { account: filter.account } : {}), ...params(after, limit) } }).then(r => r.data),
  classificationPreview: (supplier: number, period: number, body: J6ClassificationRequest) => api.post<J6ClassificationPreview>(`${base(period)}/source-classification/preview`, body, options(supplier)).then(r => r.data),
  classificationApply: (supplier: number, period: number, body: J6ClassificationRequest & { plan_hash: string; reason: string; confirm: true }) => api.post<J6ClassificationResult>(`${base(period)}/source-classification`, body, options(supplier)).then(r => r.data),
  classificationHistory: (supplier: number, period: number) => api.get<{ items: J6ClassificationBatch[] }>(`${base(period)}/source-classification`, options(supplier)).then(r => r.data),
  /** currentInputHash = otisk aktuálních podkladů z přehledu období; server z něj odvodí příznak zastaralých podkladů. */
  currentDraft: (supplier: number, period: number, currentInputHash?: string | null) => api.get<J6CurrentDraft>(`${base(period)}/draft`,
    { ...options(supplier), ...(currentInputHash ? { params: { current_input_hash: currentInputHash } } : {}) }).then(r => r.data),
  withdraw: (supplier: number, period: number, id: number, body: J6WithdrawRequest) => api.post<J6AssessmentCompletion>(`${base(period)}/assessments/${id}/withdraw`, body, options(supplier)).then(r => r.data),
  convert: (supplier: number, period: number, id: number, body: J6ConvertRequest) => api.post<J6AssessmentCompletion>(`${base(period)}/assessments/${id}/convert`, body, options(supplier)).then(r => r.data),
}
