import type { J6DraftEnvelope, J6RefreshSummary } from '@/api/nonprofitTaxJ6Types'

/**
 * Obálka konceptu po odpovědi serveru. U konceptu podle dřívějších pravidel úprava rozhodnutí sondu změny pravidel
 * vynechá (`rules_checked: false`, server náhled ani potvrzení nenabídne): u téhož konceptu platí poslední známý stav.
 */
export function mergeJ6Envelope(previous: J6DraftEnvelope | null, next: J6DraftEnvelope): J6DraftEnvelope {
  if (next.capabilities?.rules_checked !== false || !previous || previous.draft?.id !== next.draft?.id) return next
  const capabilities = next.capabilities
  if (previous.capabilities?.can_refresh) {
    return { ...next, capabilities: { ...capabilities, can_preview: false, can_confirm: false, can_refresh: capabilities.can_edit,
      reason_code: 'nonprofit_tax_draft_rules_changed' } }
  }
  const ready = capabilities.can_edit && capabilities.source_complete
  return { ...next, capabilities: { ...capabilities, can_preview: ready, can_confirm: ready } }
}

/** Souhrn obnovení podkladů zůstává až do další obnovy, resetu podkladů nebo jiného konceptu. */
export function nextRefreshSummary(current: J6RefreshSummary | null, previous: J6DraftEnvelope | null, next: J6DraftEnvelope): J6RefreshSummary | null {
  if (next.refresh) return next.refresh
  const same = previous?.draft?.id === next.draft?.id && previous?.draft?.source_input_hash === next.draft?.source_input_hash
  return same ? current : null
}
