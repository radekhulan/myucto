import { nextTick } from 'vue'
import type { LegalKind, LegalRevision } from '@/api/nonprofitDppoTypes'

export interface ProfileForm { kind: LegalKind | ''; entity: string; nonbusiness: boolean; legalBasis: string; evidence: string; reason: string }
export interface AcceptanceForm { reference: string; reason: string; confirmed: boolean }
export interface SavingsForm { sourceId: number; costId: number; purpose: string; amount: string; evidence: string; activityConfirmed: boolean; activityReason: string; eventId: number; reverseReason: string }

export function profileFormOf(latest: LegalRevision | null | undefined): ProfileForm {
  const profile = latest?.profile
  return { kind: profile?.kind || '', entity: profile?.entity_type || '', nonbusiness: profile?.main_activity_nonbusiness || false, legalBasis: profile?.legal_basis || '', evidence: profile?.evidence || '', reason: '' }
}
/** § 18a odst. 5 ZDP: písmeno podle právní formy poplatníka se širokým základem daně. */
const BROAD_LETTERS: Record<string, string> = { public_university: 'a', public_research_institution: 'b', healthcare_provider: 'c', public_benefit_company: 'd', private_university_ops: 'd', ustav: 'e', private_university_ustav: 'e' }
/** § 17a odst. 2 ZDP: proč poplatník veřejně prospěšný není. */
const EXCLUDED_LETTERS: Record<string, string> = { public_broadcaster: 'b', professional_chamber: 'c', business_interest_body: 'c', family_foundation: 'f', foundation: 'f', endowment_fund: 'f' }
/** Ustanovení k výběru podle formy a postavení. Je to jen uložený text, výpočet z něj nic neodvozuje; prázdné = zbývá vlastní text. */
export function legalBasisOptions(entity: string, kind: LegalKind | ''): string[] {
  if (kind === 'svj') return ['§ 17a odst. 2 písm. e) ZDP']
  if (kind === 'narrow_vpp') return ['§ 17a odst. 1 ZDP']
  if (kind === 'broad_vpp') return BROAD_LETTERS[entity] ? [`§ 17a odst. 1 a § 18a odst. 5 písm. ${BROAD_LETTERS[entity]}) ZDP`] : []
  return kind === 'non_vpp' && EXCLUDED_LETTERS[entity] ? [`§ 17a odst. 2 písm. ${EXCLUDED_LETTERS[entity]}) ZDP`] : []
}
/** Zařazení závisí na osvobození členských příspěvků (§ 17a odst. 2 písm. c) ZDP), to aplikace neví. */
export const dependsOnContributions = (entity: string): boolean => entity === 'professional_chamber' || entity === 'business_interest_body'
export const emptyAcceptanceForm = (): AcceptanceForm => ({ reference: '', reason: '', confirmed: false })
export const emptySavingsForm = (sourceId = 0): SavingsForm => ({ sourceId, costId: 0, purpose: '', amount: '', evidence: '', activityConfirmed: false, activityReason: '', eventId: 0, reverseReason: '' })

/** Částka v haléřích; mezery mezi tisíci nevadí. Null = nečitelná nebo nulová. */
export function centsOf(value: string): string | null { const m = /^(\d+)(?:[,.](\d{1,2}))?$/.exec(value.replace(/\s/g, '')); if (!m) return null; const n = BigInt(m[1]!) * 100n + BigInt((m[2] || '').padEnd(2, '0')); return n > 0n ? String(n) : null }
/** Po neúplném odeslání převezme fokus první pole, které je potřeba doplnit. */
export async function focusFirstInvalid(root: ParentNode | null | undefined) {
  await nextTick()
  root?.querySelector<HTMLElement>('[aria-invalid=true]')?.focus()
}

/** Rozepsaný = liší se od výchozí podoby; výběr zdroje úspory sám o sobě rozepsaná práce není. */
export function differs<T extends object>(form: T, base: T, ignore: Array<keyof T> = []): boolean {
  return (Object.keys(base) as Array<keyof T>).some(key => !ignore.includes(key) && form[key] !== base[key])
}
