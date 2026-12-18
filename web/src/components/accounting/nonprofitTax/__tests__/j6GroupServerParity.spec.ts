import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'
import { GROUP_BRANCHES, PER_ROW_FACTS, ROW_ONLY_BRANCHES } from '../j6SourceGroups'

// Seznamy klienta jsou kopie konstant serveru; bez vazby by nové pole na řádek panel nabídl a server odmítl až po ověření.
const service = resolve(__dirname, '../../../../../../api/src/Service/Tax/Nonprofit/Authoritative')
function phpList(file: string, name: string): string[] {
  const source = readFileSync(resolve(service, file), 'utf8')
  const match = source.match(new RegExp(`const array ${name} = \\[([^\\]]*)\\]`))
  if (!match) throw new Error(`${name} not found in ${file}`)
  return [...match[1]!.matchAll(/'([^']+)'/g)].map(item => item[1]!)
}

describe('J6 group constants match the server', () => {
  it('keeps the branches, row-only branches and per-row facts in step with PHP', () => {
    expect([...GROUP_BRANCHES]).toEqual(phpList('J6SourceGroupKey.php', 'BRANCHES'))
    expect([...ROW_ONLY_BRANCHES]).toEqual(phpList('J6SourceGroupKey.php', 'ROW_ONLY_BRANCHES'))
    expect([...PER_ROW_FACTS]).toEqual(phpList('J6GroupTemplateCheck.php', 'PER_ROW_FACTS'))
  })

  // Blokace skupin `notAllowed` ukazuje důvod podle kódu z J6DraftAvailability: každý kód, který akce může vrátit, má
  // překlad v obou jazycích (jinak by anglický uživatel dostal českou zprávu serveru).
  it('translates every reason the draft availability can give', () => {
    const codes = new Set(['J6DraftAvailability.php', 'J6LegalProfileMatch.php'].flatMap(file =>
      [...readFileSync(resolve(service, file), 'utf8').matchAll(/'(nonprofit_tax_[a-z_]+)'/g)].map(item => item[1]!)))
    codes.add('nonprofit_tax_draft_rules_changed')
    // Nečitelný profil: J6DraftGate předá chybu čtení profilu (NonprofitLegalProfileService::assessmentContext) jako důvod.
    const profile = readFileSync(resolve(service, '../NonprofitLegalProfileService.php'), 'utf8')
    const context = profile.slice(profile.indexOf('function assessmentContext'), profile.indexOf('function', profile.indexOf('function assessmentContext') + 10))
    for (const item of context.matchAll(/'(nonprofit_legal_profile_[a-z_]+)'/g)) codes.add(item[1]!)
    for (const code of ['nonprofit_legal_profile_invalid', 'nonprofit_legal_profile_proof_invalid']) codes.add(code)
    for (const locale of [cs, en]) {
      const errors = (locale as { nonprofitTaxJ6: { errors: Record<string, string> } }).nonprofitTaxJ6.errors
      expect([...codes].filter(code => !errors[code])).toEqual([])
    }
  })
})
