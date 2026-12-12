<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { ICONS } from '@/components/ui/buttonStyles'
import type { DocumentListFilterController } from '@/composables/useDocumentListFilters'

const props = defineProps<{ controller: DocumentListFilterController, field: string }>()
const { t } = useI18n()
</script>

<template>
  <button v-if="controller.fields.includes(field)" type="button"
    class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded text-neutral-500 hover:bg-neutral-100 hover:text-primary-700 focus-visible:ring-2 focus-visible:ring-primary-500"
    :class="controller.columnHasFilter(field) ? 'bg-primary-50 text-primary-700' : ''"
    :title="t('document_list_filter.open_column', { column: t(`document_list_filter.field.${field}`) })"
    :aria-label="t('document_list_filter.open_column', { column: t(`document_list_filter.field.${field}`) })"
    :aria-pressed="controller.columnHasFilter(field)"
    data-test="document-list-column-filter" @click.stop="props.controller.openEditor(field)">
    <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.funnel" /></svg>
  </button>
</template>
