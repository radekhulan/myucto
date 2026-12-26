import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import type { J6Draft } from '@/api/nonprofitTaxJ6Types'
import J6CarryProposals from '../J6CarryProposals.vue'

const mocks = vi.hoisted(() => ({ proposals: vi.fn() }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: mocks }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key, te: () => false, locale: { value: 'cs' } }) }))

it('warns only at proposals whose saved record the period has replaced or cancelled', async () => {
  const proposal = (key: string, period_record?: string) => ({ record_kind: 'decision', record_key: key, candidate_key: key, reason: 'changed',
    payload: { title: 'business', evidence: 'Syntetická faktura' }, detail: { row: null, title: 'business', ...(period_record ? { period_record } : {}) }, created_revision: 2 })
  mocks.proposals.mockResolvedValue({ rows: [proposal('line:1', 'superseded'), proposal('line:2', 'current'), proposal('line:3')], after: null })
  const wrapper = mount(J6CarryProposals, { props: { supplierId: 22, periodId: 7, draft: { id: 11, revision_no: 4 } as J6Draft, count: 3, disabled: false } })
  await flushPromises()
  expect(wrapper.text()).toContain('nonprofitTaxJ6.titleField')
  expect(wrapper.findAll('[data-test="carry-proposal-superseded"]')).toHaveLength(1)
  // Zrušení uložené verze revizi konceptu nemění, plocha si nové načtení vyžádá.
  mocks.proposals.mockResolvedValue({ rows: [proposal('line:1', 'superseded'), proposal('line:2', 'superseded')], after: null })
  ;(wrapper.vm as unknown as { reload: () => void }).reload()
  await flushPromises()
  expect(wrapper.findAll('[data-test="carry-proposal-superseded"]')).toHaveLength(2)
})
