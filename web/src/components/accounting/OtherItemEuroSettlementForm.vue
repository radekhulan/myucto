<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { otherItemsApi } from '@/api/otherItems'
import type { MatchCandidate } from '@/api/bank'
import { formatMoney, formatNumber } from '@/composables/useFormat'
import { ICONS, btnOutlineSm } from '@/components/ui/buttonStyles'
import { paymentComponents } from '@/utils/otherItemPaymentSplit'
import {
  EURO_SETTLEMENT_MAX_ITEMS, evaluateEuroSettlement, seedFromCandidate, settlementRow,
  type EuroSettlementEvaluation, type EuroSettlementRow, type EuroSettlementSeed,
} from '@/utils/otherItemEuroSettlement'

/**
 * Úhrada EUR ostatních položek jedním bankovním pohybem: částka v EUR ke každé položce
 * (u korunového pohybu s kurzem banky), případně doložená jistina, úrok a poplatek.
 * Formulář a odeslání patří rodiči; komponenta hlásí výsledek ověření událostí `change`.
 */
const props = defineProps<{
  txId: number
  txAmount: number
  txCurrency: string
  primary: EuroSettlementSeed
}>()

const emit = defineEmits<{ change: [result: EuroSettlementEvaluation] }>()

const { t } = useI18n()
const rows = ref<EuroSettlementRow[]>([])
const addQuery = ref('')
const addResults = ref<MatchCandidate[]>([])
const addLoading = ref(false)
const addError = ref('')
const addSearched = ref(false)
const addOpen = ref(false)
const euroTx = computed(() => props.txCurrency.toUpperCase() === 'EUR')
const result = computed(() => evaluateEuroSettlement(rows.value, props.txAmount, props.txCurrency))
watch(result, value => emit('change', value), { immediate: true })

watch(() => `${props.txId}:${props.primary.itemId}`, () => {
  rows.value = [settlementRow(props.primary, euroTx.value ? Math.abs(props.txAmount) : null)]
  addQuery.value = ''
  addResults.value = []
  addError.value = ''
  addSearched.value = false
  addOpen.value = false
}, { immediate: true })

let addTimer: ReturnType<typeof setTimeout> | null = null
let addRequest = 0
onBeforeUnmount(() => { addRequest++; if (addTimer) clearTimeout(addTimer) })

const canAddMore = computed(() => rows.value.length < EURO_SETTLEMENT_MAX_ITEMS)

async function searchItems(query: string) {
  const request = ++addRequest
  addLoading.value = true
  addError.value = ''
  try {
    const found = await otherItemsApi.bankCandidates(props.txId, query.trim())
    if (request !== addRequest) return
    const taken = new Set(rows.value.map(row => row.itemId))
    addResults.value = found.filter(c => c.type === 'other_item' && c.currency === 'EUR' && !taken.has(c.id))
    addSearched.value = true
  } catch (error: any) {
    if (request === addRequest) addError.value = error?.response?.data?.error?.message || t('common.error')
  } finally {
    if (request === addRequest) addLoading.value = false
  }
}

watch(addQuery, query => {
  if (!addOpen.value) return
  if (addTimer) clearTimeout(addTimer)
  addTimer = setTimeout(() => void searchItems(query), 250)
})

function openAdd() {
  addOpen.value = true
  void searchItems(addQuery.value)
}

function addItem(candidate: MatchCandidate) {
  if (!canAddMore.value || rows.value.some(row => row.itemId === candidate.id)) return
  const available = result.value.unallocatedEur
  rows.value.push(settlementRow(seedFromCandidate(candidate), available === null ? null : Math.max(0, available)))
  addResults.value = addResults.value.filter(c => c.id !== candidate.id)
}

function removeRow(index: number) {
  if (index > 0) rows.value.splice(index, 1)
}

function rowAmount(row: EuroSettlementRow): number {
  if (!row.split) return typeof row.amount === 'number' ? row.amount : 0
  return paymentComponents.reduce((sum, field) => {
    const value = row.components[field.key]
    return sum + (typeof value === 'number' && Number.isFinite(value) ? value : 0)
  }, 0)
}

const rowErrorText: Record<string, string> = {
  amount_invalid: 'other_items.eur_settlement.amount_invalid',
  amount_over_remaining: 'other_items.eur_settlement.amount_over_remaining',
  components_invalid: 'other_items.eur_settlement.components_invalid',
}
</script>

