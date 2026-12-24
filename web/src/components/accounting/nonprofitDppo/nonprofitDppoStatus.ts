import type { AccountingPeriod } from '@/api/accounting'
import type { AcceptanceState, LegalRevision, ReadinessStep } from '@/api/nonprofitDppoTypes'

/** Karty obrazovky DPPO v pořadí postupu; stejný klíč nese `data-step` karty. */
export type NonprofitDppoCard = 'profile' | 'readiness' | 'reduction' | 'savings' | 'filing'

/** Stav obrazovky DPPO pro stránku nad ní (událost `status`). Vždy celý, nikdy starý stav s novým obdobím. */
export interface NonprofitDppoStatus {
  supplier: number
  /** Vybrané období; null = zatím nevybrané nebo firma žádné nemá. */
  period: AccountingPeriod | null
  /** Údaje období se teprve načítají, hodnoty níže ještě neplatí. */
  loading: boolean
  /** Potvrzený profil období; null bez `loading` a `profileError` = nepotvrzený. */
  profile: LegalRevision | null
  profileError: boolean
  readiness: { checked: boolean; calculationReady: boolean; steps: ReadinessStep[] }
  acceptance: AcceptanceState | null
  acceptanceError: boolean
  /** Stejná podmínka jako u akce Otevřít přiznání a podání. */
  filingReady: boolean
  /** Zveřejněná struktura přiznání začátek období nepřijímá. */
  formPeriodUnsupported: boolean
}
