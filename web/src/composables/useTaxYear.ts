import { ref, watch, type Ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { getWindowSupplierScope } from '@/workspace/supplierContext'
import { appIsoDate } from '@/utils/date'
import { fiscalPeriodYear } from '@/utils/accountingPeriod'
import { fiscalPeriodFromQuery, reportYearFromQuery } from './useReportPeriodQuery'

const PREFIX = 'myinvoice.year.'

/** Běžný rok podle data aplikace (ne časového pásma prohlížeče). */
export function currentAppYear(now = new Date()): number {
  return Number(appIsoDate(now).slice(0, 4))
}

/** Rok posledního ukončeného měsíce: kontrolní přehledy v lednu patří ještě minulému roku. */
export function lastMonthAppYear(now = new Date()): number {
  const today = appIsoDate(now)
  return Number(today.slice(0, 4)) - (today.slice(5, 7) === '01' ? 1 : 0)
}

/** Rok, za který se v první polovině roku podává přiznání k dani z příjmů, potom běžný rok. */
export function taxReturnAppYear(now = new Date()): number {
  const today = appIsoDate(now)
  return Number(today.slice(0, 4)) - (Number(today.slice(5, 7)) <= 6 ? 1 : 0)
}

function storageKey(group: string, scope: string): string {
  return `${PREFIX}${group}.${scope}`
}

export function readRememberedYear(group: string, scope: string, periods = false): number | null {
  if (!group || !scope) return null
  try {
    const key = fiscalPeriodFromQuery(localStorage.getItem(storageKey(group, scope)))
    return key === null || periods ? key : fiscalPeriodYear(key)
  } catch {
    return null
  }
}

function rememberYear(group: string, scope: string, year: number): void {
  if (!group || !scope || fiscalPeriodFromQuery(String(year)) === null) return
  try {
    localStorage.setItem(storageKey(group, scope), String(year))
  } catch {
    // Blokované úložiště nesmí blokovat samotnou stránku.
  }
}

export interface YearQueryOptions {
  /** Výchozí rok, když ho neurčuje adresa ani zapamatovaná volba firmy. */
  fallback: () => number
  /** Skupina stránek, které sdílejí naposledy zvolený rok firmy; bez ní se rok nepamatuje. */
  remember?: string
  /** Název parametru v adrese. */
  queryKey?: string
  /**
   * Zapsat do adresy i výchozí rok hned po otevření (výchozí `true`). Panel vložený
   * do cizí stránky (přehled mezd) píše rok až po změně, aby samotné otevření
   * stránky nezaplnilo adresu roky všech panelů.
   */
  writeDefault?: boolean
  /** Stránka pracuje s účetním obdobím, takže rok může být i druhé období téhož roku (20262). */
  periods?: boolean
}

/**
 * Rok stránky v adrese: z `?year=`, jinak naposledy zvolený rok firmy ve skupině,
 * jinak `fallback`. Každá změna se zapíše do adresy, takže obnovení okna (i jeho
 * automatické obnovení po změně dat) rok zachová a neskočí na výchozí.
 */
export function useYearQuery(options: YearQueryOptions): Ref<number> {
  const route = useRoute()
  const router = useRouter()
  const queryKey = options.queryKey ?? 'year'
  const group = options.remember ?? ''
  const parse = options.periods ? fiscalPeriodFromQuery : reportYearFromQuery

  // Úložiště firmy a uživatele jen pro pamatovaný rok; bez skupiny stránka store nepotřebuje.
  function scope(): string {
    if (!group) return ''
    const userId = Number(useAuthStore().user?.id)
    const supplierId = Number(getWindowSupplierScope()?.supplierId ?? useSupplierStore().currentSupplierId)
    return Number.isSafeInteger(userId) && userId > 0 && Number.isSafeInteger(supplierId) && supplierId > 0
      ? `${userId}.${supplierId}` : ''
  }

  function fallbackYear(): number {
    return readRememberedYear(group, scope(), options.periods) ?? options.fallback()
  }

  if (!route || !router) {
    const year = ref(fallbackYear())
    watch(year, value => rememberYear(group, scope(), value))
    return year
  }

  const ownPath = route.path
  const year = ref(parse(route.query[queryKey]) ?? fallbackYear())

  // Rozepsaný rok v číselném poli („20") do adresy nepatří; zapíše se až platný.
  function writeQuery(value: number): void {
    if (route.path !== ownPath || parse(String(value)) === null || route.query[queryKey] === String(value)) return
    void Promise.resolve(router.replace({ query: { ...route.query, [queryKey]: String(value) } })).catch(() => {})
  }

  watch(year, value => {
    rememberYear(group, scope(), value)
    writeQuery(value)
  }, { immediate: options.writeDefault !== false })

  // Stránka v KeepAlive vidí i cizí routy; reaguje jen na změnu vlastní adresy.
  watch(() => [route.path, route.query[queryKey]] as const, ([path, requested]) => {
    if (path !== ownPath) return
    const selected = parse(requested)
    const next = selected ?? (requested === undefined ? fallbackYear() : null)
    if (next !== null && next !== year.value) year.value = next
    else if (selected === null) writeQuery(year.value)
  })

  return year
}

/**
 * Daňový rok sdílený stránkami, které pracují s daňovým profilem (přiznání k dani
 * z příjmů, odhad daně). Naposledy zvolený rok firmy má přednost před výchozím
 * rokem stránky, takže profil uložený pro rok X uvidí obě stránky pro týž rok.
 */
export function useTaxYear(fallback: () => number, periods = false): Ref<number> {
  return useYearQuery({ fallback, remember: 'tax', periods })
}
