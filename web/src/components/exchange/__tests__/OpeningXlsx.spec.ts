import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import OpeningItemsXlsxImport from '../OpeningItemsXlsxImport.vue'
import OpeningBalanceXlsxImport from '@/components/settings/activation/OpeningBalanceXlsxImport.vue'

const m = vi.hoisted(() => ({ itemsPreview: vi.fn(), apply: vi.fn(), balancePreview: vi.fn(), createAnalytic: vi.fn() }))
vi.mock('@/api/openingXlsx', () => ({ openingXlsxApi: m, downloadOpeningXlsxReport: vi.fn() }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 1 }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key, te: () => false, locale: { value: 'cs' } }) }))

async function select(wrapper: VueWrapper) {
  const file = new File(['abc'], 'test.xlsx')
  const input = wrapper.get('input[type=file]')
  Object.defineProperty(input.element, 'files', { configurable: true, value: { item: () => file } })
  await input.trigger('change')
  await flushPromises()
  return file
}

function button(wrapper: VueWrapper, name: string) {
  return wrapper.findAll('button').find(b => b.text() === 'openingXlsx.' + name)
}

describe('Převzetí počátečních stavů', () => {
  const rows = [{ row: 2, number: 'FV001', account: '311', partner_key: '1', currency: 'CZK', total: 500, paid: 100, remaining: 400 }]
  const report = { rows, partners: { 1: { source: 'ares', company_name: 'Test' } }, coverage: [{ account: '311', difference: 100 }], errors: [], preview_hash: 'abc' }
  beforeEach(() => {
    vi.clearAllMocks()
    m.itemsPreview.mockResolvedValue(report)
    m.apply.mockResolvedValue({ ...report, documents: [{ id: 8, row: 2 }] })
  })

  it.each(['issued', 'purchase'] as const)('uloží %s až po náhledu se stejným souborem a otiskem', async scope => {
    const wrapper = mount(OpeningItemsXlsxImport, { props: { scope }, global: { stubs: { PaginationBar: true, RouterLink: true } } })
    const file = await select(wrapper)
    expect(button(wrapper, 'apply')).toBeUndefined()
    await button(wrapper, 'preview')!.trigger('click')
    await flushPromises()
    expect(m.apply).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('openingXlsx.coverage_warning')
    expect(wrapper.text()).toContain('openingXlsx.partner_source.ares')
    await button(wrapper, 'apply')!.trigger('click')
    await flushPromises()
    expect(m.apply).toHaveBeenCalledWith(scope, file, 'abc')
    expect(button(wrapper, 'apply')).toBeUndefined()
    expect(wrapper.text()).toContain('openingXlsx.done')
  })

  it('nedovolí potvrdit chybné položky', async () => {
    m.itemsPreview.mockResolvedValueOnce({ ...report, errors: [{ code: 'duplicate', row: 2 }] })
    const wrapper = mount(OpeningItemsXlsxImport, { props: { scope: 'issued' }, global: { stubs: { PaginationBar: true } } })
    await select(wrapper)
    await button(wrapper, 'preview')!.trigger('click')
    await flushPromises()
    expect(button(wrapper, 'apply')).toBeUndefined()
    expect(m.apply).not.toHaveBeenCalled()
  })

  it('předá rozvahu k úpravě pouze po výslovném načtení', async () => {
    const preview = { rows: [], errors: [], missing_accounts: [], file_hash: 'abc', totals: { balanced: false, debit: 100, credit: 0 } }
    m.balancePreview.mockResolvedValueOnce(preview)
    const wrapper = mount(OpeningBalanceXlsxImport, { props: { hasRows: false, disabled: false } })
    await select(wrapper)
    expect(wrapper.text()).toContain('openingXlsx.fix_balance')
    expect(wrapper.emitted('load')).toBeUndefined()
    await button(wrapper, 'load_rows')!.trigger('click')
    expect(wrapper.emitted('load')).toEqual([[preview]])
  })
})
