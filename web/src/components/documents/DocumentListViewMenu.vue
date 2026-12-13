<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import RowActionsMenu, { type RowAction } from '@/components/ui/RowActionsMenu.vue'
import ColumnPicker from '@/components/ui/ColumnPicker.vue'
import TableColorsMenu from '@/components/ui/TableColorsMenu.vue'
import { getPagePrefs } from '@/composables/useUserPrefs'
import { DOCUMENT_WORK_MODES, documentWorkMode, type DocumentWorkMode } from '@/composables/documentAppearancePreferences'
import type { TablePrefsCtrl } from '@/composables/useTablePrefs'
import type { TableColorsCtrl } from '@/composables/useTableColors'

type ColumnPreset = { key: string; labelKey: string; visibleKeys: string[] | null; columnLabels?: boolean }
const props = defineProps<{
  page: string
  currentMode?: DocumentWorkMode
  tableMode: boolean
  ctrl: TablePrefsCtrl
  colors: TableColorsCtrl
  presets?: ColumnPreset[]
  groupByMonth: boolean
}>()
const emit = defineEmits<{ change: [mode: DocumentWorkMode]; 'toggle-grouping': [] }>()
const { t } = useI18n()
const prefs = getPagePrefs(`document-work.${props.page}`)
const mode = computed(() => props.currentMode ?? documentWorkMode(prefs.value.options?.mode))
const columnPicker = ref<InstanceType<typeof ColumnPicker> | null>(null)
const colorsMenu = ref<InstanceType<typeof TableColorsMenu> | null>(null)
const icons = { table: 'table', split: 'splitView', form: 'doc' } as const

function setGrouping(byMonth: boolean) {
  if (byMonth !== props.groupByMonth) emit('toggle-grouping')
}

const actions = computed<RowAction[]>(() => {
  const modeGroup = t('common.document_work.mode')
  const listGroup = t('common.document_work.list')
  return [
    ...DOCUMENT_WORK_MODES.map(key => ({
      key: `document-view-${key}`,
      label: t(`common.document_work.${key}`),
      icon: icons[key],
      group: modeGroup,
      checked: mode.value === key,
      run: () => emit('change', key),
    })),
    ...(props.tableMode ? [
      { key: 'list-view-monthly', label: t('invoice.view_monthly'), icon: 'calendar', group: listGroup, checked: props.groupByMonth, run: () => setGrouping(true) },
      { key: 'list-view-continuous', label: t('invoice.view_continuous'), icon: 'list', group: listGroup, checked: !props.groupByMonth, run: () => setGrouping(false) },
      { key: 'list-view-columns', label: t('common.columns'), icon: 'columns', run: () => columnPicker.value?.openPopup() },
      { key: 'list-view-colors', label: t('common.item_colors'), icon: 'colorSwatch', disabled: !props.ctrl.ready.value, run: () => colorsMenu.value?.openPopup() },
    ] satisfies RowAction[] : []),
    { key: 'document-view-settings', label: t('common.document_work.settings'), icon: 'settings', to: '/profile/display' },
  ]
})
</script>

<template>
  <div class="relative md:hidden" data-test="document-list-view-menu">
    <RowActionsMenu :actions="actions" :inline-count="0" labeled-trigger="splitView" compact-labeled-trigger
      :menu-label="t('common.document_work.mode')" />
    <ColumnPicker v-if="tableMode" ref="columnPicker" :ctrl="ctrl" :presets="presets" reorderable hide-trigger />
    <TableColorsMenu v-if="tableMode" ref="colorsMenu" :ctrl="ctrl" :colors="colors" hide-trigger />
  </div>
</template>
