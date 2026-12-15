<script setup lang="ts">
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorCode } from '@/api/errors'
import { previewComgatePayout, type ComgatePayoutPreview } from '@/api/posComgatePayout'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { formInput } from '@/components/ui/formStyles'
import { formatDate, formatMoney } from '@/composables/useFormat'

const props = defineProps<{
  supplierId: number
  deviceId?: number
  devices: Array<{ id: number, name: string, code: string }>
}>()
const { t } = useI18n()
const control = useId()
const device = ref(props.deviceId === undefined ? '' : String(props.deviceId))
const file = ref<File>()
const result = ref<ComgatePayoutPreview>()
const error = ref('')
const busy = ref(false)
const filter = ref<'all' | 'review'>('all')
const page = ref(1)
const pageSize = 25
let controller: AbortController | undefined

const fields = ['gross', 'fee', 'net'] as const
const rows = computed(() => (result.value?.rows ?? []).filter(row => filter.value === 'all' || row.status !== 'matched'))
const pageCount = computed(() => Math.max(1, Math.ceil(rows.value.length / pageSize)))
const pageRows = computed(() => rows.value.slice((page.value - 1) * pageSize, page.value * pageSize))
const errorKeys = {
  pos_payout_no_file: 'no_file',
  pos_payout_file_size: 'file_size',
  pos_payout_invalid_device: 'invalid_device',
  pos_payout_invalid_csv: 'invalid_csv',
  pos_payout_total_mismatch: 'total_mismatch',
  pos_payout_row_limit: 'row_limit',
  forbidden: 'forbidden',
} as const

function resetResult() {
  controller?.abort()
  result.value = undefined
  error.value = ''
  busy.value = false
  page.value = 1
}

function chooseFile(event: Event) {
  file.value = (event.target as HTMLInputElement).files?.[0]
  resetResult()
}

async function submit() {
  if (!file.value) return
  resetResult()
  if (file.value.size > 1_048_576) {
    error.value = t('pos.payout.errors.file_size')
    return
  }

  const request = new AbortController()
  controller = request
  busy.value = true
  try {
    const preview = await previewComgatePayout(props.supplierId, device.value === '' ? null : Number(device.value), file.value, request.signal)
    if (!request.signal.aborted) {
      result.value = preview
      filter.value = 'all'
    }
  } catch (issue) {
    if (!request.signal.aborted) {
      const code = apiErrorCode(issue)
      const key = errorKeys[code as keyof typeof errorKeys] ?? 'generic'
      const data = (issue as { response?: { data?: { error?: { row?: unknown } } } })?.response?.data?.error
      const row = typeof data?.row === 'number' ? data.row : null
      error.value = [t('pos.payout.errors.' + key), row === null ? '' : t('pos.payout.row_number', { row })].filter(Boolean).join(' ')
    }
  } finally {
    if (!request.signal.aborted) busy.value = false
  }
}

function money(amount: number, currency = result.value?.currency) {
  return formatMoney(amount / 100, currency, 2)
}

watch(device, resetResult)
watch(filter, () => { page.value = 1 })
onBeforeUnmount(() => controller?.abort())
</script>

