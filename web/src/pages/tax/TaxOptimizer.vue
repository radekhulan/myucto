<script setup lang="ts">
import { reactive, ref, computed, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { taxApi, type TaxAnalysis, type TaxProfile } from '@/api/tax'
import TaxAmountInput from '@/components/tax/TaxAmountInput.vue'
import { useRejectedFields } from '@/composables/useRejectedFields'
import { useToast } from '@/composables/useToast'
import { formatMoney, formatMonth } from '@/composables/useFormat'
import { compare as engineCompare, predict as enginePredict, regular as engineRegular, pausalPeriods, pausalRateChange, type EngineProfile } from '@/composables/useTaxEngine'
import { ICONS, btnFilled } from '@/components/ui/buttonStyles'
import TaxOptimizerEetOff from '@/components/tax/TaxOptimizerEetOff.vue'

const { t } = useI18n()
const toast = useToast()

const loading = ref(true)
const saving = ref(false)
const error = ref('')
const analysis = ref<TaxAnalysis | null>(null)
const year = ref<number>(new Date().getFullYear())
const lastMonthOpen = ref(false)

/** Čistý příjem může být i záporný — barva musí následovat znaménko. */
const netIncomeClass = computed(() =>
  Number(analysis.value?.last_month?.net_income ?? 0) < 0 ? 'text-danger-600' : 'text-success-700')

const profile = reactive<TaxProfile>({
  activity_rate: 60, use_actual_expenses: false, actual_expenses: 0,
  flat_tax_band: 'none', is_secondary: false, spouse_credit: false,
  children_count: 0, mortgage_interest: 0, mortgage_pre_2021: false, mortgage_months: 12,
  pension_contrib: 0, life_insurance: 0, dip_contrib: 0, long_term_care: 0,
  disability_12_months: 0, disability_3_months: 0, ztpp_months: 0, donations: 0,
  activities: [], children: [], spouse_claim: null, osvc_months: [],
})

const { rejectFields, rejectedError, clearRejected } = useRejectedFields(() => profile)
const unreadable = reactive(new Set<string>())
/** Navázání číselného pole: hláška a hlášení textu, který nejde přečíst jako číslo. */
function profileField(path: 'actual_expenses' | 'mortgage_interest' | 'pension_contrib') {
  return {
    error: unreadable.has(path) ? t('taxReturn.profile_not_number') : rejectedError(path),
    onUnreadable: (bad: boolean) => { if (bad) unreadable.add(path); else unreadable.delete(path) },
  }
}

async function load(y: number) {
  loading.value = true
  error.value = ''
  try {
    const a = await taxApi.analysis(y)
    analysis.value = a
    year.value = a.year
    Object.assign(profile, a.profile)
    clearRejected()
    unreadable.clear()
  } catch (e: any) {
    error.value = e?.response?.data?.error?.message || t('common.error')
  } finally {
    loading.value = false
  }
}
onMounted(() => load(year.value))

const engineProfile = computed<EngineProfile>(() => ({
  ...profile,
  is_vat_payer: analysis.value?.is_vat_payer ?? false,
}))
const isForecast = computed(() => analysis.value?.mode === 'forecast')
const income = computed(() => analysis.value?.income ?? 0)

const cmp = computed(() =>
  analysis.value && !isForecast.value
    ? engineCompare(engineProfile.value, income.value, analysis.value.constants)
    : null)

const pred = computed(() =>
  analysis.value && isForecast.value
    ? enginePredict(engineProfile.value, analysis.value.ytd_income ?? 0, analysis.value.months_elapsed ?? 1, analysis.value.constants)
    : null)

// Paušál: měsíční zálohy se můžou během roku změnit (2026: 1. pásmo od 1. 7.).
// Pásmo bereme efektivní ze srovnání, jinak deklarované z profilu (predikce).
const pausalBand = computed<string | null>(() => {
  if (cmp.value?.pausal.ok && cmp.value.pausal.eff) return cmp.value.pausal.eff
  return profile.flat_tax_band !== 'none' && !analysis.value?.is_vat_payer ? profile.flat_tax_band : null
})
const pausalMonths = computed(() =>
  analysis.value && pausalBand.value ? pausalPeriods(analysis.value.constants, pausalBand.value) : [])
const pausalChange = computed(() =>
  analysis.value && pausalBand.value ? pausalRateChange(analysis.value.constants, pausalBand.value) : null)
const periodLabel = (from: string, to: string) =>
  `${formatMonth(from.slice(0, 7))} – ${formatMonth(to.slice(0, 7))}`

// YoY: čistý příjem standardního režimu loni (stejný profil na loňský příjem + loňské konstanty).
const prevNet = computed(() => {
  const p = analysis.value?.prev
  if (!p || !cmp.value) return null
  return { year: p.year, net: Math.round(engineRegular(engineProfile.value, p.income, p.constants).net) }
})
const yoyNetPct = computed(() => {
  if (!prevNet.value || !cmp.value || prevNet.value.net === 0) return null
  return (cmp.value.regular.net - prevNet.value.net) / Math.abs(prevNet.value.net) * 100
})

// Registrační limity DPH (§ 4a ZDPH) z ROČNÍKOVÝCH konstant, ne natvrdo: do 2024 platil
// jediný limit 2 000 000 Kč, od 2025 přibyl druhý (2 536 500 Kč). Zadrátovaná čísla by
// při přepnutí roku v přepínači nahoře ukazovala práh, který v tom roce neplatil.
const vatLimitLow = computed(() => Number(analysis.value?.constants?.vat_limit_low ?? 2_000_000))
const vatLimitHigh = computed(() => Number(analysis.value?.constants?.vat_limit_high ?? vatLimitLow.value))

// Teploměr — škála a pozice (procenta). Škála má nad horním limitem rezervu,
// aby značka nesplývala s koncem stupnice.
const SCALE = computed(() => Math.round(vatLimitHigh.value * 1.065))
const pct = (v: number) => Math.min(100, Math.max(0, v / SCALE.value * 100))
const millions = (v: number) => (v / 1_000_000).toLocaleString('cs-CZ', { maximumFractionDigits: 2 }) + ' M'
const ticks = computed(() => {
  const low = vatLimitLow.value
  const high = vatLimitHigh.value
  const out = [{ v: Math.round(low * 0.75), l: millions(Math.round(low * 0.75)) }, { v: low, l: millions(low) }]
  // Do 2024 byly oba limity shodné — druhou značku pak nemá smysl kreslit dvakrát.
  if (high > low) out.push({ v: high, l: millions(high) })
  return out
})

function incKids(d: number) {
  profile.children_count = Math.max(0, Math.min(10, profile.children_count + d))
}
function monthLabel(m: number | null): string {
  if (!m) return ''
  return formatMonth(`${year.value}-${String(Math.min(12, m)).padStart(2, '0')}`)
}
async function save() {
  if (!profile.use_actual_expenses) unreadable.delete('actual_expenses')
  if (unreadable.size) {
    toast.error(t('tax.not_saved'))
    return
  }
  clearRejected()
  saving.value = true
  try {
    // Rodinu (děti, manžel) edituje jen přiznání. Rodná čísla chodí maskovaná a backend
    // je převezme podle id řádku, které se uložením mění, takže se rodina neposílá vůbec.
    const { children: _children, spouse_claim: _spouse, ...rest } = profile
    await taxApi.saveProfile({ year: year.value, ...rest })
    if (analysis.value) analysis.value.profile = { ...profile, saved: true }
    toast.success(t('tax.saved_for_year', { year: year.value }))
  } catch (e: any) {
    rejectFields(e)
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div>
    <div class="mb-5">
      <h1 class="text-2xl font-semibold mb-1">{{ t('tax.title') }}</h1>
      <p class="text-sm text-neutral-500">{{ t('tax.subtitle') }}</p>
    </div>

    <!-- Přepínač roku / režimu -->
    <div v-if="analysis" class="inline-flex gap-1.5 bg-neutral-100 border border-neutral-200 rounded-xl p-1.5 mb-6 max-md:flex max-md:max-w-full max-md:overflow-x-auto">
      <button v-for="y in analysis.available_years" :key="y" @click="load(y)" type="button"
        class="flex flex-col items-center min-w-[7.5rem] max-md:min-w-[5.5rem] max-md:shrink-0 px-5 max-md:px-3 py-2 rounded-lg transition cursor-pointer border"
        :class="y === year
          ? 'bg-primary-600 border-primary-600 text-white shadow-md'
          : 'bg-surface border-neutral-200 text-neutral-600 hover:border-primary-300 hover:text-neutral-900'">
        <span class="text-xl font-bold leading-none tracking-tight">{{ y }}</span>
        <span class="text-[11px] font-semibold uppercase tracking-wider mt-1"
          :class="y === year ? 'text-white/85' : 'text-neutral-400'">
          {{ y < new Date().getFullYear() ? t('tax.tag_retro') : t('tax.tag_forecast') }}
        </span>
      </button>
    </div>

    <div v-if="loading" class="text-center text-neutral-500 py-12">{{ t('common.loading') }}</div>
    <div v-else-if="error" class="rounded-md bg-danger-50 border border-danger-500/40 px-3 py-2 text-sm text-danger-500">{{ error }}</div>

    <div v-else-if="analysis" class="grid grid-cols-1 lg:grid-cols-[300px_1fr] gap-6 items-start">
      <!-- ── PROFIL ── -->
      <div class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm lg:sticky lg:top-4">
        <h2 class="text-xs font-semibold uppercase tracking-wide text-neutral-500 mb-4">{{ t('tax.profile') }}</h2>

        <div class="space-y-4">
          <div>
            <label class="block text-xs font-medium text-neutral-700 mb-1">{{ t('tax.activity') }}</label>
            <select v-model.number="profile.activity_rate" class="w-full h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
              <option :value="60">{{ t('tax.activity_60') }}</option>
              <option :value="80">{{ t('tax.activity_80') }}</option>
              <option :value="40">{{ t('tax.activity_40') }}</option>
              <option :value="30">{{ t('tax.activity_30') }}</option>
            </select>
          </div>

          <div>
            <label class="block text-xs font-medium text-neutral-700 mb-1">{{ t('tax.expense_mode') }}</label>
            <div class="flex rounded-md border border-neutral-300 overflow-hidden text-sm mb-2">
              <button type="button" @click="profile.use_actual_expenses = false"
                :class="!profile.use_actual_expenses ? 'bg-primary-600 text-white' : 'bg-surface text-neutral-700 hover:bg-neutral-50'"
                class="flex-1 px-3 h-9 cursor-pointer">{{ t('tax.expense_pausal') }}</button>
              <button type="button" @click="profile.use_actual_expenses = true"
                :class="profile.use_actual_expenses ? 'bg-primary-600 text-white' : 'bg-surface text-neutral-700 hover:bg-neutral-50'"
                class="flex-1 px-3 h-9 cursor-pointer border-l border-neutral-300">{{ t('tax.expense_actual') }}</button>
            </div>
            <TaxAmountInput v-if="profile.use_actual_expenses" v-model="profile.actual_expenses" v-bind="profileField('actual_expenses')"
              min="0" :placeholder="t('tax.expense_actual_ph')" class="bg-surface text-sm font-mono" />
            <p class="text-xs text-neutral-400 mt-1">{{ t('tax.expense_mode_hint') }}</p>
          </div>

          <div>
            <label class="block text-xs font-medium text-neutral-700 mb-1">{{ t('tax.band') }}</label>
            <select v-model="profile.flat_tax_band" class="w-full h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
              <option value="band1">{{ t('tax.band_band1') }}</option>
              <option value="band2">{{ t('tax.band_band2') }}</option>
              <option value="band3">{{ t('tax.band_band3') }}</option>
              <option value="none">{{ t('tax.band_none') }}</option>
            </select>
          </div>

          <!-- DPH info (mění se v Nastavení) -->
          <div class="flex items-center justify-between text-xs py-2 border-t border-neutral-100">
            <span class="text-neutral-600">{{ t('settings.is_vat_payer') }}</span>
            <span :class="analysis.is_vat_payer ? 'text-danger-600 font-medium' : 'text-success-600 font-medium'">
              {{ analysis.is_vat_payer ? t('common.yes') : t('common.no') }}
            </span>
          </div>

          <label class="flex items-center justify-between gap-2 py-2 border-t border-neutral-100 cursor-pointer">
            <span class="text-xs font-medium text-neutral-700">
              {{ t('tax.secondary') }}
              <small class="block font-normal text-neutral-400">{{ t('tax.secondary_hint') }}</small>
            </span>
            <input v-model="profile.is_secondary" type="checkbox" class="rounded border-neutral-300 text-primary-600 shrink-0">
          </label>

          <label class="flex items-center justify-between gap-2 py-2 border-t border-neutral-100 cursor-pointer">
            <span class="text-xs font-medium text-neutral-700">
              {{ t('tax.spouse') }}
              <small class="block font-normal text-neutral-400">{{ t('tax.spouse_hint') }}</small>
            </span>
            <input v-model="profile.spouse_credit" type="checkbox" class="rounded border-neutral-300 text-primary-600 shrink-0">
          </label>

          <div class="flex items-center justify-between gap-2">
            <label class="text-xs font-medium text-neutral-700">{{ t('tax.children') }}</label>
            <div class="flex items-center border border-neutral-300 rounded-md overflow-hidden">
              <button type="button" @click="incKids(-1)" class="w-8 h-8 bg-neutral-100 hover:bg-neutral-200 text-neutral-700">−</button>
              <span class="w-10 text-center text-sm font-semibold">{{ profile.children_count }}</span>
              <button type="button" @click="incKids(1)" class="w-8 h-8 bg-neutral-100 hover:bg-neutral-200 text-neutral-700">+</button>
            </div>
          </div>

          <div>
            <label class="block text-xs font-medium text-neutral-700 mb-1">{{ t('tax.mortgage') }}</label>
            <TaxAmountInput v-model="profile.mortgage_interest" v-bind="profileField('mortgage_interest')" min="0" step="1000" class="text-sm text-right" />
            <p class="text-[11px] text-neutral-400 mt-1">{{ t('tax.mortgage_hint') }}</p>
            <label class="flex items-center gap-2 mt-2 text-xs text-neutral-700">
              <input v-model="profile.mortgage_pre_2021" type="checkbox" class="rounded border-neutral-300">
              {{ t('tax.mortgage_pre_2021') }}
            </label>
          </div>

          <div>
            <label class="block text-xs font-medium text-neutral-700 mb-1">{{ t('tax.pension') }}</label>
            <TaxAmountInput v-model="profile.pension_contrib" v-bind="profileField('pension_contrib')" min="0" step="1000" class="text-sm text-right" />
            <p class="text-[11px] text-neutral-400 mt-1">{{ t('tax.pension_hint') }}</p>
          </div>

          <button @click="save" :disabled="saving"
            :class="[btnFilled('primary'), 'w-full justify-center']">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ saving ? t('common.saving') : t('tax.save') }}
          </button>
        </div>
      </div>

      <!-- ── VÝSLEDKY ── -->
      <div>
        <TaxOptimizerEetOff
          v-if="analysis.eet_off_terms && analysis.profile.flat_tax_band === 'band1' && profile.flat_tax_band === 'band1'"
          :key="year"
          :year="year"
          :terms="analysis.eet_off_terms"
          class="mb-4"
        />
        <!-- Čistý příjem za minulý měsíc (odhad, nezávisle na zvoleném roce) -->
        <div v-if="analysis.last_month" class="bg-surface border border-neutral-200 rounded-lg shadow-sm mb-6 overflow-hidden">
          <button type="button" @click="lastMonthOpen = !lastMonthOpen"
            class="w-full flex items-center justify-between gap-3 px-5 py-4 text-left cursor-pointer hover:bg-neutral-50">
            <div>
              <div class="text-xs font-semibold uppercase tracking-wide text-neutral-500">
                {{ t('tax.last_month_title', { month: formatMonth(analysis.last_month.ym) }) }}
              </div>
              <!-- Zelená natvrdo tvrdila „vyděláno" i u záporného čistého příjmu
                   (měsíc s vyššími náklady než příjmy). Barva musí následovat
                   znaménko, jinak ztrácí význam. -->
              <div class="text-2xl font-bold font-mono mt-1" :class="netIncomeClass">{{ formatMoney(analysis.last_month.net_income, 'CZK') }}</div>
            </div>
            <span class="text-neutral-400 transition-transform shrink-0" :class="lastMonthOpen ? 'rotate-180' : ''">▾</span>
          </button>
          <div v-if="lastMonthOpen" class="px-5 pb-5 border-t border-neutral-100">
            <table class="w-full text-sm mt-3">
              <tbody>
                <tr class="border-b border-neutral-100"><td class="py-1.5 text-neutral-600">{{ t('tax.last_month_revenue') }}</td><td class="py-1.5 text-right font-medium font-mono">{{ formatMoney(analysis.last_month.revenue, 'CZK') }}</td></tr>
                <tr class="border-b border-neutral-100"><td class="py-1.5 text-neutral-600">− {{ t('tax.last_month_expenses') }}</td><td class="py-1.5 text-right font-medium font-mono">{{ formatMoney(analysis.last_month.expenses, 'CZK') }}</td></tr>
                <tr class="border-b border-neutral-100"><td class="py-1.5 text-neutral-600">= {{ t('tax.last_month_profit') }}</td><td class="py-1.5 text-right font-medium font-mono">{{ formatMoney(analysis.last_month.profit, 'CZK') }}</td></tr>
                <tr class="border-b border-neutral-100"><td class="py-1.5 text-neutral-600">{{ t('tax.last_month_tax') }}</td><td class="py-1.5 text-right font-medium font-mono">{{ formatMoney(analysis.last_month.income_tax, 'CZK') }}</td></tr>
                <tr class="border-b border-neutral-100"><td class="py-1.5 text-neutral-600">{{ t('tax.last_month_social') }}</td><td class="py-1.5 text-right font-medium font-mono">{{ formatMoney(analysis.last_month.social, 'CZK') }}</td></tr>
                <tr class="border-b border-neutral-100"><td class="py-1.5 text-neutral-600">{{ t('tax.last_month_health') }}</td><td class="py-1.5 text-right font-medium font-mono">{{ formatMoney(analysis.last_month.health, 'CZK') }}</td></tr>
                <tr><td class="pt-2 font-bold" :class="netIncomeClass">{{ t('tax.last_month_net') }}</td><td class="pt-2 text-right font-bold font-mono" :class="netIncomeClass">{{ formatMoney(analysis.last_month.net_income, 'CZK') }}</td></tr>
              </tbody>
            </table>
            <p class="mt-2 text-[11px] text-neutral-400">{{ t('tax.last_month_hint') }}</p>
          </div>
        </div>

        <!-- Změna měsíční zálohy paušálu uprostřed roku (2026: 1. pásmo od 1. 7.) -->
        <div v-if="pausalChange" class="flex gap-3 items-start bg-warning-50 border border-warning-200 rounded-xl px-4 py-3 mb-6">
          <span class="text-xl leading-none">📆</span>
          <div class="text-sm text-neutral-700">
            <div class="font-semibold text-warning-800">
              {{ t('tax.pausal_rate_change', {
                month: formatMonth(pausalChange.from.slice(0, 7)),
                prev: formatMoney(pausalChange.previousMonthly, 'CZK'),
                next: formatMoney(pausalChange.monthly, 'CZK'),
              }) }}
            </div>
            {{ t('tax.pausal_rate_change_hint', {
              overpaid: formatMoney(pausalChange.overpaid, 'CZK'),
              months: pausalChange.monthsAtPrevious,
              reduced: formatMoney(pausalChange.reducedAdvance, 'CZK'),
            }) }}
          </div>
        </div>

        <!-- RETROSPEKTIVA (uzavřený rok) -->
        <template v-if="cmp">
          <div class="text-sm text-neutral-500 mb-3">
            {{ t('tax.income_label') }}: <span class="font-mono font-semibold text-neutral-900">{{ formatMoney(income, 'CZK') }}</span>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-4">
            <!-- Paušál -->
            <div class="relative border rounded-xl p-5 bg-surface"
              :class="[cmp.winner === 'pausal' ? 'border-success-600 ring-2 ring-success-50' : 'border-neutral-200', !cmp.pausal.ok ? 'opacity-60' : '']">
              <span v-if="cmp.winner === 'pausal'" class="absolute -top-2.5 left-4 bg-success-600 text-white text-[10px] font-bold uppercase tracking-wide px-2 py-0.5 rounded-full">{{ t('tax.best') }}</span>
              <div class="text-xs font-bold uppercase tracking-wide text-neutral-500">{{ t('tax.scenario_pausal') }}</div>
              <div class="text-3xl font-bold mt-2 mb-1 font-mono">{{ cmp.pausal.ok ? formatMoney(cmp.pausal.total, 'CZK') : '—' }}</div>
              <div class="text-xs text-neutral-500">
                <template v-if="cmp.pausal.ok">
                  {{ t('tax.band_' + cmp.pausal.eff) }}
                  <span v-if="cmp.pausal.note" class="text-warning-600"> · {{ t('tax.surcharge') }} {{ formatMoney(cmp.pausal.surcharge, 'CZK') }}</span>
                </template>
                <template v-else>{{ cmp.pausal.reason === 'vat_payer'
                  ? t('tax.vat_payer_note')
                  : t('tax.over_2m_note', { limit: formatMoney(cmp.pausal.ceiling ?? vatLimitLow, 'CZK') }) }}</template>
              </div>
              <!-- Měsíční zálohy — při změně sazby uprostřed roku po obdobích, ne průměr -->
              <div v-if="cmp.pausal.ok && pausalMonths.length" class="mt-2 space-y-0.5">
                <div v-for="p in pausalMonths" :key="p.from" class="flex justify-between gap-2 text-[11px] text-neutral-500">
                  <span>{{ pausalMonths.length > 1 ? periodLabel(p.from, p.to) : t('tax.pausal_monthly_label') }}</span>
                  <span class="font-mono text-neutral-700">{{ t('tax.pausal_per_month', { amount: formatMoney(p.amount, 'CZK') }) }}</span>
                </div>
              </div>
            </div>
            <!-- Běžný režim -->
            <div class="relative border rounded-xl p-5 bg-surface"
              :class="cmp.winner === 'regular' ? 'border-success-600 ring-2 ring-success-50' : 'border-neutral-200'">
              <span v-if="cmp.winner === 'regular'" class="absolute -top-2.5 left-4 bg-success-600 text-white text-[10px] font-bold uppercase tracking-wide px-2 py-0.5 rounded-full">{{ t('tax.best') }}</span>
              <div class="text-xs font-bold uppercase tracking-wide text-neutral-500">{{ t('tax.scenario_regular', { rate: profile.activity_rate }) }}</div>
              <div class="text-3xl font-bold mt-2 mb-1 font-mono">{{ formatMoney(cmp.regular.total, 'CZK') }}</div>
              <div class="text-xs text-neutral-500">
                {{ t('tax.bd_tax') }}
                <span :class="cmp.regular.isBonus ? 'text-success-600 font-medium' : ''">{{ formatMoney(cmp.regular.incomeTax, 'CZK') }}</span>
                + {{ t('tax.insurance') }} {{ formatMoney(cmp.regular.soc + cmp.regular.hea, 'CZK') }}
              </div>
            </div>
          </div>

          <!-- Verdikt -->
          <div class="flex gap-3 items-start bg-primary-50 border border-primary-100 rounded-xl px-4 py-3 mb-4">
            <span class="text-xl leading-none">{{ cmp.delta !== null && cmp.delta > 0 ? '📌' : '🔁' }}</span>
            <div class="text-sm text-neutral-700">
              <template v-if="cmp.delta !== null">
                <div class="font-semibold text-primary-700">
                  {{ t('tax.verdict', { regime: cmp.winner === 'pausal' ? t('tax.scenario_pausal') : t('tax.scenario_regular', { rate: profile.activity_rate }), amount: formatMoney(Math.abs(cmp.delta), 'CZK') }) }}
                </div>
                {{ cmp.delta > 0 ? t('tax.verdict_pausal_hint') : t('tax.verdict_regular_hint') }}
              </template>
              <div v-else class="font-semibold text-primary-700">{{ t('tax.pausal_unavailable') }}</div>
            </div>
          </div>

          <!-- Rozpad -->
          <div class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
            <h2 class="text-xs font-semibold uppercase tracking-wide text-neutral-500 mb-3">{{ t('tax.breakdown') }}</h2>
            <table class="w-full text-sm">
              <tbody>
                <tr class="border-b border-neutral-100"><td class="py-1.5 text-neutral-600">{{ t('tax.bd_income') }}</td><td class="py-1.5 text-right font-medium font-mono">{{ formatMoney(income, 'CZK') }}</td></tr>
                <tr class="border-b border-neutral-100"><td class="py-1.5 text-neutral-600">− {{ cmp.regular.useActual ? t('tax.bd_expenses_actual') : t('tax.bd_expenses', { rate: profile.activity_rate }) }}</td><td class="py-1.5 text-right font-medium font-mono">{{ formatMoney(cmp.regular.exp, 'CZK') }}</td></tr>
                <tr class="border-b border-neutral-100"><td class="py-1.5 text-neutral-600">− {{ t('tax.bd_deductions') }}</td><td class="py-1.5 text-right font-medium font-mono">{{ formatMoney(cmp.regular.ded, 'CZK') }}</td></tr>
                <tr class="border-b border-neutral-100"><td class="py-1.5 text-neutral-600">= {{ t('tax.bd_base') }}</td><td class="py-1.5 text-right font-medium font-mono">{{ formatMoney(cmp.regular.base, 'CZK') }}</td></tr>
                <tr class="border-b border-neutral-100"><td class="py-1.5 text-neutral-600">{{ t('tax.bd_tax_after') }}</td><td class="py-1.5 text-right font-medium font-mono" :class="cmp.regular.isBonus ? 'text-success-600' : ''">{{ formatMoney(cmp.regular.incomeTax, 'CZK') }}</td></tr>
                <tr class="border-b border-neutral-100"><td class="py-1.5 text-neutral-600">+ {{ t('tax.bd_social') }}</td><td class="py-1.5 text-right font-medium font-mono">{{ formatMoney(cmp.regular.soc, 'CZK') }}</td></tr>
                <tr class="border-b border-neutral-100"><td class="py-1.5 text-neutral-600">+ {{ t('tax.bd_health') }}</td><td class="py-1.5 text-right font-medium font-mono">{{ formatMoney(cmp.regular.hea, 'CZK') }}</td></tr>
                <tr><td class="pt-2 font-bold text-neutral-900">{{ t('tax.bd_total') }}</td><td class="pt-2 text-right font-bold font-mono">{{ formatMoney(cmp.regular.total, 'CZK') }}</td></tr>
                <tr class="border-t-2 border-neutral-200"><td class="pt-2 font-bold text-success-700">= {{ t('tax.bd_net') }}</td><td class="pt-2 text-right font-bold font-mono text-success-700">{{ formatMoney(cmp.regular.net, 'CZK') }}</td></tr>
                <tr><td class="py-1 text-neutral-500 text-xs">{{ t('tax.bd_effective') }}</td><td class="py-1 text-right text-xs text-neutral-500 font-mono">{{ (cmp.regular.eff * 100).toFixed(1) }} %</td></tr>
                <tr v-if="prevNet && yoyNetPct !== null">
                  <td class="py-1 text-neutral-500 text-xs">{{ t('tax.yoy_net', { year: prevNet.year }) }}</td>
                  <td class="py-1 text-right text-xs font-mono">
                    <span class="text-neutral-500">{{ formatMoney(prevNet.net, 'CZK') }}</span>
                    <span class="ml-1" :class="yoyNetPct >= 0 ? 'text-success-600' : 'text-danger-500'">{{ yoyNetPct >= 0 ? '▲' : '▼' }} {{ Math.abs(yoyNetPct).toFixed(0) }} %</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </template>

        <!-- PREDIKCE (běžící rok) -->
        <template v-else-if="pred">
          <div class="grid grid-cols-3 gap-4 mb-4">
            <div class="bg-surface border border-neutral-200 rounded-lg p-4 shadow-sm">
              <div class="text-[11px] uppercase tracking-wide text-neutral-500 font-medium">{{ t('tax.kpi_ytd') }}</div>
              <div class="text-xl font-bold mt-1 font-mono">{{ formatMoney(pred.ytd, 'CZK') }}</div>
            </div>
            <div class="bg-surface border border-neutral-200 rounded-lg p-4 shadow-sm">
              <div class="text-[11px] uppercase tracking-wide text-neutral-500 font-medium">{{ t('tax.kpi_rate') }}</div>
              <div class="text-xl font-bold mt-1 font-mono">{{ formatMoney(pred.run, 'CZK') }}</div>
            </div>
            <div class="bg-surface border border-neutral-200 rounded-lg p-4 shadow-sm">
              <div class="text-[11px] uppercase tracking-wide text-neutral-500 font-medium">{{ t('tax.kpi_projection') }}</div>
              <div class="text-xl font-bold mt-1 font-mono" :class="pred.proj > vatLimitLow ? 'text-danger-600' : ''">{{ formatMoney(pred.proj, 'CZK') }}</div>
            </div>
          </div>

          <div class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
            <h2 class="text-xs font-semibold uppercase tracking-wide text-neutral-500 mb-4">{{ t('tax.thermometer') }} · {{ year }}</h2>

            <!-- teploměr -->
            <div class="relative h-7 rounded-md overflow-hidden border border-neutral-200 bg-gradient-to-r from-success-50 from-[75%] to-warning-50 to-[75%]">
              <div class="absolute inset-y-0 left-0 bg-primary-600/90" :style="{ width: pct(pred.ytd) + '%' }"></div>
              <div class="absolute inset-y-[-4px] w-0.5 bg-danger-600" :style="{ left: pct(pred.proj) + '%' }"></div>
            </div>
            <div class="relative h-8 mt-1">
              <div v-for="tk in ticks" :key="tk.v" class="absolute -translate-x-1/2 text-center" :style="{ left: pct(tk.v) + '%' }">
                <div class="w-px h-2 bg-neutral-300 mx-auto mb-0.5"></div>
                <div class="text-[10px] text-neutral-500 font-medium whitespace-nowrap">{{ tk.l }}</div>
              </div>
            </div>

            <!-- varování -->
            <div class="space-y-2 mt-4">
              <div v-for="x in pred.cross" :key="x.key"
                class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm border"
                :class="x.will ? 'bg-danger-50 border-danger-500/30 text-danger-600' : 'bg-success-50 border-success-600/20 text-success-700'">
                <span>{{ x.will ? '⚠' : '✓' }}</span>
                <div>
                  <b>{{ t('tax.limit_' + x.key) }}</b> · {{ formatMoney(x.val, 'CZK') }} —
                  {{ x.will ? t('tax.will_cross_in', { month: monthLabel(x.month) }) : t('tax.wont_cross') }}
                </div>
              </div>

              <!-- Vedlejší činnost: rozhodná částka pro placení sociálního pojištění (měří se proti zisku) -->
              <div v-if="pred.secondary"
                class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm border"
                :class="pred.secondary.will ? 'bg-danger-50 border-danger-500/30 text-danger-600' : 'bg-success-50 border-success-600/20 text-success-700'">
                <span>{{ pred.secondary.will ? '⚠' : '✓' }}</span>
                <div>
                  <b>{{ t('tax.limit_social_secondary') }}</b> · {{ formatMoney(pred.secondary.threshold, 'CZK') }} —
                  {{ pred.secondary.will
                    ? t('tax.social_secondary_cross', { month: monthLabel(pred.secondary.month), profit: formatMoney(pred.secondary.profit, 'CZK') })
                    : t('tax.social_secondary_ok', { profit: formatMoney(pred.secondary.profit, 'CZK') }) }}
                </div>
              </div>
            </div>

            <!-- tip -->
            <div v-if="pred.deferMonth" class="flex gap-3 mt-4 bg-warning-50 border border-warning-500/40 rounded-lg px-4 py-3 text-sm text-warning-600">
              <span>💡</span>
              <span>{{ t('tax.defer_tip', { month: monthLabel(pred.deferMonth), limit: formatMoney(pred.deferLimit ?? vatLimitLow, 'CZK') }) }}</span>
            </div>
          </div>
        </template>

        <p class="mt-5 text-[11px] text-neutral-400 border-t border-neutral-200 pt-3">{{ t('tax.disclaimer') }}</p>
      </div>
    </div>
  </div>
</template>
