<script setup lang="ts">
import { formatDate } from '@/composables/useFormat'
import { computed, nextTick, onMounted, ref } from 'vue'
import { isAxiosError } from 'axios'
import { useI18n } from 'vue-i18n'
import {
  payrollApi,
  type PayrollBalanceRoundingMode,
  type PayrollBusinessDayRule,
  type PayrollDeliveryChannel,
  type PayrollEmployerPolicy,
  type PayrollEmployerPolicyPayload,
  type PayrollOptionalPolicyState,
  type PayrollSetupCheck,
  type PayrollSetupCheckItem,
} from '@/api/payroll'
import { useToast } from '@/composables/useToast'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import ColumnPicker from '@/components/ui/ColumnPicker.vue'
import DensityToggle from '@/components/ui/DensityToggle.vue'
import { useTablePrefs, type ColumnDef } from '@/composables/useTablePrefs'
import DateInput from '@/components/ui/DateInput.vue'

const props = defineProps<{
  canWrite: boolean
  period?: string
}>()

const { t, te } = useI18n()
const toast = useToast()
const loading = ref(true)
const saving = ref(false)
const editorOpen = ref(false)
const editorSection = ref<HTMLElement | null>(null)
const editingId = ref<number | null>(null)
const policies = ref<PayrollEmployerPolicy[]>([])
/** Datum, odkdy firma vede mzdy — výchozí účinnost úplně první politiky. */
const payrollStartDate = ref<string | null>(null)
const loadingStartDate = ref(true)
const requestedDate = computed(() => /^\d{4}-(0[1-9]|1[0-2])$/.test(props.period ?? '') ? `${props.period}-01` : null)
const COLUMNS: ColumnDef[] = [
  { key: 'validity', labelKey: 'payroll.employer.policies.validity', required: true },
  { key: 'payday', labelKey: 'payroll.employer.policies.payday' },
  { key: 'automation', labelKey: 'payroll.employer.policies.automation' },
  { key: 'state', labelKey: 'payroll.employer.policies.state' },
  { key: 'actions', labelKey: 'common.actions', required: true },
]
const tbl = useTablePrefs('payroll-employer-policies', COLUMNS)
const pageSize = 25
const total = ref(0)
const offset = ref(0)
const currentPage = computed(() => Math.floor(offset.value / pageSize) + 1)
const setup = ref<PayrollSetupCheck | null>(null)
const loadError = ref('')
const setupError = ref('')
const saveError = ref('')
const conflict = ref(false)
const showValidation = ref(false)
const effectiveOn = ref(requestedDate.value ?? localDate())
const form = ref<PayrollEmployerPolicyPayload>(newPolicy())

function localDate(): string {
  const now = new Date()
  const year = now.getFullYear()
  const month = String(now.getMonth() + 1).padStart(2, '0')
  const day = String(now.getDate()).padStart(2, '0')
  return `${year}-${month}-${day}`
}

function newPolicy(): PayrollEmployerPolicyPayload {
  return {
    valid_from: localDate(),
    valid_to: null,
    payday_day: 10,
    payday_month_offset: 1,
    payday_business_day_rule: 'previous_business_day',
    balance_rounding_mode: 'exact_minor_units',
    home_office_policy: 'not_used',
    travel_expense_policy: 'not_used',
    leave_entitlement_weeks: 5,
    pay_monthly_holiday_at_average: false,
    // Prázdné výchozí sazby příplatků: firma je nemá sjednané, dokud je
    // nevyplní. Nula by znamenala „sjednáno nula procent", což u zákonného
    // příplatku není totéž — proto null.
    ...emptySurcharges(),
    automatic_posting_enabled: false,
    delivery_channel: 'disabled',
    delivery_verified_on: null,
    source_kind: 'manual',
    source_reference: null,
    row_version: 0,
  }
}

/** Výchozí sazby příplatků § 114 až § 118 (migrace 1846). */
const SURCHARGE_KINDS = [
  'overtime',
  'holiday',
  'night',
  'weekend',
  'difficult_environment',
] as const

type SurchargeFields = Pick<
  PayrollEmployerPolicyPayload,
  'overtime_rate_bp' | 'holiday_rate_bp' | 'night_rate_bp' | 'weekend_rate_bp'
  | 'difficult_environment_rate_bp'
  | 'overtime_fixed_hourly_minor' | 'holiday_fixed_hourly_minor'
  | 'night_fixed_hourly_minor' | 'weekend_fixed_hourly_minor'
  | 'difficult_environment_fixed_hourly_minor'
>

/**
 * Zadávaná podoba sazeb: procento v procentech, pevná částka v korunách.
 * Na drátě jdou bázové body a haléře (celá čísla), převádí se až při uložení —
 * viz `surchargePayload()`.
 */
type SurchargeKind = (typeof SURCHARGE_KINDS)[number]
type SurchargeForm = 'percent' | 'fixed'

const surchargeForms = ref<Record<SurchargeKind, SurchargeForm>>({
  overtime: 'percent',
  holiday: 'percent',
  night: 'percent',
  weekend: 'percent',
  difficult_environment: 'percent',
})
/*
 * Unie `string | number`: `v-model` nad `<input type="number">` převádí hodnotu
 * sám na číslo, takže model nese jednou prázdný řetězec a jednou číslo. Týž
 * důvod jako u sazeb na kartě vztahu.
 */
const surchargeValues = ref<Record<SurchargeKind, string | number>>({
  overtime: '',
  holiday: '',
  night: '',
  weekend: '',
  difficult_environment: '',
})

