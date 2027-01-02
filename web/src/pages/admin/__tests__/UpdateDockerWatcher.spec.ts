import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

/**
 * Docker: tlačítko Aktualizovat jen zapíše příznak, upgrade provede watcher na
 * hostu (issue #577). Když se watcher nehlásí, stránka to musí říct předem
 * a nabídnout registraci služby nebo ruční aktualizaci. Čeká-li příznak
 * a watcher neodpovídá, musí uživatel vědět, že má aktualizovat ručně.
 */

const m = vi.hoisted(() => ({
  status: vi.fn(),
  health: vi.fn(),
  changes: vi.fn(async () => ({ from: '7.0.0', to: '7.1.0', count: 1, complete: false, releases: [] as unknown[] })),
}))
vi.mock('vue-router', () => ({ useRoute: () => ({ query: {} }), useRouter: () => ({ replace: vi.fn() }) }))

vi.mock('@/api/update', () => ({
  updateApi: {
    status: m.status,
    refresh: vi.fn(),
    preflight: vi.fn(),
    trigger: vi.fn(),
    cancel: vi.fn(),
    changes: m.changes,
  },
}))
vi.mock('@/api/client', () => ({ systemApi: { health: m.health } }))
// Stránka se načítá prvním kolem pollingu; v testu proběhne jednou hned.
vi.mock('@/composables/useSessionAwarePolling', () => ({
  useSessionAwarePolling: (poll: (signal: AbortSignal) => Promise<void>) => {
    void poll(new AbortController().signal)
  },
}))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({
    t: (key: string, params?: Record<string, unknown>) => (params ? `${key}:${JSON.stringify(params)}` : key),
    te: () => false,
  }),
}))
const authState = vi.hoisted(() => ({ isSuperadmin: true, isManagedInstallation: false }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => authState }))

import Update from '@/pages/admin/Update.vue'

function baseStatus(overrides: Record<string, unknown> = {}) {
  return {
    current: '7.0.0',
    latest: '7.1.0',
    has_update: true,
    release_notes_md: null,
    release_url: null,
    published_at: null,
    last_check_at: new Date().toISOString(),
    last_check_error: null,
    cache_stale: false,
    environment: 'docker',
    upgrade_in_progress: false,
    upgrade_progress: null,
    last_upgrade_result: null,
    docker_watcher: { seen: false, alive: false, busy: false, heartbeat_at: null, interval_s: null, age_s: null },
    upgrade_watcher_stalled: false,
    ...overrides,
  }
}

async function mountPage() {
  const wrapper = mount(Update)
  await flushPromises()
  return wrapper
}

describe('Update.vue: watcher Docker aktualizací', () => {
  beforeEach(() => {
    m.status.mockReset()
    m.health.mockReset()
    m.health.mockResolvedValue({ warnings: [] })
    authState.isManagedInstallation = false
  })

  it('bez heartbeatu upozorní a nabídne registraci služby i ruční aktualizaci', async () => {
    m.status.mockResolvedValue(baseStatus())
    const wrapper = await mountPage()

    const box = wrapper.find('[data-testid="update-watcher-missing"]')
    expect(box.exists()).toBe(true)
    expect(box.text()).toContain('updates.watcher_missing_never')
    expect(box.text()).toContain('sudo bash cmd/docker-install-watcher.sh')
    expect(box.text()).toContain('sudo ./docker-install-watcher.sh')
    expect(box.text()).toContain('bash cmd/docker-update.sh')
    expect(box.find('a[href="/manual?ch=102_Aktualizace"]').exists()).toBe(true)
  })

  it('u starého heartbeatu ukáže čas posledního hlášení', async () => {
    m.status.mockResolvedValue(baseStatus({
      docker_watcher: {
        seen: true, alive: false, busy: false,
        heartbeat_at: '2026-12-01T08:00:00Z', interval_s: 30, age_s: 9999,
      },
    }))
    const wrapper = await mountPage()

    expect(wrapper.find('[data-testid="update-watcher-missing"]').text()).toContain('updates.watcher_missing_stale')
  })

  it('živý watcher nic nehlásí', async () => {
    m.status.mockResolvedValue(baseStatus({
      docker_watcher: {
        seen: true, alive: true, busy: false,
        heartbeat_at: new Date().toISOString(), interval_s: 30, age_s: 5,
      },
    }))
    const wrapper = await mountPage()

    expect(wrapper.find('[data-testid="update-watcher-missing"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="update-watcher-stalled"]').exists()).toBe(false)
  })

  it('nativní ani spravovaná instalace upozornění nedostanou', async () => {
    m.status.mockResolvedValue(baseStatus({ environment: 'native', docker_watcher: null }))
    expect((await mountPage()).find('[data-testid="update-watcher-missing"]').exists()).toBe(false)

    authState.isManagedInstallation = true
    m.status.mockResolvedValue(baseStatus())
    expect((await mountPage()).find('[data-testid="update-watcher-missing"]').exists()).toBe(false)
  })

  it('zaseknutý upgrade bez watcheru vyzve k ruční aktualizaci vedle zrušení příznaku', async () => {
    m.status.mockResolvedValue(baseStatus({ upgrade_in_progress: true, upgrade_watcher_stalled: true }))
    const wrapper = await mountPage()

    const stalled = wrapper.find('[data-testid="update-watcher-stalled"]')
    expect(stalled.exists()).toBe(true)
    expect(stalled.text()).toContain('updates.watcher_stalled_title')
    expect(stalled.text()).toContain('bash cmd/docker-update.sh')
    expect(wrapper.text()).toContain('updates.cancel_stuck')
    expect(wrapper.find('[data-testid="update-watcher-missing"]').exists()).toBe(false)
  })

  it('upgrade, který watcher teprve převezme, výzvu k ručnímu postupu neukáže', async () => {
    m.status.mockResolvedValue(baseStatus({ upgrade_in_progress: true, upgrade_watcher_stalled: false }))
    const wrapper = await mountPage()

    expect(wrapper.find('[data-testid="update-watcher-stalled"]').exists()).toBe(false)
  })

  it('u dostupné verze ukáže vydání od běžící verze a neúplnost aktualizaci nebrání', async () => {
    m.status.mockResolvedValue(baseStatus())
    const w = mount(Update)
    await flushPromises()
    expect(m.changes).toHaveBeenCalledWith('7.0.0', '7.1.0')
    expect(w.find('[data-testid="update-changes-incomplete"]').exists()).toBe(true)
    expect(w.text()).toContain('updates.trigger_update')
  })
})
