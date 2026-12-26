<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6Draft, J6DraftEnvelope, J6DraftOpenRequest, J6RestoreKind, J6RestorePreview, J6RestoreRow } from '@/api/nonprofitTaxJ6Types'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { useToast } from '@/composables/useToast'
import { j6FieldLabel, j6MethodLabel } from '@/utils/nonprofitTaxRestore'

/**
 * Obnova konceptu J6 (#451): náhled, co z rozpracovaných dat platí pro aktuální podklady a postavení,
 * a obnova podle něj. Náhled do konceptu nezapisuje; obnova pošle otisk plánu z náhledu a server ji
 * odmítne, když se mezitím změnily podklady, postavení nebo koncept. Nepřevzatá data se neztratí,
 * čekají jako návrhy přenosu, nebo zůstávají uložená k období. Chyby hlásí pracovní plocha (failed → report), která podle kódu
 * zneplatní zastaralý koncept nebo obnoví stav profilu; během požadavku hlásí busy.
 */
const props = defineProps<{ supplierId: number; periodId: number; draft: J6Draft; body: () => J6DraftOpenRequest; disabled: boolean }>()
const emit = defineEmits<{ restored: [envelope: J6DraftEnvelope]; close: []; failed: [error: unknown]; busy: [busy: boolean]
  /** Běží zápis obnovy: plocha zatím nenačte přehled, odpojený panel by výsledek ani chybu nepředal. */
  writing: [value: boolean] }>()
const { t, te, locale } = useI18n()
const toast = useToast()

const CLASSES: J6RestoreKind[] = ['blocking', 'carried', 'carried_result_changed', 'review', 'invalid', 'changed', 'vanished', 'unverified', 'new',
  'activity_carried', 'activity_vanished', 'pool_carried', 'pool_review', 'link_carried', 'link_review']
const WARNING: J6RestoreKind[] = ['blocking', 'review', 'invalid', 'changed', 'vanished', 'unverified', 'activity_vanished', 'pool_review', 'link_review']

const preview = ref<J6RestorePreview | null>(null)
const expanded = ref<J6RestoreKind | null>(null)
const rows = ref<J6RestoreRow[]>([])
const nextPage = ref<number | null>(null)
const loading = ref(false)
/** Obnova čeká na potvrzení v dialogu. */
const asking = ref(false)
let ticket = 0
let writing = false
function setWriting(value: boolean) {
  if (writing === value) return
  writing = value
  emit('writing', value)
}

const visible = computed(() => CLASSES.filter(kind => (preview.value?.counts[kind] ?? 0) > 0))
const proposalCount = computed(() => preview.value?.counts.proposals ?? 0)
/** Nepřevzaté záznamy, které zůstávají jen mezi rozhodnutími uloženými k období. */
const keptCount = computed(() => preview.value?.counts.period_kept ?? 0)
const keptText = computed(() => keptCount.value > 0 ? t('nonprofitTaxPeriodRecords.restoreKept', { count: keptCount.value }) : '')
const confirmMessage = computed(() => [proposalCount.value > 0 ? t('nonprofitTaxJ6.restore.confirm', { count: proposalCount.value })
  : t(keptCount.value > 0 ? 'nonprofitTaxPeriodRecords.restoreConfirm' : 'nonprofitTaxJ6.restore.confirmAll'), keptText.value].filter(Boolean).join(' '))
// Tělo obnovy (postavení a metoda z formuláře); jeho změna po náhledu náhled zneplatní.
const bodyKey = computed(() => {
  try { return JSON.stringify(props.body()) } catch { return '' }
})

watch(() => props.draft.id + ':' + props.draft.revision_no + ':' + bodyKey.value, () => { if (!writing) reset() })
watch(loading, value => emit('busy', value))
// Pracovní plocha panel odpojí i uprostřed náhledu (nové načtení přehledu); bez ohlášení by zůstala zablokovaná.
onBeforeUnmount(() => {
  ++ticket
  if (loading.value) emit('busy', false)
  setWriting(false)
})

