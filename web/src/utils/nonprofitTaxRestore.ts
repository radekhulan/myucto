type Translate = (key: string, params?: Record<string, unknown>) => string
type Exists = (key: string) => boolean

/**
 * Popisek pole rozhodnutí z obnovy konceptu J6 (NonprofitTaxDecisionFields, cesty jako `facts.claim_exemption`).
 * Neznámé pole (server ho bere jako volbu) se ukáže technickým názvem, aby nezmizelo.
 */
export function j6FieldLabel(t: Translate, te: Exists, path: string): string {
  const key = 'nonprofitTaxJ6.restore.fields.' + path.replace('.', '_')
  return te(key) ? t(key) : path
}

/** Popisek způsobu zdanění nebo zařazení nákladu z výsledku pravidel. */
export function j6MethodLabel(t: Translate, te: Exists, method: string): string {
  const key = 'nonprofitTaxJ6.restore.methods.' + method
  return te(key) ? t(key) : method
}
