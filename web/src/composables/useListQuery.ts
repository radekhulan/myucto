import { watch } from 'vue'
import { useRoute, useRouter, type LocationQuery } from 'vue-router'

/** Porovnání bez ohledu na pořadí klíčů. */
function stable(query: Record<string, string>): string {
  return JSON.stringify(Object.entries(query).sort(([a], [b]) => a.localeCompare(b)))
}
function textOnly(query: LocationQuery): Record<string, string> {
  return Object.fromEntries(Object.entries(query).filter((entry): entry is [string, string] => typeof entry[1] === 'string'))
}

/**
 * Filtry seznamu v adrese: návrat z detailu, obnovení stránky i poslaný odkaz otevřou
 * stejný výběr. Stránka volá `restore()` po připojení a `sync()` při každém načtení.
 */
export function useListQuery(getQuery: () => Record<string, string>, applyQuery: (query: Record<string, string>) => void) {
  const route = useRoute()
  const router = useRouter()
  const ownPath = route.path
  let known: string | null = null // poslední adresa, kterou seznam sám zapsal nebo použil

  function sync(): void {
    const query = getQuery()
    if (known === null || route.path !== ownPath || stable(query) === known) return
    known = stable(query)
    void router.replace({ query })
  }

  /** Použije filtry z adresy (včetně načtení). Vrací false, když v adrese žádné nejsou. */
  function restore(): boolean {
    const query = textOnly(route.query)
    known = stable(query)
    if (Object.keys(query).length === 0) return false
    applyQuery(query)
    return true
  }

  // Odkaz na tentýž seznam (nabídka, tlačítko jinde v aplikaci) stránku znovu nepřipojí.
  watch(() => route.query, query => {
    if (known === null || route.path !== ownPath || stable(textOnly(query)) === known) return
    restore() || applyQuery({})
  })

  return { sync, restore }
}
