<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { ICONS, btnIconSm } from '@/components/ui/buttonStyles'

const emit = defineEmits<{ dismiss: [] }>()
const { t } = useI18n()
</script>

<template>
  <button type="button" :class="[btnIconSm('neutral'), 'ml-auto shrink-0']"
    :title="t('common.close')" :aria-label="t('common.close')" data-test="document-tip-dismiss"
    @click="emit('dismiss')">
    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
  </button>
</template>