/** Číslo z formuláře, nebo `null` u prázdného pole. Čárka i tečka projdou. */
function surchargeNumber(raw: string | number): number | null {
  const normalized = String(raw ?? '').trim().replace(',', '.')
  if (normalized === '') return null
  const value = Number(normalized)
  return Number.isFinite(value) && value > 0 ? value : null
}

/** Celá čísla na drát: procento → bázové body, koruny → haléře. */
function surchargePayload(): SurchargeFields {
  const result = emptySurcharges()
  for (const kind of SURCHARGE_KINDS) {
    const value = surchargeNumber(surchargeValues.value[kind])
    if (value === null) continue
    if (surchargeForms.value[kind] === 'fixed') {
      result[`${kind}_fixed_hourly_minor`] = Math.round(value * 100)
    } else {
      result[`${kind}_rate_bp`] = Math.round(value * 100)
    }
  }
  return result
}

/** Uložené sazby zpět do formuláře; způsob se pozná podle vyplněného pole. */
function fillSurcharges(source: SurchargeFields) {
  for (const kind of SURCHARGE_KINDS) {
    const fixed = source[`${kind}_fixed_hourly_minor`]
    const rate = source[`${kind}_rate_bp`]
    if (fixed !== null) {
      surchargeForms.value[kind] = 'fixed'
      surchargeValues.value[kind] = String(fixed / 100)
    } else {
      surchargeForms.value[kind] = 'percent'
      surchargeValues.value[kind] = rate === null ? '' : String(rate / 100)
    }
  }
}

/** Sazba mimo podporovaný rozsah — server ji odmítne, tohle je včasná věta. */
const surchargeInvalid = computed(() => SURCHARGE_KINDS.some((kind) => {
  const raw = String(surchargeValues.value[kind] ?? '').trim()
  if (raw === '') return false
  const value = surchargeNumber(raw)
  if (value === null) return true
  return surchargeForms.value[kind] === 'fixed' ? value > 1000 : value > 500
}))

function emptySurcharges(): SurchargeFields {
  return {
    overtime_rate_bp: null,
    holiday_rate_bp: null,
    night_rate_bp: null,
    weekend_rate_bp: null,
    difficult_environment_rate_bp: null,
    overtime_fixed_hourly_minor: null,
    holiday_fixed_hourly_minor: null,
    night_fixed_hourly_minor: null,
    weekend_fixed_hourly_minor: null,
    difficult_environment_fixed_hourly_minor: null,
  }
}

function surchargesOf(policy: PayrollEmployerPolicy): SurchargeFields {
  return {
    overtime_rate_bp: policy.overtime_rate_bp,
    holiday_rate_bp: policy.holiday_rate_bp,
    night_rate_bp: policy.night_rate_bp,
    weekend_rate_bp: policy.weekend_rate_bp,
    difficult_environment_rate_bp: policy.difficult_environment_rate_bp,
    overtime_fixed_hourly_minor: policy.overtime_fixed_hourly_minor,
    holiday_fixed_hourly_minor: policy.holiday_fixed_hourly_minor,
    night_fixed_hourly_minor: policy.night_fixed_hourly_minor,
    weekend_fixed_hourly_minor: policy.weekend_fixed_hourly_minor,
    difficult_environment_fixed_hourly_minor:
      policy.difficult_environment_fixed_hourly_minor,
  }
}

const businessDayOptions = computed(() => options<PayrollBusinessDayRule>(
  'business_day_rule',
  ['none', 'previous_business_day', 'next_business_day'],
))
const roundingOptions = computed(() => options<PayrollBalanceRoundingMode>(
  'rounding',
  ['exact_minor_units', 'nearest_crown', 'up_to_crown'],
))
const optionalPolicyOptions = computed(() => options<PayrollOptionalPolicyState>(
  'optional_policy',
  ['not_used', 'manual_review', 'configured'],
))
/*
 * Šifrovaný e-mail (S/MIME) se nenabízí: odesílání ho neumí a server ho
 * odmítne uložit. Ukáže se jen u politiky, která ho má uložený z dřívějška,
 * aby šlo vidět, co v ní je — a hned vedle upozornění, že je potřeba ho změnit.
 */
const deliveryOptions = computed(() => options<PayrollDeliveryChannel>(
  'delivery',
  form.value.delivery_channel === 'smime_email'
    ? ['disabled', 'employee_portal', 'smime_email', 'manual_handover']
    : ['disabled', 'employee_portal', 'manual_handover'],
))
const deliveryChannelUnsupported = computed(() => form.value.delivery_channel === 'smime_email')
/**
 * Co brání uložení, pojmenované po polích. Jedna společná věta „zkontrolujte
 * období platnosti, výplatní den, ověření kanálu a délku reference" nutila
 * účetní hledat, které ze čtyř to je.
 *
 * Datum ověření doručovacího kanálu tu ZÁMĚRNĚ NENÍ. Vyžadovat ho k uložení
 * politiky byla naše podmínka, ne cizí: skutečnou pojistkou je
 * {@see PayrollSecureDeliveryPolicy} na straně serveru, která bez potvrzeného
 * data výplatnici stejně neodešle. Do teď stačilo vybrat způsob předávání a
 * celá politika (výplatní den, zaokrouhlení, dovolená) se odmítla uložit.
 */
