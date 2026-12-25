import type { AccountingPeriod } from '@/api/accounting'
import type { J6HistoryHead } from '@/api/nonprofitTaxJ6Types'
import type { AcceptanceState, LegalCapabilities, LegalRevision, ReadinessStep } from '@/api/nonprofitDppoTypes'

/** Karty obrazovky DPPO v pořadí postupu; stejný klíč nese `data-step` karty. */
export type NonprofitDppoCard = 'profile' | 'readiness' | 'reduction' | 'savings' | 'filing'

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
  readiness: { checked: boolean; calculationReady: boolean; steps: ReadinessStep[] }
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