function reset() {
  ++ticket
  loading.value = false
  asking.value = false
  preview.value = null
  expanded.value = null
  rows.value = []
  nextPage.value = null
}
function money(cents: number | null | undefined): string {
  return cents === null || cents === undefined ? '—' : new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK' }).format(cents / 100)
}
function rowLabel(row: J6RestoreRow): string {
  if (row.activity_kind_id) return t('nonprofitTaxJ6.restore.activityLabel', { id: row.activity_kind_id })
  if (row.anchor) return t('nonprofitTaxJ6.restore.poolLabel', { kind: t('nonprofitTaxJ6.restore.poolKinds.' + row.pool_kind), anchor: row.anchor })
  if (row.cost_id) return t('nonprofitTaxJ6.restore.linkLabel', { source: row.source_id ?? '', cost: row.cost_id })
  const summary = row.row
  return summary ? [summary.date, summary.account_code, money(summary.amount_cents)].filter(Boolean).join(' · ') : (row.source_id ?? '')
}
function resultLabel(result: J6RestoreRow['before']): string {
  if (!result) return '—'
  if (result.error) return result.error
  return [result.regime ? t('nonprofitTaxJ6.restore.regimes.' + result.regime) : '', result.method ? j6MethodLabel(t, te, result.method) : ''].filter(Boolean).join(' / ')
}
function fields(paths: string[]): string {
  return paths.map(path => j6FieldLabel(t, te, path)).join(', ')
}

async function run<T>(work: () => Promise<T>, apply: (value: T) => void, onError?: () => void) {
  const current = ++ticket
  loading.value = true
  try {
    const value = await work()
    if (current === ticket) apply(value)
  } catch (value) {
    if (current !== ticket) return
    onError?.()
    emit('failed', value)
  } finally {
    if (current === ticket) loading.value = false
  }
}
function load() {
  return run(() => nonprofitTaxJ6Api.restorePreview(props.supplierId, props.periodId, props.draft.id,
    { expected_revision: props.draft.revision_no, ...props.body() }), (result) => {
    preview.value = result
    expanded.value = null
    rows.value = []
  })
}
async function toggle(kind: J6RestoreKind) {
  if (!preview.value) return
  if (expanded.value === kind) {
    expanded.value = null
    return
  }
  expanded.value = kind
  rows.value = []
  await page(kind, 0)
}
function page(kind: J6RestoreKind, pageNo: number) {
  const token = preview.value?.preview_token
  if (!token) return
  return run(() => nonprofitTaxJ6Api.restorePreviewPage(props.supplierId, props.periodId, props.draft.id, token, kind, pageNo), (result) => {
    rows.value = pageNo === 0 ? result.rows : [...rows.value, ...result.rows]
    nextPage.value = result.next_page
  })
}
function restore() {
  if (!preview.value || props.disabled) return
  asking.value = true
}
async function confirmRestore() {
  const plan = preview.value
  if (!plan || props.disabled || loading.value) return
  // Neúspěšná obnova starý náhled zneplatní (plán se změnil nebo koncept už je jiný).
  setWriting(true)
  await run(() => nonprofitTaxJ6Api.restore(props.supplierId, props.periodId, props.draft.id,
    { expected_revision: props.draft.revision_no, plan_hash: plan.plan_hash, ...props.body() }), (envelope) => {
    setWriting(false)
    toast.success(t('nonprofitTaxJ6.restore.done'))
    emit('restored', envelope)
  }, () => {
    setWriting(false)
    preview.value = null
  })
  asking.value = false
}
</script>

