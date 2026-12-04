<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type {
  ApprovalGroup,
  ApprovalLookupDimension,
  ApprovalLookupUser,
  ApprovalRule,
  ApprovalSelectorKind,
  ApprovalStep,
} from '@/api/purchaseApprovalWorkflow'
import { ICONS, btnOutlineSm } from '@/components/ui/buttonStyles'

const rule = defineModel<ApprovalRule>({ required: true })
defineProps<{
  users: ApprovalLookupUser[]
  groups: ApprovalGroup[]
  dimensions: ApprovalLookupDimension[]
  documentKinds: string[]
}>()
const { t } = useI18n()

const labelClass = 'grid min-w-0 content-start gap-1 text-sm font-medium text-neutral-700'
const fieldClass = 'w-full min-w-0 h-9 rounded-md border border-neutral-300 bg-surface px-2 text-sm'

function appendStep() {
  rule.value.steps.push({ name: '', mode: 'all', approvers: [] })
}

function moveStep(index: number, direction: -1 | 1) {
  const steps = rule.value.steps
  const destination = index + direction
  const step = steps[index]
  const neighbor = steps[destination]
  if (!step || !neighbor) return
  steps[destination] = step
  steps[index] = neighbor
}

function appendSelector(step: ApprovalStep) {
  step.approvers.push({ kind: 'user' })
}

function setKind(step: ApprovalStep, index: number, event: Event) {
  const kind = (event.target as HTMLSelectElement).value as ApprovalSelectorKind
  step.approvers[index] = { kind }
}

function setSelectorId(step: ApprovalStep, index: number, event: Event) {
  const selector = step.approvers[index]
  if (!selector) return
  const id = Number((event.target as HTMLSelectElement).value)
  selector.id = id > 0 ? id : undefined
}

function setMinimum(event: Event) {
  const input = event.target as HTMLInputElement
  rule.value.min_amount_czk = input.value === '' ? null : input.valueAsNumber
}
</script>

