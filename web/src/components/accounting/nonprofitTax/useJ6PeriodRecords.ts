import { onBeforeUnmount, ref, shallowRef } from 'vue'
import { nonprofitTaxPeriodFundingApi, type PeriodFundingKind, type PeriodFundingPlan } from '@/api/nonprofitTaxPeriodFunding'
import { nonprofitTaxPeriodRecordsApi, type PeriodRecordActivityItem, type PeriodRecordInvalidated, type PeriodRecordItem, type PeriodRecordMode, type PeriodRecordScope, type PeriodRecordStep } from '@/api/nonprofitTaxPeriodRecords'

const FUNDING: readonly PeriodFundingKind[] = ['pool', 'link']
/** Nejvýše tolik řádků každé třídy ukáže panel jmenovitě, aby jedna početná nevytlačila ostatní; počty jsou vždy úplné. */
export const PERIOD_RECORD_ITEM_LIMIT = 100

export interface PeriodRecordSummary {
  mode: PeriodRecordMode
  scope: PeriodRecordScope
  replace: boolean
  counts: Record<string, number>
  items: PeriodRecordItem[]
  /** Kolik řádků třídy server jmenoval. */
  itemTotals: Record<string, number>
  /** Kolik ručních rozhodnutí jde nahradit uloženým: je platné a řádek se od uložení nezměnil. */
  replaceable: number
  /** Jeden záznam za druh činnosti; po krocích platí první rozhodující (další krok už vidí činnost aktuální). */
  activities: PeriodRecordActivityItem[]
  changes: number
}
export interface PeriodRecordPlan extends PeriodRecordSummary {
  revision: number
  head: number
  check: string
  invalidated: PeriodRecordInvalidated[]
  /** Fondy a vazby; jen s celým konceptem, protože stojí na rozhodnutích napříč skupinami. */
  funding: { kind: PeriodFundingKind; plan: PeriodFundingPlan }[]
  /** Uložení části řádků: kolik platných fondů a vazeb stojí na dosavadní podobě rozhodnutí. */
  affected: { pool: number; link: number }
}
/** `revision` je poslední zapsaná revize konceptu, i při zastavení; `left` = plocha mezitím přešla jinam nebo se panel odpojil. */
export interface PeriodRecordRun extends PeriodRecordSummary { funding: Partial<Record<PeriodFundingKind, number>>
  /** Fondy a vazby, které náhled ohlásil a zápis nakonec neprovedl. */
  refused: number; complete: boolean; revision: number; head: number; steps: number; left: boolean; failure: unknown }
export type PeriodRecordPhase = 'idle' | 'planning' | 'planned' | 'writing' | 'done' | 'stopped'

function add(out: PeriodRecordSummary, step: PeriodRecordStep) {
  for (const [name, count] of Object.entries(step.counts)) out.counts[name] = (out.counts[name] ?? 0) + count
  out.changes += step.changes
  for (const item of step.items) {
    if (['manual', 'manual_refused'].includes(item.class) && item.saved?.state === 'active' && !item.row_changed) out.replaceable++
    const total = out.itemTotals[item.class] = (out.itemTotals[item.class] ?? 0) + 1
    if (total <= PERIOD_RECORD_ITEM_LIMIT) out.items.push(item)
  }
  for (const item of step.activities) {
    if (!out.activities.some(known => known.activity_kind_id === item.activity_kind_id)) out.activities.push(item)
  }
}

