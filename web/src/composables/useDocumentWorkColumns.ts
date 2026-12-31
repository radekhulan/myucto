import { computed } from 'vue'
import { useTablePrefs, type ColumnDef, type TablePrefsCtrl } from '@/composables/useTablePrefs'
import { getPagePrefs, patchPagePrefs } from '@/composables/useUserPrefs'

const OWN_COLUMNS = 'own_columns'

export function documentWorkPageKey(page: string): string {
  return `document-work.${page}`
}

export interface DocumentWorkColumns extends TablePrefsCtrl {
  /** Textový sloupec, který vyplní zbylou šířku a delší text zkrátí. */
  flexible: string
}

/**
 * Sloupce seznamu vedle formuláře. Výchozí je úzký výběr `defaults`, který se vejde bez vodorovného
 * posouvání. První změna ho převezme jako vlastní; hlavní tabulku neovlivní nikdy.
 */
export function useDocumentWorkColumns(page: string, table: TablePrefsCtrl, defaults: string[], flexible: string): DocumentWorkColumns {
  const pageKey = documentWorkPageKey(page)
  const stored = getPagePrefs(pageKey)
  const split = useTablePrefs(pageKey, table.columns)
  const own = computed(() => stored.value.options?.[OWN_COLUMNS] === true)
  const defaultOrder = computed(() => [
    ...defaults.flatMap(key => table.columns.filter(column => column.key === key)),
    ...table.columns.filter(column => !defaults.includes(column.key)),
  ])
  const defaultKeys = () => defaultOrder.value.map(column => column.key)
  const isDefault = (column: ColumnDef) => column.available?.() !== false && (column.required === true || defaults.includes(column.key))

  function adopt(): void {
    if (own.value) return
    // Sloupec, který firma teď nemá (např. dimenze), se neukládá jako skrytý.
    const offered = table.columns.filter(column => !column.required && column.available?.() !== false)
    patchPagePrefs(pageKey, {
      hidden: offered.filter(column => !isDefault(column)).map(column => column.key),
      shown: offered.filter(column => column.defaultHidden && isDefault(column)).map(column => column.key),
      column_order: defaultKeys(),
      options: { ...stored.value.options, [OWN_COLUMNS]: true },
    })
  }

  return {
    ...split,
    flexible,
    orderedColumns: computed(() => own.value ? split.orderedColumns.value : defaultOrder.value),
    isVisible: key => own.value ? split.isVisible(key) : defaultOrder.value.some(column => column.key === key && isDefault(column)),
    toggleColumn(key) { adopt(); split.toggleColumn(key) },
    setVisibleColumns(keys) { adopt(); split.setVisibleColumns(keys) },
    moveColumn(source, target, after) { adopt(); split.moveColumn(source, target, after) },
    resetColumnOrder() { if (own.value) patchPagePrefs(pageKey, { column_order: defaultKeys() }) },
    resetColumns() {
      patchPagePrefs(pageKey, { hidden: null, shown: null, column_order: null, options: { ...stored.value.options, [OWN_COLUMNS]: false } })
    },
  }
}

export function visibleColumns(ctrl: TablePrefsCtrl): ColumnDef[] {
  return ctrl.orderedColumns.value.filter(column => ctrl.isVisible(column.key))
}
