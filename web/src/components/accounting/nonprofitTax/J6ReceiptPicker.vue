<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6ReceiptCandidate } from '@/api/nonprofitTaxJ6Types'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import { formInput, formLabel } from '@/components/ui/formStyles'
import { dateLabel, money } from './j6Labels'

/**
 * Výběr řádku přijetí (`facts.receipt.line_id`) z řádků, které nabídne server stejným pravidlem, jakým je ověří potvrzení.
 * Hodnota je číslo řádku deníku jako text; prázdná = bez odkazu.
 */
const props = defineProps<{
  supplierId: number
  periodId: number
  draftId: number
  /** Revize konceptu: kurzor nabídky je na ni vázaný, po uložení se nabídka načte znovu. */
  draftRevision: number
  sourceId: string
  /** Titul rozhodnutí; `gift` omezí nabídku na přijetí daru. */
  title: string
  modelValue: string
  label: string
  /** Řádek přijetí určuje zdroj modulu fondů: výběr jen ukáže, který to je. */
  locked?: boolean
  disabled?: boolean
}>()
const emit = defineEmits<{ 'update:modelValue': [value: string]; failed: [error: unknown] }>()
const { t, locale } = useI18n()

const candidates = ref<J6ReceiptCandidate[]>([])
const after = ref<string | null>(null)
const loading = ref(false)
const loaded = ref(false)
let ticket = 0

const giftTitle = computed(() => props.title.trim() === 'gift' ? 'gift' : '')
const selected = computed(() => candidates.value.find(row => String(row.line_id) === props.modelValue) ?? null)
/** Uložený odkaz, který nabídka (zatím) nemá: buď je na další stránce, nebo už pravidlu nevyhovuje. */
const unlisted = computed(() => props.modelValue !== '' && !selected.value)

function rowLabel(row: J6ReceiptCandidate): string {
  return [
    row.document_no || row.account_code,
    row.description,
    dateLabel(locale.value, row.date),
    `${row.account_code} ${row.account_name}`,
    t('nonprofitTaxJ6.receiptPicker.remaining', { amount: money(locale.value, row.remaining_cents) }),
  ].filter(Boolean).join(' · ')
}

async function load(cursor: string | null) {
  const mine = ++ticket
  loading.value = true
  try {
    let next = cursor
    const found: J6ReceiptCandidate[] = []
    // Stránka může přijít prázdná s neprázdným kurzorem (server posoudí omezený počet řádků deníku na volání).
    do {
      const page = await nonprofitTaxJ6Api.receiptCandidates(props.supplierId, props.periodId, props.draftId, props.sourceId, giftTitle.value || undefined, next)
      if (mine !== ticket) return
      found.push(...page.rows)
      next = page.after !== next ? page.after : null
    } while (next && found.length === 0)
    candidates.value = cursor ? [...candidates.value, ...found] : found
    after.value = next
    loaded.value = true
  } catch (error) {
    if (mine === ticket) emit('failed', error)
  } finally {
    if (mine === ticket) loading.value = false
  }
}

watch(() => [props.sourceId, giftTitle.value, props.draftId, props.draftRevision], () => {
  candidates.value = []
  after.value = null
  loaded.value = false
  void load(null)
}, { immediate: true })
// Uložený odkaz je na některé z dalších stránek: dočíst je, ať je vidět, který řádek to je.
watch([unlisted, after, loading], () => {
  if (unlisted.value && after.value && !loading.value) void load(after.value)
})
</script>

<template>
  <div class="space-y-1">
    <label :class="formLabel">{{ label }}
      <select :value="modelValue" data-test="receipt-line" :disabled="disabled || locked" :class="formInput" class="mt-1"
        @change="emit('update:modelValue', ($event.target as HTMLSelectElement).value)">
        <option value="">{{ t(loading && !loaded ? 'nonprofitTaxJ6.loading' : 'nonprofitTaxJ6.choose') }}</option>
        <option v-for="row in candidates" :key="row.id" :value="String(row.line_id)">{{ rowLabel(row) }}</option>
        <option v-if="unlisted && loaded && !after" :value="modelValue" data-test="receipt-line-unlisted">{{ t('nonprofitTaxJ6.receiptPicker.unlisted') }}</option>
      </select>
    </label>
    <p v-if="loaded && !candidates.length && !after" data-test="receipt-line-empty" class="text-sm text-warning-800">{{ t('nonprofitTaxJ6.receiptPicker.empty') }}</p>
    <p v-if="unlisted && loaded && !after" data-test="receipt-line-unlisted-hint" class="text-sm text-warning-800">{{ t('nonprofitTaxJ6.receiptPicker.unlistedHint') }}</p>
    <p v-if="selected && giftTitle && !selected.confirmed" data-test="receipt-line-unconfirmed" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.receiptPicker.unconfirmed') }}</p>
    <p v-if="selected?.from_profit" data-test="receipt-line-profit" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.receiptPicker.fromProfit') }}</p>
    <button v-if="after && !locked" type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" data-test="receipt-line-more" :disabled="loading" @click="load(after)">
      <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.receiptPicker.more') }}
    </button>
  </div>
</template>
