<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import {
  payrollApi,
  type PayrollPriorWithholding,
  type PayrollTaxStatementForm,
  type PayrollTaxStatementPreview,
  type PayrollTaxStatementVariant,
} from '@/api/payroll'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { downloadApiFile } from '@/utils/downloadFile'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { useYearQuery } from '@/composables/useTaxYear'
import DateInput from '@/components/ui/DateInput.vue'
import TakeoverGapList from '@/components/payroll/takeover/TakeoverGapList.vue'

/**
 * Roční vyúčtování daně ze závislé činnosti (DPZVD6) a daně vybírané srážkou
 * (DPSVD2).
 *
 * Jsou to dvě samostatná podání s vlastní lhůtou — DPZVD6 do dvou měsíců po
 * konci roku (elektronicky do 20. března), DPSVD2 do tří měsíců — proto dvě
 * tlačítka, ne jedno „stáhnout vyúčtování".
 */
const props = defineProps<{ initialYear: number }>()

const { t, locale } = useI18n()
const auth = useAuthStore()
const toast = useToast()

/**
 * Rok v `?taxStatementYear=`. Hlídač termínů sem posílá přesně ten rok, jehož
 * vyúčtování je nepodané; bez toho by panel nabídl svůj výchozí a účetní by
 * stáhla XML za jiné období, než na které klikla. Proklik míří na tutéž stránku
 * (oba panely jsou na mzdovém rozcestníku), takže se rok z adresy projeví i bez
 * přemontování. Ručně zvolený rok se zapíše zpět do adresy, výchozí ne: přehled
 * mezd nese panelů s rokem víc a samotné otevření ho nemá zaplnit.
 * Vyúčtování se podává po skončení roku, takže výchozí je rok minulý.
 */
const year = useYearQuery({
  fallback: () => Math.max(2010, props.initialYear - 1),
  queryKey: 'taxStatementYear',
  writeDefault: false,
})
const variant = ref<PayrollTaxStatementVariant>('B')
const discoveredOn = ref('')
const data = ref<PayrollTaxStatementPreview | null>(null)
const loading = ref(false)
const downloading = ref<PayrollTaxStatementForm | null>(null)
const loadError = ref<string | null>(null)
/** Výsledek kontroly staženého XML proti XSD; `null` dokud se nestahovalo. */
const validationIssue = ref<string | null>(null)

/**
 * Srážková daň patří do měsíce výplaty, takže první běh v MyÚčtu nenese daň ze
 * mzdy za předchozí měsíc vyplacené z jiného programu. Údaj se neukládá, jde
 * jen do náhledu a do staženého XML.
 */
const prior = ref<PayrollPriorWithholding | null>(null)
const priorSuggestedMonth = ref<number | null>(null)
const priorMonth = ref(1)
const priorAmount = ref<number | ''>('')
const priorAmountValid = computed(() => typeof priorAmount.value === 'number' && priorAmount.value >= 0)
const monthOptions = computed(() => {
  const format = new Intl.DateTimeFormat(locale.value, { month: 'long', timeZone: 'UTC' })
  return Array.from({ length: 12 }, (_, index) => ({
    value: index + 1,
    label: format.format(Date.UTC(2026, index, 1)),
  }))
})

const canRead = computed(() => auth.canRead('payroll.reports'))
const canExport = computed(() => auth.canRead('reports.export'))
const isAdditional = computed(() => variant.value === 'D' || variant.value === 'E')

const dpz = computed(() => data.value?.statements.dpzvd6 ?? null)
const dps = computed(() => data.value?.statements.dpsvd2 ?? null)

const warnings = computed(() => {
  const all = [...(dpz.value?.warnings ?? []), ...(dps.value?.warnings ?? [])]
  return [...new Set(all)]
})

/**
 * Překážky jsou tvrdší než varování: server XML nesestaví, protože by
 * vykázalo nižší úhrn, než jaký se srazil (typicky chybí převzatý měsíc).
 */
