<script setup lang="ts">
import { journalAmount } from '@/utils/journalAmount'
import { computed, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { formatMoney } from '@/composables/useFormat'
import type { ChartAccount, EntryForm } from '@/api/accounting'

/**
 * Editor řádků účetního zápisu — MD/D, účet z osnovy, částka, popis.
 *
 * Vznikl proto, že tutéž tabulku potřebují dvě různá místa: návrh doúčtování z nálezu
 * kontroly a zaúčtování dokladu. Dokud existovala jen v bankovním modalu jako „split
 * mode", každé další místo si ji opisovalo — a s ní i kontrolu vyváženosti, která se
 * v kopii dřív nebo později rozejde. Zápis, u kterého se MD ≠ D, není účetnictví.
 *
 * Sám nic neukládá ani neposílá: drží jen řádky a říká, jestli jsou vyvážené.
 */

export interface EditorLine {
  is_red_storno?: boolean
  account_code: string
  account_locked?: boolean
  side: 'debit' | 'credit'
  amount: number | null
  description?: string | null
  pair_no?: number | null
  cost_center?: string | null
  line_text?: string | null
}

const props = withDefaults(defineProps<{
  modelValue: EditorLine[]
  accounts: ChartAccount[]
  /** Kolik řádků musí zůstat — pod tuhle hranici mazání nepustí. */
  minLines?: number
  /** Popisky řádků (rozúčtování na střediska apod.); u krátkých zápisů jen šum. */
  withDescription?: boolean
  postingForm?: EntryForm
  disabled?: boolean
  accountsOnly?: boolean
  /** Vlastní id datalistu — dvě instance na stránce si jinak přepíšou nabídku. */
  listId?: string
}>(), {
  minLines: 2,
  withDescription: false,
  disabled: false,
  listId: 'jle-coa',
})

const emit = defineEmits<{ 'update:modelValue': [EditorLine[]] }>()

const { t } = useI18n()
const accountListId = `journal-lines-${useId()}-${props.listId}`

const activeAccounts = computed(() =>
  props.accounts.filter(a => a.is_active).sort((a, b) => a.account_code.localeCompare(b.account_code)))

const accountByCode = computed<Record<string, ChartAccount>>(() => {
  const m: Record<string, ChartAccount> = {}
  for (const a of props.accounts) m[a.account_code] = a
  return m
})

function accountName(code: string): string {
  return accountByCode.value[code]?.name ?? ''
}

function update(lines: EditorLine[]) {
  emit('update:modelValue', lines)
}

function addLine() {
  const isRedStorno = props.modelValue.length > 0 && props.modelValue.every(l => l.is_red_storno === true)
  update([...props.modelValue, { account_code: '', side: 'debit', amount: null, is_red_storno: isRedStorno }])
}

function removeLine(i: number) {
  if (props.modelValue.length <= props.minLines) return
  const next = [...props.modelValue]
  next.splice(i, 1)
  update(next)
}

function updateLineText(i: number, event: Event) {
  const value = (event.target as HTMLInputElement).value
  const pairNo = props.postingForm === 'single' ? props.modelValue[i]?.pair_no : null
  update(props.modelValue.map((line, index) => index === i || (pairNo && line.pair_no === pairNo)
    ? { ...line, line_text: value } : line))
}

const debitSum = computed(() =>
  props.modelValue.filter(l => l.side === 'debit').reduce((s, l) => s + journalAmount(l), 0))
const creditSum = computed(() =>
  props.modelValue.filter(l => l.side === 'credit').reduce((s, l) => s + journalAmount(l), 0))

/** Zaokrouhlení na haléře — bez něj hlásí 0.1 + 0.2 ≠ 0.3 nevyvážený zápis. */
const diff = computed(() => Math.round((debitSum.value - creditSum.value) * 100) / 100)

const balanced = computed(() => diff.value === 0 && props.modelValue.length > 0)
const complete = computed(() => props.modelValue.every(
  l => !!accountByCode.value[l.account_code] && (l.amount ?? 0) > 0))

defineExpose({ balanced, complete, valid: computed(() => balanced.value && complete.value) })
</script>

<template>
  <div class="space-y-1.5">
    <div v-for="(l, i) in modelValue" :key="i" class="flex items-start gap-1.5" :class="{ 'flex-wrap rounded-md border border-neutral-200 p-2': postingForm }">
      <select v-model="l.side" :disabled="disabled || accountsOnly"
        class="h-10 px-2 border border-neutral-300 rounded-md text-xs shrink-0">
        <option value="debit">{{ t('accounting.lines_editor.debit') }}</option>
        <option value="credit">{{ t('accounting.lines_editor.credit') }}</option>
      </select>

      <div class="flex-1 min-w-0">
        <input v-model="l.account_code" :list="accountListId" :disabled="disabled || l.account_locked" type="text"
          :placeholder="t('accounting.lines_editor.account')" :aria-label="t('accounting.lines_editor.account')"
          class="w-full h-10 px-2 border border-neutral-300 rounded-md text-sm font-mono" />
        <div v-if="l.account_code && accountByCode[l.account_code]" class="text-xs text-neutral-500 mt-0.5 truncate">
          {{ accountName(l.account_code) }}
        </div>
        <div v-else-if="l.account_code" class="text-xs text-danger-500 mt-0.5">
          {{ t('accounting.lines_editor.account_not_found') }}
        </div>
      </div>

      <input v-if="withDescription" v-model="l.description" :disabled="disabled" type="text"
        :placeholder="t('accounting.lines_editor.line_description')"
        class="w-40 h-10 px-2 border border-neutral-300 rounded-md text-sm shrink-0" />

      <span v-if="l.is_red_storno" class="text-xs text-danger-600">{{ t('accounting.journal.red_storno') }}</span>
      <input v-model.number="l.amount" :disabled="disabled || accountsOnly" type="number" step="0.01" min="0"
        class="w-28 h-10 px-2 border border-neutral-300 rounded-md text-sm font-mono text-right shrink-0"
        :class="postingForm ? 'max-sm:w-18' : ''" :aria-label="t('accounting.manual.amount')" />

      <button v-if="!accountsOnly" type="button" class="h-10 px-2 text-neutral-400 hover:text-danger-500 shrink-0"
        :disabled="disabled || modelValue.length <= minLines" @click="removeLine(i)">×</button>

      <div v-if="postingForm" class="grid w-full gap-1.5 sm:grid-cols-3 text-xs text-neutral-600">
        <label v-if="postingForm === 'single'" class="min-w-0">
          <span class="mb-1 block">{{ t('accounting.posting_preview.pair_number') }}</span>
          <input v-model.number="l.pair_no" :disabled="disabled" type="number" min="1" max="65535" step="1"
            class="h-9 w-full rounded-md border border-neutral-300 px-2 text-sm" data-test="posting-line-pair" />
        </label>
        <label class="min-w-0">
          <span class="mb-1 block">{{ t('accounting.manual.cost_center') }}</span>
          <input v-model="l.cost_center" :disabled="disabled" type="text" maxlength="50"
            class="h-9 w-full rounded-md border border-neutral-300 px-2 text-sm" data-test="posting-line-cost-center" />
        </label>
        <label class="min-w-0">
          <span class="mb-1 block">{{ t(postingForm === 'single' ? 'accounting.pairs.col_text' : 'accounting.lines_editor.line_description') }}</span>
          <input :value="l.line_text" :disabled="disabled" type="text" maxlength="255"
            class="h-9 w-full rounded-md border border-neutral-300 px-2 text-sm" data-test="posting-line-text" @input="updateLineText(i, $event)" />
        </label>
      </div>
    </div>

    <button v-if="!disabled && !accountsOnly" type="button" class="text-xs text-primary-600 hover:underline" @click="addLine">
      + {{ t('accounting.lines_editor.add_line') }}
    </button>

    <div class="text-xs space-y-0.5 pt-1 border-t border-neutral-100">
      <div class="flex justify-between font-mono">
        <span class="text-neutral-500">{{ t('accounting.lines_editor.sums') }}</span>
        <span>{{ formatMoney(debitSum, 'CZK') }} / {{ formatMoney(creditSum, 'CZK') }}</span>
      </div>
      <div v-if="!balanced" class="text-danger-500">
        {{ t('accounting.lines_editor.unbalanced', { diff: formatMoney(Math.abs(diff), 'CZK') }) }}
      </div>
      <div v-else-if="!complete" class="text-warning-600">
        {{ t('accounting.lines_editor.incomplete') }}
      </div>
      <div v-else class="text-success-600">{{ t('accounting.lines_editor.ok') }}</div>
    </div>

    <datalist :id="accountListId">
      <option v-for="a in activeAccounts" :key="a.id" :value="a.account_code">
        {{ a.account_code }} - {{ a.name }}
      </option>
    </datalist>
  </div>
</template>
