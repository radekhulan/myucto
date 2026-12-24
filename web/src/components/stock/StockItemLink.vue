<script setup lang="ts">
// Popis položky dokladu s proklikem na skladovou kartu. Bez karty, bez práva ke skladu
// nebo s vypnutým skladem zůstane obyčejným textem (s `linkOnly` nezůstane nic).
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'

const props = defineProps<{
  itemId: number | null | undefined
  /** Rozepsaný doklad: kartu otevřít vedle, aby se neuložený obsah neztratil. */
  newTab?: boolean
  linkOnly?: boolean
}>()
const emit = defineEmits<{ open: [] }>()
const auth = useAuthStore()
const suppliers = useSupplierStore()
const visible = computed(() => props.itemId != null && suppliers.currentSupplier?.stock_enabled === true && auth.hasCommercialFeatures && !auth.stockModuleDisabled && auth.canRead('stock'))
</script>

<template>
  <RouterLink v-if="visible" :to="`/stock/items/${itemId}`" :target="newTab ? '_blank' : undefined" class="text-primary-700 hover:underline"
    @click="emit('open')" @auxclick="emit('open')"><slot /></RouterLink>
  <slot v-else-if="!linkOnly" />
</template>
