<script setup lang="ts">
import { journalAmount } from '@/utils/journalAmount'
/**
 * Náhled kontace před zaúčtováním dokladu.
 *
 * Do zavedení tohohle popupu se doklad zaúčtoval rovnou po `confirm()` a uživatel návrh
 * nikdy neviděl. U dokladu v cizí měně nebo v přenesené daňové povinnosti má zápis víc
 * než dva řádky a slepé odklepnutí je přesně ten úkon, po kterém se chyba hledá zpětně
 * v deníku.
 *
 * Návrh přichází ze serveru z TÝCHŽ builderů, které zápis opravdu vyrobí — vlastní
 * dopočet na klientovi by se s nimi rozešel a byl by horší než žádný náhled.
 */
import { ref, computed, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  accountingApi, postingErrorMessage,
  type PostingPreview, type ChartAccount, type JournalTemplateSummary, type PurchaseAiSuggestion,
} from '@/api/accounting'
import Modal from '../ui/Modal.vue'
import DateInput from '../ui/DateInput.vue'
import JournalLinesEditor, { type EditorLine } from './JournalLinesEditor.vue'
import { btnOutline, btnFilled } from '../ui/buttonStyles'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { expenseRulesApi, type ExpenseKind } from '@/api/expenseRules'
import { useToast } from '@/composables/useToast'
import { purchaseInvoicesApi } from '@/api/purchaseInvoices'
import { apiErrorCode } from '@/api/errors'
import { apiErrorText, explicitPairProblem, PAIR_ERROR_CODES } from '@/utils/entryForm'
import ConfidenceLabel from '../automation/ConfidenceLabel.vue'

const props = defineProps<{
  open: boolean
  source: 'invoices' | 'purchase-invoices'
  docId: number
  /** Popisek dokladu do hlavičky (číslo faktury). */
  docLabel?: string | null
}>()

const emit = defineEmits<{
  close: []
  posted: []
}>()

const { t } = useI18n()
const toast = useToast()

const preview = ref<PostingPreview | null>(null)
const loading = ref(false)
const posting = ref(false)
const error = ref('')
const entryDate = ref('')
const entryDateInputId = useId()
const dateForm = ref<HTMLFormElement | null>(null)
let previewRequest: AbortController | null = null

const totals = computed(() => {
  const rows = preview.value?.lines ?? []
  const debit = rows.filter(l => l.side === 'debit').reduce((s, l) => s + journalAmount(l), 0)
  const credit = rows.filter(l => l.side === 'credit').reduce((s, l) => s + journalAmount(l), 0)
  return { debit, credit }
})

// ── Editace návrhu ─────────────────────────────────────────────────────────
// Zápis se posílá s vlastními řádky JEN když účetní návrh opravdu upravila. Neupravený
// návrh jde původní cestou, kdy si kontaci staví server — ta je ověřená a nemá smysl ji
// obcházet jen proto, že popup umí editovat.
const editing = ref(false)
const lines = ref<EditorLine[]>([])
const accounts = ref<ChartAccount[]>([])
let accountsDate = ''
const description = ref('')
const editorRef = ref<InstanceType<typeof JournalLinesEditor> | null>(null)

const isPurchase = computed(() => props.source === 'purchase-invoices')
const postingForm = computed(() => preview.value?.entry_form
  ?? (preview.value?.lines.some(line => line.pair_no != null) ? 'single' : 'composite'))
const proposedEditableLines = computed(() => preview.value?.editable_lines ?? preview.value?.lines ?? [])
const editingForm = computed(() => preview.value?.editable_lines ? 'composite' : postingForm.value)
const pairProblem = computed(() => (editing.value ? editingForm.value : postingForm.value) === 'single'
  ? explicitPairProblem(editing.value ? lines.value : preview.value?.lines ?? [])
  : null)
const pairProblemMessage = computed(() => {
  const problem = pairProblem.value
  if (!problem) return ''
  if (!editing.value) return t('accounting.error.single_unpaired')
  const text = t(`accounting.error.${problem.code}`)
  return problem.pairNo ? `${t('accounting.pairs.pair_label', { n: problem.pairNo })}: ${text}` : text
})

function errorText(error: unknown): string {
  const code = apiErrorCode(error)
  return (PAIR_ERROR_CODES as readonly string[]).includes(code ?? '')
    ? apiErrorText(error, t)
    : postingErrorMessage(t, error)
}

