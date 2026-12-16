<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { useI18n } from 'vue-i18n'
import Modal from '@/components/ui/Modal.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { bankApi, type AdvanceFromPaymentRow } from '@/api/bank'
import { apiErrorMessage } from '@/api/errors'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'
import { useSupplierStore } from '@/stores/supplier'
import {
  ADVANCES_EXECUTE_CHUNK, chunkRows, countByTab, filterByTab, mergeRows, rowState, summarizeRows,
  type AdvanceRowState, type AdvanceTab,
} from './advancesFromPayments'

/**
 * Vystavení záloh z příchozích plateb výpisu: náhled po platbách (odběratel podle čísla
 * zákazníka, co vznikne, nebo důvod přeskočení) → po potvrzení každá platba ve vlastní
 * transakci, po dávkách s ukazatelem průběhu. Výsledek zůstává v tabulce po platbách.
 */
const props = defineProps<{ statementId: number }>()
const emit = defineEmits<{ (e: 'close'): void; (e: 'done', created: number): void }>()

const { t, te } = useI18n()
const toast = useToast()
const supplier = useSupplierStore()
const supplierId = supplier.currentSupplierId

const phase = ref<'loading' | 'review' | 'applying' | 'done'>('loading')
const rows = ref<AdvanceFromPaymentRow[]>([])
const outgoing = ref(0)
const chunkSize = ref(ADVANCES_EXECUTE_CHUNK)
const error = ref('')
const progress = ref({ done: 0, total: 0 })
const tab = ref<AdvanceTab>('ready')

const finished = computed(() => phase.value === 'done')
const summary = computed(() => summarizeRows(rows.value, outgoing.value))
const counts = computed(() => countByTab(rows.value, finished.value))
const visibleRows = computed(() => filterByTab(rows.value, tab.value, finished.value))
const readyCount = computed(() => rows.value.filter(r => r.ready && !r.created).length)
const tabs = computed<AdvanceTab[]>(() => (finished.value ? ['created', 'skipped', 'all'] : ['ready', 'skipped', 'all']))

const STATE_BADGE: Record<AdvanceRowState, string> = {
  created: 'bg-success-50 text-success-700',
  ready: 'bg-primary-50 text-primary-700',
  skipped: 'bg-neutral-100 text-neutral-600',
}

function active() {
  return supplier.currentSupplierId === supplierId
}

function reasonText(row: AdvanceFromPaymentRow): string {
  if (!row.reason) return ''
  const key = `bank.advances_from_payments.reason.${row.reason}`
  return te(key) ? t(key, { detail: row.detail ?? '' }) : (row.detail ?? row.reason)
}

async function load() {
  phase.value = 'loading'
  error.value = ''
  try {
    const data = await bankApi.advancesFromPaymentsPreview(props.statementId)
    if (!active()) return
    rows.value = data.rows
    outgoing.value = data.summary.outgoing
    chunkSize.value = data.execute_limit > 0 ? data.execute_limit : ADVANCES_EXECUTE_CHUNK
    tab.value = data.summary.ready > 0 ? 'ready' : 'all'
  } catch (e: unknown) {
    if (active()) error.value = apiErrorMessage(e)
  }
  phase.value = 'review'
}

async function apply() {
  const ready = rows.value.filter(r => r.ready && !r.created && r.client_id !== null)
  if (ready.length === 0 || !active()) return
  phase.value = 'applying'
  error.value = ''
  progress.value = { done: 0, total: ready.length }
  for (const chunk of chunkRows(ready, chunkSize.value)) {
    try {
      const result = await bankApi.advancesFromPaymentsExecute(
        props.statementId,
        chunk.map(r => ({ transaction_id: r.transaction_id, client_id: r.client_id as number })),
      )
      if (!active()) return
      rows.value = mergeRows(rows.value, result.rows)
    } catch (e: unknown) {
      // Zpracované dávky zůstávají, zbytek jde zopakovat novým náhledem.
      error.value = apiErrorMessage(e)
      break
    }
    progress.value = { done: progress.value.done + chunk.length, total: ready.length }
  }
  phase.value = 'done'
  const created = rows.value.filter(r => r.created).length
  const msg = t('bank.advances_from_payments.result', { created, skipped: rows.value.length - created })
  if (error.value || created < ready.length) toast.warning(msg)
  else toast.success(msg)
  tab.value = created > 0 ? 'created' : 'skipped'
  if (created > 0) emit('done', created)
}