const blockers = computed(() => {
  const all = [...(dpz.value?.blockers ?? []), ...(dps.value?.blockers ?? [])]
  return [...new Set(all)]
})
/** U koho převzaté úhrny chybí — s proklikem na kartu osoby. */
const takeoverGaps = computed(() => dpz.value?.takeover_gaps ?? dps.value?.takeover_gaps ?? [])

const formatter = computed(() => new Intl.NumberFormat(locale.value, {
  style: 'currency', currency: 'CZK', minimumFractionDigits: 0, maximumFractionDigits: 0,
}))
const minorFormatter = computed(() => new Intl.NumberFormat(locale.value, {
  style: 'currency', currency: 'CZK', minimumFractionDigits: 2,
}))

function czk(amount: number): string {
  return formatter.value.format(amount)
}

function minor(amount: number): string {
  return minorFormatter.value.format(amount / 100)
}

const actions = computed<ActionItem[]>(() => [
  {
    key: 'dpzvd6',
    label: t('payroll.tax_statement.download_dpzvd6'),
    icon: 'download',
    tier: 'primary',
    variant: 'primary',
    show: canExport.value && year.value < 2027,
    disabled: dpz.value === null || blockers.value.length > 0 || downloading.value !== null,
    disabledReason: dpz.value === null
      ? t('payroll.tax_statement.download_blocked')
      : blockers.value.length > 0 ? t('payroll.tax_statement.takeover.download_blocked') : undefined,
    loading: downloading.value === 'dpzvd6',
    run: () => void download('dpzvd6'),
  },
  {
    key: 'dpsvd2',
    label: t('payroll.tax_statement.download_dpsvd2'),
    icon: 'download',
    tier: 'secondary',
    variant: 'neutral',
    show: canExport.value,
    disabled: dps.value === null || blockers.value.length > 0 || downloading.value !== null,
    disabledReason: dps.value === null
      ? t('payroll.tax_statement.download_blocked')
      : blockers.value.length > 0 ? t('payroll.tax_statement.takeover.download_blocked') : undefined,
    loading: downloading.value === 'dpsvd2',
    run: () => void download('dpsvd2'),
  },
  {
    // Stažené XML se archivuje mezi podání; odeslat ho do EPO (předáním
    // nebo podpisem certifikátem) jde ze záložky mzdových podání.
    key: 'epo',
    label: t('payroll.tax_statement.open_submissions'),
    icon: 'send',
    tier: 'secondary',
    variant: 'primary',
    show: auth.canRead('reports'),
    to: { name: 'payroll-submissions-tab', params: { tab: 'tax_statements' } },
  },
])

let requestId = 0
async function load(): Promise<void> {
  const id = ++requestId
  data.value = null
  validationIssue.value = null
  if (!canRead.value) return
  loading.value = true
  loadError.value = null
  try {
    const response = prior.value
      ? await payrollApi.taxStatementPreview(year.value, variant.value, prior.value)
      : await payrollApi.taxStatementPreview(year.value, variant.value)
    if (id !== requestId) return
    data.value = response
    suggestPriorMonth(response.statements.dpsvd2.prior_withholding?.suggested_month ?? null)
  } catch (error) {
    if (id !== requestId) return
    data.value = null
    const detail = (error as {
      response?: { data?: { error?: { message?: string; prior_withholding_month?: number | null } } }
    }).response?.data?.error
    if (prior.value === null) suggestPriorMonth(detail?.prior_withholding_month ?? null)
    loadError.value = detail?.message ?? t('payroll.tax_statement.load_failed')
  } finally {
    if (id === requestId) loading.value = false
  }
}

function suggestPriorMonth(month: number | null): void {
  if (month !== null && priorSuggestedMonth.value !== month && prior.value === null) priorMonth.value = month
  priorSuggestedMonth.value = month
}

