<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { ICONS, btnOutlineSm } from '@/components/ui/buttonStyles'

defineProps<{ accountCode?: string | null; itemId?: number }>()
const emit = defineEmits<{ open: [] }>()
const { t } = useI18n()
</script>

<template>
  <div class="mt-1 font-sans">
    <RouterLink v-if="itemId" :to="{ name: 'other-item-detail', params: { id: itemId } }"
      :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']">
      <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
      {{ t('accounting.saldo_settle.residual_eur_view') }}
    </RouterLink>
    <button v-else type="button" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" data-test="journal-adopt-eur" @click="emit('open')">
      <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
      {{ t('accounting.saldo_settle.residual_eur_open', { account: accountCode }) }}
    </button>
  </div>
</template>
