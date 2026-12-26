<script setup lang="ts">
import type { StepListItem, StepListStatus } from './StepList.vue'
/** Obsah řádku v seznamu kroků: kolečko, název a pod ním stav s poznámkou. */
defineProps<{ step: StepListItem; mark: string }>()

const ICON_CLASS: Record<StepListStatus, string> = {
  done: 'bg-success-50 text-success-600',
  todo: 'bg-primary-600 text-white',
  ready: 'bg-primary-600 text-white',
  waiting: 'bg-neutral-100 text-neutral-500',
  optional: 'bg-neutral-100 text-neutral-500',
  unknown: 'bg-warning-50 text-warning-700',
  unavailable: 'bg-neutral-100 text-neutral-400',
}
</script>

<template>
  <span aria-hidden="true" class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-semibold" :class="ICON_CLASS[step.status]">{{ mark }}</span>
  <span class="min-w-0 flex-1 break-words">
    <span class="block" :class="step.status === 'todo' || step.status === 'ready' ? 'font-medium text-primary-700' : step.status === 'unavailable' ? 'text-neutral-500' : ''">{{ step.label }}</span>
    <span class="block text-xs font-normal text-neutral-600">{{ step.statusLabel }}<template v-if="step.note"> · {{ step.note }}</template></span>
  </span>
</template>
