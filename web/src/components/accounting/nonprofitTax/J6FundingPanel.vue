<script setup lang="ts">
import { computed, onMounted, ref, useId, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { accountingApi, type AccountingPeriod } from '@/api/accounting'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6Draft, J6DraftEnvelope, J6LineContext, J6LinkRow, J6MemberRow, J6PeriodState, J6PoolKind, J6PoolRow, J6SourceRow } from '@/api/nonprofitTaxJ6Types'
import EmptyState from '@/components/ui/EmptyState.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import FieldNote from '@/components/ui/FieldNote.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { formInput, formLabel, formTextarea } from '@/components/ui/formStyles'
import { useToast } from '@/composables/useToast'
import { centsText, parseCents } from '@/utils/nonprofitTaxDraft'
import J6FundingTakeoverCard from './J6FundingTakeoverCard.vue'
import J6PeriodFundingMissing from './J6PeriodFundingMissing.vue'
import J6PeriodFundingStep from './J6PeriodFundingStep.vue'
import J6SourceTable from './J6SourceTable.vue'
import { journalLineLabel, money } from './j6Labels'
import { deductibleFundedText } from './j6PeriodFunding'
import { contextMap, type J6SourceView } from './j6SourceView'
import { fiscalPeriodLabel } from '@/utils/accountingPeriod'

/**
 * Fondy a skupiny financování (kotva, členové, doložená úprava z dřívějška) a použití prostředků
 * (vazba výnosu na náklad). Řádky podkladu se vybírají z tabulky podkladů konceptu, ne zápisem
 * identifikátoru; částky se zadávají v Kč. Každá změna jde na server jednou dávkou a vrací nový koncept.
 */
const props = defineProps<{ supplierId: number; periodId: number; draft: J6Draft; editable: boolean; busy: boolean; section: 'pools' | 'links'; asOf?: string | null
  /** Změnou se stav záznamů proti období načte znovu; revize konceptu se při uložení k období nemění. */
  periodToken?: number }>()
const emit = defineEmits<{ changed: [envelope: J6DraftEnvelope]; failed: [error: unknown]; busy: [value: boolean]
  /** Karta změnila záznam uložený k období. */
  stored: [] }>()
const { t, locale } = useI18n()
const toast = useToast()
// Fond a vazba mají vlastní chybu částky i její id: hláška jednoho formuláře se nesmí ukázat ani odkázat u druhého.
const poolAmountErrorId = useId()
const linkAmountErrorId = useId()
const deductibleHintId = useId()
const linkAmountInput = useTemplateRef<HTMLInputElement>('linkAmountInput')
const lang = computed(() => locale.value)
const PAGE_LIMIT = 100
type PickTarget = 'anchor' | 'member' | 'source' | 'cost'

const pools = ref<J6PoolRow[]>([])
const links = ref<J6LinkRow[]>([])
/** Stav řádků stránky proti období a rozpracované uložení nebo použití jednoho z nich. */
const states = ref<Record<string, J6PeriodState>>({})
const step = ref<{ key: string; mode: 'save' | 'apply' } | null>(null)
const missingToken = ref(0)
/** Rozbalená karta převzetí průběžného čerpání z Grantů. */
const takingOver = ref(false)
/** PHP prázdnou mapu posílá jako []. */
const stateMap = (map: Record<string, J6PeriodState> | [] | undefined): Record<string, J6PeriodState> => !map || Array.isArray(map) ? {} : map
const stateOf = (key: string): J6PeriodState => states.value[key] ?? 'none'
const STATE_TONES = { none: 'neutral', same: 'success', equal: 'success', differs: 'warning', outdated: 'warning', cancelled: 'warning' } as const
/** Shodný převzatý záznam nemá co ukládat; zastaralý převzatý jde jen znovu použít. */
const periodSteps = (key: string): ('save' | 'apply')[] => {
  const state = stateOf(key)
  return state === 'same' ? [] : state === 'outdated' ? ['apply'] : state === 'none' || state === 'cancelled' ? ['save'] : ['save', 'apply']
}
const after = ref<string | null>(null)
/** Seznam fondů nebo vazeb se aspoň jednou načetl: do té doby se prázdný stav neukazuje. */
const loaded = ref(false)
const cursor = ref<string | null>(null)
const back = ref<(string | null)[]>([])
/** Řádky podkladu, které uživatel v této relaci vybral; z nich se skládá popis vybraného řádku. */
const known = ref<Record<string, J6SourceView>>({})
/** Popisy uložených řádků (kotvy, členové, vazby) ze stránek kolekcí podle současného deníku. */
const lineContext = ref<Record<string, J6LineContext>>({})
const picking = ref<PickTarget | null>(null)
/**
 * Výnos z dřívějšího období (dotace čerpaná i letos): kotva a člen fondu výnosů i zdroj vazby smějí být řádkem
 * podkladu potvrzeného posouzení minulého období. Vybírá se z jeho zmrazeného podkladu, ne zápisem čísla.
 */
