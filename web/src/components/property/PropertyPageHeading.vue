<script setup lang="ts">
defineProps<{ title: string; description: string }>()
</script>

<template>
  <div class="flex flex-wrap items-start justify-between gap-3">
    <div class="min-w-0 flex-auto basis-96">
      <h1 class="text-2xl font-semibold">{{ title }}</h1>
      <p class="mt-1 max-w-4xl text-sm leading-relaxed text-neutral-500">{{ description }}</p>
    </div>
    <slot />
  </div>
</template>

<style src="./property.css"></style>
