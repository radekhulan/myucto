import { onBeforeUnmount, ref, shallowRef } from 'vue'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6DraftEnvelope, J6LineContext, J6SourceGroupCheckError, J6TaxDecision } from '@/api/nonprofitTaxJ6Types'
import type { J6InterestChoice } from './j6SourceGroups'
import { contextMap } from './j6SourceView'

/** Nejvýše tolik chyb pravidel ukáže panel skupiny (server vrací prvních 20 z každé dávky). */
export const GROUP_ERROR_LIMIT = 20

export type J6GroupWritePhase = 'idle' | 'checking' | 'checked' | 'writing' | 'done' | 'stopped'

/** Výsledek ověření šablony nad celou skupinou: dávky k zápisu (po stránkách seznamu skupiny) a odmítnuté řádky. */
export interface J6GroupCheckResult {
  /** Revize konceptu, ze které se řádky načetly a ověřily; zápis začíná právě od ní. */
  revision: number
  batches: { source_id: string; payload: J6TaxDecision }[][]
  /** Řádky, které se zapíší (součet dávek). */
  writable: number
  refused: number
  errors: J6SourceGroupCheckError[]
  /** Doklad odmítnutých řádků z `errors` (popisek místo id řádku deníku). */
  lines: Record<string, J6LineContext>
  /** Nerozhodnuté řádky skupiny, které zůstávají na rozhodnutí po řádku (zjištění, větev po řádku). */
  exceptions: number
  /** Nerozhodnuté řádky bez výjimky, které uživatel do výběru nezahrnul. */
  unselected: number
  /** Řádky vyřazené z tohoto ověření (odmítnuté nebo s opačným znaménkem); zůstávají nerozhodnuté. */
  excluded: number
  /**
   * Všechny odmítnuté řádky: odeslané minus přijaté (rozhodnutí z ověření). `errors` jsou jen ukázka (server vrací
   * nejvýš 20 chyb na dávku), vyřazení odmítnutých proto stojí na této úplné množině.
   */
  refusedIds: string[]
  /** Přijaté řádky se znaménkem opačným k volbě úroku nebo daně (s částkou řádku): před zápisem je uživatel potvrdí, nebo vyřadí. */
  opposite: { id: string; amount: number }[]
  /** Součet řádků k zápisu v haléřích přes všechny dávky; `deductible` = jejich uznatelná část, null = skupina výnosů. */
  totals: { amount: number; deductible: number | null }
}

export interface J6GroupTemplate {
  group: string
  template: J6TaxDecision
  deductible: 'full' | 'none' | null
  /** Co řádky jsou u titulu s hrubým úrokem a sraženou daní; null = titul údaje nechce. */
  interest?: J6InterestChoice | null
  /** Vybrané řádky (výběr řádků v panelu skupiny); null = všechny nerozhodnuté bez výjimky. */
  selected: ReadonlySet<string> | null
  /** Řádky, které uživatel z ověření této šablony vyřadil (odmítnuté, s opačným znaménkem); výběr se tím nemění. */
  excluded?: ReadonlySet<string> | null
}

/**
 * Skupinový zápis rozhodnutí: 1) nerozhodnuté řádky skupiny po stránkách (nejvýš 500) při revizi R, 2) ověření šablony
 * nad každou stránkou (server vrátí přesná rozhodnutí přijatých řádků), 3) PATCH rozhodnutí po dávkách se zřetězenou
 * revizí od R. Rozhodnutí z ověření se zapisují beze změny; zápis jde jen při nule odmítnutých. Chyba nebo 409 zápis
 * zastaví („Zapsáno X z Y“), pokračování ověří znovu jen nerozhodnuté řádky, takže se nic nezapíše dvakrát.
 * Zrušení a odpojení komponenty ukončí smyčku mezi požadavky.
 */
