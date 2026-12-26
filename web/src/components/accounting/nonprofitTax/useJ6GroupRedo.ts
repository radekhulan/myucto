import { onBeforeUnmount, ref } from 'vue'
import { apiErrorCode } from '@/api/errors'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6DraftEnvelope } from '@/api/nonprofitTaxJ6Types'
import { nonprofitTaxPeriodRecordsApi, type PeriodRecordScope, type PeriodRecordStep } from '@/api/nonprofitTaxPeriodRecords'

const MAX_BATCH = 500

/** Rozhodnuté řádky skupiny, které jde rozhodnout znovu šablonou; `unsaved` = rozhodnutí skupiny, která u období uložená nejsou. */
export interface J6GroupRedoPlan { group: string; revision: number; ids: string[]; unsaved: number }
/** `left` = plocha mezitím přešla na jiné období nebo se odpojila. */
export interface J6GroupRedoRun { envelope: J6DraftEnvelope | null; deleted: number; failure: unknown; left: boolean }

/**
 * „Rozhodnout skupinu znovu“ (#402 bod 8): spočítá rozhodnuté řádky skupiny a po potvrzení jejich rozhodnutí v konceptu smaže
 * po dávkách se zřetězenou revizí. Řádky výjimek nechává: šablona skupiny by je nezapsala. Uložené k období se nemění.
 */
export function useJ6GroupRedo(context: { supplierId: () => number; periodId: () => number; draftId: () => number }) {
  const deleted = ref(0)
  let gone = false
  onBeforeUnmount(() => { gone = true })
  function scope() {
    const supplier = context.supplierId()
    const period = context.periodId()
    const draft = context.draftId()
    return { supplier, period, draft, left: () => gone || supplier !== context.supplierId() || period !== context.periodId() || draft !== context.draftId() }
  }

  /** @returns null = plocha mezitím přešla jinam; chyba (i souběžná změna konceptu) se vyhodí */
  async function prepare(group: string, revision: number): Promise<J6GroupRedoPlan | null> {
    const at = scope()
    const ids: string[] = []
    const exceptions: string[] = []
    let after: string | null = null
    do {
      const page = await nonprofitTaxJ6Api.sourceGroupRows(at.supplier, at.period, at.draft, group, false, after)
      if (at.left()) return null
      if (page.revision !== revision) throw new Error('nonprofitTaxJ6.groupRevisionChanged')
      for (const row of page.rows) if (row.decision_hash !== null) (row.exception === null ? ids : exceptions).push(row.source_id)
      after = page.after !== after ? page.after : null
    } while (after)
    if (!ids.length) return { group, revision, ids, unsaved: 0 }
    try {
      const all = await countUnsaved(at, revision, { group })
      let unsaved = all?.unsaved ?? null
      // Řádky výjimek skupina obsahuje, ale nemažou se.
      for (let index = 0; all && index < exceptions.length && unsaved !== null; index += MAX_BATCH) {
        const kept = await countUnsaved(at, revision, { source_ids: exceptions.slice(index, index + MAX_BATCH) }, all.head)
        unsaved = kept === null ? null : unsaved - kept.unsaved
      }
      return unsaved === null ? null : { group, revision, ids, unsaved }
    } catch (value) {
      // Ruční koncept bez doloženého postavení k období ukládat nemůže: uložené tam není nic, mazat ale jde.
      if (!at.left() && apiErrorCode(value) === 'nonprofit_tax_period_records_posture') return { group, revision, ids, unsaved: ids.length }
      throw value
    }
  }

  /** Kolik rozhodnutí rozsahu není u období uložených ve stejné podobě; null = plocha mezitím přešla jinam. `known` = stav období, ke kterému se počítá. */
  async function countUnsaved(at: ReturnType<typeof scope>, revision: number, rows: PeriodRecordScope, known?: number): Promise<{ unsaved: number; head: number } | null> {
    let unsaved = 0
    let step: number | null = null
    let head = known
    do {
      const plan: PeriodRecordStep = await nonprofitTaxPeriodRecordsApi.plan(at.supplier, at.period, at.draft, 'save',
        { ...rows, revision, replace: false, ...(step === null ? {} : { after: step }), ...(head === undefined ? {} : { expected_head: head }) })
      if (at.left()) return null
      for (const [name, count] of Object.entries(plan.counts)) if (!['same', 'link', 'undecided'].includes(name)) unsaved += count
      // Uložené shodně, jen je dnes pravidla odmítají.
      unsaved -= plan.items.filter(item => item.same).length
      head = plan.head
      step = plan.next
    } while (step !== null)
    return { unsaved, head: head! }
  }

  async function run(plan: J6GroupRedoPlan): Promise<J6GroupRedoRun> {
    const at = scope()
    const out: J6GroupRedoRun = { envelope: null, deleted: 0, failure: null, left: false }
    deleted.value = 0
    let revision = plan.revision
    try {
      for (let index = 0; index < plan.ids.length && !at.left(); index += MAX_BATCH) {
        const batch = plan.ids.slice(index, index + MAX_BATCH)
        out.envelope = await nonprofitTaxJ6Api.patchDecisions(at.supplier, at.period, at.draft,
          { expected_revision: revision, upserts: [], deletes: batch.map(source_id => ({ source_id })) })
        revision = out.envelope.draft.revision_no
        out.deleted += batch.length
        deleted.value = out.deleted
      }
    } catch (value) { out.failure = value }
    out.left = at.left()
    return out
  }
  return { deleted, prepare, run }
}
