import { onBeforeUnmount, ref, shallowRef } from 'vue'
import { nonprofitTaxPeriodRecordsApi, type PeriodRecordActivityItem, type PeriodRecordInvalidated, type PeriodRecordItem, type PeriodRecordMode, type PeriodRecordScope, type PeriodRecordStep } from '@/api/nonprofitTaxPeriodRecords'

/** Nejvýše tolik řádků k řešení ukáže panel jmenovitě; počty jsou vždy úplné. */
export const PERIOD_RECORD_ITEM_LIMIT = 100

export interface PeriodRecordSummary {
  mode: PeriodRecordMode
  scope: PeriodRecordScope
  replace: boolean
  counts: Record<string, number>
  items: PeriodRecordItem[]
  itemsTotal: number
  /** Jeden záznam za druh činnosti; po krocích platí první rozhodující (další krok už vidí činnost aktuální). */
  activities: PeriodRecordActivityItem[]
}
export interface PeriodRecordPlan extends PeriodRecordSummary {
  revision: number
  head: number
  check: string
  invalidated: PeriodRecordInvalidated[]
}
/** `revision` je poslední zapsaná revize konceptu, i při zastavení. */
export interface PeriodRecordRun extends PeriodRecordSummary { complete: boolean; revision: number; steps: number }
export type PeriodRecordPhase = 'idle' | 'planning' | 'planned' | 'writing' | 'done' | 'stopped'

function add(out: PeriodRecordSummary, step: PeriodRecordStep) {
  for (const [name, count] of Object.entries(step.counts)) out.counts[name] = (out.counts[name] ?? 0) + count
  out.itemsTotal += step.items.length
  out.items.push(...step.items.slice(0, PERIOD_RECORD_ITEM_LIMIT - out.items.length))
  for (const item of step.activities) {
    if (!out.activities.some(known => known.activity_kind_id === item.activity_kind_id)) out.activities.push(item)
  }
}

/**
 * Uložení rozhodnutí konceptu k období a jejich použití: 1) náhled po krocích (nejvýš 500 řádků), 2) zápis po týchž krocích se
 * zřetězenou revizí konceptu a stavem období. Chyba nebo souběžná změna zápis zastaví; hotové kroky platí a nový náhled je přeskočí.
 */
export function useJ6PeriodRecords(context: { supplierId: () => number; periodId: () => number; draftId: () => number }) {
  const phase = ref<PeriodRecordPhase>('idle')
  const plan = shallowRef<PeriodRecordPlan | null>(null)
  const result = shallowRef<PeriodRecordRun | null>(null)
  const failure = shallowRef<unknown>(null)
  /** Zpracované řádky v běžícím náhledu nebo zápisu. */
  const done = ref(0)
  let generation = 0

  /** Firma, období a koncept běhu: změní-li se během něj, další požadavek by šel na cizí období. */
  function start(next: PeriodRecordPhase) {
    const current = ++generation
    const at = { supplier: context.supplierId(), period: context.periodId(), draft: context.draftId() }
    phase.value = next
    failure.value = null
    done.value = 0
    return { ...at, ended: () => current !== generation || at.supplier !== context.supplierId() || at.period !== context.periodId() || at.draft !== context.draftId() }
  }
  function summary(mode: PeriodRecordMode, scope: PeriodRecordScope, replace: boolean): PeriodRecordSummary {
    return { mode, scope, replace, counts: {}, items: [], itemsTotal: 0, activities: [] }
  }
  const processed = (step: PeriodRecordStep) => Object.values(step.counts).reduce((sum, count) => sum + count, 0)

  async function prepare(mode: PeriodRecordMode, scope: PeriodRecordScope, revision: number, replace = false): Promise<PeriodRecordPlan | null> {
    const at = start('planning')
    plan.value = null
    result.value = null
    const out = summary(mode, scope, replace)
    try {
      let after: number | null = null
      let head = 0
      let check = ''
      let invalidated: PeriodRecordPlan['invalidated'] = []
      do {
        const step = await nonprofitTaxPeriodRecordsApi.plan(at.supplier, at.period, at.draft, mode,
          { ...scope, revision, replace, ...(after === null ? {} : { after, expected_head: head }) })
        if (at.ended()) return null
        if (after === null) {
          check = step.check ?? ''
          invalidated = step.invalidated ?? []
        }
        head = step.head
        add(out, step)
        done.value += processed(step)
        after = step.next
      } while (after !== null)
      plan.value = { ...out, revision, head, check, invalidated }
      phase.value = 'planned'
      return plan.value
    } catch (value) {
      if (at.ended()) return null
      failure.value = value
      phase.value = 'stopped'
      return null
    }
  }

  /** @returns výsledek i při zastavení; null = nic se nespustilo nebo plocha mezitím přešla jinam a zápis zůstal nedokončený */
  async function run(replace: boolean): Promise<PeriodRecordRun | null> {
    const from = plan.value
    if (!from || phase.value !== 'planned') return null
    const at = start('writing')
    const out: PeriodRecordRun = { ...summary(from.mode, from.scope, replace), complete: false, revision: from.revision, steps: 0 }
    try {
      let after: number | null = null
      let head = from.head
      do {
        const step: PeriodRecordStep = await nonprofitTaxPeriodRecordsApi.write(at.supplier, at.period, at.draft, from.mode,
          { ...from.scope, revision: out.revision, replace, expected_head: head, check: from.check, ...(after === null ? {} : { after }) })
        out.revision = step.revision
        out.steps++
        head = step.head
        add(out, step)
        // Odchod během poslední dávky: zápis je celý, jen ho už nemá kdo ukázat.
        if (at.ended()) return step.next === null ? { ...out, complete: true } : null
        done.value += processed(step)
        after = step.next
      } while (after !== null)
      out.complete = true
      phase.value = 'done'
    } catch (value) {
      if (at.ended()) return null
      failure.value = value
      phase.value = 'stopped'
    }
    plan.value = null
    result.value = out
    return out
  }

  function reset() {
    generation++
    phase.value = 'idle'
    plan.value = null
    result.value = null
    failure.value = null
    done.value = 0
  }
  onBeforeUnmount(() => { generation++ })
  return { phase, plan, result, failure, done, prepare, run, reset }
}
