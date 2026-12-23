<script setup lang="ts">
import { onActivated, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { procurementApi } from '@/api/procurement'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { useSupplierStore } from '@/stores/supplier'

const { t } = useI18n()
const supplier = useSupplierStore()
const total = ref<number | null>(null)
let generation = 0
let loading = false

async function load() {
  const request = ++generation
  total.value = null
  loading = true
  try {
    const report = await procurementApi.report({ view: 'alerts', limit: 1 })
    if (request === generation) total.value = report.total
  } catch {
    if (request === generation) total.value = null
  } finally {
    if (request === generation) loading = false
  }
}

watch(() => supplier.currentSupplierId, load, { immediate: true })
onActivated(() => {
  if (!loading) void load()
})
</script>

<template>
  <RouterLink :to="{ name: 'procurement', query: { tab: 'alerts' } }" :class="btnOutlineSm(total ? 'warning' : 'neutral')">
    <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.bell" /></svg>
    {{ total === null ? t('procurement.tabs.alerts') : t('procurement.alerts_link', { count: total }) }}
  </RouterLink>
</template>
