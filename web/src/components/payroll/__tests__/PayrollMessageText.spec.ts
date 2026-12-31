import { mount, RouterLinkStub } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import PayrollMessageText from '../PayrollMessageText.vue'

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

const render = (message: string) => mount(PayrollMessageText, {
  props: { message },
  global: { stubs: { RouterLink: RouterLinkStub } },
})

describe('PayrollMessageText', () => {
  it('adresu karty osoby ukáže jako odkaz, ne jako text', () => {
    const view = render('Opište číslo na kartu osoby (/payroll/people?person=12), oddíl Identifikátory.')
    expect(view.findComponent(RouterLinkStub).props('to')).toBe('/payroll/people?person=12')
    expect(view.text()).not.toContain('/payroll/people')
    expect(view.text()).toContain('oddíl Identifikátory.')
  })

  it('hlášku bez adresy nechá beze změny', () => {
    const view = render('Podání se nepodařilo připravit.')
    expect(view.text()).toBe('Podání se nepodařilo připravit.')
    expect(view.findComponent(RouterLinkStub).exists()).toBe(false)
  })
})
