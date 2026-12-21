<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { useI18n } from 'vue-i18n'
import type { ClosingState, ClosingStepPayload } from '@/api/closing'
import { stockApi, type StockReconciliation, type StockVatHistory } from '@/api/stock'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { useAuthStore } from '@/stores/auth'
import TabIcon from '@/components/ui/TabIcon.vue'
import { btnOutline } from '@/components/ui/buttonStyles'

const props = defineProps<{
  period: ClosingState['period']
  precheck: NonNullable<ClosingState['stock_acquisition_precheck']>
  review: ClosingStepPayload | null
}>()
const { t } = useI18n()
const auth = useAuthStore()
const report = ref<Extract<StockReconciliation, { method: 'A' }>>()
const history = ref<Extract<StockVatHistory, { enabled: true }>>()
const loading = ref(false)
const failed = ref(false)
const historyFailed = ref(false)
const offset = ref(0)
let sequence = 0

async function loadHistory(page: number, current: number) {
  historyFailed.value = false
  try {
    const data = await stockApi.vatHistory(props.period.ends_on, page)
    if (current !== sequence) return
    history.value = data.enabled ? data : undefined
    offset.value = page
  } catch {
    if (current === sequence) historyFailed.value = true
  }
}

async function changePage(page: number) {
  const current = ++sequence
  loading.value = true
  await loadHistory(page, current)
  if (current === sequence) loading.value = false
}

watch(() => props.precheck, async () => {
  const current = ++sequence
  report.value = undefined
  history.value = undefined
  loading.value = true
  failed.value = false
  const vat = loadHistory(0, current)
  try {
    const result = await stockApi.reconcile(props.period.ends_on)
    if (current !== sequence) return
    if (result.method === 'A') report.value = result
    else failed.value = true
  } catch {
    if (current === sequence) failed.value = true
  } finally {
    await vat
    if (current === sequence) loading.value = false
  }
}, { immediate: true })

const differences = computed(() => [
  ...Object.values(report.value?.rows ?? {}),
  ...(report.value?.analytics ?? []),
].filter(row => row.difference !== 0 || row.book < 0 || ('current_difference' in row && row.current_difference)))
const checkLink = computed(() => ({ name: 'stock-reports', query: { accounting_tab: 'reconciliation', reconciliation: props.period.ends_on } }))
const taxLink = computed(() => ({ name: 'stock-reports', query: {
  accounting_tab: 'tax', reconciliation: props.period.ends_on, tax_from: props.period.starts_on,
} }))
const confirmed = computed(() => Boolean(report.value && props.review?.method === 'A' && props.review.review_note)
  && props.review?.review_fingerprint === report.value?.review_fingerprint
  && props.review?.allowance_fingerprint === report.value?.allowances?.fingerprint)
const stale = computed(() => props.review?.method === 'A' && report.value
  && (props.review.review_fingerprint !== report.value.review_fingerprint
    || props.review.allowance_fingerprint !== report.value.allowances?.fingerprint))
const canPost = computed(() => auth.canWrite('accounting.journal.post') && auth.canWrite('accounting') && auth.canWrite('stock'))
</script>

