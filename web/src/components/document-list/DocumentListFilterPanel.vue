<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ICONS, btnFilled, btnIconSm, btnOutline, btnOutlineSm } from '@/components/ui/buttonStyles'
import { formDateInput, formInput, formLabel, formSubBox } from '@/components/ui/formStyles'
import Modal from '@/components/ui/Modal.vue'
import DateInput from '@/components/ui/DateInput.vue'
import DimensionReportFilters from '@/components/dimensions/DimensionReportFilters.vue'
import DocumentListFilterOptions from './DocumentListFilterOptions.vue'
import {
  DOCUMENT_LIST_FILTER_MAX_RULES, comparableDocumentFilterField, defaultDocumentFilterOp, documentFilterComparisons,
  documentListFilterGroups, documentListFilterOperators, documentListFilterType,
  normalizeDocumentFilterValue, validDocumentFilterRule, type DocumentFilterGroup, type DocumentFilterOp,
  type DocumentFilterRule, type DocumentListFilterController, type FetchDocumentListInsights,
} from '@/composables/useDocumentListFilters'
import { documentFilterChoices, documentFilterValueLabel } from '@/utils/documentListFilterChoices'

const props = withDefaults(defineProps<{
  controller: DocumentListFilterController
  fetchInsights: FetchDocumentListInsights
  showActions?: boolean
}>(), { showActions: true })
const { t } = useI18n()
const formId = useId()
const firstField = ref<HTMLSelectElement | null>(null)
const companyOpen = defineModel<boolean>('companyOpen', { default: false })
const focusRuleKey = ref<number | null>(null)
interface DraftRule { key: number, field: string, op: DocumentFilterOp, value: string, end: string, values: string[], other: string, compare: boolean }
const rows = ref<DraftRule[]>([])
const join = ref<'and' | 'or'>('and')
const invalid = ref(false)
let rowKey = 0
const editor = computed(() => props.controller.editorRequest.value)
const group = computed(() => props.controller.group.value)
const dimension = computed(() => props.controller.dimension.value)
const canShowCompany = computed(() => companyOpen.value && props.controller.canFilterCompany.value)
const groupedOr = computed(() => group.value.join === 'or' && group.value.rules.length > 1 && !!group.value.required?.length)
const controlFocus = 'outline-none focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20'
const ruleChip = 'group inline-flex h-7 max-w-full min-w-0 cursor-pointer items-center gap-1.5 rounded-full bg-primary-50 pl-2.5 pr-1.5 text-left text-xs font-medium text-primary-700 transition-colors hover:bg-primary-100'
const maxDraftRules = computed(() => DOCUMENT_LIST_FILTER_MAX_RULES - (group.value.required?.length ?? 0))
const fieldType = (field: string) => documentListFilterType(field) ?? 'text'
const label = (field: string) => t(`document_list_filter.field.${field}`)
const operatorLabel = (op: DocumentFilterOp) => t(`document_list_filter.op.${op}`)
const missingValue = (op: DocumentFilterOp) => op === 'empty' || op === 'not_empty'
const choices = (field: string) => documentFilterChoices(props.controller.agenda, field)
const valueLabel = (field: string, value: string) => documentFilterValueLabel(t, props.controller.agenda, field, value)
const choiceOperators: readonly DocumentFilterOp[] = ['eq', 'neq', 'in', 'not_in']
function operators(row: DraftRule) {
  const all = documentListFilterOperators[fieldType(row.field)]
  return choices(row.field) ? all.filter(op => choiceOperators.includes(op) || op === row.op) : all
}
// Číselníkové pole se u „rovná se" vybírá ze seznamu; neznámá uložená hodnota v něm zůstane vidět.
function valueChoices(row: DraftRule): readonly string[] | undefined {
  const values = row.op === 'eq' || row.op === 'neq' ? choices(row.field) : undefined
  return values && row.value && !values.includes(row.value) ? [row.value, ...values] : values
}
const listOperator = (op: DocumentFilterOp) => op === 'in' || op === 'not_in'

function draft(field: string, rule?: DocumentFilterRule): DraftRule {
  return {
    key: rowKey++, field, op: rule?.op ?? defaultDocumentFilterOp(field), value: rule?.value ?? (rule?.op === 'between' ? rule.values?.[0] ?? '' : ''),
    end: (rule?.op === 'between' ? rule.values?.[1] : '') ?? '', values: rule?.values ? [...rule.values] : [],
    other: rule?.compareField ?? '', compare: Boolean(rule?.compareField),
  }
}

