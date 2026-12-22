import { beforeEach, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import View from '@/views/NonprofitDppoView.vue'
const auth = vi.hoisted(() => ({ user: { id: 1 } as { id: number } | null, csrfToken: 'synthetic-csrf', can: vi.fn() }))
const supplier = vi.hoisted(() => ({ currentSupplierId: 1 }))
const route = vi.hoisted(() => ({ query: {} as Record<string, string> }))
const router = vi.hoisted(() => ({ replace: vi.fn() }))
vi.mock('vue-router', () => ({ useRoute: () => route, useRouter: () => router }))
vi.mock('@/components/accounting/nonprofitDppo/NonprofitDppoWorkspace.vue', () => ({ default: { name: 'NonprofitDppoWorkspace', props: ['supplier', 'canManage', 'canEditReturn', 'initialPeriod', 'initialYear'], template: '<div />' } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => auth }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => supplier }))
const Workspace = { props: ['supplier', 'canManage', 'canEditReturn', 'initialPeriod', 'initialYear'], template: '<div />' }
beforeEach(() => { route.query = {}; auth.user = { id: 1 }; auth.csrfToken = 'synthetic-csrf'; auth.can.mockReset(); auth.can.mockReturnValue(true) })
it('uses distinct existing legal-confirm and native-return write permissions', () => { auth.can.mockImplementation((key: string, access: string) => key === 'accounting.periods.close' && access === 'write'); const w = mount(View, { global: { stubs: { NonprofitDppoWorkspace: Workspace } } }); const props = w.findComponent(Workspace).props(); expect(props).toMatchObject({ supplier: 1, canManage: true, canEditReturn: false }); expect(auth.can).toHaveBeenCalledWith('reports', 'write'); w.unmount() })
it.each(['no session', 'no CSRF', 'readonly'])('does not enable mutations with %s', mode => { if (mode === 'no session') auth.user = null; if (mode === 'no CSRF') auth.csrfToken = ''; if (mode === 'readonly') auth.can.mockReturnValue(false); const w = mount(View, { global: { stubs: { NonprofitDppoWorkspace: Workspace } } }); expect(w.findComponent(Workspace).props()).toMatchObject({ canManage: false, canEditReturn: false }); w.unmount() })
it('keeps the period selected in the workspace in the address', () => { route.query = { period: '8', tab: 'x' }; router.replace.mockReset(); const w = mount(View, { global: { stubs: { NonprofitDppoWorkspace: Workspace } } }); w.findComponent(Workspace).vm.$emit('period', 8); expect(router.replace).not.toHaveBeenCalled(); w.findComponent(Workspace).vm.$emit('period', 7); expect(router.replace).toHaveBeenCalledWith({ query: { period: '7', tab: 'x' } }); w.unmount() })
it('passes the period from the J6 legal profile link to the workspace', () => { route.query = { period: '8' }; const w = mount(View, { global: { stubs: { NonprofitDppoWorkspace: Workspace } } }); expect(w.findComponent(Workspace).props('initialPeriod')).toBe(8); w.unmount() })
it('passes the year from the income tax link and replaces it in the address with the resolved period', () => { route.query = { year: '2025', tab: 'x' }; router.replace.mockReset(); const w = mount(View, { global: { stubs: { NonprofitDppoWorkspace: Workspace } } }); expect(w.findComponent(Workspace).props()).toMatchObject({ initialPeriod: 0, initialYear: 2025 }); w.findComponent(Workspace).vm.$emit('period', 8); expect(router.replace).toHaveBeenCalledWith({ query: { period: '8', tab: 'x' } }); w.unmount() })
it.each(['abc', '20255', ''])('ignores an invalid year %s in the address', year => { route.query = { year }; const w = mount(View, { global: { stubs: { NonprofitDppoWorkspace: Workspace } } }); expect(w.findComponent(Workspace).props('initialYear')).toBe(0); w.unmount() })
