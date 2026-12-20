<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { accountingApi, type JournalEntry } from '@/api/accounting'
import { stockAcquisitionApi, type AcquisitionCase, type AcquisitionReview, type AcquisitionReviewContext, type AcquisitionReviewDraft } from '@/api/stockAcquisition'
import { apiErrorMessage } from '@/api/errors'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { btnFilledSm, btnOutlineSm } from '@/components/ui/buttonStyles'
import DateInput from '@/components/ui/DateInput.vue'
import TabIcon from '@/components/ui/TabIcon.vue'

const props = defineProps<{
  record: AcquisitionCase
  context: AcquisitionReviewContext
  reviews: AcquisitionReview[]
  date: string
  canWrite: boolean
}>()
const emit = defineEmits<{ saved: [] }>()
const { t } = useI18n()
const form = reactive<AcquisitionReviewDraft>({
  discovered_on: props.date, followup_on: props.date, relates_to_year_end: false,
  classification: 'estimate_change', materiality: 'immaterial', difference_amount: '',
  decision: 'under_review', evidence: '', prior_period_impact: '', current_period_impact: '', decision_note: '',
})
const noteFields = ['evidence', 'prior_period_impact', 'current_period_impact', 'decision_note'] as const
const adding = ref(false)
const busy = ref(false)
const error = ref('')
const query = ref('')
const entries = ref<JournalEntry[]>([])
const searched = ref(false)
const valid = computed(() => form.discovered_on && form.followup_on >= form.discovered_on
  && Number.isFinite(Number(form.difference_amount)) && Number(form.difference_amount) !== 0 && noteFields.every(field => form[field].trim()))

watch(() => form.relates_to_year_end, related => {
  if (!related && form.decision === 'controlled_correction') form.decision = 'under_review'
})

async function search() {
  error.value = ''
  busy.value = true
  searched.value = false
  entries.value = []
  form.journal_entry_id = undefined
  try {
    const data = await accountingApi.listJournal({ q: query.value.trim(), date_from: form.discovered_on, posted: true, reversal: 'none', per_page: 15 })
    entries.value = data.items.filter(entry => ['manual', 'other_item', 'stock_adjustment'].includes(entry.source_type))
    searched.value = true
  } catch (e) {
    error.value = apiErrorMessage(e)
  } finally {
    busy.value = false
  }
}

