import type {
  PayrollAccountOption,
  PayrollEmployerAccounts,
  PayrollInsuranceDetailAccounts,
} from '@/api/payroll'

export type PayrollAccountKey = keyof PayrollEmployerAccounts
export type PayrollAccountError = 'invalid_format' | 'not_found' | 'inactive' | 'wrong_type' | 'wrong_prefix'

export const INSURANCE_ACCOUNT_FALLBACKS: Partial<Record<PayrollAccountKey, PayrollAccountKey>> = {
  employee_social_insurance_credit: 'social_insurance_credit',
  employee_health_insurance_credit: 'health_insurance_credit',
  partner_social_insurance_credit: 'social_insurance_credit',
  partner_health_insurance_credit: 'health_insurance_credit',
  employer_social_insurance_credit: 'social_insurance_credit',
  employer_health_insurance_credit: 'health_insurance_credit',
  employer_social_insurance_debit: 'employer_insurance_debit',
  employer_health_insurance_debit: 'employer_insurance_debit',
} satisfies Record<keyof PayrollInsuranceDetailAccounts, PayrollAccountKey>

export function insuranceAccountPrefix(key: PayrollAccountKey): string {
  if (!INSURANCE_ACCOUNT_FALLBACKS[key]) return ''
  return key.endsWith('_debit') ? '524' : '336'
}

export const PAYROLL_ACCOUNT_TYPES: Record<PayrollAccountKey, PayrollAccountOption['account_type']> = {
  employment_gross_debit: 'expense',
  employment_gross_credit: 'liability',
  partner_gross_debit: 'expense',
  partner_gross_credit: 'liability',
  statutory_gross_debit: 'expense',
  statutory_gross_credit: 'liability',
  statutory_nonpartner_gross_credit: 'liability',
  employer_insurance_debit: 'expense',
  social_insurance_credit: 'liability',
  health_insurance_credit: 'liability',
  employee_social_insurance_credit: 'liability',
  employee_health_insurance_credit: 'liability',
  partner_social_insurance_credit: 'liability',
  partner_health_insurance_credit: 'liability',
  employer_social_insurance_credit: 'liability',
  employer_health_insurance_credit: 'liability',
  employer_social_insurance_debit: 'expense',
  employer_health_insurance_debit: 'expense',
  income_tax_credit: 'liability',
  withholding_tax_credit: 'liability',
  other_deductions_credit: 'liability',
  enforcement_deductions_credit: 'liability',
  // Výnos z paušálu plátce mzdy (§ 270 odst. 2 o. s. ř.) — jediný výnosový klíč.
  enforcement_fee_revenue_credit: 'revenue',
  partner_settlement_credit: 'liability',
  risky_savings_debit: 'expense',
  risky_savings_credit: 'liability',
  // 335 je AKTIVNÍ účet, ne závazkový — přeplatek čisté mzdy je pohledávka za
  // zaměstnancem. Jediný klíč sady, který nabídku filtruje na `asset`.
  employee_receivable_debit: 'asset',
  non_deductible_benefit_debit: 'expense',
  travel_expense_debit: 'expense',
  accident_insurance_debit: 'expense',
  accident_insurance_credit: 'liability',
}

/**
 * Předkontace, které firma smí nechat nenastavené (zrcadlo
 * PayrollAccountingDefaults::NULLABLE_ACCOUNTS). Prázdná hodnota u nich znamená
 * „účtovat jako dřív", ne chybu formuláře.
 */
export const NULLABLE_PAYROLL_ACCOUNT_KEYS: ReadonlySet<PayrollAccountKey> = new Set<PayrollAccountKey>([
  'enforcement_fee_revenue_credit',
  'statutory_nonpartner_gross_credit',
  ...Object.keys(INSURANCE_ACCOUNT_FALLBACKS) as PayrollAccountKey[],
])

export function normalizedPayrollAccountCode(value: string): string {
  return value.trim().toUpperCase()
}

export function payrollAccount(
  accounts: PayrollAccountOption[],
  code: string,
): PayrollAccountOption | undefined {
  const normalized = normalizedPayrollAccountCode(code)
  return accounts.find(account => normalizedPayrollAccountCode(account.account_code) === normalized)
}

export function payrollAccountError(
  accounts: PayrollAccountOption[],
  key: PayrollAccountKey,
  code: string,
): PayrollAccountError | null {
  const normalized = normalizedPayrollAccountCode(code)
  if (normalized === '' && NULLABLE_PAYROLL_ACCOUNT_KEYS.has(key)) return null
  // Analytika je až 13 znaků za syntetikou — stejně jako
  // PayrollAccountCode::isValid() a PayrollEmployerSettingsValidator. Kratší
  // limit {0,7} tady odmítal kódy, které backend i zbytek aplikace berou
  // (a od migrace 1618 je výchozí `336.100` / `336.200`).
  if (!/^[0-9]{3}[.A-Z0-9]{0,13}$/.test(normalized)) return 'invalid_format'

  const account = payrollAccount(accounts, normalized)
  if (!account) return 'not_found'
  if (!account.is_active) return 'inactive'
  if (account.account_type !== PAYROLL_ACCOUNT_TYPES[key]) return 'wrong_type'
  if (!normalized.startsWith(insuranceAccountPrefix(key))) return 'wrong_prefix'
  return null
}

export function payrollAccountOptions(accounts: PayrollAccountOption[], key: PayrollAccountKey) {
  const prefix = insuranceAccountPrefix(key)
  return accounts
    .filter(account => account.is_active && account.account_type === PAYROLL_ACCOUNT_TYPES[key]
      && account.account_code.startsWith(prefix))
    .sort((a, b) => a.account_code.localeCompare(b.account_code))
    .map(account => ({
      value: normalizedPayrollAccountCode(account.account_code),
      label: normalizedPayrollAccountCode(account.account_code),
      secondary: account.name,
    }))
}
