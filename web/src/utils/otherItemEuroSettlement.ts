import type { MatchCandidate } from '@/api/bank'
import type { OtherItemBankMatchPayload, OtherItemEuroSettlementPart } from '@/api/otherItems'
import { emptyPaymentComponents, type PaymentComponentInputs } from '@/utils/otherItemPaymentSplit'

/** Nejvýš tolik položek jde uhradit jedním pohybem (server přijme 1 + 49). */
export const EURO_SETTLEMENT_MAX_ITEMS = 50

/** Položka nabízená k úhradě pohybem: zbývá zaplatit v EUR a jaké složky připouští. */
export interface EuroSettlementSeed {
  itemId: number
  label: string
  /** Kolik v EUR zbývá zaplatit. */
  payable: number
  /** Zůstatek jistiny v EUR (horní mez jistiny ve složkách); výchozí je `payable`. */
  principalRemaining?: number
  requiresComponents: boolean
  allowsComponents: boolean
}

export interface EuroSettlementRow extends EuroSettlementSeed {
  amount: number | string | null
  split: boolean
  components: PaymentComponentInputs
}

export type EuroSettlementRowError = 'amount_invalid' | 'amount_over_remaining' | 'components_invalid'

export interface EuroSettlementEvaluation {
  valid: boolean
  /** Tělo požadavku pro první položku; undefined = eurový pohyb celý jedné položce bez složek. */
  payload: OtherItemBankMatchPayload | undefined
  totalEur: number
  /** Kč za 1 EUR u korunového pohybu (banka měnu převedla), jinak null. */
  impliedRate: number | null
  /** Kolik EUR z eurového pohybu zbývá rozdělit (záporné = přebývá), u korunového null. */
  unallocatedEur: number | null
  rowErrors: Array<EuroSettlementRowError | null>
}

const cents = (value: number) => Math.round(value * 100)
const isCents = (value: number) => Number.isFinite(value) && Math.abs(value * 100 - Math.round(value * 100)) <= 1e-6

export function seedFromCandidate(candidate: MatchCandidate): EuroSettlementSeed {
  return {
    itemId: candidate.id,
    label: candidate.ref || `#${candidate.id}`,
    payable: Math.max(0, Number(candidate.amount) || 0),
    requiresComponents: !!candidate.requires_payment_components,
    allowsComponents: !!(candidate.allows_payment_components ?? candidate.requires_payment_components),
  }
}

/** Řádek s předvyplněnou částkou: u eurového pohybu nejvýš to, co z něj ještě zbývá. */
export function settlementRow(seed: EuroSettlementSeed, available: number | null): EuroSettlementRow {
  const prefill = available === null ? seed.payable : Math.min(seed.payable, Math.max(0, available))
  return {
    ...seed,
    amount: prefill > 0 ? Math.round(prefill * 100) / 100 : null,
    split: seed.requiresComponents,
    components: emptyPaymentComponents(),
  }
}

function componentPart(row: EuroSettlementRow): { cents: number; split: Required<Pick<OtherItemEuroSettlementPart, 'principal_amount' | 'interest_amount' | 'fee_amount'>> } | null {
  const { principal_amount: principal, interest_amount: interest, fee_amount: fee } = row.components
  if (typeof principal !== 'number' || typeof interest !== 'number' || typeof fee !== 'number') return null
  if ([principal, interest, fee].some(value => !isCents(value) || value < 0)) return null
  const total = cents(principal) + cents(interest) + cents(fee)
  if (total <= 0 || cents(principal) > cents(row.principalRemaining ?? row.payable)) return null
  return { cents: total, split: { principal_amount: principal, interest_amount: interest, fee_amount: fee } }
}

/**
 * Ověří rozdělení pohybu mezi EUR položky a sestaví tělo požadavku. Eurový pohyb musí jít
 * celý (součet = pohyb), korunový pohyb hradí zadané EUR a z něj plyne kurz banky.
 */
export function evaluateEuroSettlement(rows: EuroSettlementRow[], txAmount: number, txCurrency: string): EuroSettlementEvaluation {
  const euroTx = txCurrency.toUpperCase() === 'EUR'
  const txCents = cents(Math.abs(txAmount))
  const rowErrors: Array<EuroSettlementRowError | null> = []
  const parts: OtherItemEuroSettlementPart[] = []
  let total = 0
  for (const row of rows) {
    if (row.split || row.requiresComponents) {
      const part = row.allowsComponents || row.requiresComponents ? componentPart(row) : null
      rowErrors.push(part ? null : 'components_invalid')
      if (part) { total += part.cents; parts.push({ other_item_id: row.itemId, ...part.split }) }
      continue
    }
    const amount = typeof row.amount === 'number' ? row.amount : Number.NaN
    if (!isCents(amount) || amount <= 0) { rowErrors.push('amount_invalid'); continue }
    if (cents(amount) > cents(row.payable)) { rowErrors.push('amount_over_remaining'); continue }
    rowErrors.push(null)
    total += cents(amount)
    parts.push({ other_item_id: row.itemId, foreign_amount: amount })
  }
  const unallocatedEur = euroTx ? (txCents - total) / 100 : null
  const impliedRate = !euroTx && total > 0 ? Math.round(txCents / total * 1000) / 1000 : null
  const valid = rows.length > 0 && rows.length <= EURO_SETTLEMENT_MAX_ITEMS && txCents > 0
    && rowErrors.every(error => error === null) && total > 0 && (!euroTx || total === txCents)
  if (!valid) return { valid, payload: undefined, totalEur: total / 100, impliedRate, unallocatedEur, rowErrors }
  const [first, ...others] = parts
  const payload: OtherItemBankMatchPayload = {}
  if (first.principal_amount !== undefined) {
    payload.principal_amount = first.principal_amount
    payload.interest_amount = first.interest_amount
    payload.fee_amount = first.fee_amount
  } else if (!euroTx || others.length > 0) {
    // Jediná položka eurového pohybu dostane celý pohyb, částku server nechce.
    payload.foreign_amount = first.foreign_amount
  }
  if (others.length) payload.items = others
  return { valid, payload: Object.keys(payload).length ? payload : undefined, totalEur: total / 100, impliedRate, unallocatedEur, rowErrors }
}
