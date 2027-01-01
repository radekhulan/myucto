import { computed, ref, watch, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { BANK_BATCH_MATCH_LIMIT, type BankTransaction } from '@/api/bank'
import { bulkActionsApi } from '@/api/bulkActions'
import { useListBulkActions } from '@/components/bulk/useListBulkActions'
import { useAuthStore } from '@/stores/auth'

/**
 * Výběr pohybů, oprava variabilního symbolu a hromadné párování. Sdílí ho „Všechny pohyby",
 * „K zaúčtování" i detail výpisu; lištu a dialogy kreslí BankMovementBulkActions.vue.
 *
 * Tabulky pohybů nepoužívají useAdaptiveTableRows (žádné ovládací buňky na krajích), takže
 * zaškrtávátko má vlastní úzký první sloupec jako ostatní seznamy s výběrem.
 */
export function useBankMovementSelection(options: {
  items: Ref<BankTransaction[]>
  total: Ref<number>
  /** Rozbalený souhrn počítá i z výběru, proto jde vybrat každý řádek. */
  summaryOpen: Ref<boolean>
  listQuery: () => Record<string, unknown>
  batchMatch: () => boolean
  /** Hromadné změny (oprava VS); výchozí ano, o právu rozhoduje server. */
  bulkActions?: () => boolean
}) {
  const { t } = useI18n()
  const auth = useAuthStore()
  const { items } = options
  const selectedIds = ref<number[]>([])
  const bulk = useListBulkActions({ target: 'bank_transaction', selectedIds, listQuery: options.listQuery, total: options.total })
  /** Výběr a položku v „…" ukáže jen server: oprava VS potřebuje hromadné změny i párování pohybů. */
  const bulkAllowed = ref(false)
  const bulkAvailable = computed(() => bulkAllowed.value && (options.bulkActions?.() ?? true))
  const canBatchMatch = computed(() => options.batchMatch() && !auth.isClientRole && auth.canRead('bank') && auth.canWrite('bank.match')
    && (auth.canRead('invoices') || auth.canRead('purchase_invoices')))
  const batchMatchIds = ref<number[] | null>(null)

  function isBatchMatchable(tx: BankTransaction) {
    return tx.source === 'statement' && tx.match_status === 'unmatched' && tx.match_available !== false
      && !tx.resolution && !tx.posting?.payroll_matched && !tx.posting?.transfer
      && !tx.matched_other_items?.length && !tx.matched_membership_claims?.length
      && tx.amount !== 0 && auth.canRead(tx.amount > 0 ? 'invoices' : 'purchase_invoices')
  }
  const selectableItems = computed(() => bulkAvailable.value || options.summaryOpen.value ? items.value : items.value.filter(isBatchMatchable))
  const showSelection = computed(() => options.summaryOpen.value || bulkAvailable.value || (canBatchMatch.value && selectableItems.value.length > 0))
  const batchSelectionError = computed(() => {
    const ids = new Set(selectedIds.value)
    const selected = items.value.filter(tx => ids.has(tx.id))
    if (selected.length < 2) return t('bank.batch_match.needs_multiple')
    if (selected.length > BANK_BATCH_MATCH_LIMIT) return t('bank.batch_match.limit', { limit: BANK_BATCH_MATCH_LIMIT })
    if (selected.some(tx => !isBatchMatchable(tx)) || new Set(selected.map(tx => Math.sign(tx.amount))).size > 1) {
      return t('bank.batch_match.incompatible_selection')
    }
    if (new Set(selected.map(tx => tx.currency?.toUpperCase() ?? 'CZK')).size > 1) return t('bank.batch_match.currency')
    return ''
  })
  function openBatchMatch() {
    if (canBatchMatch.value && selectedIds.value.length > 1 && !batchSelectionError.value) {
      batchMatchIds.value = [...selectedIds.value]
    }
  }
  function closeBatchMatch() {
    batchMatchIds.value = null
  }
  watch(canBatchMatch, allowed => { if (!allowed) closeBatchMatch() })

  let bulkGeneration = 0
  async function loadBulkAvailability() {
    const generation = ++bulkGeneration
    try {
      if (!bulk.canUse.value) { bulkAllowed.value = false; return }
      const status = await bulkActionsApi.status('bank_transaction')
      if (generation !== bulkGeneration) return
      bulkAllowed.value = status.operations.some(o => o.key === 'set_variable_symbol' && o.available)
    } catch {
      if (generation === bulkGeneration) bulkAllowed.value = false
    }
  }

  const allLoadedSelected = computed(() => selectableItems.value.length > 0 && selectableItems.value.every(tx => selectedIds.value.includes(tx.id)))
  function toggleSelected(id: number) {
    selectedIds.value = selectedIds.value.includes(id)
      ? selectedIds.value.filter(x => x !== id)
      : [...selectedIds.value, id]
  }
  function toggleAllLoaded() {
    selectedIds.value = allLoadedSelected.value ? [] : selectableItems.value.map(tx => tx.id)
  }
  function selectionDisabled(tx: BankTransaction): boolean {
    return !options.summaryOpen.value && !bulkAvailable.value && !isBatchMatchable(tx)
  }
  /** Po novém načtení seznamu: filtr výběr zruší, tiché obnovení jen vyřadí pohyby, které zmizely. */
  function syncSelection(keep: boolean) {
    const loaded = new Set(items.value.map(tx => tx.id))
    selectedIds.value = keep ? selectedIds.value.filter(id => loaded.has(id)) : []
  }

  return {
    selectedIds, bulk, bulkAvailable, canBatchMatch, batchMatchIds, batchSelectionError, showSelection, allLoadedSelected,
    isBatchMatchable, selectionDisabled, toggleSelected, toggleAllLoaded, syncSelection, openBatchMatch, closeBatchMatch, loadBulkAvailability,
  }
}

export type BankMovementSelection = ReturnType<typeof useBankMovementSelection>
