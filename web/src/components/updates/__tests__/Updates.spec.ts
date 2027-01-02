import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { ReleaseEntry, UpdateSettings } from '@/api/update'

const m = vi.hoisted(() => ({
  settings: vi.fn(), saveSettings: vi.fn(), testSettings: vi.fn(),
  history: vi.fn(), changes: vi.fn(), sendRun: vi.fn(),
  news: vi.fn(), markSeen: vi.fn(), success: vi.fn(), error: vi.fn(),
}))
vi.mock('@/api/update', () => ({ updateApi: m }))
vi.mock('@/api/whatsNew', () => ({ whatsNewApi: { get: m.news, markSeen: m.markSeen } }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.success, error: m.error }) }))
const auth = vi.hoisted(() => ({ isDemo: false, user: { email: 'admin@example.test' } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => auth }))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (k: string, p?: Record<string, unknown>) => (p ? `${k}:${JSON.stringify(p)}` : k), d: (x: Date) => x.toISOString() }),
}))

import ReleaseList from '../ReleaseList.vue'
import UpdateHistory from '../UpdateHistory.vue'
import UpdateNotifications from '../UpdateNotifications.vue'
import WhatsNew from '@/pages/WhatsNew.vue'
import { useWhatsNew } from '@/composables/useWhatsNew'

const release = (version: string): ReleaseEntry => ({
  version, published_at: '2027-01-01T10:00:00Z', summary: `Souhrn ${version}`, notes_md: `- text ${version} <img src=x onerror=alert(1)>`, url: `https://github.com/x/${version}`,
})
const settings = (over: Partial<UpdateSettings> = {}): UpdateSettings => ({
  notify_available: false, notify_manual_success: false, notify_auto_success: false, notify_failed: false,
  recipients: [], locale: 'cs', auto_enabled: false, auto_time: '02:30', auto_last_at: null, auto_last_result: null,
  auto_last_message: null, managed: false, auto_unavailable: null, timezone: 'Europe/Prague', task_last_run_at: null, task_running: false, ...over,
})
const global = { stubs: { RouterLink: true } }

beforeEach(() => {
  Object.values(m).forEach(fn => fn.mockReset())
  m.markSeen.mockResolvedValue({ seen: '7.3.0' })
  auth.isDemo = false
})

describe('ReleaseList', () => {
  it('rozbalí jen nejnovější vydání a umí rozbalit i sbalit vše', async () => {
    const w = mount(ReleaseList, { props: { releases: [release('7.3.0'), release('7.2.0')] } })
    expect(w.findAll('.release-notes')).toHaveLength(1)
    expect(w.get('[data-release="7.3.0"]').text()).toContain('text 7.3.0')
    expect(w.find('img').exists()).toBe(false)
    await w.get('[data-test="release-toggle-all"]').trigger('click')
    expect(w.findAll('.release-notes')).toHaveLength(2)
    await w.get('[data-test="release-toggle-all"]').trigger('click')
    expect(w.findAll('.release-notes')).toHaveLength(0)
  })

  it('doplnění starších vydání nechá otevřené položky', async () => {
    const w = mount(ReleaseList, { props: { releases: [release('7.3.0'), release('7.2.0')] } })
    await w.get('[data-release="7.2.0"] button').trigger('click')
    await w.setProps({ releases: [release('7.3.0'), release('7.2.0'), release('7.1.0')] })
    expect(w.findAll('.release-notes')).toHaveLength(2)
  })
})

