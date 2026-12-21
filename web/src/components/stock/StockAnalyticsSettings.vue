<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { stockApi, type StockAnalyticAssignment, type StockAnalyticKind, type StockAnalyticsState, type StockAnalyticsTransferPreview } from '@/api/stock'
import { apiErrorCode } from '@/api/errors'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import DateInput from '@/components/ui/DateInput.vue'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { useToast } from '@/composables/useToast'
import { useDemoMode } from '@/composables/useDemoMode'
import { formatMoney } from '@/composables/useFormat'
import { appIsoDate } from '@/utils/date'

const { t, te } = useI18n()
const supplier = useSupplierStore()
const auth = useAuthStore()
const toast = useToast()
const { blockDemoMutation } = useDemoMode()
const kinds: StockAnalyticKind[] = ['material', 'goods', 'product']
const date = ref(appIsoDate())
const snapshot = ref<StockAnalyticsState | null>(null)
const mapping = ref<StockAnalyticsState['mapping']>({})
const busy = ref(false)
const error = ref('')
const transfer = ref<StockAnalyticsTransferPreview | null>(null)
const supplierId = computed(() => supplier.currentSupplier?.id ?? 0)
const editable = computed(() => snapshot.value?.enabled === true && snapshot.value.method_a
  && auth.hasCommercialFeatures && !auth.isClientRole
  && auth.canWrite('accounting') && auth.canWrite('stock') && auth.canWrite('settings.company.write'))
const canTransfer = computed(() => editable.value && snapshot.value?.opening_transfer_available && auth.canWrite('accounting.journal.post'))
let ticket = 0

function apply(data: StockAnalyticsState) {
  snapshot.value = data
  mapping.value = Object.fromEntries(data.warehouses.map(w => [w.id, { ...data.mapping[w.id] }]))
}

function message(reason: unknown) {
  const key = `stock.analytics.errors.${apiErrorCode(reason)}`
  return te(key) ? t(key) : t('stock.analytics.error')
}

async function load() {
  const request = ++ticket
  const company = supplierId.value
  const effective = date.value
  error.value = ''
  transfer.value = null
  snapshot.value = null
  busy.value = Boolean(company && effective)
  if (!company || !effective) return
  try {
    const data = await stockApi.getAnalytics(company, effective)
    if (ticket === request && data.supplier_id === company) apply(data)
  } catch (reason) {
    if (ticket === request) error.value = message(reason)
  } finally {
    if (ticket === request) busy.value = false
  }
}

const changes = computed<StockAnalyticAssignment[]>(() => (snapshot.value?.warehouses ?? [])
  .flatMap(w => kinds.flatMap(kind => {
    const code = mapping.value[w.id]?.[kind] ?? null
    return code === (snapshot.value?.mapping[w.id]?.[kind] ?? null)
      ? [] : [{ warehouse_id: w.id, item_type: kind, account_code: code }]
  })))

async function previewTransfer() {
  const original = snapshot.value
  if (!original || !canTransfer.value || busy.value || !changes.value.length) return
  const request = ++ticket
  busy.value = true
  error.value = ''
  transfer.value = null
  try {
    const data = await stockApi.previewAnalyticsTransfer(original.supplier_id, original.date, original.revision, changes.value)
    if (ticket === request) transfer.value = data
  } catch (reason) {
    if (ticket === request) error.value = message(reason)
  } finally {
    if (ticket === request) busy.value = false
  }
}

async function save(transferHash?: string) {
  const original = snapshot.value
  if (!original || !editable.value || busy.value || !changes.value.length || blockDemoMutation()) return
  const request = ++ticket
  busy.value = true
  error.value = ''
  try {
    const data = await stockApi.updateAnalytics(original.supplier_id, original.date, original.revision, changes.value, transferHash)
    if (ticket === request && data.supplier_id === supplierId.value) {
      apply(data)
      toast.success(data.transfer_journal_entry_id
        ? t('stock.analytics.transfer.posted', { id: data.transfer_journal_entry_id })
        : t('common.saved'))
    }
  } catch (reason) {
    if (ticket === request) {
      transfer.value = null
      error.value = message(reason)
    }
  } finally {
    if (ticket === request) busy.value = false
  }
}

