import { loadPayrollOnboardingDefaults, resetPayrollOffices } from './usePayrollOffices'

export function loadDefaultHealthInsurerCode(): Promise<string | null> {
  return loadPayrollOnboardingDefaults().then(defaults => defaults.default_health_insurer_code)
}

export const resetDefaultHealthInsurerCode = resetPayrollOffices
