<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { useI18n } from 'vue-i18n'
import Modal from '@/components/ui/Modal.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { invoicesApi, type AdvanceVsBulkResult, type AdvanceVsPreviewRow } from '@/api/invoices'
import { apiErrorMessage } from '@/api/errors'
import { formatMoney, formatNumber } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'
import { chunkIds, mergeRows, summarizeRows } from './advanceVsBulk'

/**
 * Hromadné odečtení záloh podle VS u vybraných faktur: náhled (co se u které faktury
 * odečte a jak vyúčtování skončí) → po potvrzení každá faktura ve vlastní transakci,
 * výsledek po fakturách. Faktury s důvodem přeskočení zůstanou beze změny. Výběr se posílá
 * po dávkách ({@see chunkIds}), postupně s ukazatelem průběhu.
 */
const props = defineProps<{ invoiceIds: number[] }>()
const emit = defineEmits<{ (e: 'close'): void; (e: 'applied', ids: number[]): void }>()

const { t } = useI18n()
const toast = useToast()
const auth = useAuthStore()

const phase = ref<'loading' | 'review' | 'applying' | 'done'>('loading')
const result = ref<AdvanceVsBulkResult | null>(null)
const error = ref('')
const progress = ref({ done: 0, total: 0 })

const rows = computed<AdvanceVsPreviewRow[]>(() => result.value?.invoices ?? [])
const readyCount = computed(() => result.value?.summary.ready ?? 0)
const refundBlocked = computed(() => rows.value.some(r => r.reason === 'refund_not_allowed'))
const canEditRefundSetting = computed(() => auth.canWrite('settings.company.write'))
const REFUND_SETTING_ROUTE = { name: 'admin-settings', query: { tab: 'documents' } } as const
/** Souhrn v měně dokladů; faktury v různých měnách se sčítají jen jako číslo. */
const summaryCurrency = computed(() => {
  const codes = new Set(rows.value.filter(r => r.ready).map(r => r.currency ?? 'CZK'))
  return codes.size === 1 ? [...codes][0] : ''
})

function setRows(list: AdvanceVsPreviewRow[]) {
  result.value = { invoices: list, summary: summarizeRows(list) }
}

async function preview() {
  phase.value = 'loading'
  error.value = ''
  const chunks = chunkIds(props.invoiceIds)
  progress.value = { done: 0, total: props.invoiceIds.length }
  const collected: AdvanceVsPreviewRow[] = []
  try {
    for (const ids of chunks) {
      collected.push(...(await invoicesApi.advanceDrawdownByVsPreview(ids)).invoices)
      progress.value = { done: collected.length, total: props.invoiceIds.length }
    }
  } catch (e: unknown) {
    error.value = apiErrorMessage(e)
  }
  setRows(collected)
  phase.value = 'review'
}

async function apply() {
  if (readyCount.value === 0) return
  phase.value = 'applying'
  error.value = ''
  // Server faktury před zápisem znovu prověří; posílají se jen připravené, po dávkách.
  const readyIds = rows.value.filter(r => r.ready).map(r => r.invoice_id)
  progress.value = { done: 0, total: readyIds.length }
  let current = rows.value
  for (const ids of chunkIds(readyIds)) {
    try {
      current = mergeRows(current, (await invoicesApi.advanceDrawdownByVsApply(ids)).invoices)
      setRows(current)
    } catch (e: unknown) {
      // Zpracované dávky zůstávají, zbytek výběru jde zopakovat.
      error.value = apiErrorMessage(e)
      break
    }
    progress.value = { done: progress.value.done + ids.length, total: readyIds.length }
  }
  phase.value = 'done'
  const applied = rows.value.filter(r => r.applied).map(r => r.invoice_id)
  const skipped = rows.value.length - applied.length
  const msg = t('invoice.advance_vs_bulk.done', { ok: applied.length, skipped })
  if (skipped > 0 || error.value) toast.warning(msg)
  else toast.success(msg)
  if (applied.length > 0) emit('applied', applied)
}

function rowState(row: AdvanceVsPreviewRow): 'applied' | 'ready' | 'skipped' {
  if (row.applied) return 'applied'
  return row.ready && phase.value !== 'done' ? 'ready' : 'skipped'
}

const STATE_BADGE: Record<'applied' | 'ready' | 'skipped', string> = {
  applied: 'bg-success-50 text-success-700',
  ready: 'bg-primary-50 text-primary-700',
  skipped: 'bg-neutral-100 text-neutral-600',
}

onMounted(preview)
</script>

