import { payrollApi, type PayrollOnboardingDefaults, type PayrollOfficeOption } from '@/api/payroll'
import { requestSupplierIdNumber } from '@/workspace/supplierContext'

const emptyDefaults: PayrollOnboardingDefaults = { offices: [], default_office_id: null, default_health_insurer_code: null }
const pendingOrLoaded = new Map<number, Promise<PayrollOnboardingDefaults>>()

export function loadPayrollOnboardingDefaults(): Promise<PayrollOnboardingDefaults> {
  const supplierId = requestSupplierIdNumber()
  const existing = pendingOrLoaded.get(supplierId)
  if (existing) return existing

  const loading = Promise.resolve()
    .then(() => payrollApi.onboardingDefaults())
    .catch(() => {
      if (pendingOrLoaded.get(supplierId) === loading) pendingOrLoaded.delete(supplierId)
      return emptyDefaults
    })
  pendingOrLoaded.set(supplierId, loading)
  return loading
}

export function loadPayrollOffices(): Promise<PayrollOfficeOption[]> {
  return loadPayrollOnboardingDefaults().then(defaults => defaults.offices)
}

export function resetPayrollOffices(): void {
  pendingOrLoaded.clear()
}
