<script setup lang="ts">
/** Hláška pod polem s částkou, kterou nejde přečíst. Prázdné pole chybou není. */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { isInvalidPayrollAmount } from '@/pages/payroll/payrollComponentsUi'

const props = defineProps<{ value: string }>()
const { t } = useI18n()
const invalid = computed(() => isInvalidPayrollAmount(props.value))
</script>

<template>
  <span v-if="invalid" role="alert" class="mt-1 block text-xs text-danger-600" data-test="payroll-amount-error">
    {{ t('payroll.quick_inputs.validation.amount_format') }}
  </span>
</template>
