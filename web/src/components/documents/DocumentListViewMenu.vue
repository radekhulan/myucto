<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useMediaQuery } from '@vueuse/core'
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
  /** Seskupení po měsících; seznam bez seskupení (deník) prop nepošle a skupina Seznam chybí. */
  groupByMonth?: boolean
  /** Sloupce seznamu vedle formuláře. */
  workColumns?: TablePrefsCtrl
}>()
const emit = defineEmits<{ change: [mode: DocumentWorkMode]; 'toggle-grouping': [] }>()
const { t } = useI18n()
const prefs = getPagePrefs(`document-work.${props.page}`)
const mode = computed(() => props.currentMode ?? documentWorkMode(prefs.value.options?.mode))
const columnPicker = ref<InstanceType<typeof ColumnPicker> | null>(null)
const colorsMenu = ref<InstanceType<typeof TableColorsMenu> | null>(null)
const splitColumns = computed(() => props.currentMode === 'split' ? props.workColumns : undefined)
const icons = { table: 'table', split: 'splitView', form: 'doc' } as const
// Hustota mění jen tabulku; na telefonu je seznam v kartách, volba by nic neudělala.
const desktop = useMediaQuery('(min-width: 768px)')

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
    ...(props.tableMode && props.groupByMonth !== undefined ? [
      { key: 'list-view-monthly', label: t('invoice.view_monthly'), icon: 'calendar', group: listGroup, checked: props.groupByMonth, run: () => setGrouping(true) },
      { key: 'list-view-continuous', label: t('invoice.view_continuous'), icon: 'list', group: listGroup, checked: !props.groupByMonth, run: () => setGrouping(false) },
    ] satisfies RowAction[] : []),
    ...(props.tableMode ? [
      ...(desktop.value ? [
        { key: 'list-density-comfortable', label: t('common.density_comfortable'), icon: 'list', group: t('common.density'),
          checked: props.ctrl.density.value !== 'compact', run: () => props.ctrl.setDensity('comfortable') },
        { key: 'list-density-compact', label: t('common.density_compact'), icon: 'list', group: t('common.density'),
          checked: props.ctrl.density.value === 'compact', run: () => props.ctrl.setDensity('compact') },
      ] satisfies RowAction[] : []),
      { key: 'list-view-columns', label: t('common.columns'), icon: 'columns', run: () => columnPicker.value?.openPopup() },
      { key: 'list-view-colors', label: t('common.item_colors'), icon: 'colorSwatch', disabled: !props.ctrl.ready.value, run: () => colorsMenu.value?.openPopup() },
    ] satisfies RowAction[] : []),
    ...(splitColumns.value ? [
      { key: 'list-view-columns', label: t('common.columns'), icon: 'columns', run: () => columnPicker.value?.openPopup() },
    ] satisfies RowAction[] : []),
    { key: 'document-view-settings', label: t('common.document_work.settings'), icon: 'settings', to: '/profile/display' },
  ]
})
</script>

<template>
  <div class="relative" data-test="document-list-view-menu">
    <RowActionsMenu :actions="actions" :inline-count="0" labeled-trigger="splitView" compact-labeled-trigger
      :menu-label="t('common.document_work.mode')" />
    <ColumnPicker v-if="tableMode" ref="columnPicker" :ctrl="ctrl" :presets="presets" reorderable hide-trigger />
    <ColumnPicker v-else-if="splitColumns" ref="columnPicker" :ctrl="splitColumns" reorderable hide-trigger reset-label-key="common.document_work.columns_like_table" />
    <TableColorsMenu v-if="tableMode" ref="colorsMenu" :ctrl="ctrl" :colors="colors" hide-trigger />
  </div>
</template>
