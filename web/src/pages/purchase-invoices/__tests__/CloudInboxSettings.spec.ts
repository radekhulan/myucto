import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { PurchaseCloudConnections, PurchaseCloudSettings } from '@/api/purchaseCloudSettings'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import CloudInboxSettings from '../CloudInboxSettings.vue'
import ManagedMicrosoftCloudSettings from '../ManagedMicrosoftCloudSettings.vue'
import MicrosoftFolderPicker from '../MicrosoftFolderPicker.vue'

const api = vi.hoisted(() => ({ getAll: vi.fn(), verify: vi.fn(), setEnabled: vi.fn(), remove: vi.fn(),
  microsoftOptions: vi.fn(), microsoft: vi.fn() }))
vi.mock('@/api/purchaseCloudSettings', () => ({ purchaseCloudSettingsApi: api }))
vi.mock('@/api/errors', () => ({ apiErrorMessage: (error: Error) => error.message }))
vi.mock('@/composables/useFormat', () => ({ formatDateTime: (value: string) => value }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ isCompanyAdminRole: true, canWrite: () => true, canRead: () => true }) }))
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

const modalStub = {
  props: ['title'],
  template: '<section role="dialog" :aria-label="title"><slot /><slot name="footer" /></section>',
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

  it('nabízí čtvrtou volbu a zobrazí průvodce Microsoftem', async () => {
    const wrapper = await mountSettings()
    expect(wrapper.findAll('option').map(option => option.element.value)).toEqual(['google', 'sharepoint', 'onedrive', 'microsoft'])
    await wrapper.get('select').setValue('microsoft')
    expect(wrapper.findComponent(ManagedMicrosoftCloudSettings).exists()).toBe(true)
  })

  it('v dialogu vybírá vstup a vnořený archiv a po uložení předá jejich ID', async () => {
    const connected = { ...settings, enabled: false,
      config: { ...settings.config!, provider: 'onedrive' as const, microsoft_managed: true } }
    const input = { id: 'input', name: 'Import' }
    const archive = { id: 'archive', name: 'Archive' }
    const pages = {
      root: { folders: [input], next: null },
      input: { folders: [archive], next: null },
      archive: { folders: [], next: null },
    }
    api.microsoftOptions.mockResolvedValueOnce({ personal: true, business: null })
    api.microsoft.mockImplementation(async ({ command, parent }) => {
      if (command === 'personal_start') return { session: 'session', user_code: 'code', verification_url: 'https://www.microsoft.com/link' }
      if (command === 'personal_poll') return { pending: false }
      if (command === 'personal_folders') return pages[(parent ?? 'root') as keyof typeof pages]
      if (command === 'personal_save') return connected
      throw new Error(command)
    })
    const wrapper = shallowMount(ManagedMicrosoftCloudSettings, {
      props: { connections: { google: empty, onedrive: empty, sharepoint: empty } },
      global: { stubs: { MicrosoftFolderPicker: false, Modal: modalStub } },
    })
    const button = (key: string) => wrapper.findAll('button').find(item => item.text() === key)!
    const dialog = () => wrapper.get('[role="dialog"]')
    const selectFolder = () => button('purchase_cloud.microsoft.choose_current')
    await flushPromises()
    await wrapper.get('input[type="checkbox"]').setValue(true)
    await button('purchase_cloud.onedrive_connect').trigger('click')
    await flushPromises()
    await button('purchase_cloud.onedrive_finish').trigger('click')
    await flushPromises()

    expect(dialog().attributes('aria-label')).toBe('purchase_cloud.microsoft.choose_input')
    expect(selectFolder().attributes('disabled')).toBeDefined()
    await button('Import').trigger('click')
    await flushPromises()
    expect(dialog().get('[aria-current="location"]').text()).toBe('Import')
    await selectFolder().trigger('click')
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="onedrive-input-path"]').text()).toContain('/ Import')

    await button('purchase_cloud.microsoft.choose_archive').trigger('click')
    await flushPromises()
    expect(dialog().attributes('aria-label')).toBe('purchase_cloud.microsoft.choose_archive')
    await button('Import').trigger('click')
    await flushPromises()
    expect(selectFolder().attributes('disabled')).toBeDefined()
    expect(dialog().text()).toContain('purchase_cloud.microsoft.different_folders')
    await button('Archive').trigger('click')
    await flushPromises()
    await selectFolder().trigger('click')
    expect(wrapper.get('[data-testid="onedrive-archive-path"]').text()).toContain('/ Import / Archive')

    await button('purchase_cloud.microsoft.change_input').trigger('click')
    await flushPromises()
    expect(dialog().get('[aria-current="location"]').text()).toBe('Import')
    await dialog().findAll('button').find(item => item.text() === 'common.cancel')!.trigger('click')
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="onedrive-input-path"]').text()).toContain('/ Import')

    await button('common.save').trigger('click')
    await flushPromises()
    expect(api.microsoft).toHaveBeenNthCalledWith(1, { command: 'personal_start', archive: true })
    expect(api.microsoft).toHaveBeenLastCalledWith({ command: 'personal_save', session: 'session', folder: 'input', archive: 'archive', since: null })
    expect(wrapper.emitted('changed')).toEqual([['onedrive', connected]])
  })

  it('načte další složky, zopakuje neúspěšné otevření a vrátí se o úroveň výš', async () => {
    const input = { id: 'input', name: 'Import' }
    const other = { id: 'other', name: 'Další složka' }
    const root = { folders: [input], next: 'cursor' }
    const load = vi.fn().mockResolvedValueOnce(root)
      .mockResolvedValueOnce({ folders: [other], next: null })
      .mockRejectedValueOnce(new Error('Dočasná chyba'))
      .mockResolvedValueOnce({ folders: [], next: null })
      .mockResolvedValueOnce(root)
    const wrapper = shallowMount(MicrosoftFolderPicker, {
      props: { kind: 'input', loadFolders: load },
      global: { stubs: { Modal: modalStub } },
    })
    const button = (key: string) => wrapper.findAll('button').find(item => item.text() === key)!
    await flushPromises()
    await button('purchase_cloud.microsoft.more_folders').trigger('click')
    await flushPromises()
    expect(load).toHaveBeenNthCalledWith(2, null, 'cursor')
    expect(wrapper.findAll('li').map(item => item.text())).toEqual(['Import', 'Další složka'])

    await button('Další složka').trigger('click')
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toBe('Dočasná chyba')
    await button('purchase_email.retry').trigger('click')
    await flushPromises()
    expect(load).toHaveBeenNthCalledWith(4, 'other', null)
    expect(wrapper.get('[aria-current="location"]').text()).toBe('Další složka')
    expect(button('purchase_cloud.microsoft.choose_current').attributes('disabled')).toBeUndefined()
    await button('purchase_cloud.microsoft.parent_folder').trigger('click')
    await flushPromises()
    expect(load).toHaveBeenNthCalledWith(5, null, null)
    expect(wrapper.get('[aria-current="location"]').text()).toBe('purchase_cloud.microsoft.root')
  })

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
