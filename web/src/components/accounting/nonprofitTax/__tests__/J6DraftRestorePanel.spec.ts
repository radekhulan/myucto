import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import type { J6Draft } from '@/api/nonprofitTaxJ6Types'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import J6DraftRestorePanel from '../J6DraftRestorePanel.vue'

const mocks = vi.hoisted(() => ({ restorePreview: vi.fn() }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: mocks }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key, te: () => false, locale: { value: 'cs' } }) }))

const J6 = 'nonprofitTaxJ6.restore.'
const KEPT = 'nonprofitTaxPeriodRecords.restoreKept {"count":1}'

describe('J6DraftRestorePanel', () => {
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
})
