import type { AccountingPeriod } from '@/api/accounting'
import type { J6HistoryHead } from '@/api/nonprofitTaxJ6Types'
import type { NonprofitDppoStepKey } from '@/components/accounting/nonprofitTax/nonprofitTaxSteps'
import type { AcceptanceState, LegalCapabilities, LegalRevision, ReadinessStep } from '@/api/nonprofitDppoTypes'


/** Stav obrazovky DPPO pro stránku nad ní (událost `status`). Vždy celý, nikdy starý stav s novým obdobím. */
export interface NonprofitDppoStatus {
  supplier: number
  /** Vybrané období; null = zatím nevybrané nebo firma žádné nemá. */
  period: AccountingPeriod | null
  /** Plocha právě čte nebo zapisuje: její akce teď nic neudělají. */
  locked: boolean
  /** Údaje období se teprve načítají, hodnoty níže ještě neplatí. */
  loading: boolean
  /** Potvrzený profil období; null bez `loading` a `profileError` = nepotvrzený. */
  profile: LegalRevision | null
  profileError: boolean
  readiness: { checked: boolean; /** Ověření prošlo, ale výpočet přiznání se nenačetl nebo mu neodpovídá: ověřuje se znovu. */ reload: boolean; calculationReady: boolean; steps: ReadinessStep[] }
  /** Poslední revize daňového posouzení období; null = neznámá. */
  assessment: J6HistoryHead | null
  acceptance: AcceptanceState | null
  acceptanceError: boolean
  /** Přiznání neblokuje jiný důvod než chybějící akceptace; že akceptovat jde hned, to neříká. Bez načteného období false. */
  acceptanceHelps: boolean
  /** Stejná podmínka jako u akce Otevřít přiznání a podání. */
  filingReady: boolean
  /** Podklady se změnily jinde a plocha je kvůli rozepsaným údajům ještě neobnovila: ostatní údaje už neplatí. */
  outdated: boolean
  /** Načtené přiznání je dokončené; bez načteného přiznání false. */
  finalized: boolean
  /** Uložené snížení základu daně v Kč; null = přiznání se zatím nenačetlo. */
  reduction: number | null
  /** Firma má úsporu k použití, nebo se úspory nenačetly: krok se ukazuje. */
  /** Úspory se nenačetly, poslední známý stav už nemusí platit. */
  savingsFailed: boolean
  savings: boolean
  /** Použitá a zbývající úspora vybraného období v haléřích; null = nic se nepoužilo. */
  savingsUsed: { used: number; remaining: number } | null
  /** Kroky s rozepsaným formulářem. */
  unsaved: NonprofitDppoStepKey[]
  /** Zveřejněná struktura přiznání začátek období nepřijímá. */
  formPeriodUnsupported: boolean
  /** Proč období nemá akceptaci ani přiznání; null = má je. */
  returnBlock: NonprofitDppoReturnBlock | null
}

/** `message` serveru, když období nejde ani spočítat; null = výpočet jde, jen formulář období nepřijímá. */
export interface NonprofitDppoReturnBlock { code: string | null; message: string | null }

/** Jediné místo, kde se z odpovědi serveru pozná období bez přiznání: rozhodují operace, ne rok ani jeden kód chyby. */
export function nonprofitDppoReturnBlock(capabilities: LegalCapabilities): NonprofitDppoReturnBlock | null {
  const compute = capabilities.operations?.compute
  if (compute?.allowed === false) return { code: compute.code, message: compute.message }
  const form = Object.values(capabilities.operations ?? {}).find(operation => operation?.code === 'nonprofit_dppo_form_period_not_supported')
  return form ? { code: form.code, message: null } : null
}
