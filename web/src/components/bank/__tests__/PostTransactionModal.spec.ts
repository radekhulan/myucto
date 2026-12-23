import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, shallowMount, flushPromises } from '@vue/test-utils'
import { ref } from 'vue'
import type { ChartAccount } from '@/api/accounting'
import type { BankTransaction } from '@/api/bank'
import type { TablePrefsCtrl } from '@/composables/useTablePrefs'
import { bankAppearanceKey } from '../bankAppearance'

const m = vi.hoisted(() => ({
  listAccounts: vi.fn(),
  previewTransaction: vi.fn(),
  aiAvailability: vi.fn(),
  postTransaction: vi.fn(),
  createRule: vi.fn(),
  createJournalNote: vi.fn(),
}))

vi.mock('@/api/accounting', () => ({
  accountingApi: { listAccounts: m.listAccounts, createJournalNote: m.createJournalNote },
}))

vi.mock('@/api/bankPosting', () => ({
  bankPostingApi: {
    aiAvailability: m.aiAvailability,
    previewTransaction: m.previewTransaction,
    postTransaction: m.postTransaction,
    createRule: m.createRule,
  },
  bankPostingErrorMessage: (_e: unknown, t: (k: string) => string) => t('err'),
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn() }),
}))

vi.mock('@/components/bank/useBankJournalNavigation', () => ({
  useBankJournalNavigation: () => ({ cashTarget: () => null, entryTarget: () => null, open: vi.fn(), href: () => '' }),
}))
vi.mock('@/composables/useHotkey', () => ({ useHotkey: () => {} }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: () => true, canWrite: () => true }) }))
// Řádek pohybu se ptá na vazby SVJ jen u známé firmy; test žádnou nemá.
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: null }) }))
// Dimenze (Firma → Dimenze) jsou u firmy vypnuté — řádek pohybu je nevykreslí.
vi.mock('@/composables/useDimensions', () => ({
  useDimensions: () => ({
    enabled: { value: false }, canEdit: { value: false }, documentTypes: { value: [] },
    valueById: { value: new Map() }, typeById: { value: new Map() },
    load: () => Promise.resolve(), valueLabel: () => '', pathOf: () => [],
  }),
}))

vi.mock('@/composables/useFormat', () => ({
  formatMoney: (v: number) => String(v),
  formatDate: (v: string) => v,
}))

vi.mock('vue-i18n', () => ({
  useI18n: () => ({ locale: { value: 'cs' }, t: (key: string) => key }),
}))

import PostTransactionModal from '@/components/bank/PostTransactionModal.vue'
import BankTransactionRow from '@/components/bank/BankTransactionRow.vue'
import type { BankTransactionActions } from '@/composables/useBankTransactionActions'

function account(id: number, code: string, name: string, parentId: number | null): ChartAccount {
  return {
    id,
    supplier_id: 1,
    account_code: code,
    name,
    account_type: 'asset',
    normal_side: 'debit',
    is_synthetic: parentId === null,
    parent_id: parentId,
    is_active: true,
    created_at: '2026-01-01 00:00:00',
  }
}

/** Osnova firmy převedené na analytiky (reálný tvar: 221.x, 311.100, 518). */
const CHART: ChartAccount[] = [
  account(63, '221', 'Peněžní prostředky na účtech', null),
  account(200762, '221.100', 'Peněžní prostředky na účtech ČSOB', 63),
  account(3138611, '221.400', 'Peněžní prostředky na účtech CREDITAS', 63),
  account(73, '311', 'Pohledávky z obchodních vztahů (odběratelé)', null),
  account(3138629, '311.100', 'Pohledávky z obchodních vztahů', 73),
  account(79, '321', 'Závazky z obchodních vztahů (dodavatelé)', null),
  account(3138632, '321.100', 'Závazky z obchodních vztahů', 79),
  account(500, '518', 'Ostatní služby', null),
]

function tx(amount: number): BankTransaction {
  return {
    id: 1,
    statement_id: 1,
    posted_at: '2026-07-27',
    amount,
    currency: 'CZK',
    variable_symbol: null,
    constant_symbol: null,
    specific_symbol: null,
    counterparty_account: null,
    counterparty_bank: null,
    counterparty_name: 'GOPAY',
    description: 'platba',
    bank_ref: null,
    matched_invoice_id: null,
    match_status: 'unmatched',
    matched_at: null,
  } as BankTransaction
}

