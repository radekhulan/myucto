import type { RouteLocationRaw } from 'vue-router'
import type { ReadinessStep } from '@/api/nonprofitDppoTypes'
import { PENDING_RESULT_CODE } from '@/utils/resultDecisionLink'

export const NOT_ACCEPTED_CODE = 'nonprofit_dppo_calculation_not_accepted'
export const SOURCES_INCOMPLETE_CODE = 'nonprofit_dppo_sources_incomplete'
/** Potvrzené posouzení už neodpovídá podkladům, i když jde jen o dřívější rok, na který navazuje. */
export const RECEIPT_INVALID_CODE = 'nonprofit_dppo_j6_receipt_invalid'

/** Výpočet přiznání: `mismatch` = důkaz nesouhlasí s obdobím, `rejected` = server ho odmítl (4xx), `forbidden` = chybí právo číst výkazy. */
export type NativeResult = 'none' | 'ok' | 'preliminary' | 'mismatch' | 'network' | 'rejected' | 'forbidden'

/** Selhaný krok ověření, kterým se začíná. Server jich umí vrátit víc; profil je první krok postupu, bez něj posouzení založit nejde. */
export function firstFailedStep(steps: readonly ReadinessStep[] | undefined): ReadinessStep | null {
  const failed = (steps ?? []).filter(step => step.status === 'failed')
  return failed.find(step => step.step === 'legal_profile') ?? failed[0] ?? null
}

/** Kde se v daňovém posouzení opraví to, co ověření odmítlo; stejně u řádku připravenosti i v kroku posouzení. `assessmentId` = revize, kterou ověření odmítlo: druhá stránka ji sama od platné nepozná. */
export function assessmentFix(period: number, step: Pick<ReadinessStep, 'step' | 'code'>, canWriteAccounting: boolean, assessmentId?: number | null): { to: RouteLocationRaw; label: string } {
  const to = { name: 'accounting-nonprofit-tax', params: { id: String(period) } }
  if (step.code === SOURCES_INCOMPLETE_CODE) return { to: { ...to, query: { findings: '1', ...(canWriteAccounting ? { bulk: '1' } : {}) } }, label: canWriteAccounting ? 'nonprofitDppo.readiness.links.complete' : 'nonprofitDppo.readiness.links.show_lines' }
  const query = { ...(step.step === 'sources' ? { findings: '1' } : {}), ...(step.code === RECEIPT_INVALID_CODE && assessmentId ? { rejected_assessment: String(assessmentId) } : {}) }
  return { to: Object.keys(query).length ? { ...to, query } : to, label: 'nonprofitDppo.readiness.links.sources' }
}

export interface NextStepState {
  loading: boolean
  /** Zápis s neznámým výsledkem: vše ostatní je zamčené. */
  uncertain: boolean
  loadFailed: boolean
  /** Podklady se změnily jinde a stránka drží rozepsané údaje, takže se sama znovu nenačte. */
  outdated: boolean
  hasPeriods: boolean
  periodSelected: boolean
  /** Otevřená rekapitulace profilu nebo úspory. */
  reviewOpen: boolean
  /** Formulář, který si uživatel sám otevřel. */
  form: 'profile' | 'accept' | 'revoke' | null
  /** Období leží v podporovaných pravidlech a má rámec 504. */
  supported: boolean
  hasProfile: boolean
  periodLocked: boolean
  /** Krok před ověřením, který má box Postup na řadě. Nenačtený stav je null: nabídne se ověření připravenosti. */
  stepTodo: 'profile' | 'assessment' | null
  /** Seznam kroků vede ověření jako nedostupné nebo čekající: nic dalšího by neřeklo a plné tlačítko nemá. */
  readinessWaits: boolean
  readinessChecked: boolean
  calculationReady: boolean
  failedStep: Pick<ReadinessStep, 'step' | 'code'> | null
  native: NativeResult
  /** Kód, který blokuje dokončení přiznání; null = dokončení je povolené. */
  finalizeBlock: string | null
  accepted: boolean
  filingReady: boolean
  can: { manage: boolean; writeAccounting: boolean; createPeriod: boolean; accept: boolean }
}

/** Jediná plná akce obrazovky. Akce s koncovkou `Form` a `retry` stojí v kartě, ostatní v horní liště. */
export type NextStep =
  | 'none' | 'refresh' | 'createPeriod' | 'check' | 'findings' | 'assessment' | 'editProfile' | 'resultDecision' | 'accept' | 'openFiling'
  | 'retry' | 'confirmForm' | 'profileForm' | 'acceptForm' | 'revokeForm'

/**
 * Další krok podle stavu; platí první vyhovující podmínka. Rozhoduje jen kód chyby, nikdy počet řádků, který dorazí později.
 * Chybí-li ke kroku právo, plná akce není žádná a karta řekne, kdo krok udělá.
 */
export function nonprofitDppoNextStep(s: NextStepState): NextStep {
  if (s.loading) return 'none'
  if (s.uncertain) return 'retry'
  if (s.loadFailed || s.outdated) return 'refresh'
  if (!s.hasPeriods) return s.can.createPeriod ? 'createPeriod' : 'none'
  if (!s.periodSelected) return 'none'
  if (s.reviewOpen) return 'confirmForm'
  if (s.form) return s.form === 'profile' ? 'profileForm' : s.form === 'accept' ? 'acceptForm' : 'revokeForm'
  if (!s.supported) return 'none'
  if (!s.hasProfile) return s.periodLocked || !s.can.manage ? 'none' : 'profileForm'
  // Bez potvrzeného posouzení nebo s odmítnutým profilem by ověření jen ohlásilo, že chybí.
  if (!s.readinessChecked) return s.stepTodo && s.can.manage ? (s.stepTodo === 'profile' ? 'editProfile' : 'assessment') : s.readinessWaits ? 'none' : 'check'
  if (!s.calculationReady) return failedStepAction(s)
  if (s.native === 'network' || s.native === 'mismatch') return 'check'
  if (s.native === 'rejected' || s.native === 'preliminary') return 'none'
  if (s.finalizeBlock !== null && s.finalizeBlock !== NOT_ACCEPTED_CODE) return 'none'
  if (s.filingReady && s.accepted) return 'openFiling'
  if (!s.accepted) return s.can.accept ? 'accept' : 'none'
  return 'none'
}

function failedStepAction(s: NextStepState): NextStep {
  const step = s.failedStep?.step
  const assessment = step === 'sources' || step === 'profile_match'
  if (assessment && s.periodLocked) return 'none'
  if (s.failedStep?.code === SOURCES_INCOMPLETE_CODE) return s.can.writeAccounting ? 'findings' : 'none'
  if (assessment) return s.can.manage ? 'assessment' : 'none'
  if (step === 'legal_profile') return s.periodLocked || !s.can.manage ? 'none' : 'editProfile'
  if (s.failedStep?.code === PENDING_RESULT_CODE) return s.can.manage ? 'resultDecision' : 'none'
  return 'check'
}

/** Akceptace má smysl, jen když přiznání neblokuje jiný důvod než ona sama; ten jiný nese karta nebo operace. Neříká, že akceptovat jde hned. */
export function nonprofitDppoAcceptanceHelps(s: { supported: boolean; formPeriodUnsupported: boolean; nativeReason: string; finalize: { allowed: boolean; code: string | null } | null | undefined }): boolean {
  return s.supported && !s.formPeriodUnsupported && !s.nativeReason && (!s.finalize || s.finalize.allowed || s.finalize.code === NOT_ACCEPTED_CODE)
}