/**
 * Uložení rozhodnutí konceptu k období a jejich použití: 1) náhled po krocích (nejvýš 500 řádků), 2) zápis po týchž krocích se
 * zřetězenou revizí konceptu a stavem období. S celým konceptem následují fondy a po nich vazby, které na nich stojí. Chyba nebo souběžná změna zápis zastaví; hotové kroky platí a nový náhled je přeskočí.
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
    return { mode, scope, replace, counts: {}, items: [], itemTotals: {}, replaceable: 0, activities: [], changes: 0 }
  }
  const processed = (step: PeriodRecordStep) => Object.values(step.counts).reduce((sum, count) => sum + count, 0)

  async function prepare(mode: PeriodRecordMode, scope: PeriodRecordScope, revision: number, replace = false): Promise<PeriodRecordPlan | null> {
    // Přepočet téhož náhledu s jinou volbou nechá do dokončení zobrazený ten předchozí.
    if (plan.value?.mode !== mode || JSON.stringify(plan.value.scope) !== JSON.stringify(scope)) plan.value = null
    const at = start('planning')
    result.value = null
    const out = summary(mode, scope, replace)
    try {
      let after: number | null = null
      let head = 0
      let check = ''
      let invalidated: PeriodRecordPlan['invalidated'] = []
      const affected = { pool: new Set<string>(), link: new Set<string>() }
      do {
        const step = await nonprofitTaxPeriodRecordsApi.plan(at.supplier, at.period, at.draft, mode,
          { ...scope, revision, replace, ...(after === null ? {} : { after, expected_head: head }) })
        if (at.ended()) return null
        if (after === null) {
          check = step.check ?? ''
          invalidated = step.invalidated ?? []
        }
        head = step.head
        for (const kind of FUNDING) for (const key of step.affected_funding?.[kind] ?? []) affected[kind].add(key)
        add(out, step)
        done.value += processed(step)
        after = step.next
      } while (after !== null)
      const funding: PeriodRecordPlan['funding'] = []
      if (!scope.group && !scope.source_ids) {
        for (const kind of FUNDING) {
          const step = await nonprofitTaxPeriodFundingApi.plan(at.supplier, at.period, at.draft, kind, mode, { revision, replace })
          if (at.ended()) return null
          if (step.head !== head) throw new Error('nonprofitTaxJ6.errors.nonprofit_tax_period_records_changed')
          out.changes += step.changes
          funding.push({ kind, plan: step })
        }
      }
      plan.value = { ...out, revision, head, check, invalidated, funding, affected: { pool: affected.pool.size, link: affected.link.size } }
      phase.value = 'planned'
      return plan.value
    } catch (value) {
      if (at.ended()) return null
      plan.value = null
      failure.value = value
      phase.value = 'stopped'
      return null
    }
  }

  /** @returns výsledek i při zastavení a odchodu; null = nic se nespustilo */
  async function run(replace: boolean): Promise<PeriodRecordRun | null> {
    const from = plan.value
    if (!from || phase.value !== 'planned') return null
    const at = start('writing')
    const out: PeriodRecordRun = { ...summary(from.mode, from.scope, replace), funding: {}, refused: 0, complete: false, revision: from.revision, head: from.head, steps: 0, left: false, failure: null }
    try {
      const funding = from.funding.filter(item => item.plan.changes > 0)
      let after: number | null = null
      let head = from.head
      do {
        const step: PeriodRecordStep = await nonprofitTaxPeriodRecordsApi.write(at.supplier, at.period, at.draft, from.mode,
          { ...from.scope, revision: out.revision, replace, expected_head: head, check: from.check, ...(after === null ? {} : { after }) })
        out.revision = step.revision
        out.steps++
        out.head = head = step.head
        add(out, step)
        // Odchod během poslední dávky: zápis je celý, jen ho už nemá kdo ukázat.
        if (at.ended()) return { ...out, left: true, complete: step.next === null && !funding.length }
        done.value += processed(step)
        after = step.next
      } while (after !== null)
      for (const [index, { kind, plan: { check, changes } }] of funding.entries()) {
        let remaining: number
        do {
          const step = await nonprofitTaxPeriodFundingApi.write(at.supplier, at.period, at.draft, kind, from.mode,
            { revision: out.revision, replace, expected_head: head, check })
          remaining = step.done || step.revision !== out.revision ? step.remaining : 0
          out.revision = step.revision
          out.steps++
          out.head = head = step.head
          out.changes += step.done
          out.funding[kind] = (out.funding[kind] ?? 0) + step.done
          if (at.ended()) return { ...out, left: true, complete: !remaining && index === funding.length - 1 }
          done.value += step.done
        } while (remaining > 0)
        out.refused += Math.max(0, changes - (out.funding[kind] ?? 0))
      }
      out.complete = true
      phase.value = 'done'
    } catch (value) {
      out.failure = value
      if (at.ended()) return { ...out, left: true }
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
