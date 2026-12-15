<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { fetchPosSalesReport, type PosReportItemChannel, type PosReportFilters, type PosSalesReportData } from '@/api/posSalesReport'
import { apiErrorMessage } from '@/api/errors'
import FifoMarginSummary from '@/components/stock/FifoMarginSummary.vue'
import PosComgatePayout from './PosComgatePayout.vue'
import Modal from '@/components/ui/Modal.vue'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { formInput } from '@/components/ui/formStyles'
import { formatDate, formatMoney, formatNumber } from '@/composables/useFormat'

const props = defineProps<{ supplierId: number, deviceId?: number }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const filterId = useId()

const today = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Prague' }).format(new Date())
const form = reactive({ from: `${today.slice(0, 7)}-01`, to: today, device: '', unit: '', warehouse: '' })
const tab = ref<'summary' | 'documents' | 'payout'>('summary')
const data = ref<PosSalesReportData>()
const includeMargin = ref(false)
const filtersOpen = ref(false)
const busy = ref(false)
const error = ref('')
let controller: AbortController | undefined
const applied = ref<PosReportFilters>({ from: form.from, to: form.to })

const tabs = computed(() => data.value?.can_preview_payout ? (['summary', 'documents', 'payout'] as const) : (['summary', 'documents'] as const))

const filtersChanged = computed(() => form.from !== applied.value.from || form.to !== applied.value.to
  || form.device !== String(applied.value.device_id ?? '') || form.unit !== String(applied.value.unit_id ?? '')
  || form.warehouse !== String(applied.value.warehouse_id ?? ''))

const activeStation = computed(() => {
  const report = data.value
  if (!report || report.filters.device_id == null) return t('pos.sales_report.all_stations')
  if (report.filters.device_id === 0) return t('pos.sales_report.unassigned_station')
  return report.lookups.devices.find(device => device.id === report.filters.device_id)?.name ?? t('pos.sales_report.selected_station')
})

const activeWarehouse = computed(() => data.value?.lookups.warehouses?.find(
  warehouse => warehouse.id === data.value?.filters.warehouse_id,
)?.name)

function submit() {
  applied.value = {
    from: form.from,
    to: form.to,
    device_id: form.device === '' ? undefined : Number(form.device),
    unit_id: form.unit === '' ? undefined : Number(form.unit),
    warehouse_id: form.warehouse === '' ? undefined : Number(form.warehouse),
  }
  void load(1, true)
}

async function load(page: number, closeFilters = false) {
  controller?.abort()
  const request = new AbortController()
  controller = request
  busy.value = true
  error.value = ''
  try {
    const response = await fetchPosSalesReport(props.supplierId, applied.value, page, includeMargin.value, request.signal)
    if (!request.signal.aborted) {
      data.value = response
      if (!response.can_preview_payout && tab.value === 'payout') tab.value = 'summary'
      if (closeFilters) filtersOpen.value = false
    }
  } catch (issue) {
    if (!request.signal.aborted) error.value = apiErrorMessage(issue, t('pos.sales_report.load_failed'))
  } finally {
    if (!request.signal.aborted) busy.value = false
  }
}

function channelLabel(channel: PosReportItemChannel | null): string {
  if (channel === null) return t('pos.sales_report.unspecified_channel')
  if (channel === 'split') return t('pos.sales_report.mixed_payment')
  if (channel === 'bank_transfer') return t('pos.returns.bank_transfer')
  return t(`pos.channel.${channel}`)
}

function showMargin() {
  includeMargin.value = true
  void load(1)
}

watch(() => [props.supplierId, props.deviceId], () => {
  form.device = props.deviceId === undefined ? '' : String(props.deviceId)
  form.unit = ''
  form.warehouse = ''
  data.value = undefined
  tab.value = 'summary'
  includeMargin.value = false
  submit()
}, { immediate: true })
onBeforeUnmount(() => controller?.abort())
</script>

