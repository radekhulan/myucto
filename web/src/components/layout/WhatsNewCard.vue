<script setup lang="ts">
import type { Component } from 'vue'
import { useI18n } from 'vue-i18n'
import type { ReleaseEntry } from '@/api/update'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'

defineProps<{ release: ReleaseEntry; count: number; link: Component }>()
const emit = defineEmits<{ open: []; dismiss: [] }>()
const { t } = useI18n()
</script>

<template>
  <div class="mb-5 flex flex-wrap items-center gap-3 rounded-lg border border-primary-200 bg-primary-50 px-4 py-3 text-sm text-primary-900" role="status" data-test="whats-new-card">
    <svg class="h-5 w-5 shrink-0 text-primary-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.sparkle" /></svg>
    <div class="min-w-0 flex-1 basis-60">
      <p class="font-semibold">{{ t('whats_new.card_title', { version: release.version }) }}</p>
      <p v-if="release.summary" class="mt-0.5 line-clamp-2">{{ release.summary }}</p>
    </div>
    <component :is="link" to="/whats-new" :class="btnOutline('primary')" data-test="whats-new-open" @click="emit('open')">
      {{ count > 1 ? t('whats_new.card_open_count', { count }) : t('whats_new.card_open') }}
    </component>
    <button type="button" class="shrink-0 cursor-pointer rounded-md p-1 opacity-70 hover:bg-black/5 hover:opacity-100" :title="t('whats_new.card_dismiss')" :aria-label="t('whats_new.card_dismiss')" data-test="whats-new-dismiss" @click="emit('dismiss')">
      <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
    </button>
  </div>
</template>
