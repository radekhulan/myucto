import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'
import J6BulkClassification from '../J6BulkClassification.vue'

vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: {} }))
vi.mock('@/api/dimensions', () => ({ dimensionsApi: { overview: () => Promise.resolve({ enabled: true, group: null, types: [], values: [] }) } }))

/** Druhy dokladu, které server pozná z vazby zápisu na doklad, ne ze zdroje zápisu v deníku. */
const LINKED_KINDS = ['internal_document']
const PREFIX = 'bulk-source-'

async function sourceOptions(locale: 'cs' | 'en') {
  const i18n = createI18n({ legacy: false, locale, fallbackLocale: false, missingWarn: false, messages: { cs, en } as never })
  const wrapper = mount(J6BulkClassification, { props: { supplierId: 1, periodId: 7 },
    global: { plugins: [i18n], stubs: { RouterLink: true, ClientSearchSelect: true } } })
  await flushPromises()
  const options = wrapper.findAll(`[data-test^="${PREFIX}"]`).map(input => ({
    source: input.attributes('data-test')!.slice(PREFIX.length),
    label: input.element.closest('label')!.textContent!.trim(),
  }))
  wrapper.unmount()
  return options
}

describe('J6 bulk classification: document kinds', () => {
  it.each(['cs', 'en'] as const)('labels every document kind in %s', async locale => {
    const options = await sourceOptions(locale)
    expect(options.length).toBeGreaterThan(0)
    expect(options.filter(option => option.label === '' || option.label.includes('accounting.journal.source'))).toEqual([])
    expect(new Set(options.map(option => option.label)).size).toBe(options.length)
  })

  it('offers only journal sources and kinds linked to a journal entry', async () => {
    const schema = JSON.parse(readFileSync(resolve(__dirname, '../../../../../../db/schema.snapshot.json'), 'utf8'))
    const definition: string = schema.tables.journal_entries.columns.source_type
    const journal = [...definition.matchAll(/'([^']+)'/g)].map(match => match[1])
    expect(journal).toContain('manual')
    const sources = (await sourceOptions('cs')).map(option => option.source)
    expect(sources.filter(source => !journal.includes(source) && !LINKED_KINDS.includes(source))).toEqual([])
  })
})
