<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { accountingApi, postingErrorMessage, type DraftPostingPreview } from '@/api/accounting'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { ICONS, btnOutlineSm } from '@/components/ui/buttonStyles'
import { useSupplierStore } from '@/stores/supplier'

/**
 * Náhled zápisu pod položkami editoru faktury. Server doklad uloží akcí Uložit
 * v transakci, která se odvolá, a vrátí návrh ze stejné služby jako „Zaúčtovat",
 * takže náhled ukazuje přesně to, co vznikne (včetně DPH a protiúčtu).
 *
 * `payload` = tělo dokladu jako při uložení; null = doklad ještě nejde uložit
 * (chybí partner, měna nebo položky) a náhled se nežádá.
 */
const props = defineProps<{
  source: 'invoices' | 'purchase-invoices'
  docId: number | null
  payload: object | null
  /** Co chybí, aby šel doklad uložit (klíče `accounting.editor_posting.missing_*`); prázdné = nevíme. */
  missing?: string[]
}>()

const emit = defineEmits<{ loaded: [preview: DraftPostingPreview | null] }>()

const { t } = useI18n()
const supplier = useSupplierStore()

const preview = ref<DraftPostingPreview | null>(null)
const error = ref('')
const invalid = ref(false)
const invalidMessage = ref('')
const loading = ref(false)
const waiting = ref(false)
let timer: ReturnType<typeof setTimeout> | null = null
let controller: AbortController | null = null

const key = computed(() => props.payload === null ? null
  : JSON.stringify([supplier.currentSupplierId, props.source, props.docId, props.payload]))

function stopPending() {
  if (timer !== null) clearTimeout(timer)
  timer = null
  waiting.value = false
  const previous = controller
  controller = null
  previous?.abort()
}

async function load(): Promise<void> {
  stopPending()
  if (props.payload === null) return
  const current = new AbortController()
  controller = current
  loading.value = true
  try {
    const data = await accountingApi.draftPostingPreview(props.source, props.docId, props.payload, current.signal)
    if (controller !== current) return
    preview.value = data
    error.value = ''
    invalid.value = false
    emit('loaded', data)
  } catch (e: any) {
    if (controller !== current || e?.code === 'ERR_CANCELED') return
    preview.value = null
    emit('loaded', null)
    const status = Number(e?.response?.status)
    // Chybu zaúčtování (`stage: posting`) ukážeme hned s textem ze serveru; neutrální věta
    // patří jen neúplnému dokladu, který se ještě nedá uložit.
    const err = e?.response?.data?.error
    const postingStage = err?.stage === 'posting'
    invalid.value = !postingStage && status >= 400 && status < 500 && status !== 401 && status !== 403
    invalidMessage.value = invalid.value && typeof err?.message === 'string' ? err.message : ''
    error.value = invalid.value ? ''
      : postingStage && typeof err?.message === 'string' && err.message !== '' ? err.message
        : postingErrorMessage(t, e)
  } finally {
    if (controller === current) loading.value = false
  }
}

watch(key, (value) => {
  stopPending()
  preview.value = null
  error.value = ''
  invalid.value = false
  invalidMessage.value = ''
  loading.value = false
  emit('loaded', null)
  if (value !== null) {
    waiting.value = true
    timer = setTimeout(() => { void load() }, 700)
  }
}, { immediate: true, flush: 'sync' })

onBeforeUnmount(stopPending)

const missingText = computed(() => (props.missing ?? []).length
  ? t('accounting.editor_posting.missing', { fields: (props.missing ?? []).map(k => t(`accounting.editor_posting.missing_${k}`)).join(', ') })
  : t('accounting.editor_posting.incomplete'))
const lines = computed(() => preview.value?.lines ?? [])
const showPairs = computed(() => lines.value.some(line => line.pair_no != null))
const totals = computed(() => lines.value.reduce((acc, l) => {
  if (l.side === 'debit') acc.debit += l.amount
  else acc.credit += l.amount
  return acc
}, { debit: 0, credit: 0 }))

defineExpose({ refresh: load })
</script>