async function save() {
  if (busy.value || !valid.value) return
  error.value = ''
  busy.value = true
  try {
    await stockAcquisitionApi.recordReview(props.record.id, {
      ...form, difference_amount: String(form.difference_amount),
      journal_entry_id: form.decision === 'separate_posting' ? form.journal_entry_id : undefined,
    })
    adding.value = false
    emit('saved')
  } catch (e) {
    error.value = apiErrorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="space-y-3 border-t border-neutral-200 pt-3">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <div>
        <h3 class="font-semibold">{{ t('stock.acquisition.review.title') }}</h3>
        <p v-if="context.period_ends_on" class="text-sm text-neutral-500">
          {{ t('stock.acquisition.review.original_period', { date: formatDate(context.period_ends_on) }) }}
          <span v-if="context.period_status === 'approved'"> · {{ t('stock.acquisition.review.approved') }}</span>
          <span v-else-if="context.period_locked"> · {{ t('stock.acquisition.review.locked') }}</span>
        </p>
      </div>
      <button v-if="canWrite && record.status === 'confirmed' && !adding" type="button" :class="btnOutlineSm('primary')" @click="adding = true">
        <TabIcon name="plus" /> {{ t('stock.acquisition.review.add') }}
      </button>
    </div>
    <ul v-if="reviews.length" class="divide-y divide-neutral-100">
      <li v-for="review in reviews" :key="review.id" class="space-y-2 py-3 text-sm">
        <p class="font-medium">
          {{ formatDate(review.discovered_on) }} · {{ formatMoney(Number(review.difference_amount)) }} ·
          {{ t(`stock.acquisition.review.${review.classification}`) }} · {{ t(`stock.acquisition.review.${review.materiality}`) }}
        </p>
        <p>
          {{ t(`stock.acquisition.review.${review.decision}`) }} · {{ formatDate(review.followup_on) }} ·
          {{ t(review.relates_to_year_end ? 'stock.acquisition.review.relates' : 'stock.acquisition.review.new_fact') }}
        </p>
        <dl class="grid gap-1">
          <div v-for="field in noteFields" :key="field">
            <dt class="inline font-medium">{{ t(`stock.acquisition.review.${field}`) }}</dt>
            <dd class="ml-2 inline whitespace-pre-wrap break-words">{{ review[field] }}</dd>
          </div>
        </dl>
        <RouterLink v-if="review.journal_entry_id" :to="{ name: 'accounting-journal', query: { entry_id: review.journal_entry_id } }" class="text-primary-700 underline">
          {{ t('stock.acquisition.entry') }} {{ review.journal_document_no || review.journal_entry_id }}
        </RouterLink>
        <p v-if="review.journal_entry_on && !Number(review.journal_active)" class="text-warning-700">
          {{ t('stock.acquisition.review.entry_inactive') }} {{ review.journal_document_no }}
        </p>
      </li>
    </ul>
    <form v-if="adding" class="space-y-3 rounded border border-primary-200 p-3" @submit.prevent="save">
      <p class="text-sm text-neutral-600">{{ t('stock.acquisition.review.help') }}</p>
      <div class="grid gap-3 md:grid-cols-3">
        <label class="grid gap-1">{{ t('stock.acquisition.review.discovered_on') }}<DateInput v-model="form.discovered_on" /></label>
        <label class="grid gap-1">{{ t('stock.acquisition.review.followup_on') }}<DateInput v-model="form.followup_on" /></label>
        <label class="grid gap-1">
          {{ t('stock.acquisition.review.difference_amount') }}
          <input v-model="form.difference_amount" type="number" step="0.01" class="form-input" required />
        </label>
        <label class="grid gap-1">
          {{ t('stock.acquisition.review.classification') }}
          <select v-model="form.classification" class="form-select">
            <option value="estimate_change">{{ t('stock.acquisition.review.estimate_change') }}</option>
            <option value="error">{{ t('stock.acquisition.review.error') }}</option>
          </select>
        </label>
        <label class="grid gap-1">
          {{ t('stock.acquisition.review.materiality') }}
          <select v-model="form.materiality" class="form-select">
            <option value="immaterial">{{ t('stock.acquisition.review.immaterial') }}</option>
            <option value="material">{{ t('stock.acquisition.review.material') }}</option>
          </select>
        </label>
        <label class="grid gap-1">
          {{ t('stock.acquisition.review.decision') }}
          <select v-model="form.decision" class="form-select">
            <option value="under_review">{{ t('stock.acquisition.review.under_review') }}</option>
            <option v-if="context.can_correct && form.relates_to_year_end" value="controlled_correction">{{ t('stock.acquisition.review.controlled_correction') }}</option>
            <option value="separate_posting">{{ t('stock.acquisition.review.separate_posting') }}</option>
            <option value="disclosure">{{ t('stock.acquisition.review.disclosure') }}</option>
          </select>
        </label>
      </div>
      <label class="flex items-center gap-2">
        <input v-model="form.relates_to_year_end" type="checkbox" />
        {{ t('stock.acquisition.review.relates') }}
      </label>
      <div class="grid gap-3 md:grid-cols-2">
        <label v-for="field in noteFields" :key="field" class="grid gap-1">
          {{ t(`stock.acquisition.review.${field}`) }}
          <textarea v-model="form[field]" class="form-input" rows="2" maxlength="500" required />
        </label>
      </div>
      <RouterLink v-if="form.decision === 'controlled_correction'" :to="{ name: 'purchase-invoices' }" class="inline-block text-primary-700 underline">
        {{ t('stock.acquisition.review.open_invoices') }}
      </RouterLink>
      <div v-if="form.decision === 'separate_posting'" class="space-y-2">
        <label class="grid max-w-md gap-1">
          {{ t('stock.acquisition.review.journal_search') }}
          <input v-model="query" type="search" class="form-input" />
        </label>
        <button type="button" :class="btnOutlineSm('neutral')" :disabled="busy || query.trim().length < 2 || !form.discovered_on" @click="search">
          <TabIcon name="search" /> {{ t('stock.acquisition.review.search') }}
        </button>
        <label v-if="entries.length" class="grid gap-1">
          {{ t('stock.acquisition.review.journal_entry') }}
          <select v-model="form.journal_entry_id" class="form-select">
            <option :value="undefined">{{ t('stock.acquisition.none') }}</option>
            <option v-for="entry in entries" :key="entry.id" :value="entry.id">
              {{ entry.document_no || entry.id }} · {{ formatDate(entry.entry_date) }} · {{ entry.description }}
            </option>
          </select>
        </label>
        <p v-else-if="searched" class="text-sm">{{ t('stock.acquisition.review.no_entries') }}</p>
      </div>
      <p v-if="error" role="alert" class="text-danger-600">{{ error }}</p>
      <div class="flex flex-wrap gap-2">
        <button type="submit" :class="btnFilledSm('primary')" :disabled="busy || !valid">
          <TabIcon name="checkCircle" /> {{ t('stock.acquisition.review.save') }}
        </button>
        <button type="button" :class="btnOutlineSm('neutral')" @click="adding = false">
          <TabIcon name="x" /> {{ t('common.cancel') }}
        </button>
      </div>
    </form>
  </section>
</template>
