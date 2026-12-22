<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { companyMessageWorkloadPath, fetchCompanyMessageWorkload } from '@/api/companyMessageWorkload'
import { documentRequestsApi } from '@/api/documentRequests'
import { purchaseOrdersApi } from '@/api/purchaseOrders'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'

const { t } = useI18n()
const auth = useAuthStore()
const suppliers = useSupplierStore()
const loading = ref(true)
const failed = ref(false)
const groups = ref<{ key: string; count: number; items: { id: number; title: string; to: string }[]; more?: string }[]>([])
const pageSize = 8

async function load(): Promise<void> {
  const approvalFilters = { state: 'draft' as const, approval_pending: true, limit: pageSize }
  const results = await Promise.allSettled([
    auth.canRead('stock') && suppliers.currentSupplier?.stock_enabled === true
      ? purchaseOrdersApi.list(approvalFilters)
      : Promise.resolve(null),
    auth.canRead('documents.requests') ? documentRequestsApi.list(['requested', 'uploaded']) : Promise.resolve(null),
    auth.canRead('documents.messages') ? fetchCompanyMessageWorkload() : Promise.resolve(null),
  ])
  const [orders, requests, messages] = results
  if (orders.status === 'fulfilled' && orders.value) {
    const active = orders.value.items.filter(item => 'approval_status' in item && item.approval_status === 'pending')
    if (active.length) groups.value.push({
      key: 'orders', count: orders.value.total,
      items: active.map(order => ({
        id: order.id, title: [order.order_number || `#${order.id}`, order.vendor_name].filter(Boolean).join(' · '),
        to: `/stock/purchase-orders/${order.id}`,
      })),
      more: '/stock/purchase-orders?state=approval_pending',
    })
  }
  if (requests.status === 'fulfilled' && requests.value?.length) {
    groups.value.push({
      key: 'requests', count: requests.value.length,
      items: requests.value.slice(0, pageSize).map(item => ({
        id: item.id, title: item.description, to: `/document-requests#document-request-${item.id}`,
      })),
      more: '/document-requests',
    })
  }
  if (messages.status === 'fulfilled' && messages.value && messages.value.action_required > 0) {
    groups.value.push({ key: 'messages', count: messages.value.action_required, items: [], more: companyMessageWorkloadPath('action_required') })
  }
  failed.value = results.some(result => result.status === 'rejected')
  loading.value = false
}

onMounted(() => { void load() })
</script>

<template>
  <div class="space-y-3" data-test="approval-other-work">
    <p v-if="loading" class="text-sm text-neutral-500" aria-live="polite">{{ t('common.loading') }}</p>
    <p v-else-if="!groups.length && !failed" class="text-sm text-neutral-500">{{ t('flow_inbox.other_work.empty') }}</p>
    <p v-if="failed" class="text-sm text-warning-700" role="status">{{ t('flow_inbox.other_work.partial') }}</p>
    <section v-for="group in groups" :key="group.key" class="space-y-2 rounded-lg border border-neutral-200 bg-surface p-3">
      <div class="flex flex-wrap items-baseline justify-between gap-2">
        <h3 class="font-semibold">{{ t(`flow_inbox.other_work.${group.key}`) }}</h3>
        <span class="text-xs text-neutral-600">{{ t('flow_inbox.other_work.open_count', { count: group.count }) }}</span>
      </div>
      <ul v-if="group.items.length" class="space-y-1">
        <li v-for="item in group.items" :key="item.id">
          <RouterLink :to="item.to" class="break-words text-sm text-primary-700 hover:underline">{{ item.title }}</RouterLink>
        </li>
      </ul>
      <RouterLink v-if="group.more" :to="group.more" class="text-sm text-primary-700 hover:underline">{{ t('flow_inbox.other_work.agenda') }}</RouterLink>
    </section>
  </div>
</template>
