<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { purchaseApprovalsApi } from '@/api/purchaseApprovals'
import type { SupplierBrief } from '@/api/auth'
import { useSupplierSwitch } from '@/composables/useSupplierSwitch'
import { useSupplierStore } from '@/stores/supplier'
import { getWindowSupplierScope } from '@/workspace/supplierContext'
import { ICONS, btnOutlineSm } from '@/components/ui/buttonStyles'

const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const supplierStore = useSupplierStore()
const { switching, switchTo } = useSupplierSwitch()
const companies = computed(() => supplierStore.hasMultiple && !getWindowSupplierScope() ? supplierStore.availableSuppliers : [])
const results = ref<{ company: SupplierBrief; pending: number }[]>([])
const loading = ref(false)
const loaded = ref(0)
const batchSize = 10

async function load(): Promise<void> {
  if (loading.value || loaded.value >= companies.value.length) return
  const batch = companies.value.slice(loaded.value, loaded.value + batchSize)
  loading.value = true
  const responses = await Promise.allSettled(batch.map(({ id }) => purchaseApprovalsApi.countSummary(id)))
  responses.forEach((response, i) => {
    const company = batch[i]
    if (response.status === 'fulfilled' && response.value.supplier_id === company?.id && response.value.managed_enabled) {
      results.value.push({ company, pending: response.value.pending })
    }
  })
  loaded.value += batch.length
  loading.value = false
}

async function open(company: SupplierBrief): Promise<void> {
  if (company.id === supplierStore.currentSupplierId) {
    emit('close')
  } else {
    await switchTo(company.id, '/purchase-approvals')
  }
}

onMounted(() => { void load() })
</script>

<template>
  <div class="space-y-3">
    <ul class="divide-y divide-neutral-100">
      <li v-for="row in results" :key="row.company.id" class="flex flex-wrap items-center justify-between gap-2 py-2">
        <div>
          <p class="font-medium">{{ row.company.company_name }}</p>
          <p class="text-sm text-neutral-500">{{ t('flow_inbox.companies.pending', { count: row.pending }) }}</p>
        </div>
        <button type="button" :class="btnOutlineSm('primary')" :disabled="switching" @click="open(row.company)">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.eye" /></svg>
          {{ t('flow_inbox.companies.open') }}
        </button>
      </li>
    </ul>
    <p v-if="loading" class="text-sm text-neutral-500" aria-live="polite">{{ t('common.loading') }}</p>
    <p v-else-if="!results.length && loaded >= companies.length" class="text-sm text-neutral-500">{{ t('flow_inbox.companies.empty') }}</p>
    <button v-if="loaded < companies.length" type="button" :class="btnOutlineSm('neutral')" :disabled="loading" @click="load">
      {{ t('flow_inbox.companies.more') }}
    </button>
  </div>
</template>
