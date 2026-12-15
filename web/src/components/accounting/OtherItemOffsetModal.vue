<script setup lang="ts">
/**
 * Vyrovnání ostatní pohledávky / závazku zápočtem (OtherItemOffsetService):
 *
 *   post   → zaúčtuje interní doklad zápočtu (pohledávka: protiúčet MD / účet položky D,
 *            závazek obráceně) a jeho řádek přiřadí jako úhradu,
 *   attach → zápočet je už zaúčtovaný (ruční zápis, interní doklad); vybraný řádek deníku
 *            na účtu položky se jen přiřadí.
 *
 * Částečné vyrovnání je povolené, výchozí částka je zbývající dluh.
 *
 * Eurová položka: částka se zadává v EUR. Před potvrzením náhled ukáže kurz dne, uvolněnou
 * účetní hodnotu, hodnotu protiúčtu a kurzový rozdíl (563/663). Přiřadit lze jen celý řádek
 * s eurovou stopou; řádek bez ní nebo s jinou účetní hodnotou dialog odkáže na zaúčtování.
 */
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { otherItemsApi, type OtherItem, type OtherItemOffsetContext, type OtherItemOffsetLine, type OtherItemOffsetPreview } from '@/api/otherItems'
import { accountingApi, type ChartAccount } from '@/api/accounting'
import { apiErrorCode } from '@/api/errors'
import { useToast } from '@/composables/useToast'
import { formatDate, formatMoney, formatNumber } from '@/composables/useFormat'
import Modal from '@/components/ui/Modal.vue'
import DateInput from '@/components/ui/DateInput.vue'
import ChartAccountSelect from '@/components/accounting/ChartAccountSelect.vue'
import OpsTabBar from '@/components/property/payments/operations/OpsTabBar.vue'
import { ICONS, btnFilled, btnOutline, btnOutlineSm } from '@/components/ui/buttonStyles'
import { appIsoDate } from '@/utils/date'
import { useFormBaseline } from '@/composables/useUnsavedGuard'

type Tab = 'post' | 'attach'

const props = defineProps<{
  item: OtherItem
  /** Zaúčtovat interní doklad smí jen s právem zaúčtování deníku. */
  canPost: boolean
  /** Přiřadit existující zápis smí jen s právem zápisu do deníku. */
  canAttach: boolean
  /** Přeúčtovat položku (jiný účet) smí detail; dialog na to odkáže u nevhodného účtu. */
  canRepost?: boolean
}>()

const emit = defineEmits<{
  (e: 'close'): void
  (e: 'done', item: OtherItem): void
  (e: 'repost'): void
}>()

const { t, te } = useI18n()
const toast = useToast()

const tabs = computed(() => [
  ...(props.canPost ? [{ key: 'post', label: t('other_items.offset.tab_post') }] : []),
  ...(props.canAttach ? [{ key: 'attach', label: t('other_items.offset.tab_attach') }] : []),
])
const tab = ref<Tab>(props.canPost ? 'post' : 'attach')
const context = ref<OtherItemOffsetContext | null>(null)
const accounts = ref<ChartAccount[]>([])
const loading = ref(true)
const saving = ref(false)
const error = ref('')
/** Kód poslední chyby: podle něj dialog nabídne cestu k nápravě (záložka, kurzy, přeúčtování). */
const errorCode = ref('')

const accountCode = ref('')
const date = ref(appIsoDate())
const amount = ref<number | null>(null)
const note = ref('')

const search = ref('')
const lines = ref<OtherItemOffsetLine[]>([])
const linesLoading = ref(false)
const linesLoaded = ref(false)
const selectedLine = ref<OtherItemOffsetLine | null>(null)
let searchTimer: ReturnType<typeof setTimeout> | null = null
let linesRequest = 0

const preview = ref<OtherItemOffsetPreview | null>(null)
const previewLoading = ref(false)
const previewError = ref('')
const previewErrorCode = ref('')
let previewTimer: ReturnType<typeof setTimeout> | null = null
let previewRequest = 0
const { dirty } = useFormBaseline(() => ({ tab: tab.value, accountCode: accountCode.value, date: date.value, amount: amount.value,
  note: note.value, line: selectedLine.value?.line_id ?? null }), () => !loading.value && !saving.value)