<template>
  <div class="space-y-2 border-t border-neutral-200 pt-2" data-test="stock-closing-tasks">
    <p v-if="loading" role="status">{{ t('common.loading') }}</p>
    <p v-if="failed || historyFailed" class="text-warning-800" role="alert">
      {{ t('accounting.closing.stock_preflight.incomplete') }}
    </p>
    <div v-if="report && (differences.length || report.missing.length || report.allowances?.blocking)" class="space-y-1">
      <h3 class="font-medium text-danger-700">{{ t('accounting.closing.stock_preflight.stock_blocked') }}</h3>
      <ul class="list-disc space-y-1 pl-5">
        <li v-for="(row, index) in differences" :key="index">
          <RouterLink :to="checkLink" class="text-primary-700 underline">
            {{ row.account }} · {{ t('stock.perpetual.book') }} {{ formatMoney(row.book) }} ·
            {{ t('stock.perpetual.difference') }} {{ formatMoney(row.difference) }}
            <template v-if="'current_difference' in row && row.current_difference">
              · {{ t('accounting.closing.stock_preflight.current') }} {{ formatMoney(Number(row.current_difference)) }}
            </template>
          </RouterLink>
        </li>
        <li v-for="doc in report.missing" :key="doc.id">
          <RouterLink :to="{ name: 'stock-document-detail', params: { id: doc.id } }" class="text-primary-700 underline">
            {{ t('accounting.closing.stock_preflight.missing') }} · {{ doc.doc_number }}
          </RouterLink>
        </li>
        <li v-if="report.allowances?.blocking">
          <RouterLink :to="history && canPost ? { ...taxLink, query: { ...taxLink.query, tax_section: 'allowances' } } : checkLink" class="text-primary-700 underline">
            {{ t('accounting.closing.stock_preflight.allowance_fix', { count: report.allowances.blocking }) }}
          </RouterLink>
          <span v-if="!canPost"> {{ t('accounting.closing.stock_preflight.ask_post') }}</span>
        </li>
      </ul>
    </div>
    <p v-else-if="report?.ok" class="text-success-700">{{ t('stock.perpetual.ok') }}</p>
    <div v-if="report?.allowances?.review_count || confirmed || stale">
      <h3 class="font-medium">{{ t(confirmed ? 'accounting.closing.stock_preflight.documented' : 'accounting.closing.stock_preflight.note') }}</h3>
      <RouterLink :to="checkLink" class="text-primary-700 underline">
        <template v-if="report?.allowances?.review_count">{{ t('accounting.closing.stock_preflight.allowance_review', { count: report.allowances.review_count }) }}</template>
        <template v-else>{{ t('stock.perpetual.check') }}</template>
      </RouterLink>
      <p v-if="stale" class="text-warning-800">{{ t('accounting.closing.stock_preflight.stale') }}</p>
      <p v-if="!confirmed">{{ t('accounting.closing.stock_preflight.note_help') }}</p>
    </div>
    <ul v-if="history && (history.pending_gifts || history.unlinked_norm_document)" class="list-disc space-y-1 pl-5">
      <li v-if="history.pending_gifts">
        <RouterLink :to="{ ...taxLink, query: { ...taxLink.query, tax_revalued: '1' } }" class="text-primary-700 underline">
          {{ t('accounting.closing.stock_preflight.gift_checks', { count: history.pending_gifts }) }}
        </RouterLink>
      </li>
      <li v-if="history.unlinked_norm_document">
        <RouterLink :to="{ ...taxLink, query: { ...taxLink.query, tax_document: String(history.unlinked_norm_document) } }" class="text-primary-700 underline">
          {{ t('accounting.closing.stock_preflight.norm_journal') }} #{{ history.unlinked_norm_document }}
        </RouterLink>
        <span v-if="!canPost"> {{ t('accounting.closing.stock_preflight.ask_post') }}</span>
      </li>
    </ul>
    <div v-if="history && (history.estimates.length || offset || history.filings?.length || history.filings === null)" class="space-y-1">
      <h3 class="font-medium text-warning-800">{{ t('accounting.closing.stock_preflight.history') }}</h3>
      <p v-if="history.estimates.length">{{ t('accounting.closing.stock_preflight.estimate_help') }}</p>
      <ul class="list-disc space-y-1 pl-5">
        <li v-for="row in history.estimates" :key="row.document_id">
          <RouterLink :to="{ ...taxLink, query: { ...taxLink.query, tax_document: String(row.document_id) } }" class="text-primary-700 underline">
            {{ t('stock.tax.protocol') }} #{{ row.document_id }} · {{ formatDate(row.vat_on) }}
          </RouterLink>
        </li>
      </ul>
      <div v-if="offset || history.has_more" class="flex flex-wrap gap-2">
        <button type="button" :class="btnOutline('neutral')" :disabled="loading || !offset" @click="changePage(offset - 50)">
          <TabIcon name="minus" /> {{ t('stock.tax.previous') }}
        </button>
        <button type="button" :class="btnOutline('neutral')" :disabled="loading || !history.has_more" @click="changePage(offset + 50)">
          <TabIcon name="plus" /> {{ t('stock.tax.next') }}
        </button>
      </div>
      <p v-if="history.filings === null">{{ t('accounting.closing.stock_preflight.ask_reports') }}</p>
      <ul v-else class="list-disc space-y-1 pl-5">
        <li v-for="row in history.filings" :key="row.submission_id">
          <RouterLink :to="{ name: 'reports-submissions', query: { submission_id: String(row.submission_id) } }" class="text-primary-700 underline">
            {{ t(`accounting.closing.stock_preflight.${row.problem}`) }} · {{ formatDate(row.period_end) }} · #{{ row.submission_id }}
          </RouterLink>
        </li>
      </ul>
    </div>
  </div>
</template>
