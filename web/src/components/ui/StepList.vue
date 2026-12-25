<script setup lang="ts" generic="K extends string">
import type { RouteLocationRaw } from 'vue-router'
import StepListLabel from './StepListLabel.vue'
/**
 * Seznam kroků postupu se stavem, poznámkou a akcí. Vzhled jako kroky průvodce uzávěrkou (PeriodClosing.vue).
 * Stav říká i text, ne jen barva a značka. Řádek jde otevřít, jen když má kam vést (`to` nebo `open`);
 * akci pod řádkem kreslí volající přes slot `action`.
 */
export type StepListStatus = 'done' | 'todo' | 'ready' | 'waiting' | 'optional' | 'unknown' | 'unavailable'
export interface StepListItem<Key extends string = string> {
  key: Key; label: string; status: StepListStatus; statusLabel: string; note?: string
  /** Místo kroku na jiné stránce. */
  to?: RouteLocationRaw
  /** Místo kroku na této stránce: klik pošle událost `open`. */
  open?: boolean
}
const props = defineProps<{ steps: StepListItem<K>[]; /** Stránka právě pracuje: řádky zatím nikam nevedou. */ disabled?: boolean; /** Krok otevřený vedle seznamu. Bez něj se zvýrazní krok na řadě. */ selected?: K }>()
const emit = defineEmits<{ open: [key: K] }>()
defineSlots<{ action?(props: { step: StepListItem<K> }): unknown }>()

const ROW = 'flex w-full items-center gap-3 rounded-md px-3 py-2.5 text-left text-sm'
function highlighted(step: StepListItem<K>): boolean { return props.selected !== undefined ? step.key === props.selected : step.status === 'todo' || step.status === 'ready' }
function mark(status: StepListStatus, index: number): string {
  return status === 'done' ? '✓' : status === 'unknown' ? '?' : status === 'unavailable' ? '–' : String(index + 1)
}
</script>

<template>
  <ol>
    <li v-for="(step, index) in steps" :key="step.key" :data-step="step.key" :data-status="step.status"
      class="rounded-md" :class="highlighted(step) ? 'bg-primary-50' : !disabled && (step.to || step.open) ? 'hover:bg-neutral-50' : ''">
      <RouterLink v-if="step.to && !disabled" :to="step.to" data-row :aria-current="highlighted(step) ? 'step' : undefined" :class="ROW"><StepListLabel :step="step" :mark="mark(step.status, index)" /></RouterLink>
      <button v-else-if="step.open" type="button" data-row :aria-current="highlighted(step) ? 'step' : undefined" :class="[ROW, 'cursor-pointer disabled:cursor-not-allowed']" :disabled="disabled" @click="emit('open', step.key)">
        <StepListLabel :step="step" :mark="mark(step.status, index)" />
      </button>
      <div v-else :class="ROW" :aria-current="highlighted(step) ? 'step' : undefined"><StepListLabel :step="step" :mark="mark(step.status, index)" /></div>
      <slot name="action" :step="step" />
    </li>
  </ol>
</template>