describe('UpdateNotifications', () => {
  it('výchozí stav je vypnutý, předvyplní správce a uloží příjemce po řádcích', async () => {
    m.settings.mockResolvedValue(settings())
    m.saveSettings.mockImplementation(async input => settings(input))
    const w = mount(UpdateNotifications, { global })
    await flushPromises()
    expect(w.findAll('[role="switch"][aria-checked="true"]')).toHaveLength(0)
    expect((w.get('[data-test="recipients"]').element as HTMLTextAreaElement).value).toBe('admin@example.test')
    expect(w.find('[data-testid="update-task-missing"]').exists()).toBe(false)
    await w.get('[data-test="notify_available"]').trigger('click')
    expect(w.find('[data-testid="update-task-missing"]').exists()).toBe(true)
    await w.get('[data-test="recipients"]').setValue('A@example.test\nb@example.test; a@example.test')
    await w.get('form').trigger('submit')
    await flushPromises()
    expect(m.saveSettings).toHaveBeenCalledWith(expect.objectContaining({ notify_available: true, recipients: ['a@example.test', 'b@example.test'] }))
  })

  it('mimo Docker a ve spravované instalaci automatiku nenabídne', async () => {
    m.settings.mockResolvedValue(settings({ auto_unavailable: 'not_docker' }))
    const native = mount(UpdateNotifications, { global })
    await flushPromises()
    expect(native.find('[data-test="auto-enabled"]').exists()).toBe(false)
    expect(native.text()).toContain('updates.auto_not_docker')

    m.settings.mockResolvedValue(settings({ managed: true, auto_unavailable: 'managed' }))
    const managed = mount(UpdateNotifications, { global })
    await flushPromises()
    expect(managed.find('[data-testid="auto-update"]').exists()).toBe(false)
    expect(managed.find('[data-test="notify_available"]').exists()).toBe(false)
  })
})

describe('UpdateHistory', () => {
  it('po rozbalení načte změny mezi verzemi záznamu a odešle přehled', async () => {
    const run = { id: 5, from_version: '7.1.0', target_version: '7.3.0', result_version: '7.3.0', method: 'manual', environment: 'docker', status: 'success', requested_by: 'Jana', message: null, started_at: '2027-01-01T10:00:00Z', finished_at: null, deliveries: [] }
    m.history.mockResolvedValue({ items: [run], total: 1 })
    m.changes.mockResolvedValue({ from: '7.1.0', to: '7.3.0', count: 2, complete: false, releases: [release('7.3.0'), release('7.2.0')] })
    m.sendRun.mockResolvedValue({ sent: ['a@example.test'], failed: [{ recipient: 'b@example.test', error: 'chyba' }] })
    const w = mount(UpdateHistory)
    await flushPromises()
    await w.get('[data-run="5"] button').trigger('click')
    await flushPromises()
    expect(m.changes).toHaveBeenCalledWith('7.1.0', '7.3.0')
    expect(w.text()).toContain('updates.changes_incomplete')
    await w.get('form').trigger('submit')
    await flushPromises()
    expect(m.sendRun).toHaveBeenCalledWith(5, undefined)
    expect(m.success).toHaveBeenCalledOnce()
    expect(m.error).toHaveBeenCalledOnce()
  })
})

describe('Co je nového', () => {
  it('stránka označí nová vydání a zapíše viděnou verzi, v ukázce ne', async () => {
    m.news.mockResolvedValue({ current: '7.3.0', seen: '7.1.0', unseen_count: 2, total: 3, releases: [release('7.3.0'), release('7.2.0'), release('7.1.0')] })
    const w = mount(WhatsNew)
    await flushPromises()
    expect(w.text().match(/whats_new\.badge/g)).toHaveLength(2)
    expect(w.findAll('.release-notes')).toHaveLength(2)
    expect(m.markSeen).toHaveBeenCalledOnce()

    auth.isDemo = true
    mount(WhatsNew)
    await flushPromises()
    expect(m.markSeen).toHaveBeenCalledOnce()
  })

  it('upozornění po skrytí zmizí a bez historie se odkaz nenabízí', async () => {
    m.news.mockResolvedValue({ current: '7.3.0', seen: '7.1.0', unseen_count: 2, total: 3, releases: [release('7.3.0')] })
    const news = useWhatsNew()
    await news.load()
    expect(news.count.value).toBe(2)
    await news.dismiss()
    expect(news.count.value).toBe(0)
    expect(m.markSeen).toHaveBeenCalledOnce()

    m.news.mockResolvedValue({ current: 'unknown', seen: null, unseen_count: 0, total: 0, releases: [] })
    const empty = useWhatsNew()
    await empty.load()
    expect(empty.count.value).toBeNull()
  })
})
