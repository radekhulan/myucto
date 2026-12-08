import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const profile = {
  id: 7, supplier_id: 1, name: 'Profil', code: 'profil', from_email: 'from@example.test', from_name: null,
  reply_to_email: null, reply_to_name: null, reply_to_enabled: false, signing_profile_id: null,
  dkim_domain: null, dkim_selector: null, dkim_enabled: false, transport_type: 'smtp',
  smtp_host: 'smtp.example.test', smtp_port: 587, smtp_encryption: 'tls', smtp_auth_enabled: true,
  smtp_auth_type: 'LOGIN', smtp_username: 'user', has_smtp_password: true, smtp_verify_peer: true,
  smtp_verify_peer_name: true, smtp_allow_self_signed: false, smtp_timeout: 30, smtp_keepalive: false,
  sendmail_command: null, imap_sent_enabled: true, imap_host: 'imap.example.test', imap_port: 993,
  imap_encryption: 'ssl', imap_validate_cert: true, imap_username: 'user', has_imap_password: true,
  imap_auth_mode: 'password', imap_oauth_tenant_id: null, imap_oauth_client_id: null,
  has_imap_oauth_client_secret: false, imap_folder: 'Sent', imap_create_folder: false, imap_mark_seen: true,
  imap_timeout: 30, imap_on_failure: 'log_only', is_default: false, is_active: true,
}

function secretRequired(field: string, message: string) {
  return { response: { data: { error: { code: 'secret_required', field, message } } } }
}

const m = vi.hoisted(() => ({
  listEmailProfiles: vi.fn(),
  listSigningProfiles: vi.fn().mockResolvedValue([]),
  updateEmailProfile: vi.fn(),
  testEmailProfileImapSettings: vi.fn(),
  success: vi.fn(),
  error: vi.fn(),
  info: vi.fn(),
}))
vi.mock('@/api/settings', () => ({ settingsApi: m }))
vi.mock('@/composables/useToast', () => ({ useToast: () => m }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ isManagedInstallation: false, canWrite: () => true, canRead: () => true }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
import EmailProfiles from '../EmailProfiles.vue'

async function editStoredProfile() {
  const wrapper = mount(EmailProfiles, { attachTo: document.body })
  await flushPromises()
  await wrapper.findAll('button').find(b => b.text() === 'common.edit')!.trigger('click')
  return wrapper
}

describe('stored password cannot follow a changed target', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.listEmailProfiles.mockResolvedValue([profile])
  })

  it('shows the SMTP error at the password field and requires it until retyped', async () => {
    m.updateEmailProfile.mockRejectedValueOnce(secretRequired('smtp_password', 'Vyplňte znovu SMTP heslo.'))
    const wrapper = await editStoredProfile()
    await wrapper.findAll('button').find(b => b.text() === 'common.save')!.trigger('click')
    await flushPromises()

    expect(m.updateEmailProfile).toHaveBeenCalledTimes(1)
    const alert = wrapper.get('[data-testid="smtp-secret-required"]')
    expect(alert.text()).toBe('Vyplňte znovu SMTP heslo.')
    const input = wrapper.get('input[autocomplete="new-password"][placeholder="settings.email_profile_secret_retype"]')
    expect((input.element as HTMLInputElement).required).toBe(true)
    expect(document.activeElement).toBe(input.element)

    await input.setValue('new-secret')
    expect(wrapper.find('[data-testid="smtp-secret-required"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows the IMAP error from the connection test at the IMAP password field', async () => {
    m.testEmailProfileImapSettings.mockRejectedValueOnce(secretRequired('imap_password', 'Vyplňte znovu heslo IMAP.'))
    const wrapper = await editStoredProfile()
    await wrapper.findAll('button').find(b => b.text().includes('settings.email_profile_imap_test'))!.trigger('click')
    await flushPromises()

    expect(m.testEmailProfileImapSettings).toHaveBeenCalledTimes(1)
    expect(wrapper.get('[data-testid="imap-secret-required"]').text()).toBe('Vyplňte znovu heslo IMAP.')
    expect(wrapper.find('[data-testid="smtp-secret-required"]').exists()).toBe(false)
    wrapper.unmount()
  })
})
