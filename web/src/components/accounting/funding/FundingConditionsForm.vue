<script setup lang="ts">
import { computed, onMounted, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import DimensionReportFilters from '@/components/dimensions/DimensionReportFilters.vue'
import CollapsibleSection from '@/components/ui/CollapsibleSection.vue'
import MultiSelectFilter from '@/components/ui/MultiSelectFilter.vue'
import FundingConditionsLabel from './FundingConditionsLabel.vue'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { formInput as input, formLabel } from '@/components/ui/formStyles'
import { useDimensions } from '@/composables/useDimensions'
import type { FundingCondition } from '@/api/nonprofitFundingWork'
import { percent, type ConditionsForm } from './fundingConditions'
import { fundingCents } from './fundingMoney'

/** Podmínky zdroje, který bere náklady z dimenzí (#403): co jsou náklady akce, co hradí zdroj a kolik smí tvořit. */
const props = defineProps<{ accounts: Array<{ value: string; label: string }> }>()
const form = defineModel<ConditionsForm>({ required: true })
const { t } = useI18n()
const dims = useDimensions()
const headings = { action: useId(), funded: useId() }
onMounted(() => { void dims.load() })

const ids = (items: FundingCondition[]) => items.map(i => i.value_id)
function set(part: Partial<ConditionsForm>) { form.value = { ...form.value, ...part } }
/** Hodnota, kterou firma už nevidí, si drží původní typ; výpočet ji ohlásí sám. */
function values(role: 'action' | 'funded', selected: number[]) {
 const before = new Map([...form.value.action, ...form.value.funded].map(c => [c.value_id, c]))
 const items = selected.flatMap(id => {
  const type = dims.valueById.value.get(id)?.type_id ?? before.get(id)?.type_id
  return type ? [{ type_id: type, value_id: id }] : []
 })
 set({ [role]: items })
}
const on = computed(() => form.value.action.length > 0)
const wrongShare = computed(() => form.value.share === 'percent' ? !!form.value.percent.trim() && !percent(form.value.percent) : form.value.share === 'budget' && !!form.value.budget.trim() && !fundingCents(form.value.budget))
const visible = computed(() => dims.enabled.value || on.value)
</script>

<template>
 <CollapsibleSection v-if="visible" :title="t('nonprofitFunding.dim.section')" :default-open="on" data-section="source-dimensions">
  <div v-if="!dims.enabled.value" class="space-y-3">
   <FundingConditionsLabel :conditions="{ action: form.action, funded: form.funded }" />
   <p class="text-sm text-warning-700">{{ t('nonprofitFunding.dim.dimensionsUnavailable') }}</p>
   <button type="button" data-action="clear-conditions" :class="btnOutlineSm('warning')" @click="set({ action: [], funded: [] })">
    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t('nonprofitFunding.dim.clearConditions') }}
   </button>
  </div>
  <div v-else class="space-y-4">
   <p class="text-sm text-neutral-500">{{ t('nonprofitFunding.dim.sectionHelp') }}</p>
   <div data-field="action-values" role="group" :aria-labelledby="headings.action"><div :id="headings.action" :class="formLabel">{{ t('nonprofitFunding.dim.action') }}</div>
    <p class="mb-2 text-xs text-neutral-500">{{ t('nonprofitFunding.dim.actionHelp') }}</p>
    <DimensionReportFilters :value-ids="ids(form.action)" descendants hide-descendants @update:value-ids="v => values('action', v)" />
   </div>
   <template v-if="on">
    <div data-field="funded-values" role="group" :aria-labelledby="headings.funded"><div :id="headings.funded" :class="formLabel">{{ t('nonprofitFunding.dim.funded') }}</div>
     <p class="mb-2 text-xs text-neutral-500">{{ t('nonprofitFunding.dim.fundedHelp') }}</p>
     <DimensionReportFilters :value-ids="ids(form.funded)" descendants hide-descendants @update:value-ids="v => values('funded', v)" />
    </div>
    <div class="grid gap-3 sm:grid-cols-2">
     <div :class="formLabel">{{ t('nonprofitFunding.dim.actionAccounts') }}<MultiSelectFilter data-field="action-accounts" :model-value="form.accounts" :options="props.accounts" :label="t('nonprofitFunding.work.anyAccount')" :active-label="t('nonprofitFunding.accounts')" @update:model-value="v => set({ accounts: [...v] })" /><span class="text-xs text-neutral-500">{{ t('nonprofitFunding.dim.actionAccountsHelp') }}</span></div>
     <label :class="formLabel">{{ t('nonprofitFunding.dim.share') }}<select :value="form.share" :class="input" data-field="share" @change="set({ share: ($event.target as HTMLSelectElement).value as ConditionsForm['share'] })"><option value="none">{{ t('nonprofitFunding.dim.shareNone') }}</option><option value="percent">{{ t('nonprofitFunding.dim.sharePercent') }}</option><option value="budget">{{ t('nonprofitFunding.dim.shareBudget') }}</option></select></label>
     <label v-if="form.share === 'percent'" :class="formLabel">{{ t('nonprofitFunding.dim.percent') }}<input :value="form.percent" inputmode="decimal" :class="input" data-field="percent" @input="set({ percent: ($event.target as HTMLInputElement).value })" /><span v-if="wrongShare" class="text-xs text-danger-600" data-field="share-error">{{ t('nonprofitFunding.dim.percentWrong') }}</span></label>
     <label v-if="form.share === 'budget'" :class="formLabel">{{ t('nonprofitFunding.dim.actionBudget') }}<input :value="form.budget" inputmode="decimal" :class="input" data-field="action-budget" @input="set({ budget: ($event.target as HTMLInputElement).value })" /><span v-if="wrongShare" class="text-xs text-danger-600" data-field="share-error">{{ t('nonprofitFunding.dim.amountWrong') }}</span><span v-else class="text-xs text-neutral-500">{{ t('nonprofitFunding.dim.actionBudgetHelp') }}</span></label>
    </div>
   </template>
  </div>
 </CollapsibleSection>
</template>
