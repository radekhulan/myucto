<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorMessage } from '@/api/errors'
import { otherItemLoanPlansApi, type LoanPlanDetail } from '@/api/otherItemLoanPlans'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { btnOutline } from '@/components/ui/buttonStyles'

const props = defineProps<{ itemId: number }>()
const { t } = useI18n()
const plan = ref<LoanPlanDetail | null>(null)
const loading = ref(false)
const error = ref('')
const shown = ref(50)

watch(() => props.itemId, async (id, _, onCleanup) => {
  let active = true
  onCleanup(() => { active = false })
  plan.value = null
  error.value = ''
  shown.value = 50
  loading.value = true
  try {
    const result = await otherItemLoanPlansApi.get(id)
    if (active) plan.value = result
  } catch (reason) {
    if (active) error.value = apiErrorMessage(reason, t('common.error'))
  } finally {
    if (active) loading.value = false
  }
}, { immediate: true })
</script>

<template>
  <section class="rounded-lg border border-neutral-200 bg-surface p-4 shadow-sm sm:p-5">
    <h3 class="font-semibold">{{ t('other_items.loan_plan.calendar') }}</h3>
    <p class="mt-1 text-sm text-neutral-600">{{ t('other_items.loan_plan.calendar_hint') }}</p>
    <p v-if="loading" role="status" class="mt-3 text-sm text-neutral-600">{{ t('common.loading') }}</p>
    <p v-else-if="error" role="alert" class="mt-3 text-sm text-danger-700">{{ error }}</p>
    <template v-else-if="plan">
      <div class="mt-3 overflow-x-auto">
        <table class="w-full divide-y divide-neutral-200 text-sm">
          <thead class="text-left text-neutral-600">
            <tr>
              <th scope="col" class="px-2 py-2">{{ t('other_items.due_on') }}</th>
              <th scope="col" class="px-2 py-2">{{ t('other_items.loan_plan.component') }}</th>
              <th scope="col" class="px-2 py-2 text-right">{{ t('other_items.amount') }}</th>
              <th scope="col" class="px-2 py-2">{{ t('other_items.loan_plan.status') }}</th>
              <th scope="col" class="px-2 py-2">{{ t('other_items.loan_plan.source') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <tr v-for="row in plan.rows.slice(0, shown)" :key="row.due_on + row.component">
              <td class="whitespace-nowrap px-2 py-2">{{ formatDate(row.due_on) }}</td>
              <td class="px-2 py-2">{{ t(`other_items.loan_plan.${row.component}`) }}</td>
              <td class="whitespace-nowrap px-2 py-2 text-right font-mono">{{ row.amount === null ? '–' : formatMoney(row.amount, 'EUR') }}</td>
              <td class="whitespace-nowrap px-2 py-2" :class="row.quality === 'estimate' ? 'font-medium text-warning-700' : 'text-neutral-700'">
                {{ t(`other_items.loan_plan.${row.quality}`) }}
              </td>
              <td class="px-2 py-2">
                <RouterLink v-if="row.source_document_id" :to="{ name: 'document-detail', params: { id: row.source_document_id } }"
                  class="font-medium text-primary-700 hover:underline">{{ row.source_title || t('other_items.loan_plan.source') }}</RouterLink>
                <span v-else class="text-neutral-500">–</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <button v-if="shown < plan.rows.length" type="button" class="mt-3" :class="btnOutline('neutral')" @click="shown += 50">
        {{ t('other_items.loan_plan.show_more') }}
      </button>
    </template>
  </section>
</template>
