import { beforeEach, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { reactive } from 'vue'
import View from '@/views/NonprofitDppoView.vue'
const auth = vi.hoisted(() => ({ user: { id: 1 } as { id: number } | null, csrfToken: 'synthetic-csrf', can: vi.fn() }))
const supplier = vi.hoisted(() => ({ currentSupplierId: 1 }))
const route = vi.hoisted(() => ({ query: {} as Record<string, string> }))
const router = vi.hoisted(() => ({ replace: vi.fn() }))
vi.mock('vue-i18n', async () => { const { ref } = await import('vue'); return { useI18n: () => ({ t: (key: string) => key, te: () => false, locale: ref('cs') }) } })
vi.mock('vue-router', () => ({ useRoute: () => reactive(route), useRouter: () => router }))
vi.mock('@/components/accounting/nonprofitDppo/NonprofitDppoWorkspace.vue', () => ({ default: { name: 'NonprofitDppoWorkspace', props: ['supplier', 'canManage', 'canEditReturn', 'canWriteAccounting', 'canReadReports', 'canCreatePeriod', 'initialPeriod', 'initialYear', 'step', 'currentStep'], template: '<div />' } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => auth }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => supplier }))
const Workspace = { props: ['supplier', 'canManage', 'canEditReturn', 'canWriteAccounting', 'canReadReports', 'canCreatePeriod', 'initialPeriod', 'initialYear', 'step', 'currentStep'], template: '<div />' }
beforeEach(() => { route.query = {}; auth.user = { id: 1 }; auth.csrfToken = 'synthetic-csrf'; auth.can.mockReset(); auth.can.mockReturnValue(true) })
it('uses distinct existing legal-confirm and native-return write permissions', () => { auth.can.mockImplementation((key: string, access: string) => key === 'accounting.periods.close' && access === 'write'); const w = mount(View, { global: { stubs: { NonprofitDppoWorkspace: Workspace } } }); const props = w.findComponent(Workspace).props(); expect(props).toMatchObject({ supplier: 1, canManage: true, canEditReturn: false }); expect(auth.can).toHaveBeenCalledWith('reports', 'write'); w.unmount() })
it.each(['no session', 'no CSRF', 'readonly'])('does not enable mutations with %s', mode => { if (mode === 'no session') auth.user = null; if (mode === 'no CSRF') auth.csrfToken = ''; if (mode === 'readonly') auth.can.mockReturnValue(false); const w = mount(View, { global: { stubs: { NonprofitDppoWorkspace: Workspace } } }); expect(w.findComponent(Workspace).props()).toMatchObject({ canManage: false, canEditReturn: false }); w.unmount() })
it('keeps the period selected in the workspace in the address', async () => { route.query = { period: '8', tab: 'x' }; router.replace.mockReset(); const w = mount(View, { global: { stubs: { NonprofitDppoWorkspace: Workspace } } }); w.findComponent(Workspace).vm.$emit('period', 8); await flushPromises(); expect(router.replace).not.toHaveBeenCalled(); w.findComponent(Workspace).vm.$emit('period', 7); await flushPromises(); expect(router.replace).toHaveBeenCalledWith({ query: { period: '7', tab: 'x' } }); w.unmount() })
it('passes the period from the J6 legal profile link to the workspace', () => { route.query = { period: '8' }; const w = mount(View, { global: { stubs: { NonprofitDppoWorkspace: Workspace } } }); expect(w.findComponent(Workspace).props('initialPeriod')).toBe(8); w.unmount() })
it('passes the year from the income tax link and replaces it in the address with the resolved period', async () => { route.query = { year: '2025', tab: 'x' }; router.replace.mockReset(); const w = mount(View, { global: { stubs: { NonprofitDppoWorkspace: Workspace } } }); expect(w.findComponent(Workspace).props()).toMatchObject({ initialPeriod: 0, initialYear: 2025 }); w.findComponent(Workspace).vm.$emit('period', 8); await flushPromises(); expect(router.replace).toHaveBeenCalledWith({ query: { period: '8', tab: 'x' } }); w.unmount() })
it.each(['abc', '20255', ''])('ignores an invalid year %s in the address', year => { route.query = { year }; const w = mount(View, { global: { stubs: { NonprofitDppoWorkspace: Workspace } } }); expect(w.findComponent(Workspace).props('initialYear')).toBe(0); w.unmount() })
it.each([['accounting', 'write', 'canWriteAccounting'], ['reports', 'read', 'canReadReports'], ['accounting.periods.manage', 'write', 'canCreatePeriod']])('passes the right %s:%s as %s only', (key, access, prop) => { auth.can.mockImplementation((k: string, a: string) => k === key && a === access); const w = mount(View, { global: { stubs: { NonprofitDppoWorkspace: Workspace } } }); expect(w.findComponent(Workspace).props()).toMatchObject({ canManage: false, canEditReturn: false, canWriteAccounting: false, canReadReports: false, canCreatePeriod: false, [prop]: true }); w.unmount() })
it('opens the step from the link, ignores an unknown one and follows later links', async () => {
  const live = reactive(route)
  live.query = { period: '8', step: 'acceptance' }
  const w = mount(View); const shown = () => w.findComponent(Workspace).props('step')
  expect(shown()).toBe('acceptance')
  live.query = { period: '8', step: 'nonsense' }; await flushPromises()
  expect(shown()).toBeNull()
  live.query = { period: '8', step: 'profile' }; await flushPromises()
  expect(shown()).toBe('profile')
  w.unmount()
})
it('writes the period and the step into the address together and lets the later step win over a slow address', async () => {
  const live = reactive(route), arrived: Array<() => void> = []
  live.query = { period: '8', tab: 'x' }
  router.replace.mockReset(); router.replace.mockImplementation(({ query }: { query: Record<string, string> }) => new Promise<void>(done => { arrived.push(() => { live.query = query; done() }) }))
  const w = mount(View); const child = () => w.findComponent(Workspace)
  child().vm.$emit('period', 7); child().vm.$emit('step', 'readiness'); await flushPromises()
  expect(router.replace.mock.calls).toEqual([[{ query: { period: '7', step: 'readiness', tab: 'x' } }]])
  child().vm.$emit('step', null); await flushPromises()
  arrived[0]!(); await flushPromises()
  // Opožděná adresa předchozího kroku panel nevrátí.
  expect(child().props('step')).toBeNull()
  expect(router.replace).toHaveBeenLastCalledWith({ query: { period: '7', tab: 'x' } })
  arrived[1]!(); await flushPromises()
  expect(live.query).toEqual({ period: '7', tab: 'x' })
  w.unmount()
})