<template>
  <section class="bg-surface border border-neutral-200 rounded-lg shadow-sm" data-test="draft-posting-preview">
    <header class="flex flex-wrap items-center justify-between gap-2 px-5 py-3 border-b border-neutral-100">
      <div class="flex flex-wrap items-center gap-2">
        <h2 class="text-sm font-medium text-neutral-700">{{ t('accounting.editor_posting.title') }}</h2>
        <span v-if="preview && !preview.already_posted && lines.length"
          class="text-xs px-2 py-0.5 rounded-full whitespace-nowrap"
          :class="preview.balanced ? 'bg-success-50 text-success-700' : 'bg-danger-50 text-danger-700'"
          data-test="draft-posting-balanced">
          {{ preview.balanced ? t('accounting.editor_posting.balanced') : t('accounting.editor_posting.unbalanced') }}
        </span>
        <span v-if="loading || waiting" class="text-xs text-neutral-400" role="status">{{ t('accounting.editor_posting.loading') }}</span>
      </div>
      <button type="button" :class="btnOutlineSm('neutral')" class="whitespace-nowrap" :disabled="loading || payload === null"
        data-test="draft-posting-refresh" @click="load()">
        <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
        {{ t('accounting.editor_posting.refresh') }}
      </button>
    </header>

    <div class="px-5 py-3 text-sm">
      <p v-if="payload === null" class="text-xs text-neutral-500" data-test="draft-posting-missing">{{ missingText }}</p>
      <p v-else-if="invalid" class="text-xs text-neutral-500" data-test="draft-posting-invalid">
        {{ invalidMessage ? t('accounting.editor_posting.server_invalid', { message: invalidMessage }) : t('accounting.editor_posting.incomplete') }}
      </p>
      <p v-else-if="error" class="text-sm text-danger-600" role="alert" data-test="draft-posting-error">{{ error }}</p>
      <p v-else-if="preview?.already_posted" class="text-sm text-neutral-600" data-test="draft-posting-posted">
        {{ t('accounting.editor_posting.already_posted', { id: preview.already_posted }) }}
      </p>
      <template v-else-if="lines.length">
        <!-- Desktop -->
        <table class="hidden sm:table w-full text-sm">
          <thead>
            <tr class="text-xs text-neutral-500">
              <th v-if="showPairs" scope="col" class="w-12 py-1 pr-2 text-left font-normal">
                {{ t('accounting.journal.history.col_pair') }}
              </th>
              <th class="text-left font-normal py-1 pr-2 w-28">{{ t('accounting.editor_posting.account') }}</th>
              <th class="text-left font-normal py-1 pr-2">{{ t('accounting.editor_posting.account_name') }}</th>
              <th class="text-right font-normal py-1 px-2 w-36">{{ t('accounting.editor_posting.debit') }}</th>
              <th class="text-right font-normal py-1 pl-2 w-36">{{ t('accounting.editor_posting.credit') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(l, i) in lines" :key="i" class="border-t border-neutral-100">
              <td v-if="showPairs" class="py-1 pr-2 font-mono">{{ l.pair_no ?? '' }}</td>
              <td class="py-1 pr-2 font-mono">{{ l.account_code }}</td>
              <td class="py-1 pr-2 text-neutral-600 truncate max-w-0">{{ l.account_name ?? '' }}</td>
              <td class="py-1 px-2 text-right font-mono">{{ l.side === 'debit' ? formatMoney(l.amount, 'CZK') : '' }}</td>
              <td class="py-1 pl-2 text-right font-mono">{{ l.side === 'credit' ? formatMoney(l.amount, 'CZK') : '' }}</td>
            </tr>
            <tr class="border-t border-neutral-200 font-semibold">
              <td class="py-1 pr-2" :colspan="showPairs ? 3 : 2">{{ t('accounting.editor_posting.total') }}</td>
              <td class="py-1 px-2 text-right font-mono">{{ formatMoney(totals.debit, 'CZK') }}</td>
              <td class="py-1 pl-2 text-right font-mono">{{ formatMoney(totals.credit, 'CZK') }}</td>
            </tr>
          </tbody>
        </table>
        <!-- Mobil -->
        <ul class="sm:hidden divide-y divide-neutral-100">
          <li v-for="(l, i) in lines" :key="`m-${i}`" class="py-1.5 flex items-baseline justify-between gap-3">
            <span class="min-w-0">
              <span class="font-mono">{{ l.account_code }}</span>
              <span class="ml-1 text-xs text-neutral-500">{{ l.side === 'debit' ? t('accounting.editor_posting.debit') : t('accounting.editor_posting.credit') }}</span>
              <span v-if="l.pair_no != null" class="ml-1 inline-block whitespace-nowrap rounded bg-neutral-100 px-1 text-xs text-neutral-700">
                {{ t('accounting.pairs.pair_label', { n: l.pair_no }) }}
              </span>
              <span class="block text-xs text-neutral-500 truncate">{{ l.account_name ?? '' }}</span>
            </span>
            <span class="shrink-0 font-mono whitespace-nowrap">{{ formatMoney(l.amount, 'CZK') }}</span>
          </li>
        </ul>
        <p v-if="preview?.synthetic_with_analytics?.length" role="alert"
          class="mt-2 rounded-md border border-warning-200 bg-warning-50 px-3 py-2 text-xs text-warning-700"
          data-test="draft-posting-synthetic-analytics">
          {{ t('accounting.posting_preview.synthetic_with_analytics', { accounts: preview.synthetic_with_analytics.join(', ') }) }}
          <RouterLink :to="{ path: '/utilities', query: { section: 'posting-rules' } }" class="ml-1 underline hover:text-warning-800">
            {{ t('accounting.posting_preview.open_posting_rules') }}
          </RouterLink>
        </p>
        <p v-if="preview?.vat_period_mismatch" role="alert"
          class="mt-2 rounded-md border border-warning-200 bg-warning-50 px-3 py-2 text-xs text-warning-700"
          data-test="draft-posting-vat-period-mismatch">
          {{ t('accounting.posting_preview.vat_period_mismatch', { entry: formatDate(preview.vat_period_mismatch.entry_date), vat: formatDate(preview.vat_period_mismatch.vat_date) }) }}
        </p>
        <p class="mt-2 text-xs text-neutral-500">
          {{ t('accounting.editor_posting.hint') }}
          <span v-if="preview?.entry_date">{{ t('accounting.editor_posting.entry_date', { date: preview.entry_date }) }}</span>
        </p>
      </template>
      <p v-else-if="!loading && !waiting" class="text-xs text-neutral-500">{{ t('accounting.editor_posting.empty') }}</p>
    </div>
  </section>
</template>
