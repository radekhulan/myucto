import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import type { J6Draft } from '@/api/nonprofitTaxJ6Types'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import J6DraftRestorePanel from '../J6DraftRestorePanel.vue'

const mocks = vi.hoisted(() => ({ restorePreview: vi.fn(), restorePreviewPage: vi.fn() }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: mocks }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key, te: (key: string) => key === 'nonprofitTax.titles.business', locale: ref('cs') }) }))

const J6 = 'nonprofitTaxJ6.restore.'
const KEPT = 'nonprofitTaxPeriodRecords.restoreKept {"count":1}'

describe('J6DraftRestorePanel', () => {
  it('retries the first page after switching classes without reusing the previous cursor', async () => {
    mocks.restorePreview.mockResolvedValue({ preview_token: 'a', plan_hash: 'b', target: { profile: { kind: 'non_vpp' } }, counts: { changed: 501, vanished: 2 } })
    mocks.restorePreviewPage.mockResolvedValueOnce({ rows: [], next_page: 1 })
      .mockRejectedValueOnce(new Error('offline')).mockResolvedValueOnce({ rows: [{ source_id: 'line:8' }], next_page: null })
    const wrapper = mount(J6DraftRestorePanel, { props: { supplierId: 22, periodId: 7, draft: { id: 11, revision_no: 4 } as J6Draft, body: () => ({}) as never, disabled: false } })
    await wrapper.get('[data-test="restore-preview"]').trigger('click')
    await flushPromises()
    const buttons = wrapper.findAll('[data-test="restore-toggle"]')
    await buttons[0]!.trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="restore-next"]').exists()).toBe(true)
    await buttons[1]!.trigger('click')
    await flushPromises()
    expect(wrapper.emitted('failed')).toHaveLength(1)
    expect(wrapper.find('[data-test="restore-next"]').exists()).toBe(false)
    await buttons[1]!.trigger('click')
    await flushPromises()
    expect(mocks.restorePreviewPage).toHaveBeenLastCalledWith(22, 7, 11, 'a', 'vanished', 0)
    expect(wrapper.findAll('[data-test="restore-row-label"]')).toHaveLength(1)
  })

  it.each([
    [0, 1, null, `nonprofitTaxPeriodRecords.restoreConfirm ${KEPT}`],
    [2, 1, `${J6}proposalsNote {"count":2}`, `${J6}confirm {"count":2} ${KEPT}`],
    [0, 0, `${J6}proposalsNone`, `${J6}confirmAll`],
  ])('tells what is not carried over: %i proposals, %i kept for the period', async (proposals, period_kept, note, message) => {
    mocks.restorePreview.mockResolvedValue({ preview_token: 'c', plan_hash: 'b', posture_changed: false, source_changed: true, expires_in: 900,
      target: { profile: { kind: 'non_vpp', evidence: 'Syntetické stanovy' } }, counts: { blocking: 0, changed: proposals + period_kept, proposals, period_kept } })
    const wrapper = mount(J6DraftRestorePanel, { props: { supplierId: 22, periodId: 7, draft: { id: 11, revision_no: 4 } as J6Draft, body: () => ({}) as never, disabled: false } })
    await wrapper.get('[data-test="restore-preview"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="restore-kept-note"]').exists()).toBe(period_kept > 0)
    expect(wrapper.find('[data-test="restore-proposals-note"]').exists() ? wrapper.get('[data-test="restore-proposals-note"]').text() : null).toBe(note)
    await wrapper.get('[data-test="restore-apply"]').trigger('click')
    expect(wrapper.getComponent(ConfirmDialog).props('message')).toBe(message)
  })

  it('names decisions, activities, pools and links with their document instead of codes and ids', async () => {
    const line = (no: string, extra = {}) => ({ entry_id: 1, date: '2026-05-01', document_no: no, description: 'Syntetický zápis', partner: null, account_code: '518100', side: 'debit', amount_cents: 12300, ...extra })
    const gone = { date: '2026-04-02', account_code: '602100', amount_cents: 4500, kind: 'revenue' }
    mocks.restorePreview.mockResolvedValue({ preview_token: 'c', plan_hash: 'b', posture_changed: false, source_changed: true, expires_in: 900,
      target: { profile: { kind: 'non_vpp', evidence: 'x' } }, counts: { blocking: 0, vanished: 1, proposals: 1, period_kept: 0 } })
    mocks.restorePreviewPage.mockResolvedValue({ kind: 'vanished', next_page: null,
      lines: { 'line:1': line('SYN-1'), 'line:2': line('SYN-2'), 'line:3': line('SYN-3', { side: 'credit' }) }, activity_kinds: { 77: { code: 'TAB', name: 'Tábor' } },
      rows: [{ source_id: 'line:1', title: 'business', row: { date: '2026-05-01', account_code: '518100', amount_cents: 12300 } },
        { activity_kind_id: '77' }, { activity_kind_id: '78' }, { pool_kind: 'expense', anchor: 'line:2' }, { source_id: 'line:3', cost_id: 'line:1' },
        { source_id: 'line:8', title: 'business', row: gone }, { source_id: 'line:9', row: null },
        { pool_kind: 'revenue', anchor: 'line:8', vanished: { 'line:8': gone } }, { source_id: 'line:9', cost_id: 'line:1' },
        { pool_kind: 'expense', anchor: 'line:2', vanished: { 'line:2': gone } }, { source_id: 'line:2', cost_id: 'line:1', vanished: { 'line:2': gone } }] })
    const wrapper = mount(J6DraftRestorePanel, { props: { supplierId: 22, periodId: 7, draft: { id: 11, revision_no: 4 } as J6Draft, body: () => ({}) as never, disabled: false } })
    await wrapper.get('[data-test="restore-preview"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="restore-toggle"]').trigger('click')
    await flushPromises()
    const labels = wrapper.findAll('[data-test="restore-row-label"]').map(item => item.text().replace(/\s/g, ' '))
    const known = (cents: string, no: string) => new RegExp(`518100.*${cents}.*${no} · Syntetický zápis`)
    expect(labels[0]).toMatch(known('123,00', 'SYN-1'))
    expect(labels[1]).toBe('TAB – Tábor')
    expect(labels[2]).toBe('nonprofitTaxJ6.activityKindUnknown {"id":"78"}')
    expect(labels[3]).toMatch(/^nonprofitTaxJ6\.funding\.poolKinds\.expense · .*518100 nonprofitTaxJ6\.jointChange\.sides\.debit.*SYN-2/)
    expect(labels[4]).toMatch(/sides\.credit.*SYN-3 .* → .*SYN-1/)
    // Zaniklý řádek: údaje ze snímku a číslo řádku, bez nich jen číslo.
    expect(labels[5]).toMatch(/^nonprofitTaxJ6\.restore\.vanishedKnown .*602100 · 45,00.*"line":"8"/)
    expect(labels[6]).toBe('nonprofitTaxJ6.restore.vanishedLine {"line":"9"}')
    expect(labels[7]).toMatch(/poolKinds\.revenue · nonprofitTaxJ6\.restore\.vanishedKnown .*602100/)
    expect(labels[8]).toMatch(/^nonprofitTaxJ6\.restore\.vanishedLine \{"line":"9"\} → .*SYN-1/)
    // Stornovaný zápis v deníku zůstává, z podkladů ale vypadl: doklad i údaj, že už v podkladech není, jen u svého konce.
    expect(labels[9]).toMatch(/poolKinds\.expense · nonprofitTaxJ6\.restore\.vanishedSource .*602100.*SYN-2/)
    expect(labels[10]).toMatch(/^nonprofitTaxJ6\.restore\.vanishedSource .*SYN-2 .* → (?!.*vanished).*SYN-1/)
    expect(wrapper.text()).not.toMatch(/line:\d/)
    expect(wrapper.findAll('[data-test="restore-row-title"]').map(item => item.text())).toEqual(['nonprofitTax.titles.business', 'nonprofitTax.titles.business'])
  })
})
