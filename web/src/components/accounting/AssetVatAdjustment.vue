<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { assetsApi, type AssetVatAdjustment, type AssetVatAdjustmentItem } from '@/api/assets'
import { apiErrorMessage } from '@/api/errors'
import { formatMoney } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import DateInput from '@/components/ui/DateInput.vue'

/** Jednorázová úprava odpočtu DPH u prodané karty (§ 78d a § 78da ZDPH, ř. 60 přiznání). */
const props = defineProps<{ assetId: number; canWrite: boolean }>()
const { t } = useI18n()
const toast = useToast()

const data = ref<AssetVatAdjustment | null>(null)
const items = ref<AssetVatAdjustmentItem[]>([])
const supplyRatio = ref<0 | 100 | null>(null)
const open = ref(false)
const busy = ref(false)
const error = ref('')
const TONES: Record<string, string> = {
  saved: 'border-success-500/30 bg-success-50', proposed: 'border-warning-500/40 bg-warning-50',
  needs_input: 'border-warning-500/40 bg-warning-50', not_needed: 'border-neutral-200 bg-surface',
}
const complete = computed(() => supplyRatio.value !== null && items.value.length > 0
  && items.value.every(item => item.label.trim() && item.acquired_on && typeof item.input_vat === 'number' && typeof item.original_ratio_pct === 'number'))

function show(result: AssetVatAdjustment) {
  data.value = result
  items.value = result.items.map(item => ({ ...item }))
  supplyRatio.value = result.supply_ratio_pct
}

watch(() => props.assetId, async (id) => {
  data.value = null
  error.value = ''
  try {
    show(await assetsApi.vatAdjustment(id))
  } catch (e) {
    error.value = apiErrorMessage(e)
  }
}, { immediate: true })

function addRepair() {
  items.value.push({ kind: 'repair', label: '', acquired_on: '', period_years: 10, input_vat: null, original_ratio_pct: 100, remaining_years: 0, amount: null })
}

