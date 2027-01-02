import type { FundingCondition, FundingDimensionSettings } from '@/api/nonprofitFundingWork'
import { fundingCents } from './fundingMoney'
import { amountText, percentText } from './fundingDimensions'

/** Rozepsaná nastavení nákladů z dimenzí ve formuláři zdroje. */
export interface ConditionsForm { action: FundingCondition[]; funded: FundingCondition[]; accounts: string[]; share: 'none' | 'percent' | 'budget'; percent: string; budget: string }

export function conditionsForm(source?: FundingDimensionSettings): ConditionsForm {
 return {
  action: [...(source?.conditions?.action || [])], funded: [...(source?.conditions?.funded || [])], accounts: [...(source?.action_account_prefixes || [])],
  share: source?.max_share_percent != null ? 'percent' : source?.action_budget_cents != null ? 'budget' : 'none',
  percent: source?.max_share_percent != null ? percentText(source.max_share_percent) : '', budget: source?.action_budget_cents != null ? amountText(source.action_budget_cents) : '',
 }
}

/** Podíl ve formátu, který server přijme; null = neplatný zápis. */
export function percent(value: string): string | null {
 const text = value.trim().replace(',', '.')
 return /^\d{1,3}(\.\d{1,4})?$/.test(text) && Number(text) > 0 && Number(text) <= 100 ? text : null
}

/** Nastavení k uložení; null = podíl není vyplněný správně. Bez nákladů akce ostatní pole neplatí, formulář si je jen pamatuje. */
export function conditionsInput(form: ConditionsForm): Required<Omit<FundingDimensionSettings, 'budget_items'>> | null {
 if (!form.action.length) return { conditions: { action: [], funded: [] }, action_account_prefixes: [], max_share_percent: null, action_budget_cents: null }
 const share = form.share === 'percent' ? percent(form.percent) : null, budget = form.share === 'budget' ? fundingCents(form.budget) : null
 if ((form.share === 'percent' && !share) || (form.share === 'budget' && !budget)) return null
 return { conditions: { action: form.action, funded: form.funded }, action_account_prefixes: form.accounts, max_share_percent: share, action_budget_cents: budget }
}
