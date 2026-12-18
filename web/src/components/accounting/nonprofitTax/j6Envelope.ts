import type { J6ActionCapability, J6DraftEnvelope } from '@/api/nonprofitTaxJ6Types'

const RULES_CHANGED = 'nonprofit_tax_draft_rules_changed'
const RULES_UNCHECKED = 'nonprofit_tax_draft_rules_unchecked'
/**
 * Důvody, které J6DraftAvailability vyhodnocuje až za změnou pravidel: jen ty mohou platit i za novým `rules_unchecked`
 * (ostatní kontroly, např. období, návrhy obnovy nebo profil, nová odpověď už prošla, starý důvod je zastaralý).
 */
const BEHIND_RULES = new Set([null, RULES_CHANGED, 'nonprofit_tax_sources_incomplete', 'nonprofit_tax_draft_source_stale'])

/**
 * Obálka konceptu po odpovědi serveru. Odpověď úpravy nezjišťuje zastarání podkladů (`source_stale: null`) a u konceptu
 * podle dřívějších pravidel ani změnu pravidel (`rules_checked: false`, náhled a potvrzení server pak nenabídne s kódem
 * `nonprofit_tax_draft_rules_unchecked`): u téhož konceptu a snímku podkladů platí poslední zjištěný stav. Jiný koncept
 * nebo nový snímek (obnova) bere stav serveru.
 */
export function mergeJ6Envelope(previous: J6DraftEnvelope | null, next: J6DraftEnvelope): J6DraftEnvelope {
  if (!previous || previous.draft?.id !== next.draft?.id || previous.draft?.source_input_hash !== next.draft?.source_input_hash) return next
  let capabilities = next.capabilities
  if (capabilities.source_stale == null && previous.capabilities?.source_stale === true) {
    capabilities = { ...capabilities, source_stale: true }
  }
  const actions = capabilities.actions
  if (capabilities.rules_checked === false && actions) {
    const known = previous.capabilities?.actions
    const pick = (key: 'preview' | 'confirm' | 'group'): J6ActionCapability | undefined => actions[key]?.code === RULES_UNCHECKED && known?.[key] && BEHIND_RULES.has(known[key].code) ? known[key] : actions[key]
    const merged = { ...actions, preview: pick('preview')!, confirm: pick('confirm')!, ...(actions.group ? { group: pick('group')! } : {}) }
    capabilities = { ...capabilities, actions: merged, can_preview: merged.preview.allowed, can_confirm: merged.confirm.allowed,
      reason_code: merged.preview.code === RULES_CHANGED ? RULES_CHANGED : capabilities.reason_code }
  }
  return capabilities === next.capabilities ? next : { ...next, capabilities }
}
