<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import type { ChartAccount } from '@/api/accounting'
import { accountPickerOptions } from '@/utils/chartAccountOptions'
import { analyticParents, prefillAnalytic, type AnalyticPrefill } from '@/utils/analyticAccountCreate'
import { useAuthStore } from '@/stores/auth'
import { ICONS } from '@/components/ui/buttonStyles'
import ChartAccountCreateDialog from './ChartAccountCreateDialog.vue'

const props = defineProps<{
  modelValue: string | null | undefined
  accounts: ChartAccount[]
  inputId?: string
  ariaLabel?: string
  placeholder?: string
  disabled?: boolean
  /** Nižší pole (řádek položky dokladu). */
  compact?: boolean
  /**
   * Pole je mez rozsahu účtů: přijme i začátek kódu (5, 501) a pod polem ukáže, kolik účtů
   * na něj začíná. Neexistující kód (500 jako dolní mez) není chyba a počítají se i neaktivní
   * účty, protože rozsah se týká i starých pohybů.
   */
  allowPrefix?: boolean
  /** Osnova se teprve načítá: u meze rozsahu ještě nic nehlásit (prázdný seznam neznamená „žádný účet“). */
  loading?: boolean
  /** Vlastní třídy pole místo výšky podle `compact` (např. výška lišty filtrů). */
  inputClass?: string
  /**
   * Nabídnout „Založit analytiku…“ (pravidla a šablony). Rodičem smí být jen aktivní syntetika
   * z `accounts`, takže omezení pole (např. bez saldokontních účtů) platí i pro nový účet.
   * Akce se ukáže jen s právem zapisovat do účetnictví, stejným jako v účtové osnově.
   */
  allowCreate?: boolean
  /** Syntetika, kterou dialog předvyplní, když ji neurčí hledaný text (např. 518 podle druhu nákladu). */
  createParent?: string | null
  /** Název nové analytiky, když hledaný text není název (např. text položky, ze které pravidlo vzniká). */
  createName?: string | null
}>()
const emit = defineEmits<{ 'update:modelValue': [string]; created: [ChartAccount] }>()
const { t } = useI18n()
const listId = `chart-account-options-${useId()}`
// Analytika založená z pole: rodič ji do svého seznamu nemusí hned přidat, pole ji ale zná.
const createdAccounts = ref<ChartAccount[]>([])
const known = computed(() => createdAccounts.value.length === 0
  ? props.accounts
  : [...props.accounts, ...createdAccounts.value.filter(c => !props.accounts.some(a => a.account_code === c.account_code))])
const options = computed(() => accountPickerOptions(known.value))
// Mez rozsahu server porovnává bez ohledu na velikost písmen (221.ka = 221.KA), pole také.
const selected = computed(() => props.allowPrefix
  ? known.value.find(account => account.account_code.toUpperCase() === (props.modelValue || '').toUpperCase())
  : options.value.find(account => account.account_code === props.modelValue)
    // Neaktivní účet nabídka neukazuje, ale v osnově je: nastavený se pojmenuje, ne ohlásí jako neznámý.
    ?? known.value.find(account => !account.is_active && account.account_code === props.modelValue))
const prefixCount = computed(() => {
  const prefix = (props.modelValue || '').toUpperCase()
  return props.allowPrefix && prefix !== '' && !selected.value
    ? known.value.filter(account => account.account_code.toUpperCase().startsWith(prefix)).length
    : 0
})

// Bez úložiště přihlášení (samostatně připojené pole) akce není: práva nejdou ověřit.
const auth = (() => { try { return useAuthStore() } catch { return null } })()
const parents = computed(() => analyticParents(props.accounts))
const canCreate = computed(() => !!props.allowCreate && !props.allowPrefix && !props.disabled
  && !!auth?.canWrite('accounting') && parents.value.length > 0)
const prefill = ref<AnalyticPrefill | null>(null)

function openCreate(): void {
  prefill.value = prefillAnalytic(props.modelValue || '', parents.value, props.createParent, props.createName)
}
function onCreated(account: ChartAccount): void {
  createdAccounts.value = [...createdAccounts.value, account]
  prefill.value = null
  emit('created', account)
  emit('update:modelValue', account.account_code)
}
</script>

<template>
  <div>
    <div :class="canCreate ? 'relative' : undefined">
      <input :id="inputId" :value="modelValue || ''" :list="listId" type="text" :disabled="disabled"
        :aria-label="ariaLabel" :placeholder="placeholder || t('accounting.template.account_search')" autocomplete="off"
        class="w-full px-3 border border-neutral-300 rounded-md font-mono bg-surface" :class="[inputClass ?? (compact ? 'h-8 text-xs' : 'h-10 text-sm'), canCreate ? 'pr-9' : '']"
        @input="emit('update:modelValue', ($event.target as HTMLInputElement).value)" />
      <button v-if="canCreate" type="button" data-test="create-analytic"
        class="absolute inset-y-0 right-0 inline-flex items-center justify-center w-8 text-primary-600 hover:text-primary-700 cursor-pointer"
        :title="t('accounting.create_analytic.action')" :aria-label="t('accounting.create_analytic.action')" @click="openCreate">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
      </button>
    </div>
    <datalist :id="listId">
      <option v-for="account in options" :key="account.account_code" :value="account.account_code" :label="account.name">{{ account.account_code }} / {{ account.name }}</option>
    </datalist>
    <template v-if="!(allowPrefix && loading)">
      <p v-if="selected" class="text-xs text-neutral-500 mt-0.5 truncate">{{ selected.name }}<template v-if="!selected.is_active && !allowPrefix"> ({{ t('accounting.template.account_inactive') }})</template></p>
      <p v-else-if="prefixCount > 0" class="text-xs text-neutral-500 mt-0.5 truncate">{{ t('accounting.template.account_prefix', { prefix: modelValue, n: prefixCount }) }}</p>
      <p v-else-if="modelValue && allowPrefix" class="text-xs text-neutral-500 mt-0.5 truncate">{{ t('accounting.template.account_prefix_none', { prefix: modelValue }) }}</p>
      <p v-else-if="modelValue && !disabled" class="text-xs text-danger-500 mt-0.5">
        {{ t('accounting.manual.unknown_code') }}
        <button v-if="canCreate" type="button" data-test="create-analytic-missing" class="ml-1 text-primary-600 hover:underline cursor-pointer" @click="openCreate">
          {{ t('accounting.create_analytic.action') }}
        </button>
      </p>
    </template>
    <ChartAccountCreateDialog v-if="prefill" :parents="parents" :known="known" :prefill="prefill"
      @created="onCreated" @close="prefill = null" />
  </div>
</template>
