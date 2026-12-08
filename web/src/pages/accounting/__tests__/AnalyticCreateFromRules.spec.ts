import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { ref } from 'vue'
import type { ChartAccount } from '@/api/accounting'

// Založení analytiky přímo z výběru účtu v pravidle nákladů a v šabloně účetního zápisu.
const m = vi.hoisted(() => ({
  listAccounts: vi.fn(), createAccount: vi.fn(), listCostCenters: vi.fn(), createJournalTemplate: vi.fn(),
  createRule: vi.fn(), canWrite: vi.fn(),
}))
vi.mock('@/api/accounting', () => ({ accountingApi: m }))
vi.mock('@/api/expenseRules', () => ({ expenseRulesApi: { createRule: m.createRule }, expenseRuleErrorMessage: () => 'error' }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: String, formatDate: String }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: m.canWrite }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { accounting_mode: 'double_entry' } }) }))
vi.mock('@/composables/useDimensions', () => ({ useDimensions: () => ({ enabled: ref(false), load: vi.fn() }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ locale: { value: 'cs' }, t: (key: string) => key }) }))
import ExpenseRules from '@/pages/accounting/ExpenseRules.vue'
import JournalTemplates from '@/pages/accounting/JournalTemplates.vue'

const global = { stubs: {
  Modal: { template: '<div><slot /><slot name="footer" /></div>' },
  VendorPicker: { template: '<div />' },
  RouterLink: { template: '<a><slot /></a>' },
} }

function account(id: number, code: string, type: ChartAccount['account_type'] = 'expense'): ChartAccount {
  const synthetic = !code.includes('.')
  return { id, supplier_id: 1, account_code: code, name: `Účet ${code}`, account_type: type, normal_side: 'debit', is_synthetic: synthetic, parent_id: synthetic ? null : Number(code.split('.')[0]), is_active: true, created_at: '2026-01-01' }
}
const chart = [account(501, '501'), account(518, '518'), account(5181, '518.010'), account(311, '311', 'asset'), account(221, '221', 'asset')]

async function openCreate(wrapper: VueWrapper, index = 0) {
  await wrapper.findAll('[data-test="create-analytic"]')[index]!.trigger('click')
  await flushPromises()
}
const value = (wrapper: VueWrapper, sel: string) => (wrapper.get(sel).element as HTMLInputElement).value
async function submitCreate(wrapper: VueWrapper) {
  await wrapper.findAll('[data-action="create"]').at(-1)!.trigger('click')
  await flushPromises()
}

beforeEach(() => {
  vi.clearAllMocks()
  m.canWrite.mockReturnValue(true)
  m.listAccounts.mockImplementation(async () => chart.map(a => ({ ...a })))
  m.listCostCenters.mockResolvedValue([])
  m.createRule.mockResolvedValue({ rule: { id: 1 } })
  m.createJournalTemplate.mockResolvedValue({ id: 1 })
})

describe('pravidlo nákladů', () => {
  it('založí analytiku pod syntetikou podle druhu nákladu, vybere ji a uloží s pravidlem', async () => {
    m.createAccount.mockResolvedValue({ ...account(5182, '518.020'), name: 'Hosting' })
    const wrapper = mount(ExpenseRules, { props: { initialDraft: { vendorId: 7, vendorName: 'Dodavatel', description: 'Hosting' } }, global })
    await flushPromises()

    await openCreate(wrapper)
    // Služba → 518; saldokontní 311 ani peněžní 221 pole nenabízí, tedy ani jako syntetiku.
    expect(value(wrapper, '[data-test="create-analytic-parent"]')).toBe('518')
    expect(wrapper.findAll('[data-test="create-analytic-parent"] option').map(o => o.attributes('value'))).toEqual(['501', '518'])
    expect(value(wrapper, '[data-test="create-analytic-code"]')).toBe('020')
    expect(value(wrapper, '[data-test="create-analytic-name"]')).toBe('Hosting')
    await submitCreate(wrapper)
    expect(m.createAccount).toHaveBeenCalledWith({ parent_id: 518, account_code: '518.020', name: 'Hosting' })
    expect(value(wrapper, 'input[id$="-target-account"]')).toBe('518.020')

    await wrapper.findAll('button').find(button => button.text() === 'common.save')!.trigger('click')
    await flushPromises()
    expect(m.createRule).toHaveBeenCalledWith(expect.objectContaining({ target_account_code: '518.020', description_contains: 'Hosting' }))
  })

  it('materiálový druh předvyplní 501', async () => {
    const wrapper = mount(ExpenseRules, { props: { initialDraft: { vendorId: 7, description: 'Papír' } }, global })
    await flushPromises()
    const kind = wrapper.findAll('select').find(s => s.findAll('option').some(o => o.attributes('value') === 'material'))!
    await kind.setValue('material')
    await openCreate(wrapper)
    expect(value(wrapper, '[data-test="create-analytic-parent"]')).toBe('501')
    expect(value(wrapper, '[data-test="create-analytic-code"]')).toBe('010')
  })

  it('akci nabídne jen s právem na účetnictví', async () => {
    const allowed = mount(ExpenseRules, { props: { initialDraft: { vendorId: 7, description: 'Hosting' } }, global })
    await flushPromises()
    expect(allowed.find('[data-test="create-analytic"]').exists()).toBe(true)
    allowed.unmount()

    m.canWrite.mockImplementation((permission: string) => permission !== 'accounting')
    const wrapper = mount(ExpenseRules, { props: { initialDraft: { vendorId: 7, description: 'Hosting' } }, global })
    await flushPromises()
    expect(wrapper.find('[data-test="create-analytic"]').exists()).toBe(false)
  })
})

describe('šablona účetního zápisu', () => {
  it('založí analytiku z řádku šablony a uloží ji v šabloně', async () => {
    m.createAccount.mockResolvedValue({ ...account(5182, '518.020'), name: 'Nájem serveru' })
    const wrapper = mount(JournalTemplates, { props: { initialDraft: { description: 'Nájem serveru', lines: [
      { account_code: '', side: 'debit', amount: null },
      { account_code: '221', side: 'credit', amount: null },
    ] } }, global })
    await flushPromises()

    await openCreate(wrapper, 0)
    // Šablona zápisu nabízí celou osnovu; název podle šablony, syntetika první v pořadí.
    expect(wrapper.findAll('[data-test="create-analytic-parent"] option').map(o => o.attributes('value'))).toEqual(['221', '311', '501', '518'])
    expect(value(wrapper, '[data-test="create-analytic-name"]')).toBe('Nájem serveru')
    await wrapper.get('[data-test="create-analytic-parent"]').setValue('518')
    await flushPromises()
    expect(value(wrapper, '[data-test="create-analytic-code"]')).toBe('020')
    await submitCreate(wrapper)
    expect(m.createAccount).toHaveBeenCalledWith({ parent_id: 518, account_code: '518.020', name: 'Nájem serveru' })

    await wrapper.findAll('button').find(button => button.text() === 'common.save')!.trigger('click')
    await flushPromises()
    expect(m.createJournalTemplate).toHaveBeenCalledWith(expect.objectContaining({
      lines: [expect.objectContaining({ account_code: '518.020', side: 'debit' }), expect.objectContaining({ account_code: '221', side: 'credit' })],
    }))
  })
})
