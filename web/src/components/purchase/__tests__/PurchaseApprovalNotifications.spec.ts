import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { reactive } from 'vue'
import PurchaseApprovalNotificationMonitor from '../PurchaseApprovalNotificationMonitor.vue'
import PurchaseApprovalNotificationSettings from '../PurchaseApprovalNotificationSettings.vue'

const m = vi.hoisted(() => ({
  get: vi.fn(), notify: vi.fn(), badge: vi.fn(), clear: vi.fn(), requestPermission: vi.fn(),
  toast: vi.fn(), dismiss: vi.fn(),
}))
const auth = reactive({ user: { id: 8 } as { id: number } | null, permissionsLoading: false, isClientRole: false, mayApprove: true })
const supplier = reactive({ currentSupplierId: 2 })
const security = reactive({ privacyCurtain: false })

vi.mock('@/api/client', () => ({ api: { get: m.get } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({
  get user() { return auth.user }, get permissionsLoading() { return auth.permissionsLoading }, get isClientRole() { return auth.isClientRole },
  canRead: (permission: string) => permission === 'purchase_invoices.approve' && auth.mayApprove,
}) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => supplier }))
vi.mock('@/stores/sessionSecurity', () => ({ useSessionSecurityStore: () => security }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ trackedInfo: m.toast, dismiss: m.dismiss }) }))
vi.mock('@/utils/purchaseApprovalNotifications', () => ({
  createPurchaseApprovalNotificationSurface: () => ({ show: m.notify, setBadge: m.badge, clear: m.clear }),
  purchaseApprovalNotificationPermission: () => 'denied', requestPurchaseApprovalNotificationPermission: m.requestPermission,
}))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key }),
}))

const preference = (company: number) => `myinvoice.approval_notifications.8.${company}`
const snapshot = (ids: string[], company = 2, user = 8, managed = true) => ({
  data: { supplier_id: company, user_id: user, managed, task_ids: ids },
})

describe('upozornění na vlastní schvalovací úkoly', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.clearAllMocks()
    window.localStorage.clear()
    Object.assign(auth, { user: { id: 8 }, permissionsLoading: false, isClientRole: false, mayApprove: true })
    supplier.currentSupplierId = 2
    security.privacyCurtain = false
    m.get.mockReset().mockResolvedValue(snapshot([]))
  })

  afterEach(() => { vi.useRealTimers() })

  it('zahájí kontrolu až po výslovném zapnutí a při odepřeném systémovém oprávnění vysvětlí náhradní upozornění', async () => {
    m.get.mockResolvedValueOnce(snapshot(['5']))
    const monitor = mount(PurchaseApprovalNotificationMonitor, { props: { managed: true } })
    const settings = mount(PurchaseApprovalNotificationSettings, { props: { managed: true } })
    await flushPromises()
    expect(m.get).not.toHaveBeenCalled()
    await settings.get('button').trigger('click')
    await flushPromises()
    expect(localStorage.getItem(preference(2))).toBe('1')
    expect(m.requestPermission).toHaveBeenCalledOnce()
    expect(m.get).toHaveBeenCalledOnce()
    expect(settings.text()).toContain('flow_notifications.in_app')
    expect(monitor.emitted('pending')).toEqual([[1]])
    await settings.get('button').trigger('click')
    await vi.advanceTimersByTimeAsync(35_000)
    expect(localStorage.getItem(preference(2))).toBeNull()
    expect(m.get).toHaveBeenCalledOnce()
    expect(m.clear).toHaveBeenCalledOnce()
    settings.unmount()
    monitor.unmount()
  })

  it('rozpozná nový úkol se stejným počtem a po viditelnosti a odemčení naváže na poslední vzorek', async () => {
    localStorage.setItem(preference(2), '1')
    m.get.mockResolvedValueOnce(snapshot(['5'])).mockResolvedValueOnce(snapshot(['6'])).mockResolvedValueOnce(snapshot(['6']))
    m.notify.mockImplementation((_title, current, onFallback) => { if (current()) onFallback() })
    const monitor = mount(PurchaseApprovalNotificationMonitor, { props: { managed: true } })
    await flushPromises()
    expect(m.notify).not.toHaveBeenCalled()
    expect(monitor.emitted('pending')).toEqual([[1]])
    security.privacyCurtain = true
    await vi.advanceTimersByTimeAsync(60_000)
    expect(m.get).toHaveBeenCalledOnce()
    security.privacyCurtain = false
    await flushPromises()
    expect(m.notify).toHaveBeenCalledOnce()
    expect(m.toast).toHaveBeenCalledWith('flow_notifications.new_task')
    await vi.advanceTimersByTimeAsync(30_000)
    expect(m.notify).toHaveBeenCalledOnce()
    monitor.unmount()
  })

  it('nevezme rozpracovanou odpověď jiné firmy, načte novou firmu ihned a po odhlášení přestane', async () => {
    localStorage.setItem(preference(2), '1')
    localStorage.setItem(preference(3), '1')
    let finish!: (value: ReturnType<typeof snapshot>) => void
    m.get.mockReturnValueOnce(new Promise(resolve => { finish = resolve })).mockResolvedValueOnce(snapshot(['8'], 3))
    const monitor = mount(PurchaseApprovalNotificationMonitor, { props: { managed: true } })
    await flushPromises()
    const cancelled = m.get.mock.calls[0]?.[1].signal
    supplier.currentSupplierId = 3
    expect(cancelled.aborted).toBe(true)
    finish(snapshot(['40', '41'], 2))
    await flushPromises()
    expect(m.get).toHaveBeenLastCalledWith('/purchase-invoice-approvals/notification-snapshot', expect.objectContaining({ headers: { 'X-Supplier-Id': '3' } }))
    expect(monitor.emitted('pending')).toEqual([[1]])
    expect(m.notify).not.toHaveBeenCalled()
    auth.user = null
    await vi.advanceTimersByTimeAsync(60_000)
    expect(m.get).toHaveBeenCalledTimes(2)
    expect(m.clear).toHaveBeenCalledOnce()
    monitor.unmount()
  })

  it('nepolluje pro původní režim, klientskou roli ani účet bez práva ke schvalování', async () => {
    localStorage.setItem(preference(2), '1')
    const monitor = mount(PurchaseApprovalNotificationMonitor, { props: { managed: false } })
    await flushPromises()
    auth.isClientRole = true
    await monitor.setProps({ managed: true })
    auth.mayApprove = false
    auth.isClientRole = false
    await vi.advanceTimersByTimeAsync(60_000)
    expect(m.get).not.toHaveBeenCalled()
    monitor.unmount()
  })
})
