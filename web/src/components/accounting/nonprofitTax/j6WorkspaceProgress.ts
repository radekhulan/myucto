import type { NonprofitTaxProgressState } from './nonprofitTaxSteps'

/** Co o postupu ví pracovní plocha posouzení; práva, akceptaci a u čtenáře i profil doplní stránka. */
export interface J6WorkspaceProgress extends Pick<NonprofitTaxProgressState, 'locked' | 'profile' | 'findings' | 'draft' | 'groups' | 'preview'> {
  supplierId: number
  periodId: number
  assessment: NonNullable<NonprofitTaxProgressState['assessment']>
  /** Změna = výsledek „Ověřit aktuálnost“ už neplatí. */
  signature: string
}
