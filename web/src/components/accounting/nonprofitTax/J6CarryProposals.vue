<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6Draft, J6DraftEnvelope, J6PoolKind, J6Proposal, J6ProposalIdentity } from '@/api/nonprofitTaxJ6Types'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import { useToast } from '@/composables/useToast'
import { j6FieldLabel } from '@/utils/nonprofitTaxRestore'
import { titleLabel } from './j6Labels'
import { restoreNames, restoreRecordLabel, type RestoreNames } from './j6RestoreLabels'

/**
 * Návrhy přenosu po obnově konceptu (#451): rozhodnutí, činnosti a financování, která obnova
 * nepřevzala. Dokud nejsou vyřízené, server odmítne náhled i potvrzení posouzení. „Použít“ zapíše
 * původní obsah do konceptu (platnost ověří náhled), „Zahodit“ ho nepoužije (fakta převzatá obnovou zůstanou). Hromadná akce bere
 * zobrazené návrhy po dávkách nejvýše MAX_BATCH (limit serveru). Chyby hlásí pracovní plocha.
 */
const props = defineProps<{ supplierId: number; periodId: number; draft: J6Draft; count: number; disabled: boolean; disabledReason?: string }>()
const emit = defineEmits<{ resolved: [envelope: J6DraftEnvelope]; failed: [error: unknown]; busy: [busy: boolean]
  /** Běží zápis návrhů: plocha zatím nenačte přehled, odpojený seznam by výsledek ani chybu nepředal. */
  writing: [value: boolean] }>()
const { t, te, locale } = useI18n()
const toast = useToast()
const MAX_BATCH = 500

const rows = ref<J6Proposal[]>([])
const names = ref<RestoreNames>(restoreNames({}))
const after = ref<string | null>(null)
const loading = ref(false)
const retry = ref(false)
/** Návrhy čekající na potvrzení v dialogu (použít, nebo zahodit). */
const pending = ref<{ apply: J6Proposal[]; dismiss: J6Proposal[] } | null>(null)
let ticket = 0
let writing = false
function setWriting(value: boolean) {
  if (writing === value) return
  writing = value
  emit('writing', value)
}

const applicableRows = computed(() => rows.value.filter(applicable).slice(0, MAX_BATCH))
const shownBatch = computed(() => rows.value.slice(0, MAX_BATCH))

watch(() => [props.supplierId, props.periodId, props.draft.id, props.draft.revision_no].join(':'), () => { void load() })
watch(loading, value => emit('busy', value))
onMounted(() => { void load() })
// Pracovní plocha seznam odpojí i uprostřed požadavku (nové načtení přehledu); bez ohlášení by zůstala zablokovaná.
onBeforeUnmount(() => {
  ++ticket
  if (loading.value) emit('busy', false)
  setWriting(false)
})

/** Klíč návrhu: řádek, druh činnosti, druh fondu|kotva, nebo zdroj|náklad. */
function label(row: J6Proposal): string {
  const [first = '', second = ''] = row.record_key.split('|')
  const record = row.record_kind === 'activity' ? { activity_kind_id: first }
    : row.record_kind === 'pool' ? { pool_kind: first as J6PoolKind, anchor: second }
      : row.record_kind === 'link' ? { source_id: first, cost_id: second } : { source_id: first, row: row.detail.row }
  return restoreRecordLabel(t, locale.value, { ...record, vanished: row.vanished }, names.value)
}
function applicable(row: J6Proposal): boolean {
  return row.record_kind === 'activity' || row.candidate_key !== null
}
function identity(row: J6Proposal): J6ProposalIdentity {
  return { record_kind: row.record_kind, record_key: row.record_key }
}

async function load(cursor: string | null = null) {
  const current = ++ticket
  loading.value = true
  if (cursor === null) {
    pending.value = null
    after.value = null
    rows.value = []
    names.value = restoreNames({})
    retry.value = false
  }
  try {
    const page = await nonprofitTaxJ6Api.proposals(props.supplierId, props.periodId, props.draft.id, cursor)
    if (current !== ticket) return
    rows.value = cursor === null ? page.rows : [...rows.value, ...page.rows]
    names.value = restoreNames(page, cursor === null ? undefined : names.value)
    after.value = page.after
  } catch (value) {
    if (current === ticket) {
      retry.value = cursor === null
      emit('failed', value)
    }
  } finally {
    if (current === ticket) loading.value = false
  }
}
/** Vyřízení návrhů se nejdřív potvrdí v dialogu; zahození je nevratné. */
function resolve(apply: J6Proposal[], dismiss: J6Proposal[]) {
  if (props.disabled || loading.value || apply.length + dismiss.length === 0) return
  pending.value = { apply, dismiss }
}
const pendingCount = computed(() => pending.value ? pending.value.apply.length || pending.value.dismiss.length : 0)
const pendingApply = computed(() => !!pending.value?.apply.length)
async function confirmResolve() {
  const plan = pending.value
  if (!plan || props.disabled || loading.value) return
  const current = ++ticket
  loading.value = true
  setWriting(true)
  try {
    const envelope = await nonprofitTaxJ6Api.resolveProposals(props.supplierId, props.periodId, props.draft.id,
      { expected_revision: props.draft.revision_no, apply: plan.apply.map(identity), dismiss: plan.dismiss.map(identity) })
    setWriting(false)
    if (current !== ticket) return
    const count = plan.apply.length || plan.dismiss.length
    toast.success(t(plan.apply.length ? 'nonprofitTaxJ6.proposals.applied' : 'nonprofitTaxJ6.proposals.dismissed', { count }, count))
    emit('resolved', envelope)
  } catch (value) {
    setWriting(false)
    if (current === ticket) emit('failed', value)
  } finally {
    if (current === ticket) loading.value = false
    pending.value = null
  }
}
/** Stav verzí uložených k období se změnil, koncept ne. */
defineExpose({ reload: () => load() })
</script>