function applyPrior(): void {
  if (!priorAmountValid.value) return
  prior.value = { month: priorMonth.value, amount_minor: Math.round(Number(priorAmount.value) * 100) }
  void load()
}

function clearPrior(): void {
  prior.value = null
  priorAmount.value = ''
  void load()
}

async function download(form: PayrollTaxStatementForm): Promise<void> {
  downloading.value = form
  try {
    const headers = await downloadApiFile(
      payrollApi.taxStatementXmlUrl(
        year.value,
        form,
        variant.value,
        isAdditional.value && discoveredOn.value ? discoveredOn.value : undefined,
        ...(form === 'dpsvd2' && prior.value ? [prior.value] : []),
      ),
      `${form}-${year.value}.xml`,
    )
    /*
     * Server soubor kontroluje proti XSD, ale výsledek dosud končil jen
     * v archivu. Vadné XML se tak stáhlo jako každé jiné a účetní se to
     * dozvěděla až od EPO. Soubor se pořád uloží — jen se rovnou řekne, že
     * ho podatelna odmítne, a čím.
     */
    // Archiv vrací `passed` / `failed` / `skipped` (bez nainstalovaného XSD);
    // vadné je jen `failed`. Dřív se tu čekalo `valid`, takže i platné XML
    // hlásilo, že ho podatelna odmítne.
    const status = (headers ?? {})['x-submission-validation'] ?? ''
    if (status === 'failed') {
      const raw = (headers ?? {})['x-submission-validation-errors'] ?? ''
      let detail = ''
      try {
        detail = decodeURIComponent(raw)
      } catch {
        detail = raw
      }
      validationIssue.value = detail === ''
        ? t('payroll.tax_statement.validation_failed')
        : `${t('payroll.tax_statement.validation_failed')} ${detail}`
      toast.error(t('payroll.tax_statement.validation_failed'))
    } else {
      validationIssue.value = null
      toast.success(t('payroll.tax_statement.download_done'))
    }
  } catch {
    toast.error(t('payroll.tax_statement.download_failed'))
  } finally {
    downloading.value = null
  }
}

watch(year, () => {
  prior.value = null
  priorSuggestedMonth.value = null
  priorAmount.value = ''
}, { flush: 'sync' })
watch([year, variant], () => void load())

/*
 * Datum zjištění důvodů pro dodatečné vyúčtování. Tiskopis ho u variant D a E
 * očekává, ale pole se zjevovalo prázdné — účetní tak stáhla XML bez `d_zjist`
 * a dozvěděla se to až z varování pod sestavou. Zjištění je v drtivé většině
 * „dneska, když to zapisuju", takže se datum předvyplní na dnešek. Ručně
 * přepsaná nebo vymazaná hodnota se nepřepisuje zpět.
 */
const suggestedDiscoveredOn = ref('')

watch(isAdditional, (additional) => {
  if (!additional) return
  if (discoveredOn.value !== '' && discoveredOn.value !== suggestedDiscoveredOn.value) return
  const today = new Date().toLocaleDateString('sv-SE')
  discoveredOn.value = today
  suggestedDiscoveredOn.value = today
}, { immediate: true })

onMounted(load)
</script>

