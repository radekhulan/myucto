<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import TaxDateInput from './TaxDateInput.vue'
import { btnOutline } from '@/components/ui/buttonStyles'
import { itemKey } from '@/utils/itemKey'
import { formatMoney } from '@/composables/useFormat'

type Claim = { starts_on: string; ends_on: string; entitlement: number; used_before: number; applied: number; remaining?: number }
type Controller = { name: string; country: string; identifier: string; expenses: number }
const props = defineProps<{ start: string; end: string; rndAmount: number; educationAmount: number; lines?: { line: string | number; value: number }[]; unreadableDates: Set<string> }>()
const emit = defineEmits<{ apply: [kind: 'rnd' | 'education', amount: number] }>()
const rnd = defineModel<Claim[]>('rnd', { required: true })
const education = defineModel<Claim[]>('education', { required: true })
const group = defineModel<Controller[]>('group', { required: true })
const { t } = useI18n()
const newForm = computed(() => props.start >= '2026-01-01')
const sections = computed(() => (['rnd', 'education'] as const).map(kind => {
  const rows = kind === 'rnd' ? rnd.value : education.value
  return { kind, rows, line: computedLine(kind), sum: rows.reduce((v, r) => v + Number(r.applied), 0), amount: kind === 'rnd' ? props.rndAmount : props.educationAmount }
}))
// Tabulka F se páruje s vypočteným řádkem, ten bývá nižší než zadaná částka, když nestačí základ daně.
function computedLine(kind: 'rnd' | 'education'): number | null {
  const value = props.lines?.find(l => Number(l.line) === (kind === 'rnd' ? 242 : 243))?.value
  return value === undefined ? null : Number(value)
}
function add(rows: Claim[], amount: number) {
  const first = !rows.length
  rows.push({ starts_on: first ? props.start : '', ends_on: first ? props.end : '', entitlement: first ? amount : 0, used_before: 0, applied: first ? amount : 0 })
}
const balance = (row: Claim) => row.entitlement - row.used_before - row.applied
const fields = ['entitlement', 'used_before', 'applied'] as const
</script>

<template>
  <details class="mt-4 rounded-lg border border-neutral-200 p-3" data-testid="dppo-deductions">
    <summary class="cursor-pointer text-sm font-medium">{{ t('taxReturn.tableF.title') }}</summary>
    <p class="mt-2 text-xs text-neutral-500">{{ t('taxReturn.tableF.help') }}</p>
    <section v-for="part in sections" :key="part.kind" class="mt-4 border-t border-neutral-200 pt-3 space-y-3">
      <h4 class="text-sm font-semibold">{{ t('taxReturn.' + part.kind + '_deduction') }}</h4>
      <div v-for="(row, index) in part.rows" :key="itemKey(row)" class="space-y-2 bg-neutral-50 rounded-lg p-3 text-xs">
        <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-5">
          <label>{{ t('taxReturn.tableF.start') }}<TaxDateInput v-model="row.starts_on" :unreadable="unreadableDates" class="form-input" /></label>
          <label>{{ t('taxReturn.tableF.end') }}<TaxDateInput v-model="row.ends_on" :unreadable="unreadableDates" class="form-input" /></label>
          <label v-for="field in fields" :key="field">{{ t('taxReturn.tableF.' + field) }}
            <input v-model.number="row[field]" type="number" step="1" min="0" class="form-input w-full" :data-field="field" @input="row.remaining = undefined" />
          </label>
        </div>
        <div class="flex items-center gap-3 flex-wrap">
          <span :class="balance(row) < 0 ? 'text-danger-600' : 'text-neutral-600'">{{ t('taxReturn.tableF.carry') }} {{ formatMoney(row.remaining === 0 ? 0 : balance(row)) }}</span>
          <label v-if="balance(row) > 0" class="flex items-center gap-2">
            <input type="checkbox" :checked="row.remaining === 0" @change="row.remaining = row.remaining === 0 ? undefined : 0" />
            {{ t('taxReturn.tableF.expired') }}
          </label>
          <button type="button" class="ml-auto text-danger-600" @click="part.rows.splice(index, 1)">{{ t('taxReturn.tableF.remove') }}</button>
        </div>
      </div>
      <div class="flex items-center gap-3 flex-wrap">
        <button type="button" :class="btnOutline('neutral')" :disabled="part.rows.length >= (newForm ? 6 : 4)" @click="add(part.rows, part.amount)">{{ t('taxReturn.tableF.add') }}</button>
        <template v-if="part.rows.length">
          <span class="text-sm">{{ t('taxReturn.tableF.used') }} {{ formatMoney(part.sum) }}</span>
          <button v-if="part.sum !== part.amount" type="button" :class="btnOutline('primary')" @click="emit('apply', part.kind, part.sum)">{{ t('taxReturn.tableF.apply') }}</button>
        </template>
      </div>
      <p v-if="part.rows.length && part.sum === part.amount && part.line !== null && part.line !== part.sum" class="text-xs text-warning-700" :data-testid="'table-f-line-' + part.kind">
        {{ t('taxReturn.tableF.lineDiffers', { line: part.kind === 'rnd' ? 242 : 243, amount: formatMoney(part.line) }) }}
      </p>
    </section>
    <section v-if="newForm || group.length" class="mt-4 border-t border-neutral-200 pt-3 space-y-3">
      <h4 class="text-sm font-semibold">{{ t('taxReturn.tableF.group') }}</h4>
      <p class="text-xs text-neutral-500">{{ t('taxReturn.tableF.groupHelp') }}</p>
      <div v-for="(company, index) in group" :key="index" class="grid gap-2 text-xs sm:grid-cols-2 lg:grid-cols-4">
        <label>{{ t('taxReturn.tableF.name') }}<input v-model.trim="company.name" class="form-input w-full" maxlength="255" /></label>
        <label>{{ t('taxReturn.tableF.identifier') }}<input v-model.trim="company.identifier" type="text" inputmode="numeric" maxlength="20" class="form-input w-full" /></label>
        <label>{{ t('taxReturn.tableF.country') }}<input v-model.trim="company.country" class="form-input uppercase w-full" maxlength="2" /></label>
        <label>{{ t('taxReturn.tableF.expenses') }}<input v-model.number="company.expenses" type="number" min="0" max="50000000" step="1" class="form-input w-full" /></label>
        <button type="button" class="text-danger-600 justify-self-start" @click="group.splice(index, 1)">{{ t('taxReturn.tableF.remove') }}</button>
      </div>
      <button v-if="newForm" type="button" :class="btnOutline('neutral')" @click="group.push({ name: '', identifier: '', country: 'CZ', expenses: 0 })">{{ t('taxReturn.tableF.addCompany') }}</button>
    </section>
  </details>
</template>
