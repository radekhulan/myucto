<script setup lang="ts">
import { ref, reactive, computed, inject, watch, onMounted, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { accountingApi, type ChartAccount } from '@/api/accounting'
import { accountPickerOptions } from '@/utils/chartAccountOptions'
import { useToast } from '@/composables/useToast'
import { useHotkey } from '@/composables/useHotkey'
import { formatMoney, formatDate } from '@/composables/useFormat'
import type { BankTransaction } from '@/api/bank'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import { cashWarningAction, cashWarningMessage } from '@/api/cashErrors'
import {
  bankPostingApi, bankPostingErrorMessage,
  type AiManualPostingSuggestion, type BankPostingRule, type BankPostingRulePayload, type BankTransactionPostingPreview, type PostResult,
} from '@/api/bankPosting'
import AutomationBadge from '@/components/automation/AutomationBadge.vue'
import ConfidenceLabel from '@/components/automation/ConfidenceLabel.vue'
import DensityToggle from '@/components/ui/DensityToggle.vue'
import BankAppearanceHint from './BankAppearanceHint.vue'
import RuleForm from './RuleForm.vue'
import RuleTemplatesModal from './RuleTemplatesModal.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { bankAppearanceKey } from './bankAppearance'

/** Saldokonta — do PRAVIDLA nepatří (H2). Jednorázové ruční zaúčtování je smí. */
const SALDO_PREFIXES = ['311', '321', '314', '324', '325']
/** Bankovní strana zápisu je vždy 221* (R6) — back-end to vynucuje, nabídka to respektuje. */
const BANK_PREFIX = '221'

const props = defineProps<{ tx: BankTransaction; currency: string; canRequestDocument?: boolean }>()
const emit = defineEmits<{ posted: [{ result: PostResult; debit: string; credit: string }]; close: []; 'request-document': [] }>()

const { t } = useI18n()
const toast = useToast()
const router = useRouter()
const appearance = inject(bankAppearanceKey, null)
const idPrefix = `post-transaction-${useId()}`
const debitListId = `${idPrefix}-debit`
const creditListId = `${idPrefix}-credit`
const splitListId = `${idPrefix}-split`

const isIncoming = computed(() => props.tx.amount > 0)
const absAmount = computed(() => Math.abs(props.tx.amount))

const accounts = ref<ChartAccount[]>([])
const accountByCode = computed<Record<string, ChartAccount>>(() => {
  const m: Record<string, ChartAccount> = {}
  for (const a of accounts.value) m[a.account_code] = a
  return m
})
const activeAccounts = computed(() => accountPickerOptions(accounts.value))
function isSaldo(code: string): boolean {
  return SALDO_PREFIXES.some(p => code.startsWith(p))
}
// Bankovní strana (incoming → MD, outgoing → D) smí být jen 221*. Zúžená nabídka
// je jediné místo, kde se uživatel dozví, na které analytiky 221 firma účtuje —
// v seznamu 278 účtů se ztratí.
const bankOptions = computed(() => accountPickerOptions(accounts.value, a => a.account_code.startsWith(BANK_PREFIX)))
// Protiúčet: CELÁ osnova včetně saldokont. Ruční zaúčtování je jednorázový úkon
// člověka, který doklad má — na rozdíl od pravidla (H2) saldokonto zakázané nemá,
// stejně jako ho nemá rozúčtování na víc řádků. Filtrovat ho z nabídky znamenalo,
// že po napsání „311" nepřišla ŽÁDNÁ nápověda: ani syntetika, ani 311.100.
const counterOptions = activeAccounts

const debit = ref(props.tx.posting?.debit_account_code ?? '')
const credit = ref(props.tx.posting?.credit_account_code ?? '')
const previewLoading = ref(true)
const previewError = ref<string | null>(null)
const matchedLines = ref<BankTransactionPostingPreview['lines']>([])
const matchFingerprint = ref<string | null>(null)
const debitEdited = ref(false)
const creditEdited = ref(false)
const splitEdited = ref(false)
let applyingPreview = false
watch(debit, () => { if (!applyingPreview) debitEdited.value = true }, { flush: 'sync' })
watch(credit, () => { if (!applyingPreview) creditEdited.value = true }, { flush: 'sync' })
const description = ref(props.tx.description ?? props.tx.counterparty_name ?? '')
const note = ref('')
const aiOpen = ref(false)
const aiQuery = ref('')
const aiLoading = ref(false)
const aiSuggestion = ref<AiManualPostingSuggestion | null>(null)
const aiError = ref<string | null>(null)
const aiAvailable = ref(false)
// Nejistý pohyb (AI návrh jen ke kontrole nebo neobvyklá částka): s AI nabídneme vyžádání
// chybějícího dokladu od klienta a krátké vysvětlení. Bez AI se nic z toho neukáže.
const isAnomaly = computed(() => (props.tx.posting?.note ?? '').startsWith('anomaly'))
const uncertainReasoning = computed(() => {
  const text = (aiSuggestion.value?.reasoning ?? props.tx.posting?.ai_reasoning ?? '').trim()
  return text.startsWith('looks_like:') ? t('automation.ai.looks_like') : text
})
const showUncertain = computed(() => aiAvailable.value && (isAnomaly.value
  || props.tx.posting?.ai_confidence_band === 'review'
  || aiSuggestion.value?.confidence_band === 'review'))
function requestDocument() {
  emit('request-document')
  emit('close')
}

function accountName(code: string): string {
  return accountByCode.value[code]?.name ?? ''
}
const debitValid = computed(() => !!debit.value && !!accountByCode.value[debit.value])
const creditValid = computed(() => !!credit.value && !!accountByCode.value[credit.value])

/** Strana, na kterou musí padnout banka: příchozí = MD, odchozí = D (R6). */
const bankSideCode = computed(() => (isIncoming.value ? debit.value : credit.value))
const counterSideCode = computed(() => (isIncoming.value ? credit.value : debit.value))
/** Chybu bankovní strany hlásil dřív až back-end po odeslání — teď je vidět hned. */
const bankSideValid = computed(() => bankSideCode.value.startsWith(BANK_PREFIX))
/**
 * Holé „221" back-end přesměruje na analytiku vlastního účtu výpisu (221.100 …),
 * stejně jako u automatiky. Bez téhle věty vypadá předvyplněná syntetika jako
 * chyba a uživatel ji „opravuje" ručně.
 */
const bankSideRoutedToAnalytic = computed(() => bankSideCode.value === BANK_PREFIX)
/** Pravidlo se saldokontem back-end odmítne (H2) — nabízet ho u takové kontace nemá smysl. */
const counterIsSaldo = computed(() => !!counterSideCode.value && isSaldo(counterSideCode.value))

// ── Rozúčtování na víc řádků ──────────────────────────────────────────────────
// Dvojice MD/D z principu neumí případ, kde se částka řádku liší od částky pohybu: prodej cenných
// papírů (pořizovací cena ≠ tržba), kurzový rozdíl, rozpad platby na víc účtů. Obě strany tam
// dostanou tutéž částku.
//
// Rozúčtování se nabízí i u CIZÍ MĚNY: zápis je vždy v CZK a kurz uživatel počítat nemusí —
// korunový ekvivalent posílá back-end (amount_czk/fx_rate, týž kurz, jakým pohyb zaúčtuje).
// Bez toho nejde zaúčtovat cizoměnová úhrada korunové faktury (311 D v částce předpisu,
// 221 MD kurzem dne, rozdíl na 563/663) — automatika ten případ odmítá.
const isForeign = computed(() => !!props.currency && props.currency !== 'CZK')
const fxRate = computed(() => props.tx.fx_rate ?? null)
/** Částka pohybu v CZK — základ pro celé rozúčtování (u korunového pohybu = částka výpisu). */
const absAmountCzk = computed(() => {
  if (!isForeign.value) return absAmount.value
  const czk = props.tx.amount_czk
  if (czk != null) return Math.abs(czk)
  return fxRate.value != null ? Math.round(absAmount.value * fxRate.value * 100) / 100 : null
})
/** Bez kurzu neznáme korunovou částku → rozúčtování by se nedalo vyvážit na výpis. */
const canSplit = computed(() => absAmountCzk.value != null)
type SplitLine = { account_code: string; side: 'debit' | 'credit'; amount: number | null }
const splitMode = ref(false)
const splitLines = ref<SplitLine[]>([])
watch([splitMode, splitLines], () => { if (!applyingPreview) splitEdited.value = true }, { deep: true, flush: 'sync' })
// #59 — rozúčtování cizoměnového pohybu zadané v měně pohybu; koruny dopočítá server.
const canSplitInForeign = computed(() => isForeign.value && fxRate.value != null && absAmountCzk.value != null)
const splitInForeign = ref(false)
const splitUnit = computed(() => (splitInForeign.value ? props.currency : 'CZK'))

function defaultSplitLines(): SplitLine[] {
  // Předvyplň bankovní stranu částkou pohybu — ta je daná a nemění se.
  // Protistrana zůstane u cizí měny prázdná: v korunách se její částka (předpis faktury)
  // od bankovní nohy liší o kurzový rozdíl, takže předvyplnit ji by bylo zavádějící.
  const bank = splitInForeign.value ? absAmount.value : (absAmountCzk.value ?? 0)
  return [
    { account_code: bankSideCode.value, side: isIncoming.value ? 'debit' : 'credit', amount: bank },
    { account_code: '', side: isIncoming.value ? 'credit' : 'debit', amount: isForeign.value ? null : bank },
  ]
}

function toggleSplit() {
  if (!canSplit.value) return
  splitMode.value = !splitMode.value
  if (splitMode.value && splitLines.value.length === 0) {
    splitLines.value = defaultSplitLines()
  }
}
watch(splitInForeign, () => {
  if (splitMode.value && !applyingPreview) splitLines.value = defaultSplitLines()
})

/**
 * Haléře s obchodním zaokrouhlením — shodně s BankPostingService::centsToCzk. Násobí se
 * v haléřích a šum plovoucí čárky odstraní předzaokrouhlení na 4 místa, jinak by
 * 180,98 × 24,25 = 4 388,765 vyšlo 4 388,76.
 */
function roundCents(cents: number): number {
  return Math.round(Number(cents.toFixed(4)))
}

/**
 * Korunové částky řádků zadaných v cizí měně — zrcadlí BankPostingService::foreignManualLines,
 * aby uživatel viděl přesně to, co server zaúčtuje: banka dostane korunový ekvivalent výpisu,
 * protiúčty kurz dne a haléřový rozdíl vyrovná největší protiúčet.
 */
const splitForeignCzk = computed(() => {
  const rate = fxRate.value ?? 0
  const lines = splitLines.value
  const czkCents = lines.map(l => (l.amount != null && l.amount > 0 ? roundCents(l.account_code.startsWith(BANK_PREFIX)
    ? (absAmountCzk.value ?? 0) * 100 * l.amount / absAmount.value
    : Math.round(l.amount * 100) * rate) : null))
  let roundedIndex: number | null = null
  let roundedDiff = 0
  const complete = czkCents.every(c => c != null)
  if (complete && splitDiff.value === 0 && splitBankOk.value) {
    const largest = (bank: boolean) => lines.reduce<number | null>((best, l, i) =>
      l.account_code.startsWith(BANK_PREFIX) === bank && (best === null || (l.amount ?? 0) > (lines[best].amount ?? 0)) ? i : best, null)
    const bankIdx = largest(true)
    const counterIdx = largest(false)
    if (bankIdx !== null && counterIdx !== null) {
      const sign = (i: number) => (lines[i].side === 'debit' ? 1 : -1)
      const bankNet = lines.reduce((s, l, i) => s + (l.account_code.startsWith(BANK_PREFIX) ? czkCents[i]! * sign(i) : 0), 0)
      const bankFix = roundCents(splitBankExpectedCzk.value * 100) - bankNet
      czkCents[bankIdx] = czkCents[bankIdx]! + bankFix * sign(bankIdx)
      const diff = lines.reduce((s, _l, i) => s + czkCents[i]! * sign(i), 0)
      czkCents[counterIdx] = czkCents[counterIdx]! - diff * sign(counterIdx)
      roundedIndex = diff !== 0 ? counterIdx : null
      roundedDiff = Math.abs(diff) / 100
    }
  }
  return { czk: czkCents.map(c => (c == null ? null : c / 100)), roundedIndex, roundedDiff }
})
const splitForeignSaldo = computed(() =>
  splitInForeign.value && splitLines.value.some(l => !!l.account_code && isSaldo(l.account_code)))
function addSplitLine() {
  splitLines.value.push({ account_code: '', side: isIncoming.value ? 'credit' : 'debit', amount: null })
}
function removeSplitLine(i: number) {
  splitLines.value.splice(i, 1)
}

const splitDebitSum = computed(() =>
  splitLines.value.filter(l => l.side === 'debit').reduce((s, l) => s + (l.amount ?? 0), 0))
const splitCreditSum = computed(() =>
  splitLines.value.filter(l => l.side === 'credit').reduce((s, l) => s + (l.amount ?? 0), 0))
const splitDiff = computed(() => Math.round((splitDebitSum.value - splitCreditSum.value) * 100) / 100)
/** Pohyb na 221 musí sedět na částku výpisu — jinak by se banka rozešla s výpisem. */
const splitBankNet = computed(() =>
  Math.round(splitLines.value
    .filter(l => l.account_code.startsWith('221'))
    .reduce((s, l) => s + (l.amount ?? 0) * (l.side === 'debit' ? 1 : -1), 0) * 100) / 100)
const splitBankExpectedCzk = computed(() => {
  const czk = absAmountCzk.value ?? 0
  return isIncoming.value ? czk : -czk
})
const splitBankExpected = computed(() => {
  if (!splitInForeign.value) return splitBankExpectedCzk.value
  return isIncoming.value ? absAmount.value : -absAmount.value
})
const splitBankOk = computed(() => Math.abs(splitBankNet.value - splitBankExpected.value) < 0.005)
const splitValid = computed(() =>
  canSplit.value
  && splitLines.value.length >= 2
  && splitLines.value.every(l => !!accountByCode.value[l.account_code] && (l.amount ?? 0) > 0)
  && splitDiff.value === 0
  && splitBankOk.value
  && !splitForeignSaldo.value)

const canSubmit = computed(() =>
  !previewLoading.value && !previewError.value
  && (matchedLines.value.length > 0
    || (splitMode.value ? splitValid.value : debitValid.value && creditValid.value && bankSideValid.value)))

// Volitelné pravidlo z této platby
const withRule = ref(false)
const rulePayload = reactive<BankPostingRulePayload>(buildRulePrefill())
function buildRulePrefill(): BankPostingRulePayload {
  const base = absAmount.value
  const frag = (props.tx.description ?? '').slice(0, 40)
  return {
    name: props.tx.counterparty_name ?? '',
    is_active: true,
    direction: isIncoming.value ? 'incoming' : 'outgoing',
    counterparty_account: props.tx.counterparty_account,
    counterparty_bank: props.tx.counterparty_bank,
    variable_symbol: props.tx.variable_symbol,
    message_contains: frag || null,
    amount_min: Math.floor(base * 0.9),
    amount_max: Math.ceil(base * 1.1),
    priority: 100,
    operation_type: null,
    auto_amount_cap: null,
    applies_currency: props.tx.currency || 'CZK',
    counterparty_prefix: null,
    debit_account_code: debit.value,
    credit_account_code: credit.value,
    description: null,
    mode: 'suggest',
  }
}
function toggleRule() {
  withRule.value = !withRule.value
  if (withRule.value) {
    // sync aktuálně zadané účty do pravidla
    rulePayload.debit_account_code = debit.value
    rulePayload.credit_account_code = credit.value
  }
}
// Přepnutí protiúčtu na saldokonto po zaškrtnutí by jinak nechalo zaškrtnuté pravidlo,
// které back-end odmítne (rule_saldo_forbidden) — a s ním se rollbackne i celý zápis.
watch(counterIsSaldo, (saldo) => { if (saldo) withRule.value = false })

const saving = ref(false)
const submitError = ref<string | null>(null)
useHotkey('escape', () => { if (!saving.value) emit('close') })

function postingError(e: unknown): string {
  const code = apiErrorCode(e)
  if (!code) return bankPostingErrorMessage(e, t)
  const message = apiErrorMessage(e, '') || bankPostingErrorMessage(e, t)
  return `${message} (${code})`
}

async function requestAiSuggestion() {
  const query = aiQuery.value.trim()
  if (!query || aiLoading.value) return
  aiLoading.value = true
  aiSuggestion.value = null
  aiError.value = null
  try {
    aiSuggestion.value = await bankPostingApi.aiSuggest(props.tx.id, query)
  } catch (e) {
    const response = (e as { response?: { status?: number; data?: { error?: { code?: string } } } }).response
    const errorCode = response?.data?.error?.code ?? ''
    const unavailableCodes = ['ai_disabled', 'ai_unavailable', 'dpa_required', 'dpa_not_confirmed', 'source_muted', 'daily_limit']
    aiError.value = errorCode === 'invalid_accounts'
      ? 'automation.ai.manual_query_invalid_accounts'
      : (response?.status === 404 || unavailableCodes.includes(errorCode)
          ? 'automation.ai.manual_query_unavailable'
          : 'automation.ai.manual_query_error')
  } finally {
    aiLoading.value = false
  }
}

function applyAiSuggestion() {
  if (!aiSuggestion.value) return
  debit.value = aiSuggestion.value.debit_account_code
  credit.value = aiSuggestion.value.credit_account_code
}

// Nabídka firemních šablon (bank_rule_templates) přímo v zaúčtovacím modalu - dřív byla
// jen na stránce správy pravidel (RuleTemplatesModal). Instanciace šablony založí i reálné
// pravidlo (stejně jako v BankPostingRules.vue), MD/D se navíc rovnou předvyplní pro tuto platbu.
const templatesOpen = ref(false)
function onTemplateApplied(rule: BankPostingRule) {
  templatesOpen.value = false
  debit.value = rule.debit_account_code
  credit.value = rule.credit_account_code
  toast.success(t('bank.templates.applied'))
}

async function submit() {
  if (!canSubmit.value || saving.value) return
  saving.value = true
  submitError.value = null
  try {
    const payload = matchedLines.value.length > 0
      ? { from_match: true as const, match_fingerprint: matchFingerprint.value ?? undefined, description: description.value || undefined }
      : splitMode.value
      ? {
          lines: splitLines.value.map(l => ({
            account_code: l.account_code, side: l.side, amount: l.amount ?? 0,
          })),
          ...(splitInForeign.value ? { amounts_in_foreign: true } : {}),
          description: description.value || undefined,
        }
      : {
          debit_account_code: debit.value,
          credit_account_code: credit.value,
          description: description.value || undefined,
          // pravidlo dává smysl jen u opakovatelné dvojice MD/D, ne u jednorázového rozúčtování
          ...(withRule.value ? { create_rule: { ...rulePayload } } : {}),
        }
    const res = await bankPostingApi.postTransaction(props.tx.id, payload)
    toast.success(t('bank.posting.posted_done'))
    for (const w of res.warnings ?? []) toast.warning(cashWarningMessage(w, t), cashWarningAction(w, t, router))
    if (note.value.trim() !== '' && res.journal_entry_id) {
      // Zápis už existuje; nepovedená poznámka ho nesmí shodit, jen se ohlásí.
      try {
        await accountingApi.createJournalNote(res.journal_entry_id, note.value.trim())
      } catch (e: any) {
        toast.error(e?.response?.data?.error?.message || t('bank.note.save_failed'))
      }
    }
    const primaryLines = matchedLines.value.length ? matchedLines.value : splitMode.value ? splitLines.value : null
    const primary = primaryLines
      ? {
          debit: primaryLines.find(l => l.side === 'debit')?.account_code ?? '',
          credit: primaryLines.find(l => l.side === 'credit')?.account_code ?? '',
        }
      : { debit: debit.value, credit: credit.value }
    emit('posted', { result: res, ...primary })
  } catch (e) {
    submitError.value = postingError(e)
  } finally {
    saving.value = false
  }
}

async function loadPreview() {
  try {
    const preview = await bankPostingApi.previewTransaction(props.tx.id)
    if (preview.reason || (preview.matched && preview.lines.length === 0)) {
      previewError.value = postingError({ response: { data: { error: { code: preview.reason, message: preview.message } } } })
      return
    }
    const debitLine = preview.lines.find(l => l.side === 'debit')
    const creditLine = preview.lines.find(l => l.side === 'credit')
    const simple = preview.lines.length === 2 && debitLine && creditLine
      && Math.abs(debitLine.amount - creditLine.amount) < 0.005
      && absAmountCzk.value != null && Math.abs(debitLine.amount - absAmountCzk.value) < 0.005
    const hasTrace = preview.lines.some(line => line.currency_code != null || line.fx_rate != null || line.amount_foreign != null)
    const samePaymentTrace = simple && isForeign.value && fxRate.value != null
      && preview.lines.every(line => line.currency_code === props.currency
        && line.fx_rate === fxRate.value && line.amount_foreign === absAmount.value)
    if (preview.matched && ((hasTrace && !samePaymentTrace) || (preview.lines.length && !simple && isForeign.value))) {
      if (!preview.match_fingerprint) {
        previewError.value = bankPostingErrorMessage({ response: { data: { error: { code: 'cross_currency_manual_only' } } } }, t)
        return
      }
      matchedLines.value = preview.lines
      matchFingerprint.value = preview.match_fingerprint
      return
    }
    applyingPreview = true
    if (!debitEdited.value && !props.tx.posting?.debit_account_code) {
      debit.value = simple ? debitLine.account_code : (isIncoming.value ? preview.bank_account_code ?? '' : '')
    }
    if (!creditEdited.value && !props.tx.posting?.credit_account_code) {
      credit.value = simple ? creditLine.account_code : (isIncoming.value ? '' : preview.bank_account_code ?? '')
    }
    if (preview.lines.length && !simple && !splitEdited.value && !debitEdited.value && !creditEdited.value
      && !props.tx.posting?.debit_account_code && !props.tx.posting?.credit_account_code) {
      splitInForeign.value = false
      splitLines.value = preview.lines.map(line => ({ ...line }))
      splitMode.value = true
    }
  } catch (e) {
    previewError.value = postingError(e)
  } finally {
    applyingPreview = false
    previewLoading.value = false
  }
}

onMounted(async () => {
  void loadPreview()
  const [loadedAccounts, aiAvailability] = await Promise.all([
    accountingApi.listAccounts(),
    bankPostingApi.aiAvailability().catch(() => ({ available: false })),
  ])
  accounts.value = loadedAccounts
  aiAvailable.value = aiAvailability.available
})
</script>

<template>
  <div class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
    <div class="bank-posting-panel bg-surface rounded-xl shadow-lg max-w-md w-full max-h-[85vh] overflow-y-auto overflow-x-hidden p-5 text-left whitespace-normal"
      role="dialog" aria-modal="true" :aria-labelledby="`${idPrefix}-title`" :data-document-density="appearance?.density.value" data-test="bank-posting-modal">
      <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
        <h3 :id="`${idPrefix}-title`" class="text-lg font-semibold mb-1">{{ t('bank.posting.modal_title') }}</h3>
        <DensityToggle v-if="appearance" :ctrl="appearance" document-appearance data-test="document-density-toggle" />
      </div>

      <div class="bank-posting-content">
      <!-- Kontext transakce -->
      <p class="bank-posting-context text-xs text-neutral-500 mb-3 font-mono">
        <span :class="isIncoming ? 'text-success-600' : 'text-danger-500'">
          {{ isIncoming ? '+' : '−' }}{{ formatMoney(absAmount, currency) }}
        </span>
        · {{ formatDate(tx.posted_at) }}
        <span v-if="tx.counterparty_name" class="text-neutral-400"> · {{ tx.counterparty_name }}</span>
      </p>
      <p v-if="tx.description" class="bank-posting-context text-xs text-neutral-500 font-mono mb-3 truncate">{{ tx.description }}</p>
      <p v-if="previewLoading" role="status" class="text-xs text-neutral-500 mb-3">{{ t('common.loading') }}</p>
      <p v-if="previewError" role="alert" class="text-sm text-danger-600 mb-3">{{ previewError }}</p>

      <p v-if="isForeign && !matchedLines.length" class="text-xs text-neutral-500 mb-3">
        {{ t('bank.posting.foreign_hint') }}
      </p>

      <!-- Účty MD/D (jednoduchá dvojice) -->
      <div v-if="!splitMode && !matchedLines.length">
        <div class="grid grid-cols-2 gap-2">
          <div class="bank-posting-field">
            <label :for="`${idPrefix}-debit-account`" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('bank.posting.debit') }}</label>
            <input :id="`${idPrefix}-debit-account`" v-model="debit" :list="debitListId" type="text" data-test="posting-debit"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono text-left" />
            <div v-if="debit && accountByCode[debit]" class="text-xs text-neutral-500 mt-0.5 truncate">{{ accountName(debit) }}</div>
            <div v-else-if="debit" class="text-xs text-danger-500 mt-0.5">{{ t('bank.posting.err_account_not_found') }}</div>
          </div>
          <div class="bank-posting-field">
            <label :for="`${idPrefix}-credit-account`" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('bank.posting.credit') }}</label>
            <input :id="`${idPrefix}-credit-account`" v-model="credit" :list="creditListId" type="text" data-test="posting-credit"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono text-left" />
            <div v-if="credit && accountByCode[credit]" class="text-xs text-neutral-500 mt-0.5 truncate">{{ accountName(credit) }}</div>
            <div v-else-if="credit" class="text-xs text-danger-500 mt-0.5">{{ t('bank.posting.err_account_not_found') }}</div>
          </div>
        </div>
        <p v-if="!bankSideValid" class="text-xs text-danger-500 mt-1">{{ t('bank.posting.err_rule_bank_side') }}</p>
        <p v-else-if="bankSideRoutedToAnalytic" class="text-xs text-neutral-500 mt-1">
          {{ t('bank.posting.bank_analytic_hint') }}
        </p>
        <button type="button" class="mt-2 text-xs text-primary-600 hover:underline" @click="templatesOpen = true">
          {{ t('bank.posting.use_template') }}
        </button>
      </div>

      <!-- Rozúčtování na víc řádků -->
      <div v-else-if="!matchedLines.length" class="space-y-2">
        <!-- U cizí měny ukaž, z čeho korunový základ vznikl — uživatel kurz nepočítá, ale musí ho vidět. -->
        <p v-if="isForeign && fxRate" class="text-xs text-neutral-500 font-mono">
          {{ t(splitInForeign ? 'bank.posting.split_fx_basis_foreign' : 'bank.posting.split_fx_basis', {
            foreign: formatMoney(absAmount, currency),
            rate: fxRate,
            czk: formatMoney(absAmountCzk ?? 0, 'CZK'),
            currency,
          }) }}
        </p>
        <label v-if="canSplitInForeign" class="flex items-center gap-2 text-xs text-neutral-700 cursor-pointer">
          <input v-model="splitInForeign" type="checkbox" data-test="posting-split-foreign" class="rounded border-neutral-300" />
          {{ t('bank.posting.split_in_foreign', { currency }) }}
        </label>
        <div v-for="(l, i) in splitLines" :key="i" class="bank-posting-line flex items-start gap-1.5">
          <select v-model="l.side" class="h-10 px-2 border border-neutral-300 rounded-md text-xs shrink-0">
            <option value="debit">{{ t('bank.posting.debit') }}</option>
            <option value="credit">{{ t('bank.posting.credit') }}</option>
          </select>
          <div class="flex-1 min-w-0">
            <input v-model="l.account_code" :list="splitListId" type="text" data-test="posting-split" :placeholder="t('bank.posting.split_account')"
              class="w-full h-10 px-2 border border-neutral-300 rounded-md text-sm font-mono text-left" />
            <div v-if="l.account_code && accountByCode[l.account_code]" class="text-xs text-neutral-500 mt-0.5 truncate">
              {{ accountName(l.account_code) }}
            </div>
            <div v-else-if="l.account_code" class="text-xs text-danger-500 mt-0.5">{{ t('bank.posting.err_account_not_found') }}</div>
          </div>
          <div class="bank-posting-line-amount w-28 shrink-0">
            <input v-model.number="l.amount" type="number" step="0.01" min="0"
              class="w-full h-10 px-2 border border-neutral-300 rounded-md text-sm font-mono text-right" />
            <div v-if="splitInForeign && splitForeignCzk.czk[i] != null"
              class="text-[11px] text-neutral-500 font-mono text-right mt-0.5 whitespace-nowrap">
              = {{ formatMoney(splitForeignCzk.czk[i]!, 'CZK') }}
            </div>
          </div>
          <button type="button" class="h-10 px-2 text-neutral-400 hover:text-danger-500 shrink-0"
            :disabled="splitLines.length <= 2" @click="removeSplitLine(i)">×</button>
        </div>
        <button type="button" class="text-xs text-primary-600 hover:underline" @click="addSplitLine">
          + {{ t('bank.posting.split_add_line') }}
        </button>

        <!-- Kontroly: vyváženost a shoda banky s výpisem -->
        <div class="text-xs space-y-0.5 pt-1 border-t border-neutral-100">
          <div class="bank-posting-sums flex justify-between font-mono">
            <span class="text-neutral-500">{{ t('bank.posting.split_sums') }}</span>
            <span>{{ formatMoney(splitDebitSum, splitUnit) }} / {{ formatMoney(splitCreditSum, splitUnit) }}</span>
          </div>
          <div v-if="splitDiff !== 0" class="text-danger-500">
            {{ t('bank.posting.split_unbalanced', { diff: formatMoney(Math.abs(splitDiff), splitUnit) }) }}
          </div>
          <div v-else-if="!splitBankOk" class="text-danger-500">
            {{ t('bank.posting.split_bank_mismatch', {
              got: formatMoney(splitBankNet, splitUnit), want: formatMoney(splitBankExpected, splitUnit) }) }}
          </div>
          <div v-else-if="splitForeignSaldo" class="text-danger-500">{{ t('bank.posting.split_foreign_saldo') }}</div>
          <div v-else class="text-success-600">{{ t('bank.posting.split_ok') }}</div>
          <div v-if="splitInForeign && splitForeignCzk.roundedIndex !== null" class="text-neutral-500">
            {{ t('bank.posting.split_rounding', {
              diff: formatMoney(splitForeignCzk.roundedDiff, 'CZK'),
              account: splitLines[splitForeignCzk.roundedIndex]?.account_code ?? '' }) }}
          </div>
        </div>
      </div>

      <button v-if="canSplit && !matchedLines.length" type="button" class="mt-2 text-xs text-primary-600 hover:underline" @click="toggleSplit">
        {{ splitMode ? t('bank.posting.split_off') : t('bank.posting.split_on') }}
      </button>
      <!-- Plná osnova (rozúčtování i protiúčet dvojice) — analytiky před svou syntetikou. -->
      <datalist :id="splitListId">
        <option v-for="a in activeAccounts" :key="a.id" :value="a.account_code">
          {{ a.account_code }} - {{ a.name }}
        </option>
      </datalist>
      <datalist :id="debitListId">
        <option v-for="a in (isIncoming ? bankOptions : counterOptions)" :key="a.id" :value="a.account_code">
          {{ a.account_code }} - {{ a.name }}
        </option>
      </datalist>
      <datalist :id="creditListId">
        <option v-for="a in (isIncoming ? counterOptions : bankOptions)" :key="a.id" :value="a.account_code">
          {{ a.account_code }} - {{ a.name }}
        </option>
      </datalist>
      <BankAppearanceHint v-if="!splitMode && !matchedLines.length" class="text-xs text-neutral-500 mt-1">
        {{ t('bank.posting.saldo_manual_hint') }}
      </BankAppearanceHint>

      <!-- Popis -->
      <div class="bank-posting-field bank-posting-section mt-3">
        <label :for="`${idPrefix}-description`" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('accounting.manual.description') }}</label>
        <input :id="`${idPrefix}-description`" v-model="description" type="text" class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
      </div>

      <!-- Poznámka se uloží k zápisu v deníku hned po zaúčtování — je pak vidět
           u pohybu, v deníku i u hrazeného dokladu (panel Souvisí). -->
      <div class="bank-posting-field bank-posting-section mt-3">
        <label :for="`${idPrefix}-note`" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('bank.note.field') }}</label>
        <textarea :id="`${idPrefix}-note`" v-model="note" rows="2" maxlength="5000" data-test="post-note"
          :placeholder="t('bank.note.field_placeholder')"
          class="w-full px-3 py-2 border border-neutral-300 rounded-md text-sm resize-y" />
      </div>

      <section v-if="showUncertain" data-test="ai-uncertain" class="mt-3 rounded-md border border-warning-200 bg-warning-50 p-3 text-sm">
        <div class="flex flex-wrap items-center gap-2">
          <AutomationBadge variant="ai" />
          <span class="font-medium text-neutral-800">{{ t('bank.posting.ai_uncertain_title') }}</span>
        </div>
        <p class="mt-1 text-xs text-neutral-700">{{ isAnomaly ? t('automation.reason.anomaly') : t('bank.posting.ai_uncertain_hint') }}</p>
        <p v-if="uncertainReasoning" class="mt-1 text-xs text-neutral-600">{{ t('automation.ai.reasoning_prefix') }} {{ uncertainReasoning }}</p>
        <button v-if="canRequestDocument" type="button" data-test="ai-request-document"
          class="mt-2 inline-flex h-9 cursor-pointer items-center gap-2 rounded-md border border-warning-500 px-3 text-sm font-medium text-warning-700 hover:bg-warning-100"
          @click="requestDocument">
          {{ t('bank.posting.ai_request_document') }}
        </button>
      </section>

      <section v-if="aiAvailable && !matchedLines.length" class="mt-3 min-w-0 max-w-full whitespace-normal break-words rounded-md border border-neutral-200">
        <button type="button" class="flex w-full cursor-pointer items-center justify-between gap-3 p-3 text-left hover:bg-neutral-50" :aria-expanded="aiOpen" @click="aiOpen = !aiOpen">
          <span class="flex min-w-0 flex-wrap items-center gap-2">
            <AutomationBadge variant="ai" />
            <span class="text-sm font-medium text-neutral-700">{{ t('automation.ai.manual_query_title') }}</span>
          </span>
          <svg class="h-4 w-4 shrink-0 text-neutral-500 transition-transform" :class="aiOpen ? 'rotate-180' : ''" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.168l3.71-3.938a.75.75 0 1 1 1.08 1.04l-4.25 4.5a.75.75 0 0 1-1.08 0l-4.25-4.5a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd" /></svg>
        </button>
        <div v-if="aiOpen" class="min-w-0 space-y-3 border-t border-neutral-200 p-3 whitespace-normal break-words">
          <p class="whitespace-normal break-words text-xs text-neutral-600">{{ t('automation.ai.manual_query_hint') }}</p>
          <p class="whitespace-normal break-words rounded-md bg-warning-50 p-2 text-xs text-warning-700">{{ t('automation.ai.manual_query_privacy') }}</p>
          <textarea v-model="aiQuery" rows="3" :placeholder="t('automation.ai.manual_query_placeholder')" class="w-full resize-y rounded-md border border-neutral-300 px-3 py-2 text-sm" @keydown.ctrl.enter.prevent="requestAiSuggestion" />
          <button type="button" :disabled="!aiQuery.trim() || aiLoading" class="inline-flex h-9 cursor-pointer items-center gap-2 rounded-md bg-primary-600 px-3 text-sm font-medium text-white hover:bg-primary-700 disabled:cursor-not-allowed disabled:bg-neutral-300" @click="requestAiSuggestion">
            <span aria-hidden="true">✦</span>
            {{ aiLoading ? t('common.loading') : t('automation.ai.manual_query_submit') }}
          </button>
          <p v-if="aiError" class="whitespace-normal break-words rounded-md bg-danger-50 p-2 text-xs text-danger-600">{{ t(aiError) }}</p>
          <div v-if="aiSuggestion" class="rounded-md border border-warning-200 bg-warning-50/50 p-3">
            <div class="flex flex-wrap items-center gap-2">
              <AutomationBadge variant="ai" />
              <ConfidenceLabel :confidence="aiSuggestion.confidence" :raw="aiSuggestion.raw_confidence" :band="aiSuggestion.confidence_band ?? 'review'" />
            </div>
            <div class="mt-2 flex flex-wrap items-center gap-2 text-sm font-medium text-neutral-700">
              <span class="font-mono">{{ t('bank.posting.debit') }} {{ aiSuggestion.debit_account_code }}</span>
              <span aria-hidden="true">→</span>
              <span class="font-mono">{{ t('bank.posting.credit') }} {{ aiSuggestion.credit_account_code }}</span>
            </div>
            <p v-if="aiSuggestion.reasoning" class="mt-2 whitespace-normal break-words text-xs text-neutral-600">{{ aiSuggestion.reasoning }}</p>
            <button type="button" class="mt-3 inline-flex h-9 cursor-pointer items-center gap-2 rounded-md border border-success-500 px-3 text-sm font-medium text-success-600 hover:bg-success-50" @click="applyAiSuggestion">
              <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M16.704 5.29a1 1 0 0 1 .006 1.414l-7.25 7.31a1 1 0 0 1-1.42.002l-3.75-3.75a1 1 0 1 1 1.414-1.414l3.04 3.04 6.542-6.596a1 1 0 0 1 1.418-.006Z" clip-rule="evenodd" /></svg>
              {{ t('automation.ai.manual_query_apply') }}
            </button>
          </div>
        </div>
      </section>

      <!-- Live náhled zápisu -->
      <div class="bank-posting-preview bank-posting-section mt-3 border border-neutral-200 rounded-md p-3">
        <div class="text-xs font-medium text-neutral-500 uppercase mb-1.5">{{ t('bank.posting.preview_title') }}</div>
        <table class="w-full text-sm">
          <tbody v-if="matchedLines.length" data-test="posting-match-preview">
            <tr v-for="(line, index) in matchedLines" :key="index" class="text-neutral-700">
              <td class="py-0.5 font-mono text-left">{{ t(line.side === 'debit' ? 'bank.posting.debit' : 'bank.posting.credit') }} {{ line.account_code }}</td>
              <td class="py-0.5 text-right font-mono">
                {{ formatMoney(line.amount, 'CZK') }}
                <span v-if="line.amount_foreign != null && line.currency_code" class="block text-xs text-neutral-500">
                  {{ formatMoney(line.amount_foreign, line.currency_code) }}
                </span>
              </td>
            </tr>
          </tbody>
          <tbody v-else-if="splitMode">
            <tr v-for="(line, index) in splitLines" :key="index">
              <td class="py-0.5 font-mono text-left" :class="accountByCode[line.account_code] ? 'text-neutral-700' : 'text-danger-500'">
                {{ t(line.side === 'debit' ? 'bank.posting.debit' : 'bank.posting.credit') }} {{ line.account_code || '—' }}
              </td>
              <td class="py-0.5 text-right font-mono text-neutral-700">{{ formatMoney(line.amount ?? 0, splitUnit) }}</td>
            </tr>
          </tbody>
          <tbody v-else>
            <tr>
              <td class="py-0.5 font-mono text-left" :class="debitValid ? 'text-neutral-700' : 'text-danger-500'">
                {{ t('bank.posting.debit') }} {{ debit || '—' }}
              </td>
              <td class="py-0.5 text-right font-mono text-neutral-700">{{ formatMoney(absAmount, currency) }}</td>
            </tr>
            <tr>
              <td class="py-0.5 font-mono text-left" :class="creditValid ? 'text-neutral-700' : 'text-danger-500'">
                {{ t('bank.posting.credit') }} {{ credit || '—' }}
              </td>
              <td class="py-0.5 text-right font-mono text-neutral-700">{{ formatMoney(absAmount, currency) }}</td>
            </tr>
          </tbody>
        </table>
        <div class="text-xs text-neutral-400 mt-1">{{ formatDate(tx.posted_at) }} · {{ description || '—' }}</div>
      </div>

      <!-- Volitelné pravidlo — jen u dvojice MD/D bez saldokonta; jinak ho back-end založit nedovolí. -->
      <label v-if="!splitMode && !matchedLines.length" class="flex items-center gap-2 mt-3 text-sm cursor-pointer"
        :class="counterIsSaldo ? 'text-neutral-400 cursor-not-allowed' : 'text-neutral-700'">
        <input type="checkbox" :checked="withRule" :disabled="counterIsSaldo" @change="toggleRule" class="rounded border-neutral-300" />
        {{ t('bank.posting.create_rule_checkbox') }}
      </label>
      <p v-if="!splitMode && !matchedLines.length && counterIsSaldo" class="text-xs text-neutral-500 mt-0.5">{{ t('bank.posting.saldo_hint') }}</p>
      <div v-if="withRule && !splitMode && !matchedLines.length" class="mt-3 border-t border-neutral-200 pt-3">
        <RuleForm :model-value="rulePayload" :accounts="accounts" mode="create" :base-amount="absAmount" @update:model-value="Object.assign(rulePayload, $event)" />
      </div>

      </div>
      <p v-if="submitError" role="alert" class="mt-3 text-sm text-danger-600 break-words">{{ submitError }}</p>
      <div class="bank-posting-actions flex flex-wrap justify-end gap-2 pt-4">
        <button @click="emit('close')" :disabled="saving"
          :class="btnOutline('neutral')">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.x" /></svg>
          {{ t('common.cancel') }}
        </button>
        <button @click="submit" :disabled="!canSubmit || saving"
          :class="btnFilled('primary')">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.check" /></svg>
          {{ saving ? '…' : t('bank.posting.action_post') }}
        </button>
      </div>
    </div>

    <RuleTemplatesModal v-if="templatesOpen" @applied="onTemplateApplied" @close="templatesOpen = false" />
  </div>
