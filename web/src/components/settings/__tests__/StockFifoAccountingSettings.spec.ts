import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { StockFifoAccountingPreview } from '@/api/settings'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import StockFifoAccountingSettings from '../StockFifoAccountingSettings.vue'

const mocks = vi.hoisted(() => ({ preview: vi.fn(), activate: vi.fn(), blockDemoMutation: vi.fn(), success: vi.fn() }))
vi.mock('@/api/settings', () => ({
  settingsApi: { previewStockFifoAccounting: mocks.preview, activateStockFifoAccounting: mocks.activate },
}))
vi.mock('@/composables/useDemoMode', () => ({ useDemoMode: () => ({ blockDemoMutation: mocks.blockDemoMutation }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: mocks.success }) }))
vi.mock('@/composables/useFormat', () => ({ formatDate: String, formatMoney: String, formatNumber: String }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key, te: () => true, locale: { value: 'cs' } }) }))
vi.mock('@/utils/date', async (importOriginal) => ({
  ...await importOriginal<typeof import('@/utils/date')>(),
  appIsoDate: () => '2026-12-13',
}))

const allowed: StockFifoAccountingPreview = {
  stock_fifo_accounting_from: null,
  effective_from: '2027-07-01',
  can_activate: true,
  blockers: [],
  opening_value_czk: '250.00',
  opening_items: 3,
}

function render(props: Partial<InstanceType<typeof StockFifoAccountingSettings>['$props']> = {}) {
  return mount(StockFifoAccountingSettings, {
    props: { supplierId: 42, effectiveFrom: null, canActivate: true, stockSaved: true, fiscalYearStartMonth: 7, ...props },
    global: { stubs: { ConfirmDialog: true } },
  })
}

beforeEach(() => {
  vi.resetAllMocks()
  mocks.blockDemoMutation.mockReturnValue(false)
  mocks.preview.mockResolvedValue(allowed)
})

