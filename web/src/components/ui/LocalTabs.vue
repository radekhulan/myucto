<script setup lang="ts" generic="T extends string">
import { nextTick, ref, useId } from 'vue'
import TabIcon from '@/components/ui/TabIcon.vue'
import type { ActionIcon } from '@/components/ui/buttonStyles'

const props = defineProps<{ label: string; items: readonly { key: T; label: string; icon: ActionIcon }[] }>()
const value = defineModel<T>({ required: true })
const root = ref<HTMLElement>()
const id = useId()

function onKey(event: KeyboardEvent, index: number) {
  const count = props.items.length
  const destination = event.key === 'ArrowLeft' ? (index - 1 + count) % count
    : event.key === 'ArrowRight' ? (index + 1) % count
      : event.key === 'Home' ? 0 : event.key === 'End' ? count - 1 : -1
  const tab = props.items[destination]
  if (!tab) return
  event.preventDefault()
  value.value = tab.key
  void nextTick(() => root.value?.querySelectorAll<HTMLElement>('[role="tab"]')[destination]?.focus())
}
</script>

<template>
  <div ref="root" role="tablist" :aria-label="label" class="flex flex-wrap gap-1 border-b border-neutral-200">
    <button v-for="(item, idx) in items" :id="`${id}-${item.key}`" :key="item.key" type="button" role="tab"
      :aria-selected="value === item.key" :tabindex="value === item.key ? 0 : -1" :aria-controls="`${id}-panel`"
      class="inline-flex cursor-pointer items-center gap-1.5 whitespace-nowrap border-b-2 px-3 py-2 text-sm transition"
      :class="value === item.key ? 'border-primary-600 font-medium text-primary-700' : 'border-transparent text-neutral-600 hover:text-neutral-900'"
      @click="value = item.key" @keydown="onKey($event, idx)">
      <TabIcon :name="item.icon" />
      {{ item.label }}
    </button>
  </div>
  <div :id="`${id}-panel`" role="tabpanel" :aria-labelledby="`${id}-${value}`">
    <slot />
  </div>
</template>
