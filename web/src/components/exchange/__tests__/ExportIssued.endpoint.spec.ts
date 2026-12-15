import { ref } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ locale: ref('cs-CZ'), t: (key: string) => key, tm: () => [], rt: (s: string) => s }),
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ scheduledPohodaExportEnabled: false }),
}))
vi.mock('@/composables/useYearOptions', () => ({ useYearOptions: () => ref([2026]) }))
vi.mock('@/workspace/supplierContext', () => ({ requestSupplierId: () => '42' }))

import ExportIssued from '@/components/exchange/ExportIssued.vue'

// Export vydaných faktur musí jít přes firemní endpoint (právo invoices + utilities.export),
// ne přes /api/admin/export, který RoutePermissionMap pouští jen superadminovi.
describe('ExportIssued – endpoint stažení', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('stahuje přes /api/invoices/export s hlavičkou firmy', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: false, status: 403, json: async () => ({ error: { message: 'x' } }) })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(ExportIssued)
    const button = wrapper.findAll('button').find(b => b.text().includes('export.download'))
    expect(button).toBeDefined()
    await button!.trigger('click')
    await flushPromises()

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0]
    expect(String(url)).toMatch(/^\/api\/invoices\/export\?/)
    expect(String(url)).not.toContain('/api/admin/')
    expect(init.headers['X-Supplier-Id']).toBe('42')
  })

  it('volba ABRA Flexi stáhne formát abra_flexi', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: false, status: 403, json: async () => ({ error: { message: 'x' } }) })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(ExportIssued)
    await wrapper.find('input[type="radio"][value="abra_flexi"]').setValue()
    await wrapper.findAll('button').find(b => b.text().includes('export.download'))!.trigger('click')
    await flushPromises()

    expect(String(fetchMock.mock.calls[0][0])).toContain('format=abra_flexi')
  })
})
