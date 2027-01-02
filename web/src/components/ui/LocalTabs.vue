<script setup lang="ts" generic="T extends string">
import { nextTick, ref, useId } from 'vue'
import TabIcon from '@/components/ui/TabIcon.vue'
import type { ActionIcon } from '@/components/ui/buttonStyles'

const props = defineProps<{ label: string; items: readonly { key: T; label: string; icon: ActionIcon; count?: number }[]; disabled?: boolean }>()
const value = defineModel<T>({ required: true })
const root = ref<HTMLElement>()
const id = useId()

function onKey(event: KeyboardEvent, index: number) {
  const count = props.items.length
  const destination = event.key === 'ArrowLeft' ? (index - 1 + count) % count
    : event.key === 'ArrowRight' ? (index + 1) % count
      : event.key === 'Home' ? 0 : event.key === 'End' ? count - 1 : -1
  const tab = props.items[destination]
  if (!tab || props.disabled) return
  event.preventDefault()
  value.value = tab.key
  void nextTick(() => root.value?.querySelectorAll<HTMLElement>('[role="tab"]')[destination]?.focus())
}
</script>

<template>
  <div ref="root" role="tablist" :aria-label="label" class="flex flex-wrap gap-1 border-b border-neutral-200">
    <button v-for="(item, idx) in items" :id="`${id}-${item.key}`" :key="item.key" :data-tab="item.key" :disabled="disabled" type="button" role="tab"
      :aria-selected="value === item.key" :tabindex="value === item.key ? 0 : -1" :aria-controls="`${id}-panel`"
      class="inline-flex cursor-pointer items-center gap-1.5 whitespace-nowrap border-b-2 px-3 py-2 text-sm transition disabled:cursor-default disabled:opacity-50"
      :class="value === item.key ? 'border-primary-600 font-medium text-primary-700' : 'border-transparent text-neutral-600 hover:text-neutral-900'"
      @click="value = item.key" @keydown="onKey($event, idx)">
      <TabIcon :name="item.icon" />
      {{ item.label }}
      <span v-if="item.count !== undefined" class="rounded-full px-2 text-xs tabular-nums"
        :class="value === item.key ? 'bg-primary-100 text-primary-700' : 'bg-neutral-100 text-neutral-600'">{{ item.count }}</span>
    </button>
  </div>
  <slot name="actions" />
  <div :id="`${id}-panel`" role="tabpanel" :aria-labelledby="`${id}-${value}`">
    <slot />
  </div>
</template>
