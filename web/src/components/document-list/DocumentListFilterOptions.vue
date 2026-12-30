<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import { formInput } from '@/components/ui/formStyles'
import { DOCUMENT_LIST_FILTER_MAX_OPTIONS, type DocumentListInsights } from '@/composables/useDocumentListFilters'

const props = defineProps<{
  field: string
  modelValue: string[]
  choices?: readonly string[]
  optionLabel?: (value: string) => string
  fetchOptions: (field: string, search: string) => Promise<DocumentListInsights | undefined>
}>()
const emit = defineEmits<{ 'update:modelValue': [values: string[]] }>()
const { t } = useI18n()
const search = ref('')
const label = (value: string) => props.optionLabel?.(value) ?? value
const loaded = ref<string[] | null>(null)
const options = computed<readonly string[] | null>(() => props.choices ?? loaded.value)
const busy = ref(false)
const failed = ref(false)
const more = ref(false)
let version = 0
watch(() => props.field, () => { version++; search.value = ''; loaded.value = null; busy.value = false; failed.value = false; more.value = false })
onBeforeUnmount(() => { version++ })

async function load() {
  const attempt = ++version
  busy.value = true
  failed.value = false
  try {
    const result = await props.fetchOptions(props.field, search.value.trim())
    if (attempt !== version) return
    loaded.value = (result?.options ?? []).filter(Boolean)
    more.value = result?.more_options ?? false
  } catch {
    if (attempt === version) { loaded.value = null; failed.value = true }
  } finally {
    if (attempt === version) busy.value = false
  }
}
function toggle(value: string) {
  if (props.modelValue.includes(value)) emit('update:modelValue', props.modelValue.filter(item => item !== value))
  else if (props.modelValue.length < DOCUMENT_LIST_FILTER_MAX_OPTIONS) emit('update:modelValue', [...props.modelValue, value])
}
</script>

<template>
  <div class="min-w-0 space-y-2" :aria-busy="busy" data-test="document-filter-options">
    <div v-if="modelValue.length" class="flex flex-wrap gap-1" :aria-label="t('document_list_filter.selected_values')">
      <button v-for="entry in modelValue" :key="entry" type="button"
        class="inline-flex max-w-full items-center gap-1 rounded bg-primary-50 px-2 py-1 text-xs text-primary-700 hover:bg-primary-100"
        :aria-label="t('document_list_filter.remove_value', { value: label(entry) })" @click="toggle(entry)">
        <span class="min-w-0 break-all">{{ label(entry) }}</span>
        <svg class="h-3 w-3 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
      </button>
    </div>
    <div v-if="!choices" class="flex flex-wrap gap-2">
      <input v-model="search" type="search" maxlength="120" :class="formInput"
        class="outline-none focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 sm:w-auto sm:flex-1"
        :aria-label="t('document_list_filter.option_search')" :placeholder="t('document_list_filter.option_search')" @keydown.enter.prevent="load" />
      <button type="button" :class="btnOutline('neutral')" class="w-full justify-center whitespace-nowrap sm:w-auto" :disabled="busy" @click="load">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.search" /></svg>
        {{ busy ? t('document_list_filter.loading') : t('document_list_filter.load_values') }}
      </button>
    </div>
    <p v-if="failed" role="alert" class="text-sm text-danger-700">{{ t('document_list_filter.values_failed') }}</p>
    <ul v-else-if="options?.length" class="max-h-40 divide-y divide-neutral-100 overflow-y-auto rounded-md border border-neutral-200 bg-surface">
      <li v-for="entry in options" :key="entry">
        <label class="flex min-h-9 cursor-pointer items-start gap-2 px-2.5 py-2 text-sm hover:bg-neutral-50">
          <input type="checkbox" class="mt-0.5 shrink-0 rounded border-neutral-300" :checked="modelValue.includes(entry)"
            :disabled="!modelValue.includes(entry) && modelValue.length >= DOCUMENT_LIST_FILTER_MAX_OPTIONS" @change="toggle(entry)" />
          <span class="min-w-0 break-all">{{ label(entry) }}</span>
        </label>
      </li>
    </ul>
    <p v-else-if="options" role="status" class="text-sm text-neutral-500">{{ t('document_list_filter.no_values') }}</p>
    <p v-if="more" class="text-xs text-neutral-500">{{ t('document_list_filter.more_values') }}</p>
  </div>
</template>
