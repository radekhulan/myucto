import type { J6HistoryHead } from '@/api/nonprofitTaxJ6Types'
import type { NonprofitTaxProgressState } from './nonprofitTaxSteps'

/** Co o postupu ví pracovní plocha posouzení; práva, akceptaci a u čtenáře i profil doplní stránka. */
export interface J6WorkspaceProgress extends Pick<NonprofitTaxProgressState, 'outdated' | 'locked' | 'profile' | 'findings' | 'draft' | 'groups' | 'preview' | 'assessment'> {
  supplierId: number
  periodId: number
  /** Hlava historie z přehledu; stránka s ní po návratu porovná dnešní. */
  head: J6HistoryHead
  /** Změna = výsledek „Ověřit aktuálnost“ už neplatí. */
  signature: string
}
