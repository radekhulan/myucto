<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import CountrySelect from '@/components/ui/CountrySelect.vue'
import TaxAmountInput from '@/components/tax/TaxAmountInput.vue'
import { btnOutline } from '@/components/ui/buttonStyles'
import { formatMoney } from '@/composables/useFormat'

type Exempt = { country: string; text: string; amount: number }
type State = { country: string; tax: number; income: number; expenses: number }
type Separate = { country: string; text: string; amount: number; acquisition_cost: number; foreign_tax: number }
const props = defineProps<{
  line130: number
  /** Stálý klíč řádku: po odebrání by jinak v sousedním poli zůstal cizí nečitelný text. */
  itemKey: (row: object) => number
  rowError: (list: string, row: Record<string, unknown>, field: string) => string
  fullError?: string
}>()
const emit = defineEmits<{ line130: [amount: number]; unreadable: [row: Record<string, unknown> | null, field: string, unreadable: boolean] }>()
const exempt = defineModel<Exempt[]>('exempt', { required: true })
const states = defineModel<State[]>('states', { required: true })
const separate = defineModel<Separate[]>('separate', { required: true })
const full = defineModel<number>('full', { required: true })
const { t } = useI18n()
const filled = computed(() => exempt.value.length + states.value.length + separate.value.length > 0 || Number(full.value) > 0)
const separateSum = computed(() => separate.value.reduce((sum, row) => sum + Number(row.amount || 0), 0))
const exemptFields = ['amount'] as const
const stateFields = ['income', 'expenses', 'tax'] as const
const separateFields = ['amount', 'acquisition_cost', 'foreign_tax'] as const
</script>

<template>
  <details class="bg-surface border border-neutral-200 rounded-lg p-4" data-testid="dppo-foreign-income" :open="filled">
    <summary class="cursor-pointer text-sm font-semibold">{{ t('taxReturn.foreign.title') }}</summary>
    <p class="mt-2 text-xs text-neutral-500">{{ t('taxReturn.foreign.help') }}</p>

    <section class="mt-4 border-t border-neutral-200 pt-3 space-y-3" data-testid="foreign-separate">
      <h4 class="text-sm font-semibold">{{ t('taxReturn.foreign.separate') }}</h4>
      <p class="text-xs text-neutral-500">{{ t('taxReturn.foreign.separate_help') }}</p>
      <div v-for="(row, index) in separate" :key="itemKey(row)" class="grid items-end gap-2 bg-neutral-50 rounded-lg p-3 text-xs sm:grid-cols-2 lg:grid-cols-5">
        <div>{{ t('taxReturn.foreign.country') }}<CountrySelect v-model="row.country" :clearable="false" /></div>
        <label>{{ t('taxReturn.item_text') }}<input v-model="row.text" maxlength="255" class="form-input w-full" /></label>
        <label v-for="field in separateFields" :key="field">{{ t('taxReturn.foreign.separate_' + field) }}
          <TaxAmountInput form v-model="row[field]" min="0" step="1" :data-field="field" :error="rowError('separate_base_items', row, field)" @unreadable="emit('unreadable', row, field, $event)" /></label>
        <button type="button" class="text-danger-600 justify-self-start" @click="separate.splice(index, 1)">{{ t('taxReturn.tableF.remove') }}</button>
      </div>
      <div class="flex items-center gap-3 flex-wrap">
        <button type="button" :class="btnOutline('neutral')" @click="separate.push({ country: '', text: '', amount: 0, acquisition_cost: 0, foreign_tax: 0 })">{{ t('taxReturn.foreign.add_separate') }}</button>
        <template v-if="separate.length">
          <span class="text-sm">{{ t('taxReturn.foreign.sum') }} {{ formatMoney(separateSum) }}</span>
          <button v-if="Math.abs(separateSum - props.line130) >= 1" type="button" :class="btnOutline('primary')" data-testid="foreign-line130"
            @click="emit('line130', separateSum)">{{ t('taxReturn.foreign.apply_line130') }}</button>
        </template>
      </div>
    </section>

    <section class="mt-4 border-t border-neutral-200 pt-3 space-y-3" data-testid="foreign-exempt">
      <h4 class="text-sm font-semibold">{{ t('taxReturn.foreign.exempt') }}</h4>
      <p class="text-xs text-neutral-500">{{ t('taxReturn.foreign.exempt_help') }}</p>
      <div v-for="(row, index) in exempt" :key="itemKey(row)" class="grid items-end gap-2 bg-neutral-50 rounded-lg p-3 text-xs sm:grid-cols-2 lg:grid-cols-4">
        <div>{{ t('taxReturn.foreign.country') }}<CountrySelect v-model="row.country" :clearable="false" /></div>
        <label>{{ t('taxReturn.item_text') }}<input v-model="row.text" maxlength="255" class="form-input w-full" /></label>
        <label v-for="field in exemptFields" :key="field">{{ t('taxReturn.foreign.exempt_' + field) }}
          <TaxAmountInput form v-model="row[field]" step="1" :data-field="field" :error="rowError('foreign_exempt_items', row, field)" @unreadable="emit('unreadable', row, field, $event)" /></label>
        <button type="button" class="text-danger-600 justify-self-start" @click="exempt.splice(index, 1)">{{ t('taxReturn.tableF.remove') }}</button>
      </div>
      <button type="button" :class="btnOutline('neutral')" @click="exempt.push({ country: '', text: '', amount: 0 })">{{ t('taxReturn.foreign.add_exempt') }}</button>
    </section>

    <section class="mt-4 border-t border-neutral-200 pt-3 space-y-3" data-testid="foreign-credit">
      <h4 class="text-sm font-semibold">{{ t('taxReturn.foreign.credit') }}</h4>
      <p class="text-xs text-neutral-500">{{ t('taxReturn.foreign.credit_help') }}</p>
      <div v-for="(row, index) in states" :key="itemKey(row)" class="grid items-end gap-2 bg-neutral-50 rounded-lg p-3 text-xs sm:grid-cols-2 lg:grid-cols-4">
        <div>{{ t('taxReturn.foreign.country') }}<CountrySelect v-model="row.country" :clearable="false" /></div>
        <label v-for="field in stateFields" :key="field">{{ t('taxReturn.foreign.credit_' + field) }}
          <TaxAmountInput form v-model="row[field]" min="0" step="1" :data-field="field" :error="rowError('foreign_tax_states', row, field)" @unreadable="emit('unreadable', row, field, $event)" /></label>
        <button type="button" class="text-danger-600 justify-self-start" @click="states.splice(index, 1)">{{ t('taxReturn.tableF.remove') }}</button>
      </div>
      <button type="button" :class="btnOutline('neutral')" @click="states.push({ country: '', tax: 0, income: 0, expenses: 0 })">{{ t('taxReturn.foreign.add_state') }}</button>
      <label class="block text-xs sm:max-w-xs">{{ t('taxReturn.foreign.full') }}
        <TaxAmountInput form v-model="full" min="0" step="1" data-field="full" :error="fullError" @unreadable="emit('unreadable', null, 'foreign_tax_full', $event)" /></label>
    </section>
  </details>
</template>
