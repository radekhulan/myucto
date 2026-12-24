<script setup lang="ts">
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useSupplierStore } from '@/stores/supplier'
import { useAuthStore } from '@/stores/auth'
import { reportYearFromQuery } from '@/composables/useReportPeriodQuery'
import NonprofitDppoWorkspace from '@/components/accounting/nonprofitDppo/NonprofitDppoWorkspace.vue'
const supplier = useSupplierStore(), auth = useAuthStore(), route = useRoute(), router = useRouter()
// Odkaz z daňového posouzení J6 předvybere jeho období (?period=ID).
const initialPeriod = computed(() => Number(route.query.period) || 0)
// Odkaz z daně z příjmů bez známého období nese jen účetní rok (?year=); na období ho převede plocha po načtení seznamu.
const initialYear = computed(() => reportYearFromQuery(route.query.year) ?? 0)
const id = computed(() => Number(supplier.currentSupplierId))
// Vybrané období se drží v adrese, aby další proklik na jiné (i dřív otevřené) období změnu poznal.
function syncPeriod(period: number) {
  const { year, ...query } = route.query
  if (Number(query.period) !== period || year !== undefined) void router.replace({ query: { ...query, period: String(period) } })
}
const canManage = computed(() => Boolean(auth.user && auth.csrfToken && auth.can('accounting.periods.close', 'write')))
const canEditReturn = computed(() => Boolean(auth.user && auth.csrfToken && auth.can('reports', 'write')))
const canWriteAccounting = computed(() => auth.can('accounting', 'write'))
const canReadReports = computed(() => auth.can('reports', 'read'))
const canCreatePeriod = computed(() => auth.can('accounting.periods.manage', 'write'))
</script>
<template><NonprofitDppoWorkspace v-if="id" :key="id" :supplier="id" :can-manage="canManage" :can-edit-return="canEditReturn" :can-write-accounting="canWriteAccounting" :can-read-reports="canReadReports" :can-create-period="canCreatePeriod" :initial-period="initialPeriod" :initial-year="initialYear" @period="syncPeriod" /></template>