export function useJ6GroupWrite(context: { supplierId: () => number; periodId: () => number; draftId: () => number }) {
  const phase = ref<J6GroupWritePhase>('idle')
  const result = shallowRef<J6GroupCheckResult | null>(null)
  /** Průběh: ověřené řádky při ověření, zapsané řádky při zápisu. */
  const done = ref(0)
  const written = ref(0)
  const failure = shallowRef<unknown>(null)
  let generation = 0
  let cancelled = false

  function active(current: number) { return current === generation && !cancelled }
  /** Firma, období a koncept běhu: plocha je může během něj změnit, další požadavek by šel na cizí období. */
  function scope() {
    const supplierId = context.supplierId()
    const periodId = context.periodId()
    return { supplierId, periodId, draftId: context.draftId(), left: () => supplierId !== context.supplierId() || periodId !== context.periodId() }
  }

  /**
   * Načte nerozhodnuté řádky skupiny a ověří šablonu po stránkách. Stránka seznamu nese revizi konceptu: jiná než `revision`
   * znamená souběžnou změnu (jako 409), ověření se zastaví.
   * @returns výsledek, nebo null po zrušení či chybě (chyba v `failure`)
   */
  async function check(request: J6GroupTemplate, revision: number): Promise<J6GroupCheckResult | null> {
    const current = ++generation
    cancelled = false
    phase.value = 'checking'
    result.value = null
    failure.value = null
    done.value = 0
    const at = scope()
    const ended = () => {
      if (active(current) && at.left()) reset()
      return !active(current)
    }
    const out: J6GroupCheckResult = { revision, batches: [], writable: 0, refused: 0, errors: [], lines: {}, exceptions: 0, unselected: 0, excluded: 0, refusedIds: [], opposite: [],
      totals: { amount: 0, deductible: request.deductible === null ? null : 0 } }
    try {
      let after: string | null = null
      do {
        const page = await nonprofitTaxJ6Api.sourceGroupRows(at.supplierId, at.periodId, at.draftId, request.group, true, after)
        if (ended()) return null
        if (page.revision !== revision) throw new Error('nonprofitTaxJ6.groupRevisionChanged')
        const ids: string[] = []
        for (const row of page.rows) {
          if (row.exception !== null) out.exceptions++
          else if (request.selected && !request.selected.has(row.source_id)) out.unselected++
          else if (request.excluded?.has(row.source_id)) out.excluded++
          else ids.push(row.source_id)
        }
        if (ids.length) {
          const checked = await nonprofitTaxJ6Api.sourceGroupCheck(at.supplierId, at.periodId, at.draftId,
            { revision, group: request.group, template: request.template, deductible: request.deductible, ...(request.interest ? { interest: request.interest } : {}), source_ids: ids })
          if (ended()) return null
          out.refused += checked.refused
          const accepted = new Set(checked.decisions.map(decision => decision.source_id))
          out.refusedIds.push(...ids.filter(id => !accepted.has(id)))
          out.errors.push(...checked.errors.slice(0, GROUP_ERROR_LIMIT - out.errors.length))
          // Částka řádku = hrubý úrok minus sražená daň, tak ji server rozhodnutí doplnil.
          const signed = new Set(checked.opposite_sign ?? [])
          for (const { source_id: id, payload } of checked.decisions) {
            if (signed.has(id)) out.opposite.push({ id, amount: Number(payload.facts?.gross_interest_cents ?? 0) - Number(payload.facts?.withholding_cents ?? 0) })
          }
          Object.assign(out.lines, contextMap(checked.lines))
          if (checked.decisions.length) out.batches.push(checked.decisions)
          out.writable += checked.decisions.length
          out.totals.amount += checked.totals.amount_cents
          if (out.totals.deductible !== null) out.totals.deductible += checked.totals.deductible_cents ?? 0
          done.value += checked.checked
        }
        // Stejný kurzor znovu by znamenal zacyklení.
        after = page.after !== after ? page.after : null
      } while (after)
      result.value = out
      phase.value = 'checked'
      return out
    } catch (value) {
      if (ended()) return null
      failure.value = value
      phase.value = 'stopped'
      return null
    }
  }

  /**
   * Zapíše ověřené dávky. Každá dávka nese revizi z odpovědi předchozí (první revizi ověření); chyba zápis zastaví.
   * @returns obálka konceptu po poslední zapsané dávce (i při zastavení), null = nezapsalo se nic
   */
  async function write(): Promise<J6DraftEnvelope | null> {
    const plan = result.value
    if (!plan || phase.value !== 'checked' || plan.refused > 0 || !plan.writable) return null
    const current = ++generation
    cancelled = false
    phase.value = 'writing'
    written.value = 0
    failure.value = null
    const at = scope()
    let revision = plan.revision
    let envelope: J6DraftEnvelope | null = null
    try {
      for (const batch of plan.batches) {
        if (!active(current) || at.left()) break
        envelope = await nonprofitTaxJ6Api.patchDecisions(at.supplierId, at.periodId, at.draftId,
          { expected_revision: revision, upserts: batch, deletes: [] })
        revision = envelope.draft.revision_no
        written.value += batch.length
      }
      // Přerušení během poslední dávky, která se zapsala celá, je hotový zápis (Pokračovat by nemělo co ověřit).
      if (current === generation) phase.value = written.value < plan.writable ? 'stopped' : 'done'
    } catch (value) {
      if (current === generation) {
        failure.value = value
        phase.value = 'stopped'
      }
    }
    return envelope
  }

  /** Zastaví ověření nebo zápis po rozpracovaném požadavku. */
  function cancel() {
    cancelled = true
    if (phase.value === 'checking') {
      ++generation
      phase.value = 'idle'
    }
  }

  function reset() {
    ++generation
    cancelled = false
    phase.value = 'idle'
    result.value = null
    failure.value = null
    done.value = 0
    written.value = 0
  }

  onBeforeUnmount(() => {
    cancelled = true
    // Výsledek rozpracované dávky zápisu si volající přečte i po odpojení, aby mohl ohlásit nedokončený zápis.
    if (phase.value !== 'writing') ++generation
  })

  return { phase, result, done, written, failure, check, write, cancel, reset }
}
