import { computed, onMounted, ref, type ComputedRef, type Ref } from 'vue'
import { accountingApi } from '@/api/accounting'
import { useSupplierStore } from '@/stores/supplier'
import { compareFiscalPeriods } from '@/utils/accountingPeriod'

/**
 * Nabídka roků doplněná o druhá období téhož roku (2026/2). Běžná firma žádné nemá a nabídka zůstane beze změny.
 */
export function useFiscalYearParts(years: Ref<number[]> | ComputedRef<number[]>): ComputedRef<number[]> {
  const parts = ref<number[]>([])
  const supplierStore = useSupplierStore()
  onMounted(async () => {
    if (supplierStore.currentSupplier?.accounting_mode !== 'double_entry') return
    try {
      parts.value = (await accountingApi.listPeriods()).map(p => p.fiscal_year).filter(key => key > 9999)
    } catch { /* bez práva k obdobím zůstanou samotné roky */ }
  })
  return computed(() => [...new Set([...years.value, ...parts.value])].sort((a, b) => compareFiscalPeriods(b, a)))
}
