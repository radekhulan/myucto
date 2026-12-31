<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import RowActionsMenu, { type RowAction } from '@/components/ui/RowActionsMenu.vue'
import ColumnPicker from '@/components/ui/ColumnPicker.vue'
import { getPagePrefs } from '@/composables/useUserPrefs'
import { DOCUMENT_WORK_MODES, documentWorkMode, type DocumentWorkMode } from '@/composables/documentAppearancePreferences'
import type { TablePrefsCtrl } from '@/composables/useTablePrefs'

const props = defineProps<{
  page: string
  compactTrigger?: boolean
  currentMode?: DocumentWorkMode
  /** Vzhled formuláře dokladu (klasický / kompaktní); bez něj menu nabízí jen režim práce. */
  appearance?: TablePrefsCtrl
  /** Volba a pořadí sloupců tabulky; nabízí se jen v tabulkovém režimu. */
  columns?: TablePrefsCtrl
  tableMode?: boolean
  /** Sloupce seznamu vedle formuláře. */
  workColumns?: TablePrefsCtrl
}>()
const emit = defineEmits<{ change: [mode: DocumentWorkMode] }>()
const { t } = useI18n()
const prefs = getPagePrefs(`document-work.${props.page}`)
const mode = computed(() => props.currentMode ?? documentWorkMode(prefs.value.options?.mode))
const icons = { table: 'table', split: 'splitView', form: 'doc' } as const
const columnPicker = ref<InstanceType<typeof ColumnPicker> | null>(null)
const inSplit = computed(() => props.currentMode === 'split')
const columnsCtrl = computed(() => inSplit.value ? props.workColumns : props.tableMode !== false ? props.columns : undefined)
const actions = computed<RowAction[]>(() => {
  const appearance = props.appearance
  const modeGroup = appearance ? t('common.document_work.mode') : undefined
  const appearanceGroup = t('common.document_appearance_short')
  return [
    ...DOCUMENT_WORK_MODES.map(key => ({
      key: `document-view-${key}`,
      label: t(`common.document_work.${key}`),
      icon: icons[key],
      group: modeGroup,
      checked: mode.value === key,
      run: () => emit('change', key),
    })),
    ...(appearance ? [
      { key: 'document-appearance-classic', label: t('common.document_appearance_classic'), icon: 'list', group: appearanceGroup,
        checked: appearance.density.value !== 'compact', run: () => appearance.setDensity('comfortable') },
      { key: 'document-appearance-compact', label: t('common.density_compact'), icon: 'list', group: appearanceGroup,
        checked: appearance.density.value === 'compact', run: () => appearance.setDensity('compact') },
    ] satisfies RowAction[] : []),
    ...(columnsCtrl.value ? [
      { key: 'list-view-columns', label: t('common.columns'), icon: 'columns', run: () => columnPicker.value?.openPopup() },
    ] satisfies RowAction[] : []),
    { key: 'document-view-settings', label: t('common.document_work.settings'), icon: 'settings', to: '/profile/display' },
  ]
})

</script>

<template>
  <div class="relative">
    <RowActionsMenu :actions="actions" :inline-count="0" labeled-trigger="splitView"
      :compact-labeled-trigger="compactTrigger"
      :menu-label="t('common.document_work.mode')" data-test="document-view-menu" />
    <ColumnPicker v-if="columnsCtrl" :key="String(inSplit)" ref="columnPicker" :ctrl="columnsCtrl" reorderable hide-trigger
      :reset-label-key="inSplit ? 'common.document_work.columns_like_table' : undefined" />
  </div>
</template>
