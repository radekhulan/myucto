import type { ChartAccount } from '@/api/accounting'
import type { OtherItem, OtherItemKind } from '@/api/otherItems'

/**
 * Popisek druhu ostatní položky: název vlastního druhu, jinak překlad vestavěného podle
 * strany. Mimo `@/api/otherItems`, aby jmenný prostor `other_items` netáhly moduly, které
 * API jen volají (banka, AI asistent).
 */
export function otherItemKindLabel(t: (key: string) => string, item: Pick<OtherItem, 'side' | 'kind' | 'kind_name'>): string {
  return item.kind_name || t(`other_items.kind_by_side.${item.side}.${item.kind}`)
}

/** Popisek položky seznamu druhů (vestavěný i vlastní). */
export function kindSettingLabel(t: (key: string) => string, kind: Pick<OtherItemKind, 'side' | 'builtin_code' | 'name'>): string {
  return kind.name || t(`other_items.kind_by_side.${kind.side}.${kind.builtin_code}`)
}

export function isEuroOtherItemBalanceAccount(code?: string | null): boolean {
  return ['315', '325', '461'].includes((code ?? '').slice(0, 3))
}

/**
 * Účet, který smí nést ostatní pohledávku (aktiva) nebo závazek (pasiva). Oboustranný účet
 * bez normální strany (336, 341–348, 373, 395 v osnově 504) nese obě strany.
 * Zrcadlo backendového SSOT `OtherItemBalanceAccount::fitsSide`.
 */
export function fitsOtherItemSide(account: Pick<ChartAccount, 'account_type' | 'normal_side'>, side: 'receivable' | 'payable'): boolean {
  if (account.account_type !== 'asset' && account.account_type !== 'liability') return false
  if (account.normal_side === null) return true
  return account.account_type === (side === 'receivable' ? 'asset' : 'liability')
}
