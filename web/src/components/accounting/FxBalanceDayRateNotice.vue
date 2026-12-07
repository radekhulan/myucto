<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '@/api/client'
import { apiErrorMessage } from '@/api/errors'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import { formatDate } from '@/composables/useFormat'

/**
 * Kurz ČNB k rozvahovému dni (§ 24 odst. 6 ZoÚ): společné upozornění kroku
 * Kurzové rozdíly pro vyhlášku 500 i 504. Server krok se zastaralým kurzem
 * odmítne (`fx_rate_not_for_balance_day`); cesty dál jsou načtení kurzu ČNB,
 * nebo výslovné potvrzení posledního známého kurzu s odůvodněním.
 */
interface BalanceDayRateInfo {
  currency: string
  rate: number | string
  rate_date: string
  stale?: boolean
  expected_rate_date?: string
}

const props = defineProps<{
  rateInfo: BalanceDayRateInfo[]
  asOf: string
  supplierId?: number
  canConfirm: boolean
  disabled?: boolean
}>()
const reason = defineModel<string>('reason', { default: '' })
const emit = defineEmits<{ refreshed: [] }>()
const { t } = useI18n()

const REASON_MIN = 10
const stale = computed(() => props.rateInfo.filter(r => r.stale))
const expected = computed(() => stale.value[0]?.expected_rate_date ?? props.asOf)
const confirming = ref(false)
const loading = ref(false)
const error = ref('')

async function loadRates() {
  if (loading.value) return
  loading.value = true
  error.value = ''
  try {
    const headers = props.supplierId ? { 'X-Supplier-Id': String(props.supplierId) } : undefined
    for (const r of stale.value) {
      await api.get('/codebooks/cnb-rate', { headers, params: { currency: r.currency, date: props.asOf } })
    }
    emit('refreshed')
  } catch (e) {
    error.value = apiErrorMessage(e, t('common.error'))
  } finally {
    loading.value = false
  }
}

function toggleConfirm(value: boolean) {
  confirming.value = value
  if (!value) reason.value = ''
}
</script>

<template>
  <div v-if="stale.length" role="alert" data-testid="fx-balance-day-rate"
    class="rounded-md border border-warning-300 bg-warning-50 dark:bg-warning-500/[0.06] p-3 text-sm text-warning-800 dark:text-warning-200 space-y-2">
    <p class="font-medium">{{ t('accounting.closing.fx.balance_day_rate.title', { date: formatDate(asOf) }) }}</p>
    <p>
      {{ t('accounting.closing.fx.balance_day_rate.body', {
        rates: stale.map(r => `${r.currency} ${formatDate(r.rate_date)}`).join(', '),
        expected: formatDate(expected),
      }) }}
    </p>
    <p class="text-xs">{{ t('accounting.closing.fx.balance_day_rate.hint') }}</p>
    <p v-if="error" class="text-danger-600">{{ error }}</p>
    <div class="flex flex-wrap items-center gap-2">
      <button type="button" :disabled="disabled || loading" :class="btnOutline('primary')" class="whitespace-nowrap" data-testid="fx-load-cnb-rate" @click="loadRates">
        <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
        {{ t('accounting.closing.fx.balance_day_rate.load', { date: formatDate(expected) }) }}
      </button>
      <label v-if="canConfirm" class="inline-flex items-center gap-2 text-sm">
        <input type="checkbox" :checked="confirming" :disabled="disabled" data-testid="fx-stale-confirm" @change="toggleConfirm(($event.target as HTMLInputElement).checked)" />
        {{ t('accounting.closing.fx.balance_day_rate.confirm') }}
      </label>
    </div>
    <label v-if="confirming" class="block text-sm">
      {{ t('accounting.closing.fx.balance_day_rate.reason', { min: REASON_MIN }) }}
      <textarea v-model="reason" rows="2" maxlength="500" :disabled="disabled" data-testid="fx-stale-reason"
        class="mt-1 block w-full rounded border border-neutral-300 bg-white dark:bg-neutral-900 px-2 py-1 text-neutral-800 dark:text-neutral-100" />
    </label>
  </div>
</template>
