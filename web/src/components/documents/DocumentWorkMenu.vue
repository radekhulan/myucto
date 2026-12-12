<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import RowActionsMenu, { type RowAction } from '@/components/ui/RowActionsMenu.vue'
import { getPagePrefs } from '@/composables/useUserPrefs'
import { DOCUMENT_WORK_MODES, documentWorkMode, type DocumentWorkMode } from '@/composables/documentAppearancePreferences'

const props = defineProps<{ page: string; compactTrigger?: boolean; currentMode?: DocumentWorkMode }>()
const emit = defineEmits<{ change: [mode: DocumentWorkMode] }>()
const { t } = useI18n()
const prefs = getPagePrefs(`document-work.${props.page}`)
const mode = computed(() => props.currentMode ?? documentWorkMode(prefs.value.options?.mode))
const icons = { table: 'table', split: 'splitView', form: 'doc' } as const
const actions = computed<RowAction[]>(() => [
  ...DOCUMENT_WORK_MODES.map(key => ({
    key: `document-view-${key}`,
    label: t(`common.document_work.${key}`),
    icon: icons[key],
    checked: mode.value === key,
    run: () => emit('change', key),
  })),
  { key: 'document-view-settings', label: t('common.document_work.settings'), icon: 'settings', to: '/profile/display' },
])

</script>

<template>
  <RowActionsMenu :actions="actions" :inline-count="0" labeled-trigger="splitView"
    :compact-labeled-trigger="compactTrigger"
    :menu-label="t('common.document_work.mode')" data-test="document-view-menu" />
</template>
