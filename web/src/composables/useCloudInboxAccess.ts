import { computed } from 'vue'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'

export function useCloudInboxAccess() {
  const auth = useAuthStore()
  const suppliers = useSupplierStore()

  const available = computed(() => {
    const license = auth.license
    const supplier = suppliers.currentSupplier
    return license?.commercial_features === true && (license.state === 'active' || license.state === 'overage')
      && supplier?.accounting_enabled === true && supplier.accounting_mode === 'double_entry'
  })
  const canManageStaff = computed(() => auth.isCompanyAdminRole
    && auth.canWrite('settings.company.write') && auth.canRead('documents.inbox'))
  const canManagePortal = computed(() => auth.canWrite('documents.submit')
    && (auth.isClientRole ? auth.canWrite('documents.cloud_settings') : canManageStaff.value))

  return { available, canManageStaff, canManagePortal }
}
