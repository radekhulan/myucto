<script setup lang="ts">
/** Štítek stavu ve stejném vzhledu jako závažnost v kontrole předpokladů uzávěrky (PeriodClosing.vue). Text dodá volající. */
export type StatusTone = 'success' | 'warning' | 'danger' | 'neutral'
defineProps<{ tone: StatusTone }>()
const TONES: Record<StatusTone, string> = {
  success: 'bg-success-50 text-success-600 dark:text-success-800',
  warning: 'bg-warning-50 text-warning-700',
  danger: 'bg-danger-50 text-danger-600 dark:text-danger-700',
  neutral: 'bg-neutral-100 text-neutral-600',
}
</script>

<template>
  <span class="inline-block whitespace-nowrap rounded px-2 py-0.5 text-xs font-medium" :class="TONES[tone]"><slot /></span>
</template>
