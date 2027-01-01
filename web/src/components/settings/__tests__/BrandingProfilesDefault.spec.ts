import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const m = vi.hoisted(() => ({
  listBrandingProfiles: vi.fn(),
  listEmailProfiles: vi.fn().mockResolvedValue([]),
  clearDefaultBrandingProfile: vi.fn(),
  updateBrandingProfile: vi.fn(),
  success: vi.fn(),
  error: vi.fn(),
}))
vi.mock('@/api/settings', () => ({ settingsApi: m }))
vi.mock('@/composables/useToast', () => ({ useToast: () => m }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
import BrandingProfilesSettings from '../BrandingProfilesSettings.vue'

const profile = (is_default: boolean) => ({ id: 7, name: 'Druhá značka', accent_color: '#112233', is_active: true, is_default })
const button = '[data-testid="branding-supplier-make-default"]'

async function mountSettings(clientScoped = false) {
  const wrapper = mount(BrandingProfilesSettings, {
    props: { enabled: true, clientScoped, supplier: { company_name: 'Syntetická firma', email_accent_color: '#3B2D83' } as never },
    global: { stubs: { EmptyState: true } },
  })
  await flushPromises()
  return wrapper
}

describe('návrat k výchozí identitě dodavatele', () => {
  beforeEach(() => { vi.clearAllMocks(); m.listEmailProfiles.mockResolvedValue([]) })

  it.each([false, true])('zruší výchozí profil a jde pak smazat (klientský rozsah %s)', async (clientScoped) => {
    m.listBrandingProfiles.mockResolvedValueOnce([profile(true)]).mockResolvedValue([profile(false)])
    m.clearDefaultBrandingProfile.mockResolvedValue({ default_branding_profile_id: null })
    const wrapper = await mountSettings(clientScoped)
    expect(wrapper.text()).not.toContain('common.delete')

    await wrapper.get(button).trigger('click')
    await flushPromises()

    expect(m.clearDefaultBrandingProfile).toHaveBeenCalledWith(clientScoped)
    expect(m.success).toHaveBeenCalledWith('settings.branding_profiles.supplier_default_restored')
    expect(wrapper.emitted('changed')).toHaveLength(1)
    expect(wrapper.find(button).exists()).toBe(false)
    expect(wrapper.text()).toContain('common.delete')
  })

  it('tlačítko chybí, když už je výchozí identita dodavatele', async () => {
    m.listBrandingProfiles.mockResolvedValue([profile(false)])
    expect((await mountSettings()).find(button).exists()).toBe(false)
  })

  it('při chybě ukáže důvod a výchozí profil nechá', async () => {
    m.listBrandingProfiles.mockResolvedValue([profile(true)])
    m.clearDefaultBrandingProfile.mockRejectedValue({ response: { data: { error: { message: 'Důvod' } } } })
    const wrapper = await mountSettings()
    await wrapper.get(button).trigger('click')
    await flushPromises()
    expect(m.error).toHaveBeenCalledWith('Důvod')
    expect(wrapper.get(button).attributes('disabled')).toBeUndefined()
  })
})

describe('název vedle loga v e-mailech', () => {
  it('úprava profilu odešle vypnutou volbu', async () => {
    m.listBrandingProfiles.mockResolvedValue([{ ...profile(false), email_logo_show_name: true }])
    m.updateBrandingProfile.mockResolvedValue({})
    const wrapper = await mountSettings()
    await wrapper.findAll('button').find(item => item.text() === 'common.edit')!.trigger('click')
    const toggle = wrapper.get('[data-test="branding-profile-email-show-name"]')
    expect((toggle.element as HTMLInputElement).checked).toBe(true)
    await toggle.setValue(false)
    await wrapper.findAll('button').find(item => item.text() === 'common.save')!.trigger('click')
    await flushPromises()
    expect(m.updateBrandingProfile).toHaveBeenCalledWith(7, expect.objectContaining({ email_logo_show_name: false }), false)
  })
})
