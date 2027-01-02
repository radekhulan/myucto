<script setup lang="ts">
import { useId } from 'vue'
import { useI18n } from 'vue-i18n'
import CollapsibleSection from '@/components/ui/CollapsibleSection.vue'
import MultiSelectFilter from '@/components/ui/MultiSelectFilter.vue'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { formInput as input, formLabel } from '@/components/ui/formStyles'
import { itemProblem, newItem, type ItemForm } from './fundingItems'

/** Položky rozpočtu zdroje (#403): kolik z dotace smí nejvýš jít na vybrané účty. */
const props = defineProps<{ accounts: Array<{ value: string; label: string }> }>()
const items = defineModel<ItemForm[]>({ required: true })
const { t } = useI18n()
function set(key: number, part: Partial<ItemForm>) { items.value = items.value.map(i => i.key === key ? { ...i, ...part } : i) }
const hint = useId()
const wrong = (item: ItemForm, field: 'cents' | 'percent') => ({ 'aria-invalid': itemProblem(item) === field || undefined, 'aria-describedby': `${hint}-${item.key}` })
const text = (event: Event) => (event.target as HTMLInputElement).value
</script>

<template>
 <div>
 <CollapsibleSection :title="t('nonprofitFunding.items.section')" :default-open="items.length > 0" data-section="source-items">
  <div class="space-y-3">
   <p class="text-sm text-neutral-500">{{ t('nonprofitFunding.items.sectionHelp') }}</p>
   <fieldset v-for="(item, index) in items" :key="item.key" class="grid gap-3 rounded-lg border border-neutral-200 p-3 sm:grid-cols-2" :data-item="index">
    <legend class="sr-only">{{ t('nonprofitFunding.items.item') }} {{ index + 1 }}</legend>
    <label :class="formLabel">{{ t('nonprofitFunding.items.title') }}<input :value="item.title" :class="input" maxlength="255" data-field="item-title" @input="set(item.key, { title: text($event) })" /></label>
    <div :class="formLabel">{{ t('nonprofitFunding.items.accounts') }}<MultiSelectFilter data-field="item-accounts" :model-value="item.accounts" :options="props.accounts" :label="t('nonprofitFunding.items.pickAccounts')" :active-label="t('nonprofitFunding.items.accounts')" @update:model-value="v => set(item.key, { accounts: [...v] })" /></div>
    <label :class="formLabel">{{ t('nonprofitFunding.items.cents') }}<input :value="item.cents" inputmode="decimal" :class="input" data-field="item-cents" v-bind="wrong(item, 'cents')" @input="set(item.key, { cents: text($event) })" /></label>
    <label :class="formLabel">{{ t('nonprofitFunding.items.percent') }}<input :value="item.percent" inputmode="decimal" :class="input" data-field="item-percent" v-bind="wrong(item, 'percent')" @input="set(item.key, { percent: text($event) })" /></label>
    <div class="flex flex-wrap items-center justify-between gap-2 sm:col-span-2">
     <span :id="`${hint}-${item.key}`" class="text-xs" :class="['cents', 'percent'].includes(itemProblem(item)) ? 'text-danger-600' : 'text-neutral-500'" data-field="item-problem">{{ itemProblem(item) ? t(`nonprofitFunding.items.problem_${itemProblem(item)}`) : '' }}</span>
     <button type="button" :class="[btnOutlineSm('danger'), 'whitespace-nowrap']" data-action="remove-item" @click="items = items.filter(i => i.key !== item.key)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.trash" /></svg>{{ t('nonprofitFunding.items.remove') }}</button>
    </div>
   </fieldset>
   <button type="button" :class="[btnOutlineSm('primary'), 'whitespace-nowrap']" data-action="add-item" @click="items = [...items, newItem()]"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.plus" /></svg>{{ t('nonprofitFunding.items.add') }}</button>
  </div>
 </CollapsibleSection>
 <!-- Sekce jde sbalit, důvod neaktivního uložení proto zůstává pod ní. -->
 <p v-if="items.some(itemProblem)" role="status" class="mt-2 text-xs text-warning-700" data-field="items-incomplete">{{ t('nonprofitFunding.items.incomplete') }}</p>
 </div>
</template>
