import type { OtherItemBankPaymentSplit } from '@/api/otherItems'

export const paymentComponents = [
  { key: 'principal_amount', label: 'principal' },
  { key: 'interest_amount', label: 'interest' },
  { key: 'fee_amount', label: 'fee' },
] as const

export type PaymentComponentInputs = Record<keyof OtherItemBankPaymentSplit, number | string | null>

export function emptyPaymentComponents(): PaymentComponentInputs {
  return { principal_amount: null, interest_amount: null, fee_amount: null }
}

export function parsePaymentComponents(
  input: PaymentComponentInputs, paymentAmount: number, remainingPrincipal: number,
): OtherItemBankPaymentSplit | null {
  const { principal_amount: principal, interest_amount: interest, fee_amount: fee } = input
  if (typeof principal !== 'number' || typeof interest !== 'number' || typeof fee !== 'number') return null
  if (!Number.isFinite(remainingPrincipal)) return null
  const amounts = [principal, interest, fee]
  if (amounts.some(amount => !Number.isFinite(amount) || amount < 0
    || Math.abs(amount * 100 - Math.round(amount * 100)) > 1e-6)) return null
  const total = amounts.reduce((sum, amount) => sum + Math.round(amount * 100), 0)
  if (total <= 0 || total !== Math.round(paymentAmount * 100)
    || Math.round(principal * 100) > Math.round(remainingPrincipal * 100)) return null
  return { principal_amount: principal, interest_amount: interest, fee_amount: fee }
}
