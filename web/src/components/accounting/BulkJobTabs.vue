<script setup lang="ts" generic="T extends string">
/** Záložky aplikace: stavy položek ve výsledku hromadné úlohy nebo přepnutí pohledu v dialogu. */
import { useI18n } from 'vue-i18n'

defineProps<{
  tabs: readonly T[]
  active: T
  /** Bez počtů se záložka zobrazí jen s názvem. */
  counts?: Partial<Record<T, number>>
  i18nPrefix: string
  label: string
}>()

defineEmits<{ (e: 'select', tab: T): void }>()

const { t } = useI18n()
</script>

<template>
  <div class="overflow-x-auto border-b border-neutral-200" role="tablist" :aria-label="label">
    <div class="flex min-w-max gap-1">
      <button v-for="tab in tabs" :key="tab" type="button" role="tab" :data-tab="tab"
        :aria-selected="active === tab" class="cursor-pointer whitespace-nowrap border-b-2 px-3 py-2 text-sm transition"
        :class="active === tab ? 'border-primary-600 text-primary-700 font-medium' : 'border-transparent text-neutral-600 hover:text-neutral-900'"
        @click="$emit('select', tab)">
        {{ t(i18nPrefix + '.tab.' + tab) }}<template v-if="counts"> ({{ counts[tab] ?? 0 }})</template>
      </button>
    </div>
  </div>
</template>
