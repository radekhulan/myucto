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

/** Zrcadlo backendového `OtherItemService::EUR_SETTLEMENT_ACCOUNTS`. */
const EURO_OTHER_ITEM_ACCOUNTS = ['315', '325', '351', '355', '361', '364', '365', '366', '461', '471', '472', '473', '474', '478', '479']

export function isEuroOtherItemBalanceAccount(code?: string | null): boolean {
  return EURO_OTHER_ITEM_ACCOUNTS.includes((code ?? '').slice(0, 3))
}

/**
 * Oboustranné zúčtovací účty výkazu (zůstatek podle znaménka do aktiv i pasiv) bez 341 a 343,
 * jejichž předpisy vlastní daňový modul. Zrcadlo `OtherItemBalanceAccount::twoSidedAccounts`.
 */
const TWO_SIDED_ACCOUNTS = ['336', '342', '345', '346', '348', '373']

/**
 * Účet, který smí nést ostatní pohledávku (aktiva) nebo závazek (pasiva). Oboustranný
 * zúčtovací účet bez normální strany nese obě strany, ostatní účty jen stranu podle typu.
 * Zrcadlo backendového SSOT `OtherItemBalanceAccount::fitsSide`; definici účtu bere dnešní,
 * k datu zápisu ji posoudí server při zaúčtování.
 */
export function fitsOtherItemSide(
  account: Pick<ChartAccount, 'account_code' | 'account_type' | 'normal_side'>,
  side: 'receivable' | 'payable',
): boolean {
  if (account.account_type !== 'asset' && account.account_type !== 'liability') return false
  const synthetic = account.account_code.replace(/\D+/g, '').slice(0, 3)
  if (account.normal_side === null && TWO_SIDED_ACCOUNTS.includes(synthetic)) return true
  return account.account_type === (side === 'receivable' ? 'asset' : 'liability')
}
