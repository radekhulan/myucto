import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import Settings from '../MembershipReminderSettings.vue'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'

const api = vi.hoisted(() => ({ reminderSettings: vi.fn(), saveReminderSettings: vi.fn() }))
vi.mock('@/api/nonprofitMembership', () => ({ membershipApi: api }))
const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() }))
vi.mock('@/composables/useToast', () => ({ useToast: () => toast }))

const defaults = { auto_enabled: false, days_after_due: 14, interval_days: 14, max_count: 3 }
const mounted = (canManage = true) => mount(Settings, { props: { supplier: 5, canManage }, global: { plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs, en } })] } })

beforeEach(() => { vi.resetAllMocks() })

describe('Membership reminder settings', () => {
  it('načte nastavení, hlídá rozsah a uloží zapnuté upomínky', async () => {
    api.reminderSettings.mockResolvedValueOnce(defaults)
    api.saveReminderSettings.mockImplementationOnce((_s: number, body: typeof defaults) => Promise.resolve(body))
    const w = mounted(); await flushPromises()
    expect(api.reminderSettings).toHaveBeenCalledWith(5)
    expect(w.get('[data-action="reminder-settings-save"]').attributes('disabled')).toBeDefined()
    await w.get('[data-field="reminder-auto-enabled"]').setValue(true)
    await w.get('[data-field="reminder-max-count"]').setValue('11')
    expect(w.find('[data-field="reminder-settings-invalid"]').exists()).toBe(true)
    expect(w.get('[data-action="reminder-settings-save"]').attributes('disabled')).toBeDefined()
    await w.get('[data-field="reminder-max-count"]').setValue('2')
    await w.get('[data-field="reminder-days-after-due"]').setValue('30')
    await w.get('form').trigger('submit'); await flushPromises()
    expect(api.saveReminderSettings).toHaveBeenCalledWith(5, { auto_enabled: true, days_after_due: 30, interval_days: 14, max_count: 2 })
    expect(toast.success).toHaveBeenCalledWith(cs.nonprofitMembership.reminderSettings.saved)
  })

  it('bez práva jen zobrazí nastavení', async () => {
    api.reminderSettings.mockResolvedValueOnce({ ...defaults, auto_enabled: true })
    const w = mounted(false); await flushPromises()
    expect(w.find('[data-action="reminder-settings-save"]').exists()).toBe(false)
    expect((w.get('[data-field="reminder-auto-enabled"]').element as HTMLInputElement).checked).toBe(true)
    expect(w.find('[data-section="reminder-settings-readonly"]').exists()).toBe(true)
  })
})
