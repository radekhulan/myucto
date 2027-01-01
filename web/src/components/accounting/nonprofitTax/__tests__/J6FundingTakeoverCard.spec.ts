import { flushPromises, mount } from '@vue/test-utils'
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { i18n } from '@/i18n'
import cs from '@/i18n/cs.json'
import type { J6Draft } from '@/api/nonprofitTaxJ6Types'
import type { TakeoverLink, TakeoverPlan, TakeoverSource } from '@/api/nonprofitTaxFundingTakeover'
import J6FundingTakeoverCard from '../J6FundingTakeoverCard.vue'

const takeover = vi.hoisted(() => ({ plan: vi.fn(), write: vi.fn() }))
const work = vi.hoisted(() => ({ overview: vi.fn() }))
const j6 = vi.hoisted(() => ({ getDraft: vi.fn() }))
const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))
vi.mock('@/api/nonprofitTaxFundingTakeover', () => ({ nonprofitTaxFundingTakeoverApi: takeover }))
vi.mock('@/api/nonprofitFundingWork', () => ({ fundingWorkApi: work }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: j6 }))
vi.mock('@/composables/useToast', () => ({ useToast: () => toast }))

const draft = { id: 11, revision_no: 4 } as J6Draft
const KEY = 'line:1|line:7'
const link = (over: Partial<TakeoverLink> = {}): TakeoverLink => ({ key: KEY, state: 'new', choice: null, cents: 1028571, draft_cents: null, final_cents: 1028571, deductible: null, ...over })
const source = (over: Partial<TakeoverSource> = {}): TakeoverSource => ({ id: 5, title: 'Syntetická dotace', contract_ref: 'SYN-1', state: 'ready', received_cents: 6000000, eligible_cents: 4700000, cents: 4700000, unused_cents: 1300000,
  blocks: [], notices: [], skipped: [], affects_base: false, unlinked: [], joined: false, links: [link()], ...over })
const plan = (over: Partial<TakeoverPlan> = {}): TakeoverPlan => ({ sources: [source()], pools: [], corrections: { count: 0, rows: [] }, entries: { 'line:7': { document_no: 'PF-7', description: 'Syntetický nákup' } } as never, hash: 'h1', revision: 4, ...over })
const at = (name: string) => `[data-test="${name}"]`
const text = (value: string) => value.replace(/\s/g, ' ')
async function card(first: TakeoverPlan = plan()) {
  takeover.plan.mockResolvedValue(first)
  const w = mount(J6FundingTakeoverCard, { props: { supplierId: 22, periodId: 7, draft, editable: true, busy: false }, global: { plugins: [i18n] } })
  await flushPromises()
  await w.get(at('takeover-plan')).trigger('click')
  await flushPromises()
  return w
}

beforeAll(() => { i18n.global.setLocaleMessage('cs', cs as never) })
beforeEach(() => {
  vi.resetAllMocks()
  work.overview.mockResolvedValue({ sources: [{ id: 5, title: 'Syntetická dotace', contract_ref: 'SYN-1', provider_label: 'Úřad', status: 'active' }, { id: 6, title: 'Zrušený', contract_ref: null, provider_label: 'Úřad', status: 'cancelled' }] })
  takeover.write.mockResolvedValue({ revision: 5, written: 1, removed: 0, pools: 0 })
  j6.getDraft.mockResolvedValue({ draft: { ...draft, revision_no: 5 } })
})

