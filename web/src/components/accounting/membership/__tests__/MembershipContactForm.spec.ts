import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h } from 'vue'
import { createI18n } from 'vue-i18n'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import Form from '../MembershipContactForm.vue'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'

const api = vi.hoisted(() => ({ updateMemberContact: vi.fn() }))
vi.mock('@/api/nonprofitMembership', () => ({ membershipApi: api }))

const Actions = defineComponent({
  props: ['actions'],
  setup: p => () => h('div', (p.actions as Array<{ key: string; label: string; disabled?: boolean; run: () => void }>)
    .map(a => h('button', { 'data-action': a.key, disabled: a.disabled, onClick: a.run }, a.label))),
})

function mounted() {
  return mount(Form, { props: { supplier: 5, memberId: 4, email: null, phone: '+420 600 000 000' },
    global: { plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs, en } })], stubs: { DialogActions: Actions } } })
}

beforeEach(() => { vi.resetAllMocks() })

describe('Membership contact form', () => {
  it('neplatný e-mail neodešle, platný uloží na kontakt a prázdný telefon pošle jako null', async () => {
    api.updateMemberContact.mockResolvedValueOnce({ member_id: 4, client_id: 7, main_email: 'syn@example.test', phone: null })
    const w = mounted()
    await w.get('[data-field="contact-email"]').setValue('neplatny@')
    expect(w.get('[data-action="contact-save"]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-field="contact-email-error"]').exists()).toBe(true)
    await w.get('[data-field="contact-email"]').setValue('syn@example.test')
    await w.get('[data-field="contact-phone"]').setValue('  ')
    await w.get('[data-action="contact-save"]').trigger('click')
    await flushPromises()
    expect(api.updateMemberContact).toHaveBeenCalledWith(5, 4, { main_email: 'syn@example.test', phone: null })
    expect(w.emitted('done')?.[0]).toEqual([{ member_id: 4, client_id: 7, main_email: 'syn@example.test', phone: null }])
  })

  it('chybu validace ze serveru ukáže u pole', async () => {
    api.updateMemberContact.mockRejectedValueOnce({ response: { data: { error: { code: 'validation_failed', details: { fields: { main_email: ['Hlavní email musí být platný'] } } } } } })
    const w = mounted()
    await w.get('[data-field="contact-email"]').setValue('a@b.cz')
    await w.get('[data-action="contact-save"]').trigger('click')
    await flushPromises()
    expect(w.get('[data-field="contact-email-error"]').text()).toBe('Hlavní email musí být platný')
    expect(w.get('[data-section="contact-error"]').text()).toBe(cs.nonprofitMembership.serverErrors.validation_failed)
  })
})
