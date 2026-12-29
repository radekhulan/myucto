import { authApi } from '@/api/auth'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'

/**
 * Přepnutí firmy v hlavním okně. Seznam firem hlavního okna může být starší než stránka
 * v záložce (firma založená tam, v jiném panelu prohlížeče nebo převodem), proto se
 * neznámá firma před odmítnutím ověří proti serveru.
 */
export async function switchWorkspaceCompany(id: number): Promise<boolean> {
  const supplier = useSupplierStore()
  const auth = useAuthStore()
  const available = () => supplier.availableSuppliers.some(candidate => candidate.id === id)
  if (supplier.domainLocked) return false
  if (!available() && (!await auth.refresh() || supplier.domainLocked || !available())) return false
  const previous = supplier.currentSupplierId
  auth.clearPermissions()
  supplier.setSupplier(id)
  if (!await auth.refresh() || supplier.currentSupplierId !== id) {
    supplier.setSupplier(previous)
    await auth.refresh()
    return false
  }
  if (!auth.isDemo) await authApi.setDefaultSupplier(id).catch(() => undefined)
  return true
}

/** Založení nebo smazání jiné než aktuální firmy mění seznam firem v hlavním okně. */
export function changesCompanyList(path: string, currentSupplierId: number): boolean {
  const match = /^\/suppliers(?:\/(\d+))?$/.exec(path)
  return match !== null && Number(match[1] ?? 0) !== currentSupplierId
}