async function startEditing(): Promise<void> {
  const proposal = preview.value
  if (!proposal || dateForm.value?.reportValidity() === false) return
  try {
    const chart = accountsDate === proposal.entry_date ? accounts.value
      : await accountingApi.listAccounts({ asOf: proposal.entry_date })
    if (!props.open || preview.value !== proposal || !dateIsCurrent.value || posting.value) return
    accounts.value = chart
    accountsDate = proposal.entry_date
  } catch (e) {
    if (props.open && preview.value === proposal) error.value = errorText(e)
    return
  }
  lines.value = proposedEditableLines.value.map(l => ({
    account_code: l.account_code,
    side: l.side as 'debit' | 'credit',
    amount: l.amount,
    is_red_storno: l.is_red_storno,
    pair_no: l.pair_no,
    cost_center: l.cost_center,
    line_text: l.line_text,
  }))
  editing.value = true
}

function cancelEditing(): void {
  editing.value = false
  lines.value = []
}

// ── Šablony ručních zápisů ─────────────────────────────────────────────────
const templates = ref<JournalTemplateSummary[]>([])
const templatesOpen = ref(false)
const templateQuery = ref('')

/** Filtr přes název i popis — účetní si šablonu pamatuje spíš podle obsahu než jména. */
const filteredTemplates = computed(() => {
  const q = templateQuery.value.trim().toLowerCase()
  if (!q) return templates.value
  return templates.value.filter(t =>
    t.name.toLowerCase().includes(q) || (t.description ?? '').toLowerCase().includes(q))
})

async function openTemplates(): Promise<void> {
  if (templates.value.length === 0) {
    templates.value = await accountingApi.listJournalTemplates()
  }
  templateQuery.value = ''
  templatesOpen.value = true
}

// ── „Příště účtovat stejně" ────────────────────────────────────────────────
// Pravidlo klasifikace výdaje z opravené kontace. Nabízet místo toho VÝBĚR z existujících
// pravidel by nedávalo smysl: návrh v popupu je právě jejich výstupem, takže „použij
// pravidlo" by dělalo totéž co vypsat účet, jen přes další kliknutí. Chybí opačný směr —
// aby oprava, kterou účetní udělá teď, platila i příště.
const createRule = ref(false)

/**
 * Nákladový účet z kontace: jediný řádek MD, který není DPH. Když jich je víc (rozúčtování
 * na střediska), pravidlo se nenabízí — neslo by jen jeden účet a který, to by byl dohad.
 */
const expenseLine = computed(() => {
  const debits = lines.value.filter(l => l.side === 'debit' && !l.account_code.startsWith('343'))
  return debits.length === 1 ? debits[0] : null
})
const costAccount = computed(() => expenseLine.value?.account_code || null)

const proposedCostAccount = computed<string | null>(() => {
  const debits = proposedEditableLines.value.filter(l => l.side === 'debit' && !l.account_code.startsWith('343'))
  return debits.length === 1 ? debits[0].account_code : null
})

/** Nabídka dává smysl jen když účetní účet OPRAVDU změnila — jinak pravidlo nic nemění. */
const canCreateRule = computed(() =>
  editing.value
  && !!preview.value?.rule_basis
  && !!costAccount.value
  && costAccount.value !== proposedCostAccount.value)

/**
 * Šablona přinese ÚČTY a strany; částky se dopočítat nedají, takže se přebírají
 * z návrhu podle strany. Šablona s jiným počtem řádků než návrh částky nedostane —
 * rozpočítat celkovou částku mezi neznámé řádky by byl dohad.
 */
async function applyTemplate(id: number): Promise<void> {
  const original = preview.value
  const detail = await accountingApi.getJournalTemplate(id)
  if (!editing.value || preview.value !== original || posting.value) return
  const sameShape = detail.lines.length === lines.value.length
  lines.value = detail.lines.map((l, i) => {
    const pairNo = editingForm.value === 'single' ? l.pair_no : undefined
    const previous = lines.value[i]
    const keepPrevious = sameShape && previous?.side === l.side
      && (editingForm.value === 'composite' || (pairNo != null && previous.pair_no === pairNo))
    return {
      account_code: l.account_code,
      side: l.side,
      amount: l.default_amount ?? (keepPrevious ? previous.amount : null),
      is_red_storno: keepPrevious ? previous.is_red_storno : undefined,
      pair_no: pairNo,
      cost_center: l.cost_center ?? (keepPrevious ? previous.cost_center : null),
      line_text: l.line_text ?? (keepPrevious ? previous.line_text : null),
    }
  })
  templatesOpen.value = false
}

