<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import ExportIssued from '@/components/exchange/ExportIssued.vue'
import ImportIssued from '@/components/exchange/ImportIssued.vue'
import ExportPurchase from '@/components/exchange/ExportPurchase.vue'
import ImportPurchase from '@/components/exchange/ImportPurchase.vue'
import OpeningItemsXlsxImport from '@/components/exchange/OpeningItemsXlsxImport.vue'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'

// Export/Import (reorg UX 2026-07): dřív 4 taby jedné sjednocené stránky
// /utilities?section=exchange&tab=…, teď 4 samostatné routy zavěšené jako
// „Export"/„Import" pod Prodej (vydané) a Nákup (přijaté) v nav (AppLayout.vue).
// Vydané × přijaté drží `scope`, export × import drží `mode` — obojí přichází
// staticky z route props (router/index.ts), stránka jen vybere správnou komponentu.
const props = defineProps<{ scope: 'issued' | 'purchase'; mode: 'export' | 'import' }>()

const { t } = useI18n()
const auth = useAuthStore()
const supplier = useSupplierStore()
const openingImport = ref(false)
const showOpeningImport = computed(() => {
  const issued = props.scope === 'issued'
  const permission = issued ? 'invoices' : 'purchase_invoices'
  return props.mode === 'import' && !auth.isClientRole && supplier.currentSupplier?.accounting_mode === 'double_entry'
    && auth.canWrite('utilities.import') && auth.canWrite('accounting.journal.post')
    && auth.canWrite(permission) && auth.canWrite(issued ? 'invoices.create' : 'purchase_invoices.create')
    && auth.canWrite(issued ? 'invoices.issue' : 'purchase_invoices.transition')
    && (!issued || auth.canWrite('invoices.mark_paid'))
})
watch(() => [props.scope, props.mode, supplier.currentSupplierId], () => { openingImport.value = false })

const title = computed(() => {
  if (props.scope === 'issued') return props.mode === 'export' ? t('nav.exports') : t('nav.imports_issued')
  return props.mode === 'export' ? t('nav.purchase_export') : t('nav.imports_purchase')
})
</script>

<template>
  <div>
    <div class="mb-4">
      <h1 class="text-2xl font-semibold">{{ title }}</h1>
    </div>

    <div v-if="showOpeningImport" class="mb-4 flex flex-wrap gap-2">
      <button type="button" :class="btnOutline(openingImport ? 'neutral' : 'primary')" :aria-pressed="!openingImport" @click="openingImport = false">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.upload" /></svg>
        {{ t('openingXlsx.invoice_import') }}
      </button>
      <button type="button" :class="btnOutline(openingImport ? 'primary' : 'neutral')" :aria-pressed="openingImport" @click="openingImport = true">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.coin" /></svg>
        {{ t('openingXlsx.items_import') }}
      </button>
    </div>
    <OpeningItemsXlsxImport v-if="openingImport && showOpeningImport" :scope="scope" />
    <ExportIssued   v-else-if="scope === 'issued'   && mode === 'export'" />
    <ImportIssued   v-else-if="scope === 'issued'   && mode === 'import'" />
    <ExportPurchase v-else-if="scope === 'purchase' && mode === 'export'" />
    <ImportPurchase v-else />
  </div>
</template>
