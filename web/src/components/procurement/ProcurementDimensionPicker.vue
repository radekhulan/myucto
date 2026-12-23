<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { btnIconSm, ICONS } from '@/components/ui/buttonStyles'
import type { ProcurementLookups } from '@/api/procurement'
import { dimensionLabel } from '@/pages/procurement/procurementModel'

const props = defineProps<{ dimensions: ProcurementLookups['dimensions'] }>()
const model = defineModel<number[]>({ required: true })
const { t } = useI18n()
const options = computed(() => {
  const usedTypes = new Set(props.dimensions.filter(item => model.value.includes(item.id)).map(item => item.type_id))
  return props.dimensions.filter(item => !usedTypes.has(item.type_id) && !model.value.includes(item.id))
    .map(item => ({ value: item.id, label: `${item.code} ${item.name}`, secondary: item.type_name }))
})

function add(id: number | null) {
  if (id !== null && !model.value.includes(id)) model.value = [...model.value, id]
}
</script>

<template>
  <div class="grid min-w-0 content-start gap-1 text-sm">
    <span class="font-medium text-neutral-700">{{ t('procurement.fields.dimensions') }}</span>
    <SearchableSelect v-if="options.length" :model-value="null" :options="options"
      :aria-label="t('procurement.fields.dimensions')" :placeholder="t('procurement.fields.add_dimension')"
      :no-results-label="t('common.empty_state.filtered_title')" @update:model-value="add" />
    <ul v-if="model.length" class="flex flex-wrap gap-1.5">
      <li v-for="id in model" :key="id" class="inline-flex max-w-full items-center gap-1 rounded bg-neutral-100 pl-2">
        <span>{{ dimensionLabel(dimensions, id) }}</span>
        <button type="button" :class="btnIconSm('neutral')"
          :aria-label="t('procurement.fields.remove_dimension', { label: dimensionLabel(dimensions, id) })"
          :title="t('procurement.fields.remove_dimension', { label: dimensionLabel(dimensions, id) })"
          @click="model = model.filter(value => value !== id)">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
        </button>
      </li>
    </ul>
  </div>
</template>
