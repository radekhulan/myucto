<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Modal from '@/components/ui/Modal.vue'
import { btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { bankApi, type BankTransaction } from '@/api/bank'
import { codebooksApi } from '@/api/codebooks'
import { apiErrorMessage } from '@/api/errors'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'

/**
 * Ruční zadání původní částky pohybu v cizí měně. Karta z korunového účtu za
 * dolarovou službu: kolik dolarů odešlo, uvádí banka jen někdy. Bez té částky se
 * korunová platba cizoměnového dokladu jen přepočítá kurzem dokladu a dílčí platby
 * nejde zaúčtovat. Spárovaný pohyb se po uložení znovu zpracuje.
 */
const props = defineProps<{ tx: BankTransaction; accountCurrency: string }>()
const emit = defineEmits<{ close: []; saved: [] }>()
const { t } = useI18n()
const toast = useToast()

/**
 * Nabídka měn: dřív text s našeptávačem předvyplněný na USD, který prohlížeč filtroval
 * podle zadané hodnoty, takže účetní viděla jen USD. Teď výběr ze všech měn s kurzem
 * ČNB a z měn firmy; první jsou měna uložená u pohybu a měny spárovaných dokladů.
 * Měna účtu se nenabízí (server ji odmítne).
 */
const COMMON = ['EUR', 'USD', 'GBP', 'CHF', 'PLN', 'HUF']
const CNB = ['AUD', 'BGN', 'BRL', 'CAD', 'CHF', 'CNY', 'CZK', 'DKK', 'EUR', 'GBP', 'HKD', 'HUF', 'IDR', 'ILS', 'INR', 'ISK',
  'JPY', 'KRW', 'MXN', 'MYR', 'NOK', 'NZD', 'PHP', 'PLN', 'RON', 'SEK', 'SGD', 'THB', 'TRY', 'USD', 'ZAR']
const companyCurrencies = ref<string[]>([])
const preferred = computed(() => [
  props.tx.original_currency ?? '',
  ...(props.tx.matched_purchase_invoices ?? []).map(doc => doc.currency ?? ''),
])
const currencies = computed(() => {
  const account = props.accountCurrency.toUpperCase()
  const rest = [...new Set([...companyCurrencies.value, ...CNB])].sort()
  return [...new Set([...preferred.value, ...COMMON, ...rest].map(c => c.trim().toUpperCase()))]
    .filter(c => /^[A-Z]{3}$/.test(c) && c !== account)
})
const initialAmount = props.tx.original_amount != null ? Math.abs(Number(props.tx.original_amount)) : null
const amount = ref(initialAmount != null ? initialAmount.toFixed(2) : '')
const currency = ref(currencies.value[0] ?? 'EUR')

onMounted(async () => {
  try {
    companyCurrencies.value = (await codebooksApi.currencies()).map(c => c.code)
  } catch {
    // Bez práva na číselník měn zůstane nabídka měn ČNB.
  }
})
const saving = ref(false)
const error = ref('')
const hasValue = computed(() => props.tx.original_amount != null && props.tx.original_currency != null)
const valid = computed(() => /^\d{1,11}([.,]\d{1,2})?$/.test(amount.value.trim().replace(/\s/g, ''))
  && /^[A-Z]{3}$/.test(currency.value.trim().toUpperCase())
  && currency.value.trim().toUpperCase() !== props.accountCurrency.toUpperCase())
const impliedRate = computed(() => {
  const value = Number(amount.value.trim().replace(/\s/g, '').replace(',', '.'))
  return valid.value && value > 0 ? Math.abs(props.tx.amount) / value : null
})

async function save(clear = false) {
  if (saving.value || (!clear && !valid.value)) return
  saving.value = true
  error.value = ''
  try {
    const result = await bankApi.setOriginalAmount(
      props.tx.id,
      clear ? null : amount.value.trim().replace(/\s/g, '').replace(',', '.'),
      clear ? null : currency.value.trim().toUpperCase(),
    )
    props.tx.original_amount = result.original_amount
    props.tx.original_currency = result.original_currency
    if (result.posting?.action === 'posted') toast.success(t('bank.original_amount.saved_posted'))
    else toast.success(t('bank.original_amount.saved'))
    emit('saved')
  } catch (e) {
    error.value = apiErrorMessage(e, t('bank.original_amount.failed'))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <Modal :title="t('bank.original_amount.title')" width-class="max-w-md" @close="emit('close')">
    <p class="mb-1 text-sm text-neutral-700">
      {{ formatMoney(tx.amount, accountCurrency) }} · {{ formatDate(tx.posted_at) }}
      <span v-if="tx.counterparty_name"> · {{ tx.counterparty_name }}</span>
    </p>
    <p class="mb-4 text-xs text-neutral-500">{{ t('bank.original_amount.hint') }}</p>
    <div class="flex gap-2">
      <label class="flex-1">
        <span class="block text-sm font-medium text-neutral-700 mb-1">{{ t('bank.original_amount.amount') }}</span>
        <input v-model="amount" type="text" inputmode="decimal" data-test="original-amount-input"
          class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono" @keydown.enter="save()" />
      </label>
      <label class="w-28">
        <span class="block text-sm font-medium text-neutral-700 mb-1">{{ t('bank.original_amount.currency') }}</span>
        <select v-model="currency" data-test="original-amount-currency"
          class="w-full h-10 px-2 border border-neutral-300 rounded-md text-sm font-mono bg-white">
          <option v-for="c in currencies" :key="c" :value="c">{{ c }}</option>
        </select>
      </label>
    </div>
    <p v-if="impliedRate" class="mt-2 text-xs text-neutral-500" data-test="original-amount-rate">
      {{ t('bank.original_amount.rate', { rate: impliedRate.toFixed(3), currency: currency.toUpperCase(), account: accountCurrency }) }}
    </p>
    <p v-if="error" role="alert" class="mt-3 rounded-md bg-danger-50 p-3 text-sm text-danger-700">{{ error }}</p>
    <template #footer>
      <div class="flex flex-wrap justify-end gap-2">
        <button v-if="hasValue" type="button" :class="btnOutline('danger')" :disabled="saving" data-test="original-amount-clear" @click="save(true)">
          {{ t('bank.original_amount.clear') }}
        </button>
        <button type="button" :class="btnOutline('neutral')" :disabled="saving" @click="emit('close')">{{ t('common.cancel') }}</button>
        <button type="button" :class="btnFilled('primary')" :disabled="saving || !valid" data-test="original-amount-save" @click="save()">
          {{ saving ? '…' : t('common.save') }}
        </button>
      </div>
    </template>
  </Modal>
</template>
