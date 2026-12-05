<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { OpenItem } from '@/api/monthlyReport'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import { formatDate, formatMoney } from '@/composables/useFormat'

const props = defineProps<{ title: string; items: readonly OpenItem[] }>()
const { t } = useI18n()
const headingId = useId()
const page = ref(1)
const perPage = 25
const visibleItems = computed(() => props.items.slice((page.value - 1) * perPage, page.value * perPage))

watch(() => props.items, () => { page.value = 1 })
</script>

<template>
  <section class="min-w-0 overflow-hidden rounded-lg border border-neutral-200 bg-surface shadow-sm" :aria-labelledby="headingId">
    <h2 :id="headingId" class="p-4 text-sm font-semibold">{{ title }}</h2>
    <p v-if="!items.length" class="px-4 pb-4 text-sm text-neutral-500">{{ t('monthly_report.empty_open_items') }}</p>
    <div v-else class="overflow-x-auto" tabindex="0" role="region" :aria-labelledby="headingId">
      <table class="w-full min-w-[32rem] text-sm">
        <thead class="bg-neutral-50 text-xs font-medium text-neutral-600">
          <tr>
            <th scope="col" class="px-4 py-2 text-left">{{ t('monthly_report.col_partner') }}</th>
            <th scope="col" class="px-2 py-2 text-left">{{ t('monthly_report.col_item_document') }}</th>
            <th scope="col" class="px-2 py-2 text-left">{{ t('monthly_report.col_account') }}</th>
            <th scope="col" class="px-2 py-2 text-left">{{ t('monthly_report.col_due_date') }}</th>
            <th scope="col" class="px-4 py-2 text-right">{{ t('monthly_report.col_open_amount') }}</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-neutral-100">
          <tr v-for="(item, index) in visibleItems" :key="index" class="hover:bg-neutral-50">
            <td class="max-w-[14rem] break-words px-4 py-2">{{ item.partner_name || '—' }}</td>
            <td class="max-w-[10rem] break-words px-2 py-2">
              {{ item.doc_no || item.label || '—' }}
              <span v-if="item.doc_no && item.label" class="block text-xs text-neutral-500">{{ item.label }}</span>
            </td>
            <td class="whitespace-nowrap px-2 py-2 font-mono text-xs">{{ item.account_code }}</td>
            <td class="whitespace-nowrap px-2 py-2">
              {{ item.due_date ? formatDate(item.due_date) : '—' }}
              <span v-if="item.days_overdue > 0" class="block text-xs text-danger-700">
                {{ t('monthly_report.days_overdue', item.days_overdue) }}
              </span>
            </td>
            <td class="whitespace-nowrap px-4 py-2 text-right font-mono">{{ formatMoney(item.remaining_czk, 'CZK') }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <PaginationBar v-model:page="page" :per-page="perPage" :total="items.length" embedded />
  </section>
</template>
