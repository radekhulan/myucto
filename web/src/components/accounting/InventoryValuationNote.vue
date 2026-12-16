<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { StatementInventoryValuation } from '@/api/accounting'
import { formatDate } from '@/composables/useFormat'

defineProps<{ valuation: StatementInventoryValuation; format: (value: number) => string }>()
const { t } = useI18n()
</script>

<template>
  <template v-if="valuation.requested">
    <p v-if="valuation.status === 'applied'" class="mb-3 rounded-md border border-warning-500/30 bg-warning-50 px-3 py-2 text-xs text-warning-800"
      data-test="inventory-valuation-note">
      <strong>{{ t('accounting.inventory_valuation.note_title') }}</strong>
      {{ ' ' + t('accounting.inventory_valuation.note', {
        material: format(valuation.closing?.material ?? 0),
        goods: format(valuation.closing?.goods ?? 0),
        product: format(valuation.closing?.product ?? 0),
      }) }}
      <span v-if="valuation.valuation_method?.fifo_from" data-test="inventory-valuation-fifo">
        {{ ' ' + t('accounting.inventory_valuation.note_fifo', { date: formatDate(valuation.valuation_method.fifo_from) }) }}
      </span>
      <span v-if="(valuation.shortage ?? 0) !== 0 || (valuation.surplus ?? 0) !== 0" data-test="inventory-valuation-differences">
        {{ ' ' + t('accounting.inventory_valuation.note_differences', { shortage: format(valuation.shortage ?? 0), surplus: format(valuation.surplus ?? 0) }) }}
      </span>
      <span data-test="inventory-valuation-vh-effect">
        {{ ' ' + t('accounting.inventory_valuation.note_vh_effect', { amount: format(valuation.vh_effect ?? 0) }) }}
      </span>
    </p>
    <p v-else-if="valuation.status === 'unavailable'" class="mb-3 rounded-md border border-danger-500/40 bg-danger-50 px-3 py-2 text-xs text-danger-500"
      data-test="inventory-valuation-unavailable">
      <strong>{{ t('accounting.inventory_valuation.unavailable_title') }}</strong>
      {{ ' ' + t(`accounting.inventory_valuation.unavailable_${valuation.reason ?? 'posting_rule_missing'}`) }}
    </p>
    <p v-else class="mb-3 rounded-md border border-neutral-200 bg-neutral-50 px-3 py-2 text-xs text-neutral-600"
      data-test="inventory-valuation-skipped">
      {{ t(valuation.status === 'posted' ? 'accounting.inventory_valuation.skipped_posted' : 'accounting.inventory_valuation.skipped_dimension') }}
    </p>
  </template>
</template>
