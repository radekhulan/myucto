<script setup lang="ts" generic="K extends string">
/**
 * Seznam kroků postupu se stavem, poznámkou a akcí. Vzhled jako kroky průvodce uzávěrkou (PeriodClosing.vue).
 * Stav říká i text, ne jen barva a značka. Akci kreslí volající přes slot `action`.
 */
export type StepListStatus = 'done' | 'todo' | 'waiting' | 'unknown' | 'unavailable'
export interface StepListItem<Key extends string = string> { key: Key; label: string; status: StepListStatus; statusLabel: string; note?: string }
withDefaults(defineProps<{ steps: StepListItem<K>[]; /** false = bez čísel, když stránka vedle čísluje vlastní karty. */ numbered?: boolean }>(), { numbered: true })
defineSlots<{ action?(props: { step: StepListItem<K> }): unknown }>()

const ICON_CLASS: Record<StepListStatus, string> = {
  done: 'bg-success-50 text-success-600',
  todo: 'bg-primary-600 text-white',
  waiting: 'bg-neutral-100 text-neutral-500',
  unknown: 'bg-warning-50 text-warning-700',
  unavailable: 'bg-neutral-100 text-neutral-400',
}
function icon(status: StepListStatus, index: number, numbered: boolean): string {
  return status === 'done' ? '✓' : status === 'unknown' ? '?' : status === 'unavailable' ? '–' : numbered ? String(index + 1) : '•'
}
</script>

<template>
  <ol class="space-y-1">
    <li v-for="(step, index) in steps" :key="step.key" :data-step="step.key" :data-status="step.status" :aria-current="step.status === 'todo' ? 'step' : undefined"
      class="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-md px-3 py-2 text-sm" :class="step.status === 'todo' ? 'bg-primary-50' : ''">
      <span aria-hidden="true" class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-semibold" :class="ICON_CLASS[step.status]">{{ icon(step.status, index, numbered) }}</span>
      <span class="min-w-[11rem] flex-1">
        <span :class="step.status === 'todo' ? 'font-medium text-primary-700' : step.status === 'unavailable' ? 'text-neutral-500' : ''">{{ step.label }}</span>
        <span class="text-xs text-neutral-600"> · {{ step.statusLabel }}</span>
        <span v-if="step.note" class="block text-xs text-neutral-600">{{ step.note }}</span>
      </span>
      <slot name="action" :step="step" />
    </li>
  </ol>
</template>