onMounted(load)
</script>

<template>
  <Modal :title="t('bank.advances_from_payments.title')" width-class="max-w-5xl" @close="phase !== 'applying' && emit('close')">
    <p class="text-sm text-neutral-600 mb-4">{{ t('bank.advances_from_payments.intro') }}</p>

    <div v-if="phase === 'loading' || phase === 'applying'" role="status" class="text-sm text-neutral-500 mb-3" data-test="advances-progress">
      {{ phase === 'applying' ? t('bank.advances_from_payments.progress', progress) : t('common.loading') }}
    </div>
    <p v-if="error" role="alert" class="text-sm text-danger-600 mb-3">{{ error }}</p>

    <template v-if="phase !== 'loading'">
      <p v-if="!rows.length && !error" class="text-sm text-neutral-600" data-test="advances-empty">{{ t('bank.advances_from_payments.empty') }}</p>
      <template v-else-if="rows.length">
        <p class="text-sm text-neutral-700 mb-1" data-test="advances-summary">
          {{ finished
            ? t('bank.advances_from_payments.result', { created: summary.created ?? 0, skipped: summary.incoming - (summary.created ?? 0) })
            : t('bank.advances_from_payments.summary', {
              incoming: summary.incoming, ready: summary.ready, skipped: summary.skipped,
              amount: formatMoney(summary.ready_amount, 'CZK'), taxDocs: summary.tax_documents,
            }) }}
        </p>
        <p v-if="outgoing > 0" class="text-xs text-neutral-500 mb-3">{{ t('bank.advances_from_payments.outgoing', { n: outgoing }) }}</p>

        <div role="tablist" class="mb-3 flex gap-1 overflow-x-auto border-b border-neutral-200" :aria-label="t('bank.advances_from_payments.tabs.label')">
          <button v-for="key in tabs" :key="key" type="button" role="tab" :aria-selected="tab === key"
            :data-active="tab === key || undefined" :data-testid="`advances-tab-${key}`"
            class="inline-flex cursor-pointer items-center gap-1.5 whitespace-nowrap border-b-2 px-4 py-2 text-sm transition"
            :class="tab === key ? 'border-primary-600 font-medium text-primary-700' : 'border-transparent text-neutral-600 hover:text-neutral-900'"
            @click="tab = key">
            {{ t(`bank.advances_from_payments.tabs.${key}`) }}
            <span class="inline-flex items-center rounded-full bg-neutral-100 px-1.5 text-xs text-neutral-600">{{ counts[key] }}</span>
          </button>
        </div>

        <div class="border border-neutral-200 rounded-lg overflow-x-auto max-h-[55vh] overflow-y-auto">
          <table class="w-full text-sm" data-test="advances-table">
            <thead class="bg-neutral-50 text-xs uppercase tracking-wide text-neutral-500 max-md:hidden sticky top-0">
              <tr>
                <th class="px-3 py-2 text-left font-semibold">{{ t('bank.advances_from_payments.col_payment') }}</th>
                <th class="px-3 py-2 text-left font-semibold">{{ t('bank.advances_from_payments.col_customer') }}</th>
                <th class="px-3 py-2 text-left font-semibold">{{ t('bank.advances_from_payments.col_documents') }}</th>
                <th class="px-3 py-2 text-left font-semibold">{{ t('bank.advances_from_payments.col_state') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100">
              <tr v-for="row in visibleRows" :key="row.transaction_id" :data-test="`advances-row-${row.transaction_id}`"
                class="max-md:flex max-md:flex-col max-md:gap-1 max-md:py-2 align-top">
                <td class="px-3 md:py-2 whitespace-nowrap">
                  <div class="font-medium tabular-nums">{{ formatMoney(row.amount, row.currency) }}</div>
                  <div class="text-xs text-neutral-500">
                    {{ formatDate(row.posted_at) }}<template v-if="row.variable_symbol"> · {{ t('bank.advances_from_payments.vs', { vs: row.variable_symbol }) }}</template>
                  </div>
                  <div v-if="row.counterparty_name" class="text-xs text-neutral-500 truncate max-w-56">{{ row.counterparty_name }}</div>
                </td>
                <td class="px-3 md:py-2">
                  <RouterLink v-if="row.client_id" :to="`/clients/${row.client_id}`" class="hover:underline">{{ row.client_name }}</RouterLink>
                  <div v-for="c in row.candidates" :key="c.client_id" class="text-xs">
                    <RouterLink :to="`/clients/${c.client_id}`" class="text-warning-700 underline">{{ c.client_name }}</RouterLink>
                  </div>
                  <span v-if="!row.client_id && !row.candidates.length" class="text-xs text-neutral-500">—</span>
                </td>
                <td class="px-3 md:py-2">
                  <template v-if="row.created">
                    <RouterLink v-if="row.proforma_id" :to="`/invoices/${row.proforma_id}`" class="block font-mono text-xs hover:underline">
                      {{ row.proforma_varsymbol || `#${row.proforma_id}` }}
                    </RouterLink>
                    <RouterLink v-if="row.tax_document_id" :to="`/invoices/${row.tax_document_id}`" class="block font-mono text-xs hover:underline">
                      {{ row.tax_document_varsymbol || `#${row.tax_document_id}` }}
                    </RouterLink>
                  </template>
                  <template v-else-if="row.item">
                    <div class="text-xs">{{ t('bank.advances_from_payments.creates_proforma', { description: row.item.description, rate: row.item.vat_rate }) }}</div>
                    <div class="text-xs" :class="row.tax_document ? 'text-primary-700' : 'text-neutral-500'">
                      {{ row.tax_document ? t('bank.advances_from_payments.creates_tax_document') : t('bank.advances_from_payments.no_tax_document') }}
                    </div>
                  </template>
                  <RouterLink v-else-if="row.existing_proforma" :to="`/invoices/${row.existing_proforma.id}`" class="font-mono text-xs underline">
                    {{ row.existing_proforma.varsymbol || `#${row.existing_proforma.id}` }}
                  </RouterLink>
                  <span v-else class="text-xs text-neutral-500">—</span>
                </td>
                <td class="px-3 md:py-2">
                  <span class="text-xs px-2 py-0.5 rounded font-medium whitespace-nowrap" :class="STATE_BADGE[rowState(row, finished)]">
                    {{ t(`bank.advances_from_payments.state.${rowState(row, finished)}`) }}
                  </span>
                  <div v-if="row.reason && !row.created" class="text-xs text-neutral-600 mt-0.5" data-test="advances-reason">{{ reasonText(row) }}</div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </template>
    </template>

    <template #footer>
      <div class="flex flex-wrap items-center justify-end gap-2">
        <button type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" :disabled="phase === 'applying'" @click="emit('close')">
          {{ t('bank.advances_from_payments.close') }}
        </button>
        <button v-if="phase === 'review' || phase === 'applying'" type="button" :class="btnFilled('primary')" class="whitespace-nowrap"
          :disabled="readyCount === 0 || phase === 'applying'" data-test="advances-confirm" @click="apply">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.doc" /></svg>
          {{ phase === 'applying' ? '…' : t('bank.advances_from_payments.confirm', { n: readyCount }) }}
        </button>
      </div>
    </template>
  </Modal>
</template>