const periods = ref<AccountingPeriod[]>([])
const pickPeriod = ref<number | null>(null)
const priorAssessment = ref<number | null>(null)
const priorMissing = ref(false)
let priorTicket = 0
let ticket = 0
let memberTicket = 0

const poolDraft = ref({ pool_kind: 'revenue' as J6PoolKind, anchor: '', evidence: '', review: false, reviewEvidence: '', reviewBasis: '', reviewAdjustment: '' })
const emptyLink = () => ({ source_id: '', cost_id: '', amount: '', deductible: '', evidence: '' })
const linkDraft = ref(emptyLink())
const editingLink = ref(false)
const poolAmountError = ref('')
const linkAmountError = ref('')
const linkInvalid = ref({ amount: false, deductible: false })
const memberPool = ref<J6PoolRow | null>(null)
const members = ref<J6MemberRow[]>([])
const memberAfter = ref<string | null>(null)
const memberCursor = ref<string | null>(null)
const memberBack = ref<(string | null)[]>([])

/** Kotva je členem fondu vždy; fond bez dalších řádků to má říct. */
const onlyAnchor = computed(() => !memberBack.value.length && !memberAfter.value && members.value.every(row => row.member_id === memberPool.value?.anchor))

const pickSpec = computed(() => {
  const target = picking.value
  if (!target) return null
  const kind: J6SourceRow['kind'] | null = target === 'source' ? 'revenue' : target === 'cost' ? 'expense'
    : target === 'anchor' ? poolDraft.value.pool_kind : memberPool.value?.pool_kind ?? null
  return { label: t('nonprofitTaxJ6.funding.pick.' + target), kind }
})
// Náklad vazby a fondy nákladů berou jen řádky tohoto období; dřívější čerpání sleduje výpočet jen u fondů výnosů.
const priorAllowed = computed(() => picking.value === 'source'
  || (picking.value === 'anchor' && poolDraft.value.pool_kind === 'revenue')
  || (picking.value === 'member' && memberPool.value?.pool_kind === 'revenue'))
const priorPeriods = computed(() => {
  const current = periods.value.find(period => period.id === props.periodId)
  return current ? periods.value.filter(period => period.ends_on < current.starts_on).sort((a, b) => b.starts_on.localeCompare(a.starts_on)) : []
})
// Příjem minulého roku mohl jít přes fond (druh přijetí), proto výběr z dřívějšího období druh nepředvyplňuje; platnost ověří náhled.
const priorPick = computed(() => pickSpec.value ? { label: pickSpec.value.label, kind: null } : null)
const priorEnd = computed(() => periods.value.find(period => period.id === pickPeriod.value)?.ends_on ?? null)
async function choosePeriod(id: number | null) {
  const current = ++priorTicket
  pickPeriod.value = id
  priorAssessment.value = null
  priorMissing.value = false
  if (id === null) return
  try {
    const history = await nonprofitTaxJ6Api.history(props.supplierId, id, null, 1)
    if (current !== priorTicket) return
    if (history.head?.status === 'confirmed') priorAssessment.value = history.head.assessment_id
    else priorMissing.value = true
  } catch (value) { if (current === priorTicket) emit('failed', value) }
}
function startPick(target: PickTarget) {
  void choosePeriod(null)
  picking.value = target
  if (!periods.value.length) void accountingApi.listPeriods().then(value => { periods.value = value }).catch(() => undefined)
}

function remember(page: { lines?: Record<string, J6LineContext> | [] }) {
  lineContext.value = { ...lineContext.value, ...contextMap(page.lines) }
}

