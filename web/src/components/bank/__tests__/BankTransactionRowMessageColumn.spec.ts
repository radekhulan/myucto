import { computed, defineComponent, ref } from 'vue'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { TablePrefs } from '@/api/preferences'
import type { BankTransaction } from '@/api/bank'
import type { BankTransactionActions } from '@/composables/useBankTransactionActions'

const pages = ref<Record<string, TablePrefs>>({})
vi.mock('@/composables/useUserPrefs', () => ({
  ensurePrefsLoaded: () => Promise.resolve(),
  getPagePrefs: (key: string) => computed(() => pages.value[key] ?? {}),
  patchPagePrefs: (key: string, patch: Partial<TablePrefs>) => { pages.value[key] = { ...pages.value[key], ...patch } },
}))
vi.mock('@/composables/useWorkspaceNavigation', () => ({ useWorkspaceNavigation: () => ({ openBeside: vi.fn() }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: null }) }))
vi.mock('@/composables/useDimensions', () => ({
  useDimensions: () => ({
    enabled: { value: false }, canEdit: { value: false }, documentTypes: { value: [] }, load: () => Promise.resolve(),
  }),
}))
vi.mock('vue-router', () => ({ useRouter: () => ({}), RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' } }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: () => true, canWrite: () => true }) }))
vi.mock('@/composables/useFormat', () => ({ formatDate: (v: string) => v, formatMoney: (v: number) => String(v) }))

import BankTransactionRow from '@/components/bank/BankTransactionRow.vue'
import DocumentWorkMenu from '@/components/documents/DocumentWorkMenu.vue'
import RowActionsMenu, { type RowAction } from '@/components/ui/RowActionsMenu.vue'
import type { BankTransactionColumnKey } from '@/components/bank/bankTransactionColumns'
import { useBankTransactionColumns } from '@/composables/useBankTransactionColumns'

const MESSAGE = 'Platba za služby podle smlouvy, druhá splátka za listopad a prosinec včetně dopravy a balného'

function actions(): BankTransactionActions {
  return {
    canRunDetailAction: () => true,
    expandedSuggestions: ref(new Set()), expandedDocs: ref(new Set()), toggleSuggestion: vi.fn(), toggleDocs: vi.fn(),
    suggestionFor: () => null, reviewingSuggestion: ref(false), acceptTxSuggestion: vi.fn(), rejectTxSuggestion: vi.fn(),
    startMatch: vi.fn(), openCreate: vi.fn(), openRequestDoc: vi.fn(), ignoreTx: vi.fn(), unmatchTx: vi.fn(),
    textDetail: ref(null),
  } as unknown as BankTransactionActions
}

const tx = {
  id: 41, statement_id: 4, amount: 500, currency: 'CZK', posted_at: '2026-05-05', match_status: 'unmatched',
  variable_symbol: '123', constant_symbol: null, specific_symbol: null, counterparty_account: '1000000005', counterparty_bank: '0100',
  counterparty_name: 'Odběratel', description: MESSAGE, bank_ref: null, matched_invoice_id: null, matched_at: null,
} as unknown as BankTransaction

const stubs = {
  BankTransactionJournalLink: true, RowActionsMenu: true, PostingStatusBadge: true, WhyChip: true, PostingRowActions: true,
  MatchSuggestionPanel: true, LinkedDocumentsPanel: true, DimensionChips: true, DocumentDimensionsPanel: true,
}

function mountRow(layout: 'desktop' | 'mobile', columns?: BankTransactionColumnKey[]) {
  return mount(BankTransactionRow, {
    props: { tx, actions: actions(), layout, isDoubleEntry: false, ...(columns ? { columns } : {}) },
    global: { stubs },
  })
}

describe('BankTransactionRow - sloupec Zpráva', () => {
  beforeEach(() => { pages.value = {} })

  it('výchozí sada má zprávu ve vlastním sloupci celou, zalomenou a s titulkem, pod protistranou už není', async () => {
    const wrapper = mountRow('desktop')
    await flushPromises()
    const cells = wrapper.get('tr').findAll('td')
    const message = wrapper.get('td[data-test="tx-message"]')
    expect(cells.indexOf(cells.find(c => c.attributes('data-test') === 'tx-message')!)).toBe(4)
    const text = message.get('div')
    expect(text.text()).toBe(MESSAGE)
    expect(text.attributes('title')).toBe(MESSAGE)
    expect(text.classes()).toContain('line-clamp-3')
    expect(text.classes()).not.toContain('truncate')
    expect(wrapper.text().split(MESSAGE)).toHaveLength(2)
    expect(cells[3]!.text()).not.toContain(MESSAGE)
    wrapper.unmount()
  })

  it('bez sloupce Zpráva se text vrátí pod protistranu, jen jednou', async () => {
    const wrapper = mountRow('desktop', ['date', 'amount', 'variable_symbol', 'counterparty', 'invoice', 'status'])
    await flushPromises()
    expect(wrapper.find('td[data-test="tx-message"]').exists()).toBe(false)
    const cells = wrapper.get('tr').findAll('td')
    expect(cells).toHaveLength(7)
    expect(cells[3]!.text()).toContain(MESSAGE)
    expect(wrapper.text().split(MESSAGE)).toHaveLength(2)
    wrapper.unmount()
  })

  it('buňky jdou v pořadí zvolených sloupců', async () => {
    const wrapper = mountRow('desktop', ['message', 'amount', 'date'])
    await flushPromises()
    const cells = wrapper.get('tr').findAll('td')
    expect(cells[0]!.attributes('data-test')).toBe('tx-message')
    expect(cells[1]!.text()).toContain('500')
    expect(cells[2]!.text()).toContain('2026-05-05')
    wrapper.unmount()
  })

  it('mobilní karta zprávu neořízne na jeden řádek', async () => {
    const wrapper = mountRow('mobile')
    await flushPromises()
    const message = wrapper.get('[data-test="tx-message"]')
    expect(message.classes()).toContain('line-clamp-3')
    expect(message.classes()).not.toContain('truncate')
    expect(message.attributes('title')).toBe(MESSAGE)
    wrapper.unmount()
  })
})

describe('Volba sloupců seznamu pohybů', () => {
  beforeEach(() => { pages.value = {} })

  const Harness = defineComponent({
    components: { BankTransactionRow, DocumentWorkMenu },
    setup() {
      const { tbl, visibleKeys, labelKey } = useBankTransactionColumns('bank-statement-transactions', { counterAccount: () => false })
      return { tbl, visibleKeys, labelKey, tx, actions: actions() }
    },
    template: `<div>
      <DocumentWorkMenu page="bank-statement" :columns="tbl" :table-mode="true" />
      <table><thead><tr><th v-for="key in visibleKeys" :key="key">{{ labelKey(key) }}</th></tr></thead>
      <tbody><BankTransactionRow layout="desktop" :tx="tx" :actions="actions" :is-double-entry="false" :columns="visibleKeys" /></tbody></table>
    </div>`,
  })

  it('výchozí sada obsahuje Zprávu a picker ji skryje i v řádku', async () => {
    const wrapper = mount(Harness, { attachTo: document.body, global: { stubs: { ...stubs, RowActionsMenu: true } } })
    await flushPromises()
    expect(wrapper.findAll('th').map(th => th.text())).toContain('bank.col_message')
    expect(wrapper.find('td[data-test="tx-message"]').exists()).toBe(true)
    expect(wrapper.findAll('th').map(th => th.text())).not.toContain('bank.counter_account')

    const menuActions = wrapper.getComponent(RowActionsMenu).props('actions') as RowAction[]
    menuActions.find(a => a.key === 'list-view-columns')!.run?.()
    await flushPromises()
    const option = wrapper.findAll('label').find(label => label.text() === 'bank.col_message')!
    await option.get('input[type="checkbox"]').setValue(false)
    await flushPromises()

    expect(pages.value['bank-statement-transactions']?.hidden).toEqual(['message'])
    expect(wrapper.findAll('th').map(th => th.text())).not.toContain('bank.col_message')
    expect(wrapper.find('td[data-test="tx-message"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('bez tabulkového režimu menu Zobrazení volbu sloupců nenabízí', async () => {
    const wrapper = mount(DocumentWorkMenu, {
      props: { page: 'bank-statement', columns: {} as never, tableMode: false },
      global: { stubs: { RowActionsMenu: true } },
    })
    const menuActions = wrapper.getComponent(RowActionsMenu).props('actions') as RowAction[]
    expect(menuActions.some(a => a.key === 'list-view-columns')).toBe(false)
  })
})
