<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ICONS } from './buttonStyles'

/**
 * Pole hledání v liště filtrů s lupou, vlastním křížkem a klávesou Esc.
 *
 * Nativní křížek `type="search"` kreslí jen Chrome a Edge, Firefox ne. Nativní proto
 * skrýváme a vlastní tlačítko vypadá i funguje stejně ve všech prohlížečích.
 * Esc text vymaže jen tehdy, když nějaký je; prázdné pole Esc pustí dál (zrušení výběru).
 */
const model = defineModel<string>({ required: true })
defineProps<{ placeholder?: string }>()
const { t } = useI18n()
const input = ref<HTMLInputElement | null>(null)

function clear() {
  model.value = ''
  input.value?.focus()
}

function onKeydown(event: KeyboardEvent) {
  if (event.key !== 'Escape' || !model.value) return
  event.preventDefault()
  event.stopPropagation()
  model.value = ''
}

defineExpose({ focus: () => input.value?.focus() })
</script>

<template>
  <div class="relative">
    <svg class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-neutral-400"
      fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
      <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11a6 6 0 1 1-12 0 6 6 0 0 1 12 0z" />
    </svg>
    <input
      ref="input"
      v-model="model"
      type="search"
      :placeholder="placeholder"
      class="w-full h-9 pl-9 pr-9 border border-neutral-300 rounded-md text-sm max-md:h-10 max-md:text-base focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none [&::-webkit-search-cancel-button]:appearance-none"
      data-test="search-input"
      @keydown="onKeydown"
    />
    <button v-if="model" type="button"
      class="cursor-pointer absolute right-1.5 top-1/2 -translate-y-1/2 inline-flex h-6 w-6 items-center justify-center rounded text-neutral-400 transition-colors hover:bg-neutral-100 hover:text-neutral-700"
      :aria-label="t('common.search_clear')" :title="t('common.search_clear')" data-test="search-clear"
      @click="clear">
      <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" />
      </svg>
    </button>
  </div>
</template>
