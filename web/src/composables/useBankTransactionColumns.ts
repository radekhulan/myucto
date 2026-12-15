import { computed } from 'vue'
import { useTablePrefs } from '@/composables/useTablePrefs'
import { useColumnDrag } from '@/composables/useColumnDrag'
import { bankTransactionColumns, type BankTransactionColumnKey } from '@/components/bank/bankTransactionColumns'

/** Volba a pořadí sloupců (sdílené uživatelské preference jako ostatní seznamy). */
export function useBankTransactionColumns(pageKey: string, options: { account?: () => boolean; counterAccount: () => boolean }) {
  const tbl = useTablePrefs(pageKey, bankTransactionColumns(options))
  const columnDrag = useColumnDrag(tbl)
  const visibleKeys = computed(() => tbl.orderedColumns.value
    .filter(column => tbl.isVisible(column.key))
    .map(column => column.key as BankTransactionColumnKey))
  const labelKey = (key: string) => tbl.columns.find(column => column.key === key)?.labelKey ?? key
  return { tbl, columnDrag, visibleKeys, labelKey }
}