async function save(clear = false) {
  busy.value = true
  try {
    show(await assetsApi.saveVatAdjustment(props.assetId, clear ? { items: [] } : {
      supply_ratio_pct: supplyRatio.value!,
      items: items.value.map(({ kind, label, acquired_on, period_years, input_vat, original_ratio_pct }) => ({
        kind, label, acquired_on, period_years, input_vat: input_vat!, original_ratio_pct: original_ratio_pct!,
      })),
    }))
    toast.success(t(clear ? 'accounting.assets.vat_adjustment.cleared' : 'accounting.assets.vat_adjustment.done'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <p v-if="error" role="alert" class="mb-4 rounded-md border border-danger-500/40 bg-danger-50 p-3 text-sm text-danger-600">{{ error }}</p>
  <section v-else-if="data && data.state !== 'not_applicable'" class="mb-4 rounded-lg border p-3 text-sm" :class="TONES[data.state]" data-test="asset-vat-adjustment">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <div class="min-w-0">
        <h2 class="font-semibold text-neutral-900">{{ t('accounting.assets.vat_adjustment.title') }}</h2>
        <p class="text-neutral-700">{{ t(`accounting.assets.vat_adjustment.state.${data.state}`, { amount: formatMoney(data.total) }) }}</p>
      </div>
      <button type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" :aria-expanded="open" data-test="vat-adjustment-toggle" @click="open = !open">
        <svg class="h-4 w-4 transition-transform" :class="{ 'rotate-180': open }" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.chevron" /></svg>
        {{ t(open ? 'accounting.assets.vat_adjustment.hide' : 'accounting.assets.vat_adjustment.show') }}
      </button>
    </div>

    <fieldset v-if="open" class="mt-3 space-y-3" :disabled="!canWrite || busy">
      <label class="block max-w-md">
        <span class="mb-1 block text-xs font-medium text-neutral-700">{{ t('accounting.assets.vat_adjustment.supply') }}</span>
        <select v-model="supplyRatio" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm" data-test="vat-adjustment-supply" @change="items.forEach(item => { item.amount = null })">
          <option :value="null" disabled>{{ t('accounting.assets.vat_adjustment.choose') }}</option>
          <option :value="100">{{ t('accounting.assets.vat_adjustment.taxed') }}</option>
          <option :value="0">{{ t('accounting.assets.vat_adjustment.exempt') }}</option>
        </select>
      </label>
      <div v-for="(item, i) in items" :key="i" class="grid grid-cols-2 gap-2 rounded-md border border-neutral-200 bg-surface p-2 sm:grid-cols-4 lg:grid-cols-7" data-test="vat-adjustment-row" @input="item.amount = null" @change="item.amount = null">
        <label class="col-span-2">
          <span class="mb-1 block text-xs text-neutral-600">{{ t(`accounting.assets.vat_adjustment.kind.${item.kind}`) }}</span>
          <input v-model="item.label" type="text" maxlength="190" class="h-9 w-full rounded-md border border-neutral-300 px-2 text-sm" />
        </label>
        <label>
          <span class="mb-1 block text-xs text-neutral-600">{{ t(item.kind === 'asset' ? 'accounting.assets.vat_adjustment.acquired' : 'accounting.assets.vat_adjustment.completed') }}</span>
          <DateInput v-model="item.acquired_on" class="h-9 w-full rounded-md border border-neutral-300 px-2 text-sm" />
        </label>
        <label>
          <span class="mb-1 block text-xs text-neutral-600">{{ t('accounting.assets.vat_adjustment.period') }}</span>
          <select v-model="item.period_years" :disabled="item.kind === 'repair'" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-2 text-sm">
            <option :value="5">{{ t('accounting.assets.vat_adjustment.years', { n: 5 }) }}</option>
            <option :value="10">{{ t('accounting.assets.vat_adjustment.years', { n: 10 }) }}</option>
          </select>
        </label>
        <label>
          <span class="mb-1 block text-xs text-neutral-600">{{ t('accounting.assets.vat_adjustment.input_vat') }}</span>
          <input v-model.number="item.input_vat" type="number" min="0" step="0.01" class="h-9 w-full rounded-md border border-neutral-300 px-2 text-right text-sm tabular-nums" data-test="vat-adjustment-input" />
        </label>
        <label>
          <span class="mb-1 block text-xs text-neutral-600">{{ t('accounting.assets.vat_adjustment.original') }}</span>
          <input v-model.number="item.original_ratio_pct" type="number" min="0" max="100" step="1" class="h-9 w-full rounded-md border border-neutral-300 px-2 text-right text-sm tabular-nums" data-test="vat-adjustment-ratio" />
        </label>
        <div class="text-right">
          <span class="mb-1 block text-xs text-neutral-600">{{ t('accounting.assets.vat_adjustment.amount') }}</span>
          <strong class="block leading-9 tabular-nums">{{ item.amount === null ? '–' : formatMoney(item.amount) }}</strong>
          <button v-if="item.kind === 'repair' && canWrite" type="button" class="cursor-pointer text-xs text-danger-600 hover:underline" @click="items.splice(i, 1)">{{ t('common.delete') }}</button>
        </div>
      </div>
      <p class="text-xs text-neutral-600">{{ t('accounting.assets.vat_adjustment.hint') }}</p>
      <div v-if="canWrite" class="flex flex-wrap gap-2">
        <button type="button" :class="btnFilled('primary')" :disabled="!complete || busy" data-test="vat-adjustment-save" @click="save()">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
          {{ t('accounting.assets.vat_adjustment.save') }}
        </button>
        <button type="button" :class="btnOutline('neutral')" @click="addRepair">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
          {{ t('accounting.assets.vat_adjustment.add_repair') }}
        </button>
        <button v-if="data.state === 'saved'" type="button" :class="btnOutline('danger')" @click="save(true)">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
          {{ t('accounting.assets.vat_adjustment.clear') }}
        </button>
      </div>
    </fieldset>
  </section>
</template>
