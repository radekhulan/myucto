import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import cs from '@/i18n/cs.json'
import ImapOAuthFields from '../ImapOAuthFields.vue'

describe('ImapOAuthFields', () => {
  it('nabídne stažení skriptu přes aplikaci a odkáže na ruční postup', () => {
    const i18n = createI18n({ legacy: false, locale: 'cs', messages: { cs } })
    const wrapper = mount(ImapOAuthFields, { global: { plugins: [i18n] } })
    const help = wrapper.get('[data-test="imap-oauth-help"]')
    expect(help.text()).toContain('Microsoft Entra')
    expect(help.get('a[href="/api/public/microsoft365-imap-setup"]').text()).toContain('.ps1')
    expect(help.find('a[href="/manual?ch=96_Nastaveni#9671-pripojeni-schranky-microsoft-365-pres-imap"]').exists()).toBe(true)
  })
})
