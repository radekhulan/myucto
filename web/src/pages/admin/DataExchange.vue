<script setup lang="ts">
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import ExportIssued from '@/components/exchange/ExportIssued.vue'
import ImportIssued from '@/components/exchange/ImportIssued.vue'
import ExportPurchase from '@/components/exchange/ExportPurchase.vue'
import ImportPurchase from '@/components/exchange/ImportPurchase.vue'
import OpeningItemsXlsxImport from '@/components/exchange/OpeningItemsXlsxImport.vue'
import LocalTabs from '@/components/ui/LocalTabs.vue'
import type { ActionIcon } from '@/components/ui/buttonStyles'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'

type Tab = 'import' | 'opening' | 'export'
const props = defineProps<{ scope: 'issued' | 'purchase'; mode: 'export' | 'import' }>()
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const supplier = useSupplierStore()
const canImport = computed(() => !auth.isClientRole && auth.canWrite('utilities.import'))
const showOpeningImport = computed(() => {
  const issued = props.scope === 'issued'
  const permission = issued ? 'invoices' : 'purchase_invoices'
  return canImport.value && supplier.currentSupplier?.accounting_mode === 'double_entry'
    && auth.canWrite('accounting.journal.post')
    && auth.canWrite(permission) && auth.canWrite(issued ? 'invoices.create' : 'purchase_invoices.create')
    && auth.canWrite(issued ? 'invoices.issue' : 'purchase_invoices.transition')
    && (!issued || auth.canWrite('invoices.mark_paid'))
})

const title = computed(() => {
  if (!canImport.value) return props.scope === 'issued' ? t('nav.exports') : t('nav.purchase_export')
  return props.scope === 'issued' ? t('nav.exchange_issued') : t('nav.exchange_purchase')
})
const tabs = computed(() => {
  const items: { key: Tab; label: string; icon: ActionIcon }[] = [
    { key: 'import', label: t('openingXlsx.invoice_import'), icon: 'upload' },
  ]
  if (showOpeningImport.value) items.push({ key: 'opening', label: t('openingXlsx.items_tab'), icon: 'coin' })
  items.push({ key: 'export', label: t('nav.invoice_export'), icon: 'download' })
  return items
})
const tab = computed<Tab>({
  get: () => props.mode === 'import' && showOpeningImport.value && route.query.tab === 'opening' ? 'opening' : props.mode,
  set: (key) => {
    if (key === tab.value) return
    const base = props.scope === 'issued' ? '/invoices' : '/purchase-invoices'
    void router.replace({
      path: base + (key === 'export' ? '/export' : '/import'),
      query: { ...route.query, tab: key === 'opening' ? 'opening' : undefined },
    })
  },
})
</script>

<template>
  <div>
    <h1 class="mb-4 text-2xl font-semibold">{{ title }}</h1>
    <LocalTabs v-if="canImport" v-model="tab" :items="tabs" :label="title">
      <div class="mt-4">
        <KeepAlive :key="`${scope}:${supplier.currentSupplierId}:${showOpeningImport}`">
          <OpeningItemsXlsxImport v-if="tab === 'opening'" :scope="scope" />
          <ImportIssued v-else-if="tab === 'import' && scope === 'issued'" />
          <ImportPurchase v-else-if="tab === 'import'" />
          <ExportIssued v-else-if="scope === 'issued'" />
          <ExportPurchase v-else />
        </KeepAlive>
      </div>
    </LocalTabs>
    <ExportIssued v-else-if="scope === 'issued'" />
    <ExportPurchase v-else />
  </div>
</template>