<template>
  <section class="min-w-0 space-y-4" :aria-label="t('pos.payout.title')" data-test="pos-comgate-payout">
    <p class="text-sm text-neutral-700">{{ t('pos.payout.instructions') }}</p>
    <form class="grid min-w-0 items-end gap-3 sm:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)_auto]" @submit.prevent="submit">
      <label class="block min-w-0 space-y-1">
        <span class="block text-sm font-medium">{{ t('pos.payout.csv') }}</span>
        <input type="file" accept=".csv,text/csv,text/plain" class="peer sr-only" required @change="chooseFile" />
        <span :class="[formInput, 'flex min-h-11 w-full min-w-0 cursor-pointer items-center gap-2 peer-focus-visible:ring-2 peer-focus-visible:ring-primary-500']"
          aria-hidden="true">
          <svg class="size-4 shrink-0 text-primary-700" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path :d="ICONS.doc" /></svg>
          <span class="truncate" :title="file?.name">{{ file?.name ?? t('pos.payout.choose_file') }}</span>
        </span>
      </label>
      <div class="min-w-0 space-y-1">
        <label :for="control + '-device'" class="block text-sm font-medium">{{ t('pos.payout.devices') }}</label>
        <select :id="control + '-device'" v-model="device" :class="[formInput, 'min-h-11 w-full min-w-0 truncate']">
          <option value="">{{ t('pos.sales_report.all_stations') }}</option>
          <option v-if="device !== '' && !devices.some(item => String(item.id) === device)" :value="device">
            {{ t('pos.sales_report.selected_station') }}
          </option>
          <option v-for="item in devices" :key="item.id" :value="String(item.id)">{{ item.code }} · {{ item.name }}</option>
        </select>
      </div>
      <button type="submit" :class="[btnFilled('primary'), 'min-h-11 justify-center whitespace-nowrap']" :disabled="!file || busy">
        <svg class="size-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.upload" /></svg>
        {{ t('pos.payout.preview') }}
      </button>
    </form>
    <p v-if="error" role="alert" class="rounded-lg bg-danger-50 p-3 text-sm text-danger-700">{{ error }}</p>
    <p v-else-if="busy" role="status" class="text-sm text-neutral-700">{{ t('common.loading') }}</p>
    <template v-if="result">
      <p class="flex flex-wrap gap-x-3 gap-y-1 text-sm text-neutral-700" role="status">
        <span>{{ t('pos.payout.payout_date', { date: formatDate(result.payout_date) }) }}</span>
        <span>{{ t('pos.payout.reference', { symbol: result.variable_symbol }) }}</span>
        <span>{{ t('pos.payout.matched', { matched: result.matched_count, total: result.rows.length }) }}</span>
      </p>
      <dl class="grid min-w-0 gap-1.5 min-[560px]:grid-cols-3">
        <div v-for="field in fields" :key="field" class="flex min-w-0 flex-wrap items-baseline justify-between gap-x-2 gap-y-1 rounded-lg px-3 py-2 min-[560px]:block"
          :class="field === 'net' ? 'bg-primary-50 text-primary-900' : 'bg-neutral-50 text-neutral-900'">
          <dt class="text-[11px] font-semibold sm:text-xs">{{ t('pos.payout.' + field) }}</dt>
          <dd class="whitespace-nowrap text-sm font-bold tabular-nums sm:text-base">{{ money(result.totals[field]) }}</dd>
        </div>
      </dl>
      <p class="text-xs text-neutral-700">{{ t('pos.payout.totals_scope') }}</p>
      <p v-if="!result.statement_total_verified" class="rounded-lg bg-warning-50 px-3 py-2 text-sm text-warning-900">
        {{ t('pos.payout.statement_total_missing') }}
      </p>
      <div class="flex flex-wrap items-baseline gap-2">
        <label :for="control + '-filter'" class="text-sm font-medium">{{ t('pos.payout.row_filter') }}</label>
        <select :id="control + '-filter'" v-model="filter" :class="[formInput, 'min-h-11 max-w-full']">
          <option value="all">{{ t('pos.payout.filter_all') }}</option>
          <option value="review">{{ t('pos.payout.filter_review') }}</option>
        </select>
      </div>
      <p v-if="rows.length === 0" class="rounded-lg bg-neutral-50 p-3 text-sm text-neutral-700">{{ t('pos.payout.no_review') }}</p>
      <ul v-else class="divide-y divide-neutral-200 rounded-lg border border-neutral-200 px-3">
        <li v-for="row in pageRows" :key="row.row" class="grid min-w-0 gap-2 py-2.5 text-sm xl:grid-cols-[minmax(0,1fr)_minmax(0,1.5fr)]">
          <div class="min-w-0 space-y-0.5">
            <p class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
              <strong class="break-all tabular-nums">{{ row.transaction_id ?? t('pos.payout.row_number', { row: row.row }) }}</strong>
              <span class="rounded px-1.5 py-0.5 text-xs font-medium"
                :class="row.status === 'matched' ? 'bg-success-50 text-success-900' : 'bg-warning-50 text-warning-900'">
                {{ t('pos.payout.status.' + row.status) }}
              </span>
            </p>
            <p v-if="row.merchant || row.device_name" class="break-words text-xs text-neutral-700">
              <span v-if="row.merchant">{{ t('pos.payout.merchant', { id: row.merchant }) }}</span>
              <span v-if="row.device_name">{{ row.merchant ? ' · ' : '' }}{{ row.device_name }}</span>
            </p>
            <a v-if="row.invoice_id !== null" :href="'/invoices/' + row.invoice_id" target="_blank" rel="noopener"
              class="inline-flex min-h-11 items-center gap-1 text-xs font-medium text-primary-700 hover:underline">
              <svg class="size-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.doc" /></svg>
              {{ t('pos.payout.receipt', { number: row.invoice_number ?? '#' + row.invoice_id }) }}
            </a>
            <p v-if="row.recorded_amount !== null && (row.status === 'amount_mismatch' || row.status === 'currency_mismatch')"
              class="break-words text-xs text-neutral-700">
              {{ t('pos.payout.recorded', { amount: money(row.recorded_amount, 'CZK') }) }}
            </p>
          </div>
          <dl class="grid min-w-0 gap-x-2 gap-y-1 min-[560px]:grid-cols-3">
            <div v-for="field in fields" :key="field" class="flex min-w-0 flex-wrap items-baseline justify-between gap-x-2 min-[560px]:block">
              <dt class="text-xs text-neutral-700">{{ t('pos.payout.' + field) }}</dt>
              <dd class="whitespace-nowrap font-medium tabular-nums">{{ money(row[field]) }}</dd>
            </div>
          </dl>
        </li>
      </ul>
      <div v-if="pageCount > 1" class="flex flex-wrap items-center justify-end gap-2"
        :aria-label="t('pos.sales_report.pages_label')">
        <button type="button" :class="[btnOutline('neutral'), 'min-h-11 min-w-11 justify-center px-2']" :disabled="page <= 1"
          :aria-label="t('pos.sales_report.previous_page')" @click="page--">
          <svg class="size-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
        </button>
        <span class="text-sm tabular-nums">{{ page }} / {{ pageCount }}</span>
        <button type="button" :class="[btnOutline('neutral'), 'min-h-11 min-w-11 justify-center px-2']" :disabled="page >= pageCount"
          :aria-label="t('pos.sales_report.next_page')" @click="page++">
          <svg class="size-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
        </button>
      </div>
    </template>
  </section>
</template>
