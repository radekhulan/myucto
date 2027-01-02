import type { FundingBudgetItem } from '@/api/nonprofitFundingWork'
import { percent } from './fundingConditions'
import { fundingCents } from './fundingMoney'
import { amountText, percentText } from './fundingDimensions'

/** Rozepsaná položka rozpočtu ve formuláři zdroje; `key` drží řádek při odebrání jiného. */
export interface ItemForm { key: number; title: string; accounts: string[]; cents: string; percent: string }

let last = 0
export function newItem(): ItemForm { return { key: ++last, title: '', accounts: [], cents: '', percent: '' } }

export function itemsForm(items: FundingBudgetItem[] = []): ItemForm[] {
 return items.map(i => ({ key: ++last, title: i.title, accounts: [...i.account_prefixes], cents: i.limit_cents != null ? amountText(i.limit_cents) : '', percent: i.limit_percent != null ? percentText(i.limit_percent) : '' }))
}

/** Co na položce chybí nebo je špatně; prázdné = jde uložit. */
export function itemProblem(item: ItemForm): '' | 'incomplete' | 'cents' | 'percent' {
 if (item.cents.trim() && !fundingCents(item.cents)) return 'cents'
 if (item.percent.trim() && !percent(item.percent)) return 'percent'
 return !item.title.trim() || !item.accounts.length || (!item.cents.trim() && !item.percent.trim()) ? 'incomplete' : ''
}

/** Položky k uložení; null = některá není vyplněná správně. */
export function itemsInput(items: ItemForm[]): FundingBudgetItem[] | null {
 return items.some(itemProblem) ? null : items.map(i => ({ title: i.title.trim(), account_prefixes: i.accounts, limit_cents: i.cents.trim() ? fundingCents(i.cents) : null, limit_percent: i.percent.trim() ? percent(i.percent) : null }))
}
