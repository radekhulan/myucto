import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { PurchaseCloudConnections, PurchaseCloudSettings } from '@/api/purchaseCloudSettings'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import CloudInboxSettings from '../CloudInboxSettings.vue'
import ManagedMicrosoftCloudSettings from '../ManagedMicrosoftCloudSettings.vue'
import MicrosoftFolderPicker from '../MicrosoftFolderPicker.vue'

const api = vi.hoisted(() => ({ getAll: vi.fn(), verify: vi.fn(), setEnabled: vi.fn(), remove: vi.fn(),
  microsoftOptions: vi.fn(), microsoft: vi.fn(), setDistribution: vi.fn() }))
vi.mock('@/api/purchaseCloudSettings', () => ({ purchaseCloudSettingsApi: api, portalPurchaseCloudSettingsApi: api }))
vi.mock('@/api/errors', () => ({ apiErrorMessage: (error: Error) => error.message }))
vi.mock('@/composables/useFormat', () => ({ formatDate: (value: string) => value, formatDateTime: (value: string) => value }))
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
  folder_name: 'Vstupní doklady',
  archive_name: 'Importováno',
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
  const wrapper = shallowMount(CloudInboxSettings, { global: { stubs: { CloudConnectionOverview: false } } })
  await flushPromises()
  return wrapper
}

