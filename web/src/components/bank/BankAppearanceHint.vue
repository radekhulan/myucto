<script setup lang="ts">
import { inject, ref, useId } from 'vue'
import InfoToggle from '@/components/ui/InfoToggle.vue'
import { bankAppearanceKey } from './bankAppearance'

defineOptions({ inheritAttrs: false })
const appearance = inject(bankAppearanceKey, null)
const helpOpen = ref(false)
const helpId = useId()
</script>

<template>
  <div v-if="appearance?.density.value === 'compact'" class="bank-appearance-hint">
    <InfoToggle v-model="helpOpen" :controls="helpId" />
    <p v-show="helpOpen" :id="helpId" class="text-xs text-neutral-500"><slot /></p>
  </div>
  <p v-else v-bind="$attrs"><slot /></p>
</template>
