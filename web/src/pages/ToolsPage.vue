<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useSupplierStore } from '@/stores/supplier'
import PostingRules from '@/pages/accounting/PostingRules.vue'
import FxRateSettings from '@/pages/accounting/FxRateSettings.vue'
import RepoRates from '@/pages/accounting/RepoRates.vue'
import CostCenters from '@/pages/accounting/CostCenters.vue'
import DocumentSeries from '@/pages/accounting/DocumentSeries.vue'
import AccountRoles from '@/pages/accounting/AccountRoles.vue'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const supplierStore = useSupplierStore()
const isDoubleEntry = computed(() => supplierStore.currentSupplier?.accounting_mode === 'double_entry')

// Nástroje (reorg menu, audit 2026-07) — jedna položka menu, uvnitř záložky pro
// méně používané/setup funkce vyjmuté z Účetnictví a Daní (vzor BankPage.vue).
// Vlastní top-level tab drží ?section=.
// Export/Import (reorg UX 2026-07) se odsud vyčlenil na samostatné routy
// /invoices/export|import a /purchase-invoices/export|import, zavěšené jako
// nav položky pod Prodej a Nákup (viz AppLayout.vue) — už tady není záložka.
// Účetní období (Uzávěrka) se vytáhla do vlastní top-level položky menu
// /accounting/periods — už tady není záložka; číselné řady deníku naopak přišly
// z modalu Uzávěrky sem jako vlastní záložka (jen podvojné účetnictví).
type Tab = 'cost-centers' | 'posting-rules' | 'account-roles' | 'fx-rates' | 'repo-rates' | 'document-series'
const DOUBLE_ENTRY_TABS: Tab[] = ['posting-rules', 'account-roles', 'cost-centers', 'fx-rates', 'repo-rates', 'document-series']
// Číselné řady používá i daňová evidence: pokladní doklady se v ní číslují z týchž
// řad, takže bez téhle záložky si firma vlastní řadu pokladny zapne, ale prefix už
// nespraví — a `series_prefix_unavailable` ji přitom posílá právě sem.
const TAX_EVIDENCE_TABS: Tab[] = ['document-series']
const visibleTabs = computed<Tab[]>(() => [
  ...(isDoubleEntry.value ? DOUBLE_ENTRY_TABS : TAX_EVIDENCE_TABS),
])

function tabFromQuery(q: unknown): Tab | null {
  const v = String(q ?? '')
  return (visibleTabs.value as string[]).includes(v) ? (v as Tab) : (visibleTabs.value[0] ?? null)
}
const section = ref<Tab | null>(null)
watch([() => route.query.section, () => supplierStore.currentSupplier?.accounting_mode], ([q, accountingMode]) => {
  if (String(q ?? '') === 'submissions') {
    void router.replace({ name: 'reports-submissions' })
    return
  }
  // V daňové evidenci zůstává jedna použitelná záložka (číselné řady); na měsíční
  // export se přesměrovává jen tehdy, když si o něj uživatel řekl, nebo když by
  // stránka zůstala prázdná.
  if (String(q ?? '') === 'monthly-export'
    || (accountingMode && accountingMode !== 'double_entry' && visibleTabs.value.length === 0)) {
    void router.replace({ name: 'reports-monthly-export' })
    return
  }
  section.value = tabFromQuery(q)
}, { immediate: true })

function switchTab(v: Tab) {
  if (section.value === v) return
  router.replace({ query: { ...route.query, section: v === 'posting-rules' ? undefined : v } })
}

function tabLabel(v: Tab): string {
  return v === 'cost-centers' ? t('nav.accounting_cost_centers')
    : v === 'posting-rules' ? t('nav.accounting_rules')
    : v === 'account-roles' ? t('accounting.account_roles.title')
    : v === 'fx-rates' ? t('nav.accounting_fx_rates')
    : v === 'repo-rates' ? t('nav.accounting_repo_rates')
    : t('accounting.closing.series.title')
}
</script>

<template>
  <div>
    <div class="mb-4">
      <h1 class="text-2xl font-semibold">{{ t('nav.accounting_settings') }}</h1>
    </div>

    <div class="border-b border-neutral-200 mb-4 flex gap-1 overflow-x-auto">
      <button v-for="tt in visibleTabs" :key="tt"
        @click="switchTab(tt)"
        class="cursor-pointer px-4 py-2 text-sm border-b-2 transition whitespace-nowrap"
        :class="section === tt
          ? 'border-primary-600 text-primary-700 font-medium'
          : 'border-transparent text-neutral-600 hover:text-neutral-900'">
        {{ tabLabel(tt) }}
      </button>
    </div>

    <CostCenters          v-if="section === 'cost-centers'" embedded />
    <PostingRules         v-else-if="section === 'posting-rules'"   embedded />
    <AccountRoles         v-else-if="section === 'account-roles'"   embedded />
    <FxRateSettings       v-else-if="section === 'fx-rates'"        embedded />
    <RepoRates            v-else-if="section === 'repo-rates'"      embedded />
    <DocumentSeries       v-else-if="section === 'document-series'" embedded />
  </div>
</template>
