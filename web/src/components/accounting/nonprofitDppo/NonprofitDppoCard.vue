<script setup lang="ts">
import type { NonprofitDppoCard } from './nonprofitDppoStatus'
/** Karta jednoho kroku: číslo nebo ✓ jako v uzávěrce a stav vždy i textem. */
defineProps<{ step: NonprofitDppoCard; title: string; number?: number; state?: 'done' | 'attention' | 'idle'; stateLabel?: string; /** Chyba akce spuštěné v této kartě; stránka na ni po akci přesune fokus. */ error?: string }>()
</script>
<template>
 <article :data-step="step" class="min-w-0 space-y-4 rounded-lg border border-neutral-200 bg-surface p-5 shadow-sm">
  <header class="flex flex-wrap items-center gap-x-3 gap-y-1">
   <span v-if="number" aria-hidden="true" class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-semibold" :class="state === 'done' ? 'bg-success-50 text-success-600' : 'bg-neutral-100 text-neutral-500'">{{ state === 'done' ? '✓' : number }}</span>
   <h2 tabindex="-1" class="text-lg font-semibold focus:outline-none">{{ title }}</h2>
   <span v-if="stateLabel" data-test="card-state" class="text-sm" :class="state === 'done' ? 'text-success-700 dark:text-success-800' : state === 'attention' ? 'text-warning-700' : 'text-neutral-500'">{{ stateLabel }}</span>
  </header>
  <p v-if="error" role="alert" tabindex="-1" data-action-error class="rounded-lg border border-danger-300 bg-danger-50 p-3 text-danger-700 focus:outline-none">{{ error }}</p>
  <slot />
 </article>
</template>
