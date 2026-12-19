import { computed, reactive } from 'vue'
import { invoicesApi } from '@/api/invoices'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'

/**
 * Našeptávač dříve použitých popisů položek v editoru vystavené faktury (volba firmy
 * `invoice_item_description_suggest`, migrace 2480). Bez volby se nic nenačítá.
 * Každý řádek má vlastní výsledky a starší rozběhnutý dotaz řádku se zruší.
 */
export function useItemDescriptionSuggestions() {
  const auth = useAuthStore()
  const supplierStore = useSupplierStore()
  const enabled = computed(() => !auth.isClientRole && supplierStore.currentSupplier?.invoice_item_description_suggest === true)
  const suggestions = reactive<Record<number, string[]>>({})
  const pending: Record<number, AbortController> = {}

  async function suggest(rowIndex: number, query: string) {
    if (!enabled.value) return
    pending[rowIndex]?.abort()
    const controller = new AbortController()
    pending[rowIndex] = controller
    try {
      const result = await invoicesApi.itemDescriptions(query, 8, controller.signal)
      if (!controller.signal.aborted) suggestions[rowIndex] = result
    } catch {
      if (!controller.signal.aborted) suggestions[rowIndex] = []
    } finally {
      if (pending[rowIndex] === controller) delete pending[rowIndex]
    }
  }

  return { enabled, suggestions, suggest }
}