/** Popis řádku podkladu: doklad, popis a částka, bez známého řádku jen číslo řádku deníku. */
function sourceLabel(id: string): string {
  if (!id) return ''
  const view = known.value[id]
  if (view) {
    const document = view.entry?.document_no || view.row.account_code
    return [document, view.entry?.description, money(locale.value, view.row.amount_cents)].filter(Boolean).join(' · ')
  }
  return journalLineLabel(t, locale.value, id, lineContext.value[id])
}
/** Zakládá se fond jen z oprav: kotvou je záporný řádek. Neznámá částka upozornění neskryje. */
const correctionsPool = computed(() => {
  const { pool_kind: kind, anchor } = poolDraft.value
  if (kind !== 'expense' || !anchor) return false
  return (known.value[anchor]?.row.amount_cents ?? lineContext.value[anchor]?.amount_cents ?? -1) < 0
})
function assign(target: PickTarget | null, id: string) {
  if (target === 'anchor') poolDraft.value.anchor = id
  else if (target === 'source') linkDraft.value.source_id = id
  else if (target === 'cost') linkDraft.value.cost_id = id
  else if (target === 'member') void changeMember(id)
}
function picked(view: J6SourceView) {
  known.value = { ...known.value, [view.row.id]: view }
  const target = picking.value
  picking.value = null
  assign(target, view.row.id)
}

// Starší odpověď (souběh „Další“ a obnovy po nové revizi) nesmí přepsat novější.
async function load(position: string | null) {
  const current = ++ticket
  try {
    if (props.section === 'pools') {
      const page = await nonprofitTaxJ6Api.fundingPools(props.supplierId, props.periodId, props.draft.id, position, PAGE_LIMIT)
      if (current !== ticket) return
      remember(page)
      pools.value = page.rows
      states.value = stateMap(page.period_states)
      after.value = page.after
    } else {
      const page = await nonprofitTaxJ6Api.fundingLinks(props.supplierId, props.periodId, props.draft.id, position, PAGE_LIMIT)
      if (current !== ticket) return
      remember(page)
      links.value = page.rows
      states.value = stateMap(page.period_states)
      after.value = page.after
    }
    cursor.value = position
    loaded.value = true
  } catch (value) { if (current === ticket) emit('failed', value) }
}
async function next() {
  if (!after.value) return
  back.value.push(cursor.value)
  await load(after.value)
}
async function previous() {
  const position = back.value.pop()
  if (position === undefined) return
  await load(position)
}
/** Uložení k období obsah konceptu nemění, jen stav proti období: seznam zůstane na své stránce. */
function reloadPeriod() {
  missingToken.value++
  void load(cursor.value)
}
function periodDone() {
  reloadPeriod()
  emit('stored')
}
async function mutate(run: () => Promise<J6DraftEnvelope>, done?: () => void, notice?: string) {
  if (props.busy) return
  emit('busy', true)
  try {
    const next = await run()
    if (next.draft.id === props.draft.id && next.draft.revision_no === props.draft.revision_no) {
      toast.info(t('nonprofitTaxJ6.funding.membersUnchanged'))
      return
    }
    done?.()
    if (notice) toast.success(notice)
    emit('changed', next)
  } catch (value) { emit('failed', value) }
  finally { emit('busy', false) }
}

/** Povinná částka v Kč na haléře; null = prázdná nebo neplatná. */
function cents(value: string): number | null {
  if (!value.trim()) return null
  try { return parseCents(value) } catch { return null }
}