<template>
  <section data-test="restore-panel" tabindex="-1" class="space-y-3 rounded-lg border border-primary-200 bg-surface p-4 focus:outline-none">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h3 class="text-base font-semibold">{{ t('nonprofitTaxJ6.restore.title') }}</h3>
        <p class="mt-1 max-w-3xl text-sm text-neutral-600">{{ t('nonprofitTaxJ6.restore.help') }}</p>
      </div>
      <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="loading" @click="emit('close')">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t('nonprofitTaxJ6.restore.close') }}
      </button>
    </div>
    <div v-if="!preview" class="flex flex-wrap gap-2">
      <button type="button" data-test="restore-preview" class="whitespace-nowrap" :class="btnFilled('primary')" :disabled="loading || props.disabled" @click="load">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.eye" /></svg>{{ t('nonprofitTaxJ6.restore.preview') }}
      </button>
    </div>
    <template v-else>
      <p data-test="restore-target" class="text-sm">
        {{ t('nonprofitTaxJ6.restore.target', { posture: t('nonprofitTaxJ6.profiles.' + (preview.target.profile.entity_kind ?? preview.target.profile.kind)) }) }}
        <template v-if="preview.target.legal_profile"> · {{ t('nonprofitTaxJ6.legalProfile.latest', { revision: preview.target.legal_profile.revision_no }) }}</template>
        <template v-if="preview.posture_changed"> · <strong>{{ t('nonprofitTaxJ6.restore.postureChanged') }}</strong></template>
        <template v-if="preview.source_changed"> · {{ t('nonprofitTaxJ6.restore.sourceChanged') }}</template>
      </p>
      <p v-if="preview.counts.blocking > 0" data-test="restore-blocking" class="rounded-lg border border-danger-300 bg-danger-50 p-3 text-sm text-danger-700">
        {{ t('nonprofitTaxJ6.restore.blockingHelp', { count: preview.counts.blocking }) }}
      </p>
      <ul class="divide-y divide-neutral-100 rounded-lg border border-neutral-200">
        <li v-for="kind in visible" :key="kind" data-test="restore-class" class="p-3 text-sm">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <span :class="WARNING.includes(kind) ? 'text-warning-800' : ''">
              <span class="font-medium">{{ t('nonprofitTaxJ6.restore.classes.' + kind) }}</span>
              <StatusBadge tone="neutral" class="ml-2" data-test="restore-count">{{ preview.counts[kind] }}</StatusBadge>
            </span>
            <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="loading" data-test="restore-toggle" @click="toggle(kind)">
              <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="expanded === kind ? ICONS.eyeOff : ICONS.eye" /></svg>{{ expanded === kind ? t('nonprofitTaxJ6.restore.hide') : t('nonprofitTaxJ6.restore.show') }}
            </button>
          </div>
          <p class="mt-1 text-xs text-neutral-500">{{ t('nonprofitTaxJ6.restore.classHelp.' + kind) }}</p>
          <ul v-if="expanded === kind" class="mt-2 space-y-1" data-test="restore-rows">
            <li v-for="(row, index) in rows" :key="kind + index" class="rounded border border-neutral-100 bg-neutral-50 p-2 text-xs">
              <div class="flex flex-wrap justify-between gap-2"><span class="font-mono">{{ rowLabel(row) }}</span><span v-if="row.title">{{ row.title }}</span></div>
              <p v-if="row.review_fields?.length" class="mt-1 text-warning-700" data-test="restore-review-fields">{{ t('nonprofitTaxJ6.restore.reviewFields', { fields: fields(row.review_fields) }) }}</p>
              <p v-if="row.message" class="mt-1 text-warning-700">{{ row.message }}</p>
              <p v-if="row.before || row.after" class="mt-1">{{ t('nonprofitTaxJ6.restore.resultChange', { before: resultLabel(row.before), after: resultLabel(row.after) }) }}</p>
              <p v-if="row.code" class="mt-1 text-danger-700">{{ t('nonprofitTaxJ6.restore.blocking.' + row.code, { posture: row.target_posture ? t('nonprofitTaxJ6.profiles.' + row.target_posture) : '' }) }}</p>
            </li>
            <li v-if="nextPage !== null">
              <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="loading" data-test="restore-next" @click="page(kind, nextPage)">
                <svg class="h-4 w-4 shrink-0 -rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.next') }}
              </button>
            </li>
          </ul>
        </li>
      </ul>
      <p v-if="keptText" class="text-sm text-warning-700" data-test="restore-kept-note">{{ keptText }}</p>
      <p v-if="proposalCount > 0 || !keptText" class="text-sm text-neutral-600" data-test="restore-proposals-note">{{ proposalCount > 0
        ? t('nonprofitTaxJ6.restore.proposalsNote', { count: proposalCount }) : t('nonprofitTaxJ6.restore.proposalsNone') }}</p>
      <div class="flex flex-wrap gap-2">
        <button type="button" data-test="restore-apply" class="whitespace-nowrap" :class="btnFilled('success')" :disabled="loading || props.disabled" @click="restore">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.restore.apply') }}
        </button>
        <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="loading" @click="load">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.cycle" /></svg>{{ t('nonprofitTaxJ6.restore.refresh') }}
        </button>
      </div>
    </template>
    <ConfirmDialog v-if="asking && preview" data-test="restore-dialog" :title="t('nonprofitTaxJ6.restore.title')"
      :message="confirmMessage"
      :confirm-label="t('nonprofitTaxJ6.restore.apply')" variant="warning" :busy="loading" @confirm="confirmRestore" @cancel="asking = false" />
  </section>
</template>
