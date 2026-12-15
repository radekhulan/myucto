<script setup lang="ts">
/**
 * Zápočet dobropisu (issue #140), sdílený pro vydané i přijaté doklady. Na dobropisu
 * ukazuje, s čím je započtený (nebo nabídne zápočet), na faktuře, kterými dobropisy se
 * jí snížilo „Zbývá uhradit". V podvojném účetnictví jde dobropis podle dohody o zápočtu
 * započíst i proti jiné otevřené faktuře téhož partnera k datu účinnosti dohody; vazba
 * na opravovanou fakturu zůstává. Tlačítka drží koncept ActionBar: ikona + sémantická barva.
 */
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { creditNoteOffsetsApi, type CreditNoteOffsetApplyBody, type CreditNoteOffsetDocType, type CreditNoteOffsetState } from '@/api/creditNoteOffsets'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'
import { btnFilledSm, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import DateInput from '@/components/ui/DateInput.vue'

const props = defineProps<{
  docType: CreditNoteOffsetDocType
  docId: number
  isCreditNote: boolean
  currency: string
  canWrite: boolean
}>()
const emit = defineEmits<{ changed: [] }>()

const { t } = useI18n()
const toast = useToast()
const state = ref<CreditNoteOffsetState | null>(null)
const busy = ref(false)
const targetId = ref<number | null>(null)
const offsetOn = ref('')

async function load() {
  try {
    state.value = await creditNoteOffsetsApi.get(props.docType, props.docId)
  } catch {
    state.value = null
  }
  resetChoice()
}
watch(() => [props.docType, props.docId], load, { immediate: true })

function resetChoice() {
  const targets = state.value?.targets ?? []
  const preferred = targets.find(o => o.id === state.value?.default_target_id) ?? targets[0] ?? null
  targetId.value = preferred?.id ?? null
  offsetOn.value = state.value?.default_offset_on ?? ''
}

const detailPath = (id: number) => props.docType === 'invoice' ? `/invoices/${id}` : `/purchase-invoices/${id}`
const ownOffset = computed(() => state.value?.offsets.find(o => o.credit_note_id === props.docId) ?? null)
const invoiceOffsets = computed(() => state.value?.offsets.filter(o => o.invoice_id === props.docId) ?? [])
const canChoose = computed(() => props.isCreditNote && props.canWrite && !ownOffset.value && !!state.value?.can_choose_target)
const canApply = computed(() => props.isCreditNote && props.canWrite && !ownOffset.value && !canChoose.value && !!state.value?.can_offset)
// Kladně zadaný dobropis se nezapočte: uživatel musí vědět proč a co s tím.
const positiveWarning = computed(() => props.isCreditNote && !ownOffset.value && state.value?.reason === 'credit_note_not_negative')
const targetLabel = (o: { number: string; id: number; issue_date: string; remaining: number; is_parent: boolean }) =>
  `${o.number || `#${o.id}`} · ${formatDate(o.issue_date)} · ${t('credit_note_offset.target_remaining', { amount: formatMoney(o.remaining, props.currency) })}`
  + (o.is_parent ? ` (${t('credit_note_offset.target_parent')})` : '')

function errorMessage(e: unknown): string {
  const code = apiErrorCode(e)
  if (code.startsWith('credit_note_offset_')) {
    const key = `credit_note_offset.reason.${code.slice('credit_note_offset_'.length)}`
    const localized = t(key)
    if (localized !== key) return localized
  }
  return apiErrorMessage(e, t('credit_note_offset.failed'))
}

async function apply(body?: CreditNoteOffsetApplyBody) {
  busy.value = true
  try {
    state.value = await creditNoteOffsetsApi.apply(props.docType, props.docId, body)
    toast.success(t('credit_note_offset.applied'))
    emit('changed')
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}

function applyChosen() {
  if (!targetId.value || !offsetOn.value) return
  void apply({ target_invoice_id: targetId.value, offset_on: offsetOn.value })
}

async function revert() {
  if (!window.confirm(t('credit_note_offset.revert_confirm'))) return
  busy.value = true
  try {
    state.value = await creditNoteOffsetsApi.revert(props.docType, props.docId)
    resetChoice()
    toast.success(t('credit_note_offset.reverted'))
    emit('changed')
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div v-if="positiveWarning" data-test="credit-note-offset-positive"
    class="bg-amber-50 border border-amber-200 rounded-lg px-4 py-2.5 text-sm text-amber-800 mb-4">
    ⚠ {{ t('credit_note_offset.reason.credit_note_not_negative') }}
  </div>
  <div v-if="ownOffset || invoiceOffsets.length > 0 || canApply || canChoose"
    data-test="credit-note-offset"
    class="flex flex-wrap items-center justify-between gap-3 bg-success-50 border border-success-500/30 rounded-lg px-4 py-2.5 text-sm mb-4">
    <div class="min-w-0 text-success-700 dark:text-success-300">
      <template v-if="ownOffset">
        {{ t('credit_note_offset.credit_note_offset', { amount: formatMoney(ownOffset.amount, currency), date: formatDate(ownOffset.offset_on) }) }}
        <RouterLink :to="detailPath(ownOffset.invoice_id)" class="font-mono font-medium hover:underline">
          {{ ownOffset.invoice_number || `#${ownOffset.invoice_id}` }}
        </RouterLink>
      </template>
      <template v-else-if="invoiceOffsets.length > 0">
        <div v-for="o in invoiceOffsets" :key="o.id">
          {{ t('credit_note_offset.invoice_offset', { amount: formatMoney(o.amount, currency), date: formatDate(o.offset_on) }) }}
          <RouterLink :to="detailPath(o.credit_note_id)" class="font-mono font-medium hover:underline">
            {{ o.credit_note_number || `#${o.credit_note_id}` }}
          </RouterLink>
        </div>
      </template>
      <template v-else-if="canChoose">
        <p>{{ t('credit_note_offset.choose_target_hint', { amount: formatMoney(state?.amount ?? 0, currency) }) }}</p>
        <div class="mt-2 flex flex-wrap items-end gap-3 text-neutral-700 dark:text-neutral-200">
          <label class="block min-w-0">
            <span class="block text-xs font-medium mb-1">{{ t('credit_note_offset.target_label') }}</span>
            <select v-model="targetId" data-test="credit-note-offset-target"
              class="h-9 max-w-full px-2 border border-neutral-300 rounded-md bg-surface text-sm">
              <option v-for="o in state?.targets ?? []" :key="o.id" :value="o.id">{{ targetLabel(o) }}</option>
            </select>
          </label>
          <label class="block">
            <span class="block text-xs font-medium mb-1">{{ t('credit_note_offset.offset_on_label') }}</span>
            <DateInput v-model="offsetOn" data-test="credit-note-offset-date"
              class="w-36 h-9 px-2 border border-neutral-300 rounded-md text-sm" />
          </label>
        </div>
      </template>
      <template v-else>{{ t('credit_note_offset.can_apply_hint') }}</template>
    </div>
    <div class="flex flex-wrap gap-2">
      <button v-if="canChoose" type="button" :class="btnFilledSm('success')" class="whitespace-nowrap"
        :disabled="busy || !targetId || !offsetOn" data-test="credit-note-offset-apply-target" @click="applyChosen">
        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.swap" /></svg>
        {{ t('credit_note_offset.apply_target') }}
      </button>
      <button v-if="canApply" type="button" :class="btnFilledSm('success')" class="whitespace-nowrap" :disabled="busy" data-test="credit-note-offset-apply" @click="apply()">
        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.swap" /></svg>
        {{ t('credit_note_offset.apply') }}
      </button>
      <button v-if="ownOffset && canWrite" type="button" :class="btnOutlineSm('warning')" class="whitespace-nowrap" :disabled="busy" data-test="credit-note-offset-revert" @click="revert">
        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
        {{ t('credit_note_offset.revert') }}
      </button>
    </div>
  </div>
</template>
