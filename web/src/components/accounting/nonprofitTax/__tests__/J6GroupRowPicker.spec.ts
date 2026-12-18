import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import J6GroupRowPicker from '../J6GroupRowPicker.vue'
import type { J6MergedGroup } from '../j6SourceGroups'

const mocks = vi.hoisted(() => ({ sourceGroupRows: vi.fn(), draftSource: vi.fn() }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: mocks }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key, te: () => false, locale: ref('cs') }) }))

const group: J6MergedGroup = { key: 'revenue|60|main|77|subject', branch: 'revenue', account_id: 60, activity: 'main', activity_kind_id: 77, tax_regime: 'subject',
  account_code: '602000', rows: 4, amount_cents: 400, decided: 1, writable: 2, exceptions: { finding: 1 }, titles: {}, cohorts: {} }
const sourceRow = (id: number, partner: string) => ({ row: { id: `line:${id}`, line_id: id, entry_id: id, line_no: 1, account_id: 60, account_code: '602000', date: `2026-03-0${id}`,
  kind: 'revenue', amount_cents: 100, activity: 'main', activity_kind_id: 77, tax_regime: 'subject', mandatory_non_deductible: false }, partner })
function page(rows: ReturnType<typeof sourceRow>[], after: string | null = null) {
  return { rows: rows.map(item => item.row), findings: [], after, activity_kinds: [], decisions: {},
    entries: Object.fromEntries(rows.map(item => [String(item.row.entry_id), { document_no: `DOC-${item.row.line_id}`, description: null, partner: item.partner }])) }
}
function render(selected: Set<string> | null = null, groupOverride: Partial<J6MergedGroup> = {}) {
  return mount(J6GroupRowPicker, { props: { supplierId: 22, periodId: 7, draftId: 11, group: { ...group, ...groupOverride }, selected } })
}
const ids = (wrapper: ReturnType<typeof render>) => wrapper.findAll('[data-test="group-pick-row"]').map(row => row.find('input').attributes('data-test'))

beforeEach(() => {
  vi.resetAllMocks()
  mocks.sourceGroupRows.mockResolvedValue({ revision: 4, rows: [
    { source_id: 'line:1', decision_hash: null, exception: null }, { source_id: 'line:2', decision_hash: null, exception: 'finding' },
    { source_id: 'line:3', decision_hash: null, exception: null }, { source_id: 'line:5', decision_hash: null, exception: null }], after: null })
  // Stránka podkladu s filtrem skupiny nese i výjimky (line:2) a řádky mimo seznam způsobilých (line:4); výběr je nenabídne.
  mocks.draftSource.mockResolvedValue(page([sourceRow(3, 'Anna Synthetic'), sourceRow(1, 'Zdenek Synthetic'), sourceRow(5, 'Marek Synthetic'), sourceRow(2, 'Bara Synthetic'), sourceRow(4, 'Cyril Synthetic')]))
})

