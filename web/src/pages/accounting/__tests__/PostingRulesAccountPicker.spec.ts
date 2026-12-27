import { beforeEach, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

// Předkontace po nasazení sdíleného výběru účtu: neaktivní nastavený účet se pojmenuje
// a Escape v dialogu nové analytiky zavře jen ten dialog, ne okno předkontace pod ním.
const m = vi.hoisted(() => ({
  listPostingRules: vi.fn(),
  listAccounts: vi.fn(),
  putPostingRule: vi.fn(),
  vatRates: vi.fn(),
  canRead: vi.fn(),
  payrollEnabled: true,
}))
vi.mock('@/api/accounting', () => ({ accountingApi: m }))
vi.mock('@/api/codebooks', () => ({ codebooksApi: { vatRates: m.vatRates } }))
vi.mock('@/api/codebookTransfer', () => ({ codebookTransferApi: {} }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true, canRead: m.canRead }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { payroll_enabled: m.payrollEnabled } }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn() }) }))
vi.mock('vue-router', () => ({ useRoute: () => ({ query: {} }), RouterLink: { template: '<a><slot /></a>' } }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/components/accounting/CodebookImportDialog.vue', () => ({ default: { render: () => null } }))
vi.mock('@/components/accounting/PostingRuleChartAlignmentDialog.vue', () => ({ default: { render: () => null } }))

import PostingRules from '../PostingRules.vue'

function account(id: number, account_code: string, parent_id: number | null, is_active = true) {
  return { id, account_code, parent_id, name: `Účet ${account_code}`, is_synthetic: parent_id === null, is_active, account_type: 'expense' }
}

beforeEach(() => {
  vi.clearAllMocks()
  document.body.innerHTML = ''
  m.listPostingRules.mockResolvedValue({
    'invoice.expense': { rule_key: 'invoice.expense', description: 'Náklad', debit_account_code: '518.050', credit_account_code: '321' },
  })
  m.listAccounts.mockResolvedValue([
    account(1, '518', null), account(2, '518.050', 1, false), account(3, '321', null),
  ])
  m.vatRates.mockResolvedValue([])
})

it.each([[true, true, 2], [false, true, 0], [true, false, 0]] as const)(
  'odkaz na mzdové předkontace podle modulu %s a oprávnění %s',
  async (enabled, allowed, count) => {
    m.payrollEnabled = enabled
    m.canRead.mockImplementation((permission: string) => allowed && permission === 'payroll.settings')
    m.listPostingRules.mockResolvedValue({
      'payroll.gross': { rule_key: 'payroll.gross', description: 'Hrubé mzdy', debit_account_code: '521', credit_account_code: '331' },
    })
    const wrapper = mount(PostingRules, { global: { stubs: { RouterLink: { template: '<a><slot /></a>' } } } })
    await flushPromises()
    expect(wrapper.findAll('a[to="/payroll/settings?tab=accounting"]')).toHaveLength(count)
    wrapper.unmount()
  },
)

async function openEdit() {
  const wrapper = mount(PostingRules, { attachTo: document.body })
  await flushPromises()
  await wrapper.findAll('button').find(b => b.text() === 'common.edit')!.trigger('click')
  return wrapper
}

it('nastavený neaktivní účet pojmenuje jako neaktivní, ne jako účet mimo osnovu', async () => {
  const wrapper = await openEdit()
  const debit = wrapper.get('input[id$="-pr-debit"]')
  expect((debit.element as HTMLInputElement).value).toBe('518.050')
  const hint = debit.element.closest('div')!.parentElement!.querySelector('p')!
  expect(hint.textContent).toBe('Účet 518.050 (accounting.template.account_inactive)')
  expect(wrapper.text()).not.toContain('accounting.manual.unknown_code')
  // Nabídka dál ukazuje jen aktivní účty.
  expect(wrapper.findAll('datalist option').map(o => o.attributes('value'))).not.toContain('518.050')
  wrapper.unmount()
})

it('Escape v dialogu nové analytiky zavře jen dialog, okno předkontace zůstane', async () => {
  const wrapper = await openEdit()
  await wrapper.findAll('[data-test="create-analytic"]')[0]!.trigger('click')
  await flushPromises()
  expect(document.querySelector('[data-test="create-analytic-dialog"]')).not.toBeNull()

  document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }))
  await flushPromises()
  expect(document.querySelector('[data-test="create-analytic-dialog"]')).toBeNull()
  expect(wrapper.find('input[id$="-pr-debit"]').exists()).toBe(true)

  // Druhý Escape (už bez dialogu) okno předkontace zavře jako dřív.
  document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }))
  await flushPromises()
  expect(wrapper.find('input[id$="-pr-debit"]').exists()).toBe(false)
  wrapper.unmount()
})

it('u haléřového vyrovnání nabídne pouze příslušnou stranu', async () => {
  m.listPostingRules.mockResolvedValue({
    'invoice.rounding.loss': { rule_key: 'invoice.rounding.loss', description: 'Zaokrouhlení', debit_account_code: '518', credit_account_code: null },
  })
  const wrapper = await openEdit()
  expect(wrapper.text()).toContain('accounting.posting_rules.rounding_loss')
  expect(wrapper.find('input[id$="-pr-debit"]').exists()).toBe(true)
  expect(wrapper.find('input[id$="-pr-credit"]').exists()).toBe(false)
  wrapper.unmount()
})
