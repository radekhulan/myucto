import { describe, expect, it } from 'vitest'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'
import { j6MethodLabel } from '@/utils/nonprofitTaxRestore'

// Všechny způsoby zdanění, které vrací pravidla výpočtu J6 (NonprofitTaxRules, J6AuthoritativeCalculator, J6FundingResolver).
const METHODS = ['return', 'final_withholding', 'none', 'cost', 'annual_activity_test', 'already_taxed', 'deferred', 'unbooked_addition']

describe('j6MethodLabel', () => {
  // náhled obnovy neukáže technický název metody v žádném jazyce.
  it.each([['cs', cs], ['en', en]])('translates every method of the rules in %s', (_, messages) => {
    const methods = (messages as { nonprofitTaxJ6: { restore: { methods: Record<string, string> } } }).nonprofitTaxJ6.restore.methods
    const prefix = 'nonprofitTaxJ6.restore.methods.'
    const t = (key: string) => 'T:' + methods[key.slice(prefix.length)]
    const te = (key: string) => typeof methods[key.slice(prefix.length)] === 'string'
    for (const method of METHODS) expect(j6MethodLabel(t, te, method), method).toBe('T:' + methods[method])
  })
})
