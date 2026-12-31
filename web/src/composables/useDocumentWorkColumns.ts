import { computed } from 'vue'
import { useTablePrefs, type ColumnDef, type TablePrefsCtrl } from '@/composables/useTablePrefs'
import { getPagePrefs, patchPagePrefs } from '@/composables/useUserPrefs'

const OWN_COLUMNS = 'own_columns'

export function documentWorkPageKey(page: string): string {
  return `document-work.${page}`
}

/**
 * Sloupce seznamu vedle formuláře. Dokud je uživatel v tomto zobrazení nezmění, platí výběr
 * a pořadí z hlavní tabulky. První změna je převezme jako vlastní a tabulku už neovlivní.
 */
export function useDocumentWorkColumns(page: string, table: TablePrefsCtrl): TablePrefsCtrl {
  const pageKey = documentWorkPageKey(page)
  const stored = getPagePrefs(pageKey)
  const split = useTablePrefs(pageKey, table.columns)
  const own = computed(() => stored.value.options?.[OWN_COLUMNS] === true)
  const active = computed(() => own.value ? split : table)
  const tableOrder = () => table.orderedColumns.value.map(column => column.key)

  function adopt(): void {
    if (own.value) return
    // Sloupec, který firma teď nemá (např. dimenze), se neukládá jako skrytý.
    const offered = table.columns.filter(column => !column.required && column.available?.() !== false)
    patchPagePrefs(pageKey, {
      hidden: offered.filter(column => !table.isVisible(column.key)).map(column => column.key),
      shown: offered.filter(column => column.defaultHidden && table.isVisible(column.key)).map(column => column.key),
      column_order: tableOrder(),
      options: { ...stored.value.options, [OWN_COLUMNS]: true },
    })
  }

  return {
    ...split,
    orderedColumns: computed(() => active.value.orderedColumns.value),
    isVisible: key => active.value.isVisible(key),
    toggleColumn(key) { adopt(); split.toggleColumn(key) },
    setVisibleColumns(keys) { adopt(); split.setVisibleColumns(keys) },
    moveColumn(source, target, after) { adopt(); split.moveColumn(source, target, after) },
    resetColumnOrder() { if (own.value) patchPagePrefs(pageKey, { column_order: tableOrder() }) },
    resetColumns() {
      patchPagePrefs(pageKey, { hidden: null, shown: null, column_order: null, options: { ...stored.value.options, [OWN_COLUMNS]: false } })
    },
  }
}

export function visibleColumns(ctrl: TablePrefsCtrl): ColumnDef[] {
  return ctrl.orderedColumns.value.filter(column => ctrl.isVisible(column.key))
}
