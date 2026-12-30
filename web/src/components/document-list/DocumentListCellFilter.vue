<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import { formSubBox } from '@/components/ui/formStyles'
import Modal from '@/components/ui/Modal.vue'
import type { DocumentListFilterController } from '@/composables/useDocumentListFilters'
import { documentFilterValueLabel } from '@/utils/documentListFilterChoices'

const props = defineProps<{ controller: DocumentListFilterController, field: string, value: string | number | null | undefined }>()
const { t } = useI18n()
const open = ref(false)
const failed = ref(false)
function show() { failed.value = false; open.value = true }
function filter(exclude: boolean) {
  failed.value = !props.controller.filterCell(props.field, props.value, exclude)
  if (!failed.value) open.value = false
}
</script>

<template>
  <span class="inline-flex max-w-full min-w-0 items-center gap-1" @contextmenu.stop.prevent="show">
    <span class="min-w-0"><slot /></span>
    <button type="button" class="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded text-neutral-500 hover:bg-neutral-100 focus-visible:ring-2 focus-visible:ring-primary-500"
      :title="t('document_list_filter.cell')" :aria-label="t('document_list_filter.cell')" data-test="document-list-cell-filter" @click.stop="show">
      <svg class="h-3 w-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.funnel" /></svg>
    </button>
  </span>
  <Modal v-if="open" :title="t('document_list_filter.cell')" width-class="max-w-sm" @close="open = false">
    <dl :class="formSubBox" class="min-w-0">
      <dt class="text-xs font-medium text-neutral-500">{{ t(`document_list_filter.field.${field}`) }}</dt>
      <dd class="break-words text-sm">{{ value == null || value === '' ? t('document_list_filter.op.empty') : documentFilterValueLabel(t, controller.agenda, field, String(value)) }}</dd>
    </dl>
    <p v-if="failed" role="alert" class="mt-2 text-sm text-danger-700">{{ t('document_list_filter.cell_failed') }}</p>
    <template #footer>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" :class="btnOutline('primary')" class="w-full justify-center sm:w-auto" data-test="document-list-cell-include" @click="filter(false)">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.funnel" /></svg>
          {{ t('document_list_filter.include_value') }}
        </button>
        <button type="button" :class="btnOutline('neutral')" class="w-full justify-center sm:w-auto" data-test="document-list-cell-exclude" @click="filter(true)">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
          {{ t('document_list_filter.exclude_value') }}
        </button>
      </div>
    </template>
  </Modal>
</template>
