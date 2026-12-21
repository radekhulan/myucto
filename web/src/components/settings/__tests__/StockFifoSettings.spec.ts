import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { StockFifoSetting } from '@/api/settings'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import StockFifoSettings from '../StockFifoSettings.vue'

const mocks = vi.hoisted(() => ({ activate: vi.fn(), blockDemoMutation: vi.fn(), success: vi.fn() }))
vi.mock('@/api/settings', () => ({ settingsApi: { activateStockFifo: mocks.activate } }))
vi.mock('@/composables/useDemoMode', () => ({ useDemoMode: () => ({ blockDemoMutation: mocks.blockDemoMutation }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: mocks.success }) }))
vi.mock('@/composables/useFormat', () => ({ formatDate: (date: string) => date }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key, locale: { value: 'cs' } }) }))
vi.mock('@/utils/date', async (importOriginal) => ({
  ...await importOriginal<typeof import('@/utils/date')>(),
  appIsoDate: () => '2026-12-13',
}))

function render(props: Partial<InstanceType<typeof StockFifoSettings>['$props']> = {}) {
  return mount(StockFifoSettings, {
    props: { supplierId: 42, effectiveFrom: null, savedOpeningBasis: null, canActivate: true, stockSaved: true, ...props },
    global: { stubs: { ConfirmDialog: true } },
  })
}

beforeEach(() => {
  vi.resetAllMocks()
  mocks.blockDemoMutation.mockReturnValue(false)
})

describe('StockFifoSettings', () => {
  it('shows the inactive status with and without activation rights until a start date is saved', async () => {
    const wrapper = render()
    const status = '[data-test="stock-fifo-inactive"]'
    expect(wrapper.get(status).text()).toBe('stock.settings.fifo.inactive')
    expect(wrapper.find('form').exists()).toBe(true)
    await wrapper.setProps({ canActivate: false })
    expect(wrapper.get(status).text()).toBe('stock.settings.fifo.inactive')
    expect(wrapper.find('form').exists()).toBe(false)
    await wrapper.setProps({ effectiveFrom: '2027-07-01' })
    expect(wrapper.find(status).exists()).toBe(false)
    await wrapper.setProps({ effectiveFrom: '2026-07-01' })
    expect(wrapper.find(status).exists()).toBe(false)
  })

  it('explains a past date under the field', async () => {
    const wrapper = render()
    expect(wrapper.find('[data-test="stock-fifo-date-error"]').exists()).toBe(false)
    await wrapper.get('[data-test="stock-fifo-date"]').setValue('12. 12. 2026')
    const error = wrapper.get('[data-test="stock-fifo-date-error"]')
    expect(error.text()).toBe('stock.settings.fifo.errors.fifo_invalid_date')
    expect(wrapper.get('[data-test="stock-fifo-date"]').attributes('aria-describedby')).toBe(error.attributes('id'))
  })

  it('uses the standard styled and labelled date and select fields', () => {
    const wrapper = render()
    const date = wrapper.get('[data-test="stock-fifo-date"]')
    const select = wrapper.get('[data-test="stock-fifo-opening-basis"]')
    expect(date.classes()).toContain('form-input')
    expect(select.classes()).toContain('form-select')
    expect(wrapper.get(`label[for="${date.attributes('id')}"]`).text()).toBe('stock.settings.fifo.date')
    expect(wrapper.get(`label[for="${select.attributes('id')}"]`).text()).toBe('stock.settings.fifo.opening_label')
    expect((select.element as HTMLSelectElement).value).toBe('book')
    expect(wrapper.findComponent(ConfirmDialog).exists()).toBe(false)
  })

  it('confirms the selected date and opening basis before the only write', async () => {
    const result: StockFifoSetting = { stock_fifo_from: '2027-01-01', stock_fifo_opening_basis: 'history' }
    mocks.activate.mockResolvedValue(result)
    const wrapper = render()
    await wrapper.get('[data-test="stock-fifo-date"]').setValue('1. 1. 2027')
    await wrapper.get('[data-test="stock-fifo-opening-basis"]').setValue('history')
    await wrapper.get('form').trigger('submit')
    expect(mocks.activate).not.toHaveBeenCalled()
    wrapper.getComponent(ConfirmDialog).vm.$emit('cancel')
    await wrapper.vm.$nextTick()
    expect(mocks.activate).not.toHaveBeenCalled()
    await wrapper.get('form').trigger('submit')
    wrapper.getComponent(ConfirmDialog).vm.$emit('confirm')
    await flushPromises()
    expect(mocks.activate).toHaveBeenCalledExactlyOnceWith(42, '2027-01-01', 'history')
    expect(wrapper.emitted('activated')).toEqual([[result]])
    expect(mocks.success).toHaveBeenCalledOnce()
  })

  it('blocks invalid dates, requires saved stock, and shows planned and active status', async () => {
    const wrapper = render({ stockSaved: false })
    expect(wrapper.text()).toContain('stock.settings.fifo.save_stock_first')
    expect(wrapper.find('form').exists()).toBe(false)
    await wrapper.setProps({ stockSaved: true })
    await wrapper.get('[data-test="stock-fifo-date"]').setValue('12. 12. 2026')
    expect(wrapper.get('[data-test="stock-fifo-enable"]').attributes('disabled')).toBeDefined()
    await wrapper.setProps({ effectiveFrom: '2027-01-01', savedOpeningBasis: 'history' })
    expect(wrapper.get('[data-test="stock-fifo-active"]').text()).toBe('stock.settings.fifo.planned')
    expect(wrapper.get('[data-test="stock-fifo-saved-basis"]').text()).toBe('stock.settings.fifo.opening_options.history')
    expect(wrapper.find('form').exists()).toBe(false)
    await wrapper.setProps({ effectiveFrom: '2026-12-13' })
    expect(wrapper.get('[data-test="stock-fifo-active"]').text()).toBe('stock.settings.fifo.active')
    expect(mocks.activate).not.toHaveBeenCalled()
  })

  it('shows the specific date conflict and permits retrying with a new date', async () => {
    mocks.activate.mockRejectedValue({ response: { data: { error: { code: 'fifo_existing_movements' } } } })
    const wrapper = render()
    await wrapper.get('form').trigger('submit')
    wrapper.getComponent(ConfirmDialog).vm.$emit('confirm')
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toBe('stock.settings.fifo.errors.fifo_existing_movements')
    expect(wrapper.get('[data-test="stock-fifo-enable"]').attributes('disabled')).toBeUndefined()
    expect(wrapper.emitted('activated')).toBeUndefined()
    expect(mocks.success).not.toHaveBeenCalled()
  })

  it('drops the pending confirmation after changing company', async () => {
    const wrapper = render()
    await wrapper.get('form').trigger('submit')
    await wrapper.setProps({ supplierId: 18 })
    expect(wrapper.findComponent(ConfirmDialog).exists()).toBe(false)
    expect(mocks.activate).not.toHaveBeenCalled()
  })
})
