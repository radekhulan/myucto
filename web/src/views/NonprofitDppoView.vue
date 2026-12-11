<script setup lang="ts">
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useSupplierStore } from '@/stores/supplier'
import { useAuthStore } from '@/stores/auth'
import NonprofitDppoWorkspace from '@/components/accounting/nonprofitDppo/NonprofitDppoWorkspace.vue'
const supplier = useSupplierStore(), auth = useAuthStore(), route = useRoute(), router = useRouter()
// Odkaz z daňového posouzení J6 předvybere jeho období (?period=ID).
const initialPeriod = computed(() => Number(route.query.period) || 0)
const id = computed(() => Number(supplier.currentSupplierId))
// Vybrané období se drží v adrese, aby další proklik na jiné (i dřív otevřené) období změnu poznal.
function syncPeriod(period: number) {
  if (Number(route.query.period) !== period) void router.replace({ query: { ...route.query, period: String(period) } })
}
const canManage = computed(() => Boolean(auth.user && auth.csrfToken && auth.can('accounting.periods.close', 'write')))
const canEditReturn = computed(() => Boolean(auth.user && auth.csrfToken && auth.can('reports', 'write')))
</script>
<template><NonprofitDppoWorkspace v-if="id" :key="id" :supplier="id" :can-manage="canManage" :can-edit-return="canEditReturn" :initial-period="initialPeriod" @period="syncPeriod" /></template>
