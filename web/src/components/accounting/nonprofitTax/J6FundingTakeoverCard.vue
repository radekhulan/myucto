<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { fundingWorkApi } from '@/api/nonprofitFundingWork'
import { nonprofitTaxFundingTakeoverApi, type TakeoverChoice, type TakeoverChoices, type TakeoverLink, type TakeoverPlan, type TakeoverReason, type TakeoverSource } from '@/api/nonprofitTaxFundingTakeover'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6Draft, J6DraftEnvelope } from '@/api/nonprofitTaxJ6Types'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { formControl } from '@/components/ui/formStyles'
import EmptyState from '@/components/ui/EmptyState.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import { useToast } from '@/composables/useToast'
import { money } from './j6Labels'
import { fundingKeyLabel, fundingLineLabel } from './j6PeriodFunding'
import { periodErrorMessage } from './j6PeriodRecords'

/**
 * Převzetí průběžného čerpání z Grantů do konceptu: výběr zdrojů, náhled s důvody a volbami, zápis najednou. Částky se tu neupravují,
 * od toho je formulář vazby v konceptu.
 */
const props = defineProps<{ supplierId: number; periodId: number; draft: J6Draft; editable: boolean; busy: boolean }>()
const emit = defineEmits<{ changed: [envelope: J6DraftEnvelope]; failed: [error: unknown]; busy: [value: boolean]; close: [] }>()
const { t, te, locale } = useI18n()
const toast = useToast()
/** Mez výběru na serveru. */
const MAX_SOURCES = 50
const PAGE = 100

const sources = shallowRef<{ id: number; title: string; contract_ref: string | null; provider_label: string }[] | null>(null)
const selected = ref<number[]>([])
const plan = shallowRef<TakeoverPlan | null>(null)
const choices = ref<TakeoverChoices>({ links: {}, sources: {}, pools: [] })
const shown = ref<Record<number, number>>({})
const failure = shallowRef<unknown>(null)
const loading = ref(false)
const running = ref(false)
const root = useTemplateRef<HTMLElement>('root')
let ticket = 0
const written = ref(false)
/** Komu řádek patří, i když ho server u zastaveného zdroje už nevrátí. */
const owners = new Map<string, number>()
let gone = false

const amount = (cents: number | null | undefined) => money(locale.value, cents)
const undecided = (link: TakeoverLink) => link.choice === null && (link.state === 'higher' || link.state === 'gone')
const openChoices = computed(() => plan.value?.sources.reduce((sum, source) => sum + source.links.filter(undecided).length, 0) ?? 0)
const locked = computed(() => loading.value || running.value || written.value || !props.editable)
const changes = computed(() => plan.value ? plan.value.pools.length + plan.value.sources.reduce((sum, source) => sum + source.links.filter(link => link.final_cents !== link.draft_cents).length, 0) : 0)
const rows = (source: TakeoverSource) => source.links.slice(0, shown.value[source.id] ?? PAGE)
const costLabel = (key: string) => fundingLineLabel(t, key.split('|').pop() ?? '', plan.value?.entries)
const choosable = (source: TakeoverSource) => source.links.some(link => link.state !== 'new' && link.state !== 'same')
const allChosen = computed(() => !!sources.value?.length && sources.value.slice(0, MAX_SOURCES).every(s => selected.value.includes(s.id)))

/** Důvod z Grantů má text v Grantech, ostatní tady. */
function reasonText(reason: TakeoverReason): string {
  if (reason.reason === 'work') {
    const key = ['nonprofitFunding.dim.reason_', 'nonprofitFunding.work.reason_', 'nonprofitFunding.work.state_'].map(prefix => prefix + reason.code).find(candidate => te(candidate))
    return t(key ?? 'nonprofitTaxJ6.takeover.why.work')
  }
  const key = 'nonprofitTaxJ6.takeover.why.' + reason.reason
  return t(reason.code && te(`${key}_${reason.code}`) ? `${key}_${reason.code}` : key, { amount: amount(reason.cents), free: amount(reason.free_cents), code: reason.code ?? '' })
}
/** Upozornění z Grantů. Opravu, která není v konceptu ve fondu, J6 nepřijme, i když ji Granty už započetly. */
function noticeText(source: TakeoverSource, notice: { code: string; cents: number }): string {
  const own = 'nonprofitTaxJ6.takeover.notice.' + notice.code
  const key = te(own) && (notice.code !== 'unlinked_correction' || source.unpooled) ? own : 'nonprofitFunding.dim.info_' + notice.code
  const text = te(key) ? t(key, { amount: amount(notice.cents) }) : notice.code
  if (notice.code !== 'unlinked_correction' || !source.outside.length) return text
  return [...source.unpooled ? [text] : [], t('nonprofitTaxJ6.takeover.notice.unlinked_outside')].join(' ')
}
/** Řádek, kterého se důvod týká: náklad, u chybějící opravy oprava. */
function reasonLine(reason: TakeoverReason & { key?: string }): string {
  const line = reason.correction_line_id ?? reason.line_id
  const id = line ? 'line:' + line : reason.key?.startsWith('line:') ? reason.key : ''
  return id ? fundingLineLabel(t, id, plan.value?.entries) + ': ' : ''
}

