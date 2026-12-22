<script setup lang="ts">
import RecurringPurchaseContract from './RecurringPurchaseContract.vue'
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { approvalErrorMessage, purchaseApprovalsApi, type PurchaseRecurringReviewResult } from '@/api/purchaseApprovals'
import { ICONS, btnOutlineSm } from '@/components/ui/buttonStyles'
import { formInput, formLabel } from '@/components/ui/formStyles'
import { formatDate, formatMoney } from '@/composables/useFormat'

const props = defineProps<{ invoiceId: number }>()
const { t } = useI18n()
const open = ref(false)
const loading = ref(false)
const error = ref('')
const limit = ref<number | ''>('')
const review = ref<PurchaseRecurringReviewResult | null>(null)
let generation = 0

watch(() => props.invoiceId, () => {
  open.value = false
  loading.value = false
  limit.value = ''
  review.value = null
  error.value = ''
  generation++
})

async function check(): Promise<void> {
  const started = ++generation
  error.value = ''
  loading.value = true
  open.value = true
  try {
    const data = await purchaseApprovalsApi.recurringReview(props.invoiceId, limit.value === '' ? undefined : String(limit.value))
    if (started === generation) review.value = data
  } catch (reason) {
    if (started === generation) error.value = approvalErrorMessage(reason, t)
  } finally {
    if (started === generation) loading.value = false
  }
}
</script>

<template>
  <section class="space-y-3 rounded-lg border border-neutral-200 bg-surface p-3" data-test="recurring-purchase-review">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h2 class="font-semibold">{{ t('flow_inbox.recurring.title') }}</h2>
      <button v-if="!open" type="button" :class="btnOutlineSm('neutral')" @click="check">
        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.search" /></svg>
        {{ t('flow_inbox.recurring.check') }}
      </button>
    </div>

    <template v-if="open">
      <form class="flex flex-wrap items-end gap-2" @submit.prevent="check">
        <label :class="formLabel">
          {{ t('flow_inbox.recurring.limit') }}
          <input v-model="limit" type="number" step="0.01" min="0" max="999999999999.99" :class="formInput" />
        </label>
        <button type="submit" :disabled="loading" :class="btnOutlineSm('neutral')">{{ t('flow_inbox.recurring.compare') }}</button>
      </form>
      <p v-if="loading" class="text-sm text-neutral-500" aria-live="polite">{{ t('common.loading') }}</p>
      <p v-if="error" class="text-sm text-danger-700" role="alert">{{ error }}</p>
      <div v-if="review && !loading && !error" class="space-y-2 text-sm">
        <p>{{ t('flow_inbox.recurring.period_total', {
          month: formatDate(review.period_start), count: review.other_period_documents + 1,
          amount: formatMoney(review.period_total, review.currency),
        }) }}</p>
        <p v-if="review.over_limit" class="font-medium text-warning-700">{{ t('flow_inbox.recurring.over_limit', {
          amount: formatMoney(review.limit ?? 0, review.currency),
        }) }}</p>
        <p v-if="review.gross_amount_changed" class="font-medium text-warning-700">{{ t('flow_inbox.recurring.amount_changed') }}</p>
        <p v-if="review.payment_account_changed" class="font-medium text-warning-700">{{ t('flow_inbox.recurring.account_changed') }}</p>
        <p v-if="review.previous">
          {{ t('flow_inbox.recurring.previous') }}
          <RouterLink :to="`/purchase-invoices/${review.previous.id}`" class="text-primary-700 hover:underline">{{ review.previous.document_number }}</RouterLink>
          · {{ formatDate(review.previous.issue_date) }}
          · {{ formatMoney(review.previous.total_with_vat, review.currency) }}
        </p>
        <div v-if="review.possible_duplicates.length">
          <h3 class="font-medium text-warning-700">{{ t('flow_inbox.recurring.duplicates') }}</h3>
          <ul class="mt-1 list-disc space-y-1 pl-5">
            <li v-for="match in review.possible_duplicates" :key="match.id">
              <RouterLink :to="`/purchase-invoices/${match.id}`" class="text-primary-700 hover:underline">{{ match.document_number }}</RouterLink>
              · {{ formatDate(match.issue_date) }}
              · {{ formatMoney(match.total_with_vat, review.currency) }}
            </li>
          </ul>
        </div>
        <div v-if="review.split_signal">
          <h3 class="font-medium text-warning-700">{{ t('flow_inbox.recurring.threshold_signal') }}</h3>
          <p>{{ t('flow_inbox.recurring.threshold_details', {
            rule: review.split_signal.rule_name,
            threshold: formatMoney(review.split_signal.threshold_czk, 'CZK'),
            amount: formatMoney(review.split_signal.combined_base_czk, 'CZK'),
          }) }}</p>
          <ul class="mt-1 list-disc space-y-1 pl-5">
            <li v-for="match in review.split_signal.related" :key="match.id">
              <RouterLink :to="`/purchase-invoices/${match.id}`" class="text-primary-700 hover:underline">{{ match.document_number }}</RouterLink>
              · {{ formatDate(match.issue_date) }}
              · {{ formatMoney(match.total_without_vat, 'CZK') }}
            </li>
          </ul>
        </div>
      </div>
      <RecurringPurchaseContract :invoice-id="invoiceId" />
    </template>
  </section>
</template>
