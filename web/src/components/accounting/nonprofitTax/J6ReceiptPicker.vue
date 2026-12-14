<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6ReceiptCandidate, J6ReceiptCandidateFacts, J6ReceiptListing, J6ReceiptSourceCheck } from '@/api/nonprofitTaxJ6Types'
import { apiErrorCode } from '@/api/errors'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import { formLabel } from '@/components/ui/formStyles'
import { dateLabel, money } from './j6Labels'

/**
 * Výběr řádku přijetí (`facts.receipt.line_id`) z řádků, které nabídne server stejným pravidlem, jakým je ověří potvrzení.
 * Hodnota je číslo řádku deníku jako text; prázdná = bez odkazu.
 */
const props = defineProps<{
  supplierId: number
  periodId: number
  draftId: number
  /** Revize konceptu: kurzor nabídky je na ni vázaný, po uložení se nabídka načte znovu. */
  draftRevision: number
  sourceId: string
  /** Titul rozhodnutí; `gift` omezí nabídku na přijetí daru. */
  title: string
  /** Fakta rozhodnutí (volba osvobození, účel majetku): nabídka je posoudí stejně jako potvrzení. */
  facts?: J6ReceiptCandidateFacts
  modelValue: string
  label: string
  /** Řádek přijetí určuje zdroj modulu fondů: výběr jen ukáže, který to je. */
  locked?: boolean
  disabled?: boolean
  /** Plocha může otevřít obnovu konceptu (zastaralé podklady nabídky přijetí). */
  canRestore?: boolean
  /**
   * Ověření podkladů pro otevřené rozhodnutí řádku: editor ho drží i po skrytí výběru (jiný titul), aby návrat výběru ani
   * souběžné načtení podklady znovu neověřovaly. Bez něj má výběr vlastní (zahodí ho jiný řádek, koncept nebo revize).
   */
  sourceCheck?: J6ReceiptSourceCheck
}>()
const emit = defineEmits<{
  'update:modelValue': [value: string]; failed: [error: unknown]
  /** Uživatel chce obnovit koncept, protože nabídku nad zastaralými podklady nejde sestavit. */
  restore: []
  /** Vybraný řádek přijetí nemá potvrzené zacházení: rozhodnutí musí doložit zacházení v roce přijetí. */
  'update:needsEvidence': [value: boolean]
  /**
   * Stav vybraného odkazu v nabídce: `pending` = nabídka se načítá nebo dočítá, není známé, zda řádek potřebuje doložení;
   * `unlisted` = ani po dočtení všech stránek ho nabídka neuvádí, potvrzení by ho odmítlo. Editor takový odkaz neuloží.
   * `stale` = server nabídku odmítl, protože koncept je vůči deníku zastaralý nebo vznikl podle dřívějších pravidel; odkaz
   * nejde ověřit, dokud se koncept neobnoví.
   */
  'update:listing': [value: J6ReceiptListing]
}>()
const { t, locale } = useI18n()

const candidates = ref<J6ReceiptCandidate[]>([])
const after = ref<string | null>(null)
const loading = ref(false)
const loaded = ref(false)
/**
 * Načtení nabídky selhalo: kurzor stránky, kterou zopakuje tlačítko Zkusit znovu (null = od začátku). Uložený odkaz zatím
 * zůstává `pending` (nejde poznat, zda ho nabídka uvádí), proto chybu ukazuje přímo u pole, ať je zřejmé, proč uložení čeká.
 */
const failed = ref<{ cursor: string | null } | null>(null)
/**
 * Server nabídku odmítl kódem, kterému pomůže jen obnova konceptu: `nonprofit_tax_draft_source_stale` (deník se od založení
 * konceptu změnil) nebo `nonprofit_tax_draft_rules_changed` (koncept podle dřívějších pravidel v období s řádky fondu).
 * Nic se nenabízí a opakování nepomůže; po obnově se nabídka načte znovu (nová revize).
 */
const RESTORE_CODES = ['nonprofit_tax_draft_source_stale', 'nonprofit_tax_draft_rules_changed'] as const
const restoreCode = ref<typeof RESTORE_CODES[number] | null>(null)
const sourceStale = computed(() => restoreCode.value !== null)
/** Lhůta ověření podkladů serveru (120 s) s rezervou na zpoždění odpovědi. */
const RECEIPT_SOURCE_CHECK_TTL_MS = 110_000
let ownCheck: J6ReceiptSourceCheck = { token: null, tokenAt: 0, pending: null, refused: null }
/**
 * Stránka nabídky s ověřením podkladů nejvýš jednou: načtení bez tokenu počká na běžící ověření a token uloží každá
 * odpověď (i zahozená novějším načtením nebo po skrytí výběru), protože patří k témuž ověření. Odmítnutí kvůli obnově
 * konceptu token zahodí.
 */
