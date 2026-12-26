import { computed, ref, shallowRef } from 'vue'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6Draft } from '@/api/nonprofitTaxJ6Types'
import { emptyGroups, mergeGroupPage, type J6MergedGroups } from './j6SourceGroups'

/** Větve výnosů a nákladů, jejichž druh činnosti musí být v konceptu doložený (roční test činnosti). */
const ACTIVITY_BRANCHES: ReadonlySet<string> = new Set(['revenue', 'expense', 'expense:zero'])
type DraftRef = Pick<J6Draft, 'id' | 'revision_no'>

/**
 * Jediné místo načtení souhrnu skupin podkladu pro box „Postup“ i kartu Skupiny. Box si vystačí s první částí (nad ni jen
 * na vyžádání), karta dočte zbytek od kurzoru. Data patří k jedné revizi konceptu; novější načtení starší odpověď zahodí.
 */
export function useJ6SourceGroups(context: () => { supplierId: number; periodId: number; draft: DraftRef | null }) {
  const merged = shallowRef<J6MergedGroups>(emptyGroups())
  const loading = ref(false)
  const parts = ref(0)
  const error = shallowRef<unknown>(null)
  const after = ref<string | null>(null)
  /** Revize konceptu, ke které souhrn (i neúspěšný nebo běžící) patří; null = nic se nečetlo. */
  const loadedFor = ref<string | null>(null)
  /** Rozhodnutí řádků přidaná (+) a odebraná (−) od načtení; skupiny samotné se tím neopraví (`outdated`). */
  const delta = ref(0)
  const outdated = ref(false)
  let ticket = 0
  let readAll = false
  let held = false
  let pending: 'first' | 'all' | null = null

  function keyOf(draft: DraftRef): string {
    const { supplierId, periodId } = context()
    return [supplierId, periodId, draft.id, draft.revision_no].join(':')
  }
  function clear() {
    ticket++
    merged.value = emptyGroups()
    loading.value = false
    parts.value = 0
    error.value = null
    after.value = null
    loadedFor.value = null
    delta.value = 0
    outdated.value = false
    pending = null
  }
  async function read(scope: 'first' | 'all', resume = false): Promise<void> {
    // Během zápisu skupiny by se souhrn četl po každé dávce znovu; přečte se jednou po jeho konci.
    if (held) { pending = scope === 'all' ? 'all' : pending ?? 'first'; return }
    const { supplierId, periodId, draft } = context()
    if (!draft) return clear()
    const position = resume ? after.value : null
    const next = resume ? merged.value : emptyGroups()
    const read = resume ? parts.value : 0
    clear()
    const current = ticket
    readAll = scope === 'all'
    loadedFor.value = keyOf(draft)
    merged.value = next
    parts.value = read
    loading.value = true
    try {
      let cursor = position
      do {
        const page = await nonprofitTaxJ6Api.sourceGroups(supplierId, periodId, draft.id, cursor)
        if (current !== ticket) return
        mergeGroupPage(next, page)
        merged.value = { groups: new Map(next.groups), declaredCohorts: { ...next.declaredCohorts } }
        parts.value++
        cursor = page.after !== cursor ? page.after : null
        after.value = cursor
      } while (cursor && readAll)
    } catch (value) {
      if (current === ticket) error.value = value
    } finally {
      if (current === ticket) loading.value = false
    }
  }
  /** Souhrn (i běžící nebo neúspěšný) patří k dnešní revizi konceptu. */
  const isLoaded = computed(() => {
    const { draft } = context()
    return draft !== null && loadedFor.value === keyOf(draft)
  })
  /** Box: první část jednou na revizi konceptu, ani po chybě se sama neopakuje. */
  function ensureFirst() {
    if (!isLoaded.value) void read('first')
  }
  /** Karta Skupiny a „Spočítat“: celý souhrn; rozečtený jen dočte. */
  function ensureAll() {
    if (!isLoaded.value || error.value !== null || outdated.value) return void read('all')
    readAll = true
    if (!loading.value && after.value !== null) void read('all', true)
  }
  function reload() {
    return read('all')
  }
  /** Změnil se stav období mimo koncept (uložená rozhodnutí): počty platí dál, další zobrazení karty si souhrn načte znovu. */
  function expire() {
    if (isLoaded.value) outdated.value = true
  }
  /** Zápis skupiny běží: načítání počká na jeho konec. */
  function hold(value: boolean) {
    held = value
    if (value || pending === null) return
    const scope = pending
    pending = null
    void read(scope)
  }
  /** Rozhodnutí jednoho řádku: počet se upraví místně a souhrn dál patří k nové revizi. Volat před převzetím nového konceptu. */
  function decided(change: -1 | 0 | 1, next: DraftRef) {
    const { draft } = context()
    if (!draft || !isLoaded.value || loading.value || error.value !== null) return
    if (next.id !== draft.id || next.revision_no !== draft.revision_no + 1) return
    delta.value += change
    outdated.value = true
    loadedFor.value = keyOf(next)
  }
  /** Úplné počty dnešní revize; částečný nebo starší souhrn vrací null, aby nikdo neukázal X z části řádků. */
  const totals = computed(() => {
    if (!isLoaded.value || loading.value || error.value !== null || after.value !== null) return null
    let rows = 0
    let decidedRows = delta.value
    const missing = new Set<number>()
    for (const group of merged.value.groups.values()) {
      rows += group.rows
      decidedRows += group.decided
      const kind = group.activity_kind_id
      if (kind !== null && ACTIVITY_BRANCHES.has(group.branch) && !(String(kind) in merged.value.declaredCohorts)) missing.add(kind)
    }
    return { rows, decided: decidedRows, missingKinds: missing.size }
  })
  return { merged, loading, parts, error, after, isLoaded, totals, clear, ensureFirst, ensureAll, reload, expire, hold, decided }
}
export type J6SourceGroupsStore = ReturnType<typeof useJ6SourceGroups>