// ── AI dotaz na kontaci ────────────────────────────────────────────────────
const aiOpen = ref(false)
const aiQuery = ref('')
const aiLoading = ref(false)
const aiError = ref('')
const aiSuggestion = ref<PurchaseAiSuggestion | null>(null)

async function askAi(): Promise<void> {
  const q = aiQuery.value.trim()
  if (q.length < 3 || aiLoading.value) return
  aiLoading.value = true
  aiError.value = ''
  aiSuggestion.value = null
  try {
    aiSuggestion.value = await accountingApi.purchaseAiSuggest(props.docId, q)
  } catch (e: unknown) {
    const code = apiErrorCode(e)
    aiError.value = code === 'invalid_accounts'
      ? t('accounting.posting_preview.ai_invalid_accounts')
      : code === 'low_confidence'
        ? t('accounting.posting_preview.ai_low_confidence')
        : t('accounting.posting_preview.ai_unavailable')
  } finally {
    aiLoading.value = false
  }
}

/**
 * AI navrhuje jen nákladový účet, použít ho lze jen na jednoznačný řádek nákladu.
 */
function applyAiSuggestion(): void {
  const suggestion = aiSuggestion.value
  const code = suggestion?.debit_account_code
  const target = expenseLine.value
  if (!suggestion || !code || !target) return
  target.account_code = code
  // Použitý návrh se potvrdí: započte se do úspěšnosti AI a zaúčtování ho najde i tehdy,
  // když účetní řádky ještě upraví. Selhání potvrzení nesmí zrušit už provedenou změnu řádku.
  if (suggestion.suggestion_id) {
    void purchaseInvoicesApi.acceptAiPostingSuggestion(suggestion.suggestion_id).catch(() => undefined)
  }
}

async function load(date?: string): Promise<void> {
  previewRequest?.abort()
  const request = new AbortController()
  previewRequest = request
  loading.value = true
  error.value = ''
  preview.value = null
  editing.value = false
  lines.value = []
  aiSuggestion.value = null
  aiQuery.value = ''
  try {
    const result = await accountingApi.postingPreview(props.source, props.docId, date, request.signal)
    if (request.signal.aborted) return
    preview.value = result
    entryDate.value = result.entry_date
    description.value = ''
  } catch (e: any) {
    if (!request.signal.aborted) error.value = errorText(e)
  } finally {
    if (!request.signal.aborted) loading.value = false
  }
}

watch(() => [props.open, props.docId, props.source] as const, ([open], _, onCleanup) => {
  if (!open) return
  entryDate.value = ''
  void load()
  onCleanup(() => previewRequest?.abort())
}, { immediate: true })

const dateIsCurrent = computed(() => entryDate.value === preview.value?.entry_date)
const differentYear = computed(() => preview.value
  && preview.value.entry_date.slice(0, 4) !== preview.value.document_date.slice(0, 4))

function refreshDate(): void {
  if (entryDate.value && !dateIsCurrent.value && !loading.value && !posting.value) {
    void load(entryDate.value)
  }
}

const canPost = computed(() => {
  if (!preview.value || !dateIsCurrent.value || loading.value || posting.value || preview.value.already_posted || pairProblem.value) return false
  return editing.value ? (editorRef.value?.valid ?? false) : preview.value.balanced
})

async function confirmPost(): Promise<void> {
  if (!canPost.value || dateForm.value?.reportValidity() === false) return
  posting.value = true
  error.value = ''
  try {
    const body = editing.value
      ? {
          description: description.value || undefined,
          lines: lines.value.map(l => ({
            account_code: l.account_code,
            side: l.side,
            amount: l.amount ?? 0,
            is_red_storno: l.is_red_storno,
            pair_no: editingForm.value === 'single' ? l.pair_no ?? undefined : undefined,
            cost_center: l.cost_center?.trim() || undefined,
            line_text: l.line_text?.trim() || undefined,
          })),
        }
      : undefined
    if (isPurchase.value) {
      await accountingApi.postPurchase(props.docId, { ...body, entry_date: entryDate.value })
    } else {
      await accountingApi.postInvoice(props.docId, body)
    }
    // Pravidlo se zakládá AŽ po úspěšném zaúčtování a jeho selhání zaúčtování neruší —
    // doklad je zaúčtovaný správně i bez pravidla, kdežto opačné pořadí by při chybě
    // zápisu nechalo v systému pravidlo odvozené z kontace, která nikdy nevznikla.
    if (createRule.value && canCreateRule.value) {
      const basis = preview.value!.rule_basis!
      try {
        await expenseRulesApi.createRule({
          name: `${basis.vendor_name} → ${costAccount.value}`.slice(0, 120),
          vendor_client_id: basis.vendor_client_id,
          vendor_name_contains: null,
          description_contains: null,
          amount_min: null,
          amount_max: null,
          expense_kind: basis.expense_kind as ExpenseKind,
          target_account_code: costAccount.value,
          application_mode: 'auto',
          priority: 100,
          is_active: true,
        })
        toast.success(t('accounting.posting_preview.rule_created'))
      } catch {
        toast.error(t('accounting.posting_preview.rule_failed'))
      }
    }
    emit('posted')
    emit('close')
  } catch (e: any) {
    error.value = errorText(e)
  } finally {
    posting.value = false
  }
}
</script>

