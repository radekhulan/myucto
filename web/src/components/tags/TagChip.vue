<script setup lang="ts">
import { computed } from 'vue'
import { DEFAULT_TAG_COLOR } from '@/api/entityTags'

/**
 * Štítek v barvě z číselníku. Text zůstává v neutrálním inkoustu, barva nese jen
 * tečka a průsvitné pozadí, takže čitelnost nezávisí na zvolené barvě ani na dark mode.
 */
const props = defineProps<{ name: string; color?: string | null }>()
const color = computed(() => /^#[0-9a-f]{6}$/i.test(props.color ?? '') ? props.color as string : DEFAULT_TAG_COLOR)
</script>

<template>
  <span class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs text-neutral-800 whitespace-nowrap max-w-full"
    :style="{ backgroundColor: `${color}1f`, boxShadow: `inset 0 0 0 1px ${color}59` }">
    <span class="w-2 h-2 rounded-full shrink-0" :style="{ backgroundColor: color }" aria-hidden="true" />
    <span class="truncate">{{ name }}</span>
    <slot />
  </span>
</template>
