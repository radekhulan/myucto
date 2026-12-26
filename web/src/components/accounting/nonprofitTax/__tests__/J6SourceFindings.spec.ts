import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import J6SourceFindings from '../J6SourceFindings.vue'

const api = vi.hoisted(() => ({ sourceFindings: vi.fn(), sourceFindingLines: vi.fn() }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: api }))
const auth = vi.hoisted(() => ({ write: true }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => auth.write }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key, locale: { value: 'cs' } }) }))

const RouterLink = { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' }
const Bulk = { props: ['supplierId', 'periodId', 'account'], emits: ['applied', 'close', 'running', 'uncertain'], template: '<div data-test="bulk-stub" :data-account="account ?? \'\'" @click="$emit(\'applied\', {})"><input data-test="bulk-first" /></div>' }
const summary = {
  source: { header: {}, input_hash: 'h', root_hash: 'r', row_count: 40, finding_count: 5, chunk_count: 1 },
  line_count: 3,
  groups: [
    { account_id: 1, account_code: '518', account_name: 'Synthetic services', code: 'missing_activity_kind', line_count: 2 },
    { account_id: 2, account_code: '602', account_name: null, code: 'missing_tax_regime', line_count: 1 },
  ],
}
const line = (over: Record<string, unknown> = {}) => ({ line_id: 11, entry_id: 21, line_no: 1, date: '2025-03-01', account_code: '518', kind: 'expense',
  amount_cents: 12345, codes: ['missing_activity_kind', 'unknown_activity_kind_origin'], source_type: 'manual', source_id: null,
  source_link_id: null, source_statement_id: null, source_doc_number: null, source_register_id: null, source_asset_id: null,
  source_settlement_doc_type: null, source_settlement_doc_id: null,
  document_no: 'SYN-1', description: 'Synthetic operation', ...over })

type Exposed = { showAll: () => Promise<void>; totals: { lines: number; rows: number } | null; rowsShown: boolean; held: boolean; loading: boolean }
const exposed = (w: ReturnType<typeof render>) => w.vm as unknown as Exposed
/** „Zobrazit řádky“ v hlavičce plochy. */
async function showAll(w: ReturnType<typeof render>) {
  void exposed(w).showAll()
  await flushPromises()
}
async function openGroup(w: ReturnType<typeof render>) {
  await showAll(w)
  api.sourceFindingLines.mockClear()
  await w.findAll('[data-test=source-finding-show]')[0]!.trigger('click')
  await flushPromises()
}

function render() {
  return mount(J6SourceFindings, { props: { supplierId: 1, periodId: 7 }, global: { stubs: { RouterLink, J6BulkClassification: Bulk } } })
}

beforeEach(() => {
  vi.resetAllMocks()
  auth.write = true
  api.sourceFindings.mockResolvedValue(summary)
  // První volání je seznam všech řádků po „Zobrazit řádky“; testy skupin řadí své odpovědi až za něj.
  api.sourceFindingLines.mockResolvedValueOnce({ rows: [], after: null })
})

describe('J6 source findings', () => {
  it('computes the summary right away when opened from the closing wizard', async () => {
    const w = mount(J6SourceFindings, { props: { supplierId: 1, periodId: 7, autoload: true }, global: { stubs: { RouterLink } } })
    await flushPromises()
    expect(api.sourceFindings).toHaveBeenCalledWith(1, 7)
    expect(w.findAll('[data-test=source-finding-group]')).toHaveLength(2)
  })

  it('computes the summary only on request and translates finding codes', async () => {
    const w = render()
    await flushPromises()
    expect(api.sourceFindings).not.toHaveBeenCalled()
    await showAll(w)
    expect(api.sourceFindings).toHaveBeenCalledWith(1, 7)
    const groups = w.findAll('[data-test=source-finding-group]')
    expect(groups).toHaveLength(2)
    expect(groups[0]!.text()).toContain('518 Synthetic services')
    expect(groups[0]!.text()).toContain('nonprofitTax.findings.missing_activity_kind')
    expect(groups[1]!.text()).toContain('602')
    expect(exposed(w).totals).toEqual({ lines: 3, rows: 40 })
    // Úzká obrazovka má stejné skupiny jako karty.
    expect(w.findAll('[data-test=source-finding-group-card]').map(c => c.text().includes('nonprofitTax.findings.'))).toEqual([true, true])
  })

  it('lists lines of the chosen group page by page with a link to the place of fix', async () => {
    api.sourceFindingLines
      .mockResolvedValueOnce({ rows: [line(), line({ line_id: 12, entry_id: 22, source_type: 'invoice', source_id: 5 })], after: 'cursor-2' })
      .mockResolvedValueOnce({ rows: [line({ line_id: 13, entry_id: 23 })], after: null })
      .mockResolvedValueOnce({ rows: [line()], after: 'cursor-2' })
    const w = render()
    await showAll(w)
    await w.findAll('[data-test=source-finding-show]')[0]!.trigger('click')
    await flushPromises()
    expect(api.sourceFindingLines).toHaveBeenLastCalledWith(1, 7, { account: '518', code: 'missing_activity_kind' }, null)
    const rows = w.findAll('[data-test=source-finding-line]')
    expect(rows).toHaveLength(2)
    expect(w.findAll('[data-test=source-finding-line-card]')).toHaveLength(2)
    expect(rows[0]!.text()).toContain('SYN-1')
    expect(rows[0]!.text()).toContain('nonprofitTax.findings.unknown_activity_kind_origin')
    const links = w.findAll('[data-test=source-finding-link]')
    expect(JSON.parse(links[0]!.attributes('data-to')!)).toEqual({ name: 'accounting-journal', query: { entry_id: '21' } })
    expect(links[0]!.text()).toContain('openEntry')
    expect(JSON.parse(links[1]!.attributes('data-to')!)).toEqual({ name: 'invoice-detail', params: { id: 5 } })
    expect(links[1]!.text()).toContain('openDocument')

    await w.get('[data-test=source-finding-next]').trigger('click')
    await flushPromises()
    expect(api.sourceFindingLines).toHaveBeenLastCalledWith(1, 7, { account: '518', code: 'missing_activity_kind' }, 'cursor-2')
    expect(w.findAll('[data-test=source-finding-line]')).toHaveLength(1)
    expect(w.get('[data-test=source-finding-next]').attributes('disabled')).toBeDefined()
    await w.findAll('button').find(b => b.text().includes('nonprofitTaxJ6.previous'))!.trigger('click')
    await flushPromises()
    expect(api.sourceFindingLines).toHaveBeenLastCalledWith(1, 7, { account: '518', code: 'missing_activity_kind' }, null)
  })

  it('links bank, purchase invoice, other item and reversal lines to their documents like the journal', async () => {
    api.sourceFindingLines.mockResolvedValueOnce({ after: null, rows: [
      line({ line_id: 1, source_type: 'bank', source_id: 3, source_link_id: 3, source_statement_id: 9 }),
      line({ line_id: 2, source_type: 'purchase_invoice', source_id: 4, source_link_id: 4 }),
      line({ line_id: 3, source_type: 'other_item', source_id: 5, source_link_id: 5 }),
      line({ line_id: 4, source_type: 'bank', source_id: null, source_link_id: 3, source_statement_id: 9 }),
      line({ line_id: 5, source_type: 'accrual_release', source_id: 6, source_link_id: 6, source_accrual_item_id: 12 }),
    ] })
    const w = render()
    await openGroup(w)
    const targets = w.findAll('[data-test=source-finding-link]').map(link => JSON.parse(link.attributes('data-to')!))
    expect(targets).toEqual([
      { name: 'bank-detail', params: { id: 9 } },
      { name: 'purchase-invoice-detail', params: { id: 4 } },
      { name: 'other-item-detail', params: { id: 5 } },
      { name: 'bank-detail', params: { id: 9 } },
      { name: 'accounting-accrual-detail', params: { id: 12 } },
    ])
    // U řádku s dokladem je vždy i zápis v deníku (doklad nemusí členění řádku upravovat).
    expect(w.findAll('[data-test=source-finding-entry]').map(link => JSON.parse(link.attributes('data-to')!))).toEqual(
      [21, 21, 21, 21, 21].map(id => ({ name: 'accounting-journal', query: { entry_id: String(id) } })))
    expect(w.findAll('[data-test=source-finding-card-entry]')).toHaveLength(5)
  })

  it('keeps the page history when loading a page fails and offers further search on an empty scanned page', async () => {
    api.sourceFindingLines
      .mockResolvedValueOnce({ rows: [line()], after: 'cursor-2' })
      .mockResolvedValueOnce({ rows: [], after: 'cursor-3' })
      .mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_cursor_stale', message: 'Synthetic stale cursor' } } } })
      .mockResolvedValueOnce({ rows: [line()], after: 'cursor-2' })
    const w = render()
    await openGroup(w)
    await w.get('[data-test=source-finding-next]').trigger('click')
    await flushPromises()
    expect(w.text()).toContain('nonprofitTaxJ6.sourceFindings.continueSearch')
    expect(w.get('[data-test=source-finding-next]').attributes('disabled')).toBeUndefined()
    const previous = () => w.findAll('button').find(b => b.text().includes('nonprofitTaxJ6.previous'))!
    await previous().trigger('click')
    await flushPromises()
    expect(w.get('[role=alert]').text()).toBe('Synthetic stale cursor')
    await previous().trigger('click')
    await flushPromises()
    expect(api.sourceFindingLines).toHaveBeenLastCalledWith(1, 7, { account: '518', code: 'missing_activity_kind' }, null)
    expect(api.sourceFindingLines).toHaveBeenCalledTimes(4)
  })

  it('does not keep old counts when computing the summary again fails', async () => {
    api.sourceFindings.mockResolvedValueOnce(summary).mockRejectedValueOnce(new Error('timeout'))
    const w = render()
    await showAll(w)
    expect(w.findAll('[data-test=source-finding-group]')).toHaveLength(2)
    await w.get('[data-test=source-findings-load]').trigger('click')
    await flushPromises()
    expect(w.findAll('[data-test=source-finding-group]')).toHaveLength(0)
    expect(w.find('[role=alert]').exists()).toBe(true)
  })

  it('ignores a late summary of the previous period', async () => {
    let release!: (value: unknown) => void
    api.sourceFindings.mockImplementationOnce(() => new Promise(resolve => { release = resolve }))
    const w = render()
    void exposed(w).showAll()
    await w.setProps({ periodId: 8 })
    release(summary)
    await flushPromises()
    expect(w.findAll('[data-test=source-finding-group]')).toHaveLength(0)
    expect(exposed(w).loading).toBe(false)
    expect(api.sourceFindingLines).not.toHaveBeenCalled()
  })

  it('forgets the cursor of the previous group when another group fails to load', async () => {
    api.sourceFindingLines
      .mockResolvedValueOnce({ rows: [line()], after: 'cursor-a' })
      .mockRejectedValueOnce({ response: { status: 500, data: { error: { code: 'x', message: 'Synthetic failure' } } } })
    const w = render()
    await openGroup(w)
    await w.findAll('[data-test=source-finding-show]')[1]!.trigger('click')
    await flushPromises()
    expect(w.get('[data-test=source-finding-next]').attributes('disabled')).toBeDefined()
    expect(w.text()).not.toContain('continueSearch')
    expect(w.findAll('button').find(b => b.text().includes('nonprofitTaxJ6.previous'))!.attributes('disabled')).toBeDefined()
  })

  it('adds a joint allocation link to lines that are fixed in the joint allocation', async () => {
    api.sourceFindingLines.mockResolvedValueOnce({ after: null, rows: [line({ line_id: 1, codes: ['joint_allocation_required'] }), line({ line_id: 2 })] })
    const w = render()
    await openGroup(w)
    const rows = w.findAll('[data-test=source-finding-line]')
    expect(JSON.parse(rows[0]!.get('[data-test=source-finding-joint]').attributes('data-to')!)).toEqual({ name: 'accounting-joint-allocations' })
    expect(rows[1]!.find('[data-test=source-finding-joint]').exists()).toBe(false)
    // Karty na úzké obrazovce nesou stejné odkazy.
    const cards = w.findAll('[data-test=source-finding-line-card]')
    expect(JSON.parse(cards[0]!.get('[data-test=source-finding-card-joint]').attributes('data-to')!)).toEqual({ name: 'accounting-joint-allocations' })
    expect(cards[1]!.find('[data-test=source-finding-card-joint]').exists()).toBe(false)
    expect(cards.map(c => JSON.parse(c.get('[data-test=source-finding-card-link]').attributes('data-to')!))).toEqual(
      w.findAll('[data-test=source-finding-link]').map(l => JSON.parse(l.attributes('data-to')!)))
  })

  it('warns when the summary was computed over other sources than the page overview and drops it with a new overview', async () => {
    const w = mount(J6SourceFindings, { props: { supplierId: 1, periodId: 7, currentHash: 'other' }, global: { stubs: { RouterLink } } })
    await showAll(w)
    expect(w.find('[data-test=source-findings-changed]').exists()).toBe(true)
    await w.setProps({ currentHash: 'h' })
    expect(w.find('[data-test=source-findings-changed]').exists()).toBe(false)
    expect(exposed(w).totals).toEqual({ lines: 3, rows: 40 })
    await w.setProps({ currentHash: 'newer' })
    expect(exposed(w).totals).toBeNull()
    expect(exposed(w).rowsShown).toBe(false)
  })

  it('shows the server message when the summary fails', async () => {
    api.sourceFindings.mockRejectedValueOnce({ response: { status: 403, data: { error: { code: 'nonprofit_tax_session_only', message: 'Synthetic session message' } } } })
    const w = render()
    await showAll(w)
    expect(w.get('[role=alert]').text()).toBe('Synthetic session message')
  })

  it('opens the bulk classification for a group and recomputes the summary after the decision', async () => {
    const w = render()
    await showAll(w)
    const focus = vi.spyOn(HTMLElement.prototype, 'focus'), active = vi.spyOn(document, 'hasFocus').mockReturnValue(true)
    await w.findAll('[data-test=source-finding-bulk]')[1]!.trigger('click')
    await flushPromises()
    expect(focus.mock.contexts).toContain(w.get('[data-test=bulk-first]').element)
    focus.mockRestore(); active.mockRestore()
    expect(w.get('[data-test=bulk-stub]').attributes('data-account')).toBe('602')
    await w.get('[data-test=bulk-stub]').trigger('click')
    await flushPromises()
    expect(api.sourceFindings).toHaveBeenCalledTimes(2)
  })

  it('offers no bulk classification for findings it cannot fix (fund entry, joint allocation)', async () => {
    api.sourceFindings.mockResolvedValue({ ...summary, groups: [...summary.groups,
      { account_id: 3, account_code: '911', account_name: 'Synthetic fund', code: 'fund_entry_ambiguous', line_count: 1 },
      { account_id: 1, account_code: '518', account_name: 'Synthetic services', code: 'joint_dimensions_changed', line_count: 1 }] })
    const w = render()
    await showAll(w)
    expect(w.findAll('[data-test=source-finding-group]').map(row => row.find('[data-test=source-finding-bulk]').exists())).toEqual([true, true, false, false])
    expect(w.findAll('[data-test=source-finding-show]')).toHaveLength(4)
    expect(w.find('[data-test=source-findings-bulk]').exists()).toBe(true)
  })

  it('hides the general bulk classification when it cannot fix any finding', async () => {
    api.sourceFindings.mockResolvedValue({ ...summary, line_count: 1, groups: [
      { account_id: 3, account_code: '911', account_name: 'Synthetic fund', code: 'fund_entry_ambiguous', line_count: 1 }] })
    const w = render()
    expect(w.find('[data-test=source-findings-bulk]').exists()).toBe(true)
    await showAll(w)
    expect(w.find('[data-test=source-findings-bulk]').exists()).toBe(false)
    // Ani když už k doplnění nic nezbývá.
    api.sourceFindings.mockResolvedValue({ ...summary, line_count: 0, groups: [] })
    await w.get('[data-test=source-findings-load]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test=source-findings-bulk]').exists()).toBe(false)
  })

  it('keeps the journal accessible without opening bulk classification for a fund-only deep link', async () => {
    api.sourceFindings.mockResolvedValue({ ...summary, line_count: 1, groups: [
      { account_id: 3, account_code: '911', account_name: 'Synthetic fund', code: 'fund_entry_ambiguous', line_count: 1 }] })
    const w = mount(J6SourceFindings, { props: { supplierId: 1, periodId: 7, autoload: true, bulk: true }, global: { stubs: { RouterLink, J6BulkClassification: Bulk } } })
    await flushPromises()
    expect(w.find('[data-test=bulk-stub]').exists()).toBe(false)
    expect(api.sourceFindingLines).toHaveBeenCalledOnce()
  })

  it('opens the bulk classification right away from the closing wizard and hides it without write access', async () => {
    const w = mount(J6SourceFindings, { props: { supplierId: 1, periodId: 7, autoload: true, bulk: true }, global: { stubs: { RouterLink, J6BulkClassification: Bulk } } })
    await flushPromises()
    expect(w.find('[data-test=bulk-stub]').exists()).toBe(true)
    expect(w.get('[data-test=bulk-stub]').attributes('data-account')).toBe('')
    auth.write = false
    const readOnly = mount(J6SourceFindings, { props: { supplierId: 1, periodId: 7, autoload: true, bulk: true }, global: { stubs: { RouterLink, J6BulkClassification: Bulk } } })
    await flushPromises()
    expect(readOnly.find('[data-test=bulk-stub]').exists()).toBe(false)
    expect(readOnly.find('[data-test=source-findings-bulk]').exists()).toBe(false)
    expect(readOnly.find('[data-test=source-finding-bulk]').exists()).toBe(false)
  })

  it('lists every line to complete once with all its findings and returns to all lines from a group', async () => {
    api.sourceFindingLines.mockReset()
    api.sourceFindingLines.mockResolvedValue({ rows: [line(), line({ line_id: 12, codes: ['missing_tax_regime'] })], after: null })
    const w = render()
    expect(exposed(w).rowsShown).toBe(false)
    await showAll(w)
    expect(api.sourceFindingLines).toHaveBeenLastCalledWith(1, 7, {}, null)
    expect(w.get('[data-test=source-finding-filter]').text()).toBe('nonprofitTaxJ6.sourceFindings.linesAll')
    const rows = w.findAll('[data-test=source-finding-line]')
    expect(rows).toHaveLength(2)
    expect(rows[0]!.text()).toContain('nonprofitTax.findings.missing_activity_kind')
    expect(rows[0]!.text()).toContain('nonprofitTax.findings.unknown_activity_kind_origin')
    expect(exposed(w).rowsShown).toBe(true)
    await w.findAll('[data-test=source-finding-show]')[0]!.trigger('click')
    await flushPromises()
    await w.get('[data-test=source-finding-all]').trigger('click')
    await flushPromises()
    expect(api.sourceFindingLines).toHaveBeenLastCalledWith(1, 7, {}, null)
    expect(api.sourceFindings).toHaveBeenCalledTimes(1)
    expect(w.find('[data-test=source-finding-all]').exists()).toBe(false)
  })

  it('offers the lines again when loading them fails', async () => {
    api.sourceFindingLines.mockReset()
    api.sourceFindingLines.mockRejectedValueOnce(new Error('timeout')).mockResolvedValueOnce({ rows: [line()], after: null })
    const w = render()
    await showAll(w)
    expect(exposed(w).rowsShown).toBe(false)
    expect(w.text()).not.toContain('nonprofitTaxJ6.empty')
    await showAll(w)
    expect(w.findAll('[data-test=source-finding-line]')).toHaveLength(1)
  })

  it('computes the summary again when the result of the write is unknown', async () => {
    const w = render()
    await w.get('[data-test=source-findings-bulk]').trigger('click')
    w.getComponent(Bulk).vm.$emit('uncertain')
    await flushPromises()
    expect(w.emitted('classified')).toEqual([[summary.source]])
  })

  it('hands the source header over after a bulk classification, once and also after a failed summary', async () => {
    const w = render()
    await showAll(w)
    expect(w.emitted('classified')).toBeUndefined()
    await w.get('[data-test=source-findings-bulk]').trigger('click')
    expect(exposed(w).held).toBe(false)
    w.getComponent(Bulk).vm.$emit('running', true)
    expect(exposed(w).held).toBe(true)
    w.getComponent(Bulk).vm.$emit('running', false)
    expect(exposed(w).held).toBe(false)
    api.sourceFindings.mockRejectedValueOnce(new Error('timeout'))
    await w.get('[data-test=bulk-stub]').trigger('click')
    await flushPromises()
    expect(w.emitted('classified')).toBeUndefined()
    expect(exposed(w).held).toBe(true)
    const after = { ...summary, line_count: 0, groups: [], source: { ...summary.source, input_hash: 'after', finding_count: 0 } }
    api.sourceFindings.mockResolvedValue(after)
    await showAll(w)
    expect(w.emitted('classified')).toEqual([[after.source]])
    await w.get('[data-test=source-findings-load]').trigger('click')
    await flushPromises()
    expect(w.emitted('classified')).toHaveLength(1)
    w.getComponent(Bulk).vm.$emit('close')
    await flushPromises()
    expect(exposed(w).held).toBe(false)
  })
})