const itemId = computed(() => Number(props.item.id))
const currency = computed(() => context.value?.currency || props.item.currency || 'CZK')
const euro = computed(() => currency.value === 'EUR')
const remaining = computed(() => context.value?.remaining ?? Number(props.item.remaining_amount ?? 0))
const itemAccount = computed(() => context.value?.account?.code ?? '')
const receivable = computed(() => props.item.side === 'receivable')
// Účtovat lze na analytiku nebo syntetiku bez analytik (stejně jako zápočet faktury). Protiúčet
// je rozvahový účet mimo DPH 343 a účet položky (server to ověří stejně).
const postingAccounts = computed(() => {
  const parents = new Set(accounts.value.map(a => a.parent_id).filter((v): v is number => v !== null))
  const itemSynthetic = itemAccount.value.slice(0, 3)
  return accounts.value.filter(a => a.is_active && !parents.has(a.id)
    && ['asset', 'liability', 'equity'].includes(String(a.account_type))
    && !a.account_code.startsWith('343') && (itemSynthetic === '' || !a.account_code.startsWith(itemSynthetic)))
})
const counterAccount = computed(() => postingAccounts.value.find(a => a.account_code === accountCode.value) ?? null)
const postingHint = computed(() => {
  if (!counterAccount.value || !itemAccount.value) return ''
  return receivable.value
    ? `${counterAccount.value.account_code} MD / ${itemAccount.value} D`
    : `${itemAccount.value} MD / ${counterAccount.value.account_code} D`
})
const maxAmount = computed(() => tab.value === 'attach' && selectedLine.value
  ? Math.min(euro.value ? Number(selectedLine.value.amount_foreign ?? 0) : selectedLine.value.free_amount, remaining.value)
  : remaining.value)
const amountLabel = computed(() => euro.value ? t('other_items.offset.amount_currency', { currency: currency.value }) : t('other_items.offset.amount'))
const unsupportedText = computed(() => {
  const reason = context.value?.unsupported_reason
  return reason ? t(`other_items.offset.unsupported_reason.${reason}`) : t('other_items.offset.unsupported')
})
/**
 * Cesta k nápravě odmítnutí: řádek bez eurové stopy nebo s jinou účetní hodnotou zaúčtuje
 * zápočet z položky, chybějící kurz se doplní v kurzech, nevhodný účet položky přeúčtuje.
 */
const fixAction = computed<'post' | 'fx_rates' | 'repost' | null>(() => {
  const code = (errorCode.value || previewErrorCode.value).replace('other_items.error.', '')
  const reason = context.value && !context.value.supported ? context.value.unsupported_reason ?? '' : ''
  if (['offset_line_foreign_missing', 'offset_line_carrying', 'offset_line_partial', 'offset_line_currency'].includes(code)
    && props.canPost && tab.value === 'attach') return 'post'
  if (code === 'fx_rate_unavailable') return 'fx_rates'
  if (['foreign_item_account', 'offset_not_posted'].includes(reason || code) && props.canRepost) return 'repost'
  return null
})
const fxLabel = computed(() => {
  const p = preview.value
  if (!p || !p.fx_kind) return ''
  return t(p.fx_kind === 'gain' ? 'other_items.offset.preview.fx_gain' : 'other_items.offset.preview.fx_loss', {
    amount: formatMoney(Math.abs(p.fx_difference), 'CZK'), account: p.fx_account ?? '',
  })
})

async function load() {
  loading.value = true
  error.value = ''
  try {
    const [ctx, all] = await Promise.all([
      otherItemsApi.offsetContext(itemId.value),
      props.canPost ? accountingApi.listAccounts() : Promise.resolve([] as ChartAccount[]),
    ])
    context.value = ctx
    accounts.value = all
    amount.value = ctx.remaining
    accountCode.value = ctx.suggested_accounts[0]?.account_code ?? ''
    if (!ctx.supported) error.value = unsupportedText.value
    if (tab.value === 'attach') void loadLines()
    else schedulePreview()
  } catch (e) {
    setError(e)
  } finally {
    loading.value = false
  }
}

