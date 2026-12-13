import { shallowMount } from '@vue/test-utils'
import { ref } from 'vue'
import { describe, expect, it, vi } from 'vitest'
import type { BankTransaction } from '@/api/bank'
import type { BankTransactionActions } from '@/composables/useBankTransactionActions'
import BankMovementWorkForm from '../BankMovementWorkForm.vue'
import BankTransactionRow from '../BankTransactionRow.vue'
import BankMatchModal from '../BankMatchModal.vue'
import { bankAppearanceKey } from '../bankAppearance'

const transaction = { id: 21, statement_id: 7, amount: -300, currency: null } as BankTransaction

function mountForm(inStatement = false) {
  return shallowMount(BankMovementWorkForm, {
    props: {
      transaction, inStatement, isDoubleEntry: true,
      fallbackCurrency: inStatement ? 'EUR' : undefined,
      actions: { matchingTx: ref(null), closeMatch: vi.fn() } as unknown as BankTransactionActions,
    },
    global: { provide: { [bankAppearanceKey as symbol]: { density: ref('compact') } } },
  })
}

describe('BankMovementWorkForm', () => {
  it('použije měnu výpisu v řádku i párování a předá zaúčtování rodiči', () => {
    const form = mountForm(true)
    const row = form.getComponent(BankTransactionRow)
    expect(row.props('fallbackCurrency')).toBe('EUR')
    expect(row.props('showStatementLink')).toBe(false)
    expect(row.props('showAccount')).toBe(false)
    expect(form.getComponent(BankMatchModal).props('fallbackCurrency')).toBe('EUR')
    expect(form.find('[data-test="document-density-toggle"]').exists()).toBe(false)
    const posted = { result: { journal_entry_id: 44, document_no: '2026-44' }, debit: '518', credit: '221.100' }
    row.vm.$emit('posted', posted, transaction)
    row.vm.$emit('changed')
    expect(form.emitted('posted')).toEqual([[posted, transaction]])
    expect(form.emitted('changed')).toEqual([[]])
    form.unmount()
  })

  it('ve všech pohybech zachová účet a odkaz na výpis, vzhled je v menu Zobrazení', () => {
    const form = mountForm()
    const row = form.getComponent(BankTransactionRow)
    expect(row.props('fallbackCurrency')).toBe('CZK')
    expect(row.props('showStatementLink')).toBe(true)
    expect(row.props('showAccount')).toBe(true)
    expect(form.find('[data-test="document-density-toggle"]').exists()).toBe(false)
    form.unmount()
  })
})
