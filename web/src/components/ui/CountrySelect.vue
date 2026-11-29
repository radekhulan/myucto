<script setup lang="ts">
import { computed, onMounted, ref, useAttrs } from 'vue'
import { useI18n } from 'vue-i18n'
import type { Country } from '@/api/codebooks'
import { loadCountries } from '@/composables/useCountries'
import SearchableSelect from './SearchableSelect.vue'

defineOptions({ inheritAttrs: false })

const props = withDefaults(defineProps<{
  modelValue: string
  disabled?: boolean
  clearable?: boolean
  required?: boolean
  accent?: 'primary' | 'payroll'
  /**
   * Nabízet jen členské státy EU. Pro režimy, které mimo Unii nedávají smysl
   * (OSS — daň se přiznává ve státě spotřeby, a ten je vždy členský stát).
   * Už uložený neunijní kód se v nabídce ponechá, ať ho uživatel vidí a může
   * ho opravit — jinak by pole vypadalo prázdné, přestože v datech hodnota je.
   */
  euOnly?: boolean
  additionalOptions?: { value: string; label: string; secondary: string }[]
}>(), {
  disabled: false,
  clearable: true,
  required: false,
  accent: 'primary',
  euOnly: false,
})

const emit = defineEmits<{
  'update:modelValue': [value: string]
}>()

const attrs = useAttrs()
const { locale, t } = useI18n()
const countries = ref<Country[]>([])
const loading = ref(true)
const loadFailed = ref(false)
const selection = computed<string | null>({
  get: () => props.modelValue || null,
  set: value => emit('update:modelValue', value ?? ''),
})
const fallbackSelection = computed({
  get: () => props.modelValue,
  set: (value: string) =>
    emit('update:modelValue', value.trim().toUpperCase().slice(0, 2)),
})
const visibleCountries = computed(() => props.euOnly
  ? countries.value.filter(country => country.is_eu || country.iso2 === props.modelValue)
  : countries.value)
/**
 * Krátké názvy států tam, kde číselník vede formální.
 *
 * Číselník zemí má u Česka z první instalace „Česká republika", zbytek
 * aplikace (číselníky ČSSZ, dimenze, ISO/ČSÚ) ale „Česko" — a hledání „Česko"
 * pak v tomhle výběru nenašlo nic. V datech se název nemění (tiskne se na
 * dokladech), sjednocuje se jen nabídka; formální název zůstává dohledatelný
 * přes klíčová slova.
 */
const SHORT_NAMES: Record<string, { cs: string, en: string }> = {
  CZ: { cs: 'Česko', en: 'Czechia' },
}

const options = computed(() => {
  const additional = props.additionalOptions ?? []
  const codebook = visibleCountries.value
    .filter(country => !additional.some(option => option.value === country.iso2))
    .map((country) => {
      const official = locale.value === 'en' ? country.name_en : country.name_cs
      const short = SHORT_NAMES[country.iso2]?.[locale.value === 'en' ? 'en' : 'cs']
      return {
        value: country.iso2,
        label: short ?? official,
        secondary: `${country.iso2} · ${country.iso3}`,
        keywords: [official, country.name_cs, country.name_en, short ?? '']
          .filter(name => name !== '')
          .join(' '),
      }
    })
  return [...codebook, ...additional]
})

onMounted(async () => {
  loading.value = true
  loadFailed.value = false
  try {
    countries.value = await loadCountries()
  } catch {
    countries.value = []
    loadFailed.value = true
  } finally {
    loading.value = false
  }
})
</script>

<template>
  <div>
    <SearchableSelect
      v-if="!loadFailed"
      v-bind="attrs"
      v-model="selection"
      :options="options"
      :placeholder="t('common.country_placeholder')"
      :no-results-label="t('common.no_results')"
      :clearable="clearable && !required"
      :disabled="disabled || loading"
      :required="required"
      :accent="accent"
      :aria-label="t('common.country')"
    />
    <template v-else>
      <input
        v-bind="attrs"
        v-model="fallbackSelection"
        type="text"
        maxlength="2"
        autocomplete="country"
        class="h-10 w-full rounded-md border border-warning-400 bg-surface px-3 text-sm uppercase text-neutral-900 focus:border-payroll-500 focus:outline-none focus:ring-2 focus:ring-payroll-500/20"
        :disabled="disabled"
        :required="required"
        :aria-label="t('common.country')"
      >
      <p class="mt-1 text-xs text-warning-700" role="alert">
        {{ t('common.country_load_failed') }}
        {{ t('common.country_manual_fallback') }}
      </p>
    </template>
  </div>
</template>
