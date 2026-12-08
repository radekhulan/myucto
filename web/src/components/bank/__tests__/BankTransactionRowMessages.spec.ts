import { ref } from 'vue'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { BankTransaction } from '@/api/bank'
import type { BankTransactionActions } from '@/composables/useBankTransactionActions'

const m = vi.hoisted(() => ({
  push: vi.fn(), find: vi.fn(),
  auth: { canRead: (_: string): boolean => true, canWrite: (_: string): boolean => true, isClientRole: false },
}))

vi.mock('@/composables/useWorkspaceNavigation', () => ({ useWorkspaceNavigation: () => ({ openBeside: vi.fn() }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: null, currentSupplierId: 1 }) }))
vi.mock('vue-router', () => ({ useRouter: () => ({ push: m.push }), RouterLink: { props: ['to'], template: '<a><slot /></a>' } }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => m.auth }))
vi.mock('@/composables/useFormat', () => ({ formatDate: (v: string) => v, formatMoney: (v: number) => String(v) }))
vi.mock('@/api/companyMessageContext', () => ({ companyMessageContextApi: { find: m.find } }))

import BankTransactionRow from '@/components/bank/BankTransactionRow.vue'
import RowActionsMenu, { type RowAction } from '@/components/ui/RowActionsMenu.vue'

function actions(): BankTransactionActions {
  return {
    canRunDetailAction: () => true,
    expandedSuggestions: ref(new Set()), expandedDocs: ref(new Set()), toggleSuggestion: vi.fn(), toggleDocs: vi.fn(),
    suggestionFor: () => null, reviewingSuggestion: ref(false), acceptTxSuggestion: vi.fn(), rejectTxSuggestion: vi.fn(),
    startMatch: vi.fn(), openCreate: vi.fn(), openRequestDoc: vi.fn(), ignoreTx: vi.fn(), unmatchTx: vi.fn(),
    textDetail: ref(null),
  } as unknown as BankTransactionActions
}

const tx = () => ({
  id: 17, statement_id: 3, amount: -1210, currency: 'CZK', posted_at: '2026-05-05', match_status: 'unmatched',
  variable_symbol: null, constant_symbol: null, specific_symbol: null, counterparty_account: null, counterparty_bank: null,
  counterparty_name: 'Dodavatel', description: null, bank_ref: null, matched_invoice_id: null, matched_at: null,
}) as unknown as BankTransaction

function mountRow(layout: 'desktop' | 'mobile') {
  return mount(BankTransactionRow, {
    props: { tx: tx(), actions: actions(), layout, isDoubleEntry: true },
    global: {
      stubs: {
        BankTransactionJournalLink: true, RowActionsMenu: true, PostingStatusBadge: true, WhyChip: true, PostingRowActions: true,
        MatchSuggestionPanel: true, LinkedDocumentsPanel: true, DimensionChips: true, DocumentDimensionsPanel: true,
      },
    },
  })
}

function rowActions(wrapper: ReturnType<typeof mountRow>): RowAction[] {
  return (wrapper.findComponent(RowActionsMenu).props('actions') as RowAction[]).filter(a => a.show === undefined || a.show)
}

describe('BankTransactionRow - zprávy k pohybu', () => {
  beforeEach(() => {
    m.push.mockReset()
    m.find.mockReset().mockResolvedValue({ topic_id: null, context: {} })
    m.auth.canRead = () => true
    m.auth.canWrite = () => true
    m.auth.isClientRole = false
  })

  it.each(['desktop', 'mobile'] as const)('ukáže skupinu Zprávy na konci nabídky (%s)', layout => {
    const keys = rowActions(mountRow(layout)).map(a => a.key)
    expect(keys.slice(-2)).toEqual(['context-conversation', 'context-request-reply'])
    const msg = rowActions(mountRow(layout)).filter(a => a.key.startsWith('context-'))
    expect(msg.every(a => a.group === 'company_messages.title' && a.menuOnly)).toBe(true)
  })

  it('Konverzace otevře zprávy s kontextem pohybu, Vyžádat odpověď přidá request_reply', async () => {
    const list = rowActions(mountRow('desktop'))
    list.find(a => a.key === 'context-conversation')!.run!()
    await flushPromises()
    expect(m.find).toHaveBeenCalledWith('bank_transaction', 17)
    expect(m.push.mock.calls[0][0].query).toMatchObject({ context_type: 'bank_transaction', context_id: '17', request_reply: undefined })
    list.find(a => a.key === 'context-request-reply')!.run!()
    await flushPromises()
    expect(m.push.mock.calls[1][0].query).toMatchObject({ context_type: 'bank_transaction', request_reply: '1' })
  })

  it('Vyžádat odpověď chybí klientovi i bez zápisu, bez čtení zpráv chybí obojí', () => {
    m.auth.isClientRole = true
    expect(rowActions(mountRow('desktop')).map(a => a.key)).toContain('context-conversation')
    expect(rowActions(mountRow('desktop')).map(a => a.key)).not.toContain('context-request-reply')
    m.auth.isClientRole = false
    m.auth.canRead = (p: string) => p !== 'documents.messages'
    expect(rowActions(mountRow('desktop')).map(a => a.key)).not.toContain('context-conversation')
  })
})