const problems = computed<string[]>(() => {
  const list: string[] = []
  if (!/^\d{4}-\d{2}-\d{2}$/.test(form.value.valid_from)) {
    list.push(t('payroll.employer.policies.validation_fields.valid_from'))
  }
  const validTo = nullable(form.value.valid_to)
  if (validTo !== null
    && (!/^\d{4}-\d{2}-\d{2}$/.test(validTo) || validTo < form.value.valid_from)) {
    list.push(t('payroll.employer.policies.validation_fields.valid_to'))
  }
  if (form.value.pay_monthly_holiday_at_average) {
    const end = validTo ? new Date(`${validTo}T12:00:00`) : null
    if (!form.value.valid_from.endsWith('-01') || (end && end.getDate() !== new Date(end.getFullYear(), end.getMonth() + 1, 0).getDate())) {
      list.push(t('payroll.employer.policies.holiday_average_validity'))
    }
  }
  if (!Number.isInteger(form.value.payday_day)
    || form.value.payday_day < 1
    || form.value.payday_day > 31) {
    list.push(t('payroll.employer.policies.validation_fields.payday_day'))
  }
  // Čtyři týdny jsou zákonné minimum podle § 213 odst. 1 zákoníku práce,
  // horní mez je jen pojistka proti překlepu.
  if (!Number.isInteger(form.value.leave_entitlement_weeks)
    || form.value.leave_entitlement_weeks < 4
    || form.value.leave_entitlement_weeks > 12) {
    list.push(t('payroll.employer.policies.validation_fields.leave_entitlement_weeks'))
  }
  if ((form.value.source_reference?.length ?? 0) > 255) {
    list.push(t('payroll.employer.policies.validation_fields.source_reference'))
  }
  if (surchargeInvalid.value) {
    list.push(t('payroll.employer.policies.surcharges_invalid'))
  }
  const verifiedOn = nullable(form.value.delivery_verified_on)
  if (verifiedOn !== null && !/^\d{4}-\d{2}-\d{2}$/.test(verifiedOn)) {
    list.push(t('payroll.employer.policies.validation_fields.delivery_verified_on'))
  }
  return list
})

const valid = computed(() => problems.value.length === 0)

/**
 * Kanál je vybraný, ale datum ověření chybí. Není to chyba — politika se uloží.
 * Je to věta o tom, že se přes ten kanál zatím nic neodešle, protože doručovací
 * brána vyžaduje potvrzené datum.
 */
const deliveryUnverified = computed(() =>
  form.value.delivery_channel !== 'disabled'
  && nullable(form.value.delivery_verified_on) === null)

function options<T extends string>(group: string, values: T[]) {
  return values.map(value => ({
    value,
    label: t(`payroll.employer.policies.options.${group}.${value}`),
  }))
}

function nullable(value: string | null): string | null {
  const normalized = value?.trim() ?? ''
  return normalized === '' ? null : normalized
}

function normalizeDelivery() {
  if (form.value.delivery_channel === 'disabled') {
    form.value.delivery_verified_on = null
  }
}

/**
 * `pending` má vlastní, nenápadný tón: kontrola sice nevyšla, ale nastavení
 * neblokuje. Varovná barva by z nepovinné připravenosti dělala překážku.
 */
function statusClass(status: PayrollSetupCheckItem['status']): string {
  if (status === 'ok') return 'bg-success-50 text-success-700'

  return status === 'pending'
    ? 'bg-neutral-100 text-neutral-600'
    : 'bg-warning-50 text-warning-700'
}

const knownCheckCodes = new Set([
  'employer_settings',
  'effective_policy',
  'home_office_policy',
  'travel_expense_policy',
  'automatic_calculation',
  'automatic_posting',
  'automatic_payments',
  'secure_delivery',
  'jmhz_registry',
  'jmhz_certificate',
  'jmhz_feature_source',
])

/**
 * Text kontroly skládáme z kódu a stavu, takže ho `check:i18n` staticky
 * nevidí — chybějící kombinace se pozná až na stránce, kde vyskočí syrový klíč
 * (přesně to potkalo `jmhz_certificate.pending`). Server přitom posílá vlastní
 * českou hlášku, tak ji použijeme, kdykoliv překlad chybí: horší než přeložený
 * text, pořád ale text, ne klíč.
 */
function checkMessage(check: PayrollSetupCheckItem): string {
  const key = `payroll.employer.policies.checks.${check.code}.${check.status}`

  return knownCheckCodes.has(check.code) && te(key) ? t(key) : check.message
}

function policyIsEffective(policy: PayrollEmployerPolicy): boolean {
  return policy.valid_from <= effectiveOn.value
    && (policy.valid_to === null || policy.valid_to >= effectiveOn.value)
}

/** Sazby z právě účinné verze, ze kterých vychází nová. */
function currentEffectivePolicy(): SurchargeFields | null {
  const current = policies.value.find(policyIsEffective)
  return current === undefined ? null : surchargesOf(current)
}

function openEditor() {
  editorOpen.value = true
  void nextTick(() => editorSection.value?.scrollIntoView?.({ behavior: 'smooth', block: 'start' }))
}

