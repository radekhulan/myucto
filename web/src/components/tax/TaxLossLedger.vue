<script setup lang="ts">
/**
 * Karta Daňové ztráty (§ 34 ZDP) v přiznání: evidence ztrát, návrh odečtu a ruční zaevidování
 * ztráty z let před vedením účetnictví v MyÚčtu (údaje z podaných přiznání).
 */
import { reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import EmptyState from '@/components/ui/EmptyState.vue'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { formatMoney } from '@/composables/useFormat'
import { apiErrorMessage } from '@/api/errors'
import { taxReturnApi, type TaxLossCard, type TaxLossRow, type TaxpayerType } from '@/api/taxReturn'
import { fiscalPeriodLabel, fiscalPeriodYear } from '@/utils/accountingPeriod'

const props = defineProps<{
  card: TaxLossCard
  type: TaxpayerType
  year: number
  disabled: boolean
  /** Začátek přiznávaného období, u hospodářského roku z něj plyne nabídnuté období vzniku. */
  periodStart?: string
}>()
const emit = defineEmits<{ (e: 'apply-suggestion'): void; (e: 'saved', card: TaxLossCard): void }>()
const { t } = useI18n()

const open = ref(false)
const editing = ref<number | null>(null)
const busy = ref(false)
const error = ref('')
const form = reactive({ origin_year: fiscalPeriodYear(props.year) - 1, starts_on: '', ends_on: '', amount: 0, applied_before: 0, applied_until_year: null as number | null, reason: '' })

/** Období vzniku ve tvaru přiznávaného hospodářského roku; u kalendářního prázdné (doplní se celý rok). */
function originBounds(year: number): { starts_on: string; ends_on: string } {
  const month = Number(/^\d{4}-(\d{2})-01$/.exec(props.periodStart ?? '')?.[1] ?? 1)
  if (props.type !== 'po' || month === 1 || !(year >= 2000 && year <= 2100)) return { starts_on: '', ends_on: '' }
  return {
    starts_on: `${year}-${String(month).padStart(2, '0')}-01`,
    ends_on: new Date(Date.UTC(year + 1, month - 1, 0)).toISOString().slice(0, 10),
  }
}

function startNew() {
  editing.value = null
  Object.assign(form, { origin_year: fiscalPeriodYear(props.year) - 1, ...originBounds(fiscalPeriodYear(props.year) - 1), amount: 0, applied_before: 0, applied_until_year: null, reason: '' })
  error.value = ''
  open.value = true
}

function startEdit(l: TaxLossRow) {
  editing.value = l.origin_year
  Object.assign(form, {
    origin_year: l.origin_year, starts_on: l.starts_on ?? '', ends_on: l.ends_on ?? '', amount: l.amount,
    applied_before: l.applied_opening ?? 0, applied_until_year: l.applied_opening_year ?? null, reason: '',
  })
  error.value = ''
  open.value = true
}

watch(() => form.origin_year, (year, previous) => {
  const offered = originBounds(Number(previous))
  if (editing.value === null && form.starts_on === offered.starts_on && form.ends_on === offered.ends_on) {
    Object.assign(form, originBounds(Number(year)))
  }
})

async function submit() {
  busy.value = true
  error.value = ''
  try {
    const year = Number(form.origin_year)
    const card = await taxReturnApi.saveOpeningLoss(props.type, props.year, year, {
      amount: Number(form.amount), applied_before: Number(form.applied_before || 0),
      applied_until_year: form.applied_until_year ? Number(form.applied_until_year) : null,
      ...(form.starts_on || form.ends_on ? { starts_on: form.starts_on || null, ends_on: form.ends_on || null } : { starts_on: `${year}-01-01`, ends_on: `${year}-12-31` }), reason: form.reason,
    })
    open.value = false
    emit('saved', card)
  } catch (e) {
    error.value = apiErrorMessage(e)
  } finally {
    busy.value = false
  }
}

async function remove(l: TaxLossRow) {
  if (!window.confirm(t('taxReturn.tax_losses_delete_confirm', { year: fiscalPeriodLabel(l.origin_year) }))) return
  busy.value = true
  error.value = ''
  try {
    const card = await taxReturnApi.deleteOpeningLoss(props.type, props.year, l.origin_year)
    if (editing.value === l.origin_year) open.value = false
    emit('saved', card)
  } catch (e) {
    error.value = apiErrorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="bg-surface border border-neutral-200 rounded-lg p-4" data-testid="tax-loss-ledger">
    <div class="flex items-center justify-between mb-2 flex-wrap gap-2">
      <span class="text-sm font-semibold">{{ t('taxReturn.tax_losses_title') }}</span>
      <div class="flex items-center gap-2 flex-wrap">
        <span class="text-xs text-neutral-500">{{ t('taxReturn.tax_losses_carry', { n: card.carry_years }) }}</span>
        <button type="button" :class="[btnOutline('primary'), 'whitespace-nowrap']" :disabled="busy" data-testid="tax-loss-add" @click="startNew">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
          {{ t('taxReturn.tax_losses_add') }}
        </button>
      </div>
    </div>
    <EmptyState v-if="!card.losses.length" dense accent="neutral" icon="archive" :title="t('taxReturn.tax_losses_empty')" />
    <div v-else class="overflow-x-auto">
      <table class="w-full text-sm">
        <thead>
          <tr class="text-left text-xs uppercase text-neutral-500">
            <th class="py-1 pr-3">{{ t('taxReturn.tax_losses_origin_year') }}</th>
            <th class="py-1 pr-3 text-right">{{ t('taxReturn.tax_losses_amount') }}</th>
            <th class="py-1 pr-3 text-right">{{ t('taxReturn.tax_losses_applied') }}</th>
            <th class="py-1 pr-3 text-right">{{ t('taxReturn.tax_losses_remaining') }}</th>
            <th class="py-1 pr-3 text-right">{{ t('taxReturn.tax_losses_expires') }}</th>
            <th class="py-1"></th>
            <th class="py-1"></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="l in card.losses" :key="l.origin_year" class="border-t border-neutral-100">
            <td class="py-1 pr-3">
              {{ fiscalPeriodLabel(l.origin_year) }}
              <span v-if="l.starts_on && l.ends_on && !(l.starts_on.endsWith('-01-01') && l.ends_on.endsWith('-12-31'))" class="block text-[11px] text-neutral-500">{{ l.starts_on }} – {{ l.ends_on }}</span>
            </td>
            <td class="py-1 pr-3 text-right font-mono">{{ formatMoney(l.amount, 'CZK') }}</td>
            <td class="py-1 pr-3 text-right font-mono text-neutral-500">{{ formatMoney(l.applied, 'CZK') }}</td>
            <td class="py-1 pr-3 text-right font-mono font-semibold">{{ formatMoney(l.remaining, 'CZK') }}</td>
            <td class="py-1 pr-3 text-right">{{ fiscalPeriodLabel(l.expires_year) }}</td>
            <td class="py-1">
              <span v-if="l.applicable" class="text-[11px] px-1.5 py-0.5 rounded bg-success-50 text-success-700">{{ t('taxReturn.tax_losses_applicable') }}</span>
              <span v-else class="text-[11px] px-1.5 py-0.5 rounded bg-neutral-100 text-neutral-500">{{ t('taxReturn.tax_losses_not_applicable') }}</span>
            </td>
            <td class="py-1 text-right whitespace-nowrap">
              <template v-if="l.editable">
                <button type="button" :class="[btnOutline('neutral'), 'whitespace-nowrap']" :disabled="busy" :title="t('common.edit')" data-testid="tax-loss-edit" @click="startEdit(l)">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
                </button>
                <button type="button" :class="[btnOutline('danger'), 'whitespace-nowrap ml-1']" :disabled="busy" :title="t('common.delete')" data-testid="tax-loss-delete" @click="remove(l)">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
                </button>
              </template>
            </td>
          </tr>
        </tbody>
      </table>
      <div v-if="card.suggested > 0" class="flex items-center justify-between mt-3 pt-2 border-t border-neutral-100 flex-wrap gap-2">
        <span class="text-sm">{{ t('taxReturn.tax_losses_suggested') }}:
          <strong class="font-mono">{{ formatMoney(card.suggested, 'CZK') }}</strong></span>
        <button type="button" :disabled="disabled" :class="[btnOutline('success'), 'whitespace-nowrap']" @click="emit('apply-suggestion')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
          {{ t('taxReturn.tax_losses_apply') }}
        </button>
      </div>
    </div>

    <form v-if="open" class="mt-3 pt-3 border-t border-neutral-100 space-y-3" data-testid="tax-loss-form" @submit.prevent="submit">
      <p class="text-xs text-neutral-500">{{ t('taxReturn.tax_losses_form_hint') }}</p>
      <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
        <label class="text-sm">{{ t('taxReturn.tax_losses_origin_year') }}
          <input v-model.number="form.origin_year" type="number" required :disabled="editing !== null" class="mt-1 w-full h-9 px-2 border border-neutral-300 rounded-md" /></label>
        <label class="text-sm">{{ t('taxReturn.tax_losses_starts_on') }}
          <input v-model="form.starts_on" type="date" class="mt-1 w-full h-9 px-2 border border-neutral-300 rounded-md" /></label>
        <label class="text-sm">{{ t('taxReturn.tax_losses_ends_on') }}
          <input v-model="form.ends_on" type="date" class="mt-1 w-full h-9 px-2 border border-neutral-300 rounded-md" /></label>
        <label class="text-sm">{{ t('taxReturn.tax_losses_amount') }}
          <input v-model.number="form.amount" type="number" min="1" step="1" required class="mt-1 w-full h-9 px-2 border border-neutral-300 rounded-md" /></label>
        <label class="text-sm">{{ t('taxReturn.tax_losses_applied_before') }}
          <input v-model.number="form.applied_before" type="number" min="0" step="1" class="mt-1 w-full h-9 px-2 border border-neutral-300 rounded-md" /></label>
        <label class="text-sm">{{ t('taxReturn.tax_losses_applied_until') }}
          <input v-model.number="form.applied_until_year" type="number" class="mt-1 w-full h-9 px-2 border border-neutral-300 rounded-md" /></label>
      </div>
      <label class="text-sm block">{{ t('taxReturn.tax_losses_reason') }}
        <input v-model="form.reason" type="text" required maxlength="500" class="mt-1 w-full h-9 px-2 border border-neutral-300 rounded-md" /></label>
      <div v-if="error" class="bg-danger-50 border border-danger-500/40 text-danger-500 rounded-md p-2 text-sm">{{ error }}</div>
      <div class="flex flex-wrap gap-2">
        <button type="submit" :class="[btnFilled('primary'), 'whitespace-nowrap']" :disabled="busy" data-testid="tax-loss-save">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
          {{ t('common.save') }}
        </button>
        <button type="button" :class="[btnOutline('neutral'), 'whitespace-nowrap']" @click="open = false">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
          {{ t('common.cancel') }}
        </button>
      </div>
    </form>
    <div v-else-if="error" class="mt-2 bg-danger-50 border border-danger-500/40 text-danger-500 rounded-md p-2 text-sm">{{ error }}</div>
  </div>
</template>
