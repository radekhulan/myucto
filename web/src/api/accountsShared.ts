import { accountingApi, type ChartAccount } from '@/api/accounting'
import { requestSupplierId } from '@/workspace/supplierContext'

type ListAccountsOpts = Parameters<typeof accountingApi.listAccounts>[0]

/**
 * Účtovou osnovu při otevření editoru chce víc částí najednou (číselníky editoru,
 * zaúčtování na řádku, výsledkové účty). Souběžná volání pro stejnou firmu a parametry
 * sdílí jeden požadavek; po jeho doběhnutí se záznam zahodí, takže mezi otevřeními
 * žádná cache nevzniká a další načtení vždy vidí čerstvou osnovu.
 */
const inflight = new Map<string, Promise<ChartAccount[]>>()

export function listAccountsShared(opts?: ListAccountsOpts): Promise<ChartAccount[]> {
  const key = JSON.stringify([
    opts?.supplierId ?? requestSupplierId() ?? '',
    !!opts?.tree, !!opts?.includeInactive, opts?.asOf ?? '',
  ])
  let request = inflight.get(key)
  if (!request) {
    const started: Promise<ChartAccount[]> = Promise.resolve()
      .then(() => accountingApi.listAccounts(opts))
      .finally(() => { if (inflight.get(key) === started) inflight.delete(key) })
    inflight.set(key, started)
    request = started
  }
  // Každý volající dostane vlastní pole, ať si ho nemůžou navzájem měnit.
  return request.then(list => (Array.isArray(list) ? list.slice() : list))
}

/** Po změně osnovy (nový, upravený nebo smazaný účet) se běžící sdílený požadavek už nepřebírá. */
export function invalidateSharedAccounts(): void {
  inflight.clear()
}