function openNew() {
  editingId.value = null
  form.value = {
    ...newPolicy(),
    /*
     * PRVNÍ politika nesmí začínat dneškem. Mzdová politika (výplatní termín,
     * zaokrouhlení, nárok na dovolenou) platí od chvíle, kdy firma vede mzdy —
     * ne ode dne, kdy ji účetní opsala do aplikace. S dneškem si zablokovala
     * všechny předchozí měsíce: `PayrollRunSnapshotBuilder` pro ně nenajde
     * účinnou politiku a běh nejde ani uzamknout. Je to tatáž past jako
     * u účinnosti registrace u ČSSZ.
     *
     * Další politika v pořadí je skutečná ZMĚNA pravidel a ta nastává k datu,
     * které účetní vybere — tam zůstává dnešek rozumným výchozím bodem.
     */
    valid_from: requestedDate.value ?? (policies.value.length === 0 && payrollStartDate.value !== null
      ? payrollStartDate.value : effectiveOn.value),
  }
  // Nová verze vychází z té platné, aby účetní neopisovala sazby znovu.
  fillSurcharges(currentEffectivePolicy() ?? emptySurcharges())
  saveError.value = ''
  conflict.value = false
  showValidation.value = false
  openEditor()
}

function edit(policy: PayrollEmployerPolicy) {
  editingId.value = policy.id
  form.value = {
    valid_from: policy.valid_from,
    valid_to: policy.valid_to,
    payday_day: policy.payday_day,
    payday_month_offset: policy.payday_month_offset,
    payday_business_day_rule: policy.payday_business_day_rule,
    balance_rounding_mode: policy.balance_rounding_mode,
    home_office_policy: policy.home_office_policy,
    travel_expense_policy: policy.travel_expense_policy,
    leave_entitlement_weeks: policy.leave_entitlement_weeks,
    pay_monthly_holiday_at_average: policy.pay_monthly_holiday_at_average ?? false,
    ...surchargesOf(policy),
    automatic_posting_enabled: policy.automatic_posting_enabled,
    delivery_channel: policy.delivery_channel,
    delivery_verified_on: policy.delivery_verified_on,
    source_kind: policy.source_kind,
    source_reference: policy.source_reference,
    row_version: policy.row_version,
  }
  fillSurcharges(surchargesOf(policy))
  saveError.value = ''
  conflict.value = false
  showValidation.value = false
  openEditor()
}

async function load(): Promise<boolean> {
  loading.value = true
  loadError.value = ''
  setupError.value = ''
  let policiesLoaded = false
  const [policyResult, setupResult] = await Promise.allSettled([
    payrollApi.employerPolicies(undefined, { limit: pageSize, offset: offset.value }),
    payrollApi.payrollSetupCheck(effectiveOn.value),
  ])
  if (policyResult.status === 'fulfilled') {
    policies.value = policyResult.value.items
    total.value = policyResult.value.total
    policiesLoaded = true
    if (policyResult.value.total === 0 && props.canWrite && !editorOpen.value) {
      openNew()
    }
  } else {
    loadError.value = apiMessage(policyResult.reason)
      || t('payroll.employer.policies.load_failed')
  }
  if (setupResult.status === 'fulfilled') {
    setup.value = setupResult.value
  } else {
    setupError.value = apiMessage(setupResult.reason)
      || t('payroll.employer.policies.setup_failed')
  }
  loading.value = false
  return policiesLoaded
}

/**
 * Načtení JEN stránky historie, bez kontroly připravenosti.
 *
 * Po uložení a při listování se checklist netahá znovu — je to samostatný
 * dotaz a jeho opakování by přebilo hlášku, kterou uložení právě vypsalo.
 */
async function loadPolicies(): Promise<boolean> {
  loading.value = true
  loadError.value = ''
  try {
    const page = await payrollApi.employerPolicies(undefined, {
      limit: pageSize,
      offset: offset.value,
    })
    policies.value = page.items
    total.value = page.total
    if (page.total === 0 && props.canWrite && !editorOpen.value) openNew()
    return true
  } catch (error: unknown) {
    loadError.value = apiMessage(error) || t('payroll.employer.policies.load_failed')
    return false
  } finally {
    loading.value = false
  }
}

function goToPage(nextPage: number) {
  offset.value = Math.max(0, (nextPage - 1) * pageSize)
  void loadPolicies()
}

async function reloadCurrent() {
  const policyId = editingId.value
  if (policyId === null) return

  const loaded = await load()
  if (!loaded) return

  const current = policies.value.find(policy => policy.id === policyId)
  if (current) {
    edit(current)
    return
  }

  editorOpen.value = false
  editingId.value = null
}

async function reloadSetup() {
  loading.value = true
  setupError.value = ''
  try {
    setup.value = await payrollApi.payrollSetupCheck(effectiveOn.value)
  } catch (error: unknown) {
    setupError.value = apiMessage(error) || t('payroll.employer.policies.setup_failed')
  } finally {
    loading.value = false
  }
}

async function save() {
  showValidation.value = true
  saveError.value = ''
  conflict.value = false
  if (!props.canWrite || !valid.value) return

  saving.value = true
  try {
    const payload: PayrollEmployerPolicyPayload = {
      ...form.value,
      ...surchargePayload(),
      valid_to: nullable(form.value.valid_to),
      delivery_verified_on: nullable(form.value.delivery_verified_on),
      source_reference: nullable(form.value.source_reference),
    }
    if (editingId.value === null) {
      await payrollApi.createEmployerPolicy(payload)
      // Nová revize sedí podle `valid_from` kdekoli v historii, ne nutně na
      // začátku načtené stránky — dopsat ji lokálně by rozešlo pořadí
      // i celkový počet, takže se historie načte znovu od první stránky.
      offset.value = 0
    } else {
      await payrollApi.updateEmployerPolicy(editingId.value, payload)
    }
    await loadPolicies()
    editorOpen.value = false
    editingId.value = null
    toast.success(t('payroll.employer.policies.saved'))
    setupError.value = ''
    try {
      setup.value = await payrollApi.payrollSetupCheck(effectiveOn.value)
    } catch (error: unknown) {
      setupError.value = apiMessage(error) || t('payroll.employer.policies.setup_failed')
    }
  } catch (error: unknown) {
    saveError.value = apiMessage(error) || t('payroll.employer.policies.save_failed')
    conflict.value = apiCode(error) === 'row_version_conflict'
  } finally {
    saving.value = false
  }
}

