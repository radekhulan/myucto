/** Hranice částek přiznání, stejné jako na serveru (StorableAmount, TaxReturnService). */
const MAX_AMOUNT = 1_000_000_000_000
const MAX_ADVANCE = 999_999_999_999.99
const MAX_EMPLOYEES = 1_000_000

/** `signed` smí být záporná: poslední známý daňový bonus se u DPFO uvádí se záporným znaménkem (ř. 78). */
export type AmountKind = 'amount' | 'loss' | 'withholding' | 'income' | 'expense' | 'signed' | 'employees' | 'advance' | 'percent' | 'appendix' | 'appendix_signed'

const RETURN_FIELDS: Record<'po' | 'fo', Record<string, AmountKind>> = {
  po: {
    loss_carryforward: 'loss', donations: 'amount', rnd_deduction: 'amount', education_deduction: 'amount',
    disabled_employees_avg: 'employees', disabled_employees_severe_avg: 'employees', stopped_execution_credit: 'amount', tax_paid_advances: 'amount',
    general_partner_share_pct: 'percent', partner_education: 'appendix', partner_rnd: 'appendix', partner_credits: 'appendix', foreign_tax_full: 'appendix',
  },
  fo: {
    's6_employment.income': 'amount', 's6_employment.withholding': 'withholding', 's8_capital.base': 'amount',
    's9_rental.income': 'income', 's9_rental.expenses': 'expense', s16a_separate_base: 'amount', loss_carryforward: 'loss',
    tax_paid_advances: 'amount', social_paid_advances: 'amount', health_paid_advances: 'amount', s7_payroll_gross: 'amount',
  },
}

/** Částky formuláře podle druhu přiznání, cesta ve vstupech => druh. */
export function returnAmountFields(type: 'po' | 'fo', variant: string): Record<string, AmountKind> {
  if (variant !== 'dodatecne') return RETURN_FIELDS[type]
  return { ...RETURN_FIELDS[type], ...(type === 'po' ? { last_known_tax: 'amount', last_known_loss: 'loss' } : { last_known_tax: 'signed' }) }
}

/** Částky v řádcích seznamů, seznam => pole => druh. Vyňatý příjem smí být záporný, je-li to ztráta stálé provozovny. */
export const RETURN_ROW_FIELDS: Record<'po' | 'fo', Record<string, Record<string, AmountKind>>> = {
  po: {
    foreign_exempt_items: { amount: 'appendix_signed' },
    foreign_tax_states: { income: 'appendix', expenses: 'appendix', tax: 'appendix' },
    separate_base_items: { amount: 'appendix', acquisition_cost: 'appendix', foreign_tax: 'appendix' },
  },
  fo: { s10_items: { income: 'income', expenses: 'expense' } },
}

/** Klíč důvodu, proč server částku neuloží, nebo ''. Částka zaokrouhlená na 0,00 záporná není. */
export function amountProblem(kind: AmountKind, value: unknown, unreadable = false): string {
  const amount = Number(value)
  if (kind === 'employees') return unreadable || amount < 0 || amount > MAX_EMPLOYEES ? 'taxReturn.amount_error.employees' : ''
  if (kind === 'percent') return unreadable || amount < 0 || amount > 100 ? 'taxReturn.amount_error.percent' : ''
  if (unreadable) return 'taxReturn.item_error.not_number'
  // Horní mez příloh hlídá server vlastní hláškou.
  if (kind === 'appendix_signed') return ''
  if (kind === 'appendix') return amount < 0 ? 'taxReturn.amount_error.negative_amount' : ''
  if (amount <= -0.005 && kind !== 'signed') {
    return `taxReturn.amount_error.negative_${kind === 'advance' ? 'amount' : kind}`
  }
  if (kind === 'advance') return amount >= MAX_ADVANCE + 0.005 ? 'taxReturn.amount_error.too_large_advance' : ''
  return Math.abs(amount) >= MAX_AMOUNT + 0.005 ? 'taxReturn.amount_error.too_large' : ''
}
