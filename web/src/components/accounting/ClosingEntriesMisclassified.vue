<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { closingApi } from '@/api/closing'
import { apiErrorMessage } from '@/api/errors'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { formatMoney, formatDate } from '@/composables/useFormat'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import Modal from '@/components/ui/Modal.vue'

/**
 * Nález `closing_entries_misclassified`: uzávěrka původního systému převedená jako ruční
 * zápis (převod výsledkových účtů na 710/702). Seznam zápisů s odkazem do deníku a akce
 * „Přeznačit na převzatou uzávěrku" s povinným důvodem. Sdílí ji předfinalizační kontrola
 * DPPO i předkontrola uzávěrky; hodnota je v obou tvarech (`items` z DPPO, `findings`
 * po normalizaci nálezů uzávěrky).
 */
interface Entry {
  doc_id: number
  doc_no?: string
  doc_date?: string
  note?: string
  amount?: number | null
  transfers_pl?: boolean
}

const props = withDefaults(defineProps<{
  value: Record<string, unknown> | null | undefined
  ok: boolean
  /** Bez seznamu zápisů (uzávěrka je ukazuje v popupu nálezů). */
  hideList?: boolean
  /** Opačný směr: zápisy dříve přeznačené na převzatou uzávěrku vrátí na ruční zápisy. */
  revert?: boolean
}>(), { hideList: false, revert: false })

const emit = defineEmits<{ (e: 'changed'): void }>()

const { t } = useI18n()
const auth = useAuthStore()
const toast = useToast()

const periodId = computed(() => Number(props.value?.period_id ?? 0))
const entries = computed<Entry[]>(() => {
  const list = (props.value?.items ?? props.value?.findings ?? []) as Array<Record<string, unknown>>
  return list
    .map(r => ({ ...r, doc_id: Number(r.doc_id ?? r.id ?? 0) }) as Entry)
    .filter(r => r.doc_id > 0)
})
const relabelIds = computed<number[]>(() => ((props.value?.relabel_ids ?? []) as unknown[]).map(Number).filter(id => id > 0))
const canRelabel = computed(() => !props.ok && periodId.value > 0 && relabelIds.value.length > 0 && auth.canWrite('accounting.periods.close'))

const prefix = computed(() => props.revert ? 'accounting.closing.taken_over_relabel.revert_' : 'accounting.closing.taken_over_relabel.')
const showConfirm = ref(false)
const reason = ref('')
const busy = ref(false)

function open() {
  reason.value = ''
  showConfirm.value = true
}

async function relabel() {
  if (!reason.value.trim() || busy.value) return
  busy.value = true
  try {
    if (props.revert) await closingApi.relabelTakenOverClosing(periodId.value, relabelIds.value, reason.value.trim(), true)
    else await closingApi.relabelTakenOverClosing(periodId.value, relabelIds.value, reason.value.trim())
    toast.success(t(prefix.value + 'done', { n: relabelIds.value.length }))
    showConfirm.value = false
    emit('changed')
  } catch (e) {
    toast.error(apiErrorMessage(e, t('accounting.closing.taken_over_relabel.failed')))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div v-if="!ok" class="mt-1 text-left" data-test="closing-misclassified">
    <p class="text-xs">{{ t(prefix + 'hint') }}</p>
    <ul v-if="!hideList && entries.length" class="mt-1 space-y-0.5" data-test="closing-misclassified-entries">
      <li v-for="e in entries" :key="e.doc_id" class="flex flex-wrap justify-between gap-x-3">
        <RouterLink :to="{ name: 'accounting-journal', query: { entry_id: e.doc_id } }" class="text-primary-700 underline">
          {{ e.doc_no || ('#' + e.doc_id) }}<template v-if="e.doc_date"> · {{ formatDate(e.doc_date) }}</template><template v-if="e.note"> · {{ e.note }}</template>
        </RouterLink>
        <span class="font-mono">{{ formatMoney(Number(e.amount ?? 0), 'CZK') }}</span>
      </li>
    </ul>
    <button v-if="canRelabel" type="button" :class="[btnOutline('warning'), 'whitespace-nowrap mt-1']" data-test="closing-misclassified-relabel" @click="open">
      <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="revert ? ICONS.uturn : ICONS.swap" /></svg>
      {{ t(prefix + 'action') }}
    </button>

    <Modal v-if="showConfirm" :title="t(prefix + 'action')" width-class="max-w-md" @close="showConfirm = false">
      <p class="text-sm text-neutral-700 mb-3">{{ t(prefix + 'confirm_text', { n: relabelIds.length }) }}</p>
      <label class="block text-xs font-medium text-neutral-500 mb-1" for="closing-misclassified-reason">{{ t('accounting.closing.taken_over_relabel.reason') }}</label>
      <textarea id="closing-misclassified-reason" v-model="reason" rows="3" maxlength="500" data-test="closing-misclassified-reason"
        :placeholder="t('accounting.closing.taken_over_relabel.reason_ph')"
        class="w-full px-2 py-1.5 border border-neutral-300 rounded-md text-sm bg-surface"></textarea>
      <template #footer>
        <div class="flex flex-wrap justify-end gap-2">
          <button type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" @click="showConfirm = false">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
            {{ t('common.cancel') }}
          </button>
          <button type="button" :class="btnFilled('warning')" class="whitespace-nowrap" :disabled="busy || !reason.trim()" data-test="closing-misclassified-confirm" @click="relabel">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="revert ? ICONS.uturn : ICONS.swap" /></svg>
            {{ t(prefix + 'action') }}
          </button>
        </div>
      </template>
    </Modal>
  </div>
</template>
