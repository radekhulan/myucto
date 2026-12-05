import { ref, shallowRef, watch } from 'vue'
import { accountingApi, type ChartAccount } from '@/api/accounting'

export function useChartAccountsForDate(date: () => string | null, supplierId: () => number) {
  const accounts = shallowRef<ChartAccount[]>([])
  const loading = ref(false)
  const failed = ref(false)
  const retryCount = ref(0)

  watch([date, supplierId, retryCount], async ([asOf, id], _, onCleanup) => {
    accounts.value = []
    failed.value = false
    loading.value = !!asOf
    if (!asOf) return

    let current = true
    onCleanup(() => { current = false })
    try {
      const result = await accountingApi.listAccounts({ asOf, supplierId: id })
      if (current) accounts.value = result
    } catch {
      if (current) failed.value = true
    } finally {
      if (current) loading.value = false
    }
  }, { immediate: true })

  return { accounts, loading, failed, retry: () => { retryCount.value += 1 } }
}