describe('StockFifoAccountingSettings', () => {
  it('confirmation states the locks and repeats the valuation impact', async () => {
    mocks.preview.mockResolvedValue({
      ...allowed, valuation_before_czk: '1100.00', valuation_after_czk: '1080.00',
      valuation_difference_czk: '-20.00', affected_lines: 4,
    })
    const wrapper = mount(StockFifoAccountingSettings, {
      props: { supplierId: 42, effectiveFrom: null, canActivate: true, stockSaved: true, fiscalYearStartMonth: 7 },
      global: { stubs: { ConfirmDialog: { props: ['message'], template: '<div data-test="confirm">{{ message }}<slot /></div>' } } },
    })
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    await wrapper.get('[data-test="stock-fifo-accounting-activate"]').trigger('click')
    const dialog = wrapper.get('[data-test="confirm"]')
    expect(dialog.text()).toContain('stock.settings.fifo_accounting.confirm')
    const values = dialog.get('[data-test="stock-fifo-accounting-confirm-impact"]').findAll('dd').map(node => node.text())
    expect(values).toEqual(['1100.00', '1080.00', '-20.00'])
  })

  it('explains an invalid date under the field', async () => {
    const wrapper = render()
    expect(wrapper.find('[data-test="stock-fifo-accounting-date-error"]').exists()).toBe(false)
    await wrapper.get('[data-test="stock-fifo-accounting-date"]').setValue('')
    const error = wrapper.get('[data-test="stock-fifo-accounting-date-error"]')
    expect(error.text()).toBe('stock.settings.fifo_accounting.blockers.fifo_invalid_date')
    expect(wrapper.get('[data-test="stock-fifo-accounting-date"]').attributes('aria-describedby')).toContain(error.attributes('id'))
    expect(wrapper.get('[data-test="stock-fifo-accounting-preview"]').attributes('disabled')).toBeDefined()
  })

  it('uses the standard labelled date field and proposes the first day of the next fiscal year', async () => {
    const wrapper = render()
    const date = wrapper.get('[data-test="stock-fifo-accounting-date"]')
    expect(date.classes()).toContain('form-input')
    expect(wrapper.get(`label[for="${date.attributes('id')}"]`).text()).toBe('stock.settings.fifo_accounting.date')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(mocks.preview).toHaveBeenCalledExactlyOnceWith(42, '2027-07-01')
    expect(wrapper.get('[data-test="stock-fifo-accounting-summary"]').text()).toContain('250.00')
    expect(wrapper.find('[data-test="stock-fifo-accounting-impact"]').exists()).toBe(false)
    expect(mocks.activate).not.toHaveBeenCalled()
  })

  it('asks for confirmation before setting the accounting method', async () => {
    mocks.activate.mockResolvedValue({ stock_fifo_accounting_from: allowed.effective_from })
    const wrapper = render()
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    await wrapper.get('[data-test="stock-fifo-accounting-activate"]').trigger('click')
    wrapper.getComponent(ConfirmDialog).vm.$emit('cancel')
    await wrapper.vm.$nextTick()
    expect(mocks.activate).not.toHaveBeenCalled()
    await wrapper.get('[data-test="stock-fifo-accounting-activate"]').trigger('click')
    wrapper.getComponent(ConfirmDialog).vm.$emit('confirm')
    wrapper.getComponent(ConfirmDialog).vm.$emit('confirm')
    await flushPromises()
    expect(mocks.activate).toHaveBeenCalledExactlyOnceWith(42, allowed.effective_from)
    expect(wrapper.emitted('activated')).toEqual([[{ stock_fifo_accounting_from: allowed.effective_from }]])
  })

  it('displays the blocking checks and invalidates a preview after date changes', async () => {
    mocks.preview.mockResolvedValue({ ...allowed, can_activate: false, blockers: [{ code: 'closed_periods', count: 1 }] })
    const wrapper = render()
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.get('[data-test="stock-fifo-accounting-blockers"]').text()).toContain('closed_periods')
    expect(wrapper.find('[data-test="stock-fifo-accounting-activate"]').exists()).toBe(false)
    await wrapper.get('[data-test="stock-fifo-accounting-date"]').setValue('1. 7. 2028')
    expect(wrapper.find('[data-test="stock-fifo-accounting-blockers"]').exists()).toBe(false)
    expect(mocks.activate).not.toHaveBeenCalled()
  })

  it('offers to create a missing period or to use the actual period start', async () => {
    mocks.preview.mockResolvedValue({
      ...allowed, can_activate: false,
      blockers: [{ code: 'period_start_required', count: 1, reason: 'missing', fiscal_year: 2027 }],
    })
    const wrapper = mount(StockFifoAccountingSettings, {
      props: { supplierId: 42, effectiveFrom: null, canActivate: true, stockSaved: true, fiscalYearStartMonth: 7 },
      global: { stubs: { ConfirmDialog: true, RouterLink: { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' } } },
    })
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    const blockers = wrapper.get('[data-test="stock-fifo-accounting-blockers"]')
    expect(blockers.text()).toContain('stock.settings.fifo_accounting.blockers.period_missing')
    expect(JSON.parse(blockers.get('[data-test="stock-fifo-accounting-period-link"]').attributes('data-to')!))
      .toEqual({ name: 'accounting-periods', query: { fiscal_year: '2027' } })

    mocks.preview.mockResolvedValue({
      ...allowed, can_activate: false,
      blockers: [{ code: 'period_start_required', count: 1, reason: 'not_start', fiscal_year: 2026, starts_on: '2026-07-01' }],
    })
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    await wrapper.get('[data-test="stock-fifo-accounting-use-start"]').trigger('click')
    expect(wrapper.getComponent({ name: 'DateInput' }).props('modelValue')).toBe('2026-07-01')
  })

  it('displays the measured valuation impact without presenting it as an opening balance', async () => {
    mocks.preview.mockResolvedValue({
      ...allowed, valuation_before_czk: '1100.00', valuation_after_czk: '1080.00',
      valuation_difference_czk: '-20.00', affected_lines: 4,
    })
    const wrapper = render()
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    const values = wrapper.get('[data-test="stock-fifo-accounting-impact"]').findAll('dd').map(node => node.text())
    expect(values).toEqual(['1100.00', '1080.00', '-20.00', '4'])
    expect(wrapper.get('[data-test="stock-fifo-accounting-summary"]').text()).toContain('250.00')
  })

  it('ignores a pending preview when the company changes', async () => {
    let resolvePreview!: (value: StockFifoAccountingPreview) => void
    mocks.preview.mockImplementation(() => new Promise<StockFifoAccountingPreview>((resolve) => { resolvePreview = resolve }))
    const wrapper = render()
    await wrapper.get('form').trigger('submit')
    await wrapper.setProps({ supplierId: 43 })
    resolvePreview(allowed)
    await flushPromises()
    expect(wrapper.find('[data-test="stock-fifo-accounting-summary"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="stock-fifo-accounting-activate"]').exists()).toBe(false)
  })

  it('requires a new preview if preconditions change before activation', async () => {
    mocks.activate.mockRejectedValue({
      isAxiosError: true,
      response: { data: { error: { code: 'fifo_accounting_blocked', blockers: [{ code: 'closed_periods', count: 1 }] } } },
    })
    const wrapper = render()
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    await wrapper.get('[data-test="stock-fifo-accounting-activate"]').trigger('click')
    wrapper.getComponent(ConfirmDialog).vm.$emit('confirm')
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toContain('fifo_accounting_blocked')
    expect(wrapper.get('[data-test="stock-fifo-accounting-activation-blockers"]').text()).toContain('closed_periods')
    expect(wrapper.find('[data-test="stock-fifo-accounting-activate"]').exists()).toBe(false)
    expect(wrapper.emitted('activated')).toBeUndefined()
  })

  it('shows the inactive status with and without activation rights until a start date is saved', async () => {
    const wrapper = render()
    const status = '[data-test="stock-fifo-accounting-inactive"]'
    expect(wrapper.get(status).text()).toBe('stock.settings.fifo_accounting.inactive')
    expect(wrapper.find('form').exists()).toBe(true)
    await wrapper.setProps({ canActivate: false })
    expect(wrapper.get(status).text()).toBe('stock.settings.fifo_accounting.inactive')
    expect(wrapper.find('form').exists()).toBe(false)
    await wrapper.setProps({ effectiveFrom: '2027-07-01' })
    expect(wrapper.find(status).exists()).toBe(false)
    await wrapper.setProps({ effectiveFrom: '2026-07-01' })
    expect(wrapper.find(status).exists()).toBe(false)
  })

  it('uses the recorded method even when edit rights are unavailable', async () => {
    const wrapper = render({ canActivate: false })
    expect(wrapper.find('form').exists()).toBe(false)
    await wrapper.setProps({ effectiveFrom: '2027-07-01' })
    expect(wrapper.get('[data-test="stock-fifo-accounting-active"]').text()).toContain('planned')
    await wrapper.setProps({ effectiveFrom: '2026-07-01' })
    expect(wrapper.get('[data-test="stock-fifo-accounting-active"]').text()).toContain('active')
  })

  it('adopts an activation made in another session while previewing', async () => {
    mocks.preview.mockResolvedValue({
      ...allowed, stock_fifo_accounting_from: allowed.effective_from, can_activate: false,
    })
    const wrapper = render()
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.emitted('activated')).toEqual([[{ stock_fifo_accounting_from: allowed.effective_from }]])
    expect(wrapper.find('[data-test="stock-fifo-accounting-activate"]').exists()).toBe(false)
    expect(mocks.activate).not.toHaveBeenCalled()
  })
})