<template>
  <div class="grid gap-3 sm:grid-cols-2">
    <label :class="labelClass">
      {{ t('purchase_approval.workflow.rule_name') }}
      <input v-model.trim="rule.name" type="text" required maxlength="120" :class="fieldClass" />
    </label>
    <label :class="labelClass">
      {{ t('purchase_approval.workflow.scope') }}
      <select v-model="rule.dimension_value_id" :class="fieldClass">
        <option :value="null">{{ t('purchase_approval.workflow.whole_invoice') }}</option>
        <option v-if="rule.dimension_value_id !== null && !dimensions.some(item => item.id === rule.dimension_value_id)"
                :value="rule.dimension_value_id" disabled>
          {{ t('purchase_approval.workflow.unavailable_dimension', { id: rule.dimension_value_id }) }}
        </option>
        <option v-for="dimension in dimensions" :key="dimension.id" :value="dimension.id">
          {{ dimension.type_name }} · {{ dimension.code }} {{ dimension.name }}
        </option>
      </select>
    </label>
    <label :class="labelClass">
      {{ t('purchase_invoice.fields.document_kind') }}
      <select v-model="rule.document_kind" :class="fieldClass">
        <option :value="null">{{ t('purchase_approval.workflow.all_document_kinds') }}</option>
        <option v-for="kind in documentKinds" :key="kind" :value="kind">{{ t(`purchase_invoice.document_kind.${kind}`) }}</option>
      </select>
    </label>
    <label :class="labelClass">
      {{ t('purchase_approval.workflow.min_amount') }}
      <input type="number" step="0.01" min="0" max="999999999999.99" :value="rule.min_amount_czk ?? ''" :class="fieldClass" @input="setMinimum" />
    </label>
  </div>

  <ol class="space-y-3">
    <li v-for="(step, stepIndex) in rule.steps" :key="stepIndex" class="rounded-md border border-neutral-200 p-3 space-y-3">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <strong class="text-sm">{{ t('purchase_approval.workflow.step_number', { n: stepIndex + 1 }) }}</strong>
        <div class="flex flex-wrap gap-1">
          <button type="button" :class="btnOutlineSm('neutral')" :disabled="stepIndex === 0" @click="moveStep(stepIndex, -1)">
            <svg class="h-4 w-4 rotate-180" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevron" /></svg>
            {{ t('purchase_approval.workflow.move_up') }}
          </button>
          <button type="button" :class="btnOutlineSm('neutral')" :disabled="stepIndex === rule.steps.length - 1" @click="moveStep(stepIndex, 1)">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevron" /></svg>
            {{ t('purchase_approval.workflow.move_down') }}
          </button>
          <button type="button" :class="btnOutlineSm('danger')" @click="rule.steps.splice(stepIndex, 1)">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.trash" /></svg>
            {{ t('purchase_approval.workflow.remove_step') }}
          </button>
        </div>
      </div>
      <div class="grid gap-3 sm:grid-cols-2">
        <label :class="labelClass">
          {{ t('purchase_approval.workflow.step_name') }}
          <input v-model.trim="step.name" type="text" required maxlength="120" :class="fieldClass" />
        </label>
        <label :class="labelClass">
          {{ t('purchase_approval.workflow.step_mode') }}
          <select v-model="step.mode" :class="fieldClass">
            <option value="all">{{ t('purchase_approval.workflow.mode_all') }}</option>
            <option value="any">{{ t('purchase_approval.workflow.mode_any') }}</option>
          </select>
        </label>
      </div>
      <ul class="space-y-2">
        <li v-for="(approver, approverIndex) in step.approvers" :key="approverIndex"
            class="grid gap-2 items-end sm:grid-cols-[minmax(9rem,1fr)_minmax(11rem,2fr)_auto]">
          <label :class="labelClass">
            {{ t('purchase_approval.workflow.approver_kind') }}
            <select :value="approver.kind" :class="fieldClass" @change="setKind(step, approverIndex, $event)">
              <option value="user">{{ t('purchase_approval.workflow.kind_user') }}</option>
              <option value="group">{{ t('purchase_approval.workflow.kind_group') }}</option>
              <option value="dimension_owner" :disabled="rule.dimension_value_id === null">{{ t('purchase_approval.workflow.kind_dimension_owner') }}</option>
            </select>
          </label>
          <label v-if="approver.kind !== 'dimension_owner'" :class="labelClass">
            {{ t(approver.kind === 'user' ? 'purchase_approval.workflow.kind_user' : 'purchase_approval.workflow.kind_group') }}
            <select :value="approver.id ?? ''" required :class="fieldClass" @change="setSelectorId(step, approverIndex, $event)">
              <option value="" disabled>{{ t('purchase_approval.workflow.choose') }}</option>
              <option v-if="approver.id && !(approver.kind === 'user' ? users : groups).some(item => item.id === approver.id)"
                      :value="approver.id" disabled>{{ t('purchase_approval.workflow.unavailable_approver', { id: approver.id }) }}</option>
              <option v-for="item in (approver.kind === 'user' ? users : groups)" :key="item.id" :value="item.id">{{ item.name }}</option>
            </select>
          </label>
          <button type="button" :class="[btnOutlineSm('danger'), 'justify-self-start sm:col-start-3']" @click="step.approvers.splice(approverIndex, 1)">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
            {{ t('purchase_approval.workflow.remove_approver') }}
          </button>
        </li>
      </ul>
      <button type="button" :class="btnOutlineSm('primary')" :disabled="step.approvers.length >= 40" @click="appendSelector(step)">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
        {{ t('purchase_approval.workflow.add_approver') }}
      </button>
    </li>
  </ol>
  <button type="button" :class="btnOutlineSm('primary')" :disabled="rule.steps.length >= 12" @click="appendStep">
    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
    {{ t('purchase_approval.workflow.add_step') }}
  </button>
</template>