<template>
  <Modal :title="t('invoice.advance_vs_bulk.title')" width-class="max-w-5xl" @close="emit('close')">
    <p class="text-sm text-neutral-600 mb-4">{{ t('invoice.advance_vs_bulk.intro') }}</p>

    <div v-if="phase === 'loading' || phase === 'applying'" class="text-sm text-neutral-500 mb-3" data-test="advance-vs-bulk-progress">
      {{ progress.total > 0 ? t('invoice.advance_vs_bulk.progress', progress) : t('common.loading') }}
    </div>
    <template v-if="phase !== 'loading'">
      <div v-if="refundBlocked" class="rounded-md border border-warning-500/40 bg-warning-50 p-3 text-sm text-warning-700 mb-3" data-test="advance-vs-bulk-refund">
        <p>{{ t('invoice.advance_vs_bulk.refund_hint') }}</p>
        <RouterLink v-if="canEditRefundSetting" :to="REFUND_SETTING_ROUTE" class="underline font-medium">{{ t('invoice.advance_drawdown.refund_setting_link') }}</RouterLink>
        <p v-else class="text-xs">{{ t('invoice.advance_drawdown.refund_ask_admin') }}</p>
      </div>
      <p v-if="result" class="text-sm text-neutral-700 mb-3" data-test="advance-vs-bulk-summary">
        {{ t('invoice.advance_vs_bulk.summary', {
          ready: result.summary.ready, skipped: result.summary.skipped, advances: result.summary.advances,
          amount: summaryCurrency ? formatMoney(result.summary.advances_gross, summaryCurrency) : formatNumber(result.summary.advances_gross), overpayments: result.summary.overpayments,
        }) }}
      </p>
      <p v-if="error" class="text-sm text-danger-600 mb-3">{{ error }}</p>
      <div v-if="rows.length" class="border border-neutral-200 rounded-lg overflow-x-auto">
        <table class="w-full text-sm" data-test="advance-vs-bulk-table">
          <thead class="bg-neutral-50 text-xs uppercase tracking-wide text-neutral-500 max-md:hidden">
            <tr>
              <th class="px-3 py-2 text-left font-semibold">{{ t('invoice.advance_vs_bulk.col_invoice') }}</th>
              <th class="px-3 py-2 text-left font-semibold">{{ t('invoice.advance_vs_bulk.col_advances') }}</th>
              <th class="px-3 py-2 text-right font-semibold">{{ t('invoice.advance_vs_bulk.col_before') }}</th>
              <th class="px-3 py-2 text-right font-semibold">{{ t('invoice.advance_vs_bulk.col_after') }}</th>
              <th class="px-3 py-2 text-left font-semibold">{{ t('invoice.advance_vs_bulk.col_state') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <tr v-for="row in rows" :key="row.invoice_id" :data-test="`advance-vs-bulk-row-${row.invoice_id}`"
              class="max-md:flex max-md:flex-col max-md:gap-1 max-md:py-2 align-top">
              <td class="px-3 md:py-2">
                <RouterLink :to="`/invoices/${row.invoice_id}`" class="font-mono font-medium hover:underline">
                  {{ row.varsymbol || `#${row.invoice_id}` }}
                </RouterLink>
                <div class="text-xs text-neutral-500">
                  {{ row.client_name }}<template v-if="row.variable_symbol"> · VS {{ row.variable_symbol }}</template>
                </div>
              </td>
              <td class="px-3 md:py-2">
                <template v-if="row.advances.length">
                  <div v-for="a in row.advances" :key="a.id" class="text-xs">
                    <RouterLink :to="`/invoices/${a.id}`" class="font-mono hover:underline">{{ a.varsymbol || `#${a.id}` }}</RouterLink>
                    · {{ formatMoney(a.available, row.currency ?? 'CZK') }}
                  </div>
                  <div v-if="row.replace_header_advance" class="text-xs text-primary-700">{{ t('invoice.advance_vs_bulk.replaces_header') }}</div>
                </template>
                <span v-else class="text-xs text-neutral-500">—</span>
              </td>
              <td class="px-3 md:py-2 md:text-right whitespace-nowrap">{{ formatMoney(row.amount_to_pay, row.currency ?? 'CZK') }}</td>
              <td class="px-3 md:py-2 md:text-right whitespace-nowrap">
                <template v-if="row.advances.length">
                  <span v-if="row.overpayment > 0" class="text-primary-700 font-medium">
                    {{ t('invoice.advance_vs_bulk.refund', { amount: formatMoney(row.overpayment, row.currency ?? 'CZK') }) }}
                  </span>
                  <span v-else>{{ formatMoney(row.amount_to_pay_after, row.currency ?? 'CZK') }}</span>
                </template>
              </td>
              <td class="px-3 md:py-2">
                <span class="text-xs px-2 py-0.5 rounded font-medium whitespace-nowrap" :class="STATE_BADGE[rowState(row)]">
                  {{ t(`invoice.advance_vs_bulk.state.${rowState(row)}`) }}
                </span>
                <div v-if="row.message && !row.applied" class="text-xs text-neutral-600 mt-0.5">
                  {{ row.message }}
                  <RouterLink v-if="row.reason !== 'not_found'" :to="`/invoices/${row.invoice_id}`" class="underline">
                    {{ t('invoice.advance_vs_bulk.open_invoice') }}
                  </RouterLink>
                </div>
                <div v-for="oc in row.other_clients" :key="oc.client_id" class="text-xs text-warning-700 mt-0.5">
                  {{ t('invoice.advance_vs_bulk.other_client', { n: oc.advances }) }}
                  <RouterLink :to="`/clients/${oc.client_id}`" class="underline">{{ oc.client_name }}</RouterLink>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>

    <template #footer>
      <div class="flex flex-wrap items-center justify-end gap-2">
        <button type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" @click="emit('close')">
          {{ t('invoice.advance_drawdown.close') }}
        </button>
        <button v-if="phase === 'review' || phase === 'applying'" type="button" :class="btnFilled('primary')" class="whitespace-nowrap"
          :disabled="readyCount === 0 || phase === 'applying'" data-test="advance-vs-bulk-confirm" @click="apply">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.coin" /></svg>
          {{ phase === 'applying' ? '…' : t('invoice.advance_vs_bulk.confirm', { n: readyCount }) }}
        </button>
      </div>
    </template>
  </Modal>
</template>
