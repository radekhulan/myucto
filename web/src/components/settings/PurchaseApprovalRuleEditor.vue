<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type {
  ApprovalGroup,
  ApprovalLookupDimension,
  ApprovalLookupUser,
  ApprovalRule,
} from '@/api/purchaseApprovalWorkflow'
import PurchaseApprovalStepsEditor from './PurchaseApprovalStepsEditor.vue'
import VendorPicker from '@/components/purchase/VendorPicker.vue'

const rule = defineModel<ApprovalRule>({ required: true })
defineProps<{
  users: ApprovalLookupUser[]
  groups: ApprovalGroup[]
  dimensions: ApprovalLookupDimension[]
  documentKinds: string[]
  dimensionTypes?: { id: number; name: string }[]
  managed?: boolean
}>()
const { t } = useI18n()

const labelClass = 'grid min-w-0 content-start gap-1 text-sm font-medium text-neutral-700'
const fieldClass = 'w-full min-w-0 h-9 rounded-md border border-neutral-300 bg-surface px-2 text-sm'

function setDimensionType(event: Event) {
  const id = Number((event.target as HTMLSelectElement).value)
  rule.value.dimension_type_id = id || null
  if (id) rule.value.dimension_value_id = null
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
      <select v-model="rule.dimension_value_id" :class="fieldClass" @change="rule.dimension_type_id = null">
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
        <option v-for="kind in documentKinds" :key="kind" :value="kind">
          {{ t(kind === 'order' || kind === 'contract' ? `procurement.kind.${kind}` : `purchase_invoice.document_kind.${kind}`) }}
        </option>
      </select>
    </label>
    <label :class="labelClass">
      {{ t('purchase_approval.workflow.min_amount') }}
      <input type="number" step="0.01" min="0" max="999999999999.99" :value="rule.min_amount_czk ?? ''" :class="fieldClass" @input="setMinimum" />
    </label>
    <label v-if="managed && dimensionTypes?.length" :class="labelClass">
      {{ t('flow_setup.dimension_type') }}
      <select :value="rule.dimension_type_id ?? ''" :class="fieldClass" @change="setDimensionType">
        <option value="">{{ t('flow_setup.no_dimension_type') }}</option>
        <option v-for="type in dimensionTypes" :key="type.id" :value="type.id">{{ type.name }}</option>
      </select>
    </label>
    <div v-if="managed">
      <VendorPicker :model-value="rule.vendor_id ?? null" @update:model-value="rule.vendor_id = $event" />
      <p class="mt-1 text-xs text-neutral-500">{{ t('flow_setup.any_vendor') }}</p>
    </div>
    <label v-if="managed" class="inline-flex items-center gap-2 text-sm">
      <input v-model="rule.additional" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
      {{ t('flow_setup.additional_rule') }}
    </label>
  </div>

  <PurchaseApprovalStepsEditor v-model="rule.steps" :users="users" :groups="groups"
    :allow-dimension-owner="rule.dimension_value_id != null || (managed && rule.dimension_type_id != null)" />
</template>