<template>
  <section data-test="carry-proposals" tabindex="-1" class="focus:outline-none space-y-3 rounded-lg border border-warning-300 bg-warning-50 p-4 text-sm text-warning-900">
    <div>
      <h3 class="text-base font-semibold">{{ t('nonprofitTaxJ6.proposals.title', { count: props.count }) }}</h3>
      <p class="mt-1 max-w-3xl">{{ t('nonprofitTaxJ6.proposals.help') }}</p>
    </div>
    <ul class="space-y-2">
      <li v-for="row in rows" :key="row.record_kind + '|' + row.record_key" data-test="carry-proposal" class="rounded-lg border border-warning-200 bg-surface p-3 text-neutral-800">
        <div class="flex flex-wrap items-start justify-between gap-2">
          <div>
            <p class="font-medium">{{ t('nonprofitTaxJ6.proposals.kinds.' + row.record_kind) }} · <span data-test="carry-proposal-label">{{ label(row) }}</span></p>
            <p class="text-xs text-neutral-600">{{ t('nonprofitTaxJ6.proposals.reasons.' + row.reason) }}</p>
            <p v-if="row.detail.title" data-test="carry-proposal-title" class="text-xs">{{ t('nonprofitTaxJ6.titleField') }}: {{ titleLabel(t, te, row.detail.title) }}</p>
            <p v-if="row.detail.review_fields?.length" class="text-xs text-warning-700">{{ t('nonprofitTaxJ6.restore.reviewFields', { fields: row.detail.review_fields.map(path => j6FieldLabel(t, te, path)).join(', ') }) }}</p>
            <p v-if="row.detail.period_record === 'superseded'" data-test="carry-proposal-superseded" class="text-xs text-warning-700">{{ t('nonprofitTaxPeriodRecords.proposalSuperseded') }}</p>
            <p v-if="row.detail.message" class="text-xs text-warning-700">{{ row.detail.message }}</p>
          </div>
          <div class="flex flex-wrap gap-2">
            <button v-if="applicable(row)" type="button" data-test="carry-proposal-apply" class="whitespace-nowrap" :class="btnOutline('success')" :disabled="props.disabled || loading" @click="resolve([row], [])">
              <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.proposals.apply') }}
            </button>
            <button type="button" data-test="carry-proposal-dismiss" class="whitespace-nowrap" :class="btnOutline('danger')" :disabled="props.disabled || loading" @click="resolve([], [row])">
              <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.trash" /></svg>{{ t('nonprofitTaxJ6.proposals.dismiss') }}
            </button>
          </div>
        </div>
      </li>
    </ul>
    <div class="flex flex-wrap gap-2">
      <button v-if="retry" type="button" data-test="carry-proposals-retry" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="loading" @click="load()">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.cycle" /></svg>{{ t('common.retry') }}
      </button>
      <button v-if="after" type="button" data-test="carry-proposals-next" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="loading" @click="load(after)">
        <svg class="h-4 w-4 shrink-0 -rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.next') }}
      </button>
      <button v-if="applicableRows.length > 1" type="button" data-test="carry-proposal-apply-page" class="whitespace-nowrap" :class="btnOutline('success')" :disabled="props.disabled || loading" @click="resolve(applicableRows, [])">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.proposals.applyShown', { count: applicableRows.length }) }}
      </button>
      <button v-if="rows.length > 1" type="button" data-test="carry-proposal-dismiss-page" class="whitespace-nowrap" :class="btnOutline('danger')" :disabled="props.disabled || loading" @click="resolve([], shownBatch)">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.trash" /></svg>{{ t('nonprofitTaxJ6.proposals.dismissShown', { count: shownBatch.length }) }}
      </button>
    </div>
    <p v-if="props.disabledReason" data-test="carry-proposals-reason" class="text-xs text-warning-700">{{ props.disabledReason }}</p>
    <ConfirmDialog v-if="pending" data-test="carry-proposals-dialog"
      :title="t(pendingApply ? 'nonprofitTaxJ6.proposals.applyTitle' : 'nonprofitTaxJ6.proposals.dismissTitle')"
      :message="t(pendingApply ? 'nonprofitTaxJ6.proposals.applyConfirm' : 'nonprofitTaxJ6.proposals.dismissConfirm', { count: pendingCount }, pendingCount)"
      :confirm-label="t(pendingApply ? 'nonprofitTaxJ6.proposals.apply' : 'nonprofitTaxJ6.proposals.dismiss')"
      :variant="pendingApply ? 'success' : 'danger'" :busy="loading" @confirm="confirmResolve" @cancel="pending = null" />
  </section>
</template>
