import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia } from 'pinia'

const m = vi.hoisted(() => ({
  mobileKeyProfile: vi.fn(),
  saveMobileKeyProfile: vi.fn(),
  deleteMobileKeyProfile: vi.fn(),
  choices: vi.fn(),
  remember: vi.fn(),
  forget: vi.fn(),
  success: vi.fn(),
}))

vi.mock('@/api/dataBox', () => ({ dataBoxApi: m }))
vi.mock('@/api/isdsAccess', () => ({ isdsAccessApi: m }))
vi.mock('@/api/errors', () => ({ apiErrorMessage: (_error: unknown, fallback: string) => fallback }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.success, error: vi.fn() }) }))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({
    t: (key: string, params?: Record<string, unknown>) => params ? `${key}|${JSON.stringify(params)}` : key,
  }),
}))

import IsdsAccessSetup from '../IsdsAccessSetup.vue'

const personal = { id: 7, label: 'Osobní přístup', box_id: 'abc1234', method: 'password', scope: 'personal' }

async function mountSetup(environment: 'production' | 'test' = 'test') {
  const wrapper = mount(IsdsAccessSetup, { props: { environment }, global: { plugins: [createPinia()] } })
  await flushPromises()
  return wrapper
}

async function fill(wrapper: Awaited<ReturnType<typeof mountSetup>>, username: string, secret: string) {
  await wrapper.get('[data-test="isds-access-setup-username"]').setValue(username)
  await wrapper.get('[data-test="isds-access-setup-secret"]').setValue(secret)
  await wrapper.get('form').trigger('submit')
  await flushPromises()
}

describe('IsdsAccessSetup', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    m.mobileKeyProfile.mockResolvedValue({ saved: false, username: null, environment: 'test' })
    m.choices.mockResolvedValue([])
    vi.spyOn(window, 'confirm').mockReturnValue(true)
  })

  it('uloží jméno a heslo do zvoleného prostředí, ukáže schránku a heslo z pole smaže', async () => {
    m.remember.mockResolvedValue(personal)
    const wrapper = await mountSetup()
    await wrapper.findAll('[role="tab"]')[1]!.trigger('click')
    await fill(wrapper, ' jmeno ', 'heslo')

    expect(m.remember).toHaveBeenCalledWith('test', 'send', 'jmeno', 'heslo')
    expect(wrapper.get('[data-test="isds-access-setup-saved"]').text()).toContain('abc1234')
    expect((wrapper.get('[data-test="isds-access-setup-secret"]').element as HTMLInputElement).value).toBe('')
  })

  it('uloží Mobilní klíč a předá profil stránce', async () => {
    const profile = { saved: true, username: 'jmeno', environment: 'test' }
    m.saveMobileKeyProfile.mockResolvedValue(profile)
    const wrapper = await mountSetup()
    await fill(wrapper, 'jmeno', 'kod')

    expect(m.saveMobileKeyProfile).toHaveBeenCalledWith('test', 'jmeno', 'kod')
    expect(wrapper.emitted('mobileProfile')).toEqual([[profile]])
  })

  it('odmítnuté přihlášení nechá vyplněné a nehlásí uložení', async () => {
    m.remember.mockRejectedValue(new Error('odmítnuto'))
    const wrapper = await mountSetup()
    await wrapper.findAll('[role="tab"]')[1]!.trigger('click')
    await fill(wrapper, 'jmeno', 'spatne')

    expect(wrapper.get('[data-test="isds-access-setup-error"]').text()).toBe('databox.accessSetup.saveFailed')
    expect((wrapper.get('[data-test="isds-access-setup-username"]').element as HTMLInputElement).value).toBe('jmeno')
    expect(m.success).not.toHaveBeenCalled()
  })

  it('zapomene osobní přístup, sdílený odebrat nenabídne', async () => {
    m.choices.mockResolvedValue([personal, { ...personal, id: 8, scope: 'shared' }])
    m.forget.mockResolvedValue(undefined)
    const wrapper = await mountSetup()
    const buttons = wrapper.findAll('[data-test="isds-access-setup-forget"]')
    expect(buttons).toHaveLength(1)
    await buttons[0]!.trigger('click')
    await flushPromises()
    expect(m.forget).toHaveBeenCalledWith(7)
    expect(wrapper.findAll('[data-test="isds-access-setup-forget"]')).toHaveLength(0)
  })

  it('po změně prostředí nepřenese rozepsané údaje', async () => {
    const wrapper = await mountSetup()
    await wrapper.get('[data-test="isds-access-setup-username"]').setValue('jmeno')
    await wrapper.get('[data-test="isds-access-setup-secret"]').setValue('tajne')
    await wrapper.setProps({ environment: 'production' })
    await flushPromises()
    expect((wrapper.get('[data-test="isds-access-setup-username"]').element as HTMLInputElement).value).toBe('')
    expect((wrapper.get('[data-test="isds-access-setup-secret"]').element as HTMLInputElement).value).toBe('')
    expect(m.choices).toHaveBeenLastCalledWith('production', 'send')
  })
})
