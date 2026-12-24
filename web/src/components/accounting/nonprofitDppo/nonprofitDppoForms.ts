import type { LegalKind, LegalRevision } from '@/api/nonprofitDppoTypes'

export interface ProfileForm { kind: LegalKind | ''; entity: string; nonbusiness: boolean; legalBasis: string; evidence: string; reason: string }
export interface AcceptanceForm { reference: string; reason: string; confirmed: boolean }
export interface SavingsForm { sourceId: number; costId: number; purpose: string; amount: string; evidence: string; activityConfirmed: boolean; activityReason: string; eventId: number; reverseReason: string }

export function profileFormOf(latest: LegalRevision | null | undefined): ProfileForm {
  const profile = latest?.profile
  return { kind: profile?.kind || '', entity: profile?.entity_type || '', nonbusiness: profile?.main_activity_nonbusiness || false, legalBasis: profile?.legal_basis || '', evidence: profile?.evidence || '', reason: '' }
}
export const emptyAcceptanceForm = (): AcceptanceForm => ({ reference: '', reason: '', confirmed: false })
export const emptySavingsForm = (sourceId = 0): SavingsForm => ({ sourceId, costId: 0, purpose: '', amount: '', evidence: '', activityConfirmed: false, activityReason: '', eventId: 0, reverseReason: '' })

/** Rozepsaný = liší se od výchozí podoby; výběr zdroje úspory sám o sobě rozepsaná práce není. */
export function differs<T extends object>(form: T, base: T, ignore: Array<keyof T> = []): boolean {
  return (Object.keys(base) as Array<keyof T>).some(key => !ignore.includes(key) && form[key] !== base[key])
}
