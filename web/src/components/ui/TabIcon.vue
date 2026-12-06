<script setup lang="ts">
import { ICONS, type ActionIcon } from './buttonStyles'

defineProps<{ name: ActionIcon }>()
</script>

<template>
  <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
    <path :d="ICONS[name]" />
  </svg>
</template>
