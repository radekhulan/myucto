<script setup lang="ts" generic="K extends string">
import type { RouteLocationRaw } from 'vue-router'
import StepListLabel from './StepListLabel.vue'
/**
 * Seznam kroků postupu se stavem, poznámkou a akcí. Vzhled jako kroky průvodce uzávěrkou (PeriodClosing.vue).
 * Stav říká i text, ne jen barva a značka. Řádek jde otevřít, jen když má kam vést (`to` nebo `open`);
 * akci pod řádkem kreslí volající přes slot `action`.
 */
export type StepListStatus = 'done' | 'todo' | 'ready' | 'waiting' | 'unknown' | 'unavailable'
export interface StepListItem<Key extends string = string> {
  key: Key; label: string; status: StepListStatus; statusLabel: string; note?: string
  /** Místo kroku na jiné stránce. */
  to?: RouteLocationRaw
  /** Místo kroku na této stránce: klik pošle událost `open`. */
  open?: boolean
}
withDefaults(defineProps<{ steps: StepListItem<K>[]; /** false = bez čísel, když stránka vedle čísluje vlastní karty. */ numbered?: boolean; /** Stránka právě pracuje: řádky zatím nikam nevedou. */ disabled?: boolean }>(), { numbered: true })
const emit = defineEmits<{ open: [key: K] }>()
defineSlots<{ action?(props: { step: StepListItem<K> }): unknown }>()

const ROW = 'flex w-full items-center gap-3 rounded-md px-3 py-2.5 text-left text-sm'
function current(status: StepListStatus): boolean { return status === 'todo' || status === 'ready' }
function mark(status: StepListStatus, index: number, numbered: boolean): string {
  return status === 'done' ? '✓' : status === 'unknown' ? '?' : status === 'unavailable' ? '–' : numbered ? String(index + 1) : '•'
}
</script>

<template>
  <ol>
    <li v-for="(step, index) in steps" :key="step.key" :data-step="step.key" :data-status="step.status" :aria-current="current(step.status) ? 'step' : undefined"
      class="rounded-md" :class="current(step.status) ? 'bg-primary-50' : !disabled && (step.to || step.open) ? 'hover:bg-neutral-50' : ''">
      <RouterLink v-if="step.to && !disabled" :to="step.to" data-row :class="ROW"><StepListLabel :step="step" :mark="mark(step.status, index, numbered)" /></RouterLink>
      <button v-else-if="step.open" type="button" data-row :class="[ROW, 'cursor-pointer disabled:cursor-not-allowed']" :disabled="disabled" @click="emit('open', step.key)">
        <StepListLabel :step="step" :mark="mark(step.status, index, numbered)" />
      </button>
      <div v-else :class="ROW"><StepListLabel :step="step" :mark="mark(step.status, index, numbered)" /></div>
      <slot name="action" :step="step" />
    </li>
  </ol>
</template>