async function fetchPage(next: string | null) {
  const check = props.sourceCheck ?? ownCheck
  // Token starší než lhůta serveru (J6ReceiptCandidates::SOURCE_CHECK_TTL, s rezervou) už ověření nenese: načtení po ní
  // ověřuje a souběžná načtení na něj počkají jako na první ověření.
  if (check.token && Date.now() - check.tokenAt >= RECEIPT_SOURCE_CHECK_TTL_MS) check.token = null
  // Po neúspěchu běžícího ověření pokračuje jen první čekající, ostatní počkají na jeho ověření.
  while (!check.token && !check.refused && check.pending) await check.pending.catch(() => undefined)
  // Koncept odmítnutý kvůli obnově zůstává zastaralý až do obnovy (nové revize): další ověření by jen znovu počítalo otisk.
  if (check.refused) throw check.refused
  // Kurzor další stránky nese ověření sám (server token vedle něj nečte): query zůstane krátká.
  const request = nonprofitTaxJ6Api.receiptCandidates(props.supplierId, props.periodId, props.draftId, props.sourceId,
    props.title.trim() || undefined, props.facts ?? {}, next, next ? null : check.token)
  const verifying = !check.token
  if (verifying) check.pending = request
  try {
    const page = await request
    if (page.source_check) {
      check.token = page.source_check
      check.tokenAt = Date.now() - (page.source_check_age ?? 0) * 1000
    }
    return page
  } catch (error) {
    if (RESTORE_CODES.some(code => code === apiErrorCode(error))) {
      check.token = null
      check.refused = error
    }
    throw error
  } finally {
    if (verifying && check.pending === request) check.pending = null
  }
}
let ticket = 0

const selected = computed(() => candidates.value.find(row => String(row.line_id) === props.modelValue) ?? null)
/** Uložený odkaz, který nabídka (zatím) nemá: buď je na další stránce, nebo už pravidlu nevyhovuje. */
watch(() => selected.value?.needs_treatment_evidence === true, value => emit('update:needsEvidence', value), { immediate: true })
const unlisted = computed(() => props.modelValue !== '' && !selected.value)
const listing = computed<J6ReceiptListing>(() => sourceStale.value ? 'stale'
  : !unlisted.value ? 'listed' : loaded.value && !after.value && !loading.value ? 'unlisted' : 'pending')
watch(listing, value => emit('update:listing', value), { immediate: true })

/** Hlavní řádek nabídky: doklad a popis; druhý řádek: datum, účet a zbývající částka. Hledá se i podle partnera. */
function rowLabel(row: J6ReceiptCandidate): string {
  return [row.document_no || row.account_code, row.description].filter(Boolean).join(' · ')
}
function rowSecondary(row: J6ReceiptCandidate): string {
  return [
    dateLabel(locale.value, row.date),
    [row.account_code, row.account_name].filter(Boolean).join(' '),
    t('nonprofitTaxJ6.receiptPicker.remaining', { amount: money(locale.value, row.remaining_cents) }),
  ].filter(Boolean).join(' · ')
}
/** Nabídka pro výběr; uložený řádek, který pravidlům už nevyhovuje, zůstane na konci, aby byl vidět. */
const options = computed(() => {
  const list = candidates.value.map(row => ({ value: String(row.line_id), label: rowLabel(row), secondary: rowSecondary(row),
    keywords: [row.partner, row.account_code, row.account_name, String(row.line_id)].filter(Boolean).join(' ') }))
  return unlisted.value && loaded.value && !after.value
    ? [...list, { value: props.modelValue, label: t('nonprofitTaxJ6.receiptPicker.unlisted') }]
    : list
})

async function load(cursor: string | null) {
  const mine = ++ticket
  loading.value = true
  failed.value = null
  restoreCode.value = null
  try {
    let next = cursor
    const found: J6ReceiptCandidate[] = []
    // Stránka může přijít prázdná s neprázdným kurzorem (server posoudí omezený počet řádků deníku na volání).
    do {
      const page = await fetchPage(next)
      if (mine !== ticket) return
      found.push(...page.rows)
      next = page.after !== next ? page.after : null
    } while (next && found.length === 0)
    candidates.value = cursor ? [...candidates.value, ...found] : found
    after.value = next
    loaded.value = true
  } catch (error) {
    if (mine === ticket) {
      const code = apiErrorCode(error)
      const restore = RESTORE_CODES.find(item => item === code)
      if (restore) {
        candidates.value = []
        after.value = null
        loaded.value = false
        restoreCode.value = restore
      } else failed.value = { cursor }
      emit('failed', error)
    }
  } finally {
    if (mine === ticket) loading.value = false
  }
}

