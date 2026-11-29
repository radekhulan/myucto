import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { PurchaseCloudConnections, PurchaseCloudSettings } from '@/api/purchaseCloudSettings'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import CloudInboxSettings from '../CloudInboxSettings.vue'

const api = vi.hoisted(() => ({ getAll: vi.fn(), verify: vi.fn(), setEnabled: vi.fn(), remove: vi.fn() }))
vi.mock('@/api/purchaseCloudSettings', () => ({ purchaseCloudSettingsApi: api }))
vi.mock('@/api/errors', () => ({ apiErrorMessage: (error: Error) => error.message }))
vi.mock('@/composables/useFormat', () => ({ formatDateTime: (value: string) => value }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ isCompanyAdminRole: true, canWrite: () => true }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 1 }) }))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({
    t: (key: string) => key,
    te: (key: string) => key === 'purchase_cloud.errors.sharepoint_remote_http_401',
  }),
}))

const settings: PurchaseCloudSettings = {
  config: {
    provider: 'google', folder: 'input', archive: 'archive', drive_id: '', library_url: '',
    tenant_id: '', client_id: '', import_since: null,
  },
  revision: 'version',
  credentials_saved: true,
  verified_at: '2026-11-29 18:00:00',
  enabled: true,
  paused: false,
}

const empty: PurchaseCloudSettings = {
  config: null, revision: null, credentials_saved: false, verified_at: null, enabled: false, paused: false,
}

async function mountSettings(data = settings, other: Partial<PurchaseCloudConnections> = {}) {
  api.getAll.mockResolvedValueOnce({ google: empty, sharepoint: empty, onedrive: empty, ...other,
    [data.config!.provider]: data })
  const wrapper = shallowMount(CloudInboxSettings)
  await flushPromises()
  return wrapper
}

describe('Nastavení importu ze sdíleného disku', () => {
  beforeEach(() => vi.resetAllMocks())

  it('odliší chybu nového ověření od času posledního úspěchu', async () => {
    const data = { ...settings, enabled: false, config: { ...settings.config!, provider: 'sharepoint' as const } }
    const wrapper = await mountSettings(data)
    const verify = wrapper.findAll('button').find(button => button.text() === 'purchase_cloud.verify')!
    api.verify.mockRejectedValueOnce({ response: { data: { error: { code: 'remote_http_401' } } } })

    await verify.trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('purchase_cloud.verified_time')
    expect(wrapper.get('[role="alert"]').text()).toBe(
      'purchase_cloud.verify_failed purchase_cloud.errors.sharepoint_remote_http_401',
    )
    expect(wrapper.text()).toContain('purchase_cloud.disabled')

    api.verify.mockResolvedValueOnce(data)
    await verify.trigger('click')
    await flushPromises()
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    expect(wrapper.get('[role="status"]').text()).toBe('purchase_cloud.verified')
  })

  it('pozastaví a znovu spustí import se stejným ověřeným nastavením', async () => {
    const wrapper = await mountSettings()
    const paused = { ...settings, enabled: false, paused: true }
    api.setEnabled.mockResolvedValueOnce(paused).mockResolvedValueOnce(settings)
    await wrapper.findAll('button').find(button => button.text() === 'purchase_cloud.pause')!.trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('purchase_cloud.paused')
    wrapper.unmount()

    const reopened = await mountSettings(paused)
    const resume = reopened.findAll('button').find(button => button.text() === 'purchase_cloud.resume')!
    expect(resume.attributes('disabled')).toBeUndefined()
    expect(reopened.text()).toContain('purchase_cloud.credentials_saved')
    expect(reopened.text()).toContain('purchase_cloud.verified_time')
    await resume.trigger('click')
    await flushPromises()

    expect(api.setEnabled.mock.calls).toEqual([['version', false], ['version', true]])
    expect(api.remove).not.toHaveBeenCalled()
    expect(reopened.text()).toContain('purchase_cloud.enabled')
  })

  it('smaže nastavení po potvrzení a vyčistí formulář', async () => {
    const wrapper = await mountSettings()
    const remove = () => wrapper.findAll('button').find(button => button.text() === 'purchase_cloud.delete')!
    await remove().trigger('click')
    wrapper.getComponent(ConfirmDialog).vm.$emit('cancel')
    await flushPromises()
    expect(api.remove).not.toHaveBeenCalled()

    api.remove.mockResolvedValueOnce(empty)
    await remove().trigger('click')
    wrapper.getComponent(ConfirmDialog).vm.$emit('confirm')
    await flushPromises()

    expect(api.remove).toHaveBeenCalledExactlyOnceWith('version')
    expect(wrapper.findAll('input').filter(input => input.attributes('type') !== 'date').map(input => input.element.value))
      .toEqual(['', ''])
    expect(wrapper.text()).toContain('purchase_cloud.deleted')
    expect(wrapper.text()).not.toContain('purchase_cloud.credentials_saved')
    expect(remove()).toBeUndefined()
  })

  it('ovládá nastavení a akce pouze vybraného poskytovatele', async () => {
    const sharepoint: PurchaseCloudSettings = { ...settings, revision: 'microsoft-version',
      config: { ...settings.config!, provider: 'sharepoint', folder: 'microsoft-input' } }
    const wrapper = await mountSettings(settings, { sharepoint })
    const provider = wrapper.get('select')
    const button = (key: string) => wrapper.findAll('button').find(item => item.text() === key)!
    expect(provider.text()).toContain('purchase_cloud.google (purchase_cloud.provider_active)')
    expect(provider.text()).toContain('purchase_cloud.sharepoint (purchase_cloud.provider_active)')

    await provider.setValue('sharepoint')
    expect(wrapper.findAll('input').map(input => input.element.value)).toContain('microsoft-input')
    api.setEnabled.mockResolvedValueOnce({ ...sharepoint, enabled: false, paused: true })
    await button('purchase_cloud.pause').trigger('click')
    await flushPromises()
    expect(api.setEnabled).toHaveBeenCalledExactlyOnceWith('microsoft-version', false)

    await provider.setValue('google')
    expect(wrapper.text()).toContain('purchase_cloud.enabled')
    expect(wrapper.findAll('input').map(input => input.element.value)).toContain('input')
    await provider.setValue('sharepoint')
    expect(wrapper.text()).toContain('purchase_cloud.paused')

    api.remove.mockResolvedValueOnce(empty)
    await button('purchase_cloud.delete').trigger('click')
    wrapper.getComponent(ConfirmDialog).vm.$emit('confirm')
    await flushPromises()
    expect(api.remove).toHaveBeenCalledExactlyOnceWith('microsoft-version')
    await provider.setValue('google')
    expect(wrapper.text()).toContain('purchase_cloud.enabled')
    expect(wrapper.text()).toContain('purchase_cloud.credentials_saved')
  })
})