<template>
  <div class="w-full space-y-3" data-test="eur-settlement">
    <div class="flex flex-wrap gap-x-6 gap-y-1 text-sm">
      <div>
        <div class="font-medium">{{ t(euroTx ? 'other_items.bank_amount_eur' : 'other_items.eur_settlement.bank_amount_czk') }}</div>
        <strong class="tabular-nums">{{ formatMoney(Math.abs(txAmount), euroTx ? 'EUR' : txCurrency) }}</strong>
      </div>
      <div v-if="!euroTx" data-test="eur-settlement-rate">
        <div class="font-medium">{{ t('other_items.eur_settlement.implied_rate') }}</div>
        <strong class="tabular-nums">{{ result.impliedRate !== null ? formatNumber(result.impliedRate, { minimumFractionDigits: 3, maximumFractionDigits: 3 }) : '—' }}</strong>
        <span class="ml-1 text-xs text-neutral-500">{{ t('other_items.eur_settlement.rate_unit') }}</span>
      </div>
      <div v-if="euroTx && rows.length > 1" data-test="eur-settlement-unallocated">
        <div class="font-medium">{{ t('other_items.eur_settlement.unallocated') }}</div>
        <strong class="tabular-nums" :class="result.unallocatedEur ? 'text-warning-700' : 'text-success-700'">{{ formatMoney(result.unallocatedEur ?? 0, 'EUR') }}</strong>
      </div>
    </div>
    <p class="text-xs text-neutral-500">{{ t(euroTx ? 'other_items.eur_payment_hint' : 'other_items.eur_settlement.czk_hint') }}</p>

    <div v-for="(row, index) in rows" :key="row.itemId" class="space-y-2 rounded-md border border-neutral-200 p-3" data-test="eur-settlement-row">
      <div class="flex flex-wrap items-end gap-3">
        <div class="min-w-0 text-sm">
          <div class="font-medium">{{ row.label }}</div>
          <div class="text-xs text-neutral-500">{{ t('other_items.eur_settlement.payable', { amount: formatMoney(row.payable, 'EUR') }) }}</div>
        </div>
        <label v-if="!row.split" class="text-sm font-medium">{{ t('other_items.eur_settlement.amount_eur') }}
          <input v-model.number="row.amount" type="number" step="0.01" min="0.01" required data-test="foreign_amount"
            class="mt-1 block h-9 w-36 rounded-md border border-neutral-300 bg-surface px-2 text-right" />
        </label>
        <div v-else class="text-sm">
          <div class="font-medium">{{ t('other_items.eur_settlement.amount_eur') }}</div>
          <strong class="tabular-nums">{{ formatMoney(rowAmount(row), 'EUR') }}</strong>
        </div>
        <button v-if="index > 0" type="button" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" data-test="eur-settlement-remove" @click="removeRow(index)">
          <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
          {{ t('other_items.eur_settlement.remove') }}
        </button>
      </div>
      <label v-if="row.allowsComponents || row.requiresComponents" class="flex items-center gap-2 text-sm">
        <input v-model="row.split" type="checkbox" :disabled="row.requiresComponents" data-test="manual-eur-split" />
        {{ t('other_items.eur_manual_split') }}
      </label>
      <div v-if="row.split" class="flex flex-wrap gap-3">
        <label v-for="field in paymentComponents" :key="field.key" class="text-sm font-medium">
          {{ t(`other_items.loan_plan.${field.label}`) }}
          <input v-model.number="row.components[field.key]" type="number" step="0.01" min="0" required
            :data-test="field.key" class="mt-1 block h-9 w-36 rounded-md border border-neutral-300 bg-surface px-2 text-right" />
        </label>
        <p class="w-full text-xs text-neutral-500">{{ t('other_items.eur_settlement.components_hint') }}</p>
      </div>
      <p v-if="result.rowErrors[index]" class="text-xs text-warning-700" data-test="eur-settlement-row-error">{{ t(rowErrorText[result.rowErrors[index]!]) }}</p>
    </div>

    <div v-if="canAddMore" class="space-y-2">
      <button v-if="!addOpen" type="button" :class="[btnOutlineSm('primary'), 'whitespace-nowrap']" data-test="eur-settlement-add" @click="openAdd">
        <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
        {{ t('other_items.eur_settlement.add_item') }}
      </button>
      <div v-else class="max-w-xl">
        <label class="block text-sm font-medium">{{ t('other_items.eur_settlement.search_item') }}
          <input v-model="addQuery" type="text" class="mt-1 block h-9 w-full rounded-md border border-neutral-300 bg-surface px-2"
            data-test="eur-settlement-search" @keydown.enter.prevent />
        </label>
        <p class="mt-1 text-xs text-neutral-500">{{ t('other_items.eur_settlement.add_hint') }}</p>
        <div v-if="addLoading" class="mt-2 text-xs text-neutral-500">{{ t('common.loading') }}</div>
        <p v-else-if="addError" role="alert" class="mt-2 text-sm text-danger-600" data-test="eur-settlement-search-error">{{ addError }}</p>
        <p v-else-if="addSearched && !addResults.length" class="mt-2 text-sm text-neutral-500">{{ t('other_items.eur_settlement.no_items') }}</p>
        <div v-if="addResults.length" class="mt-2 max-h-52 overflow-y-auto rounded-md border border-neutral-200">
          <button v-for="candidate in addResults" :key="candidate.id" type="button" data-test="eur-settlement-candidate"
            class="flex w-full flex-wrap items-center justify-between gap-2 border-b border-neutral-100 px-3 py-2 text-left text-sm hover:bg-neutral-50"
            @click="addItem(candidate)">
            <span><span class="font-mono">{{ candidate.ref || `#${candidate.id}` }}</span><span v-if="candidate.party" class="ml-2 text-neutral-500">{{ candidate.party }}</span></span>
            <strong class="tabular-nums">{{ formatMoney(candidate.amount, 'EUR') }}</strong>
          </button>
        </div>
      </div>
    </div>
    <p v-if="rows.length > 1" class="text-xs text-neutral-500">{{ t('other_items.eur_settlement.joint_reversal_hint') }}</p>
  </div>
</template>