<template>
  <Modal v-if="open" :title="t('accounting.posting_preview.title')" width-class="max-w-3xl" @close="emit('close')">
    <div class="space-y-4">
      <p v-if="docLabel" class="text-sm text-neutral-600">
        {{ t('accounting.posting_preview.document') }}: <span class="font-mono">{{ docLabel }}</span>
      </p>

      <form v-if="isPurchase && !editing && !preview?.already_posted" ref="dateForm"
        class="flex flex-wrap items-end gap-2" @submit.prevent="refreshDate">
        <div class="flex flex-col gap-1 text-sm text-neutral-600">
          <label :for="entryDateInputId">{{ t('accounting.posting_preview.entry_date') }}</label>
          <DateInput v-model="entryDate" :input-id="entryDateInputId" required :disabled="loading || posting" />
        </div>
        <button type="submit" :class="btnOutline('neutral')"
          :disabled="!entryDate || dateIsCurrent || loading || posting">
          {{ t('accounting.posting_preview.refresh_date') }}
        </button>
      </form>

      <div v-if="loading" class="text-sm text-neutral-500">{{ t('common.loading') }}</div>

      <div v-if="error" class="px-3 py-2 rounded-md bg-danger-50 border border-danger-500/30 text-danger-600 text-sm">
        {{ error }}
      </div>

      <template v-if="preview && !loading">
        <!-- Už zaúčtovaný doklad se neúčtuje podruhé; server je sice idempotentní,
             ale uživatel to má vědět dřív, než klikne. -->
        <div v-if="preview.already_posted"
          class="px-3 py-2 rounded-md bg-warning-50 border border-warning-500/30 text-warning-700 text-sm">
          {{ t('accounting.posting_preview.already_posted', { id: preview.already_posted }) }}
        </div>

        <div v-if="!isPurchase || editing || preview.already_posted" class="text-sm text-neutral-600">
          {{ t('accounting.posting_preview.entry_date') }}: <span class="font-mono">{{ preview.entry_date }}</span>
        </div>

        <p v-if="isPurchase && differentYear" class="text-sm text-warning-700">
          {{ t('accounting.posting_preview.different_year') }}
        </p>

        <!-- Editace návrhu: MD/D, rozúčtování na víc řádků, šablony, dotaz na AI. -->
        <template v-if="editing">
          <div class="flex flex-wrap items-center gap-2">
            <button type="button" :class="btnOutline('neutral')" @click="openTemplates">
              {{ t('accounting.posting_preview.use_template') }}
            </button>
            <button v-if="isPurchase" type="button" :class="btnOutline('neutral')" @click="aiOpen = !aiOpen">
              {{ t('accounting.posting_preview.ask_ai') }}
            </button>
            <button type="button" class="text-xs text-neutral-500 hover:underline ml-auto" @click="cancelEditing">
              {{ t('accounting.posting_preview.back_to_proposal') }}
            </button>
          </div>

          <div v-if="templatesOpen" class="border border-neutral-200 rounded-md p-2 space-y-1">
            <!-- Filtr až od desítky šablon: u kratšího seznamu je rychlejší přečíst ho. -->
            <input v-if="templates.length > 10" v-model="templateQuery" type="text"
              :placeholder="t('accounting.posting_preview.template_search')"
              class="w-full h-9 px-2 mb-1 border border-neutral-300 rounded-md text-sm" />
            <div class="max-h-48 overflow-y-auto space-y-1">
              <p v-if="templates.length === 0" class="text-sm text-neutral-500">
                {{ t('accounting.posting_preview.no_templates') }}
              </p>
              <p v-else-if="filteredTemplates.length === 0" class="text-sm text-neutral-500">
                {{ t('accounting.posting_preview.no_template_match') }}
              </p>
              <button v-for="tpl in filteredTemplates" :key="tpl.id" type="button"
                class="block w-full text-left text-sm px-2 py-1 rounded hover:bg-neutral-100"
                @click="applyTemplate(tpl.id)">
                {{ tpl.name }}
                <span v-if="tpl.description" class="text-neutral-500"> - {{ tpl.description }}</span>
              </button>
            </div>
          </div>

          <div v-if="aiOpen && isPurchase" class="border border-neutral-200 rounded-md p-2 space-y-2">
            <p class="text-xs text-neutral-500">{{ t('accounting.posting_preview.ai_hint') }}</p>
            <div class="flex gap-2">
              <input v-model="aiQuery" type="text" :placeholder="t('accounting.posting_preview.ai_placeholder')"
                class="flex-1 h-10 px-2 border border-neutral-300 rounded-md text-sm"
                @keyup.enter="askAi" />
              <button type="button" :class="btnOutline('neutral')" :disabled="aiLoading || aiQuery.trim().length < 3"
                @click="askAi">
                {{ aiLoading ? t('common.loading') : t('accounting.posting_preview.ai_ask') }}
              </button>
            </div>
            <p v-if="aiError" class="text-sm text-danger-600">{{ aiError }}</p>
            <div v-if="aiSuggestion" class="text-sm flex items-center gap-2">
              <span class="font-mono">{{ aiSuggestion.debit_account_code }}</span>
              <ConfidenceLabel :confidence="aiSuggestion.confidence" :raw="aiSuggestion.raw_confidence" :band="aiSuggestion.confidence_band ?? 'review'" />
              <span v-if="aiSuggestion.reasoning" class="text-neutral-500 truncate" :title="aiSuggestion.reasoning">{{ aiSuggestion.reasoning }}</span>
              <button type="button" class="text-primary-600 hover:underline text-xs ml-auto shrink-0"
                :disabled="!expenseLine" @click="applyAiSuggestion">
                {{ t('accounting.posting_preview.ai_apply') }}
              </button>
            </div>
          </div>

          <label class="block text-sm">
            <span class="block text-neutral-500 mb-1">{{ t('accounting.posting_preview.description') }}</span>
            <input v-model="description" type="text"
              class="w-full h-10 px-2 border border-neutral-300 rounded-md text-sm" />
          </label>

          <p v-if="preview.editable_lines" class="text-sm text-neutral-600" data-test="posting-source-editing">
            {{ t('accounting.posting_preview.edit_source_before_routing') }}
          </p>
          <JournalLinesEditor ref="editorRef" v-model="lines" :accounts="accounts" :posting-form="editingForm"
            :disabled="posting" list-id="posting-coa" />

          <label v-if="canCreateRule" class="flex items-start gap-2 text-sm">
            <input v-model="createRule" type="checkbox" class="mt-0.5" />
            <span>
              {{ t('accounting.posting_preview.create_rule', {
                vendor: preview.rule_basis!.vendor_name,
                account: costAccount,
              }) }}
              <span class="block text-xs text-neutral-500">
                {{ t('accounting.posting_preview.create_rule_hint') }}
              </span>
            </span>
          </label>
        </template>

        <div v-else class="overflow-x-auto border border-neutral-200 rounded-md">
          <table class="min-w-full text-sm">
            <thead class="bg-neutral-50 text-neutral-500">
              <tr>
                <th class="px-3 py-2 text-left font-medium">{{ t('accounting.posting_preview.account') }}</th>
                <th class="px-3 py-2 text-right font-medium">{{ t('accounting.posting_preview.debit') }}</th>
                <th class="px-3 py-2 text-right font-medium">{{ t('accounting.posting_preview.credit') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100">
              <tr v-for="(l, i) in preview.lines" :key="i">
                <td class="px-3 py-2">
                  <span class="font-mono">{{ l.account_code }}</span>
                  <span v-if="l.account_name" class="text-neutral-500"> - {{ l.account_name }}</span>
                  <span v-if="l.pair_no != null" class="ml-2 inline-block rounded bg-neutral-100 px-1 text-xs text-neutral-700" data-test="posting-preview-pair">
                    {{ t('accounting.pairs.pair_label', { n: l.pair_no }) }}
                  </span>
                  <span v-if="l.cost_center" class="ml-2 text-xs text-neutral-400">{{ l.cost_center }}</span>
                  <span v-if="l.line_text" class="block text-xs text-neutral-500">{{ l.line_text }}</span>
                </td>
                <td class="px-3 py-2 text-right font-mono">
                  {{ l.side === 'debit' ? formatMoney(journalAmount(l), 'CZK') : '' }}
                </td>
                <td class="px-3 py-2 text-right font-mono">
                  {{ l.side === 'credit' ? formatMoney(journalAmount(l), 'CZK') : '' }}
                </td>
              </tr>
            </tbody>
            <tfoot class="border-t-2 border-neutral-300 font-semibold">
              <tr>
                <td class="px-3 py-2">{{ t('accounting.posting_preview.total') }}</td>
                <td class="px-3 py-2 text-right font-mono">{{ formatMoney(totals.debit, 'CZK') }}</td>
                <td class="px-3 py-2 text-right font-mono">{{ formatMoney(totals.credit, 'CZK') }}</td>
              </tr>
            </tfoot>
          </table>
        </div>

        <p v-if="pairProblemMessage" role="alert" class="rounded-md border border-warning-200 bg-warning-50 px-3 py-2 text-sm text-warning-700"
          data-test="posting-pair-problem">{{ pairProblemMessage }}</p>

        <p v-if="!editing && !preview.balanced"
          class="px-3 py-2 rounded-md bg-danger-50 border border-danger-500/30 text-danger-600 text-sm">
          {{ t('accounting.posting_preview.unbalanced') }}
        </p>

        <p v-if="!editing && preview.synthetic_with_analytics?.length" role="alert"
          class="rounded-md border border-warning-200 bg-warning-50 px-3 py-2 text-sm text-warning-700"
          data-test="posting-preview-synthetic-analytics">
          {{ t('accounting.posting_preview.synthetic_with_analytics', { accounts: preview.synthetic_with_analytics.join(', ') }) }}
          <RouterLink :to="{ path: '/utilities', query: { section: 'posting-rules' } }" class="ml-1 underline hover:text-warning-800">
            {{ t('accounting.posting_preview.open_posting_rules') }}
          </RouterLink>
        </p>

        <p v-if="!editing && preview.vat_period_mismatch" role="alert"
          class="rounded-md border border-warning-200 bg-warning-50 px-3 py-2 text-sm text-warning-700"
          data-test="posting-preview-vat-period-mismatch">
          {{ t('accounting.posting_preview.vat_period_mismatch', { entry: formatDate(preview.vat_period_mismatch.entry_date), vat: formatDate(preview.vat_period_mismatch.vat_date) }) }}
        </p>

        <div v-if="preview.dimension_routing?.length" class="text-xs text-neutral-600 space-y-1" data-test="posting-preview-dimension-routing">
          <p class="text-neutral-500">{{ t('accounting.posting_preview.dimension_routing') }}</p>
          <p v-for="(r, i) in preview.dimension_routing" :key="i" class="font-mono">
            {{ r.account_code }} ({{ r.side === 'debit' ? t('accounting.posting_preview.debit') : t('accounting.posting_preview.credit') }})
            → <span v-for="(target, j) in r.targets" :key="target.account_code">{{ j > 0 ? ', ' : '' }}{{ target.account_code }} {{ formatMoney(target.amount, 'CZK') }}</span>
          </p>
        </div>

        <p v-if="!editing && preview.ai_override" class="text-xs text-neutral-500">
          {{ t('accounting.posting_preview.ai_source', { account: preview.ai_override }) }}
        </p>
        <p class="text-xs text-neutral-500">
          {{ editing ? t('accounting.posting_preview.edited_hint') : t('accounting.posting_preview.hint') }}
        </p>
      </template>

      <div class="flex items-center justify-end gap-2 pt-2 border-t border-neutral-200">
        <button v-if="preview && !editing && !preview.already_posted" type="button" :class="btnOutline('neutral')"
          :disabled="!dateIsCurrent || posting"
          @click="startEditing">
          {{ t('accounting.posting_preview.edit') }}
        </button>
        <button type="button" :class="btnOutline('neutral')" @click="emit('close')">
          {{ t('common.cancel') }}
        </button>
        <button type="button" :class="btnFilled('primary')" :disabled="!canPost" @click="confirmPost">
          {{ t('accounting.posting_preview.confirm') }}
        </button>
      </div>
    </div>
  </Modal>
</template>
