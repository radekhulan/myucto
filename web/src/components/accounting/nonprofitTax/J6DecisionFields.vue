<script setup lang="ts">
import { useId } from 'vue'
import { useI18n } from 'vue-i18n'
import type { J6DecisionFactField, J6DecisionTopField } from '@/api/nonprofitTaxJ6Types'
import FieldNote from '@/components/ui/FieldNote.vue'
import RequiredMark from '@/components/ui/RequiredMark.vue'
import { formInput, formLabel, formTextarea } from '@/components/ui/formStyles'
import type { J6FormValues } from './j6DecisionForm'
import { factFieldLabel, methodLabel, regimeLabel } from './j6Labels'

/**
 * Pole rozhodnutí podle schématu titulu (fakta, právní důvod, konečný režim a způsob, odůvodnění), sdílená editorem
 * jednoho řádku a panelem rozhodnutí skupiny. Co pole nabízí a co je povinné, počítá rodič (j6DecisionForm); komponenta
 * jen vykresluje. Výchozí slot = pole rodiče za fakty (přijetí, uznatelná část), slot `cohort` = pole před odůvodněním.
 */
const props = defineProps<{
  facts: J6DecisionFactField[]
  legalBasis: J6DecisionTopField | null
  finalRegime: J6DecisionTopField | null
  finalMethod: J6DecisionTopField | null
  editable: boolean
  /** Hláška u pole podle klíče (kontrola rodiče nebo chyba serveru). */
  problem: (key: string) => string
  /** Přípustné hodnoty výběru podle schématu a vyplněného formuláře. */
  options: (field: J6DecisionFactField | J6DecisionTopField, key: string) => string[]
}>()
const values = defineModel<J6FormValues>('values', { required: true })
const { t, te } = useI18n()
const hintId = useId()
/** Častá ustanovení k našeptání, vlastní text zůstává možný. Kódy `zdp_*` sem nepatří: podle nich server určuje řádek přiznání. */
const LEGAL_BASES = ['§ 18a odst. 1 písm. a) ZDP', '§ 18a odst. 1 písm. b) ZDP', '§ 18a odst. 1 písm. d) ZDP', '§ 18a odst. 2 písm. a) ZDP', '§ 18a odst. 2 písm. b) ZDP', '§ 18a odst. 2 písm. c) ZDP', '§ 18a odst. 2 písm. d) ZDP',
  '§ 18a odst. 5 ZDP', '§ 19 odst. 1 písm. a) ZDP', '§ 19 odst. 1 písm. b) ZDP', '§ 19 odst. 1 písm. r) ZDP', '§ 19b odst. 2 písm. b) ZDP', '§ 23 odst. 4 písm. a) ZDP', '§ 24 odst. 1 ZDP', '§ 25 odst. 1 písm. i) ZDP']

function fieldLabel(key: string): string {
  return factFieldLabel(t, te, key)
}
function valueLabel(field: J6DecisionFactField | { type: string }, key: string, value: string): string {
  if (field.type === 'boolean') return t(value === 'true' ? 'nonprofitTaxJ6.yes' : 'nonprofitTaxJ6.no')
  if (key === 'income_treatment') return te('nonprofitTaxJ6.incomeTreatments.' + value) ? t('nonprofitTaxJ6.incomeTreatments.' + value) : value
  if (key === 'final_regime') return regimeLabel(t, te, value)
  if (key === 'final_method') return methodLabel(t, te, value)
  return value
}
</script>

<template>
  <div v-for="field in props.facts" :key="field.key">
    <label :class="formLabel"><span>{{ fieldLabel(field.key) }}<RequiredMark v-if="field.required" /></span>
      <select v-if="field.type === 'boolean' || field.type === 'enum'" v-model="values[field.key]" :data-test="'fact-' + field.key" :class="formInput" class="mt-1"
        :disabled="!props.editable" :aria-invalid="props.problem(field.key) ? 'true' : undefined">
        <option value="">{{ t('nonprofitTaxJ6.choose') }}</option>
        <option v-for="value in props.options(field, field.key)" :key="value" :value="value">{{ valueLabel(field, field.key, value) }}</option>
      </select>
      <textarea v-else-if="field.type === 'text'" v-model="values[field.key]" :data-test="'fact-' + field.key" rows="2" maxlength="2000" :class="formTextarea" class="mt-1"
        :disabled="!props.editable" :aria-invalid="props.problem(field.key) ? 'true' : undefined" />
      <input v-else v-model="values[field.key]" :data-test="'fact-' + field.key" inputmode="decimal" :class="formInput" class="mt-1"
        :aria-describedby="te('nonprofitTaxJ6.factHints.' + field.key) ? hintId + field.key : undefined"
        :disabled="!props.editable" :aria-invalid="props.problem(field.key) ? 'true' : undefined" />
      <FieldNote :error="props.problem(field.key)" />
    </label>
    <p v-if="te('nonprofitTaxJ6.factHints.' + field.key)" :id="hintId + field.key" class="mt-1 text-xs text-neutral-500">{{ t('nonprofitTaxJ6.factHints.' + field.key) }}</p>
  </div>

  <slot />

  <label v-if="props.legalBasis" :class="formLabel"><span>{{ t('nonprofitTaxJ6.legalBasis') }}<RequiredMark v-if="props.legalBasis.required" /></span>
    <input v-model="values.legal_basis" data-test="decision-legal-basis" :list="hintId + 'bases'" maxlength="2000" :class="formInput" class="mt-1" :disabled="!props.editable"
      :placeholder="t('nonprofitTaxJ6.legalBasisPlaceholder')" :aria-invalid="props.problem('legal_basis') ? 'true' : undefined" />
    <datalist :id="hintId + 'bases'"><option v-for="value in LEGAL_BASES" :key="value" :value="value" /></datalist>
    <FieldNote :error="props.problem('legal_basis')" />
  </label>
  <div v-if="props.finalRegime || props.finalMethod" class="grid gap-3 md:grid-cols-2">
    <label v-for="[key, field] in ([['final_regime', props.finalRegime], ['final_method', props.finalMethod]] as const).filter(([, item]) => item)" :key="key" :class="formLabel">
      <span>{{ t(key === 'final_regime' ? 'nonprofitTaxJ6.regime' : 'nonprofitTaxJ6.finalMethod') }}<RequiredMark v-if="field!.required" /></span>
      <select v-model="values[key]" :data-test="'decision-' + key" :class="formInput" class="mt-1" :disabled="!props.editable || props.options(field!, key).length === 1"
        :aria-invalid="props.problem(key) ? 'true' : undefined">
        <option value="">{{ t('nonprofitTaxJ6.choose') }}</option>
        <option v-for="value in props.options(field!, key)" :key="value" :value="value">{{ valueLabel(field!, key, value) }}</option>
      </select>
      <FieldNote :error="props.problem(key)" />
    </label>
  </div>

  <slot name="cohort" />

  <label :class="formLabel"><span>{{ t('nonprofitTaxJ6.evidence') }}<RequiredMark /></span>
    <textarea v-model="values.evidence" data-test="decision-evidence" rows="3" maxlength="2000" :class="formTextarea" class="mt-1" :disabled="!props.editable"
      :placeholder="t('nonprofitTaxJ6.evidencePlaceholder')" :aria-invalid="props.problem('evidence') ? 'true' : undefined" :aria-describedby="hintId" />
    <FieldNote :error="props.problem('evidence')" />
  </label>
  <p :id="hintId" class="text-xs text-neutral-500">{{ t('nonprofitTaxJ6.evidenceHint') }}</p>
</template>
