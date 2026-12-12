<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { btnOutline, ICONS } from '@/components/ui/buttonStyles'
import type { DocumentListFilterController } from '@/composables/useDocumentListFilters'

defineProps<{ controller: DocumentListFilterController }>()
const companyOpen = defineModel<boolean>('companyOpen', { required: true })
const { t } = useI18n()
</script>

<template>
  <div class="flex flex-wrap items-center gap-2">
    <button type="button" :class="btnOutline(controller.conditionCount.value ? 'primary' : 'neutral')"
      data-test="document-filter-open" @click="controller.openEditor()">
      <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.funnel" />
      </svg>
      {{ t('document_list_filter.open') }}
    </button>
    <button v-if="controller.canFilterCompany.value" type="button"
      :class="btnOutline(companyOpen || controller.dimension.value?.ids.length ? 'primary' : 'neutral')"
      :aria-expanded="companyOpen" data-test="document-company-filter-open" @click="companyOpen = !companyOpen">
      <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.funnel" />
      </svg>
      {{ t('document_list_filter.company_scope') }}
      <span v-if="controller.dimension.value?.ids.length" class="tabular-nums">({{ controller.dimension.value.ids.length }})</span>
    </button>
  </div>
</template>