describe('J6GroupRowPicker', () => {
  it('offers only undecided rows of the group without an exception, all selected at first', async () => {
    const wrapper = render()
    await flushPromises()
    expect(mocks.sourceGroupRows.mock.calls[0]!.slice(3)).toEqual([group.key, true, null])
    expect(mocks.draftSource.mock.calls[0]![5]).toEqual({ group: 'revenue|60|main|77|subject', decided: 'no' })
    expect(ids(wrapper)).toEqual(['group-pick-line:1', 'group-pick-line:3', 'group-pick-line:5'])
    expect(wrapper.find('[data-test="group-pick-count"]').text()).toContain('"count":3,"total":3')
    // Vše vybráno = žádné omezení výběrem.
    await wrapper.find('[data-test="group-pick-done"]').trigger('click')
    expect(wrapper.emitted('done')).toEqual([[null]])
  })

  it('sorts the page by counterparty and returns a narrowed selection', async () => {
    const wrapper = render()
    await flushPromises()
    await wrapper.find('[data-test="group-pick-sort"]').setValue('partner')
    expect(ids(wrapper)).toEqual(['group-pick-line:3', 'group-pick-line:5', 'group-pick-line:1'])
    await wrapper.find('[data-test="group-pick-sort"]').setValue('date')
    await wrapper.find('[data-test="group-pick-line:3"]').setValue(false)
    await wrapper.find('[data-test="group-pick-done"]').trigger('click')
    expect(wrapper.emitted('done')).toEqual([[new Set(['line:1', 'line:5'])]])
  })

  it('shows how many rows of a large group it has read and stops reading when it is closed', async () => {
    let release: (value: unknown) => void = () => undefined
    mocks.sourceGroupRows.mockReset()
      .mockResolvedValueOnce({ revision: 4, rows: [{ source_id: 'line:1', decision_hash: null, exception: null },
        { source_id: 'line:2', decision_hash: null, exception: 'finding' }], after: 'c1' })
      .mockReturnValueOnce(new Promise(resolve => { release = resolve }))
    const wrapper = render()
    await flushPromises()
    expect(wrapper.find('[data-test="group-pick-loading"]').text()).toBe('nonprofitTaxJ6.groups.pickScanning {"count":2,"total":3}')
    wrapper.unmount()
    release({ revision: 4, rows: [{ source_id: 'line:3', decision_hash: null, exception: null }], after: 'c2' })
    await flushPromises()
    expect(mocks.sourceGroupRows).toHaveBeenCalledTimes(2)
    expect(mocks.draftSource).not.toHaveBeenCalled()
  })

  it('keeps an earlier selection and drops rows that are no longer offered', async () => {
    const wrapper = render(new Set(['line:3', 'line:2', 'line:9']))
    await flushPromises()
    expect(wrapper.find('[data-test="group-pick-count"]').text()).toContain('"count":1,"total":3')
    expect((wrapper.find('[data-test="group-pick-line:1"]').element as HTMLInputElement).checked).toBe(false)
    await wrapper.find('[data-test="group-pick-none"]').trigger('click')
    expect(wrapper.find('[data-test="group-pick-done"]').attributes('disabled')).toBeDefined()
  })

  it('reads a smaller group whole: search and sort work across pages and select only the shown rows', async () => {
    let second: (value: unknown) => void = () => undefined
    mocks.draftSource.mockReset()
      .mockResolvedValueOnce(page([sourceRow(3, 'Anna Synthetic'), sourceRow(1, 'Zdenek Synthetic')], 'p1'))
      .mockReturnValueOnce(new Promise(resolve => { second = resolve }))
    const wrapper = render()
    await flushPromises()
    // Průběh načítání celé skupiny, ne obecné „Načítám“.
    expect(wrapper.find('[data-test="group-pick-loading"]').text()).toBe('nonprofitTaxJ6.groups.pickReading {"count":2,"total":3}')
    second(page([sourceRow(5, 'Obec Synthetic')], null))
    await flushPromises()
    expect(mocks.draftSource.mock.calls.map(call => call[3])).toEqual([null, 'p1'])
    expect(ids(wrapper)).toEqual(['group-pick-line:1', 'group-pick-line:3', 'group-pick-line:5'])
    expect(wrapper.find('[data-test="group-pick-paged"]').exists()).toBe(false)
    expect(wrapper.findAll('button').map(button => button.text())).not.toContain('nonprofitTaxJ6.next')
    expect(wrapper.text()).toContain('nonprofitTaxJ6.groups.sortAll')
    await wrapper.find('[data-test="group-pick-search"]').setValue('obec')
    expect(ids(wrapper)).toEqual(['group-pick-line:5'])
    await wrapper.find('[data-test="group-pick-page-none"]').trigger('click')
    expect(wrapper.find('[data-test="group-pick-page-none"]').text()).toBe('nonprofitTaxJ6.groups.shownUnpick')
    await wrapper.find('[data-test="group-pick-search"]').setValue('')
    await wrapper.find('[data-test="group-pick-sort"]').setValue('partner')
    expect(ids(wrapper)).toEqual(['group-pick-line:3', 'group-pick-line:5', 'group-pick-line:1'])
    await wrapper.find('[data-test="group-pick-done"]').trigger('click')
    expect(wrapper.emitted('done')).toEqual([[new Set(['line:1', 'line:3'])]])
  })

  it('browses a large group by pages and keeps paging locked while a page loads', async () => {
    // Málo způsobilých řádků, ale přes 1000 nerozhodnutých i s výjimkami: stránky podkladu je nesou, proto po stránkách.
    mocks.sourceGroupRows.mockReset().mockResolvedValue({ revision: 4, rows: [{ source_id: 'line:1', decision_hash: null, exception: null },
      { source_id: 'line:3', decision_hash: null, exception: null }, { source_id: 'line:9', decision_hash: null, exception: 'finding' }], after: null })
    let late: (value: unknown) => void = () => undefined
    mocks.draftSource.mockReset()
      .mockResolvedValueOnce(page([sourceRow(1, 'Anna Synthetic')], 'p1'))
      .mockReturnValueOnce(new Promise(resolve => { late = resolve }))
    const wrapper = render(null, { rows: 1101, decided: 100 })
    await flushPromises()
    expect(wrapper.find('[data-test="group-pick-paged"]').text()).toContain('{"limit":1000}')
    const paging = () => wrapper.findAll('button').filter(button => ['nonprofitTaxJ6.previous', 'nonprofitTaxJ6.next'].includes(button.text()))
    await paging()[1]!.trigger('click')
    // Během načítání stránky nejde přejít jinam, pozdní odpověď proto nepřepíše jinou stránku.
    expect(paging().map(button => button.attributes('disabled') !== undefined)).toEqual([true, true])
    late(page([sourceRow(3, 'Zdenek Synthetic')], null))
    await flushPromises()
    expect(ids(wrapper)).toEqual(['group-pick-line:3'])
    expect(paging()[0]!.attributes('disabled')).toBeUndefined()
  })
})