</template>

<style scoped>
.bank-posting-panel[data-document-density="compact"] {
  container: bank-posting / inline-size;
  display: flex;
  flex-direction: column;
  padding: .75rem;
  overflow: hidden;
  overflow-wrap: anywhere;
}

[data-document-density="compact"] .bank-posting-content {
  min-height: 0;
  overflow-x: hidden;
  overflow-y: auto;
  padding-block: .25rem;
}

[data-document-density="compact"] .bank-posting-context { margin-block-end: .375rem; }
[data-document-density="compact"] .bank-posting-section { margin-block-start: .5rem; }
[data-document-density="compact"] .bank-posting-preview { padding: .5rem; }
[data-document-density="compact"] .bank-posting-actions {
  flex: none;
  padding-block-start: .625rem;
  border-block-start: 1px solid var(--color-neutral-200);
}
[data-document-density="compact"] .bank-posting-line-amount { width: min(7rem, 34%); }
[data-document-density="compact"] .bank-posting-sums { flex-wrap: wrap; gap: .25rem .5rem; }

@media (pointer: coarse) {
  .bank-posting-actions > button { min-height: 2.5rem; }
}

[data-document-density="compact"] :is(.bank-posting-field, .bank-posting-line) :is(input, select) {
  min-width: 0;
  height: var(--document-control-height, 2rem);
}

@container bank-posting (min-width: 22rem) {
  .bank-posting-field {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1.65fr);
    gap: .25rem .5rem;
    align-items: baseline;
  }

  .bank-posting-field > label { margin-block-end: 0; }
  .bank-posting-field > div { grid-column: 2; }
}
</style>
