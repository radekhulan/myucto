<script setup lang="ts">
import { inject, ref, useId, useAttrs } from 'vue'
import { documentCompactKey } from '@/composables/useDocumentDensity'
import InfoToggle from '@/components/ui/InfoToggle.vue'

defineOptions({ inheritAttrs: false })
const compact = inject(documentCompactKey, null)
const attrs = useAttrs()
const id = useId()
const open = ref(false)
</script>

<template>
  <div v-if="compact" class="document-field-hint">
    <InfoToggle v-model="open" :controls="id" />
    <p v-show="open" :id="id" class="text-xs text-neutral-500" v-bind="{ ...attrs, class: undefined }">
      <slot />
    </p>
  </div>
  <p v-else v-bind="attrs"><slot /></p>
</template>
