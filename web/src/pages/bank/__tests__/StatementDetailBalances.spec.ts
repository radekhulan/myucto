import source from '@/pages/bank/StatementDetail.vue?raw'
import { runInNewContext } from 'node:vm'
import ts from 'typescript'
import { computed, ref } from 'vue'
import { describe, expect, it } from 'vitest'
import type { BankStatementDetail } from '@/api/bank'
import { statementClosingBalance } from '@/utils/bankStatement'

function balances(statement: Partial<BankStatementDetail>) {
  const code = ts.transpileModule(
    source.slice(source.indexOf('const confirmedPeriod'), source.indexOf('const loading =')),
    { compilerOptions: { target: ts.ScriptTarget.ES2022 } },
  ).outputText
  return runInNewContext(`${code}\n({ opening: openingBalance.value, closing: closingBalance.value, month: confirmedPeriod.value })`, {
    computed, statement: ref(statement), statementClosingBalance,
  })
}

describe('zůstatky v detailu výpisu', () => {
  const month = { status: 'confirmed' as const, opening: 100, closing: 150, credit: 70, debit: 20 }

  it.each(['gpc', 'bank_api'] as const)('u běžného výpisu %s ponechá hodnoty původního výpisu', source => {
    expect(balances({ source, prev_balance: 110, curr_balance: 149, balance_calculation: month }))
      .toEqual({ opening: 110, closing: 149, month: null })
  })

  it('u souhrnného GPC nahradí hodnoty jen údaji z ověřeného měsíčního PDF', () => {
    const aggregate = { source: 'gpc' as const, statement_number: '000', prev_balance: 900 }
    expect(balances({ ...aggregate, balance_calculation: month })).toEqual({ opening: 900, closing: 150, month: null })

    const verified = { ...month, fio_month_verified: true }
    expect(balances({ ...aggregate, curr_balance: null, balance_calculation: verified }))
      .toEqual({ opening: 100, closing: 150, month: verified })
  })
})
