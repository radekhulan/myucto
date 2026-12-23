import { afterEach, beforeAll, describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { i18n } from '@/i18n'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'
import J6PreviewTables from '../J6PreviewTables.vue'

const summary = { accounting_result_cents: 0, excluded_revenue_cents: 0, cost_addbacks_cents: 0, assessed_result_cents: 0,
  source_row_count: 1, decision_record_count: 5, activity_group_count: 2, funding_usage_count: 0 }
function render() {
  return mount(J6PreviewTables, { props: { kind: 'result', rows: [], summary, summaryOnly: true } as never, global: { plugins: [i18n] } })
}

const locale = i18n.global.locale as unknown as { value: string }

describe('J6 preview summary counts', () => {
  beforeAll(() => {
    i18n.global.setLocaleMessage('cs', { nonprofitTaxJ6: cs.nonprofitTaxJ6 } as never)
    i18n.global.setLocaleMessage('en', { nonprofitTaxJ6: en.nonprofitTaxJ6 } as never)
  })
  afterEach(() => { locale.value = 'cs' })

  it('uses the Czech plural forms of the counts', () => {
    locale.value = 'cs'
    const text = render().text()
    // Součet rozhodnutí míchá řádky, činnosti a financování; vedle počtu řádků se neukazuje.
    expect(text).not.toContain('5')
    for (const part of ['1 řádek podkladů', '2 skupiny činností', 'žádné čerpání zdrojů']) expect(text).toContain(part)
  })

  it('uses the English singular for one line', () => {
    locale.value = 'en'
    const text = render().text()
    for (const part of ['1 source line', '2 activity groups', 'no source drawdowns']) expect(text).toContain(part)
  })
})
