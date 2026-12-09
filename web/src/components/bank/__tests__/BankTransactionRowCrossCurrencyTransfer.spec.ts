import { ref } from 'vue'
import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { BankTransaction } from '@/api/bank'
import type { BankTransactionActions } from '@/composables/useBankTransactionActions'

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

function actions(): BankTransactionActions {
  return {
    canRunDetailAction: () => true,
    expandedSuggestions: ref(new Set()), expandedDocs: ref(new Set()), toggleSuggestion: vi.fn(), toggleDocs: vi.fn(),
    suggestionFor: () => null, reviewingSuggestion: ref(false), acceptTxSuggestion: vi.fn(), rejectTxSuggestion: vi.fn(),
    startMatch: vi.fn(), openCreate: vi.fn(), openRequestDoc: vi.fn(), ignoreTx: vi.fn(), unmatchTx: vi.fn(),
    textDetail: ref(null),
  } as unknown as BankTransactionActions
}

const transferLeg = (crossCurrency: boolean) => ({
  id: 31, statement_id: 9, source: 'statement', amount: 5000, currency: 'EUR', posted_at: '2026-11-30',
  match_status: 'unmatched', ignore_origin: null, notice_superseded: false,
  variable_symbol: null, constant_symbol: null, specific_symbol: null, counterparty_account: 'CZ9322500000001700000006', counterparty_bank: '2250',
  counterparty_name: 'Testovací firma', description: 'Příchozí úhrada', bank_ref: null, matched_invoice_id: null, matched_at: null,
  posting: { status: null, transfer: { direction: 'in', own_account_label: 'Korunový účet', pair: null, cross_currency: crossCurrency } },
}) as unknown as BankTransaction

function mountRow(layout: 'desktop' | 'mobile', row: BankTransaction) {
  return mount(BankTransactionRow, {
    props: { tx: row, actions: actions(), layout, isDoubleEntry: true },
    global: {
      stubs: {
        BankTransactionJournalLink: true, RowActionsMenu: true, PostingStatusBadge: true, WhyChip: true, PostingRowActions: true,
        MatchSuggestionPanel: true, LinkedDocumentsPanel: true, DimensionChips: true, DocumentDimensionsPanel: true,
      },
    },
  })
}

describe('BankTransactionRow: vlastní převod mezi měnami', () => {
  it.each(['desktop', 'mobile'] as const)('ukáže „Převod mezi účty" a výzvu k ručnímu zaúčtování (%s)', async layout => {
    const wrapper = mountRow(layout, transferLeg(true))
    await flushPromises()
    expect(wrapper.get('[data-testid="tx-status-badge"]').text()).toBe('bank.match_status.transfer')
    expect(wrapper.text()).toContain('bank.transfer.cross_currency')
  })

  it('převod ve stejné měně výzvu k ručnímu zaúčtování nemá', async () => {
    const wrapper = mountRow('desktop', transferLeg(false))
    await flushPromises()
    expect(wrapper.get('[data-testid="tx-status-badge"]').text()).toBe('bank.match_status.transfer')
    expect(wrapper.text()).not.toContain('bank.transfer.cross_currency')
  })
})