onMounted(async () => {
  root.value?.focus()
  try {
    const overview = await fundingWorkApi.overview(props.supplierId, props.periodId)
    sources.value = overview.sources.filter(source => source.status === 'active')
    selected.value = sources.value.slice(0, MAX_SOURCES).map(source => source.id)
  } catch (value) { failure.value = value }
})
onBeforeUnmount(() => {
  gone = true
  ticket++
  if (running.value) emit('busy', false)
})
function toggleAll() { selected.value = allChosen.value ? [] : (sources.value ?? []).slice(0, MAX_SOURCES).map(source => source.id) }

const body = () => ({ revision: props.draft.revision_no, sources: [...selected.value].sort((a, b) => a - b), choices: { links: { ...choices.value.links }, sources: { ...choices.value.sources }, pools: [...choices.value.pools] } })
async function load() {
  if (written.value) return
  const current = ++ticket
  loading.value = true
  failure.value = null
  try {
    const result = await nonprofitTaxFundingTakeoverApi.plan(props.supplierId, props.periodId, props.draft.id, body())
    if (current !== ticket) return
    plan.value = result
    for (const source of result.sources) for (const link of source.links) owners.set(link.key, source.id)
  } catch (value) {
    if (current !== ticket) return
    resetChoices()
    failure.value = value
    plan.value = null
    emit('failed', value)
  }
  finally { if (current === ticket) loading.value = false }
}
function choose(source: TakeoverSource, link: TakeoverLink | null, value: string) {
  const choice = value === '' ? null : value as TakeoverChoice
  if (link) {
    if (choice) choices.value.links[link.key] = choice
    else delete choices.value.links[link.key]
  } else {
    // Volba celého zdroje nahradí dřívější volby jeho řádků.
    for (const row of source.links) delete choices.value.links[row.key]
    if (choice) choices.value.sources[source.id] = choice
    else delete choices.value.sources[source.id]
  }
  void load()
}
/** Zastavený zdroj řádky nemá, volby by bez tohohle nešly vzít zpět. */
const ownChoices = (source: TakeoverSource) => Object.keys(choices.value.links).filter(key => owners.get(key) === source.id)
const chosen = (source: TakeoverSource) => choices.value.sources[source.id] !== undefined || ownChoices(source).length > 0
function forget(source: TakeoverSource) {
  for (const key of ownChoices(source)) delete choices.value.links[key]
  delete choices.value.sources[source.id]
  void load()
}
function join(source: TakeoverSource, on: boolean) {
  choices.value.pools = on ? [...choices.value.pools, source.id] : choices.value.pools.filter(id => id !== source.id)
  void load()
}
/** Jiný výběr zdrojů nebo jiná revize konceptu: náhled už neplatí. */
function resetChoices() {
  choices.value = { links: {}, sources: {}, pools: [] }
  shown.value = {}
  owners.clear()
}
watch(selected, () => { ticket++; loading.value = false; plan.value = null; resetChoices() }, { deep: true })
watch(() => props.draft.revision_no, () => {
  resetChoices()
  if (!running.value && selected.value.length && (plan.value || loading.value || failure.value)) void load()
})