describe('Nastavení importu ze sdíleného disku', () => {
  beforeEach(() => vi.resetAllMocks())

  it('zapne rozdělování dokladů do firem a uloží vrácený stav', async () => {
    api.setDistribution.mockResolvedValueOnce({ ...settings, distribute_to_suppliers: true })
    const wrapper = await mountSettings()
    const checkbox = wrapper.get('[data-test="cloud-distribution"] input[type="checkbox"]')
    expect((checkbox.element as HTMLInputElement).checked).toBe(false)

    await checkbox.setValue(true)
    await flushPromises()

    expect(api.setDistribution).toHaveBeenCalledWith('version', true)
    expect((wrapper.get('[data-test="cloud-distribution"] input[type="checkbox"]').element as HTMLInputElement).checked).toBe(true)
  })

  it('v portálu klienta rozdělování do firem nenabízí', async () => {
    api.getAll.mockResolvedValueOnce({ google: settings, sharepoint: empty, onedrive: empty })
    const wrapper = shallowMount(CloudInboxSettings, { props: { portal: true }, global: { stubs: { CloudConnectionOverview: false } } })
    await flushPromises()

    expect(wrapper.find('[data-test="cloud-distribution"]').exists()).toBe(false)
  })

  it('nabízí čtvrtou volbu a zobrazí průvodce Microsoftem', async () => {
    const wrapper = await mountSettings()
    expect(wrapper.findAll('option').map(option => option.element.value)).toEqual(['google', 'sharepoint', 'onedrive', 'microsoft'])
    await wrapper.get('select').setValue('microsoft')
    expect(wrapper.findComponent(ManagedMicrosoftCloudSettings).exists()).toBe(true)
  })

  it('po souhlasu vybere firemní Microsoft i při aktivním Disku Google', async () => {
    api.getAll.mockResolvedValueOnce({ google: settings, sharepoint: empty, onedrive: empty })
    const wrapper = shallowMount(CloudInboxSettings, { props: { initialMicrosoftBusiness: true, businessConsentReturned: true } })
    await flushPromises()

    expect(wrapper.get('select').element.value).toBe('microsoft')
    expect(wrapper.getComponent(ManagedMicrosoftCloudSettings).props('initialAccount')).toBe('business')
    expect(wrapper.getComponent(ManagedMicrosoftCloudSettings).props('businessConsentReturned')).toBe(true)
  })

  it('umožní souhlas dříve, než je připravená firemní složka', async () => {
    api.microsoftOptions.mockResolvedValueOnce({ personal: true, business: { folders_configured: false, archive_available: false } })
    const wrapper = shallowMount(ManagedMicrosoftCloudSettings, {
      props: { initialAccount: 'business', connections: { google: settings, onedrive: empty, sharepoint: empty } },
    })
    await flushPromises()

    expect(wrapper.text()).toContain('purchase_cloud.microsoft.open_consent')
    expect(wrapper.text()).toContain('purchase_cloud.microsoft.business_unavailable')
    expect(wrapper.text()).not.toContain('purchase_cloud.microsoft.save_business')
    expect(wrapper.text()).not.toContain('Importováno')
  })

  it.each([false, true])('po souhlasu pokračuje podle stavu firemní složky (%s)', async foldersConfigured => {
    api.microsoftOptions.mockResolvedValueOnce({ personal: true,
      business: { folders_configured: foldersConfigured, archive_available: false } })
    const wrapper = shallowMount(ManagedMicrosoftCloudSettings, { props: {
      initialAccount: 'business', businessConsentReturned: true,
      connections: { google: settings, onedrive: empty, sharepoint: empty },
    } })
    await flushPromises()

    expect(wrapper.text()).toContain('purchase_cloud.microsoft.consent_returned')
    expect(wrapper.text()).not.toContain('purchase_cloud.microsoft.open_consent')
    expect(wrapper.text().includes('purchase_cloud.microsoft.consent_requires_folder')).toBe(!foldersConfigured)
    expect(wrapper.text().includes('purchase_cloud.microsoft.save_business')).toBe(foldersConfigured)
  })

  it.each([true, false])('otevře souhlas jedním klikem a nabídne odkaz při blokování okna (%s)', async canOpen => {
    api.microsoftOptions.mockResolvedValueOnce({ personal: true, business: { folders_configured: false, archive_available: false } })
    const url = 'https://login.microsoftonline.com/test/v2.0/adminconsent'
    api.microsoft.mockResolvedValueOnce({ url })
    const tab = { opener: window, closed: false, location: { replace: vi.fn() } }
    const open = vi.spyOn(window, 'open').mockReturnValue(canOpen ? tab as unknown as Window : null)
    try {
      const wrapper = shallowMount(ManagedMicrosoftCloudSettings, { props: {
        initialAccount: 'business', connections: { google: empty, onedrive: empty, sharepoint: empty },
      } })
      await flushPromises()
      await wrapper.get('button').trigger('click')
      await flushPromises()

      expect(open).toHaveBeenCalledOnce()
      expect(api.microsoft).toHaveBeenCalledExactlyOnceWith({ command: 'business_consent' })
      expect(open.mock.invocationCallOrder[0]).toBeLessThan(api.microsoft.mock.invocationCallOrder[0]!)
      if (canOpen) {
        expect(tab.opener).toBeNull()
        expect(tab.location.replace).toHaveBeenCalledExactlyOnceWith(url)
        expect(wrapper.find('a').exists()).toBe(false)
      } else {
        expect(wrapper.get('a').attributes('href')).toBe(url)
      }
    } finally {
      open.mockRestore()
    }
  })

  it('po souhlasu ověří zadané firemní složky na centrální instalaci', async () => {
    api.microsoftOptions.mockResolvedValueOnce({ personal: true,
      business: { folders_configured: false, archive_available: false, local_folder_setup: true } })
    api.microsoft.mockResolvedValueOnce(empty)
    const wrapper = shallowMount(ManagedMicrosoftCloudSettings, { props: {
      initialAccount: 'business', businessConsentReturned: true,
      connections: { google: settings, onedrive: empty, sharepoint: empty },
    } })
    await flushPromises()
    const [drive, folder, archive] = wrapper.findAll('input[type="text"]')
    expect(wrapper.get('button').attributes('disabled')).toBeDefined()
    await drive!.setValue('business-drive')
    await folder!.setValue('business-input')
    await archive!.setValue('business-archive')
    await wrapper.get('button').trigger('click')
    await flushPromises()

    expect(api.microsoft).toHaveBeenCalledExactlyOnceWith({ command: 'business_save_local', revision: null, since: null,
      drive_id: 'business-drive', folder: 'business-input', archive_folder: 'business-archive' })
  })

  it('nabízí pracovní přihlášení a správcovský souhlas schová do nastavení', async () => {
    api.microsoftOptions.mockResolvedValueOnce({ personal: true, work: true,
      business: { folders_configured: false, archive_available: false } })
    api.microsoft.mockResolvedValueOnce({ session: 'work-session', user_code: 'WORK-01', verification_url: 'https://login.microsoft.com/device' })
      .mockResolvedValueOnce({ pending: false, choose_library: true })
      .mockResolvedValueOnce({ items: [{ id: 'site', name: 'Finance' }], next: null })
      .mockResolvedValueOnce({ items: [{ id: 'work-library', name: 'Doklady' }], next: null })
      .mockResolvedValueOnce({ selected: true })
    const wrapper = shallowMount(ManagedMicrosoftCloudSettings, { props: {
      initialAccount: 'business', connections: { google: empty, onedrive: empty, sharepoint: empty },
    } })
    await flushPromises()
    expect(wrapper.get('details').element.open).toBe(false)
    expect(wrapper.find('input[type="text"]').exists()).toBe(false)
    await wrapper.findAll('select')[1]!.setValue('sharepoint')
    await wrapper.findAll('button').find(button => button.text() === 'purchase_cloud.microsoft.work_sign_in')!.trigger('click')
    await flushPromises()

    expect(api.microsoft).toHaveBeenCalledExactlyOnceWith({ command: 'work_start', archive: false, discover: true })
    expect(wrapper.text()).toContain('WORK-01')
    expect(wrapper.find('details').exists()).toBe(false)
    await wrapper.findAll('button').find(button => button.text() === 'purchase_cloud.onedrive_finish')!.trigger('click')
    await flushPromises()
    await wrapper.findAll('select')[1]!.setValue('site')
    await flushPromises()
    await wrapper.findAll('select')[2]!.setValue('work-library')
    await wrapper.findAll('button').find(button => button.text() === 'purchase_cloud.microsoft.choose_input')!.trigger('click')
    await flushPromises()
    expect(api.microsoft).toHaveBeenLastCalledWith({ command: 'work_choose_library', session: 'work-session', library: 'work-library' })
    expect(wrapper.findComponent(MicrosoftFolderPicker).exists()).toBe(true)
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
    expect(dialog().get('[aria-current="location"]').text()).toBe('Import')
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

  it('ukáže uložené připojení před formulářem u všech služeb', async () => {
    for (const provider of ['google', 'sharepoint', 'onedrive'] as const) {
      const wrapper = await mountSettings({ ...settings, config: { ...settings.config!, provider } })
      const button = (key: string) => wrapper.findAll('button').find(item => item.text() === key)
      expect(wrapper.text()).toContain('purchase_cloud.connection_verified')
      expect(wrapper.text()).toContain('purchase_cloud.enabled')
      expect(wrapper.find('fieldset').exists()).toBe(false)
      expect(button('purchase_cloud.onedrive_connect')).toBeUndefined()
      expect(button('purchase_cloud.onedrive_reconnect')).toBeUndefined()

      await button('purchase_cloud.edit_connection')!.trigger('click')
      expect(wrapper.find('fieldset').exists()).toBe(true)
      expect(Boolean(button('purchase_cloud.onedrive_reconnect'))).toBe(provider === 'onedrive')
      await button('common.cancel')!.trigger('click')
      expect(wrapper.find('fieldset').exists()).toBe(false)
      wrapper.unmount()
    }
  })

  it('oddělí spravovaný Microsoft od vlastní aplikace a při přepnutí odemkne ověření uloženého Googlu', async () => {
    const managed: PurchaseCloudSettings = { ...settings, revision: 'microsoft-version',
      config: { ...settings.config!, provider: 'onedrive', microsoft_managed: true } }
    const google: PurchaseCloudSettings = {
      ...settings, verified_at: null, enabled: false,
      config: { ...settings.config!, import_since: '' },
    }
    const wrapper = await mountSettings(managed, { google })
    const select = wrapper.get('select')
    const button = (key: string) => wrapper.findAll('button').find(item => item.text() === key)
    const label = (provider: string) => select.get(`option[value="${provider}"]`).text()
    expect(select.element.value).toBe('microsoft')
    expect(label('microsoft')).toContain('purchase_cloud.provider_active')
    expect(label('onedrive')).not.toContain('purchase_cloud.provider_active')

    await select.setValue('onedrive')
    expect(button('purchase_cloud.pause')).toBeUndefined()
    expect(button('purchase_cloud.verify')).toBeUndefined()
    await button('purchase_cloud.microsoft.open_managed')!.trigger('click')
    expect(wrapper.getComponent(ManagedMicrosoftCloudSettings).props('initialAccount')).toBe('personal')

    await select.setValue('google')
    expect(button('purchase_cloud.verify')!.attributes('disabled')).toBeUndefined()
    api.verify.mockResolvedValueOnce({ ...google, verified_at: settings.verified_at })
    await button('purchase_cloud.verify')!.trigger('click')
    await flushPromises()
    expect(api.verify).toHaveBeenCalledExactlyOnceWith('version')
    expect(label('microsoft')).toContain('purchase_cloud.provider_active')
    expect(label('onedrive')).not.toContain('purchase_cloud.provider_active')
  })

  it('u spravovaného osobního OneDrivu nabízí nové přihlášení až při úpravě připojení', async () => {
    api.microsoftOptions.mockResolvedValueOnce({ personal: true, business: null })
    const connected = { ...settings, config: { ...settings.config!, provider: 'onedrive' as const, microsoft_managed: true } }
    const wrapper = shallowMount(ManagedMicrosoftCloudSettings, {
      props: { connections: { google: empty, onedrive: connected, sharepoint: empty } },
      global: { stubs: { CloudConnectionOverview: false } },
    })
    const button = (key: string) => wrapper.findAll('button').find(b => b.text() === key)
    await flushPromises()
    expect(wrapper.text()).toContain('purchase_cloud.connection_verified')
    expect(button('purchase_cloud.pause')).toBeDefined()
    expect(button('purchase_cloud.onedrive_connect')).toBeUndefined()
    expect(button('purchase_cloud.onedrive_reconnect')).toBeUndefined()
    await button('purchase_cloud.edit_connection')!.trigger('click')
    expect(button('purchase_cloud.onedrive_connect')).toBeUndefined()
    expect(button('purchase_cloud.onedrive_reconnect')).toBeDefined()
    await button('common.cancel')!.trigger('click')
    expect(button('purchase_cloud.onedrive_reconnect')).toBeUndefined()
    expect(api.microsoft).not.toHaveBeenCalled()

    const verified = { ...connected, folder_name: 'Import', archive_name: 'Importováno' }
    api.verify.mockResolvedValueOnce(verified)
    await button('purchase_cloud.verify')!.trigger('click')
    await flushPromises()
    expect(api.verify).toHaveBeenCalledExactlyOnceWith('version')
    expect(wrapper.emitted('changed')).toEqual([['onedrive', verified]])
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
    expect(reopened.text()).toContain('purchase_cloud.connection_verified')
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
      folder_name: 'Microsoft vstup',
      config: { ...settings.config!, provider: 'sharepoint', folder: 'microsoft-input' } }
    const wrapper = await mountSettings(settings, { sharepoint })
    const provider = wrapper.get('select')
    const button = (key: string) => wrapper.findAll('button').find(item => item.text() === key)!
    expect(provider.text()).toContain('purchase_cloud.google (purchase_cloud.provider_active)')
    expect(provider.text()).toContain('purchase_cloud.sharepoint (purchase_cloud.provider_active)')

    await provider.setValue('sharepoint')
    expect(wrapper.get('dd').text()).toBe('Microsoft vstup')
    expect(wrapper.text()).not.toContain('microsoft-input')
    api.setEnabled.mockResolvedValueOnce({ ...sharepoint, enabled: false, paused: true })
    await button('purchase_cloud.pause').trigger('click')
    await flushPromises()
    expect(api.setEnabled).toHaveBeenCalledExactlyOnceWith('microsoft-version', false)

    await provider.setValue('google')
    expect(wrapper.text()).toContain('purchase_cloud.enabled')
    expect(wrapper.get('dd').text()).toBe('Vstupní doklady')
    await provider.setValue('sharepoint')
    expect(wrapper.text()).toContain('purchase_cloud.paused')

    api.remove.mockResolvedValueOnce(empty)
    await button('purchase_cloud.delete').trigger('click')
    wrapper.getComponent(ConfirmDialog).vm.$emit('confirm')
    await flushPromises()
    expect(api.remove).toHaveBeenCalledExactlyOnceWith('microsoft-version')
    await provider.setValue('google')
    expect(wrapper.text()).toContain('purchase_cloud.enabled')
    await button('purchase_cloud.edit_connection').trigger('click')
    expect(wrapper.text()).toContain('purchase_cloud.credentials_saved')
  })
})
