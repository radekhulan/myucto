<script setup lang="ts">
import TagChip from './TagChip.vue'
import type { EntityTag } from '@/api/entityTags'

defineProps<{ tags?: EntityTag[] | null; empty?: string }>()
</script>

<template>
  <span v-if="tags?.length" class="inline-flex flex-wrap gap-1 align-middle" :title="tags.map(tag => tag.name).join(', ')">
    <TagChip v-for="tag in tags" :key="tag.id" :name="tag.name" :color="tag.color" />
  </span>
  <span v-else-if="empty" class="text-neutral-400">{{ empty }}</span>
</template>
