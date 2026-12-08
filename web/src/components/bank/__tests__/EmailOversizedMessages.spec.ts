import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { EmailOversizedMessage } from '@/api/purchaseInvoiceSubmissions'
import EmailOversizedMessages from '../EmailOversizedMessages.vue'

vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key }),
}))
vi.mock('@/api/errors', () => ({ apiErrorMessage: (e: Error) => e.message }))
vi.mock('@/composables/useFormat', () => ({ formatDateTime: (value: string) => value }))

const RouterLink = { props: ['to'], template: '<a :href="to"><slot /></a>' }

function message(overrides: Partial<EmailOversizedMessage> = {}): EmailOversizedMessage {
  return {
    id: 5, imap_account_id: 1, imap_account_name: 'Faktury', imap_uid: 7, message_size: 40 * 1024 * 1024,
    message_date: '2093-02-03 10:00:00', sender: 'dodavatel@example.test', subject: 'Faktura se skeny',
    processed_at: '2093-02-03 10:30:00', ...overrides,
  }
}

function mountList(props: Partial<InstanceType<typeof EmailOversizedMessages>['$props']> = {}) {
  return mount(EmailOversizedMessages, {
    props: { messages: [message()], limitMb: 32, dismiss: vi.fn().mockResolvedValue({ dismissed: true }), ...props },
    global: { stubs: { RouterLink } },
  })
}

describe('Příliš velké zprávy ze schránky', () => {
  it('vysvětlí ruční zpracování a ukáže údaje zprávy bez akcí, na které uživatel nemá právo', () => {
    const wrapper = mountList()
    expect(wrapper.text()).toContain('email_oversized.title {"n":1}')
    expect(wrapper.text()).toContain('email_oversized.hint {"limit":32}')
    expect(wrapper.get('[data-testid="email-oversized"]').attributes('id')).toBe('email-oversized')
    const item = wrapper.get('[data-testid="email-oversized-item"]').text()
    expect(item).toContain('Faktura se skeny')
    expect(item).toContain('dodavatel@example.test')
    expect(item).toContain('email_oversized.size {"size":"40.0"}')
    expect(item).toContain('email_oversized.mailbox {"name":"Faktury"}')
    expect(wrapper.find('[data-testid="email-oversized-dismiss"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="email-oversized-upload"]').exists()).toBe(false)
  })

  it('nabídne nahrání dokladu a skrytí, po úspěchu ohlásí skrytou zprávu', async () => {
    const dismiss = vi.fn().mockResolvedValue({ dismissed: true })
    const wrapper = mountList({ dismiss, canDismiss: true, uploadPath: '/purchase-invoices/incoming' })
    expect(wrapper.get('[data-testid="email-oversized-upload"]').attributes('href')).toBe('/purchase-invoices/incoming')
    await wrapper.get('[data-testid="email-oversized-dismiss"]').trigger('click')
    await flushPromises()
    expect(dismiss).toHaveBeenCalledWith(5)
    expect(wrapper.emitted('dismissed')).toEqual([[5]])
  })

  it('chybu skrytí vypíše a zprávu nechá v seznamu', async () => {
    const wrapper = mountList({ dismiss: vi.fn().mockRejectedValue(new Error('Nemáte oprávnění')), canDismiss: true })
    await wrapper.get('[data-testid="email-oversized-dismiss"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="email-oversized-error"]').text()).toContain('Nemáte oprávnění')
    expect(wrapper.emitted('dismissed')).toBeUndefined()
  })

  it('bez přeskočených zpráv nic nevykreslí a zprávu bez předmětu popíše', () => {
    expect(mountList({ messages: [] }).find('[data-testid="email-oversized"]').exists()).toBe(false)
    const wrapper = mountList({ messages: [message({ subject: null, message_date: null })] })
    expect(wrapper.text()).toContain('email_oversized.no_subject')
    expect(wrapper.text()).toContain('email_oversized.skipped {"date":"2093-02-03 10:30:00"}')
  })
})