async function loadLines() {
  const seq = ++linesRequest
  linesLoading.value = true
  try {
    const rows = await otherItemsApi.offsetLines(itemId.value, search.value.trim())
    if (seq !== linesRequest) return
    lines.value = rows
    linesLoaded.value = true
  } catch (e) {
    if (seq === linesRequest) setError(e)
  } finally {
    if (seq === linesRequest) linesLoading.value = false
  }
}

function pickLine(line: OtherItemOffsetLine) {
  selectedLine.value = line
  error.value = ''
  errorCode.value = ''
  // Eurový řádek se přiřazuje jen celý: částka v EUR je jeho cizoměnová částka.
  amount.value = euro.value ? Number(line.amount_foreign ?? 0) : Math.min(line.free_amount, remaining.value)
}

/** Náhled kurzového rozdílu eurového zápočtu, se zpožděním po změně data, částky a protiúčtu. */
function schedulePreview() {
  if (previewTimer) clearTimeout(previewTimer)
  if (!euro.value || tab.value !== 'post' || !context.value?.supported) { preview.value = null; previewError.value = ''; previewErrorCode.value = ''; return }
  previewTimer = setTimeout(() => { void loadPreview() }, 300)
}

async function loadPreview() {
  const seq = ++previewRequest
  const value = Number(amount.value)
  if (!(value > 0) || !date.value) { preview.value = null; previewError.value = ''; previewErrorCode.value = ''; return }
  previewLoading.value = true
  try {
    const result = await otherItemsApi.offsetPreview(itemId.value, { date: date.value, amount: value, account_id: counterAccount.value?.id ?? null })
    if (seq !== previewRequest) return
    preview.value = result
    previewError.value = ''
    previewErrorCode.value = ''
  } catch (e) {
    if (seq !== previewRequest) return
    preview.value = null
    previewError.value = errorText(e)
    previewErrorCode.value = apiErrorCode(e)
  } finally {
    if (seq === previewRequest) previewLoading.value = false
  }
}

function switchToPost() {
  tab.value = 'post'
}

watch(tab, value => {
  error.value = context.value && !context.value.supported ? unsupportedText.value : ''
  errorCode.value = ''
  amount.value = remaining.value
  selectedLine.value = null
  if (value === 'attach' && !linesLoaded.value) void loadLines()
  schedulePreview()
})
watch([date, amount, accountCode], () => { if (tab.value === 'post') schedulePreview() })
watch(search, () => {
  if (searchTimer) clearTimeout(searchTimer)
  searchTimer = setTimeout(() => { void loadLines() }, 300)
})
onMounted(load)

/**
 * Kód chyby s vlastním překladem (other_items.error.*) má přednost před českou hláškou serveru.
 * Podrobnost (zbývající částka, datum vzniku položky, číslo zápisu) posílá server v `details`.
 */
function errorText(e: unknown): string {
  const code = apiErrorCode(e)
  if (code.startsWith('other_items.error.') && te(code)) return t(code, errorParams((e as any)?.response?.data?.error?.details))
  return (e as any)?.response?.data?.error?.message || t('common.error')
}

function errorParams(details: unknown): Record<string, string> {
  const raw = details && typeof details === 'object' ? details as Record<string, unknown> : {}
  const money = (v: unknown) => typeof v === 'number' ? formatMoney(v, props.item.currency) : ''
  const params: Record<string, string> = {
    remaining: money(raw.remaining),
    free: money(raw.free),
    item_date: typeof raw.item_date === 'string' ? formatDate(raw.item_date) : '',
    document_no: typeof raw.document_no === 'string' ? raw.document_no : '',
    account: typeof raw.account === 'string' ? raw.account : '',
  }
  // Eurové odmítnutí: celá částka řádku v EUR a účetní hodnota zápočtu v Kč.
  if (typeof raw.amount_foreign === 'number') params.amount_foreign = formatMoney(raw.amount_foreign, 'EUR')
  if (typeof raw.carrying === 'number') params.carrying = formatMoney(raw.carrying, 'CZK')
  return params
}

