<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { numberSeriesApi, type NumberSeriesOption, type NumberSeriesOptions, type NumberSeriesScope } from '@/api/numberSeries'
import { numberSeriesLabel } from '@/utils/numberSeries'

/**
 * Výběr číselné řady v hlavičce dokladu. Ukáže se jen tehdy, když má druh dokladu
 * víc řad; firma s jedinou řadou editor nevidí změněný. `modelValue` null = bez volby
 * (při vystavení výchozí řada pokladny nebo druhu) — tu ukazuje jako předvybranou, ale
 * do dokladu ji nezapisuje, dokud ji uživatel nezmění.
 *
 * Výchozí řadu uživatele (`user_default_id`) server při přidělení čísla nezná (doklady
 * z API, mobilu a automatů ji nedostanou), proto ji editor zapíše do dokladu výslovně.
 * Náhled čísla i vystavení pak jdou stejnou řadou, jakou uživatel vidí. Vypnuté
 * `applyUserDefault` (např. zjednodušený doklad s vlastní řadou) předvolbu vrátí.
 */
const props = withDefaults(defineProps<{
  scope: NumberSeriesScope
  modelValue: number | null | undefined
  disabled?: boolean
  applyUserDefault?: boolean
}>(), { applyUserDefault: true })
const emit = defineEmits<{
  (e: 'update:modelValue', v: number | null): void
  /** Právě vybraná řada (i předvybraná výchozí); null, když druh dokladu má jedinou řadu. */
  (e: 'option', v: NumberSeriesOption | null): void
}>()

const { t } = useI18n()
const options = ref<NumberSeriesOptions | null>(null)
/** Rozsah, ke kterému patří načtené `options` (po změně druhu platí staré až do načtení). */
const optionsScope = ref<string | null>(null)
/** Řada, kterou editor zapsal sám jako výchozí řadu uživatele. */
const autoApplied = ref<number | null>(null)

const scopeKey = computed(() => JSON.stringify(props.scope))

async function load() {
  const key = scopeKey.value
  let loadedOptions: NumberSeriesOptions | null
  try {
    loadedOptions = await numberSeriesApi.options(props.scope)
  } catch {
    loadedOptions = null
  }
  if (key !== scopeKey.value) return
  options.value = loadedOptions
  optionsScope.value = key
}
watch(scopeKey, load, { immediate: true })

const selected = computed<number | null>(() => props.modelValue ?? options.value?.default_id ?? null)

watch([selected, options], () => {
  emit('option', options.value?.multiple ? options.value.series.find(x => x.id === selected.value) ?? null : null)
}, { immediate: true })

watch([() => props.modelValue, options, optionsScope, () => props.applyUserDefault, () => props.disabled], () => {
  if (props.disabled || optionsScope.value !== scopeKey.value) return
  if (!props.applyUserDefault) {
    if (autoApplied.value !== null && props.modelValue === autoApplied.value) {
      autoApplied.value = null
      emit('update:modelValue', null)
    }
    return
  }
  const userDefault = options.value?.multiple ? options.value.user_default_id ?? null : null
  if (props.modelValue == null && userDefault !== null) {
    autoApplied.value = userDefault
    emit('update:modelValue', userDefault)
  }
}, { immediate: true })

function onChange(e: Event) {
  const v = Number((e.target as HTMLSelectElement).value)
  autoApplied.value = null
  emit('update:modelValue', v > 0 ? v : null)
}
</script>

<template>
  <div v-if="options?.multiple">
    <label class="block text-xs font-medium text-neutral-700 mb-1">{{ t('number_series.select_label') }}</label>
    <select :value="selected ?? ''" :disabled="disabled" @change="onChange"
      class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm bg-surface disabled:bg-neutral-50">
      <option v-for="s in options.series" :key="s.id" :value="s.id">
        {{ numberSeriesLabel(t, { doc_kind: options.kind, name: s.name, label: s.label, storage: s.storage }) }}
        ({{ s.template.replace('{PREFIX}', s.prefix ?? '') }})
      </option>
    </select>
  </div>
</template>
