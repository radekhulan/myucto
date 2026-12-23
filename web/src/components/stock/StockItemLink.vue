<script setup lang="ts">
// Popis položky dokladu s proklikem na skladovou kartu. Bez karty, bez práva ke skladu
// nebo s vypnutým skladem zůstane obyčejným textem.
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'

const props = defineProps<{ itemId: number | null | undefined }>()
const auth = useAuthStore()
const suppliers = useSupplierStore()
const visible = computed(() => props.itemId != null && suppliers.currentSupplier?.stock_enabled === true && auth.canRead('stock'))
</script>

<template>
  <RouterLink v-if="visible" :to="`/stock/items/${itemId}`" class="text-primary-700 hover:underline"><slot /></RouterLink>
  <slot v-else />
</template>
