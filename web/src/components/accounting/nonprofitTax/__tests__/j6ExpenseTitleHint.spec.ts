import { expect, it } from 'vitest'
import { createI18n } from 'vue-i18n'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'
import { expenseTitleHint } from '../j6Labels'

interface Translator { t: (key: string, params?: Record<string, unknown>) => string; te: (key: string) => boolean }
// Nad skutečnými překlady: titul pro roční test sám nestačí, test sčítá jen uznatelnou část nákladu (J6AuthoritativeCalculator).
it.each([['cs', 'uznatelnou částí'], ['en', 'deductible part']])('names both titles and the deductible part in %s', (locale, part) => {
  const { t, te } = createI18n({ legacy: false, locale, messages: { cs, en } as never }).global as unknown as Translator
  const hint = (kind: string) => expenseTitleHint(t, te, true, { profile: { kind, evidence: 'x' } } as never)
  expect(hint('narrow_vpp')).toContain(part)
  for (const code of ['nonbusiness_cost', 'cost']) expect(hint('narrow_vpp')).toContain(t('nonprofitTax.titles.' + code))
  expect(hint('broad_vpp')).toContain(t('nonprofitTax.titles.nonbusiness_cost'))
  expect(hint('broad_vpp')).not.toContain(part)
})