async function open(amount: number, currency = 'CZK', appearance?: TablePrefsCtrl) {
  const movement = currency === 'EUR'
    ? { ...tx(amount), currency, amount_czk: amount * 25, fx_rate: 25 }
    : tx(amount)
  const wrapper = mount(PostTransactionModal, {
    props: { tx: movement, currency },
    global: {
      provide: appearance ? {
        [bankAppearanceKey as symbol]: appearance,
      } : {},
      stubs: { AutomationBadge: true, ConfidenceLabel: true, RuleForm: true, RuleTemplatesModal: true },
    },
  })
  await flushPromises()
  return wrapper
}

const datalist = (wrapper: ReturnType<typeof mount>, side: string) => {
  const input = side.includes('split') ? 'split' : side.includes('debit') ? 'debit' : 'credit'
  if (input === 'split') return wrapper.find('datalist[id$="-split"]')
  const listId = wrapper.find(`input[data-test="posting-${input}"]`).attributes('list')
  return wrapper.findAll('datalist').find(el => el.attributes('id') === listId)!
}

const optionValues = (wrapper: ReturnType<typeof mount>, side: string): string[] =>
  datalist(wrapper, side).findAll('option').map(o => o.attributes('value') ?? '')

describe('PostTransactionModal — našeptávač účtů', () => {
  beforeEach(() => {
    m.listAccounts.mockResolvedValue(CHART)
    m.previewTransaction.mockReset().mockResolvedValue({ bank_account_code: '221', matched: false, lines: [], resolved: true, reason: null })
    m.aiAvailability.mockResolvedValue({ available: false })
    m.postTransaction.mockReset()
    m.createRule.mockReset().mockResolvedValue({ rule: { id: 10 } })
  })

  it('pole účtů MD a Dal jsou zarovnaná doleva jako zbytek formuláře', async () => {
    const wrapper = await open(10)
    expect(wrapper.get('[data-test="posting-debit"]').classes()).toContain('text-left')
    expect(wrapper.get('[data-test="posting-credit"]').classes()).toContain('text-left')
  })

  it('nápověda k saldokontnímu účtu se zalamuje, i když dialog leží v buňce s nowrap a text-right', async () => {
    const wrapper = await open(10)
    const hint = wrapper.get('[data-test="posting-debit"]').element.closest('.overflow-y-auto') as HTMLElement
    expect(hint.classList.contains('whitespace-normal')).toBe(true)
    expect(hint.classList.contains('text-left')).toBe(true)
  })

  it('prefills matched invoice accounts from the backend preview, including bank analytic', async () => {
    m.previewTransaction.mockResolvedValue({ bank_account_code: '221.400', matched: true, resolved: true, reason: null, lines: [
      { account_code: '221.400', side: 'debit', amount: 10 },
      { account_code: '311.100', side: 'credit', amount: 10 },
    ] })
    const wrapper = await open(10)
    expect(m.previewTransaction).toHaveBeenCalledWith(1)
    expect((wrapper.get('[data-test="posting-debit"]').element as HTMLInputElement).value).toBe('221.400')
    expect((wrapper.get('[data-test="posting-credit"]').element as HTMLInputElement).value).toBe('311.100')
    expect(m.postTransaction).not.toHaveBeenCalled()
  })

  it('blocks posting while loading and preserves changes made before the preview returns', async () => {
    let resolve!: (value: unknown) => void
    m.previewTransaction.mockReturnValue(new Promise(r => { resolve = r }))
    const wrapper = await open(10)
    await wrapper.get('[data-test="posting-debit"]').setValue('221.100')
    await wrapper.get('[data-test="posting-credit"]').setValue('518')
    const submit = () => wrapper.findAll('button').find(b => b.text() === 'bank.posting.action_post')!
    expect(submit().attributes('disabled')).toBeDefined()
    resolve({ bank_account_code: '221.400', matched: true, resolved: true, reason: null, lines: [
      { account_code: '221.400', side: 'debit', amount: 10 },
      { account_code: '311.100', side: 'credit', amount: 10 },
    ] })
    await flushPromises()
    expect((wrapper.get('[data-test="posting-debit"]').element as HTMLInputElement).value).toBe('221.100')
    expect((wrapper.get('[data-test="posting-credit"]').element as HTMLInputElement).value).toBe('518')
    expect(submit().attributes('disabled')).toBeUndefined()
  })

  it('přepne vzhled rozepsaného zaúčtování a uchová účty i poznámku až do potvrzení', async () => {
    const density = ref<'comfortable' | 'compact'>('comfortable')
    const appearance = { density, setDensity: (mode: typeof density.value) => { density.value = mode } } as TablePrefsCtrl
    m.postTransaction.mockResolvedValue({ journal_entry_id: 1, document_no: 'TEST' })
    m.createJournalNote.mockResolvedValue({})
    const wrapper = await open(10, 'CZK', appearance)
    const modal = wrapper.get('[data-test="bank-posting-modal"]')
    const debit = modal.get('[data-test="posting-debit"]')
    const credit = modal.get('[data-test="posting-credit"]')
    const note = modal.get('[data-test="post-note"]')
    await debit.setValue('221.100')
    await credit.setValue('518')
    await note.setValue('Rozepsaná poznámka k účtování')

    const toggle = modal.get('[data-test="document-density-toggle"] button')
    await toggle.trigger('click')
    expect(density.value).toBe('compact')
    expect(modal.attributes('data-document-density')).toBe('compact')
    expect(modal.get('[data-test="post-note"]').element).toBe(note.element)
    expect((note.element as HTMLTextAreaElement).value).toBe('Rozepsaná poznámka k účtování')
    expect(m.postTransaction).not.toHaveBeenCalled()

    await toggle.trigger('click')
    expect(modal.attributes('data-document-density')).toBe('comfortable')
    const submit = modal.findAll('button').find(button => button.text() === 'bank.posting.action_post')!
    expect(submit.attributes('disabled')).toBeUndefined()
    await submit.trigger('click')
    await flushPromises()
    expect(m.postTransaction).toHaveBeenCalledWith(1, expect.objectContaining({ debit_account_code: '221.100', credit_account_code: '518' }))
    expect(m.createJournalNote).toHaveBeenCalledWith(1, 'Rozepsaná poznámka k účtování')
    wrapper.unmount()
  })

  it('allows manual accounts when the preview cannot yet resolve the bank analytic', async () => {
    m.previewTransaction.mockResolvedValue({ bank_account_code: null, matched: false, lines: [], resolved: false, reason: null })
    m.postTransaction.mockResolvedValue({ journal_entry_id: 1, document_no: 'TEST' })
    const wrapper = await open(10)
    expect((wrapper.get('[data-test="posting-debit"]').element as HTMLInputElement).value).toBe('')
    await wrapper.get('[data-test="posting-debit"]').setValue('221')
    await wrapper.get('[data-test="posting-credit"]').setValue('518')
    const submit = wrapper.findAll('button').find(b => b.text() === 'bank.posting.action_post')!
    expect(submit.attributes('disabled')).toBeUndefined()
    await submit.trigger('click')
    expect(m.postTransaction).toHaveBeenCalledWith(1, expect.objectContaining({ debit_account_code: '221', credit_account_code: '518' }))
  })

  it('zobrazí kód i hlášku API při chybě ručního zaúčtování EUR', async () => {
    const error = { code: 'same_account', message: 'Účet MD a účet Dal se musí lišit.' }
    m.postTransaction.mockRejectedValue({ response: { data: { error } } })
    const wrapper = await open(10, 'EUR')
    await wrapper.get('[data-test="posting-credit"]').setValue('518')
    await wrapper.findAll('button').find(b => b.text() === 'bank.posting.action_post')!.trigger('click')
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toContain(error.code)
    expect(wrapper.get('[role="alert"]').text()).toContain(error.message)
    expect(wrapper.emitted('posted')).toBeUndefined()
  })

  it('zobrazí důvod selhání automatické kontace z náhledu', async () => {
    m.previewTransaction.mockResolvedValue({
      bank_account_code: '221', matched: true, lines: [], resolved: true,
      reason: 'missing_exchange_rate', message: 'Pro EUR chybí kurz k datu pohybu.',
    })
    const wrapper = await open(10, 'EUR')
    expect(wrapper.get('[role="alert"]').text()).toContain('missing_exchange_rate')
    expect(wrapper.get('[role="alert"]').text()).toContain('Pro EUR chybí kurz k datu pohybu.')
  })

  it('předvyplní dvojici, pokud oba řádky nesou stejný kurz a nominál jako pohyb', async () => {
    const trace = { amount: 250, currency_code: 'EUR', fx_rate: 25, amount_foreign: 10 }
    m.previewTransaction.mockResolvedValue({ bank_account_code: '221.400', matched: true, resolved: true, reason: null, lines: [
      { ...trace, account_code: '221.400', side: 'debit' },
      { ...trace, account_code: '324', side: 'credit' },
    ] })
    m.listAccounts.mockResolvedValue([...CHART, account(324, '324', 'Přijaté zálohy', null)])
    m.postTransaction.mockResolvedValue({ journal_entry_id: 1, document_no: 'TEST' })
    const wrapper = await open(10, 'EUR')
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    await wrapper.findAll('button').find(b => b.text() === 'bank.posting.action_post')!.trigger('click')
    expect(m.postTransaction).toHaveBeenCalledWith(1, expect.objectContaining({
      debit_account_code: '221.400', credit_account_code: '324',
    }))
  })

  it.each([true, false])('odesílá příznak cizí měny podle jednotky rozpisu (%s)', async (foreign) => {
    m.postTransaction.mockResolvedValue({ journal_entry_id: 1, document_no: 'TEST' })
    const wrapper = await open(10, 'EUR')
    const button = (key: string) => wrapper.findAll('button').find(b => b.text().includes(key))!
    await button('bank.posting.split_on').trigger('click')
    await wrapper.get('[data-test="posting-split-foreign"]').setValue(foreign)
    await button('bank.posting.split_add_line').trigger('click')
    const accounts = wrapper.findAll('[data-test="posting-split"]')
    const amounts = wrapper.findAll('input[type="number"]')
    const factor = foreign ? 1 : 25
    await accounts[1].setValue('518')
    await accounts[2].setValue('518')
    await amounts[1].setValue(6 * factor)
    await amounts[2].setValue(4 * factor)
    await button('bank.posting.action_post').trigger('click')
    await flushPromises()
    expect(m.postTransaction).toHaveBeenCalledOnce()
    const payload = m.postTransaction.mock.calls[0][1]
    expect(payload.lines.map((line: { amount: number }) => line.amount)).toEqual([10 * factor, 6 * factor, 4 * factor])
    expect(payload.amounts_in_foreign).toBe(foreign ? true : undefined)
  })

  it('uloží poznámku k novému zápisu až po zaúčtování, prázdnou neposílá', async () => {
    m.previewTransaction.mockResolvedValue({ bank_account_code: null, matched: false, lines: [], resolved: false, reason: null })
    m.postTransaction.mockResolvedValue({ journal_entry_id: 29216, document_no: 'TEST' })
    m.createJournalNote.mockReset().mockResolvedValue({})
    const wrapper = await open(10)
    await wrapper.get('[data-test="posting-debit"]').setValue('221')
    await wrapper.get('[data-test="posting-credit"]').setValue('518')
    await wrapper.get('[data-test="post-note"]').setValue('  test  ')
    await wrapper.findAll('button').find(b => b.text() === 'bank.posting.action_post')!.trigger('click')
    await flushPromises()
    expect(m.createJournalNote).toHaveBeenCalledWith(29216, 'test')

    m.createJournalNote.mockClear()
    const empty = await open(10)
    await empty.get('[data-test="posting-debit"]').setValue('221')
    await empty.get('[data-test="posting-credit"]').setValue('518')
    await empty.findAll('button').find(b => b.text() === 'bank.posting.action_post')!.trigger('click')
    await flushPromises()
    expect(m.createJournalNote).not.toHaveBeenCalled()
  })

  it('retains explicit existing posting accounts', async () => {
    m.previewTransaction.mockResolvedValue({ bank_account_code: '221.400', matched: false, lines: [], resolved: true, reason: null })
    const movement = tx(10)
    movement.posting = { debit_account_code: '221.100', credit_account_code: '518' } as BankTransaction['posting']
    const wrapper = mount(PostTransactionModal, { props: { tx: movement, currency: 'CZK' } })
    await flushPromises()
    expect((wrapper.get('[data-test="posting-debit"]').element as HTMLInputElement).value).toBe('221.100')
    expect((wrapper.get('[data-test="posting-credit"]').element as HTMLInputElement).value).toBe('518')
  })

  it('does not enable posting after preview failure even with valid manual accounts', async () => {
    m.previewTransaction.mockRejectedValue(new Error('offline'))
    const wrapper = await open(10)
    await wrapper.get('[data-test="posting-debit"]').setValue('221.400')
    await wrapper.get('[data-test="posting-credit"]').setValue('311.100')
    expect(wrapper.get('[role="alert"]').text()).toBe('err')
    const submit = wrapper.findAll('button').find(b => b.text() === 'bank.posting.action_post')!
    expect(submit.attributes('disabled')).toBeDefined()
    await submit.trigger('click')
    expect(m.postTransaction).not.toHaveBeenCalled()
  })

  it('uses full CZK preview lines instead of collapsing a complex payment into a pair', async () => {
    const lines = [
      { account_code: '221.400', side: 'debit', amount: 10 },
      { account_code: '311.100', side: 'credit', amount: 7 },
      { account_code: '518', side: 'credit', amount: 3 },
    ]
    m.previewTransaction.mockResolvedValue({ bank_account_code: '221.400', matched: true, lines, resolved: true, reason: null })
    m.postTransaction.mockResolvedValue({ journal_entry_id: 1, document_no: 'TEST' })
    const wrapper = await open(10)
    expect(wrapper.find('[data-test="posting-debit"]').exists()).toBe(false)
    await wrapper.findAll('button').find(b => b.text() === 'bank.posting.action_post')!.trigger('click')
    expect(m.postTransaction).toHaveBeenCalledWith(1, expect.objectContaining({ lines }))
  })

  it('submits the server-built posting for a foreign payment with an exchange difference', async () => {
    m.previewTransaction.mockResolvedValue({ bank_account_code: '221.400', matched: true, resolved: true, reason: null, match_fingerprint: 'fingerprint', lines: [
      { account_code: '221.400', side: 'debit', amount: 250 },
      { account_code: '311.100', side: 'credit', amount: 240 },
      { account_code: '518', side: 'credit', amount: 10 },
    ] })
    const movement = { ...tx(10), currency: 'EUR', amount_czk: 250, fx_rate: 25 }
    m.postTransaction.mockResolvedValue({ journal_entry_id: 1, document_no: 'TEST' })
    const wrapper = mount(PostTransactionModal, { props: { tx: movement, currency: 'EUR' } })
    await flushPromises()
    expect(wrapper.get('[data-test="posting-match-preview"]').text()).toContain('311.100')
    await wrapper.findAll('button').find(b => b.text() === 'bank.posting.action_post')!.trigger('click')
    expect(m.postTransaction).toHaveBeenCalledWith(1, { from_match: true, match_fingerprint: 'fingerprint', description: 'platba' })
  })

  it('preserves the foreign invoice trace on a confirmed CZK receipt', async () => {
    m.previewTransaction.mockResolvedValue({ bank_account_code: '221.400', matched: true, resolved: true, reason: null, match_fingerprint: 'fingerprint', lines: [
      { account_code: '221.400', side: 'debit', amount: 10 },
      { account_code: '311.100', side: 'credit', amount: 10, currency_code: 'EUR', fx_rate: 25, amount_foreign: 0.4 },
    ] })
    m.postTransaction.mockResolvedValue({ journal_entry_id: 1, document_no: 'TEST' })
    const wrapper = await open(10)
    expect(wrapper.get('[data-test="posting-match-preview"]').text()).toContain('0.4')
    const submit = wrapper.findAll('button').find(b => b.text() === 'bank.posting.action_post')!
    await submit.trigger('click')
    expect(m.postTransaction).toHaveBeenCalledWith(1, { from_match: true, match_fingerprint: 'fingerprint', description: 'platba' })
  })

  it('opens the rule dialog from the movement menu and applies the rule to that movement', async () => {
    const wrapper = shallowMount(BankTransactionRow, {
      props: { tx: tx(-100), layout: 'mobile', isDoubleEntry: true, actions: {
        canRunDetailAction: () => true,
        expandedDocs: ref(new Set()), expandedSuggestions: ref(new Set()), suggestionFor: () => null,
      } as unknown as BankTransactionActions },
      global: { stubs: { WorkspaceTeleport: false, RuleFormModal: false, RuleForm: true, Teleport: true } },
    })
    const menu = wrapper.findComponent({ name: 'RowActionsMenu' })
    menu.props('actions').find((action: { key: string }) => action.key === 'create-posting-rule').run()
    await flushPromises()
    expect(wrapper.findComponent({ name: 'RuleFormModal' }).exists()).toBe(true)
    expect(wrapper.find('[data-test="posting-debit"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('bank.posting.split_on')
    const form = wrapper.findComponent({ name: 'RuleForm' })
    expect(form.props('showDryRun')).toBe(true)
    expect(form.props('modelValue')).toEqual(expect.objectContaining({ amount_min: 90, amount_max: 111, priority: 40, applies_currency: 'CZK' }))
    const rule = { ...form.props('modelValue'), debit_account_code: '518', credit_account_code: '221.100', message_contains: 'hosting' }
    form.vm.$emit('update:modelValue', rule)
    await flushPromises()
    m.createRule.mockResolvedValueOnce({ rule: { id: 10, debit_account_code: '518', credit_account_code: '221.100' }, source_result: { status: 'posted', entry_id: 5 } })
    const save = wrapper.findAll('button').find(button => button.text() === 'common.save')!
    await save.trigger('click')
    await flushPromises()
    expect(m.createRule).toHaveBeenCalledWith(expect.objectContaining({ debit_account_code: '518', credit_account_code: '221.100', message_contains: 'hosting', mode: 'suggest' }))
    expect(m.createRule.mock.calls[0][0]).toHaveProperty('source_transaction_id', 1)
    expect(m.createRule.mock.calls[0][0]).not.toHaveProperty('backfill_suggestions')
    expect(m.postTransaction).not.toHaveBeenCalled()
    expect(wrapper.emitted('changed')).toHaveLength(1)
    expect(wrapper.emitted('posted')).toBeUndefined()
  })

  it('protiúčet příchozí platby nabízí saldokonto i s analytikou', async () => {
    // Regrese: nabídka filtrovala celé 311/321/…, takže po napsání „311" nepřišlo NIC —
    // ani syntetika, ani 311.100 — a firma převedená na analytiky neměla co vybrat.
    const wrapper = await open(10)
    const credit = optionValues(wrapper, 'ptm-coa-credit')
    expect(credit).toContain('311.100')
    expect(credit).toContain('311')
    expect(credit).toContain('321.100')
  })

  it('analytika je v nabídce před svou syntetikou', async () => {
    const wrapper = await open(10)
    const credit = optionValues(wrapper, 'ptm-coa-credit')
    expect(credit.indexOf('311.100')).toBeLessThan(credit.indexOf('311'))
  })

  it('analytiku popisuje jejím názvem', async () => {
    const wrapper = await open(10)
    const label = datalist(wrapper, 'credit').findAll('option')
      .find(o => o.attributes('value') === '311.100')?.text()
    expect(label).toContain('311.100')
    expect(label).toContain('Pohledávky z obchodních vztahů')
  })

  it('bankovní strana nabízí jen 221 a jeho analytiky', async () => {
    const wrapper = await open(10) // příchozí → banka je MD
    expect(optionValues(wrapper, 'ptm-coa-debit')).toEqual(['221.100', '221.400', '221'])
  })

  it('u odchozí platby jsou strany prohozené', async () => {
    const wrapper = await open(-10) // odchozí → banka je D
    expect(optionValues(wrapper, 'ptm-coa-credit')).toEqual(['221.100', '221.400', '221'])
    expect(optionValues(wrapper, 'ptm-coa-debit')).toContain('321.100')
  })

  it('rozúčtování nabízí plnou osnovu', async () => {
    const wrapper = await open(10)
    const split = optionValues(wrapper, 'ptm-coa-split')
    expect(split).toContain('311.100')
    expect(split).toContain('518')
  })

  it('saldokontní protiúčet lze odeslat, ale pravidlo z něj založit nejde', async () => {
    const wrapper = await open(10)
    await datalist(wrapper, 'credit')
    const inputs = wrapper.findAll('input[type="text"]')
    await inputs[1].setValue('311.100')
    await flushPromises()

    const checkbox = wrapper.find('input[type="checkbox"]')
    expect(checkbox.attributes('disabled')).toBeDefined()

    const submit = wrapper.findAll('button').find(b => b.text().includes('action_post'))!
    expect(submit.attributes('disabled')).toBeUndefined()
    await submit.trigger('click')
    await flushPromises()
    expect(m.postTransaction).toHaveBeenCalledWith(1, expect.objectContaining({
      debit_account_code: '221',
      credit_account_code: '311.100',
    }))
  })

  it('nebankovní účet na bankovní straně neprojde už na klientovi', async () => {
    const wrapper = await open(10)
    const inputs = wrapper.findAll('input[type="text"]')
    await inputs[0].setValue('518')   // MD = banka u příchozí platby
    await inputs[1].setValue('311.100')
    await flushPromises()

    const submit = wrapper.findAll('button').find(b => b.text().includes('action_post'))!
    expect(submit.attributes('disabled')).toBeDefined()
  })
})
