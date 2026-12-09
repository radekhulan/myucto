<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

/**
 * `confidence` = uložená jistota. U AI návrhů (KNN, LLM) je škálovaná do 0,40, aby nikdy
 * nedosáhla prahů automatického zaúčtování; pro ně se proto předává i `raw` (0..1)
 * a `band` (suggest = surová jistota aspoň 0,95, review = ke kontrole).
 */
const props = defineProps<{ confidence: number; raw?: number | null; band?: 'suggest' | 'review' | null }>()
const { t } = useI18n()

const normalized = computed(() => Math.min(1, Math.max(0, props.confidence)))
const level = computed(() => normalized.value >= 0.9 ? 'high' : normalized.value >= 0.7 ? 'medium' : 'low')
const label = computed(() => {
  if (props.band) {
    const raw = props.raw ?? Math.min(1, normalized.value / 0.4)
    return t(`automation.ai_band.${props.band}`, { pct: Math.round(Math.min(1, Math.max(0, raw)) * 100) })
  }
  return t('automation.confidence_label', {
    level: t(`automation.confidence.${level.value}`),
    pct: Math.round(normalized.value * 100),
  })
})
</script>

<template>
  <span class="text-xs whitespace-nowrap" :class="band === 'review' ? 'text-warning-700' : 'text-neutral-600'">{{ label }}</span>
</template>
