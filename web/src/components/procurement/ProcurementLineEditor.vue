<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { ProcurementLineInput, ProcurementLookups } from '@/api/procurement'
import { fieldClass, labelClass } from '@/pages/procurement/procurementModel'
import { formatMoney } from '@/composables/useFormat'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import ProcurementDimensionPicker from './ProcurementDimensionPicker.vue'

const props = defineProps<{ lookups: ProcurementLookups; currency: string; index: number; stock?: boolean; removable: boolean; defaultRequester: number | null }>()
const line = defineModel<ProcurementLineInput>({ required: true })
const emit = defineEmits<{ remove: [] }>()
const { t } = useI18n()

const net = computed(() => Math.round((Number(line.value.quantity) * Number(line.value.unit_price) + Number.EPSILON) * 100) / 100)
const gross = computed(() => net.value * (1 + Number(line.value.vat_rate) / 100))
const requesterName = computed(() => props.lookups.users.find(user => user.id === props.defaultRequester)?.name)
</script>

<template>
  <fieldset class="min-w-0 space-y-3 rounded-lg border border-neutral-200 bg-surface p-3 sm:p-4">
    <legend class="sr-only">{{ t('procurement.fields.line_number', { n: index + 1 }) }}</legend>
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h3 class="text-sm font-semibold">{{ t('procurement.fields.line_number', { n: index + 1 }) }}</h3>
      <button v-if="removable" type="button" :class="btnOutlineSm('danger')" @click="emit('remove')">
        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.trash" /></svg>
        {{ t('procurement.fields.remove_line') }}
      </button>
    </div>
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
      <label :class="[labelClass, 'lg:col-span-2']">
        {{ t('procurement.fields.description') }}
        <input v-model.trim="line.description" required maxlength="500" :readonly="stock" :class="fieldClass" />
      </label>
      <label :class="labelClass">
        {{ t('procurement.fields.mode') }}
        <select v-model="line.mode" :disabled="stock" :class="fieldClass" @change="line.mode === 'amount' && (line.quantity = 1)">
          <option value="quantity">{{ t('procurement.mode.quantity') }}</option>
          <option value="amount">{{ t('procurement.mode.amount') }}</option>
        </select>
      </label>
      <label :class="labelClass">
        {{ t('procurement.fields.requester') }}
        <select v-model="line.requester_id" :class="fieldClass">
          <option :value="null">{{ requesterName ? t('procurement.fields.default_requester_named', { name: requesterName }) : t('procurement.fields.default_requester') }}</option>
          <option v-if="line.requester_id && !lookups.users.some(user => user.id === line.requester_id)" :value="line.requester_id">#{{ line.requester_id }}</option>
          <option v-for="user in lookups.users" :key="user.id" :value="user.id">{{ user.name }}</option>
        </select>
      </label>
      <label v-if="line.mode === 'quantity'" :class="labelClass">
        {{ t('procurement.fields.quantity') }}
        <input v-model.number="line.quantity" type="number" step="0.0001" min="0.0001" required :readonly="stock" :class="fieldClass" />
      </label>
      <label v-if="line.mode === 'quantity'" :class="labelClass">
        {{ t('procurement.fields.unit') }}
        <input v-model.trim="line.unit" maxlength="32" :readonly="stock" :class="fieldClass" />
      </label>
      <label :class="labelClass">
        {{ t(line.mode === 'amount' ? 'procurement.fields.net' : 'procurement.fields.unit_price') }}
        <input v-model.number="line.unit_price" type="number" step="0.000001" min="0" required :readonly="stock" :class="fieldClass" />
      </label>
      <label :class="labelClass">
        {{ t('procurement.fields.vat_rate') }}
        <input v-model.number="line.vat_rate" type="number" step="0.01" min="0" max="100" required :readonly="stock" :class="fieldClass" />
      </label>
      <div class="self-end py-1 text-sm text-neutral-600">
        <span>{{ t('procurement.fields.gross') }}</span>
        <strong class="ml-1 font-mono text-neutral-900">{{ formatMoney(gross, currency) }}</strong>
      </div>
      <label :class="labelClass">
        {{ t('procurement.fields.delivery_date') }}
        <input v-model="line.delivery_date" type="date" :class="fieldClass" />
      </label>
      <label :class="labelClass">
        {{ t('procurement.fields.due_date') }}
        <input v-model="line.due_date" type="date" :class="fieldClass" />
      </label>
      <ProcurementDimensionPicker v-model="line.dimension_ids" :dimensions="lookups.dimensions" />
    </div>
  </fieldset>
</template>
