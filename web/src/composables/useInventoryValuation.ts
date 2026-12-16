import { ref } from 'vue'
import { useTablePrefs } from '@/composables/useTablePrefs'
import { ensurePrefsLoaded } from '@/composables/useUserPrefs'
import { useDisplayPrefs } from '@/composables/useDisplayPrefs'

/**
 * Volba výkazů „průběžné ocenění zásob" (sklad způsobem B: zásoby k rozvahovému dni ze skladové
 * evidence, jako by proběhl krok uzávěrky Zásoby, mimo deník). Nezávislá na průběžném časovém
 * rozlišení. Zapamatuje se jako lepkavý přepínač pohledu v preferencích uživatele a sdílí ji
 * výsledovka v obou členěních, rozvaha i měsíční přehled. Přepínač stránka ukáže, jen když
 * výkaz vrátí `inventory_valuation` (firmě se volba nabízí). Dokud uživatel přepínač na výkazu
 * nepřepnul, platí stav z Předvoleb zobrazení.
 */
export function useInventoryValuation() {
  const prefs = useTablePrefs('financial_statements', [])
  const display = useDisplayPrefs()
  const enabled = ref(false)

  /** Načte zapamatovaný stav; stránka ho volá v onMounted před prvním load(). */
  async function restore(): Promise<void> {
    await ensurePrefsLoaded()
    enabled.value = prefs.flag('inventory_valuation', display.value.statement_inventory_valuation)
  }

  function set(value: boolean): void {
    enabled.value = value
    prefs.setFlag('inventory_valuation', value)
  }

  /** Parametr dotazu výkazu (i exportu PDF/XLSX). */
  function param(): { inventory_valuation?: 1 } {
    return enabled.value ? { inventory_valuation: 1 } : {}
  }

  return { enabled, restore, set, param }
}
