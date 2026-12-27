<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { aiAssistantApi, type AiManualSearchHit } from '@/api/aiAssistant'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { assistantPath } from '@/utils/aiAssistantContext'

const { t } = useI18n()
const query = ref('')
const results = ref<AiManualSearchHit[]>([])
const state = ref<'idle' | 'loading' | 'done' | 'error'>('idle')
let controller: AbortController | null = null

function manualPath(path: string): string | null {
  const local = assistantPath(path)
  return local && /^\/manual(?:\/|[?#]|$)/.test(local) ? local : null
}

async function search() {
  const q = query.value.trim()
  if (q.length < 2) return
  controller?.abort()
  const pending = new AbortController()
  controller = pending
  state.value = 'loading'
  results.value = []
  try {
    const matches = await aiAssistantApi.manual(q, pending.signal)
    if (pending.signal.aborted) return
    results.value = matches.filter(match => manualPath(match.url))
    state.value = 'done'
  } catch {
    if (!pending.signal.aborted) state.value = 'error'
  }
}

onBeforeUnmount(() => controller?.abort())
</script>

<template>
  <section class="bg-surface border border-neutral-200 rounded-lg p-3 space-y-3" data-test="ai-manual-search">
    <form class="flex flex-wrap gap-2 items-center" @submit.prevent="search">
      <input v-model="query" type="search" maxlength="250" class="min-w-0 grow rounded-md border border-neutral-300 px-2 py-1.5 text-sm"
        :aria-label="t('accounting.ai_assistant.manual_search.title')" :placeholder="t('accounting.ai_assistant.manual_search.placeholder')" />
      <button type="submit" :class="btnOutlineSm('primary')" :disabled="query.trim().length < 2 || state === 'loading'">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.search" /></svg>
        {{ t('accounting.ai_assistant.manual_search.search') }}
      </button>
      <a href="/manual/" target="_blank" rel="noopener" :class="btnOutlineSm('neutral')">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.book" /></svg>
        {{ t('accounting.ai_assistant.manual_search.open') }}
      </a>
    </form>
    <p v-if="state === 'loading'" role="status" class="text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <p v-else-if="state === 'error'" role="status" class="text-sm text-warning-700">{{ t('accounting.ai_assistant.manual_search.failed') }}</p>
    <p v-else-if="state === 'done' && !results.length" role="status" class="text-sm text-neutral-500">{{ t('accounting.ai_assistant.manual_search.empty') }}</p>
    <ul v-if="results.length" class="divide-y divide-neutral-100">
      <li v-for="hit in results" :key="hit.section_id" class="py-2 text-sm">
        <a :href="manualPath(hit.url) ?? undefined" target="_blank" rel="noopener" class="font-medium text-primary-700 underline underline-offset-2">{{ hit.title }}</a>
        <p v-if="hit.snippet" class="mt-1 text-xs text-neutral-600 line-clamp-3">{{ hit.snippet }}</p>
      </li>
    </ul>
  </section>
</template>
