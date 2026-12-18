<script setup lang="ts">
import { ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import InvoiceEditor from './InvoiceEditor.vue'

/**
 * Routa editoru přijaté faktury (nová i úprava). Přechod z editoru jednoho dokladu do
 * editoru jiného (Po uložení otevřít další doklad) by router obsloužil touž instancí
 * a editor by zůstal u starého dokladu, proto se při změně ID mezi dvěma doklady
 * editor připojí znovu. Přechod z nového dokladu na uložený (import ISDOC) instanci
 * zachovává jako dřív.
 */
const route = useRoute()
const generation = ref(0)
watch(() => route.params.id, (next, previous) => {
  if (route.name === 'purchase-invoice-edit' && previous && next && next !== previous) generation.value++
})
watch(() => route.query.copy_from, (next, previous) => {
  if (route.name === 'purchase-invoice-new' && next !== previous) generation.value++
})
</script>

<template>
  <InvoiceEditor :key="generation" />
</template>
