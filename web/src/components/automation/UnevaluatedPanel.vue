<script setup lang="ts">
import { computed, onUnmounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { automationRecommendationsApi, type AutomationRecommendationsJob } from '@/api/automationRecommendations'
import { useAutomationStore } from '@/stores/automation'
import { useAuthStore } from '@/stores/auth'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'

/**
 * Pohyby v otevřeném období bez jakéhokoli návrhu: fronta kokpitu je pro ně prázdná.
 * „Vyhodnotit" je pošle stejným enginem jako import (pravidla jen jako návrh),
 * „Zaúčtovat ručně" otevře seznam nezaúčtovaných pohybů.
 */
const props = defineProps<{ supplierId: number; highlight?: boolean }>()
const emit = defineEmits<{ evaluated: [] }>()
const { t, d } = useI18n()
const store = useAutomationStore()
const auth = useAuthStore()
const job = ref<AutomationRecommendationsJob | null>(null)
const error = ref('')
let timer: ReturnType<typeof setTimeout> | undefined
let disposed = false

const row = computed(() => store.counts?.per_supplier.find(item => item.supplier_id === props.supplierId) ?? null)
const count = computed(() => row.value?.unevaluated ?? 0)
const running = computed(() => job.value?.status === 'queued' || job.value?.status === 'running')

async function poll() {
  clearTimeout(timer)
  try {
    const next = await automationRecommendationsApi.getJob(props.supplierId)
    if (disposed) return
    job.value = next
    if (next?.status === 'queued' || next?.status === 'running') timer = setTimeout(() => { void poll() }, 2000)
    else if (next?.status === 'completed') { await store.refresh(); emit('evaluated') }
    else if (next?.status === 'failed') error.value = t('automation.unevaluated.failed')
  } catch {
    if (!disposed) error.value = t('automation.load_error')
  }
}

async function evaluate() {
  if (running.value) return
  error.value = ''
  try {
    job.value = await automationRecommendationsApi.startJob(props.supplierId, true)
    void poll()
  } catch {
    error.value = t('automation.unevaluated.failed')
  }
}

onUnmounted(() => { disposed = true; clearTimeout(timer) })
</script>

<template>
  <section v-if="count > 0 || running" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border p-4"
    :class="highlight ? 'border-warning-500 bg-warning-50' : 'border-warning-200 bg-warning-50/60'" data-test="unevaluated-panel">
    <div class="min-w-0">
      <h2 class="text-sm font-semibold text-warning-800">{{ t('automation.unevaluated.title', { n: count }) }}</h2>
      <p class="text-sm text-warning-700">{{ t('automation.unevaluated.description') }}<template v-if="row?.unevaluated_oldest"> {{ t('automation.unevaluated.oldest', { date: d(new Date(row.unevaluated_oldest)) }) }}</template></p>
      <p v-if="running" role="status" class="mt-1 text-sm text-warning-800">{{ t('automation.unevaluated.running') }}</p>
      <p v-if="error" role="alert" class="mt-1 text-sm text-danger-700">{{ error }}</p>
    </div>
    <div class="flex flex-wrap gap-2">
      <button v-if="auth.canWrite('bank.rules')" type="button" :class="btnFilled('warning')" :disabled="running" data-test="unevaluated-evaluate" @click="evaluate"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.play" /></svg>{{ t('automation.unevaluated.evaluate') }}</button>
      <RouterLink :to="{ path: '/bank', query: { tab: 'posting' } }" :class="btnOutline('neutral')"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.edit" /></svg>{{ t('automation.unevaluated.manual') }}</RouterLink>
    </div>
  </section>
</template>