async function run() {
  if (running.value || props.busy) return
  const preview = plan.value
  if (!written.value && (!preview || !props.editable || loading.value || openChoices.value || !changes.value)) return
  running.value = true
  failure.value = null
  emit('busy', true)
  const { supplierId, periodId, draft } = props
  try {
    if (!written.value && preview) {
      await nonprofitTaxFundingTakeoverApi.write(supplierId, periodId, draft.id, { ...body(), revision: preview.revision, hash: preview.hash })
      written.value = true
      plan.value = null
    }
    const envelope = await nonprofitTaxJ6Api.getDraft(supplierId, periodId, draft.id)
    if (gone) return
    toast.success(t('nonprofitTaxJ6.takeover.done'))
    emit('changed', envelope)
    emit('close')
  } catch (value) {
    resetChoices()
    failure.value = value
    plan.value = null
    emit('failed', value)
  } finally {
    running.value = false
    if (!gone) emit('busy', false)
  }
}
</script>

<template>
  <section ref="root" tabindex="-1" data-test="funding-takeover" class="space-y-4 rounded-lg border border-primary-200 bg-surface p-4 text-sm focus:outline-none">
    <div>
      <h3 class="text-base font-semibold">{{ t('nonprofitTaxJ6.takeover.title') }}</h3>
      <p class="mt-1 text-neutral-600">{{ t('nonprofitTaxJ6.takeover.help') }}</p>
      <p data-test="takeover-proposal" class="mt-1 text-neutral-600">{{ t('nonprofitTaxJ6.takeover.proposal') }}</p>
    </div>

    <p v-if="!sources && !failure" role="status" class="text-neutral-600">{{ t('nonprofitTaxJ6.loading') }}</p>
    <EmptyState v-else-if="sources && !sources.length" data-test="takeover-empty" icon="inbox" :title="t('nonprofitTaxJ6.takeover.noSources')" :message="t('nonprofitTaxJ6.takeover.noSourcesHint')" dense />
    <fieldset v-else-if="sources" class="space-y-2" :disabled="locked">
      <legend class="font-medium">{{ t('nonprofitTaxJ6.takeover.choose') }}</legend>
      <label v-if="sources.length > 1" class="flex items-center gap-2"><input type="checkbox" data-test="takeover-all" :checked="allChosen" @change="toggleAll" />{{ sources.length > MAX_SOURCES ? t('nonprofitTaxJ6.takeover.first', { count: MAX_SOURCES }) : t('nonprofitTaxJ6.takeover.all') }}</label>
      <label v-for="source in sources" :key="source.id" class="flex items-start gap-2"><input v-model="selected" type="checkbox" class="mt-0.5" :value="source.id" :data-source="source.id" :disabled="!selected.includes(source.id) && selected.length >= MAX_SOURCES" />
        <span class="min-w-0 break-words">{{ source.title }}<span class="text-neutral-600"> · {{ source.provider_label }}<template v-if="source.contract_ref"> · {{ source.contract_ref }}</template></span></span></label>
      <p v-if="sources.length > MAX_SOURCES" class="text-xs text-neutral-600">{{ t('nonprofitTaxJ6.takeover.limit', { count: MAX_SOURCES }) }}</p>
    </fieldset>

    <p v-if="failure" role="alert" data-test="takeover-error" class="text-danger-700">{{ written ? t('nonprofitTaxJ6.takeover.savedReloadFailed') : periodErrorMessage(t, te, failure) }}</p>
    <p v-if="loading" role="status" class="text-neutral-600">{{ t('nonprofitTaxJ6.takeover.counting') }}</p>

    <template v-if="plan">
      <article v-for="source in plan.sources" :key="source.id" data-test="takeover-source" class="space-y-2 rounded-lg border border-neutral-200 p-3">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
          <h4 class="min-w-0 break-words font-semibold">{{ source.title }}</h4>
          <StatusBadge :tone="source.state === 'ready' ? 'success' : 'warning'">{{ t('nonprofitTaxJ6.takeover.' + source.state) }}</StatusBadge>
        </div>
        <div v-if="source.state === 'ready'" data-test="takeover-amounts">
          <p>{{ t('nonprofitTaxJ6.takeover.' + (source.eligible_cents === null ? 'linked' : 'eligible'), { amount: amount(source.eligible_cents ?? source.cents), received: amount(source.received_cents) }) }}</p>
          <p v-if="source.links.some(undecided)" data-test="takeover-total" class="text-warning-700">{{ t('nonprofitTaxJ6.takeover.totalOpen', { count: source.links.filter(undecided).length }) }}</p>
          <p v-else data-test="takeover-total">{{ t('nonprofitTaxJ6.takeover.total', { amount: amount(source.final_cents) }) }}
            <template v-if="source.unused_cents > 0"> {{ t('nonprofitTaxJ6.takeover.unused', { amount: amount(source.unused_cents) }) }}</template></p>
        </div>
        <ul v-if="source.blocks.length" data-test="takeover-blocks" class="list-disc space-y-0.5 pl-4 text-warning-700">
          <li v-for="(reason, index) in source.blocks" :key="index">{{ reasonLine(reason) }}{{ reasonText(reason) }}
            <span v-for="key in reason.pools ?? []" :key="key" class="block">{{ fundingKeyLabel(t, 'pool', key, plan.entries) }}</span>
            <span v-for="id in [...reason.incomes ?? [], ...reason.costs ?? []]" :key="id" class="block">{{ fundingLineLabel(t, id, plan.entries) }}</span></li>
        </ul>
        <button v-if="source.state === 'blocked' && chosen(source)" type="button" data-test="takeover-forget" class="whitespace-nowrap" :class="btnOutline('warning')" :disabled="locked" @click="forget(source)">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.uturn" /></svg>{{ t('nonprofitTaxJ6.takeover.forget') }}
        </button>
        <p v-if="source.affects_base" data-test="takeover-affects-base" class="text-warning-700">{{ t('nonprofitTaxJ6.takeover.affectsBase') }}</p>
        <div v-if="source.skipped.length" data-test="takeover-skipped">
          <p>{{ t('nonprofitTaxJ6.takeover.skipped') }}</p>
          <ul class="list-disc space-y-0.5 pl-4 text-neutral-700"><li v-for="reason in source.skipped" :key="reason.key">{{ reasonLine(reason) }}<span class="font-mono">{{ amount(reason.cents) }}</span> · {{ reasonText(reason) }}
            <span v-for="key in reason.pools ?? []" :key="key" class="block">{{ fundingKeyLabel(t, 'pool', key, plan.entries) }}</span></li></ul>
        </div>
        <ul v-if="source.notices.length" data-test="takeover-notices" class="space-y-0.5 text-xs text-neutral-600"><li v-for="notice in source.notices" :key="notice.code">{{ noticeText(source, notice) }}</li></ul>
        <label v-if="source.unlinked.length" class="flex items-start gap-2"><input type="checkbox" class="mt-0.5" data-test="takeover-join" :checked="source.joined || choices.pools.includes(source.id)" :disabled="locked || source.joined && !choices.pools.includes(source.id)" @change="join(source, ($event.target as HTMLInputElement).checked)" />
          <span>{{ t('nonprofitTaxJ6.takeover.join') }}</span></label>

        <label v-if="choosable(source)" class="flex flex-wrap items-center gap-2">{{ t('nonprofitTaxJ6.takeover.wholeSource') }}
          <select data-test="takeover-source-choice" :class="formControl" :value="choices.sources[source.id] ?? ''" :disabled="locked" @change="choose(source, null, ($event.target as HTMLSelectElement).value)">
            <option value="">{{ t('nonprofitTaxJ6.takeover.byRow') }}</option><option value="keep">{{ t('nonprofitTaxJ6.takeover.keep') }}</option><option value="use">{{ t('nonprofitTaxJ6.takeover.use') }}</option>
          </select></label>
        <ul v-if="source.links.length" class="divide-y divide-neutral-100">
          <li v-for="link in rows(source)" :key="link.key" data-test="takeover-link" class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1 py-2">
            <div class="min-w-0 flex-1 basis-60">
              <span class="break-words">{{ costLabel(link.key) }}</span>
              <p v-if="link.state !== 'new'" class="text-xs" :class="undecided(link) ? 'text-warning-700' : 'text-neutral-600'">{{ t('nonprofitTaxJ6.takeover.state.' + (link.state === 'gone' && link.claimed_cents !== null ? 'unfunded' : link.state), { draft: amount(link.draft_cents), amount: amount(link.cents), claimed: amount(link.claimed_cents) }) }}</p>
              <p v-if="link.state !== 'gone' && link.claimed_cents !== null && link.claimed_cents !== link.cents" data-test="takeover-claimed" class="text-xs text-neutral-600">{{ t('nonprofitTaxJ6.takeover.claimed', { claimed: amount(link.claimed_cents), amount: amount(link.cents) }) }}</p>
              <p v-if="link.deductible" data-test="takeover-deductible" class="text-xs text-warning-700">{{ link.deductible.decided ? t('nonprofitTaxJ6.takeover.deductible', { min: amount(link.deductible.min_cents), max: amount(link.deductible.max_cents) }) : t('nonprofitTaxJ6.takeover.undecidedCost') }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
              <select v-if="link.state !== 'new' && link.state !== 'same'" data-test="takeover-choice" :aria-label="t('nonprofitTaxJ6.takeover.rowChoice', { line: costLabel(link.key) })" :class="formControl" :value="link.choice ?? ''" :disabled="locked"
                @change="choose(source, link, ($event.target as HTMLSelectElement).value)">
                <option v-if="link.choice === null || choices.links[link.key]" value="">{{ t('nonprofitTaxJ6.takeover.' + (link.state === 'lower' ? 'leave' : 'pick')) }}</option><option value="keep">{{ t('nonprofitTaxJ6.takeover.keep') }}</option><option value="use">{{ t('nonprofitTaxJ6.takeover.' + (link.state === 'gone' ? 'remove' : 'use')) }}</option>
              </select>
              <span data-test="takeover-final" class="whitespace-nowrap font-mono tabular-nums">{{ undecided(link) ? '—' : link.final_cents === 0 ? t('nonprofitTaxJ6.takeover.removed') : amount(link.final_cents) }}</span>
            </div>
          </li>
        </ul>
        <button v-if="source.links.length > (shown[source.id] ?? PAGE)" type="button" data-test="takeover-more" class="whitespace-nowrap" :class="btnOutline('neutral')" @click="shown[source.id] = (shown[source.id] ?? PAGE) + PAGE">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.takeover.more', { shown: rows(source).length, total: source.links.length }) }}
        </button>
      </article>

      <div v-if="plan.pools.length" data-test="takeover-pools">
        <p class="font-medium">{{ t('nonprofitTaxJ6.takeover.pools') }}</p>
        <ul class="list-disc space-y-0.5 pl-4"><li v-for="pool in plan.pools.slice(0, PAGE)" :key="pool.key">{{ fundingKeyLabel(t, 'pool', pool.key, plan.entries) }} · {{ t('nonprofitTaxJ6.takeover.added', { count: pool.added.length }) }}</li></ul>
        <p v-if="plan.pools.length > PAGE" class="text-xs text-neutral-600">{{ t('nonprofitTaxPeriodRecords.moreItems', { shown: PAGE, total: plan.pools.length }) }}</p>
      </div>
      <div v-if="plan.corrections.count" data-test="takeover-corrections" class="text-warning-700">
        <p>{{ t('nonprofitTaxJ6.takeover.corrections', { count: plan.corrections.count }) }}</p>
        <ul class="list-disc space-y-0.5 pl-4"><li v-for="row in plan.corrections.rows" :key="row.source_id">{{ fundingLineLabel(t, row.source_id, plan.entries) }} · {{ row.account_code }} · <span class="font-mono">{{ amount(row.cents) }}</span></li></ul>
        <p v-if="plan.corrections.count > plan.corrections.rows.length" class="text-xs">{{ t('nonprofitTaxPeriodRecords.moreItems', { shown: plan.corrections.rows.length, total: plan.corrections.count }) }}</p>
      </div>
      <p v-if="openChoices" role="status" data-test="takeover-open" class="text-warning-700">{{ t('nonprofitTaxJ6.takeover.open', { count: openChoices }) }}</p>
      <p v-else-if="!changes && !loading" role="status" data-test="takeover-nothing">{{ t('nonprofitTaxJ6.takeover.nothing') }}</p>
    </template>

    <div class="flex flex-wrap gap-2">
      <button v-if="written" type="button" data-test="takeover-reload" :class="btnOutline('primary')" :disabled="busy || running" @click="run">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.cycle" /></svg>{{ t('nonprofitTaxJ6.takeover.reloadDraft') }}
      </button>
      <button v-else-if="plan" type="button" data-test="takeover-run" class="whitespace-nowrap" :class="btnFilled('success')" :disabled="!editable || busy || running || loading || !!openChoices || !changes" @click="run">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.takeover.run') }}
      </button>
      <button v-else-if="sources?.length" type="button" data-test="takeover-plan" class="whitespace-nowrap" :class="btnFilled('primary')" :disabled="!editable || busy || loading || !selected.length" @click="load">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.eye" /></svg>{{ t('nonprofitTaxJ6.takeover.show') }}
      </button>
      <button type="button" data-test="takeover-close" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="running" @click="emit('close')">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t('common.close') }}
      </button>
    </div>
  </section>
</template>