const actions = computed<ActionItem[]>(() => {
  const hash = canTransfer.value ? transfer.value?.preview_hash : null
  const disabled = busy.value || !changes.value.length
  return [
    {
      key: 'save-analytics', label: canTransfer.value ? t('stock.analytics.transfer.save_manual') : t('common.save'),
      icon: 'check', tier: hash ? 'secondary' : 'primary', variant: hash ? 'neutral' : 'primary',
      disabled, run: () => save(),
    },
    {
      key: 'preview-analytics-transfer', label: t('stock.analytics.transfer.preview'), icon: 'eye',
      tier: 'secondary', variant: 'neutral', show: canTransfer.value && !hash, disabled, run: previewTransfer,
    },
    {
      key: 'confirm-analytics-transfer', label: t('stock.analytics.transfer.confirm'), icon: 'check',
      tier: 'primary', variant: 'primary', show: Boolean(hash), disabled, run: () => save(hash ?? undefined),
    },
  ]
})

watch([supplierId, date], () => { void load() }, { immediate: true })
watch(changes, () => { transfer.value = null })
</script>

<template>
  <section class="space-y-4 rounded-lg border border-neutral-200 bg-surface p-4 sm:p-5" data-test="stock-analytics-settings">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <h3 class="font-semibold">{{ t('stock.analytics.title') }}</h3>
      <label class="text-sm">
        {{ t('stock.analytics.date') }}
        <DateInput v-model="date" class="block h-9 rounded border border-neutral-300 px-2" />
      </label>
    </div>
    <p v-if="busy && !snapshot" role="status" class="text-sm">{{ t('common.loading') }}</p>
    <p v-if="error" role="alert" class="text-sm text-danger-700">{{ error }}</p>
    <template v-if="snapshot?.method_a && snapshot.enabled">
      <p class="text-sm text-neutral-600">{{ t('stock.analytics.opening_hint') }}</p>
      <div v-for="warehouse in snapshot.warehouses" :key="warehouse.id" class="grid gap-3 rounded border border-neutral-200 p-3 sm:grid-cols-3">
        <h4 class="text-sm font-semibold sm:col-span-3">{{ warehouse.code }} · {{ warehouse.name }}</h4>
        <label v-for="kind in kinds" :key="kind" class="min-w-0 text-sm">
          {{ t(`stock.analytics.kinds.${kind}`) }}
          <select v-model="mapping[warehouse.id][kind]" :disabled="!editable || busy"
            class="block h-9 w-full rounded border border-neutral-300 bg-surface px-2">
            <option :value="null">{{ t('stock.analytics.default_account') }}</option>
            <option v-for="account in snapshot.accounts[kind] ?? []" :key="account.code" :value="account.code">
              {{ account.code }} · {{ account.name }}
            </option>
          </select>
        </label>
      </div>
      <div v-if="transfer" class="space-y-2 rounded border border-neutral-200 p-3 text-sm" data-test="stock-analytics-transfer-preview">
        <template v-if="transfer.status === 'ready'">
          <h4 class="font-semibold">{{ t('stock.analytics.transfer.title') }}</h4>
          <ul class="space-y-1">
            <li v-for="line in transfer.lines" :key="`${line.debit_account}:${line.credit_account}`" class="tabular-nums">
              {{ t('stock.analytics.account_pair', { debit: line.debit_account, credit: line.credit_account }) }} · {{ formatMoney(line.amount) }}
            </li>
          </ul>
        </template>
        <p v-else>{{ t(`stock.analytics.transfer.${transfer.status}`) }}</p>
      </div>
      <ActionBar v-if="editable" :actions="actions" />
    </template>
    <p v-else-if="snapshot" class="text-sm text-neutral-600">{{ t('stock.analytics.unavailable') }}</p>
  </section>
</template>
