import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import CompanyMessages from '../CompanyMessages.vue'
import DateInput from '@/components/ui/DateInput.vue'

const m = vi.hoisted(() => ({
  query: {} as Record<string, string>,
  isClient: false,
  get: vi.fn(),
  post: vi.fn(),
  push: vi.fn(),
  replace: vi.fn(),
}))

vi.mock('@/api/client', () => ({ api: { get: m.get, post: m.post } }))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ isClientRole: m.isClient, canWrite: () => true, canRead: () => true }),
}))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 1 }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn() }) }))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key }),
}))
vi.mock('vue-router', async importOriginal => ({
  ...await importOriginal<typeof import('vue-router')>(),
  useRoute: () => ({ query: m.query }),
  useRouter: () => ({ push: m.push, replace: m.replace }),
}))

const mountMessages = () => shallowMount(CompanyMessages, {
  global: {
    stubs: {
      RouterLink: true,
      ActionBar: {
        props: ['actions'],
        template: `<div><button v-for="action in actions.filter(a => a.show)" :key="action.key"
          type="button" :data-action="action.key" @click="action.run()">{{ action.label }}</button></div>`,
      },
    },
  },
})

describe('Dokumenty → Zprávy', () => {
  beforeEach(() => {
    m.query = {}
    m.isClient = false
    m.get.mockReset().mockResolvedValue({ data: { items: [], next_before: null } })
    m.post.mockReset().mockResolvedValue({ data: { topic_id: 91 } })
    m.push.mockReset().mockResolvedValue(undefined)
    m.replace.mockReset().mockResolvedValue(undefined)
  })

  it('při příchodu na základní adresu otevře nejnovější neuzavřené téma', async () => {
    m.get.mockImplementation(async (path: string) => path === '/document-messages/latest-open'
      ? { data: { topic_id: 73 } }
      : { data: { items: [], next_before: null } })
    const wrapper = mountMessages()
    await flushPromises()
    expect(m.replace).toHaveBeenCalledOnce()
    expect(m.replace).toHaveBeenCalledWith({ path: '/documents/messages', query: { topic: 73 } })
    wrapper.unmount()
  })

  it.each([{ topic: '91' }, { list: '1' }, { unread: '1' }, { context_type: 'sales_invoice', context_id: '91' }])(
    'zachová výslovný odkaz %j', async query => {
      m.query = query as Record<string, string>
      const wrapper = mountMessages()
      await flushPromises()
      expect(m.get).not.toHaveBeenCalledWith('/document-messages/latest-open')
      expect(m.replace).not.toHaveBeenCalled()
      wrapper.unmount()
    },
  )

  it('po pomalé odpovědi nepřeruší rozpracované nové téma', async () => {
    let finishLatest: (result: { data: { topic_id: number } }) => void = () => undefined
    m.get.mockImplementation((path: string) => path === '/document-messages/latest-open'
      ? new Promise(resolve => { finishLatest = resolve })
      : Promise.resolve({ data: { items: [], next_before: null } }))
    const wrapper = mountMessages()
    await wrapper.get('[data-action="create"]').trigger('click')
    finishLatest({ data: { topic_id: 73 } })
    await flushPromises()
    expect(m.replace).not.toHaveBeenCalled()
    expect(wrapper.find('textarea').exists()).toBe(true)
    wrapper.unmount()
  })

  it('při založení tématu uloží termín a výslovné vypnutí e-mailu', async () => {
    const wrapper = mountMessages()
    await wrapper.get('[data-action="create"]').trigger('click')
    const toggle = wrapper.get<HTMLInputElement>('[data-test="company-message-create-email"]')
    expect(toggle.element.checked).toBe(true)
    await toggle.setValue(false)
    expect(wrapper.getComponent(DateInput).props('modelValue')).toBe('')
    wrapper.getComponent(DateInput).vm.$emit('update:modelValue', '2027-01-31')
    await wrapper.get('form input[type="text"]').setValue('První téma')
    await wrapper.get('textarea').setValue('Text zprávy')
    await wrapper.get('form:not([role="search"])').trigger('submit')
    await flushPromises()
    expect(m.post).toHaveBeenCalledWith('/document-messages', {
      title: 'První téma', body: 'Text zprávy', notify_by_email: '0', due_on: '2027-01-31',
    })
  })

  it('klientovi při vytvoření tématu volbu nenabídne ani ji neodešle', async () => {
    m.isClient = true
    const wrapper = mountMessages()
    await wrapper.get('[data-action="create"]').trigger('click')
    expect(wrapper.find('[data-test="company-message-create-email"]').exists()).toBe(false)
    expect(wrapper.findComponent(DateInput).exists()).toBe(false)
    await wrapper.get('form input[type="text"]').setValue('Klientské téma')
    await wrapper.get('textarea').setValue('Text zprávy')
    await wrapper.get('form:not([role="search"])').trigger('submit')
    await flushPromises()
    expect(m.post).toHaveBeenCalledWith('/document-messages', { title: 'Klientské téma', body: 'Text zprávy' })
  })

  it('načte vypnuté upozornění tématu a novou volbu uloží s verzí', async () => {
    m.query = { topic: '91' }
    m.get.mockImplementation(async (path: string) => path === '/document-messages/91'
      ? { data: {
          id: 91, title: 'Téma', is_archived: false, workflow_status: 'open', workflow_version: 12,
          due_on: '2026-01-31', is_overdue: true, notify_by_email: false, messages: [], next_before: null,
        } }
      : { data: { items: [], next_before: null } })
    const wrapper = mountMessages()
    await flushPromises()
    expect(wrapper.text()).toContain('company_messages.show_overdue_on')
    await wrapper.get('[data-action="workflow"]').trigger('click')
    const toggle = wrapper.get<HTMLInputElement>('[data-test="company-message-workflow-email"]')
    expect(toggle.element.checked).toBe(false)
    await toggle.setValue(true)
    expect(wrapper.getComponent(DateInput).props('modelValue')).toBe('2026-01-31')
    wrapper.getComponent(DateInput).vm.$emit('update:modelValue', '')
    await wrapper.get('form:not([role="search"])').trigger('submit')
    await flushPromises()
    expect(m.post).toHaveBeenCalledWith('/document-messages/91/workflow', { workflow_version: 12, notify_by_email: true, due_on: null })
  })
})
