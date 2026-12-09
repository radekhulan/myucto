import type { PartnerChangeBlock, PartnerDocumentCheck } from '@/api/partnerIdentity'

type Translate = (key: string, params?: Record<string, unknown>) => string

/** IČO bez mezer, doplněné na 8 míst (starší karty mají IČO bez úvodní nuly). */
export function normalizeIc(ic: string | null | undefined): string {
  const digits = (ic ?? '').replace(/\D/g, '')
  return digits === '' ? '' : digits.padStart(8, '0')
}

/** DIČ bez mezer a bez prefixu CZ (stejně jako CounterpartyDic::same na backendu). */
export function normalizeDic(dic: string | null | undefined): string {
  return (dic ?? '').toUpperCase().replace(/[^0-9A-Z]/g, '').replace(/^CZ/, '')
}

export interface PartnerIdentityMismatch {
  field: 'ic' | 'dic'
  document: string | null
  card: string | null
}

/**
 * Rozdíly IČO / DIČ mezi údaji uloženými na dokladu a kartou partnera. Bez uložených
 * údajů (nový doklad, koncept vydané faktury) nebo pro jinou kartu, než má doklad
 * (v editoru vybraný jiný partner), se neporovnává nic.
 */
export function partnerIdentityMismatches(
  check: PartnerDocumentCheck | null | undefined,
  card: { id?: number | null; ic?: string | null; dic?: string | null } | null | undefined,
): PartnerIdentityMismatch[] {
  if (!check || !check.has_snapshot || !card) return []
  if (card.id != null && check.partner_id && card.id !== check.partner_id) return []
  const out: PartnerIdentityMismatch[] = []
  if (normalizeIc(check.document_ic) !== normalizeIc(card.ic)) {
    out.push({ field: 'ic', document: check.document_ic, card: card.ic ?? null })
  }
  if (normalizeDic(check.document_dic) !== normalizeDic(card.dic)) {
    out.push({ field: 'dic', document: check.document_dic, card: card.dic ?? null })
  }
  return out
}

/** Proč údaje partnera na dokladu nejde převzít z karty (zašednutá akce). */
export function partnerChangeBlockedText(t: Translate, blocked: PartnerChangeBlock | null | undefined): string | null {
  if (!blocked) return null
  if (blocked.reason === 'filed') return t('client.partner_identity.blocked_filed', { filed: blocked.filed ?? '' })
  if (blocked.reason === 'cancelled') return t('client.partner_identity.blocked_cancelled')
  return t('client.partner_identity.blocked_period_closed')
}