<template>
  <!--
    `id` je cíl kotvy z přehledu mzdových termínů. Panel nemá vlastní routu,
    takže bez ní by proklik z hlídače skončil na začátku dlouhého rozcestníku.
  -->
  <section
    v-if="canRead"
    id="payroll-tax-statement"
    class="scroll-mt-4 rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-6"
    data-test="payroll-tax-statement"
  >
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 class="text-lg font-semibold text-neutral-900">
          {{ t('payroll.tax_statement.title') }}
        </h2>
        <p class="mt-1 max-w-3xl text-sm text-neutral-500">
          {{ t('payroll.tax_statement.description') }}
        </p>
      </div>
      <div class="flex flex-wrap items-end gap-3">
        <label class="text-sm text-neutral-600">
          <span class="mb-1 block text-xs font-medium">{{ t('payroll.tax_statement.year') }}</span>
          <input
            v-model.number="year"
            type="number"
            min="2010"
            max="2199"
            class="h-9 w-28 rounded-md border border-neutral-300 bg-surface px-3 text-sm text-neutral-900"
            data-test="tax-statement-year"
          >
        </label>
        <label class="text-sm text-neutral-600">
          <span class="mb-1 block text-xs font-medium">{{ t('payroll.tax_statement.variant') }}</span>
          <select
            v-model="variant"
            class="h-9 rounded-md border border-neutral-300 bg-surface px-3 text-sm text-neutral-900"
            data-test="tax-statement-variant"
          >
            <option value="B">{{ t('payroll.tax_statement.variant_b') }}</option>
            <option value="O">{{ t('payroll.tax_statement.variant_o') }}</option>
            <option value="D">{{ t('payroll.tax_statement.variant_d') }}</option>
            <option value="E">{{ t('payroll.tax_statement.variant_e') }}</option>
          </select>
        </label>
        <label v-if="isAdditional" class="text-sm text-neutral-600">
          <span class="mb-1 block text-xs font-medium">
            {{ t('payroll.tax_statement.discovered_on') }}
          </span>
          <DateInput
            v-model="discoveredOn"
            class="h-9 rounded-md border border-neutral-300 bg-surface px-3 text-sm text-neutral-900"
            data-test="tax-statement-discovered-on" />
        </label>
      </div>
    </div>

    <div class="mt-4">
      <ActionBar :actions="actions" />
      <!--
        Bez práva na export zmizí obě tlačítka a zůstala prázdná lišta nad
        tabulkou plnou čísel. Účetní z toho četla, že XML nejde sestavit —
        přitom jen nesmí stahovat.
      -->
      <p v-if="!canExport" class="text-sm text-neutral-500" data-test="tax-statement-read-only">
        {{ t('payroll.tax_statement.export_not_allowed') }}
      </p>
    </div>

    <p class="mt-3 text-xs text-neutral-500">{{ year < 2027 ? t('payroll.tax_statement.deadlines') : t('payroll.tax_statement.transition') }}</p>

    <p
      v-if="isAdditional"
      class="mt-3 rounded-lg bg-warning-50 p-3 text-sm text-warning-800"
      data-test="tax-statement-additional-difference"
    >
      {{ t('payroll.tax_statement.additional_difference') }}
    </p>

    <div v-if="loading" class="mt-4 h-24 animate-pulse rounded-lg bg-neutral-100" />
    <p
      v-else-if="loadError"
      class="mt-4 rounded-lg bg-warning-50 p-3 text-sm text-warning-800"
      data-test="tax-statement-error"
    >
      {{ loadError }}
    </p>
    <template v-else-if="dps">
      <p
        v-if="validationIssue"
        class="mt-4 rounded-lg bg-danger-50 p-3 text-sm text-danger-800"
        data-test="tax-statement-validation"
      >
        {{ validationIssue }}
      </p>
      <div
        v-if="blockers.length"
        class="mt-4 rounded-lg border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-800"
        data-test="tax-statement-blockers"
      >
        <p class="font-semibold">{{ t('payroll.tax_statement.takeover.blockers_title') }}</p>
        <ul class="mt-1 space-y-1">
          <li v-for="blocker in blockers" :key="blocker">{{ blocker }}</li>
        </ul>
        <TakeoverGapList v-if="takeoverGaps.length > 0" class="mt-2" :gaps="takeoverGaps" />
      </div>
      <ul
        v-if="warnings.length"
        class="mt-4 space-y-1 rounded-lg bg-warning-50 p-3 text-sm text-warning-800"
        data-test="tax-statement-warnings"
      >
        <li v-for="warning in warnings" :key="warning">{{ warning }}</li>
      </ul>

      <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
        <div v-if="dpz" class="rounded-lg bg-payroll-50 p-3">
          <p class="text-xs text-payroll-800">{{ t('payroll.tax_statement.advance_due') }}</p>
          <p class="mt-1 text-lg font-semibold text-payroll-950">
            {{ czk(dpz.total.advance_due) }}
          </p>
        </div>
        <div v-if="dpz" class="rounded-lg bg-neutral-50 p-3">
          <p class="text-xs text-neutral-600">{{ t('payroll.tax_statement.remitted') }}</p>
          <p class="mt-1 text-lg font-semibold text-neutral-900">{{ czk(dpz.total.remitted) }}</p>
        </div>
        <div class="rounded-lg bg-neutral-50 p-3">
          <p class="text-xs text-neutral-600">{{ t('payroll.tax_statement.withholding_total') }}</p>
          <p class="mt-1 text-lg font-semibold text-neutral-900">
            {{ minor(dps.total.tax_due_minor) }}
          </p>
        </div>
      </div>

      <template v-if="dpz">
        <h3 class="mt-6 text-sm font-semibold text-neutral-900">
          {{ t('payroll.tax_statement.part_one') }}
        </h3>
        <div class="mt-2 overflow-x-auto" data-test="tax-statement-months">
          <table class="min-w-full text-sm">
            <thead class="border-b border-neutral-200 text-left text-xs text-neutral-500">
              <tr>
                <th class="px-2 py-2 font-medium">{{ t('payroll.tax_statement.month') }}</th>
                <th class="px-2 py-2 text-right font-medium">{{ t('payroll.tax_statement.headcount') }}</th>
                <th class="px-2 py-2 text-right font-medium">{{ t('payroll.tax_statement.col_1') }}</th>
                <th class="px-2 py-2 text-right font-medium">{{ t('payroll.tax_statement.col_4') }}</th>
                <th class="px-2 py-2 text-right font-medium">{{ t('payroll.tax_statement.col_5') }}</th>
                <th class="px-2 py-2 text-right font-medium">{{ t('payroll.tax_statement.col_9') }}</th>
                <th class="px-2 py-2 text-right font-medium">{{ t('payroll.tax_statement.col_11') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in dpz.months" :key="row.month" class="border-b border-neutral-100">
                <td class="px-2 py-2 text-neutral-700">
                  <span class="inline-flex flex-wrap items-center gap-1">
                    {{ monthOptions[row.month - 1]?.label }}
                    <span
                      v-if="row.taken_over"
                      class="whitespace-nowrap rounded-full bg-neutral-100 px-2 py-0.5 text-xs text-neutral-600"
                      :title="t('payroll.tax_statement.takeover.badge_hint')"
                      data-test="tax-statement-taken-over"
                    >{{ t('payroll.tax_statement.takeover.badge') }}</span>
                  </span>
                </td>
                <td class="px-2 py-2 text-right text-neutral-700">{{ row.headcount }}</td>
                <td class="px-2 py-2 text-right text-neutral-700">{{ czk(row.advance_due) }}</td>
                <td class="px-2 py-2 text-right text-neutral-700">{{ czk(row.annual_overpayment) }}</td>
                <td class="px-2 py-2 text-right text-neutral-700">{{ czk(row.bonus_paid) }}</td>
                <td class="px-2 py-2 text-right text-neutral-700">{{ czk(row.settled_amount) }}</td>
                <td class="px-2 py-2 text-right text-neutral-700">{{ czk(row.remitted) }}</td>
              </tr>
            </tbody>
            <tfoot>
              <tr class="font-semibold text-neutral-900">
                <td class="px-2 py-2">{{ t('payroll.tax_statement.total') }}</td>
                <td class="px-2 py-2" />
                <td class="px-2 py-2 text-right">{{ czk(dpz.total.advance_due) }}</td>
                <td class="px-2 py-2 text-right">{{ czk(dpz.total.annual_overpayment) }}</td>
                <td class="px-2 py-2 text-right">{{ czk(dpz.total.bonus_paid) }}</td>
                <td class="px-2 py-2 text-right">{{ czk(dpz.total.settled_amount) }}</td>
                <td class="px-2 py-2 text-right">{{ czk(dpz.total.remitted) }}</td>
              </tr>
            </tfoot>
          </table>
        </div>

        <h3 class="mt-6 text-sm font-semibold text-neutral-900">
          {{ t('payroll.tax_statement.annex_one') }}
        </h3>
        <p v-if="!dpz.workplaces.length" class="mt-2 text-sm text-neutral-500">
          {{ t('payroll.tax_statement.annex_one_empty') }}
        </p>
        <ul v-else class="mt-2 space-y-1 text-sm text-neutral-700" data-test="tax-statement-workplaces">
          <li v-for="place in dpz.workplaces" :key="place.municipality_code ?? ''">
            {{ place.municipality_name ?? place.municipality_code }}
            <span v-if="place.district_name" class="text-neutral-500">
              ({{ place.district_name }})
            </span>
            - {{ place.headcount }}
          </li>
        </ul>
      </template>

      <h3 class="mt-6 text-sm font-semibold text-neutral-900">
        {{ t('payroll.tax_statement.withholding') }}
      </h3>
      <p class="mt-2 text-sm text-neutral-700" data-test="tax-statement-withholding-balance">
        {{ t('payroll.tax_statement.withholding_balance') }}: {{ minor(dps.balance_minor) }}
      </p>

      <p class="mt-4 text-xs text-neutral-500">{{ t('payroll.tax_statement.privacy_hint') }}</p>
    </template>

    <form
      v-if="!loading && priorSuggestedMonth !== null"
      class="mt-4 rounded-lg border border-neutral-200 p-3"
      data-test="tax-statement-prior"
      @submit.prevent="applyPrior"
    >
      <h3 class="text-sm font-semibold text-neutral-900">{{ t('payroll.tax_statement.prior.title') }}</h3>
      <p class="mt-1 max-w-3xl text-xs text-neutral-500">{{ t('payroll.tax_statement.prior.hint') }}</p>
      <div class="mt-3 flex flex-wrap items-end gap-3">
        <label class="text-sm text-neutral-600">
          <span class="mb-1 block text-xs font-medium">{{ t('payroll.tax_statement.prior.month') }}</span>
          <select
            v-model="priorMonth"
            class="h-9 rounded-md border border-neutral-300 bg-surface px-3 text-sm text-neutral-900"
            data-test="tax-statement-prior-month"
          >
            <option v-for="month in monthOptions" :key="month.value" :value="month.value">{{ month.label }}</option>
          </select>
        </label>
        <label class="text-sm text-neutral-600">
          <span class="mb-1 block text-xs font-medium">{{ t('payroll.tax_statement.prior.amount') }}</span>
          <input
            v-model.number="priorAmount"
            type="number"
            min="0"
            step="0.01"
            class="h-9 w-36 rounded-md border border-neutral-300 bg-surface px-3 text-right text-sm text-neutral-900"
            data-test="tax-statement-prior-amount"
          >
        </label>
        <button
          type="submit"
          class="whitespace-nowrap"
          :class="btnOutlineSm('primary')"
          :disabled="!priorAmountValid"
          data-test="tax-statement-prior-apply"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
          {{ t('payroll.tax_statement.prior.apply') }}
        </button>
        <button
          v-if="prior"
          type="button"
          class="whitespace-nowrap"
          :class="btnOutlineSm('neutral')"
          data-test="tax-statement-prior-clear"
          @click="clearPrior"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
          {{ t('payroll.tax_statement.prior.clear') }}
        </button>
      </div>
      <p v-if="prior" role="status" class="mt-2 text-sm text-success-800" data-test="tax-statement-prior-applied">
        {{ t('payroll.tax_statement.prior.applied', { amount: minor(prior.amount_minor), month: monthOptions[prior.month - 1]?.label }) }}
      </p>
    </form>
  </section>
</template>