function setError(e: unknown) {
  error.value = errorText(e)
  errorCode.value = apiErrorCode(e)
}

async function submit() {
  error.value = ''
  errorCode.value = ''
  const value = Number(amount.value)
  if (!(value > 0)) { error.value = t('other_items.offset.amount_required'); return }
  saving.value = true
  try {
    let updated: OtherItem
    if (tab.value === 'post') {
      if (!counterAccount.value) { error.value = t('other_items.offset.account_required'); return }
      updated = await otherItemsApi.offset(itemId.value, {
        account_id: counterAccount.value.id, date: date.value, amount: value, note: note.value.trim() || null,
      })
    } else {
      if (!selectedLine.value) { error.value = t('other_items.offset.line_required'); return }
      updated = await otherItemsApi.attachOffset(itemId.value, { line_id: selectedLine.value.line_id, amount: value })
    }
    toast.success(t(tab.value === 'post' ? 'other_items.offset.posted' : 'other_items.offset.attached'))
    emit('done', updated)
  } catch (e) {
    setError(e)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <Modal :title="t('other_items.offset.title')" width-class="max-w-xl" :dirty="dirty" @close="emit('close')">
    <div class="space-y-4 text-sm" data-test="offset-modal">
      <p class="text-neutral-600">
        {{ t('other_items.offset.intro', { number: item.document_no || '', remaining: formatMoney(remaining, item.currency) }) }}
      </p>
      <p v-if="euro && context?.supported" class="text-xs text-neutral-500" data-test="offset-euro-hint">{{ t('other_items.offset.euro_hint') }}</p>
      <OpsTabBar v-if="tabs.length > 1" :model-value="tab" :tabs="tabs" :disabled="saving" @update:model-value="tab = $event as Tab" />

      <div v-if="loading" class="py-3 text-center text-neutral-500">{{ t('common.loading') }}</div>

      <template v-else-if="context?.supported">
        <section v-if="tab === 'post'" role="tabpanel" class="space-y-3" data-test="offset-post">
          <div>
            <label class="block font-medium" for="other-item-offset-account">{{ t('other_items.offset.account') }}</label>
            <ChartAccountSelect v-model="accountCode" input-id="other-item-offset-account" :accounts="postingAccounts"
                                :placeholder="t('other_items.choose_account')" class="mt-1 block" />
            <div v-if="context.suggested_accounts.length" class="mt-2 flex flex-wrap items-center gap-1.5" data-test="offset-suggested">
              <span class="text-xs text-neutral-500">{{ t('other_items.offset.suggested') }}</span>
              <button v-for="suggested in context.suggested_accounts" :key="suggested.account_id" type="button"
                      :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" :title="suggested.name"
                      :aria-pressed="accountCode === suggested.account_code" @click="accountCode = suggested.account_code">
                <span class="font-mono">{{ suggested.account_code }}</span>
              </button>
            </div>
            <p class="mt-1 text-xs text-neutral-500">{{ t(receivable ? 'other_items.offset.account_hint_receivable' : 'other_items.offset.account_hint_payable') }}</p>
          </div>
          <div class="grid gap-3 sm:grid-cols-2">
            <label class="block font-medium">{{ t('other_items.offset.date') }}
              <DateInput v-model="date" required class="mt-1 block h-9 w-full rounded-md border border-neutral-300 px-2" />
            </label>
            <label class="block font-medium">{{ amountLabel }}
              <input v-model.number="amount" type="number" min="0.01" step="0.01" :max="maxAmount" required data-test="offset-amount"
                     class="mt-1 block h-9 w-full rounded-md border border-neutral-300 bg-surface px-2 text-right tabular-nums" />
            </label>
          </div>
          <label class="block font-medium">{{ t('other_items.offset.note') }}
            <input v-model="note" type="text" maxlength="500" class="mt-1 block h-9 w-full rounded-md border border-neutral-300 bg-surface px-2" />
          </label>
          <p class="text-xs text-neutral-500">{{ t('other_items.offset.partial_hint') }}</p>
          <p v-if="postingHint && !euro" class="text-xs text-neutral-500" data-test="offset-posting-hint">
            {{ t('other_items.offset.will_post') }}: <span class="font-mono">{{ postingHint }}</span> - {{ formatMoney(Number(amount || 0), item.currency) }}
          </p>
          <div v-if="euro" class="space-y-1.5 rounded-md border border-neutral-200 bg-neutral-50 p-3 text-xs" data-test="offset-preview" aria-live="polite">
            <p class="font-medium text-neutral-700">{{ t('other_items.offset.preview.title') }}</p>
            <p v-if="previewLoading && !preview" class="text-neutral-500">{{ t('common.loading') }}</p>
            <p v-else-if="previewError" class="text-danger-600" data-test="offset-preview-error">{{ previewError }}</p>
            <template v-else-if="preview">
              <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1">
                <dt class="text-neutral-500">{{ t('other_items.offset.preview.rate') }}</dt>
                <dd class="tabular-nums" data-test="offset-preview-rate">
                  {{ formatNumber(preview.rate, { maximumFractionDigits: 4 }) }} Kč/EUR
                  <span class="text-neutral-500">({{ t(preview.rate_source === 'cnb' ? 'other_items.offset.preview.rate_cnb' : 'other_items.offset.preview.rate_fixed', { date: formatDate(preview.rate_date) }) }})</span>
                </dd>
                <dt class="text-neutral-500">{{ t('other_items.offset.preview.carrying') }}</dt>
                <dd class="tabular-nums" data-test="offset-preview-carrying">
                  {{ formatMoney(preview.carrying_released, 'CZK') }}
                  <span class="text-neutral-500">{{ t('other_items.offset.preview.carrying_of', { amount: formatMoney(preview.open_amount, 'EUR'), czk: formatMoney(preview.open_carrying, 'CZK') }) }}</span>
                </dd>
                <dt class="text-neutral-500">{{ t('other_items.offset.preview.counter_value') }}</dt>
                <dd class="tabular-nums" data-test="offset-preview-value">{{ formatMoney(preview.counter_value, 'CZK') }}</dd>
                <dt class="text-neutral-500">{{ t('other_items.offset.preview.fx') }}</dt>
                <dd class="tabular-nums" :class="preview.fx_kind === 'loss' ? 'text-danger-700' : preview.fx_kind === 'gain' ? 'text-success-700' : ''" data-test="offset-preview-fx">
                  {{ fxLabel || t('other_items.offset.preview.fx_none') }}
                </dd>
              </dl>
              <ul v-if="preview.lines.length" class="mt-1 space-y-0.5 font-mono" data-test="offset-preview-lines">
                <li v-for="(line, index) in preview.lines" :key="index">
                  {{ line.account_code }} {{ t(line.side === 'debit' ? 'other_items.posting.debit' : 'other_items.posting.credit') }} {{ formatMoney(line.amount, 'CZK') }}
                </li>
              </ul>
              <p v-if="preview.lines.length && !preview.counter_foreign" class="text-neutral-500">{{ t('other_items.offset.preview.counter_czk') }}</p>
            </template>
          </div>
        </section>

        <section v-else role="tabpanel" class="space-y-3" data-test="offset-attach">
          <p class="text-xs text-neutral-500">{{ t(euro ? 'other_items.offset.attach_hint_euro' : 'other_items.offset.attach_hint', { account: itemAccount, side: t(context.side === 'credit' ? 'other_items.posting.credit' : 'other_items.posting.debit') }) }}</p>
          <label class="block font-medium">{{ t('other_items.offset.search_line') }}
            <input v-model="search" type="search" class="mt-1 block h-9 w-full rounded-md border border-neutral-300 bg-surface px-2" />
          </label>
          <div v-if="linesLoading" class="text-xs text-neutral-500">{{ t('common.loading') }}</div>
          <div v-else-if="linesLoaded && !lines.length" class="space-y-2" data-test="offset-no-lines">
            <p class="text-neutral-500">{{ t(euro ? 'other_items.offset.no_lines_euro' : 'other_items.offset.no_lines') }}</p>
            <button v-if="canPost" type="button" :class="[btnOutlineSm('primary'), 'whitespace-nowrap']" data-test="offset-no-lines-post" @click="switchToPost">
              {{ t('other_items.offset.go_post') }}
            </button>
          </div>
          <div v-if="lines.length" class="max-h-56 overflow-y-auto rounded-md border border-neutral-200" role="listbox" :aria-label="t('other_items.offset.search_line')">
            <button v-for="line in lines" :key="line.line_id" type="button" role="option" :aria-selected="selectedLine?.line_id === line.line_id"
                    class="flex w-full flex-wrap items-center justify-between gap-2 border-b border-neutral-100 px-3 py-2 text-left hover:bg-neutral-50"
                    :class="selectedLine?.line_id === line.line_id ? 'bg-primary-50' : ''" data-test="offset-line" @click="pickLine(line)">
              <span class="min-w-0">
                <span class="font-medium">{{ line.document_no || `#${line.entry_id}` }}</span>
                <span class="ml-2 text-neutral-500">{{ formatDate(line.entry_date) }}<template v-if="line.description"> · {{ line.description }}</template></span>
              </span>
              <span v-if="euro" class="tabular-nums">
                <strong>{{ formatMoney(Number(line.amount_foreign ?? 0), 'EUR') }}</strong>
                <span class="ml-1 text-xs text-neutral-500">{{ formatMoney(line.line_amount, 'CZK') }}</span>
              </span>
              <span v-else class="tabular-nums">
                <strong>{{ formatMoney(line.free_amount, 'CZK') }}</strong>
                <span v-if="line.free_amount !== line.line_amount" class="ml-1 text-xs text-neutral-500">/ {{ formatMoney(line.line_amount, 'CZK') }}</span>
              </span>
            </button>
          </div>
          <label v-if="selectedLine" class="block font-medium">{{ amountLabel }}
            <input v-model.number="amount" type="number" min="0.01" step="0.01" :max="maxAmount" required :readonly="euro" data-test="offset-attach-amount"
                   class="mt-1 block h-9 w-40 rounded-md border border-neutral-300 bg-surface px-2 text-right tabular-nums read-only:bg-neutral-100" />
            <span v-if="euro" class="mt-1 block text-xs font-normal text-neutral-500">{{ t('other_items.offset.attach_whole_line') }}</span>
          </label>
        </section>
      </template>

      <p v-if="error" class="text-danger-600" role="alert" data-test="offset-error">{{ error }}</p>
      <div v-if="fixAction" class="flex flex-wrap gap-2" data-test="offset-fix">
        <button v-if="fixAction === 'post'" type="button" :class="[btnOutlineSm('primary'), 'whitespace-nowrap']" data-test="offset-fix-post" @click="switchToPost">
          {{ t('other_items.offset.go_post') }}
        </button>
        <RouterLink v-else-if="fixAction === 'fx_rates'" :to="{ path: '/utilities', query: { section: 'fx-rates' } }"
                    :class="[btnOutlineSm('primary'), 'whitespace-nowrap']" data-workspace-open="tab" data-test="offset-fix-rates">
          {{ t('other_items.offset.go_fx_rates') }}
        </RouterLink>
        <button v-else-if="fixAction === 'repost'" type="button" :class="[btnOutlineSm('primary'), 'whitespace-nowrap']" data-test="offset-fix-repost" @click="emit('repost')">
          {{ t('other_items.offset.go_repost') }}
        </button>
      </div>
    </div>
    <template #footer>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" @click="emit('close')">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
          {{ t('common.cancel') }}
        </button>
        <button type="button" :disabled="saving || loading || !context?.supported || (tab === 'attach' && !selectedLine) || (euro && tab === 'post' && (!preview || previewLoading))"
                :class="btnFilled('success')" class="whitespace-nowrap" data-test="offset-submit" @click="submit">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="tab === 'post' ? ICONS.swap : ICONS.link" /></svg>
          {{ saving ? t('common.saving') : t(tab === 'post' ? 'other_items.offset.submit_post' : 'other_items.offset.submit_attach') }}
        </button>
      </div>
    </template>
  </Modal>
</template>