function apiMessage(error: unknown): string {
  if (!isAxiosError<{ error?: { message?: string } }>(error)) return ''
  return error.response?.data?.error?.message ?? ''
}

function apiCode(error: unknown): string {
  if (!isAxiosError<{ error?: { code?: string } }>(error)) return ''
  return error.response?.data?.error?.code ?? ''
}

onMounted(async () => {
  void load()
  /*
   * Datum, odkdy firma vede mzdy. Slouží jako výchozí účinnost PRVNÍ mzdové
   * politiky; když ho neznáme, zůstane null a formulář spadne na dnešek.
   * Selhání se schválně mlčí — je to pohodlí, ne podmínka.
   */
  try {
    const period = (await payrollApi.activation()).state.start_period
    payrollStartDate.value = period === null
      ? null
      : (period.length === 7 ? `${period}-01` : period)
  } catch {
    payrollStartDate.value = null
  } finally {
    loadingStartDate.value = false
  }
  // Prázdný formulář první politiky se otevírá sám a mohl načtení předběhnout.
  if (payrollStartDate.value !== null && requestedDate.value === null && editorOpen.value
    && editingId.value === null && policies.value.length === 0
    && form.value.valid_from === effectiveOn.value) {
    form.value.valid_from = payrollStartDate.value
  }
})
</script>