let typing: ReturnType<typeof setTimeout> | undefined
function retry() {
  const cursor = failed.value?.cursor ?? null
  if (cursor) void load(cursor)
  else reload()
}
function reload() {
  candidates.value = []
  after.value = null
  loaded.value = false
  void load(null)
}
// Titul a fakta se píšou do polí: nabídka se načte až po chvíli bez psaní, ne po každém znaku.
watch(() => [props.title.trim(), JSON.stringify(props.facts ?? {})], () => {
  clearTimeout(typing)
  ticket++
  typing = setTimeout(reload, 400)
})
watch(() => [props.sourceId, props.draftId, props.draftRevision], (_, previous) => {
  clearTimeout(typing)
  // Ověření převzaté při zobrazení výběru platí; jiný řádek, koncept nebo revize vlastní ověření zahodí.
  if (previous) ownCheck = { token: null, tokenAt: 0, pending: null, refused: null }
  reload()
}, { immediate: true })
onBeforeUnmount(() => clearTimeout(typing))
// Uložený odkaz je na některé z dalších stránek: dočíst je, ať je vidět, který řádek to je.
watch([unlisted, after, loading], () => {
  if (unlisted.value && after.value && !loading.value && !failed.value && !sourceStale.value) void load(after.value)
})
</script>

<template>
  <div class="space-y-1">
    <label :class="formLabel">{{ label }}
      <SearchableSelect :model-value="modelValue || null" :options="options" data-test="receipt-line" :disabled="disabled || locked" class="mt-1" wrap-options
        :placeholder="t(loading && !loaded ? 'nonprofitTaxJ6.loading' : 'nonprofitTaxJ6.choose')" :aria-label="label"
        :no-results-label="t('common.no_results')" :clear-label="t('nonprofitTaxJ6.clearChoice')"
        :truncated="!!after" :truncated-label="t('nonprofitTaxJ6.receiptPicker.truncated')"
        @update:model-value="value => emit('update:modelValue', value ?? '')" />
    </label>
    <div v-if="sourceStale" role="alert" data-test="receipt-line-stale" class="flex flex-wrap items-center gap-2 text-sm text-warning-800">
      <span class="min-w-0 flex-1">{{ t(restoreCode === 'nonprofit_tax_draft_rules_changed' ? 'nonprofitTaxJ6.receiptPicker.rulesChanged' : 'nonprofitTaxJ6.receiptPicker.sourceStale') }}</span>
      <button type="button" class="whitespace-nowrap" :class="btnOutline('warning')" data-test="receipt-line-restore" :disabled="!canRestore" @click="emit('restore')">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.uturn" /></svg>{{ t('nonprofitTaxJ6.restore.open') }}
      </button>
    </div>
    <div v-if="failed" role="alert" data-test="receipt-line-failed" class="flex flex-wrap items-center gap-2 text-sm text-danger-700">
      <span class="min-w-0 flex-1">{{ t('nonprofitTaxJ6.receiptPicker.failed') }}</span>
      <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" data-test="receipt-line-retry" :disabled="loading" @click="retry">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.cycle" /></svg>{{ t('nonprofitTaxJ6.tryAgain') }}
      </button>
    </div>
    <p v-if="loaded && !candidates.length && !after" data-test="receipt-line-empty" class="text-sm text-warning-800">{{ t('nonprofitTaxJ6.receiptPicker.empty') }}</p>
    <p v-if="unlisted && loaded && !after" data-test="receipt-line-unlisted-hint" class="text-sm text-warning-800">{{ t('nonprofitTaxJ6.receiptPicker.unlistedHint') }}</p>
    <p v-if="selected?.needs_treatment_evidence" data-test="receipt-line-unconfirmed" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.receiptPicker.unconfirmed') }}</p>
    <p v-if="selected?.decided_in_draft" data-test="receipt-line-draft" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.receiptPicker.decidedInDraft') }}</p>
    <p v-if="selected?.from_profit" data-test="receipt-line-profit" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.receiptPicker.fromProfit') }}</p>
    <button v-if="after && !locked" type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" data-test="receipt-line-more" :disabled="loading" @click="load(after)">
      <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.receiptPicker.more') }}
    </button>
  </div>
</template>
