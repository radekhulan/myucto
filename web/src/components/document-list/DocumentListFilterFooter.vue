<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ICONS, btnOutlineSm } from '@/components/ui/buttonStyles'
import { formControl } from '@/components/ui/formStyles'
import { formatMoney, formatNumber } from '@/composables/useFormat'
import {
  DOCUMENT_LIST_FILTER_MAX_SELECTION, documentListFilterType, type DocumentListAmountSummary,
  type DocumentListFilterController, type DocumentListInsights, type FetchDocumentListInsights,
} from '@/composables/useDocumentListFilters'

const props = defineProps<{
  controller: DocumentListFilterController
  fetchInsights: FetchDocumentListInsights
  contextKey: string
  selectedIds?: readonly number[]
  allSelected?: boolean
}>()
const { t } = useI18n()
const expanded = defineModel<boolean>('expanded', { default: false })
const activeField = ref(props.controller.agenda === 'journal' ? 'journal_amount' : 'amount')
const result = ref<DocumentListInsights | null>(null)
const pending = ref(false)
const failed = ref(false)
const decimalFields = computed(() => props.controller.fields.filter(field => documentListFilterType(field) === 'decimal'))
const fields = ['count', 'sum', 'avg', 'min', 'max'] as const
const selected = computed(() => [...new Set(props.selectedIds ?? [])])
let timer: ReturnType<typeof setTimeout> | null = null
let version = 0
const limited = computed(() => !props.allSelected && selected.value.length > DOCUMENT_LIST_FILTER_MAX_SELECTION)
const sections = computed(() => [
  { key: 'filtered', summary: result.value?.filtered ?? [] },
  ...(props.allSelected || selected.value.length
    ? [{ key: 'selected', summary: props.allSelected ? result.value?.filtered ?? [] : result.value?.selected ?? [] }] : []),
])

watch([expanded, activeField, () => props.contextKey, () => props.controller.requestKey.value, selected, () => props.allSelected], () => {
  const request = ++version
  if (timer) { clearTimeout(timer); timer = null }
  result.value = null
  failed.value = false
  pending.value = expanded.value
  if (!expanded.value) return
  timer = setTimeout(async () => {
    try {
      const summarySelection = !props.allSelected && !limited.value && selected.value.length ? selected.value.join(',') : undefined
      const data = await props.fetchInsights(props.controller.queryParams({ summary_field: activeField.value, summary_selection: summarySelection }))
      if (request === version) result.value = data ?? {}
    } catch {
      if (request === version) failed.value = true
    } finally {
      if (request === version) pending.value = false
    }
  }, 160)
})
onBeforeUnmount(() => { version++; if (timer) clearTimeout(timer) })

function display(row: DocumentListAmountSummary, field: typeof fields[number]) {
  return field === 'count' ? formatNumber(row.count) : formatMoney(row[field], row.currency)
}
</script>

<template>
  <div class="min-w-0 space-y-3 border-t border-neutral-200 p-3" data-test="document-list-filter-footer">
    <div class="flex flex-wrap items-center gap-2">
      <button type="button" :class="btnOutlineSm('neutral')" class="whitespace-nowrap" :aria-expanded="expanded" @click="expanded = !expanded">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.funnel" /></svg>
        {{ t('document_list_filter.summary') }}
      </button>
      <p v-if="expanded && controller.agenda === 'journal'" class="text-sm text-neutral-500">
        {{ t('document_list_filter.field.journal_amount') }}
      </p>
      <label v-if="expanded && decimalFields.length > 1" class="flex min-w-0 flex-wrap items-center gap-2 text-sm">
        {{ t('document_list_filter.column') }}
        <select v-model="activeField" :class="formControl" class="max-w-full outline-none focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20" data-test="document-filter-summary-field">
          <option v-for="field in decimalFields" :key="field" :value="field">{{ t(`document_list_filter.field.${field}`) }}</option>
        </select>
      </label>
    </div>
    <p v-if="pending" role="status" class="text-sm text-neutral-500">{{ t('document_list_filter.loading') }}</p>
    <p v-else-if="failed" role="alert" class="text-sm text-danger-700">{{ t('document_list_filter.summary_failed') }}</p>
    <div v-else-if="expanded && result" class="grid grid-cols-1 gap-3 lg:grid-cols-2" data-test="document-filter-summary">
      <section v-for="section in sections" :key="section.key" class="min-w-0 space-y-2 rounded-lg border border-neutral-200 bg-surface-raised p-3">
        <h3 class="text-sm font-semibold">{{ t(`document_list_filter.summary_scope.${section.key}`) }}</h3>
        <p v-if="section.key === 'selected' && limited" class="text-sm text-neutral-600">
          {{ t('document_list_filter.selection_limit', { count: DOCUMENT_LIST_FILTER_MAX_SELECTION }) }}
        </p>
        <p v-else-if="!section.summary.length" class="text-sm text-neutral-600">{{ t('document_list_filter.no_records') }}</p>
        <dl v-for="row in section.summary" v-else :key="row.currency"
          class="flex flex-wrap gap-x-3 gap-y-2 text-xs [&+dl]:border-t [&+dl]:border-neutral-200 [&+dl]:pt-2">
          <div v-for="field in fields" :key="field" class="min-w-max flex-[1_1_6rem]">
            <dt class="text-neutral-500">{{ t(`document_list_filter.metric.${field}`) }}</dt>
            <dd class="whitespace-nowrap font-medium tabular-nums" :data-metric="field">{{ display(row, field) }}</dd>
          </div>
        </dl>
      </section>
    </div>
  </div>
</template>
