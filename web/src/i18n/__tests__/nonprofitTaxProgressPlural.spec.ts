import { expect, it } from 'vitest'
import { i18n } from '@/i18n'
import cs from '@/i18n/cs.json'

it('počty v boxu Postup skloňuje podle české čtyřtvarové konvence', () => {
  i18n.global.setLocaleMessage('cs', cs as never)
  i18n.global.locale.value = 'cs'
  const text = (key: string, count: number) => i18n.global.t(`nonprofitTaxProgress.notes.${key}`, { count }, count)
  expect([1, 2, 5].map(count => text('missingKinds', count))).toEqual(['zbývá doložit 1 druh', 'zbývá doložit 2 druhy', 'zbývá doložit 5 druhů'])
  expect([1, 2, 5].map(count => text('findings', count))).toEqual(['1 zjištění', '2 zjištění', '5 zjištění'])
})
