<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import {
  closingApi,
  type FxDecisionDocumentRef,
  type FxSettlementDecisionKind,
  type FxUnprovenCategory,
  type FxUnprovenDocument,
} from '@/api/closing'
import { apiErrorMessage } from '@/api/errors'
import { formatMoney, formatDate } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'
import { ICONS, btnFilled, btnOutline, btnFilledSm } from '@/components/ui/buttonStyles'
import Modal from '@/components/ui/Modal.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'

const props = defineProps<{ documents: FxUnprovenDocument[]; periodId: number; canDecide: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const toast = useToast()

const PER_PAGE = 25
const CATEGORY_ORDER: FxUnprovenCategory[] = ['currency_mismatch', 'overpaid', 'amount_conflict', 'payment_conflict', 'payment_reversed', 'advance', 'manual', 'decision_unproven', 'missing', 'other']

const category = ref<FxUnprovenCategory | ''>('')
const page = ref(1)
const selected = ref<Set<string>>(new Set())

const counts = computed(() => {
  const out: Partial<Record<FxUnprovenCategory, number>> = {}
  for (const d of props.documents) out[d.category] = (out[d.category] ?? 0) + 1
  return out
})
const tabs = computed(() => [
  { value: '' as const, count: props.documents.length },
  ...CATEGORY_ORDER.filter(c => counts.value[c]).map(c => ({ value: c, count: counts.value[c] ?? 0 })),
])
const filtered = computed(() => category.value === '' ? props.documents : props.documents.filter(d => d.category === category.value))
const pageRows = computed(() => filtered.value.slice((page.value - 1) * PER_PAGE, page.value * PER_PAGE))
const ledgerCount = computed(() => filtered.value.filter(d => d.remedies.includes('ledger')).length)
const excludeCount = computed(() => filtered.value.filter(d => d.remedies.includes('exclude')).length)

watch(() => props.documents, () => {
  selected.value = new Set()
  if (category.value && !counts.value[category.value]) category.value = ''
  page.value = 1
})
watch(category, () => { page.value = 1 })

function key(d: FxUnprovenDocument): string {
  return `${d.doc_type}:${d.doc_id}:${d.account_id}:${d.currency_code}`
}
function decidable(d: FxUnprovenDocument): boolean {
  return d.remedies.includes('ledger') || d.remedies.includes('exclude')
}
function toggle(d: FxUnprovenDocument, on: boolean) {
  const next = new Set(selected.value)
  on ? next.add(key(d)) : next.delete(key(d))
  selected.value = next
}
const selectedRows = computed(() => props.documents.filter(d => selected.value.has(key(d))))
const selectedLedger = computed(() => selectedRows.value.filter(d => d.remedies.includes('ledger')))
const selectedExclude = computed(() => selectedRows.value.filter(d => d.remedies.includes('exclude')))
const pageAllSelected = computed(() => pageRows.value.filter(decidable).length > 0 && pageRows.value.filter(decidable).every(d => selected.value.has(key(d))))
function togglePage(on: boolean) {
  const next = new Set(selected.value)
  for (const d of pageRows.value.filter(decidable)) on ? next.add(key(d)) : next.delete(key(d))
  selected.value = next
}
function selectAllFor(remedy: FxSettlementDecisionKind) {
  selected.value = new Set(filtered.value.filter(d => d.remedies.includes(remedy)).map(key))
}

function docLink(d: FxUnprovenDocument): RouteLocationRaw {
  return { name: d.doc_type === 'invoice' ? 'invoice-detail' : 'purchase-invoice-detail', params: { id: d.doc_id } }
}
function paymentLink(p: FxUnprovenDocument['payments'][number]): RouteLocationRaw | null {
  if (!p.bank_transaction_id || !p.bank_statement_id) return null
  return { name: 'bank-detail', params: { id: p.bank_statement_id }, query: { tx: String(p.bank_transaction_id), detail: '1' } }
}
function paymentAmount(d: FxUnprovenDocument, p: FxUnprovenDocument['payments'][number]): string {
  const amount = formatMoney(p.amount, p.currency || d.document_currency || d.currency_code)
  return p.bank_amount !== null && p.bank_currency && p.bank_currency !== p.currency
    ? `${amount} (${t('accounting.closing.fx.unproven.bank_movement')} ${formatMoney(p.bank_amount, p.bank_currency)})`
    : amount
}
function effectClass(value: string | null): string {
  const n = Number(value ?? 0)
  return n > 0 ? 'text-success-600' : n < 0 ? 'text-danger-500' : 'text-neutral-500'
}

// ── Rozhodnutí účetní (dávka s náhledem a odůvodněním) ───────────────────────
const dialog = ref<{ decision: FxSettlementDecisionKind; rows: FxUnprovenDocument[] } | null>(null)
const reason = ref('')
const saving = ref(false)
const dialogError = ref<string | null>(null)
const failed = ref<{ doc_type: string; doc_id: number; reason: string }[]>([])
const dialogTotals = computed(() => {
  if (!dialog.value || dialog.value.decision !== 'ledger') return null
  let gain = 0
  let loss = 0
  for (const d of dialog.value.rows) {
    const effect = d.ledger && d.ledger.complete ? Number(d.ledger.effect ?? 0) : 0
    if (effect > 0) gain += effect
    else loss += effect
  }
  return { gain, loss }
})

function openDecision(decision: FxSettlementDecisionKind, rows: FxUnprovenDocument[]) {
  const eligible = rows.filter(d => d.remedies.includes(decision))
  if (!eligible.length) return
  dialog.value = { decision, rows: eligible }
  reason.value = ''
  dialogError.value = null
  failed.value = []
}

async function confirmDecision() {
  if (!dialog.value || !reason.value.trim()) return
  saving.value = true
  dialogError.value = null
  failed.value = []
  try {
    const documents: FxDecisionDocumentRef[] = dialog.value.rows.map(d => ({ doc_type: d.doc_type, doc_id: d.doc_id, account_id: d.account_id, currency_code: d.currency_code }))
    const result = await closingApi.fxDecide(props.periodId, dialog.value.decision, reason.value.trim(), documents)
    toast.success(t('accounting.closing.fx.unproven.decided', { count: result.created }, result.created))
    dialog.value = null
    selected.value = new Set()
    emit('changed')
  } catch (e: any) {
    dialogError.value = apiErrorMessage(e)
    failed.value = e?.response?.data?.error?.details?.documents ?? []
  } finally {
    saving.value = false
  }
}

async function revoke(d: FxUnprovenDocument) {
  if (!d.decision || !confirm(t('accounting.closing.fx.decisions.revoke_confirm'))) return
  try {
    await closingApi.fxRevokeDecision(props.periodId, d.decision.id)
    toast.success(t('accounting.closing.fx.decisions.revoked'))
    emit('changed')
  } catch (e: any) {
    toast.error(apiErrorMessage(e))
  }
}
</script>

<template>
  <section class="space-y-3" data-testid="fx-unproven">
    <div class="rounded-lg border border-warning-200 bg-warning-50 dark:bg-warning-500/[0.06] px-3 py-2 text-sm text-warning-800 dark:text-warning-200 space-y-1">
      <p class="font-medium">{{ t('accounting.closing.fx.unproven.title', { count: documents.length }, documents.length) }}</p>
      <p>{{ t('accounting.closing.fx.unproven.intro') }}</p>
    </div>

    <div role="tablist" class="flex gap-1 overflow-x-auto border-b border-neutral-200" :aria-label="t('accounting.closing.fx.unproven.tabs_label')">
      <button v-for="tab in tabs" :key="tab.value || 'all'" type="button" role="tab" :aria-selected="category === tab.value"
        :data-testid="`fx-unproven-tab-${tab.value || 'all'}`"
        class="inline-flex cursor-pointer items-center gap-1.5 whitespace-nowrap border-b-2 px-4 py-2 text-sm transition"
        :class="category === tab.value ? 'border-primary-600 font-medium text-primary-700' : 'border-transparent text-neutral-600 hover:text-neutral-900'"
        @click="category = tab.value">
        {{ tab.value ? t(`accounting.closing.fx.unproven.category.${tab.value}`) : t('accounting.closing.fx.unproven.all') }}
        <span class="inline-flex items-center rounded-full bg-neutral-100 px-1.5 text-xs text-neutral-600">{{ tab.count }}</span>
      </button>
    </div>

    <p v-if="category" class="text-sm text-neutral-600" data-testid="fx-unproven-help">{{ t(`accounting.closing.fx.unproven.help.${category}`) }}</p>

    <div v-if="canDecide && (ledgerCount || excludeCount)" class="flex flex-wrap items-center gap-2" data-testid="fx-unproven-bulk">
      <button v-if="ledgerCount" type="button" class="whitespace-nowrap inline-flex items-center gap-1.5" :class="btnOutline('neutral')" data-testid="fx-select-ledger" @click="selectAllFor('ledger')">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
        {{ t('accounting.closing.fx.unproven.select_ledger', { count: ledgerCount }) }}
      </button>
      <button v-if="excludeCount" type="button" class="whitespace-nowrap inline-flex items-center gap-1.5" :class="btnOutline('neutral')" data-testid="fx-select-exclude" @click="selectAllFor('exclude')">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
        {{ t('accounting.closing.fx.unproven.select_exclude', { count: excludeCount }) }}
      </button>
      <template v-if="selectedRows.length">
        <span class="text-sm text-neutral-600" data-testid="fx-selected-count">{{ t('accounting.closing.fx.unproven.selected', { count: selectedRows.length }) }}</span>
        <button v-if="selectedLedger.length" type="button" class="whitespace-nowrap inline-flex items-center gap-1.5" :class="btnFilled('primary')" data-testid="fx-decide-ledger" @click="openDecision('ledger', selectedRows)">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.book" /></svg>
          {{ t('accounting.closing.fx.unproven.decide_ledger', { count: selectedLedger.length }) }}
        </button>
        <button v-if="selectedExclude.length" type="button" class="whitespace-nowrap inline-flex items-center gap-1.5" :class="btnOutline('warning')" data-testid="fx-decide-exclude" @click="openDecision('exclude', selectedRows)">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.eyeOff" /></svg>
          {{ t('accounting.closing.fx.unproven.decide_exclude', { count: selectedExclude.length }) }}
        </button>
        <button type="button" class="whitespace-nowrap inline-flex items-center gap-1.5" :class="btnOutline('neutral')" @click="selected = new Set()">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
          {{ t('accounting.closing.fx.unproven.clear_selection') }}
        </button>
      </template>
    </div>

    <div class="hidden md:block bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-x-auto">
      <table class="w-full text-sm">
        <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
          <tr>
            <th v-if="canDecide" class="px-3 py-2 w-8">
              <input type="checkbox" :checked="pageAllSelected" :aria-label="t('accounting.closing.fx.unproven.select_page')" @change="togglePage(($event.target as HTMLInputElement).checked)" />
            </th>
            <th class="px-3 py-2 text-left font-medium">{{ t('accounting.closing.fx.col_document') }}</th>
            <th class="px-3 py-2 text-left font-medium">{{ t('accounting.closing.fx.unproven.col_finding') }}</th>
            <th class="px-3 py-2 text-right font-medium w-48">{{ t('accounting.closing.fx.unproven.col_ledger') }}</th>
            <th class="px-3 py-2 text-left font-medium">{{ t('accounting.closing.fx.unproven.col_remedy') }}</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-neutral-100">
          <tr v-for="d in pageRows" :key="key(d)" class="align-top" data-testid="fx-unproven-row" :data-doc="d.doc_no">
            <td v-if="canDecide" class="px-3 py-2">
              <input v-if="decidable(d)" type="checkbox" :checked="selected.has(key(d))" :aria-label="d.doc_no" @change="toggle(d, ($event.target as HTMLInputElement).checked)" />
            </td>
            <td class="px-3 py-2">
              <RouterLink :to="docLink(d)" class="font-medium text-primary-700 hover:underline">
                {{ t(`accounting.closing.fx.doc_type.${d.doc_type}`) }} {{ d.doc_no || `#${d.doc_id}` }}
              </RouterLink>
              <div class="text-xs text-neutral-500">{{ d.partner_name }}<template v-if="d.doc_date"> · {{ formatDate(d.doc_date) }}</template></div>
              <div class="text-xs text-neutral-500">{{ t('accounting.closing.fx.account') }} {{ d.account_code }} · {{ formatMoney(d.line_foreign, d.currency_code) }}</div>
            </td>
            <td class="px-3 py-2 max-w-xl">
              <span class="text-xs px-2 py-0.5 rounded font-medium whitespace-nowrap bg-warning-100 text-warning-800">{{ t(`accounting.closing.fx.unproven.category.${d.category}`) }}</span>
              <p class="mt-1 text-xs text-neutral-700">{{ d.reason }}</p>
              <p v-if="d.category === 'currency_mismatch'" class="text-xs text-neutral-600" data-testid="fx-currency-numbers">
                {{ t('accounting.closing.fx.unproven.currency_numbers', { header: d.document_currency, total: formatMoney(d.document_total, d.document_currency ?? 'CZK'), line: formatMoney(d.line_foreign, d.currency_code) }) }}
              </p>
              <p v-else-if="d.nominal !== null && d.settled !== null" class="text-xs text-neutral-600" data-testid="fx-amount-numbers">
                {{ t('accounting.closing.fx.unproven.amount_numbers', {
                  nominal: formatMoney(d.nominal, d.document_currency ?? d.currency_code),
                  settled: formatMoney(d.settled, d.document_currency ?? d.currency_code),
                  difference: formatMoney(d.difference, d.document_currency ?? d.currency_code) }) }}
              </p>
              <ul v-if="d.payments.length" class="mt-1 text-xs text-neutral-600 space-y-0.5">
                <li v-for="(p, i) in d.payments.slice(0, 6)" :key="i">
                  <RouterLink v-if="paymentLink(p)" :to="paymentLink(p)!" class="text-primary-700 hover:underline">
                    {{ t(`accounting.closing.fx.unproven.payment.${p.representation}`) }} {{ p.date ? formatDate(p.date) : '' }}
                  </RouterLink>
                  <span v-else>{{ t(`accounting.closing.fx.unproven.payment.${p.representation}`) }} {{ p.date ? formatDate(p.date) : '' }}</span>
                  {{ paymentAmount(d, p) }}
                </li>
                <li v-if="d.payments.length > 6" class="text-neutral-500">{{ t('accounting.closing.fx.unproven.more_payments', { count: d.payments.length - 6 }) }}</li>
              </ul>
              <p v-if="d.decision" class="mt-1 text-xs text-danger-600">{{ t(`accounting.closing.fx.decisions.kind.${d.decision.decision}`) }}: {{ d.decision.reason }}</p>
            </td>
            <td class="px-3 py-2 text-right text-xs whitespace-nowrap">
              <template v-if="d.ledger && d.ledger.complete">
                <div class="font-mono">{{ formatMoney(d.ledger.remaining_foreign, d.currency_code) }}</div>
                <div class="font-mono text-neutral-500">{{ formatMoney(d.ledger.booked_czk) }}</div>
                <div v-if="d.ledger.effect !== null" class="font-mono" :class="effectClass(d.ledger.effect)">{{ t('accounting.closing.fx.unproven.effect') }} {{ formatMoney(d.ledger.effect) }}</div>
              </template>
              <p v-else-if="d.ledger" class="whitespace-normal text-left text-neutral-500 max-w-[12rem] ml-auto">{{ d.ledger.reason }}</p>
            </td>
            <td class="px-3 py-2">
              <div class="flex flex-wrap gap-1.5">
                <RouterLink :to="docLink(d)" class="whitespace-nowrap inline-flex items-center gap-1" :class="btnFilledSm(d.remedies.includes('fix_payments') ? 'warning' : 'neutral')" data-testid="fx-open-document">
                  <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="d.remedies.includes('fix_payments') ? ICONS.edit : ICONS.doc" /></svg>
                  {{ d.remedies.includes('fix_payments') ? t('accounting.closing.fx.unproven.fix_payments') : t('accounting.closing.fx.unproven.open_document') }}
                </RouterLink>
                <template v-if="canDecide">
                  <button v-if="d.remedies.includes('ledger')" type="button" class="whitespace-nowrap inline-flex items-center gap-1" :class="btnFilledSm('primary')" data-testid="fx-row-ledger" @click="openDecision('ledger', [d])">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.book" /></svg>
                    {{ t('accounting.closing.fx.unproven.ledger_one') }}
                  </button>
                  <button v-if="d.remedies.includes('exclude')" type="button" class="whitespace-nowrap inline-flex items-center gap-1" :class="btnFilledSm('warning')" data-testid="fx-row-exclude" @click="openDecision('exclude', [d])">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.eyeOff" /></svg>
                    {{ t('accounting.closing.fx.unproven.exclude_one') }}
                  </button>
                  <button v-if="d.remedies.includes('revoke_decision')" type="button" class="whitespace-nowrap inline-flex items-center gap-1" :class="btnFilledSm('danger')" @click="revoke(d)">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" /></svg>
                    {{ t('accounting.closing.fx.decisions.revoke') }}
                  </button>
                </template>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <div class="md:hidden divide-y divide-neutral-100 bg-surface border border-neutral-200 rounded-lg shadow-sm">
      <div v-for="d in pageRows" :key="`m-${key(d)}`" class="p-3 text-sm space-y-1">
        <div class="flex items-start justify-between gap-2">
          <label class="flex items-start gap-2">
            <input v-if="canDecide && decidable(d)" type="checkbox" class="mt-1" :checked="selected.has(key(d))" @change="toggle(d, ($event.target as HTMLInputElement).checked)" />
            <RouterLink :to="docLink(d)" class="font-medium text-primary-700">{{ t(`accounting.closing.fx.doc_type.${d.doc_type}`) }} {{ d.doc_no || `#${d.doc_id}` }}</RouterLink>
          </label>
          <span class="text-xs px-2 py-0.5 rounded font-medium whitespace-nowrap bg-warning-100 text-warning-800">{{ t(`accounting.closing.fx.unproven.category.${d.category}`) }}</span>
        </div>
        <p class="text-xs text-neutral-600">{{ d.reason }}</p>
        <p v-if="d.nominal !== null && d.settled !== null && d.category !== 'currency_mismatch'" class="text-xs text-neutral-600">
          {{ t('accounting.closing.fx.unproven.amount_numbers', {
            nominal: formatMoney(d.nominal, d.document_currency ?? d.currency_code),
            settled: formatMoney(d.settled, d.document_currency ?? d.currency_code),
            difference: formatMoney(d.difference, d.document_currency ?? d.currency_code) }) }}
        </p>
        <p v-if="d.ledger && d.ledger.complete" class="text-xs">
          {{ t('accounting.closing.fx.unproven.col_ledger') }}: {{ formatMoney(d.ledger.remaining_foreign, d.currency_code) }} / {{ formatMoney(d.ledger.booked_czk) }}
        </p>
        <div class="flex flex-wrap gap-1.5 pt-1">
          <RouterLink :to="docLink(d)" class="whitespace-nowrap" :class="btnFilledSm(d.remedies.includes('fix_payments') ? 'warning' : 'neutral')">
            {{ d.remedies.includes('fix_payments') ? t('accounting.closing.fx.unproven.fix_payments') : t('accounting.closing.fx.unproven.open_document') }}
          </RouterLink>
          <button v-if="canDecide && d.remedies.includes('ledger')" type="button" class="whitespace-nowrap" :class="btnFilledSm('primary')" @click="openDecision('ledger', [d])">{{ t('accounting.closing.fx.unproven.ledger_one') }}</button>
          <button v-if="canDecide && d.remedies.includes('exclude')" type="button" class="whitespace-nowrap" :class="btnFilledSm('warning')" @click="openDecision('exclude', [d])">{{ t('accounting.closing.fx.unproven.exclude_one') }}</button>
          <button v-if="canDecide && d.remedies.includes('revoke_decision')" type="button" class="whitespace-nowrap" :class="btnFilledSm('danger')" @click="revoke(d)">{{ t('accounting.closing.fx.decisions.revoke') }}</button>
        </div>
      </div>
    </div>

    <PaginationBar v-model:page="page" :per-page="PER_PAGE" :total="filtered.length" />

    <Modal v-if="dialog" :title="t(`accounting.closing.fx.unproven.dialog_title_${dialog.decision}`, { count: dialog.rows.length })" width-class="max-w-4xl" @close="dialog = null">
      <div class="space-y-3 text-sm" data-testid="fx-decision-dialog">
        <p class="text-neutral-700">{{ t(`accounting.closing.fx.unproven.dialog_intro_${dialog.decision}`) }}</p>
        <div class="max-h-80 overflow-y-auto border border-neutral-200 rounded">
          <table class="w-full text-xs">
            <thead class="bg-neutral-50 text-neutral-500 uppercase tracking-wide sticky top-0">
              <tr>
                <th class="px-2 py-1.5 text-left font-medium">{{ t('accounting.closing.fx.col_document') }}</th>
                <th class="px-2 py-1.5 text-right font-medium">{{ t('accounting.closing.fx.col_remaining') }}</th>
                <th class="px-2 py-1.5 text-right font-medium">{{ t('accounting.closing.fx.col_ledger_czk') }}</th>
                <th v-if="dialog.decision === 'ledger'" class="px-2 py-1.5 text-right font-medium">{{ t('accounting.closing.fx.unproven.effect') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100">
              <tr v-for="d in dialog.rows" :key="`dlg-${key(d)}`">
                <td class="px-2 py-1.5 font-medium">{{ d.doc_no || `#${d.doc_id}` }} <span class="text-neutral-500 font-normal">{{ d.partner_name }}</span></td>
                <template v-if="dialog.decision === 'ledger' && d.ledger && d.ledger.complete">
                  <td class="px-2 py-1.5 text-right font-mono">{{ formatMoney(d.ledger.remaining_foreign, d.currency_code) }}</td>
                  <td class="px-2 py-1.5 text-right font-mono">{{ formatMoney(d.ledger.booked_czk) }}</td>
                  <td class="px-2 py-1.5 text-right font-mono" :class="effectClass(d.ledger.effect)">{{ formatMoney(d.ledger.effect) }}</td>
                </template>
                <template v-else>
                  <td class="px-2 py-1.5 text-right font-mono text-neutral-400">{{ formatMoney(0, d.currency_code) }}</td>
                  <td class="px-2 py-1.5 text-right font-mono text-neutral-400">{{ formatMoney(0) }}</td>
                </template>
              </tr>
            </tbody>
          </table>
        </div>
        <p v-if="dialogTotals" class="font-medium" data-testid="fx-decision-totals">
          {{ t('accounting.closing.fx.unproven.dialog_totals', { gain: formatMoney(dialogTotals.gain), loss: formatMoney(dialogTotals.loss) }) }}
        </p>
        <label class="block">
          <span class="text-neutral-700 font-medium">{{ t('accounting.closing.fx.unproven.reason_label') }} *</span>
          <textarea v-model="reason" rows="2" maxlength="500" class="mt-1 w-full rounded-md border border-neutral-300 bg-surface px-2 py-1.5 text-sm" data-testid="fx-decision-reason"
            :placeholder="t(`accounting.closing.fx.unproven.reason_placeholder_${dialog.decision}`)" />
        </label>
        <p class="text-neutral-500 text-xs">{{ t('accounting.closing.fx.unproven.dialog_audit') }}</p>
        <div v-if="dialogError" class="rounded border border-danger-200 bg-danger-50 px-3 py-2 text-danger-700">
          <p>{{ dialogError }}</p>
          <ul v-if="failed.length" class="mt-1 list-disc pl-5 text-xs">
            <li v-for="f in failed" :key="`${f.doc_type}:${f.doc_id}`">#{{ f.doc_id }}: {{ f.reason }}</li>
          </ul>
        </div>
      </div>
      <template #footer>
        <div class="flex flex-wrap justify-end gap-2">
          <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" @click="dialog = null">{{ t('common.cancel') }}</button>
          <button type="button" class="whitespace-nowrap inline-flex items-center gap-1.5" :class="btnFilled(dialog.decision === 'ledger' ? 'primary' : 'warning')" data-testid="fx-decision-confirm"
            :disabled="saving || !reason.trim()" @click="confirmDecision">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ saving ? t('common.saving') : t(`accounting.closing.fx.unproven.confirm_${dialog.decision}`, { count: dialog.rows.length }) }}
          </button>
        </div>
      </template>
    </Modal>
  </section>
</template>
