import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import { ref } from 'vue'
import type { J6Draft } from '@/api/nonprofitTaxJ6Types'
import J6CarryProposals from '../J6CarryProposals.vue'

const mocks = vi.hoisted(() => ({ proposals: vi.fn() }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: mocks }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key, te: (key: string) => key === 'nonprofitTax.titles.business', locale: ref('cs') }) }))

it('drops old actions and pending confirmations if the next revision fails to load', async () => {
  const proposal = { record_kind: 'decision', record_key: 'line:1', candidate_key: 'line:1', reason: 'changed', detail: {} }
  mocks.proposals.mockResolvedValueOnce({ rows: [proposal], after: 'next' })
    .mockRejectedValueOnce(new Error('offline')).mockResolvedValueOnce({ rows: [proposal], after: null })
  const wrapper = mount(J6CarryProposals, { props: { supplierId: 22, periodId: 7, draft: { id: 11, revision_no: 4 } as J6Draft, count: 2, disabled: false } })
  await flushPromises()
  await wrapper.get('[data-test="carry-proposal-apply"]').trigger('click')
  await wrapper.setProps({ draft: { id: 11, revision_no: 5 } as J6Draft })
  await flushPromises()
  expect(wrapper.emitted('failed')).toHaveLength(1)
  expect(wrapper.find('[data-test="carry-proposal"]').exists()).toBe(false)
  expect(wrapper.find('[data-test="carry-proposals-next"]').exists()).toBe(false)
  expect(wrapper.findComponent({ name: 'ConfirmDialog' }).exists()).toBe(false)
  await wrapper.get('[data-test="carry-proposals-retry"]').trigger('click')
  await flushPromises()
  expect(mocks.proposals).toHaveBeenLastCalledWith(22, 7, 11, null)
  expect(wrapper.findAll('[data-test="carry-proposal"]')).toHaveLength(1)
})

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

it('names every kind of proposal by its document, activity and title, also when the line is gone, over more pages', async () => {
  const proposal = (record_kind: string, record_key: string, detail: Record<string, unknown> = {}, extra = {}) =>
    ({ record_kind, record_key, candidate_key: null, reason: 'vanished', payload: {}, detail: { row: null, ...detail }, created_revision: 2, ...extra })
  const line = (no: string) => ({ entry_id: 1, date: '2026-05-01', document_no: no, description: null, partner: null, account_code: '518100', side: 'debit', amount_cents: 12300 })
  const gone = { date: '2026-04-02', account_code: '602100', amount_cents: 4500 }
  mocks.proposals.mockResolvedValueOnce({ after: 'next', lines: { 'line:1': line('SYN-1') }, activity_kinds: { 77: { code: 'TAB', name: 'Tábor' } },
    rows: [proposal('decision', 'line:1', { title: 'business', row: { date: '2026-05-01', account_code: '518100', amount_cents: 12300 } }), proposal('activity', '77'), proposal('activity', '78')] })
    .mockResolvedValueOnce({ after: null, lines: { 'line:2': line('SYN-2'), 'line:3': { ...line('SYN-3'), reversal: 'has_reversal' }, 'line:4': { ...line('SYN-4'), reversal: 'reversal' }, 'line:5': { ...line('SYN-5'), reversal: 'row_has_reversal' } }, activity_kinds: [],
      rows: [proposal('pool', 'expense|line:2'), proposal('link', 'line:8|line:2', {}, { vanished: { 'line:8': gone } }), proposal('decision', 'line:9'),
        proposal('pool', 'revenue|line:2', {}, { vanished: { 'line:2': gone } }),
        proposal('link', 'line:3|line:2'), proposal('pool', 'expense|line:4', {}, { vanished: { 'line:4': gone } }),
        proposal('pool', 'expense|line:3', {}, { vanished: { 'line:3': gone } }), proposal('pool', 'expense|line:5')] })
  const wrapper = mount(J6CarryProposals, { props: { supplierId: 22, periodId: 7, draft: { id: 11, revision_no: 4 } as J6Draft, count: 6, disabled: false } })
  await flushPromises()
  await wrapper.get('[data-test="carry-proposals-next"]').trigger('click')
  await flushPromises()
  const labels = wrapper.findAll('[data-test="carry-proposal-label"]').map(item => item.text())
  expect(labels[0]).toMatch(/518100.*SYN-1/)
  expect(labels.slice(1, 3)).toEqual(['TAB – Tábor', 'nonprofitTaxJ6.activityKindUnknown {"id":"78"}'])
  expect(labels[3]).toMatch(/^nonprofitTaxJ6\.funding\.poolKinds\.expense · .*SYN-2/)
  expect(labels[4]).toMatch(/^nonprofitTaxJ6\.restore\.vanishedKnown .*602100.*"line":"8".* → .*SYN-2/)
  expect(labels[5]).toBe('nonprofitTaxJ6.restore.vanishedLine {"line":"9"}')
  expect(labels[6]).toMatch(/poolKinds\.revenue · nonprofitTaxJ6\.restore\.vanishedSource .*602100.*SYN-2/)
  expect(labels[7]).toMatch(/^nonprofitTaxJ6\.restore\.entry\.has_reversal .*SYN-3.* → (?!.*restore\.).*SYN-2/)
  expect(labels[8]).toMatch(/poolKinds\.expense · nonprofitTaxJ6\.restore\.entryVanished\.reversal .*SYN-4/)
  // Storno samo o podkladech nic neříká, doložené vypadnutí z podkladů se řekne také.
  expect(labels[9]).toMatch(/poolKinds\.expense · nonprofitTaxJ6\.restore\.entryVanished\.has_reversal .*SYN-3/)
  expect(labels[10]).toMatch(/restore\.entry\.row_has_reversal .*SYN-5/)
  expect(wrapper.text()).not.toMatch(/line:\d/)
  expect(wrapper.get('[data-test="carry-proposal-title"]').text()).toContain('nonprofitTax.titles.business')
})