function savePool() {
  poolAmountError.value = ''
  if (!props.editable || !poolDraft.value.anchor || !poolDraft.value.evidence.trim()) return
  let review: { evidence: string; legal_basis: string; adjustment_cents: number } | undefined
  if (poolDraft.value.review) {
    const adjustment = cents(poolDraft.value.reviewAdjustment)
    if (adjustment === null) { poolAmountError.value = t('nonprofitTaxJ6.funding.amountInvalid'); return }
    review = { evidence: poolDraft.value.reviewEvidence.trim(), legal_basis: poolDraft.value.reviewBasis.trim(), adjustment_cents: adjustment }
  }
  const payload = { evidence: poolDraft.value.evidence.trim(), ...(review ? { prior_period_review: review } : {}) }
  const body = { expected_revision: props.draft.revision_no, upserts: [{ pool_kind: poolDraft.value.pool_kind, anchor: poolDraft.value.anchor, payload }], deletes: [] }
  void mutate(() => nonprofitTaxJ6Api.patchFundingPools(props.supplierId, props.periodId, props.draft.id, body), undefined, t('nonprofitTaxJ6.funding.poolSaved'))
}
function editPool(row: J6PoolRow) {
  const review = row.payload.prior_period_review
  poolDraft.value = { pool_kind: row.pool_kind, anchor: row.anchor, evidence: row.payload.evidence, review: !!review,
    reviewEvidence: review?.evidence ?? '', reviewBasis: review?.legal_basis ?? '',
    reviewAdjustment: review && Number.isSafeInteger(review.adjustment_cents) ? centsText(review.adjustment_cents) : '' }
}
function deletePool(row: J6PoolRow) {
  const body = { expected_revision: props.draft.revision_no, upserts: [], deletes: [{ pool_kind: row.pool_kind, anchor: row.anchor }] }
  // Smazaný fond už členy nemá: seznam členů zavřít, aby obnova po nové revizi nečetla neexistující fond.
  void mutate(() => nonprofitTaxJ6Api.patchFundingPools(props.supplierId, props.periodId, props.draft.id, body), () => {
    if (memberPool.value?.pool_kind === row.pool_kind && memberPool.value.anchor === row.anchor) { memberPool.value = null; members.value = [] }
  })
}
function cancelLinkEdit() {
  editingLink.value = false
  linkDraft.value = emptyLink()
  linkAmountError.value = ''
  linkInvalid.value = { amount: false, deductible: false }
}
function saveLink() {
  linkAmountError.value = ''
  linkInvalid.value = { amount: false, deductible: false }
  if (!props.editable || !linkDraft.value.source_id || !linkDraft.value.cost_id || !linkDraft.value.evidence.trim()) return
  const amount = cents(linkDraft.value.amount)
  // Prázdné pole údaj neodešle: nula je tvrzení uživatele, chybějící údaj si výpočet u částečně uznatelného nákladu vyžádá.
  const stated = !!linkDraft.value.deductible.trim()
  const deductible = cents(linkDraft.value.deductible)
  linkInvalid.value = { amount: amount === null, deductible: stated && deductible === null }
  if (amount === null || linkInvalid.value.deductible) { linkAmountError.value = t('nonprofitTaxJ6.funding.amountInvalid'); return }
  const payload = { amount_cents: amount, evidence: linkDraft.value.evidence.trim(), ...(deductible === null ? {} : { deductible_funded_cents: deductible }) }
  const body = { expected_revision: props.draft.revision_no, upserts: [{ source_id: linkDraft.value.source_id, cost_id: linkDraft.value.cost_id, payload }], deletes: [] }
  void mutate(() => nonprofitTaxJ6Api.patchFundingLinks(props.supplierId, props.periodId, props.draft.id, body), editingLink.value ? cancelLinkEdit : undefined, t('nonprofitTaxJ6.funding.linkSaved'))
}
/** Uloženou vazbu vrátí do formuláře; uložením se zapíše celá jako ruční, i když pochází ze záznamu období. */
function editLink(row: J6LinkRow) {
  if (!props.editable || props.busy) return
  linkAmountError.value = ''
  linkInvalid.value = { amount: false, deductible: false }
  editingLink.value = true
  linkDraft.value = { source_id: row.source_id, cost_id: row.cost_id, amount: centsText(row.payload.amount_cents),
    deductible: centsText(row.payload.deductible_funded_cents ?? undefined), evidence: row.payload.evidence }
  linkAmountInput.value?.focus()
}
function deleteLink(row: J6LinkRow) {
  const body = { expected_revision: props.draft.revision_no, upserts: [], deletes: [{ source_id: row.source_id, cost_id: row.cost_id }] }
  void mutate(() => nonprofitTaxJ6Api.patchFundingLinks(props.supplierId, props.periodId, props.draft.id, body))
}

async function loadMembers(position: string | null) {
  const pool = memberPool.value
  if (!pool) return
  const current = ++memberTicket
  try {
    const page = await nonprofitTaxJ6Api.fundingMembers(props.supplierId, props.periodId, props.draft.id, pool.pool_kind, pool.anchor, position, PAGE_LIMIT)
    if (current !== memberTicket || memberPool.value !== pool) return
    remember(page)
    members.value = page.rows
    memberAfter.value = page.after
    memberCursor.value = position
  } catch (value) { if (current === memberTicket) emit('failed', value) }
}
function showMembers(row: J6PoolRow) {
  memberPool.value = row
  memberBack.value = []
  void loadMembers(null)
}
async function membersNext() {
  if (!memberAfter.value) return
  memberBack.value.push(memberCursor.value)
  await loadMembers(memberAfter.value)
}
async function membersPrevious() {
  const position = memberBack.value.pop()
  if (position === undefined) return
  await loadMembers(position)
}
async function changeMember(id: string, remove = false) {
  const pool = memberPool.value
  if (!pool || !id || !props.editable) return
  await mutate(() => nonprofitTaxJ6Api.patchFundingMembers(props.supplierId, props.periodId, props.draft.id, pool.pool_kind, pool.anchor,
    { expected_revision: props.draft.revision_no, upserts: remove ? [] : [id], deletes: remove ? [id] : [] }), undefined,
  remove ? undefined : t('nonprofitTaxJ6.funding.memberAdded'))
}

