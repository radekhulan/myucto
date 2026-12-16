import { computed, shallowRef, watch, type Ref } from 'vue'

export interface SelectionAmount {
  currency: string
  without_vat: number
  with_vat: number
}

export type SelectionTotal = SelectionAmount

/**
 * Součet vybraných dokladů za každou měnu zvlášť. Sčítá se v haléřích, aby se
 * u stovek řádků nenasčítala chyba plovoucí čárky. Řádek, který do součtu
 * nepatří (storno), vrátí z `amount` null.
 */
export function selectionTotals<T>(rows: readonly T[], amount: (row: T) => SelectionAmount | null): SelectionTotal[] {
  const byCurrency = new Map<string, { without: number; with: number }>()
  for (const row of rows) {
    const value = amount(row)
    if (!value) continue
    const sum = byCurrency.get(value.currency) ?? { without: 0, with: 0 }
    sum.without += Math.round(Number(value.without_vat || 0) * 100)
    sum.with += Math.round(Number(value.with_vat || 0) * 100)
    byCurrency.set(value.currency, sum)
  }
  return [...byCurrency.entries()].map(([currency, sum]) => ({
    currency, without_vat: sum.without / 100, with_vat: sum.with / 100,
  }))
}

/**
 * Snímky vybraných řádků podle id. Výběr přežije filtr, hledání i přenačtení
 * seznamu, takže vybraný doklad už nemusí být mezi načtenými řádky. Součet
 * výběru pak vychází z posledního známého stavu řádku; čerstvě načtený řádek
 * snímek přepíše, odznačený se zahodí.
 */
export function useSelectedRowSnapshots<T extends { id: number }>(selectedIds: Ref<number[]>, loadedRows: () => readonly T[]) {
  const snapshots = shallowRef(new Map<number, T>())
  watch(() => [selectedIds.value.slice(), loadedRows()] as const, ([ids, rows]) => {
    const fresh = new Map(rows.map(row => [row.id, row]))
    const next = new Map<number, T>()
    for (const id of ids) {
      const row = fresh.get(id) ?? snapshots.value.get(id)
      if (row) next.set(id, row)
    }
    snapshots.value = next
  }, { immediate: true })
  return computed(() => [...snapshots.value.values()])
}
