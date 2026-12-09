import type { RouteLocationNormalized } from 'vue-router'
import { api } from '@/api/client'
import { useSupplierStore } from '@/stores/supplier'
import { useSupplierSwitch } from '@/composables/useSupplierSwitch'
import { LOCATABLE, consumeManualSupplierSwitch, isLocatableRoute } from './locatableRoutes'

function entityId(to: RouteLocationNormalized, query?: string): number {
  const raw = query ? to.query[query] : to.params.id
  const value = Array.isArray(raw) ? raw[0] : raw
  const id = Number(value)
  return Number.isInteger(id) && id > 0 ? id : 0
}

/**
 * Guard při tvrdém načtení stránky proběhne pro tentýž cíl dvakrát krátce po sobě.
 * Vlastník dokladu je jen nápověda pro přepnutí firmy (členství ověřuje API při
 * každém dotazu), krátce proto stačí jedna odpověď pro oba průchody.
 */
const LOCATE_REUSE_MS = 3000
const locateCache = new Map<string, { at: number, owner: Promise<number> }>()

function locateOwner(type: string, id: number): Promise<number> {
  const key = `${type}/${id}`
  const now = Date.now()
  const cached = locateCache.get(key)
  if (cached && now - cached.at < LOCATE_REUSE_MS) return cached.owner
  for (const [k, entry] of locateCache) {
    if (now - entry.at >= LOCATE_REUSE_MS) locateCache.delete(k)
  }
  const owner = api.get<{ supplier_id: number }>(`/locate/${type}/${id}`)
    .then(({ data }) => Number(data?.supplier_id ?? 0))
    .catch(() => 0)
  locateCache.set(key, { at: now, owner })
  return owner
}

/** Jen pro testy: zapomene zapamatované odpovědi `locate`. */
export function resetLocateCache(): void {
  locateCache.clear()
}

/**
 * Odkaz na doklad jiné firmy, do které uživatel smí: přepne firmu a otevře tentýž
 * doklad (celé přenačtení stránky). Vrací `true`, když přepnutí začalo — navigace se
 * pak zastaví a pokračuje po přenačtení. Selhání dotazu navigaci nebrání: detail pak
 * ukáže obvyklé „nenalezeno". Při ručním přepnutí firmy se nepřepíná nic.
 */
export async function switchSupplierForDeepLink(to: RouteLocationNormalized): Promise<boolean> {
  if (consumeManualSupplierSwitch()) return false
  if (!isLocatableRoute(to.name)) return false
  const target = LOCATABLE[to.name as string]
  const supplierStore = useSupplierStore()
  if (!supplierStore.hasMultiple) return false
  const id = entityId(to, target.query)
  if (id === 0) return false

  const owner = await locateOwner(target.type, id)
  if (!owner || owner === supplierStore.currentSupplierId) return false
  if (!supplierStore.availableSuppliers.some(s => s.id === owner)) return false

  await useSupplierSwitch().switchTo(owner, to.fullPath)
  return true
}