// Nová revize konceptu (i po vlastní změně): seznamy znovu od začátku, vybrané řádky a jejich popisy zůstanou.
// Změna uložených záznamů shora revizi nemění: seznam zůstane na své stránce, rozevřený krok stojí na dřívějším stavu.
watch(() => [props.draft.revision_no, props.periodToken], ([revision], [previous]) => {
  step.value = null
  if (revision === previous) return reloadPeriod()
  if (editingLink.value) cancelLinkEdit()
  links.value = []
  back.value = []
  void load(null)
  if (memberPool.value) {
    memberBack.value = []
    void loadMembers(null)
  }
})
onMounted(() => { void load(null) })
</script>

<template>
  <section class="space-y-4" :data-test="'j6-funding-' + section">
    <template v-if="picking && pickSpec">
      <label v-if="priorAllowed && priorPeriods.length" :class="formLabel" class="block max-w-xs">{{ t('nonprofitTaxJ6.funding.pickPeriod') }}
        <select :value="pickPeriod ?? ''" data-test="pick-period" :class="formInput" class="mt-1"
          @change="choosePeriod(Number(($event.target as HTMLSelectElement).value) || null)">
          <option value="">{{ t('nonprofitTaxJ6.funding.thisPeriod') }}</option>
          <option v-for="period in priorPeriods" :key="period.id" :value="period.id">{{ fiscalPeriodLabel(period.fiscal_year) }}</option>
        </select>
      </label>
      <J6SourceTable v-if="pickPeriod === null" :supplier-id="supplierId" :period-id="periodId" :draft-id="draft.id" :pick="pickSpec" :url-sync="false" :as-of="asOf"
        @pick="picked" @cancel-pick="picking = null" @failed="(value: unknown) => emit('failed', value)" />
      <J6SourceTable v-else-if="priorAssessment" :key="'prior:' + priorAssessment" :supplier-id="supplierId" :period-id="pickPeriod" :assessment-id="priorAssessment"
        :pick="priorPick" :url-sync="false" :as-of="priorEnd" @pick="picked" @cancel-pick="picking = null" @failed="(value: unknown) => emit('failed', value)" />
      <div v-else-if="priorMissing" data-test="pick-prior-missing" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-neutral-200 bg-surface p-3 text-sm text-neutral-600">
        <span>{{ t('nonprofitTaxJ6.funding.priorMissing') }}</span>
        <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" @click="picking = null">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t('nonprofitTaxJ6.cancel') }}
        </button>
      </div>
    </template>

    <template v-else>
    <J6PeriodFundingMissing :supplier-id="supplierId" :period-id="periodId" :draft="draft" :editable="editable" :busy="busy" :reload-token="missingToken"
      @changed="value => emit('changed', value)" @done="load(cursor); emit('stored')" @failed="(value: unknown) => emit('failed', value)" @busy="value => emit('busy', value)" />
    <!-- Zapsaná revize, volby i zdroje platí jen pro jeden koncept, jiný dostane novou kartu. -->
    <J6FundingTakeoverCard v-if="takingOver" :key="`${supplierId}-${periodId}-${draft.id}`" :supplier-id="supplierId" :period-id="periodId" :draft="draft" :editable="editable" :busy="busy"
      @changed="value => emit('changed', value)" @failed="(value: unknown) => emit('failed', value)" @busy="value => emit('busy', value)" @close="takingOver = false" />
    <button v-else-if="editable" type="button" data-test="takeover-open-card" class="whitespace-nowrap" :class="btnOutline('primary')" :disabled="busy" @click="takingOver = true">
      <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.download" /></svg>{{ t('nonprofitTaxJ6.takeover.title') }}
    </button>
    <template v-if="section === 'pools'">
      <div class="grid gap-3 rounded-lg border border-neutral-200 bg-surface p-4 md:grid-cols-2">
        <label :class="formLabel">{{ t('nonprofitTaxJ6.poolKind') }}
          <select v-model="poolDraft.pool_kind" data-test="pool-kind" :class="formInput" class="mt-1" @change="poolDraft.anchor = ''">
            <option v-for="kind in (['revenue', 'expense'] as const)" :key="kind" :value="kind">{{ t('nonprofitTaxJ6.funding.poolKinds.' + kind) }}</option>
          </select>
        </label>
        <div :class="formLabel">{{ t('nonprofitTaxJ6.anchor') }}
          <div class="mt-1 flex flex-wrap items-center gap-2">
            <span data-test="pool-anchor" class="text-sm text-neutral-800">{{ sourceLabel(poolDraft.anchor) || t('nonprofitTaxJ6.funding.notChosen') }}</span>
            <button type="button" data-test="pick-anchor" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="!editable" @click="startPick('anchor')">
              <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.search" /></svg>{{ t('nonprofitTaxJ6.funding.choose') }}
            </button>
          </div>
        </div>
        <div v-if="poolDraft.pool_kind === 'expense'" data-test="expense-pool-notes" class="space-y-2 text-sm md:col-span-2">
          <p class="text-neutral-600">{{ t('nonprofitTaxJ6.funding.expensePoolHint') }}</p>
          <p v-if="correctionsPool" role="note" data-test="corrections-pool-warning" class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-warning-800">{{ t('nonprofitTaxJ6.funding.correctionsPoolWarning') }}</p>
        </div>
        <label :class="formLabel" class="md:col-span-2">{{ t('nonprofitTaxJ6.evidence') }}<textarea v-model="poolDraft.evidence" data-test="pool-evidence" rows="2" maxlength="2000" :class="formTextarea" class="mt-1" /></label>
        <label class="flex items-center gap-2 text-sm md:col-span-2"><input v-model="poolDraft.review" data-test="pool-review" type="checkbox" />{{ t('nonprofitTaxJ6.priorReview') }}</label>
        <template v-if="poolDraft.review">
          <label :class="formLabel">{{ t('nonprofitTaxJ6.legalBasis') }}<input v-model="poolDraft.reviewBasis" maxlength="2000" :class="formInput" class="mt-1" /></label>
          <label :class="formLabel">{{ t('nonprofitTaxJ6.funding.adjustment') }}<input v-model="poolDraft.reviewAdjustment" data-test="pool-adjustment" inputmode="decimal" :class="formInput" class="mt-1"
            :aria-invalid="poolAmountError ? 'true' : undefined" :aria-describedby="poolAmountError ? poolAmountErrorId : undefined" /></label>
          <label :class="formLabel" class="md:col-span-2">{{ t('nonprofitTaxJ6.reviewEvidence') }}<textarea v-model="poolDraft.reviewEvidence" rows="2" maxlength="2000" :class="formTextarea" class="mt-1" /></label>
        </template>
        <FieldNote :id="poolAmountErrorId" role="alert" data-test="amount-error" class="md:col-span-2" :error="poolAmountError" />
        <div class="md:col-span-2">
          <button type="button" data-test="pool-save" class="whitespace-nowrap" :class="btnFilled('success')" :disabled="!editable || busy || !poolDraft.anchor || !poolDraft.evidence.trim()" @click="savePool">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.save') }}
          </button>
        </div>
      </div>
      <article v-for="row in pools" :key="row.pool_kind + ':' + row.anchor" data-test="pool-row" class="rounded-lg border border-neutral-200 bg-surface p-4">
        <div class="flex flex-wrap items-start justify-between gap-2">
          <div>
            <strong>{{ t('nonprofitTaxJ6.funding.poolKinds.' + row.pool_kind) }} · {{ sourceLabel(row.anchor) }}</strong>
            <StatusBadge :tone="STATE_TONES[stateOf(row.pool_kind + '|' + row.anchor)]" class="ml-2" data-test="period-state">{{ t('nonprofitTaxPeriodRecords.funding.states.' + stateOf(row.pool_kind + '|' + row.anchor)) }}</StatusBadge>
            <p class="text-sm text-neutral-600">{{ row.payload.evidence }}</p>
            <p v-if="row.payload.prior_period_review" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.funding.adjustment') }}: <span class="font-mono">{{ money(lang, row.payload.prior_period_review.adjustment_cents) }}</span></p>
          </div>
          <div class="flex flex-wrap gap-2">
            <button v-for="mode in periodSteps(row.pool_kind + '|' + row.anchor)" :key="mode" type="button" :data-test="'period-' + mode" class="whitespace-nowrap" :class="btnOutline(mode === 'save' ? 'success' : 'primary')" :disabled="!editable || busy" @click="step = { key: row.pool_kind + '|' + row.anchor, mode }"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="mode === 'save' ? ICONS.archive : ICONS.download" /></svg>{{ t(`nonprofitTaxPeriodRecords.funding.${mode}.action`) }}</button>
            <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" data-test="pool-members" @click="showMembers(row)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.eye" /></svg>{{ t('nonprofitTaxJ6.funding.members') }}</button>
            <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" @click="editPool(row)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.edit" /></svg>{{ t('nonprofitTaxJ6.edit') }}</button>
            <button type="button" class="whitespace-nowrap" data-test="pool-delete" :class="btnOutline('danger')" :disabled="!editable || busy" @click="deletePool(row)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.trash" /></svg>{{ t('nonprofitTaxJ6.remove') }}</button>
          </div>
        </div>
        <J6PeriodFundingStep v-if="step?.key === row.pool_kind + '|' + row.anchor" :key="step.mode" :supplier-id="supplierId" :period-id="periodId" :draft="draft" kind="pool" :record-key="step.key" :mode="step.mode" :disabled="busy"
          @changed="value => emit('changed', value)" @done="periodDone" @failed="(value: unknown) => emit('failed', value)" @busy="value => emit('busy', value)" @close="step = null" />
      </article>
      <EmptyState v-if="loaded && !pools.length && !back.length" data-test="pools-empty" icon="archive" :title="t('nonprofitTaxJ6.funding.noPools')" :message="t('nonprofitTaxJ6.funding.noPoolsHint')" dense boxed />
      <div v-if="memberPool" data-test="pool-member-list" class="space-y-3 rounded-lg border border-neutral-200 bg-surface p-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <h3 class="font-semibold">{{ t('nonprofitTaxJ6.funding.membersOf', { pool: sourceLabel(memberPool.anchor) }) }}</h3>
          <button type="button" data-test="pick-member" class="whitespace-nowrap" :class="btnOutline('success')" :disabled="!editable || busy" @click="startPick('member')">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.plus" /></svg>{{ t('nonprofitTaxJ6.addMember') }}
          </button>
        </div>
        <div v-for="row in members" :key="row.member_id" class="flex flex-wrap items-center justify-between gap-2 border-t border-neutral-100 py-2">
          <span class="text-sm">{{ sourceLabel(row.member_id) }}<StatusBadge v-if="row.member_id === memberPool.anchor" tone="neutral" class="ml-2" data-test="member-anchor">{{ t('nonprofitTaxJ6.anchor') }}</StatusBadge></span>
          <button v-if="row.member_id !== memberPool.anchor" type="button" data-test="member-remove" class="whitespace-nowrap" :class="btnOutline('danger')" :disabled="!editable || busy" @click="changeMember(row.member_id, true)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.trash" /></svg>{{ t('nonprofitTaxJ6.remove') }}</button>
        </div>
        <EmptyState v-if="onlyAnchor" data-test="members-empty" icon="inbox" :title="t('nonprofitTaxJ6.funding.noMembers')" dense />
        <div class="flex flex-wrap gap-2">
          <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="!memberBack.length" @click="membersPrevious"><svg class="h-4 w-4 shrink-0 rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.previous') }}</button>
          <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="!memberAfter" @click="membersNext"><svg class="h-4 w-4 shrink-0 -rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.next') }}</button>
        </div>
      </div>
    </template>

    <template v-else>
      <div class="grid gap-3 rounded-lg border border-neutral-200 bg-surface p-4 md:grid-cols-2">
        <div v-for="target in (['source', 'cost'] as const)" :key="target" :class="formLabel">{{ t('nonprofitTaxJ6.funding.link.' + target) }}
          <div class="mt-1 flex flex-wrap items-center gap-2">
            <span :data-test="'link-' + target" class="text-sm text-neutral-800">{{ sourceLabel(target === 'source' ? linkDraft.source_id : linkDraft.cost_id) || t('nonprofitTaxJ6.funding.notChosen') }}</span>
            <button type="button" :data-test="'pick-' + target" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="!editable || busy || editingLink" @click="startPick(target)">
              <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.search" /></svg>{{ t('nonprofitTaxJ6.funding.choose') }}
            </button>
          </div>
        </div>
        <label :class="formLabel">{{ t('nonprofitTaxJ6.funding.amount') }}<input ref="linkAmountInput" v-model="linkDraft.amount" data-test="link-amount" inputmode="decimal" :class="formInput" class="mt-1"
          :aria-invalid="linkInvalid.amount ? 'true' : undefined" :aria-describedby="linkInvalid.amount ? linkAmountErrorId : undefined" /></label>
        <div class="space-y-1">
          <label :class="formLabel">{{ t('nonprofitTaxJ6.funding.deductibleFunded') }}<input v-model="linkDraft.deductible" data-test="link-deductible" inputmode="decimal" :class="formInput" class="mt-1"
            :aria-invalid="linkInvalid.deductible ? 'true' : undefined" :aria-describedby="linkInvalid.deductible ? linkAmountErrorId + ' ' + deductibleHintId : deductibleHintId" /></label>
          <p :id="deductibleHintId" data-test="link-deductible-hint" class="text-xs text-neutral-600">{{ t('nonprofitTaxJ6.funding.deductibleHint') }}</p>
        </div>
        <label :class="formLabel" class="md:col-span-2">{{ t('nonprofitTaxJ6.evidence') }}<textarea v-model="linkDraft.evidence" data-test="link-evidence" rows="2" maxlength="2000" :class="formTextarea" class="mt-1" /></label>
        <FieldNote :id="linkAmountErrorId" role="alert" data-test="amount-error" class="md:col-span-2" :error="linkAmountError" />
        <div class="md:col-span-2 flex flex-wrap gap-2">
          <button type="button" data-test="link-save" class="whitespace-nowrap" :class="btnFilled('success')" :disabled="!editable || busy || !linkDraft.source_id || !linkDraft.cost_id || !linkDraft.evidence.trim()" @click="saveLink">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.save') }}
          </button>
          <button v-if="editingLink" type="button" data-test="link-cancel" :class="btnOutline('neutral')" :disabled="busy" @click="cancelLinkEdit">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t('nonprofitTaxJ6.cancel') }}
          </button>
        </div>
      </div>
      <article v-for="row in links" :key="row.source_id + ':' + row.cost_id" data-test="link-row" class="rounded-lg border border-neutral-200 bg-surface p-4">
        <div class="flex flex-wrap items-start justify-between gap-2">
          <div>
            <strong>{{ sourceLabel(row.source_id) }} → {{ sourceLabel(row.cost_id) }}</strong>
            <StatusBadge :tone="STATE_TONES[stateOf(row.source_id + '|' + row.cost_id)]" class="ml-2" data-test="period-state">{{ t('nonprofitTaxPeriodRecords.funding.states.' + stateOf(row.source_id + '|' + row.cost_id)) }}</StatusBadge>
            <p class="text-sm"><span class="font-mono">{{ money(lang, row.payload.amount_cents) }}</span> · {{ row.payload.evidence }}</p>
            <p data-test="link-row-deductible" class="text-sm text-neutral-600">{{ deductibleFundedText(t, lang, row.payload) }}</p>
          </div>
          <div class="flex flex-wrap gap-2">
            <button v-for="mode in periodSteps(row.source_id + '|' + row.cost_id)" :key="mode" type="button" :data-test="'period-' + mode" class="whitespace-nowrap" :class="btnOutline(mode === 'save' ? 'success' : 'primary')" :disabled="!editable || busy" @click="step = { key: row.source_id + '|' + row.cost_id, mode }"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="mode === 'save' ? ICONS.archive : ICONS.download" /></svg>{{ t(`nonprofitTaxPeriodRecords.funding.${mode}.action`) }}</button>
            <button type="button" class="whitespace-nowrap" data-test="link-edit" :class="btnOutline('neutral')" :disabled="!editable || busy" @click="editLink(row)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.edit" /></svg>{{ t('nonprofitTaxJ6.edit') }}</button>
            <button type="button" class="whitespace-nowrap" :class="btnOutline('danger')" :disabled="!editable || busy" @click="deleteLink(row)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.trash" /></svg>{{ t('nonprofitTaxJ6.remove') }}</button>
          </div>
        </div>
        <J6PeriodFundingStep v-if="step?.key === row.source_id + '|' + row.cost_id" :key="step.mode" :supplier-id="supplierId" :period-id="periodId" :draft="draft" kind="link" :record-key="step.key" :mode="step.mode" :disabled="busy"
          @changed="value => emit('changed', value)" @done="periodDone" @failed="(value: unknown) => emit('failed', value)" @busy="value => emit('busy', value)" @close="step = null" />
      </article>
      <EmptyState v-if="loaded && !links.length && !back.length" data-test="links-empty" icon="link" :title="t('nonprofitTaxJ6.funding.noLinks')" :message="t('nonprofitTaxJ6.funding.noLinksHint')" dense boxed />
    </template>
    </template>

    <div v-if="!picking" class="flex flex-wrap gap-2">
      <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="!back.length" @click="previous"><svg class="h-4 w-4 shrink-0 rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.previous') }}</button>
      <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="!after" @click="next"><svg class="h-4 w-4 shrink-0 -rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.next') }}</button>
    </div>
  </section>
</template>
