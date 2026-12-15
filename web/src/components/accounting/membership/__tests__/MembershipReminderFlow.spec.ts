import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h } from 'vue'
import { createI18n } from 'vue-i18n'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import Flow from '../MembershipReminderFlow.vue'
import type { ReminderPreview } from '@/api/nonprofitMembership'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'

const api = vi.hoisted(() => ({ reminderPreview: vi.fn(), sendReminders: vi.fn() }))
vi.mock('@/api/nonprofitMembership', () => ({ membershipApi: api }))

const Actions = defineComponent({
  props: ['actions'],
  setup: p => () => h('div', (p.actions as Array<{ key: string; label: string; disabled?: boolean; show?: unknown; run: () => void }>)
    .filter(a => a.show !== false).map(a => h('button', { 'data-action': a.key, disabled: a.disabled, onClick: a.run }, a.label))),
})

const preview: ReminderPreview = {
  as_of: '2026-12-15', truncated: false, total_open_cents: 50000,
  items: [{ member_id: 4, member_number: 'SYN-1', name: 'Synthetic Person', main_email: 'syn@example.test', last_reminder_at: null, open_cents: 50000,
    claims: [{ claim_id: 9, title_key: 'Příspěvek 2026', period_from: '2026-01-01', period_to: '2026-12-31', due_date: '2026-03-31', amount_cents: 50000, open_cents: 50000, variable_symbol: '2026001' }] }],
  skipped: [{ member_id: 5, member_number: 'SYN-2', name: 'Bez Mailu', reason: 'no_email' }],
}

function mounted(props: Record<string, unknown> = {}) {
  return mount(Flow, { props: { supplier: 5, canSend: true, filters: { search: 'syn', year: 2026, title_key: '', payment_status: 'unpaid' }, ...props },
    global: { plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs, en } })], stubs: { DialogActions: Actions } } })
}

beforeEach(() => { vi.resetAllMocks() })

describe('Membership reminder flow', () => {
  it('hromadný náhled pošle jen filtr bez stavu úhrady a vypíše přeskočené bez e-mailu', async () => {
    api.reminderPreview.mockResolvedValueOnce(preview)
    const w = mounted()
    await flushPromises()
    expect(api.reminderPreview).toHaveBeenCalledWith(5, { filters: { search: 'syn', year: 2026, title_key: '' } })
    expect(w.findAll('[data-section="reminder-item"]')).toHaveLength(1)
    expect(w.get('[data-section="reminder-item"]').text()).toContain('2026001')
    const skipped = w.get('[data-section="reminder-skipped"]')
    expect(skipped.attributes('data-reason')).toBe('no_email')
    expect(skipped.text()).toContain('Bez Mailu')
    expect(skipped.text()).toContain(cs.nonprofitMembership.reminders.skip_no_email)
  })

  it('odešle jen členy z náhledu a ukáže výsledek', async () => {
    api.reminderPreview.mockResolvedValueOnce(preview)
    api.sendReminders.mockResolvedValueOnce({ sent: [{ member_id: 4, recipients: 1, open_cents: 50000 }], skipped: [], failed: [] })
    const w = mounted({ filters: null, memberIds: [4, 5] })
    await flushPromises()
    expect(api.reminderPreview).toHaveBeenCalledWith(5, { member_ids: [4, 5] })
    await w.get('[data-action="reminders-send"]').trigger('click')
    await flushPromises()
    expect(api.sendReminders).toHaveBeenCalledWith(5, [4])
    expect(w.get('[data-section="reminders-result"]').text()).toBe('Odesláno: 1, přeskočeno: 0, chyba: 0.')
    expect(w.emitted('done')).toHaveLength(1)
    expect(w.find('[data-action="reminders-send"]').exists()).toBe(false)
  })

  it('bez práva odeslat ukáže jen náhled a bez dlužníků nejde nic odeslat', async () => {
    api.reminderPreview.mockResolvedValueOnce(preview).mockResolvedValueOnce({ ...preview, items: [], total_open_cents: 0 })
    const readonly = mounted({ canSend: false })
    await flushPromises()
    expect(readonly.find('[data-action="reminders-send"]').exists()).toBe(false)
    expect(readonly.find('[data-section="reminders-no-right"]').exists()).toBe(true)
    const empty = mounted()
    await flushPromises()
    expect(empty.get('[data-action="reminders-send"]').attributes('disabled')).toBeDefined()
    expect(empty.find('[data-section="reminders-empty"]').exists()).toBe(true)
  })
})