<template>
  <div class="space-y-5">
    <section class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-6">
      <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h2 class="text-lg font-semibold text-neutral-900">
            {{ t('payroll.employer.policies.setup_title') }}
          </h2>
          <p class="mt-1 text-sm text-neutral-500">
            {{ t('payroll.employer.policies.setup_hint') }}
          </p>
        </div>
        <div class="flex flex-wrap items-end gap-2">
          <label class="block">
            <span class="mb-1 block text-xs font-medium text-neutral-600">
              {{ t('payroll.employer.policies.effective_on') }}
            </span>
            <DateInput
              v-model="effectiveOn"
              class="h-10 rounded-md border border-neutral-300 bg-surface px-3 text-sm text-neutral-900 outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20" />
          </label>
          <button type="button" :class="btnOutline('neutral')" :disabled="loading" @click="reloadSetup">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="ICONS.cycle" />
            </svg>
            {{ t('common.refresh') }}
          </button>
        </div>
      </div>

      <div
        v-if="setupError"
        class="mt-4 rounded-lg border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700"
        role="alert"
      >
        {{ setupError }}
      </div>

      <div v-if="setup" class="mt-5">
        <div
          :class="[
            'rounded-lg border px-4 py-3',
            setup.ready
              ? 'border-success-500/30 bg-success-50'
              : 'border-warning-500/30 bg-warning-50',
          ]"
          role="status"
        >
          <p :class="['font-medium', setup.ready ? 'text-success-800' : 'text-warning-800']">
            {{ t(setup.ready
              ? 'payroll.employer.policies.setup_ready'
              : 'payroll.employer.policies.setup_blocked') }}
          </p>
          <p class="mt-1 text-sm text-neutral-600">
            {{ t('payroll.employer.policies.setup_summary', {
              ok: setup.checks.filter(check => check.status === 'ok').length,
              all: setup.checks.length,
            }) }}
          </p>
        </div>
        <ul class="mt-3 grid grid-cols-1 gap-2 lg:grid-cols-2">
          <li
            v-for="check in setup.checks"
            :key="check.code"
            class="flex items-start gap-3 rounded-lg border border-neutral-200 p-3"
          >
            <span :class="['mt-0.5 inline-flex rounded-full px-2 py-0.5 text-xs font-medium', statusClass(check.status)]">
              {{ t(`payroll.employer.policies.status.${check.status}`) }}
            </span>
            <span class="text-sm text-neutral-700">{{ checkMessage(check) }}</span>
          </li>
        </ul>
      </div>
    </section>

    <section class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-6">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 class="text-lg font-semibold text-neutral-900">
            {{ t('payroll.employer.policies.title') }}
          </h2>
          <p class="mt-1 text-sm text-neutral-500">
            {{ t('payroll.employer.policies.hint') }}
          </p>
        </div>
        <button v-if="canWrite" type="button" :class="btnFilled('primary')" :disabled="loading || (loadingStartDate && requestedDate === null && policies.length === 0)" @click="openNew">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path :d="ICONS.plus" />
          </svg>
          {{ t('payroll.employer.policies.add') }}
        </button>
      </div>

      <div
        v-if="loadError"
        class="mt-4 rounded-lg border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700"
        role="alert"
      >
        <p>{{ loadError }}</p>
        <button type="button" :class="[btnOutline('danger'), 'mt-3']" @click="load">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path :d="ICONS.cycle" />
          </svg>
          {{ t('payroll.employer.retry') }}
        </button>
      </div>

      <p v-if="!loading && policies.length === 0" class="mt-5 text-sm text-neutral-500">
        {{ t('payroll.employer.policies.empty') }}
      </p>

      <div v-else-if="policies.length" class="mt-5 hidden md:block">
        <div class="flex flex-wrap items-center justify-end gap-2 pb-2">
          <ColumnPicker :ctrl="tbl" />
          <DensityToggle :ctrl="tbl" />
        </div>
        <div class="overflow-x-auto">
        <table v-column-labels="tbl" class="min-w-full divide-y divide-neutral-200 text-sm" :class="tbl.densityClass.value">
          <thead class="bg-neutral-50 text-left text-xs uppercase tracking-wide text-neutral-500">
            <tr>
              <th class="px-3 py-2">{{ t('payroll.employer.policies.validity') }}</th>
              <th v-if="tbl.isVisible('payday')" class="px-3 py-2">{{ t('payroll.employer.policies.payday') }}</th>
              <th v-if="tbl.isVisible('automation')" class="px-3 py-2">{{ t('payroll.employer.policies.automation') }}</th>
              <th v-if="tbl.isVisible('state')" class="px-3 py-2">{{ t('payroll.employer.policies.state') }}</th>
              <th class="px-3 py-2 text-right">{{ t('common.actions') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-200">
            <tr v-for="policy in policies" :key="policy.id">
              <td class="px-3 py-3">
                {{ formatDate(policy.valid_from) }} – {{ policy.valid_to ? formatDate(policy.valid_to) : '∞' }}
              </td>
              <td v-if="tbl.isVisible('payday')" class="px-3 py-3">
                {{ t('payroll.employer.policies.payday_value', {
                  day: policy.payday_day,
                  offset: policy.payday_month_offset,
                }) }}
              </td>
              <td v-if="tbl.isVisible('automation')" class="px-3 py-3 text-neutral-600">
                {{ policy.automatic_posting_enabled
                  ? t('payroll.employer.policies.auto_posting_short')
                  : '—' }}
              </td>
              <td v-if="tbl.isVisible('state')" class="px-3 py-3">
                <span
                  :class="[
                    'inline-flex rounded-full px-2 py-0.5 text-xs font-medium',
                    policyIsEffective(policy)
                      ? 'bg-success-50 text-success-700'
                      : 'bg-neutral-100 text-neutral-600',
                  ]"
                >
                  {{ t(policyIsEffective(policy)
                    ? 'payroll.employer.policies.effective'
                    : 'payroll.employer.policies.outside_period') }}
                </span>
              </td>
              <td class="px-3 py-3 text-right">
                <button
                  v-if="canWrite"
                  type="button"
                  :class="btnOutline('neutral')"
                  @click="edit(policy)"
                >
                  <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path :d="ICONS.edit" />
                  </svg>
                  {{ t('common.edit') }}
                </button>
              </td>
            </tr>
          </tbody>
        </table>
        </div>
      </div>

      <div v-if="policies.length" class="mt-5 space-y-3 md:hidden">
        <article
          v-for="policy in policies"
          :key="`mobile-${policy.id}`"
          class="rounded-lg border border-neutral-200 p-4"
        >
          <div class="flex items-start justify-between gap-3">
            <div>
              <p class="font-medium text-neutral-900">
                {{ formatDate(policy.valid_from) }} – {{ policy.valid_to ? formatDate(policy.valid_to) : '∞' }}
              </p>
              <p class="mt-1 text-sm text-neutral-500">
                {{ t('payroll.employer.policies.payday_value', {
                  day: policy.payday_day,
                  offset: policy.payday_month_offset,
                }) }}
              </p>
            </div>
            <span
              :class="[
                'inline-flex rounded-full px-2 py-0.5 text-xs font-medium',
                policyIsEffective(policy)
                  ? 'bg-success-50 text-success-700'
                  : 'bg-neutral-100 text-neutral-600',
              ]"
            >
              {{ t(policyIsEffective(policy)
                ? 'payroll.employer.policies.effective'
                : 'payroll.employer.policies.outside_period') }}
            </span>
          </div>
          <button
            v-if="canWrite"
            type="button"
            :class="[btnOutline('neutral'), 'mt-3 w-full justify-center']"
            @click="edit(policy)"
          >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="ICONS.edit" />
            </svg>
            {{ t('common.edit') }}
          </button>
        </article>
      </div>

      <PaginationBar
        v-if="policies.length"
        class="mt-5"
        :page="currentPage"
        :per-page="pageSize"
        :total="total"
        @update:page="goToPage"
      />
    </section>

    <section
      v-if="editorOpen"
      ref="editorSection"
      class="rounded-xl border border-payroll-500/30 bg-payroll-50 p-4 shadow-sm sm:p-6"
    >
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 class="text-lg font-semibold text-neutral-900">
            {{ t(editingId === null
              ? 'payroll.employer.policies.new_title'
              : 'payroll.employer.policies.edit_title') }}
          </h2>
          <p class="mt-1 text-sm text-neutral-600">
            {{ t('payroll.employer.policies.editor_hint') }}
          </p>
        </div>
        <button type="button" :class="btnOutline('neutral')" @click="editorOpen = false">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path :d="ICONS.x" />
          </svg>
          {{ t('common.cancel') }}
        </button>
      </div>

      <div v-if="saveError" class="mt-4 rounded-lg border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700" role="alert">
        <p>{{ saveError }}</p>
        <button
          v-if="conflict"
          type="button"
          :class="[btnOutline('warning'), 'mt-3']"
          @click="reloadCurrent"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path :d="ICONS.cycle" />
          </svg>
          {{ t('payroll.employer.policies.reload_current') }}
        </button>
      </div>
      <div
        v-if="showValidation && problems.length > 0"
        class="mt-4 rounded-lg border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700"
        role="alert"
        data-test="policy-validation"
      >
        <p class="font-medium">{{ t('payroll.employer.policies.validation') }}</p>
        <ul class="mt-2 list-disc space-y-1 pl-5">
          <li v-for="problem in problems" :key="problem">{{ problem }}</li>
        </ul>
      </div>

      <div class="mt-5 grid grid-cols-1 gap-5 md:grid-cols-2 xl:grid-cols-4">
        <label class="block">
          <span class="mb-1 block text-sm font-medium text-neutral-700">
            {{ t('payroll.employer.policies.valid_from') }}
          </span>
          <DateInput v-model="form.valid_from" :disabled="!canWrite" class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20" />
        </label>
        <label class="block">
          <span class="mb-1 block text-sm font-medium text-neutral-700">
            {{ t('payroll.employer.policies.valid_to') }}
          </span>
          <DateInput v-model="form.valid_to" :disabled="!canWrite" class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20" />
        </label>
        <label class="block">
          <span class="mb-1 block text-sm font-medium text-neutral-700">
            {{ t('payroll.employer.policies.payday_day') }}
          </span>
          <input v-model.number="form.payday_day" type="number" min="1" max="31" :disabled="!canWrite" class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20">
        </label>
        <div>
          <span class="mb-1 block text-sm font-medium text-neutral-700">
            {{ t('payroll.employer.policies.payday_month') }}
          </span>
          <SearchableSelect
            :aria-label="t('payroll.employer.policies.payday_month')"
            :model-value="form.payday_month_offset"
            :options="[
              { value: 0, label: t('payroll.employer.policies.payday_current_month') },
              { value: 1, label: t('payroll.employer.policies.payday_next_month') },
            ]"
            :clearable="false"
            :disabled="!canWrite"
            accent="payroll"
            @update:model-value="form.payday_month_offset = ($event ?? 1) as 0 | 1"
          />
        </div>
        <div>
          <span class="mb-1 block text-sm font-medium text-neutral-700">
            {{ t('payroll.employer.policies.business_day_rule') }}
          </span>
          <SearchableSelect
            :aria-label="t('payroll.employer.policies.business_day_rule')"
            :model-value="form.payday_business_day_rule"
            :options="businessDayOptions"
            :clearable="false"
            :disabled="!canWrite"
            accent="payroll"
            @update:model-value="form.payday_business_day_rule = $event ?? 'none'"
          />
        </div>
        <div>
          <span class="mb-1 block text-sm font-medium text-neutral-700">
            {{ t('payroll.employer.policies.rounding_mode') }}
          </span>
          <SearchableSelect
            :aria-label="t('payroll.employer.policies.rounding_mode')"
            :model-value="form.balance_rounding_mode"
            :options="roundingOptions"
            :clearable="false"
            :disabled="!canWrite"
            accent="payroll"
            @update:model-value="form.balance_rounding_mode = $event ?? 'exact_minor_units'"
          />
        </div>
        <div>
          <span class="mb-1 block text-sm font-medium text-neutral-700">
            {{ t('payroll.employer.policies.home_office') }}
          </span>
          <SearchableSelect
            :aria-label="t('payroll.employer.policies.home_office')"
            :model-value="form.home_office_policy"
            :options="optionalPolicyOptions"
            :clearable="false"
            :disabled="!canWrite"
            accent="payroll"
            @update:model-value="form.home_office_policy = $event ?? 'not_used'"
          />
        </div>
        <label class="block">
          <span class="mb-1 block text-sm font-medium text-neutral-700">
            {{ t('payroll.employer.policies.leave_entitlement_weeks') }}
          </span>
          <input v-model.number="form.leave_entitlement_weeks" type="number" min="4" max="12" step="1" :disabled="!canWrite" class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20">
          <span class="mt-1 block text-xs text-neutral-500">{{ t('payroll.employer.policies.leave_entitlement_weeks_hint') }}</span>
        </label>
        <label class="block rounded-md border border-neutral-200 p-3">
          <span class="flex items-start gap-2 text-sm font-medium text-neutral-700">
            <input v-model="form.pay_monthly_holiday_at_average" type="checkbox" class="mt-1"
              :disabled="!canWrite" data-test="monthly-holiday-average" />
            {{ t('payroll.employer.policies.holiday_average') }}
          </span>
          <span class="mt-1 block text-xs text-neutral-500">{{ t('payroll.employer.policies.holiday_average_hint') }}</span>
        </label>
        <div>
          <span class="mb-1 block text-sm font-medium text-neutral-700">
            {{ t('payroll.employer.policies.travel_expenses') }}
          </span>
          <SearchableSelect
            :aria-label="t('payroll.employer.policies.travel_expenses')"
            :model-value="form.travel_expense_policy"
            :options="optionalPolicyOptions"
            :clearable="false"
            :disabled="!canWrite"
            accent="payroll"
            @update:model-value="form.travel_expense_policy = $event ?? 'not_used'"
          />
        </div>
      </div>

      <!--
        Výchozí sazby příplatků § 114 až § 118 (migrace 1846). Platí pro vztahy
        BEZ vlastního sjednání — to na kartě vztahu má vždycky přednost.
      -->
      <fieldset class="mt-6" data-test="policy-surcharges">
        <legend class="text-sm font-semibold text-neutral-900">
          {{ t('payroll.employer.policies.surcharges_title') }}
        </legend>
        <p class="mt-1 text-xs text-neutral-500">
          {{ t('payroll.employer.policies.surcharges_hint') }}
        </p>
        <div class="mt-3 grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
          <div v-for="kind in SURCHARGE_KINDS" :key="kind">
            <span class="mb-1 block text-sm font-medium text-neutral-700">
              {{ t(`payroll.people.surcharge_policy.kinds.${kind}`) }}
            </span>
            <select
              v-model="surchargeForms[kind]"
              :data-test="`policy-surcharge-form-${kind}`"
              :aria-label="t('payroll.employer.policies.surcharges_form_label')"
              :disabled="!canWrite"
              class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20"
            >
              <option value="percent">
                {{ t('payroll.employer.policies.surcharges_form_percent') }}
              </option>
              <option value="fixed">
                {{ t('payroll.employer.policies.surcharges_form_fixed') }}
              </option>
            </select>
            <div class="mt-1 flex items-center gap-2">
              <input
                v-model="surchargeValues[kind]"
                :data-test="`policy-surcharge-value-${kind}`"
                type="number"
                min="0"
                step="0.01"
                :disabled="!canWrite"
                class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20"
              >
              <span class="shrink-0 text-sm text-neutral-500">
                {{ surchargeForms[kind] === 'fixed'
                  ? t('payroll.employer.policies.surcharges_unit')
                  : t('payroll.employer.policies.surcharges_percent_unit') }}
              </span>
            </div>
          </div>
        </div>
        <p class="mt-2 text-xs text-neutral-500">
          {{ t('payroll.employer.policies.surcharges_statutory_note') }}
        </p>
      </fieldset>

      <fieldset class="mt-6">
        <legend class="text-sm font-semibold text-neutral-900">
          {{ t('payroll.employer.policies.automation_title') }}
        </legend>
        <!--
          Zbyl jediný přepínač, protože jediný něco dělá. „Automatický výpočet"
          a „Automatická příprava plateb" tu stály jako běžná zaškrtávátka,
          ale nic je nečetlo — kdo si je zapnul, čekal spočítané mzdy a dostal
          prázdný běh. Přepínač k nim přijde až s funkcí.
        -->
        <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
          <label class="flex items-start gap-2">
            <input v-model="form.automatic_posting_enabled" type="checkbox" :disabled="!canWrite" class="mt-0.5 h-4 w-4 rounded border-neutral-300 text-payroll-600 focus:ring-payroll-500">
            <span class="text-sm text-neutral-700">{{ t('payroll.employer.policies.automatic_posting') }}</span>
          </label>
        </div>
        <p class="mt-2 text-xs text-neutral-500">
          {{ t('payroll.employer.policies.automation_hint') }}
        </p>
      </fieldset>

      <div class="mt-6 grid grid-cols-1 gap-5 md:grid-cols-2 xl:grid-cols-3">
        <div>
          <span class="mb-1 block text-sm font-medium text-neutral-700">
            {{ t('payroll.employer.policies.delivery_channel') }}
          </span>
          <SearchableSelect
            :aria-label="t('payroll.employer.policies.delivery_channel')"
            :model-value="form.delivery_channel"
            :options="deliveryOptions"
            :clearable="false"
            :disabled="!canWrite"
            accent="payroll"
            data-test="policy-delivery-channel"
            @update:model-value="form.delivery_channel = $event ?? 'disabled'; normalizeDelivery()"
          />
          <span
            v-if="deliveryChannelUnsupported"
            class="mt-1 block text-xs text-warning-700"
            role="alert"
            data-test="policy-delivery-unsupported"
          >{{ t('payroll.employer.policies.delivery_smime_unsupported') }}</span>
        </div>
        <label class="block">
          <span class="mb-1 block text-sm font-medium text-neutral-700">
            {{ t('payroll.employer.policies.delivery_verified_on') }}
          </span>
          <DateInput
            v-model="form.delivery_verified_on"
            data-test="policy-delivery-verified-on"
            :disabled="!canWrite || form.delivery_channel === 'disabled'"
            class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20 disabled:bg-neutral-50" />
          <span
            v-if="deliveryUnverified"
            class="mt-1 block text-xs text-warning-700"
            data-test="policy-delivery-unverified"
          >{{ t('payroll.employer.policies.delivery_verified_on_hint') }}</span>
        </label>
        <label class="block">
          <span class="mb-1 block text-sm font-medium text-neutral-700">
            {{ t('payroll.employer.policies.source_reference') }}
          </span>
          <input
            v-model="form.source_reference"
            type="text"
            maxlength="255"
            :disabled="!canWrite"
            class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20"
          >
        </label>
      </div>

      <div class="mt-6 flex flex-wrap justify-end gap-2">
        <button type="button" :class="btnOutline('neutral')" @click="editorOpen = false">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path :d="ICONS.x" />
          </svg>
          {{ t('common.cancel') }}
        </button>
        <button
          v-if="canWrite"
          type="button"
          :class="btnFilled('primary')"
          :disabled="saving"
          @click="save"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path :d="ICONS.check" />
          </svg>
          {{ saving ? t('common.saving') : t('common.save') }}
        </button>
      </div>
    </section>
  </div>
</template>