describe('takeover of the drawdown into the draft', () => {
  it('previews active sources and writes exactly the previewed plan', async () => {
    const w = await card()
    const choices = { links: {}, sources: {}, pools: [] }
    expect(takeover.plan).toHaveBeenCalledWith(22, 7, 11, { revision: 4, sources: [5], choices })
    expect(w.get(at('takeover-proposal')).text()).toContain('přednost má vyúčtování poskytovateli')
    expect(text(w.get(at('takeover-link')).text())).toContain('PF-7 · Syntetický nákup')
    expect(text(w.get(at('takeover-final')).text())).toBe('10 285,71 Kč')
    await w.get(at('takeover-run')).trigger('click')
    await flushPromises()
    expect(takeover.write).toHaveBeenCalledWith(22, 7, 11, { revision: 4, sources: [5], choices, hash: 'h1' })
    expect(w.emitted('changed')).toEqual([[{ draft: { ...draft, revision_no: 5 } }]])
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('does not write until every higher amount is decided and sends the choice', async () => {
    const w = await card(plan({ sources: [source({ links: [link({ state: 'higher', draft_cents: 1100000 })] })] }))
    expect(w.get(at('takeover-open')).text()).toContain('1')
    expect(w.get(at('takeover-run')).attributes('disabled')).toBeDefined()
    expect(w.get(at('takeover-final')).text()).toBe('—')
    takeover.plan.mockResolvedValue(plan({ hash: 'h2', sources: [source({ links: [link({ state: 'higher', draft_cents: 1100000, choice: 'use' })] })] }))
    await w.get(at('takeover-choice')).setValue('use')
    await flushPromises()
    expect(takeover.plan.mock.calls[1]![3].choices.links).toEqual({ [KEY]: 'use' })
    expect(w.get(at('takeover-run')).attributes('disabled')).toBeUndefined()
  })

  it('lets a whole-source choice replace the choices of its rows', async () => {
    const w = await card(plan({ sources: [source({ links: [link({ state: 'higher', draft_cents: 1100000 })] })] }))
    await w.get(at('takeover-choice')).setValue('keep')
    await flushPromises()
    await w.get(at('takeover-source-choice')).setValue('use')
    await flushPromises()
    expect(takeover.plan.mock.calls[2]![3].choices).toEqual({ links: {}, sources: { 5: 'use' }, pools: [] })
  })

  it('says that the split changes the tax base and what stops a source', async () => {
    const w = await card(plan({ sources: [source({ affects_base: true }), source({ id: 8, state: 'blocked', links: [], blocks: [{ reason: 'line_overcovered', line_id: 7, cents: 500000, free_cents: 300000 }, { reason: 'work', code: 'cost_review', cents: 100 }] })],
      corrections: { count: 1, rows: [{ source_id: 'line:7', kind: 'expense', account_code: '518', cents: -50000 }] } }))
    expect(w.get(at('takeover-affects-base')).text()).toContain('mění základ daně')
    const blocks = text(w.get(at('takeover-blocks')).text())
    expect(blocks).toContain('PF-7 · Syntetický nákup: Převzetí by pokrylo 5 000,00 Kč, na řádku je volno 3 000,00 Kč.')
    expect(blocks).toContain(cs.nonprofitFunding.dim.reason_cost_review)
    expect(text(w.get(at('takeover-corrections')).text())).toContain('-500,00 Kč')
  })

  it('keeps the reason visible after a refused write and asks for a new preview', async () => {
    const w = await card()
    takeover.write.mockRejectedValue({ response: { status: 409, data: { error: { code: 'nonprofit_tax_funding_takeover_changed', message: 'Čerpání se změnilo.' } } } })
    await w.get(at('takeover-run')).trigger('click')
    await flushPromises()
    expect(w.get(at('takeover-error')).text()).not.toBe('')
    expect(w.find(at('takeover-run')).exists()).toBe(false)
    expect(w.find(at('takeover-plan')).exists()).toBe(true)
    expect(w.emitted('changed')).toBeUndefined()
  })

  it('lets the choices of a stopped source be cleared', async () => {
    const w = await card(plan({ sources: [source({ links: [link({ state: 'higher', draft_cents: 9900000 })] })] }))
    expect(w.find(at('takeover-forget')).exists()).toBe(false)
    takeover.plan.mockResolvedValue(plan({ sources: [source({ state: 'blocked', links: [], blocks: [{ reason: 'source_exceeded', cents: 9900000, free_cents: 4700000 }] })] }))
    await w.get(at('takeover-choice')).setValue('keep')
    await flushPromises()
    await w.get(at('takeover-forget')).trigger('click')
    await flushPromises()
    expect(takeover.plan.mock.lastCall![3].choices).toEqual({ links: {}, sources: {}, pools: [] })
  })

  it('tells the workspace about a changed draft', async () => {
    const w = await card()
    const error = { response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_changed', message: 'Synthetic' } } } }
    takeover.write.mockRejectedValue(error)
    await w.get(at('takeover-run')).trigger('click')
    await flushPromises()
    expect(w.emitted('failed')).toEqual([[error]])
  })

  it('continues from the written revision when the draft could not be reloaded', async () => {
    const w = await card()
    j6.getDraft.mockRejectedValue(new Error('Synthetic'))
    await w.get(at('takeover-run')).trigger('click')
    await flushPromises()
    expect(w.emitted('failed')).toHaveLength(1)
    await w.get(at('takeover-plan')).trigger('click')
    await flushPromises()
    expect(takeover.plan.mock.lastCall![3].revision).toBe(5)
  })

  it('reloads the preview for a new draft revision and ignores the older answer', async () => {
    const w = await card()
    let answer: (value: TakeoverPlan) => void = () => {}
    takeover.plan.mockReturnValueOnce(new Promise(resolve => { answer = resolve })).mockResolvedValueOnce(plan({ sources: [source({ title: 'Novější' })] }))
    await w.setProps({ draft: { ...draft, revision_no: 5 } })
    await w.setProps({ draft: { ...draft, revision_no: 6 } })
    await flushPromises()
    answer(plan({ sources: [source({ title: 'Starší' })] }))
    await flushPromises()
    expect(takeover.plan.mock.calls.slice(1).map(call => call[3].revision)).toEqual([5, 6])
    expect(w.get(at('takeover-source')).text()).toContain('Novější')
  })

  it('locks every choice in a read-only draft', async () => {
    const w = await card(plan({ sources: [source({ unlinked: [9], links: [link({ state: 'lower', draft_cents: 1, final_cents: 1 })] })] }))
    await w.setProps({ editable: false })
    for (const name of ['takeover-choice', 'takeover-source-choice', 'takeover-join', 'takeover-run']) expect(w.get(at(name)).attributes('disabled'), name).toBeDefined()
  })

  it('shows a joined pool of the draft as fixed', async () => {
    const w = await card(plan({ sources: [source({ unlinked: [9], joined: true })] }))
    expect((w.get(at('takeover-join')).element as HTMLInputElement).checked).toBe(true)
    expect(w.get(at('takeover-join')).attributes('disabled')).toBeDefined()
  })

  it.each(['unlinked', 'without_cost', 'document'] as const)('explains a cost J6 refuses by its reason: %s', async code => {
    const w = await card(plan({ sources: [source({ state: 'blocked', links: [], blocks: [{ reason: 'cost_blocked', code, line_id: 7 }] })] }))
    expect(w.get(at('takeover-blocks')).text()).toContain(cs.nonprofitTaxJ6.takeover.why[`cost_blocked_${code}`])
  })

  it('translates every reason in both languages', async () => {
    const en = (await import('@/i18n/en.json')).default
    expect(Object.keys(en.nonprofitTaxJ6.takeover.why).sort()).toEqual(Object.keys(cs.nonprofitTaxJ6.takeover.why).sort())
    // Důvody, které vrací J6FundingTakeover a J6TakeoverCosts.
    expect(Object.keys(cs.nonprofitTaxJ6.takeover.why)).toEqual(expect.arrayContaining(['work', 'no_income', 'income_missing', 'income_not_owned', 'incomes_differ', 'incomes_in_pools', 'incomes_shared', 'incomes_linked', 'incomes_confirmed',
      'not_fitting', 'manual_split', 'lines_missing', 'source_exceeded', 'skipped_exceeded', 'line_overcovered', 'document_overcovered', 'pool_overcovered', 'cost_blocked', 'cost_missing', 'correction_missing', 'correction_activity',
      'costs_in_pools', 'joined_activities']))
  })
})
