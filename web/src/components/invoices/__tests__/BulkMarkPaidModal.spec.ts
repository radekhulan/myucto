import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import cs from '@/i18n/cs.json'
import { appIsoDate } from '@/utils/date'
import BulkMarkPaidModal from '../BulkMarkPaidModal.vue'

const eet = vi.hoisted(() => ({ capabilities: null as Record<string, unknown> | null, loaded: true, failed: false }))
vi.mock('@/composables/useEetCapabilities', () => ({
  useEetCapabilities: () => ({ capabilities: ref(eet.capabilities), loaded: ref(eet.loaded), loadFailed: ref(eet.failed), reload: vi.fn() }),
}))

const invoices = [
  { id: 1, varsymbol: '2601001', payment_method: 'bank_transfer' },
  { id: 2, varsymbol: '2601002', payment_method: 'card_online' },
  { id: 3, varsymbol: '2601003', payment_method: 'cash_on_delivery' },
  { id: 4, varsymbol: '2601004', payment_method: 'cash' },
  { id: 5, varsymbol: '2601005', payment_method: 'card' },
] as const

async function open(props: Record<string, unknown> = {}) {
  const wrapper = mount(BulkMarkPaidModal, {
    props: { invoices: [...invoices], thanksEnabled: false, ...props },
    global: {
      plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs } })],
      stubs: { WorkspaceTeleport: { template: '<div><slot /></div>' }, Teleport: true },
    },
  })
  await flushPromises()
  return wrapper
}
const submit = '[data-action="confirm"]'
const setDate = (wrapper: Awaited<ReturnType<typeof open>>, value: string) =>
  wrapper.findComponent({ name: 'DateInput' }).vm.$emit('update:modelValue', value)

describe('BulkMarkPaidModal', () => {
  beforeEach(() => {
    eet.capabilities = null
    eet.loaded = true
    eet.failed = false
  })

  it('bez evidence tržeb označí všechny vybrané k dnešnímu dni a okolnosti neposílá', async () => {
    const wrapper = await open()
    expect(wrapper.find('[data-test="bulk-mark-paid-eet"]').exists()).toBe(false)
    await wrapper.get(submit).trigger('click')
    expect(wrapper.emitted('confirm')).toEqual([[{
      paidAt: appIsoDate(), sendThanks: false, payments: invoices.map(({ id }) => ({ id })),
    }]])
    wrapper.unmount()
  })

  it('předá zvolené datum a bez data potvrdit nejde', async () => {
    const wrapper = await open()
    setDate(wrapper, '')
    await flushPromises()
    expect(wrapper.get(submit).attributes('disabled')).toBeDefined()
    for (const date of ['2021-02-29', '2999-12-31']) {
      setDate(wrapper, date)
      await flushPromises()
      expect(wrapper.get(submit).attributes('disabled')).toBeDefined()
    }
    setDate(wrapper, '2020-12-22')
    await flushPromises()
    await wrapper.get(submit).trigger('click')
    expect(wrapper.emitted('confirm')![0]).toEqual([expect.objectContaining({ paidAt: '2020-12-22' })])
    wrapper.unmount()
  })

  it('neodešle původní datum, pokud uživatel napíše neplatný den', async () => {
    const wrapper = await open()
    await wrapper.get('#bulk-mark-paid-date').setValue('31. 2. 2025')
    await wrapper.get(submit).trigger('click')
    expect(wrapper.emitted('confirm')).toBeUndefined()
    wrapper.unmount()
  })

  it('s evidencí tržeb potvrdí platby na dálku a hotovost s kartou vynechá i s číslem faktury', async () => {
    eet.capabilities = { enabled: true, regime: 'standard', active_from: null }
    const wrapper = await open()
    expect(wrapper.get('[data-test="bulk-mark-paid-eet"]').text()).toContain('na dálku')
    const skipped = wrapper.get('[data-test="bulk-mark-paid-skipped"]').text()
    expect(skipped).toContain('2601004')
    expect(skipped).toContain('2601005')
    expect(skipped).not.toContain('2601001')
    expect(wrapper.get(submit).text()).toContain('(3)')
    expect(wrapper.get(submit).attributes('disabled')).toBeDefined()
    await wrapper.get('[data-test="bulk-mark-paid-eet"] input').setValue(true)
    await wrapper.get(submit).trigger('click')
    expect(wrapper.emitted('confirm')![0]).toEqual([expect.objectContaining({ payments: [
      { id: 1, eet: { channel: 'bank_transfer', contact_context: 'remote' } },
      { id: 2, eet: { channel: 'card_online', contact_context: 'remote' } },
      { id: 3, eet: { channel: 'cash_on_delivery', contact_context: 'remote' } },
    ] })])
    wrapper.unmount()
  })

  it('při chybě načtení nebo neznámém režimu EET nic nepotvrdí', async () => {
    for (const capabilities of [null, { enabled: true, regime: 'unknown' }, { enabled: true, regime: 'standard', active_from: 'bad-date' }]) {
      eet.failed = !capabilities
      eet.capabilities = capabilities
      const wrapper = await open()
      expect(wrapper.get(submit).attributes('disabled')).toBeDefined()
      expect(wrapper.find('[data-test="bulk-mark-paid-retry"]').exists()).toBe(true)
      wrapper.unmount()
    }
  })

  it('samotnou hotovost s evidencí tržeb potvrdit nejde', async () => {
    eet.capabilities = { enabled: true, regime: 'standard', active_from: null }
    const wrapper = await open({ invoices: [invoices[3]] })
    expect(wrapper.get(submit).attributes('disabled')).toBeDefined()
    wrapper.unmount()
  })

  it('dokud neví, jestli firma eviduje tržby, potvrdit nejde', async () => {
    eet.loaded = false
    const wrapper = await open()
    expect(wrapper.get(submit).attributes('disabled')).toBeDefined()
    wrapper.unmount()
  })

  it('poděkování nabídne jen firmě, která ho používá, a nikdy ho nepředvybere', async () => {
    const without = await open()
    expect(without.find('input[type="checkbox"]').exists()).toBe(false)
    without.unmount()
    const wrapper = await open({ thanksEnabled: true })
    expect(wrapper.get<HTMLInputElement>('input[type="checkbox"]').element.checked).toBe(false)
    await wrapper.get('input[type="checkbox"]').setValue(true)
    await wrapper.get(submit).trigger('click')
    expect(wrapper.emitted('confirm')![0]).toEqual([expect.objectContaining({ sendThanks: true })])
    wrapper.unmount()
  })
})