watch(editor, async (request) => {
  if (!request) return
  join.value = group.value.join
  invalid.value = false
  rows.value = group.value.rules.map(rule => draft(rule.field, rule))
  const fallback = props.controller.fields[0]
  if ((request.field && !rows.value.some(rule => rule.field === request.field) && rows.value.length < maxDraftRules.value)
    || (rows.value.length === 0 && maxDraftRules.value > 0)) rows.value.push(draft(request.field ?? fallback ?? 'amount'))
  focusRuleKey.value = (rows.value.find(row => row.field === request.field) ?? rows.value[0])?.key ?? null
  await nextTick()
  firstField.value?.focus()
}, { immediate: true })

function addRule() {
  if (rows.value.length < maxDraftRules.value) rows.value.push(draft(props.controller.fields[0] ?? 'amount'))
}
function changeField(row: DraftRule, field: string) { Object.assign(row, draft(field), { key: row.key }) }
function changeOp(row: DraftRule, op: DocumentFilterOp) {
  row.op = op
  if (!documentFilterComparisons.includes(op)) { row.compare = false; row.other = '' }
}
function compatible(row: DraftRule) {
  if (!comparableDocumentFilterField(row.field, props.controller.agenda) || choices(row.field)) return []
  return props.controller.fields.filter(field => field !== row.field && fieldType(field) === fieldType(row.field)
    && comparableDocumentFilterField(field, props.controller.agenda) && !choices(field))
}
function canCompare(row: DraftRule) {
  return documentFilterComparisons.includes(row.op) && compatible(row).length > 0
}
function setCompare(row: DraftRule, compare: boolean) {
  row.compare = compare
  row.other = compare ? compatible(row)[0] ?? '' : ''
}
function fieldHint(row: DraftRule): string {
  if (row.field === 'debit_account' || row.field === 'credit_account') return t('document_list_filter.account_hint')
  return row.field === 'dimension' ? t('document_list_filter.dimension_hint') : ''
}
function encodeRule(row: DraftRule): DocumentFilterRule {
  const base = { field: row.field, op: row.op }
  const normalize = (value: string) => normalizeDocumentFilterValue(fieldType(row.field), value)
  if (row.compare) return { ...base, compareField: row.other }
  if (missingValue(row.op)) return base
  if (listOperator(row.op)) return { ...base, values: row.values }
  if (row.op === 'between') return { ...base, values: [normalize(row.value), normalize(row.end)] }
  return { ...base, value: normalize(row.value) }
}
function apply() {
  const next = { join: join.value, rules: rows.value.map(encodeRule), required: group.value.required }
  if (!props.controller.apply(next)) { invalid.value = true; return }
  props.controller.closeEditor()
}
function ruleDescription(rule: DocumentFilterRule) {
  const value = rule.compareField ? label(rule.compareField) : (rule.values ?? (rule.value === undefined ? [] : [rule.value])).map(value => valueLabel(rule.field, value)).join(', ')
  return [label(rule.field), operatorLabel(rule.op), value].filter(Boolean).join(' ')
}
function fetchOptions(field: string, search: string) {
  const rules = group.value.rules.filter(rule => rule.field !== field && validDocumentFilterRule(rule, props.controller.agenda))
  const required = (group.value.required ?? []).filter(rule => rule.field !== field)
  const remaining: DocumentFilterGroup = { join: group.value.join, rules, required }
  return props.fetchInsights(props.controller.queryParams({
    advanced_filter: (rules.length || required.length) ? JSON.stringify(remaining) : '', filter_options: field, filter_option_search: search,
  }))
}
</script>

