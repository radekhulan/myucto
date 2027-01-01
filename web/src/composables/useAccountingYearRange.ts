import { computed, onActivated, ref, watch, type ComputedRef } from 'vue'
import { accountingApi, type AccountingPeriod } from '@/api/accounting'
import { useSupplierStore } from '@/stores/supplier'
import { appIsoDate } from '@/utils/date'
import { accountingYearRange, defaultReportPeriod } from '@/utils/accountingPeriod'

export interface DateRange { from: string; to: string }

/**
 * Výchozí rozsah stránky podle běžícího účetního roku firmy ({@link accountingYearRange}).
 *
 * Do načtení období (a bez práva k nim) platí měsíc začátku účetního roku z nastavení firmy. `load` volá
 * stránka po otevření; po návratu na stránku drženou v `<KeepAlive>` se období načtou znovu samy.
 * `openPreviousFirst` v prvním měsíci nového roku nabídne minulý, dokud není uzavřený (hromadné opravy dokladů).
 * `untilToday` končí rozsah dneškem (sestavy s průběžným zůstatkem).
 */
export function useAccountingYearRange(options: { untilToday?: boolean; openPreviousFirst?: boolean } = {}) {
  const supplierStore = useSupplierStore()
  const periods = ref<AccountingPeriod[]>([])
  const today = ref(appIsoDate())
  const range: ComputedRef<DateRange> = computed(() => {
    if (options.openPreviousFirst) {
      const period = defaultReportPeriod(periods.value, today.value, 'corrections')
      if (period && period.ends_on < today.value) return { from: period.starts_on, to: period.ends_on }
    }
    const year = accountingYearRange(periods.value, supplierStore.currentSupplier?.fiscal_year_start_month ?? 1, today.value)
    return options.untilToday ? { from: year.from, to: today.value } : year
  })

  let opened = false
  async function load(): Promise<void> {
    opened = true
    // Daňová evidence účetní období nemá.
    if (supplierStore.currentSupplier?.accounting_mode !== 'tax_evidence') {
      try { periods.value = await accountingApi.listPeriods() } catch { /* zůstane rozsah podle nastavení firmy */ }
    }
    today.value = appIsoDate()
  }
  onActivated(() => { if (opened) void load() })

  /** Přenese změnu výchozího rozsahu do filtru, pokud v něm uživatel (nebo odkaz) nemá vlastní data. */
  function follow(read: () => DateRange, write: (next: DateRange) => void) {
    watch(range, (next, previous) => {
      const current = read()
      if (current.from !== previous.from || current.to !== previous.to) return
      if (next.from !== previous.from || next.to !== previous.to) write({ ...next })
    }, { flush: 'sync' })
  }

  return { periods, range, load, follow }
}
