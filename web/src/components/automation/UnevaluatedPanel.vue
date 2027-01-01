<script setup lang="ts">
import { computed, onUnmounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { automationRecommendationsApi, type AutomationRecommendationsJob } from '@/api/automationRecommendations'
import { apiErrorCode } from '@/api/errors'
import { useAutomationStore } from '@/stores/automation'
import { useAuthStore } from '@/stores/auth'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'

const props = defineProps<{ supplierId: number; highlight?: boolean }>()
const emit = defineEmits<{ evaluated: [] }>()
const { t, d } = useI18n()
const store = useAutomationStore()
const auth = useAuthStore()
const job = ref<AutomationRecommendationsJob | null>(null)
const error = ref('')
const starting = ref(false)
const confirmAuto = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined
let disposed = false

const row = computed(() => store.counts?.per_supplier.find(item => item.supplier_id === props.supplierId) ?? null)
const count = computed(() => row.value?.unevaluated ?? 0)
const running = computed(() => starting.value || job.value?.status === 'queued' || job.value?.status === 'running')
const report = computed(() => running.value ? null : job.value?.bank_evaluation ?? null)

async function poll(jobId: number) {
  clearTimeout(timer)
  try {
    const next = await automationRecommendationsApi.getJob(props.supplierId, jobId)
    if (disposed) return
    error.value = ''
    job.value = next
    if (next?.status === 'queued' || next?.status === 'running') {
      timer = setTimeout(() => { void poll(jobId) }, 2000)
    } else {
      if (next?.status !== 'completed') error.value = t('automation.unevaluated.failed')
      await store.refresh()
      if (!disposed) emit('evaluated')
    }
  } catch {
    if (disposed) return
    error.value = t('automation.load_error')
    if (running.value) timer = setTimeout(() => { void poll(jobId) }, 2000)
  }
}

async function evaluate(autoPost = false) {
  if (running.value) return
  confirmAuto.value = false
  starting.value = true
  error.value = ''
  job.value = null
  try {
    job.value = await automationRecommendationsApi.startJob(props.supplierId, autoPost
      ? { evaluate_bank: true, auto_post_bank: true }
      : { evaluate_bank: true })
    if (!disposed) void poll(job.value.id)
  } catch (e) {
    error.value = t(apiErrorCode(e) === 'job_mode_conflict' ? 'automation.unevaluated.busy' : 'automation.unevaluated.failed')
  } finally {
    starting.value = false
  }
}

onUnmounted(() => { disposed = true; clearTimeout(timer) })
</script>

<template>
  <section v-if="count > 0 || running || report || error" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border p-4"
    :class="highlight ? 'border-warning-500 bg-warning-50' : 'border-warning-200 bg-warning-50/60'" data-test="unevaluated-panel">
    <div class="min-w-0">
      <h2 class="text-sm font-semibold text-warning-800">{{ t('automation.unevaluated.title', { n: count }) }}</h2>
      <p class="text-sm text-warning-700">{{ t('automation.unevaluated.description') }}<template v-if="row?.unevaluated_oldest">{{ ' ' }}{{ t('automation.unevaluated.oldest', { date: d(new Date(row.unevaluated_oldest)) }) }}</template></p>
      <p v-if="running" role="status" class="mt-1 text-sm text-warning-800">{{ t('automation.unevaluated.running') }}</p>
      <p v-if="report" role="status" class="mt-1 text-sm text-warning-800">{{ t('automation.unevaluated.result', report) }}</p>
      <p v-if="error" role="alert" class="mt-1 text-sm text-danger-700">{{ error }}</p>
    </div>
    <div v-if="count > 0" class="flex flex-wrap gap-2">
      <template v-if="auth.canWrite('bank.rules')">
        <button type="button" :class="btnFilled('warning')" class="whitespace-nowrap" :disabled="running" data-test="unevaluated-evaluate" @click="evaluate()"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.play" /></svg>{{ t('automation.unevaluated.evaluate') }}</button>
        <button type="button" :class="btnOutline('warning')" class="whitespace-nowrap" :disabled="running" data-test="unevaluated-auto" @click="confirmAuto = true"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.coin" /></svg>{{ t('automation.unevaluated.auto') }}</button>
      </template>
      <RouterLink :to="{ path: '/bank', query: { tab: 'posting' } }" :class="btnOutline('neutral')" class="whitespace-nowrap"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.edit" /></svg>{{ t('automation.unevaluated.manual') }}</RouterLink>
    </div>
    <ConfirmDialog v-if="confirmAuto" :title="t('automation.unevaluated.auto_title')"
      :message="t('automation.unevaluated.auto_message')" :confirm-label="t('automation.unevaluated.auto_confirm')"
      variant="warning" @confirm="evaluate(true)" @cancel="confirmAuto = false" />
  </section>
</template>