<template>
  <div v-if="showActions || controller.conditionCount.value || dimension?.ids.length || canShowCompany"
    class="flex min-w-0 flex-wrap items-center gap-2"
    :class="{ 'mt-2 border-t border-neutral-100 pt-2': !showActions }" data-test="document-filter-toolbar">
    <button v-if="showActions" type="button" :class="btnOutlineSm(controller.conditionCount.value ? 'primary' : 'neutral')" class="whitespace-nowrap"
      data-test="document-filter-open" @click="controller.openEditor()">
      <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.funnel" /></svg>
      {{ t('document_list_filter.open') }}
    </button>
    <button v-if="showActions && controller.canFilterCompany.value" type="button" :class="btnOutlineSm(dimension?.ids.length ? 'primary' : 'neutral')"
      class="whitespace-nowrap" :aria-expanded="companyOpen" @click="companyOpen = !companyOpen">
      <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.funnel" /></svg>
      {{ t('document_list_filter.company_scope') }}<span v-if="dimension?.ids.length">({{ dimension.ids.length }})</span>
    </button>
    <div v-if="controller.conditionCount.value" class="flex min-w-0 max-w-full flex-wrap items-center gap-1.5" :aria-label="t('document_list_filter.active')">
      <div v-if="group.rules.length" class="flex min-w-0 max-w-full flex-wrap items-center gap-1.5"
        :class="groupedOr ? 'rounded-xl border border-primary-200 p-1' : ''"
        :role="groupedOr ? 'group' : undefined"
        :aria-label="groupedOr ? t('document_list_filter.any_rule') : undefined">
        <template v-for="(rule, index) in group.rules" :key="index">
          <span v-if="index" class="text-xs font-medium text-neutral-500">{{ t(`document_list_filter.join.${group.join}`) }}</span>
          <button type="button" :class="ruleChip"
            :aria-label="t('document_list_filter.remove_rule', { rule: ruleDescription(rule) })" :title="ruleDescription(rule)" @click="controller.removeRule(index)">
            <span class="min-w-0 truncate">{{ ruleDescription(rule) }}</span>
            <svg class="h-3.5 w-3.5 shrink-0 opacity-50 transition-opacity group-hover:opacity-100" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path :d="ICONS.x" /></svg>
          </button>
        </template>
      </div>
      <template v-for="(rule, index) in group.required" :key="`cell-${index}`">
        <span v-if="index || group.rules.length" class="text-xs font-medium text-neutral-500">{{ t('document_list_filter.join.and') }}</span>
        <button type="button" :class="ruleChip"
          :aria-label="t('document_list_filter.remove_rule', { rule: ruleDescription(rule) })" :title="ruleDescription(rule)" @click="controller.removeRequired(index)">
          <span class="min-w-0 truncate">{{ ruleDescription(rule) }}</span>
          <svg class="h-3.5 w-3.5 shrink-0 opacity-50 transition-opacity group-hover:opacity-100" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path :d="ICONS.x" /></svg>
        </button>
      </template>
      <button type="button" class="ml-1 cursor-pointer text-xs text-neutral-500 underline underline-offset-2 transition-colors hover:text-danger-600"
        @click="controller.apply({ join: 'and', rules: [] })">
        {{ t('document_list_filter.clear') }}
      </button>
    </div>
    <button v-if="dimension?.ids.length" type="button" :class="ruleChip"
      :aria-label="t('common.filter_remove', { name: t('document_list_filter.company_scope') })"
      :title="t('common.filter_remove', { name: t('document_list_filter.company_scope') })"
      data-test="document-filter-company-chip" @click="controller.setDimension([], true)">
      <span class="min-w-0 truncate">{{ t('document_list_filter.company_scope') }} ({{ dimension.ids.length }})</span>
      <svg class="h-3.5 w-3.5 shrink-0 opacity-50 transition-opacity group-hover:opacity-100" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path :d="ICONS.x" /></svg>
    </button>
    <div v-if="canShowCompany" :class="formSubBox" class="w-full min-w-0">
      <DimensionReportFilters :value-ids="dimension?.ids ?? []" :descendants="dimension?.descendants ?? true"
        @update:value-ids="controller.setDimension($event, dimension?.descendants ?? true)"
        @update:descendants="controller.setDimension(dimension?.ids ?? [], $event)" />
    </div>
  </div>

  <Modal v-if="editor" :title="t('document_list_filter.open')" width-class="max-w-2xl" @close="controller.closeEditor">
    <form :id="formId" class="space-y-3" @submit.prevent="apply">
      <label v-if="rows.length > 1" :class="formLabel" class="sm:max-w-sm">
        <span class="font-medium text-neutral-700">{{ t('document_list_filter.connection') }}</span>
        <select v-model="join" :class="[formInput, controlFocus]" data-test="document-filter-join">
          <option value="and">{{ t('document_list_filter.all_rules') }}</option>
          <option value="or">{{ t('document_list_filter.any_rule') }}</option>
        </select>
      </label>
      <div v-for="(row, index) in rows" :key="row.key" :class="formSubBox" class="min-w-0"
        role="group" :aria-labelledby="`${formId}-rule-${row.key}`" data-test="document-filter-rule">
        <div class="flex items-center justify-between gap-2">
          <h3 :id="`${formId}-rule-${row.key}`" class="text-sm font-semibold text-neutral-800">
            {{ t('document_list_filter.rule_label', { number: index + 1 }) }}
          </h3>
          <button type="button" :class="btnIconSm('danger')"
            :title="t('document_list_filter.remove_condition')" :aria-label="t('document_list_filter.remove_condition')" @click="rows.splice(index, 1)">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
          </button>
        </div>
        <div class="grid min-w-0 grid-cols-1 gap-3 sm:grid-cols-2">
          <label :class="formLabel">
            <span class="font-medium text-neutral-700">{{ t('document_list_filter.column') }}</span>
            <select :ref="el => { if (row.key === focusRuleKey) firstField = el as HTMLSelectElement | null }"
              :value="row.field" :class="[formInput, controlFocus]" @change="changeField(row, ($event.target as HTMLSelectElement).value)">
              <optgroup v-for="fieldGroup in documentListFilterGroups(controller.fields)" :key="fieldGroup.key" :label="t(`document_list_filter.group.${fieldGroup.key}`)">
                <option v-for="field in fieldGroup.fields" :key="field" :value="field">{{ label(field) }}</option>
              </optgroup>
            </select>
          </label>
          <label :class="formLabel">
            <span class="font-medium text-neutral-700">{{ t('document_list_filter.operator') }}</span>
            <select :value="row.op" :class="[formInput, controlFocus]" @change="changeOp(row, ($event.target as HTMLSelectElement).value as DocumentFilterOp)">
              <option v-for="op in operators(row)" :key="op" :value="op">{{ operatorLabel(op) }}</option>
            </select>
          </label>
        </div>
        <div v-if="!missingValue(row.op)" class="grid min-w-0 gap-2.5" :class="{ 'sm:grid-cols-2 sm:items-end': canCompare(row) }">
          <label v-if="canCompare(row)" class="flex cursor-pointer items-start gap-2 text-sm text-neutral-700 sm:col-start-2 sm:row-start-1 sm:min-h-9 sm:items-center">
            <input type="checkbox" class="mt-0.5 shrink-0 rounded border-neutral-300 sm:mt-0" :checked="row.compare" @change="setCompare(row, ($event.target as HTMLInputElement).checked)" />
            {{ t('document_list_filter.compare_columns') }}
          </label>
          <label v-if="row.compare" :class="formLabel" class="sm:col-start-1 sm:row-start-1">
            <span class="font-medium text-neutral-700">{{ t('document_list_filter.second_column') }}</span>
            <select v-model="row.other" :class="[formInput, controlFocus]">
              <option v-for="field in compatible(row)" :key="field" :value="field">{{ label(field) }}</option>
            </select>
          </label>
          <DocumentListFilterOptions v-else-if="listOperator(row.op)" v-model="row.values" :field="row.field" :choices="choices(row.field)"
            :option-label="value => valueLabel(row.field, value)" :fetch-options="fetchOptions" />
          <div v-else class="grid min-w-0 grid-cols-1 gap-3"
            :class="{ 'sm:grid-cols-2': row.op === 'between', 'sm:col-start-1 sm:row-start-1': canCompare(row) }">
            <label :class="formLabel">
              <span class="font-medium text-neutral-700">{{ t('document_list_filter.value') }}</span>
              <select v-if="valueChoices(row)" v-model="row.value" :class="[formInput, controlFocus]" data-test="document-filter-choice">
                <option value="" disabled>{{ t('document_list_filter.choose_value') }}</option>
                <option v-for="value in valueChoices(row)" :key="value" :value="value">{{ valueLabel(row.field, value) }}</option>
              </select>
              <DateInput v-else-if="fieldType(row.field) === 'date'" v-model="row.value" :class="formDateInput" :aria-label="t('document_list_filter.value')" />
              <input v-else v-model="row.value" :inputmode="fieldType(row.field) === 'decimal' ? 'decimal' : 'text'" type="text" maxlength="160" :class="[formInput, controlFocus]" />
              <span v-if="fieldHint(row)" class="text-xs text-neutral-500">{{ fieldHint(row) }}</span>
            </label>
            <label v-if="row.op === 'between'" :class="formLabel">
              <span class="font-medium text-neutral-700">{{ t('document_list_filter.value_to') }}</span>
              <DateInput v-if="fieldType(row.field) === 'date'" v-model="row.end" :class="formDateInput" :aria-label="t('document_list_filter.value_to')" />
              <input v-else v-model="row.end" inputmode="decimal" type="text" maxlength="24" :class="[formInput, controlFocus]" />
            </label>
          </div>
        </div>
      </div>
      <button type="button" :class="btnOutline('neutral')" :disabled="rows.length >= maxDraftRules" @click="addRule">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
        {{ t('document_list_filter.add_condition') }}
      </button>
      <p v-if="invalid" role="alert" class="rounded-md border border-danger-200 bg-danger-50 px-3 py-2 text-sm text-danger-700">{{ t('document_list_filter.invalid_filter') }}</p>
    </form>
    <template #footer>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" :class="btnOutline('neutral')" @click="controller.closeEditor">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
          {{ t('common.cancel') }}
        </button>
        <button type="submit" :form="formId" :class="btnFilled('primary')">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.funnel" /></svg>
          {{ t('document_list_filter.apply') }}
        </button>
      </div>
    </template>
  </Modal>
</template>
