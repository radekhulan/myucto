<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { DimensionValue } from '@/api/dimensions'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6Draft, J6DraftEnvelope } from '@/api/nonprofitTaxJ6Types'
import type { PeriodRecordMode, PeriodRecordScope } from '@/api/nonprofitTaxPeriodRecords'
import { BTN_DISABLED_NOTE, ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { formBox, formSubBox } from '@/components/ui/formStyles'
import { formatUtcDateTime } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'
import J6PeriodRecordList from './J6PeriodRecordList.vue'
import { activityKindLabel, loadActivityKinds, titleLabel } from './j6Labels'
import { PERIOD_RECORD_CLASSES, invalidatedByPlan, offersReplace, periodRowLabel, writesSomething, writtenCount } from './j6PeriodRecords'
import { useJ6PeriodRecords } from './useJ6PeriodRecords'

/**
 * Rozhodnutí uložená k období (#402 bod 8): účetní uloží rozhodnutí konceptu pro ostatní a po resetu, nebo uložená použije.
 * Nejdřív vždy náhled s počty, zápis až po potvrzení. Přepsání cizího a nahrazení ručního rozhodnutí je výslovná volba.
 * Chyby hlásí pracovní plocha.
 */
const props = defineProps<{ supplierId: number; periodId: number; draft: J6Draft; canManage: boolean; disabled: boolean; disabledReason?: string }>()
const emit = defineEmits<{
  /** Koncept po použití uložených rozhodnutí. */
  changed: [envelope: J6DraftEnvelope]
  failed: [error: unknown]
  busy: [value: boolean]
  /** Běží zápis: plocha zatím nenačte přehled. */
  writing: [value: boolean]
}>()
const { t, te, locale } = useI18n()
const toast = useToast()
const records = useJ6PeriodRecords({ supplierId: () => props.supplierId, periodId: () => props.periodId, draftId: () => props.draft.id })
const { phase, plan, result, done } = records
const replace = ref(false)
const listOpen = ref(false)
const listToken = ref(0)
const kinds = ref<DimensionValue[]>([])
const section = ref<HTMLElement | null>(null)
const refreshing = ref(false)

const running = computed(() => phase.value === 'planning' || phase.value === 'writing' || refreshing.value)
const locked = computed(() => props.disabled || running.value)
const shown = computed(() => plan.value ?? result.value)
const classes = computed(() => shown.value ? PERIOD_RECORD_CLASSES[shown.value.mode].filter(name => (shown.value!.counts[name] ?? 0) > 0) : [])
const replaceable = computed(() => !!plan.value && offersReplace(plan.value))
const invalidated = computed(() => plan.value ? invalidatedByPlan(plan.value) : [])
const runnable = computed(() => !!plan.value && writesSomething(plan.value, replace.value))
/** Náhled platí jen pro revizi, ze které vznikl. */
watch(() => [props.draft.id, props.draft.revision_no], () => { if (phase.value === 'planned' || phase.value === 'planning') records.reset() })
watch(running, value => emit('busy', value))
watch(() => phase.value === 'writing' || refreshing.value, value => emit('writing', value))
onBeforeUnmount(() => { if (running.value) { emit('busy', false); emit('writing', false) } })
onMounted(async () => {
  try { kinds.value = await loadActivityKinds() } catch { /* Bez číselníku zůstane číslo druhu činnosti. */ }
})

const kindLabel = (id: string) => activityKindLabel(t, kinds.value.find(kind => String(kind.id) === id), id)

async function open(mode: PeriodRecordMode, scope: PeriodRecordScope = {}, replacing = false) {
  if (locked.value || !props.canManage) return
  replace.value = replacing
  section.value?.scrollIntoView?.({ block: 'nearest' })
  if (await records.prepare(mode, scope, props.draft.revision_no, replacing) === null && records.failure.value) emit('failed', records.failure.value)
}
/** Nahrazení ručních rozhodnutí mění rozřazení řádků, náhled se proto spočítá znovu. */
function toggleReplace() {
  if (plan.value?.mode === 'apply') void open('apply', plan.value.scope, replace.value)
}
async function run() {
  if (locked.value || !runnable.value) return
  const mode = plan.value!.mode
  const before = props.draft.revision_no
  const out = await records.run(replace.value)
  if (!out) return
  if (!out.complete) emit('failed', records.failure.value)
  else {
    const count = writtenCount(mode, out.counts, out.replace)
    toast.success(t(`nonprofitTaxPeriodRecords.${mode}.done`, { count }, count))
  }
  listToken.value++
  if (out.revision === before) return
  refreshing.value = true
  try { emit('changed', await nonprofitTaxJ6Api.getDraft(props.supplierId, props.periodId, props.draft.id)) }
  catch (value) { emit('failed', value) }
  finally { refreshing.value = false }
}
defineExpose({ open })
</script>

<template>
  <section ref="section" data-test="period-records" tabindex="-1" :class="formBox" class="text-sm focus:outline-none">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 class="font-semibold">{{ t('nonprofitTaxPeriodRecords.title') }}</h2>
        <p class="mt-1 max-w-3xl text-neutral-600">{{ t('nonprofitTaxPeriodRecords.help') }}</p>
      </div>
      <div class="flex flex-wrap gap-2">
        <template v-if="props.canManage">
          <button type="button" data-test="period-records-apply" class="whitespace-nowrap" :class="btnOutline('primary')" :disabled="locked" @click="open('apply')">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.download" /></svg>{{ t('nonprofitTaxPeriodRecords.apply.action') }}
          </button>
          <button type="button" data-test="period-records-save" class="whitespace-nowrap" :class="btnOutline('success')" :disabled="locked" @click="open('save')">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.archive" /></svg>{{ t('nonprofitTaxPeriodRecords.save.action') }}
          </button>
        </template>
        <button type="button" data-test="period-records-list-toggle" class="whitespace-nowrap" :class="btnOutline('neutral')" :aria-expanded="listOpen" @click="listOpen = !listOpen">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.list" /></svg>{{ t(listOpen ? 'nonprofitTaxPeriodRecords.list.hide' : 'nonprofitTaxPeriodRecords.list.show') }}
        </button>
      </div>
    </div>
    <p v-if="props.canManage && props.disabled && props.disabledReason" data-test="period-records-reason" :class="BTN_DISABLED_NOTE">{{ props.disabledReason }}</p>
    <p v-if="phase === 'planning' || phase === 'writing'" data-test="period-records-progress" role="status" class="text-neutral-600">{{ t('nonprofitTaxPeriodRecords.progress.' + phase, { count: done }, done) }}</p>

    <div v-if="shown" data-test="period-records-summary" :class="formSubBox">
      <h3 class="font-medium">{{ t(`nonprofitTaxPeriodRecords.${shown.mode}.` + (plan ? 'planTitle' : result?.complete ? 'resultTitle' : 'stoppedTitle')) }}</h3>
      <p v-if="shown.scope.group || shown.scope.source_ids" class="text-xs text-neutral-600">{{ t('nonprofitTaxPeriodRecords.partialScope') }}</p>
      <p v-if="result && !result.complete" data-test="period-records-stopped" class="text-warning-700">{{ t('nonprofitTaxPeriodRecords.stopped') }}</p>
      <ul v-if="classes.length" class="space-y-1">
        <li v-for="name in classes" :key="name" :data-test="'period-records-count-' + name">{{ t(`nonprofitTaxPeriodRecords.${shown.mode}.classes.${name}`, { count: shown.counts[name] ?? 0 }, shown.counts[name] ?? 0) }}</li>
      </ul>
      <p v-else>{{ t('nonprofitTaxPeriodRecords.noRows') }}</p>
      <ul v-if="shown.activities.length" class="space-y-1 border-t border-neutral-200 pt-2">
        <li v-for="item in shown.activities" :key="item.activity_kind_id" data-test="period-records-activity">
          <span class="font-medium">{{ kindLabel(item.activity_kind_id) }}</span>: {{ t(`nonprofitTaxPeriodRecords.${shown.mode}.activities.${item.class}`) }}
          <span v-if="item.removed_cohorts?.length" class="text-warning-700">{{ t('nonprofitTaxPeriodRecords.removedCohorts', { cohorts: item.removed_cohorts.join(', ') }) }}</span>
        </li>
      </ul>
      <ul v-if="plan && invalidated.length" class="space-y-1 text-warning-700">
        <li v-for="item in invalidated" :key="item.activity_kind_id" data-test="period-records-invalidated">{{ t(`nonprofitTaxPeriodRecords.${plan.mode}.invalidated`, { count: item.decisions, kind: kindLabel(item.activity_kind_id) }, item.decisions) }}</li>
      </ul>
      <div v-if="shown.items.length" class="space-y-2 border-t border-neutral-200 pt-2">
        <h4 class="font-medium">{{ t('nonprofitTaxPeriodRecords.items') }}</h4>
        <ul class="max-h-96 space-y-2 overflow-y-auto">
          <li v-for="item in shown.items" :key="item.source_id" data-test="period-records-item" class="rounded border border-neutral-200 p-2">
            <p class="font-medium">{{ periodRowLabel(t, locale, item.row, item.source_id) }}</p>
            <p class="text-xs text-neutral-600">{{ t(`nonprofitTaxPeriodRecords.${shown.mode}.reasons.${item.class}`) }}</p>
            <p v-if="item.error" class="text-xs text-warning-700">{{ item.error.message }}</p>
            <p v-if="item.title" class="text-xs">{{ t('nonprofitTaxPeriodRecords.draftDecision', { title: titleLabel(t, te, item.title) }) }}</p>
            <template v-if="item.saved">
              <p class="text-xs">{{ t(item.saved.state === 'cancelled' ? 'nonprofitTaxPeriodRecords.cancelledDecision' : 'nonprofitTaxPeriodRecords.savedDecision', { title: titleLabel(t, te, item.saved.payload.title), author: item.saved.author ?? t('nonprofitTaxPeriodRecords.unknownAuthor'), time: formatUtcDateTime(item.saved.created_at) }) }}</p>
              <p v-if="item.class === 'confirm' && item.saved.row" class="text-xs text-warning-700">{{ t('nonprofitTaxPeriodRecords.savedFor', { row: periodRowLabel(t, locale, item.saved.row, item.source_id) }) }}</p>
            </template>
          </li>
        </ul>
        <p v-if="shown.itemsTotal > shown.items.length" class="text-xs text-neutral-600">{{ t('nonprofitTaxPeriodRecords.moreItems', { shown: shown.items.length, total: shown.itemsTotal }) }}</p>
      </div>
      <template v-if="plan">
        <label v-if="replaceable" class="flex items-start gap-2">
          <input v-model="replace" type="checkbox" data-test="period-records-replace" class="mt-0.5" :disabled="locked" @change="toggleReplace" />
          <span>{{ t(`nonprofitTaxPeriodRecords.${plan.mode}.replace`) }}</span>
        </label>
        <div class="flex flex-wrap gap-2">
          <button type="button" data-test="period-records-run" class="whitespace-nowrap" :class="btnFilled(plan.mode === 'save' ? 'success' : 'primary')" :disabled="locked || !runnable" @click="run">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t(`nonprofitTaxPeriodRecords.${plan.mode}.run`) }}
          </button>
          <button type="button" data-test="period-records-close" class="whitespace-nowrap" :class="btnOutline('neutral')" @click="records.reset()">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t('common.cancel') }}
          </button>
        </div>
        <p v-if="!runnable" data-test="period-records-nothing" class="text-xs text-neutral-600">{{ t(`nonprofitTaxPeriodRecords.${plan.mode}.nothing`) }}</p>
      </template>
      <button v-else type="button" data-test="period-records-close" class="whitespace-nowrap" :class="btnOutline('neutral')" @click="records.reset()">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t('common.close') }}
      </button>
    </div>

    <J6PeriodRecordList v-if="listOpen" :key="props.supplierId + ':' + props.periodId + ':' + props.draft.id" :supplier-id="props.supplierId" :period-id="props.periodId" :draft-id="props.draft.id"
      :kinds="kinds" :editable="props.canManage && !locked" :reload-token="listToken" @failed="value => emit('failed', value)" />
  </section>
</template>
