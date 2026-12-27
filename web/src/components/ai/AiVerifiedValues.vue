<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import type { AiVerifiedValue } from '@/api/aiAssistant'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { assistantPath } from '@/utils/aiAssistantContext'

const props = defineProps<{ values?: AiVerifiedValue[] | null; embedded?: boolean }>()
const { t } = useI18n()
const router = useRouter()
const rows = computed(() => (props.values ?? []).map(row => {
  const path = assistantPath(row.url)
  const to = path && router.resolve(path).matched.some(route => route.name && route.name !== 'not-found') ? path : null
  return { ...row, to }
}))
const primary = computed(() => rows.value.find(row => row.to)?.to)
</script>

<template>
  <section v-if="rows.length" class="space-y-2" data-test="ai-verified-values">
    <h4 class="flex items-center gap-1.5 text-sm font-medium text-neutral-800">
      <svg class="w-4 h-4 shrink-0 text-success-700" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.badgeCheck" /></svg>
      {{ t('accounting.ai_assistant.verified.heading') }}
    </h4>
    <div class="overflow-x-auto rounded-md border border-neutral-200">
      <table class="w-full text-left text-xs">
        <thead class="bg-neutral-50 text-neutral-700">
          <tr>
            <th scope="col" class="px-2 py-1.5">{{ t('accounting.ai_assistant.verified.fact') }}</th>
            <th scope="col" class="px-2 py-1.5">{{ t('accounting.ai_assistant.verified.value') }}</th>
            <th scope="col" class="px-2 py-1.5">{{ t('accounting.ai_assistant.verified.source') }}</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-neutral-100">
          <tr v-for="(row, index) in rows" :key="index">
            <th scope="row" class="px-2 py-1.5 font-normal text-neutral-700">{{ row.label }}</th>
            <td class="px-2 py-1.5 font-medium text-neutral-900 tabular-nums">{{ row.value }}</td>
            <td class="px-2 py-1.5 text-neutral-700">
              <RouterLink v-if="row.to" :to="row.to" :data-workspace-open="embedded ? 'tab' : undefined" class="text-primary-700 underline underline-offset-2">
                {{ row.source || t('accounting.ai_assistant.verified.open') }}
              </RouterLink>
              <template v-else>{{ row.source }}</template>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <RouterLink v-if="primary" :to="primary" :data-workspace-open="embedded ? 'tab' : undefined" :class="btnOutlineSm('primary')">
      <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
      {{ t('accounting.ai_assistant.verified.open') }}
    </RouterLink>
  </section>
</template>