<template>
  <Modal :title="t('pos.sales_report.title')" width-class="max-w-4xl" @close="emit('close')">
    <div class="space-y-4 text-neutral-800" data-test="pos-sales-report">
      <div v-show="tab !== 'payout'" class="flex flex-wrap items-center justify-between gap-2">
        <p v-if="data" class="min-w-0 text-sm text-neutral-700">
          {{ formatDate(data.filters.from) }} – {{ formatDate(data.filters.to) }} · {{ activeStation }}
          <span v-if="activeWarehouse"> · {{ activeWarehouse }}</span>
        </p>
        <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" :aria-expanded="filtersOpen"
          :aria-controls="`${filterId}-form`" @click="filtersOpen = !filtersOpen">
          <svg class="size-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.funnel" /></svg>
          {{ t('pos.sales_report.edit_filters') }}
        </button>
      </div>
      <form v-show="filtersOpen && tab !== 'payout'" :id="`${filterId}-form`" class="grid min-w-0 grid-cols-1 items-end gap-2 min-[380px]:grid-cols-2 sm:grid-cols-3" @submit.prevent="submit">
        <label class="min-w-0 space-y-1 text-sm font-medium">
          <span>{{ t('pos.sales_report.from') }}</span>
          <input v-model="form.from" type="date" required :max="form.to" :class="[formInput, 'min-h-11 w-full min-w-0 px-1.5 sm:px-2']" />
        </label>
        <label class="min-w-0 space-y-1 text-sm font-medium">
          <span>{{ t('pos.sales_report.to') }}</span>
          <input v-model="form.to" type="date" required :min="form.from" :class="[formInput, 'min-h-11 w-full min-w-0 px-1.5 sm:px-2']" />
        </label>
        <div class="min-w-0 space-y-1 text-sm font-medium">
          <label :for="`${filterId}-device`">{{ t('pos.sales_report.station') }}</label>
          <select :id="`${filterId}-device`" v-model="form.device" :class="[formInput, 'min-h-11 w-full min-w-0 truncate']">
            <option value="">{{ t('pos.sales_report.all_stations') }}</option>
            <option value="0">{{ t('pos.sales_report.unassigned_station') }}</option>
            <option v-if="form.device && form.device !== '0' && !data?.lookups.devices.some(device => String(device.id) === form.device)"
              :value="form.device">{{ t('pos.sales_report.selected_station') }}</option>
            <option v-for="device in data?.lookups.devices" :key="device.id" :value="String(device.id)">
              {{ device.code }} · {{ device.name }}
            </option>
          </select>
        </div>
        <div class="min-w-0 space-y-1 text-sm font-medium">
          <label :for="`${filterId}-unit`">{{ t('pos.sales_report.unit') }}</label>
          <select :id="`${filterId}-unit`" v-model="form.unit" :class="[formInput, 'min-h-11 w-full min-w-0 truncate']">
            <option value="">{{ t('pos.sales_report.all_units') }}</option>
            <option v-for="unit in data?.lookups.units" :key="unit.id" :value="String(unit.id)">{{ unit.name }}</option>
          </select>
        </div>
        <div v-if="data?.lookups.warehouses?.length" class="min-w-0 space-y-1 text-sm font-medium">
          <label :for="`${filterId}-warehouse`">{{ t('pos.sales_report.warehouse') }}</label>
          <select :id="`${filterId}-warehouse`" v-model="form.warehouse" :class="[formInput, 'min-h-11 w-full min-w-0 truncate']">
            <option value="">{{ t('pos.sales_report.all_warehouses') }}</option>
            <option v-for="warehouse in data.lookups.warehouses" :key="warehouse.id" :value="String(warehouse.id)">{{ warehouse.name }}</option>
          </select>
        </div>
        <button type="submit" :class="[btnFilled('primary'), 'col-span-full min-h-11 justify-center sm:justify-self-start']"
          :disabled="busy || Boolean(data && !filtersChanged && !error)">
          <svg class="size-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.funnel" /></svg>
          {{ t('pos.sales_report.apply') }}
        </button>
      </form>

      <p v-if="error" role="alert" class="rounded-lg bg-danger-50 p-3 text-sm text-danger-700">{{ error }}</p>
      <p v-else-if="busy" role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>
      <template v-else-if="data">
        <p v-if="tab === 'summary'" class="text-xs text-neutral-600">{{ t('pos.sales_report.scope') }}</p>
        <dl v-if="tab === 'summary'" class="grid grid-cols-1 gap-1.5 min-[380px]:grid-cols-3">
          <div class="min-w-0 rounded-lg bg-success-50 px-3 py-2 text-success-900">
            <dt class="text-xs font-semibold">{{ t('pos.sales_report.sales') }} · {{ formatNumber(data.totals.sales_count) }}</dt>
            <dd class="break-words text-base font-bold tabular-nums sm:text-lg">{{ formatMoney(data.totals.sales_total) }}</dd>
          </div>
          <div class="min-w-0 rounded-lg bg-warning-50 px-3 py-2 text-warning-900">
            <dt class="text-xs font-semibold">{{ t('pos.sales_report.returns') }} · {{ formatNumber(data.totals.return_count) }}</dt>
            <dd class="break-words text-base font-bold tabular-nums sm:text-lg">{{ formatMoney(data.totals.returns_total) }}</dd>
          </div>
          <div class="min-w-0 rounded-lg bg-primary-50 px-3 py-2 text-primary-900">
            <dt class="text-xs font-semibold">{{ t('pos.sales_report.net') }}</dt>
            <dd class="break-words text-base font-bold tabular-nums sm:text-lg">{{ formatMoney(data.totals.net_total) }}</dd>
          </div>
        </dl>

        <div class="flex flex-wrap border-b border-neutral-200 sm:gap-1" role="group" :aria-label="t('pos.sales_report.title')">
          <button v-for="view in tabs" :key="view" type="button"
            class="min-h-11 cursor-pointer whitespace-nowrap border-b-2 px-1.5 text-[13px] font-medium min-[380px]:px-2.5 sm:px-4 sm:text-sm"
            :class="tab === view ? 'border-primary-600 text-primary-700' : 'border-transparent text-neutral-600 hover:text-neutral-900'"
            :aria-pressed="tab === view" @click="tab = view">
            {{ t(`pos.sales_report.tabs.${view}`) }}
          </button>
        </div>

        <PosComgatePayout v-if="tab === 'payout' && data.can_preview_payout"
          :supplier-id="supplierId" :device-id="applied.device_id || undefined" :devices="data.lookups.devices" />
        <p v-else-if="data.pagination.total === 0" role="status" class="rounded-lg bg-neutral-50 p-3 text-sm text-neutral-600">
          {{ t('pos.sales_report.empty') }}
        </p>
        <div v-else-if="tab === 'summary'" class="grid min-w-0 gap-4 md:grid-cols-2">
          <section class="min-w-0 rounded-lg border border-neutral-200 p-3">
            <h3 class="text-sm font-bold">{{ t('pos.sales_report.channels') }}</h3>
            <ul class="mt-1 divide-y divide-neutral-200">
              <li v-for="channel in data.channels" :key="channel.channel ?? 'unspecified'"
                class="flex flex-wrap items-baseline justify-between gap-x-2 gap-y-1 py-2 text-sm">
                <span class="min-w-0 break-words">{{ channelLabel(channel.channel) }}</span>
                <span class="break-words font-semibold tabular-nums">{{ formatMoney(channel.net_total) }}</span>
              </li>
            </ul>
          </section>
          <section class="min-w-0 rounded-lg border border-neutral-200 p-3">
            <h3 class="text-sm font-bold">{{ t('pos.sales_report.stations') }}</h3>
            <ul class="mt-1 divide-y divide-neutral-200">
              <li v-for="station in data.stations" :key="`${station.device_id}-${station.unit_id}`"
                class="flex flex-wrap items-baseline justify-between gap-x-2 gap-y-1 py-2 text-sm">
                <div class="min-w-0 break-words">
                  {{ station.device_name ?? t('pos.sales_report.unassigned_station') }}
                  <p v-if="station.unit_name" class="text-xs text-neutral-600">{{ station.unit_name }}</p>
                </div>
                <span class="break-words font-semibold tabular-nums">{{ formatMoney(station.net_total) }}</span>
              </li>
            </ul>
          </section>
          <section v-if="data.can_read_margin" class="min-w-0 rounded-lg border border-neutral-200 md:col-span-2">
            <template v-if="data.margin">
              <FifoMarginSummary v-if="data.margin.summary" :summary="data.margin.summary" />
              <p v-if="data.margin.reason" class="px-4 py-2.5 text-xs text-neutral-600">
                {{ t(`pos.sales_report.margin.${data.margin.reason}`) }}
              </p>
            </template>
            <button v-else type="button" :class="[btnOutline('neutral'), 'm-2 min-h-11']" @click="showMargin">
              <svg class="size-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.chart" /></svg>
              {{ t('pos.sales_report.margin.show') }}
            </button>
          </section>
        </div>
        <ul v-else class="divide-y divide-neutral-200 rounded-lg border border-neutral-200 px-2 sm:px-3">
          <li v-for="row in data.items" :key="`${row.kind}-${row.invoice_id}`"
            class="flex min-w-0 flex-wrap items-center justify-between gap-x-3 gap-y-1 py-2 text-sm">
            <div class="min-w-0">
              <a :href="`/invoices/${row.invoice_id}`" target="_blank" rel="noopener"
                class="inline-flex min-h-11 items-center gap-1.5 break-all font-semibold text-primary-700 hover:underline">
                <svg class="size-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.doc" /></svg>
                {{ row.number ?? `#${row.invoice_id}` }}
              </a>
              <p class="break-words text-xs text-neutral-600">
                {{ formatDate(row.date) }} · {{ channelLabel(row.channel) }} · {{ row.device_name ?? t('pos.sales_report.unassigned_station') }}
              </p>
            </div>
            <div class="min-w-0 text-right">
              <p class="break-words font-semibold tabular-nums" :class="row.kind === 'return' ? 'text-danger-700' : 'text-neutral-900'">
                {{ formatMoney(row.kind === 'return' ? `-${row.amount}` : row.amount) }}
              </p>
              <p v-if="row.kind === 'return'" class="text-xs text-neutral-600">{{ t('pos.sales_report.return') }}</p>
            </div>
          </li>
        </ul>
      </template>
    </div>

    <template v-if="data && tab === 'documents' && data.pagination.pages > 1" #footer>
      <div
        class="flex flex-wrap items-center justify-end gap-2" :aria-label="t('pos.sales_report.pages_label')">
        <button type="button" :class="[btnOutline('neutral'), 'min-h-11 min-w-11 justify-center px-2']"
          :aria-label="t('pos.sales_report.previous_page')" :disabled="busy || data.pagination.page <= 1"
          @click="load(data.pagination.page - 1)">
          <svg class="size-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
        </button>
        <span class="text-sm tabular-nums">{{ data.pagination.page }} / {{ data.pagination.pages }}</span>
        <button type="button" :class="[btnOutline('neutral'), 'min-h-11 min-w-11 justify-center px-2']"
          :aria-label="t('pos.sales_report.next_page')" :disabled="busy || data.pagination.page >= data.pagination.pages"
          @click="load(data.pagination.page + 1)">
          <svg class="size-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
        </button>
      </div>
    </template>
  </Modal>
</template>
