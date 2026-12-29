import { computed, onBeforeUnmount, ref } from 'vue'
import { apiErrorMessage } from '@/api/errors'
import { useSupplierStore } from '@/stores/supplier'

const MAX_BATCH = 200

export function usePayrollRegistrationBatch() {
  const supplier = useSupplierStore()
  const supplierId = computed(() => supplier.currentSupplierId)
  const busy = ref(false)
  const loading = ref(true)
  const loaded = ref(false)
  const error = ref('')
  const success = ref('')
  const selected = ref<number[]>([])
  let scope = 0
  let loadSequence = 0

  function reset() {
    scope++
    loadSequence++
    busy.value = false
    loaded.value = false
    selected.value = []
    success.value = ''
    error.value = ''
  }
  onBeforeUnmount(reset)

  async function loadCandidates<T>(request: () => Promise<T>, apply: (data: T) => void, failure: string) {
    const sequence = ++loadSequence
    loading.value = true
    loaded.value = false
    error.value = ''
    try {
      const data = await request()
      if (sequence !== loadSequence) return
      apply(data)
      loaded.value = true
    } catch (exception) {
      if (sequence === loadSequence) error.value = apiErrorMessage(exception, failure)
    } finally {
      if (sequence === loadSequence) loading.value = false
    }
  }

  async function runBatches<T extends { results: { employment_id: number, status: string }[] }>(
    ids: number[],
    request: (batch: number[]) => Promise<T>,
    apply: (response: T) => void,
    reload: () => Promise<void>,
    failure: string,
  ) {
    const currentScope = scope
    const uniqueIds = [...new Set(ids)]
    busy.value = true
    error.value = ''
    success.value = ''
    let problem = ''
    try {
      for (let offset = 0; offset < uniqueIds.length; offset += MAX_BATCH) {
        const batch = uniqueIds.slice(offset, offset + MAX_BATCH)
        const response = await request(batch)
        if (scope !== currentScope) return
        const returned = new Set(response.results.map(result => result.employment_id))
        if (response.results.length !== batch.length || batch.some(id => !returned.has(id))) {
          problem = failure
          break
        }
        apply(response)
        const prepared = new Set(response.results.filter(result => result.status === 'prepared').map(result => result.employment_id))
        selected.value = selected.value.filter(id => !prepared.has(id))
      }
    } catch (exception) {
      problem = apiErrorMessage(exception, failure)
    }
    if (scope !== currentScope) return
    await reload()
    if (scope !== currentScope) return
    if (problem) error.value = [problem, error.value].filter(Boolean).join(' ')
    busy.value = false
  }

  return { supplierId, busy, loading, loaded, error, success, selected, reset, loadCandidates, runBatches }
}
