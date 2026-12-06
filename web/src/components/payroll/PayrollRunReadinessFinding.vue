<script setup lang="ts">
import { ICONS } from '@/components/ui/buttonStyles'

defineProps<{
  title: string
  count: number
  code: string
  decisionLabel?: string
  initiallyOpen?: boolean
}>()
</script>

<template>
  <li class="rounded-md border text-sm">
    <details class="group/readiness-finding" :open="initiallyOpen">
      <summary class="grid cursor-pointer list-none grid-cols-[auto_minmax(0,1fr)_auto] items-baseline gap-x-2 px-3 py-2 marker:content-none focus-visible:outline-payroll-500">
        <svg class="h-4 w-4 self-center transition-transform group-open/readiness-finding:rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
          <path :d="ICONS.chevronRight" />
        </svg>
        <span class="min-w-0">
          <span class="line-clamp-2 font-medium leading-5 group-open/readiness-finding:line-clamp-none">{{ title }}</span>
          <span v-if="decisionLabel" class="block text-xs leading-4 opacity-80">{{ decisionLabel }}</span>
        </span>
        <span v-if="count > 1" class="whitespace-nowrap rounded bg-surface px-1.5 text-xs font-semibold tabular-nums" :data-test="`run-readiness-count-${code}`">{{ count }}×</span>
      </summary>
      <div class="border-t border-current/10 px-3 pb-3 pt-2">
        <slot />
      </div>
    </details>
  </li>
</template>
