<script setup lang="ts">
/** Panel kroku vedle seznamu kroků (StepList): nadpis, popis a obsah ve stejném vzhledu jako panel průvodce uzávěrkou (PeriodClosing.vue). */
defineProps<{
  title: string
  description?: string
  /** Potvrzení právě dokončeného kroku. */
  notice?: string
  /** Chyba akce spuštěné v panelu; stránka na ni po akci přesune fokus. */
  error?: string
}>()
defineSlots<{ default?(): unknown; /** Stav nebo akce vedle nadpisu. */ aside?(): unknown }>()
</script>

<template>
  <article class="min-w-0 space-y-4 rounded-lg border border-neutral-200 bg-surface p-5 shadow-sm">
    <p v-if="notice" role="status" data-test="step-notice" class="rounded-lg border border-success-300 bg-success-50 p-3 text-sm text-success-700 dark:text-success-800">{{ notice }}</p>
    <header class="flex flex-wrap items-center justify-between gap-3">
      <div class="min-w-0">
        <h2 tabindex="-1" class="text-lg font-semibold focus:outline-none">{{ title }}</h2>
        <p v-if="description" class="mt-0.5 text-sm text-neutral-500">{{ description }}</p>
      </div>
      <slot name="aside" />
    </header>
    <p v-if="error" role="alert" tabindex="-1" data-action-error class="rounded-lg border border-danger-300 bg-danger-50 p-3 text-danger-700 focus:outline-none">{{ error }}</p>
    <slot />
  </article>
</template>
